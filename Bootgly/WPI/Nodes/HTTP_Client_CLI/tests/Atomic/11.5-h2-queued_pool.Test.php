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


/**
 * With a pool of more than one connection, the queue has more than one way out: room for another
 * connection, a stream given back on any of them, a connection that ends. A queued request takes
 * the first that comes, and one taken off the queue for an instant is not forgotten by it.
 */
return new Test(
   description: 'It should send a queued HTTP/2 request by any connection of the pool that can take it',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $serve = require __DIR__ . '/fixtures/script.php';

      /** Send one batch, each request with its own body: the codes and statuses. */
      $Send = static function (HTTP_Client_CLI $Client, string ...$bodies): array {
         $Client->batch();
         $Responses = [];
         foreach ($bodies as $body) {
            $Responses[] = $Client->request('POST', '/', [], $body);
         }
         $Client->drain();

         return array_map(static fn ($Response): string => "{$Response->code} {$Response->status}", $Responses);
      };
      /**
       * Fork the origin, and open a client that owns its loop: with a pool of 2, both connections
       * are open and idle after it.
       */
      $Dial = static function (array $script, int $max, float $timeout) use ($serve, $Send, &$PIDs, &$Clients): array {
         [$port, $Pipe, $PIDs[]] = $serve($script);
         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Client->configure(new HTTP_Client_CLI\Configs(
            host: '127.0.0.1', port: $port, pool: ['min' => 0, 'max' => $max], enableHTTP2: true
         ));
         $Client->timeout = $timeout;
         $Client->maxRetries = 0;
         $Clients[] = $Client;
         $Client->request('POST', '/', [], 'warm');
         if ($max === 2) {
            $Send($Client, 'w1', 'w2');
         }

         return [$Client, $Pipe];
      };
      $Read = static fn ($Pipe): array => explode("\n", trim((string) stream_get_contents($Pipe)));

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         // # Connection 1 allows no stream and connection 2 says goodbye with its answer: the pool
         //   has room for another one
         pcntl_alarm(10);
         [$Client, $Pipe] = $Dial([
            'w1' => [],
            'w2' => [[0, 'streams=0@1', 'answer:w1', 'answer']],
            'a' => [[0, 'answer', 'goaway']]
         ], 2, 2);
         $started = microtime(true);
         $Evidence['room'] = [$Send($Client, 'a', 'b', 'c'), microtime(true) - $started < 1.5, $Read($Pipe)];

         // # Neither connection allows a stream. Connection 2 says goodbye while two requests wait
         //   with their windows open: the second one is sent by a new connection, and the first,
         //   which was off the queue at that instant, waits behind it past its old window
         pcntl_alarm(10);
         [$Client, $Pipe] = $Dial([
            'w1' => [],
            'w2' => [[0, 'streams=0@1', 'answer:w1', 'streams=0', 'answer'], [0.9, 'goaway']],
            'b' => [[1, 'answer']]
         ], 2, 1.5);
         $Evidence['held'] = [$Send($Client, 'a', 'b'), $Read($Pipe)];

         // # Neither connection allows a stream, and the second one allows one again
         pcntl_alarm(10);
         [$Client, $Pipe] = $Dial([
            'w1' => [],
            'w2' => [[0, 'streams=0@1', 'answer:w1', 'streams=0', 'answer'], [0.3, 'streams=1']]
         ], 2, 2);
         $Evidence['second connection'] = [$Send($Client, 'a'), $Read($Pipe)];

         // # Aborted while a request waited for a stream: the next wait is heard as the first was
         pcntl_alarm(10);
         [$Client, $Pipe] = $Dial([
            'warm' => [[0, 'streams=0', 'answer']],
            'again' => [[0, 'streams=0', 'answer'], [0.3, 'streams=1']]
         ], 1, 2);
         $Client->batch();
         $Aborted = $Client->request('POST', '/', [], 'aborted');
         $Client->abort();
         $Client->request('POST', '/', [], 'again');
         $Evidence['aborted'] = ["{$Aborted->code} {$Aborted->status}", $Send($Client, 'a'), $Read($Pipe)];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handler goes: a pending alarm would end the runner
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Alarm);
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $opened = ['1:warm', '1:w1', '2:w2'];
      $Expected = [
         'room' => [['200 ', '200 ', '200 '], true, [...$opened, '2:a', '3:c', '3:b']],
         'held' => [['200 ', '200 '], [...$opened, '3:b', '3:a']],
         'second connection' => [['200 '], [...$opened, '2:a']],
         'aborted' => ['0 Connection Failed', ['200 '], ['1:warm', '2:again', '2:a']],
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
