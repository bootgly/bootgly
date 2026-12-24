<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;


/**
 * A request whose connection is still opening is in no pending map: `abort()` abandons it all the
 * same. It never reaches the origin, its call ends with code 0, and the client goes on: a request
 * made while the abandoned dial still waits is sent, whenever that dial ends.
 */
return new Test(
   description: 'It should abandon a request whose connection is still opening',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $PID = 0;

      // ! One origin on two ports: plain and TLS
      $PEM = (require __DIR__ . '/fixtures/certificate.php')();
      $Plain = stream_socket_server('tcp://127.0.0.1:0');
      $Safe = stream_socket_server(
         'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         stream_context_create(['ssl' => ['local_cert' => $PEM]])
      );
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Plain === false || $Safe === false || $Pair === false) {
         throw new RuntimeException('could not create the mock origin');
      }
      [$plain, $safe] = array_map(
         static fn ($Listener): int => (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1),
         [$Plain, $Safe]
      );

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origin');
         }
         // @ Child: reports each request it reads and answers it; `/away` with a redirect to a name
         if ($PID === 0) {
            $Peers = [];
            while (true) {
               $read = [$Plain, $Safe, ...$Peers];
               $write = $except = null;
               if ((int) @stream_select($read, $write, $except, 20) === 0) {
                  break;
               }
               foreach ($read as $Socket) {
                  if ($Socket === $Plain || $Socket === $Safe) {
                     $Peer = stream_socket_accept($Socket);
                     if ($Socket === $Plain || @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
                        $Peers[] = $Peer;
                     }

                     continue;
                  }
                  $input = @fread($Socket, 65_536);
                  if ($input === '' || $input === false) {
                     unset($Peers[array_search($Socket, $Peers, true)]);
                     fclose($Socket);

                     continue;
                  }
                  [$method, $target] = explode(' ', $input);
                  fwrite($Pair[1], "{$method} {$target}\n");
                  fwrite($Socket, $target === '/away'
                     ? "HTTP/1.1 307 Away\r\nLocation: http://origin.test:{$plain}/landing\r\nContent-Length: 0\r\n\r\n"
                     : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         fclose($Plain);
         fclose($Safe);
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         /** Two requests: the call to `abort()` comes while the first one waits for its connection. */
         $Ask = static function (HTTP_Client_CLI $Client, string $method, string $target) use ($Pair): array {
            $shown = [];
            foreach ([[$method, $target, 'x'], ['GET', '/next', null]] as [$verb, $URI, $body]) {
               $Response = $Client->request($verb, $URI, [], $body);
               $shown[] = trim("{$Response->code} {$Response->status} {$Response->Body->raw}");
            }

            return [$shown, str_replace("\n", ', ', trim((string) stream_get_contents($Pair[0])))];
         };

         // # During the TLS handshake, of the dial of a request or of the warm-up of the pool, in a
         //   Fiber of the host: what may be repeated is not, either
         $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         foreach (['GET', 'POST'] as $method) {
            foreach (['handshake' => 0, 'warm-up' => 1] as $stage => $min) {
               pcntl_alarm(8);
               $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $Clients[] = $Client;
               $Client->react($Host->Event);
               $aborted = false;
               $Client->schedule(static function (mixed $value = null) use ($Client, &$aborted): mixed {
                  if ($aborted === false && $value instanceof Readiness && $value->flag === Scheduler::SCHEDULE_READ) {
                     $aborted = true;
                     $Client->abort();
                  }

                  return Fiber::suspend($value);
               });
               $Client->timeout = 3;
               $Client->connectTimeout = 3;
               $Client->maxRetries = 2;
               $Client->retryDelay = 0.01;
               $Client->configure(new HTTP_Client_CLI\Configs(
                  host: '127.0.0.1',
                  port: $safe,
                  secure: ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
                  pool: ['min' => $min, 'max' => 2]
               ));

               $Event = $Host->Event;
               $result = null;
               $Fiber = new Fiber(static function () use ($Client, $Ask, $method, $Event, &$result): void {
                  try {
                     $result = $Ask($Client, $method, '/aborted');
                  }
                  catch (Throwable $Throwable) {
                     $result = $Throwable::class . ": {$Throwable->getMessage()}";
                  }
                  $Event->loop = false; // @phpstan-ignore-line
               });
               $value = $Fiber->start();
               if ($Fiber->isTerminated() === false) {
                  $Event->schedule($Fiber, $value); // @phpstan-ignore-line
                  $Event->loop = true; // @phpstan-ignore-line
                  $Event->loop();
               }
               $Evidence["{$stage}, {$method}"] = $result;
               pcntl_alarm(0);
            }
         }

         // # Another call, in a Fiber of its own, while the abandoned dial waits: it takes nothing from
         //   the new one when it ends, nor when its Fiber never runs again and is collected
         foreach (['overlapped', 'collected'] as $stage) {
            pcntl_alarm(8);
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $Clients[] = $Client;
            $Client->react($Host->Event);
            $Client->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));
            $Client->timeout = 3;
            $Client->connectTimeout = 3;
            $Client->configure(new HTTP_Client_CLI\Configs(
               host: '127.0.0.1',
               port: $safe,
               secure: ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]
            ));
            $Event = $Host->Event;
            $shown = [];
            $Call = static function (string $target) use ($Client, &$shown): Fiber {
               return new Fiber(static function () use ($Client, $target, &$shown): void {
                  $Response = $Client->request('POST', $target, [], 'x');
                  $shown[$target] = trim("{$Response->code} {$Response->status} {$Response->Body->raw}");
               });
            };
            $First = $Call('/first');
            $value = $First->start();
            $Client->abort();
            $Second = $Call('/second');
            $waiting = $Second->start();
            if ($stage === 'overlapped') {
               $Event->schedule($First, $value); // @phpstan-ignore-line
            }
            unset($First, $value);
            gc_collect_cycles();
            $Event->schedule($Second, $waiting); // @phpstan-ignore-line
            $Turn = static function () use (&$Turn, $Second, $Event): void {
               if ($Second->isTerminated()) {
                  $Event->loop = false; // @phpstan-ignore-line

                  return;
               }
               $Event->defer(microtime(true) + 0.01, $Turn);
            };
            $Turn();
            $Event->loop = true; // @phpstan-ignore-line
            $Event->loop();
            $Turn = null;
            $Evidence[$stage] = [$shown, str_replace("\n", ', ', trim((string) stream_get_contents($Pair[0])))];
            pcntl_alarm(0);
         }

         // # During the lookup of a name: of the origin, and of the one a redirect goes to, whose
         //   client is back on its own origin afterwards
         foreach (['lookup' => ['origin.test', '/aborted'], 'redirect' => ['127.0.0.1', '/away']] as $stage => [$host, $target]) {
            pcntl_alarm(8);
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Clients[] = $Client;
            $aborted = false;
            $Client->Resolution = static function () use ($Client, &$aborted): array {
               if ($aborted === false) {
                  $aborted = true;
                  $Client->abort();
               }

               return ['127.0.0.1'];
            };
            $Client->maxRetries = 2;
            $Client->retryDelay = 0.01;
            $Client->configure(new HTTP_Client_CLI\Configs(host: $host, port: $plain));
            $Evidence[$stage] = [...$Ask($Client, 'POST', $target), $Client->host];
            pcntl_alarm(0);
         }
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
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $abandoned = [['0 Connection Failed', '200 OK ok'], 'GET /next'];
      $Expected = [
         'handshake, GET' => $abandoned,
         'handshake, POST' => $abandoned,
         'warm-up, GET' => $abandoned,
         'warm-up, POST' => $abandoned,
         'overlapped' => [['/first' => '0 Connection Failed', '/second' => '200 OK ok'], 'POST /second'],
         'collected' => [['/second' => '200 OK ok'], 'POST /second'],
         'lookup' => [...$abandoned, 'origin.test'],
         'redirect' => [['0 Redirect Failed', '200 OK ok'], 'POST /away, GET /next', '127.0.0.1'],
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
