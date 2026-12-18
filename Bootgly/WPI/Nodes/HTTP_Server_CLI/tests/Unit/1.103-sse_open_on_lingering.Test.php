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
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections as TCPConnections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Streaming;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;


/**
 * TCP-75 — an event stream whose head write ends in a lingering close never
 * starts.
 *
 * A close pending behind owed output (`closeAfterDrain`) applies on the
 * write that carries the SSE head: the connection shuts its write side and
 * lingers (RFC 9112 §9.6) — still ESTABLISHED, but nothing more can be
 * written. On HTTP/1.1 the stream has not taken the decoder slot yet at that
 * point, so that close does not notify it: `SSE::open()` must see the
 * lingering itself and tear the unit down, never start a stream that could
 * only write into a shut socket.
 *
 * Driven on real connections over socket pairs, with a real `Select` as the
 * worker loop — it owns recurring timers, as the built-in one does — and the
 * real `Packages::writing()` and `linger()`. Pinned:
 *
 * - control: on a connection with nothing pending the stream starts — the
 *   decoder slot is hijacked (`Decoder_Streaming`, the unit as `decoded`)
 *   and its Tick timer is on the loop — and `close()` leaves no timer;
 * - a close pending behind owed output: the head drains behind that output,
 *   then EOF, and the connection lingers; the unit is torn down at once —
 *   closed, its Close hook ran once, its Tick never ran — the decoder slot
 *   is left alone and the loop holds no timer of it; the peer's EOF then
 *   closes the connection and the Close hook does not run again;
 * - the same with the close pending on an idle writer, completed by the
 *   head write itself.
 */
if (! class_exists('U1103Runs', false)) {
   /**
    * How many times a stream ran its Tick and its Close hook.
    */
   class U1103Runs
   {
      // * Data
      public int $ticked = 0;
      public int $hooked = 0;
   }
}


return new Test(
   description: 'TCP-75: an SSE stream whose head write ends in a lingering close never starts',
   test: new Assertions(Case: function (): Generator {
      // ! The loop keeps its timers in one `Timers` engine
      $Store = new ReflectionProperty(Select::class, 'Timers');
      $Repeaters = new ReflectionProperty(Timers::class, 'Repeaters');

      // ! Statics this case writes
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;

      $Sockets = [];
      $Connections = [];
      $Streams = [];
      $Select = null;

      // ! A server end the loop reads, as an accepted connection is, and a
      //   client end that never blocks
      $Open = static function (Select $Select, int $port) use (&$Sockets, &$Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1103 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Sockets[] = $Server;
         $Sockets[] = $Client;
         $Connection = new Connection($Server, '127.0.0.1', $port);
         $Connections[] = $Connection;
         $Select->add($Server, Select::EVENT_READ, $Connection);

         return [$Connection, $Server, $Client];
      };
      // ! One stream bound to `$Connection`, counting its Tick and Close runs
      $Stream = static function (Connection $Connection) use (&$Streams): array {
         $Runs = new U1103Runs;
         $SSE = new SSE(new Response);
         $SSE->heartbeat = 0;
         $SSE->bind($Connection, null);
         $Streams[] = $SSE;
         $SSE->open(
            static function () use ($Runs): void {
               $Runs->ticked++;
            },
            1,
            static function () use ($Runs): void {
               $Runs->hooked++;
            }
         );

         return [$SSE, $Runs];
      };
      // ! Whatever reached the client end, and whether EOF followed it
      $Receive = static function (mixed $Client): array {
         $wire = '';
         $deadline = microtime(true) + 1.0;

         // @@ Until EOF, or a short pause with nothing more to read
         $idle = 0;
         while (is_resource($Client) && microtime(true) < $deadline) {
            $chunk = @fread($Client, 65_536);
            if ($chunk === false) {
               break;
            }
            if ($chunk !== '') {
               $wire .= $chunk;
               $idle = 0;
               continue;
            }
            if (feof($Client)) {
               return [$wire, true];
            }
            if (++$idle > 20) {
               break;
            }
            usleep(1_000);
         }

         return [$wire, false];
      };
      // ! Bounded run: short loop slices until `$Done` holds or the deadline
      $Run = static function (Select $Select, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Select->defer(microtime(true) + 0.010, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;

            try {
               $Select->loop();
            }
            catch (Throwable $Throwable) {
               return $Throwable->getMessage();
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      // ! The recurring timers on the loop — none for a stream that never
      //   started
      $Count = static function (Select $Select) use ($Store, $Repeaters): int {
         $Set = $Repeaters->getValue($Store->getValue($Select));

         return is_array($Set) ? count($Set) : -1;
      };
      // ! What a stream left on its connection and on the loop
      $Inspect = static function (Select $Select, SSE $SSE, U1103Runs $Runs, Connection $Connection) use ($Count): array {
         return [
            'opened' => $SSE->opened,
            'closed' => $SSE->closed,
            'ticked' => $Runs->ticked,
            'hooked' => $Runs->hooked,
            'slot' => get_debug_type($Connection->Decoder),
            'decoded' => $Connection->decoded === $SSE,
            'timers' => $Count($Select),
         ];
      };
      $Head = static fn (string $wire): bool => str_starts_with($wire, "HTTP/1.1 200 OK\r\n")
         && str_contains($wire, "\r\nContent-Type: text/event-stream\r\n")
         && str_ends_with($wire, "\r\n\r\n");

      try {
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select = new Select($Peers);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$context = [];
         // ! No idle reaper: the loop holds only what the streams install
         TCP_Server_CLI::$connectionIdleTimeout = 0;

         // @@ A) Control: nothing pending — the stream starts
         [$Connection, , $Client] = $Open($Select, 41031);
         [$SSE, $Runs] = $Stream($Connection);
         [$wire, $EOF] = $Receive($Client);
         $started = [
            ...$Inspect($Select, $SSE, $Runs, $Connection),
            'head' => $Head($wire),
            'EOF' => $EOF,
            'lingering' => $Connection->lingering,
         ];
         $SSE->close();
         $ended = [
            'timers' => $Count($Select),
            'hooked' => $Runs->hooked,
            'status' => $Connection->status,
         ];
         $evidence = json_encode(['started' => $started, 'ended' => $ended]);

         yield assert(
            assertion: $started === [
               'opened' => true,
               'closed' => false,
               'ticked' => 0,
               'hooked' => 0,
               'slot' => Decoder_Streaming::class,
               'decoded' => true,
               'timers' => 1,
               'head' => true,
               'EOF' => false,
               'lingering' => 0,
            ]
               && $ended === [
                  'timers' => 0,
                  'hooked' => 1,
                  'status' => TCPConnections::STATUS_CLOSED,
               ],
            description: "Control: on a connection with nothing pending the stream starts — the decoder slot is hijacked and its Tick timer is on the loop — and close() leaves no timer: {$evidence}",
         );

         // @@ B) A close pending behind owed output: the head drains behind
         //    it, and that drain completes the close
         [$Connection, , $Client] = $Open($Select, 41032);
         $Connection->pendingBuffer = 'queued-tail;';
         $Connection->closeAfterDrain = true;
         [$SSE, $Runs] = $Stream($Connection);
         [$wire, $EOF] = $Receive($Client);
         $refused = [
            ...$Inspect($Select, $SSE, $Runs, $Connection),
            'tail' => str_starts_with($wire, 'queued-tail;'),
            'head' => $Head(substr($wire, strlen('queued-tail;'))),
            'EOF' => $EOF,
            'lingers' => $Connection->lingering > 0,
            'status' => $Connection->status,
         ];
         $evidence = json_encode($refused);

         yield assert(
            assertion: $refused === [
               'opened' => true,
               'closed' => true,
               'ticked' => 0,
               'hooked' => 1,
               'slot' => 'null',
               'decoded' => false,
               'timers' => 0,
               'tail' => true,
               'head' => true,
               'EOF' => true,
               'lingers' => true,
               'status' => TCPConnections::STATUS_ESTABLISHED,
            ],
            description: "A head write that drains a pending close and lingers tears the stream down at once — Close ran once, no Tick — and leaves the decoder slot and the loop alone: {$evidence}",
         );

         // @ The peer's EOF ends the lingering: the connection closes, the
         //   unit already torn down is not notified again
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $escaped = $Run($Select, static fn (): bool => $Connection->status === TCPConnections::STATUS_CLOSED, 1.0);
         $closed = [
            'escaped' => $escaped,
            'status' => $Connection->status,
            'lingering' => $Connection->lingering,
            'hooked' => $Runs->hooked,
            'ticked' => $Runs->ticked,
            'timers' => $Count($Select),
         ];
         $evidence = json_encode($closed);

         yield assert(
            assertion: $closed === [
               'escaped' => null,
               'status' => TCPConnections::STATUS_CLOSED,
               'lingering' => 0,
               'hooked' => 1,
               'ticked' => 0,
               'timers' => 0,
            ],
            description: "The peer's EOF closes the lingering connection; the Close hook does not run again: {$evidence}",
         );

         // @@ C) The close pending on an idle writer, completed by the head
         //    write itself
         [$Connection, , $Client] = $Open($Select, 41033);
         $Connection->closeAfterDrain = true;
         [$SSE, $Runs] = $Stream($Connection);
         [$wire, $EOF] = $Receive($Client);
         $refused = [
            ...$Inspect($Select, $SSE, $Runs, $Connection),
            'head' => $Head($wire),
            'EOF' => $EOF,
            'lingers' => $Connection->lingering > 0,
            'status' => $Connection->status,
         ];
         $evidence = json_encode($refused);

         yield assert(
            assertion: $refused === [
               'opened' => true,
               'closed' => true,
               'ticked' => 0,
               'hooked' => 1,
               'slot' => 'null',
               'decoded' => false,
               'timers' => 0,
               'head' => true,
               'EOF' => true,
               'lingers' => true,
               'status' => TCPConnections::STATUS_ESTABLISHED,
            ],
            description: "A head write that completes a pending close on an idle writer and lingers tears the stream down at once and leaves the decoder slot and the loop alone: {$evidence}",
         );
      }
      finally {
         foreach ($Streams as $SSE) {
            $SSE->disconnect();
         }
         foreach ($Connections as $Connection) {
            try {
               $Connection->close();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }

         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
      }
   })
);
