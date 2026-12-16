<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Edge-triggered listener readiness and harvest rearm (OL-POLL-1 Phase 2):
 *
 * (a) 200 queued TCP connects with no new SYN → all 200 accepted by an
 *     `Acceptor` draining at most 64 per pass, in <= ceil(200/64) + 1 passes;
 * (b) Multi-listener burst (2 listeners, 80 queued each) → all 160 accepted
 *     across rotated passes without starving either listener;
 * (c) Non-`Acceptor` accepting 1 connection per `connect()` → all queued
 *     clients accepted with no new SYN;
 * (d) Ceiling stop (handshake/capacity limit): while at the ceiling, the
 *     listener re-arms each pass and resumes accepting once the ceiling clears.
 */
return new Test(
   description: 'Poll ET: listener accepts 200-client backlog, multi-listener, non-Acceptor, and ceiling recovery',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Clients = [];
      $Accepted = [];
      $Listeners = [];

      $bind = static function () use (&$Listeners): mixed {
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0',
            $code,
            $msg,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 512]])
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind loopback listener: {$msg}");
         }
         stream_set_blocking($Listener, false);
         $Listeners[] = $Listener;

         return $Listener;
      };
      $dial = static function (string $address, int $count) use (&$Clients): void {
         for ($i = 0; $i < $count; $i++) {
            $Client = @stream_socket_client(
               "tcp://{$address}",
               $code,
               $msg,
               2.0,
               STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
            );
            if ($Client !== false) {
               $Clients[] = $Client;
            }
         }
         // ! Let loopback SYN/ACK complete before the loop enters
         usleep(50_000);
      };

      try {
         // # (a) 200 queued connects, Acceptor budget 64/pass → all 200 in <= ceil(200/64) + 1 passes
         $L1 = $bind();
         $addr1 = (string) stream_socket_get_name($L1, false);
         $BatchAcceptor = new class ($Accepted) implements Connections, Acceptor {
            public int $calls = 0;
            public int $accepted = 0;
            /** @var array<int,resource> */
            private array $Pool;
            public null|Poll $Loop = null;
            /** @param array<int,resource> $Pool */
            public function __construct (array &$Pool)
            {
               $this->Pool = &$Pool;
            }
            public function connect (): bool { return false; }
            /** @param array<int,resource> $batch */
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $this->calls++;
               $got = 0;
               while ($got < 64) {
                  $Peer = @stream_socket_accept($Socket, 0);
                  if ($Peer === false) {
                     break;
                  }
                  $this->Pool[] = $Peer;
                  $this->accepted++;
                  $got++;
                  if ($this->accepted >= 200 && $this->Loop !== null) {
                     $this->Loop->loop = false;
                  }
               }

               return $got > 0;
            }
         };
         $Loop = new Poll($BatchAcceptor);
         $BatchAcceptor->Loop = $Loop;
         $Loop->add($L1, Poll::EVENT_CONNECT, true);
         $dial($addr1, 200);
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $scanningA = $Loop->edge && $Loop->scanning;
         $Loop->destroy();

         $maxPasses = (int) ceil(200 / 64) + 1;
         yield assert(
            assertion: $BatchAcceptor->accepted === 200
               && $BatchAcceptor->calls <= $maxPasses
               && $scanningA === false,
            description: "(a) 200 queued connects accepted in <= {$maxPasses} passes with scanning=false — observed accepted={$BatchAcceptor->accepted}, calls={$BatchAcceptor->calls}"
         );

         // # (b) Multi-listener burst: 2 listeners, 80 queued each → all 160 accepted
         $M1 = $bind();
         $M2 = $bind();
         $addrM1 = (string) stream_socket_get_name($M1, false);
         $addrM2 = (string) stream_socket_get_name($M2, false);
         $MultiAcceptor = new class ($Accepted) implements Connections, Acceptor {
            /** @var array<int,int> */
            public array $perListener = [];
            public int $total = 0;
            /** @var array<int,resource> */
            private array $Pool;
            public null|Poll $Loop = null;
            /** @param array<int,resource> $Pool */
            public function __construct (array &$Pool)
            {
               $this->Pool = &$Pool;
            }
            public function connect (): bool { return false; }
            /** @param array<int,resource> $batch */
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $id = (int) $Socket;
               $got = 0;
               $cap = max(1, intdiv(64, max(1, $share)));
               while ($got < $cap) {
                  $Peer = @stream_socket_accept($Socket, 0);
                  if ($Peer === false) {
                     break;
                  }
                  $this->Pool[] = $Peer;
                  $this->perListener[$id] = ($this->perListener[$id] ?? 0) + 1;
                  $this->total++;
                  $got++;
                  if ($this->total >= 160 && $this->Loop !== null) {
                     $this->Loop->loop = false;
                  }
               }

               return $got > 0;
            }
         };
         $Loop = new Poll($MultiAcceptor);
         $MultiAcceptor->Loop = $Loop;
         $Loop->add($M1, Poll::EVENT_CONNECT, true);
         $Loop->add($M2, Poll::EVENT_CONNECT, true);
         $dial($addrM1, 80);
         $dial($addrM2, 80);
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: ($MultiAcceptor->perListener[(int) $M1] ?? 0) === 80
               && ($MultiAcceptor->perListener[(int) $M2] ?? 0) === 80,
            description: '(b) Multi-listener burst accepts 80 + 80 queued connects with no new SYN — observed: '
               . json_encode($MultiAcceptor->perListener)
         );

         // # (c) Non-Acceptor accepting 1 client per connect() → all 25 accepted
         $L3 = $bind();
         $addr3 = (string) stream_socket_get_name($L3, false);
         $SingleConnections = new class ($L3, $Accepted) implements Connections {
            public int $accepted = 0;
            /** @var resource */
            private mixed $Listener;
            /** @var array<int,resource> */
            private array $Pool;
            public null|Poll $Loop = null;
            /**
             * @param resource $Listener
             * @param array<int,resource> $Pool
             */
            public function __construct (mixed $Listener, array &$Pool)
            {
               $this->Listener = $Listener;
               $this->Pool = &$Pool;
            }
            public function connect (): bool
            {
               $Peer = @stream_socket_accept($this->Listener, 0);
               if ($Peer === false) {
                  return false;
               }
               $this->Pool[] = $Peer;
               $this->accepted++;
               if ($this->accepted >= 25 && $this->Loop !== null) {
                  $this->Loop->loop = false;
               }

               return true;
            }
         };
         $Loop = new Poll($SingleConnections);
         $SingleConnections->Loop = $Loop;
         $Loop->add($L3, Poll::EVENT_CONNECT, true);
         $dial($addr3, 25);
         $Loop->defer(microtime(true) + 2.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $SingleConnections->accepted === 25,
            description: "(c) Non-Acceptor (1 accept/connect) drains all 25 queued clients — observed: {$SingleConnections->accepted}"
         );

         // # (d) Capacity/handshake ceiling stop → remainder accepted once ceiling clears
         $L4 = $bind();
         $addr4 = (string) stream_socket_get_name($L4, false);
         $Capped = new class ($L4, $Accepted) implements Connections {
            public bool $blocked = true;
            public int $blockedPasses = 0;
            public int $accepted = 0;
            /** @var resource */
            private mixed $Listener;
            /** @var array<int,resource> */
            private array $Pool;
            public null|Poll $Loop = null;
            /**
             * @param resource $Listener
             * @param array<int,resource> $Pool
             */
            public function __construct (mixed $Listener, array &$Pool)
            {
               $this->Listener = $Listener;
               $this->Pool = &$Pool;
            }
            public function connect (): bool
            {
               if ($this->blocked) {
                  $this->blockedPasses++;
                  // ! Clear the ceiling after 3 passes without any new SYN
                  if ($this->blockedPasses >= 3) {
                     $this->blocked = false;
                  }

                  return false;
               }
               $Peer = @stream_socket_accept($this->Listener, 0);
               if ($Peer === false) {
                  return false;
               }
               $this->Pool[] = $Peer;
               $this->accepted++;
               if ($this->accepted >= 10 && $this->Loop !== null) {
                  $this->Loop->loop = false;
               }

               return true;
            }
         };
         $Loop = new Poll($Capped);
         $Capped->Loop = $Loop;
         $Loop->add($L4, Poll::EVENT_CONNECT, true);
         $dial($addr4, 10);
         $Loop->defer(microtime(true) + 2.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $Capped->blockedPasses >= 3 && $Capped->accepted === 10,
            description: '(d) Listener re-arms while blocked by ceiling and drains all 10 queued clients once cleared — observed: '
               . json_encode([$Capped->blockedPasses, $Capped->accepted])
         );
      }
      finally {
         foreach ($Clients as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
         foreach ($Accepted as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
         foreach ($Listeners as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
      }
   }
);
