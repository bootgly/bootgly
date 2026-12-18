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
use const SIG_DFL;
use const SIGKILL;
use const SIGSTOP;
use function array_keys;
use function constant;
use function count;
use function defined;
use function function_exists;
use function get_debug_type;
use function gettype;
use function intdiv;
use function is_finite;
use function is_float;
use function is_int;
use function is_resource;
use function max;
use function min;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function spl_object_id;
use function str_starts_with;
use function var_export;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use ReflectionFunction;
use RuntimeException;
use SplMinHeap;
use Throwable;
use TypeError;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Selector;
use Bootgly\ABI\Events\Selector\Interests;
use Bootgly\ABI\Events\Selector\Reasons;
use Bootgly\ABI\Events\Selector\Refusal;
use Bootgly\ACI\Events;
use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;


/**
 * Portable worker event loop over `ABI\Events\Selector` and `ABI\Clock`.
 *
 * Drives stream readiness, one-shot and recurring timers, synchronous POSIX
 * signal traps and Fiber scheduling without requiring a WPI server reactor.
 * Suitable for long-running CLI workers, process supervisors, queue consumers
 * and schedulers (`ABI` + `ACI` only — zero `WPI` dependency).
 */
class Watcher implements Events, Loops, Scheduler, Repeating, Signalling
{
   /**
    * Shortest recurring interval, in seconds: `repeat()` raises a shorter one
    * up to it so no interval turns the loop into a busy spin.
    */
   public const float RESOLUTION = 0.001;
   /**
    * Longest recurring interval, in seconds (about 31 years): `repeat()`
    * refuses a longer one so its nanosecond deadline stays an integer.
    */
   public const float HORIZON = 1_000_000_000.0;
   // ! Leftover heap entries tolerated before a rebuild is worth its walk
   private const int SLACK = 64;
   // ! Bounded interruptible wait when signal traps are armed (250 ms in ns)
   private const int SIGNAL_WAIT = 250_000_000;

   // * Config
   /**
    * Clock used for all deadlines and timestamps; a system Clock by default.
    */
   public private(set) Clock $Clock;
   /**
    * Whether the loop should keep running; cleared by `destroy()`.
    */
   public bool $loop = true;

   // * Metadata
   private Selector $Selector;
   private bool $PCNTL;
   private bool $entered = false;
   /** Wall-clock timestamp (`Clock::$now`) when the last `loop()` entered. */
   public private(set) float $started = 0.0;
   /** Wall-clock timestamp (`Clock::$now`) when the last `loop()` exited. */
   public private(set) float $finished = 0.0;
   /** Monotonic nanosecond stamp (`Clock::$tick`) captured on each ready wakeup. */
   public private(set) int $wakeNS = 0;
   /** Monotonic count of `destroy()` invocations on this loop. */
   public private(set) int $destructions = 0;
   // # Streams
   /** @var array<int,resource> */
   private array $reads = [];
   /** @var array<int,resource> */
   private array $writes = [];
   /** @var array<int,Closure> */
   private array $ReadCallbacks = [];
   /** @var array<int,Closure> */
   private array $WriteCallbacks = [];
   // # Timers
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
   // # Signals
   /** @var array<int,Closure> */
   private array $Handlers = [];
   /** @var array<int,callable|int> */
   private array $dispositions = [];
   private null|Closure $Trampoline = null;
   private int $dispatched = 0;
   // # Fibers
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> */
   private array $Fibers = [];
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   private array $AwaitingReads = [];
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   private array $AwaitingWrites = [];
   /** @var array<int,array<int,float>> */
   private array $awaitingReadDeadlines = [];
   /** @var array<int,array<int,float>> */
   private array $awaitingWriteDeadlines = [];
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> Fibers sleeping on a `Delay`, by Fiber object id. */
   private array $Sleepers = [];
   /** @var array<int,int> Fiber object id => the one-shot timer that wakes it. */
   private array $sleeps = [];
   private int $parkSeq = 0;
   /** @var array<int,int> Fiber object id => monotonic park generation. */
   private array $fiberSeq = [];


   /**
    * Create a portable worker loop backed by `ABI\Events\Selector`.
    *
    * @param null|Clock $Clock Injectable clock for deadlines and timestamps;
    *    defaults to the system Clock.
    */
   public function __construct (null|Clock $Clock = null)
   {
      // * Config
      $this->Clock = $Clock ?? new Clock;

      // * Metadata
      $this->Selector = new Selector($this->Clock);
      $this->PCNTL = function_exists('pcntl_signal_dispatch');
      $this->Schedule = new SplMinHeap;
   }

   /**
    * Watch a stream for read or write readiness with a callback.
    *
    * Accepts `Scheduler::SCHEDULE_READ` or `Scheduler::SCHEDULE_WRITE` and a
    * `Closure(resource):void` invoked whenever the stream is ready.
    *
    * @param resource $Socket Open stream with a selectable descriptor.
    * @param int $flag `Scheduler::SCHEDULE_READ` or `Scheduler::SCHEDULE_WRITE`.
    * @param mixed $payload `Closure(resource):void` to invoke on readiness.
    *
    * @return bool False when the flag or payload is invalid, or the Selector
    *    refuses the stream.
    */
   public function add ($Socket, int $flag, $payload): bool
   {
      // ? Only read/write flags with a Closure callback are admitted
      if (
         ($flag !== self::SCHEDULE_READ && $flag !== self::SCHEDULE_WRITE)
         || ($payload instanceof Closure) === false
      ) {
         return false;
      }

      $Interest = $flag === self::SCHEDULE_WRITE
         ? Interests::Write
         : Interests::Read;

      try {
         $this->Selector->watch($Socket, $Interest, $Socket);
      }
      catch (Refusal) {
         return false;
      }

      $id = (int) $Socket;
      if ($flag === self::SCHEDULE_WRITE) {
         $this->writes[$id] = $Socket;
         $this->WriteCallbacks[$id] = $payload;
      }
      else {
         $this->reads[$id] = $Socket;
         $this->ReadCallbacks[$id] = $payload;
      }

      // :
      return true;
   }

   /**
    * Stop watching a stream callback for read or write readiness.
    *
    * Leaves the underlying Selector watch active if Fibers are still awaiting
    * the same stream and interest.
    *
    * @param resource|closed-resource $Socket The stream given to `add()`.
    * @param int $flag `Scheduler::SCHEDULE_READ` or `Scheduler::SCHEDULE_WRITE`.
    *
    * @return bool True for valid read/write flags; false for any other flag.
    */
   public function del ($Socket, int $flag): bool
   {
      // ?
      if ($flag !== self::SCHEDULE_READ && $flag !== self::SCHEDULE_WRITE) {
         return false;
      }
      if (str_starts_with(gettype($Socket), 'resource') === false) {
         return false;
      }

      $id = (int) $Socket;
      if ($flag === self::SCHEDULE_WRITE) {
         unset($this->WriteCallbacks[$id]);
         if (isset($this->AwaitingWrites[$id]) === false) {
            unset($this->writes[$id]);
            $this->Selector->forget($Socket, Interests::Write);
         }
      }
      else {
         unset($this->ReadCallbacks[$id]);
         if (isset($this->AwaitingReads[$id]) === false) {
            unset($this->reads[$id]);
            $this->Selector->forget($Socket, Interests::Read);
         }
      }

      // :
      return true;
   }

   /**
    * Register a one-shot callback.
    *
    * A float selects a wall-clock `Clock::$now` deadline in seconds; an int
    * selects a monotonic `Clock::$tick` deadline in nanoseconds.
    *
    * @throws InvalidArgumentException On non-finite wall-clock deadlines.
    */
   public function defer (float|int $deadline, Closure $Callback): int
   {
      // ? Reject non-finite wall-clock deadlines before they enter compute()
      if (is_float($deadline) && is_finite($deadline) === false) {
         $given = var_export($deadline, true);

         throw new InvalidArgumentException(
            "A deferred wall-clock deadline must be a finite timestamp: {$given} given."
         );
      }

      $ID = ++$this->timer;

      // ?: Monotonic deadlines are integer nanoseconds; wall-clock are float seconds.
      if (is_int($deadline)) {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Callback,
         ];

         return $ID;
      }

      $this->Timers[$ID] = [
         'deadline' => $deadline,
         'Callback' => $Callback,
      ];

      // :
      return $ID;
   }

   /**
    * Register a recurring callback on a fixed monotonic grid (`Repeating`).
    *
    * @param float $interval Seconds between runs; below `RESOLUTION` it is
    *    raised up to it.
    * @param Closure(int):void $Callback Invoked with the monotonic nanosecond
    *    grid instant the run was due at.
    * @param float $slack Optional wakeup-coalescing slack in seconds.
    *
    * @throws InvalidArgumentException On invalid interval or slack.
    *
    * @return int The timer id, for `cancel()`.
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
      $step = (int) ($period * 1_000_000_000);
      $deadline = $this->Clock->tick + $step;

      // ? Slack aligns the first run to a shared multiple on the loop's clock
      if ($slack > 0.0) {
         $quantum = (int) (min($period, max(self::RESOLUTION, $slack)) * 1_000_000_000);
         $remainder = $deadline % $quantum;
         if ($remainder < 0) {
            $remainder += $quantum;
         }
         $deadline += ($quantum - $remainder) % $quantum;
      }

      $ID = ++$this->timer;
      $this->Repeaters[$ID] = [
         'deadline' => $deadline,
         'interval' => $step,
         'Callback' => $Callback,
      ];
      $this->Schedule->insert([$deadline, $ID]);

      // :
      return $ID;
   }

   /**
    * Cancel a one-shot (`defer()`) or recurring (`repeat()`) timer.
    */
   public function cancel (int $ID): bool
   {
      // ?
      if (
         isset($this->Timers[$ID]) === false
         && isset($this->MonotonicTimers[$ID]) === false
         && isset($this->Repeaters[$ID]) === false
      ) {
         return false;
      }

      unset($this->Timers[$ID], $this->MonotonicTimers[$ID]);

      if (isset($this->Repeaters[$ID])) {
         unset($this->Repeaters[$ID]);

         if ($this->Repeaters === []) {
            $this->Schedule = new SplMinHeap;
            $this->stale = 0;
         }
         else if (++$this->stale > self::SLACK && $this->stale > count($this->Repeaters)) {
            $this->compact();
         }
      }

      // :
      return true;
   }

   /**
    * Run a handler on this loop each time the process receives a signal.
    *
    * @param int $signal Catchable POSIX signal number.
    * @param Closure(int):void $Handler Receives the signal number on the loop.
    *
    * @throws InvalidArgumentException On uncatchable or out-of-range signals.
    * @throws LogicException When pcntl is unavailable, another loop holds the
    *    signal, or the previous disposition cannot be restored.
    */
   public function trap (int $signal, Closure $Handler): void
   {
      // ?
      if (
         function_exists('pcntl_signal') === false
         || function_exists('pcntl_signal_get_handler') === false
      ) {
         throw new LogicException('The pcntl extension is required to trap signals.');
      }

      // ? Only a signal a process may catch
      if (
         $signal < 1 || $signal === SIGKILL || $signal === SIGSTOP
         || (
            $signal > 31
            && (
               defined('SIGRTMIN') === false
               || $signal < constant('SIGRTMIN')
               || $signal > constant('SIGRTMAX')
            )
         )
      ) {
         throw new InvalidArgumentException("Signal {$signal} cannot be trapped.");
      }

      $Trampoline = $this->Trampoline ??= $this->relay(...);

      // @ Install once per signal, or re-install if replaced externally
      $current = pcntl_signal_get_handler($signal);
      if ($current !== $Trampoline) {
         // ? Signals belong to the process: only one Signalling loop holds each at a time
         if ($current instanceof Closure) {
            $Holder = (new ReflectionFunction($current))->getClosureThis();
            if ($Holder instanceof self && $Holder !== $this && $Holder->Trampoline === $current) {
               if (isset($Holder->Handlers[$signal])) {
                  throw new LogicException(
                     "Signal {$signal} is trapped by another loop of this process."
                  );
               }

               $current = SIG_DFL;
            }
            else if ($Holder instanceof Signalling && $Holder !== $this) {
               throw new LogicException(
                  "Signal {$signal} is trapped by another loop of this process."
               );
            }
         }

         // ? Ensure the existing handler is restorable on untrap()
         if (is_int($current) === false) {
            try {
               Closure::fromCallable($current);
            }
            catch (TypeError) {
               throw new LogicException(
                  "Signal {$signal} has a handler this loop could not put back."
               );
            }
         }

         $this->dispositions[$signal] = $current;
         $this->Handlers[$signal] = $Handler;
         if (@pcntl_signal($signal, $Trampoline, false) === false) {
            unset($this->dispositions[$signal], $this->Handlers[$signal]);

            throw new InvalidArgumentException("Signal {$signal} could not be trapped.");
         }

         return;
      }

      $this->dispositions[$signal] ??= SIG_DFL;
      $this->Handlers[$signal] = $Handler;
   }

   /**
    * Release a trapped signal, restoring its previous disposition.
    */
   public function untrap (int $signal): bool
   {
      // ?
      if (isset($this->Handlers[$signal]) === false) {
         return false;
      }

      if (
         function_exists('pcntl_signal_get_handler')
         && function_exists('pcntl_signal')
         && pcntl_signal_get_handler($signal) === $this->Trampoline
      ) {
         pcntl_signal($signal, $this->dispositions[$signal], false);
      }

      unset($this->Handlers[$signal], $this->dispositions[$signal]);

      // :
      return true;
   }

   /**
    * Schedule a suspended Fiber for resumption on this loop.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param mixed $value Suspended value: stream resource, `Readiness`, `Delay`, `DETACH`, or tick value.
    * @param int $flag `SCHEDULE_READ` or `SCHEDULE_WRITE` for stream resources.
    */
   public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
   {
      $FiberID = spl_object_id($Fiber);

      // ? Withdraw any prior seat first so each Fiber occupies at most one
      //   wait seat under `$this->fiberSeq`
      if (isset($this->fiberSeq[$FiberID])) {
         $this->withdraw($Fiber);
      }

      if ($Fiber->isSuspended() === false || $value === self::DETACH) {
         return false;
      }

      $queued = $this->queue($Fiber, $value, $flag);
      if ($queued === true) {
         return true;
      }
      if ($queued === false) {
         return $this->advance(
            $Fiber,
            new RuntimeException('Fiber I/O resource failed selector admission.'),
            rejecting: true,
            silent: true
         );
      }

      $this->Fibers[$FiberID] = $Fiber;
      $this->fiberSeq[$FiberID] = ++$this->parkSeq;

      // :
      return true;
   }

   /**
    * Deliver a Throwable at the suspension point of one parked Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function interrupt (Fiber $Fiber, Throwable $Throwable): bool
   {
      // ? Always withdraw any stale seat even when the Fiber was terminated externally
      $withdrawn = $this->withdraw($Fiber);
      if ($Fiber->isSuspended() === false || $withdrawn === false) {
         return false;
      }

      $this->advance($Fiber, $Throwable);

      // :
      return true;
   }

   /**
    * Run the event loop until `destroy()` is called or nothing remains to wait on.
    *
    * @throws LogicException When called reentrantly while already looping.
    * @throws Refusal When the underlying Selector fails fatally.
    */
   public function loop (): void
   {
      // ? A nested loop() is never legal
      if ($this->entered) {
         throw new LogicException('The event loop is not reentrant.');
      }

      $this->entered = true;
      $this->started = $this->Clock->now;

      try {
         // @@
         while ($this->loop) {
            // @ Top-of-pass signal dispatch, between callbacks
            if ($this->PCNTL) {
               pcntl_signal_dispatch();
            }
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }

            // @ Due timers and timed I/O Fiber expirations
            $this->tick();
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }

            // @ Tick-based Fibers
            if ($this->Fibers !== []) {
               $this->step();
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
            }

            // ! Compute next wait deadline (0 if tick Fibers remain; null if unbounded)
            $deadline = $this->Fibers !== []
               ? 0
               : $this->compute();

            $watching = $this->Selector->reads !== [] || $this->Selector->writes !== [];
            if ($watching === false && $deadline === null && $this->Handlers === []) {
               break;
            }

            // ? Bound any wait while signal traps are armed so a signal arriving
            //   in the narrow pre-wait window can never stall indefinitely
            if ($this->Handlers !== []) {
               $signalCap = $this->Clock->tick + self::SIGNAL_WAIT;
               if ($deadline === null || $deadline > $signalCap) {
                  $deadline = $signalCap;
               }
            }

            // @ Final synchronous signal flush immediately before blocking
            if ($this->PCNTL) {
               $before = $this->dispatched;
               pcntl_signal_dispatch();
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
               if ($this->dispatched !== $before) {
                  // ? Re-enter immediately when no streams are watched; otherwise poll
                  //   non-blockingly so continuous signals never starve ready stream I/O
                  if ($this->Selector->reads === [] && $this->Selector->writes === []) {
                     continue;
                  }

                  $deadline = 0;
               }
            }

            // @ Block until readiness, deadline or signal interruption
            try {
               $ready = $this->Selector->wait($deadline);
            }
            catch (Refusal $Refusal) {
               if ($Refusal->Reason === Reasons::Closed) {
                  $this->prune($Refusal->streams);
                  Throwables::notify($Refusal, [
                     'origin' => 'loop.selector',
                     'streams' => $Refusal->streams,
                  ]);

                  continue;
               }
               if ($Refusal->Reason === Reasons::Empty) {
                  break;
               }

               throw $Refusal;
            }

            // @ Dispatch signals right away when one interrupted the wait
            if ($this->Selector->interrupted && $this->PCNTL) {
               pcntl_signal_dispatch();
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
            }

            if ($ready === 0) {
               continue;
            }

            // @ Dispatch ready streams
            $this->wakeNS = $this->Clock->tick;
            $this->dispatch();
         }
      }
      finally {
         $this->entered = false;
         $this->finished = $this->Clock->now;
      }
   }

   /**
    * Stop the loop, clear every watched stream, timer and Fiber, and restore
    * every signal disposition trapped on this loop.
    */
   public function destroy (): void
   {
      $this->loop = false;
      $this->destructions++;

      // # Signals — restore every trapped disposition before releasing Fibers
      //   so a throwing Fiber destructor/finally can never leak signal traps
      foreach (array_keys($this->Handlers) as $signal) {
         $this->untrap($signal);
      }

      // # Streams
      $this->reads = [];
      $this->writes = [];
      $this->ReadCallbacks = [];
      $this->WriteCallbacks = [];
      $this->Selector = new Selector($this->Clock);

      // # Timers
      $this->Timers = [];
      $this->MonotonicTimers = [];
      $this->Repeaters = [];
      $this->Schedule = new SplMinHeap;
      $this->stale = 0;

      // # Fibers — detach from loop state first, then drop individually under containment
      $Parked = [];
      foreach ($this->Fibers as $Fiber) {
         $Parked[] = $Fiber;
      }
      foreach ($this->AwaitingReads as $Waiters) {
         foreach ($Waiters as $Fiber) {
            $Parked[] = $Fiber;
         }
      }
      foreach ($this->AwaitingWrites as $Waiters) {
         foreach ($Waiters as $Fiber) {
            $Parked[] = $Fiber;
         }
      }
      foreach ($this->Sleepers as $Fiber) {
         $Parked[] = $Fiber;
      }

      $this->Fibers = [];
      $this->Sleepers = [];
      $this->sleeps = [];
      $this->AwaitingReads = [];
      $this->AwaitingWrites = [];
      $this->awaitingReadDeadlines = [];
      $this->awaitingWriteDeadlines = [];
      $this->fiberSeq = [];

      // ! Release loop locals so `$Parked[$index]` holds the sole reference when dropped inside try/catch
      unset($Fiber, $Waiters);

      foreach (array_keys($Parked) as $index) {
         try {
            unset($Parked[$index]);
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown (dropping a suspended Fiber runs its finally block, which may throw)
            Throwables::notify($Throwable, ['origin' => 'loop.destroy']);
         }
      }
   }

   // ---

   /**
    * Trampoline installed with `pcntl_signal()` for every signal trapped on this loop.
    */
   private function relay (int $signal): void
   {
      $Handler = $this->Handlers[$signal] ?? null;
      // ? Externally restored stale trampoline: reset to default
      if ($Handler === null) {
         if (
            function_exists('pcntl_signal_get_handler')
            && function_exists('pcntl_signal')
            && pcntl_signal_get_handler($signal) === $this->Trampoline
         ) {
            pcntl_signal($signal, SIG_DFL);
         }

         return;
      }

      $this->dispatched++;

      try {
         $Handler($signal);
      }
      catch (Throwable $Throwable) {
         // @ Report and keep draining pending signals
         Throwables::notify($Throwable, ['origin' => 'loop.signal', 'signal' => $signal]);
      }
   }

   /**
    * Fire due one-shot/recurring timers and expire timed Fiber I/O waits.
    */
   private function tick (): void
   {
      // ? Fast path when no timer or Fiber deadline is armed
      if (
         $this->Timers === []
         && $this->MonotonicTimers === []
         && $this->Repeaters === []
         && $this->awaitingReadDeadlines === []
         && $this->awaitingWriteDeadlines === []
      ) {
         return;
      }

      // # Wall-clock one-shot timers
      if ($this->Timers !== []) {
         $now = $this->Clock->now;
         $due = [];
         foreach ($this->Timers as $ID => $Timer) {
            if ($Timer['deadline'] <= $now) {
               $due[] = $ID;
            }
         }
         foreach ($due as $ID) {
            $Timer = $this->Timers[$ID] ?? null;
            if ($Timer === null) {
               continue;
            }

            unset($this->Timers[$ID]);
            try {
               ($Timer['Callback'])();
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.defer', 'id' => $ID]);
            }
            if ($this->loop === false) {
               return;
            }
         }
      }

      // # Monotonic one-shot timers
      if ($this->MonotonicTimers !== []) {
         $tick = $this->Clock->tick;
         $due = [];
         foreach ($this->MonotonicTimers as $ID => $Timer) {
            if ($Timer['deadline'] <= $tick) {
               $due[] = $ID;
            }
         }
         foreach ($due as $ID) {
            $Timer = $this->MonotonicTimers[$ID] ?? null;
            if ($Timer === null) {
               continue;
            }

            unset($this->MonotonicTimers[$ID]);
            try {
               ($Timer['Callback'])();
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.defer', 'id' => $ID]);
            }
            if ($this->loop === false) {
               return;
            }
         }
      }

      // # Recurring timers (monotonic fixed grid)
      if ($this->Repeaters !== []) {
         $this->pulse($this->Clock->tick);
         if ($this->loop === false) {
            return;
         }
      }

      // # Timed Fiber I/O waits
      if ($this->awaitingReadDeadlines !== [] || $this->awaitingWriteDeadlines !== []) {
         $now = $this->Clock->now;
         $this->expire(
            $this->AwaitingReads,
            $this->ReadCallbacks,
            $this->reads,
            $this->awaitingReadDeadlines,
            $now,
            Interests::Read
         );
         if ($this->loop === false) {
            return;
         }
         $this->expire(
            $this->AwaitingWrites,
            $this->WriteCallbacks,
            $this->writes,
            $this->awaitingWriteDeadlines,
            $now,
            Interests::Write
         );
      }
   }

   /**
    * Run every recurring callback due at `$now` once and advance its grid point.
    */
   private function pulse (int $now): void
   {
      // @@
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         if ($deadline > $now) {
            break;
         }
         $this->Schedule->extract();

         // ? Cancelled before its turn
         $Repeater = $this->Repeaters[$ID] ?? null;
         if ($Repeater === null) {
            $this->stale--;

            continue;
         }

         $due = $deadline;

         // @ Commit next grid point before invoking callback (missed points skipped)
         $interval = $Repeater['interval'];
         $deadline += $interval;
         if ($deadline <= $now) {
            $deadline += $interval * (intdiv($now - $deadline, $interval) + 1);
         }
         $this->Repeaters[$ID]['deadline'] = $deadline;
         $this->Schedule->insert([$deadline, $ID]);

         try {
            ($Repeater['Callback'])($due);
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => $ID]);
         }
         if ($this->loop === false) {
            return;
         }
      }
   }

   /**
    * Compute the nearest monotonic nanosecond deadline across all active timers
    * and timed Fiber waits, or `null` when nothing is timed.
    */
   private function compute (): null|int
   {
      $nearest = null;

      // # Monotonic one-shot timers
      foreach ($this->MonotonicTimers as $Timer) {
         if ($nearest === null || $Timer['deadline'] < $nearest) {
            $nearest = $Timer['deadline'];
         }
      }

      // # Recurring timers
      if ($this->Repeaters !== []) {
         $next = $this->peek();
         if ($next < PHP_INT_MAX && ($nearest === null || $next < $nearest)) {
            $nearest = $next;
         }
      }

      // # Wall-clock timers and Fiber deadlines — project remaining delta onto monotonic tick
      $wall = null;
      foreach ($this->Timers as $Timer) {
         if ($wall === null || $Timer['deadline'] < $wall) {
            $wall = $Timer['deadline'];
         }
      }
      foreach ($this->awaitingReadDeadlines as $perFiber) {
         foreach ($perFiber as $deadline) {
            if ($deadline > 0.0 && ($wall === null || $deadline < $wall)) {
               $wall = $deadline;
            }
         }
      }
      foreach ($this->awaitingWriteDeadlines as $perFiber) {
         foreach ($perFiber as $deadline) {
            if ($deadline > 0.0 && ($wall === null || $deadline < $wall)) {
               $wall = $deadline;
            }
         }
      }
      if ($wall !== null) {
         $remaining = max(0.0, $wall - $this->Clock->now);
         $delta = $remaining >= self::HORIZON
            ? (int) (self::HORIZON * 1_000_000_000)
            : (int) ($remaining * 1_000_000_000);
         $projected = $this->Clock->tick + $delta;
         if ($nearest === null || $projected < $nearest) {
            $nearest = $projected;
         }
      }

      // :
      return $nearest;
   }

   /**
    * Peek at the nearest live recurring deadline, shedding cancelled heap tops.
    */
   private function peek (): int
   {
      // @@
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         if (isset($this->Repeaters[$ID])) {
            return $deadline;
         }

         $this->Schedule->extract();
         $this->stale--;
      }

      // :
      return PHP_INT_MAX;
   }

   /**
    * Rebuild the recurring schedule heap from live repeaters.
    */
   private function compact (): void
   {
      $this->Schedule = new SplMinHeap;
      $this->stale = 0;

      // @@
      foreach ($this->Repeaters as $ID => $Repeater) {
         $this->Schedule->insert([$Repeater['deadline'], $ID]);
      }
   }

   /**
    * Resume one pass of tick-based Fibers.
    */
   private function step (): void
   {
      $batch = [];
      foreach ($this->Fibers as $FiberID => $Parked) {
         $batch[$FiberID] = $this->fiberSeq[$FiberID] ?? 0;
      }

      // @@ Pop one Fiber at a time by park generation so pausing preserves siblings
      //    and an interrupted/re-parked sibling is never resumed twice in one pass
      foreach ($batch as $FiberID => $expectedSeq) {
         if ($this->loop === false) {
            break;
         }
         if (($this->fiberSeq[$FiberID] ?? null) !== $expectedSeq) {
            continue;
         }
         $Fiber = $this->Fibers[$FiberID] ?? null;
         if ($Fiber === null) {
            continue;
         }

         unset($this->Fibers[$FiberID], $this->fiberSeq[$FiberID]);
         if ($Fiber->isSuspended()) {
            $this->advance($Fiber);
         }
      }
   }

   /**
    * Dispatch every stream marked ready by the last `Selector::wait()`.
    */
   private function dispatch (): void
   {
      $Readable = $this->Selector->readable;
      $Writable = $this->Selector->writable;

      // @@ Readable streams
      foreach ($Readable as $id => $Stream) {
         if ($this->loop === false) {
            return;
         }

         if (isset($this->AwaitingReads[$id])) {
            $batch = [];
            foreach ($this->AwaitingReads[$id] as $FiberID => $Parked) {
               $batch[$FiberID] = $this->fiberSeq[$FiberID] ?? 0;
            }

            foreach ($batch as $FiberID => $expectedSeq) {
               if ($this->loop === false) {
                  return;
               }
               if (($this->fiberSeq[$FiberID] ?? null) !== $expectedSeq) {
                  continue;
               }
               $Fiber = $this->AwaitingReads[$id][$FiberID] ?? null;
               if ($Fiber === null) {
                  continue;
               }

               unset(
                  $this->AwaitingReads[$id][$FiberID],
                  $this->awaitingReadDeadlines[$id][$FiberID],
                  $this->fiberSeq[$FiberID]
               );
               if (($this->awaitingReadDeadlines[$id] ?? []) === []) {
                  unset($this->awaitingReadDeadlines[$id]);
               }
               if ($this->AwaitingReads[$id] === []) {
                  unset($this->AwaitingReads[$id]);
                  $this->release($id, Interests::Read);
               }

               if ($Fiber->isSuspended()) {
                  $this->advance($Fiber);
               }
            }
         }

         $Callback = $this->ReadCallbacks[$id] ?? null;
         if ($Callback !== null && $this->loop) {
            try {
               $Callback($Stream);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.read', 'stream' => $id]);
            }
         }
      }

      // @@ Writable streams
      foreach ($Writable as $id => $Stream) {
         if ($this->loop === false) {
            return;
         }

         if (isset($this->AwaitingWrites[$id])) {
            $batch = [];
            foreach ($this->AwaitingWrites[$id] as $FiberID => $Parked) {
               $batch[$FiberID] = $this->fiberSeq[$FiberID] ?? 0;
            }

            foreach ($batch as $FiberID => $expectedSeq) {
               if ($this->loop === false) {
                  return;
               }
               if (($this->fiberSeq[$FiberID] ?? null) !== $expectedSeq) {
                  continue;
               }
               $Fiber = $this->AwaitingWrites[$id][$FiberID] ?? null;
               if ($Fiber === null) {
                  continue;
               }

               unset(
                  $this->AwaitingWrites[$id][$FiberID],
                  $this->awaitingWriteDeadlines[$id][$FiberID],
                  $this->fiberSeq[$FiberID]
               );
               if (($this->awaitingWriteDeadlines[$id] ?? []) === []) {
                  unset($this->awaitingWriteDeadlines[$id]);
               }
               if ($this->AwaitingWrites[$id] === []) {
                  unset($this->AwaitingWrites[$id]);
                  $this->release($id, Interests::Write);
               }

               if ($Fiber->isSuspended()) {
                  $this->advance($Fiber);
               }
            }
         }

         $Callback = $this->WriteCallbacks[$id] ?? null;
         if ($Callback !== null && $this->loop) {
            try {
               $Callback($Stream);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.write', 'stream' => $id]);
            }
         }
      }
   }

   /**
    * Resume or throw into one Fiber, re-scheduling its next suspended value.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when the Fiber was re-scheduled; false when it terminated, detached or was dropped.
    */
   private function advance (
      Fiber $Fiber,
      null|Throwable $Throwable = null,
      bool $rejecting = false,
      bool $silent = false
   ): bool
   {
      $destructions = $this->destructions;

      try {
         $value = $Throwable === null
            ? $Fiber->resume()
            : $Fiber->throw($Throwable);
      }
      catch (Throwable $Uncaught) {
         if ($silent === false || $Uncaught !== $Throwable) {
            Throwables::notify($Uncaught, ['origin' => 'loop.fiber']);
         }

         return false;
      }

      // ? Do not re-seat a Fiber onto a loop destroyed while it was running
      if ($this->destructions !== $destructions || $Fiber->isSuspended() === false || $value === self::DETACH) {
         return false;
      }

      $queued = $this->queue($Fiber, $value);
      if ($queued === true) {
         return true;
      }
      if ($queued === null) {
         $FiberID = spl_object_id($Fiber);
         $this->Fibers[$FiberID] = $Fiber;
         $this->fiberSeq[$FiberID] = ++$this->parkSeq;

         return true;
      }

      // ? Explicit I/O wait refused: deliver RuntimeException once into the Fiber
      if ($rejecting === false) {
         return $this->advance(
            $Fiber,
            new RuntimeException('Fiber I/O resource failed selector admission.'),
            rejecting: true,
            silent: false
         );
      }

      // :
      return false;
   }

   /**
    * Register a Fiber for I/O readiness when `$value` is a stream or `Readiness`,
    * or for a timer wait when it is a `Delay`.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return null|bool `true` when queued on I/O or asleep, `false` when I/O
    *    admission was refused, `null` when `$value` is neither (tick-based).
    */
   private function queue (Fiber $Fiber, mixed $value, int $flag = self::SCHEDULE_READ): null|bool
   {
      // ? A timer wait, armed on this loop's own monotonic clock
      if ($value instanceof Delay) {
         return $this->sleep($Fiber, $value);
      }

      $Socket = null;
      $deadline = 0.0;
      $readiness = $value instanceof Readiness;

      if ($readiness) {
         $Socket = $value->socket;
         $flag = $value->flag;
         $deadline = is_finite($value->deadline) ? $value->deadline : 0.0;
      }
      else if (is_resource($value)) {
         $Socket = $value;
      }
      else if (get_debug_type($value) === 'resource (closed)') {
         return false;
      }

      // ?: Not an I/O readiness request
      if ($readiness === false && $Socket === null) {
         return null;
      }
      if (is_resource($Socket) === false) {
         return false;
      }

      if ($flag !== self::SCHEDULE_READ && $flag !== self::SCHEDULE_WRITE) {
         return false;
      }

      $Interest = $flag === self::SCHEDULE_WRITE
         ? Interests::Write
         : Interests::Read;

      try {
         $this->Selector->watch($Socket, $Interest, $Socket);
      }
      catch (Refusal) {
         return false;
      }

      $id = (int) $Socket;
      $FiberID = spl_object_id($Fiber);
      if ($flag === self::SCHEDULE_WRITE) {
         $this->writes[$id] = $Socket;
         $this->AwaitingWrites[$id][$FiberID] = $Fiber;
         if ($deadline > 0.0) {
            $this->awaitingWriteDeadlines[$id][$FiberID] = $deadline;
         }
         else {
            unset($this->awaitingWriteDeadlines[$id][$FiberID]);
            if (($this->awaitingWriteDeadlines[$id] ?? []) === []) {
               unset($this->awaitingWriteDeadlines[$id]);
            }
         }
      }
      else {
         $this->reads[$id] = $Socket;
         $this->AwaitingReads[$id][$FiberID] = $Fiber;
         if ($deadline > 0.0) {
            $this->awaitingReadDeadlines[$id][$FiberID] = $deadline;
         }
         else {
            unset($this->awaitingReadDeadlines[$id][$FiberID]);
            if (($this->awaitingReadDeadlines[$id] ?? []) === []) {
               unset($this->awaitingReadDeadlines[$id]);
            }
         }
      }

      $this->fiberSeq[$FiberID] = ++$this->parkSeq;

      // :
      return true;
   }

   /**
    * Park a Fiber until its `Delay` elapses on this loop's monotonic clock.
    *
    * The sleeper seat holds the Fiber; the one-shot timer only carries its
    * id and park generation, so a withdrawn sleeper leaves nothing behind.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function sleep (Fiber $Fiber, Delay $Delay): bool
   {
      $FiberID = spl_object_id($Fiber);
      $seq = ++$this->parkSeq;

      $this->Sleepers[$FiberID] = $Fiber;
      $this->fiberSeq[$FiberID] = $seq;
      $this->sleeps[$FiberID] = $this->defer(
         $Delay->offset($this->Clock->tick),
         function () use ($FiberID, $seq): void {
            $this->wake($FiberID, $seq);
         }
      );

      // :
      return true;
   }

   /**
    * Move a sleeper whose `Delay` elapsed onto the tick queue: the pass that
    * fired its timer resumes it.
    */
   private function wake (int $FiberID, int $seq): void
   {
      // ? Withdrawn, interrupted or seated elsewhere since it fell asleep
      $Fiber = $this->Sleepers[$FiberID] ?? null;
      if ($Fiber === null || ($this->fiberSeq[$FiberID] ?? null) !== $seq) {
         return;
      }

      unset($this->Sleepers[$FiberID], $this->sleeps[$FiberID]);
      $this->Fibers[$FiberID] = $Fiber;
      $this->fiberSeq[$FiberID] = ++$this->parkSeq;
   }

   /**
    * Remove a Fiber from every wait seat it occupies.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool Whether the Fiber was parked under this loop.
    */
   private function withdraw (Fiber $Fiber): bool
   {
      $FiberID = spl_object_id($Fiber);
      $found = false;

      if (isset($this->Fibers[$FiberID])) {
         unset($this->Fibers[$FiberID]);
         $found = true;
      }

      // ? A sleeper: its timer goes with its seat
      if (isset($this->Sleepers[$FiberID])) {
         $timer = $this->sleeps[$FiberID];
         unset($this->Sleepers[$FiberID], $this->sleeps[$FiberID]);
         $this->cancel($timer);
         $found = true;
      }

      foreach ($this->AwaitingReads as $id => $Waiters) {
         if (isset($Waiters[$FiberID])) {
            unset($this->AwaitingReads[$id][$FiberID], $this->awaitingReadDeadlines[$id][$FiberID]);
            if (($this->awaitingReadDeadlines[$id] ?? []) === []) {
               unset($this->awaitingReadDeadlines[$id]);
            }
            if ($this->AwaitingReads[$id] === []) {
               unset($this->AwaitingReads[$id]);
               $this->release($id, Interests::Read);
            }
            $found = true;
         }
      }

      foreach ($this->AwaitingWrites as $id => $Waiters) {
         if (isset($Waiters[$FiberID])) {
            unset($this->AwaitingWrites[$id][$FiberID], $this->awaitingWriteDeadlines[$id][$FiberID]);
            if (($this->awaitingWriteDeadlines[$id] ?? []) === []) {
               unset($this->awaitingWriteDeadlines[$id]);
            }
            if ($this->AwaitingWrites[$id] === []) {
               unset($this->AwaitingWrites[$id]);
               $this->release($id, Interests::Write);
            }
            $found = true;
         }
      }

      if ($found) {
         unset($this->fiberSeq[$FiberID]);
      }

      // :
      return $found;
   }

   /**
    * Expire timed Fiber I/O waits whose wall-clock deadline has elapsed.
    *
    * @param array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> $Awaiting
    * @param array<int,Closure> $Callbacks
    * @param array<int,resource> $streams
    * @param array<int,array<int,float>> $deadlines
    */
   private function expire (
      array &$Awaiting,
      array &$Callbacks,
      array &$streams,
      array &$deadlines,
      float $now,
      Interests $Interest
   ): void
   {
      $expired = [];
      foreach ($deadlines as $id => $perFiber) {
         foreach ($perFiber as $FiberID => $deadline) {
            if ($deadline > 0.0 && $deadline <= $now) {
               $expired[$id][$FiberID] = $this->fiberSeq[$FiberID] ?? 0;
            }
         }
      }

      // ?:
      if ($expired === []) {
         return;
      }

      foreach ($expired as $id => $batch) {
         foreach ($batch as $FiberID => $expectedSeq) {
            if ($this->loop === false) {
               return;
            }
            // ? Skip if an earlier Fiber in this batch already withdrew/re-parked this sibling
            if (($this->fiberSeq[$FiberID] ?? null) !== $expectedSeq) {
               continue;
            }

            $Fiber = $Awaiting[$id][$FiberID] ?? null;
            unset($Awaiting[$id][$FiberID], $deadlines[$id][$FiberID], $this->fiberSeq[$FiberID]);
            if (($deadlines[$id] ?? []) === []) {
               unset($deadlines[$id]);
            }
            if (($Awaiting[$id] ?? []) === []) {
               unset($Awaiting[$id]);
               if (isset($Callbacks[$id]) === false && isset($streams[$id])) {
                  $this->Selector->forget($streams[$id], $Interest);
                  unset($streams[$id]);
               }
            }

            if ($Fiber !== null && $Fiber->isSuspended()) {
               $this->advance($Fiber);
            }
         }
      }
   }

   /**
    * Forget a stream from Selector when neither callbacks nor Fibers watch it.
    */
   private function release (int $id, Interests $Interest): void
   {
      if ($Interest === Interests::Write) {
         if (isset($this->WriteCallbacks[$id]) === false && isset($this->AwaitingWrites[$id]) === false) {
            if (isset($this->writes[$id])) {
               $this->Selector->forget($this->writes[$id], Interests::Write);
               unset($this->writes[$id]);
            }
         }
      }
      else {
         if (isset($this->ReadCallbacks[$id]) === false && isset($this->AwaitingReads[$id]) === false) {
            if (isset($this->reads[$id])) {
               $this->Selector->forget($this->reads[$id], Interests::Read);
               unset($this->reads[$id]);
            }
         }
      }
   }

   /**
    * Drop streams that were closed externally and already dropped by Selector,
    * moving any suspended awaiting Fibers back to tick scheduling so they wake
    * and observe closure.
    *
    * @param array<int> $ids
    */
   private function prune (array $ids): void
   {
      // @@
      foreach ($ids as $id) {
         foreach ($this->AwaitingReads[$id] ?? [] as $FiberID => $Fiber) {
            if ($Fiber->isSuspended()) {
               $this->Fibers[$FiberID] = $Fiber;
               $this->fiberSeq[$FiberID] = ++$this->parkSeq;
            }
            else {
               unset($this->fiberSeq[$FiberID]);
            }
         }
         foreach ($this->AwaitingWrites[$id] ?? [] as $FiberID => $Fiber) {
            if ($Fiber->isSuspended()) {
               $this->Fibers[$FiberID] = $Fiber;
               $this->fiberSeq[$FiberID] = ++$this->parkSeq;
            }
            else {
               unset($this->fiberSeq[$FiberID]);
            }
         }

         unset(
            $this->reads[$id],
            $this->writes[$id],
            $this->ReadCallbacks[$id],
            $this->WriteCallbacks[$id],
            $this->AwaitingReads[$id],
            $this->AwaitingWrites[$id],
            $this->awaitingReadDeadlines[$id],
            $this->awaitingWriteDeadlines[$id]
         );
      }
   }
}
