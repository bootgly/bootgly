<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Events;


use const PHP_INT_MAX;
use function count;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function intdiv;
use function is_finite;
use function is_int;
use function is_nan;
use function max;
use function microtime;
use function min;
use function pcntl_async_signals;
use function var_export;
use Closure;
use InvalidArgumentException;
use SplMinHeap;
use Throwable;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Guard;


/**
 * Backend-agnostic timer scheduler implementing the `Scheduler::defer()` /
 * `cancel()` and `Repeating::repeat()` semantics across wall-clock one-shots,
 * monotonic nanosecond one-shots, and fixed-grid monotonic recurring timers.
 *
 * Keeps zero dependency on `WPI` or any I/O backend (`Io\Poll`, `stream_select`)
 * so any event loop can compose it directly. Exposes `public private(set) int $pending`
 * and `public private(set) int $next` for O(1), zero-method-call empty and
 * idle-repeater fast paths in reactor hot paths.
 */
final class Timers
{
   /**
    * Shortest recurring interval, in seconds: `repeat()` raises a shorter one
    * up to it, so no interval can turn a reactor into a busy loop.
    */
   public const float RESOLUTION = 0.001;
   /**
    * Longest recurring interval, in seconds (about 31 years): `repeat()`
    * refuses a longer one — its nanosecond deadline must stay an integer.
    */
   public const float HORIZON = 1_000_000_000.0;
   // ! Leftover heap entries tolerated before a rebuild is worth its walk
   private const int SLACK = 64;

   // * Metadata
   /** @var array<int,array{deadline:float,Callback:Closure}> */
   private array $Timers = [];
   /** @var array<int,array{deadline:int,Callback:Closure}> */
   private array $MonotonicTimers = [];
   /** @var array<int,array{deadline:int,interval:int,Callback:Closure}> */
   private array $Repeaters = [];
   /** @var SplMinHeap<array{int,int}> */
   private SplMinHeap $Schedule;
   private int $stale = 0;
   private int $timer = 0;
   /**
    * Live timer count across wall-clock one-shots, monotonic one-shots, and
    * recurring timers — enables O(1) empty-set skips in hot loops.
    */
   public private(set) int $pending = 0;
   /**
    * Nearest live recurring monotonic deadline (nanoseconds) when only
    * repeaters are pending, or `0` when one-shots exist or no repeaters are
    * active — enables O(1), zero-call idle-repeater skips in hot loops.
    */
   public private(set) int $next = 0;
   // ! Cached heap-top repeater deadline so one-shot cancel()/fire() skips SPL heap calls
   private int $repeaterNext = 0;


   public function __construct ()
   {
      $this->Schedule = new SplMinHeap;
   }

   /**
    * Register a one-shot callback. The clock domain is selected by type:
    * a float is a wall-clock `microtime(true)` deadline in seconds; an int
    * is a monotonic `hrtime(true)` deadline in nanoseconds.
    *
    * @throws InvalidArgumentException When `$deadline` is `NAN`.
    */
   public function defer (float|int $deadline, Closure $Callback): int
   {
      if (is_int($deadline) === false && is_nan($deadline)) {
         throw new InvalidArgumentException('A timer deadline cannot be NAN.');
      }

      $ID = ++$this->timer;

      // ?: Monotonic deadlines are integer nanoseconds; wall-clock are float seconds.
      if (is_int($deadline)) {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Callback,
         ];
      }
      else {
         $this->Timers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Callback,
         ];
      }
      $this->pending++;
      $this->next = 0;

      return $ID;
   }

   /**
    * Register a callback that runs every `$interval` seconds on a fixed
    * monotonic grid until cancelled.
    *
    * @param float $interval Seconds between runs; below `RESOLUTION` it is
    *    raised up to it.
    * @param Closure(int):void $Callback Runs with the monotonic nanosecond
    *    instant the run was due at.
    * @param float $slack Optional wakeup-coalescing slack in seconds.
    *
    * @throws InvalidArgumentException When `$interval` or `$slack` is invalid.
    */
   public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int
   {
      // ? `is_finite()` refuses NAN and both infinities
      if (is_finite($interval) === false || $interval <= 0.0 || $interval > self::HORIZON) {
         $given = var_export($interval, true);

         throw new InvalidArgumentException(
            "A recurring interval must be a positive, finite number of seconds up to the horizon: {$given} given."
         );
      }

      if (is_finite($slack) === false || $slack < 0.0) {
         $given = var_export($slack, true);

         throw new InvalidArgumentException(
            "A recurring slack must be a finite number of seconds, zero or more: {$given} given."
         );
      }

      // ! Whole nanoseconds from here on: the grid is integer arithmetic
      $period = max(self::RESOLUTION, $interval);
      $intervalNS = (int) ($period * 1_000_000_000);
      $deadline = (int) hrtime(true) + $intervalNS;
      if ($slack > 0.0) {
         $quantum = (int) (min($period, max(self::RESOLUTION, $slack)) * 1_000_000_000);
         $deadline += ($quantum - $deadline % $quantum) % $quantum;
      }

      $ID = ++$this->timer;
      $this->Repeaters[$ID] = [
         'deadline' => $deadline,
         'interval' => $intervalNS,
         'Callback' => $Callback,
      ];
      $this->Schedule->insert([$deadline, $ID]);
      $this->pending++;
      $this->sync();

      return $ID;
   }

   /**
    * Cancel a one-shot or recurring timer before its next run.
    *
    * @param null|Closure():void $OnGuard Optional fork/process guard invoked around closure release.
    */
   public function cancel (int $ID, null|Closure $OnGuard = null): bool
   {
      if (isset($this->Timers[$ID])) {
         if ($OnGuard !== null) {
            $OnGuard();
            if (isset($this->Timers[$ID]) === false) {
               return false;
            }
         }
         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->Timers[$ID];
            $this->pending--;
            unset($this->Timers[$ID]);
            $this->next = ($this->Timers === [] && $this->MonotonicTimers === [])
               ? $this->repeaterNext
               : 0;
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         finally {
            if ($gc) { // @phpstan-ignore if.alwaysFalse
               gc_enable();
            }
         }
         try {
            unset($Entry);
         }
         finally {
            if ($OnGuard !== null) {
               $OnGuard();
            }
         }

         return true;
      }

      if (isset($this->MonotonicTimers[$ID])) {
         if ($OnGuard !== null) {
            $OnGuard();
            if (isset($this->MonotonicTimers[$ID]) === false) {
               return false;
            }
         }
         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->MonotonicTimers[$ID];
            $this->pending--;
            unset($this->MonotonicTimers[$ID]);
            $this->next = ($this->Timers === [] && $this->MonotonicTimers === [])
               ? $this->repeaterNext
               : 0;
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         finally {
            if ($gc) { // @phpstan-ignore if.alwaysFalse
               gc_enable();
            }
         }
         try {
            unset($Entry);
         }
         finally {
            if ($OnGuard !== null) {
               $OnGuard();
            }
         }

         return true;
      }

      if (isset($this->Repeaters[$ID])) {
         if ($OnGuard !== null) {
            $OnGuard();
            if (isset($this->Repeaters[$ID]) === false) {
               return false;
            }
         }
         if (pcntl_async_signals() === false) {
            $Entry = null;
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->Repeaters[$ID];
            $this->pending--;
            unset($this->Repeaters[$ID]);
            if ($this->Repeaters === []) {
               $this->Schedule = new SplMinHeap;
               $this->stale = 0;
            }
            else if (++$this->stale > self::SLACK && $this->stale > count($this->Repeaters)) {
               $this->compact();
            }
            $this->sync();
            if ($gc) {
               gc_enable();
            }
            try {
               unset($Entry);
            }
            finally {
               if ($OnGuard !== null) {
                  $OnGuard();
               }
            }

            return true;
         }
         $Entry = null;
         $thrown = false;
         try {
            $async = false;
            $gc = false;
            try {
               Guard::mask($async);
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
               $Entry = $this->Repeaters[$ID];
               $this->pending--;
               unset($this->Repeaters[$ID]);
               if ($this->Repeaters === []) {
                  $this->Schedule = new SplMinHeap;
                  $this->stale = 0;
               }
               else if (++$this->stale > self::SLACK && $this->stale > count($this->Repeaters)) {
                  $this->compact();
               }
               $this->sync();
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
               if ($async) {
                  Guard::sync($async, true, $OnGuard);
               }
            }
         }
         catch (Throwable $Throwable) {
            $thrown = true;
            throw $Throwable;
         }
         finally {
            if ($Entry !== null) {
               try {
                  unset($Entry);
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($thrown === false) {
                     throw $Dtor;
                  }
                  Guard::discard($Dtor, $OnGuard);
               }
               finally {
                  if ($OnGuard !== null) {
                     $OnGuard();
                  }
               }
            }
         }

         return true;
      }

      return false;
   }

   /**
    * Run every due timer and return the nearest remaining deadline in seconds
    * (or `null` when no timers remain or the host loop stopped mid-tick).
    *
    * @param null|Closure():bool $Running Returns `false` when the host loop stopped.
    * @param null|Closure():void $OnGuard Optional fork/process guard invoked after callbacks/destructors.
    */
   public function tick (null|Closure $Running = null, null|Closure $OnGuard = null): null|float
   {
      if ($this->pending === 0) {
         return null;
      }

      // ? Recurring timers only, none due — common worker shape (watchdog/idle reapers):
      //   one clock read and the heap top bound the wait without walking any map.
      if ($this->Timers === [] && $this->MonotonicTimers === [] && $this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         $nowMonotonic = (int) hrtime(true);
         if ($deadline > $nowMonotonic && isset($this->Repeaters[$ID])) {
            return ($deadline - $nowMonotonic) / 1_000_000_000;
         }
      }

      $now = $this->Timers !== [] ? microtime(true) : 0.0;
      $nowMonotonic = ($this->MonotonicTimers !== [] || $this->Repeaters !== [])
         ? (int) hrtime(true)
         : 0;
      $fired = false;

      if ($this->Timers !== []) {
         $fired = $this->fire($this->Timers, $now, $Running, $OnGuard);
         if ($Running !== null && $Running() === false) {
            return null;
         }
      }

      if ($this->MonotonicTimers !== []) {
         $fired = $this->fire($this->MonotonicTimers, $nowMonotonic, $Running, $OnGuard) || $fired;
         if ($Running !== null && $Running() === false) {
            return null;
         }
      }

      if ($this->Repeaters !== []) {
         $fired = $this->pulse($nowMonotonic, $Running, $OnGuard) || $fired;
         if ($Running !== null && $Running() === false) {
            return null;
         }
      }

      if ($this->pending === 0) {
         return null;
      }

      // @ Re-read only needed clocks after callbacks fired so a newly-nearest timer is never overslept
      if ($fired) {
         return $this->bound();
      }

      return $this->bound($now, $nowMonotonic);
   }

   /**
    * Compute the nearest remaining timer wait in seconds (or `null` when none
    * are pending), optionally reusing already-read wall/monotonic clocks.
    */
   public function bound (null|float $now = null, null|int $nowMonotonic = null): null|float
   {
      if ($this->pending === 0) {
         return null;
      }

      $wait = null;
      if ($this->Timers !== []) {
         $now ??= microtime(true);
         foreach ($this->Timers as $Timer) {
            $remaining = max(0.0, $Timer['deadline'] - $now);
            if ($wait === null || $remaining < $wait) {
               $wait = $remaining;
            }
         }
      }
      if ($this->MonotonicTimers !== [] || $this->Repeaters !== []) {
         $nowMonotonic ??= (int) hrtime(true);
         foreach ($this->MonotonicTimers as $Timer) {
            $remaining = max(0.0, ($Timer['deadline'] - $nowMonotonic) / 1_000_000_000);
            if ($wait === null || $remaining < $wait) {
               $wait = $remaining;
            }
         }
         if ($this->Repeaters !== []) {
            $next = $this->peek();
            $this->sync();
            if ($next < PHP_INT_MAX) {
               $remaining = max(0.0, ($next - $nowMonotonic) / 1_000_000_000);
               if ($wait === null || $remaining < $wait) {
                  $wait = $remaining;
               }
            }
         }
      }

      return $wait;
   }

   /**
    * Clear every scheduled timer iteratively on loop teardown.
    *
    * @param null|Closure():void $OnGuard Optional fork/process guard between destructors.
    */
   public function clear (null|Throwable &$First = null, null|Closure $OnGuard = null): void
   {
      Guard::drain($this->Timers, $First, $OnGuard);
      Guard::drain($this->MonotonicTimers, $First, $OnGuard);
      $this->Schedule = new SplMinHeap;
      $this->stale = 0;
      $this->repeaterNext = 0;
      $this->next = 0;
      Guard::drain($this->Repeaters, $First, $OnGuard);
      // ? A repeater destructor may have registered a new timer via `repeat()`
      if ($this->Repeaters !== [] && $this->Schedule->isEmpty()) {
         $this->compact();
      }
      $this->pending = count($this->Timers) + count($this->MonotonicTimers) + count($this->Repeaters);
      $this->sync();
   }

   /**
    * Fire all due entries from one one-shot timer map (wall-clock or monotonic).
    *
    * @template T of float|int
    * @param array<int,array{deadline:T,Callback:Closure}> $Timers
    * @param T $now
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function fire (
      array &$Timers,
      float|int $now,
      null|Closure $Running,
      null|Closure $OnGuard,
   ): bool
   {
      $due = [];
      $gc = gc_enabled();
      try {
         if ($gc) {
            gc_disable();
         }
         foreach ($Timers as $ID => $Entry) {
            if ($Entry['deadline'] <= $now) {
               $due[] = $ID;
            }
         }
         unset($Entry);
         if ($gc) {
            $gc = false;
            gc_enable();
         }
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse
            gc_enable();
         }
      }

      $fired = false;
      foreach ($due as $ID) {
         $Timer = null;
         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            // ? Cancelled by an earlier callback of this pass
            if (isset($Timers[$ID])) {
               $Timer = $Timers[$ID];
               $this->pending--;
               unset($Timers[$ID]);
               $this->next = ($this->Timers === [] && $this->MonotonicTimers === [])
                  ? $this->repeaterNext
                  : 0;
            }
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         finally {
            if ($gc) { // @phpstan-ignore if.alwaysFalse
               gc_enable();
            }
         }
         if ($Timer === null) {
            continue;
         }
         $fired = true;

         try {
            try {
               ($Timer['Callback'])();
            }
            catch (Throwable $Throwable) {
               Guard::discard($Throwable, $OnGuard);
               // One failed timeout callback must not tear down the event loop.
            }
         }
         finally {
            if ($OnGuard !== null) {
               $OnGuard();
            }
            try {
               unset($Timer);
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            finally {
               if ($OnGuard !== null) {
                  $OnGuard();
               }
            }
         }

         if ($Running !== null && $Running() === false) {
            return true;
         }
      }

      return $fired;
   }

   /**
    * Run every recurring callback due at `$now` once and advance it to the
    * next point on its fixed grid after `$now`.
    *
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function pulse (int $now, null|Closure $Running, null|Closure $OnGuard): bool
   {
      $fired = false;

      // @@ Read the heap from the property on every turn: a callback may replace it
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         if ($deadline > $now) {
            break;
         }
         $this->Schedule->extract();

         $Repeater = $this->Repeaters[$ID] ?? null;
         if ($Repeater === null) {
            $this->stale--;
            continue;
         }

         $due = $deadline;
         $interval = $Repeater['interval'];
         $deadline += $interval;
         if ($deadline <= $now) {
            $deadline += $interval * (intdiv($now - $deadline, $interval) + 1);
         }
         $this->Repeaters[$ID]['deadline'] = $deadline;
         $this->Schedule->insert([$deadline, $ID]);
         $this->sync();

         $fired = true;
         try {
            ($Repeater['Callback'])($due);
         }
         catch (Throwable $Throwable) {
            if ($OnGuard !== null) {
               $OnGuard();
            }
            try {
               Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => $ID]);
            }
            finally {
               Guard::discard($Throwable, $OnGuard);
            }
         }
         finally {
            if ($OnGuard !== null) {
               $OnGuard();
            }
            try {
               unset($Repeater);
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($OnGuard !== null) {
                  $OnGuard();
               }
               try {
                  Throwables::notify($Dtor, ['origin' => 'loop.repeat', 'id' => $ID]);
               }
               finally {
                  Guard::discard($Dtor, $OnGuard);
               }
            }
            finally {
               if ($OnGuard !== null) {
                  $OnGuard();
               }
            }
         }

         if ($Running !== null && $Running() === false) {
            break;
         }
      }

      $this->sync();

      return $fired;
   }

   /**
    * Refresh the cached monotonic fast-path deadline `$next` without mutating `$Schedule`.
    */
   private function sync (): void
   {
      if ($this->Repeaters === [] || $this->Schedule->isEmpty()) {
         $this->repeaterNext = 0;
      }
      else {
         [$deadline, $ID] = $this->Schedule->top();
         $this->repeaterNext = ($deadline > 0 && isset($this->Repeaters[$ID])) ? $deadline : 0;
      }

      $this->next = ($this->Timers === [] && $this->MonotonicTimers === [])
         ? $this->repeaterNext
         : 0;
   }

   /**
    * Read the nearest recurring deadline, dropping stopped entries that surfaced.
    */
   private function peek (): int
   {
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         if (isset($this->Repeaters[$ID])) {
            return $deadline;
         }

         $this->Schedule->extract();
         $this->stale--;
      }

      return PHP_INT_MAX;
   }

   /**
    * Rebuild the recurring heap from live repeaters, shedding leftover entries.
    */
   private function compact (): void
   {
      /** @var SplMinHeap<array{int, int}> $Schedule */
      $Schedule = new SplMinHeap;
      foreach ($this->Repeaters as $ID => $Repeater) {
         $Schedule->insert([$Repeater['deadline'], $ID]);
      }
      $this->Schedule = $Schedule;
      $this->stale = 0;
   }
}
