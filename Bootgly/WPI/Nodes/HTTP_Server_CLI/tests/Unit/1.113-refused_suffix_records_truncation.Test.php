<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;


/**
 * TCP-84 — a short write whose unsent suffix `defer()` refuses ends the
 * connection with the cut recorded (`truncated`), so no teardown write lands
 * after it.
 *
 * When part of a buffer reaches the socket and the rest cannot be reserved
 * (over `$maxPendingBytes` or the worker budget), the suffix never enters
 * `pendingBuffer`: the abort's `release()` reads every queue empty. The
 * writer itself must record the cut, or `Decoder_HTTP2::disconnect()` writes
 * its GOAWAY right after the partial bytes and the peer reads it as the rest
 * of an unfinished frame.
 *
 * Driven on a real `Connection` (and its real `close()`) over a user-space
 * stream that accepts a set number of bytes per write — a peer that reads
 * between two writes — with a real `Decoder_HTTP2` bound as the protocol
 * unit. Pinned:
 *
 * - control: a whole write leaves `truncated` false and the connection open;
 * - control: a suffix the writer could reserve is owned by `pendingBuffer`,
 *   and closing over it records the cut through `release()`, no GOAWAY;
 * - the fast lane: a short write whose suffix is refused aborts with
 *   `truncated` true and nothing after the accepted prefix on the wire;
 * - the ordered writer (`transmit()`, reached with a prefix `$length`): the
 *   same.
 */
if (! class_exists('U1113Stream', false)) {
   /**
    * A peer socket that takes a set number of bytes per write call. PHP
    * repeats a write call until it is whole or one takes nothing: a short
    * write is `[n, 0]`.
    */
   class U1113Stream
   {
      // * Data
      /** @var array<int,int> Bytes each write accepts, in order; none left = all */
      public static array $accepts = [];
      public static string $written = '';
      public mixed $context;


      /**
       * @param array<int,int> $accepts
       */
      public static function reset (array $accepts): void
      {
         self::$accepts = $accepts;
         self::$written = '';
      }

      public function stream_open (string $path, string $mode, int $options, null|string &$opened_path): bool
      {
         return true;
      }

      public function stream_read (int $count): string
      {
         return '';
      }

      public function stream_write (string $data): int
      {
         $length = strlen($data);
         $accepted = self::$accepts === [] ? $length : min($length, array_shift(self::$accepts));
         self::$written .= substr($data, 0, $accepted);

         return $accepted;
      }

      public function stream_eof (): bool
      {
         return false;
      }

      public function stream_set_option (int $option, int $arg1, null|int $arg2): bool
      {
         return false;
      }

      /** @return array<string,mixed> */
      public function stream_stat (): array
      {
         return [];
      }
   }
}


return new Test(
   description: 'TCP-84: a refused unsent suffix records the truncation before the abort',
   test: new Assertions(Case: function (): Generator {
      $scheme = 'bootgly-u1113-wire';
      if (! in_array($scheme, stream_get_wrappers(), true)) {
         stream_wrapper_register($scheme, U1113Stream::class);
      }

      // ! Statics this case writes
      $OldEvent = isset(TCPServer::$Event) ? TCPServer::$Event : null;
      $oldContext = isset(TCPServer::$context) ? TCPServer::$context : null;
      $oldIdle = TCPServer::$connectionIdleTimeout;
      $oldPending = TCPServer::$maxPendingBytes;

      $Sockets = [];
      $Connections = [];

      // ! A plain connection over the user-space wire, with an HTTP/2 unit
      //   bound to it as the transport's protocol unit
      $Open = static function (array $accepts) use ($scheme, &$Sockets, &$Connections): array {
         U1113Stream::reset($accepts);

         $Socket = fopen("{$scheme}://peer", 'w+');
         if (! is_resource($Socket)) {
            throw new RuntimeException('U1113 could not open the user-space wire.');
         }
         $Sockets[] = $Socket;

         $Connection = new Connection($Socket, '127.0.0.1', 41130);
         $Connections[] = $Connection;

         $Unit = new Decoder_HTTP2;
         new ReflectionProperty(Decoder_HTTP2::class, 'Package')->setValue($Unit, $Connection);
         $Connection->decoded = $Unit;

         return [$Socket, $Connection];
      };
      // ! What the connection and the wire hold after a write
      $Inspect = static function (Connection $Connection, string $payload, mixed $result): array {
         $wire = U1113Stream::$written;

         return [
            'result' => $result,
            'truncated' => $Connection->truncated,
            'status' => $Connection->status,
            'pending' => strlen($Connection->pendingBuffer),
            'wire' => strlen($wire),
            'prefix' => $wire === substr($payload, 0, strlen($wire)),
         ];
      };

      try {
         // ! Writes are never registered: the double keeps defer() hermetic
         TCPServer::$Event = new class extends Select {
            public function __construct ()
            {
               // ! Only the timer engine of Select::__construct(): defer() and
               //   cancel() stay the real ones
               new ReflectionProperty(Select::class, 'Timers')->setValue($this, new Timers);
            }

            public function add ($Socket, int $flag, mixed $payload): bool
            {
               return true;
            }

            public function del ($Socket, int $flag): bool
            {
               return true;
            }
         };
         TCPServer::$context = [];
         TCPServer::$connectionIdleTimeout = 0;

         $payload = str_repeat('D', 65_536);

         // @@ A) Control: a whole write
         TCPServer::$maxPendingBytes = 4_096;
         [$Socket, $Connection] = $Open([]);
         $whole = $Inspect($Connection, $payload, $Connection->writing($Socket, null, $payload));
         $evidence = json_encode($whole);

         yield assert(
            assertion: $whole === [
               'result' => true,
               'truncated' => false,
               'status' => Connections::STATUS_ESTABLISHED,
               'pending' => 0,
               'wire' => 65_536,
               'prefix' => true,
            ],
            description: "Control: a whole write leaves truncated false and the connection open: {$evidence}",
         );

         // @@ B) Control: a reserved suffix is owned by pendingBuffer, and a
         //    close over it records the cut through release() — no GOAWAY
         TCPServer::$maxPendingBytes = 1_048_576;
         [$Socket, $Connection] = $Open([1_000, 0]);
         $owned = $Inspect($Connection, $payload, $Connection->writing($Socket, null, $payload));
         $Connection->close();
         $closed = $Inspect($Connection, $payload, null);
         $evidence = json_encode(['owned' => $owned, 'closed' => $closed]);

         yield assert(
            assertion: $owned === [
               'result' => true,
               'truncated' => false,
               'status' => Connections::STATUS_ESTABLISHED,
               'pending' => 64_536,
               'wire' => 1_000,
               'prefix' => true,
            ]
               && $closed === [
                  'result' => null,
                  'truncated' => true,
                  'status' => Connections::STATUS_CLOSED,
                  'pending' => 0,
                  'wire' => 1_000,
                  'prefix' => true,
               ],
            description: "Control: a reserved suffix waits in pendingBuffer, and closing over it records the cut with nothing after the prefix: {$evidence}",
         );

         // @@ C) The fast lane: the suffix is refused after a short write
         TCPServer::$maxPendingBytes = 4_096;
         [$Socket, $Connection] = $Open([1_000, 0]);
         $refused = $Inspect($Connection, $payload, $Connection->writing($Socket, null, $payload));
         $evidence = json_encode($refused);

         yield assert(
            assertion: $refused === [
               'result' => false,
               'truncated' => true,
               'status' => Connections::STATUS_CLOSED,
               'pending' => 0,
               'wire' => 1_000,
               'prefix' => true,
            ],
            description: "Fast lane: a refused suffix aborts with truncated true and nothing (no GOAWAY) after the accepted prefix: {$evidence}",
         );

         // @@ D) The ordered writer: a prefix `$length` skips the fast lane,
         //    so transmit() takes the short write and its refused suffix
         [$Socket, $Connection] = $Open([1_000, 0]);
         $refused = $Inspect($Connection, $payload, $Connection->writing($Socket, 65_535, $payload));
         $evidence = json_encode($refused);

         yield assert(
            assertion: $refused === [
               'result' => false,
               'truncated' => true,
               'status' => Connections::STATUS_CLOSED,
               'pending' => 0,
               'wire' => 1_000,
               'prefix' => true,
            ],
            description: "Ordered writer: a refused suffix in transmit() aborts with truncated true and nothing (no GOAWAY) after the accepted prefix: {$evidence}",
         );
      }
      finally {
         foreach ($Connections as $Connection) {
            try {
               $Connection->close();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }

         TCPServer::$maxPendingBytes = $oldPending;
         TCPServer::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
      }
   })
);
