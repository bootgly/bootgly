<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Events;


return new Test(
   description: 'It should give up reconnecting to a dead port once the reconnect budget expires (unlimited attempts)',
   test: new Assertions(Case: function (): Generator {
      // ! Reserve a guaranteed-dead ephemeral port across both legs without
      //   listening on it: an unbound-listen TCP socket blocks concurrent
      //   parallel CI suites from binding the same port (EADDRINUSE) while
      //   every connect() receives an immediate ECONNREFUSED RST.
      $Guard = null;
      $port = 8199;
      if (function_exists('socket_create')) {
         $SocketGuard = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         if ($SocketGuard !== false && @socket_bind($SocketGuard, '127.0.0.1', 0)) {
            $addr = '';
            $bound = 0;
            if (@socket_getsockname($SocketGuard, $addr, $bound) && $bound > 0) {
               $Guard = $SocketGuard;
               $port = $bound;
            }
            else {
               socket_close($SocketGuard);
            }
         }
         else if ($SocketGuard !== false) {
            socket_close($SocketGuard);
         }
      }
      if ($Guard === null) {
         $Probe = stream_socket_server('tcp://127.0.0.1:0');
         if ($Probe !== false) {
            $name = (string) stream_socket_get_name($Probe, false);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            fclose($Probe);
         }
      }

      try {
         $disconnected = 0;

         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new WS_Client_CLI\Configs(
            host: '127.0.0.1',
            port: $port,
            compression: false,
            reconnect: true,
            reconnectAttempts: 0,   // unlimited — only the budget below can stop the loop
            reconnectDelay: 1,
            reconnectTimeout: 2,    // total campaign budget (seconds)
            handshakeTimeout: 1
         ));
         $Client->on(Events::Disconnected, function ($Session) use (&$disconnected) {
            $disconnected++;
         });

         $started = (int) hrtime(true);
         $Socket = $Client->connect('/');
         $elapsed = ((int) hrtime(true) - $started) / 1_000_000_000;

         yield new Assertion(description: sprintf('connect() returned — the reconnect loop did not hang (%.3fs)', $elapsed))
            ->expect($elapsed < 10.0)
            ->to->be(true)
            ->assert();

         yield new Assertion(description: sprintf('the campaign ran at least its budget before giving up (%.3fs)', $elapsed))
            ->expect($elapsed >= 2.0)
            ->to->be(true)
            ->assert();

         // ! A refused dial never establishes a connection, so it never opens a
         //   Session: connect() reports the failure by returning false, and no
         //   Disconnected hook fires for a peer that was never connected.
         yield new Assertion(description: 'the campaign gave up and reported the failure to the caller')
            ->expect($Socket)
            ->to->be(false)
            ->assert();

         yield new Assertion(description: 'a dial that never connected fires no Disconnected hook')
            ->expect($disconnected)
            ->to->be(0)
            ->assert();

         // @ Regression (wall-clock second boundary): starting attempt 0 inside
         //   [0.950, 0.985) of a wall-clock second with 60 ms attempt-1 latency
         //   crosses into time() + 2 at ~1.06 s (< 2.0 s) — must NOT truncate a
         //   2 s monotonic budget to ~1.06 s.
         $Boundary = new class (WS_Client_CLI::MODE_TEST) extends WS_Client_CLI {
            // * Data
            public int $startedAt = 0;

            protected function retry (): void
            {
               if ($this->attempt === 0) {
                  $alignDeadline = (int) hrtime(true) + 5_000_000_000;
                  while ((int) hrtime(true) < $alignDeadline) {
                     $now = microtime(true);
                     $frac = $now - floor($now);
                     if ($frac >= 0.950 && $frac < 0.985) {
                        break;
                     }
                     $wait = ($frac < 0.950 ? 0.950 - $frac : (1.0 - $frac) + 0.950) * 1_000_000;
                     usleep($wait > 2_000 ? (int) ($wait - 1_000) : 500);
                  }
                  $this->startedAt = (int) hrtime(true);
               }
               else if ($this->attempt === 1) {
                  usleep(60_000);
               }

               parent::retry();
            }
         };
         $Boundary->configure(new WS_Client_CLI\Configs(
            host: '127.0.0.1',
            port: $port,
            compression: false,
            reconnect: true,
            reconnectAttempts: 0,
            reconnectDelay: 1,
            reconnectTimeout: 2,
            handshakeTimeout: 1
         ));

         $BoundarySocket = $Boundary->connect('/');
         $boundaryElapsed = ((int) hrtime(true) - $Boundary->startedAt) / 1_000_000_000;

         yield new Assertion(description: sprintf('a campaign starting near a wall-clock second boundary honors its full 2s monotonic budget (%.3fs)', $boundaryElapsed))
            ->expect($BoundarySocket === false && $boundaryElapsed >= 2.0 && $boundaryElapsed < 10.0)
            ->to->be(true)
            ->assert();
      }
      finally {
         if ($Guard !== null) {
            socket_close($Guard);
         }
      }
   })
);
