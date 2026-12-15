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
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Watcher + Delay: a Fiber suspended with a Delay sleeps on one monotonic timer, wakes in deadline order, and leaves nothing behind when interrupted or torn down',
   test: function () {
      // # 1. The token: validation, nanoseconds and the saturated offset
      $refusals = [];
      foreach ([-1, -0.001, NAN, INF, -INF] as $seconds) {
         try {
            new Delay($seconds);
            $refusals[] = 'accepted';
         }
         catch (InvalidArgumentException $Exception) {
            $refusals[] = str_starts_with($Exception->getMessage(), 'A delay must be a finite number of seconds, zero or more:')
               ? 'refused'
               : $Exception->getMessage();
         }
      }
      yield assert(
         assertion: $refusals === ['refused', 'refused', 'refused', 'refused', 'refused'],
         description: 'Delay refuses negative, NAN and infinite seconds — observed: ' . json_encode($refusals)
      );

      $Zero = new Delay(0);
      $Fraction = new Delay(1.5);
      $Huge = new Delay(1e300);
      yield assert(
         assertion: $Zero->nanoseconds === 0
            && $Zero->seconds === 0
            && $Fraction->nanoseconds === 1_500_000_000
            && $Huge->nanoseconds === PHP_INT_MAX
            && (new Delay(0.001))->offset(100) === 1_000_100
            && $Huge->offset(5) === PHP_INT_MAX
            && (new Delay(1))->offset(PHP_INT_MAX - 10) === PHP_INT_MAX,
         description: 'Delay counts whole nanoseconds and saturates both the count and the offset at PHP_INT_MAX instead of wrapping'
      );

      // ! Introspection: the loop's monotonic one-shots and its sleeper seats
      $timers = static fn (Watcher $Watcher): int => count(
         (fn (): array => $this->MonotonicTimers)->call($Watcher)
      );
      $sleepers = static fn (Watcher $Watcher): int => count(
         (fn (): array => $this->Sleepers)->call($Watcher)
      );

      // # 2. Deadline order, a zero wait, and an interrupt that withdraws the timer
      $Watcher = new Watcher;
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
            $elapsed[$name] = (hrtime(true) - $origin) / 1_000_000;
         });
      };
      $Slow = $make('slow', 0.030);
      $Quick = $make('quick', 0.010);
      $Budget = $make('budget', 5.0);
      $Now = $make('now', 0);
      foreach ([$Slow, $Quick, $Budget, $Now] as $Fiber) {
         $Watcher->schedule($Fiber, $Fiber->start());
      }
      $seatedTimers = $timers($Watcher);
      $seatedSleepers = $sleepers($Watcher);
      $afterInterrupt = -1;
      $Watcher->defer((int) hrtime(true) + 20_000_000, static function () use ($Watcher, $Budget, $timers, &$afterInterrupt): void {
         $Watcher->interrupt($Budget, new RuntimeException('cut'));
         // ! Only the slow sleeper's timer may stay
         $afterInterrupt = $timers($Watcher);
      });
      $Watcher->loop();
      yield assert(
         assertion: $seatedTimers === 4
            && $seatedSleepers === 4
            && $afterInterrupt === 1
            && $log === ['now', 'quick', 'budget:cut', 'slow']
            && $elapsed['quick'] >= 10.0
            && $elapsed['budget'] >= 20.0 && $elapsed['budget'] < 1_000.0
            && $elapsed['slow'] >= 30.0 && $elapsed['slow'] < 1_000.0
            && $timers($Watcher) === 0
            && $sleepers($Watcher) === 0,
         description: 'four sleepers seat four timers, wake earliest-first (zero first), the interrupted one leaves at once and nothing stays armed — observed: '
            . json_encode(['log' => $log, 'interrupted' => $afterInterrupt, 'ms' => array_map(static fn (float $ms): float => round($ms, 1), $elapsed)])
      );

      // # 3. A sleeper that sleeps again holds one timer at a time
      $Watcher = new Watcher;
      $peak = 0;
      $rounds = 0;
      $start = hrtime(true);
      $Looper = new Fiber(static function () use (&$rounds): void {
         for ($i = 0; $i < 3; $i++) {
            Fiber::suspend(new Delay(0.005));
            $rounds++;
         }
      });
      $Watcher->schedule($Looper, $Looper->start());
      $Watcher->repeat(0.001, static function () use ($Watcher, $timers, &$peak, &$rounds): void {
         $peak = max($peak, $timers($Watcher));
         if ($rounds === 3) {
            $Watcher->destroy();
         }
      });
      $Watcher->defer((int) hrtime(true) + 200_000_000, static function () use ($Watcher): void {
         $Watcher->destroy();
      });
      $Watcher->loop();
      $took = (hrtime(true) - $start) / 1_000_000;
      yield assert(
         assertion: $rounds === 3 && $peak === 2 && $took >= 15.0 && $took < 200.0,
         description: 'three 5 ms sleeps in a row run back to back on one timer each (peak = sleeper + stop timer) — observed: '
            . json_encode(['rounds' => $rounds, 'peak' => $peak, 'ms' => round($took, 1)])
      );

      // # 4. Teardown with a sleeper still seated: its finally runs, nothing stays
      $Watcher = new Watcher;
      $unwound = false;
      $resumed = false;
      $Sleeper = new Fiber(static function () use (&$unwound, &$resumed): void {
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
      $Watcher->schedule($Sleeper, $Sleeper->start());
      $Watcher->schedule($Thrower, $Thrower->start());
      unset($Sleeper, $Thrower);
      // ! Called directly: a timer callback would hide an escape behind its own containment
      $threw = null;
      try {
         $Watcher->destroy();
      }
      catch (Throwable $Throwable) {
         $threw = $Throwable->getMessage();
      }
      yield assert(
         assertion: $unwound
            && $resumed === false
            && $threw === null
            && $timers($Watcher) === 0
            && $sleepers($Watcher) === 0,
         description: 'destroy() releases a 10 s sleeper through its finally only, contains a sleeper whose finally throws, and leaves no timer or seat — observed: '
            . json_encode(['unwound' => $unwound, 'resumed' => $resumed, 'threw' => $threw])
      );

      // # 5. A sleeper woken by another edge leaves its timer behind
      $Watcher = new Watcher;
      $origin = hrtime(true);
      $marks = [];
      $Sleeper = new Fiber(static function () use (&$marks, $origin): void {
         Fiber::suspend(new Delay(0.200));
         $marks['woke'] = (hrtime(true) - $origin) / 1_000_000;
         Fiber::suspend(new Delay(0.050));
         $marks['slept'] = (hrtime(true) - $origin) / 1_000_000;
      });
      $Watcher->schedule($Sleeper, $Sleeper->start());
      // @ The early wake edge, as a sibling completion calls it
      $Watcher->defer((int) hrtime(true) + 10_000_000, static function () use ($Watcher, $Sleeper): void {
         $Watcher->schedule($Sleeper, null);
      });
      $Watcher->defer((int) hrtime(true) + 300_000_000, static function () use ($Watcher): void {
         $Watcher->destroy();
      });
      $Watcher->loop();
      yield assert(
         assertion: isset($marks['woke'], $marks['slept'])
            && $marks['woke'] < 150.0
            && $marks['slept'] - $marks['woke'] >= 50.0
            && $marks['slept'] < 180.0
            && $timers($Watcher) === 0
            && $sleepers($Watcher) === 0,
         description: 'schedule($Fiber, null) on a sleeper withdraws its timer: a 50 ms sleep after the early wake ends at 50 ms, not at the old 200 ms deadline — observed: '
            . json_encode(array_map(static fn (float $ms): float => round($ms, 1), $marks))
      );
   }
);
