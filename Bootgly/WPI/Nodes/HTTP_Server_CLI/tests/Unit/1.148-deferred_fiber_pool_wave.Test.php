<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ABI\Data\Language;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Io\Poll\Context;


/**
 * OL-DEFER-2: the pool of deferral Fibers follows the most deferrals the
 * worker ran at once, within a ceiling tied to the worker memory budget, and
 * a slow trim returns what later windows leave idle.
 *
 * The pool used to keep at most 256 finished Fibers: a worker running waves
 * of more deferrals than that (~430 per wave at 512 parked connections)
 * destroyed the surplus at the end of every wave and built it again in the
 * next one. Pinned, through the real `defer()` and job loop with the worker
 * reactor installed, each deferral on its own connection (a socket pair),
 * parked once on the reactor and answered:
 *
 * - a wave of 300 concurrent deferrals parks all 300 Fibers once answered,
 *   and the next wave of 300 runs on them: no Fiber is built;
 * - the ceiling: a wave that finishes after the worker budget was lowered to
 *   16 MiB (one idle Fiber per 64 KiB: 256) leaves exactly 256 parked;
 * - the trim: armed once the pool passes 256, it frees, one window (1 s)
 *   later, half of the Fibers no deferral took — 300 → 278 — then halves
 *   again each window down to the 256 it always keeps and stops; a window in
 *   which a wave took the whole pool frees nothing.
 */
return new Test(
   description: 'The deferral Fiber pool follows the wave of concurrent deferrals, bounded by the worker budget and trimmed slowly',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Low = new ReflectionProperty(Response::class, 'low');
      $Trimming = new ReflectionProperty(Response::class, 'trimming');
      $Shrink = new ReflectionMethod(Response::class, 'shrink');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');

      // ! Statics this case writes — directly, or through defer() and the
      //   job loop
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldBudget = TCP_Server_CLI::$maxWorkerPendingBytes;
      $OldRouter = isset($WPI->Router) ? $WPI->Router : null;
      $OldAmbient = isset($WPI->Request) ? $WPI->Request : null;
      $OldAnswer = isset($WPI->Response) ? $WPI->Response : null;
      $OldPool = $Parked->getValue();
      $oldLow = $Low->getValue();
      $oldTrimming = $Trimming->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;

      $Sockets = [];
      $Loop = null;

      // ! A decoded per-connection Request
      $Decode = static function (string $path): Request {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->ip = '127.0.0.1';
         $Connection->port = 40148;
         $Connection->encrypted = false;
         $Connection->writes = 1;
         $Package = new class extends TCPPackages {
            public function __construct () {}

            public function reject (string $raw): void
            {
               throw new RuntimeException("A 1.148 head was rejected: {$raw}");
            }
         };
         $Package->Connection = $Connection;
         $Request = new Request;
         $Request->reset();
         $buffer = "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Request->decode($Package, $buffer, strlen($buffer));

         return $Request;
      };
      // ! Bounded run: short reactor slices until `$Done` holds
      $run = static function (Poll|Select $Loop, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Loop->defer(microtime(true) + 0.010, static function () use ($Loop): void {
               $Loop->loop = false; // @phpstan-ignore-line (property on the reactor impl)
            });
            $Loop->loop = true; // @phpstan-ignore-line (property on the reactor impl)

            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               return "{$Throwable->getMessage()}";
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      // ! Every Fiber a deferral ran on, held weakly: one a wave finds here
      //   was left by an earlier wave
      $Fibers = new WeakMap;
      // ! One wave of `$size` concurrent deferrals, each on its own
      //   connection: all parked on the reactor at once, then answered.
      //   `$Between` runs once they all are parked.
      $wave = static function (int $size, null|Closure $Between = null) use (&$Sockets, &$Loop, $Decode, $run, $Fibers): array {
         $fresh = 0;
         $done = 0;
         $Live = [];

         for ($index = 0; $index < $size; $index++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('U1148 could not open a socket pair.');
            }
            [$Server, $Client] = $Pair;
            stream_set_blocking($Server, false);
            stream_set_blocking($Client, false);
            $Sockets[] = $Server;
            $Sockets[] = $Client;

            $Connection = new Connection($Server, '127.0.0.1', 40148);
            $Response = new Response;
            $Response->reset($Connection, $Decode('/u1148'));
            $Response->defer(static function (Response $Deferred) use ($Fibers, &$fresh, &$done): void {
               $Fiber = Fiber::getCurrent();
               if ($Fiber !== null) {
                  if (isset($Fibers[$Fiber]) === false) {
                     $fresh++;
                  }
                  $Fibers[$Fiber] = true;
               }
               // ! Not kept across the suspension: see Response::wait()
               unset($Fiber);

               $Deferred->wait();
               $Deferred->Plaintext->send('ok');
               $done++;
            });
            $Live[] = [$Response, $Connection];
         }
         $parked = $done === 0;
         if ($Between !== null) {
            $Between();
         }
         $escaped = $run($Loop, static function () use (&$done, $size): bool {
            return $done === $size;
         }, 5.0);
         // ! Each worker Response moves on to the next request
         foreach ($Live as [$Response, $Connection]) {
            $Response->reset($Connection, $Decode('/next'));
         }
         $Live = [];
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
         $Sockets = [];

         return ['parked' => $parked, 'answered' => $done, 'fresh' => $fresh, 'escaped' => $escaped];
      };
      $pool = static fn (): int => count($Parked->getValue());
      $Peers = new class implements Connections {
         public function connect (): bool
         {
            return false;
         }
      };
      // ! A fresh worker reactor: whatever the previous one had armed goes
      $renew = static function () use (&$Loop, $Peers): void {
         $Loop?->destroy();
         // ! The worker reactor: Poll where Io\Poll exists (unless
         //   BOOTGLY_TEST_LOOP=select), Select otherwise
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Peers)
            : new Select($Peers);
         TCP_Server_CLI::$Event = $Loop;
      };

      try {
         $renew();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         $WPI->Router = new Router;
         $WPI->Request = $Decode('/ambient');
         $WPI->Response = new Response;
         $Parked->setValue(null, []);
         $Low->setValue(null, 0);
         $Trimming->setValue(null, false);
         Response::$deferredTimeout = 0;

         // @@ A) Two waves of 300: the second runs on the first's Fibers
         $First = $wave(300);
         $after = $pool();
         $Second = $wave(300);
         $again = $pool();
         $evidence = json_encode(['first' => $First, 'pooled' => $after, 'second' => $Second, 'pooledAgain' => $again]);

         yield assert(
            assertion: $First === ['parked' => true, 'answered' => 300, 'fresh' => 300, 'escaped' => null]
               && $after === 300
               && $Second === ['parked' => true, 'answered' => 300, 'fresh' => 0, 'escaped' => null]
               && $again === 300,
            description: "a wave of 300 concurrent deferrals leaves all 300 Fibers parked, and the next wave builds none — observed: {$evidence}"
         );

         // @@ B) The ceiling: the budget lowered to 16 MiB while a wave is parked
         $Capped = $wave(300, static function (): void {
            TCP_Server_CLI::$maxWorkerPendingBytes = 16 * 1024 * 1024;
         });
         $capped = $pool();
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         $evidence = json_encode(['wave' => $Capped, 'pooled' => $capped]);

         yield assert(
            assertion: $Capped === ['parked' => true, 'answered' => 300, 'fresh' => 0, 'escaped' => null]
               && $capped === 256,
            description: "a wave finishing under a 16 MiB budget (256 idle Fibers at most) leaves exactly 256 parked — observed: {$evidence}"
         );

         // @@ C) The trim: armed past the floor, half the untaken per window.
         //   A fresh reactor drops the trims the legs above armed.
         $renew();
         $Parked->setValue(null, []);
         $Low->setValue(null, 0);
         $Trimming->setValue(null, false);
         $Filled = $wave(300);
         $filled = $pool();
         $armed = $Trimming->getValue();
         // ! The loop runs the trim one window later
         $run($Loop, static fn (): bool => count($Parked->getValue()) < 300, 1.6);
         $timed = [$filled, $pool()];
         // ! From here every trim is invoked by hand: a fresh reactor drops
         //   the one the loop armed again, and an armed flag keeps the waves
         //   below from arming one of their own
         $renew();
         $Trimming->setValue(null, true);
         // ! A busy window: a wave takes the whole pool, so nothing is freed
         $Busy = $wave(300);
         $Shrink->invoke(null);
         $busy = $pool();
         // ! Quiet windows, one after another, down to the floor
         $quiet = [];
         while ($pool() > 256 && count($quiet) < 12) {
            $Shrink->invoke(null);
            $quiet[] = $pool();
         }
         $Shrink->invoke(null);
         $floor = [$pool(), $Trimming->getValue()];
         // ! What the trims took is freed: once the reactor reaps what it
         //   still seated, only the pool keeps Fibers alive
         $run($Loop, static fn (): bool => false, 0.05);
         $alive = count($Fibers);
         $evidence = json_encode(['filled' => $Filled, 'armed' => $armed, 'timed' => $timed, 'busy' => [$Busy, $busy], 'quiet' => $quiet, 'floor' => $floor, 'alive' => $alive]);

         yield assert(
            assertion: $Filled['answered'] === 300
               && $armed === true
               && $timed === [300, 278]
               && $Busy['answered'] === 300 && $Busy['fresh'] === 22 && $busy === 300
               && $quiet === [278, 267, 261, 258, 257, 256]
               && $floor === [256, false]
               && $alive === 256,
            description: "the trim frees half the untaken Fibers per window — 300 → 278 on the loop, then 267, 261, 258, 257, 256 — a busy window frees none, and at the floor it keeps 256, stops, and no trimmed Fiber is left alive — observed: {$evidence}"
         );
      }
      finally {
         if ($Loop !== null) {
            try {
               $Loop->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }

         $Parked->setValue(null, $OldPool);
         $Low->setValue(null, $oldLow);
         $Trimming->setValue(null, $oldTrimming);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldBudget;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         foreach (['Router' => $OldRouter, 'Request' => $OldAmbient, 'Response' => $OldAnswer] as $slot => $Previous) {
            if ($Previous !== null) {
               $WPI->{$slot} = $Previous;
            }
            else {
               unset($WPI->{$slot});
            }
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }

         gc_collect_cycles();
      }
   })
);
