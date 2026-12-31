<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;


use const PHP_INT_MAX;
use function array_search;
use function array_splice;
use function ceil;
use function count;
use function dechex;
use function explode;
use function is_finite;
use function is_string;
use function json_encode;
use function max;
use function pack;
use function strcasecmp;
use function strlen;
use function time;
use function trim;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Timer;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP\Server\SSE as Encoder;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Streaming;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;


/**
 * Server-Sent Events stream (`$Response->SSE`).
 *
 * `open()` writes the `text/event-stream` head out-of-band, marks the
 * Response deferred (releasing it from the normal encode pipeline) and
 * keeps the transport open for push: events go out via `send()`/`ping()`,
 * a supervisor drives the heartbeat/tick cadence, and the stream ends with
 * `close()` — or `disconnect()` teardown on any transport loss.
 *
 * When the worker's event loop offers recurring timers
 * (`Bootgly\ACI\Events\Repeating`) the `Tick` runs on a loop timer of its
 * own, every interval — which may be a fraction of a second — and the
 * supervisor on another one. Both timers are registered with a slack of
 * 1/16 of their period, so the streams of a worker that share a period come
 * due on 16 shared instants instead of waking the loop one by one: a first
 * run is up to that much late, never early. On a loop without them both
 * share one static `Timer`, in whole seconds — a fractional interval is
 * rounded up.
 *
 * HTTP/1.1 hijacks the dedicated connection (chunked framing, guarded by
 * `Decoder_Streaming`); HTTP/2 sustains its stream (DATA frames bounded by
 * the RFC 9113 send windows) while the connection keeps serving others.
 */
class SSE extends Resource implements Disconnecting
{
   /**
    * The share of a loop timer's period its first run may be late, so that
    * the timers of every stream of the worker fall on at most this many
    * instants per period.
    */
   private const int PHASES = 16;

   // * Config
   /**
    * Seconds of write silence before a keep-alive comment; `0` disables.
    */
   public int $heartbeat = 15;
   /**
    * Client reconnection delay in milliseconds, sent once right after
    * `open()` as a `retry:` field; `0` omits it.
    */
   public int $retry = 0;

   // * Data
   /**
    * `Last-Event-ID` request header — the client's resume point.
    */
   public private(set) string $last = '';

   // * Metadata
   public private(set) bool $opened = false;
   public private(set) bool $closed = false {
      get => $this->closed || ($this->Writer !== null && $this->Writer->closed);
   }
   // @ Producer detached by close() while HTTP/2 backlog bytes are still
   //   parked — the supervisor survives as a drain watchdog until pump()
   //   emits the END_STREAM tail or the stall deadline resets the stream
   private bool $draining = false;
   private null|Response $Response = null;
   // ! The request bound to this stream — restored as `WPI->Request` around
   //   `Tick` and `Close` hooks so callbacks never read another client's
   //   ambient request (`RSRC-21`). Released on `disconnect()` / `clean()`.
   private null|Request $Request = null;
   // ! Low-level streaming writer active inside `SSE::stream()`.
   private null|Writer $Writer = null;
   // ! Optional heartbeat timer owned by `SSE::stream()`, always cancelled in `finally`.
   private null|Repeating $PulseLoop = null;
   private int $pulseTimer = 0;
   // ! The response once clean() let it go — its deferred job ended without
   //   this stream opening — held weakly: the response owns this instance, so
   //   the strong edge was a cycle only the collector could break.
   /** @var null|WeakReference<Response> */
   private null|WeakReference $Reference = null;
   private null|Exchange $Exchange = null;
   private null|Cancellation $Cancellation = null;
   private null|Connection $Connection = null;
   private string $protocol = '';
   private string $method = '';
   // # HTTP/2
   private null|Decoder_HTTP2 $H2 = null;
   private null|Stream $Stream = null;
   /** @var null|Closure(Decoder_HTTP2, bool, bool, int): void */
   private static null|Closure $ParkHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int): int */
   private static null|Closure $TakeHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int, int): void */
   private static null|Closure $SettleEarlyHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int): void */
   private static null|Closure $DropHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2): bool */
   private static null|Closure $CurbHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, string): void */
   private static null|Closure $CancelHTTP2 = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $Settle = null;
   private static bool $hasPendingResponses = false;
   /** @var null|Closure(object): bool */
   private static null|Closure $HasPending = null;
   private int $stream = 0;
   // # Supervisor
   private int $timer = 0;
   // @ The loop that owns the timers; null while the static Timer does
   private null|Repeating $Loop = null;
   // @ The Tick's own loop timer; zero under the static Timer, where the
   //   Tick shares the supervisor's and `$ticked` (wall-clock second of its
   //   last run) tells when it is due
   private int $ticker = 0;
   private float $interval = 0.0;
   private int $ticked = 0;
   private int $wrote = 0;
   private null|Closure $Tick = null;
   private null|Closure $Close = null;


   public function __construct (Response $Response)
   {
      parent::__construct();

      // * Metadata
      $this->Response = $Response;
   }

   /**
    * Bind the per-request transport context (called by the Response when
    * the resource mounts).
    */
   public function bind (
      null|Packages $Package,
      null|Request $Request,
      null|Response $Owner = null,
   ): static
   {
      // ! Follow the response this resource now belongs to. `Resources::fork()`
      //   drops definition-backed names so they are rebuilt against the forked
      //   Response, but CARRIES user-mounted instances, which would otherwise
      //   keep pointing at the response that mounted them — while `defer()`
      //   opens the scheduler generation on the clone. Without this the two
      //   mount styles behave differently for identical user code.
      if ($Owner !== null) {
         $this->Response = $Owner;
         $this->Reference = null;
      }

      // ! Transport
      $this->Connection = $Package?->Connection;
      // ! Prefer the owning Response snapshot. Active Request aliases are
      //   removed at terminal completion, while a retained Response must keep
      //   enough tombstone state to reject a late SSE head on a reused socket.
      $Response = $this->Response ?? $this->Reference?->get();
      $this->Exchange = $Response === null
         ? null
         : Exchange::fetch($Response);
      $this->Exchange ??= $Request === null ? null : Exchange::fetch($Request);
      // @ Ordinary clones inside deferred work carry the exact scheduler
      //   generation on the Response, not necessarily on their cloned Request.
      $this->Cancellation = $Response === null
         ? null
         : Cancellation::fetch($Response);
      $this->Cancellation ??= $Request === null
         ? null
         : Cancellation::fetch($Request);

      // ! Request context
      if ($Request !== null) {
         $this->Request = $Request;
         $this->protocol = $Request->protocol;
         $this->method = $Request->method;
         $this->stream = $Request->stream;

         $last = $Request->headers['last-event-id'] ?? '';
         $this->last = is_string($last) ? $last : '';
      }

      // # HTTP/2 stream
      if ($this->stream !== 0 && $Package?->decoded instanceof Decoder_HTTP2) {
         $this->H2 = $Package->decoded;
         $this->Stream = $this->H2->Streams[$this->stream] ?? null;
      }

      // :
      return $this;
   }

   /**
    * Let the response go when the deferred job it served ends.
    *
    * Reached from `Resources::release()` — or from `Resources::fetch()`, for
    * an instance built after it: this instance stays mounted and keeps
    * answering for the same response, held weakly from here on, for as long
    * as that response lives. A stream that opened already let it go.
    */
   public function clean (): void
   {
      if ($this->opened === false || $this->closed) {
         $this->Request = null;
      }
      else {
         $this->Request?->scrub();
      }

      $Response = $this->Response;

      // ? Never bound, already released, or an open stream let it go
      if ($Response === null) {
         return;
      }

      $this->Reference = (isSet(HTTP_Server_CLI::$Response) && $Response === HTTP_Server_CLI::$Response)
         ? null
         : WeakReference::create($Response);
      $this->Response = null;
   }

   /**
    * Open the event stream: write the head, defer the Response and install
    * the supervisor. `$Tick` runs every `$interval` seconds until the
    * stream ends; `$Close` runs exactly once on teardown.
    *
    * `$interval` may be a fraction of a second (`0.1` is 100 ms) when the
    * worker's event loop owns recurring timers, as the built-in one does:
    * the `Tick` then runs on the loop's fixed grid, on the monotonic clock,
    * never more often than the loop's resolution. On a loop without them the
    * interval is rounded up to whole seconds and the `Tick` runs on the
    * first supervisor run after it elapsed. A non-positive or non-finite
    * interval means one second; one beyond what the loop can schedule never
    * comes due, so the stream opens and stays open without its `Tick`.
    *
    * A `Tick` runs once per elapsed interval, never twice to make up for a
    * late one: `send()` accepts an event into the bounded transport buffers
    * or refuses it, so a producer faster than its peer is refused, not queued
    * without limit.
    *
    * @param null|Closure(self):void $Tick
    * @param int|float $interval Seconds between two `Tick` runs.
    * @param null|Closure(self):void $Close
    *
    * @throws LogicException When the Response was upgraded (`upgrade()`): its
    *    connection switches protocols instead.
    */
   public function open (null|Closure $Tick = null, int|float $interval = 1, null|Closure $Close = null): self
   {
      // ? Already streaming, torn down or detached from a live request
      if ($this->opened || $this->closed) {
         return $this;
      }
      // ! A response released at its job's end is read through the weak edge;
      //   once it is gone, there is no live request to open a stream for
      $Response = $this->Response ?? $this->Reference?->get();
      $Connection = $this->Connection;
      if ($Response === null || $Connection === null) {
         return $this;
      }
      // ? A protocol switch is pending (`Response::upgrade()`): the
      //   connection leaves HTTP when the response is emitted
      if ($Response->Protocol !== null) {
         throw new LogicException(
            'An SSE stream cannot open after upgrade(): the connection switches protocols when the response is emitted.'
         );
      }
      if (
         $Response->committed
         || $Response->opening
         || ($this->Exchange !== null && $this->Exchange->committed && $this->Exchange->finished === false)
      ) {
         throw new LogicException(
            'An SSE stream cannot open after Response::open(): the response head was already committed.'
         );
      }
      // ! A carried resource binds during __clone(), which runs BEFORE defer()
      //   opens the generation on that clone — so a null snapshot means "not
      //   known yet", never "none". Fill it once from the response this
      //   resource belongs to.
      //   Deliberately `??=`, never a refresh: a settled generation unpublishes
      //   its owner aliases, so re-reading an existing snapshot would yield
      //   null and turn the terminal check below into a no-op, letting a stale
      //   clone emit a late head onto a reused transport.
      $this->Cancellation ??= Cancellation::fetch($Response);

      // ! A stale Response clone or a cancelled deferred generation cannot
      //   emit a late head onto a reused keep-alive transport.
      if ($this->Exchange?->finished || $this->Cancellation?->settled) {
         return $this;
      }
      $Lease = $this->Exchange?->Lease;
      if ($Lease !== null && $Lease->settled) {
         $Lease = null;
      }
      $Current = Fiber::getCurrent();
      if (
         $Lease !== null
         && (
            $Lease !== $this->Cancellation
            || $Current === null
            || Cancellation::fetch($Current) !== $Lease
         )
      ) {
         // ! A pre-selection sibling clone may be invoked from inside the
         //   active Fiber, while a correctly linked clone may be invoked from
         //   outside it. Both Response and execution generation must match.
         return $this;
      }
      // ? Interim/unbounded streams are HTTP/1.1+
      if ($this->stream === 0 && $this->protocol === 'HTTP/1.0') {
         $Response->code(505);
         return $this;
      }
      // ? HTTP/2 stream already reset by the peer — no destination
      if ($this->stream !== 0) {
         $Stream = $this->Stream;
         if (
            $this->H2 === null || $Stream === null
            || ($this->H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            $this->closed = true;
            return $this;
         }
         if ($Stream->responded) {
            throw new LogicException(
               'An SSE stream cannot open after Response::open(): the HTTP/2 stream already committed a head.'
            );
         }
      }

      // ! Every successful SSE head below is serialized as 200 for HTTP/1.1
      //   and HTTP/2. Keep the Response model — and therefore the terminal
      //   telemetry status — identical to the bytes selected for the wire.
      $Response->code(200);

      // ! Head fields (user-set fields — e.g. CORS — are preserved).
      //   remove() is case-insensitive across every serialization source
      //   (set/prepare/queue/preset): clearing each mandatory field before
      //   set() leaves exactly one canonical instance on the wire — a stale
      //   user-set Content-Length next to chunked framing is a request-
      //   smuggling class of bug, and duplicate Content-Type/Transfer-
      //   Encoding variants are ambiguous framing.
      $Header = $Response->Header;

      // ! Cache policy MERGES with the mandatory `no-cache` instead of
      //   replacing it — an application `no-store`/`private` is STRONGER
      //   and must survive the canonicalization. Every structured policy
      //   source counts: set() (any case), prepare() and preset().
      //   queue()d lines are a raw-line escape hatch, NOT a policy source —
      //   they are removed, never merged (documented API contract).
      $cache = '';
      /** @var array<string,string|true> $sources */
      foreach ([$Header->fields, $Header->prepared, $Header->preset] as $sources) {
         foreach ($sources as $name => $value) {
            if (
               is_string($value) && $value !== ''
               && strcasecmp($name, 'Cache-Control') === 0
            ) {
               $cache = $cache === '' ? $value : "{$cache}, {$value}";
            }
         }
      }

      $Header->remove('Content-Length');
      $Header->remove('Content-Type');
      $Header->remove('Cache-Control');
      $Header->remove('Transfer-Encoding');
      $Header->remove('X-Accel-Buffering');
      $Header->set('Content-Type', Encoder::TYPE);
      $Header->set('Cache-Control', $this->merge($cache));
      $Header->set('X-Accel-Buffering', 'no');

      // ? HEAD responses never include content (RFC 9110 §9.3.2) — and a
      //   Content-Length here would have to equal the GET representation
      //   (§8.6), which is an unsized live stream: serialize the metadata
      //   head out-of-band with NO Content-Length and NO Transfer-Encoding
      //   (the response ends at the header block). Never hijack or sustain
      //   the transport.
      if ($this->method === 'HEAD') {
         $this->closed = true;
         $Header->build();

         // @ Select the final lifecycle before HTTP/2 Stream::close() can
         //   notify transport ownership as a cancellation.
         $this->Cancellation?->finish();
         $this->Exchange?->commit();
         $this->Exchange?->finish($Response->code);

         if ($this->stream !== 0) {
            /**
             * @var Decoder_HTTP2 $H2
             * @var Stream $Stream
             */
            $H2 = $this->H2;
            $Stream = $this->Stream;

            // # HEADERS with END_STREAM, no content-length (`null` size)
            $Stream->responded = true;
            $block = $H2->prepend() . Encoder_HTTP2::compress(200, $Header->raw, null);
            $outbox = $H2->outbox;
            $H2->outbox = '';
            $head = Encoder_HTTP2::pack($this->stream, $block, $H2->Remote->frame, HTTP2::FLAG_END_STREAM);

            // @ Release BEFORE Stream::close() (re-entrant close safety) and
            //   stage completed HEADERS in `$H2->outbox` ahead of `park(true)`
            //   so a synchronous `writing() -> drain() -> resume() -> guard()`
            //   never evaluates pre-`park()` state while `park() -> guard() ->
            //   fail()` still emits HEADERS atomically before `GOAWAY`.
            $early = $Stream->ended === false;
            $earlySupply = $early ? $Stream->supply : 0;
            $released = $Stream->Buffers->retained;
            unset($H2->Streams[$this->stream]);
            $H2->opened--;
            if ($early) {
               self::reconcile($H2, $this->stream, $earlySupply);
               $head .= Frame::pack(
                  HTTP2::FRAME_RST_STREAM,
                  0,
                  $this->stream,
                  pack('N', Errors::None->value)
               );
            }
            self::drop($H2, $released);
            if (self::check($Connection)) {
               $H2->outbox = "{$outbox}{$head}{$H2->outbox}";
            }
            $Stream->close();
            if (self::check($Connection)) {
               self::park($H2, true);
               if (self::check($Connection) && $H2->outbox !== '') {
                  $raw = $H2->outbox;
                  $H2->outbox = '';
                  $Connection->writing($Connection->Socket, strlen($raw), $raw);
               }
               else {
                  $H2->outbox = '';
               }
            }
            else {
               $H2->outbox = '';
            }
         }
         else {
            $head = "HTTP/1.1 200 OK\r\n{$Header->raw}\r\n\r\n";
            if (
               $Connection->rejected === false
               && $Connection->status <= Connections::STATUS_ESTABLISHED
               && $Connection->lingering === 0
            ) {
               $Connection->writing($Connection->Socket, strlen($head), $head);
            }
         }

         // @ Release the Response from the encode pipeline. The request-
         //   processing lifecycle ended when this final head was selected; it
         //   does not span the stream lifetime.
         $Response->deferred = true;
         $this->Request = null;

         // :
         return $this;
      }

      if ($this->stream === 0) {
         $Header->set('Transfer-Encoding', 'chunked');
      }
      $Header->build();

      // * Metadata — lifecycle state is stored BEFORE the head write: a
      //   synchronous write failure closes the connection and tears this
      //   unit down re-entrantly (Connection::close()/Stream::close() →
      //   disconnect()), so the Close hook and supervisor state must
      //   already be in place for that teardown.
      $this->opened = true;
      $this->Exchange?->commit();
      $Loop = isSet(TCP_Server_CLI::$Event) && TCP_Server_CLI::$Event instanceof Repeating
         ? TCP_Server_CLI::$Event
         : null;
      $interval = (float) $interval;
      if (is_finite($interval) === false || $interval <= 0.0) {
         $interval = 1.0;
      }
      $this->Loop = $Loop;
      // ? The static Timer counts whole seconds: round a fraction up
      $this->interval = $Loop === null ? ceil($interval) : $interval;
      $this->ticked = time();
      $this->wrote = time();
      $this->Tick = $Tick;
      $this->Close = $Close;

      // @ Release the Response from the encode pipeline and drop the
      //   worker's singleton Response reference — it is reset and reused by
      //   the next request; this unit lives on via the connection
      //   (`decoded`) and the supervisor Timer. Keep a weak handle ONLY for a
      //   private deferred clone (never the worker singleton, which is reused
      //   for other tenants' responses) and scrub any retained POST body so
      //   deferred `SSE::open()` never pins uncharged payload bytes (`RSRC-21`).
      $Response->deferred = true;
      $this->Request?->scrub();
      $this->Reference = (isSet(HTTP_Server_CLI::$Response) && $Response === HTTP_Server_CLI::$Response)
         ? null
         : WeakReference::create($Response);
      $this->Response = null;

      // @ Write the head out-of-band
      if ($this->stream !== 0) {
         /**
          * @var Decoder_HTTP2 $H2
          * @var Stream $Stream
          */
         $H2 = $this->H2;
         $Stream = $this->Stream;

         // # Sustain the stream: no END_STREAM, no release, until close();
         //   register this unit as the stream owner — Stream::close() then
         //   tears it down deterministically on ANY release path
         //   (RST_STREAM, GOAWAY, connection teardown)
         $Stream->sustained = true;
         $Stream->responded = true;
         $Stream->Owner = $this;

         // # HEADERS without END_STREAM — pending control frames ride along
         $block = $H2->prepend() . Encoder_HTTP2::compress(200, $Header->raw, null);
         $head = $H2->outbox . Encoder_HTTP2::pack($this->stream, $block, $H2->Remote->frame);
         $H2->outbox = '';
      }
      else {
         $head = "HTTP/1.1 200 OK\r\n{$Header->raw}\r\n\r\n";
      }
      // @ SSE selected its out-of-band final head. Finish the exact child
      //   generation first so the surrounding deferred loop suppresses its
      //   ordinary encoder path, then close request telemetry as 200.
      $this->Cancellation?->finish();
      $this->Exchange?->finish($Response->code);
      $written = $Connection->writing($Connection->Socket, strlen($head), $head);

      // ? A failed head write closes the connection synchronously — the
      //   teardown (Stream::close()/Connection::close() → disconnect())
      //   may already have run re-entrantly. Never hijack the decoder,
      //   install the supervisor or send `retry:` after teardown: a timer
      //   whose every tick returns at the `closed` guard would otherwise
      //   survive (and retain this unit) for the worker lifetime.
      //   `writing()` can also close the connection and still return true
      //   (a pending `closeAfterDrain` applies on the drained write) — on
      //   HTTP/1.1 the decoder is not hijacked yet at this point, so that
      //   close does not notify this unit: check the connection status too,
      //   and whether it lingers (that close shut the write side first).
      //   (PHPStan cannot see the re-entrant `$this->closed` mutation
      //   through the transport call chain.)
      if (
         $written === false || $this->closed // @phpstan-ignore booleanOr.rightAlwaysFalse
         || $Connection->status > Connections::STATUS_ESTABLISHED
         || $Connection->lingering > 0
      ) {
         $this->disconnect();
         return $this;
      }

      // @ HTTP/1.1 — hijack the dedicated connection: inbound bytes are
      //   discarded and Connection::close() tears this unit down
      //   deterministically (Disconnecting). HTTP/2 keeps its connection
      //   decoder — other streams must keep working.
      if ($this->stream === 0) {
         $Connection->Decoder = new Decoder_Streaming;
         $Connection->decoded = $this;
      }

      // @ Install the supervisor at the tightest due cadence
      $cadence = 10.0;
      if ($this->heartbeat > 0 && $this->heartbeat < $cadence) {
         $cadence = (float) $this->heartbeat;
      }
      // ? The Tick bounds the cadence too: under the static Timer it shares
      //   the supervisor's timer, and on a loop a supervisor no faster than
      //   the Tick is not needed at all
      if ($Tick !== null && $this->interval < $cadence) {
         $cadence = $this->interval;
      }
      // ? The lease renewal must outpace the transport idle reaper: a
      //   supervisor slower than the connection's own expiration would let
      //   a live stream be reaped as idle. The reaper counts whole seconds,
      //   so the renewal keeps a full second of margin — a fractional
      //   cadence between `expiration - 1` and `expiration` is too slow too
      $expiration = $Connection->expiration;
      if ($expiration > 0 && $cadence > $expiration - 1) {
         $cadence = (float) max(1, $expiration - 1);
      }
      if ($Loop !== null) {
         // @ Owned by the loop: its ids live in the loop's id space, so they
         //   never join `Connection::$timers` (static Timer ids). Teardown
         //   reaches them through disconnect() on every close path.
         //   The Tick runs on a timer of its own, every interval: the loop's
         //   grid is the Tick's grid. Each of its runs supervises too, so the
         //   supervisor only joins when it must outpace the Tick (heartbeat,
         //   lease renewal) or there is no Tick.
         //   Both take a slack: a timer per stream, each on a grid of its
         //   own, would wake the loop once per stream and period.
         if ($Tick !== null) {
            try {
               $this->ticker = $Loop->repeat(
                  $this->interval,
                  $this->tick(...),
                  $this->interval / self::PHASES
               );
            }
            catch (InvalidArgumentException) {
               // ? An interval beyond what the loop can schedule never
               //   comes due: the stream stays open without its Tick
            }
         }
         if ($this->ticker === 0 || $cadence < $this->interval) {
            $this->timer = $Loop->repeat($cadence, $this->supervise(...), $cadence / self::PHASES);
         }
      }
      else {
         // ! Whole seconds by construction on this path
         $timer = Timer::add(interval: (int) $cadence, handler: [$this, 'supervise']);
         if ($timer !== false) {
            $this->timer = $timer;
            $Connection->timers[] = $timer;
         }
      }

      // @ Reconnection delay field (field-only frame — never dispatched)
      if ($this->retry > 0) {
         $this->write(Encoder::encode(null, retry: $this->retry));
      }

      // :
      return $this;
   }

   /**
    * Stream Server-Sent Events on the current live `Response::defer()` Fiber.
    *
    * Commits the `200` `text/event-stream` response head through
    * `Response::open()` WITHOUT settling the deferred generation, then runs
    * `$Work($this)` inside the same live deferred Fiber so `$Work` can freely
    * perform outbound async I/O (`$Response->HTTP->on(Request\Events::Receive, ...)->request(...)`,
    * `$Response->Database`, `$Response->wait()`, `$Response->sleep()`) while
    * emitting frames with `$SSE->send()` / `$SSE->ping()`.
    *
    * Unlike `open()`, `send()` and `ping()` inside `stream()` park the
    * deferred Fiber when pending output reaches `$watermark` (propagating
    * backpressure upstream). Returning from `$Work` without calling `close()`
    * finishes the stream cleanly (`0\r\n\r\n` on HTTP/1.1 / `END_STREAM` on
    * HTTP/2). Any uncaught error after the head was committed resets the
    * HTTP/2 stream or closes the HTTP/1.1 connection without a terminal chunk.
    *
    * @param Closure(self): void $Work Producer executed on the live deferred Fiber.
    * @param null|int|float $idleTimeout Optional producer-idle limit in seconds (`null` or `0` = disabled).
    * @param int $watermark Per-stream pending-output byte threshold before `send()`/`ping()` parks the Fiber.
    *
    * @return self
    *
    * @throws InvalidArgumentException When `$watermark < 1` or `$idleTimeout` is negative/non-finite.
    * @throws LogicException When called outside a live `Response::defer()` Fiber or after head commit/open/upgrade/send/upload.
    * @throws Refusal When the worker active-stream ceiling (`Response::$maxStreams`) is reached before committing the head.
    */
   public function stream (
      Closure $Work,
      null|int|float $idleTimeout = null,
      int $watermark = 65_536
   ): self
   {
      if ($watermark < 1) {
         throw new InvalidArgumentException('SSE::stream() requires a positive `watermark` in bytes.');
      }
      if ($idleTimeout !== null) {
         $idle = (float) $idleTimeout;
         if (is_finite($idle) === false || $idle < 0.0) {
            throw new InvalidArgumentException(
               'SSE::stream() requires a finite non-negative `idleTimeout` in seconds.'
            );
         }
      }

      if ($this->opened || $this->closed) {
         throw new LogicException(
            'SSE::stream() cannot open a stream that was already opened or closed.'
         );
      }

      $Response = $this->Response ?? $this->Reference?->get();
      if ($Response === null) {
         throw new LogicException(
            'SSE::stream() requires a Response bound to a live request.'
         );
      }
      if ($Response->Protocol !== null) {
         throw new LogicException(
            'An SSE stream cannot open after upgrade(): the connection switches protocols when the response is emitted.'
         );
      }
      if (
         $Response->committed
         || $Response->opening
         || $this->Exchange?->committed === true
         || $Response->Writer !== null
      ) {
         throw new LogicException(
            'SSE::stream() cannot open after the response head was already committed.'
         );
      }
      if ($Response->sent || $Response->stream || $Response->deferred || $this->Exchange?->finished === true) {
         throw new LogicException(
            'SSE::stream() cannot commit a response that was already sent, streamed, deferred, or finished.'
         );
      }

      $Current = Fiber::getCurrent();
      $Cancellation = Cancellation::fetch($Response);
      if (
         $Current === null
         || $Cancellation === null
         || $Cancellation->settled
         || Cancellation::fetch($Current) !== $Cancellation
      ) {
         throw new LogicException(
            'SSE::stream() must be called inside a live Response::defer() Fiber.'
         );
      }
      unset($Current, $Cancellation);

      // ? Unbounded event streams require HTTP/1.1+ (mirrors SSE::open())
      if ($this->stream === 0 && $this->protocol === 'HTTP/1.0') {
         $Response->code(505);

         return $this;
      }

      // ? Pre-flight capacity & state checks BEFORE mutating `$Response->Header`
      //   so a refused call leaves existing headers (e.g. `Cache-Control`) intact.
      if ($Response->check() === false) {
         throw new LogicException(
            'SSE::stream() cannot open on a response that was already committed, sent, upgraded, or handed off.'
         );
      }
      if ($this->method !== 'HEAD' && Response::admit() === false) {
         throw new Refusal(
            'HTTP streaming response rejected: the worker active-stream ceiling is reached.'
         );
      }

      // ! Canonicalize SSE head fields, merging any application Cache-Control
      //   policy with the mandatory `no-cache`.
      $Header = $Response->Header;
      $cache = '';
      $masked = $Header->masked;
      $sourcesList = isSet($masked['cache-control'])
         ? [$Header->fields, $Header->prepared]
         : [$Header->fields, $Header->prepared, $Header->preset];
      /** @var array<string,string|true> $sources */
      foreach ($sourcesList as $sources) {
         foreach ($sources as $name => $value) {
            if (
               is_string($value) && $value !== ''
               && strcasecmp($name, 'Cache-Control') === 0
            ) {
               $cache = $cache === '' ? $value : "{$cache}, {$value}";
            }
         }
      }

      // ! Snapshot `$Response->Header` before stripping SSE-owned fields so any
      //   pre-commit failure inside `Response::open()` (post-seal `Refusal`,
      //   throwing `Sealing`/`persist`, closed transport) restores prior headers
      //   cleanly for in-place `catch`/`Recovering` error handlers (`R1-F3`).
      $PrevHeader = clone $Header;
      $Header->remove('Content-Length');
      $Header->remove('Content-Type');
      $Header->remove('Cache-Control');
      $Header->remove('Transfer-Encoding');
      $Header->remove('X-Accel-Buffering');

      try {
         $Writer = $Response->open(
            code: 200,
            headers: [
               'Content-Type' => Encoder::TYPE,
               'Cache-Control' => $this->merge($cache),
               'X-Accel-Buffering' => 'no',
            ],
            watermark: $watermark,
            idleTimeout: $idleTimeout,
         );
      }
      catch (Throwable $Throwable) {
         if ($Response->committed === false) {
            $Response->Header = $PrevHeader;
         }

         throw $Throwable;
      }

      // ? HEAD request or immediate transport loss: never execute `$Work`
      if ($Writer->closed) {
         $this->closed = true;
         $this->Request = null;

         return $this;
      }

      $this->Writer = $Writer;
      $this->opened = true;
      $this->wrote = time();

      try {
         // @ Optional keep-alive heartbeat while `$Work` awaits upstream I/O
         if ($this->heartbeat > 0) {
            $Loop = isSet(TCP_Server_CLI::$Event) && TCP_Server_CLI::$Event instanceof Repeating
               ? TCP_Server_CLI::$Event
               : null;
            $cadence = (float) $this->heartbeat;
            if ($Loop !== null) {
               try {
                  $this->PulseLoop = $Loop;
                  $this->pulseTimer = $Loop->repeat(
                     $cadence,
                     $this->pulse(...),
                     $cadence / self::PHASES
                  );
               }
               catch (InvalidArgumentException) {
                  $this->PulseLoop = null;
               }
            }
            else if ($this->heartbeat <= PHP_INT_MAX - time()) {
               $timer = Timer::add(interval: $this->heartbeat, handler: $this->pulse(...));
               if ($timer !== false) {
                  $this->pulseTimer = $timer;
               }
            }
         }

         if ($this->retry > 0) {
            if ($Writer->write(Encoder::encode(null, retry: $this->retry)) === false) {
               $this->closed = true;

               return $this;
            }
            $this->wrote = time();
         }

         $Work($this);

         if ($this->closed === false && $Writer->closed === false) { // @phpstan-ignore identical.alwaysTrue ($Work may close the stream)
            $Writer->close();
         }
      }
      catch (Throwable $Throwable) {
         $this->closed = true;
         if ($Writer->closed === false) {
            $Writer->abort(Writer::classify($Throwable));
         }

         throw $Throwable;
      }
      finally {
         $this->silence();
         $this->Writer = null;
         $this->Request = null;
         $this->closed = true;
      }

      // :
      return $this;
   }

   /**
    * Send one event. Non-string `$data` is JSON-encoded.
    *
    * `true` means the payload was ACCEPTED into the bounded transport
    * buffers (kernel socket, pendingBuffer or the HTTP/2 send-window
    * backlog) — not necessarily flushed to the peer yet. `false` means it
    * was rejected: the stream/connection is gone or a resource budget was
    * breached (the stream is then reset and this unit torn down).
    */
   public function send (mixed $data, null|string $event = null, null|string $id = null): bool
   {
      if ($this->Writer !== null && Evictions::$pending > 0) {
         Evictions::check();
      }
      // ?
      if ($this->opened === false || $this->closed || $this->draining) {
         return false;
      }

      // ! Payload
      $raw = is_string($data) ? $data : json_encode($data);
      if ($raw === false) {
         return false;
      }

      $payload = Encoder::encode($raw, $event, $id);
      if ($this->Writer !== null) {
         $accepted = $this->Writer->write($payload);
         if ($accepted) {
            $this->wrote = time();
         }
         else if ($this->Writer->closed) {
            $this->closed = true;
         }

         return $accepted;
      }

      // :
      return $this->write($payload);
   }

   /**
    * Send one comment line — the keep-alive heartbeat frame.
    */
   public function ping (string $comment = ''): bool
   {
      if ($this->Writer !== null && Evictions::$pending > 0) {
         Evictions::check();
      }
      // ?
      if ($this->opened === false || $this->closed || $this->draining) {
         return false;
      }

      $payload = Encoder::comment($comment);
      if ($this->Writer !== null) {
         $accepted = $this->Writer->write($payload);
         if ($accepted) {
            $this->wrote = time();
         }
         else if ($this->Writer->closed) {
            $this->closed = true;
         }

         return $accepted;
      }

      // :
      return $this->write($payload);
   }

   /**
    * Heartbeat / tick supervisor (timer callback). Tears the stream down on
    * transport loss, exempts the connection from idle reaping, runs the
    * user tick when due and pings on write silence.
    *
    * Under the static `Timer` the `Tick` shares this timer and is due once
    * its interval elapsed, in whole seconds. On a loop with recurring timers
    * the `Tick` has a timer of its own and this one never runs it.
    */
   public function supervise (): void
   {
      $this->watch(
         $this->Loop === null
         && $this->Tick !== null
         && time() - $this->ticked >= $this->interval
      );
   }

   /**
    * Run the `Tick` (callback of its own loop timer): every run is due.
    */
   private function tick (): void
   {
      $this->watch(true);
   }

   /**
    * Supervise the stream once and, when `$due`, run the user tick.
    */
   private function watch (bool $due): void
   {
      // ? Torn down
      if ($this->closed) {
         return;
      }
      $Connection = $this->Connection;
      if ($Connection === null || $Connection->status > Connections::STATUS_ESTABLISHED) {
         $this->disconnect();
         return;
      }
      // ? Peer closed the socket
      if (@Probe::end($Connection->Socket)) {
         $http1 = $this->stream === 0;
         $this->disconnect();
         if ($http1) {
            self::settle($Connection);
         }
         else {
            $Connection->close();
         }
         return;
      }
      // ? HTTP/2 stream reset by the peer
      if (
         $this->stream !== 0
         && ($this->H2 === null || ($this->H2->Streams[$this->stream] ?? null) !== $this->Stream)
      ) {
         $this->disconnect();
         return;
      }
      // ? HTTP/2 flow-control stall deadline — parked bytes the peer never
      //   drains (zero window, no WINDOW_UPDATE) hold worker memory: past
      //   the transport write deadline without progress, reset the stream
      //   and tear down. The clock lives on the Stream and is advanced by
      //   every REAL consumption inside the decoder's drain() (and by the
      //   write that first parks bytes) — so partial WINDOW_UPDATE progress
      //   is never a stall, and a fully drained backlog can never poison a
      //   later one with a stale timestamp.
      if (
         $this->stream !== 0 && $this->Stream !== null
         && $this->Stream->backlog !== ''
         && (time() - $this->Stream->drained) > TCP_Server_CLI::$maxWriteWallTime
      ) {
         $this->abort();
         return;
      }

      // ! The stream is alive by design — exempt from the transport idle reaper
      $Connection->used = time();

      // ? Draining — the producer already detached (close()); this timer
      //   only watches the parked tail: no tick, no heartbeat
      if ($this->draining) {
         return;
      }

      // @ User tick — contained: the timer backend only reports a failure
      //   and reschedules this persistent supervisor, which would leave a
      //   broken producer as a zombie stream (no heartbeat, reaper-exempt)
      if ($due && $this->Tick !== null) {
         $this->ticked = time();
         try {
            $this->invoke($this->Tick);
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'sse.tick']);
            $this->close();
            return;
         }

         // ?! The tick closure may have closed the stream — PHPStan cannot
         //   see the `$this->closed` mutation through the closure call.
         if ($this->closed) { // @phpstan-ignore if.alwaysFalse
            return;
         }
      }

      // @ Heartbeat — the tick may have sent events meanwhile
      if ($this->heartbeat > 0 && (time() - $this->wrote) >= $this->heartbeat) {
         $this->ping();
      }
   }

   /**
    * End the stream gracefully: terminal wire bytes, then teardown. The
    * HTTP/1.1 connection closes (it was dedicated to the stream); the
    * HTTP/2 connection stays open for other streams.
    */
   public function close (): void
   {
      if ($this->Writer !== null) {
         $Writer = $this->Writer;
         $this->closed = true;
         $this->silence();
         $Writer->close();

         return;
      }

      // ? Already draining — the supervisor owns the rest of the teardown
      if ($this->draining) {
         return;
      }
      if ($this->opened === false || $this->closed) {
         $this->disconnect();
         return;
      }

      $Connection = $this->Connection;

      // # HTTP/2 — end the stream, keep the connection
      if ($this->stream !== 0) {
         $H2 = $this->H2;
         $Stream = $this->Stream;

         if (
            $H2 !== null && $Stream !== null && $Connection !== null
            && ($H2->Streams[$this->stream] ?? null) === $Stream
         ) {
            $Stream->sustained = false;
            $Stream->deadline = 0;
            $Stream->idleDeadline = 0;

            // ?: Window-starved backlog — pump() emits the END_STREAM tail
            //    and releases the stream (notifying this unit) when credit
            //    arrives. The producer detaches NOW (Close hook), but the
            //    supervisor SURVIVES as a drain watchdog: without it, a
            //    peer that never restores credit would keep the parked
            //    bytes, the stream and this unit mapped forever — the
            //    stall deadline in supervise() bounds that in time.
            if ($Stream->backlog !== '') {
               if ($Stream->Reader !== null) {
                  $Stream->Reader->close();
                  $Stream->Reader = null;
               }
               $this->draining = true;
               self::park($H2, false, false);
               $this->notify();
               return;
            }

            $outbox = $H2->outbox;
            $H2->outbox = '';
            $frames = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $this->stream, '');

            // @ Release BEFORE Stream::close() — close() can tear down the
            //   connection synchronously; stage terminal DATA(END_STREAM) in
            //   `$H2->outbox` ahead of `park(true)` so a synchronous
            //   `writing() -> drain() -> resume() -> guard()` never evaluates
            //   pre-`park()` state while `park() -> guard() -> fail()` still
            //   emits the final SSE frame atomically before `GOAWAY`.
            $early = $Stream->ended === false;
            $earlySupply = $early ? $Stream->supply : 0;
            $released = $Stream->Buffers->retained;
            unset($H2->Streams[$this->stream]);
            $H2->opened--;
            if ($early) {
               self::reconcile($H2, $this->stream, $earlySupply);
               $frames .= Frame::pack(
                  HTTP2::FRAME_RST_STREAM,
                  0,
                  $this->stream,
                  pack('N', Errors::None->value)
               );
            }
            $sent = self::take($H2, $this->stream);
            self::drop($H2, $released);
            if (self::check($Connection)) {
               $H2->outbox = "{$outbox}{$frames}{$H2->outbox}";
            }
            $Stream->close();
            if (self::check($Connection)) {
               self::park($H2, true, false, $sent);
               if (self::check($Connection) && $H2->outbox !== '') {
                  $raw = $H2->outbox;
                  $H2->outbox = '';
                  $Connection->writing($Connection->Socket, strlen($raw), $raw);
               }
               else {
                  $H2->outbox = '';
               }
            }
            else {
               $H2->outbox = '';
            }
         }

         $this->disconnect();
         return;
      }

      // # HTTP/1.1 — terminal chunk, then close the dedicated connection
      $this->disconnect();

      if (
         $Connection !== null
         && $Connection->rejected === false
         && $Connection->status <= Connections::STATUS_ESTABLISHED
         && $Connection->lingering === 0
      ) {
         $Connection->writing($Connection->Socket, 5, "0\r\n\r\n");

         // ?: Let a stalled tail drain before closing the socket
         if ($Connection->pendingBuffer !== '') {
            $Connection->closeAfterDrain = true;
            return;
         }

         // @ Linger (`STREAM_SHUT_WR`) only when `>= 4 KiB` remain unacked in
         //   kernel `SO_SNDBUF`; drained/small streams close synchronously
         //   without arming a linger timer (H-HSC-32, PATCH BC).
         self::settle($Connection);
      }
   }

   /** Close an HTTP/1.1 SSE connection via `Connection::settle()` (linger only if unacked `>= 4 KiB`). */
   private static function settle (Connection $Connection): void
   {
      $Settle = self::$Settle ??= Closure::bind(
         static function (Connection $Connection): void {
            Connection::settle($Connection);
         },
         null,
         Connection::class
      );
      ($Settle)($Connection);
   }

   /**
    * Teardown only — no wire writes (Disconnecting: invoked by
    * `Connection::close()` on any close path). Idempotent.
    */
   public function disconnect (): void
   {
      // ?
      if ($this->closed) {
         return;
      }
      $this->closed = true;

      // @ Stop the supervisor and the Tick
      $Loop = $this->Loop;
      $this->Loop = null;
      $timer = $this->timer;
      $this->timer = 0;
      $ticker = $this->ticker;
      $this->ticker = 0;
      if ($Loop !== null) {
         // ! An id never issued (zero) is refused by the loop
         $Loop->cancel($timer);
         $Loop->cancel($ticker);
      }
      else if ($timer !== 0) {
         // @ Release the connection-side ownership too. HTTP/2 keeps the
         //   transport alive after this stream ends, so leaving the dead ID
         //   here retains one array entry per completed SSE stream until the
         //   whole connection closes. Clear our local ID first for re-entrant
         //   teardown; Connection::close() may already have emptied the list.
         $Connection = $this->Connection;
         if ($Connection !== null) {
            $index = array_search($timer, $Connection->timers, true);
            if ($index !== false) {
               array_splice($Connection->timers, (int) $index, 1);
            }
         }

         Timer::del($timer);
      }

      // # Hook (exactly once)
      $this->notify();
      $this->Request = null;
   }

   /**
    * Run the application `Close` hook exactly once — contained: it is
    * invoked from transport cleanup (Connection::close(), Stream::close(),
    * decoder GOAWAY/fail loops) and from the drain handoff in close(); an
    * application exception here must never abort protocol bookkeeping.
    */
   private function notify (): void
   {
      $Close = $this->Close;
      $this->Close = null;
      $this->Tick = null;
      // ?
      if ($Close === null) {
         return;
      }

      // @
      try {
         $this->invoke($Close);
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'sse.close']);
      }
   }

   /**
    * Invoke a `Tick` or `Close` hook under this stream's own captured Request
    * (and Response, when still alive) so ambient `WPI->Request` reads observe
    * this stream's request instead of another client's (`RSRC-21`), restoring
    * the previous bindings unconditionally in `finally`.
    *
    * @param Closure(self): void $Hook
    */
   private function invoke (Closure $Hook): void
   {
      $WPI = WPI;
      $StreamRequest = $this->Request;
      $Candidate = $this->Response ?? $this->Reference?->get();
      // ! Never bind the worker's reusable singleton Response (which holds
      //   another tenant's Body, Set-Cookie, and live socket once `open()`
      //   returned): bind only a private deferred clone belonging to this
      //   stream's Request, or an inert stand-in otherwise (`RSRC-21`).
      $StreamResponse = (
         $Candidate !== null
         && (isSet(HTTP_Server_CLI::$Response) === false || $Candidate !== HTTP_Server_CLI::$Response)
         && ($StreamRequest === null || $Candidate->Request === $StreamRequest)
      )
         ? $Candidate
         : Response::substitute();

      $hadRequest = isSet($WPI->Request);
      $PreviousRequest = $hadRequest ? $WPI->Request : null;
      $hadResponse = isSet($WPI->Response);
      $PreviousResponse = $hadResponse ? $WPI->Response : null;

      if ($StreamRequest !== null) {
         $WPI->Request = $StreamRequest;
      }
      $WPI->Response = $StreamResponse;

      try {
         $Hook($this);
      }
      finally {
         if ($hadResponse) {
            $WPI->Response = $PreviousResponse;
         }
         else {
            unset($WPI->Response); // @phpstan-ignore unset.possiblyHookedProperty
         }
         if ($StreamRequest !== null) {
            if ($hadRequest) {
               $WPI->Request = $PreviousRequest;
            }
            else {
               unset($WPI->Request); // @phpstan-ignore unset.possiblyHookedProperty
            }
         }
      }
   }

   /**
    * Heartbeat callback for `SSE::stream()`: emits a non-parking keep-alive
    * comment when `$Work` has been write-silent for at least `$heartbeat`
    * seconds and the stream is not backpressured.
    */
   private function pulse (): void
   {
      if ($this->closed || $this->Writer === null) {
         if ($this->Writer !== null && $this->Writer->closed) {
            $this->closed = true;
         }
         $this->silence();

         return;
      }
      if ($this->heartbeat > 0 && (time() - $this->wrote) >= $this->heartbeat) {
         if ($this->Writer->pulse(Encoder::comment(''))) {
            $this->wrote = time();
         }
         else if ($this->Writer->closed) { // @phpstan-ignore if.alwaysFalse (pulse() may tear down Writer on write error)
            $this->closed = true;
            $this->silence();
         }
      }
   }

   /**
    * Stop the `SSE::stream()` keep-alive heartbeat timer.
    */
   private function silence (): void
   {
      $Loop = $this->PulseLoop;
      $this->PulseLoop = null;
      $timer = $this->pulseTimer;
      $this->pulseTimer = 0;

      if ($timer === 0) {
         return;
      }
      if ($Loop !== null) {
         $Loop->cancel($timer);
      }
      else {
         Timer::del($timer);
      }
   }

   /**
    * Merge the application Cache-Control policy with the mandatory
    * `no-cache`. Directive-aware and quote-safe: `no-cache` only counts as
    * present when it is a directive NAME — not a substring of an extension
    * name (`x-no-cache=1`) nor text inside a quoted value
    * (`private="a, no-cache"`), including behind quoted-pairs (`\"`).
    */
   private function merge (string $cache): string
   {
      // ?
      if ($cache === '') {
         return 'no-cache';
      }

      // @ Tokenize on top-level commas (quoted strings may carry commas)
      $directives = [];
      $token = '';
      $quoted = false;
      $length = strlen($cache);
      for ($offset = 0; $offset < $length; $offset++) {
         $char = $cache[$offset];

         // ? Quoted-pair (RFC 9110 §5.6.4) — the escaped octet is data:
         //   `\"` never closes the string, `\,` is never a separator
         if ($quoted && $char === '\\' && $offset + 1 < $length) {
            $token .= $char . $cache[$offset + 1];
            $offset++;
            continue;
         }
         if ($char === '"') {
            $quoted = ! $quoted;
         }
         if ($char === ',' && $quoted === false) {
            $directives[] = $token;
            $token = '';
            continue;
         }

         $token .= $char;
      }
      $directives[] = $token;

      // @ Match the directive NAME (the part before any `=`)
      foreach ($directives as $directive) {
         $name = trim(explode('=', $directive, 2)[0]);

         if (strcasecmp($name, 'no-cache') === 0) {
            // :? The application already states it
            return $cache;
         }
      }

      // :
      return "{$cache}, no-cache";
   }

   /**
    * Reset the HTTP/2 stream (RST_STREAM CANCEL), release it from the
    * decoder and tear this unit down — the resource-protection exit used
    * on backlog-cap breach and flow-control stall.
    */
   private function abort (): void
   {
      $H2 = $this->H2;
      $Stream = $this->Stream;
      $Connection = $this->Connection;

      // ? Stream already released — teardown only
      if (
         $H2 === null || $Stream === null || $Connection === null
         || ($H2->Streams[$this->stream] ?? null) !== $Stream
      ) {
         $this->disconnect();
         return;
      }

      $frame = Frame::pack(
         HTTP2::FRAME_RST_STREAM, 0, $this->stream, pack('N', Errors::Cancel->value)
      );

      // @ Release BEFORE Stream::close() and the write — close() or writing()
      //   can close the connection synchronously (decoder teardown clears the
      //   whole stream map and zeroes `opened`); releasing after would
      //   double-decrement the count. close() notifies this unit (Owner) once.
      $early = $Stream->ended === false;
      $earlySupply = $early ? $Stream->supply : 0;
      $released = $Stream->Buffers->retained;
      unset($H2->Streams[$this->stream]);
      $H2->opened--;
      if ($early) {
         self::reconcile($H2, $this->stream, $earlySupply);
      }
      self::take($H2, $this->stream);
      self::drop($H2, $released);
      $Stream->close();
      self::park($H2, false, true);
      if (self::curb($H2) === false) {
         return;
      }
      self::cancel($H2, $frame);
   }

   /**
    * Notify `Decoder_HTTP2` after an SSE stream closes or enters window-starved
    * draining so zero-stream or stalled connections re-arm reclaimability (H-HSC-18 / H-HSC-24).
    */
   private static function park (Decoder_HTTP2 $H2, bool $completed = false, bool $aborted = false, int $drained = 0): void
   {
      self::$ParkHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, bool $completed, bool $aborted, int $drained): void {
            $H2->park($completed, 0, $aborted, false, false, 1, $drained);
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$ParkHTTP2)($H2, $completed, $aborted, $drained);
   }

   /**
    * Pop per-stream decoder accounting ahead of `Stream::close()` so re-entrant
    * `$Close` hooks cannot misattribute or drop `$streamSent` across sibling streams.
    */
   private static function take (Decoder_HTTP2 $H2, int $stream): int
   {
      self::$TakeHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream): int {
            $sent = $H2->streamSent[$stream] ?? 0;
            unset(
               $H2->streamSent[$stream],
               $H2->outputDeadlines[$stream],
               $H2->backlogOffsets[$stream],
               $H2->streamDrainProgress[$stream]
            );

            return $sent;
         },
         null,
         Decoder_HTTP2::class
      );

      return (self::$TakeHTTP2)($H2, $stream);
   }

   /**
    * Settle incomplete-request accounting and register early-answer credit
    * when an SSE stream completes or aborts before request END_STREAM.
    */
   private static function reconcile (Decoder_HTTP2 $H2, int $stream, int $supply): void
   {
      self::$SettleEarlyHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, int $supply): void {
            if ($H2->incompleteCount > 0) {
               $H2->incompleteCount--;
            }
            $H2->Bodies->remember($stream, $supply, $H2->supply);
            $H2->Bodies->expect($supply, $H2->supply);
            $H2->Bodies->drop($stream);
            $H2->watch();
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$SettleEarlyHTTP2)($H2, $stream, $supply);
   }

   /**
    * Drop one removed stream's retained bytes from `Decoder_HTTP2::$weighCache`
    * ahead of `Stream::close()` so re-entrant teardown callbacks read exact totals.
    */
   private static function drop (Decoder_HTTP2 $H2, int $released): void
   {
      self::$DropHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, int $released): void {
            $H2->drop($released);
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$DropHTTP2)($H2, $released);
   }

   /**
    * Charge the per-connection response-budget refusal cap in `Decoder_HTTP2`
    * when SSE aborts under buffer pressure (`SSE::write()` `permit() === false`,
    * H-HSC-31).
    */
   private static function curb (Decoder_HTTP2 $H2): bool
   {
      self::$CurbHTTP2 ??= Closure::bind(
         static fn (Decoder_HTTP2 $H2): bool => $H2->curb(),
         null,
         Decoder_HTTP2::class
      );

      return (self::$CurbHTTP2)($H2);
   }

   /**
    * Flush a stream-abort `RST_STREAM` through `Decoder_HTTP2` so zero-stream
    * idle deadlines (`guard()`) and `$controlWrote` stay enforced (H-HSC-18).
    */
   private static function cancel (Decoder_HTTP2 $H2, string $frame): void
   {
      self::$CancelHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, string $frame): void {
            $Package = $H2->Package;
            if (
               $Package === null
               || $Package->rejected
               || $Package->Connection->status > Connections::STATUS_ESTABLISHED
               || $Package->lingering > 0
            ) {
               return;
            }

            $H2->outbox .= $frame;
            if ($H2->settled && $H2->lapse() && ($H2->outbox !== '' || $H2->controlWrote)) {
               if ($H2->guard($Package) !== null) {
                  return;
               }
            }
            if ($H2->flush($Package) === false || Decoder_HTTP2::check($Package) === false) {
               return;
            }
            $H2->watch();
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$CancelHTTP2)($H2, $frame);
   }

   /** Whether the transport Connection is still open, unrejected, and not lingering. */
   private static function check (Connection $Connection): bool
   {
      return $Connection->rejected === false
         && $Connection->status <= Connections::STATUS_ESTABLISHED
         && $Connection->lingering === 0;
   }

   /**
    * Write one already-serialized event-stream payload to the transport.
    */
   private function write (string $payload): bool
   {
      // ? Transport gone
      $Connection = $this->Connection;
      if (
         $Connection === null
         || $Connection->rejected
         || $Connection->status > Connections::STATUS_ESTABLISHED
         || $Connection->lingering > 0
      ) {
         $this->disconnect();
         return false;
      }

      // # HTTP/2 — DATA frames bounded by the connection + stream send
      //   windows; starved bytes park in the backlog and flow on
      //   WINDOW_UPDATE via the decoder's pump()
      if ($this->stream !== 0) {
         $H2 = $this->H2;
         $Stream = $this->Stream;

         // ? Stream reset by the peer
         if (
            $H2 === null || $Stream === null
            || ($H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            $this->disconnect();
            return false;
         }

         // ? One owner admission composes this SSE backlog with the decoder,
         //   HPACK, every head/tail on the connection, and the worker ledger.
         //   Reserve before concatenation; on breach reset THIS stream only.
         //   The grown backlog replaces the current one in the footprint.
         $retained = $Stream->measure();
         $backlog = strlen($Stream->backlog);
         $bytes = strlen($payload);
         if (
            $bytes > PHP_INT_MAX - $backlog
            || $H2->permit(
               $Stream->Buffers,
               $retained - Buffers::weigh($backlog) + Buffers::weigh($backlog + $bytes)
            ) === false
         ) {
            $this->abort();
            return false;
         }

         // ! Stall clock — a write that PARKS bytes into an empty backlog
         //   opens a fresh flow-control period (drain() itself advances the
         //   clock on every real consumption)
         $vacant = $Stream->backlog === '';

         $Stream->backlog .= $payload;
         $this->wrote = time();
         // ? Keep SSE events parked on `$Stream->backlog` while TCP is already
         //   backpressured (`H-HSC-28`): overflow resets only this SSE stream
         //   via `$this->abort()` instead of overflowing `$Connection->pendingBuffer`
         //   and killing sibling multiplexed HTTP/2 streams.
         if (self::$HasPending === null) {
            $PendingRef = Closure::bind(
               static function & (): bool {
                  return Packages::$hasPendingResponses;
               },
               null,
               Packages::class
            );
            self::$hasPendingResponses = &$PendingRef();
            self::$HasPending = Closure::bind(
               static function (object $Package): bool {
                  /** @var Packages $Package */
                  if (Packages::$PendingWatch === null || count(Packages::$PendingWatch) === 0) {
                     Packages::$PendingWatch = null;
                     Packages::$hasPendingResponses = false;

                     return false;
                  }

                  return $Package->Transfer !== null && $Package->Transfer->pendingResponses !== [];
               },
               null,
               Packages::class
            );
         }
         if (
            $Connection->pendingBuffer !== ''
            || (self::$hasPendingResponses && (self::$HasPending)($Connection))
            || $Connection->writeRegistered
         ) {
            if ($vacant && $Stream->backlog !== '') {
               $Stream->drained = time();
            }
            if ($H2->outbox !== '') {
               $buffer = $H2->outbox;
               $H2->outbox = '';

               return $Connection->writing($Connection->Socket, strlen($buffer), $buffer);
            }

            return true;
         }

         [$frames, ] = $H2->drain($Stream, $this->stream);

         $buffer = "{$H2->outbox}{$frames}";
         $H2->outbox = '';

         if ($vacant && $Stream->backlog !== '') {
            $Stream->drained = time();
         }

         if ($buffer === '') {
            return true;
         }

         // :
         return $Connection->writing($Connection->Socket, strlen($buffer), $buffer);
      }

      // # HTTP/1.1 — one chunk per payload
      $chunk = dechex(strlen($payload)) . "\r\n{$payload}\r\n";

      $this->wrote = time();

      // :
      return $Connection->writing($Connection->Socket, strlen($chunk), $chunk);
   }
}
