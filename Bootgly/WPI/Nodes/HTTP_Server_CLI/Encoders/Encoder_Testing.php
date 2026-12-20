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


use function explode;
use function implode;
use function is_array;
use function spl_object_id;
use function stripos;
use function strlen;
use function strncmp;
use Closure;
use Generator;
use Throwable;
use WeakMap;

use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Packages;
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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry\Admissions;


class Encoder_Testing extends Encoders
{
   // * Metadata
   // # Reference alias to `Decoder_::$Pool`, bound once per worker (mirrors Encoder_).
   /** @var null|Request */
   private static mixed $Pool = null;
   // # Reference alias to `Decoder_::$Tainted`, bound once per worker (mirrors Encoder_).
   /** @var null|WeakMap<Request, true> */
   private static mixed $Tainted = null;
   /** @var null|Closure(Request): void */
   private static null|Closure $Scrub = null;
   /** @var null|Closure(Request): void */
   private static null|Closure $ScrubAll = null;
   // # Cached RequestEvents enum object IDs (mirrors Encoder_).
   private static int $receivedEvent = 0;
   private static int $handledEvent = 0;
   // # Reference alias to `Response::$deferrals`, bound once per worker (mirrors Encoder_).
   private static int $deferrals = 0;
   private static bool $bound = false;

   /** Alias `Decoder_::$Pool` and bind Request scrubbers once per worker process (mirrors Encoder_). */
   private static function bind (): void
   {
      self::$bound = true;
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
         static function & (): int {
            return Response::$deferrals;
         },
         null,
         Response::class
      );
      self::$deferrals = &$DeferralsRef();
      self::$Scrub = Closure::bind(
         static function (Request $Request): void {
            $Request->Session = null;
            $Request->sessioned = false;
            $Request->_files = [];
            $Request->hasFiles = false;
            $Request->Bodies = null;
            $Request->Cancellation = null;
            $Request->attributes = [];
            $Request->base = '';
            $Request->address = '';
            $Request->peer = '';
            $Request->port = 0;
            $Request->scheme = '';
            $Request->method = '';
            $Request->protocol = '';
            $Request->closeConnection = false;
         },
         null,
         Request::class
      );
      self::$ScrubAll = Closure::bind(
         static function (Request $Request): void {
            $Request->shed();
            $Request->Session = null;
            $Request->sessioned = false;
            $Request->_files = [];
            $Request->hasFiles = false;
            $Request->Bodies = null;
            $Request->Cancellation = null;
            $Request->attributes = [];
            $Request->base = '';
            $Request->address = '';
            $Request->peer = '';
            $Request->port = 0;
            $Request->scheme = '';
            $Request->method = '';
            $Request->protocol = '';
            $Request->closeConnection = false;
         },
         null,
         Request::class
      );
      self::$receivedEvent = spl_object_id(RequestEvents::Received);
      self::$handledEvent = spl_object_id(RequestEvents::Handled);
   }

   /**
    * Fetch cacheable HTTP/1.1 wire after admission middleware has run.
    */
   private static function replay (Request $Request): null|string
   {
      if (
         Cache::$entries === []
         || $Request->closeConnection
         || $Request->protocol !== 'HTTP/1.1'
         || $Request->URI === Server::$health
         || (Server::$metrics !== null && Exposition::match($Request->URI))
         || strncmp($Request->URI, Challenge::PREFIX, 28) === 0
      ) {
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
    * @param int<0,max>|null $length
    * @param-out int<0,max>|null $length
    */
   public static function encode (Packages $Packages, null|int &$length): string
   {
      /** @var TCPPackages $Packages */
      if (self::$bound === false) {
         self::bind();
      }
      $deferrals = self::$deferrals;
      $Request = Server::$Request;
      $Response = &Server::$Response;
      // ! Mirror production: hold the injected response by value, since the
      //   alias above is overwritten by a handler-returned replacement.
      $Injected = $Response;
      static $guarded = false;

      // @ Skip handler consumption while waiting for request body (chunked)
      if ($Request->Body->waiting) {
         return '';
      }

      // ? A JSON body that could not be decoded within the bodies share of the
      //   worker budget is refused before any handler decodes it
      //   (mirror of `Encoder_`)
      if ($Request->Body->length > 0 && $Request->stream === 0 && $Request->check() === false) {
         // ! Drop the refused body and head now: owed bytes may keep the
         //   connection open while they drain
         $Request->scrub();
         $Request->shed();
         $Packages->reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
         return '';
      }

      // @ Locale — negotiated BEFORE the route-cache fetch so cached wire
      //   bytes vary by language; the unconditional assign doubles as the
      //   per-request reset (mirrors Encoder_)
      if (Language::$roots !== []) {
         Language::$locale = isSet($Request->headers['accept-language'])
            ? Language::negotiate($Request->languages, $Request->exclusions)
            : Language::$source;
      }

      // @ Public event — request fully decoded (no Emission when unobserved)
      // ! Mirror production: the public gates read `demands` (a passive
      //   listener never switches the lifecycle on); core admission has its
      //   own gate.
      $Emitter = Emitter::$Instance;
      $receiving = isSet($Emitter->demands[self::$receivedEvent]);
      if ($Response->deferred || $Response->cacheable === false) {
         Exchange::release($Request);
      }
      // ! Mirror production: a core observer runs no user code before
      //   reset(), so its Exchange stays on the Request alias, unbound.
      $Exchange = null;
      if ($receiving === false) {
         if (Admissions::$admitting) {
            $Exchange = Admissions::open($Emitter, $Request);
         }
      }
      else {
         $Exchange = Admissions::open($Emitter, $Request);
         if ($Exchange === null) {
            $Exchange = new Exchange;
            Exchange::admit($Request, $Exchange);
         }

         Exchange::bind($Response, $Packages, $Request, $Exchange);
         try {
            $Response->guard();
         }
         finally {
            Exchange::capture($Response);
         }

         // ! Mirror production: protect the pre-reset singleton and invalidate
         //   older wire before Received can persist current-request output.
         if ($guarded === false) {
            Cache::flush();
            $guarded = true;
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
            // ! Mirror production: close the admitted token with the status
            //   the wire gets, which a later observer still reads.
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
            // ! The refused request's uploads, body and head go with it — its
            //   budget charge is already released
            if ($Request->hasFiles) {
               $Request->clean();
            }
            $Request->scrub();
            $Request->shed();
            // ?: An HTTP/2 stream: refuse that stream alone — the connection and
            //   its other streams live. Its HEADERS leave now, with the pending
            //   control frames: they are not flow-controlled
            $H2 = $Packages->decoded;
            if ($Request->stream !== 0 && $H2 instanceof Decoder_HTTP2) {
               $H2->deny($Request->stream, $refused ? 503 : 500);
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
            if ($Packages->decoded === $Request && $Request->stream === 0) {
               if ($escaped || self::$deferrals !== $deferrals) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
                  if ($Request->pinned === false) {
                     $Packages->decoded = null;
                  }
               }
               else if ($Request->pinned === false) {
                  $Packages->decoded = null;
                  if (
                     self::$Pool === null
                     && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
                  ) {
                     /** @var Closure(Request): void $Scrub */
                     $Scrub = self::$Scrub;
                     $Scrub($Request);
                     self::$Pool = $Request;
                  }
               }
            }
            $Packages->reject($refused
               ? "HTTP/1.1 503 Service Unavailable\r\n\r\n"
               : "HTTP/1.1 500 Internal Server Error\r\n\r\n");

            return '';
         }
      }

      // @ Instance new Router (per-test: each test defines different routes)
      Server::$Router = new Router;

      // @ Index-based dispatch: Request::decode() parsed & stripped the
      //   `X-Bootgly-Test` header and parked the index on SAPI. Install
      //   the handler at that exact slot (no FIFO pop) for order-
      //   independent tests. `null` → no-header fallback in SAPI::boot().
      $testIndex = SAPI::$testIndexHeader;
      SAPI::$testIndexHeader = null;
      // @ Reset SAPI
      try {
         SAPI::boot(reset: true, base: Server::class, key: 'response', testIndex: $testIndex);
      }
      catch (Throwable $Throwable) {
         if (self::$deferrals !== $deferrals && $Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Request->stream !== 0 && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         $Exchange?->finish(null);
         throw $Throwable;
      }

      // @ Get callbacks
      $Router   = Server::$Router;

      // ! Reset Response state and bind per-request context.
      try {
         $Response->reset($Packages, $Request);
      }
      catch (Throwable $Throwable) {
         if (self::$deferrals !== $deferrals && $Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Request->stream !== 0 && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         $Exchange?->finish(null);
         throw $Throwable;
      }
      $cacheWire = null;
      $CachedResponse = null;
      // ! Admission snapshot — production tells replay from post-$Next
      //   mutation the same way; without it this encoder would serve a stale
      //   representation to every case the suite runs through it.
      $admitted = [];
      $adopted = false;
      $handled = [];
      $mutated = false;
      $observed = isSet($Emitter->demands[self::$handledEvent]);
      $Middlewares = SAPI::$Middlewares;
      // ! Mirror production: a public Received listener mediates, a core
      //   observer alone does not.
      $mediated = $receiving
         || $Middlewares::class !== Middlewares::class
         || $Middlewares->count > 0
         || $observed;

      // ! Response
      // @
      try {
         // ?: Built-in health endpoint (K8s probes) — dispatched before the
         //   middleware pipeline (mirrors Encoder_)
         if (
            Server::$health !== null
            && $Request->URI === Server::$health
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
         // ?: Built-in ACME HTTP-01 responder (Auto-TLS) — mirrors Encoder_
         else if (
            strncmp($Request->URI, Challenge::PREFIX, 28) === 0
            && Challenges::collect() !== []
            && ($Request->method === 'GET' || $Request->method === 'HEAD')
         ) {
            Challenge::respond($Request, $Response);
         }
         // ?: Server-wide `OPTIONS *` (RFC 9112 §3.2.4 / RFC 9110 §9.3.7) — mirrors Encoder_
         else if ($Request->URI === '*' && $Request->method === 'OPTIONS') {
            $Response->Header->set('Allow', 'GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS');
            $Response->send('');
         }
         else {
            if ($mediated) {
               $Response->guard();
               if ($guarded === false) {
                  Cache::flush();
                  $guarded = true;
               }
            }
            else {
               $guarded = false;
            }

            $Result = $Middlewares->process($Request, $Response,
               function (object $Request, object $Res) use (
                  $Router,
                  $mediated,
                  &$cacheWire,
                  &$CachedResponse,
                  &$admitted,
                  &$handled,
               ): mixed {
                  // ?: Mirror production: every global middleware runs before
                  //   replay; route/group middleware routes never seed entries.
                  /** @var Request $Request */
                  /** @var Response $Res */
                  if ($mediated) {
                     $Res->guard();
                  }

                  $cacheWire = $mediated
                     ? null
                     : self::replay($Request);
                  if ($cacheWire !== null) {
                     $CachedResponse = $Res;
                     $admitted = Encoder_::capture($Res);
                     return $Res;
                  }

                  $Result = (SAPI::$Handler)($Request, $Res, $Router);

                  // ?: Handler returned a Response directly — short-circuit
                  if ($Result instanceof Response) {
                     if ($Result->cache !== 0) {
                        $handled = Encoder_::capture($Result);
                     }

                     return $Result;
                  }

                  // @ Resolve through the cache (handler may have yielded a Generator
                  //   of routes, or registered routes via direct $Router->route() calls)
                  $Routes = $Result instanceof Generator ? $Result : null;
                  foreach ($Router->routing($Routes) as $Responses) {
                     if ($Responses instanceof Response) {
                        $Res = $Responses;
                     }
                  }

                  /** @var Response $Res */
                  if ($Res->cache !== 0) {
                     $handled = Encoder_::capture($Res);
                  }

                  return $Res;
               }
            );

            if ($Result instanceof Response && $Result !== $Response) {
               // ! Mirror production: a detached deferred Response (a
               //   stand-in) answers no request and never becomes the
               //   persistent test worker's Response
               if ($Result->deferred && $Result->Request === null) {
                  unset($Response);
               }
               $Response = $Result;
            }
            if ($mediated) {
               $Response->guard();
            }

            // ! Same boundary as production: compare before the response tail.
            if ($handled !== []) {
               if ($handled !== Encoder_::capture($Response)) {
                  $mutated = true;
               }

            }
         }
      }
      catch (Throwable $Throwable) {
         $cacheWire = null;
         $CachedResponse = null;
         $admitted = [];
         // ! Break the static-Response alias: the Catcher builds a fresh,
         //   resource-less Response for THIS request only — writing it
         //   through the reference would strip the persistent test worker's
         //   bound Response of its loaded resources (mirrors Encoder_)
         // ? The Catcher can itself throw — degrade to a bare 500 instead of
         //   letting it escape (mirrors Encoder_; the tail below is no longer
         //   a `finally`, so nothing would swallow it).
         // ? A budget refusal (`defer()`) is the server's capacity, not an
         //   application error: answered unavailable, nothing reported
         $refused = $Throwable instanceof Refusal;
         try {
            $Errored = $refused
               ? Catcher::respond($Request, Server::$Response, code: 503)
               : Catcher::respond($Request, Server::$Response, $Throwable);
         }
         catch (Throwable) {
            $Errored = new Response(code: $refused ? 503 : 500, body: '');
         }
         unset($Response);
         $Response = $Errored;
      }

      // ---

      // ! Straight-line response tail, NOT a `finally` — mirrors Encoder_,
      //   where `finally` made the op_array untraceable by the tracing JIT
      //   (ZEND_FAST_CALL/ZEND_FAST_RET) and got it blacklisted. Kept
      //   structurally identical here so both encoders stay comparable.
      //   Equivalent because the `try` holds no function-level `return` (they
      //   live inside the admission closure) and the `catch` is total.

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
      //   mirrors Encoder_ (deterministic save; __destruct is GC-bound).
      if ($Request->sessioned) {
         try {
            $Request->Session?->save();
         }
         catch (Throwable $Throwable) {
            if ($Exchange?->finished) {
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Session',
                  'method' => $Request->method,
                  'URI' => explode('?', $Request->URI, 2)[0],
                  'peer' => $Request->peer,
               ]);
               if ($Request->hasFiles) {
                  $Request->clean();
               }
               $Request->scrub();
               if ($Request->stream === 0) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
               }
               else if ($Packages->decoded instanceof Decoder_HTTP2) {
                  $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
               }
               if ($Request->pinned === false) {
                  $Request->shed();
               }

               return '';
            }

            // ! Mirror production: before wire selection a Session backend
            //   failure is reversible. Drop every replay/admission snapshot
            //   and encode a fresh error without the unpersisted Session's
            //   Set-Cookie instead of escaping into the worker reactor.
            $cacheWire = null;
            $CachedResponse = null;
            $admitted = [];
            $adopted = false;
            $handled = [];
            $mutated = false;
            $observed = false;
            $mediated = false;

            try {
               $Errored = Catcher::respond($Request, Server::$Response, $Throwable);
            }
            catch (Throwable) {
               $Errored = new Response(code: 500, body: '');
            }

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

      // ?: Routing may have emitted through a cloned Response or SSE resource.
      if ($Exchange?->finished) {
         if ($Request->hasFiles) {
            $Request->clean();
         }
         $Request->scrub();
         if ($Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         if ($Request->pinned === false) {
            $Request->shed();
         }

         return '';
      }

      // ?: Mirror production selection across the active Response and sibling
      //   clone generation carried by the stable Exchange token.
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
         $Request->scrub();
         if ($Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         if ($Request->pinned === false) {
            $Request->shed();
         }

         return '';
      }

      // @ Remove dynamic Headers
      $Response->Header->preset('Date', null);

      // @ Connection management (RFC 9112 §9.3)
      if ($Request->closeConnection) {
         if ($Request->protocol === 'HTTP/1.1') {
            $Response->Header->set('Connection', 'close');
         }

         // @ Skip actual connection close in test mode to preserve
         // the test runner's single persistent TCP connection.
         // closeAfterWrite is tested via compliance test 4.10/4.16.
      }

      // @ Per-request file cleanup (replaces Request::__destruct)
      if ($Request->hasFiles) {
         $Request->clean();
      }

      // @ Events — request handled, response ready (guarded: zero-alloc when no listeners)
      // ! A handler/middleware may have registered Handled after admission.
      $handling = isSet($Emitter->demands[self::$handledEvent]);
      if ($handling) {
         if (
            $observed === false
            && $cacheWire !== null
            && $CachedResponse === $Response
         ) {
            Encoder_::adopt($Response, $cacheWire);
            $adopted = true;
         }

         $mediated = true;
         if ($guarded === false) {
            Cache::flush();
            $guarded = true;
         }
         // ! Guard before user event code can clone/defer this Response.
         $Response->guard();
         $before = Encoder_::capture($Response);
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
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Handled',
                  'method' => $Request->method,
                  'URI' => explode('?', $Request->URI, 2)[0],
                  'peer' => $Request->peer,
               ]);
            }
            else {
               // ! Mirror production: a pre-wire Handled failure is still
               //   reversible. Drop replay state and finish this request with
               //   a fresh 500 instead of escaping the test worker reactor.
               $cacheWire = null;
               $CachedResponse = null;
               $admitted = [];
               $adopted = false;
               $handled = [];
               $mutated = false;

               // ? A budget refusal (a listener's `defer()`) is the server's capacity,
               //   not an application error: answered unavailable, nothing reported
               $refused = $Throwable instanceof Refusal;
               try {
                  $Errored = $refused
                     ? Catcher::respond($Request, Server::$Response, code: 503)
                     : Catcher::respond($Request, Server::$Response, $Throwable);
               }
               catch (Throwable) {
                  $Errored = new Response(code: $refused ? 503 : 500, body: '');
               }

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

         if ($before !== Encoder_::capture($Response)) {
            $mutated = true;
         }
      }

      // ?: Handled can hand output to async work or emit it immediately.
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
         $Request->scrub();
         if ($Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         if ($Request->pinned === false) {
            $Request->shed();
         }

         return '';
      }

      // ?: A protocol switch (mirror of `Encoder_`)
      if ($Response->code === 101 && $Response->transfer($Packages, $Exchange)) {
         if (self::$deferrals !== $deferrals && $Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Request->stream !== 0 && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }

         return '';
      }

      // @ End of the synchronous request cycle (mirror of `Encoder_`).
      $Request->scrub();

      // ?: A post-middleware/event denial or replacement wins over replay.
      if (
         $cacheWire !== null
         && $CachedResponse === $Response
         && $Response->code === 200
         && $Request->closeConnection === false
      ) {
         $Header = $Response->Header;

         // ?: Nothing touched the admitted response after $Next.
         if ($admitted === Encoder_::capture($Response)) {
            $length = strlen($cacheWire);
            $Exchange?->finish($Response->code);
            if ($Packages->decoded === $Request && $Request->stream === 0) {
               if (self::$deferrals !== $deferrals) {
                  self::$Tainted ??= new WeakMap;
                  self::$Tainted[$Request] = true;
                  if ($Request->pinned === false) {
                     $Packages->decoded = null;
                  }
               }
               else if ($Request->pinned === false) {
                  $Packages->decoded = null;
                  if (
                     self::$Pool === null
                     && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
                  ) {
                     if ($Packages->Template === null) {
                        /** @var Closure(Request): void $Scrub */
                        $Scrub = self::$Scrub;
                        $Scrub($Request);
                     }
                     else {
                        /** @var Closure(Request): void $ScrubAll */
                        $ScrubAll = self::$ScrubAll;
                        $ScrubAll($Request);
                     }
                     self::$Pool = $Request;
                  }
               }
            }
            if ($Packages->Template === null) {
               $Request->shed();
            }
            return $cacheWire;
         }

         // @ Mutated after $Next — restore underneath the mutation unless the
         //   admission path already did.
         try {
            if ($adopted === false) {
               Encoder_::adopt($Response, $cacheWire);
            }
         }
         catch (Throwable $Throwable) {
            if (self::$deferrals !== $deferrals && $Request->stream === 0) {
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

         // ? Route response cache opt-in — only unmediated handler wire is shared.
         if ($Response->cache !== 0) {
            if ($mediated === false && $mutated === false) {
               $Response->stash($buffer);
            }
            else {
               $Response->cache = 0;
            }
         }
      }
      catch (Throwable $Throwable) {
         if (self::$deferrals !== $deferrals && $Request->stream === 0) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
         }
         else if ($Request->stream !== 0 && $Packages->decoded instanceof Decoder_HTTP2) {
            $_ = $Packages->decoded->Streams[$Request->stream] ?? null;
         }
         $Exchange?->finish(null);
         throw $Throwable;
      }

      $Exchange?->finish($Response->code);

      if ($Packages->decoded === $Request && $Request->stream === 0) {
         if (self::$deferrals !== $deferrals) {
            self::$Tainted ??= new WeakMap;
            self::$Tainted[$Request] = true;
            if ($Request->pinned === false) {
               $Packages->decoded = null;
            }
         }
         else if ($Request->pinned === false) {
            $Packages->decoded = null;
            if (
               self::$Pool === null
               && (self::$Tainted === null || isSet(self::$Tainted[$Request]) === false)
            ) {
               if ($Packages->Template === null) {
                  /** @var Closure(Request): void $Scrub */
                  $Scrub = self::$Scrub;
                  $Scrub($Request);
               }
               else {
                  /** @var Closure(Request): void $ScrubAll */
                  $ScrubAll = self::$ScrubAll;
                  $ScrubAll($Request);
               }
               self::$Pool = $Request;
            }
         }
      }

      // @ The head is no longer needed (mirror of `Encoder_`).
      if ($Packages->Template === null) {
         $Request->shed();
      }

      // :
      return $buffer;
   }
}
