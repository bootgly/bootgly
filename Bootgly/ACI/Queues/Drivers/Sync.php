<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues\Drivers;


use function array_keys;
use function array_unique;
use function count;
use function is_subclass_of;
use function max;
use function microtime;
use function sort;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;


/**
 * In-memory synchronous queue driver for tests and local verification.
 *
 * Executes every enqueued job synchronously inside `enqueue()` with `Worker`
 * retry and dead-letter parity: runs up to `Config::$attempts` tries (without
 * sleeping), emits `Processed` / `Failed` on `Emitter::$Instance`, and records
 * completed jobs in `$Processed` and exhausted jobs in `$Failed` for test
 * inspection — touching neither disk nor Redis.
 */
class Sync extends Driver
{
   // * Metadata
   /**
    * Jobs that completed synchronously, keyed by queue name.
    *
    * @var array<string,list<Job>>
    */
   public private(set) array $Processed = [];
   /**
    * Jobs dead-lettered (buried), keyed by queue name.
    *
    * @var array<string,list<Job>>
    */
   public private(set) array $Failed = [];
   /**
    * Jobs manually released back into the ready store, keyed by queue name and job id.
    *
    * @var array<string,array<string,Job>>
    */
   private array $Ready = [];
   /**
    * Jobs reserved through `reserve()`, keyed by queue name and job id.
    *
    * @var array<string,array<string,Job>>
    */
   private array $Reserved = [];

   /**
    * Current Unix timestamp, in whole seconds, from the Config Clock.
    */
   private int $now {
      get => $this->Config->Clock->time;
   }


   /**
    * Execute the job synchronously up to `Config::$attempts`, recording the outcome
    * in `$Processed` or `$Failed`.
    *
    * @param string $queue Target queue name.
    * @param Job $Job Job to run synchronously.
    */
   public function enqueue (string $queue, Job $Job): bool
   {
      if ($Job->available <= 0) {
         $Job->postpone($this->now);
      }

      $Emitter = Emitter::$Instance;
      $maxAttempts = max(1, $this->Config->attempts);

      // @@ Mirror Worker retry/bury semantics synchronously without sleeping
      for ($try = 1; $try <= $maxAttempts; $try++) {
         $started = microtime(true);
         $succeeded = false;
         $duration = 0.0;

         try {
            $class = $Job->Handler;

            // ? Same defense-in-depth check as Worker::process()
            // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse
            if (is_subclass_of($class, Handler::class) === false) {
               throw new RuntimeException("Invalid job handler: {$class}");
            }

            $Handler = new $class();
            $Job->bind(fn (): bool => $this->renew($queue, $Job));
            try {
               $Handler->handle($Job);
            }
            finally {
               $Job->bind(null);
            }

            $duration = (microtime(true) - $started) * 1000;
            $this->Processed[$queue][] = $Job;
            $succeeded = true;
         }
         catch (Throwable $Throwable) {
            $failures = $Job->attempts + 1;

            if ($failures >= $maxAttempts) {
               $this->Failed[$queue][] = $Job;
               $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Throwable, false);

               return true;
            }

            $Job->attempt();
            $delay = $this->Config->backoff->delay($failures, $this->Config->base);
            $Job->postpone($this->now + $delay);
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job, $Throwable, true);
         }

         if ($succeeded) {
            $Emitter->check(Events::Processed) && $Emitter->emit(Events::Processed, $Job, $duration);

            return true;
         }
      }

      // :
      return true;
   }

   /**
    * Claim the next due job manually released to the in-memory store, or null when idle.
    *
    * @param string $queue Queue to claim from.
    */
   public function reserve (string $queue): null|Job
   {
      $now = $this->now;
      $Picked = null;
      $pickedId = null;

      // @@ Select the earliest due job (FIFO tie-breaker on equal timestamps)
      foreach ($this->Ready[$queue] ?? [] as $id => $Job) {
         if ($Job->available > $now) {
            continue;
         }

         if ($Picked === null || $Job->available < $Picked->available) {
            $Picked = $Job;
            $pickedId = $id;
         }
      }

      if ($Picked === null || $pickedId === null) {
         return null;
      }

      unset($this->Ready[$queue][$pickedId]);
      $this->Reserved[$queue][$pickedId] = $Picked;

      // :
      return $Picked;
   }

   /**
    * Acknowledge a reserved job.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to acknowledge.
    */
   public function complete (string $queue, Job $Job): bool
   {
      unset($this->Reserved[$queue][$Job->id]);
      $this->Processed[$queue][] = $Job;

      // :
      return true;
   }

   /**
    * Requeue a job into the in-memory ready store with a delay and incremented attempt.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to requeue.
    * @param int $delay Seconds until the job becomes due again.
    */
   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      unset($this->Reserved[$queue][$Job->id]);
      $Job->attempt();
      $Job->postpone($this->now + $delay);
      $this->Ready[$queue][$Job->id] = $Job;

      // :
      return true;
   }

   /**
    * Move a job to the in-memory dead-letter store (`$Failed`).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to dead-letter.
    */
   public function bury (string $queue, Job $Job): bool
   {
      unset($this->Reserved[$queue][$Job->id]);
      $this->Failed[$queue][] = $Job;

      // :
      return true;
   }

   /**
    * In-memory synchronous jobs have no cross-process stale claims to recover.
    *
    * @param string $queue Queue to recover stale claims for.
    */
   public function recover (string $queue): int
   {
      // :
      return 0;
   }

   /**
    * Number of pending ready jobs for a queue (`0` after synchronous execution).
    *
    * @param string $queue Queue to count.
    */
   public function count (string $queue): int
   {
      // :
      return count($this->Ready[$queue] ?? []);
   }

   /**
    * Clear all ready, reserved, processed and failed records for a queue.
    *
    * @param string $queue Queue to clear.
    */
   public function clear (string $queue): bool
   {
      unset(
         $this->Ready[$queue],
         $this->Reserved[$queue],
         $this->Processed[$queue],
         $this->Failed[$queue]
      );

      // :
      return true;
   }

   /**
    * Synchronous in-memory jobs have no expiring cross-process lease; renewal always succeeds.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to renew.
    */
   public function renew (string $queue, Job $Job): bool
   {
      // :
      return true;
   }

   /**
    * Enumerate all queue names seen by this in-memory driver.
    *
    * @return list<string>
    */
   public function list (): array
   {
      $names = array_unique([
         ...array_keys($this->Ready),
         ...array_keys($this->Reserved),
         ...array_keys($this->Processed),
         ...array_keys($this->Failed),
      ]);
      sort($names);

      // :
      return $names;
   }
}
