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
use function array_unshift;
use function count;
use function ctype_digit;
use function fclose;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function fwrite;
use function hrtime;
use function intdiv;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function max;
use function min;
use function ord;
use function pack;
use function strlen;
use function strncmp;
use function strpbrk;
use function strspn;
use function substr;
use function time;
use function unpack;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Feeding;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame as RequestFrame;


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
    * `Encoder_HTTP2::frame()`'s one-frame lane is `drain()`'s single-frame
    * case: it takes a body only while that body, as one DATA frame (9 octets
    * of header plus the body), fits this batch.
    */
   public const int DATA_BATCH = 1024 * 1024;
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

   // * Config
   /** @var int Advertised + enforced SETTINGS_MAX_CONCURRENT_STREAMS */
   public static int $streams = 128;
   /** @var int Advertised + enforced decoded header list cap (SETTINGS_MAX_HEADER_LIST_SIZE) */
   public static int $list = 16384;
   /** @var int Stream resets tolerated per 10s window before GOAWAY (CVE-2023-44487) */
   public static int $resets = 64;
   /** @var int Aggregate decoded request-body ceiling per HTTP/2 connection (default: 10 MiB). */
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
   public array $Streams;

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
   // @ One monotonic timer for the nearest incomplete request Stream.
   protected int $timer;
   protected int $timerDeadline;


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
      $this->Streams = [];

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
   }

   public function decode (Packages $Package, string $buffer, int $size): States
   {
      /** @var TCP_Packages $Package */
      $this->Package ??= $Package;

      // @ Activity-driven fallback for both absolute request deadlines and
      //   output stalls. Incomplete requests also own a monotonic reactor
      //   timer, so expiry does not depend on another peer frame arriving.
      if ($this->expire()) {
         if ($Package->rejected) {
            return States::Rejected;
         }
         $this->watch();
      }
      // ! Assemble the work buffer: carried partial bytes + this read.
      //   `$carried` maps work-buffer offsets back into this read's input —
      //   `Packages::reading()` pipelining slices the ORIGINAL input by
      //   `$Package->consumed`.
      if ($this->buffer === '') {
         $work = $buffer;
         $carried = 0;
      }
      else {
         $work = "{$this->buffer}{$buffer}";
         $carried = strlen($this->buffer);
         $this->buffer = '';
         // @ The partial frame moved into this callback's local work buffer.
         //   Keep only any still-persistent CONTINUATION fragments charged.
         $this->reserve($this->measure());
      }
      $length = $carried + $size;
      $offset = 0;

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
            $Package->consumed = $size;
            return States::Incomplete;
         }
         if (strncmp($work, HTTP2::PREFACE, 24) !== 0) {
            return $this->fail($Package, Errors::Protocol, 'invalid preface');
         }

         $offset = 24;
         $this->prefaced = true;
         // @ Our SETTINGS lead every HTTP/2 connection (RFC 9113 §3.4)
         $this->outbox .= Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $this->Local->pack());
      }

      // @@ Frame loop
      while ($length - $offset >= 9) {
         /** @var array{word: int, flags: int, stream: int} $head */
         $head = unpack('Nword/Cflags/Nstream', $work, $offset);
         $type = $head['word'] & 0xff;
         $payload = $head['word'] >> 8;
         $flags = $head['flags'];
         $stream = $head['stream'] & 0x7fffffff;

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
         if ($this->expected !== 0 && ($type !== HTTP2::FRAME_CONTINUATION || $stream !== $this->expected)) {
            return $this->fail($Package, Errors::Protocol, 'expected CONTINUATION');
         }

         // ? The preface must be followed by the client's SETTINGS (RFC 9113 §3.4)
         if (
            $this->settled === false
            && ($type !== HTTP2::FRAME_SETTINGS || ($flags & HTTP2::FLAG_ACK) !== 0)
         ) {
            return $this->fail($Package, Errors::Protocol, 'SETTINGS must follow the preface');
         }

         switch ($type) {
            case HTTP2::FRAME_DATA:
               // ? DATA requires an existing stream
               if ($stream === 0 || $stream > $this->peak) {
                  return $this->fail($Package, Errors::Protocol, 'DATA on idle stream');
               }
               $Stream = $this->Streams[$stream] ?? null;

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
                     HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $this->pending)
                  );
                  $this->supply += $this->pending;
                  $this->pending = 0;
               }

               // ? DATA on a closed / half-closed (remote) stream
               if ($Stream === null || $Stream->ended) {
                  $this->reset($stream, Errors::StreamClosed);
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
               if (($flags & HTTP2::FLAG_PADDED) !== 0) {
                  if ($payload === 0) {
                     return $this->fail($Package, Errors::Protocol, 'padded empty DATA');
                  }
                  $padding = ord($data[0]);
                  if ($padding + 1 > $payload) {
                     return $this->fail($Package, Errors::Protocol, 'padding exceeds payload');
                  }
                  $data = substr($data, 1, $payload - 1 - $padding);
               }

               // ! Reserve BEFORE concatenation: a multiplexed peer must not
               //   transiently exceed either the per-stream, per-connection,
               //   or per-worker decoded-body ceiling. deny() closes the
               //   stream and releases every byte it already owned.
               $bytes = strlen($data);
               if (
                  strlen($Stream->body) + $bytes > Request::$maxBodySize
                  || $this->Bodies->reserve($bytes, strlen($Stream->body)) === false
               ) {
                  $this->deny($stream, 413);
                  break;
               }
               $Stream->body .= $data;

               // @ Stream-level replenish while the body is still flowing
               $Stream->pending += $payload;
               if (($flags & HTTP2::FLAG_END_STREAM) === 0) {
                  if ($Stream->pending >= static::$replenish) {
                     $this->outbox .= Frame::pack(
                        HTTP2::FRAME_WINDOW_UPDATE, 0, $stream, pack('N', $Stream->pending)
                     );
                     $Stream->supply += $Stream->pending;
                     $Stream->pending = 0;
                  }
                  break;
               }

               // @ END_STREAM — the request is complete
               $Stream->ended = true;
               $Stream->deadline = 0;
               $this->watch();
               if ($this->dispatch($Package, $Stream)) {
                  $Package->consumed = $offset - $carried;
                  // ! A deferred application response returns no encoder wire,
                  //   so control frames cannot rely on response piggybacking.
                  //   Transfer them to the accounting transport writer before
                  //   this Complete boundary can hand execution to the router.
                  if ($this->flush($Package) === false) {
                     return States::Rejected;
                  }
                  return States::Complete;
               }
               break;

            case HTTP2::FRAME_HEADERS:
               if ($stream === 0) {
                  return $this->fail($Package, Errors::Protocol, 'HEADERS on stream 0');
               }

               // ? Padding / priority field stripping
               if (($flags & HTTP2::FLAG_PADDED) !== 0) {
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
               if (($flags & HTTP2::FLAG_PRIORITY) !== 0) {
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

               // # Trailers: HEADERS on an already-open stream
               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream !== null) {
                  // ? Trailers must end the stream (RFC 9113 §8.1)
                  if ($Stream->ended || ($flags & HTTP2::FLAG_END_STREAM) === 0) {
                     return $this->fail($Package, Errors::Protocol, 'HEADERS on open stream without END_STREAM');
                  }
                  $this->trailing = true;
               }
               else {
                  // ? New stream ids are odd and strictly increasing
                  if (($stream & 1) === 0 || $stream <= $this->peak) {
                     return $this->fail($Package, Errors::Protocol, 'invalid stream id');
                  }
                  $this->trailing = false;
               }

               $this->ending = ($flags & HTTP2::FLAG_END_STREAM) !== 0;

               // ?: Block complete in one frame?
               if (($flags & HTTP2::FLAG_END_HEADERS) !== 0) {
                  $state = $this->resolve($Package, $stream, $data);
                  if ($state !== null) {
                     if ($state === States::Complete) {
                        $Package->consumed = $offset - $carried;
                        if ($this->flush($Package) === false) {
                           return States::Rejected;
                        }
                     }
                     return $state;
                  }
                  break;
               }

               // @ Await CONTINUATION frames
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
               break;

            case HTTP2::FRAME_CONTINUATION:
               // ? Stray CONTINUATION (no block in progress)
               if ($this->expected === 0) {
                  return $this->fail($Package, Errors::Protocol, 'stray CONTINUATION');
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
               if (($flags & HTTP2::FLAG_END_HEADERS) !== 0) {
                  $this->expected = 0;
                  $block = $this->fragments;
                  $this->fragments = '';
                  // @ Ownership moved to the event-local HPACK decode input.
                  $this->reserve($this->measure());
                  $state = $this->resolve($Package, $stream, $block);
                  if ($state !== null) {
                     if ($state === States::Complete) {
                        $Package->consumed = $offset - $carried;
                        if ($this->flush($Package) === false) {
                           return States::Rejected;
                        }
                     }
                     return $state;
                  }
               }
               break;

            case HTTP2::FRAME_SETTINGS:
               if ($stream !== 0) {
                  return $this->fail($Package, Errors::Protocol, 'SETTINGS on a stream');
               }
               // ?: Peer acknowledged our settings
               if (($flags & HTTP2::FLAG_ACK) !== 0) {
                  if ($payload !== 0) {
                     return $this->fail($Package, Errors::FrameSize, 'SETTINGS ACK with payload');
                  }
                  break;
               }

               // @ Apply, adjusting every open send window by the delta
               $this->settled = true;
               $window = $this->Remote->window;
               $error = $this->Remote->parse($data);
               if ($error !== null) {
                  return $this->fail($Package, $error, 'invalid SETTINGS');
               }
               $delta = $this->Remote->window - $window;
               if ($delta !== 0) {
                  foreach ($this->Streams as $Stream) {
                     $Stream->window += $delta;
                  }
               }

               $this->outbox .= Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0);

               // @ Grown windows may unblock parked response tails
               if ($delta > 0) {
                  $this->pump($Package);
               }
               break;

            case HTTP2::FRAME_PING:
               if ($stream !== 0) {
                  return $this->fail($Package, Errors::Protocol, 'PING on a stream');
               }
               if ($payload !== 8) {
                  return $this->fail($Package, Errors::FrameSize, 'PING payload must be 8 octets');
               }
               // ?: Answer non-ACK pings with the same opaque payload
               if (($flags & HTTP2::FLAG_ACK) === 0) {
                  $this->outbox .= Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, $data);
               }
               break;

            case HTTP2::FRAME_WINDOW_UPDATE:
               if ($payload !== 4) {
                  return $this->fail($Package, Errors::FrameSize, 'WINDOW_UPDATE payload must be 4 octets');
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
                  $this->pump($Package);
                  break;
               }

               // ? WINDOW_UPDATE on an idle stream is a connection error
               //   (RFC 9113 §5.1); on a closed one it is ignored (§6.9).
               if ($stream > $this->peak) {
                  return $this->fail($Package, Errors::Protocol, 'WINDOW_UPDATE on idle stream');
               }

               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream !== null) {
                  $Stream->window += $increment;
                  if ($Stream->window > 2147483647) {
                     $this->reset($stream, Errors::FlowControl);
                  }
                  // ? Parked tails live in `backlog` (raw) OR `chunks` (file
                  //   segments) — clients replenishing only the stream window
                  //   (connection window pre-expanded) must resume both.
                  else if ($Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks)) {
                     $this->pump($Package);
                  }
               }
               break;

            case HTTP2::FRAME_RST_STREAM:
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
               //   aborts inside a 10s window.
               //
               // ! Charged for every stream still open here, NOT only for
               //   unanswered ones (audit M4). `responded` is set as soon as a
               //   response is PARTIALLY emitted, which is the normal outcome
               //   under a zero send window — the handler ran, the body was
               //   built and parked in the backlog. Excusing those resets let a
               //   peer advertise no credit and then cycle
               //   HEADERS -> handler -> RST without bound, spending server work
               //   per iteration and never spending budget. A stream that
               //   reached its local END_STREAM is already closed and removed,
               //   so its presence in the map IS the proof that work was
               //   aborted mid-flight.
               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream !== null) {
                  $Stream->close();
                  unset($this->Streams[$stream]);
                  $this->opened--;

                  if ($this->count($Package) !== null) {
                     return States::Rejected;
                  }
                  $this->watch();
               }
               break;

            case HTTP2::FRAME_PRIORITY:
               if ($stream === 0) {
                  return $this->fail($Package, Errors::Protocol, 'PRIORITY on stream 0');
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

            case HTTP2::FRAME_PUSH_PROMISE:
               // ? Clients cannot promise streams (RFC 9113 §8.4)
               return $this->fail($Package, Errors::Protocol, 'PUSH_PROMISE from client');

            case HTTP2::FRAME_GOAWAY:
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

      // @ Nothing dispatched this pass — push pending control frames out
      if ($this->flush($Package) === false) {
         $Package->consumed = $size;
         return States::Rejected;
      }

      $Package->consumed = $size;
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
   }

   /**
    * Ask the reactor to continue a locally-sliced response tail now that the
    * ordered transport writer has returned to an idle state.
    */
   public function resume (): void
   {
      $this->schedule();
   }

   /**
    * Graceful local shutdown — a recycling worker's drain: queue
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
         HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, Errors::None->value)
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

      // ? Already told the peer (connection error / GOAWAY drained), or the
      //   transport abandoned owed bytes — a GOAWAY appended to a wire that
      //   ends mid-DATA-frame would be read as payload of the unfinished
      //   frame, not as a control frame.
      if (
         $this->closing === false
         && $this->Package !== null
         && $this->Package->truncated === false
      ) {
         $Socket = $this->Package->Connection->Socket;

         if (is_resource($Socket)) {
            $goaway = Frame::pack(
               HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, Errors::None->value)
            );

            try {
               @fwrite($Socket, "{$this->outbox}{$goaway}");
            }
            catch (Throwable) {
               // ...
            }
         }
      }

      // @ Release connection state — close every stream individually so
      //   sustained-stream owners (SSE) get their teardown notification
      foreach ($this->Streams as $Stream) {
         $Stream->close();
      }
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
      $this->Streams = [];
      $this->opened = 0;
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

      // @ HPACK decompression is connection state — reserve its conservative
      //   lifetime capacity before any mutation. Decode still precedes HTTP
      //   semantics, even for a doomed stream, to stay synchronized.
      if ($this->permit($this->HPACKBuffers, $this->HPACKCapacity) === false) {
         return $this->fail(
            $Package,
            Errors::EnhanceYourCalm,
            'HPACK table budget exceeded'
         );
      }
      $fields = $this->HPACK->decode($block, static::$list);
      if ($fields === null) {
         return $this->fail($Package, Errors::Compression, 'header block decode failed');
      }
      // ! The list's octets, summed by the decode itself (for `price()`)
      $list = $this->HPACK->total;

      // ? Self-dependent priority on the HEADERS is a stream error (§5.3.1)
      if ($this->circular) {
         $this->circular = false;
         $this->peak = $stream;
         if ($this->retired === false) {
            $this->last = $stream;
         }
         return $this->reset($stream, Errors::Protocol);
      }

      // ?: Trailers — validated (no pseudo-headers) and discarded
      if ($this->trailing) {
         $this->trailing = false;
         foreach ($fields as [$name, $value]) {
            if ($name === '' || $name[0] === ':') {
               $this->reset($stream, Errors::Protocol);
               return null;
            }
         }

         $Stream = $this->Streams[$stream];
         $Stream->ended = true;
         $Stream->deadline = 0;
         $this->watch();
         if ($this->dispatch($Package, $Stream)) {
            return States::Complete;
         }
         return null;
      }

      // ?: Past this connection's announced end (`retire()`): a stream the
      //    peer opened before it read the GOAWAY — refused, which it retries
      //    on a new connection. No churn (the peer did nothing wrong), and
      //    no later GOAWAY may name it.
      if ($this->retired) {
         $this->peak = $stream;
         $this->reset($stream, Errors::RefusedStream);
         return null;
      }
      // ? Concurrency cap — refuse the excess stream, keep the connection
      if ($this->opened >= static::$streams || $this->closing) {
         $this->peak = $stream;
         $this->last = $stream;
         $this->reset($stream, Errors::RefusedStream);
         if ($this->count($Package) !== null) {
            return States::Rejected;
         }
         return null;
      }

      $this->peak = $stream;
      $this->last = $stream;

      // @ Pseudo-header and field validation (RFC 9113 §8.3 / §8.2)
      $method = null;
      $scheme = null;
      $target = null;
      $authority = null;
      $regular = false;
      $map = [];
      $size = null;

      foreach ($fields as [$name, $value]) {
         if ($name === '') {
            return $this->reset($stream, Errors::Protocol);
         }

         // # Pseudo-headers: known set, no duplicates, none after regular fields
         if ($name[0] === ':') {
            if (strpbrk($value, self::PSEUDO_VALUE_CTLS) !== false) {
               return $this->reset($stream, Errors::Protocol);
            }
            if ($regular) {
               return $this->reset($stream, Errors::Protocol);
            }
            switch ($name) {
               case ':method':
                  if ($method !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $method = $value;
                  break;
               case ':scheme':
                  if ($scheme !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $scheme = $value;
                  break;
               case ':path':
                  if ($target !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $target = $value;
                  break;
               case ':authority':
                  if ($authority !== null) {
                     return $this->reset($stream, Errors::Protocol);
                  }
                  $authority = $value;
                  break;
               default:
                  return $this->reset($stream, Errors::Protocol);
            }
            continue;
         }

         $regular = true;

         // ? Field names must be lowercase HTTP tokens (RFC 9113 §8.2.1)
         if (strspn($name, self::FIELD_NAME) !== strlen($name)) {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? Decoded values must not carry invalid CTLs into the field map
         //   (nor into the field lines `$Request->raw` builds from it)
         if (strpbrk($value, self::FIELD_VALUE_CTLS) !== false) {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? Connection-specific fields are forbidden (RFC 9113 §8.2.2)
         if (isSet(self::FORBIDDEN[$name])) {
            return $this->reset($stream, Errors::Protocol);
         }
         // ? `te` admits only "trailers" (RFC 9113 §8.2.2)
         if ($name === 'te' && $value !== 'trailers') {
            return $this->reset($stream, Errors::Protocol);
         }

         if ($name === 'content-length') {
            // ? Single, digit-only declaration
            if ($size !== null || ctype_digit($value) === false) {
               return $this->reset($stream, Errors::Protocol);
            }
            $size = (int) $value;
         }

         // @ Accumulate (duplicates become arrays — Header::get() joins them)
         if (isSet($map[$name])) {
            if (is_array($map[$name]) === false) {
               $map[$name] = [$map[$name]];
            }
            $map[$name][] = $value;
         }
         else {
            $map[$name] = $value;
         }
      }

      // ? Mandatory pseudo-headers (RFC 9113 §8.3.1)
      if ($method === null || $method === '' || $scheme === null || $scheme === '' || $target === null || $target === '') {
         return $this->reset($stream, Errors::Protocol);
      }
      // ? Transport scheme parity: h2c serves `http`, TLS-ALPN serves `https`.
      if ($scheme !== ($Package->Connection->encrypted ? 'https' : 'http')) {
         return $this->reset($stream, Errors::Protocol);
      }
      // ? Match HTTP/1.1 request-target cap before routing.
      if (strlen($target) > 8192) {
         return $this->deny($stream, 414);
      }
      // ? RFC 9113 §8.3.1: `:path` must start with `/` or be `*` (OPTIONS only).
      if ($target[0] !== '/' && ($target !== '*' || $method !== 'OPTIONS')) {
         return $this->reset($stream, Errors::Protocol);
      }
      // ? Method policy mirrors the hardened HTTP/1.1 parser: only framework-
      //   supported methods reach routing/middleware. Everything else is
      //   answered at the stream boundary so HTTP/2 cannot bypass HTTP/1.1
      //   method gates (TRACE, extension verbs, etc.).
      switch ($method) {
         case 'GET':
         case 'HEAD':
         case 'POST':
         case 'PUT':
         case 'PATCH':
         case 'DELETE':
         case 'OPTIONS':
            break;
         case 'TRACE':
         case 'CONNECT':
            return $this->deny($stream, 501);
         default:
            // ? RFC 9110 §9.1 / RFC 9113 §8.3.1: malformed method tokens are a
            //   stream protocol error; unrecognized valid tokens get 501.
            if (strspn($method, RequestFrame::TCHAR) !== strlen($method)) {
               return $this->reset($stream, Errors::Protocol);
            }
            return $this->deny($stream, 501);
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
      if (RequestFrame::check($authority) === false) {
         return $this->deny($stream, 400);
      }

      // ? Host allowlist (same policy as HTTP/1.1 decode)
      if (Request::$allowedHosts !== [] && Request::allow($authority) === false) {
         return $this->deny($stream, 400);
      }

      // ? Request body caps apply from the declared length on
      if ($size !== null && $size > Request::$maxBodySize) {
         return $this->deny($stream, 413);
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

      $deadline = 0;
      if ($this->ending === false) {
         $now = (int) hrtime(true);
         $seconds = max(1, static::$maxRequestWallTime);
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

      $Stream->method = $method;
      $Stream->target = $target;
      $Stream->scheme = $scheme;
      $Stream->authority = $authority;
      $Stream->fields = $map;
      $Stream->length = $size;
      $this->Streams[$stream] = $Stream;
      $this->opened++;
      // ? Only an incomplete stream can move the nearest request deadline:
      //   one that ended with its HEADERS is built with deadline 0, never armed
      if ($deadline > 0) {
         $this->watch();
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
    * Materialize a completed stream as the current Bootgly Request.
    *
    * @return bool `true` when the router must run (`States::Complete`).
    */
   protected function dispatch (Packages $Package, Stream $Stream): bool
   {
      /** @var TCP_Packages $Package */
      // ? Declared content-length must match the received body (RFC 9113 §8.1.1)
      if ($Stream->length !== null && $Stream->length !== strlen($Stream->body)) {
         $this->reset($Stream->id, Errors::Protocol);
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

      // @ Build the per-stream Request (h2 never pools Requests)
      $Request = new Request;
      $Request->adopt(
         Package: $Package,
         method: $Stream->method,
         URI: $Stream->target,
         fields: $fields,
         body: $Stream->body,
         stream: $Stream->id
      );
      // ? A JSON body that could not be decoded within the bodies share of
      //   the worker budget is refused before any handler decodes it — a
      //   stream without a body has nothing to price (`check()` passes an
      //   empty body: it is no valid JSON)
      if ($Stream->body !== '' && $Request->check() === false) {
         $this->deny($Stream->id, 413);
         return false;
      }

      Server::$Request = $Request;
      $this->current = $Stream->id;

      // :
      return true;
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
      array_unshift($fields, [':status', (string) $code]);

      $this->outbox .= Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         $stream,
         HPACK::encode($fields)
      );

      // @ RST only when the peer may still send on the stream — after our
      //   END_STREAM an already-ended stream is fully closed without it.
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream !== null) {
         $Stream->close();
         unset($this->Streams[$stream]);
         $this->opened--;

         if ($Stream->ended === false) {
            $this->outbox .= Frame::pack(
               HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::Cancel->value)
            );
         }
      }
      $this->watch();

      // :
      return null;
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
         HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', $error->value)
      );

      if (isSet($this->Streams[$stream])) {
         $this->Streams[$stream]->close();
         unset($this->Streams[$stream]);
         $this->opened--;
      }
      $this->watch();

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
      if ($this->window <= 0) {
         return;
      }

      // ! Share one serialized-byte allowance across every runnable stream.
      //   Without a connection-wide batch, 128 streams could each materialize
      //   one full allowance during the same callback.
      $budget = self::DATA_BATCH;

      // @@
      foreach ($this->Streams as $id => $Stream) {
         if (
            ($Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks))
            || $Stream->window <= 0
         ) {
            continue;
         }

         [$frames, $done, $budget] = $this->drain($Stream, $id, $budget);
         $this->outbox .= $frames;

         if ($done) {
            $Stream->close();
            unset($this->Streams[$id]);
            $this->opened--;
         }

         // ?! `drain()` spends connection-window credit — PHPStan cannot see
         //   the `$this->window` mutation through the call.
         if (
            $this->window <= 0 // @phpstan-ignore smallerOrEqual.alwaysFalse
            || $budget <= 9
         ) {
            break;
         }
      }

      // @ Locally slicing DATA must not wait for another WINDOW_UPDATE when
      //   the peer already granted ample credit. Continue on a later reactor
      //   turn, after this batch has entered the ordered transport writer.
      if ($budget <= 9) {
         $this->schedule();
      }

      $this->flush($Package);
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
    * every response its one-frame lane does not take — that lane is this
    * method's single-frame case, written out.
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
      $frames = '';
      $limit = max(1, $this->Remote->frame);
      $budget = min(self::DATA_BATCH, max(0, $budget ?? self::DATA_BATCH));
      // ! Ephemeral file ownership: one handler may be reused while this
      //   serialized batch is built, but it never enters persistent Stream
      //   state and is closed before every return.
      $Handler = false;
      $handlerChunk = -1;

      try {
         // @@
         while ($this->window > 0 && $Stream->window > 0 && $budget > 9) {
            // # Raw body tail
            if ($Stream->backlog !== '') {
               $send = min(
                  $this->window,
                  $Stream->window,
                  strlen($Stream->backlog),
                  $limit,
                  $budget - 9
               );
               $payload = substr($Stream->backlog, 0, $send);
               $Stream->backlog = substr($Stream->backlog, $send);
               // ! Real consumption — advance the flow-control progress clock
               $Stream->drained = time();
               $this->window -= $send;
               $Stream->window -= $send;
               $budget -= 9 + $send;

               $done = $Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks)
                  && $Stream->sustained === false;
               $frames .= Frame::pack(
                  HTTP2::FRAME_DATA,
                  $done ? HTTP2::FLAG_END_STREAM : 0,
                  $stream,
                  $payload
               );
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

               // ! Real consumption — advance the flow-control progress clock, the
               //   same as the raw-backlog branch. Without this a file response
               //   that IS draining would look stalled to the deadline sweep.
               $Stream->drained = time();
               $this->window -= $send;
               $Stream->window -= $send;
               $budget -= 9 + $send;
               $done = $Stream->chunk >= count($Stream->chunks)
                  && $Stream->sustained === false;

               $frames .= Frame::pack(
                  HTTP2::FRAME_DATA,
                  $done ? HTTP2::FLAG_END_STREAM : 0,
                  $stream,
                  $payload
               );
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
                  $this->schedule();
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
                  $Stream->close();
                  $frames .= Frame::pack(
                     HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::Internal->value)
                  );
                  return [$frames, true, $budget];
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
               $Stream->close();
               $frames .= Frame::pack(
                  HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::Internal->value)
               );
               return [$frames, true, $budget];
            }

            $read = strlen($payload);
            $position += $read;
            // ! Real consumption — a file transfer that IS progressing under
            //   small window credit must advance the clock too, otherwise the
            //   deadline sweep measures from the original park time and resets
            //   a stream that is demonstrably draining.
            $Stream->drained = time();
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
            $frames .= Frame::pack(
               HTTP2::FRAME_DATA,
               $done ? HTTP2::FLAG_END_STREAM : 0,
               $stream,
               $payload
            );
         }
      }
      finally {
         if (is_resource($Handler)) {
            @fclose($Handler);
         }
      }

      // :
      // @ Every successful path only consumes retained bytes here. Reconcile
      //   once after ownership moved into event-local DATA frames.
      $Stream->Buffers->reserve($Stream->measure());

      $done = $Stream->backlog === '' && $Stream->chunk >= count($Stream->chunks)
         && $Stream->sustained === false;
      if (
         $done === false
         && ($Stream->backlog !== '' || $Stream->chunk < count($Stream->chunks))
         && $this->window > 0
         && $Stream->window > 0
         && $budget <= 9
      ) {
         $this->schedule();
      }

      return [
         $frames,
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

            if (
               $Package === null
               || is_resource($Package->Connection->Socket) === false
            ) {
               return;
            }

            if ($Package->pendingBuffer !== '' || $Package->writeRegistered) {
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
      if ($this->Streams === []) {
         return false;
      }

      $writeDeadline = TCP_Server_CLI::$maxWriteWallTime;
      $nowNS = (int) hrtime(true);
      $now = time();
      $requests = false;

      foreach ($this->Streams as $id => $Stream) {
         // ! Absolute inbound lifetime. Body progress intentionally does not
         //   move this clock, otherwise one-byte DATA trickles recreate H3.
         if (
            $Stream->ended === false
            && $Stream->deadline > 0
            && $nowNS >= $Stream->deadline
         ) {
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

            $Stream->close();
            unset($this->Streams[$id]);
            $this->opened--;

            $this->outbox .= Frame::pack(
               HTTP2::FRAME_RST_STREAM,
               0,
               $id,
               pack('N', Errors::EnhanceYourCalm->value)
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
            continue;
         }

         $Stream->close();
         unset($this->Streams[$id]);
         $this->opened--;

         $this->outbox .= Frame::pack(
            HTTP2::FRAME_RST_STREAM,
            0,
            $id,
            pack('N', Errors::EnhanceYourCalm->value)
         );
      }

      return $requests;
   }

   /**
    * Keep exactly one monotonic timer for the nearest incomplete Stream.
    */
   protected function watch (): void
   {
      if (
         $this->Package === null
         || isset(TCP_Server_CLI::$Event) === false
      ) {
         return;
      }

      $deadline = 0;
      foreach ($this->Streams as $Stream) {
         if ($Stream->ended || $Stream->deadline === 0) {
            continue;
         }
         if ($deadline === 0 || $Stream->deadline < $deadline) {
            $deadline = $Stream->deadline;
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
         return;
      }

      $this->timer = TCP_Server_CLI::$Event->defer(
         $deadline,
         function (): void {
            $this->timer = 0;
            $this->timerDeadline = 0;
            $Package = $this->Package;
            if (
               $Package === null
               || is_resource($Package->Connection->Socket) === false
            ) {
               return;
            }

            $this->expire();
            if ($Package->rejected) {
               return;
            }
            if ($this->flush($Package) === false) {
               return;
            }
            $this->watch();
         }
      );
      $this->timerDeadline = $deadline;
   }

   /**
    * Admit one decoded head under the connection and worker authorities, on
    * the stream's one token: its price joins the token and stays recorded in
    * `Stream::$head`, so every later resize of the token (`measure()`) keeps
    * it until `Stream::close()` returns both.
    */
   protected function admit (Stream $Stream, int $bytes): bool
   {
      // ?
      if ($this->permit($Stream->Buffers, $bytes) === false) {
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
      $retained = $this->Buffers->retained;
      if ($this->HPACKBuffers->retained > PHP_INT_MAX - $retained) {
         return PHP_INT_MAX;
      }
      $retained += $this->HPACKBuffers->retained;

      // @@ Each stream's one token (head + tail) read in place: no array
      //   built per stream
      foreach ($this->Streams as $Stream) {
         $bytes = $Stream->Buffers->retained;
         if ($bytes > PHP_INT_MAX - $retained) {
            return PHP_INT_MAX;
         }
         $retained += $bytes;
      }

      return $retained;
   }

   /** Admit one absolute owner reservation under connection + worker caps. */
   public function permit (Buffers $Buffers, int $bytes): bool
   {
      $wanted = max(0, $bytes);
      $growth = $wanted - $Buffers->retained;
      if ($growth <= 0) {
         return $Buffers->reserve($wanted);
      }

      $retained = $this->weigh();
      $limit = max(0, TCP_Server_CLI::$maxPendingBytes);
      if ($retained > $limit || $growth > $limit - $retained) {
         return false;
      }

      return $Buffers->reserve($wanted);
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
      if ($this->timer > 0 && isset(TCP_Server_CLI::$Event)) {
         TCP_Server_CLI::$Event->cancel($this->timer);
      }
      $this->timer = 0;
      $this->timerDeadline = 0;

      $goaway = Frame::pack(
         HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', $this->last, $error->value) . $debug
      );

      // @ Close every stream individually — sustained-stream owners (SSE)
      //   get their teardown notification before the transport dies
      foreach ($this->Streams as $Stream) {
         $Stream->close();
      }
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
      $this->Streams = [];
      $this->opened = 0;

      // @ reject() writes the raw bytes, closes the socket and flags the
      //   Package as rejected for the read loop.
      $Package->reject($raw);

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

      $raw = $this->outbox;
      $this->outbox = '';
      return $Package->writing($Package->Connection->Socket, buffer: $raw);
   }
}
