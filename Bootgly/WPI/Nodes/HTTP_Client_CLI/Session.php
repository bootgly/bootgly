<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI;


use const PHP_INT_MAX;
use function ctype_digit;
use function is_array;
use function is_string;
use function max;
use function min;
use function ord;
use function pack;
use function strcspn;
use function strlen;
use function strpbrk;
use function strspn;
use function strtolower;
use function substr;
use function trim;
use function unpack;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session\Stream;


/**
 * HTTP/2 client connection engine (RFC 9113) — a pure, socketless state
 * machine, one instance per h2-negotiated TCP connection.
 *
 * Bytes in (`feed()`) → completion records out (`$done`); frames out ride
 * the `$outbox` string, which the transport owner moves into the socket
 * output. The engine never touches sockets, Requests or Responses — it is
 * the role-inverted mirror of the server's `Decoder_HTTP2`.
 *
 * Its wire bytes carry credential headers — `Authorization` and `Cookie` in
 * the frames it queues; `Set-Cookie` in the partial frame it carries, in the
 * header block fragments and in the response head of each completion record —
 * so a debug dump masks them.
 */
final class Session
{
   use Redactable;


   // @ Connection-specific request fields stripped before HPACK (RFC 9113 §8.2.2)
   //   `te` is handled separately: `te: trailers` is permitted, every other value is stripped.
   protected const array FORBIDDEN = [
      'connection' => true,
      'expect' => true,
      'host' => true,
      'keep-alive' => true,
      'proxy-connection' => true,
      'transfer-encoding' => true,
      'upgrade' => true
   ];
   /**
    * Connection-specific, authentication and framing fields forbidden in HTTP/2
    * response trailers (RFC 9113 §8.1 / §8.2.2 / RFC 9110 §6.5.1).
    *
    * @var array<string,true>
    */
   private const array FORBIDDEN_TRAILERS = [
      'authorization' => true,
      'connection' => true,
      'content-length' => true,
      'host' => true,
      'keep-alive' => true,
      'proxy-authenticate' => true,
      'proxy-authorization' => true,
      'proxy-connection' => true,
      'set-cookie' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
      'www-authenticate' => true,
   ];
   /** Lowercase `tchar` alphabet valid for HTTP/2 field names (RFC 9113 §8.2.1). */
   private const string TCHAR_LOWER =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'abcdefghijklmnopqrstuvwxyz';
   /** Control octets forbidden in trailer field values (C0 + DEL except HTAB). */
   private const string CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";

   /** Maximum CONTINUATION frames accepted per header block (CVE-2024-27316 / H-HCLI-10). */
   private const int MAX_CONTINUATIONS = 64;

   // * Config
   /**
    * Local cap on concurrent locally-initiated streams (mirror of the server engine).
    *
    * @var int<0, 4294967295>
    */
   public static int $streams = 128;
   /** Advertised + enforced SETTINGS_MAX_HEADER_LIST_SIZE. */
   public static int $list = 16384;
   /** Inbound octets consumed before a WINDOW_UPDATE replenish. */
   public static int $replenish = 32768;
   /** Per-stream response byte cap (head + undelivered body); 0 = unbounded. */
   public int $limit = 0;
   /** Cumulative per-stream wire-byte cap (heads + raw DATA + trailers), enforced even when streaming; 0 = unbounded. */
   public int $wireLimit = 0;
   /**
    * Maximum interim (1xx) HEADERS frames accepted per stream before resetting
    * with `'Invalid Response'` (H-HCLI-5); 0 = unbounded.
    */
   public int $interimLimit = 64;
   /**
    * Maximum combined transport + outbox bytes before `drain()` / `pump()`
    * pauses framing request DATA (HCLI-26); 0 = unbounded (standalone engine).
    */
   public int $outputLimit = 0;
   /**
    * Peer-induced output bytes (SETTINGS and PING ACKs, WINDOW_UPDATE
    * replenishes) one connection may owe: answers queued since the transport
    * last drained, a single read's answers included. Past it the connection
    * fails with `Errors::EnhanceYourCalm` and status `'Control Flood'`.
    * 0 = unbounded.
    */
   public int $quota = 0;
   /**
    * When `true` (set by the transport owner), a stream whose 2xx response
    * completed waits until `confirm()` proves its final outbound DATA frame
    * reached the socket before entering `$done`. Standalone socketless
    * sessions leave this `false`.
    */
   public bool $confirmWrite = false;

   // * Data
   /** Our advertised settings (push=false, streams=128, list=16384). */
   public Settings $Local;
   /** The server's settings, applied from its SETTINGS frames. */
   public Settings $Remote;
   /** Response header-block decoding (per-connection dynamic table). */
   public HPACK $HPACK;
   /** @var array<int, Stream> */
   public protected(set) array $Streams = [];

   // * Metadata
   // # Transport
   /** Frames awaiting write — the consumer moves this into the socket output. */
   #[Secret]
   public string $outbox = '';
   /** Partial-frame carry between feeds. */
   #[Secret]
   public string $buffer = '';
   /**
    * Peer-induced bytes queued and possibly still unsent (bounded by
    * `$quota`). The preface, SETTINGS, HEADERS/CONTINUATION, request DATA,
    * RST_STREAM and GOAWAY are not charged: the client, not the peer,
    * decides those.
    */
   public protected(set) int $debt = 0;
   // # Completion & Streaming notifications
   /** @var array<int, array{stream: int, code: int, headerRaw: string, body: string, trailers: array<string,string|array<int,string>>, error: null|Errors, retryable: bool, status: null|string, chunks?: array<int,string>}> */
   #[Secret(['headerRaw', ...HTTP::SECRET_HEADERS], suffixes: ['-bin'])]
   public array $done = [];
   /** @var array<int,true> Streaming stream IDs that received HEADERS or DATA during `feed()`. */
   public private(set) array $updated = [];
   /** @var array<int,true> Open-source stream IDs that received send-window credit during `feed()`. */
   public private(set) array $credited = [];
   /** @var array<int,true> Tracked stream IDs that received peer HEADERS or DATA during `feed()` (for idle-timeout refresh). */
   public private(set) array $progressed = [];
   // # Flow control (connection level)
   /** Send window (peer-replenished). */
   public int $window;
   /** Receive window we granted the peer (RFC 9113 §6.9). */
   public int $supply;
   /** Inbound octets pending replenishment (since our last WINDOW_UPDATE). */
   public int $pending;
   // # Streams
   /** Next odd (locally-initiated) stream id (RFC 9113 §5.1.1). */
   public protected(set) int $next = 1;
   /** Open stream count. */
   public protected(set) int $opened = 0;
   /** Cumulative octets ever appended to `$outbox` over this connection's lifetime. */
   private int $framed = 0;
   /** @var array<int,int> Stream IDs with outbound DATA awaiting transport write confirmation (`streamId => framed offset`). */
   private array $uploading = [];
   /** @var array<int,int> Cumulative DATA padding octets per active stream (populated lazily on `FLAG_PADDED`). */
   private array $padBytes = [];
   /** Spare stream capacity (pool protocol-awareness hook). */
   public int $capacity {
      get => ($this->closing || $this->error !== null || $this->next > 0x7fffffff)
         ? 0
         : max(0, min(self::$streams, $this->Remote->streams) - $this->opened);
   }
   // # Connection state
   /** Peer (server) SETTINGS received (RFC 9113 §3.4). */
   public protected(set) bool $settled = false;
   /** GOAWAY received or sent. */
   public protected(set) bool $closing = false;
   /** Last stream id the peer promised to process (from its GOAWAY). */
   public protected(set) int $goaway = PHP_INT_MAX;
   /** Connection error — set once, the engine is dead afterwards. */
   public protected(set) null|Errors $error = null;
   // # Header block continuation
   /** Stream id awaiting CONTINUATION frames (0 = none). */
   private int $expected = 0;
   /** CONTINUATION frames accumulated for the current header block. */
   private int $continuations = 0;
   /** Accumulated header block fragments. */
   #[Secret]
   private string $fragments = '';
   /** Accumulated compressed HPACK fragment octets for the current header block (when `$wireLimit > 0`). */
   private int $blockBytes = 0;
   /** END_STREAM flag carried by the opening HEADERS frame. */
   private bool $ending = false;


   public function __construct ()
   {
      // * Data
      $Local = new Settings;
      $Local->push = false;
      $Local->streams = self::$streams;
      $Local->list = self::$list;
      $this->Local = $Local;
      $this->Remote = new Settings;
      $this->HPACK = new HPACK($Local->table);

      // * Metadata
      // @ The client preface + our SETTINGS lead every connection (RFC 9113 §3.4)
      $settings = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Local->pack());
      $this->outbox = HTTP2::PREFACE . $settings;
      $this->framed = strlen($this->outbox);
      $this->window = 65535;
      $this->supply = $Local->window;
      $this->pending = 0;
   }

   /**
    * Open a locally-initiated stream: queue HEADERS (+CONTINUATION) and as
    * much of the request body as the send windows and `$outputLimit` admit —
    * the unsent tail is parked in the stream queue and drained by later credit
    * or write readiness.
    *
    * @param array<string, string|array<int, string>> $fields Regular fields, any case (connection-specific ones are stripped; `te: trailers` is permitted);
    *        their `Authorization` and `Cookie` included, they never reach a stack trace.
    * @param string $body Buffered request body (empty when `$source` is true or bodyless).
    * @param bool $streaming Whether response DATA streams into `$Stream->chunks` with consumption-driven stream window replenishment.
    * @param bool $source Whether request DATA will be supplied incrementally via `write()` and closed via `end()`.
    * @param int $queued Bytes already queued on the underlying transport output (for `$outputLimit`).
    * @param bool $tracked Whether peer HEADERS/DATA progress is reported via `$progressed` (e.g. for `$idleTimeout`).
    * @param bool $abortEarly Whether a completed `2xx` response (`END_STREAM`) immediately aborts an open upload with `RST_STREAM(NO_ERROR)`.
    *
    * @return int The stream id, or `0` when no stream can be opened.
    * @throws InvalidArgumentException When method or path is unsafe.
    */
   public function open (
      string $method,
      string $scheme,
      string $authority,
      string $path,
      #[SensitiveParameter] array $fields,
      #[SensitiveParameter] string $body = '',
      bool $streaming = false,
      bool $source = false,
      int $queued = 0,
      bool $tracked = false,
      bool $abortEarly = false
   ): int
   {
      // ? Reject before allocating a stream id or appending HPACK/frame bytes.
      if (Request::check($method, $path) === false) {
         throw new InvalidArgumentException('Invalid HTTP client request-line.');
      }

      // ? No spare capacity, closing handshake or dead connection
      if ($this->capacity <= 0) {
         return 0;
      }

      // ! Header list: pseudo-headers first (RFC 9113 §8.3.1), then regular
      //   fields lowercased, connection-specific ones stripped (§8.2.2)
      $list = [
         [':method', $method],
         [':scheme', $scheme],
         [':authority', $authority],
         [':path', $path]
      ];
      $size = 0;
      foreach ($list as [$name, $value]) {
         $size += strlen($name) + strlen($value) + 32;
      }
      foreach ($fields as $name => $value) {
         $name = strtolower((string) $name);
         // ? Connection-specific fields are forbidden in HTTP/2 (RFC 9113 §8.2.2)
         if (isSet(self::FORBIDDEN[$name])) {
            continue;
         }
         // ? RFC 9113 §8.2.2: `te` is permitted ONLY with the exact value `trailers`
         if ($name === 'te') {
            $values = is_array($value) ? $value : [$value];
            $allowed = true;
            foreach ($values as $each) {
               if (strtolower(trim($each, " \t")) !== 'trailers') {
                  $allowed = false;
                  break;
               }
            }
            if ($allowed && $values !== []) {
               $list[] = ['te', 'trailers'];
               $size += 2 + 8 + 32;
            }
            continue;
         }

         // @@ Multi-value fields become one entry per value (`cookie` included)
         //    RFC 9113 §8.2.1: HTTP/2 field values must not start or end with SP or HTAB
         //    and must not contain CTLs; trim outer OWS (matching HTTP/1.x `Header::apply()`
         //    parity) and reject C0/DEL control bytes fail-closed.
         if (is_array($value)) {
            foreach ($value as $each) {
               $trimmed = trim($each, " \t");
               if (strcspn($trimmed, self::CTL) !== strlen($trimmed)) {
                  throw new InvalidArgumentException('Invalid HTTP/2 header field value.');
               }
               $list[] = [$name, $trimmed];
               $size += strlen($name) + strlen($trimmed) + 32;
            }
         }
         else {
            $trimmed = trim($value, " \t");
            if (strcspn($trimmed, self::CTL) !== strlen($trimmed)) {
               throw new InvalidArgumentException('Invalid HTTP/2 header field value.');
            }
            $list[] = [$name, $trimmed];
            $size += strlen($name) + strlen($trimmed) + 32;
         }
      }

      // ? Peer header-list cap (RFC 9113 §10.5.1) — local failure, nothing
      //   is sent and no stream id is spent
      if ($size > $this->Remote->list) {
         return 0;
      }

      // ? RFC 9113 §5.1.1: 31-bit stream identifier space exhausted
      if ($this->next > 0x7fffffff) {
         return 0;
      }

      // ! Allocate the stream (odd, strictly increasing ids — RFC 9113 §5.1.1)
      $id = $this->next;
      $this->next += 2;
      $this->opened++;

      $Stream = new Stream($id, $this->Remote->window, $this->Local->window);
      if ($method === 'HEAD') {
         $Stream->headless = true;
      }
      if ($streaming) {
         $Stream->streaming = true;
      }
      if ($tracked) {
         $Stream->tracked = true;
      }
      if ($source) {
         $Stream->sourceEnded = false;
      }
      if ($abortEarly) {
         $Stream->abortEarly = true;
      }
      $this->Streams[$id] = $Stream;

      // @ HEADERS (+CONTINUATION when the block exceeds the peer frame size)
      $block = HPACK::encode($list);
      $limit = $this->Remote->frame;
      $flags = HTTP2::FLAG_END_HEADERS;
      if ($body === '' && $source === false) {
         $flags |= HTTP2::FLAG_END_STREAM;
      }

      $length = strlen($block);
      if ($length <= $limit) {
         $this->append(Frame::pack(HTTP2::FRAME_HEADERS, $flags, $id, $block));
      }
      else {
         // @ END_STREAM stays on HEADERS; END_HEADERS moves to the last CONTINUATION
         $this->append(Frame::pack(
            HTTP2::FRAME_HEADERS,
            $flags & ~HTTP2::FLAG_END_HEADERS,
            $id,
            substr($block, 0, $limit)
         ));
         for ($offset = $limit; $offset < $length; $offset += $limit) {
            $this->append(Frame::pack(
               HTTP2::FRAME_CONTINUATION,
               $offset + $limit >= $length ? HTTP2::FLAG_END_HEADERS : 0,
               $id,
               substr($block, $offset, $limit)
            ));
         }
      }

      // @ Body: single-frame fast lane for small buffered bodies; otherwise park tail in queue
      if ($body !== '') {
         $bodyLen = strlen($body);
         if (
            $source === false
            && $bodyLen <= $limit
            && $bodyLen <= $this->window
            && $bodyLen <= $Stream->window
            && ($this->outputLimit === 0 || ($queued + strlen($this->outbox)) < $this->outputLimit)
         ) {
            $this->window -= $bodyLen;
            $Stream->window -= $bodyLen;
            $this->append(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $id, $body));
            $Stream->uploading = true;
            $this->uploading[$id] = $this->framed;
         }
         else {
            $Stream->queue($body);
            $this->drain($id, $Stream, $queued);
         }
      }

      // :
      return $id;
   }

   /**
    * Queue outbound DATA bytes for a streamed request and optionally close the
    * local half-stream (`END_STREAM`).
    *
    * @param int $stream Stream ID opened with `$source = true`.
    * @param string $data Body bytes to send (may be empty when `$end` is true).
    * @param bool $end Whether this closes the request body (`END_STREAM`).
    * @param int $queued Bytes already queued on the transport output.
    *
    * @return bool `false` when the stream is closed or already ended.
    */
   public function write (int $stream, string $data, bool $end = false, int $queued = 0): bool
   {
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream === null || $Stream->sourceEnded) {
         return false;
      }

      if ($data !== '') {
         $Stream->queue($data);
      }
      if ($end) {
         $Stream->sourceEnded = true;
      }

      if ($Stream->remaining > 0) {
         $this->drain($stream, $Stream, $queued);
      }
      else if ($end) {
         $this->append(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, ''));
         $Stream->uploading = true;
         $this->uploading[$stream] = $this->framed;
         if ($Stream->ended && $this->confirmWrite === false) {
            $this->emit($stream, $Stream);
         }
      }

      // :
      return true;
   }

   /**
    * Close the outbound request body (`END_STREAM`) on an open streamed request.
    *
    * @param int $stream Stream ID.
    * @param int $queued Bytes already queued on the transport output.
    *
    * @return bool
    */
   public function end (int $stream, int $queued = 0): bool
   {
      return $this->write($stream, '', true, $queued);
   }

   /**
    * Acknowledge consumed response bytes on a streaming stream, freeing their
    * undelivered cap charge and replenishing the stream-level receive window
    * once pending consumption crosses `$replenish`.
    *
    * @param int $stream Stream ID.
    * @param int $bytes Decoded octets delivered to the caller's `$Sink`.
    * @param null|int $backlog Bytes still queued unsent on the underlying transport output (reconciles `$debt`).
    *
    * @return bool `false` if replenishing tripped `$quota` (`Control Flood`).
    */
   public function acknowledge (int $stream, int $bytes, null|int $backlog = null): bool
   {
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream === null || $bytes <= 0) {
         return true;
      }

      $Stream->undelivered = max(0, $Stream->undelivered - $bytes);

      if ($Stream->ended === false) {
         $Stream->pending += $bytes;
         if ($Stream->pending >= self::$replenish) {
            // @ Reconcile peer-induced debt against what actually remains unsent (transport + outbox)
            if ($backlog !== null) {
               $unsent = max(0, $backlog) + strlen($this->outbox);
               if ($this->debt > $unsent) {
                  $this->debt = $unsent;
               }
            }
            if ($this->answer(Frame::pack(
               HTTP2::FRAME_WINDOW_UPDATE, 0, $stream, pack('N', $Stream->pending)
            )) === false) {
               $this->fail(Errors::EnhanceYourCalm, 'Control Flood');

               return false;
            }
            $Stream->supply += $Stream->pending;
            $Stream->pending = 0;
         }
      }

      // :
      return true;
   }

   /**
    * Drain and return streaming notification maps (`updated`, `credited`, `progressed`) accumulated during `feed()`.
    *
    * @return array{updated: array<int,true>, credited: array<int,true>, progressed: array<int,true>}
    */
   public function collect (): array
   {
      $events = [
         'updated' => $this->updated,
         'credited' => $this->credited,
         'progressed' => $this->progressed,
      ];
      $this->updated = [];
      $this->credited = [];
      $this->progressed = [];

      // :
      return $events;
   }

   /**
    * Drain window-blocked request tails after WINDOW_UPDATE / SETTINGS credit
    * or transport write completion (HCLI-26).
    *
    * @param int $queued Bytes still queued on the underlying transport output.
    * @param bool $track Record upload progress in `$progressed` for tracked streams (inside `feed()`).
    *
    * @return void
    */
   public function pump (int $queued = 0, bool $track = false): void
   {
      // ? Connection send window spent or transport output already at watermark
      if ($this->window <= 0) {
         return;
      }
      if ($this->outputLimit > 0 && ($queued + strlen($this->outbox)) >= $this->outputLimit) {
         return;
      }

      // @@
      foreach ($this->Streams as $id => $Stream) {
         if ($Stream->remaining <= 0 || $Stream->window <= 0) {
            continue;
         }

         $this->drain($id, $Stream, $queued, $track);

         // ? Connection credit or transport output budget spent
         if (
            $this->window <= 0
            || ($this->outputLimit > 0 && ($queued + strlen($this->outbox)) >= $this->outputLimit)
         ) {
            break;
         }
      }
   }

   /**
    * Consume peer bytes: parse frames, update state, queue answers into
    * `$outbox` and move finished streams into `$done`.
    *
    * @param null|int $backlog Bytes the transport still holds unsent; null
    *    keeps the whole debt (nothing is known to have drained).
    *
    * @return bool `false` on a connection error (`$error` set, GOAWAY queued).
    */
   public function feed (string $bytes, null|int $backlog = null): bool
   {
      // ? Dead connection
      if ($this->error !== null) {
         return false;
      }
      // ! Peer-induced bytes still held can never exceed what the transport still holds
      if ($backlog !== null && $this->debt > $backlog) {
         $this->debt = max(0, $backlog);
      }
      if ($backlog !== null && $this->uploading !== []) {
         $this->confirm($backlog);
      }
      $queued = $backlog ?? 0;

      // ! Work buffer: carried partial bytes + this feed
      if ($this->buffer === '') {
         $work = $bytes;
      }
      else {
         $work = "{$this->buffer}{$bytes}";
         $this->buffer = '';
      }
      $length = strlen($work);
      $offset = 0;

      // @@ Frame loop — the 9-octet header parse is inlined on purpose (see
      //    the Frame docblock: decoding allocates no per-frame object)
      while ($length - $offset >= 9) {
         /** @var array{word: int, flags: int, stream: int} $head */
         $head = unpack('Nword/Cflags/Nstream', $work, $offset);
         $type = $head['word'] & 0xff;
         $payload = $head['word'] >> 8;
         $flags = $head['flags'];
         $stream = $head['stream'] & 0x7fffffff;

         // ? Frame larger than our advertised SETTINGS_MAX_FRAME_SIZE
         if ($payload > $this->Local->frame) {
            return $this->fail(Errors::FrameSize);
         }
         // ? Frame payload not fully buffered yet
         if ($length - $offset < 9 + $payload) {
            break;
         }

         $data = $payload === 0 ? '' : substr($work, $offset + 9, $payload);
         $offset += 9 + $payload;

         // ? A header block in progress admits only its own CONTINUATION
         if ($this->expected !== 0 && ($type !== HTTP2::FRAME_CONTINUATION || $stream !== $this->expected)) {
            return $this->fail(Errors::Protocol);
         }
         // ? The server preface is a non-ACK SETTINGS frame (RFC 9113 §3.4)
         if (
            $this->settled === false
            && ($type !== HTTP2::FRAME_SETTINGS || ($flags & HTTP2::FLAG_ACK) !== 0)
         ) {
            return $this->fail(Errors::Protocol);
         }

         switch ($type) {
            case HTTP2::FRAME_DATA:
               // ? DATA on stream 0 or on a stream that never existed — even
               //   ids are server-initiated and we advertise push=false
               if ($stream === 0 || $stream >= $this->next || ($stream & 1) === 0) {
                  return $this->fail(Errors::Protocol);
               }

               // ? Receive flow control, connection level (RFC 9113 §6.9) —
               //   the whole payload counts, padding included, even for
               //   recently-closed or parked-sink streams so one slow sink
               //   never stalls sibling streams on the same connection.
               $this->supply -= $payload;
               if ($this->supply < 0) {
                  return $this->fail(Errors::FlowControl);
               }
               // @ Connection-level replenish on receipt
               $this->pending += $payload;
               if ($this->pending >= self::$replenish) {
                  if ($this->answer(Frame::pack(
                     HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $this->pending)
                  )) === false) {
                     return $this->fail(Errors::EnhanceYourCalm, 'Control Flood');
                  }
                  $this->supply += $this->pending;
                  $this->pending = 0;
               }

               // ? DATA on a recently-closed stream — ignore (flow accounted)
               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream === null) {
                  break;
               }
               // ? DATA before the response head / after END_STREAM
               if ($Stream->headed === false || $Stream->ended) {
                  $this->reset($stream, Errors::Protocol);
                  break;
               }

               // ? Receive flow control, stream level
               $Stream->supply -= $payload;
               if ($Stream->supply < 0) {
                  return $this->fail(Errors::FlowControl);
               }

               // ? Padding stripping
               $padOctets = 0;
               if (($flags & HTTP2::FLAG_PADDED) !== 0) {
                  if ($payload === 0) {
                     return $this->fail(Errors::Protocol);
                  }
                  $padding = ord($data[0]);
                  if ($padding + 1 > $payload) {
                     return $this->fail(Errors::Protocol);
                  }
                  $padOctets = $padding + 1;
                  $data = substr($data, 1, $payload - $padOctets);
               }

               $dataLen = strlen($data);
               $Stream->received += $dataLen;
               // ? Cumulative wire-byte cap (9-octet frame header + full wire payload including padding, before END_STREAM)
               if ($this->wireLimit > 0) {
                  $Stream->wireBytes += 9 + $payload;
                  if ($Stream->wireBytes > $this->wireLimit) {
                     $this->reset($stream, Errors::Cancel, 'Response Too Large');
                     break;
                  }
               }
               // ? Cap cumulative empty / padding-only DATA frames without END_STREAM
               //   proportional to real payload progress (CVE-2019-9518 / non-consecutive Control Flood)
               if (
                  $dataLen === 0
                  && ($flags & HTTP2::FLAG_END_STREAM) === 0
                  && ++$Stream->emptyData > 64 + ($Stream->received >> 14)
               ) {
                  $this->reset($stream, Errors::EnhanceYourCalm, 'Control Flood');
                  break;
               }
               // ? Cap cumulative DATA padding overhead relative to real payload bytes
               if ($padOctets > 0) {
                  $padTotal = ($this->padBytes[$stream] ?? 0) + $padOctets;
                  $this->padBytes[$stream] = $padTotal;
                  $padCap = $Stream->received > (PHP_INT_MAX >> 2)
                     ? PHP_INT_MAX
                     : $Stream->received * 4;
                  if ($padTotal > max(65_536, $padCap)) {
                     $this->reset($stream, Errors::EnhanceYourCalm, 'Control Flood');
                     break;
                  }
               }
               if ($Stream->tracked && ($dataLen > 0 || ($flags & HTTP2::FLAG_END_STREAM) !== 0)) {
                  $this->progressed[$stream] = true;
               }

               if ($Stream->streaming) {
                  // @ Streamed sink: queue chunk without replenishing stream window yet —
                  //   both data and padding octets wait for `acknowledge()` on consumption
                  //   so a paused stream emits zero stream WINDOW_UPDATE frames.
                  if ($dataLen > 0) {
                     $Stream->chunks[] = $data;
                     $Stream->undelivered += $dataLen;
                     $this->updated[$stream] = true;
                  }

                  // ? Per-stream response cap: head + undelivered bytes (or total received when discarding)
                  if (
                     $this->limit > 0
                     && $Stream->headBytes + ($Stream->discarding ? $Stream->received : $Stream->undelivered) > $this->limit
                  ) {
                     $this->reset($stream, Errors::Cancel, 'Response Too Large');
                     break;
                  }

                  // ?: END_STREAM — response complete
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     $this->finish($stream, $Stream);
                     break;
                  }

                  if ($padOctets > 0) {
                     $Stream->pending += $padOctets;
                  }
               }
               else {
                  // @ Buffered mode: accumulate response body whole
                  $Stream->body .= $data;

                  // ? Per-stream response byte cap — local cancel
                  if ($this->limit > 0 && $Stream->headBytes + strlen($Stream->body) > $this->limit) {
                     $this->reset($stream, Errors::Cancel, 'Response Too Large');
                     break;
                  }

                  // ?: END_STREAM — the response is complete
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     $this->finish($stream, $Stream);
                     break;
                  }

                  // @ Stream-level replenish on receipt (buffered)
                  $Stream->pending += $payload;
                  if ($Stream->pending >= self::$replenish) {
                     if ($this->answer(Frame::pack(
                        HTTP2::FRAME_WINDOW_UPDATE, 0, $stream, pack('N', $Stream->pending)
                     )) === false) {
                        return $this->fail(Errors::EnhanceYourCalm, 'Control Flood');
                     }
                     $Stream->supply += $Stream->pending;
                     $Stream->pending = 0;
                  }
               }
               break;

            case HTTP2::FRAME_HEADERS:
               // ? HEADERS on stream 0 (RFC 9113 §6.2)
               if ($stream === 0) {
                  return $this->fail(Errors::Protocol);
               }

               // ? Padding stripping
               if (($flags & HTTP2::FLAG_PADDED) !== 0) {
                  if ($payload === 0) {
                     return $this->fail(Errors::Protocol);
                  }
                  $padding = ord($data[0]);
                  $data = substr($data, 1);
                  if ($padding > strlen($data)) {
                     return $this->fail(Errors::Protocol);
                  }
                  if ($padding > 0) {
                     $data = substr($data, 0, -$padding);
                  }
               }
               // ? Priority field stripping (deprecated — RFC 9113 §5.3)
               if (($flags & HTTP2::FLAG_PRIORITY) !== 0) {
                  if (strlen($data) < 5) {
                     return $this->fail(Errors::FrameSize);
                  }
                  $data = substr($data, 5);
               }

               // ? HEADERS for a stream we never opened — the client never
               //   accepts pushes (Local advertises push=false). Locally
               //   cancelled streams (odd id below $next) still get their
               //   block DECODED (HPACK state) and then discarded.
               if (
                  isSet($this->Streams[$stream]) === false
                  && (($stream & 1) === 0 || $stream >= $this->next)
               ) {
                  return $this->fail(Errors::Protocol);
               }

               // ? Charge full raw HEADERS frame (9-octet header + padding + priority + compressed HPACK)
               if ($this->wireLimit > 0) {
                  $this->blockBytes = strlen($data);
                  if (isSet($this->Streams[$stream])) {
                     $this->Streams[$stream]->wireBytes += 9 + $payload;
                  }
               }

               // !
               $this->continuations = 0;
               $this->ending = ($flags & HTTP2::FLAG_END_STREAM) !== 0;

               // ?: Block complete in one frame?
               if (($flags & HTTP2::FLAG_END_HEADERS) !== 0) {
                  if ($this->resolve($stream, $data) === false) {
                     return false;
                  }
                  break;
               }

               // ? Fail fast before END_HEADERS if raw wire bytes already exceed `$wireLimit`
               //   (keep `$expected` armed so trailing CONTINUATION frames still sync HPACK)
               if (
                  $this->wireLimit > 0
                  && isSet($this->Streams[$stream])
                  && $this->Streams[$stream]->wireBytes > $this->wireLimit
               ) {
                  $this->reset($stream, Errors::Cancel, 'Response Too Large');
               }

               // @ Await CONTINUATION frames
               $this->expected = $stream;
               $this->fragments = $data;
               $this->continuations = 0;
               break;

            case HTTP2::FRAME_CONTINUATION:
               // ? Stray CONTINUATION (no block in progress)
               if ($this->expected === 0) {
                  return $this->fail(Errors::Protocol);
               }

               // ? Per-block CONTINUATION frame count cap (CVE-2024-27316 / H-HCLI-10)
               if (++$this->continuations > self::MAX_CONTINUATIONS) {
                  return $this->fail(Errors::EnhanceYourCalm, 'Too Many Continuation Frames');
               }

               // ? Charge full raw CONTINUATION frame (9-octet header + compressed HPACK fragment)
               if ($this->wireLimit > 0) {
                  $this->blockBytes += $payload;
                  if (isSet($this->Streams[$stream])) {
                     $this->Streams[$stream]->wireBytes += 9 + $payload;
                  }
               }

               $this->fragments .= $data;
               // ? Compressed accumulation cap — CONTINUATION flood guard
               if (strlen($this->fragments) > 2 * self::$list) {
                  return $this->fail(Errors::EnhanceYourCalm);
               }

               // ?: Block complete?
               if (($flags & HTTP2::FLAG_END_HEADERS) !== 0) {
                  $this->expected = 0;
                  $this->continuations = 0;
                  $block = $this->fragments;
                  $this->fragments = '';
                  if ($this->resolve($stream, $block) === false) {
                     return false;
                  }
                  break;
               }

               // ? Fail fast before END_HEADERS if raw wire bytes already exceed `$wireLimit`
               //   (keep `$expected` armed so trailing CONTINUATION frames still sync HPACK)
               if (
                  $this->wireLimit > 0
                  && isSet($this->Streams[$stream])
                  && $this->Streams[$stream]->wireBytes > $this->wireLimit
               ) {
                  $this->reset($stream, Errors::Cancel, 'Response Too Large');
               }
               break;

            case HTTP2::FRAME_SETTINGS:
               if ($stream !== 0) {
                  return $this->fail(Errors::Protocol);
               }
               // ?: Peer acknowledged our settings
               if (($flags & HTTP2::FLAG_ACK) !== 0) {
                  if ($payload !== 0) {
                     return $this->fail(Errors::FrameSize);
                  }
                  break;
               }

               // @ Apply, adjusting every open send window by the
               //   INITIAL_WINDOW_SIZE delta (RFC 9113 §6.9.2)
               $window = $this->Remote->window;
               $error = $this->Remote->parse($data);
               if ($error !== null) {
                  return $this->fail($error);
               }
               $delta = $this->Remote->window - $window;
               $candidates = [];
               if ($delta !== 0) {
                  foreach ($this->Streams as $id => $Stream) {
                     $wasBlocked = $this->window <= 0 || $Stream->window <= 0;
                     $hadRemaining = $Stream->remaining > 0;
                     $Stream->window += $delta;
                     // ? The delta may not push a window past 2^31-1
                     //   (RFC 9113 §6.9.2 — connection error)
                     if ($Stream->window > 2147483647) {
                        return $this->fail(Errors::FlowControl);
                     }
                     if ($delta < 0 && $Stream->window <= 0) {
                        unset($this->credited[$id]);
                     }
                     else if ($delta > 0 && $Stream->sourceEnded === false) {
                        $candidates[$id] = [$wasBlocked, $hadRemaining];
                     }
                  }
               }
               $this->settled = true;

               if ($this->answer(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0)) === false) {
                  return $this->fail(Errors::EnhanceYourCalm, 'Control Flood');
               }

               // @ Grown windows may unblock parked request tails
               $this->pump($queued, track: true);

               foreach ($candidates as $id => [$wasBlocked, $hadRemaining]) {
                  $Stream = $this->Streams[$id] ?? null;
                  if ($Stream === null || $Stream->sourceEnded) {
                     continue;
                  }
                  if (
                     ($wasBlocked && $this->window > 0 && $Stream->window > 0 && $Stream->remaining === 0)
                     || ($hadRemaining && $Stream->remaining === 0)
                  ) {
                     $this->credited[$id] = true;
                  }
               }
               break;

            case HTTP2::FRAME_PING:
               if ($stream !== 0) {
                  return $this->fail(Errors::Protocol);
               }
               if ($payload !== 8) {
                  return $this->fail(Errors::FrameSize);
               }
               // ?: Answer non-ACK pings with the same opaque payload
               if (($flags & HTTP2::FLAG_ACK) === 0) {
                  if ($this->answer(Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, $data)) === false) {
                     return $this->fail(Errors::EnhanceYourCalm, 'Control Flood');
                  }
               }
               break;

            case HTTP2::FRAME_WINDOW_UPDATE:
               if ($payload !== 4) {
                  return $this->fail(Errors::FrameSize);
               }
               /** @var array{1: int} $update */
               $update = unpack('N', $data);
               $increment = $update[1] & 0x7fffffff;
               // ? Zero increment is a protocol error (RFC 9113 §6.9)
               if ($increment === 0) {
                  if ($stream === 0) {
                     return $this->fail(Errors::Protocol);
                  }
                  $this->reset($stream, Errors::Protocol);
                  break;
               }

               // ?: Connection-level credit
               if ($stream === 0) {
                  $wasConnBlocked = $this->window <= 0;
                  $this->window += $increment;
                  // ? Window overflow (RFC 9113 §6.9.1)
                  if ($this->window > 2147483647) {
                     return $this->fail(Errors::FlowControl);
                  }
                  $candidates = [];
                  foreach ($this->Streams as $id => $OpenStream) {
                     if ($OpenStream->sourceEnded === false) {
                        $candidates[$id] = [
                           $wasConnBlocked || $OpenStream->window <= 0,
                           $OpenStream->remaining > 0
                        ];
                     }
                  }
                  $this->pump($queued, track: true);
                  foreach ($candidates as $id => [$wasBlocked, $hadRemaining]) {
                     $OpenStream = $this->Streams[$id] ?? null;
                     if ($OpenStream === null || $OpenStream->sourceEnded) {
                        continue;
                     }
                     if (
                        ($wasBlocked && $this->window > 0 && $OpenStream->window > 0 && $OpenStream->remaining === 0)
                        || ($hadRemaining && $OpenStream->remaining === 0)
                     ) {
                        $this->credited[$id] = true;
                     }
                  }
                  break;
               }

               // ? WINDOW_UPDATE on a closed / untracked stream — ignore
               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream === null) {
                  break;
               }

               $wasBlocked = $this->window <= 0 || $Stream->window <= 0;
               $hadRemaining = $Stream->remaining > 0;
               $Stream->window += $increment;
               if ($Stream->window > 2147483647) {
                  $this->reset($stream, Errors::FlowControl);
                  break;
               }
               $this->pump($queued, track: true);
               $Stream = $this->Streams[$stream] ?? null;
               if (
                  $Stream !== null
                  && $Stream->sourceEnded === false
                  && (
                     ($wasBlocked && $this->window > 0 && $Stream->window > 0 && $Stream->remaining === 0)
                     || ($hadRemaining && $Stream->remaining === 0)
                  )
               ) {
                  $this->credited[$stream] = true;
               }
               break;

            case HTTP2::FRAME_RST_STREAM:
               if ($stream === 0) {
                  return $this->fail(Errors::Protocol);
               }
               if ($payload !== 4) {
                  return $this->fail(Errors::FrameSize);
               }

               // ? RST_STREAM on an untracked stream — ignore
               $Stream = $this->Streams[$stream] ?? null;
               if ($Stream === null) {
                  break;
               }

               /** @var array{1: int} $reason */
               $reason = unpack('N', $data);
               $code = $reason[1];
               // @ RFC 9113 §8.1: RST_STREAM(NO_ERROR) after a complete response
               //   aborts only the remaining request body — deliver the response
               if ($Stream->ended && $code === Errors::None->value) {
                  $Stream->clear();
                  $Stream->sourceEnded = true;
                  $Stream->uploading = false;
                  $this->emit($stream, $Stream);
                  break;
               }
               // @ REFUSED_STREAM guarantees no processing — retryable (§8.7)
               $Stream->clear();
               $this->done[$stream] = [
                  'stream' => $stream,
                  'code' => $Stream->code,
                  'headerRaw' => $Stream->head,
                  'body' => $Stream->body,
                  'trailers' => $Stream->trailers,
                  'error' => Errors::tryFrom($code) ?? Errors::Internal,
                  'retryable' => $code === Errors::RefusedStream->value,
                  'status' => null
               ];
               unset($this->Streams[$stream], $this->uploading[$stream]);
               if ($this->padBytes !== []) {
                  unset($this->padBytes[$stream]);
               }
               if ($this->updated !== []) {
                  unset($this->updated[$stream]);
               }
               if ($this->credited !== []) {
                  unset($this->credited[$stream]);
               }
               if ($this->progressed !== []) {
                  unset($this->progressed[$stream]);
               }
               $this->opened--;
               break;

            case HTTP2::FRAME_GOAWAY:
               if ($stream !== 0) {
                  return $this->fail(Errors::Protocol);
               }
               // ? Last-Stream-ID + Error Code are mandatory (RFC 9113 §6.8)
               if ($payload < 8) {
                  return $this->fail(Errors::FrameSize);
               }

               /** @var array{1: int} $last */
               $last = unpack('N', $data);
               $this->closing = true;
               $this->goaway = $last[1] & 0x7fffffff;

               // @ Streams above the peer's last processed id were never
               //   acted upon (RFC 9113 §6.8) — safe to retry elsewhere
               foreach ($this->Streams as $id => $Stream) {
                  if ($id > $this->goaway) {
                     if ($Stream->ended) {
                        $Stream->clear();
                        $Stream->sourceEnded = true;
                        $Stream->uploading = false;
                        $this->emit($id, $Stream);
                        continue;
                     }
                     $Stream->clear();
                     $this->done[$id] = [
                        'stream' => $id,
                        'code' => 0,
                        'headerRaw' => '',
                        'body' => '',
                        'trailers' => [],
                        'error' => Errors::RefusedStream,
                        'retryable' => true,
                        'status' => null
                     ];
                     unset($this->Streams[$id], $this->uploading[$id], $this->updated[$id], $this->credited[$id], $this->progressed[$id]);
                     if ($this->padBytes !== []) {
                        unset($this->padBytes[$id]);
                     }
                     $this->opened--;
                  }
               }
               break;

            case HTTP2::FRAME_PUSH_PROMISE:
               // ? We advertise SETTINGS_ENABLE_PUSH=0 (RFC 9113 §6.6)
               return $this->fail(Errors::Protocol);

            default:
               // @ Unknown frame types must be ignored (RFC 9113 §4.1)
         }
      }

      // @ Stash any partial frame for the next feed
      if ($offset < $length) {
         $this->buffer = substr($work, $offset);
      }

      // :
      return true;
   }

   /**
    * Cancel a stream locally (timeout / response cap / caller cancel): queue
    * RST_STREAM and fail the stream with a non-retryable completion record.
    * Connection-level flow-control state (`$supply`, `$pending`) stays whole.
    *
    * @param int $stream The stream to cancel.
    * @param Errors $error The RST_STREAM error code sent to the peer.
    * @param null|string $status The failure the caller reports for it (e.g. `'Response Too Large'`);
    *   null reports the stream error itself.
    */
   public function reset (int $stream, Errors $error, null|string $status = null): void
   {
      // ? Unknown / already-released stream
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream === null) {
         return;
      }

      // @ Tell the peer, then fail the stream locally
      $this->append(Frame::pack(
         HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', $error->value)
      ));

      $Stream->clear();
      $this->done[$stream] = [
         'stream' => $stream,
         'code' => $Stream->code,
         'headerRaw' => $Stream->head,
         'body' => $Stream->body,
         'trailers' => $Stream->trailers,
         'error' => $error,
         'retryable' => false,
         'status' => $status
      ];
      unset($this->Streams[$stream], $this->uploading[$stream]);
      if ($this->padBytes !== []) {
         unset($this->padBytes[$stream]);
      }
      if ($this->updated !== []) {
         unset($this->updated[$stream]);
      }
      if ($this->credited !== []) {
         unset($this->credited[$stream]);
      }
      if ($this->progressed !== []) {
         unset($this->progressed[$stream]);
      }
      $this->opened--;
   }

   /**
    * Confirm per-stream outbound frames that have already left the transport
    * write buffer (`$framed - $pending - strlen($outbox)`). Clears upload flags
    * for confirmed streams and emits any half-closed (remote) streams whose
    * local request body is now complete, without waiting on sibling streams.
    *
    * @param int $pending Unsent octets still held by the underlying transport output.
    *
    * @return array<int,true> Stream IDs whose outbound DATA just reached the socket.
    */
   public function confirm (int $pending = 0): array
   {
      if ($this->uploading === []) {
         return [];
      }

      $written = $this->framed - max(0, $pending) - strlen($this->outbox);
      $uploaded = [];
      foreach ($this->uploading as $id => $offset) {
         if ($written < $offset) {
            continue;
         }
         unset($this->uploading[$id]);

         $Stream = $this->Streams[$id] ?? null;
         if ($Stream === null) {
            continue;
         }
         $Stream->uploading = false;
         $uploaded[$id] = true;

         if ($Stream->ended && $Stream->remaining === 0 && $Stream->sourceEnded) {
            $this->emit($id, $Stream);
         }
      }

      // :
      return $uploaded;
   }

   /**
    * Complete a half-closed (remote) stream whose remaining request body is
    * abandoned (stalled `$Source` or peer connection close), optionally
    * queuing `RST_STREAM(NO_ERROR)` to tell the peer (RFC 9113 §8.1).
    *
    * @param int $stream Stream ID.
    * @param bool $reset Whether to queue `RST_STREAM(NO_ERROR)` into `$outbox`.
    *
    * @return bool `true` when the stream had a complete response and was emitted into `$done`.
    */
   public function abandon (int $stream, bool $reset = true): bool
   {
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream === null || $Stream->ended === false) {
         return false;
      }

      if ($reset && ($Stream->remaining > 0 || $Stream->sourceEnded === false || $Stream->uploading)) {
         $this->append(Frame::pack(
            HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::None->value)
         ));
      }

      $Stream->clear();
      $Stream->sourceEnded = true;
      $Stream->uploading = false;
      $this->emit($stream, $Stream);

      // :
      return true;
   }

   /**
    * Graceful local shutdown: queue GOAWAY(None) and stop opening streams;
    * in-flight streams may still complete.
    */
   public function close (): void
   {
      // ? Already closing or dead
      if ($this->closing) {
         return;
      }

      // @ The client never accepts pushes, so the last peer-initiated
      //   stream id is always 0 (RFC 9113 §6.8)
      $this->append(Frame::pack(
         HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, Errors::None->value)
      ));
      $this->closing = true;
   }

   // ---

   /**
    * Resolve a complete inbound header block: decode HPACK, then apply the
    * response head / interim / trailers rules (RFC 9113 §8.3.2 / §8.1).
    *
    * @return bool `false` on a connection error (`fail()` already ran).
    */
   private function resolve (int $stream, string $block): bool
   {
      $blockBytes = $this->blockBytes;
      $this->blockBytes = 0;

      // @ HPACK decompression is connection state — failures are fatal
      $fields = $this->HPACK->decode($block, self::$list);
      if ($fields === null) {
         return $this->fail(Errors::Compression);
      }

      // ? Locally cancelled stream (reset between HEADERS and END_HEADERS,
      //   or a response racing a local RST) — the block was decoded to keep
      //   the HPACK dynamic table in sync; its content is discarded
      $Stream = $this->Streams[$stream] ?? null;
      if ($Stream === null) {
         return true;
      }

      // ? Advisory decoded header-list cap exceeded (SETTINGS_MAX_HEADER_LIST_SIZE,
      //   RFC 9113 §10.5.1): HPACK kept the dynamic table synchronized; reset
      //   ONLY this stream so healthy sibling streams survive on the connection.
      if ($this->HPACK->overflow) {
         $this->reset($stream, Errors::Cancel, 'Response Headers Too Large');
         return true;
      }

      // ?: Trailers — HEADERS on an already-headed stream (RFC 9113 §8.1)
      if ($Stream->headed) {
         // ? Already received END_STREAM, or trailers without END_STREAM
         if ($Stream->ended || $this->ending === false) {
            $this->reset($stream, Errors::Protocol);
            return true;
         }

         $trailers = [];
         $trailerBytes = 0;
         foreach ($fields as [$name, $value]) {
            // ? No empty names, no pseudo-headers, lowercase token only, no forbidden framing fields
            $nameLen = strlen($name);
            if (
               $nameLen === 0
               || $name[0] === ':'
               || strspn($name, self::TCHAR_LOWER) !== $nameLen
               || isSet(self::FORBIDDEN_TRAILERS[$name])
            ) {
               $this->reset($stream, Errors::Protocol);
               return true;
            }
            // ? No C0/DEL control octets in trailer values (HTAB allowed)
            if (strcspn($value, self::CTL) !== strlen($value)) {
               $this->reset($stream, Errors::Protocol);
               return true;
            }

            // ! Charge raw value octets before OWS trim so padded trailers cannot bypass small caps
            $trailerBytes += $nameLen + strlen($value) + 4;
            $value = trim($value, " \t");

            if (isSet($trailers[$name])) {
               if (is_string($trailers[$name])) {
                  $trailers[$name] = [$trailers[$name]];
               }
               $trailers[$name][] = $value;
            }
            else {
               $trailers[$name] = $value;
            }
         }

         $Stream->headBytes += $trailerBytes;
         if ($this->wireLimit > 0) {
            $Stream->wireBytes += max(0, $trailerBytes - $blockBytes);
         }
         if (
            (
               $this->limit > 0
               && $Stream->headBytes + (
                  $Stream->streaming
                     ? ($Stream->discarding ? $Stream->received : $Stream->undelivered)
                     : strlen($Stream->body)
               ) > $this->limit
            )
            || ($this->wireLimit > 0 && $Stream->wireBytes > $this->wireLimit)
         ) {
            $this->reset($stream, Errors::Cancel, 'Response Too Large');
            return true;
         }

         $Stream->trailers = $trailers;
         $this->finish($stream, $Stream);
         return true;
      }

      // @ Response head (RFC 9113 §8.3.2): `:status` alone, digits only,
      //   never after a regular field
      $code = null;
      $regular = false;
      $head = '';
      $size = null;

      foreach ($fields as [$name, $value]) {
         if ($name === '') {
            $this->reset($stream, Errors::Protocol);
            return true;
         }

         // ? Field values must not smuggle line breaks into the synthesized
         //   head (RFC 9113 §8.2.1 — CR/LF/NUL are never valid)
         if (strpbrk("{$name}{$value}", "\r\n\0") !== false) {
            $this->reset($stream, Errors::Protocol);
            return true;
         }

         if ($name[0] === ':') {
            // ? Request/unknown pseudo-headers, duplicates, non-digit codes
            //   and pseudo-headers after a regular field are all malformed
            if ($regular || $name !== ':status' || $code !== null || ctype_digit($value) === false) {
               $this->reset($stream, Errors::Protocol);
               return true;
            }
            $code = (int) $value;
            continue;
         }

         $regular = true;

         if ($name === 'content-length') {
            // ? Digit-only; multiple different declarations are malformed
            if (ctype_digit($value) === false || ($size !== null && $size !== (int) $value)) {
               $this->reset($stream, Errors::Protocol);
               return true;
            }
            $size = (int) $value;
         }

         // @ Synthesize the head (multi-values stay as separate lines)
         $head .= "$name: $value\r\n";
      }

      // ? `:status` is mandatory (RFC 9113 §8.3.2)
      if ($code === null) {
         $this->reset($stream, Errors::Protocol);
         return true;
      }

      // ?: 1xx interim head — bounded by count and charged to `$limit` (H-HCLI-5)
      if ($code >= 100 && $code <= 199) {
         // ? An interim response cannot end the stream
         if ($this->ending) {
            $this->reset($stream, Errors::Protocol);
            return true;
         }
         if ($this->interimLimit > 0 && ++$Stream->interims > $this->interimLimit) {
            $this->reset($stream, Errors::Cancel, 'Invalid Response');
            return true;
         }
         // ! Charge `:status: 1xx\r\n` (14 octets) + regular header lines so empty
         //   `:status 103` bursts cannot bypass `maxResponseBytes`
         $addedHeadBytes = strlen($head) + 14;
         $Stream->headBytes += $addedHeadBytes;
         if ($this->wireLimit > 0) {
            $Stream->wireBytes += max(0, $addedHeadBytes - $blockBytes);
         }
         if (
            ($this->limit > 0 && $Stream->headBytes > $this->limit)
            || ($this->wireLimit > 0 && $Stream->wireBytes > $this->wireLimit)
         ) {
            $this->reset($stream, Errors::Cancel, 'Response Too Large');
            return true;
         }
         if ($Stream->tracked) {
            $this->progressed[$stream] = true;
         }

         return true;
      }

      // @ Final head — charge status digits (3 octets) + regular header lines (HCLI-27)
      $addedHeadBytes = strlen($head) + 3;
      $Stream->headBytes += $addedHeadBytes;
      if ($this->wireLimit > 0) {
         $Stream->wireBytes += max(0, $addedHeadBytes - $blockBytes);
      }
      if (
         ($this->limit > 0 && $Stream->headBytes > $this->limit)
         || ($this->wireLimit > 0 && $Stream->wireBytes > $this->wireLimit)
      ) {
         $this->reset($stream, Errors::Cancel, 'Response Too Large');
         return true;
      }
      // ? Fail fast when declared content-length + head exceeds `$limit` (buffered) or `$wireLimit` (any mode)
      if (
         $size !== null
         && $Stream->headless === false
         && $code !== 204
         && $code !== 304
         && (
            ($Stream->streaming === false && $this->limit > 0 && $size > $this->limit - $Stream->headBytes)
            || ($this->wireLimit > 0 && $size > $this->wireLimit - $Stream->wireBytes)
         )
      ) {
         $this->reset($stream, Errors::Cancel, 'Response Too Large');
         return true;
      }

      $Stream->code = $code;
      $Stream->head = $head;
      $Stream->length = $size;
      $Stream->headed = true;

      if ($Stream->streaming || $Stream->sourceEnded === false) {
         $this->updated[$stream] = true;
      }
      if ($Stream->tracked) {
         $this->progressed[$stream] = true;
      }
      if ($Stream->sourceEnded === false) {
         $this->credited[$stream] = true;
      }

      // ?: END_STREAM on HEADERS — the response is complete
      if ($this->ending) {
         $this->finish($stream, $Stream);
      }

      // :
      return true;
   }

   /**
    * Finish a stream (END_STREAM via DATA or HEADERS): verify the declared
    * content-length and move the completion record into `$done`.
    */
   private function finish (int $stream, Stream $Stream): void
   {
      $Stream->ended = true;

      // ? Declared content-length must match the received body (RFC 9113
      //   §8.1.1) — HEAD responses and 204/304 heads describe a body that
      //   is deliberately not transferred. Validate before RST_STREAM(NO_ERROR)
      //   so an early response with a CL mismatch emits only PROTOCOL_ERROR.
      if (
         $Stream->length !== null
         && $Stream->length !== $Stream->received
         && $Stream->headless === false
         && $Stream->code !== 204
         && $Stream->code !== 304
      ) {
         $this->reset($stream, Errors::Protocol);
         return;
      }

      // ? The response completed while the request body tail, open source or
      //   unflushed DATA frame was still in progress (RFC 9113 §8.1):
      //   - 3xx/4xx/5xx+ or opt-in `$abortEarly`: stop uploading now and notify
      //     the peer with RST_STREAM(NO_ERROR) when the request body is still open
      //   - 2xx (default): stay half-closed (remote) until the full request body
      //     finishes writing (or the peer sends RST_STREAM(NO_ERROR) / closes)
      $bodyOpen = $Stream->remaining > 0 || $Stream->sourceEnded === false;
      if ($bodyOpen || ($this->confirmWrite && $Stream->uploading)) {
         if ($Stream->code >= 300 || $Stream->abortEarly) {
            $Stream->clear();
            $Stream->sourceEnded = true;
            $Stream->uploading = false;
            if ($bodyOpen) {
               $this->append(Frame::pack(
                  HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', Errors::None->value)
               ));
            }
         }
         else {
            if ($Stream->sourceEnded === false) {
               $this->updated[$stream] = true;
            }
            return;
         }
      }

      $this->emit($stream, $Stream);
   }

   /**
    * Move a completed stream into `$done` and remove it from active tracking.
    */
   private function emit (int $stream, Stream $Stream): void
   {
      // @ Completion record
      $record = [
         'stream' => $stream,
         'code' => $Stream->code,
         'headerRaw' => $Stream->head,
         'body' => $Stream->body,
         'trailers' => $Stream->trailers,
         'error' => null,
         'retryable' => false,
         'status' => null,
      ];
      if ($Stream->streaming && $Stream->chunks !== []) {
         $record['chunks'] = $Stream->chunks;
      }
      $this->done[$stream] = $record;
      unset($this->Streams[$stream], $this->uploading[$stream]);
      if ($this->padBytes !== []) {
         unset($this->padBytes[$stream]);
      }
      if ($this->updated !== []) {
         unset($this->updated[$stream]);
      }
      if ($this->credited !== []) {
         unset($this->credited[$stream]);
      }
      if ($this->progressed !== []) {
         unset($this->progressed[$stream]);
      }
      $this->opened--;
   }

   /**
    * Append packed frame bytes to `$outbox` and advance the cumulative `$framed` counter.
    */
   private function append (string $bytes): void
   {
      $this->outbox .= $bytes;
      $this->framed += strlen($bytes);
   }

   /**
    * Drain one stream's parked request tail into DATA frames bounded by
    * the connection + stream send windows, peer frame size and `$outputLimit`;
    * END_STREAM rides the frame that empties the queue once the source ended.
    */
   private function drain (int $id, Stream $Stream, int $queued = 0, bool $track = false): void
   {
      // !
      $limit = $this->Remote->frame;
      $sent = 0;

      // @@ Drain by offset across passes (HCLI-26) and yield once transport backlog hits outputLimit
      while (($left = $Stream->remaining) > 0 && $this->window > 0 && $Stream->window > 0) {
         if ($this->outputLimit > 0 && ($queued + strlen($this->outbox)) >= $this->outputLimit) {
            break;
         }

         $send = max(1, min($this->window, $Stream->window, $limit, $left));
         $payload = $Stream->slice($send);
         $left -= $send;
         $this->window -= $send;
         $Stream->window -= $send;
         $sent += $send;

         $this->append(Frame::pack(
            HTTP2::FRAME_DATA,
            ($left === 0 && $Stream->sourceEnded) ? HTTP2::FLAG_END_STREAM : 0,
            $id,
            $payload
         ));
      }

      if ($sent > 0) {
         $Stream->uploading = true;
         $this->uploading[$id] = $this->framed;
         if ($track && $Stream->tracked) {
            $this->progressed[$id] = true;
         }
         if (
            $Stream->ended
            && $left === 0
            && $Stream->sourceEnded
            && $this->confirmWrite === false
         ) {
            $this->emit($id, $Stream);
         }
      }
   }

   /**
    * Queue one peer-induced frame, charged to `$debt`.
    *
    * @return bool `false` past `$quota` — the frame is not queued.
    */
   private function answer (string $frame): bool
   {
      $this->debt += strlen($frame);

      // ? A peer that keeps forcing answers it never reads
      if ($this->quota > 0 && $this->debt > $this->quota) {
         return false;
      }

      $this->append($frame);

      // :
      return true;
   }

   /**
    * Connection error: queue GOAWAY, fail every in-flight stream and kill
    * the engine (`$error` set — every later `feed()` returns `false`).
    *
    * @param null|string $status A deterministic outcome for the failed
    *    streams (never retried); null keeps the h2 error as the status.
    */
   private function fail (Errors $error, null|string $status = null): false
   {
      // @ The client never accepts pushes, so the last peer-initiated
      //   stream id is always 0 (RFC 9113 §6.8)
      $this->append(Frame::pack(
         HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, $error->value)
      ));

      $this->error = $error;
      $this->closing = true;
      $this->buffer = '';
      $this->expected = 0;
      $this->continuations = 0;
      $this->fragments = '';
      $this->updated = [];
      $this->credited = [];
      $this->progressed = [];

      // @ Fail every in-flight stream — one the server never started answering may
      //   be sent again on another connection if its method allows it: the server
      //   may have processed it, and the caller decides
      foreach ($this->Streams as $id => $Stream) {
         $Stream->clear();
         $this->done[$id] = [
            'stream' => $id,
            'code' => $Stream->code,
            'headerRaw' => $Stream->head,
            'body' => $Stream->body,
            'trailers' => $Stream->trailers,
            'error' => $error,
            'retryable' => $status === null && $Stream->headed === false,
            'status' => $status
         ];
      }
      $this->Streams = [];
      $this->opened = 0;
      $this->uploading = [];
      $this->padBytes = [];

      // :
      return false;
   }
}
