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


use const PHP_INT_MAX;
use const SIG_DFL;
use const SIGKILL;
use const SIGSTOP;
use function array_key_last;
use function array_keys;
use function array_shift;
use function constant;
use function count;
use function defined;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function get_debug_type;
use function hrtime;
use function in_array;
use function intdiv;
use function is_array;
use function is_finite;
use function is_int;
use function is_resource;
use function is_string;
use function max;
use function microtime;
use function min;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function sleep;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function stream_select;
use function strtolower;
use function usleep;
use function var_export;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SplMinHeap;
use Throwable;
use TypeError;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Cancelling;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Events\Signalling\Trampolines;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Capacity;


class Select implements Events, Loops, Scheduler, Cancelling, Repeating, Signalling, Capacity
{
   /**
    * Entries each descriptor table admits (reads, writes) — shared by client
    * sockets and the Fibers awaiting their dependencies.
    */
   public const int CAPACITY = 1000;
   /**
    * Shortest recurring interval, in seconds: `repeat()` raises a shorter one
    * up to it, so no interval can turn the reactor into a busy loop.
    */
   public const float RESOLUTION = 0.001;
   /**
    * Longest recurring interval, in seconds (about 31 years): `repeat()`
    * refuses a longer one — its nanosecond deadline must stay an integer.
    */
   public const float HORIZON = 1_000_000_000.0;
   // ! Leftover heap entries tolerated before a rebuild is worth its walk
   private const int SLACK = 64;

   // * Config
   public Connections $Connections;

   public bool $loop = true;

   // * Data
   // # Sockets
   /** @var array<int,resource> */
   protected array $reads = [];
   /** @var array<int,resource> */
   protected array $writes = [];

   // * Metadata
   /** Reentrancy tripwire: a nested loop() shares one shutdown key and would
    * silently kill the outer loop; stays latched if loop() exits by exception. */
   private bool $entered = false;
   // # Events
   // Client/Server
   /** @var array<int,mixed> */
   private array $connecting = [];
   /** Round-robin cursor across simultaneously ready listeners (prevents starvation under saturation). */
   private int $listenerCursor = 0;
   // Package
   /** @var array<int,mixed> */
   private array $reading = [];
   /** @var array<int,mixed> */
   private array $writing = [];
   // # Async
   // Tick-based (resumed every iteration)
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> */
   private array $Fibers = [];
   /** @var array<int,array{Enter:Closure,Leave:Closure,Token:null|Cancellation}> */
   private array $Bindings = [];
   // # Where each Fiber entered the queues below, so evicting one generation
   //   costs its own entries instead of a sweep of every parked waiter.
   //   Deliberately a SUPERSET: an entry consumed by readiness dispatch,
   //   expiry or release leaves its location behind, which costs one lookup
   //   and is dropped with the rest. It is never a subset — `queue()` and
   //   `park()` are the only writers of the queues they describe. Weak keys
   //   so a collected Fiber needs no bookkeeping and an id cannot be reused.
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,array<int,true>> */
   private null|WeakMap $Waits = null;
   /** @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,array<int,true>> */
   private null|WeakMap $Ticks = null;
   // # Evicted generations awaiting release outside every queue walk. A
   //   parked Fiber whose last reference drops is destroyed on the spot and
   //   PHP unwinds it through its finally blocks right there — user code in
   //   the middle of reactor bookkeeping. evict() seats the Fiber here
   //   instead and reap() releases it at the safe point.
   /** @var array<int,Fiber<mixed,mixed,mixed,mixed>> */
   private array $Graveyard = [];
   // I/O-bound (resumed when stream_select signals readiness)
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   private array $awaitingReads = [];
   /** @var array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> */
   private array $awaitingWrites = [];
   /** @var array<int,float> */
   private array $awaitingReadDeadlines = [];
   /** @var array<int,float> */
   private array $awaitingWriteDeadlines = [];
   /**
    * The most scheduled waiters this reactor has held at once — the tick
    * queue plus one entry per awaited descriptor.
    *
    * Deferred work competes with client connections for the same selector
    * budget, so this is the share of the descriptor cap (CAPACITY) the application
    * takes, and the population every reactor-wide operation walks. An
    * instantaneous count says nothing (a sample almost always lands between
    * waits); only the peak states which regime a workload actually reached.
    */
   public private(set) int $parked = 0;
   /** @var array<int,array{deadline:float,Callback:Closure}> */
   private array $Timers = [];
   /** @var array<int,array{deadline:int,Callback:Closure}> */
   private array $MonotonicTimers = [];
   // # Recurring callbacks (monotonic nanoseconds). Each one keeps the next
   //   point of its own grid; `$Schedule` orders those points as a min-heap
   //   of `[deadline, id]`, so a pass pops what is due instead of walking the
   //   set — its cost follows the timers that run, never the ones that wait.
   //   A stopped timer leaves its entry behind, dropped when it surfaces;
   //   `$stale` counts those, and the heap is rebuilt once they outnumber
   //   the timers alive.
   /** @var array<int,array{deadline:int,interval:int,Callback:Closure}> */
   private array $Repeaters = [];
   /** @var SplMinHeap<array{int,int}> */
   private SplMinHeap $Schedule;
   private int $stale = 0;
   private int $timer = 0;
   // # Signals trapped on this loop. One trampoline, created by the first
   //   `trap()`, is what the process holds for each of them: it looks the
   //   handler up when the signal is dispatched, so a handler replaced or
   //   released meanwhile is never run. `$dispositions` keeps what each
   //   signal did before this loop trapped it, for `untrap()` to put back.
   /** @var array<int,Closure> */
   private array $Handlers = [];
   /** @var array<int,callable|int> */
   private array $dispositions = [];
   /** @var array<int,true> */
   private array $untrapping = [];
   private null|Closure $Trampoline = null;
   // # Backend
   // @ Consecutive false selector returns. A timeout is not a failure.
   private int $failures = 0;
   // # Loop
   // ! Reusable reactor: assigned on every loop() entry/exit (never readonly)
   public float $started = 0.0;
   public float $finished = 0.0;
   /**
    * One monotonic stamp per dispatching select() wakeup — every socket
    * dispatched in that wakeup became ready before this instant, so hot read
    * callbacks may reuse it instead of paying one clock syscall per socket.
    */
   public private(set) int $wakeNS = 0;
   /**
    * Descriptors this loop can watch at once: `CAPACITY` entries per table.
    */
   public int $capacity {
      get => self::CAPACITY;
   }


   public function __construct (Connections &$Connections)
   {
      $this->Connections = $Connections;
      $this->Schedule = new SplMinHeap;
   }

   /**
    * Check that one new resource is representable by this select backend.
    *
    * PHP resource IDs are not OS descriptor numbers, and an array-count cap
    * cannot detect an FD at or above the build's FD_SETSIZE. Probe the exact
    * resource once before persistent admission. Resources already present in
    * any selector set were validated on their first admission.
    *
    * A flag this loop does not dispatch — `EVENT_EXCEPT` among them — is
    * never representable.
    *
    * @param resource $Socket
    */
   protected function check ($Socket, int $flag): bool
   {
      // ? Nothing here dispatches this flag: admitting it would only make
      //   the wait return for a condition no callback consumes
      if (
         $flag !== self::EVENT_CONNECT
         && $flag !== self::EVENT_READ
         && $flag !== self::EVENT_WRITE
      ) {
         return false;
      }

      $id = (int) $Socket;
      if (
         isset($this->reads[$id])
         || isset($this->writes[$id])
      ) {
         return true;
      }

      for ($attempt = 0; $attempt < 2; $attempt++) {
         $read = [];
         $write = [];
         $except = null;
         if ($flag === self::EVENT_WRITE) {
            $write[] = $Socket;
         }
         else {
            $read[] = $Socket;
         }

         try {
            $selected = @stream_select($read, $write, $except, 0, 0);
         }
         catch (Throwable) {
            $selected = false;
         }
         if ($selected !== false) {
            return true;
         }

         // ? A signal can race even a zero-time probe: retry once with
         //   fresh arrays before rejecting a valid descriptor. Nothing is
         //   dispatched from inside an admission — the signal stays queued
         //   for the dispatch point of the pass (`loop()`), so no handler
         //   runs in the middle of the callback that is adding a socket.
      }

      return false;
   }

   /**
    * Add a socket to the event loop.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    * @param mixed $payload
    *
    * @return bool Whether the socket is now watched. False when its table is
    *    full, when the descriptor cannot be selected, and for any other
    *    flag — `EVENT_EXCEPT` among them: this loop dispatches no exceptional
    *    condition, and waiting on one nobody consumes would wake it forever.
    */
   public function add ($Socket, int $flag, mixed $payload): bool
   {
      switch ($flag) {
         // Client/Server
         case self::EVENT_CONNECT:
            $id = (int) $Socket;

            // System call select exceeded the maximum number of connections 1024.
            if (
               isset($this->reads[$id]) === false
               && (
                  count($this->reads) >= self::CAPACITY
                  || $this->check($Socket, $flag) === false
               )
            ) {
               return false;
            }

            $this->reads[$id] = $Socket;

            $this->connecting[$id] = $payload;

            return true;
         // Package
         case self::EVENT_READ:
            $id = (int) $Socket;

            // System call select exceeded the maximum number of connections 1024.
            if (
               isset($this->reads[$id]) === false
               && (
                  count($this->reads) >= self::CAPACITY
                  || $this->check($Socket, $flag) === false
               )
            ) {
               return false;
            }

            $this->reads[$id] = $Socket;

            $this->reading[$id] = $payload;

            return true;
         case self::EVENT_WRITE:
            $id = (int) $Socket;

            // System call select exceeded the maximum number of connections 1024.
            if (
               isset($this->writes[$id]) === false
               && (
                  count($this->writes) >= self::CAPACITY
                  || $this->check($Socket, $flag) === false
               )
            ) {
               return false;
            }

            $this->writes[$id] = $Socket;

            $this->writing[$id] = $payload;

            return true;
      }

      return false;
   }
   /**
    * Remove a socket from the event loop.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    *
    * @return bool True for `EVENT_CONNECT`, `EVENT_READ` and `EVENT_WRITE`,
    *    whether or not the socket was watched. False for any other flag —
    *    `EVENT_EXCEPT` among them — which `add()` never admits.
    */
   public function del ($Socket, int $flag): bool
   {
      switch ($flag) {
         // Client/Server
         case self::EVENT_CONNECT:
            $id = (int) $Socket;

            unset($this->connecting[$id]);
            unset($this->reads[$id]);
            $this->release($this->awaitingReads, $this->awaitingReadDeadlines, $id);

            return true;
         // Package
         case self::EVENT_READ:
            $id = (int) $Socket;

            unset($this->reading[$id]);
            unset($this->reads[$id]);
            $this->release($this->awaitingReads, $this->awaitingReadDeadlines, $id);

            return true;
         case self::EVENT_WRITE:
            $id = (int) $Socket;

            unset($this->writing[$id]);
            unset($this->writes[$id]);
            $this->release($this->awaitingWrites, $this->awaitingWriteDeadlines, $id);

            return true;
      }

      return false;
   }

   /**
    * Register a one-shot callback. The clock domain is selected by type:
    * a float is a wall-clock `microtime(true)` deadline in seconds; an int
    * is a monotonic `hrtime(true)` deadline in nanoseconds.
    */
   public function defer (float|int $deadline, Closure $Callback): int
   {
      $ID = ++$this->timer;

      // ?: Monotonic deadlines are integer nanoseconds; wall-clock are float seconds.
      if (is_int($deadline)) {
         $this->MonotonicTimers[$ID] = [
            'deadline' => $deadline,
            'Callback' => $Callback
         ];

         return $ID;
      }

      $this->Timers[$ID] = [
         'deadline' => $deadline,
         'Callback' => $Callback
      ];

      return $ID;
   }

   /**
    * Register a callback that runs every `$interval` seconds until cancelled.
    *
    * The schedule is a fixed grid on the monotonic clock, anchored here: run
    * `k` is due at `registration + k × interval`. A run reached late still
    * runs once — the grid points that passed meanwhile are skipped, never
    * replayed as a burst. The nearest recurring deadline bounds the selector
    * wait, so an idle reactor wakes for it on time. The deadlines are kept in
    * a heap: a pass costs what is due, however many timers are waiting.
    *
    * With a `$slack` the first run moves up to the next multiple of the slack
    * on the loop's clock, and the grid starts there: timers that name the
    * same slack start on shared instants and share one wakeup, where each
    * would otherwise wake the reactor on its own, and keep sharing them when
    * their interval is a whole multiple of the slack.
    *
    * Each run receives the instant it was due at — the grid point, in
    * monotonic `hrtime(true)` nanoseconds — so a callback can measure how
    * late the loop reached it.
    *
    * The id shares the id space of `defer()` and is cancelled with `cancel()`,
    * also from inside a callback (its own or another one's). A callback that
    * throws is reported through `Throwables::notify()` with
    * `['origin' => 'loop.repeat', 'id' => $ID]` and keeps its schedule.
    *
    * @param float $interval Seconds between runs; below `RESOLUTION` it is
    *    raised up to it.
    * @param Closure(int):void $Callback Runs on the loop, outside any Fiber,
    *    with the monotonic nanosecond instant the run was due at.
    * @param float $slack Seconds the first run may be late, never early, to
    *    share its wakeups; zero keeps the grid anchored at registration.
    *    Below `RESOLUTION` it is raised up to it, above the interval it is
    *    the interval.
    *
    * @throws InvalidArgumentException When the interval is zero, negative,
    *    not a number, infinite or longer than `HORIZON`, or the slack is
    *    negative, not a number or infinite.
    *
    * @return int The timer id, for `cancel()`.
    */
   public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int
   {
      // ? `is_finite()` refuses NAN and both infinities
      if (is_finite($interval) === false || $interval <= 0.0 || $interval > self::HORIZON) {
         // ! `var_export()`: PHP 8.5 warns when NAN is coerced to a string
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
      $interval = (int) ($period * 1_000_000_000);
      $deadline = (int) hrtime(true) + $interval;
      // ? Slack: the grid starts on the next point every timer of the same
      //   slack shares, so they come due together. Bounded by the interval
      //   before it becomes an integer: no finite slack overflows one
      if ($slack > 0.0) {
         $quantum = (int) (min($period, max(self::RESOLUTION, $slack)) * 1_000_000_000);
         $deadline += ($quantum - $deadline % $quantum) % $quantum;
      }

      $ID = ++$this->timer;
      $this->Repeaters[$ID] = [
         'deadline' => $deadline,
         'interval' => $interval,
         'Callback' => $Callback
      ];
      $this->Schedule->insert([$deadline, $ID]);

      return $ID;
   }

   /** Cancel a one-shot callback before it fires, or stop a recurring one. */
   public function cancel (int $ID): bool
   {
      if (
         isset($this->Timers[$ID]) === false
         && isset($this->MonotonicTimers[$ID]) === false
         && isset($this->Repeaters[$ID]) === false
      ) {
         return false;
      }
      unset($this->Timers[$ID]);
      unset($this->MonotonicTimers[$ID]);
      // ? A recurring timer leaves its heap entry behind: `peek()` and
      //   `pulse()` drop it when it surfaces, so the reactor never wakes for
      //   it. The leftovers are bounded — gone with the last timer, rebuilt
      //   away once they outnumber the timers alive.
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

      return true;
   }

   /**
    * Run a handler on the loop each time the process receives a signal.
    *
    * The loop dispatches signals at two points, both between callbacks: the
    * top of each pass, before the timers, and right after a wait that a
    * signal interrupted. Dispatch is PHP's own (`pcntl_signal_dispatch()`),
    * process-wide: handlers installed outside the loop — `pcntl_signal()`,
    * `Process\Signals`, the static `Timer` — run at the same points, trapped
    * signal or not. The loop cannot defer what PHP delivers elsewhere: with
    * asynchronous signals on (`pcntl_async_signals(true)`), or when a
    * callback calls `pcntl_signal_dispatch()` itself, a handler runs there.
    *
    * One handler per signal: trapping a signal again replaces its handler.
    * The first trap of a signal installs this loop's trampoline for it
    * (system calls are not restarted, so a signal wakes a blocked wait) and
    * records what the signal did before; `untrap()` and `destroy()` put that
    * back. Nothing is installed, changed or restored for a signal this loop
    * never trapped. A trap made before a fork is copied into the child, with
    * the loop and the process disposition alike.
    *
    * A loop that trapped a signal must be `destroy()`ed — or the signal
    * `untrap()`ped — before it is dropped: the process's handler table keeps
    * the loop alive, its handler keeps running, and another loop's `trap()`
    * of that signal is refused.
    *
    * What the signal did before is what PHP reports, and PHP knows only the
    * handlers it installed itself: a signal the process inherited as
    * ignored (`nohup`, a launcher's `trap ''`) reads as the default action,
    * so it takes its default action once released — ignore it again with
    * `pcntl_signal($signal, SIG_IGN)` after `untrap()` when that matters.
    *
    * A handler that throws is reported through `Throwables::notify()` with
    * `['origin' => 'loop.signal', 'signal' => $signal]` and the loop goes on:
    * the other signals pending in the same dispatch still run.
    *
    * @param int $signal The signal number.
    * @param Closure(int):void $Handler Receives the signal number. Runs on
    *    the loop, outside any Fiber.
    *
    * @throws InvalidArgumentException When the signal is `SIGKILL`,
    *    `SIGSTOP` or not a signal a process may catch.
    * @throws LogicException When another loop of this process holds the
    *    signal, or when the handler installed for it is one this loop could
    *    not put back (a callable only its own class may call).
    */
   public function trap (int $signal, Closure $Handler): void
   {
      // ? Only a signal a process may catch — PHP dies on the others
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

      if (isset($this->untrapping[$signal])) {
         throw new LogicException("Signal {$signal} is being released by this loop.");
      }

      $Trampoline = $this->Trampoline ??= $this->relay(...);

      // @ Install — once per signal, and again if something replaced it
      // ! Validate outside gc_disable() so any E_DEPRECATED error handler runs
      //   with GC enabled, then re-read and commit atomically under gc_disable()
      //   retrying if the OS handler changed during validation
      for ($attempt = 0; $attempt < 8; $attempt++) {
         $current = null;
         $saved = SIG_DFL;
         $Retry = null;
         $Installed = null;
         $Validated = null;
         $OldDisposition = null;
         $OldHandler = null;
         $committed = false;
         try {
            $current = pcntl_signal_get_handler($signal);
            if ($current !== $Trampoline) {
               $saved = $current;
               // ? Signals belong to the process: one loop holds each at a time
               if ($current instanceof Closure) {
                  $held = Trampolines::inspect($current, $this, $signal);
                  if ($held === true) {
                     throw new LogicException(
                        "Signal {$signal} is trapped by another loop of this process."
                     );
                  }
                  if ($held === false) {
                     // ? That loop released the signal and other code put its
                     //   trampoline back: nothing older is known
                     $saved = SIG_DFL;
                  }
               }
               // ? What is installed must be something this loop can put back — a
               //   callable only its own class may call is not
               if (is_int($saved) === false) {
                  try {
                     $Validated = Closure::fromCallable($saved);
                  }
                  catch (TypeError) {
                     throw new LogicException(
                        "Signal {$signal} has a handler this loop could not put back."
                     );
                  }
               }
            }

            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               if (isset($this->untrapping[$signal])) {
                  throw new LogicException("Signal {$signal} is being released by this loop.");
               }
               $live = pcntl_signal_get_handler($signal);
               if ($live !== $current) {
                  $Retry = $live;
                  $live = null;
               }
               else if ($current !== $Trampoline) {
                  $live = null;
                  if ($current instanceof Closure) {
                     $held = Trampolines::inspect($current, $this, $signal);
                     if ($held === true) {
                        throw new LogicException(
                           "Signal {$signal} is trapped by another loop of this process."
                        );
                     }
                     if ($held === false) {
                        $saved = SIG_DFL;
                     }
                  }
                  $Installed = $current;
                  $OldDisposition = $this->dispositions[$signal] ?? null;
                  $OldHandler = $this->Handlers[$signal] ?? null;
                  $this->dispositions[$signal] = $saved;
                  $this->Handlers[$signal] = $Handler;
                  Trampolines::claim($Trampoline, $this, $signal);
                  pcntl_signal($signal, $Trampoline, false);
                  $committed = true;
               }
               else {
                  $live = null;
                  // ? The trampoline is installed and this loop holds no handler for the
                  //   signal: other code put it back after this loop released the signal
                  //   (a save and restore around the release) — nothing older is known
                  $OldHandler = $this->Handlers[$signal] ?? null;
                  $this->dispositions[$signal] ??= SIG_DFL;
                  $this->Handlers[$signal] = $Handler;
                  Trampolines::claim($Trampoline, $this, $signal);
                  $committed = true;
               }
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
            }
         }
         finally {
            try {
               $Retry = null;
            }
            finally {
               try {
                  $Validated = null;
               }
               finally {
                  try {
                     $Installed = null;
                  }
                  finally {
                     try {
                        $current = null;
                     }
                     finally {
                        try {
                           $saved = SIG_DFL;
                        }
                        finally {
                           try {
                              $OldDisposition = null;
                           }
                           finally {
                              $OldHandler = null;
                           }
                        }
                     }
                  }
               }
            }
         }

         if ($committed) {
            return;
         }
      }

      throw new LogicException("Signal {$signal} changed concurrently during trap().");
   }
   /**
    * Release a signal this loop trapped.
    *
    * The signal goes back to what it did when this loop trapped it — the
    * handler installed then (system calls not restarted), or the default
    * action — unless something replaced this loop's trampoline since: that
    * newer handler is left alone. A signal still pending reaches whatever
    * handles it after the release; when that is the default action or an
    * ignore, PHP drops it.
    *
    * @param int $signal The signal number.
    *
    * @return bool Whether this loop held the signal.
    */
   public function untrap (int $signal): bool
   {
      if (isset($this->Handlers[$signal]) === false || isset($this->untrapping[$signal])) {
         return false;
      }

      // ? Only while this loop's trampoline is still the one installed —
      //   restore the saved OS disposition before detaching loop state and
      //   Trampolines (re-enabling GC around pcntl_signal() only for legacy
      //   relative/colon dispositions that may emit E_DEPRECATED)
      $Installed = null;
      $OldHandler = null;
      $OldDisposition = null;
      try {
         $gc = false;
         $keepGcOff = false;
         try {
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $Installed = pcntl_signal_get_handler($signal);
            $OldDisposition = $this->dispositions[$signal];
            $restore = $Installed === $this->Trampoline;
            // ? Only legacy relative/colon callables can emit E_DEPRECATED in pcntl_signal():
            //   re-enable GC before pcntl_signal() for those so any error handler runs
            //   with GC enabled while preserving restore-before-drop order
            $lower = is_string($OldDisposition) ? strtolower($OldDisposition) : '';
            $legacy = (
               $lower !== ''
               && (
                  str_starts_with($lower, 'self::')
                  || str_starts_with($lower, 'parent::')
                  || str_starts_with($lower, 'static::')
               )
            )
            || (
               is_array($OldDisposition)
               && (
                  str_contains($OldDisposition[1], '::')
                  || (is_string($OldDisposition[0]) && in_array(strtolower($OldDisposition[0]), ['self', 'parent', 'static'], true))
               )
            );

            try {
               $this->untrapping[$signal] = true;
               if ($restore && $legacy) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               else {
                  $keepGcOff = $gc;
               }
               if ($restore) {
                  pcntl_signal($signal, $OldDisposition, false);
               }
            }
            finally {
               if ($keepGcOff === false) {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
               }
               $OldHandler = $this->Handlers[$signal];
               unset($this->Handlers[$signal], $this->dispositions[$signal]);
               unset($this->untrapping[$signal]);
               Trampolines::release($this->Trampoline, $signal);
            }
         }
         finally {
            if ($gc) {
               gc_enable();
            }
         }
      }
      finally {
         try {
            $Installed = null;
         }
         finally {
            try {
               $OldHandler = null;
            }
            finally {
               $OldDisposition = null;
            }
         }
      }

      return true;
   }
   /**
    * The trampoline the process holds for every signal trapped on this loop.
    */
   private function relay (int $signal): void
   {
      $Handler = $this->Handlers[$signal] ?? null;
      // ? No handler: other code put this trampoline back after the loop
      //   released the signal. The signal goes back to its default action
      //   instead of being swallowed from now on, and the process stops
      //   holding this loop
      if ($Handler === null) {
         if (pcntl_signal_get_handler($signal) === $this->Trampoline) {
            pcntl_signal($signal, SIG_DFL);
         }

         return;
      }

      try {
         $Handler($signal);
      }
      catch (Throwable $Throwable) {
         // @ Reported, and the dispatch goes on: PHP stops draining its
         //   signal queue at a handler that throws, so one failing handler
         //   would otherwise hold back every other pending signal
         //   (`notify()` contains its own reporters)
         Throwables::notify($Throwable, ['origin' => 'loop.signal', 'signal' => $signal]);
      }
   }

   /**
    * Start the event loop (Fiber-scheduled).
    *
    * @return void
    */
   public function loop (): void
   {
      // ? A nested loop() is never legal — fail loud instead of wedging the host
      if ($this->entered) {
         throw new LogicException('The event loop is not reentrant.');
      }
      $this->entered = true;

      $this->started = microtime(true);

      $Connections = $this->Connections;
      $Acceptor = $Connections instanceof Acceptor ? $Connections : null;

      while (true) {
         if (!$this->loop) {
            break;
         }

         // @ Signals — one process-wide dispatch per pass, never skipped:
         //   the handlers trapped on this loop (`trap()`) and the ones
         //   installed outside it run here alike, between callbacks
         pcntl_signal_dispatch();
         $wait = $this->tick();
         // ? A signal handler or a timer callback may have stopped the loop
         if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
            break;
         }

         // @ Resume tick-based Fibers (no I/O association)
         if ($this->Fibers) {
            // ! Capture every queued generation before the first callback.
            //   One Fiber may terminalize another later entry in this batch.
            $Generations = $this->capture($this->Fibers);
            foreach ($Generations as $id => $Generation) {
               $Fiber = $Generation['Fiber'];
               $Token = $Generation['Token'];

               // ! The binding owns one exact pooled-Fiber generation. A
               //   terminal generation must never execute or be requeued.
               if ($Token?->check() === true) {
                  $this->evict($Fiber, $Token);

                  continue;
               }

               if ($Fiber->isSuspended()) {
                  $value = $this->Bindings === []
                     ? $Fiber->resume()
                     : $this->advance($Fiber);

                  // ? Resumed user code may have settled the captured token.
                  if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
                     $this->evict($Fiber, $Token);

                     continue;
                  }

                  // ? Pooled Fiber parked itself (job finished) — drop it
                  //   from the tick queue, never resume it without a job
                  if ($value === self::DETACH) {
                     unset($this->Fibers[$id]);
                     $this->evict($Fiber, $Token);

                     continue;
                  }

                  // @ Convert to I/O-awaiting if Fiber suspended with readiness
                  if (!$Fiber->isTerminated()) {
                     $queued = $this->queue($Fiber, $value);
                     // ? A handler delivered inside the admission may settle the token.
                     if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
                        $this->evict($Fiber, $Token);

                        continue;
                     }
                     if ($queued === true) {
                        unset($this->Fibers[$id]);

                        continue;
                     }
                     if ($queued === false) {
                        unset($this->Fibers[$id]);
                        $this->reject($Fiber);

                        continue;
                     }
                  }
               }

               if ($Fiber->isTerminated()) {
                  unset($this->Fibers[$id]);
                  $this->evict($Fiber, $Token);
               }
            }
            // ! Batch temporaries outlive the walk until overwritten by the
            //   next batch — a generation evicted by a sibling in this batch
            //   would stay referenced here past reap().
            unset($Generations, $Generation, $Fiber, $Token);

            $wait = $this->tick();
         }

         // @ Safe point: no queue is being walked, and the selector sets are
         //   built AFTER it, so a finally that adds or removes a descriptor
         //   is honored by this very wakeup.
         while ($this->Graveyard !== []) {
            $this->reap();

            // ! An unwinding finally may arm or shorten a one-shot: the wait
            //   computed before it is stale for this very select(). A timer
            //   fired here may bury another generation — drain again.
            $wait = $this->tick();
         }

         // ! `stream_select()` takes each set by reference and rewrites it with
         //   the ready subset, so every non-null set is separated and rebuilt
         //   on every wakeup. An HTTP worker registers writes only under
         //   backpressure: passing null for an empty set skips its copy and
         //   its fd_set marshalling entirely (the parameters are `?array`).
         //   No exceptional condition is ever waited on (`add()` refuses it).
         $read = $this->reads;
         $write = $this->writes ?: null;
         $except = null;

         if ($read || $write) {
            try {
               // @ Non-blocking poll if Fibers are suspended, otherwise block
               $timeout = $this->Fibers ? 0 : null;
               $microseconds = null;

               if ($timeout === null && $wait !== null) {
                  $remaining = max(0.0, $wait);
                  $timeout = (int) $remaining;
                  $microseconds = (int) (($remaining - $timeout) * 1_000_000);
               }

               // Waits for read / write events.
               $streams = $microseconds === null
                  ? @stream_select($read, $write, $except, $timeout)
                  : @stream_select($read, $write, $except, $timeout, $microseconds);
            }
            catch (Throwable) {
               $streams = false;
            }
         }
         else {
            if ($this->Fibers) {
               continue;
            }

            // @ Keep timer precision even when no sockets are registered.
            //   The historical one-second idle sleep remains the upper bound.
            if ($wait !== null && $wait < 1.0) {
               usleep((int) (max(0.0, $wait) * 1_000_000));
            }
            else {
               sleep(1);
            }

            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }

            continue;
         }

         if ($streams === false) {
            // ? A handled signal — a trapped one, the alarm of an application
            //   `Timer` — interrupts the blocking select. PHP reports that
            //   and an invalid descriptor set as the same `false`, so
            //   dispatch the signal and immediately probe the current
            //   persistent sets without blocking.
            pcntl_signal_dispatch();
            // ? A descriptor closed while still registered fails every select()
            //   of the set — a dependency session torn down by one Fiber's
            //   withdrawal while another still awaits its socket. Drop the
            //   dead ones before probing instead of recycling the worker.
            $this->sweep();
            // ! Same null-for-empty shape as the main call above, so both
            //   paths hand the dispatch below identically-typed sets.
            $read = $this->reads;
            $write = $this->writes ?: null;
            $except = null;
            if ($read || $write) {
               try {
                  $streams = @stream_select($read, $write, $except, 0, 0);
               }
               catch (Throwable) {
                  $streams = false;
               }
            }
            else {
               $streams = 0;
            }

            if ($streams === false) {
               $this->failures++;
               $this->tick();

               // ! The immediate retry proved that this was not merely the
               //   expected alarm interruption. Back off before retrying and
               //   recycle a persistently invalid worker instead of hot-spin.
               usleep(min(100_000, 1_000 << min(6, $this->failures - 1)));
               if ($this->failures >= 3) {
                  throw new RuntimeException(
                     'stream_select failed on the admitted event set.'
                  );
               }

               continue;
            }
         }
         $this->failures = 0;

         if ($streams === 0) {
            $this->tick();

            continue;
         }

         // ! One wakeup stamp for the whole dispatch below (see $wakeNS).
         $this->wakeNS = (int) hrtime(true);

         // @ Dispatch (direct call — Fibers are created by handlers when needed)
         if ($read) {
            $multiListener = count($this->connecting) > 1;
            $ReadyListeners = [];

            foreach ($read as $Socket) {
               $id = (int) $Socket;

               // @ Resume I/O-awaiting Fiber (stream is now readable)
               if ( isSet($this->awaitingReads[$id]) ) {
                  $Fibers = $this->awaitingReads[$id];

                  unset($this->awaitingReads[$id]);
                  unset($this->awaitingReadDeadlines[$id]);
                  if (
                     isSet($this->reading[$id]) === false
                     && isSet($this->connecting[$id]) === false
                  ) {
                     unset($this->reads[$id]);
                  }

                  foreach ($this->capture($Fibers) as $Generation) {
                     $this->resume(
                        $Generation['Fiber'],
                        $Generation['Token'],
                     );
                  }
                  unset($Fibers, $Generation);

                  // ? The same descriptor may also belong to a persistent
                  //   listener/package. Resume waiters and dispatch that base
                  //   owner during this already-observed readiness wakeup.
                  if (
                     isSet($this->reading[$id]) === false
                     && isSet($this->connecting[$id]) === false
                  ) {
                     continue;
                  }
               }

               // @ Select action
               if ( isSet($this->connecting[$id]) ) {
                  if ($multiListener) {
                     $ReadyListeners[] = $Socket;
                  }
                  else if ($Acceptor !== null) {
                     $Acceptor->receive($Socket);
                  }
                  else {
                     $Connections->connect();
                  }

                  continue;
               }

               // ! One lookup, by value: `??` treats a null payload as absent
               //   exactly like the isSet() it replaces, and the local is only
               //   ever a call receiver — a `&` binding would convert the slot
               //   into a permanent reference for the connection's whole life.
               /** @var null|Connections\Packages $Package */
               $Package = $this->reading[$id] ?? null;
               if ($Package !== null) {
                  $Package->reading($Socket);
               }
            }

            // @ Round-robin ready listeners across ticks so a flooded listener
            //   cannot starve siblings under worker capacity/handshake pressure,
            //   and divide the pass's accept budget across simultaneously ready
            //   listeners. Filter against `$this->connecting` before computing
            //   `$readyCount` so listeners unregistered during the read pass
            //   never skew `$share`/`$remaining` or skip `$i === 0`.
            if ($ReadyListeners !== []) {
               if (count($ReadyListeners) === 1) {
                  $Ready = $ReadyListeners[0];
                  if (isSet($this->connecting[(int) $Ready])) {
                     if ($Acceptor !== null) {
                        $Acceptor->receive($Ready);
                     }
                     else {
                        $Connections->connect();
                     }
                  }
               }
               else {
                  $ActiveListeners = [];
                  foreach ($ReadyListeners as $Candidate) {
                     if (isSet($this->connecting[(int) $Candidate])) {
                        $ActiveListeners[] = $Candidate;
                     }
                  }
                  $readyCount = count($ActiveListeners);
                  if ($readyCount === 1) {
                     if ($Acceptor !== null) {
                        $Acceptor->receive($ActiveListeners[0]);
                     }
                     else {
                        $Connections->connect();
                     }
                  }
                  else if ($readyCount > 1) {
                     $start = $this->listenerCursor % $readyCount;
                     $this->listenerCursor = ($this->listenerCursor + 1) & 0x3FFFFFFF;
                     for ($i = 0; $i < $readyCount; $i++) {
                        $Ready = $ActiveListeners[($start + $i) % $readyCount];
                        if (isSet($this->connecting[(int) $Ready]) === false) {
                           continue;
                        }
                        if ($Acceptor !== null) {
                           $Acceptor->receive(
                              $Ready,
                              $readyCount,
                              $readyCount - $i,
                              $i === 0 ? $ActiveListeners : []
                           );
                        }
                        else {
                           $Connections->connect();
                        }
                     }
                  }
               }
            }
         }

         if ($write) {
            foreach ($write as $Socket) {
               $id = (int) $Socket;

               // @ Resume I/O-awaiting Fiber (stream is now writable)
               if ( isSet($this->awaitingWrites[$id]) ) {
                  $Fibers = $this->awaitingWrites[$id];

                  unset($this->awaitingWrites[$id]);
                  unset($this->awaitingWriteDeadlines[$id]);
                  if (isSet($this->writing[$id]) === false) {
                     unset($this->writes[$id]);
                  }

                  foreach ($this->capture($Fibers) as $Generation) {
                     $this->resume(
                        $Generation['Fiber'],
                        $Generation['Token'],
                     );
                  }
                  unset($Fibers, $Generation);

                  if (isSet($this->writing[$id]) === false) {
                     continue;
                  }
               }

               // ! Same single-lookup, by-value shape as the read dispatch.
               /** @var null|Connections\Packages $Package */
               $Package = $this->writing[$id] ?? null;
               if ($Package !== null) {
                  $Package->writing($Socket);
               }
            }
         }
      }

      // @ Whatever the last dispatch evicted is released before the caller
      //   regains control
      $this->reap();

      $this->entered = false;
      $this->finished = microtime(true);
   }

   /**
    * Schedule a suspended Fiber for resumption in the event loop.
    *
    * When $value is a stream resource, the Fiber becomes read I/O-bound:
    * it is registered in stream_select() and only resumed when readable.
    * When $value is a Readiness object, the Fiber becomes read/write I/O-bound
    * according to Readiness::$flag.
    * Other suspended values are tick-based: resumed every iteration.
    *
    * @param Fiber<mixed, mixed, mixed, mixed> $Fiber
    * @param mixed $value The suspended value from Fiber::start() or resume().
    *
    * @return bool False when an explicit I/O wait cannot be admitted.
    *    Rejection is delivered into the suspended Fiber so its normal
    *    exception/finally path can terminate without poisoning the reactor.
    */
   public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      $Token = $Binding['Token'] ?? null;

      if ($Token?->check() === true) {
         $this->evict($Fiber, $Token);

         return false;
      }

      if ($Fiber->isTerminated() || $value === self::DETACH) {
         if ($Fiber->isTerminated()) {
            $Token?->cancel();
         }
         $this->evict($Fiber, $Token);

         return false;
      }

      // @ I/O-bound: register socket in stream_select + map to Fiber
      $queued = $this->queue($Fiber, $value, $flag);
      // ? A handler delivered inside the admission may settle the captured token.
      if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
         $this->evict($Fiber, $Token);

         return false;
      }
      if ($queued === true) {
         return true;
      }
      if ($queued === false) {
         return $this->reject($Fiber);
      }

      // @ Tick-based: resume every iteration
      $this->park($Fiber);

      // :
      return true;
   }

   /**
    * Bind callbacks around every scheduled execution segment of a Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function bind (Fiber $Fiber, Closure $Enter, Closure $Leave): void
   {
      $FiberID = spl_object_id($Fiber);
      $Token = Cancellation::fetch($Fiber);
      $this->Bindings[$FiberID] = [
         'Enter' => $Enter,
         'Leave' => $Leave,
         'Token' => $Token,
      ];

      if ($Token === null) {
         return;
      }

      // ! Keep the token observer from retaining a pooled Fiber after every
      //   external owner alias is gone. Identity is checked again by evict()
      //   so a late old-generation observer cannot remove a reused Fiber.
      $Reference = WeakReference::create($Fiber);
      $Token->observe(function (
         Cancellation $Observed,
         bool $cancelled,
      ) use ($Reference, $Token): void {
         if ($Observed !== $Token) {
            return;
         }

         $Fiber = $Reference->get();
         if ($Fiber !== null) {
            $this->evict($Fiber, $Token);
         }
      });
   }

   /**
    * Remember one awaiting-queue location for a Fiber's current generation.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function mark (Fiber $Fiber, int $id): void
   {
      $Waits = $this->Waits ??= new WeakMap;

      $locations = $Waits[$Fiber] ?? [];
      $locations[$id] = true;
      $Waits[$Fiber] = $locations;
   }

   /**
    * Deliver a Throwable at the suspension point of one scheduled Fiber.
    *
    * The Fiber leaves every wait seat it occupies and is resumed with
    * `Fiber::throw()` inside its execution-segment binding; whatever it
    * suspends with next is queued again. Its generation stays untouched, so
    * its own catch/finally may still select an outcome. A terminal generation
    * is never resumed: it is evicted instead.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when the Throwable was delivered; false when the Fiber
    *    is not parked under this scheduler (running, terminated, detached, or
    *    bound to an already terminal generation).
    */
   public function interrupt (Fiber $Fiber, Throwable $Throwable): bool
   {
      $Binding = $this->Bindings[spl_object_id($Fiber)] ?? null;
      $Token = $Binding['Token'] ?? null;

      // ? A terminal generation is never resumed — evict instead of delivering
      if ($Token?->check() === true) {
         $this->evict($Fiber, $Token);

         return false;
      }
      // ? Only a Fiber this reactor seated has a suspension point of ours:
      //   running, terminated and pooled (detached) Fibers hold no seat
      if ($Fiber->isSuspended() === false || $this->withdraw($Fiber) === false) {
         return false;
      }

      $this->deliver($Fiber, $Throwable);

      // :
      return true;
   }

   /**
    * Queue one Fiber for tick-based resumption, remembering where it landed.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function park (Fiber $Fiber): void
   {
      $this->Fibers[] = $Fiber;

      $Ticks = $this->Ticks ??= new WeakMap;

      $indexes = $Ticks[$Fiber] ?? [];
      $indexes[array_key_last($this->Fibers)] = true;
      $Ticks[$Fiber] = $indexes;

      $this->weigh();
   }

   /**
    * Raise the scheduled-waiter high-water mark to the current occupancy.
    *
    * Three O(1) counts on the admission path only. A worker that defers
    * nothing never reaches it — `schedule()` is the sole caller's caller —
    * so the plaintext path pays nothing for it.
    */
   private function weigh (): void
   {
      $parked = count($this->Fibers)
         + count($this->awaitingReads)
         + count($this->awaitingWrites);

      if ($parked > $this->parked) {
         $this->parked = $parked;
      }
   }

   /**
    * Evict one exact scheduled generation from every reactor queue.
    *
    * The token identity guard is essential for pooled Fibers: cancellation
    * from an earlier generation must not remove the same Fiber after it has
    * been rebound to a new response. Persistent socket owners are retained
    * when their last transient Fiber waiter is removed.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function evict (Fiber $Fiber, null|Cancellation $Token): bool
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      if ($Binding === null) {
         if ($Token === null) {
            return false;
         }

         // ? A selector-admission callback may settle this generation after
         //   queue() begins but before it appends the waiter. Settlement
         //   unpublishes the weak alias and its observer removes the binding;
         //   the terminal captured token still owns that late queue entry.
         //   Conversely, a different current alias proves that the pooled
         //   Fiber has already been rebound and must remain untouched.
         $Current = Cancellation::fetch($Fiber);
         if (
            ($Current !== null && $Current !== $Token)
            || ($Current === null && $Token->check() === false)
         ) {
            return false;
         }
      }
      else if ($Binding['Token'] !== $Token) {
         return false;
      }

      // ! The grave outlives this call: `$Fiber` is a parameter, so nothing
      //   here can destroy the Fiber, but the binding's Leave closure and the
      //   queue seats dropped below may be its last external holders —
      //   released at evict()'s return, the unwind would run in whatever
      //   frame called it. reap() moves it to the reactor safe point instead.
      //   A pooled Fiber (suspended on DETACH) is seated too — twice on that
      //   path (advance()'s Leave settles and evicts, then the caller's
      //   post-check evicts the same generation): reap() then only
      //   decrements, the pool still owns it, and the duplicate costs less
      //   than any guard against it.
      if ($Fiber->isSuspended()) {
         $this->Graveyard[] = $Fiber;
      }

      if ($Binding !== null) {
         unset($this->Bindings[$FiberID]);
      }

      $this->withdraw($Fiber);

      return true;
   }

   /**
    * Release every evicted generation outside any queue walk.
    *
    * A Fiber whose last reference is its graveyard seat is destroyed here:
    * PHP resumes it once with an uncatchable graceful exit, so only its
    * finally blocks run — a catch never sees the eviction and nothing after
    * the wait point executes. An exception escaping one unwind is contained
    * so the next grave is still reaped. A finally may bury another
    * generation; the outer loop drains until the graveyard stays empty.
    */
   private function reap (): void
   {
      // @@
      while ($this->Graveyard !== []) {
         // ! No foreach: its snapshot would keep every Fiber alive to the end
         $Graveyard = $this->Graveyard;
         $this->Graveyard = [];

         while ($Graveyard !== []) {
            $Fiber = array_shift($Graveyard);
            try {
               // ! The local is the last reactor-side reference: this
               //   assignment is the destroy-unwind point.
               $Fiber = null;
            }
            catch (Throwable) { // @phpstan-ignore catch.neverThrown
               // One unwinding finally cannot stop the next grave.
            }
         }
      }
   }

   /**
    * Withdraw one Fiber from every queue seat it recorded.
    *
    * Only the locations this Fiber actually entered, never a sweep of every
    * parked waiter. A location consumed by readiness dispatch, expiry or
    * release is stale — one lookup that matches nothing — and the identity
    * check keeps another generation's entry untouched.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when at least one live seat was removed.
    */
   private function withdraw (Fiber $Fiber): bool
   {
      $removed = false;

      $Ticks = $this->Ticks;
      $indexes = $Ticks === null ? null : ($Ticks[$Fiber] ?? null);
      if ($indexes !== null) {
         unset($Ticks[$Fiber]);
         foreach ($indexes as $index => $_) {
            if (($this->Fibers[$index] ?? null) === $Fiber) {
               unset($this->Fibers[$index]);
               $removed = true;
            }
         }
      }

      $Waits = $this->Waits;
      $locations = $Waits === null ? null : ($Waits[$Fiber] ?? null);
      if ($locations === null) {
         return $removed;
      }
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
               unset($this->awaitingReadDeadlines[$id]);
               if (
                  isSet($this->reading[$id]) === false
                  && isSet($this->connecting[$id]) === false
               ) {
                  unset($this->reads[$id]);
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
               unset($this->awaitingWriteDeadlines[$id]);
               if (isSet($this->writing[$id]) === false) {
                  unset($this->writes[$id]);
               }
            }
         }
      }

      return $removed;
   }

   /**
    * Snapshot exact Fiber generations before dispatching one mutable batch.
    *
    * @param array<int,Fiber<mixed,mixed,mixed,mixed>> $Fibers
    *
    * @return array<int,array{
    *    Fiber:Fiber<mixed,mixed,mixed,mixed>,
    *    Token:null|Cancellation
    * }>
    */
   private function capture (array $Fibers): array
   {
      $Generations = [];
      foreach ($Fibers as $id => $Fiber) {
         $Binding = $this->Bindings[spl_object_id($Fiber)] ?? null;
         $Generations[$id] = [
            'Fiber' => $Fiber,
            'Token' => $Binding['Token'] ?? null,
         ];
      }

      return $Generations;
   }

   /**
    * Queue a Fiber by explicit stream readiness.
    *
    * @param Fiber<mixed, mixed, mixed, mixed> $Fiber
    * @param mixed $value
    *
    * @return null|bool null for tick-compatible non-I/O values, true when
    *    admitted, false when an explicit I/O wait was rejected without
    *    mutating selector state.
    */
   private function queue (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): null|bool
   {
      $deadline = 0.0;
      $readiness = $value instanceof Readiness;

      if ($readiness) {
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
      if ($flag !== self::SCHEDULE_READ && $flag !== self::SCHEDULE_WRITE) {
         return false;
      }

      $Socket = $value;
      $id = (int) $Socket;

      if ($flag === self::SCHEDULE_WRITE) {
         foreach ($this->awaitingWrites[$id] ?? [] as $Queued) {
            if ($Queued === $Fiber) {
               return true;
            }
         }
         if (
            isset($this->writes[$id]) === false
            && (
               count($this->writes) >= self::CAPACITY
               || $this->check($Socket, self::EVENT_WRITE) === false
            )
         ) {
            return false;
         }

         $this->awaitingWrites[$id][] = $Fiber;
         $this->mark($Fiber, $id);
         $this->track($this->awaitingWriteDeadlines, $id, $deadline);
         $this->writes[$id] = $Socket;
         $this->weigh();

         return true;
      }

      foreach ($this->awaitingReads[$id] ?? [] as $Queued) {
         if ($Queued === $Fiber) {
            return true;
         }
      }
      if (
         isset($this->reads[$id]) === false
         && (
            count($this->reads) >= self::CAPACITY
            || $this->check($Socket, self::EVENT_READ) === false
         )
      ) {
         return false;
      }

      $this->awaitingReads[$id][] = $Fiber;
      $this->mark($Fiber, $id);
      $this->track($this->awaitingReadDeadlines, $id, $deadline);
      $this->reads[$id] = $Socket;
      $this->weigh();

      return true;
   }

   /**
    * Register the nearest deadline for a socket wait list.
    *
    * @param array<int,float> $deadlines
    */
   private function track (array &$deadlines, int $id, float $deadline): void
   {
      if (isset($deadlines[$id]) === false) {
         $deadlines[$id] = $deadline;

         return;
      }

      if ($deadline > 0.0 && ($deadlines[$id] <= 0.0 || $deadline < $deadlines[$id])) {
         $deadlines[$id] = $deadline;
      }
   }

   /**
    * Tick the timers and the timed I/O Fibers, and return the next deadline.
    */
   private function tick (): null|float
   {
      // ? Empty-set fast return — an ordinary HTTP worker has no timers or
      //   timed Fiber waits, yet tick() runs on every reactor iteration:
      //   skip the four clock reads and seven map traversals.
      //   `null` means "no deadline" (indefinite select block) — never
      //   return 0.0 here, which would busy-poll.
      if (
         $this->Timers === [] && $this->MonotonicTimers === []
         && $this->Repeaters === []
         && $this->awaitingReadDeadlines === [] && $this->awaitingWriteDeadlines === []
      ) {
         return null;
      }

      // ? Recurring timers only, none due — the shape of every worker whose
      //   watchdog and idle reapers ride the loop: one clock read and the
      //   heap's top bound the wait, with no set walked. A due timer, or a
      //   stopped one on top, takes the full pass below.
      if (
         $this->Timers === [] && $this->MonotonicTimers === []
         && $this->awaitingReadDeadlines === [] && $this->awaitingWriteDeadlines === []
      ) {
         [$deadline, $ID] = $this->Schedule->top();
         $nowMonotonic = (int) hrtime(true);
         if ($deadline > $nowMonotonic && isset($this->Repeaters[$ID])) {
            return ($deadline - $nowMonotonic) / 1_000_000_000;
         }
      }

      // ! Read each clock only for its consumers: the wall clock serves the
      //   Timers set plus the awaiting-I/O deadlines, the monotonic clock
      //   serves MonotonicTimers and the recurring ones. A lone monotonic
      //   deadline (the common benchmark-worker shape) then costs one clock
      //   read per wakeup.
      $wall = $this->Timers !== []
         || $this->awaitingReadDeadlines !== []
         || $this->awaitingWriteDeadlines !== [];
      $now = $wall ? microtime(true) : 0.0;
      $nowMonotonic = $this->MonotonicTimers !== [] || $this->Repeaters !== []
         ? (int) hrtime(true)
         : 0;
      $wait = null;
      $fired = false;

      // ! What is due is listed first: a callback may cancel a one-shot
      //   that is due in this very pass, and that one must not run
      $due = [];
      foreach ($this->Timers as $ID => $Timer) {
         if ($Timer['deadline'] <= $now) {
            $due[] = $ID;
         }
      }
      foreach ($due as $ID) {
         $Timer = $this->Timers[$ID] ?? null;
         // ? Cancelled by a callback of this very pass
         if ($Timer === null) {
            continue;
         }

         unset($this->Timers[$ID]);
         $fired = true;
         try {
            ($Timer['Callback'])();
         }
         catch (Throwable) {
            // One failed timeout callback must not tear down the event loop.
         }
      }

      $due = [];
      foreach ($this->MonotonicTimers as $ID => $Timer) {
         if ($Timer['deadline'] <= $nowMonotonic) {
            $due[] = $ID;
         }
      }
      foreach ($due as $ID) {
         $Timer = $this->MonotonicTimers[$ID] ?? null;
         // ? Cancelled by a callback of this very pass
         if ($Timer === null) {
            continue;
         }

         unset($this->MonotonicTimers[$ID]);
         $fired = true;
         try {
            ($Timer['Callback'])();
         }
         catch (Throwable) {
            // One failed timeout callback must not tear down the event loop.
         }
      }

      // @ Recurring callbacks — only the due ones are visited
      if ($this->Repeaters !== []) {
         $fired = $this->pulse($nowMonotonic) || $fired;
      }

      // @ Callbacks may cancel or register timers. Compute the next wait from
      //   the post-callback sets so a newly-nearest timer is never overslept.
      //   Without a fired callback the sets are unchanged and the elapsed time
      //   is nanoseconds — reuse the first reads instead of two more.
      if ($fired) {
         $now = $this->Timers !== []
            || $this->awaitingReadDeadlines !== []
            || $this->awaitingWriteDeadlines !== []
            ? microtime(true)
            : $now;
         $nowMonotonic = $this->MonotonicTimers !== [] || $this->Repeaters !== []
            ? (int) hrtime(true)
            : $nowMonotonic;
      }
      foreach ($this->Timers as $Timer) {
         $this->bound(max(0.0, $Timer['deadline'] - $now), $wait);
      }
      foreach ($this->MonotonicTimers as $Timer) {
         $this->bound(
            max(0.0, ($Timer['deadline'] - $nowMonotonic) / 1_000_000_000),
            $wait
         );
      }
      if ($this->Repeaters !== []) {
         $this->bound(
            max(0.0, ($this->peek() - $nowMonotonic) / 1_000_000_000),
            $wait
         );
      }

      $this->expire(
         $this->awaitingReads,
         $this->reads,
         $this->awaitingReadDeadlines,
         $now,
         self::SCHEDULE_READ,
      );
      $this->expire(
         $this->awaitingWrites,
         $this->writes,
         $this->awaitingWriteDeadlines,
         $now,
         self::SCHEDULE_WRITE,
      );
      $this->limit($this->awaitingReadDeadlines, $now, $wait);
      $this->limit($this->awaitingWriteDeadlines, $now, $wait);

      return $wait;
   }

   /**
    * Run every recurring callback due at `$now` once and move it to the first
    * point of its grid after `$now`. Only the due timers are visited.
    *
    * @return bool True when at least one callback ran.
    */
   private function pulse (int $now): bool
   {
      $fired = false;

      // @@ Read the heap from the property on every turn: a callback may
      //    replace it (`destroy()`, a `cancel()` that empties or compacts it)
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         // ? Nothing else is due. A timer moved or registered by this pass
         //   sits after `$now`: one run per timer per pass.
         if ($deadline > $now) {
            break;
         }
         $this->Schedule->extract();

         // ? Stopped before its turn — by `cancel()` earlier, or by a
         //   callback of this very pass
         $Repeater = $this->Repeaters[$ID] ?? null;
         if ($Repeater === null) {
            $this->stale--;
            continue;
         }

         // ! The grid point this run was due at, handed to the callback
         $due = $deadline;

         // @ Next grid point — committed before the callback runs, so a
         //   callback that throws or re-enters keeps its schedule
         $interval = $Repeater['interval'];
         $deadline += $interval;
         // ? Missed periods are skipped, never replayed as a burst
         if ($deadline <= $now) {
            $deadline += $interval * (intdiv($now - $deadline, $interval) + 1);
         }
         $this->Repeaters[$ID]['deadline'] = $deadline;
         $this->Schedule->insert([$deadline, $ID]);

         $fired = true;
         try {
            ($Repeater['Callback'])($due);
         }
         catch (Throwable $Throwable) {
            // @ Reported, and the schedule is kept: one failing callback
            //   must not tear down the event loop (`notify()` contains
            //   its own reporters)
            Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => $ID]);
         }
      }

      return $fired;
   }

   /**
    * Read the nearest recurring deadline, dropping the entries of stopped
    * timers that surfaced. `PHP_INT_MAX` when no timer is scheduled.
    */
   private function peek (): int
   {
      // @@
      while ($this->Schedule->isEmpty() === false) {
         [$deadline, $ID] = $this->Schedule->top();
         // ?:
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
    * Rebuild the heap from the timers alive, shedding every leftover entry.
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
    * Expire timed I/O Fibers.
    *
   * @param array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> $Fibers
    * @param array<int,resource> $sockets
    * @param array<int,float> $deadlines
    */
   private function expire (
      array &$Fibers,
      array &$sockets,
      array &$deadlines,
      float $now,
      int $flag,
   ): void {
      foreach ($deadlines as $id => $deadline) {
         if ($deadline <= 0.0) {
            continue;
         }

         if ($deadline > $now) {
            continue;
         }

         $Queued = $Fibers[$id] ?? [];

         unset($Fibers[$id]);
         unset($deadlines[$id]);
         if (
            $flag === self::SCHEDULE_READ
            ? (
               isSet($this->reading[$id]) === false
               && isSet($this->connecting[$id]) === false
            )
            : isSet($this->writing[$id]) === false
         ) {
            unset($sockets[$id]);
         }

         foreach ($this->capture($Queued) as $Generation) {
            $this->resume(
               $Generation['Fiber'],
               $Generation['Token'],
            );
         }
      }
   }

   /**
    * Drop every registered descriptor that was closed without leaving the
    * selector, and move the Fibers awaiting it back to tick scheduling — they
    * resume and observe what closed it. A live descriptor is never touched: a
    * valid one past FD_SETSIZE still fails the set.
    */
   private function sweep (): void
   {
      foreach ($this->reads as $id => $Socket) {
         if (is_resource($Socket)) {
            continue;
         }

         unset($this->reads[$id]);
         unset($this->reading[$id]);
         unset($this->connecting[$id]);
         $this->release($this->awaitingReads, $this->awaitingReadDeadlines, $id);
      }

      foreach ($this->writes as $id => $Socket) {
         if (is_resource($Socket)) {
            continue;
         }

         unset($this->writes[$id]);
         unset($this->writing[$id]);
         $this->release($this->awaitingWrites, $this->awaitingWriteDeadlines, $id);
      }
   }

   /**
    * Move Fibers awaiting a removed socket back to tick scheduling.
    *
    * @param array<int,array<int,Fiber<mixed,mixed,mixed,mixed>>> $Fibers
    * @param array<int,float> $deadlines
    */
   private function release (array &$Fibers, array &$deadlines, int $id): void
   {
      $Queued = $Fibers[$id] ?? [];

      unset($Fibers[$id]);
      unset($deadlines[$id]);

      foreach ($Queued as $Fiber) {
         $Binding = $this->Bindings[spl_object_id($Fiber)] ?? null;
         $Token = $Binding['Token'] ?? null;
         if ($Token?->check() === true) {
            $this->evict($Fiber, $Token);

            continue;
         }

         if ($Fiber->isSuspended()) {
            $this->park($Fiber);
         }
      }
   }

   /**
    * Limit stream_select by the nearest timed I/O deadline.
    *
    * @param array<int,float> $deadlines
    */
   private function limit (array $deadlines, float $now, null|float &$next): void
   {
      foreach ($deadlines as $deadline) {
         if ($deadline <= 0.0) {
            continue;
         }

         $this->bound(max(0.0, $deadline - $now), $next);
      }
   }

   /**
    * Keep the nearest relative wait in seconds.
    *
    * @param-out float $next
    */
   private function bound (float $wait, null|float &$next): void
   {
      if ($next === null || $wait < $next) {
         $next = $wait;
      }
   }

   /**
    * Resume one suspended Fiber and requeue its next wait target.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function resume (
      Fiber $Fiber,
      null|Cancellation $Expected = null,
   ): void
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      $Token = $Binding['Token'] ?? null;

      if ($Expected !== null && $Token !== $Expected) {
         $this->evict($Fiber, $Expected);

         return;
      }
      if ($Token?->check() === true) {
         $this->evict($Fiber, $Token);

         return;
      }
      if ($Fiber->isSuspended() === false) {
         return;
      }

      $value = $this->Bindings === []
         ? $Fiber->resume()
         : $this->advance($Fiber);

      // ? Resumed user code may have settled the captured token.
      if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
         $this->evict($Fiber, $Token);

         return;
      }
      if ($Fiber->isTerminated()) {
         $this->evict($Fiber, $Token);

         return;
      }

      // ? Pooled Fiber parked itself (job finished) — drop, do not requeue
      if ($value === self::DETACH) {
         $this->evict($Fiber, $Token);

         return;
      }

      $queued = $this->queue($Fiber, $value);
      // ? A handler delivered inside the admission may settle the captured token.
      if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
         $this->evict($Fiber, $Token);

         return;
      }
      if ($queued === null) {
         $this->park($Fiber);
      }
      else if ($queued === false) {
         $this->reject($Fiber);
      }
   }

   /**
    * Fail one rejected I/O wait inside its suspended Fiber.
    *
    * Delivering the error at the wait point lets the Fiber run its own
    * exception and finally lifecycle. If it catches the rejection and
    * suspends again, inspect that next target once. A second rejected target
    * is dropped instead of recursively injecting errors without a bound.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when the Fiber was rescheduled after handling the
    *    rejection; false when it terminated, detached or was dropped.
    */
   private function reject (Fiber $Fiber): bool
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      $Token = $Binding['Token'] ?? null;

      if ($Token?->check() === true) {
         $this->evict($Fiber, $Token);

         return false;
      }
      if ($Fiber->isSuspended() === false) {
         $Token?->cancel();
         $this->evict($Fiber, $Token);

         return false;
      }

      // :
      return $this->deliver($Fiber, new RuntimeException(
         'Fiber I/O resource failed selector admission.'
      ));
   }

   /**
    * Deliver a Throwable at the suspension point of one Fiber and queue its
    * next suspend value again — the tail shared by reject() and interrupt().
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when the Fiber was rescheduled after handling the
    *    Throwable; false when it terminated, detached or was dropped.
    */
   private function deliver (Fiber $Fiber, Throwable $Throwable): bool
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      $Token = $Binding['Token'] ?? null;

      try {
         $value = $this->advance($Fiber, $Throwable);
      }
      catch (Throwable) {
         $Token?->cancel();
         $this->evict($Fiber, $Token);

         return false;
      }

      // ? Rejected user code may have settled the captured token.
      if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
         $this->evict($Fiber, $Token);

         return false;
      }
      if ($Fiber->isTerminated()) {
         $Token?->cancel();
         $this->evict($Fiber, $Token);

         return false;
      }
      if ($value === self::DETACH) {
         $this->evict($Fiber, $Token);

         return false;
      }

      $queued = $this->queue($Fiber, $value);
      // ? A handler delivered inside the admission may settle the captured token.
      if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
         $this->evict($Fiber, $Token);

         return false;
      }
      if ($queued === true) {
         return true;
      }
      if ($queued === null) {
         $this->park($Fiber);

         return true;
      }

      $Token?->cancel();
      $this->evict($Fiber, $Token);

      return false;
   }

   /**
    * Resume one Fiber within its optional execution-segment binding.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private function advance (Fiber $Fiber, null|Throwable $Throwable = null): mixed
   {
      $FiberID = spl_object_id($Fiber);
      $Binding = $this->Bindings[$FiberID] ?? null;
      $Token = $Binding['Token'] ?? null;

      if ($Token?->check() === true) {
         $this->evict($Fiber, $Token);

         return self::DETACH;
      }

      if ($Binding === null) {
         return $Throwable === null
            ? $Fiber->resume()
            : $Fiber->throw($Throwable);
      }

      $failed = false;
      try {
         ($Binding['Enter'])();
         // ? The context-enter callback may settle the captured token.
         if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
            return self::DETACH;
         }

         return $Throwable === null
            ? $Fiber->resume()
            : $Fiber->throw($Throwable);
      }
      catch (Throwable $Throwable) {
         $failed = true;
         throw $Throwable;
      }
      finally {
         try {
            ($Binding['Leave'])();
         }
         catch (Throwable $Throwable) {
            $failed = true;
            throw $Throwable;
         }
         finally {
            if ($failed) {
               $Token?->cancel();
               $this->evict($Fiber, $Token);
            }
            // ? Executed user code may have settled the captured token.
            else if ($Token?->check() === true) { // @phpstan-ignore identical.alwaysFalse
               $this->evict($Fiber, $Token);
            }
         }
      }
   }

   /**
    * Stop the event loop.
    *
    * @return void
    */
   public function destroy (): void
   {
      // ! Seat every parked waiter before the queues drop: the reactor never
      //   releases a suspended Fiber inline, not even on shutdown.
      foreach ($this->Fibers as $Fiber) {
         $this->Graveyard[] = $Fiber;
      }
      foreach ([$this->awaitingReads, $this->awaitingWrites] as $Buckets) {
         foreach ($Buckets as $Queued) {
            foreach ($Queued as $Fiber) {
               $this->Graveyard[] = $Fiber;
            }
         }
      }
      // ! Loop variables outlive their loops: held here, the last reference
      //   of a grave would drop at this method's return — outside reap()'s
      //   containment — instead of inside it.
      unset($Fiber, $Queued, $Buckets);

      $this->reads = [];
      $this->writes = [];

      // # Events (payload maps — a persistent reactor must not retain
      //   stale Connection references between drains)
      $this->connecting = [];
      $this->reading = [];
      $this->writing = [];

      // # Async
      $this->awaitingReads = [];
      $this->awaitingWrites = [];
      $this->awaitingReadDeadlines = [];
      $this->awaitingWriteDeadlines = [];
      $this->Fibers = [];
      $this->Waits = null;
      $this->Ticks = null;
      // ! An observation of the drain that just ended, not a retained
      //   reference: a reused reactor must report its own peak, not inherit one.
      $this->parked = 0;
      $Bindings = $this->Bindings;
      $this->Bindings = [];
      foreach ($Bindings as $Binding) {
         $Token = $Binding['Token'];
         if ($Token === null || $Token->check()) {
            continue;
         }

         try {
            $Token->cancel();
         }
         catch (Throwable) {
            // Scheduler destruction must continue through every generation.
         }
      }
      // ! Drop the snapshot — and the loop variables that still point into
      //   it — before reaping: a binding's Leave closure is the last owner of
      //   its evicted generation. Held past reap(), the unwind would move to
      //   this method's return — outside the containment.
      unset($Binding, $Token);
      $Bindings = [];
      $this->Timers = [];
      $this->MonotonicTimers = [];
      $this->Repeaters = [];
      $this->Schedule = new SplMinHeap;
      $this->stale = 0;

      // # Signals — each one back to what it did before this loop trapped
      //   it; a loop that trapped none touches no disposition
      foreach (array_keys($this->Handlers) as $signal) {
         $this->untrap($signal);
      }

      // # Loop
      $this->loop = false;

      // @ The queues are empty: a finally that re-enters the reactor finds
      //   nothing to corrupt, and a deferred timer lands in a clean reactor
      $this->reap();
   }
}
