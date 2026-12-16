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
use Bootgly\WPI\Connections\Drain;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Edge-triggered hang-up and `ReadHangUp` handling (OL-POLL-1 Phases 2 & 3):
 *
 * (a) Request + `shutdown(WR)` in one write to a `Drain` owner (short read
 *     claims `drained = true`): `ReadHangUp` suppresses Stage 2 exemption, so
 *     the loop re-arms and the owner observes EOF in < 100 ms;
 * (b) RST (`SO_LINGER` 0) with unread data AND without unread data → owner
 *     observes EOF/error promptly (< 100 ms) and detaches cleanly;
 * (c) 50 iterations of request + `shutdown(WR)` on loopback TCP → all 50
 *     close cleanly with 0 sockets left in `CLOSE_WAIT` (port of `fin-probe`).
 */
return new Test(
   description: 'Poll ET: request+FIN delivers EOF < 100 ms, RST handled, and 50 iterations leave 0 CLOSE_WAIT',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Sockets = [];
      $tcpListener = static function () use (&$Sockets): mixed {
         $Srv = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $msg,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 128]])
         );
         if ($Srv === false) {
            throw new RuntimeException("Could not bind loopback listener: {$msg}");
         }
         $Sockets[] = $Srv;

         return $Srv;
      };
      $closeWaitCount = static function (int $port): int {
         $hexPort = sprintf('%04X', $port);
         $table = @file_get_contents('/proc/net/tcp');
         if ($table === false) {
            return 0;
         }
         $count = 0;
         foreach (explode("\n", $table) as $line) {
            $cols = preg_split('/\s+/', trim($line));
            if (is_array($cols) === false || count($cols) < 4) {
               continue;
            }
            // ! Column 1 = local_address (IP:PORT), Column 3 = st (`08` = TCP_CLOSE_WAIT)
            if (str_ends_with($cols[1], ":{$hexPort}") && $cols[3] === '08') {
               $count++;
            }
         }

         return $count;
      };

      try {
         // # (a) Request + shutdown(WR) in one burst → Drain owner observes EOF in < 100 ms
         $Srv = $tcpListener();
         $addr = (string) stream_socket_get_name($Srv, false);
         $Client = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
         $Peer = stream_socket_accept($Srv, 2.0);
         if ($Client === false || $Peer === false) {
            throw new RuntimeException('Could not establish TCP pair for (a).');
         }
         $Sockets[] = $Client;
         $Sockets[] = $Peer;
         stream_set_blocking($Peer, false);
         stream_set_read_buffer($Peer, 0);

         $Loop = new Poll($Connections);
         $OwnerA = new class ($Loop) implements Drain {
            public bool $drained = false;
            public string $got = '';
            public bool $sawEof = false;
            public int $calls = 0;
            private Poll $Loop;
            public function __construct (Poll $Loop) { $this->Loop = $Loop; }
            public function reading (mixed $Socket): void
            {
               $this->calls++;
               $chunk = @fread($Socket, 65_536);
               if ($chunk === '' || $chunk === false) {
                  if (feof($Socket)) {
                     $this->sawEof = true;
                     $this->Loop->del($Socket, Poll::EVENT_READ);
                     $this->Loop->loop = false;
                  }
                  $this->drained = true;

                  return;
               }
               $this->got .= $chunk;
               // ! Short read claims drained=true — only ReadHangUp keeps EOF from stalling!
               $this->drained = strlen($chunk) < 65_536;
            }
         };
         $Loop->add($Peer, Poll::EVENT_READ, $OwnerA);
         fwrite($Client, "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
         stream_socket_shutdown($Client, STREAM_SHUT_WR);

         $started = hrtime(true);
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $elapsedMs = (hrtime(true) - $started) / 1e6;
         $Loop->destroy();

         yield assert(
            assertion: $OwnerA->got === "GET / HTTP/1.1\r\nHost: x\r\n\r\n"
               && $OwnerA->sawEof === true
               && $elapsedMs < 100.0,
            description: sprintf(
               '(a) Request + shutdown(WR) delivers EOF to Drain owner in < 100 ms — got=%d bytes, eof=%s, calls=%d, elapsed=%.1f ms',
               strlen($OwnerA->got),
               var_export($OwnerA->sawEof, true),
               $OwnerA->calls,
               $elapsedMs
            )
         );

         // # (b) RST with unread data AND RST without unread data → observed in < 100 ms
         $rstCase = static function (bool $withData) use ($Srv, $addr, $Connections, &$Sockets): array {
            $Client = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
            $Peer = stream_socket_accept($Srv, 2.0);
            if ($Client === false || $Peer === false) {
               throw new RuntimeException('Could not establish TCP pair for RST.');
            }
            $Sockets[] = $Client;
            $Sockets[] = $Peer;
            stream_set_blocking($Peer, false);
            stream_set_read_buffer($Peer, 0);

            $Loop = new Poll($Connections);
            $Owner = new class ($Loop) implements Drain {
               public bool $drained = false;
               public string $got = '';
               public bool $closed = false;
               private Poll $Loop;
               public function __construct (Poll $Loop) { $this->Loop = $Loop; }
               public function reading (mixed $Socket): void
               {
                  $chunk = @fread($Socket, 65_536);
                  if ($chunk === '' || $chunk === false) {
                     $this->closed = true;
                     $this->Loop->del($Socket, Poll::EVENT_READ);
                     $this->Loop->loop = false;
                     $this->drained = true;

                     return;
                  }
                  $this->got .= $chunk;
                  $this->drained = strlen($chunk) < 65_536;
               }
            };
            $Loop->add($Peer, Poll::EVENT_READ, $Owner);

            if ($withData) {
               fwrite($Client, 'before-rst');
               usleep(5_000);
            }
            // ! Trigger TCP RST via SO_LINGER {onoff=1, linger=0}
            if (function_exists('socket_import_stream')) {
               $Raw = socket_import_stream($Client);
               if ($Raw !== false) {
                  socket_set_option($Raw, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
               }
            }
            fclose($Client);

            $started = hrtime(true);
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $ms = (hrtime(true) - $started) / 1e6;
            $Loop->destroy();
            @fclose($Peer);

            return [$Owner->closed, $Owner->got, $ms];
         };

         [$rstEmptyClosed, $rstEmptyGot, $rstEmptyMs] = $rstCase(false);
         [$rstDataClosed, $rstDataGot, $rstDataMs] = $rstCase(true);

         yield assert(
            assertion: $rstEmptyClosed === true && $rstEmptyMs < 100.0
               && $rstDataClosed === true && $rstDataMs < 100.0,
            description: '(b) RST without and with unread data observed promptly (< 100 ms) — observed: '
               . json_encode([
                  'empty' => [$rstEmptyClosed, $rstEmptyMs],
                  'data' => [$rstDataClosed, $rstDataGot, $rstDataMs],
               ])
         );

         // # (c) 50 iterations of request + shutdown(WR) → 0/50 left in CLOSE_WAIT
         $Srv50 = $tcpListener();
         $addr50 = (string) stream_socket_get_name($Srv50, false);
         $port50 = (int) substr($addr50, (int) strrpos($addr50, ':') + 1);
         stream_set_blocking($Srv50, false);

         $State50 = new class {
            public int $closed = 0;
            public int $replied = 0;
         };
         $Acceptor50 = new class ($Srv50, $State50) implements Connections {
            /** @var resource */
            private mixed $Listener;
            private object $State;
            public null|Poll $Loop = null;
            /** @param resource $Listener */
            public function __construct (mixed $Listener, object $State)
            {
               $this->Listener = $Listener;
               $this->State = $State;
            }
            public function connect (): bool
            {
               $any = false;
               while (($Peer = @stream_socket_accept($this->Listener, 0)) !== false) {
                  $any = true;
                  stream_set_blocking($Peer, false);
                  stream_set_read_buffer($Peer, 0);
                  $Owner = new class ($this->Loop, $this->State) implements Drain {
                     public bool $drained = false;
                     private null|Poll $Loop;
                     private object $State;
                     public function __construct (null|Poll $Loop, object $State)
                     {
                        $this->Loop = $Loop;
                        $this->State = $State;
                     }
                     public function reading (mixed $Socket): void
                     {
                        $chunk = @fread($Socket, 65_536);
                        if ($chunk === '' || $chunk === false) {
                           if (feof($Socket)) {
                              $this->Loop?->del($Socket, Poll::EVENT_READ);
                              @fclose($Socket);
                              $this->State->closed++;
                              if ($this->State->closed >= 50 && $this->Loop !== null) {
                                 $this->Loop->loop = false;
                              }
                           }
                           $this->drained = true;

                           return;
                        }
                        @fwrite($Socket, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
                        $this->State->replied++;
                        $this->drained = strlen($chunk) < 65_536;
                     }
                  };
                  $this->Loop?->add($Peer, Poll::EVENT_READ, $Owner);
               }

               return $any;
            }
         };

         $Loop50 = new Poll($Acceptor50);
         $Acceptor50->Loop = $Loop50;
         $Loop50->add($Srv50, Poll::EVENT_CONNECT, true);

         // ! Open 50 clients, each writes request + shutdown(WR) immediately
         $Clients50 = [];
         for ($i = 0; $i < 50; $i++) {
            $C = stream_socket_client("tcp://{$addr50}", $ec, $em, 2.0);
            if ($C !== false) {
               fwrite($C, "GET /{$i} HTTP/1.1\r\nHost: x\r\n\r\n");
               stream_socket_shutdown($C, STREAM_SHUT_WR);
               stream_set_blocking($C, false);
               $Clients50[] = $C;
               $Sockets[] = $C;
            }
         }

         $Loop50->defer(microtime(true) + 2.0, static function () use ($Loop50): void {
            $Loop50->loop = false;
         });
         $Loop50->loop();
         $closeWaits = $closeWaitCount($port50);
         $scanning50 = $Loop50->edge && $Loop50->scanning;
         $Loop50->destroy();
         foreach ($Clients50 as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }

         yield assert(
            assertion: $State50->replied === 50
               && $State50->closed === 50
               && $closeWaits === 0
               && $scanning50 === false,
            description: "(c) 50 request+FIN iterations close all 50 sockets with 0 CLOSE_WAIT and scanning=false — observed replied={$State50->replied}, closed={$State50->closed}, close_wait={$closeWaits}"
         );
      }
      finally {
         foreach ($Sockets as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
      }
   }
);
