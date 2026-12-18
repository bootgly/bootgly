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
use Bootgly\WPI\Events\Poll\Kernel;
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

      // # 8. Delay admission refuses unstarted, running, and already-seated Fibers without leaking orphan timers or double-seating, and stays idempotent for active sleepers under both sync and async signals
      $Loop = new Poll($Connections);
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $previousAsync = pcntl_async_signals(false);
      try {
         $Unstarted = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $unstartedOk = $Loop->schedule($Unstarted, new Delay(60.0));
         $afterUnstarted = [$timers($Loop), $sleepers($Loop)];

         $runningOk = null;
         $Running = new Fiber(static function () use ($Loop, &$runningOk): void {
            $Current = Fiber::getCurrent();
            if ($Current !== null) {
               $runningOk = $Loop->schedule($Current, new Delay(60.0));
            }
         });
         $Running->start();
         $afterRunning = [$timers($Loop), $sleepers($Loop)];

         $Seated = new Fiber(static function (): void {
            Fiber::suspend('tick');
         });
         $Seated->start();
         $tickOk = $Loop->schedule($Seated, null);
         $doubleSeatOk = $Loop->schedule($Seated, new Delay(60.0));
         $seatedSuspended = $Seated->isSuspended();
         $afterDouble = [$timers($Loop), $sleepers($Loop)];

         $Waiter = new Fiber(static function () use ($Pair): void {
            if (is_array($Pair)) {
               Fiber::suspend(Readiness::read($Pair[0]));
            }
         });
         $ioReadiness = $Waiter->start();
         $ioOk = $Loop->schedule($Waiter, $ioReadiness);
         $ioDelayOk = $Loop->schedule($Waiter, new Delay(60.0));
         $waiterSuspended = $Waiter->isSuspended();
         $afterIoDelay = [$timers($Loop), $sleepers($Loop)];

         $SyncSleeper = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $SyncSleeper->start();
         $syncSleep1 = $Loop->schedule($SyncSleeper, new Delay(60.0));
         $syncSleep2 = $Loop->schedule($SyncSleeper, new Delay(60.0));
         $afterSyncSleep = [$timers($Loop), $sleepers($Loop)];

         $AsyncSleeper = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $AsyncSleeper->start();
         pcntl_async_signals(true);
         $asyncSleep1 = $Loop->schedule($AsyncSleeper, new Delay(60.0));
         $asyncSleep2 = $Loop->schedule($AsyncSleeper, new Delay(60.0));
         $afterAsyncSleep = [$timers($Loop), $sleepers($Loop)];
         $asyncTickDelayOk = $Loop->schedule($Seated, new Delay(60.0));
         $asyncIoDelayOk = $Loop->schedule($Waiter, new Delay(60.0));
         $asyncSeatedStill = $Seated->isSuspended() && $Waiter->isSuspended();
         $afterAsyncRefusals = [$timers($Loop), $sleepers($Loop)];
      }
      finally {
         pcntl_async_signals($previousAsync);
      }

      $Loop->destroy();
      if (is_array($Pair)) {
         fclose($Pair[0]);
         fclose($Pair[1]);
      }
      yield assert(
         assertion: $unstartedOk === false
            && $afterUnstarted === [0, [0, 0]]
            && $runningOk === false
            && $afterRunning === [0, [0, 0]]
            && $tickOk === true
            && $doubleSeatOk === false
            && $seatedSuspended === true
            && $afterDouble === [0, [0, 0]]
            && $ioOk === true
            && $ioDelayOk === false
            && $waiterSuspended === true
            && $afterIoDelay === [0, [0, 0]]
            && $syncSleep1 === true
            && $syncSleep2 === true
            && $afterSyncSleep === [1, [1, 1]]
            && $asyncSleep1 === true
            && $asyncSleep2 === true
            && $afterAsyncSleep === [2, [2, 2]]
            && $asyncTickDelayOk === false
            && $asyncIoDelayOk === false
            && $asyncSeatedStill === true
            && $afterAsyncRefusals === [2, [2, 2]],
         description: 'schedule($Fiber, Delay) refuses unstarted, running, tick-seated, and I/O-seated Fibers without resuming them or leaking timers, and stays idempotent on sleepers under sync and async signals — observed: '
            . json_encode([
               'unstarted' => [$unstartedOk, $afterUnstarted],
               'running' => [$runningOk, $afterRunning],
               'tick' => [$tickOk, $doubleSeatOk, $seatedSuspended, $afterDouble],
               'io' => [$ioOk, $ioDelayOk, $waiterSuspended, $afterIoDelay],
               'syncSleep' => [$syncSleep1, $syncSleep2, $afterSyncSleep],
               'asyncSleep' => [$asyncSleep1, $asyncSleep2, $afterAsyncSleep, $asyncTickDelayOk, $asyncIoDelayOk, $asyncSeatedStill, $afterAsyncRefusals],
            ])
      );

      // # 9. Delay admission unseats a buried Fiber from $Graveyard under both sync (delay) and async (queue) modes
      $GraveyardProp = new ReflectionProperty(Fibers::class, 'Graveyard');
      $GravesProp = new ReflectionProperty(Fibers::class, 'graves');
      $Noop = static function (): void {};
      $Loop = new Poll($Connections);
      $FibersObj = $Scheduler->getValue($Loop);
      $previousAsync = pcntl_async_signals(false);
      try {
         $BuriedSync = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $BuriedSync->start();
         $TokSync1 = Cancellation::open(new stdClass);
         $Loop->attach($BuriedSync, new stdClass, $Noop, $Noop, $TokSync1);
         $Loop->schedule($BuriedSync, null);
         (new Fiber(static function () use ($TokSync1): void {
            $TokSync1->cancel();
         }))->start();
         $syncBuriedBefore = $GravesProp->getValue($FibersObj) === true
            && count($GraveyardProp->getValue($FibersObj)) === 1;
         $TokSync2 = Cancellation::open(new stdClass);
         $Loop->attach($BuriedSync, new stdClass, $Noop, $Noop, $TokSync2);
         $syncReseatOk = $Loop->schedule($BuriedSync, new Delay(60.0));
         $syncBuriedAfter = $GravesProp->getValue($FibersObj) === false
            && $GraveyardProp->getValue($FibersObj) === [];

         $BuriedAsync = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $BuriedAsync->start();
         $TokAsync1 = Cancellation::open(new stdClass);
         $Loop->attach($BuriedAsync, new stdClass, $Noop, $Noop, $TokAsync1);
         $Loop->schedule($BuriedAsync, null);
         (new Fiber(static function () use ($TokAsync1): void {
            $TokAsync1->cancel();
         }))->start();
         $asyncBuriedBefore = $GravesProp->getValue($FibersObj) === true
            && count($GraveyardProp->getValue($FibersObj)) === 1;
         $TokAsync2 = Cancellation::open(new stdClass);
         $Loop->attach($BuriedAsync, new stdClass, $Noop, $Noop, $TokAsync2);
         pcntl_async_signals(true);
         $asyncReseatOk = $Loop->schedule($BuriedAsync, new Delay(60.0));
         $asyncBuriedAfter = $GravesProp->getValue($FibersObj) === false
            && $GraveyardProp->getValue($FibersObj) === [];
         $graveyardSleeps = [$timers($Loop), $sleepers($Loop)];
      }
      finally {
         pcntl_async_signals($previousAsync);
      }
      $Loop->destroy();
      yield assert(
         assertion: $syncBuriedBefore
            && $syncReseatOk === true
            && $syncBuriedAfter
            && $asyncBuriedBefore
            && $asyncReseatOk === true
            && $asyncBuriedAfter
            && $graveyardSleeps === [2, [2, 2]],
         description: 'sleep() unseats buried Fibers from $Graveyard on both sync delay() and async queue() paths — observed: '
            . json_encode([
               'sync' => [$syncBuriedBefore, $syncReseatOk, $syncBuriedAfter],
               'async' => [$asyncBuriedBefore, $asyncReseatOk, $asyncBuriedAfter],
               'sleeps' => $graveyardSleeps,
            ])
      );

      // # 10. queue() handles Delay admission cleanly after fork under async signals without rejecting, and drive() clears $verifiedPid + guards post-queue()
      $StateProp = new ReflectionProperty(Fibers::class, 'State');
      $GuardProp = new ReflectionProperty(Fibers::class, 'Guard');
      $KernelProp = new ReflectionProperty(Poll::class, 'Kernel');
      $KernelPidProp = new ReflectionProperty(Kernel::class, 'pid');
      $Watcher10 = new class {
         public function reading (mixed $Socket): void {}
      };
      $myPid = (int) getmypid();

      // ! Subcase 10a: real fork under async signals bypassing Poll::schedule()'s pre-guard
      //   so Fibers::queue()'s Delay pre-guard + $entryPid capture + Guard::mask() run directly
      $forkDelayOk = true;
      $forkDetail = 'skipped-no-pcntl_fork';
      if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
         $LoopFork = new Poll($Connections);
         $PairFork = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if (is_array($PairFork)) {
            $LoopFork->add($PairFork[0], Poll::EVENT_READ, $Watcher10);
         }
         $FibersFork = $Scheduler->getValue($LoopFork);
         $StateFork = $StateProp->getValue($FibersFork);
         $ForkFiber = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $ForkFiber->start();
         $PipeFork = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $childPid = pcntl_fork();
         if ($childPid === 0) {
            if (is_array($PipeFork)) {
               fclose($PipeFork[0]);
            }
            $prevAsyncChild = pcntl_async_signals(true);
            $admitted = false;
            $openBefore = false;
            $openAfter = true;
            $woke = false;
            $err = null;
            try {
               $openBefore = $StateFork->open;
               $readsFork = [];
               $writesFork = [];
               $admitted = $FibersFork->schedule(
                  $ForkFiber,
                  new Delay(0.005),
                  Poll::SCHEDULE_READ,
                  $readsFork,
                  $writesFork,
                  [],
                  [],
                  [],
               );
               $openAfter = $StateFork->open;
               $err = $run($LoopFork, static fn (): bool => $ForkFiber->isTerminated(), 1.0);
               $woke = $ForkFiber->isTerminated();
            }
            catch (Throwable $Throwable) {
               $err = $Throwable->getMessage();
            }
            finally {
               pcntl_async_signals($prevAsyncChild);
               $LoopFork->destroy();
            }
            $payload = json_encode([
               'openBefore' => $openBefore,
               'admitted' => $admitted,
               'openAfter' => $openAfter,
               'woke' => $woke,
               'err' => $err,
            ]);
            if (is_array($PipeFork)) {
               fwrite($PipeFork[1], (string) $payload);
               fclose($PipeFork[1]);
            }
            if (function_exists('posix_kill')) {
               posix_kill((int) getmypid(), SIGKILL);
            }
            exit(0);
         }
         if (is_array($PipeFork)) {
            fclose($PipeFork[1]);
            $rawFork = $childPid > 0 ? stream_get_contents($PipeFork[0]) : '';
            fclose($PipeFork[0]);
         }
         else {
            $rawFork = '';
         }
         if ($childPid > 0) {
            pcntl_waitpid($childPid, $forkStatus);
         }
         $LoopFork->destroy();
         if (is_array($PairFork)) {
            fclose($PairFork[0]);
            fclose($PairFork[1]);
         }
         $decodedFork = json_decode((string) $rawFork, true);
         $forkDetail = $decodedFork;
         $forkDelayOk = $childPid > 0
            && is_array($decodedFork)
            && ($decodedFork['openBefore'] ?? false) === true
            && ($decodedFork['admitted'] ?? false) === true
            && ($decodedFork['openAfter'] ?? true) === false
            && ($decodedFork['woke'] ?? false) === true
            && array_key_exists('err', $decodedFork)
            && $decodedFork['err'] === null;
      }

      // ! Subcase 10b: drive() must clear $verifiedPid across queue() on Delay AND run
      //   post-queue() fork guard if queue()'s return parameter teardown triggers cyclic GC (`PHP-1`)
      $LoopDrive = new Poll($Connections);
      $PairDrive = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if (is_array($PairDrive)) {
         $LoopDrive->add($PairDrive[0], Poll::EVENT_READ, $Watcher10);
      }
      $FibersDrive = $Scheduler->getValue($LoopDrive);
      $StateDrive = $StateProp->getValue($FibersDrive);
      $DriveMethod = new ReflectionMethod(Fibers::class, 'drive');
      $DelayFiber = new Fiber(static function (): void {
         Fiber::suspend('init');
         Fiber::suspend(new Delay(60.0));
      });
      $DelayFiber->start();
      $BindingsProp = new ReflectionProperty(Fibers::class, 'Bindings');
      $DriveTok = Cancellation::open(new stdClass);
      $LoopDrive->attach($DelayFiber, new stdClass, $Noop, $Noop, $DriveTok);
      $driveBindingId = (int) ($BindingsProp->getValue($FibersDrive)[$DelayFiber]['id'] ?? 0);
      $readsDrive = [];
      $writesDrive = [];
      $deliveredDrive = false;
      $verifiedPid = $myPid;
      $driveRes = $DriveMethod->invokeArgs($FibersDrive, [
         $DelayFiber,
         $StateDrive->generation,
         $driveBindingId,
         $DriveTok,
         0,
         $myPid,
         &$readsDrive,
         &$writesDrive,
         [],
         [],
         [],
         null,
         false,
         &$deliveredDrive,
         &$verifiedPid,
      ]);
      $driveSleeps = [$timers($LoopDrive), $sleepers($LoopDrive)];
      $LoopDrive->destroy();
      if (is_array($PairDrive)) {
         fclose($PairDrive[0]);
         fclose($PairDrive[1]);
      }

      // ! Subcase 10c: trigger a cyclic-GC fork right on queue()'s return parameter teardown
      //   so drive()'s post-queue() guard on $isDelay must abandon the inherited context
      $postQueueGuardFired = false;
      $gcEnabledBefore = gc_enabled();
      gc_enable();
      try {
         for ($pad = 0; $pad <= 12 && $postQueueGuardFired === false; $pad++) {
            $LoopGc = new Poll($Connections);
            $PairGc = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if (is_array($PairGc)) {
               $LoopGc->add($PairGc[0], Poll::EVENT_READ, $Watcher10);
            }
            $FibersGc = $Scheduler->getValue($LoopGc);
            $StateGc = $StateProp->getValue($FibersGc);
            $KernelGc = $KernelProp->getValue($LoopGc);
            $gcArmed = false;
            $gcTriggered = false;
            $GcFiber = new Fiber(static function () use (&$gcArmed): void {
               Fiber::suspend('init');
               $gcArmed = true;
               Fiber::suspend(new Delay(60.0));
            });
            $GcFiber->start();
            $GcTok = Cancellation::open(new stdClass);
            $LoopGc->attach($GcFiber, new stdClass, $Noop, $Noop, $GcTok);
            $gcBindId = (int) ($BindingsProp->getValue($FibersGc)[$GcFiber]['id'] ?? 0);

            gc_collect_cycles();
            $status = gc_status();
            $target = max(0, (int) $status['threshold'] - (int) $status['roots'] - $pad);
            $Cycles = [];
            for ($k = 0; $k < $target; $k++) {
               $Node = new stdClass;
               $Node->self = $Node;
               $Cycles[] = $Node;
            }
            $Boom = new class(static function () use (&$gcArmed, &$gcTriggered, $StateGc, $KernelGc, $KernelPidProp, $myPid): void {
               if ($gcArmed && $gcTriggered === false) {
                  $gcTriggered = true;
                  $StateGc->pid = $myPid + 99999;
                  $KernelPidProp->setValue($KernelGc, $myPid + 99999);
               }
            }) {
               // * Data
               /** @var Closure():void */
               private Closure $OnDrop;
               public null|object $Self = null;

               /** @param Closure():void $OnDrop */
               public function __construct (Closure $OnDrop)
               {
                  $this->OnDrop = $OnDrop;
               }

               public function __destruct ()
               {
                  ($this->OnDrop)();
               }
            };
            $Boom->Self = $Boom;
            $Cycles[] = $Boom;
            $Boom = null;
            // ! Release cycles into the root buffer without triggering GC yet
            $Cycles = [];

            $readsGc = [];
            $writesGc = [];
            $deliveredGc = false;
            $verifiedGc = $myPid;
            $gcRes = $DriveMethod->invokeArgs($FibersGc, [
               $GcFiber,
               $StateGc->generation,
               $gcBindId,
               $GcTok,
               0,
               $myPid,
               &$readsGc,
               &$writesGc,
               [],
               [],
               [],
               null,
               false,
               &$deliveredGc,
               &$verifiedGc,
            ]);
            if ($gcTriggered && $gcRes === true && $StateGc->open === false) {
               $postQueueGuardFired = true;
            }
            $gcArmed = false;
            $LoopGc->destroy();
            if (is_array($PairGc)) {
               fclose($PairGc[0]);
               fclose($PairGc[1]);
            }
         }
      }
      finally {
         gc_collect_cycles();
         if ($gcEnabledBefore === false) {
            gc_disable();
         }
      }

      yield assert(
         assertion: $forkDelayOk
            && $driveRes === true
            && $verifiedPid === 0
            && $driveSleeps === [1, [1, 1]]
            && $postQueueGuardFired === true,
         description: 'queue() handles forked Delay admission under async signals cleanly without rejecting, and drive() clears $verifiedPid + runs post-queue() guard on Delay — observed: '
            . json_encode([
               'fork' => $forkDetail,
               'drive' => [$driveRes, $verifiedPid, $driveSleeps],
               'postQueueGuard' => $postQueueGuardFired,
            ])
      );

      // # 11. execute() runs pre-$Enter fork guard, drops $Enter/$Leave/$Context, and calls abort() to bury the suspended Fiber even when Guard::discard($GuardError) throws
      $LoopExec = new Poll($Connections);
      $PairExec = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if (is_array($PairExec)) {
         $LoopExec->add($PairExec[0], Poll::EVENT_READ, $Watcher10);
      }
      $FibersExec = $Scheduler->getValue($LoopExec);
      $StateExec = $StateProp->getValue($FibersExec);
      $KernelExec = $KernelProp->getValue($LoopExec);
      $RealGuardExec = $GuardProp->getValue($FibersExec);

      $enterDropped = false;
      $openWhenEnterDropped = null;
      $contextDropped = false;
      $EnterTracker = new class(static function () use ($StateExec, &$enterDropped, &$openWhenEnterDropped): void {
         $enterDropped = true;
         $openWhenEnterDropped = $StateExec->open;
      }) {
         // * Data
         /** @var Closure():void */
         private Closure $OnDrop;

         /** @param Closure():void $OnDrop */
         public function __construct (Closure $OnDrop)
         {
            $this->OnDrop = $OnDrop;
         }

         public function __destruct ()
         {
            ($this->OnDrop)();
         }
      };
      $ContextTracker = new class(static function () use (&$contextDropped): void {
         $contextDropped = true;
      }) {
         // * Data
         /** @var Closure():void */
         private Closure $OnDrop;

         /** @param Closure():void $OnDrop */
         public function __construct (Closure $OnDrop)
         {
            $this->OnDrop = $OnDrop;
         }

         public function __destruct ()
         {
            ($this->OnDrop)();
         }
      };

      $ExecToken = Cancellation::open(new stdClass);
      $ExecFiber = new Fiber(static function () use ($ExecToken, $StateExec, $KernelExec, $KernelPidProp, $myPid): void {
         Fiber::suspend();
         // ! Evict binding while running (does not bury running Fiber), then suspend
         //   so execute()'s abort() must bury $ExecFiber into $Graveyard
         $ExecToken->cancel();
         $StateExec->pid = $myPid + 99999;
         $KernelPidProp->setValue($KernelExec, $myPid + 99999);
         Fiber::suspend('still-alive');
      });
      $ExecFiber->start();
      $EnterClosure = static function () use ($EnterTracker): void {
         unset($EnterTracker);
      };
      $LeaveClosure = static function (): void {
         throw new RuntimeException('leave-boom');
      };
      $LoopExec->attach($ExecFiber, $ContextTracker, $EnterClosure, $LeaveClosure, $ExecToken);
      $execBindingId = (int) ($BindingsProp->getValue($FibersExec)[$ExecFiber]['id'] ?? 0);
      $EnterTracker = null;
      $ContextTracker = null;
      $EnterClosure = null;
      $LeaveClosure = null;

      $execGuardCalls = 0;
      $GuardProp->setValue($FibersExec, static function () use (&$execGuardCalls, $StateExec, $KernelExec, $KernelPidProp, $RealGuardExec, $myPid): void {
         $execGuardCalls++;
         if ($execGuardCalls === 1) {
            // ! First guard() at execute() finally throws -> populates $GuardError
            throw new RuntimeException('guard-boom');
         }
         if ($execGuardCalls === 2) {
            // ! Second guard() at inner finally before Guard::discard() succeeds
            $StateExec->pid = $myPid;
            $KernelPidProp->setValue($KernelExec, $myPid);

            return;
         }
         if ($execGuardCalls === 3) {
            // ! Guard inside Guard::discard() loop succeeds
            return;
         }
         if ($execGuardCalls === 4) {
            // ! Guard in Guard::discard()'s finally simulates a fork and throws
            $StateExec->pid = $myPid + 99999;
            $KernelPidProp->setValue($KernelExec, $myPid + 99999);

            throw new RuntimeException('discard-guard-boom');
         }
         $RealGuardExec();
      });

      // ! Invoke execute() directly inside an outer Fiber so drive()'s contain() cannot mask abort()
      $ExecuteMethod = new ReflectionMethod(Fibers::class, 'execute');
      $caughtExec = null;
      $readsExec = [];
      $writesExec = [];
      $deliveredExec = false;
      $enteredExec = false;
      $Outer = new Fiber(static function () use (
         $ExecuteMethod,
         $FibersExec,
         $ExecFiber,
         $StateExec,
         $execBindingId,
         $ExecToken,
         &$readsExec,
         &$writesExec,
         &$deliveredExec,
         &$enteredExec,
         &$caughtExec,
      ): void {
         try {
            $ExecuteMethod->invokeArgs($FibersExec, [
               $ExecFiber,
               $StateExec->generation,
               $execBindingId,
               $ExecToken,
               0,
               &$readsExec,
               &$writesExec,
               [],
               [],
               [],
               null,
               &$deliveredExec,
               &$enteredExec,
            ]);
         }
         catch (Throwable $Throwable) {
            $caughtExec = $Throwable->getMessage();
         }
      });
      $Outer->start();
      $enterDroppedBeforeDestroy = $enterDropped;
      $contextDroppedBeforeDestroy = $contextDropped;
      $openBeforeDestroy = $openWhenEnterDropped;
      $buriedByAbort = $GravesProp->getValue($FibersExec) === true
         && ($GraveyardProp->getValue($FibersExec)[spl_object_id($ExecFiber)] ?? null) === $ExecFiber;
      $LoopExec->destroy();
      if (is_array($PairExec)) {
         fclose($PairExec[0]);
         fclose($PairExec[1]);
      }

      yield assert(
         assertion: $caughtExec === 'discard-guard-boom'
            && $enterDroppedBeforeDestroy === true
            && $contextDroppedBeforeDestroy === true
            && $openBeforeDestroy === false
            && $buriedByAbort === true
            && $execGuardCalls === 5,
         description: 'execute() runs pre-$Enter fork guard, drops $Enter/$Leave/$Context, and aborts (burying the suspended Fiber) even when Guard::discard($GuardError) throws — observed: '
            . json_encode([
               'caught' => $caughtExec,
               'enterDropped' => $enterDroppedBeforeDestroy,
               'contextDropped' => $contextDroppedBeforeDestroy,
               'openWhenEnterDropped' => $openBeforeDestroy,
               'buriedByAbort' => $buriedByAbort,
               'guardCalls' => $execGuardCalls,
            ])
      );
   }
);
