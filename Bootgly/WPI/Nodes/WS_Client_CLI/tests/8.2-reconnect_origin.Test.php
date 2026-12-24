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


/**
 * The URI and the headers given to `connect()`, credentials included, are for the origin the
 * client had then: after an abrupt drop they go back to that one, or nowhere.
 */
return new Test(
   description: 'It should not reconnect to another origin with the headers of the previous one',
   test: function () {
      $Evidence = ['error' => ''];
      $PID = 0;

      $Listeners = [];
      $ports = [];
      foreach (['A', 'B'] as $name) {
         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('could not create the mock origins');
         }
         $Listeners[$name] = $Listener;
         $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);
      }
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('could not create the mock origins');
      }

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origins');
         }
         // @ Child: the origins report the credential of each upgrade and accept it. When the
         //   parent says so, every session is dropped with no close frame
         if ($PID === 0) {
            $Peers = [];
            while (true) {
               $read = [...array_values($Listeners), $Pair[1], ...array_column($Peers, 1)];
               $write = $except = null;
               if ((int) @stream_select($read, $write, $except, 20) === 0) {
                  break;
               }
               foreach ($read as $Socket) {
                  $name = array_search($Socket, $Listeners, true);
                  if ($name !== false) {
                     $Peer = stream_socket_accept($Socket);
                     $Peers[(int) $Peer] = [$name, $Peer];

                     continue;
                  }
                  $input = @fread($Socket, 65_536);
                  if ($Socket === $Pair[1]) {
                     foreach ($Peers as [, $Peer]) {
                        fclose($Peer);
                     }
                     $Peers = [];

                     break;
                  }
                  if (preg_match('/^Sec-WebSocket-Key: (\S+)/mi', (string) $input, $key) !== 1) {
                     unset($Peers[(int) $Socket]);
                     fclose($Socket);

                     continue;
                  }
                  preg_match('/^Authorization: (\S+)/mi', (string) $input, $credential);
                  $accept = base64_encode(sha1("{$key[1]}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));
                  fwrite($Pair[1], "{$Peers[(int) $Socket][0]}:{$credential[1]} ");
                  fwrite($Socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         foreach ($Listeners as $Listener) {
            fclose($Listener);
         }
         fclose($Pair[1]);
         $Pipe = $Pair[0];
         stream_set_blocking($Pipe, false);

         $Point = static function (WS_Client_CLI $Client, string $origin, string $host = '127.0.0.1', bool $reconnect = true) use ($ports): void {
            $Client->configure(new Configs(
               host: $host, port: $ports[$origin], compression: false, closeTimeout: 1,
               reconnect: $reconnect, reconnectAttempts: 2, reconnectTimeout: 4
            ));
         };
         /** Connect to `A`: `$Connected` is called with the number of the session, `$Dropped` after each drop. */
         $Run = static function (Closure $Connected, null|Closure $Dropped = null, null|Closure $Resolution = null) use ($Point, $Pipe): array {
            $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
            $sessions = 0;
            $Client->on(Events::Connected, static function () use ($Client, $Connected, $Pipe, &$sessions): void {
               $Connected($Client, ++$sessions);
               fwrite($Pipe, 'x');
            });
            $Client->on(Events::Disconnected, static function () use ($Client, $Dropped): void {
               if ($Dropped !== null) {
                  $Dropped($Client);
               }
            });
            if ($Resolution !== null) {
               $Client->Resolution = static fn (): array => $Resolution($Client);
            }
            $Point($Client, 'A', $Resolution === null ? '127.0.0.1' : 'origin.test');

            // ! A call that never returns fails the case instead of hanging the runner. On the
            //   static timer: the one of the loop goes with it when the campaign ends
            $guard = Timer::add(interval: 8, handler: static function () use ($Client): void {
               $Client->Event->destroy();
            }, persistent: false);
            $started = microtime(true);
            $connected = $Client->connect('/private', ['Authorization' => 'of-A']) !== false;
            // ! The first backoff lasts one second, the second one two more
            $ended = microtime(true) - $started < 2.5;
            if ($guard !== false) {
               Timer::del($guard);
            }

            return [$connected, $ended, trim((string) stream_get_contents($Pipe)), $Client];
         };

         // # Configured with the session open; the client goes on with the other origin when it is
         //   asked to
         $result = $Run(static fn (WS_Client_CLI $Client, int $session) => $Point($Client, 'B', reconnect: $session === 1));
         $Client = array_pop($result);
         $Evidence['open'] = $result;
         $Client->connect('/public', ['Authorization' => 'of-B']);
         $Evidence['connected again'] = trim((string) stream_get_contents($Pipe));

         // # Configured between the drop and the next dial
         $Evidence['waiting'] = array_slice($Run(static function (): void {}, static function (WS_Client_CLI $Client) use ($Point): void {
            $Client->Event->defer(microtime(true) + 0.1, static fn () => $Point($Client, 'B'));
         }), 0, 3);

         // # Configured while the first dial waits for its name
         $Evidence['dialing'] = array_slice($Run(static function (): void {}, null, static function (WS_Client_CLI $Client) use ($Point): array {
            $Point($Client, 'B');

            return ['127.0.0.1'];
         }), 0, 3);

         // # Configured, as by a signal handler, between the request and its dial: that request is not
         //   for the origin dialed
         $Client = new class (WS_Client_CLI::MODE_TEST) extends WS_Client_CLI {
            public null|Closure $Launched = null;

            protected function launch (null|object $Cargo = null)
            {
               if ($this->Launched !== null) {
                  ($this->Launched)();
               }

               return parent::launch($Cargo);
            }
         };
         $Point($Client, 'A');
         $Client->Launched = static fn () => $Point($Client, 'B');
         $Evidence['armed'] = [$Client->connect('/private', ['Authorization' => 'of-A']), trim((string) stream_get_contents($Pipe))];

         // # The same origin, with another option: it reconnects
         $Evidence['same origin'] = array_slice(
            $Run(static fn (WS_Client_CLI $Client, int $session) => $Point($Client, 'A', reconnect: $session === 1)), 0, 3
         );
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $Expected = [
         'open' => [true, true, 'A:of-A'],
         'connected again' => 'B:of-B',
         'waiting' => [true, true, 'A:of-A'],
         'dialing' => [false, true, ''],
         'armed' => [false, ''],
         'same origin' => [true, true, 'A:of-A A:of-A'],
      ];

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "Every scenario ran: {$Evidence['error']}"
      );

      foreach ($Expected as $scenario => $expected) {
         yield assert(
            assertion: ($Evidence[$scenario] ?? null) === $expected,
            description: "{$scenario}: " . json_encode($Evidence[$scenario] ?? null)
         );
      }
   }
);
