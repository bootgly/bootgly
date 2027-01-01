<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events;


use function array_key_last;
use function array_keys;
use function count;
use function ftell;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function get_debug_type;
use function getmypid;
use function hrtime;
use function in_array;
use function is_array;
use function is_finite;
use function is_int;
use function is_object;
use function is_resource;
use function max;
use function microtime;
use function pcntl_async_signals;
use function reset;
use function spl_object_id;
use function stream_get_meta_data;
use Closure;
use Exception;
use Fiber;
use ReflectionProperty;
use RuntimeException;
use SplMinHeap;
use stdClass;
use Throwable;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers\State;


/**
 * Backend-agnostic Fiber scheduler and awaiting-I/O deadline engine for WPI
 * event loops (`Poll`, and ready for `Select` adoption without file moves).
 *
 * Unifies tick resumption, I/O-readiness resumption, and throw delivery
 * (`reject()` / `interrupt()`) into a single transition engine (`drive()`),
 * preserving:
 * - Pooled-Fiber generation identity via `WeakMap $Bindings`, monotonic
 *   `$binding` ids, `Cancellation` tokens, and monotonic `$Detaches` epochs.
 * - Safe-point `$Graveyard` / `reap()` unwind containment (`.docs/PHP/IMPROVEMENTS.md` `PHP-4`).
 * - Min-heap `$Deadlines` expiry with mid-batch pause restoration and compaction.
 * - TLS `SSL_pending()` surfacing via `ABI\Events\Selector\Probe::surface()`
 *   and regular-file classification via `Probe::classify()`.
 *
 * Exposes `public private(set)` occupancy fields (`$queued`, `$graves`,
 * `$awaited`, `$timed`, `$parked`) and awaited-descriptor maps
 * (`$awaitingReads`, `$awaitingWrites`) so reactor hot paths skip empty Fiber
 * stages and non-Fiber sockets with zero method calls.
 */
final class Fibers
{
   // ! Leftover deadline-heap entries tolerated before a rebuild is worth its walk
   private const int SLACK = 64;
   // ! Consecutive immediate unread-bytes resumes of one Fiber without consuming
   //   any byte before falling back to normal parking and logging once
   private const int UNREAD_SPIN_LIMIT = 16;

   // * Data
   private State $State;
   /** @var Closure(mixed,int,bool&,int&):bool */
   private Closure $Admit;
   /** @var Closure(int):void */
   private Closure $Dirty;
   /** @var Closure(int):void */
   private Closure $Drop;
   /** @var Closure():void */
   private Closure $Guard;
   /** @var Closure():bool */
   private Closure $Running;
   /** @var Closure(Fiber<mixed,mixed,mixed,mixed>,Cancellation,int):void */
   private Closure $Evict;
   /** @var null|Closure(int,int,int&,bool):bool */
   private null|Closure $Confirm;
   /** The host loop's timer engine: arms the one-shot that wakes a `Delay` sleeper. */
   private null|Timers $Timers;

   // * Metadata
   // # Tick-based (resumed every iteration)
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> */
   private array $Fibers = [];
   /** @var WeakMap<Fiber<mixed,mixed,mixed,mixed>,array{Enter:Closure,Leave:Closure,Token:null|Cancellation,id:int,Context?:object,Parked?:object}> */
   private WeakMap $Bindings;
   /** @var null|Closure(object,Fiber<mixed,mixed,mixed,mixed>,int,int,int,int):bool */
   private static null|Closure $Wake = null;
   private int $binding = 0;
   private int $seat = 0;
   // # Deliberate superset indices so eviction/withdrawal costs only a Fiber's own seats
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,array<int,true>> */
   private null|WeakMap $Waits = null;
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,int|array<int,true>> */
   private null|WeakMap $Ticks = null;
   // # Asleep on a `Delay`: each Fiber with the one-shot timer that wakes it.
   //   The timer's callback is what holds the Fiber; withdrawing the seat
   //   cancels the timer, and with it that hold.
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,int> */
   private null|WeakMap $Sleeps = null;
   private int $sleeping = 0;
   // # Evicted generations awaiting release at the reactor safe point
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> */
   private array $Graveyard = [];
   // # Binding IDs currently pinned on `advance()`'s stack (`$Enter`/`$Leave` refcount >= 2)
   /** @var array<int,true> */
   private array $active = [];
   // # Fiber object IDs popped by multi-waiter `dispatch()` and awaiting their turn in this wave
   /** @var array<int,array{0:int,1:int,2:int}> */
   private array $dispatched = [];
   private int $detach = 0;
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,int> */
   private null|WeakMap $Detaches = null;
   // # I/O-bound waiters and their min-heap deadlines
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   public private(set) array $awaitingReads = [];
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   public private(set) array $awaitingWrites = [];
   /** @var array<int,float> */
   private array $awaitingReadDeadlines = [];
   /** @var array<int,float> */
   private array $awaitingWriteDeadlines = [];
   /** @var SplMinHeap<array{float,int,int}> */
   private SplMinHeap $Deadlines;
   private int $staleDeadlines = 0;
   /** @var array<int,array<int,true>> */
   private array $expiring = [];
   // # Consecutive unconsumed unread_bytes resumes per Fiber (`[fdId, lastUnread, streak, lastPosition]`)
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,array{0:int,1:int,2:int,3:false|int}> */
   private null|WeakMap $UnreadSpins = null;
   // ! PID that already logged the one-time unread-spin warning
   private int $spinWarned = 0;
   // # Fast O(1) occupancy markers for the host loop's hot path
   public private(set) int $parked = 0;
   public private(set) bool $queued = false;
   public private(set) bool $graves = false;
   public private(set) int $awaited = 0;
   public private(set) bool $timed = false;
   public private(set) float $nextDeadline = 0.0;


   /**
    * @param Closure(mixed,int,bool&,int&):bool $Admit Synchronous descriptor admission (`$Socket`, `Events::EVENT_*`, `&$unsupported`, `&$entryPid`).
    * @param Closure(int):void $Dirty Mark descriptor id dirty for next kernel flush.
    * @param Closure(int):void $Drop Immediately drop watcher for descriptor id when outside `loop()`.
    * @param Closure():void $Guard Non-throwing fork guard (drops inherited parent context).
    * @param Closure():bool $Running Returns whether the host loop is still running (`$loop === true`).
    * @param Closure(Fiber<mixed,mixed,mixed,mixed>,Cancellation,int):void $Evict Invokes `evict()` with host I/O sets on token cancellation.
    * @param null|Closure(int,int,int&,bool):bool $Confirm Optional pure-C fast admission check (`$id`, `Events::EVENT_*`, `&$entryPid`, `$oppositeSet`) runnable under `gc_disable()`.
    * @param null|Timers $Timers The host loop's timer engine; without one a `Delay` wait is refused.
    */
   public function __construct (
      State $State,
      Closure $Admit,
      Closure $Dirty,
      Closure $Drop,
      Closure $Guard,
      Closure $Running,
      Closure $Evict,
      null|Closure $Confirm = null,
      null|Timers $Timers = null,
   )
   {
      $this->State = $State;
      $this->Admit = $Admit;
      $this->Dirty = $Dirty;
      $this->Drop = $Drop;
      $this->Guard = $Guard;
      $this->Running = $Running;
      $this->Evict = $Evict;
      $this->Confirm = $Confirm;
      $this->Timers = $Timers;

      $this->Bindings = new WeakMap;
      $this->Deadlines = new SplMinHeap;
   }

   /**
    * Bind callbacks around every scheduled execution segment of a Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function bind (Fiber $Fiber, Closure $Enter, Closure $Leave): void
   {
      $Token = Cancellation::fetch($Fiber);
      $bindingId = ++$this->binding;
      $Old = $this->Bindings[$Fiber] ?? null;
      $this->Bindings[$Fiber] = [
         'Enter' => $Enter,
         'Leave' => $Leave,
         'Token' => $Token,
         'id' => $bindingId,
      ];
      $this->State->mutations++;

      if ($Token !== null) {
         // ! Direct eviction slot avoids allocating a per-binding closure while
         //   holding the pooled Fiber weakly and keeping unsettled tokens
         //   cycle-free; registered BEFORE releasing `$Old`.
         $Token->evict($Fiber, $this->Evict, $bindingId);
      }

      if ($Old !== null) {
         $this->discard($Old);
      }
   }

   /**
    * Bind a framework-pure execution-segment context and worker-shared
    * Enter/Leave trampolines around a Fiber without allocating per-request
    * closures.
    *
    * @internal
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param Closure(object):void $Enter
    * @param Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void $Leave
    */
   public function attach (
      Fiber $Fiber,
      object $Context,
      Closure $Enter,
      Closure $Leave,
      null|Cancellation $Token = null,
      null|object $Parked = null,
   ): void
   {
      $Token ??= Cancellation::fetch($Fiber);
      $bindingId = ++$this->binding;
      $Old = $this->Bindings[$Fiber] ?? null;
      $this->Bindings[$Fiber] = $Parked !== null
         ? [
            'Enter' => $Enter,
            'Leave' => $Leave,
            'Token' => $Token,
            'id' => $bindingId,
            'Context' => $Context,
            'Parked' => $Parked,
         ]
         : [
            'Enter' => $Enter,
            'Leave' => $Leave,
            'Token' => $Token,
            'id' => $bindingId,
            'Context' => $Context,
         ];
      $this->State->mutations++;

      if ($Token !== null) {
         $Token->evict($Fiber, $this->Evict, $bindingId);
      }

      if ($Old !== null) {
         $this->discard($Old);
      }
   }

   /**
    * Drop a displaced Fiber binding under `try/finally` fork guards (cold
    * helper keeping `bind()` free of `finally` opcodes for OPcache tracing JIT).
    *
    * @param null|array{Enter:Closure,Leave:Closure,Token:null|Cancellation,id:int,Context?:object,Parked?:object} $Old
    * @param-out null $Old
    */
   private function discard (null|array &$Old): void
   {
      if ($Old === null) {
         return;
      }
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      $OldToken = $Old['Token'];
      $OldEnter = $Old['Enter'];
      $OldLeave = $Old['Leave'];
      $OldContext = $Old['Context'] ?? null;
      $Old = null;
      try {
         unset($OldToken);
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         try {
            unset($OldEnter);
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            try {
               unset($OldLeave);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               if ($OldContext !== null) {
                  try {
                     unset($OldContext);
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
            }
         }
      }
   }

   /**
    * Loop the injected fork guard while this process differs from the open
    * kernel context owner (`PHP-1`, kept out of hot methods so OPcache tracing
    * JIT never sees a 0-iteration `while` back-edge on the non-forked path).
    */
   private function guard (): void
   {
      while ($this->State->open && $this->State->pid !== getmypid()) {
         ($this->Guard)();
      }
   }

   /**
    * Fast-path tick wake check for a Fiber already popped into the enclosing
    * multi-waiter `dispatch()` wave (avoids `schedule()`/`queue()`/`getmypid()`
    * when `Database::wake()` signals a sibling that is about to resume next).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function bypass (Fiber $Fiber): bool
   {
      if ($this->dispatched === []) {
         return false;
      }
      $entry = $this->dispatched[spl_object_id($Fiber)] ?? null;
      if (
         $entry !== null
         && $entry[0] === $this->State->generation
         && ($this->awaited === 0 || $this->Waits === null || isSet($this->Waits[$Fiber]) === false)
         && ($this->queued === false || $this->Ticks === null || isSet($this->Ticks[$Fiber]) === false)
         && ($this->sleeping === 0 || $this->Sleeps === null || isSet($this->Sleeps[$Fiber]) === false)
         && $Fiber->isSuspended()
      ) {
         $Binding = $this->Bindings[$Fiber] ?? null;
         if ($Binding !== null) {
            return $Binding['id'] === $entry[1] && $Binding['Token']?->settled !== true;
         }

         return $entry[1] === 0
            && (($this->Detaches !== null ? ($this->Detaches[$Fiber] ?? 0) : 0) === $entry[2]);
      }

      return false;
   }

   /**
    * Fast-path `Delay` admission under an active GC mask with no user code or
    * signal dispatch. Returns `false` whenever the Fiber must take the full
    * guarded `schedule()` path.
    *
    * @internal
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param bool $masked When `true`, the caller holds `gc_disable()` and `pcntl_async_signals()` is off.
    */
   public function delay (Fiber $Fiber, Delay $Delay, bool $masked = false): bool
   {
      if ($this->Timers === null || ($masked === false && pcntl_async_signals())) {
         return false;
      }

      $gc = $masked === false && gc_enabled();
      if ($gc) {
         gc_disable();
      }
      $Binding = $this->Bindings[$Fiber] ?? null;
      $Token = $Binding['Token'] ?? null;
      $bindingId = $Binding['id'] ?? 0;
      $Binding = null;
      $admitted = false;
      if (
         $Token?->settled !== true
         && $Fiber->isSuspended()
         && ($this->queued === false || $this->Ticks === null || isSet($this->Ticks[$Fiber]) === false)
         && ($this->awaited === 0 || $this->Waits === null || isSet($this->Waits[$Fiber]) === false)
      ) {
         $entryDetach = ($bindingId === 0 && $this->Detaches !== null) ? ($this->Detaches[$Fiber] ?? 0) : 0;
         if ($bindingId !== 0 || $this->detect($Fiber, 0, $entryDetach) === false) {
            $this->sleep($Fiber, $Delay, $this->State->generation, $bindingId, $entryDetach, true);
            $admitted = true;
         }
      }
      $Token = null;
      if ($gc) {
         gc_enable();
      }

      return $admitted;
   }

   /**
    * Schedule a suspended Fiber for tick or I/O-readiness resumption.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   public function schedule (
      Fiber $Fiber,
      mixed $value,
      int $flag,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      $Binding = $this->Bindings[$Fiber] ?? null;
      $Token = $Binding['Token'] ?? null;
      $bindingId = $Binding['id'] ?? 0;
      $Binding = null;
      $generation = $this->State->generation;
      $entryDetach = ($bindingId === 0 && $this->Detaches !== null) ? ($this->Detaches[$Fiber] ?? 0) : 0;
      $admitted = false;

      try {
         if ($Token?->settled === true) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);

            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($Fiber->isTerminated()) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $this->conclude($Fiber, $Token, $generation, $bindingId, true, $reads, $writes, $connecting, $reading, $writing);

            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }

         if ($value === Scheduler::DETACH) {
            $this->detach($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, $reads, $writes, $connecting, $reading, $writing);

            return false;
         }

         if ($this->detect($Fiber, $bindingId, $entryDetach)) {
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }

         $entryPid = 0;
         $queued = $this->queue(
            $Fiber,
            $value,
            $flag,
            $bindingId,
            $Token,
            $entryDetach,
            $generation,
            $reads,
            $writes,
            $connecting,
            $reading,
            $writing,
            $entryPid,
         );

         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if ($this->State->generation !== $generation) {
            $this->contain($Fiber, $bindingId);
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($currentId !== $bindingId || $Token?->settled === true) { // @phpstan-ignore identical.alwaysFalse
            $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($Fiber->isTerminated()) { // @phpstan-ignore if.alwaysFalse
            $this->conclude($Fiber, $Token, $generation, $bindingId, true, $reads, $writes, $connecting, $reading, $writing);
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($Fiber->isSuspended() === false) {
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($queued === true) {
            $admitted = true;

            return true;
         }
         if ($this->detect($Fiber, $bindingId, $entryDetach)) {
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return false;
         }
         if ($queued === false) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($this->locate($Fiber)) {
               $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

               return false;
            }
            if (($this->Running)() === false && $entryPid !== 0 && (int) getmypid() !== $entryPid) {
               $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

               return false;
            }

            $Active = $Fiber;
            unset($Fiber);
            try {
               $rejected = $this->reject(
                  $Active,
                  $generation,
                  $bindingId,
                  $Token,
                  (int) getmypid(),
                  $entryDetach,
                  $reads,
                  $writes,
                  $connecting,
                  $reading,
                  $writing,
               );
            }
            catch (Throwable $Caught) {
               $Fiber = $Active;
               unset($Active);

               throw $Caught;
            }
            $Fiber = $Active;
            unset($Active);
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

            return $rejected;
         }

         // @ Fast-path tick wake: Fiber is already popped in the enclosing
         //   multi-waiter `dispatch()` wave with the exact same generation,
         //   binding ID, and detach epoch, so it will resume immediately next.
         if (
            $value === null
            && $this->dispatched !== []
            && ($entry = $this->dispatched[spl_object_id($Fiber)] ?? null) !== null
            && $entry[0] === $generation
            && $entry[1] === $bindingId
            && ($bindingId !== 0 || $entry[2] === $entryDetach)
            && ($this->Waits === null || isSet($this->Waits[$Fiber]) === false)
            && ($this->Ticks === null || isSet($this->Ticks[$Fiber]) === false)
            && ($this->sleeping === 0 || $this->Sleeps === null || isSet($this->Sleeps[$Fiber]) === false)
         ) {
            $admitted = true;

            return true;
         }

         // @ Tick-based wakeup: if the Fiber is already parked on an I/O wait
         //   or asleep (e.g. a sibling completion edge calling
         //   `schedule($Fiber, null)`), withdraw that seat first so it moves
         //   cleanly into `$Fibers`.
         if (
            ($this->Waits !== null && isSet($this->Waits[$Fiber]))
            || ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]))
         ) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $this->withdraw($Fiber, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            if (
               $this->State->generation !== $generation
               || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
               || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
               || $Fiber->isSuspended() === false
               || $this->detect($Fiber, $bindingId, $entryDetach)
            ) {
               $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);

               return false;
            }
         }
         if ($this->Ticks !== null && isSet($this->Ticks[$Fiber])) {
            $admitted = true;

            return true;
         }

         // @ Tick-based: resume every iteration (I/O path already guarded inside Admit/check)
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $this->park($Fiber);
         $admitted = true;

         return true;
      }
      catch (Throwable $Throwable) {
         if ($admitted === false) {
            $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);
         }

         throw $Throwable;
      }
   }

   /**
    * Handle explicit `Scheduler::DETACH` passed to `schedule()` (cold helper
    * keeping `schedule()` free of `try/finally` for OPcache tracing JIT).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function detach (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      int $entryDetach,
      mixed &$value,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      $this->Detaches ??= new WeakMap;
      $this->Detaches[$Fiber] = ++$this->detach;
      $this->State->mutations++;
      if ($this->evict($Fiber, $Token, $bindingId, $reads, $writes, $connecting, $reading, $writing) === false) {
         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if ($this->State->generation === $generation && $currentId === 0 && $bindingId === 0) {
            if ($Fiber->isSuspended()) {
               $this->bury($Fiber);
            }
            try {
               $this->withdraw($Fiber, $generation, 0, $reads, $writes, $connecting, $reading, $writing);
            }
            finally {
               $this->contain($Fiber, $bindingId);
            }
         }
         else {
            $this->contain($Fiber, $bindingId);
         }
      }

      $this->finalize($Fiber, $Token, $generation, $bindingId, $entryDetach, $value);
   }

   /**
    * Contain a Fiber whose `schedule()` admission did not succeed or threw.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function finalize (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      int $entryDetach,
      mixed $value,
   ): void
   {
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
      if (
         $this->State->generation !== $generation
         || $Token?->settled === true
         || ($bindingId !== 0 && $currentId === 0)
         || $value === Scheduler::DETACH
         || $this->detect($Fiber, $bindingId, $entryDetach)
      ) {
         $this->contain($Fiber, $bindingId);
      }
   }

   /**
    * Deliver a Throwable at the suspension point of one scheduled Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   public function interrupt (
      Fiber $Fiber,
      Throwable $Throwable,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }

      $Token = null;
      try {
         $Token = $this->Bindings[$Fiber]['Token'] ?? null;
         $bindingId = $this->Bindings[$Fiber]['id'] ?? 0;
         $generation = $this->State->generation;
         $entryPid = (int) getmypid();
         $entryDetach = $this->Detaches[$Fiber] ?? 0;

         if ($Token?->settled === true) {
            $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);

            return false;
         }
         if ($Fiber->isSuspended() === false || $this->locate($Fiber) === false) {
            return false;
         }
         if (($this->Running)() === false && (int) getmypid() !== $entryPid) {
            return false;
         }

         try {
            $withdrawn = $this->withdraw($Fiber, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
         }
         catch (Throwable $WithdrawThrowable) {
            $this->rescue($Fiber, $Token, $generation, $bindingId, $entryDetach);
            throw $WithdrawThrowable;
         }

         if ($withdrawn === false) {
            $this->contain($Fiber, $bindingId);

            return false;
         }

         $delivered = false;
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $Active = $Fiber;
         unset($Fiber);
         try {
            $this->drive(
               $Active,
               $generation,
               $bindingId,
               $Token,
               $entryDetach,
               $entryPid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               $Throwable,
               false,
               $delivered,
            );
         }
         finally {
            $Fiber = $Active;
            unset($Active);
         }

         return $delivered;
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($Token !== null) {
            try {
               $Token = null;
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
      }
   }

   /**
    * Execute one captured tick-batch of parked Fibers.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   public function step (
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      if ($this->Fibers === []) {
         return;
      }

      if (Fiber::getCurrent() !== null || pcntl_async_signals()) {
         $this->walk($reads, $writes, $connecting, $reading, $writing);

         return;
      }

      $generation = $this->State->generation;
      $GenFibers = $this->Fibers;
      /** @var array<int,Cancellation> $GenTokens */
      $GenTokens = [];
      /** @var array<int,int> $GenBindings */
      $GenBindings = [];
      /** @var array<int,int> $GenDetaches */
      $GenDetaches = [];
      $Detaches = $this->Detaches;
      $Bindings = $this->Bindings;
      foreach ($GenFibers as $snapId => $SnapFiber) {
         $SnapBinding = $Bindings[$SnapFiber] ?? null;
         $snapBindId = $SnapBinding['id'] ?? 0;
         $GenBindings[$snapId] = $snapBindId;
         if ($snapBindId !== 0) {
            if (($SnapToken = $SnapBinding['Token'] ?? null) !== null) {
               $GenTokens[$snapId] = $SnapToken;
            }
         }
         else if ($Detaches !== null && isSet($Detaches[$SnapFiber])) {
            $GenDetaches[$snapId] = $Detaches[$SnapFiber];
         }
      }
      $SnapFiber = null;
      $SnapBinding = null;
      $SnapToken = null;
      $Bindings = null;
      $Detaches = null;
      $Fiber = null;
      $Token = null;
      $bindingId = 0;
      $gcMasked = false;
      $verifiedPid = (int) getmypid();
      if ($this->State->open && $this->State->pid !== $verifiedPid) {
         $this->guard();
         $verifiedPid = (int) getmypid();
      }
      try {
         foreach ($GenFibers as $id => $Fiber) {
            if ($this->State->direct) {
               if ($this->State->running === false || $this->State->generation !== $generation) {
                  if ($gcMasked) {
                     $gcMasked = false;
                     gc_enable();
                  }
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  break;
               }
            }
            else {
               // ! Custom Running closure: never invoke under GC mask (`PHP-1`)
               if ($gcMasked) {
                  $gcMasked = false;
                  gc_enable();
               }
               $running = ($this->Running)();
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
               if ($running === false || $this->State->generation !== $generation) {
                  break;
               }
            }
            if (
               $gcMasked === false
               && pcntl_async_signals() === false // @phpstan-ignore identical.alwaysTrue (previous iteration's drive() or Running() may enable async signals)
               && gc_enabled()
            ) {
               gc_disable();
               $gcMasked = true;
            }
            $Token = $GenTokens[$id] ?? null;
            $bindingId = $GenBindings[$id];
            $entryDetach = $GenDetaches[$id] ?? 0;
            // ! Keep `$GenTokens[$id]` pinned until wave exit (matching `ab0bc5a9`
            //   `foreach ($Generations)` lifetime) so `$Token = null` under `$genPinned`
            //   is always a `2 -> 1` drop with zero destructors.
            unset($GenFibers[$id]);

            if (($this->Fibers[$id] ?? null) !== $Fiber) {
               if ($gcMasked) {
                  $gcMasked = false;
                  gc_enable();
               }
               $Fiber = null;
               $Token = null;
               $bindingId = 0;
               $verifiedPid = 0;
               continue;
            }

            // ! Unseat before resuming and prune `$Ticks` so long-lived tick Fibers stay O(1)
            unset($this->Fibers[$id]);
            $this->queued = $this->Fibers !== [];
            if ($this->Ticks !== null && isSet($this->Ticks[$Fiber])) {
               $tickIndexes = $this->Ticks[$Fiber];
               if ($tickIndexes === $id) {
                  unset($this->Ticks[$Fiber]);
               }
               else if (is_array($tickIndexes)) {
                  unset($tickIndexes[$id]);
                  if ($tickIndexes === []) {
                     unset($this->Ticks[$Fiber]);
                  }
                  else {
                     $this->Ticks[$Fiber] = $tickIndexes;
                  }
               }
            }
            if ($gcMasked) {
               $gcMasked = false;
               gc_enable();
            }

            if ($this->locate($Fiber)) {
               $Fiber = null;
               $Token = null;
               $bindingId = 0;
               $verifiedPid = 0;
               continue;
            }

            $delivered = false;
            $syncWave = true;
            if (
               $verifiedPid === 0
               || ($this->State->open && $this->State->pid !== $verifiedPid)
               || pcntl_async_signals() // @phpstan-ignore booleanOr.rightAlwaysFalse (previous iteration's drive() may enable async signals)
            ) {
               $syncWave = false;
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
            }
            $drivePid = 0;
            $fiberPooled = false;
            $requeued = $this->drive(
               $Fiber,
               $generation,
               $bindingId,
               $Token,
               $entryDetach,
               $verifiedPid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               null,
               true,
               $delivered,
               $drivePid,
               $fiberPooled,
               $syncWave,
               $syncWave,
            );
            // ! Always verify PID after `drive()` returns: `advance()` and `drive()`
            //   frame teardowns drop by-value object params and may trigger a cyclic
            //   GC fork before returning here (`PHP-1`).
            $verifiedPid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $verifiedPid) {
               $this->guard();
               $verifiedPid = (int) getmypid();
            }
            if ($this->State->direct) {
               if ($this->State->running === false || $this->State->generation !== $generation) {
                  break;
               }
            }
            else {
               $running = ($this->Running)();
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
               if ($running === false || $this->State->generation !== $generation) {
                  break;
               }
            }
            // ! Mask GC BEFORE evaluating `$genPinned` so temporary zvals from
            //   `$this->Graveyard[...]` / `$this->Bindings[$Fiber]['Token']` cannot
            //   fire cyclic GC between the running check and `$Fiber = null` (`PHP-1`).
            /** @var bool $syncAfterDrive */
            $syncAfterDrive = pcntl_async_signals() === false; // @phpstan-ignore identical.alwaysTrue (drive() may enable async signals)
            if ($syncAfterDrive && gc_enabled()) {
               gc_disable();
               $gcMasked = true;
            }
            $genPinned = $syncAfterDrive
               && (
                  $fiberPooled
                  || (
                     $requeued
                     && (
                        ($this->Waits !== null && isSet($this->Waits[$Fiber]))
                        || ($this->Ticks !== null && isSet($this->Ticks[$Fiber]))
                        || ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]))
                     )
                  )
                  || ($this->graves && ($this->Graveyard[spl_object_id($Fiber)] ?? null) === $Fiber)
               )
               && (
                  $Token === null
                  || ($fiberPooled && $Token->settled)
                  || ($this->Bindings[$Fiber]['Token'] ?? null) === $Token
               );
            if ($genPinned) {
               $Fiber = null;
               $Token = null;
               $bindingId = 0;
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $verifiedPid = 0;
               }
               if ($GenFibers === [] || $this->State->direct === false) {
                  // ! Final iteration (before `FE_FREE`) or custom `$Running` closure
                  //   (must never run masked on next iteration): unmask now (`PHP-1`).
                  if ($gcMasked) {
                     $gcMasked = false;
                     gc_enable();
                  }
               }
            }
            else {
               if ($gcMasked) {
                  $gcMasked = false;
                  gc_enable();
               }
               // ! Drop loop-local refs BEFORE the next `foreach` header overwrites `$Fiber`
               //   so any GC fork on refcount 2->1 is guarded before the next Fiber resumes (`PHP-1`)
               $Fiber = null;
               $Token = null;
               $bindingId = 0;
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
            }
         }
         if ($gcMasked) {
            $gcMasked = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if (
            $GenTokens !== []
            && $this->State->generation === $generation
            && $Fiber === null
            && $GenFibers === []
         ) {
            $GenTokens = [];
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      catch (Throwable $Throwable) {
         if ($gcMasked) {
            $gcMasked = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         try {
            $this->clean($Fiber, $Token, $bindingId, $GenFibers, $GenTokens, $GenBindings, $generation, false);
         }
         catch (Throwable $CleanError) {
            Guard::discard($CleanError, $this->Guard);
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }

         throw $Throwable;
      }

      if (
         $this->State->generation !== $generation
         || $Fiber !== null
         || $GenFibers !== []
         || $GenTokens !== []
      ) {
         try {
            $this->clean($Fiber, $Token, $bindingId, $GenFibers, $GenTokens, $GenBindings, $generation, true);
         }
         catch (Throwable $CleanExitError) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }

            throw $CleanExitError;
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Drain remaining `step()` locals and generations with fork guards (cold helper).
    *
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $Fiber
    * @param-out null $Token
    * @param array<int,Fiber<mixed,mixed,mixed,mixed>> $GenFibers
    * @param-out array{} $GenFibers
    * @param array<int,Cancellation> $GenTokens
    * @param-out array{} $GenTokens
    * @param array<int,int> $GenBindings
    * @param-out array{} $GenBindings
    */
   private function clean (
      null|Fiber &$Fiber,
      null|Cancellation &$Token,
      int $bindingId,
      array &$GenFibers,
      array &$GenTokens,
      array &$GenBindings,
      int $generation,
      bool $clean,
   ): void
   {
      // ! Snapshot by-reference parameters (pure refcount increment) before clearing
      //   under gc_disable() so zend.exception_ignore_args=0 cannot pin Fibers and
      //   cyclic GC cannot fire on the refcount 2 -> 1 clear.
      $LocalFiber = $Fiber;
      $LocalToken = $Token;
      $LocalFibers = $GenFibers;
      $LocalTokens = $GenTokens;
      $LocalBindings = $GenBindings;
      /** @var null|Throwable $DrainFirst */
      $DrainFirst = null;
      $gc = false;
      try {
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         while (
            $Fiber !== null
            || $Token !== null
            || $GenFibers !== []
            || $GenTokens !== []
            || $GenBindings !== []
         ) {
            try {
               $Fiber = null;
               $Token = null;
               $GenFibers = [];
               $GenTokens = [];
               $GenBindings = [];
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               if ($clean && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $this->Guard);
               }
            }
         }
      }
      finally {
         if ($gc) {
            $gc = false;
            gc_enable();
         }
      }
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      if ($this->State->generation !== $generation) {
         if ($LocalFiber !== null) {
            $this->contain($LocalFiber, $bindingId);
         }
         foreach ($LocalFibers as $remId => $RemFiber) {
            $this->contain($RemFiber, $LocalBindings[$remId] ?? 0);
         }
         $gc = pcntl_async_signals() === false && gc_enabled();
         if ($gc) {
            gc_disable();
         }
         unset($RemFiber);
         if ($gc) {
            gc_enable();
         }
      }
      if ($LocalFiber !== null) {
         try {
            $LocalFiber = null;
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            if ($clean && $DrainFirst === null) {
               $DrainFirst = $Dtor;
            }
            else {
               Guard::discard($Dtor, $this->Guard);
            }
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      if ($LocalToken !== null) {
         try {
            $LocalToken = null;
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            if ($clean && $DrainFirst === null) {
               $DrainFirst = $Dtor;
            }
            else {
               Guard::discard($Dtor, $this->Guard);
            }
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      if ($LocalFibers !== []) {
         foreach (array_keys($LocalFibers) as $remKey) {
            $gc = pcntl_async_signals() === false && gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $GenFiber = $LocalFibers[$remKey];
            unset($LocalFibers[$remKey]);
            $GenToken = $LocalTokens[$remKey] ?? null;
            unset($LocalTokens[$remKey]);
            if ($gc) {
               gc_enable();
            }
            try {
               $GenFiber = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($clean && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $this->Guard);
               }
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($GenToken !== null) {
               try {
                  $GenToken = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($clean && $DrainFirst === null) {
                     $DrainFirst = $Dtor;
                  }
                  else {
                     Guard::discard($Dtor, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
         }
      }
      if ($LocalTokens !== []) {
         foreach (array_keys($LocalTokens) as $tokKey) {
            $gc = pcntl_async_signals() === false && gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $GenToken = $LocalTokens[$tokKey];
            unset($LocalTokens[$tokKey]);
            if ($gc) {
               gc_enable();
            }
            try {
               $GenToken = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($clean && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $this->Guard);
               }
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
      }
      if ($DrainFirst !== null) {
         throw $DrainFirst;
      }
   }

   /**
    * Tick-queued Fiber walk under nested Fibers or async signals (`finally`
    * path for `FiberExit` unwind safety).
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function walk (
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $generation = $this->State->generation;
      $Generations = $this->capture($this->Fibers);
      $Generation = null;
      $Fiber = null;
      $Token = null;
      $clean = false;
      try {
         foreach ($Generations as $id => $Generation) {
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               break;
            }
            unset($Generations[$id]);

            $Fiber = $Generation['Fiber'];
            $Token = $Generation['Token'];
            $bindingId = $Generation['binding'];
            $entryDetach = $Generation['detach'];

            if (($this->Fibers[$id] ?? null) !== $Fiber) {
               continue;
            }

            // ! Unseat before resuming and prune `$Ticks` so long-lived tick Fibers stay O(1)
            unset($this->Fibers[$id]);
            $this->queued = $this->Fibers !== [];
            if ($this->Ticks !== null && isSet($this->Ticks[$Fiber])) {
               $tickIndexes = $this->Ticks[$Fiber];
               if ($tickIndexes === $id) {
                  unset($this->Ticks[$Fiber]);
               }
               else if (is_array($tickIndexes)) {
                  unset($tickIndexes[$id]);
                  if ($tickIndexes === []) {
                     unset($this->Ticks[$Fiber]);
                  }
                  else {
                     $this->Ticks[$Fiber] = $tickIndexes;
                  }
               }
            }

            if ($this->locate($Fiber)) {
               continue;
            }

            $delivered = false;
            $entryPid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $entryPid) {
               $this->guard();
               $entryPid = (int) getmypid();
            }
            $this->drive(
               $Fiber,
               $generation,
               $bindingId,
               $Token,
               $entryDetach,
               $entryPid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               null,
               true,
               $delivered,
            );
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               break;
            }
            // ! Drop loop-local refs BEFORE the next `foreach` header overwrites `$Generation`
            //   so any GC fork on refcount 2->1 is guarded before the next Fiber resumes (`PHP-1`)
            $Fiber = null;
            $Token = null;
            $Generation = null;
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         $clean = true;
      }
      finally {
         $hadRefs = $clean === false
            || $this->State->generation !== $generation
            || $Generation !== null
            || $Generations !== []
            || $Fiber !== null
            || $Token !== null;
         if ($hadRefs) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($this->State->generation !== $generation) {
               if ($Generation !== null) {
                  $this->contain($Generation['Fiber'], $Generation['binding']);
               }
               foreach ($Generations as $Remaining) {
                  $this->contain($Remaining['Fiber'], $Remaining['binding']);
               }
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
               unset($Remaining);
               if ($gc) {
                  gc_enable();
               }
            }
            /** @var null|Throwable $DrainFirst */
            $DrainFirst = null;
            if ($Fiber !== null) {
               try {
                  $Fiber = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($clean && $DrainFirst === null) {
                     $DrainFirst = $Dtor;
                  }
                  else {
                     Guard::discard($Dtor, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
            if ($Token !== null) {
               try {
                  $Token = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($clean && $DrainFirst === null) {
                     $DrainFirst = $Dtor;
                  }
                  else {
                     Guard::discard($Dtor, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
            if ($Generation !== null) {
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
               $GenFiber = $Generation['Fiber'];
               $GenToken = $Generation['Token'];
               $Generation = null;
               if ($gc) {
                  gc_enable();
               }
               try {
                  $GenFiber = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($clean && $DrainFirst === null) {
                     $DrainFirst = $Dtor;
                  }
                  else {
                     Guard::discard($Dtor, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
               if ($GenToken !== null) {
                  try {
                     $GenToken = null;
                  }
                  catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                     if ($clean && $DrainFirst === null) {
                        $DrainFirst = $Dtor;
                     }
                     else {
                        Guard::discard($Dtor, $this->Guard);
                     }
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
            }
            if ($Generations !== []) {
               foreach (array_keys($Generations) as $remKey) {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
                  $Entry = $Generations[$remKey];
                  unset($Generations[$remKey]);
                  $GenFiber = $Entry['Fiber'];
                  $GenToken = $Entry['Token'];
                  unset($Entry);
                  if ($gc) {
                     gc_enable();
                  }
                  try {
                     $GenFiber = null;
                  }
                  catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                     if ($clean && $DrainFirst === null) {
                        $DrainFirst = $Dtor;
                     }
                     else {
                        Guard::discard($Dtor, $this->Guard);
                     }
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
                  if ($GenToken !== null) {
                     try {
                        $GenToken = null;
                     }
                     catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                        if ($clean && $DrainFirst === null) {
                           $DrainFirst = $Dtor;
                        }
                        else {
                           Guard::discard($Dtor, $this->Guard);
                        }
                     }
                     finally {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                     }
                  }
               }
            }
            if ($DrainFirst !== null) {
               throw $DrainFirst;
            }
         }
      }
   }

   /**
    * Resume all Fibers awaiting readiness on descriptor `$id` (`SCHEDULE_READ`
    * or `SCHEDULE_WRITE`). Returns `true` when at least one waiter existed.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    * @param int $entryPid Optional owner PID captured by the caller before dispatch (`0` queries `getmypid()`).
    * @param bool $pinned When `true`, caller guarantees `$reads[$id]`/`$writes[$id]` stays pinned (`refcount >= 2`) across `unset()`, so `stream_close()` cannot fire inside `dispatch()`.
    */
   public function dispatch (
      int $id,
      int $flag,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      int $entryPid = 0,
      bool $pinned = false,
   ): bool
   {
      $write = $flag === Scheduler::SCHEDULE_WRITE;
      if ($write ? (isSet($this->awaitingWrites[$id]) === false) : (isSet($this->awaitingReads[$id]) === false)) {
         return false;
      }

      $unseatSafe = $pinned
         && $entryPid !== 0
         && $this->State->open
         && $this->State->pid === $entryPid
         && pcntl_async_signals() === false;
      $unseatGc = false;
      if ($unseatSafe) {
         $unseatGc = gc_enabled();
         if ($unseatGc) {
            gc_disable();
         }
      }

      if ($write) {
         $Waiters = $this->awaitingWrites[$id];
         unset($this->awaitingWrites[$id]);
         if (isSet($this->awaitingWriteDeadlines[$id])) {
            $this->forget($this->awaitingWriteDeadlines, $id, Scheduler::SCHEDULE_WRITE);
         }
      }
      else {
         $Waiters = $this->awaitingReads[$id];
         unset($this->awaitingReads[$id]);
         if (isSet($this->awaitingReadDeadlines[$id])) {
            $this->forget($this->awaitingReadDeadlines, $id, Scheduler::SCHEDULE_READ);
         }
      }
      if ($this->Waits !== null) {
         $Opposite = $write ? ($this->awaitingReads[$id] ?? null) : ($this->awaitingWrites[$id] ?? null);
         foreach ($Waiters as $QueuedFiber) {
            if ($Opposite === null || in_array($QueuedFiber, $Opposite, true) === false) {
               $this->unmark($QueuedFiber, $id);
            }
         }
         unset($QueuedFiber, $Opposite);
      }
      $this->awaited = count($this->awaitingReads) + count($this->awaitingWrites);

      $generation = $this->State->generation;

      // @ Fast single-waiter path (avoids capture() array allocation & finally frame)
      if (count($Waiters) === 1) {
         $Fiber = reset($Waiters);
         unset($Waiters);
         $Binding = $this->Bindings[$Fiber] ?? null;
         $Token = $Binding['Token'] ?? null;
         $bindingId = $Binding['id'] ?? 0;
         $entryDetach = $this->Detaches[$Fiber] ?? 0;
         unset($Binding);

         if ($pinned) {
            if ($write) {
               if (isSet($writing[$id]) === false) {
                  unset($writes[$id]);
                  ($this->Dirty)($id);
               }
            }
            else if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
               unset($reads[$id]);
               ($this->Dirty)($id);
            }
         }
         else {
            try {
               if ($write) {
                  if (isSet($writing[$id]) === false) {
                     unset($writes[$id]);
                     ($this->Dirty)($id);
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
               else if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
                  unset($reads[$id]);
                  ($this->Dirty)($id);
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
            catch (Throwable $Throwable) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $this->abandon($Fiber, $Token, $generation, $bindingId, $entryDetach, true, $reads, $writes, $connecting, $reading, $writing);

               throw $Throwable;
            }
         }

         $running = ($this->Running)();
         $sameGeneration = $this->State->generation === $generation;
         if ($unseatGc) {
            $unseatGc = false;
            gc_enable();
         }

         if ($running === false || $sameGeneration === false) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $this->abandon($Fiber, $Token, $generation, $bindingId, $entryDetach, true, $reads, $writes, $connecting, $reading, $writing);

            return true;
         }

         $delivered = false;
         if ($unseatSafe && $this->State->open && $this->State->pid === $entryPid) {
            $drivePid = $entryPid;
         }
         else {
            $drivePid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $drivePid) {
               $this->guard();
               $drivePid = (int) getmypid();
            }
         }
         try {
            $requeued = $this->drive(
               $Fiber,
               $generation,
               $bindingId,
               $Token,
               $entryDetach,
               $drivePid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               null,
               true,
               $delivered,
            );
         }
         catch (Throwable $Throwable) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($this->State->generation !== $generation) {
               $this->contain($Fiber, $bindingId);
            }
            $this->free($Fiber, $Token);

            throw $Throwable;
         }

         $async = pcntl_async_signals();
         if ($async) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         $sameGen = $this->State->generation === $generation;
         $fiberPinned = $sameGen
            && $async === false
            && (
               (
                  $requeued
                  && (
                     ($this->Waits !== null && isSet($this->Waits[$Fiber]))
                     || ($this->Ticks !== null && isSet($this->Ticks[$Fiber]))
                     || ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]))
                  )
               )
               || ($this->graves && ($this->Graveyard[spl_object_id($Fiber)] ?? null) === $Fiber)
            );
         if ($fiberPinned && ($Token === null || ($this->Bindings[$Fiber]['Token'] ?? null) === $Token)) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Fiber = null;
            $Token = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         else if ($fiberPinned) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Fiber = null;
            if ($dropGc) {
               gc_enable();
            }
            $this->free($Fiber, $Token);
         }
         else {
            if ($sameGen === false) {
               $this->contain($Fiber, $bindingId);
            }
            $this->free($Fiber, $Token);
         }

         return true;
      }

      if ($unseatGc) {
         $unseatGc = false;
         gc_enable();
      }

      if (Fiber::getCurrent() !== null || pcntl_async_signals()) {
         return $this->fan(
            $id,
            $write,
            $Waiters,
            $generation,
            $pinned,
            $reads,
            $writes,
            $connecting,
            $reading,
            $writing,
         );
      }

      $Generations = $this->capture($Waiters);
      foreach ($Generations as $Entry) {
         $this->dispatched[spl_object_id($Entry['Fiber'])] = [$generation, $Entry['binding'], $Entry['detach']];
      }
      unset($Waiters, $Entry);
      $Generation = null;
      $verifiedPid = $unseatSafe && $this->State->open && $this->State->pid === $entryPid
         ? $entryPid
         : 0;
      try {
         if ($write) {
            if (isSet($writing[$id]) === false) {
               unset($writes[$id]);
               ($this->Dirty)($id);
               if ($pinned === false) {
                  $verifiedPid = (int) getmypid();
                  if ($this->State->open && $this->State->pid !== $verifiedPid) {
                     $this->guard();
                     $verifiedPid = (int) getmypid();
                  }
               }
            }
         }
         else if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
            unset($reads[$id]);
            ($this->Dirty)($id);
            if ($pinned === false) {
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
            }
         }

         foreach ($Generations as $index => $Generation) {
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               break;
            }
            unset($Generations[$index], $this->dispatched[spl_object_id($Generation['Fiber'])]);
            $delivered = false;
            if ($verifiedPid === 0 || $this->State->open === false || $this->State->pid !== $verifiedPid) {
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
            }
            $requeued = $this->drive(
               $Generation['Fiber'],
               $generation,
               $Generation['binding'],
               $Generation['Token'],
               $Generation['detach'],
               $verifiedPid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               null,
               true,
               $delivered,
            );
            $verifiedPid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $verifiedPid) {
               $this->guard();
               $verifiedPid = (int) getmypid();
            }
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               break;
            }
            $GenFiber = $Generation['Fiber'];
            $GenToken = $Generation['Token'];
            $genPinned = (
               (
                  $requeued
                  && (
                     ($this->Waits !== null && isSet($this->Waits[$GenFiber]))
                     || ($this->Ticks !== null && isSet($this->Ticks[$GenFiber]))
                  )
               )
               || ($this->graves && ($this->Graveyard[spl_object_id($GenFiber)] ?? null) === $GenFiber)
            )
               && ($GenToken === null || ($this->Bindings[$GenFiber]['Token'] ?? null) === $GenToken)
               && pcntl_async_signals() === false; // @phpstan-ignore identical.alwaysTrue (drive() may enable async signals)
            if ($genPinned) {
               $dropGc = gc_enabled();
               if ($dropGc) {
                  gc_disable();
               }
               $Generation = null;
               $GenFiber = null;
               $GenToken = null;
               if ($dropGc) {
                  gc_enable();
               }
               $verifiedPid = $this->State->open ? $this->State->pid : 0;
            }
            else {
               $GenFiber = null;
               $GenToken = null;
               $Generation = null;
               $verifiedPid = (int) getmypid();
               if ($this->State->open && $this->State->pid !== $verifiedPid) {
                  $this->guard();
                  $verifiedPid = (int) getmypid();
               }
            }
         }
      }
      catch (Throwable $Throwable) {
         $this->unwind($Generation, $Generations, $generation, $reads, $writes, $connecting, $reading, $writing);

         throw $Throwable;
      }

      if ($this->State->generation !== $generation || $Generation !== null || $Generations !== []) {
         $this->unwind($Generation, $Generations, $generation, $reads, $writes, $connecting, $reading, $writing);
      }

      return true;
   }

   /**
    * Drop local `$Fiber`/`$Token` references sequentially with fork guards
    * (main-stack fast path free of `try/finally` for tracing JIT; nested
    * Fibers delegate to `unlink()` for `FiberExit` unwind safety).
    *
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $Fiber
    * @param-out null $Token
    */
   private function free (null|Fiber &$Fiber, null|Cancellation &$Token): void
   {
      if (Fiber::getCurrent() !== null) {
         $this->unlink($Fiber, $Token);

         return;
      }

      if ($Fiber === null && $Token === null) {
         return;
      }

      $LocalFiber = $Fiber;
      $LocalToken = $Token;
      $gc = false;
      $async = pcntl_async_signals();
      try {
         if ($async === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Fiber = null;
         $Token = null;
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($async && $this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
      catch (Throwable $Throwable) {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal may interrupt gc_disable() block)
            $Fiber = null;
            $Token = null;
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) { // @phpstan-ignore booleanAnd.leftAlwaysTrue (clear block may throw when State->open is false)
            $this->guard();
         }
         if ($LocalFiber !== null) {
            try {
               $LocalFiber = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         if ($LocalToken !== null) {
            try {
               $LocalToken = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }

         throw $Throwable;
      }
      if ($LocalFiber !== null) {
         try {
            $LocalFiber = null;
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (Fiber destructor may throw)
            if ($this->State->open && $this->State->pid !== getmypid()) {
               try {
                  $this->guard();
               }
               catch (Throwable $GuardErr) {
                  if ($LocalToken !== null) {
                     try {
                        $LocalToken = null;
                     }
                     catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                        Guard::discard($Dtor, $this->Guard);
                     }
                     if ($this->State->open && $this->State->pid !== getmypid()) { // @phpstan-ignore booleanAnd.leftAlwaysTrue (guard or destructor may close State)
                        $this->guard();
                     }
                  }

                  throw $GuardErr;
               }
            }
            if ($LocalToken !== null) {
               try {
                  $LocalToken = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($Dtor, $this->Guard);
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }

            throw $Throwable;
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
      if ($LocalToken !== null) {
         try {
            $LocalToken = null;
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (Cancellation observer destructor may throw)
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }

            throw $Throwable;
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Nested-Fiber fallback for `free()` using `try/finally` so `FiberExit`
    * unwind still runs fork guards.
    *
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $Fiber
    * @param-out null $Token
    */
   private function unlink (null|Fiber &$Fiber, null|Cancellation &$Token): void
   {
      $LocalFiber = $Fiber;
      $LocalToken = $Token;
      $gc = false;
      $bodyDone = false;
      try {
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Fiber = null;
         $Token = null;
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($LocalFiber !== null) {
            try {
               $LocalFiber = null;
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         $bodyDone = true;
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
            $Fiber = null;
            $Token = null;
            $gc = false;
            gc_enable();
         }
         if ($LocalFiber !== null) {
            try {
               $LocalFiber = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         if ($LocalToken !== null) {
            try {
               $LocalToken = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($bodyDone === false) {
                  Guard::discard($Dtor, $this->Guard);
               }
               else {
                  throw $Dtor;
               }
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
      }
   }

   /**
    * Retain and drop a single un-dispatched waiter safely (cold helper).
    *
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $Fiber
    * @param-out null $Token
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function abandon (
      null|Fiber &$Fiber,
      null|Cancellation &$Token,
      int $generation,
      int $bindingId,
      int $entryDetach,
      bool $retain,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $LocalFiber = $Fiber;
      $LocalToken = $Token;
      $Remaining = $retain && $LocalFiber !== null
         ? [['Fiber' => $LocalFiber, 'Token' => $LocalToken, 'binding' => $bindingId, 'detach' => $entryDetach]]
         : [];
      $gc = false;
      $bodyDone = false;
      try {
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Fiber = null;
         $Token = null;
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($Remaining !== []) {
            $this->retain(
               $Remaining,
               $generation,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
            );
         }
         $bodyDone = true;
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
            $Fiber = null;
            $Token = null;
            $gc = false;
            gc_enable();
         }
         if ($Remaining !== []) {
            try {
               $this->retain(
                  $Remaining,
                  $generation,
                  $reads,
                  $writes,
                  $connecting,
                  $reading,
                  $writing,
               );
            }
            catch (Throwable $Dtor) {
               Guard::discard($Dtor, $this->Guard);
            }
            $gcFin = pcntl_async_signals() === false && gc_enabled();
            if ($gcFin) {
               gc_disable();
            }
            $Remaining = [];
            if ($gcFin) {
               gc_enable();
            }
         }
         try {
            $LocalFiber = null;
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            if ($bodyDone === false) {
               Guard::discard($Dtor, $this->Guard);
            }
            else {
               throw $Dtor;
            }
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($LocalToken !== null) {
               try {
                  $LocalToken = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  if ($bodyDone === false) {
                     Guard::discard($Dtor, $this->Guard);
                  }
                  else {
                     throw $Dtor;
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
         }
      }
   }

   /**
    * Clean up in-flight multi-waiter references on early break or exception.
    *
    * @param null|array{Fiber:Fiber<mixed,mixed,mixed,mixed>,Token:null|Cancellation,binding:int,detach:int} $Generation
    * @param-out null $Generation
    * @param array<int,array{Fiber:Fiber<mixed,mixed,mixed,mixed>,Token:null|Cancellation,binding:int,detach:int}> $Generations
    * @param-out array{} $Generations
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function unwind (
      null|array &$Generation,
      array &$Generations,
      int $generation,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $LocalGeneration = $Generation;
      $LocalGenerations = $Generations;
      $gc = false;
      $bodyDone = false;
      try {
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Generation = null;
         $Generations = [];
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($this->dispatched !== []) {
            if ($LocalGeneration !== null) {
               unset($this->dispatched[spl_object_id($LocalGeneration['Fiber'])]);
            }
            foreach ($LocalGenerations as $RemEntry) {
               unset($this->dispatched[spl_object_id($RemEntry['Fiber'])]);
            }
            if (pcntl_async_signals() === false && gc_enabled()) {
               gc_disable();
               $gc = true;
            }
            unset($RemEntry);
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         if ($this->State->generation !== $generation && $LocalGeneration !== null) {
            $this->contain($LocalGeneration['Fiber'], $LocalGeneration['binding']);
         }
         if ($LocalGeneration !== null) {
            if (pcntl_async_signals() === false && gc_enabled()) {
               gc_disable();
               $gc = true;
            }
            $GenFiber = $LocalGeneration['Fiber'];
            $GenToken = $LocalGeneration['Token'];
            $LocalGeneration = null;
            if ($gc) {
               $gc = false;
               gc_enable();
            }
            $this->free($GenFiber, $GenToken);
         }
         $bodyDone = true;
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
            $Generation = null;
            $Generations = [];
            $gc = false;
            gc_enable();
         }
         try {
            if ($this->dispatched !== []) {
               if ($LocalGeneration !== null) {
                  unset($this->dispatched[spl_object_id($LocalGeneration['Fiber'])]);
               }
               foreach ($LocalGenerations as $RemEntry) {
                  unset($this->dispatched[spl_object_id($RemEntry['Fiber'])]);
               }
               $gcFin = pcntl_async_signals() === false && gc_enabled();
               if ($gcFin) {
                  gc_disable();
               }
               unset($RemEntry);
               if ($gcFin) {
                  gc_enable();
               }
            }
            if ($LocalGeneration !== null) {
               if ($this->State->generation !== $generation) {
                  $this->contain($LocalGeneration['Fiber'], $LocalGeneration['binding']);
               }
               $gcFin = pcntl_async_signals() === false && gc_enabled();
               if ($gcFin) {
                  gc_disable();
               }
               $GenFiber = $LocalGeneration['Fiber'];
               $GenToken = $LocalGeneration['Token'];
               $LocalGeneration = null;
               if ($gcFin) {
                  gc_enable();
               }
               try {
                  $this->free($GenFiber, $GenToken);
               }
               catch (Throwable $Dtor) {
                  Guard::discard($Dtor, $this->Guard);
               }
            }
            if ($LocalGenerations !== []) {
               if ($bodyDone === false) {
                  try {
                     $this->retain($LocalGenerations, $generation, $reads, $writes, $connecting, $reading, $writing);
                  }
                  catch (Throwable $Dtor) {
                     Guard::discard($Dtor, $this->Guard);
                  }
               }
               else {
                  $this->retain($LocalGenerations, $generation, $reads, $writes, $connecting, $reading, $writing);
               }
            }
         }
         finally {
            $LocalGenerations = [];
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
   }

   /**
    * Multi-waiter dispatch under nested Fibers or async signals (uses `finally`
    * for `FiberExit` unwind safety).
    *
    * @param array<int,Fiber<mixed,mixed,mixed,mixed>> $Waiters
    * @param-out array{} $Waiters
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function fan (
      int $id,
      bool $write,
      array &$Waiters,
      int $generation,
      bool $pinned,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      $Generations = [];
      $Generation = null;
      $clean = false;
      $detached = false;
      $gc = false;
      try {
         $Generations = $this->capture($Waiters);
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Waiters = [];
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($write) {
            if (isSet($writing[$id]) === false) {
               unset($writes[$id]);
               ($this->Dirty)($id);
               if ($pinned === false) {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
         }
         else if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
            unset($reads[$id]);
            ($this->Dirty)($id);
            if ($pinned === false) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         $detached = true;

         foreach ($Generations as $index => $Generation) {
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               break;
            }
            unset($Generations[$index]);
            $delivered = false;
            $entryPid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $entryPid) {
               $this->guard();
               $entryPid = (int) getmypid();
            }
            $this->drive(
               $Generation['Fiber'],
               $generation,
               $Generation['binding'],
               $Generation['Token'],
               $Generation['detach'],
               $entryPid,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               null,
               true,
               $delivered,
            );
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if (($this->Running)() === false || $this->State->generation !== $generation) {
               break;
            }
            $Generation = null;
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         $clean = true;
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
            $Waiters = [];
            $gc = false;
            gc_enable();
         }
         if ($Waiters !== []) {
            $Generations = $this->capture($Waiters);
            $gcFin = pcntl_async_signals() === false && gc_enabled();
            if ($gcFin) {
               gc_disable();
            }
            $Waiters = [];
            if ($gcFin) {
               gc_enable();
            }
         }
         if ($detached === false) {
            if ($write) {
               if (isSet($writing[$id]) === false) {
                  unset($writes[$id]);
                  ($this->Dirty)($id);
                  if ($pinned === false && $this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
            else if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
               unset($reads[$id]);
               ($this->Dirty)($id);
               if ($pinned === false && $this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         $hadRefs = $clean === false || $this->State->generation !== $generation || $Generation !== null || $Generations !== [];
         if ($hadRefs) {
            $this->unwind($Generation, $Generations, $generation, $reads, $writes, $connecting, $reading, $writing);
         }
      }

      return true;
   }

   /**
    * Release every evicted generation at the reactor safe point outside any
    * queue walk (`.docs/PHP/IMPROVEMENTS.md` `PHP-4`).
    *
    * @param bool $track Whether to probe each Fiber via `WeakReference` to report
    *    whether at least one actually unwound (`false` skips the per-Fiber probe
    *    when the caller ignores the return value or tracks `$State->mutations`).
    *
    * @return bool Whether at least one Fiber actually unwound on release.
    */
   public function reap (bool $track = true): bool
   {
      if ($this->Graveyard === []) {
         return false;
      }

      if (Fiber::getCurrent() !== null || pcntl_async_signals()) {
         return $this->sweep();
      }

      $unwound = false;
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }

      while ($this->Graveyard !== []) {
         $Graveyard = [];
         $Fiber = null;
         $needsGuard = false;
         $gc = false;
         try {
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $Graveyard = $this->Graveyard;
            $this->Graveyard = [];
            $this->graves = false;
            $this->State->mutations++;
            if ($gc) {
               $gc = false;
               gc_enable();
            }

            foreach (array_keys($Graveyard) as $key) {
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
               $Fiber = $Graveyard[$key];
               unset($Graveyard[$key]);
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
               if ($track) {
                  $wasSuspended = $Fiber->isSuspended();
                  $Probe = WeakReference::create($Fiber);
               }
               $needsGuard = true;
               try {
                  // ! Last reactor reference: PHP runs the Fiber's `finally` blocks here if unreferenced externally
                  $Fiber = null;
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                  $unwound = true;
                  Guard::discard($Throwable, $this->Guard);
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $needsGuard = false;

               if ($track) {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
                  $Live = $Probe->get();
                  if ($Live === null || ($wasSuspended && $Live->isSuspended() === false)) {
                     $unwound = true;
                  }
                  $Live = null;
                  $Probe = null;
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
            }
         }
         catch (Throwable $Throwable) {
            if ($gc) {
               gc_enable();
            }
            if ($needsGuard) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($Fiber !== null || $Graveyard !== []) {
               $this->restore($Fiber, $Graveyard);
            }

            throw $Throwable;
         }
      }

      return $unwound;
   }

   /**
    * Re-seat un-reaped graveyard entries back into `$this->Graveyard` on error.
    *
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $Fiber
    * @param array<int,Fiber<mixed,mixed,mixed,mixed>> $Graveyard
    */
   private function restore (null|Fiber &$Fiber, array &$Graveyard): void
   {
      $gc = gc_enabled();
      $needsGuard = false;
      try {
         if ($gc) {
            gc_disable();
         }
         if ($Fiber !== null) {
            $this->Graveyard[spl_object_id($Fiber)] = $Fiber;
            $this->graves = true;
            $this->State->mutations++;
            $Fiber = null;
            $needsGuard = true;
         }
         if ($Graveyard !== []) {
            foreach ($Graveyard as $Remaining) {
               $this->Graveyard[spl_object_id($Remaining)] = $Remaining;
            }
            $this->graves = true;
            $this->State->mutations++;
            $Graveyard = [];
            unset($Remaining);
            $needsGuard = true;
         }
      }
      finally {
         if ($gc) {
            gc_enable();
         }
      }
      if ($needsGuard) {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Reap evicted generations under nested Fibers or async signals (`finally`
    * path for `FiberExit` unwind safety).
    */
   private function sweep (): bool
   {
      $unwound = false;
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }

      while ($this->Graveyard !== []) {
         $Graveyard = [];
         $Fiber = null;
         $needsGuard = false;
         try {
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $Graveyard = $this->Graveyard;
               $this->Graveyard = [];
               $this->graves = false;
               $this->State->mutations++;
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
            }

            foreach (array_keys($Graveyard) as $key) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $Fiber = $Graveyard[$key];
                  unset($Graveyard[$key]);
               }
               finally {
                  if ($gc) {
                     gc_enable();
                  }
               }
               $wasSuspended = $Fiber->isSuspended();
               $Probe = WeakReference::create($Fiber);
               $needsGuard = true;
               try {
                  // ! Last reactor reference: PHP runs the Fiber's `finally` blocks here if unreferenced externally
                  $Fiber = null;
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                  $unwound = true;
                  Guard::discard($Throwable, $this->Guard);
               }
               finally {
                  // ! Guard immediately after every drop: even a pooled refcount 2->1
                  //   decrement can trigger synchronous gc_collect_cycles() and fork (`PHP-1`)
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  $needsGuard = false;
               }
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $Live = $Probe->get();
                  if ($Live === null || ($wasSuspended && $Live->isSuspended() === false)) {
                     $unwound = true;
                  }
                  $Live = null;
                  $Probe = null;
               }
               finally {
                  if ($gc) {
                     gc_enable();
                  }
               }
            }
         }
         finally {
            if ($needsGuard) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($Fiber !== null || $Graveyard !== []) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  if ($Fiber !== null) {
                     $this->Graveyard[spl_object_id($Fiber)] = $Fiber;
                     $this->graves = true;
                     $this->State->mutations++;
                     $Fiber = null;
                     $needsGuard = true;
                  }
                  if ($Graveyard !== []) {
                     foreach ($Graveyard as $Remaining) {
                        $this->Graveyard[spl_object_id($Remaining)] = $Remaining;
                     }
                     $this->graves = true;
                     $this->State->mutations++;
                     $Graveyard = [];
                     unset($Remaining);
                     $needsGuard = true;
                  }
               }
               finally {
                  if ($gc) {
                     gc_enable();
                  }
               }
               if ($needsGuard) {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
         }
      }

      return $unwound;
   }

   /**
    * Expire timed awaiting-I/O Fibers due at `$now` via the min-heap, and bound
    * `$wait` by the nearest remaining live awaiting-I/O deadline.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    * @return bool Whether at least one due deadline bucket expired.
    */
   public function expire (
      float $now,
      null|float &$wait,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      if ($this->timed === false) {
         return false;
      }
      if ($this->nextDeadline > 0.0 && $now < $this->nextDeadline) {
         $fiberWait = $this->nextDeadline - $now;
         if ($wait === null || $fiberWait < $wait) {
            $wait = $fiberWait;
         }

         return false;
      }

      $Heap = $this->Deadlines;
      /** @var list<array{float,int,int}> $due */
      $due = [];
      /** @var array<int,array<int,true>> $seen */
      $seen = [];

      while ($Heap->isEmpty() === false) {
         [$deadline, $flag, $id] = $Heap->top();
         if ($deadline > $now) {
            break;
         }
         $Heap->extract();

         $live = $flag === Scheduler::SCHEDULE_READ
            ? ($this->awaitingReadDeadlines[$id] ?? null)
            : ($this->awaitingWriteDeadlines[$id] ?? null);
         if ($live !== $deadline || isset($seen[$flag][$id])) {
            $this->staleDeadlines--;

            continue;
         }

         $seen[$flag][$id] = true;
         $due[] = [$deadline, $flag, $id];
      }

      $ran = false;
      $this->expiring = $seen;
      try {
         foreach ($due as $dueIndex => [$deadline, $flag, $id]) {
            unset($due[$dueIndex]);

            $write = $flag === Scheduler::SCHEDULE_WRITE;
            $live = $write
               ? ($this->awaitingWriteDeadlines[$id] ?? null)
               : ($this->awaitingReadDeadlines[$id] ?? null);
            if (isset($this->expiring[$flag][$id]) === false || $live !== $deadline) {
               unset($this->expiring[$flag][$id]);
               if ($this->Deadlines === $Heap) {
                  $this->staleDeadlines--;
               }

               continue;
            }
            unset($this->expiring[$flag][$id]);
            $ran = true;

            if ($write) {
               $Queued = $this->awaitingWrites[$id] ?? [];
               unset($this->awaitingWrites[$id]);
               if ($this->Deadlines === $Heap) {
                  unset($this->awaitingWriteDeadlines[$id]);
               }
               else {
                  $this->forget($this->awaitingWriteDeadlines, $id, Scheduler::SCHEDULE_WRITE);
               }
               $dropRead = false;
               $dropWrite = isSet($writing[$id]) === false;
            }
            else {
               $Queued = $this->awaitingReads[$id] ?? [];
               unset($this->awaitingReads[$id]);
               if ($this->Deadlines === $Heap) {
                  unset($this->awaitingReadDeadlines[$id]);
               }
               else {
                  $this->forget($this->awaitingReadDeadlines, $id, Scheduler::SCHEDULE_READ);
               }
               $dropRead = isSet($reading[$id]) === false && isSet($connecting[$id]) === false;
               $dropWrite = false;
            }
            if ($this->Waits !== null && $Queued !== []) {
               $Opposite = $write ? ($this->awaitingReads[$id] ?? null) : ($this->awaitingWrites[$id] ?? null);
               foreach ($Queued as $QueuedFiber) {
                  if ($Opposite === null || in_array($QueuedFiber, $Opposite, true) === false) {
                     $this->unmark($QueuedFiber, $id);
                  }
               }
               unset($QueuedFiber, $Opposite);
            }
            $this->recount();
            $this->timed = $this->awaitingReadDeadlines !== [] || $this->awaitingWriteDeadlines !== [];
            if ($this->timed === false) {
               $this->nextDeadline = 0.0;
            }
            else if ($this->nextDeadline === 0.0 || $this->nextDeadline === $deadline) {
               if ($due !== []) {
                  $this->nextDeadline = 0.0;
               }
               else {
                  $this->peek();
               }
            }

            $generation = $this->State->generation;
            $Generations = $this->capture($Queued);
            unset($Queued);
            $Generation = null;
            $clean = false;
            try {
               if ($dropRead) {
                  ($this->Dirty)($id);
                  try {
                     unset($reads[$id]);
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
               if ($dropWrite) {
                  ($this->Dirty)($id);
                  try {
                     unset($writes[$id]);
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }

               foreach ($Generations as $index => $Generation) {
                  if (($this->Running)() === false || $this->State->generation !== $generation) {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                     break;
                  }
                  unset($Generations[$index]);
                  $delivered = false;
                  $entryPid = (int) getmypid();
                  if ($this->State->open && $this->State->pid !== $entryPid) {
                     $this->guard();
                     $entryPid = (int) getmypid();
                  }
                  $this->drive(
                     $Generation['Fiber'],
                     $generation,
                     $Generation['binding'],
                     $Generation['Token'],
                     $Generation['detach'],
                     $entryPid,
                     $reads,
                     $writes,
                     $connecting,
                     $reading,
                     $writing,
                     null,
                     true,
                     $delivered,
                  );
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  if (($this->Running)() === false || $this->State->generation !== $generation) {
                     break;
                  }
                  $Generation = null;
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
               $clean = true;
            }
            finally {
               $hadRefs = $clean === false || $this->State->generation !== $generation || $Generation !== null || $Generations !== [];
               if ($hadRefs) {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  if ($this->State->generation !== $generation && $Generation !== null) {
                     $this->contain($Generation['Fiber'], $Generation['binding']);
                  }
               }
               try {
                  if ($Generation !== null) {
                     $gc = gc_enabled();
                     if ($gc) {
                        gc_disable();
                     }
                     $GenFiber = $Generation['Fiber'];
                     $GenToken = $Generation['Token'];
                     $Generation = null;
                     if ($gc) {
                        gc_enable();
                     }
                     try {
                        $GenFiber = null;
                     }
                     finally {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                        if ($GenToken !== null) {
                           try {
                              $GenToken = null;
                           }
                           finally {
                              if ($this->State->open && $this->State->pid !== getmypid()) {
                                 $this->guard();
                              }
                           }
                        }
                     }
                  }
               }
               finally {
                  try {
                     if ($Generations !== []) {
                        $this->retain($Generations, $generation, $reads, $writes, $connecting, $reading, $writing);
                     }
                  }
                  finally {
                     $Generations = [];
                     if ($hadRefs) {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                     }
                  }
               }
            }

            if (($this->Running)() === false || $this->State->generation !== $generation) {
               break;
            }
         }
      }
      finally {
         // ? Restore unvisited live due deadlines back to the min-heap when paused mid-batch
         if ($due !== [] && $this->Deadlines === $Heap) {
            foreach ($due as [$remDeadline, $remFlag, $remId]) {
               $live = $remFlag === Scheduler::SCHEDULE_READ
                  ? ($this->awaitingReadDeadlines[$remId] ?? null)
                  : ($this->awaitingWriteDeadlines[$remId] ?? null);
               if (isset($this->expiring[$remFlag][$remId]) && $live === $remDeadline) {
                  $this->Deadlines->insert([$remDeadline, $remFlag, $remId]);
               }
               else {
                  $this->staleDeadlines--;
               }
            }
         }
         $this->expiring = [];
         if ($this->timed === false) {
            $this->nextDeadline = 0.0;
         }
         else {
            $this->peek();
         }
      }

      if ($ran) {
         $wait = null;
         $now = microtime(true);
      }

      $fiberWait = $this->bound($now);
      if ($fiberWait !== null && ($wait === null || $fiberWait < $wait)) {
         $wait = $fiberWait;
      }

      return $ran;
   }

   /**
    * Compute the nearest remaining awaiting-I/O deadline in seconds without
    * expiring any Fibers (or `null` when no timed awaiting Fibers remain).
    */
   public function bound (float $now): null|float
   {
      if ($this->timed === false) {
         return null;
      }

      if ($this->awaitingReadDeadlines === [] && $this->awaitingWriteDeadlines === []) {
         $this->Deadlines = new SplMinHeap;
         $this->staleDeadlines = 0;
         $this->timed = false;
         $this->nextDeadline = 0.0;

         return null;
      }

      while ($this->Deadlines->isEmpty() === false) {
         [$deadline, $flag, $id] = $this->Deadlines->top();
         $live = $flag === Scheduler::SCHEDULE_READ
            ? ($this->awaitingReadDeadlines[$id] ?? null)
            : ($this->awaitingWriteDeadlines[$id] ?? null);
         if ($live === $deadline) {
            $this->nextDeadline = $deadline;

            return max(0.0, $deadline - $now);
         }

         $this->Deadlines->extract();
         $this->staleDeadlines--;
      }

      $this->nextDeadline = 0.0;

      return null;
   }

   /**
    * Pop the Fibers awaiting a removed socket, snapshot their generations, and
    * clear its deadline without running user destructors.
    *
    * @return array<int,array{
    *    Fiber:Fiber<mixed,mixed,mixed,mixed>,
    *    Token:null|Cancellation,
    *    binding:int,
    *    detach:int
    * }>
    */
   public function extract (int $id, int $flag): array
   {
      $write = $flag === Scheduler::SCHEDULE_WRITE;
      if ($write) {
         $Queued = $this->awaitingWrites[$id] ?? [];
         unset($this->awaitingWrites[$id]);
         $this->forget($this->awaitingWriteDeadlines, $id, Scheduler::SCHEDULE_WRITE);
      }
      else {
         $Queued = $this->awaitingReads[$id] ?? [];
         unset($this->awaitingReads[$id]);
         $this->forget($this->awaitingReadDeadlines, $id, Scheduler::SCHEDULE_READ);
      }
      if ($this->Waits !== null && $Queued !== []) {
         $Opposite = $write ? ($this->awaitingReads[$id] ?? null) : ($this->awaitingWrites[$id] ?? null);
         foreach ($Queued as $QueuedFiber) {
            if ($Opposite === null || in_array($QueuedFiber, $Opposite, true) === false) {
               $this->unmark($QueuedFiber, $id);
            }
         }
         unset($QueuedFiber, $Opposite);
      }
      $this->recount();

      return $Queued === [] ? [] : $this->capture($Queued);
   }

   /**
    * Move extracted Fibers awaiting a removed socket back to tick scheduling
    * (evicting terminal/detached generations and burying destroyed ones).
    *
    * @param array<int,array{
    *    Fiber:Fiber<mixed,mixed,mixed,mixed>,
    *    Token:null|Cancellation,
    *    binding:int,
    *    detach:int
    * }> $Generations
    * @param-out array{} $Generations
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   public function release (
      array &$Generations,
      int $generation,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      bool $suppress = false,
   ): void
   {
      $First = null;
      $Pending = $Generations;
      $Fiber = null;
      $Token = null;
      $bindingId = 0;
      $entryDetach = 0;
      $gc = false;

      try {
         try {
            if (pcntl_async_signals() === false && gc_enabled()) {
               gc_disable();
               $gc = true;
            }
            $Generations = [];
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         catch (Throwable $ClearErr) { // @phpstan-ignore catch.neverThrown
            if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal may interrupt gc_disable() block)
               $Generations = [];
               $gc = false;
               gc_enable();
            }
            if ($suppress) {
               Guard::discard($ClearErr, $this->Guard);
            }
            else {
               throw $ClearErr;
            }
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         foreach (array_keys($Pending) as $key) {
            $Entry = $Pending[$key];
            unset($Pending[$key]);
            $Fiber = $Entry['Fiber'];
            $Token = $Entry['Token'];
            $bindingId = $Entry['binding'];
            $entryDetach = $Entry['detach'];
            unset($Entry);

            $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
            if ($currentId !== $bindingId || $Token?->settled === true) {
               if ($currentId === 0 || $currentId === $bindingId) {
                  try {
                     $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
                  }
                  catch (Throwable $Throwable) {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                     $this->contain($Fiber, $bindingId);
                     if ($suppress === false && $First === null) {
                        $First = $Throwable;
                     }
                     else {
                        Guard::discard($Throwable, $this->Guard);
                     }
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
               $Fiber = null;
               $Token = null;
               $bindingId = 0;
               $entryDetach = 0;

               continue;
            }

            if ($this->detect($Fiber, $bindingId, $entryDetach)) {
               $this->contain($Fiber, $bindingId);
            }
            else if ($Fiber->isSuspended() && $this->locate($Fiber) === false) {
               if ($this->State->generation !== $generation) {
                  $this->bury($Fiber);
               }
               else {
                  $this->park($Fiber);
               }
            }
            $Fiber = null;
            $Token = null;
            $bindingId = 0;
            $entryDetach = 0;
         }
      }
      finally {
         if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
            $Generations = [];
            $gc = false;
            gc_enable();
         }
         if ($Fiber !== null) {
            $this->rescue($Fiber, $Token, $generation, $bindingId, $entryDetach);
         }
         $Fiber = null;
         $Token = null;
         $bindingId = 0;
         $entryDetach = 0;
         foreach (array_keys($Pending) as $key) {
            $Entry = $Pending[$key];
            unset($Pending[$key]);
            $Rem = $Entry['Fiber'];
            $RemToken = $Entry['Token'];
            $remBinding = $Entry['binding'];
            $remDetach = $Entry['detach'];
            unset($Entry);
            $this->rescue($Rem, $RemToken, $generation, $remBinding, $remDetach);
         }
         unset($Rem, $RemToken);
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }

      if ($this->State->generation !== $generation && $this->State->entered === false && $this->Graveyard !== []) {
         $this->reap();
      }

      if ($First !== null) {
         throw $First;
      }
   }

   /**
    * Tell whether any awaited descriptor is no longer an open stream resource.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   public function probe (array &$reads, array &$writes): bool
   {
      foreach ($this->awaitingReads as $id => $_) {
         if (is_resource($reads[$id] ?? null) === false) {
            return true;
         }
      }
      foreach ($this->awaitingWrites as $id => $_) {
         if (is_resource($writes[$id] ?? null) === false) {
            return true;
         }
      }

      return false;
   }

   /**
    * Phase 1 of `destroy()`: seat every parked tick and awaiting Fiber into
    * `$Graveyard` and reset all queues and deadlines BEFORE stream teardown.
    */
   public function collect (): void
   {
      $this->Detaches ??= new WeakMap;
      foreach ($this->Fibers as $Fiber) {
         $this->Detaches[$Fiber] = ++$this->detach;
         $this->Graveyard[spl_object_id($Fiber)] = $Fiber;
      }
      foreach ([$this->awaitingReads, $this->awaitingWrites] as $Buckets) {
         foreach ($Buckets as $Queued) {
            foreach ($Queued as $Fiber) {
               $this->Detaches[$Fiber] = ++$this->detach;
               $this->Graveyard[spl_object_id($Fiber)] = $Fiber;
            }
         }
      }
      // ! A sleeper's only hold is its timer's callback, dropped when the host
      //   clears its timers: seated first, it is released by reap() instead
      foreach ($this->Sleeps ?? [] as $Fiber => $timer) {
         $this->Detaches[$Fiber] = ++$this->detach;
         $this->Graveyard[spl_object_id($Fiber)] = $Fiber;
      }
      unset($Fiber, $Queued, $Buckets, $timer);

      $this->awaitingReads = [];
      $this->awaitingWrites = [];
      $this->awaitingReadDeadlines = [];
      $this->awaitingWriteDeadlines = [];
      $this->Deadlines = new SplMinHeap;
      $this->staleDeadlines = 0;
      $this->expiring = [];
      $this->Fibers = [];
      $this->dispatched = [];
      $this->Waits = null;
      $this->Ticks = null;
      $this->Sleeps = null;
      $this->sleeping = 0;
      $this->parked = 0;
      $this->queued = false;
      $this->awaited = 0;
      $this->timed = false;
      $this->nextDeadline = 0.0;
      $this->graves = $this->Graveyard !== [];
   }

   /**
    * Phase 2 of `destroy()`: cancel active binding tokens and drop binding
    * closures iteratively before the final `reap()`.
    */
   public function clear (null|Throwable &$First = null): void
   {
      $Bindings = [];
      foreach ($this->Bindings as $Binding) {
         $Bindings[] = $Binding;
      }
      $this->Bindings = new WeakMap;
      $this->UnreadSpins = null;
      unset($Binding);

      foreach ($Bindings as $Binding) {
         $Token = $Binding['Token'];
         if ($Token === null || $Token->settled) {
            continue;
         }
         try {
            $Token->cancel();
         }
         catch (Throwable $Throwable) {
            Guard::discard($Throwable, $this->Guard);
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      unset($Binding, $Token);

      while ($Bindings !== []) {
         $key = array_key_last($Bindings);
         $Entry = $Bindings[$key];
         unset($Bindings[$key]);
         $Enter = $Entry['Enter'];
         $Leave = $Entry['Leave'];
         $EntryToken = $Entry['Token'];
         $EntryContext = $Entry['Context'] ?? null;
         unset($Entry);

         // ! Drop each closure/token/context iteratively with guard between destructors so `reap()` sees zero retained handles
         try {
            $EntryToken = null;
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($First === null) {
               $First = $Throwable;
            }
            else {
               Guard::discard($Throwable, $this->Guard);
            }
         }
         finally {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            try {
               $Enter = null;
            }
            catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               if ($First === null) {
                  $First = $Throwable;
               }
               else {
                  Guard::discard($Throwable, $this->Guard);
               }
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               try {
                  $Leave = null;
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  if ($First === null) {
                     $First = $Throwable;
                  }
                  else {
                     Guard::discard($Throwable, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  if ($EntryContext !== null) {
                     try {
                        $EntryContext = null;
                     }
                     catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                        if ($First === null) {
                           $First = $Throwable;
                        }
                        else {
                           Guard::discard($Throwable, $this->Guard);
                        }
                     }
                     finally {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                     }
                  }
               }
            }
         }
      }
   }

   /**
    * Unified single-step Fiber transition engine replacing `step()`, `resume()`,
    * and `deliver()`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function drive (
      Fiber $Fiber,
      int $generation,
      int $bindingId,
      null|Cancellation $Token,
      int $entryDetach,
      int $entryPid,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      null|Throwable $Throwable,
      bool $allowReject,
      bool &$delivered,
      int &$verifiedPid = 0,
      bool &$pooled = false,
      bool $located = false,
      bool $verifiedRunning = false,
   ): bool
   {
      $verifiedPid = 0;
      $pooled = false;
      $throwing = $Throwable !== null;
      $Binding = $this->Bindings[$Fiber] ?? null;
      $currentId = $Binding['id'] ?? 0;

      if ($this->State->generation !== $generation) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         $this->contain($Fiber, $bindingId);

         return false;
      }
      if ($currentId !== $bindingId || $Token?->settled === true) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         if ($currentId === 0 || $currentId === $bindingId) {
            if ($Token !== null) {
               $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            }
            else {
               $this->contain($Fiber, $bindingId);
            }
         }

         return false;
      }
      if ($Fiber->isTerminated()) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         $this->conclude($Fiber, $Token, $generation, $bindingId, $throwing, $reads, $writes, $connecting, $reading, $writing);

         return false;
      }
      if ($this->detect($Fiber, $bindingId, $entryDetach)) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         $this->contain($Fiber, $bindingId);

         return false;
      }
      if ($Fiber->isSuspended() === false || ($located === false && $this->locate($Fiber))) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }

         return false;
      }
      if ($verifiedRunning === false && ($this->State->direct ? $this->State->running : ($this->Running)()) === false) {
         if ($Binding !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Binding = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         if ($throwing && (int) getmypid() !== $entryPid) {
            $this->park($Fiber);

            return true;
         }
         if ($throwing === false) {
            $this->rescue($Fiber, $Token, $generation, $bindingId, $entryDetach);

            return false;
         }
      }

      $value = null;
      $pendingReject = false;
      $handled = false;
      $seated = false;
      $detached = false;
      $Active = $Fiber;
      try {
         try {
            $entered = false;
            unset($Fiber);
            if ($throwing === false && $bindingId === 0 && $currentId === 0) {
               $Binding = null;
               try {
                  $value = $Active->resume();
               }
               catch (Throwable $ResumeThrowable) {
                  $Fiber = $Active;
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  throw $ResumeThrowable;
               }
               $Fiber = $Active;
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            else {
               $value = $this->advance(
                  $Active,
                  $generation,
                  $bindingId,
                  $Token,
                  $entryPid,
                  $entryDetach,
                  $reads,
                  $writes,
                  $connecting,
                  $reading,
                  $writing,
                  $Throwable,
                  $delivered,
                  $entered,
                  $verifiedPid,
                  $pooled,
                  $located,
                  $verifiedRunning,
                  $Binding,
               );
               $Fiber = $Active;
            }
            $detached = $value === Scheduler::DETACH;
         }
         catch (Throwable $Caught) {
            $Fiber = $Active;
            $verifiedPid = 0;
            $pooled = false;
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $handled = true;
            if ($throwing === false) {
               $this->contain($Fiber, $bindingId);
               throw $Caught;
            }
            if ($delivered === false && $entered === false) {
               throw $Caught;
            }
            $this->fail($Caught, $Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);

            return false;
         }

         // @ Settle post-resume / post-throw state
         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if ($this->State->generation !== $generation) {
            $verifiedPid = 0;
            $pooled = false;
            $this->contain($Fiber, $bindingId);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         /** @var bool $tokenSettled */
         $tokenSettled = $Token?->settled === true; // @phpstan-ignore identical.alwaysFalse (advance() resumed user code which may settle $Token)
         if ($currentId !== $bindingId || $tokenSettled) {
            // @ Pooled framework Fiber parked itself after settling its generation:
            //   already evicted, unseated, and pinned in its pool — skip Graveyard burial and reap()
            if ($pooled && $currentId === 0 && $tokenSettled && $this->locate($Fiber) === false) {
               $handled = true;

               return false;
            }
            $verifiedPid = 0;
            $pooled = false;
            if ($currentId === 0 || $currentId === $bindingId) {
               $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            }
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($Fiber->isTerminated()) {
            $verifiedPid = 0;
            $pooled = false;
            $this->conclude($Fiber, $Token, $generation, $bindingId, $throwing, $reads, $writes, $connecting, $reading, $writing);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($detached) {
            $verifiedPid = 0;
            $pooled = false;
            $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            $handled = true;

            return false;
         }
         if ($this->detect($Fiber, $bindingId, $entryDetach) && $this->locate($Fiber) === false) {
            $verifiedPid = 0;
            $pooled = false;
            $this->contain($Fiber, $bindingId);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if (($this->State->direct ? $this->State->running : ($this->Running)()) === false && (int) getmypid() !== $entryPid) {
            $verifiedPid = 0;
            $pooled = false;
            if ($Fiber->isSuspended() && $this->locate($Fiber) === false) {
               $this->park($Fiber);
            }
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return true;
         }

         // @ Fast non-I/O tick re-park
         if (
            is_resource($value) === false
            && ($value instanceof Readiness) === false
            && ($value instanceof Delay) === false
            && get_debug_type($value) !== 'resource (closed)'
         ) {
            $handled = true;
            $requeued = false;
            if ($Fiber->isSuspended() && $this->locate($Fiber) === false) {
               $this->park($Fiber);
               $requeued = true;
            }
            if (is_object($value) || is_array($value)) {
               $verifiedPid = 0;
            }
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return $requeued;
         }

         // @ Explicit I/O wait admission
         $isDelay = $value instanceof Delay;
         $verifiedPid = 0;
         $queueEntryPid = $entryPid;
         $queued = $this->queue(
            $Fiber,
            $value,
            Scheduler::SCHEDULE_READ,
            $bindingId,
            $Token,
            $entryDetach,
            $generation,
            $reads,
            $writes,
            $connecting,
            $reading,
            $writing,
            $queueEntryPid,
         );
         $entryPid = $queueEntryPid;

         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if ($this->State->generation !== $generation) {
            $verifiedPid = 0;
            $this->contain($Fiber, $bindingId);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($currentId !== $bindingId || $Token?->settled === true) { // @phpstan-ignore identical.alwaysFalse
            $verifiedPid = 0;
            if ($currentId === 0 || $currentId === $bindingId) {
               $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
            }
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($Fiber->isTerminated()) { // @phpstan-ignore if.alwaysFalse
            $verifiedPid = 0;
            $this->conclude($Fiber, $Token, $generation, $bindingId, true, $reads, $writes, $connecting, $reading, $writing);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($queued === true) {
            if ($isDelay) {
               // ! Guard after `queue()` returns in case parameter teardown
               //   triggered a cyclic GC fork (`PHP-1`); `Delay` itself is a
               //   final scalar value object with no destructor
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $seated = true;
            }
            else if (is_resource($value)) {
               // ! Guard unconditionally after `queue()` returns in case parameter teardown
               //   triggered a cyclic GC fork (`PHP-1`), and only mark `$seated` when
               //   `$reads`/`$writes` still pins `$value` at refcount >= 2
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $vid = (int) $value;
               $seated = is_resource($value) // @phpstan-ignore function.alreadyNarrowedType (Guard() may close $value)
                  && (($reads[$vid] ?? null) === $value || ($writes[$vid] ?? null) === $value);
            }
            $handled = true;
            if ($seated) {
               $value = null;
            }
            else {
               $verifiedPid = 0;
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $dropMutations = $this->State->mutations;
               if (Fiber::getCurrent() !== null) {
                  $this->shed($value, $Fiber, $bindingId);
               }
               else {
                  try {
                     $value = null;
                  }
                  catch (Throwable $ValueThrowable) { // @phpstan-ignore catch.neverThrown
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                     $this->contain($Fiber, $bindingId);
                     throw $ValueThrowable;
                  }
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
               if (
                  $this->State->generation !== $generation
                  || $this->State->mutations !== $dropMutations
                  || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse (destructor may cancel Token)
               ) {
                  $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
                  if (
                     $this->State->generation !== $generation
                     || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse (destructor may cancel Token)
                     || ($bindingId !== 0 && $currentId === 0)
                     || $this->detect($Fiber, $bindingId, $entryDetach)
                  ) {
                     $this->contain($Fiber, $bindingId);
                  }
               }
            }

            return true;
         }
         $verifiedPid = 0;
         if ($this->detect($Fiber, $bindingId, $entryDetach)) {
            $this->contain($Fiber, $bindingId);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($Fiber->isSuspended() === false || $this->locate($Fiber)) {
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return false;
         }
         if ($queued === null) {
            $this->park($Fiber);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return true;
         }
         if (($this->State->direct ? $this->State->running : ($this->Running)()) === false && (int) getmypid() !== $entryPid) {
            $this->park($Fiber);
            $handled = true;
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);

            return true;
         }

         $pendingReject = true;
         $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, true);
      }
      catch (Throwable $Throwable) {
         $verifiedPid = 0;
         $pooled = false;
         $DropThrowable = null;
         try {
            $this->drop($Fiber, $Token, $generation, $bindingId, $entryDetach, $value, false);
         }
         catch (Throwable $Dtor) {
            $DropThrowable = $Dtor;
         }

         if ($handled === false && $pendingReject === false) {
            if ($detached) {
               $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing, true);
            }
            else {
               $this->rescue($Fiber, $Token, $generation, $bindingId, $entryDetach);
            }
         }
         if ($handled === false) {
            $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
            if (
               $this->State->generation !== $generation
               || $Token?->settled === true
               || ($bindingId !== 0 && $currentId === 0)
               || $this->detect($Fiber, $bindingId, $entryDetach)
            ) {
               $this->contain($Fiber, $bindingId);
            }
         }
         if ($DropThrowable !== null) {
            Guard::discard($DropThrowable, $this->Guard);
         }

         throw $Throwable;
      }

      // @ Rejected explicit I/O wait (runs AFTER `$value = null` released any user object)
      if ($allowReject === false) {
         $this->abort($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);

         return false;
      }

      $Active = $Fiber;
      unset($Fiber);

      return $this->reject(
         $Active,
         $generation,
         $bindingId,
         $Token,
         $entryPid,
         $entryDetach,
         $reads,
         $writes,
         $connecting,
         $reading,
         $writing,
      );
   }

   /**
    * Cold error-path teardown for `drive()`: drops `$Caught` before aborting
    * the generation under `try/finally` fork guards (kept out of `drive()` so
    * OPcache tracing JIT compiles `drive()` and `dispatch()`).
    *
    * @param null|Throwable $Caught
    * @param-out null $Caught
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function fail (
      null|Throwable &$Caught,
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      try {
         $Caught = null;
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $this->abort($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
      }
   }

   /**
    * Release an unseated suspended `$value` safely under fork/containment guards.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function drop (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      int $entryDetach,
      mixed &$value,
      bool $pendingReject,
   ): void
   {
      if (is_object($value) === false && is_array($value) === false && is_resource($value) === false) {
         $value = null;

         return;
      }

      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      try {
         $value = null;
      }
      catch (Throwable $ValueThrowable) { // @phpstan-ignore catch.neverThrown
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $this->contain($Fiber, $bindingId);
         throw $ValueThrowable;
      }
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }

      if ($pendingReject === false) {
         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if (
            $this->State->generation !== $generation
            || $Token?->settled === true
            || ($bindingId !== 0 && $currentId === 0)
            || $this->detect($Fiber, $bindingId, $entryDetach)
         ) {
            $this->contain($Fiber, $bindingId);
         }
      }
   }

   /**
    * Fail one rejected I/O wait inside its suspended Fiber (bounded to depth 1).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function reject (
      Fiber $Fiber,
      int $generation,
      int $bindingId,
      null|Cancellation $Token,
      int $entryPid,
      int $entryDetach,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      $delivered = false;
      // ! Select's exact text: clients match "selector admission".
      //   Construct before guarding: stack-trace capture can trigger a cyclic GC fork (`PHP-1`)
      //   Strip frame `args`/`object` so `zend.exception_ignore_args=0` cannot pin `$Fiber`
      //   inside `$Exception`'s trace and defer `finally` unwinds.
      $Exception = new RuntimeException('Fiber I/O resource failed selector admission.');
      /** @var null|ReflectionProperty $Trace */
      static $Trace = null;
      $Trace ??= new ReflectionProperty(Exception::class, 'trace');
      /** @var array<int,array<string,mixed>> $frames */
      $frames = $Trace->getValue($Exception);
      $stripped = false;
      foreach ($frames as $index => $frame) {
         if (isSet($frame['args']) || isSet($frame['object'])) {
            unset($frames[$index]['args'], $frames[$index]['object']);
            $stripped = true;
         }
      }
      if ($stripped) {
         $Trace->setValue($Exception, $frames);
      }
      unset($frames, $frame);
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }

      $Active = $Fiber;
      unset($Fiber);

      return $this->drive(
         $Active,
         $generation,
         $bindingId,
         $Token,
         $entryDetach,
         $entryPid,
         $reads,
         $writes,
         $connecting,
         $reading,
         $writing,
         $Exception,
         false,
         $delivered,
      );
   }

   /**
    * Resume or throw into one Fiber within its optional execution-segment binding.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    * @param null|array{Enter:Closure,Leave:Closure,Token:null|Cancellation,id:int,Context?:object,Parked?:object} $Preloaded
    * @param-out null $Preloaded
    */
   private function advance (
      Fiber $Fiber,
      int $expectedGeneration,
      int $expectedBinding,
      null|Cancellation $ExpectedToken,
      int $entryPid,
      int $entryDetach,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      null|Throwable $Throwable,
      bool &$delivered,
      bool &$entered,
      int &$verifiedPid = 0,
      bool &$pooled = false,
      bool $located = false,
      bool $verifiedRunning = false,
      null|array &$Preloaded = null,
   ): mixed
   {
      if ($entryPid === 0 || $this->State->pid !== $entryPid || pcntl_async_signals()) {
         if ($Preloaded !== null) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Preloaded = null;
            if ($dropGc) {
               gc_enable();
            }
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $located = false;
         $verifiedRunning = false;
      }
      $currentId = 0;
      $Enter = null;
      $Leave = null;
      $Context = null;
      $Parked = null;
      $Binding = $Preloaded ?? ($this->Bindings[$Fiber] ?? null);
      if ($Binding !== null) {
         $dropGc = gc_enabled();
         try {
            if ($dropGc) {
               gc_disable();
            }
            $Preloaded = null;
            $currentId = $Binding['id'];
            $Enter = $Binding['Enter'];
            $Leave = $Binding['Leave'];
            $Context = $Binding['Context'] ?? null;
            $Parked = $Binding['Parked'] ?? null;
            $Binding = null;
            if ($dropGc) {
               $dropGc = false;
               gc_enable();
            }
         }
         catch (Throwable $DropThrowable) { // @phpstan-ignore catch.neverThrown
            if ($dropGc) {
               gc_enable();
            }

            throw $DropThrowable;
         }
      }
      else {
         $Preloaded = null;
      }

      if (
         $this->State->generation !== $expectedGeneration
         || $ExpectedToken?->settled === true
         || $currentId !== $expectedBinding
         || ($expectedBinding === 0 && $this->detect($Fiber, 0, $entryDetach))
      ) {
         $Enter = null;
         $Leave = null;
         $Context = null;
         $Parked = null;
         if ($currentId === 0 || $currentId === $expectedBinding) {
            $this->dispose($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
         }

         return Scheduler::DETACH;
      }
      if ($Fiber->isSuspended() === false || ($located === false && $this->locate($Fiber))) {
         $Enter = null;
         $Leave = null;
         $Context = null;
         $Parked = null;

         return null;
      }
      if ($verifiedRunning === false && ($this->State->direct ? $this->State->running : ($this->Running)()) === false && (int) getmypid() !== $entryPid) {
         $Enter = null;
         $Leave = null;
         $Context = null;
         $Parked = null;

         return null;
      }

      if ($currentId === 0) {
         $Active = $Fiber;
         unset($Fiber);
         try {
            if ($Throwable === null) {
               $result = $Active->resume();
            }
            else {
               $delivered = true;
               $result = $Active->throw($Throwable);
            }
         }
         catch (Throwable $Caught) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            throw $Caught;
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }

         return $result;
      }

      // ? Inside a nested Fiber, delegate to the `try/finally` path so dead-Fiber
      //   unwind (`FiberExit`) still runs `$Leave()`, `$Enter`/`$Leave` teardown,
      //   and `abort()`. On the main stack (`Fiber::getCurrent() === null`),
      //   `FiberExit` is impossible, so the straight-line `try/catch` path avoids
      //   `FAST_CALL`/`FAST_RET` opcodes that blacklist OPcache tracing JIT.
      if (Fiber::getCurrent() !== null) {
         $Enter = null;
         $Leave = null;
         $Context = null;
         $Parked = null;
         $Active = $Fiber;
         unset($Fiber);

         return $this->execute(
            $Active,
            $expectedGeneration,
            $expectedBinding,
            $ExpectedToken,
            $entryDetach,
            $reads,
            $writes,
            $connecting,
            $reading,
            $writing,
            $Throwable,
            $delivered,
            $entered,
         );
      }

      // @ Framework-pure attached context (`attach()`): worker-shared static
      //   `$Enter`/`$Leave` run pure property swaps (zero user code / zero
      //   fork possibility), eliminating 3-4 `getmypid()` syscalls per resume.
      if ($Context !== null) {
         /** @var Closure(object):void $Enter */
         /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void $Leave */
         $this->active[$expectedBinding] = true;
         $failed = false;
         $Main = null;
         $result = null;
         $parkPopped = 0;
         $asyncAfterResume = false;
         $Active = $Fiber;
         try {
            $entered = true;
            $Enter($Context);
            unset($Fiber);
            if ($Throwable === null) {
               $result = $Active->resume();
            }
            else {
               $delivered = true;
               $result = $Active->throw($Throwable);
            }
            $Fiber = $Active;
            // ! Snapshot pool-pop counter and async-signal state immediately
            //   upon resume, BEFORE `$Leave()` or `$Context = null` destructors
            //   can pop/trim `$Fiber` or toggle async signals.
            if ($Parked instanceof stdClass && $result === $Parked) {
               $parkPopped = $Parked->popped ?? 0;
               $asyncAfterResume = pcntl_async_signals();
            }
         }
         catch (Throwable $Caught) {
            $Fiber = $Active;
            $failed = true;
            $Main = $Caught;
         }

         try {
            $verifiedPid = (int) getmypid();
            if ($this->State->open && $this->State->pid !== $verifiedPid) {
               $this->guard();
               $verifiedPid = (int) getmypid();
            }
         }
         catch (Throwable $SignalError) {
            try {
               $Leave($Context, $Fiber, $ExpectedToken);
            }
            catch (Throwable $LeaveDuringSignal) {
               Guard::discard($LeaveDuringSignal, $this->Guard);
            }
            unset($this->active[$expectedBinding]);
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $Enter = null;
            $Leave = null;
            $Parked = null;
            if ($Main !== null) {
               Guard::discard($Main, $this->Guard);
               $Main = null;
            }
            try {
               $Context = null;
            }
            catch (Throwable $DropContext) { // @phpstan-ignore catch.neverThrown
               Guard::discard($DropContext, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if ($result !== null) {
               try {
                  $result = null;
               }
               catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($DropResult, $this->Guard);
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            try {
               $this->abort($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
            }
            catch (Throwable $AbortError) {
               Guard::discard($AbortError, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $verifiedPid = 0;

            throw $SignalError;
         }
         $LeaveError = null;
         try {
            $Leave($Context, $Fiber, $ExpectedToken);
         }
         catch (Throwable $Caught) {
            $failed = true;
            $LeaveError = $Caught;
         }
         unset($this->active[$expectedBinding]);
         // ! Post-$Leave() fork guard: Response::unbind() may drop user objects
         //   (e.g. RouteMiddlewares/RouteParams/WPI slots) whose destructors fork (`PHP-1`).
         $verifiedPid = (int) getmypid();
         if ($this->State->open && $this->State->pid !== $verifiedPid) {
            $this->guard();
            $verifiedPid = (int) getmypid();
         }
         // ! Worker-shared static closures: refcount >= 2, no destructors possible
         $Enter = null;
         $Leave = null;

         if (
            $failed === false
            && pcntl_async_signals() === false
            && ($this->Bindings[$Fiber]['id'] ?? 0) === $expectedBinding
         ) {
            $dropGc = gc_enabled();
            if ($dropGc) {
               gc_disable();
            }
            $Context = null;
            $Parked = null;
            if ($dropGc) {
               gc_enable();
            }

            return $result;
         }

         $isPooled = $failed === false && $Parked !== null && $result === $Parked && $asyncAfterResume === false && pcntl_async_signals() === false;
         /** @var null|Throwable $DtorFirst */
         $DtorFirst = null;
         try {
            // ! Last reference to completed `$Context` drops here (user attributes/destructors may run)
            $Context = null;
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            if ($failed === false) {
               $DtorFirst = $Dtor;
            }
            else {
               Guard::discard($Dtor, $this->Guard);
            }
            $failed = true;
         }
         if (
            $isPooled
            && (
               $Parked instanceof stdClass === false
               || ($Parked->popped ?? 0) !== $parkPopped
               || pcntl_async_signals() // @phpstan-ignore booleanOr.rightAlwaysFalse ($Context destructor may enable async signals)
            )
         ) {
            $isPooled = false;
         }
         $Parked = null;
         if ($isPooled) {
            $result = null;
         }
         $verifiedPid = (int) getmypid();
         if ($this->State->open && $this->State->pid !== $verifiedPid) {
            $isPooled = false;
            $this->guard();
            $verifiedPid = (int) getmypid();
         }
         if ($failed) {
            $verifiedPid = 0;
            $this->abort($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
         }
         if ($LeaveError !== null) {
            if ($result !== null) {
               try {
                  $result = null;
               }
               catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($DropResult, $this->Guard);
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($Main !== null) {
               $this->chain($Main, $LeaveError);
            }

            throw $LeaveError;
         }
         if ($Main !== null) {
            throw $Main;
         }
         if ($DtorFirst !== null) {
            if ($result !== null) {
               try {
                  $result = null;
               }
               catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($DropResult, $this->Guard);
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }

            throw $DtorFirst;
         }
         if ($isPooled) {
            $pooled = true;

            return Scheduler::DETACH;
         }

         return $result;
      }

      /** @var Closure():void $Enter */
      /** @var Closure():void $Leave */

      $this->active[$expectedBinding] = true;
      $failed = false;
      $Main = null;
      $result = null;
      try {
         $enterMutations = $this->State->mutations;
         $entered = true;
         $Enter();
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }

         if ($this->State->mutations === $enterMutations) {
            if (
               $ExpectedToken?->settled === true // @phpstan-ignore identical.alwaysFalse
               || $Fiber->isSuspended() === false
            ) {
               $result = Scheduler::DETACH;
            }
            else if ($Throwable === null) {
               $Active = $Fiber;
               unset($Fiber);
               try {
                  $result = $Active->resume();
               }
               catch (Throwable $Caught) {
                  $Fiber = $Active;
                  unset($Active);

                  throw $Caught;
               }
               $Fiber = $Active;
               unset($Active);
            }
            else {
               $delivered = true;
               $Active = $Fiber;
               unset($Fiber);
               try {
                  $result = $Active->throw($Throwable);
               }
               catch (Throwable $Caught) {
                  $Fiber = $Active;
                  unset($Active);

                  throw $Caught;
               }
               $Fiber = $Active;
               unset($Active);
            }
         }
         else if ($Fiber->isSuspended() && $this->locate($Fiber)) {
            $result = null;
         }
         else if (
            $this->State->generation !== $expectedGeneration
            || $ExpectedToken?->settled === true // @phpstan-ignore identical.alwaysFalse
            || ($this->Bindings[$Fiber]['id'] ?? 0) !== $expectedBinding
            || $this->detect($Fiber, $expectedBinding, $entryDetach)
            || $Fiber->isSuspended() === false
         ) {
            $result = Scheduler::DETACH;
         }
         else if ($Throwable === null) {
            $Active = $Fiber;
            unset($Fiber);
            try {
               $result = $Active->resume();
            }
            catch (Throwable $Caught) {
               $Fiber = $Active;
               unset($Active);

               throw $Caught;
            }
            $Fiber = $Active;
            unset($Active);
         }
         else {
            $delivered = true;
            $Active = $Fiber;
            unset($Fiber);
            try {
               $result = $Active->throw($Throwable);
            }
            catch (Throwable $Caught) {
               $Fiber = $Active;
               unset($Active);

               throw $Caught;
            }
            $Fiber = $Active;
            unset($Active);
         }
      }
      catch (Throwable $Caught) {
         $failed = true;
         $Main = $Caught;
      }

      try {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
      catch (Throwable $SignalError) {
         try {
            $Leave();
         }
         catch (Throwable $LeaveDuringSignal) {
            Guard::discard($LeaveDuringSignal, $this->Guard);
         }
         unset($this->active[$expectedBinding]);
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($Main !== null) {
            Guard::discard($Main, $this->Guard);
            $Main = null;
         }
         try {
            $Enter = null;
         }
         catch (Throwable $DropEnter) { // @phpstan-ignore catch.neverThrown
            Guard::discard($DropEnter, $this->Guard);
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         try {
            $Leave = null;
         }
         catch (Throwable $DropLeave) { // @phpstan-ignore catch.neverThrown
            Guard::discard($DropLeave, $this->Guard);
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($result !== null) {
            try {
               $result = null;
            }
            catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
               Guard::discard($DropResult, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         try {
            $this->abort($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
         }
         catch (Throwable $AbortError) {
            Guard::discard($AbortError, $this->Guard);
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }

         throw $SignalError;
      }
      $LeaveError = null;
      try {
         $Leave();
      }
      catch (Throwable $Caught) {
         $failed = true;
         $LeaveError = $Caught;
      }
      unset($this->active[$expectedBinding]);
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      if (
         $failed === false
         && pcntl_async_signals() === false
         && ($this->Bindings[$Fiber]['id'] ?? 0) === $expectedBinding
      ) {
         // ! Both closures remain pinned in `$this->Bindings[$Fiber]` (`refcount >= 2`):
         //   dropping local aliases under `gc_disable()` cannot invoke destructors or
         //   trigger synchronous cyclic GC (`PHP-1`), skipping 2 `getmypid()` syscalls.
         $dropGc = gc_enabled();
         if ($dropGc) {
            gc_disable();
         }
         $Enter = null;
         $Leave = null;
         if ($dropGc) {
            gc_enable();
         }

         return $result;
      }

      /** @var null|Throwable $DtorFirst */
      $DtorFirst = null;
      try {
         $Enter = null;
      }
      catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
         if ($failed === false && $DtorFirst === null) {
            $DtorFirst = $Dtor;
         }
         else {
            Guard::discard($Dtor, $this->Guard);
         }
         $failed = true;
      }
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      try {
         $Leave = null;
      }
      catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
         if ($failed === false && $DtorFirst === null) {
            $DtorFirst = $Dtor;
         }
         else {
            Guard::discard($Dtor, $this->Guard);
         }
         $failed = true;
      }
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      if ($failed) {
         $this->abort($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
      }
      if ($LeaveError !== null) {
         if ($result !== null) {
            try {
               $result = null;
            }
            catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
               Guard::discard($DropResult, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         if ($Main !== null) {
            $this->chain($Main, $LeaveError);
         }

         throw $LeaveError;
      }
      if ($Main !== null) {
         throw $Main;
      }
      if ($DtorFirst !== null) {
         if ($result !== null) {
            try {
               $result = null;
            }
            catch (Throwable $DropResult) { // @phpstan-ignore catch.neverThrown
               Guard::discard($DropResult, $this->Guard);
            }
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }

         throw $DtorFirst;
      }

      return $result;
   }

   /**
    * Chain `$Leave` onto `$Main` as `$previous` (matching `execute()`'s `finally`
    * throw semantics) without placing `try/finally` inside main-stack `advance()`.
    */
   private function chain (Throwable $Main, Throwable $Leave): never
   {
      try {
         throw $Main; // @phpstan-ignore finally.exitPoint
      }
      finally {
         throw $Leave; // @phpstan-ignore finally.exitPoint
      }
   }

   /**
    * Drop a non-seated suspended value inside an enclosing Fiber so a `FiberExit`
    * unwind from its destructor still runs fork guards and `contain()`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param-out null $value
    */
   private function shed (mixed &$value, Fiber $Fiber, int $bindingId): void
   {
      $completed = false;
      try {
         $value = null;
         $completed = true;
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($completed === false) { // @phpstan-ignore identical.alwaysFalse (destructor may throw or unwind via FiberExit)
            $this->contain($Fiber, $bindingId);
         }
      }
   }

   /**
    * Nested-Fiber fallback for bound `advance()`, preserving `try/finally`
    * teardown when an enclosing Fiber unwinds via `FiberExit`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function execute (
      Fiber $Fiber,
      int $expectedGeneration,
      int $expectedBinding,
      null|Cancellation $ExpectedToken,
      int $entryDetach,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      null|Throwable $Throwable,
      bool &$delivered,
      bool &$entered,
   ): mixed
   {
      $Enter = null;
      $Leave = null;
      $Context = null;
      $Parked = null;
      $dropGc = gc_enabled();
      try {
         if ($dropGc) {
            gc_disable();
         }
         $Binding = $this->Bindings[$Fiber] ?? null;
         if ($Binding !== null) {
            $Enter = $Binding['Enter'];
            $Leave = $Binding['Leave'];
            $Context = $Binding['Context'] ?? null;
            $Parked = $Binding['Parked'] ?? null;
            $Binding = null;
         }
         if ($dropGc) {
            $dropGc = false;
            gc_enable();
         }
      }
      catch (Throwable $DropThrowable) { // @phpstan-ignore catch.neverThrown
         if ($dropGc) {
            gc_enable();
         }

         throw $DropThrowable;
      }
      if ($Enter === null) {
         return Scheduler::DETACH;
      }
      /** @var Closure $Leave */

      $this->active[$expectedBinding] = true;
      $failed = false;
      try {
         $enterMutations = $this->State->mutations;
         $entered = true;
         if ($Context !== null) {
            $Enter($Context);
         }
         else {
            $Enter();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }

         if ($this->State->mutations === $enterMutations) {
            if (
               $ExpectedToken?->settled === true // @phpstan-ignore identical.alwaysFalse
               || $Fiber->isSuspended() === false
            ) {
               return Scheduler::DETACH;
            }
            $Active = $Fiber;
            unset($Fiber);
            try {
               if ($Throwable === null) {
                  $res = $Active->resume();
               }
               else {
                  $delivered = true;
                  $res = $Active->throw($Throwable);
               }
            }
            catch (Throwable $Caught) {
               $Fiber = $Active;
               unset($Active);

               throw $Caught;
            }
            $Fiber = $Active;
            unset($Active);

            return ($Parked !== null && $res === $Parked) ? Scheduler::DETACH : $res;
         }

         if ($Fiber->isSuspended() && $this->locate($Fiber)) {
            return null;
         }
         if (
            $this->State->generation !== $expectedGeneration
            || $ExpectedToken?->settled === true // @phpstan-ignore identical.alwaysFalse
            || ($this->Bindings[$Fiber]['id'] ?? 0) !== $expectedBinding
            || $this->detect($Fiber, $expectedBinding, $entryDetach)
            || $Fiber->isSuspended() === false
         ) {
            return Scheduler::DETACH;
         }

         $Active = $Fiber;
         unset($Fiber);
         try {
            if ($Throwable === null) {
               $res = $Active->resume();
            }
            else {
               $delivered = true;
               $res = $Active->throw($Throwable);
            }
         }
         catch (Throwable $Caught) {
            $Fiber = $Active;
            unset($Active);

            throw $Caught;
         }
         $Fiber = $Active;
         unset($Active);

         return ($Parked !== null && $res === $Parked) ? Scheduler::DETACH : $res;
      }
      catch (Throwable $Caught) {
         $failed = true;
         throw $Caught;
      }
      finally {
         $GuardError = null;
         try {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         catch (Throwable $Caught) {
            $failed = true;
            $GuardError = $Caught;
         }
         /** @var null|Throwable $DtorFirst */
         $DtorFirst = null;
         try {
            if ($Context !== null) {
               $Leave($Context, $Fiber, $ExpectedToken);
            }
            else {
               $Leave();
            }
            if ($GuardError !== null) {
               $PendingGuard = $GuardError;
               $GuardError = null;

               throw $PendingGuard;
            }
         }
         catch (Throwable $Caught) {
            $failed = true;
            throw $Caught;
         }
         finally {
            unset($this->active[$expectedBinding]);
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if (
               $failed === false
               && pcntl_async_signals() === false
               && ($this->Bindings[$Fiber]['id'] ?? 0) === $expectedBinding
            ) {
               $dropGc = gc_enabled();
               if ($dropGc) {
                  gc_disable();
               }
               $Enter = null;
               $Leave = null;
               $Context = null;
               $Parked = null;
               if ($dropGc) {
                  gc_enable();
               }
            }
            else {
               $Parked = null;
               try {
                  if ($GuardError !== null) {
                     Guard::discard($GuardError, $this->Guard);
                  }
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  try {
                     $Enter = null;
                  }
                  catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                     if ($failed === false && $DtorFirst === null) {
                        $DtorFirst = $Dtor;
                     }
                     else {
                        Guard::discard($Dtor, $this->Guard);
                     }
                     $failed = true;
                  }
                  finally {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }
                     try {
                        $Leave = null;
                     }
                     catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                        if ($failed === false && $DtorFirst === null) {
                           $DtorFirst = $Dtor;
                        }
                        else {
                           Guard::discard($Dtor, $this->Guard);
                        }
                        $failed = true;
                     }
                     finally {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                        try {
                           $Context = null;
                        }
                        catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                           if ($failed === false && $DtorFirst === null) {
                              $DtorFirst = $Dtor;
                           }
                           else {
                              Guard::discard($Dtor, $this->Guard);
                           }
                           $failed = true;
                        }
                        finally {
                           if ($this->State->open && $this->State->pid !== getmypid()) {
                              $this->guard();
                           }
                           if ($failed) {
                              $this->abort($Fiber, $ExpectedToken, $expectedGeneration, $expectedBinding, $reads, $writes, $connecting, $reading, $writing);
                           }
                        }
                     }
                  }
               }
               if ($DtorFirst !== null) {
                  throw $DtorFirst;
               }
            }
         }
      }
   }

   /**
    * Queue a Fiber by explicit stream readiness, surfacing OpenSSL `SSL_pending()`
    * on crypto reads via `Probe::surface()` and parking always-ready files on ticks.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    *
    * @return null|bool `null` for tick-compatible values/regular files, `true` admitted, `false` rejected.
    */
   private function queue (
      Fiber $Fiber,
      mixed $value,
      int $flag,
      int $bindingId,
      null|Cancellation $Token,
      int $detachEpoch,
      int $generation,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      int &$entryPid = 0,
   ): null|bool
   {
      // ? A timer wait: no descriptor, one monotonic one-shot
      if ($value instanceof Delay) {
         $hadAsync = pcntl_async_signals();
         $checkFork = $hadAsync;
         if ($this->State->open) {
            $pid = (int) getmypid();
            if ($entryPid === 0) {
               $entryPid = $pid;
            }
            if ($this->State->pid !== $pid) {
               $checkFork = true;
               $this->guard();
            }
         }
         else if ($hadAsync && $entryPid === 0) {
            $entryPid = (int) getmypid();
         }

         for ($attempt = 0; $attempt < 8; $attempt++) {
            $wasAsync = pcntl_async_signals();
            if ($wasAsync) {
               $checkFork = true;
            }
            $async = false;
            $gc = false;
            $forked = false;
            $seated = false;
            try {
               if ($wasAsync) {
                  Guard::mask($async);
               }
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }

               if ($checkFork && $this->State->open && $this->State->pid !== getmypid()) {
                  $forked = true;
               }
               else if (
                  $this->State->generation === $generation
                  && $Fiber->isSuspended()
                  && $Token?->settled !== true
                  && ($this->Bindings[$Fiber]['id'] ?? 0) === $bindingId
                  && $this->detect($Fiber, $bindingId, $detachEpoch) === false
                  && (
                     ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]))
                     || $this->locate($Fiber) === false
                  )
               ) {
                  $seated = $this->sleep($Fiber, $value, $generation, $bindingId, $detachEpoch);
               }

               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
               if ($async) {
                  $async = false;
                  Guard::sync(true, true, $this->Guard);
               }
               else if ($forked) {
                  $this->guard();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }
               if ($async) {
                  $async = false;
                  Guard::sync(true, true, $this->Guard);
               }
               else if ($forked) {
                  $this->guard();
               }

               throw $Throwable;
            }

            if ($forked) {
               continue;
            }

            return $seated;
         }

         return false;
      }

      $deadline = 0.0;
      $readiness = $value instanceof Readiness;
      if ($readiness) {
         if ($value::class !== Readiness::class) {
            $entryPid = (int) getmypid();
         }
         /** @var Readiness $Readiness */
         $Readiness = $value;
         $flag = $Readiness->flag;
         $deadline = $Readiness->deadline;
         $value = $Readiness->socket;
      }

      if (is_resource($value) === false) {
         return $readiness || get_debug_type($value) === 'resource (closed)'
            ? false
            : null;
      }
      if ($flag !== Scheduler::SCHEDULE_READ && $flag !== Scheduler::SCHEDULE_WRITE) {
         return false;
      }

      $Socket = $value;
      $id = (int) $Socket;
      $oid = spl_object_id($Fiber);
      $write = $flag === Scheduler::SCHEDULE_WRITE;
      $event = $write ? Events::EVENT_WRITE : Events::EVENT_READ;

      $mutationsBefore = $this->State->mutations;
      $admitted = false;
      $matched = null;
      $seatIndex = 0;

      // ! Run initial staleness checks, $bucket scan, locate(), and pure-C $Confirm +
      //   seating atomically under narrow async-signal mask + gc_disable() so neither
      //   cyclic GC nor a throwing async signal can tear Fiber/table state (R29-H1, R29-H2, R30-H2)
      $wasAsync = pcntl_async_signals();
      $async = false;
      $gc = false;
      $earlyReject = false;
      try {
         if ($wasAsync) {
            Guard::mask($async);
         }
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }

         if (
            $this->State->generation !== $generation
            || $Fiber->isSuspended() === false
            || $Token?->settled === true
            || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
            || $this->detect($Fiber, $bindingId, $detachEpoch)
         ) {
            $earlyReject = true;
         }
         else {
            $bucket = $write ? ($this->awaitingWrites[$id] ?? []) : ($this->awaitingReads[$id] ?? []);
            foreach ($bucket as $existingSeat => $Queued) {
               if ($Queued === $Fiber) {
                  $matched = $existingSeat;
                  break;
               }
            }
            unset($bucket, $Queued);
            if ($matched === null && $this->locate($Fiber)) {
               $earlyReject = true;
            }
            else {
               if ($this->Confirm !== null && $wasAsync === false && $this->State->open) {
                  $oppositeSet = $write ? isSet($reads[$id]) : isSet($writes[$id]);
                  $admitted = ($this->Confirm)($id, $event, $entryPid, $oppositeSet);
               }

               if ($admitted) {
                  $seatIndex = $this->seat(
                     $Fiber,
                     $Socket,
                     $id,
                     $oid,
                     $write,
                     $deadline,
                     $matched,
                     $reads,
                     $writes,
                  );
               }
            }
         }
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($async) {
            $async = false;
            Guard::sync(true, true, $this->Guard);
         }
      }
      catch (Throwable $Throwable) {
         if ($gc) {
            gc_enable();
         }
         if ($async) {
            $async = false;
            Guard::sync(true, true, $this->Guard);
         }

         throw $Throwable;
      }
      if ($earlyReject) {
         return false;
      }

      if ($admitted === false) {
         if (Fiber::getCurrent() !== null) {
            $admittedResult = $this->admit(
               $Fiber,
               $Socket,
               $id,
               $oid,
               $write,
               $event,
               $deadline,
               $bindingId,
               $Token,
               $detachEpoch,
               $generation,
               $entryPid,
               $mutationsBefore,
               $matched,
               $seatIndex,
               $reads,
               $writes,
            );
            if ($admittedResult !== true) {
               return $admittedResult;
            }
         }
         else {
            $admitPass = 0;
            $needCleanup = false;
            $seated = false;
            try {
               while (true) {
                  $passMutations = $this->State->mutations;
                  $unsupported = false;
                  $needCleanup = true;
                  try {
                     $ok = ($this->Admit)($Socket, $event, $unsupported, $entryPid);
                  }
                  catch (Throwable $AdmitThrowable) {
                     if ($this->State->open && $this->State->pid !== getmypid()) {
                        $this->guard();
                     }

                     throw $AdmitThrowable;
                  }
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }

                  if ($ok === false) {
                     if ($admitPass === 0) {
                        $needCleanup = false;
                     }
                     if (
                        $this->State->generation !== $generation
                        || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                        || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                        || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                        || $this->detect($Fiber, $bindingId, $detachEpoch)
                     ) {
                        if ($needCleanup) {
                           $this->reclaim($id, $reads, $writes);
                        }

                        return false;
                     }

                     if ($unsupported === false) {
                        if ($needCleanup) {
                           $this->reclaim($id, $reads, $writes);
                        }

                        return false;
                     }

                     $alwaysReady = Probe::classify($Socket);
                     if (
                        $this->State->generation !== $generation
                        || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                        || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                        || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                        || $this->locate($Fiber)
                        || $this->detect($Fiber, $bindingId, $detachEpoch)
                     ) {
                        if ($needCleanup) {
                           $this->reclaim($id, $reads, $writes);
                        }

                        return false;
                     }
                     if ($needCleanup) {
                        $this->reclaim($id, $reads, $writes);
                     }

                     return $alwaysReady ? null : false;
                  }

                  $retry = false;
                  $reject = false;
                  // ! Run post-Admit staleness checks, $bucket re-scan, locate(), and seating
                  //   atomically under narrow async-signal mask + gc_disable() (closes R29-H1, R29-H3, R30-H2)
                  $asyncPost = false;
                  $gc = false;
                  try {
                     if (pcntl_async_signals()) {
                        Guard::mask($asyncPost);
                     }
                     $gc = gc_enabled();
                     if ($gc) {
                        gc_disable();
                     }

                     if ($this->Confirm !== null && $this->State->open === false) {
                        $needCleanup = false;
                        $reject = true;
                     }
                     else if (
                        $this->State->generation !== $generation
                        || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                        || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                        || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                        || $this->detect($Fiber, $bindingId, $detachEpoch)
                     ) {
                        $reject = true;
                     }
                     else if ($this->State->mutations !== $passMutations) {
                        if (++$admitPass >= 8) {
                           $reject = true;
                        }
                        else {
                           $retry = true;
                        }
                     }
                     else {
                        if ($this->State->mutations !== $mutationsBefore) {
                           $bucket = $write ? ($this->awaitingWrites[$id] ?? []) : ($this->awaitingReads[$id] ?? []);
                           $matched = null;
                           foreach ($bucket as $existingSeat => $Queued) {
                              if ($Queued === $Fiber) {
                                 $matched = $existingSeat;
                                 break;
                              }
                           }
                           unset($bucket, $Queued);
                           if ($matched === null && $this->locate($Fiber)) {
                              $reject = true;
                           }
                        }

                        if ($reject === false) {
                           $seatIndex = $this->seat(
                              $Fiber,
                              $Socket,
                              $id,
                              $oid,
                              $write,
                              $deadline,
                              $matched,
                              $reads,
                              $writes,
                           );
                           $needCleanup = false;
                           $seated = true;
                        }
                     }

                     // ? Run fail-closed Dirty + Drop while $asyncPost is still masked so no
                     //   unmask/remask gap can orphan an admitted Kernel watcher (R31-H3)
                     if ($reject && $needCleanup) {
                        ($this->Dirty)($id);
                        $this->State->mutations++;
                     }
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     if ($reject && $needCleanup) {
                        $needCleanup = false;
                        if ($this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
                           ($this->Drop)($id);
                        }
                     }
                  }
                  catch (Throwable $PostThrowable) {
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     if ($asyncPost) {
                        $asyncPost = false;
                        Guard::sync(true, true, $this->Guard);
                     }

                     throw $PostThrowable;
                  }
                  if ($asyncPost) {
                     Guard::sync($asyncPost, true, $this->Guard);
                  }

                  if ($reject) {
                     return false;
                  }
                  if ($seated) {
                     break;
                  }
                  if ($retry) {
                     continue;
                  }
               }
            }
            catch (Throwable $QueueThrowable) {
               if ($needCleanup) {
                  $this->reclaim($id, $reads, $writes);
               }

               throw $QueueThrowable;
            }
         }
      }

      $rolledBack = false;
      $unread = 0;
      if ($write === false && is_resource($Socket)) {
         $meta = null;
         try {
            $meta = @stream_get_meta_data($Socket);
            if (isSet($meta['crypto'])) {
               // ? TLS: surface bytes decrypted inside OpenSSL (`SSL_pending()`, `.docs/PHP/BUGS.md` `PHP-2`)
               Probe::surface($Socket);
            }
         }
         catch (Throwable $Throwable) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            if (($this->awaitingReads[$id][$seatIndex] ?? null) === $Fiber) {
               $this->retract($Fiber, $id, Scheduler::SCHEDULE_READ, $seatIndex, $reads, $writes, $connecting, $reading, $writing);
            }

            throw $Throwable;
         }

         $crypto = isSet($meta['crypto']);
         if ($crypto || $meta['stream_type'] === 'user-space') {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $stillSeated = ($this->awaitingReads[$id][$seatIndex] ?? null) === $Fiber;
            if (
               $stillSeated === false
               || $this->State->generation !== $generation
               || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
               || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
               || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
               || $this->detect($Fiber, $bindingId, $detachEpoch)
            ) {
               if ($stillSeated) {
                  $this->retract($Fiber, $id, Scheduler::SCHEDULE_READ, $seatIndex, $reads, $writes, $connecting, $reading, $writing);
               }
               $rolledBack = true;
            }
            else if ($crypto && is_resource($Socket)) {
               // ! Re-read after Probe::surface(): pre-surface metadata was stale for OpenSSL
               $meta = @stream_get_meta_data($Socket);
            }
         }

         if ($rolledBack === false && is_resource($Socket)) {
            $unread = $meta['unread_bytes'];
         }
      }

      if ($rolledBack) {
         return false;
      }

      // ? Bytes already buffered in PHP (default read buffer, user-space wrapper,
      //   or OpenSSL plaintext surfaced above) are invisible to edge-triggered epoll:
      //   retract the I/O seat and resume on the tick queue, bounding non-consuming spins.
      if ($unread > 0) {
         // ! A chunked read refills PHP's buffer to the same level, so a
         //   resume consumed bytes when the position moved OR unread dropped
         $position = @ftell($Socket);
         $prev = $this->UnreadSpins[$Fiber] ?? null;
         $streak = (
            $prev !== null
            && $prev[0] === $id
            && $unread >= $prev[1]
            && $position === $prev[3]
         )
            ? $prev[2] + 1
            : 1;
         if ($streak <= self::UNREAD_SPIN_LIMIT) {
            $this->UnreadSpins ??= new WeakMap;
            $this->UnreadSpins[$Fiber] = [$id, $unread, $streak, $position];
            $this->retract($Fiber, $id, Scheduler::SCHEDULE_READ, $seatIndex, $reads, $writes, $connecting, $reading, $writing);

            return null;
         }

         unset($this->UnreadSpins[$Fiber]);
         $this->warn($id, $unread);
      }
      else if ($this->UnreadSpins !== null && isSet($this->UnreadSpins[$Fiber])) {
         unset($this->UnreadSpins[$Fiber]);
      }

      return true;
   }

   /**
    * Log, once per worker process, when a Fiber re-awaited unread stream bytes
    * past `UNREAD_SPIN_LIMIT` without consuming them.
    */
   private function warn (int $id, int $unread): void
   {
      $process = (int) getmypid();
      if ($this->spinWarned === $process) {
         return;
      }
      $this->spinWarned = $process;

      try {
         $Logger = new Logger(channel: 'WPI.Events.Fibers', global: true);
         $Logger->log(
            warning: "@\\;Fiber re-awaited stream #{$id} with {$unread} unread buffered bytes without consuming them; parking on I/O readiness (logged once per worker).@\\;"
         );
      }
      catch (Throwable $Throwable) {
         Guard::discard($Throwable, $this->Guard);
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Cold-path admission for descriptors not yet watched in the kernel context
    * (extracted from `queue()` so the confirmed hot path stays free of
    * `try/finally` opcodes for OPcache tracing JIT).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param resource $Socket
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   private function admit (
      Fiber $Fiber,
      mixed $Socket,
      int $id,
      int $oid,
      bool $write,
      int $event,
      float $deadline,
      int $bindingId,
      null|Cancellation $Token,
      int $detachEpoch,
      int $generation,
      int $entryPid,
      int $mutationsBefore,
      null|int &$matched,
      int &$seatIndex,
      array &$reads,
      array &$writes,
   ): null|bool
   {
      $admitPass = 0;
      $needCleanup = false;
      $seated = false;
      try {
         while (true) {
            $passMutations = $this->State->mutations;
            $unsupported = false;
            $needCleanup = true;
            try {
               $ok = ($this->Admit)($Socket, $event, $unsupported, $entryPid);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }

            if ($ok === false) {
               if ($admitPass === 0) {
                  $needCleanup = false;
               }
               if (
                  $this->State->generation !== $generation
                  || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                  || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                  || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                  || $this->detect($Fiber, $bindingId, $detachEpoch)
               ) {
                  return false;
               }

               if ($unsupported === false) {
                  return false;
               }

               $alwaysReady = Probe::classify($Socket);
               if (
                  $this->State->generation !== $generation
                  || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                  || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                  || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                  || $this->locate($Fiber)
                  || $this->detect($Fiber, $bindingId, $detachEpoch)
               ) {
                  return false;
               }

               return $alwaysReady ? null : false;
            }

            $retry = false;
            $reject = false;
            // ! Run post-Admit staleness checks, $bucket re-scan, locate(), and seating
            //   atomically under narrow async-signal mask + gc_disable() (closes R29-H1, R29-H3, R30-H2)
            $asyncPost = false;
            $gc = false;
            try {
               if (pcntl_async_signals()) {
                  Guard::mask($asyncPost);
               }
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }

               if ($this->Confirm !== null && $this->State->open === false) {
                  $needCleanup = false;
                  $reject = true;
               }
               else if (
                  $this->State->generation !== $generation
                  || $Fiber->isSuspended() === false // @phpstan-ignore identical.alwaysFalse
                  || $Token?->settled === true // @phpstan-ignore identical.alwaysFalse
                  || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
                  || $this->detect($Fiber, $bindingId, $detachEpoch)
               ) {
                  $reject = true;
               }
               else if ($this->State->mutations !== $passMutations) {
                  // ? If the Admit call or its return-frame GC teardown mutated loop state
                  //   (e.g. `del($Socket)` or fork+renew), retry until mutations settle
                  if (++$admitPass >= 8) {
                     $reject = true;
                  }
                  else {
                     $retry = true;
                  }
               }
               else {
                  if ($this->State->mutations !== $mutationsBefore) {
                     $bucket = $write ? ($this->awaitingWrites[$id] ?? []) : ($this->awaitingReads[$id] ?? []);
                     $matched = null;
                     foreach ($bucket as $existingSeat => $Queued) {
                        if ($Queued === $Fiber) {
                           $matched = $existingSeat;
                           break;
                        }
                     }
                     unset($bucket, $Queued);
                     if ($matched === null && $this->locate($Fiber)) {
                        $reject = true;
                     }
                  }

                  if ($reject === false) {
                     $seatIndex = $this->seat(
                        $Fiber,
                        $Socket,
                        $id,
                        $oid,
                        $write,
                        $deadline,
                        $matched,
                        $reads,
                        $writes,
                     );
                     $needCleanup = false;
                     $seated = true;
                  }
               }

               // ? Run fail-closed Dirty + Drop while $asyncPost is still masked so no
               //   unmask/remask gap can orphan an admitted Kernel watcher (R31-H3)
               if ($reject && $needCleanup) {
                  ($this->Dirty)($id);
                  $this->State->mutations++;
               }
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
               if ($reject && $needCleanup) {
                  $needCleanup = false;
                  if ($this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
                     ($this->Drop)($id);
                  }
               }
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
               if ($asyncPost) {
                  Guard::sync($asyncPost, true, $this->Guard);
               }
            }

            if ($reject) {
               return false;
            }
            if ($seated) {
               break;
            }
            if ($retry) {
               continue;
            }
         }
      }
      finally {
         // ? Clean up an unseated admitted watcher on fail-closed return or async-signal throw (R29-H1, R30-H2)
         if ($needCleanup) {
            $asyncDrop = false;
            $gcDrop = false;
            try {
               if (pcntl_async_signals()) {
                  Guard::mask($asyncDrop);
               }
               $gcDrop = gc_enabled();
               if ($gcDrop) {
                  gc_disable();
               }
               ($this->Dirty)($id);
               $this->State->mutations++;
               if ($gcDrop) {
                  $gcDrop = false;
                  gc_enable();
               }
               if ($this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
                  ($this->Drop)($id);
               }
            }
            finally {
               if ($gcDrop) {
                  gc_enable();
               }
               if ($asyncDrop) {
                  Guard::sync($asyncDrop, true, $this->Guard);
               }
            }
         }
      }

      return true;
   }

   /**
    * Clean up an unseated admitted watcher on fail-closed return or throw.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   private function reclaim (int $id, array $reads, array $writes): void
   {
      $asyncDrop = false;
      $gcDrop = false;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($asyncDrop);
         }
         $gcDrop = gc_enabled();
         if ($gcDrop) {
            gc_disable();
         }
         ($this->Dirty)($id);
         $this->State->mutations++;
         if ($gcDrop) {
            $gcDrop = false;
            gc_enable();
         }
         if ($this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
            ($this->Drop)($id);
         }
      }
      finally {
         if ($gcDrop) {
            gc_enable();
         }
         if ($asyncDrop) {
            Guard::sync($asyncDrop, true, $this->Guard);
         }
      }
   }

   /**
    * Seat a validated, admitted Fiber into `$awaitingReads`/`$awaitingWrites`,
    * `$reads`/`$writes`, `$Waits`, and occupancy counters (caller holds `gc_disable()`).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param resource $Socket
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   private function seat (
      Fiber $Fiber,
      mixed $Socket,
      int $id,
      int $oid,
      bool $write,
      float $deadline,
      null|int $matched,
      array &$reads,
      array &$writes,
   ): int
   {
      $seatIndex = ++$this->seat;
      if ($write) {
         if ($matched !== null) {
            unset($this->awaitingWrites[$id][$matched]);
         }
         $this->awaitingWrites[$id][$seatIndex] = $Fiber;
         $writes[$id] = $Socket;
         $awaited = count($this->awaitingReads) + count($this->awaitingWrites);
         $this->awaited = $awaited;
         if ($deadline > 0.0) {
            $this->track($this->awaitingWriteDeadlines, $id, $deadline, Scheduler::SCHEDULE_WRITE);
         }
      }
      else {
         if ($matched !== null) {
            unset($this->awaitingReads[$id][$matched]);
         }
         $this->awaitingReads[$id][$seatIndex] = $Fiber;
         $reads[$id] = $Socket;
         $awaited = count($this->awaitingReads) + count($this->awaitingWrites);
         $this->awaited = $awaited;
         if ($deadline > 0.0) {
            $this->track($this->awaitingReadDeadlines, $id, $deadline, Scheduler::SCHEDULE_READ);
         }
      }

      if ($this->graves) {
         unset($this->Graveyard[$oid]);
         $this->graves = $this->Graveyard !== [];
      }
      $Waits = $this->Waits ??= new WeakMap;
      $locations = $Waits[$Fiber] ?? [];
      $locations[$id] = true;
      $Waits[$Fiber] = $locations;
      if ($matched === null) {
         $parked = count($this->Fibers) + $awaited;
         if ($parked > $this->parked) {
            $this->parked = $parked;
         }
      }
      $this->State->mutations++;

      return $seatIndex;
   }

   /**
    * Retract an exact `$seatIndex` queued by `queue()` when TLS surfacing throws or closes.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function retract (
      Fiber $Fiber,
      int $id,
      int $flag,
      int $seatIndex,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $drop = false;
      $async = false;
      $gc = false;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($async);
         }
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         if ($flag === Scheduler::SCHEDULE_WRITE) {
            if (($this->awaitingWrites[$id][$seatIndex] ?? null) === $Fiber) {
               unset($this->awaitingWrites[$id][$seatIndex]);
               $emptied = $this->awaitingWrites[$id] === [];
               if ($emptied) {
                  unset($this->awaitingWrites[$id]);
                  $this->forget($this->awaitingWriteDeadlines, $id, Scheduler::SCHEDULE_WRITE);
               }
               if (
                  in_array($Fiber, $this->awaitingReads[$id] ?? [], true) === false
                  && in_array($Fiber, $this->awaitingWrites[$id] ?? [], true) === false
               ) {
                  $this->unmark($Fiber, $id);
               }
               $this->recount();
               if ($emptied && isSet($writing[$id]) === false) {
                  ($this->Dirty)($id);
                  $this->State->mutations++;
                  unset($writes[$id]);
                  $drop = true;
               }
            }
         }
         else {
            if (($this->awaitingReads[$id][$seatIndex] ?? null) === $Fiber) {
               unset($this->awaitingReads[$id][$seatIndex]);
               $emptied = $this->awaitingReads[$id] === [];
               if ($emptied) {
                  unset($this->awaitingReads[$id]);
                  $this->forget($this->awaitingReadDeadlines, $id, Scheduler::SCHEDULE_READ);
               }
               if (
                  in_array($Fiber, $this->awaitingReads[$id] ?? [], true) === false
                  && in_array($Fiber, $this->awaitingWrites[$id] ?? [], true) === false
               ) {
                  $this->unmark($Fiber, $id);
               }
               $this->recount();
               if ($emptied && isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
                  ($this->Dirty)($id);
                  $this->State->mutations++;
                  unset($reads[$id]);
                  $drop = true;
               }
            }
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
         if ($drop && $this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
            try {
               ($this->Drop)($id);
            }
            finally {
               if ($async) {
                  Guard::sync($async, true, $this->Guard);
               }
            }
         }
         else if ($async) {
            Guard::sync($async, true, $this->Guard);
         }
      }
   }

   /**
    * Evict one exact scheduled generation from every reactor queue and bind table.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   public function evict (
      Fiber $Fiber,
      null|Cancellation $Token,
      null|int $bindingId,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      // ! Guard FIRST (scalar fast-path, zero Closure/GC roots when not forked) so
      //   `abandon()` -> `stream_close()` runs before reading `$this->Bindings[$Fiber]`
      if ($this->State->open && $this->State->pid !== getmypid()) {
         $this->guard();
      }
      $Binding = $this->Bindings[$Fiber] ?? null;
      if (
         $Binding === null
         || $Binding['Token'] !== $Token
         || ($bindingId !== null && $Binding['id'] !== $bindingId)
      ) {
         return false;
      }

      $expectedBinding = $Binding['id'];
      $evictGeneration = $this->State->generation;
      $active = isSet($this->active[$expectedBinding]);

      // @ Fast path: active Fiber settling with async signals off.
      //   Enters `gc_disable()` BEFORE any method call (e.g. `$Fiber->isSuspended()`)
      //   so cyclic GC cannot fire before `unset($this->Bindings[$Fiber])` (R24-M6).
      if ($active && pcntl_async_signals() === false) {
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         $this->Detaches ??= new WeakMap;
         $this->Detaches[$Fiber] = ++$this->detach;
         $buried = false;
         if ($Fiber->isSuspended()) {
            $this->bury($Fiber);
            $buried = true;
         }
         $this->State->mutations++;
         unset($this->Bindings[$Fiber], $Binding);
         $hasSeats = ($this->queued && $this->Ticks !== null && isSet($this->Ticks[$Fiber]))
            || ($this->awaited !== 0 && $this->Waits !== null && isSet($this->Waits[$Fiber]))
            || ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]));
         if ($gc) {
            gc_enable();
         }
         if ($hasSeats === false) {
            return true;
         }

         $Drops = [];
         $DropFirst = null;
         $thrown = false;
         $MainThrowable = null;
         try {
            $this->withdraw(
               $Fiber,
               $evictGeneration,
               0,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               true,
               $Drops,
               $DropFirst,
            );
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         catch (Throwable $Throwable) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $thrown = true;
            $MainThrowable = $Throwable;
         }

         if ($Drops !== [] || $buried || ($thrown && $DropFirst !== null)) {
            $Enter = null;
            $Leave = null;
            $Context = null;
            $this->drain($Fiber, $expectedBinding, $buried, $thrown, $Drops, $Enter, $Leave, $Context, $DropFirst);
         }
         if ($MainThrowable !== null) {
            throw $MainThrowable;
         }
         if ($DropFirst !== null) {
            throw $DropFirst;
         }

         return true;
      }

      if (Fiber::getCurrent() !== null) {
         $asyncDrop = false;
         $gcDrop = false;
         if (pcntl_async_signals()) {
            Guard::mask($asyncDrop);
         }
         $gcDrop = gc_enabled();
         if ($gcDrop) {
            gc_disable();
         }
         unset($Binding);
         if ($gcDrop) {
            gc_enable();
         }
         if ($asyncDrop) {
            Guard::sync($asyncDrop, true, $this->Guard);
         }

         return $this->purge(
            $Fiber,
            $Token,
            $bindingId,
            $reads,
            $writes,
            $connecting,
            $reading,
            $writing,
         );
      }

      $buried = false;
      $Enter = null;
      $Leave = null;
      $Context = null;
      $Drops = [];
      $DropFirst = null;
      $thrown = false;
      $async = false;
      $gc = false;
      $hasSeats = false;
      $MainThrowable = null;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($async);
         }
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         $this->Detaches ??= new WeakMap;
         $this->Detaches[$Fiber] = ++$this->detach;
         if ($Fiber->isSuspended()) {
            $this->bury($Fiber);
            $buried = true;
         }
         $this->State->mutations++;
         if ($active === false) {
            $Enter = $Binding['Enter'];
            $Leave = $Binding['Leave'];
            $Context = $Binding['Context'] ?? null;
         }
         if (($this->Bindings[$Fiber]['id'] ?? 0) === $expectedBinding) {
            unset($this->Bindings[$Fiber]);
         }
         unset($Binding);
         $hasSeats = ($this->queued && $this->Ticks !== null && isSet($this->Ticks[$Fiber]))
            || ($this->awaited !== 0 && $this->Waits !== null && isSet($this->Waits[$Fiber]))
            || ($this->sleeping !== 0 && $this->Sleeps !== null && isSet($this->Sleeps[$Fiber]));
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         // ! Complete seat withdrawal & out-of-loop watcher drop BEFORE unmasking signals (R31-H1, R33-H1)
         if ($hasSeats) {
            $this->withdraw(
               $Fiber,
               $evictGeneration,
               0,
               $reads,
               $writes,
               $connecting,
               $reading,
               $writing,
               true,
               $Drops,
               $DropFirst,
            );
         }
         if ($async) {
            $async = false;
            Guard::sync(true, true, $this->Guard);
         }
         else if ($hasSeats) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      catch (Throwable $Throwable) {
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($async) {
            $async = false;
            try {
               Guard::sync(true, true, $this->Guard);
            }
            catch (Throwable $SyncThrowable) {
               Guard::discard($SyncThrowable, $this->Guard);
            }
         }
         else if ($hasSeats) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
         $thrown = true;
         $MainThrowable = $Throwable;
      }

      if ($Drops !== [] || $Enter !== null || $Leave !== null || $Context !== null || $buried || ($thrown && $DropFirst !== null)) {
         $this->drain($Fiber, $expectedBinding, $buried, $thrown, $Drops, $Enter, $Leave, $Context, $DropFirst);
      }

      if ($MainThrowable !== null) {
         throw $MainThrowable;
      }
      if ($DropFirst !== null) {
         throw $DropFirst;
      }

      return true;
   }

   /**
    * Drain `$Drops`, `$Enter`, `$Leave`, and `$Context` sequentially with fork
    * guards and re-bury suspended Fibers after `evict()` completes or throws.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $Drops
    * @param-out array{} $Drops
    * @param null|Closure $Enter
    * @param null|Closure $Leave
    * @param-out null $Enter
    * @param-out null $Leave
    * @param-out null $Context
    */
   private function drain (
      Fiber $Fiber,
      int $expectedBinding,
      bool $buried,
      bool $thrown,
      array &$Drops,
      null|Closure &$Enter,
      null|Closure &$Leave,
      null|object &$Context,
      null|Throwable &$DropFirst,
   ): void
   {
      // ! Snapshot by-reference parameters (pure refcount increment) before clearing
      //   under gc_disable() inside try so zend.exception_ignore_args=0 cannot pin
      //   $Leave/$Context/$Drops and cyclic GC cannot fire outside try.
      $LocalDrops = $Drops;
      $LocalEnter = $Enter;
      $LocalLeave = $Leave;
      $LocalContext = $Context;
      if ($LocalDrops !== [] || $LocalEnter !== null || $LocalLeave !== null || $LocalContext !== null) {
         $gc = false;
         $bodyDone = false;
         try {
            try {
               try {
                  if (pcntl_async_signals() === false && gc_enabled()) {
                     gc_disable();
                     $gc = true;
                  }
                  $Drops = [];
                  $Enter = null;
                  $Leave = null;
                  $Context = null;
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $ClearErr) { // @phpstan-ignore catch.neverThrown
                  if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal may interrupt gc_disable() block)
                     $Drops = [];
                     $Enter = null;
                     $Leave = null;
                     $Context = null;
                     $gc = false;
                     gc_enable();
                  }
                  if ($thrown) {
                     Guard::discard($ClearErr, $this->Guard);
                  }
                  else {
                     throw $ClearErr;
                  }
               }
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               if ($LocalDrops !== []) {
                  $DrainFirst = null;
                  Guard::drain($LocalDrops, $DrainFirst, $this->Guard);
                  if ($DrainFirst !== null) {
                     if ($thrown === false && $DropFirst === null) {
                        $DropFirst = $DrainFirst;
                     }
                     else {
                        Guard::discard($DrainFirst, $this->Guard);
                     }
                  }
               }
               $bodyDone = true;
            }
            finally {
               if ($gc) { // @phpstan-ignore if.alwaysFalse (async signal or FiberExit may interrupt gc_disable() block)
                  $Drops = [];
                  $Enter = null;
                  $Leave = null;
                  $Context = null;
                  $gc = false;
                  gc_enable();
               }
               if ($LocalDrops !== []) {
                  $DrainFirst = null;
                  Guard::drain($LocalDrops, $DrainFirst, $this->Guard);
                  if ($DrainFirst !== null) {
                     if ($thrown === false && $bodyDone && $DropFirst === null) {
                        $DropFirst = $DrainFirst;
                     }
                     else {
                        Guard::discard($DrainFirst, $this->Guard);
                     }
                  }
               }
               if ($LocalEnter !== null || $LocalLeave !== null || $LocalContext !== null) {
                  try {
                     if ($LocalEnter !== null) {
                        try {
                           $LocalEnter = null;
                        }
                        catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                           if ($thrown === false && $bodyDone && $DropFirst === null) {
                              $DropFirst = $Dtor;
                           }
                           else {
                              Guard::discard($Dtor, $this->Guard);
                           }
                        }
                        finally {
                           if ($this->State->open && $this->State->pid !== getmypid()) {
                              $this->guard();
                           }
                        }
                     }
                  }
                  finally {
                     try {
                        if ($LocalLeave !== null) {
                           try {
                              $LocalLeave = null;
                           }
                           catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                              if ($thrown === false && $bodyDone && $DropFirst === null) {
                                 $DropFirst = $Dtor;
                              }
                              else {
                                 Guard::discard($Dtor, $this->Guard);
                              }
                           }
                           finally {
                              if ($this->State->open && $this->State->pid !== getmypid()) {
                                 $this->guard();
                              }
                           }
                        }
                     }
                     finally {
                        if ($LocalContext !== null) {
                           try {
                              $LocalContext = null;
                           }
                           catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                              if ($thrown === false && $bodyDone && $DropFirst === null) {
                                 $DropFirst = $Dtor;
                              }
                              else {
                                 Guard::discard($Dtor, $this->Guard);
                              }
                           }
                           finally {
                              if ($this->State->open && $this->State->pid !== getmypid()) {
                                 $this->guard();
                              }
                           }
                        }
                     }
                  }
               }
            }
         }
         finally {
            if (($thrown || $bodyDone === false) && $DropFirst !== null) {
               Guard::discard($DropFirst, $this->Guard);
            }
            if (
               $buried
               && ($this->graves === false || ($this->Graveyard[spl_object_id($Fiber)] ?? null) !== $Fiber)
            ) {
               $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
               if (
                  $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
                  && $this->locate($Fiber) === false
                  && ($currentId === 0 || $currentId === $expectedBinding)
               ) {
                  $this->bury($Fiber);
               }
            }
         }
      }
      else {
         if ($thrown && $DropFirst !== null) {
            Guard::discard($DropFirst, $this->Guard);
         }
         if (
            $buried
            && ($this->graves === false || ($this->Graveyard[spl_object_id($Fiber)] ?? null) !== $Fiber)
         ) {
            $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
            if (
               $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
               && $this->locate($Fiber) === false
               && ($currentId === 0 || $currentId === $expectedBinding)
            ) {
               $this->bury($Fiber);
            }
         }
      }
   }

   /**
    * Full eviction path when seats, suspended burial, inactive Enter/Leave drops,
    * or async-signal masking apply (extracted so `evict()` compiles in tracing JIT).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function purge (
      Fiber $Fiber,
      null|Cancellation $Token,
      null|int $bindingId,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): bool
   {
      $Binding = $this->Bindings[$Fiber] ?? null;
      if (
         $Binding === null
         || $Binding['Token'] !== $Token
         || ($bindingId !== null && $Binding['id'] !== $bindingId)
      ) {
         return false;
      }

      $expectedBinding = $Binding['id'];
      $evictGeneration = $this->State->generation;
      $active = isSet($this->active[$expectedBinding]);
      $buried = false;
      $Enter = null;
      $Leave = null;
      $Context = null;
      $Drops = [];
      $DropFirst = null;
      $thrown = false;
      $async = false;
      $gc = false;
      $hasSeats = false;
      try {
         try {
            if (pcntl_async_signals()) {
               Guard::mask($async);
            }
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $this->Detaches ??= new WeakMap;
            $this->Detaches[$Fiber] = ++$this->detach;
            if ($Fiber->isSuspended()) {
               $this->bury($Fiber);
               $buried = true;
            }
            $this->State->mutations++;
            if ($active === false) {
               $Enter = $Binding['Enter'];
               $Leave = $Binding['Leave'];
               $Context = $Binding['Context'] ?? null;
            }
            if (($this->Bindings[$Fiber]['id'] ?? 0) === $expectedBinding) {
               unset($this->Bindings[$Fiber]);
            }
            unset($Binding);
            $hasSeats = ($this->Ticks !== null && isSet($this->Ticks[$Fiber]))
               || ($this->Waits !== null && isSet($this->Waits[$Fiber]))
               || ($this->Sleeps !== null && isSet($this->Sleeps[$Fiber]));
            if ($gc) {
               $gc = false;
               gc_enable();
            }
            // ! Complete seat withdrawal & out-of-loop watcher drop BEFORE unmasking signals (R31-H1, R33-H1)
            if ($hasSeats) {
               $this->withdraw(
                  $Fiber,
                  $evictGeneration,
                  0,
                  $reads,
                  $writes,
                  $connecting,
                  $reading,
                  $writing,
                  true,
                  $Drops,
                  $DropFirst,
               );
            }
            if ($async) {
               $async = false;
               Guard::sync(true, true, $this->Guard);
            }
            else if ($hasSeats) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         catch (Throwable $Throwable) {
            if ($gc) {
               $gc = false;
               gc_enable();
            }
            if ($async) {
               $async = false;
               try {
                  Guard::sync(true, true, $this->Guard);
               }
               catch (Throwable $SyncThrowable) {
                  Guard::discard($SyncThrowable, $this->Guard);
               }
            }
            else if ($hasSeats) {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            $thrown = true;
            throw $Throwable;
         }
      }
      finally {
         // ! Always drain $Drops, $Enter, $Leave, and $Context sequentially with fork guards between
         //   every drop, even when Guard::sync() throws a pending async signal (R31-H1, R32-H2, R32-M2)
         if ($Drops !== [] || $Enter !== null || $Leave !== null || $Context !== null) {
            try {
               try {
                  if ($Drops !== []) {
                     $DrainFirst = null;
                     Guard::drain($Drops, $DrainFirst, $this->Guard);
                     if ($DrainFirst !== null) {
                        if ($thrown === false && $DropFirst === null) {
                           $DropFirst = $DrainFirst;
                        }
                        else {
                           Guard::discard($DrainFirst, $this->Guard);
                        }
                     }
                  }
               }
               finally {
                  if ($Enter !== null || $Leave !== null || $Context !== null) {
                     try {
                        if ($Enter !== null) {
                           try {
                              unset($Enter);
                           }
                           catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                              if ($thrown === false && $DropFirst === null) {
                                 $DropFirst = $Dtor;
                              }
                              else {
                                 Guard::discard($Dtor, $this->Guard);
                              }
                           }
                           finally {
                              if ($this->State->open && $this->State->pid !== getmypid()) {
                                 $this->guard();
                              }
                           }
                        }
                     }
                     finally {
                        try {
                           if ($Leave !== null) {
                              try {
                                 unset($Leave);
                              }
                              catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                                 if ($thrown === false && $DropFirst === null) {
                                    $DropFirst = $Dtor;
                                 }
                                 else {
                                    Guard::discard($Dtor, $this->Guard);
                                 }
                              }
                              finally {
                                 if ($this->State->open && $this->State->pid !== getmypid()) {
                                    $this->guard();
                                 }
                              }
                           }
                        }
                        finally {
                           if ($Context !== null) {
                              try {
                                 unset($Context);
                              }
                              catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                                 if ($thrown === false && $DropFirst === null) {
                                    $DropFirst = $Dtor;
                                 }
                                 else {
                                    Guard::discard($Dtor, $this->Guard);
                                 }
                              }
                              finally {
                                 if ($this->State->open && $this->State->pid !== getmypid()) {
                                    $this->guard();
                                 }
                              }
                           }
                        }
                     }
                  }
               }
            }
            finally {
               if ($thrown && $DropFirst !== null) {
                  Guard::discard($DropFirst, $this->Guard);
               }
               if (
                  $buried
                  && ($this->graves === false || ($this->Graveyard[spl_object_id($Fiber)] ?? null) !== $Fiber)
               ) {
                  $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
                  if (
                     $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
                     && $this->locate($Fiber) === false
                     && ($currentId === 0 || $currentId === $expectedBinding)
                  ) {
                     $this->bury($Fiber);
                  }
               }
            }
         }
         else {
            if ($thrown && $DropFirst !== null) {
               Guard::discard($DropFirst, $this->Guard);
            }
            if (
               $buried
               && ($this->graves === false || ($this->Graveyard[spl_object_id($Fiber)] ?? null) !== $Fiber)
            ) {
               $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
               if (
                  $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
                  && $this->locate($Fiber) === false
                  && ($currentId === 0 || $currentId === $expectedBinding)
               ) {
                  $this->bury($Fiber);
               }
            }
         }
      }

      if ($DropFirst !== null) {
         throw $DropFirst;
      }

      return true;
   }

   /**
    * Withdraw one Fiber from every queue seat it recorded.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    * @param array<int,resource> $DeferredDrops
    */
   private function withdraw (
      Fiber $Fiber,
      null|int $expectedGeneration,
      null|int $expectedBinding,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      bool $masked = false,
      array &$DeferredDrops = [],
      null|Throwable &$DeferredFirst = null,
   ): bool
   {
      if (
         ($expectedGeneration !== null && $this->State->generation !== $expectedGeneration)
         || ($expectedBinding !== null && ($this->Bindings[$Fiber]['id'] ?? 0) !== $expectedBinding)
      ) {
         return false;
      }
      // ? Asleep: the timer goes with the seat — its callback is the hold, and
      //   the caller still holds the Fiber, so no destructor runs here
      $slept = false;
      if ($this->sleeping !== 0 && $this->Sleeps !== null) {
         $timer = $this->Sleeps[$Fiber] ?? null;
         if ($timer !== null) {
            unset($this->Sleeps[$Fiber]);
            $this->sleeping--;
            $this->State->mutations++;
            $this->Timers?->cancel($timer, $this->Guard);
            $slept = true;
         }
      }
      // ! Pure-C empty-seat fast exit (avoids gc_disable()/try/finally on normal Fiber completion, R31-L2)
      if (
         ($this->Ticks === null || isSet($this->Ticks[$Fiber]) === false)
         && ($this->Waits === null || isSet($this->Waits[$Fiber]) === false)
      ) {
         return $slept;
      }

      $removed = $slept;
      $Drops = [];
      $dropIds = [];
      $First = null;
      $thrown = false;
      try {
         $async = false;
         $gc = false;
         try {
            if ($masked === false && pcntl_async_signals()) {
               Guard::mask($async);
            }
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }

            $Ticks = $this->Ticks;
            $indexes = $Ticks === null ? null : ($Ticks[$Fiber] ?? null);
            if ($indexes !== null) {
               unset($Ticks[$Fiber]);
               if (is_int($indexes)) {
                  if (($this->Fibers[$indexes] ?? null) === $Fiber) {
                     unset($this->Fibers[$indexes]);
                     $removed = true;
                  }
               }
               else {
                  foreach ($indexes as $index => $_) {
                     if (($this->Fibers[$index] ?? null) === $Fiber) {
                        unset($this->Fibers[$index]);
                        $removed = true;
                     }
                  }
               }
               $this->queued = $this->Fibers !== [];
            }

            $Waits = $this->Waits;
            $locations = $Waits === null ? null : ($Waits[$Fiber] ?? null);
            if ($locations !== null) {
               unset($Waits[$Fiber]);

               foreach ($locations as $id => $_) {
                  if (isSet($this->awaitingReads[$id])) {
                     foreach ($this->awaitingReads[$id] as $index => $Queued) {
                        if ($Queued === $Fiber) {
                           unset($this->awaitingReads[$id][$index]);
                           $removed = true;
                        }
                     }
                     if ($this->awaitingReads[$id] === []) {
                        unset($this->awaitingReads[$id]);
                        $this->forget($this->awaitingReadDeadlines, $id, Scheduler::SCHEDULE_READ);
                        if (isSet($reading[$id]) === false && isSet($connecting[$id]) === false) {
                           ($this->Dirty)($id);
                           $this->State->mutations++;
                           if (isSet($reads[$id])) {
                              if ($masked) {
                                 $DeferredDrops[] = $reads[$id];
                              }
                              else {
                                 $Drops[] = $reads[$id];
                              }
                              unset($reads[$id]);
                           }
                        }
                     }
                  }

                  if (isSet($this->awaitingWrites[$id])) {
                     foreach ($this->awaitingWrites[$id] as $index => $Queued) {
                        if ($Queued === $Fiber) {
                           unset($this->awaitingWrites[$id][$index]);
                           $removed = true;
                        }
                     }
                     if ($this->awaitingWrites[$id] === []) {
                        unset($this->awaitingWrites[$id]);
                        $this->forget($this->awaitingWriteDeadlines, $id, Scheduler::SCHEDULE_WRITE);
                        if (isSet($writing[$id]) === false) {
                           ($this->Dirty)($id);
                           $this->State->mutations++;
                           if (isSet($writes[$id])) {
                              if ($masked) {
                                 $DeferredDrops[] = $writes[$id];
                              }
                              else {
                                 $Drops[] = $writes[$id];
                              }
                              unset($writes[$id]);
                           }
                        }
                     }
                  }

                  if ($this->State->entered === false && isSet($reads[$id]) === false && isSet($writes[$id]) === false) {
                     $dropIds[] = $id;
                  }
               }
               $this->recount();
            }

            if ($removed) {
               $this->State->mutations++;
            }
            unset($Ticks, $Waits);
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         finally {
            if ($gc) {
               gc_enable();
            }
            if ($dropIds !== []) {
               try {
                  foreach ($dropIds as $dropId) {
                     if ($this->State->entered || isSet($reads[$dropId]) || isSet($writes[$dropId])) {
                        continue;
                     }
                     try {
                        ($this->Drop)($dropId);
                     }
                     catch (Throwable $Throwable) {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                        if ($First === null) {
                           $First = $Throwable;
                        }
                        else {
                           Guard::discard($Throwable, $this->Guard);
                        }
                     }
                  }
               }
               finally {
                  if ($async) {
                     Guard::sync($async, true, $this->Guard);
                  }
               }
            }
            else if ($async) {
               Guard::sync($async, true, $this->Guard);
            }
         }
      }
      catch (Throwable $Throwable) {
         $thrown = true;
         throw $Throwable;
      }
      finally {
         if ($masked) {
            if ($First !== null) {
               if ($thrown === false && $DeferredFirst === null) {
                  $DeferredFirst = $First;
               }
               else {
                  Guard::discard($First, $this->Guard);
               }
            }
         }
         else {
            if ($Drops !== []) {
               $DrainFirst = null;
               Guard::drain($Drops, $DrainFirst, $this->Guard);
               if ($DrainFirst !== null) {
                  if ($thrown === false && $First === null) {
                     $First = $DrainFirst;
                  }
                  else {
                     Guard::discard($DrainFirst, $this->Guard);
                  }
               }
            }
            if ($thrown && $First !== null) {
               Guard::discard($First, $this->Guard);
            }
         }
      }
      if ($masked === false && $First !== null) {
         throw $First;
      }

      return $removed;
   }

   /**
    * Preserve un-dispatched sibling waiters when the loop pauses or unwinds.
    *
    * @param array<int,array{
    *    Fiber:Fiber<mixed,mixed,mixed,mixed>,
    *    Token:null|Cancellation,
    *    binding:int,
    *    detach:int
    * }> $Generations
    * @param-out array{} $Generations
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function retain (
      array &$Generations,
      int $generation,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $Pending = $Generations;
      $Fiber = null;
      $Token = null;
      $bindingId = 0;
      $entryDetach = 0;
      $gc = false;
      try {
         if (pcntl_async_signals() === false && gc_enabled()) {
            gc_disable();
            $gc = true;
         }
         $Generations = [];
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         foreach (array_keys($Pending) as $key) {
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $Remaining = $Pending[$key];
            unset($Pending[$key]);
            $Fiber = $Remaining['Fiber'];
            $Token = $Remaining['Token'];
            $bindingId = $Remaining['binding'];
            $entryDetach = $Remaining['detach'];
            unset($Remaining);
            if ($gc) {
               gc_enable();
            }

            try {
               $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
               if ($currentId !== $bindingId || $Token?->settled === true) {
                  if ($currentId === 0 || $currentId === $bindingId) {
                     $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing, true);
                  }
               }
               else if ($Fiber->isSuspended() === false || $this->locate($Fiber) || $this->detect($Fiber, $bindingId, $entryDetach)) {
                  if ($this->detect($Fiber, $bindingId, $entryDetach)) {
                     $this->contain($Fiber, $bindingId);
                  }
               }
               else if ($this->State->generation === $generation) {
                  $this->park($Fiber);
               }
               else {
                  $this->bury($Fiber);
               }
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
               $bindingId = 0;
               $entryDetach = 0;
               try {
                  $Fiber = null;
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
                  if ($Token !== null) {
                     try {
                        $Token = null;
                     }
                     finally {
                        if ($this->State->open && $this->State->pid !== getmypid()) {
                           $this->guard();
                        }
                     }
                  }
               }
            }
         }
      }
      finally {
         if ($gc) {
            $Generations = [];
            $gc = false;
            gc_enable();
         }
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         if ($Fiber !== null) {
            try {
               $this->rescue($Fiber, $Token, $generation, $bindingId, $entryDetach);
            }
            catch (Throwable $Dtor) {
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            $bindingId = 0;
            $entryDetach = 0;
            try {
               $Fiber = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         if ($Token !== null) {
            try {
               $Token = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         foreach (array_keys($Pending) as $key) {
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $Remaining = $Pending[$key];
            unset($Pending[$key]);
            $GenFiber = $Remaining['Fiber'];
            $GenToken = $Remaining['Token'];
            $remBinding = $Remaining['binding'];
            $remDetach = $Remaining['detach'];
            unset($Remaining);
            if ($gc) {
               gc_enable();
            }
            try {
               $this->rescue($GenFiber, $GenToken, $generation, $remBinding, $remDetach);
            }
            catch (Throwable $Dtor) {
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            try {
               $GenFiber = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $this->Guard);
            }
            finally {
               if ($this->State->open && $this->State->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($GenToken !== null) {
               try {
                  $GenToken = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($Dtor, $this->Guard);
               }
               finally {
                  if ($this->State->open && $this->State->pid !== getmypid()) {
                     $this->guard();
                  }
               }
            }
         }
      }
   }

   /**
    * Rescue one unvisited Fiber inside a `finally` block without running user code.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function rescue (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId = 0,
      int $entryDetach = 0,
   ): void
   {
      if ($Fiber->isSuspended() === false) {
         return;
      }

      $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
      if ($currentId !== $bindingId || $Token?->settled === true) {
         if ($currentId !== 0 && $currentId !== $bindingId) {
            return;
         }
         if ($this->locate($Fiber) === false) {
            $this->bury($Fiber);
         }

         return;
      }
      if ($this->detect($Fiber, $bindingId, $entryDetach)) {
         $this->contain($Fiber, $bindingId);

         return;
      }
      if ($this->locate($Fiber)) {
         return;
      }

      if ($this->State->generation !== $generation) {
         $this->bury($Fiber);
      }
      else {
         $this->park($Fiber);
      }
   }

   /**
    * Evict one generation when bound, or contain it safely in `$Graveyard`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function dispose (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
      bool $safe = false,
   ): void
   {
      $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
      if ($currentId !== 0 && $currentId !== $bindingId) {
         return;
      }
      if ($this->State->generation !== $generation) {
         $this->contain($Fiber, $bindingId);

         return;
      }

      if ($currentId === 0) {
         $this->contain($Fiber, $bindingId);

         return;
      }

      if ($safe) {
         try {
            if ($this->evict($Fiber, $Token, $bindingId, $reads, $writes, $connecting, $reading, $writing) === false) {
               $this->contain($Fiber, $bindingId);
            }
         }
         catch (Throwable $Throwable) {
            Guard::discard($Throwable, $this->Guard);
            $this->contain($Fiber, $bindingId);
         }

         return;
      }

      if ($this->evict($Fiber, $Token, $bindingId, $reads, $writes, $connecting, $reading, $writing) === false) {
         $this->contain($Fiber, $bindingId);
      }
   }

   /**
    * Finalize a terminated Fiber generation.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function conclude (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      bool $cancel,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      try {
         if ($cancel && $Token !== null) {
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
            $Token->cancel();
            if ($this->State->open && $this->State->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
      finally {
         if ($this->State->generation === $generation && ($this->Bindings[$Fiber]['id'] ?? 0) === $bindingId) {
            if ($this->evict($Fiber, $Token, $bindingId, $reads, $writes, $connecting, $reading, $writing) === false && $bindingId === 0) {
               $this->withdraw($Fiber, $generation, 0, $reads, $writes, $connecting, $reading, $writing);
            }
         }
      }
   }

   /**
    * Cancel and evict/bury a generation after an uncaught throw or double rejection.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param array<int,mixed> $connecting
    * @param array<int,mixed> $reading
    * @param array<int,mixed> $writing
    */
   private function abort (
      Fiber $Fiber,
      null|Cancellation $Token,
      int $generation,
      int $bindingId,
      array &$reads,
      array &$writes,
      array $connecting,
      array $reading,
      array $writing,
   ): void
   {
      $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
      if ($this->State->generation !== $generation) {
         $this->contain($Fiber, $bindingId);

         return;
      }
      if ($currentId !== 0 && $currentId !== $bindingId) {
         return;
      }

      try {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $Token?->cancel();
      }
      finally {
         if ($this->State->open && $this->State->pid !== getmypid()) {
            $this->guard();
         }
         $this->dispose($Fiber, $Token, $generation, $bindingId, $reads, $writes, $connecting, $reading, $writing);
      }
   }

   /**
    * Seat one Fiber asleep on its `Delay`: one monotonic one-shot timer on the
    * host loop, whose callback holds the Fiber until it fires or the seat is
    * withdrawn. A Fiber already asleep keeps its first timer.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param bool $masked When `true`, the caller holds `gc_disable()` and `pcntl_async_signals()` is off.
    *
    * @return bool `true` seated, `false` refused (no timer engine).
    */
   private function sleep (
      Fiber $Fiber,
      Delay $Delay,
      int $generation,
      int $bindingId,
      int $detachEpoch,
      bool $masked = false,
   ): bool
   {
      $Timers = $this->Timers;
      // ? No timer engine to wake it: refused like an unsupported I/O wait
      if ($Timers === null) {
         return false;
      }
      $Sleeps = $this->Sleeps ??= new WeakMap;
      if (isSet($Sleeps[$Fiber])) {
         return true;
      }
      if ($this->graves && isSet($this->Graveyard[$oid = spl_object_id($Fiber)])) {
         unset($this->Graveyard[$oid]);
         $this->graves = $this->Graveyard !== [];
      }

      $Wake = self::$Wake ??= static function (
         object $Owner,
         Fiber $Target,
         int $gen,
         int $bind,
         int $det,
         int $id,
      ): bool {
         /** @var self $Owner */
         return $Owner->wake($Target, $gen, $bind, $det);
      };
      $this->State->mutations++;
      $Sleeps[$Fiber] = $Timers->sleep(
         $Delay->offset((int) hrtime(true)),
         $Wake,
         $this,
         $Fiber,
         $generation,
         $bindingId,
         $detachEpoch,
         $masked,
      );
      $this->sleeping++;
      $this->weigh();

      return true;
   }

   /**
    * Move one sleeper whose `Delay` elapsed onto the tick queue — the pass
    * that fired its timer resumes it — unless its generation moved on since
    * it fell asleep, which leaves it contained instead.
    *
    * Returns `true` when `$Fiber` remains strongly pinned in `$Fibers` or
    * `$Graveyard` (`refcount >= 2`), allowing `Timers::step()` to batch-drop
    * sleep entries inside its GC-masked section with zero destructors.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function wake (Fiber $Fiber, int $generation, int $bindingId, int $detachEpoch): bool
   {
      // ? Withdrawn since it fell asleep: the seat went with the timer
      $Sleeps = $this->Sleeps;
      if ($Sleeps === null || isSet($Sleeps[$Fiber]) === false) {
         return false;
      }
      unset($Sleeps[$Fiber]);
      $this->sleeping--;
      $this->State->mutations++;

      // ? Re-generated, rebound, detached or no longer parked: never resumed
      if (
         $this->State->generation !== $generation
         || ($this->Bindings[$Fiber]['id'] ?? 0) !== $bindingId
         || $this->detect($Fiber, $bindingId, $detachEpoch)
         || $Fiber->isSuspended() === false
      ) {
         return $this->contain($Fiber, $bindingId);
      }

      // @
      $this->park($Fiber);

      return true;
   }

   /**
    * Park a Fiber on the tick queue.
    *
    * Kept free of `finally` opcodes on the synchronous path so OPcache tracing
    * JIT compiles `park()`; async-signal masking delegates to `stage()`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function park (Fiber $Fiber): void
   {
      if (pcntl_async_signals()) {
         $this->stage($Fiber);

         return;
      }

      if ($this->graves && isSet($this->Graveyard[$oid = spl_object_id($Fiber)])) {
         $gc = gc_enabled();
         try {
            if ($gc) {
               gc_disable();
            }
            unset($this->Graveyard[$oid]);
            $this->graves = $this->Graveyard !== [];
            if ($gc) {
               $gc = false;
               gc_enable();
            }
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($gc) {
               gc_enable();
            }

            throw $Throwable;
         }
      }
      $this->Fibers[] = $Fiber;
      $index = array_key_last($this->Fibers);
      $this->queued = true;
      $this->State->mutations++;

      $this->Ticks ??= new WeakMap;
      $existing = $this->Ticks[$Fiber] ?? null;
      if ($existing === null) {
         $this->Ticks[$Fiber] = $index;
      }
      else if (is_int($existing)) {
         $this->Ticks[$Fiber] = [$existing => true, $index => true];
      }
      else {
         $existing[$index] = true;
         $this->Ticks[$Fiber] = $existing;
      }

      $this->weigh();
   }

   /**
    * Park a Fiber on the tick queue while asynchronous signals are enabled
    * (`pcntl_async_signals(true)`).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function stage (Fiber $Fiber): void
   {
      $async = false;
      $gc = false;
      try {
         Guard::mask($async);
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         if ($this->graves && isSet($this->Graveyard[$oid = spl_object_id($Fiber)])) {
            unset($this->Graveyard[$oid]);
            $this->graves = $this->Graveyard !== [];
         }
         $this->Fibers[] = $Fiber;
         $index = array_key_last($this->Fibers);
         $this->queued = true;
         $this->State->mutations++;

         $this->Ticks ??= new WeakMap;
         $existing = $this->Ticks[$Fiber] ?? null;
         if ($existing === null) {
            $this->Ticks[$Fiber] = $index;
         }
         else if (is_int($existing)) {
            $this->Ticks[$Fiber] = [$existing => true, $index => true];
         }
         else {
            $existing[$index] = true;
            $this->Ticks[$Fiber] = $existing;
         }

         $this->weigh();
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
            Guard::sync($async, true, $this->Guard);
         }
      }
   }

   /**
    * Seat a suspended Fiber into `$Graveyard` in O(1).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function bury (Fiber $Fiber): void
   {
      $this->Detaches ??= new WeakMap;
      $this->Detaches[$Fiber] = ++$this->detach;
      $this->State->mutations++;

      $id = spl_object_id($Fiber);
      if (($this->Graveyard[$id] ?? null) === $Fiber) {
         return;
      }

      $this->Graveyard[$id] = $Fiber;
      $this->graves = true;
   }

   /**
    * Pin a suspended, unlocated, non-rebound Fiber into `$Graveyard`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function contain (Fiber $Fiber, int $bindingId): bool
   {
      if ($Fiber->isSuspended() && $this->locate($Fiber) === false) {
         $currentId = $this->Bindings[$Fiber]['id'] ?? 0;
         if ($currentId === 0 || $currentId === $bindingId) {
            $this->bury($Fiber);

            return true;
         }
      }

      return false;
   }

   /**
    * Test whether an unbound Fiber was detached or buried after `$entryDetach`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @phpstan-impure
    */
   private function detect (Fiber $Fiber, int $bindingId, int $entryDetach = 0): bool
   {
      if ($bindingId !== 0) {
         return false;
      }

      return ($this->Detaches[$Fiber] ?? 0) !== $entryDetach
         || ($entryDetach === 0 && ($this->Graveyard[spl_object_id($Fiber)] ?? null) === $Fiber);
   }

   /**
    * Whether `$Fiber` currently occupies a live tick, awaiting-I/O or sleep seat.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @phpstan-impure
    */
   private function locate (Fiber $Fiber): bool
   {
      if ($this->sleeping !== 0 && $this->Sleeps !== null && isset($this->Sleeps[$Fiber])) {
         return true;
      }
      if ($this->queued && $this->Ticks !== null && isset($this->Ticks[$Fiber])) {
         $tickEntry = $this->Ticks[$Fiber];
         if (is_int($tickEntry)) {
            if (($this->Fibers[$tickEntry] ?? null) === $Fiber) {
               return true;
            }
         }
         else {
            foreach ($tickEntry as $tickIndex => $_) {
               if (($this->Fibers[$tickIndex] ?? null) === $Fiber) {
                  return true;
               }
            }
         }
      }
      if ($this->awaited !== 0 && $this->Waits !== null && isset($this->Waits[$Fiber])) {
         foreach ($this->Waits[$Fiber] as $waitId => $_) {
            if (
               in_array($Fiber, $this->awaitingReads[$waitId] ?? [], true)
               || in_array($Fiber, $this->awaitingWrites[$waitId] ?? [], true)
            ) {
               return true;
            }
         }
      }

      return false;
   }

   /**
    * Snapshot exact Fiber generations before dispatching a mutable batch.
    *
    * @param array<int,Fiber<mixed,mixed,mixed,mixed>> $Fibers
    *
    * @return array<int,array{
    *    Fiber:Fiber<mixed,mixed,mixed,mixed>,
    *    Token:null|Cancellation,
    *    binding:int,
    *    detach:int
    * }>
    */
   private function capture (array $Fibers): array
   {
      $Generations = [];
      $Detaches = $this->Detaches;
      foreach ($Fibers as $id => $Fiber) {
         $Binding = $this->Bindings[$Fiber] ?? null;
         $bindingId = $Binding['id'] ?? 0;
         $Generations[$id] = [
            'Fiber' => $Fiber,
            'Token' => $Binding['Token'] ?? null,
            'binding' => $bindingId,
            'detach' => ($bindingId === 0 && $Detaches !== null) ? ($Detaches[$Fiber] ?? 0) : 0,
         ];
      }

      return $Generations;
   }

   /**
    * Register the nearest positive finite deadline for a socket wait list.
    *
    * @param array<int,float> $deadlines
    */
   private function track (array &$deadlines, int $id, float $deadline, int $flag): void
   {
      if ($deadline <= 0.0 || is_finite($deadline) === false) {
         return;
      }

      if (isset($deadlines[$id]) === false) {
         $wasTimed = $this->timed;
         $deadlines[$id] = $deadline;
         $this->Deadlines->insert([$deadline, $flag, $id]);
         $this->timed = true;
         if ($wasTimed === false || ($this->nextDeadline > 0.0 && $deadline < $this->nextDeadline)) {
            $this->nextDeadline = $deadline;
         }

         return;
      }

      if ($deadline < $deadlines[$id]) {
         $deadlines[$id] = $deadline;
         $this->Deadlines->insert([$deadline, $flag, $id]);
         if ($this->nextDeadline > 0.0 && $deadline < $this->nextDeadline) {
            $this->nextDeadline = $deadline;
         }
         if (
            ++$this->staleDeadlines > self::SLACK
            && $this->staleDeadlines > count($this->awaitingReadDeadlines) + count($this->awaitingWriteDeadlines)
         ) {
            $this->repack();
         }
      }
   }

   /**
    * Drop one tracked awaiting-I/O deadline and compact the heap once stale entries outnumber live ones.
    *
    * @param array<int,float> $deadlines
    */
   private function forget (array &$deadlines, int $id, int $flag): void
   {
      unset($this->expiring[$flag][$id]);

      if (isset($deadlines[$id]) === false) {
         return;
      }

      $removed = $deadlines[$id];
      unset($deadlines[$id]);
      $this->timed = $this->awaitingReadDeadlines !== [] || $this->awaitingWriteDeadlines !== [];

      if ($this->timed === false) {
         $this->nextDeadline = 0.0;
         $this->Deadlines = new SplMinHeap;
         $this->staleDeadlines = 0;

         return;
      }

      if (
         ++$this->staleDeadlines > self::SLACK
         && $this->staleDeadlines > count($this->awaitingReadDeadlines) + count($this->awaitingWriteDeadlines)
      ) {
         $this->repack();

         return;
      }

      if (($this->nextDeadline === 0.0 && $this->expiring === []) || $removed === $this->nextDeadline) {
         $this->peek();
      }
   }

   /**
    * Refresh `$nextDeadline` from the min-heap top, discarding stale entries in O(1) amortized.
    */
   private function peek (): void
   {
      while ($this->Deadlines->isEmpty() === false) {
         [$deadline, $flag, $id] = $this->Deadlines->top();
         $live = $flag === Scheduler::SCHEDULE_READ
            ? ($this->awaitingReadDeadlines[$id] ?? null)
            : ($this->awaitingWriteDeadlines[$id] ?? null);
         if ($live === $deadline) {
            $this->nextDeadline = $deadline;

            return;
         }

         $this->Deadlines->extract();
         $this->staleDeadlines--;
      }

      $this->nextDeadline = 0.0;
   }

   /**
    * Rebuild the awaiting-I/O deadline heap from live entries.
    */
   private function repack (): void
   {
      $this->Deadlines = new SplMinHeap;
      $this->staleDeadlines = 0;
      foreach ($this->awaitingReadDeadlines as $id => $deadline) {
         $this->Deadlines->insert([$deadline, Scheduler::SCHEDULE_READ, $id]);
      }
      foreach ($this->awaitingWriteDeadlines as $id => $deadline) {
         $this->Deadlines->insert([$deadline, Scheduler::SCHEDULE_WRITE, $id]);
      }
      $this->nextDeadline = $this->Deadlines->isEmpty()
         ? 0.0
         : $this->Deadlines->top()[0];
   }

   /**
    * Raise the scheduled-waiter high-water mark to current occupancy.
    */
   private function weigh (): void
   {
      $parked = count($this->Fibers)
         + $this->awaited
         + $this->sleeping;

      if ($parked > $this->parked) {
         $this->parked = $parked;
      }
   }

   /**
    * Sync cached awaiting descriptor count.
    */
   private function recount (): void
   {
      $this->awaited = count($this->awaitingReads) + count($this->awaitingWrites);
   }

   /**
    * Remove descriptor `$id` from `$this->Waits[$Fiber]` so long-lived Fibers
    * never accumulate stale wait-index entries.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function unmark (Fiber $Fiber, int $id): void
   {
      $Waits = $this->Waits;
      if ($Waits === null || isSet($Waits[$Fiber]) === false) {
         return;
      }

      $locations = $Waits[$Fiber];
      if (isSet($locations[$id]) === false) {
         return;
      }

      if (count($locations) === 1) {
         unset($Waits[$Fiber]);

         return;
      }

      unset($locations[$id]);
      $Waits[$Fiber] = $locations;
   }
}
