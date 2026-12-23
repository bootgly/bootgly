<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;

#use const PHP_EOL;


use const PHP_INT_MAX;
use function array_fill_keys;
use function array_key_first;
use function count;
use function explode;
use function fclose;
use function hrtime;
use function intdiv;
use function is_resource;
use function max;
use function min;
use function spl_object_id;
use function str_starts_with;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function substr;
use function time;
use Closure;
use SplMinHeap;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Connections\Packages;
use Bootgly\WPI\Connections\Peer;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Capacity;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


class Connections implements WPI\Connections, Acceptor
{
   // * Config
   public Server $Server;

   public null|float $timeout;

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class, global: true);
         }

         return $this->Logger;
      }
   }
   // ...

   // * Metadata
   // @ Remote
   //   Declaration defaults mirror the constructor: transport code (e.g.
   //   `Packages::reading()`, `Packages::fail()`) reads these statics
   //   unconditionally, so they must be readable in processes that never
   //   construct a server (socketless tests, tooling).
   /** @var array<int,Connection> */
   public static array $Connections = [];
   // @ Limiter
   /** @var array<string,bool> */
   public static array $blacklist = [];
   /** @var array<string,int> Live admitted-connection count per peer IP (audit F-2). */
   public static array $ipConnections = [];
   /** Live admitted TLS connections that have not completed their handshake. */
   public static int $pendingHandshakes = 0;
   // @ Stats
   public static bool $stats = false;
   // Connections
   public int $connections;
   // Errors
   /** @var array<string,int> */
   public static array $errors = [
      'connection' => 0,
      'read' => 0,
      'write' => 0
   ];
   // Packages
   public static int $reads = 0;
   public static int $writes = 0;
   public static int $read = 0;
   public static int $written = 0;
   // @ Totals — monotonic for the worker's life, read by the transport probe
   //   (`collectors`): `stats reset` never zeroes them. Admission and
   //   closing bump them on every path (one increment per connection); the
   //   byte totals ride the `$stats` branches, so they move only while
   //   `$stats` is on — the worker turns it on when collectors are on.
   /** Connections registered since the worker booted (a `loop` shed included). */
   public static int $accepted = 0;
   /** Registered connections closed since the worker booted. */
   public static int $closed = 0;
   /** @var array<string,int> Connections refused, by reason (`REFUSALS`). */
   public static array $refused = [
      'accept' => 0, 'peer' => 0, 'blacklist' => 0, 'capacity' => 0,
      'headroom' => 0, 'ip' => 0, 'handshakes' => 0, 'loop' => 0
   ];
   /** Bytes read from clients while `$stats` is on. */
   public static int $received = 0;
   /** Bytes written to clients while `$stats` is on. */
   public static int $sent = 0;
   // @ Supervision
   //   The periodic checks of a worker's connections — the idle expiration,
   //   a WebSocket session's supervisor — ride one sweep, run once a second
   //   on the worker's event loop when it offers recurring timers: one
   //   wakeup for the whole worker, whatever the number of connections.
   /** @var array<int,Connection> Connections with a periodic check, by object id. */
   private static array $Supervised = [];
   /** @var array<int,array<int,Connection>> Supervised connections grouped by due wall second. */
   private static array $Buckets = [];
   /** @var null|SplMinHeap<int> Min-heap of distinct due wall seconds queued in `$Buckets`. */
   private static null|SplMinHeap $Heap = null;
   /** @var array<int,true> Distinct due wall seconds currently present in `$Heap`. */
   private static array $queued = [];
   /** Lower bound on the earliest due wall second in `$Buckets` (`PHP_INT_MAX` when empty). */
   private static int $minDue = PHP_INT_MAX;
   /** @var array<int,Connection> Connections holding a stateful decoder with a public `expire()` method, by object id. */
   private static array $Expiring = [];
   /** The loop the sweep runs on; null while none runs in this process. */
   private static null|Repeating $Sweeper = null;
   // The sweep's own timer on that loop; 0 while the worker's ticker runs it
   private static int $sweep = 0;
   // @ Pressure & reclamation (H-HSC-16)
   //   Latched true when live connections reach 75% of the worker ceiling;
   //   clears only once occupancy drops to <= 50% AND the listener backlog
   //   is drained (`$saturated === false`). `$saturatedRecently` decays
   //   `$saturated` after one quiet sweep second so an exact-ACCEPTS burst
   //   cannot lock pressured mode indefinitely.
   private static bool $pressured = false;
   private static bool $saturated = false;
   private static bool $saturatedRecently = false;
   // @ Stress-driven pressure signals independent of raw RLIMIT_NOFILE (H-HSC-38):
   //   `$memoryPressured` latches when transient (`Transport + Inbound`) bytes
   //   reach >= 50% of `max(0, $maxWorkerPendingBytes - Resident)` (exits <= 25%,
   //   never deadlocking against the 25% `Shares::Resident` Route Cache quota);
   //   `$overloaded` latches only after >= 2 consecutive 1 s sweeps spent >= 70%
   //   inside `Poll` waves that genuinely overran `SLICE_NS` (15 ms);
   //   `$drainingPressured` latches only on confirmed stalled evictions from
   //   `$Draining`/`$SlowLingering` (never on raw active fast-download counts).
   private static bool $memoryPressured = false;
   private static bool $overloaded = false;
   private static int $overloadSeconds = 0;
   private static int $lastOverloadNS = 0;
   private static bool $drainingPressured = false;
   private static int $drainingEvictions = 0;
   private static int $lastDrainProbeNS = 0;
   /** Coalesced 50 ms one-shot overflow timer id (`0` when unarmed). */
   private static int $overflowTimer = 0;
   /** Monotonic generation token pairing `$overflowTimer` with its drop sentinel. */
   private static int $overflowToken = 0;
   /** Event loop that owns `$overflowTimer`. */
   private static null|Scheduler $OverflowLoop = null;
   private const int OVERLOAD_THRESHOLD_NS = 700_000_000;
   private const int OVERLOAD_SUSTAIN_SECONDS = 2;
   // @ Kernel `SO_SNDBUF` & deferred-write slow-read bounds (H-HSC-37)
   // ! Live-connection ceiling below which confirmed-drained sockets may use the
   //   64 KiB `KERNEL_WRITE_RETRACK` backoff (caps total unmonitored worker bytes
   //   at < 32 MiB; >= 512 conns or pressured always stays at 32 KiB).
   private const int RETRACK_MAX_CONNECTIONS = 512;
   private const int DRAINING_HIGH_WATER = 256;
   private const int DRAINING_CAP = 384;
   private const int SLOW_LINGERING_CAP = 256;
   private const int DRAINING_PROBE_BATCH = 8;
   private const int DRAINING_OVERFLOW_BATCH = 64;
   private const int DRAINING_PROBE_INTERVAL_NS = 25_000_000;
   private const int DRAINING_OVERFLOW_INTERVAL_NS = 10_000_000;
   private const int DRAINING_GRACE_NS = 250_000_000;
   private const int DRAINING_OVERFLOW_GRACE_NS = 50_000_000;
   private const int WRITING_HIGH_WATER = 128;
   /** @var array<int,true> Listeners whose last accept burst hit its cap. */
   private static array $saturatedListeners = [];
   /** @var array<int,true> Listeners that latched saturation in the current sweep second. */
   private static array $saturatedListenersRecently = [];
   /** @var int Active listener count on this worker (for Select::CAPACITY headroom reserve). */
   private static int $listeners = 1;
   /** @var array<int,Connection> Small-write lingering connections, by object id (O(1) Tier 1a reclaim). */
   private static array $Lingering = [];
   /** @var array<int,Connection> Large-write lingering connections, by object id (O(1) oldest-first Tier 1b reclaim). */
   private static array $SlowLingering = [];
   /** @var array<int,Connection> Connections with an armed HTTP head-read deadline, by object id. */
   private static array $Carrying = [];
   /** @var array<int,Connection> Connections with non-empty `$pendingBuffer`, by object id (H-HSC-37). */
   private static array $Writing = [];
   /** @var array<int,Connection> Connections with recent >= 32 KiB writes monitored for kernel `wmem_queued` stalls (H-HSC-37). */
   private static array $Draining = [];
   /**
    * Per-connection drain-probe snapshot (`[since, sinceNS, queued, written, deadlineNS]`),
    * keyed by `spl_object_id($Connection)`, populated ONLY while enrolled in
    * `self::$Draining` (0 bytes on idle/small keep-alive connections; H-HSC-37).
    *
    * @var array<int, array{0:int, 1:int, 2:int, 3:int, 4?:int}>
    */
   private static array $drainingMeta = [];
   //   Wall second of the last reclaim scan that found no eligible victim
   //   (or no Tier 2 stalled victim in `$Connections`): avoids O(N^2) rescans
   //   per accept when every live slot is protected or only Tier 3 idles exist.
   private static int $reclaimExhaustedAt = 0;
   private static int $stalledExhaustedAt = 0;
   //   Candidate cached across `connect()`'s ceiling guard and `admit()`'s
   //   `reclaim()` so blacklisted/per-IP bursts and ceiling admissions never
   //   run duplicate full-table scans (H-HSC-16).
   private static null|Connection $Selected = null;
   //   Maximum candidates inspected once a Tier 2 stalled victim is found
   //   (connections are insertion-ordered, so oldest sockets sit at the front).
   private const int RECLAIM_SCAN = 128;
   //   Grace window (250 ms) a large-write lingering socket receives at 100%
   //   worker ceiling before Tier 1b reclaims the oldest head: spares fast
   //   legitimate `Connection: close` clients while preventing 2 s liveness
   //   lockouts under large-response close floods (H-HSC-32). Between 50% and
   //   85% `$SlowLingering` occupancy, `SLOW_LINGER_OVERFLOW_GRACE_NS` (50 ms)
   //   preserves a WAN-RTT ACK floor before immediate (> 85%) eviction kicks in.
   private const int SLOW_LINGER_GRACE_NS = 250_000_000;
   private const int SLOW_LINGER_OVERFLOW_GRACE_NS = 50_000_000;
   /** @var null|Closure(Connection, int, int, int): int */
   private static null|Closure $ReclaimProbe = null;
   /** @var null|Closure(Connection, int, int): int */
   private static null|Closure $LingerProbe = null;
   /** @var null|Closure(Connection, array{0:int, 1:int, 2:int, 3:int, 4?:int}, int, int, int, int, bool): int */
   private static null|Closure $DrainProbe = null;
   /** @var null|Closure(Connection, int, int, int): int */
   private static null|Closure $StallProbe = null;
   /** @var null|Closure(Connection): true */
   private static null|Closure $Sever = null;
   /** @var null|Closure(Connection): true */
   private static null|Closure $Spare = null;
   /** @var null|Closure(Connection, bool): int */
   private static null|Closure $Gauge = null;
   /** @var null|Closure(): void */
   private static null|Closure $Wipe = null;
   /** @var null|Closure(): array<int,int> */
   private static null|Closure $TakeActive = null;
   /** @var null|Closure(object, null|int): int */
   private static null|Closure $Bucket = null;
   // @ Status
   public const int STATUS_INITIAL = 0;
   public const int STATUS_CONNECTING = 1;
   public const int STATUS_ESTABLISHED = 2;
   public const int STATUS_CLOSING = 4;
   public const int STATUS_CLOSED = 8;
   // # Accept
   //   At most this many connections are accepted per listener readiness:
   //   enough to drain a burst in a few passes, bounded so a flood cannot
   //   hold one pass on admissions alone.
   protected const int ACCEPTS = 64;
   //   Minimum age (seconds) a non-lingering connection must reach before
   //   `reclaim()` may evict it at the worker ceiling — spares newly accepted
   //   connections and unit-test burst/collector assertions.
   private const int RECLAIM_MIN_AGE = 2;
   /**
    * Why a connection was refused: `accept` (the accept of the connection a
    * listener readiness reported failed, e.g. out of descriptors, or an
    * accepted socket could not be set up or built; the empty backlog that
    * ends a drain is no refusal), `peer` (the peer's address could not be
    * read), `blacklist`,
    * `capacity` (`maxConnections`), `headroom` (the selector's reserve),
    * `ip` (`maxConnectionsPerIP`), `handshakes` (`maxPendingHandshakes`),
    * `loop` (the event backend refused the socket — counted after the
    * connection was registered, so it is also accepted and closed).
    *
    * @var list<string>
    */
   public const array REFUSALS = [
      'accept', 'peer', 'blacklist', 'capacity', 'headroom', 'ip', 'handshakes', 'loop'
   ];

   public Packages $Packages;

   // @ Active accept-burst listener context (set during `receive()`/`connect()`, reset in `finally`)
   /** @var mixed Listening stream resource currently being drained (`null` falls back to primary). */
   private mixed $accepting = null;
   private int $listener = 0;
   private null|bool $secure = null;
   private int $share = 1;
   private int $remaining = 1;
   /** @var array<int,mixed> Active ready listener resources for the current multi-listener wave. */
   private array $waveBatch = [];
   /** @var null|int Cached ready-TLS listener count for the current wave (`null` = lazy). */
   private null|int $waveSecure = null;
   private int $waveRemaining = 0;
   private int $secureServed = 0;
   private bool $inConnect = false;
   // ! Whether the last `accept()` proved `stream_set_read_buffer($Socket, 0)` succeeded
   private bool $unbuffered = false;
   /** @var null|Closure(Connection):void */
   private static null|Closure $StampUnbuffered = null;


   public function __construct (Server &$Server)
   {
      $this->Server = $Server;

      // * Config
      $this->timeout = 5;

      // * Data
      // ..

      // * Metadata
      // @ Remote
      self::$Connections = []; // Connections peers
      // @ Supervision
      self::$Supervised = [];
      self::$Buckets = [];
      self::$Heap = null;
      self::$queued = [];
      self::$minDue = PHP_INT_MAX;
      self::$Expiring = [];
      self::$Sweeper = null;
      self::$sweep = 0;
      // @ Pressure & reclamation
      self::$pressured = false;
      self::$saturated = false;
      self::$saturatedRecently = false;
      self::$memoryPressured = false;
      self::$overloaded = false;
      self::$overloadSeconds = 0;
      self::$lastOverloadNS = 0;
      self::$drainingPressured = false;
      self::$drainingEvictions = 0;
      self::$lastDrainProbeNS = 0;
      self::unarm();
      self::$saturatedListeners = [];
      self::$saturatedListenersRecently = [];
      self::$listeners = max(1, count($Server->listening));
      self::$Lingering = [];
      self::$SlowLingering = [];
      self::$Carrying = [];
      self::$Writing = [];
      self::$Draining = [];
      self::$drainingMeta = [];
      self::$reclaimExhaustedAt = 0;
      self::$stalledExhaustedAt = 0;
      self::$Selected = null;
      self::$Wipe ??= Closure::bind(
         static function (): void {
            Connection::wipe();
         },
         null,
         Connection::class
      );
      (self::$Wipe)();
      // @ Limiter
      self::$blacklist = [];   // Connections blacklist defined by limit methods
      self::$ipConnections = []; // Live admitted-connection count per peer IP
      self::$pendingHandshakes = 0;
      // @ Stats
      // ! Off by default: 4 static increments per request, only consumed by
      //   the `stats` command — which lazily enables collection when first
      //   invoked. Connection idle expiration does NOT depend on this flag
      //   (it is gated by `Connection->expiration` and fed by the always-on
      //   `Connection->writes` counter).
      self::$stats = false;
      // Connections
      $this->connections = 0;  // Connections count
      // Errors
      self::$errors = [
         'connection' => 0,  // Socket Connection errors
         'read' => 0,        // Socket Reading errors
         'write' => 0        // Socket Writing errors
         // 'except' => 0
      ];
      // Packages
      self::$reads = 0;        // Socket Read count
      self::$writes = 0;       // Socket Write count
      self::$read = 0;         // Socket Reads in bytes
      self::$written = 0;      // Socket Writes in bytes
      // Totals — a fresh registry starts them again
      self::$accepted = 0;
      self::$closed = 0;
      self::$refused = array_fill_keys(self::REFUSALS, 0);
      self::$received = 0;
      self::$sent = 0;
   }
   public function __get (string $name): mixed
   {
      // Remove @ in name if exists (eg.: @connections -> connections)
      if (str_starts_with($name, '@')) {
         $name = substr($name, 1);
      }

      CLI->Commands->route([
         __CLASS__,
         ...explode(" ", $name)
      ], From: $this->Server);

      return null;
   }

   /**
    * May a new connection from `$ip` be admitted under the configured
    * concurrency ceilings? (audit F-2)
    *
    * Returns false when accepting it would reach the global ceiling
    * (`Server::$maxConnections`), the event-loop ceiling that keeps
    * `Server::$headroom` entries free for the worker's own dependency waits
    * (the loop's `capacity` minus the headroom — `Select::CAPACITY` while no
    * server built a loop, or when its loop declares no `Capacity`), or this
    * peer's per-IP ceiling
    * (`Server::$maxConnectionsPerIP`, opt-in). The global and per-IP ceilings
    * are disabled by a 0 value. Mirrors `Connection::check()` (true = proceed) and is isolated so
    * it is unit-testable without a live socket. The boolean view of the
    * ceilings `classify()` names, kept as public API: the accept path
    * (`admit()`, the drain's guard in `connect()`) consults `classify()`.
    */
   public static function check (string $ip): bool
   {
      // :
      return self::classify($ip) === null;
   }
   /**
    * Effective live-connection ceiling of this worker (`maxConnections` when
    * lower than the selector headroom reserve).
    */
   private static function limit (): int
   {
      $capacity = isSet(Server::$Event) && Server::$Event instanceof Capacity
         ? Server::$Event->capacity
         : Select::CAPACITY;
      $extra = max(0, self::$listeners - 1);
      $reserve = $extra > 0
         ? max(max(0, Server::$headroom) + $extra, self::$listeners)
         : max(0, Server::$headroom);
      $headroom = $capacity <= 0
         ? 0
         : $capacity - min($reserve, max(0, $capacity - 2));
      if (Server::$maxConnections > 0 && Server::$maxConnections < $headroom) {
         return Server::$maxConnections;
      }

      // :
      return $headroom;
   }
   /**
    * Recompute connection-table and stress-driven pressure hysteresis (H-HSC-16 / H-HSC-38).
    *
    * Enters pressured mode when live connections reach >= 75% of the worker
    * ceiling (`ceiling >= 16`), when `Server::$pendingBytes` reaches >= 50% of
    * `Server::$maxWorkerPendingBytes`, or when `Poll` reports sustained
    * multi-second massive-wave overload. Exits only once all stress signals
    * clear (memory <= 25%, overload cleared) and live occupancy falls to <= 50%
    * with an empty listener backlog.
    */
   private static function evaluate (): void
   {
      // !
      $ceiling = self::limit();
      $live = count(self::$Connections);
      $budget = max(0, Server::$maxWorkerPendingBytes);
      if ($budget > 0) {
         // ? Mathematically exact fast-skip: since `$resident >= 0`, `$transient >= ($budget - $resident) / 2`
         //   implies `$pendingBytes >= ($budget + $resident) / 2 >= intdiv($budget, 2)`.
         if (self::$memoryPressured || Server::$pendingBytes >= intdiv($budget, 2)) {
            $resident = Buffers::measure(Shares::Resident);
            $available = max(0, $budget - $resident);
            $transient = max(0, Server::$pendingBytes - $resident);
            if (self::$memoryPressured === false) {
               if ($transient > 0 && $transient >= intdiv($available, 2)) {
                  self::$memoryPressured = true;
               }
            }
            else if ($transient <= intdiv($available, 4)) {
               self::$memoryPressured = false;
            }
         }
      }
      else {
         self::$memoryPressured = false;
      }

      if (self::$drainingEvictions > 0) {
         self::$drainingPressured = true;
      }
      else if (
         self::$drainingPressured
         && (count(self::$Draining) + count(self::$SlowLingering)) <= intdiv(self::DRAINING_HIGH_WATER, 2)
      ) {
         self::$drainingPressured = false;
      }

      // ? Overflow-safe 3/4 threshold: $ceiling may be near PHP_INT_MAX under
      //   unlimited RLIMIT_NOFILE with Poll
      $enter = intdiv($ceiling, 4) * 3 + intdiv(($ceiling % 4) * 3, 4);
      if (self::$pressured === false) {
         if (
            ($ceiling >= 16 && $live >= $enter)
            || self::$memoryPressured
            || self::$overloaded
            || self::$drainingPressured
         ) {
            self::$pressured = true;
         }
      }
      else if (
         self::$memoryPressured === false
         && self::$overloaded === false
         && self::$drainingPressured === false
         && ($ceiling < 16 || ($live <= intdiv($ceiling, 2) && self::$saturated === false))
      ) {
         self::$pressured = false;
      }
   }
   /**
    * Ensure the worker's once-per-second sweep timer is armed on a `Repeating`
    * loop even when `connectionIdleTimeout === 0`.
    */
   private static function arm (): void
   {
      $Loop = Server::$Event ?? null;
      if ($Loop instanceof Repeating && self::$Sweeper !== $Loop) {
         try {
            $sweep = $Loop->repeat(1.0, self::sweep(...));
         }
         catch (Throwable) {
            self::$Sweeper = $Loop;

            return;
         }

         self::$Supervised = [];
         self::$Buckets = [];
         self::$Heap = null;
         self::$queued = [];
         self::$minDue = PHP_INT_MAX;
         self::$Expiring = [];
         self::$TakeActive ??= (Closure::bind(
            static fn (): Closure => Connection::harvest(),
            null,
            Connection::class
         ))();
         (self::$TakeActive)();
         self::$Carrying = [];
         self::$Writing = [];
         self::$Draining = [];
         self::$drainingMeta = [];
         self::$drainingEvictions = 0;
         self::$lastDrainProbeNS = 0;
         self::unarm();
         self::$overloaded = false;
         self::$overloadSeconds = 0;
         self::$lastOverloadNS = $Loop instanceof Poll ? $Loop->overloadNS : 0;
         self::$sweep = $sweep;
         self::$Sweeper = $Loop;
      }
   }
   /**
    * Track a connection in the O(1) lingering set or the head-read carry set.
    * Carrying connections arm the 1 s sweep even when `connectionIdleTimeout === 0`.
    */
   private static function enroll (Connection $Connection, bool $linger = false, bool $slow = false): void // @phpstan-ignore method.unused (invoked via Closure::bind from Packages and Decoder_)
   {
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return;
      }
      $id = spl_object_id($Connection);
      if ($linger) {
         unset(self::$Draining[$id], self::$drainingMeta[$id]);
         if ($slow) {
            self::$SlowLingering[$id] = $Connection;
            // @ Cap concurrent unacked slow-lingering sockets even when
            //   `maxConnections: 0` (H-HSC-37): evict oldest head past
            //   `SLOW_LINGERING_CAP` so 2 s linger timers cannot accumulate GiBs
            //   of kernel `sk_wmem_queued`.
            if (count(self::$SlowLingering) > self::SLOW_LINGERING_CAP) {
               self::$Gauge ??= Closure::bind(
                  static fn (Connection $Target, bool $detachTLS): int => Connection::gauge($Target, $detachTLS),
                  null,
                  Connection::class
               );
               self::$Sever ??= Closure::bind(
                  static fn (Connection $Target): true => $Target->sever(),
                  null,
                  Connection::class
               );
               self::$Spare ??= Closure::bind(
                  static fn (Connection $Target): true => $Target->spare(),
                  null,
                  Connection::class
               );
               $Gauge = self::$Gauge;
               $Sever = self::$Sever;
               $Spare = self::$Spare;
               while (count(self::$SlowLingering) > self::SLOW_LINGERING_CAP) {
                  $oid = array_key_first(self::$SlowLingering);
                  $Oldest = self::$SlowLingering[$oid];
                  if ($Oldest === $Connection) {
                     break;
                  }
                  unset(self::$SlowLingering[$oid]);
                  if ($Oldest->status > self::STATUS_ESTABLISHED) {
                     continue;
                  }
                  $queued = ($Gauge)($Oldest, false);
                  if ($queued >= 0 && $queued < 4_096) {
                     ($Spare)($Oldest);
                  }
                  else {
                     self::$drainingEvictions++;
                     ($Sever)($Oldest);
                  }
               }
            }
            if (self::$drainingPressured === false && self::$drainingEvictions > 0) {
               self::evaluate();
            }
         }
         else {
            self::$Lingering[$id] = $Connection;
         }
         if (
            self::$Draining !== []
            && (count(self::$Draining) + count(self::$SlowLingering)) > self::DRAINING_CAP
         ) {
            self::schedule();
         }
         else if (self::$overflowTimer > 0) {
            self::unarm();
         }
         return;
      }

      self::arm();
      self::$Carrying[$id] = $Connection;
   }
   /** Cancel any pending coalesced `$Draining` overflow timer cleanly. */
   private static function unarm (): void
   {
      $timer = self::$overflowTimer;
      $Loop = self::$OverflowLoop;
      self::$overflowToken++;
      self::$overflowTimer = 0;
      self::$OverflowLoop = null;
      if ($timer > 0 && $Loop !== null) {
         try {
            $Loop->cancel($timer);
         }
         catch (Throwable) {}
      }
   }
   /** Reset overflow timer state if the loop dropped the deferred callback (e.g. `Event::destroy()`). */
   private static function clear (int $token): void
   {
      if (self::$overflowToken === $token) {
         self::$overflowTimer = 0;
         self::$OverflowLoop = null;
      }
   }
   /** Arm one coalesced 50 ms one-shot overflow drain timer while `$Draining` is non-empty and `$unacked > DRAINING_CAP` (H-HSC-37). */
   private static function schedule (null|int $nowNS = null): void
   {
      $Loop = Server::$Event ?? null;
      if (
         $Loop instanceof Scheduler === false
         || (($Loop instanceof Poll || $Loop instanceof Select) && $Loop->loop === false)
      ) {
         self::unarm();

         return;
      }
      if (self::$overflowTimer > 0 && self::$OverflowLoop === $Loop) {
         return;
      }
      $nowNS ??= (int) hrtime(true);
      self::unarm();
      $token = ++self::$overflowToken;
      $Sentinel = new class ($token, self::clear(...)) {
         // * Data
         private int $token;
         /** @var Closure(int): void */
         private Closure $OnDrop;
         private bool $armed = true;

         /** @param Closure(int): void $OnDrop */
         public function __construct (int $token, Closure $OnDrop)
         {
            $this->token = $token;
            $this->OnDrop = $OnDrop;
         }
         public function disarm (): void
         {
            $this->armed = false;
         }
         public function __destruct ()
         {
            if ($this->armed) {
               ($this->OnDrop)($this->token);
            }
         }
      };
      try {
         $id = $Loop->defer($nowNS + self::DRAINING_OVERFLOW_GRACE_NS, static function () use ($Sentinel, $token): void {
            $Sentinel->disarm();
            if (self::$overflowToken !== $token) {
               return;
            }
            self::drain();
         });
      }
      catch (Throwable) {
         $Sentinel->disarm();
         if (self::$overflowToken === $token) {
            self::$overflowToken++;
         }

         return;
      }
      if ($id > 0 && self::$overflowToken === $token) {
         self::$overflowTimer = $id;
         self::$OverflowLoop = $Loop;
      }
      else {
         $Sentinel->disarm();
         if (self::$overflowToken === $token) {
            self::$overflowToken++;
         }
         if ($id > 0) {
            try {
               $Loop->cancel($id);
            }
            catch (Throwable) {}
         }
      }
   }
   /**
    * Probe aged `$Draining` head entries from the coalesced 50 ms overflow
    * timer so burst-then-idle slow-read floods are reaped at 50 ms instead of
    * waiting across two 1 s supervision sweeps (H-HSC-37).
    */
   private static function drain (): void
   {
      self::$overflowToken++;
      self::$overflowTimer = 0;
      self::$OverflowLoop = null;
      if (self::$Draining === []) {
         return;
      }

      self::$DrainProbe ??= (Closure::bind(
         static fn (): Closure => Connection::examine(),
         null,
         Connection::class
      ))();
      self::$Sever ??= Closure::bind(
         static fn (Connection $Target): true => $Target->sever(),
         null,
         Connection::class
      );
      $Examine = self::$DrainProbe;
      $Sever = self::$Sever;
      $now = time();
      $nowNS = (int) hrtime(true);
      self::$lastDrainProbeNS = $nowNS;
      $retrack = self::$pressured === false
         && self::$drainingPressured === false
         && count(self::$Connections) < self::RETRACK_MAX_CONNECTIONS;
      $limit = min(count(self::$Draining), 256);
      $probed = 0;

      while (self::$Draining !== [] && $probed < $limit) {
         $Loop = Server::$Event ?? null;
         if (($Loop instanceof Poll || $Loop instanceof Select) && $Loop->loop === false) {
            break;
         }
         $unacked = count(self::$Draining) + count(self::$SlowLingering);
         if ($unacked <= self::DRAINING_HIGH_WATER) {
            break;
         }
         $cid = array_key_first(self::$Draining);
         $Candidate = self::$Draining[$cid];
         $meta = self::$drainingMeta[$cid] ?? [0, 0, -1, 0, 0];
         unset(self::$Draining[$cid], self::$drainingMeta[$cid]);
         $probed++;
         $graceNS = $unacked > self::DRAINING_CAP
            ? self::DRAINING_OVERFLOW_GRACE_NS
            : self::DRAINING_GRACE_NS;
         $verdict = ($Examine)($Candidate, $meta, $now, $nowNS, 0, $graceNS, $retrack);
         if ($verdict === 2) {
            self::$drainingEvictions++;
            $retrack = false;
            try {
               ($Sever)($Candidate);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.defer', 'id' => 0]);
            }
         }
         else if ($verdict === 1 && $Candidate->status <= self::STATUS_ESTABLISHED) {
            self::$Draining[$cid] = $Candidate;
            self::$drainingMeta[$cid] = $meta;
         }
      }

      if (self::$drainingPressured === false && self::$drainingEvictions > 0) {
         self::evaluate();
      }
      if (
         self::$Draining !== []
         && (count(self::$Draining) + count(self::$SlowLingering)) > self::DRAINING_CAP
      ) {
         self::schedule((int) hrtime(true));
      }
      else if (self::$overflowTimer > 0) {
         self::unarm();
      }
   }
   /**
    * Track a deferred outbound writer (`$pending = true`) or a connection that
    * just pushed >= 32 KiB into kernel `SO_SNDBUF` (`$pending = false`),
    * bounding stalled kernel `sk_wmem_queued` inline above `DRAINING_HIGH_WATER`
    * / `DRAINING_CAP` with monotonic probe rate-limiting, head-eviction rotation
    * at `DRAINING_CAP` (`PERF-R8-1`), a coalesced 50 ms overflow timer, and
    * stall-epoch carry across `$Writing <-> $Draining` transitions (`SEC-R8-3`).
    *
    * @param null|array{0:int, 1:int, 2:int, 3:int} $carry
    * @return null|array{0:int, 1:int, 2:int, 3:int}
    * @phpstan-ignore method.unused (invoked via Closure::bind from Packages)
    */
   private static function track (
      Connection $Connection,
      bool $pending = false,
      null|array $carry = null
   ): null|array
   {
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return null;
      }
      self::arm();
      $id = spl_object_id($Connection);
      if ($pending) {
         $carried = null;
         $meta = self::$drainingMeta[$id] ?? null;
         unset(self::$Draining[$id], self::$drainingMeta[$id]);
         if ($meta !== null && $meta[0] > 0) {
            $carried = [$meta[0], $meta[1], $meta[3], $meta[4] ?? 0];
         }
         if (
            self::$overflowTimer > 0
            && (self::$Draining === [] || (count(self::$Draining) + count(self::$SlowLingering)) <= self::DRAINING_CAP)
         ) {
            self::unarm();
         }
         self::$Writing[$id] = $Connection;
         if (
            self::$memoryPressured === false
            && Server::$maxWorkerPendingBytes > 0
            && Server::$pendingBytes >= intdiv(Server::$maxWorkerPendingBytes, 2)
         ) {
            $resident = Buffers::measure(Shares::Resident);
            $available = max(0, Server::$maxWorkerPendingBytes - $resident);
            $transient = max(0, Server::$pendingBytes - $resident);
            if ($transient > 0 && $transient >= intdiv($available, 2)) {
               self::evaluate();
            }
         }

         return $carried;
      }

      $now = 0;
      $nowNS = 0;
      $initMeta = $carry !== null
         ? [$carry[0], $carry[1], -1, $carry[2], $carry[3]]
         : [0, 0, -1, 0, 0];
      if (isSet(self::$Draining[$id]) === false) {
         // @ At exact `DRAINING_CAP` (384): probe the oldest head first with
         //   non-overflow `DRAINING_GRACE_NS` (250 ms) so stale already-drained
         //   warm connections rotate out and free a slot without trapping hot
         //   connections in an inline `SO_MEMINFO` storm (`PERF-R8-1`, `SEC-R9-2`,
         //   `PERF-R9-1`). Above `DRAINING_CAP` (`>= 385`), skip the un-throttled
         //   head probe and baseline `$Connection` inline directly (overflow head
         //   drainage stays in the rate-limited batch loop & 50 ms `drain()` timer).
         $unackedInit = count(self::$Draining) + count(self::$SlowLingering);
         if ($unackedInit >= self::DRAINING_CAP) {
            self::$DrainProbe ??= (Closure::bind(
               static fn (): Closure => Connection::examine(),
               null,
               Connection::class
            ))();
            self::$Sever ??= Closure::bind(
               static fn (Connection $Target): true => $Target->sever(),
               null,
               Connection::class
            );
            $ExamineInit = self::$DrainProbe;
            $SeverInit = self::$Sever;
            $now = time();
            $nowNS = (int) hrtime(true);
            $retrackInit = self::$pressured === false
               && self::$drainingPressured === false
               && count(self::$Connections) < self::RETRACK_MAX_CONNECTIONS;
            $writesBefore = $Connection->writes;
            $headSevered = false;

            if ($unackedInit === self::DRAINING_CAP && self::$Draining !== []) {
               $hid = array_key_first(self::$Draining);
               $Head = self::$Draining[$hid];
               $hMeta = self::$drainingMeta[$hid] ?? [0, 0, -1, 0, 0];
               unset(self::$Draining[$hid], self::$drainingMeta[$hid]);
               $hVerdict = ($ExamineInit)($Head, $hMeta, $now, $nowNS, 0, self::DRAINING_GRACE_NS, $retrackInit);
               if ($hVerdict === 2) {
                  self::$drainingEvictions++;
                  $retrackInit = false;
                  $headSevered = true;
                  ($SeverInit)($Head);
               }
               else if ($hVerdict === 1 && $Head->status <= self::STATUS_ESTABLISHED) {
                  self::$Draining[$hid] = $Head;
                  self::$drainingMeta[$hid] = $hMeta;
               }
            }

            if (
               $Connection->status <= self::STATUS_ESTABLISHED // @phpstan-ignore smallerOrEqual.alwaysTrue
               && $Connection->lingering === 0
               && $Connection->pendingBuffer === ''
               && isSet(self::$Draining[$id]) === false
               && isSet(self::$Writing[$id]) === false
            ) {
               $unackedAfter = count(self::$Draining) + count(self::$SlowLingering);
               if (
                  ($headSevered === false || $Connection->writes === $writesBefore)
                  && $unackedAfter < self::DRAINING_CAP
               ) {
                  self::$Draining[$id] = $Connection;
                  self::$drainingMeta[$id] = $initMeta;
               }
               else {
                  $initGraceNS = $unackedAfter > self::DRAINING_CAP
                     ? self::DRAINING_OVERFLOW_GRACE_NS
                     : self::DRAINING_GRACE_NS;
                  $verdict = ($ExamineInit)($Connection, $initMeta, $now, $nowNS, 0, $initGraceNS, $retrackInit);
                  if ($verdict === 2) {
                     self::$drainingEvictions++;
                     ($SeverInit)($Connection);
                  }
                  else if ($verdict === 1 && $Connection->status <= self::STATUS_ESTABLISHED) { // @phpstan-ignore smallerOrEqual.alwaysTrue
                     self::$Draining[$id] = $Connection;
                     self::$drainingMeta[$id] = $initMeta;
                  }
               }
            }
         }
         else {
            self::$Draining[$id] = $Connection;
            self::$drainingMeta[$id] = $initMeta;
         }
      }
      $unacked = count(self::$Draining) + count(self::$SlowLingering);
      if ($unacked <= self::DRAINING_HIGH_WATER) {
         if (self::$drainingPressured === false && self::$drainingEvictions > 0) {
            self::evaluate();
         }

         return null;
      }

      if ($nowNS === 0) {
         $nowNS = (int) hrtime(true);
      }
      if (self::$Draining !== [] && $unacked > self::DRAINING_CAP) {
         self::schedule($nowNS);
      }
      $intervalNS = $unacked > self::DRAINING_CAP
         ? self::DRAINING_OVERFLOW_INTERVAL_NS
         : self::DRAINING_PROBE_INTERVAL_NS;
      if (self::$lastDrainProbeNS > 0 && ($nowNS - self::$lastDrainProbeNS) < $intervalNS) {
         if (self::$drainingPressured === false && self::$drainingEvictions > 0) {
            self::evaluate();
         }

         return null;
      }
      self::$lastDrainProbeNS = $nowNS;

      self::$DrainProbe ??= (Closure::bind(
         static fn (): Closure => Connection::examine(),
         null,
         Connection::class
      ))();
      self::$Sever ??= Closure::bind(
         static fn (Connection $Target): true => $Target->sever(),
         null,
         Connection::class
      );
      $Examine = self::$DrainProbe;
      $Sever = self::$Sever;
      if ($now === 0) {
         $now = time();
      }
      $retrack = self::$pressured === false
         && self::$drainingPressured === false
         && count(self::$Connections) < self::RETRACK_MAX_CONNECTIONS;
      $probed = 0;

      while (self::$Draining !== []) {
         $unacked = count(self::$Draining) + count(self::$SlowLingering);
         if ($unacked <= self::DRAINING_HIGH_WATER) {
            break;
         }
         $limit = $unacked > self::DRAINING_CAP
            ? ($unacked > self::DRAINING_CAP * 2 ? 256 : self::DRAINING_OVERFLOW_BATCH)
            : self::DRAINING_PROBE_BATCH;
         if ($probed >= $limit) {
            break;
         }
         $cid = array_key_first(self::$Draining);
         $Candidate = self::$Draining[$cid];
         if ($Candidate === $Connection) {
            break;
         }
         $meta = self::$drainingMeta[$cid] ?? [0, 0, -1, 0, 0];
         unset(self::$Draining[$cid], self::$drainingMeta[$cid]);
         $probed++;
         $graceNS = $unacked > self::DRAINING_CAP
            ? self::DRAINING_OVERFLOW_GRACE_NS
            : self::DRAINING_GRACE_NS;
         $verdict = ($Examine)($Candidate, $meta, $now, $nowNS, 0, $graceNS, $retrack);
         if ($verdict === 2) {
            self::$drainingEvictions++;
            $retrack = false;
            ($Sever)($Candidate);
         }
         else if ($verdict === 1 && $Candidate->status <= self::STATUS_ESTABLISHED) {
            self::$Draining[$cid] = $Candidate;
            self::$drainingMeta[$cid] = $meta;
         }
      }

      if (self::$drainingPressured === false && self::$drainingEvictions > 0) {
         self::evaluate();
      }
      if (
         self::$overflowTimer > 0
         && (self::$Draining === [] || (count(self::$Draining) + count(self::$SlowLingering)) <= self::DRAINING_CAP)
      ) {
         self::unarm();
      }

      return null;
   }
   /**
    * Remove a connection from `$Writing` or `$Draining`.
    */
   private static function untrack (Connection $Connection, bool $pending = false): void // @phpstan-ignore method.unused (invoked via Closure::bind from Packages)
   {
      $id = spl_object_id($Connection);
      if ($pending) {
         unset(self::$Writing[$id]);

         return;
      }

      unset(self::$Draining[$id], self::$drainingMeta[$id]);
      if (
         self::$overflowTimer > 0
         && (self::$Draining === [] || (count(self::$Draining) + count(self::$SlowLingering)) <= self::DRAINING_CAP)
      ) {
         self::unarm();
      }
   }
   /**
    * Evict up to 4 oldest stalled deferred writers (`>= RECLAIM_MIN_AGE` s
    * without `WRITE_PROGRESS_QUANTUM` progress) when `Buffers::reserve()`
    * refuses a write, rotating active writers to the tail so head-of-line
    * downloads never shield stalled squatters behind them (H-HSC-37).
    */
   private static function relieve (Connection $Skip): bool // @phpstan-ignore method.unused (invoked via Closure::bind from Packages)
   {
      if (self::$Writing === []) {
         return false;
      }

      self::$StallProbe ??= (Closure::bind(
         static fn (): Closure => Connection::stall(),
         null,
         Connection::class
      ))();
      self::$Sever ??= Closure::bind(
         static fn (Connection $Target): true => $Target->sever(),
         null,
         Connection::class
      );
      $Stalled = self::$StallProbe;
      $Sever = self::$Sever;
      $now = time();
      $nowNS = (int) hrtime(true);
      $limit = min(self::RECLAIM_SCAN, count(self::$Writing));
      $scanned = 0;
      $evicted = 0;

      while ($scanned < $limit && self::$Writing !== []) {
         $id = array_key_first(self::$Writing);
         $Candidate = self::$Writing[$id];
         unset(self::$Writing[$id]);
         $scanned++;
         if ($Candidate === $Skip) {
            self::$Writing[$id] = $Candidate;
            continue;
         }
         $state = ($Stalled)($Candidate, $now, $nowNS, self::RECLAIM_MIN_AGE);
         if ($state === -1) {
            continue;
         }
         if ($state === 1) {
            ($Sever)($Candidate);
            if (++$evicted >= 4) {
               break;
            }
            continue;
         }
         // @ Rotate non-stalled active writer to the tail
         self::$Writing[$id] = $Candidate;
      }

      return $evicted > 0;
   }
   /**
    * Remove a connection from the lingering or carry-head tracking set.
    */
   private static function drop (Connection $Connection, bool $linger = false): void // @phpstan-ignore method.unused (invoked via Closure::bind from Packages)
   {
      $id = spl_object_id($Connection);
      if ($linger) {
         unset(self::$Lingering[$id], self::$SlowLingering[$id]);
         return;
      }

      unset(self::$Carrying[$id]);
   }
   /**
    * Non-destructively select one eligible connection slot for reclamation
    * when the worker has reached its `capacity` or `headroom` ceiling (H-HSC-16).
    *
    * Selection priority:
    * 1a. O(1) small-write lingering connection (`$Lingering`);
    * 1b. O(1) oldest-first large-write lingering connection (`$SlowLingering`):
    *     aged >= 250 ms (`SLOW_LINGER_GRACE_NS`) at <= 50% occupancy, aged
    *     >= 50 ms (`SLOW_LINGER_OVERFLOW_GRACE_NS` WAN-RTT floor) between 50%
    *     and 85% occupancy when unsaturated, or immediately when > 85% or when
    *     the listener backlog is actively overflowing (`$saturated`);
    * 2. Oldest stalled connection aged >= 2 s (probing `$Carrying` slow-headers
    *    first, then stalled writes anchored on progress-refreshed `$pendingSince`,
    *    stateless silent sockets, a request head inside a TLS record that has
    *    not ended (anchored on `$Torn`), or silent stalled body/trailer uploads);
    * 3. Oldest idle answered stateless keep-alive connection aged >= 2 s with
    *    no queued/active transfers.
    *
    * Because selection is non-destructive, `connect()` can check availability
    * before `accept(false)` without ever evicting a live peer on an empty
    * backlog or blacklisted/per-IP-refused arrival; `reclaim()` performs the
    * actual close inside `admit()` only after peer/policy checks pass.
    */
   private static function select (): null|Connection
   {
      // ? Tier 1a (strict O(1)): small-write lingering socket — immediately
      //   reclaimable ahead of large-write lingers and never starved behind them.
      while (self::$Lingering !== []) {
         $key = array_key_first(self::$Lingering);
         $Candidate = self::$Lingering[$key];
         if ($Candidate->status <= self::STATUS_ESTABLISHED && $Candidate->lingering > 0) {
            return $Candidate;
         }

         unset(self::$Lingering[$key]);
      }

      $nowNS = (int) hrtime(true);
      self::$LingerProbe ??= (Closure::bind(
         static fn (): Closure => Connection::classify(),
         null,
         Connection::class
      ))();
      $LingerProbe = self::$LingerProbe;

      // ? Tier 1b (strict O(1), oldest-first): large-write lingering socket aged
      //   past `SLOW_LINGER_GRACE_NS` (250 ms) at <= 50% occupancy, past
      //   `SLOW_LINGER_OVERFLOW_GRACE_NS` (50 ms WAN-RTT floor) between 50% and
      //   85% occupancy, or immediately (> 85%) so bursty `Connection: close` /
      //   `SHUT_WR` floods cannot create periodic 250 ms blackout waves (H-HSC-32).
      //   Checked before `$reclaimExhaustedAt` so newly-aged slow lingers wake
      //   ceiling admission within the same wall second.
      while (self::$SlowLingering !== []) {
         $key = array_key_first(self::$SlowLingering);
         $Candidate = self::$SlowLingering[$key];
         if ($Candidate->status > self::STATUS_ESTABLISHED || $Candidate->lingering <= 0) {
            unset(self::$SlowLingering[$key]);
            continue;
         }
         $live = max(1, count(self::$Connections));
         $slowCount = count(self::$SlowLingering);
         if (
            self::$saturated
            || $slowCount * 100 > $live * 85
         ) {
            return $Candidate;
         }
         $graceNS = $slowCount > intdiv($live, 2)
            ? self::SLOW_LINGER_OVERFLOW_GRACE_NS
            : self::SLOW_LINGER_GRACE_NS;
         if (($LingerProbe)($Candidate, $nowNS, $graceNS) !== 0) {
            return $Candidate;
         }
         break;
      }

      // ? Negative per-second cache: avoid O(N^2) table rescans when every
      //   live connection in this second is protected.
      $now = time();
      if (self::$reclaimExhaustedAt === $now) {
         return null;
      }

      self::$ReclaimProbe ??= (Closure::bind(
         static fn (): Closure => Connection::probe(),
         null,
         Connection::class
      ))();
      $Probe = self::$ReclaimProbe;

      $Stalled = null;
      $stalledAt = PHP_INT_MAX;
      $carryScanned = 0;

      // ? Tier 2(a) fast-path: inspect carrying slow-header sockets first so
      //   Slowloris peers are chosen immediately even behind hundreds of older
      //   idle keep-alive connections (insertion-ordered, capped at RECLAIM_SCAN).
      foreach (self::$Carrying as $id => $Candidate) {
         if ($Candidate->status > self::STATUS_ESTABLISHED || $Candidate->lingering > 0) {
            unset(self::$Carrying[$id]);
            continue;
         }
         if ($Candidate->handshaking || Ownership::check($Candidate)) {
            continue;
         }
         $score = ($Probe)($Candidate, $now, $nowNS, self::RECLAIM_MIN_AGE);
         if ($score < 0) {
            $anchor = -$score - 1;
            if ($anchor < $stalledAt) {
               $stalledAt = $anchor;
               $Stalled = $Candidate;
            }
         }
         if (++$carryScanned >= self::RECLAIM_SCAN) {
            break;
         }
      }
      if ($Stalled !== null) {
         return $Stalled;
      }

      $Idle = null;
      $idleUsed = PHP_INT_MAX;
      $scanned = 0;
      $noStalledInTable = self::$stalledExhaustedAt === $now;

      // @@ Insertion order puts oldest connections at the front; stop at
      //    `RECLAIM_SCAN` once a Tier 2 stalled victim is found (or once a
      //    prior full pass in `$now` already confirmed zero Tier 2 stalled
      //    sockets remain and a Tier 3 idle candidate was selected by oldest
      //    `$used` across the scanned window).
      foreach (self::$Connections as $Candidate) {
         if ($Candidate->status > self::STATUS_ESTABLISHED) {
            continue;
         }
         if ($Candidate->lingering > 0) {
            if (($LingerProbe)($Candidate, $nowNS, self::SLOW_LINGER_GRACE_NS) !== 0) {
               return $Candidate;
            }
            continue;
         }
         if ($Candidate->handshaking || Ownership::check($Candidate)) {
            continue;
         }

         $score = ($Probe)($Candidate, $now, $nowNS, self::RECLAIM_MIN_AGE);
         if ($score < 0) {
            $anchor = -$score - 1;
            if ($anchor < $stalledAt) {
               $stalledAt = $anchor;
               $Stalled = $Candidate;
            }
         }
         else if ($score > 0) {
            $anchor = $score - 1;
            if ($anchor < $idleUsed) {
               $idleUsed = $anchor;
               $Idle = $Candidate;
            }
         }

         if (
            ++$scanned >= self::RECLAIM_SCAN
            && ($Stalled !== null || ($noStalledInTable && $Idle !== null))
         ) {
            break;
         }
      }

      if ($Stalled === null) {
         self::$stalledExhaustedAt = $now;
      }

      // ?: Evict stalled attackers before idle keep-alive peers.
      $Victim = $Stalled ?? $Idle;
      if ($Victim !== null) {
         return $Victim;
      }

      self::$reclaimExhaustedAt = $now;

      // :
      return null;
   }
   /**
    * Reclaim one eligible connection slot when the worker has reached its
    * `capacity` or `headroom` ceiling (H-HSC-16).
    */
   private static function reclaim (): bool
   {
      $Victim = self::$Selected;
      self::$Selected = null;
      if ($Victim === null || $Victim->status > self::STATUS_ESTABLISHED) {
         $Victim = self::select();
      }
      if ($Victim === null) {
         return false;
      }

      $id = spl_object_id($Victim);
      unset(self::$Lingering[$id], self::$SlowLingering[$id]);
      // ? `Connection::close()` checks `SO_MEMINFO['wmem_queued']` (H-HSC-32):
      //   already-drained and small sockets close gracefully (`FIN`), while any
      //   socket still pinning `>= 4 KiB` in `SO_SNDBUF` aborts via `SO_LINGER {1, 0}` (`RST`).
      $Victim->close();

      // :
      return true;
   }
   /**
    * Name the ceiling a new connection would be refused for: `capacity`,
    * `headroom` or, given its peer's `$ip`, `ip`; null when none is reached.
    * Without an `$ip` only the worker-wide ceilings are consulted.
    */
   private static function classify (null|string $ip = null): null|string
   {
      // ?: Global ceiling.
      if (
         Server::$maxConnections > 0
         && count(self::$Connections) >= Server::$maxConnections
      ) {
         return 'capacity';
      }

      // ?: Loop headroom: a client holds at most one read and one write
      //    entry, so capping the census keeps the reserve free in both tables
      //    for the worker's own dependency waits (extra listeners beyond the
      //    primary and a WS relay take additional slots from the loop's
      //    capacity). Clamped so a worker always admits clients.
      $capacity = isSet(Server::$Event) && Server::$Event instanceof Capacity
         ? Server::$Event->capacity
         : Select::CAPACITY;
      if ($capacity <= 0) {
         return 'headroom';
      }
      $extra = max(0, self::$listeners - 1);
      $reserve = $extra > 0
         ? max(max(0, Server::$headroom) + $extra, self::$listeners)
         : max(0, Server::$headroom);
      if (count(self::$Connections) >= $capacity - min($reserve, max(0, $capacity - 2))) {
         return 'headroom';
      }

      // ?: Per-IP ceiling (opt-in; 0 = unlimited, reverse-proxy-safe default).
      if (
         $ip !== null
         && Server::$maxConnectionsPerIP > 0
         && (self::$ipConnections[$ip] ?? 0) >= Server::$maxConnectionsPerIP
      ) {
         return 'ip';
      }

      // :
      return null;
   }

   // Accept connection from client / Open connection with client / Connect with client
   /**
    * Put a connection under the worker's supervision sweep: once a second,
    * `sweep()` invokes `Connection::inspect()` on every supervised connection
    * to sync activity, poll decoder/header deadlines, and run its periodic
    * check when due.
    *
    * @return bool False when the worker's loop offers no recurring timers —
    *              the connection is not supervised here.
    */
   public static function supervise (Connection $Connection): bool
   {
      $Loop = Server::$Event ?? null;
      // ?:
      if ($Loop instanceof Repeating === false) {
         return false;
      }

      // ? A loop nobody sweeps yet — one driven without the worker's ticker —
      //   gets a timer of its own, armed once
      self::arm();

      // ? Self-heal bucket wheel if tests cleared `$Supervised` directly before
      //   enrolling a new connection (`CORR-L2`).
      if (self::$Supervised === [] && self::$Buckets !== []) {
         self::$Buckets = [];
         self::$Heap = null;
         self::$queued = [];
         self::$minDue = PHP_INT_MAX;
      }

      $id = spl_object_id($Connection);
      self::$Supervised[$id] = $Connection;
      if ($Connection->due !== 0) {
         self::place($Connection, $Connection->due);
      }

      // :
      return true;
   }
   /**
    * Build the private `Connection::$closeFlags` bucket read/write closure once.
    *
    * @return Closure(object, null|int): int
    */
   private static function locate (): Closure
   {
      return self::$Bucket ??= Closure::bind(
         static function (object $Target, null|int $set): int {
            /** @var Connection $Target */
            $old = ($Target->closeFlags >> 3) & 0x1FFFFFFFF;
            if ($set !== null) {
               $Target->closeFlags = ($Target->closeFlags & ~(0x1FFFFFFFF << 3)) | (($set & 0x1FFFFFFFF) << 3);
            }

            return $old;
         },
         null,
         Connection::class
      );
   }
   /**
    * Record a distinct due wall second in the min-heap and tighten `$minDue`.
    */
   private static function enqueue (int $due): void
   {
      if (isSet(self::$queued[$due]) === false) {
         self::$Heap ??= new SplMinHeap;
         self::$Heap->insert($due);
         self::$queued[$due] = true;
      }
      if ($due < self::$minDue) {
         self::$minDue = $due;
      }
   }
   /**
    * Place or remove a supervised connection in the due-second bucket wheel.
    */
   private static function place (Connection $Connection, int $due): void // @phpstan-ignore method.unused (invoked via Closure::bind from Connection)
   {
      $id = spl_object_id($Connection);
      $Locate = self::locate();
      $old = ($Locate)($Connection, null);
      if ($old !== 0) {
         // ? Lazy-forward timer wheel: keep `$Connection` in its earlier bucket
         //   until that bucket pops instead of churning `$Buckets` on forward slides.
         //   Checking `self::$Buckets[$old][$id]` guards against a stale `$bucket`
         //   left behind after a direct test `$Supervised = []` self-heal.
         if ($due > 0 && $due >= $old && isSet(self::$Supervised[$id], self::$Buckets[$old][$id])) {
            return;
         }
         if (isSet(self::$Buckets[$old][$id])) {
            unset(self::$Buckets[$old][$id]);
            if (self::$Buckets[$old] === []) {
               unset(self::$Buckets[$old]);
            }
            if (self::$Buckets === []) {
               self::$Heap = null;
               self::$queued = [];
               self::$minDue = PHP_INT_MAX;
            }
         }
         if ($due === 0 || isSet(self::$Supervised[$id]) === false) {
            ($Locate)($Connection, 0);

            return;
         }
      }

      if ($due !== 0 && isSet(self::$Supervised[$id])) {
         self::$Buckets[$due][$id] = $Connection;
         ($Locate)($Connection, $due);
         self::enqueue($due);
      }
   }
   /**
    * Enroll a connection holding a stateful decoder with a public `expire()`
    * method into `$Expiring`, arming the 1 s sweep even when
    * `connectionIdleTimeout === 0`.
    */
   private static function enlist (Connection $Connection): void // @phpstan-ignore method.unused (invoked via Closure::bind from Packages)
   {
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return;
      }

      self::arm();
      self::$Expiring[spl_object_id($Connection)] = $Connection;
   }
   /**
    * Take a connection off the worker's supervision sweep (and lingering/carry
    * sets when closing).
    */
   public static function release (Connection $Connection): void
   {
      $id = spl_object_id($Connection);
      unset(self::$Supervised[$id]);
      $old = (self::locate())($Connection, 0);
      if ($old !== 0 && isSet(self::$Buckets[$old][$id])) {
         unset(self::$Buckets[$old][$id]);
         if (self::$Buckets[$old] === []) {
            unset(self::$Buckets[$old]);
         }
         if (self::$Buckets === []) {
            self::$Heap = null;
            self::$queued = [];
            self::$minDue = PHP_INT_MAX;
         }
      }
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         unset(
            self::$Expiring[$id],
            self::$Lingering[$id],
            self::$SlowLingering[$id],
            self::$Carrying[$id],
            self::$Writing[$id],
            self::$Draining[$id],
            self::$drainingMeta[$id]
         );
         if (
            self::$overflowTimer > 0
            && (self::$Draining === [] || (count(self::$Draining) + count(self::$SlowLingering)) <= self::DRAINING_CAP)
         ) {
            self::unarm();
         }
      }
   }
   /**
    * Run the once-per-second worker supervision sweep: decay backlog
    * saturation, enforce protocol-armed header deadlines on carrying sockets,
    * sync read/write activity, and invoke each supervised connection's periodic
    * check when due.
    *
    * Called once a second by whoever keeps that cadence on the worker's
    * loop: the worker's own ticker — which thereby owns the sweep, so no
    * second timer wakes the loop — or the timer `supervise()` arms on a loop
    * driven without one.
    */
   public static function sweep (): void
   {
      // ? Whoever runs the sweep on a loop owns it there: a connection
      //   supervised from now on joins it instead of arming a timer
      $Loop = Server::$Event ?? null;
      $TakeActive = self::$TakeActive ??= (Closure::bind(
         static fn (): Closure => Connection::harvest(),
         null,
         Connection::class
      ))();
      if ($Loop instanceof Repeating && self::$Sweeper !== $Loop) {
         self::$Supervised = [];
         self::$Buckets = [];
         self::$Heap = null;
         self::$queued = [];
         self::$minDue = PHP_INT_MAX;
         self::$Expiring = [];
         ($TakeActive)();
         self::$Carrying = [];
         self::$Writing = [];
         self::$Draining = [];
         self::$drainingMeta = [];
         self::$drainingEvictions = 0;
         self::$lastDrainProbeNS = 0;
         self::unarm();
         self::$sweep = 0;
         self::$Sweeper = $Loop;
         self::$overloaded = false;
         self::$overloadSeconds = 0;
         self::$lastOverloadNS = $Loop instanceof Poll ? $Loop->overloadNS : 0;
      }

      // @ Sustained massive-wave overload detection (H-HSC-38): require >= 2
      //   consecutive 1 s sweeps spent >= 70% inside sliced (`> SLICE_BATCH`)
      //   `Poll` read waves that overran `SLICE_NS` (15 ms) so fast high-concurrency
      //   keep-alive fleets (`connections-1m`) never false-trigger.
      if ($Loop instanceof Poll) {
         $overloadNS = $Loop->overloadNS;
         $deltaNS = $overloadNS - self::$lastOverloadNS;
         self::$lastOverloadNS = $overloadNS;
         if ($deltaNS < 0) {
            $deltaNS = $overloadNS;
         }
         if ($deltaNS >= self::OVERLOAD_THRESHOLD_NS) {
            if (++self::$overloadSeconds >= self::OVERLOAD_SUSTAIN_SECONDS) {
               self::$overloaded = true;
            }
         }
         else {
            self::$overloadSeconds = 0;
            self::$overloaded = false;
         }
      }

      // @ Invalidate the per-second negative reclaim cache and decay listener
      //   backlog saturation after one quiet second so an exact-ACCEPTS burst
      //   never latches pressured mode indefinitely.
      self::$reclaimExhaustedAt = 0;
      self::$stalledExhaustedAt = 0;
      if (self::$saturatedListeners !== []) {
         foreach (self::$saturatedListeners as $index => $_) {
            if (isSet(self::$saturatedListenersRecently[$index])) {
               unset(self::$saturatedListenersRecently[$index]);
            }
            else {
               unset(self::$saturatedListeners[$index]);
            }
         }
         self::$saturated = (self::$saturatedListeners !== []);
         self::$saturatedRecently = (self::$saturatedListenersRecently !== []);
      }
      else if (self::$saturated) {
         if (self::$saturatedRecently) {
            self::$saturatedRecently = false;
         }
         else {
            self::$saturated = false;
         }
      }
      self::evaluate();

      $now = time();

      // @@ Proactive outbound write-stall reaping (H-HSC-37):
      //    1. Stalled userspace deferred writers (`$Writing`) under pressure or
      //       above `WRITING_HIGH_WATER` (unpressured isolated writers keep full
      //       `maxWriteWallTime` grace).
      $evictedWriting = false;
      if (
         self::$Writing !== []
         && (self::$pressured || count(self::$Writing) > self::WRITING_HIGH_WATER)
      ) {
         self::$StallProbe ??= (Closure::bind(
            static fn (): Closure => Connection::stall(),
            null,
            Connection::class
         ))();
         self::$Sever ??= Closure::bind(
            static fn (Connection $Target): true => $Target->sever(),
            null,
            Connection::class
         );
         $Stalled = self::$StallProbe;
         $Sever = self::$Sever;
         $nowNS = (int) hrtime(true);
         foreach (self::$Writing as $id => $Candidate) {
            $state = ($Stalled)($Candidate, $now, $nowNS, self::RECLAIM_MIN_AGE);
            if ($state === -1) {
               unset(self::$Writing[$id]);
               continue;
            }
            if ($state === 1) {
               unset(self::$Writing[$id]);
               $evictedWriting = true;
               try {
                  ($Sever)($Candidate);
               }
               catch (Throwable $Throwable) {
                  Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
               }
            }
         }
      }

      //    2. Large-write sockets holding unacked kernel `SO_SNDBUF` bytes
      //       (`$Draining`, plaintext and TLS): drained clients (`< 4 KiB`)
      //       unregister without closing; stalled peers past `maxWriteWallTime`
      //       (or `RECLAIM_MIN_AGE` under pressure / high-water) are aborted
      //       via `SO_LINGER {1, 0}`.
      self::$drainingEvictions = 0;
      $hadDraining = self::$Draining !== [];
      if ($hadDraining) {
         self::$DrainProbe ??= (Closure::bind(
            static fn (): Closure => Connection::examine(),
            null,
            Connection::class
         ))();
         self::$Sever ??= Closure::bind(
            static fn (Connection $Target): true => $Target->sever(),
            null,
            Connection::class
         );
         $Examine = self::$DrainProbe;
         $Sever = self::$Sever;
         $nowNS = (int) hrtime(true);
         $retrack = self::$pressured === false
            && self::$drainingPressured === false
            && count(self::$Connections) < self::RETRACK_MAX_CONNECTIONS;
         $stallSeconds = (self::$pressured || (count(self::$Draining) + count(self::$SlowLingering)) > self::DRAINING_HIGH_WATER)
            ? self::RECLAIM_MIN_AGE
            : max(self::RECLAIM_MIN_AGE, Server::$maxWriteWallTime);

         foreach (self::$Draining as $id => $Candidate) {
            if (isSet(self::$Draining[$id]) === false) { // @phpstan-ignore isset.offset (re-entrant sever() may remove later entries)
               continue;
            }
            $meta = self::$drainingMeta[$id] ?? [0, 0, -1, 0, 0];
            $verdict = ($Examine)($Candidate, $meta, $now, $nowNS, $stallSeconds, 0, $retrack);
            if ($verdict === 0) {
               unset(self::$Draining[$id], self::$drainingMeta[$id]);
            }
            else if ($verdict === 2) {
               unset(self::$Draining[$id], self::$drainingMeta[$id]);
               self::$drainingEvictions++;
               $retrack = false;
               try {
                  ($Sever)($Candidate);
               }
               catch (Throwable $Throwable) {
                  Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
               }
            }
            else if (isSet(self::$Draining[$id]) && $Candidate->status <= self::STATUS_ESTABLISHED) { // @phpstan-ignore isset.offset
               self::$drainingMeta[$id] = $meta;
            }
         }
      }
      if (
         self::$overflowTimer > 0
         && (self::$Draining === [] || (count(self::$Draining) + count(self::$SlowLingering)) <= self::DRAINING_CAP)
      ) {
         self::unarm();
      }
      if ($hadDraining || self::$drainingPressured || $evictedWriting) {
         self::evaluate();
      }

      // ? Self-heal bucket wheel if tests cleared `$Supervised` directly.
      if (self::$Supervised === [] && self::$Buckets !== []) {
         self::$Buckets = [];
         self::$Heap = null;
         self::$queued = [];
         self::$minDue = PHP_INT_MAX;
      }

      // ! Harvest `Packages::$active` and advance `Packages::$epoch` BEFORE
      //   Phase 1/2 callbacks run (`SEC-M2`) so any cross-connection write
      //   triggered during Phase 1/2 enrolls cleanly in the NEXT tick's set.
      $packageActive = ($TakeActive)();

      /** @var array<int,true> Connections already inspected during this sweep tick. */
      $inspected = [];

      // @@ 1. Carrying connections with an armed header-read deadline (checked
      //       even when `connectionIdleTimeout === 0`).
      if (self::$Carrying !== []) {
         foreach (self::$Carrying as $id => $Connection) {
            if ($Connection->status > self::STATUS_ESTABLISHED) {
               unset(self::$Carrying[$id]);
               continue;
            }

            $inspected[$id] = true;
            try {
               $Connection->inspect($now);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
            }
         }
      }

      // @@ 2. Connections holding a stateful decoder with a public `expire()`
      //       method (body/trailer deadlines enforced even when
      //       `connectionIdleTimeout === 0`).
      if (self::$Expiring !== []) {
         foreach (self::$Expiring as $id => $Connection) {
            // ? A prior sibling's `expire()` may have replaced this peer's
            //   decoder with a non-expiring one (`CORR-L1`).
            if (isSet(self::$Expiring[$id]) === false) { // @phpstan-ignore isset.offset (re-entrant sibling may remove entry)
               continue;
            }
            if ($Connection->status > self::STATUS_ESTABLISHED || $Connection->Decoder === null) {
               unset(self::$Expiring[$id]);
               continue;
            }
            if (isSet($inspected[$id])) {
               continue;
            }

            $inspected[$id] = true;
            try {
               $Connection->inspect($now);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
            }
         }
      }

      // @@ 3. Active connections with recent read/write activity since the last
      //       sweep: sync read/write watermarks and slide `$due` forward lazily
      //       so 1× idle expiration and Tier 3 reclaim stay exact while untouched
      //       idle connections pay O(0) and `$packageActive` holds only ints.
      if ($packageActive !== []) {
         $checkInspected = $inspected !== [];
         $trackInspected = self::$Buckets !== [] && self::$minDue <= $now;
         foreach ($packageActive as $id => $fd) {
            if ($checkInspected && isSet($inspected[$id])) {
               continue;
            }
            $Connection = self::$Supervised[$id] ?? null;
            if ($Connection === null) {
               $Candidate = self::$Connections[$fd] ?? null;
               // ? Match parent contract (`CORR-M2`): unsupervised fallback only
               //   covers `$due === 0`, never a connection released while `$due > 0`.
               if (
                  $Candidate !== null
                  && spl_object_id($Candidate) === $id
                  && $Candidate->due === 0
               ) {
                  $Connection = $Candidate;
               }
            }
            if ($Connection === null || $Connection->status > self::STATUS_ESTABLISHED) {
               continue;
            }

            if ($trackInspected) {
               $inspected[$id] = true;
            }
            try {
               $Connection->inspect($now);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
            }
         }
      }

      // @@ 4. Due-second lazy-forward bucket wheel backed by `SplMinHeap`:
      //       extract ONLY due bucket keys (`$sec <= $now`) in O(due_buckets log B).
      //       Connections whose `$due` was lazily slid forward past `$now`
      //       re-bucket directly without calling `inspect($now)`.
      if (self::$Buckets !== [] && self::$minDue <= $now) {
         $dueKeys = [];
         $Heap = self::$Heap;
         while ($Heap !== null && $Heap->isEmpty() === false && $Heap->top() <= $now) {
            $sec = $Heap->extract();
            unset(self::$queued[$sec]);
            if (isSet(self::$Buckets[$sec])) {
               $dueKeys[] = $sec;
            }
         }
         while ($Heap !== null && $Heap->isEmpty() === false && isSet(self::$Buckets[$Heap->top()]) === false) {
            unset(self::$queued[$Heap->extract()]);
         }
         self::$minDue = ($Heap === null || $Heap->isEmpty()) ? PHP_INT_MAX : $Heap->top();

         $Locate = self::locate();
         foreach ($dueKeys as $sec) {
            if (isSet(self::$Buckets[$sec]) === false) {
               continue;
            }
            $Bucket = self::$Buckets[$sec];
            unset(self::$Buckets[$sec]);
            foreach ($Bucket as $id => $Connection) {
               if (($Locate)($Connection, null) !== $sec) {
                  continue;
               }
               if (isSet(self::$Buckets[$sec][$id])) {
                  unset(self::$Buckets[$sec][$id]);
                  if (self::$Buckets[$sec] === []) {
                     unset(self::$Buckets[$sec]);
                  }
               }
               $due = $Connection->due;
               if (
                  isSet(self::$Supervised[$id]) === false
                  || $Connection->status > self::STATUS_ESTABLISHED
                  || $due === 0
               ) {
                  ($Locate)($Connection, 0);
                  continue;
               }
               if ($due > $now || isSet($inspected[$id])) {
                  self::$Buckets[$due][$id] = $Connection;
                  ($Locate)($Connection, $due);
                  self::enqueue($due);
                  continue;
               }

               ($Locate)($Connection, 0);
               $inspected[$id] = true;
               try {
                  $Connection->inspect($now);
               }
               catch (Throwable $Throwable) {
                  // @ Reported; one failing check must not starve the others
                  Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
               }
               if (
                  ($Locate)($Connection, null) === 0
                  && isSet(self::$Supervised[$id]) // @phpstan-ignore isset.offset (re-entrant inspect() may release $Connection)
                  && $Connection->status <= self::STATUS_ESTABLISHED
                  && ($due = $Connection->due) !== 0
               ) {
                  self::$Buckets[$due][$id] = $Connection;
                  ($Locate)($Connection, $due);
                  self::enqueue($due);
               }
            }
         }

         if (self::$Buckets === []) {
            self::$Heap = null;
            self::$queued = [];
            self::$minDue = PHP_INT_MAX;
         }
         else if (self::$Heap !== null) {
            while (self::$Heap->isEmpty() === false && isSet(self::$Buckets[self::$Heap->top()]) === false) {
               unset(self::$queued[self::$Heap->extract()]);
            }
            self::$minDue = self::$Heap->isEmpty() ? PHP_INT_MAX : self::$Heap->top();
         }
      }
   }

   /**
    * Accept pending connections on an explicit ready listening socket.
    *
    * Scopes the active listener socket and fair share budget around
    * `connect()` so `WPI\Connections::connect()` keeps its zero-argument 1.x
    * signature for subclasses.
    *
    * @param mixed $Socket            Ready listening stream resource.
    * @param int   $share             Number of ready listeners sharing this tick (`>= 1`).
    * @param int   $remaining         Ready listeners still to be served in this pass,
    *                                 including this one (`1..$share`).
    * @param array<int,mixed> $batch  Active ready listener resources in this pass
    *                                 (passed at pass start for exact ready-TLS budgeting).
    *
    * @return bool Whether at least one connection was admitted.
    */
   public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
   {
      $previousAccepting = $this->accepting;
      $previousShare = $this->share;
      $previousRemaining = $this->remaining;
      $previousWaveBatch = $this->waveBatch;
      $previousWaveSecure = $this->waveSecure;
      $previousWaveRemaining = $this->waveRemaining;
      $previousSecureServed = $this->secureServed;
      $nested = $previousAccepting !== null;
      $this->accepting = is_resource($Socket) ? $Socket : null;
      $this->share = $share > 1 ? $share : 1;
      $this->remaining = $remaining > 1 ? $remaining : 1;
      if (
         $nested
         || $batch !== []
         || $this->remaining >= $this->share
         || ($this->waveRemaining > 0 && $this->remaining >= $this->waveRemaining)
      ) {
         $this->secureServed = 0;
         $this->waveBatch = $batch;
         $this->waveSecure = null;
      }

      try {
         return $this->connect();
      }
      finally {
         $currentRemaining = $this->remaining;
         $this->accepting = $previousAccepting;
         $this->share = $previousShare;
         $this->remaining = $previousRemaining;
         if ($nested) {
            $this->waveBatch = $previousWaveBatch;
            $this->waveSecure = $previousWaveSecure;
            $this->waveRemaining = $previousWaveRemaining;
            $this->secureServed = $previousSecureServed;
         }
         else if ($currentRemaining <= 1) {
            $this->waveBatch = [];
            $this->waveSecure = null;
            $this->waveRemaining = 0;
            $this->secureServed = 0;
         }
         else {
            $this->waveRemaining = $currentRemaining;
         }
      }
   }
   /**
    * Accept the connections the listener's readiness reported: the one that
    * woke the loop, then whatever else waits in the listener's backlog, up
    * to `ACCEPTS` per readiness (divided fairly when multiple listeners are
    * simultaneously ready).
    *
    * The drain stops at the empty backlog, when the worker starts recycling,
    * before an accept a worker-wide ceiling already reached would refuse
    * (`capacity`, `headroom`, `handshakes`), and at the first refusal that
    * is not about its peer alone (`REFUSALS`: any but `peer`, `blacklist`
    * and `ip`): the rest of the backlog stays queued for a later pass.
    *
    * @return bool Whether at least one of them was admitted.
    */
   public function connect (): bool
   {
      // ! Resolve the ready listener socket and its per-listener metadata once
      //   for this accept burst (O(1) integer lookup; zero per-request cost).
      $Listener = is_resource($this->accepting) ? $this->accepting : $this->Server->Socket;
      $listenerCount = count($this->Server->listening);
      if ($listenerCount > 0) {
         self::$listeners = $listenerCount;
      }
      $meta = is_resource($Listener)
         ? ($this->Server->listening[(int) $Listener] ?? null)
         : null;
      $listenerIndex = $meta['index'] ?? 0;
      $listenerSecure = $meta !== null
         ? $meta['secure']
         : isSet(Server::$context['ssl']);
      $shareBurst = $this->share > 1
         ? max(1, intdiv(static::ACCEPTS, $this->share))
         : static::ACCEPTS;
      $burst = $shareBurst;
      // ! Save prior burst context so nested `receive()`/`connect()` calls
      //   never clobber an outer listener burst's `$listener`/`$secure`/`$Selected`
      //   or wave TLS handshake counters.
      $nestedConnect = $this->inConnect;
      $previousWaveBatch = $this->waveBatch;
      $previousWaveSecure = $this->waveSecure;
      $previousSecureServed = $this->secureServed;
      $PreviousSelected = self::$Selected;
      $previousAccepting = $this->accepting;
      $previousListener = $this->listener;
      $previousSecure = $this->secure;

      $admitted = false;
      $accepts = 0;

      // @@ Drain the backlog in this pass: one accept per readiness let a
      //    connection burst wait for the worker's passes, and a pass serves
      //    every request of every ready connection — seconds under HTTP/2
      //    multiplexing, where one read carries a whole batch of streams.
      $this->inConnect = true;
      try {
         if ($this->share > 1) {
            $live = count(self::$Connections);
            $free = max(0, self::limit() - $live);
            $reclaimable = count(self::$Lingering);
            if (
               self::$SlowLingering !== []
               && (
                  self::$saturated
                  || count(self::$SlowLingering) * 100 > max(1, $live) * 85
               )
            ) {
               $reclaimable += count(self::$SlowLingering);
            }
            $budget = $free + $reclaimable;
            // ? Cap every ready listener symmetrically by its share of `$budget`:
            //   evaluates to `1` when `$budget === 0`, `ceil($budget / $remaining)`
            //   for `$remaining > 1`, and `min($burst, $budget)` for `$remaining === 1`,
            //   preventing last-listener priority inversion into Tier 2/3 scans
            //   (overflow-safe for `PHP_INT_MAX` ceilings).
            $burst = min(
               $burst,
               $budget === 0 ? 1 : intdiv($budget - 1, $this->remaining) + 1
            );

            if ($listenerSecure && $listenerCount > 1) {
               if ($this->waveSecure === null) {
                  $secureCount = 0;
                  if ($this->waveBatch !== []) {
                     foreach ($this->waveBatch as $Candidate) {
                        if (
                           is_resource($Candidate)
                           && ($this->Server->listening[(int) $Candidate]['secure'] ?? false) === true
                        ) {
                           $secureCount++;
                        }
                     }
                     $this->waveBatch = [];
                  }
                  else {
                     foreach ($this->Server->listening as $info) {
                        if ($info['secure']) {
                           $secureCount++;
                        }
                     }
                  }
                  $this->waveSecure = $secureCount;
               }
               $secureCount = $this->waveSecure;
               if ($secureCount > 1) {
                  $secureRemaining = min($this->remaining, max(1, $secureCount - $this->secureServed));
                  $availableHandshakes = max(0, max(1, Server::$maxPendingHandshakes) - self::$pendingHandshakes);
                  $burst = min(
                     $burst,
                     $availableHandshakes === 0
                        ? 1
                        : intdiv($availableHandshakes - 1, $secureRemaining) + 1
                  );
               }
               $this->secureServed++;
            }
         }

         self::$Selected = null;
         $this->accepting = $Listener;
         $this->listener = $listenerIndex;
         $this->secure = $listenerSecure;

         for (; $accepts < $burst; $accepts++) {
            // ? The backlog beyond the reported connection, while it can be admitted
            if ($accepts > 0) {
               // ? Recycling: the dispatch limit is spent — the rest of the
               //   backlog is left to the slot's next worker
               if (Server::$recycling) {
                  break;
               }
               // ? A worker-wide ceiling already reached would refuse the next
               //   connection: check non-destructively via `select()` whether an
               //   eligible slot can be reclaimed, caching the candidate across
               //   peer-specific refusals (`blacklist`/`ip`/`peer`) and handing it
               //   to `admit()`/`reclaim()` to avoid duplicate scans (H-HSC-16).
               if (
                  $listenerSecure
                  && self::$pendingHandshakes >= max(1, Server::$maxPendingHandshakes)
               ) {
                  break;
               }
               if (self::classify() !== null) {
                  if (self::$Selected !== null && self::$Selected->status > self::STATUS_ESTABLISHED) {
                     self::$Selected = null;
                  }
                  self::$Selected ??= self::select();
                  if (self::$Selected === null) {
                     break;
                  }
               }
            }

            $Accepted = $this->accept($accepts === 0);
            if ($Accepted === false) {
               // @ Kernel listen backlog drained for THIS listener (only when
               //   an empty non-blocking accept ended the drain, never on a
               //   reported accept failure): clear only this listener's latch
               //   so a quiet sibling never wipes saturation on a flooded one.
               if ($accepts > 0 && isSet(self::$saturatedListeners[$listenerIndex])) {
                  unset(
                     self::$saturatedListeners[$listenerIndex],
                     self::$saturatedListenersRecently[$listenerIndex]
                  );
                  self::$saturated = (self::$saturatedListeners !== []);
                  self::$saturatedRecently = (self::$saturatedListenersRecently !== []);
                  if (self::$saturated === false) {
                     self::evaluate();
                  }
               }
               break;
            }

            $refusal = $this->admit($Accepted);
            if ($refusal === null) {
               $admitted = true;

               continue;
            }

            // ? Refused for a reason beyond its peer — the event loop, a
            //   connection that could not be built, a worker-wide ceiling (which
            //   the guard above would catch on the next accept as well): the
            //   rest would be accepted only to be closed
            if ($refusal !== 'peer' && $refusal !== 'blacklist' && $refusal !== 'ip') {
               break;
            }
         }
      }
      finally {
         $this->inConnect = $nestedConnect;
         if ($nestedConnect) {
            $this->waveBatch = $previousWaveBatch;
            $this->waveSecure = $previousWaveSecure;
            $this->secureServed = $previousSecureServed;
         }
         self::$Selected = $PreviousSelected;
         $this->accepting = $previousAccepting;
         $this->listener = $previousListener;
         $this->secure = $previousSecure;
      }

      // @ Only latch backlog saturation when at least one peer was admitted so
      //   blacklisted or per-IP-capped floods cannot pin pressured mode at low
      //   occupancy (H-HSC-16).
      if ($admitted && $accepts >= $shareBurst) {
         self::$saturatedListeners[$listenerIndex] = true;
         self::$saturatedListenersRecently[$listenerIndex] = true;
         self::$saturated = true;
         self::$saturatedRecently = true;
      }

      // :
      return $admitted;
   }

   /**
    * Accept one pending connection from the listener and set it up.
    *
    * @param bool $reported Whether the listener's readiness reported it: its
    *   failure is counted as an `accept` refusal. A later accept of the same
    *   readiness does not wait, and an empty backlog ends the drain uncounted.
    *
    * @return resource|false The accepted socket, or false.
    */
   protected function accept (bool $reported)
   {
      $this->unbuffered = false;
      $Socket = false;
      $Target = is_resource($this->accepting) ? $this->accepting : $this->Server->Socket;

      try {
         // ! Always non-blocking timeout 0 (`TCP-93`): an empty backlog never blocks
         //   for `default_socket_timeout` even if readiness was raced or re-armed
         /** @var resource|false $Socket */
         $Socket = @stream_socket_accept($Target, 0);
         if ($Socket === false) {
            if ($reported) {
               self::$errors['connection']++;
               self::$refused['accept']++;
            }

            return false;
         }

         stream_set_timeout($Socket, 0);

         stream_set_blocking($Socket, false); // +15% performance

         $this->unbuffered = stream_set_read_buffer($Socket, 0) === 0;

         #stream_set_chunk_size($Socket, 65535);

         #stream_set_read_buffer($Socket, 65535);
         #stream_set_write_buffer($Socket, 65535);
      }
      catch (Throwable) {
         // ? An accepted socket that could not be set up is a refusal; a
         //   later accept that threw on an empty backlog is not
         $accepted = is_resource($Socket);
         if ($accepted) {
            @fclose($Socket);
         }

         if ($reported || $accepted) {
            self::$errors['connection']++;
            self::$refused['accept']++;
         }

         return false;
      }

      // :
      return $Socket;
   }

   /**
    * Admit one accepted socket: identify its peer, check it against the
    * blacklist and the ceilings (reclaiming an eligible slot at worker
    * capacity/headroom when the peer itself would be admitted), register it,
    * add it to the event loop, and refresh pressure hysteresis.
    *
    * @param resource $Socket The accepted socket; closed when it is refused.
    *
    * @return null|string Null when the connection was admitted; otherwise why
    *   it was refused (`REFUSALS`), the reason it was counted under.
    */
   protected function admit ($Socket): null|string
   {
      $unbuffered = $this->unbuffered;
      $this->unbuffered = false;

      // ! Resolve the kernel-owned peer identity before constructing a
      //   Connection. A reset socket can still be returned by accept() after
      //   getpeername has become unavailable; no partially initialized object
      //   may escape into blacklist, limiter, TLS, or event-loop paths.
      $peer = @stream_socket_get_name($Socket, true);
      if ($peer === false) {
         self::$errors['connection']++;
         self::$refused['peer']++;
         @fclose($Socket);

         return 'peer';
      }

      [$IP, $port] = Peer::parse($peer);
      if ($IP === '' || $port < 1 || $port > 65_535) {
         self::$errors['connection']++;
         self::$refused['peer']++;
         @fclose($Socket);

         return 'peer';
      }

      try {
         // @ Instance only a fully identified connection.
         $Connection = new Connection($Socket, $IP, $port, listener: $this->listener, secure: $this->secure);
      }
      catch (Throwable) {
         self::$errors['connection']++;
         self::$refused['accept']++;
         @fclose($Socket);

         return 'accept';
      }
      if ($unbuffered) {
         self::$StampUnbuffered ??= (Closure::bind(
            static fn (): Closure => Connection::mark(),
            null,
            Connection::class
         ))();
         (self::$StampUnbuffered)($Connection);
      }

      // @ Check connection
      if ( $Connection->check() === false ) {
         self::$errors['connection']++;
         self::$refused['blacklist']++;
         $Connection->close();
         return 'blacklist';
      }

      // ? Concurrency ceilings (audit F-2): shed when the global or this peer's
      //   per-IP limit is reached, bounding FD/memory under a connection flood.
      //   When the worker ceiling is full, reclaim an eligible slot ONLY when
      //   this peer is not already blocked by `maxConnectionsPerIP` or
      //   `maxPendingHandshakes` (a refused peer must never evict a live slot).
      $refusal = self::classify($Connection->ip);
      if ($refusal === 'capacity' || $refusal === 'headroom') {
         if (
            Server::$maxConnectionsPerIP > 0
            && (self::$ipConnections[$Connection->ip] ?? 0) >= Server::$maxConnectionsPerIP
         ) {
            $refusal = 'ip';
         }
         else if (
            $Connection->handshaking
            && self::$pendingHandshakes >= max(1, Server::$maxPendingHandshakes)
         ) {
            $refusal = 'handshakes';
         }
         else if (self::reclaim()) {
            $refusal = self::classify($Connection->ip);
         }
      }
      if ($refusal !== null) {
         self::$errors['connection']++;
         self::$refused[$refusal]++;
         $Connection->close();
         return $refusal;
      }

      // ? Pending TLS ceiling: apply after peer/global admission but before
      //   any crypto work. The fail-closed minimum prevents a direct static
      //   assignment of zero/negative values from silently disabling the
      //   unauthenticated-handshake bound.
      if (
         $Connection->handshaking
         && self::$pendingHandshakes >= max(1, Server::$maxPendingHandshakes)
      ) {
         self::$errors['connection']++;
         self::$refused['handshakes']++;
         $Connection->close();
         return 'handshakes';
      }

      // @ Set stats
      $this->connections++;

      // @ Set Connection
      self::$Connections[(int) $Socket] = $Connection;
      // ! Counted where it is registered: whatever closes it from here on
      //   (`Connection::close()`) counts it closed
      self::$accepted++;
      // @ Track all admitted peers before crypto (balanced by close()).
      self::$ipConnections[$Connection->ip] =
         (self::$ipConnections[$Connection->ip] ?? 0) + 1;
      if ($Connection->handshaking) {
         self::$pendingHandshakes++;
      }

      // @ Add Connection Data read to Event loop
      $added = Server::$Event->add($Socket, Server::$Event::EVENT_READ, $Connection);
      #Server::$Event->add($Socket, Server::$Event::EVENT_WRITE, $Connection);

      // ? Event loop full (select FD ceiling): shed the connection — an accepted
      //   socket that is never registered would stay ESTABLISHED and unread forever
      if ($added === false) {
         self::$errors['connection']++;
         self::$refused['loop']++;
         $this->close($Socket);

         return 'loop';
      }

      // @ Refresh pressure hysteresis and ensure the 1 s sweep is armed (even
      //   when `connectionIdleTimeout === 0`) only after the socket joins the
      //   event loop so a loop-refused accept never latches pressured mode.
      self::evaluate();
      self::arm();

      // @ Worker recycling: a node whose dispatch is the connection counts
      //   each admitted one here (HTTP counts its requests instead)
      if (Server::$counting && $this->Server::DISPATCH === 'connection') {
         Server::count();
      }

      // :
      return null;
   }

   /**
    * Close connection with client
    *
    * @param resource $Connection
    *
    * @return bool
    */
   public function close ($Connection): bool
   {
      // @ Close all Connections
      #if ($Connection === null) {
      #   foreach(self::$Connections as $Connection) {
      #      $Connection->close();
      #   }

      #   return true;
      #}

      $connection = (int) $Connection;

      // @ Close specific Connection
      if ( isSet(self::$Connections[$connection]) ) {
         $closed = self::$Connections[$connection]->close();
      }
      else {
         $closed = false;
      }

      // @ On success
      if ($closed) {
         // Remove closed connection from @peers
         #unset(self::$Connections[$connection]);

         return true;
      }

      return false;
   }
}
