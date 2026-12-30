<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


use const PHP_INT_MAX;
use function explode;
use function function_exists;
use function hrtime;
use function is_array;
use function is_object;
use function is_string;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use Closure;
use Fiber;
use Generator;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds as ProtobufKinds;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Delay;
use Bootgly\API\RPC\GRPC as CoreGRPC;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Method;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Timeout;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Failure as BodyFailure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout as ResponseTimeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer as ResponseWriter;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;


/**
 * Invokable gRPC over HTTP/2 server route handler (`WPI\Nodes\HTTP_Server_CLI\Router\GRPC`).
 *
 * Mounts one or more transport-independent `API\RPC\GRPC\Service` descriptors
 * onto Bootgly's HTTP/2 server (either coexisting with REST routes under
 * `Protocols::Auto` or on a dedicated `Protocols::HTTP2` listener):
 *
 * ```php
 * $GRPC = (new GRPC($BenchmarkService))->monitor($Health);
 *
 * // Fast buffered unary mount (zero-Fiber D6 fast path):
 * yield $Router->route('/benchmark.BenchmarkService/GetSum', $GRPC, [POST]);
 *
 * // Or mount all services + UNIMPLEMENTED fallback automatically (preserves
 * // the zero-Fiber D6 buffered fast path on Unary routes):
 * foreach ($GRPC->export() as $entry) {
 *    yield $Router->route(...$entry);
 * }
 *
 * // Or single-line catch-all for all 4 call types + UNIMPLEMENTED (streamed
 * // mount: spawns a deferred Fiber per call, including Unary — use `export()`
 * // or static buffered routes for maximum unary throughput):
 * yield $Router->route('/:service/:method', $GRPC, [POST], stream: true);
 * ```
 *
 * Supports all 4 gRPC call cardinalities (`Unary`, `ServerStream`,
 * `ClientStream`, `BidiStream`), per-message gzip compression, ASCII and `-bin`
 * initial/trailing metadata, monotonic `grpc-timeout` enforcement independent
 * of `Response::$Deadline`, live `RST_STREAM` cancellation, Trailers-Only
 * status responses, and `grpc.health.v1.Health` (`Check` + push `Watch`).
 */
final class GRPC
{
   /** Pre-allocated canonical `OK` trailer map hitting `Encoder_HTTP2::GRPC_OK_TRAILER_BLOCK`. */
   private const array OK_TRAILERS = ['grpc-status' => '0'];
   /** Mirrors `Response\Raw\Header::$framing` explicit Content-Type bit (private const folds at compile time). */
   private const int HEADER_CONTENT_TYPE = 4;
   /** Fallback trailer map when user-supplied trailing metadata violates RFC 9110/9113 trailer rules. */
   private const array INVALID_TRAILERS = [
      'grpc-status' => '13',
      'grpc-message' => 'Invalid response trailers.',
   ];
   /** Maximum queued push messages on a subscription-bridged stream (e.g. `Health/Watch`). */
   private const int MAX_SUBSCRIPTION_QUEUE = 1_024;

   // * Config
   /** Default maximum inbound message payload size in bytes. */
   public private(set) int $maxReceiveSize;
   /** Default maximum outbound message payload size in bytes. */
   public private(set) int $maxSendSize;
   /** Per-stream pending-output watermark in bytes before `Stream::write()` parks the Fiber. */
   public private(set) int $watermark;
   /** Default per-call response gzip opt-in when the client advertises `grpc-accept-encoding: gzip`. */
   public private(set) bool $compress;
   /** Per-stream inbound request-body wall-timeout override in seconds (`null` = HTTP/2 default, `0` = disabled on streaming RPCs). */
   public private(set) null|int $wallTimeout;
   /** Per-stream inbound request-body idle-timeout override in seconds (`null` = HTTP/2 default, `0` = disabled on streaming RPCs). */
   public private(set) null|int $idleTimeout;

   // * Metadata
   /**
    * Registered gRPC service descriptors keyed by service name.
    *
    * @var array<string,Service>
    */
   public private(set) array $Services = [];
   /**
    * Precomputed O(1) method dispatch table keyed by full `:path` (`/{service}/{method}`).
    *
    * @var array<string,Method>
    */
   public private(set) array $Methods = [];
   /**
    * Precomputed handler context-parameter flags keyed by full `:path`.
    *
    * When `false` on a buffered unary handler, skips `Context` and `Metadata`
    * allocation entirely on the D6 hot path.
    *
    * @var array<string,bool>
    */
   private array $contextful = [];
   /**
    * Precomputed 1-parameter buffered `Calls::Unary` dispatch tuples keyed by
    * full `:path` for the ultra-hot zero-Fiber `D6` fast lane.
    *
    * @var array<string,array{0:class-string<Message>,1:class-string<Message>,2:Closure,3:int,4:int}>
    */
   private array $fastUnary = [];
   /**
    * Precomputed flags for `ServerStream` methods implementing the
    * `(Message, Closure $Emit): Closure` subscription contract (such as
    * `API\RPC\GRPC::serve($Health)`'s `Watch`).
    *
    * @var array<string,bool>
    */
   private array $subscriptions = [];
   private static bool $probed = false;
   private static bool $canGzencode = false;
   private static bool $canInflate = false;


   /**
    * @param Service|array<int,Service> $Services Initial gRPC service descriptor(s).
    * @param int $maxReceiveSize Default maximum inbound message size in bytes (`>= 0`).
    * @param int $maxSendSize Default maximum outbound message size in bytes (`>= 0`).
    * @param int $watermark Per-stream pending-output watermark in bytes (`>= 1`).
    * @param bool $compress Default per-call response gzip opt-in.
    * @param null|int $wallTimeout Per-stream inbound wall-timeout override in seconds (`null` = HTTP/2 default, `0` = disabled on client/bidi streams).
    * @param null|int $idleTimeout Per-stream inbound idle-timeout override in seconds (`null` = HTTP/2 default, `0` = disabled on client/bidi streams).
    *
    * @throws InvalidArgumentException When any bound is invalid or service methods collide.
    */
   public function __construct (
      Service|array $Services = [],
      int $maxReceiveSize = Wire::DEFAULT_MAX_SIZE,
      int $maxSendSize = Wire::DEFAULT_MAX_SIZE,
      int $watermark = 65_536,
      bool $compress = false,
      null|int $wallTimeout = null,
      null|int $idleTimeout = null,
   )
   {
      if ($maxReceiveSize < 0) {
         throw new InvalidArgumentException("GRPC maxReceiveSize cannot be negative ({$maxReceiveSize}).");
      }
      if ($maxSendSize < 0) {
         throw new InvalidArgumentException("GRPC maxSendSize cannot be negative ({$maxSendSize}).");
      }
      if ($watermark < 1) {
         throw new InvalidArgumentException("GRPC watermark must be positive ({$watermark}).");
      }
      if ($wallTimeout !== null && $wallTimeout < 0) {
         throw new InvalidArgumentException("GRPC wallTimeout cannot be negative ({$wallTimeout}).");
      }
      if ($idleTimeout !== null && $idleTimeout < 0) {
         throw new InvalidArgumentException("GRPC idleTimeout cannot be negative ({$idleTimeout}).");
      }

      // * Config
      $this->maxReceiveSize = $maxReceiveSize;
      $this->maxSendSize = $maxSendSize;
      $this->watermark = $watermark;
      $this->compress = $compress;
      $this->wallTimeout = $wallTimeout;
      $this->idleTimeout = $idleTimeout;

      // @ Register initial service descriptors
      if ($Services instanceof Service) {
         $this->register($Services);
      }
      else if ($Services !== []) {
         $this->register(...$Services);
      }
   }

   /**
    * Register one or more `Service` descriptors and precompute their O(1)
    * dispatch paths, handler arities and subscription bridges.
    *
    * Validates all provided services and method paths atomically before
    * mutating any internal dispatch table.
    *
    * @param Service ...$Services Service descriptors to register.
    *
    * @return static
    *
    * @throws InvalidArgumentException When any service name or method path collides.
    */
   public function register (Service ...$Services): static
   {
      // @ Pass 1: validate service names and method paths atomically before mutating state
      $seenServices = [];
      $seenPaths = [];
      foreach ($Services as $Service) {
         if (isSet($this->Services[$Service->name]) || isSet($seenServices[$Service->name])) {
            throw new InvalidArgumentException("gRPC service '{$Service->name}' is already registered.");
         }
         $seenServices[$Service->name] = true;

         foreach ($Service->Routes as $path => $Method) {
            if (isSet($this->Methods[$path]) || isSet($seenPaths[$path])) {
               throw new InvalidArgumentException("gRPC method '{$path}' is already registered.");
            }
            $seenPaths[$path] = true;
         }
      }

      // @ Pass 2: commit services and precompute O(1) dispatch metadata
      foreach ($Services as $Service) {
         $this->Services[$Service->name] = $Service;

         foreach ($Service->Routes as $path => $Method) {
            $Reflection = new ReflectionFunction($Method->Handler);
            $arity = $Reflection->getNumberOfParameters();
            $Params = $Reflection->getParameters();

            $subscription = false;
            if ($Method->Call === Calls::ServerStream && isSet($Params[1])) {
               $SecondType = $Params[1]->getType();
               if ($SecondType instanceof ReflectionNamedType && $SecondType->getName() === Closure::class) {
                  $subscription = true;
               }
            }

            $needsContext = match ($Method->Call) {
               Calls::Unary, Calls::ClientStream => $arity >= 2,
               Calls::ServerStream => $subscription === false && $arity >= 3,
               Calls::BidiStream => $arity >= 3,
            };

            $this->Methods[$path] = $Method;
            $this->contextful[$path] = $needsContext;
            $this->subscriptions[$path] = $subscription;
            if ($Method->Call === Calls::Unary && $needsContext === false) {
               $this->fastUnary[$path] = [
                  $Method->request,
                  $Method->response,
                  $Method->Handler,
                  $Method->maxReceiveSize ?? $this->maxReceiveSize,
                  $Method->maxSendSize ?? $this->maxSendSize,
               ];
            }
         }
      }

      // :
      return $this;
   }

   /**
    * Register the standard `grpc.health.v1.Health` service (`Check` unary +
    * live push `Watch` server-streaming) backed by a `Health` registry.
    *
    * @param Health $Health Stateful health registry.
    *
    * @return static
    */
   public function monitor (Health $Health): static
   {
      // :
      return $this->register(CoreGRPC::serve($Health));
   }

   /**
    * Export route registration entries ready to splat into `$Router->route(...$entry)`.
    *
    * Yields each registered RPC path with `stream: false` for `Unary` and
    * `ServerStream` (preserving the zero-Fiber buffered `D6` fast lane for
    * unary RPCs) and `stream: true` for `ClientStream` and `BidiStream`,
    * followed by a `/:service/:method` (`stream: true`) fallback for canonical
    * `UNIMPLEMENTED` responses on unknown RPCs when `$fallback` is `true`.
    *
    * @param bool $fallback Whether to append the `/:service/:method` `UNIMPLEMENTED` catch-all route.
    *
    * @return Generator<int,array{route:string,handler:self,methods:array<int,string>,stream:bool}>
    */
   public function export (bool $fallback = true): Generator
   {
      // @@ Emit exact static routes per registered RPC method
      foreach ($this->Methods as $path => $Method) {
         yield [
            'route' => $path,
            'handler' => $this,
            'methods' => ['POST'],
            'stream' => $Method->Call === Calls::ClientStream || $Method->Call === Calls::BidiStream,
         ];
      }

      // ? Optional catch-all route for canonical UNIMPLEMENTED on unknown methods
      if ($fallback) {
         yield [
            'route' => '/:service/:method',
            'handler' => $this,
            'methods' => ['POST'],
            'stream' => true,
         ];
      }
   }

   /**
    * Handle one incoming HTTP request routed to this gRPC endpoint.
    *
    * @param Request $Request Incoming HTTP request.
    * @param Response $Response HTTP response to populate or defer.
    *
    * @return Response
    */
   public function __invoke (Request $Request, Response $Response): Response
   {
      // ? 1. gRPC requires HTTP/2 (never HTTP/1.x)
      if ($Request->stream === 0) {
         $Response->code(426);
         $Response->Header->set('Upgrade', 'h2c');
         $Response->Header->own('Content-Type', 'text/plain; charset=utf-8');
         $Response->Body->raw = 'gRPC requires HTTP/2.';

         return $Response;
      }

      // ? 2. gRPC requires POST
      if ($Request->method !== 'POST') {
         $Response->code(405);
         $Response->Header->set('Allow', 'POST');
         $Response->Header->own('Content-Type', 'text/plain; charset=utf-8');
         $Response->Body->raw = 'gRPC requires POST.';

         return $Response;
      }

      // ! Direct lowercase header map read (avoids Header::get() call on D6 hot path)
      $headers = $Request->headers;

      // ? 3. Media type must be `application/grpc` or `application/grpc+<subtype>`
      $rawType = $headers['content-type'] ?? '';
      if (
         $rawType !== Wire::CONTENT_TYPE
         && (is_string($rawType) === false || Wire::accept($rawType) === false)
      ) {
         $Response->code(415);
         $Response->Header->own('Content-Type', 'text/plain; charset=utf-8');
         $Response->Body->raw = 'Unsupported Media Type: expected application/grpc.';

         return $Response;
      }

      // ? 4. Validate inbound `grpc-encoding`
      $requestEncoding = null;
      if (isSet($headers['grpc-encoding'])) {
         $rawEncoding = $headers['grpc-encoding'];
         if (is_string($rawEncoding) === false) {
            return $this->fail(
               $Response,
               new Status(Codes::InvalidArgument, 'Duplicate grpc-encoding header.')
            );
         }

         if ($rawEncoding !== Wire::ENCODING_IDENTITY) {
            if (self::$probed === false) {
               self::probe();
            }

            if ($rawEncoding === Wire::ENCODING_GZIP && self::$canInflate) {
               $requestEncoding = Wire::ENCODING_GZIP;
            }
            else {
               $Response->Header->set(
                  'grpc-accept-encoding',
                  self::$canInflate ? 'identity,gzip' : Wire::ENCODING_IDENTITY
               );
               if (strlen($rawEncoding) <= 64) {
                  $displayEncoding = $rawEncoding;
               }
               else {
                  $prefix = substr($rawEncoding, 0, 64);
                  $displayEncoding = "{$prefix}...";
               }

               return $this->fail(
                  $Response,
                  new Status(Codes::Unimplemented, "Unsupported grpc-encoding '{$displayEncoding}'.")
               );
            }
         }
      }

      // @ 5. Ultra-hot zero-Fiber 1-arg uncompressed buffered Unary fast path (HttpArena D6)
      //      Handles both untimed calls and inline `grpc-timeout` checks without Fiber overhead.
      //      Skipped when already inside a deferred Fiber so suspending handlers go through `Reader`
      //      and account decoded messages against `Shares::Inbound`.
      $path = $Request->URI;
      if (
         $requestEncoding === null
         && $this->compress === false
         && isSet($this->fastUnary[$path])
         && ($Request->Body->streaming === false || $Request->Body->streamed === false)
         && Fiber::getCurrent() === null
      ) {
         $fastDeadline = null;
         if (isSet($headers['grpc-timeout'])) {
            $rawTimeout = $headers['grpc-timeout'];
            if (is_string($rawTimeout) === false) {
               return $this->fail(
                  $Response,
                  new Status(Codes::InvalidArgument, 'Invalid grpc-timeout header.')
               );
            }

            $timeout = Timeout::parse($rawTimeout);
            if ($timeout === null) {
               return $this->fail(
                  $Response,
                  new Status(Codes::InvalidArgument, 'Invalid grpc-timeout header.')
               );
            }
            if ($timeout <= 0) {
               return $this->fail(
                  $Response,
                  new Status(Codes::DeadlineExceeded, 'Deadline exceeded.')
               );
            }

            $now = (int) hrtime(true);
            $fastDeadline = $timeout >= PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $timeout;
         }

         [$reqClass, $resClass, $Handler, $maxReceive, $maxSend] = $this->fastUnary[$path];

         try {
            $payload = Wire::unpack($Request->Body->raw, $maxReceive, null);
            $RequestMessage = ProtobufWire::decode($payload, $reqClass, $maxReceive);
            $ResponseMessage = $Handler($RequestMessage);

            if ($fastDeadline !== null && $fastDeadline < PHP_INT_MAX && (int) hrtime(true) >= $fastDeadline) {
               return $this->fail(
                  $Response,
                  new Status(Codes::DeadlineExceeded, 'Deadline exceeded.')
               );
            }

            if (
               is_object($ResponseMessage) === false
               || ($ResponseMessage::class !== $resClass && ($ResponseMessage instanceof $resClass) === false)
            ) {
               throw new Status(
                  Codes::Internal,
                  'gRPC handler returned an unexpected response message type.'
               );
            }
            /** @var Message $ResponseMessage */

            $outPayload = ProtobufWire::encode($ResponseMessage, $maxSend);
            $outFrame = Wire::pack($outPayload, false, $maxSend, null);

            if ($Response->code !== 200) {
               $Response->code(200);
            }

            // ! Default media type leaves `$Header->fields` empty on clean requests so
            //   `Header::build()` stays on its static cache; override explicitly if a
            //   middleware or worker preset already wrote a `Content-Type` header.
            if (($Response->Header->framing & self::HEADER_CONTENT_TYPE) !== 0) {
               $Response->Header->own('Content-Type', Wire::CONTENT_TYPE);
            }
            else {
               $Response->Header->type = Wire::CONTENT_TYPE;
            }
            $Response->Body->raw = $outFrame;
            $Response->trailers = self::OK_TRAILERS;

            return $Response;
         }
         catch (Status $Status) {
            if ($Status->Code === Codes::Ok) {
               $Status = new Status(
                  Codes::Internal,
                  'gRPC handler threw OK status without producing a response message.',
                  $Status->Trailers,
                  $Status,
               );
            }

            return $this->fail($Response, $Status);
         }
         catch (ProtobufFailure $Failure) {
            return $this->fail($Response, self::map($Failure));
         }
         catch (Throwable $Throwable) {
            self::report($Throwable, $Request);

            return $this->fail(
               $Response,
               new Status(Codes::Internal, 'Internal server error.')
            );
         }
      }

      // ? 6. O(1) method lookup by exact `:path` (`/{service}/{method}`)
      $Method = $this->Methods[$path] ?? null;
      if ($Method === null) {
         if (strlen($path) <= 128) {
            $label = $path;
         }
         else {
            $prefix = substr($path, 0, 128);
            $label = "{$prefix}...";
         }

         return $this->fail(
            $Response,
            new Status(Codes::Unimplemented, "Unknown gRPC method '{$label}'.")
         );
      }

      // ? 7. Parse optional `grpc-timeout`
      $timeout = null;
      if (isSet($headers['grpc-timeout'])) {
         $rawTimeout = $headers['grpc-timeout'];
         if (is_string($rawTimeout) === false) {
            return $this->fail(
               $Response,
               new Status(Codes::InvalidArgument, 'Invalid grpc-timeout header.')
            );
         }

         $timeout = Timeout::parse($rawTimeout);
         if ($timeout === null) {
            return $this->fail(
               $Response,
               new Status(Codes::InvalidArgument, 'Invalid grpc-timeout header.')
            );
         }
         if ($timeout <= 0) {
            return $this->fail(
               $Response,
               new Status(Codes::DeadlineExceeded, 'Deadline exceeded.')
            );
         }
      }

      // @ 8. Zero-Fiber synchronous buffered Unary path (contextful or gzip)
      if (
         $Method->Call === Calls::Unary
         && ($Request->Body->streaming === false || $Request->Body->streamed === false)
         && $timeout === null
         && Fiber::getCurrent() === null
      ) {
         return $this->execute($Request, $Response, $Method, $path, $headers, $requestEncoding);
      }

      // @ 9. Full deferred pipeline (streaming RPCs, streamed-route Unary, or timed Unary)
      return $this->stream($Request, $Response, $Method, $path, $requestEncoding, $timeout);
   }

   /**
    * Zero-Fiber synchronous buffered Unary execution path (HttpArena D6).
    *
    * Avoids `Fiber`, `Stream`, `Writer`, `Scheduler`, and (for 1-parameter
    * handlers) `Context` / `Metadata` allocation, feeding `Encoder_HTTP2`'s
    * pre-encoded `GRPC_OK_TRAILER_BLOCK` fast lane.
    *
    * @param array<int|string,mixed> $headers
    */
   private function execute (
      Request $Request,
      Response $Response,
      Method $Method,
      string $path,
      #[SensitiveParameter] array $headers,
      null|string $requestEncoding,
   ): Response
   {
      $maxReceive = $Method->maxReceiveSize ?? $this->maxReceiveSize;
      $maxSend = $Method->maxSendSize ?? $this->maxSendSize;
      $Context = null;

      try {
         $payload = Wire::unpack($Request->Body->raw, $maxReceive, $requestEncoding);
         $RequestMessage = Protobuf::decode($payload, $Method->request, maxSize: $maxReceive);

         // @ Skip Context + Metadata allocation when unary handler takes only the request message
         if ($this->contextful[$path] === false) {
            $ResponseMessage = ($Method->Handler)($RequestMessage);
         }
         else {
            $Context = new Context(
               $Request,
               Context::extract($Request),
               null,
               Cancellation::fetch($Request),
               $this->compress,
            );
            $ResponseMessage = ($Method->Handler)($RequestMessage, $Context);
         }

         if (($ResponseMessage instanceof $Method->response) === false) {
            throw new Status(
               Codes::Internal,
               'gRPC handler returned an unexpected response message type.'
            );
         }

         $wantGzip = $Context !== null ? $Context->compress : $this->compress;
         $useGzip = $wantGzip && self::accept($headers);

         $outPayload = Protobuf::encode($ResponseMessage, maxSize: $maxSend);
         $outFrame = Wire::pack(
            $outPayload,
            compressed: $useGzip,
            maxSize: $maxSend,
            encoding: $useGzip ? Wire::ENCODING_GZIP : null,
         );

         if ($Response->code !== 200) {
            $Response->code(200);
         }

         if ($Context !== null && $Context->Headers->empty === false) {
            self::apply($Response, Context::prepare($Context->Headers, $useGzip));
         }
         else if ($useGzip) {
            $Response->Header->set('grpc-encoding', Wire::ENCODING_GZIP);
         }

         if (($Response->Header->framing & self::HEADER_CONTENT_TYPE) !== 0) {
            $Response->Header->own('Content-Type', Wire::CONTENT_TYPE);
         }
         else {
            $Response->Header->type = Wire::CONTENT_TYPE;
         }
         $Response->Body->raw = $outFrame;

         if ($Context === null || $Context->Trailers->empty) {
            // ! Pre-allocated constant hits `Encoder_HTTP2::GRPC_OK_TRAILER_BLOCK`
            $Response->trailers = self::OK_TRAILERS;
         }
         else {
            $Response->trailers = self::sanitize((new Status(Codes::Ok, '', $Context->Trailers))->export());
         }

         // :
         return $Response;
      }
      catch (Status $Status) {
         if ($Status->Code === Codes::Ok) {
            $Status = new Status(
               Codes::Internal,
               'gRPC handler threw OK status without producing a response message.',
               $Status->Trailers,
               $Status,
            );
         }

         return $this->fail($Response, $this->merge($Status, $Context), $Context?->Headers);
      }
      catch (ProtobufFailure $Failure) {
         return $this->fail($Response, $this->merge(self::map($Failure), $Context), $Context?->Headers);
      }
      catch (Throwable $Throwable) {
         self::report($Throwable, $Request);

         // ! Sanitize unexpected exceptions so internal messages/traces never reach the wire
         return $this->fail(
            $Response,
            $this->merge(new Status(Codes::Internal, 'Internal server error.'), $Context),
            $Context?->Headers,
         );
      }
   }

   /**
    * Full deferred execution pipeline for streaming RPCs, streamed-route unary
    * calls, and calls carrying a `grpc-timeout` deadline.
    */
   private function stream (
      Request $Request,
      Response $Response,
      Method $Method,
      string $path,
      null|string $requestEncoding,
      null|int $timeout,
   ): Response
   {
      $work = function (Response $Response, Request $Snapshot) use ($Method, $path, $requestEncoding, $timeout): void {
         // @ Tune inbound streamed body immediately: keep `idleQuantum = 1` so
         //   legitimate low-rate gRPC streams refresh their idle deadline on
         //   every non-empty frame, while single-request RPCs (`Unary` and
         //   `ServerStream`) never inherit disabled (`0`) timeouts (`R1-02`).
         if ($Snapshot->Body->streamed) {
            $singleRequest = $Method->Call === Calls::Unary || $Method->Call === Calls::ServerStream;
            $Snapshot->Body->tune(
               wallTimeout: $singleRequest && $this->wallTimeout === 0 ? null : $this->wallTimeout,
               idleTimeout: $singleRequest && $this->idleTimeout === 0 ? null : $this->idleTimeout,
               idleQuantum: 1,
            );
         }

         $Cancellation = Cancellation::fetch($Response) ?? Cancellation::fetch($Snapshot);
         if (self::halt($Cancellation)) {
            return;
         }

         // @ Arm monotonic `grpc-timeout` timer independent of `Response::$Deadline`
         $deadline = null;
         $timerId = null;
         $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
         if ($timeout !== null) {
            $now = (int) hrtime(true);
            $headroom = PHP_INT_MAX - $now;
            $deadline = $timeout >= $headroom ? PHP_INT_MAX : $now + $timeout;

            if ($deadline < PHP_INT_MAX && $Event !== null) {
               $Fiber = Fiber::getCurrent();
               if ($Fiber !== null) {
                  $FiberRef = WeakReference::create($Fiber);
                  $CancelRef = $Cancellation !== null ? WeakReference::create($Cancellation) : null;
                  $EventRef = WeakReference::create($Event);
                  // ! Drop local strong Fiber reference before any suspension
                  unset($Fiber);

                  $timerId = $Event->defer(
                     $deadline,
                     static function () use ($FiberRef, $CancelRef, $EventRef): void {
                        $Cancel = $CancelRef?->get();
                        if ($CancelRef !== null && ($Cancel === null || $Cancel->settled)) {
                           return;
                        }
                        $Target = $FiberRef->get();
                        $Scheduler = $EventRef->get();
                        if (
                           $Target !== null
                           && $Scheduler !== null
                           && $Target->isSuspended()
                           && ($Cancel === null || Cancellation::fetch($Target) === $Cancel)
                        ) {
                           $Scheduler->interrupt(
                              $Target,
                              new Status(Codes::DeadlineExceeded, 'Deadline exceeded.')
                           );
                        }
                     }
                  );
               }
            }
         }

         $Context = null;
         $Writer = null;
         $Reader = null;

         try {
            $maxReceive = $Method->maxReceiveSize ?? $this->maxReceiveSize;
            $maxSend = $Method->maxSendSize ?? $this->maxSendSize;
            $gzipAccepted = self::accept($Snapshot->headers);

            $Context = new Context(
               $Snapshot,
               Context::extract($Snapshot),
               $deadline,
               $Cancellation,
               $this->compress,
            );
            $Writer = new Writer(
               $Response,
               $Context,
               $Method->response,
               $maxSend,
               $this->watermark,
               $gzipAccepted,
            );
            $Reader = new Reader(
               $Snapshot,
               $Context,
               $Method->request,
               $maxReceive,
               $requestEncoding,
            );

            $needsContext = $this->contextful[$path];

            switch ($Method->Call) {
               case Calls::Unary:
                  $RequestMessage = $Reader->receive();
                  if ($RequestMessage === null) {
                     throw new Status(Codes::Internal, 'Unary gRPC request received no message.');
                  }
                  if ($Reader->receive() !== null) {
                     throw new Status(Codes::Internal, 'Unary gRPC request received multiple messages.');
                  }

                  $ResponseMessage = $needsContext
                     ? ($Method->Handler)($RequestMessage, $Context)
                     : ($Method->Handler)($RequestMessage);

                  if ($Context->expired) {
                     throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
                  }
                  if ($Context->cancelled) {
                     return;
                  }
                  if (($ResponseMessage instanceof $Method->response) === false) {
                     throw new Status(
                        Codes::Internal,
                        'gRPC handler returned an unexpected response message type.'
                     );
                  }

                  if ($Writer->send($ResponseMessage)) {
                     $this->conclude($Response, $Writer, $Context, new Status(Codes::Ok, '', $Context->Trailers));
                  }
                  break;

               case Calls::ServerStream:
                  $RequestMessage = $Reader->receive();
                  if ($RequestMessage === null) {
                     throw new Status(Codes::Internal, 'Server-streaming gRPC request received no message.');
                  }
                  if (
                     $this->subscriptions[$path]
                     && $RequestMessage instanceof CheckRequest
                     && $RequestMessage->Unknowns !== []
                  ) {
                     $RequestMessage->Unknowns = [];
                     $Reader->retain($RequestMessage);
                  }
                  if ($Reader->receive() !== null) {
                     throw new Status(Codes::Internal, 'Server-streaming gRPC request received multiple messages.');
                  }
                  $Reader->close();

                  if ($this->subscriptions[$path]) {
                     $this->subscribe($Method, $RequestMessage, $Reader, $Writer, $Context, $Cancellation);
                  }
                  else if ($needsContext) {
                     ($Method->Handler)($RequestMessage, $Writer, $Context);
                  }
                  else {
                     ($Method->Handler)($RequestMessage, $Writer);
                  }

                  if ($Context->expired) {
                     throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
                  }
                  if ($Context->cancelled) {
                     return;
                  }

                  $this->conclude($Response, $Writer, $Context, new Status(Codes::Ok, '', $Context->Trailers));
                  break;

               case Calls::ClientStream:
                  $ResponseMessage = $needsContext
                     ? ($Method->Handler)($Reader, $Context)
                     : ($Method->Handler)($Reader);

                  if ($Context->expired) {
                     throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
                  }
                  if ($Context->cancelled) {
                     return;
                  }
                  if (($ResponseMessage instanceof $Method->response) === false) {
                     throw new Status(
                        Codes::Internal,
                        'gRPC handler returned an unexpected response message type.'
                     );
                  }

                  if ($Writer->send($ResponseMessage)) {
                     $this->conclude($Response, $Writer, $Context, new Status(Codes::Ok, '', $Context->Trailers));
                  }
                  break;

               case Calls::BidiStream:
                  if ($needsContext) {
                     ($Method->Handler)($Reader, $Writer, $Context);
                  }
                  else {
                     ($Method->Handler)($Reader, $Writer);
                  }

                  if ($Context->expired) {
                     throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
                  }
                  if ($Context->cancelled) {
                     return;
                  }

                  $this->conclude($Response, $Writer, $Context, new Status(Codes::Ok, '', $Context->Trailers));
                  break;
            }
         }
         catch (Status $Status) {
            if (self::halt($Cancellation) === false) {
               if (
                  $Status->Code === Codes::Ok
                  && ($Method->Call === Calls::Unary || $Method->Call === Calls::ClientStream)
                  && ($Writer === null || $Writer->sent === 0)
               ) {
                  $Status = new Status(
                     Codes::Internal,
                     'gRPC handler threw OK status without producing a response message.',
                     $Status->Trailers,
                     $Status,
                  );
               }

               $this->conclude($Response, $Writer, $Context, $this->merge($Status, $Context));
            }
         }
         catch (ProtobufFailure $Failure) {
            if (self::halt($Cancellation) === false) {
               $this->conclude($Response, $Writer, $Context, $this->merge(self::map($Failure), $Context));
            }
         }
         catch (BodyFailure $Failure) {
            if (self::halt($Cancellation) === false) {
               $Mapped = Reader::translate($Failure, $Context?->expired === true);
               $this->conclude($Response, $Writer, $Context, $this->merge($Mapped, $Context));
            }
         }
         catch (Refusal) {
            if (self::halt($Cancellation) === false) {
               $Mapped = new Status(Codes::Unavailable, 'Server stream capacity reached.');
               $this->conclude($Response, $Writer, $Context, $this->merge($Mapped, $Context));
            }
         }
         catch (ResponseTimeout) {
            if (self::halt($Cancellation) === false) {
               $Mapped = new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
               $this->conclude($Response, $Writer, $Context, $this->merge($Mapped, $Context));
            }
         }
         catch (Eviction $Eviction) {
            throw $Eviction;
         }
         catch (Throwable $Throwable) {
            self::report($Throwable, $Snapshot);

            // ! Never leak raw internal exception details or traces over the wire
            if (self::halt($Cancellation) === false) {
               $Mapped = new Status(Codes::Internal, 'Internal server error.');
               $this->conclude($Response, $Writer, $Context, $this->merge($Mapped, $Context));
            }
         }
         finally {
            if ($timerId !== null) {
               $Event->cancel($timerId);
            }
            $Reader?->close();
            $Reader?->release();
            if ($Snapshot->Body->streamed) {
               $Snapshot->Body->close();
            }
         }
      };

      // ? Already executing inside a live deferral for this exact Response (e.g. deferred middleware)
      $Generation = Cancellation::fetch($Request);
      $Current = Fiber::getCurrent();
      if (
         $Generation !== null
         && $Generation->check() === false
         && $Current !== null
         && Cancellation::fetch($Current) === $Generation
         && Cancellation::fetch($Response) === $Generation
         && $Response === WPI->Response
      ) {
         unset($Current);
         $work($Response, $Request);

         return $Response;
      }
      unset($Current);

      // ! Decouple gRPC stream lifecycle from HTTP's pre-head `Response::$deferredTimeout`
      //   so `grpc-timeout` and inbound body timeouts remain the sole call deadlines (`R1-09`).
      // :
      return Response::$deferredTimeout > 0
         ? $Response->defer($work, timeout: PHP_INT_MAX)
         : $Response->defer($work);
   }

   /**
    * Event-driven Fiber park/wake push bridge for `ServerStream` handlers that
    * follow the `(Message $Request, Closure $Emit): Closure` subscription
    * contract (such as `API\RPC\GRPC::serve($Health)`'s `Watch`).
    *
    * Queues updates emitted from any Fiber or timer callback, wakes the owning
    * stream Fiber without polling or spinning, and guarantees `$Unsubscribe()`
    * runs in `finally` on client `RST_STREAM`, disconnect or `grpc-timeout`.
    *
    * @param Reader<Message> $Reader
    * @param Writer<Message> $Writer
    */
   private function subscribe (
      Method $Method,
      Message $RequestMessage,
      Reader $Reader,
      Writer $Writer,
      Context $Context,
      null|Cancellation $Cancellation,
   ): void
   {
      $State = new class {
         // * Data
         /** @var array<int,Message> */
         public array $Queue = [];
         public int $head = 0;
         public int $tail = 0;
         public bool $awaiting = false;
         public bool $woken = false;
         public bool $closed = false;
         public bool $overflow = false;
         /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
         public null|WeakReference $Fiber = null;
         /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
         public null|WeakReference $OwnerFiber = null;

         public function fail (): bool
         {
            // :
            return $this->overflow;
         }
      };

      $Owner = Fiber::getCurrent();
      if ($Owner !== null) {
         /** @var Fiber<mixed,mixed,mixed,mixed> $Owner */
         $State->OwnerFiber = WeakReference::create($Owner);
         unset($Owner);
      }

      $Wake = static function () use ($State, $Cancellation): void {
         if (
            $State->awaiting === false
            || $State->woken
            || $State->Fiber === null
            || isSet(TCP_Server_CLI::$Event) === false
         ) {
            return;
         }

         $Target = $State->Fiber->get();
         if (
            $Target === null
            || $Target->isSuspended() === false
            || ($Cancellation !== null && Cancellation::fetch($Target) !== $Cancellation)
         ) {
            return;
         }

         $State->woken = true;
         TCP_Server_CLI::$Event->schedule($Target, null);
      };

      if ($Cancellation !== null) {
         $Cancellation->observe(static function () use ($State, $Wake): void {
            $State->closed = true;
            $Wake();
         });
      }

      $Emit = static function (Message $Update) use ($State, $Wake, $Cancellation): void {
         if ($State->closed) {
            throw new RuntimeException('gRPC watch stream closed.');
         }
         if (($State->tail - $State->head) >= self::MAX_SUBSCRIPTION_QUEUE) {
            // ! Fast-fail: discard buffered backlog immediately and wake/interrupt the Watch Fiber
            $State->Queue = [];
            $State->head = 0;
            $State->tail = 0;
            $State->overflow = true;
            $State->closed = true;
            if ($State->awaiting) {
               $Wake();
            }
            else if (
               $State->OwnerFiber !== null
               && isSet(TCP_Server_CLI::$Event)
            ) {
               $Target = $State->OwnerFiber->get();
               if (
                  $Target !== null
                  && $Target->isSuspended()
                  && ($Cancellation === null || Cancellation::fetch($Target) === $Cancellation)
               ) {
                  TCP_Server_CLI::$Event->interrupt(
                     $Target,
                     new Status(Codes::ResourceExhausted, 'gRPC subscription queue overflow.')
                  );
               }
            }

            throw new RuntimeException('gRPC watch queue overflow.');
         }

         $State->Queue[$State->tail++] = $Update;
         $Wake();
      };

      $Unsubscribe = ($Method->Handler)($RequestMessage, $Emit);

      try {
         // @ Re-weigh `$RequestMessage` after subscription setup so handlers that
         //   discard transient fields (e.g. `Health/Watch` clearing `$Unknowns`)
         //   release freed `Shares::Inbound` budget immediately before parking.
         if ($Reader->retain($RequestMessage) === false) {
            throw new Status(
               Codes::ResourceExhausted,
               'gRPC server-stream request exceeds worker inbound memory budget.'
            );
         }

         // @@ Drain queued updates and park between transitions
         while (true) {
            if ($State->fail()) {
               throw new Status(Codes::ResourceExhausted, 'gRPC subscription queue overflow.');
            }

            while ($State->head < $State->tail) {
               $Item = $State->Queue[$State->head];
               unset($State->Queue[$State->head]);
               $State->head++;
               if ($State->head === $State->tail) {
                  $State->Queue = [];
                  $State->head = 0;
                  $State->tail = 0;
               }

               if ($Writer->send($Item) === false) {
                  if ($State->fail()) {
                     throw new Status(Codes::ResourceExhausted, 'gRPC subscription queue overflow.');
                  }

                  return;
               }
               if ($State->fail()) {
                  throw new Status(Codes::ResourceExhausted, 'gRPC subscription queue overflow.');
               }
            }

            if ($Context->expired) {
               throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
            }
            if ($State->closed || $Cancellation?->settled === true || $Writer->closed) {
               return;
            }

            $Fiber = Fiber::getCurrent();
            if ($Fiber === null) {
               return;
            }
            /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
            $State->Fiber = WeakReference::create($Fiber);
            $State->awaiting = true;
            $State->woken = false;
            // ! Release local Fiber handle before parking (prevents self-cycle on cancel)
            unset($Fiber);

            try {
               $parked = Response::pause(new Delay(60));
            }
            finally {
               $State->awaiting = false;
               $State->woken = false;
               $State->Fiber = null;
            }

            if ($parked === false) {
               return;
            }
         }
      }
      finally {
         $State->closed = true;
         $State->Queue = [];
         $State->Fiber = null;
         $State->OwnerFiber = null;
         if ($Unsubscribe instanceof Closure) {
            $Unsubscribe();
         }
      }
   }

   /**
    * Test whether the active RPC generation has been cancelled asynchronously.
    */
   private static function halt (null|Cancellation $Cancellation): bool
   {
      // :
      return $Cancellation !== null && $Cancellation->cancelled;
   }

   /**
    * Finalize a deferred gRPC stream with either trailing `HEADERS` (`close()`)
    * or a single-frame Trailers-Only `HEADERS(END_STREAM)` (`end()`).
    *
    * @param null|Writer<Message> $Writer
    */
   private function conclude (
      Response $Response,
      null|Writer $Writer,
      null|Context $Context,
      Status $Status,
   ): void
   {
      if ($Response->Stream->closed) {
         return;
      }

      $trailers = $Status->export();

      if ($Writer !== null && $Writer->opened) {
         try {
            $Response->Stream->close($trailers);
         }
         catch (InvalidArgumentException) {
            $Response->Stream->close(self::INVALID_TRAILERS);
         }
         catch (Throwable) {
            $Response->Stream->abort();
         }

         return;
      }

      $initialHeaders = $Context !== null
         ? Context::prepare($Context->Headers)
         : [];

      try {
         $Response->Stream->end(
            trailers: $trailers,
            type: Wire::CONTENT_TYPE,
            code: 200,
            headers: $initialHeaders,
         );
      }
      catch (InvalidArgumentException) {
         $Response->Stream->end(
            trailers: self::INVALID_TRAILERS,
            type: Wire::CONTENT_TYPE,
            code: 200,
         );
      }
      catch (Throwable) {
         // Stream or connection already closed
      }
   }

   /**
    * Populate a synchronous Buffered Trailers-Only gRPC error response.
    */
   private function fail (
      Response $Response,
      Status $Status,
      #[SensitiveParameter] null|Metadata $Headers = null,
   ): Response
   {
      if ($Response->code !== 200) {
         $Response->code(200);
      }

      if ($Headers !== null && $Headers->empty === false) {
         self::apply($Response, Context::prepare($Headers));
      }

      if (($Response->Header->framing & self::HEADER_CONTENT_TYPE) !== 0) {
         $Response->Header->own('Content-Type', Wire::CONTENT_TYPE);
      }
      else {
         $Response->Header->type = Wire::CONTENT_TYPE;
      }
      $Response->Body->raw = '';
      $trailers = $Status->export();
      $Response->trailers = $Status->Trailers->empty
         ? $trailers
         : self::sanitize($trailers);

      // :
      return $Response;
   }

   /**
    * Apply prepared outbound initial headers onto a buffered `Response`,
    * preserving repeated multi-value lines via `Header::queue(repeatable: true)`.
    *
    * @param array<string,string|array<int,string>> $headers
    */
   private static function apply (Response $Response, #[SensitiveParameter] array $headers): void
   {
      foreach ($headers as $key => $value) {
         $name = (string) $key;
         if (is_array($value)) {
            $Response->Header->remove($name);
            foreach ($value as $item) {
               $Response->Header->queue($name, $item, repeatable: true);
            }
         }
         else {
            $Response->Header->set($name, $value);
         }
      }
   }

   /**
    * Validate exported custom trailers against RFC 9110/9113 trailer rules,
    * falling back to canonical `INTERNAL` trailers if a handler attached a
    * forbidden HTTP header name (e.g. `host`, `authorization`, `set-cookie`).
    *
    * @param array<string,string|array<int,string>> $trailers
    *
    * @return array<string,string|array<int,string>>
    */
   private static function sanitize (#[SensitiveParameter] array $trailers): array
   {
      try {
         ResponseWriter::validate($trailers);

         return $trailers;
      }
      catch (InvalidArgumentException) {
         return self::INVALID_TRAILERS;
      }
   }

   /**
    * Merge any trailing metadata set on `$Context->Trailers` with `$Status->Trailers`
    * (with `$Status->Trailers` overriding colliding keys and preserving
    * reserved status trailers such as `grpc-status-details-bin`).
    */
   private function merge (Status $Status, null|Context $Context): Status
   {
      if ($Context === null || $Context->Trailers->empty) {
         return $Status;
      }

      try {
         /** @var array<string,string|array<int,string>> $merged */
         $merged = [];
         foreach ($Context->Trailers->export() as $key => $value) {
            $name = (string) $key;
            if ($name === 'grpc-status' || $name === 'grpc-message') {
               continue;
            }
            $merged[$name] = $value;
         }
         foreach ($Status->Trailers->export() as $key => $value) {
            $name = (string) $key;
            if ($name === 'grpc-status' || $name === 'grpc-message') {
               continue;
            }
            $merged[$name] = $value;
         }

         $Combined = Metadata::import($merged, reserved: true);
      }
      catch (InvalidArgumentException) {
         return $Status;
      }

      // :
      return new Status($Status->Code, $Status->detail, $Combined, $Status->getPrevious());
   }

   /**
    * Translate a `Protobuf\Failure` into a canonical gRPC `Status` without
    * leaking internal schema details.
    */
   private static function map (ProtobufFailure $Failure): Status
   {
      // :
      return match ($Failure->Kind) {
         ProtobufKinds::SizeExceeded,
         ProtobufKinds::DepthExceeded,
         ProtobufKinds::ElementsExceeded => new Status(
            Codes::ResourceExhausted,
            'gRPC message exceeds configured limit.',
            Previous: $Failure,
         ),
         default => new Status(
            Codes::Internal,
            'Failed to process gRPC message.',
            Previous: $Failure,
         ),
      };
   }

   /**
    * Test whether the client advertised `grpc-accept-encoding: gzip` and
    * `ext-zlib` `gzencode()` is available.
    *
    * @param array<int|string,mixed> $headers
    */
   private static function accept (#[SensitiveParameter] array $headers): bool
   {
      if (self::$probed === false) {
         self::probe();
      }
      if (self::$canGzencode === false || isSet($headers['grpc-accept-encoding']) === false) {
         return false;
      }

      $raw = $headers['grpc-accept-encoding'];
      $values = is_array($raw) ? $raw : [$raw];

      // @@
      foreach ($values as $value) {
         if (is_string($value) === false) {
            continue;
         }
         foreach (explode(',', $value) as $token) {
            if (strtolower(trim($token, " \t")) === Wire::ENCODING_GZIP) {
               return true;
            }
         }
      }

      // :
      return false;
   }

   /**
    * Forward unexpected handler throwables to `Throwables::notify()` with
    * sanitized request context without letting reporter faults leak on the wire.
    */
   private static function report (Throwable $Throwable, Request $Request): void
   {
      $URI = $Request->URI;
      $query = strpos($URI, '?');

      try {
         Throwables::notify($Throwable, [
            'interface' => 'WPI',
            'method' => $Request->method,
            'URI' => $query === false ? $URI : substr($URI, 0, $query),
            'peer' => $Request->peer,
         ]);
      }
      catch (Throwable) {
         // ! Never let an operator reporter exception replace or leak into the gRPC status
      }
   }

   /**
    * Probe optional `ext-zlib` capabilities once per worker process.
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
