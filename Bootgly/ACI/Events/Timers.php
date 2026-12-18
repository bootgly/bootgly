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


use function count;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function intdiv;
use function is_finite;
use function is_int;
use function is_nan;
use function key;
use function max;
use function microtime;
use function min;
use function next;
use function pcntl_async_signals;
use function pcntl_signal_dispatch;
use function reset;
use function var_export;
use Closure;
use Fiber;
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
 * so any event loop can compose it directly. All three timer domains are backed
 * by min-heaps (`O(log N)` insert, `O(k log N)` due firing, `O(1)` amortized
 * peek with lazy deletion). One-shot heaps shed their cancelled entries by an
 * incremental rebuild that copies at most `STRIDE` entries per cancel and per
 * `tick()` (never one `O(N log N)` walk); swapping the rebuilt heap in still
 * frees the old one in a single `O(N)` release. Every heap change runs with
 * the cycle collector off — and asynchronous signals deferred when they are
 * on — so no destructor or handler re-enters a heap mid-change. A deferred
 * signal whose handler throws when the section ends leaves nothing half-done:
 * a `defer()` or `repeat()` it interrupts arms nothing, and a timer a pass has
 * already taken still runs before the throw goes on. Exposes
 * `public private(set)` `$pending`, `$next`, and `$monotonic` for O(1),
 * zero-method-call empty and idle fast paths in reactor hot loops.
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
   // ! Live entries one cancel copies into a one-shot heap being rebuilt
   private const int STRIDE = 256;

   // * Metadata
   /** @var array<int,array{deadline:float,Callback:Closure}> */
   private array $Timers = [];
   /** @var SplMinHeap<array{float,int}> */
   private SplMinHeap $WallSchedule;
   private int $staleWall = 0;
   /** @var list<array{float,int}> */
   private array $WallHeld = [];
   /** @var null|SplMinHeap<array{float,int}> */
   private null|SplMinHeap $WallShadow = null;
   private int $wallBoundary = 0;
   // ! Never above the nearest live wall-clock deadline: lowered by `defer()`
   //   and `restore()`, made exact by `bound()`
   private float $wallFloor = 0.0;
   /** @var array<int,array{deadline:int,Callback:Closure}|array{deadline:int,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}> */
   private array $MonotonicTimers = [];
   /** @var SplMinHeap<array{int,int}> */
   private SplMinHeap $MonotonicSchedule;
   /**
    * O(1) FIFO fast-lane for non-decreasing `sleep()` deadlines. Stays active
    * alongside `$MonotonicSchedule` (which holds `defer()` timers such as pool
    * trims or budgets and any out-of-order sleeps); `step()`, `bound()`, and
    * `align()` merge both sources in exact `(deadline, ID)` order.
    *
    * @var array<int,int>
    */
   private array $sleepQueueDeadlines = [];
   /** @var array<int,int> */
   private array $sleepQueueIds = [];
   private int $sleepQueueHead = 0;
   private int $sleepQueueTail = 0;
   private int $sleepQueueLast = 0;
   private int $staleSleep = 0;
   private int $staleMonotonic = 0;
   /** @var list<array{int,int}> */
   private array $MonotonicHeld = [];
   /** @var null|SplMinHeap<array{int,int}> */
   private null|SplMinHeap $MonotonicShadow = null;
   private int $monotonicBoundary = 0;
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
   /**
    * Nearest live monotonic deadline (nanoseconds) across recurring timers and
    * monotonic one-shots when no wall-clock one-shots exist (`0` otherwise) —
    * enables O(1) zero-call skips in hot loops even while arbitrary out-of-order
    * monotonic deadlines (e.g. async delays and deferral budgets) are armed.
    */
   public private(set) int $monotonic = 0;
   // ! Cached heap-top repeater deadline and nearest monotonic one-shot deadline
   private int $repeaterNext = 0;
   private int $monotonicNext = 0;


   public function __construct ()
   {
      $this->WallSchedule = new SplMinHeap;
      $this->MonotonicSchedule = new SplMinHeap;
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

      // ? An asynchronous signal handler may re-enter between two heap writes
      if (pcntl_async_signals()) {
         return $this->arm($deadline, $Callback);
      }

      // ! A cycle collected inside a heap insert runs destructors that may
      //   cancel or arm timers: no collection until the heaps agree again
      $gc = gc_enabled();
      try {
         if ($gc) {
            gc_disable();
         }
         $ID = $this->place($deadline, $Callback);
      }
      catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
         if ($gc) {
            gc_enable();
         }

         throw $Throwable;
      }
      if ($gc) {
         gc_enable();
      }

      return $ID;
   }

   /**
    * Register a monotonic one-shot sleep timer for a Fiber without allocating
    * a per-sleep closure. The caller supplies a worker-shared `$Wake`
    * trampoline invoked with `($Owner, $Fiber, $generation, $binding, $detach, $ID)`
    * and returning `true` when `$Fiber` remains strongly pinned (`refcount >= 2`).
    *
    * @internal
    * @param Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function sleep (
      int $deadline,
      Closure $Wake,
      object $Owner,
      Fiber $Fiber,
      int $generation,
      int $binding,
      int $detach,
   ): int
   {
      // ? An asynchronous signal handler may re-enter between two heap writes
      if (pcntl_async_signals()) {
         return $this->seat($deadline, $Wake, $Owner, $Fiber, $generation, $binding, $detach);
      }

      $gc = gc_enabled();
      try {
         if ($gc) {
            gc_disable();
         }
         $ID = $this->insert($deadline, $Wake, $Owner, $Fiber, $generation, $binding, $detach);
      }
      catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
         if ($gc) {
            gc_enable();
         }

         throw $Throwable;
      }
      if ($gc) {
         gc_enable();
      }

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

      $async = false;
      $gc = false;
      $ID = 0;
      try {
         self::enter($async, $gc);
         $ID = ++$this->timer;
         $this->Repeaters[$ID] = [
            'deadline' => $deadline,
            'interval' => $intervalNS,
            'Callback' => $Callback,
         ];
         $this->Schedule->insert([$deadline, $ID]);
         $this->pending++;
         $this->sync();
      }
      finally {
         $this->settle($async, $gc, $ID);
      }

      return $ID;
   }

   /**
    * Cancel a one-shot or recurring timer before its next run.
    *
    * Kept free of `finally` blocks on the main-stack synchronous path so PHP's
    * OPcache tracing JIT compiles hot cancellations; async-signal masking and
    * in-Fiber `FiberExit`-safe drops delegate to dedicated helpers.
    *
    * @param null|Closure():void $OnGuard Optional fork/process guard invoked around closure release.
    */
   public function cancel (int $ID, null|Closure $OnGuard = null): bool
   {
      if (isset($this->MonotonicTimers[$ID])) {
         if ($OnGuard !== null) {
            $OnGuard();
            if (isset($this->MonotonicTimers[$ID]) === false) {
               return false;
            }
         }
         if (pcntl_async_signals()) {
            return $this->mask($ID, 1, $OnGuard);
         }

         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->MonotonicTimers[$ID];
            $this->pending--;
            unset($this->MonotonicTimers[$ID]);
            if ($this->MonotonicTimers === []) {
               $this->MonotonicTimers = [];
               $this->sleepQueueDeadlines = [];
               $this->sleepQueueIds = [];
               $this->sleepQueueHead = 0;
               $this->sleepQueueTail = 0;
               $this->sleepQueueLast = 0;
               $this->staleSleep = 0;
               // ? Only the cancelled entry left: dropping it beats a new heap
               if ($this->MonotonicSchedule->isEmpty() === false) {
                  if ($this->MonotonicSchedule->count() === 1) {
                     $this->MonotonicSchedule->extract();
                  }
                  else {
                     $this->MonotonicSchedule = new SplMinHeap;
                  }
               }
               $this->staleMonotonic = 0;
               $this->MonotonicHeld = [];
               $this->MonotonicShadow = null;
               $this->monotonicNext = 0;
               $this->combine();
            }
            else if (isset($Entry['queued'])) {
               $this->staleSleep++;
               if ($this->monotonicNext === 0 || $Entry['deadline'] <= $this->monotonicNext) {
                  $this->align();
               }
               if (
                  $this->staleSleep > self::SLACK
                  && $this->staleSleep > ($this->sleepQueueTail - $this->sleepQueueHead - $this->staleSleep)
               ) {
                  $this->prune();
               }
            }
            else {
               $this->staleMonotonic++;
               // ? Behind the nearest entry: the heap top and its cached deadline stand
               if ($this->monotonicNext === 0 || $Entry['deadline'] <= $this->monotonicNext) {
                  $this->align();
               }
               if (
                  $this->MonotonicShadow !== null
                  || (
                     $this->staleMonotonic > self::SLACK
                     && $this->staleMonotonic > count($this->MonotonicTimers)
                  )
               ) {
                  if ($this->MonotonicShadow === null && $this->sleepQueueHead < $this->sleepQueueTail) {
                     $this->spill();
                  }
                  $swapped = $this->compact(
                     $this->MonotonicTimers,
                     $this->MonotonicSchedule,
                     $this->staleMonotonic,
                     $this->MonotonicShadow,
                     $this->monotonicBoundary,
                     $this->MonotonicHeld,
                  );
                  if ($swapped) {
                     $this->align();
                  }
               }
            }
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($gc) {
               gc_enable();
            }

            throw $Throwable;
         }
         if ($gc) {
            gc_enable();
         }
         if ($OnGuard !== null) {
            if (Fiber::getCurrent() === null) {
               try {
                  unset($Entry);
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (timer closure destructor may throw)
                  $OnGuard();

                  throw $Throwable;
               }
               $OnGuard();
            }
            else {
               self::release($Entry, $OnGuard);
            }
         }
         else {
            unset($Entry);
         }

         return true;
      }

      if (isset($this->Timers[$ID])) {
         if ($OnGuard !== null) {
            $OnGuard();
            if (isset($this->Timers[$ID]) === false) {
               return false;
            }
         }
         if (pcntl_async_signals()) {
            return $this->mask($ID, 0, $OnGuard);
         }

         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->Timers[$ID];
            $this->pending--;
            unset($this->Timers[$ID]);
            if ($this->Timers === []) {
               $this->Timers = [];
               // ? Only the cancelled entry left: dropping it beats a new heap
               if ($this->WallSchedule->count() === 1) {
                  $this->WallSchedule->extract();
               }
               else {
                  $this->WallSchedule = new SplMinHeap;
               }
               $this->staleWall = 0;
               $this->WallHeld = [];
               $this->WallShadow = null;
               $this->combine();
            }
            else {
               $this->staleWall++;
               if (
                  $this->WallShadow !== null
                  || ($this->staleWall > self::SLACK && $this->staleWall > count($this->Timers))
               ) {
                  $this->compact(
                     $this->Timers,
                     $this->WallSchedule,
                     $this->staleWall,
                     $this->WallShadow,
                     $this->wallBoundary,
                     $this->WallHeld,
                  );
               }
            }
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($gc) {
               gc_enable();
            }

            throw $Throwable;
         }
         if ($gc) {
            gc_enable();
         }
         if ($OnGuard !== null) {
            if (Fiber::getCurrent() === null) {
               try {
                  unset($Entry);
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (timer closure destructor may throw)
                  $OnGuard();

                  throw $Throwable;
               }
               $OnGuard();
            }
            else {
               self::release($Entry, $OnGuard);
            }
         }
         else {
            unset($Entry);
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
         if (pcntl_async_signals()) {
            return $this->mask($ID, 2, $OnGuard);
         }

         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            $Entry = $this->Repeaters[$ID];
            $this->pending--;
            unset($this->Repeaters[$ID]);
            if ($this->Repeaters === []) {
               $this->Repeaters = [];
               $this->Schedule = new SplMinHeap;
               $this->stale = 0;
            }
            else if (++$this->stale > self::SLACK && $this->stale > count($this->Repeaters)) {
               $this->rebuild($this->Repeaters, $this->Schedule, $this->stale);
            }
            $this->sync();
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($gc) {
               gc_enable();
            }

            throw $Throwable;
         }
         if ($gc) {
            gc_enable();
         }
         if ($OnGuard !== null) {
            if (Fiber::getCurrent() === null) {
               try {
                  unset($Entry);
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (timer closure destructor may throw)
                  $OnGuard();

                  throw $Throwable;
               }
               $OnGuard();
            }
            else {
               self::release($Entry, $OnGuard);
            }
         }
         else {
            unset($Entry);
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

      // ? A rebuild left open moves one stride per pass: cancels alone may never close it
      if ($this->WallShadow !== null || $this->MonotonicShadow !== null) {
         $this->advance();
      }

      $nowMonotonic = 0;

      // ? Pure monotonic timers (repeaters and/or monotonic one-shots), none due:
      //   one clock read bounds the wait without walking any map or toggling GC.
      if ($this->Timers === [] && $this->monotonic > 0) {
         $nowMonotonic = (int) hrtime(true);
         if ($nowMonotonic < $this->monotonic) {
            return ($this->monotonic - $nowMonotonic) / 1_000_000_000;
         }
      }

      // ? Recurring timers only, none due — common worker shape (watchdog/idle reapers):
      //   one clock read and the heap top bound the wait without walking any map.
      if ($this->Timers === [] && $this->MonotonicTimers === [] && $this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         if ($nowMonotonic === 0) {
            $nowMonotonic = (int) hrtime(true);
         }
         if ($deadline > $nowMonotonic && isset($this->Repeaters[$ID])) {
            return ($deadline - $nowMonotonic) / 1_000_000_000;
         }
      }

      $now = $this->Timers !== [] ? microtime(true) : 0.0;
      if ($nowMonotonic === 0 && ($this->MonotonicTimers !== [] || $this->Repeaters !== [])) {
         $nowMonotonic = (int) hrtime(true);
      }
      $fired = false;

      // ? A pass runs only when an entry may be due (held, or at or past the
      //   wall floor / exact monotonic top): no method call — and no cycle
      //   collection point — before the pass masks the GC
      if (
         $this->Timers !== []
         && ($this->WallHeld !== [] || $now >= $this->wallFloor)
      ) {
         $fired = $this->fire(
            $this->Timers,
            $this->WallSchedule,
            $this->staleWall,
            $this->WallHeld,
            $this->WallShadow,
            $now,
            $Running,
            $OnGuard,
         );
         if ($Running !== null && $Running() === false) {
            return null;
         }
      }

      if (
         $this->MonotonicTimers !== []
         && (
            $this->MonotonicHeld !== []
            || $this->monotonicNext === 0
            || $nowMonotonic >= $this->monotonicNext
         )
      ) {
         $fired = $this->fire(
            $this->MonotonicTimers,
            $this->MonotonicSchedule,
            $this->staleMonotonic,
            $this->MonotonicHeld,
            $this->MonotonicShadow,
            $nowMonotonic,
            $Running,
            $OnGuard,
            true,
         ) || $fired;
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
      // ! Peeking pops cancelled tops: no signal handler or destructor re-enters a heap meanwhile
      $async = false;
      $gc = false;
      try {
         self::enter($async, $gc);
         // ? Entries a suspended pass held aside are due: the next pass fires them
         if ($this->WallHeld !== []) {
            $this->restore($this->Timers, $this->WallSchedule, $this->staleWall, $this->WallHeld, false);
         }
         if ($this->MonotonicHeld !== []) {
            $this->restore(
               $this->MonotonicTimers,
               $this->MonotonicSchedule,
               $this->staleMonotonic,
               $this->MonotonicHeld,
               true,
            );
         }

         if ($this->Timers !== []) {
            $now ??= microtime(true);
            $nextWall = $this->peek($this->Timers, $this->WallSchedule, $this->staleWall);
            if ($nextWall !== null) {
               $this->wallFloor = $nextWall;
               $wait = max(0.0, $nextWall - $now);
            }
         }
         if ($this->MonotonicTimers !== [] || $this->Repeaters !== []) {
            $nowMonotonic ??= (int) hrtime(true);
            if ($this->MonotonicTimers !== []) {
               $nextQueue = null;
               if ($this->sleepQueueHead < $this->sleepQueueTail) {
                  while ($this->sleepQueueHead < $this->sleepQueueTail) {
                     $qID = $this->sleepQueueIds[$this->sleepQueueHead];
                     if (isset($this->MonotonicTimers[$qID])) {
                        $nextQueue = $this->sleepQueueDeadlines[$this->sleepQueueHead];
                        break;
                     }
                     unset(
                        $this->sleepQueueDeadlines[$this->sleepQueueHead],
                        $this->sleepQueueIds[$this->sleepQueueHead],
                     );
                     $this->sleepQueueHead++;
                     $this->staleSleep--;
                  }
                  if ($this->sleepQueueHead >= $this->sleepQueueTail) {
                     $this->sleepQueueDeadlines = [];
                     $this->sleepQueueIds = [];
                     $this->sleepQueueHead = 0;
                     $this->sleepQueueTail = 0;
                     $this->sleepQueueLast = 0;
                     $this->staleSleep = 0;
                  }
               }
               $nextHeap = $this->MonotonicSchedule->isEmpty() === false
                  ? $this->peek($this->MonotonicTimers, $this->MonotonicSchedule, $this->staleMonotonic)
                  : null;
               if ($nextQueue !== null && ($nextHeap === null || $nextQueue <= $nextHeap)) {
                  $nextMono = $nextQueue;
               }
               else {
                  $nextMono = $nextHeap;
               }
               $this->monotonicNext = ($nextMono !== null && $nextMono > 0) ? $nextMono : 0;
               if ($nextMono !== null) {
                  $remaining = max(0.0, ($nextMono - $nowMonotonic) / 1_000_000_000);
                  if ($wait === null || $remaining < $wait) {
                     $wait = $remaining;
                  }
               }
            }
            else {
               $this->MonotonicTimers = [];
               $this->monotonicNext = 0;
            }
            if ($this->Repeaters !== []) {
               $next = $this->peek($this->Repeaters, $this->Schedule, $this->stale);
               $this->sync();
               if ($next !== null) {
                  $remaining = max(0.0, ($next - $nowMonotonic) / 1_000_000_000);
                  if ($wait === null || $remaining < $wait) {
                     $wait = $remaining;
                  }
               }
            }
            else {
               $this->combine();
            }
         }
      }
      finally {
         self::leave($async, $gc);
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
      $this->WallSchedule = new SplMinHeap;
      $this->staleWall = 0;
      $this->WallHeld = [];
      $this->WallShadow = null;
      $this->next = 0;
      $this->monotonic = 0;
      Guard::drain($this->Timers, $First, $OnGuard);
      $this->MonotonicSchedule = new SplMinHeap;
      $this->sleepQueueDeadlines = [];
      $this->sleepQueueIds = [];
      $this->sleepQueueHead = 0;
      $this->sleepQueueTail = 0;
      $this->sleepQueueLast = 0;
      $this->staleSleep = 0;
      $this->staleMonotonic = 0;
      $this->MonotonicHeld = [];
      $this->MonotonicShadow = null;
      $this->monotonicNext = 0;
      $this->next = 0;
      $this->monotonic = 0;
      Guard::drain($this->MonotonicTimers, $First, $OnGuard);
      $this->Schedule = new SplMinHeap;
      $this->stale = 0;
      $this->repeaterNext = 0;
      $this->next = 0;
      $this->monotonic = 0;
      Guard::drain($this->Repeaters, $First, $OnGuard);

      // ! The drains ran destructors; the heaps are rebuilt with no re-entry
      $async = false;
      $gc = false;
      try {
         self::enter($async, $gc);
         // ? A destructor may have registered a new timer via `defer()` or `repeat()`
         if ($this->Timers !== []) {
            $this->rebuild($this->Timers, $this->WallSchedule, $this->staleWall);
            $this->WallHeld = [];
            $this->WallShadow = null;
         }
         if ($this->MonotonicTimers !== []) {
            $this->sleepQueueDeadlines = [];
            $this->sleepQueueIds = [];
            $this->sleepQueueHead = 0;
            $this->sleepQueueTail = 0;
            $this->sleepQueueLast = 0;
            $this->staleSleep = 0;
            foreach ($this->MonotonicTimers as $monoID => $MonoEntry) {
               if (isset($MonoEntry['queued'])) {
                  unset($this->MonotonicTimers[$monoID]['queued']);
               }
            }
            $this->rebuild($this->MonotonicTimers, $this->MonotonicSchedule, $this->staleMonotonic);
            $this->MonotonicHeld = [];
            $this->MonotonicShadow = null;
         }
         if ($this->Repeaters !== []) {
            $this->rebuild($this->Repeaters, $this->Schedule, $this->stale);
         }
         $this->pending = count($this->Timers) + count($this->MonotonicTimers) + count($this->Repeaters);
         $this->align();
         $this->sync();
      }
      finally {
         self::leave($async, $gc);
      }
   }

   /**
    * Cancel one timer entry while asynchronous signals are active (`pcntl_async_signals(true)`).
    *
    * @param 0|1|2 $bucket 0 = wall-clock one-shot, 1 = monotonic one-shot, 2 = repeater.
    * @param null|Closure():void $OnGuard
    */
   private function mask (int $ID, int $bucket, null|Closure $OnGuard): bool
   {
      $Entry = null;
      $found = false;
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
            if ($bucket === 0) {
               if (isset($this->Timers[$ID])) {
                  $Entry = $this->Timers[$ID];
                  $found = true;
                  $this->pending--;
                  unset($this->Timers[$ID]);
                  if ($this->Timers === []) {
                     $this->Timers = [];
                     // ? Only the cancelled entry left: dropping it beats a new heap
                     if ($this->WallSchedule->count() === 1) {
                        $this->WallSchedule->extract();
                     }
                     else {
                        $this->WallSchedule = new SplMinHeap;
                     }
                     $this->staleWall = 0;
                     $this->WallHeld = [];
                     $this->WallShadow = null;
                     $this->combine();
                  }
                  else {
                     $this->staleWall++;
                     if (
                        $this->WallShadow !== null
                        || ($this->staleWall > self::SLACK && $this->staleWall > count($this->Timers))
                     ) {
                        $this->compact(
                           $this->Timers,
                           $this->WallSchedule,
                           $this->staleWall,
                           $this->WallShadow,
                           $this->wallBoundary,
                           $this->WallHeld,
                        );
                     }
                  }
               }
            }
            else if ($bucket === 1) {
               if (isset($this->MonotonicTimers[$ID])) {
                  $Entry = $this->MonotonicTimers[$ID];
                  $found = true;
                  $this->pending--;
                  unset($this->MonotonicTimers[$ID]);
                  if ($this->MonotonicTimers === []) {
                     $this->MonotonicTimers = [];
                     $this->sleepQueueDeadlines = [];
                     $this->sleepQueueIds = [];
                     $this->sleepQueueHead = 0;
                     $this->sleepQueueTail = 0;
                     $this->sleepQueueLast = 0;
                     $this->staleSleep = 0;
                     // ? Only the cancelled entry left: dropping it beats a new heap
                     if ($this->MonotonicSchedule->isEmpty() === false) {
                        if ($this->MonotonicSchedule->count() === 1) {
                           $this->MonotonicSchedule->extract();
                        }
                        else {
                           $this->MonotonicSchedule = new SplMinHeap;
                        }
                     }
                     $this->staleMonotonic = 0;
                     $this->MonotonicHeld = [];
                     $this->MonotonicShadow = null;
                     $this->monotonicNext = 0;
                     $this->combine();
                  }
                  else if (isset($Entry['queued'])) {
                     $this->staleSleep++;
                     if ($this->monotonicNext === 0 || $Entry['deadline'] <= $this->monotonicNext) {
                        $this->align();
                     }
                     if (
                        $this->staleSleep > self::SLACK
                        && $this->staleSleep > ($this->sleepQueueTail - $this->sleepQueueHead - $this->staleSleep)
                     ) {
                        $this->prune();
                     }
                  }
                  else {
                     $this->staleMonotonic++;
                     // ? Behind the nearest entry: the heap top and its cached deadline stand
                     if ($this->monotonicNext === 0 || $Entry['deadline'] <= $this->monotonicNext) {
                        $this->align();
                     }
                     if (
                        $this->MonotonicShadow !== null
                        || (
                           $this->staleMonotonic > self::SLACK
                           && $this->staleMonotonic > count($this->MonotonicTimers)
                        )
                     ) {
                        if ($this->MonotonicShadow === null && $this->sleepQueueHead < $this->sleepQueueTail) {
                           $this->spill();
                        }
                        $swapped = $this->compact(
                           $this->MonotonicTimers,
                           $this->MonotonicSchedule,
                           $this->staleMonotonic,
                           $this->MonotonicShadow,
                           $this->monotonicBoundary,
                           $this->MonotonicHeld,
                        );
                        if ($swapped) {
                           $this->align();
                        }
                     }
                  }
               }
            }
            else if (isset($this->Repeaters[$ID])) {
               $Entry = $this->Repeaters[$ID];
               $found = true;
               $this->pending--;
               unset($this->Repeaters[$ID]);
               if ($this->Repeaters === []) {
                  $this->Repeaters = [];
                  $this->Schedule = new SplMinHeap;
                  $this->stale = 0;
               }
               else if (++$this->stale > self::SLACK && $this->stale > count($this->Repeaters)) {
                  $this->rebuild($this->Repeaters, $this->Schedule, $this->stale);
               }
               $this->sync();
            }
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
               $async = false;
               Guard::sync(true, true, $OnGuard);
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

      return $found;
   }

   /**
    * Release one cancelled timer entry inside a Fiber with `finally` so
    * `FiberExit` unwinds still invoke `$OnGuard`.
    *
    * @param Closure():void $OnGuard
    */
   private static function release (mixed &$Entry, Closure $OnGuard): void
   {
      try {
         $Entry = null;
      }
      finally {
         $OnGuard();
      }
   }

   /**
    * Register one one-shot while asynchronous signals are active
    * (`pcntl_async_signals(true)`): signals wait until the heaps agree again.
    */
   private function arm (float|int $deadline, Closure $Callback): int
   {
      $async = false;
      $gc = false;
      $ID = 0;
      try {
         self::enter($async, $gc);
         $ID = $this->place($deadline, $Callback);
      }
      finally {
         $this->settle($async, $gc, $ID);
      }

      return $ID;
   }

   /**
    * Register one Fiber sleep one-shot while asynchronous signals are active.
    *
    * @param Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function seat (
      int $deadline,
      Closure $Wake,
      object $Owner,
      Fiber $Fiber,
      int $generation,
      int $binding,
      int $detach,
   ): int
   {
      $async = false;
      $gc = false;
      $ID = 0;
      try {
         self::enter($async, $gc);
         $ID = $this->insert($deadline, $Wake, $Owner, $Fiber, $generation, $binding, $detach);
      }
      finally {
         $this->settle($async, $gc, $ID);
      }

      return $ID;
   }

   /**
    * Insert one Fiber sleep one-shot into the monotonic map and heap under the
    * caller's re-entry masks.
    *
    * @param Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function insert (
      int $deadline,
      Closure $Wake,
      object $Owner,
      Fiber $Fiber,
      int $generation,
      int $binding,
      int $detach,
   ): int
   {
      $ID = ++$this->timer;
      if (
         $this->MonotonicShadow === null
         && $this->MonotonicHeld === []
         && ($this->sleepQueueHead === $this->sleepQueueTail || $deadline >= $this->sleepQueueLast)
      ) {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Wake,
            'Owner' => $Owner,
            'Fiber' => $Fiber,
            'generation' => $generation,
            'binding' => $binding,
            'detach' => $detach,
            'queued' => true,
         ];
         $tail = $this->sleepQueueTail;
         $this->sleepQueueDeadlines[$tail] = $deadline;
         $this->sleepQueueIds[$tail] = $ID;
         $this->sleepQueueTail = $tail + 1;
         $this->sleepQueueLast = $deadline;
      }
      else {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Wake,
            'Owner' => $Owner,
            'Fiber' => $Fiber,
            'generation' => $generation,
            'binding' => $binding,
            'detach' => $detach,
         ];
         $Entry = [$deadline, $ID];
         // ? A rebuild in progress copies only the entries older than it
         if ($this->MonotonicShadow !== null) {
            $this->MonotonicShadow->insert($Entry);
         }
         $this->MonotonicSchedule->insert($Entry);
      }
      $this->pending++;
      if ($this->MonotonicHeld === [] && $deadline > 0) {
         if ($this->monotonicNext > 0) {
            if ($deadline < $this->monotonicNext) {
               $this->monotonicNext = $deadline;
               $this->combine();
            }
         }
         else if (count($this->MonotonicTimers) === 1) {
            $this->monotonicNext = $deadline;
            $this->combine();
         }
         else {
            $this->align();
         }
      }
      else {
         $this->align();
      }

      return $ID;
   }

   /**
    * Compact cancelled slots out of the `sleep()` FIFO fast-lane in place.
    */
   private function prune (): void
   {
      $head = $this->sleepQueueHead;
      $tail = $this->sleepQueueTail;
      if ($head >= $tail) {
         $this->sleepQueueDeadlines = [];
         $this->sleepQueueIds = [];
         $this->sleepQueueHead = 0;
         $this->sleepQueueTail = 0;
         $this->sleepQueueLast = 0;
         $this->staleSleep = 0;

         return;
      }

      $Deadlines = [];
      $Ids = [];
      $nextTail = 0;
      $last = 0;
      for ($i = $head; $i < $tail; $i++) {
         $ID = $this->sleepQueueIds[$i];
         if (isset($this->MonotonicTimers[$ID])) {
            $deadline = $this->sleepQueueDeadlines[$i];
            $Deadlines[$nextTail] = $deadline;
            $Ids[$nextTail] = $ID;
            $nextTail++;
            $last = $deadline;
         }
      }

      $this->sleepQueueDeadlines = $Deadlines;
      $this->sleepQueueIds = $Ids;
      $this->sleepQueueHead = 0;
      $this->sleepQueueTail = $nextTail;
      $this->sleepQueueLast = $last;
      $this->staleSleep = 0;
   }

   /**
    * Spill live entries from the `sleep()` FIFO fast-lane into
    * `$MonotonicSchedule` (and `$MonotonicShadow` if rebuilding).
    */
   private function spill (): void
   {
      $head = $this->sleepQueueHead;
      $tail = $this->sleepQueueTail;
      if ($head >= $tail) {
         return;
      }

      $Deadlines = $this->sleepQueueDeadlines;
      $Ids = $this->sleepQueueIds;
      $this->sleepQueueDeadlines = [];
      $this->sleepQueueIds = [];
      $this->sleepQueueHead = 0;
      $this->sleepQueueTail = 0;
      $this->sleepQueueLast = 0;
      $this->staleSleep = 0;

      for ($i = $head; $i < $tail; $i++) {
         $ID = $Ids[$i];
         if (isset($this->MonotonicTimers[$ID])) {
            unset($this->MonotonicTimers[$ID]['queued']);
            $Entry = [$Deadlines[$i], $ID];
            if ($this->MonotonicShadow !== null) {
               $this->MonotonicShadow->insert($Entry);
            }
            $this->MonotonicSchedule->insert($Entry);
         }
      }
   }

   /**
    * Register one one-shot in its map and heap, and in the rebuilt heap when
    * one is being built. The caller holds the re-entry masks.
    */
   private function place (float|int $deadline, Closure $Callback): int
   {
      $ID = ++$this->timer;

      // ?: Monotonic deadlines are integer nanoseconds; wall-clock are float seconds.
      if (is_int($deadline)) {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Callback,
         ];
         $Entry = [$deadline, $ID];
         // ? A rebuild in progress copies only the entries older than it
         if ($this->MonotonicShadow !== null) {
            $this->MonotonicShadow->insert($Entry);
         }
         $this->MonotonicSchedule->insert($Entry);
         $this->pending++;
         if ($this->MonotonicHeld === [] && $deadline > 0) {
            if ($this->monotonicNext > 0) {
               if ($deadline < $this->monotonicNext) {
                  $this->monotonicNext = $deadline;
                  $this->combine();
               }
            }
            else if (count($this->MonotonicTimers) === 1) {
               $this->monotonicNext = $deadline;
               $this->combine();
            }
            else {
               $this->align();
            }
         }
         else {
            $this->align();
         }

         return $ID;
      }

      $this->Timers[$ID] = [
         'deadline' => $deadline,
         'Callback' => $Callback,
      ];
      if ($deadline < $this->wallFloor || count($this->Timers) === 1) {
         $this->wallFloor = $deadline;
      }
      $Entry = [$deadline, $ID];
      // ? A rebuild in progress copies only the entries older than it
      if ($this->WallShadow !== null) {
         $this->WallShadow->insert($Entry);
      }
      $this->WallSchedule->insert($Entry);
      $this->pending++;
      $this->next = 0;
      $this->monotonic = 0;

      return $ID;
   }

   /**
    * Fire all due entries from one one-shot timer map and its min-heap.
    *
    * Only entries registered before this pass (`$ID <= $watermark`) fire now;
    * any past/zero-deadline timer registered by a callback during the pass is
    * held aside on the instance's held list and re-inserted when the pass
    * returns, so callbacks cannot spin the reactor within a single tick. A
    * pass that starts while another one is suspended (a Fiber-hosted tick)
    * takes over that pass's held entries first — they are due to it.
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param list<array{T,int}> $Held
    * @param null|SplMinHeap<array{T,int}> $Shadow
    * @param T $now
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function fire (
      array &$Timers,
      SplMinHeap &$Schedule,
      int &$stale,
      array &$Held,
      null|SplMinHeap &$Shadow,
      float|int $now,
      null|Closure $Running,
      null|Closure $OnGuard,
      bool $monotonic = false,
   ): bool
   {
      if ($Held !== []) {
         $this->restore($Timers, $Schedule, $stale, $Held, $monotonic);
      }
      if (Fiber::getCurrent() !== null) {
         return $this->wrap($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic);
      }

      try {
         $fired = $this->step($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, false);
      }
      catch (Throwable $Throwable) {
         $this->restore($Timers, $Schedule, $stale, $Held, $monotonic);

         throw $Throwable;
      }

      $this->restore($Timers, $Schedule, $stale, $Held, $monotonic);

      return $fired;
   }

   /**
    * Run `step()` inside a Fiber with `finally` so `FiberExit` unwinds still
    * restore any newly deferred past/zero-deadline entries.
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param list<array{T,int}> $Held
    * @param null|SplMinHeap<array{T,int}> $Shadow
    * @param T $now
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function wrap (
      array &$Timers,
      SplMinHeap &$Schedule,
      int &$stale,
      array &$Held,
      null|SplMinHeap &$Shadow,
      float|int $now,
      null|Closure $Running,
      null|Closure $OnGuard,
      bool $monotonic,
   ): bool
   {
      try {
         return $this->step($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, true);
      }
      finally {
         $this->restore($Timers, $Schedule, $stale, $Held, $monotonic);
      }
   }

   /**
    * Drain due one-shot timers up to `$now` in min-heap order.
    *
    * Kept free of `finally` blocks on the main-stack synchronous path so PHP's
    * OPcache tracing JIT compiles hot timer waves and batches consecutive
    * internal Fiber sleep wakeups under a single GC mask and `align()`.
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param list<array{T,int}> $Held
    * @param null|SplMinHeap<array{T,int}> $Shadow
    * @param T $now
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function step (
      array &$Timers,
      SplMinHeap &$Schedule,
      int &$stale,
      array &$Held,
      null|SplMinHeap &$Shadow,
      float|int $now,
      null|Closure $Running,
      null|Closure $OnGuard,
      bool $monotonic,
      bool $inFiber,
   ): bool
   {
      if ($inFiber || pcntl_async_signals()) {
         return $this->drain($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, $inFiber);
      }

      $watermark = $this->timer;
      $fired = false;
      $sleepGuarded = false;

      // @@ Read `$Schedule` on every turn: a callback may replace it via `clear()` or `compact()`
      while (true) {
         $Timer = null;
         $more = false;
         $needGuard = false;
         $sleepDrop = false;
         $sleepBatch = false;
         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            do {
               $rescan = false;
               $hasSleep = $monotonic && $this->sleepQueueHead < $this->sleepQueueTail;
               $heapDueDeadline = null;
               $heapDueId = 0;
               if ($hasSleep) {
                  while ($Schedule->isEmpty() === false) {
                     [$hDeadline, $hID] = $Schedule->top();
                     if ($hDeadline > $now) {
                        break;
                     }
                     if (isset($Timers[$hID]) === false) {
                        $Schedule->extract();
                        $stale--;
                        continue;
                     }
                     $heapDueDeadline = $hDeadline;
                     $heapDueId = $hID;
                     break;
                  }
                  while ($this->sleepQueueHead < $this->sleepQueueTail) {
                     $head = $this->sleepQueueHead;
                     $deadline = $this->sleepQueueDeadlines[$head];
                     if ($deadline > $now) {
                        break;
                     }
                     $ID = $this->sleepQueueIds[$head];
                     if (isset($Timers[$ID]) === false) {
                        unset(
                           $this->sleepQueueDeadlines[$head],
                           $this->sleepQueueIds[$head],
                        );
                        $this->sleepQueueHead = $head + 1;
                        $this->staleSleep--;
                        continue;
                     }
                     if (
                        $heapDueDeadline !== null
                        && ($heapDueDeadline < $deadline || ($heapDueDeadline === $deadline && $heapDueId < $ID))
                     ) {
                        break;
                     }
                     if ($ID > $watermark) {
                        unset(
                           $this->sleepQueueDeadlines[$head],
                           $this->sleepQueueIds[$head],
                        );
                        $this->sleepQueueHead = $head + 1;
                        unset($this->MonotonicTimers[$ID]['queued']);
                        $this->MonotonicHeld[] = [$deadline, $ID];
                        $this->monotonicNext = 0;
                        $this->combine();
                        continue;
                     }
                     if ($sleepGuarded === false && $OnGuard !== null) {
                        $needGuard = true;
                        break;
                     }

                     unset(
                        $this->sleepQueueDeadlines[$head],
                        $this->sleepQueueIds[$head],
                     );
                     $this->sleepQueueHead = $head + 1;
                     /** @var array{deadline:int,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true} $Timer */
                     $Timer = $Timers[$ID];
                     $this->pending--;
                     unset($Timers[$ID]);
                     $fired = true;
                     $sleepBatch = true;
                     /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake */
                     $Wake = $Timer['Callback'];
                     /** @var object $Owner */
                     $Owner = $Timer['Owner'];
                     /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
                     $Fiber = $Timer['Fiber'];
                     /** @var int $gen */
                     $gen = $Timer['generation'];
                     /** @var int $bind */
                     $bind = $Timer['binding'];
                     /** @var int $det */
                     $det = $Timer['detach'];
                     $pinned = $Wake($Owner, $Fiber, $gen, $bind, $det, $ID);
                     $Wake = null;
                     $Owner = null;
                     $Fiber = null;

                     if ($Timers === []) {
                        $Timers = [];
                        $this->sleepQueueDeadlines = [];
                        $this->sleepQueueIds = [];
                        $this->sleepQueueHead = 0;
                        $this->sleepQueueTail = 0;
                        $this->sleepQueueLast = 0;
                        $this->staleSleep = 0;
                        if ($Schedule->isEmpty() === false) {
                           /** @var SplMinHeap<array{T,int}> $Emptied */
                           $Emptied = new SplMinHeap;
                           $Schedule = $Emptied;
                        }
                        $stale = 0;
                        $Held = [];
                        $Shadow = null;
                        $this->monotonicNext = 0;
                        $this->combine();
                        $sleepBatch = false;
                        if ($pinned) {
                           $Timer = null;
                        }
                        else {
                           $sleepDrop = true;
                        }
                        break;
                     }

                     if ($pinned) {
                        $Timer = null;
                        continue;
                     }

                     $this->align();
                     $sleepBatch = false;
                     $sleepDrop = true;
                     $more = (
                        $this->sleepQueueHead < $this->sleepQueueTail
                        && $this->sleepQueueDeadlines[$this->sleepQueueHead] <= $now
                     ) || ($Schedule->isEmpty() === false && $Schedule->top()[0] <= $now);
                     break;
                  }
                  if ($this->sleepQueueHead >= $this->sleepQueueTail) {
                     $this->sleepQueueDeadlines = [];
                     $this->sleepQueueIds = [];
                     $this->sleepQueueHead = 0;
                     $this->sleepQueueTail = 0;
                     $this->sleepQueueLast = 0;
                     $this->staleSleep = 0;
                  }
               }
               if (
                  $Timer === null
                  && $needGuard === false
                  && $sleepDrop === false
                  && ($hasSleep === false || $heapDueDeadline !== null)
               ) {
                  while ($Schedule->isEmpty() === false) {
                     [$deadline, $ID] = $Schedule->top();
                     if ($deadline > $now) {
                        break;
                     }
                     if (isset($Timers[$ID]) === false) {
                        $Schedule->extract();
                        $stale--;
                        continue;
                     }
                     if ($monotonic && $this->sleepQueueHead < $this->sleepQueueTail) {
                        $qHead = $this->sleepQueueHead;
                        $qDeadline = $this->sleepQueueDeadlines[$qHead];
                        $qID = $this->sleepQueueIds[$qHead];
                        if ($qDeadline < $deadline || ($qDeadline === $deadline && $qID < $ID)) {
                           $rescan = true;
                           break;
                        }
                     }
                     if ($ID > $watermark) {
                        $Schedule->extract();
                        $Held[] = [$deadline, $ID];
                        if ($monotonic) {
                           $this->monotonicNext = 0;
                           $this->combine();
                        }
                        continue;
                     }

                     if ($monotonic && isset($Timers[$ID]['Fiber'])) {
                        // ? Guard once outside `gc_disable()` before waking a batch of sleepers
                        if ($sleepGuarded === false && $OnGuard !== null) {
                           $needGuard = true;
                           break;
                        }
                        $Schedule->extract();
                        $Timer = $Timers[$ID];
                        $this->pending--;
                        unset($Timers[$ID]);
                        $fired = true;
                        $sleepBatch = true;
                        /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake */
                        $Wake = $Timer['Callback'];
                        /** @var object $Owner */
                        $Owner = $Timer['Owner'];
                        /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
                        $Fiber = $Timer['Fiber'];
                        /** @var int $gen */
                        $gen = $Timer['generation'];
                        /** @var int $bind */
                        $bind = $Timer['binding'];
                        /** @var int $det */
                        $det = $Timer['detach'];
                        $pinned = $Wake($Owner, $Fiber, $gen, $bind, $det, $ID);
                        $Wake = null;
                        $Owner = null;
                        $Fiber = null;

                        if ($Timers === []) {
                           $Timers = [];
                           $this->sleepQueueDeadlines = [];
                           $this->sleepQueueIds = [];
                           $this->sleepQueueHead = 0;
                           $this->sleepQueueTail = 0;
                           $this->sleepQueueLast = 0;
                           $this->staleSleep = 0;
                           if ($Schedule->isEmpty() === false) {
                              /** @var SplMinHeap<array{T,int}> $Emptied */
                              $Emptied = new SplMinHeap;
                              $Schedule = $Emptied;
                           }
                           $stale = 0;
                           $Held = [];
                           $Shadow = null;
                           $this->monotonicNext = 0;
                           $this->combine();
                           $sleepBatch = false;
                           if ($pinned) {
                              $Timer = null;
                           }
                           else {
                              $sleepDrop = true;
                           }
                           break;
                        }

                        if ($pinned) {
                           $Timer = null;
                           continue;
                        }

                        // ? Rare: sleeper was terminated/withdrawn; drop `$Timer` outside `gc_disable()`
                        $this->align();
                        $sleepBatch = false;
                        $sleepDrop = true;
                        $more = ($Schedule->isEmpty() === false && $Schedule->top()[0] <= $now)
                           || ($this->sleepQueueHead < $this->sleepQueueTail && $this->sleepQueueDeadlines[$this->sleepQueueHead] <= $now);
                        break;
                     }

                     // ! Flush deferred align from any preceding sleep batch before taking a normal timer
                     if ($sleepBatch) {
                        $this->align();
                        $sleepBatch = false;
                     }

                     $Schedule->extract();
                     $Timer = $Timers[$ID];
                     $this->pending--;
                     unset($Timers[$ID]);
                     if ($Timers === []) {
                        $Timers = [];
                        if ($monotonic) {
                           $this->sleepQueueDeadlines = [];
                           $this->sleepQueueIds = [];
                           $this->sleepQueueHead = 0;
                           $this->sleepQueueTail = 0;
                           $this->sleepQueueLast = 0;
                           $this->staleSleep = 0;
                        }
                        // ? The fired entry was the last one in the heap: nothing to shed
                        if ($Schedule->isEmpty() === false) {
                           /** @var SplMinHeap<array{T,int}> $Emptied */
                           $Emptied = new SplMinHeap;
                           $Schedule = $Emptied;
                        }
                        $stale = 0;
                        // ! Every held or half-copied entry is gone with the map
                        $Held = [];
                        $Shadow = null;
                        if ($monotonic) {
                           $this->monotonicNext = 0;
                        }
                        $this->combine();
                     }
                     else if ($monotonic) {
                        $this->align();
                     }
                     // ? Read while masked: with nothing else due, the pass ends without a section of its own
                     $more = ($Schedule->isEmpty() === false && $Schedule->top()[0] <= $now)
                        || ($monotonic && $this->sleepQueueHead < $this->sleepQueueTail && $this->sleepQueueDeadlines[$this->sleepQueueHead] <= $now);
                     break;
                  }
                  if (
                     $rescan === false
                     && $Timer === null
                     && $needGuard === false
                     && $sleepDrop === false
                     && $monotonic
                     && $this->sleepQueueHead < $this->sleepQueueTail
                     && $this->sleepQueueDeadlines[$this->sleepQueueHead] <= $now
                  ) {
                     $rescan = true;
                  }
               }
            } while ($rescan);
            if ($sleepBatch) {
               $this->align();
               $sleepBatch = false;
            }
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         catch (Throwable $Throwable) {
            if ($sleepBatch) {
               if ($Timers === []) {
                  $Timers = [];
                  $this->sleepQueueDeadlines = [];
                  $this->sleepQueueIds = [];
                  $this->sleepQueueHead = 0;
                  $this->sleepQueueTail = 0;
                  $this->sleepQueueLast = 0;
                  $this->staleSleep = 0;
                  if ($Schedule->isEmpty() === false) {
                     /** @var SplMinHeap<array{T,int}> $Emptied */
                     $Emptied = new SplMinHeap;
                     $Schedule = $Emptied;
                  }
                  $stale = 0;
                  $Held = [];
                  $Shadow = null;
                  $this->monotonicNext = 0;
                  $this->combine();
               }
               else {
                  $this->align();
               }
            }
            if ($gc) {
               gc_enable();
            }

            throw $Throwable;
         }

         if ($needGuard) {
            /** @var Closure():void $OnGuard */
            $OnGuard();
            $sleepGuarded = true;
            if ($Running !== null && $Running() === false) {
               break;
            }
            if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse ($OnGuard may enable async signals)
               return $this->drain($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, false, $watermark) || $fired;
            }
            continue;
         }

         if ($Timer === null) {
            break;
         }

         if ($sleepDrop) {
            try {
               unset($Timer);
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            if ($OnGuard !== null) {
               $OnGuard();
            }
            $sleepGuarded = false;
            if ($more === false) {
               break;
            }
            if ($Running !== null && $Running() === false) {
               break;
            }
            if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (destructor or $OnGuard may enable async signals)
               return $this->drain($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, false, $watermark) || $fired;
            }
            continue;
         }

         $fired = true;
         $sleepGuarded = false;
         try {
            ($Timer['Callback'])();
         }
         catch (Throwable $Throwable) {
            try {
               Guard::discard($Throwable, $OnGuard);
            }
            catch (Throwable $DiscardError) {
               self::drop($Timer, $OnGuard);

               throw $DiscardError;
            }
         }
         if ($OnGuard !== null) {
            try {
               $OnGuard();
            }
            catch (Throwable $GuardError) {
               self::drop($Timer, $OnGuard);

               throw $GuardError;
            }
         }
         try {
            unset($Timer);
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            Guard::discard($Dtor, $OnGuard);
         }
         if ($OnGuard !== null) {
            $OnGuard();
         }

         if ($more === false) {
            break;
         }
         if ($Running !== null && $Running() === false) {
            break;
         }
         // ? A timer callback may have turned async signals on mid-pass
         if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (timer callback may enable async signals)
            $this->drain($Timers, $Schedule, $stale, $Held, $Shadow, $now, $Running, $OnGuard, $monotonic, false, $watermark);

            return true;
         }
      }

      return $fired;
   }

   /**
    * Drain due one-shot timers under nested Fibers or active asynchronous
    * signals (`try/finally` path preserving `FiberExit` and signal-delivery
    * invariants).
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param list<array{T,int}> $Held
    * @param null|SplMinHeap<array{T,int}> $Shadow
    * @param T $now
    * @param null|Closure():bool $Running
    * @param null|Closure():void $OnGuard
    */
   private function drain (
      array &$Timers,
      SplMinHeap &$Schedule,
      int &$stale,
      array &$Held,
      null|SplMinHeap &$Shadow,
      float|int $now,
      null|Closure $Running,
      null|Closure $OnGuard,
      bool $monotonic,
      bool $inFiber,
      null|int $watermark = null,
   ): bool
   {
      $watermark ??= $this->timer;
      $fired = false;

      // @@ Read `$Schedule` on every turn: a callback may replace it via `clear()` or `compact()`
      while (true) {
         $Timer = null;
         $TimerID = 0;
         $Interrupt = null;
         $more = false;
         $async = false;
         $gc = false;
         try {
            // ! No handler or destructor between a heap top and its extraction: a swap would pop another entry
            self::enter($async, $gc);
            if ($monotonic && $this->sleepQueueHead < $this->sleepQueueTail) {
               $this->spill();
            }
            while ($Schedule->isEmpty() === false) {
               [$deadline, $ID] = $Schedule->top();
               if ($deadline > $now) {
                  break;
               }
               $Schedule->extract();

               if (isset($Timers[$ID]) === false) {
                  $stale--;
                  continue;
               }
               if ($ID > $watermark) {
                  $Held[] = [$deadline, $ID];
                  if ($monotonic) {
                     $this->monotonicNext = 0;
                     $this->combine();
                  }
                  continue;
               }

               $Timer = $Timers[$ID];
               $TimerID = $ID;
               $this->pending--;
               unset($Timers[$ID]);
               if ($Timers === []) {
                  $Timers = [];
                  // ? The fired entry was the last one in the heap: nothing to shed
                  if ($Schedule->isEmpty() === false) {
                     /** @var SplMinHeap<array{T,int}> $Emptied */
                     $Emptied = new SplMinHeap;
                     $Schedule = $Emptied;
                  }
                  $stale = 0;
                  // ! Every held or half-copied entry is gone with the map
                  $Held = [];
                  $Shadow = null;
                  if ($monotonic) {
                     $this->monotonicNext = 0;
                  }
                  $this->combine();
               }
               else if ($monotonic) {
                  $this->align();
               }
               // ? Read while masked: with nothing else due, the pass ends without a section of its own
               $more = $Schedule->isEmpty() === false && $Schedule->top()[0] <= $now;
               break;
            }
         }
         finally {
            // ! Delivered still masked: a handler's throw is kept until the timer this turn took ran
            $Interrupt = self::deliver($async, $gc);
         }

         if ($Timer === null) {
            if ($Interrupt !== null) {
               throw $Interrupt;
            }

            break;
         }

         $fired = true;
         if ($inFiber) {
            self::invoke($Timer, $OnGuard, $TimerID);
         }
         else {
            try {
               if (isset($Timer['Fiber'])) {
                  /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake */
                  $Wake = $Timer['Callback'];
                  /** @var object $Owner */
                  $Owner = $Timer['Owner'];
                  /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
                  $Fiber = $Timer['Fiber'];
                  /** @var int $gen */
                  $gen = $Timer['generation'];
                  /** @var int $bind */
                  $bind = $Timer['binding'];
                  /** @var int $det */
                  $det = $Timer['detach'];
                  $Wake($Owner, $Fiber, $gen, $bind, $det, $TimerID);
                  $Wake = null;
                  $Owner = null;
                  $Fiber = null;
               }
               else {
                  ($Timer['Callback'])();
               }
            }
            catch (Throwable $Throwable) {
               try {
                  Guard::discard($Throwable, $OnGuard);
               }
               catch (Throwable $DiscardError) {
                  self::drop($Timer, $OnGuard);

                  throw $DiscardError;
               }
            }
            if ($OnGuard !== null) {
               try {
                  $OnGuard();
               }
               catch (Throwable $GuardError) {
                  self::drop($Timer, $OnGuard);

                  throw $GuardError;
               }
            }
            try {
               unset($Timer);
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            if ($OnGuard !== null) {
               $OnGuard();
            }
         }

         // ? The handler's throw goes on once the timer it interrupted ran
         if ($Interrupt !== null) {
            throw $Interrupt;
         }

         if ($more === false) {
            break;
         }
         if ($Running !== null && $Running() === false) {
            break;
         }
      }

      return $fired;
   }

   /**
    * Re-insert the past/zero-deadline entries held aside during `fire()` so
    * they execute on the next pass.
    *
    * A held entry cancelled meanwhile was counted stale by `cancel()` as if it
    * sat in the heap: it is uncounted instead of re-inserted. A heap replaced
    * meanwhile (emptied, rebuilt or cleared) dropped the held list with it.
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param list<array{T,int}> $Held
    */
   private function restore (
      array $Timers,
      SplMinHeap $Schedule,
      int &$stale,
      array &$Held,
      bool $monotonic,
   ): void
   {
      if ($Held === []) {
         return;
      }

      $async = false;
      $gc = false;
      try {
         self::enter($async, $gc);
         // ! Taken first: a reentrant restore never re-inserts the same entries
         $Entries = $Held;
         $Held = [];
         foreach ($Entries as $Entry) {
            if (isset($Timers[$Entry[1]])) {
               $Schedule->insert($Entry);
               // ? A wall entry held aside is due: the floor must not hide it
               if ($monotonic === false && $Entry[0] < $this->wallFloor) {
                  $this->wallFloor = (float) $Entry[0];
               }
            }
            else {
               $stale--;
            }
         }
         unset($Entries, $Entry);

         if ($monotonic) {
            $this->align();
         }
      }
      finally {
         self::leave($async, $gc);
      }
   }

   /**
    * Run one due one-shot callback inside a Fiber with `finally` containment.
    *
    * @param null|array{deadline:float|int,Callback:Closure}|array{deadline:float|int,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true} $Timer
    * @param-out null $Timer
    * @param null|Closure():void $OnGuard
    */
   private static function invoke (null|array &$Timer, null|Closure $OnGuard, int $ID = 0): void
   {
      if ($Timer === null) {
         return;
      }

      try {
         try {
            if (isset($Timer['Fiber'])) {
               /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool $Wake */
               $Wake = $Timer['Callback'];
               /** @var object $Owner */
               $Owner = $Timer['Owner'];
               /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
               $Fiber = $Timer['Fiber'];
               /** @var int $gen */
               $gen = $Timer['generation'];
               /** @var int $bind */
               $bind = $Timer['binding'];
               /** @var int $det */
               $det = $Timer['detach'];
               $Wake($Owner, $Fiber, $gen, $bind, $det, $ID);
               $Wake = null;
               $Owner = null;
               $Fiber = null;
            }
            else {
               ($Timer['Callback'])();
            }
         }
         catch (Throwable $Throwable) {
            Guard::discard($Throwable, $OnGuard);
            // One failed timeout callback must not tear down the event loop.
         }
      }
      finally {
         self::drop($Timer, $OnGuard);
      }
   }

   /**
    * Drop one fired timer entry with `finally` guard containment.
    *
    * @param null|array{deadline:float|int,Callback:Closure}|array{deadline:float|int,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true} $Timer
    * @param-out null $Timer
    * @param null|Closure():void $OnGuard
    */
   private static function drop (null|array &$Timer, null|Closure $OnGuard): void
   {
      if ($OnGuard !== null) {
         $OnGuard();
      }
      try {
         $Timer = null;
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
      while (true) {
         $Repeater = null;
         $Interrupt = null;
         $more = false;
         $due = 0;
         $ID = 0;
         $async = false;
         $gc = false;
         try {
            // ! No handler or destructor re-enters the heap between its top and the re-insert
            self::enter($async, $gc);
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
               // ? Read while masked: with nothing else due, the pass ends without a section of its own
               $more = $this->Schedule->top()[0] <= $now;
               break;
            }
         }
         finally {
            // ! Delivered still masked: a handler's throw is kept until the run this turn took happened
            $Interrupt = self::deliver($async, $gc);
         }

         if ($Repeater === null) {
            if ($Interrupt !== null) {
               throw $Interrupt;
            }

            break;
         }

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

         // ? The handler's throw goes on once the run it interrupted happened
         if ($Interrupt !== null) {
            throw $Interrupt;
         }

         if ($more === false) {
            break;
         }
         if ($Running !== null && $Running() === false) {
            break;
         }
      }

      $async = false;
      $gc = false;
      try {
         self::enter($async, $gc);
         $this->sync();
      }
      finally {
         self::leave($async, $gc);
      }

      return $fired;
   }

   /**
    * Align the cached nearest monotonic one-shot deadline from the heap top,
    * popping cancelled entries that surfaced so `$monotonic` stays O(1)-exact.
    * Held entries are due: they keep it at `0` until a pass re-inserts them.
    */
   private function align (): void
   {
      if ($this->MonotonicHeld !== []) {
         $this->monotonicNext = 0;
         $this->combine();

         return;
      }

      $queueNext = null;
      if ($this->sleepQueueHead < $this->sleepQueueTail) {
         while ($this->sleepQueueHead < $this->sleepQueueTail) {
            $head = $this->sleepQueueHead;
            $ID = $this->sleepQueueIds[$head];
            if (isset($this->MonotonicTimers[$ID])) {
               $queueNext = $this->sleepQueueDeadlines[$head];
               break;
            }

            unset(
               $this->sleepQueueDeadlines[$head],
               $this->sleepQueueIds[$head],
            );
            $this->sleepQueueHead = $head + 1;
            $this->staleSleep--;
         }
         if ($this->sleepQueueHead >= $this->sleepQueueTail) {
            $this->sleepQueueDeadlines = [];
            $this->sleepQueueIds = [];
            $this->sleepQueueHead = 0;
            $this->sleepQueueTail = 0;
            $this->sleepQueueLast = 0;
            $this->staleSleep = 0;
         }
      }

      $heapNext = null;
      while ($this->MonotonicSchedule->isEmpty() === false) {
         [$deadline, $ID] = $this->MonotonicSchedule->top();
         if (isset($this->MonotonicTimers[$ID])) {
            $heapNext = $deadline;
            break;
         }

         $this->MonotonicSchedule->extract();
         $this->staleMonotonic--;
      }

      if ($queueNext !== null && ($heapNext === null || $queueNext <= $heapNext)) {
         $this->monotonicNext = $queueNext > 0 ? $queueNext : 0;
      }
      else if ($heapNext !== null) {
         $this->monotonicNext = $heapNext > 0 ? $heapNext : 0;
      }
      else {
         $this->monotonicNext = 0;
      }
      $this->combine();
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

      $this->combine();
   }

   /**
    * Recompute the cached fast-path deadlines `$next` (repeater-only contract)
    * and `$monotonic` (repeaters + monotonic one-shots when no wall-clock
    * one-shots exist).
    */
   private function combine (): void
   {
      if ($this->Timers !== []) {
         $this->next = 0;
         $this->monotonic = 0;

         return;
      }

      if ($this->MonotonicTimers !== []) {
         $this->next = 0;
         if ($this->monotonicNext <= 0) {
            $this->monotonic = 0;

            return;
         }
         if ($this->Repeaters !== []) {
            $this->monotonic = $this->repeaterNext > 0
               ? ($this->repeaterNext < $this->monotonicNext ? $this->repeaterNext : $this->monotonicNext)
               : 0;

            return;
         }

         $this->monotonic = $this->monotonicNext;

         return;
      }

      $this->next = $this->repeaterNext;
      $this->monotonic = $this->repeaterNext;
   }

   /**
    * Read the nearest deadline from a schedule heap, dropping cancelled entries that surfaced.
    *
    * @template T of float|int
    * @param array<int,mixed> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    *
    * @return null|T
    */
   private function peek (array $Timers, SplMinHeap $Schedule, int &$stale): null|float|int
   {
      while ($Schedule->isEmpty() === false) {
         [$deadline, $ID] = $Schedule->top();
         if (isset($Timers[$ID])) {
            return $deadline;
         }

         $Schedule->extract();
         $stale--;
      }

      return null;
   }

   /**
    * Advance the incremental rebuild of one one-shot heap by at most `STRIDE`
    * live entries, and swap the rebuilt heap in once it holds every live one.
    * Cancels and every `tick()` (`advance()`) move it, under the re-entry masks.
    *
    * The walk rides the live map's internal array pointer: PHP moves it past
    * an entry deleted under it and appends land after it, so it survives the
    * cancels, fires and new timers between two calls. Map order is ID order,
    * so the first key above `$boundary` ends it — `defer()` copied every newer
    * entry itself. The rebuilt heap also holds the entries a pass held aside,
    * so the held list is dropped with the old heap.
    *
    * @template T of float|int
    * @template E of array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int,queued?:true}
    * @param array<int,E> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    * @param null|SplMinHeap<array{T,int}> $Shadow
    * @param list<array{T,int}> $Held
    *
    * @return bool `true` when the rebuilt heap was swapped in.
    */
   private function compact (
      array &$Timers,
      SplMinHeap &$Schedule,
      int &$stale,
      null|SplMinHeap &$Shadow,
      int &$boundary,
      array &$Held,
   ): bool
   {
      if ($Shadow === null) {
         /** @var SplMinHeap<array{T,int}> $Rebuilt */
         $Rebuilt = new SplMinHeap;
         $Shadow = $Rebuilt;
         $boundary = $this->timer;
         reset($Timers);
      }

      // @@ Copy one stride of the entries older than the rebuild
      for ($copied = 0; $copied < self::STRIDE; $copied++) {
         $ID = key($Timers);
         // ? Every live entry is in the rebuilt heap: swap it in
         if ($ID === null || $ID > $boundary) {
            $stale = $Shadow->count() - count($Timers);
            $Schedule = $Shadow;
            $Shadow = null;
            $Held = [];

            return true;
         }
         $Shadow->insert([$Timers[$ID]['deadline'], $ID]);
         next($Timers);
      }

      return false;
   }

   /**
    * Move every open one-shot heap rebuild by one stride, so a rebuild closes
    * within a bounded number of passes even when no cancel comes.
    */
   private function advance (): void
   {
      $async = false;
      $gc = false;
      try {
         self::enter($async, $gc);
         if ($this->WallShadow !== null) {
            $this->compact(
               $this->Timers,
               $this->WallSchedule,
               $this->staleWall,
               $this->WallShadow,
               $this->wallBoundary,
               $this->WallHeld,
            );
         }
         if (
            $this->MonotonicShadow !== null
            && $this->compact(
               $this->MonotonicTimers,
               $this->MonotonicSchedule,
               $this->staleMonotonic,
               $this->MonotonicShadow,
               $this->monotonicBoundary,
               $this->MonotonicHeld,
            )
         ) {
            $this->align();
         }
      }
      finally {
         self::leave($async, $gc);
      }
   }

   /**
    * Enter a heap critical section: asynchronous signals wait and the cycle
    * collector is off, so no handler or destructor re-enters a heap that is
    * being changed (`SplHeap` refuses that write and corrupts itself).
    */
   private static function enter (bool &$async, bool &$gc): void
   {
      if (pcntl_async_signals()) {
         Guard::mask($async);
      }
      $gc = gc_enabled();
      if ($gc) {
         gc_disable();
      }
   }

   /**
    * Leave a heap critical section that `enter()` opened: the collector comes
    * back first, then the signals that waited are delivered.
    */
   private static function leave (bool $async, bool $gc): void
   {
      $Interrupt = self::deliver($async, $gc);
      if ($Interrupt !== null) {
         throw $Interrupt;
      }
   }

   /**
    * Close a heap critical section that `enter()` opened and hand back the
    * first throw of a signal handler instead of raising it: the collector
    * comes back, the signals that waited are delivered while asynchronous
    * delivery is still off — so the caller settles a throw before a fresh
    * signal can pre-empt it — then asynchronous delivery comes back on. The
    * signals queued behind a throw wait for the next delivery.
    */
   private static function deliver (bool $async, bool $gc): null|Throwable
   {
      if ($gc) {
         gc_enable();
      }
      if ($async === false) {
         return null;
      }

      $Interrupt = null;
      try {
         pcntl_signal_dispatch();
      }
      catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (a signal handler throws through pcntl_signal_dispatch())
         $Interrupt = $Throwable;
      }
      try {
         // ? Signals that arrived meanwhile go out too, unless a handler already threw
         Guard::sync(true, $Interrupt === null); // @phpstan-ignore identical.alwaysTrue (set by the catch above)
      }
      catch (Throwable $Throwable) {
         $Interrupt = $Throwable;
      }

      return $Interrupt;
   }

   /**
    * Leave the critical section of a registration that `enter()` opened: when
    * a handler throws while the signals that waited are delivered, the timer
    * `$ID` it registered is withdrawn first — its caller never gets the ID.
    */
   private function settle (bool $async, bool $gc, int $ID): void
   {
      if ($gc) {
         gc_enable();
      }
      if ($async === false) {
         return;
      }

      // ! Delivered still masked: no fresh signal can pre-empt the withdrawal
      try {
         pcntl_signal_dispatch();
      }
      catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (a signal handler throws through pcntl_signal_dispatch())
         try {
            if ($ID > 0) {
               $this->cancel($ID);
            }
         }
         finally {
            Guard::sync(true, false);
         }

         throw $Throwable;
      }
      // ? A signal that arrived meanwhile still withdraws the timer when its handler throws
      try {
         Guard::sync(true);
      }
      catch (Throwable $Throwable) {
         if ($ID > 0) {
            $this->cancel($ID);
         }

         throw $Throwable;
      }
   }

   /**
    * Rebuild a schedule heap from its live timer map in one walk, shedding
    * leftover entries — for the recurring heap and teardown.
    *
    * @template T of float|int
    * @param array<int,array{deadline:T,Callback:Closure}|array{deadline:T,Callback:Closure,Owner:object,Fiber:Fiber<mixed,mixed,mixed,mixed>,generation:int,binding:int,detach:int}|array{deadline:T,interval:int,Callback:Closure}> $Timers
    * @param SplMinHeap<array{T,int}> $Schedule
    */
   private function rebuild (array $Timers, SplMinHeap &$Schedule, int &$stale): void
   {
      /** @var SplMinHeap<array{T,int}> $Rebuilt */
      $Rebuilt = new SplMinHeap;
      foreach ($Timers as $ID => $Timer) {
         $Rebuilt->insert([$Timer['deadline'], $ID]);
      }
      $Schedule = $Rebuilt;
      $stale = 0;
   }
}
