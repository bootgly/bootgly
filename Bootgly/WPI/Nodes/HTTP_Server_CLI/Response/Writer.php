<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use const PHP_INT_MAX;
use function count;
use function dechex;
use function hrtime;
use function intdiv;
use function is_array;
use function is_resource;
use function is_string;
use function max;
use function pack;
use function preg_match;
use function strlen;
use function strspn;
use function substr;
use function time;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use WeakReference;

use Bootgly\ACI\Events\Delay;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;


/**
 * Low-level streaming response writer opened inside `Response::defer()` via
 * `$Response->open()`.
 *
 * Works identically across HTTP/2 (`HEADERS` without `END_STREAM`, incremental
 * `DATA` frames, optional trailing `HEADERS(END_STREAM)`) and HTTP/1.1
 * (`Transfer-Encoding: chunked`, optional validated chunked trailers).
 *
 * Unlike callback-based `SSE::open()`, opening a `Writer` keeps the deferred
 * Fiber's `Cancellation` generation live so peer `RST_STREAM` and TCP
 * disconnects cancel or evict the handler cleanly through Pre-Phase 3
 * `Cancellation`/`Evictions`, leaving zero leaked Fibers, timers, or
 * `Buffers` reservations.
 */
final class Writer implements Disconnecting, Resuming
{
   /** Minimum confirmed drained bytes required to refresh the stall clock (H-HSC-22). */
   private const int PROGRESS_QUANTUM = 16_384;
   /** Lowercase RFC 9110 token characters valid in HTTP/2 and HTTP/1.1 trailer names. */
   private const string LOWER_TCHAR = "!#\$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz";
   /**
    * Header field names forbidden in HTTP/2 & HTTP/1.1 trailers (RFC 9113 §8.2.2
    * connection-specific fields + RFC 9110 §6.5.1 framing/routing/trailer fields).
    *
    * @var array<string, true>
    */
   private const array FORBIDDEN_TRAILERS = [
      'connection' => true,
      'content-length' => true,
      'host' => true,
      'keep-alive' => true,
      'proxy-connection' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
   ];

   // * Config
   /** Per-stream pending-output watermark in bytes before `write()` parks the Fiber. */
   public private(set) int $watermark;

   // * Metadata
   /** Whether the response stream has closed or aborted. */
   public private(set) bool $closed = false;
   /** Whether the response stream was aborted (`abort()`) rather than closed cleanly. */
   public private(set) bool $aborted = false;
   /** Total response body bytes written through this writer. */
   public private(set) int $written = 0;

   private null|Connection $Connection;
   private null|Decoder_HTTP2 $H2;
   private null|Stream $Stream;
   private int $stream;
   private bool $headOnly;
   private bool $chunked;
   private bool $closeAfter;
   /** @var Closure(Delay): bool */
   private Closure $Pause;
   private Cancellation $OwnerLease;
   /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
   private null|WeakReference $Fiber = null;
   private null|Cancellation $Lease = null;
   private bool $awaiting = false;
   private bool $woken = false;
   /** Cumulative nanoseconds spent parked inside `wait()` since the last >= 16 KiB confirmed drain. */
   private int $stalledNS = 0;
   /** Confirmed drained bytes at the start (or last >= 16 KiB quantum refresh) of the current stall. */
   private int $stallBaseline = 0;

   /** @var null|Closure(Decoder_HTTP2, bool, bool, int): void */
   private static null|Closure $ParkHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int): int */
   private static null|Closure $TakeHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int): int */
   private static null|Closure $OffsetHTTP2 = null;
   /** @var null|Closure(Decoder_HTTP2, int, int): void */
   private static null|Closure $ReconcileHTTP2 = null;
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


   /**
    * @internal Opened through `Response::open()`.
    *
    * @param Closure(Delay): bool $Pause
    */
   public function __construct (
      Connection $Connection,
      int $code,
      string $status,
      Header $Header,
      int $stream,
      bool $headOnly,
      bool $chunked,
      bool $closeAfter,
      int $watermark,
      Closure $Pause,
      Cancellation $OwnerLease,
      null|Decoder_HTTP2 $H2 = null,
      null|Stream $Stream = null,
   )
   {
      // * Config
      $this->watermark = max(1, $watermark);

      // * Metadata
      $this->Connection = $Connection;
      $this->H2 = $H2;
      $this->Stream = $Stream;
      $this->stream = $stream;
      $this->headOnly = $headOnly;
      $this->chunked = $chunked;
      $this->closeAfter = $closeAfter;
      $this->Pause = $Pause;
      $this->OwnerLease = $OwnerLease;

      // @ Emit the response head immediately
      if ($this->stream !== 0) {
         if (
            $H2 === null
            || $Stream === null
            || ($H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            $this->closed = true;
            return;
         }

         $block = Encoder_HTTP2::compress($code, $Header->raw, null);
         $limit = max(1, $H2->Remote->frame);

         // ?: HEAD finishes at the header block (END_STREAM on HEADERS)
         if ($headOnly) {
            $this->closed = true;
            $Stream->responded = true;
            $Stream->deadline = 0;
            $Stream->idleDeadline = 0;
            // @ Detach owner lease BEFORE Stream::close() / park() so normal
            //   stream completion never triggers transport-loss cancellation.
            Ownership::detach($Stream, $this->OwnerLease);
            Ownership::detach($Connection, $this->OwnerLease);

            $outbox = $H2->outbox;
            $H2->outbox = '';
            $head = Encoder_HTTP2::pack($this->stream, $block, $limit, HTTP2::FLAG_END_STREAM);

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
            $Stream->close();

            if (self::check($Connection)) {
               $H2->outbox = "{$outbox}{$head}{$H2->outbox}";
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
            return;
         }

         $Stream->sustained = true;
         $Stream->responded = true;
         $Stream->Owner = $this;

         $head = $H2->outbox . Encoder_HTTP2::pack($this->stream, $block, $limit);
         $H2->outbox = '';

         $written = $Connection->writing($Connection->Socket, strlen($head), $head);
         if (
            $written === false
            || $this->closed // @phpstan-ignore booleanOr.rightAlwaysFalse (writing() may tear down re-entrantly)
            || self::check($Connection) === false
         ) {
            $this->disconnect();
         }

         return;
      }

      // # HTTP/1.1 / HTTP/1.0 head
      $head = "HTTP/1.1 {$status}\r\n{$Header->raw}\r\n\r\n";
      if (self::check($Connection) === false) {
         $this->closed = true;
         return;
      }

      $written = $Connection->writing($Connection->Socket, strlen($head), $head);
      if (
         $written === false
         || self::check($Connection) === false // @phpstan-ignore identical.alwaysFalse (writing() may close or reject $Connection re-entrantly)
      ) {
         $this->closed = true;
         return;
      }

      if ($headOnly) {
         $this->closed = true;
         Ownership::detach($Connection, $this->OwnerLease);
         if ($closeAfter) {
            $Connection->closeAfterDrain = true;
            $Connection->closeAfterWrite = true;
            if ($Connection->pendingBuffer === '') {
               self::settle($Connection);
            }
         }
         return;
      }

      // @ Install on `$Connection->decoded` so `Packages::drain()` invokes
      //   `resume()` when TCP `pendingBuffer` clears, and `Connection::close()`
      //   invokes `disconnect()` on peer loss. `Decoder_Holding` stays on
      //   `$Connection->Decoder` to hold pipelined requests in order.
      $Connection->decoded = $this;
   }

   /**
    * Validate outgoing trailer fields against RFC 9113 §8.2 + RFC 9110 §6.5.1.
    *
    * @param array<array-key, mixed> $trailers
    *
    * @return list<array{0: string, 1: string}> Normalized `[name, value]` pairs.
    *
    * @throws InvalidArgumentException When any trailer name or value is invalid or forbidden.
    */
   public static function validate (array $trailers): array
   {
      $pairs = [];

      foreach ($trailers as $name => $rawValue) {
         if (is_string($name) === false || $name === '') {
            throw new InvalidArgumentException('Trailer field name must be a non-empty string.');
         }
         if ($name[0] === ':') {
            throw new InvalidArgumentException("Pseudo-header '{$name}' is forbidden in HTTP trailers.");
         }
         if (strspn($name, self::LOWER_TCHAR) !== strlen($name)) {
            throw new InvalidArgumentException(
               "Trailer field name '{$name}' must be a lowercase RFC 9110 token."
            );
         }
         if (isSet(self::FORBIDDEN_TRAILERS[$name])) {
            throw new InvalidArgumentException(
               "Header field '{$name}' is forbidden in HTTP trailers."
            );
         }

         $values = is_array($rawValue) ? $rawValue : [$rawValue];
         if ($values === []) {
            throw new InvalidArgumentException(
               "Trailer field '{$name}' must provide at least one string value."
            );
         }

         foreach ($values as $value) {
            if (is_string($value) === false) {
               throw new InvalidArgumentException(
                  "Trailer field '{$name}' value must be a string."
               );
            }
            if (
               $value !== ''
               && (
                  $value[0] === ' '
                  || $value[0] === "\t"
                  || $value[-1] === ' '
                  || $value[-1] === "\t"
               )
            ) {
               throw new InvalidArgumentException(
                  "Trailer field '{$name}' value must not have leading or trailing whitespace."
               );
            }
            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
               throw new InvalidArgumentException(
                  "Trailer field '{$name}' value contains forbidden control characters."
               );
            }

            $pairs[] = [$name, $value];
         }
      }

      // :
      return $pairs;
   }

   /**
    * Write one response body chunk, parking the deferred Fiber when pending
    * output reaches `$watermark` (respecting HTTP/2 stream/connection send
    * windows and TCP write backlog).
    *
    * @return bool `true` when accepted, `false` when the stream/connection closed or stalled.
    *
    * @throws LogicException When called outside the live `Response::defer()` Fiber that opened this writer.
    * @throws Eviction When the client departed with `evict: true`.
    */
   public function write (string $data): bool
   {
      if (Evictions::$pending > 0) {
         Evictions::check();
      }

      if ($this->closed) {
         return false;
      }

      $Fiber = Fiber::getCurrent();
      $Token = $Fiber === null ? null : Cancellation::fetch($Fiber);
      if (
         $Fiber === null
         || $Token === null
         || $Token !== $this->OwnerLease
         || $Token->check()
      ) {
         if ($this->OwnerLease->cancelled) {
            return false;
         }
         throw new LogicException(
            'Response\Writer::write() must be called inside the live Response::defer() Fiber that opened it.'
         );
      }
      unset($Fiber, $Token);

      if ($data === '' || $this->headOnly) {
         return true;
      }

      $length = strlen($data);
      $offset = 0;

      // @@ Slice large writes to `$watermark` so backpressure applies incrementally
      while ($offset < $length) {
         if ($this->measure() >= $this->watermark) {
            if ($this->wait() === false) {
               return false;
            }
         }

         $remaining = $length - $offset;
         $size = $remaining > $this->watermark ? $this->watermark : $remaining;
         $slice = ($offset === 0 && $size === $length)
            ? $data
            : substr($data, $offset, $size);
         $offset += $size;

         if ($this->emit($slice) === false) {
            return false;
         }

         // @ Backpressure: park as soon as pending output hits `$watermark`
         if ($this->measure() >= $this->watermark) {
            if ($this->wait() === false) {
               return false;
            }
         }
      }

      // :
      return true;
   }

   /**
    * Finish the response stream cleanly, emitting optional validated trailers
    * with `END_STREAM` (HTTP/2) or the chunked trailer section (HTTP/1.1).
    *
    * On HTTP/2, if the peer has not yet finished sending the request body
    * (`$Stream->ended === false`), emits `RST_STREAM(NO_ERROR)` and settles
    * early-answer accounting (RFC 9113 §8.1).
    *
    * @param array<string, string|array<int, string>> $trailers
    *
    * @throws InvalidArgumentException When any trailer is malformed or forbidden.
    * @throws LogicException When trailers are supplied on an HTTP/1.0 response.
    */
   public function close (array $trailers = []): void
   {
      $pairs = $trailers === [] ? [] : self::validate($trailers);

      if ($pairs !== [] && $this->stream === 0 && $this->chunked === false && $this->headOnly === false) {
         throw new LogicException('HTTP/1.0 responses do not support trailing header fields.');
      }

      if ($this->closed) {
         return;
      }
      $this->closed = true;

      $Connection = $this->Connection;

      // # HTTP/2
      if ($this->stream !== 0) {
         $H2 = $this->H2;
         $Stream = $this->Stream;
         $this->H2 = null;
         $this->Stream = null;
         $this->Connection = null;

         if (
            $H2 === null
            || $Stream === null
            || $Connection === null
            || ($H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            return;
         }

         $trailerBlock = $pairs === [] ? null : HPACK::encode($pairs);
         $Stream->Owner = null;
         $Stream->sustained = false;
         $Stream->deadline = 0;
         $Stream->idleDeadline = 0;

         // @ Detach owner lease BEFORE parking or closing `$Stream` so normal
         //   stream completion never cancels the succeeding generation or fires
         //   spurious `Evictions::evict()` during post-close handler cleanup.
         Ownership::detach($Stream, $this->OwnerLease);
         Ownership::detach($Connection, $this->OwnerLease);

         // ?: Window-starved tail still parked in `$Stream->backlog` — hand
         //    optional trailers to `Decoder_HTTP2::drain()` / `pump()` and arm
         //    the output stall deadline; `pump()` will emit END_STREAM (and
         //    `RST_STREAM(NO_ERROR)` if early) when peer credit arrives.
         if ($Stream->backlog !== '') {
            if ($Stream->Reader !== null) {
               $Stream->Reader->close();
               $Stream->Reader = null;
            }
            if ($Stream->drained === 0) {
               $Stream->drained = time() - intdiv($this->stalledNS, 1_000_000_000);
            }
            $Stream->trailers = $trailerBlock;
            self::park($H2, false, false);
            return;
         }

         $outbox = $H2->outbox;
         $H2->outbox = '';
         $limit = max(1, $H2->Remote->frame);
         $frames = $trailerBlock !== null
            ? Encoder_HTTP2::pack($this->stream, $trailerBlock, $limit, HTTP2::FLAG_END_STREAM)
            : Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $this->stream, '');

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
         $Stream->close();

         if (self::check($Connection)) {
            $H2->outbox = "{$outbox}{$frames}{$H2->outbox}";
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

         return;
      }

      // # HTTP/1.1 / HTTP/1.0
      $this->Connection = null;
      if ($Connection !== null && $Connection->decoded === $this) {
         $Connection->decoded = null;
      }

      if ($Connection === null || self::check($Connection) === false) {
         return;
      }

      Ownership::detach($Connection, $this->OwnerLease);

      if ($this->headOnly === false && $this->chunked) {
         $tail = "0\r\n";
         foreach ($pairs as [$name, $value]) {
            $tail .= "{$name}: {$value}\r\n";
         }
         $tail .= "\r\n";

         $Connection->writing($Connection->Socket, strlen($tail), $tail);
      }

      if ($this->closeAfter && self::check($Connection)) { // @phpstan-ignore booleanAnd.rightAlwaysTrue (writing() may close or reject $Connection re-entrantly)
         $Connection->closeAfterDrain = true;
         $Connection->closeAfterWrite = true;
         if ($Connection->pendingBuffer === '') {
            self::settle($Connection);
         }
      }
   }

   /**
    * Abort an open streamed response after its head was committed:
    * - HTTP/2: emits `RST_STREAM($Error)` and releases the stream cleanly;
    * - HTTP/1.1: closes the TCP connection WITHOUT the terminal `0\r\n\r\n`
    *   chunk so the peer observes premature truncation.
    */
   public function abort (Errors $Error = Errors::Cancel): void
   {
      if ($this->closed) {
         return;
      }
      $this->closed = true;
      $this->aborted = true;

      $Connection = $this->Connection;

      // # HTTP/2
      if ($this->stream !== 0) {
         $H2 = $this->H2;
         $Stream = $this->Stream;
         $this->H2 = null;
         $this->Stream = null;
         $this->Connection = null;

         if (
            $H2 === null
            || $Stream === null
            || $Connection === null
            || ($H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            return;
         }

         $Stream->trailers = null;
         $Stream->Owner = null;
         $Stream->sustained = false;
         $Stream->deadline = 0;
         $Stream->idleDeadline = 0;

         // @ Detach owner lease BEFORE Stream::close() so handler-initiated
         //   abort does not trigger client-departure Eviction during cleanup.
         Ownership::detach($Stream, $this->OwnerLease);
         Ownership::detach($Connection, $this->OwnerLease);

         $frame = Frame::pack(
            HTTP2::FRAME_RST_STREAM,
            0,
            $this->stream,
            pack('N', $Error->value)
         );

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

         return;
      }

      // # HTTP/1.1 — close connection without `0\r\n\r\n`
      $this->Connection = null;
      if ($Connection !== null) {
         if ($Connection->decoded === $this) {
            $Connection->decoded = null;
         }
         Ownership::detach($Connection, $this->OwnerLease);
         $Connection->close();
      }
   }

   /**
    * Transport teardown (`Disconnecting`): idempotent, no wire writes.
    */
   public function disconnect (): void
   {
      $this->closed = true;

      if ($this->stream === 0 && $this->Connection !== null && $this->Connection->decoded === $this) {
         $this->Connection->decoded = null;
      }

      $this->H2 = null;
      $this->Stream = null;
      $this->Connection = null;

      $this->wake();
   }

   /**
    * TCP write-buffer drained (`Resuming`, HTTP/1.1): wake a Fiber parked on
    * backpressure so it can continue writing.
    */
   public function resume (): void
   {
      if ($this->closed) {
         return;
      }

      if ($this->measure() < $this->watermark) {
         $this->wake();
      }
   }

   /**
    * Admit one bounded slice (`<= $watermark`) into the HTTP/2 or HTTP/1.1 transport.
    */
   private function emit (string $slice): bool
   {
      $Connection = $this->Connection;
      if ($Connection === null || self::check($Connection) === false) {
         $this->disconnect();
         return false;
      }

      // # HTTP/2
      if ($this->stream !== 0) {
         $H2 = $this->H2;
         $Stream = $this->Stream;
         if (
            $H2 === null
            || $Stream === null
            || ($H2->Streams[$this->stream] ?? null) !== $Stream
         ) {
            $this->disconnect();
            return false;
         }

         $retained = $Stream->measure();
         $backlog = strlen($Stream->backlog);
         $bytes = strlen($slice);
         if (
            $bytes > PHP_INT_MAX - $backlog
            || $H2->permit(
               $Stream->Buffers,
               $retained - Buffers::weigh($backlog) + Buffers::weigh($backlog + $bytes)
            ) === false
         ) {
            $this->abort(Errors::Cancel);
            return false;
         }

         $vacant = $Stream->backlog === '';
         $Stream->backlog .= $slice;
         $this->written += $bytes;
         $Connection->used = time();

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
               $Stream->drained = time() - intdiv($this->stalledNS, 1_000_000_000);
            }
            if ($H2->outbox !== '') {
               $buffer = $H2->outbox;
               $H2->outbox = '';
               if ($Connection->writing($Connection->Socket, strlen($buffer), $buffer) === false) {
                  $this->disconnect();
                  return false;
               }
            }
            return true;
         }

         [$frames, ] = $H2->drain($Stream, $this->stream);
         $buffer = "{$H2->outbox}{$frames}";
         $H2->outbox = '';

         if ($vacant && $Stream->backlog !== '') {
            $Stream->drained = time() - intdiv($this->stalledNS, 1_000_000_000);
         }

         if ($buffer === '') {
            return true;
         }

         if ($Connection->writing($Connection->Socket, strlen($buffer), $buffer) === false) {
            $this->disconnect();
            return false;
         }

         return true;
      }

      // # HTTP/1.1 / HTTP/1.0
      $bytes = strlen($slice);
      $wire = $this->chunked
         ? dechex($bytes) . "\r\n{$slice}\r\n"
         : $slice;

      if ($Connection->writing($Connection->Socket, strlen($wire), $wire) === false) {
         $this->disconnect();
         return false;
      }

      $this->written += $bytes;
      $Connection->used = time();

      // :
      return true;
   }

   /**
    * Park the deferred Fiber until pending output drops below `$watermark`,
    * enforcing `TCP_Server_CLI::$maxWriteWallTime` against silent, zero-window,
    * and sub-quantum (`< 16 KiB`) trickle stalls (`H-HSC-22`).
    *
    * Charges ONLY time actually spent parked inside `wait()` while backpressured
    * (`$stalledNS`), never server-side producer idle pauses (`$pending === 0`).
    */
   private function wait (): bool
   {
      $confirmed = max(0, $this->written - $this->measure());
      if ($confirmed - $this->stallBaseline >= self::PROGRESS_QUANTUM) {
         $this->stalledNS = 0;
         $this->stallBaseline = $confirmed;
      }

      // @@
      while ($this->closed === false && $this->measure() >= $this->watermark) {
         $Connection = $this->Connection;
         if ($Connection === null || self::check($Connection) === false) {
            $this->disconnect();
            return false;
         }
         if (
            $this->stream !== 0
            && ($this->H2 === null || $this->Stream === null || ($this->H2->Streams[$this->stream] ?? null) !== $this->Stream)
         ) {
            $this->disconnect();
            return false;
         }

         $wallLimit = max(1, TCP_Server_CLI::$maxWriteWallTime);
         $wallLimitNS = $wallLimit * 1_000_000_000;
         $confirmed = max(0, $this->written - $this->measure());
         if ($confirmed - $this->stallBaseline >= self::PROGRESS_QUANTUM) {
            $this->stalledNS = 0;
            $this->stallBaseline = $confirmed;
         }
         if ($this->stalledNS >= $wallLimitNS) {
            $this->abort(Errors::EnhanceYourCalm);
            return false;
         }

         $Fiber = Fiber::getCurrent();
         $Token = $Fiber === null ? null : Cancellation::fetch($Fiber);
         if ($Fiber === null || $Token === null || $Token->check()) {
            return false;
         }

         /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
         $this->Fiber = WeakReference::create($Fiber);
         $this->Lease = $Token;
         $this->awaiting = true;
         $this->woken = false;
         // ! Release local Fiber handle before suspension (prevents self-cycle on cancel)
         unset($Fiber, $Token);

         $parkStart = (int) hrtime(true);
         try {
            $remainingSec = max(0.05, ($wallLimitNS - $this->stalledNS) / 1_000_000_000);
            $parked = ($this->Pause)(new Delay($remainingSec));
         }
         finally {
            $this->awaiting = false;
            $this->woken = false;
            $this->Fiber = null;
            $this->Lease = null;
         }

         if ($parked === false || $this->closed || $this->OwnerLease->check()) {
            return false;
         }

         $this->stalledNS += max(0, (int) hrtime(true) - $parkStart);
         $confirmed = max(0, $this->written - $this->measure());
         if ($confirmed - $this->stallBaseline >= self::PROGRESS_QUANTUM) {
            $this->stalledNS = 0;
            $this->stallBaseline = $confirmed;
         }
         else if ($this->stalledNS >= $wallLimitNS) {
            $this->abort(Errors::EnhanceYourCalm);
            return false;
         }
      }

      if ($this->closed === false) {
         $pending = $this->measure();
         $confirmed = max(0, $this->written - $pending);
         $quantumMet = ($confirmed - $this->stallBaseline) >= self::PROGRESS_QUANTUM;
         if ($quantumMet) {
            $this->stalledNS = 0;
            $this->stallBaseline = $confirmed;
         }
         else if (
            $pending === 0
            && $this->stream !== 0
            && $this->H2 !== null
            && $this->Stream !== null
            && $this->H2->window >= self::PROGRESS_QUANTUM
            && $this->Stream->window >= self::PROGRESS_QUANTUM
         ) {
            $this->stalledNS = 0;
            $this->stallBaseline = $confirmed;
         }
      }

      // :
      return $this->closed === false;
   }

   /**
    * Measure currently pending outbound bytes for this stream (subtracting
    * lazy-compaction cursor offsets in `Decoder_HTTP2::$backlogOffsets`).
    */
   private function measure (): int
   {
      $pending = 0;
      if ($this->Stream !== null && $this->Stream->backlog !== '') {
         $backlogLen = strlen($this->Stream->backlog);
         $offset = $this->H2 !== null ? self::offset($this->H2, $this->stream) : 0;
         $pending += max(0, $backlogLen - $offset);
      }
      if ($this->Connection !== null) {
         $pending += strlen($this->Connection->pendingBuffer);
      }

      // :
      return $pending;
   }

   /**
    * Schedule the parked writer Fiber on the worker reactor once per park.
    */
   private function wake (): void
   {
      if (
         $this->awaiting === false
         || $this->woken
         || $this->Fiber === null
         || isSet(TCP_Server_CLI::$Event) === false
      ) {
         return;
      }

      if ($this->closed === false && $this->measure() >= $this->watermark) {
         return;
      }

      $Fiber = $this->Fiber->get();
      if (
         $Fiber === null
         || $Fiber->isSuspended() === false
         || ($this->Lease !== null && Cancellation::fetch($Fiber) !== $this->Lease)
      ) {
         return;
      }

      $this->woken = true;
      TCP_Server_CLI::$Event->schedule($Fiber, null);
   }

   private static function check (Connection $Connection): bool
   {
      return $Connection->rejected === false
         && $Connection->status <= Connections::STATUS_ESTABLISHED
         && $Connection->lingering === 0
         && is_resource($Connection->Socket);
   }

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

   private static function offset (Decoder_HTTP2 $H2, int $stream): int
   {
      self::$OffsetHTTP2 ??= Closure::bind(
         static fn (Decoder_HTTP2 $H2, int $stream): int => $H2->backlogOffsets[$stream]['offset'] ?? 0,
         null,
         Decoder_HTTP2::class
      );

      return (self::$OffsetHTTP2)($H2, $stream);
   }

   private static function reconcile (Decoder_HTTP2 $H2, int $stream, int $supply): void
   {
      self::$ReconcileHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, int $supply): void {
            if ($H2->incompleteCount > 0) {
               $H2->incompleteCount--;
            }
            $H2->Bodies->remember($stream, $supply, $H2->supply);
            $H2->Bodies->expect($supply, $H2->supply);
            $H2->watch();
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$ReconcileHTTP2)($H2, $stream, $supply);
   }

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

   private static function curb (Decoder_HTTP2 $H2): bool
   {
      self::$CurbHTTP2 ??= Closure::bind(
         static fn (Decoder_HTTP2 $H2): bool => $H2->curb(),
         null,
         Decoder_HTTP2::class
      );

      return (self::$CurbHTTP2)($H2);
   }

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

   private static function settle (Connection $Connection): void
   {
      self::$Settle ??= Closure::bind(
         static function (Connection $Connection): void {
            Connection::settle($Connection);
         },
         null,
         Connection::class
      );
      (self::$Settle)($Connection);
   }
}
