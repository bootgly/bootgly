<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI;


use function intdiv;
use function microtime;
use Closure;
use Throwable;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Schedule\Catchups;
use Bootgly\ACI\Schedule\Events;
use Bootgly\ACI\Schedule\Job;
use Bootgly\ACI\Schedule\Lock;
use Bootgly\ACI\Schedule\State;


/**
 * Cron-style job scheduler — registry and dispatch engine.
 *
 * Jobs are declared fluently via add(); a worker calls tick() once per minute
 * to dispatch every job whose cadence matches. Locking, last-run state and
 * lifecycle events are applied here (the parent), never in Job.
 *
 * Distinct from the I/O Fiber scheduler `ACI/Events/Scheduler`.
 */
class Schedule
{
   // * Data
   /**
    * Registered jobs.
    *
    * @var array<int,Job>
    */
   public private(set) array $Jobs = [];

   // * Metadata
   /**
    * Whether any registered job declares a 6-field sub-minute cron expression.
    */
   public bool $subminute {
      get {
         foreach ($this->Jobs as $Job) {
            if (isSet($Job->Cron) && $Job->Cron->subminute === true) {
               return true;
            }
         }

         return false;
      }
   }
   /**
    * Last dispatched whole-minute slot per 5-field job on mixed sub-minute schedules.
    *
    * @var array<int,int>
    */
   private array $dispatched = [];
   /**
    * Last-run persistence (catch-up policy + bookkeeping).
    */
   private State $State;


   public function __construct ()
   {
      // !
      $this->State = new State();
   }

   /**
    * Register a job and return it for fluent configuration.
    *
    * @param Closure|class-string $Task
    */
   public function add (string $id, Closure|string $Task): Job
   {
      $Job = new Job($id, $Task);

      $this->Jobs[] = $Job;

      // :
      return $Job;
   }

   /**
    * Dispatch every job whose cadence matches the given timestamp.
    *
    * On mixed schedules containing at least one 6-field sub-minute job,
    * 5-field jobs fire at most once per matching minute even on a late wakeup
    * after `:00`, while pure 5-field schedules keep minute-level dispatch.
    */
   public function tick (int $timestamp): void
   {
      $subminute = $this->subminute;
      $minute = intdiv($timestamp, 60);

      foreach ($this->Jobs as $key => $Job) {
         // ? Skip jobs that never had a cadence declared
         if (isSet($Job->Cron) === false) {
            continue;
         }

         // ? Keep 5-field jobs at once per matching minute on mixed sub-minute schedules
         if ($subminute === true && $Job->Cron->subminute === false && ($this->dispatched[$key] ?? null) === $minute) {
            continue;
         }

         if ($Job->Cron->check($timestamp)) {
            if ($subminute === true && $Job->Cron->subminute === false) {
               $this->dispatched[$key] = $minute;
            }

            $this->dispatch($Job, $timestamp);
         }
      }
   }

   /**
    * Catch-up pass for missed runs, run once on worker boot.
    *
    * For each job, compare the last-run timestamp with the next due time: when
    * a run was missed, `Catchups::Once` dispatches once now, while
    * `Catchups::Skip` simply advances the baseline. Jobs that never ran get a
    * baseline so history does not trigger a flood of catch-ups.
    */
   public function recover (int $now): void
   {
      foreach ($this->Jobs as $Job) {
         // ? Skip jobs that never had a cadence declared
         if (isSet($Job->Cron) === false) {
            continue;
         }

         $last = $this->State->fetch($Job->id);

         // ? Never ran: set baseline, no catch-up
         if ($last === 0) {
            $this->State->update($Job->id, $now);
            continue;
         }

         // ? Was a scheduled run missed since $last?
         $missed = $Job->Cron->advance($last) <= $now;

         if ($missed === false) {
            continue;
         }

         // ? Once: run now; Skip: drop missed runs and advance the baseline
         if ($Job->Catchup === Catchups::Once) {
            $this->dispatch($Job, $now); // updates state to $now
         }
         else {
            $this->State->update($Job->id, $now);

            $Emitter = Emitter::$Instance;
            $Emitter->check(Events::Skipped) && $Emitter->emit(Events::Skipped, $Job->id, 'catchup-skip');
         }
      }
   }

   /**
    * Run a single due job: lock (if enabled), execute, record, release.
    *
    * The task runs inside a Throwable guard so one job's failure can never kill
    * the worker; failures surface as a `Failed` event instead.
    */
   private function dispatch (Job $Job, int $now): void
   {
      $Emitter = Emitter::$Instance;

      // ? Overlap prevention: bail out when another holder owns the lock
      $Lock = null;
      if ($Job->locked) {
         try {
            $Lock = new Lock($Job->id);

            if ($Lock->acquire() === false) {
               $Emitter->check(Events::Skipped) && $Emitter->emit(Events::Skipped, $Job->id, 'overlap');
               return;
            }
         }
         catch (Throwable $Throwable) {
            $Lock?->release();
            $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job->id, $Throwable);
            return;
         }
      }

      // @
      $Emitter->check(Events::Started) && $Emitter->emit(Events::Started, $Job->id, $Job);

      $started = microtime(true);

      try {
         $Job->run();

         $duration = (microtime(true) - $started) * 1000;
         $Emitter->check(Events::Finished) && $Emitter->emit(Events::Finished, $Job->id, $duration);
      }
      catch (Throwable $Throwable) {
         $Emitter->check(Events::Failed) && $Emitter->emit(Events::Failed, $Job->id, $Throwable);
      }
      finally {
         try {
            $this->State->update($Job->id, $now);
         }
         finally {
            $Lock?->release();
         }
      }
   }
}
