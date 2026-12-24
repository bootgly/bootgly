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
use Bootgly\ACI\Events\Readiness;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;


/**
 * An embedded client does not own its loop: a Fiber waits in `drain()`, and what happens to its
 * requests happens in the loop of the host. A request that waits for a connection or for a stream
 * must end there as it does on the loop of the client, by the same rules and with the same names.
 */
return new Test(
   description: 'It should end the waiting requests of an embedded client as it does those of a client with its own loop',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $serve = require __DIR__ . '/fixtures/script.php';
      $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);

      /** Fork the origin, and open a client embedded in the loop of the host. */
      $Dial = static function (array $script, bool $h2, float $timeout, float $connectTimeout, int $max = 1) use ($serve, $Host, &$PIDs, &$Clients): array {
         [$port, $Pipe, $PIDs[]] = $serve($script, h2: $h2);
         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client->react($Host->Event);
         $Client->configure(new HTTP_Client_CLI\Configs(
            host: '127.0.0.1', port: $port, pool: ['min' => 0, 'max' => $max], enableHTTP2: $h2
         ));
         $Client->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));
         $Client->timeout = $timeout;
         $Client->connectTimeout = $connectTimeout;
         $Client->maxRetries = 0;
         $Clients[] = $Client;

         return [$Client, $Pipe];
      };
      /** Run the job in a Fiber of the host, until it ends. */
      $Run = static function (Closure $Job) use ($Host): mixed {
         $Event = $Host->Event;
         $result = null;
         $Fiber = new Fiber(static function () use ($Job, &$result): void {
            try {
               $result = $Job();
            }
            catch (Throwable $Throwable) {
               $result = $Throwable::class . ": {$Throwable->getMessage()}";
            }
         });
         $value = $Fiber->start();
         if ($Fiber->isTerminated() === false) {
            $Event->schedule($Fiber, $value); // @phpstan-ignore-line
         }
         $end = microtime(true) + 8;
         $Turn = static function () use (&$Turn, $Fiber, $Event, $end): void {
            // ? A Fiber nobody wakes fails the case instead of hanging the runner
            if ($Fiber->isTerminated() || microtime(true) > $end) {
               $Event->loop = false; // @phpstan-ignore-line

               return;
            }
            $Event->defer(microtime(true) + 0.01, $Turn);
         };
         $Turn();
         $Event->loop = true; // @phpstan-ignore-line
         $Event->loop();
         $Turn = null;

         return $Fiber->isTerminated() ? $result : 'never returned';
      };
      /** Batch the bodies, call `$Before`, drain: the codes and statuses, and the seconds it took. */
      $Send = static function (HTTP_Client_CLI $Client, array $bodies, null|Closure $Before = null): array {
         $Client->batch();
         $Responses = [];
         foreach ($bodies as $body) {
            $Responses[] = $Client->request('POST', '/', [], $body);
         }
         if ($Before !== null) {
            $Before();
         }
         $started = microtime(true);
         $Client->drain();

         return [
            array_map(static fn ($Response): string => "{$Response->code} {$Response->status}", $Responses),
            microtime(true) - $started
         ];
      };
      $Read = static fn ($Pipe): array => explode("\n", trim((string) stream_get_contents($Pipe)));

      try {
         // # The connection of a batch ends before the drain writes
         [$Client, $Pipe] = $Dial(['one' => [[0, 'answer'], [0.1, 'close']]], false, 3, 3);
         $log = '';
         $answers = $Run(static function () use ($Client, $Pipe, $Send, &$log): array {
            $Client->request('POST', '/', [], 'one');

            return $Send($Client, ['two'], static function () use ($Pipe, &$log): void {
               // ! Not before the origin says it closed it
               $end = microtime(true) + 5;
               while (str_contains($log, ':closed') === false && microtime(true) < $end) {
                  usleep(1_000);
                  $log .= stream_get_contents($Pipe);
               }
            })[0];
         });
         $log .= stream_get_contents($Pipe);
         $Evidence['ended'] = [$answers, explode("\n", trim($log))];

         // # Behind a stream that is never answered: sent at its timeout, long before the Fiber
         //   would look at the queue by itself (`connectTimeout`)
         [$Client, $Pipe] = $Dial(['mute' => []], true, 0.5, 4);
         [$answers, $elapsed] = $Run(static function () use ($Client, $Send): array {
            $Client->request('POST', '/', [], 'warm');

            return $Send($Client, ['mute', 'queued']);
         });
         $Evidence['mute'] = [$answers, $elapsed < 3, $Read($Pipe)];

         // # No stream is allowed: the response window ends the wait, shorter or longer than the
         //   `connectTimeout` that bounds a queue without one
         foreach (['short' => [0.5, 4], 'long' => [1.6, 1]] as $how => [$timeout, $connectTimeout]) {
            [$Client, $Pipe] = $Dial(['warm' => [[0, 'streams=0', 'answer']]], true, $timeout, $connectTimeout);
            [$answers, $elapsed] = $Run(static function () use ($Client, $Send): array {
               $Client->request('POST', '/', [], 'warm');

               return $Send($Client, ['one', 'two']);
            });
            $Evidence["no stream, {$how}"] = [$answers, $elapsed > $timeout - 0.1 && $elapsed < 3, $Read($Pipe)];
         }

         // # Connection 1 allows no stream and connection 2 says goodbye with its answer: the pool
         //   has room for another one
         [$Client, $Pipe] = $Dial([
            'w1' => [],
            'w2' => [[0, 'streams=0@1', 'answer:w1', 'answer']],
            'a' => [[0, 'answer', 'goaway']]
         ], true, 2, 4, 2);
         [$answers, $elapsed] = $Run(static function () use ($Client, $Send): array {
            $Client->request('POST', '/', [], 'warm');
            $Send($Client, ['w1', 'w2']);

            return $Send($Client, ['a', 'b', 'c']);
         });
         $Evidence['room'] = [$answers, $elapsed < 1.5, $Read($Pipe)];

         // # Another origin is configured while only a retry is pending: the call ends there, not
         //   when the Fiber would look by itself (`connectTimeout`)
         [$Client, $Pipe] = $Dial([], false, 3, 4);
         $Origin = new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: (int) $Client->port);
         $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: 1));
         $Client->maxRetries = 1;
         $Client->retryDelay = 2.0;
         $Evidence['backoff'] = [...$Run(static function () use ($Client, $Host, $Origin): array {
            $started = microtime(true);
            $Host->Event->defer($started + 0.2, static fn () => $Client->configure($Origin));
            $Response = $Client->request('POST', '/', [], 'one');

            return ["{$Response->code} {$Response->status}", microtime(true) - $started < 1.5];
         }), $Read($Pipe)];

         // # Batched while no stream was allowed, and not drained yet. The next batch gets the
         //   stream the server allows meanwhile: what waits behind it is not counted
         [$Client, $Pipe] = $Dial([
            'warm' => [[0, 'streams=0', 'answer'], [0.3, 'streams=1']],
            'long' => [[1, 'answer']]
         ], true, 1.2, 4);
         $Evidence['earlier batch'] = [$Run(static function () use ($Client, $Send): array {
            // ! The Fiber waits for something else
            $Wait = static function (float $seconds): void {
               $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               Fiber::suspend(Readiness::read($Pair[0], microtime(true) + $seconds));
            };
            $Client->request('POST', '/', [], 'warm');
            $Client->batch();
            $Early = $Client->request('POST', '/', [], 'early');
            $Wait(0.6);
            $answers = $Send($Client, ['long'], static fn () => $Wait(0.8))[0];

            return [...$answers, "{$Early->code} {$Early->status}"];
         }), $Read($Pipe)];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $Expected = [
         'ended' => [['200 OK'], ['1:one', '1:closed', '2:two']],
         'mute' => [['0 Timeout', '200 '], true, ['1:warm', '1:mute', '1:queued']],
         'no stream, short' => [['0 Timeout', '0 Timeout'], true, ['1:warm']],
         'no stream, long' => [['0 Timeout', '0 Timeout'], true, ['1:warm']],
         'room' => [['200 ', '200 ', '200 '], true, ['1:warm', '1:w1', '2:w2', '2:a', '3:c', '3:b']],
         'backoff' => ['0 Connection Failed', true, ['']],
         'earlier batch' => [['200 ', '200 '], ['1:warm', '1:long', '1:early']],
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
