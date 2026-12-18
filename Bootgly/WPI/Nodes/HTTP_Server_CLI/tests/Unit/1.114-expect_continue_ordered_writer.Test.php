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
use Bootgly\WPI\Endpoints\Servers\Encoder as ServerEncoder;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as HTTPServer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Waiting;


/**
 * ENC-11 — the `100 Continue` interim response goes through the ordered
 * writer: it queues behind a response still draining on the connection,
 * never ahead of it or inside it.
 *
 * Every other byte the HTTP server sends goes through `Packages::writing()`,
 * which queues behind an unsent tail (`pendingBuffer`). A raw write of the
 * interim response jumps that queue: with room on the socket again, the 25
 * bytes land before the rest of the earlier response.
 *
 * Driven through the real transport read (`Packages::reading()`), the real
 * HTTP/1.1 decoder (`Decoder_` → `Request::decode()`) and a user-space
 * stream whose first writes take nothing; the encoder answers a request
 * with a fixed response and, like the built-in one, nothing while a body is
 * still owed. Pinned:
 *
 * - control: one read with a GET then a POST with `Expect: 100-continue`
 *   and its body still owed — the wire is the GET response, then the 100;
 *   the POST waits for its body;
 * - the same read when the socket refuses the GET response twice (the fast
 *   lane and the ordered writer, so it is owned by `pendingBuffer`) and
 *   takes bytes again: the 100 arrives after the drained GET response;
 * - a connection that closes once its owed output drains sends no 100;
 * - a 100 whose write fails closes the connection and stops the request:
 *   the application never runs for it (a connection closed under the
 *   decoder publishes no request, so going on would hand the encoder the
 *   worker's previous one).
 */
if (! class_exists('U1114Stream', false)) {
   /**
    * A peer socket that refuses a set number of write calls, then takes all
    * — or fails every write.
    */
   class U1114Stream
   {
      // * Data
      public static string $input = '';
      public static int $offset = 0;
      public static int $zeros = 0;
      public static bool $failing = false;
      public static string $written = '';
      public mixed $context;


      public static function reset (string $input, int $zeros, bool $failing = false): void
      {
         self::$input = $input;
         self::$offset = 0;
         self::$zeros = $zeros;
         self::$failing = $failing;
         self::$written = '';
      }

      public function stream_open (string $path, string $mode, int $options, null|string &$opened_path): bool
      {
         return true;
      }

      public function stream_read (int $count): string
      {
         $chunk = substr(self::$input, self::$offset, $count);
         self::$offset += strlen($chunk);

         return $chunk;
      }

      public function stream_write (string $data): int|false
      {
         if (self::$failing) {
            return false;
         }
         if (self::$zeros > 0) {
            self::$zeros--;

            return 0;
         }

         self::$written .= $data;

         return strlen($data);
      }

      public function stream_eof (): bool
      {
         return self::$offset >= strlen(self::$input);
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

if (! class_exists('U1114Encoder', false)) {
   /**
    * A fixed response for a decoded request; nothing while its body is owed.
    */
   class U1114Encoder implements ServerEncoder
   {
      public const string RESPONSE = "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nGET";

      // * Data
      public static int $calls = 0;


      public static function encode (ServerPackages $Package, null|int &$length): string
      {
         self::$calls++;

         if (HTTPServer::$Request->Body->waiting) {
            $length = 0;

            return '';
         }

         $length = strlen(self::RESPONSE);

         return self::RESPONSE;
      }
   }
}


return new Test(
   description: 'ENC-11: the 100 Continue interim response queues behind a draining response',
   test: new Assertions(Case: function (): Generator {
      $scheme = 'bootgly-u1114-wire';
      if (! in_array($scheme, stream_get_wrappers(), true)) {
         stream_wrapper_register($scheme, U1114Stream::class);
      }

      $continue = "HTTP/1.1 100 Continue\r\n\r\n";
      $GET = "GET /a HTTP/1.1\r\nHost: localhost\r\n\r\n";
      $POST = "POST /b HTTP/1.1\r\nHost: localhost\r\nExpect: 100-continue\r\nContent-Length: 5\r\n\r\n";

      // ! Statics this case writes
      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $OldEvent = isset(TCPServer::$Event) ? TCPServer::$Event : null;
      $oldContext = isset(TCPServer::$context) ? TCPServer::$context : null;
      $oldIdle = TCPServer::$connectionIdleTimeout;
      $OldRequest = isset(HTTPServer::$Request) ? HTTPServer::$Request : null;

      $Sockets = [];
      $Connections = [];

      // ! A plain connection over the user-space wire
      $Open = static function (string $input, int $zeros, bool $failing = false) use ($scheme, &$Sockets, &$Connections): array {
         U1114Stream::reset($input, $zeros, $failing);

         $Socket = fopen("{$scheme}://peer", 'w+');
         if (! is_resource($Socket)) {
            throw new RuntimeException('U1114 could not open the user-space wire.');
         }
         $Sockets[] = $Socket;

         $Connection = new Connection($Socket, '127.0.0.1', 41140);
         $Connections[] = $Connection;

         return [$Socket, $Connection];
      };
      // ! What the wire and the connection hold
      $Inspect = static function (Connection $Connection): array {
         return [
            'wire' => U1114Stream::$written,
            'pending' => $Connection->pendingBuffer,
            'waiting' => $Connection->Decoder instanceof Decoder_Waiting,
            'status' => $Connection->status,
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
         TCPServer::$Decoder = new Decoder_;
         TCPServer::$Encoder = new U1114Encoder;

         // @@ A) Control: one read, a GET then a POST owing its body
         [$Socket, $Connection] = $Open("{$GET}{$POST}", 0);
         $Connection->reading($Socket);
         $ordered = $Inspect($Connection);
         $evidence = json_encode($ordered);

         yield assert(
            assertion: $ordered === [
               'wire' => U1114Encoder::RESPONSE . $continue,
               'pending' => '',
               'waiting' => true,
               'status' => Connections::STATUS_ESTABLISHED,
            ],
            description: "Control: the GET response, then the 100; the POST waits for its body: {$evidence}",
         );

         // @@ B) The GET response is refused twice, so `pendingBuffer` owns
         //    it; the socket then takes bytes again
         [$Socket, $Connection] = $Open("{$GET}{$POST}", 2);
         $Connection->reading($Socket);
         $drained = $Inspect($Connection);
         $evidence = json_encode($drained);

         yield assert(
            assertion: $drained === [
               'wire' => U1114Encoder::RESPONSE . $continue,
               'pending' => '',
               'waiting' => true,
               'status' => Connections::STATUS_ESTABLISHED,
            ],
            description: "The 100 queues behind the GET response the socket refused, and arrives after it: {$evidence}",
         );

         // @@ C) A close pending behind owed output: the body is never read,
         //    so no 100 is owed — nothing joins the queue
         [$Socket, $Connection] = $Open('', 0);
         $Connection->pendingBuffer = 'owed;';
         $Connection->closeAfterDrain = true;
         $Decoder = new Decoder_;
         $Decoder->decode($Connection, $POST, strlen($POST));
         $closing = [
            'wire' => U1114Stream::$written,
            'pending' => $Connection->pendingBuffer,
            'closing' => $Connection->closeAfterDrain,
            'status' => $Connection->status,
         ];
         $evidence = json_encode($closing);

         yield assert(
            assertion: $closing === [
               'wire' => '',
               'pending' => 'owed;',
               'closing' => true,
               'status' => Connections::STATUS_ESTABLISHED,
            ],
            description: "A connection that closes once drained sends no 100: {$evidence}",
         );

         // @@ D) The 100's write fails, the body already in the same read:
         //    the abort closes the connection and the request stops there
         [$Socket, $Connection] = $Open("{$POST}hello", 0, failing: true);
         U1114Encoder::$calls = 0;
         $Connection->reading($Socket);
         $failed = [
            'wire' => U1114Stream::$written,
            'encoded' => U1114Encoder::$calls,
            'closed' => $Connection->status > Connections::STATUS_ESTABLISHED,
         ];
         $evidence = json_encode($failed);

         yield assert(
            assertion: $failed === [
               'wire' => '',
               'encoded' => 0,
               'closed' => true,
            ],
            description: "A failed 100 closes the connection and never reaches the application: {$evidence}",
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

         TCPServer::$Decoder = $OldDecoder;
         TCPServer::$Encoder = $OldEncoder;
         TCPServer::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
         if ($OldRequest !== null) {
            HTTPServer::$Request = $OldRequest;
         }
      }
   })
);
