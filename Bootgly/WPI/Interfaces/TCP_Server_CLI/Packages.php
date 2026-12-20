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


use const PHP_EOL;
use const PHP_INT_MAX;
use const SEEK_SET;
use const STREAM_SHUT_WR;
use function array_key_exists;
use function array_key_first;
use function clearstatcache;
use function count;
use function dirname;
use function disk_free_space;
use function fclose;
use function feof;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function fwrite;
use function get_resource_type;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_callable;
use function is_int;
use function is_resource;
use function is_string;
use function lstat;
use function max;
use function microtime;
use function min;
use function restore_error_handler;
use function set_error_handler;
use function spl_object_id;
use function sprintf;
use function stream_socket_get_name;
use function stream_socket_shutdown;
use function strlen;
use function substr;
use function time;
use Closure;
use Error;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Feeding;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as Server_Packages;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


abstract class Packages extends Server_Packages implements WPI\Connections\Packages, WPI\Connections\Drain
{
   /**
    * Bytes one transport read asks for. PHP allocates them whole and keeps the
    * allocation for any read of half of them or more, so a string that adopts
    * such a read holds `READ` bytes, whatever its length.
    */
   public const int READ = 65_536;
   /**
    * Lingering close (RFC 9112 §9.6): how many bytes a connection that
    * closes after its last response — a rejection, `Connection: close` —
    * still discards from its peer, and for how many seconds, before it
    * closes.
    */
   private const int LINGER_BUDGET = 65_536;
   private const int LINGER_DEADLINE = 2;
   /**
    * Cumulative socket-write threshold (4 KiB) above which teardown and
    * lingering consult kernel `SO_MEMINFO['wmem_queued']` so unread `SO_SNDBUF`
    * bytes cannot become `FIN_WAIT_1`/`LAST_ACK`/`CLOSING` orphans (H-HSC-32).
    * Active slow-WAN downloads that drain `>= WRITE_PROGRESS_QUANTUM` (16 KiB)
    * during the 2 s linger window stay graceful when unpressured; stalled
    * unpressured timeouts stay graceful up to `MAX_GRACEFUL_LINGER_TIMEOUTS`
    * per `LINGER_TIMEOUT_WINDOW` s.
    */
   private const int LARGE_WRITE_THRESHOLD = 4_096;
   private const int KERNEL_WRITE_TRACK = 32_768;
   // ! Retrack backoff after a confirmed drained `SO_MEMINFO` probe when live
   //   connections are strictly below `Connections::RETRACK_MAX_CONNECTIONS` (512)
   //   and unpressured: caps total unmonitored worker payload at < 32 MiB while
   //   halving sweep probes on high-RPS keep-alive benchmarks (`baseline`,
   //   `echo-ws-pipeline`, `json-comp`).
   /** @phpstan-ignore classConstant.unused (read via Closure::bind from Connection::examine()) */
   private const int KERNEL_WRITE_RETRACK = 65_536;
   private const int LINGER_TIMEOUT_WINDOW = 60;
   private const int MAX_GRACEFUL_LINGER_TIMEOUTS = 4;
   /**
    * Gathered write: the responses one read carries for several pipelined
    * requests are held while the ordered writer is idle and leave in one
    * write. A response joins the gather only within `GATHER` bytes and
    * while less than `GATHER_NS` nanoseconds have passed since the first
    * one was held — checked as each response joins: no timer flushes a
    * gather, so a held response also waits for the encode of the response
    * that crosses the bound. A response larger than `GATHER` never joins:
    * the held ones leave in a write of their own in front of it.
    */
   private const int GATHER = 65_536;
   private const int GATHER_NS = 1_000_000;
   /**
    * `Buffers::weigh(GATHER)`: the most the held bytes and a response
    * joining them can weigh, since the gather never passes `GATHER` and the
    * weight grows with the length. While both pending caps have this much
    * room, every response the gather may hold fits them, and none is
    * weighed. A spec pins the value.
    */
   private const int GATHER_WEIGHT = 72_316;
   /**
    * Minimum byte progress required to refresh Tier 2(b) outbound stall age
    * (`$pendingSince`, 16 KiB / 2 s = 8 KiB/s floor) and Tier 2(d) inbound
    * upload activity (`$readAt`, 4 KiB / 2 s = 2 KiB/s floor) — prevents 1 B/s
    * slow-read and slow-POST (RUDY) trickles from defeating slot reclamation.
    */
   private const int WRITE_PROGRESS_QUANTUM = 16_384;
   /** @phpstan-ignore classConstant.unused (read via Closure::bind from Connection) */
   private const int READ_PROGRESS_QUANTUM = 4_096;
   // ! Same-class mirror of `Connections::STATUS_ESTABLISHED` (avoids cross-class
   //   constant fetches on the transport read/relay/write hot paths).
   private const int STATUS_ESTABLISHED = 2;

   // * Data
   // @ Per-connection decoder instance (stateful): enroll connections whose
   //   decoder exposes a public `expire()` method into `Connections::$Expiring`
   //   so `Connections::sweep()` polls body deadlines in O(expiring) without
   //   scanning idle connections.
   public null|Decoder $Decoder = null {
      set (null|Decoder $Decoder) {
         $previous = $this->Decoder;
         $this->Decoder = $Decoder;
         if ($Decoder === $previous || $this instanceof Connection === false) {
            return;
         }
         if (
            $Decoder !== null
            && isSet($this->status)
            && $this->status <= self::STATUS_ESTABLISHED
            && (self::$expiringClasses[$Decoder::class] ??= is_callable([$Decoder, 'expire']))
         ) {
            self::enlist($this);
         }
         else if (
            self::$bound
            && self::$Expiring !== []
            && $previous !== null
            && (self::$expiringClasses[$previous::class] ?? true)
         ) {
            unset(self::$Expiring[spl_object_id($this)]);
         }
      }
   }
   // ? Lazy: constructed on first read only. The transport hot path logs
   //   nothing, so an eager per-connection Logger graph (Logger + Handlers +
   //   Processors + Stream) is pure allocation churn under connection churn.
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class, global: true);
         }

         return $this->Logger;
      }
   }


   // * Metadata
   // # Stream
   /** @var array<int, array<string, mixed>> */
   public array $downloading;
   //   Active file-response queue. Every record MUST carry:
   //     `file`     — a resolved, non-empty pathname;
   //     `identity` — six ints (device, inode, mode, size, modified, changed)
   //                  stat'd from the descriptor BEFORE the response head was
   //                  built, and never rewritten afterwards;
   //     `parts`    — offset/length ranges inside that representation;
   //     `pads`     — optional multipart prepend/append strings;
   //     `close`    — whether the complete representation ends the connection.
   //   `uploading()` reopens `file` per write quantum and refuses any record
   //   whose `identity` is missing or malformed: this array is public, so a
   //   hand-built record is an input to validate, not a fact to trust.
   /** @var array<int, array<string, mixed>> */
   public array $uploading;
   // # Connection management
   public bool $closeAfterWrite;
   // # Backpressure (Recommendation #3 — async write state machine)
   //   Bytes that fwrite() could not push to the socket; held until the
   //   event loop signals EVENT_WRITE readiness. Empty string means no
   //   deferred write is in flight.
   #[Secret]
   public string $pendingBuffer = '';
   //   Drain cursor inside `$pendingBuffer`. Always 0 after `reset()`.
   public int $pendingOffset = 0;
   //   Absolute UNIX timestamp (microtime) past which the deferred write
   //   is considered stalled. Retained for compatibility and diagnostics;
   //   enforcement uses the monotonic deadline and timer below.
   public float $pendingDeadline = 0.0;
   //   Wall second when `$pendingBuffer` became non-empty (0 when no output is
   //   deferred). Anchored on '' -> non-empty in `defer()` and cleared on full
   //   drain/release so slot reclamation only treats persistently stalled writes
   //   as slow readers (never a 1 ms burst on an old keep-alive connection).
   private int $pendingSince = 0;
   /** @phpstan-ignore property.onlyWritten (read via Closure::bind from Connection::probe()) */
   private int $pendingSinceNS = 0;
   private int $pendingProgress = 0;
   //   Exact one-shot timer owner and generation token for pending output.
   //   The token prevents an old callback from aborting a later generation;
   //   retaining the owning Scheduler makes cancellation independent from a
   //   later replacement of the global Server::$Event reference.
   private int $writeDeadlineNS = 0;
   private int $writeTimer = 0;
   private null|Scheduler $WriteEvent = null;
   private null|object $WriteToken = null;
   //   Deferred close-after-write intent. Set when `closeAfterWrite` was
   //   true at the moment a write deferred; the actual close happens once
   //   `$pendingBuffer` fully drains.
   public bool $closeAfterDrain = false;
   //   Gathered write: armed by `reading()` for a read that carries more
   //   than one request — while armed, `write()` holds each plain response
   //   in `$gathered` (stamped at its first byte by `$gatheredNS`) instead of
   //   sending it, and the next `writing()` sends it in front of its own
   //   bytes. Invariant: the gather is only appended to while the ordered
   //   writer is idle, and it is empty whenever control returns to the
   //   reactor — the end of the read writes it.
   public private(set) bool $gathering = false;
   #[Secret]
   private string $gathered = '';
   private int $gatheredNS = 0;
   private int $gatheredCount = 0;
   //   Responses still owed in `$pendingBuffer` / `$pendingResponses` (cleared on
   //   terminal drain, abort or release) and worker-local pipeline depth during
   //   `reading()`'s synchronous pipeline loop (0 on single/first request).
   //   Consumed by protocol decoders (HTTP/1.1 pipeline caps) via one-time
   //   reference aliasing without widening public API or calling closures per req.
   private int $owedResponses = 0;
   private static int $pipelineDepth = 0;
   //   Plain non-reference guard tracking whether an outer `relay()` pipeline
   //   loop is active (avoids `IS_REFERENCE` derefs per non-pipelined read).
   private static bool $pipelining = false;
   //   Active `Packages` instance inside `relay()`, aliased by reference once
   //   from `Encoder_HTTP2::bind()` so `FLAG_HAS_MORE` only matches the exact
   //   connection whose pipeline loop will actually run next (0 instance slots).
   /**
    * @var null|Packages
    * @phpstan-ignore property.onlyWritten (aliased by reference from Encoder_HTTP2::bind())
    */
   private static mixed $Relaying = null;
   //   Zero-copy pipeline cursor for offset-aware decoders (`Decoder_Framing`,
   //   H-WS-8): eliminates O(n²) `substr($input, $offset)` tail copies across
   //   pipelined frames while keeping the public `Decoder::decode()` signature
   //   unchanged.
   private null|Decoder $OffsetDecoder = null;
   private static int $pipelineOffset = 0;
   //   Monotonic nanosecond timestamp anchored at construction (and refreshed
   //   when a TLS handshake completes) so Tier 2(c) reclamation never evicts
   //   fresh connections early due to integer `time()` wall-second quantization.
   /** @phpstan-ignore property.onlyWritten (read via Closure::bind from Connection::probe()) */
   private int $startedNS = 0;
   //   The exact stateful decoder instance eligible for capacity reclamation
   //   (HTTP/1.1 body decoders via `Request::mark()`, or unsettled/idle/stalled
   //   HTTP/2 connections via `Decoder_HTTP2::mark()`). Object identity ensures
   //   replacement decoders (`Decoder_Holding`, SSE, WS) never inherit it.
   /** @phpstan-ignore property.unusedType (assigned Decoder via Closure::bind from Request/Decoder_HTTP2) */
   private null|Decoder $ReclaimableDecoder = null;
   //   Packed cold boolean flags (bit 1: `$reclaimIdle`, bit 2: `$peerClosed`)
   //   so `Connection` stays in the 1,536 B Zend MM bin while preserving the
   //   private property surface for `Closure::bind` and unit specs.
   private int $flags = 0;
   //   When true alongside `$ReclaimableDecoder`, classifies the connection as
   //   Tier 3 idle keep-alive (answered HTTP/2 with `opened === 0`) rather than
   //   Tier 2(d) stalled, preserving Tier 2 > Tier 3 eviction priority.
   /** @phpstan-ignore property.unused (read/written via Closure::bind from Connection/Request/Decoder_HTTP2 and tests) */
   private bool $reclaimIdle {
      get => ($this->flags & 1) !== 0;
      set (bool $value) {
         $this->flags = $value ? ($this->flags | 1) : ($this->flags & ~1);
      }
   }
   //   Always-on read activity tracking (private to avoid colliding with
   //   subclasses that define their own `$reads`): distinguishes active
   //   streaming uploads from silent or 1 B/s trickle stalled peers.
   private int $readCount = 0;
   /** @phpstan-ignore property.onlyWritten (read/synced via Closure::bind from Connection/Request/Decoder_HTTP2) */
   private int $expiredReads = 0;
   private int $readBytes = 0;
   /** @phpstan-ignore property.onlyWritten (read/synced via Closure::bind from Connection/Request/Decoder_HTTP2) */
   private int $expiredReadBytes = 0;
   /** @phpstan-ignore property.onlyWritten (read/synced via Closure::bind from Connection/Request/Decoder_HTTP2) */
   private int $readAt = 0;
   /** @phpstan-ignore property.onlyWritten (read/synced via Closure::bind from Connection/Request/Decoder_HTTP2) */
   private int $readAtNS = 0;
   //   Lingering close (RFC 9112 §9.6): the bytes left to discard from the
   //   peer once the last response is out. Closing while the peer still
   //   sends — a head-decided rejection (413, 414, 400) with the body still
   //   arriving, a late pipelined request behind `Connection: close` — makes
   //   the kernel answer those bytes with a reset, which discards the
   //   response bytes not transmitted or not read yet. 0 = not lingering: a
   //   connection that lingers serves no further request and closes on its
   //   own.
   public private(set) int $lingering = 0;
   //   The peer's FIN was read while owed output drains: it sends nothing
   //   more, so the close after the drain needs no lingering.
   /** @phpstan-ignore property.unused (read/written via Closure::bind and tests; hot paths use $this->flags bit 2) */
   private bool $peerClosed {
      get => ($this->flags & 2) !== 0;
      set (bool $value) {
         $this->flags = $value ? ($this->flags | 2) : ($this->flags & ~2);
      }
   }
   //   One-shot timer that ends the lingering at `LINGER_DEADLINE`, and its
   //   owning Scheduler: cancelled by `release()` on every close path, so an
   //   early close (peer EOF, spent budget) leaves no timer behind.
   private int $lingerTimer = 0;
   private null|Scheduler $LingerEvent = null;
   //   Monotonic start of the current lingering phase (0 when not lingering),
   //   initial kernel `wmem_queued` snapshot at linger entry (-1 if unknown),
   //   and cumulative socket-write latch (H-HSC-32): once a connection writes
   //   >= `LARGE_WRITE_THRESHOLD` bytes cumulatively (single write, sequential
   //   writes, pipelined burst, HTTP/2 stream, or file upload), `$largeWrite`
   //   latches true so close/EOF/linger inspect kernel `SO_MEMINFO['wmem_queued']`
   //   (costing 0 syscalls for connections that never write 4 KiB total).
   /** @phpstan-ignore property.onlyWritten (read via Closure::bind from Connections) */
   private int $lingeringSinceNS = 0;
   private int $lingerQueued = -1;
   private bool $largeWrite = false;
   private int $writtenTotal = 0;
   //   Next cumulative `$writtenTotal` byte mark at which this socket enrolls
   //   in `Connections::$Draining` (`PHP_INT_MAX` while already tracked;
   //   H-HSC-37). Single int eliminates JIT trace splits on the fast lane and
   //   drops `Connection` to 90 backed properties (1,536 B bin, 0 B delta).
   private int $drainingAt = self::KERNEL_WRITE_TRACK;
   //   Worker-wide tumbling window of large-write linger timeouts without peer
   //   EOF: protects unpressured slow WAN downloads while bounding sub-pressure
   //   explicit `Connection: close` slow-read floods to `MAX_GRACEFUL_LINGER_TIMEOUTS`.
   private static int $lingerTimeoutsWindow = 0;
   private static int $lingerTimeouts = 0;
   /** Fast scalar gate mirroring `self::$relieving !== []` so hot paths avoid array identity checks. */
   private static bool $relievingActive = false;
   /**
    * Active `rescue()` re-entrancy tripwire keyed by `spl_object_id($this)`
    * (`false` = clean, `true` = mutated re-entrantly during `Connections::relieve()`).
    * Static so `Packages` adds zero per-connection bytes (H-HSC-37).
    *
    * @var array<int, bool>
    */
   private static array $relieving = [];
   //   No output owed: nothing queued, uploading, awaiting a write event or
   //   gathered.
   private bool $idle {
      get => $this->pendingBuffer === ''
         && $this->uploading === []
         && $this->pendingResponses === []
         && $this->stagedUploading === []
         && $this->directUploadRemaining === 0
         && ! $this->uploadAwaiting
         && ! $this->writeRegistered
         && $this->gathered === ''
         && (self::$relievingActive === false || isSet(self::$relieving[spl_object_id($this)]) === false);
   }
   //   Absolute reservation for this Package's persistent in-memory transport
   //   bytes. Independent protocol owners use their own token against the
   //   same worker ledger.
   private null|Buffers $Accountant = null;
   public Buffers $Buffers {
      get {
         // ? Lazily allocated on first read or non-zero retention so idle and
         //   unbuffered connections hold zero Buffers objects (and constructor-
         //   bypassed test doubles remain safe).
         return $this->Accountant ??= new Buffers;
      }
      set (Buffers $Accountant) {
         $this->Accountant = $Accountant;
      }
   }
   //   Whether this Package has already requested EVENT_WRITE notification
   //   from the event loop. Idempotent on `Select::add`, but tracking it
   //   lets us issue a matching `del` on full drain.
   public bool $writeRegistered = false;
   //   Streamed-response files associated with the response head that has
   //   not entered writing() yet. Raw::encode() sets this flag together with
   //   `$uploading`, so the first head is not mistaken for a response queued
   //   behind its own file body.
   public bool $uploadAwaiting = false;
   //   File descriptors belonging to a later streamed response. They are
   //   claimed by the next writing() call and travel with that response's
   //   buffered head in `$pendingResponses`. Same record contract as
   //   `$uploading` — these records are re-homed verbatim, never rebuilt, so
   //   their `identity` still describes the pre-head stat when they are
   //   finally opened, however many turns later that is.
   /** @var array<int, array<string, mixed>> */
   public array $stagedUploading = [];
   //   Response buffers received while an earlier streamed body still owns
   //   the wire. Each entry keeps its own upload descriptors so file→file
   //   pipelining preserves head/body ordering.
   /** @var array<int, array{buffer:string, uploads:array<int, array<string, mixed>>}> */
   public array $pendingResponses = [];
   //   Cursor retained when the public upload() helper is used directly
   //   instead of through the managed `$uploading` response queue.
   /** @var resource|null */
   protected $directUploadHandler = null;
   protected int $directUploadRate = 0;
   protected int $directUploadRemaining = 0;
   //   Internal failure signal for uploading(), whose public return contract
   //   remains the number of bytes accepted by the socket.
   protected bool $outputFailed = false;
   protected bool $uploadClosing = false;
   protected bool $uploadCloseRequested = false;
   //   Whether teardown abandoned owed output (an undrained `pendingBuffer`,
   //   queued responses or an active file cursor). The wire stops at an
   //   arbitrary byte of a promised segment, so best-effort raw teardown
   //   writes (HTTP/2 GOAWAY) must not append to a truncated stream.
   public private(set) bool $truncated = false;
   /**
    * Whether the `reading()` dispatch that just ended proved the socket drained.
    */
   public private(set) bool $drained = false;
   /**
    * Whether `Connections::accept()` proved PHP's stream read buffer is `0` on
    * this socket. Only unbuffered accepted plain TCP connections may claim
    * `$drained = true` on a short read; adopted or direct test connections stay
    * `false` and re-arm. Stamped by `Connections::admit()` through a closure
    * bound to `Connection`'s scope.
    */
   protected bool $unbuffered = false;
   // # Receive carry (per-connection request reassembly)
   //   Unconsumed inbound bytes retained at the end of a receive event —
   //   an incomplete request head or frame fragment. The next event
   //   prepends them to the fresh read before decoding (`$carried` on the
   //   base Packages flags such reassembled events). Empty string means
   //   nothing is carried. Raw TCP (no registered decoder) never retains.
   #[Secret]
   public protected(set) string $carry = '';
   //   Wall second when the current incomplete receive carry started and its
   //   absolute deadline (0 when no protocol-armed header deadline is active).
   //   Armed by protocol decoders that bound head-read duration (HTTP/1.1) and
   //   cleared on completion, rejection or teardown.
   private int $carryStarted = 0;
   private int $carryDeadline = 0;
   //   Monotonic sweep epoch in which this connection was last enrolled into
   //   `self::$active` (`0` when unenrolled): skips duplicate `spl_object_id()`
   //   + hash writes across synchronous/repeated I/O within one sweep second.
   private int $activeEpoch = 0;
   //   Non-reference active-connection id set (`oid => fd`, zero object refs and
   //   zero `IS_REFERENCE` derefs on the hot path; harvested once per second by
   //   `Connections::sweep()` via `Connection::harvest()`). `$epoch` is strictly
   //   monotonic so surviving connections never collide after a wipe/harvest.
   /** @var array<int,int> */
   private static array $active = [];
   private static int $epoch = 1;
   /** @var array<class-string<Decoder>,bool> */
   private static array $expiringClasses = [];
   //   Lazy reference alias to `Connections::$Expiring`, bound only when a
   //   stateful expiring decoder is installed.
   private static bool $bound = false;
   /** @var array<int,Connection> */
   private static array $Expiring = [];
   //   Cached private-scope bridges into `Connections` so the transport avoids
   //   widening `Connections`'s public API surface.
   /** @var null|Closure(): bool */
   private static null|Closure $Ceiling = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $Enlist = null;
   /** @var null|Closure(Connection, bool, bool): void */
   private static null|Closure $Enroll = null;
   /** @var null|Closure(Connection, bool): void */
   private static null|Closure $Drop = null;
   /** @var null|Closure(Connection): true */
   private static null|Closure $Sever = null;
   /** @var null|Closure(Connection): true */
   private static null|Closure $Spare = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $Detach = null;
   /** @var null|Closure(Connection, bool): int */
   private static null|Closure $Gauge = null;
   /** @var null|Closure(): bool */
   private static null|Closure $Throttle = null;
   /** @var null|Closure(Connection, bool, null|array{0:int, 1:int, 2:int, 3:int}): (null|array{0:int, 1:int, 2:int, 3:int}) */
   private static null|Closure $Track = null;
   /** @var null|Closure(Connection, bool): void */
   private static null|Closure $Untrack = null;
   /** @var null|Closure(Connection): bool */
   private static null|Closure $Relieve = null;


   //   Whether any `Connection` instance has ever had `$Connection` rebound
   //   to a distinct peer (`$ConnA->Connection = $ConnB`). Stays `false` in
   //   production so HTTP/WS hot paths short-circuit `$Package instanceof Connection`
   //   without invoking the virtual `$Connection` getter, while honoring peer
   //   rebinding immediately if flipped `true`.
   /** @phpstan-ignore property.onlyWritten (read via Closure::bind by-ref alias from HTTP/WS hot paths) */
   private static bool $rebound = false;
   //   Peer Connection when this Package is not itself the Connection (standalone
   //   Package doubles); `null` on `Connection` instances to avoid a self-cycle
   //   that would trap every closed connection until cycle collection.
   private null|Connection $Peer = null;
   public Connection $Connection {
      get {
         if ($this->Peer !== null) {
            return $this->Peer;
         }
         if ($this instanceof Connection) {
            return $this;
         }

         throw new Error(sprintf('Typed property %s::$Connection must not be accessed before initialization', self::class));
      }
      set (Connection $Connection) {
         if ($Connection === $this) {
            $this->Peer = null;
         }
         else {
            $this->Peer = $Connection;
            if ($this instanceof Connection) {
               self::$rebound = true;
            }
         }
      }
   }


   public function __construct (Connection &$Connection)
   {
      if ($Connection !== $this) {
         $this->Peer = $Connection;
         if ($this instanceof Connection) {
            self::$rebound = true;
         }
      }

      parent::__construct();

      // * Metadata
      // # Stream
      $this->downloading = [];
      $this->uploading = [];
      $this->stagedUploading = [];
      $this->pendingResponses = [];
      $this->uploadAwaiting = false;
      // # Connection management
      $this->closeAfterWrite = false;
      $this->startedNS = (int) hrtime(true);
   }

   /**
    * Fail to read/write data
    *
    * @param resource $Socket 
    * @param string $operation 
    *
    * @return bool 
    */
   public function fail ($Socket, string $operation): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      try {
         $EOF = @feof($Socket);
      }
      catch (Throwable) {
         $EOF = false;
      }

      // @ Check connection reset (End-of-File)?
      if ($EOF) {
         #$this->Logger->log(debug: 'Failed to ' . $operation . ' package: End-of-File!' . PHP_EOL);
         Connections::$errors[$operation]++;
         $Connection->close();
         return true;
      }

      if (is_resource($Socket) === false || get_resource_type($Socket) !== 'stream') {
         #$this->Logger->log(debug: 'Failed to ' . $operation . ' package: closing connection...' . PHP_EOL);
         Connections::$errors[$operation]++;
         $Connection->close();
         return true;
      }

      return false;
   }

   /**
    * Read data from the client
    *
    * @param resource $Socket 
    * @param null|int<1, max> $length
    * @param null|int<0, max> $timeout
    *
    * @return bool 
    */
   public function reading (
      &$Socket, null|int $length = null, null|int $timeout = null
   ): bool
   {
      $this->drained = false;

      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      // ! TLS is advanced only from reactor readiness. The accepted socket
      //   remains nonblocking, so a silent or fragmented ClientHello never
      //   monopolizes the worker. One write-ready retry lets OpenSSL flush its
      //   server flight; writing() removes that watcher before retrying so a
      //   peer that still owes input cannot create a writable-socket spin.
      if ($Connection->handshaking) {
         $negotiation = $Connection->handshake();

         if ($negotiation === 0) {
            if (
               Server::$Event->add(
                  $Socket,
                  Server::$Event::EVENT_WRITE,
                  $this
               ) === false
            ) {
               $Connection->close();
               return false;
            }

            // ! Track the TLS retry watcher under the SAME flag as ordinary
            //   backpressure (audit M5). Registering it untracked meant only
            //   `writing()` could remove it, and only while `handshaking` was
            //   still true — so a handshake completed by THIS read dispatch
            //   left a level-triggered writable socket registered forever, and
            //   `reset()` skipped it because the flag was false.
            $this->writeRegistered = true;
         }
         else {
            // @ Negotiation settled (succeeded or failed): drop the one-shot
            //   watcher here, so completion never depends on a later write
            //   dispatch observing `handshaking`.
            $this->reset($Socket);
         }

         return $negotiation !== false;
      }

      // ? Stale gather: a read a caller unwound with a Throwable left its
      //   responses held — they leave before anything else. (The reactor
      //   never does: a Throwable out of a read ends the worker.)
      $this->gathering = false;
      if ($this->gathered !== '' && $this->flush($Socket) === false) {
         return false;
      }

      // ? Lingering close: the rejection is out (or still draining), so the
      //   peer's late bytes are only discarded — never decoded.
      if ($this->lingering > 0) {
         return $this->discard($Socket);
      }
      // ? A close is pending behind owed output (RFC 9112 §9.6): no later
      //   request on this connection is processed — its bytes are dropped.
      if ($this->closeAfterDrain) {
         return $this->discard($Socket);
      }

      // !
      $input = '';
      $received = 0; // Bytes received from client
      // ? Reactor lane: readiness dispatch always uses the unsized, untimed
      //   contract. Adopt its one read directly instead of concatenating into
      //   an empty accumulator or entering the general retry loop. Keep `@`:
      //   the global warning handler throws, while nonblocking TLS diagnostics
      //   are normal and must continue through fail()/feof() classification.
      if ($length === null && $timeout === null) {
         try {
            $buffer = @fread($Socket, self::READ); // @phpstan-ignore-line
         }
         catch (Throwable) {
            $buffer = false;
         }

         if ($buffer !== false) {
            $input = $buffer;
            $received = strlen($buffer);
            if ($buffer === '') {
               $this->expired = true;
            }
            if (
               $this->unbuffered
               && $Connection->encrypted === false
               && $received < self::READ
            ) {
               $this->drained = true;
            }
         }
      }
      else {
         // ! Sized/timed compatibility lane. HTTP server reactor dispatch does
         //   not select it, but direct transport callers retain the published
         //   Packages contract and its partial-read/timeout semantics.
         $total = $length ?? 0;
         $started = 0;
         if ($length > 0 || $timeout > 0) {
            $started = microtime(true);
         }

         try {
            do {
               $buffer = @fread($Socket, $length ?? self::READ); // @phpstan-ignore-line

               if ($buffer === false) break;
               if ($buffer === '') {
                  if (! $timeout > 0 || microtime(true) - $started >= $timeout) {
                     $this->expired = true;
                     break;
                  }

                  continue; // TODO check EOF?
               }

               $input .= $buffer;

               $bytes = strlen($buffer);
               $received += $bytes;

               if ($length) {
                  $length -= $bytes;
                  continue;
               }

               break;
            }
            while ($received < $total || $total === 0);
         }
         catch (Throwable) {
            $buffer = false;
         }
      }

      // ? A zero-byte read is peer EOF only when feof() confirms it — on TLS,
      //   SSL_read() returning WANT_READ (record split across TCP segments)
      //   also surfaces as fread() === '' with feof() === false. fail()
      //   closes and counts real closes and leaves live sockets alone; the
      //   $input conjunct keeps a partial sized read decodable below. A live
      //   socket with a held carry decodes it (a parked deferral released
      //   the requests pipelined behind it).
      if ($buffer === '' && $input === '') {
         // ? A half-closed peer still reads: owed output drains, then the
         //   connection closes — never cut short by the peer's FIN. On non-
         //   `Disconnecting` decoders (plain HTTP/1.x, `Decoder_Streaming` SSE,
         //   `Decoder_Holding` deferred — keeping `Decoder_HTTP2` TLS encrypted
         //   until `Decoder_HTTP2::disconnect()` emits `GOAWAY`), consult
         //   `SO_MEMINFO` after `>= 4 KiB` written: a drained client (`< 4 KiB`)
         //   closes in 0 ms via `spare()` without a duplicate syscall, while an
         //   unread half-closer (`>= 4 KiB`) lingers without `EVENT_READ` instead
         //   of leaving `LAST_ACK` orphans (H-HSC-32).
         if (@feof($Socket)) {
            if ($this->idle === false) {
               $this->flags |= 2;
               $this->closeAfterDrain = true;
               $this->unwatch($Socket);

               return true;
            }
            if (
               $this->largeWrite
               && ($this->Decoder instanceof Disconnecting) === false
            ) {
               $queued = self::gauge($Connection, $Connection->encrypted);
               if ($queued >= self::LARGE_WRITE_THRESHOLD) {
                  $this->flags |= 2;
                  $this->unwatch($Socket);
                  $this->linger();

                  return true;
               }
               if ($queued >= 0) {
                  Connections::$errors['read']++;
                  self::spare($Connection);

                  return true;
               }
            }
         }

         $failed = $this->fail($Socket, 'read');
         if ($failed || $this->carry === '') {
            return $failed;
         }
      }

      // @ Check issues
      if ($buffer === false) {
         return $this->fail($Socket, 'read');
      }

      // @ Reassemble the receive carry: bytes a previous event retained
      //   (an incomplete request head or frame fragment) prepend the fresh
      //   read, so decoders always see one contiguous request stream. Raw
      //   TCP (no decoder) never retains — the common path pays one
      //   empty-string check.
      if ($this->carry === '') {
         if ($this->carried) {
            $this->carried = false;
         }
      }
      else {
         $input = "{$this->carry}{$input}";
         $this->carry = '';
         // @ Ownership moved from persistent carry to this event-local input.
         //   Shrinkage cannot fail, even when the configured cap was lowered.
         $this->reconcile();
         $this->carried = true;
      }

      // @ Always-on read activity counter: distinguishes active streaming
      //   uploads from silent or trickle stalled peers during slot reclamation.
      if ($received > 0) {
         $this->readCount++;
         $this->readBytes += $received;
         if ($this->activeEpoch !== self::$epoch) {
            $this->activeEpoch = self::$epoch;
            self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
         }
      }

      // @ Set Stats (disable to max performance in benchmarks)
      if (Connections::$stats) {
         // Global
         Connections::$reads++;
         Connections::$read += $received;
         Connections::$received += $received;
         // Per client
         #Connections::$Connections[(int) $Socket]->reads++;
      }

      // @ Write data
      // ! Event input length for decoding/pipelining: the assembled length
      //   on reassembled events; the fresh read length otherwise (stats
      //   above keep counting only fresh bytes via `$received`).
      $inputLength = $this->carried ? strlen($input) : $received;
      // @ Decoder outcome:
      //   `States::Complete`   \u2192 byte count via `$this->consumed`, write response.
      //   `States::Incomplete` \u2192 wait for more bytes (no response).
      //   `States::Rejected`   \u2192 explicit rejection; socket already closed
      //                          by `reject()`. Replaces the previous
      //                          `!is_resource($Socket)` socket-state inference.
      //   When no decoder is registered (raw TCP), there is no framing layer:
      //   write whatever was fread and skip pipelining.
      $state = States::Complete;
      $this->rejected = false;

      // ? Nested re-entrant `reading()` while an outer pipeline owns the static
      //   cursors (rare — direct test or re-entrant callback): isolate and restore.
      if (self::$pipelining) {
         $savedPipelining = self::$pipelining;
         $savedRelaying = self::$Relaying;
         $savedDepth = self::$pipelineDepth;
         $savedOffset = self::$pipelineOffset;
         $savedOffsetDecoder = $this->OffsetDecoder;
         self::$pipelining = false;
         self::$Relaying = null;
         self::$pipelineDepth = 0;
         self::$pipelineOffset = 0;
         $this->OffsetDecoder = null;
         try {
            $result = $this->ingest($Socket, $input, $inputLength);
         }
         catch (Throwable $Throwable) {
            self::$pipelining = $savedPipelining;
            self::$Relaying = $savedRelaying;
            self::$pipelineDepth = $savedDepth;
            self::$pipelineOffset = $savedOffset;
            $this->OffsetDecoder = $savedOffsetDecoder;
            $this->gathering = false;
            throw $Throwable;
         }
         self::$pipelining = $savedPipelining;
         self::$Relaying = $savedRelaying;
         self::$pipelineDepth = $savedDepth;
         self::$pipelineOffset = $savedOffset;
         $this->OffsetDecoder = $savedOffsetDecoder;

         return $result;
      }
      if ($this->OffsetDecoder !== null) { // @phpstan-ignore notIdentical.alwaysFalse (OffsetDecoder set via Closure::bind from offset-aware decoders)
         $this->OffsetDecoder = null;
      }

      // @ `$this->consumed` is always written by every `decode()` outcome
      //   (Complete/Incomplete/Rejected); no pre-reset needed.
      //   Per-listener stateless entry decoders (`Server::$Decoders[$listener]`)
      //   are resolved here instead of pinning `$this->Decoder`, preserving
      //   `$Connection->Decoder === null` for H-HSC-16 Tier 2(c)/Tier 3
      //   reclamation until a stateful decoder takes over.
      $hadDecoder = $this->Decoder !== null;
      $Decoder = $hadDecoder
         ? $this->Decoder
         : (
            Server::$Decoders !== []
               ? (Server::$Decoders[$Connection->listener] ?? Server::$Decoder)
               : Server::$Decoder
         );
      if ($Decoder !== null) { // @ Decode Application Data if exists
         $state = $Decoder->decode($this, $input, $inputLength);
      }
      else {
         // @ Raw transport (no framing layer): the SAPI handler consumes
         //   `$this->input` by reference (`callbacks`), so retention and
         //   the repeat compare live HERE. Framed protocols decode the
         //   `$input` argument directly and never read the retained copy —
         //   the decoder owns its byte-keyed caches (per-connection L0 and
         //   the shared L1), so the transport no longer pays a per-event
         //   compare + store for them.
         $this->changed = ($this->input !== $input);
         if ($this->cache === false || $this->changed === true) {
            $this->input = $input;
         }
      }

      if ($state === States::Complete) {
         // @ A complete frame/request arrived: clear any armed head deadline
         //   and drop body-decoder reclaimability once the body decoder clears.
         if ($this->carryStarted !== 0) {
            $this->carryStarted = 0;
            $this->carryDeadline = 0;
            self::drop($Connection, false);
         }
         if ($this->ReclaimableDecoder !== null && $this->Decoder !== $this->ReclaimableDecoder) {
            $this->ReclaimableDecoder = null;
            $this->flags &= ~1;
         }

         // ? Multi-request read: hand off gathered writes, pipeline loop, and
         //   exception-safe cursor cleanup to `relay()` so single-request reads
         //   stay straight-line with zero `try/catch` or cursor churn.
         if ($Decoder !== null && $this->consumed > 0 && $this->consumed < $inputLength) {
            return $this->relay($Socket, $input, $inputLength);
         }
         if ($this->OffsetDecoder !== null) { // @phpstan-ignore notIdentical.alwaysFalse
            $this->OffsetDecoder = null;
         }

         // ? Single-request read: write at once.
         if (
            $this->write($Socket) === false // @phpstan-ignore deadCode.unreachable
            || $Connection->status > self::STATUS_ESTABLISHED
            || $this->lingering > 0 // @phpstan-ignore greater.alwaysFalse (write() → drain() may linger())
            || $this->rejected // @phpstan-ignore booleanOr.rightAlwaysFalse (write() → encode() may reject())
         ) {
            return true;
         }

         if ($this->closeAfterWrite) {
            $this->closeAfterWrite = false;
            if ($this->pendingBuffer !== '') {
               $this->closeAfterDrain = true;
            }
            else {
               $this->linger();
            }

            return true;
         }

         // ? Full transport read (`>= 16 KiB`, covering both 64 KiB TCP reads and
         //   16 KiB TLS records) on a fresh entry decoder (`$hadDecoder === false`):
         //   if `decode()` just installed a non-idle HTTP/1.1 body decoder, run one
         //   bounded non-blocking follow-up read (`<= 64 KiB`) so oversized body /
         //   multipart floods reject on Wave 1 instead of retaining 64 KiB buffers
         //   across two event-loop waves (H-HSC-35).
         if (
            $received >= 16_384
            && $hadDecoder === false
            && $length === null
            && $timeout === null
            && $this->ReclaimableDecoder !== null
            && is_resource($Socket)
         ) {
            return $this->follow($Socket);
         }

         return true;
      }

      return $this->settle($input, $inputLength, $Decoder, $state);
   }
   /**
    * Perform one bounded non-blocking follow-up read (`<= READ`) immediately
    * after a full read installed an active HTTP/1.1 body decoder, allowing
    * oversized bodies/multipart floods already buffered in the kernel receive
    * queue to settle or reject on the first event-loop wave (H-HSC-35).
    *
    * @param resource $Socket
    */
   private function follow (&$Socket): bool
   {
      if (
         $this->Decoder === null
         || $this->Decoder !== $this->ReclaimableDecoder
         || ($this->flags & 1) !== 0
         || $this->Decoder instanceof Resuming
         || $this->carry !== ''
         || $this->closeAfterDrain
         || $this->idle === false
      ) {
         return true;
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $this->carried = false;
      $this->drained = false;
      try {
         $extra = @fread($Socket, self::READ); // @phpstan-ignore-line
      }
      catch (Throwable) {
         $extra = false;
      }
      if ($extra === false || $extra === '') {
         if ($extra === '' && $this->unbuffered && $Connection->encrypted === false) {
            $this->drained = true;
         }
         if ($extra === '' && $this->largeWrite) {
            return true;
         }
         if ($Connection->status <= self::STATUS_ESTABLISHED) {
            $this->fail($Socket, 'read');
         }

         return true;
      }

      $extraLength = strlen($extra);
      if (
         $this->unbuffered
         && $Connection->encrypted === false
         && $extraLength < self::READ
      ) {
         $this->drained = true;
      }
      $this->readCount++;
      $this->readBytes += $extraLength;
      if ($this->activeEpoch !== self::$epoch) {
         $this->activeEpoch = self::$epoch;
         self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
      }

      if (Connections::$stats) {
         Connections::$reads++;
         Connections::$read += $extraLength;
         Connections::$received += $extraLength;
      }

      $this->rejected = false;
      $Decoder = $this->Decoder;
      if (
         $Decoder === null // @phpstan-ignore identical.alwaysFalse (re-entrant stream_read() may clear Decoder)
         || $Decoder !== $this->ReclaimableDecoder
         || ($this->flags & 1) !== 0 // @phpstan-ignore notIdentical.alwaysFalse (re-entrant stream_read() may mutate state)
         || $Connection->status > self::STATUS_ESTABLISHED
         || $this->lingering > 0
         || $this->closeAfterDrain // @phpstan-ignore booleanOr.rightAlwaysFalse (re-entrant stream_read() may mutate state)
         || $this->carry !== '' // @phpstan-ignore notIdentical.alwaysFalse (re-entrant stream_read() may mutate state)
         || $this->idle === false // @phpstan-ignore identical.alwaysFalse (re-entrant stream_read() may mutate state)
      ) {
         return true;
      }
      $state = $Decoder->decode($this, $extra, $extraLength);

      if ($state === States::Complete) {
         if ($this->carryStarted !== 0) {
            $this->carryStarted = 0;
            $this->carryDeadline = 0;
            self::drop($Connection, false);
         }
         if ($this->Decoder !== $this->ReclaimableDecoder) {
            $this->ReclaimableDecoder = null;
            $this->flags &= ~1;
         }
         if ($this->consumed > 0 && $this->consumed < $extraLength) {
            return $this->relay($Socket, $extra, $extraLength);
         }
         if ($this->OffsetDecoder !== null) { // @phpstan-ignore notIdentical.alwaysFalse
            $this->OffsetDecoder = null;
         }
         if (
            $this->write($Socket) === false // @phpstan-ignore deadCode.unreachable
            || $Connection->status > self::STATUS_ESTABLISHED
            || $this->lingering > 0 // @phpstan-ignore greater.alwaysFalse
            || $this->rejected // @phpstan-ignore booleanOr.rightAlwaysFalse
         ) {
            return true;
         }
         if ($this->closeAfterWrite) {
            $this->closeAfterWrite = false;
            if ($this->pendingBuffer !== '') {
               $this->closeAfterDrain = true;
            }
            else {
               $this->linger();
            }
         }

         return true;
      }

      return $this->settle($extra, $extraLength, $Decoder, $state);
   }
   /**
    * Run the top-level decode + dispatch sequence for a nested re-entrant
    * `reading()` invocation after its caller saved and cleared pipeline cursors.
    *
    * @param resource $Socket
    */
   private function ingest (&$Socket, string &$input, int $inputLength): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $state = States::Complete;
      $hadDecoder = $this->Decoder !== null;
      $Decoder = $hadDecoder
         ? $this->Decoder
         : (
            Server::$Decoders !== []
               ? (Server::$Decoders[$Connection->listener] ?? Server::$Decoder)
               : Server::$Decoder
         );
      if ($Decoder !== null) {
         $state = $Decoder->decode($this, $input, $inputLength);
      }
      else {
         $this->changed = ($this->input !== $input);
         if ($this->cache === false || $this->changed === true) {
            $this->input = $input;
         }
      }

      if ($state === States::Complete) {
         if ($this->carryStarted !== 0) {
            $this->carryStarted = 0;
            $this->carryDeadline = 0;
            self::drop($Connection, false);
         }
         if ($this->ReclaimableDecoder !== null && $this->Decoder !== $this->ReclaimableDecoder) {
            $this->ReclaimableDecoder = null;
            $this->flags &= ~1;
         }
         if ($Decoder !== null && $this->consumed > 0 && $this->consumed < $inputLength) {
            return $this->relay($Socket, $input, $inputLength);
         }
         if ($this->OffsetDecoder !== null) { // @phpstan-ignore notIdentical.alwaysFalse
            $this->OffsetDecoder = null;
         }
         if (
            $this->write($Socket) === false // @phpstan-ignore deadCode.unreachable
            || $Connection->status > self::STATUS_ESTABLISHED
            || $this->lingering > 0 // @phpstan-ignore greater.alwaysFalse
            || $this->rejected // @phpstan-ignore booleanOr.rightAlwaysFalse
         ) {
            return true;
         }
         if ($this->closeAfterWrite) {
            $this->closeAfterWrite = false;
            if ($this->pendingBuffer !== '') {
               $this->closeAfterDrain = true;
            }
            else {
               $this->linger();
            }
         }
         return true;
      }

      return $this->settle($input, $inputLength, $Decoder, $state);
   }
   /**
    * Handle an `Incomplete` or `Rejected` top-level decode outcome.
    */
   private function settle (string &$input, int $inputLength, null|Decoder $Decoder, States $state): bool
   {
      if ($this->OffsetDecoder !== null) { // @phpstan-ignore notIdentical.alwaysFalse
         $this->OffsetDecoder = null;
      }
      if ($state === States::Incomplete) {
         // ? Incomplete framing keeps the edge re-arm, so a read that stopped at
         //   a TCP urgent mark mid-request is re-reported at once (a mark right
         //   after a complete request still waits for the next edge: `TCP-94`)
         $this->drained = false;
         // ? A stateful protocol/body decoder took over on Incomplete (e.g.
         //   h2c switch): drop any prior HTTP/1.1 head-read deadline/carry set.
         if ($this->Decoder !== null && $this->carryStarted !== 0) {
            $this->carryStarted = 0;
            $this->carryDeadline = 0;
            $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
            if ($Connection !== null) {
               self::drop($Connection, false);
            }
         }

         $Decoder = $this->Decoder ?? $Decoder;
         if ($Decoder instanceof Feeding && $this->consumed < $inputLength) {
            $Decoder->feed(substr($input, $this->consumed));
            $this->consumed = $inputLength;
         }

         // @ Retain the undecoded tail for the next event's reassembly —
         //   fixes fragmented request heads (previously dropped: the shared
         //   decoder had no per-connection carry). No-op when the decoder
         //   consumed or absorbed everything (stateful body decoders,
         //   Feeding protocols).
         $this->retain($input, $this->consumed, $inputLength);
      }
      // @ Consume test handler on reject (decoder rejected, encoder never ran)
      else if ($state === States::Rejected) {
         if ($this->ReclaimableDecoder !== null && $this->Decoder !== $this->ReclaimableDecoder) {
            $this->ReclaimableDecoder = null;
            $this->flags &= ~1;
         }
         if ($this->carryStarted !== 0 || $this->carryDeadline !== 0) {
            $this->carryStarted = 0;
            $this->carryDeadline = 0;
            $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
            if ($Connection !== null) {
               self::drop($Connection, false);
            }
         }
         if (isset(SAPI::$Suite)) {
            if (SAPI::$currentTestIndex === null) {
               $base = array_key_first(SAPI::$Tests);
               if ($base !== null) {
                  SAPI::boot(reset: true, base: $base, key: 'response');
               }
            }
         }
      }

      return true;
   }
   /**
    * Drive a multi-request pipelined read: hold responses via gathered writes,
    * iterate remaining frames in `$input`, flush the gather, and clear cursors
    * cleanly on any normal or throwing exit.
    *
    * @param resource $Socket
    */
   private function relay (&$Socket, string &$input, int $inputLength): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $this->gathering = true;
      self::$pipelining = true;
      self::$Relaying = $this;

      try {
         // ? A failed first write already aborted, released and closed this
         //   Package. A successful terminal drain can also close here, or
         //   start lingering. Stop before a pipelined incomplete tail can
         //   reacquire retained-byte ownership on the dead connection.
         if (
            $this->write($Socket) === false // @phpstan-ignore deadCode.unreachable
            || $Connection->status > self::STATUS_ESTABLISHED
            || $this->lingering > 0 // @phpstan-ignore greater.alwaysFalse
            || $this->rejected // @phpstan-ignore booleanOr.rightAlwaysFalse
         ) {
            self::$pipelining = false;
            self::$Relaying = null;
            $this->OffsetDecoder = null;
            return true;
         }

         // @ Recommendation #3: write deferred to event loop. A deferred
         //   write must NOT stop pipelining; only a close intent stops here.
         if ($this->closeAfterWrite) {
            self::$pipelining = false;
            self::$Relaying = null;
            $this->OffsetDecoder = null;
            $this->closeAfterWrite = false;
            if ($this->pendingBuffer !== '') {
               $this->closeAfterDrain = true;
            }
            else {
               $this->linger();
            }
            return true;
         }

         // @ Pipeline: process remaining requests in the same buffer
         $offset = $this->consumed;
         if (
            (Server::$Decoder !== null || Server::$Decoders !== [] || $this->Decoder !== null)
            && $offset > 0
            && $offset < $inputLength
         ) {
            self::$pipelineDepth = 1;

            while ($offset < $inputLength) {
               $Decoder = $this->Decoder ?? (
                  Server::$Decoders !== []
                     ? (Server::$Decoders[$Connection->listener] ?? Server::$Decoder)
                     : Server::$Decoder
               );
               if ($Decoder === null) {
                  break;
               }
               $remainingLength = $inputLength - $offset;

               $this->consumed = 0;
               $this->rejected = false;

               if ($this->OffsetDecoder === $Decoder) { // @phpstan-ignore identical.alwaysFalse (OffsetDecoder set via Closure::bind from offset-aware decoders)
                  self::$pipelineOffset = $offset;
                  $decoded = $Decoder->decode($this, $input, $inputLength);
                  self::$pipelineOffset = 0;
               }
               else {
                  $remaining = substr($input, $offset);
                  $decoded = $Decoder->decode($this, $remaining, $remainingLength);
               }

               if ($decoded !== States::Complete) {
                  if (
                     $this->gathered !== ''
                     && (
                        $this->flush($Socket) === false
                        || $Connection->status > self::STATUS_ESTABLISHED // @phpstan-ignore greater.alwaysFalse
                     )
                  ) {
                     self::$pipelining = false;
                     self::$Relaying = null;
                     self::$pipelineDepth = 0;
                     self::$pipelineOffset = 0;
                     $this->OffsetDecoder = null;
                     return true;
                  }

                  if ($decoded === States::Incomplete) {
                     // ? Incomplete framing keeps the edge re-arm (TCP urgent mark
                     //   mid-request; see `settle()`)
                     $this->drained = false;
                     if ($this->Decoder !== null && $this->carryStarted !== 0) { // @phpstan-ignore booleanAnd.alwaysFalse, notIdentical.alwaysFalse
                        $this->carryStarted = 0;
                        $this->carryDeadline = 0;
                        self::drop($Connection, false);
                     }
                     if (
                        $Decoder instanceof Feeding
                        && $this->consumed < $remainingLength
                     ) {
                        $Decoder->feed(substr($input, $offset + $this->consumed));
                        $this->consumed = $remainingLength;
                     }

                     $this->retain($input, $offset + $this->consumed, $inputLength);
                  }
                  break;
               }

               if ($this->ReclaimableDecoder !== null && $this->Decoder !== $this->ReclaimableDecoder) {
                  $this->ReclaimableDecoder = null;
                  $this->flags &= ~1;
               }

               if ($this->consumed <= 0 && $this->closeAfterWrite === false) { // @phpstan-ignore smallerOrEqual.alwaysTrue, booleanAnd.alwaysTrue, identical.alwaysTrue
                  self::$pipelining = false;
                  self::$Relaying = null;
                  self::$pipelineDepth = 0;
                  self::$pipelineOffset = 0;
                  $this->OffsetDecoder = null;
                  $this->Logger->log(
                     error: 'Pipelined decode completed without consuming bytes — closing connection.' . PHP_EOL
                  );
                  $Connection->close();
                  return true;
               }

               if ( // @phpstan-ignore deadCode.unreachable
                  $this->write($Socket) === false
                  || $Connection->status > self::STATUS_ESTABLISHED
                  || $this->lingering > 0
                  || $this->rejected
               ) {
                  self::$pipelining = false;
                  self::$Relaying = null;
                  self::$pipelineDepth = 0;
                  self::$pipelineOffset = 0;
                  $this->OffsetDecoder = null;
                  return true;
               }

               if ($this->closeAfterWrite) {
                  self::$pipelining = false;
                  self::$Relaying = null;
                  self::$pipelineDepth = 0;
                  self::$pipelineOffset = 0;
                  $this->OffsetDecoder = null;
                  $this->closeAfterWrite = false;
                  if ($this->pendingBuffer !== '') {
                     $this->closeAfterDrain = true;
                  }
                  else {
                     $this->linger();
                  }
                  return true;
               }

               self::$pipelineDepth++;
               $offset += $this->consumed;
            }
            self::$pipelineDepth = 0;
            self::$pipelineOffset = 0;
         }
         self::$pipelining = false;
         self::$Relaying = null;
         $this->OffsetDecoder = null;

         // @ End of the read: what is still held leaves in one write.
         $this->gathering = false;
         if ($this->gathered !== '') {
            $this->flush($Socket);
         }
      }
      catch (Throwable $Throwable) {
         self::$pipelining = false;
         self::$Relaying = null;
         self::$pipelineDepth = 0;
         self::$pipelineOffset = 0;
         $this->OffsetDecoder = null;
         $this->gathering = false;
         throw $Throwable;
      }

      return true;
   }
   /**
    * Retain the unconsumed tail of the current receive event as the
    * connection's carry, reassembled in front of the next read.
    *
    * Single compaction per event: when nothing was consumed the whole
    * input string is adopted by refcount (zero copy); `substr()` runs only
    * for a true mid-buffer tail. Callers skip retention on close intents —
    * a closing connection never revisits its bytes.
    *
    * @param string $input The full (possibly reassembled) event input
    * @param int $offset Total bytes consumed from `$input` by this event
    * @param int $length Length of `$input`
    */
   protected function retain (string $input, int $offset, int $length): void
   {
      // ? Everything consumed — nothing to carry.
      if ($offset >= $length) {
         if ($this->carry !== '') {
            $this->carry = '';
            $this->reconcile();
         }
         return;
      }

      // ? Memory cap: a peer that never completes a request cannot grow
      //   the carry unbounded (defense in depth — `Frame::parse` rejects
      //   oversized heads deterministically well below this). The new carry
      //   replaces the old one in the footprint.
      $bytes = $length - $offset;
      $retained = $this->measure();
      // ! A carry of half a read or more may be that read adopted whole,
      //   which keeps the read's full allocation (`measure()` alike)
      $carried = strlen($this->carry);
      $before = Buffers::weigh($carried >= intdiv(self::READ, 2) ? max($carried, self::READ) : $carried);
      $after = Buffers::weigh($bytes >= intdiv(self::READ, 2) ? max($bytes, self::READ) : $bytes);
      if (
         $retained === PHP_INT_MAX
         || $this->reserve($retained - $before + $after) === false
      ) {
         $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
         $this->carry = '';
         $this->carryStarted = 0;
         $this->carryDeadline = 0;
         self::drop($Connection, false);
         $this->reconcile();
         $Connection->close();
         return;
      }

      // :
      $this->carry = ($offset === 0) ? $input : substr($input, $offset);
   }
   // ---
   /**
    * Encode the response to the request just decoded and write it to the
    * client, through `writing()`.
    *
    * While `reading()` gathers a read that carries several pipelined
    * requests, the response may be held instead: when it is written whole,
    * the ordered writer owes nothing, no close is due and the connection is
    * established, its bytes join the gather and `true` is returned with
    * nothing written yet. The gather leaves in front of the next
    * `writing()` — at the latest when the read ends, or when the
    * connection closes first. A response that would take the gather past
    * `GATHER` bytes, or past `GATHER_NS` nanoseconds since its first byte
    * was held, is written at once, behind what is held (see `writing()`).
    * So is one that a write making no progress could not leave pending —
    * past `TCP_Server_CLI::$maxPendingBytes` or the worker budget, as
    * `defer()` admits it: its refusal closes the connection at once, and the
    * read stops before it decodes the requests after it.
    *
    * @param resource $Socket
    * @param int<0,max>|null $length The bytes of the encoded response to
    *        write, as the encoder reports them; `null` for all of it.
    *
    * @return bool `false` when the write failed and the connection was
    *         closed; `true` when the response was written, handed to the
    *         ordered writer or held by the gather.
    */
   public function write (&$Socket, null|int $length = null): bool
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      // !
      $Encoder = $this->Encoder ?? Server::$Encoder;
      if ($Encoder) { // @ Encode Application Data if exists
         $buffer = $Encoder::encode($this, $length);
      }
      else {
         /** @var string $buffer */
         $buffer = (SAPI::$Handler)(...$this->callbacks);
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      // ? Encoder/handler already closed, rejected or entered lingering close:
      //   never invoke writing() onto a STREAM_SHUT_WR or post-GOAWAY socket.
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         $this->gathering = false;

         return false;
      }
      if ($this->rejected || $this->lingering > 0) {
         $this->gathering = false;

         return true;
      }

      // ? Gathered write: a whole response of a pipelined read is held while
      //   the ordered writer owes nothing and no close is due, within the
      //   gather's byte and age bounds.
      if ($this->gathering) {
         $available = strlen($buffer);

         if (
            $available !== 0
            && ($length === null || $length === $available)
            && ! $this->closeAfterWrite
            && ! $this->closeAfterDrain
            && $Connection->status === self::STATUS_ESTABLISHED
            && $this->pendingBuffer === ''
            && $this->uploading === []
            && $this->pendingResponses === []
            && $this->stagedUploading === []
            && $this->directUploadRemaining === 0
            && ! $this->uploadAwaiting
            && ! $this->writeRegistered
            && strlen($this->gathered) + $available <= self::GATHER
            && (
               $this->gathered === ''
               || (int) hrtime(true) - $this->gatheredNS < self::GATHER_NS
            )
         ) {
            // ! Only bytes a stalled peer could still leave pending join: a
            //   response the caps would refuse is written now, and its
            //   refusal closes the connection before the read decodes on.
            //   Both caps with room for a whole gather admit it at once.
            if (
               Server::$maxPendingBytes >= self::GATHER_WEIGHT
               && Server::$maxWorkerPendingBytes - Server::$pendingBytes >= self::GATHER_WEIGHT
            ) {
               $admitted = true;
            }
            else {
               // ! What `defer()` would reserve for the held bytes and this
               //   response if a write of them made no progress: with nothing
               //   owed and the carry moved into this read's input, nothing
               //   else is measured, and nothing is reserved yet
               $wanted = Buffers::weigh(strlen($this->gathered) + $available);
               $availableBudget = $this->Accountant !== null
                  ? $this->Accountant->available
                  : max(0, Server::$maxWorkerPendingBytes - Server::$pendingBytes);
               $admitted = $wanted <= max(0, Server::$maxPendingBytes)
                  && $wanted <= $availableBudget;
            }

            // ?
            if ($admitted) {
               if ($this->gathered === '') {
                  $this->gatheredNS = (int) hrtime(true);
               }
               $this->gathered .= $buffer;
               $this->gatheredCount++;
               // ! Always-on, per response: the `expire()` activity signal,
               //   and the mark of an answered connection (`writes === 0` is
               //   the HTTP/2 prior-knowledge sniff and the shed filter).
               $Connection->writes++;
               if ($this->activeEpoch !== self::$epoch) {
                  $this->activeEpoch = self::$epoch;
                  self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
               }

               // :
               return true;
            }
         }
      }

      // ? Empty encode (e.g. a parked deferred/SSE/HTTP2 response) when the
      //   ordered writer is fully idle and nothing needs draining, closing,
      //   monitoring or resuming: skip writing() → drain() → reset().
      if (
         $buffer === ''
         && ($length === null || $length === 0)
         && $this->gathered === ''
         && ! $Connection->handshaking
         && $this->pendingBuffer === ''
         && $this->uploading === []
         && $this->pendingResponses === []
         && $this->stagedUploading === []
         && $this->directUploadRemaining === 0
         && ! $this->uploadAwaiting
         && ! $this->writeRegistered
         && $this->writeDeadlineNS === 0
         && $this->writeTimer === 0
         && $this->pendingSince === 0
         && ! $this->closeAfterDrain
         && $this->writtenTotal < $this->drainingAt
         && ! ($this->decoded instanceof Resuming)
         && (self::$relievingActive === false || isSet(self::$relieving[spl_object_id($this)]) === false)
      ) {
         return true;
      }

      // : Positional — named arguments dispatch zend_handle_named_arg() per
      //   call, and this is the per-request write boundary.
      return $this->writing($Socket, $length, $buffer);
   }
   /**
    * Write a response buffer to the client socket through the ordered
    * writer: at once when it owes nothing, behind what it owes otherwise —
    * a deferred suffix, a file body, queued responses — and an empty
    * `$buffer` resumes what it owes (the write-ready callback).
    *
    * What a gathered read holds (see `write()`) leaves first, in front of
    * `$buffer` and in the same write; `$length` still counts the bytes of
    * `$buffer` alone. Two cases write the held bytes apart: an empty
    * `$buffer` writes them alone, as owed output, and a `$buffer` larger
    * than the gather's bound follows them in a write of its own, uncopied.
    * The ordered writer's admission of `$buffer` — the reservation of a
    * file response, a `$length` past its bytes — runs first: a refusal
    * aborts the connection with the held bytes still gathered, so
    * `release()` sends them.
    *
    * @param resource $Socket
    * @param int<0,max>|null $length The bytes of `$buffer` to write; `null`
    *        for all of it.
    * @param string $buffer
    *
    * @return bool `false` when the write failed and the connection was
    *         closed; `true` when the bytes were written or handed to the
    *         ordered writer.
    */
   public function writing (&$Socket, null|int $length = null, #[SensitiveParameter] string $buffer = ''): bool
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      if ($Connection->handshaking) {
         // ! EVENT_WRITE is level-triggered when read is not registered (and
         //   re-armed on harvest when read is also registered on edge epoll).
         //   Keep it strictly one-shot during negotiation; read readiness remains
         //   registered for the next fragmented handshake record.
         //   Cleared through reset() so the watcher and its tracking flag can
         //   never disagree (audit M5).
         $this->reset($Socket);

         return $Connection->handshake() !== false;
      }

      // @ A held gather leaves first, in front of this buffer, in one send.
      //   It is released before that send, so a short write defers — and
      //   charges — only the unsent suffix, once.
      $enqueued = 0;
      if ($this->gathered !== '') {
         $enqueued = $this->gatheredCount + ($buffer !== '' ? 1 : 0);
         $this->gatheredCount = 0;
         // ? Nothing of its own (a resume, an encode that deferred): the
         //   gather is owed output, and the ordered writer's terminal drain
         //   still runs — reset, the pending close, `resume()`.
         if ($buffer === '' && ($length === null || $length === 0)) {
            $gather = $this->gathered;
            $this->gathered = '';

            $deferred = false;
            $result = $this->drain($Socket, null, $gather, strlen($gather), $deferred);
            if ($result && $deferred && $enqueued > 0) {
               $this->owedResponses += $enqueued;
            }

            return $result;
         }

         $available = strlen($buffer);

         // ? The ordered writer's admission runs before the gather joins
         //   this buffer: a refusal — a file response's reservation, a
         //   `$length` past its bytes — aborts with the held responses still
         //   owned by the gather, and `release()` sends them, as on a close.
         if (
            ($length !== null && $length > $available)
            || (
               ($this->uploading !== [] || $this->stagedUploading !== [])
               && $this->reserve($this->measure()) === false
            )
         ) {
            return $this->abort($Socket);
         }

         // ? A buffer past the gather's bound is not copied to join it: the
         //   held responses leave in a write of their own first — the writer
         //   owes nothing while a gather is held — and only an unsent part
         //   of them joins.
         if ($available > self::GATHER) {
            $gather = $this->gathered;
            try {
               $sent = @fwrite($Socket, $gather); // @phpstan-ignore-line
            }
            catch (Throwable) {
               $sent = false;
            }

            if ($sent === false) {
               $this->gathered = '';

               return $this->abort($Socket);
            }

            if ($sent > 0) {
               $this->writtenTotal += $sent;
               if ($this->largeWrite === false && $this->writtenTotal >= self::LARGE_WRITE_THRESHOLD) {
                  $this->largeWrite = true;
               }
            }
            $this->account($sent);
            if ($sent === strlen($gather)) {
               $this->gathered = '';
               $enqueued = 1;
            }
            else {
               $this->gathered = substr($gather, $sent);
            }
         }

         if ($this->gathered !== '') {
            $gather = $this->gathered;
            $this->gathered = '';

            if ($length !== null) {
               $length += strlen($gather);
            }
            $buffer = "{$gather}{$buffer}";
         }
      }

      $available = strlen($buffer);

      // @ Fast lane — the ordered writer is fully idle and this is a plain
      //   whole-buffer response: one fwrite, inline stats, zero state-machine
      //   bookkeeping. An engaged output owner, a prefix `$length` or a zero
      //   write falls through to the ordered writer below unchanged.
      //   Skipping the stall-deadline check is sound only while an idle gate
      //   implies no deadline: defer() installs `$writeDeadlineNS` exclusively
      //   with a non-empty `$pendingBuffer`, and only reset()/release() clear
      //   that pair — keep that coupling when editing either.
      if (
         $available !== 0
         && ($length === null || $length === $available)
         && $this->pendingBuffer === ''
         && $this->uploading === []
         && $this->pendingResponses === []
         && $this->stagedUploading === []
         && $this->directUploadRemaining === 0
         && ! $this->uploadAwaiting
         && ! $this->writeRegistered
      ) {
         try {
            $sent = @fwrite($Socket, $buffer, $available); // @phpstan-ignore-line
         }
         catch (Throwable) {
            $sent = false;
         }

         if ($sent === $available) {
            // ! Always-on: `expire()` activity signal (idle reaping).
            $Connection->writes++;
            if ($this->activeEpoch !== self::$epoch) {
               $this->activeEpoch = self::$epoch;
               self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
            }
            $written = ($this->writtenTotal += $sent);
            if ($this->largeWrite === false && $written >= self::LARGE_WRITE_THRESHOLD) {
               $this->largeWrite = true;
            }
            if (Connections::$stats) {
               Connections::$writes++;
               Connections::$written += $sent;
               Connections::$sent += $sent;
            }

            if ($this->closeAfterDrain) {
               $this->closeAfterDrain = false;
               $this->linger();
            }
            else if ($written >= $this->drainingAt && $this->monitor() === false) {
               return false;
            }

            // :
            return true;
         }
         if ($sent === false) {
            return $this->abort($Socket);
         }
         if ($sent > 0) {
            // ! Latch `$largeWrite` BEFORE `defer()`/`abort()` so pending-budget
            //   refusal after a multi-hundred-KiB short write never loses the latch (H-HSC-32).
            $this->writtenTotal += $sent;
            if ($this->largeWrite === false && $this->writtenTotal >= self::LARGE_WRITE_THRESHOLD) {
               $this->largeWrite = true;
            }
            // ? Short write: the unsent suffix moves to EVENT_WRITE ownership.
            //   A refused suffix never reaches `pendingBuffer`, so release()
            //   cannot see that the wire stops inside this buffer.
            if ($this->defer($Socket, substr($buffer, $sent)) === false) {
               $this->truncated = true;

               return $this->abort($Socket);
            }

            $this->owedResponses += $enqueued > 0 ? $enqueued : 1;
            $this->account($sent);
            return true;
         }
         // ? Zero write: the ordered writer retries below — on TLS once more,
         //   to tell a failed session from a full socket.
      }

      // :
      if ($enqueued === 0 && $buffer !== '') {
         $enqueued = 1;
      }
      $deferred = false;
      $result = $this->drain($Socket, $length, $buffer, $available, $deferred);
      if ($result && $deferred && $enqueued > 0) {
         $this->owedResponses += $enqueued;
      }

      return $result;
   }
   /**
    * Write the responses a gathered read holds, in one send, as a buffer of
    * their own: through the fast lane while the ordered writer owes nothing
    * — as the last response of a read always left — and behind what it owes
    * otherwise. An empty buffer would resume the ordered writer instead
    * (`writing()`), which only an output owner the writer drained needs.
    *
    * @param resource $Socket
    */
   private function flush (&$Socket): bool
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $gather = $this->gathered;
      $count = $this->gatheredCount;
      $this->gathered = '';
      $this->gatheredCount = 0;

      if ($Connection->handshaking) {
         $this->reset($Socket);

         return $Connection->handshake() !== false;
      }

      $available = strlen($gather);
      if (
         $available !== 0
         && $this->pendingBuffer === ''
         && $this->uploading === []
         && $this->pendingResponses === []
         && $this->stagedUploading === []
         && $this->directUploadRemaining === 0
         && ! $this->uploadAwaiting
         && ! $this->writeRegistered
      ) {
         try {
            $sent = @fwrite($Socket, $gather, $available); // @phpstan-ignore-line
         }
         catch (Throwable) {
            $sent = false;
         }

         if ($sent === $available) {
            $Connection->writes++;
            if ($this->activeEpoch !== self::$epoch) {
               $this->activeEpoch = self::$epoch;
               self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
            }
            $written = ($this->writtenTotal += $sent);
            if ($this->largeWrite === false && $written >= self::LARGE_WRITE_THRESHOLD) {
               $this->largeWrite = true;
            }
            if (Connections::$stats) {
               Connections::$writes++;
               Connections::$written += $sent;
               Connections::$sent += $sent;
            }

            if ($this->closeAfterDrain) {
               $this->closeAfterDrain = false;
               $this->linger();
            }
            else if ($written >= $this->drainingAt && $this->monitor() === false) {
               return false;
            }

            return true;
         }
         if ($sent === false) {
            return $this->abort($Socket);
         }
         if ($sent > 0) {
            $this->writtenTotal += $sent;
            if ($this->largeWrite === false && $this->writtenTotal >= self::LARGE_WRITE_THRESHOLD) {
               $this->largeWrite = true;
            }
            if ($this->defer($Socket, substr($gather, $sent)) === false) {
               $this->truncated = true;

               return $this->abort($Socket);
            }

            $this->owedResponses += $count > 0 ? $count : 1;
            $this->account($sent);
            return true;
         }
      }

      // :
      $deferred = false;
      $result = $this->drain($Socket, null, $gather, $available, $deferred);
      if ($result && $deferred && $count > 0) {
         $this->owedResponses += $count;
      }

      return $result;
   }
   /**
    * Run the ordered writer for backpressure, uploads and response queues.
    *
    * The public hot path enters here when its eligibility gate does not finish
    * the complete-buffer write. Keeping the state machine intact in this cold
    * frame preserves its single ordering and accounting authority without
    * widening the ordinary response trace.
    *
    * @param resource $Socket
    * @param int<0,max>|null $length
    */
   private function drain (
      &$Socket,
      null|int $length,
      #[SensitiveParameter] string &$buffer,
      int $available,
      bool &$deferred = false
   ): bool
   {

      // @ Raw::encode() installs file-response metadata directly on the
      //   Package immediately before writing(). A queued/staged upload makes
      //   the plain fast lane above ineligible, so admission here still runs
      //   before any slow-writer socket operation or ownership transfer.
      if (
         ($this->uploading !== [] || $this->stagedUploading !== [])
         && $this->reserve($this->measure()) === false
      ) {
         return $this->abort($Socket);
      }

      // @ `$length` is a public prefix contract used by direct transport
      //   callers. Preserve it explicitly, while rejecting impossible values
      //   instead of asking fwrite() to read past the supplied string.
      if ($length !== null) {
         if ($length > $available) {
            return $this->abort($Socket);
         }
         if ($length < $available) {
            $buffer = substr($buffer, 0, $length);
         }
      }

      // ! One ordered nonblocking writer owns every HTTP/1 response segment:
      //   the current in-memory slice, the unread tail of an active file, and
      //   later response heads. A later head can never enter the advertised
      //   body of the active file; it stays in `$pendingResponses` until the
      //   file cursor reaches the end of every part and padding phase.
      if (
         $this->writeDeadlineNS > 0
         && (int) hrtime(true) >= $this->writeDeadlineNS
      ) {
         return $this->abort($Socket);
      }

      $this->outputFailed = false;
      $this->uploadClosing = false;

      // @ Raw::encode() installs the first file queue before returning its
      //   response head. That head owns the queue. Later streamed responses
      //   stage their files separately and are queued as one ordered job.
      $ownsUpload = $buffer !== '' && $this->uploadAwaiting;
      $uploads = [];
      if ($ownsUpload) {
         $this->uploadAwaiting = false;
      }
      else {
         $uploads = $this->stagedUploading;
         $this->stagedUploading = [];
      }

      if ($buffer !== '' && ! $ownsUpload) {
         $busy = $this->pendingBuffer !== ''
            || $this->uploading !== []
            || $this->directUploadRemaining > 0
            || $this->pendingResponses !== [];

         // Preserve the established normal-response pipeline contract:
         // without a file boundary, contiguous deferred responses share one
         // pendingBuffer. A file-associated response must remain a separate
         // job so its head precedes its own file bytes.
         if (
            $this->pendingBuffer !== ''
            && $this->uploading === []
            && $this->directUploadRemaining === 0
            && $this->pendingResponses === []
            && $uploads === []
         ) {
            // ! The joined string replaces the pending one in the footprint.
            $bytes = strlen($this->pendingBuffer) - $this->pendingOffset + strlen($buffer);
            $retained = $this->measure();
            if ($retained === PHP_INT_MAX) {
               return $this->abort($Socket);
            }
            $needed = $retained - Buffers::weigh(strlen($this->pendingBuffer)) + Buffers::weigh($bytes);
            $reserved = $this->reserve($needed);
            if (
               $reserved === false
               && ($needed <= ($this->Accountant !== null ? $this->Accountant->retained : 0) || $needed <= max(0, Server::$maxPendingBytes))
               && $this->rescue($Socket)
            ) {
               $retained = $this->measure();
               if ($retained === PHP_INT_MAX) {
                  return $this->abort($Socket);
               }
               $needed = $retained - Buffers::weigh(strlen($this->pendingBuffer)) + Buffers::weigh($bytes);
               $reserved = $this->reserve($needed);
            }
            if ($reserved === false) {
               return $this->abort($Socket);
            }

            $pending = $this->pendingOffset === 0
               ? $this->pendingBuffer
               : substr($this->pendingBuffer, $this->pendingOffset);
            $this->pendingBuffer = $pending . $buffer;
            $this->pendingOffset = 0;
            $buffer = '';
         }
         else if ($busy) {
            if ($this->queue($Socket, $buffer, $uploads) === false) {
               return false;
            }
            $buffer = '';
         }
         else if ($uploads !== []) {
            $this->uploading = $uploads;
            $this->uploadCloseRequested = false;
         }
      }

      // @ Resume the exact already-read slice first. Clear its owner before
      //   transmitting so a new stall can atomically install only the new
      //   unsent suffix.
      $resuming = $this->pendingBuffer !== '';
      if ($resuming) {
         $buffer = $this->pendingOffset === 0
            ? $this->pendingBuffer
            : substr($this->pendingBuffer, $this->pendingOffset);
         $this->pendingBuffer = '';
         $this->pendingOffset = 0;
      }

      $written = 0;

      while (true) {
         if ($buffer !== '') {
            $sent = 0;
            $complete = $this->transmit($Socket, $buffer, $sent);
            if ($complete === false) {
               $this->account($written + $sent);
               return $this->abort($Socket);
            }
            $written += $sent;
            $buffer = '';

            if ($complete === null) {
               $deferred = true;
               $this->account($written);
               return true;
            }
         }

         // @ Direct upload() callers use the same disk-tail invariant as
         //   managed HTTP file responses. The pending slice drains first;
         //   only then may this retained handler produce its next chunk.
         if ($this->directUploadRemaining > 0) {
            if (
               ! is_resource($this->directUploadHandler)
               || $this->directUploadRate <= 0
            ) {
               $this->account($written);
               return $this->abort($Socket);
            }

            $Result = $this->pump(
               $Socket,
               $this->directUploadHandler,
               $this->directUploadRate,
               $this->directUploadRemaining
            );
            $read = $Result['read'];
            $written += $Result['written'];

            if (
               $Result['success'] === false
               || $read < 0
               || $read > $this->directUploadRemaining
            ) {
               $this->account($written);
               return $this->abort($Socket);
            }

            $this->directUploadRemaining -= $read;
            if ($Result['deferred']) {
               $deferred = true;
               $this->account($written);
               return true;
            }
            if ($this->directUploadRemaining !== 0) {
               $this->account($written);
               return $this->abort($Socket);
            }

            $this->directUploadHandler = null;
            $this->directUploadRate = 0;
         }

         // @ A drained in-memory file slice is not a completed upload. Resume
         //   the retained descriptor/cursor before selecting any later job.
         if ($this->uploading !== []) {
            $written += $this->uploading($Socket);

            if ($this->outputFailed) { // @phpstan-ignore-line (set by uploading())
               $this->account($written);
               return false;
            }
            if ($this->pendingBuffer !== '') { // @phpstan-ignore-line (set by uploading())
               $deferred = true;
               $this->account($written);
               return true;
            }
            if ($this->uploadClosing) { // @phpstan-ignore-line (set by uploading())
               break;
            }
         }

         if ($this->pendingResponses === []) {
            break;
         }

         $key = array_key_first($this->pendingResponses);
         $Response = $this->pendingResponses[$key];
         unset($this->pendingResponses[$key]);

         $buffer = $Response['buffer'];
         $this->uploading = $Response['uploads'];
         $this->uploadCloseRequested = false;
      }

      // @ Only the terminal drain drops EVENT_WRITE/deadline. File cursor and
      //   response jobs are both empty here (or close=true discarded them).
      $wasPending = $this->pendingSince !== 0;
      $carry = null;
      if (
         $wasPending
         && $this->largeWrite
         && $written < self::WRITE_PROGRESS_QUANTUM
         && $this->pendingProgress < self::WRITE_PROGRESS_QUANTUM
      ) {
         // ? Carry the active stall epoch and write deadline into `$Draining`
         //   so `< 16 KiB` `$Writing <-> $Draining` oscillation cannot reset
         //   stall clocks or `maxWriteWallTime` (`SEC-R8-3`).
         $carry = [
            $this->pendingSince,
            $this->pendingSinceNS,
            max(0, $this->writtenTotal - $this->pendingProgress),
            $this->writeDeadlineNS,
         ];
      }
      $this->reset($Socket);
      $this->account($written);

      if ($this->closeAfterDrain) {
         $this->closeAfterDrain = false;
         $this->uploadClosing = false;
         $this->linger();
      }
      else {
         if (
            $this->drainingAt !== PHP_INT_MAX
            && (
               ($wasPending && $this->largeWrite)
               || $this->writtenTotal >= $this->drainingAt
            )
            && $this->monitor($carry) === false
         ) {
            return false;
         }
         $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
         if (
            $this->decoded instanceof Resuming
            && $this->idle
            && $this->lingering === 0
            && $this->closeAfterDrain === false // @phpstan-ignore identical.alwaysTrue
            && (
               $Connection === null
               || $Connection->status <= self::STATUS_ESTABLISHED
            )
         ) {
            // @ A protocol-local tail (HTTP/2 DATA) may have intentionally
            //   stopped materializing while this writer owned the previous
            //   bounded slice. Resume only after every transport owner drained.
            $this->decoded->resume();
         }
      }

      return true;
   }
   /**
    * Transmit one owned in-memory slice.
    *
    * A zero or short write transfers ownership of the unsent suffix to
    * pendingBuffer and returns successfully; false means an unrecoverable
    * transport/event-registration failure — a failed TLS write included,
    * which PHP reports as a zero-byte write. A failed TLS write is told from
    * a full socket by the warning its retry raises, caught by a handler of
    * its own whatever the application's handler returns, or by a peer
    * already gone.
    *
    * @param resource $Socket
    */
   protected function transmit (&$Socket, #[SensitiveParameter] string $buffer, int &$written): null|bool
   {
      $written = 0;

      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      $length = strlen($buffer);
      if ($length === 0) {
         return true;
      }

      try {
         $sent = @fwrite($Socket, $buffer, $length); // @phpstan-ignore-line
      }
      catch (Throwable) {
         $sent = false;
      }
      // ? A TLS stream returns 0 both for a full socket (`WANT_WRITE`) and
      //   for a failed `SSL_write()` — a reset peer, a fatal record or
      //   alert — where plain TCP returns false. A failed session fails
      //   again, with a warning: write once more under a handler of its own
      //   (an application handler that does not return false would keep PHP
      //   from recording it), so a write that makes progress never pays for
      //   telling the two apart.
      if ($sent === 0 && ($this->Peer ?? ($this instanceof Connection ? $this : $this->Connection))->encrypted) {
         $failed = false;
         set_error_handler(static function () use (&$failed): bool {
            $failed = true;

            return true;
         });
         try {
            $sent = @fwrite($Socket, $buffer, $length); // @phpstan-ignore-line
         }
         catch (Throwable) {
            $sent = false;
         }
         finally {
            restore_error_handler();
         }
         // ? A failed write never recovers: a dead TLS session parked behind
         //   the write watcher would spin the worker on a socket that stays
         //   writable until the write deadline. Fail as plain TCP does. The
         //   failure warns, except after a reset on OpenSSL 3.0, where only
         //   the lost peer tells it from a full socket.
         if (
            $sent === 0
            && ($failed || @stream_socket_get_name($Socket, true) === false)
         ) {
            $sent = false;
         }
      }

      if ($sent === false) {
         return false;
      }

      $written = $sent;
      if ($sent > 0) {
         $this->writtenTotal += $sent;
         if ($this->largeWrite === false && $this->writtenTotal >= self::LARGE_WRITE_THRESHOLD) {
            $this->largeWrite = true;
         }
      }
      if ($sent < $length) {
         $wasPending = $this->pendingSince > 0;
         // ? A refused suffix never reaches `pendingBuffer`: record the cut
         //   here, before the caller's abort() releases the empty queues.
         if ($this->defer($Socket, substr($buffer, $sent)) === false) {
            $this->truncated = true;

            return false;
         }
         // @ Advance stall progress only for subsequent deferred drains,
         //   requiring `WRITE_PROGRESS_QUANTUM` bytes before refreshing
         //   `$pendingSince` (spares real downloads while evicting 1 B/s slow-reads).
         if ($wasPending && $sent > 0) {
            $this->advance($sent);
         }

         return null;
      }

      if ($this->pendingSince > 0) {
         $this->advance($sent);
      }

      return true;
   }
   /** Advance deferred write progress and refresh `$pendingSince` per quantum. */
   private function advance (int $bytes): void
   {
      // ! Keep `$pendingProgress` monotonic across the deferred spell so terminal
      //   `drain()` carries `writeDeadlineNS` ONLY when total progress stayed
      //   below `WRITE_PROGRESS_QUANTUM` (never chaining a completed response's
      //   deadline onto subsequent keep-alive/HTTP/2 responses, `SEC-R9-1`).
      $before = intdiv($this->pendingProgress, self::WRITE_PROGRESS_QUANTUM);
      $this->pendingProgress = ($bytes > 0 && $this->pendingProgress > PHP_INT_MAX - $bytes)
         ? PHP_INT_MAX
         : $this->pendingProgress + $bytes;
      if (intdiv($this->pendingProgress, self::WRITE_PROGRESS_QUANTUM) > $before) {
         $this->pendingSince = time();
         $this->pendingSinceNS = (int) hrtime(true);
      }
   }
   /**
    * Transfer an unsent in-memory suffix to EVENT_WRITE ownership.
    *
    * @param resource $Socket
    */
   protected function defer (&$Socket, #[SensitiveParameter] string $buffer): bool
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      if ($buffer === '') {
         return true;
      }

      $pending = $this->pendingBuffer === ''
         ? ''
         : (
            $this->pendingOffset === 0
               ? $this->pendingBuffer
               : substr($this->pendingBuffer, $this->pendingOffset)
         );
      // ! The joined string replaces the pending one in the footprint.
      $bytes = strlen($pending) + strlen($buffer);
      $retained = $this->measure();
      if ($retained === PHP_INT_MAX) {
         return false;
      }
      $needed = $retained - Buffers::weigh(strlen($this->pendingBuffer)) + Buffers::weigh($bytes);
      $reserved = $this->reserve($needed);
      if (
         $reserved === false
         && ($needed <= ($this->Accountant !== null ? $this->Accountant->retained : 0) || $needed <= max(0, Server::$maxPendingBytes))
         && $this->rescue($Socket)
      ) {
         $retained = $this->measure();
         if ($retained === PHP_INT_MAX) {
            return false;
         }
         $needed = $retained - Buffers::weigh(strlen($this->pendingBuffer)) + Buffers::weigh($bytes);
         $reserved = $this->reserve($needed);
      }
      if ($reserved === false) {
         return false;
      }

      $this->pendingBuffer = $pending . $buffer;
      $this->pendingOffset = 0;
      $carryDeadlineNS = 0;
      if ($this->pendingSince === 0) {
         // ? Never drop an existing `$Draining` or large-write monitoring obligation
         //   across `$Writing -> drain()` (H-HSC-37): `defer()` only runs after
         //   kernel `SO_SNDBUF` filled (`EAGAIN`), so terminal drain must re-enroll
         //   even when the final deferred tail is `< 4 KiB`.
         if (
            $this->drainingAt === PHP_INT_MAX
            || $this->writtenTotal >= $this->drainingAt
            || $this->largeWrite
         ) {
            $this->drainingAt = $this->writtenTotal;
         }
         else {
            $this->drainingAt = min($this->drainingAt, $this->writtenTotal + self::KERNEL_WRITE_TRACK);
         }
         $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
         $carried = $Connection !== null
            ? self::track($Connection, true)
            : null;
         if (
            $carried !== null
            && $carried[0] > 0
            && ($this->writtenTotal - $carried[2]) < self::WRITE_PROGRESS_QUANTUM
         ) {
            // ? Preserve the prior `$Draining` / `$Writing` stall epoch and wall
            //   deadline across `< 16 KiB` oscillation (`SEC-R8-3`).
            $this->pendingSince = $carried[0];
            $this->pendingSinceNS = $carried[1];
            $this->pendingProgress = max(0, $this->writtenTotal - $carried[2]);
            $carryDeadlineNS = $carried[3];
         }
         else {
            $this->pendingSince = time();
            $this->pendingSinceNS = (int) hrtime(true);
            $this->pendingProgress = 0;
         }
      }
      $fresh = $this->writeDeadlineNS === 0;
      if ($fresh) {
         if ($carryDeadlineNS > 0) {
            $this->writeDeadlineNS = $carryDeadlineNS;
            $remainingNS = max(0, $carryDeadlineNS - (int) hrtime(true));
            $this->pendingDeadline = microtime(true) + ($remainingNS / 1_000_000_000);
         }
         else {
            $this->pendingDeadline = microtime(true) + (float) Server::$maxWriteWallTime;

            $nowNS = (int) hrtime(true);
            $seconds = max(0, Server::$maxWriteWallTime);
            $maximumSeconds = intdiv(PHP_INT_MAX - $nowNS, 1_000_000_000);
            $this->writeDeadlineNS = $seconds > $maximumSeconds
               ? PHP_INT_MAX
               : $nowNS + ($seconds * 1_000_000_000);
         }
      }

      $Event = isset(Server::$Event) ? Server::$Event : null;
      if (! $this->writeRegistered && $Event !== null) {
         try {
            $registered = $Event->add(
               $Socket,
               $Event::EVENT_WRITE,
               $this
            );
         }
         catch (Throwable) {
            $registered = false;
         }

         if ($registered === false) {
            return false;
         }
         $this->writeRegistered = true;
      }

      if ($fresh && $Event !== null) {
         // ! The readiness watcher cannot enforce a deadline while a peer
         //   remains permanently non-writable. Register an independent
         //   monotonic one-shot for this exact pending-output generation.
         $deadlineNS = $this->writeDeadlineNS;
         $Token = new \stdClass;

         $this->WriteEvent = $Event;
         $this->WriteToken = $Token;
         try {
            $timer = $Event->defer(
               $deadlineNS,
               function () use ($Socket, $Token, $Event, $deadlineNS): void {
                  if (
                     $this->WriteToken !== $Token
                     || $this->WriteEvent !== $Event
                     || $this->writeDeadlineNS !== $deadlineNS
                     || $this->writeTimer < 1
                     || $this->pendingBuffer === ''
                  ) {
                     return;
                  }

                  // @ Select removes a one-shot before invoking it. Invalidate
                  //   local ownership before abort() reaches reset()/close().
                  $this->writeTimer = 0;
                  $this->WriteEvent = null;
                  $this->WriteToken = null;
                  $CallbackSocket = $Socket;
                  $this->abort($CallbackSocket);
               }
            );
         }
         catch (Throwable) {
            $timer = 0;
         }

         if ($timer < 1) {
            $this->WriteEvent = null;
            $this->WriteToken = null;

            return false;
         }
         $this->writeTimer = $timer;
      }

      return true;
   }
   /**
    * Queue a later response and its file descriptors behind the current body.
    *
    * @param resource $Socket
    * @param array<int, array<string, mixed>> $uploads
    */
   protected function queue (&$Socket, #[SensitiveParameter] string $buffer, array $uploads): bool
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return false;
         }
      }

      $bytes = Buffers::weigh(strlen($buffer));
      $uploadBytes = $this->weigh($uploads);
      $bytes = $uploadBytes > PHP_INT_MAX - $bytes
         ? PHP_INT_MAX
         : $bytes + $uploadBytes;
      $retained = $this->measure();
      if ($bytes > PHP_INT_MAX - $retained) {
         $this->abort($Socket);
         return false;
      }
      $needed = $retained + $bytes;
      $reserved = $this->reserve($needed);
      if (
         $reserved === false
         && ($needed <= ($this->Accountant !== null ? $this->Accountant->retained : 0) || $needed <= max(0, Server::$maxPendingBytes))
         && $this->rescue($Socket)
      ) {
         $retained = $this->measure();
         if ($bytes > PHP_INT_MAX - $retained) {
            $this->abort($Socket);
            return false;
         }
         $reserved = $this->reserve($retained + $bytes);
      }
      if ($reserved === false) {
         $this->abort($Socket);
         return false;
      }

      $this->pendingResponses[] = [
         'buffer' => $buffer,
         'uploads' => $uploads,
      ];

      return true;
   }
   /**
    * Measure the allocator footprint of every persistent string owned by
    * this Package — `Buffers::weigh()` of each, summed.
    *
    * The pending buffer is weighed whole: a send offset into it does not
    * shrink its allocation.
    */
   protected function measure (): int
   {
      // ! A carry of half a read or more may be that read adopted whole
      $carried = strlen($this->carry);
      $bytes = Buffers::weigh($carried >= intdiv(self::READ, 2) ? max($carried, self::READ) : $carried)
         + Buffers::weigh(strlen($this->pendingBuffer));

      foreach ($this->pendingResponses as $Response) {
         $bufferBytes = Buffers::weigh(strlen($Response['buffer']));
         if ($bufferBytes > PHP_INT_MAX - $bytes) {
            return PHP_INT_MAX;
         }
         $bytes += $bufferBytes;

         $uploadBytes = $this->weigh($Response['uploads']);
         if ($uploadBytes > PHP_INT_MAX - $bytes) {
            return PHP_INT_MAX;
         }
         $bytes += $uploadBytes;
      }

      foreach ([$this->uploading, $this->stagedUploading] as $uploads) {
         $uploadBytes = $this->weigh($uploads);
         if ($uploadBytes > PHP_INT_MAX - $bytes) {
            return PHP_INT_MAX;
         }
         $bytes += $uploadBytes;
      }

      return $bytes;
   }
   /**
    * Normalize a queued file identity into the transport comparison shape.
    *
    * The producer names the fields after the HTTP concepts they describe;
    * `fstat()`/`lstat()` name them after the struct. Translating in one place
    * keeps a direct `!==` honest — comparing the two shapes as they stand
    * would never match, and a never-matching check is the same as no check.
    *
    * Fails closed on anything malformed, exactly as `Encoder_HTTP2::queue()`
    * does with the same six fields.
    *
    * @return null|array{dev:int,ino:int,mode:int,size:int,mtime:int,ctime:int}
    */
   protected static function identify (mixed $identity): null|array
   {
      // ?
      if (! is_array($identity)) {
         return null;
      }

      // !
      $device = $identity['device'] ?? null;
      $inode = $identity['inode'] ?? null;
      $mode = $identity['mode'] ?? null;
      $size = $identity['size'] ?? null;
      $modified = $identity['modified'] ?? null;
      $changed = $identity['changed'] ?? null;

      // ?
      if (
         ! is_int($device)
         || ! is_int($inode)
         || ! is_int($mode)
         || ! is_int($size)
         || ! is_int($modified)
         || ! is_int($changed)
      ) {
         return null;
      }

      // :
      return [
         'dev' => $device,
         'ino' => $inode,
         'mode' => $mode,
         'size' => $size,
         'mtime' => $modified,
         'ctime' => $changed,
      ];
   }
   /**
    * Name the identity fields that stopped a file response, for the log line.
    *
    * A refused reopen is otherwise indistinguishable from a redeploy, a log
    * rotation and an attack — every transport failure path here is silent, so
    * without this an operator sees only an intermittent truncated download.
    *
    * @param array<string,int> $expected
    * @param array<string,int> $found
    */
   protected static function diverge (array $expected, array $found): string
   {
      $fields = [];

      // @@
      foreach ($expected as $field => $value) {
         if (($found[$field] ?? null) !== $value) {
            $fields[] = $field;
         }
      }

      // ?:
      if ($fields === []) {
         return 'not a regular file';
      }

      // :
      return implode(', ', $fields) . ' changed';
   }
   /**
    * Weigh in-memory output strings retained by file-response metadata, at
    * their allocator footprint (`Buffers::weigh()` of each).
    *
    * Disk-backed ranges are excluded. Multipart prepend/append strings are
    * resident output and remain charged until their owning pad is cleared.
    *
    * @param array<int, mixed> $uploads
    */
   protected function weigh (array $uploads): int
   {
      $bytes = 0;

      foreach ($uploads as $queued) {
         if (! is_array($queued)) {
            continue;
         }
         $pads = $queued['pads'] ?? [];
         if (! is_array($pads)) {
            continue;
         }

         foreach ($pads as $pad) {
            if (! is_array($pad)) {
               continue;
            }
            foreach (['prepend', 'append'] as $key) {
               $value = $pad[$key] ?? null;
               if (! is_string($value)) {
                  continue;
               }

               $length = Buffers::weigh(strlen($value));
               if ($length > PHP_INT_MAX - $bytes) {
                  return PHP_INT_MAX;
               }
               $bytes += $length;
            }
         }
      }

      return $bytes;
   }
   /**
    * Reserve an absolute Package footprint against both byte ceilings: the
    * per-connection `maxPendingBytes` and the worker memory budget.
    */
   protected function reserve (int $bytes): bool
   {
      $wanted = max(0, $bytes);
      if ($wanted === 0 && $this->Accountant === null) {
         return true;
      }

      $retained = $this->Accountant !== null ? $this->Accountant->retained : 0;
      if (
         $wanted > $retained
         && $wanted > max(0, Server::$maxPendingBytes)
      ) {
         return false;
      }

      return ($this->Accountant ??= new Buffers)->reserve($wanted);
   }
   /**
    * Reconcile the lazy transport `Buffers` token to `measure()` without
    * allocating a `Buffers` instance when nothing is retained.
    */
   private function reconcile (): void
   {
      if (
         $this->Accountant === null
         && $this->carry === ''
         && $this->pendingBuffer === ''
         && $this->pendingResponses === []
         && (isSet($this->uploading) === false || $this->uploading === []) // @phpstan-ignore isset.initializedProperty (constructor-bypass fixtures)
         && $this->stagedUploading === []
      ) {
         return;
      }

      $measured = $this->measure();
      if ($measured > 0) {
         ($this->Accountant ??= new Buffers)->reserve($measured);
      }
      else if ($this->Accountant !== null) {
         $this->Accountant->release();
      }
   }
   /**
    * Account one successful write batch.
    */
   protected function account (int $written): void
   {
      if ($written <= 0) {
         return;
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      // ! Always-on: this is the expire() activity signal.
      $Connection->writes++;
      if (
         $this->activeEpoch !== self::$epoch
         && isSet($Connection->status) // @phpstan-ignore isset.initializedProperty (test doubles may bypass constructor)
         && $Connection->status <= self::STATUS_ESTABLISHED
      ) {
         $this->activeEpoch = self::$epoch;
         self::$active[spl_object_id($Connection)] = $Connection->id ?? 0; // @phpstan-ignore nullCoalesce.initializedProperty (test doubles may bypass constructor)
      }
      if (Connections::$stats) {
         Connections::$writes++;
         Connections::$written += $written;
         Connections::$sent += $written;
      }
   }
   /**
    * Fail closed and release every output owner.
    *
    * @param resource $Socket
    */
   protected function abort (&$Socket): false
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $abortive = $this->largeWrite
         || $this->pendingBuffer !== ''
         || ($this->writtenTotal + strlen($this->gathered)) >= self::LARGE_WRITE_THRESHOLD;
      if ($abortive) {
         // ? Skip flushing gathered bytes onto a socket that is about to `RST`.
         $this->gathered = '';
         $this->gathering = false;
         $this->gatheredCount = 0;
      }
      $this->release();
      $this->uploading = [];
      $this->stagedUploading = [];
      $this->pendingResponses = [];
      $this->uploadAwaiting = false;
      $this->uploadClosing = false;
      $this->uploadCloseRequested = false;
      $this->closeAfterDrain = false;
      $this->outputFailed = true;
      $this->reset($Socket);
      if ($abortive) {
         self::sever($Connection);
      }
      else {
         $Connection->close();
      }

      return false;
   }
   /**
    * Release every persistent transport owner held by this Package.
    */
   protected function release (): void
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);

      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;
            $this->truncated = true;
         }
      }

      if ($this->activeEpoch === self::$epoch && $Connection !== null) {
         unset(self::$active[spl_object_id($Connection)]);
      }
      $this->activeEpoch = 0;

      $this->disarm();

      // ! End the lingering: its deadline timer has no connection left to close.
      $wasLingering = $this->lingering > 0 || $this->lingeringSinceNS !== 0;
      $this->lingering = 0;
      $this->lingeringSinceNS = 0;
      $this->lingerQueued = -1;
      if ($wasLingering && $Connection !== null) {
         self::drop($Connection, true);
      }
      $timer = $this->lingerTimer;
      $Event = $this->LingerEvent;
      $this->lingerTimer = 0;
      $this->LingerEvent = null;
      if ($timer > 0 && $Event !== null) {
         try {
            $Event->cancel($timer);
         }
         catch (Throwable) {}
      }

      // ? Responses still gathered by a read the connection closes in (a
      //   decoder that closes it, the zero-progress guard, a `transfer()`
      //   that throws). A held gather implies an idle writer — nothing owed,
      //   no TLS record half sent — so one best-effort write sends it, and a
      //   short one leaves the wire mid-response.
      $this->gathering = false;
      $this->gatheredCount = 0;
      if ($this->gathered !== '') {
         $gather = $this->gathered;
         $this->gathered = '';

         $Target = $Connection ?? $this->Connection;
         $Socket = $Target->Socket;
         $sent = 0;
         if (is_resource($Socket)) {
            try {
               $sent = (int) @fwrite($Socket, $gather);
            }
            catch (Throwable) {
               $sent = 0;
            }
         }

         if ($sent > 0) {
            $Target->writes++;
            if (Connections::$stats) {
               Connections::$writes++;
               Connections::$written += $sent;
               Connections::$sent += $sent;
            }
         }
         if ($sent < strlen($gather)) {
            $this->truncated = true;
         }
      }

      // ? Record abandoned output before discarding it, so teardown paths
      //   that still run after this release (`Connection::close()` invokes
      //   Disconnecting decoders later) can refuse to write on a wire that
      //   ends mid-segment. `$uploading` has no default — constructor-bypass
      //   fixtures reach this via __destruct() with it uninitialized.
      if (
         $this->pendingBuffer !== ''
         || (isset($this->uploading) && $this->uploading !== []) // @phpstan-ignore isset.initializedProperty
         || $this->pendingResponses !== []
         || $this->directUploadRemaining > 0
      ) {
         $this->truncated = true;
      }

      // upload() does not own its caller-supplied handler. Dropping this
      // reference lets the caller's lifecycle decide when to close it while
      // ensuring a closed Connection cannot pin it until cycle collection.
      $this->directUploadHandler = null;
      $this->directUploadRate = 0;
      $this->directUploadRemaining = 0;

      $wasPending = $this->pendingSince !== 0;
      $wasDraining = $this->drainingAt === PHP_INT_MAX;
      $this->pendingBuffer = '';
      $this->pendingOffset = 0;
      $this->pendingDeadline = 0.0;
      $this->pendingSince = 0;
      $this->pendingSinceNS = 0;
      $this->pendingProgress = 0;
      $this->drainingAt = self::KERNEL_WRITE_TRACK;
      if ($wasPending && $Connection !== null) {
         self::untrack($Connection, true);
      }
      if ($wasDraining && $Connection !== null) {
         self::untrack($Connection, false);
      }
      $this->writeDeadlineNS = 0;
      $this->owedResponses = 0;
      $this->pendingResponses = [];
      $this->uploading = [];
      $this->stagedUploading = [];
      $this->uploadAwaiting = false;
      $this->uploadClosing = false;
      $this->uploadCloseRequested = false;
      $this->closeAfterDrain = false;
      $this->carry = '';
      if (($this->carryStarted !== 0 || $this->carryDeadline !== 0) && $Connection !== null) {
         self::drop($Connection, false);
      }
      $this->carryStarted = 0;
      $this->carryDeadline = 0;
      $this->OffsetDecoder = null;
      $this->ReclaimableDecoder = null;
      $this->flags &= ~1;
      $this->largeWrite = false;
      $this->writtenTotal = 0;
      $this->carried = false;
      if ($this->Accountant !== null) {
         $this->Accountant->release();
      }
   }
   /**
    * Reset deferred-write state and drop any EVENT_WRITE registration.
    *
    * @param resource $Socket
    */
   protected function reset (&$Socket): void
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);

      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;
         }
      }

      if (
         $this->activeEpoch === self::$epoch
         && $Connection !== null
         && isSet($Connection->status) // @phpstan-ignore isset.initializedProperty
         && $Connection->status > self::STATUS_ESTABLISHED
      ) {
         unset(self::$active[spl_object_id($Connection)]);
         $this->activeEpoch = 0;
      }

      $this->disarm();

      $wasPending = $this->pendingSince !== 0;
      $this->pendingBuffer = '';
      $this->pendingOffset = 0;
      $this->pendingDeadline = 0.0;
      $this->pendingSince = 0;
      $this->pendingSinceNS = 0;
      $this->pendingProgress = 0;
      $this->writeDeadlineNS = 0;
      $this->owedResponses = 0;
      if ($wasPending && $Connection !== null) {
         self::untrack($Connection, true);
      }
      // @ A queued response or receive carry may remain after a write reset.
      //   Reconcile to the exact persistent footprint instead of zeroing the
      //   token blindly.
      $this->reconcile();

      if ($this->writeRegistered) {
         if (isset(Server::$Event)) {
            try {
               Server::$Event->del($Socket, Server::$Event::EVENT_WRITE);
            }
            catch (Throwable) {}
         }
         $this->writeRegistered = false;
      }
   }
   /** Cancel and invalidate the timer for the current output generation. */
   protected function disarm (): void
   {
      $timer = $this->writeTimer;
      $Event = $this->WriteEvent;

      // ! Clear the identity before cancellation. Even if an event backend has
      //   already dequeued the callback, its exact-generation check fails.
      $this->writeTimer = 0;
      $this->WriteEvent = null;
      $this->WriteToken = null;

      if ($timer > 0 && $Event !== null) {
         try {
            $Event->cancel($timer);
         }
         catch (Throwable) {}
      }
   }
   public function read (&$Socket): void
   {
      // N/A
   }

   // ! Stream
   /**
    * Download file from the client
    *
    * @param resource $Socket 
    *
    * @return int|false
    * @throws Throwable
    */
   public function downloading ($Socket): int|false
   {
      $queued = $this->downloading[0] ?? null;
      if (! is_array($queued)) {
         return false;
      }

      if (! array_key_exists('file', $queued) || ! is_string($queued['file']) || $queued['file'] === '') {
         return false;
      }
      $file = $queued['file'];

      $Handler = @fopen($file, 'w+');
      if ($Handler === false) {
         return false;
      }

      if (! array_key_exists('length', $queued) || ! is_int($queued['length'])) {
         @fclose($Handler);
         return false;
      }
      $length = $queued['length'];

      $close = array_key_exists('close', $queued) ? (bool) $queued['close'] : false;

      $read = 0; // int Socket read in bytes

      // @ Check free space in dir of file
      try {
         if (disk_free_space(dirname($file)) < $length) {
            return false;
         }
      }
      catch (Throwable) {
         return false;
      }

      // @ Set over / rate
      $over = 0;
      $rate = 1 * 1024 * 1024; // 1 MB (1048576) = Max rate to read/send data file by loop

      if ($length > 0 && $length < $rate) {
         $rate = $length;
      }
      else if ($length > $rate) {
         $over = $length % $rate;
      }

      // @ Download File
      if ($over > 0) {
         $read += $this->download($Socket, $Handler, $over, $over);
         $length -= $over;
      }

      $read += $this->download($Socket, $Handler, $rate, $length);
   
      // @ Try to close the file Handler
      try {
         @fclose($Handler);
      }
      catch (Throwable) {}

      // @ Unset current downloading
      unSet($this->downloading[0]);

      // @ Try to close the Socket if requested
      if ($close) {
         try {
            ($this->Peer ?? ($this instanceof Connection ? $this : $this->Connection))->close();
         }
         catch (Throwable) {}
      }
   
      return $read;
   }
   /**
    * Upload file to the client
    *
    * @param resource $Socket 
    *
    * @return int
    * @throws Throwable
    */
   public function uploading ($Socket): int
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return 0;
         }
      }

      $written = 0;

      while ($this->uploading !== []) {
         $key = array_key_first($this->uploading);
         $queued = &$this->uploading[$key];
         if (! is_array($queued)) { // @phpstan-ignore-line (public queue may be corrupted at runtime)
            $this->abort($Socket);
            return $written;
         }
         if (
            ! array_key_exists('file', $queued)
            || ! is_string($queued['file'])
            || $queued['file'] === ''
         ) {
            $this->abort($Socket);
            return $written;
         }
         $file = $queued['file'];

         $partsValue = $queued['parts'] ?? null;
         if (! is_array($partsValue)) {
            $this->abort($Socket);
            return $written;
         }
         $queued['parts'] = $partsValue;

         $padsValue = $queued['pads'] ?? [];
         if (! is_array($padsValue)) {
            $this->abort($Socket);
            return $written;
         }
         $queued['pads'] = $padsValue;

         // ? The identity captured before this response's head was built is
         //   the only authority on what this pathname is allowed to name.
         //   Resolved once per entry rather than per part, so a pad-only or
         //   zero-length record — which never reaches the disk phase below —
         //   is refused too.
         $identity = self::identify($queued['identity'] ?? null);
         if ($identity === null) {
            $this->abort($Socket);
            return $written;
         }

         $parts = &$queued['parts'];
         $pads = &$queued['pads'];

         while ($parts !== []) {
            $partKey = array_key_first($parts);
            if (! is_array($parts[$partKey])) {
               $this->abort($Socket);
               return $written;
            }

            $part = &$parts[$partKey];
            $pad = $pads[$partKey] ?? [];
            if (! is_array($pad)) {
               $this->abort($Socket);
               return $written;
            }

            // @ Multipart prepend. Once transmit() accepts or defers the
            //   suffix, pendingBuffer owns every remaining padding byte.
            $prependValue = $pad['prepend'] ?? null;
            $prepend = is_string($prependValue) ? $prependValue : '';
            if ($prepend !== '') {
               // ! Move source ownership to the local string before transmit()
               //   can defer an unsent suffix. The reservation remains
               //   conservatively held until defer() or the reconciliation
               //   below, but measure() must see only one persistent owner.
               $pad['prepend'] = '';
               $pads[$partKey] = $pad;
               $sent = 0;
               $complete = $this->transmit($Socket, $prepend, $sent);
               $written += $sent;
               // @ The pad either left memory or its unsent suffix moved to
               //   pendingBuffer. Reconcile after the source owner is cleared.
               $this->reconcile();

               if ($complete === false) {
                  $this->abort($Socket);
                  return $written;
               }
               if ($complete === null) {
                  return $written;
               }
            }

            $offsetValue = $part['offset'] ?? null;
            $lengthValue = $part['length'] ?? null;
            if (
               ! is_int($offsetValue)
               || ! is_int($lengthValue)
               || $offsetValue < 0
               || $lengthValue < 0
               // ? A part that cannot fit inside the representation the head
               //   was framed from is refused before it touches disk, instead
               //   of writing a prefix and dying on EOF further down.
               || $offsetValue > $identity['size']
               || $lengthValue > $identity['size'] - $offsetValue
            ) {
               $this->abort($Socket);
               return $written;
            }

            // @ File phase. pump() reports bytes read separately from bytes
            //   accepted by the socket. The cursor advances by all bytes read:
            //   an unsent suffix is already owned by pendingBuffer and must
            //   never be read from disk a second time.
            if ($lengthValue > 0) {
               // ? Look at the NAME before opening it. fopen() follows a
               //   symlink and blocks outright on a FIFO — on a single-threaded
               //   worker that wedges the process before any fstat can object.
               //   lstat() reports the link's own mode, which is the only way
               //   to express O_NOFOLLOW here.
               clearstatcache(true, $file);
               try {
                  $link = @lstat($file);
               }
               catch (Throwable) {
                  $link = false;
               }

               if (
                  $link === false
                  || ($link['mode'] & 0170000) !== 0100000
                  || $link['dev'] !== $identity['dev']
                  || $link['ino'] !== $identity['ino']
               ) {
                  $this->abort($Socket);
                  return $written;
               }

               try {
                  $Handler = @fopen($file, 'rb');
               }
               catch (Throwable) {
                  $Handler = false;
               }

               if ($Handler === false) {
                  $this->abort($Socket);
                  return $written;
               }

               try {
                  try {
                     $stat = @fstat($Handler);
                  }
                  catch (Throwable) {
                     $stat = false;
                  }

                  if ($stat === false) {
                     $this->abort($Socket);
                     return $written;
                  }

                  $Identity = [
                     'dev' => $stat['dev'],
                     'ino' => $stat['ino'],
                     'mode' => $stat['mode'],
                     'size' => $stat['size'],
                     'mtime' => $stat['mtime'],
                     'ctime' => $stat['ctime'],
                  ];

                  // ? The descriptor itself must still be the representation
                  //   this response promised. Re-prove S_IFREG rather than
                  //   only matching the queued mode: the queue is a public
                  //   array, so the record is an input, not a fact.
                  //
                  // !! Do NOT soften this into a warning or a skip. The head —
                  //   with the Content-Length framed from the old size — is
                  //   already on the wire or in `pendingBuffer`, and HTTP/1
                  //   has no RST_STREAM. Closing is the only unambiguous
                  //   truncation signal (RFC 9112 §6.3). Note the cost is
                  //   wider than HTTP/2's: abort() also discards every
                  //   already-encoded response still in `pendingResponses`.
                  if (
                     ($stat['mode'] & 0170000) !== 0100000
                     || $Identity !== $identity
                  ) {
                     $diverged = self::diverge($identity, $Identity);
                     $this->Logger->log(
                        warning: "Refused a file response: \"{$file}\" no longer matches the"
                        . " representation captured before its response head ({$diverged})."
                        . PHP_EOL
                     );

                     $this->abort($Socket);
                     return $written;
                  }

                  try {
                     $seeked = @fseek($Handler, $offsetValue, SEEK_SET);
                  }
                  catch (Throwable) {
                     $seeked = -1;
                  }

                  if ($seeked !== 0) {
                     $this->abort($Socket);
                     return $written;
                  }

                  $rate = min(1024 * 1024, $lengthValue);
                  $Result = $this->pump(
                     $Socket,
                     $Handler,
                     $rate,
                     $lengthValue
                  );
               }
               finally {
                  try {
                     @fclose($Handler);
                  }
                  catch (Throwable) {}
               }

               $read = $Result['read'];
               $written += $Result['written'];

               if ($read < 0 || $read > $lengthValue) {
                  $this->abort($Socket);
                  return $written;
               }

               $part['offset'] = $offsetValue + $read;
               $part['length'] = $lengthValue - $read;

               if ($Result['success'] === false) {
                  $this->abort($Socket);
                  return $written;
               }
               if ($Result['deferred']) {
                  return $written;
               }
               if ($part['length'] !== 0) {
                  // A successful, nondeferred pump owns the requested range.
                  // Anything less is a premature EOF and ambiguous framing.
                  $this->abort($Socket);
                  return $written;
               }
            }

            // @ Multipart append follows the exact same ownership transfer.
            $pad = $pads[$partKey] ?? [];
            if (! is_array($pad)) {
               $this->abort($Socket);
               return $written;
            }
            $appendValue = $pad['append'] ?? null;
            $append = is_string($appendValue) ? $appendValue : '';
            if ($append !== '') {
               $pad['append'] = '';
               $pads[$partKey] = $pad;
               $sent = 0;
               $complete = $this->transmit($Socket, $append, $sent);
               $written += $sent;
               $this->reconcile();

               if ($complete === false) {
                  $this->abort($Socket);
                  return $written;
               }
               if ($complete === null) {
                  return $written;
               }
            }

            unset($parts[$partKey]);
            unset($pads[$partKey]);
            unset($part);
         }

         $close = array_key_exists('close', $queued)
            ? (bool) $queued['close']
            : false;
         $this->uploadCloseRequested = $this->uploadCloseRequested || $close;

         unset($this->uploading[$key]);
         unset($queued);
      }

      if ($this->uploadCloseRequested) {
         // close=true belongs to the complete streamed representation, not
         // the first blocked slice or first file record.
         $this->uploadCloseRequested = false;
         $this->uploading = [];
         $this->stagedUploading = [];
         $this->pendingResponses = [];
         $this->uploadAwaiting = false;
         $this->closeAfterDrain = true;
         $this->uploadClosing = true;
      }

      return $written;
   }
   // ---
   /**
    * Download data from the client
    *
    * @param resource $Socket 
    * @param resource $Handler 
    * @param int $rate 
    * @param int $length 
    *
    * @return int 
    */
   public function download (&$Socket, &$Handler, int $rate, int $length): int
   {
      $read = 0;
      $stored = 0;

      while ($stored < $length) {
         // ! Socket
         // @ Read buffer from Client
         try {
            $buffer = @fread($Socket, $rate); // @phpstan-ignore-line
         }
         catch (Throwable) {
            break;
         }

         if ($buffer === false) break;

         $read += strlen($buffer);

         // @ Write part of data (if exists) using Handler
         while ($read) {
            // ! File
            try {
               $written = @fwrite($Handler, $buffer, $read); // @phpstan-ignore-line
            }
            catch (Throwable) {
               break;
            }

            if ($written === false) break;
            if ($written === 0) continue;

            $stored += $written;

            if ($written < $read) {
               $buffer = substr($buffer, $written);
               $read -= $written;
               continue;
            }

            break;
         }

         // @ Check Socket EOF (End-Of-File)
         try {
            $end = @feof($Socket);
         }
         catch (Throwable) {
            break;
         }

         if ($end) break;
      }

      return $stored;
   }
   /**
    * Upload data to the client.
    *
    * @param resource $Socket 
    * @param resource $Handler 
    * @param int<1,max> $rate 
    * @param int $length 
    *
    * @return int 
    */
   public function upload (&$Socket, &$Handler, int $rate, int $length): int
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return 0;
         }
      }

      // ? Responses still gathered precede the upload on the wire
      if ($this->gathered !== '' && $this->flush($Socket) === false) {
         return 0;
      }

      if ($this->directUploadRemaining > 0) {
         $this->abort($Socket);
         return 0;
      }

      $Result = $this->pump($Socket, $Handler, $rate, $length);
      if ($Result['success'] === false) {
         $this->abort($Socket);
         return $Result['written'];
      }

      $remaining = $length - $Result['read'];
      if ($remaining < 0) {
         $this->abort($Socket);
         return $Result['written'];
      }

      if ($Result['deferred'] && $remaining > 0) {
         // The current read slice is owned by pendingBuffer; retain only the
         // caller's handler reference and unread length for the next callback.
         $this->directUploadHandler = $Handler;
         $this->directUploadRate = $rate;
         $this->directUploadRemaining = $remaining;
      }
      else if (
         $Result['deferred'] === false
         && $this->pendingBuffer === ''
         && $this->lingering === 0
         && $this->writtenTotal >= $this->drainingAt
      ) {
         $this->monitor();
      }

      return $Result['written'];
   }
   /**
    * Pump a bounded file range into the ordered socket writer.
    *
    * `read` counts bytes whose ownership left the file descriptor. They were
    * either accepted by the socket or retained in pendingBuffer. `written`
    * counts only bytes accepted now and is therefore safe for transport stats.
    *
    * @param resource $Socket
    * @param resource $Handler
    * @return array{written:int,read:int,success:bool,deferred:bool}
    */
   protected function pump (
      &$Socket,
      &$Handler,
      int $rate,
      int $length
   ): array
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return [
               'written' => 0,
               'read' => 0,
               'success' => false,
               'deferred' => false,
            ];
         }
      }

      $written = 0;
      $owned = 0;
      $deferred = false;

      if ($rate <= 0 || $length < 0) {
         return [
            'written' => 0,
            'read' => 0,
            'success' => false,
            'deferred' => false,
         ];
      }

      while ($owned < $length) {
         /** @var int<1, max> $size */
         $size = min($rate, $length - $owned);

         try {
            $buffer = @fread($Handler, $size);
         }
         catch (Throwable) {
            $buffer = false;
         }

         if ($buffer === false || $buffer === '') {
            return [
               'written' => $written,
               'read' => $owned,
               'success' => false,
               'deferred' => false,
            ];
         }

         $read = strlen($buffer);
         $owned += $read;

         $sent = 0;
         $complete = $this->transmit($Socket, $buffer, $sent);
         if ($complete === false) {
            $written += $sent;

            return [
               'written' => $written,
               'read' => $owned,
               'success' => false,
               'deferred' => false,
            ];
         }
         $written += $sent;

         if ($complete === null) {
            $deferred = true;
            break;
         }
      }

      return [
         'written' => $written,
         'read' => $owned,
         'success' => true,
         'deferred' => $deferred,
      ];
   }

   public function reject (string $raw): void
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      // ! Mark the package as rejected so callers (Decoder_, Request::decode,
      //   Frame::parse) can return `States::Rejected` without a separate
      //   per-decoder boolean flag. Cleared at the start of each `reading()`
      //   cycle.
      $this->rejected = true;
      $this->ReclaimableDecoder = null;
      $this->flags &= ~1;
      if ($this->carryStarted !== 0 || $this->carryDeadline !== 0) {
         $this->carryStarted = 0;
         $this->carryDeadline = 0;
         self::drop($Connection, false);
      }

      // ? Already closed or lingering (`STREAM_SHUT_WR`): never write a second
      //   error frame onto a torn-down or half-closed socket.
      if ($Connection->status > self::STATUS_ESTABLISHED || $this->lingering > 0) {
         return;
      }

      // ? Mid-handshake there is no application wire yet — writing() would
      //   reroute the buffer into handshake(). Drop the bytes and close.
      if ($Connection->handshaking) {
         $Connection->close();

         return;
      }

      // @ One ordered nonblocking writer owns every response segment: the
      //   error bytes drain BEHIND any owed tail and queued heads instead of
      //   splicing into an advertised body — or vanishing on a full socket.
      // ? `false` means abort() already closed and accounted the connection.
      if ($this->writing($Connection->Socket, null, $raw) === false) {
         return;
      }
      // ? The write completed a deferred `closeAfterDrain` (an earlier
      //   `Connection: close` response, a GOAWAY): the drain already closed
      //   (a drain that lingers instead makes the `linger()` below a no-op).
      if ($Connection->status > self::STATUS_ESTABLISHED) { // @phpstan-ignore greater.alwaysFalse (writing() → drain() may close the connection)
         return;
      }

      // ?: Idle writer — the error is on the wire; linger, then close.
      if ($this->idle) {
         $this->linger();

         return;
      }

      // : Owed bytes still queued — defer the close to the terminal drain,
      //   bounded by `maxPendingBytes` and the write stall deadline. A
      //   rejected connection accepts no further input while it drains.
      $this->closeAfterDrain = true;
      $this->unwatch($Connection->Socket);
   }
   /**
    * End the connection once its owed output is on the wire, through the
    * lingering close (`linger()`): at once when the writer owes nothing, after
    * the terminal drain otherwise. A protocol that ends its own connection —
    * a WebSocket Session after its Close frame — calls this instead of
    * `Connection::close()`, whose immediate close would make the kernel answer
    * the peer's next bytes with a reset that discards the output the peer has
    * not read yet. While the drain runs, what the peer sends is discarded.
    */
   public function finish (): void
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);

      // ? Already closed — an abort, or a write that completed a pending close
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return;
      }

      // ?: Nothing owed — shut the write side and linger now
      if ($this->idle) {
         $this->linger();

         return;
      }

      // : Owed bytes still queued — the terminal drain lingers
      $this->closeAfterDrain = true;
   }
   /**
    * Start the lingering close of a connection whose last response is on the
    * wire (RFC 9112 §9.6): shut the write side, so the peer reads the
    * response and then EOF, and keep reading — `discard()` — until the
    * peer's EOF, `LINGER_BUDGET` bytes or `LINGER_DEADLINE` seconds,
    * whichever comes first. A plain close while the peer still sends would
    * make the kernel answer with a reset, which discards the response bytes
    * the peer has not received or read yet.
    *
    * A TLS connection first sends its `close_notify` — turning the record
    * layer off runs `SSL_shutdown()` — so the peer reads the response to
    * its end, and its late records are discarded raw.
    */
   private function linger (): void
   {
      if (self::$relievingActive) {
         $oid = spl_object_id($this);
         if (isSet(self::$relieving[$oid])) {
            self::$relieving[$oid] = true;

            return;
         }
      }

      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $Socket = $Connection->Socket;

      // ? Already closed (a teardown got there first), or already lingering
      //   (a rejection whose write completed a pending close finds the drain
      //   lingering): nothing left to shut down — a second deadline timer
      //   would outlive the connection.
      if ($Connection->status > self::STATUS_ESTABLISHED || $this->lingering > 0) {
         return;
      }
      // ? Responses still gathered: they are owed output — the close waits
      //   for them, and the terminal drain lingers.
      if ($this->gathered !== '') {
         $this->closeAfterDrain = true;
         $this->flush($Socket);

         return;
      }
      // ? Disarm any head-read deadline in `$Carrying` without clearing `$carry`
      //   itself (`1.104-hold_release_on_lingering` pins that held carry bytes
      //   stay undecoded on a lingering connection).
      if ($this->carryStarted !== 0 || $this->carryDeadline !== 0) {
         $this->carryStarted = 0;
         $this->carryDeadline = 0;
         self::drop($Connection, false);
      }
      // ? No event loop to linger on: send TLS `close_notify` (when encrypted)
      //   and close gracefully (synthetic/unit-test non-loop fallback).
      if (isSet(Server::$Event) === false) {
         self::detach($Connection);
         self::spare($Connection);

         return;
      }

      // @ Inspect kernel `SO_SNDBUF` (`SO_MEMINFO['wmem_queued']`, H-HSC-32)
      //   only when this connection has written `>= 4 KiB` cumulatively.
      //   Detaching TLS first is safe because both branches below shut down the
      //   write side immediately (and `Connection::close()` sets `$truncated`
      //   when `$detached` is true so `Decoder_HTTP2::disconnect()` never writes
      //   plaintext onto a detached stream).
      $queued = -1;
      $unacked = false;
      if ($this->largeWrite) {
         $queued = self::gauge($Connection, $Connection->encrypted);
         $unacked = $queued >= self::LARGE_WRITE_THRESHOLD;
      }

      // ? No material unacked bytes in `SO_SNDBUF` and peer already sent FIN or
      //   worker is at ceiling: close at once without occupying a linger slot.
      if ($unacked === false && (($this->flags & 2) !== 0 || self::exceed())) {
         self::detach($Connection);
         if ($queued >= 0) {
            self::spare($Connection);
         }
         else {
            $Connection->close();
         }

         return;
      }

      // @ Bounded in bytes and in time: a slow sender cannot hold the slot.
      $this->drainingAt = $this->writtenTotal + self::KERNEL_WRITE_TRACK;
      $this->lingering = self::LINGER_BUDGET;
      $this->lingeringSinceNS = (int) hrtime(true);
      $this->lingerQueued = $queued;
      self::enroll($Connection, true, $unacked);
      // ! Nothing more is written: pending work attached to the connection (a
      //   parked deferral) and independent Disconnecting protocol sessions
      //   (WS Session, HTTP/1.1 SSE — excluding `Decoder_HTTP2`, which shares
      //   `$this->Decoder` and must not write onto a detached TLS stream) end
      //   now, as on a close — not when the peer leaves.
      try {
         Ownership::close($Connection);
      }
      catch (Throwable) {}
      $Decoded = $this->decoded;
      if ($Decoded instanceof Disconnecting && $Decoded !== $this->Decoder) {
         $this->decoded = null;
         try {
            $Decoded->disconnect();
         }
         catch (Throwable) {}
      }
      // ? A teardown hook above may have closed the connection re-entrantly.
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return;
      }
      try {
         // @ `close_notify`; the stream reads raw bytes from here on (no-op if
         //   `gauge()` already detached it above).
         self::detach($Connection);
         if (@stream_socket_shutdown($Socket, STREAM_SHUT_WR) === false) {
            throw new RuntimeException('Write side shutdown failed.');
         }

         $Event = Server::$Event;
         // ! A half-closed peer is already at EOF, so adding `EVENT_READ` would
         //   level-trigger continuously; keep only the deadline timer (`retire()`).
         if (($this->flags & 2) !== 0) {
            $this->unwatch($Socket);
         }
         else {
            // ! A close queued behind owed output dropped the read watcher
            //   while it drained (`reject()`); idempotent otherwise.
            $Event->add($Socket, $Event::EVENT_READ, $Connection);
         }
         $this->lingerTimer = $Event->defer(
            (int) hrtime(true) + self::LINGER_DEADLINE * 1_000_000_000,
            static function () use ($Connection): void {
               self::retire($Connection);
            }
         );
         $this->LingerEvent = $Event;
      }
      catch (Throwable) {
         $this->lingering = 0;
         $Connection->close();
      }
   }
   /**
    * Stop reading a connection that only drains owed output before it closes.
    *
    * @param resource $Socket
    */
   private function unwatch ($Socket): void
   {
      if (isSet(Server::$Event) === false) {
         return;
      }

      try {
         Server::$Event->del($Socket, Server::$Event::EVENT_READ);
      }
      catch (Throwable) {}
   }
   /**
    * Discard what the peer of a lingering connection still sends, closing at
    * its EOF or once the lingering budget is spent. While a close waits for
    * owed output to drain, the peer's bytes are dropped the same way and its
    * EOF only stops the reading.
    *
    * @param resource $Socket
    */
   private function discard ($Socket): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : $this->Connection);
      $this->drained = false;
      try {
         $buffer = @fread($Socket, self::READ);
      }
      catch (Throwable) {
         $buffer = false;
      }
      if (
         $buffer !== false
         && $this->unbuffered
         && $Connection->encrypted === false
         && strlen($buffer) < self::READ
      ) {
         $this->drained = true;
      }

      // ? Peer EOF while owed output drains: stop reading, the drain closes
      //   — at once, as the peer sends nothing more.
      if ($buffer === '' && $this->closeAfterDrain && feof($Socket)) {
         $this->flags |= 2;
         $this->unwatch($Socket);

         return true;
      }
      // ? Peer read error — stop lingering; `Connection::close()` purges any
      //   remaining unacked `SO_SNDBUF` bytes via `SO_LINGER {1, 0}` (`RST`).
      if ($buffer === false) {
         $this->lingering = 0;
         $Connection->close();

         return true;
      }
      // ? Peer EOF (`SHUT_WR` or full close): if `>= 4 KiB` are still unacked
      //   in kernel `SO_SNDBUF` (confirmed via `SO_MEMINFO`), keep the socket
      //   bounded in `$SlowLingering` (unwatching `EVENT_READ`) until `retire()`
      //   or `reclaim()` so a peer sending `SHUT_WR` immediately after
      //   `Connection: close` cannot create unbounded `TCP_CLOSING` (`0x0B`)
      //   orphans (H-HSC-32). When `SO_MEMINFO` is absent (`$queued < 0`), close
      //   immediately so drained non-Linux clients never wait 2 s.
      if ($buffer === '' && feof($Socket)) {
         if ($this->largeWrite) {
            $queued = self::gauge($Connection, false);
            if ($queued >= self::LARGE_WRITE_THRESHOLD) {
               $this->flags |= 2;
               $this->unwatch($Socket);

               return true;
            }
            if ($queued >= 0) {
               $this->lingering = 0;
               self::spare($Connection);

               return true;
            }
         }

         $this->lingering = 0;
         $Connection->close();

         return true;
      }

      // ? Budget spent — stop reading on the peer's behalf; `Connection::close()`
      //   automatically `RST`s if `>= 4 KiB` remain unacked in `SO_SNDBUF`.
      if ($this->lingering > 0) {
         $this->lingering -= strlen($buffer);
         if ($this->lingering <= 0) {
            $this->lingering = 0;
            $Connection->close();
         }
      }

      // :
      return true;
   }

   /** Whether the worker has reached its live-connection ceiling (`capacity`/`headroom`). */
   private static function exceed (): bool
   {
      self::$Ceiling ??= Closure::bind(
         static fn (): bool => Connections::classify() !== null,
         null,
         Connections::class
      );

      return (self::$Ceiling)();
   }
   /** Register a connection in `Connections`'s lingering or carry-head tracking sets. */
   private static function enroll (Connection $Connection, bool $linger, bool $slow = false): void
   {
      self::$Enroll ??= Closure::bind(
         static function (Connection $Connection, bool $linger, bool $slow): void {
            Connections::enroll($Connection, $linger, $slow);
         },
         null,
         Connections::class
      );

      (self::$Enroll)($Connection, $linger, $slow);
   }
   /** Remove a connection from `Connections`'s lingering or carry-head tracking sets. */
   private static function drop (Connection $Connection, bool $linger): void
   {
      self::$Drop ??= Closure::bind(
         static function (Connection $Connection, bool $linger): void {
            Connections::drop($Connection, $linger);
         },
         null,
         Connections::class
      );

      (self::$Drop)($Connection, $linger);
   }
   /** End a lingering close whose peer did not send EOF within `LINGER_DEADLINE` (H-HSC-32). */
   private static function retire (Connection $Connection): void
   {
      if ($Connection->status > self::STATUS_ESTABLISHED) {
         return;
      }

      // ! Clear (and cancel if invoked directly before expiry) the timer slot
      //   so a renewal never leaks an orphaned timer handle on the selector.
      if ($Connection->lingerTimer !== 0 && $Connection->LingerEvent !== null) {
         try {
            $Connection->LingerEvent->cancel($Connection->lingerTimer);
         }
         catch (Throwable) {}
      }
      $Connection->lingerTimer = 0;
      $Connection->LingerEvent = null;

      if ($Connection->largeWrite === false) {
         $Connection->close();

         return;
      }

      // ? Check exact unacked kernel `SO_SNDBUF` bytes (TLS already detached in
      //   `linger()`): when drained (`< 4 KiB`) or kernel inspection is unavailable
      //   (non-Linux / no `ext-sockets`, `$queued < 0`), close gracefully without
      //   charging the stalled-timeout cap or sending an abortive `RST`.
      $queued = self::gauge($Connection, false);
      if ($queued < self::LARGE_WRITE_THRESHOLD) {
         self::spare($Connection);

         return;
      }

      // ? Hard wall-time cap (`Server::$maxWriteWallTime`, bounded to `[2, 3600]` s)
      //   for continuously trickling lingers: once exceeded while `>= 4 KiB` stay
      //   unacked, abort directly (`RST`, 0 orphans) rather than spending a graceful
      //   stalled-timeout slot.
      $nowNS = (int) hrtime(true);
      $wallSeconds = min(max(self::LINGER_DEADLINE, Server::$maxWriteWallTime), 3_600);
      $maxWallNS = $wallSeconds * 1_000_000_000;
      $elapsedNS = $Connection->lingeringSinceNS > 0
         ? ($nowNS - $Connection->lingeringSinceNS)
         : 0;
      if ($elapsedNS >= $maxWallNS) {
         self::sever($Connection);

         return;
      }

      // ? Unpressured slow-WAN peer making genuine TCP drain progress (`>= 16 KiB`
      //   since the previous slice): keep the FD tracked in userspace (`$SlowLingering`,
      //   preserving original `$lingeringSinceNS` so Tier 1b can reclaim immediately
      //   under pressure/ceiling) and re-arm `lingerTimer` — never call `spare()`
      //   while `>= 4 KiB` remain unacked (which would hand an untracked `FIN_WAIT_1`
      //   orphan to the kernel).
      if (
         $Connection->lingerQueued >= 0
         && ($Connection->lingerQueued - $queued) >= self::WRITE_PROGRESS_QUANTUM
         && self::throttle() === false
         && isSet(Server::$Event)
      ) {
         $Connection->lingerQueued = $queued;
         $Connection->used = time();
         $Event = Server::$Event;
         try {
            $Connection->lingerTimer = $Event->defer(
               $nowNS + self::LINGER_DEADLINE * 1_000_000_000,
               static function () use ($Connection): void {
                  self::retire($Connection);
               }
            );
            $Connection->LingerEvent = $Event;
         }
         catch (Throwable) {
            self::sever($Connection);
         }

         return;
      }

      $now = time();
      if ($now - self::$lingerTimeoutsWindow >= self::LINGER_TIMEOUT_WINDOW) {
         self::$lingerTimeoutsWindow = $now;
         self::$lingerTimeouts = 0;
      }
      self::$lingerTimeouts++;

      if (
         self::throttle() === false
         && self::$lingerTimeouts <= self::MAX_GRACEFUL_LINGER_TIMEOUTS
      ) {
         self::spare($Connection);
      }
      else {
         self::sever($Connection);
      }
   }
   /** Abortively close `$Connection` via `Connection::sever()` (`SO_LINGER {1, 0}`). */
   private static function sever (Connection $Connection): void
   {
      self::$Sever ??= Closure::bind(
         static fn (Connection $Connection): true => $Connection->sever(),
         null,
         Connection::class
      );

      (self::$Sever)($Connection);
   }
   /** Gracefully close `$Connection` via `Connection::spare()` (`FIN`). */
   private static function spare (Connection $Connection): void
   {
      self::$Spare ??= Closure::bind(
         static fn (Connection $Connection): true => $Connection->spare(),
         null,
         Connection::class
      );

      (self::$Spare)($Connection);
   }
   /** Detach TLS crypto on `$Connection` once via `Connection::detach()`. */
   private static function detach (Connection $Connection): void
   {
      self::$Detach ??= Closure::bind(
         static function (Connection $Connection): void {
            $Connection->detach();
         },
         null,
         Connection::class
      );

      (self::$Detach)($Connection);
   }
   /** Query kernel `SO_MEMINFO['wmem_queued']` via `Connection::gauge()`. */
   private static function gauge (Connection $Connection, bool $detachTLS): int
   {
      self::$Gauge ??= Closure::bind(
         static fn (Connection $Connection, bool $detachTLS): int => Connection::gauge($Connection, $detachTLS),
         null,
         Connection::class
      );

      return (self::$Gauge)($Connection, $detachTLS);
   }
   /** Whether `Connections` currently has worker connection pressure latched. */
   private static function throttle (): bool
   {
      self::$Throttle ??= Closure::bind(
         static fn (): bool => Connections::$pressured,
         null,
         Connections::class
      );

      return (self::$Throttle)();
   }
   /**
    * Register this connection in `Connections::$Draining` after >= 32 KiB untracked writes (H-HSC-37).
    *
    * @param null|array{0:int, 1:int, 2:int, 3:int} $carry
    */
   private function monitor (null|array $carry = null): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
      if (
         $Connection === null
         || $Connection->status > self::STATUS_ESTABLISHED
      ) {
         return true;
      }

      $this->drainingAt = PHP_INT_MAX;

      self::track($Connection, false, $carry);

      return $Connection->status <= self::STATUS_ESTABLISHED; // @phpstan-ignore smallerOrEqual.alwaysTrue
   }
   /**
    * Register `$Connection` in `Connections::$Writing` or `Connections::$Draining`.
    *
    * @param null|array{0:int, 1:int, 2:int, 3:int} $carry
    * @return null|array{0:int, 1:int, 2:int, 3:int}
    */
   private static function track (Connection $Connection, bool $pending, null|array $carry = null): null|array
   {
      self::$Track ??= Closure::bind(
         static function (Connection $Connection, bool $pending, null|array $carry): null|array {
            /** @var null|array{0:int, 1:int, 2:int, 3:int} $carry */
            return Connections::track($Connection, $pending, $carry);
         },
         null,
         Connections::class
      );

      return (self::$Track)($Connection, $pending, $carry);
   }
   /** Remove `$Connection` from `Connections::$Writing` or `Connections::$Draining`. */
   private static function untrack (Connection $Connection, bool $pending): void
   {
      self::$Untrack ??= Closure::bind(
         static function (Connection $Connection, bool $pending): void {
            Connections::untrack($Connection, $pending);
         },
         null,
         Connections::class
      );

      (self::$Untrack)($Connection, $pending);
   }
   /**
    * Reclaim worker pending-byte budget via `Connections::relieve()` while
    * failing closed if any re-entrant victim teardown callback mutated this
    * writer's state, closed/lingered the connection, or spliced wire order.
    *
    * @param mixed $Socket
    */
   private function rescue (mixed $Socket): bool
   {
      $Connection = $this->Peer ?? ($this instanceof Connection ? $this : null);
      if ($Connection === null) {
         return false;
      }

      $writesBefore = $Connection->writes;
      $pendingBefore = $this->pendingBuffer;
      $offsetBefore = $this->pendingOffset;
      $sinceBefore = $this->pendingSince;
      $sinceNSBefore = $this->pendingSinceNS;
      $registeredBefore = $this->writeRegistered;
      $closingBefore = $this->closeAfterDrain;
      $responsesBefore = count($this->pendingResponses);
      $uploadingBefore = count($this->uploading);
      $stagedBefore = count($this->stagedUploading);
      $directBefore = $this->directUploadRemaining;
      $owedBefore = $this->owedResponses;

      $oid = spl_object_id($this);
      $prev = self::$relieving[$oid] ?? null;
      self::$relieving[$oid] = false;
      self::$relievingActive = true;
      $mutated = false;
      try {
         $relieved = self::relieve($Connection);
      }
      finally {
         $mutated = self::$relieving[$oid];
         if ($prev === null) {
            unset(self::$relieving[$oid]);
         }
         else {
            self::$relieving[$oid] = $prev || $mutated; // @phpstan-ignore booleanOr.rightAlwaysFalse
         }
         self::$relievingActive = self::$relieving !== [];
      }

      if ($relieved === false || $mutated) { // @phpstan-ignore booleanOr.rightAlwaysFalse
         return false;
      }

      return $Connection->status <= self::STATUS_ESTABLISHED
         && $this->lingering === 0
         && is_resource($Socket)
         && $Connection->writes === $writesBefore
         && $this->pendingBuffer === $pendingBefore
         && $this->pendingOffset === $offsetBefore
         && $this->pendingSince === $sinceBefore
         && $this->pendingSinceNS === $sinceNSBefore
         && $this->writeRegistered === $registeredBefore
         && $this->closeAfterDrain === $closingBefore
         && count($this->pendingResponses) === $responsesBefore
         && count($this->uploading) === $uploadingBefore
         && count($this->stagedUploading) === $stagedBefore
         && $this->directUploadRemaining === $directBefore
         && $this->owedResponses === $owedBefore;
   }
   /** Evict stalled deferred writers via `Connections::relieve()` when `Buffers::reserve()` fails. */
   private static function relieve (Connection $Connection): bool
   {
      self::$Relieve ??= Closure::bind(
         static fn (Connection $Connection): bool => Connections::relieve($Connection),
         null,
         Connections::class
      );

      return (self::$Relieve)($Connection);
   }
   /** Alias `Connections::$Expiring` lazily once per worker. */
   private static function bind (): void
   {
      self::$bound = true;
      $ExpiringRef = Closure::bind(
         /** @return array<int,Connection> */
         static function & (): array {
            return Connections::$Expiring;
         },
         null,
         Connections::class
      );
      self::$Expiring = &$ExpiringRef();
   }
   /** Enroll a connection with an expiring stateful decoder into `Connections::$Expiring`. */
   private static function enlist (Connection $Connection): void
   {
      if (self::$bound === false) {
         self::bind();
      }
      self::$Enlist ??= Closure::bind(
         static function (Connection $Connection): void {
            Connections::enlist($Connection);
         },
         null,
         Connections::class
      );

      (self::$Enlist)($Connection);
   }
}
