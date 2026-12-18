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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;


/**
 * A Fiber suspended with a `Delay` takes the sleeper seat of `Select`: one
 * monotonic one-shot on the reactor's `Timers`, no descriptor. It wakes onto
 * the tick queue when that timer fires and is resumed in the same pass. An
 * interrupt, a cancelled generation, a wake from another edge or the loop
 * teardown withdraws the seat and its timer together.
 */
return new Test(
   description: 'Select: a Delay seats one timer per sleeper, wakes in deadline order, and interrupt/cancel/early wake/destroy withdraw seat and timer together',
   test: new Assertions(Case: function (): Generator {
      $Peers = new class implements Connections {
         public function connect (): bool
         {
            return false;
         }
      };
      $Engine = new ReflectionProperty(Select::class, 'Timers');
      $Seats = new ReflectionProperty(Select::class, 'Sleeps');
      // ! Monotonic one-shots armed on the reactor; the run slices use the wall bucket
      $timers = static function (Select $Select) use ($Engine): int {
         /** @var Timers $Timers */
         $Timers = $Engine->getValue($Select);

         return count((fn (): array => $this->MonotonicTimers)->call($Timers)); // @phpstan-ignore-line
      };
      $sleepers = static function (Select $Select) use ($Seats): int {
         $Sleeps = $Seats->getValue($Select);

         return $Sleeps === null ? 0 : count($Sleeps);
      };
      // ! Bounded run: short reactor slices until `$Done` holds
      $run = static function (Select $Select, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Select->defer(microtime(true) + 0.005, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;

            try {
               $Select->loop();
            }
            catch (Throwable $Throwable) {
               return $Throwable->getMessage();
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };

      // @@ A) Three sleepers wake earliest-first; the zero wait on the next pass
      $Select = new Select($Peers);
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
      // ! Falls asleep from the loop's resume path, after one tick
      $Chained = new Fiber(static function () use (&$log, &$elapsed, $origin): void {
         Fiber::suspend(null);
         Fiber::suspend(new Delay(0.020));
         $log[] = 'chained';
         $elapsed['chained'] = (hrtime(true) - $origin) / 1_000_000;
      });
      foreach ([$Slow, $Quick, $Now, $Chained] as $Fiber) {
         $Select->schedule($Fiber, $Fiber->start());
      }
      $seated = [$timers($Select), $sleepers($Select), $Select->parked];
      $error = $run($Select, static fn (): bool => count($log) === 4, 2.0);
      yield assert(
         assertion: $error === null
            && $seated === [3, 3, 4]
            && $log === ['now', 'quick', 'chained', 'slow']
            && $elapsed['quick'] >= 10.0
            && $elapsed['chained'] >= 20.0
            && $elapsed['slow'] >= 60.0 && $elapsed['slow'] < 2_000.0
            && $timers($Select) === 0
            && $sleepers($Select) === 0,
         description: 'three sleepers seat three timers (four parked with a ticking one), a sleep from the resume path joins them, all wake earliest-first and nothing stays armed — observed: '
            . json_encode(['error' => $error, 'seated' => $seated, 'log' => $log, 'ms' => array_map(static fn (float $ms): float => round($ms, 1), $elapsed)])
      );

      // @@ B) An interrupt withdraws the seat and its timer, then delivers
      $log = [];
      $elapsed = [];
      $Budget = $make('budget', 5.0);
      $Select->schedule($Budget, $Budget->start());
      $armed = $timers($Select);
      $delivered = $Select->interrupt($Budget, new RuntimeException('cut'));
      yield assert(
         assertion: $armed === 1
            && $delivered === true
            && $log === ['budget:cut']
            && $timers($Select) === 0
            && $sleepers($Select) === 0
            && $Budget->isTerminated(),
         description: 'interrupt() on a sleeper cancels its timer, frees its seat and reaches the wait point at once — observed: '
            . json_encode(['armed' => $armed, 'delivered' => $delivered, 'log' => $log, 'timers' => $timers($Select)])
      );

      // @@ C) A cancelled generation leaves through its finally, never resumed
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
      $Select->bind($Bound, $Noop, $Noop);
      $Select->schedule($Bound, $Bound->start());
      $armed = $timers($Select);
      $Token->cancel();
      $afterCancel = [$timers($Select), $sleepers($Select)];
      unset($Bound);
      $error = $run($Select, static fn (): bool => $unwound, 1.0);
      yield assert(
         assertion: $error === null
            && $armed === 1
            && $afterCancel === [0, 0]
            && $unwound
            && $resumed === false,
         description: 'cancelling a sleeper\'s generation withdraws seat and timer at once and releases it through finally only — observed: '
            . json_encode(['error' => $error, 'armed' => $armed, 'after' => $afterCancel, 'unwound' => $unwound, 'resumed' => $resumed])
      );

      // @@ D) Teardown with a sleeper still seated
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
      $Select->schedule($Late, $Late->start());
      unset($Late);
      $armed = $timers($Select);
      $Select->destroy();
      yield assert(
         assertion: $armed === 1
            && $unwound
            && $resumed === false
            && $timers($Select) === 0
            && $Seats->getValue($Select) === null,
         description: 'destroy() releases a 10 s sleeper through its finally only, with no timer or seat left — observed: '
            . json_encode(['armed' => $armed, 'unwound' => $unwound, 'resumed' => $resumed, 'timers' => $timers($Select)])
      );

      // @@ E) A sleeper woken by another edge leaves its timer behind: its next
      //   sleep and its next wait are its own
      $Select = new Select($Peers);
      $origin = hrtime(true);
      $marks = [];
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('1.145 could not allocate a socket pair.');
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
      $Select->schedule($Sleeper, $Sleeper->start());
      $Select->schedule($Waiter, $Waiter->start());
      // @ The early wake edge, as a sibling completion calls it
      $afterWake = null;
      $Select->defer((int) hrtime(true) + 10_000_000, static function () use ($Select, $Sleeper, $Waiter, $timers, &$afterWake): void {
         $Select->schedule($Sleeper, null);
         $Select->schedule($Waiter, null);
         // ! Both 200 ms timers withdrawn at the wake itself, not left to fire unseen
         $afterWake = $timers($Select);
      });
      $error = $run(
         $Select,
         static fn (): bool => isset($marks['slept']) && (hrtime(true) - $origin) / 1_000_000 > 300.0,
         2.0
      );
      $left = $timers($Select);
      $Select->destroy();
      fclose($Never);
      fclose($Hold);
      yield assert(
         assertion: $error === null
            && isset($marks['woke'], $marks['slept'], $marks['waiting'])
            && $marks['woke'] < 150.0
            && $marks['slept'] - $marks['woke'] >= 50.0
            && $marks['slept'] < 180.0
            && isset($marks['spurious']) === false
            && $afterWake === 0
            && $left === 0,
         description: 'schedule($Fiber, null) on a sleeper cancels its timer at once: a 50 ms sleep after the early wake ends at 50 ms, and a socket wait after it is never resumed by the old 200 ms timer — observed: '
            . json_encode(['error' => $error, 'ms' => array_map(static fn (float $ms): float => round($ms, 1), $marks), 'afterWake' => $afterWake, 'left' => $left])
      );

      // @@ F) A timed I/O wait seated by a timer callback bounds the same tick
      $Select = new Select($Peers);
      $Tick = new ReflectionMethod(Select::class, 'tick');
      $Select->repeat(5.0, static function (int $due): void {});
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('1.145 could not allocate a socket pair.');
      }
      [$Quiet, $QuietHold] = $Pair;
      stream_set_blocking($Quiet, false);
      $Reader = new Fiber(static function () use ($Quiet): void {
         Fiber::suspend(Readiness::read($Quiet, microtime(true) + 0.050));
      });
      $Select->defer((int) hrtime(true) - 1, static function () use ($Select, $Reader): void {
         $Select->schedule($Reader, $Reader->start());
      });
      /** @var null|float $wait */
      $wait = $Tick->invoke($Select);
      // @ That wait expires: the resumed Fiber falls asleep for 10 ms
      $Expiring = new Fiber(static function () use ($Quiet): void {
         Fiber::suspend(Readiness::read($Quiet, microtime(true) - 0.001));
         Fiber::suspend(new Delay(0.010));
      });
      $Select->schedule($Expiring, $Expiring->start());
      /** @var null|float $expiredWait */
      $expiredWait = $Tick->invoke($Select);
      $Select->destroy();
      fclose($Quiet);
      fclose($QuietHold);
      yield assert(
         assertion: $wait !== null && $wait > 0.0 && $wait <= 0.051
            && $expiredWait !== null && $expiredWait <= 0.011,
         description: 'a 50 ms read deadline seated by a due timer\'s callback bounds that tick\'s wait, and a 10 ms sleep armed by an expired wait bounds its own, not the 5 s repeater — observed: '
            . json_encode(['wait' => $wait, 'expired' => $expiredWait])
      );

      // @@ G) Teardown contains a released sleeper's throwing finally
      $Select = new Select($Peers);
      $Thrower = new Fiber(static function (): void {
         try {
            Fiber::suspend(new Delay(10.0));
         }
         finally {
            throw new RuntimeException('finally of a released sleeper');
         }
      });
      $Select->schedule($Thrower, $Thrower->start());
      unset($Thrower);
      $threw = null;
      try {
         $Select->destroy();
      }
      catch (Throwable $Throwable) {
         $threw = $Throwable->getMessage();
      }
      yield assert(
         assertion: $threw === null && $timers($Select) === 0 && $Seats->getValue($Select) === null,
         description: 'destroy() releases a sleeper whose finally throws inside its own containment: nothing escapes, nothing stays armed — observed: '
            . json_encode(['threw' => $threw, 'timers' => $timers($Select)])
      );

      // @@ H) A timer destructor that throws surfaces only after a full teardown
      $Select = new Select($Peers);
      $Bomb = new class {
         public function __destruct ()
         {
            throw new RuntimeException('timer dtor');
         }
      };
      $Select->defer((int) hrtime(true) + 60_000_000_000, static function () use ($Bomb): void {
         $_ = $Bomb;
      });
      $Select->repeat(60.0, static function (int $due): void {});
      unset($Bomb);
      /** @var Timers $Engaged */
      $Engaged = $Engine->getValue($Select);
      $thrown = null;
      $pendingAtThrow = null;
      try {
         $Select->destroy();
      }
      catch (Throwable $Throwable) {
         $thrown = $Throwable->getMessage();
         $pendingAtThrow = $Engaged->pending;
      }
      yield assert(
         assertion: $thrown === 'timer dtor' && $pendingAtThrow === 0,
         description: 'destroy() rethrows a timer closure\'s destructor Throwable only once every timer is gone — observed: '
            . json_encode(['thrown' => $thrown, 'pending' => $pendingAtThrow])
      );
   })
);
