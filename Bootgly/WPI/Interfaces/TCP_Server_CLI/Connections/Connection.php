<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;


use const SO_LINGER;
use const SO_MEMINFO;
use const SOL_SOCKET;
use function count;
use function defined;
use function fclose;
use function function_exists;
use function hrtime;
use function is_array;
use function is_callable;
use function is_resource;
use function max;
use function socket_get_option;
use function socket_import_stream;
use function socket_set_option;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_enable_crypto;
use function strlen;
use function time;
use Closure;
use Socket;
use stdClass;
use Throwable;
use WeakMap;

use Bootgly\ACI\Events\Timer;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;


class Connection extends Packages
{
   // * Config
   /** @var resource */
   public $Socket;

   /**
    * Static `Timer` ids this connection owns, deleted on close.
    *
    * @var array<int>
    */
   public array $timers {
      &get {
         self::$Timers ??= new WeakMap;
         $Box = self::$Timers[$this] ??= new stdClass;
         if (isSet($Box->timers) === false) {
            $Box->timers = [];
         }
         /** @var array<int> $timers */
         $timers = &$Box->timers;

         return $timers;
      }
      set (array $value) {
         if ($value === []) {
            if (self::$Timers !== null) {
               unset(self::$Timers[$this]);
            }

            return;
         }
         self::$Timers ??= new WeakMap;
         $Box = self::$Timers[$this] ??= new stdClass;
         $Box->timers = $value;
      }
   }
   public int $expiration {
      get {
         if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this][0])) {
            return self::$ActivityOverflow[$this][0];
         }

         return $this->activity & 0x7FFFFFFF;
      }
      set (int $value) {
         if ($value >= 0 && $value <= 0x7FFFFFFF) {
            if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this])) {
               $entry = self::$ActivityOverflow[$this];
               unset($entry[0]);
               if ($entry === []) {
                  unset(self::$ActivityOverflow[$this]);
                  if (count(self::$ActivityOverflow) === 0) {
                     self::$ActivityOverflow = null;
                  }
               }
               else {
                  self::$ActivityOverflow[$this] = $entry;
               }
            }
            $this->activity = ($this->activity & ~0x7FFFFFFF) | $value;

            return;
         }
         self::$ActivityOverflow ??= new WeakMap;
         $entry = self::$ActivityOverflow[$this] ?? [];
         $entry[0] = $value;
         self::$ActivityOverflow[$this] = $entry;
         $this->activity &= ~0x7FFFFFFF;
      }
   }

   // * Data
   // @ Remote
   public string $ip;
   public int $port;

   // * Metadata
   public readonly int $id;
   public private(set) int $listener = 0;
   public bool $encrypted = false;
   public bool $handshaking = false;
   public int $handshakeTimer {
      get => self::$HandshakeTimers !== null ? (self::$HandshakeTimers[$this] ?? 0) : 0;
      set (int $value) {
         if ($value === 0) {
            if (self::$HandshakeTimers !== null) {
               unset(self::$HandshakeTimers[$this]);
            }

            return;
         }
         self::$HandshakeTimers ??= new WeakMap;
         self::$HandshakeTimers[$this] = $value;
      }
   }
   public int $status;
   // @ State
   // Packed lifecycle ints (bits 0..62, non-negative):
   //   bits 0..29:  $cadence (30-bit unsigned, 0..1_073_741_823 > Select::HORIZON)
   //   bits 30..62: $started (33-bit unsigned UNIX wall second, year 2242;
   //                out-of-range values spill losslessly to `$ActivityOverflow` key 2)
   private int $life = 0;
   public int $started {
      get {
         if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this][2])) {
            return self::$ActivityOverflow[$this][2];
         }

         return ($this->life >> 30) & 0x1FFFFFFFF;
      }
      set (int $value) {
         $hadDue = ($this->closeFlags & (1 << 36)) !== 0
            || (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this]));
         $prevDue = $hadDue ? $this->due : 0;

         if ($value >= 0 && $value <= 0x1FFFFFFFF) {
            if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this])) {
               $entry = self::$ActivityOverflow[$this];
               unset($entry[2]);
               if ($entry === []) {
                  unset(self::$ActivityOverflow[$this]);
                  if (count(self::$ActivityOverflow) === 0) {
                     self::$ActivityOverflow = null;
                  }
               }
               else {
                  self::$ActivityOverflow[$this] = $entry;
               }
            }
            $this->life = ($this->life & 0x3FFFFFFF) | ($value << 30);
         }
         else {
            self::$ActivityOverflow ??= new WeakMap;
            $entry = self::$ActivityOverflow[$this] ?? [];
            $entry[2] = $value;
            self::$ActivityOverflow[$this] = $entry;
            $this->life &= 0x3FFFFFFF;
         }

         if ($hadDue && $prevDue !== 0) {
            if ($value >= 0 && $value <= 0x1FFFFFFFF) {
               $delta = $prevDue - $value;
               if ($delta >= -33_554_432 && $delta <= 33_554_431) {
                  if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
                     unset(self::$DueOverflow[$this]);
                     if (count(self::$DueOverflow) === 0) {
                        self::$DueOverflow = null;
                     }
                  }
                  $this->closeFlags = ($this->closeFlags & 0x0FFFFFFFFF)
                     | (1 << 36)
                     | (($delta & 0x3FFFFFF) << 37);

                  return;
               }
            }
            $this->closeFlags &= 0x0FFFFFFFFF;
            self::$DueOverflow ??= new WeakMap;
            self::$DueOverflow[$this] = $prevDue;
         }
      }
   }
   // Packed expiration & last-activity ints (bits 0..62, non-negative):
   //   bits 0..30:  $expiration (31-bit unsigned, 0..2_147_483_647 > Select::HORIZON * 2)
   //   bits 31..62: $used       (32-bit unsigned UNIX wall second, year 2106)
   // Out-of-range values spill losslessly to `$ActivityOverflow` WeakMap.
   private int $activity = 0;
   public int $used {
      get {
         if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this][1])) {
            return self::$ActivityOverflow[$this][1];
         }

         return ($this->activity >> 31) & 0xFFFFFFFF;
      }
      set (int $value) {
         if ($value >= 0 && $value <= 0xFFFFFFFF) {
            if (self::$ActivityOverflow !== null && isSet(self::$ActivityOverflow[$this])) {
               $entry = self::$ActivityOverflow[$this];
               unset($entry[1]);
               if ($entry === []) {
                  unset(self::$ActivityOverflow[$this]);
                  if (count(self::$ActivityOverflow) === 0) {
                     self::$ActivityOverflow = null;
                  }
               }
               else {
                  self::$ActivityOverflow[$this] = $entry;
               }
            }
            $this->activity = ($this->activity & 0x7FFFFFFF) | ($value << 31);

            return;
         }
         self::$ActivityOverflow ??= new WeakMap;
         $entry = self::$ActivityOverflow[$this] ?? [];
         $entry[1] = $value;
         self::$ActivityOverflow[$this] = $entry;
         $this->activity &= 0x7FFFFFFF;
      }
   }
   // @ Stats
   #public int $reads;
   public int $writes;
   // Last `writes` value observed by `expire()` / `inspect()` (activity detection)
   protected int $expiredWrites;
   // @ Supervision
   /**
    * Wall second of this connection's next periodic check on the worker's
    * supervision sweep (see `watch()`); 0 while it has none there.
    */
   public private(set) int $due {
      get {
         if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
            return self::$DueOverflow[$this];
         }
         if (($this->closeFlags & (1 << 36)) === 0) {
            return 0;
         }
         $anchor = ($this->life >> 30) & 0x1FFFFFFFF;
         $raw = ($this->closeFlags >> 37) & 0x3FFFFFF;
         $delta = ($raw & 0x2000000) !== 0 ? ($raw | ~0x3FFFFFF) : $raw;

         return $anchor + $delta;
      }
      set (int $due) {
         if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
            $previous = self::$DueOverflow[$this];
         }
         else if (($this->closeFlags & (1 << 36)) === 0) {
            $previous = 0;
         }
         else {
            $anchor = ($this->life >> 30) & 0x1FFFFFFFF;
            $raw = ($this->closeFlags >> 37) & 0x3FFFFFF;
            $previous = $anchor + (($raw & 0x2000000) !== 0 ? ($raw | ~0x3FFFFFF) : $raw);
         }
         // ? Lazy-forward timer wheel: forward `$due` slides stay in their
         //   current earlier bucket (re-placed when that bucket pops) instead
         //   of moving buckets on every active sweep tick; zeroing `$due`
         //   after `Connections::release()` skips `place()` when `$bucket === 0`.
         if ($due === 0) {
            $bucket = ($this->closeFlags >> 3) & 0x1FFFFFFFF;
            $this->closeFlags &= 0x0FFFFFFFFF;
            if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
               unset(self::$DueOverflow[$this]);
               if (count(self::$DueOverflow) === 0) {
                  self::$DueOverflow = null;
               }
            }
            if ($previous !== 0 && $bucket !== 0) {
               self::place($this, 0);
            }

            return;
         }
         if (
            $due !== $previous
            && ($due <= 0 || $previous <= 0 || $due < $previous)
         ) {
            self::place($this, $due);
         }
         $startedInline = self::$ActivityOverflow === null
            || isSet(self::$ActivityOverflow[$this][2]) === false;
         $anchor = ($this->life >> 30) & 0x1FFFFFFFF;
         $delta = $due - $anchor;
         if (
            $startedInline
            && $delta >= -33_554_432
            && $delta <= 33_554_431
         ) {
            if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
               unset(self::$DueOverflow[$this]);
               if (count(self::$DueOverflow) === 0) {
                  self::$DueOverflow = null;
               }
            }
            $this->closeFlags = ($this->closeFlags & 0x0FFFFFFFFF)
               | (1 << 36)
               | (($delta & 0x3FFFFFF) << 37);
         }
         else {
            $this->closeFlags &= 0x0FFFFFFFFF;
            self::$DueOverflow ??= new WeakMap;
            self::$DueOverflow[$this] = $due;
         }
      }
   }
   // Current bucket wall second in `Connections::$Buckets` (0 when unbucketed)
   /** @phpstan-ignore property.unused (read/written via Closure::bind from Connections::bucket() and tests) */
   private int $bucket {
      get => ($this->closeFlags >> 3) & 0x1FFFFFFFF;
      set (int $value) {
         $this->closeFlags = ($this->closeFlags & ~(0x1FFFFFFFF << 3)) | (($value & 0x1FFFFFFFF) << 3);
      }
   }
   // Seconds between two periodic checks on the sweep
   /** @phpstan-ignore property.unused (read/written via Reflection in tests; hot paths use $this->life bits 0..29) */
   private int $cadence {
      get => $this->life & 0x3FFFFFFF;
      set (int $value) {
         $this->life = ($this->life & ~0x3FFFFFFF) | ($value & 0x3FFFFFFF);
      }
   }
   // The check a protocol installed in place of the idle expiration
   /** @phpstan-ignore property.unused (read/written via Reflection in tests; hot paths use self::$Watchers) */
   private null|Closure $Watcher {
      get => self::$Watchers !== null ? (self::$Watchers[$this] ?? null) : null;
      set (null|Closure $Watcher) {
         if ($Watcher === null) {
            if (self::$Watchers !== null) {
               unset(self::$Watchers[$this]);
            }

            return;
         }
         self::$Watchers ??= new WeakMap;
         self::$Watchers[$this] = $Watcher;
      }
   }
   // Unacknowledged kernel `SO_SNDBUF` byte threshold (4 KiB) above which a
   // closing socket aborts with `SO_LINGER {1, 0}` (`RST`) instead of leaving a
   // `FIN_WAIT_1`/`LAST_ACK`/`CLOSING` cgroup socket-buffer orphan (H-HSC-32).
   private const int ORPHAN_THRESHOLD = 4_096;
   // Deadline (seconds) for an incomplete TLS record (or data-less TLS record
   // such as a TLS 1.3 key update) on a protocol connection with no active
   // decoder — matches `Decoder_::HEADER_READ_TIMEOUT` (`TCP-115`).
   private const int TORN_READ_TIMEOUT = 5;
   // Packed close/TLS teardown flags, supervision bucket, and due delta
   // (bits 0..62, non-negative):
   //   bit 0 (1):    $resetOnClose
   //   bit 1 (2):    $gracefulOnClose
   //   bit 2 (4):    $detached
   //   bits 3..35:   $bucket (33-bit unsigned wall second, year 2242)
   //   bit 36:       dueNonZero flag
   //   bits 37..62:  $due - $started (26-bit signed delta, ±1.06 years)
   private int $closeFlags = 0;
   /** @phpstan-ignore property.unused (read/written via Reflection and Closure::bind in tests) */
   private bool $resetOnClose {
      get => ($this->closeFlags & 1) !== 0;
      set (bool $value) {
         $this->closeFlags = $value ? ($this->closeFlags | 1) : ($this->closeFlags & ~1);
      }
   }
   /** @phpstan-ignore property.unused (read/written via Reflection and Closure::bind in tests) */
   private bool $gracefulOnClose {
      get => ($this->closeFlags & 2) !== 0;
      set (bool $value) {
         $this->closeFlags = $value ? ($this->closeFlags | 2) : ($this->closeFlags & ~2);
      }
   }
   /** @phpstan-ignore property.unused (read/written via Reflection and Closure::bind in tests) */
   private bool $detached {
      get => ($this->closeFlags & 4) !== 0;
      set (bool $value) {
         $this->closeFlags = $value ? ($this->closeFlags | 4) : ($this->closeFlags & ~4);
      }
   }
   /**
    * Lossless overflow storage for out-of-range `$expiration` (key `0`, `< 0`
    * or `> 0x7FFFFFFF`), `$used` (key `1`, `< 0` or `> 0xFFFFFFFF`), and
    * `$started` (key `2`, `< 0` or `> 0x1FFFFFFFF`) values. Stays `null` on
    * 100% of production connections and returns to `null` when emptied.
    *
    * @var null|WeakMap<self, array{0?: int, 1?: int, 2?: int}>
    */
   private static null|WeakMap $ActivityOverflow = null;
   /**
    * Lossless overflow storage for `$due` values that cannot be encoded as a
    * 26-bit signed delta from inline `$started` (`$started` overflowed in
    * `$ActivityOverflow[2]`, or `abs($due - $started) > 33_554_431`). Stays
    * `null` on 100% of normal supervision lifecycles — including bucket pops —
    * and returns to `null` when emptied.
    *
    * @var null|WeakMap<self, int>
    */
   private static null|WeakMap $DueOverflow = null;
   /**
    * Lazily allocated legacy `Timer` id boxes for connections that use the
    * non-sweep `Timer::add` path or explicit `$Connection->timers` mutation
    * (0 backed slots on `Connection`, 0 allocations on `Poll`/`Select` workers).
    *
    * @var null|WeakMap<self, stdClass>
    */
   private static null|WeakMap $Timers = null;
   /**
    * Lazily allocated TLS handshake deadline timer ids (0 backed slots on
    * `Connection`, 0 allocations on plaintext connections).
    *
    * @var null|WeakMap<self, int>
    */
   private static null|WeakMap $HandshakeTimers = null;
   /**
    * Lazily allocated custom supervision closures (e.g. WebSocket ping/pong;
    * 0 backed slots on `Connection`, 0 allocations on default idle supervision).
    *
    * @var null|WeakMap<self, Closure>
    */
   private static null|WeakMap $Watchers = null;
   /**
    * Pre-TLS borrowed `Socket` handles imported before `stream_socket_enable_crypto()`
    * so `gauge()` / `examine()` can inspect `SO_MEMINFO['wmem_queued']` on active
    * TLS/HTTP2 connections without detaching crypto (`WeakMap<self, array{0: Socket, 1: resource}>`:
    * 0 properties on `Connection`, structurally immune to `spl_object_id()` reuse
    * and partial-construction leaks; unset before `fclose()` in `close()`, `__destruct()`,
    * and `wipe()`; H-HSC-37).
    *
    * @var null|WeakMap<self, array{0: Socket, 1: resource}>
    */
   private static null|WeakMap $RawSockets = null;
   private static null|bool $canImport = null;
   private static null|bool $canGauge = null;
   private static null|bool $canLinger = null;
   // Cached private bridges (no public or protected API/property widening).
   /** @var null|Closure(): void */
   private static null|Closure $Evaluate = null;
   /** @var null|Closure(self, int): void */
   private static null|Closure $Place = null;
   /** @var null|Closure(self): void */
   private static null|Closure $StampStart = null;
   /** @var null|Closure(self, int, bool): int */
   private static null|Closure $InspectPackage = null;
   /** @var null|Closure(self, int, int, int): int */
   private static null|Closure $ReclaimProbe = null;
   /** @var null|Closure(self, int, int): int */
   private static null|Closure $LingerProbe = null;
   /** @var null|Closure(self, array{0:int, 1:int, 2:int, 3:int, 4?:int}, int, int, int, int, bool): int */
   private static null|Closure $DrainProbe = null;
   /** @var null|Closure(self, int, int, int): int */
   private static null|Closure $StallProbe = null;
   /** @var null|Closure(self): bool */
   private static null|Closure $Abortable = null;
   /** @var null|Closure(): void */
   private static null|Closure $Wipe = null;
   /** @var null|Closure(): array<int,int> */
   private static null|Closure $Harvest = null;
   /** @var null|Closure(self): void */
   private static null|Closure $Truncate = null;
   /** @var null|Closure(self): void */
   private static null|Closure $MarkUnbuffered = null;


   /**
    * @param resource $Socket
    * @param int $listener Index of the listening endpoint that accepted this connection (`0` = primary).
    * @param null|bool $secure Whether this connection starts with a TLS handshake; `null` falls back to `isSet(Server::$context['ssl'])`.
    */
   public function __construct (
      &$Socket,
      string $IP,
      int $port,
      int $listener = 0,
      null|bool $secure = null
   )
   {
      $this->Socket = $Socket;
      $this->ip = $IP;
      $this->port = $port;

      // * Config / State
      // ! Seeded from the server knob; a subclass may still overwrite it
      //   before guard() arms the timer on the TLS path
      $expiration = Server::$connectionIdleTimeout;
      $now = time();
      if ($expiration >= 0 && $expiration <= 0x7FFFFFFF && $now <= 0xFFFFFFFF) {
         $this->activity = $expiration | ($now << 31);
      }
      else {
         $this->expiration = $expiration;
         $this->used = $now;
      }

      // * Metadata
      $this->id = (int) $Socket;
      $this->listener = $listener;
      $this->encrypted = false;
      $this->handshaking = $secure ?? isSet(Server::$context['ssl']);
      $this->status = $this->handshaking
         ? Connections::STATUS_CONNECTING
         : Connections::STATUS_ESTABLISHED;
      // @ State
      if ($now <= 0x1FFFFFFFF) {
         $this->life = $now << 30;
      }
      else {
         $this->started = $now;
      }
      // @ Stats
      #$this->reads = 0;
      $this->writes = 0;
      $this->expiredWrites = 0;

      parent::__construct($this);

      if ($this->handshaking) {
         // ! Defense in depth: Connections::connect() already makes accepted
         //   sockets nonblocking. Preserve the invariant for any other caller
         //   before the first readiness-driven crypto step.
         stream_set_blocking($this->Socket, false);
         $this->arm();
         // ! Import a borrowed `Socket` handle ONLY AFTER `$this->arm()` succeeds
         //   so a partial-construction throw can never leave a dangling handle, and
         //   bind it to this `Connection` + exact stream resource in a `WeakMap` so
         //   `gauge()` can read `SO_MEMINFO['wmem_queued']` on active TLS/HTTP2
         //   connections without detaching crypto or risking `spl_object_id()` reuse (H-HSC-37).
         self::$canImport ??= function_exists('socket_import_stream');
         if (self::$canImport) {
            try {
               $Raw = @socket_import_stream($this->Socket);
               if ($Raw !== false) {
                  self::$RawSockets ??= new WeakMap;
                  self::$RawSockets[$this] = [$Raw, $this->Socket];
               }
            }
            catch (Throwable) {}
         }
      }
      else {
         $this->guard();
      }
   }

   /** Arm the absolute monotonic TLS-handshake deadline. */
   private function arm (): void
   {
      $timeoutNS = (int) (max(0.001, Server::$handshakeTimeout) * 1_000_000_000);
      $deadlineNS = (int) hrtime(true) + $timeoutNS;

      $this->handshakeTimer = Server::$Event->defer(
         $deadlineNS,
         function (): void {
            if (
               $this->handshaking
               && $this->status <= Connections::STATUS_ESTABLISHED
            ) {
               Connections::$errors['connection']++;
               $this->close();
            }
         }
      );
   }

   /** Install idle expiration only after transport establishment. */
   private function guard (): void
   {
      // ! Idle expiration is gated by its own config, NOT by the stats
      //   flag: reaping idle connections is a resource-protection concern
      //   and must work with stats collection disabled (the default).
      $expiration = self::$ActivityOverflow === null
         ? ($this->activity & 0x7FFFFFFF)
         : $this->expiration;
      if ($expiration > 0) {
         // ? One timer owner per worker: on a loop with recurring timers
         //   the expiration rides the worker's supervision sweep, and the
         //   static Timer holds no task for this connection
         if ($this->watch($expiration)) {
            return;
         }

         $timer = Timer::add(
            interval: $expiration,
            handler: [$this, 'expire'],
            args: [$expiration]
         );

         // @ Set Connection timeout expiration
         if ($timer) {
            $this->timers[] = $timer;
         }

         /*
         // @ Set Connection limit
         $this->timers[] = Timer::add(
            interval: 5,
            handler: [$this, 'limit'],
            args: [1000]
         );
         */
      }
   }

   public function handshake (): bool|int
   {
      if ($this->handshaking === false) {
         return true;
      }

      try {
         $negotiation = @stream_socket_enable_crypto(
            $this->Socket,
            true,
            STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
         );
      }
      catch (Throwable) {
         $negotiation = false;
      }

      // @ Check negotiation
      if ($negotiation === false) {
         $this->close();
         return false;
      }
      else if ($negotiation === 0) {
         return 0;
      }
      else {
         if (
            isSet(Connections::$Connections[$this->id])
            && Connections::$pendingHandshakes > 0
         ) {
            Connections::$pendingHandshakes--;
         }

         $this->handshaking = false;
         $this->encrypted = true;
         $this->status = Connections::STATUS_ESTABLISHED;
         // @ Reset connection age upon TLS handshake completion so a slow
         //   handshake cannot be evicted immediately by Tier 2(c) before the
         //   peer's first application request arrives (H-HSC-16).
         $now = time();
         if (
            self::$ActivityOverflow === null
            && self::$DueOverflow === null
            && ($this->closeFlags & (1 << 36)) === 0
            && $now <= 0x1FFFFFFFF
         ) {
            $this->life = ($this->life & 0x3FFFFFFF) | ($now << 30);
            if ($now <= 0xFFFFFFFF) {
               $this->activity = ($this->activity & 0x7FFFFFFF) | ($now << 31);
            }
            else {
               $this->used = $now;
            }
         }
         else {
            $this->started = $now;
            $this->used = $now;
         }
         self::$StampStart ??= Closure::bind(
            static function (Packages $Connection): void {
               $Connection->startedNS = (int) hrtime(true);
            },
            null,
            Packages::class
         );
         (self::$StampStart)($this);

         if (self::$HandshakeTimers !== null && isSet(self::$HandshakeTimers[$this])) {
            $timer = self::$HandshakeTimers[$this];
            unset(self::$HandshakeTimers[$this]);
            if ($timer > 0) {
               Server::$Event->cancel($timer);
            }
         }

         // @ ALPN: hand the connection to the negotiated application
         //   protocol's installer (e.g. 'h2' → HTTP/2 decoder). Registered
         //   by nodes via `Server::$ListenerProtocols` (per listener) or
         //   `Server::$Protocols` (server-wide); TLS-only cost.
         $Protocols = Server::$ListenerProtocols[$this->listener] ?? Server::$Protocols;
         if ($Protocols !== []) {
            $meta = stream_get_meta_data($this->Socket);
            $protocol = $meta['crypto']['alpn_protocol'] ?? '';

            if ($protocol !== '' && isSet($Protocols[$protocol])) {
               ($Protocols[$protocol])($this);
            }
         }

         $this->guard();
      }

      return true;
   }

   public function check (): bool
   {
      // @ Check blacklist
      // Blocked IP
      if ( isSet(Connections::$blacklist[$this->ip]) ) {
         // TODO add timer to unblock
         return false;
      }

      return true;
   }
   /**
    * Run a periodic check for this connection on the worker's supervision
    * sweep: every `$interval` whole seconds, the first one between
    * `$interval - 1` and `$interval + 1` seconds from now (the due second is
    * counted on the wall clock), in place of the check in force. Without
    * `$Check` it is the idle expiration (`expire()`); a protocol with a
    * liveness rule of its own — a WebSocket session's ping/pong supervisor —
    * passes it. A non-positive `$interval` stops the periodic check.
    *
    * The sweep runs once a second on the worker's event loop (see
    * `Connections::sweep()`), so a check lands between `$interval` and
    * `$interval + 1` seconds after the previous one.
    *
    * @param int $interval Whole seconds between two checks.
    * @param null|Closure():void $Check The check to run; null for the idle expiration.
    *
    * @return bool False when a check was asked for and the worker's loop
    *              offers no recurring timers: nothing was installed, and the
    *              caller keeps the static `Timer`. Stopping the check, or
    *              asking for one on a closed connection, answers true on
    *              any loop.
    */
   public function watch (int $interval, null|Closure $Check = null): bool
   {
      // ? Stopped — also what a closed connection gets
      if ($interval <= 0 || $this->status > Connections::STATUS_ESTABLISHED) {
         $this->closeFlags &= 0x0FFFFFFFFF;
         if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
            unset(self::$DueOverflow[$this]);
            if (count(self::$DueOverflow) === 0) {
               self::$DueOverflow = null;
            }
         }
         Connections::release($this);
         if (self::$Watchers !== null) {
            unset(self::$Watchers[$this]);
         }

         return true;
      }

      // ?: No sweep on this worker's loop
      if (Connections::supervise($this) === false) {
         return false;
      }

      // ? An interval beyond what a loop can schedule never comes due
      if ($interval > Select::HORIZON) {
         $this->closeFlags &= 0x0FFFFFFFFF;
         if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
            unset(self::$DueOverflow[$this]);
            if (count(self::$DueOverflow) === 0) {
               self::$DueOverflow = null;
            }
         }
         Connections::release($this);
         if (self::$Watchers !== null) {
            unset(self::$Watchers[$this]);
         }

         return true;
      }

      $this->life = ($this->life & ~0x3FFFFFFF) | ($interval & 0x3FFFFFFF);
      if ($Check === null) {
         if (self::$Watchers !== null) {
            unset(self::$Watchers[$this]);
         }
      }
      else {
         self::$Watchers ??= new WeakMap;
         self::$Watchers[$this] = $Check;
      }
      $this->due = time() + $interval;

      // :
      return true;
   }
   /**
    * Update this connection's slot in `Connections::$Buckets` via private scope.
    */
   private static function place (self $Connection, int $due): void
   {
      self::$Place ??= Closure::bind(
         static function (Connection $Connection, int $due): void {
            Connections::place($Connection, $due);
         },
         null,
         Connections::class
      );

      (self::$Place)($Connection, $due);
   }
   /**
    * Sync inbound read progress (`READ_PROGRESS_QUANTUM`) and check any
    * protocol-armed HTTP/1.1 header-read deadline via private `Packages` scope
    * (keeps `Connection`'s protected property surface unchanged for subclasses).
    *
    * Closure returns:
    *   `0` — no renewal and no header deadline expiry
    *   `1` — `>= READ_PROGRESS_QUANTUM` inbound progress eligible to renew idle `$used`
    *   `2` — protocol-armed header-read deadline reached
    *
    * @return Closure(self, int, bool): int
    */
   private static function scan (): Closure
   {
      $tornTimeout = self::TORN_READ_TIMEOUT;

      return self::$InspectPackage ??= Closure::bind(
         static function (Connection $Connection, int $now, bool $defaultIdle) use ($tornTimeout): int {
            $renewed = 0;
            $readCount = $Connection->readCounts & 0xFFFFFFFF;
            $expiredReads = ($Connection->readCounts >> 32) & 0xFFFFFFFF;
            $carryDeadline = $Connection->Transfer !== null ? $Connection->Transfer->carryDeadline : 0;

            if ($Connection->readBytes - $Connection->expiredReadBytes >= Packages::READ_PROGRESS_QUANTUM) {
               $Connection->expiredReadBytes = $Connection->readBytes;
               $Connection->readCounts = $readCount | ($readCount << 32);
               $Connection->readAt = $now;
               $Connection->readAtNS = (int) hrtime(true);

               if (
                  $defaultIdle
                  && $carryDeadline === 0
                  && $Connection->lingering === 0
                  && ($Connection->flags & 512) === 0
                  && $Connection->rejected === false
                  && (
                     $Connection->Decoder === null
                     || ($Connection->Decoder === $Connection->ReclaimableDecoder && ($Connection->flags & 1) === 0)
                  )
               ) {
                  $renewed = 1;
               }
            }
            else if ($Connection->Decoder === null && $expiredReads !== $readCount) {
               $Connection->readCounts = $readCount | ($readCount << 32);
               $Connection->readAt = $now;
               $Connection->readAtNS = (int) hrtime(true);
            }

            if (
               $Connection->Decoder === null
               && $Connection->lingering === 0
               && ($Connection->flags & 512) === 0
            ) {
               if ($carryDeadline !== 0 && $now >= $carryDeadline) {
                  return 2;
               }
               if (
                  $Connection->encrypted
                  && $Connection->expired
                  && Packages::$Torn !== null
                  && (Server::$Decoder !== null || Server::$Decoders !== [])
               ) {
                  $tornAt = Packages::$Torn[$Connection] ?? 0;
                  if ($tornAt > 0 && ($now - $tornAt) >= $tornTimeout) {
                     return 2;
                  }
               }
            }

            return $renewed;
         },
         null,
         Packages::class
      );
   }

   /**
    * Run this connection's periodic check when it is due, sync read/write
    * activity between ticks, poll body-decoder deadlines, and enforce any
    * protocol-armed header-read deadline — called once a second by
    * `Connections::sweep()`.
    *
    * @param int $now The current wall second.
    */
   public function inspect (int $now): void
   {
      // ? Already closing/closed — nothing left to inspect.
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return;
      }

      $Watcher = self::$Watchers !== null ? (self::$Watchers[$this] ?? null) : null;
      $cadence = $this->life & 0x3FFFFFFF;

      // @ Sync read activity (`>= READ_PROGRESS_QUANTUM`) and check any
      //   protocol-armed HTTP/1.1 header-read deadline.
      $signal = (self::scan())($this, $now, $Watcher === null);

      // ? Poll stateful body-decoder expiration on silent peers (chunked
      //   body/trailer and Content-Length/multipart body deadlines when the
      //   peer stops sending bytes). Decoders that emit their own rejection
      //   (e.g. HTTP 408 via `reject()`) linger/drain cleanly; legacy decoders
      //   that return true without rejecting fall back to `$this->close()`.
      if ($this->Decoder !== null) {
         $expire = [$this->Decoder, 'expire'];
         if (is_callable($expire) && $expire($this)) {
            if (
               $this->rejected === false
               && $this->lingering === 0
               && $this->closeAfterDrain === false
               && $this->status <= Connections::STATUS_ESTABLISHED
            ) {
               $this->close();
            }

            return;
         }
      }

      // ? Protocol-armed header-read deadline (HTTP/1.1 slow-header / CRLF
      //   drips): enforced even when `connectionIdleTimeout === 0`, while
      //   never firing on raw TCP, custom decoders, or draining/lingering closes.
      if ($signal === 2) {
         $this->close();

         return;
      }

      // @ TCP-91: renew idle `$used` (and slide `$due`) on `>= 4 KiB` inbound
      //   progress for raw TCP and active HTTP/1.1 body uploads, never on
      //   incomplete HTTP/1.1 headers (`carryDeadline !== 0`), discard decoders,
      //   or idle HTTP/2 connections.
      $due = $this->due;
      if ($signal === 1) {
         if (self::$ActivityOverflow === null && $now >= 0 && $now <= 0xFFFFFFFF) {
            $this->activity = ($this->activity & 0x7FFFFFFF) | ($now << 31);
         }
         else {
            $this->used = $now;
         }
         if ($due !== 0 && $cadence > 0) {
            $due = $now + $cadence;
            $this->due = $due;
         }
      }

      // ? Unsupervised connection (`connectionIdleTimeout === 0`): still sync
      //   write activity so Tier 3 reclaim and diagnostics observe fresh writes.
      if ($due === 0) {
         if ($Watcher === null && $this->expiredWrites !== $this->writes) {
            $this->expiredWrites = $this->writes;
            if (self::$ActivityOverflow === null && $now >= 0 && $now <= 0xFFFFFFFF) {
               $this->activity = ($this->activity & 0x7FFFFFFF) | ($now << 31);
            }
            else {
               $this->used = $now;
            }
         }

         return;
      }

      // @ Slide `$due` forward when protocol-level activity (e.g. HTTP/2 DATA
      //   quantum) refreshed `$this->used` between sweeps so idle expiry stays
      //   exact 1× (`TCP-92`) without premature reaping.
      if (
         $Watcher === null
         && $cadence > 0
         && $this->expiredWrites === $this->writes
      ) {
         $used = self::$ActivityOverflow === null
            ? (($this->activity >> 31) & 0xFFFFFFFF)
            : $this->used;
         if ($used + $cadence > $due) {
            $due = $used + $cadence;
            $this->due = $due;
         }
      }

      if ($now < $due) {
         // @ TCP-92: keep `$used` and `$due` in step with write activity
         //   between periodic checks so an idle keep-alive connection expires
         //   after 1× `connectionIdleTimeout` instead of 2×. Only runs for
         //   default idle supervision (`$Watcher === null`).
         if ($Watcher === null && $this->expiredWrites !== $this->writes) {
            $this->expiredWrites = $this->writes;
            if (self::$ActivityOverflow === null && $now >= 0 && $now <= 0xFFFFFFFF) {
               $this->activity = ($this->activity & 0x7FFFFFFF) | ($now << 31);
            }
            else {
               $this->used = $now;
            }
            $this->due = $now + $cadence;
         }

         return;
      }

      // ! Moved on before the check runs: a sweep entered again from inside
      //   the check does not run it twice
      $this->due = $now + $cadence;

      // @
      try {
         if ($Watcher !== null) {
            $Watcher();
         }
         else {
            $this->expire($cadence);
         }
      }
      finally {
         // ! Re-armed from the clock once the check ran, as a timer would be:
         //   the sweep read `$now` once, and the wall second may have moved
         //   on since — earlier checks of the walk, or this one, took time.
         //   A check that stopped itself (closed, `watch(0)`) stays stopped.
         //   For default idle supervision, honor `$used + $cadence` when ahead
         //   of `$clock` so a spared socket never drifts to 2× `cadence`.
         if (
            ($this->closeFlags & (1 << 36)) !== 0
            || (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this]))
         ) {
            $clock = time();
            $currentCadence = $this->life & 0x3FFFFFFF;
            $hasWatcher = self::$Watchers !== null && isSet(self::$Watchers[$this]);
            if ($hasWatcher === false) {
               $used = self::$ActivityOverflow === null
                  ? (($this->activity >> 31) & 0xFFFFFFFF)
                  : $this->used;
               $next = $used + $currentCadence;
               $this->due = $next > $clock ? $next : $clock + $currentCadence;
            }
            else {
               $this->due = $clock + $currentCadence;
            }
         }
      }
   }

   public function expire (int $timeout): bool
   {
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }
      // ? Lingering sockets are bounded by `lingerTimer` -> `retire()`,
      //   `maxWriteWallTime`, and Tier 1a/1b `reclaim()` — never race `retire()`
      //   with an idle-timeout close when `connectionIdleTimeout <= 2` (H-HSC-32).
      if ($this->lingering > 0) {
         return false;
      }

      // ! Per-instance snapshot (was a per-method `static` shared by every
      //   Connection in the worker — one busy connection masked the
      //   idleness of all others).
      // @ Activity since the previous tick: a completed write, >= 4 KiB
      //   inbound upload progress (`READ_PROGRESS_QUANTUM`), or pending
      //   work still owned by this transport — a deferred exchange parked on
      //   the reactor writes nothing until it settles. Any of these renews the
      //   lease; none is permanent: once the owner detaches or progress stops,
      //   the following silent ticks reap it like any idle peer.
      $now = time();
      $defaultIdle = self::$Watchers === null || isSet(self::$Watchers[$this]) === false;
      $progressed = (self::scan())($this, $now, $defaultIdle) === 1;
      if ($this->expiredWrites !== $this->writes || $progressed || Ownership::check($this)) {
         $this->expiredWrites = $this->writes;
         $this->used = $now;
      }

      if (($now - $this->used) >= $timeout) {
         return $this->close();
      }

      return false;
   }
   public function limit (int $packages): bool
   {
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }

      static $writes = 0;

      if (($this->writes - $writes) >= $packages) {
         Connections::$blacklist[$this->ip] = true;
         return $this->close();
      }

      $writes = $this->writes;

      return false;
   }

   /**
    * Close the connection abortively (`SO_LINGER {1, 0}` → TCP `RST`) so
    * unacknowledged kernel `SO_SNDBUF` bytes are purged immediately instead of
    * pinned in a `FIN_WAIT_1`/`LAST_ACK`/`CLOSING` orphan (H-HSC-32).
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Packages) */
   private function sever (): true
   {
      if ($this->status <= Connections::STATUS_ESTABLISHED) {
         $this->closeFlags = ($this->closeFlags | 1) & ~2;
      }

      return $this->close();
   }
   /**
    * Close the connection gracefully (`FIN`) even when kernel `SO_SNDBUF` holds
    * unacknowledged bytes — used only for isolated unpressured slow-WAN linger
    * timeouts and non-event-loop fallback (H-HSC-32).
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Packages) */
   private function spare (): true
   {
      if ($this->status <= Connections::STATUS_ESTABLISHED) {
         $this->closeFlags = ($this->closeFlags | 2) & ~1;
      }

      return $this->close();
   }
   /**
    * Detach the TLS crypto wrapper on `$Socket` at most once (sends best-effort
    * `close_notify` and lets `socket_import_stream()` inspect/configure the fd).
    *
    * @param mixed $Socket
    */
   private function detach (mixed $Socket = null): void
   {
      $Stream = $Socket ?? $this->Socket;
      if ($this->encrypted && ($this->closeFlags & 4) === 0 && is_resource($Stream)) {
         $this->closeFlags |= 4;
         try {
            @stream_socket_enable_crypto($Stream, false);
         }
         catch (Throwable) {}
      }
   }
   /**
    * Query exact unacknowledged kernel `SO_SNDBUF` bytes (`SO_MEMINFO['wmem_queued']`)
    * on Linux; returns `-1` when unavailable (non-Linux or `ext-sockets` absent)
    * without detaching TLS first.
    *
    * @param mixed $Socket
    */
   private static function gauge (self $Connection, bool $detachTLS = false, mixed $Socket = null): int
   {
      $Stream = $Socket ?? $Connection->Socket;
      self::$canGauge ??= defined('SOL_SOCKET')
         && defined('SO_MEMINFO')
         && function_exists('socket_import_stream')
         && function_exists('socket_get_option');
      if (is_resource($Stream) === false || self::$canGauge === false) {
         return -1;
      }
      if ($detachTLS) {
         $Connection->detach($Stream);
      }
      if (self::$RawSockets !== null && isSet(self::$RawSockets[$Connection])) {
         $entry = self::$RawSockets[$Connection];
         if ($entry[1] === $Stream) {
            try {
               $info = @socket_get_option($entry[0], SOL_SOCKET, SO_MEMINFO);
               if (is_array($info) && isSet($info['wmem_queued'])) {
                  return (int) $info['wmem_queued'];
               }
            }
            catch (Throwable) {}
         }
      }
      try {
         $Raw = @socket_import_stream($Stream);
         if ($Raw === false) {
            return -1;
         }
         $info = @socket_get_option($Raw, SOL_SOCKET, SO_MEMINFO);
         unset($Raw);
         if (is_array($info) && isSet($info['wmem_queued'])) {
            return (int) $info['wmem_queued'];
         }
      }
      catch (Throwable) {}

      return -1;
   }
   /**
    * Close `$Connection` after its final application write: linger when owed
    * userspace bytes or `>= ORPHAN_THRESHOLD` unacknowledged kernel `SO_SNDBUF`
    * bytes remain, otherwise close immediately without arming a linger timer
    * (H-HSC-32).
    */
   private static function settle (self $Connection): void // @phpstan-ignore method.unused (invoked via Closure::bind from HTTP_Server_CLI and SSE)
   {
      if ($Connection->pendingBuffer !== '') {
         $Connection->finish();

         return;
      }
      if ((self::assess())($Connection) === false) {
         $Connection->close();

         return;
      }

      $queued = self::gauge($Connection, $Connection->encrypted);
      if ($queued >= self::ORPHAN_THRESHOLD) {
         $Connection->finish();

         return;
      }
      if ($queued >= 0) {
         $Connection->spare();

         return;
      }

      $Connection->close();
   }

   public function close (): true
   {
      // ! Capture orphan-risk state BEFORE `release()` clears `$largeWrite`,
      //   `$pendingBuffer`, and `$gathered` so `close()` can enforce the kernel
      //   `SO_SNDBUF` orphan guard uniformly across every close caller (H-HSC-32).
      $maybeQueued = $this->status <= Connections::STATUS_ESTABLISHED
         && ($this->closeFlags & 3) === 0
         && (self::assess())($this);
      $hadPending = $this->pendingBuffer !== '';

      // ! A direct backpressured upload may retain its caller-supplied handler
      //   reference between EVENT_WRITE callbacks. Every transport-close path
      //   drops that cursor immediately instead of waiting for cycle collection.
      try {
         $this->release();
      }
      catch (Throwable) {
         // Transport teardown must still reach the descriptor and CLOSED state.
      }

      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }

      // ! Commit the terminal transition before invoking any owner. A
      //   re-entrant close becomes a no-op and a re-entrant/late attach is
      //   notified immediately instead of entering the fresh owner storage.
      $this->status = Connections::STATUS_CLOSING;

      // ! Keep the accepted descriptor independently of extension callbacks;
      //   public package state can be mutated during teardown, but the socket
      //   selected for this terminal transition must still be closed.
      $Socket = $this->Socket;

      // ! Capture and clear protocol slots before ANY ownership callback.
      //   Re-entrant close cannot rediscover either teardown target, while the
      //   local references guarantee both original targets are still notified.
      $Decoder = $this->Decoder;
      if ($Decoder !== null) {
         $this->Decoder = null;
      }
      $Decoded = $this->decoded;
      $this->decoded = null;

      if (self::$HandshakeTimers !== null && isSet(self::$HandshakeTimers[$this])) {
         $timer = self::$HandshakeTimers[$this];
         unset(self::$HandshakeTimers[$this]);
         if ($timer > 0) {
            try {
               Server::$Event->cancel($timer);
            }
            catch (Throwable) {
               // A scheduler failure cannot suppress transport teardown.
            }
         }
      }

      // ! Cancel per-connection timers on the first close transition. The
      //   persistent expire() task holds [$this, 'expire'] in the static
      //   Timer::$tasks map — a GC root — so __destruct() (which also dels)
      //   can never run while the timer lives: without this, every closed
      //   connection is retained for the worker lifetime and its timer keeps
      //   firing. Safe re-entrancy: tick() checks the task status only after
      //   the callback returns, so a del from inside expire()->close() still
      //   suppresses the requeue.
      if (self::$Timers !== null && isSet(self::$Timers[$this])) {
         /** @var array<int> $timers */
         $timers = self::$Timers[$this]->timers ?? [];
         unset(self::$Timers[$this]);
         foreach ($timers as $id) {
            try {
               Timer::del($id);
            }
            catch (Throwable) {
               // Continue closing even if a timer backend rejects cancellation.
            }
         }
      }
      // ! The worker's sweep holds this connection — and its check may hold
      //   the protocol unit — until it is released: same retention, same
      //   remedy. Clearing `$due` before `Connections::release()` prevents
      //   zeroing `$bucket` from transiently spilling `$due` to `$DueOverflow`.
      $this->closeFlags &= 0x0FFFFFFFFF;
      if (self::$DueOverflow !== null && isSet(self::$DueOverflow[$this])) {
         unset(self::$DueOverflow[$this]);
         if (count(self::$DueOverflow) === 0) {
            self::$DueOverflow = null;
         }
      }
      Connections::release($this);
      if (self::$Watchers !== null) {
         unset(self::$Watchers[$this]);
      }

      // @ Protocol-independent pending work (for example, an HTTP deferred
      //   exchange waiting on a database socket) must terminate even though it
      //   is not the active connection decoder and will not be resumed by
      //   removing this client socket from the selector.
      try {
         Ownership::close($this);
      }
      catch (Throwable) {
         // Registry teardown is subordinate to closing the client descriptor.
      }

      // ? Never let a Disconnecting protocol (e.g. `Decoder_HTTP2::disconnect()`)
      //   emit unencrypted frames onto a TLS stream whose crypto layer was
      //   already detached (`linger()` / `reading()` EOF probe; H-HSC-32).
      if (($this->closeFlags & 4) !== 0) {
         self::$Truncate ??= Closure::bind(
            static function (Packages $Package): void {
               $Package->flags |= 128;
            },
            null,
            Packages::class
         );
         (self::$Truncate)($this);
      }

      // @ Stateful decoder cleanup: an incomplete protocol body owns resources
      //   independently from the decoded request/session. Abort it first on
      //   every transport close path, including abrupt peer EOF.
      if ($Decoder instanceof Disconnecting) {
         try {
            $Decoder->disconnect();
         }
         catch (Throwable) {
            // A protocol cleanup failure cannot strand the closing socket.
         }
      }

      // @ Protocol-unit cleanup: a decoded session (e.g. a WebSocket Session)
      //   runs its teardown exactly once on any close path.
      if ($Decoded instanceof Disconnecting) {
         try {
            $Decoded->disconnect();
         }
         catch (Throwable) {
            // Continue to selector removal and fclose after extension failure.
         }
      }

      // @ Receive-carry hygiene: a closing connection never revisits its
      //   bytes — do not pin a retained fragment until object destruction.
      $this->carry = '';
      $this->carried = false;

      // @ Request-data hygiene: drop the decoded template, its key, and any
      //   lazily materialized raw-handler callback alias (`[&$this->input]`)
      //   immediately on close so refcounting reclaims all of them at once.
      $this->Template = null;
      $this->known = '';
      $this->callbacks = [];
      $this->input = '';

      /*
      if ( isSet(Server::$context['ssl'] ) {
         try {
            stream_set_blocking($Socket, true);
            stream_socket_enable_crypto($Socket, false);
            stream_set_blocking($Socket, false);
         }
         catch (\Throwable) {}
      }
      */

      $this->writeRegistered = false;

      try {
         Server::$Event->del($Socket, Server::$Event::EVENT_READ);
      }
      catch (Throwable) {
         // The write lane and descriptor still require independent cleanup.
      }
      try {
         Server::$Event->del($Socket, Server::$Event::EVENT_WRITE);
      }
      catch (Throwable) {
         // Descriptor closure remains the authoritative teardown boundary.
      }

      $reset = ($this->closeFlags & 1) !== 0;
      $graceful = ($this->closeFlags & 2) !== 0;
      $this->closeFlags &= ~3;
      $clearedRaw = false;
      if (is_resource($Socket)) {
         // ? Centralized orphan guard (H-HSC-32): any unspared close of a socket
         //   that pushed `>= 4 KiB` or owed deferred/gathered output inspects
         //   kernel `SO_MEMINFO['wmem_queued']` (on Linux) and arms `SO_LINGER {1, 0}`
         //   (`RST`) if `>= 4 KiB` remain unacknowledged, while closing already-
         //   drained sockets gracefully (`FIN`). When `SO_MEMINFO` is absent
         //   (non-Linux / no `ext-sockets`), fall back to `$hadPending` so
         //   routine drained/half-closed closes are never truncated by `RST`.
         if ($reset === false && $graceful === false && $maybeQueued) {
            $queued = self::gauge($this, $this->encrypted, $Socket);
            $reset = $queued >= 0
               ? ($queued >= self::ORPHAN_THRESHOLD)
               : $hadPending;
         }

         if ($reset) {
            self::$canLinger ??= function_exists('socket_import_stream')
               && function_exists('socket_set_option')
               && defined('SOL_SOCKET')
               && defined('SO_LINGER');
         }
         if ($reset && self::$canLinger) {
            try {
               // ? Active TLS streams reject `socket_import_stream()` until the
               //   crypto wrapper is detached (`stream_socket_enable_crypto(false)`),
               //   unless a pre-TLS borrowed handle is held in `$RawSockets`.
               $this->detach($Socket);
               $entry = (self::$RawSockets !== null && isSet(self::$RawSockets[$this]))
                  ? self::$RawSockets[$this]
                  : null;
               if (self::$RawSockets !== null) {
                  unset(self::$RawSockets[$this]);
                  $clearedRaw = true;
               }
               $Raw = ($entry !== null && $entry[1] === $Socket)
                  ? $entry[0]
                  : @socket_import_stream($Socket);
               unset($entry);
               if ($Raw !== false) {
                  @socket_set_option($Raw, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
                  unset($Raw);
               }
            }
            catch (Throwable) {
               // Best-effort abortive reset; fclose() still tears down the descriptor.
            }
         }
      }
      if ($clearedRaw === false && self::$RawSockets !== null) {
         unset(self::$RawSockets[$this]);
      }

      try {
         @fclose($Socket);
      }
      catch (Throwable) {
         // ...
      }

      $this->status = Connections::STATUS_CLOSED;

      // @ Destroy itself + release its per-IP slot (audit F-2). The decrement
      //   is gated on membership so it stays balanced: a connection shed by the
      //   per-IP ceiling (closed before it was ever established) is not counted
      //   and therefore not decremented.
      if ( isSet(Connections::$Connections[$this->id]) ) {
         unset(Connections::$Connections[$this->id]);
         Connections::$closed++;
         self::$Evaluate ??= Closure::bind(
            static function (): void {
               Connections::evaluate();
            },
            null,
            Connections::class
         );
         (self::$Evaluate)();

         if ($this->handshaking && Connections::$pendingHandshakes > 0) {
            Connections::$pendingHandshakes--;
         }

         if ( isSet(Connections::$ipConnections[$this->ip]) ) {
            if ( --Connections::$ipConnections[$this->ip] <= 0 ) {
               unset(Connections::$ipConnections[$this->ip]);
            }
         }
      }

      return true;
   }

   /**
    * Return the cached `Packages`-scoped reclaim classifier closure so
    * `Connections::select()` invokes it directly (one frame per candidate)
    * without importing its later sibling `Packages`.
    *
    * Closure returns:
    *   `0`   — spare
    *   `< 0` — Tier 2 (stalled), anchor = `-$score - 1`
    *   `> 0` — Tier 3 (idle keep-alive), anchor = `$score - 1`
    *
    * @return Closure(self, int, int, int): int
    */
   private static function probe (): Closure // @phpstan-ignore method.unused (fetched once via Closure::bind from Connections)
   {
      return self::$ReclaimProbe ??= Closure::bind(
         static function (Connection $Candidate, int $now, int $nowNS, int $minAge): int {
            $Transfer = $Candidate->Transfer;
            $noOutboundTransfer = $Transfer === null
               || (
                  $Transfer->uploading === []
                  && $Transfer->pendingResponses === []
                  && $Transfer->stagedUploading === []
                  && $Transfer->directUploadRemaining === 0
               );
            $noTransfer = $noOutboundTransfer
               && ($Transfer === null || $Transfer->downloading === []);

            // ? Tier 2(a): stateless incomplete HTTP head (slow-headers / CRLF drip)
            if (
               $Candidate->Decoder === null
               && $Transfer !== null
               && $Transfer->carryStarted > 0
               && ($now - $Transfer->carryStarted) >= $minAge
            ) {
               return -1 - $Transfer->carryStarted;
            }
            // ! The same head over TLS, while its record has not ended: `$Torn`
            //   has its `carryStarted`, for (c) and Tier 3 below, which would take
            //   the connection for a silent or an idle one. Raw TCP has no head
            //   to wait for
            $tornAt = $Candidate->encrypted
               && $Candidate->expired
               && Packages::$Torn !== null
               && (Server::$Decoder !== null || Server::$Decoders !== [])
                  ? (Packages::$Torn[$Candidate] ?? 0)
                  : 0;
            // ? Tier 2(b): persistently stalled outbound write (slow-read),
            //   anchored on `$pendingSince` (refreshed only per WRITE_PROGRESS_QUANTUM
            //   so active multi-second downloads are spared while 1 B/s trickles evict).
            //   Monotonic `$pendingSinceNS` prevents wall-second quantization from
            //   cutting the grace window short at ~1.01 s.
            if ($Candidate->pendingBuffer !== '' && $Transfer !== null && $Transfer->pendingSince > 0) {
               $age = $now - $Transfer->pendingSince;
               if (
                  $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Transfer->pendingSinceNS === 0
                        || ($nowNS - $Transfer->pendingSinceNS) >= $minAge * 1_000_000_000
                     )
                  )
               ) {
                  return -1 - $Transfer->pendingSince;
               }
            }
            // ? Tier 2(c): stateless silent socket that never received an answer
            //   and holds no active/queued outbound transfers or recent reads;
            //   monotonic `$startedNS` guards against integer `time()` rollover
            //   prematurely evicting fresh sockets at ~1.1 s (H-HSC-16).
            if (
               $Candidate->Decoder === null
               && $Candidate->writes === 0
               && $Candidate->pendingBuffer === ''
               && $noTransfer
               && $Candidate->writeRegistered === false
               && (($Candidate->readCounts >> 32) & 0xFFFFFFFF) === ($Candidate->readCounts & 0xFFFFFFFF)
            ) {
               $started = $Candidate->started;
               $anchor = $tornAt > 0 ? $tornAt : max(0, $started, $Candidate->readAt);
               $age = $now - $anchor;
               if (
                  $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Candidate->startedNS === 0
                        || $anchor !== $started
                        || ($nowNS - $Candidate->startedNS) >= $minAge * 1_000_000_000
                     )
                  )
               ) {
                  return -1 - $anchor;
               }
            }
            // ? Tier 2(d) / Tier 3 stateful decoder reclamation (exact object
            //   identity `$ReclaimableDecoder`, strictly outbound-idle so active
            //   draining HTTP/2 or pipelined HTTP/1.1 downloads are never evicted):
            //   - `$reclaimIdle === true`: settled, answered idle HTTP/2 keep-alive
            //     (`opened === 0`) → Tier 3 (`+$readAt + 1`, never preempts Tier 2).
            //   - `$reclaimIdle === false`: stalled HTTP/1.1 body/trailer, unsettled
            //     or zero-stream HTTP/2, or stalled incomplete HTTP/2 body → Tier 2(d)
            //     (`-1 - $readAt`) when inbound progress stays below `READ_PROGRESS_QUANTUM`.
            if (
               $Candidate->Decoder !== null
               && $Candidate->Decoder === $Candidate->ReclaimableDecoder
               && $Candidate->pendingBuffer === ''
               && $noOutboundTransfer
               && $Candidate->writeRegistered === false
            ) {
               // ? Idle HTTP/2 over TLS whose next record has begun arriving:
               //   spare for `$minAge` from `$tornAt`, then classify as Tier 2
               //   stalled — matching HTTP/1.1 Tier 3 below (`TCP-116`).
               if (($Candidate->flags & 1) !== 0 && $tornAt > 0) {
                  return ($now - $tornAt) >= $minAge ? -1 - $tornAt : 0;
               }

               $readAt = $Candidate->readAt > 0 ? $Candidate->readAt : max(0, $Candidate->started);
               $age = $now - $readAt;
               $aged = $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Candidate->readAtNS === 0
                        || $Candidate->readAt <= 0
                        || ($nowNS - $Candidate->readAtNS) >= $minAge * 1_000_000_000
                     )
                  );
               if ($aged) {
                  if (($Candidate->flags & 1) !== 0) {
                     return $readAt + 1;
                  }
                  if (($Candidate->readBytes - $Candidate->expiredReadBytes) < Packages::READ_PROGRESS_QUANTUM) {
                     return -1 - $readAt;
                  }
               }
            }
            // ? Tier 3: idle answered stateless keep-alive with no active or
            //   queued transfers and no unobserved writes since last sweep.
            if (
               $Candidate->Decoder === null
               && $Candidate->writes > 0
               && isSet($Candidate->expiredWrites)
               && $Candidate->expiredWrites === $Candidate->writes
               && $Candidate->carry === ''
               && $Candidate->pendingBuffer === ''
               && $noTransfer
               && $Candidate->writeRegistered === false
            ) {
               // ? Not idle: a head that has begun to arrive inside a TLS record
               //   is spared as (a) spares a plain one, and stalled when it is not
               if ($tornAt > 0) {
                  return ($now - $tornAt) >= $minAge ? -1 - $tornAt : 0;
               }

               $used = $Candidate->used;
               if (($now - $used) >= $minAge) {
                  return $used + 1;
               }
            }

            // :
            return 0;
         },
         null,
         Packages::class
      );
   }

   /**
    * Build the private lingering-reclaim classifier for `Connections::select()`
    * (H-HSC-32): returns `0` for a fresh large-write linger still inside
    * `$graceNS` nanoseconds, `1` for a small-write linger, and `2` for an aged
    * large-write linger eligible for reclamation.
    *
    * @return Closure(self, int, int): int
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Connections) */
   private static function classify (): Closure
   {
      return self::$LingerProbe ??= Closure::bind(
         static function (Packages $Candidate, int $nowNS, int $graceNS): int {
            if (($Candidate->flags & 4) === 0) {
               return 1;
            }
            $sinceNS = $Candidate->Transfer !== null ? $Candidate->Transfer->lingeringSinceNS : 0;
            if (
               $sinceNS === 0
               || ($nowNS - $sinceNS) >= $graceNS
            ) {
               return 2;
            }

            return 0;
         },
         null,
         Packages::class
      );
   }

   /**
    * Build the kernel `SO_SNDBUF` slow-read probe for `Connections::$Draining`
    * (H-HSC-37): returns `0` when drained/unavailable (pop without closing),
    * `1` when baselined, actively draining (`>= WRITE_PROGRESS_QUANTUM` true
    * peer-drained bytes), or still inside grace, and `2` when confirmed stalled
    * past grace/stallSeconds (evict abortively via `sever()`).
    *
    * `$meta` is the 5-tuple `[since, sinceNS, queued, writtenTotal, deadlineNS]`
    * owned by `Connections::$drainingMeta[$id]` so `Packages` adds zero
    * per-connection drain-probe metadata bytes.
    *
    * @return Closure(self, array{0:int, 1:int, 2:int, 3:int, 4?:int}, int, int, int, int, bool): int
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Connections) */
   private static function examine (): Closure
   {
      if (self::$DrainProbe !== null) {
         return self::$DrainProbe;
      }

      $Gauge = static fn (self $Connection): int => self::gauge($Connection, false);

      return self::$DrainProbe = Closure::bind(
         /**
          * @param array{0:int, 1:int, 2:int, 3:int, 4?:int} $meta
          */
         static function (
            Connection $Candidate,
            array &$meta,
            int $now,
            int $nowNS,
            int $stallSeconds,
            int $graceNS,
            bool $retrack = false
         ) use ($Gauge): int {
            if ($Candidate->pendingBuffer !== '') {
               $Candidate->drainingAt = $Candidate->writtenTotal;

               return 0;
            }
            if (
               $Candidate->status > Connections::STATUS_ESTABLISHED
               || $Candidate->lingering > 0
            ) {
               $Candidate->drainingAt = $Candidate->writtenTotal + Packages::KERNEL_WRITE_TRACK;

               return 0;
            }

            $queued = $Gauge($Candidate);
            if ($queued < Packages::LARGE_WRITE_THRESHOLD) {
               $Candidate->drainingAt = $Candidate->writtenTotal + (
                  $retrack ? Packages::KERNEL_WRITE_RETRACK : Packages::KERNEL_WRITE_TRACK
               );

               return 0;
            }

            // @ First observation: atomically baseline all snapshot fields so
            //   inline and 1 s sweep modes share a consistent window. When a
            //   stall epoch was carried from `$Writing` with `< 16 KiB` progress
            //   (`$meta[0] > 0`), preserve `$meta[0..1]`/`$meta[3..4]` (SEC-R8-3).
            $written = $Candidate->writtenTotal;
            $carriedFresh = false;
            if ($meta[2] < 0) {
               if ($meta[0] > 0 && ($written - $meta[3]) < Packages::WRITE_PROGRESS_QUANTUM) {
                  $meta[2] = $queued;
                  $carriedFresh = true;
               }
               else {
                  $meta[0] = $now;
                  $meta[1] = $nowNS;
                  $meta[2] = $queued;
                  $meta[3] = $written;
                  $meta[4] = 0;

                  return 1;
               }
            }
            else {
               // @ True peer-drained bytes: bytes previously queued plus newly
               //   written bytes minus bytes still queued. Tiny keep-alive writes
               //   with zero peer reads yield `drained <= 0` and never reset the
               //   stall clock, while active keep-alive streams draining >= 16 KiB
               //   refresh cleanly even when writing back-to-back large responses.
               $drained = ($meta[2] + ($written - $meta[3])) - $queued;
               if ($drained >= Packages::WRITE_PROGRESS_QUANTUM) {
                  $meta[0] = $now;
                  $meta[1] = $nowNS;
                  $meta[2] = $queued;
                  $meta[3] = $written;
                  $meta[4] = 0;

                  return 1;
               }
            }

            // ? Carried `maxWriteWallTime` deadline already elapsed while pinned.
            if (($meta[4] ?? 0) > 0 && $nowNS >= $meta[4]) {
               $Candidate->drainingAt = $written + Packages::KERNEL_WRITE_TRACK;

               return 2;
            }

            // ? Inline high-water / overflow probe mode (`$stallSeconds === 0`):
            //   always requires a positive grace window (`$graceNS > 0`) after
            //   baselining so active fast downloads are never RST-truncated.
            //   On a first kernel-queue observation carrying userspace
            //   `$pendingSinceNS` (`$carriedFresh`), only evict immediately once
            //   the 2 s slow-read floor (`RECLAIM_MIN_AGE`) has elapsed; otherwise
            //   arm a fresh kernel-drain grace window from `$nowNS` (`CC-R9-1`).
            if ($stallSeconds === 0) {
               if ($carriedFresh) {
                  if ($graceNS > 0 && $meta[1] > 0 && ($nowNS - $meta[1]) >= 2_000_000_000) {
                     $Candidate->drainingAt = $written + Packages::KERNEL_WRITE_TRACK;

                     return 2;
                  }
                  $meta[1] = $nowNS;

                  return 1;
               }
               if ($graceNS > 0 && $meta[1] > 0 && ($nowNS - $meta[1]) >= $graceNS) {
                  $Candidate->drainingAt = $written + Packages::KERNEL_WRITE_TRACK;

                  return 2;
               }

               return 1;
            }

            // ? 1 s supervision sweep mode (`$stallSeconds > 0`) with monotonic
            //   sub-second tie-breaker matching `stall()` / `probe()`.
            $age = $now - $meta[0];
            if (
               $age > $stallSeconds
               || (
                  $age === $stallSeconds
                  && ($meta[1] === 0 || ($nowNS - $meta[1]) >= $stallSeconds * 1_000_000_000)
               )
            ) {
               $Candidate->drainingAt = $written + Packages::KERNEL_WRITE_TRACK;

               return 2;
            }

            return 1;
         },
         null,
         Packages::class
      );
   }
   /**
    * Build the deferred-writer stall classifier for `Connections::$Writing`
    * (H-HSC-37): returns `-1` when closed/untracked (safe to remove from
    * `$Writing`), `0` when live and active or mid-`drain()` (`$pendingSince > 0`
    * while `$pendingBuffer` is temporarily empty), and `1` when stalled for at
    * least `$minAge` seconds without `WRITE_PROGRESS_QUANTUM` progress.
    *
    * @return Closure(self, int, int, int): int
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Connections) */
   private static function stall (): Closure
   {
      return self::$StallProbe ??= Closure::bind(
         static function (Connection $Candidate, int $now, int $nowNS, int $minAge): int {
            $Transfer = $Candidate->Transfer;
            $pendingSince = $Transfer !== null ? $Transfer->pendingSince : 0;
            if (
               $Candidate->status > Connections::STATUS_ESTABLISHED
               || ($Candidate->pendingBuffer === '' && $pendingSince === 0)
            ) {
               return -1;
            }
            if ($Candidate->pendingBuffer === '' || $pendingSince <= 0) {
               return 0;
            }

            $pendingSinceNS = $Transfer !== null ? $Transfer->pendingSinceNS : 0;
            $age = $now - $pendingSince;

            return (
               $age > $minAge
               || (
                  $age === $minAge
                  && (
                     $pendingSinceNS === 0
                     || ($nowNS - $pendingSinceNS) >= $minAge * 1_000_000_000
                  )
               )
            ) ? 1 : 0;
         },
         null,
         Packages::class
      );
   }

   /**
    * Build the private orphan-risk predicate (H-HSC-32): returns `true` when
    * the connection has written `>= 4 KiB` cumulatively (including gathered
    * bytes about to flush in `release()`) or still owes deferred output.
    *
    * @return Closure(self): bool
    */
   private static function assess (): Closure
   {
      return self::$Abortable ??= Closure::bind(
         static fn (Packages $Connection): bool => ($Connection->flags & 4) !== 0
            || $Connection->pendingBuffer !== ''
            || ($Connection->writtenTotal + strlen($Connection->gathered)) >= Packages::LARGE_WRITE_THRESHOLD,
         null,
         Packages::class
      );
   }
   /**
    * Build the once-per-second `Packages::$active` swap closure so
    * `Connections::sweep()` harvests active connection ids without importing
    * `Packages` or aliasing `$active` as an `IS_REFERENCE`.
    *
    * @return Closure(): array<int,int>
    */
   /** @phpstan-ignore method.unused (fetched once via Closure::bind from Connections) */
   private static function harvest (): Closure
   {
      return self::$Harvest ??= Closure::bind(
         /** @return array<int,int> */
         static function (): array {
            Packages::$epoch = (Packages::$epoch & 0x7FFFFFFFF) === 0x7FFFFFFFF
               ? 1
               : (Packages::$epoch + 1);
            if (Packages::$active === []) {
               return [];
            }
            $active = Packages::$active;
            Packages::$active = [];

            return $active;
         },
         null,
         Packages::class
      );
   }
   /**
    * Build the private `Packages`-scoped closure that marks a freshly accepted
    * connection unbuffered via direct `$flags` bit-op (`Connections::admit()`).
    *
    * @return Closure(self): void
    */
   /** @phpstan-ignore method.unused (fetched once via Closure::bind from Connections) */
   private static function mark (): Closure
   {
      return self::$MarkUnbuffered ??= Closure::bind(
         static function (Packages $Connection): void {
            $Connection->flags |= 256;
         },
         null,
         Packages::class
      );
   }
   /**
    * Reset worker-wide lingering timeout and active-sweep state on `Packages`
    * when a fresh `Connections` container boots (H-HSC-32 / OL-POLL-7).
    *
    * WeakMaps holding per-instance state (`$Timers`, `$HandshakeTimers`,
    * `$Watchers`, `$ActivityOverflow`, `$DueOverflow`, `Packages::$Peers`,
    * `Packages::$OffsetDecoders`, `Packages::$PendingWatch`) auto-collect with
    * their keys and are NOT cleared here so live objects created before a
    * server reset keep their bindings intact.
    */
   /** @phpstan-ignore method.unused (invoked via Closure::bind from Connections) */
   private static function wipe (): void
   {
      self::$RawSockets = null;
      self::$Wipe ??= Closure::bind(
         static function (): void {
            Packages::$lingerTimeouts = 0;
            Packages::$lingerTimeoutsWindow = 0;
            Packages::$active = [];
            Packages::$epoch = (Packages::$epoch & 0x7FFFFFFFF) === 0x7FFFFFFFF
               ? 1
               : (Packages::$epoch + 1);
            Packages::$gatheredNS = 0;
            if (Packages::$readingDepth === 0) {
               Packages::$OffsetOwner = null;
               Packages::$OffsetTarget = null;
            }
            if (Packages::$PendingWatch !== null && count(Packages::$PendingWatch) === 0) {
               Packages::$PendingWatch = null;
            }
            if (Packages::$PendingWatch === null) {
               Packages::$hasPendingResponses = false;
            }
         },
         null,
         Packages::class
      );

      (self::$Wipe)();
   }

   public function __destruct ()
   {
      if (self::$RawSockets !== null) {
         unset(self::$RawSockets[$this]);
      }
      if (self::$Watchers !== null) {
         unset(self::$Watchers[$this]);
      }
      // @ Fallback for construction/test paths that let the object die
      //   without an explicit close transition.
      $this->release();

      if (self::$HandshakeTimers !== null && isSet(self::$HandshakeTimers[$this])) {
         $timer = self::$HandshakeTimers[$this];
         unset(self::$HandshakeTimers[$this]);
         if ($timer > 0) {
            Server::$Event->cancel($timer);
         }
      }

      if (self::$Timers !== null && isSet(self::$Timers[$this])) {
         /** @var array<int> $timers */
         $timers = self::$Timers[$this]->timers ?? [];
         unset(self::$Timers[$this]);
         foreach ($timers as $id) {
            Timer::del($id);
         }
      }
   }
}
