<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes;


use const PHP_INT_MAX;
use function function_exists;
use function hrtime;
use function is_finite;
use function is_string;
use function is_subclass_of;
use function max;
use function min;
use function round;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use ValueError;
use WeakReference;

use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Timeout;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as Answer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Reply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Stream;


/**
 * Native gRPC over HTTP/2 client node (`Bootgly\WPI\Nodes\RPC_Client_CLI`).
 *
 * Speaks strict HTTP/2 (`h2` via TLS ALPN or `h2c` prior knowledge — never
 * silently downgrading to HTTP/1.1) with zero third-party dependencies, full
 * support for all four gRPC call cardinalities (`Unary`, `ServerStream`,
 * `ClientStream`, `BidiStream`), concurrent stream multiplexing over a single
 * TCP/TLS HTTP/2 connection, per-call monotonic deadlines (`grpc-timeout`),
 * per-call cancellation (`RST_STREAM(CANCEL)`), multi-value ASCII & `-bin`
 * metadata, per-message gzip compression, `$Token` bearer hook, SSRF `Guard`
 * and custom `Resolution` enforcement, and seamless `HTTP_Server_CLI::defer()`
 * worker-reactor integration.
 *
 * ```php
 * $Client = new RPC_Client_CLI('https://grpc.example.com:443');
 * $Reply = $Client->call('/benchmark.BenchmarkService/GetSum', $Req, SumReply::class);
 * ```
 */
final class RPC_Client_CLI
{
   use Redactable;


   /** Wire `user-agent` header value emitted on every RPC. */
   private const string USER_AGENT = 'bootgly-grpc/1.7';
   /** Permitted characters in canonical `/<Service>/<Method>` gRPC method paths. */
   private const string METHOD_CHARS = '/ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-';
   /** Visible US-ASCII (`0x21`–`0x7E`) permitted in bearer tokens returned by `$Token`. */
   private const string TOKEN_CHARS = '!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
   /** Extra response headroom above `$maxReceiveSize` on the buffered unary fast path (headers + trailers + LPM prefix). */
   private const int UNARY_HEADROOM = 65_536;
   /** Extra wire framing headroom above `UNARY_HEADROOM` for `maxWireBytes` on the buffered unary fast path. */
   private const int UNARY_WIRE_SLACK = 16_384;
   /**
    * Transport-owned HTTP/2 request headers that application `Metadata` cannot
    * overwrite.
    *
    * @var array<string,true>
    */
   private const array RESERVED_OUTBOUND = [
      'connection' => true,
      'content-encoding' => true,
      'content-length' => true,
      'content-type' => true,
      'host' => true,
      'keep-alive' => true,
      'proxy-connection' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
   ];

   // * Config
   /** Target endpoint URL with any userinfo redacted (userinfo is never transmitted). */
   public private(set) string $URL;
   /** Default per-RPC timeout in seconds (`> 0`). */
   public private(set) int|float $timeout;
   /** Connection dial + TLS handshake timeout in seconds (`> 0`). */
   public private(set) int|float $connectTimeout;
   /** Maximum permitted inbound wire and decompressed message size in bytes (`>= 0`). */
   public private(set) int $maxReceiveSize;
   /** Maximum permitted outbound wire and uncompressed message size in bytes (`>= 0`). */
   public private(set) int $maxSendSize;
   /** Default per-RPC outbound gzip compression opt-in. */
   public private(set) bool $compress;
   /** Whether IP-literal endpoints also pass through `$Resolution`. */
   public private(set) bool $resolveLiterals;
   /** Maximum pooled HTTP/2 connections (`>= 1`; `1` multiplexes all streams on one connection). */
   public private(set) int $maxConnections;

   // * Data
   /** Optional bearer token provider (`fn (): null|string`) invoked once per RPC. */
   #[Secret]
   private null|Closure $Token;
   /**
    * TLS stream context options (`https` endpoints; `null` for cleartext `h2c`).
    *
    * @var null|array<string,mixed>
    */
   #[Secret(['passphrase'])]
   private null|array $secure;
   /** Optional outbound SSRF guard. */
   private null|Guard $Guard;
   /** Optional custom dial name resolver (`HTTP_Client_CLI::$Resolution` signature). */
   private null|Closure $Resolution;

   // * Metadata
   /** Target origin host (no userinfo). */
   private string $host;
   /** Target origin port. */
   private int $port;
   /** Embedded standalone `HTTP_Client_CLI` (`null` when mounted on a `defer()` `Response`). */
   #[Secret]
   private null|HTTP_Client_CLI $Client = null;
   /** Adopted-reactor `HTTP` response resource (`null` in standalone CLI mode). */
   #[Secret]
   private null|HTTP $Resource = null;
   /**
    * Currently open multiplexed `Stream` instances keyed by object ID.
    *
    * @var array<int,Stream<Message>>
    */
   private array $Streams = [];
   /** Whether the underlying `HTTP_Client_CLI` was placed in batch mode by `open()`. */
   private bool $batched = false;
   /** Whether deferral cancellation cleanup has been registered on the current deferral. */
   private bool $observing = false;
   /** Cached stream release closure shared across `open()` calls. */
   private null|Closure $Release = null;
   /** Cached capability probe for `ext-zlib` gzip encoding/decoding. */
   private static bool $probed = false;
   private static bool $canGzencode = false;
   private static bool $canInflate = false;


   /**
    * @param string $URL Target gRPC endpoint (`http://host[:port]` for `h2c`, `https://host[:port]` for TLS ALPN `h2`).
    * @param null|Closure():(null|string) $Token Optional per-RPC bearer token hook.
    * @param int|float $timeout Default per-RPC timeout in seconds (`> 0`).
    * @param int|float $connectTimeout Dial + TLS handshake timeout in seconds (`> 0`).
    * @param int $maxReceiveSize Maximum inbound message size in bytes (`>= 0`).
    * @param int $maxSendSize Maximum outbound message size in bytes (`>= 0`).
    * @param bool $compress Default outbound gzip compression opt-in.
    * @param null|array<string,mixed> $secure Optional TLS stream context options (`null` uses secure defaults on `https`).
    * @param null|Guard $Guard Optional outbound SSRF & destination guard.
    * @param null|Closure $Resolution Optional custom dial name resolver (`HTTP_Client_CLI::$Resolution`).
    * @param null|Response $Response Active `HTTP_Server_CLI\Response` inside `defer()` to adopt the worker reactor.
    * @param bool $resolveLiterals Opt in to vetting IP-literal endpoints through `$Resolution`.
    * @param int $maxConnections Maximum HTTP/2 connections in the pool (`>= 1`).
    *
    * @throws InvalidArgumentException On invalid URL, scheme, timeout, size limit, or connection bound.
    * @throws LogicException When constructed inside a live `HTTP_Server_CLI::defer()` without `$Response`.
    */
   public function __construct (
      #[SensitiveParameter] string $URL,
      #[SensitiveParameter] null|Closure $Token = null,
      int|float $timeout = 30,
      int|float $connectTimeout = 30,
      int $maxReceiveSize = Wire::DEFAULT_MAX_SIZE,
      int $maxSendSize = Wire::DEFAULT_MAX_SIZE,
      bool $compress = false,
      #[SensitiveParameter] null|array $secure = null,
      null|Guard $Guard = null,
      null|Closure $Resolution = null,
      null|Response $Response = null,
      bool $resolveLiterals = false,
      int $maxConnections = 1,
   )
   {
      // ? Validate endpoint URL and scheme
      try {
         $URI = new URI($URL);
      }
      catch (ValueError) {
         throw new InvalidArgumentException('RPC_Client_CLI: endpoint is not a valid URL.');
      }
      if ($URI->scheme !== 'http' && $URI->scheme !== 'https') {
         throw new InvalidArgumentException('RPC_Client_CLI: endpoint scheme must be http or https.');
      }
      if ($URI->host === '') {
         throw new InvalidArgumentException('RPC_Client_CLI: endpoint URL must include a host.');
      }
      if ($URI->query !== null || str_contains($URL, '#')) {
         throw new InvalidArgumentException('RPC_Client_CLI: endpoint URL must not include a query or fragment.');
      }
      if (is_finite((float) $timeout) === false || $timeout <= 0) {
         throw new InvalidArgumentException('RPC_Client_CLI: $timeout must be a positive finite number.');
      }
      if (is_finite((float) $connectTimeout) === false || $connectTimeout <= 0) {
         throw new InvalidArgumentException('RPC_Client_CLI: $connectTimeout must be a positive finite number.');
      }
      if ($maxReceiveSize < 0) {
         throw new InvalidArgumentException("RPC_Client_CLI: \$maxReceiveSize cannot be negative ({$maxReceiveSize}).");
      }
      if ($maxSendSize < 0) {
         throw new InvalidArgumentException("RPC_Client_CLI: \$maxSendSize cannot be negative ({$maxSendSize}).");
      }
      if ($maxConnections < 1) {
         throw new InvalidArgumentException("RPC_Client_CLI: \$maxConnections must be at least 1 ({$maxConnections}).");
      }

      // ? Guard against blocking the server worker event loop inside defer()
      if ($Response === null) {
         $Fiber = Fiber::getCurrent();
         $Cancellation = $Fiber === null ? null : Cancellation::fetch($Fiber);
         if ($Cancellation !== null && $Cancellation->check() === false) {
            throw new LogicException(
               'RPC_Client_CLI: inside HTTP_Server_CLI::defer(), pass its Response — an owned event loop would block the worker.'
            );
         }
      }

      // * Config
      $this->URL = URI::redact($URL);
      $this->timeout = $timeout;
      $this->connectTimeout = $connectTimeout;
      $this->maxReceiveSize = $maxReceiveSize;
      $this->maxSendSize = $maxSendSize;
      $this->compress = $compress;
      $this->resolveLiterals = $resolveLiterals;
      $this->maxConnections = $maxConnections;

      // * Data
      $this->Token = $Token;
      if ($URI->scheme === 'https') {
         $TLS = $secure ?? [];
         $TLS['alpn_protocols'] = 'h2';
         $this->secure = $TLS;
      }
      else {
         $this->secure = null;
      }
      $this->Guard = $Guard;
      $this->Resolution = $Resolution;

      // * Metadata
      $this->host = $URI->host;
      $this->port = $URI->port ?? ($URI->scheme === 'https' ? 443 : 80);

      // @ Mount dedicated HTTP/2 response resource when adopting the worker reactor inside defer()
      if ($Response !== null) {
         $Resource = new HTTP(
            host: $this->host,
            port: $this->port,
            secure: $this->secure,
            pool: ['min' => 0, 'max' => $this->maxConnections],
            timeout: 0,
            connectTimeout: $this->connectTimeout,
            maxRedirects: 0,
            maxRetries: 0,
            enableHTTP2: true,
            maxResponseBytes: 0,
            Guard: $this->Guard,
         );
         $Resource->Client->requireHTTP2 = true;
         $Resource->Client->abortEarly = true;
         $Resource->Client->maxWireBytes = 0;
         $Resource->Client->resolveLiterals = $this->resolveLiterals;
         if ($this->Resolution !== null) {
            $Resource->Client->Resolution = $this->Resolution;
         }
         $this->Resource = $Resource;
         $Response->mount($Resource, 'RPC_Client_CLI#' . spl_object_id($this));

         // @ Observe deferral cancellation if already inside defer(); otherwise lazily attached in observe()
         $Fiber = Fiber::getCurrent();
         $TokenCancel = ($Fiber !== null ? Cancellation::fetch($Fiber) : null) ?? Cancellation::fetch($Response);
         if ($TokenCancel !== null) {
            $this->attach($TokenCancel);
         }
      }
   }

   /**
    * Execute a unary gRPC call and return its decoded `Reply`.
    *
    * Uses the zero-closure buffered HTTP/2 fast lane (`D6`) whenever no
    * concurrent `Stream` is currently open on this client, and seamlessly
    * multiplexes alongside open `Stream`s on the same HTTP/2 connection when
    * any are active.
    *
    * @template T of Message
    *
    * @param string $method Canonical gRPC path (`/<Service>/<Method>`).
    * @param Message $Request Protobuf request message to send.
    * @param class-string<T> $response Concrete proto3 response message class.
    * @param null|Metadata $Metadata Optional outbound request metadata.
    * @param null|int|float $timeout Optional per-call timeout in seconds (`null` = default, `0` = unbounded).
    * @param null|bool $compress Optional per-call gzip opt-in (`null` = default).
    *
    * @return Reply<T>
    *
    * @throws InvalidArgumentException On invalid method path, response class, or timeout.
    * @throws Status On any non-OK gRPC status, deadline expiry, cancellation, codec error, or transport failure.
    */
   public function call (
      string $method,
      #[SensitiveParameter] Message $Request,
      string $response,
      #[SensitiveParameter] null|Metadata $Metadata = null,
      null|int|float $timeout = null,
      null|bool $compress = null,
   ): Reply
   {
      if ($this->Resource !== null && $this->observing === false) {
         $this->observe();
      }

      // ?: Multiplex seamlessly alongside any concurrently open streams
      if ($this->Streams !== []) {
         return $this->open($method, $response, $Request, $Metadata, $timeout, $compress)->wait();
      }

      self::validate($method, $response, $timeout);

      // @ Resolve effective timeout & compression
      $effectiveTimeout = $timeout ?? $this->timeout;
      $timeoutNs = $effectiveTimeout > 0
         ? self::measure($effectiveTimeout)
         : null;
      $useGzip = $compress ?? $this->compress;
      if ($useGzip) {
         self::verify();
      }

      // @ Encode request protobuf + 5-byte LPM frame
      try {
         $payload = ProtobufWire::encode($Request, $this->maxSendSize);
      }
      catch (ProtobufFailure $Failure) {
         throw Stream::convert($Failure, outbound: true);
      }

      $frame = Wire::pack(
         $payload,
         compressed: $useGzip,
         maxSize: $this->maxSendSize,
         encoding: $useGzip ? Wire::ENCODING_GZIP : null,
      );

      $headers = $this->prepare($Metadata, $timeoutNs, $useGzip);
      $Client = $this->Resource->Client ?? $this->build();

      // ? Reset prior open() batch flag cleanly before entering buffered unary fast lane
      if ($this->batched) {
         $this->Resource !== null ? $this->Resource->drain() : $Client->drain();
         $this->batched = false;
      }

      // @ Configure per-call buffered response/wire bounds and monotonic deadline
      $deadlineNs = null;
      if ($timeoutNs !== null) {
         $now = (int) hrtime(true);
         $deadlineNs = $timeoutNs >= PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $timeoutNs;
      }

      $previousDeadline = $Client->monotonicDeadline;
      $previousConnect = $Client->connectTimeout;
      $previousMaxBytes = $Client->maxResponseBytes;
      $previousWireBytes = $Client->maxWireBytes;

      $Client->monotonicDeadline = $deadlineNs === PHP_INT_MAX ? null : $deadlineNs;
      $Client->connectTimeout = $effectiveTimeout > 0
         ? min($this->connectTimeout, $effectiveTimeout)
         : $this->connectTimeout;
      $Client->maxResponseBytes = $this->maxReceiveSize > (PHP_INT_MAX - self::UNARY_HEADROOM)
         ? PHP_INT_MAX
         : $this->maxReceiveSize + self::UNARY_HEADROOM;
      $Client->maxWireBytes = $this->maxReceiveSize > (PHP_INT_MAX - self::UNARY_HEADROOM - self::UNARY_WIRE_SLACK)
         ? PHP_INT_MAX
         : $this->maxReceiveSize + self::UNARY_HEADROOM + self::UNARY_WIRE_SLACK;

      try {
         if ($this->Resource !== null) {
            $HTTPResponse = $this->Resource->request('POST', $method, $headers, $frame);
         }
         else {
            $Answer = $Client->request('POST', $method, $headers, $frame);
            if ($Answer instanceof Answer === false) {
               throw new LogicException('RPC_Client_CLI: HTTP_Client_CLI left synchronous mode.');
            }
            $HTTPResponse = $Answer;
         }
      }
      finally {
         $Client->monotonicDeadline = $previousDeadline;
         $Client->connectTimeout = $previousConnect;
         $Client->maxResponseBytes = $previousMaxBytes;
         $Client->maxWireBytes = $previousWireBytes;
      }

      // ? Pre-connect dial expired past the call's RPC deadline -> DeadlineExceeded
      if (
         $HTTPResponse->code === 0
         && $HTTPResponse->refusal === null
         && $HTTPResponse->status === 'Connection Failed'
         && $deadlineNs !== null
         && $deadlineNs < PHP_INT_MAX
         && (int) hrtime(true) >= $deadlineNs
      ) {
         throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
      }

      // : Decode buffered unary response into Reply<T>
      return $this->decode($HTTPResponse, $response);
   }

   /**
    * Open a multiplexed gRPC call `Stream` supporting all four call types
    * (`Unary`, `ServerStream`, `ClientStream`, `BidiStream`).
    *
    * Calling `open()` multiple times concurrently multiplexes all active
    * streams over the pooled HTTP/2 connection(s) (`1` connection by default)
    * with isolated per-call deadlines and per-call `RST_STREAM(CANCEL)`.
    *
    * @template T of Message
    *
    * @param string $method Canonical gRPC path (`/<Service>/<Method>`).
    * @param class-string<T> $response Concrete proto3 response message class.
    * @param null|Message $Request Optional single request message (Unary / ServerStream); omit (`null`) for ClientStream / BidiStream.
    * @param null|Metadata $Metadata Optional outbound request metadata.
    * @param null|int|float $timeout Optional per-call timeout in seconds (`null` = default, `0` = unbounded).
    * @param null|bool $compress Optional per-call gzip opt-in (`null` = default).
    *
    * @return Stream<T>
    *
    * @throws InvalidArgumentException On invalid method path, response class, or timeout.
    * @throws Status On encoding/size error or missing `ext-zlib` when compression is requested.
    */
   public function open (
      string $method,
      string $response,
      #[SensitiveParameter] null|Message $Request = null,
      #[SensitiveParameter] null|Metadata $Metadata = null,
      null|int|float $timeout = null,
      null|bool $compress = null,
   ): Stream
   {
      if ($this->Resource !== null && $this->observing === false) {
         $this->observe();
      }

      self::validate($method, $response, $timeout);

      $effectiveTimeout = $timeout ?? $this->timeout;
      $timeoutNs = $effectiveTimeout > 0
         ? self::measure($effectiveTimeout)
         : null;
      $useGzip = $compress ?? $this->compress;
      if ($useGzip) {
         self::verify();
      }

      // @ Pre-encode body for Unary / ServerStream; leave `null` for ClientStream / BidiStream
      $body = null;
      if ($Request !== null) {
         try {
            $payload = ProtobufWire::encode($Request, $this->maxSendSize);
         }
         catch (ProtobufFailure $Failure) {
            throw Stream::convert($Failure, outbound: true);
         }

         $body = Wire::pack(
            $payload,
            compressed: $useGzip,
            maxSize: $this->maxSendSize,
            encoding: $useGzip ? Wire::ENCODING_GZIP : null,
         );
      }

      $headers = $this->prepare($Metadata, $timeoutNs, $useGzip);
      $Client = $this->Resource->Client ?? $this->build();

      // @ Compute absolute monotonic deadline for this stream alone
      $deadlineNs = null;
      if ($timeoutNs !== null) {
         $now = (int) hrtime(true);
         $deadlineNs = $timeoutNs >= PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $timeoutNs;
      }

      $previousConnect = $Client->connectTimeout;
      if ($effectiveTimeout > 0) {
         $Client->connectTimeout = min($this->connectTimeout, $effectiveTimeout);
      }

      $this->batched = true;
      $this->Release ??= function (Stream $Finished): void {
         unset($this->Streams[spl_object_id($Finished)]);
      };

      try {
         /** @var Stream<T> $Stream */
         $Stream = new Stream(
            Client: $Client,
            Resource: $this->Resource,
            method: $method,
            response: $response,
            headers: $headers,
            body: $body,
            maxReceiveSize: $this->maxReceiveSize,
            maxSendSize: $this->maxSendSize,
            compress: $useGzip,
            requestGzip: $useGzip,
            deadline: $deadlineNs,
            Release: $this->Release,
         );
      }
      finally {
         $Client->connectTimeout = $previousConnect;
      }

      if ($Stream->completed === false) {
         /** @var Stream<Message> $Tracked */
         $Tracked = $Stream;
         $this->Streams[spl_object_id($Stream)] = $Tracked;
      }

      // :
      return $Stream;
   }

   /**
    * Cancel all active open streams, clear their deadline timers, and close
    * underlying HTTP/2 connections. Safe to invoke from settled deferrals or
    * teardown hooks without throwing.
    */
   public function close (): void
   {
      $Active = $this->Streams;
      $this->Streams = [];

      foreach ($Active as $Stream) {
         $Stream->cancel();
      }

      $this->batched = false;

      if ($this->Client !== null) {
         $this->Client->abort();
      }
      else if ($this->Resource !== null) {
         $this->Resource->Client->dispose();
      }
   }

   /**
    * Lazily attach deferral cancellation cleanup when constructed before
    * `defer()` entered its live Fiber.
    */
   private function observe (): void
   {
      $Fiber = Fiber::getCurrent();
      if ($Fiber === null) {
         return;
      }
      $TokenCancel = Cancellation::fetch($Fiber);
      if ($TokenCancel !== null) {
         $this->attach($TokenCancel);
      }
   }

   /**
    * Register a weak cancellation observer closing active stream timers when
    * the owning deferral settles or cancels.
    */
   private function attach (Cancellation $TokenCancel): void
   {
      if ($this->observing) {
         return;
      }
      $this->observing = true;

      $Ref = WeakReference::create($this);
      $TokenCancel->observe(static function () use ($Ref): void {
         $Self = $Ref->get();
         $Self?->close();
      });
   }

   /**
    * Build the standalone embedded `HTTP_Client_CLI` once on first use.
    */
   private function build (): HTTP_Client_CLI
   {
      if ($this->Client !== null) {
         return $this->Client;
      }

      $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
      $Client->requireHTTP2 = true;
      $Client->abortEarly = true;
      $Client->configure(new Configs(
         host: $this->host,
         port: $this->port,
         workers: 0,
         secure: $this->secure,
         pool: ['min' => 0, 'max' => $this->maxConnections],
         enableHTTP2: true,
      ));
      $Client->timeout = 0;
      $Client->connectTimeout = $this->connectTimeout;
      $Client->maxRedirects = 0;
      $Client->maxRetries = 0;
      $Client->retryOn = [];
      $Client->maxResponseBytes = 0;
      $Client->maxWireBytes = 0;
      $Client->Guard = $this->Guard;
      $Client->resolveLiterals = $this->resolveLiterals;
      if ($this->Resolution !== null) {
         $Client->Resolution = $this->Resolution;
      }

      // :
      return $this->Client = $Client;
   }

   /**
    * Build wire-ready gRPC over HTTP/2 request headers for one RPC.
    *
    * @return array<string,string|array<int,string>>
    *
    * @throws Status With `Codes::InvalidArgument` when `$Token` returns a malformed token string.
    */
   private function prepare (
      #[SensitiveParameter] null|Metadata $Metadata,
      null|int $timeoutNs,
      bool $useGzip,
   ): array
   {
      if (self::$probed === false) {
         self::probe();
      }

      /** @var array<string,string|array<int,string>> $headers */
      $headers = [
         'content-type' => Wire::CONTENT_TYPE,
         'te' => 'trailers',
         'user-agent' => self::USER_AGENT,
         'grpc-accept-encoding' => self::$canInflate ? 'identity,gzip' : Wire::ENCODING_IDENTITY,
      ];

      if ($useGzip) {
         $headers['grpc-encoding'] = Wire::ENCODING_GZIP;
      }
      if ($timeoutNs !== null) {
         $headers['grpc-timeout'] = Timeout::format($timeoutNs);
      }

      // @ Export application metadata (stripping transport-owned, pseudo-, and reserved `grpc-*` fields)
      if ($Metadata !== null && $Metadata->empty === false) {
         foreach ($Metadata->export() as $name => $value) {
            $name = (string) $name;
            if (
               $name === ''
               || $name[0] === ':'
               || isSet(self::RESERVED_OUTBOUND[$name])
               || str_starts_with($name, 'grpc-')
            ) {
               continue;
            }
            $headers[$name] = $value;
         }
      }

      // @ Invoke bearer token hook once per RPC unless caller explicitly supplied `authorization`
      if ($this->Token !== null && isSet($headers['authorization']) === false) {
         $token = ($this->Token)();
         if ($token !== null && $token !== '') {
            if (
               is_string($token) === false // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (runtime guard for untyped $Token hooks)
               || strspn($token, self::TOKEN_CHARS) !== strlen($token)
            ) {
               throw new Status(
                  Codes::InvalidArgument,
                  'Invalid bearer token returned by $Token hook.'
               );
            }
            $headers['authorization'] = "Bearer {$token}";
         }
      }

      // :
      return $headers;
   }

   /**
    * Decode a completed buffered unary `HTTP_Client_CLI\Request\Response` into `Reply<T>`.
    *
    * @template T of Message
    *
    * @param Answer $Response Completed HTTP/2 response.
    * @param class-string<T> $response Concrete proto3 response message class.
    *
    * @return Reply<T>
    *
    * @throws Status On any transport error, non-OK gRPC status, or decode failure.
    */
   private function decode (#[SensitiveParameter] Answer $Response, string $response): Reply
   {
      // ? Transport / policy / HTTP/2 stream failure (`code === 0`)
      if ($Response->code === 0) {
         throw Stream::translate($Response);
      }

      $headers = $Response->headers;
      $trailers = $Response->trailers;
      $body = $Response->body;
      $hasTrailerStatus = isSet($trailers['grpc-status']);
      $hasHeaderStatus = isSet($headers['grpc-status']);
      $trailersOnly = $trailers === [] && $hasHeaderStatus && $body === '';

      // ? Non-200 HTTP response: honor grpc-status if present, else HTTP-to-gRPC fallback
      if ($Response->code !== 200) {
         $Status = $hasTrailerStatus
            ? Stream::import($trailers, $Response->code)
            : Stream::import($headers, $Response->code);
         if ($Status->Code === Codes::Ok) {
            $Status = new Status(
               Codes::map($Response->code),
               "Unexpected HTTP {$Response->code} response with OK gRPC status.",
               $Status->Trailers,
            );
         }

         throw $Status;
      }

      // ? Trailers-Only HTTP 200 response (requires zero body bytes)
      if ($trailersOnly) {
         $Status = Stream::import($headers, 200);
         if ($Status->Code !== Codes::Ok) {
            throw $Status;
         }

         $rawType = $headers['content-type'] ?? null;
         if (is_string($rawType) === false || Wire::accept($rawType) === false) {
            $label = is_string($rawType) ? $rawType : '';
            throw new Status(
               Codes::Unknown,
               "Unexpected non-gRPC HTTP 200 Content-Type '{$label}'.",
               $Status->Trailers,
            );
         }

         throw new Status(
            Codes::Internal,
            'Missing response message for unary gRPC call.',
            $Status->Trailers,
         );
      }

      // ? Normal HTTP 200 response: validate Content-Type and trailing `grpc-status`
      $rawType = $headers['content-type'] ?? null;
      if (is_string($rawType) === false || Wire::accept($rawType) === false) {
         $label = is_string($rawType) ? $rawType : '';
         throw new Status(
            Codes::Unknown,
            "Unexpected non-gRPC HTTP 200 Content-Type '{$label}'."
         );
      }

      if ($hasTrailerStatus === false) {
         throw new Status(
            Codes::Unknown,
            'Server closed the HTTP 200 gRPC stream without sending grpc-status trailers.'
         );
      }

      // ? Hot-path fast lane for canonical `OK` with no custom trailers
      if ($trailers === ['grpc-status' => '0']) {
         $Status = new Status(Codes::Ok);
      }
      else {
         try {
            $Status = Status::import($trailers, 200);
         }
         catch (InvalidArgumentException) {
            throw new Status(Codes::Internal, 'Invalid gRPC response trailer metadata.');
         }

         if ($Status->Code !== Codes::Ok) {
            throw $Status;
         }
      }

      // @ Extract optional response `grpc-encoding`
      $encoding = null;
      if (isSet($headers['grpc-encoding'])) {
         $rawEncoding = $headers['grpc-encoding'];
         if (is_string($rawEncoding) === false) {
            throw new Status(Codes::Internal, 'Duplicate grpc-encoding response header.');
         }
         if ($rawEncoding !== '' && $rawEncoding !== Wire::ENCODING_IDENTITY) {
            $encoding = $rawEncoding;
         }
      }

      if ($body === '') {
         throw new Status(
            Codes::Internal,
            'Missing response message for unary gRPC call.',
            $Status->Trailers,
         );
      }

      // @ Unpack single LPM frame and decode Protobuf message
      $payload = Wire::unpack($body, $this->maxReceiveSize, $encoding);
      try {
         $Message = ProtobufWire::decode($payload, $response, $this->maxReceiveSize);
      }
      catch (ProtobufFailure $Failure) {
         throw Stream::convert($Failure, outbound: false);
      }

      $InitialMetadata = Stream::extract($headers);

      // :
      return new Reply($Message, $Status, $InitialMetadata, $Status->Trailers);
   }

   /**
    * Validate canonical method path, response class, and per-call timeout.
    *
    * @throws InvalidArgumentException On invalid arguments.
    */
   private static function validate (
      string $method,
      string $response,
      null|int|float $timeout,
   ): void
   {
      $length = strlen($method);
      $slash = $length > 2 ? strpos($method, '/', 1) : false;
      if (
         $length < 4
         || $method[0] !== '/'
         || $slash === false
         || $slash === 1
         || $slash === $length - 1
         || strpos($method, '/', $slash + 1) !== false
         || strspn($method, self::METHOD_CHARS) !== $length
         || str_contains($method, '..')
      ) {
         throw new InvalidArgumentException("RPC_Client_CLI: invalid gRPC method path '{$method}'; expected '/<Service>/<Method>'.");
      }
      if (is_subclass_of($response, Message::class) === false) {
         throw new InvalidArgumentException("RPC_Client_CLI: response class '{$response}' must extend " . Message::class . '.');
      }
      if ($timeout !== null && (is_finite((float) $timeout) === false || $timeout < 0)) {
         throw new InvalidArgumentException('RPC_Client_CLI: per-call $timeout must be a non-negative finite number.');
      }
   }

   /**
    * Convert positive seconds into nanoseconds with overflow saturation.
    */
   private static function measure (int|float $seconds): int
   {
      if ($seconds >= (PHP_INT_MAX / 1_000_000_000)) {
         return PHP_INT_MAX;
      }

      // :
      return max(1, (int) round($seconds * 1_000_000_000));
   }

   /**
    * Ensure `ext-zlib` gzip encoding is available when compression is requested.
    *
    * @throws Status With `Codes::Unimplemented` when `gzencode()` is unavailable.
    */
   private static function verify (): void
   {
      if (self::$probed === false) {
         self::probe();
      }
      if (self::$canGzencode === false) {
         throw new Status(
            Codes::Unimplemented,
            'gRPC gzip compression requires ext-zlib.'
         );
      }
   }

   /**
    * Probe optional `ext-zlib` capabilities once.
    */
   private static function probe (): void
   {
      self::$probed = true;
      self::$canGzencode = function_exists('gzencode');
      self::$canInflate = function_exists('inflate_init')
         && function_exists('inflate_add')
         && function_exists('inflate_get_status')
         && function_exists('inflate_get_read_len');
   }
}
