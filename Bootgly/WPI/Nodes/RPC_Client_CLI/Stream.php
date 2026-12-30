<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI;


use const PHP_INT_MAX;
use function hrtime;
use function is_array;
use function is_int;
use function is_string;
use function min;
use function ord;
use function str_starts_with;
use function strlen;
use function strspn;
use function substr;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use WeakReference;

use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds as ProtobufKinds;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as Answer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;


/**
 * Live gRPC over HTTP/2 call stream supporting all four RPC cardinalities
 * (`Unary`, `ServerStream`, `ClientStream`, `BidiStream`), concurrent
 * multiplexing over a single shared HTTP/2 connection, per-call monotonic
 * deadlines (`grpc-timeout`), per-call cancellation (`RST_STREAM(CANCEL)`),
 * per-message gzip compression, and incremental flow-controlled backpressure.
 *
 * All wire buffers, transport handles, and metadata containers redact sensitive
 * payloads and `-bin` headers on debug dumps.
 *
 * @template T of Message
 */
final class Stream
{
   use Redactable;


   /** Outbound client-streaming buffer watermark in bytes before `send()` applies backpressure. */
   private const int OUTBOUND_WATERMARK = 262_144;
   /** Inbound unread high-water mark (bytes) before pausing per-stream HTTP/2 window replenishment. */
   private const int INBOUND_HIGH_WATER = 65_536;
   /** Compaction threshold (bytes) for inbound/outbound cursor buffers. */
   private const int COMPACT_THRESHOLD = 65_536;
   /** Maximum discarded body bytes accepted on a non-200 HTTP response before cancelling the stream. */
   private const int NON_OK_BODY_LIMIT = 65_536;
   /** Allowed gRPC metadata key characters (`[0-9a-z_.-]`). */
   private const string KEY_CHARS = '0123456789abcdefghijklmnopqrstuvwxyz_.-';
   /**
    * HTTP transport headers excluded from gRPC response `Metadata` and
    * Trailers-Only custom metadata.
    *
    * @var array<string,true>
    */
   private const array EXCLUDED_HEADERS = [
      'accept-encoding' => true,
      'cache-control' => true,
      'connection' => true,
      'content-encoding' => true,
      'content-length' => true,
      'content-type' => true,
      'date' => true,
      'host' => true,
      'keep-alive' => true,
      'server' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
      'user-agent' => true,
      'vary' => true,
   ];

   // * Config
   /**
    * Concrete proto3 response message class.
    *
    * @var class-string<T>
    */
   public readonly string $response;
   /** Maximum permitted inbound wire and decompressed message size in bytes. */
   public readonly int $maxReceiveSize;
   /** Maximum permitted outbound wire and uncompressed message size in bytes. */
   public readonly int $maxSendSize;
   /** Default per-message gzip opt-in for outbound client-streaming frames. */
   public readonly bool $compress;
   /** Monotonic `hrtime(true)` deadline in nanoseconds, or `null` when unbounded. */
   public readonly null|int $deadline;

   // * Data
   #[Secret]
   private HTTP_Client_CLI $Client;
   #[Secret]
   private null|HTTP $Resource;
   /** @var Closure(self<T>):void */
   private Closure $Release;

   // * Metadata
   /** Whether this stream accepts outbound `send()` / `finish()` calls (`ClientStream` / `BidiStream`). */
   public readonly bool $streaming;
   /** Underlying HTTP/2 response handle for this stream. */
   #[Secret]
   private Answer $HTTPResponse;
   /** Initial server response metadata (populated as soon as response `HEADERS` arrive). */
   public private(set) Metadata $Headers;
   /** Trailing server response metadata (populated upon stream completion). */
   public private(set) Metadata $Trailers;
   /** Canonical terminal gRPC `Status` once settled, or `null` while open. */
   public private(set) null|Status $Status = null;
   /** Whether this stream has reached a terminal state. */
   public private(set) bool $completed = false;
   /** Whether this stream was cancelled locally via `cancel()`. */
   public private(set) bool $cancelled = false;
   /** Whether the client outbound half-stream was explicitly closed via `finish()` (or started closed). */
   public private(set) bool $finished = false;
   /** Unconsumed inbound LPM byte buffer. */
   #[Secret]
   private string $inbound = '';
   /** Read cursor inside `$inbound` for amortized O(N) `Wire::extract()`. */
   private int $inboundOffset = 0;
   /** Whether per-stream HTTP/2 inbound delivery & `WINDOW_UPDATE` replenishment are currently paused. */
   private bool $inboundPaused = false;
   /** Inbound bytes accepted locally while holding HTTP/2 stream `WINDOW_UPDATE` credit. */
   private int $unacked = 0;
   /** Discarded body bytes observed on a non-200 HTTP response. */
   private int $discarded = 0;
   /** Queued outbound LPM byte buffer for client/bidi streaming. */
   #[Secret]
   private string $outbound = '';
   /** Read cursor inside `$outbound`. */
   private int $outboundOffset = 0;
   /** Whether outbound `$Source` should emit `null` (`END_STREAM`) once `$outbound` drains. */
   private bool $outboundEnded = false;
   /** Whether initial response headers have been inspected. */
   private bool $headed = false;
   /** Negotiated server response `grpc-encoding` (`'gzip'` or `null`). */
   private null|string $responseEncoding = null;
   /** Whether outbound request headers advertised `grpc-encoding: gzip`. */
   private bool $requestGzip = false;
   /** Whether the per-call monotonic deadline expired. */
   private bool $timedOut = false;
   /** Armed per-call monotonic deadline timer ID on `$Client->Event` (`0` = none). */
   private int $timerId = 0;
   /** Idempotency flag for `$Release`. */
   private bool $released = false;
   /** Pre-completion inbound framing/limit/header violation recorded inside `$Sink`. */
   private null|Status $Fault = null;
   /** Cached wake predicate closure for `receive()` (avoids per-call allocation). */
   private null|Closure $Ready = null;


   /**
    * @param HTTP_Client_CLI $Client Underlying HTTP/2 client engine.
    * @param null|HTTP $Resource Adopted-reactor HTTP response resource inside `defer()`, or `null`.
    * @param string $method Canonical gRPC method path (`/<Service>/<Method>`).
    * @param class-string<T> $response Concrete proto3 response message class.
    * @param array<string,string|array<int,string>> $headers Wire-ready gRPC request headers.
    * @param null|string $body Complete framed LPM body for unary/server-streaming, or `null` for client/bidi streaming.
    * @param int $maxReceiveSize Maximum inbound message size in bytes.
    * @param int $maxSendSize Maximum outbound message size in bytes.
    * @param bool $compress Default per-message outbound gzip opt-in.
    * @param bool $requestGzip Whether outbound request headers advertised `grpc-encoding: gzip`.
    * @param null|int $deadline Monotonic `hrtime(true)` deadline in nanoseconds, or `null`.
    * @param Closure(self<T>):void $Release Lifecycle release hook called once on terminal transition.
    */
   public function __construct (
      HTTP_Client_CLI $Client,
      null|HTTP $Resource,
      string $method,
      string $response,
      #[SensitiveParameter] array $headers,
      #[SensitiveParameter] null|string $body,
      int $maxReceiveSize,
      int $maxSendSize,
      bool $compress,
      bool $requestGzip,
      null|int $deadline,
      Closure $Release,
   )
   {
      // * Config
      $this->response = $response;
      $this->maxReceiveSize = $maxReceiveSize;
      $this->maxSendSize = $maxSendSize;
      $this->compress = $compress;
      $this->deadline = $deadline;

      // * Data
      $this->Client = $Client;
      $this->Resource = $Resource;
      $this->Release = $Release;

      // * Metadata
      $this->streaming = $body === null;
      $this->Headers = new Metadata;
      $this->Trailers = new Metadata;
      $this->finished = $body !== null;
      $this->outboundEnded = $body !== null;
      $this->requestGzip = $requestGzip;

      // @ Wire inbound `$Receive` sink (and outbound `$Send` source for client/bidi streaming)
      $Receive = function (
         #[SensitiveParameter] string $chunk,
         #[SensitiveParameter] Answer $Response,
      ): bool|int {
         return $this->absorb($chunk, $Response);
      };

      if ($Resource !== null) {
         $Resource->batch();
         $Resource->on(RequestEvents::Receive, $Receive);
         if ($body === null) {
            $Resource->on(RequestEvents::Send, function (int $budget): null|string {
               return $this->emit($budget);
            });
         }
         $HTTPResponse = $Resource->request('POST', $method, $headers, $body);
      }
      else {
         $Client->batch();
         $Client->on(RequestEvents::Receive, $Receive);
         if ($body === null) {
            $Client->on(RequestEvents::Send, function (int $budget): null|string {
               return $this->emit($budget);
            });
         }
         $Answer = $Client->request('POST', $method, $headers, $body);
         if ($Answer instanceof Answer === false) {
            throw new LogicException('RPC_Client_CLI: HTTP_Client_CLI left synchronous/batch mode.');
         }
         $HTTPResponse = $Answer;
      }

      $this->HTTPResponse = $HTTPResponse;

      // ? Synchronous dial refusal / failure settled before returning from request()
      if ($this->check()) {
         if (
            $HTTPResponse->code === 0
            && $HTTPResponse->refusal === null
            && $HTTPResponse->status === 'Connection Failed'
            && $deadline !== null
            && $deadline < PHP_INT_MAX
            && (int) hrtime(true) >= $deadline
         ) {
            $this->timedOut = true;
         }
         $this->settle();

         return;
      }

      // @ Arm per-call monotonic deadline timer isolated to THIS stream only
      if ($deadline !== null && $deadline < PHP_INT_MAX) {
         if ((int) hrtime(true) >= $deadline) {
            $this->expire();

            return;
         }

         $Ref = WeakReference::create($this);
         $this->timerId = $Client->Event->defer($deadline, static function () use ($Ref): void {
            $Self = $Ref->get();
            $Self?->expire();
         });
      }
   }

   public function __destruct ()
   {
      if ($this->timerId !== 0) {
         $this->Client->Event->cancel($this->timerId);
         $this->timerId = 0;
      }
   }

   /**
    * Encode, frame, and write one outbound message on a client-streaming or
    * bidirectional-streaming call.
    *
    * Applies flow-controlled backpressure when the outbound queue exceeds its
    * watermark and surfaces early server errors (including `:status: 200`
    * Trailers-Only errors) immediately without hanging until client EOF.
    *
    * @param Message $Message Protobuf message to send.
    * @param null|bool $compress Optional per-message gzip override (`null` inherits stream default).
    *
    * @return static
    *
    * @throws LogicException When called on a unary/server-streaming call or after `finish()`.
    * @throws Status On encoding/size error, early server error, deadline expiry, or cancellation.
    */
   public function send (
      #[SensitiveParameter] Message $Message,
      null|bool $compress = null,
   ): static
   {
      if ($this->streaming === false) {
         throw new LogicException('Cannot call send() on a unary or server-streaming gRPC call.');
      }
      if ($this->finished) {
         throw new LogicException('Cannot call send() after finish() on a gRPC stream.');
      }

      // ? Check local deadline expiry or already-settled stream (e.g. early Trailers-Only error, cancel, timeout)
      if ($this->deadline !== null && (int) hrtime(true) >= $this->deadline && $this->completed === false) {
         $this->expire();
      }
      if ($this->cancelled || $this->timedOut || $this->completed || $this->check()) {
         $this->settle();
         if ($this->Status !== null && $this->Status->Code !== Codes::Ok) {
            throw $this->Status;
         }

         throw new Status(
            Codes::Unavailable,
            'Server closed the gRPC stream before the client finished sending.'
         );
      }

      // @ Determine per-message compression flag
      $wantGzip = $compress ?? $this->compress;
      if ($wantGzip && $this->requestGzip === false) {
         throw new Status(
            Codes::InvalidArgument,
            'Per-message gzip compression requires opening the stream with compress: true.'
         );
      }

      // @ Serialize Protobuf payload and pack 5-byte LPM wire frame
      try {
         $payload = ProtobufWire::encode($Message, $this->maxSendSize);
      }
      catch (ProtobufFailure $Failure) {
         throw self::convert($Failure, outbound: true);
      }

      $frame = Wire::pack(
         $payload,
         compressed: $wantGzip,
         maxSize: $this->maxSendSize,
         encoding: $wantGzip ? Wire::ENCODING_GZIP : null,
      );

      // @ Enqueue outbound bytes (compact if cursor reached end)
      if ($this->outboundOffset >= strlen($this->outbound)) {
         $this->outbound = $frame;
         $this->outboundOffset = 0;
      }
      else {
         $this->outbound .= $frame;
      }

      // @ Wake transport and flush immediately
      $pushed = $this->pump();

      // ? Stream closed early while pushing (e.g. early `:status: 200` Trailers-Only error)
      if ($pushed === false || $this->check()) {
         $this->settle();
         if ($this->Status !== null && $this->Status->Code !== Codes::Ok) {
            throw $this->Status;
         }

         throw new Status(
            Codes::Unavailable,
            'Server closed the gRPC stream before the client finished sending.'
         );
      }

      // @@ Apply bounded flow-control backpressure while outbound backlog exceeds watermark
      while (
         (strlen($this->outbound) - $this->outboundOffset) > self::OUTBOUND_WATERMARK
         && $this->open()
      ) {
         $stepped = $this->advance(function (): bool {
            return (strlen($this->outbound) - $this->outboundOffset) <= self::OUTBOUND_WATERMARK
               || $this->open() === false;
         });

         if ($stepped === false) {
            if ($this->deadline !== null && (int) hrtime(true) >= $this->deadline) {
               $this->expire();
            }
            break;
         }
      }

      if ($this->open() === false) {
         $this->settle();
         if ($this->Status !== null && $this->Status->Code !== Codes::Ok) {
            throw $this->Status;
         }

         throw new Status(
            Codes::Unavailable,
            'Server closed the gRPC stream before the client finished sending.'
         );
      }

      // :
      return $this;
   }

   /**
    * Half-close the outbound client request stream (`END_STREAM`) and flush
    * promptly. Idempotent if already finished, completed, or cancelled.
    *
    * @return static
    */
   public function finish (): static
   {
      if ($this->finished || $this->completed || $this->cancelled) {
         return $this;
      }

      $this->finished = true;
      $this->outboundEnded = true;

      if ($this->timedOut === false && $this->check() === false) {
         $this->pump();
      }

      // :
      return $this;
   }

   /**
    * Receive and decode the next server response message from this stream.
    *
    * Drains complete buffered frames in amortized O(N) time before stepping
    * the shared multiplexed HTTP/2 client, replenishing per-stream HTTP/2
    * flow-control credit as frames are consumed. Returns `null` on clean `OK`
    * EOF with no remaining bytes; throws `Status` on any non-OK terminal status,
    * truncation, framing/codec violation, deadline expiry, or cancellation.
    *
    * @return null|T
    *
    * @throws Status On any non-OK gRPC status, codec error, deadline expiry, cancellation, or transport failure.
    */
   public function receive (): null|Message
   {
      // @@ Drain complete frames or advance shared multiplexed HTTP/2 connection
      while (true) {
         // ? Fail fast on local cancellation, deadline expiry, or inbound sink fault
         if ($this->cancelled || $this->timedOut || $this->Fault !== null) {
            $this->settle();
            /** @var Status $Status */
            $Status = $this->Status;
            throw $Status;
         }

         // @ Capture initial server metadata as soon as response HEADERS arrive
         if ($this->headed === false && $this->HTTPResponse->code > 0) {
            $this->inspect($this->HTTPResponse);
            $Fault = $this->Fault;
            if ($Fault !== null) {
               $this->abort($Fault);
               throw $Fault;
            }
         }

         // @ Drain next complete LPM frame from `$this->inbound` in amortized O(N) time
         $offset = $this->inboundOffset;
         try {
            $payload = Wire::extract(
               $this->inbound,
               $this->maxReceiveSize,
               $this->responseEncoding,
               $offset,
            );
         }
         catch (Status $Status) {
            $this->abort($Status);
            throw $Status;
         }
         $this->inboundOffset = $offset ?? 0;

         if ($payload !== null) {
            // @ Resume & replenish per-stream HTTP/2 window once buffered bytes drop below high-water
            if ($this->inboundPaused && (strlen($this->inbound) - $this->inboundOffset) < self::INBOUND_HIGH_WATER) {
               $this->replenish();
            }

            try {
               $Message = ProtobufWire::decode(
                  $payload,
                  $this->response,
                  $this->maxReceiveSize,
               );
            }
            catch (ProtobufFailure $Failure) {
               $Status = self::convert($Failure, outbound: false);
               $this->abort($Status);
               throw $Status;
            }

            // :
            return $Message;
         }

         // ? Resume a paused stream BEFORE checking EOF or waiting so queued `$Stream->chunks` drain
         if ($this->inboundPaused) {
            $this->replenish();
         }

         // ? No complete frame buffered: check whether the HTTP/2 stream settled
         if ($this->completed || $this->check()) {
            $this->settle();

            $truncated = $this->inboundOffset < strlen($this->inbound);
            $this->inbound = '';
            $this->inboundOffset = 0;

            /** @var Status $Status */
            $Status = $this->Status;
            if ($Status->Code !== Codes::Ok) {
               throw $Status;
            }
            if ($truncated) {
               $this->Status = new Status(
                  Codes::Internal,
                  'Truncated gRPC response frame at end of stream.',
                  $this->Trailers,
               );
               throw $this->Status;
            }

            // : Clean OK EOF
            return null;
         }

         // ? Check monotonic deadline before parking in `step()`
         if ($this->deadline !== null && (int) hrtime(true) >= $this->deadline) {
            $this->expire();
            /** @var Status $Status */
            $Status = $this->Status;
            throw $Status;
         }

         // @ Advance shared HTTP/2 connection until a complete frame, initial head, fault, settlement, or deadline arrives
         $this->Ready ??= function (): bool {
            return $this->Fault !== null
               || $this->cancelled
               || $this->timedOut
               || $this->completed
               || $this->check()
               || ($this->headed === false && $this->HTTPResponse->code > 0)
               || $this->peek();
         };
         $stepped = $this->advance($this->Ready);

         if ($stepped === false && $this->deadline !== null && (int) hrtime(true) >= $this->deadline && $this->open()) {
            $this->expire();
         }
      }
   }

   /**
    * Convenience terminator for unary and client-streaming `open()` handles:
    * closes the outbound half-stream (if open), reads the single expected
    * response message, verifies clean EOF, and returns a `Reply`.
    *
    * @return Reply<T>
    *
    * @throws Status On any non-OK status, missing response message, or unexpected second message.
    */
   public function wait (): Reply
   {
      if ($this->finished === false && $this->completed === false && $this->cancelled === false) {
         $this->finish();
      }

      $Message = $this->receive();
      if ($Message === null) {
         throw new Status(
            Codes::Internal,
            'Missing response message for unary gRPC call.',
            $this->Trailers,
         );
      }

      $Extra = $this->receive();
      if ($Extra !== null) {
         $this->cancel();

         throw new Status(
            Codes::Internal,
            'Received multiple response messages for unary gRPC call.',
            $this->Trailers,
         );
      }

      $Status = $this->Status ?? new Status(Codes::Ok, '', $this->Trailers);

      // :
      return new Reply($Message, $Status, $this->Headers, $this->Trailers);
   }

   /**
    * Cancel ONLY this gRPC call (`RST_STREAM(CANCEL)`), clearing its deadline
    * timer and leaving all sibling multiplexed streams on the same HTTP/2
    * connection untouched.
    *
    * @return bool `true` when this call was active and cancelled; `false` if already settled or cancelled.
    */
   public function cancel (): bool
   {
      if ($this->completed || $this->cancelled) {
         return false;
      }

      $this->cancelled = true;
      $this->outboundEnded = true;
      $this->inboundPaused = false;
      $this->unacked = 0;
      $this->inbound = '';
      $this->inboundOffset = 0;
      $this->outbound = '';
      $this->outboundOffset = 0;

      if ($this->timerId !== 0) {
         $this->Client->Event->cancel($this->timerId);
         $this->timerId = 0;
      }

      // ! Route through `$Resource->cancel()` only inside an active non-settled deferral;
      //   settled deferrals and teardown hooks cancel directly on `$Client` without throwing
      $Fiber = Fiber::getCurrent();
      if (
         $this->Resource !== null
         && $Fiber !== null
         && Cancellation::fetch($Fiber)?->check() === false
      ) {
         $this->Resource->cancel($this->HTTPResponse);
      }
      else {
         $this->Client->cancel($this->HTTPResponse);
      }

      $this->Status = new Status(Codes::Cancelled, 'gRPC call cancelled by client.');
      $this->completed = true;
      $this->release();

      // :
      return true;
   }

   /**
    * Trigger per-call monotonic deadline expiry (`RST_STREAM(CANCEL)` on THIS
    * stream only, never disturbing sibling streams). Preserves any wire response
    * that already completed before the timer callback ran.
    *
    * @internal
    */
   public function expire (): void
   {
      if ($this->completed || $this->cancelled) {
         return;
      }

      // ? Wire response already completed before timer fired: settle and preserve it
      if ($this->check()) {
         $this->settle();

         return;
      }

      $this->timedOut = true;
      $this->outboundEnded = true;
      $this->inboundPaused = false;
      $this->unacked = 0;
      $this->inbound = '';
      $this->inboundOffset = 0;
      $this->outbound = '';
      $this->outboundOffset = 0;

      if ($this->timerId !== 0) {
         $this->Client->Event->cancel($this->timerId);
         $this->timerId = 0;
      }

      // ! Direct Client->cancel() works safely inside reactor timer callbacks
      //   even on an adopted reactor where Fiber::getCurrent() === null
      $this->Client->cancel($this->HTTPResponse);

      $this->Status = new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
      $this->completed = true;
      $this->release();
   }

   /**
    * Translate an HTTP/2 client transport failure (`code === 0`) into a
    * canonical gRPC `Status` per the gRPC over HTTP/2 specification.
    *
    * @internal
    */
   public static function translate (#[SensitiveParameter] Answer $Response): Status
   {
      $status = $Response->status;

      if ($status === 'Timeout') {
         return new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
      }
      if ($status === 'Cancelled') {
         return new Status(Codes::Cancelled, 'gRPC call cancelled.');
      }
      if (
         $status === 'Response Too Large'
         || $status === 'Response Headers Too Large'
         || $status === 'Request Header Fields Too Large'
         || $status === 'Control Flood'
      ) {
         return new Status(Codes::ResourceExhausted, "gRPC transport limit exceeded: {$status}.");
      }
      if ($status === 'Invalid Response') {
         return new Status(Codes::Internal, 'Invalid HTTP/2 response from gRPC peer.');
      }
      if (str_starts_with($status, 'HTTP/2 Stream Error: ')) {
         $errorName = substr($status, 21);
         $Code = match ($errorName) {
            'Cancel' => Codes::Cancelled,
            'RefusedStream' => Codes::Unavailable,
            'EnhanceYourCalm' => Codes::ResourceExhausted,
            'InadequateSecurity' => Codes::PermissionDenied,
            default => Codes::Internal,
         };

         return new Status($Code, "gRPC HTTP/2 stream error: {$errorName}.");
      }
      if ($Response->refusal !== null) {
         $detail = $status !== '' ? $status : $Response->refusal->describe();

         return new Status(Codes::Unavailable, "gRPC destination refused: {$detail}.");
      }

      $detail = $status !== '' ? $status : 'Connection Failed';

      // :
      return new Status(Codes::Unavailable, "gRPC transport failed: {$detail}.");
   }

   /**
    * Filter HTTP transport and `grpc-*` protocol headers out of a response
    * header map and decode valid application gRPC `Metadata` (ASCII and `-bin`).
    *
    * Returns `null` when no application metadata headers exist so callers can
    * skip allocating a redundant empty `Metadata` instance.
    *
    * @internal
    *
    * @param array<int|string,mixed> $headers Raw lowercased response headers.
    *
    * @return null|Metadata
    *
    * @throws Status With `Codes::Internal` on malformed `-bin` base64 metadata.
    */
   public static function extract (#[SensitiveParameter] array $headers): null|Metadata
   {
      if ($headers === []) {
         return null;
      }

      /** @var array<string,string|array<int,string>> $filtered */
      $filtered = [];
      foreach ($headers as $name => $value) {
         $key = is_int($name) ? (string) $name : $name;
         if ($key === '' || $key[0] === ':') {
            continue;
         }
         if (isSet(self::EXCLUDED_HEADERS[$key]) || str_starts_with($key, 'grpc-')) {
            continue;
         }
         if (strspn($key, self::KEY_CHARS) !== strlen($key)) {
            continue;
         }

         if (is_string($value)) {
            $filtered[$key] = $value;
         }
         else if (is_array($value) && $value !== []) {
            $strings = [];
            foreach ($value as $item) {
               if (is_string($item)) {
                  $strings[] = $item;
               }
            }
            if ($strings !== []) {
               $filtered[$key] = $strings;
            }
         }
      }

      if ($filtered === []) {
         return null;
      }

      try {
         return Metadata::import($filtered, reserved: false);
      }
      catch (InvalidArgumentException) {
         throw new Status(Codes::Internal, 'Invalid gRPC response metadata header.');
      }
   }

   /**
    * Decode a `Status` from Trailers-Only response headers, stripping HTTP
    * transport fields before invoking `Status::import()`.
    *
    * @internal
    *
    * @param array<int|string,mixed> $headers Raw lowercased HTTP response headers.
    * @param int $httpStatus HTTP `:status` code.
    *
    * @return Status
    */
   public static function import (#[SensitiveParameter] array $headers, int $httpStatus): Status
   {
      /** @var array<string,mixed> $filtered */
      $filtered = [];
      foreach ($headers as $name => $value) {
         $key = is_int($name) ? (string) $name : $name;
         if ($key === '' || $key[0] === ':') {
            continue;
         }
         if (isSet(self::EXCLUDED_HEADERS[$key])) {
            continue;
         }
         if (
            $key !== 'grpc-status'
            && $key !== 'grpc-message'
            && str_starts_with($key, 'grpc-')
         ) {
            continue;
         }
         if (strspn($key, self::KEY_CHARS) !== strlen($key)) {
            continue;
         }

         $filtered[$key] = $value;
      }

      try {
         return Status::import($filtered, $httpStatus);
      }
      catch (InvalidArgumentException) {
         // ? Preserve wire grpc-status/grpc-message even if a custom header is malformed
         $minimal = [];
         if (isSet($filtered['grpc-status'])) {
            $minimal['grpc-status'] = $filtered['grpc-status'];
         }
         if (isSet($filtered['grpc-message'])) {
            $minimal['grpc-message'] = $filtered['grpc-message'];
         }

         return Status::import($minimal, $httpStatus);
      }
   }

   /**
    * Translate a `Protobuf\Failure` into a canonical gRPC `Status`.
    *
    * @internal
    */
   public static function convert (ProtobufFailure $Failure, bool $outbound): Status
   {
      $direction = $outbound ? 'request' : 'response';

      // :
      return match ($Failure->Kind) {
         ProtobufKinds::SizeExceeded,
         ProtobufKinds::DepthExceeded,
         ProtobufKinds::ElementsExceeded => new Status(
            Codes::ResourceExhausted,
            "gRPC {$direction} message exceeds configured limit.",
            Previous: $Failure,
         ),
         default => new Status(
            Codes::Internal,
            $outbound ? 'Failed to encode gRPC request message.' : 'Failed to decode gRPC response message.',
            Previous: $Failure,
         ),
      };
   }

   /**
    * Inbound `$Sink` handler invoked by `HTTP_Client_CLI` on each DATA slice.
    *
    * Fails fast on invalid compression flags, declared LPM lengths exceeding
    * `$maxReceiveSize`, or oversized non-200 error bodies. When unread bytes
    * reach `INBOUND_HIGH_WATER` with at least one complete frame buffered,
    * returns strict `0` to pause ONLY this stream's HTTP/2 receive window while
    * sibling multiplexed streams continue unimpeded.
    */
   private function absorb (
      #[SensitiveParameter] string $chunk,
      #[SensitiveParameter] Answer $Response,
   ): bool|int
   {
      if ($this->cancelled || $this->timedOut || $this->Fault !== null) {
         return false;
      }

      if ($this->headed === false && $Response->code > 0) {
         $this->inspect($Response);
         if ($this->Fault !== null) {
            return false;
         }
      }

      $chunkLen = strlen($chunk);

      // ? Non-200 HTTP response body is not gRPC LPM framing — cap discarded bytes to block DATA floods
      if ($Response->code !== 200) {
         $this->discarded += $chunkLen;
         if ($this->discarded > self::NON_OK_BODY_LIMIT) {
            $Status = self::import($Response->headers, $Response->code);
            if ($Status->Code === Codes::Ok) {
               $Status = new Status(
                  Codes::map($Response->code),
                  "Unexpected HTTP {$Response->code} response with OK gRPC status.",
                  $Status->Trailers,
               );
            }
            $this->Fault = $Status;

            return false;
         }

         return true;
      }

      if ($chunkLen === 0) {
         return true;
      }

      // @ Reclaim consumed prefix when cursor reached buffer end
      $bufLen = strlen($this->inbound);
      if ($this->inboundOffset >= $bufLen) {
         $this->inbound = '';
         $this->inboundOffset = 0;
         $bufLen = 0;
      }

      $unconsumed = $bufLen - $this->inboundOffset;

      // ? Fail fast at the 5-byte LPM header boundary BEFORE accumulating oversized payloads
      if ($unconsumed < Wire::HEADER_SIZE && $unconsumed + $chunkLen >= Wire::HEADER_SIZE) {
         $head = ($unconsumed === 0 ? '' : substr($this->inbound, $this->inboundOffset))
            . substr($chunk, 0, Wire::HEADER_SIZE - $unconsumed);
         $flag = ord($head[0]);
         if ($flag !== 0 && $flag !== 1) {
            $this->Fault = new Status(Codes::Internal, "Invalid gRPC compression flag {$flag}.");

            return false;
         }
         $declared = (ord($head[1]) << 24)
            | (ord($head[2]) << 16)
            | (ord($head[3]) << 8)
            | ord($head[4]);
         if ($declared > $this->maxReceiveSize) {
            $this->Fault = new Status(
               Codes::ResourceExhausted,
               "gRPC inbound message size {$declared} exceeds limit {$this->maxReceiveSize}."
            );

            return false;
         }
      }

      // @ Compact consumed prefix only at amortized O(N) half-buffer boundary
      if ($this->inboundOffset >= self::COMPACT_THRESHOLD && ($this->inboundOffset << 1) >= $bufLen) {
         $this->inbound = substr($this->inbound, $this->inboundOffset);
         $this->inboundOffset = 0;
      }

      $this->inbound .= $chunk;

      // @ Per-stream HTTP/2 flow-control backpressure: once unread bytes hit high-water
      //   with at least one complete frame ready, return `0` to pause ONLY this stream's
      //   `WINDOW_UPDATE` while sibling streams on the same connection proceed at full speed
      $unconsumedAfter = strlen($this->inbound) - $this->inboundOffset;
      if ($unconsumedAfter >= self::INBOUND_HIGH_WATER && $this->peek()) {
         $this->inboundPaused = true;
         $this->unacked += $chunkLen;

         return 0;
      }

      // :
      return true;
   }

   /**
    * Outbound `$Source` producer invoked by `HTTP_Client_CLI` on send credit.
    */
   private function emit (int $budget): null|string
   {
      $total = strlen($this->outbound);
      $available = $total - $this->outboundOffset;

      if ($available > 0) {
         $take = min($budget, $available);
         $slice = ($this->outboundOffset === 0 && $take === $total)
            ? $this->outbound
            : substr($this->outbound, $this->outboundOffset, $take);

         $this->outboundOffset += $take;
         if ($this->outboundOffset >= $total) {
            $this->outbound = '';
            $this->outboundOffset = 0;
         }
         else if ($this->outboundOffset >= self::COMPACT_THRESHOLD && ($this->outboundOffset << 1) >= $total) {
            $this->outbound = substr($this->outbound, $this->outboundOffset);
            $this->outboundOffset = 0;
         }

         return $slice;
      }

      if ($this->outboundEnded) {
         return null;
      }

      // : Nothing queued yet — stay open until send() / finish() wakes via push()
      return '';
   }

   /**
    * Inspect initial HTTP/2 response headers once (Content-Type, grpc-encoding,
    * and initial application metadata).
    */
   private function inspect (#[SensitiveParameter] Answer $Response): void
   {
      if ($this->headed || $Response->code <= 0) {
         return;
      }
      $this->headed = true;

      if ($Response->code !== 200) {
         return;
      }

      $headers = $Response->headers;

      // ? Trailers-Only response (single HEADERS frame with END_STREAM + grpc-status + 0 body):
      //   initial metadata remains empty; trailers & status are parsed in settle()
      if (
         $Response->Body->waiting === false
         && $Response->Body->downloaded === 0
         && $Response->trailers === []
         && isSet($headers['grpc-status'])
      ) {
         return;
      }

      // ? Validate Content-Type (`application/grpc` or `application/grpc+<subtype>`)
      $rawType = $headers['content-type'] ?? null;
      if (is_string($rawType) === false || Wire::accept($rawType) === false) {
         $label = is_string($rawType) ? $rawType : '';
         $this->Fault = new Status(
            Codes::Unknown,
            "Unexpected non-gRPC HTTP 200 Content-Type '{$label}'."
         );

         return;
      }

      // ? Parse optional response `grpc-encoding`
      if (isSet($headers['grpc-encoding'])) {
         $rawEncoding = $headers['grpc-encoding'];
         if (is_string($rawEncoding) === false) {
            $this->Fault = new Status(
               Codes::Internal,
               'Duplicate grpc-encoding response header.'
            );

            return;
         }
         if ($rawEncoding !== '' && $rawEncoding !== Wire::ENCODING_IDENTITY) {
            $this->responseEncoding = $rawEncoding;
         }
      }

      // @ Decode initial application metadata (avoiding empty Metadata allocation)
      try {
         $Extracted = self::extract($headers);
         if ($Extracted !== null) {
            $this->Headers = $Extracted;
         }
      }
      catch (Status $Status) {
         $this->Fault = $Status;
      }
   }

   /**
    * Check whether the underlying HTTP/2 response has reached a terminal state.
    */
   private function check (): bool
   {
      $Response = $this->HTTPResponse;

      // : Completed HTTP response OR terminal transport/cancel/refusal failure (code 0 + non-empty status)
      return ($Response->code > 0 && $Response->Body->waiting === false)
         || ($Response->code === 0 && $Response->status !== '');
   }

   /**
    * Check whether this stream is still open (not cancelled, timed out, completed, or settled).
    */
   private function open (): bool
   {
      return $this->cancelled === false
         && $this->timedOut === false
         && $this->completed === false
         && $this->check() === false;
   }

   /**
    * Check in O(1) whether `$this->inbound` holds at least one complete LPM
    * frame (or an invalid/oversized 5-byte LPM header ready to fail fast).
    */
   private function peek (): bool
   {
      $remaining = strlen($this->inbound) - $this->inboundOffset;
      if ($remaining < Wire::HEADER_SIZE) {
         return false;
      }

      $pos = $this->inboundOffset;
      $flag = ord($this->inbound[$pos]);
      if ($flag !== 0 && $flag !== 1) {
         return true;
      }

      $length = (ord($this->inbound[$pos + 1]) << 24)
         | (ord($this->inbound[$pos + 2]) << 16)
         | (ord($this->inbound[$pos + 3]) << 8)
         | ord($this->inbound[$pos + 4]);

      if ($length > $this->maxReceiveSize) {
         return true;
      }

      // :
      return $remaining >= Wire::HEADER_SIZE + $length;
   }

   /**
    * Finalize terminal `$Status`, `$Headers`, and `$Trailers` once the stream
    * completes, cancels, times out, or encounters a fault. Idempotent.
    */
   private function settle (): void
   {
      if ($this->completed) {
         return;
      }

      $this->completed = true;
      $this->outboundEnded = true;
      $this->inboundPaused = false;
      $this->unacked = 0;
      $this->outbound = '';
      $this->outboundOffset = 0;
      $this->Ready = null;

      if ($this->timerId !== 0) {
         $this->Client->Event->cancel($this->timerId);
         $this->timerId = 0;
      }

      $this->release();

      // ?: Local terminal states take precedence
      if ($this->cancelled) {
         $this->Status ??= new Status(Codes::Cancelled, 'gRPC call cancelled by client.');

         return;
      }
      if ($this->timedOut) {
         $this->Status ??= new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');

         return;
      }
      if ($this->Fault !== null) {
         $this->Status = $this->Fault;

         return;
      }

      $Response = $this->HTTPResponse;

      // ?: Transport / policy / HTTP/2 stream error (`code === 0`)
      if ($Response->code === 0) {
         if (
            $Response->refusal === null
            && $Response->status === 'Connection Failed'
            && $this->deadline !== null
            && $this->deadline < PHP_INT_MAX
            && (int) hrtime(true) >= $this->deadline
         ) {
            $this->Status = new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');

            return;
         }

         $this->Status = self::translate($Response);

         return;
      }

      $headers = $Response->headers;
      $trailers = $Response->trailers;
      $hasTrailerStatus = isSet($trailers['grpc-status']);
      $hasHeaderStatus = isSet($headers['grpc-status']);
      $trailersOnly = $trailers === [] && $hasHeaderStatus && $Response->Body->downloaded === 0;

      // ?: Non-200 HTTP response (proxy/gateway error or HTTP fallback)
      if ($Response->code !== 200) {
         if ($hasTrailerStatus) {
            $Status = self::import($trailers, $Response->code);
         }
         else {
            $Status = self::import($headers, $Response->code);
         }

         if ($Status->Code === Codes::Ok) {
            $Status = new Status(
               Codes::map($Response->code),
               "Unexpected HTTP {$Response->code} response with OK gRPC status.",
               $Status->Trailers,
            );
         }

         $this->Trailers = $Status->Trailers;
         $this->Status = $Status;

         return;
      }

      // @ HTTP 200: Trailers-Only response (single HEADERS frame with END_STREAM + grpc-status + 0 body)
      if ($trailersOnly) {
         $Status = self::import($headers, 200);
         $rawType = $headers['content-type'] ?? null;
         if ($Status->Code === Codes::Ok && (is_string($rawType) === false || Wire::accept($rawType) === false)) {
            $label = is_string($rawType) ? $rawType : '';
            $Status = new Status(
               Codes::Unknown,
               "Unexpected non-gRPC HTTP 200 Content-Type '{$label}'.",
               $Status->Trailers,
            );
         }

         $this->Trailers = $Status->Trailers;
         $this->Status = $Status;

         return;
      }

      // @ Ensure initial headers were validated and extracted
      if ($this->headed === false) {
         $this->inspect($Response);
         if ($this->Fault !== null) {
            $this->Status = $this->Fault;

            return;
         }
      }

      // ? HTTP 200 with missing `grpc-status` trailer
      if ($hasTrailerStatus === false) {
         $this->Status = new Status(
            Codes::Unknown,
            'Server closed the HTTP 200 gRPC stream without sending grpc-status trailers.'
         );

         return;
      }

      // ? Hot-path fast lane for canonical OK with no custom trailers
      if ($trailers === ['grpc-status' => '0']) {
         $this->Status = new Status(Codes::Ok, '', $this->Trailers);

         return;
      }

      // @ Normal trailing HEADERS frame
      try {
         $Status = Status::import($trailers, 200);
      }
      catch (InvalidArgumentException) {
         $this->Status = new Status(Codes::Internal, 'Invalid gRPC response trailer metadata.');

         return;
      }

      $this->Trailers = $Status->Trailers;
      $this->Status = $Status;
   }

   /**
    * Abort the active HTTP/2 stream locally due to a framing, size, or decode
    * fault and record `$Status` as the terminal outcome.
    */
   private function abort (Status $Status): void
   {
      $this->Fault = $Status;
      $this->inboundPaused = false;
      $this->unacked = 0;
      $this->inbound = '';
      $this->inboundOffset = 0;

      if ($this->completed === false && $this->check() === false) {
         $Fiber = Fiber::getCurrent();
         if (
            $this->Resource !== null
            && $Fiber !== null
            && Cancellation::fetch($Fiber)?->check() === false
         ) {
            $this->Resource->cancel($this->HTTPResponse);
         }
         else {
            $this->Client->cancel($this->HTTPResponse);
         }
      }

      $this->settle();
   }

   /**
    * Replenish deferred HTTP/2 stream window credit and resume paused `$Sink`
    * delivery via `HTTP_Client_CLI::credit()` (or `HTTP::credit()` inside `defer()`).
    */
   private function replenish (): void
   {
      $ack = $this->unacked;
      $this->unacked = 0;
      $this->inboundPaused = false;

      if ($this->Resource !== null) {
         $this->Resource->credit($this->HTTPResponse, $ack);
      }
      else {
         $this->Client->credit($this->HTTPResponse, $ack);
      }
   }

   /**
    * Wake and flush outbound `$Source` bytes via `HTTP_Client_CLI::push()` (or
    * `HTTP::push()` inside `defer()`).
    */
   private function pump (): bool
   {
      // :
      return $this->Resource !== null
         ? $this->Resource->push($this->HTTPResponse)
         : $this->Client->push($this->HTTPResponse);
   }

   /**
    * Step the shared HTTP/2 client until `$Until` returns `true`, quiescent, or
    * `$this->deadline` expires (omitting duplicate `step()` timer when the
    * stream's own monotonic deadline timer is already armed).
    *
    * @param Closure():bool $Until
    */
   private function advance (Closure $Until): bool
   {
      $deadline = $this->timerId !== 0
         ? null
         : ($this->deadline === PHP_INT_MAX ? null : $this->deadline);

      // :
      return $this->Resource !== null
         ? $this->Resource->step($Until, $deadline)
         : $this->Client->step($Until, $deadline);
   }

   /**
    * Invoke `$Release` once to unregister this stream from its owning client.
    */
   private function release (): void
   {
      $this->Ready = null;
      if ($this->released) {
         return;
      }
      $this->released = true;
      ($this->Release)($this);
   }
}
