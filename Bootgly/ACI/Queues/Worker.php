<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use const SIGINT;
use const SIGQUIT;
use const SIGTERM;
use function function_exists;
use function is_finite;
use function is_string;
use function is_subclass_of;
use function max;
use function memory_get_usage;
use function microtime;
use function min;
use function pcntl_signal_dispatch;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Code\__String\Bytes;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Process\Supervisor;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Queue;


/**
 * Queue consume loop.
 *
 * `tick()` processes at most one due job; `run()` drives a long-running worker
 * over the portable `ACI\Events\Watcher` loop (zero `usleep()` polling,
 * synchronous `SIGTERM`/`SIGINT`/`SIGQUIT` graceful stop after any in-flight
 * job finishes, periodic stale-claim recovery, optional memory-ceiling recycle
 * returning `Supervisor::RECYCLE` (`75`), and `--stop-when-empty`).
 *
 * A handler failure never escapes — it is caught and turned into a retry
 * (release + backoff) or a dead-letter (bury) once attempts are exhausted,
 * surfacing as `Processed` / `Failed` events. A lost lease (`complete()`,
 * `release()` or `bury()` returning `false`) emits `Failed` with a concrete
 * `RuntimeException` cause and lets the worker keep running; a real driver
 * exception emits `Failed` and rethrows.
 */
class Worker
{
   /**
    * Maximum consecutive jobs drained per loop pass before yielding back to
    * `Watcher` so signals, reaper timers and lag probes never starve under a
    * continuous backlog.
    */
   private const int BURST = 16;

   // * Config
   public Config $Config;

   // * Metadata
   private Queue $Queue;
   /** Whether graceful stop has been requested for the active `run()` loop. */
   public private(set) bool $stopping = false;
   /** Whether the last `run()` stopped because the worker reached its memory ceiling. */
   public private(set) bool $recycled = false;
   /** Number of jobs attempted during the last/current `run()`. */
   public private(set) int $processed = 0;
   /** Effective memory ceiling in bytes during the last/current `run()` (`0` when disabled). */
   public private(set) int $memory = 0;
   private null|Watcher $Loop = null;
   private bool $owned = false;
   private null|int $haltedAt = null;
   private null|int $burstTimer = null;
   private null|int $pollTimer = null;
   private null|int $recoverTimer = null;


   /**
    * Create a worker that drains the given queue using its configuration.
    *
    * @param Queue $Queue Queue to drain.
    * @param Config $Config Queue configuration.
    */
   public function __construct (Queue $Queue, Config $Config)
   {
      // * Config
      $this->Config = $Config;

      // * Metadata
      $this->Queue = $Queue;
   }

   /**
    * Process at most one due job; true when one was handled, false when idle.
    */
   public function tick (): bool
   {
      $Job = $this->Queue->reserve();
      // ?
      if ($Job === null) {
         return false;
      }

      // @
      $this->process($Job);

      // :
      return true;
   }

   /**
    * Drain queued jobs in process, in due order, using the real driver's claim path.
    *
    * Intended for tests and deterministic local execution. Processes at most
    * `$max` jobs (`0` = until the queue has no claimable job). When
    * `$ignoreDelay` is `true`, delayed jobs are claimed in due order as if
    * their availability timestamps had elapsed (including delayed follow-up
    * jobs enqueued by earlier handlers). When `$OnFailure` is provided, a
    * failing job is buried immediately, reported via `Events::Failed`, and
    * handed to `$OnFailure($Job, $Throwable)` without waiting through retry
    * backoffs.
    *
    * Intended for in-process test execution. When using `$ignoreDelay: true`,
    * construct `Worker` with the same `Config` instance shared by the backing
    * queue driver so the temporary claim-step clock override reaches `reserve()`.
    *
    * @param int $max Maximum jobs to process (`0` = unlimited until empty).
    * @param bool $ignoreDelay Claim delayed jobs too, in due order.
    * @param null|Closure(Job,Throwable):void $OnFailure Immediate failure callback.
    *
    * @throws InvalidArgumentException When `$max` is negative.
    *
    * @return int Number of jobs processed.
    */
   public function drain (
      int $max = 0,
      bool $ignoreDelay = false,
      null|Closure $OnFailure = null
   ): int
   {
      if ($max < 0) {
         throw new InvalidArgumentException("Worker drain max must be zero or positive, {$max} given.");
      }

      $this->stopping = false;
      $this->processed = 0;
      $drained = 0;

      // @@
      while ($this->stopping === false && ($max === 0 || $drained < $max)) {
         $Job = $this->claim($ignoreDelay);
         if ($Job === null) {
            break;
         }

         $this->process($Job, $OnFailure);
         $drained++;
         $this->processed++;
      }

      // :
      return $drained;
   }

   /**
    * Run the long-running consume loop on `ACI\Events\Watcher`.
    *
    * Returns `0` on clean shutdown (`stop()`, `SIGTERM`/`SIGINT`/`SIGQUIT`, or
    * `$stopWhenEmpty`) and `Supervisor::RECYCLE` (`75`) when the worker exits
    * cleanly after crossing its `$memory` ceiling (measured via
    * `memory_get_usage(true)` after each finished job).
    *
    * @param float $sleep Idle poll interval in seconds (`> 0.0`, default `0.1`).
    * @param float $recover Stale-claim recovery interval in seconds (`0.0` disables periodic recovery; boot recovery still runs).
    * @param int|string $memory Real memory ceiling in bytes or `Bytes::parse()` size (e.g. `'128M'`); `0` disables recycling.
    * @param bool $stopWhenEmpty Exit cleanly with `0` once the queue has no due job.
    * @param null|Watcher $Loop Optional portable loop (defaults to a fresh `Watcher`).
    *
    * @throws InvalidArgumentException On invalid `$sleep`, `$recover` or `$memory`.
    *
    * @return int Exit status (`0` for clean stop/empty, `Supervisor::RECYCLE` for memory recycle).
    */
   public function run (
      float $sleep = 0.1,
      float $recover = 10.0,
      int|string $memory = 0,
      bool $stopWhenEmpty = false,
      null|Watcher $Loop = null
   ): int
   {
      // ? Validate bounds
      if (is_finite($sleep) === false || $sleep <= 0.0 || $sleep > Watcher::HORIZON) {
         throw new InvalidArgumentException('Worker sleep interval must be a positive finite number of seconds up to the horizon.');
      }
      if (is_finite($recover) === false || $recover < 0.0 || $recover > Watcher::HORIZON) {
         throw new InvalidArgumentException('Worker recover interval must be zero or a positive finite number of seconds up to the horizon.');
      }

      $memoryBytes = is_string($memory) ? Bytes::parse($memory) : $memory;
      if ($memoryBytes < 0) {
         throw new InvalidArgumentException("Worker memory limit must be zero or positive, {$memoryBytes} given.");
      }

      // ? Guard against a ceiling at or below boot baseline (would recycle-loop infinitely)
      $baseline = memory_get_usage(true);
      if ($memoryBytes > 0 && $memoryBytes <= $baseline) {
         $memoryBytes = 0;
      }

      // ! Reset run state
      $this->stopping = false;
      $this->recycled = false;
      $this->processed = 0;
      $this->memory = $memoryBytes;

      $owned = $Loop === null;
      $Loop ??= new Watcher();
      $this->Loop = $Loop;
      $this->owned = $owned;
      $this->haltedAt = null;
      $this->burstTimer = null;
      $this->pollTimer = null;
      $this->recoverTimer = null;
      $PCNTL = function_exists('pcntl_signal_dispatch');

      try {
         // @ Install graceful stop traps when this worker owns the loop
         if ($owned && function_exists('pcntl_signal')) {
            $stop = function (): void {
               $this->stop();
            };

            $Loop->trap(SIGTERM, $stop);
            $Loop->trap(SIGINT, $stop);
            $Loop->trap(SIGQUIT, $stop);
         }

         // ! Recover stale claims left by any previously crashed worker
         $this->Queue->recover();

         $drain = function () use ($Loop, $PCNTL, $memoryBytes, $stopWhenEmpty, &$drain): void {
            $this->burstTimer = null;
            $count = 0;

            // @@ Drain up to BURST jobs per pass, checking signals and memory after every job
            while ($this->stopping === false && $count < self::BURST) {
               if ($this->tick() === false) {
                  if ($stopWhenEmpty) {
                     $this->stop();
                  }

                  return;
               }

               $this->processed++;
               $count++;

               if ($PCNTL) {
                  pcntl_signal_dispatch();
               }
               if ($this->stopping) { // @phpstan-ignore if.alwaysFalse (signal dispatch or handler may call stop())
                  return;
               }

               if ($memoryBytes > 0 && memory_get_usage(true) >= $memoryBytes) {
                  $this->recycled = true;
                  $this->stop();

                  return;
               }
            }

            // @ More work may remain: yield once to the loop so timers/signals run, then continue immediately
            if ($this->stopping === false && $count >= self::BURST) {
               $this->burstTimer = $Loop->defer($Loop->Clock->tick, $drain);
            }
         };

         // @ Idle poll timer (no usleep!) and periodic stale-claim reaper
         $this->pollTimer = $Loop->repeat($sleep, function () use ($drain): void {
            if ($this->burstTimer === null) {
               $drain();
            }
         });
         if ($recover > 0.0) {
            $this->recoverTimer = $Loop->repeat($recover, function (): void {
               if ($this->stopping === false) {
                  $this->Queue->recover();
               }
            });
         }

         // @ Run the initial drain pass immediately on loop entry
         $this->burstTimer = $Loop->defer($Loop->Clock->tick, $drain);

         $Loop->loop();
      }
      finally {
         if ($owned) {
            $Loop->destroy();
         }
         else {
            if ($this->burstTimer !== null) {
               $Loop->cancel($this->burstTimer);
            }
            if ($this->pollTimer !== null) {
               $Loop->cancel($this->pollTimer);
            }
            if ($this->recoverTimer !== null) {
               $Loop->cancel($this->recoverTimer);
            }
            if ($this->haltedAt !== null && $Loop->destructions === $this->haltedAt) {
               $Loop->loop = true;
            }
         }
         $this->burstTimer = null;
         $this->pollTimer = null;
         $this->recoverTimer = null;
         $this->owned = false;
         $this->haltedAt = null;
         $this->Loop = null;
      }

      // :
      return $this->recycled ? Supervisor::RECYCLE : 0;
   }

   /**
    * Request a graceful stop: finishes any in-flight job and exits `run()`.
    *
    * Destroys the loop only when `Worker` created it; on an externally
    * injected `Watcher`, cancels only this worker's own timers and halts
    * `loop()` while keeping caller streams, timers, Fibers and signal traps intact.
    */
   public function stop (): void
   {
      $this->stopping = true;

      $Loop = $this->Loop;
      // ?
      if ($Loop === null) {
         return;
      }

      if ($this->owned) {
         $Loop->destroy();

         return;
      }

      if ($this->burstTimer !== null) {
         $Loop->cancel($this->burstTimer);
         $this->burstTimer = null;
      }
      if ($this->pollTimer !== null) {
         $Loop->cancel($this->pollTimer);
         $this->pollTimer = null;
      }
      if ($this->recoverTimer !== null) {
         $Loop->cancel($this->recoverTimer);
         $this->recoverTimer = null;
      }

      if ($Loop->loop) {
         $this->haltedAt = $Loop->destructions;
         $Loop->loop = false;
      }
   }

   /**
    * Claim the next job through the real driver, advancing the Config Clock only
    * for the claim step when `$ignoreDelay` is `true`.
    */
   private function claim (bool $ignoreDelay): null|Job
   {
      if ($ignoreDelay === false) {
         return $this->Queue->reserve();
      }

      $OriginalClosure = $this->Config->clock;
      $OriginalClock = $this->Config->Clock;
      $originalNow = $OriginalClock->time;
      // ! Fits 11-digit File::format() prefixes and BIGINT reserved_until without overflow
      $ceiling = 99_999_999_999 - max(1, $this->Config->visibility);
      $future = min($ceiling, max(32_503_680_000, $originalNow + 31_536_000));
      $FutureClock = Clock::adapt(static fn (): int => $future);

      $this->Config->Clock = $FutureClock;
      try {
         return $this->Queue->reserve();
      }
      finally {
         if ($OriginalClosure !== null) {
            $this->Config->clock = $OriginalClosure;
         }
         else {
            $this->Config->Clock = $OriginalClock;
         }
      }
   }

   /**
    * Run a job's handler under a Throwable guard, then ack / retry / bury.
    *
    * A lost lease (`complete()`, `release()`, `bury()` returning `false`) emits
    * `Events::Failed` with a concrete `RuntimeException` cause and lets the
    * worker keep running; a real driver exception emits `Events::Failed` and
    * rethrows.
    *
    * @param null|Closure(Job,Throwable):void $OnFailure Optional immediate failure handler (used by `drain()`).
    */
   private function process (Job $Job, null|Closure $OnFailure = null): void
   {
      $Emitter = Emitter::$Instance;
      $started = microtime(true);
      $Failed = null;

      $Job->bind(fn (): bool => $this->Queue->renew($Job));
      try {
         $class = $Job->Handler;

         // ? Refuse to instantiate anything that is not a declared Handler — defence in
         //   depth against a tampered store driving `new $class` (covers non-existent and
         //   non-Handler classes alike). PHPStan trusts the class-string<Handler> type;
         //   the persisted store is not trustworthy.
         // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse
         if (is_subclass_of($class, Handler::class) === false) {
            throw new RuntimeException("Invalid job handler: {$class}");
         }

         $Handler = new $class();
         $Handler->handle($Job);
      }
      catch (Throwable $Throwable) {
         $Failed = $Throwable;
      }
      finally {
         $Job->bind(null);
      }

      // ?: Handler succeeded — acknowledge outside the handler try so an ack failure never retries a completed handler
      if ($Failed === null) {
         try {
            $completed = $this->Queue->complete($Job);
         }
         catch (Throwable $AckError) {
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $AckError, false);

            throw $AckError;
         }

         if ($completed === false) {
            $AckError = new RuntimeException(
               "Failed to acknowledge completed job {$Job->id} on queue {$this->Queue->name}."
            );
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $AckError, false);

            return;
         }

         $duration = (microtime(true) - $started) * 1000;
         // @ Emit Processed outside any retry try so a failing listener never re-executes a completed job
         $Emitter->check(Events::Processed) && $Emitter->emit(Events::Processed, $Job, $duration);

         return;
      }

      // ?: Immediate failure callback (drain()) — bury right away and invoke caller closure
      if ($OnFailure !== null) {
         try {
            $buried = $this->Queue->bury($Job);
         }
         catch (Throwable $DriverError) {
            $Error = new RuntimeException(
               "Failed to bury job {$Job->id} on queue {$this->Queue->name}: {$DriverError->getMessage()}",
               0,
               $DriverError
            );
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);

            throw $Error;
         }

         if ($buried === false) {
            $Error = new RuntimeException(
               "Failed to bury job {$Job->id} on queue {$this->Queue->name}.",
               0,
               $Failed
            );
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);
         }
         else {
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Failed, false);
         }

         $OnFailure($Job, $Failed);

         return;
      }

      // ? Exhausted attempts → dead-letter; otherwise requeue with backoff
      $failures = $Job->attempts + 1;

      if ($failures >= $this->Config->attempts) {
         try {
            $buried = $this->Queue->bury($Job);
         }
         catch (Throwable $DriverError) {
            $Error = new RuntimeException(
               "Failed to bury job {$Job->id} on queue {$this->Queue->name}: {$DriverError->getMessage()}",
               0,
               $DriverError
            );
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);

            throw $Error;
         }

         if ($buried === false) {
            $Error = new RuntimeException(
               "Failed to bury job {$Job->id} on queue {$this->Queue->name}.",
               0,
               $Failed
            );
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);

            return;
         }

         $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Failed, false);

         return;
      }

      $delay = $this->Config->backoff->delay($failures, $this->Config->base);
      try {
         $released = $this->Queue->release($Job, $delay);
      }
      catch (Throwable $DriverError) {
         $Error = new RuntimeException(
            "Failed to release job {$Job->id} on queue {$this->Queue->name}: {$DriverError->getMessage()}",
            0,
            $DriverError
         );
         $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);

         throw $Error;
      }

      if ($released === false) {
         $Error = new RuntimeException(
            "Failed to release job {$Job->id} on queue {$this->Queue->name}.",
            0,
            $Failed
         );
         $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Error, false);

         return;
      }

      $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Failed, true);
   }
}
