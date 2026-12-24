<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Client_CLI\Events;
use Bootgly\WPI\Nodes\WS_Client_CLI\Session;


/**
 * A TLS handshake that fails ends the dial and closes its connection: one failed dial, and one
 * reconnection scheduled for it. Two would double the dials every round, whatever the backoff. A
 * new `connect()` leaves the reconnection of the previous one behind, and `close()` on the session
 * that dropped gives it up, in its hook, during the backoff or while the client dials.
 */
return new Test(
   description: 'It should schedule one reconnection for each dial that fails in the TLS handshake',
   test: function () {
      $PID = 0;
      $dials = [];
      $took = [];
      $closed = 0;
      $ended = 0;
      $given = [];

      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Listener === false || $Pair === false) {
         throw new RuntimeException('could not create the mock server');
      }
      $port = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock server');
         }
         // @ Child: a server that reports each connection and closes it before any handshake
         if ($PID === 0) {
            while (($Peer = @stream_socket_accept($Listener, 20)) !== false) {
               fwrite($Pair[1], '.');
               fclose($Peer);
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         fclose($Listener);
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new Configs(
            host: '127.0.0.1', port: $port, secure: ['verify_peer' => false, 'verify_peer_name' => false],
            reconnect: true, reconnectAttempts: 2, reconnectDelay: 1, reconnectMaxDelay: 1, reconnectTimeout: 10
         ));

         // ! A call that never returns fails the case instead of hanging the runner
         $guard = Timer::add(interval: 8, handler: static function () use ($Client): void {
            $Client->Event->destroy();
         }, persistent: false);
         foreach (['whole', 'left', 'again'] as $campaign) {
            if ($campaign === 'left') {
               // @ The application stops the loop during the backoff
               $Client->Event->defer(microtime(true) + 0.3, static function () use ($Client): void {
                  $Client->Event->loop = false; // @phpstan-ignore-line
               });
            }
            $started = microtime(true);
            $Client->connect('/');
            $took[$campaign] = microtime(true) - $started;
            usleep(20_000);
            $dials[$campaign] = strlen((string) stream_get_contents($Pair[0]));
         }
         if ($guard !== false) {
            Timer::del($guard);
         }

         // @ Without TLS, each connection has a session, which drops. During the second backoff the
         //   first session, replaced since, is closed, and during the third the last one is
         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new Configs(
            host: '127.0.0.1', port: $port,
            reconnect: true, reconnectAttempts: 4, reconnectDelay: 1, reconnectMaxDelay: 1, reconnectTimeout: 10
         ));
         $Dropped = [];
         $Client->on(Events::Disconnected, static function (Session $Session) use ($Client, &$Dropped): void {
            $Dropped[] = $Session;
            $drops = count($Dropped);
            if ($drops > 1) {
               $Client->Event->defer(microtime(true) + 0.3, static function () use ($Dropped, $drops): void {
                  $Dropped[$drops === 2 ? 0 : 2]->close();
               });
            }
         });
         $guard = Timer::add(interval: 8, handler: static function () use ($Client): void {
            $Client->Event->destroy();
         }, persistent: false);
         $started = microtime(true);
         $Client->connect('/');
         $took['closed'] = microtime(true) - $started;
         if ($guard !== false) {
            Timer::del($guard);
         }
         usleep(20_000);
         $closed = strlen((string) stream_get_contents($Pair[0]));

         // @ Given up in the hook of the drop, and while the client dials again, when that dial opens a
         //   connection and when it fails: `connect()` returns, and no session begins
         foreach (['hook', 'dialing', 'dialing, failed'] as $moment) {
            $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
            $Client->configure(new Configs(
               host: 'ws.test', port: $port,
               reconnect: true, reconnectAttempts: 2, reconnectDelay: 1, reconnectMaxDelay: 1, reconnectTimeout: 10
            ));
            $lookups = 0;
            $sessions = 0;
            $Client->Resolution = static function () use ($Client, $moment, &$lookups): array {
               if (++$lookups === 2 && $moment !== 'hook') {
                  $Client->Session->close();
               }

               return $lookups === 1 || $moment !== 'dialing, failed' ? ['127.0.0.1'] : [];
            };
            $Client->on(Events::Disconnected, static function (Session $Session) use ($moment, &$sessions): void {
               $sessions++;
               if ($moment === 'hook') {
                  $Session->close();
               }
            });
            $guard = Timer::add(interval: 6, handler: static function () use ($Client): void {
               $Client->Event->destroy();
            }, persistent: false);
            $started = microtime(true);
            $Client->connect('/');
            $given[$moment] = [$lookups, $sessions, microtime(true) - $started < 1.9, $Client->Session->closing];
            if ($guard !== false) {
               Timer::del($guard);
            }
         }
         usleep(20_000);
         stream_get_contents($Pair[0]);

         // @ The session of an earlier call, which ended during the backoff, ends nothing in a new
         //   one, whose handshakes fail: every attempt is made
         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new Configs(host: '127.0.0.1', port: $port, reconnect: true));
         $Client->on(Events::Disconnected, static function () use ($Client): void {
            $Client->Event->defer(microtime(true) + 0.05, static function () use ($Client): void {
               $Client->Event->loop = false; // @phpstan-ignore-line
            });
         });
         $Client->connect('/');
         $Client->configure(new Configs(
            host: '127.0.0.1', port: $port, secure: ['verify_peer' => false, 'verify_peer_name' => false],
            reconnect: true, reconnectAttempts: 2, reconnectDelay: 1, reconnectMaxDelay: 1, reconnectTimeout: 10
         ));
         $Client->Event->defer(microtime(true) + 0.3, $Client->Session->close(...));
         $guard = Timer::add(interval: 6, handler: static function () use ($Client): void {
            $Client->Event->destroy();
         }, persistent: false);
         $Client->connect('/');
         if ($guard !== false) {
            Timer::del($guard);
         }
         usleep(20_000);
         $given['another call'] = strlen((string) stream_get_contents($Pair[0])) - 1;

         // @ On the shared loop of `open()` no reconnection waits: closing a session that dropped, in
         //   its hook, leaves the loop to the other clients
         for ($index = 0; $index < 2; $index++) {
            $Shared = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
            $Shared->configure(new Configs(host: '127.0.0.1', port: $port, reconnect: true));
            $Shared->on(Events::Disconnected, static function (Session $Session) use (&$ended): void {
               $ended++;
               $Session->close();
            });
            $Shared->open('/');
         }
         WS_Client_CLI::run();
      }
      finally {
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      // : The first dial and the two attempts, a second apart
      yield assert(
         assertion: $dials === ['whole' => 3, 'left' => 1, 'again' => 3],
         description: "One dial for each attempt: " . json_encode($dials)
      );
      yield assert(
         assertion: $took['whole'] > 1.5 && $took['again'] > 1.5,
         description: "The attempts are spent one at a time: " . json_encode($took)
      );
      yield assert(
         assertion: $closed === 3 && $took['closed'] < 5,
         description: "close() on the session that dropped, and on no other, gives the reconnection up: {$closed} dials, "
            . json_encode($took)
      );
      yield assert(
         assertion: $given === [
            'hook' => [1, 1, true, true], 'dialing' => [2, 1, true, true], 'dialing, failed' => [2, 1, true, true],
            'another call' => 3
         ],
         description: "Given up, in the hook and while the client dials: " . json_encode($given)
      );
      yield assert(
         assertion: $ended === 2,
         description: "Both clients of a shared loop saw their session drop: {$ended}"
      );
   }
);
