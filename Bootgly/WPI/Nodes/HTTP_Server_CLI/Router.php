<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI;


use const T_FN;
use const T_FUNCTION;
use function array_fill;
use function array_fill_keys;
use function array_intersect;
use function array_keys;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_int;
use function is_object;
use function is_string;
use function ltrim;
use function max;
use function preg_match;
use function preg_quote;
use function rtrim;
use function serialize;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function substr_count;
use function token_get_all;
use function trim;
use Closure;
use Error;
use Generator;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\IO\FS\File;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Matcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Registration;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Registration\Kinds;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Route;


class Router
{
   // * Config
   // # Param constraint types → regex patterns (compile-time only)
   private const array PARAM_CONSTRAINTS = [
      'int'      => '[0-9]+',
      'alpha'    => '[a-zA-Z]+',
      'alphanum' => '[a-zA-Z0-9]+',
      'slug'     => '[a-zA-Z0-9_-]+',
      'uuid'     => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
   ];
   /**
    * Exact ASCII character-set equivalents of pure character-class built-in
    * constraints, validated via `strspn()` in the segment matcher without PCRE.
    *
    * @var array<string,string>
    */
   private const array PARAM_CHARSETS = [
      'int'      => '0123456789',
      'alpha'    => 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz',
      'alphanum' => '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz',
      'slug'     => '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_-',
   ];
   // # Middleware comparison
   /**
    * The largest PHP file, in bytes, whose declarations `tally()` counts: a
    * closure declared in a larger one is another one.
    */
   private const int SOURCE_LIMIT = 262144;

   // * Data
   // # Status
   protected bool $active;
   // # Middleware
   /** @var array<Middleware> */
   private array $Middlewares = [];
   /** @var array<Middleware> Root-scope middlewares accumulated for the unmatched-route `404` dispatcher. */
   private array $RootMiddlewares = [];
   // # Cache
   /** @var array<string,array<string,Closure|string>> */
   private array $staticCache = [];
   /**
    * Root routes use one method-keyed lookup instead of the two-dimensional
    * static table. Values are either an ordinary dispatcher or the immutable
    * body registered through serve().
    *
    * @var array<string,Closure|string>
    */
   private array $RootCache = [];
   /**
    * Fast flag — set true iff at least one method-agnostic static route exists.
    * Lets `resolve()` skip the `staticCache[''][$url]` lookup entirely on the
    * hot path when no agnostic routes were registered (common case).
    */
   private bool $hasAgnosticStatic = false;
   /** @var array<string,array<int,array<array{type:string,pattern:string,prefix:null|string,prefixLength:int,methods:array<string>,methodsMap:array<string,true>,paramNames:array<string>,paramCharsets:array<int,string>,fixedSegments:array<int,string>,paramIndices:array<int>,duplicateParams:array<string,bool>,dispatcher:Closure}>>> */
   private array $dynamicCache = [];
   /** Fast flag — set true iff any dynamic route was registered. */
   private bool $hasDynamic = false;
   private null|Closure $CatchAllCache = null;
   /** What answers a request no route matched: `404` behind the middlewares intercepted on the root scope. */
   private null|Closure $Miss = null;
   /** @var array<array{prefix:string,handler:callable,methods:array<string>,Middlewares:array<Middleware>,stream:bool}> */
   private array $pendingGroups = [];
   private null|string $groupPrefix = null;
   /** @var null|array<string> Active group methods; an empty list is method-agnostic. */
   private null|array $groupMethods = null;
   /** Whether the active group opts children into HTTP/2 request streaming. */
   private bool $groupStream = false;
   /** @var array<string,bool> Root route streaming flags keyed by method, cleared on warm. */
   private array $streamedRoot = [];
   /** @var array<string,array<string,bool>> Static route streaming flags keyed by method then path, cleared on warm. */
   private array $streamedStatic = [];
   /**
    * Dynamic route streaming descriptors in `dynamicCache` bucket order, cleared on warm.
    *
    * @var array<string,array<int,array<int,array{
    *    methods: array<int,string>,
    *    prefix: null|string,
    *    prefixLength: int,
    *    regex: null|string,
    *    stream: bool
    * }>>>
    */
   private array $streamedDynamic = [];
   /** Whether the catch-all (`/*`) route opted into HTTP/2 request streaming. */
   private bool $streamedCatchAll = false;
   /** Fast flag — set true iff any registration requested `stream: true`. */
   private bool $hasStreamed = false;

   /**
    * Whether the route cache has been warmed (all routes registered).
    *
    * Plain public property (no getter hook) — read every request on the hot path.
    * Written internally when warming finishes.
    */
   public bool $cached = false;
   /**
    * @internal Router instance currently undergoing speculative startup warm-up
    * in `HTTP_Server_CLI::wire()`: suppresses `resolve()` inside `routing()` so
    * `yield from $Router->routing()` warms without invoking `/` or `/*` handlers.
    */
   public static null|self $Warming = null;
   /**
    * Re-entrancy guard tracking whether the outer speculative `warm()` call
    * owns rollback for `self::$Warming`.
    */
   private static bool $warming = false;

   // * Metadata
   public Route $Route;
   /**
    * Compiled matcher for routes opted into HTTP/2 request-body streaming
    * (`route(..., stream: true)`), built when the Router warms; `null` when
    * no route streams so buffered HTTP/2 keeps a single null check.
    */
   public private(set) null|Matcher $Streamed = null;
   /**
    * Whether this Router already holds registered routes or pending groups
    * (or is warm), allowing `HTTP_Server_CLI` to auto-wire and auto-warm
    * direct `$Router->route(...)` setups before the first connection.
    */
   public bool $populated {
      get => $this->cached || $this->Routes !== [] || $this->pendingGroups !== [];
   }
   /**
    * The routes this Router stored, one row per registration, in registration
    * order — a registration log, complete once `$cached` is true.
    *
    * A group, a registration made while the Router is paused or after the
    * warm-up, and one that threw leave no row. A path registered twice keeps
    * both rows: the later static or catch-all registration is the one
    * dispatched, the earlier dynamic one.
    *
    * The log holds one attempt: the server rewinds a cold Router before each
    * run of the request handler, so a route set that runs again registers
    * from the start, and a warm-up that throws puts the list and the dispatch
    * tables back as it found them — see `rewind()`.
    *
    * Written where a route is stored and read nowhere on the request path.
    *
    * @var array<int,Registration>
    */
   public private(set) array $Routes = [];
   // # Route list
   /**
    * Equal method lists of the route list, stored once and shared by the rows
    * that carry them — a warm-up table, released when the warm-up ends.
    *
    * @var array<string,array<int,string>>
    */
   private array $methodLists = [];
   /**
    * Equal parameter lists of the route list, shared the same way.
    *
    * @var array<string,array<int,array{name:string,constraint:null|string,pattern:string}>>
    */
   private array $parameterLists = [];
   /**
    * How many functions and closures each PHP file declares per line, read
    * when a closure in a Middleware is compared during the warm-up.
    *
    * @var array<string,array<int,int>>
    */
   private array $declarations = [];
   // # Attempt
   /**
    * What the Router held before its first registration attempt — a copy
    * `rewind()` takes, dropped when the warm-up ends.
    */
   private null|self $Baseline = null;
   /**
    * Whether a new attempt began and has stored nothing yet: the first
    * registration it stores puts `$Baseline` back before it.
    */
   private bool $stale = false;
   /**
    * Whether the attempt has not called `intercept()` yet: its first one
    * starts from the Middlewares of `$Baseline`.
    */
   private bool $fresh = false;
   /**
    * The intercepted Middlewares each registration was stored with, by
    * methods and path, one entry per stored registration of that pair in an
    * attempt — kept between `rewind()` and the warm-up, which registers on
    * its own (null).
    *
    * @var null|array<string,array<int,array<Middleware>>>
    */
   private null|array $Trail = null;
   /**
    * The last turn the attempt stored of each methods and path pair.
    *
    * @var array<string,int>
    */
   private array $turns = [];


   public function __construct ()
   {
      // * Data
      $this->active = true;

      // * Metadata
      $this->Route = new Route;
   }

   /**
    * Load the router from its folder and return the request handler.
    *
    * Reads the router index (`router.index.php`) inside `$path` — a manifest of route set
    * names. Each name resolves to `routes/<Name>.routes.php`, a generator-closure
    * `(Request, Response, Router): Generator`. A single set is returned directly; multiple
    * sets are composed (`yield from` each) into one handler. Pass the result to
    * `->on(Events::RequestReceived, ...)`.
    *
    * The folder is the router home — reserved for future `router.Config.php` defaults.
    *
    * @param string $path The router folder path.
    */
   public function load (string $path): Closure
   {
      // ? Normalize router folder path
      $path = rtrim($path, '/');

      // @ (future) router.Config.php — customize Router defaults
      //   $Config = new File("$path/router.Config.php"); apply if present.

      // @ Read router index (manifest of route set names)
      $Index = new File("$path/router.index.php");
      // ? Index must exist
      if ($Index->exists === false) {
         throw new InvalidArgumentException("Router index not found: $path/router.index.php");
      }
      $names = require $Index->file;
      // ? Index must return a non-empty list of route set names
      if (is_array($names) === false || $names === []) {
         throw new InvalidArgumentException('router.index.php must return a non-empty array of route set names.');
      }

      // @ Resolve each name to its route set closure
      $Sets = [];
      foreach ($names as $name) {
         // ? Each name must be a string
         if (is_string($name) === false) {
            throw new InvalidArgumentException('router.index.php must return an array of route set name strings.');
         }

         $Set = new File("$path/routes/$name.routes.php");
         // ? Set file must exist
         if ($Set->exists === false) {
            throw new InvalidArgumentException("Route set not found: $path/routes/$name.routes.php");
         }
         $Handler = require $Set->file;
         // ? Set must be a generator-closure
         if ($Handler instanceof Closure === false) {
            throw new InvalidArgumentException("Route set '$name' must return a Closure (Request, Response, Router): Generator.");
         }
         $Sets[] = $Handler;
      }

      // ? Single set — return it directly (no compose overhead)
      if (count($Sets) === 1) {
         return $Sets[0];
      }

      // : Compose multiple sets into one handler
      return static function (Request $Request, Response $Response, Router $Router) use ($Sets): Generator {
         foreach ($Sets as $Set) {
            yield from $Set($Request, $Response, $Router);
         }
      };
   }

   public function pause (): void
   {
      $this->active = false;
   }
   public function continue (): void
   {
      $this->active = true;
   }

   // # Middleware
   /**
    * Register Middlewares for the current route group.
    *
    * A warm Router ignores the call, as it ignores `route()`: no route is
    * registered after the warm-up for them to apply to.
    */
   public function intercept (Middleware ...$Middlewares): void
   {
      // ? Cache already warmed — a handler that runs again registers nothing
      if ($this->cached) {
         return;
      }
      // ? First intercept() of a new attempt: its Middlewares start from the
      //   mark, not on top of the ones the last attempt intercepted
      if ($this->fresh && $this->Baseline !== null) {
         $this->fresh = false;
         $this->Middlewares = $this->Baseline->Middlewares;
         $this->RootMiddlewares = $this->Baseline->RootMiddlewares;
      }

      $root = $this->groupPrefix === null;
      foreach ($Middlewares as $Middleware) {
         $this->Middlewares[] = $Middleware;
         if ($root) {
            $this->RootMiddlewares[] = $Middleware;
         }
      }
   }
   /**
    * Build the dispatcher Closure for a route (built once at cache time).
    *
    * - No-middleware case: returns the bound handler directly (zero wrapper frame).
    * - With middlewares: returns the folded onion pipeline closure.
    *
    * The post-call `WPI->Response` swap (only needed when a handler returns a
    * NEW Response instance — rare in practice) is decided by `complete()`,
    * which `resolve()` calls for it.
    *
    * @param array<Middleware> $Middlewares
    */
   private function dispatch (callable $handler, array $Middlewares): Closure
   {
      // ? No middleware — return handler directly, no wrapper frame
      if ($Middlewares === []) {
         return $handler instanceof Closure
            ? $handler
            : Closure::fromCallable($handler);
      }

      // @ Innermost: handler wrapper that normalizes return to Response
      $invokable = function (object $Request, object $Response) use ($handler): object {
         $Result = $handler($Request, $Response);
         return $Result instanceof Response ? $Result : $Response;
      };
      // @ Fold right over Middlewares — every frame but the outermost
      for ($i = count($Middlewares) - 1; $i > 0; $i--) {
         $Middleware = $Middlewares[$i];
         $next = $invokable;
         $invokable = function (object $Request, object $Response) use ($Middleware, $next): object {
            return $Middleware->process($Request, $Response, $next);
         };
      }

      // @ Outermost frame: the call the fold would emit for index 0, plus the
      //   route's chain published on the Route for the duration of the
      //   dispatch. It must exist BEFORE the first process() runs — a
      //   middleware may defer() ahead of $next, and the deferred clone
      //   copies the Route right then — and be gone once the onion returned
      //   or threw, so neither a later middleware-free route nor a global
      //   middleware deferring ahead of routing inherits a stale chain.
      // ! No finally: FAST_CALL/FAST_RET defeats the tracing JIT (see
      //   Encoder_::encode). A catch region costs nothing until a throw.
      //   Indicative measurement (2026-08-27, 3e6 calls, best-of-5,
      //   interleaved A/B on a machine under concurrent test load — not
      //   idle): middleware-free dispatch unchanged; one-middleware dispatch
      //   +~22 ns tracing / +~34 ns JIT-off, all of it in the two property
      //   writes.
      $Middleware = $Middlewares[0];
      $next = $invokable;

      return function (object $Request, object $Response) use ($Middleware, $next, $Middlewares): object {
         $Route = $this->Route;
         $Route->Middlewares = $Middlewares;
         try {
            $Result = $Middleware->process($Request, $Response, $next);
         }
         catch (Throwable $Throwable) {
            $Route->Middlewares = [];
            throw $Throwable;
         }
         $Route->Middlewares = [];

         return $Result;
      };
   }

   // # Cache
   /**
    * Flatten pending group routes into static/dynamic cache.
    * Calls each group handler to discover nested routes and caches them
    * with fully-qualified paths (e.g. /admin/dashboard).
    */
   private function flatten (): void
   {
      while ($this->pendingGroups !== []) {
         $groups = $this->pendingGroups;
         $this->pendingGroups = [];

         foreach ($groups as $group) {
            // ! Save state
            $SavedMiddlewares = $this->Middlewares;
            $savedPrefix = $this->groupPrefix;
            $savedMethods = $this->groupMethods;
            $savedStream = $this->groupStream;

            // ! Set group context
            $this->Middlewares = $group['Middlewares'];
            $this->groupPrefix = $group['prefix'];
            $this->groupMethods = $group['methods'];
            $this->groupStream = $group['stream'];

            try {
               // @ Call group handler to register nested routes
               $Handler = $group['handler'];
               if ($Handler instanceof Closure) {
                  $Handler = @$Handler->bindTo($this->Route, $this->Route) ?? $Handler;
               }
               /** @var Generator|mixed $NestedRoutes */
               $NestedRoutes = $Handler();

               // @ Iterate Generator: each yield calls route() → cache()
               //   (handlers that register via direct $Router->route() calls — without
               //    yielding — have already executed by the time $Handler() returned)
               if ($NestedRoutes instanceof Generator) {
                  foreach ($NestedRoutes as $_) {
                     // intentional drain
                  }
               }
            }
            finally {
               // ! Restore state even when nested registration fails.
               $this->Middlewares = $SavedMiddlewares;
               $this->groupPrefix = $savedPrefix;
               $this->groupMethods = $savedMethods;
               $this->groupStream = $savedStream;
            }
         }
      }
   }
   private function complete (mixed $Result, Response $Response): Response
   {
      if ($Result instanceof Response) {
         if ($Result !== $Response) {
            // ? A detached deferred Response — the stand-in a resource kept
            //   past its deferred job answers for — answers no request: it is
            //   never adopted as the worker's Response (see Encoder_::encode())
            if ($Result->deferred === false || $Result->Request !== null) {
               $WPI = WPI;
               $WPI->Response = $Result;
            }

            return $Result;
         }

         return $Response;
      }

      return $Response;
   }
   /**
    * Resolve the current request from the route cache.
    *
    * On a warm Router it first empties the Route's `Params`, so no entry the
    * previous request left there reaches this one.
    *
    * @return Response|false|null null = cache miss (no catch-all), false = router paused, Response = matched
    */
   public function resolve (): Response|false|null
   {
      // ! Per-request Route state — the Router keeps one Route, one Params
      //   map, for the worker's life. Nothing the last request left there
      //   reaches this one: a dynamic match's params, an entry a handler
      //   wrote (by assignment, by appending through the by-reference read,
      //   through a reference) or a key a read inserted; static and
      //   catch-all matches dispatch from the cache without touching the
      //   map. Unconditional, because a handler's write raises no flag;
      //   ahead of the paused return, so a paused Router holds no request's
      //   params. A cold Router keeps the map: its pending groups still read
      //   the constraint regexes pre-set there when warm() flattens them.
      $Route = $this->Route;
      if ($this->cached) {
         $Route->Params->set([]);
      }

      if ($this->active === false) {
         return false;
      }

      $WPI = WPI;
      $Request = $WPI->Request;
      $URI = $Request->URI;
      $method = $Request->method;
      $Response = $WPI->Response;

      // ! One URL property-hook read per request — the hook memoizes _URL,
      //   but each read still pays the hook frame. The bare `/` skips it.
      // ! The root is decided from the normalized path, never the raw
      //   target: `/?a=1`, `/?` and `//` are the root too (URL drops the
      //   query and the trailing slashes), and its path is always '/'.
      $URL = $URI === '/' ? '' : $Request->URL;
      $Route->path = $URL === '' ? '/' : $URL;

      // 1. Static route lookup — O(1)
      //    RFC 9110 §9.3.2: on HEAD, match explicit HEAD first; otherwise
      //    resolve identically to GET (explicit GET before method-less).
      if ($URL === '') {
         $Dispatcher = $this->RootCache[$method] ?? null;
         if ($Dispatcher === null) {
            if ($method === 'HEAD') {
               $Dispatcher = $this->RootCache['GET'] ?? $this->RootCache[''] ?? null;
            }
            else {
               $Dispatcher = $this->RootCache[''] ?? null;
            }
         }
         if ($Dispatcher !== null) {
            // @ serve(): immutable body, copied into this request's Response.
            // ! A subtype or a status changed by admission middleware must
            //   retain Response::__invoke() semantics instead of bypassing it.
            if (is_string($Dispatcher)) {
               if ($Response::class !== Response::class || $Response->code !== 200) {
                  return $Response(body: $Dispatcher);
               }

               $Response->Body->raw = $Dispatcher;
               return $Response;
            }

            $Result = $Dispatcher($Request, $Response);
            if ($Result === $Response) {
               return $Response;
            }
            // ? A NEW Response — rare: complete() decides its adoption
            if ($Result instanceof Response) {
               return $this->complete($Result, $Response);
            }
            return $Response;
         }
      }
      else {
         $Dispatcher = $this->staticCache[$method][$URL] ?? null;
         if ($Dispatcher === null) {
            if ($method === 'HEAD') {
               $Dispatcher = $this->staticCache['GET'][$URL] ?? $this->staticCache[''][$URL] ?? null;
            }
            else {
               $Dispatcher = $this->staticCache[''][$URL] ?? null;
            }
         }

         if ($Dispatcher !== null) {
            // @ serve(): immutable body, copied into this request's Response.
            // ! See the root path above for the subtype/status guard.
            if (is_string($Dispatcher)) {
               if ($Response::class !== Response::class || $Response->code !== 200) {
                  return $Response(body: $Dispatcher);
               }

               $Response->Body->raw = $Dispatcher;
               return $Response;
            }

            $Result = $Dispatcher($Request, $Response);
            if ($Result === $Response) {
               return $Response;
            }

            // ? A NEW Response — rare: complete() decides its adoption
            if ($Result instanceof Response) {
               return $this->complete($Result, $Response);
            }

            return $Response;
         }
      }

      // 2. Dynamic route lookup — skip entirely when no dynamic routes registered
      //    ($URL is '' when '/' had no static match — no dynamic route can match
      //    the root, and strpos() with offset 1 would throw on an empty haystack)
      if ($this->hasDynamic && $URL !== '') {
         $slashPos = strpos($URL, '/', 1);
         $firstSegment = $slashPos !== false ? substr($URL, 1, $slashPos - 1) : substr($URL, 1);
         $segCount = substr_count($URL, '/');
         /** @var array<string>|null $segments */
         $segments = null;
         $isHead = $method === 'HEAD';
         /** @var null|array{0:Closure,1:array<string,string|array<int,string>>} $headFallback */
         $headFallback = null;

         for ($bucketIdx = 0; $bucketIdx < 2; $bucketIdx++) {
            $segBucket = $bucketIdx === 0
               ? ($this->dynamicCache[$firstSegment] ?? null)
               : ($this->dynamicCache[''] ?? null);

            if ($segBucket === null) {
               continue;
            }

            // @ Check exact segment-count bucket, then catch-all bucket (key 0)
            for ($scIdx = 0; $scIdx < 2; $scIdx++) {
               $bucket = $scIdx === 0
                  ? ($segBucket[$segCount] ?? null)
                  : ($segBucket[0] ?? null);

               if ($bucket === null) {
                  continue;
               }

               foreach ($bucket as $entry) {
                  // @ Method check (RFC 9110 §9.3.2: on HEAD, dedicated HEAD routes
                  //   without GET override any pending GET/method-less fallback; routes
                  //   declaring both GET and HEAD follow GET scan order when a prior
                  //   fallback already matched)
                  $fallback = false;
                  $methodsMap = $entry['methodsMap'];
                  if ($isHead) {
                     if ($methodsMap === [] || isSet($methodsMap['HEAD']) === false) {
                        if (
                           $headFallback === null
                           && ($methodsMap === [] || isSet($methodsMap['GET']))
                        ) {
                           $fallback = true;
                        }
                        else {
                           continue;
                        }
                     }
                     else if ($headFallback !== null && isSet($methodsMap['GET'])) {
                        continue;
                     }
                  }
                  else if ($methodsMap !== [] && isSet($methodsMap[$method]) === false) {
                     continue;
                  }

                  /** @var array<string,string|array<int,string>> $pv */
                  $pv = [];
                  if ($entry['type'] === 'simple') {
                     // @ Zero-allocation 2-segment `/<fixed>/:<param>` fast path
                     //   using the already-computed `$slashPos` (no `explode()`).
                     if (
                        $segCount === 2
                        && $slashPos !== false
                        && $entry['fixedSegments'] === []
                        && count($entry['paramIndices']) === 1
                        && $entry['paramIndices'][0] === 2
                     ) {
                        $value = substr($URL, $slashPos + 1);
                        if ($value === '') {
                           continue;
                        }
                        $charset = $entry['paramCharsets'][0] ?? null;
                        if ($charset !== null && strspn($value, $charset) !== strlen($value)) {
                           continue;
                        }
                        $pv = [$entry['paramNames'][0] => $value];
                     }
                     else {
                        // @ Segment-based matching (no regex)
                        if ($entry['fixedSegments'] !== []) {
                           if ($segments === null) {
                              $segments = explode('/', $URL);
                           }

                           $match = true;
                           foreach ($entry['fixedSegments'] as $pos => $expected) {
                              if ($segments[$pos] !== $expected) {
                                 $match = false;
                                 break;
                              }
                           }

                           if (!$match) {
                              continue;
                           }
                        }

                        // @ Direct param extraction via batch set
                        if ($segments === null) {
                           $segments = explode('/', $URL);
                        }

                        $paramCharsets = $entry['paramCharsets'];
                        $match = true;
                        foreach ($entry['paramIndices'] as $i => $segIdx) {
                           $value = $segments[$segIdx];
                           // ? Regex parity: a param is ([^\/]+) — it never
                           //   matches an empty segment (e.g. `/users//x`)
                           if ($value === '') {
                              $match = false;
                              break;
                           }
                           if (isSet($paramCharsets[$i]) && strspn($value, $paramCharsets[$i]) !== strlen($value)) {
                              $match = false;
                              break;
                           }
                           $pv[$entry['paramNames'][$i]] = $value;
                        }
                        if (!$match) {
                           continue;
                        }
                     }
                  }
                  else if ($entry['prefix'] !== null) {
                     // @ Literal-prefix catch-all fast path (regex parity without PCRE)
                     $prefix = $entry['prefix'];
                     $prefixLength = $entry['prefixLength'];
                     if (strlen($URL) <= $prefixLength || str_starts_with($URL, $prefix) === false) {
                        continue;
                     }
                     $tail = substr($URL, $prefixLength);
                     if (str_contains($tail, "\n")) {
                        continue;
                     }

                     $pv = [$entry['paramNames'][0] => $tail];
                  }
                  else {
                     // @ Complex route: regex matching
                     if (!preg_match($entry['pattern'], $URL, $matches)) {
                        continue;
                     }

                     // @ Batch param extraction — accumulate locally
                     //   (duplicates as arrays) and install with one set()
                     //   instead of magic get/set frames per capture
                     $duplicateParams = $entry['duplicateParams'];
                     foreach ($entry['paramNames'] as $i => $paramName) {
                        if (isset($duplicateParams[$paramName])) {
                           if (isset($pv[$paramName])) {
                              /** @var array<int,string> $list */
                              $list = $pv[$paramName];
                              $list[] = $matches[$i + 1];
                              $pv[$paramName] = $list;
                           }
                           else {
                              $pv[$paramName] = [$matches[$i + 1]];
                           }
                        }
                        else {
                           $pv[$paramName] = $matches[$i + 1];
                        }
                     }
                  }

                  if ($fallback) {
                     $headFallback = [$entry['dispatcher'], $pv];
                     continue;
                  }

                  $Route = $this->Route;
                  $Route->path = $URL;
                  $Route->Params->set($pv);

                  $Result = ($entry['dispatcher'])($Request, $Response);
                  if ($Result === $Response) {
                     return $Response;
                  }

                  return $this->complete($Result, $Response);
               }
            }
         }

         if ($headFallback !== null) {
            $Route = $this->Route;
            $Route->path = $URL;
            $Route->Params->set($headFallback[1]);

            return $this->complete(($headFallback[0])($Request, $Response), $Response);
         }
      }

      // 3. Catch-all fallback
      if ($this->CatchAllCache !== null) {
         // ! Security: DO NOT promote attacker-controlled miss URLs into
         //   `staticCache['']` — `catchAllCache` is already O(1), so
         //   promotion adds no perf benefit while allowing an
         //   unauthenticated client to grow the static cache by one
         //   entry per unique miss URL (bounded memory DoS until the
         //   worker is recycled). Serve directly from `catchAllCache`.
         return $this->complete(($this->CatchAllCache)($Request, $Response), $Response);
      }

      return null;
   }
   /**
    * Populate route cache tables (called once per route definition).
    *
    * @param null|string|array<string> $methods
    * @param array<Middleware> $Middlewares
    * @param null|array<array-key,mixed> $cacheConfig User-supplied cache
    *        options — kept loosely typed so the registration-time guards
    *        below stay meaningful (documented shape: `array{TTL: int}`).
    */
   private function cache (
      string $route,
      callable $handler,
      null|string|array $methods,
      array $Middlewares,
      null|array $cacheConfig = null,
      null|string $directBody = null,
      null|bool $stream = null
   ): void {
      // ! Streamed request-body opt-in: `serve()` returns an immutable body
      //   and never streams; omitted `stream` inherits the active group.
      $effectiveStream = $directBody === null && ($stream ?? $this->groupStream);
      if ($effectiveStream && $cacheConfig !== null) {
         throw new InvalidArgumentException(
            'A streamed route (`stream: true`) cannot use the route response cache (`cache:`).'
         );
      }

      $normalizedRoute = ($route === '/' ? '' : rtrim($route, '/'));

      // @ Prepend group prefix when flattening nested routes
      if ($this->groupPrefix !== null) {
         // ? Nested routes MUST be relative: a leading '/' would register the
         //   route at the top level (silently bypassing the group prefix)
         //   instead of under the group. Fail loud at registration time.
         //   (Replaces the legacy route() guard removed with the old matcher.)
         if ($route !== '' && $route[0] === '/') {
            throw new InvalidArgumentException('Nested route path must be relative!');
         }

         if ($normalizedRoute !== '') {
            $normalizedRoute = "{$this->groupPrefix}/{$normalizedRoute}";
         }
      }

      // ! A methodless child inherits the active group. Explicit child methods
      //   may only narrow a restrictive parent; a disjoint declaration is a
      //   registration error instead of silently broadening either policy.
      $methodsList = $methods === null ? [] : (array) $methods;
      $methodAgnostic = $methods === null;
      if ($this->groupMethods !== null) {
         if ($methods === null) {
            $methodsList = $this->groupMethods;
            $methodAgnostic = $methodsList === [];
         }
         else if ($this->groupMethods !== []) {
            $methodsList = array_values(array_intersect($this->groupMethods, $methodsList));
            if ($methodsList === []) {
               throw new InvalidArgumentException(
                  'Nested route methods must intersect with parent route-group methods!'
               );
            }
         }
      }

      // @ Intercepted Middlewares of this registration
      $Intercepted = $this->Middlewares;
      $trail = null;
      $turn = 0;
      if ($this->Trail !== null) {
         $trail = implode(',', $methodsList) . " $normalizedRoute";
         $turn = ($this->turns[$trail] ?? -1) + 1;

         // ? A registration an earlier attempt made too: the Middlewares this
         //   attempt intercepted itself up to here, plus the ones it was
         //   stored with then that this attempt did not intercept — never
         //   fewer than either, so a Middleware one run intercepts and
         //   another skips keeps the route behind it
         if (isSet($this->Trail[$trail][$turn])) {
            $Own = $this->Middlewares;
            if ($this->fresh && $this->Baseline !== null) {
               $Own = $this->Baseline->Middlewares;
            }

            $Intercepted = $this->merge($this->Trail[$trail][$turn], $Own);
         }
      }

      $MergedMiddlewares = [...$Intercepted, ...$Middlewares];

      // @ Pre-bind Closure to Route — gives handlers `$this->Params` access
      //   and (empirically) keeps Closure call path on JIT-friendly fast track
      //   per PHP 8.4 benchmarks.
      // ? A `static function` handler cannot be bound, by language rule, and
      //   that is a supported shape — every PoC and most E2E routes use it,
      //   trading `$this->Params` for an explicit parameter. The refusal is
      //   the expected answer and `?? $handler` is what handles it, so the
      //   diagnostic is suppressed at the call rather than left to warn on
      //   every such registration.
      /** @var callable $boundHandler */
      $boundHandler = ($handler instanceof Closure)
         ? @$handler->bindTo($this->Route, $this->Route) ?? $handler
         : $handler;

      // @ Route response cache opt-in: stamp the TTL on the Response before
      //   the handler runs — the encoder (or defer()) consumes it to store the
      //   built wire bytes. Cache replay skips the handler, so any route/group
      //   middleware makes the route ineligible: those admission and response
      //   policies must execute on every request. Middleware-free routes keep
      //   the wrapper-only fast path.
      $cacheOptions = null;
      if ($cacheConfig !== null) {
         // ? Fail loud at registration time — runtime pays nothing for it
         foreach ($cacheConfig as $option => $_) {
            if ($option !== 'TTL') {
               throw new InvalidArgumentException(
                  "Unknown route cache option '{$option}'. Valid options: TTL."
               );
            }
         }

         $cacheTTL = $cacheConfig['TTL'] ?? null;

         if (is_int($cacheTTL) === false || $cacheTTL <= 0) {
            throw new InvalidArgumentException(
               "Route cache config requires a positive integer 'TTL' (seconds)."
            );
         }

         // ! Validated above: exactly ['TTL' => positive int] — the route
         //   list records the caller's own array.
         /** @var array{TTL:int} $cacheConfig */
         $cacheOptions = $cacheConfig;

         if ($MergedMiddlewares === []) {
            $Inner = $boundHandler;
            $boundHandler = static function (object $Request, object $Response) use ($Inner, $cacheTTL): mixed {
               if ($Response instanceof Response) {
                  $Response->cache = $cacheTTL;
               }

               return $Inner($Request, $Response);
            };
         }
      }

      // ! What the route list records as the handler: the callable as it was
      //   registered — serve() has none, its row carries the body instead.
      //   (PHP has no callable property type: a callable is a Closure or an
      //   invokable object, a [target, method] pair or a function name.)
      $registered = null;
      if ($directBody === null && (is_object($handler) || is_array($handler) || is_string($handler))) {
         $registered = $handler;
      }

      // @ Catch-all route — store dispatcher closure directly (O(1) callable)
      if ($normalizedRoute === '/*') {
         $this->rebase();
         $this->trace($trail, $turn, $Intercepted);
         $this->CatchAllCache = $this->dispatch($boundHandler, $MergedMiddlewares);
         $this->streamedCatchAll = $effectiveStream;
         if ($effectiveStream) {
            $this->hasStreamed = true;
         }
         // @ Route list row — the single slot is tested against no method
         $this->Routes[] = new Registration(
            path: $normalizedRoute,
            methods: null,
            handler: $registered,
            body: $directBody,
            Middlewares: $MergedMiddlewares,
            parameters: [],
            cache: $cacheOptions,
            Kind: Kinds::CatchAll,
            stream: $effectiveStream
         );
         return;
      }

      // @ Dynamic route (has :param)
      if (strpos($route, ':') !== false) {
         // @ Group route (catch-all :*) — store for flattening during warmup
         if (strpos($route, ':*') !== false) {
            $prefix = rtrim(explode(':*', $normalizedRoute)[0], '/');

            $this->rebase();
            $this->trace($trail, $turn, $Intercepted);
            $this->pendingGroups[] = [
               'prefix' => $prefix,
               'handler' => $handler,
               'methods' => $methodsList,
               'Middlewares' => $MergedMiddlewares,
               'stream' => $effectiveStream,
            ];
            return;
         }

         // @ Build regex pattern and extract param names + positions
         $parts = explode('/', ltrim($normalizedRoute, '/'));
         /** @var array<string> $regexParts */
         $regexParts = [];
         /** @var array<string> $paramNames */
         $paramNames = [];
         /** @var array<int,string> $paramCharsets */
         $paramCharsets = [];
         /** @var array<string,int> $paramCounts Track duplicate param names */
         $paramCounts = [];
         /** @var array<int,array{name:string,constraint:null|string,pattern:string}> $parameters Route list: one entry per param */
         $parameters = [];
         // ! Classification input: literal segments never require regex — only
         //   catch-alls, constraints, inline regexes and pre-set Params regexes
         //   do. (The old classifier re-scanned $regexParts for '([^\/]+)'
         //   equality, so any literal — e.g. `/users/:id` — was misclassified
         //   complex and paid preg_match() + $matches per request.)
         $needsRegex = false;
         $isTrailingCatchAll = false;

         foreach ($parts as $index => $part) {
            if (isset($part[0]) && $part[0] === ':') {
               $paramName = trim($part, ':');

               $constraint = null;

               // @ Check for catch-all modifier: :paramName* → capture rest of URL
               $isCatchAll = false;
               if (str_ends_with($paramName, '*')) {
                  $paramName = substr($paramName, 0, -1);
                  $isCatchAll = true;

                  if ($index !== count($parts) - 1) {
                     throw new InvalidArgumentException(
                        "Catch-all param ':$paramName*' must be the last path segment."
                     );
                  }
               }

               if ($isCatchAll) {
                  $paramPattern = '.+';
                  $regexParts[] = '(.+)';
                  $needsRegex = true;
                  $isTrailingCatchAll = true;
               }
               // @ Check for named constraint type: :paramName<int> → expand to regex
               else if (str_ends_with($paramName, '>') && ($anglePos = strpos($paramName, '<')) !== false) {
                  $typeName = substr($paramName, $anglePos + 1, -1);
                  $paramName = substr($paramName, 0, $anglePos);
                  if (!isset(self::PARAM_CONSTRAINTS[$typeName])) {
                     throw new InvalidArgumentException(
                        "Unknown route param constraint type '<$typeName>' for param ':$paramName'. "
                        . 'Valid types: ' . implode(', ', array_keys(self::PARAM_CONSTRAINTS)) . '.'
                     );
                  }
                  $constraintRegex = self::PARAM_CONSTRAINTS[$typeName];
                  $constraint = $typeName;
                  $paramPattern = $constraintRegex;
                  $regexParts[] = "({$constraintRegex})";
                  if (isSet(self::PARAM_CHARSETS[$typeName])) {
                     $paramCharsets[count($paramNames)] = self::PARAM_CHARSETS[$typeName];
                  }
                  else {
                     $needsRegex = true;
                  }
               }
               // @ Check for in-URL regex: :paramName(\d+) → extract name and regex
               else if (str_ends_with($paramName, ')') && ($parenPos = strpos($paramName, '(')) !== false) {
                  $inlineRegex = substr($paramName, $parenPos + 1, -1);
                  $paramName = substr($paramName, 0, $parenPos);
                  $paramPattern = $inlineRegex;
                  $regexParts[] = "({$inlineRegex})";
                  $needsRegex = true;
               }
               // @ Check for pre-set regex constraint on Params
               else {
                  $paramRegex = $this->Route->Params->$paramName;
                  if ($paramRegex !== null && is_string($paramRegex)) {
                     $paramPattern = $paramRegex;
                     $regexParts[] = "({$paramRegex})";
                     $needsRegex = true;
                  } else {
                     $paramPattern = '[^\\/]+';
                     $regexParts[] = '([^\\/]+)';
                  }
               }

               $paramNames[] = $paramName;
               $parameters[] = [
                  'name' => $paramName,
                  'constraint' => $constraint,
                  'pattern' => $paramPattern,
               ];

               // @ Track duplicate param names
               $paramCounts[$paramName] = ($paramCounts[$paramName] ?? 0) + 1;
            } else {
               $regexParts[] = preg_quote($part, '/');
            }
         }

         $pattern = '/^\\/' . implode('\\/', $regexParts) . '$/D';
         if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException("Invalid route regex pattern compiled for '{$normalizedRoute}'.");
         }

         // @ Identify duplicated params (appear > 1 time)
         /** @var array<string,bool> $duplicateParams */
         $duplicateParams = [];
         foreach ($paramCounts as $name => $count) {
            if ($count > 1) {
               $duplicateParams[$name] = true;
            }
         }

         // @ Classify route type: simple (no regex needed) or complex.
         //   Literals are matched by the bucket key + fixedSegments; only
         //   regex-bearing params and duplicate params force the PCRE path.
         $isSimple = ($duplicateParams === [] && $needsRegex === false);

         // @ Build segment-based matching data for simple routes
         $firstSegKey = $parts[0][0] === ':' ? '' : $parts[0];
         /** @var array<int,string> $fixedSegments */
         $fixedSegments = [];
         /** @var array<int> $paramIndices */
         $paramIndices = [];
         if ($isSimple) {
            foreach ($parts as $index => $part) {
               $segPos = $index + 1;
               if (isset($part[0]) && $part[0] === ':') {
                  $paramIndices[] = $segPos;
               } else if ($index > 0 || $firstSegKey === '') {
                  $fixedSegments[$segPos] = $part;
               }
            }
         }

         // @ Segment-count key for indexing (0 = variable-length catch-all)
         $hasCatchAll = false;
         foreach ($regexParts as $rp) {
            if ($rp === '(.+)') {
               $hasCatchAll = true;
               break;
            }
         }
         $segCountKey = $hasCatchAll ? 0 : count($parts);
         $prefix = null;
         $prefixLength = 0;
         if ($isTrailingCatchAll && $duplicateParams === [] && count($paramNames) === 1) {
            $prefix = count($parts) === 1
               ? '/'
               : '/' . implode('/', array_slice($parts, 0, -1)) . '/';
            $prefixLength = strlen($prefix);
         }

         $this->rebase();
         $this->trace($trail, $turn, $Intercepted);
         $this->dynamicCache[$firstSegKey][$segCountKey][] = [
            'type' => $isSimple ? 'simple' : 'complex',
            'pattern' => $pattern,
            'prefix' => $prefix,
            'prefixLength' => $prefixLength,
            'methods' => $methodsList,
            'methodsMap' => $methodsList === [] ? [] : array_fill_keys($methodsList, true),
            'paramNames' => $paramNames,
            'paramCharsets' => $isSimple ? $paramCharsets : [],
            'fixedSegments' => $fixedSegments,
            'paramIndices' => $paramIndices,
            'duplicateParams' => $duplicateParams,
            'dispatcher' => $this->dispatch($boundHandler, $MergedMiddlewares),
         ];
         $this->streamedDynamic[$firstSegKey][$segCountKey][] = [
            'methods' => $methodsList,
            'prefix' => $prefix,
            'prefixLength' => $prefixLength,
            'regex' => $prefix !== null ? null : $pattern,
            'stream' => $effectiveStream,
         ];
         if ($effectiveStream) {
            $this->hasStreamed = true;
         }
         $this->hasDynamic = true;
         // @ Route list row — an empty method list matches every method;
         //   equal parameter lists are stored once
         $this->Routes[] = new Registration(
            path: $normalizedRoute,
            methods: $methodsList === [] ? null : $methodsList,
            handler: $registered,
            body: $directBody,
            Middlewares: $MergedMiddlewares,
            parameters: $this->parameterLists[serialize($parameters)] ??= $parameters,
            cache: $cacheOptions,
            Kind: Kinds::Dynamic,
            stream: $effectiveStream
         );
         return;
      }

      // @ Static route — cache stores either a dispatcher Closure or the
      //   immutable body from serve(). Route/group middleware always keeps
      //   the ordinary dispatcher so policy executes for every request.
      if ($methodAgnostic) {
         $methodsList = [''];
      }
      // ? Nothing to store (an empty, non-agnostic method list) — no row
      if ($methodsList === []) {
         return;
      }
      $this->rebase();
      $this->trace($trail, $turn, $Intercepted);
      $Dispatcher = $directBody !== null && $MergedMiddlewares === []
         ? $directBody
         : $this->dispatch($boundHandler, $MergedMiddlewares);
      foreach ($methodsList as $method) {
         if ($normalizedRoute === '') {
            $this->RootCache[$method] = $Dispatcher;
            $this->streamedRoot[$method] = $effectiveStream;
         }
         else {
            $this->staticCache[$method][$normalizedRoute] = $Dispatcher;
            $this->streamedStatic[$method][$normalizedRoute] = $effectiveStream;
         }
         if ($method === '') {
            $this->hasAgnosticStatic = true;
         }
      }
      if ($effectiveStream) {
         $this->hasStreamed = true;
      }
      // @ Route list row — equal method lists are stored once (a dynamic
      //   row shares its list with the cache entry instead). An empty method
      //   name is the agnostic slot: the route answers every method.
      $this->Routes[] = new Registration(
         path: $normalizedRoute === '' ? '/' : $normalizedRoute,
         methods: in_array('', $methodsList, true)
            ? null
            : $this->methodLists[serialize($methodsList)] ??= $methodsList,
         handler: $registered,
         body: $directBody,
         Middlewares: $MergedMiddlewares,
         parameters: [],
         cache: $cacheOptions,
         Kind: is_string($Dispatcher) ? Kinds::Body : Kinds::Static,
         stream: $effectiveStream
      );
   }

   // # Routing
   /**
    * Register a route. Pure registration — populates the cache; the actual
    * request is dispatched later by `resolve()` (called from `routing()`).
    *
    * @param null|string|array<string> $methods
    * @param array<Middleware> $middlewares
    * @param null|array{TTL: int} $cache Route response cache options — the
    *                                    route opts in to the per-worker route
    *                                    response cache (GET only).
    *                                    `TTL`: entry lifetime in seconds.
    * @param null|bool $stream Opt into HTTP/2 request-body streaming (dispatched
    *                          at `HEADERS` time so `$Request->Body->read()` pulls
    *                          chunks incrementally). `null` inherits the enclosing
    *                          group (`false` at top level); `false` explicitly opts
    *                          out inside a streamed group. For Stream 1 activation,
    *                          register via `Router::load()`, a `Generator`-returning
    *                          `Events::RequestReceived` handler, or pre-`start()`
    *                          `$Router->route(...)` so `HTTP_Server_CLI::wire()`
    *                          compiles `Decoder_HTTP2::$Streamed` before accepting
    *                          connections.
    */
   public function route (
      string $route,
      callable $handler,
      null|string|array $methods = null,
      array $middlewares = [],
      null|array $cache = null,
      null|bool $stream = null
   ): false
   {
      // ? Router paused
      if ($this->active === false) {
         return false;
      }
      // ? Cache already warmed — ignore further registrations on this Router
      if ($this->cached === false) {
         $this->cache($route, $handler, $methods, $middlewares, $cache, stream: $stream);
      }
      return false;
   }
   /**
    * Register an immutable string response.
    *
    * Middleware-bearing, dynamic and catch-all routes keep the ordinary
    * dispatcher path. A middleware-free static route may copy its body into
    * the current per-request Response without a handler Closure invocation.
    *
    * @param null|string|array<string> $methods
    * @param array<Middleware> $middlewares
    */
   public function serve (
      string $route,
      string $body,
      null|string|array $methods = null,
      array $middlewares = []
   ): false
   {
      // ? Router paused
      if ($this->active === false) {
         return false;
      }
      // ? Cache already warmed — ignore further registrations on this Router
      if ($this->cached === false) {
         $Handler = static function (Request $Request, Response $Response) use ($body): Response {
            return $Response(body: $body);
         };

         $this->cache(
            $route,
            $Handler,
            $methods,
            $middlewares,
            directBody: $body,
         );
      }
      return false;
   }
   /**
    * Warm the route cache without a request: drain the route Generator, then
    * flatten the route groups. `$cached` is true and `$Routes` is complete
    * when it returns; a warm Router ignores the call.
    *
    * `routing()` runs it on the worker's first request. Call it directly to
    * read the route list in a test, a command or a tool:
    * `$Router->warm($Handler($Request, $Response, $Router))`.
    *
    * Pass null when the routes were registered through direct
    * `$Router->route(...)` calls (no yield): only the groups remain.
    *
    * A warm-up that throws leaves the Router cold and as this call found it
    * — the routes registered before the call stay, their groups pending
    * again — unless the route set warmed the Router by itself before it
    * threw.
    *
    * @param null|Generator $Routes The route set to drain.
    *
    * @throws Throwable What a route set or a registration threw.
    */
   public function warm (null|Generator $Routes = null): void
   {
      // ? Already warm
      if ($this->cached) {
         return;
      }

      // ! Where a failed or aborted speculative warm-up goes back to (in-place)
      $Found = clone $this;
      $speculative = self::$Warming === $this && self::$warming === false;
      $beforeRoutes = 0;
      $beforeGroups = 0;
      if ($speculative) {
         self::$warming = true;
         $beforeRoutes = count($this->Routes);
         $beforeGroups = count($this->pendingGroups);
      }

      try {
         if ($this->fresh && $this->Baseline !== null) {
            $this->RootMiddlewares = $this->Baseline->RootMiddlewares;
         }
         $this->Middlewares = [];
         // ! A warm-up registers on its own: no trail to take from
         $this->fresh = false;
         $this->Trail = null;
         if ($Routes !== null) {
            foreach ($Routes as $_) {
               // @ Intentional drain: route() registers via cache(), yields false
            }
            // ? A nested routing() call inside the Generator may have already
            //   warmed and compiled this Router (including `$this->Miss`).
            if ($this->cached) { // @phpstan-ignore if.alwaysFalse (nested routing() inside $Routes can warm this Router)
               return;
            }
         }
         // ? Speculative startup warm-up (`HTTP_Server_CLI::wire()`): if the
         //   handler added neither routes nor pending groups, revert BEFORE
         //   `flatten()` so pre-registered groups never run twice or commit early.
         if (
            $speculative
            && count($this->Routes) === $beforeRoutes
            && count($this->pendingGroups) === $beforeGroups
         ) {
            $this->revert($Found);
            return;
         }
         // ! An attempt that registered nothing keeps what the last one
         //   left: its groups are flattened as they stand
         $this->Middlewares = [];
         $this->stale = false;
         $this->flatten();
         // ? Speculative warm-up whose new groups yielded zero concrete routes:
         //   revert in-place rather than committing an empty/unchanged Router.
         if (
            $speculative
            && ($this->Routes === [] || count($this->Routes) <= $beforeRoutes)
         ) {
            $this->revert($Found);
            return;
         }
         if ($this->Routes !== []) {
            $this->Miss = $this->dispatch(
               static fn (Request $Request, Response $Response): Response => $Response(code: 404, body: ''),
               $this->RootMiddlewares
            );
         }
         $this->RootMiddlewares = [];
      }
      catch (Throwable $Throwable) {
         // ! What the failed attempt stored would otherwise pile up with
         //   every retry, and a route only it registered would go on
         //   answering.
         // ? Unless a non-speculative route set warmed the Router by itself
         //   before it threw — speculative startup warm-up always reverts whole.
         if ($speculative || $this->cached === false) {
            $this->revert($Found);
         }

         throw $Throwable;
      }
      finally {
         if ($speculative) {
            self::$warming = false;
         }
      }

      // ? A route set that already warmed the Router itself kept its compiled
      //   tables; re-compiling over cleared warm-up tables would clobber Streamed
      if ($this->cached) {
         return;
      }

      // @ Compile the HTTP/2 streamed-route matcher before freeing warm-up tables
      $this->Streamed = $this->compile();

      // @ The rows keep what they share; the warm-up tables are done
      $this->methodLists = [];
      $this->parameterLists = [];
      $this->declarations = [];
      $this->turns = [];
      $this->streamedRoot = [];
      $this->streamedStatic = [];
      $this->streamedDynamic = [];
      $this->streamedCatchAll = false;
      $this->hasStreamed = false;
      $this->Baseline = null;
      $this->cached = true;
   }
   /**
    * Build the compiled HTTP/2 streamed-route matcher from the warm-up tables,
    * or return `null` when no effective route opted into `stream: true`.
    */
   private function compile (): null|Matcher
   {
      if ($this->hasStreamed === false) {
         return null;
      }

      $anyStatic = false;
      foreach ($this->streamedRoot as $flag) {
         if ($flag) {
            $anyStatic = true;
            break;
         }
      }
      if ($anyStatic === false) {
         foreach ($this->streamedStatic as $paths) {
            foreach ($paths as $flag) {
               if ($flag) {
                  $anyStatic = true;
                  break 2;
               }
            }
         }
      }

      $anyDynamic = false;
      foreach ($this->streamedDynamic as $segBuckets) {
         foreach ($segBuckets as $bucket) {
            foreach ($bucket as $entry) {
               if ($entry['stream']) {
                  $anyDynamic = true;
                  break 3;
               }
            }
         }
      }

      $anyCatchAll = $this->streamedCatchAll;
      if ($anyStatic === false && $anyDynamic === false && $anyCatchAll === false) {
         return null;
      }

      // @ Static map: preserve buffered shadows whenever a dynamic or catch-all
      //   route streams, when a method-specific buffered route overrides an
      //   agnostic streamed static path, or when a buffered explicit HEAD
      //   static route overrides a streamed static GET fallback.
      /** @var array<string,array<string,bool>> $static */
      $static = [];
      $keepShadows = $anyDynamic || $anyCatchAll;
      $agnosticRoot = $this->streamedRoot[''] ?? false;
      $getRoot = $this->streamedRoot['GET'] ?? false;
      foreach ($this->streamedRoot as $method => $flag) {
         if (
            $keepShadows
            || $flag
            || ($method !== '' && $agnosticRoot)
            || ($method === 'HEAD' && $getRoot)
         ) {
            $static[$method]['/'] = $flag;
         }
      }
      $agnosticPaths = $this->streamedStatic[''] ?? [];
      $getPaths = $this->streamedStatic['GET'] ?? [];
      foreach ($this->streamedStatic as $method => $paths) {
         foreach ($paths as $path => $flag) {
            if (
               $keepShadows
               || $flag
               || ($method !== '' && ($agnosticPaths[$path] ?? false))
               || ($method === 'HEAD' && ($getPaths[$path] ?? false))
            ) {
               $static[$method][$path] = $flag;
            }
         }
      }

      // @ Dynamic buckets: prune unrelated buffered buckets and non-shadowing
      //   buffered entries while keeping exact explicit-HEAD > GET-parity
      //   precedence with `Matcher::match()` and `Router::resolve()`.
      /** @var array<string,array<int,array<int,array{methods:array<int,string>,prefix:null|string,prefixLength:int,regex:null|string,stream:bool}>>> $dynamic */
      $dynamic = [];
      if ($anyDynamic || $anyCatchAll) {
         // ! Index buckets holding a streamed HEAD-fallback dynamic route
         //   (method-less or GET without explicit HEAD): any overlapping
         //   buffered explicit HEAD route — even later in the same or a
         //   sibling bucket — must be retained so explicit HEAD overrides
         //   the fallback in `Matcher::match()`.
         /** @var array<string,array<int,true>> $streamedFallbackByFirst */
         $streamedFallbackByFirst = [];
         /** @var array<int,true> $streamedFallbackAnySeg */
         $streamedFallbackAnySeg = [];
         foreach ($this->streamedDynamic as $first => $segBuckets) {
            foreach ($segBuckets as $segKey => $bucket) {
               foreach ($bucket as $entry) {
                  if (
                     $entry['stream']
                     && (
                        $entry['methods'] === []
                        || (
                           in_array('GET', $entry['methods'], true)
                           && in_array('HEAD', $entry['methods'], true) === false
                        )
                     )
                  ) {
                     $streamedFallbackByFirst[$first][$segKey] = true;
                     $streamedFallbackAnySeg[$segKey] = true;
                     break;
                  }
               }
            }
         }
         $anyStreamedFallback = $streamedFallbackAnySeg !== [];

         $paramFirstBuckets = $this->streamedDynamic[''] ?? [];
         $anyParamFirstStream = false;
         /** @var array<int,array{has:bool,agnostic:bool,methods:array<string,true>}> $paramFirstInfo */
         $paramFirstInfo = [];
         foreach ($paramFirstBuckets as $segKey => $pBucket) {
            $has = false;
            $agnostic = false;
            $methods = [];
            foreach ($pBucket as $pEntry) {
               if ($pEntry['stream']) {
                  $has = true;
                  $anyParamFirstStream = true;
                  if ($pEntry['methods'] === []) {
                     $agnostic = true;
                  }
                  else {
                     foreach ($pEntry['methods'] as $m) {
                        $methods[$m] = true;
                        if ($m === 'GET') {
                           $methods['HEAD'] = true;
                        }
                     }
                  }
               }
            }
            if ($has) {
               $paramFirstInfo[$segKey] = ['has' => true, 'agnostic' => $agnostic, 'methods' => $methods];
            }
         }

         foreach ($this->streamedDynamic as $first => $segBuckets) {
            $firstHasStream = false;
            $firstCatchHas = false;
            $firstCatchAgnostic = false;
            /** @var array<string,true> $firstCatchMethods */
            $firstCatchMethods = [];

            foreach ($segBuckets as $segKey => $bucket) {
               foreach ($bucket as $entry) {
                  if ($entry['stream']) {
                     $firstHasStream = true;
                     if ($segKey === 0) {
                        $firstCatchHas = true;
                        if ($entry['methods'] === []) {
                           $firstCatchAgnostic = true;
                        }
                        else {
                           foreach ($entry['methods'] as $m) {
                              $firstCatchMethods[$m] = true;
                              if ($m === 'GET') {
                                 $firstCatchMethods['HEAD'] = true;
                              }
                           }
                        }
                     }
                  }
               }
            }

            if (
               $anyCatchAll === false
               && $anyParamFirstStream === false
               && $firstHasStream === false
               && ($first !== '' || $anyStreamedFallback === false)
            ) {
               continue;
            }

            foreach ($segBuckets as $segCount => $bucket) {
               // ! Downstream streamed targets reachable after ($first, $segCount)
               $laterStream = $anyCatchAll;
               $laterAgnostic = $anyCatchAll;
               /** @var array<string,true> $laterMethods */
               $laterMethods = [];

               if ($segCount > 0 && $firstCatchHas) {
                  $laterStream = true;
                  if ($firstCatchAgnostic) {
                     $laterAgnostic = true;
                  }
                  else {
                     foreach ($firstCatchMethods as $m => $_) {
                        $laterMethods[$m] = true;
                     }
                  }
               }

               if ($first !== '') {
                  $pKeys = $segCount === 0
                     ? array_keys($paramFirstInfo)
                     : [$segCount, 0];
                  foreach ($pKeys as $pKey) {
                     if (isSet($paramFirstInfo[$pKey])) {
                        $laterStream = true;
                        if ($paramFirstInfo[$pKey]['agnostic']) {
                           $laterAgnostic = true;
                        }
                        else {
                           foreach ($paramFirstInfo[$pKey]['methods'] as $m => $_) {
                              $laterMethods[$m] = true;
                           }
                        }
                     }
                  }
               }

               // ! Whether any overlapping bucket holds a streamed HEAD-fallback
               //   dynamic route (method-less or GET without explicit HEAD) that
               //   a buffered explicit HEAD entry here can override in `Matcher::match()`.
               $canOverrideStreamedFallback = false;
               if ($anyStreamedFallback) {
                  if ($first === '') {
                     $canOverrideStreamedFallback = $segCount === 0
                        || isSet($streamedFallbackAnySeg[$segCount])
                        || isSet($streamedFallbackAnySeg[0]);
                  }
                  else if ($segCount === 0) {
                     $canOverrideStreamedFallback = isSet($streamedFallbackByFirst[$first])
                        || isSet($streamedFallbackByFirst['']);
                  }
                  else {
                     $canOverrideStreamedFallback = isSet($streamedFallbackByFirst[$first][$segCount])
                        || isSet($streamedFallbackByFirst[$first][0])
                        || isSet($streamedFallbackByFirst[''][$segCount])
                        || isSet($streamedFallbackByFirst[''][0]);
                  }
               }

               // @ Walk backwards: keep streamed entries, buffered explicit
               //   HEAD overrides of overlapping streamed HEAD-fallback routes,
               //   and buffered entries whose method set overlaps a later or
               //   downstream streamed entry.
               $kept = [];
               for ($i = count($bucket) - 1; $i >= 0; $i--) {
                  $entry = $bucket[$i];
                  if ($entry['stream']) {
                     $kept[] = $entry;
                     $laterStream = true;
                     if ($entry['methods'] === []) {
                        $laterAgnostic = true;
                     }
                     else {
                        foreach ($entry['methods'] as $m) {
                           $laterMethods[$m] = true;
                           if ($m === 'GET') {
                              $laterMethods['HEAD'] = true;
                           }
                        }
                     }
                     continue;
                  }

                  if (
                     $canOverrideStreamedFallback
                     && $entry['methods'] !== []
                     && in_array('HEAD', $entry['methods'], true)
                     && in_array('GET', $entry['methods'], true) === false
                  ) {
                     $kept[] = $entry;
                     continue;
                  }

                  if ($laterStream === false) {
                     continue;
                  }

                  if ($laterAgnostic || $entry['methods'] === []) {
                     $kept[] = $entry;
                     continue;
                  }

                  foreach ($entry['methods'] as $m) {
                     if (isSet($laterMethods[$m]) || ($m === 'GET' && isSet($laterMethods['HEAD']))) {
                        $kept[] = $entry;
                        break;
                     }
                  }
               }

               if ($kept !== []) {
                  $dynamic[$first][$segCount] = array_reverse($kept);
               }
            }
         }
      }

      // :
      return Matcher::compile($static, $dynamic, $anyCatchAll ? [] : null);
   }
   /**
    * Mark the start of a registration attempt on a cold Router. The first
    * call records what the Router holds. After every later one the
    * first registration puts the recorded state back before it is stored —
    * the dispatch tables, the pending groups and the route list — and the
    * first `intercept()` starts from the recorded Middlewares again. A warm
    * Router ignores the call.
    *
    * The server calls it before each run of the request handler while the
    * Router is cold, so a route set that runs more than once — its handler
    * answered by itself or threw before the warm-up ended — registers once.
    * Routes registered before the first call are part of the mark and stay,
    * and so does everything when an attempt registers nothing: a handler
    * that registers on its first run only keeps its routes.
    *
    * The routes of an attempt are whole or nothing: once it registers one,
    * the routes an earlier attempt registered and this one does not repeat
    * are gone — a handler must not guard part of its routes to run once
    * while the rest runs again. The intercepted Middlewares follow the
    * registration instead, and never shrink: a registration an earlier
    * attempt made too — the same methods and path, the same how-many-th
    * stored time in the attempt (a refused one takes no turn) — is stored
    * with the Middlewares this attempt intercepted itself up to there, in
    * their order, plus each one it had then that this attempt did not
    * intercept, kept in its place (one built again the same way — the
    * same class with the same property values, the objects and closures
    * it holds compared the same way — is the same Middleware, and this
    * attempt's is kept; a configuration that differs, or that cannot be
    * compared — see `compare()` —, is another one, so a Middleware built
    * from what changes on every run is kept once per run); a
    * new one takes the Middlewares intercepted at that point: the last
    * attempt's until this attempt's first `intercept()`, the recorded ones
    * plus this attempt's after it. So a route stays behind a Middleware
    * intercepted on the first run only, or on a later run only. Two shapes
    * still lose a Middleware intercepted on the first run only: a route
    * only a later run registers, after an `intercept()` of that run, when
    * the run skips the first-run-only one; and a path a run registers fewer
    * times than the run before, when an earlier registration of it sat ahead
    * of that first-run-only `intercept()`. A route set that yields its routes
    * is drained by the warm-up, which starts from no intercepted Middleware.
    */
   public function rewind (): void
   {
      // ? Already warm
      if ($this->cached) {
         return;
      }

      // ?: First attempt: nothing to put back yet
      if ($this->Baseline === null) {
         $this->Baseline = clone $this;
         $this->Trail = [];

         return;
      }

      $this->stale = true;
      $this->fresh = true;
      $this->turns = [];
   }
   /**
    * Start the attempt from the mark: the first registration it stores puts
    * back what the Router held before the first attempt, instead of landing
    * on top of the last one. A registration that is refused stores nothing
    * and puts nothing back.
    */
   private function rebase (): void
   {
      // ? Not the first store of a new attempt
      if ($this->stale === false || $this->Baseline === null) {
         return;
      }

      $this->stale = false;
      $this->restore($this->Baseline);
   }
   /**
    * Whether two values are the same for a Middleware — so the same that
    * they behave the same; whatever cannot be told is another one:
    * - arrays: identical (one shared array, in one step), or the same
    *   keys, in the same order, with the same values;
    * - scalars, nulls and resources: identical;
    * - objects: the same instance, or the same class with the same
    *   properties — except an object of a class PHP defines, or of one
    *   extending it, and a lazy object not initialized yet, whose state
    *   the properties do not show: those are the same instance only;
    * - closures: the same instance, or the same declaration — alone on
    *   its line of a file of `SOURCE_LIMIT` bytes at most — with the same
    *   called class, scope, bound object and captured variables.
    * Values are compared this way all the way down, 16 levels at most
    * (deeper is another one); an object pair met again — a cycle, or one
    * shared below both — counts as the same.
    *
    * @param array<string,true> $pairs The object pairs met so far.
    */
   private function compare (mixed $A, mixed $B, array &$pairs, int $depth = 0): bool
   {
      // ? Too deep to tell: another one
      if ($depth > 16) {
         return false;
      }
      // ? Arrays — compared here, value by value, when `===` cannot tell
      if (is_array($A) || is_array($B)) {
         // ? Identical: one shared array is told in one step, however large
         try {
            if ($A === $B) {
               return true;
            }
         }
         catch (Error) { // @phpstan-ignore catch.neverThrown
            // ? An array that holds a reference to itself (`===` throws
            //   "Nesting level too deep"): compared below
         }
         if (is_array($A) === false || is_array($B) === false || array_keys($A) !== array_keys($B)) {
            return false;
         }
         // @@ Each value
         foreach ($A as $key => $value) {
            if ($this->compare($value, $B[$key], $pairs, $depth + 1) === false) {
               return false;
            }
         }

         return true;
      }
      // ? Identical
      if ($A === $B) {
         return true;
      }
      // ? Scalars, nulls and resources are identical or not the same
      if (is_object($A) === false || is_object($B) === false || $A::class !== $B::class) {
         return false;
      }
      // ? An object pair met again: a cycle, or one shared below both
      $first = spl_object_id($A);
      $second = spl_object_id($B);
      $pair = "$first:$second";
      if (isSet($pairs[$pair])) {
         return true;
      }
      $pairs[$pair] = true;

      // ?: Closures: the declaration, alone on its line, the called class,
      //    the scope, the bound object and the captured variables
      if ($A instanceof Closure && $B instanceof Closure) {
         $Function = new ReflectionFunction($A);
         $Other = new ReflectionFunction($B);
         $file = $Function->getFileName();
         $line = $Function->getStartLine();

         return $Function->getName() === $Other->getName()
            && $file === $Other->getFileName()
            && $line === $Other->getStartLine()
            && $Function->getEndLine() === $Other->getEndLine()
            && ($file === false || $this->tally($file, (int) $line) === 1)
            && $Function->getClosureCalledClass()?->name === $Other->getClosureCalledClass()?->name
            && $Function->getClosureScopeClass()?->name === $Other->getClosureScopeClass()?->name
            && $this->compare($Function->getClosureThis(), $Other->getClosureThis(), $pairs, $depth + 1)
            && $this->compare($Function->getStaticVariables(), $Other->getStaticVariables(), $pairs, $depth);
      }
      // ? State the properties do not show: the same instance only
      $Class = new ReflectionClass($A);
      if ($Class->isUninitializedLazyObject($A) || $Class->isUninitializedLazyObject($B)) {
         return false;
      }
      // @@ A class PHP defines, or one it extends
      for ($Ancestor = $Class; $Ancestor !== false; $Ancestor = $Ancestor->getParentClass()) {
         if ($Ancestor->isInternal()) {
            return false;
         }
      }

      // : Objects: the same properties, one level down
      return $this->compare((array) $A, (array) $B, $pairs, $depth);
   }
   /**
    * How many functions and closures are declared on line `$line` of the
    * PHP file `$file` — 0 when it is not a readable file (`eval()`'d code)
    * or is larger than `SOURCE_LIMIT`: its tokens cost the worker tens to
    * a couple of hundred times its size in memory (~58 MB for a dense file
    * at the limit). Each file is read once per warm-up, at most one byte
    * past the limit.
    */
   private function tally (string $file, int $line): int
   {
      // ? Not read yet
      if (isSet($this->declarations[$file]) === false) {
         $lines = [];
         // ? A file gone or unreadable since it was loaded: no declaration
         //   to count, so the closure is another one
         try {
            $source = is_file($file)
               ? @file_get_contents($file, false, null, 0, self::SOURCE_LIMIT + 1)
               : false;
         }
         catch (Throwable) {
            // ? Out of reach since it was loaded (`open_basedir`)
            $source = false;
         }
         // ? Larger than the limit: no declaration to count either
         if ($source !== false && strlen($source) <= self::SOURCE_LIMIT) {
            // @@ Each `function` / `fn` keyword, by the line it starts on
            foreach (token_get_all($source) as $Token) {
               if (is_array($Token) && ($Token[0] === T_FUNCTION || $Token[0] === T_FN)) {
                  $lines[$Token[2]] = ($lines[$Token[2]] ?? 0) + 1;
               }
            }
         }
         $this->declarations[$file] = $lines;
      }

      // :
      return $this->declarations[$file][$line] ?? 0;
   }
   /**
    * The Middlewares a registration an earlier attempt made too is stored
    * with: `$Own`, the ones this attempt intercepted itself, in their order,
    * with each one of `$Kept` — the ones it was stored with then — that
    * `$Own` lacks put back in its place, right after the last one before it
    * that `$Own` holds. A Middleware of `$Kept` and one of `$Own` are the
    * same when `compare()` finds them so — the same instance, or one built
    * again the same way —: a configuration that differs is another
    * Middleware, kept beside it. Each one of `$Own` stands for one of
    * `$Kept` at most: the first one, in its order, still free.
    *
    * A kept one is compared with the free ones of `$Own` of its class only
    * — `compare()` finds no other the same —, and the list is laid out
    * once: a registration costs a pass over the kept ones, each compared
    * with the free own ones of its class, not a copy of the list per kept
    * one put back.
    *
    * @param array<Middleware> $Kept
    * @param array<Middleware> $Own
    *
    * @return array<Middleware>
    */
   private function merge (array $Kept, array $Own): array
   {
      // ! This attempt's own, by class, each not yet standing for a kept one
      $Own = array_values($Own);
      $classes = [];
      foreach ($Own as $index => $Middleware) {
         $classes[$Middleware::class][] = $index;
      }
      $free = array_fill(0, count($Own), true);
      // ! The kept ones put back ahead of each own one (the last: after all)
      $Back = [];
      $cursor = 0;

      // @@ Put back what this attempt lacks, in its place
      foreach ($Kept as $Middleware) {
         foreach ($classes[$Middleware::class] ?? [] as $index) {
            $pairs = [];
            if ($free[$index] && $this->compare($Own[$index], $Middleware, $pairs)) {
               $free[$index] = false;
               $cursor = max($cursor, $index + 1);

               continue 2;
            }
         }

         $Back[$cursor][] = $Middleware;
      }
      // ?: Nothing to put back: this attempt's own, as they are
      if ($Back === []) {
         return $Own;
      }

      // @@ Lay this attempt's own out, each after what goes back ahead of it
      $Merged = [];
      foreach ($Own as $index => $Middleware) {
         foreach ($Back[$index] ?? [] as $Put) {
            $Merged[] = $Put;
         }
         $Merged[] = $Middleware;
      }
      foreach ($Back[count($Own)] ?? [] as $Put) {
         $Merged[] = $Put;
      }

      // :
      return $Merged;
   }
   /**
    * Record a stored registration in the trail of the attempt: the
    * Middlewares `$Intercepted` it was stored with, as the `$turn`-th
    * registration of its methods and path `$trail`. Called where the
    * registration is stored, so one that is refused takes no turn. Does
    * nothing outside an attempt (`$trail` null: the warm-up).
    *
    * @param array<Middleware> $Intercepted
    */
   private function trace (null|string $trail, int $turn, array $Intercepted): void
   {
      // ? Outside an attempt
      if ($trail === null || $this->Trail === null) {
         return;
      }

      $this->turns[$trail] = $turn;
      $this->Trail[$trail][$turn] = $Intercepted;
   }
   /**
    * Put the dispatch tables, the pending groups and the route list of
    * `$Baseline` back on this Router.
    */
   private function restore (self $Baseline): void
   {
      // # Cache
      $this->staticCache = $Baseline->staticCache;
      $this->RootCache = $Baseline->RootCache;
      $this->hasAgnosticStatic = $Baseline->hasAgnosticStatic;
      $this->dynamicCache = $Baseline->dynamicCache;
      $this->hasDynamic = $Baseline->hasDynamic;
      $this->CatchAllCache = $Baseline->CatchAllCache;
      $this->Miss = $Baseline->Miss;
      $this->pendingGroups = $Baseline->pendingGroups;
      $this->streamedRoot = $Baseline->streamedRoot;
      $this->streamedStatic = $Baseline->streamedStatic;
      $this->streamedDynamic = $Baseline->streamedDynamic;
      $this->streamedCatchAll = $Baseline->streamedCatchAll;
      $this->hasStreamed = $Baseline->hasStreamed;
      $this->Streamed = $Baseline->Streamed;
      // # Route list
      $this->methodLists = $Baseline->methodLists;
      $this->parameterLists = $Baseline->parameterLists;
      $this->Routes = $Baseline->Routes;
   }
   /**
    * Revert this Router in-place to the pre-warm snapshot `$Found`, keeping
    * object identity (`$this`, `$this->Route`, captured group closures) intact.
    */
   private function revert (self $Found): void
   {
      $this->restore($Found);
      $this->active = $Found->active;
      $this->cached = $Found->cached;
      $this->Middlewares = $Found->Middlewares;
      $this->RootMiddlewares = $Found->RootMiddlewares;
      $this->stale = $Found->stale;
      $this->fresh = $Found->fresh;
      $this->Trail = $Found->Trail;
      $this->Baseline = $Found->Baseline;
      $this->turns = $Found->turns;
      $this->declarations = $Found->declarations;
      $this->groupPrefix = $Found->groupPrefix;
      $this->groupMethods = $Found->groupMethods;
      $this->groupStream = $Found->groupStream;
   }
   /**
    * Answer a request that no route of a warm Router matched: `404` through
    * the middlewares intercepted on the root scope. Returns `$Response`
    * unchanged when no routes are registered or the Router is paused.
    */
   public function miss (Request $Request, Response $Response): Response
   {
      if ($this->Miss === null || $this->active === false) {
         return $Response;
      }

      return $this->complete(($this->Miss)($Request, $Response), $Response);
   }
   /**
    * Drain the route Generator once to populate the cache (first request only),
    * then resolve the current request from the cache.
    *
    * $Routes may be null when the SAPI handler registered routes via direct
    * `$Router->route(...)` calls (no yield). Registration already happened
    * synchronously before the encoder reached this method; only the flatten
    * + resolve passes remain.
    */
   public function routing (null|Generator $Routes = null): Generator
   {
      // ? Speculative startup warm-up (`HTTP_Server_CLI::wire()`): re-yield any
      //   sub-Generator routes (with Middlewares cleared) so the outer `warm()`
      //   owns flattening, Response-abort detection, and in-place rollback, and
      //   never invoke `resolve()` before a real client connects.
      if (self::$Warming === $this) {
         if ($Routes !== null && $this->cached === false) {
            $savedMiddlewares = $this->Middlewares;
            $this->Middlewares = [];
            try {
               yield from $Routes;
            }
            finally {
               $this->Middlewares = $savedMiddlewares;
            }
         }

         return;
      }

      // ! First request: register every route, then flatten group routes
      if ($this->cached === false) {
         $this->warm($Routes);
         $WPI = WPI;
         if (isSet($WPI->Router) && $WPI->Router === $this) {
            Decoder_HTTP2::$Streamed = $this->Streamed;
         }
      }

      // @ Resolve current request from the cache
      $Result = $this->resolve();
      if ($Result instanceof Response) {
         yield $Result;
      }
   }
}
