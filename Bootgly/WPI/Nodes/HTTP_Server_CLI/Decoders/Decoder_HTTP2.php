<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


use const PHP_INT_MAX;
use function array_key_exists;
use function array_unshift;
use function count;
use function ctype_digit;
use function explode;
use function fclose;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function fwrite;
use function hrtime;
use function implode;
use function ini_get;
use function intdiv;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function max;
use function min;
use function ord;
use function pack;
use function rtrim;
use function stripos;
use function strlen;
use function strncmp;
use function strpbrk;
use function strpos;
use function strspn;
use function substr;
use function substr_count;
use function time;
use function unpack;
use Closure;
use LogicException;
use Throwable;
use WeakMap;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Feeding;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\HPACK\Table;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Matcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame as RequestFrame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Stream as StreamBody;


/**
 * HTTP/2 connection decoder (RFC 9113).
 *
 * One stateful instance per connection, installed on `$Package->Decoder`
 * by the cleartext prior-knowledge probe (`Request::decode()`) or by the
 * TLS-ALPN installer (`HTTP_Server_CLI::configure()`). The instance is
 * also the per-connection protocol unit (`$Package->decoded`), so
 * `Connection::close()` tears it down through `Disconnecting`.
 *
 * `decode()` consumes frames incrementally and returns `States::Complete`
 * once per stream that finished (END_STREAM + valid head), so the existing
 * pipelining loop in `Packages::reading()` dispatches N streams per TCP
 * read. Control frames are assembled through `$outbox`, then transferred to
 * the accounting transport writer before every decoder return. When a request
 * completes, this happens before application dispatch can defer its response.
 *
 * The request bytes it carries — a partial frame and the header block
 * fragments awaiting CONTINUATION — hold the credential headers, so a debug
 * dump masks them.
 */
class Decoder_HTTP2 extends Decoders implements Disconnecting, Feeding, Resuming
{
   use Redactable;


   /**
    * Maximum serialized DATA (frame headers included) one callback builds.
    * It bounds the event-local duplicate created while disk-backed tails are
    * framed, even when a peer advertises the RFC maximum flow-control windows.
    *
    * `Encoder_HTTP2::frame()`'s direct DATA fast-lane takes a buffered body
    * only while its framed octets (9 octets of header per peer-sized frame
    * plus the body) fit this batch alongside both send windows.
    */
   public const int DATA_BATCH = 1024 * 1024;
   // @ Octets of a form gathered before its parser gets them: one transport
   //   read, as over HTTP/1.1. A parser call and its disk write cost some
   //   forty small DATA frames, and the peer picks the size of its frames.
   private const int FORM_BATCH = TCP_Packages::READ;
   // @ Octets a form may have in flight past the default window, which a round
   //   trip of 50 ms would hold to about 1 MB/s. They go on to disk, so what
   //   is retained does not grow; those a refusal finds on their way are
   //   discarded (`Bodies::expect()`).
   private const int FORM_CREDIT = 512 * 1024;
   // @ Large file segments reopen at most once per 4 KiB of useful credit.
   //   Small files retain byte-granular flow-control behavior, while a peer
   //   cannot turn every one-byte WINDOW_UPDATE on a huge file into a full
   //   open/stat/seek/read/close cycle.
   protected const int FILE_QUANTUM = 4096;
   // @ Decoded heads retain semantic strings and an associative field map;
   //   no raw-header block is kept (`Header->raw` is `''` on HTTP/2). The
   //   factor stays 2 — fail-closed: `$Request->raw` still builds a copy of
   //   the field lines whenever a handler reads it. The logical reservation
   //   deliberately overprices those bytes plus PHP container overhead; it is
   //   a stable security budget, not an RSS estimator.
   protected const int HEAD_LIST_FACTOR = 2;
   protected const int HEAD_FIELD_BYTES = 384;
   protected const int HEAD_BASE_BYTES = 1024;
   // @ HPACK's RFC table size prices names, values and 32 bytes per entry,
   //   but PHP retains two strings plus a tuple/hash bucket per entry. Reserve
   //   the advertised lifetime capacity conservatively before decode so a
   //   semantically-doomed block cannot allocate outside either byte ledger.
   protected const int HPACK_LIST_FACTOR = 2;
   protected const int HPACK_ENTRY_BYTES = 384;
   protected const int HPACK_BASE_BYTES = 1024;
   // @ HPACK's one-slot `:path` memo retains two more strings for the
   //   connection's life: at most 126 Huffman octets and the 201 characters
   //   they decode to (5-bit shortest code) — 160 + 256 bytes in PHP's
   //   allocator bins.
   protected const int HPACK_MEMO_BYTES = 512;
   protected const int NANOSECOND = 1_000_000_000;

   // @ Connection-specific fields forbidden in HTTP/2 requests (RFC 9113 §8.2.2)
   protected const array FORBIDDEN = [
      'connection' => true,
      'keep-alive' => true,
      'proxy-connection' => true,
      'transfer-encoding' => true,
      'upgrade' => true
   ];
   // @ Lowercase HTTP token chars allowed in HTTP/2 regular field names
   protected const string FIELD_NAME = "!#$%&'*+-.0123456789^_`abcdefghijklmnopqrstuvwxyz|~";
   // @ RFC field values allow HTAB; every other C0 control and DEL is invalid
   protected const string FIELD_VALUE_CTLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0a\x0b\x0c\x0d\x0e\x0f"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";
   // @ Pseudo-header values are typed tokens/URI components; any CTL is invalid
   protected const string PSEUDO_VALUE_CTLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";
   // @ Absolute seconds to receive the HTTP/2 connection preface + initial
   //   client SETTINGS on TLS-ALPN `h2` or cleartext `h2c` (H-HSC-18).
   private const int HANDSHAKE_TIMEOUT = 5;
   // @ Fixed wall-second window and ceiling for non-ACK PING / SETTINGS frames
   //   after the initial handshake settles (H-HSC-18).
   private const int CONTROL_WINDOW = 10;
   private const int MAX_CONTROL = 64;
   // @ Per-header-block CONTINUATION frame count cap (bounds empty 9-byte
   //   CONTINUATION floods whose payload adds zero bytes to `$fragments`).
   private const int MAX_CONTINUATIONS = 64;
   // @ Fixed wall-second window ceiling (`CONTROL_WINDOW`) for zero-payload
   //   DATA frames without `END_STREAM` (CVE-2019-9518 empty-frame flood; H-HSC-38).
   private const int MAX_EMPTY_DATA = 32;
   // @ Same-class mirrors of hot HTTP/2 and TCP connection constants (avoids
   //   cross-class FETCH_CLASS_CONSTANT on the frame decode/response hot path).
   private const int FRAME_DATA          = 0x00;
   private const int FRAME_HEADERS       = 0x01;
   private const int FRAME_PRIORITY      = 0x02;
   private const int FRAME_RST_STREAM    = 0x03;
   private const int FRAME_SETTINGS      = 0x04;
   private const int FRAME_PUSH_PROMISE  = 0x05;
   private const int FRAME_PING          = 0x06;
   private const int FRAME_GOAWAY        = 0x07;
   private const int FRAME_WINDOW_UPDATE = 0x08;
   private const int FRAME_CONTINUATION  = 0x09;
   private const int FLAG_ACK            = 0x01;
   private const int FLAG_END_STREAM     = 0x01;
   private const int FLAG_END_HEADERS    = 0x04;
   private const int FLAG_PADDED         = 0x08;
   private const int FLAG_PRIORITY       = 0x20;
   private const int STATUS_ESTABLISHED  = 2;
   // @ Packed `$counters` bit layout (64-bit int; keeps `Decoder_HTTP2` at 76 backed slots / 1,280 B bin):
   //   bits 0..15 = `emptyCount`, bits 16..47 = `retiredFrames`,
   //   bit 48 = `FLAG_EXACT`, bit 49 = `FLAG_WATCH_DIRTY`, bit 50 = `FLAG_HAS_MORE`,
   //   bit 51 = `FLAG_READ_MORE`, bit 52 = `FLAG_PUMPING`, bit 53 = `FLAG_MORE_DATA`,
   //   bit 54 = `FLAG_DRAIN_FAILED`, bit 55 = `FLAG_PARTIAL_HEAD`, bit 56 = `FLAG_PARTIAL_MARKED`,
   //   bit 57 = `FLAG_LATE_TRAILER_CHURN`, bit 58 = `FLAG_INLINE_CONSUMED`,
   //   bit 59 = `FLAG_MEMO_NO_INLINE`, bit 60 = `FLAG_SYNC_HEADS`.
   private const int EMPTY_MASK          = 0xFFFF;
   private const int RETIRED_SHIFT       = 16;
   private const int RETIRED_MASK        = 0xFFFF_FFFF;
   private const int FLAG_EXACT          = 1 << 48;
   private const int FLAG_WATCH_DIRTY    = 1 << 49;
   private const int FLAG_HAS_MORE       = 1 << 50;
   private const int FLAG_READ_MORE      = 1 << 51;
   private const int FLAG_PUMPING        = 1 << 52;
   private const int FLAG_MORE_DATA      = 1 << 53;
   private const int FLAG_DRAIN_FAILED     = 1 << 54;
   private const int FLAG_PARTIAL_HEAD     = 1 << 55;
   private const int FLAG_PARTIAL_MARKED   = 1 << 56;
   private const int FLAG_LATE_TRAILER_CHURN = 1 << 57;
   private const int FLAG_INLINE_CONSUMED    = 1 << 58;
   private const int FLAG_MEMO_NO_INLINE     = 1 << 59;
   private const int FLAG_SYNC_HEADS         = 1 << 60;
   // @ Packed `$refusals` bit layout (64-bit int; preserves exact 76 backed slots / 1,280 B bin):
   //   bits 0..31  = post-retire stream refusals (`0..2^32-1`),
   //   bits 32..39 = per-block CONTINUATION frame count (`0..255`, cap 64),
   //   bit 40      = `FLAG_TABLE_PENDING` (peer changed `SETTINGS_HEADER_TABLE_SIZE` while `$Outbound === null`),
   //   bits 41..52 = interval minimum `SETTINGS_HEADER_TABLE_SIZE` capped to `0..2048`,
   //   bit 53      = `FLAG_TABLE_ZERO` (active outbound table ceiling is `0` while `$Outbound === null`),
   //   bit 54      = `FLAG_TABLE_CAPPED` (peer decoder already signaled `Table::MAX_SIZE` while `$Outbound === null`),
   //   bits 55..56 = `RESPONDED` count (`0..3`) within the current second,
   //   bits 57..62 = `RESPONDED_SEC` (`time() & 0x3F`, 6-bit second stamp; promotes
   //                 on the 4th response in the same wall-clock second so 1–3-request
   //                 short connections and steady `<= 2 req/s` keep-alives stay 0 B
   //                 even under second-boundary pacing jitter).
   private const int REFUSAL_MASK            = 0xFFFF_FFFF;
   private const int CONTINUATION_SHIFT      = 32;
   private const int CONTINUATION_MASK       = 0xFF;
   private const int FLAG_TABLE_PENDING      = 1 << 40;
   private const int TABLE_MIN_SHIFT         = 41;
   private const int TABLE_MIN_MASK          = 0xFFF;
   private const int FLAG_TABLE_ZERO         = 1 << 53;
   private const int FLAG_TABLE_CAPPED       = 1 << 54;
   private const int RESPONDED_SHIFT         = 55;
   private const int RESPONDED_MASK          = 0x3;
   private const int RESPONDED_SEC_SHIFT     = 57;
   private const int RESPONDED_SEC_MASK      = 0x3F;

   // * Config
   /** @var int<0, 4294967295> Advertised + enforced SETTINGS_MAX_CONCURRENT_STREAMS */
   public static int $streams = 128;
   /** @var int Advertised + enforced decoded header list cap (SETTINGS_MAX_HEADER_LIST_SIZE) */
   public static int $list = 16384;
   /** @var int Stream resets tolerated per 10s window before GOAWAY (CVE-2023-44487) */
   public static int $resets = 64;
   /**
    * @var int Aggregate decoded request-body ceiling per HTTP/2 connection
    * (default: 10 MiB). With what its multipart forms keep in memory, the
    * allocator footprint of all of them is bounded by three times this.
    */
   public static int $maxConnectionBodySize = 10 * 1024 * 1024;
   /** @var int HTTP/2-only request-body ceiling per worker (default: 64 MiB). */
   public static int $maxWorkerBodySize = 64 * 1024 * 1024;
   /**
    * @var int Absolute seconds from a decoded opening HEADERS block to
    * END_STREAM. Values below one are clamped to one (fail closed).
    */
   public static int $maxRequestWallTime = 300;
   /**
    * @var int Inbound octets consumed before a WINDOW_UPDATE replenishes the
    * peer (default: half the initial window). Bodies are currently consumed
    * on arrival, so credit flows back as fast as this threshold is crossed;
    * raising it toward the window size delays credit and applies real
    * receive-side backpressure.
    */
   public static int $replenish = 32768;
   /**
    * Compiled matcher for opt-in streamed HTTP/2 request routes evaluated at
    * `HEADERS` time; `null` keeps buffered HTTP/2 at a single null check.
    */
   public static null|Matcher $Streamed = null;
   /**
    * Seconds an opt-in streamed HTTP/2 request may go without >= 16 KiB real
    * DATA progress while its stream receive window is open (default: 30 s).
    */
   public static int $maxStreamIdleTime = 30;
   /**
    * Total wall-clock seconds an opt-in streamed HTTP/2 request body may stay
    * open before timeout (default: 300 s).
    */
   public static int $maxStreamWallTime = 300;

   // * Data
   public Settings $Local;
   public Settings $Remote;
   public HPACK $HPACK;
   public Bodies $Bodies;
   /** Worker-wide reservation for the persistent HPACK decode table. */
   public Buffers $HPACKBuffers;
   /** Worker-wide reservation for protocol-internal receive carry. */
   public Buffers $Buffers;
   /** @var array<int, Stream> */
   private array $RawStreams = [];
   /** @var array<int, Stream> */
   public array $Streams {
      &get {
         if ($this->syncStream !== 0) {
            $this->materialize();
         }
         if (($this->counters & self::FLAG_SYNC_HEADS) !== 0) {
            $this->hydrate();
         }

         return $this->RawStreams;
      }
      set (array $value) {
         if ($this->syncStream !== 0) {
            $this->syncStream = 0;
            $this->syncMeta = null;
         }
         if (($this->counters & self::FLAG_SYNC_HEADS) !== 0) {
            $this->syncHeads = [];
            $this->counters &= ~self::FLAG_SYNC_HEADS;
         }
         $this->RawStreams = $value;
         $this->weighCache = -1;
         $this->opened = count($value);
      }
   }

   // * Metadata
   // # Transport
   // @ Partial-frame carry between reads
   #[Secret]
   public string $buffer;
   // @ Pending control frames, batched into the next write
   public string $outbox;
   // # Flow control
   // @ Connection-level send window (peer-replenished)
   public int $window;
   // @ Connection-level receive window we granted the peer (RFC 9113 §6.9) —
   //   decremented by every DATA payload, credited back by the
   //   WINDOW_UPDATEs we emit; a peer driving it negative is punished
   //   with FLOW_CONTROL_ERROR.
   public int $supply;
   // @ Inbound octets pending replenishment (since our last WINDOW_UPDATE)
   public int $pending;
   // # Streams
   // @ Stream id currently dispatched to the router (0 = none)
   public int $current;
   /**
    * Last-Stream-ID every GOAWAY carries: the highest client stream this
    * connection processed or may still process. Frozen once a graceful
    * GOAWAY announced it (`retire()`): a later GOAWAY never names more.
    */
   public int $last;
   /**
    * Highest client-initiated stream id the peer used, refused ones
    * included: a new stream id must pass it, and a frame on a stream past it
    * names an idle stream.
    */
   public protected(set) int $peak;
   // @ Open stream count
   public int $opened;
   // # Connection state
   public bool $prefaced;
   // @ Whether the client's initial SETTINGS arrived (must directly follow
   //   the preface — RFC 9113 §3.4)
   public bool $settled;
   public bool $closing;
   /** Whether `retire()` announced this connection's end (GOAWAY NO_ERROR). */
   public protected(set) bool $retired;
   // # Header block continuation
   // @ Stream id awaiting CONTINUATION frames (0 = none)
   protected int $expected;
   // @ Accumulated header block fragments
   #[Secret]
   protected string $fragments;
   // @ END_STREAM flag carried by the opening HEADERS frame
   protected bool $ending;
   // @ Whether the pending block is trailers on an already-open stream
   protected bool $trailing;
   // @ Whether the pending HEADERS carried a self-dependent priority field
   //   (RFC 9113 §5.3.1) — resolved as a stream error after HPACK decode
   protected bool $circular;
   // # Rapid-reset accounting
   protected int $churn;
   protected int $since;
   // # Transport back-reference (for Disconnecting teardown)
   protected null|TCP_Packages $Package;
   // @ One deferred continuation for locally-sliced outbound DATA.
   protected bool $scheduled;
   // @ Conservative connection-lifetime price of the advertised HPACK table.
   protected int $HPACKCapacity;
   // @ One monotonic timer for the nearest incomplete request Stream (or
   //   handshake / idle zero-stream deadline when no shorter Stream exists).
   protected int $timer;
   protected int $timerDeadline;
   /** @var null|Closure(): void Reused timer callback (cleared on disarm/disconnect/fail to break $this cycle). */
   private null|Closure $Timer;
   // # Handshake & zero-stream idle hardening (H-HSC-18 / H-HSC-20 / H-HSC-24, private — zero BC surface)
   private int $handshakeDeadline;
   private int $idleDeadline;
   private int $streamAtSec;
   private int $connectedAt;
   private int $abortedAt;
   private int $incompleteSince;
   private int $incompleteAborts;
   private int $uncompletedAborts;
   private bool $uploadProgressed;
   private int $stalledSince;
   private bool $stalledProgressed;
   private bool $windowProgressed;
   private bool $stalledAborted;
   private bool $reclaimable;
   private bool $reclaimIdle;
   private bool $dispatched;
   private bool $parkedResponse;
   private int $incompleteCount;
   private bool $pipelining;
   private string $checkedAuthority;
   private int $dataProgress;
   private int $drainProgress;
   /** @var array<int, int> Monotonic NS output-stall deadlines for parked non-sustained streams. */
   private array $outputDeadlines;
   /** @var array<int, array{offset: int, length: int, head: string}> Lazy read cursors into `Stream::$backlog` (H-HSC-29). */
   private array $backlogOffsets;
   /** @var array<int, int> Per-stream drained bytes since last `$Stream->drained` refresh. */
   private array $streamDrainProgress;
   /** @var array<int, int> Per-stream drained DATA bytes swept on completion in `park()`. */
   private array $streamSent;
   private bool $controlWrote;
   private bool $guardDeferred;
   private bool $guardExpired;
   private int $queuedDispatches;
   private int $budgetWindow;
   private int $budgetRefusals;
   private int $refusals;
   // # Packed post-settle control-frame rate window (`($window << 16) | $count`, H-HSC-18)
   private int $controlFrame;
   private int $emptyWindow;
   /** Lazily allocated outbound HPACK dynamic encoder table (`null` while idle / disabled). */
   public private(set) null|Table $Outbound = null;
   // # Packed counters & flags: bits 0..15 `emptyCount`, bits 16..47 `retiredFrames`,
   //   bit 48 `FLAG_EXACT` (`static::class === self::class`), bit 49 `FLAG_WATCH_DIRTY`,
   //   bit 50 `FLAG_HAS_MORE`, bit 51 `FLAG_READ_MORE`, bit 52 `FLAG_PUMPING`,
   //   bit 53 `FLAG_MORE_DATA`, bit 54 `FLAG_DRAIN_FAILED`.
   private int $counters;
   // # O(1) `weigh()` incremental cache: bits 0..31 sum of `$Stream->Buffers->retained`,
   //   bits 32..47 `count($this->RawStreams)`, bits 48..62 `Buffers::$epoch` (`-1` = dirty).
   //   Packing `$counters` + `$weighCache` keeps `Decoder_HTTP2` at 76 backed slots (1,280 B bin).
   private int $weighCache;
   // # Zero-stream synchronous GET / single-packet POST fast path:
   //   `$syncStream` packs `($stream << 32) | $head` (`0` when no unmaterialized sync stream is active);
   //   `$syncMeta` retains `[$method, $target, $map]` only during synchronous dispatch.
   private int $syncStream = 0;
   /** @var array<int, int> Unmaterialized memo-hit pending POST heads in the active read buffer (`stream => head`, each equal to `$memo[8]`). */
   private array $syncHeads = [];
   /** @var null|array{0: string, 1: string, 2: array<string, string|array<int, string>>} */
   #[Secret]
   private null|array $syncMeta = null;
   // # Per-connection 1-slot HPACK header-block memo (evicted on HPACK table
   //   mutation/swap, cleared in `disconnect()` and `fail()`):
   //   `$memoBlock` holds the exact compressed block bytes; `$memo` holds
   //   `[$generation, $encrypted, $method, $scheme, $target, $authority, $map, $size, $head, $list, $HPACK, $URICache, $Streamed]`.
   //   Security boundary: regular headers are strictly allowlisted via
   //   `HPACK::MEMOIZABLE` (no custom headers, `Referer`, `Authorization`,
   //   `Cookie`, or `Proxy-Authorization`); RFC 7541 §7.1.3 never-indexed
   //   literals (`0x10..0x1f`) and table-mutating opcodes (`0x20..0x7f`) are
   //   excluded; `:path` (including query strings) shares the accepted
   //   per-connection threat model of `HPACK::$pathEntry` (`#[Secret]`-redacted,
   //   cleared in `disconnect()` and `fail()`, bypassed on never-indexed
   //   literals, promoted to `$memo` only on a 2nd consecutive identical
   //   sighting, and query parsing capped to flat ASCII `<= 8` keys without
   //   invoking PHP's nested query parser).
   #[Secret]
   private string $memoBlock = '';
   /** @var null|array{0: int, 1: bool, 2: string, 3: string, 4: string, 5: string, 6: array<string, string|array<int, string>>, 7: null|int, 8: int, 9: int, 10: HPACK, 11: null|array{0: string, 1: string, 2: null|array<string, string|string[]>}, 12: null|Matcher} */
   #[Secret]
   private null|array $memo = null;
   // # Zero-copy pipeline cursor, peer-rebind, pending-responses, and Buffers aliases (H-HSC-27)
   private static bool $bound = false;
   private static int $pipelineOffset = 0;
   /** @var int */
   private static mixed $pipelineDepth = 0;
   private static bool $rebound = false;
   private static bool $hasPendingResponses = false;
   /** @var null|Closure(object): bool */
   private static null|Closure $HasPending = null;
   private static int $buffersEpoch = 0;
   private static int $buffersTotal = 0;
   /** @var null|Closure(TCP_Packages, self): void */
   private static null|Closure $UseOffset = null;
   /** @var null|Closure(TCP_Packages, self, int, bool, int): void */
   private static null|Closure $MarkReclaim = null;
   /** @var null|Closure(TCP_Packages, self): void */
   private static null|Closure $ClearReclaim = null;
   /** @var null|Closure(TCP_Packages): void */
   private static null|Closure $SyncRead = null;
   /** @var null|Closure(Connection): int */
   private static null|Closure $ReadActivity = null;
   /** @var null|Closure(HPACK, string, int, int=): (null|array<int, array{0: string, 1: string, 2: int}>) */
   private static null|Closure $Expand = null;
   /** @var null|Closure(string, string): int */
   private static null|Closure $Classify = null;
   /** @var null|Closure(object): int */
   private static null|Closure $HPACKGen = null;
   /** @var null|Closure(object, int): void */
   private static null|Closure $HPACKTotal = null;
   /** @var null|Closure(object, array{0: string, 1: string, 2: null|array<string, string|string[]>}): void */
   private static null|Closure $Prime = null;
   /** @var null|Closure(Request, TCP_Packages, string, string, array<string, string|array<int, string>>, string, int): void */
   private static null|Closure $Adopt = null;
   /** @var null|Closure(Request, StreamBody): void */
   private static null|Closure $InstallStream = null;
   /** What a form parser gets in place of the connection's package. */
   private static null|Packages $Carrier = null;
   /** @var null|WeakMap<self, int> Active deferred post-stream Fiber slots per `Decoder_HTTP2` (`SETTINGS_MAX_CONCURRENT_STREAMS`). */
   private static null|WeakMap $Deferred = null;
   /** Aggregate deferred post-stream Fiber slots across all live instances (zero-slot hot-path scalar guard). */
   private static int $deferredTotal = 0;


   public function __construct ()
   {
      // * Data
      $Local = new Settings;
      $Local->streams = static::$streams;
      $Local->list = static::$list;
      $this->Local = $Local;
      $this->Remote = new Settings;
      $this->HPACK = new HPACK($Local->table);
      $this->Bodies = new Bodies(
         static::$maxConnectionBodySize,
         static::$maxWorkerBodySize
      );
      $this->HPACKBuffers = new Buffers;
      $this->Buffers = new Buffers;

      // * Metadata
      $this->buffer = '';
      $this->outbox = '';
      $this->window = 65535;
      $this->supply = $Local->window;
      $this->pending = 0;
      $this->current = 0;
      $this->last = 0;
      $this->peak = 0;
      $this->opened = 0;
      $this->prefaced = false;
      $this->settled = false;
      $this->closing = false;
      $this->retired = false;
      $this->expected = 0;
      $this->fragments = '';
      $this->ending = false;
      $this->trailing = false;
      $this->circular = false;
      $this->churn = 0;
      $this->since = 0;
      $this->Package = null;
      $this->scheduled = false;
      $this->HPACKCapacity = self::estimate($Local->table);
      $this->timer = 0;
      $this->timerDeadline = 0;
      $this->Timer = null;
      $this->handshakeDeadline = 0;
      $this->idleDeadline = 0;
      $this->streamAtSec = 0;
      $this->connectedAt = 0;
      $this->abortedAt = 0;
      $this->incompleteSince = 0;
      $this->incompleteAborts = 0;
      $this->uncompletedAborts = 0;
      $this->uploadProgressed = false;
      $this->stalledSince = 0;
      $this->stalledProgressed = false;
      $this->windowProgressed = false;
      $this->stalledAborted = false;
      $this->reclaimable = false;
      $this->reclaimIdle = false;
      $this->dispatched = false;
      $this->parkedResponse = false;
      $this->incompleteCount = 0;
      $this->pipelining = false;
      $this->checkedAuthority = '';
      $this->dataProgress = 0;
      $this->drainProgress = 0;
      $this->outputDeadlines = [];
      $this->backlogOffsets = [];
      $this->streamDrainProgress = [];
      $this->streamSent = [];
      $this->controlWrote = false;
      $this->guardDeferred = false;
      $this->guardExpired = false;
      $this->queuedDispatches = 0;
      $this->budgetWindow = 0;
      $this->budgetRefusals = 0;
      $this->refusals = 0;
      $this->controlFrame = 0;
      $this->emptyWindow = 0;
      $this->Outbound = null;
      $this->counters = static::class === self::class ? self::FLAG_EXACT : 0;
      $this->weighCache = -1;
      $this->syncStream = 0;
      $this->syncMeta = null;
      $this->syncHeads = [];
      $this->counters &= ~self::FLAG_SYNC_HEADS;
      $this->memoBlock = '';
      $this->memo = null;
      $this->RawStreams = [];
   }

   /**
    * A copy would share the connection's live HPACK state, Buffers ledgers,
    * and stream table — and end them when either copy disconnects or fails —
    * so none is made.
    *
    * @throws LogicException Always: instantiate a new Decoder_HTTP2 per connection.
    */
   public function __clone (): void
   {
      throw new LogicException('Decoder_HTTP2: a decoder is connection-scoped and cannot be cloned.');
   }

   public function decode (Packages $Package, string $buffer, int $size): States
   {
      if (self::$bound === false) {
         self::bind();
      }

      /** @var TCP_Packages $Package */
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      if ($this->Package === null) {
         $this->Package = $Package;
         if ($this->connectedAt === 0) {
            $this->connectedAt = time();
         }
         if ($this->settled === false && $this->handshakeDeadline === 0) {
            $this->handshakeDeadline = self::span(self::HANDSHAKE_TIMEOUT);
         }
      }
      $this->pipelining = false;
      $this->counters &= ~self::FLAG_HAS_MORE;
      if (
         $this->parkedResponse
         && self::$pipelineDepth === 0
         && $Package->pendingBuffer === ''
         && (self::$hasPendingResponses === false || (self::$HasPending !== null && (self::$HasPending)($Package) === false))
         && $Package->writeRegistered === false
      ) {
         $this->parkedResponse = false;
      }

      // @ Activity-driven fallback for both absolute request deadlines and
      //   output stalls. Incomplete requests also own a monotonic reactor
      //   timer, so expiry does not depend on another peer frame arriving.
      //   Skipped in O(1) when settled with no idle deadline and no open streams,
      //   and on pipelined re-entry (`$pipelineDepth > 0`) while no deadline can fire.
      if (
         $this->settled === false
         || $this->idleDeadline > 0
         || $this->opened > 0
      ) {
         $shouldExpire = self::$pipelineDepth === 0
            || $this->settled === false
            || $this->outputDeadlines !== [];
         if ($shouldExpire === false) {
            $nowNS = null;
            if ($this->idleDeadline > 0) {
               if ($this->timer === 0 || $this->timerDeadline === 0) {
                  $shouldExpire = true;
               }
               else {
                  $nowNS = (int) hrtime(true);
                  $shouldExpire = $nowNS >= $this->idleDeadline;
               }
            }
            if ($shouldExpire === false && $this->incompleteCount > 0) {
               if ($this->timer === 0 || $this->timerDeadline === 0) {
                  $shouldExpire = true;
               }
               else {
                  $nowNS ??= (int) hrtime(true);
                  $shouldExpire = $nowNS >= $this->timerDeadline;
               }
            }
         }
         if ($shouldExpire && $this->expire()) {
            if (
               $Package->rejected
               || $Connection->status > self::STATUS_ESTABLISHED
               || $Package->lingering > 0
            ) {
               return States::Rejected;
            }
            $this->watch();
         }
      }
      // ! Assemble the work buffer: carried partial bytes + this read.
      //   On pipelined re-entry (`$startOffset > 0`), frame 0 already emptied
      //   `$this->buffer`, so frames 1..N decode straight out of `$buffer`
      //   without O(n²) `substr()` tail copies (H-HSC-27).
      $startOffset = self::$pipelineOffset;
      $inputSize = $size - $startOffset;
      if ($startOffset > 0 && $this->buffer === '') {
         $work = $buffer;
         $carried = 0;
         $length = $size;
         $offset = $startOffset;
      }
      else {
         $input = $startOffset > 0 ? substr($buffer, $startOffset) : $buffer;
         if ($this->buffer === '') {
            $work = $input;
            $carried = 0;
         }
         else {
            $work = "{$this->buffer}{$input}";
            $carried = strlen($this->buffer);
            $this->buffer = '';
            // @ The partial frame moved into this callback's local work buffer.
            //   Keep only any still-persistent CONTINUATION fragments charged.
            $this->reserve($this->measure());
         }
         $length = $carried + $inputSize;
         $offset = 0;
         $startOffset = 0;
      }

      // ? Connection preface (RFC 9113 §3.4) — also sent over TLS-ALPN
      if ($this->prefaced === false) {
         if ($length < 24) {
            // ? Fail fast when an initial prefix already diverges from `PRI * HTTP/2.0...`
            if (strncmp($work, HTTP2::PREFACE, $length) !== 0) {
               return $this->fail($Package, Errors::Protocol, 'invalid preface');
            }
            if (
               $this->reserve(
                  Buffers::weigh(strlen($work)) + Buffers::weigh(strlen($this->fragments))
               ) === false
            ) {
               return $this->fail(
                  $Package,
                  Errors::EnhanceYourCalm,
                  'retained input budget exceeded'
               );
            }
            $this->buffer = $work;
            if ($this->reclaimable === false) {
               $this->mark($Package, time());
            }
            else {
               $this->sync($Package);
            }
            $this->watch();
            $Package->consumed = $inputSize;
            return States::Incomplete;
         }
         if (strncmp($work, HTTP2::PREFACE, 24) !== 0) {
            return $this->fail($Package, Errors::Protocol, 'invalid preface');
         }

         $offset = 24;
         $this->prefaced = true;
         // @ Our SETTINGS lead every HTTP/2 connection (RFC 9113 §3.4)
         $this->outbox .= Frame::pack(self::FRAME_SETTINGS, 0, 0, $this->Local->pack());
      }

      $dataQuantumHit = false;
      $pump = false;

      // @@ Frame loop
      while ($length - $offset >= 9) {
         // @ Inline 9-byte HTTP/2 frame header decode (zero `unpack()` array allocation)
         $payload = (ord($work[$offset]) << 16)
            | (ord($work[$offset + 1]) << 8)
            | ord($work[$offset + 2]);
         $type = ord($work[$offset + 3]);
         $flags = ord($work[$offset + 4]);
         $stream = ((ord($work[$offset + 5]) & 0x7f) << 24)
            | (ord($work[$offset + 6]) << 16)
            | (ord($work[$offset + 7]) << 8)
            | ord($work[$offset + 8]);

         // ? Frame larger than our advertised SETTINGS_MAX_FRAME_SIZE
         if ($payload > $this->Local->frame) {
            return $this->fail($Package, Errors::FrameSize, 'frame size exceeded');
         }
         // ? Frame payload not fully buffered yet
         if ($length - $offset < 9 + $payload) {
            break;
         }

         $data = $payload === 0 ? '' : substr($work, $offset + 9, $payload);
         $offset += 9 + $payload;

         // ? A header block in progress admits only its own CONTINUATION
         if ($this->expected !== 0 && ($type !== self::FRAME_CONTINUATION || $stream !== $this->expected)) {
            return $this->fail($Package, Errors::Protocol, 'expected CONTINUATION');
         }

         // ? The preface must be followed by the client's SETTINGS (RFC 9113 §3.4)
         if (
            $this->settled === false
            && ($type !== self::FRAME_SETTINGS || ($flags & self::FLAG_ACK) !== 0)
         ) {
            return $this->fail($Package, Errors::Protocol, 'SETTINGS must follow the preface');
         }

         switch ($type) {
            case self::FRAME_DATA:
               // ? DATA requires an existing stream
               if ($stream === 0 || $stream > $this->peak) {
                  return $this->fail($Package, Errors::Protocol, 'DATA on idle stream');
               }
               if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && isSet($this->syncHeads[$stream])) {
                  $state = $this->redeem($Package, $stream, $flags, $payload, $data, $offset, $length, $startOffset, $carried);
                  if ($state !== null) {
                     return $state;
                  }
               }
               $Stream = $this->RawStreams[$stream] ?? null;

               // ? Receive flow control (RFC 9113 §6.9): DATA beyond the
               //   window we granted (initial + our WINDOW_UPDATEs) is a
               //   connection error. Padding counts.
               $this->supply -= $payload;
               if ($this->supply < 0) {
                  return $this->fail($Package, Errors::FlowControl, 'connection window exceeded');
               }

               // @ Connection-level replenish — credit flows back as the
               //   body is consumed (bodies are consumed on arrival)
               $this->pending += $payload;
               if ($this->pending >= static::$replenish) {
                  $this->outbox .= Frame::pack(
                     self::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $this->pending)
                  );
                  $this->supply += $this->pending;
                  $this->pending = 0;
               }

               // ? DATA on a closed / half-closed (remote) stream
               if ($Stream === null || $Stream->ended) {
                  // ? RFC 9113 §6.8: discard in-flight DATA for streams opened
                  //   above our announced GOAWAY Last-Stream-ID without charging
                  //   rapid-reset churn (bounded against post-retire 0-byte floods).
                  if ($Stream === null && $this->retired && $stream > $this->last) {
                     $retired = (($this->counters >> self::RETIRED_SHIFT) & self::RETIRED_MASK) + 1;
                     if ($retired > max(256, static::$streams * 4)) {
                        return $this->fail($Package, Errors::EnhanceYourCalm, 'post-retire data flood');
                     }
                     $this->counters = ($this->counters & ~(self::RETIRED_MASK << self::RETIRED_SHIFT))
                        | (($retired <= self::RETIRED_MASK ? $retired : self::RETIRED_MASK) << self::RETIRED_SHIFT);
                     break;
                  }
                  $this->discard($stream, $payload, ($flags & self::FLAG_END_STREAM) !== 0);
                  break;
               }

               // ? Stream-level receive window (RFC 9113 §6.9) — the whole
               //   payload counts, padding included
               $Stream->supply -= $payload;
               if ($Stream->supply < 0) {
                  $this->reset($stream, Errors::FlowControl);
                  break;
               }

               // ? Padding validation
               if (($flags & self::FLAG_PADDED) !== 0) {
                  if ($payload === 0) {
                     return $this->fail($Package, Errors::Protocol, 'padded empty DATA');
                  }
                  $padding = ord($data[0]);
                  if ($padding + 1 > $payload) {
                     return $this->fail($Package, Errors::Protocol, 'padding exceeds payload');
                  }
                  $data = substr($data, 1, $payload - 1 - $padding);
               }

               // ? CVE-2019-9518 (H-HSC-38): bound zero-payload DATA frames
               //   without END_STREAM across EVERY open stream (buffered,
               //   opt-in streamed, failed-reader, or parked early-answer).
               if ($data === '' && ($flags & self::FLAG_END_STREAM) === 0 && $this->meter($Package)) {
                  return States::Rejected;
               }

               // ?: Parked early response OR opt-in streamed HTTP/2 request
               //    body — outlined to `deliver()` to keep `decode()` compact
               //    for the buffered HTTP/2 POST Tracing JIT hot path.
               if ($Stream->Reader !== null || ($Stream->responded && $Stream->sustained === false)) {
                  $this->deliver(
                     $Connection,
                     $Stream,
                     $data,
                     $payload,
                     ($flags & self::FLAG_END_STREAM) !== 0
                  );
                  break;
               }

               // ! Reserve BEFORE concatenation: a multiplexed peer must not
               //   transiently exceed either the per-stream, per-connection,
               //   or per-worker decoded-body ceiling. deny() closes the
               //   stream and releases every byte it already owned.
               $bytes = strlen($data);
               $held = strlen($Stream->body);
               $received = $held + $bytes;
               $limit = Request::$maxBodySize;
               // ? The parser already took part of a form: count it whole
               $form = $Stream->Downloading !== null;
               if ($form) {
                  $received = $Stream->received += $bytes;
                  $limit = Request::$maxFileSize;
               }
               if ($received > $limit || $this->Bodies->reserve($bytes, $held) === false) {
                  if ($this->refuse($stream, 413) !== null) {
                     return States::Rejected;
                  }
                  break;
               }
               $Stream->body .= $data;
               // ? A form goes to its parser a batch at a time; the last one
               //   goes in dispatch(), which ends it
               if ($form && $held + $bytes >= self::FORM_BATCH && ($flags & self::FLAG_END_STREAM) === 0) {
                  $code = $this->ingest($Stream);
                  if ($code !== 0) {
                     if ($this->refuse($stream, $code) !== null) {
                        return States::Rejected;
                     }
                     break;
                  }
               }
               if ($bytes > 0) {
                  $this->dataProgress += $bytes;
                  $incompleteLatched = $this->incompleteAborts !== 0
                     && $this->incompleteAborts >= ($this->dispatched ? 2 : 1);
                  $siblingAllowed = $incompleteLatched
                     && ($flags & self::FLAG_END_STREAM) === 0
                     && $this->dispatched
                     && $this->Bodies->latchedPeak !== 0
                     && $stream <= $this->Bodies->latchedPeak
                     && $this->Bodies->advance($stream, $bytes);
                  if ($siblingAllowed || ($incompleteLatched === false && $this->dataProgress >= 4_096)) {
                     if ($incompleteLatched === false) {
                        $this->dataProgress = 0;
                     }
                     $now = time();
                     // ? Refresh incomplete-upload age ONLY when not flow-stalled
                     //   (an unblocked concurrent download with `reclaimable === false`
                     //   still allows active uploads to refresh; single browser cancel
                     //   of a progressing download already clears `$stalledSince = 0`)
                     //   and the peer is not cycling stream aborts (H-HSC-20).
                     //   Under DEC-16, a sibling upload that was already open and
                     //   transferring >= 4 KiB BEFORE a refusal retains its lease
                     //   while it keeps sending >= 4 KiB per interval, while new
                     //   rotating uploads remain blocked by `$latchedPeak`.
                     if (
                        ($this->stalledSince === 0 || $this->reclaimable === false)
                        && ($this->abortedAt === 0 || ($now - $this->abortedAt) >= 10)
                        && $this->guardExpired === false
                     ) {
                        $dataQuantumHit = true;
                        $this->incompleteSince = $now;
                        $Connection->used = $now;
                        if ($this->stalledSince === 0) {
                           if ($siblingAllowed) {
                              $idleTimeout = TCP_Server_CLI::$connectionIdleTimeout;
                              $this->idleDeadline = $idleTimeout > 0 ? self::span($idleTimeout) : 0;
                              $this->guardDeferred = false;
                              $this->watch();
                           }
                           else {
                              $wasIdle = $this->idleDeadline;
                              $this->idleDeadline = 0;
                              $this->guardDeferred = false;
                              if ($this->dispatched) {
                                 $this->uploadProgressed = true;
                              }
                              if ($wasIdle > 0 && $this->timer > 0 && $this->timerDeadline === $wasIdle) {
                                 $this->watch();
                              }
                           }
                        }
                        if ($this->reclaimable && $this->reclaimIdle === false) {
                           $this->mark($Package, $now, idle: false);
                        }
                     }
                  }
               }

               // @ Stream-level replenish while the body is still flowing
               $Stream->pending += $payload;
               if (($flags & self::FLAG_END_STREAM) === 0) {
                  if ($Stream->pending >= static::$replenish) {
                     $this->outbox .= Frame::pack(
                        self::FRAME_WINDOW_UPDATE, 0, $stream, pack('N', $Stream->pending)
                     );
                     $Stream->supply += $Stream->pending;
                     $Stream->pending = 0;
                  }
                  break;
               }

               // @ END_STREAM — the request is complete
               $endedDeadline = $Stream->deadline;
               $Stream->ended = true;
               $this->incompleteCount--;
               $Stream->deadline = 0;
               if ($this->Bodies->latchedPeak !== 0) {
                  $this->Bodies->drop($stream);
               }
               if (
                  $endedDeadline > 0
                  && (
                     $this->timer === 0
                     || $this->timerDeadline === 0
                     || $endedDeadline <= $this->timerDeadline
                     || ($this->idleDeadline > 0 && $this->timerDeadline === $this->idleDeadline)
                     || ($this->incompleteCount === 0 && $this->outputDeadlines === [])
                  )
               ) {
                  if (
                     ($this->counters & self::FLAG_EXACT) !== 0
                     && $this->incompleteCount === 0
                     && $this->timer === 0
                     && $this->outputDeadlines === []
                     && $this->idleDeadline === 0
                     && $this->handshakeDeadline === 0
                  ) {
                     $this->counters &= ~self::FLAG_WATCH_DIRTY;
                  }
                  else if (
                     $startOffset > 0
                     && $offset < $length
                     && $this->incompleteCount > 0
                     && $this->timer > 0
                     && $this->timerDeadline > 0
                     && $endedDeadline <= $this->timerDeadline
                     && ($this->idleDeadline === 0 || $this->timerDeadline !== $this->idleDeadline)
                  ) {
                     $this->counters |= self::FLAG_WATCH_DIRTY;
                  }
                  else {
                     $this->watch();
                  }
               }
               if ($this->dispatch($Package, $Stream)) {
                  $hasMore = $offset < $length;
                  $Package->consumed = $offset - $startOffset - $carried;
                  if ($pump) {
                     $pump = false;
                     if (
                        $this->scheduled === false
                        && self::wait($Package) === false
                        && $this->owe()
                     ) {
                        if (isset(TCP_Server_CLI::$Event)) {
                           $this->schedule();
                        }
                        else {
                           $this->pump($Package);
                           if (
                              $Package->rejected
                              || $Connection->status > self::STATUS_ESTABLISHED // @phpstan-ignore greater.alwaysFalse (pump() may close the connection)
                              || $Package->lingering > 0
                           ) {
                              return $this->abandon($form);
                           }
                        }
                     }
                  }
                  // ! A deferred application response returns no encoder wire,
                  //   so control frames cannot rely on response piggybacking.
                  //   Transfer them to the accounting transport writer before
                  //   this Complete boundary can hand execution to the router.
                  if ($this->outbox !== '' && ($this->flush($Package) === false || self::check($Package) === false)) {
                     return $this->abandon($form);
                  }
                  if (
                     ($this->counters & self::FLAG_WATCH_DIRTY) !== 0
                     && ($hasMore === false || ($this->timer === 0 && $this->incompleteCount > 0))
                  ) {
                     $this->watch();
                  }
                  if ($startOffset === 0 && $hasMore && $Package->consumed > 0) {
                     self::opt($Package, $this);
                     $this->counters |= self::FLAG_HAS_MORE;
                  }
                  else {
                     $this->counters &= ~self::FLAG_HAS_MORE;
                  }
                  $this->pipelining = $startOffset > 0 && $hasMore;
                  return States::Complete;
               }
               break;

            case self::FRAME_HEADERS:
               if ($stream === 0) {
                  return $this->fail($Package, Errors::Protocol, 'HEADERS on stream 0');
               }

               // ? Padding / priority field stripping
               if (($flags & self::FLAG_PADDED) !== 0) {
                  if ($payload === 0) {
                     return $this->fail($Package, Errors::Protocol, 'padded empty HEADERS');
                  }
                  $padding = ord($data[0]);
                  $data = substr($data, 1);
                  if ($padding > strlen($data)) {
                     return $this->fail($Package, Errors::Protocol, 'padding exceeds payload');
                  }
                  if ($padding > 0) {
                     $data = substr($data, 0, -$padding);
                  }
               }
               $this->circular = false;
               if (($flags & self::FLAG_PRIORITY) !== 0) {
                  // @ Priority signaling is deprecated (RFC 9113 §5.3) — the
                  //   tree is ignored, but a stream depending on itself is
                  //   still a stream error (§5.3.1), resolved after HPACK.
                  if (strlen($data) < 5) {
                     return $this->fail($Package, Errors::FrameSize, 'short priority field');
                  }
                  /** @var array{1: int} $dependency */
                  $dependency = unpack('N', $data);
                  if (($dependency[1] & 0x7fffffff) === $stream) {
                     $this->circular = true;
                  }
                  $data = substr($data, 5);
               }

               // # Trailers: HEADERS on an already-open stream (hydrate queued `$syncHeads` match first, `R2-02`)
               if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && isSet($this->syncHeads[$stream])) {
                  if ($this->hydrate() === false) {
                     return States::Rejected;
                  }
               }
               $Stream = ($this->RawStreams !== [] && $stream <= $this->peak)
                  ? ($this->RawStreams[$stream] ?? null)
                  : null;
               if ($Stream !== null) {
                  // ? Trailers must end the stream (RFC 9113 §8.1)
                  if ($Stream->ended || ($flags & self::FLAG_END_STREAM) === 0) {
                     return $this->fail($Package, Errors::Protocol, 'HEADERS on open stream without END_STREAM');
                  }
                  if (($this->counters & self::FLAG_LATE_TRAILER_CHURN) !== 0) {
                     $this->counters &= ~self::FLAG_LATE_TRAILER_CHURN;
                  }
                  $this->trailing = true;
               }
               else if (
                  ($stream & 1) !== 0
                  && $stream <= $this->peak
                  && ($flags & self::FLAG_END_STREAM) !== 0
               ) {
                  $earlyForgotten = $this->Bodies->forget($stream);
                  $endedConsumed = $this->Bodies->consume($stream);
                  if ($earlyForgotten || $endedConsumed) {
                     // ? Late trailing HEADERS in flight for a stream we just
                     //   early-answered or refused/reset/expired (DEC-18, RFC 9113 §5.1):
                     //   still decode HPACK so connection compression state stays
                     //   synchronized, then drop in resolve()/finalize() (charging churn
                     //   when the stream ended by refusal/reset/expiry).
                     $this->trailing = true;
                     if ($endedConsumed) {
                        $this->counters |= self::FLAG_LATE_TRAILER_CHURN;
                     }
                     else if (($this->counters & self::FLAG_LATE_TRAILER_CHURN) !== 0) {
                        $this->counters &= ~self::FLAG_LATE_TRAILER_CHURN;
                     }
                  }
                  else {
                     return $this->fail($Package, Errors::Protocol, 'invalid stream id');
                  }
               }
               else {
                  // ? New stream ids are odd and strictly increasing
                  if (($stream & 1) === 0 || $stream <= $this->peak) {
                     return $this->fail($Package, Errors::Protocol, 'invalid stream id');
                  }
                  $this->trailing = false;
               }

               $this->ending = ($flags & self::FLAG_END_STREAM) !== 0;

               // ?: Block complete in one frame?
               if (($flags & self::FLAG_END_HEADERS) !== 0) {
                  $trailed = $this->trailing;
                  if (
                     $this->ending === false
                     && $offset < $length
                     && ($this->counters & self::FLAG_EXACT) !== 0
                  ) {
                     // @ Single-packet inline buffered POST peek (D6 zero-stream fast lane):
                     //   zero-alloc `ord()` header probe rejects multi-frame DATA and pipelined
                     //   HEADERS before touching `unpack()` or `substr()`.
                     if (
                        $trailed === false
                        && $this->circular === false
                        && (($this->counters & self::FLAG_MEMO_NO_INLINE) === 0 || $data !== $this->memoBlock)
                        && $offset + 9 <= $length
                        && ord($work[$offset + 3]) === self::FRAME_DATA
                        && (ord($work[$offset + 4]) & (self::FLAG_PADDED | self::FLAG_END_STREAM)) === self::FLAG_END_STREAM
                        && (
                           ((ord($work[$offset + 5]) & 0x7f) << 24)
                           | (ord($work[$offset + 6]) << 16)
                           | (ord($work[$offset + 7]) << 8)
                           | ord($work[$offset + 8])
                        ) === $stream
                     ) {
                        $inlineLen = (ord($work[$offset]) << 16)
                           | (ord($work[$offset + 1]) << 8)
                           | ord($work[$offset + 2]);
                        if (
                           $offset + 9 + $inlineLen <= $length
                           && $inlineLen <= 16_384
                           && $inlineLen <= $this->Local->window
                           && $inlineLen <= $this->supply
                           && $inlineLen <= Request::$maxBodySize
                        ) {
                           if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                              return States::Rejected;
                           }
                           $this->counters |= self::FLAG_READ_MORE;
                           $state = $this->absorb($Package, $stream, $data, $work, $offset + 9, $inlineLen);
                           $this->counters &= ~self::FLAG_READ_MORE;
                           if (($this->counters & self::FLAG_INLINE_CONSUMED) !== 0) {
                              $this->counters &= ~self::FLAG_INLINE_CONSUMED;
                              $offset += 9 + $inlineLen;
                           }
                        }
                        else {
                           if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                              return States::Rejected;
                           }
                           $this->counters |= self::FLAG_READ_MORE;
                           $state = $this->resolve($Package, $stream, $data);
                           $this->counters &= ~self::FLAG_READ_MORE;
                        }
                     }
                     else if (
                        $trailed === false
                        && $this->circular === false
                        && ($this->counters & self::FLAG_MEMO_NO_INLINE) === 0
                        && $this->memo !== null
                        && $data === $this->memoBlock
                        && $this->RawStreams === []
                        && $this->syncStream === 0
                        && $offset + 9 <= $length
                        && (
                           ord($work[$offset + 3]) === self::FRAME_HEADERS
                           || (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && ord($work[$offset + 3]) === self::FRAME_DATA)
                        )
                        && $this->enqueue($Package, $Connection, $stream)
                     ) {
                        $state = null;
                     }
                     else {
                        if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                           return States::Rejected;
                        }
                        $this->counters |= self::FLAG_READ_MORE;
                        $state = $this->resolve($Package, $stream, $data);
                        $this->counters &= ~self::FLAG_READ_MORE;
                     }
                  }
                  else {
                     if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                        return States::Rejected;
                     }
                     $state = $this->resolve($Package, $stream, $data);
                  }
                  if ($state !== null) {
                     if ($state === States::Complete) {
                        $hasMore = $offset < $length;
                        $Package->consumed = $offset - $startOffset - $carried;
                        if ($pump) {
                           $pump = false;
                           if (
                              $this->scheduled === false
                              && self::wait($Package) === false
                              && $this->owe()
                           ) {
                              if (isset(TCP_Server_CLI::$Event)) {
                                 $this->schedule();
                              }
                              else {
                                 if ($this->syncStream !== 0 && $this->materialize() === null) {
                                    return $Package->rejected // @phpstan-ignore ternary.alwaysFalse (materialize() may reject $Package via fail())
                                       ? States::Rejected
                                       : $this->fail(
                                          $Package,
                                          Errors::EnhanceYourCalm,
                                          'retained request head budget exceeded'
                                       );
                                 }
                                 $this->pump($Package);
                                 if (
                                    $Package->rejected
                                    || $Connection->status > self::STATUS_ESTABLISHED // @phpstan-ignore greater.alwaysFalse (pump() may close the connection)
                                    || $Package->lingering > 0
                                 ) {
                                    return $this->abandon($trailed);
                                 }
                              }
                           }
                        }
                        if ($this->outbox !== '' && ($this->flush($Package) === false || self::check($Package) === false)) {
                           return $this->abandon($trailed);
                        }
                        if (($this->counters & self::FLAG_WATCH_DIRTY) !== 0) {
                           $this->watch();
                        }
                        if ($startOffset === 0 && $hasMore && $Package->consumed > 0) {
                           self::opt($Package, $this);
                           $this->counters |= self::FLAG_HAS_MORE;
                        }
                        else {
                           $this->counters &= ~self::FLAG_HAS_MORE;
                        }
                        $this->pipelining = $startOffset > 0 && $hasMore;
                     }
                     return $state;
                  }
                  break;
               }

               // @ Await CONTINUATION frames
               if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                  return States::Rejected;
               }
               if (
                  $this->reserve(
                     Buffers::weigh(strlen($this->buffer)) + Buffers::weigh(strlen($data))
                  ) === false
               ) {
                  return $this->fail(
                     $Package,
                     Errors::EnhanceYourCalm,
                     'retained input budget exceeded'
                  );
               }
               $this->expected = $stream;
               $this->fragments = $data;
               $this->refusals &= ~(self::CONTINUATION_MASK << self::CONTINUATION_SHIFT);
               break;

            case self::FRAME_CONTINUATION:
               // ? Stray CONTINUATION (no block in progress)
               if ($this->expected === 0) {
                  return $this->fail($Package, Errors::Protocol, 'stray CONTINUATION');
               }

               // ? Per-block CONTINUATION frame count cap (bounds empty-frame floods)
               $continuations = (($this->refusals >> self::CONTINUATION_SHIFT) & self::CONTINUATION_MASK) + 1;
               $this->refusals = ($this->refusals & ~(self::CONTINUATION_MASK << self::CONTINUATION_SHIFT))
                  | (($continuations & self::CONTINUATION_MASK) << self::CONTINUATION_SHIFT);
               if ($continuations > self::MAX_CONTINUATIONS) {
                  return $this->fail($Package, Errors::EnhanceYourCalm, 'too many CONTINUATION frames');
               }

               // ? Compressed accumulation cap — CONTINUATION flood guard
               $fragmentBytes = strlen($this->fragments);
               $dataBytes = strlen($data);
               $fragmentLimit = static::$list > intdiv(PHP_INT_MAX, 2)
                  ? PHP_INT_MAX
                  : 2 * static::$list;
               if ($dataBytes > $fragmentLimit - $fragmentBytes) {
                  return $this->fail($Package, Errors::EnhanceYourCalm, 'header block too large');
               }
               if (
                  $this->reserve(
                     Buffers::weigh(strlen($this->buffer))
                     + Buffers::weigh($fragmentBytes + $dataBytes)
                  ) === false
               ) {
                  return $this->fail(
                     $Package,
                     Errors::EnhanceYourCalm,
                     'retained input budget exceeded'
                  );
               }
               $this->fragments .= $data;

               // ?: Block complete?
               if (($flags & self::FLAG_END_HEADERS) !== 0) {
                  $this->expected = 0;
                  $this->refusals &= ~(self::CONTINUATION_MASK << self::CONTINUATION_SHIFT);
                  $block = $this->fragments;
                  $this->fragments = '';
                  $trailed = $this->trailing;
                  // @ Ownership moved to the event-local HPACK decode input.
                  $this->reserve($this->measure());
                  if (
                     $this->ending === false
                     && $offset < $length
                     && ($this->counters & self::FLAG_EXACT) !== 0
                  ) {
                     $this->counters |= self::FLAG_READ_MORE;
                     $state = $this->resolve($Package, $stream, $block);
                     $this->counters &= ~self::FLAG_READ_MORE;
                  }
                  else {
                     $state = $this->resolve($Package, $stream, $block);
                  }
                  if ($state !== null) {
                     if ($state === States::Complete) {
                        $hasMore = $offset < $length;
                        $Package->consumed = $offset - $startOffset - $carried;
                        if ($pump) {
                           $pump = false;
                           if (
                              $this->scheduled === false
                              && self::wait($Package) === false
                              && $this->owe()
                           ) {
                              if (isset(TCP_Server_CLI::$Event)) {
                                 $this->schedule();
                              }
                              else {
                                 if ($this->syncStream !== 0 && $this->materialize() === null) {
                                    return $Package->rejected // @phpstan-ignore ternary.alwaysFalse (materialize() may reject $Package via fail())
                                       ? States::Rejected
                                       : $this->fail(
                                          $Package,
                                          Errors::EnhanceYourCalm,
                                          'retained request head budget exceeded'
                                       );
                                 }
                                 $this->pump($Package);
                                 if (
                                    $Package->rejected
                                    || $Connection->status > self::STATUS_ESTABLISHED // @phpstan-ignore greater.alwaysFalse (pump() may close the connection)
                                    || $Package->lingering > 0
                                 ) {
                                    return $this->abandon($trailed);
                                 }
                              }
                           }
                        }
                        if ($this->outbox !== '' && ($this->flush($Package) === false || self::check($Package) === false)) {
                           return $this->abandon($trailed);
                        }
                        if (($this->counters & self::FLAG_WATCH_DIRTY) !== 0) {
                           $this->watch();
                        }
                        if ($startOffset === 0 && $hasMore && $Package->consumed > 0) {
                           self::opt($Package, $this);
                           $this->counters |= self::FLAG_HAS_MORE;
                        }
                        else {
                           $this->counters &= ~self::FLAG_HAS_MORE;
                        }
                        $this->pipelining = $startOffset > 0 && $hasMore;
                     }
                     return $state;
                  }
               }
               break;

            case self::FRAME_SETTINGS:
               if ($stream !== 0) {
                  return $this->fail($Package, Errors::Protocol, 'SETTINGS on a stream');
               }
               // ?: Peer acknowledged our settings
               if (($flags & self::FLAG_ACK) !== 0) {
                  if ($payload !== 0) {
                     return $this->fail($Package, Errors::FrameSize, 'SETTINGS ACK with payload');
                  }
                  break;
               }

               // ? Rate-limit post-settle non-ACK SETTINGS floods (H-HSC-18)
               $wasSettled = $this->settled;
               if ($wasSettled && $this->pace($Package) !== null) {
                  return States::Rejected;
               }

               // @ Apply, adjusting every open send window by the delta
               $this->settled = true;
               $this->handshakeDeadline = 0;
               if ($wasSettled === false) {
                  if ($this->streamAtSec === 0) {
                     $this->streamAtSec = time();
                  }
                  if ($this->peak === 0 && TCP_Server_CLI::$connectionIdleTimeout > 0) {
                     $this->idleDeadline = self::span(TCP_Server_CLI::$connectionIdleTimeout);
                  }
               }
               $window = $this->Remote->window;
               $error = $this->Remote->parse($data);
               if ($error !== null) {
                  return $this->fail($Package, $error, 'invalid SETTINGS');
               }
               // @ Propagate peer SETTINGS_HEADER_TABLE_SIZE updates in exact
               //   intra-frame order so RFC 7541 §4.2 interval minimums are preserved.
               if ($data !== '') {
                  for ($settingsOffset = 0, $settingsLen = strlen($data); $settingsOffset < $settingsLen; $settingsOffset += 6) {
                     if ($data[$settingsOffset] === "\x00" && $data[$settingsOffset + 1] === "\x01") {
                        /** @var array{1: int<0, 4294967295>} $tablePair */
                        $tablePair = unpack('N', $data, $settingsOffset + 2);
                        $this->tune($tablePair[1]);
                     }
                  }
               }
               $delta = $this->Remote->window - $window;
               if ($delta !== 0 && $this->RawStreams !== []) {
                  foreach ($this->RawStreams as $Stream) {
                     $Stream->window += $delta;
                     // ? RFC 9113 §6.9.2: flow-control window must not exceed 2^31 - 1
                     if ($Stream->window > 2147483647) {
                        return $this->fail($Package, Errors::FlowControl, 'stream window overflow');
                     }
                  }
               }

               $this->outbox .= Frame::pack(self::FRAME_SETTINGS, self::FLAG_ACK, 0);

               // @ Grown windows may unblock parked response tails (coalesced once per decode, H-HSC-25)
               if ($delta > 0 && $this->RawStreams !== []) {
                  $pump = true;
               }
               break;

            case self::FRAME_PING:
               if ($stream !== 0) {
                  return $this->fail($Package, Errors::Protocol, 'PING on a stream');
               }
               if ($payload !== 8) {
                  return $this->fail($Package, Errors::FrameSize, 'PING payload must be 8 octets');
               }
               // ? Bound non-ACK PING floods regardless of open stream count
               //   (H-HSC-18); non-refreshing idle deadline is enforced once
               //   before flushing `$outbox` at the end of `decode()`.
               if (($flags & self::FLAG_ACK) === 0 && $this->pace($Package) !== null) {
                  return States::Rejected;
               }
               // ?: Answer non-ACK pings with the same opaque payload
               if (($flags & self::FLAG_ACK) === 0) {
                  $this->outbox .= Frame::pack(self::FRAME_PING, self::FLAG_ACK, 0, $data);
               }
               break;

            case self::FRAME_WINDOW_UPDATE:
               if ($payload !== 4) {
                  return $this->fail($Package, Errors::FrameSize, 'WINDOW_UPDATE payload must be 4 octets');
               }
               if ($stream !== 0 && ($this->counters & self::FLAG_SYNC_HEADS) !== 0 && isSet($this->syncHeads[$stream])) {
                  if ($this->hydrate() === false) {
                     return States::Rejected;
                  }
               }
               /** @var array{1: int} $update */
               $update = unpack('N', $data);
               $increment = $update[1] & 0x7fffffff;
               // ? Zero increment is a protocol error (RFC 9113 §6.9)
               if ($increment === 0) {
                  if ($stream === 0) {
                     return $this->fail($Package, Errors::Protocol, 'zero WINDOW_UPDATE');
                  }
                  $this->reset($stream, Errors::Protocol);
                  break;
               }

               if ($stream === 0) {
                  $this->window += $increment;
                  // ? Window overflow (RFC 9113 §6.9.1)
                  if ($this->window > 2147483647) {
                     return $this->fail($Package, Errors::FlowControl, 'connection window overflow');
                  }
                  if ($this->window >= 16_384) {
                     $this->windowProgressed = false;
                  }
                  if ($this->RawStreams !== []) {
                     $pump = true;
                  }
                  break;
               }

               // ? WINDOW_UPDATE on an idle stream is a connection error
               //   (RFC 9113 §5.1); on a closed one it is ignored (§6.9).
               if ($stream > $this->peak) {
                  return $this->fail($Package, Errors::Protocol, 'WINDOW_UPDATE on idle stream');
               }

               if ($this->syncStream !== 0 && ($this->syncStream >> 32) === $stream) {
                  if ($this->materialize() === null) {
                     return $Package->rejected
                        ? States::Rejected
                        : $this->fail(
                           $Package,
                           Errors::EnhanceYourCalm,
                           'retained request head budget exceeded'
                        );
                  }
               }

               $Stream = $this->RawStreams[$stream] ?? null;
               if ($Stream !== null) {
                  $Stream->window += $increment;
                  if ($Stream->window > 2147483647) {
                     $this->reset($stream, Errors::FlowControl);
                  }
                  // ? Parked tails live in `backlog` (raw) OR `chunks` (file
                  //   segments) — clients replenishing only the stream window
                  //   (connection window pre-expanded) must resume both.
                  else if ($Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks)) {
                     $pump = true;
                  }
               }
               break;

            case self::FRAME_RST_STREAM:
               if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
                  return States::Rejected;
               }
               if ($stream === 0) {
                  return $this->fail($Package, Errors::Protocol, 'RST_STREAM on stream 0');
               }
               if ($payload !== 4) {
                  return $this->fail($Package, Errors::FrameSize, 'RST_STREAM payload must be 4 octets');
               }
               // ? RST on an idle (never opened) stream
               if ($stream > $this->peak) {
                  return $this->fail($Package, Errors::Protocol, 'RST_STREAM on idle stream');
               }

               // @ Rapid-reset mitigation (CVE-2023-44487): count client
               //   aborts inside a 10s window — for BOTH open streams (audit
               //   M4: even when `responded` was already set under a zero send
               //   window) AND already-closed streams (`$Stream === null`):
               //   1. A peer pipelining `HEADERS(END_STREAM) + RST_STREAM`
               //      against fast synchronous routes closes each stream into
               //      the 64 KiB send window before the paired `RST_STREAM` is
               //      parsed; skipping `$Stream === null` let that flood run
               //      uncapped until the window filled (or forever on 204/HEAD).
               //   2. Repeated `RST_STREAM` frames on a single already-closed
               //      stream still spend CPU without opening new streams.
               //   Isolated late `RST_STREAM` frames (RFC 9113 §5.1) remain
               //   tolerated up to `static::$resets` per 10s without latching
               //   `$abortedAt`.
               if ($this->syncStream !== 0 && ($this->syncStream >> 32) === $stream) {
                  $this->syncStream = 0;
                  $this->syncMeta = null;
                  if ($this->opened > 0) {
                     $this->opened--;
                  }
                  if ($this->count($Package) !== null) {
                     return States::Rejected;
                  }
                  if ($this->churn >= 2) {
                     $this->abortedAt = time();
                  }
                  $this->watch();
                  $this->park(false, 0, true, true, false);
                  break;
               }

               $Stream = $this->RawStreams[$stream] ?? null;
               if ($Stream !== null) {
                  if (
                     $Stream->Reader !== null
                     && $Stream->Reader->Failure === null
                     && $Stream->Reader->ended === false
                  ) {
                     $Stream->Reader->fail(Causes::Reset, 'HTTP/2 stream reset by peer.');
                  }
                  $incomplete = $Stream->ended === false;
                  $released = $Stream->Buffers->retained;
                  unset($this->RawStreams[$stream], $this->outputDeadlines[$stream], $this->backlogOffsets[$stream], $this->streamDrainProgress[$stream], $this->streamSent[$stream]);
                  if ($this->opened > 0) {
                     $this->opened--;
                  }
                  if ($incomplete) {
                     $this->incompleteCount--;
                  }
                  $this->drop($released);
                  if ($this->Bodies->latchedPeak !== 0) {
                     $this->Bodies->drop($stream);
                  }
                  $Stream->close();

                  if (
                     $Package->rejected
                     || $Connection->status > self::STATUS_ESTABLISHED
                     || $Package->lingering > 0
                  ) {
                     return States::Rejected;
                  }
                  if ($this->count($Package) !== null) {
                     return States::Rejected;
                  }
                  if ($incomplete) {
                     $this->incompleteAborts++;
                     $this->latch();
                  }
                  // @ Only latch abort cooldown on repeated aborts (>= 2 in the
                  //   10 s churn window) so a single isolated browser cancel
                  //   never freezes upload progress tracking.
                  if ($this->churn >= 2) {
                     $this->abortedAt = time();
                  }
                  $this->watch();
                  $this->park(false, 0, true, true, $incomplete);
               }
               else if ($this->Bodies->forget($stream)) {
                  $this->Bodies->consume($stream);
                  // ? Single in-flight peer RST_STREAM for a stream we already
                  //   early-answered with RST_STREAM(NO_ERROR): no churn.
                  break;
               }
               else {
                  $this->Bodies->consume($stream);
                  if ($this->count($Package) !== null) {
                     return States::Rejected;
                  }
               }
               break;

            case self::FRAME_PRIORITY:
               if ($stream === 0) {
                  return $this->fail($Package, Errors::Protocol, 'PRIORITY on stream 0');
               }
               if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && isSet($this->syncHeads[$stream])) {
                  if ($this->hydrate() === false) {
                     return States::Rejected;
                  }
               }
               // ? Length 5 is mandatory; the tree itself is deprecated — ignore
               if ($payload !== 5) {
                  $this->reset($stream, Errors::FrameSize);
                  break;
               }
               // ? A stream cannot depend on itself (RFC 9113 §5.3.1)
               /** @var array{1: int} $dependency */
               $dependency = unpack('N', $data);
               if (($dependency[1] & 0x7fffffff) === $stream) {
                  if ($stream > $this->peak) {
                     $this->peak = $stream;
                     if ($this->retired === false) {
                        $this->last = $stream;
                     }
                  }
                  $this->reset($stream, Errors::Protocol);
               }
               break;

            case self::FRAME_PUSH_PROMISE:
               // ? Clients cannot promise streams (RFC 9113 §8.4)
               return $this->fail($Package, Errors::Protocol, 'PUSH_PROMISE from client');

            case self::FRAME_GOAWAY:
               if ($stream !== 0) {
                  return $this->fail($Package, Errors::Protocol, 'GOAWAY on a stream');
               }
               // ? Last-Stream-ID + Error Code are mandatory (RFC 9113 §6.8)
               if ($payload < 8) {
                  return $this->fail($Package, Errors::FrameSize, 'GOAWAY payload must be >= 8 octets');
               }
               // @ Peer-initiated graceful shutdown forbids new streams but
               //   does not make connection-level frames inert. NO_ERROR
               //   drains cleanly, and unknown codes cannot trigger special
               //   behavior (RFC 9113 §6.8/§7).
               /** @var array{1: int} $status */
               $status = unpack('N', $data, 4);
               $Error = Errors::tryFrom($status[1]);
               $this->closing = true;
               // ?: Known non-zero peer errors may terminate an idle
               //   connection immediately. A graceful GOAWAY must keep
               //   processing PING/SETTINGS/WINDOW_UPDATE until peer close.
               if (
                  $Error !== null
                  && $Error !== Errors::None
                  && $this->opened === 0
               ) {
                  $Package->reject($this->outbox);
                  $this->outbox = '';
                  return States::Rejected;
               }
               break;

            default:
               // @ Unknown frame types must be ignored (RFC 9113 §4.1)
         }

         if (
            $Package->rejected
            || $Connection->status > self::STATUS_ESTABLISHED
            || $Package->lingering > 0
         ) {
            return States::Rejected;
         }
      }

      if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
         return States::Rejected;
      }

      // @ Drain parked response tails once per decode pass after any
      //   WINDOW_UPDATE / SETTINGS window growth, respecting transport
      //   backpressure (H-HSC-25 / H-HSC-28: `Packages::drain()` resumes).
      if ($pump) {
         $pump = false;
         if (self::wait($Package) === false && $this->owe()) {
            $this->pump($Package);
            if (self::check($Package) === false) {
               return States::Rejected;
            }
         }
      }

      // @ Stash any partial frame for the next read
      if ($offset < $length) {
         $carry = substr($work, $offset);
         if (
            $this->reserve(
               Buffers::weigh(strlen($carry)) + Buffers::weigh(strlen($this->fragments))
            ) === false
         ) {
            return $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'retained input budget exceeded'
            );
         }
         $this->buffer = $carry;
      }

      // @ Nothing dispatched this pass — enforce non-refreshing idle deadline
      //   for any non-held connection (zero-stream control writes, stalled
      //   responses, or incomplete request bodies), then arm/sync reclaimability
      //   and timer (H-HSC-18 / H-HSC-20 / H-HSC-24).
      if (
         $this->settled
         && $this->lapse()
         && (
            $this->outbox !== ''
            || $this->controlWrote
            || $this->stalledSince > 0
            || $this->incompleteSince > 0
         )
      ) {
         if ($this->guard($Package) !== null) {
            return States::Rejected;
         }
      }
      if ($this->settled === false || $this->opened === 0) {
         $settledIdle = $this->settled && $this->dispatched && $this->stalledSince === 0;
         $healthy = $settledIdle
            && $this->window >= 16_384
            && $this->Remote->window >= 16_384
            && $this->uncompletedAborts === 0
            && $this->incompleteAborts === 0
            && $this->guardExpired === false
            && ($this->abortedAt === 0 || (time() - $this->abortedAt) >= 10);
         // ? A healthy, non-retired idle HTTP/2 connection whose next `HEADERS`
         //   frame (or its `CONTINUATION` block) has begun arriving gets at
         //   most ONE 2 s grace window per dispatched stream (`FLAG_PARTIAL_HEAD`
         //   is cleared only when a real stream opens/dispatches in `unmark()`)
         //   — matching HTTP/1.1 partial heads while blocking unhealthy/retired
         //   shielding, slow-drip refresh, and zero-dispatch RST_STREAM
         //   oscillation (`TCP-116`, HTTP unit `1.137`).
         $partialHead = $healthy
            && $this->retired === false
            && (
               $this->expected !== 0
               || (strlen($this->buffer) >= 4 && ord($this->buffer[3]) === self::FRAME_HEADERS)
            );
         if ($partialHead) {
            if (($this->counters & self::FLAG_PARTIAL_HEAD) === 0) {
               $now = time();
               $this->counters |= self::FLAG_PARTIAL_HEAD | self::FLAG_PARTIAL_MARKED;
               $this->mark($Package, $now, idle: false, now: $now);
            }
            else if (($this->counters & self::FLAG_PARTIAL_MARKED) === 0) {
               $anchor = $this->streamAtSec > 0
                  ? $this->streamAtSec
                  : ($this->connectedAt > 0 ? $this->connectedAt : time());
               $this->mark($Package, $anchor, idle: false);
            }
            else {
               $this->sync($Package);
            }
         }
         else {
            $wasMarked = ($this->counters & self::FLAG_PARTIAL_MARKED) !== 0;
            if ($wasMarked) {
               $this->counters &= ~self::FLAG_PARTIAL_MARKED;
            }
            $healthyIdle = $healthy && $this->expected === 0;
            if (
               $this->reclaimable === false
               || $wasMarked
               || (
                  $this->reclaimIdle
                  && (
                     $this->expected !== 0
                     || $this->Remote->window < 16_384
                     || $this->guardExpired
                     || ($this->abortedAt > 0 && (time() - $this->abortedAt) < 10)
                  )
               )
               || ($healthyIdle && $this->reclaimIdle === false)
            ) {
               $anchor = $this->stalledSince > 0
                  ? $this->stalledSince
                  : (
                     $this->dispatched && $this->streamAtSec > 0
                        ? $this->streamAtSec
                        : ($this->connectedAt > 0 ? $this->connectedAt : time())
                  );
               $this->mark($Package, $anchor, idle: $healthyIdle);
            }
            else {
               $this->sync($Package);
            }
         }
         if ($this->handshakeDeadline > 0 || $this->idleDeadline > 0 || $this->timer > 0) {
            $this->watch();
         }
      }
      else if ($this->reclaimable === false && $this->hold() === false) {
         $this->park(false);
         if (self::check($Package) === false) {
            return States::Rejected;
         }
      }
      else if ($this->reclaimable && $dataQuantumHit === false) {
         $this->sync($Package);
      }
      if (($this->counters & self::FLAG_WATCH_DIRTY) !== 0) {
         $this->watch();
      }

      // @ Nothing dispatched this pass — push pending control frames out
      if ($this->flush($Package) === false || self::check($Package) === false) {
         $Package->consumed = $inputSize;
         return States::Rejected;
      }

      $Package->consumed = $inputSize;
      return States::Incomplete;
   }

   /**
    * Absorb un-dispatched remainder bytes when the read loop returns early
    * (deferred write). They are prepended to the next `decode()` pass.
    */
   public function feed (string $buffer): void
   {
      // ! The grown buffer replaces the current one in the footprint.
      $held = strlen($this->buffer);
      $bytes = strlen($buffer);
      if (
         $bytes > PHP_INT_MAX - $held
         || $this->reserve(
            Buffers::weigh($held + $bytes) + Buffers::weigh(strlen($this->fragments))
         ) === false
      ) {
         $Package = $this->Package;
         if ($Package !== null) {
            $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'retained input budget exceeded'
            );
         }
         else {
            $this->buffer = '';
            $this->fragments = '';
            $this->Buffers->release();
         }
         return;
      }

      $this->buffer .= $buffer;
      if (($this->counters & self::FLAG_WATCH_DIRTY) !== 0) {
         $this->watch();
      }
   }

   /**
    * Ask the reactor to continue a locally-sliced response tail now that the
    * ordered transport writer has returned to an idle state.
    */
   public function resume (): void
   {
      $this->queuedDispatches = 0;

      // ? Synchronous `pump() -> flush() -> writing() -> drain() -> resume()`:
      //   `pump()` is still on the stack and will run `watch()`, `park()` and
      //   `schedule()` right after `flush()` returns with post-drain state.
      if (($this->counters & self::FLAG_PUMPING) !== 0) {
         if ($this->window > 0 && $this->owe()) {
            $this->counters |= self::FLAG_MORE_DATA;
         }

         return;
      }

      // @ Refresh Tier 3 idle grace after a single-batch deferred HTTP/2
      //   response finishes draining from TCP `pendingBuffer` (`parkedResponse`
      //   is cleared on top-level inbound reads once the writer is idle, so
      //   post-drain PING ACK writes never refresh it).
      if (
         $this->parkedResponse
         && $this->reclaimable
         && $this->reclaimIdle
         && $this->opened === 0
         && $this->expected === 0
         && $this->Package !== null
      ) {
         $this->parkedResponse = false;
         $this->streamAtSec = time();
         $this->mark($this->Package, $this->streamAtSec, idle: true);
      }

      // @ Re-enforce idle deadline after transient TCP backpressure clears:
      //   `expire()` clears an elapsed `$idleDeadline` while `wait()` is true
      //   to avoid timer spin, so `resume()` re-checks `guard()` immediately.
      if (
         $this->Package !== null
         && self::check($this->Package)
         && $this->settled
         && $this->lapse()
         && (
            $this->controlWrote
            || $this->stalledSince > 0
            || $this->incompleteSince > 0
            || $this->idleDeadline > 0
            || $this->guardDeferred
            || ($this->abortedAt > 0 && (time() - $this->abortedAt) < 10)
         )
      ) {
         if ($this->guard($this->Package) !== null) {
            return;
         }
      }

      if ($this->owe()) {
         $this->schedule();
      }
      if (
         $this->RawStreams !== []
         && ($this->Package === null || self::wait($this->Package) === false)
      ) {
         $resumers = [];
         foreach ($this->RawStreams as $Stream) {
            if ($Stream->Owner instanceof Resuming) {
               $resumers[] = $Stream->Owner;
            }
         }
         foreach ($resumers as $Resumer) {
            $Resumer->resume();
         }
      }
   }

   /**
    * Graceful local shutdown — a worker's drain, recycle or reload: queue
    * GOAWAY(NO_ERROR) naming the last stream this connection processes, and
    * refuse every stream the peer opens after it (`REFUSED_STREAM`, which
    * the peer retries on a new connection — a serving worker). The streams
    * already open finish. A stream the peer opened before it read the
    * GOAWAY is no misbehaviour: its refusal never counts toward the rapid
    * reset budget (`$resets`), and the announced Last-Stream-ID (`last`)
    * stays frozen, so no later GOAWAY — a connection error's included — ever
    * names a higher one (RFC 9113 §6.8). Once only: `closing` also keeps
    * `disconnect()` from sending a second GOAWAY when the connection is
    * closed.
    *
    * @return bool Whether the GOAWAY was queued on the ordered writer now.
    */
   public function retire (): bool
   {
      // ? Told the peer already, or never bound to a connection
      $Package = $this->Package;
      if ($this->closing || $Package === null || $Package->truncated) {
         return false;
      }

      // @
      $this->closing = true;
      $this->retired = true;
      $this->outbox .= Frame::pack(
         self::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, Errors::None->value)
      );

      // :
      return $this->flush($Package);
   }

   /**
    * Transport teardown (via `Packages::$decoded`): best-effort GOAWAY so
    * the peer learns which streams were processed, then release state.
    */
   public function disconnect (): void
   {
      if ($this->timer > 0 && isset(TCP_Server_CLI::$Event)) {
         TCP_Server_CLI::$Event->cancel($this->timer);
      }
      $this->timer = 0;
      $this->timerDeadline = 0;
      $this->Timer = null;
      $this->handshakeDeadline = 0;
      $this->idleDeadline = 0;
      $this->connectedAt = 0;
      $this->abortedAt = 0;
      $this->incompleteSince = 0;
      $this->incompleteAborts = 0;
      $this->uncompletedAborts = 0;
      $this->uploadProgressed = false;
      $this->stalledSince = 0;
      $this->stalledProgressed = false;
      $this->windowProgressed = false;
      $this->stalledAborted = false;
      $this->reclaimIdle = false;
      $this->dispatched = false;
      $this->parkedResponse = false;
      $this->incompleteCount = 0;
      $this->pipelining = false;
      $this->checkedAuthority = '';
      $this->dataProgress = 0;
      $this->drainProgress = 0;
      $this->outputDeadlines = [];
      $this->backlogOffsets = [];
      $this->streamDrainProgress = [];
      $this->streamSent = [];
      $this->controlWrote = false;
      $this->guardDeferred = false;
      $this->guardExpired = false;
      $this->queuedDispatches = 0;
      $this->budgetWindow = 0;
      $this->budgetRefusals = 0;
      $this->refusals = 0;
      $this->counters &= self::FLAG_EXACT;
      $this->syncStream = 0;
      $this->syncMeta = null;
      $this->syncHeads = [];
      $this->counters &= ~self::FLAG_SYNC_HEADS;
      $this->memoBlock = '';
      $this->memo = null;
      $this->Outbound = null;
      if ($this->reclaimable && $this->Package !== null) {
         $this->unmark($this->Package);
      }

      // ? Already told the peer (connection error / GOAWAY drained), or the
      //   transport abandoned owed bytes — a GOAWAY appended to a wire that
      //   ends mid-DATA-frame would be read as payload of the unfinished
      //   frame, not as a control frame.
      if (
         $this->closing === false
         && $this->Package !== null
         && $this->Package->truncated === false
      ) {
         if (self::$bound === false) {
            self::bind();
         }
         $Socket = ((self::$rebound === false && $this->Package instanceof Connection)
            ? $this->Package
            : $this->Package->Connection)->Socket;

         if (is_resource($Socket)) {
            $goaway = Frame::pack(
               self::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, Errors::None->value)
            );

            try {
               @fwrite($Socket, "{$this->outbox}{$goaway}");
            }
            catch (Throwable) {
               // ...
            }
         }
      }

      // @ Snapshot & clear stream map BEFORE closing each stream so re-entrant
      //   SSE/Ownership teardown callbacks never observe half-torn state.
      $Streams = $this->RawStreams;
      $this->closing = true;
      $this->scheduled = false;
      $this->outbox = '';
      $this->buffer = '';
      $this->expected = 0;
      $this->fragments = '';
      $this->ending = false;
      $this->trailing = false;
      $this->circular = false;
      $this->HPACK = new HPACK($this->Local->table);
      $this->HPACKBuffers->release();
      $this->Buffers->release();
      $this->RawStreams = [];
      $this->opened = 0;
      if (self::$deferredTotal > 0 && self::$Deferred !== null && isSet(self::$Deferred[$this])) {
         $held = self::$Deferred[$this];
         unset(self::$Deferred[$this]);
         self::$deferredTotal = self::$deferredTotal > $held ? self::$deferredTotal - $held : 0;
      }
      $this->weighCache = -1;
      $this->Bodies->clear();
      foreach ($Streams as $Stream) {
         $Stream->close();
      }
   }

   // ---

   /**
    * Resolve a complete header block: decode HPACK, then open a stream or
    * validate trailers. Returns `null` to continue the frame loop, a final
    * `States` to stop (`Complete` = a request was dispatched).
    */
   protected function resolve (Packages $Package, int $stream, string $block): null|States
   {
      /** @var TCP_Packages $Package */
      $this->expected = 0;
      $exact = ($this->counters & self::FLAG_EXACT) !== 0;
      $readMore = ($this->counters & self::FLAG_READ_MORE) !== 0;
      if ($readMore) {
         $this->counters &= ~self::FLAG_READ_MORE;
      }
      // @ Defensive invariant: two unmaterialized sync streams can never
      //   coexist even if a synthetic caller invokes decode() without frame().
      if ($this->syncStream !== 0 && $this->materialize() === null) {
         return $Package->rejected
            ? States::Rejected
            : $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'retained request head budget exceeded'
            );
      }

      // @ HPACK decompression is connection state — reserve its conservative
      //   lifetime capacity before any mutation. Decode still precedes HTTP
      //   semantics, even for a doomed stream, to stay synchronized.
      $HPACKBuffers = $this->HPACKBuffers;
      $capacity = $this->HPACKCapacity;
      if (
         ($exact && $HPACKBuffers->retained === $capacity
            ? $HPACKBuffers->reserve($capacity)
            : $this->permit($HPACKBuffers, $capacity)) === false
      ) {
         return $this->fail(
            $Package,
            Errors::EnhanceYourCalm,
            'HPACK table budget exceeded'
         );
      }
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      $HPACK = $this->HPACK;
      $hit = false;
      $URICache = null;
      $memo = $this->memo;

      // ? Per-connection 1-slot HPACK header-block memo: check exact compressed
      //   block match first so misses pay one pointer check + one string compare;
      //   `$memo` is only ever stored under `$exact && HPACK::class`, so
      //   `$memo[10] === $HPACK` proves exact `HPACK::class` directly.
      if ($memo !== null && $block === $this->memoBlock) {
         if ($exact && $memo[10] === $HPACK) {
            /** @var Closure(object): int $HPACKGen */
            $HPACKGen = self::$HPACKGen;
            if ($memo[0] !== $HPACKGen($HPACK)) {
               // @ Evict stale memo immediately when the HPACK table mutated
               //   or resized so dead strings are never retained.
               $this->memoBlock = '';
               $this->memo = null;
               $memo = null;
            }
            else if (
               $this->circular === false
               && $this->trailing === false
               && $this->retired === false
               && $this->closing === false
               && (self::$deferredTotal === 0 || self::$Deferred === null ? $this->opened : ($this->opened + (self::$Deferred[$this] ?? 0))) < static::$streams
               && $memo[1] === $Connection->encrypted
               && ($list = $memo[9]) <= static::$list
               && $memo[12] === self::$Streamed
            ) {
               $hit = true;
               $method = $memo[2];
               $target = $memo[4];
               $map = $memo[6];
               $size = $memo[7];
               $head = $memo[8];
               $URICache = $memo[11];
               if ($HPACK->total !== $list) {
                  /** @var Closure(object, int): void $HPACKTotal */
                  $HPACKTotal = self::$HPACKTotal;
                  $HPACKTotal($HPACK, $list);
               }
               $this->peak = $stream;
               $this->last = $stream;

               // ? Dynamic runtime policy re-checks (may tighten between identical requests)
               if (Request::$allowedHosts !== [] && Request::allow($memo[5]) === false) {
                  return $this->refuse($stream, 400);
               }
               if (
                  $size !== null
                  && $size > min(Request::$maxBodySize, Request::$maxFileSize)
                  && $size > (self::detect($map) === '' ? Request::$maxBodySize : Request::$maxFileSize)
               ) {
                  return $this->refuse($stream, 413);
               }
            }
         }
         else {
            $this->memoBlock = '';
            $this->memo = null;
            $memo = null;
         }
      }

      if ($hit === false) {
         $memoGen = -1;
         if ($HPACK::class === HPACK::class) {
            if ($exact === false && ($memo !== null || $this->memoBlock !== '')) {
               $this->memoBlock = '';
               $this->memo = null;
               $memo = null;
            }
            $Expand = self::$Expand ??= Closure::bind(
               static fn (): Closure => HPACK::expand(...),
               null,
               HPACK::class
            )();
            $fields = $Expand($HPACK, $block, static::$list, $memoGen);
            if ($memo !== null) {
               /** @var Closure(object): int $HPACKGen */
               $HPACKGen = self::$HPACKGen;
               $liveGen = $memoGen >= 0 // @phpstan-ignore greaterOrEqual.alwaysFalse ($Expand writes $memoGen by reference)
                  ? $memoGen
                  : $HPACKGen($HPACK);
               if ($memo[10] !== $HPACK || $memo[0] !== $liveGen) {
                  $this->memoBlock = '';
                  $this->memo = null;
                  $memo = null;
               }
            }
         }
         else {
            if ($memo !== null || $this->memoBlock !== '') {
               $this->memoBlock = '';
               $this->memo = null;
               $memo = null;
            }
            $rawFields = $HPACK->decode($block, static::$list);
            if ($rawFields === null) {
               $fields = null;
            }
            else {
               $Classify = self::$Classify ??= Closure::bind(
                  static fn (): Closure => HPACK::classify(...),
                  null,
                  HPACK::class
               )();
               $fields = [];
               foreach ($rawFields as [$name, $value]) {
                  $fields[] = [$name, $value, $Classify($name, $value)];
               }
            }
         }
         if ($fields === null) {
            if ($HPACK->overflow) {
               return $this->fail($Package, Errors::EnhanceYourCalm, 'header list size overflow');
            }

            return $this->fail($Package, Errors::Compression, 'header block decode failed');
         }
         // ! The list's octets, summed by the decode itself (for `price()`)
         $list = $HPACK->total;

         // ? Advisory decoded header-list cap exceeded (SETTINGS_MAX_HEADER_LIST_SIZE,
         //   COMPLIANCE H2-1, RFC 9113 §10.5.1): outlined to `overflow()` so the hot
         //   `resolve()` path stays compact for PHP JIT traces.
         if ($HPACK->overflow) {
            return $this->overflow($Package, $stream);
         }

         // ? Self-dependent priority on the HEADERS is a stream error (§5.3.1)
         if ($this->circular) {
            $this->circular = false;
            $this->trailing = false;
            if (($this->counters & self::FLAG_LATE_TRAILER_CHURN) !== 0) {
               $this->counters &= ~self::FLAG_LATE_TRAILER_CHURN;
            }
            if ($stream > $this->peak) {
               $this->peak = $stream;
               if ($this->retired === false) {
                  $this->last = $stream;
               }
            }
            return $this->reset($stream, Errors::Protocol);
         }

         // ?: Trailers — outlined to `finalize()` to keep `resolve()` compact
         //    on the buffered HTTP/2 POST hot path (COMPLIANCE DEC-5).
         if ($this->trailing) {
            return $this->finalize($Package, $stream, $fields, $exact);
         }

         // ?: Past this connection's announced end (`retire()`): a stream the
         //    peer opened before it read the GOAWAY — refused, which it retries
         //    on a new connection. No churn (the peer did nothing wrong), and
         //    no later GOAWAY may name it.
         if ($this->retired) {
            $this->peak = $stream;
            $refusals = ($this->refusals & self::REFUSAL_MASK) + 1;
            $this->refusals = ($this->refusals & ~self::REFUSAL_MASK) | ($refusals & self::REFUSAL_MASK);
            if ($refusals > max(1, static::$streams)) {
               return $this->fail($Package, Errors::EnhanceYourCalm, 'post-retire stream flood');
            }
            $this->reset($stream, Errors::RefusedStream);
            return null;
         }
         // ? Concurrency cap — refuse the excess stream, keep the connection
         if ((self::$deferredTotal === 0 || self::$Deferred === null ? $this->opened : ($this->opened + (self::$Deferred[$this] ?? 0))) >= static::$streams || $this->closing) {
            $this->peak = $stream;
            $this->last = $stream;
            $this->reset($stream, Errors::RefusedStream);
            if ($this->count($Package) !== null) {
               return States::Rejected;
            }
            if ($this->churn >= 2) {
               $this->abortedAt = time();
            }
            return null;
         }

         $this->peak = $stream;
         $this->last = $stream;

         // @ Pseudo-header and field validation (RFC 9113 §8.3 / §8.2) — integer
         //   dispatch on pre-classified HPACK tuples (-1 unmemoizable regular,
         //   0 invalid, 1 memoizable regular, 2 content-length, 3 :method,
         //   4 :scheme, 5 :path, 6 :authority)
         $method = null;
         $scheme = null;
         $target = null;
         $authority = null;
         $regular = false;
         $map = [];
         $size = null;

         foreach ($fields as [$name, $value, $class]) {
            if ($class === 1 || $class === -1) {
               $regular = true;
               if (isSet($map[$name])) {
                  if (is_array($map[$name]) === false) {
                     $map[$name] = [$map[$name]];
                  }
                  $map[$name][] = $value;
               }
               else {
                  $map[$name] = $value;
               }
               continue;
            }

            if ($class >= 3) {
               if ($regular) {
                  return $this->reset($stream, Errors::Protocol);
               }
               if ($class === 3) {
                  if ($method !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $method = $value;
               }
               else if ($class === 4) {
                  if ($scheme !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $scheme = $value;
               }
               else if ($class === 5) {
                  if ($target !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $target = $value;
               }
               else {
                  if ($authority !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $authority = $value;
               }
               continue;
            }

            if ($class === 2) {
               $regular = true;
               // ? Single, digit-only declaration
               if ($size !== null || ctype_digit($value) === false) {
                  return $this->reset($stream, Errors::Protocol);
               }
               $size = (int) $value;
               $map[$name] = $value;
               continue;
            }

            return $this->reset($stream, Errors::Protocol);
         }

         // ? Mandatory pseudo-headers (RFC 9113 §8.3.1)
         if ($method === null || $method === '' || $scheme === null || $scheme === '' || $target === null || $target === '') {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? Transport scheme parity: h2c serves `http`, TLS-ALPN serves `https`.
         if ($scheme !== ($Connection->encrypted ? 'https' : 'http')) {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? Match HTTP/1.1 request-target cap before routing.
         if (strlen($target) > 8192) {
            return $this->refuse($stream, 414);
         }
         // ? RFC 9113 §8.3.1: `:path` must start with `/` or be `*` (OPTIONS only).
         if ($target[0] !== '/' && ($target !== '*' || $method !== 'OPTIONS')) {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? Method policy mirrors the hardened HTTP/1.1 parser: only framework-
         //   supported methods reach routing/middleware. Everything else is
         //   answered at the stream boundary so HTTP/2 cannot bypass HTTP/1.1
         //   method gates (TRACE, extension verbs, etc.).
         if (
            $method !== 'GET'
            && $method !== 'POST'
            && $method !== 'HEAD'
            && $method !== 'PUT'
            && $method !== 'PATCH'
            && $method !== 'DELETE'
            && $method !== 'OPTIONS'
         ) {
            if ($method === 'TRACE' || $method === 'CONNECT') {
               return $this->refuse($stream, 501);
            }
            // ? RFC 9110 §9.1 / RFC 9113 §8.3.1: malformed method tokens are a
            //   stream protocol error; unrecognized valid tokens get 501.
            if (strspn($method, RequestFrame::TCHAR) !== strlen($method)) {
               return $this->reset($stream, Errors::Protocol);
            }
            return $this->refuse($stream, 501);
         }

         // @ `:authority` is authoritative for the host (RFC 9113 §8.3.1)
         if ($authority !== null && $authority !== '') {
            $map['host'] = $authority;
         }
         else if (isSet($map['host']) && is_array($map['host']) === false) {
            $authority = $map['host'];
         }
         else {
            return $this->reset($stream, Errors::Protocol);
         }

         // ? Authority grammar, before the allowlist reads it. `:authority` is the
         //   HTTP/2 spelling of Host and carries the same RFC 9110 §7.2 shape, so
         //   userinfo must be refused here too — `allow()` strips a port by the
         //   LAST colon, which reduces `allowed:@evil` to the allowed name while
         //   `Request::$host` keeps the hostile value for the application.
         if ($authority !== $this->checkedAuthority) {
            if (RequestFrame::check($authority) === false) {
               return $this->refuse($stream, 400);
            }
            if (strlen($authority) <= 255) {
               $this->checkedAuthority = $authority;
            }
         }

         // ? Host allowlist (same policy as HTTP/1.1 decode)
         if (Request::$allowedHosts !== [] && Request::allow($authority) === false) {
            return $this->refuse($stream, 400);
         }

         // ? Opt-in streamed request route check at HEADERS time (single null
         //   check on the buffered hot path when no streamed routes exist)
         $streamed = self::$Streamed !== null && self::$Streamed->match($method, $target);

         // ? Request body caps apply from the declared length on
         if ($size !== null) {
            if ($streamed) {
               if (Request::$maxStreamBodySize > 0 && $size > Request::$maxStreamBodySize) {
                  return $this->refuse($stream, 413);
               }
            }
            else if (
               $size > min(Request::$maxBodySize, Request::$maxFileSize)
               && $size > (self::detect($map) === '' ? Request::$maxBodySize : Request::$maxFileSize)
            ) {
               return $this->refuse($stream, 413);
            }
         }

         // ! Persistent decoded heads share both the per-connection transport
         //   ceiling and the worker-wide Buffers authority. Charge BEFORE the
         //   Stream adopts the map so pressure cannot create untracked owners.
         $head = $this->price($list, count($fields));
         if ($head === null) {
            return $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'request head accounting overflow'
            );
         }

         if (
            $exact
            && $streamed === false
            && $memoGen >= 0 // @phpstan-ignore greaterOrEqual.alwaysFalse ($Expand writes $memoGen by reference)
            && ($this->ending === false || $size === null || $size === 0)
            && strlen($block) <= 512
            && count($fields) <= 24
         ) {
            if ($block === $this->memoBlock) {
               // @ 2nd consecutive identical sighting: allocate `$memo` and
               //   promote URI/query pre-fill for bodyless `<= 256 B` targets
               //   (flat ASCII `<= 8` keys only; avoids nested query parsing).
               if ($this->ending && strlen($target) <= 256) {
                  $mark = strpos($target, '?');
                  $locator = $mark === false ? $target : substr($target, 0, $mark);
                  $URL = rtrim($locator, '/');
                  $query = $mark === false ? '' : substr($target, $mark + 1);
                  $queries = null;
                  if ($query === '') {
                     $queries = [];
                  }
                  else if (
                     strpbrk($query, "%+[] \t.") === false
                     && substr_count($query, '&') <= 7
                     && ini_get('arg_separator.input') === '&'
                     && (int) ini_get('max_input_vars') >= 8
                  ) {
                     $queries = [];
                     foreach (explode('&', $query) as $pair) {
                        if ($pair === '') {
                           continue;
                        }
                        $eq = strpos($pair, '=');
                        if ($eq === false) {
                           $queries[$pair] = '';
                        }
                        else if ($eq > 0) {
                           $queries[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
                        }
                     }
                  }
                  $URICache = [$URL, $query, $queries];
               }
               $this->memo = [
                  $memoGen,
                  $Connection->encrypted,
                  $method,
                  $scheme,
                  $target,
                  $authority,
                  $map,
                  $size,
                  $head,
                  $list,
                  $HPACK,
                  $URICache,
                  self::$Streamed,
               ];
               $memoCt = $map['content-type'] ?? null;
               if (
                  ($memoCt !== null && (is_string($memoCt) === false || stripos($memoCt, 'json') !== false))
                  || self::detect($map) !== ''
               ) {
                  $this->counters |= self::FLAG_MEMO_NO_INLINE;
               }
               else {
                  $this->counters &= ~self::FLAG_MEMO_NO_INLINE;
               }
            }
            else {
               // @ 1st sighting of a new cacheable block: record raw bytes only
               //   so rotating URIs allocate zero 12-slot memo arrays.
               $this->memoBlock = $block;
               $this->memo = null;
               if (($this->counters & self::FLAG_MEMO_NO_INLINE) !== 0) {
                  $this->counters &= ~self::FLAG_MEMO_NO_INLINE;
               }
            }
         }
      }

      // ? Zero-stream synchronous GET fast path: bodyless END_STREAM request
      //   on exact Decoder_HTTP2 skips Stream/Buffers allocation and ledger
      //   reserve/release while keeping fail-closed pure-int admission and
      //   transparent lazy materialization via `$this->Streams` `&get` hook.
      if ($hit) {
         $streamed = false;
      }
      if (
         $this->ending
         && $exact
         && $streamed === false
         && $this->outbox === ''
         && $Package->pendingBuffer === ''
         && (self::$hasPendingResponses === false || (self::$HasPending !== null && (self::$HasPending)($Package) === false))
         && $Package->writeRegistered === false
         && ($size === null || $size === 0)
         && $head > 0
         && $head <= 0xFFFF_FFFF
         && $stream > 0
         && $stream <= 0x7FFF_FFFF
      ) {
         if ($this->RawStreams === []) {
            $retained = $this->Buffers->retained;
            $hpack = $this->HPACKBuffers->retained;
            $retained = $hpack > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $hpack;
         }
         else {
            $retained = $this->weigh();
         }
         $connLimit = TCP_Server_CLI::$maxPendingBytes;
         $connLimit = $connLimit > 0 ? $connLimit : 0;
         $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
         $workerLimit = $workerLimit > 0 ? $workerLimit : 0;
         if (
            $retained > $connLimit
            || $head > $connLimit - $retained
            || $head > $workerLimit - self::$buffersTotal
         ) {
            return $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'retained request head budget exceeded'
            );
         }

         $depth = self::$pipelineDepth;
         if ($depth === 0) {
            $this->queuedDispatches = 0;
         }
         if ($depth >= 256 && $depth >= static::$streams) {
            return $this->fail($Package, Errors::EnhanceYourCalm, 'too many queued requests');
         }

         $fields = $map;
         if (isSet($fields['x-bootgly-test']) && SAPI::$Environment === Environments::Test) {
            $value = $fields['x-bootgly-test'];
            SAPI::$testIndexHeader = (is_array($value) === false && ctype_digit($value)) ? (int) $value : null;
            unset($fields['x-bootgly-test']);
         }

         $Request = new Request;
         /** @var Closure(Request, TCP_Packages, string, string, array<string, string|array<int, string>>, string, int): void $Adopt */
         $Adopt = self::$Adopt;
         $Adopt($Request, $Package, $method, $target, $fields, '', $stream);
         if ($URICache !== null) {
            /** @var Closure(object, array{0: string, 1: string, 2: null|array<string, string|string[]>}): void $Prime */
            $Prime = self::$Prime;
            $Prime($Request, $URICache);
         }
         Server::$Request = $Request;

         $this->syncStream = ($stream << 32) | $head;
         $this->syncMeta = [$method, $target, $map];
         $this->opened++;
         $this->current = $stream;

         if (
            ($this->stalledSince | $this->incompleteSince | $this->incompleteAborts | $this->abortedAt | $this->idleDeadline | $this->handshakeDeadline | $this->timer) === 0
            && $this->guardExpired === false
         ) {
            $this->parkedResponse = false;
            $this->controlWrote = false;
            $this->guardDeferred = false;
            if ($this->incompleteCount === 0) {
               $this->uploadProgressed = false;
            }
            if ($this->reclaimable) {
               $this->unmark($Package);
            }

            return States::Complete;
         }

         $this->unwind($Package);

         return States::Complete;
      }

      $deadline = 0;
      $boundary = '';
      if ($this->ending === false) {
         if ($streamed) {
            $deadline = self::span(max(1, static::$maxStreamWallTime));
         }
         else {
            // ? A form with files is parsed as it arrives (same policy as HTTP/1.1)
            $type = self::detect($map);
            if ($type !== '') {
               $boundary = RequestFrame::delimit($type);
               if ($boundary === '') {
                  return $this->refuse($stream, 400);
               }
            }

            $now = (int) hrtime(true);
            $seconds = max(1, Request::$maxBodyTime ?? static::$maxRequestWallTime);
            // ? The parser refuses a form past its own deadline, but only when
            //   octets reach it: the stream ends with it, whatever the peer sends
            if ($boundary !== '') {
               $seconds = min(
                  $seconds,
                  max(1, Request::$maxBodyTime ?? Decoder_Downloading::BODY_DEADLINE)
               );
            }
            $remaining = PHP_INT_MAX - $now;
            $timeout = $seconds > intdiv($remaining, self::NANOSECOND)
               ? $remaining
               : $seconds * self::NANOSECOND;
            $deadline = $now + $timeout;
         }
      }

      $Stream = new Stream(
         $stream,
         $this->Remote->window,
         $this->Local->window,
         $this->Bodies,
         $deadline
      );
      if ($this->admit($Stream, $head) === false) {
         return $this->fail(
            $Package,
            Errors::EnhanceYourCalm,
            'retained request head budget exceeded'
         );
      }

      $hadIncomplete = $this->ending === false && $this->incompleteCount > 0;
      $Stream->method = $method;
      $Stream->target = $target;
      if ($hit) {
         /** @var array{0: int, 1: bool, 2: string, 3: string, 4: string, 5: string, 6: array<string, string|array<int, string>>, 7: null|int, 8: int, 9: int, 10: HPACK, 11: null|array{0: string, 1: string, 2: null|array<string, string|string[]>}} $memo */
         $Stream->scheme = $memo[3];
         $Stream->authority = $memo[5];
      }
      else {
         $Stream->scheme = $scheme;
         $Stream->authority = $authority;
      }
      $Stream->fields = $map;
      if ($size !== null) {
         $Stream->length = $size;
      }
      if ($boundary !== '') {
         $Request = new Request;
         $Request->Body->waiting = true;
         $Request->Body->streaming = true;
         // ! Unknown until END_STREAM, whatever `content-length` says
         $Request->Body->length = null;
         $Downloading = new Decoder_Downloading;
         $Downloading->init($boundary);
         $Downloading->Request = $Request;
         $Stream->Downloading = $Downloading;
         // ? One that fits the default window needs no more
         if ($size === null || $size > $this->Local->window) {
            $credit = pack('N', self::FORM_CREDIT);
            $Stream->supply += self::FORM_CREDIT;
            $this->outbox .= Frame::pack(self::FRAME_WINDOW_UPDATE, 0, $stream, $credit);
            // ! Once for the connection: with it granted, what the peer may still
            //   send never falls below it (`$replenish` gives back sooner)
            if ($this->supply < self::FORM_CREDIT) {
               $this->supply += self::FORM_CREDIT;
               $this->outbox .= Frame::pack(self::FRAME_WINDOW_UPDATE, 0, 0, $credit);
            }
         }
      }
      $this->RawStreams[$stream] = $Stream;
      $this->opened++;
      $prevCount = count($this->RawStreams) - 1;
      $cache = $this->weighCache;
      if (
         $cache >= 0
         && $prevCount < 65_535
         && ($cache >> 48) === self::$buffersEpoch
         && (($cache >> 32) & 0xFFFF) === $prevCount
      ) {
         $sum = $cache & 0xFFFF_FFFF;
         $retained = $Stream->Buffers->retained;
         $this->weighCache = ($retained >= 0 && $retained <= 0xFFFF_FFFF - $sum)
            ? ((($cache & ~0xFFFF_FFFF) + (1 << 32)) | ($sum + $retained))
            : -1;
      }
      else {
         $this->weighCache = -1;
      }
      // @ Incomplete request stream (`ending === false`): stage outside `resolve()`
      //   so the bodyless GET/HEAD hot path keeps a compact bytecode footprint.
      if ($this->ending === false) {
         $this->incompleteCount++;
         $this->stage($Package, $hadIncomplete);
      }
      if (
         $deadline > 0
         && (
            $hadIncomplete === false
            || $this->timer === 0
            || $this->timerDeadline === 0
            || $deadline < $this->timerDeadline
         )
      ) {
         if ($exact && $readMore && $this->timer === 0) {
            $this->counters |= self::FLAG_WATCH_DIRTY;
         }
         else {
            $this->watch();
         }
      }

      // ?: Opt-in streamed HTTP/2 route — outlined to `accept()` so closure
      //    creation never inflates `resolve()`'s bytecode on buffered POSTs.
      if ($streamed) {
         return $this->accept($Package, $Stream, $stream, $size);
      }

      // ?: END_STREAM on HEADERS — bodyless request, dispatch now
      if ($this->ending) {
         // ! Its deadline is already 0: marking it ended moves no timer
         $Stream->ended = true;
         if ($this->dispatch($Package, $Stream)) {
            return States::Complete;
         }
      }

      // :
      return null;
   }

   /**
    * Single-packet inline buffered POST fast lane (D6): decodes a complete
    * opening `HEADERS` block on exact `Decoder_HTTP2` whose immediately
    * following frame in `$work` is an unpadded `DATA(END_STREAM)` for the same
    * stream. Eligible non-JSON, non-multipart buffered requests skip
    * `Stream`/`Buffers` allocation and defer `substr()` until every admission
    * check passes, setting `FLAG_INLINE_CONSUMED`; ineligible requests (JSON,
    * multipart, streamed, Content-Length mismatch, budget pressure) fall back
    * to `spawn()` without re-decoding HPACK or copying the body.
    */
   private function absorb (
      Packages $Package,
      int $stream,
      string $block,
      string $work,
      int $bodyOffset,
      int $inlineLen
   ): null|States
   {
      /** @var TCP_Packages $Package */
      $this->expected = 0;
      $this->counters &= ~self::FLAG_READ_MORE;

      if ($this->syncStream !== 0 && $this->materialize() === null) {
         return $Package->rejected
            ? States::Rejected
            : $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'retained request head budget exceeded'
            );
      }

      $HPACKBuffers = $this->HPACKBuffers;
      $capacity = $this->HPACKCapacity;
      if (
         ($HPACKBuffers->retained === $capacity
            ? $HPACKBuffers->reserve($capacity)
            : $this->permit($HPACKBuffers, $capacity)) === false
      ) {
         return $this->fail(
            $Package,
            Errors::EnhanceYourCalm,
            'HPACK table budget exceeded'
         );
      }
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      $HPACK = $this->HPACK;
      $hit = false;
      $streamed = false;
      $URICache = null;
      $memo = $this->memo;

      if ($memo !== null && $block === $this->memoBlock) {
         if ($memo[10] === $HPACK) {
            /** @var Closure(object): int $HPACKGen */
            $HPACKGen = self::$HPACKGen;
            if ($memo[0] !== $HPACKGen($HPACK)) {
               $this->memoBlock = '';
               $this->memo = null;
               $memo = null;
            }
            else if (
               $this->retired === false
               && $this->closing === false
               && (self::$deferredTotal === 0 || self::$Deferred === null ? $this->opened : ($this->opened + (self::$Deferred[$this] ?? 0))) < static::$streams
               && $memo[1] === $Connection->encrypted
               && ($list = $memo[9]) <= static::$list
               && $memo[12] === self::$Streamed
            ) {
               $hit = true;
               $method = $memo[2];
               $scheme = $memo[3];
               $target = $memo[4];
               $authority = $memo[5];
               $map = $memo[6];
               $size = $memo[7];
               $head = $memo[8];
               $URICache = $memo[11];
               if ($HPACK->total !== $list) {
                  /** @var Closure(object, int): void $HPACKTotal */
                  $HPACKTotal = self::$HPACKTotal;
                  $HPACKTotal($HPACK, $list);
               }
               $this->peak = $stream;
               $this->last = $stream;

               if (Request::$allowedHosts !== [] && Request::allow($authority) === false) {
                  return $this->refuse($stream, 400);
               }
               if (
                  $size !== null
                  && $size > min(Request::$maxBodySize, Request::$maxFileSize)
                  && $size > (self::detect($map) === '' ? Request::$maxBodySize : Request::$maxFileSize)
               ) {
                  return $this->refuse($stream, 413);
               }
            }
         }
         else {
            $this->memoBlock = '';
            $this->memo = null;
            $memo = null;
         }
      }

      if ($hit === false) {
         $memoGen = -1;
         if ($HPACK::class === HPACK::class) {
            $Expand = self::$Expand ??= Closure::bind(
               static fn (): Closure => HPACK::expand(...),
               null,
               HPACK::class
            )();
            $fields = $Expand($HPACK, $block, static::$list, $memoGen);
            if ($memo !== null) {
               /** @var Closure(object): int $HPACKGen */
               $HPACKGen = self::$HPACKGen;
               $liveGen = $memoGen >= 0 // @phpstan-ignore greaterOrEqual.alwaysFalse ($Expand writes $memoGen by reference)
                  ? $memoGen
                  : $HPACKGen($HPACK);
               if ($memo[10] !== $HPACK || $memo[0] !== $liveGen) {
                  $this->memoBlock = '';
                  $this->memo = null;
                  $memo = null;
               }
            }
         }
         else {
            if ($memo !== null || $this->memoBlock !== '') {
               $this->memoBlock = '';
               $this->memo = null;
               $memo = null;
            }
            $rawFields = $HPACK->decode($block, static::$list);
            if ($rawFields === null) {
               $fields = null;
            }
            else {
               $Classify = self::$Classify ??= Closure::bind(
                  static fn (): Closure => HPACK::classify(...),
                  null,
                  HPACK::class
               )();
               $fields = [];
               foreach ($rawFields as [$name, $value]) {
                  $fields[] = [$name, $value, $Classify($name, $value)];
               }
            }
         }
         if ($fields === null) {
            if ($HPACK->overflow) {
               return $this->fail($Package, Errors::EnhanceYourCalm, 'header list size overflow');
            }

            return $this->fail($Package, Errors::Compression, 'header block decode failed');
         }
         $list = $HPACK->total;

         if ($HPACK->overflow) {
            return $this->overflow($Package, $stream);
         }

         if ($this->retired) {
            $this->peak = $stream;
            $refusals = ($this->refusals & self::REFUSAL_MASK) + 1;
            $this->refusals = ($this->refusals & ~self::REFUSAL_MASK) | ($refusals & self::REFUSAL_MASK);
            if ($refusals > max(1, static::$streams)) {
               return $this->fail($Package, Errors::EnhanceYourCalm, 'post-retire stream flood');
            }
            $this->reset($stream, Errors::RefusedStream);
            return null;
         }
         if ((self::$deferredTotal === 0 || self::$Deferred === null ? $this->opened : ($this->opened + (self::$Deferred[$this] ?? 0))) >= static::$streams || $this->closing) {
            $this->peak = $stream;
            $this->last = $stream;
            $this->reset($stream, Errors::RefusedStream);
            if ($this->count($Package) !== null) {
               return States::Rejected;
            }
            if ($this->churn >= 2) {
               $this->abortedAt = time();
            }
            return null;
         }

         $this->peak = $stream;
         $this->last = $stream;

         $method = null;
         $scheme = null;
         $target = null;
         $authority = null;
         $regular = false;
         $map = [];
         $size = null;

         foreach ($fields as [$name, $value, $class]) {
            if ($class === 1 || $class === -1) {
               $regular = true;
               if (isSet($map[$name])) {
                  if (is_array($map[$name]) === false) {
                     $map[$name] = [$map[$name]];
                  }
                  $map[$name][] = $value;
               }
               else {
                  $map[$name] = $value;
               }
               continue;
            }

            if ($class >= 3) {
               if ($regular) {
                  return $this->reset($stream, Errors::Protocol);
               }
               if ($class === 3) {
                  if ($method !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $method = $value;
               }
               else if ($class === 4) {
                  if ($scheme !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $scheme = $value;
               }
               else if ($class === 5) {
                  if ($target !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $target = $value;
               }
               else {
                  if ($authority !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $authority = $value;
               }
               continue;
            }

            if ($class === 2) {
               $regular = true;
               if ($size !== null || ctype_digit($value) === false) {
                  return $this->reset($stream, Errors::Protocol);
               }
               $size = (int) $value;
               $map[$name] = $value;
               continue;
            }

            return $this->reset($stream, Errors::Protocol);
         }

         if ($method === null || $method === '' || $scheme === null || $scheme === '' || $target === null || $target === '') {
            return $this->reset($stream, Errors::Protocol);
         }
         if ($scheme !== ($Connection->encrypted ? 'https' : 'http')) {
            return $this->reset($stream, Errors::Protocol);
         }
         if (strlen($target) > 8192) {
            return $this->refuse($stream, 414);
         }
         if ($target[0] !== '/' && ($target !== '*' || $method !== 'OPTIONS')) {
            return $this->reset($stream, Errors::Protocol);
         }
         if (
            $method !== 'GET'
            && $method !== 'POST'
            && $method !== 'HEAD'
            && $method !== 'PUT'
            && $method !== 'PATCH'
            && $method !== 'DELETE'
            && $method !== 'OPTIONS'
         ) {
            if ($method === 'TRACE' || $method === 'CONNECT') {
               return $this->refuse($stream, 501);
            }
            if (strspn($method, RequestFrame::TCHAR) !== strlen($method)) {
               return $this->reset($stream, Errors::Protocol);
            }
            return $this->refuse($stream, 501);
         }

         if ($authority !== null && $authority !== '') {
            $map['host'] = $authority;
         }
         else if (isSet($map['host']) && is_array($map['host']) === false) {
            $authority = $map['host'];
         }
         else {
            return $this->reset($stream, Errors::Protocol);
         }

         if ($authority !== $this->checkedAuthority) {
            if (RequestFrame::check($authority) === false) {
               return $this->refuse($stream, 400);
            }
            if (strlen($authority) <= 255) {
               $this->checkedAuthority = $authority;
            }
         }

         if (Request::$allowedHosts !== [] && Request::allow($authority) === false) {
            return $this->refuse($stream, 400);
         }

         $streamed = self::$Streamed !== null && self::$Streamed->match($method, $target);

         if ($size !== null) {
            if ($streamed) {
               if (Request::$maxStreamBodySize > 0 && $size > Request::$maxStreamBodySize) {
                  return $this->refuse($stream, 413);
               }
            }
            else if (
               $size > min(Request::$maxBodySize, Request::$maxFileSize)
               && $size > (self::detect($map) === '' ? Request::$maxBodySize : Request::$maxFileSize)
            ) {
               return $this->refuse($stream, 413);
            }
         }

         $head = $this->price($list, count($fields));
         if ($head === null) {
            return $this->fail(
               $Package,
               Errors::EnhanceYourCalm,
               'request head accounting overflow'
            );
         }

         if (
            $streamed === false
            && $memoGen >= 0 // @phpstan-ignore greaterOrEqual.alwaysFalse ($Expand writes $memoGen by reference)
            && strlen($block) <= 512
            && count($fields) <= 24
         ) {
            if ($block === $this->memoBlock) {
               if (strlen($target) <= 256) {
                  $mark = strpos($target, '?');
                  $locator = $mark === false ? $target : substr($target, 0, $mark);
                  $URL = rtrim($locator, '/');
                  $query = $mark === false ? '' : substr($target, $mark + 1);
                  $queries = null;
                  if ($query === '') {
                     $queries = [];
                  }
                  else if (
                     strpbrk($query, "%+[] \t.") === false
                     && substr_count($query, '&') <= 7
                     && ini_get('arg_separator.input') === '&'
                     && (int) ini_get('max_input_vars') >= 8
                  ) {
                     $queries = [];
                     foreach (explode('&', $query) as $pair) {
                        if ($pair === '') {
                           continue;
                        }
                        $eq = strpos($pair, '=');
                        if ($eq === false) {
                           $queries[$pair] = '';
                        }
                        else if ($eq > 0) {
                           $queries[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
                        }
                     }
                  }
                  $URICache = [$URL, $query, $queries];
               }
               $this->memo = [
                  $memoGen,
                  $Connection->encrypted,
                  $method,
                  $scheme,
                  $target,
                  $authority,
                  $map,
                  $size,
                  $head,
                  $list,
                  $HPACK,
                  $URICache,
                  self::$Streamed,
               ];
               $memoCt = $map['content-type'] ?? null;
               if (
                  ($memoCt !== null && (is_string($memoCt) === false || stripos($memoCt, 'json') !== false))
                  || self::detect($map) !== ''
               ) {
                  $this->counters |= self::FLAG_MEMO_NO_INLINE;
               }
               else if (($this->counters & self::FLAG_MEMO_NO_INLINE) !== 0) {
                  $this->counters &= ~self::FLAG_MEMO_NO_INLINE;
               }
            }
            else {
               $this->memoBlock = $block;
               $this->memo = null;
               if (($this->counters & self::FLAG_MEMO_NO_INLINE) !== 0) {
                  $this->counters &= ~self::FLAG_MEMO_NO_INLINE;
               }
            }
         }
      }

      // ? Inline zero-stream synchronous POST admission: check non-JSON,
      //   non-multipart, Content-Length, and memory budgets BEFORE slicing `$work`.
      $ct = $map['content-type'] ?? null;
      if (
         $streamed === false
         && ($size === null || $size === $inlineLen)
         && ($ct === null || (is_string($ct) && stripos($ct, 'json') === false))
         && self::detect($map) === ''
         && $this->Bodies->fit($inlineLen)
         && $this->outbox === ''
         && $Package->pendingBuffer === ''
         && (self::$hasPendingResponses === false || (self::$HasPending !== null && (self::$HasPending)($Package) === false))
         && $Package->writeRegistered === false
         && $head > 0
         && $head <= 0xFFFF_FFFF
         && $stream > 0
         && $stream <= 0x7FFF_FFFF
      ) {
         if ($this->RawStreams === []) {
            $retained = $this->Buffers->retained;
            $hpack = $this->HPACKBuffers->retained;
            $retained = $hpack > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $hpack;
         }
         else {
            $retained = $this->weigh();
         }
         $connLimit = TCP_Server_CLI::$maxPendingBytes;
         $connLimit = $connLimit > 0 ? $connLimit : 0;
         $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
         $workerLimit = $workerLimit > 0 ? $workerLimit : 0;
         $bodyWeigh = $inlineLen > 0 ? Buffers::weigh($inlineLen) : 0;
         $need = $bodyWeigh > PHP_INT_MAX - $head ? PHP_INT_MAX : $head + $bodyWeigh;
         if (
            $retained <= $connLimit
            && $need <= $connLimit - $retained
            && $need <= $workerLimit - self::$buffersTotal
         ) {
            $depth = self::$pipelineDepth;
            if ($depth === 0) {
               $this->queuedDispatches = 0;
            }
            if ($depth >= 256 && $depth >= static::$streams) {
               return $this->fail($Package, Errors::EnhanceYourCalm, 'too many queued requests');
            }

            $syncBody = $inlineLen === 0 ? '' : substr($work, $bodyOffset, $inlineLen);
            $this->counters |= self::FLAG_INLINE_CONSUMED;
            if ($inlineLen > 0) {
               $this->supply -= $inlineLen;
               $this->pending += $inlineLen;
               if ($this->pending >= static::$replenish) {
                  $this->outbox .= Frame::pack(
                     self::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $this->pending)
                  );
                  $this->supply += $this->pending;
                  $this->pending = 0;
               }
            }

            $fields = $map;
            if (isSet($fields['x-bootgly-test']) && SAPI::$Environment === Environments::Test) {
               $value = $fields['x-bootgly-test'];
               SAPI::$testIndexHeader = (is_array($value) === false && ctype_digit($value)) ? (int) $value : null;
               unset($fields['x-bootgly-test']);
            }

            $Request = new Request;
            /** @var Closure(Request, TCP_Packages, string, string, array<string, string|array<int, string>>, string, int): void $Adopt */
            $Adopt = self::$Adopt;
            $Adopt($Request, $Package, $method, $target, $fields, $syncBody, $stream);
            if ($URICache !== null) {
               /** @var Closure(object, array{0: string, 1: string, 2: null|array<string, string|string[]>}): void $Prime */
               $Prime = self::$Prime;
               $Prime($Request, $URICache);
            }
            Server::$Request = $Request;

            $this->syncStream = ($stream << 32) | $head;
            $this->syncMeta = [$method, $target, $map];
            $this->opened++;
            $this->current = $stream;

            if (
               ($this->stalledSince | $this->incompleteSince | $this->incompleteAborts | $this->abortedAt | $this->idleDeadline | $this->handshakeDeadline | $this->timer) === 0
               && $this->guardExpired === false
            ) {
               $this->parkedResponse = false;
               $this->controlWrote = false;
               $this->guardDeferred = false;
               if ($this->incompleteCount === 0) {
                  $this->uploadProgressed = false;
               }
               if ($this->reclaimable) {
                  $this->unmark($Package);
               }

               return States::Complete;
            }

            $this->unwind($Package);

            return States::Complete;
         }
      }

      // : Fall back to standard Stream allocation without re-decoding HPACK
      return $this->spawn(
         $Package,
         $stream,
         $method,
         $scheme,
         $target,
         $authority,
         $map,
         $size,
         $head,
         $streamed
      );
   }

   /**
    * Open a standard `Stream` for an already-decoded non-inlineable single-packet
    * POST (JSON, multipart, streamed route, Content-Length mismatch, or budget
    * pressure), leaving `FLAG_INLINE_CONSUMED` unset so `decode()` processes the
    * trailing `DATA` frame through the standard path.
    *
    * @param array<string, string|array<int, string>> $map
    */
   private function spawn (
      TCP_Packages $Package,
      int $stream,
      string $method,
      string $scheme,
      string $target,
      string $authority,
      array $map,
      null|int $size,
      int $head,
      bool $streamed
   ): null|States
   {
      $boundary = '';
      if ($streamed) {
         $deadline = self::span(max(1, static::$maxStreamWallTime));
      }
      else {
         $type = self::detect($map);
         if ($type !== '') {
            $boundary = RequestFrame::delimit($type);
            if ($boundary === '') {
               return $this->refuse($stream, 400);
            }
         }

         $now = (int) hrtime(true);
         $seconds = max(1, Request::$maxBodyTime ?? static::$maxRequestWallTime);
         if ($boundary !== '') {
            $seconds = min(
               $seconds,
               max(1, Request::$maxBodyTime ?? Decoder_Downloading::BODY_DEADLINE)
            );
         }
         $remaining = PHP_INT_MAX - $now;
         $timeout = $seconds > intdiv($remaining, self::NANOSECOND)
            ? $remaining
            : $seconds * self::NANOSECOND;
         $deadline = $now + $timeout;
      }

      $Stream = new Stream(
         $stream,
         $this->Remote->window,
         $this->Local->window,
         $this->Bodies,
         $deadline
      );
      if ($this->admit($Stream, $head) === false) {
         return $this->fail(
            $Package,
            Errors::EnhanceYourCalm,
            'retained request head budget exceeded'
         );
      }

      $hadIncomplete = $this->incompleteCount > 0;
      $Stream->method = $method;
      $Stream->target = $target;
      $Stream->scheme = $scheme;
      $Stream->authority = $authority;
      $Stream->fields = $map;
      if ($size !== null) {
         $Stream->length = $size;
      }
      if ($boundary !== '') {
         $Request = new Request;
         $Request->Body->waiting = true;
         $Request->Body->streaming = true;
         $Request->Body->length = null;
         $Downloading = new Decoder_Downloading;
         $Downloading->init($boundary);
         $Downloading->Request = $Request;
         $Stream->Downloading = $Downloading;
         if ($size === null || $size > $this->Local->window) {
            $credit = pack('N', self::FORM_CREDIT);
            $Stream->supply += self::FORM_CREDIT;
            $this->outbox .= Frame::pack(self::FRAME_WINDOW_UPDATE, 0, $stream, $credit);
            if ($this->supply < self::FORM_CREDIT) {
               $this->supply += self::FORM_CREDIT;
               $this->outbox .= Frame::pack(self::FRAME_WINDOW_UPDATE, 0, 0, $credit);
            }
         }
      }
      $this->RawStreams[$stream] = $Stream;
      $this->opened++;
      $prevCount = count($this->RawStreams) - 1;
      $cache = $this->weighCache;
      if (
         $cache >= 0
         && $prevCount < 65_535
         && ($cache >> 48) === self::$buffersEpoch
         && (($cache >> 32) & 0xFFFF) === $prevCount
      ) {
         $sum = $cache & 0xFFFF_FFFF;
         $retained = $Stream->Buffers->retained;
         $this->weighCache = ($retained >= 0 && $retained <= 0xFFFF_FFFF - $sum)
            ? ((($cache & ~0xFFFF_FFFF) + (1 << 32)) | ($sum + $retained))
            : -1;
      }
      else {
         $this->weighCache = -1;
      }
      $this->incompleteCount++;
      $this->stage($Package, $hadIncomplete);
      if (
         $deadline > 0
         && (
            $hadIncomplete === false
            || $this->timer === 0
            || $this->timerDeadline === 0
            || $deadline < $this->timerDeadline
         )
      ) {
         if ($this->timer === 0) {
            $this->counters |= self::FLAG_WATCH_DIRTY;
         }
         else {
            $this->watch();
         }
      }

      if ($streamed) {
         return $this->accept($Package, $Stream, $stream, $size);
      }

      // :
      return null;
   }

   /**
    * Rate-limit zero-payload non-`END_STREAM` DATA frames (CVE-2019-9518 /
    * H-HSC-38). Returns `true` when the connection was failed with
    * `ENHANCE_YOUR_CALM`.
    */
   private function meter (Packages $Package): bool
   {
      $now = time();
      if ($now - $this->emptyWindow >= self::CONTROL_WINDOW) {
         $this->emptyWindow = $now;
         $this->counters &= ~self::EMPTY_MASK;
      }
      $empty = ($this->counters & self::EMPTY_MASK) + 1;
      if ($empty > self::MAX_EMPTY_DATA) {
         $this->fail($Package, Errors::EnhanceYourCalm, 'too many empty DATA frames');
         return true;
      }
      $this->counters = ($this->counters & ~self::EMPTY_MASK) | $empty;

      // :
      return false;
   }

   /**
    * Validate inbound HTTP/2 trailing HEADERS (RFC 9113 §8.1/§8.2 + RFC 9110
    * §6.5.1, COMPLIANCE DEC-5) and settle the stream. Outlined from `resolve()`
    * to keep the buffered POST hot path compact.
    *
    * @param array<int, array{0: string, 1: string, 2: int}> $fields
    */
   private function finalize (
      Packages $Package,
      int $stream,
      array $fields,
      bool $exact
   ): null|States
   {
      $this->trailing = false;
      $lateChurn = ($this->counters & self::FLAG_LATE_TRAILER_CHURN) !== 0;
      if ($lateChurn) {
         $this->counters &= ~self::FLAG_LATE_TRAILER_CHURN;
      }
      $Stream = $this->RawStreams[$stream] ?? null;
      if ($Stream === null) {
         // ? Late trailing HEADERS for an early-answered or refused/reset/expired
         //   stream (DEC-18): HPACK was synchronized above; charge churn when
         //   the stream ended by refusal/reset/expiry, then discard cleanly.
         if ($lateChurn) {
            if ($this->count($Package) !== null) {
               return States::Rejected;
            }
            if ($this->churn >= 2) {
               $this->abortedAt = time();
            }
         }
         return null;
      }

      $collect = $Stream->Reader !== null;
      $trailers = [];
      foreach ($fields as [$name, $value, $class]) {
         if (
            ($class !== 1 && $class !== -1)
            || $name === 'te'
            || $name === 'host'
            || $name === 'trailer'
            || $name === 'authorization'
            || $name === 'cookie'
            || $name === 'proxy-authenticate'
            || $name === 'proxy-authorization'
            || $name === 'set-cookie'
            || $name === 'www-authenticate'
            || (
               $value !== ''
               && (
                  $value[0] === ' '
                  || $value[0] === "\t"
                  || $value[-1] === ' '
                  || $value[-1] === "\t"
               )
            )
         ) {
            if ($Stream->Reader !== null && $Stream->Reader->Failure === null) {
               $Stream->Reader->fail(Causes::Reset, 'Invalid HTTP/2 request trailer field.');
            }
            $this->reset($stream, Errors::Protocol);
            return null;
         }
         if ($collect) {
            if (isSet($trailers[$name])) {
               if (is_array($trailers[$name]) === false) {
                  $trailers[$name] = [$trailers[$name]];
               }
               $trailers[$name][] = $value;
            }
            else {
               $trailers[$name] = $value;
            }
         }
      }

      $endedDeadline = $Stream->deadline;
      $Stream->ended = true;
      $this->incompleteCount--;
      $Stream->deadline = 0;
      $Stream->idleDeadline = 0;
      if ($this->Bodies->latchedPeak !== 0) {
         $this->Bodies->drop($stream);
      }
      if (
         $endedDeadline > 0
         && (
            $this->timer === 0
            || $this->timerDeadline === 0
            || $endedDeadline <= $this->timerDeadline
            || ($this->idleDeadline > 0 && $this->timerDeadline === $this->idleDeadline)
            || ($this->incompleteCount === 0 && $this->outputDeadlines === [])
         )
      ) {
         if (
            $exact
            && $this->incompleteCount === 0
            && $this->timer === 0
            && $this->outputDeadlines === []
            && $this->idleDeadline === 0
            && $this->handshakeDeadline === 0
         ) {
            $this->counters &= ~self::FLAG_WATCH_DIRTY;
         }
         else {
            $this->watch();
         }
      }
      if ($Stream->Reader !== null) {
         $Reader = $Stream->Reader;
         if ($Reader->Failure === null && $Reader->closed === false) {
            if ($Stream->length !== null && $Reader->received !== $Stream->length) {
               $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
               $this->latch();
               $Reader->fail(
                  Causes::LengthMismatch,
                  "Streamed request body ended at {$Reader->received} bytes; Content-Length declared {$Stream->length}."
               );
            }
            else {
               $Reader->finish($trailers);
            }
         }
         return null;
      }
      if ($Stream->responded && $Stream->sustained === false) {
         // ? Early response already parked draining: do not re-dispatch.
         return null;
      }
      if ($this->dispatch($Package, $Stream)) {
         return States::Complete;
      }

      // :
      return null;
   }

   /**
    * Handle advisory decoded header-list overflow (`SETTINGS_MAX_HEADER_LIST_SIZE`,
    * COMPLIANCE H2-1, RFC 9113 §10.5.1): HPACK finished decoding the block so the
    * dynamic table stays synchronized. Answer ONLY this stream with `431` (or
    * `REFUSED_STREAM` / `PROTOCOL_ERROR` when retired, closing, saturated, or
    * trailing) while healthy sibling streams survive.
    */
   private function overflow (Packages $Package, int $stream): null|States
   {
      $trailing = $this->trailing;
      $this->trailing = false;
      $this->circular = false;
      $lateChurn = ($this->counters & self::FLAG_LATE_TRAILER_CHURN) !== 0;
      if ($lateChurn) {
         $this->counters &= ~self::FLAG_LATE_TRAILER_CHURN;
      }
      if ($trailing) {
         $Stream = $this->RawStreams[$stream] ?? null;
         if ($Stream === null) {
            if ($lateChurn) {
               if ($this->count($Package) !== null) {
                  return States::Rejected;
               }
               if ($this->churn >= 2) {
                  $this->abortedAt = time();
               }
            }
            return null;
         }
         if ($Stream->Reader !== null && $Stream->Reader->Failure === null) {
            $Stream->Reader->fail(Causes::Reset, 'HTTP/2 request trailers exceeded header list limit.');
         }
         return $this->reset($stream, Errors::Protocol);
      }
      if ($stream > $this->peak) {
         $this->peak = $stream;
         if ($this->retired === false) {
            $this->last = $stream;
         }
      }
      if ($this->retired) {
         $refusals = ($this->refusals & self::REFUSAL_MASK) + 1;
         $this->refusals = ($this->refusals & ~self::REFUSAL_MASK) | ($refusals & self::REFUSAL_MASK);
         if ($refusals > max(1, static::$streams)) {
            return $this->fail($Package, Errors::EnhanceYourCalm, 'post-retire stream flood');
         }
         $this->reset($stream, Errors::RefusedStream);
         return null;
      }
      if (
         $this->closing
         || (self::$deferredTotal === 0 || self::$Deferred === null
            ? $this->opened
            : ($this->opened + (self::$Deferred[$this] ?? 0))) >= static::$streams
      ) {
         $this->reset($stream, Errors::RefusedStream);
         if ($this->count($Package) !== null) {
            return States::Rejected;
         }
         if ($this->churn >= 2) {
            $this->abortedAt = time();
         }
         return null;
      }

      // :
      return $this->refuse($stream, 431);
   }

   /**
    * Deliver one inbound HTTP/2 DATA payload to an opt-in streamed request
    * `Reader` (or discard in-flight DATA for a parked non-sustained early
    * response). Outlined from `decode()` to keep the buffered POST JIT loop
    * compact.
    */
   private function deliver (
      Connection $Connection,
      Stream $Stream,
      string $data,
      int $payload,
      bool $end
   ): void
   {
      // ? A complete non-streaming early response is already parked draining
      //   in `$Stream->backlog`: discard in-flight inbound DATA without
      //   accumulating or triggering 413 over that answer
      if ($Stream->responded && $Stream->sustained === false) {
         if ($end) {
            $Stream->ended = true;
            $this->incompleteCount--;
            $Stream->deadline = 0;
            $Stream->idleDeadline = 0;
            if ($this->Bodies->latchedPeak !== 0) {
               $this->Bodies->drop($Stream->id);
            }
            $this->watch();
         }
         return;
      }

      $Reader = $Stream->Reader;
      if ($Reader === null) {
         return;
      }

      $bytes = strlen($data);

      // ? Already failed (TooLarge / LengthMismatch / Timeout) or closed
      if ($Reader->Failure !== null || $Reader->closed) {
         if ($end) {
            $Stream->ended = true;
            $this->incompleteCount--;
            $Stream->deadline = 0;
            $Stream->idleDeadline = 0;
            if ($this->Bodies->latchedPeak !== 0) {
               $this->Bodies->drop($Stream->id);
            }
            $this->watch();
         }
         return;
      }

      // ? RFC 9113 §8.1.1: DATA exceeding declared Content-Length
      if ($Stream->length !== null && ($Reader->received + $bytes) > $Stream->length) {
         $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
         $Stream->idleDeadline = 0;
         $Reader->fail(
            Causes::LengthMismatch,
            "Streamed request body exceeded declared Content-Length ({$Stream->length} bytes)."
         );
         $this->latch();
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($Stream->id);
         }
         if ($end) {
            $Stream->ended = true;
            $this->incompleteCount--;
            $Stream->deadline = 0;
         }
         $this->watch();
         return;
      }

      // ? Streamed body size cap (`$maxStreamBodySize` / `BodyParser`; `0` = unlimited)
      if ($Reader->maxBytes > 0 && ($Reader->received + $bytes) > $Reader->maxBytes) {
         $Stream->idleDeadline = 0;
         $Reader->fail(
            Causes::TooLarge,
            "Streamed request body exceeded limit of {$Reader->maxBytes} bytes."
         );
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($Stream->id);
         }
         if ($end) {
            $Stream->ended = true;
            $this->incompleteCount--;
            $Stream->deadline = 0;
         }
         $this->watch();
         return;
      }

      // ? Worker + connection decoded-body budget
      if ($bytes > 0 && $this->Bodies->reserve($bytes, $Reader->buffered) === false) {
         $Stream->idleDeadline = 0;
         $Reader->fail(
            Causes::Budget,
            'Streamed request body exceeded worker or connection memory budget.'
         );
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($Stream->id);
         }
         if ($end) {
            $Stream->ended = true;
            $this->incompleteCount--;
            $Stream->deadline = 0;
         }
         $this->watch();
         return;
      }

      $quantumHit = $Reader->push($data, $payload);

      // @ Connection-level incomplete-upload anti-slowloris accounting ALWAYS
      //   enforces the 4 KiB byte floor and DEC-16 latch/sibling/stall/cooldown
      //   guards — never bypassed by a per-stream 1-byte `idleQuantum` (H-HSC-20).
      if ($bytes > 0) {
         $this->dataProgress += $bytes;
         $incompleteLatched = $this->incompleteAborts !== 0
            && $this->incompleteAborts >= ($this->dispatched ? 2 : 1);
         $siblingAllowed = $incompleteLatched
            && $end === false
            && $this->dispatched
            && $this->Bodies->latchedPeak !== 0
            && $Stream->id <= $this->Bodies->latchedPeak
            && $this->Bodies->advance($Stream->id, $bytes);
         if ($siblingAllowed || ($incompleteLatched === false && $this->dataProgress >= 4_096)) {
            if ($incompleteLatched === false) {
               $this->dataProgress = 0;
            }
            $now = time();
            if (
               ($this->stalledSince === 0 || $this->reclaimable === false)
               && ($this->abortedAt === 0 || ($now - $this->abortedAt) >= 10)
               && $this->guardExpired === false
            ) {
               $this->incompleteSince = $now;
               $Connection->used = $now;
               if ($this->stalledSince === 0) {
                  if ($siblingAllowed) {
                     $idleTimeout = TCP_Server_CLI::$connectionIdleTimeout;
                     $this->idleDeadline = $idleTimeout > 0 ? self::span($idleTimeout) : 0;
                     $this->guardDeferred = false;
                     $this->watch();
                  }
                  else {
                     $wasIdle = $this->idleDeadline;
                     $this->idleDeadline = 0;
                     $this->guardDeferred = false;
                     if ($this->dispatched) {
                        $this->uploadProgressed = true;
                     }
                     if ($wasIdle > 0 && $this->timer > 0 && $this->timerDeadline === $wasIdle) {
                        $this->watch();
                     }
                  }
               }
               if ($this->reclaimable && $this->reclaimIdle === false && $this->Package !== null) {
                  $this->mark($this->Package, $now, idle: false);
               }
            }
         }
      }

      if ($end) {
         $Stream->ended = true;
         $this->incompleteCount--;
         $Stream->deadline = 0;
         $Stream->idleDeadline = 0;
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($Stream->id);
         }
         if ($Stream->length !== null && $Reader->received !== $Stream->length) {
            $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
            $this->latch();
            $Reader->fail(
               Causes::LengthMismatch,
               "Streamed request body ended at {$Reader->received} bytes; Content-Length declared {$Stream->length}."
            );
         }
         else {
            $Reader->finish();
         }
         $this->watch();
         return;
      }

      // @ Streamed idle deadline: pause while stream window is 0 (backpressure
      //   belongs to our handler, not the peer); otherwise refresh on quantum hit
      //   (16 KiB default, or per-stream override via Reader::tune()).
      if ($Stream->supply === 0) {
         if ($Stream->idleDeadline !== 0) {
            $Stream->idleDeadline = 0;
            $this->watch();
         }
      }
      else if ($quantumHit) {
         $idleSec = $Reader->idleTimeout ?? max(1, static::$maxStreamIdleTime);
         $Stream->idleDeadline = $idleSec === 0 ? 0 : self::span($idleSec);
         $this->watch();
      }
   }

   /**
    * Attach a pull-based `Reader` to an opt-in streamed HTTP/2 route at
    * `HEADERS` time and dispatch immediately (before `END_STREAM`). Outlined
    * from `resolve()` so closure allocation never inflates buffered POSTs.
    */
   private function accept (
      Packages $Package,
      Stream $Stream,
      int $stream,
      null|int $size
   ): null|States
   {
      if ($this->ending) {
         // ! Mark ended BEFORE checking Content-Length so reset() never
         //   decrements `$incompleteCount` negative or fabricates late credit.
         $Stream->ended = true;
         // ? Bodyless END_STREAM with non-zero Content-Length is a stream error
         if ($size !== null && $size > 0) {
            $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
            $this->latch();
            $this->reset($stream, Errors::Protocol);
            return null;
         }
         $Stream->Reader = new Reader(Request::$maxStreamBodySize, null, null, null, true);
      }
      else {
         $Stream->idleDeadline = self::span(max(1, static::$maxStreamIdleTime));
         $Replenish = function (int $wireBytes) use ($Stream, $stream): void {
            if (
               ($this->RawStreams[$stream] ?? null) !== $Stream
               || $Stream->ended
               || $Stream->closed
            ) {
               return;
            }
            $Stream->pending += $wireBytes;
            $threshold = min(static::$replenish, max(1, intdiv($this->Local->window, 2)));
            if ($Stream->pending >= $threshold || ($Stream->supply === 0 && $Stream->pending > 0)) {
               $wasZero = $Stream->supply === 0;
               $increment = $Stream->pending;
               $Stream->pending = 0;
               $Stream->supply += $increment;
               $this->outbox .= Frame::pack(
                  self::FRAME_WINDOW_UPDATE,
                  0,
                  $stream,
                  pack('N', $increment)
               );
               if ($this->Package !== null) {
                  $this->flush($this->Package);
               }
               if ($wasZero && $Stream->closed === false && $Stream->Reader !== null && $Stream->Reader->Failure === null) { // @phpstan-ignore identical.alwaysTrue (flush() may close the stream re-entrantly)
                  $idleSec = $Stream->Reader->idleTimeout ?? max(1, static::$maxStreamIdleTime);
                  $Stream->idleDeadline = $idleSec === 0 ? 0 : self::span($idleSec);
                  $this->watch();
               }
            }
         };
         $Release = function (int $bytes, int $heldBefore): void {
            $this->Bodies->release($bytes, $heldBefore);
         };
         $Tune = function (null|int $wallTimeout, null|int $idleTimeout, null|int $idleQuantum) use ($Stream, $stream): void {
            if (
               ($this->RawStreams[$stream] ?? null) !== $Stream
               || $Stream->ended
               || $Stream->closed
               || $Stream->Reader?->Failure !== null
            ) {
               return;
            }
            $changed = false;
            if ($wallTimeout !== null) {
               $Stream->deadline = $wallTimeout === 0 ? 0 : self::span($wallTimeout);
               $changed = true;
            }
            if ($idleTimeout !== null) {
               $Stream->idleDeadline = ($idleTimeout === 0 || $Stream->supply === 0)
                  ? 0
                  : self::span($idleTimeout);
               $changed = true;
            }
            if ($changed) {
               $this->watch();
            }
         };
         $Stream->Reader = new Reader(
            Request::$maxStreamBodySize,
            $Replenish,
            $Release,
            null,
            false,
            $Tune
         );
         $this->watch();
      }

      if ($this->dispatch($Package, $Stream)) {
         return States::Complete;
      }

      // :
      return null;
   }

   /**
    * Attach a `Request\Raw\Stream` specialization onto `$Request->Body` for an
    * opt-in streamed HTTP/2 route. Outlined from `dispatch()` so closure
    * allocation and `Stream` construction never bloat buffered JIT traces.
    */
   private static function install (Request $Request, Stream $Stream, Reader $Reader): void
   {
      $StreamBody = new StreamBody;
      $StreamBody->length = $Stream->length;
      $StreamBody->downloaded = 0;
      $StreamBody->attach($Reader);
      $InstallStream = self::$InstallStream ??= Closure::bind(
         static function (Request $Request, StreamBody $StreamBody): void {
            $Request->Body = $StreamBody;
         },
         null,
         Request::class
      );
      $InstallStream($Request, $StreamBody);
   }

   /**
    * Lazily materialize the active zero-stream synchronous GET into a full
    * `Stream` inside `$this->Streams` when any consumer observes `$Streams`
    * or `Encoder_HTTP2::frame()` leaves its direct fast lane.
    */
   private function materialize (): null|Stream
   {
      $sync = $this->syncStream;
      if ($sync === 0) {
         return null;
      }

      $stream = $sync >> 32;
      $head = $sync & 0xFFFF_FFFF;
      $meta = $this->syncMeta;
      // ! Clear before constructing, admitting, or inserting so `$this->Streams`
      //   `&get` never recurses and fail-closed teardown sees clean state.
      $this->syncStream = 0;
      $this->syncMeta = null;

      if (isSet($this->RawStreams[$stream])) {
         return $this->RawStreams[$stream];
      }

      $Stream = new Stream(
         $stream,
         $this->Remote->window,
         $this->Local->window,
         $this->Bodies,
         0
      );
      if ($this->admit($Stream, $head) === false) {
         $Stream->close();
         if ($this->opened > 0) {
            $this->opened--;
         }
         if ($this->Package !== null) {
            $this->fail(
               $this->Package,
               Errors::EnhanceYourCalm,
               'retained request head budget exceeded'
            );
         }

         return null;
      }

      if ($meta !== null) {
         if (self::$bound === false) {
            self::bind();
         }
         $Package = $this->Package;
         $encrypted = $Package !== null && ((self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection)->encrypted;
         $host = $meta[2]['host'] ?? '';
         $Stream->method = $meta[0];
         $Stream->target = $meta[1];
         $Stream->scheme = $encrypted ? 'https' : 'http';
         $Stream->authority = is_string($host) ? $host : '';
         $Stream->fields = $meta[2];
         if (isSet($meta[2]['content-length'])) {
            $cl = $meta[2]['content-length'];
            $Stream->length = (int) (is_array($cl) ? $cl[0] : $cl);
         }
      }
      $Stream->ended = true;
      $this->RawStreams[$stream] = $Stream;

      $prevCount = count($this->RawStreams) - 1;
      $cache = $this->weighCache;
      if (
         $cache >= 0
         && $prevCount < 65_535
         && ($cache >> 48) === self::$buffersEpoch
         && (($cache >> 32) & 0xFFFF) === $prevCount
      ) {
         $sum = $cache & 0xFFFF_FFFF;
         $retained = $Stream->Buffers->retained;
         $this->weighCache = ($retained >= 0 && $retained <= 0xFFFF_FFFF - $sum)
            ? ((($cache & ~0xFFFF_FFFF) + (1 << 32)) | ($sum + $retained))
            : -1;
      }
      else {
         $this->weighCache = -1;
      }

      return $Stream;
   }

   /**
    * Admit one memo-hit, non-END_STREAM buffered POST header block into the
    * zero-Stream `$syncHeads` batch table during a single pipelined TCP read.
    */
   private function enqueue (TCP_Packages $Package, Connection $Connection, int $stream): bool
   {
      $memo = $this->memo;
      $HPACKGen = self::$HPACKGen;
      $HPACKTotal = self::$HPACKTotal;
      if (
         $memo === null
         || $HPACKGen === null
         || $HPACKTotal === null
         || $this->retired
         || $this->closing
         || $this->outbox !== ''
         || $Package->pendingBuffer !== ''
         || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
         || $Package->writeRegistered
         || $memo[10] !== $this->HPACK
         || $memo[0] !== $HPACKGen($this->HPACK)
         || $memo[1] !== $Connection->encrypted
         || $memo[9] > static::$list
         || $memo[12] !== self::$Streamed
         || (Request::$allowedHosts !== [] && Request::allow($memo[5]) === false)
         || ($memo[7] !== null && $memo[7] > Request::$maxBodySize)
         || (self::$deferredTotal === 0 || self::$Deferred === null ? $this->opened : ($this->opened + (self::$Deferred[$this] ?? 0))) >= static::$streams
         || $memo[8] <= 0
         || $memo[8] > 0xFFFF_FFFF
         || $stream <= 0
         || $stream > 0x7FFF_FFFF
      ) {
         return false;
      }

      $head = $memo[8];
      $syncHeadsSum = $this->syncHeads === [] ? 0 : count($this->syncHeads) * $head;
      $retained = $this->Buffers->retained;
      $hpack = $this->HPACKBuffers->retained;
      $retained = $hpack > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $hpack;
      $retained = $syncHeadsSum > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $syncHeadsSum;
      $connLimit = TCP_Server_CLI::$maxPendingBytes;
      $connLimit = $connLimit > 0 ? $connLimit : 0;
      $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
      $workerLimit = $workerLimit > 0 ? $workerLimit : 0;
      $workerNeed = $syncHeadsSum > PHP_INT_MAX - $head ? PHP_INT_MAX : $syncHeadsSum + $head;

      if (
         $retained > $connLimit
         || $head > $connLimit - $retained
         || $workerNeed > $workerLimit - self::$buffersTotal
      ) {
         return false;
      }

      if ($this->HPACK->total !== $memo[9]) {
         $HPACKTotal($this->HPACK, $memo[9]);
      }
      $this->peak = $stream;
      $this->last = $stream;
      $this->syncHeads[$stream] = $head;
      $this->counters |= self::FLAG_SYNC_HEADS;
      $this->opened++;

      // :
      return true;
   }

   /**
    * Complete one buffered POST queued in `$syncHeads` when its single unpadded
    * `DATA(END_STREAM)` frame arrives in the same read buffer, promoting it
    * directly into `$syncStream` without allocating `Stream` or `Buffers`.
    */
   private function redeem (
      TCP_Packages $Package,
      int $stream,
      int $flags,
      int $payload,
      string $data,
      int $offset,
      int $length,
      int $startOffset,
      int $carried,
   ): null|States
   {
      $memo = $this->memo;
      if (
         $memo !== null
         && ($this->counters & self::FLAG_EXACT) !== 0
         && $this->syncStream === 0
         && $this->RawStreams === []
         && ($flags & (self::FLAG_PADDED | self::FLAG_END_STREAM)) === self::FLAG_END_STREAM
         && $payload <= 16_384
         && $payload <= $this->Local->window
         && $payload <= $this->supply
         && $payload <= Request::$maxBodySize
         && ($memo[7] === null || $memo[7] === $payload)
         && $this->Bodies->fit($payload)
         && $this->outbox === ''
         && $Package->pendingBuffer === ''
         && (self::$hasPendingResponses === false || (self::$HasPending !== null && (self::$HasPending)($Package) === false))
         && $Package->writeRegistered === false
      ) {
         $syncHeadsSum = count($this->syncHeads) * $memo[8];
         $retained = $this->Buffers->retained;
         $hpack = $this->HPACKBuffers->retained;
         $retained = $hpack > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $hpack;
         $retained = $syncHeadsSum > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $syncHeadsSum;
         $connLimit = TCP_Server_CLI::$maxPendingBytes;
         $connLimit = $connLimit > 0 ? $connLimit : 0;
         $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
         $workerLimit = $workerLimit > 0 ? $workerLimit : 0;
         $bodyWeigh = $payload > 0 ? Buffers::weigh($payload) : 0;
         $workerNeed = $syncHeadsSum > PHP_INT_MAX - $bodyWeigh ? PHP_INT_MAX : $syncHeadsSum + $bodyWeigh;

         if (
            $retained <= $connLimit
            && $bodyWeigh <= $connLimit - $retained
            && $workerNeed <= $workerLimit - self::$buffersTotal
         ) {
            $depth = self::$pipelineDepth;
            if ($depth === 0) {
               $this->queuedDispatches = 0;
            }
            if ($depth >= 256 && $depth >= static::$streams) {
               $this->hydrate();
               return $this->fail($Package, Errors::EnhanceYourCalm, 'too many queued requests');
            }

            $head = $this->syncHeads[$stream];
            unset($this->syncHeads[$stream]);
            if ($this->syncHeads === []) {
               $this->counters &= ~self::FLAG_SYNC_HEADS;
            }

            if ($payload > 0) {
               $this->supply -= $payload;
               $this->pending += $payload;
               if ($this->pending >= static::$replenish) {
                  $this->outbox .= Frame::pack(
                     self::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $this->pending)
                  );
                  $this->supply += $this->pending;
                  $this->pending = 0;
               }
            }

            $fields = $memo[6];
            if (isSet($fields['x-bootgly-test']) && SAPI::$Environment === Environments::Test) {
               $value = $fields['x-bootgly-test'];
               SAPI::$testIndexHeader = (is_array($value) === false && ctype_digit($value)) ? (int) $value : null;
               unset($fields['x-bootgly-test']);
            }

            $Request = new Request;
            /** @var Closure(Request, TCP_Packages, string, string, array<string, string|array<int, string>>, string, int): void $Adopt */
            $Adopt = self::$Adopt;
            $Adopt($Request, $Package, $memo[2], $memo[4], $fields, $data, $stream);
            if ($memo[11] !== null) {
               /** @var Closure(object, array{0: string, 1: string, 2: null|array<string, string|string[]>}): void $Prime */
               $Prime = self::$Prime;
               $Prime($Request, $memo[11]);
            }
            Server::$Request = $Request;

            $this->syncStream = ($stream << 32) | $head;
            $this->syncMeta = [$memo[2], $memo[4], $memo[6]];
            $this->current = $stream;

            if (
               ($this->stalledSince | $this->incompleteSince | $this->incompleteAborts | $this->abortedAt | $this->idleDeadline | $this->handshakeDeadline | $this->timer) === 0
               && $this->guardExpired === false
            ) {
               $this->parkedResponse = false;
               $this->controlWrote = false;
               $this->guardDeferred = false;
               if ($this->incompleteCount === 0) {
                  $this->uploadProgressed = false;
               }
               if ($this->reclaimable) {
                  $this->unmark($Package);
               }
            }
            else {
               $this->unwind($Package);
            }

            $hasMore = $offset < $length;
            if ($hasMore === false && ($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->hydrate() === false) {
               return States::Rejected;
            }
            $Package->consumed = $offset - $startOffset - $carried;
            if ($this->outbox !== '' && ($this->flush($Package) === false || self::check($Package) === false)) {
               return $this->abandon(false);
            }
            if ($startOffset === 0 && $hasMore && $Package->consumed > 0) {
               self::opt($Package, $this);
               $this->counters |= self::FLAG_HAS_MORE;
            }
            else {
               $this->counters &= ~self::FLAG_HAS_MORE;
            }
            $this->pipelining = $startOffset > 0 && $hasMore;

            return States::Complete;
         }
      }

      // :
      return $this->hydrate($offset < $length) ? null : States::Rejected;
   }

   /**
    * Materialize every pending head in `$syncHeads` into a real `Stream` with
    * full `Buffers` reservation and wall-clock deadlines before crossing any
    * escape boundary or event-loop turn.
    */
   private function hydrate (bool $readMore = false): bool
   {
      if (($this->counters & self::FLAG_SYNC_HEADS) === 0) {
         return true;
      }
      $heads = $this->syncHeads;
      $this->syncHeads = [];
      $this->counters &= ~self::FLAG_SYNC_HEADS;

      $memo = $this->memo;
      $Package = $this->Package;
      $now = (int) hrtime(true);
      $seconds = max(1, Request::$maxBodyTime ?? static::$maxRequestWallTime);
      $remaining = PHP_INT_MAX - $now;
      $timeout = $seconds > intdiv($remaining, self::NANOSECOND)
         ? $remaining
         : $seconds * self::NANOSECOND;
      $deadline = $now + $timeout;

      $unprocessed = count($heads);
      foreach ($heads as $stream => $head) {
         $unprocessed--;
         if (isSet($this->RawStreams[$stream])) {
            continue;
         }
         $Stream = new Stream(
            $stream,
            $this->Remote->window,
            $this->Local->window,
            $this->Bodies,
            $deadline
         );
         if ($this->admit($Stream, $head) === false) {
            $Stream->close();
            $dropped = $unprocessed + 1;
            $this->opened = $this->opened > $dropped ? $this->opened - $dropped : 0;
            if ($Package !== null) {
               $this->fail($Package, Errors::EnhanceYourCalm, 'retained request head budget exceeded');
            }
            return false;
         }
         $hadIncomplete = $this->incompleteCount > 0;
         if ($memo !== null) {
            $Stream->method = $memo[2];
            $Stream->target = $memo[4];
            $Stream->scheme = $memo[3];
            $Stream->authority = $memo[5];
            $Stream->fields = $memo[6];
            if ($memo[7] !== null) {
               $Stream->length = $memo[7];
            }
         }
         $this->RawStreams[$stream] = $Stream;
         $this->weighCache = -1;
         $this->incompleteCount++;
         if ($Package !== null) {
            $this->stage($Package, $hadIncomplete);
         }
      }
      if ($readMore && ($this->counters & self::FLAG_EXACT) !== 0 && $this->timer === 0) {
         $this->counters |= self::FLAG_WATCH_DIRTY;
      }
      else {
         $this->watch();
      }

      // :
      return true;
   }

   /**
    * Anchor incomplete-stream reclaimability and keep-alive clocks for a newly
    * opened non-`END_STREAM` request (H-HSC-18 / H-HSC-20).
    */
   private function stage (TCP_Packages $Package, bool $hadIncomplete): void
   {
      if (
         $this->dispatched
         && $hadIncomplete
         && $this->incompleteSince > 0
         && $this->reclaimable
         && $this->reclaimIdle === false
         && $this->incompleteAborts < 2
         && $this->guardExpired === false
         && ($this->stalledSince === 0 || $this->incompleteAborts === 0)
      ) {
         return;
      }

      $now = time();
      $incompleteLatched = $this->incompleteAborts >= ($this->dispatched ? 2 : 1);
      if ($this->dispatched === false && $this->connectedAt > 0) {
         // @ Anchor an undispatched connection on `$connectedAt` only on
         //   initial open or after a latched abort — never rewind earned
         //   >= 4 KiB upload progress when a sibling POST opens (H-HSC-20).
         if ($this->incompleteSince === 0 || $incompleteLatched) {
            $this->incompleteSince = $this->incompleteSince > 0
               ? min($this->incompleteSince, $this->connectedAt)
               : $this->connectedAt;
         }
      }
      else if (
         $incompleteLatched === false
         && $this->guardExpired === false
         && (
            $this->incompleteSince === 0
            || (
               $hadIncomplete === false
               && ($this->abortedAt === 0 || ($now - $this->abortedAt) >= 10)
            )
         )
      ) {
         $this->incompleteSince = $now;
         // @ Clear a stale pre-request keepalive `$idleDeadline` on a
         //   dispatched connection opening a clean POST/PUT/PATCH so
         //   `expire()` never kills the brand-new upload with unretryable
         //   `GOAWAY(last_stream_id = stream)` (RFC 9113 §6.8).
         if (
            $this->stalledSince === 0
            && $this->incompleteAborts === 0
            && $hadIncomplete === false
            && ($this->abortedAt === 0 || ($now - $this->abortedAt) >= 10)
         ) {
            $this->idleDeadline = 0;
            $this->guardDeferred = false;
         }
      }
      else if ($this->incompleteSince === 0) {
         $this->incompleteSince = $this->streamAtSec > 0
            ? $this->streamAtSec
            : ($this->connectedAt > 0 ? $this->connectedAt : $now);
      }
      if (
         (
            $this->reclaimable === false
            || $this->reclaimIdle
            || $incompleteLatched
            || $this->guardExpired
            || ($this->stalledSince > 0 && $this->incompleteAborts > 0)
         )
         && $this->hold() === false
      ) {
         $anchor = $this->stalledSince > 0
            ? min($this->incompleteSince, $this->stalledSince)
            : $this->incompleteSince;
         $clamped = false;
         if (($incompleteLatched && $this->sibling() === false) || $this->guardExpired || ($this->stalledSince > 0 && $this->incompleteAborts > 0)) {
            $histAnchor = $this->streamAtSec > 0
               ? $this->streamAtSec
               : ($this->connectedAt > 0 ? $this->connectedAt : $anchor);
            if ($histAnchor < $anchor) {
               $anchor = $histAnchor;
               $clamped = true;
            }
         }
         if ($this->reclaimable === false || $this->reclaimIdle || $clamped) {
            $this->mark($Package, $anchor, idle: false, now: $now);
         }
      }
   }

   /**
    * Materialize a completed stream as the current Bootgly Request.
    *
    * @return bool `true` when the router must run (`States::Complete`).
    */
   protected function dispatch (Packages $Package, Stream $Stream): bool
   {
      if (self::$bound === false) {
         self::bind();
      }

      /** @var TCP_Packages $Package */
      $Reader = $Stream->Reader;
      $Downloading = $Stream->Downloading;
      $received = $Downloading === null ? strlen($Stream->body) : $Stream->received;
      // ? Declared content-length must match the received body (RFC 9113 §8.1.1)
      if ($Reader === null && $Stream->length !== null && $Stream->length !== $received) {
         // @ Stream already transitioned `$ended = true` before `dispatch()`:
         //   latch `$incompleteAborts` so undispatched/dispatched peers cannot
         //   rotate CL-mismatched uploads to bypass `R13-H1`.
         $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
         $this->latch();
         $this->reset($Stream->id, Errors::Protocol);
         return false;
      }

      // ? Bound synchronous HTTP/2 dispatches per single `reading()` turn
      //   (H-HSC-27) and backpressured HTTP/2 dispatches across reads (H-HSC-30)
      //   before allocating a Request or decoding JSON bodies. Using a decoder-
      //   owned counter excludes non-request HTTP/2 writes (SSE / WINDOW_UPDATE).
      $backpressured = $Package->pendingBuffer !== ''
         || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
         || $Package->writeRegistered;
      $depth = self::$pipelineDepth;
      if ($backpressured === false && $depth === 0) {
         $this->queuedDispatches = 0;
      }
      if (
         ($depth >= 256 && $depth >= static::$streams)
         || ($backpressured && $this->queuedDispatches >= max(256, static::$streams * 2))
      ) {
         $this->fail($Package, Errors::EnhanceYourCalm, 'too many queued requests');
         return false;
      }

      $fields = $Stream->fields;

      // @ Test-harness dispatch: mirror `Frame::parse()`'s header hook (the
      //   field test first: it skips the class-constant fetch on live traffic)
      if (isSet($fields['x-bootgly-test']) && SAPI::$Environment === Environments::Test) {
         $value = $fields['x-bootgly-test'];
         SAPI::$testIndexHeader = (is_array($value) === false && ctype_digit($value)) ? (int) $value : null;
         unset($fields['x-bootgly-test']);
      }

      // ? The form ends only here: no refusal comes after it, so the files it
      //   hands over reach the encoder, which removes them. The caller does it
      //   when the connection is lost before that
      if ($Downloading !== null && $received > 0) {
         $Request = $Downloading->Request;
         $Request->Body->length = $received;
         $code = $this->ingest($Stream);
         if ($code !== 0) {
            $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
            $this->latch();
            $this->refuse($Stream->id, $code);
            return false;
         }
         $Stream->Downloading = null;
      }
      else {
         $Request = new Request;
      }
      /** @var Closure(Request, TCP_Packages, string, string, array<string, string|array<int, string>>, string, int): void $Adopt */
      $Adopt = self::$Adopt;
      $Adopt($Request, $Package, $Stream->method, $Stream->target, $fields, $Reader !== null ? '' : $Stream->body, $Stream->id);
      $memo = $this->memo;
      if ($memo !== null && $Stream->target === $memo[4] && $memo[11] !== null) {
         /** @var Closure(object, array{0: string, 1: string, 2: null|array<string, string|string[]>}): void $Prime */
         $Prime = self::$Prime;
         $Prime($Request, $memo[11]);
      }
      if ($Reader !== null) {
         self::install($Request, $Stream, $Reader);
      }
      else if ($Downloading !== null) {
         $Request->Body->length = $received;
         $Request->Body->downloaded = $received;
      }
      // ? A JSON body that could not be decoded within the bodies share of
      //   the worker budget is refused before any handler decodes it — a
      //   stream without a body has nothing to price (`check()` passes an
      //   empty body: it is no valid JSON)
      if (
         $Reader === null
         && $Stream->body !== ''
         && ($memo === null || ($this->counters & self::FLAG_MEMO_NO_INLINE) !== 0 || $Stream->fields !== $memo[6])
         && $Request->check() === false
      ) {
         $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
         $this->latch();
         $this->refuse($Stream->id, 413);
         return false;
      }

      Server::$Request = $Request;
      $this->current = $Stream->id;
      if ($backpressured) {
         $this->queuedDispatches++;
      }

      // @ Request entering execution: clear handshake/idle timers and release
      //   reclaimability while this stream runs, WITHOUT bumping `$streamAtSec`,
      //   `$dispatched`, or `$abortedAt` (only real response completion in
      //   `park(true)` or >= 16 KiB `drain()` progress earns those, closing
      //   zero-window `RST_STREAM + GET` cycling). Preserve `$incompleteSince`
      //   whenever sibling incomplete streams remain open.
      if (
         ($this->stalledSince | $this->incompleteSince | $this->incompleteAborts | $this->abortedAt | $this->idleDeadline | $this->handshakeDeadline | $this->timer) === 0
         && $this->guardExpired === false
      ) {
         $this->parkedResponse = false;
         $this->controlWrote = false;
         $this->guardDeferred = false;
         if ($this->incompleteCount === 0) {
            $this->uploadProgressed = false;
         }
         if ($this->reclaimable) {
            $this->unmark($Package);
         }

         return true;
      }

      $this->unwind($Package);

      // :
      return true;
   }

   /**
    * Slow-path pre-dispatch timer/reclaim reconciliation when stall, abort,
    * incomplete-body, or deadline state is active on the connection.
    */
   private function unwind (TCP_Packages $Package): void
   {
      $hasIncomplete = $this->incompleteCount > 0;
      $abortCooldown = $this->abortedAt > 0 && (time() - $this->abortedAt) < 10;
      $incompleteLatched = $this->incompleteAborts >= ($this->dispatched ? 2 : 1);
      if ($hasIncomplete === false) {
         $this->uploadProgressed = false;
         if ($abortCooldown === false && $incompleteLatched === false) {
            $this->incompleteSince = 0;
         }
      }
      $this->parkedResponse = false;
      $preserveIdle = $this->stalledSince > 0
         || $this->incompleteSince > 0
         || $this->incompleteAborts > 0
         || $this->guardExpired
         || $abortCooldown;
      if ($preserveIdle === false) {
         $this->controlWrote = false;
      }
      $hadIdle = ($preserveIdle === false && $this->idleDeadline > 0) || $this->handshakeDeadline > 0;
      if ($preserveIdle === false) {
         $this->idleDeadline = 0;
         $this->guardDeferred = false;
      }
      $this->handshakeDeadline = 0;
      if ($this->reclaimable) {
         $this->unmark($Package);
      }
      if ($this->timer > 0 && ($hadIdle || $this->opened === 1)) {
         $this->watch();
      }
   }

   /**
    * Answer a stream with a canned status and release it (no router pass);
    * the connection and its other streams live. The frames — HEADERS with
    * END_STREAM, plus RST_STREAM when the peer may still send on the stream —
    * are queued in `$outbox`, not written: inside `decode()` they leave with
    * the next flush, and a caller outside the decoder (the encoder refusing a
    * stream for a throwing `Request\Events::Received` listener) takes the
    * outbox and writes it.
    *
    * @param int $stream An open, or ended but unanswered, client stream.
    * @param int $code A final status (`>= 200`), sent as `:status`.
    * @param array<int, array{0: string, 1: string}> $fields Extra response
    *        fields, after `:status`.
    */
   public function deny (int $stream, int $code, array $fields = []): null|States
   {
      if (self::$bound === false) {
         self::bind();
      }

      // @ Charge the rapid-reset churn cap on ALL `deny()` paths (including
      //   direct calls from `Encoder_` / `Encoder_Testing` on throwing
      //   `RequestEvents::Received` listeners, H-HSC-23) before emitting HEADERS.
      if ($this->Package !== null && self::check($this->Package)) {
         if ($this->count($this->Package) !== null) {
            return States::Rejected;
         }
         if ($this->churn >= 2) {
            $this->abortedAt = time();
         }
      }

      array_unshift($fields, [':status', (string) $code]);

      $this->outbox .= Frame::pack(
         self::FRAME_HEADERS,
         self::FLAG_END_HEADERS | self::FLAG_END_STREAM,
         $stream,
         $this->prepend() . HPACK::encode($fields)
      );

      // @ RST only when the peer may still send on the stream — after our
      //   END_STREAM an already-ended stream is fully closed without it.
      if ($this->syncStream !== 0 && ($this->syncStream >> 32) === $stream) {
         $this->syncStream = 0;
         $this->syncMeta = null;
         if ($this->opened > 0) {
            $this->opened--;
         }

         if (
            $this->Package === null
            || $this->Package->rejected
            || ((self::$rebound === false && $this->Package instanceof Connection)
               ? $this->Package
               : $this->Package->Connection)->status > self::STATUS_ESTABLISHED
            || $this->Package->lingering > 0
         ) {
            return null;
         }
         if ($this->hold() === false) {
            $this->controlWrote = true;
         }
         $this->watch();
         $this->park(false, 0, true);

         return null;
      }

      $Stream = $this->RawStreams[$stream] ?? null;
      if ($Stream !== null) {
         $ended = $Stream->ended;
         $released = $Stream->Buffers->retained;
         unset($this->RawStreams[$stream], $this->outputDeadlines[$stream], $this->backlogOffsets[$stream], $this->streamDrainProgress[$stream], $this->streamSent[$stream]);
         if ($this->opened > 0) {
            $this->opened--;
         }
         if ($ended === false) {
            $this->incompleteCount--;
         }
         $this->drop($released);
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($stream);
         }
         $Stream->close();

         if (
            $this->Package === null
            || $this->Package->rejected
            || ((self::$rebound === false && $this->Package instanceof Connection)
               ? $this->Package
               : $this->Package->Connection)->status > self::STATUS_ESTABLISHED
            || $this->Package->lingering > 0
         ) {
            return null;
         }
         if ($ended === false) {
            $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
            $this->latch();
            $this->Bodies->remember($stream, $Stream->supply, $this->supply);
            $this->Bodies->track($stream);
            $this->Bodies->expect($Stream->supply, $this->supply);
            // ! The answer is complete: the peer may stop sending, and still
            //   read it (RFC 9113 §8.1)
            $this->outbox .= Frame::pack(
               self::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::None->value)
            );
         }
         if ($this->hold() === false) {
            $this->controlWrote = true;
         }
         $this->watch();
         $this->park(false, 0, true);
      }

      // :
      return null;
   }

   /**
    * Refuse an invalid/forbidden stream from inside the decoder and charge the
    * rapid-reset churn budget so a peer cannot amplify canned 4xx/501 HEADERS
    * frames unboundedly (`public deny()` keeps its PATCH-frozen signature,
    * H-HSC-23).
    */
   private function refuse (int $stream, int $code): null|States
   {
      // ! Refused at its head, with a body to come: the stream was never opened
      $bodied = $this->ending === false && isSet($this->RawStreams[$stream]) === false;

      $State = $this->deny($stream, $code);
      if ($bodied && $State === null) {
         // ! The answer is complete: the peer may stop sending, and still read
         //   it (RFC 9113 §8.1)
         $this->outbox .= Frame::pack(
            self::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::None->value)
         );
         $this->Bodies->remember($stream, $this->Local->window, $this->supply);
         $this->Bodies->track($stream);
         $this->Bodies->expect($this->Local->window, $this->supply);
      }

      // :
      return $State;
   }

   /**
    * Reject a package whose request is complete, but whose connection was lost
    * before the encoder could have it.
    *
    * @param bool $bodied Whether a body, or the trailers after it, ended the
    *        request: `Server::$Request` is then the one that may own files,
    *        and no encoder will remove them.
    */
   private function abandon (bool $bodied): States
   {
      if ($bodied) {
         Server::$Request->clean();
      }

      // :
      return States::Rejected;
   }

   /**
    * Take the DATA of a stream that is closed, or that the peer has ended.
    *
    * ! A method of its own: the same test written in `decode()` costs every
    *   DATA frame some 250 instructions, though it never runs for them.
    */
   private function discard (int $stream, int $payload, bool $end = false): void
   {
      // ?: On its way when the server ended the stream (RFC 9113 §5.1). The
      //    peer did nothing to be charged for, and the reset has told it
      if (
         isSet($this->RawStreams[$stream]) === false
         && ($this->Bodies->admit($stream, $payload, $end) || $this->Bodies->discard($payload))
      ) {
         return;
      }

      // @
      $this->reset($stream, Errors::StreamClosed);
   }

   /**
    * Emit RST_STREAM and release the stream (stream error — connection lives).
    *
    * Returns `null` so a malformed-request check can `return $this->reset(...)`
    * straight out of `resolve()` and continue the frame loop.
    */
   protected function reset (int $stream, Errors $error): null
   {
      $this->outbox .= Frame::pack(
         self::FRAME_RST_STREAM, 0, $stream, pack('N', $error->value)
      );

      $removed = false;
      $incomplete = false;
      if ($this->syncStream !== 0 && ($this->syncStream >> 32) === $stream) {
         $this->syncStream = 0;
         $this->syncMeta = null;
         if ($this->opened > 0) {
            $this->opened--;
         }
         if ($this->Package === null || self::check($this->Package) === false) {
            return null;
         }
         $removed = true;
      }
      else if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && isSet($this->syncHeads[$stream])) {
         unset($this->syncHeads[$stream]);
         if ($this->syncHeads === []) {
            $this->counters &= ~self::FLAG_SYNC_HEADS;
         }
         if ($this->opened > 0) {
            $this->opened--;
         }
         $this->Bodies->track($stream);
         $this->Bodies->expect($this->Local->window, $this->supply);
         if ($this->Package === null || self::check($this->Package) === false) {
            return null;
         }
         $removed = true;
      }
      else if (isSet($this->RawStreams[$stream])) {
         $Stream = $this->RawStreams[$stream];
         if (
            $Stream->Reader !== null
            && $Stream->Reader->Failure === null
            && $Stream->Reader->ended === false
         ) {
            $Stream->Reader->fail(Causes::Reset, 'HTTP/2 stream reset.');
         }
         $incomplete = $Stream->ended === false;
         $released = $Stream->Buffers->retained;
         unset($this->RawStreams[$stream], $this->outputDeadlines[$stream], $this->backlogOffsets[$stream], $this->streamDrainProgress[$stream], $this->streamSent[$stream]);
         if ($this->opened > 0) {
            $this->opened--;
         }
         if ($incomplete) {
            $this->incompleteCount--;
         }
         $this->drop($released);
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($stream);
         }
         $Stream->close();
         if ($this->Package === null || self::check($this->Package) === false) {
            return null;
         }
         $removed = true;
      }
      else if ($stream === $this->peak && $this->ending === false && $error !== Errors::StreamClosed) {
         // ! Reset at its head, with a body to come: the stream was never opened
         $this->Bodies->track($stream);
         $this->Bodies->expect($this->Local->window, $this->supply);
      }

      // @ Bound server-emitted error RST_STREAM amplification (H-HSC-21):
      //   charge `count()` BEFORE `park()` (mirroring `FRAME_RST_STREAM`) so
      //   `$churn` / `$abortedAt` are up to date when `park()` evaluates state.
      if (
         $error !== Errors::RefusedStream
         && $this->Package !== null
         && self::check($this->Package)
      ) {
         if ($this->count($this->Package) !== null) {
            return null;
         }
         if ($this->churn >= 2) {
            $this->abortedAt = time();
         }
      }
      if ($incomplete) {
         $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
         $this->latch();
         $this->Bodies->track($stream);
         $this->Bodies->expect($Stream->supply, $this->supply);
      }

      if ($removed) {
         $this->watch();
         $this->park(false, 0, true);
      }

      // :
      return null;
   }

   /**
    * Drain window-blocked response tails (`Stream::$backlog`) after
    * WINDOW_UPDATE / SETTINGS credit, releasing streams that finish.
    */
   protected function pump (Packages $Package): void
   {
      /** @var TCP_Packages $Package */
      // ?
      if (
         $this->RawStreams === []
      ) {
         return;
      }

      // ! Share one serialized-byte allowance across every runnable stream.
      //   Without a connection-wide batch, 128 streams could each materialize
      //   one full allowance during the same callback.
      $budget = self::DATA_BATCH;
      $closed = false;
      $failed = false;
      $drainedAny = false;
      $hadControl = $this->outbox !== '';
      $this->counters = ($this->counters | self::FLAG_PUMPING) & ~self::FLAG_MORE_DATA;

      try {
         // @@
         foreach ($this->RawStreams as $id => $Stream) {
            $hasBody = $Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks);
            $trailerOnly = $hasBody === false
               && $Stream->sustained === false
               && $Stream->trailers !== null;
            if ($trailerOnly === false && ($hasBody === false || $this->window <= 0 || $Stream->window <= 0)) {
               continue;
            }

            $beforeBudget = $budget;
            [$frames, $done, $budget] = $this->drain($Stream, $id, $budget);
            if (self::check($Package) === false) {
               $this->counters &= ~self::FLAG_DRAIN_FAILED;
               return;
            }
            $this->outbox .= $frames;
            if ($budget < $beforeBudget) {
               $drainedAny = true;
            }

            if ($done) {
               if (($this->counters & self::FLAG_DRAIN_FAILED) !== 0) {
                  $failed = true;
                  $this->counters &= ~self::FLAG_DRAIN_FAILED;
               }
               else if (array_key_exists($id, $this->RawStreams)) {
                  $early = $Stream->ended === false;
                  $earlySupply = $early ? $Stream->supply : 0;
                  $released = $Stream->Buffers->retained;
                  unset($this->RawStreams[$id], $this->outputDeadlines[$id], $this->backlogOffsets[$id], $this->streamDrainProgress[$id]);
                  if ($this->opened > 0) {
                     $this->opened--;
                  }
                  if ($early) {
                     $this->incompleteCount--;
                     $this->Bodies->remember($id, $earlySupply, $this->supply);
                     $this->Bodies->expect($earlySupply, $this->supply);
                     if ($this->Bodies->latchedPeak !== 0) {
                        $this->Bodies->drop($id);
                     }
                     $this->outbox .= Frame::pack(
                        self::FRAME_RST_STREAM,
                        0,
                        $id,
                        pack('N', Errors::None->value)
                     );
                  }
                  $this->drop($released);
                  $Stream->close();
                  $closed = true;
                  if (self::check($Package) === false) { // @phpstan-ignore identical.alwaysFalse (Stream::close() Ownership callbacks may reject/close $Package re-entrantly)
                     return;
                  }
               }
            }

            if ($budget <= 9) {
               break;
            }
         }

         // @ Flush before `watch()` / `park()` / `schedule()` so a failed write
         //   leaves no stale timers or schedule closures, and `park(true)` clears
         //   `$controlWrote` AFTER the final DATA(END_STREAM) write leaves. Keep
         //   `FLAG_PUMPING` set across `flush()` so a synchronous `writing()
         //   -> drain() -> resume()` defers `guard()`/`schedule()` to `park()` below.
         if ($hadControl && $this->hold() === false) {
            $this->controlWrote = true;
         }
         if ($this->flush($Package) === false || self::check($Package) === false) {
            return;
         }

         if ($closed || $failed || ($drainedAny && $this->outputDeadlines !== [])) {
            $this->watch();
         }
         $this->park($closed, 0, $failed);

         // @ Wake any streaming response writers whose parked backlog drained
         //   below their backpressure watermark on this pass
         if ($drainedAny && $this->RawStreams !== [] && self::check($Package)) {
            $resumers = [];
            foreach ($this->RawStreams as $Stream) {
               if ($Stream->Owner instanceof Resuming) {
                  $resumers[] = $Stream->Owner;
               }
            }
            foreach ($resumers as $Resumer) {
               $Resumer->resume();
            }
         }
      }
      finally {
         $this->counters &= ~self::FLAG_PUMPING;
      }

      // @ Locally slicing DATA must not wait for another WINDOW_UPDATE when
      //   the peer already granted ample credit. Continue on a later reactor
      //   turn, after this batch has entered the ordered transport writer.
      if (
         self::check($Package)
         && (($budget <= 9 && $this->window > 0 && $this->owe()) || ($this->counters & self::FLAG_MORE_DATA) !== 0)
         && self::wait($Package) === false
      ) {
         $this->schedule();
      }
   }

   /**
    * Open one queued file segment at its current cursor only when the path
    * still matches the filesystem identity captured before response HEADERS.
    *
    * The returned handler belongs exclusively to the current `drain()` call.
    * It is never stored in Stream state.
    *
    * @param array<string,mixed> $segment
    * @return resource|false
    */
   protected function open (array $segment, int $position): mixed
   {
      $file = $segment['file'] ?? null;
      $offset = $segment['offset'] ?? null;
      $length = $segment['length'] ?? null;
      $identity = $segment['identity'] ?? null;
      if (
         ! is_string($file)
         || ! is_int($offset)
         || ! is_int($length)
         || ! is_array($identity)
         || ! is_int($identity['device'] ?? null)
         || ! is_int($identity['inode'] ?? null)
         || ! is_int($identity['mode'] ?? null)
         || ! is_int($identity['size'] ?? null)
         || ! is_int($identity['modified'] ?? null)
         || ! is_int($identity['changed'] ?? null)
         || $offset < 0
         || $length < 1
         || $position < 0
         || $position >= $length
         || $offset > $identity['size']
         || $length > $identity['size'] - $offset
      ) {
         return false;
      }

      $Handler = @fopen($file, 'rb');
      if ($Handler === false) {
         return false;
      }

      try {
         $state = @fstat($Handler);
         if (
            $state === false
            || $state['dev'] !== $identity['device']
            || $state['ino'] !== $identity['inode']
            || $state['mode'] !== $identity['mode']
            || $state['size'] !== $identity['size']
            || $state['mtime'] !== $identity['modified']
            || $state['ctime'] !== $identity['changed']
            || @fseek($Handler, $offset + $position) !== 0
         ) {
            @fclose($Handler);
            return false;
         }
      }
      catch (Throwable) {
         @fclose($Handler);
         return false;
      }

      return $Handler;
   }

   /**
    * Drain one stream's parked response tail (raw `backlog` + file/pad
    * `chunks`) into DATA frames, bounded by the connection + stream send
    * windows, the peer frame size and a strict serialized-byte batch. File
    * segments are read lazily per batch — never materialized whole.
    *
    * Called by `pump()` (window credit arrived) and by
    * `Encoder_HTTP2::frame()` (first drain, DATA rides with HEADERS) for
    * every response its direct DATA fast-lane (1..N peer-sized frames
    * fitting both send windows and `DATA_BATCH`) does not take.
    *
    * @param null|int $budget Maximum serialized bytes for this call. `null`
    *                         selects the hard per-callback DATA batch.
    * @return array{0: string, 1: bool, 2: int} Packed DATA frames, whether
    *         the tail finished, and the unspent serialized-byte allowance.
    */
   public function drain (
      Stream $Stream,
      int $stream,
      null|int $budget = null
   ): array
   {
      // !
      /** @var list<string> $parts */
      $parts = [];
      $limit = max(1, $this->Remote->frame);
      $budget = min(self::DATA_BATCH, max(0, $budget ?? self::DATA_BATCH));
      // ! Ephemeral file ownership: one handler may be reused while this
      //   serialized batch is built, but it never enters persistent Stream
      //   state and is closed before every return.
      $Handler = false;
      $handlerChunk = -1;
      $drainedBytes = 0;
      $streamDrained = false;
      $this->counters &= ~self::FLAG_DRAIN_FAILED;
      $backlogCursor = 0;
      $backlogLen = 0;
      $backlogHead = '';
      if ($Stream->backlog !== '') {
         $backlogLen = strlen($Stream->backlog);
         $entry = $this->backlogOffsets[$stream] ?? null;
         if (
            $entry !== null
            && $backlogLen >= $entry['length']
            && $entry['offset'] < $backlogLen
            && strncmp($Stream->backlog, $entry['head'], strlen($entry['head'])) === 0
         ) {
            $backlogCursor = $entry['offset'];
            $backlogHead = strlen($entry['head']) < 16 && $backlogLen > strlen($entry['head'])
               ? substr($Stream->backlog, 0, 16)
               : $entry['head'];
         }
         else {
            unset($this->backlogOffsets[$stream]);
            $backlogHead = substr($Stream->backlog, 0, 16);
         }
      }
      else {
         unset($this->backlogOffsets[$stream]);
      }

      try {
         // @@
         while ($this->window > 0 && $Stream->window > 0 && $budget > 9) {
            // # Raw body tail (O(n) cursor + post-loop lazy compaction, H-HSC-29 / OL-H2-7)
            if ($Stream->backlog !== '') {
               $remaining = $backlogLen - $backlogCursor;
               $send = min(
                  $this->window,
                  $Stream->window,
                  $remaining,
                  $limit,
                  $budget - 9
               );
               $payload = substr($Stream->backlog, $backlogCursor, $send);
               $backlogCursor += $send;
               if ($backlogCursor >= $backlogLen) {
                  $Stream->backlog = '';
                  $backlogCursor = 0;
                  $backlogLen = 0;
                  unset($this->backlogOffsets[$stream]);
               }
               // ! Real consumption — advance the flow-control progress clock
               //   only on full non-sustained stream tail drain or a >= 16 KiB
               //   per-stream quantum so sub-quantum WINDOW_UPDATE trickles on
               //   buffered OR sustained streams cannot defeat `$maxWriteWallTime`
               //   (`expire()`, `Writer::wait()`, or `SSE::watch()`).
               $progress = ($this->streamDrainProgress[$stream] ?? 0) + $send;
               $tailDrained = $Stream->backlog === ''
                  && $Stream->sustained === false
                  && $Stream->chunk >= count($Stream->chunks);
               if ($tailDrained || $progress >= 16_384) {
                  $Stream->drained = time();
                  $streamDrained = true;
                  unset($this->streamDrainProgress[$stream]);
               }
               else {
                  $this->streamDrainProgress[$stream] = $progress;
               }
               $drainedBytes += $send;
               $this->window -= $send;
               $Stream->window -= $send;
               $budget -= 9 + $send;

               $done = $Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks)
                  && $Stream->sustained === false;
               $hasTrailers = $done && $Stream->trailers !== null;
               $parts[] = pack(
                  'NCN',
                  ($send << 8) | self::FRAME_DATA,
                  ($done && $hasTrailers === false) ? self::FLAG_END_STREAM : 0,
                  $stream & 0x7fffffff
               );
               $parts[] = $payload;
               if ($hasTrailers) {
                  $trailersBlock = $Stream->trailers;
                  $Stream->trailers = null;
                  $parts[] = $this->trail($stream, $trailersBlock, $limit);
               }
               continue;
            }

            // ?: All segments sent
            $segment = $Stream->chunks[$Stream->chunk] ?? null;
            if ($segment === null) {
               break;
            }

            // # In-memory segment (multipart/range pads)
            if (is_string($segment['data'] ?? null)) {
               $data = $segment['data'];
               $position = is_int($segment['position'] ?? null) ? $segment['position'] : 0;
               $remaining = strlen($data) - $position;
               if ($remaining <= 0) {
                  $Stream->chunks[$Stream->chunk]['data'] = '';
                  $Stream->chunk++;
                  continue;
               }

               $send = min(
                  $this->window,
                  $Stream->window,
                  $remaining,
                  $limit,
                  $budget - 9
               );
               $payload = substr($data, $position, $send);
               $position += $send;
               $Stream->chunks[$Stream->chunk]['position'] = $position;
               if ($position >= strlen($data)) {
                  // @ Drop the consumed in-memory pad immediately. Keeping the
                  //   original string in an already-passed array slot would make
                  //   the heap outlive its reservation until stream teardown.
                  $Stream->chunks[$Stream->chunk]['data'] = '';
                  $Stream->chunk++;
               }

               // ! Real consumption — require full tail drain or a >= 16 KiB
               //   per-stream quantum (same as raw backlog) so 1-byte
               //   WINDOW_UPDATE trickles on multipart/range pads cannot
               //   defeat `$maxWriteWallTime`.
               $progress = ($this->streamDrainProgress[$stream] ?? 0) + $send;
               if ($Stream->chunk >= count($Stream->chunks) || $progress >= 16_384) {
                  $Stream->drained = time();
                  $streamDrained = true;
                  unset($this->streamDrainProgress[$stream]);
               }
               else {
                  $this->streamDrainProgress[$stream] = $progress;
               }
               $drainedBytes += $send;
               $this->window -= $send;
               $Stream->window -= $send;
               $budget -= 9 + $send;
               $done = $Stream->chunk >= count($Stream->chunks)
                  && $Stream->sustained === false;
               $hasTrailers = $done && $Stream->trailers !== null;

               $parts[] = pack(
                  'NCN',
                  ($send << 8) | self::FRAME_DATA,
                  ($done && $hasTrailers === false) ? self::FLAG_END_STREAM : 0,
                  $stream & 0x7fffffff
               );
               $parts[] = $payload;
               if ($hasTrailers) {
                  $trailersBlock = $Stream->trailers;
                  $Stream->trailers = null;
                  $parts[] = $this->trail($stream, $trailersBlock, $limit);
               }
               continue;
            }

            // # File segment
            $file = $segment['file'] ?? null;
            $length = $segment['length'] ?? null;
            if (is_string($file) === false || is_int($length) === false) {
               $Stream->chunk++;
               continue;
            }

            $position = is_int($segment['position'] ?? null) ? $segment['position'] : 0;
            $remaining = $length - $position;
            if ($remaining <= 0) {
               if (is_resource($Handler)) {
                  @fclose($Handler);
                  $Handler = false;
               }
               $handlerChunk = -1;
               // @ Defensive cleanup for Stream state created by an older
               //   decoder revision before a hot worker reload.
               $Legacy = $segment['handler'] ?? null;
               if (is_resource($Legacy)) {
                  @fclose($Legacy);
                  unset($Stream->chunks[$Stream->chunk]['handler']);
               }
               $Stream->chunk++;
               continue;
            }

            $available = min(
               $this->window,
               $Stream->window,
               $remaining,
               $limit
            );
            $bytes = min($available, $budget - 9);
            $minimum = $length > self::FILE_QUANTUM
               ? min(self::FILE_QUANTUM, $remaining)
               : 1;
            if ($bytes < $minimum) {
               // ? Peer credit below the quantum must wait for WINDOW_UPDATE.
               //   If peer credit is already ample, only this callback's local
               //   serialized-byte budget is exhausted; schedule another turn
               //   so a segment boundary cannot strand the file indefinitely.
               if ($available >= $minimum) {
                  if (($this->counters & self::FLAG_PUMPING) !== 0) {
                     $this->counters |= self::FLAG_MORE_DATA;
                  }
                  else {
                     $this->schedule();
                  }
               }
               break;
            }

            // ?! Lazy and ephemeral: open only after real window credit, pin the
            //   verified handle for this drain quantum, then close before
            //   returning to the event loop. A zero-window peer therefore owns
            //   metadata and a cursor, never a process descriptor.
            if (
               ! is_resource($Handler)
               || $handlerChunk !== $Stream->chunk
            ) {
               if (is_resource($Handler)) {
                  @fclose($Handler);
               }
               $Handler = $this->open($segment, $position);
               $handlerChunk = $Stream->chunk;
               if ($Handler === false) {
                  if (($this->RawStreams[$stream] ?? null) === $Stream) {
                     $released = $Stream->Buffers->retained;
                     unset($this->RawStreams[$stream], $this->outputDeadlines[$stream], $this->backlogOffsets[$stream], $this->streamDrainProgress[$stream], $this->streamSent[$stream]);
                     if ($this->opened > 0) {
                        $this->opened--;
                     }
                     if ($Stream->ended === false) {
                        $this->incompleteCount--;
                        $this->Bodies->track($stream);
                        $this->Bodies->expect($Stream->supply, $this->supply);
                     }
                     $this->drop($released);
                     if ($this->Bodies->latchedPeak !== 0) {
                        $this->Bodies->drop($stream);
                     }
                  }
                  $this->counters |= self::FLAG_DRAIN_FAILED;
                  $Stream->close();
                  $parts[] = Frame::pack(
                     self::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::Internal->value)
                  );
                  return [implode('', $parts), true, $budget];
               }
            }

            try {
               $payload = @fread($Handler, $bytes);
            }
            catch (Throwable) {
               $payload = false;
            }
            if ($payload === false || $payload === '') {
               if (is_resource($Handler)) {
                  @fclose($Handler);
                  $Handler = false;
               }
               $handlerChunk = -1;
               if (($this->RawStreams[$stream] ?? null) === $Stream) {
                  $released = $Stream->Buffers->retained;
                  unset($this->RawStreams[$stream], $this->outputDeadlines[$stream], $this->backlogOffsets[$stream], $this->streamDrainProgress[$stream], $this->streamSent[$stream]);
                  if ($this->opened > 0) {
                     $this->opened--;
                  }
                  if ($Stream->ended === false) {
                     $this->incompleteCount--;
                     $this->Bodies->track($stream);
                     $this->Bodies->expect($Stream->supply, $this->supply);
                  }
                  $this->drop($released);
                  if ($this->Bodies->latchedPeak !== 0) {
                     $this->Bodies->drop($stream);
                  }
               }
               $this->counters |= self::FLAG_DRAIN_FAILED;
               $Stream->close();
               $parts[] = Frame::pack(
                  self::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::Internal->value)
               );
               return [implode('', $parts), true, $budget];
            }

            $read = strlen($payload);
            $position += $read;
            $drainedBytes += $read;
            $this->window -= $read;
            $Stream->window -= $read;
            $budget -= 9 + $read;
            $Stream->chunks[$Stream->chunk]['position'] = $position;

            if ($position >= $length) {
               @fclose($Handler);
               $Handler = false;
               $handlerChunk = -1;
               $Stream->chunk++;
            }

            $done = $Stream->chunk >= count($Stream->chunks)
               && $Stream->sustained === false;
            // ! Real consumption — require full tail drain or a >= 16 KiB
            //   per-stream quantum (matching raw backlog and pad segments,
            //   H-HSC-22) so 1-byte WINDOW_UPDATE trickles on <= 4 KiB files
            //   cannot indefinitely refresh `$Stream->drained` past `$maxWriteWallTime`.
            $progress = ($this->streamDrainProgress[$stream] ?? 0) + $read;
            if ($done || $progress >= 16_384) {
               $Stream->drained = time();
               $streamDrained = true;
               unset($this->streamDrainProgress[$stream]);
            }
            else {
               $this->streamDrainProgress[$stream] = $progress;
            }
            $hasTrailers = $done && $Stream->trailers !== null;
            $parts[] = pack(
               'NCN',
               ($read << 8) | self::FRAME_DATA,
               ($done && $hasTrailers === false) ? self::FLAG_END_STREAM : 0,
               $stream & 0x7fffffff
            );
            $parts[] = $payload;
            if ($hasTrailers) {
               $trailersBlock = $Stream->trailers;
               $Stream->trailers = null;
               $parts[] = $this->trail($stream, $trailersBlock, $limit);
            }
         }
      }
      finally {
         if (is_resource($Handler)) {
            @fclose($Handler);
         }
      }

      // ? Pending trailing HEADERS after an empty/drained backlog (5c writer)
      if (
         $Stream->trailers !== null
         && $Stream->backlog === ''
         && $Stream->chunk >= count($Stream->chunks)
         && $Stream->sustained === false
      ) {
         $trailersBlock = $Stream->trailers;
         $Stream->trailers = null;
         $parts[] = $this->trail($stream, $trailersBlock, $limit);
      }

      // @ Compact consumed backlog prefix once per drain() once it crosses
      //   max(1 KiB, 25%) — amortized O(n) (<= 3x copies) for both buffered
      //   and sustained SSE streams while reconciling ledger reservations (H-HSC-29).
      if ($Stream->backlog !== '' && $backlogCursor > 0) {
         if ($backlogCursor >= max(1_024, intdiv($backlogLen, 4))) {
            $Stream->backlog = substr($Stream->backlog, $backlogCursor);
            unset($this->backlogOffsets[$stream]);
         }
         else {
            $this->backlogOffsets[$stream] = [
               'offset' => $backlogCursor,
               'length' => $backlogLen,
               'head' => $backlogHead,
            ];
         }
      }

      // :
      // @ Every successful path only consumes retained bytes here. Reconcile
      //   once after ownership moved into event-local DATA frames.
      $beforeRetained = $Stream->Buffers->retained;
      $Stream->Buffers->reserve($Stream->measure());
      $deltaRetained = $Stream->Buffers->retained - $beforeRetained;
      if ($deltaRetained !== 0 && ($this->RawStreams[$stream] ?? null) === $Stream) {
         if (self::$bound === false) {
            self::bind();
         }
         $cache = $this->weighCache;
         if (
            $cache >= 0
            && ($cache >> 48) === self::$buffersEpoch
            && (($cache >> 32) & 0xFFFF) === count($this->RawStreams)
         ) {
            $sum = $cache & 0xFFFF_FFFF;
            if ($deltaRetained >= -$sum && $deltaRetained <= 0xFFFF_FFFF - $sum) {
               $this->weighCache = ($cache & ~0xFFFF_FFFF) | ($sum + $deltaRetained);
            }
            else {
               $this->weighCache = -1;
            }
         }
         else {
            $this->weighCache = -1;
         }
      }

      $done = $Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks)
         && $Stream->sustained === false;
      if ($done) {
         unset($this->outputDeadlines[$stream], $this->streamDrainProgress[$stream]);
      }
      else if ($streamDrained && $Stream->sustained === false) {
         $this->outputDeadlines[$stream] = self::span(max(1, TCP_Server_CLI::$maxWriteWallTime + 1));
      }
      if ($drainedBytes > 0) {
         $this->streamSent[$stream] = ($this->streamSent[$stream] ?? 0) + $drainedBytes;
         $this->drainProgress += $drainedBytes;
         if ($this->drainProgress >= 16_384) {
            $this->drainProgress = 0;
            $this->dispatched = true;
            $this->abortedAt = 0;
            $this->uncompletedAborts = 0;
            $this->stalledAborted = false;
            if ($Stream->sustained === false) {
               $this->stalledProgressed = true;
            }
            $this->idleDeadline = 0;
            $this->guardDeferred = false;
            $this->guardExpired = false;
            $this->streamAtSec = time();
            if ($this->stalledSince > 0) {
               if ($Stream->sustained && $this->outputDeadlines === []) {
                  $this->stalledSince = 0;
               }
               else {
                  $this->stalledSince = $this->streamAtSec;
                  if ($this->reclaimable && $this->reclaimIdle === false && $this->Package !== null) {
                     $this->mark($this->Package, $this->stalledSince, idle: false);
                  }
               }
            }
         }
      }
      if (
         $done === false
         && ($Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks))
         && $this->window > 0
         && $Stream->window > 0
         && $budget <= 9
      ) {
         if (($this->counters & self::FLAG_PUMPING) !== 0) {
            $this->counters |= self::FLAG_MORE_DATA;
         }
         else {
            $this->schedule();
         }
      }

      return [
         $parts === [] ? '' : implode('', $parts),
         $done,
         $budget
      ];
   }

   /**
    * Continue a locally-sliced DATA tail on a later reactor turn.
    *
    * A previous serialized batch must first leave the decoder and enter the
    * ordered writer. Backpressured writers call `resume()` after their queue
    * drains, so this scheduler never polls slow connections.
    */
   protected function schedule (): void
   {
      if (self::$bound === false) {
         self::bind();
      }
      if (
         $this->scheduled
         || $this->Package === null
         || isset(TCP_Server_CLI::$Event) === false
      ) {
         return;
      }

      $this->scheduled = true;
      TCP_Server_CLI::$Event->defer(
         (int) hrtime(true),
         function (): void {
            $this->scheduled = false;
            $Package = $this->Package;

            if ($Package === null || $Package->rejected || $Package->lingering > 0) {
               return;
            }
            if (self::$bound === false) {
               self::bind();
            }
            $Connection = (self::$rebound === false && $Package instanceof Connection)
               ? $Package
               : $Package->Connection;
            if (
               $Connection->status > Decoder_HTTP2::STATUS_ESTABLISHED
               || is_resource($Connection->Socket) === false
            ) {
               return;
            }

            if (self::wait($Package)) {
               return;
            }

            $this->pump($Package);
         }
      );
   }

   /**
    * Reset streams whose incomplete request or parked output exceeded its
    * independent absolute deadline.
    *
    * Request deadlines are monotonic and never refreshed by PING, DATA
    * trickles, WINDOW_UPDATE, writes or SSE activity. Output deadlines keep
    * their existing progress clock: `Stream::$drained` advances only when
    * drain() consumes bytes. Sustained streams are exempt from output expiry.
    */
   protected function expire (): bool
   {
      if (self::$bound === false) {
         self::bind();
      }
      $nowNS = (int) hrtime(true);

      // ! Unsettled HTTP/2 connection (missing preface or initial client
      //   SETTINGS on TLS-ALPN `h2` or cleartext `h2c`): enforced even when
      //   `connectionIdleTimeout === 0` (H-HSC-18).
      if (
         $this->settled === false
         && $this->handshakeDeadline > 0
         && $nowNS >= $this->handshakeDeadline
         && $this->Package !== null
      ) {
         $this->handshakeDeadline = 0;
         $this->fail(
            $this->Package,
            Errors::Protocol,
            'HTTP/2 handshake timeout'
         );
         return true;
      }

      // ! Idle non-held HTTP/2 connection (zero-stream, stalled output, or
      //   incomplete request body — H-HSC-18 / H-HSC-20 / H-HSC-24): PING ACK
      //   writes, 1-byte DATA/WINDOW_UPDATE trickles, or rotating streams cannot
      //   renew an idle connection indefinitely.
      if (
         $this->settled
         && $this->idleDeadline > 0
         && $nowNS >= $this->idleDeadline
         && $this->Package !== null
         && $this->lapse()
      ) {
         if (
            Ownership::check(
               (self::$rebound === false && $this->Package instanceof Connection)
                  ? $this->Package
                  : $this->Package->Connection
            ) === false
            && self::wait($this->Package) === false
         ) {
            $this->idleDeadline = 0;
            $this->guardDeferred = false;
            $this->guardExpired = false;
            $this->fail(
               $this->Package,
               Errors::None,
               'idle timeout'
            );
            return true;
         }
         if (self::wait($this->Package)) {
            $this->guardDeferred = true;
            $this->guardExpired = true;
            $this->parkedResponse = false;
         }
         $this->idleDeadline = 0;
      }

      $Streams = $this->RawStreams;
      if ($Streams === []) {
         return false;
      }

      $writeDeadline = TCP_Server_CLI::$maxWriteWallTime;
      $now = time();
      $requests = false;
      $closedCount = 0;
      $skewed = false;

      foreach ($Streams as $id => $Stream) {
         if ($closedCount > 0 && array_key_exists($id, $this->RawStreams) === false) {
            continue;
         }
         // ! Absolute inbound lifetime (plus streamed idle deadline when armed).
         //   Skipped once a non-sustained early response is already parked
         //   draining in `$Stream->backlog` (governed by `outputDeadlines` /
         //   `maxWriteWallTime`, not the abandoned request's idle timer).
         //   Buffered body progress never moves `$deadline`; streamed idle
         //   progress requires >= 16 KiB real DATA (`Reader::IDLE_QUANTUM`).
         $inboundActive = $Stream->ended === false
            && ($Stream->responded === false || $Stream->sustained);
         $wallExpired = $inboundActive
            && $Stream->deadline > 0
            && $nowNS >= $Stream->deadline;
         $idleExpired = $inboundActive
            && $Stream->idleDeadline > 0
            && $nowNS >= $Stream->idleDeadline;
         if ($wallExpired || $idleExpired) {
            // ! HPACK blocks are connection-scoped and cannot be abandoned
            //   stream-locally. Expiring the Stream that owns an unfinished
            //   trailer block would leave resolve() with no Stream after the
            //   matching CONTINUATION. Fail the connection atomically instead.
            if ($this->expected === $id && $this->Package !== null) {
               $this->fail(
                  $this->Package,
                  Errors::EnhanceYourCalm,
                  'header continuation exceeded request deadline'
               );
               return true;
            }

            // ?: Opt-in streamed request with a handler actively parked in
            //    `read()`: deliver typed IdleTimeout/WallTimeout Failure so
            //    the handler (or Response::loop()) can react cleanly, while
            //    keeping a short safety wall deadline so a hanging catch
            //    cannot pin the stream open forever.
            if (
               $Stream->Reader !== null
               && $Stream->Reader->Failure === null
               && $Stream->Reader->awaiting
            ) {
               $Stream->idleDeadline = 0;
               $Stream->deadline = self::span(max(1, min(5, TCP_Server_CLI::$maxWriteWallTime)));
               $Stream->Reader->fail(
                  $wallExpired ? Causes::WallTimeout : Causes::IdleTimeout,
                  $wallExpired
                     ? 'Streamed request body exceeded wall-time limit.'
                     : 'Streamed request body exceeded idle-time limit.'
               );
               $requests = true;
               continue;
            }

            if (
               $Stream->Reader !== null
               && $Stream->Reader->Failure === null
               && $Stream->Reader->ended === false
            ) {
               $Stream->Reader->fail(
                  $wallExpired ? Causes::WallTimeout : Causes::IdleTimeout,
                  $wallExpired
                     ? 'Streamed request body exceeded wall-time limit.'
                     : 'Streamed request body exceeded idle-time limit.'
               );
            }

            $form = $Stream->Downloading !== null;
            $released = $Stream->Buffers->retained;
            unset($this->RawStreams[$id], $this->outputDeadlines[$id], $this->backlogOffsets[$id], $this->streamDrainProgress[$id], $this->streamSent[$id]);
            if ($this->opened > 0) {
               $this->opened--;
            }
            $this->incompleteCount--;
            $this->drop($released);
            if ($this->Bodies->latchedPeak !== 0) {
               $this->Bodies->drop($id);
            }
            $Stream->close();
            $closedCount++;
            if ($this->Package === null || self::check($this->Package) === false) {
               return true;
            }
            if ($this->count($this->Package) !== null) {
               return true;
            }
            $this->incompleteAborts = max($this->incompleteAborts + 1, 2);
            $this->latch();
            $this->Bodies->track($id);
            $this->Bodies->expect($Stream->supply, $this->supply);
            if ($this->churn >= 2) {
               $this->abortedAt = $now;
            }

            // ? A form past its deadline gets the 408 of HTTP/1.1, and a reset
            //   that lets the client read it (RFC 9113 §8.1)
            if ($form) {
               $this->outbox .= Frame::pack(
                  self::FRAME_HEADERS,
                  self::FLAG_END_HEADERS | self::FLAG_END_STREAM,
                  $id,
                  $this->prepend() . HPACK::encode([[':status', '408']])
               );
            }
            $this->outbox .= Frame::pack(
               self::FRAME_RST_STREAM,
               0,
               $id,
               pack('N', ($form ? Errors::None : Errors::EnhanceYourCalm)->value)
            );
            $requests = true;
            continue;
         }

         // ? A stalled stream can be holding file/pad metadata with an EMPTY
         //   raw backlog. File handlers are ephemeral, but the response cursor
         //   and protocol state still require a bounded lifetime.
         if (
            $Stream->sustained
            || ($Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks))
         ) {
            continue;
         }
         if (($now - $Stream->drained) <= $writeDeadline) {
            // @ Guard against wall-clock vs monotonic-clock skew: never leave
            //   an expired `$outputDeadlines[$id]` behind for `watch()` to spin on.
            if (isSet($this->outputDeadlines[$id]) && $nowNS >= $this->outputDeadlines[$id]) {
               $this->outputDeadlines[$id] = self::span(max(1, ($Stream->drained + $writeDeadline + 1) - $now));
               $skewed = true;
            }
            continue;
         }

         $owned = $Stream->Owner !== null;
         $released = $Stream->Buffers->retained;
         unset($this->RawStreams[$id], $this->outputDeadlines[$id], $this->backlogOffsets[$id], $this->streamDrainProgress[$id], $this->streamSent[$id]);
         if ($this->opened > 0) {
            $this->opened--;
         }
         if ($Stream->ended === false) {
            $this->incompleteCount--;
            $this->Bodies->track($id);
            $this->Bodies->expect($Stream->supply, $this->supply);
         }
         $this->drop($released);
         if ($this->Bodies->latchedPeak !== 0) {
            $this->Bodies->drop($id);
         }
         $Stream->close();
         $closedCount++;
         if ($this->Package === null || self::check($this->Package) === false) {
            return true;
         }
         if ($this->count($this->Package) !== null) {
            return true;
         }
         if ($this->churn >= 2) {
            $this->abortedAt = $now;
         }

         $this->outbox .= Frame::pack(
            self::FRAME_RST_STREAM,
            0,
            $id,
            pack('N', ($owned ? Errors::Cancel : Errors::EnhanceYourCalm)->value)
         );
      }

      if ($closedCount > 0) {
         $this->park(false, 0, true, false, false, $closedCount);
      }

      return $requests || $closedCount > 0 || $skewed;
   }

   /**
    * Keep exactly one monotonic timer for the nearest incomplete Stream,
    * parked non-sustained outbound Stream, handshake, or idle deadline.
    */
   protected function watch (): void
   {
      $this->counters &= ~self::FLAG_WATCH_DIRTY;
      if (self::$bound === false) {
         self::bind();
      }
      if (
         $this->Package === null
         || $this->Package->rejected
         || ((self::$rebound === false && $this->Package instanceof Connection)
            ? $this->Package
            : $this->Package->Connection)->status > self::STATUS_ESTABLISHED
         || $this->Package->lingering > 0
         || isset(TCP_Server_CLI::$Event) === false
      ) {
         return;
      }

      $deadline = 0;
      if ($this->settled === false && $this->handshakeDeadline > 0) {
         $deadline = $this->handshakeDeadline;
      }
      else if (
         $this->idleDeadline > 0
         && $this->lapse()
      ) {
         $deadline = $this->idleDeadline;
      }
      foreach ($this->RawStreams as $Stream) {
         if ($Stream->ended) {
            continue;
         }
         if ($Stream->deadline > 0 && ($deadline === 0 || $Stream->deadline < $deadline)) {
            $deadline = $Stream->deadline;
         }
         if ($Stream->idleDeadline > 0 && ($deadline === 0 || $Stream->idleDeadline < $deadline)) {
            $deadline = $Stream->idleDeadline;
         }
      }
      foreach ($this->outputDeadlines as $id => $outDeadline) {
         if (isSet($this->RawStreams[$id]) === false) {
            unset($this->outputDeadlines[$id]);
            continue;
         }
         if ($deadline === 0 || $outDeadline < $deadline) {
            $deadline = $outDeadline;
         }
      }

      // @ PING/DATA activity does not change absolute deadlines. Avoid
      //   cancel/register churn when a state transition leaves the same
      //   nearest Stream armed.
      if (
         $this->timer > 0
         && $this->timerDeadline === $deadline
      ) {
         return;
      }

      if ($this->timer > 0) {
         TCP_Server_CLI::$Event->cancel($this->timer);
      }
      $this->timer = 0;
      $this->timerDeadline = 0;
      if ($deadline === 0) {
         $this->Timer = null;
         return;
      }

      $this->Timer ??= $this->tick(...);
      $this->timer = TCP_Server_CLI::$Event->defer($deadline, $this->Timer);
      $this->timerDeadline = $deadline;
   }

   /**
    * Handle a fired monotonic deadline timer (handshake, idle, request, or output stall).
    */
   private function tick (): void
   {
      $this->timer = 0;
      $this->timerDeadline = 0;
      $Package = $this->Package;
      if ($Package === null || $Package->rejected || $Package->lingering > 0) {
         $this->Timer = null;
         return;
      }
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      if (
         $Connection->status > self::STATUS_ESTABLISHED
         || is_resource($Connection->Socket) === false
      ) {
         $this->Timer = null;
         return;
      }

      $this->expire();
      $Package = $this->Package;
      if (
         $Package === null // @phpstan-ignore identical.alwaysFalse (expire() → Stream::close() → disconnect() may null $this->Package)
         || $Package->rejected
         || ((self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection)->status > self::STATUS_ESTABLISHED
         || $Package->lingering > 0
      ) {
         $this->Timer = null;
         return;
      }
      if (
         $this->settled
         && $this->lapse()
         && (
            $this->outbox !== ''
            || $this->controlWrote
            || $this->stalledSince > 0
            || $this->incompleteSince > 0
         )
      ) {
         if ($this->guard($Package) !== null) {
            $this->Timer = null;
            return;
         }
      }
      if ($this->flush($Package) === false || self::check($Package) === false) {
         $this->Timer = null;
         return;
      }
      $this->watch();
   }

   /**
    * Admit one decoded head under the connection and worker authorities, on
    * the stream's one token: its price joins the token and stays recorded in
    * `Stream::$head`, so every later resize of the token (`measure()`) keeps
    * it until `Stream::close()` returns both.
    */
   protected function admit (Stream $Stream, int $bytes): bool
   {
      // ? Exact-class fast path: inline `permit()` so stream admission stays
      //   O(1) on `$weighCache` without any worker-wide static flag.
      if (($this->counters & self::FLAG_EXACT) !== 0) {
         if (self::$bound === false) {
            self::bind();
         }
         $wanted = $bytes > 0 ? $bytes : 0;
         $before = $Stream->Buffers->retained;
         $growth = $wanted - $before;
         if ($growth > 0) {
            $retained = $this->weigh();
            $limit = TCP_Server_CLI::$maxPendingBytes;
            $limit = $limit > 0 ? $limit : 0;
            if ($retained > $limit || $growth > $limit - $retained) {
               return false;
            }
         }

         $admitted = $Stream->Buffers->reserve($wanted);
         $delta = $Stream->Buffers->retained - $before;
         if ($delta !== 0 && ($this->RawStreams[$Stream->id] ?? null) === $Stream) {
            $cache = $this->weighCache;
            if (
               $cache >= 0
               && ($cache >> 48) === self::$buffersEpoch
               && (($cache >> 32) & 0xFFFF) === count($this->RawStreams)
            ) {
               $sum = $cache & 0xFFFF_FFFF;
               if ($delta >= -$sum && $delta <= 0xFFFF_FFFF - $sum) {
                  $this->weighCache = ($cache & ~0xFFFF_FFFF) | ($sum + $delta);
               }
               else {
                  $this->weighCache = -1;
               }
            }
            else {
               $this->weighCache = -1;
            }
         }
         if ($admitted === false) {
            return false;
         }

         // @
         $Stream->head = $bytes;

         // :
         return true;
      }

      $admitted = $this->permit($Stream->Buffers, $bytes);
      $this->weighCache = -1;
      if ($admitted === false) {
         return false;
      }

      // @
      $Stream->head = $bytes;

      // :
      return true;
   }

   /** Conservatively price one connection's advertised HPACK table capacity and its `:path` memo. */
   protected static function estimate (int $limit): int
   {
      $table = max(0, $limit);
      if ($table > intdiv(PHP_INT_MAX, self::HPACK_LIST_FACTOR)) {
         return PHP_INT_MAX;
      }
      $strings = $table * self::HPACK_LIST_FACTOR;
      $entries = intdiv($table, 32);
      if (
         $entries > intdiv(
            PHP_INT_MAX - self::HPACK_BASE_BYTES - self::HPACK_MEMO_BYTES,
            self::HPACK_ENTRY_BYTES
         )
      ) {
         return PHP_INT_MAX;
      }
      $containers = self::HPACK_BASE_BYTES
         + self::HPACK_MEMO_BYTES
         + $entries * self::HPACK_ENTRY_BYTES;
      if ($strings > PHP_INT_MAX - $containers) {
         return PHP_INT_MAX;
      }

      return $strings + $containers;
   }

   /** Measure every transport-owned reservation on this HTTP/2 connection. */
   protected function weigh (): int
   {
      if (self::$bound === false) {
         self::bind();
      }
      $total = $this->Buffers->retained;
      $hpack = $this->HPACKBuffers->retained;
      $total = $hpack > PHP_INT_MAX - $total ? PHP_INT_MAX : $total + $hpack;

      $sync = $this->syncStream;
      $syncHead = ($sync !== 0 && isSet($this->RawStreams[$sync >> 32]) === false)
         ? ($sync & 0xFFFF_FFFF)
         : 0;
      if (($this->counters & self::FLAG_SYNC_HEADS) !== 0 && $this->memo !== null) {
         $headsSum = count($this->syncHeads) * $this->memo[8];
         $syncHead = $headsSum > PHP_INT_MAX - $syncHead ? PHP_INT_MAX : $syncHead + $headsSum;
      }
      $exact = ($this->counters & self::FLAG_EXACT) !== 0;
      $epoch = self::$buffersEpoch;

      if ($this->RawStreams === []) {
         if ($exact) {
            $this->weighCache = ($epoch >= 0 && $epoch < 32_768) ? ($epoch << 48) : -1;
         }

         return $syncHead > PHP_INT_MAX - $total
            ? PHP_INT_MAX
            : $total + $syncHead;
      }

      $count = count($this->RawStreams);
      if ($exact) {
         $cache = $this->weighCache;
         if (
            $cache >= 0
            && ($cache >> 48) === $epoch
            && (($cache >> 32) & 0xFFFF) === $count
         ) {
            $sum = $cache & 0xFFFF_FFFF;
            $total = $sum > PHP_INT_MAX - $total ? PHP_INT_MAX : $total + $sum;

            return $syncHead > PHP_INT_MAX - $total
               ? PHP_INT_MAX
               : $total + $syncHead;
         }
      }

      // @@ Each stream's one token (head + tail) read in place: no array
      //   built per stream
      $retained = 0;
      foreach ($this->RawStreams as $Stream) {
         $bytes = $Stream->Buffers->retained;
         $retained = $bytes > PHP_INT_MAX - $retained ? PHP_INT_MAX : $retained + $bytes;
      }
      if ($exact) {
         $this->weighCache = ($epoch >= 0 && $epoch < 32_768 && $count < 65_536 && $retained <= 0xFFFF_FFFF)
            ? (($epoch << 48) | ($count << 32) | $retained)
            : -1;
      }

      $total = $retained > PHP_INT_MAX - $total ? PHP_INT_MAX : $total + $retained;

      return $syncHead > PHP_INT_MAX - $total
         ? PHP_INT_MAX
         : $total + $syncHead;
   }

   /** Admit one absolute owner reservation under connection + worker caps. */
   public function permit (Buffers $Buffers, int $bytes): bool
   {
      $wanted = $bytes > 0 ? $bytes : 0;
      $growth = $wanted - $Buffers->retained;
      if ($growth <= 0) {
         $ok = $Buffers->reserve($wanted);
         if ($Buffers !== $this->HPACKBuffers && $Buffers !== $this->Buffers) {
            $this->weighCache = -1;
         }

         return $ok;
      }

      $retained = $this->weigh();
      $limit = TCP_Server_CLI::$maxPendingBytes;
      $limit = $limit > 0 ? $limit : 0;
      if ($retained > $limit || $growth > $limit - $retained) {
         return false;
      }

      $ok = $Buffers->reserve($wanted);
      if ($Buffers !== $this->HPACKBuffers && $Buffers !== $this->Buffers) {
         $this->weighCache = -1;
      }

      return $ok;
   }

   /** Adjust cached stream-retained sum after removing one stream from `$this->RawStreams`. */
   private function drop (int $released): void
   {
      if (self::$bound === false) {
         self::bind();
      }
      $cache = $this->weighCache;
      $prevCount = count($this->RawStreams) + 1;
      if (
         $cache >= 0
         && ($cache >> 48) === self::$buffersEpoch
         && (($cache >> 32) & 0xFFFF) === $prevCount
      ) {
         $sum = $cache & 0xFFFF_FFFF;
         if ($released >= 0 && $released <= $sum) {
            $this->weighCache = (($cache & ~0xFFFF_FFFF) - (1 << 32)) | ($sum - $released);

            return;
         }
      }

      $this->weighCache = -1;
   }

   /**
    * Price a decoded list plus persistent string/map/raw container overhead.
    *
    * @param int $list The list's octets, Σ(name + value + 32) — `HPACK::$total`.
    * @param int $count Its field count.
    */
   protected function price (int $list, int $count): null|int
   {
      if ($list > intdiv(PHP_INT_MAX, self::HEAD_LIST_FACTOR)) {
         return null;
      }
      $semantic = $list * self::HEAD_LIST_FACTOR;
      if (
         $count > intdiv(
            PHP_INT_MAX - self::HEAD_BASE_BYTES,
            self::HEAD_FIELD_BYTES
         )
      ) {
         return null;
      }
      $containers = self::HEAD_BASE_BYTES
         + $count * self::HEAD_FIELD_BYTES;
      if ($semantic > PHP_INT_MAX - $containers) {
         return null;
      }

      return $semantic + $containers;
   }

   protected function count (Packages $Package): null|States
   {
      /** @var TCP_Packages $Package */
      $now = time();
      if ($now - $this->since > 10) {
         $this->since = $now;
         $this->churn = 0;
      }

      // ?:
      if (++$this->churn > static::$resets) {
         return $this->fail($Package, Errors::EnhanceYourCalm, 'stream churn');
      }

      // :
      return null;
   }

   /**
    * Measure protocol-internal receive bytes retained across callbacks, at
    * the allocator footprint of each held string (`Buffers::weigh()`).
    */
   protected function measure (): int
   {
      return Buffers::weigh(strlen($this->buffer))
         + Buffers::weigh(strlen($this->fragments));
   }

   /** Reserve an absolute receive-carry footprint against both TCP ceilings. */
   protected function reserve (int $bytes): bool
   {
      return $this->permit($this->Buffers, $bytes);
   }

   /**
    * Connection error: emit pending frames + GOAWAY, close the transport.
    */
   protected function fail (Packages $Package, Errors $error, string $debug = ''): States
   {
      /** @var TCP_Packages $Package */
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      $alreadyRejected = $Package->rejected
         || $Connection->status > self::STATUS_ESTABLISHED
         || $Package->lingering > 0;
      if ($this->timer > 0 && isset(TCP_Server_CLI::$Event)) {
         TCP_Server_CLI::$Event->cancel($this->timer);
      }
      $this->timer = 0;
      $this->timerDeadline = 0;
      $this->Timer = null;
      $this->handshakeDeadline = 0;
      $this->idleDeadline = 0;
      $this->connectedAt = 0;
      $this->abortedAt = 0;
      $this->incompleteSince = 0;
      $this->incompleteAborts = 0;
      $this->uncompletedAborts = 0;
      $this->uploadProgressed = false;
      $this->stalledSince = 0;
      $this->stalledProgressed = false;
      $this->windowProgressed = false;
      $this->stalledAborted = false;
      $this->reclaimIdle = false;
      $this->dispatched = false;
      $this->parkedResponse = false;
      $this->incompleteCount = 0;
      $this->pipelining = false;
      $this->checkedAuthority = '';
      $this->dataProgress = 0;
      $this->drainProgress = 0;
      $this->outputDeadlines = [];
      $this->backlogOffsets = [];
      $this->streamDrainProgress = [];
      $this->streamSent = [];
      $this->controlWrote = false;
      $this->guardDeferred = false;
      $this->guardExpired = false;
      $this->queuedDispatches = 0;
      $this->budgetWindow = 0;
      $this->budgetRefusals = 0;
      $this->refusals = 0;
      $this->counters &= self::FLAG_EXACT;
      $this->syncStream = 0;
      $this->syncMeta = null;
      $this->syncHeads = [];
      $this->counters &= ~self::FLAG_SYNC_HEADS;
      $this->memoBlock = '';
      $this->memo = null;
      $this->Outbound = null;
      if ($this->reclaimable && $this->Package !== null) {
         $this->unmark($this->Package);
      }

      $goaway = Frame::pack(
         self::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, $error->value) . $debug
      );

      // @ Snapshot & clear stream map BEFORE closing streams so re-entrant
      //   SSE/Ownership teardown callbacks cannot steal `$outbox` or re-arm
      //   timers/reclaimability ahead of GOAWAY.
      $Streams = $this->RawStreams;
      $this->closing = true;
      $this->buffer = '';
      $this->expected = 0;
      $this->fragments = '';
      $this->ending = false;
      $this->trailing = false;
      $this->circular = false;
      $this->HPACK = new HPACK($this->Local->table);
      $this->HPACKBuffers->release();
      $this->Buffers->release();
      $raw = "{$this->outbox}{$goaway}";
      $this->outbox = '';
      $this->RawStreams = [];
      $this->opened = 0;
      if (self::$deferredTotal > 0 && self::$Deferred !== null && isSet(self::$Deferred[$this])) {
         $held = self::$Deferred[$this];
         unset(self::$Deferred[$this]);
         self::$deferredTotal = self::$deferredTotal > $held ? self::$deferredTotal - $held : 0;
      }
      $this->weighCache = -1;
      $this->Bodies->clear();
      foreach ($Streams as $Stream) {
         $Stream->close();
      }

      // @ reject() writes the raw bytes, closes the socket and flags the
      //   Package as rejected for the read loop (skip if already rejected/lingering,
      //   re-checking after `$Stream->close()` callbacks).
      if ($alreadyRejected === false && self::check($Package)) {
         $Package->reject($raw);
      }

      // :
      return States::Rejected;
   }

   /**
    * Push pending control frames through the backpressure-aware writer.
    */
   protected function flush (Packages $Package): bool
   {
      /** @var TCP_Packages $Package */
      // ?
      if ($this->outbox === '') {
         return true;
      }
      if (self::check($Package) === false) {
         $this->outbox = '';
         return false;
      }

      $raw = $this->outbox;
      $this->outbox = '';
      if (($this->counters & self::FLAG_PUMPING) === 0 && $this->hold() === false) {
         $this->controlWrote = true;
      }
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      return $Package->writing($Connection->Socket, null, $raw);
   }

   /**
    * Bind this decoder immediately upon TLS-ALPN `h2` negotiation (before any
    * HTTP/2 preface bytes arrive) so silent peers hit the 5 s handshake
    * deadline and Tier 2(d) capacity reclamation (H-HSC-18).
    */
   private function attach (TCP_Packages $Package): void // @phpstan-ignore method.unused (invoked via Closure::bind from HTTP_Server_CLI)
   {
      if (self::$bound === false) {
         self::bind();
      }
      $this->Package = $Package;
      if ($this->connectedAt === 0) {
         $this->connectedAt = time();
      }
      if ($this->settled === false && $this->handshakeDeadline === 0) {
         $this->handshakeDeadline = self::span(self::HANDSHAKE_TIMEOUT);
         $this->mark($Package, $this->connectedAt);
         $this->watch();
      }
   }

   /** Compute an overflow-safe monotonic nanosecond deadline `$seconds` ahead. */
   private static function span (int $seconds): int
   {
      $now = (int) hrtime(true);
      $seconds = max(1, $seconds);
      $remaining = PHP_INT_MAX - $now;
      $delta = $seconds > intdiv($remaining, self::NANOSECOND)
         ? $remaining
         : $seconds * self::NANOSECOND;

      return $now + $delta;
   }

   /** Rate-limit post-settle non-ACK PING / SETTINGS floods (H-HSC-18). */
   private function pace (TCP_Packages $Package): null|States
   {
      $now = time();
      $window = $this->controlFrame >> 16;
      if ($window === 0 || ($now - $window) >= self::CONTROL_WINDOW) {
         $this->controlFrame = ($now << 16) | 1;

         return null;
      }

      $count = ($this->controlFrame & 0xFFFF) + 1;
      $this->controlFrame = ($window << 16) | ($count & 0xFFFF);
      if ($count > self::MAX_CONTROL) {
         return $this->fail($Package, Errors::EnhanceYourCalm, 'control frame flood');
      }

      return null;
   }

   /** Anchor a non-refreshing idle deadline before flushing zero-stream control writes. */
   private function guard (TCP_Packages $Package): null|States
   {
      if (TCP_Server_CLI::$connectionIdleTimeout <= 0) {
         return null;
      }
      if (self::$bound === false) {
         self::bind();
      }

      $waiting = self::wait($Package);
      $wasExpired = $this->guardExpired;
      if ($waiting === false) {
         $this->guardDeferred = false;
         $this->guardExpired = false;
      }

      if ($this->idleDeadline !== 0) {
         if ((int) hrtime(true) >= $this->idleDeadline) {
            if ($waiting) {
               $this->guardDeferred = true;
               $this->guardExpired = true;
               $this->parkedResponse = false;
               $this->idleDeadline = 0;

               return null;
            }
            if (
               Ownership::check(
                  (self::$rebound === false && $Package instanceof Connection)
                     ? $Package
                     : $Package->Connection
               ) === false
            ) {
               return $this->fail($Package, Errors::None, 'idle timeout');
            }
            $this->idleDeadline = 0;

            return null;
         }
         if ($waiting) {
            $this->guardDeferred = true;

            return null;
         }
         $this->watch();

         return null;
      }

      if ($this->stalledSince > 0) {
         $anchorSec = (
            $this->opened > 0
            && $this->stalledAborted === false
            && $this->dispatched
            && $this->incompleteAborts === 0
            && $wasExpired === false
         )
            ? $this->stalledSince
            : ($this->streamAtSec > 0 ? min($this->streamAtSec, $this->stalledSince) : $this->stalledSince);
         if ($this->incompleteSince > 0 && $this->incompleteSince < $anchorSec) {
            $anchorSec = $this->incompleteSince;
         }
      }
      else if ($this->opened > 0 && $this->incompleteSince > 0) {
         $anchorSec = $this->incompleteSince;
         if ($wasExpired || ($this->incompleteAborts >= ($this->dispatched ? 2 : 1) && $this->sibling() === false)) {
            $histAnchor = $this->streamAtSec > 0
               ? $this->streamAtSec
               : ($this->connectedAt > 0 ? $this->connectedAt : $anchorSec);
            if ($histAnchor < $anchorSec) {
               $anchorSec = $histAnchor;
            }
         }
      }
      else if ($this->streamAtSec > 0) {
         $anchorSec = $this->streamAtSec;
      }
      else if ($this->connectedAt > 0) {
         $anchorSec = $this->connectedAt;
      }
      else {
         $anchorSec = $this->anchor($Package);
      }

      $elapsed = max(0, time() - $anchorSec);
      $remaining = TCP_Server_CLI::$connectionIdleTimeout - $elapsed;
      if ($waiting) {
         $this->guardDeferred = true;
         if ($remaining <= 0 && ($this->opened > 0 || $this->parkedResponse === false)) {
            $this->guardExpired = true;
         }

         return null;
      }
      if ($remaining <= 0) {
         if (
            Ownership::check(
               (self::$rebound === false && $Package instanceof Connection)
                  ? $Package
                  : $Package->Connection
            ) === false
         ) {
            return $this->fail($Package, Errors::None, 'idle timeout');
         }

         return null;
      }

      $this->idleDeadline = self::span($remaining);
      $this->watch();

      return null;
   }

   /** Resolve the wall-second of the last real stream / write activity. */
   private function anchor (TCP_Packages $Package): int
   {
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      self::$ReadActivity ??= Closure::bind(
         static function (Connection $Connection): int {
            if (isSet($Connection->expiredWrites) && $Connection->expiredWrites !== $Connection->writes) {
               return time();
            }

            return $Connection->used;
         },
         null,
         Connection::class
      );
      $used = (self::$ReadActivity)($Connection);

      return max($this->streamAtSec, $used);
   }

   /**
    * Whether any open stream is actively executing, sustained (SSE), or
    * draining an unblocked response (`window > 0`). Incomplete request bodies
    * and flow-control-stalled responses (`window <= 0`) return `false` so
    * capacity reclamation can evict them after `RECLAIM_MIN_AGE` (H-HSC-20, H-HSC-24).
    */
   private function hold (): bool
   {
      if ($this->syncStream !== 0) {
         return true;
      }
      foreach ($this->RawStreams as $Stream) {
         if ($Stream->sustained) {
            return true;
         }
         if ($Stream->ended || $Stream->Reader !== null) {
            if ($Stream->responded === false) {
               return true;
            }
            if ($Stream->backlog !== '') {
               if ($this->window > 0 && $Stream->window > 0) {
                  return true;
               }
               continue;
            }
            if ($Stream->chunk < count($Stream->chunks)) {
               $segment = $Stream->chunks[$Stream->chunk] ?? null;
               if (
                  is_array($segment)
                  && is_string($segment['file'] ?? null)
                  && is_int($segment['length'] ?? null)
               ) {
                  $position = is_int($segment['position'] ?? null) ? $segment['position'] : 0;
                  $remaining = $segment['length'] - $position;
                  $minimum = $segment['length'] > self::FILE_QUANTUM
                     ? min(self::FILE_QUANTUM, $remaining)
                     : 1;
                  if ($remaining <= 0 || ($this->window >= $minimum && $Stream->window >= $minimum)) {
                     return true;
                  }
                  continue;
               }
               if ($this->window > 0 && $Stream->window > 0) {
                  return true;
               }
            }
         }
      }

      return false;
   }

   /**
    * Whether this settled connection has no active executing, sustained (SSE),
    * or unblocked-draining stream and therefore remains subject to the
    * non-refreshing `connectionIdleTimeout` deadline (`guard()` / `expire()`).
    */
   private function lapse (): bool
   {
      return $this->opened === 0
         || (
            $this->hold() === false
            && ($this->stalledSince > 0 || $this->incompleteSince > 0)
         );
   }

   /**
    * Synchronize output-stall watchdog timers and capacity reclaimability
    * after a stream closes or parks on flow control (H-HSC-18, H-HSC-20, H-HSC-24):
    * - zero open streams + real completion (clean or >= 16 KiB DATA progress) →
    *   Tier 3 idle keep-alive (`idle: true`) with fresh grace;
    * - zero open streams + aborted/stalled/cooldown (or 0-DATA `HEAD` while
    *   flow-stalled or in abort cooldown) → Tier 2(d) / historical anchor +
    *   `guard()` enforcement;
    * - open streams without `hold()` (incomplete request bodies or flow-stalled
    *   responses) → Tier 2(d) reclaimable + `guard()` on stalled-abort cycling.
    */
   private function park (
      bool $completed = false,
      int $bytes = 0,
      bool $aborted = false,
      bool $cancel = false,
      bool $incomplete = false,
      int $aborts = 1,
      int $drained = 0
   ): void
   {
      $this->counters &= ~self::FLAG_HAS_MORE;
      $pipelining = $this->pipelining;
      $this->pipelining = false;

      $Package = $this->Package;
      if ($Package === null || self::check($Package) === false) {
         $this->counters &= ~self::FLAG_DRAIN_FAILED;
         return;
      }
      if ($Package->closeAfterWrite) {
         $pipelining = false;
      }

      // ? Clean synchronous stream-completion fast path (H2 hot path):
      //   when no stream remains open and no stall/abort/deadline/window anomaly
      //   is active, update progress in O(1) without the 5 cleanup loops, and
      //   defer `mark()` until the final frame of a pipelined read.
      if (
         $completed
         && $aborted === false
         && $this->opened === 0
         && ($this->expected | $this->stalledSince | $this->incompleteSince | $this->incompleteAborts | $this->abortedAt | $this->uncompletedAborts | $this->idleDeadline) === 0
         && ($this->counters & (self::FLAG_WATCH_DIRTY | self::FLAG_DRAIN_FAILED)) === 0
         && $this->stalledAborted === false
         && $this->stalledProgressed === false
         && $this->guardExpired === false
         && $this->guardDeferred === false
         && $this->outputDeadlines === []
         && $this->backlogOffsets === []
         && $this->streamDrainProgress === []
         && $this->streamSent === []
         && $this->window >= 16_384
         && $this->Remote->window >= 16_384
         && $Package->closeAfterWrite === false
      ) {
         if ($bytes > 0) {
            $this->drainProgress += $bytes;
            if ($this->drainProgress >= 16_384) {
               $this->drainProgress = 0;
            }
         }
         $this->dispatched = true;
         $this->uploadProgressed = false;
         $this->controlWrote = false;
         $this->parkedResponse = true;
         $this->windowProgressed = false;
         $now = time();
         $this->streamAtSec = $now;
         if ($pipelining === false) {
            $this->mark($Package, $now, idle: true, now: $now);
         }

         return;
      }

      if (($this->counters & self::FLAG_DRAIN_FAILED) !== 0) {
         $completed = false;
         $aborted = true;
         $cancel = false;
         $this->controlWrote = true;
         $this->counters &= ~self::FLAG_DRAIN_FAILED;
      }

      $hasParked = false;
      $hasIncomplete = $this->incompleteCount > 0;
      $deadlinesChanged = false;
      if ($this->outputDeadlines !== []) {
         foreach ($this->outputDeadlines as $id => $_) {
            if (isSet($this->RawStreams[$id]) === false) {
               unset($this->outputDeadlines[$id]);
               $deadlinesChanged = true;
            }
         }
      }
      if ($this->backlogOffsets !== []) {
         foreach ($this->backlogOffsets as $id => $_) {
            if (isSet($this->RawStreams[$id]) === false) {
               unset($this->backlogOffsets[$id]);
            }
         }
      }
      if ($this->streamDrainProgress !== []) {
         foreach ($this->streamDrainProgress as $id => $_) {
            if (isSet($this->RawStreams[$id]) === false) {
               unset($this->streamDrainProgress[$id]);
            }
         }
      }
      $drainedOnCompleted = 0;
      if ($this->streamSent !== []) {
         foreach ($this->streamSent as $id => $sent) {
            if (isSet($this->RawStreams[$id]) === false) {
               if ($completed) {
                  $drainedOnCompleted += $sent;
               }
               unset($this->streamSent[$id]);
            }
         }
      }
      if ($this->RawStreams !== []) {
         foreach ($this->RawStreams as $id => $Stream) {
            if (
               $Stream->sustained === false
               && ($Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks))
            ) {
               $hasParked = true;
               if (isSet($this->outputDeadlines[$id]) === false) {
                  $this->outputDeadlines[$id] = self::span(max(1, TCP_Server_CLI::$maxWriteWallTime + 1));
                  $deadlinesChanged = true;
               }
            }
         }
      }

      $now = time();
      if ($bytes > 0) {
         $this->drainProgress += $bytes;
      }
      $completedBytes = $bytes + $drained + $drainedOnCompleted;
      $peerStarved = $this->Remote->window < 16_384;
      $starved = $peerStarved || $this->window < 16_384;
      $earnedProgress = $this->drainProgress >= 16_384
         || ($completed && $hasParked === false && $starved === false && $completedBytes >= 16_384);
      if ($earnedProgress) {
         $this->drainProgress = 0;
         $this->dispatched = true;
         $this->streamAtSec = $now;
         $this->abortedAt = 0;
         $this->uncompletedAborts = 0;
         $this->stalledAborted = false;
         $this->stalledProgressed = true;
         $this->uploadProgressed = false;
         $this->idleDeadline = 0;
         $this->guardDeferred = false;
         $this->guardExpired = false;
         if ($this->stalledSince > 0) {
            $this->stalledSince = $hasParked ? $now : 0;
         }
         if ($hasIncomplete === false) {
            $this->incompleteSince = 0;
            $this->incompleteAborts = 0;
            $this->Bodies->latch(0);
         }
      }

      $abortCooldown = $this->abortedAt > 0 && ($now - $this->abortedAt) < 10;

      $stalledRecovered = $completed && $this->stalledSince > 0 && $this->stalledProgressed && $hasParked === false;
      if ($stalledRecovered) {
         // @ Real >= 16 KiB DATA drained before this completion and no parked
         //   stream remains: lift prior stall state even if a sibling file
         //   segment errored in the same `pump()` pass.
         $this->stalledSince = 0;
         $this->stalledProgressed = false;
         $this->stalledAborted = false;
      }

      $uploadCancelSpared = false;
      if ($aborted && $completed === false) {
         // @ Windowless consecutive zero-completion abort cap:
         //   counts every abort across `$hold()` oscillations (frame-order swap
         //   `RST_STREAM` before next `HEADERS`, non-overlapping zero-window
         //   `SSE::abort()`, or batch `expire()`). Peer-configured tiny initial
         //   windows (`Remote->window < 16_384`) trip at 2; connection-window
         //   starvation (`window < 16_384`) trips past `min(8, $resets)` so a
         //   standard 65,535-window client suffering transient 1-RTT refusals
         //   during an active download is spared; open-window dispatched
         //   non-held refusals (`7.6` 129-stream burst) keep `max(256, $streams * 2)`.
         $this->uncompletedAborts += max(1, $aborts);
         $lowCap = min(8, max(1, static::$resets));
         $abortCap = $this->dispatched ? static::$resets : $lowCap;
         if (
            ($cancel === false && $peerStarved && $this->uncompletedAborts >= 2)
            || ($cancel === false && $starved && $this->uncompletedAborts > $lowCap)
            || (($this->hold() || $cancel || $this->dispatched === false) && $this->uncompletedAborts > $abortCap)
            || $this->uncompletedAborts > max(256, static::$streams * 2)
         ) {
            $this->fail($Package, Errors::EnhanceYourCalm, 'consecutive stream aborts without completion');
            return;
         }
         if (
            $cancel === false
            && ($peerStarved || ($starved && $this->uncompletedAborts >= 2))
         ) {
            $this->abortedAt = $now;
         }
         // @ Centralize post-`END_STREAM` stream-abort accounting: undispatched
         //   threshold is already `1`, while dispatched connections spare one
         //   isolated capacity refusal / sibling cancel and latch on the second.
         if ($cancel === false) {
            $this->incompleteAborts++;
            $this->latch();
         }
         else if (
            $incomplete === false
            && $this->stalledSince === 0
            && ($hasIncomplete || $this->incompleteSince > 0 || $this->dispatched === false)
         ) {
            $this->incompleteAborts++;
            $this->latch();
         }
      }
      if ($aborted && $this->stalledSince > 0) {
         // ? Only a single isolated peer `RST_STREAM` (`$cancel`) of a download
         //   that already drained >= 16 KiB on a non-zero peer window recovers
         //   without arming `$stalledAborted` (consuming `$stalledProgressed`
         //   once so a second cancel cannot reuse it); zero-window, zero-progress,
         //   repeated, or server-forced aborts arm `$stalledAborted` immediately.
         if (
            $cancel
            && $this->stalledProgressed
            && $this->churn < 2
            && $this->Remote->window > 0
         ) {
            $this->stalledProgressed = false;
            if ($hasParked === false) {
               $this->stalledSince = 0;
               $this->stalledAborted = false;
            }
         }
         else {
            $this->stalledAborted = true;
            $this->stalledProgressed = false;
            $this->uploadProgressed = false;
            if ($this->streamAtSec > 0 && $this->stalledSince > $this->streamAtSec) {
               $this->idleDeadline = 0;
            }
         }
      }
      else if ($aborted) {
         $this->windowProgressed = false;
         if (
            $cancel
            && $incomplete
            && $this->uploadProgressed
            && $this->dispatched
            && $this->churn < 2
            && $this->incompleteAborts === 1
         ) {
            $this->uploadProgressed = false;
            $uploadCancelSpared = true;
            if ($hasIncomplete === false) {
               $remaining = TCP_Server_CLI::$connectionIdleTimeout > 0
                  ? TCP_Server_CLI::$connectionIdleTimeout - max(0, $now - ($this->incompleteSince > 0 ? $this->incompleteSince : $now))
                  : 0;
               $this->incompleteSince = 0;
               if ($remaining > 0) {
                  $this->idleDeadline = self::span($remaining);
                  $deadlinesChanged = true;
               }
               else if (TCP_Server_CLI::$connectionIdleTimeout > 0) {
                  $this->idleDeadline = 0;
                  $uploadCancelSpared = false;
               }
            }
         }
         else {
            if ($incomplete || $hasIncomplete === false) {
               $this->uploadProgressed = false;
            }
            if ($cancel === false && $this->dispatched === false) {
               $this->controlWrote = true;
            }
         }
      }

      $zeroData = $completedBytes === 0 && $stalledRecovered === false;
      $incompleteLatched = $this->incompleteAborts >= ($this->dispatched ? 2 : 1);
      $idleAnchor = $this->streamAtSec > 0
         ? $this->streamAtSec
         : ($this->connectedAt > 0 ? $this->connectedAt : $now);
      $idleExpired = $this->guardExpired
         && TCP_Server_CLI::$connectionIdleTimeout > 0
         && ($now - $idleAnchor) >= TCP_Server_CLI::$connectionIdleTimeout;
      $cleanCompletion = $completed
         && $earnedProgress === false
         && $abortCooldown === false
         && $this->stalledAborted === false
         && ($this->stalledSince === 0 || ($hasParked === false && $completedBytes > 0))
         && ! ($zeroData && ($starved || $this->uncompletedAborts > 0 || $incompleteLatched || $idleExpired))
         && ! ($starved && $this->uncompletedAborts > 0);
      if ($cleanCompletion) {
         // ? Clean completions (or draining the sole parked stream cleanly with
         //   no prior stall abort, no abort-churn cooldown, and no zero-DATA
         //   reset under starved/aborted state) clear stall/idle state.
         $this->dispatched = true;
         $this->streamAtSec = $now;
         $this->abortedAt = 0;
         $this->uncompletedAborts = 0;
         $this->uploadProgressed = false;
         $this->idleDeadline = 0;
         $this->guardDeferred = false;
         $this->guardExpired = false;
         if ($hasParked === false) {
            $this->stalledSince = 0;
         }
         if ($hasIncomplete === false) {
            $this->incompleteSince = 0;
            $this->incompleteAborts = 0;
            $this->Bodies->latch(0);
         }
      }

      if ($hasParked === false && $this->stalledSince === 0) {
         if ($this->stalledProgressed) {
            $this->windowProgressed = $this->window > 0 && $this->window < 16_384;
            $this->stalledProgressed = false;
         }
         else if ($this->window <= 0 || $this->window >= 16_384) {
            $this->windowProgressed = false;
         }
      }

      if ($deadlinesChanged || $hasParked || ($this->counters & self::FLAG_WATCH_DIRTY) !== 0) {
         $this->watch();
      }

      if ($this->opened === 0) {
         if ($this->stalledSince > 0) {
            // @ Flow-stalled without >= 16 KiB recovery (`RST_STREAM + GET/HEAD`
            //   cycling): stay Tier 2(d) at `$stalledSince` and enforce `guard()`.
            $this->controlWrote = true;
            $this->mark($Package, $this->stalledSince, idle: false);
            if ($this->settled) {
               if ($this->streamAtSec > 0 && $this->stalledSince > $this->streamAtSec) {
                  $this->idleDeadline = 0;
               }
               if ($this->guard($Package) !== null) {
                  return;
               }
            }
         }
         else if ($completed && ($earnedProgress || $cleanCompletion)) {
            $this->parkedResponse = $this->expected === 0;
            $this->controlWrote = false;
            $this->mark($Package, $this->streamAtSec, idle: $this->expected === 0);
         }
         else if ($completed) {
            // @ 0-DATA / small completion during abort-churn cooldown or under
            //   starved/aborted state (`OPTIONS *` / `HEAD` / empty `SSE::close()`):
            //   preserve historical anchor instead of refreshing `readAt` to `$now`.
            $anchor = $this->incompleteSince > 0
               ? $this->incompleteSince
               : ($this->streamAtSec > 0 ? $this->streamAtSec : ($this->connectedAt > 0 ? $this->connectedAt : $now));
            if ($this->streamAtSec > 0 && $this->streamAtSec < $anchor) {
               $anchor = $this->streamAtSec;
            }
            $this->mark(
               $Package,
               $anchor,
               idle: $this->dispatched
                  && $this->expected === 0
                  && $starved === false
                  && $incompleteLatched === false
                  && $abortCooldown === false
                  && $this->uncompletedAborts === 0
                  && $this->guardExpired === false
            );
            if (
               $this->settled
               && (
                  $this->controlWrote
                  || $this->idleDeadline > 0
                  || $incompleteLatched
                  || $starved
                  || $this->uncompletedAborts > 0
                  || $this->guardDeferred
               )
            ) {
               if ($this->guard($Package) !== null) {
                  return;
               }
            }
         }
         else {
            if ($this->dispatched) {
               $anchor = $this->streamAtSec > 0 ? $this->streamAtSec : $this->anchor($Package);
               $this->mark(
                  $Package,
                  $anchor,
                  idle: $this->expected === 0
                     && $peerStarved === false
                     && ($cancel || $starved === false)
                     && $incompleteLatched === false
                     && $abortCooldown === false
                     && $this->uncompletedAborts < 2
                     && $this->guardExpired === false
               );
            }
            else {
               $anchor = $this->connectedAt > 0 ? $this->connectedAt : $now;
               $this->mark($Package, $anchor, idle: false);
            }
            if (
               $uploadCancelSpared === false
               && $this->settled
               && ($this->controlWrote || $aborted || $this->idleDeadline > 0)
            ) {
               if ($aborted && $this->idleDeadline > 0 && TCP_Server_CLI::$connectionIdleTimeout > 0) {
                  $histAnchor = $this->streamAtSec > 0
                     ? $this->streamAtSec
                     : ($this->connectedAt > 0 ? $this->connectedAt : $now);
                  $histRemaining = TCP_Server_CLI::$connectionIdleTimeout - max(0, $now - $histAnchor);
                  if ($histRemaining <= 0) {
                     $this->idleDeadline = 0;
                  }
                  else {
                     $snapped = self::span($histRemaining);
                     if ($snapped < $this->idleDeadline) {
                        $this->idleDeadline = $snapped;
                     }
                  }
               }
               else if ($this->streamAtSec > 0 && $this->incompleteSince > $this->streamAtSec) {
                  $this->idleDeadline = 0;
               }
               if ($this->guard($Package) !== null) {
                  return;
               }
            }
         }

         return;
      }

      if ($this->hold() === false) {
         if ($hasParked && $this->stalledSince === 0) {
            $this->stalledSince = $this->guardExpired ? $idleAnchor : $now;
            if ($this->window <= 0 && $this->windowProgressed) {
               $this->stalledProgressed = true;
            }
            $this->windowProgressed = false;
         }
         if ($hasParked && $hasIncomplete && $this->incompleteSince > 0) {
            $anchor = min($this->stalledSince, $this->incompleteSince);
         }
         else if ($hasParked) {
            $anchor = $this->stalledSince;
         }
         else {
            if ($this->incompleteSince === 0) {
               $this->incompleteSince = $this->guardExpired ? $idleAnchor : $now;
            }
            $anchor = $this->stalledSince > 0
               ? min($this->incompleteSince, $this->stalledSince)
               : $this->incompleteSince;
         }
         $clamped = false;
         $hasSibling = $incompleteLatched && $this->sibling();
         if (($incompleteLatched && $hasSibling === false) || $this->guardExpired || ($hasParked && $this->incompleteAborts > 0)) {
            $histAnchor = $this->streamAtSec > 0
               ? $this->streamAtSec
               : ($this->connectedAt > 0 ? $this->connectedAt : $anchor);
            if ($histAnchor < $anchor) {
               $anchor = $histAnchor;
               $clamped = true;
            }
         }
         if ($this->reclaimable === false || $this->reclaimIdle || $clamped) {
            $this->mark($Package, $anchor, idle: false);
         }
         if ($this->settled && ($this->stalledSince > 0 || $this->incompleteSince > 0)) {
            if (
               $aborted
               && $incompleteLatched
               && $hasSibling === false
               && $this->idleDeadline > 0
               && TCP_Server_CLI::$connectionIdleTimeout > 0
            ) {
               $histAnchor = $this->streamAtSec > 0
                  ? $this->streamAtSec
                  : ($this->connectedAt > 0 ? $this->connectedAt : $now);
               $histRemaining = TCP_Server_CLI::$connectionIdleTimeout - max(0, $now - $histAnchor);
               if ($histRemaining <= 0) {
                  $this->idleDeadline = 0;
               }
               else {
                  $snapped = self::span($histRemaining);
                  if ($snapped < $this->idleDeadline) {
                     $this->idleDeadline = $snapped;
                  }
               }
            }
            if ($this->guard($Package) !== null) {
               return;
            }
         }
      }
      else if ($this->reclaimable) {
         $this->unmark($Package);
      }
   }

   /**
    * Record the stream-ID high-water mark once when `$incompleteAborts` first
    * latches on a dispatched connection (DEC-16), snapshotting currently open
    * streams that already transferred >= 4 KiB. Streams opened at or before
    * `$latchedPeak` in that snapshot keep their lease while they keep sending
    * >= 4 KiB per interval; 0-byte, failed, and post-latch streams remain
    * blocked (H-HSC-20 / R13-H1).
    */
   private function latch (): void
   {
      if ($this->dispatched && $this->Bodies->latchedPeak === 0 && $this->incompleteAborts >= 2) {
         $eligible = [];
         foreach ($this->RawStreams as $id => $Stream) {
            if ($Stream->ended) {
               continue;
            }
            $received = $Stream->Reader !== null
               ? ($Stream->Reader->Failure === null && $Stream->Reader->closed === false ? $Stream->Reader->received : 0)
               : ($Stream->Downloading !== null ? $Stream->received : strlen($Stream->body));
            if ($received >= 4_096) {
               $eligible[$id] = true;
            }
         }
         $this->Bodies->latch($this->peak, $eligible);
      }
   }

   /**
    * Whether any pre-latch incomplete upload stream that already transferred
    * >= 4 KiB is still open on this dispatched connection (DEC-16).
    */
   private function sibling (): bool
   {
      $peak = $this->Bodies->latchedPeak;
      if ($this->dispatched === false || $peak === 0 || $this->incompleteCount === 0) {
         return false;
      }

      foreach ($this->RawStreams as $id => $Stream) {
         if (
            $Stream->ended === false
            && $id <= $peak
            && ($Stream->Reader === null || ($Stream->Reader->Failure === null && $Stream->Reader->closed === false))
            && $this->Bodies->check($id)
         ) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Rate-limit repeated `Encoder_HTTP2::frame()` and `SSE::write()` response-budget
    * refusals per 10 s window so a zero-window peer cannot force unbounded
    * server-assisted `HEADERS + RST_STREAM` handler churn (H-HSC-31).
    *
    * @return bool `true` when the connection stays open, `false` when already
    *         rejected/lingering or terminated with `GOAWAY(ENHANCE_YOUR_CALM)`.
    */
   private function curb (): bool // @phpstan-ignore method.unused (invoked via Closure::bind from Encoder_HTTP2 and SSE)
   {
      $Package = $this->Package;
      if ($Package === null || self::check($Package) === false) {
         return false;
      }

      $now = time();
      if ($this->budgetWindow === 0 || ($now - $this->budgetWindow) >= self::CONTROL_WINDOW) {
         $this->budgetWindow = $now;
         $this->budgetRefusals = 1;
      }
      else if (++$this->budgetRefusals > max(256, static::$streams * 2)) {
         $this->fail($Package, Errors::EnhanceYourCalm, 'response budget refusal flood');

         return false;
      }

      if ($this->hold() === false) {
         $this->controlWrote = true;
         if ($this->settled && $this->lapse() && $this->guard($Package) !== null) {
            return false;
         }
      }

      return true;
   }

   /** Whether the transport Package is still open, unrejected, and not lingering. */
   private static function check (TCP_Packages $Package): bool
   {
      if (self::$bound === false) {
         self::bind();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;

      return $Package->rejected === false
         && $Connection->status <= self::STATUS_ESTABLISHED
         && $Package->lingering === 0;
   }

   /** Whether the transport writer is currently backpressured on queued output. */
   private static function wait (TCP_Packages $Package): bool
   {
      if (self::$bound === false) {
         self::bind();
      }

      return $Package->pendingBuffer !== ''
         || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
         || $Package->writeRegistered;
   }

   /**
    * Flush any pending RFC 7541 §4.2 / §6.3 Dynamic Table Size Update prefix
    * ahead of a context-free outbound header block (`deny()`, `expire()`,
    * `drain()` trailers, `103` hints, `SSE`, `Writer`).
    *
    * @internal
    */
   public function prepend (): string
   {
      if ($this->Outbound !== null) {
         return $this->Outbound->flush();
      }
      if (($this->refusals & self::FLAG_TABLE_PENDING) === 0) {
         return '';
      }

      $min = ($this->refusals >> self::TABLE_MIN_SHIFT) & self::TABLE_MIN_MASK;
      $target = $this->Remote->table > Table::MAX_SIZE ? Table::MAX_SIZE : $this->Remote->table;
      $wasZero = ($this->refusals & self::FLAG_TABLE_ZERO) !== 0;
      $this->refusals &= ~(self::FLAG_TABLE_PENDING | (self::TABLE_MIN_MASK << self::TABLE_MIN_SHIFT));

      if ($target === 0) {
         $this->refusals = ($this->refusals & ~self::FLAG_TABLE_CAPPED) | self::FLAG_TABLE_ZERO;

         return "\x20";
      }

      $effectiveMin = ($wasZero && $min === 0) ? $target : $min;
      if ($target === Table::MAX_SIZE) {
         $this->refusals = ($this->refusals & ~self::FLAG_TABLE_ZERO) | self::FLAG_TABLE_CAPPED;

         return Table::announce($effectiveMin, $target);
      }

      $this->refusals &= ~(self::FLAG_TABLE_ZERO | self::FLAG_TABLE_CAPPED);
      $Out = new Table($target, pending: $effectiveMin);
      $this->Outbound = $Out;

      return $Out->flush();
   }

   /**
    * Lazily equip `$this->Outbound` on active connections (`0 B` extra when
    * idle, under `SETTINGS_HEADER_TABLE_SIZE=0`, or on 1–3-request short
    * connections and steady `<= 2 req/s` keep-alives whose peer advertises
    * `>= MAX_SIZE`, even under second-boundary pacing jitter; peers advertising
    * `1..MAX_SIZE-1` allocate on the first response so their smaller ceiling is
    * tracked immediately). Returns any pending RFC 7541 §6.3 Dynamic Table Size
    * Update prefix that must be prepended to a context-free block (`''` once
    * `$this->Outbound` is equipped or when no size update is pending).
    *
    * @internal
    */
   public function equip (): string
   {
      if ($this->Outbound !== null) {
         return '';
      }

      $refusals = $this->refusals;
      if (($refusals & self::FLAG_TABLE_PENDING) === 0 && ($refusals & self::FLAG_TABLE_ZERO) !== 0) {
         return '';
      }

      $nowSec = time() & self::RESPONDED_SEC_MASK;
      $responded = ($refusals >> self::RESPONDED_SHIFT) & self::RESPONDED_MASK;
      $prevSec = ($refusals >> self::RESPONDED_SEC_SHIFT) & self::RESPONDED_SEC_MASK;
      $inSec = ($responded > 0 && $prevSec === $nowSec) ? $responded : 0;

      if (($refusals & self::FLAG_TABLE_PENDING) !== 0) {
         $min = ($refusals >> self::TABLE_MIN_SHIFT) & self::TABLE_MIN_MASK;
         $target = $this->Remote->table > Table::MAX_SIZE ? Table::MAX_SIZE : $this->Remote->table;
         $wasZero = ($refusals & self::FLAG_TABLE_ZERO) !== 0;
         $next = $inSec < 3 ? $inSec + 1 : 3;
         $this->refusals = ($refusals & ~(
            self::FLAG_TABLE_PENDING
            | (self::TABLE_MIN_MASK << self::TABLE_MIN_SHIFT)
            | (self::RESPONDED_MASK << self::RESPONDED_SHIFT)
            | (self::RESPONDED_SEC_MASK << self::RESPONDED_SEC_SHIFT)
         )) | ($next << self::RESPONDED_SHIFT) | ($nowSec << self::RESPONDED_SEC_SHIFT);

         if ($target === 0) {
            $this->refusals = ($this->refusals & ~self::FLAG_TABLE_CAPPED) | self::FLAG_TABLE_ZERO;

            return "\x20";
         }

         $effectiveMin = ($wasZero && $min === 0) ? $target : $min;
         if ($inSec < 3 && $target === Table::MAX_SIZE) {
            $this->refusals = ($this->refusals & ~self::FLAG_TABLE_ZERO) | self::FLAG_TABLE_CAPPED;

            return Table::announce($effectiveMin, $target);
         }

         $this->refusals &= ~(self::FLAG_TABLE_ZERO | self::FLAG_TABLE_CAPPED);
         $this->Outbound = new Table($target, pending: $effectiveMin);

         return '';
      }

      // @ Promote on the 4th response within the same wall-clock second so
      //   1–3-request short connections and steady `<= 2 req/s` keep-alives
      //   stay zero-allocation even under second-boundary pacing jitter.
      if ($inSec < 3) {
         $this->refusals = ($refusals & ~(
            (self::RESPONDED_MASK << self::RESPONDED_SHIFT)
            | (self::RESPONDED_SEC_MASK << self::RESPONDED_SEC_SHIFT)
         )) | (($inSec + 1) << self::RESPONDED_SHIFT) | ($nowSec << self::RESPONDED_SEC_SHIFT);

         return '';
      }

      $target = $this->Remote->table > Table::MAX_SIZE ? Table::MAX_SIZE : $this->Remote->table;
      if ($target === 0) {
         $this->refusals = ($this->refusals & ~self::FLAG_TABLE_CAPPED) | self::FLAG_TABLE_ZERO;

         return '';
      }

      $cappedAlready = ($this->refusals & self::FLAG_TABLE_CAPPED) !== 0;
      $this->refusals &= ~self::FLAG_TABLE_CAPPED;
      $this->Outbound = new Table($target, pending: $cappedAlready ? -1 : $target);

      return '';
   }

   /**
    * Apply a peer `SETTINGS_HEADER_TABLE_SIZE` value without allocating
    * `$Outbound` on idle connections.
    */
   private function tune (int $size): void
   {
      if ($this->Outbound !== null) {
         $this->Outbound->resize($size);

         return;
      }

      $capped = $size > Table::MAX_SIZE ? Table::MAX_SIZE : $size;
      if (($this->refusals & self::FLAG_TABLE_PENDING) !== 0) {
         $prevMin = ($this->refusals >> self::TABLE_MIN_SHIFT) & self::TABLE_MIN_MASK;
         if ($capped < $prevMin) {
            $this->refusals = ($this->refusals & ~(self::TABLE_MIN_MASK << self::TABLE_MIN_SHIFT))
               | ($capped << self::TABLE_MIN_SHIFT);
         }

         return;
      }

      if (($this->refusals & self::FLAG_TABLE_ZERO) !== 0) {
         $needsUpdate = $capped !== 0;
      }
      else if (($this->refusals & self::FLAG_TABLE_CAPPED) !== 0) {
         $needsUpdate = $capped !== Table::MAX_SIZE;
      }
      else {
         $needsUpdate = $size < 4096;
      }

      if ($needsUpdate) {
         $this->refusals = ($this->refusals & ~(self::TABLE_MIN_MASK << self::TABLE_MIN_SHIFT))
            | self::FLAG_TABLE_PENDING
            | ($capped << self::TABLE_MIN_SHIFT);
      }
   }

   /**
    * Pack an encoded HPACK trailer block as HEADERS(END_STREAM) plus any
    * CONTINUATION frames sized to the peer frame limit.
    */
   private function trail (int $stream, string $block, int $limit): string
   {
      $prefix = $this->prepend();
      if ($prefix !== '') {
         $block = "{$prefix}{$block}";
      }
      $size = strlen($block);
      if ($size <= $limit) {
         return Frame::pack(
            self::FRAME_HEADERS,
            self::FLAG_END_HEADERS | self::FLAG_END_STREAM,
            $stream,
            $block
         );
      }

      $frames = Frame::pack(
         self::FRAME_HEADERS,
         self::FLAG_END_STREAM,
         $stream,
         substr($block, 0, $limit)
      );
      for ($offset = $limit; $offset < $size; $offset += $limit) {
         $slice = substr($block, $offset, $limit);
         $last = ($offset + strlen($slice)) >= $size;
         $frames .= Frame::pack(
            self::FRAME_CONTINUATION,
            $last ? self::FLAG_END_HEADERS : 0,
            $stream,
            $slice
         );
      }

      // :
      return $frames;
   }

   /** Whether any open stream currently has parked outbound bytes in `backlog` or `chunks`. */
   private function owe (): bool
   {
      if ($this->outputDeadlines !== []) {
         return true;
      }
      if ($this->RawStreams === []) {
         return false;
      }
      foreach ($this->RawStreams as $Stream) {
         if (
            $Stream->backlog !== ''
            || $Stream->chunk < count($Stream->chunks)
            || ($Stream->sustained === false && $Stream->trailers !== null)
         ) {
            return true;
         }
      }

      return false;
   }

   /** Alias `TCP_Packages::$pipelineOffset` / `$pipelineDepth` once per worker (H-HSC-27). */
   private static function bind (): void
   {
      self::$bound = true;
      $OffsetRef = Closure::bind(
         static function & (): int {
            return TCP_Packages::$pipelineOffset;
         },
         null,
         TCP_Packages::class
      );
      self::$pipelineOffset = &$OffsetRef();
      $DepthRef = Closure::bind(
         static function & (): mixed {
            return TCP_Packages::$pipelineDepth;
         },
         null,
         TCP_Packages::class
      );
      self::$pipelineDepth = &$DepthRef();
      $ReboundRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$rebound;
         },
         null,
         TCP_Packages::class
      );
      self::$rebound = &$ReboundRef();
      $PendingResponsesRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$hasPendingResponses;
         },
         null,
         TCP_Packages::class
      );
      self::$hasPendingResponses = &$PendingResponsesRef();
      self::$HasPending = Closure::bind(
         static function (object $Package): bool {
            /** @var TCP_Packages $Package */
            if (TCP_Packages::$PendingWatch === null || count(TCP_Packages::$PendingWatch) === 0) {
               TCP_Packages::$PendingWatch = null;
               TCP_Packages::$hasPendingResponses = false;

               return false;
            }

            return $Package->Transfer !== null && $Package->Transfer->pendingResponses !== [];
         },
         null,
         TCP_Packages::class
      );
      $EpochRef = Closure::bind(
         static function & (): int {
            return Buffers::$epoch;
         },
         null,
         Buffers::class
      );
      self::$buffersEpoch = &$EpochRef();
      $TotalRef = Closure::bind(
         static function & (): int {
            return Buffers::$total;
         },
         null,
         Buffers::class
      );
      self::$buffersTotal = &$TotalRef();
      self::$UseOffset = Closure::bind(
         static function (TCP_Packages $Package, Decoder_HTTP2 $Decoder): void {
            if (
               TCP_Packages::$readingDepth > 0
               && (TCP_Packages::$OffsetOwner === null || TCP_Packages::$OffsetOwner === $Package)
            ) {
               TCP_Packages::$OffsetOwner = $Package;
               TCP_Packages::$OffsetTarget = $Decoder;
               if (TCP_Packages::$OffsetDecoders !== null && isSet(TCP_Packages::$OffsetDecoders[$Package])) {
                  unset(TCP_Packages::$OffsetDecoders[$Package]);
                  if (count(TCP_Packages::$OffsetDecoders) === 0) {
                     TCP_Packages::$OffsetDecoders = null;
                  }
               }
            }
            else {
               $Package->OffsetDecoder = $Decoder;
            }
         },
         null,
         TCP_Packages::class
      );
      self::$HPACKGen = Closure::bind(
         static function (object $HPACK): int {
            /** @var HPACK $HPACK */
            return $HPACK->generation & ((1 << 62) - 1);
         },
         null,
         HPACK::class
      );
      self::$HPACKTotal = Closure::bind(
         static function (object $HPACK, int $total): void {
            /** @var HPACK $HPACK */
            $HPACK->total = $total;
         },
         null,
         HPACK::class
      );
      self::$Prime = Closure::bind(
         /** @param array{0: string, 1: string, 2: null|array<string, string|string[]>} $URICache */
         static function (object $Request, array $URICache): void {
            /** @var Request $Request */
            $Request->_URL = $URICache[0];
            $Request->_query = $URICache[1];
            $Request->_queries = $URICache[2];
         },
         null,
         Request::class
      );
      /** @var Closure(object, array<string, string|array<int, string>>): void $InstallHeader */
      $InstallHeader = Closure::bind(
         /** @param array<string, string|array<int, string>> $fields */
         static function (object $Header, array $fields): void {
            /** @var Header $Header */
            $Header->fields = $fields;
            $Header->built = true;
         },
         null,
         Header::class
      );
      self::$Adopt = Closure::bind(
         /** @param array<string, string|array<int, string>> $fields */
         static function (
            Request $Request,
            TCP_Packages $Package,
            string $method,
            string $URI,
            array $fields,
            string $body,
            int $stream,
         ) use ($InstallHeader): void {
            if (Request::$reboundBound === false) {
               Request::bind();
            }
            $Connection = (Request::$rebound === false && $Package instanceof Connection)
               ? $Package
               : $Package->Connection;
            $IP = $Connection->ip;
            $Request->address = $IP;
            $Request->peer = $IP;
            $Request->port = $Connection->port;
            $Request->listener = $Connection->listener;
            $Request->scheme = $Connection->encrypted ? 'https' : 'http';
            $Request->method = $method;
            $Request->URI = $URI;
            $Request->protocol = 'HTTP/2';
            $Request->stream = $stream;
            $InstallHeader($Request->Header, $fields);
            $Body = $Request->Body;
            if ($body === '') {
               $Body->length = 0;
               $Body->downloaded = 0;
               $Body->position = 0;
            }
            else {
               $length = strlen($body);
               $Body->raw = $body;
               $Body->length = $length;
               $Body->downloaded = $length;
               $Body->position = 0;
            }
         },
         null,
         Request::class
      );
   }

   /**
    * The media type of a request head that announces a form with files
    * (`multipart/form-data`), `''` for any other. The last of a repeated field
    * counts, as over HTTP/1.1.
    *
    * @param array<string, string|array<int, string>> $fields
    */
   private static function detect (array $fields): string
   {
      $type = $fields['content-type'] ?? '';
      if (is_array($type)) {
         $type = $type[count($type) - 1] ?? '';
      }

      return stripos($type, 'multipart/form-data') === 0 ? $type : '';
   }

   /**
    * Hand the gathered octets of a form to its parser, which ends the form
    * once `Body->length` is known and reached.
    *
    * It never sees the connection's package: when it ends it clears the package's decoder,
    * and it refuses in HTTP/1.1 bytes. It gets one that carries nothing, and the stream
    * answers with the status returned here.
    *
    * @return int `0`, or the status that refuses the request.
    */
   private function ingest (Stream $Stream): int
   {
      /** @var Decoder_Downloading $Downloading */
      $Downloading = $Stream->Downloading;
      $Carrier = self::$Carrier ??= new class extends Packages {
         public function __construct ()
         {}
         /** @param resource $Socket */
         public function writing (&$Socket, null|int $length = null): bool
         {
            return false;
         }
         /** @param resource $Socket */
         public function reading (&$Socket): bool
         {
            return false;
         }
      };
      $Carrier->rejected = false;

      $data = $Stream->body;
      $bytes = strlen($data);
      $Stream->body = '';
      $this->Bodies->release($bytes);

      $held = $Downloading->Bodies->retained;
      $State = $Downloading->decode($Carrier, $data, $bytes);
      // ! What the parser keeps in memory counts with the other bodies of the
      //   connection: one connection never takes the whole share of the worker
      $fits = $this->Bodies->count($Downloading->Bodies->retained - $held);

      // ?: Ended, or refused: never `0` without a complete form
      if ($State !== States::Incomplete) {
         return $State === States::Complete ? 0 : ($Downloading->refused ?: 400);
      }

      // ! A connection opens many forms at once: none keeps a descriptor
      //   between its batches
      $Downloading->suspend();

      // :
      return $fits ? 0 : 413;
   }

   /** Opt this connection's read loop into zero-copy offset slicing for pipelined frames. */
   private static function opt (TCP_Packages $Package, Decoder_HTTP2 $Decoder): void
   {
      if (self::$UseOffset !== null) {
         (self::$UseOffset)($Package, $Decoder);
      }
   }

   /** Mark this unsettled, stalled, or idle HTTP/2 connection eligible for reclaim. */
   private function mark (TCP_Packages $Package, int $readAt, bool $idle = false, int $now = 0): void
   {
      $this->reclaimable = true;
      $this->reclaimIdle = $idle;
      self::$MarkReclaim ??= Closure::bind(
         static function (TCP_Packages $Package, Decoder_HTTP2 $Decoder, int $readAt, bool $idle, int $now): void {
            $Package->ReclaimableDecoder = $Decoder;
            $Package->flags = $idle ? ($Package->flags | 1) : ($Package->flags & ~1);
            $Package->readAt = $readAt;
            $Package->readAtNS = $readAt < $now ? 0 : (int) hrtime(true);
            $Package->expiredReadBytes = $Package->readBytes;
            $rc = $Package->readCounts & 0xFFFFFFFF;
            $Package->readCounts = $rc | ($rc << 32);
         },
         null,
         TCP_Packages::class
      );
      (self::$MarkReclaim)($Package, $this, $readAt, $idle, $now > 0 ? $now : time());
   }

   /** Clear reclaimability while a dispatched HTTP/2 stream executes or tears down. */
   private function unmark (TCP_Packages $Package): void
   {
      $this->reclaimable = false;
      $this->reclaimIdle = false;
      if (($this->counters & (self::FLAG_PARTIAL_HEAD | self::FLAG_PARTIAL_MARKED)) !== 0) {
         $this->counters &= ~(self::FLAG_PARTIAL_HEAD | self::FLAG_PARTIAL_MARKED);
      }
      self::$ClearReclaim ??= Closure::bind(
         static function (TCP_Packages $Package, Decoder_HTTP2 $Decoder): void {
            if ($Package->ReclaimableDecoder === $Decoder) {
               $Package->ReclaimableDecoder = null;
               $Package->flags &= ~1;
            }
            if (TCP_Packages::$Torn !== null && isSet(TCP_Packages::$Torn[$Package])) {
               unset(TCP_Packages::$Torn[$Package]);
               if (count(TCP_Packages::$Torn) === 0) {
                  TCP_Packages::$Torn = null;
               }
            }
         },
         null,
         TCP_Packages::class
      );
      (self::$ClearReclaim)($Package, $this);
   }

   /** Keep `expiredReadBytes` synced so zero-stream traffic cannot refresh `readAt`. */
   private function sync (TCP_Packages $Package): void
   {
      self::$SyncRead ??= Closure::bind(
         static function (TCP_Packages $Package): void {
            $Package->expiredReadBytes = $Package->readBytes;
            $rc = $Package->readCounts & 0xFFFFFFFF;
            $Package->readCounts = $rc | ($rc << 32);
         },
         null,
         TCP_Packages::class
      );
      (self::$SyncRead)($Package);
   }
}
