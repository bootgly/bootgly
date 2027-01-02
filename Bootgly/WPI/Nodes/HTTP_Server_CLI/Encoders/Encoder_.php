<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;


use function count;
use function defined;
use function explode;
use function function_exists;
use function implode;
use function is_array;
use function ltrim;
use function preg_match;
use function spl_object_id;
use function stripos;
use function strlen;
use function strncmp;
use function strpos;
use function strtolower;
use function substr;
use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use Throwable;
use WeakMap;

use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Challenge;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Check;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Exposition;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry\Admissions;


class Encoder_ extends Encoders
{
   // * Metadata
   // # Replay handoff — per-request, reset by encode(); written by the
   //   admission core so the worker-lifetime closure captures nothing.
   private static null|string $wire = null;
   private static null|Response $Admitted = null;
   // # Admission snapshot of the response a replay would serve. Global
   //   middleware may still mutate that same object AFTER calling $Next —
   //   adding a per-request security header or nonce — and the stored wire
   //   knows nothing about it. Comparing these at the end tells replay from
   //   post-processing so the mutation is never silently dropped.
   private static string $admittedBody = '';
   /** @var array<string,string> */
   private static array $admittedFields = [];
   /** @var array<string,string> */
   private static array $admittedPrepared = [];
   /** @var array<int,string> */
   private static array $admittedQueued = [];
   /** @var array<string,true> */
   private static array $admittedMasked = [];
   private static string $admittedType = '';
   /** @var array<string,string|true> */
   private static array $admittedPreset = [];
   private static int $admittedCode = 200;
   private static string $admittedHints = '';
   private static bool $admittedStream = false;
   private static bool $admittedChunked = false;
   private static bool $admittedEncoded = false;
   /** @var array<string,string|array<int,string>> */
   private static array $admittedTrailers = [];
   // # Whether this request's replay already restored the cached representation
   //   into the response (see adopt()).
   private static bool $adopted = false;
   // # Snapshot of the response as the HANDLER left it, taken before global
   //   middleware can post-process it. Only taken for responses that opted into
   //   the route cache, so ordinary traffic pays one property read.
   /** @var array<int,mixed> */
   private static array $handled = [];
   // # Whether lifecycle code changed the response before/after $Next or in
   //   the synchronous Handled event.
   private static bool $mutated = false;
   // # Whether the same Emitter instance used by this request has a Handled
   //   listener. A hit must be materialized before that listener observes it.
   private static bool $observed = false;
   // # Immutable admission policy for this request. Raw cached wire cannot
   //   preserve generic middleware/event ownership, so either lifecycle makes
   //   both replay and storage fail closed.
   private static bool $mediated = false;
   // # Whether the worker cache was invalidated for the current mediated
   //   configuration. Kept across requests so a stable stack pays one flush.
   private static bool $guarded = false;
   // # Reference alias to `Connections::$pressured`, bound once per worker so
   //   the per-request hot path reads an inline static bool with zero calls.
   private static bool $pressured = false;
   // # Reference alias to `Decoder_::$Pool`, bound once per worker so answered
   //   HTTP/1.1 connections return their `Request` to the 1-slot pool inline.
   //   Typed `mixed` to avoid typed `IS_REFERENCE` property-type verification
   //   on every miss-path checkout/return under JIT.
   /** @var null|Request */
   private static mixed $Pool = null;
   // # Reference alias to `Decoder_::$Tainted`, bound once per worker so any
   //   HTTP/1.1 `Request` that took a deferred exit or started a `defer()`
   //   Fiber is permanently non-poolable (R3-SEC-1).
   /** @var null|WeakMap<Request, true> */
   private static mixed $Tainted = null;
   // # Straight-line Request scrubbers bound once to `Request::class`: clear
   //   session, attributes, base, and peer/head state before parking into `$Pool`
   //   (`$Scrub` pairs with the adjacent `$Request->shed()` when `Template === null`;
   //   `$ScrubAll` includes `$Request->shed()` when `Template !== null`).
   /** @var null|Closure(Request): bool */
   private static null|Closure $Scrub = null;
   /** @var null|Closure(Request): bool */
   private static null|Closure $ScrubAll = null;
   /** @var null|Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool */
   private static null|Closure $DrainHead = null;
   /**
    * Zero-capture deferred-exit fast scrubber bound to `Request::class`:
    * when no object-holding slots, custom Header/Body, or streaming readers
    * exist, scrubs payload + sheds head in one JIT-compiled call without
    * allocating `$preScrub` or running `$DrainHead`. Returns `0` (clean &
    * already tainted), `1` (clean & needs `Decoder_::$Tainted` mark), or `2`
    * (fall back to the full convergent `$DrainHead` path).
    *
    * @var null|Closure(Request): int
    */
   private static null|Closure $FastDeferred = null;
   /** @var null|Closure(Request): bool */
   private static null|Closure $SweepPayload = null;
   // # Cached RequestEvents enum object IDs and worker-lifetime admission-core
   //   closure — bound once in `bind()` to eliminate per-call `ZEND_BIND_STATIC`.
   private static int $receivedEvent = 0;
   private static int $handledEvent = 0;
   /** @var null|Closure(object, object): mixed */
   private static null|Closure $Core = null;
   // # Reference alias to `Response::$deferrals`, bound once per worker so any
   //   exchange that ever started a `defer()` Fiber never parks `$Request` into
   //   `Decoder_::$Pool` (R2-SEC-1 / R2-SEC-2). Typed `mixed` to avoid typed
   //   `IS_REFERENCE` verification on `Response::$deferrals++`.
   /** @var int */
   private static mixed $deferrals = 0;
   // # Reference aliases to monotonic registry allocation flags so empty-registry
   //   HTTP/1.1 requests skip `Encoders::detach()` with zero cross-class calls.
   private static bool $exchangeSnapshots = false;
   private static bool $cancellationOwners = false;
   private static bool $ownershipScopes = false;
   // # Reference alias to `Header::$objects` so `Template === null` sync exits
   //   skip `Header::clear()` / dirtiness checks while only string-only parser
   //   fields exist.
   private static bool $headerObjects = false;
   private static bool $bound = false;
   // # Whether kernel `SO_MEMINFO` + `SO_LINGER` inspection is available on this
   //   host (Linux + `ext-sockets`). When absent, adaptive `Connection: close`
   //   falls back to `ADAPTIVE_CLOSE_MAX_BYTES` to keep `H-HSC-32` orphan-free.
   private static bool $meminfo = false;
   private const int ADAPTIVE_CLOSE_MAX_BYTES = 3_072;
   // # Response fields the encoder owns or regenerates per response. When a
   //   mutated replay restores the cached representation, these must come from
   //   THIS response, never from the stored head.
   public const array OWNED = [
      'connection' => true,
      'content-length' => true,
      'date' => true,
      'keep-alive' => true,
      'server' => true,
      'transfer-encoding' => true,
   ];

   /**
    * Capture every response surface that affects serialization.
    *
    * Snapshots delimit Received, global middleware, handler and Handled-event
    * ownership.
    * An inequality at one of those boundaries means the representation carries
    * request-lifecycle output and cannot be stored as shared wire.
    *
    * @return array<int,mixed>
    */
   public static function capture (Response $Response): array
   {
      $Header = $Response->Header;

      return [
         $Response->code,
         $Response->Body->raw,
         $Header->fields,
         $Header->prepared,
         $Header->queued,
         $Header->masked,
         $Header->type,
         $Response->hints,
         $Response->stream,
         $Response->chunked,
         $Response->encoded,
         $Response->trailers,
         // ! `preset` is worker-persistent config, normally written once at
         //   boot — but it serializes into every response, so a middleware that
         //   writes one after $Next changes THIS response too. Omitting it let a
         //   genuine hit return the stored preset to a later request.
         $Header->preset,
      ];
   }

   /**
    * Restore a stored representation into the response a replay short-circuits.
    *
    * A replay skips the handler, so the response object carries no content of
    * its own. Global middleware returning from `$Next` would therefore read an
    * EMPTY body and append to nothing, and its mutation would either be dropped
    * by the raw-wire replay or serialized as a content-less response. Putting
    * the cached status-line-less head fields and body back first makes that code
    * compose with real content, exactly as it would after a live handler.
    *
    * Fields this response already carries always win; framing fields stay the
    * encoder's own. Public because `Encoder_Testing` runs the same contract.
    */
   public static function adopt (Response $Response, string $wire): void
   {
      // ! A cache entry may begin with one or more informational responses
      //   emitted by Response::hint(). Only the following final response owns
      //   the mutable Header/Body representation. Splitting at the first empty
      //   line promotes a 103 Link into the final head and embeds the complete
      //   cached 200 wire in a new outer response (audit M4).
      $offset = 0;
      while (true) {
         $separator = strpos($wire, "\r\n\r\n", $offset);
         if ($separator === false) {
            return;
         }

         $statusEnd = strpos($wire, "\r\n", $offset);
         if ($statusEnd === false || $statusEnd > $separator) {
            return;
         }

         $status = substr($wire, $offset, $statusEnd - $offset);
         if (
            preg_match(
               '/\AHTTP\/1\.1 ([0-9]{3})(?: [^\r\n]*)?\z/D',
               $status,
               $matches
            ) !== 1
         ) {
            return;
         }

         $code = (int) $matches[1];
         if ($code < 100 || $code >= 200) {
            break;
         }

         // ! 101 is a terminal protocol switch, never an interim block before
         //   an HTTP final response. Route-cache adoption cannot represent it.
         if ($code === 101) {
            return;
         }

         $offset = $separator + 4;
      }

      // ? stash() admits only final 200 responses. A different code means the
      //   cache wire is malformed or came from an incompatible producer.
      if ($code !== 200) {
         return;
      }

      $Header = $Response->Header;
      $head = explode("\r\n", substr($wire, $offset, $separator - $offset));
      unset($head[0]); // @ status line — this response owns its own
      $fields = [];
      $contentLength = null;

      // ! Validate the complete final representation before mutating Response.
      //   Route-cache wire is a buffered GET 200 and therefore owns exactly one
      //   canonical Content-Length. A truncated/concatenated or incompatible
      //   entry fails closed without partially importing its fields.
      foreach ($head as $line) {
         $colon = strpos($line, ':');
         if ($colon === false) {
            return;
         }

         $name = substr($line, 0, $colon);
         $value = ltrim(substr($line, $colon + 1), " \t");
         if (
            preg_match("/\A[!#\$%&'*+.^_`|~0-9A-Za-z-]+\z/D", $name) !== 1
            || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1
         ) {
            return;
         }

         $lower = strtolower($name);
         if ($lower === 'transfer-encoding' || $lower === 'set-cookie') {
            return;
         }
         if ($lower === 'content-length') {
            if (
               $contentLength !== null
               || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) !== 1
            ) {
               return;
            }

            $contentLength = $value;
         }

         $fields[] = [$name, $value];
      }

      $body = substr($wire, $separator + 4);
      if (
         $contentLength === null
         || $contentLength !== (string) strlen($body)
      ) {
         return;
      }

      // @@
      foreach ($fields as [$name, $value]) {
         // ? Framing and per-response fields belong to THIS response
         if (isSet(self::OWNED[strtolower($name)])) {
            continue;
         }
         // ? Whatever this response already wrote owns the field
         if ($Header->get($name) !== '') {
            continue;
         }

         $Header->set($name, $value);
      }

      $Response(body: $body);

      self::$adopted = true;
   }

   /** Alias `Connections::$pressured` and probe kernel `SO_MEMINFO` once per worker. */
   private static function bind (): void
   {
      self::$bound = true;
      self::$meminfo = defined('SOL_SOCKET')
         && defined('SO_MEMINFO')
         && defined('SO_LINGER')
         && function_exists('socket_import_stream')
         && function_exists('socket_get_option')
         && function_exists('socket_set_option');
      $Ref = Closure::bind(
         static function & (): bool {
            return Connections::$pressured;
         },
         null,
         Connections::class
      );
      self::$pressured = &$Ref();
      $PoolRef = Closure::bind(
         static function & (): mixed {
            return Decoder_::$Pool;
         },
         null,
         Decoder_::class
      );
      self::$Pool = &$PoolRef();
      $TaintedRef = Closure::bind(
         static function & (): mixed {
            return Decoder_::$Tainted;
         },
         null,
         Decoder_::class
      );
      self::$Tainted = &$TaintedRef();
      $DeferralsRef = Closure::bind(
         static function & (): mixed {
            return Response::$deferrals;
         },
         null,
         Response::class
      );
      self::$deferrals = &$DeferralsRef();
      Exchange::watch(Request::class);
      Exchange::watch(Header::class);
      Exchange::watch(Body::class);
      Cancellation::watch(Request::class);
      Cancellation::watch(Header::class);
      Cancellation::watch(Body::class);
      Ownership::watch(Request::class);
      Ownership::watch(Header::class);
      Ownership::watch(Body::class);
      $ExchangeRef = Closure::bind(
         static function & (): bool {
            return Exchange::$tracked;
         },
         null,
         Exchange::class
      );
      self::$exchangeSnapshots = &$ExchangeRef();
      $CancellationRef = Closure::bind(
         static function & (): bool {
            return Cancellation::$tracked;
         },
         null,
         Cancellation::class
      );
      self::$cancellationOwners = &$CancellationRef();
      $OwnershipRef = Closure::bind(
         static function & (): bool {
            return Ownership::$tracked;
         },
         null,
         Ownership::class
      );
      self::$ownershipScopes = &$OwnershipRef();
      $HeaderObjectsRef = Closure::bind(
         static function & (): bool {
            return Header::$objects;
         },
         null,
         Header::class
      );
      self::$headerObjects = &$HeaderObjectsRef();
      $headerObjects = &self::$headerObjects;
      /** @var Closure(object): bool $HeaderDirty */
      $HeaderDirty = Closure::bind(
         static function (object $Header): bool {
            /** @var Header $Header */
            return $Header->fields !== []
               || isSet($Header->Cookies)
               || $Header->Bodies !== null
               || $Header->raw !== ''
               || $Header->built;
         },
         null,
         Header::class
      );
      /** @var Closure(Request): bool $RequestDirty */
      $RequestDirty = Closure::bind(
         static function (Request $Request) use ($HeaderDirty, &$headerObjects): bool {
            return $Request->attributes !== []
               || $Request->_fields !== []
               || $Request->identity !== null
               || $Request->claims !== []
               || $Request->tokenHeaders !== []
               || $Request->sessioned
               || $Request->Bodies !== null
               || $Request->Cancellation !== null
               || $Request->_files !== []
               || $Request->AuthCredentials !== null
               || $Request->Header->Bodies !== null
               || $Request->pinned
               || $Request->stream !== 0
               || $Request->base !== ''
               || ($Request->Body->streaming && $Request->Body->streamed)
               || $Request->Body->raw !== ''
               || $Request->Body->input !== null
               || (($headerObjects || $Request->Header::class !== Header::class) && $HeaderDirty($Request->Header));
         },
         null,
         Request::class
      );
      /** @var Closure(Request): bool $HeadDirty */
      $HeadDirty = Closure::bind(
         static function (Request $Request) use ($HeaderDirty, &$headerObjects): bool {
            return $Request->AuthCredentials !== null
               || $Request->identity !== null
               || $Request->claims !== []
               || $Request->tokenHeaders !== []
               || $Request->Header->Bodies !== null
               || (($headerObjects || $Request->Header::class !== Header::class) && $HeaderDirty($Request->Header));
         },
         null,
         Request::class
      );
      /** @var Closure(object): void $QuarantineHeader */
      $QuarantineHeader = Closure::bind(
         static function (object $Header): void {
            /** @var Header $Header */
            if (isSet($Header->Cookies)) {
               Throwables::quarantine($Header->Cookies);
               unset($Header->Cookies);
            }
            if ($Header->Bodies !== null) {
               Throwables::quarantine($Header->Bodies);
               $Header->Bodies = null;
            }
            if ($Header->fields !== []) {
               Throwables::quarantine($Header->fields);
               $Header->fields = [];
            }
            $Header->raw = '';
            $Header->length = 0;
            $Header->built = false;
         },
         null,
         Header::class
      );
      /** @var Closure(Request, null|Exchange, bool): void $QuarantineDrain */
      $QuarantineDrain = Closure::bind(
         static function (Request $Request, null|Exchange $PriorExchange, bool $includeHead) use ($HeadDirty, $QuarantineHeader, &$headerObjects): void {
            if ($Request->_fields !== []) {
               Throwables::quarantine($Request->_fields);
               $Request->_fields = [];
            }
            if ($Request->Exchange !== $PriorExchange && $Request->Exchange !== null) {
               Throwables::quarantine($Request->Exchange);
               $Request->Exchange = null;
            }
            if ($includeHead && $HeadDirty($Request)) {
               if ($Request->AuthCredentials !== null) {
                  Throwables::quarantine($Request->AuthCredentials);
                  $Request->AuthCredentials = null;
               }
               if ($Request->identity !== null) {
                  Throwables::quarantine($Request->identity);
                  $Request->identity = null;
               }
               if ($Request->claims !== []) {
                  Throwables::quarantine($Request->claims);
                  $Request->claims = [];
               }
               if ($Request->tokenHeaders !== []) {
                  Throwables::quarantine($Request->tokenHeaders);
                  $Request->tokenHeaders = [];
               }
               if ($headerObjects || $Request->Header->Bodies !== null || $Request->Header::class !== Header::class) {
                  $QuarantineHeader($Request->Header);
               }
            }
         },
         null,
         Request::class
      );
      self::$FastDeferred = Closure::bind(
         static function (Request $Request): int {
            if (
               Request::$reboundBound === false
               || Request::$headerObjects
               || $Request->_fields !== []
               || $Request->AuthCredentials !== null
               || $Request->identity !== null
               || $Request->claims !== []
               || $Request->tokenHeaders !== []
               || $Request->Header->Bodies !== null
               || $Request->Header::class !== Header::class
               || $Request->Body->streaming
               || $Request->Body::class !== Body::class
               || $Request->stream !== 0
               || $Request->pinned
            ) {
               return 2;
            }

            $Body = $Request->Body;
            if ($Body->raw !== '') {
               $Body->raw = '';
            }
            if ($Body->input !== null) {
               $Body->input = null;
            }
            if (Request::$ValidatedJson !== null) {
               unset(Request::$ValidatedJson[$Request]);
               if (count(Request::$ValidatedJson) === 0) {
                  Request::$ValidatedJson = null;
               }
            }

            $Request->Header->clear();
            $Request->URI = '';
            $Request->_URL = null;
            if ($Request->_URN !== null) {
               $Request->_URN = null;
            }
            if ($Request->_query !== null) {
               $Request->_query = null;
            }
            if ($Request->_queries !== null) {
               $Request->_queries = null;
            }
            if ($Request->exclusions !== []) {
               $Request->exclusions = [];
            }
            if ($Request->authUsername !== '') {
               $Request->authUsername = '';
            }
            if ($Request->authPassword !== '') {
               $Request->authPassword = '';
            }
            if ($Request->authParsed) {
               $Request->authParsed = false;
            }
            if ($Request->authToken !== '') {
               $Request->authToken = '';
            }
            if ($Request->authTokenParsed) {
               $Request->authTokenParsed = false;
            }

            if ($Request->tainted === false) {
               $Request->tainted = true;

               return 1;
            }

            return 0;
         },
         null,
         Request::class
      );
      self::$DrainHead = Closure::bind(
         /** @param null|array{0: null|Exchange, 1: array<string, mixed>, 2: string} $preScrub */
         static function (Request $Request, bool $unpinned = false, null|array $preScrub = null) use ($HeadDirty, $HeaderDirty, $QuarantineDrain, &$headerObjects): bool {
            $PriorExchange = $preScrub !== null ? $preScrub[0] : $Request->Exchange;
            $hadSession = $Request->sessioned;
            $priorAttributes = $preScrub !== null ? $preScrub[1] : $Request->attributes;
            $priorBase = $preScrub !== null ? $preScrub[2] : $Request->base;
            $PriorBodies = $Request->Bodies;
            $PriorCancellation = $Request->Cancellation;
            $priorFiles = $Request->_files;
            $dirty = false;
            $forgedPin = false;
            // ! SEC-R4-3: a `scrub()` destructor on an unpinned exit may have
            //   called `$Request->pin()`; clear it immediately so trailing
            //   `shed()` still executes and `$Packages->decoded` detaches.
            if ($unpinned && $Request->pinned) {
               $forgedPin = true;
               $dirty = true;
               $Request->pinned = false;
            }
            if ($Request->Body->streaming && $Request->Body->streamed) {
               $Request->Body->detach();
            }
            if (
               $Request->Body->raw !== ''
               || $Request->Body->input !== null
               || $Request->_fields !== []
               || $Request->stream !== 0
               || $Request->Exchange !== $PriorExchange
               || $Request->attributes !== $priorAttributes
               || $Request->base !== $priorBase
            ) {
               $dirty = true;
            }
            if ($Request->AuthCredentials !== null) {
               $dirty = true;
               $Request->AuthCredentials = null;
            }
            if ($Request->identity !== null) {
               $dirty = true;
               $Request->identity = null;
            }
            if ($Request->claims !== []) {
               $dirty = true;
               $Request->claims = [];
            }
            if ($Request->tokenHeaders !== []) {
               $dirty = true;
               $Request->tokenHeaders = [];
            }
            if ($Request->Header->Bodies !== null) {
               $dirty = true;
               $Request->Header->Bodies = null;
            }
            if ($headerObjects || $Request->Header::class !== Header::class) {
               $dirty = true;
               $Request->Header->clear();
            }
            // ! SEC-R3-5 / SEC-R4-3: if a head destructor called `$Request->pin()`,
            //   reset it so the literal trailing `if ($Request->pinned === false) { $Request->shed(); }`
            //   still runs and `$Packages->decoded` is cleared.
            // @phpstan-ignore booleanAnd.rightAlwaysFalse (head destructor may call $Request->pin())
            if ($unpinned && $Request->pinned) {
               $Request->pinned = false;
               $forgedPin = true;
               $dirty = true;
            }
            if ($dirty === false) {
               return false;
            }
            // ! SEC-R4-5 / SEC-R5-4: detect ANY head/Header re-arming, post-scrub
            //   payload mutation, forged pin/stream, or destructor mutation of
            //   pre-existing non-head slots (preserving clean pre-existing
            //   Session/attributes on tainted keep-alive connections like 1.152 E3/T4).
            $exchangeChanged = $Request->Exchange !== $PriorExchange;
            $tampered = $forgedPin
               || $exchangeChanged
               || $HeadDirty($Request)
               || ($Request->Body->streaming && $Request->Body->streamed)
               || $Request->Body->raw !== ''
               || $Request->Body->input !== null
               || $Request->_fields !== []
               || $Request->stream !== 0
               || $Request->sessioned !== $hadSession
               || $Request->attributes !== $priorAttributes
               || $Request->base !== $priorBase
               || $Request->Bodies !== $PriorBodies
               || $Request->Cancellation !== $PriorCancellation
               || $Request->_files !== $priorFiles;
            if ($tampered) {
               // ! SEC-R5-3: converge and quarantine >8-round 2-stage destructors
               //   before resetting `$pinned = false` as the final write.
               $rounds = 0;
               do {
                  $again = false;
                  if ($Request->_fields !== []) {
                     $Request->_fields = [];
                     $again = true;
                  }
                  if ($Request->Exchange !== $PriorExchange && $Request->Exchange !== null) {
                     Exchange::release($Request);
                     $again = true;
                  }
                  if ($HeadDirty($Request)) {
                     $Request->AuthCredentials = null;
                     $Request->identity = null;
                     $Request->claims = [];
                     $Request->tokenHeaders = [];
                     if ($Request->Header->Bodies !== null) {
                        $Request->Header->Bodies = null;
                     }
                     if (($headerObjects || $Request->Header::class !== Header::class) && $HeaderDirty($Request->Header)) {
                        $Request->Header->clear();
                     }
                     $again = true;
                  }
                  if ($Request->Body->streaming && $Request->Body->streamed) {
                     $Request->Body->detach();
                     $again = true;
                  }
                  if ($Request->Body->raw !== '') {
                     $Request->Body->raw = '';
                     $again = true;
                  }
                  if ($Request->Body->input !== null) {
                     $Request->Body->input = null;
                     $again = true;
                  }
               }
               while ($again && ++$rounds < 8);

               if ($again) {
                  $QuarantineDrain($Request, $PriorExchange, true);
               }
               if ($Request->Body->streaming) {
                  $Request->Body->detach();
               }
               $Request->Body->raw = '';
               $Request->Body->input = null;
               if ($unpinned) {
                  $Request->pinned = false;
               }

               return true;
            }

            return false;
         },
         null,
         Request::class
      );
      self::$SweepPayload = Closure::bind(
         static function (Request $Request) use ($QuarantineDrain): bool {
            if (
               ($Request->Body->streaming === false || $Request->Body->streamed === false)
               && $Request->Body->raw === ''
               && $Request->Body->input === null
               && $Request->_fields === []
            ) {
               return false;
            }
            $rounds = 0;
            do {
               $again = false;
               if ($Request->_fields !== []) {
                  $Request->_fields = [];
                  $again = true;
               }
               if ($Request->Body->streaming && $Request->Body->streamed) {
                  $Request->Body->detach();
                  $again = true;
               }
               if ($Request->Body->raw !== '') {
                  $Request->Body->raw = '';
                  $again = true;
               }
               if ($Request->Body->input !== null) {
                  $Request->Body->input = null;
                  $again = true;
               }
            }
            while ($again && ++$rounds < 8);
            if ($again) {
               $QuarantineDrain($Request, null, false);
            }
            if ($Request->Body->streaming) {
               $Request->Body->detach();
            }
            $Request->Body->raw = '';
            $Request->Body->input = null;
            if ($Request->Exchange !== null) {
               Exchange::release($Request);
            }

            return true;
         },
         null,
         Request::class
      );
      self::$Scrub = Closure::bind(
         static function (Request $Request) use ($RequestDirty, &$headerObjects): bool {
            $dirty = false;
            if ($Request->sessioned) {
               $dirty = true;
               $Request->sessioned = false;
               $Request->Session = null;
            }
            if ($Request->_fields !== []) {
               $dirty = true;
               $Request->_fields = [];
            }
            if ($Request->_files !== []) {
               $dirty = true;
               $Request->_files = [];
            }
            $Request->hasFiles = false;
            if ($Request->Bodies !== null) {
               $dirty = true;
               $Request->Bodies = null;
            }
            if ($Request->Cancellation !== null) {
               $dirty = true;
               $Request->Cancellation = null;
            }
            if ($Request->attributes !== []) {
               $dirty = true;
               $Request->attributes = [];
            }
            if ($Request->Body->streaming && $Request->Body->streamed) {
               $dirty = true;
               $Request->Body->detach();
            }
            if ($Request->Body->raw !== '') {
               $dirty = true;
               $Request->Body->raw = '';
            }
            if ($Request->Body->input !== null) {
               $dirty = true;
               $Request->Body->input = null;
            }
            if ($Request->AuthCredentials !== null) {
               $dirty = true;
               $Request->AuthCredentials = null;
            }
            if ($Request->identity !== null) {
               $dirty = true;
               $Request->identity = null;
            }
            if ($Request->claims !== []) {
               $dirty = true;
               $Request->claims = [];
            }
            if ($Request->tokenHeaders !== []) {
               $dirty = true;
               $Request->tokenHeaders = [];
            }
            if ($Request->Header->Bodies !== null) {
               $dirty = true;
               $Request->Header->Bodies = null;
            }
            if ($headerObjects || $Request->Header::class !== Header::class) {
               $dirty = true;
               $Request->Header->clear();
            }
            $Request->base = '';
            $Request->address = '';
            $Request->peer = '';
            $Request->port = 0;
            $Request->listener = 0;
            $Request->scheme = '';
            $Request->method = '';
            $Request->protocol = '';
            $Request->closeConnection = false;
            if ($Request->Exchange !== null) {
               Exchange::release($Request);

               return false;
            }
            if ($dirty && $RequestDirty($Request)) {
               return false;
            }
            if ($Request->pinned || $Request->stream !== 0) {
               return false;
            }

            return true;
         },
         null,
         Request::class
      );
      self::$ScrubAll = Closure::bind(
         static function (Request $Request) use ($HeaderDirty, $RequestDirty, &$headerObjects): bool {
            $hadObjects = false;
            if ($Request->sessioned) {
               $hadObjects = true;
               $Request->sessioned = false;
               $Request->Session = null;
            }
            if ($Request->_fields !== []) {
               $hadObjects = true;
               $Request->_fields = [];
            }
            if ($Request->_files !== []) {
               $hadObjects = true;
               $Request->_files = [];
            }
            $Request->hasFiles = false;
            if ($Request->Bodies !== null) {
               $hadObjects = true;
               $Request->Bodies = null;
            }
            if ($Request->Cancellation !== null) {
               $hadObjects = true;
               $Request->Cancellation = null;
            }
            if ($Request->attributes !== []) {
               $hadObjects = true;
               $Request->attributes = [];
            }
            if ($Request->Body->streaming) {
               $Request->Body->detach();
            }
            $Request->Body->raw = '';
            $Request->Body->input = null;
            if (
               $Request->AuthCredentials !== null
               || $Request->identity !== null
               || $Request->claims !== []
               || $Request->tokenHeaders !== []
               || $Request->Header->Bodies !== null
            ) {
               $hadObjects = true;
            }
            $Request->shed();
            $Request->base = '';
            $Request->address = '';
            $Request->peer = '';
            $Request->port = 0;
            $Request->listener = 0;
            $Request->scheme = '';
            $Request->method = '';
            $Request->protocol = '';
            $Request->closeConnection = false;
            if ($Request->Exchange !== null) {
               Exchange::release($Request);

               return false;
            }
            // @phpstan-ignore booleanOr.rightAlwaysFalse (destructors during shed() may flip Header::$objects via live reference)
            if ($hadObjects || $headerObjects || $Request->Header::class !== Header::class) {
               if (
                  $RequestDirty($Request)
                  || $Request->authToken !== ''
                  || $Request->authUsername !== ''
                  || $Request->authPassword !== ''
                  || $HeaderDirty($Request->Header)
               ) {
                  return false;
               }
            }
            else if ($Request->attributes !== []) {
               return false;
            }
            if ($Request->pinned || $Request->stream !== 0) {
               return false;
            }

            return true;
         },
         null,
         Request::class
      );
      self::$receivedEvent = spl_object_id(RequestEvents::Received);
      self::$handledEvent = spl_object_id(RequestEvents::Handled);
      /** @var Closure(ResponseHeader): array{0:array<string,string>,1:array<string,string>,2:array<int,string>,3:array<string,true>,4:string,5:array<string,string|true>} $SnapshotHeader */
      $SnapshotHeader = Closure::bind(
         static function (ResponseHeader $Header): array {
            return [
               $Header->fields,
               $Header->prepared,
               $Header->queued,
               $Header->masked,
               $Header->type,
               $Header->preset,
            ];
         },
         null,
         ResponseHeader::class
      );
      /** @var Closure(ResponseHeader): bool $HeaderPristine */
      $HeaderPristine = Closure::bind(
         static function (ResponseHeader $Header): bool {
            return $Header->fields === []
               && $Header->queued === []
               && $Header->prepared === []
               && $Header->masked === []
               && $Header->type === 'text/html; charset=UTF-8';
         },
         null,
         ResponseHeader::class
      );
      self::$Core = static function (object $Request, object $Res) use ($SnapshotHeader, $HeaderPristine): mixed {
         // ?: Cache replay is inside the global admission pipeline.
         //   Route/group middleware routes never create entries, so
         //   every security middleware decides before this lookup.
         /** @var Request $Request */
         /** @var Response $Res */
         // ! A middleware may pass a replacement Response into
         //   $Next. Guard that exact object before the handler can
         //   clone/defer it, not only the pipeline's original object.
         if (self::$mediated) {
            $Res->guard();
         }

         $wire = self::$mediated || Cache::$entries === []
            ? null
            : self::replay($Request);
         if ($wire !== null) {
            self::$wire = $wire;
            self::$Admitted = $Res;

            $Header = $Res->Header;
            self::$admittedBody = $Res->Body->raw;
            self::$admittedFields = $Header->fields;
            self::$admittedPrepared = $Header->prepared;
            self::$admittedQueued = $Header->queued;
            self::$admittedMasked = $Header->masked;
            self::$admittedType = $Header->type;
            self::$admittedPreset = $Header->preset;
            self::$admittedCode = $Res->code;
            self::$admittedHints = $Res->hints;
            self::$admittedStream = $Res->stream;
            self::$admittedChunked = $Res->chunked;
            self::$admittedEncoded = $Res->encoded;
            self::$admittedTrailers = $Res->trailers;
            return $Res;
         }

         $Router = Server::$Router;

         // @ Warm-router fast path, still inside global middleware.
         if ($Router->cached) {
            $Result = $Router->resolve();
            if ($Result instanceof Response) {
               if ($Result->cache !== 0) {
                  self::$handled = self::capture($Result);
               }

               return $Result;
            }
         }
         // ! Cold Router: the handler is about to register the routes
         //   again. A run that answered by itself or threw never
         //   warmed it — put back what it held before the first one.
         else {
            $Router->rewind();
         }

         // ! Snapshot Response state before calling the handler whenever
         //   mediated (global middleware / Received ran) so pre-handler
         //   mutations (e.g. RequestId) never mask an unmatched 404, even on a
         //   hybrid handler whose earlier request answered directly. Direct
         //   bound Header reads avoid magic __get() frames; unmediated and
         //   warm-hit requests skip this completely.
         $beforeTouches = $Res->touches;
         $beforeSource = $Res->source;
         $beforeHeader = null;
         $beforeCode = 200;
         $beforeBody = '';
         $beforeDeferred = false;
         $beforeStream = false;
         $beforeChunked = false;
         $beforeEncoded = false;
         $beforeTrailers = [];
         $beforeCacheable = true;
         $beforeProtocol = null;
         $beforeHints = '';
         if (self::$mediated) {
            $beforeCode = $Res->code;
            $beforeBody = $Res->Body->raw;
            $beforeDeferred = $Res->deferred;
            $beforeStream = $Res->stream;
            $beforeChunked = $Res->chunked;
            $beforeEncoded = $Res->encoded;
            $beforeTrailers = $Res->trailers;
            $beforeCacheable = $Res->cacheable;
            $beforeProtocol = $Res->Protocol;
            $beforeHints = $Res->hints;
            $beforeHeader = $SnapshotHeader($Res->Header);
         }

         $Result = (SAPI::$Handler)($Request, $Res, $Router);

         // ?: Handler returned a Response directly — short-circuit
         if ($Result instanceof Response) {
            if ($Result->cache !== 0) {
               self::$handled = self::capture($Result);
            }

            return $Result;
         }

         // @ Resolve through the cache (handler may have yielded a Generator
         //   of routes, or registered routes via direct $Router->route() calls)
         $Routes = $Result instanceof Generator ? $Result : null;
         $matched = false;
         foreach ($Router->routing($Routes) as $Responses) {
            if ($Responses instanceof Response) {
               $Res = $Responses;
               $matched = true;
            }
         }

         // ?: Routing ran, no route matched, and the handler left $Response
         //   untouched (not sent, not explicitly touched, no rendered source,
         //   still empty 200): answer 404 through root-scope intercept() middlewares.
         if (
            $matched === false
            && $Res->sent === false
            && $Res->touches === $beforeTouches
            && $Res->source === $beforeSource
            && $Res->code === 200
            && $Res->Body->raw === ''
         ) {
            $untouched = $beforeHeader !== null
               ? (
                  $beforeCode === 200
                  && $beforeBody === ''
                  && $Res->deferred === $beforeDeferred
                  && $Res->stream === $beforeStream
                  && $Res->chunked === $beforeChunked
                  && $Res->encoded === $beforeEncoded
                  && $Res->trailers === $beforeTrailers
                  && $Res->cacheable === $beforeCacheable
                  && $Res->Protocol === $beforeProtocol
                  && $Res->hints === $beforeHints
                  && $SnapshotHeader($Res->Header) === $beforeHeader
               )
               : (
                  $Res->deferred === false
                  && $Res->stream === false
                  && $Res->chunked === false
                  && $Res->encoded === false
                  && $Res->trailers === []
                  && $Res->cacheable
                  && $Res->Protocol === null
                  && $Res->hints === ''
                  && $HeaderPristine($Res->Header)
               );
            if ($untouched) {
               $Res = $Router->miss($Request, $Res);
            }
         }

         if ($Res->cache !== 0) {
            self::$handled = self::capture($Res);
         }

         return $Res;
      };
   }

   /**
    * Fetch cacheable HTTP/1.1 wire after admission middleware has run.
    */
   private static function replay (Request $Request): null|string
   {
      if (
         Cache::$entries === []
         || isSet(Cache::$URIs[$Request->URI]) === false
         || $Request->closeConnection
         || self::$pressured
         || $Request->protocol !== 'HTTP/1.1'
         || $Request->URI === (Server::$healths === []
            ? Server::$health
            : (Server::$healths[$Request->listener] ?? null))
         || (Server::$metrics !== null && Exposition::match($Request->URI))
         || strncmp($Request->URI, Challenge::PREFIX, 28) === 0
      ) {
         // ? The URI pre-gate keeps every never-cached route (the common
         //   case) at one set-membership test — the header reads and the
         //   key composition below only run for URIs that have stored.
         return null;
      }

      // ! Request header fields are lowercase-normalized by the decoder.
      $fields = $Request->headers;
      // ? An upgrade request is answered by its route (a protocol switch),
      //   never by stored wire
      if (isSet($fields['cookie']) || isSet($fields['authorization']) || isSet($fields['upgrade'])) {
         return null;
      }

      // ? A client asking for `no-cache` is asking for the handler, not a
      //   replay (audit 2026-07-27 M5). Only that exact directive counts, so a
      //   `max-age`/`no-store` request still replays as before.
      $control = $fields['cache-control'] ?? null;
      if ($control !== null) {
         $directives = is_array($control) ? implode(',', $control) : $control;

         if (stripos($directives, 'no-cache') !== false) {
            return null;
         }
      }

      return Cache::fetch(Cache::compose($Request, Language::$roots !== []));
   }

   /**
    * @param int<0, max>|null $length
    * @param-out int<0, max>|null $length
    */
   public static function encode (Packages $Packages, null|int &$length): string
   {
      /** @var TCPPackages $Packages */
      if (self::$bound === false) {
         self::bind();
      }
      $deferrals = self::$deferrals;
      // @ Get callbacks
      $Request  = Server::$Request;
      $stream = $Request->stream;
      $isHTTP1 = $stream === 0;
      $Response = &Server::$Response;
      // ! Identity of the response handed to the onion, held by value. A
      //   handler-returned replacement is assigned through the alias above and
      //   therefore replaces the static too, so `Server::$Response` can no
      //   longer answer "did the escape happen on the injected response?".
      $Injected = $Response;

      // ?: Do not route / run middleware while request body is incomplete.
      //   The decoder has already installed a per-connection body decoder;
      //   executing user code here would duplicate side effects when the
      //   body later completes. Keep this before Response::reset() so the
      //   incomplete-read path does the least possible work.
      if ($Request->Body->waiting) {
         return '';
      }

      // ? A JSON body that could not be decoded within the bodies share of the
      //   worker budget is refused before any handler decodes it
      //   (`Request::check()`); a body-less request pays one compare, and an
      //   HTTP/2 stream was checked when it was dispatched
      if ($Request->Body->length > 0 && $Request->stream === 0 && $Request->check() === false) {
         // ! Drop the refused body and head now: owed bytes may keep the
         //   connection open while they drain
         $Request->scrub();
         $Request->shed();
         $Packages->reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
         return '';
      }

      // @ Worker recycling: every dispatched request is one dispatch (a
      //   refused one above is not) — one static read while recycling is off
      if (Server::$counting) {
         Server::count();
      }
      // @ A draining worker — a reload, a recycle — hands each HTTP/1
      //   connection back after this request — the one that triggered the
      //   recycle included — so its keep-alive clients reconnect to a serving
      //   worker, and one that never stops asking cannot hold the drain. Set
      //   on the Request itself: the deferred, streamed, error and replay
      //   paths all read it (`Connection: close`). An HTTP/2 stream never
      //   carries it: connection-specific fields are forbidden there, and the
      //   GOAWAY of the drain hands that connection back instead.
      if (Server::$draining && $isHTTP1) {
         $Request->closeConnection = true;
      }

      // @ Locale — negotiated BEFORE the route-cache fetch so cached wire
      //   bytes vary by language; the unconditional assign doubles as the
      //   per-request reset (nothing leaks forward); the guards keep the
      //   cost at one static read when no catalogs are registered
      if (Language::$roots !== []) {
         // ! A hook read passed straight to a call crashes PHP 8.5's tracing JIT
         $languages = isSet($Request->headers['accept-language'])
            ? $Request->languages
            : null;
         Language::$locale = $languages !== null
            ? Language::negotiate($languages, $Request->exclusions)
            : Language::$source;
      }

      // @ Public event — request fully decoded (no Emission when unobserved)
      // ! Direct `demands` read instead of check(): the call frame +
      //   Event&UnitEnum intersection-type check cost ~9% of worker CPU
      //   at 600k req/s. Enum-case object ids are bound once in bind().
      //   `demands`, not `Listeners`: a passive listener (Telemetry's
      //   compatibility pair) must not switch on the public lifecycle below.
      $Emitter = Emitter::$Instance;
      $receiving = isSet($Emitter->demands[self::$receivedEvent]);

      // ? A deferred capture owns its own Request alias. Detach the reusable
      //   connection Request before deciding whether this new message needs a
      //   lifecycle; the still-running capture remains independently owned.
      if ($Response->deferred || $Response->cacheable === false) {
         Exchange::release($Request);
      }

      // ! Core telemetry opens a lifecycle only when an observer is actually
      //   registered (its own gate, never a `Received` listener). A public
      //   Received listener also needs one because it can retain the
      //   pre-reset Response. Plain synchronous requests allocate neither
      //   Exchange nor lifecycle WeakMaps.
      // ! A core observer runs no user code before reset(): its Exchange
      //   travels on the Request alias alone, unbound from the Response, and
      //   a clone/defer/SSE promotes the Response from that alias on escape.
      $Exchange = null;
      if ($receiving === false) {
         if (Admissions::$admitting) {
            $Exchange = Admissions::open($Emitter, $Request);
         }
      }
      else {
         $Exchange = Admissions::open($Emitter, $Request);
         // ? The admission flag is process-wide; only a public listener of
         //   THIS emitter makes a lifecycle without a core observer.
         if ($Exchange === null) {
            $Exchange = new Exchange;
            Exchange::admit($Request, $Exchange);
         }

         Exchange::bind($Response, $Packages, $Request, $Exchange);
         try {
            $Response->guard();
         }
         finally {
            // An overriding guard may fail before consuming the one-shot
            // context; never retain its transport/request in static state.
            Exchange::capture($Response);
         }

         // ! Received runs before reset(), and listeners can reach the
         //   worker-persistent Response singleton. Guard that pre-reset object
         //   and invalidate older wire before user code can clone/stash it or
         //   change a persistent Header preset from current-request input.
         if (self::$guarded === false) {
            Cache::flush();
            self::$guarded = true;
         }

         $wasDeferred = $Response->deferred;
         try {
            $Emitter->emit(RequestEvents::Received, $Request);
         }
         catch (Throwable $Throwable) {
            // ? A pre-routing listener refused the request: answer it and close,
            //   never let its Throwable reach the reactor — the worker would
            //   die with every connection it serves. A budget refusal is
            //   answered unavailable and reported nowhere.
            $refused = $Throwable instanceof Refusal;
            $escaped = ($wasDeferred === false && $Response->deferred) // @phpstan-ignore booleanAnd.rightAlwaysFalse (Received listener may defer or set $Response->deferred)
               || $Exchange->finished
               || $Exchange->Lease !== null;
            // ! Received runs before Response::reset() and before the main
            //   routing catcher. A listener failure must still close the
            //   admitted observational token exactly once — with the status
            //   the wire gets, which an observer registered later still reads.
            $Exchange->finish($refused ? 503 : 500);
            if ($refused === false) {
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Received',
                  'method' => $Request->method,
                  'URI' => explode('?', $Request->URI, 2)[0],
                  'peer' => $Request->peer,
               ]);
            }
            Throwables::drop($Throwable);
            // ! The refused request's uploads, body and head go with it — its
            //   budget charge is already released
            if ($Request->hasFiles) {
               $Request->clean();
            }
            $wasPinned = $Request->pinned;
            $Request->scrub();
            $Request->shed();
            // ?: An HTTP/2 stream: refuse that stream alone — the connection and
            //   its other streams live. Its HEADERS leave now, with the pending
            //   control frames: they are not flow-controlled
            $H2 = $Packages->decoded;
            if ($isHTTP1 === false && $H2 instanceof Decoder_HTTP2) {
               $H2->deny($stream, $refused ? 503 : 500);
               if (
                  $Packages->rejected
                  || $Packages->Connection->status > Connections::STATUS_ESTABLISHED
                  || $Packages->lingering > 0
               ) {
                  $length = 0;

                  return '';
               }
               $raw = $H2->outbox;
               $H2->outbox = '';
               $length = strlen($raw);

               return $raw;
            }
            if ($Packages->decoded === $Request && $isHTTP1) {
               if ($escaped || self::$deferrals !== $deferrals) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
                  if (
                     $wasPinned === false
                     || $Request->pinned === false
                     || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                  ) {
                     $Packages->decoded = null;
                  }
               }
               else if ($wasPinned === false) {
                  $Packages->decoded = null;
                  if (
                     $Request->pinned === false
                     && self::$Pool === null
                     && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
                  ) {
                     /** @var Closure(Request): bool $ScrubAll */
                     $ScrubAll = self::$ScrubAll;
                     if (
                        $ScrubAll($Request)
                        && (
                           (
                              self::$exchangeSnapshots === false
                              && self::$cancellationOwners === false
                              && self::$ownershipScopes === false
                           )
                           || self::detach($Request)
                        )
                     ) {
                        self::$Pool = $Request;
                     }
                  }
               }
               else if (
                  self::$ownershipScopes
                  && Ownership::inspect($Request, $Request->Header, $Request->Body)
               ) {
                  $Packages->decoded = null;
               }
            }
            $Packages->reject($refused
               ? "HTTP/1.1 503 Service Unavailable\r\n\r\n"
               : "HTTP/1.1 500 Internal Server Error\r\n\r\n");

            return '';
         }
      }

      // @ Reset Response state and bind per-request context.
      try {
         $Response->reset($Packages, $Request);
      }
      catch (Throwable $Throwable) {
         if (self::$deferrals !== $deferrals && $isHTTP1) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($isHTTP1 === false && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$stream] ?? null;
         }
         $Exchange?->finish(null);
         throw $Throwable;
      }
      // ? Every path that writes replay/capture state leaves a reset root set;
      //   the catch below restores the same invariant on exceptions.
      if (
         self::$wire !== null
         || self::$handled !== []
         || self::$observed
         || self::$mediated
      ) {
         self::$wire = null;
         self::$Admitted = null;
         self::$admittedBody = '';
         self::$admittedFields = [];
         self::$admittedPrepared = [];
         self::$admittedQueued = [];
         self::$admittedMasked = [];
         self::$admittedType = '';
         self::$admittedPreset = [];
         self::$admittedCode = 200;
         self::$admittedHints = '';
         self::$admittedStream = false;
         self::$admittedChunked = false;
         self::$admittedEncoded = false;
         self::$admittedTrailers = [];
         self::$adopted = false;
         self::$handled = [];
         self::$mutated = false;
         self::$observed = false;
         self::$mediated = false;
      }
      self::$observed = isSet($Emitter->demands[self::$handledEvent]);

      // @
      try {
         // ?: Built-in health endpoint (K8s probes) — dispatched before the
         //   middleware pipeline, so RateLimit/Authentication or any user
         //   middleware can never break a liveness/readiness check
         if (
            (Server::$health !== null || Server::$healths !== [])
            && ($health = Server::$healths === []
               ? Server::$health
               : (Server::$healths[$Request->listener] ?? null)) !== null
            && $Request->URI === $health
            && ($Request->method === 'GET' || $Request->method === 'HEAD')
         ) {
            Check::respond($Request, $Response);
         }
         // ?: Built-in metrics endpoint (Prometheus) — dispatched before the
         //   middleware pipeline: its access policy is its own, and no
         //   middleware or route ever sees a request to its path
         else if (Server::$metrics !== null && Exposition::match($Request->URI)) {
            Exposition::respond($Request, $Response);
         }
         // ?: Built-in ACME HTTP-01 responder (Auto-TLS) — same rationale as
         //   the health probe: a certificate validation can never be broken
         //   by user middlewares or router config. The rare URI prefix is
         //   checked first so ordinary responses never allocate a path list.
         else if (
            isSet($Request->URI[1])
            && $Request->URI[1] === '.'
            && strncmp($Request->URI, Challenge::PREFIX, 28) === 0
            && Challenges::collect() !== []
            && ($Request->method === 'GET' || $Request->method === 'HEAD')
         ) {
            Challenge::respond($Request, $Response);
         }
         // ?: Server-wide `OPTIONS *` (RFC 9112 §3.2.4 / RFC 9110 §9.3.7) —
         //   answered before middlewares and routing with the server's
         //   implemented methods and an empty body.
         else if ($Request->URI === '*' && $Request->method === 'OPTIONS') {
            $Response->Header->set('Allow', 'GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS');
            $Response->send('');
         }
         else {
            // @ Defensive: Middlewares pipeline may not have been initialized yet
            //   (e.g. when trailing bytes from a previous test connection arrive
            //   after @test end but before SAPI::boot() has rebuilt the pipeline).
            if ( ! isset(SAPI::$Middlewares)) {
               SAPI::$Middlewares = new Middlewares;
            }
            if ( ! isset(SAPI::$Handler)) {
               // ! Break the static-Response alias: the Catcher builds a fresh,
               //   resource-less Response for THIS request only — writing it
               //   through the reference would strip the worker's bound
               //   Response of its loaded resources for every later request
               $Errored = Catcher::respond($Request, Server::$Response, code: 503);
               unset($Response);
               $Response = $Errored;
            }
            else {
               // ! Raw final-response wire has no generic operation/source
               //   model for Received, middleware or Handled output. Snapshot this
               //   request's lifecycle before entering the onion and decline
               //   both replay and storage. The Response flag survives
               //   defer()'s private clone and protects its later stash().
               $Middlewares = SAPI::$Middlewares;
               // ! Whether the onion has anything to run. Read from `stack` —
               //   the very array `process()` folds — never from the derived
               //   `count`: this decides CONTROL FLOW, so a counter that ever
               //   disagreed with the stack would skip real security
               //   middlewares. A subtype can override process() while its
               //   inherited stack stays empty, so every subtype pipes.
               $piped = $Middlewares::class !== Middlewares::class
                  || $Middlewares->stack !== [];
               // ! Cache eligibility keeps `count` as an ADDITIONAL term: its
               //   deliberate non-zero default fails closed for an instance
               //   that never ran the constructor.
               // ! A public `Received` listener mediates: it ran user code on
               //   this request before routing. A core observer (Telemetry)
               //   does not — it reads the final status alone, so a replay or
               //   a stored wire is recorded like any other response.
               self::$mediated = $receiving
                  || $piped
                  || $Middlewares->count > 0
                  || self::$observed;
               if (self::$mediated) {
                  $Response->guard();

                  // ! Entries primed before a lifecycle/preset transition
                  //   cannot safely resurrect after that lifecycle is removed.
                  if (self::$guarded === false) {
                     Cache::flush();
                     self::$guarded = true;
                  }
               }
               else {
                  self::$guarded = false;
               }

               /** @var Closure(object, object): mixed $Core */
               $Core = self::$Core;
               // ? An exact-class pipeline with an empty stack has exactly one
               //   documented behaviour: call the handler. Skipping the frame
               //   preserves it; every other shape still enters process().
               $Result = $piped
                  ? $Middlewares->process($Request, $Response, $Core)
                  : $Core($Request, $Response);

               if ($Result instanceof Response && $Result !== $Response) {
                  // ! A detached deferred Response — the stand-in a resource
                  //   kept past its deferred job answers for — answers no
                  //   request. Break the alias first: it is suppressed below
                  //   as any deferred Response is, and never becomes the
                  //   worker's Response, which keeps its configured
                  //   resources and presets.
                  if ($Result->deferred && $Result->Request === null) {
                     unset($Response);
                  }
                  $Response = $Result;
               }
               if (self::$mediated) {
                  $Response->guard();
               }

               // ! Compare HERE, not at emission: connection framing below is
               //   encoder-owned. This remains defense in depth for the
               //   unmediated path; a mediated response never stores at all.
               // ! PHPStan cannot see the admission closure writing `$handled`.
               if (self::$handled !== []) { // @phpstan-ignore notIdentical.alwaysFalse
                  if (self::$handled !== self::capture($Response)) { // @phpstan-ignore notIdentical.alwaysTrue
                     self::$mutated = true;
                  }

               }
            }
         }
      }
      catch (Throwable $Throwable) {
         // ! Full snapshot reset — the guarded reset at the next encode() only
         //   fires while one of the two roots is set, so the exception path
         //   must not leave a flag stranded behind cleared roots.
         self::$wire = null;
         self::$Admitted = null;
         self::$admittedBody = '';
         self::$admittedFields = [];
         self::$admittedPrepared = [];
         self::$admittedQueued = [];
         self::$admittedMasked = [];
         self::$admittedType = '';
         self::$admittedPreset = [];
         self::$admittedCode = 200;
         self::$admittedHints = '';
         self::$admittedStream = false;
         self::$admittedChunked = false;
         self::$admittedEncoded = false;
         self::$admittedTrailers = [];
         self::$adopted = false;
         self::$handled = [];
         self::$mutated = false;
         self::$observed = false;
         self::$mediated = false;
         // ! Break the static-Response alias (see the 503 path above)
         // ? The Catcher can itself throw (Throwables::notify, content
         //   negotiation, error-page rendering). The response tail below is
         //   no longer a `finally`, so there is nothing left to swallow that
         //   throwable — and nothing between here and Select::loop catches,
         //   so it would kill the worker. Degrade to a bare 500 instead: a
         //   failing Catcher costs one response, never the whole worker.
         // ? A budget refusal (`defer()`) is the server's capacity, not an
         //   application error: answered unavailable, nothing reported
         $refused = $Throwable instanceof Refusal;
         try {
            $Errored = $refused
               ? Catcher::respond($Request, Server::$Response, code: 503)
               : Catcher::respond($Request, Server::$Response, $Throwable);
         }
         catch (Throwable $CatcherError) {
            $Errored = new Response(code: $refused ? 503 : 500, body: '');
            Throwables::drop($CatcherError);
         }
         Throwables::drop($Throwable);
         unset($Response);
         $Response = $Errored;
      }

      // ---

      // ! The response tail is deliberately straight-line code and NOT a
      //   `finally` block. `finally` compiles to ZEND_FAST_CALL/ZEND_FAST_RET,
      //   which the tracing JIT cannot record: the root trace aborted on every
      //   attempt and, after `opcache.jit_blacklist_root_trace` (16) tries,
      //   this op_array — the framework's hottest PHP function — was
      //   blacklisted and ran fully interpreted for the worker's lifetime.
      //   Measured on PHP 8.4 (CRTO 1254): 16 trace starts, 0 stops for a
      //   function returning through `finally`; the straight-line shape needs
      //   no root trace of its own at all.
      //   The equivalence holds because the `try` above contains no
      //   function-level `return` (those live inside the `$core` closure, a
      //   separate op_array) and the `catch` is total — so control always
      //   arrives here exactly once, which is what `finally` guaranteed.

      // ? clone/defer/SSE can lazily promote an otherwise unobserved request.
      //   Their source Response is marked non-cacheable, so the ordinary
      //   synchronous route avoids both this helper and every WeakMap lookup.
      if (
         $Exchange === null
         && (
            $Response->deferred
            || $Response->cacheable === false
            || $Injected->cacheable === false
         )
      ) {
         $Exchange = self::resolve($Response, $Injected, $Request);
      }

      // @ Persist the session before the response leaves the server —
      //   __destruct timing is GC-bound (reference cycles can defer it
      //   past subsequent requests), so save explicitly per request.
      if ($Request->sessioned) {
         try {
            $Request->Session?->save();
            // ? Session\Events::Destroy or a custom Session\Handler may clone
            //   and emit or defer an out-of-band Response during save().
            if (
               $Exchange === null
               && (
                  $Response->deferred
                  || $Response->cacheable === false
                  || $Injected->cacheable === false
               )
            ) {
               $Exchange = self::resolve($Response, $Injected, $Request);
            }
         }
         catch (Throwable $Throwable) {
            if (
               $Exchange === null
               && (
                  $Response->deferred
                  || $Response->cacheable === false
                  || $Injected->cacheable === false
               )
            ) {
               $Exchange = self::resolve($Response, $Injected, $Request);
            }
            if ($Exchange?->finished || $Exchange?->committed) {
               // ! Inline defer, SSE, or chunked streaming already committed or
               //   selected its wire. Report the persistence failure, but never
               //   kill the worker or append a second response after that
               //   irreversible boundary.
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Session',
                  'method' => $Request->method,
                  'URI' => explode('?', $Request->URI, 2)[0],
                  'peer' => $Request->peer,
               ]);
               Throwables::drop($Throwable);
               if ($Request->hasFiles) {
                  $Request->clean();
               }
               $wasPinned = $Request->pinned;
               $preScrub = ($isHTTP1 && $wasPinned === false)
                  ? [Exchange::fetch($Request), $Request->attributes, $Request->base]
                  : null;
               $Request->scrub();
               if ($isHTTP1) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
                  $headDirty = false;
                  if ($wasPinned === false) {
                     /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                     $DrainHead = self::$DrainHead;
                     $headDirty = $DrainHead($Request, true, $preScrub);
                  }
                  if (
                     $Packages->decoded === $Request
                     && (
                        $headDirty
                        || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                     )
                  ) {
                     $Packages->decoded = null;
                  }
               }
               else {
                  if ($Packages->decoded instanceof Decoder_HTTP2) {
                     $_ = $Packages->decoded->Streams[$stream] ?? null;
                  }
                  if ($wasPinned === false && $Request->pinned) {
                     /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                     $DrainHead = self::$DrainHead;
                     $DrainHead($Request, true);
                  }
               }
               // @ The deferred work reads its own snapshot (`capture()`): the live
               //   head is no longer needed on this connection.
               if ($Request->pinned === false) {
                  $Request->shed();
               }

               return '';
            }

            // ! No wire has been selected yet, so the failure remains
            //   reversible. Never let a backend exception cross the transport
            //   reactor: discard every admitted/cache snapshot and serialize a
            //   fresh error response instead of the handler response (whose
            //   Set-Cookie can name a Session that was never persisted).
            self::$wire = null;
            self::$Admitted = null;
            self::$admittedBody = '';
            self::$admittedFields = [];
            self::$admittedPrepared = [];
            self::$admittedQueued = [];
            self::$admittedMasked = [];
            self::$admittedType = '';
            self::$admittedPreset = [];
            self::$admittedCode = 200;
            self::$admittedHints = '';
            self::$admittedStream = false;
            self::$admittedChunked = false;
            self::$admittedEncoded = false;
            self::$admittedTrailers = [];
            self::$adopted = false;
            self::$handled = [];
            self::$mutated = false;
            self::$observed = false;
            self::$mediated = false;

            // ! Break the Server::$Response reference exactly as the routing
            //   catcher does. The persistent worker Response is reset on the
            //   next request; only this fresh, resource-less 500 reaches wire.
            try {
               $Errored = Catcher::respond($Request, Server::$Response, $Throwable);
            }
            catch (Throwable $CatcherError) {
               $Errored = new Response(code: 500, body: '');
               Throwables::drop($CatcherError);
            }
            Throwables::drop($Throwable);

            // ? A deferred job may be admitted but still have emitted no
            //   wire. Terminalize its exchange with this 500: the registered
            //   observer cancels the pending generation so it cannot later
            //   emit the stale success response or Session cookie.
            $Cancellation = $Exchange?->Lease;
            if ($Cancellation !== null && $Cancellation->settled === false) {
               $Exchange->finish($Errored->code);
               $Exchange = null;
            }
            unset($Response);
            $Response = $Errored;
            $Injected = $Errored;
         }
      }

      // ? Skip the out-of-band / deferred suppression checks on the ordinary
      //   synchronous path (`$Exchange === null && $Response->deferred === false`),
      //   keeping the post-handler JIT trace compact.
      if ($Exchange !== null || $Response->deferred) {
         // ?: A cloned Response or SSE resource may have selected and emitted the
         //   final wire inside routing. Persist the session first, then suppress
         //   the stale synchronous representation.
         if ($Exchange?->finished) {
            if ($Request->hasFiles) {
               $Request->clean();
            }
            $wasPinned = $Request->pinned;
            if ($isHTTP1 && $wasPinned === false) {
               /** @var Closure(Request): int $FastDeferred */
               $FastDeferred = self::$FastDeferred;
               $fast = $FastDeferred($Request);
               if ($fast !== 2) {
                  if ($fast === 1) {
                     self::$Tainted ??= new WeakMap;
                     self::$Tainted[$Request] = true;
                  }
                  if (
                     $Packages->decoded === $Request
                     && self::$ownershipScopes
                     && Ownership::inspect($Request, $Request->Header, $Request->Body)
                  ) {
                     $Packages->decoded = null;
                  }

                  return '';
               }
            }
            $preScrub = ($isHTTP1 && $wasPinned === false)
               ? [Exchange::fetch($Request), $Request->attributes, $Request->base]
               : null;
            $Request->scrub();
            if ($isHTTP1) {
               self::$Tainted ??= new WeakMap;
               self::$Tainted[$Request] = true;
               $headDirty = false;
               if ($wasPinned === false) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $headDirty = $DrainHead($Request, true, $preScrub);
               }
               if (
                  $Packages->decoded === $Request
                  && (
                     $headDirty
                     || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                  )
               ) {
                  $Packages->decoded = null;
               }
            }
            else {
               if ($Packages->decoded instanceof Decoder_HTTP2) {
                  $_ = $Packages->decoded->Streams[$stream] ?? null;
               }
               if ($wasPinned === false && $Request->pinned) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $DrainHead($Request, true);
               }
            }
            // @ The deferred work reads its own snapshot (`capture()`): the live
            //   head is no longer needed on this connection.
            if ($Request->pinned === false) {
               $Request->shed();
            }

            return '';
         }

         // ?: A deferred flag covers the selected Response; the generation lease
         //   also covers sibling clones that handed output to asynchronous work.
         $Cancellation = $Exchange?->Lease;
         if ($Cancellation !== null && $Cancellation->settled) {
            $Cancellation = null;
         }
         if ($Response->deferred && $Cancellation === null) {
            // ! With an admitted/promoted exchange, the public compatibility flag
            //   is not proof that a scheduler owns completion. Unobserved unbound
            //   responses have no accounting to close and keep legacy behaviour.
            $Exchange?->finish(null);
         }
         if (
            $Response->deferred
            || $Exchange->finished === true
            || $Cancellation !== null
         ) {
            if ($Request->hasFiles) {
               $Request->clean();
            }
            // @ The Fiber works on the deep copy taken by `Request::capture()`
            //   (`Request::__clone` clones the Body), so the live payload is
            //   already redundant here — and it would otherwise sit on the
            //   connection until the next request, unreserved. Same rationale
            //   as the post-`Handled` scrub below.
            $wasPinned = $Request->pinned;
            if ($isHTTP1 && $wasPinned === false) {
               /** @var Closure(Request): int $FastDeferred */
               $FastDeferred = self::$FastDeferred;
               $fast = $FastDeferred($Request);
               if ($fast !== 2) {
                  if ($fast === 1) {
                     self::$Tainted ??= new WeakMap;
                     self::$Tainted[$Request] = true;
                  }
                  if (
                     $Packages->decoded === $Request
                     && self::$ownershipScopes
                     && Ownership::inspect($Request, $Request->Header, $Request->Body)
                  ) {
                     $Packages->decoded = null;
                  }

                  return '';
               }
            }
            $preScrub = ($isHTTP1 && $wasPinned === false)
               ? [Exchange::fetch($Request), $Request->attributes, $Request->base]
               : null;
            $Request->scrub();
            if ($isHTTP1) {
               self::$Tainted ??= new WeakMap;
               self::$Tainted[$Request] = true;
               $headDirty = false;
               if ($wasPinned === false) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $headDirty = $DrainHead($Request, true, $preScrub);
               }
               if (
                  $Packages->decoded === $Request
                  && (
                     $headDirty
                     || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                  )
               ) {
                  $Packages->decoded = null;
               }
            }
            else {
               if ($Packages->decoded instanceof Decoder_HTTP2) {
                  $_ = $Packages->decoded->Streams[$stream] ?? null;
               }
               if ($wasPinned === false && $Request->pinned) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $DrainHead($Request, true);
               }
            }
            // @ The deferred work reads its own snapshot (`capture()`): the live
            //   head is no longer needed on this connection.
            if ($Request->pinned === false) {
               $Request->shed();
            }

            return '';
         }
      }

      // @ Connection management (RFC 9112 §9.3)
      if ($Request->closeConnection) {
         if ($Request->protocol === 'HTTP/1.1') {
            $Response->Header->set('Connection', 'close');
         }

         $Packages->closeAfterWrite = true;
      }

      // @ Per-request file cleanup (replaces Request::__destruct)
      //   Gated to avoid a method frame when no uploads exist.
      if ($Request->hasFiles) {
         $Request->clean();
      }

      // @ Events — request handled, response ready (guarded: zero-alloc when no listeners)
      // ! Re-read the same Emitter: handlers/middleware may register a
      //   listener after admission. A late listener cannot influence the
      //   earlier replay decision, so materialize a hit before it observes it.
      $observed = isSet($Emitter->demands[self::$handledEvent]);
      if ($observed) {
         if (
            self::$observed === false // @phpstan-ignore booleanAnd.alwaysFalse, booleanAnd.alwaysFalse, booleanAnd.alwaysFalse
            && self::$wire !== null // @phpstan-ignore notIdentical.alwaysFalse
            && self::$Admitted === $Response // @phpstan-ignore identical.alwaysFalse
            && self::$adopted === false
         ) {
            self::adopt($Response, self::$wire);
         }

         self::$observed = true;
         self::$mediated = true;
         if (self::$guarded === false) {
            Cache::flush();
            self::$guarded = true;
         }
         // ! Guard before user event code runs: a listener can clone/defer the
         //   Response and call stash() during the synchronous emission.
         $Response->guard();
         $before = self::capture($Response);
         try {
            $Emitter->emit(RequestEvents::Handled, $Request, $Response);
         }
         catch (Throwable $Throwable) {
            if (
               $Exchange === null
               && (
                  $Response->deferred
                  || $Response->cacheable === false
                  || $Injected->cacheable === false
               )
            ) {
               $Exchange = self::resolve($Response, $Injected, $Request);
            }
            $Cancellation = $Exchange?->Lease;
            if ($Cancellation !== null && $Cancellation->settled) {
               $Cancellation = null;
            }
            if (
               $Response->deferred
               || $Exchange?->finished === true
               || $Cancellation !== null
            ) {
               // ! A listener already selected out-of-band output. That wire
               //   cannot be replaced with a 500; report the later failure and
               //   continue into the shared async cleanup/return boundary.
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Handled',
                  'method' => $Request->method,
                  'URI' => explode('?', $Request->URI, 2)[0],
                  'peer' => $Request->peer,
               ]);
               Throwables::drop($Throwable);
            }
            else {
               // ! No output was selected, so the listener failure remains
               //   reversible. Keep this Handled lifecycle mediated, discard
               //   every replay snapshot, and serialize one fresh 500 instead
               //   of letting application event code escape the reactor.
               self::$wire = null;
               self::$Admitted = null;
               self::$admittedBody = '';
               self::$admittedFields = [];
               self::$admittedPrepared = [];
               self::$admittedQueued = [];
               self::$admittedMasked = [];
               self::$admittedType = '';
               self::$admittedPreset = [];
               self::$admittedCode = 200;
               self::$admittedHints = '';
               self::$admittedStream = false;
               self::$admittedChunked = false;
               self::$admittedEncoded = false;
               self::$admittedTrailers = [];
               self::$adopted = false;
               self::$handled = [];
               self::$mutated = false;

               // ? A budget refusal (a listener's `defer()`) is the server's capacity,
               //   not an application error: answered unavailable, nothing reported
               $refused = $Throwable instanceof Refusal;
               try {
                  $Errored = $refused
                     ? Catcher::respond($Request, Server::$Response, code: 503)
                     : Catcher::respond($Request, Server::$Response, $Throwable);
               }
               catch (Throwable $CatcherError) {
                  $Errored = new Response(code: $refused ? 503 : 500, body: '');
                  Throwables::drop($CatcherError);
               }
               Throwables::drop($Throwable);

               // Connection management ran before Handled. The fresh error
               // Response must retain the close framing selected there.
               if (
                  $Request->closeConnection
                  && $Request->protocol === 'HTTP/1.1'
               ) {
                  $Errored->Header->set('Connection', 'close');
               }

               unset($Response);
               $Response = $Errored;
               $Injected = $Errored;
            }
         }

         // ! Handled runs after the middleware snapshot and has no cache-safe
         //   declaration contract. Its current-request output reaches this
         //   response, but the lifecycle is never eligible for shared wire.
         if ($before !== self::capture($Response)) {
            self::$mutated = true;
         }

         // ?: Handled may itself select a deferred clone or emit SSE. Re-read
         //   the generation only after listeners actually ran; skipping this
         //   when `$observed === false` keeps the synchronous JIT trace short.
         if (
            $Exchange === null
            && (
               $Response->deferred
               || $Response->cacheable === false
               || $Injected->cacheable === false
            )
         ) {
            $Exchange = self::resolve($Response, $Injected, $Request);
         }
         $Cancellation = $Exchange?->Lease;
         if ($Cancellation !== null && $Cancellation->settled) {
            $Cancellation = null;
         }
         if ($Response->deferred && $Cancellation === null) {
            $Exchange?->finish(null);
         }
         if (
            $Response->deferred
            || $Exchange?->finished === true
            || $Cancellation !== null
         ) {
            if ($Request->hasFiles) {
               $Request->clean();
            }
            $wasPinned = $Request->pinned;
            $preScrub = ($isHTTP1 && $wasPinned === false)
               ? [Exchange::fetch($Request), $Request->attributes, $Request->base]
               : null;
            $Request->scrub();
            if ($isHTTP1) {
               self::$Tainted ??= new WeakMap;
               self::$Tainted[$Request] = true;
               $headDirty = false;
               if ($wasPinned === false) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $headDirty = $DrainHead($Request, true, $preScrub);
               }
               if (
                  $Packages->decoded === $Request
                  && (
                     $headDirty
                     || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                  )
               ) {
                  $Packages->decoded = null;
               }
            }
            else {
               if ($Packages->decoded instanceof Decoder_HTTP2) {
                  $_ = $Packages->decoded->Streams[$stream] ?? null;
               }
               if ($wasPinned === false && $Request->pinned) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $DrainHead($Request, true);
               }
            }
            // @ The deferred work reads its own snapshot (`capture()`): the live
            //   head is no longer needed on this connection.
            if ($Request->pinned === false) {
               $Request->shed();
            }

            return '';
         }
      }

      // ?: A protocol switch (`Response::upgrade()`): the protocol takes the
      //   connection and writes its own head, after every middleware and
      //   `Handled`. A switch that no longer holds becomes a `503` that closes
      //   the connection, encoded below. Before `scrub()`: the protocol reads
      //   the request during the handoff
      if ($Response->code === 101 && $Response->transfer($Packages, $Exchange)) {
         if (self::$deferrals !== $deferrals && $isHTTP1) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($isHTTP1 === false && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$stream] ?? null;
         }

         return '';
      }

      // @ Adaptive connection close under worker pressure (H-HSC-16 / H-HSC-33 /
      //   H-HSC-34): armed only after `Handled` deferrals, SSE handoffs, and
      //   successful 101 upgrades have exited. On Linux with kernel `SO_MEMINFO`
      //   + `SO_LINGER` (`self::$meminfo`), covers buffered and chunked HTTP/1.x
      //   responses (plus `HEAD` on `upload()` routes) so keep-alive floods on
      //   `>= 3 KiB` assets (`range-bomb`) or chunked streams cannot pin worker
      //   slots while `H-HSC-32` prevents kernel orphans. Without `SO_MEMINFO`
      //   (non-Linux / no `ext-sockets`), keeps the `ADAPTIVE_CLOSE_MAX_BYTES`
      //   (3 KiB) cap and suppresses chunked adaptive close so `SO_SNDBUF`
      //   orphans stay bounded by userspace FDs.
      $pressured = $isHTTP1
         && self::$pressured
         && ($Response->stream === false || $Request->method === 'HEAD')
         && ($Response->chunked === false || self::$meminfo)
         && (self::$meminfo || $Request->method === 'HEAD' || strlen($Response->Body->raw) < self::ADAPTIVE_CLOSE_MAX_BYTES);
      if ($pressured) {
         if ($Request->protocol === 'HTTP/1.1') {
            $Response->Header->set('Connection', 'close');
         }

         $Packages->closeAfterWrite = true;
      }

      // @ End of the synchronous request cycle: every consumer allowed to read
      //   the body has run (handler, middlewares, `Handled` listeners), and
      //   nothing below reads it — replay compares Response state, `encode()`
      //   only reads `method`/`protocol`/`stream`, and `stash()` stores wire
      //   bytes. Drop the payload now instead of leaving it for the NEXT
      //   request's `reset()`/`assume()` to overwrite: the decoders release
      //   their reservation the moment a body completes, so between those two
      //   points a completed body was resident with nothing accounting for it
      //   and an idle keep-alive peer could park memory the ceiling in
      //   `Decoders\Bodies` never saw. This also unpins the body from the
      //   worker-global `Server::$Request`, which nothing else ever clears.
      // !! KEEP THIS STRAIGHT-LINE AND UNCONDITIONAL — same tracing-JIT
      //   constraint as `Request::__clone` / `Request::reset`.
      $wasPinned = $Request->pinned;
      $Request->scrub();

      // ?: Replay only when the admitted Response remains the active 200.
      //   A post-middleware/event denial or replacement must serialize its
      //   own response instead of reviving the cached success wire.
      // ! PHPStan cannot see that the admission-core closure (invoked by
      //   `Middlewares::process` above) writes `self::$wire`/`$Admitted`,
      //   so it narrows both to their pre-try null resets.
      if (
         self::$wire !== null // @phpstan-ignore notIdentical.alwaysFalse, booleanAnd.alwaysFalse, booleanAnd.alwaysFalse, booleanAnd.alwaysFalse, booleanAnd.alwaysFalse, booleanAnd.alwaysFalse
         && self::$Admitted === $Response // @phpstan-ignore identical.alwaysFalse
         && $Response->code === 200
         && $Request->closeConnection === false
      ) {
         $Header = $Response->Header;

         // ?: Nothing touched the admitted response after $Next — the stored
         //   bytes ARE this response, so return them without re-encoding.
         if (
            $pressured === false
            && $Response->Body->raw === self::$admittedBody
            && $Header->fields === self::$admittedFields
            && $Header->prepared === self::$admittedPrepared
            && $Header->queued === self::$admittedQueued
            && $Header->masked === self::$admittedMasked
            && $Header->type === self::$admittedType
            && $Header->preset === self::$admittedPreset
            && $Response->code === self::$admittedCode
            && $Response->hints === self::$admittedHints
            && $Response->stream === self::$admittedStream
            && $Response->chunked === self::$admittedChunked
            && $Response->encoded === self::$admittedEncoded
            && $Response->trailers === self::$admittedTrailers
         ) {
            $length = strlen(self::$wire);
            $Exchange?->finish($Response->code);
            if ($Packages->decoded === $Request && $isHTTP1) {
               if (self::$deferrals !== $deferrals) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
                  if ($wasPinned === false || $Request->pinned === false) {
                     $Packages->decoded = null;
                  }
                  else {
                     $headDirty = false;
                     if ($Packages->Template === null) {
                        /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                        $DrainHead = self::$DrainHead;
                        $headDirty = $DrainHead($Request, false);
                     }
                     else {
                        /** @var Closure(Request): bool $SweepPayload */
                        $SweepPayload = self::$SweepPayload;
                        $headDirty = $SweepPayload($Request);
                     }
                     if (
                        $headDirty
                        || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                     ) {
                        $Packages->decoded = null;
                     }
                  }
               }
               else if ($wasPinned === false) {
                  $Packages->decoded = null;
                  if (
                     $Request->pinned === false
                     && self::$Pool === null
                     && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
                  ) {
                     if ($Packages->Template === null) {
                        /** @var Closure(Request): bool $Scrub */
                        $Scrub = self::$Scrub;
                        $scrubbed = $Scrub($Request);
                     }
                     else {
                        /** @var Closure(Request): bool $ScrubAll */
                        $ScrubAll = self::$ScrubAll;
                        $scrubbed = $ScrubAll($Request);
                     }
                     if (
                        $scrubbed
                        && (
                           (
                              self::$exchangeSnapshots === false
                              && self::$cancellationOwners === false
                              && self::$ownershipScopes === false
                           )
                           || self::detach($Request)
                        )
                     ) {
                        self::$Pool = $Request;
                     }
                  }
               }
               else {
                  $headDirty = false;
                  if ($Packages->Template === null) {
                     /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                     $DrainHead = self::$DrainHead;
                     $headDirty = $DrainHead($Request, false);
                  }
                  else {
                     /** @var Closure(Request): bool $SweepPayload */
                     $SweepPayload = self::$SweepPayload;
                     $headDirty = $SweepPayload($Request);
                  }
                  if (
                     $headDirty
                     || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
                  ) {
                     $Packages->decoded = null;
                  }
               }
            }
            // @ The response no longer reads the head; drop it unless a decode
            //   template shares it (releasing a shared head frees nothing).
            if ($Packages->Template === null) {
               $Request->shed();
            }
            return self::$wire; // @phpstan-ignore return.type ($Scrub only mutates $Request, never self::$wire)
         }

         // @ Mutated after $Next. The middleware wants ITS version on the wire —
         //   restore the cached representation underneath it first, unless the
         //   admission path already did (see adopt()).
         // ! Same blind spot as `self::$wire` above: PHPStan cannot see the
         //   admission closure writing this flag.
         try {
            if (self::$adopted === false) { // @phpstan-ignore identical.alwaysTrue
               self::adopt($Response, self::$wire);
            }
         }
         catch (Throwable $Throwable) {
            if (self::$deferrals !== $deferrals && $isHTTP1) {
               self::$Tainted ??= new WeakMap;
               self::$Tainted[$Request] = true;
            }
            $Exchange?->finish(null);
            throw $Throwable;
         }
      }

      try {
         // @ Encode HTTP Response
         $buffer = $Response->encode($Packages, $length);
      }
      catch (LogicException|InvalidArgumentException $Throwable) {
         return self::contain(
            $Throwable,
            $Packages,
            $Request,
            $Response,
            $Exchange,
            $stream,
            $isHTTP1,
            $deferrals,
            $length,
         );
      }
      catch (Throwable $Throwable) {
         // ! No final wire exists if an unexpected Throwable escapes
         //   serialization. Close accounting without inventing a status
         //   and preserve the caller-visible Throwable contract.
         if (self::$deferrals !== $deferrals && $isHTTP1) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($isHTTP1 === false && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$stream] ?? null;
         }
         $Exchange?->finish(null);
         throw $Throwable;
      }

      // ? Route response cache opt-in — store the built wire bytes (never
      //   stash a response carrying a pressure-injected `Connection: close`)
      if ($Response->cache !== 0 && $pressured === false) {
         // ! Any mediated lifecycle is per-request by policy. Raw final wire
         //   cannot retain source/precedence ownership for Received listeners,
         //   generic middleware or Handled output, so only an unmediated
         //   handler representation may enter the shared route cache.
         if (
            self::$mediated === false // @phpstan-ignore identical.alwaysTrue, booleanAnd.alwaysFalse
            && self::$mutated === false // @phpstan-ignore identical.alwaysTrue
         ) {
            try {
               $Response->stash($buffer);
            }
            catch (Throwable $Throwable) {
               $Response->cache = 0;
               try {
                  Throwables::notify($Throwable, [
                     'interface' => 'WPI',
                     'phase' => 'Cache',
                     'method' => $Request->method,
                     'URI' => explode('?', $Request->URI, 2)[0],
                     'peer' => $Request->peer,
                  ]);
               }
               catch (Throwable $NotifyError) {
                  Throwables::drop($NotifyError);
               }
               Throwables::drop($Throwable);
            }
         }
         else {
            $Response->cache = 0;
         }
      }

      // @ Commit only after the final representation is serializable.
      $Exchange?->finish($Response->code);

      if ($Packages->decoded === $Request && $isHTTP1) {
         if (self::$deferrals !== $deferrals) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
            if ($wasPinned === false || $Request->pinned === false) {
               $Packages->decoded = null;
            }
            else {
               $headDirty = false;
               if ($Packages->Template === null) {
                  /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
                  $DrainHead = self::$DrainHead;
                  $headDirty = $DrainHead($Request, false);
               }
               else {
                  /** @var Closure(Request): bool $SweepPayload */
                  $SweepPayload = self::$SweepPayload;
                  $headDirty = $SweepPayload($Request);
               }
               if (
                  $headDirty
                  || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
               ) {
                  $Packages->decoded = null;
               }
            }
         }
         else if ($wasPinned === false) {
            $Packages->decoded = null;
            if (
               $Request->pinned === false
               && self::$Pool === null
               && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
            ) {
               if ($Packages->Template === null) {
                  /** @var Closure(Request): bool $Scrub */
                  $Scrub = self::$Scrub;
                  $scrubbed = $Scrub($Request);
               }
               else {
                  /** @var Closure(Request): bool $ScrubAll */
                  $ScrubAll = self::$ScrubAll;
                  $scrubbed = $ScrubAll($Request);
               }
               if (
                  $scrubbed
                  && (
                     (
                        self::$exchangeSnapshots === false
                        && self::$cancellationOwners === false
                        && self::$ownershipScopes === false
                     )
                     || self::detach($Request)
                  )
               ) {
                  self::$Pool = $Request;
               }
            }
         }
         else {
            $headDirty = false;
            if ($Packages->Template === null) {
               /** @var Closure(Request, bool, null|array{0: null|Exchange, 1: array<string, mixed>, 2: string}=): bool $DrainHead */
               $DrainHead = self::$DrainHead;
               $headDirty = $DrainHead($Request, false);
            }
            else {
               /** @var Closure(Request): bool $SweepPayload */
               $SweepPayload = self::$SweepPayload;
               $headDirty = $SweepPayload($Request);
            }
            if (
               $headDirty
               || (self::$ownershipScopes && Ownership::inspect($Request, $Request->Header, $Request->Body))
            ) {
               $Packages->decoded = null;
            }
         }
      }

      // @ The route cache stored or skipped the wire (it reads Cookie,
      //   Authorization, host and URI), so the head is no longer needed:
      //   drop it unless a decode template shares it. Never earlier —
      //   `scrub()` above runs before `stash()`.
      if ($Packages->Template === null) {
         $Request->shed();
      }

      // :
      return $buffer;
   }

   /**
    * Contain an encode-time contract/validation failure (`LogicException` /
    * `InvalidArgumentException`, e.g. HTTP/1.0 trailers or malformed trailer
    * fields) into a bounded error response without terminating the worker.
    *
    * Outlined from `encode()` so the hot path stays compact for the tracing JIT
    * and `Encoder_Testing` shares the exact same containment contract.
    *
    * @param int<0, max>|null $length
    * @param-out int<0, max> $length
    */
   public static function contain (
      Throwable $Throwable,
      TCPPackages $Packages,
      Request $Request,
      Response $Response,
      null|Exchange $Exchange,
      int $stream,
      bool $isHTTP1,
      int $deferrals,
      null|int &$length,
   ): string
   {
      if (self::$bound === false) {
         self::bind();
      }

      // ? Pure HTTP/1.0 trailer version mismatch answers 505 without error-log
      //   amplification from unauthenticated hostile probes; every other
      //   encode/trailer validation failure reports once and answers 500.
      $unsupported = $isHTTP1
         && $Request->protocol === 'HTTP/1.0'
         && $Response->trailers !== []
         && $Throwable::class === LogicException::class;
      $Response->trailers = [];
      $Response->cache = 0;

      if ($unsupported === false) {
         try {
            Throwables::notify($Throwable, [
               'interface' => 'WPI',
               'phase' => 'Encode',
               'method' => $Request->method,
               'URI' => explode('?', $Request->URI, 2)[0],
               'peer' => $Request->peer,
            ]);
         }
         catch (Throwable $NotifyError) {
            Throwables::drop($NotifyError);
         }
      }
      Throwables::drop($Throwable);

      if ($isHTTP1 === false) {
         $H2 = $Packages->decoded;
         if ($H2 instanceof Decoder_HTTP2) {
            $Exchange?->finish(500);
            $H2->deny($stream, 500);
            if ($Packages->Template === null) {
               $Request->shed();
            }
            if (
               $Packages->rejected
               || $Packages->Connection->status > Connections::STATUS_ESTABLISHED
               || $Packages->lingering > 0
            ) {
               $length = 0;

               return '';
            }
            $raw = $H2->outbox;
            $H2->outbox = '';
            $length = strlen($raw);

            return $raw;
         }

         $Exchange?->finish(null);
         if ($Packages->Template === null) {
            $Request->shed();
         }
         $length = 0;

         return '';
      }

      $status = $unsupported ? 505 : 500;
      $Exchange?->finish($status);
      $Packages->closeAfterWrite = true;
      if (self::$deferrals !== $deferrals) {
         self::$Tainted ??= new WeakMap;
         self::$Tainted[$Request] = true;
      }
      if ($Packages->decoded === $Request) {
         $Packages->decoded = null;
      }
      if ($Packages->Template === null) {
         $Request->shed();
      }

      $buffer = $unsupported
         ? "HTTP/1.0 505 HTTP Version Not Supported\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
         : ($Request->protocol === 'HTTP/1.0'
            ? "HTTP/1.0 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
            : "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
      $length = strlen($buffer);

      // :
      return $buffer;
   }
}
