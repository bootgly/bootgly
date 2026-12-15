<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * A Fiber suspended with a `Delay` takes the sleeper seat of `Fibers` under
 * `Poll`: one monotonic one-shot on the loop's `Timers`, no descriptor, and
 * it is resumed when that timer fires. An interrupt, a cancelled generation
 * (from the main stack or from a Fiber), a wake from another edge or the loop
 * teardown withdraws the seat and its timer together, and a sleeper is never
 * resumed by a sibling's dispatch wave.
 */
return new Test(
   description: 'Poll: a Delay seats one timer per sleeper, wakes in deadline order, and interrupt/cancel/early wake/destroy withdraw seat and timer together',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Engine = new ReflectionProperty(Poll::class, 'Timers');
      $Scheduler = new ReflectionProperty(Poll::class, 'Fibers');
      $Seats = new ReflectionProperty(Fibers::class, 'Sleeps');
      $Count = new ReflectionProperty(Fibers::class, 'sleeping');
      // ! Monotonic one-shots armed on the loop; the run slices use the wall bucket
      $timers = static function (Poll $Loop) use ($Engine): int {
         /** @var Timers $Timers */
         $Timers = $Engine->getValue($Loop);

         return count((fn (): array => $this->MonotonicTimers)->call($Timers)); // @phpstan-ignore-line
      };
      $sleepers = static function (Poll $Loop) use ($Scheduler, $Seats, $Count): array {
         $Fibers = $Scheduler->getValue($Loop);
         $Sleeps = $Seats->getValue($Fibers);

         return [$Sleeps === null ? 0 : count($Sleeps), $Count->getValue($Fibers)];
      };
      // ! Bounded run: short loop slices until `$Done` holds
      $run = static function (Poll $Loop, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Loop->defer(microtime(true) + 0.005, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop = true;

            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               return $Throwable->getMessage();
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };

      // # 1. Three sleepers and one sleeping from the resume path wake earliest-first
      $Loop = new Poll($Connections);
      $origin = hrtime(true);
      $log = [];
      $elapsed = [];
      $make = static function (string $name, int|float $seconds) use (&$log, &$elapsed, $origin): Fiber {
         return new Fiber(static function () use ($name, $seconds, &$log, &$elapsed, $origin): void {
            try {
               Fiber::suspend(new Delay($seconds));
               $log[] = $name;
            }
            catch (RuntimeException $Exception) {
               $log[] = "{$name}:{$Exception->getMessage()}";
            }
            finally {
               $elapsed[$name] = (hrtime(true) - $origin) / 1_000_000;
            }
         });
      };
      $Slow = $make('slow', 0.060);
      $Quick = $make('quick', 0.010);
      $Now = $make('now', 0);
      $Chained = new Fiber(static function () use (&$log, &$elapsed, $origin): void {
         Fiber::suspend(null);
         Fiber::suspend(new Delay(0.020));
         $log[] = 'chained';
         $elapsed['chained'] = (hrtime(true) - $origin) / 1_000_000;
      });
      foreach ([$Slow, $Quick, $Now, $Chained] as $Fiber) {
         $Loop->schedule($Fiber, $Fiber->start());
      }
      $seated = [$timers($Loop), $sleepers($Loop), $Loop->parked];
      $error = $run($Loop, static fn (): bool => count($log) === 4, 2.0);
      yield assert(
         assertion: $error === null
            && $seated === [3, [3, 3], 4]
            && $log === ['now', 'quick', 'chained', 'slow']
            && $elapsed['quick'] >= 10.0
            && $elapsed['chained'] >= 20.0
            && $elapsed['slow'] >= 60.0 && $elapsed['slow'] < 2_000.0
            && $timers($Loop) === 0
            && $sleepers($Loop) === [0, 0],
         description: 'three sleepers seat three timers (four parked with a ticking one), a sleep from the resume path joins them, all wake earliest-first and nothing stays armed — observed: '
            . json_encode(['error' => $error, 'seated' => $seated, 'log' => $log, 'ms' => array_map(static fn (float $ms): float => round($ms, 1), $elapsed)])
      );

      // # 2. An interrupt withdraws the seat and its timer, then delivers
      $log = [];
      $elapsed = [];
      $Budget = $make('budget', 5.0);
      $Loop->schedule($Budget, $Budget->start());
      $armed = [$timers($Loop), $sleepers($Loop)];
      $delivered = $Loop->interrupt($Budget, new RuntimeException('cut'));
      yield assert(
         assertion: $armed === [1, [1, 1]]
            && $delivered === true
            && $log === ['budget:cut']
            && $timers($Loop) === 0
            && $sleepers($Loop) === [0, 0]
            && $Budget->isTerminated(),
         description: 'interrupt() on a sleeper cancels its timer, frees its seat and reaches the wait point at once — observed: '
            . json_encode(['armed' => $armed, 'delivered' => $delivered, 'log' => $log, 'after' => [$timers($Loop), $sleepers($Loop)]])
      );

      // # 3. A cancelled generation leaves through its finally, never resumed
      $resumed = false;
      $unwound = false;
      $Bound = new Fiber(static function () use (&$resumed, &$unwound): void {
         try {
            Fiber::suspend(new Delay(5.0));
            $resumed = true;
         }
         finally {
            $unwound = true;
         }
      });
      $Token = Cancellation::open($Bound);
      $Noop = static function (): void {};
      $Loop->bind($Bound, $Noop, $Noop);
      $Loop->schedule($Bound, $Bound->start());
      $armed = $timers($Loop);
      $Token->cancel();
      $afterCancel = [$timers($Loop), $sleepers($Loop)];
      unset($Bound);
      $error = $run($Loop, static fn (): bool => $unwound, 1.0);
      yield assert(
         assertion: $error === null
            && $armed === 1
            && $afterCancel === [0, [0, 0]]
            && $unwound
            && $resumed === false,
         description: 'cancelling a sleeper\'s generation withdraws seat and timer at once and releases it through finally only — observed: '
            . json_encode(['error' => $error, 'armed' => $armed, 'after' => $afterCancel, 'unwound' => $unwound, 'resumed' => $resumed])
      );

      // # 4. Teardown with a sleeper still seated
      $resumed = false;
      $unwound = false;
      $Late = new Fiber(static function () use (&$resumed, &$unwound): void {
         try {
            Fiber::suspend(new Delay(10.0));
            $resumed = true;
         }
         finally {
            $unwound = true;
         }
      });
      $Thrower = new Fiber(static function (): void {
         try {
            Fiber::suspend(new Delay(10.0));
         }
         finally {
            throw new RuntimeException('finally of a released sleeper');
         }
      });
      $Loop->schedule($Late, $Late->start());
      $Loop->schedule($Thrower, $Thrower->start());
      unset($Late, $Thrower);
      $armed = $timers($Loop);
      $threw = null;
      try {
         $Loop->destroy();
      }
      catch (Throwable $Throwable) {
         $threw = $Throwable->getMessage();
      }
      yield assert(
         assertion: $armed === 2
            && $threw === null
            && $unwound
            && $resumed === false
            && $timers($Loop) === 0
            && $sleepers($Loop) === [0, 0],
         description: 'destroy() releases a 10 s sleeper through its finally only, contains a sleeper whose finally throws, and leaves no timer or seat — observed: '
            . json_encode(['armed' => $armed, 'threw' => $threw, 'unwound' => $unwound, 'resumed' => $resumed, 'after' => [$timers($Loop), $sleepers($Loop)]])
      );

      // # 5. A sleeper woken by another edge leaves its timer behind: its next
      //   sleep and its next wait are its own
      $Loop = new Poll($Connections);
      $origin = hrtime(true);
      $marks = [];
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('1.20 could not allocate a socket pair.');
      }
      [$Never, $Hold] = $Pair;
      stream_set_blocking($Never, false);
      $Sleeper = new Fiber(static function () use (&$marks, $origin): void {
         Fiber::suspend(new Delay(0.200));
         $marks['woke'] = (hrtime(true) - $origin) / 1_000_000;
         Fiber::suspend(new Delay(0.050));
         $marks['slept'] = (hrtime(true) - $origin) / 1_000_000;
      });
      $Waiter = new Fiber(static function () use (&$marks, $origin, $Never): void {
         Fiber::suspend(new Delay(0.200));
         $marks['waiting'] = (hrtime(true) - $origin) / 1_000_000;
         // ! Never readable: only a stale timer could resume it
         Fiber::suspend(Readiness::read($Never));
         $marks['spurious'] = (hrtime(true) - $origin) / 1_000_000;
      });
      $Loop->schedule($Sleeper, $Sleeper->start());
      $Loop->schedule($Waiter, $Waiter->start());
      // @ The early wake edge, as a sibling completion calls it
      $Loop->defer((int) hrtime(true) + 10_000_000, static function () use ($Loop, $Sleeper, $Waiter): void {
         $Loop->schedule($Sleeper, null);
         $Loop->schedule($Waiter, null);
      });
      $error = $run(
         $Loop,
         static fn (): bool => isset($marks['slept']) && (hrtime(true) - $origin) / 1_000_000 > 300.0,
         2.0
      );
      $left = [$timers($Loop), $sleepers($Loop)];
      $Loop->destroy();
      fclose($Never);
      fclose($Hold);
      yield assert(
         assertion: $error === null
            && isset($marks['woke'], $marks['slept'], $marks['waiting'])
            && $marks['woke'] < 150.0
            && $marks['slept'] - $marks['woke'] >= 50.0
            && $marks['slept'] < 180.0
            && isset($marks['spurious']) === false
            && $left === [0, [0, 0]],
         description: 'schedule($Fiber, null) on a sleeper withdraws its seat: a 50 ms sleep after the early wake ends at 50 ms, and a socket wait after it is never resumed by the old timer — observed: '
            . json_encode(['error' => $error, 'ms' => array_map(static fn (float $ms): float => round($ms, 1), $marks), 'left' => $left])
      );

      // # 6. A sibling's dispatch wave never short-circuits to a sleeper
      $Loop = new Poll($Connections);
      $Fibers = $Scheduler->getValue($Loop);
      $Dispatched = new ReflectionProperty(Fibers::class, 'dispatched');
      /** @var object{generation:int} $State */
      $State = new ReflectionProperty(Fibers::class, 'State')->getValue($Fibers);
      $Asleep = new Fiber(static function (): void {
         Fiber::suspend(new Delay(5.0));
      });
      $Loop->schedule($Asleep, $Asleep->start());
      // ! A suspended Fiber with no seat at all: the wave's fast path applies to it
      $Seatless = new Fiber(static function (): void {
         Fiber::suspend('seatless');
      });
      $Seatless->start();
      $Dispatched->setValue($Fibers, [
         spl_object_id($Asleep) => [$State->generation, 0, 0],
         spl_object_id($Seatless) => [$State->generation, 0, 0],
      ]);
      $bypassAsleep = $Fibers->bypass($Asleep);
      $bypassSeatless = $Fibers->bypass($Seatless);
      $Dispatched->setValue($Fibers, []);
      $Loop->destroy();
      yield assert(
         assertion: $bypassAsleep === false && $bypassSeatless === true,
         description: 'bypass() refuses a Fiber asleep in the current dispatch wave and admits a seatless one — observed: '
            . json_encode(['asleep' => $bypassAsleep, 'seatless' => $bypassSeatless])
      );

      // # 7. A generation cancelled from inside a Fiber withdraws the seat too
      $Loop = new Poll($Connections);
      $unwound = false;
      $Bound = new Fiber(static function () use (&$unwound): void {
         try {
            Fiber::suspend(new Delay(5.0));
         }
         finally {
            $unwound = true;
         }
      });
      $Token = Cancellation::open($Bound);
      $Loop->bind($Bound, $Noop, $Noop);
      $Loop->schedule($Bound, $Bound->start());
      $armed = [$timers($Loop), $sleepers($Loop)];
      $Canceller = new Fiber(static function () use ($Token): void {
         $Token->cancel();
      });
      $Canceller->start();
      $afterCancel = [$timers($Loop), $sleepers($Loop)];
      unset($Bound);
      $error = $run($Loop, static fn (): bool => $unwound, 1.0);
      $Loop->destroy();
      yield assert(
         assertion: $error === null
            && $armed === [1, [1, 1]]
            && $afterCancel === [0, [0, 0]]
            && $unwound,
         description: 'cancelling a sleeper\'s generation from inside another Fiber withdraws its seat and timer at once — observed: '
            . json_encode(['error' => $error, 'armed' => $armed, 'after' => $afterCancel, 'unwound' => $unwound])
      );
   }
);
