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


use const SIG_DFL;
use const SIGKILL;
use const SIGSTOP;
use function array_key_first;
use function array_keys;
use function array_slice;
use function constant;
use function count;
use function current;
use function defined;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function getmypid;
use function hrtime;
use function in_array;
use function is_array;
use function is_finite;
use function is_int;
use function is_object;
use function is_resource;
use function is_string;
use function key;
use function max;
use function microtime;
use function min;
use function next;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_signal_get_handler;
use function reset;
use function sleep;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function stream_get_meta_data;
use function strtolower;
use function usleep;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use TypeError;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Selector;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Cancelling;
use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Events\Signalling\Trampolines;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Connections\Drain;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Capacity;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Fibers\State;
use Bootgly\WPI\Events\Interests;
use Bootgly\WPI\Events\Poll\Kernel;
use Io\Poll\Backend;
use Io\Poll\Event;
use Time\Duration;


/**
 * The event loop on PHP's native readiness API (`Io\Poll`, PHP 8.6+): epoll
 * on Linux, kqueue on the BSDs and macOS, `poll()` elsewhere — the backend is
 * `Backend::Auto`, reported by `$Backend`.
 *
 * Orchestrates four focused collaborators while keeping the hot-path socket
 * tables (`$reads`, `$writes`, `$connecting`, `$reading`, `$writing`) direct
 * on this class for zero-indirection steady-state dispatch:
 * - `Bootgly\WPI\Events\Poll\Kernel` — `Io\Poll\Context` lifecycle, watcher
 *   reconciliation, fork-safety, and open-descriptor `capacity`.
 * - `Bootgly\ACI\Events\Timers` — wall-clock, monotonic, and recurring grid
 *   timers (`defer()`, `repeat()`, `cancel()`).
 * - `Bootgly\WPI\Events\Fibers` — Fiber scheduling, generation bindings,
 *   safe-point `$Graveyard`/`reap()`, and min-heap awaiting-I/O deadlines.
 * - `Bootgly\ABI\Events\Selector\Probe` — TLS `SSL_pending()` surfacing and
 *   `ERROR_NOSUPPORT` stream classification.
 *
 * Runtime limits tracked in `.docs/PHP/`:
 * - **Fork** (`.docs/PHP/BUGS.md` `PHP-1`): inherited contexts are abandoned
 *   without `Watcher::remove()` on `loop()` entry, admissions, flushes,
 *   waits, teardown, `connect()`, `$Package` removal, loop exit, and via a
 *   weak shutdown guard. Explicit `fclose()` of an inherited watched stream in
 *   a child before touching the loop, an earlier shutdown hook calling
 *   `exit()`/`throw`, or a non-self-deleting `reading()`/`writing()` callback
 *   that forks and returns with `$loop === true` into a sibling ready socket
 *   of the same wakeup batch remain kernel-hook limits (avoiding a per-socket
 *   `SYS_getpid` syscall on every steady-state HTTP request).
 * - **Edge-triggered Epoll** (`Backend::Epoll`): every Read-carrying watcher is
 *   registered with `Event::EdgeTriggered` + `Event::ReadHangUp` so PHP 8.6's
 *   per-wait `buffered_readers` scan stays off (`$scanning === false`). Level
 *   semantics are preserved via harvest-time forced `modifyEvents()` rearming,
 *   exempted for owners that prove draining through `Connections\Drain`.
 * - **TCP urgent data** (`MSG_OOB`) is not supported on edge-triggered Epoll: what
 *   a peer sends behind an urgent byte may wait for its next bytes (`Connections\Drain`).
 * - **TLS** (`.docs/PHP/BUGS.md` `PHP-2`): awaited Fiber reads surface
 *   `SSL_pending()` via `Probe::surface()` and resume via the tick queue when
 *   `unread_bytes > 0`; persistent core `add()` owners (`Connections\Drain`)
 *   must read at least one whole TLS record (16 KiB) per wakeup with read
 *   buffer 0 — kept as the guard of harvest-rearm equivalence (non-core owners
 *   fall back to `Probe::surface()` + `$revisit`, both after each read
 *   dispatch and when `add()` seats them on a stream that already buffers
 *   bytes, which no edge will report).
 * - **Asynchronous signals** (`.docs/PHP/BUGS.md` `PHP-3`): per `Signalling`,
 *   signals are dispatched synchronously via `pcntl_signal_dispatch()` between
 *   callbacks. `Kernel` wraps kernel mutations in a single-level `Guard`
 *   critical section, but re-entering or mutating a `Poll` instance from an
 *   asynchronous `pcntl_async_signals(true)` handler is unsupported.
 */
class Poll implements Events, Loops, Scheduler, Cancelling, Repeating, Signalling, Capacity, Interests
{
   /**
    * Shortest recurring interval, in seconds (`Timers::RESOLUTION`).
    */
   public const float RESOLUTION = Timers::RESOLUTION;
   /**
    * Longest recurring interval, in seconds (`Timers::HORIZON`).
    */
   public const float HORIZON = Timers::HORIZON;
   // ! Awaited-descriptor count up to which `inspect()` runs on every pass
   private const int INSPECT_DIRECT = 64;
   // ! Minimum nanoseconds between `inspect()` scans above `INSPECT_DIRECT` (10 ms)
   private const int INSPECT_FLOOR = 10_000_000;
   // ! Nanoseconds of cooldown per awaited descriptor above `INSPECT_DIRECT` (20 µs -> <0.5% CPU)
   private const int INSPECT_BUDGET = 20_000;
   // ! Passes between incremental sweeps for descriptors closed while registered
   private const int SWEEP = 1024;
   // ! Maximum entries scanned per table on a periodic sweep (bounds stall at CON-1M)
   private const int SWEEP_BUDGET = 256;
   // ! Ready-read wave size above which bounded time-slicing interleaves timers,
   //   listener accepts, and freshly admitted sockets (H-HSC-38). Steady-state
   //   benchmarks (baseline, h2c, static, json-comp @16384, echo-ws-pipeline @16384)
   //   stay <= 512 (even with SO_REUSEPORT skew on 16,384 / 64 workers) and stay
   //   on the zero-allocation unsliced fast path (1 integer compare per wave).
   private const int SLICE_BATCH = 512;
   // ! Maximum synchronous client-read dispatch slice before interleaving (15 ms)
   private const int SLICE_NS = 15_000_000;
   // ! Per-wave grace before excess duration accrues into `$overloadNS` (30 ms = 2 slices):
   //   Combined with `Connections::OVERLOAD_THRESHOLD_NS` (700 ms/s), a worker enters
   //   `$overloaded` iff sustained waves average >= 100 ms each (`(W - 30) / W >= 0.70`),
   //   sparing fast saturated keep-alive fleets (`uneven-con` ~40-68 ms/wave) while
   //   catching adversarial CPU/pipeline floods at any connection count.
   private const int OVERLOAD_GRACE_NS = 30_000_000;
   // ! FIFO cap on newly admitted sockets given priority readiness probes per wave
   //   (strictly > FRESH_BUDGET * Connections::ACCEPTS = 192 so 3 consecutive
   //   64-connect bursts on a flooded sibling listener cannot FIFO-evict an
   //   active multi-flight HTTPS/TLS probe before its GET flight completes)
   private const int FRESH_CAP = 256;
   // ! Priority-dispatch allowance per freshly admitted socket inside a sliced
   //   wave (3 covers TLS ClientHello -> Finished -> first HTTP request mid-wave)
   private const int FRESH_BUDGET = 3;

   // * Config
   public Connections $Connections;

   public bool $loop = true;

   // * Data
   // # Sockets (kept directly on Poll for zero-indirection hot-path dispatch)
   /** @var array<int,resource> */
   protected array $reads = [];
   /** @var array<int,resource> */
   protected array $writes = [];

   // * Metadata
   private State $State;
   private Kernel $Kernel;
   private Timers $Timers;
   private Fibers $Fibers;
   /** @var Closure():void */
   private Closure $OnGuard;
   /** @var Closure():bool */
   private Closure $OnRunning;
   /** Reentrancy tripwire: a nested loop() is never legal. */
   private bool $entered = false;
   /** Nested-Fiber wrapper guard keeping `try/finally` out of main-stack `loop()`. */
   private bool $enclosing = false;
   // # Events
   /** @var array<int,mixed> */
   private array $connecting = [];
   /** Round-robin cursor across simultaneously ready listeners (prevents starvation under saturation). */
   private int $listenerCursor = 0;
   /** @var array<int,mixed> */
   private array $reading = [];
   /** @var array<int,mixed> */
   private array $writing = [];
   // # Signals trapped on this loop
   /** @var array<int,Closure> */
   private array $Handlers = [];
   /** @var array<int,callable|int> */
   private array $dispositions = [];
   /** @var array<int,true> */
   private array $untrapping = [];
   private null|Closure $Trampoline = null;
   // # Loop counters
   private int $passes = 0;
   private int $inspected = 0;
   private int $generation = 0;
   private int $readSweep = 0;
   private int $writeSweep = 0;
   // # Wave slicing & overload telemetry (H-HSC-38)
   private bool $slicing = false;
   /** @var array<int,true> Unserviced ready fresh socket ids remaining after Step 3 hit `SLICE_NS` (ids only, never resources). */
   private array $freshPending = [];
   /** @var array<int,int> Newly admitted read socket ids with remaining priority-probe budget during a sliced wave. */
   private array $fresh = [];
   /** @var array<int,int> Non-core persistent read owner ids (`fdId => spl_object_id(owner)`) with unread PHP-buffered bytes. */
   private array $revisit = [];
   // ! PID that already logged the one-time ET scan-fallback warning
   private int $scanWarned = 0;
   /** Monotonic nanoseconds spent inside sliced (`> SLICE_BATCH`) waves that overran `SLICE_NS`. */
   public private(set) int $overloadNS = 0;
   /** Telemetry counter: read dispatches exempted from forced rearm via `Drain`. */
   public private(set) int $exemptions = 0;
   /** Telemetry counter: non-core read dispatches queued into `$revisit` for buffered bytes. */
   public private(set) int $revisits = 0;
   // ! Reusable reactor: assigned on every loop() entry/exit (never readonly)
   public private(set) float $started = 0.0;
   public private(set) float $finished = 0.0;
   /**
    * One monotonic stamp per dispatching wakeup — hot read callbacks may reuse
    * it instead of paying one clock syscall per socket.
    */
   public private(set) int $wakeNS = 0;
   /**
    * Peak count of concurrently scheduled waiters (tick queue + awaited descriptors).
    */
   public int $parked {
      get => $this->Fibers->parked;
   }
   /**
    * The kernel mechanism `Io\Poll` picked — `null` until the first admission.
    */
   public null|Backend $Backend {
      get => $this->Kernel->Backend;
   }
   /**
    * Whether the open kernel context uses edge-triggered read interests (`Backend::Epoll`).
    */
   public bool $edge {
      get => $this->Kernel->edge;
   }
   /**
    * Userland mirror of PHP 8.6's sticky `buffered_readers` scan flag on the open context.
    */
   public bool $scanning {
      get => $this->Kernel->scanning;
   }
   /**
    * Telemetry counter: total forced same-mask `modifyEvents()` rearms performed.
    */
   public int $rearms {
      get => $this->Kernel->rearms;
   }
   /**
    * Descriptors this loop can watch at once (see `Kernel::$capacity`).
    */
   public int $capacity {
      get => $this->Kernel->capacity;
   }


   /**
    * @throws LogicException When PHP has no `Io\Poll` (PHP < 8.6).
    */
   public function __construct (Connections &$Connections)
   {
      $this->State = new State;
      $this->State->direct = true;
      $this->State->running = &$this->loop;
      $this->Kernel = new Kernel(
         Mask: fn (int $id): int => (isSet($this->reads[$id]) ? 1 : 0) | (isSet($this->writes[$id]) ? 2 : 0),
         State: $this->State,
      );
      $this->OnGuard = $this->Kernel->guard(...);
      $this->OnRunning = fn (): bool => $this->loop;
      $this->Connections = $Connections;
      $this->Timers = new Timers;
      $this->Fibers = new Fibers(
         State: $this->State,
         Admit: function (mixed $Socket, int $flag, bool &$unsupported, int &$entryPid): bool {
            /** @var resource $Socket */
            return $this->Kernel->check($Socket, $flag, $this->reads, $this->writes, $this->generation, $unsupported, $entryPid);
         },
         Dirty: $this->Kernel->mark(...),
         Drop: function (int $id): void {
            try {
               $this->Kernel->drop($id, $this->reads, $this->writes);
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
         },
         Guard: $this->OnGuard,
         Running: $this->OnRunning,
         Evict: function (Fiber $Target, Cancellation $Token, int $bindingId): void {
            try {
               // ! `Fibers::evict()` guards on entry and after every user drop/withdraw
               $this->Fibers->evict(
                  $Target,
                  $Token,
                  $bindingId,
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
               );
            }
            catch (Throwable $Throwable) {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }

               throw $Throwable;
            }
         },
         Confirm: $this->Kernel->confirm(...),
         Timers: $this->Timers,
      );
   }

   /**
    * Add a socket to the event loop.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    * @param mixed $payload
    *
    * @return bool Whether the socket is now watched.
    */
   public function add ($Socket, int $flag, mixed $payload): bool
   {
      switch ($flag) {
         case self::EVENT_CONNECT:
         case self::EVENT_READ:
         case self::EVENT_WRITE:
            break;
         default:
            return false;
      }

      if (pcntl_async_signals() === false) {
         $id = (int) $Socket;
         $Old = null;
         $admitted = false;
         $async = false;
         $entryGeneration = $this->generation;
         $entryMutations = $this->State->mutations;

         switch ($flag) {
            case self::EVENT_CONNECT:
               if (isset($this->reads[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                  if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                     return false;
                  }
                  $admitted = true;
                  if (isSet($this->reads[$id]) === false && isSet($this->connecting[$id]) === false) {
                     $this->reads[$id] = $Socket;
                     $this->connecting[$id] = $payload;
                     $this->State->mutations++;
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->reads[$id] = $Socket;
                        $Old = $this->connecting[$id] ?? null;
                        $this->connecting[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
               }
               else {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
                  $this->Kernel->mark($id);
                  $this->reads[$id] = $Socket;
                  $Old = $this->connecting[$id] ?? null;
                  $this->connecting[$id] = $payload;
                  if ($Old === $payload) {
                     $Old = null;
                  }
                  $this->State->mutations++;
                  if ($gc) {
                     gc_enable();
                  }
               }

               break;
            case self::EVENT_READ:
               if (isset($this->reads[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                  if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                     return false;
                  }
                  $admitted = true;
                  if (isSet($this->reads[$id]) === false && isSet($this->reading[$id]) === false) {
                     $this->reads[$id] = $Socket;
                     $this->reading[$id] = $payload;
                     unset($this->revisit[$id]);
                     $this->State->mutations++;
                     if ($this->slicing) {
                        $this->track($id);
                     }
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $wasRead = isSet($this->reads[$id]);
                        $this->reads[$id] = $Socket;
                        $Old = $this->reading[$id] ?? null;
                        $this->reading[$id] = $payload;
                        unset($this->revisit[$id]);
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($this->slicing && $wasRead === false) {
                           $this->track($id);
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
                     }
                  }
               }
               else {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
                  $this->Kernel->mark($id);
                  $this->reads[$id] = $Socket;
                  $Old = $this->reading[$id] ?? null;
                  $this->reading[$id] = $payload;
                  unset($this->revisit[$id]);
                  if ($Old === $payload) {
                     $Old = null;
                  }
                  $this->State->mutations++;
                  if ($gc) {
                     gc_enable();
                  }
               }

               break;
            case self::EVENT_WRITE:
               if (isset($this->writes[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                  if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                     return false;
                  }
                  $admitted = true;
                  if (isSet($this->writes[$id]) === false && isSet($this->writing[$id]) === false) {
                     $this->writes[$id] = $Socket;
                     $this->writing[$id] = $payload;
                     $this->State->mutations++;
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->writes[$id] = $Socket;
                        $Old = $this->writing[$id] ?? null;
                        $this->writing[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
               }
               else {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
                  $this->Kernel->mark($id);
                  $this->writes[$id] = $Socket;
                  $Old = $this->writing[$id] ?? null;
                  $this->writing[$id] = $payload;
                  if ($Old === $payload) {
                     $Old = null;
                  }
                  $this->State->mutations++;
                  if ($gc) {
                     gc_enable();
                  }
               }

               break;
         }

         // ? Edge-triggered seat of a non-`Drain` reader on a stream that already
         //   buffers bytes (PHP or OpenSSL): no edge reports them, level did
         if (
            $flag === self::EVENT_READ
            && $this->Kernel->edge
            && is_object($payload)
            && ($payload instanceof Drain) === false
            && ($this->reading[$id] ?? null) === $payload
            && ($this->reads[$id] ?? null) === $Socket
            && is_resource($Socket)
         ) {
            $this->revisit($id, $Socket, spl_object_id($payload));
         }

         if ($async) {
            if ($Old !== null) {
               $thrown = false;
               try {
                  Guard::sync($async, true, $this->OnGuard);
               }
               catch (Throwable $Throwable) {
                  $thrown = true;
                  throw $Throwable;
               }
               finally {
                  try {
                     unset($Old);
                  }
                  catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                     if ($thrown === false) {
                        throw $Dtor;
                     }
                     Guard::discard($Dtor, $this->OnGuard);
                  }
                  finally {
                     if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                        $this->Kernel->guard();
                     }
                  }
               }

               return true;
            }
            Guard::sync($async, true, $this->OnGuard);

            return true;
         }

         if ($Old !== null) {
            if ($admitted) {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
            try {
               unset($Old);
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
         }

         if ($this->Kernel->edge && $this->Kernel->scanning) {
            $this->warn();
         }

         return true;
      }

      $Old = null;
      $admitted = false;
      $id = (int) $Socket;
      $thrown = false;
      try {
         $async = false;
         try {
            Guard::mask($async);

            $entryGeneration = $this->generation;
            $entryMutations = $this->State->mutations;

            switch ($flag) {
               case self::EVENT_CONNECT:
                  if (isset($this->reads[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                     if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                        return false;
                     }
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->reads[$id] = $Socket;
                        $Old = $this->connecting[$id] ?? null;
                        $this->connecting[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->Kernel->mark($id);
                        $this->reads[$id] = $Socket;
                        $Old = $this->connecting[$id] ?? null;
                        $this->connecting[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
                  $admitted = true;

                  break;
               case self::EVENT_READ:
                  if (isset($this->reads[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                     if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                        return false;
                     }
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $wasRead = isSet($this->reads[$id]);
                        $this->reads[$id] = $Socket;
                        $Old = $this->reading[$id] ?? null;
                        $this->reading[$id] = $payload;
                        unset($this->revisit[$id]);
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($this->slicing && $wasRead === false) {
                           $this->track($id);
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
                     }
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->Kernel->mark($id);
                        $this->reads[$id] = $Socket;
                        $Old = $this->reading[$id] ?? null;
                        $this->reading[$id] = $payload;
                        unset($this->revisit[$id]);
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
                  $admitted = true;

                  break;
               case self::EVENT_WRITE:
                  if (isset($this->writes[$id]) === false || $this->Kernel->open === false || $this->Kernel->pid !== getmypid()) {
                     if ($this->admit($Socket, $flag, $entryGeneration, $entryMutations, $async) === false) {
                        return false;
                     }
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->writes[$id] = $Socket;
                        $Old = $this->writing[$id] ?? null;
                        $this->writing[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
                  else {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $this->Kernel->mark($id);
                        $this->writes[$id] = $Socket;
                        $Old = $this->writing[$id] ?? null;
                        $this->writing[$id] = $payload;
                        if ($Old === $payload) {
                           $Old = null;
                        }
                        $this->State->mutations++;
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     finally {
                        if ($gc) {
                           gc_enable();
                        }
                     }
                  }
                  $admitted = true;

                  break;
            }

            // ? Edge-triggered seat of a non-`Drain` reader on a stream that
            //   already buffers bytes (PHP or OpenSSL): no edge reports them
            if (
               $flag === self::EVENT_READ
               && $this->Kernel->edge
               && is_object($payload)
               && ($payload instanceof Drain) === false
               && ($this->reading[$id] ?? null) === $payload
               && ($this->reads[$id] ?? null) === $Socket
               && is_resource($Socket)
            ) {
               $this->revisit($id, $Socket, spl_object_id($payload));
            }
         }
         finally {
            if ($async) {
               Guard::sync($async, true, $this->OnGuard);
            }
         }
      }
      catch (Throwable $Throwable) {
         $thrown = true;
         throw $Throwable;
      }
      finally {
         if ($Old !== null) {
            try {
               unset($Old);
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($thrown === false) {
                  throw $Dtor;
               }
               Guard::discard($Dtor, $this->OnGuard);
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
         }
      }

      if ($this->Kernel->edge && $this->Kernel->scanning) {
         $this->warn();
      }

      return $admitted;
   }

   /**
    * Remove a socket from the event loop.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    */
   public function del ($Socket, int $flag): bool
   {
      switch ($flag) {
         case self::EVENT_CONNECT:
         case self::EVENT_READ:
         case self::EVENT_WRITE:
            break;
         default:
            return false;
      }

      $id = (int) $Socket;
      if (
         $this->entered
         && (
            $this->Fibers->awaited === 0
            || (
               $flag === self::EVENT_WRITE
                  ? isSet($this->Fibers->awaitingWrites[$id]) === false
                  : isSet($this->Fibers->awaitingReads[$id]) === false
            )
         )
      ) {
         $Current = $flag === self::EVENT_WRITE
            ? ($this->writes[$id] ?? null)
            : ($this->reads[$id] ?? null);
         if (
            $Current === null
            && (
               ($flag === self::EVENT_WRITE && isSet($this->writing[$id]) === false)
               || ($flag === self::EVENT_READ && isSet($this->reading[$id]) === false)
               || ($flag === self::EVENT_CONNECT && isSet($this->connecting[$id]) === false)
            )
         ) {
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }

            return true;
         }

         if (
            pcntl_async_signals() === false
            && ($this->Kernel->open === false || $this->Kernel->pid === getmypid())
            && ($Current === null || $Current === $Socket)
         ) {
            $Current = null;
            $Old = null;
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            switch ($flag) {
               case self::EVENT_CONNECT:
                  $Old = $this->connecting[$id] ?? null;
                  unset($this->connecting[$id], $this->reads[$id]);

                  break;
               case self::EVENT_READ:
                  $Old = $this->reading[$id] ?? null;
                  unset($this->reading[$id], $this->reads[$id], $this->revisit[$id]);
                  if ($this->slicing) {
                     unset($this->fresh[$id], $this->freshPending[$id]);
                  }

                  break;
               case self::EVENT_WRITE:
                  $Old = $this->writing[$id] ?? null;
                  unset($this->writing[$id], $this->writes[$id]);

                  break;
            }
            $this->Kernel->mark($id);
            $this->State->mutations++;
            if ($gc) {
               gc_enable();
            }

            if ($Old !== null) {
               try {
                  unset($Old);
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }

                  throw $Throwable;
               }
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }

            return true;
         }
         $Current = null;
      }

      $Old = null;
      $Pinned = null;
      $Queued = [];
      $generation = 0;
      /** @var bool $thrown */
      $thrown = false;
      try {
         $async = false;
         try {
            if (pcntl_async_signals()) {
               Guard::mask($async);
            }

            // ? Drop inherited parent context before releasing waiters or payload destructors
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            $generation = $this->generation;

            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               switch ($flag) {
                  case self::EVENT_CONNECT:
                     $Old = $this->connecting[$id] ?? null;
                     if (isSet($this->reads[$id]) && $this->reads[$id] !== $Socket) {
                        $Pinned = $this->reads[$id];
                     }
                     unset($this->connecting[$id], $this->reads[$id]);
                     if ($this->Fibers->awaited !== 0) {
                        $Queued = $this->Fibers->extract($id, self::SCHEDULE_READ);
                     }

                     break;
                  case self::EVENT_READ:
                     $Old = $this->reading[$id] ?? null;
                     if (isSet($this->reads[$id]) && $this->reads[$id] !== $Socket) {
                        $Pinned = $this->reads[$id];
                     }
                     unset($this->reading[$id], $this->reads[$id], $this->revisit[$id]);
                     if ($this->slicing) {
                        unset($this->fresh[$id], $this->freshPending[$id]);
                     }
                     if ($this->Fibers->awaited !== 0) {
                        $Queued = $this->Fibers->extract($id, self::SCHEDULE_READ);
                     }

                     break;
                  case self::EVENT_WRITE:
                     $Old = $this->writing[$id] ?? null;
                     if (isSet($this->writes[$id]) && $this->writes[$id] !== $Socket) {
                        $Pinned = $this->writes[$id];
                     }
                     unset($this->writing[$id], $this->writes[$id]);
                     if ($this->Fibers->awaited !== 0) {
                        $Queued = $this->Fibers->extract($id, self::SCHEDULE_WRITE);
                     }

                     break;
               }
               $this->Kernel->mark($id);
               $this->State->mutations++;
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
            }

            if (
               $this->entered === false
               && isSet($this->reads[$id]) === false
               && isSet($this->writes[$id]) === false
            ) {
               try {
                  $this->Kernel->drop($id, $this->reads, $this->writes);
               }
               finally {
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }
               }
            }
         }
         finally {
            if ($async) {
               Guard::sync($async, true, $this->OnGuard);
            }
         }
      }
      catch (Throwable $Throwable) {
         $thrown = true;
         throw $Throwable;
      }
      finally {
         if ($Pinned !== null || $Old !== null) {
            try {
               if ($Pinned !== null) {
                  try {
                     try {
                        unset($Pinned);
                     }
                     catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                        if ($thrown === false) {
                           $thrown = true;
                           throw $Throwable;
                        }
                        Guard::discard($Throwable, $this->OnGuard);
                     }
                     finally {
                        if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                           $this->Kernel->guard();
                        }
                     }
                  }
                  finally {
                     if ($Old !== null) {
                        try {
                           unset($Old);
                        }
                        catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                           if ($thrown === false) {
                              $thrown = true;
                              throw $Throwable;
                           }
                           Guard::discard($Throwable, $this->OnGuard);
                        }
                        finally {
                           if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                              $this->Kernel->guard();
                           }
                        }
                     }
                  }
               }
               else {
                  try {
                     unset($Old);
                  }
                  catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                     if ($thrown === false) {
                        $thrown = true;
                        throw $Throwable;
                     }
                     Guard::discard($Throwable, $this->OnGuard);
                  }
                  finally {
                     if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                        $this->Kernel->guard();
                     }
                  }
               }
            }
            finally {
               if ($Queued !== []) {
                  try {
                     $this->Fibers->release(
                        $Queued,
                        $generation,
                        $this->reads,
                        $this->writes,
                        $this->connecting,
                        $this->reading,
                        $this->writing,
                        $thrown,
                     );
                  }
                  finally {
                     if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                        $this->Kernel->guard();
                     }
                  }
               }
            }
         }
         else if ($Queued !== []) {
            try {
               $this->Fibers->release(
                  $Queued,
                  $generation,
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
                  $thrown,
               );
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
         }
      }

      return true;
   }

   /**
    * Tell whether a socket is registered for a flag.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    *
    * @return bool Whether `add()` registered it and no `del()` removed it since.
    *    False for any other flag. A Fiber that awaits the socket does not count.
    */
   public function find ($Socket, int $flag): bool
   {
      $id = (int) $Socket;

      return match ($flag) {
         self::EVENT_CONNECT => isSet($this->connecting[$id]),
         self::EVENT_READ => isSet($this->reading[$id]),
         self::EVENT_WRITE => isSet($this->writing[$id]),
         default => false,
      };
   }

   /**
    * Register a one-shot callback (float wall-clock seconds or int monotonic nanoseconds).
    */
   public function defer (float|int $deadline, Closure $Callback): int
   {
      $this->State->mutations++;

      return $this->Timers->defer($deadline, $Callback);
   }

   /**
    * Register a recurring callback on a fixed monotonic grid.
    *
    * @param Closure(int):void $Callback
    */
   public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int
   {
      $this->State->mutations++;

      return $this->Timers->repeat($interval, $Callback, $slack);
   }

   /**
    * Cancel a one-shot or recurring timer before its next run.
    */
   public function cancel (int $ID): bool
   {
      $cancelled = $this->Timers->cancel($ID, $this->OnGuard);
      if ($cancelled) {
         $this->State->mutations++;
      }

      return $cancelled;
   }

   /**
    * Run a handler on the loop each time the process receives a signal.
    *
    * @param Closure(int):void $Handler
    *
    * @throws InvalidArgumentException
    * @throws LogicException
    */
   public function trap (int $signal, Closure $Handler): void
   {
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

      if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
         $this->Kernel->guard();
      }
      if (isset($this->untrapping[$signal])) {
         throw new LogicException("Signal {$signal} is being released by this loop.");
      }
      $Trampoline = $this->Trampoline ??= $this->relay(...);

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
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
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
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            try {
               $Retry = null;
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
               try {
                  $Validated = null;
               }
               finally {
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }
                  try {
                     $Installed = null;
                  }
                  finally {
                     if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                        $this->Kernel->guard();
                     }
                     try {
                        $current = null;
                     }
                     finally {
                        if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                           $this->Kernel->guard();
                        }
                        try {
                           $saved = SIG_DFL;
                        }
                        finally {
                           if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                              $this->Kernel->guard();
                           }
                           try {
                              $OldDisposition = null;
                           }
                           finally {
                              if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                                 $this->Kernel->guard();
                              }
                              try {
                                 $OldHandler = null;
                              }
                              finally {
                                 if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                                    $this->Kernel->guard();
                                 }
                              }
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
    */
   public function untrap (int $signal): bool
   {
      if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
         $this->Kernel->guard();
      }
      if (isset($this->Handlers[$signal]) === false || isset($this->untrapping[$signal])) {
         return false;
      }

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
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }
         try {
            $Installed = null;
         }
         finally {
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            try {
               $OldHandler = null;
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
               try {
                  $OldDisposition = null;
               }
               finally {
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }
               }
            }
         }
      }

      return true;
   }

   /**
    * Start the event loop (Fiber-scheduled).
    */
   public function loop (): void
   {
      if ($this->entered) {
         throw new LogicException('The event loop is not reentrant.');
      }
      if ($this->enclosing === false && Fiber::getCurrent() !== null) {
         $this->enclosing = true;
         try {
            $this->loop();
         }
         finally {
            $this->enclosing = false;
            $this->Kernel->guard();
            if ($this->entered) {
               $this->slicing = false;
               $this->freshPending = [];
               $this->fresh = [];
               $this->entered = false;
               $this->State->entered = false;
               $this->finished = microtime(true);
            }
         }

         return;
      }
      $this->entered = true;
      $this->State->entered = true;

      $Ready = null;
      $Watcher = null;
      $collectGc = false;
      $read = [];
      $remaining = [];
      $write = [];
      $harvested = [];
      $ReadyListeners = [];
      $Socket = null;
      $Package = null;
      $Kernel = $this->Kernel;
      $Timers = $this->Timers;
      $Fibers = $this->Fibers;
      $OnGuard = $this->OnGuard;
      $Instant = null;
      $wakeupGeneration = 0;
      $wakeupPid = 0;

      try {
         // ? Entered in a child (or with descriptors awaiting first context): renew now
         if ($this->loop && ($this->reads || $this->writes) && $Kernel->verify() === false) {
            $Kernel->renew($this->reads, $this->writes);
            if ($Kernel->edge && $Kernel->scanning) {
               $this->warn();
            }
         }

         $this->started = microtime(true);
         $Connections = $this->Connections;
         $Acceptor = $Connections instanceof Acceptor ? $Connections : null;

         while ($this->loop) {
            // @ Signals — one process-wide dispatch per pass, between callbacks
            pcntl_signal_dispatch();
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               $Kernel->guard();
               break;
            }

            // @ Timers & timed Fiber deadlines (O(1) zero-call bypass when neither is due)
            if ($Timers->pending !== 0 || $Fibers->timed) {
               $timerWait = null;
               $timerDue = false;
               if ($Timers->pending !== 0) {
                  if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
                     $timerWait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
                  }
                  else {
                     $timerDue = true;
                  }
               }
               if (
                  $timerDue === false
                  && (
                     $Fibers->timed === false
                     || ($Fibers->nextDeadline > 0.0 && ($nowWall = microtime(true)) < $Fibers->nextDeadline)
                  )
               ) {
                  if ($Fibers->timed) {
                     $fiberWait = $Fibers->nextDeadline - $nowWall;
                     $wait = ($timerWait === null || $fiberWait < $timerWait) ? $fiberWait : $timerWait;
                  }
                  else {
                     $wait = $timerWait;
                  }
               }
               else {
                  $wait = $this->tick();
               }
            }
            else {
               $wait = null;
            }
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }

            // @ Tick-based Fibers (O(1) skip when none parked)
            if ($Fibers->queued) {
               $Fibers->step(
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
               );
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
               if ($Timers->pending !== 0 || $Fibers->timed) {
                  $timerWait = null;
                  $timerDue = false;
                  if ($Timers->pending !== 0) {
                     if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
                        $timerWait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
                     }
                     else {
                        $timerDue = true;
                     }
                  }
                  if (
                     $timerDue === false
                     && (
                        $Fibers->timed === false
                        || ($Fibers->nextDeadline > 0.0 && ($nowWall = microtime(true)) < $Fibers->nextDeadline)
                     )
                  ) {
                     if ($Fibers->timed) {
                        $fiberWait = $Fibers->nextDeadline - $nowWall;
                        $wait = ($timerWait === null || $fiberWait < $timerWait) ? $fiberWait : $timerWait;
                     }
                     else {
                        $wait = $timerWait;
                     }
                  }
                  else {
                     $wait = $this->tick();
                  }
               }
               else {
                  $wait = null;
               }
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
            }

            // @ Safe point: release evicted Fibers outside every queue walk
            if ($Fibers->graves) {
               $wait = $this->reap($wait);
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
            }

            // @ Closed descriptors: awaited ones checked via inspect(), incremental sweep every SWEEP passes
            if (++$this->passes >= self::SWEEP) {
               $this->passes = 0;
               if ($this->sweep(false)) {
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     break;
                  }
                  if ($Timers->pending !== 0 || $Fibers->timed) {
                     $timerWait = null;
                     $timerDue = false;
                     if ($Timers->pending !== 0) {
                        if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
                           $timerWait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
                        }
                        else {
                           $timerDue = true;
                        }
                     }
                     if (
                        $timerDue === false
                        && (
                           $Fibers->timed === false
                           || ($Fibers->nextDeadline > 0.0 && ($nowWall = microtime(true)) < $Fibers->nextDeadline)
                        )
                     ) {
                        if ($Fibers->timed) {
                           $fiberWait = $Fibers->nextDeadline - $nowWall;
                           $wait = ($timerWait === null || $fiberWait < $timerWait) ? $fiberWait : $timerWait;
                        }
                        else {
                           $wait = $timerWait;
                        }
                     }
                     else {
                        $wait = $this->tick();
                     }
                  }
                  else {
                     $wait = null;
                  }
               }
            }
            else if ($Fibers->awaited !== 0 && $this->inspect($wait)) {
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
               if ($Timers->pending !== 0 || $Fibers->timed) {
                  $timerWait = null;
                  $timerDue = false;
                  if ($Timers->pending !== 0) {
                     if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
                        $timerWait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
                     }
                     else {
                        $timerDue = true;
                     }
                  }
                  if (
                     $timerDue === false
                     && (
                        $Fibers->timed === false
                        || ($Fibers->nextDeadline > 0.0 && ($nowWall = microtime(true)) < $Fibers->nextDeadline)
                     )
                  ) {
                     if ($Fibers->timed) {
                        $fiberWait = $Fibers->nextDeadline - $nowWall;
                        $wait = ($timerWait === null || $fiberWait < $timerWait) ? $fiberWait : $timerWait;
                     }
                     else {
                        $wait = $timerWait;
                     }
                  }
                  else {
                     $wait = $this->tick();
                  }
               }
               else {
                  $wait = null;
               }
            }

            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }
            if ($Fibers->graves) { // @phpstan-ignore if.alwaysFalse (sweep()/tick() may bury graves)
               continue;
            }

            if ($this->reads || $this->writes) {
               $mutations = $this->State->mutations;
               $flushedPid = 0;
               if ($Kernel->dirty !== [] || $Kernel->forced !== []) {
                  $Kernel->flush($this->reads, $this->writes, $this->loop);
                  if (pcntl_async_signals() === false) {
                     if ($Kernel->open && $Kernel->pid !== ($flushedPid = (int) getmypid())) {
                        $Kernel->guard();
                        $flushedPid = 0;
                     }
                  }
                  else {
                     if ($Kernel->open && $Kernel->pid !== getmypid()) {
                        $Kernel->guard();
                     }
                  }
                  if ($Kernel->edge && $Kernel->scanning) {
                     $this->warn();
                  }
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     break;
                  }
                  if (
                     $this->State->mutations !== $mutations // @phpstan-ignore notIdentical.alwaysFalse
                     || $Fibers->graves // @phpstan-ignore booleanOr.rightAlwaysFalse
                     || ($this->reads === [] && $this->writes === []) // @phpstan-ignore booleanAnd.alwaysFalse, identical.alwaysFalse
                  ) {
                     continue;
                  }
               }

               $wakeupGeneration = $this->generation;
               $wakeupPid = $Kernel->pid;
               if (
                  $Kernel->open
                  && pcntl_async_signals() === false
                  && ($flushedPid === $wakeupPid || $wakeupPid === getmypid())
               ) {
                  if ($Fibers->queued || $this->revisit !== []) {
                     $Ready = $Kernel->poll($Instant ??= Duration::fromNanoseconds(0));
                  }
                  else if ($wait !== null) {
                     $clamped = is_finite($wait)
                        ? min(Timers::HORIZON, max(0.0, $wait))
                        : ($wait < 0.0 ? 0.0 : Timers::HORIZON);
                     $Ready = $Kernel->poll(Duration::fromNanoseconds(
                        (int) ($clamped * 1_000_000_000)
                     ));
                  }
                  else {
                     $Ready = $Kernel->poll(null);
                  }
               }
               else {
                  $mut = $mutations;
                  $Changed = function () use ($mut, $Fibers): bool {
                     return $this->loop === false
                        || $this->State->mutations !== $mut
                        || $Fibers->graves // @phpstan-ignore booleanOr.rightAlwaysFalse
                        || ($this->reads === [] && $this->writes === []);
                  };
                  $Ready = $Kernel->await(
                     $wait,
                     $Fibers->queued || $this->revisit !== [],
                     $this->reads,
                     $this->writes,
                     $this->loop,
                     $Changed,
                  );
               }
            }
            else {
               $this->revisit = [];
               if ($Kernel->dirty !== [] || $Kernel->forced !== []) {
                  $mutations = $this->State->mutations;
                  $Kernel->flush($this->reads, $this->writes, $this->loop);
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
                  if ($Kernel->edge && $Kernel->scanning) {
                     $this->warn();
                  }
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     break;
                  }
                  if (
                     $this->State->mutations !== $mutations // @phpstan-ignore notIdentical.alwaysFalse
                     || $Fibers->graves // @phpstan-ignore booleanOr.rightAlwaysFalse
                  ) {
                     continue;
                  }
               }

               if ($Fibers->queued) {
                  continue;
               }

               if ($wait !== null && is_finite($wait) && $wait < 1.0) {
                  usleep((int) (max(0.0, $wait) * 1_000_000));
               }
               else {
                  sleep(1);
               }

               continue;
            }

            if ($Ready === null || $Ready === false) {
               // ? EINTR or wait error: dispatch signals; sweep closed descriptors only on wait failure
               $failed = $Ready === false;
               pcntl_signal_dispatch();
               $Kernel->guard();
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
               if ($failed) {
                  $this->sweep();
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     break;
                  }
               }

               if ($this->reads || $this->writes) { // @phpstan-ignore booleanOr.rightAlwaysTrue
                  if ($Kernel->dirty !== [] || $Kernel->forced !== []) {
                     $Kernel->flush($this->reads, $this->writes, $this->loop);
                     if ($Kernel->open && $Kernel->pid !== getmypid()) {
                        $Kernel->guard();
                     }
                     if ($Kernel->edge && $Kernel->scanning) {
                        $this->warn();
                     }
                     if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                        break;
                     }
                  }

                  $wakeupGeneration = $this->generation;
                  $wakeupPid = $Kernel->pid;
                  $Ready = $Kernel->await(null, true, $this->reads, $this->writes, $this->loop);
                  $Ready ??= [];
               }
               else {
                  $Ready = [];
               }

               if ($Ready === false) {
                  $failures = $Kernel->fail();
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     $Kernel->guard();
                     break;
                  }
                  $this->tick();
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     $Kernel->guard();
                     break;
                  }

                  usleep(min(100_000, 1_000 << min(6, $failures - 1)));
                  if ($failures >= 3) {
                     throw new RuntimeException(
                        'Io\Poll failed to wait on the admitted event set.'
                     );
                  }

                  continue;
               }
            }
            if ($Kernel->failures !== 0) {
               $Kernel->reset();
            }

            $collectAsync = $Ready !== [] && pcntl_async_signals();
            if (
               $this->loop === false // @phpstan-ignore identical.alwaysFalse
               || $this->generation !== $wakeupGeneration // @phpstan-ignore notIdentical.alwaysFalse
               || (
                  $Ready !== []
                     ? ($Kernel->open === false || $Kernel->pid !== $wakeupPid || $wakeupPid !== getmypid())
                     : ($Kernel->open && $Kernel->pid !== getmypid())
               )
            ) {
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
               if ($Ready !== []) {
                  if (
                     $Kernel->edge
                     && $Kernel->open
                     && $Kernel->pid === $wakeupPid
                     && $this->generation === $wakeupGeneration // @phpstan-ignore identical.alwaysTrue
                     && $wakeupPid === getmypid()
                  ) {
                     $dropped = [];
                     foreach ($Ready as $DroppedWatcher) {
                        /** @var int $did */
                        $did = $DroppedWatcher->getData();
                        $dropped[$did] = true;
                     }
                     $DroppedWatcher = null;
                     $Kernel->force($dropped);
                  }
                  $DrainFirst = null;
                  Guard::drain($Ready, $DrainFirst, $OnGuard);
                  if ($DrainFirst !== null) {
                     Guard::discard($DrainFirst, $OnGuard);
                  }
               }
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  break;
               }
               continue;
            }

            if ($Ready === [] && $this->revisit === []) {
               if (
                  ($Timers->pending !== 0 && ($Timers->monotonic <= 0 || (int) hrtime(true) >= $Timers->monotonic))
                  || ($Fibers->timed && ($Fibers->nextDeadline <= 0.0 || microtime(true) >= $Fibers->nextDeadline))
               ) {
                  $this->tick();
               }

               continue;
            }

            // @ Ready watchers → read & write maps inline under gc_disable() (outer catch
            //   restores $collectGc on async-signal throw) so `$Watcher = null; $Ready = [];`
            //   neither splits across a 2nd GC fork nor pays a method-frame return teardown
            //   that could fire GC after gc_enable()
            $read = [];
            $write = [];
            $hangups = [];
            $edge = $Kernel->edge;
            if ($Ready !== []) {
               $harvested = [];
               $collectGc = gc_enabled();
               if ($collectGc) {
                  gc_disable();
               }
               foreach ($Ready as $Watcher) {
                  /** @var int $id */
                  $id = $Watcher->getData();
                  if ($edge) {
                     $harvested[$id] = true;
                  }

                  $readable = $Watcher->hasTriggered(Event::Read);
                  $writes = isSet($this->writes[$id]);
                  $writable = $writes && $Watcher->hasTriggered(Event::Write);
                  if ($edge) {
                     $rdhup = $Watcher->hasTriggered(Event::ReadHangUp);
                     $errHup = $Watcher->hasTriggered(Event::HangUp) || $Watcher->hasTriggered(Event::Error);
                     if ($rdhup || $errHup) {
                        $hangups[$id] = true;
                        $readable = true;
                        if ($errHup) {
                           $writable = $writes;
                        }
                     }
                  }
                  else if (
                     ($readable === false || ($writes && $writable === false))
                     && ($Watcher->hasTriggered(Event::HangUp) || $Watcher->hasTriggered(Event::Error))
                  ) {
                     $readable = true;
                     $writable = $writes;
                  }

                  if ($readable && isSet($this->reads[$id])) {
                     $read[$id] = $this->reads[$id];
                  }
                  if ($writable) {
                     $write[$id] = $this->writes[$id];
                  }
               }
               $Watcher = null;
               $Ready = [];
               if ($collectGc) {
                  $collectGc = false;
                  gc_enable();
               }
               if (
                  $collectAsync
                  && (
                     $this->loop === false // @phpstan-ignore identical.alwaysFalse
                     || $this->generation !== $wakeupGeneration // @phpstan-ignore notIdentical.alwaysFalse
                     || $Kernel->open === false // @phpstan-ignore identical.alwaysFalse
                     || $Kernel->pid !== $wakeupPid
                     || $Kernel->pid !== getmypid()
                  )
               ) {
                  if (
                     $harvested !== []
                     && $Kernel->open // @phpstan-ignore booleanAnd.rightAlwaysTrue
                     && $Kernel->pid === $wakeupPid
                     && $this->generation === $wakeupGeneration // @phpstan-ignore identical.alwaysTrue
                     && $wakeupPid === getmypid()
                  ) {
                     $Kernel->force($harvested);
                  }
                  $harvested = [];
                  if ($Kernel->open && $Kernel->pid !== getmypid()) { // @phpstan-ignore booleanAnd.leftAlwaysTrue
                     $Kernel->guard();
                  }
                  if ($read !== []) {
                     $DrainFirst = null;
                     Guard::drain($read, $DrainFirst, $OnGuard);
                     if ($DrainFirst !== null) {
                        Guard::discard($DrainFirst, $OnGuard);
                     }
                  }
                  if ($write !== []) {
                     $DrainFirst = null;
                     Guard::drain($write, $DrainFirst, $OnGuard);
                     if ($DrainFirst !== null) {
                        Guard::discard($DrainFirst, $OnGuard);
                     }
                  }
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     break;
                  }
                  continue;
               }
            }

            // @ Merge non-core persistent owners with buffered `unread_bytes > 0`
            if ($this->revisit !== []) {
               foreach ($this->revisit as $rid => $ownerOid) {
                  $RevisitPackage = $this->reading[$rid] ?? null;
                  if (
                     is_object($RevisitPackage)
                     && spl_object_id($RevisitPackage) === $ownerOid
                     && isSet($this->reads[$rid])
                     && is_resource($this->reads[$rid])
                  ) {
                     if (isSet($read[$rid]) === false) {
                        // ? Bytes a timer, Fiber or sibling owner consumed since the
                        //   revisit leave nothing to report (level semantics); a
                        //   crypto stream stays queued, as OpenSSL may still hold some
                        $gc = gc_enabled();
                        if ($gc) {
                           gc_disable();
                        }
                        $meta = @stream_get_meta_data($this->reads[$rid]);
                        $buffered = $meta['unread_bytes'] > 0 || isSet($meta['crypto']);
                        unset($meta);
                        if ($gc) {
                           gc_enable();
                        }
                        if ($buffered) {
                           $read[$rid] = $this->reads[$rid];
                        }
                        else {
                           unset($this->revisit[$rid]);
                        }
                     }
                  }
                  else {
                     unset($this->revisit[$rid]);
                  }
               }
               $RevisitPackage = null;
               if ($read === [] && $write === []) {
                  if ($harvested !== []) {
                     if (
                        $Kernel->open // @phpstan-ignore booleanAnd.leftAlwaysTrue
                        && $Kernel->pid === $wakeupPid
                        && $this->generation === $wakeupGeneration // @phpstan-ignore identical.alwaysTrue
                        && $wakeupPid === getmypid()
                     ) {
                        $Kernel->force($harvested);
                     }
                     $harvested = [];
                  }
                  if (
                     ($Timers->pending !== 0 && ($Timers->monotonic <= 0 || (int) hrtime(true) >= $Timers->monotonic))
                     || ($Fibers->timed && ($Fibers->nextDeadline <= 0.0 || microtime(true) >= $Fibers->nextDeadline))
                  ) {
                     $this->tick();
                  }

                  continue;
               }
            }

            // ! One monotonic wakeup stamp and active PID for the whole dispatch pass
            $this->wakeNS = (int) hrtime(true);
            $wakeupPid = $Kernel->pid;
            $pidFresh = true;

            // @ Hot-path zero-allocation read dispatch
            if ($read !== []) {
               $waveReads = count($read);
               if ($waveReads <= self::SLICE_BATCH) {
                  $multiListener = count($this->connecting) > 1;
                  $waveMutations = $this->State->mutations;
                  $consumed = 0;
                  $served = 0;
                  $slicedFallback = false;
                  foreach ($read as $id => $Socket) {
                     $consumed++;
                     if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                        break;
                     }

                     if ($Fibers->awaited !== 0 && isSet($Fibers->awaitingReads[$id])) {
                        $dispatched = $Fibers->dispatch(
                           $id,
                           self::SCHEDULE_READ,
                           $this->reads,
                           $this->writes,
                           $this->connecting,
                           $this->reading,
                           $this->writing,
                           $pidFresh ? $wakeupPid : 0,
                           true,
                        );
                        if ($Kernel->open && $Kernel->pid !== getmypid()) {
                           $Kernel->guard();
                        }
                        $pidFresh = true;
                        if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                           break;
                        }
                        if ($dispatched && isSet($this->reading[$id]) === false && isSet($this->connecting[$id]) === false) {
                           continue;
                        }
                     }

                     if (isSet($this->connecting[$id])) {
                        if ($multiListener) {
                           $ReadyListeners[$id] = $Socket;
                        }
                        else {
                           if ($Acceptor !== null) {
                              $Acceptor->receive($Socket);
                           }
                           else {
                              $Connections->connect();
                           }
                           if ($wakeupPid !== getmypid()) {
                              $Kernel->guard();
                           }
                           $pidFresh = true;
                           if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                              break;
                           }
                        }

                        continue;
                     }

                     /** @var null|Connections\Packages $Package */
                     $Package = $this->reading[$id] ?? null;
                     if ($Package !== null) {
                        if ($this->revisit !== []) {
                           unset($this->revisit[$id]);
                        }
                        $Package->reading($Socket);
                        if (($this->reading[$id] ?? null) !== $Package) {
                           if ($wakeupPid !== getmypid()) {
                              $Kernel->guard();
                           }
                           $Package = null;
                           if ($wakeupPid !== getmypid()) {
                              $Kernel->guard();
                           }
                           $pidFresh = true;
                           if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                              break;
                           }
                        }
                        else if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                           if ($Kernel->open && $Kernel->pid !== getmypid()) {
                              $Kernel->guard();
                           }
                           $Package = null;
                           if ($Kernel->open && $Kernel->pid !== getmypid()) {
                              $Kernel->guard();
                           }
                           break;
                        }
                        else {
                           if ($edge) {
                              if ($Package instanceof Drain) {
                                 if (
                                    $Package->drained
                                    && isSet($hangups[$id]) === false
                                    && isSet($this->writes[$id]) === false
                                    && ($Fibers->awaited === 0 || isSet($Fibers->awaitingReads[$id]) === false)
                                 ) {
                                    if (isSet($harvested[$id])) {
                                       unset($harvested[$id]);
                                       $this->exemptions++;
                                    }
                                    else if ($Kernel->forced !== [] && isSet($Kernel->forced[$id])) {
                                       $Kernel->spare($id);
                                       $this->exemptions++;
                                    }
                                 }
                              }
                              else if (is_resource($Socket) && ($this->reads[$id] ?? null) === $Socket) {
                                 $this->revisit($id, $Socket, spl_object_id($Package));
                                 if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                                    $Package = null;
                                    break;
                                 }
                              }
                           }
                           $Package = null;
                           $pidFresh = false;
                        }

                        // ? Low-frequency overrun guard on `<= SLICE_BATCH` waves: 0 mid-wave
                        //   `hrtime()` calls for <= 15 ready sockets, and any slow/pipelined
                        //   wave exceeding `SLICE_NS` (15 ms) hands remaining sockets (or a
                        //   deferred ready listener) to `slice()` for interleaving + overload.
                        if (
                           (++$served & 15) === 0
                           && ($consumed < $waveReads || $ReadyListeners !== [])
                           && ((int) hrtime(true) - $this->wakeNS) >= self::SLICE_NS
                        ) {
                           $slicedFallback = true;
                           $remaining = $consumed < $waveReads
                              ? array_slice($read, $consumed, null, true)
                              : [];
                           $this->slice(
                              $remaining,
                              $ReadyListeners,
                              $harvested,
                              $hangups,
                              $Acceptor,
                              $Connections,
                              $wakeupGeneration,
                              $wakeupPid,
                              $pidFresh,
                              true,
                              $waveMutations,
                           );
                           $remaining = [];
                           break;
                        }
                     }
                  }
                  if ($slicedFallback === false && $ReadyListeners !== [] && $this->loop && $this->generation === $wakeupGeneration) { // @phpstan-ignore booleanAnd.rightAlwaysTrue, identical.alwaysTrue
                     $this->accept($ReadyListeners, $Acceptor, $Connections, $wakeupGeneration, $wakeupPid, $pidFresh);
                  }
                  if ($slicedFallback === false && $served > 0 && $this->generation === $wakeupGeneration) { // @phpstan-ignore identical.alwaysTrue
                     $waveElapsed = (int) hrtime(true) - $this->wakeNS;
                     if ($waveElapsed > self::OVERLOAD_GRACE_NS) {
                        $this->overloadNS += ($waveElapsed - self::OVERLOAD_GRACE_NS);
                     }
                  }
               }
               else {
                  $this->slice(
                     $read,
                     $ReadyListeners,
                     $harvested,
                     $hangups,
                     $Acceptor,
                     $Connections,
                     $wakeupGeneration,
                     $wakeupPid,
                     $pidFresh,
                  );
               }
               if ($this->loop === false || $this->generation !== $wakeupGeneration || $Kernel->pid !== $wakeupPid) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                  $Kernel->guard();
                  $Socket = null;
                  $remaining = [];
                  $DrainFirst = null;
                  if ($ReadyListeners !== []) {
                     Guard::drain($ReadyListeners, $DrainFirst, $OnGuard);
                  }
                  Guard::drain($read, $DrainFirst, $OnGuard);
                  if ($DrainFirst !== null) {
                     Guard::discard($DrainFirst, $OnGuard);
                  }
               }
               else {
                  $Socket = null;
                  $remaining = [];
                  $ReadyListeners = [];
                  $read = [];
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $pidFresh = true;
               }
            }

            // ! Hand any unspared ET harvested ids to Kernel once per pass
            if ($harvested !== []) {
               if (
                  $Kernel->open
                  && $Kernel->pid === $wakeupPid
                  && $this->generation === $wakeupGeneration // @phpstan-ignore identical.alwaysTrue
                  && $wakeupPid === getmypid()
               ) {
                  $Kernel->force($harvested);
               }
               $harvested = [];
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
            }

            // @ Hot-path zero-allocation write dispatch
            if ($write !== [] && $this->loop && $this->generation === $wakeupGeneration) { // @phpstan-ignore booleanAnd.rightAlwaysTrue, identical.alwaysTrue
               foreach ($write as $id => $Socket) {
                  if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                     break;
                  }

                  if ($Fibers->awaited !== 0 && isSet($Fibers->awaitingWrites[$id])) {
                     $dispatched = $Fibers->dispatch(
                        $id,
                        self::SCHEDULE_WRITE,
                        $this->reads,
                        $this->writes,
                        $this->connecting,
                        $this->reading,
                        $this->writing,
                        $pidFresh ? $wakeupPid : 0,
                        true,
                     );
                     if ($Kernel->open && $Kernel->pid !== getmypid()) {
                        $Kernel->guard();
                     }
                     $pidFresh = true;
                     if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                        break;
                     }
                     if ($dispatched && isSet($this->writing[$id]) === false) {
                        continue;
                     }
                  }

                  /** @var null|Connections\Packages $Package */
                  $Package = $this->writing[$id] ?? null;
                  if ($Package !== null) {
                     $Package->writing($Socket);
                     if (($this->writing[$id] ?? null) !== $Package) {
                        if ($wakeupPid !== getmypid()) {
                           $Kernel->guard();
                        }
                        $Package = null;
                        if ($wakeupPid !== getmypid()) {
                           $Kernel->guard();
                        }
                        $pidFresh = true;
                        if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                           break;
                        }
                     }
                     else if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                        if ($Kernel->open && $Kernel->pid !== getmypid()) {
                           $Kernel->guard();
                        }
                        $Package = null;
                        if ($Kernel->open && $Kernel->pid !== getmypid()) {
                           $Kernel->guard();
                        }
                        break;
                     }
                     else {
                        $Package = null;
                        $pidFresh = false;
                     }
                  }
               }
               if ($this->loop === false || $this->generation !== $wakeupGeneration || $Kernel->pid !== $wakeupPid) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                  $Kernel->guard();
                  $Socket = null;
                  $DrainFirst = null;
                  Guard::drain($write, $DrainFirst, $OnGuard);
                  if ($DrainFirst !== null) {
                     Guard::discard($DrainFirst, $OnGuard);
                  }
               }
               else {
                  $Socket = null;
                  $write = [];
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
               }
            }
            else if ($write !== []) {
               $Kernel->guard();
               $DrainFirst = null;
               Guard::drain($write, $DrainFirst, $OnGuard);
               if ($DrainFirst !== null) {
                  Guard::discard($DrainFirst, $OnGuard);
               }
            }
         }

         while ($Fibers->graves) {
            $Fibers->reap(false);
         }
         // ? Abandon inherited parent context BEFORE flush() so a stopped forked child never calls renew()
         $Kernel->guard();
         if ($Kernel->dirty !== []) {
            $Kernel->flush($this->reads, $this->writes, $this->loop);
            if ($Kernel->open && $Kernel->pid !== getmypid()) {
               $Kernel->guard();
            }
         }

         $this->entered = false;
         $this->State->entered = false;
         $this->finished = microtime(true);
      }
      catch (Throwable $Throwable) {
         try {
            $this->slicing = false;
            $this->freshPending = [];
            $this->fresh = [];
            if ($collectGc) {
               $collectGc = false;
               gc_enable();
            }
            $Kernel->guard();
            if ($harvested !== []) {
               if ($Kernel->open && $Kernel->pid === $wakeupPid && $this->generation === $wakeupGeneration) {
                  $Kernel->force($harvested);
               }
               $harvested = [];
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
            }
            $DrainFirst = null;
            if ($Watcher !== null) {
               try {
                  $Watcher = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($Dtor, $OnGuard);
               }
               $Kernel->guard();
            }
            if ($Package !== null) {
               try {
                  $Package = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($Dtor, $OnGuard);
               }
               $Kernel->guard();
            }
            if ($Socket !== null) {
               try {
                  $Socket = null;
               }
               catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                  Guard::discard($Dtor, $OnGuard);
               }
               $Kernel->guard();
            }
            if (is_array($Ready) && $Ready !== []) {
               Guard::drain($Ready, $DrainFirst, $OnGuard);
            }
            if ($ReadyListeners !== []) {
               Guard::drain($ReadyListeners, $DrainFirst, $OnGuard);
            }
            $remaining = [];
            if ($read !== []) {
               Guard::drain($read, $DrainFirst, $OnGuard);
            }
            if ($write !== []) {
               Guard::drain($write, $DrainFirst, $OnGuard);
            }
            if ($DrainFirst !== null) {
               Guard::discard($DrainFirst, $OnGuard);
            }
            $this->Kernel->guard();
         }
         finally {
            $this->entered = false;
            $this->State->entered = false;
            $this->finished = microtime(true);
         }
         throw $Throwable;
      }
   }

   /**
    * Schedule a suspended Fiber for resumption in the event loop.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
   {
      if ($value === null && $this->Fibers->bypass($Fiber)) {
         return true;
      }

      if ($value instanceof Delay) {
         // ! Guard before Delay admission so a child forked prior to `sleep()`
         //   never stamps its timer onto the parent's generation or retains
         //   the parent's epoll FD (`PHP-1`).
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }
         if (pcntl_async_signals() === false) {
            // ! Hold GC off across `Fibers::delay()` AND its callee parameter
            //   teardown so cyclic GC cannot run a forking destructor mid-call.
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $delayed = $this->Fibers->delay($Fiber, $value, true);
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $DelayError) { // @phpstan-ignore catch.neverThrown
               if ($gc) {
                  gc_enable();
               }
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }

               throw $DelayError;
            }
            if ($delayed) {
               return true;
            }
         }
      }

      $Active = $Fiber;
      unset($Fiber);
      try {
         $result = $this->Fibers->schedule(
            $Active,
            $value,
            $flag,
            $this->reads,
            $this->writes,
            $this->connecting,
            $this->reading,
            $this->writing,
         );
      }
      catch (Throwable $Throwable) {
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }

         throw $Throwable;
      }

      if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
         $this->Kernel->guard();
      }

      return $result;
   }

   /**
    * Bind callbacks around every scheduled execution segment of a Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function bind (Fiber $Fiber, Closure $Enter, Closure $Leave): void
   {
      $this->Fibers->bind($Fiber, $Enter, $Leave);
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
      $this->Fibers->attach($Fiber, $Context, $Enter, $Leave, $Token, $Parked);
   }

   /**
    * Deliver a Throwable at the suspension point of one scheduled Fiber.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public function interrupt (Fiber $Fiber, Throwable $Throwable): bool
   {
      $Active = $Fiber;
      unset($Fiber);
      try {
         return $this->Fibers->interrupt(
            $Active,
            $Throwable,
            $this->reads,
            $this->writes,
            $this->connecting,
            $this->reading,
            $this->writing,
         );
      }
      finally {
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }
      }
   }

   /**
    * Stop the event loop and release every registered socket, timer, signal
    * handler, binding, and parked Fiber safely.
    */
   public function destroy (): void
   {
      $this->generation++;
      $this->State->generation = $this->generation;
      $this->State->mutations++;
      $First = null;
      $OnGuard = $this->OnGuard;

      // 1. Pin every parked Fiber in `$Graveyard` and clear queues BEFORE stream teardown
      $this->Fibers->collect();
      $this->loop = false;

      // 2. Abandon kernel context FIRST so stream teardown cannot strip inherited parent watches
      $this->Kernel->abandon();
      Guard::drain($this->reads, $First, $OnGuard);
      Guard::drain($this->writes, $First, $OnGuard);
      $this->passes = 0;
      $this->inspected = 0;
      $this->readSweep = 0;
      $this->writeSweep = 0;
      $this->slicing = false;
      $this->freshPending = [];
      $this->fresh = [];
      $this->revisit = [];
      $this->overloadNS = 0;

      // 3. Payload maps
      Guard::drain($this->connecting, $First, $OnGuard);
      Guard::drain($this->reading, $First, $OnGuard);
      Guard::drain($this->writing, $First, $OnGuard);

      // 4. Fiber bindings & timers
      $this->Fibers->clear($First);
      $this->Timers->clear($First, $OnGuard);

      // 5. Signals — restore original dispositions
      foreach (array_keys($this->Handlers) as $signal) {
         try {
            $this->untrap($signal);
         }
         catch (Throwable $Throwable) {
            $this->Kernel->guard();
            if ($First === null) {
               $First = $Throwable;
            }
            else {
               Guard::discard($Throwable, $OnGuard);
            }
         }
         finally {
            $this->Kernel->guard();
         }
      }

      $this->loop = false;

      // 6. Safe-point reap on clean queues
      $this->Fibers->reap(false);
      $this->Kernel->guard();

      if ($First !== null) {
         throw $First;
      }
   }

   /**
    * The trampoline installed for every signal trapped on this loop.
    */
   private function relay (int $signal): void
   {
      $Handler = $this->Handlers[$signal] ?? null;
      if ($Handler === null) {
         if (pcntl_signal_get_handler($signal) === $this->Trampoline) {
            pcntl_signal($signal, SIG_DFL);
         }

         return;
      }

      $OnGuard = $this->OnGuard;
      $this->Kernel->guard();
      try {
         $Handler($signal);
      }
      catch (Throwable $Throwable) {
         $this->Kernel->guard();
         try {
            Throwables::notify($Throwable, ['origin' => 'loop.signal', 'signal' => $signal]);
         }
         finally {
            Guard::discard($Throwable, $OnGuard);
         }
      }
      finally {
         $this->Kernel->guard();
         try {
            unset($Handler);
         }
         catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
            $this->Kernel->guard();
            try {
               Throwables::notify($Dtor, ['origin' => 'loop.signal', 'signal' => $signal]);
            }
            finally {
               Guard::discard($Dtor, $OnGuard);
            }
         }
         finally {
            $this->Kernel->guard();
         }
      }
   }

   /**
    * Drain evicted Fibers at the safe point outside every queue walk
    * (cold helper keeping `loop()` free of a 0-iteration `while` loop for JIT).
    */
   private function reap (null|float $wait): null|float
   {
      $Kernel = $this->Kernel;
      $Timers = $this->Timers;
      $Fibers = $this->Fibers;

      while ($Fibers->graves) {
         $reapMutations = $this->State->mutations;
         $unwound = $Fibers->reap(false);
         if ($Kernel->open && $Kernel->pid !== getmypid()) {
            $Kernel->guard();
         }
         if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
            break;
         }
         if (($unwound || $this->State->mutations !== $reapMutations) && ($Timers->pending !== 0 || $Fibers->timed)) {
            $timerWait = null;
            $timerDue = false;
            if ($Timers->pending !== 0) {
               if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
                  $timerWait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
               }
               else {
                  $timerDue = true;
               }
            }
            if (
               $timerDue === false
               && (
                  $Fibers->timed === false
                  || ($Fibers->nextDeadline > 0.0 && ($nowWall = microtime(true)) < $Fibers->nextDeadline)
               )
            ) {
               if ($Fibers->timed) {
                  $fiberWait = $Fibers->nextDeadline - $nowWall;
                  $wait = ($timerWait === null || $fiberWait < $timerWait) ? $fiberWait : $timerWait;
               }
               else {
                  $wait = $timerWait;
               }
            }
            else {
               $wait = $this->tick();
            }
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               break;
            }
         }
      }

      return $wait;
   }

   /**
    * Tick timers and timed I/O Fibers and return the nearest remaining wait in seconds.
    */
   private function tick (): null|float
   {
      $Timers = $this->Timers;
      if ($Timers->pending !== 0) {
         if ($Timers->monotonic > 0 && ($nowNs = (int) hrtime(true)) < $Timers->monotonic) {
            $wait = ($Timers->monotonic - $nowNs) / 1_000_000_000;
         }
         else {
            $wait = $Timers->tick($this->OnRunning, $this->OnGuard);
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            if ($this->loop === false) {
               return null;
            }
         }
      }
      else {
         $wait = null;
      }

      $Fibers = $this->Fibers;
      if ($Fibers->timed) {
         $nowWall = microtime(true);
         if ($Fibers->nextDeadline > 0.0 && $nowWall < $Fibers->nextDeadline) {
            $fiberWait = $Fibers->nextDeadline - $nowWall;
            if ($wait === null || $fiberWait < $wait) {
               $wait = $fiberWait;
            }
         }
         else {
            $expired = $Fibers->expire(
               $nowWall,
               $wait,
               $this->reads,
               $this->writes,
               $this->connecting,
               $this->reading,
               $this->writing,
            );
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
               return null;
            }
            if ($expired && $Timers->pending !== 0) {
               $timerWait = $Timers->bound();
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
               if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                  return null;
               }
               if ($timerWait !== null && $timerWait <= 0.0) {
                  $timerWait = $Timers->tick($this->OnRunning, $this->OnGuard);
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     return null;
                  }
                  $wait = $Fibers->bound(microtime(true));
                  if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                     $this->Kernel->guard();
                  }
                  if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                     return null;
                  }
               }
               if ($timerWait !== null && ($wait === null || $timerWait < $wait)) {
                  $wait = $timerWait;
               }
            }
         }
      }

      return $wait;
   }

   /**
    * Drop closed descriptors from `$reads`/`$writes` and release awaiting Fibers back to ticks.
    *
    * Periodic sweeps scan at most `SWEEP_BUDGET` entries per table via the
    * array's internal pointer (O(1) per step) to bound latency at CON-1M;
    * `full: true` scans every registered descriptor (used on wait errors and
    * awaited-descriptor close detection).
    */
   private function sweep (bool $full = true): bool
   {
      $dropped = false;
      if ($full && $this->Fibers->awaited > 0) {
         $this->inspected = (int) hrtime(true);
      }

      if ($full) {
         $this->readSweep = 0;
         $this->writeSweep = 0;
         foreach ($this->reads as $id => $Socket) {
            if (is_resource($Socket)) {
               continue;
            }
            $generation = $this->generation;
            $this->prune($id, false);
            $dropped = true;
            if ($this->loop === false || $this->generation !== $generation) {
               return $dropped;
            }
         }

         foreach ($this->writes as $id => $Socket) {
            if (is_resource($Socket)) {
               continue;
            }
            $generation = $this->generation;
            $this->prune($id, true);
            $dropped = true;
            if ($this->loop === false || $this->generation !== $generation) {
               return $dropped;
            }
         }

         return $dropped;
      }

      $closedReads = [];
      if ($this->reads !== []) {
         // ! Suppress cyclic GC across the pure-C local move so `$this->reads = []`
         //   can never run userland destructors while empty, and `next()`/`reset()`
         //   never turn `$this->reads` into IS_REFERENCE (0 COW)
         $gc = gc_enabled();
         $reads = $this->reads;
         try {
            if ($gc) {
               gc_disable();
            }
            $this->reads = [];
            if ($this->readSweep <= 0) {
               $this->readSweep = count($reads);
               reset($reads);
            }
            $budget = min(self::SWEEP_BUDGET, $this->readSweep);
            while ($budget-- > 0) {
               $id = key($reads);
               if ($id === null) { // @phpstan-ignore identical.alwaysFalse
                  $this->readSweep = 0;
                  reset($reads);
                  break;
               }
               if (is_resource(current($reads)) === false) {
                  $closedReads[] = $id;
               }
               next($reads);
               $this->readSweep--;
            }
            if ($this->readSweep <= 0 || key($reads) === null) { // @phpstan-ignore identical.alwaysFalse
               $this->readSweep = 0;
               reset($reads);
            }
         }
         finally {
            $this->reads = $reads;
            unset($reads);
            if ($gc) {
               gc_enable();
            }
         }
      }
      else {
         $this->readSweep = 0;
      }
      foreach ($closedReads as $id) {
         if (isset($this->reads[$id]) && is_resource($this->reads[$id]) === false) {
            $generation = $this->generation;
            $this->prune($id, false);
            $dropped = true;
            if ($this->loop === false || $this->generation !== $generation) {
               return $dropped;
            }
         }
      }

      $closedWrites = [];
      if ($this->writes !== []) {
         $gc = gc_enabled();
         $writes = $this->writes;
         try {
            if ($gc) {
               gc_disable();
            }
            $this->writes = [];
            if ($this->writeSweep <= 0) {
               $this->writeSweep = count($writes);
               reset($writes);
            }
            $budget = min(self::SWEEP_BUDGET, $this->writeSweep);
            while ($budget-- > 0) {
               $id = key($writes);
               if ($id === null) { // @phpstan-ignore identical.alwaysFalse
                  $this->writeSweep = 0;
                  reset($writes);
                  break;
               }
               if (is_resource(current($writes)) === false) {
                  $closedWrites[] = $id;
               }
               next($writes);
               $this->writeSweep--;
            }
            if ($this->writeSweep <= 0 || key($writes) === null) { // @phpstan-ignore identical.alwaysFalse
               $this->writeSweep = 0;
               reset($writes);
            }
         }
         finally {
            $this->writes = $writes;
            unset($writes);
            if ($gc) {
               gc_enable();
            }
         }
      }
      else {
         $this->writeSweep = 0;
      }
      foreach ($closedWrites as $id) {
         if (isset($this->writes[$id]) && is_resource($this->writes[$id]) === false) {
            $generation = $this->generation;
            $this->prune($id, true);
            $dropped = true;
            if ($this->loop === false || $this->generation !== $generation) {
               return $dropped;
            }
         }
      }

      return $dropped;
   }

   /**
    * Extract and tear down one closed descriptor safely so a throwing payload
    * destructor never skips `Kernel::mark()` or awaiting Fiber release.
    */
   private function prune (int $id, bool $write): void
   {
      $generation = $this->generation;
      $this->Kernel->guard();

      $First = null;
      $Second = null;
      if ($write) {
         $First = $this->writing[$id] ?? null;
         unset($this->writes[$id], $this->writing[$id]);
         $Queued = $this->Fibers->awaited !== 0
            ? $this->Fibers->extract($id, self::SCHEDULE_WRITE)
            : [];
      }
      else {
         $First = $this->reading[$id] ?? null;
         $Second = $this->connecting[$id] ?? null;
         unset($this->reads[$id], $this->reading[$id], $this->connecting[$id], $this->revisit[$id]);
         $Queued = $this->Fibers->awaited !== 0
            ? $this->Fibers->extract($id, self::SCHEDULE_READ)
            : [];
      }
      $this->Kernel->mark($id);
      $this->State->mutations++;

      /** @var bool $thrown */
      $thrown = false;
      try {
         if ($First !== null) {
            try {
               unset($First);
            }
            catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
               $thrown = true;
               throw $Throwable;
            }
            finally {
               $this->Kernel->guard();
            }
         }
      }
      finally {
         try {
            if ($Second !== null) {
               try {
                  unset($Second);
               }
               catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
                  if ($thrown === false) {
                     $thrown = true;
                     throw $Throwable;
                  }
                  Guard::discard($Throwable, $this->OnGuard);
               }
               finally {
                  $this->Kernel->guard();
               }
            }
         }
         finally {
            if ($Queued !== []) {
               $this->Fibers->release(
                  $Queued,
                  $generation,
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
                  $thrown,
               );
            }
         }
      }
   }

   /**
    * Check descriptors Fibers await (with adaptive cooldown above `INSPECT_DIRECT`),
    * sweeping when one was closed.
    */
   private function inspect (null|float &$wait): bool
   {
      $awaited = $this->Fibers->awaited;
      if ($awaited > self::INSPECT_DIRECT) {
         $now = (int) hrtime(true);
         $interval = max(self::INSPECT_FLOOR, $awaited * self::INSPECT_BUDGET);
         if ($this->inspected !== 0) {
            $remaining = $interval - ($now - $this->inspected);
            if ($remaining > 0) {
               $seconds = $remaining / 1_000_000_000.0;
               if ($wait === null || $seconds < $wait) {
                  $wait = $seconds;
               }

               return false;
            }
         }
         $this->inspected = $now;
      }

      if ($this->Fibers->probe($this->reads, $this->writes)) {
         return $this->sweep();
      }

      return false;
   }

   /**
    * Admit a descriptor through `Kernel::check()` with fork-guard around
    * return frame teardown and bounded retry if a return-teardown GC callback
    * mutated loop state (`PHP-1`). Fails closed when retries exhaust.
    *
    * Main-stack fast path avoids `try/finally` so OPcache tracing JIT compiles
    * `admit()`; nested Fibers, async signals, throws, and exhaustion delegate
    * to `verify()` / `revert()`.
    *
    * @param resource $Socket
    */
   private function admit (
      mixed $Socket,
      int $flag,
      int $entryGeneration,
      int $entryMutations,
      bool &$async = false,
   ): bool
   {
      if (Fiber::getCurrent() !== null || pcntl_async_signals()) {
         return $this->verify($Socket, $flag, $entryGeneration, $entryMutations, $async);
      }

      $callerMasked = $async;
      $reMasked = false;
      try {
         for ($pass = 0; $pass < 8; $pass++) {
            try {
               $ok = $this->Kernel->check($Socket, $flag, $this->reads, $this->writes, $entryGeneration);
            }
            catch (Throwable $CheckThrowable) {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }

               throw $CheckThrowable;
            }
            if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
               $this->Kernel->guard();
            }
            if ($ok === false || $this->generation !== $entryGeneration || $this->Kernel->open === false) {
               return false;
            }
            if ($this->State->mutations === $entryMutations) {
               // ? If `stream_cast()` enabled async signals inside `Kernel::check()`, mask
               //   BEFORE returning `true` so caller's table commit cannot be torn or orphaned (R32-H3)
               if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (stream_cast() may enable async signals)
                  $reMasked = false;
                  Guard::mask($reMasked);
                  if ($reMasked) {
                     $async = true;
                  }
               }

               return true;
            }
            $entryMutations = $this->State->mutations;
         }
      }
      catch (Throwable $Throwable) {
         $this->revert($Socket, $callerMasked, $reMasked, true);

         throw $Throwable;
      }

      $this->revert($Socket, $callerMasked, false, false);

      return false;
   }

   /**
    * Nested-Fiber / async-signal admission path using `try/finally` (`PHP-1`).
    *
    * @param resource $Socket
    */
   private function verify (
      mixed $Socket,
      int $flag,
      int $entryGeneration,
      int $entryMutations,
      bool &$async = false,
   ): bool
   {
      $callerMasked = $async;
      $reMasked = false;
      try {
         for ($pass = 0; $pass < 8; $pass++) {
            try {
               $ok = $this->Kernel->check($Socket, $flag, $this->reads, $this->writes, $entryGeneration);
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
            if ($ok === false || $this->generation !== $entryGeneration || $this->Kernel->open === false) {
               return false;
            }
            if ($this->State->mutations === $entryMutations) {
               if (pcntl_async_signals()) {
                  $reMasked = false;
                  Guard::mask($reMasked);
                  if ($reMasked) {
                     $async = true;
                  }
               }

               return true;
            }
            $entryMutations = $this->State->mutations;
         }
      }
      catch (Throwable $Throwable) {
         $this->revert($Socket, $callerMasked, $reMasked, true);

         throw $Throwable;
      }

      $this->revert($Socket, $callerMasked, false, false);

      return false;
   }

   /**
    * Cold rollback for `admit()` / `verify()` after a throw or retry exhaustion.
    *
    * @param resource $Socket
    */
   private function revert (
      mixed $Socket,
      bool $callerMasked,
      bool $reMasked,
      bool $throwing,
   ): void
   {
      $id = (int) $Socket;
      $asyncDrop = false;
      $gc = false;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($asyncDrop);
         }
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         $this->Kernel->mark($id);
         $this->State->mutations++;
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->entered === false && isSet($this->reads[$id]) === false && isSet($this->writes[$id]) === false) {
            try {
               $this->Kernel->drop($id, $this->reads, $this->writes);
            }
            finally {
               if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
                  $this->Kernel->guard();
               }
            }
         }
      }
      finally {
         if ($gc) {
            gc_enable();
         }
         if ($callerMasked === false) {
            if ($throwing && ($asyncDrop || $reMasked)) {
               Guard::sync(true, false, $this->OnGuard);
            }
            else if ($throwing === false && $asyncDrop) {
               Guard::sync($asyncDrop, true, $this->OnGuard);
            }
         }
      }
   }

   /**
    * Cold bounded-slice read dispatch for massive (`> SLICE_BATCH`) waves:
    * hoists ready non-Fiber-awaited listeners ahead of client reads, interleaves
    * timers/probes/accepts every `SLICE_NS` (15 ms), and accrues `$overloadNS`
    * only when a wave genuinely overruns `SLICE_NS` (H-HSC-38).
    *
    * Extracted out of `loop()` so steady-state waves (`<= SLICE_BATCH`) execute
    * with zero slicing locals, zero per-socket `$sliced` branches, and smaller
    * JIT register pressure.
    *
    * @param array<int, resource> $read
    * @param array<int, resource> $ReadyListeners
    * @param array<int, true> $harvested
    * @param array<int, true> $hangups
    */
   private function slice (
      array &$read,
      array &$ReadyListeners,
      array &$harvested,
      array $hangups,
      null|Acceptor $Acceptor,
      Connections $Connections,
      int $wakeupGeneration,
      int $wakeupPid,
      bool $pidFresh,
      bool $preOverran = false,
      null|int $waveMutations = null,
   ): void
   {
      $Kernel = $this->Kernel;
      $Fibers = $this->Fibers;
      $OnGuard = $this->OnGuard;
      $State = $this->State;
      $multiListener = count($this->connecting) > 1;
      $sliceStart = $this->wakeNS;
      $lastAccountedNS = $sliceStart;
      $overloadArmedAt = $sliceStart + self::OVERLOAD_GRACE_NS;
      /** @var array<int, true> $interleavedListeners */
      $interleavedListeners = [];
      $served = 0;
      $Socket = null;
      $Package = null;
      // ! Snapshot `$State->mutations` before hoisting (or inherit the pre-wave
      //   snapshot on `preOverran` handoffs) so per-socket FD-reuse lookups run
      //   only after a real table mutation (0 hash lookups on clean waves).
      $sliceMutations = $waveMutations ?? $State->mutations;

      $this->slicing = true;
      try {
         foreach ($this->connecting as $cid => $_) {
            if (
               isSet($read[$cid])
               && ($State->mutations === $sliceMutations || ($this->reads[$cid] ?? null) === $read[$cid])
               && ($Fibers->awaited === 0 || isSet($Fibers->awaitingReads[$cid]) === false)
            ) {
               $ReadyListeners[$cid] = $read[$cid];
               unset($read[$cid]);
            }
         }
         if ($ReadyListeners !== []) {
            $pidFresh = $this->accept($ReadyListeners, $Acceptor, $Connections, $wakeupGeneration, $wakeupPid, $pidFresh);
            $ReadyListeners = [];
            if ($preOverran === false) {
               $sliceStart = (int) hrtime(true);
            }
         }
         if ($preOverran && $this->loop && $this->generation === $wakeupGeneration) { // @phpstan-ignore booleanAnd.rightAlwaysTrue, identical.alwaysTrue
            $nowNS = (int) hrtime(true);
            $fromNS = $lastAccountedNS > $overloadArmedAt ? $lastAccountedNS : $overloadArmedAt;
            if ($nowNS > $fromNS) {
               $this->overloadNS += ($nowNS - $fromNS);
            }
            $lastAccountedNS = $nowNS;
            $pidFresh = $this->interleave(
               $Acceptor,
               $Connections,
               $wakeupGeneration,
               $wakeupPid,
               $pidFresh,
               $interleavedListeners,
            );
            if ($this->generation === $wakeupGeneration) { // @phpstan-ignore identical.alwaysTrue
               $afterNS = (int) hrtime(true);
               $fromNS = $lastAccountedNS > $overloadArmedAt ? $lastAccountedNS : $overloadArmedAt;
               if ($afterNS > $fromNS) {
                  $this->overloadNS += ($afterNS - $fromNS);
               }
               $lastAccountedNS = $afterNS;
               $sliceStart = $afterNS;
            }
         }

         foreach ($read as $id => $Socket) {
            if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
               break;
            }
            // ? Guard against FD reuse only once `$this->reads` / tables actually mutated.
            if ($State->mutations !== $sliceMutations && ($this->reads[$id] ?? null) !== $Socket) {
               continue;
            }

            if ($Fibers->awaited !== 0 && isSet($Fibers->awaitingReads[$id])) {
               $dispatched = $Fibers->dispatch(
                  $id,
                  self::SCHEDULE_READ,
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
                  $pidFresh ? $wakeupPid : 0,
                  true,
               );
               if ($Kernel->open && $Kernel->pid !== getmypid()) {
                  $Kernel->guard();
               }
               $pidFresh = true;
               if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                  break;
               }
               if ($dispatched && isSet($this->reading[$id]) === false && isSet($this->connecting[$id]) === false) {
                  continue;
               }
            }

            if (isSet($this->connecting[$id])) {
               if (isSet($interleavedListeners[$id])) {
                  continue;
               }
               if ($multiListener) {
                  $ReadyListeners[$id] = $Socket;
               }
               else {
                  if ($Acceptor !== null) {
                     $Acceptor->receive($Socket);
                  }
                  else {
                     $Connections->connect();
                  }
                  if ($wakeupPid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $pidFresh = true;
                  if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                     break;
                  }
               }

               continue;
            }

            /** @var null|Connections\Packages $Package */
            $Package = $this->reading[$id] ?? null;
            if ($Package !== null) {
               if ($this->revisit !== []) {
                  unset($this->revisit[$id]);
               }
               $Package->reading($Socket);
               if (($this->reading[$id] ?? null) !== $Package) {
                  if ($wakeupPid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $Package = null;
                  if ($wakeupPid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $pidFresh = true;
                  if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                     break;
                  }
               }
               else if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $Package = null;
                  if ($Kernel->open && $Kernel->pid !== getmypid()) {
                     $Kernel->guard();
                  }
                  break;
               }
               else {
                  if ($Kernel->edge) {
                     if ($Package instanceof Drain) {
                        if (
                           $Package->drained
                           && isSet($hangups[$id]) === false
                           && isSet($this->writes[$id]) === false
                           && ($Fibers->awaited === 0 || isSet($Fibers->awaitingReads[$id]) === false)
                        ) {
                           if (isSet($harvested[$id])) {
                              unset($harvested[$id]);
                              $this->exemptions++;
                           }
                           else if ($Kernel->forced !== [] && isSet($Kernel->forced[$id])) {
                              $Kernel->spare($id);
                              $this->exemptions++;
                           }
                        }
                     }
                     else if (is_resource($Socket) && ($this->reads[$id] ?? null) === $Socket) {
                        $this->revisit($id, $Socket, spl_object_id($Package));
                        if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
                           $Package = null;
                           break;
                        }
                     }
                  }
                  $Package = null;
                  $pidFresh = false;
               }

               if ((++$served & 15) === 0) {
                  $nowNS = (int) hrtime(true);
                  if ($nowNS - $sliceStart >= self::SLICE_NS) {
                     $fromNS = $lastAccountedNS > $overloadArmedAt ? $lastAccountedNS : $overloadArmedAt;
                     if ($nowNS > $fromNS) {
                        $this->overloadNS += ($nowNS - $fromNS);
                     }
                     $lastAccountedNS = $nowNS;
                     $pidFresh = $this->interleave(
                        $Acceptor,
                        $Connections,
                        $wakeupGeneration,
                        $wakeupPid,
                        $pidFresh,
                        $interleavedListeners,
                     );
                     if ($this->generation !== $wakeupGeneration) { // @phpstan-ignore notIdentical.alwaysFalse
                        break;
                     }
                     $afterNS = (int) hrtime(true);
                     $fromNS = $lastAccountedNS > $overloadArmedAt ? $lastAccountedNS : $overloadArmedAt;
                     if ($afterNS > $fromNS) {
                        $this->overloadNS += ($afterNS - $fromNS);
                     }
                     $lastAccountedNS = $afterNS;
                     if ($this->loop === false) { // @phpstan-ignore identical.alwaysFalse
                        break;
                     }
                     $sliceStart = $afterNS;
                  }
               }
            }
         }
         $Socket = null;
      }
      catch (Throwable $Throwable) {
         $this->slicing = false;
         $this->freshPending = [];
         $this->fresh = [];
         $Kernel->guard();
         if ($Package !== null) {
            try {
               $Package = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            $Kernel->guard();
         }
         if ($Socket !== null) {
            try {
               $Socket = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            $Kernel->guard();
         }
         throw $Throwable;
      }

      if ($this->generation === $wakeupGeneration) { // @phpstan-ignore identical.alwaysTrue
         $nowNS = (int) hrtime(true);
         $fromNS = $lastAccountedNS > $overloadArmedAt ? $lastAccountedNS : $overloadArmedAt;
         if ($nowNS > $fromNS) {
            $this->overloadNS += ($nowNS - $fromNS);
         }
      }
      $this->slicing = false;
      $this->freshPending = [];
      $this->fresh = [];

      if ($ReadyListeners !== [] && $interleavedListeners !== []) {
         foreach ($interleavedListeners as $lid => $_) {
            unset($ReadyListeners[$lid]);
         }
      }
      if ($ReadyListeners !== [] && $this->loop && $this->generation === $wakeupGeneration) { // @phpstan-ignore booleanAnd.rightAlwaysTrue, identical.alwaysTrue
         $this->accept($ReadyListeners, $Acceptor, $Connections, $wakeupGeneration, $wakeupPid, $pidFresh);
      }
   }

   /**
    * Round-robin dispatch across simultaneously ready listening sockets,
    * dividing the accept burst budget fairly across active listeners.
    *
    * Straight-line normal cleanup + `catch` (no `finally`) avoids PHP's
    * `ZEND_FAST_CALL`/`ZEND_FAST_RET` tracing-JIT abort on hot multi-listener
    * accepts while preserving identical Guard destructor isolation on throw.
    *
    * @param array<int, resource> $ReadyListeners
    */
   private function accept (
      array &$ReadyListeners,
      null|Acceptor $Acceptor,
      Connections $Connections,
      int $wakeupGeneration,
      int $wakeupPid,
      bool $pidFresh,
   ): bool
   {
      $Kernel = $this->Kernel;
      $ActiveListeners = [];
      $ReadyListener = null;
      $Candidate = null;
      $OnGuard = $this->OnGuard;

      try {
         if (count($ReadyListeners) === 1) {
            $ReadyListener = $ReadyListeners[array_key_first($ReadyListeners)];
            if (is_resource($ReadyListener) && isSet($this->connecting[(int) $ReadyListener])) {
               if ($Acceptor !== null) {
                  $Acceptor->receive($ReadyListener);
               }
               else {
                  $Connections->connect();
               }
               if ($wakeupPid !== getmypid()) {
                  $Kernel->guard();
               }
               $pidFresh = true;
            }
            $ReadyListener = null;
         }
         else {
            foreach ($ReadyListeners as $Candidate) {
               if (is_resource($Candidate) && isSet($this->connecting[(int) $Candidate])) {
                  $ActiveListeners[] = $Candidate;
               }
            }
            $Candidate = null;
            $readyCount = count($ActiveListeners);
            if ($readyCount === 1) {
               $ReadyListener = $ActiveListeners[0];
               if ($Acceptor !== null) {
                  $Acceptor->receive($ReadyListener);
               }
               else {
                  $Connections->connect();
               }
               if ($wakeupPid !== getmypid()) {
                  $Kernel->guard();
               }
               $pidFresh = true;
               $ReadyListener = null;
            }
            else if ($readyCount > 1) {
               $start = $this->listenerCursor % $readyCount;
               $this->listenerCursor = ($this->listenerCursor + 1) & 0x3FFFFFFF;
               for ($i = 0; $i < $readyCount; $i++) {
                  if ($this->loop === false || $this->generation !== $wakeupGeneration) {
                     break;
                  }
                  $ReadyListener = $ActiveListeners[($start + $i) % $readyCount];
                  if (is_resource($ReadyListener) === false || isSet($this->connecting[(int) $ReadyListener]) === false) {
                     continue;
                  }
                  if ($Acceptor !== null) {
                     $Acceptor->receive(
                        $ReadyListener,
                        $readyCount,
                        $readyCount - $i,
                        $i === 0 ? $ActiveListeners : []
                     );
                  }
                  else {
                     $Connections->connect();
                  }
                  if ($wakeupPid !== getmypid()) {
                     $Kernel->guard();
                  }
                  $pidFresh = true;
               }
               $ReadyListener = null;
            }
         }
      }
      catch (Throwable $Throwable) {
         $Kernel->guard();
         /** @var null|Throwable $DrainFirst */
         $DrainFirst = null;
         if ($ReadyListener !== null) {
            try {
               $ReadyListener = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            $Kernel->guard();
         }
         if ($Candidate !== null) { // @phpstan-ignore notIdentical.alwaysFalse
            try {
               $Candidate = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Dtor, $OnGuard);
            }
            $Kernel->guard();
         }
         if ($ActiveListeners !== []) {
            Guard::drain($ActiveListeners, $DrainFirst, $OnGuard);
         }
         if ($ReadyListeners !== []) {
            Guard::drain($ReadyListeners, $DrainFirst, $OnGuard);
         }
         if ($Kernel->open && $Kernel->pid !== getmypid()) {
            $Kernel->guard();
         }
         if ($DrainFirst !== null) {
            Guard::discard($DrainFirst, $OnGuard);
         }
         throw $Throwable;
      }

      $unpinned = false;
      foreach ($ReadyListeners as $Listener) {
         if (is_resource($Listener) === false || ($this->reads[(int) $Listener] ?? null) !== $Listener) {
            $unpinned = true;
            break;
         }
      }
      $Listener = null;

      if (
         $unpinned
         || $this->loop === false
         || $this->generation !== $wakeupGeneration
         || $Kernel->pid !== $wakeupPid
      ) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
         $Kernel->guard();
         $DrainFirst = null;
         if ($ActiveListeners !== []) {
            Guard::drain($ActiveListeners, $DrainFirst, $OnGuard);
         }
         if ($ReadyListeners !== []) {
            Guard::drain($ReadyListeners, $DrainFirst, $OnGuard);
         }
         if ($Kernel->open && $Kernel->pid !== getmypid()) {
            $Kernel->guard();
         }
         if ($DrainFirst !== null) {
            throw $DrainFirst;
         }
      }
      else {
         $ActiveListeners = [];
         $ReadyListeners = [];
      }

      return $pidFresh;
   }

   /**
    * Enroll a newly admitted read socket in the sliced-wave priority probe map
    * without evicting unserviced ready probes (`$this->freshPending`), preferring
    * to evict oldest unprogressed entries within the oldest half of `$this->fresh`
    * so a newly admitted probe at the tail can never be evicted ahead of older
    * entries (H-HSC-38).
    */
   private function track (int $id): void
   {
      if (isSet($this->fresh[$id])) {
         $this->fresh[$id] = self::FRESH_BUDGET;

         return;
      }
      if (count($this->fresh) >= self::FRESH_CAP) {
         $evict = null;
         $fallback = null;
         $pos = 0;
         $half = self::FRESH_CAP >> 1;
         foreach ($this->fresh as $candidate => $budget) {
            $inOldHalf = $pos < $half;
            $pos++;
            if (isSet($this->freshPending[$candidate])) {
               continue;
            }
            if ($fallback === null) {
               $fallback = $candidate;
               if ($inOldHalf === false || $budget === self::FRESH_BUDGET) {
                  $evict = $candidate;
                  break;
               }
            }
            else if ($inOldHalf && $budget === self::FRESH_BUDGET) {
               $evict = $candidate;
               break;
            }
            if ($pos >= $half) {
               break;
            }
         }
         $evict ??= $fallback;
         if ($evict === null) {
            return;
         }
         unset($this->fresh[$evict]);
      }
      $this->fresh[$id] = self::FRESH_BUDGET;
   }

   /**
    * Interleave due timers, priority probes for freshly admitted sockets, and
    * listener accepts during a massive (> `SLICE_BATCH`) read wave (H-HSC-38).
    *
    * Uses `Selector::poll()` (FD_SETSIZE-safe via `Io\Poll` fallback, zero
    * lingering kernel Context across userland callbacks).
    *
    * @param array<int, true> $interleavedListeners
    */
   private function interleave (
      null|Acceptor $Acceptor,
      Connections $Connections,
      int $wakeupGeneration,
      int $wakeupPid,
      bool $pidFresh,
      array &$interleavedListeners,
   ): bool
   {
      $Kernel = $this->Kernel;
      $OnGuard = $this->OnGuard;
      $probe = [];
      $SliceListeners = [];
      $ReadySocket = null;
      $FreshSocket = null;
      $FreshPackage = null;
      $primaryThrown = false;

      try {
         // 1. Keep 1s supervision sweep and deadline timers accurate mid-wave
         if (
            ($this->Timers->pending !== 0 && ($this->Timers->monotonic <= 0 || (int) hrtime(true) >= $this->Timers->monotonic))
            || ($this->Fibers->timed && ($this->Fibers->nextDeadline <= 0.0 || microtime(true) >= $this->Fibers->nextDeadline))
         ) {
            $this->tick();
            if ($Kernel->open && $Kernel->pid !== getmypid()) {
               $Kernel->guard();
            }
            $pidFresh = true;
            if ($this->loop === false || $this->generation !== $wakeupGeneration) {
               return $pidFresh;
            }
         }

         // 2. Collect open non-Fiber-awaited listeners + bounded FIFO of freshly admitted sockets
         $awaited = $this->Fibers->awaited !== 0;
         foreach ($this->connecting as $cid => $_) {
            if (
               isSet($this->reads[$cid])
               && is_resource($this->reads[$cid])
               && ($awaited === false || isSet($this->Fibers->awaitingReads[$cid]) === false)
            ) {
               $probe[$cid] = $this->reads[$cid];
            }
         }
         foreach ($this->fresh as $fid => $_) {
            if (isSet($this->reading[$fid], $this->reads[$fid]) && is_resource($this->reads[$fid])) {
               if ($awaited === false || isSet($this->Fibers->awaitingReads[$fid]) === false) {
                  $probe[$fid] = $this->reads[$fid];
               }
            }
            else {
               unset($this->fresh[$fid]);
            }
         }
         if ($probe === []) {
            return $pidFresh;
         }

         $emptyWrites = [];
         $selected = Selector::poll($probe, $emptyWrites, 0, 0);
         if ($Kernel->open && $Kernel->pid !== getmypid()) {
            $Kernel->guard();
         }
         $pidFresh = true;
         if ($selected === false || $selected === 0 || $this->loop === false || $this->generation !== $wakeupGeneration) {
            return $pidFresh;
         }

         // Partition ready listeners vs ready freshly admitted sockets
         foreach ($probe as $pid => $ReadySocket) {
            $lid = (int) $pid;
            if (isSet($this->connecting[$lid])) {
               $SliceListeners[$lid] = $ReadySocket;
               unset($probe[$pid]);
            }
         }
         $ReadySocket = null;

         // 3. Dispatch already-polled ready fresh sockets BEFORE accept() so a
         //    64-connection burst on a flooded listener can never evict ready
         //    probes from `$this->fresh` before they run. Each fresh socket keeps
         //    a bounded budget (`FRESH_BUDGET = 3`) so multi-flight HTTPS/TLS
         //    liveness probes (`ClientHello` -> `Finished` -> `GET`) complete mid-wave;
         //    progressing sockets rotate to the tail so they never sit at
         //    `array_key_first($this->fresh)` ahead of new bursts, and Step 3
         //    checks `SLICE_NS` on every dispatch so slow callbacks cannot starve
         //    Step 4 `accept()` or head-evict unserviced ready probes.
         $step3Start = (int) hrtime(true);
         $this->freshPending = [];
         foreach ($probe as $rawFid => $FreshSocket) {
            if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
               break;
            }
            unset($probe[$rawFid]);
            $fid = (int) $rawFid;
            if (is_resource($FreshSocket) === false) {
               unset($this->fresh[$fid]);
               continue;
            }
            if (
               ($this->reads[$fid] ?? null) !== $FreshSocket
               || ($this->Fibers->awaited !== 0 && isSet($this->Fibers->awaitingReads[$fid]))
            ) {
               continue;
            }
            /** @var null|Connections\Packages $FreshPackage */
            $FreshPackage = $this->reading[$fid] ?? null;
            if ($FreshPackage === null) {
               continue;
            }
            $remaining = ($this->fresh[$fid] ?? 1) - 1;
            unset($this->fresh[$fid]);
            if ($remaining > 0) {
               $this->fresh[$fid] = $remaining;
            }
            if ($this->revisit !== []) {
               unset($this->revisit[$fid]);
            }
            $FreshPackage->reading($FreshSocket);
            if ($wakeupPid !== getmypid()) {
               $Kernel->guard();
            }
            if (
               $Kernel->edge
               && $this->loop // @phpstan-ignore booleanAnd.rightAlwaysTrue (reading() may stop loop)
               && $this->generation === $wakeupGeneration // @phpstan-ignore identical.alwaysTrue
               && ($FreshPackage instanceof Drain) === false
               && is_resource($FreshSocket)
               && ($this->reads[$fid] ?? null) === $FreshSocket // @phpstan-ignore nullCoalesce.offset (reading() may del())
               && ($this->reading[$fid] ?? null) === $FreshPackage
            ) {
               $this->revisit($fid, $FreshSocket, spl_object_id($FreshPackage));
            }
            $FreshPackage = null;
            if ($wakeupPid !== getmypid()) {
               $Kernel->guard();
            }
            $pidFresh = true;
            if (((int) hrtime(true) - $step3Start) >= self::SLICE_NS) {
               foreach (array_keys($probe) as $pendingFid) {
                  $pid = (int) $pendingFid;
                  if (
                     isSet($this->fresh[$pid], $this->reads[$pid])
                     && is_resource($this->reads[$pid])
                     && $this->reads[$pid] === $probe[$pendingFid]
                     && ($this->Fibers->awaited === 0 || isSet($this->Fibers->awaitingReads[$pid]) === false)
                  ) {
                     $this->freshPending[$pid] = true;
                  }
               }
               break;
            }
         }
         $FreshSocket = null;
         if ($this->loop === false || $this->generation !== $wakeupGeneration) { // @phpstan-ignore identical.alwaysFalse, notIdentical.alwaysFalse
            return $pidFresh;
         }

         // 4. Admit ready listeners (newly accepted sockets join `$this->fresh`),
         //    re-validating liveness, registration, and Fiber waiters after Step 3.
         if ($SliceListeners !== []) {
            $awaitedNow = $this->Fibers->awaited !== 0;
            foreach ($SliceListeners as $lid => $ReadySocket) {
               if (
                  is_resource($ReadySocket) === false
                  || isSet($this->connecting[$lid]) === false
                  || ($this->reads[$lid] ?? null) !== $ReadySocket
                  || ($awaitedNow && isSet($this->Fibers->awaitingReads[$lid]))
               ) {
                  unset($SliceListeners[$lid]);
                  continue;
               }
               $interleavedListeners[$lid] = true;
            }
            $ReadySocket = null;
            if ($SliceListeners !== []) {
               $pidFresh = $this->accept($SliceListeners, $Acceptor, $Connections, $wakeupGeneration, $wakeupPid, $pidFresh);
               $SliceListeners = [];
            }
         }

         return $pidFresh;
      }
      catch (Throwable $Throwable) {
         $primaryThrown = true;
         throw $Throwable;
      }
      finally {
         $this->freshPending = [];
         $Kernel->guard();
         /** @var null|Throwable $DrainFirst */
         $DrainFirst = null;
         if ($FreshPackage !== null) {
            try {
               $FreshPackage = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($primaryThrown === false && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $OnGuard);
               }
            }
            $Kernel->guard();
         }
         if ($FreshSocket !== null) {
            try {
               $FreshSocket = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($primaryThrown === false && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $OnGuard);
               }
            }
            $Kernel->guard();
         }
         if ($ReadySocket !== null) { // @phpstan-ignore notIdentical.alwaysFalse
            try {
               $ReadySocket = null;
            }
            catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
               if ($primaryThrown === false && $DrainFirst === null) {
                  $DrainFirst = $Dtor;
               }
               else {
                  Guard::discard($Dtor, $OnGuard);
               }
            }
            $Kernel->guard();
         }
         if ($SliceListeners !== []) {
            Guard::drain($SliceListeners, $DrainFirst, $OnGuard);
         }
         if ($probe !== []) {
            /** @var array<int, resource> $probe */
            Guard::drain($probe, $DrainFirst, $OnGuard);
         }
         if ($Kernel->open && $Kernel->pid !== getmypid()) {
            $Kernel->guard();
         }
         if ($DrainFirst !== null) {
            if ($primaryThrown) {
               Guard::discard($DrainFirst, $OnGuard);
            }
            else {
               throw $DrainFirst;
            }
         }
      }
   }

   /**
    * Check whether a non-core persistent read owner left bytes buffered in PHP
    * (or decrypted inside OpenSSL), queueing `$id` in `$this->revisit` so the
    * next pass dispatches it without blocking on edge-triggered epoll.
    *
    * @param resource $Socket
    */
   private function revisit (int $id, mixed $Socket, int $ownerOid): void
   {
      $gc = gc_enabled();
      if ($gc) {
         gc_disable();
      }
      $meta = @stream_get_meta_data($Socket);
      $unread = $meta['unread_bytes'];
      $crypto = $unread === 0 && isSet($meta['crypto']);
      unset($meta);
      if ($gc) {
         gc_enable();
      }

      if ($crypto) {
         Probe::surface($Socket);
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }
         $Current = $this->reading[$id] ?? null;
         if (
            is_resource($Socket)
            && ($this->reads[$id] ?? null) === $Socket
            && is_object($Current)
            && spl_object_id($Current) === $ownerOid
         ) {
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
            $meta = @stream_get_meta_data($Socket);
            $unread = $meta['unread_bytes'];
            unset($meta);
            if ($gc) {
               gc_enable();
            }
         }
         $Current = null;
      }

      if ($unread > 0) {
         $this->revisit[$id] = $ownerOid;
         $this->revisits++;
      }
   }

   /**
    * Log, once per worker process, when PHP 8.6's per-wait buffered-reader scan
    * became active on an edge-triggered `Io\Poll` context.
    */
   private function warn (): void
   {
      $process = (int) getmypid();
      if ($this->scanWarned === $process) {
         return;
      }
      $this->scanWarned = $process;

      try {
         $Logger = new Logger(channel: 'WPI.Events.Poll', global: true);
         $Logger->log(
            warning: '@\;Io\Poll buffered-reader scan became active on an edge-triggered Epoll context (logged once per worker).@\;'
         );
      }
      catch (Throwable $Throwable) {
         Guard::discard($Throwable, $this->OnGuard);
      }
      finally {
         if ($this->Kernel->open && $this->Kernel->pid !== getmypid()) {
            $this->Kernel->guard();
         }
      }
   }
}
