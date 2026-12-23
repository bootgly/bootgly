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
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;


/**
 * A request belongs to the origin it was made for: its headers may hold credentials of that
 * origin. When the client is pointed at another one, whatever was not answered yet ends there
 * and then, whatever it was waiting for; and a redirect, which points the client at another
 * origin too, still works. An event-driven client is the exception: it keeps what is in flight.
 */
return new Test(
   description: 'It should fail the requests of the previous origin when the client is configured for another one',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];

      // ! The origins, bound before any of them is forked: one knows the port of another. `C` is
      //   another host on the port of `A`, and `T` speaks TLS
      $PEM = (require __DIR__ . '/fixtures/certificate.php')();
      $Listeners = [];
      $ports = [];
      $Pipes = [];
      foreach (['A', 'B', 'C', 'T'] as $name) {
         $address = $name === 'C' ? "127.0.0.2:{$ports['A']}" : '127.0.0.1:0';
         $Listener = stream_socket_server(
            "tcp://{$address}", $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create($name === 'T' ? ['ssl' => ['local_cert' => $PEM]] : [])
         );
         if ($Listener === false) {
            throw new RuntimeException('could not create the mock origin');
         }
         $Listeners[$name] = $Listener;
         $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);
      }

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         foreach ($Listeners as $name => $Listener) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $PID = pcntl_fork();
            if ($Pair === false || $PID === -1) {
               throw new RuntimeException('could not fork the mock origin');
            }
            // @ Child: an origin that reports each target it reads, answers it with its own name
            //   (`/mute` never, `/held` when the parent says so, `/away` with a redirect to `B`)
            //   and keeps every connection
            if ($PID === 0) {
               $Peers = [];
               while (true) {
                  $read = [$Listener, ...$Peers];
                  $write = $except = null;
                  if (@stream_select($read, $write, $except, 20) !== 1 && $read === []) {
                     break;
                  }
                  foreach ($read as $Socket) {
                     if ($Socket === $Listener) {
                        $Peer = stream_socket_accept($Listener);
                        if ($name === 'T' && @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                           continue;
                        }
                        $Peers[] = $Peer;

                        continue;
                     }
                     $input = @fread($Socket, 65_536);
                     if ($input === '' || $input === false) {
                        unset($Peers[array_search($Socket, $Peers, true)]);
                        fclose($Socket);

                        continue;
                     }
                     $target = explode(' ', $input)[1] ?? '?';
                     fwrite($Pair[1], "{$target}\n");
                     if ($target === '/mute') {
                        continue;
                     }
                     if ($target === '/held') {
                        fread($Pair[1], 1);
                     }
                     fwrite($Socket, $target === '/away'
                        ? "HTTP/1.1 307 Away\r\nLocation: http://127.0.0.1:{$ports['B']}/landing\r\nContent-Length: 0\r\n\r\n"
                        : "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n{$name}");
                  }
               }

               posix_kill(posix_getpid(), SIGKILL);
            }

            // @ Parent
            $PIDs[] = $PID;
            fclose($Pair[1]);
            stream_set_blocking($Pair[0], false);
            $Pipes[$name] = $Pair[0];
         }
         foreach ($Listeners as $Listener) {
            fclose($Listener);
         }

         $Point = static function (HTTP_Client_CLI $Client, int $port, int $max = 1, null|array $secure = null): void {
            $Client->configure(new HTTP_Client_CLI\Configs(
               host: '127.0.0.1', port: $port, secure: $secure, pool: ['min' => 0, 'max' => $max]
            ));
         };
         /** A synchronous client that owns its loop. */
         $Dial = static function (int $port, int $max = 1, null|array $secure = null) use ($Point, &$Clients): HTTP_Client_CLI {
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Point($Client, $port, $max, $secure);
            $Client->timeout = 3;
            $Client->maxRetries = 0;
            $Clients[] = $Client;

            return $Client;
         };
         $Show = static fn ($Response): string => "{$Response->code} {$Response->status} {$Response->Body->raw}";
         /** What each origin read since the last call: only the ones that read something. */
         $Read = static fn (): array => array_filter(array_map(
            static fn ($Pipe): string => str_replace("\n", ' ', trim((string) stream_get_contents($Pipe))), $Pipes
         ));

         // # Dispatched on a kept-alive connection, and queued behind it. With its own `Host`, a
         //   request is encoded the same for both origins
         foreach (['' => [], ', own Host' => ['Host' => 'api.example']] as $how => $headers) {
            $Client = $Dial($ports['A']);
            $Client->request('GET', '/warm');
            $Client->batch();
            $Get = $Client->request('GET', '/dispatched', $headers);
            $Post = $Client->request('POST', '/queued', $headers, 'x');
            $Point($Client, $ports['B']);
            // ! Before the drain: nothing of them is left to wait for
            $failed = [$Show($Get), $Show($Post)];
            $Client->drain();
            $Next = $Client->request('GET', '/next');
            $Evidence["pending{$how}"] = [$failed, $Show($Next), $Read()];
         }

         // # Another host on the same port
         $Client = $Dial($ports['A']);
         $Client->request('GET', '/warm');
         $Client->batch();
         $Get = $Client->request('GET', '/dispatched');
         $Post = $Client->request('POST', '/queued', [], 'x');
         $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.2', port: $ports['A']));
         $Client->drain();
         $Next = $Client->request('GET', '/next');
         $Evidence['host'] = [[$Show($Get), $Show($Post)], $Show($Next), $Read()];

         // # An idle connection of the previous origin is closed
         $Client = $Dial($ports['A']);
         $Client->request('GET', '/warm');
         $Point($Client, $ports['B']);
         $Client->request('GET', '/next');
         $Evidence['idle'] = [count($Client->Connections->Connections), $Read()];

         // # TLS to the same origin: with the same options a request not sent yet keeps its way,
         //   with another one it does not
         $loose = ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true];
         foreach (['same TLS' => $loose, 'other TLS' => ['cafile' => $PEM] + $loose] as $scenario => $secure) {
            $Client = $Dial($ports['T'], secure: $loose);
            $Client->request('GET', '/warm');
            $Client->batch();
            $Post = $Client->request('POST', '/dispatched', [], 'x');
            $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $ports['T'], secure: $secure));
            $Client->drain();
            $Evidence[$scenario] = [$Show($Post), $Read()];
         }

         // # The same host and port, now with TLS
         $Client = $Dial($ports['A']);
         $Client->request('GET', '/warm');
         $Client->batch();
         $Get = $Client->request('GET', '/dispatched');
         $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $ports['A'], secure: []));
         $Evidence['TLS'] = [$Show($Get), $Read()];

         // # Waiting for its retry: nobody listens where it was sent
         $Free = stream_socket_server('tcp://127.0.0.1:0');
         $free = (int) substr((string) strrchr((string) stream_socket_get_name($Free, false), ':'), 1);
         fclose($Free);
         $Client = $Dial($free);
         $Client->maxRetries = 1;
         $Client->retryDelay = 0.05;
         $Client->batch();
         $Response = $Client->request('GET', '/retried');
         $Point($Client, $ports['B']);
         $Client->drain();
         $Next = $Client->request('GET', '/next');
         $Evidence['retrying'] = [$Show($Response), $Show($Next), $Read()];

         // # The same with the call waiting for that retry, and no connection open: configured, or
         //   aborted, by a timer of the loop
         foreach (['configure', 'abort'] as $what) {
            pcntl_alarm(5);
            $Client = $Dial($free);
            $Client->maxRetries = 1;
            $Client->retryDelay = 10;
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client, $what, $Point, $ports): void {
               if ($what === 'configure') {
                  $Point($Client, $ports['B']);

                  return;
               }
               $Client->abort();
            });
            $Evidence["retrying, {$what}"] = [$Show($Client->request('GET', '/retried')), $Read()];
            pcntl_alarm(0);
         }

         // # Nothing is pending: the timers of the caller stay in the loop
         pcntl_alarm(5);
         $Client = $Dial($free);
         $fired = false;
         $Client->Event->defer(microtime(true) + 0.05, static function () use ($Client, &$fired): void {
            $fired = true;
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->Event->defer(microtime(true) + 1, static function () use ($Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Point($Client, $ports['B']);
         $Client->Event->loop = true; // @phpstan-ignore-line
         $Client->Event->loop();
         $Evidence['timers'] = $fired;
         pcntl_alarm(0);

         // # The same origin again: a request not sent yet keeps its way, on a connection of the
         //   new pool
         $Client = $Dial($ports['A']);
         $Client->request('GET', '/warm');
         $Client->batch();
         $Post = $Client->request('POST', '/dispatched', [], 'x');
         $Point($Client, $ports['A']);
         $Client->drain();
         $Evidence['same origin'] = [
            $Show($Post), $Read(), count($Client->Pool->busy) + count($Client->Pool->idle), count($Client->Connections->Connections)
         ];

         // # A redirect to the other origin, with a request of an earlier batch still in flight:
         //   the caller stops the loop before the answer
         $Client = $Dial($ports['A'], max: 2);
         $Stop = static function () use ($Client): void {
            $Client->Event->defer(microtime(true) + 0.3, static function () use ($Client): void {
               $Client->Event->loop = false; // @phpstan-ignore-line
            });
         };
         $Client->request('GET', '/warm');
         $Client->batch();
         $Mute = $Client->request('GET', '/mute');
         $Stop();
         $Client->drain();
         $Stop();
         $Response = $Client->request('POST', '/away', [], 'x');
         $Next = $Client->request('GET', '/home');
         $Evidence['redirect'] = [$Show($Mute), $Show($Response), $Show($Next), $Read()];

         // # An event-driven client keeps the request in flight: its answer reaches the callback
         pcntl_alarm(8);
         $Client = $Dial($ports['A']);
         $answers = [];
         $Client->on(Events::ResponseReceive, static function ($Request, $Response) use (&$answers, $Client, $Show): void {
            $answers[] = $Show($Response);
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->request('GET', '/held');
         $Client->connect();
         $log = '';
         $Turn = static function () use (&$Turn, &$log, $Client, $Pipes, $Point, $ports): void {
            $log .= stream_get_contents($Pipes['A']);
            // ? Not read by the origin yet
            if ($log === '') {
               $Client->Event->defer(microtime(true) + 0.01, $Turn);

               return;
            }
            $Point($Client, $ports['B']);
            fwrite($Pipes['A'], 'x');
         };
         $Turn();
         $Client->Event->defer(microtime(true) + 5, static function () use ($Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->Event->loop = true; // @phpstan-ignore-line
         $Client->Event->loop();
         $Turn = null;
         $Evidence['event-driven'] = [$answers, $log];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handler goes: a pending alarm would end the runner
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Alarm);
         unlink($PEM);
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $failed = '0 Connection Failed ';
      $Expected = [
         'pending' => [[$failed, $failed], '200 OK B', ['A' => '/warm', 'B' => '/next']],
         'pending, own Host' => [[$failed, $failed], '200 OK B', ['A' => '/warm', 'B' => '/next']],
         'host' => [[$failed, $failed], '200 OK C', ['A' => '/warm', 'C' => '/next']],
         'idle' => [1, ['A' => '/warm', 'B' => '/next']],
         'same TLS' => ['200 OK T', ['T' => '/warm /dispatched']],
         'other TLS' => [$failed, ['T' => '/warm']],
         'TLS' => [$failed, ['A' => '/warm']],
         'retrying' => [$failed, '200 OK B', ['B' => '/next']],
         'retrying, configure' => [$failed, []],
         'retrying, abort' => [$failed, []],
         'timers' => true,
         'same origin' => ['200 OK A', ['A' => '/warm /dispatched'], 1, 1],
         'redirect' => [$failed, '200 OK B', '200 OK A', ['A' => '/warm /mute /away /home', 'B' => '/landing']],
         'event-driven' => [['200 OK A'], "/held\n"],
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
