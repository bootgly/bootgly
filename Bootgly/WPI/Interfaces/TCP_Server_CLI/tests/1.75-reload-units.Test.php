<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\WS_Server_CLI;


/**
 * A reload's drain, in this process: its pace, and whom it sends away.
 *
 * - The pace: no port of the server answers until its last worker is gone, so
 *   the first pass is due at once — on the loop's next turn, never inside the
 *   signal, which a handler may be dispatching — and the others follow every
 *   quarter of a second. A recycle sheds inside the signal and then once a
 *   second, as before. The loop is a double that notes what it is asked for
 *   and runs nothing: no clock is involved.
 * - Whom: `WS_Server_CLI` closes the connections that never said a word, and
 *   no other. One just opened, one with half a handshake read, one with part
 *   of its first TLS record, one still in its TLS handshake and one with bytes
 *   waiting in its socket are left. A recycle closes none of them, and neither
 *   does a raw TCP server on a reload: there the server may speak first.
 */
return new Test(
   description: 'Reload: the drain passes at once and then every 0.25 s; a WebSocket server sends away the connections that never spoke, and only those',
   skip: function_exists('posix_getppid') === false,
   test: new Assertions(Case: function (): Generator {
      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $Peers = Connections::$Connections;
      $recycling = TCP_Server_CLI::$recycling;
      $draining = TCP_Server_CLI::$draining;
      $segments = Display::$segments;
      $Pairs = [];

      try {
         Display::show(Display::NONE);

         // @@ The pace
         $Paces = [];
         foreach (['reload' => false, 'recycle' => true] as $drain => $alone) {
            $Loop = new class implements Events, Loops, Repeating {
               public bool $loop = true;
               /** @var array<int,array{0:bool,1:Closure}> Whether each one-shot is due now. */
               public array $Deferred = [];
               /** @var array<int,array{0:float,1:Closure}> */
               public array $Repeated = [];

               public function add ($Socket, int $flag, $payload): bool
               {
                  return true;
               }
               public function del ($Socket, int $flag): bool
               {
                  return true;
               }
               public function loop (): void
               {
               }
               public function destroy (): void
               {
               }
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return false;
               }
               public function defer (float|int $deadline, Closure $Callback): int
               {
                  $this->Deferred[] = [is_int($deadline) && $deadline <= hrtime(true), $Callback];

                  return 1;
               }
               public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int
               {
                  $this->Repeated[] = [$interval, $Callback];

                  return 2;
               }
               public function cancel (int $ID): bool
               {
                  return true;
               }
               public function interrupt (Fiber $Fiber, Throwable $Throwable): bool
               {
                  return false;
               }
            };
            $Spy = new class extends TCP_Server_CLI {
               public int $sheds = 0;

               // ! No server: a bare node whose `shed()` is counted
               public function __construct ()
               {
               }

               protected function shed (): void
               {
                  $this->sheds++;
               }
            };
            // ! A worker (its master is another process) with one connection open
            $Worker = new Process('ReloadUnitsDrain', (string) getmypid());
            Closure::bind(function (): void {
               $this->master = posix_getppid();
            }, $Worker, Process::class)();
            Closure::bind(function (Process $Worker): void {
               $this->Process = $Worker;
            }, $Spy, TCP_Server_CLI::class)($Worker);
            TCP_Server_CLI::$Event = $Loop;
            TCP_Server_CLI::$recycling = $alone;
            TCP_Server_CLI::$draining = false;
            $Open = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
            $Open->decoded = null;
            Connections::$Connections = [1 => $Open];

            Closure::bind(fn () => $this->drain(), $Spy, TCP_Server_CLI::class)();
            $Paces[$drain] = [
               'passes inside the signal' => $Spy->sheds,
               'due on the next turn' => array_column($Loop->Deferred, 0),
               'then every' => array_column($Loop->Repeated, 0),
            ];
            foreach ([...$Loop->Deferred, ...$Loop->Repeated] as [, $Pass]) {
               $Pass();
            }
            $Paces[$drain] += ['passes once each task ran' => $Spy->sheds, 'the worker stays' => $Loop->loop];
         }

         // @@ Whom it sends away
         /** The connections a node's `shed()` closed, of a set made for it. */
         $Shed = static function (string $class, bool $reloading) use (&$Pairs): array {
            /** @param array<string,mixed> $state */
            $Open = static function (float $age = 60.0, string $waiting = '', array $state = []) use (&$Pairs): Connection {
               $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($Pair === false) {
                  throw new RuntimeException('Could not open a socket pair.');
               }
               $Pairs[] = $Pair;
               $waiting === '' || fwrite($Pair[1], $waiting);
               $Connection = new class ($Pair[0]) extends Connection {
                  public bool $closed = false;

                  /** @param resource $Socket */
                  public function __construct (mixed &$Socket)
                  {
                     $this->Socket = $Socket;
                     $this->timers = [];
                     $this->status = Connections::STATUS_ESTABLISHED;
                     $this->handshaking = false;
                     $this->writes = 0;
                     $this->expiredWrites = 0;
                  }

                  public function close (): true
                  {
                     $this->closed = true;
                     $this->status = Connections::STATUS_CLOSED;

                     return true;
                  }
               };
               Closure::bind(function () use ($age, $state): void {
                  $this->startedNS = (int) hrtime(true) - (int) ($age * 1_000_000_000);
                  foreach ($state as $property => $value) {
                     $this->{$property} = $value;
                  }
               }, $Connection, Packages::class)();

               return $Connection;
            };
            // ! "Just opened" is a minute ahead of the clock: no pass can take that long
            $Set = [
               'silent for long' => $Open(),
               'silent for long, over TLS' => $Open(state: ['encrypted' => true]),
               'just opened' => $Open(age: -60.0),
               'half a handshake read' => $Open(state: ['readBytes' => 60]),
               'part of its first TLS record here' => $Open(state: ['encrypted' => true, 'expired' => true]),
               'in its TLS handshake' => $Open(state: ['status' => Connections::STATUS_CONNECTING]),
               'its handshake waits in the socket' => $Open(waiting: 'GET / HTTP/1.1'),
               'answered' => $Open(state: ['writes' => 1, 'readBytes' => 200]),
            ];
            Connections::$Connections = array_values($Set);
            $Node = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            Closure::bind(function () use ($reloading): void {
               $this->reloading = $reloading;
            }, $Node, TCP_Server_CLI::class)();
            Closure::bind(fn () => $this->shed(), $Node, $class)();

            // :
            return array_keys(array_filter($Set, static fn (Connection $Connection): bool => $Connection->closed));
         };
         $Closed = [
            'WebSocket, reload' => $Shed(WS_Server_CLI::class, true),
            'WebSocket, recycle' => $Shed(WS_Server_CLI::class, false),
            'raw TCP, reload' => $Shed(TCP_Server_CLI::class, true),
         ];

         // @@ TCP-114: HTTP/2 already-retired zero-stream connection sending
         //    PINGs (fresh writes + readable PING frame) is closed on the next
         //    pass, while an open stream stays and a first-pass fresh connection
         //    still gets its GOAWAY and one pass.
         $MakeH2 = static function (
            bool $retired,
            int $opened,
            int $writes,
            string $waiting = '',
            string $pendingBuffer = '',
            bool $writeRegistered = false
         ) use (&$Pairs): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open a socket pair.');
            }
            $Pairs[] = $Pair;
            $waiting === '' || fwrite($Pair[1], $waiting);
            $Connection = new class ($Pair[0], $writes, $pendingBuffer, $writeRegistered) extends Connection {
               public bool $closed = false;
               public bool $finished = false;

               /** @param resource $Socket */
               public function __construct (mixed &$Socket, int $writes, string $pendingBuffer, bool $writeRegistered)
               {
                  $this->Socket = $Socket;
                  $this->timers = [];
                  $this->status = Connections::STATUS_ESTABLISHED;
                  $this->handshaking = false;
                  $this->writes = $writes;
                  $this->expiredWrites = $writes - 1;
                  $this->used = time();
                  $this->pendingBuffer = $pendingBuffer;
                  $this->writeRegistered = $writeRegistered;
               }

               public function finish (): void
               {
                  $this->finished = true;
               }

               public function close (): true
               {
                  $this->closed = true;
                  $this->status = Connections::STATUS_CLOSED;

                  return true;
               }
            };
            $Decoder = new Decoder_HTTP2;
            Closure::bind(function () use ($Connection, $retired, $opened): void {
               $this->Package = $Connection;
               $this->retired = $retired;
               $this->closing = $retired;
               $this->opened = $opened;
            }, $Decoder, Decoder_HTTP2::class)();
            $Connection->Decoder = $Decoder;

            return [$Connection, $Decoder];
         };
         $pingFrame = "\x00\x00\x08\x06\x00\x00\x00\x00\x0012345678";
         [$H2RetiredPing, $DecRetiredPing] = $MakeH2(retired: true, opened: 0, writes: 5, waiting: $pingFrame);
         [$H2RetiredOpen, $DecRetiredOpen] = $MakeH2(retired: true, opened: 1, writes: 5, waiting: $pingFrame);
         [$H2FirstPass, $DecFirstPass] = $MakeH2(retired: false, opened: 0, writes: 2, waiting: $pingFrame);
         [$H2RetiredPending, $DecRetiredPending] = $MakeH2(retired: true, opened: 0, writes: 5, waiting: $pingFrame, pendingBuffer: 'goaway');
         [$H2RetiredWriteReg, $DecRetiredWriteReg] = $MakeH2(retired: true, opened: 0, writes: 5, waiting: $pingFrame, writeRegistered: true);
         Connections::$Connections = [
            10 => $H2RetiredPing,
            11 => $H2RetiredOpen,
            12 => $H2FirstPass,
            13 => $H2RetiredPending,
            14 => $H2RetiredWriteReg,
         ];
         $HTTPNode = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         Closure::bind(function (): void {
            $this->reloading = true;
         }, $HTTPNode, TCP_Server_CLI::class)();
         Closure::bind(function (): void {
            $this->passed = [10 => 4, 11 => 4, 12 => 1, 13 => 4, 14 => 4];
            $this->shed();
         }, $HTTPNode, HTTP_Server_CLI::class)();
         $H2Shed = [
            'retired zero-stream with PING writes & readable PING closed' => $H2RetiredPing->closed,
            'retired with open stream kept' => $H2RetiredOpen->closed,
            'first-pass fresh connection kept one pass' => $H2FirstPass->closed,
            'first-pass received GOAWAY' => $DecFirstPass->retired,
            'retired zero-stream with pending output kept' => $H2RetiredPending->closed === false && $H2RetiredPending->finished === false,
            'retired zero-stream with writeRegistered kept' => $H2RetiredWriteReg->closed === false && $H2RetiredWriteReg->finished === false,
         ];
      }
      finally {
         Display::show($segments);
         TCP_Server_CLI::$recycling = $recycling;
         TCP_Server_CLI::$draining = $draining;
         Connections::$Connections = $Peers;
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }

      yield new Assertion(description: 'a reload passes on the loop\'s next turn and every 0.25 s; a recycle at once and every second')
         ->expect($Paces, Op::Identical, [
            'reload' => [
               'passes inside the signal' => 0,
               'due on the next turn' => [true],
               'then every' => [0.25],
               'passes once each task ran' => 2,
               'the worker stays' => true,
            ],
            'recycle' => [
               'passes inside the signal' => 1,
               'due on the next turn' => [],
               'then every' => [1.0],
               'passes once each task ran' => 2,
               'the worker stays' => true,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'only a reload of a node whose client speaks first closes the connections that never did')
         ->expect($Closed, Op::Identical, [
            'WebSocket, reload' => ['silent for long', 'silent for long, over TLS'],
            'WebSocket, recycle' => [],
            'raw TCP, reload' => [],
         ])
         ->assert();

      yield new Assertion(description: 'TCP-114: an already-retired zero-stream HTTP/2 connection cannot hold a reload with PING traffic')
         ->expect($H2Shed, Op::Identical, [
            'retired zero-stream with PING writes & readable PING closed' => true,
            'retired with open stream kept' => false,
            'first-pass fresh connection kept one pass' => false,
            'first-pass received GOAWAY' => true,
            'retired zero-stream with pending output kept' => true,
            'retired zero-stream with writeRegistered kept' => true,
         ])
         ->assert();
   })
);
