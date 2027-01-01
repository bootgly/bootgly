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


use const BOOTGLY_PROJECT;
use const INF;
use const PHP_INT_MAX;
use const STR_PAD_LEFT;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_ENCODING_RAW;
use function array_key_exists;
use function array_pop;
use function array_splice;
use function clearstatcache;
use function count;
use function defined;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function function_exists;
use function gmdate;
use function gzcompress;
use function gzdeflate;
use function gzencode;
use function hrtime;
use function ini_get;
use function ini_parse_quantity;
use function intdiv;
use function is_a;
use function is_array;
use function is_finite;
use function is_int;
use function is_resource;
use function is_string;
use function max;
use function memory_get_usage;
use function microtime;
use function min;
use function pack;
use function preg_match;
use function preg_match_all;
use function realpath;
use function str_pad;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strncasecmp;
use function strncmp;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use Closure;
use Error;
use Fiber;
use FiberError;
use InvalidArgumentException;
use LogicException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use SensitiveParameter;
use stdClass;
use Throwable;
use WeakMap;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Code\__String\Path;
use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Events\Cancelling;
use Bootgly\ACI\Events\Contextualizing;
use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Ownership\Scope;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2\Errors as HTTP2Errors;
use Bootgly\WPI\Modules\HTTP\Server;
use Bootgly\WPI\Modules\HTTP\Server\Response\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Challenge;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body as RequestBody;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes as BodyCauses;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Failure as BodyFailure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader as BodyReader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Deadline;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource as ResponseResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource\Scheduling;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database as DatabaseResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\JSON as JSONResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\JSONP as JSONPResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Negotiation as NegotiationResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Plaintext as PlaintextResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Pre as PreResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE as SSEResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Stream as StreamResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View as ViewResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\XML as XMLResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Route;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Route\Params;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


/**
 * * Config
 * @property-read DatabaseResource $Database
 * @property-read JSONResource $JSON
 * @property-read JSONPResource $JSONP
 * @property-read NegotiationResource $Negotiation
 * @property-read PlaintextResource $Plaintext
 * @property-read PreResource $Pre
 * @property-read SSEResource $SSE
 * @property-read StreamResource $Stream
 * @property-read ViewResource $View
 * @property-read XMLResource $XML
 */
class Response extends Server\Response
{
   use Raw;
   use Redactable;


   // * Config
   /**
    * Default budget, in seconds, a deferred response may stay parked on the
    * reactor before a `Timeout` is delivered at its suspension point.
    * `0` = unbounded. A per-call `defer()` timeout takes precedence.
    */
   public static int|float $deferredTimeout = 0;
   /**
    * Whether deferred responses throw `Response\Eviction` when their client
    * leaves so their `finally` and `catch` blocks may await asynchronously
    * during `Evictions::$grace`. `false` by default in 1.x (destroys the Fiber
    * directly without running `catch`, preserving v1.5 behavior). A per-call
    * `defer(..., evict:)` argument takes precedence.
    */
   public static bool $deferredEviction = false;
   /**
    * Maximum concurrent open streaming responses (`Response::open()`,
    * `$Response->Stream`, `$Response->SSE->stream()`) per worker (`0` = unbounded,
    * still bounded by finite PHP `memory_limit` headroom).
    * Enforced before committing the response head (`503` via `Refusal`, H-HSC-8).
    */
   public static int $maxStreams = 2_048;

   // * Data
   // # Content
   public string|null $source;
   public string|null $type;
   /**
    * Buffered trailing header fields for HTTP/2 (and HTTP/1.1 chunked) responses
    * such as unary gRPC `['grpc-status' => '0']` without opening a `defer()` Fiber.
    *
    * Validated on serialization via `Response\Writer::validate()`. Reset to `[]`
    * on every `Response::reset()`.
    *
    * @var array<string, string|array<int, string>>
    */
   #[Secret]
   public array $trailers = [];
   /**
    * Route response cache TTL (seconds) — stamped per request by the Router
    * dispatcher wrapper when the matched route opted in via `cache:`;
    * consumed by the encoder / defer() to store the built wire bytes.
    */
   public int $cache = 0;
   /**
    * Whether this response may become worker-shared route-cache wire.
    *
    * An admitted request lifecycle — a core observer such as Telemetry, or a
    * demanding (non-passive) Received listener —, global middleware or a
    * demanding Handled listener makes this false before routing.
    * Deferred clones retain that decision, preventing their later stash()
    * from bypassing a lifecycle boundary the live encoder cannot serialize
    * into reusable raw wire. Every escape from the synchronous path makes it
    * false too: a clone, `defer()`, an SSE stream and an accepted `upgrade()`.
   */
   public private(set) bool $cacheable = true;
   /**
    * Cache invalidation generation captured when this Response was bound.
    *
    * Clones retain it, so work deferred across Cache::flush() cannot repopulate
    * entries invalidated by a response-lifecycle transition.
    */
   private int $cacheGeneration;
   private object $Scope;
   // Whether $Scope was handed to a resource this request (see attach()).
   // Lets reset() skip the per-request stdClass realloc on routes that
   // never touch scoped resources (static routes: one less alloc/request).
   private bool $scoped;
   // # Upgrade
   /**
    * The protocol this response switches its connection to — the endpoint
    * `upgrade()` accepted —, or null.
    *
    * Set together with the `101` status: a status set afterwards (`code()`,
    * `__invoke()`, `redirect()`…) cancels the switch, and so do `reset()`
    * and a clone. The switch itself happens when the response is emitted
    * (`transfer()`).
    */
   public private(set) null|Protocol $Protocol = null;

   // * Metadata
   // ! Hot private nullable-object slots typed `mixed` (strictly typed via
   //   PHPDoc for PHPStan Level 9) to avoid per-write `zend_jit_assign_to_typed_prop`
   //   and `zend_check_user_type_slow` calls on `reset()`, `__clone()`, `defer()`,
   //   and `loop()`.
   /** @var null|Packages */
   private mixed $Package = null;
   /**
    * What the pending protocol negotiated for the switch (`upgrade()`),
    * handed to it at emission.
    *
    * @var array<string,mixed>
    */
   private array $handshake = [];
   /**
    * The Request this Response answers.
    *
    * On the synchronous cycle it is the live per-connection Request — the
    * encoder scrubs its payload and reuses it once the cycle ends. Inside
    * deferred work it is the private snapshot `Request::capture()` took for
    * that generation: fields, files, authentication, identity, claims,
    * attributes and the shared Session survive every `wait()`, unlike a
    * `use ($Request)` of the live object.
    */
   public private(set) null|Request $Request = null;
   /** @var null|Router */
   private mixed $Router = null;
   /** @var null|Route */
   private mixed $Route = null;
   /** @var null|Params */
   private mixed $RouteParams = null;
   private string $routePath = '';
   /** @var array<Middleware> */
   private array $RouteMiddlewares = [];
   /** @var null|Exchange */
   private mixed $Exchange = null;
   /** @var null|Cancellation */
   private mixed $Cancellation = null;
   /**
    * Whether this Response is actively linked to `$this->Cancellation` for
    * `Cancellation::fetch($Response)` discovery (true on the deferred clone and
    * non-capturing copies made from it; false on the parent Response whose
    * `defer()` already handed off to a child).
    */
   private bool $linked = false;
   /**
    * Immediate clone source. A clone can promote the source response to a
    * lifecycle without putting any registry lookup on requests that never
    * clone, defer or mount SSE.
    *
    * Null once the deferred job this response ran ended without being
    * abandoned, for a request that built no Session (see loop()): with its
    * registry released, this self reference was the last edge of a completed
    * clone that only the cycle collector could break. Its lifecycle is
    * settled by then, so __clone() reads the Exchange the copy already
    * carries instead. Null from birth for a detached stand-in (substitute()),
    * which carries no Exchange at all.
    */
   /** @var null|self */
   private mixed $Owner = null;
   private bool $capturing;
   /**
    * One entry per bound Fiber segment: the ambient HTTP context and the
    * request state the Router's one Route held before bind() installed this
    * generation's.
    *
    * @var array<int,array{Request:Request,Response:self,Router:Router,Params:Params,path:string,Middlewares:array<Middleware>}>
    */
   private array $Contexts;
   // # State (sets)
   public bool $chunked;
   public bool $encoded;
   // @ Interim 103 bytes emitted by hint() this request (HTTP/1.1 only) —
   //   prepended to the route-cache entry so warm hits replay Early Hints
   public private(set) string $hints;
   // # Type (set)
   #public bool $dynamic;
   #public bool $static;
   public bool $stream;
   /** @var array<int,array<string,mixed>> */
   protected array $files;
   // # Status (sets ...)
   public bool $initied = false;
   public bool $prepared;
   public bool $processed;
   public bool $sent;
   /**
    * Monotonic per-request mutation counter incremented when application code
    * explicitly targets this Response (`__invoke()`, `code()`, `append()`).
    * Reset to `0` by `reset()`.
    */
   public private(set) int $touches = 0;
   /** Whether the response head is currently in `open()`'s pre-commit sealing pass. */
   public private(set) bool $opening = false;
   /** Whether the response head has already been committed onto the wire by `open()`. */
   public private(set) bool $committed = false;
   /** Active low-level streaming response writer opened by `open()`. */
   public private(set) null|Writer $Writer = null;
   /** Active open streaming deferrals currently live on this worker (H-HSC-8). */
   public private(set) static int $streams = 0;
   /** Whether this Response generation currently holds one slot in `self::$streams`. */
   private bool $counted = false;
   /** Whether `Request::relax()` released the snapshot's `Shares::Inbound` share on live stream open. */
   private bool $relaxed = false;
   /** Whether a counted stream on this Response has retired (post-stream Fiber must be confined if it parks). */
   private bool $retired = false;
   /** Whether post-stream `Shares::Inbound` + hard-cancel confinement has been applied. */
   private bool $confined = false;
   /** Active deferral budget (`deferredTimeout` / `defer(timeout:)`) for post-stream re-arm. */
   private int|float $budget = 0;
   /** Last observed `ini_get('memory_limit')` string for stream OOM headroom checks. */
   private static null|string $memorySpec = null;
   /** Parsed `memory_limit` in bytes (`0` = unlimited). */
   private static int $memoryLimit = 0;
   /** @var null|Closure(Decoder_HTTP2, int, HTTP2Errors): void */
   private static null|Closure $ResetHTTP2 = null;
   /**
    * Post-stream `Shares::Inbound` holds indexed by confined Response so
    * `$Settler` can release them BEFORE `Evictions::evict()` reserves its own
    * `POOL_SHARE` (avoiding a transient 2× spike, R5-C2).
    *
    * @var null|WeakMap<self, Buffers>
    */
   private static null|WeakMap $Confines = null;
   // # Deferred
   public bool $deferred;
   /**
    * Whether the last `wait()` parked the Fiber, which then resumed. False when
    * nothing was waited for: it ran outside the work `defer()` started.
    */
   public private(set) bool $parked = false;
   /** Whether this deferred response opted in to `Eviction` when its client leaves. */
   private bool $evict = false;
   /** Whether this deferred response was admitted to an `Evictions` grace window. */
   private bool $evicting = false;
   /** The Fiber is suspended in `park()` / `suspend()`: `Evictions` may resume it. */
   private bool $waiting = false;
   /** The request is over and its work was not told yet (see `Evictions::tell()`). */
   private bool $evicted = false;
   /** `Evictions::tell()` postponed delivery because an `Announcements` listener was active. */
   private bool $postponed = false;
   /** Whether `Response::loop()` already cleaned `$this->Request` on settled exit so `$Leave` skips a redundant second `clean()`. */
   private bool $cleaned = false;
   /** Direct `sleep()` / `wait()` calls refused inside a cancelled, unparkable Fiber. */
   private int $refusals = 0;
   /** Bytes this deferred request's captured snapshot reserved in `Buffers` (`Shares::Inbound`). */
   private int $held = 0;
   /** Wait target currently suspended on while transitioning into a grace generation. */
   private mixed $pendingWait = null;
   /** Direct `sleep()` / `wait()` calls tolerated in a destroyed Fiber before throwing `Eviction`. */
   private const int REFUSALS = 256;
   /** @var null|Fiber<mixed,mixed,mixed,mixed> */
   private mixed $Fiber = null;
   /** @var null|Deadline */
   private mixed $Deadline = null;
   /**
    * Small worker-local cache of immutable `Delay` value objects for common
    * positive finite sleep durations (capped at 64 entries).
    *
    * @var array<string,Delay>
    */
   private static array $Delays = [];
   private const int DELAY_CACHE_LIMIT = 64;
   /** @var null|Delay */
   private static mixed $LastDelay = null;
   private static int|float $lastDelaySeconds = -1;
   /**
    * Parked worker Fibers, shared per worker process.
    *
    * A full Fiber lifecycle (construct + start + destroy) costs ~8.5µs on the
    * reference machine — 36–41 µs in a loaded worker, with the stack's
    * `mmap`/`munmap` and page faults — while resuming a parked one costs
    * ~150ns: pooled Fibers loop over deferred jobs instead of being
    * constructed per request.
    *
    * The pool follows the most deferrals the worker ran at once: a finishing
    * Fiber parks unless the pool is at its ceiling (`POOL_FLOOR`, or one per
    * `POOL_SHARE` bytes of the worker budget when that is more), so a wave of
    * deferrals finds the Fibers the previous one left. A trim armed on the
    * worker loop (`arm()`, `shrink()`) returns, slowly, those no deferral took
    * for a whole window, down to `POOL_FLOOR`.
    *
    * @var array<int,Fiber<mixed,mixed,mixed,mixed>>
    */
   private static array $Pool = [];
   /**
    * Parallel stack of pinned `WeakReference`s matching `self::$Pool` in
    * lockstep (push/pop/trim) so pooled Fibers reuse their `WeakReference`
    * in O(1) with zero `WeakMap` lookup or `EG(weakrefs)` hash churn.
    *
    * @var array<int,WeakReference<Fiber<mixed,mixed,mixed,mixed>>>
    */
   private static array $PoolWeakRefs = [];
   /**
    * Idle Fibers the pool always keeps: a finishing Fiber parks while the pool
    * holds fewer, and a trim never goes below them.
    */
   private const int POOL_FLOOR = 256;
   /**
    * Bytes of the worker memory budget (`TCP_Server_CLI::$maxWorkerPendingBytes`)
    * per idle Fiber the pool may keep above `POOL_FLOOR`: 1,024 for the default
    * 64 MiB. A deferral parks only once its snapshot is charged at least 38 KiB
    * to the budget's Inbound half (`Request::capture()`), so one per 64 KiB of
    * the whole budget covers every wave the budget admits, while a burst
    * cannot pin more than ~25–40 KiB (heap plus touched stack) per one.
    */
   private const int POOL_SHARE = 65_536;
   /**
    * Nanoseconds between two trims of the idle pool (1 s).
    */
   private const int POOL_TRIM = 1_000_000_000;
   /**
    * The fewest Fibers the pool held since the trim was armed: those below
    * it, at the bottom of the stack, no deferral took for the whole window.
    */
   private static int $low = 0;
   /**
    * Whether a trim of the idle pool is armed on the worker loop.
    */
   private static bool $trimming = false;
   /** Lazy: only a deferral that outlived its budget ever logs. */
   private static null|Logger $Logger = null;
   /**
    * Worker-shared resource attach trampoline: passed to `Resources` in
    * `__construct()` and `__clone()` so neither allocates a closure or a
    * `WeakReference` per Response clone.
    *
    * @var null|Closure(ResponseResource,self):ResponseResource
    */
   private static null|Closure $Attacher = null;
   /**
    * Worker-shared primary cancellation guard handler (`Response::defer()`):
    * disarms the deadline, unseats `$Fiber`, and reclaims cancelled snapshots
    * without allocating a closure or `&$Deadline` reference box per request.
    *
    * @var null|Closure(object,WeakReference<Fiber<mixed,mixed,mixed,mixed>>,bool):void
    */
   private static null|Closure $Settler = null;
   /**
    * Worker-shared private setter binding `$Request->Cancellation` directly on
    * captured snapshots without inserting them into `Cancellation::$Owners`.
    *
    * @var null|Closure(Request,null|Cancellation):void
    */
   private static null|Closure $BindRequest = null;
   /**
    * Worker-shared execution-segment Enter trampoline passed to `Poll::attach()`
    * / `Select::attach()` so `defer()` allocates zero segment closures.
    *
    * @var null|Closure(object):void
    */
   private static null|Closure $Enter = null;
   /**
    * Worker-shared execution-segment Leave trampoline passed to `Poll::attach()`
    * / `Select::attach()` so `defer()` allocates zero segment closures.
    *
    * @var null|Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void
    */
   private static null|Closure $Leave = null;
   /**
    * Worker-shared first-class callable for `self::loop(...)`, cached once in
    * `initialize()` so pool misses never execute `CALLABLE_CONVERT` (which
    * exits OPcache tracing JIT to the VM interpreter).
    *
    * @var null|Closure(array{0: Closure, 1: self, 2: Packages, 3: string, 4: Cancellation, 5: null|Exchange, 6: bool, 7: int|float, 8: null|Deadline, 9: stdClass|string, 10: WeakReference<Fiber<mixed,mixed,mixed,mixed>>}):void
    */
   private static null|Closure $Loop = null;
   /**
    * Unforgeable sentinel yielded by `Response::loop()` when a pooled Fiber
    * parks itself in `self::$Pool` after completing a `Poll`-attached job,
    * proving to `Fibers` that the Fiber is already pool-pinned and needs no
    * `$Graveyard` burial or `reap()`.
    */
   private static null|stdClass $Parked = null;
   /** Depth-0 ambient HTTP context saved by `bind()` without array allocation.
    *  Typed `mixed` to avoid per-write `zend_verify_property_type` on hot
    *  segment switches (`bind()` / `unbind()`).
    *  @var null|self */
   private static mixed $SavedOwner = null;
   /** @var null|Request */
   private static mixed $SavedRequest = null;
   /** @var null|self */
   private static mixed $SavedResponse = null;
   /** @var null|Router */
   private static mixed $SavedRouter = null;
   /** @var null|Params */
   private static mixed $SavedParams = null;
   private static string $savedPath = '';
   /** @var array<Middleware> */
   private static array $SavedMiddlewares = [];
   /**
    * Reference alias to `Connections::$pressured`, bound once per worker
    * process so deferred keep-alive throttling pays zero `Closure::bind()`
    * calls after warmup.
    */
   private static bool $pressured = false;
   private static bool $pressureBound = false;
   //   Reference alias to `Packages::$rebound`, bound once per worker so
   //   deferred/streaming/hint/transfer paths skip the virtual `$Connection`
   //   getter unless peer-rebound.
   private static bool $rebound = false;
   private static bool $reboundBound = false;
   //   Monotonic counter incremented before starting/resuming every deferred
   //   Fiber; aliased by reference into `Encoder_`/`Encoder_Testing` so an
   //   exchange that ever started a `defer()` Fiber never parks `$Request`
   //   into `Decoder_::$Pool` (R2-SEC-1 / R2-SEC-2). Typed `mixed` to avoid
   //   typed `IS_REFERENCE` verification on `self::$deferrals++`.
   /** @var int */
   private static mixed $deferrals = 0;
   /**
    * Whether kernel `SO_MEMINFO` + `SO_LINGER` inspection is available on this
    * host; when absent, deferred adaptive `Connection: close` retains the
    * `ADAPTIVE_CLOSE_MAX_BYTES` (3 KiB) cap (H-HSC-32 / H-HSC-33).
    */
   private static bool $meminfo = false;
   private const int ADAPTIVE_CLOSE_MAX_BYTES = 3_072;

   // / HTTP
   public Header $Header;
   public Body $Body;
   // / Resources
   public Resources $Resources;

   /**
    * Construct a new Response instance.
    *
    * @param int $code The status code of the response.
    * @param array<string>|null $headers The headers of the response.
    * @param string $body The body of the response.
    */
   public function __construct (int $code = 200, null|array $headers = null, string $body = '')
   {
      $this->Package = null;

      $this->Request = null;
      $this->Router = null;
      $this->RouteParams = null;
      $this->routePath = '';
      $this->RouteMiddlewares = [];
      $this->Exchange = null;
      $this->Cancellation = null;
      $this->linked = false;
      $this->Route = null;
      $this->Owner = $this;
      $this->capturing = false;
      $this->Contexts = [];

      // * Config
      // ...

      // * Data
      $this->files = [];

      $this->source = null;
      $this->type = null;
      $this->cacheGeneration = Cache::$generation;
      $this->Scope = new stdClass;
      $this->scoped = false;

      // * Metadata
      // # Status
      $this->initied = false;
      $this->prepared = true;
      $this->processed = true;
      $this->sent = false;
      // # Deferred
      $this->deferred = false;
      $this->Fiber = null;
      $this->Deadline = null;
      // # State
      $this->chunked = false;
      $this->encoded = false;
      $this->hints = '';
      // # Type
      #$this->dynamic = false;
      #$this->static = false;
      $this->stream = false;

      // / HTTP
      $this->Header = new Header;
      $this->Body = new Body;
      // / Resources
      // ! Shared worker-level trampoline: `Resources` already tracks this
      //   response strongly until `release()` moves it to a weak reference
      //   (falling back to `substitute()` once gone), so cloning never pays
      //   a per-Response closure or `WeakReference` allocation.
      $Attacher = self::$Attacher ??= static fn (
         ResponseResource $Resource,
         self $Target,
      ): ResponseResource => $Target->attach($Resource);
      $this->Resources = new Resources($Attacher, $this);

      // @
      if ($code !== 200) {
         $this->code($code);
      }

      if ($headers !== null) {
         $this->Header->prepare($headers);
      }

      if ($body !== '') {
         $this->Body->raw = $body;
      }

      $this->touches = 0;
   }
   public function __clone ()
   {
      $SourceResponse = $this->Owner;
      $SourceRequest = $this->Request;
      $Cancellation = $this->Cancellation;
      $capturing = $this->capturing;
      // ! A source without an Owner is a deferred clone whose job ended (see
      //   loop()) or a detached stand-in (see substitute()). The clone was
      //   promoted before it was cloned for that job and its lifecycle is
      //   settled, so promote() would return exactly the Exchange this copy
      //   carries — or null, for a request-less one — and its cacheable flag
      //   is already false: a late copy keeps the finished tombstone. A
      //   stand-in carries no Exchange to keep.
      $Exchange = $SourceResponse === null
         ? $this->Exchange
         : $SourceResponse->promote();

      // ! Capture before this clone refers to itself (`Owner`): a refused
      //   capture throws out of `__clone`, and PHP never frees a clone that
      //   already referenced itself — every refused deferral would leak one
      if ($capturing && $SourceRequest !== null) {
         $this->Request = $SourceRequest->capture();
      }

      $this->Owner = $this;
      $this->Exchange = $Exchange;

      // ! A switch belongs to the response that negotiated it: a copy keeps
      //   the `101` status but never the protocol, and is answered `503` if
      //   it is emitted (`transfer()`)
      if ($this->Protocol !== null) {
         $this->Protocol = null;
      }
      if ($this->handshake !== []) {
         $this->handshake = [];
      }

      $this->Header = clone $this->Header;
      $this->Body = clone $this->Body;

      if ($capturing) {
         $this->capturing = false;
         // ! defer() assigns a fresh generation only after the clone and all
         //   resource forks succeed. Inheriting the parent's token here would
         //   let linking the child cancel its still-running parent.
         if ($this->Cancellation !== null) {
            $this->Cancellation = null;
         }
         if ($this->linked) {
            $this->linked = false;
         }
         if ($this->Route !== null) {
            $this->Route = null;
         }
      }
      else if ($SourceRequest !== null) {
         $this->Request = clone $SourceRequest;
         $SharedExchange = Exchange::share($SourceRequest, $this->Request);
         if ($SharedExchange !== null) {
            $Exchange = $SharedExchange;
            $this->Exchange = $SharedExchange;
         }
         // ! Request::__clone() scrubs protocol stream state for cache
         //   templates. A selected Response clone remains on the same stream.
         $this->Request->stream = $SourceRequest->stream;
      }

      // @ Ordinary application clones share an active scheduled generation.
      if ($capturing === false && $Cancellation !== null) {
         if (self::$BindRequest === null) {
            self::initialize();
         }
         $this->linked = true;
      }

      // # Deferred
      if ($this->Fiber !== null) {
         $this->Fiber = null;
      }
      if ($this->Deadline !== null) {
         $this->Deadline = null;
      }
      if ($this->Contexts !== []) {
         $this->Contexts = [];
      }
      if ($this->opening) {
         $this->opening = false;
      }
      $committed = $this->committed || ($Exchange !== null && $Exchange->committed && $Exchange->finished === false);
      if ($this->committed !== $committed) {
         $this->committed = $committed;
      }
      if ($this->Writer !== null) {
         $this->Writer = null;
      }
      if ($this->counted) {
         $this->counted = false;
      }
      if ($this->relaxed) {
         $this->relaxed = false;
      }
      if ($this->retired) {
         $this->retired = false;
      }
      if ($this->confined) {
         $this->confined = false;
      }
      if ($this->budget !== 0) {
         $this->budget = 0;
      }
      if ($this->cleaned) {
         $this->cleaned = false;
      }

      // / Resources
      $Attacher = self::$Attacher ??= static fn (
         ResponseResource $Resource,
         self $Target,
      ): ResponseResource => $Target->attach($Resource);
      $this->Resources = $this->Resources->fork($Attacher, $this);
   }
   /**
    * Get the specified property, mounted resource or content format.
    *
    * @param string $name The name of the property, mounted resource or content format to get.
    *
    * @return bool|string|int|array<mixed>|ResponseResource The value of the property or resource.
    */
   public function __get (string $name): bool|string|int|array|ResponseResource
   {
      // @ Construct Resource on demand — the single magic surface left:
      //   resource names are registry-defined (built-ins + user-defined),
      //   so they cannot become declared properties. Everything static
      //   ($code, ...) is a real property with asymmetric visibility.
      $Resource = $this->Resources->fetch($name);

      if ($Resource !== null) {
         return $Resource;
      }

      throw new InvalidArgumentException("Unknown response property or resource: {$name}");
   }

   /**
    * Prepare the response for sending.
    *
    * @param int $code The status code of the response.
    * @param array<string> $headers The headers of the response.
    * @param string $body The body of the response.
    *
    * @throws InvalidArgumentException On an informational status (1xx): only
    *    `hint()` emits a 103 and only `upgrade()` a 101 — a copy of an
    *    upgraded Response included.
    *
    * @return self The Response instance, for chaining 
    */
   public function __invoke (int $code = 200, array $headers = [], string $body = ''): self
   {
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            '__invoke() after open(): the response head was already committed.'
         );
      }

      // ! A 101 is never a status this sets: `code()` throws on any
      //   informational status (a copy that kept an upgrade's 101 included)
      //   and cancels a pending switch on any other
      if ($code !== $this->code || $this->Protocol !== null || $code < 200) {
         $this->code($code);
      }
      if ($headers !== []) {
         $this->Header->prepare($headers);
      }
      $this->Body->raw = $body;
      $this->touches++;

      return $this;
   }

   /**
    * Mount one response resource and bind it to this response scheduler.
    *
    * @template T of ResponseResource
    * @param T $Resource
    * @return T
    */
   public function mount (ResponseResource $Resource, null|string $name = null): ResponseResource
   {
      $parts = explode('\\', $Resource::class);
      $name ??= (string) array_pop($parts);

      return $this->Resources->set($name, $Resource);
   }

   /**
    * Reset the response to its initial state.
    *
    * @param Packages $Package
    * @param Request $Request
    *
    * @return void
    */
   public function reset (
      Packages $Package,
      Request $Request,
   ): void
   {
      $this->Package = $Package;

      if ($this->Request !== $Request) {
         $this->Request = $Request;
      }
      // ? No lifecycle lookup on the ordinary synchronous path. A public
      //   Received listener or a pre-reset clone has already bound the current
      //   Exchange through guard()/promote(); a core-only Exchange stays on the
      //   Request alias until an escape promotes it. Only a Response that
      //   still carries an older lifecycle needs the registry comparison and
      //   tombstone reset.
      $Exchange = $this->Exchange;
      if ($Exchange !== null && ($Exchange->finished || Exchange::fetch($Request) !== $Exchange)) {
         $this->Exchange = null;
      }
      if ($this->Cancellation !== null) {
         $this->Cancellation = null;
      }
      if ($this->linked) {
         $this->linked = false;
      }
      if ($this->Route !== null) {
         $this->Route = null;
      }
      if ($this->Owner !== $this) {
         $this->Owner = $this;
      }

      // * Data
      // # Content
      if ($this->source !== null) {
         $this->source = null;
      }
      if ($this->type !== null) {
         $this->type = null;
      }
      if ($this->trailers !== []) {
         $this->trailers = [];
      }
      $this->cache = 0;
      $this->cacheable = true;
      $this->cacheGeneration = Cache::$generation;
      // ? Realloc Scope only when the previous request actually scoped a
      //   resource into it — non-scoped routes skip the per-request alloc.
      if ($this->scoped) {
         $this->Scope = new stdClass;
         $this->scoped = false;
      }
      if ($this->content !== '') {
         $this->content = '';
      }
      if ($this->files !== []) {
         $this->files = [];
      }

      // * Metadata
      // # State (sets)
      $this->chunked = false;
      $this->encoded = false;
      if ($this->hints !== '') {
         $this->hints = '';
      }
      // # Type (set)
      $this->stream = false;
      // # Status (sets ...)
      $this->initied = false;
      $this->prepared = true;
      $this->processed = true;
      $this->sent = false;
      // # Deferred
      $this->deferred = false;
      if ($this->cleaned) {
         $this->cleaned = false;
      }
      // NOTE: $this->Fiber is intentionally left untouched (deferred work runs
      // on a private clone). Guard `$opening`/`$committed`/`$Writer` behind a
      // cold zero-write branch so buffered requests pay zero stores while direct
      // `reset()` callers or an accidentally returned opened clone cannot poison
      // subsequent requests.
      if ($this->committed || $this->opening) {
         $this->opening = false;
         $this->committed = false;
         $this->Writer = null;
         $this->budget = 0;
         $this->relaxed = false;
         $this->retired = false;
         if ($this->confined) {
            $this->confined = false;
            if (self::$Confines !== null && isSet(self::$Confines[$this])) {
               self::$Confines[$this]->release();
               unset(self::$Confines[$this]);
            }
         }
         if ($this->counted) {
            $this->counted = false;
            if (self::$streams > 0) {
               self::$streams--;
            }
         }
      }
      $this->Header->clean();
      if ($this->Body->raw !== '') {
         $this->Body->raw = '';
      }
      // ? The registry publishes whether it has anything to drop. Reading the
      //   flag here skips the call frame itself on routes that mount no
      //   resource; a subtype always reports true, so its override still runs.
      $Resources = $this->Resources;
      if ($Resources->resettable) {
         $Resources->reset();
      }

      // ! Also drops a switch the previous request left pending: only a
      //   `101` carries one, and code() cancels it
      if ($this->code !== 200) {
         $this->code(200);
      }
      $this->touches = 0;
   }

   /**
    * Make this response ineligible for worker-shared route-cache storage.
    *
    * The state is one-way for the current request and survives cloning, which
    * protects deferred completion after the synchronous encoder has returned.
    */
   public function guard (): void
   {
      // @ Received runs before reset() against the persistent Response. The
      //   encoder binds the current transport/request generation explicitly so
      //   an HTTP/2 listener cannot clone the previous stream or Cancellation.
      //   Ordinary cache guards have no context and perform no lifecycle read.
      $Context = Exchange::capture($this);
      if ($Context !== null) {
         $this->Package = $Context['Package'];
         $this->Request = $Context['Request'];
         $this->Exchange = $Context['Exchange'];
         $this->Cancellation = null;
         $this->linked = false;
         $this->Owner = $this;
      }

      $this->cacheable = false;
   }

   /**
    * Promote this response to a correlated lifecycle on first escape.
    */
   private function promote (): null|Exchange
   {
      // ! The escape marker belongs to the source even when an observed
      //   Exchange already exists. A clone may defer while the persistent
      //   source itself remains synchronous; the next Request must still
      //   detach this generation's reusable alias.
      $this->cacheable = false;

      $Exchange = $this->Exchange;
      if ($Exchange !== null) {
         return $Exchange;
      }

      $Request = $this->Request;
      if ($Request === null) {
         return null;
      }

      $Exchange = Exchange::open($Request);

      $this->Exchange = $Exchange;

      return $Exchange;
   }

   /**
    * Bind a deferred exchange to both transport and HTTP/2 stream teardown.
    */
   private function retain (
      Cancellation $Cancellation,
      null|Scope $ConnectionScope = null,
      null|Connection $Connection = null,
   ): void
   {
      if ($Connection === null) {
         $Package = $this->Package;
         if ($Package === null) {
            return;
         }
         if (self::$reboundBound === false) {
            self::alias();
         }
         $Connection = (self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection;
      }

      if ($Cancellation->retain($Connection, $ConnectionScope) === false) {
         return;
      }

      $Request = $this->Request;
      if ($Request === null || $Request->stream === 0) {
         return;
      }

      $Package = $this->Package;
      if ($Package === null) {
         return;
      }

      $H2 = $Package->decoded;
      if ($H2 instanceof Decoder_HTTP2 === false) {
         return;
      }

      $Stream = $H2->Streams[$Request->stream] ?? null;
      if ($Stream === null) {
         $Cancellation->cancel();

         return;
      }

      $Cancellation->retain($Stream);
   }

   /**
    * Attach one response resource to this response lifecycle.
    */
   private function attach (ResponseResource $Resource): ResponseResource
   {
      if ($Resource instanceof DatabaseResource) {
         $Resource->bind($this);
         $Resource->scope($this->Scope);
         $this->scoped = true;
      }

      if ($Resource instanceof SSEResource) {
         // @ Mounting SSE is the first possible out-of-band escape. Promote
         //   lazily here so ordinary responses never pay lifecycle setup.
         $this->promote();
         // ! The stream's callbacks read this Request while it runs, and SSE
         //   takes no snapshot: keep its head when the response is written —
         //   a HEAD response ends at its head and never streams
         if ($this->Request?->method !== 'HEAD') {
            $this->Request?->pin();
         }
         // ! Pass the owner: a carried instance must follow the response it is
         //   being attached to, or it keeps observing the generation of the one
         //   that mounted it.
         $Resource->bind($this->Package, $this->Request, $this);
      }

      if ($Resource instanceof Scheduling) {
         // ! Weak: the bridge rides on a resource this response owns, so a
         //   bridge bound to `$this` closed a cycle back to it. The response
         //   outlives every wait its own work makes — the job holds it. A
         //   bridge called once the response is gone (its resource was kept
         //   without it) suspends nothing, as a wait from outside the job
         //   never did, and answers for a fresh detached stand-in on every
         //   call (see substitute()). `$parked` tells the resource which of
         //   the two it got.
         $Reference = WeakReference::create($this);
         $Resource->schedule(static function (mixed $value = null) use ($Reference): self {
            return ($Reference->get() ?? self::substitute())->suspend($value);
         });
      }

      return $Resource;
   }
   /**
    * Build the detached stand-in answered for once the response a hook, a
    * resource or a registry was bound to is gone — the contract
    * `Resource\Releasable` describes. The one builder: `Resource\Releasable`
    * and `Resources` reach it bound to this scope, so every stand-in has
    * this shape.
    *
    * Fresh on every call: nothing one late call writes reaches another.
    * Deferred and bound to no request, so neither encoder serializes it or
    * adopts it as the worker's Response, and a recovery boundary that returns
    * it declines (see rescue()); with no transport it hints, defers and
    * streams nothing. It refers to nothing that leads back to it — no Owner,
    * a released registry, a Header that builds its Cookies only when read —
    * so refcounting frees it the moment its caller lets go: a weak edge to it
    * never outlives that. Its Header goes with it only while no late call has
    * built that Header's Cookies: the first read builds them
    * (`Header::__get()`), and they refer back to the Header — that pair is
    * then left to the cycle collector.
    *
    * @internal
    */
   public static function substitute (): self
   {
      $Inert = new self;
      $Inert->deferred = true;

      // ! Undo every edge the constructor built back into the stand-in
      $Inert->Owner = null;
      $Inert->Resources->release();
      // ! The constructor built the exact Header class, whose Cookies refer
      //   back to it: unset, they are built again on first read (`__get`)
      unset($Inert->Header->Cookies); // @phpstan-ignore unset.possiblyHookedProperty

      // :
      return $Inert;
   }

   // # Authentication
   /**
      * Build an HTTP authentication challenge response.
      *
      * Sets status `401 Unauthorized` and emits the correct `WWW-Authenticate`
      * header for supported response authentication descriptors. Bearer/JWT
      * challenges are owned by router authentication guards.
    *
    * @param Authentication $Method The authentication method to use.
    *
    * @return self The Response instance, for chaining
    */
   public function authenticate (Authentication $Method): self
   {
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'authenticate() after open(): the response head was already committed.'
         );
      }

      $this->code( 401);

      if ($Method instanceof Authentication\Basic) {
         // ! RFC 9110 quoted-string: escape the backslash first, then the quote
         $realm = str_replace(['\\', '"'], ['\\\\', '\\"'], $Method->realm);
         $this->Header->set('WWW-Authenticate', "Basic realm=\"{$realm}\"");
      }

      return $this;
   }
   /**
    * Appends the provided data to the body of the response.
    *
    * @param mixed $body The data that should be appended to the response body.
    *
    * @throws LogicException When a protocol switch is pending (`upgrade()`):
    *    the connection leaves HTTP when this response is emitted, so the body
    *    would never be written.
    *
    * @return self The Response instance, for chaining
    */
   public function append ($body): self
   {
      // ? A protocol switch is pending: the connection leaves HTTP when this
      //   response is emitted, and no body may follow it
      if ($this->Protocol !== null) {
         throw new LogicException(
            'append() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'append() after open(): the response head was already committed; write chunks through the Writer.'
         );
      }

      $this->initied = true;

      $current = is_string($this->content) ? $this->content : '';
      $this->content = $current . $this->Body->stringify($body) . "\n";
      $this->touches++;

      return $this;
   }

   /**
    * Compresses the response body using the specified method.
    *
    * @param string $raw The raw response content.
    * @param string $method The compression method to use (gzip, deflate, or compress).
    * @param int $level The level of compression.
    * @param int|null $encoding The optional encoding type.
    *
    * @return string|false The compressed content or false on failure.
    */
   public function compress (string $raw, string $method = 'gzip', int $level = 9, null|int $encoding = null): string|false
   {
      $encoded = false;
      $deflated = false;
      $compressed = false;

      try {
         switch ($method) {
            case 'gzip':
               $encoding ??= ZLIB_ENCODING_GZIP;
               $encoded = @gzencode($raw, $level, $encoding);
               break;
            case 'deflate':
               $encoding ??= ZLIB_ENCODING_RAW;
               $deflated = @gzdeflate($raw, $level, $encoding);
               break;
            case 'compress':
               $encoding ??= ZLIB_ENCODING_DEFLATE;
               $compressed = @gzcompress($raw, $level, $encoding);
               break;
         }
      }
      catch (Throwable) {
         // ...
      }

      if ($encoded) {
         $this->encoded = true;
         $this->Header->set('Content-Encoding', 'gzip');
         return $encoded;
      }
      else if ($deflated) {
         $this->encoded = true;
         $this->Header->set('Content-Encoding', 'deflate');
         return $deflated;
      }
      else if ($compressed) {
         $this->encoded = true;
         $this->Header->set('Content-Encoding', 'gzip');
         return $compressed;
      }

      return false;
   }

   /**
    * Send an interim `103 Early Hints` response (RFC 8297) carrying `Link`
    * header values, so clients preload assets while the final response is
    * still being produced. Repeatable — each call emits one interim
    * response directly on the transport; the final response is unaffected.
    *
    * @param string|array<string> $links One or more `Link` header values
    *                                    (e.g. `'</app.css>; rel=preload; as=style'`).
    *
    * @return self The Response instance, for chaining
    */
   public function hint (string|array $links = []): self
   {
      // ? No transport bound (detached contexts), final response already
      //   sent, generation settled/cancelled, or a protocol switch pending
      //   (`upgrade()`): a 103 never precedes a 101 or writes after cancel
      $Package = $this->Package;
      $Request = $this->Request;
      if (
         $Package === null
         || $Request === null
         || $this->sent
         || $this->opening
         || $this->committed
         || $this->Exchange?->committed === true
         || $this->Protocol !== null
         || $this->Cancellation?->settled === true
         || $this->Exchange?->finished === true
      ) {
         return $this;
      }
      // ? Interim responses are HTTP/1.1+ (RFC 8297)
      if ($Request->protocol === 'HTTP/1.0') {
         return $this;
      }

      // ! Link header lines (CRLF-stripped — response-splitting guard)
      $lines = '';
      foreach ((array) $links as $link) {
         $link = str_replace(["\r", "\n"], '', (string) $link);

         if ($link === '') {
            continue;
         }

         // ? Same forbidden-octet gate the final response applies. Stripping
         //   CR/LF alone still let NUL, vertical tab and the rest of the C0
         //   range onto the interim wire.
         if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $link) === 1) {
            continue;
         }

         $lines .= "Link: {$link}\r\n";
      }

      // ? Nothing to hint — a Link-less 103 is useless wire chatter
      if ($lines === '') {
         return $this;
      }

      // # HTTP/2 — interim HEADERS frame(s) without END_STREAM (§8.1)
      if ($Request->stream !== 0) {
         $H2 = $Package->decoded;

         // ? Stream already reset or head committed — the hint has no destination
         if (
            $H2 instanceof Decoder_HTTP2 === false
            || isSet($H2->Streams[$Request->stream]) === false
            || $H2->Streams[$Request->stream]->responded
         ) {
            return $this;
         }

         // ! Flush pending control frames in the same write — the outbox
         //   piggybacks on the next response write, which would defeat "early"
         $block = $H2->prepend() . Encoder_HTTP2::compress(103, $lines, null);
         $buffer = $H2->outbox
            . Encoder_HTTP2::pack($Request->stream, $block, $H2->Remote->frame);
         $H2->outbox = '';

         if (self::$reboundBound === false) {
            self::alias();
         }
         $Socket = ((self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection)->Socket;
         if (is_resource($Socket) === false) {
            return $this;
         }
         $Package->writing($Socket, strlen($buffer), $buffer);
         $this->touches++;

         return $this;
      }

      // # HTTP/1.1 — literal interim head, written before the final response
      //   bytes (never routed through code()/the wire cache)
      $head = "HTTP/1.1 103 Early Hints\r\n{$lines}\r\n";
      if (self::$reboundBound === false) {
         self::alias();
      }
      $Socket = ((self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection)->Socket;
      if (is_resource($Socket) === false) {
         return $this;
      }
      $Package->writing($Socket, strlen($head), $head);

      // ! Remember the interim bytes — stash() prepends them to the route
      //   cache entry, so warm hits replay the exact cold-request wire
      $this->hints .= $head;

      return $this;
   }

   /**
    * Redirects to a new URI. Default return is 307 for GET (Temporary Redirect) and 303 (See Other) for POST.
    *
    * @param string $URI The new URI to redirect to.
    * @param ?int $code The HTTP status code to use for the redirection.
    *
    * @return self The Response instance, for chaining.
    *
    * ⚠️  SECURITY: Open Redirect risk.
    * Never pass user-supplied input directly to this method without validation.
    * If the redirect target may be controlled by the user (e.g., a ?next= parameter),
    * validate that the URI is relative or matches an explicitly allowed host before
    * calling redirect(). Example:
    *
    *   $next = $Request->queries['next'] ?? '/';
    *   if (!str_starts_with($next, '/')) {
    *       $next = '/'; // reject external URLs
    *   }
    *   $Response->redirect($next);
    */
   public function redirect (string $URI, int|null $code = null, bool $allowExternal = false): self
   {
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'redirect() after open(): the response head was already committed.'
         );
      }

      // ! Reject before any redirect classification or header normalization.
      //   Header::set() removes CR/LF and permits HTAB, so sanitizing there can
      //   join a split executable scheme after this method has already checked
      //   it. Backslash is also rejected in both modes because URL consumers
      //   can reinterpret it as a path separator.
      if (preg_match('/[\x00-\x1F\x7F\\\\]/', $URI) === 1) {
         $URI = '/';
      }

      // ! Always block executable/local schemes. Modern browsers can refuse
      //   these redirects, but embedded and non-browser consumers vary; the
      //   Response contract must never emit them as Location.
      if (preg_match('#^\s*(?:javascript|data|vbscript|file)\s*:#i', $URI) === 1) {
         $URI = '/';
      }

      // ! Block external redirects by default (open-redirect prevention)
      if ($allowExternal === false) {
         // @ Reject:
         //   - empty / not-leading-`/` targets (`\\evil.com`, `evil.com`)
         //   - protocol-relative `//evil.com`
         //   The common guard above already rejects every control byte and
         //   backslash in both internal and external modes.
         if (
            $URI === ''
            || $URI[0] !== '/'
            || (isset($URI[1]) && $URI[1] === '/')
         ) {
            $URI = '/';
         }
      }

      // !?
      switch ($code) {
         case 300: // Multiple Choices
         case 301: // Moved Permanently
         case 302: // Found (or Moved Temporarily)
         case 303: // See Other
         case 307: // Temporary Redirect
         case 308: // Permanent Redirect

            break;
         default:
            $code = null;
      }

      // # Set default code
      if ($code === null) {
         $code = match (WPI->Request->method) {
            'POST' => 303, // See Other
            default => 307 // Temporary Redirect
         };
      }

      // @
      $this->code( $code);
      $this->Header->set('Location', $URI);
      $this->end();

      return $this;
   }
   /**
    * Set the HTTP Server Response code.
    *
    * @param int $code 
    *
    * @return self The Response instance, for chaining 
    */
   public function code (int $code): self
   {
      if ($this->committed || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'code() after open(): the response head was already committed.'
         );
      }
      // ? Informational statuses (1xx) are interim by definition (RFC 9110
      //   §15.2) — they can never terminate an exchange as the final
      //   status: HTTP/1.1 would serialize a lone 1xx head with
      //   Content-Length/body and HTTP/2 would END_STREAM it; clients keep
      //   waiting for the missing final response either way. 101 is not
      //   even interim-then-final: it hands the connection to another
      //   protocol, which only `upgrade()` does — it negotiates with the
      //   protocol and switches when the response is emitted.
      if ($code >= 100 && $code < 200) {
         throw new InvalidArgumentException(
            "Informational status {$code} cannot be a final response status — use hint() for 103 Early Hints and upgrade() for a protocol switch (101)."
         );
      }

      $message = HTTP::RESPONSE_STATUS[$code] ?? null;

      // ? Fail loud on every other unsupported value — one stable
      //   exception for below-100 garbage and unmapped codes alike,
      //   instead of a silent fallback or an undefined-key error
      if ($message === null) {
         throw new InvalidArgumentException(
            "Invalid HTTP response status code: {$code}."
         );
      }

      // * Data
      // @ status
      $this->code = $code;
      // ? A status set after `upgrade()` cancels the switch
      if ($this->Protocol !== null) {
         $this->Protocol = null;
         $this->handshake = [];
      }

      // * Metadata
      // @ status
      $this->message = $message;
      $this->status = "$code $message";
      $this->response = parent::PROTOCOL . ' ' . $this->status;
      $this->touches++;

      return $this;
   }
   /**
    * Send the response
    *
    * @param mixed|null $body The body of the response.
    * @param mixed ...$options Additional options for the response
    *
    * @throws LogicException When a protocol switch is pending (`upgrade()`):
    *    the connection leaves HTTP when this response is emitted, so the body
    *    would never be written.
    *
    * @return Response The Response instance, for chaining
    */
   public function send (mixed $body = null, mixed ...$options): self
   {
      // ? A protocol switch is pending: the connection leaves HTTP when this
      //   response is emitted, and no body may follow it
      if ($this->Protocol !== null) {
         throw new LogicException(
            'send() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'send() after open(): the response head was already committed; write chunks through the Writer.'
         );
      }
      // ?
      if ($this->sent === true) {
         return $this;
      }

      // @ Output
      if ($body === null) {
         $body = $this->Body->raw !== ''
            ? $this->Body->raw
            : $this->content;
      }

      $this->Body->raw = is_string($body) ? $body : $this->Body->stringify($body);

      $this->sent = true;

      return $this;
   }
   /**
    * Start a file upload from the Server to the Client
    *
    * Neither protocol keeps the descriptor open while the response is parked,
    * so the transport reopens this pathname per write quantum and validates
    * every reopen against the identity captured here. Two consequences the
    * caller owns:
    *
    * - a file modified while it is being streamed aborts the response — there
    *   is no way to tell an append from a rewrite through `stat` alone, so
    *   snapshot anything under concurrent modification before serving it;
    * - the served tree must live on a filesystem with stable `st_dev`/`st_ino`.
    *   Mounts that regenerate inodes are indistinguishable from a swap.
    *
    * @param string $file The project-relative file path to upload.
    * @param int $offset The data offset.
    * @param int|null $length The length of the data to upload.
    * @param bool $close Close the connection after sending (HTTP/1.x: the
    *        answer says `Connection: close` and nothing pipelined behind it
    *        is handled). An HTTP/2 stream ends only itself, and a `HEAD`
    *        answer sends no file, so both keep the connection.
    *
    * @throws LogicException When a protocol switch is pending (`upgrade()`):
    *    the connection leaves HTTP when this response is emitted, so the file
    *    would never be written.
    *
    * @return Response The Response instance, for chaining
    */
   public function upload (string $file, int $offset = 0, null|int $length = null, bool $close = true): self
   {
      // ? A protocol switch is pending: the connection leaves HTTP when this
      //   response is emitted, and no file may follow it
      if ($this->Protocol !== null) {
         throw new LogicException(
            'upload() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'upload() after open(): the response head was already committed; write chunks through the Writer.'
         );
      }
      // ?!
      if ( !defined('BOOTGLY_PROJECT') ) {
         throw new Error('HTTP_Server_CLI must be started through a Project. BOOTGLY_PROJECT is not defined.');
      }

      $File = new File(BOOTGLY_PROJECT->path . Path::normalize($file), base: BOOTGLY_PROJECT->path);

      // ! Reading `readable` forces pathify(), which is what runs guard()'s
      //   realpath() jail check. Both it and is_file() answer from PHP's stat
      //   and realpath caches (realpath_cache_ttl defaults to 120s), so a
      //   long-lived worker would keep approving a name that has since become
      //   a symlink. Drop the cached answer first.
      clearstatcache(true, $File->file);

      if ($File->readable === false) {
         $this->code( 403);
         return $this;
      }

      // ! guard() computed the resolved path and threw it away — pathify()
      //   stores the symbolic one. Recover it and use it from here on: a
      //   resolved path has no symlink component left for a later flip to
      //   redirect, so the transport reopens the name the jail approved
      //   rather than a name that merely pointed there once.
      $path = realpath($File->file);
      if ($path === false) {
         $this->code(403);
         return $this;
      }

      // ! Capture filesystem identity and metadata from one opened handler.
      //   Neither protocol parks the descriptor, so every later reopen —
      //   `Packages::uploading()` for HTTP/1, `Encoder_HTTP2::queue()` and
      //   `Decoder_HTTP2::open()` for HTTP/2 — rejects pathname replacement
      //   by comparing against this stat before reading a byte.
      $Handler = @fopen($path, 'rb');
      if ($Handler === false) {
         $this->code(403);
         return $this;
      }
      try {
         $state = @fstat($Handler);
      }
      finally {
         @fclose($Handler);
      }
      if (
         $state === false
         || ($state['mode'] & 0170000) !== 0100000
      ) {
         $this->code( 500);
         return $this;
      }
      $size = $state['size'];
      $identity = [
         'device' => $state['dev'],
         'inode' => $state['ino'],
         'mode' => $state['mode'],
         'size' => $size,
         'modified' => $state['mtime'],
         'changed' => $state['ctime'],
      ];

      // @ Prepare HTTP headers
      $this->Header->prepare([
         'Last-Modified' => gmdate('D, d M Y H:i:s \G\M\T', $state['mtime']),
         // Cache
         'Cache-Control' => 'no-cache, must-revalidate',
         'Expires' => '0',
      ]);

      // @ Return null Response if client Purpose === prefetch
      if (WPI->Request->Header->get('Purpose') === 'prefetch') {
         $this->code(204);
         $this->Header->set('Cache-Control', 'no-store');
         $this->Header->set('Expires', '0');
         return $this;
      }

      $ranges = [];
      $parts = [];
      // ! A client that sent a Range field is answered with 206 whatever it
      //   selected, including every byte. The server-initiated branch below
      //   decides this for itself, because there `upload($file)` with no
      //   window at all is the common case and it is a whole representation.
      $partial = true;
      $Range = WPI->Request->Header->get('Range');

      if (is_string($Range) && $Range !== '') {
         // @ Parse Client range requests
         $ranges = WPI->Request->range($size, $Range, combine: true);

         switch ($ranges) {
            case -2: // Malformed Range header string (no `=`) — rejected
               //   with a real 400: RFC 9110 §14.2 allows ignore or reject,
               //   and 416 would presuppose a parseable ranges-specifier.
               $this->end(400);
               return $this;
            case -1:
               $this->end(416, (string) $size);
               return $this;
            default:
               if (! is_array($ranges)) {
                  return $this;
               }

               /** @var mixed $type */
               $type = array_pop($ranges);
               // @ Check Range type
               if (! is_string($type) || $type !== 'bytes') {
                  $this->end(416, (string) $size);
                  return $this;
               }

               $selected = 0;
               /** @var array<int, array{start:int,end:int}> $ranges */
               foreach ($ranges as $range) {
                  $start = $range['start'];
                  $end = $range['end'];

                  $offset = $start;
                  $length = $end - $start + 1;
                  if ($length > $size - $selected) {
                     $this->end(416, (string) $size);
                     return $this;
                  }
                  $selected += $length;

                  $parts[] = [
                     'offset' => $offset,
                     'length' => $length
                  ];
               }
         }
      }
      else {
         // @ Set User offset / length
         $bytes = $length ?? $size - $offset;

         // ? A server-chosen window is a programming input, not a client
         //   request — there is no Range field to answer 416 to. One the
         //   representation cannot satisfy is refused here, at the source,
         //   instead of being advertised in a Content-Length the transport
         //   has to abandon mid-message once the head is already committed.
         //   A zero-length window of a non-empty representation is refused
         //   too: it has no last byte, so no Content-Range can describe it
         //   in a 206. Only the whole empty representation stays a 200.
         if (
            $offset < 0
            || $offset > $size
            || $bytes < 0
            || $bytes > $size - $offset
            || ($bytes === 0 && $size > 0)
         ) {
            $this->code(500);
            return $this;
         }

         // ! `end` is an OFFSET here, exactly as on the client-Range path
         //   above: the last byte sent, not a count. Storing the length in
         //   this slot is what produced `bytes 10-5/62` for a five-byte
         //   window at offset 10.
         $ranges[] = [
            'start' => $offset,
            'end' => $offset + $bytes - 1
         ];
         $parts[] = [
            'offset' => $offset,
            'length' => $bytes
         ];

         // ? Only a window narrower than the representation is partial
         //   content. A client Range field, by contrast, is always answered
         //   with 206 — even when it selects every byte.
         $partial = $offset !== 0 || $bytes !== $size;
      }

      // ! Header
      $rangesCount = count($ranges);
      // @ Set Content Length Header
      if ($rangesCount === 1) {
         $this->Header->set('Content-Length', (string) $parts[0]['length']);
      }
      // @ Set HTTP range requests Headers
      $pads = [];
      if (! empty($ranges) && $partial) {
         // @ Set Response status
         $this->code(206); // 206 Partial Content

         if ($rangesCount > 1) { // @ HTTP Multipart ranges
            $boundary = str_pad(
               string: (string) ++WPI->Request::$multiparts,
               length: 20,
               pad_string: '0',
               pad_type: STR_PAD_LEFT
            );

            $this->Header->set('Content-Type', 'multipart/byteranges; boundary=' . $boundary);

            $length = 0;
            foreach ($ranges as $index => $range) {
               $start = $range['start'];
               $end = $range['end'];

               $prepend = <<<HTTP_RAW
               \r\n--$boundary
               Content-Type: application/octet-stream
               Content-Range: bytes {$start}-{$end}/{$size}\r\n\r\n
               HTTP_RAW;

               $append = null;
               if ($index === $rangesCount - 1) {
                  $append = <<<HTTP_RAW
                  \r\n--$boundary--\r\n
                  HTTP_RAW;
               }

               $length += $parts[$index]['length'];
               $length += strlen($prepend);
               $length += strlen($append ?? '');

               $pads[] = [
                  'prepend' => $prepend,
                  'append' => $append
               ];
            }

            $this->Header->set('Content-Length', (string) $length);
         }
         else { // @ HTTP Single part ranges
            $start = $ranges[0]['start'];
            $end = $ranges[0]['end'];

            $this->Header->set('Content-Range', "bytes {$start}-{$end}/{$size}");
         }
      }
      else {
         $this->Header->set('Accept-Ranges', 'bytes');
      }
      // @ Set Content-Disposition Header
      if ($rangesCount === 1) {
         $this->Header->set('Content-Type', 'application/octet-stream');
         $this->Header->set('Content-Disposition', 'attachment; filename="'.$File->basename.'"');
      }
      // @ Build Response Header
      #$this->Header->build();

      // @ Prepare upstream
      $this->stream = true;
      // @ Prepare writing
      $this->files[] = [
         'file' => $path, // @ Set resolved file path to open handler
         'identity' => $identity,

         'parts' => $parts,
         'pads' => $pads,

         'close' => $close
      ];

      $this->sent = true;

      return $this;
   }
   /**
    * Switch this request's connection to another protocol with `101
    * Switching Protocols` — a WebSocket endpoint (`WS_Server_CLI\Upgrade`),
    * so the router and the endpoint share one port.
    *
    * Nothing is written here. The protocol checks the request (for a
    * WebSocket: the handshake, the Origin and the identity) and answers:
    *
    * - accepted: the status is `101`, and the switch happens when the
    *   response is emitted — after every middleware and the `Handled` event.
    *   Only the `Set-Cookie` lines the response's head would carry — queued,
    *   set as a field, prepared or preset — travel with the `101`;
    *   a status set afterwards (`code()`, `__invoke()`, `redirect()`…) or a
    *   replaced response cancels the switch and is sent as it is;
    * - refused: a normal response with the protocol's status (`400`, `403`,
    *   `417`, `426`…) and header fields, which the route may still change.
    *
    * Refused too, before the protocol is asked: a request on an HTTP/2
    * stream or with a body (`400`), and a worker that is draining or
    * recycling (`503`).
    *
    * After an accepted upgrade, `hint()` sends nothing, and `defer()`,
    * `send()`, `append()`, `upload()`, `View->render()` and an SSE stream
    * throw.
    *
    * An accepted upgrade opens the request's lifecycle, as a `clone`,
    * `defer()` or an SSE stream does: what observes it (the `AccessLog`
    * middleware, telemetry) settles on the outcome of the switch — `101`,
    * none when the protocol fails to take the connection, or the `503` a
    * switch that no longer holds is answered with.
    *
    * @param Protocol $Protocol The protocol endpoint to switch to.
    *
    * @return self The Response instance, for chaining
    *
    * @throws LogicException When this Response is bound to no request, was
    *    already upgraded, sent, streamed or hinted (a `103` left), already
    *    handed its answer to deferred work (`defer()` — the deferred work's
    *    own Response may upgrade), or belongs to another generation than the
    *    one running.
    */
   public function upgrade (Protocol $Protocol): self
   {
      // ? A switch needs the transport and the request it answers
      $Request = $this->Request;
      if ($this->Package === null || $Request === null) {
         throw new LogicException(
            'upgrade() needs a Response bound to a request: upgrade the Response the route received.'
         );
      }
      // ? One switch, and nothing of the response on the wire before it
      if ($this->Protocol !== null) {
         throw new LogicException('upgrade() was already called on this Response.');
      }
      if (
         $this->sent
         || $this->stream
         || $this->deferred
         || $this->opening
         || $this->committed
         || $this->Exchange?->committed === true
      ) {
         throw new LogicException(
            'upgrade() after the response was sent, streamed, committed or deferred: the connection already answers HTTP.'
         );
      }
      if ($this->hints !== '') {
         throw new LogicException(
            'upgrade() after hint(): an interim 103 already left, and a 101 never follows one.'
         );
      }
      // ? Only this request's running generation may switch its connection:
      //   a stale clone, or a sibling invoked from another Fiber, never does
      $Exchange = $this->Exchange;
      if ($Exchange?->finished) {
         throw new LogicException('upgrade() on a Response whose request already ended.');
      }
      $Lease = $Exchange?->Lease;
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
         throw new LogicException(
            'upgrade() outside the generation that answers this request.'
         );
      }

      // ? Refused as normal responses: a draining worker takes no new
      //   long-lived connection, an HTTP/2 stream cannot switch (RFC 8441 is
      //   not supported), and the bytes after the head are frames, never a body
      if (TCP_Server_CLI::$draining || TCP_Server_CLI::$recycling) {
         return $this->code(503);
      }
      if ($Request->stream !== 0) {
         return $this->code(400);
      }
      if ($Request->Body->length > 0 || isSet($Request->headers['transfer-encoding'])) {
         return $this->code(400);
      }

      // @ The protocol decides
      $fields = [];
      $code = $Protocol->negotiate($Request, $fields);
      if ($code !== 101) {
         $this->code($code);
         foreach ($fields as $name => $value) {
            if (is_string($value)) {
               $this->Header->set($name, $value);
            }
         }

         return $this;
      }

      // @ Accepted: the status is set here — `code()` refuses every 1xx
      $this->code = 101;
      $this->message = HTTP::RESPONSE_STATUS[101];
      $this->status = "101 {$this->message}";
      $this->response = parent::PROTOCOL . " {$this->status}";
      $this->Protocol = $Protocol;
      $this->handshake = $fields;
      // ! The outcome is known only when the response is emitted: give the
      //   switch a lifecycle to settle, so a synchronous route's observers
      //   (`AccessLog`) wait for it instead of taking the `101` as final
      $this->promote();

      // :
      return $this;
   }
   /**
    * Store this response's built wire bytes in the route response cache.
    *
    * Consumes the per-request `cache` TTL stamp (set by the Router dispatcher
    * wrapper) and stores only when the exchange is safely cacheable: GET over
    * HTTP/1.1, status 200, plain identity body, no credentials on the request
    * and no cookies on the response. A request that asked to close never
    * stores: its wire carries `Connection: close`, which every keep-alive hit
    * would replay.
    */
   public function stash (string $buffer): void
   {
      // ! Consume the per-request TTL stamp
      $TTL = $this->cache;
      $this->cache = 0;

      // ?
      $Request = $this->Request;

      // ? `$this->stream` below is NOT what keeps a file response out of the
      //   cache — it is always false here, because `Raw::encode()` clears it
      //   before returning and every caller stashes afterwards. A streamed
      //   response is refused through `cacheable`, which `encode()` clears at
      //   the point it diverts the body to the transport. The read is kept as
      //   a cheap backstop for a future caller that stashes mid-encode.
      if (
         $TTL <= 0
         || $this->cacheable === false
         || $this->cacheGeneration !== Cache::$generation
         || $Request === null
         || $Request->method !== 'GET'
         || $Request->protocol !== 'HTTP/1.1'
         || $Request->closeConnection
         || self::throttle()
         || $this->code !== 200
         || $this->stream || $this->chunked || $this->encoded || $this->trailers !== []
      ) {
         return;
      }

      // ? Reserved ACME HTTP-01 namespace never stores — mirrors the
      //   encoders' fetch guard: a cached entry must never shadow the
      //   built-in responder's token/404 semantics
      if (strncmp($Request->URI, Challenge::PREFIX, 28) === 0) {
         return;
      }

      // ? Credentialed exchanges and cookie-setting responses never cache
      //   (request header fields are lowercase-normalized by the decoder)
      $fields = $Request->headers;

      if (isSet($fields['cookie']) || isSet($fields['authorization'])) {
         return;
      }

      // ? TrustedProxy consumes these fields after the early cache lookup and
      //   may change application address/scheme according to a route-specific
      //   peer allowlist. The generic cache cannot reproduce that trust
      //   decision, so forwarded requests may read only their distinct key
      //   namespace (above) and never seed a reusable representation.
      if (
         isSet($fields['x-forwarded-proto'])
         || isSet($fields['x-forwarded-for'])
         || isSet($fields['x-real-ip'])
      ) {
         return;
      }
      // ? The same for the forwarding fields a TrustedProxy was configured to
      //   read (`header`/`relay`, e.g. CF-Connecting-IP)
      foreach (Cache::$forwarded as $name => $_) {
         if (isSet($fields[$name])) {
            return;
         }
      }

      // ? A Set-Cookie under ANY casing and from ANY serialization source
      //   blocks storage. The canonical cookie API (Cookies::append → Session,
      //   Remember, applications) emits through Header::queue() — it never
      //   touches $fields — so an exact fields-only key check caches one
      //   client's session cookie and replays it to every other client.
      $Header = $this->Header;

      foreach ($Header->fields as $name => $_) {
         if (strcasecmp((string) $name, 'Set-Cookie') === 0) {
            return;
         }
      }
      foreach ($Header->prepared as $name => $_) {
         if (strcasecmp((string) $name, 'Set-Cookie') === 0) {
            return;
         }
      }
      foreach ($Header->queued as $line) {
         if (strncasecmp($line, 'set-cookie:', 11) === 0) {
            return;
         }
      }
      // ? Worker-persistent presets serialize too — but a preset masked by
      //   remove() is NOT serialized for this response, so it must not
      //   block storage
      $masked = $Header->masked;
      foreach ($Header->preset as $name => $_) {
         if (
            strcasecmp((string) $name, 'Set-Cookie') === 0
            && isSet($masked[strtolower((string) $name)]) === false
         ) {
            return;
         }
      }

      // ? Inspect the final serialized header block so every insertion path
      //   (fields, prepared, queued and unmasked presets) is covered. The
      //   lookup path has no response metadata, therefore this L1 cache can
      //   safely represent only automatic Accept-Language variance. Any other
      //   Vary dimension — or Vary: * — must fail closed instead of replaying
      //   one representation to a different request variant.
      $varyLanguage = false;
      $Header->build();

      // ? A bare CR/LF inside a serialized value can be interpreted as a
      //   second field by tolerant downstream recipients while remaining
      //   invisible to a CRLF line scan. Such malformed wire is never safe to
      //   cache, regardless of which Header insertion source produced it.
      if (preg_match('/\r(?!\n)|(?<!\r)\n/', $Header->raw) === 1) {
         return;
      }

      foreach (explode("\r\n", $Header->raw) as $line) {
         // ? Response cache directives are policy, not a hint (audit
         //   2026-07-27 M5). A handler that discovers its response is private
         //   and says so must not have a route-level TTL store it anyway.
         if (strncasecmp($line, 'Cache-Control:', 14) === 0) {
            foreach (explode(',', substr($line, 14)) as $directive) {
               $directive = strtolower(trim($directive));

               // ? This cache stores RAW WIRE, so it can neither revalidate nor
               //   selectively drop the fields a qualified form names. Every
               //   directive it cannot honour exactly must fail closed:
               //   `no-cache` demands validation before reuse, and
               //   `private="Set-Cookie"` demands removing one named field.
               if (
                  $directive === 'no-store'
                  || $directive === 'private'
                  || $directive === 'no-cache'
                  || str_starts_with($directive, 'private=')
                  || str_starts_with($directive, 'no-cache=')
               ) {
                  return;
               }
            }

            continue;
         }

         if (strncasecmp($line, 'Vary:', 5) !== 0) {
            continue;
         }

         foreach (explode(',', substr($line, 5)) as $token) {
            $token = trim($token);
            if (
               $token === ''
               || strcasecmp($token, 'Accept-Language') !== 0
               || Language::$roots === []
            ) {
               return;
            }

            $varyLanguage = true;
         }
      }

      // ? Last gate, and the only one that inspects the artifact instead of
      //   the state that produced it: what is stored must be a complete
      //   message on its own terms. Every reason a body might be missing is
      //   refused above — streamed, chunked, encoded, HEAD — and each of those
      //   was a bug before it was a guard. Checking the bytes closes the class
      //   rather than the instance, because an entry whose advertised length
      //   disagrees with what follows it desynchronizes every connection that
      //   replays it, and the next producer-side omission gets caught here
      //   instead of shipping.
      //
      //   Runs before the interim 103 bytes are prepended, so the separator
      //   found here is this response's own.
      $separator = strpos($buffer, "\r\n\r\n");

      if ($separator === false) {
         return;
      }

      // ? Exactly one Content-Length, and it must equal the bytes behind it.
      //   Two fields are a smuggling shape that must never become shared wire,
      //   whatever the values say.
      //
      // !! The trailing CRLF is a LOOKAHEAD on purpose. Consuming it would
      //   swallow the delimiter the next field needs, and adjacent duplicates
      //   would then report as one — which is exactly how this check first
      //   shipped, and what the duplicate leg of 96.02 caught.
      $framing = [];
      $fields = preg_match_all(
         '/\r\nContent-Length:[ \t]*([0-9]+)[ \t]*(?=\r\n)/i',
         substr($buffer, 0, $separator + 2),
         $framing
      );

      if (
         $fields !== 1
         || (int) $framing[1][0] !== strlen($buffer) - $separator - 4
      ) {
         return;
      }

      // @
      // ! Interim 103 bytes ride at the front of the entry — a cache hit
      //   replays Early Hints exactly like the cold request (the entry's
      //   Date offset is unaffected: interim heads carry no Date field)
      if ($this->hints !== '') {
         $buffer = "{$this->hints}{$buffer}";
      }

      // ! Stable composition mirrors both encoders' fetch path and keeps
      //   the scheduling Request's exact variance available to deferred work.
      Cache::store(Cache::compose($Request, $varyLanguage), $buffer, $TTL, $Request->URI);
   }

   /**
    * Emit a `101`: hand this response's connection to the protocol
    * `upgrade()` accepted. Every emitter calls it on a `101`-coded response,
    * where it would serialize one.
    *
    * The switch holds while the upgrade is still pending on this response
    * (not cancelled, not a copy), the connection is open and not closing,
    * and the worker is not draining. Then this request's generation ends,
    * the protocol takes the connection with the `Set-Cookie` lines the
    * response's head would carry — queued, set as a field, prepared or
    * preset, each ending in CRLF — (and writes its own head), the exchange
    * ends with `101`, and the request is dropped. A protocol that throws
    * while it takes the connection is reported (the `exceptions` channel)
    * and its connection closed — nothing can be answered once the switch
    * began, so the call still returns `true` —, and the exchange ends as a
    * cancellation (`null`). Otherwise no `101` is ever serialized: the
    * response becomes `503` and the connection closes after it.
    *
    * @param Packages $Packages The connection this response answers.
    * @param null|Exchange $Exchange The request's exchange, if one was admitted.
    *
    * @return bool Whether the connection switched: the caller encodes and
    *    writes nothing more for this request.
    */
   public function transfer (Packages $Packages, null|Exchange $Exchange): bool
   {
      // !
      $Protocol = $this->Protocol;
      $fields = $this->handshake;
      $this->Protocol = null;
      $this->handshake = [];

      $Request = $this->Request;
      if (self::$reboundBound === false) {
         self::alias();
      }
      $Connection = (self::$rebound === false && $Packages instanceof Connection)
         ? $Packages
         : $Packages->Connection;

      // ? The switch no longer holds: never a 101 without one behind it
      if (
         $Protocol === null
         || $Request === null
         || is_resource($Connection->Socket) === false
         || $Connection->status !== Connections::STATUS_ESTABLISHED
         || $Packages->lingering > 0
         || $Packages->closeAfterWrite
         || TCP_Server_CLI::$draining
      ) {
         $this->code(503);
         $this->Header->set('Connection', 'close');
         $Packages->closeAfterWrite = true;

         return false;
      }

      // @ This generation ends here: the protocol answers from now on
      $this->Cancellation?->finish();

      // ! Only the cookies the route set reach the 101 — from every source
      //   a head serializes (queued lines, fields, prepared, preset), through
      //   the head's own build: every other field (Server, Date, the
      //   middlewares' headers) belongs to HTTP responses
      $extra = '';
      $this->Header->build();
      foreach (explode("\r\n", $this->Header->raw) as $line) {
         if (strncasecmp($line, 'set-cookie:', 11) === 0) {
            $extra .= "{$line}\r\n";
         }
      }

      // @ Hand the connection over. A protocol that throws cannot be answered
      //   (the switch began): it is reported and the connection closed — the
      //   worker, and every other connection it holds, goes on
      $switched = true;
      try {
         $Protocol->upgrade($Connection, $Request, $fields, $extra);
      }
      catch (Throwable $Throwable) {
         $switched = false;
         Throwables::notify($Throwable, [
            'interface' => 'WPI',
            'phase' => 'upgrade',
            'peer' => $Connection->ip,
         ]);
         $Connection->close();
      }

      // @ The exchange ends with what the client got: the switch when the
      //   protocol took the connection, a cancellation when it threw
      $Exchange?->finish($switched ? 101 : null);

      // @ The request ends with the switch: its uploads, body and head go,
      //   and so does the connection's decode template
      if ($Request->hasFiles) {
         $Request->clean();
      }
      $Request->scrub();
      $Request->shed();
      $Packages->Template = null;
      $Packages->known = '';

      // :
      return true;
   }

   /**
    * Offer a deferred failure to the error boundaries the route onion could
    * no longer reach: the route's middleware snapshot innermost first, then
    * the global pipeline. The first Response wins; a boundary that throws
    * replaces the offered Throwable for the next one outward, the way a
    * rethrow inside process() reaches the enclosing middleware.
    *
    * A Response that is deferred and bound to no request is no answer: it
    * declines, and the next boundary outward is offered the same Throwable —
    * past the outermost one, the Catcher answers. That is the detached
    * stand-in a resource kept past its deferred job answers for, and equally
    * a Response the boundary built and flagged deferred itself
    * (`$Response->deferred = true`; `defer()` on a Response without a
    * transport throws). It is the predicate both encoders and
    * Router::complete() apply to a Response a handler returns: none of them
    * adopts such a Response as the worker's Response, and the encoders write
    * nothing for it.
    *
    * Only `SAPI::$Middlewares->stack` is read: a pipeline subtype that
    * overrides process() with another composition is not visible here.
    */
   private static function rescue (self $Response, Throwable &$Throwable): null|self
   {
      // ? A boundary answers a request; a Response without one has none
      $Request = $Response->Request;
      if ($Request === null) {
         return null;
      }

      // ! Route chain (outermost first, as folded), then the global stack.
      //   loop() runs only inside a bound segment, so the Router's Route
      //   holds this generation's live state — routing inside the segment
      //   publishes and clears the chain there; the generation's own Route
      //   catches up only at unbind()
      $RouteMiddlewares = $Response->Router->Route->Middlewares ?? [];
      $GlobalMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares->stack : [];

      // @@ Innermost → outermost
      foreach ([$RouteMiddlewares, $GlobalMiddlewares] as $Middlewares) {
         for ($i = count($Middlewares) - 1; $i >= 0; $i--) {
            $Middleware = $Middlewares[$i];
            if ($Middleware instanceof Recovering === false) {
               continue;
            }

            try {
               $Recovered = $Middleware->recover($Request, $Response, $Throwable);
            }
            catch (Throwable $Rethrown) {
               // ? The client left while it waited, or the boundary already
               //   committed a streamed head before throwing: never offer to
               //   outer boundaries or Catcher (single-head guarantee).
               if ($Response->Cancellation?->settled === true || $Response->committed) {
                  $Throwable = $Rethrown;

                  return null;
               }

               // ! A throwing boundary is the next outer boundary's problem
               $Throwable = $Rethrown;
               continue;
            }

            // ? The client left while recover() waited and the boundary caught
            //   Eviction and declined/returned: nobody is left to answer
            if ($Response->Cancellation?->settled === true) {
               return null;
            }
            // ? The boundary committed a streamed head on `$Response`
            if ($Response->committed) {
               return $Response;
            }

            // ?: The first answer wins. A deferred Response bound to no
            //    request — the stand-in a resource kept past its deferred job
            //    answers for, or one the boundary built and flagged deferred
            //    itself — answers no request: it declines, as neither encoder
            //    nor the router ever serializes or adopts one, so it is never
            //    bound to this generation and the next boundary outward is
            //    offered the same Throwable
            if ($Recovered !== null && ($Recovered->deferred === false || $Recovered->Request !== null)) {
               return $Recovered;
            }
         }
      }

      // : Nobody answered — the Catcher owns it
      return null;
   }

   /**
    * Walk the sealing pass over the Response a deferred generation is about
    * to serialize: the route's middleware snapshot innermost first, then the
    * global pipeline — the order the synchronous unwind runs post-`$next()`
    * code. The chain and the Request snapshot come from the generation's
    * clone; `$Sealed` is the Response actually chosen for the wire (the
    * clone itself, or the answer a boundary/Catcher built).
    *
    * Throws are the caller's contract: the success path lets them reach the
    * error boundaries — skipping the remaining seals, as the synchronous
    * unwind would — and the errored path contains them.
    */
   private static function seal (self $Response, self $Sealed): void
   {
      // ? A sealing pass decorates an answer to a request; without one,
      //   there is no chain and nothing to decorate for
      $Request = $Response->Request;
      if ($Request === null) {
         return;
      }

      // ! Route chain (outermost first, as folded), then the global stack.
      //   loop() runs only inside a bound segment, so the Router's Route
      //   holds this generation's live state — routing inside the segment
      //   publishes and clears the chain there; the generation's own Route
      //   catches up only at unbind()
      $RouteMiddlewares = $Response->Router->Route->Middlewares ?? [];
      $GlobalMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares->stack : [];

      // @@ Innermost → outermost
      foreach ([$RouteMiddlewares, $GlobalMiddlewares] as $Middlewares) {
         for ($i = count($Middlewares) - 1; $i >= 0; $i--) {
            // ? Stop walking outer seals once the client left, generation settled, or stream head committed
            if ($Response->Cancellation?->settled === true || $Response->committed) {
               return;
            }

            $Middleware = $Middlewares[$i];
            if ($Middleware instanceof Sealing === false) {
               continue;
            }

            $Middleware->seal($Request, $Sealed);
         }
      }
   }
   /**
    * Bound the boundary walk once the deferral's own budget was spent: a
    * deadline of the same budget that re-arms itself for as long as the walk
    * stays parked, interrupting the running Fiber with a fresh `Timeout` at
    * each expiry. Returns the armed deadline — the caller stops it — or null
    * when nothing can bound the walk (no reactor scheduler, no Fiber).
    */
   private static function bound (int|float $budget, null|Cancellation $Cancellation = null): null|Deadline
   {
      $Event = TCP_Server_CLI::$Event;
      $Current = Fiber::getCurrent();
      if ($Event instanceof Contextualizing === false || $Current === null) {
         return null;
      }

      // @
      $Walk = new Deadline(
         $Event,
         $Current,
         $Cancellation,
         $budget,
         static fn (int|float $budget): Timeout => new Timeout($budget)
      );
      $Walk->arm();

      // :
      return $Walk;
   }

   /**
    * Log a deferral terminated by its budget.
    */
   private static function warn (self $Response, Timeout $Timeout): void
   {
      // ! The request target is attacker-controlled. It never rides in the
      //   message (its `@` bytes would be read as Output directives) and
      //   never carries its query (credentials ride there — see Catcher).
      $Request = $Response->Request;
      $context = [];
      if ($Request !== null) {
         $URI = $Request->URI;
         $query = strpos($URI, '?');

         $context['method'] = $Request->method;
         $context['URI'] = $query === false
            ? $URI
            : substr($URI, 0, $query);
      }

      self::$Logger ??= new Logger(channel: self::class, global: true);
      self::$Logger->log(
         warning: "Deferred response timed out after {$Timeout->timeout}s.@.;",
         context: $context
      );
   }

   /**
    * Announce that the connection closes after this generation's answer
    * (RFC 9112 §9.6).
    *
    * The deferred twin of the encoder's connection-management block, which a
    * deferred response never reaches. Called for a request that asked to close
    * over HTTP/1.x — or under worker connection-table pressure — before its
    * answer is encoded: an HTTP/1.1 answer says `Connection: close`, as the synchronous path does. The transport
    * close itself is armed only once that answer is committed to the wire —
    * see `loop()`: `closeAfterWrite` stops `reading()` before a pipelined
    * request when the answer is written while the request that asked is
    * still being read (inline completion), backlog or not; `closeAfterDrain`
    * is the backstop of a deferral that parked without a hold, which no
    * other path closes (an inline write is closed by `reading()`, a held
    * one by the hold observer).
    */
   private static function close (self $Response): void
   {
      if ($Response->Request?->protocol === 'HTTP/1.1') {
         $Response->Header->set('Connection', 'close');
      }
   }

   /** Alias `Packages::$rebound` by reference once per worker process. */
   private static function alias (): void
   {
      self::$reboundBound = true;
      $Ref = Closure::bind(
         static function & (): bool {
            return Packages::$rebound;
         },
         null,
         Packages::class
      );
      self::$rebound = &$Ref();
   }

   /** Report whether the worker is under connection-table pressure. */
   private static function throttle (): bool
   {
      if (self::$pressureBound === false) {
         self::$pressureBound = true;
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
      }

      return self::$pressured;
   }

   /**
    * Persist the snapshot's Session before this generation's wire is built.
    *
    * The synchronous cycle saved the session in `Encoder_::encode()` before
    * the deferred work ran, so a write made after the first `wait()` has no
    * other save point. Throws like the synchronous save does: the caller
    * decides what the failure means for the wire.
    */
   private static function persist (self $Response): void
   {
      $Request = $Response->Request;
      // ? No Session was ever built for this request
      if ($Request === null || $Request->sessioned === false) {
         return;
      }

      $Request->Session?->save();
   }

   /**
    * Arm the next trim of the idle Fiber pool on the worker loop, one window
    * (`POOL_TRIM`) from now, and start that window's low-water mark.
    */
   private static function arm (): void
   {
      // ? No worker loop to run it on
      if (isSet(TCP_Server_CLI::$Event) === false) {
         return;
      }

      // @
      self::$low = count(self::$Pool);
      self::$trimming = true;
      TCP_Server_CLI::$Event->defer((int) hrtime(true) + self::POOL_TRIM, static function (): void {
         self::shrink();
      });
   }
   /**
    * Trim the idle Fiber pool: free half of the Fibers no deferral took for
    * the whole window — the bottom of the stack, below its low-water mark —
    * never going below `POOL_FLOOR`, and arm the next trim while the pool
    * stays above it. A suspended pooled Fiber holds nothing but its parked
    * `loop()` frame, so freeing it runs no work.
    */
   private static function shrink (): void
   {
      self::$trimming = false;

      // ! Untaken for the whole window, above the floor
      $idle = min(self::$low, count(self::$Pool) - self::POOL_FLOOR);

      // @ Slowly: half of them per window
      if ($idle > 0) {
         $cut = intdiv($idle + 1, 2);
         array_splice(self::$Pool, 0, $cut);
         array_splice(self::$PoolWeakRefs, 0, $cut);
         if (self::$Parked !== null) {
            self::$Parked->popped++;
         }
      }

      // ? Still above the floor
      if (count(self::$Pool) > self::POOL_FLOOR) {
         self::arm();
      }
   }

   /**
    * Open a low-level streaming response writer (`Response\Writer`) inside a
    * live `Response::defer()` Fiber, committing the HTTP response head
    * immediately without waiting for the request body to finish (`END_STREAM`).
    *
    * Works on both HTTP/2 (`HEADERS` without `END_STREAM`, incremental `DATA`,
    * optional trailing `HEADERS(END_STREAM)`) and HTTP/1.1 (`Transfer-Encoding:
    * chunked`, optional validated chunked trailers). Keeps the deferred
    * generation's `Cancellation` active so peer `RST_STREAM` and TCP
    * disconnects cancel or evict the handler cleanly.
    *
    * @param null|int $code Final HTTP status (`>= 200`, excluding `204` and `304`), or `null` to keep `$this->code`.
    * @param array<string, string|array<int, string>> $headers Extra response headers merged before committing the head.
    * @param int $watermark Per-stream pending-output byte threshold before `Writer::write()` parks the Fiber.
    * @param null|int|float $idleTimeout Optional producer-idle limit in seconds after head commit (`null` or `0` = disabled).
    *
    * @throws InvalidArgumentException When `$watermark < 1`, `$idleTimeout` is negative/non-finite, or `$code` is informational/invalid.
    * @throws LogicException When called outside a live `Response::defer()` Fiber, after head commitment/upgrade/send/upload, or with a body-less status (`204`/`304`).
    * @throws Refusal When the worker active-stream ceiling (`self::$maxStreams`) is reached before committing the head.
    */
   public function open (
      null|int $code = null,
      #[SensitiveParameter]
      array $headers = [],
      int $watermark = 65_536,
      null|int|float $idleTimeout = null
   ): Writer
   {
      if ($watermark < 1) {
         throw new InvalidArgumentException('Response::open() requires a positive `watermark` in bytes.');
      }
      if ($idleTimeout !== null) {
         $idle = (float) $idleTimeout;
         if (is_finite($idle) === false || $idle < 0.0) {
            throw new InvalidArgumentException(
               'Response::open() requires a finite non-negative `idleTimeout` in seconds.'
            );
         }
      }

      $Current = Fiber::getCurrent();
      $Cancellation = $this->Cancellation;
      if (
         $Current === null
         || $this->Fiber !== $Current
         || $Cancellation === null
         || $Cancellation->settled
         || Cancellation::fetch($Current) !== $Cancellation
      ) {
         throw new LogicException(
            'Response::open() must be called inside a live Response::defer() Fiber.'
         );
      }
      unset($Current);

      $Package = $this->Package;
      $Request = $this->Request;
      if ($Package === null || $Request === null) {
         throw new LogicException(
            'Response::open() requires a Response bound to a live request transport.'
         );
      }
      if ($this->opening || $this->committed || $this->Exchange?->committed === true || $this->Writer !== null) {
         throw new LogicException('Response::open() was already called on this Response.');
      }
      if ($this->Protocol !== null) {
         throw new LogicException(
            'Response::open() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($this->sent || $this->stream || $this->deferred || $this->Exchange?->finished === true) {
         throw new LogicException(
            'Response::open() cannot commit a response that was already sent, streamed, deferred, or finished.'
         );
      }

      // ? Validate target status and worker stream capacity BEFORE mutating
      //   `$this->code` or `$this->Header` so refused/invalid calls leave the
      //   Response untouched.
      $targetCode = $code ?? $this->code;
      if ($targetCode === 204 || $targetCode === 304) {
         throw new LogicException(
            "Response::open() cannot stream a body for status {$targetCode}."
         );
      }
      if ($code === null && $targetCode < 200) {
         throw new LogicException(
            "Response::open() cannot stream a body for status {$targetCode}."
         );
      }

      $headOnly = $Request->method === 'HEAD';
      // ? Dedicated worker active-stream ceiling + memory headroom guard
      //   (H-HSC-8): enforced BEFORE mutating headers/status, sealing, or
      //   emitting a single wire byte so overflow answers 503 cleanly.
      if ($headOnly === false && self::admit() === false) {
         throw new Refusal(
            'HTTP streaming response rejected: the worker active-stream ceiling is reached.'
         );
      }

      // ! Snapshot mutable response state BEFORE modifying status/headers/body
      //   so any pre-commit failure (throwing `Sealing`/`persist`, post-seal
      //   `H-HSC-8` `Refusal`, `204`/`304`, closed transport/stream) rolls back
      //   cleanly for in-place `catch`/`Recovering` error handlers (`R1-F3`).
      $prevCode = $this->code;
      $prevMessage = $this->message;
      $prevStatus = $this->status;
      $prevResponse = $this->response;
      $PrevHeader = clone $this->Header;
      $prevBody = $this->Body->raw;
      $prevChunked = $this->chunked;

      try {
         if ($code !== null) {
            $this->code($code);
         }

         foreach ($headers as $name => $value) {
            $fieldName = str_replace(["\r", "\n"], '', (string) $name);
            if (strcasecmp($fieldName, 'Content-Type') === 0) {
               $this->Header->own('Content-Type', is_array($value) ? (string) ($value[0] ?? '') : (string) $value);
            }
            else if (is_array($value)) {
               $this->Header->remove($fieldName);
               foreach ($value as $item) {
                  $this->Header->queue($fieldName, (string) $item, repeatable: true);
               }
            }
            else {
               $this->Header->set($fieldName, (string) $value);
            }
         }

         // ! Clear any pre-seeded buffered body and mark `$opening` BEFORE sealing
         //   so body-representation transforms (`Compression`, `ETag`) skip this
         //   streamed head and re-entrant `open()`/`send()`/`upload()` calls fail.
         $this->Body->raw = '';
         $this->opening = true;

         try {
            // @ Run middleware sealing pass and session save BEFORE committing the
            //   response head to the wire so security/CORS headers and Set-Cookie
            //   travel with the streamed head.
            if (
               $this->RouteMiddlewares !== []
               || ($this->Router !== null && $this->Router->Route->Middlewares !== [])
               || (isSet(SAPI::$Middlewares) && SAPI::$Middlewares->stack !== [])
            ) {
               self::seal($this, $this);
            }
            if ($Request->sessioned && $Cancellation->settled === false) { // @phpstan-ignore identical.alwaysTrue (a seal may have waited)
               self::persist($this);
            }
         }
         finally {
            $this->opening = false;
         }

         // ! Re-validate ALL invariants AFTER sealing & session save — a custom
         //   `Sealing` middleware may have mutated `$this->code` to 204/304/1xx,
         //   mutated response state, or waited until the client disconnected.
         if ($Cancellation->settled) { // @phpstan-ignore if.alwaysFalse (a seal or session save may have waited)
            throw new LogicException(
               'Response::open() aborted: the request generation ended before the response head could be committed.'
            );
         }
         if ($this->code < 200 || $this->code === 204 || $this->code === 304) {
            throw new LogicException(
               "Response::open() cannot stream a body for status {$this->code}."
            );
         }
         if (
            $this->committed
            || $this->Exchange?->committed === true
            || $this->Writer !== null
            || $this->Protocol !== null
            || $this->sent
            || $this->stream
            || $this->deferred
            || $this->Exchange?->finished === true
         ) {
            throw new LogicException(
               'Response::open() aborted: response state became invalid during sealing.'
            );
         }
         if ($headOnly === false && self::admit() === false) {
            throw new Refusal(
               'HTTP streaming response rejected: the worker active-stream ceiling is reached.'
            );
         }

         if (self::$reboundBound === false) {
            self::alias();
         }
         $Connection = (self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection;

         if (
            $Connection->rejected
            || $Connection->status > Connections::STATUS_ESTABLISHED
            || $Connection->lingering > 0
            || is_resource($Connection->Socket) === false
         ) {
            throw new LogicException(
               'Response::open() aborted: the transport connection is no longer open.'
            );
         }

         $stream = $Request->stream;
         $Header = $this->Header;
         $Header->remove('Content-Length');
         $Header->remove('Transfer-Encoding');

         $chunked = false;
         $closeAfter = false;
         $H2 = null;
         $Stream = null;

         if ($stream !== 0) {
            $Decoded = $Package->decoded;
            if (
               $Decoded instanceof Decoder_HTTP2 === false
               || isSet($Decoded->Streams[$stream]) === false
               || $Decoded->Streams[$stream]->responded
            ) {
               throw new LogicException(
                  'Response::open() aborted: the HTTP/2 stream is no longer open or already responded.'
               );
            }
            $H2 = $Decoded;
            $Stream = $Decoded->Streams[$stream];
         }
         else {
            $isHTTP10 = $Request->protocol === 'HTTP/1.0';
            if ($headOnly === false && $isHTTP10 === false) {
               $Header->set('Transfer-Encoding', 'chunked');
               $this->chunked = true;
               $chunked = true;
            }
            $connectionField = $Header->get('Connection');
            $headerClose = false;
            if ($connectionField !== '') {
               foreach (explode(',', $connectionField) as $token) {
                  if (strcasecmp(trim($token), 'close') === 0) {
                     $headerClose = true;
                     break;
                  }
               }
            }
            // @ Under worker connection pressure, a chunked HTTP/1.1 streaming
            //   answer announces `Connection: close` at its head and closes after
            //   the terminal `0\r\n\r\n` chunk (`H-HSC-34`).
            $pressured = (self::$pressureBound ? self::$pressured : self::throttle())
               && (self::$meminfo || $headOnly);
            $closeAfter = $isHTTP10 || $Request->closeConnection || $headerClose || $pressured;
            if ($isHTTP10) {
               // ! HTTP/1.0 streams are close-delimited: never advertise keep-alive (`R1-F4`).
               $Header->remove('Connection');
            }
            else if ($closeAfter && $headerClose === false) {
               $Header->own('Connection', 'close');
            }
         }

         $Header->build();
      }
      catch (Throwable $Throwable) {
         if ($this->committed === false) { // @phpstan-ignore identical.alwaysTrue (guarded defensively before commit)
            $this->code = $prevCode;
            $this->message = $prevMessage;
            $this->status = $prevStatus;
            $this->response = $prevResponse;
            $this->Header = $PrevHeader;
            $this->Body->raw = $prevBody;
            $this->chunked = $prevChunked;
         }

         throw $Throwable;
      }

      $this->committed = true;
      ($this->Exchange ?? $this->promote())?->commit();
      $this->cacheable = false;

      $Self = WeakReference::create($this);
      $OnClose = static function (bool $confine = true) use ($Self): void {
         $Self->get()?->retire($confine);
      };

      $Writer = new Writer(
         Connection: $Connection,
         code: $this->code,
         status: $this->status,
         Header: $Header,
         stream: $stream,
         headOnly: $headOnly,
         chunked: $chunked,
         closeAfter: $closeAfter,
         watermark: $watermark,
         Pause: self::pause(...),
         OwnerLease: $Cancellation,
         H2: $H2,
         Stream: $Stream,
         idleTimeout: $idleTimeout,
         OnClose: $OnClose,
      );
      $this->Writer = $Writer;

      // @ Live open stream (`H-HSC-8`): stop the pre-head deferral budget
      //   (`deferredTimeout`), count against the dedicated active-stream
      //   ceiling, and release `Request::SNAPSHOT + Request::GENERATION` from
      //   `Shares::Inbound` so thousands of idle streams leave ordinary
      //   deferrals and uploads working while keeping headers/POST bodies charged.
      if ($headOnly === false && $Writer->closed === false) {
         $this->Deadline?->stop();
         $this->Deadline = null;
         self::$streams++;
         $this->counted = true;
         $released = $Request->relax();
         $this->relaxed = true;
         if ($released > 0 && $this->held > 0) {
            $this->held = $this->held > $released ? $this->held - $released : 0;
         }
      }
      else if ($headOnly && $Writer->closed && $Writer->aborted === false) {
         // @ HEAD committed its complete answer immediately: mark retired so
         //   any post-HEAD suspension enters `confine()` (non-catchable hard
         //   cancel + Deadline fallback when unbounded), without double-charging
         //   `Shares::Inbound` (`$Request->relax()` did not run) or arming eager
         //   timers on handlers that exit immediately (`R1-F1`).
         $this->retired = true;
         $this->budget = ($this->budget > 0 && is_finite((float) $this->budget))
            ? $this->budget
            : (
               $idleTimeout !== null && $idleTimeout > 0
                  ? $idleTimeout
                  : max(1, TCP_Server_CLI::$maxWriteWallTime)
            );
      }

      // :
      return $Writer;
   }

   /**
    * Commit a bodyless Trailers-Only response inside a live `Response::defer()`
    * Fiber before `open()` or head commitment.
    *
    * On HTTP/2, runs the sealing pass, merges `:status`, response headers
    * (excluding `content-length`), and validated `$trailers` into ONE HPACK
    * header block, emits `HEADERS(END_HEADERS | END_STREAM)` (or `HEADERS` +
    * `CONTINUATION`), detaches `Ownership` before closing the stream, emits
    * `RST_STREAM(NO_ERROR)` if the peer request body has not ended, and never
    * increments `Response::$streams`. On HTTP/1.1, emits a chunked head plus
    * `0\r\n<trailers>\r\n` (throws `LogicException` on HTTP/1.0).
    *
    * @param array<string, string|array<int, string>> $trailers Non-empty RFC-validated trailer fields.
    * @param null|int $code Final HTTP status (`>= 200`, excluding `204` and `304`), or `null` to keep `$this->code`.
    * @param array<string, string|array<int, string>> $headers Extra response headers merged before committing.
    *
    * @throws InvalidArgumentException When `$trailers` is empty/malformed/forbidden or `$code` is informational/invalid.
    * @throws LogicException When called outside a live `Response::defer()` Fiber, after head commitment/upgrade/send/upload, with `204`/`304`, or on HTTP/1.0.
    */
   public function finish (
      #[SensitiveParameter]
      array $trailers,
      null|int $code = null,
      #[SensitiveParameter]
      array $headers = []
   ): Writer
   {
      if ($trailers === []) {
         throw new InvalidArgumentException('Response::finish() requires at least one trailer field.');
      }
      $pairs = Writer::validate($trailers);

      $Current = Fiber::getCurrent();
      $Cancellation = $this->Cancellation;
      if (
         $Current === null
         || $this->Fiber !== $Current
         || $Cancellation === null
         || $Cancellation->settled
         || Cancellation::fetch($Current) !== $Cancellation
      ) {
         throw new LogicException(
            'Response::finish() must be called inside a live Response::defer() Fiber.'
         );
      }
      unset($Current);

      $Package = $this->Package;
      $Request = $this->Request;
      if ($Package === null || $Request === null) {
         throw new LogicException(
            'Response::finish() requires a Response bound to a live request transport.'
         );
      }
      if ($this->opening || $this->committed || $this->Exchange?->committed === true || $this->Writer !== null) {
         throw new LogicException('Response::finish() cannot be called after the response head was committed.');
      }
      if ($this->Protocol !== null) {
         throw new LogicException(
            'Response::finish() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if ($this->sent || $this->stream || $this->deferred || $this->Exchange?->finished === true) {
         throw new LogicException(
            'Response::finish() cannot commit a response that was already sent, streamed, deferred, or finished.'
         );
      }

      if ($Request->stream === 0 && $Request->protocol === 'HTTP/1.0') {
         throw new LogicException('HTTP/1.0 responses do not support trailing header fields.');
      }

      $targetCode = $code ?? $this->code;
      if ($targetCode === 204 || $targetCode === 304) {
         throw new LogicException(
            "Response::finish() cannot send trailers for status {$targetCode}."
         );
      }
      if ($code === null && $targetCode < 200) {
         throw new LogicException(
            "Response::finish() cannot send trailers for status {$targetCode}."
         );
      }

      $headOnly = $Request->method === 'HEAD';

      // ! Snapshot mutable response state BEFORE mutating so any pre-commit
      //   failure rolls back cleanly for in-place catch/Recovering handlers.
      $prevCode = $this->code;
      $prevMessage = $this->message;
      $prevStatus = $this->status;
      $prevResponse = $this->response;
      $PrevHeader = clone $this->Header;
      $prevBody = $this->Body->raw;
      $prevChunked = $this->chunked;

      try {
         if ($code !== null) {
            $this->code($code);
         }

         foreach ($headers as $name => $value) {
            $fieldName = str_replace(["\r", "\n"], '', (string) $name);
            if (strcasecmp($fieldName, 'Content-Type') === 0) {
               $this->Header->own('Content-Type', is_array($value) ? (string) ($value[0] ?? '') : (string) $value);
            }
            else if (is_array($value)) {
               $this->Header->remove($fieldName);
               foreach ($value as $item) {
                  $this->Header->queue($fieldName, (string) $item, repeatable: true);
               }
            }
            else {
               $this->Header->set($fieldName, (string) $value);
            }
         }

         $this->Body->raw = '';
         $this->opening = true;

         try {
            if (
               $this->RouteMiddlewares !== []
               || ($this->Router !== null && $this->Router->Route->Middlewares !== [])
               || (isSet(SAPI::$Middlewares) && SAPI::$Middlewares->stack !== [])
            ) {
               self::seal($this, $this);
            }
            if ($Request->sessioned && $Cancellation->settled === false) { // @phpstan-ignore identical.alwaysTrue (a seal may have waited)
               self::persist($this);
            }
         }
         finally {
            $this->opening = false;
         }

         if ($Cancellation->settled) { // @phpstan-ignore if.alwaysFalse (a seal or session save may have waited)
            throw new LogicException(
               'Response::finish() aborted: the request generation ended before the response head could be committed.'
            );
         }
         if ($this->code < 200 || $this->code === 204 || $this->code === 304) {
            throw new LogicException(
               "Response::finish() cannot send trailers for status {$this->code}."
            );
         }
         if (
            $this->committed
            || $this->Exchange?->committed === true
            || $this->Writer !== null
            || $this->Protocol !== null
            || $this->sent
            || $this->stream
            || $this->deferred
            || $this->Exchange?->finished === true
         ) {
            throw new LogicException(
               'Response::finish() aborted: response state became invalid during sealing.'
            );
         }

         if (self::$reboundBound === false) {
            self::alias();
         }
         $Connection = (self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection;

         if (
            $Connection->rejected
            || $Connection->status > Connections::STATUS_ESTABLISHED
            || $Connection->lingering > 0
            || is_resource($Connection->Socket) === false
         ) {
            throw new LogicException(
               'Response::finish() aborted: the transport connection is no longer open.'
            );
         }

         $stream = $Request->stream;
         $Header = $this->Header;
         $Header->remove('Content-Length');
         $Header->remove('Transfer-Encoding');

         $chunked = false;
         $closeAfter = false;
         $H2 = null;
         $Stream = null;

         if ($stream !== 0) {
            $Decoded = $Package->decoded;
            if (
               $Decoded instanceof Decoder_HTTP2 === false
               || isSet($Decoded->Streams[$stream]) === false
               || $Decoded->Streams[$stream]->responded
            ) {
               throw new LogicException(
                  'Response::finish() aborted: the HTTP/2 stream is no longer open or already responded.'
               );
            }
            $H2 = $Decoded;
            $Stream = $Decoded->Streams[$stream];
         }
         else {
            if ($headOnly === false) {
               $Header->set('Transfer-Encoding', 'chunked');
               $this->chunked = true;
               $chunked = true;
            }
            $connectionField = $Header->get('Connection');
            $headerClose = false;
            if ($connectionField !== '') {
               foreach (explode(',', $connectionField) as $token) {
                  if (strcasecmp(trim($token), 'close') === 0) {
                     $headerClose = true;
                     break;
                  }
               }
            }
            $pressured = (self::$pressureBound ? self::$pressured : self::throttle())
               && (self::$meminfo || $headOnly);
            $closeAfter = $Request->closeConnection || $headerClose || $pressured;
            if ($closeAfter && $headerClose === false) {
               $Header->own('Connection', 'close');
            }
         }

         $Header->build();
      }
      catch (Throwable $Throwable) {
         if ($this->committed === false) { // @phpstan-ignore identical.alwaysTrue (guarded defensively before commit)
            $this->code = $prevCode;
            $this->message = $prevMessage;
            $this->status = $prevStatus;
            $this->response = $prevResponse;
            $this->Header = $PrevHeader;
            $this->Body->raw = $prevBody;
            $this->chunked = $prevChunked;
         }

         throw $Throwable;
      }

      $this->committed = true;
      ($this->Exchange ?? $this->promote())?->commit();
      $this->cacheable = false;

      $Writer = new Writer(
         Connection: $Connection,
         code: $this->code,
         status: $this->status,
         Header: $Header,
         stream: $stream,
         headOnly: $headOnly,
         chunked: $chunked,
         closeAfter: $closeAfter,
         watermark: 65_536,
         Pause: self::pause(...),
         OwnerLease: $Cancellation,
         H2: $H2,
         Stream: $Stream,
         idleTimeout: null,
         OnClose: null,
         trailers: $pairs,
      );
      $this->Writer = $Writer;

      if ($Writer->closed && $Writer->aborted === false) {
         $this->retired = true;
         $this->budget = ($this->budget > 0 && is_finite((float) $this->budget))
            ? $this->budget
            : max(1, TCP_Server_CLI::$maxWriteWallTime);
      }

      // :
      return $Writer;
   }

   /**
    * Whether this Response is eligible to commit a streaming head (`open()`).
    *
    * @internal
    */
   public function check (): bool
   {
      return $this->opening === false
         && $this->committed === false
         && $this->Exchange?->committed !== true
         && $this->Writer === null
         && $this->Protocol === null
         && $this->sent === false
         && $this->stream === false
         && $this->deferred === false
         && $this->Exchange?->finished !== true;
   }

   /**
    * Whether this worker can admit one more live streaming response without
    * exceeding `Response::$maxStreams` or breaching finite PHP `memory_limit`
    * headroom (keeping at least 32 MiB or 25% of `memory_limit` free for
    * `Shares::Inbound`, uploads, and transient allocations, H-HSC-8).
    *
    * @internal
    */
   public static function admit (): bool
   {
      if (self::$maxStreams > 0 && self::$streams >= self::$maxStreams) {
         return false;
      }

      $raw = trim((string) ini_get('memory_limit'));
      if ($raw !== self::$memorySpec) {
         self::$memorySpec = $raw;
         $parsed = $raw !== '' ? ini_parse_quantity($raw) : 0;
         self::$memoryLimit = $parsed > 0 ? $parsed : 0;
      }

      if (self::$memoryLimit > 0) {
         $reserve = min(33_554_432, intdiv(self::$memoryLimit, 4));
         if (memory_get_usage(true) >= self::$memoryLimit - $reserve) {
            return false;
         }
      }

      return true;
   }

   /**
    * Decrement the worker's active-stream counter (`Response::$streams`) once
    * when a live streaming response closes, aborts, or disconnects, and mark
    * the Response retired so `confine()` bounds the Fiber if it parks again.
    *
    * When `$confine` is `true` and the owning Fiber is already suspended under
    * an unsettled generation (e.g. external `abort()`/`close()` or transport
    * loss during a timer callback), confines immediately (`R5-S1`). `Writer::expire()`
    * passes `false` because it synchronously interrupts the Fiber with `Timeout`
    * immediately afterward (so `$Leave` confines only if the handler catches
    * `Timeout` and re-parks, preserving `Timeout` delivery under tight
    * `Shares::Inbound`, `R6-C1`).
    */
   private function retire (bool $confine = true): void
   {
      $wasCounted = $this->counted;
      if ($wasCounted) {
         $this->counted = false;
         if (self::$streams > 0) {
            self::$streams--;
         }
         $this->retired = true;
         $this->budget = ($this->budget > 0 && is_finite((float) $this->budget))
            ? $this->budget
            : (
               $this->Writer !== null && $this->Writer->idleTimeout > 0.0
                  ? $this->Writer->idleTimeout
                  : max(1, TCP_Server_CLI::$maxWriteWallTime)
            );

         if (
            $confine
            && $this->confined === false
            && $this->Fiber !== null
            && $this->Fiber->isSuspended()
            && $this->Cancellation !== null
            && $this->Cancellation->settled === false
         ) {
            $this->confine();
         }
      }
   }

   /**
    * Confine a deferred Fiber that suspends AFTER its relaxed live stream has
    * closed, aborted, or disconnected (HTTP/1.1 & HTTP/2, R4-S1/R5-S1/R6-S2):
    * re-charges `self::POOL_SHARE` in `Shares::Inbound` (cancelling immediately
    * if full), arms a catchable `Deadline` for `$postBudget`, and arms a
    * non-catchable hard-cancel timer.
    *
    * Connected post-stream Fibers (peer FD + per-IP + HTTP/2 slot still held)
    * keep `$postBudget` unclamped by `Evictions::$grace` (`R5-C1`); detached
    * 0-FD HTTP/1.1 aborted Fibers are capped strictly to `Evictions::$grace`
    * (or cancelled immediately when `Evictions::$grace <= 0`, `R6-S2`).
    */
   private function confine (): void
   {
      $this->confined = true;

      $Cancellation = $this->Cancellation;
      if ($Cancellation === null || $Cancellation->settled) {
         return;
      }

      $Package = $this->Package;
      if ($Package === null) {
         $Connection = null;
      }
      else {
         if (self::$reboundBound === false) {
            self::alias();
         }
         $Connection = (self::$rebound === false && $Package instanceof Connection)
            ? $Package
            : $Package->Connection;
      }
      $detached = $Connection === null
         || $Connection->rejected
         || $Connection->status > Connections::STATUS_ESTABLISHED
         || $Connection->lingering > 0
         || is_resource($Connection->Socket) === false
         || ($this->Writer !== null && $this->Writer->aborted && $this->Request?->stream === 0);

      $rawBudget = ($this->budget > 0 && is_finite((float) $this->budget))
         ? (float) $this->budget
         : (float) max(1, TCP_Server_CLI::$maxWriteWallTime);
      $postBudget = min(57_600.0, $rawBudget);
      $hardSeconds = min(86_400.0, max(0.05, $postBudget * 1.5));

      if ($detached) {
         $grace = (float) Evictions::$grace;
         if (is_finite($grace) === false || $grace <= 0.0) {
            $this->evict = false;
            $Cancellation->cancel();

            return;
         }
         $grace = min(86_400.0, $grace);
         $postBudget = min($postBudget, $grace);
         $hardSeconds = min($hardSeconds, $grace);
      }

      $Hold = null;
      // ! Unrelaxed `HEAD` and Trailers-Only deferrals still carry their
      //   `Request::SNAPSHOT + Request::GENERATION` reservation in
      //   `Shares::Inbound`, so only relaxed live streams reserve a replacement
      //   `POOL_SHARE` hold (`R1-F1`).
      if ($this->relaxed) {
         $Hold = new Buffers(Shares::Inbound);
         if ($Hold->reserve(self::POOL_SHARE) === false) {
            $this->evict = false;
            $Cancellation->cancel();

            return;
         }
         self::$Confines ??= new WeakMap;
         self::$Confines[$this] = $Hold;
      }

      $SelfRef = WeakReference::create($this);
      $Event = TCP_Server_CLI::$Event;
      $hardTimer = null;
      $EventRef = null;
      if ($Event instanceof Contextualizing) {
         $now = (int) hrtime(true);
         $headroom = PHP_INT_MAX - $now;
         $scaled = $hardSeconds * 1_000_000_000.0;
         $hardNs = $scaled >= (float) $headroom ? $headroom : max(1, (int) $scaled);
         $CancelRef = WeakReference::create($Cancellation);
         $EventRef = WeakReference::create($Event);
         $hardTimer = $Event->defer(
            $now + $hardNs,
            static function () use ($SelfRef, $CancelRef): void {
               // ! Non-catchable hard-cancel: clear `$evict` so `$Settler`
               //   destroys the Fiber directly instead of admitting a second
               //   `Evictions::$grace` window or throwing spurious `Eviction`
               //   when the peer never departed (`R7-C1`).
               $Target = $SelfRef->get();
               if ($Target !== null) {
                  $Target->evict = false;
               }
               $CancelRef->get()?->cancel();
            }
         );
      }
      if ($Hold !== null || $hardTimer !== null) {
         $Cancellation->observe(static function () use ($SelfRef, $Hold, $EventRef, $hardTimer): void {
            if ($Hold !== null) {
               $Target = $SelfRef->get();
               if ($Target !== null && self::$Confines !== null) {
                  unset(self::$Confines[$Target]);
               }
               $Hold->release();
            }
            if ($hardTimer !== null) {
               $EventRef->get()?->cancel($hardTimer);
            }
         });
      }

      if ($this->Deadline === null && $this->Fiber !== null && $Event instanceof Contextualizing) {
         $Deadline = new Deadline(
            $Event,
            $this->Fiber,
            $Cancellation,
            $postBudget,
            static fn (int|float $b): Timeout => new Timeout($b)
         );
         $Deadline->arm();
         $this->Deadline = $Deadline;
      }
   }

   /**
    * Park the currently running deferred Fiber on a monotonic `Delay` timer
    * while honoring Pre-Phase 3 `Evictions` when enabled.
    *
    * @internal Shared bridge registered with `Request\Raw\Body\Reader` and `Response\Writer`.
    *
    * @throws Eviction When the client departed with `evict: true`.
    */
   public static function pause (Delay $Delay): bool
   {
      $Current = Fiber::getCurrent();
      $Response = WPI->Response;
      if ($Current === null || $Response->Fiber !== $Current) {
         return false;
      }
      unset($Current);

      if ($Response->evict === false) {
         try {
            Fiber::suspend($Delay);
         }
         catch (FiberError) {
            return false;
         }

         return true;
      }

      return $Response->park($Delay);
   }

   /**
    * Emit `RST_STREAM($Error)` and flush through `Decoder_HTTP2` for an
    * uncaught streamed-body protocol failure before head commitment.
    */
   private static function abort (Decoder_HTTP2 $H2, int $stream, HTTP2Errors $Error): void
   {
      self::$ResetHTTP2 ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, HTTP2Errors $Error): void {
            $H2->reset($stream, $Error);
            if ($H2->Package !== null) {
               $H2->flush($H2->Package);
            }
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$ResetHTTP2)($H2, $stream, $Error);
   }

   /**
    * Initialize worker-shared cancellation readers and direct-slot handlers
    * once per worker process so `defer()` avoids per-request closures and
    * WeakMap churn on short-lived Response and Request clones.
    */
   private static function initialize (): void
   {
      /** @var Closure(Request,null|Cancellation):void $Bind */
      $Bind = Closure::bind(
         static function (Request $Request, null|Cancellation $Token): void {
            $Request->Cancellation = $Token;
         },
         null,
         Request::class,
      );
      self::$BindRequest = $Bind;

      /** @var Closure(object):(null|Cancellation) $ReadRequest */
      $ReadRequest = Closure::bind(
         static function (object $Owner): null|Cancellation {
            /** @var Request $Owner */
            return $Owner->Cancellation;
         },
         null,
         Request::class,
      );
      /** @var Closure(object):void $ClearRequest */
      $ClearRequest = Closure::bind(
         static function (object $Owner): void {
            /** @var Request $Owner */
            $Owner->Cancellation = null;
         },
         null,
         Request::class,
      );
      Cancellation::register(Request::class, $ReadRequest, $ClearRequest);
      BodyReader::bind(self::pause(...), Evictions::check(...));
      Cancellation::register(
         self::class,
         static function (object $Owner): null|Cancellation {
            /** @var self $Owner */
            return $Owner->linked ? $Owner->Cancellation : null;
         },
         static function (object $Owner): void {
            /** @var self $Owner */
            $Owner->Cancellation = null;
            $Owner->linked = false;
         },
      );

      $Parked = new stdClass;
      $Parked->popped = 0;
      self::$Parked = $Parked;
      $Enter = static function (object $Context): void {
         /** @var self $Context */
         $Context->bind();
      };
      self::$Enter = $Enter;
      $Leave = static function (
         object $Context,
         Fiber $Fiber,
         null|Cancellation $Cancellation,
      ): void {
         /** @var self $Context */
         $Context->unbind();
         // ! Cancellation can race a RUNNING segment that directly
         //   suspends. Deterministically reclaim it at the boundary — unless
         //   admitted to an `Evictions` grace window, which keeps `Bodies`
         //   charged in `Buffers` until `loop()` finishes.
         if (
            $Cancellation?->settled === true
            && $Fiber->isSuspended()
            && $Context->evicting === false
         ) {
            if ($Context->Fiber === $Fiber) {
               $Context->Fiber = null;
            }
            if ($Context->cleaned === false) {
               $Context->Request?->clean();
            }
         }
         else if (
            $Context->retired
            && $Context->confined === false
            && $Cancellation?->settled === false
            && $Fiber->isSuspended()
         ) {
            $Context->confine();
         }
      };
      self::$Leave = $Leave;
      self::$Loop = self::loop(...);
      $Admit = static function (object $Context, null|Fiber $Fiber): false|array {
         /** @var self $Context */
         if ($Fiber === null) {
            $Context->Fiber = null;
            $Context->evicting = false;
            $Context->postponed = false;
            $Context->pendingWait = null;

            return false;
         }
         if ($Context->waiting === false) {
            return false;
         }
         $Context->Fiber = $Fiber;
         $notify = $Context->evicted && $Context->postponed === false;
         $wait = $Context->pendingWait;
         $Context->evicting = false;
         $Context->postponed = false;
         $Context->pendingWait = null;

         return [$notify, $wait];
      };
      $Clear = static function (object $Context): void {
         /** @var self $Context */
         $Context->evicted = false;
      };

      self::$Settler = static function (
         object $Target,
         WeakReference $Reference,
         bool $cancelled,
      ) use ($Enter, $Leave, $Parked, $Admit, $Clear): void {
         /** @var self $Target */
         /** @var WeakReference<Fiber<mixed,mixed,mixed,mixed>> $Reference */
         // ! Disarm any armed deadline timer on every terminal transition
         $Target->Deadline?->stop();
         $Target->Deadline = null;

         // ! Release any post-stream `confine()` Inbound hold BEFORE
         //   `Evictions::evict()` reserves its own `POOL_SHARE`, preventing a
         //   transient 2× spike that would spuriously reject grace admission (R5-C2).
         if ($Target->confined && self::$Confines !== null && isSet(self::$Confines[$Target])) {
            $Confined = self::$Confines[$Target];
            unset(self::$Confines[$Target]);
            $Confined->release();
         }

         // ! Every terminal transition revokes this generation's wait()
         //   capability. In a nested handoff the parent finishes normally
         //   while still RUNNING; allowing it to suspend again afterward
         //   would abandon or cancel the selected child exchange.
         $Fiber = $Reference->get();
         $current = $Fiber !== null && $Target->Fiber === $Fiber;
         if ($cancelled === false) {
            if ($current) {
               $Target->Fiber = null;
            }

            return;
         }

         if ($Target->counted) {
            $Target->retire();
         }

         $running = $Fiber?->isRunning() === true;
         // ? Opt-in eviction: the request is over under work that waits or runs
         //   — the work is told, and may still wait during the grace window.
         //   Upload temp files are unlinked immediately (`clean(release: false)`),
         //   while the snapshot's `Bodies` reservation stays charged in `Buffers`
         //   until `Response::loop()` finishes.
         if (
            $current
            && $Target->evict
            && Evictions::evict(
               $Fiber,
               $Target,
               $Enter,
               $Leave,
               $Parked,
               $Admit,
               $Clear,
               $Target->held,
               self::POOL_SHARE,
               $running
            )
         ) {
            $Target->evicting = true;
            $Target->evicted = true;
            $Target->Request?->clean(release: false);

            if ($running === false) {
               $Target->Fiber = null;
            }

            return;
         }

         // ! Running work may still read its captured request. Its loop
         //   finally cleans after return; suspended/not-started work can be
         //   reclaimed immediately.
         if ($running === false) {
            $Target->Request?->clean();
         }

         if ($current) {
            $Target->Fiber = null;
         }
      };
   }

   /**
    * Persistent deferred-job loop run by pooled Fibers.
    *
    * Executes one job, clears every request reference, parks itself back
    * into the pool and suspends with `Scheduler::DETACH` (or `self::$Parked`
    * on `Poll`) — the next defer() resumes it with a fresh job instead of
    * constructing a new Fiber.
    *
    * @param array{0: Closure, 1: self, 2: Packages, 3: string, 4: Cancellation, 5: null|Exchange, 6: bool, 7: int|float, 8: null|Deadline, 9: stdClass|string, 10: WeakReference<Fiber<mixed,mixed,mixed,mixed>>} $job
    */
   private static function loop (array $job): void
   {
      $Response = null;
      $Cancellation = null;
      $Walk = null;
      $persisted = false;
      $inJob = false;

      // ! Keep `try/finally` OUTSIDE `while (true)` so normal and caught-error
      //   completions never execute `FAST_CALL`/`FAST_RET` on the hot path
      //   (allowing OPcache tracing JIT to compile the full cleanup + pool-park
      //   tail), while a mid-job `FiberExit` (destroyed while suspended) still
      //   unwinds directly into `finally` and runs `self::unwind()`.
      try {
         // @@
         while (true) {
            [
               $work,
               $Response,
               $Package,
               $locale,
               $Cancellation,
               $Exchange,
               $wants,
               $budget,
               $Deadline,
               $parked,
               $Reference,
            ] = $job;
            $job = null;

            // ! Bind the scheduling request's locale to this Fiber unconditionally
            //   so interleaved requests mutating `Language::$locale` or nested
            //   deferrals never bleed across concurrent Fibers (`Language::unbind()`
            //   keeps a warm null slot on reused Fibers for near-zero overhead).
            Language::bind($locale);

            if ($budget > 0) {
               $Response->budget = $budget;
            }
            $Connection = null;
            $length = null;
            $buffer = '';
            $selected = false;
            $persisted = false;
            $closing = false;
            $Walk = null;
            $inJob = true;

            try {
            // @ Execute user work (may call Fiber::suspend()) — a second
            //   parameter that accepts a Request receives this generation's
            //   captured snapshot, the same object as `$Response->Request`,
            //   never the live one the encoder scrubs once the cycle ends;
            //   any other second parameter keeps its own default
            if ($wants) {
               $work($Response, $Response->Request);
            }
            else {
               $work($Response);
            }

            // ? Nested defer/SSE/transport cancellation already selected or
            //   abandoned this generation. The outer job must not serialize a
            //   second response after that terminal handoff.
            if ($Cancellation->settled === false) {
               // ?: Streaming response head already committed (`Response::open()`,
               //    `$Response->Stream`, `$Response->SSE->stream()`): auto-close
               //    if still open, then settle without re-encoding a second head.
               if ($Response->committed || $Response->Writer !== null) {
                  if ($Response->Writer !== null && $Response->Writer->closed === false) {
                     $Response->Writer->close();
                  }
                  $Cancellation->finish();
                  if (
                     $Response->Writer === null
                     || $Response->Writer->aborted
                     || $Cancellation->cancelled
                  ) {
                     $Exchange?->finish(null);
                  }
                  else {
                     $Exchange?->finish($Response->code, $Response->Writer->written);
                  }
                  $selected = true;
               }
            }
            if ($selected === false && $Cancellation->settled === false) {
               // @ Sealing pass before the wire: the post-`$next()` half of
               //   the onion never ran against this clone (BG-22). A throw
               //   here flows into the catch below — boundaries first, as the
               //   synchronous unwind would — and a parked seal is bounded by
               //   the budget deadline, still armed until finish().
               if (
                  $Response->RouteMiddlewares !== []
                  || ($Response->Router !== null && $Response->Router->Route->Middlewares !== [])
                  || (isSet(SAPI::$Middlewares) && SAPI::$Middlewares->stack !== [])
               ) {
                  self::seal($Response, $Response);
               }

               // @ Persist before serializing: a Session written after the
               //   first wait() has no other save point — the synchronous
               //   cycle saved before this work ran. A failure flows into the
               //   catch below, as the synchronous pre-selection save does.
               //   Skip when `self::seal()` already committed a streaming head
               //   (`Response::open()` persisted before writing the head).
               if (
                  $Response->Request?->sessioned === true
                  && $Cancellation->settled === false // @phpstan-ignore identical.alwaysTrue (a seal may have waited)
                  && $Response->committed === false
               ) {
                  self::persist($Response);
                  $persisted = true;
               }

               // ? A `Sealing` middleware may have committed a streaming head
               //   during `self::seal()`: settle it cleanly without re-encoding.
               if ($Cancellation->settled === false && ($Response->committed || $Response->Writer !== null)) { // @phpstan-ignore identical.alwaysTrue (seal may have waited)
                  if ($Response->Writer !== null && $Response->Writer->closed === false) {
                     $Response->Writer->close();
                  }
                  $Cancellation->finish();
                  if (
                     $Response->Writer === null
                     || $Response->Writer->aborted
                     || $Cancellation->cancelled
                  ) {
                     $Exchange?->finish(null);
                  }
                  else {
                     $Exchange?->finish($Response->code, $Response->Writer->written);
                  }
                  $selected = true;
               }

               // ? The client left while a seal or the save waited, which did not
               //   let its `Eviction` out: nothing is serialized for it
               if ($selected === false && $Cancellation->settled === false) { // @phpstan-ignore identical.alwaysTrue (a seal or session save may have waited)
                  if (self::$reboundBound === false) {
                     self::alias();
                  }
                  $Connection = (self::$rebound === false && $Package instanceof Connection)
                     ? $Package
                     : $Package->Connection;

                  // ?: A protocol switch (`upgrade()`): the protocol takes the
                  //   connection and writes its own head. `transfer()` ends this
                  //   generation, hands the connection over, then ends the
                  //   exchange (`101`, or `null` when the protocol threw) —
                  //   nothing is encoded or written here
                  if ($Response->code === 101 && $Response->transfer($Package, $Exchange)) {
                     $selected = true;
                  }
                  // ? Guard: socket may have closed while the Fiber was suspended.
                  else if (is_resource($Connection->Socket)) {
                     // @ Connection management (RFC 9112 §9.6, adaptive close under
                     //   worker pressure H-HSC-16): the encoder's own block never
                     //   runs for a deferred response — close after this answer,
                     //   before a pipelined request is read.
                     $Snapshot = $Response->Request;
                     $pressured = $Snapshot !== null
                        && $Snapshot->stream === 0
                        && (self::$pressureBound ? self::$pressured : self::throttle())
                        && ($Response->stream === false || $Snapshot->method === 'HEAD')
                        && ($Response->chunked === false || self::$meminfo)
                        && (self::$meminfo || $Snapshot->method === 'HEAD' || strlen($Response->Body->raw) < self::ADAPTIVE_CLOSE_MAX_BYTES);
                     $closing = $Snapshot !== null
                        && $Snapshot->stream === 0
                        && ($Snapshot->closeConnection || $pressured);
                     if ($closing) {
                        self::close($Response);
                     }

                     try {
                        $buffer = $Response->encode($Package, $length);
                     }
                     catch (LogicException $EncodeError) {
                        // ? Parity with Encoder_::contain(): HTTP/1.0 trailer
                        //   mismatch answers 505 with Connection: close and
                        //   skips Catcher::respond() / Throwables::notify()
                        //   (no error-log amplification from hostile probes).
                        if (
                           $Snapshot !== null
                           && $Snapshot->stream === 0
                           && $Snapshot->protocol === 'HTTP/1.0'
                           && $Response->trailers !== []
                           && $EncodeError::class === LogicException::class
                        ) {
                           $Response->trailers = [];
                           $Response->cache = 0;
                           $Response->code(505);
                           $closing = true;
                           $buffer = "HTTP/1.0 505 HTTP Version Not Supported\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
                           $length = strlen($buffer);
                           Throwables::drop($EncodeError);
                        }
                        else {
                           throw $EncodeError;
                        }
                     }

                     if ($Response->cache !== 0 && $pressured === false) {
                        $Response->stash($buffer);
                     }
                  }

                  if ($selected === false) {
                     // @ Commit only after serialization/cache preparation
                     //   succeeds. If encode() throws, Catcher below can still
                     //   select a 500 whose wire and telemetry status agree.
                     //   Close the scheduler generation before Exchange so its
                     //   observer never cancels the Fiber that just completed
                     //   normally.
                     $Cancellation->finish();
                     $Exchange?->finish($Cancellation->cancelled ? null : $Response->code);
                     $selected = true;

                     if (
                        is_resource($Connection->Socket)
                        && $Package->rejected === false
                        && $Package->lingering === 0
                        && $Connection->status <= Connections::STATUS_ESTABLISHED
                     ) {
                        // ! Armed only now: a throw before this point may still
                        //   be answered by a boundary that hands the connection
                        //   off. The encode may have asked to close too — a
                        //   closing `upload()` (Raw), or a switch that no longer
                        //   held (`transfer()`): a pipelined request held behind
                        //   this deferral is then dropped, never handled
                        if ($closing || $Package->closeAfterWrite) {
                           $Package->closeAfterDrain = true;
                           $Package->closeAfterWrite = true;
                        }

                        $Package->writing(
                           $Connection->Socket,
                           $length,
                           $buffer,
                        );
                     }
                  }
               }
            }
         }
         catch (Throwable $Throwable) {
            // ! A committed streaming response head (`Response::open()`) cannot
            //   be replaced by a second head or 500 error page. Report the
            //   error, abort/truncate the open writer cleanly, and settle.
            if ($Response->committed && $selected === false) {
               if ($Throwable instanceof Timeout) {
                  self::warn($Response, $Throwable);
               }
               else if ($Throwable instanceof Eviction === false) {
                  $Snapshot = $Response->Request;
                  Throwables::notify($Throwable, [
                     'interface' => 'WPI',
                     'phase' => 'Stream',
                     'method' => $Snapshot->method ?? '',
                     'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
                     'peer' => $Snapshot->peer ?? '',
                  ]);
               }

               if ($Response->Writer !== null && $Response->Writer->closed === false) {
                  $Response->Writer->abort(Writer::classify($Throwable));
               }

               $cleanlyClosed = $Response->Writer !== null
                  && $Response->Writer->closed
                  && $Response->Writer->aborted === false
                  && $Cancellation->cancelled === false;
               $Cancellation->finish();
               if ($cleanlyClosed) {
                  $Exchange?->finish($Response->code, $Response->Writer->written);
               }
               else {
                  $Exchange?->finish(null);
               }
               $selected = true;
            }
            // ! An out-of-band child/SSE may have completed and user code may
            //   then throw. Its terminal token wins; neither a boundary nor
            //   Catcher may append a second response to the same connection.
            if ($selected === false && $Cancellation->settled === false) {
               // ? A deferral past its budget is a server policy: log it
               //   before any boundary decides what the client sees
               if ($Throwable instanceof Timeout) {
                  self::warn($Response, $Throwable);
               }

               // ! The work's deadline stops here: whatever Throwable the work
               //   ended on, the walk gets a deadline of its own of the same
               //   budget, counted from now — a fresh Timeout lands at the
               //   boundary's wait point and travels outward as any throwing
               //   recover() would. It also bounds the Catcher, the seal and
               //   the Session save of the errored answer, and is stopped
               //   before the answer is encoded (or once nothing is to be
               //   sent); a generation without a budget stays bounded by
               //   transport teardown only.
               $Deadline?->stop();
               $Response->Deadline = null;
               $Walk = $budget > 0 ? self::bound($budget, $Cancellation) : null;
               $Response->Deadline = $Walk;

               // @ Error boundaries — the route onion has already unwound, so
               //   the route's middleware snapshot is walked here, innermost
               //   first, then the global pipeline. A boundary that throws
               //   hands its Throwable to the next one outward.
               $Errored = self::rescue($Response, $Throwable);

               // ? A boundary may have handed this generation off (nested
               //   defer()/SSE), committed a streamed head (`open()`), or parked
               //   while the transport left. Never encode a second head onto a
               //   committed stream.
               if ($Cancellation->settled) { // @phpstan-ignore if.alwaysFalse
                  $Errored = null;
               }
               else if ($Response->committed || ($Errored !== null && $Errored->committed)) {
                  $Walk?->stop();
                  $Response->Deadline?->stop();
                  $Response->Deadline = null;
                  $Committed = $Response->committed ? $Response : $Errored;
                  if ($Errored === null) {
                     // Boundary committed a stream head and then threw: log and abort
                     if ($Throwable instanceof Timeout) {
                        self::warn($Response, $Throwable);
                     }
                     else if ($Throwable instanceof Eviction === false) {
                        $Snapshot = $Response->Request;
                        Throwables::notify($Throwable, [
                           'interface' => 'WPI',
                           'phase' => 'Stream',
                           'method' => $Snapshot->method ?? '',
                           'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
                           'peer' => $Snapshot->peer ?? '',
                        ]);
                     }
                     if ($Committed->Writer !== null && $Committed->Writer->closed === false) {
                        $Committed->Writer->abort(Writer::classify($Throwable));
                     }
                     $cleanlyClosed = $Committed->Writer !== null
                        && $Committed->Writer->closed
                        && $Committed->Writer->aborted === false
                        && $Cancellation->cancelled === false;
                     $Cancellation->finish();
                     if ($cleanlyClosed) {
                        $Exchange?->finish($Committed->code, $Committed->Writer->written);
                     }
                     else {
                        $Exchange?->finish(null);
                     }
                  }
                  else {
                     if ($Committed->Writer !== null && $Committed->Writer->closed === false) {
                        $Committed->Writer->close();
                     }
                     $Cancellation->finish();
                     if (
                        $Committed->Writer === null
                        || $Committed->Writer->aborted
                        || $Cancellation->cancelled
                     ) {
                        $Exchange?->finish(null);
                     }
                     else {
                        $Exchange?->finish($Committed->code, $Committed->Writer->written);
                     }
                  }
                  $Errored = null;
                  $selected = true;
               }
               else if ($Errored === null) {
                  // ?: Unhandled streamed request-body failures map directly to
                  //    RFC-compliant stream resets or client status codes
                  //    without reporting noise as an internal application error.
                  if ($Throwable instanceof BodyFailure) {
                     $bodyCode = match ($Throwable->Cause) {
                        BodyCauses::TooLarge => 413,
                        BodyCauses::IdleTimeout, BodyCauses::WallTimeout => 408,
                        BodyCauses::Budget => 503,
                        default => 0,
                     };
                     if ($bodyCode === 0) {
                        $Cancellation->finish();
                        if (
                           $Response->Request !== null
                           && $Response->Request->stream !== 0
                           && $Package->decoded instanceof Decoder_HTTP2
                           && isSet($Package->decoded->Streams[$Response->Request->stream])
                        ) {
                           self::abort(
                              $Package->decoded,
                              $Response->Request->stream,
                              $Throwable->Cause === BodyCauses::LengthMismatch
                                 ? HTTP2Errors::Protocol
                                 : HTTP2Errors::Cancel
                           );
                        }
                        $Exchange?->finish(null);
                        $selected = true;
                     }
                     else {
                        try {
                           $Errored = Catcher::respond($Response->Request, $Response, code: $bodyCode);
                        }
                        catch (Throwable) {
                           $Errored = new Response(code: $bodyCode, body: '');
                        }
                     }
                  }
                  else {
                     // ? Unhandled — a deferral past its budget, or a parse the
                     //   worker budget refused, is answered as unavailable, not
                     //   as an application error: no report intake, no debug
                     //   page. Recomputed: a boundary may have replaced the
                     //   Throwable on its way out.
                     $unavailable = $Throwable instanceof Timeout || $Throwable instanceof Refusal;
                     try {
                        $Errored = $unavailable
                           ? Catcher::respond($Response->Request, $Response, code: 503)
                           : Catcher::respond($Response->Request, $Response, $Throwable);
                     }
                     catch (Throwable) {
                        $Errored = new Response(code: $unavailable ? 503 : 500, body: '');
                     }
                  }
               }

               if ($Errored !== null) { // @phpstan-ignore notIdentical.alwaysTrue
                  // ! A fresh Response (Catcher's, or one a boundary built)
                  //   must carry the suspended job's exact transport/request
                  //   generation before serialization; the ambient
                  //   Server::$Request may already belong to an interleaved
                  //   HTTP/2 stream, and Encoder_HTTP2 reads this Cancellation
                  //   to tell normal stream completion from teardown. The
                  //   private clone answered in place already carries all four.
                  if ($Errored !== $Response) {
                     $Errored->Package = $Package;
                     $Errored->Request = $Response->Request;
                     $Errored->Exchange = $Exchange;
                     $Errored->Cancellation = $Cancellation;
                  }

                  // @ Sealing pass over the chosen answer — the synchronous
                  //   unwind decorates a boundary's response on its way out.
                  //   Contained: a throwing seal never forfeits the answer.
                  $SealError = null;
                  try {
                     self::seal($Response, $Errored);
                  }
                  catch (Throwable $Unsealed) {
                     $SealError = $Unsealed;
                     $Snapshot = $Response->Request;
                     $Unsealed instanceof Eviction || Throwables::notify($Unsealed, [
                        'interface' => 'WPI',
                        'phase' => 'Sealing',
                        'method' => $Snapshot->method ?? '',
                        'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
                        'peer' => $Snapshot->peer ?? '',
                     ]);
                  }

                  // @ The work — or the boundary — may have written the
                  //   Session before this point: persist as the synchronous
                  //   cycle would, without letting a backend failure replace
                  //   the response already chosen (skipped when `seal()`
                  //   already committed a streaming head and persisted).
                  try {
                     // ? The client left while the seal waited
                     if (
                        $Cancellation->settled === false // @phpstan-ignore identical.alwaysTrue (a seal may have waited)
                        && $Response->committed === false
                        && $Errored->committed === false
                     ) {
                        self::persist($Response);
                        $persisted = true;
                     }
                  }
                  catch (Throwable $Unsaved) {
                     $Snapshot = $Response->Request;
                     $Unsaved instanceof Eviction || Throwables::notify($Unsaved, [
                        'interface' => 'WPI',
                        'phase' => 'Session',
                        'method' => $Snapshot->method ?? '',
                        'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
                        'peer' => $Snapshot->peer ?? '',
                     ]);
                  }

                  // ! The walk's deadline — and any deadline armed while
                  //   sealing (e.g. a HEAD stream) — ends here before
                  //   settlement or encode so it can never poison a pooled Fiber.
                  $Walk?->stop();
                  $Response->Deadline?->stop();
                  $Response->Deadline = null;

                  // ? A `Sealing` middleware may have committed a stream head
                  //   on `$Response` or `$Errored`: abort on a sealing error so
                  //   clients detect truncation, or close cleanly otherwise.
                  if (
                     $Cancellation->settled === false // @phpstan-ignore identical.alwaysTrue (a seal or session save may have waited)
                     && ($Response->committed || $Errored->committed)
                  ) {
                     $Committed = $Response->committed ? $Response : $Errored;
                     if ($Committed->Writer !== null && $Committed->Writer->closed === false) {
                        if ($SealError !== null) {
                           $Committed->Writer->abort(Writer::classify($SealError));
                        }
                        else {
                           $Committed->Writer->close();
                        }
                     }
                     $Cancellation->finish();
                     if (
                        $Committed->Writer === null
                        || $Committed->Writer->aborted
                        || $Cancellation->cancelled
                     ) {
                        $Exchange?->finish(null);
                     }
                     else {
                        $Exchange?->finish($Committed->code, $Committed->Writer->written);
                     }
                     $selected = true;
                  }
                  // ? The client left while a seal or the session save waited
                  //   (whose catch swallowed Eviction): never call encode(),
                  //   which on HTTP/2 drains `$H2->outbox` control frames and
                  //   on HTTP/1.1 can mutate `$Package` without writing
                  else if ($Cancellation->settled === false) { // @phpstan-ignore identical.alwaysTrue (a seal or session save may have waited)
                     // ! The errored path never switches protocols: a `101`
                     //   left on the chosen answer (the work threw after
                     //   `upgrade()`) is answered `500`, never serialized
                     if ($Errored->code === 101) {
                        $Errored->code(500);
                     }

                     if (self::$reboundBound === false) {
                        self::alias();
                     }
                     $Connection = (self::$rebound === false && $Package instanceof Connection)
                        ? $Package
                        : $Package->Connection;

                     $encoded = is_resource($Connection->Socket) === false;
                     if ($encoded === false) {
                        // @ Connection management, as the success path above
                        $Snapshot = $Response->Request;
                        $pressured = $Snapshot !== null
                           && $Snapshot->stream === 0
                           && self::throttle()
                           && ($Errored->stream === false || $Snapshot->method === 'HEAD')
                           && ($Errored->chunked === false || self::$meminfo)
                           && (self::$meminfo || $Snapshot->method === 'HEAD' || strlen($Errored->Body->raw) < self::ADAPTIVE_CLOSE_MAX_BYTES);
                        $closing = $Snapshot !== null
                           && $Snapshot->stream === 0
                           && ($Snapshot->closeConnection || $pressured);
                        if ($closing) {
                           self::close($Errored);
                        }

                        try {
                           $buffer = $Errored->encode($Package, $length);
                           $encoded = true;
                        }
                        catch (Throwable) {
                           // A second serialization failure has no trustworthy wire
                           // status. Abandon this exchange and let transport cleanup
                           // continue without escaping the reactor or writing twice.
                        }
                     }

                     if ($encoded) {
                        $selected = true;
                        $Cancellation->finish();
                        $Exchange?->finish($Cancellation->cancelled ? null : $Errored->code);

                        if (
                           $Cancellation->cancelled === false
                           && is_resource($Connection->Socket)
                           && $Package->rejected === false
                           && $Package->lingering === 0
                           && $Connection->status <= Connections::STATUS_ESTABLISHED
                        ) {
                           // ! As the success path: the encode may have asked
                           //   to close too (a closing `upload()`)
                           if ($closing || $Package->closeAfterWrite) {
                              $Package->closeAfterDrain = true;
                              $Package->closeAfterWrite = true;
                           }

                           try {
                              $Package->writing(
                                 $Connection->Socket,
                                 $length,
                                 $buffer,
                              );
                           }
                           catch (Throwable) {
                              // Terminal response was already selected. A retry or
                              // second error head could desynchronize keep-alive.
                           }
                        }
                     }
                     else {
                        $Cancellation->cancel();
                        $Exchange?->finish(null);
                     }
                  }
               }
            }
         }
         // ! Clear `$inJob` before teardown starts: mirrors the inner `finally`
         //   semantics of `ab0bc5a9` so a mid-job `FiberExit` still reaches the
         //   outer `finally` and runs `unwind()` once, whereas a throw during
         //   teardown never invokes `unwind()` a second time or masks the error.
         $inJob = false;

         // ! Straight-line post-job teardown (zero `FAST_CALL`/`FAST_RET`):
         //   the overwhelmingly common settled buffered path skips cold deadline,
         //   writer, stream, and cancellation-abandonment branches; every other
         //   path delegates to `self::unwind()`, shared with the outer `finally`
         //   for `FiberExit` unwinds.
         if (
            $selected
            && $Cancellation->settled
            && $Cancellation->cancelled === false
            && $Walk === null
            && $Response->Deadline === null
            && $Response->budget === 0
            && $Response->Writer === null
            && $Response->counted === false
            && $Response->retired === false
            && $Response->relaxed === false
            && $Response->committed === false
         ) {
            $destroyed = false;
            if ($Response->Fiber !== null) {
               $Response->Fiber = null;
            }
            $Request = $Response->Request;
            if ($persisted === false && $Request !== null && $Request->sessioned) {
               try {
                  self::persist($Response);
                  $persisted = true;
               }
               catch (Throwable $Unsaved) {
                  Throwables::notify($Unsaved, [
                     'interface' => 'WPI',
                     'phase' => 'Session',
                     'method' => $Request->method,
                     'URI' => explode('?', $Request->URI, 2)[0],
                     'peer' => $Request->peer,
                  ]);
               }
            }
            $Request?->clean();
            $releasedOk = true;
            try {
               $Response->Resources->release();
            }
            catch (Throwable $Unreleased) {
               $releasedOk = false;
               Throwables::notify($Unreleased, [
                  'interface' => 'WPI',
                  'phase' => 'Resources',
                  'method' => $Request->method ?? '',
                  'URI' => explode('?', $Request->URI ?? '', 2)[0],
                  'peer' => $Request->peer ?? '',
               ]);
            }
            if (
               $releasedOk
               && ($Request === null || ($Request->hasFiles === false && $Request->Body::class === RequestBody::class))
            ) {
               $Response->cleaned = true;
            }
            if ($Request === null || $Request->sessioned === false) {
               $Response->Owner = null;
            }
            Language::unbind();
         }
         else {
            $destroyed = self::unwind($Response, $Cancellation, $Walk, $persisted);
         }

         // ! Clear request references before parking — a parked Fiber must
         //   not keep the previous Response/Package/Connection/buffer alive, nor
         //   the request snapshot its ledger reservation was just returned for
         $work = $Response = $Package = $Connection = $buffer = $length = null;
         $Cancellation = $Exchange = $Deadline = $Walk = null;
         $Errored = $Throwable = null;
         $Request = $Snapshot = null;
         $Unsealed = $Unsaved = $Unreleased = null;

         $Self = Fiber::getCurrent();
         $pooled = count(self::$Pool);

         // ? Pool at its ceiling (or not inside a Fiber), or a Fiber that is
         //   being destroyed — terminate instead
         if (
            $Self === null
            || $destroyed
            || (
               $pooled >= self::POOL_FLOOR
               && $pooled >= intdiv(TCP_Server_CLI::$maxWorkerPendingBytes, self::POOL_SHARE)
            )
         ) {
            return;
         }

         // @ Park and wait for the next job (the scheduler drops DETACH)
         if ($pooled === 0 && self::$PoolWeakRefs !== []) {
            self::$PoolWeakRefs = [];
         }
         self::$Pool[] = $Self;
         self::$PoolWeakRefs[] = $Reference;
         // ! Release the self-reference before parking — see wait(). This
         //   frame stays alive across every later job's suspension; holding
         //   the Fiber here would rebuild the self-cycle for every reused
         //   pooled Fiber.
         $Self = null;
         $Reference = null;
         // ? Above the floor: a trim returns what later waves leave idle
         if ($pooled >= self::POOL_FLOOR && self::$trimming === false) {
            self::arm();
         }

         try {
            /** @var array{0: Closure, 1: self, 2: Packages, 3: string, 4: Cancellation, 5: null|Exchange, 6: bool, 7: int|float, 8: null|Deadline, 9: stdClass|string, 10: WeakReference<Fiber<mixed,mixed,mixed,mixed>>} $next */
            $next = Fiber::suspend($parked);
            $job = $next;
            $next = null;
         }
         catch (FiberError) {
            // ? PHP is destroying this Fiber — its client left — and what the
            //   work threw while it unwound brought it here: it cannot park, so
            //   it is never lent to the next deferral. Nothing ran since it
            //   entered the pool: it is the last one there
            array_pop(self::$Pool);
            array_pop(self::$PoolWeakRefs);

            return;
         }
      }
      }
      finally {
         if ($inJob && $Response !== null && $Cancellation !== null) {
            self::unwind($Response, $Cancellation, $Walk, $persisted);
         }
      }
   }

   /**
    * Full deferred-job teardown for non-trivial exits (deadlines, streams,
    * cancellations, evictions) and mid-job `FiberExit` unwinds.
    *
    * @return bool Whether this Fiber was destroyed and must not return to the pool.
    */
   private static function unwind (
      self $Response,
      Cancellation $Cancellation,
      null|Deadline $Walk,
      bool $persisted,
   ): bool
   {
      // ! Every other path out of the catch (a boundary handed the
      //   generation off, or the transport left) stops the walk's
      //   deadline here
      $Walk?->stop();
      if ($Response->Deadline !== null) {
         $Response->Deadline->stop();
         $Response->Deadline = null;
      }
      if ($Response->budget !== 0) {
         $Response->budget = 0;
      }
      // ! A Fiber that is being destroyed is never lent again (read before
      //   clearing `$Response->Fiber` ahead of `Writer::abort()` so `retire()`
      //   never arms a throwaway deadline during `FiberExit`).
      $destroyed = $Cancellation->cancelled && $Response->Fiber === null;
      $Response->Fiber = null;
      // @ Ensure any uncommitted/open streaming Writer tears down cleanly
      //   even when the Fiber is destroyed directly (`FiberExit` bypasses catch)
      if ($Response->Writer !== null) {
         if ($Response->Writer->closed === false) {
            $Response->Writer->abort();
         }
         $Response->Writer = null;
      }
      if ($Response->counted) {
         $Response->retire();
      }
      if ($Response->retired) {
         $Response->retired = false;
         $Response->confined = false;
      }
      if ($Response->relaxed) {
         $Response->relaxed = false;
      }
      if ($Response->committed) {
         $Response->committed = false;
      }

      // @ Persist any session mutations from a settled non-abandoned
      //   generation that skipped the pre-encode save (inline SSE,
      //   nested defer, or post-open streaming mutations on an existing
      //   session). An abandonment (cancelled: client left) persists nothing.
      if ($persisted === false && $Cancellation->settled && $Cancellation->cancelled === false) {
         try {
            self::persist($Response);
         }
         catch (Throwable $Unsaved) {
            $Snapshot = $Response->Request;
            Throwables::notify($Unsaved, [
               'interface' => 'WPI',
               'phase' => 'Session',
               'method' => $Snapshot->method ?? '',
               'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
               'peer' => $Snapshot->peer ?? '',
            ]);
         }
      }

      // ! A path that neither selected nor handed off is abandonment.
      //   cancel() is idempotent and its committed bridge closes the
      //   Exchange without inventing a response status.
      if ($Cancellation->settled === false) {
         $Cancellation->cancel();
      }
      $Response->Deadline = null;

      // @ Deferred multipart ownership lives on this private Response
      //   clone. Reclaim it after work/encoding on success, exception,
      //   or once resumed work observes that its socket was closed.
      $Request = $Response->Request;
      $Request?->clean();

      // @ This generation's own resources end their request with it — a
      //   KV resource hands back its unfinished commands here (H-HSC-2)
      //   — and the registry, with the instances it built, stops holding
      //   this clone strongly. Guarded: the cleanup below must run.
      try {
         $Response->Resources->release();
      }
      catch (Throwable $Unreleased) {
         $Snapshot = $Response->Request;
         Throwables::notify($Unreleased, [
            'interface' => 'WPI',
            'phase' => 'Resources',
            'method' => $Snapshot->method ?? '',
            'URI' => explode('?', $Snapshot->URI ?? '', 2)[0],
            'peer' => $Snapshot->peer ?? '',
         ]);
      }

      // ! Last framework edge back to the clone: freed by refcounting once
      //   its frames let go, except for abandoned/Session-bearing generations
      //   which keep collector timing (BG-15).
      if ($Cancellation->cancelled === false && $Request?->sessioned !== true) {
         $Response->Owner = null;
      }

      // @ Drop this job's locale binding before the Fiber is pooled
      Language::unbind();

      // @ The work of a request that was over ended too (see Evictions::evict())
      if ($Cancellation->cancelled && ($Self = Fiber::getCurrent()) !== null) {
         Evictions::finish($Self, $Response);
      }

      return $destroyed;
   }

   /**
    * Install this deferred response's admitted HTTP context for one Fiber
    * execution segment. The scheduler pairs every call with unbind().
    *
    * The Router keeps one Route object for the worker's life: every route
    * handler is bound to it at registration. So the generation's Route state
    * (params, path, middleware chain) is swapped INTO that object for the
    * segment, never the object itself — a handler reached from deferred work
    * (behind a middleware that deferred, or registered while the Router was
    * warmed inside a deferral) reads this request's state, not another's.
    */
   private function bind (): void
   {
      $Request = $this->Request;
      $Router = $this->Router;
      $RouteParams = $this->RouteParams;

      if ($Request === null || $Router === null || $RouteParams === null) {
         return;
      }

      $WPI = WPI;
      $Current = $Router->Route;
      if (self::$SavedOwner === null) {
         self::$SavedOwner = $this;
         self::$SavedRequest = $WPI->Request;
         self::$SavedResponse = $WPI->Response;
         self::$SavedRouter = $WPI->Router;
         self::$SavedParams = $Current->Params;
         self::$savedPath = $Current->path;
         self::$SavedMiddlewares = $Current->Middlewares;
      }
      else {
         $this->Contexts[] = [
            'Request' => $WPI->Request,
            'Response' => $WPI->Response,
            'Router' => $WPI->Router,
            'Params' => $Current->Params,
            'path' => $Current->path,
            'Middlewares' => $Current->Middlewares,
         ];
      }

      $WPI->Request = $Request;
      $WPI->Response = $this;
      if ($WPI->Router !== $Router) {
         $WPI->Router = $Router;
      }
      // ! Install the generation's Route state into the Router's one Route
      if ($Current->Params !== $RouteParams) {
         $Current->Params = $RouteParams;
      }
      if ($Current->path !== $this->routePath) {
         $Current->path = $this->routePath;
      }
      if ($Current->Middlewares !== $this->RouteMiddlewares) {
         $Current->Middlewares = $this->RouteMiddlewares;
      }
   }

   /**
    * Restore the ambient HTTP context that preceded the current Fiber
    * execution segment.
    *
    * Routing inside the segment (a global middleware deferred ahead of the
    * Router) writes the path, params and chain through the Router's one
    * Route: that state is written back into the generation's Route first,
    * so the next segment — and a nested defer() cloning it — resumes with
    * what this one routed.
    */
   private function unbind (): void
   {
      if ($this->Contexts === [] && self::$SavedOwner === $this) {
         $SavedRequest = self::$SavedRequest;
         $SavedResponse = self::$SavedResponse;
         $SavedRouter = self::$SavedRouter;
         $SavedParams = self::$SavedParams;
         $savedPath = self::$savedPath;
         $SavedMiddlewares = self::$SavedMiddlewares;
         self::$SavedOwner = null;
         self::$SavedRequest = null;
         self::$SavedResponse = null;
         self::$SavedRouter = null;
         self::$SavedParams = null;
         if ($savedPath !== '') {
            self::$savedPath = '';
         }
         if ($SavedMiddlewares !== []) {
            self::$SavedMiddlewares = [];
         }

         $Router = $this->Router;
         if ($Router !== null) {
            $Current = $Router->Route;
            // ! Write back what this segment wrote through the Router's Route
            if ($this->RouteParams !== null) {
               if ($this->RouteParams !== $Current->Params) {
                  $this->RouteParams = $Current->Params;
               }
               if ($this->routePath !== $Current->path) {
                  $this->routePath = $Current->path;
               }
               if ($this->RouteMiddlewares !== $Current->Middlewares) {
                  $this->RouteMiddlewares = $Current->Middlewares;
               }
               if ($this->Route !== null) {
                  if ($this->Route->Params !== $Current->Params) {
                     $this->Route->Params = $Current->Params;
                  }
                  if ($this->Route->path !== $Current->path) {
                     $this->Route->path = $Current->path;
                  }
                  if ($this->Route->Middlewares !== $Current->Middlewares) {
                     $this->Route->Middlewares = $Current->Middlewares;
                  }
               }
            }
            // ! Restore the state the segment found
            if ($SavedParams !== null && $Current->Params !== $SavedParams) {
               $Current->Params = $SavedParams;
            }
            if ($Current->path !== $savedPath) {
               $Current->path = $savedPath;
            }
            if ($Current->Middlewares !== $SavedMiddlewares) {
               $Current->Middlewares = $SavedMiddlewares;
            }
         }

         $WPI = WPI;
         if ($SavedRouter !== null && $WPI->Router !== $SavedRouter) {
            $WPI->Router = $SavedRouter;
         }
         if ($SavedResponse !== null) {
            $WPI->Response = $SavedResponse;
         }
         if ($SavedRequest !== null) {
            $WPI->Request = $SavedRequest;
         }

         return;
      }

      $Context = array_pop($this->Contexts);

      if ($Context === null) {
         return;
      }

      $Router = $this->Router;
      if ($Router !== null) {
         $Current = $Router->Route;
         // ! Write back what this segment wrote through the Router's Route
         if ($this->RouteParams !== null) {
            $this->RouteParams = $Current->Params;
            $this->routePath = $Current->path;
            $this->RouteMiddlewares = $Current->Middlewares;
            if ($this->Route !== null) {
               $this->Route->Params = $Current->Params;
               $this->Route->path = $Current->path;
               $this->Route->Middlewares = $Current->Middlewares;
            }
         }
         // ! Restore the state the segment found
         $Current->Params = $Context['Params'];
         $Current->path = $Context['path'];
         $Current->Middlewares = $Context['Middlewares'];
      }

      $WPI = WPI;
      $WPI->Router = $Context['Router'];
      $WPI->Response = $Context['Response'];
      $WPI->Request = $Context['Request'];
   }

   /**
    * Whether a parameter type admits the Request snapshot.
    */
   private static function accept (null|ReflectionType $Type): bool
   {
      if ($Type instanceof ReflectionNamedType) {
         return is_a(Request::class, $Type->getName(), true);
      }
      if ($Type instanceof ReflectionUnionType) {
         foreach ($Type->getTypes() as $Member) {
            if (self::accept($Member)) {
               return true;
            }
         }
      }

      return false;
   }

   /**
    * Run response work on a pooled Fiber that may park on the worker reactor.
    *
    * An HTTP/1.1 connection parks one deferral at a time: the requests it
    * pipelines behind a parked one wait, undecoded, until its response is
    * written, and are answered in order. Each parked deferral is charged to
    * the worker memory budget (`Request::capture()`).
    *
    * @param Closure $work The deferred work, receiving this Response and —
    *    when it declares a second parameter that accepts a Request — the
    *    snapshot it answers, the same object as `$Response->Request`.
    * @param int|float $timeout Seconds the work may stay parked before a
    *    `Response\Timeout` is delivered at its suspension point; `0` uses
    *    `self::$deferredTimeout`, where `0` means unbounded. The budget
    *    re-arms on every expiry, counted from that expiry: work that catches
    *    the `Timeout` and parks again is interrupted again one budget later.
    * @param null|bool $evict Whether a client leaving throws `Response\Eviction`
    *    so `finally` and `catch` blocks may await asynchronously during
    *    `Evictions::$grace` (10 s); `null` uses `self::$deferredEviction`
    *    (`false` by default in 1.x: the Fiber is destroyed directly, as in 1.5).
    *
    * @throws Refusal When the worker memory budget cannot hold the request
    *    snapshot; left unhandled it is answered `503`.
    * @throws LogicException When a protocol switch is pending (`upgrade()`),
    *    or this Response is bound to no request (one
    *    the application built itself): the work would never run. The
    *    detached stand-in a resource kept past its job answers for, deferred
    *    from birth, defers nothing instead.
    */
   public function defer (Closure $work, int|float $timeout = 0, null|bool $evict = null): self
   {
      // ? A protocol switch is pending: the connection leaves HTTP when this
      //   response is emitted, and no deferred answer may follow it
      if ($this->Protocol !== null) {
         throw new LogicException(
            'defer() after upgrade(): the connection switches protocols when this response is emitted.'
         );
      }
      if (
         $this->committed
         || $this->opening
         || ($this->Exchange !== null && $this->Exchange->committed && $this->Exchange->finished === false)
      ) {
         throw new LogicException(
            'defer() after open(): the response head was already committed.'
         );
      }

      $Package = $this->Package;

      // ? No transport: a Response the application built itself, or one used
      //   outside a served request, has nowhere to run the work
      if ($Package === null) {
         // ? The detached stand-in (`substitute()`) is deferred from birth: a
         //   late call from a resource kept past its job defers nothing
         if ($this->deferred) {
            return $this;
         }

         throw new LogicException(
            'defer() needs a Response bound to a request: defer on the Response the handler received.'
         );
      }

      // ! Validate the capability before cloning or executing user work. A
      //   late failure could otherwise orphan a suspended Fiber after its
      //   callback had already produced side effects.
      $Event = TCP_Server_CLI::$Event;
      if ($Event instanceof Contextualizing === false) {
         throw new LogicException(
            'HTTP deferred execution requires a context-aware scheduler.'
         );
      }

      $Request = $this->Request;
      $Exchange = $this->promote();

      return $this->enroll($work, $timeout, $evict, $Package, $Event, $Request, $Exchange);
   }

   /**
    * Enroll a promoted request onto a pooled deferred Fiber (separated from
    * `defer()` right after `promote()` so OPcache tracing JIT compiles a warm
    * root trace for the enrollment hot path even when `Exchange::open()`
    * side-exits a cold-connection outer trace).
    *
    * @param Packages $Package
    * @param Scheduler&Contextualizing $Event
    * @param null|Request $Request
    * @param null|Exchange $Exchange
    * @return self
    */
   private function enroll (
      Closure $work,
      int|float $timeout,
      null|bool $evict,
      object $Package,
      object $Event,
      mixed $Request,
      mixed $Exchange,
   ): object
   {
      if ($Exchange?->finished) {
         // ! A retained stale clone cannot emit onto a keep-alive transport
         //   after its admitted exchange already terminated.
         $this->deferred = true;

         return $this;
      }
      if ($Exchange?->committed) {
         throw new LogicException(
            'defer() after open(): the response head was already committed.'
         );
      }
      if (
         $Exchange?->inspect()
         && $Event instanceof Cancelling === false
      ) {
         // ! Fail before clone/capture and before upload ownership moves.
         throw new LogicException(
            'Observed HTTP deferred execution requires scheduler cancellation support.'
         );
      }
      if ($this->deferred) {
         return $this;
      }

      $Parent = $this->Cancellation;
      $Lease = $Exchange?->Lease;
      if ($Lease !== null && $Lease->settled) {
         $Lease = null;
      }
      $Current = Fiber::getCurrent();
      if (
         $Lease !== null
         && (
            $Lease !== $Parent
            || $Current === null
            || Cancellation::fetch($Current) !== $Lease
         )
      ) {
         // ! Another Response generation already selected asynchronous output
         //   for this request. The running Fiber's identity is insufficient:
         //   user work can retain a sibling clone created before selection and
         //   invoke it from that same Fiber. A legitimate nested handoff needs
         //   both the target Response and the currently running Fiber to carry
         //   the active generation; neither identity alone grants authority.
         $this->deferred = true;

         return $this;
      }
      // ? Backstop — an HTTP/1.1 connection that already parks a deferral
      //   never parks another (its hold keeps the pipelined requests
      //   undecoded): answer nothing and close after the write
      if (self::$reboundBound === false) {
         self::alias();
      }
      $Connection = (self::$rebound === false && $Package instanceof Connection)
         ? $Package
         : $Package->Connection;
      $ConnectionScope = null;
      if ($Lease === null && ($Request === null || $Request->stream === 0)) {
         $ConnectionScope = Ownership::fetch($Connection);
         if (
            $ConnectionScope !== null
            && $ConnectionScope->closed === false
            && $ConnectionScope->Owners !== []
         ) {
            $this->deferred = true;
            $Package->closeAfterWrite = true;

            return $this;
         }
      }

      if (
         $Request !== null
         && $Request->stream !== 0
         && $Package->decoded instanceof Decoder_HTTP2
         && isSet($Package->decoded->Streams[$Request->stream]) === false
      ) {
         $this->deferred = true;
         $Exchange?->finish(null);
         $Parent?->cancel();

         return $this;
      }

      $this->deferred = true;
      $Response = null;
      $DeferredRequest = null;
      $Cancellation = null;
      $Fiber = null;
      $uploads = false;
      $movedFiles = [];
      $claimed = false;
      $PreviousLease = null;
      $detachedParent = false;
      $DetachedStream = null;
      /** @var null|Deadline $Deadline */
      $Deadline = null;
      $observedExchange = false;

      try {
         $shouldEvict = $evict ?? self::$deferredEviction;
         $before = ($shouldEvict && $this->Request !== null) ? Buffers::measure(Shares::Inbound) : 0;
         $this->capturing = true;
         try {
            $Response = clone $this;
         }
         catch (Throwable $CloneError) { // @phpstan-ignore catch.neverThrown (__clone() may throw)
            $this->capturing = false;

            throw $CloneError;
         }
         $this->capturing = false;
         // ! The source flag denotes handoff to this job. The private work
         //   clone starts clear so nested defer/SSE can signal a NEW handoff.
         $Response->deferred = false;
         if ($Response->evict !== $shouldEvict) {
            $Response->evict = $shouldEvict;
         }
         if ($Response->evicting) {
            $Response->evicting = false;
         }
         if ($Response->waiting) {
            $Response->waiting = false;
         }
         if ($Response->evicted) {
            $Response->evicted = false;
         }
         if ($Response->postponed) {
            $Response->postponed = false;
         }
         if ($Response->refusals !== 0) {
            $Response->refusals = 0;
         }
         if ($shouldEvict && $this->Request !== null) {
            $Response->held = Buffers::measure(Shares::Inbound) - $before;
         }
         else if ($Response->held !== 0) {
            $Response->held = 0;
         }
         if ($Response->pendingWait !== null) {
            $Response->pendingWait = null;
         }
         $DeferredRequest = $Response->Request;
         // ! capture() copied upload paths while the live Request still owns
         //   them. Clear the clone before any further extension point can
         //   throw; ownership is moved atomically only immediately pre-start.
         if ($DeferredRequest !== null && $DeferredRequest->hasFiles) {
            $DeferredRequest->files = [];
         }

         // ! Snapshot Router context and Route state after capture.
         $WPI = WPI;
         $Router = $WPI->Router;
         $RouterRoute = $Router->Route;
         $Response->Router = $Router;
         $Response->RouteParams = clone $RouterRoute->Params;
         $Response->routePath = $RouterRoute->path;
         $Response->RouteMiddlewares = $RouterRoute->Middlewares;

         $Reflection = new ReflectionFunction($work);
         $BoundRoute = $Reflection->getClosureThis();
         if ($BoundRoute instanceof Route) {
            // ! Non-static work bound to the Router's Route — or, from deferred
            //   work, to this generation's Route — gets its own Route clone
            //   sharing `$Response->RouteParams`, so `$this->Params` mutations
            //   stay mirrored in ambient `WPI->Router->Route` while escaping
            //   child closures (SSE ticks, timers, observers) never touch the
            //   shared worker `$RouterRoute` singleton. Static closures have
            //   `$BoundRoute === null` and skip both clone and rebind.
            if ($BoundRoute === $RouterRoute || $BoundRoute === $this->Route) {
               $WorkRoute = clone $RouterRoute;
               $WorkRoute->Params = $Response->RouteParams;
               $Response->Route = $WorkRoute;
            }
            else {
               $WorkRoute = clone $BoundRoute;
            }
            $work = $work->bindTo($WorkRoute, $WorkRoute) ?? $work;
         }
         // ! Hand the snapshot only to a second parameter that can take it:
         //   a required one (a one-argument call could never have satisfied
         //   it) or an optional one typed to accept a Request. An untyped,
         //   `mixed` or variadic optional parameter keeps the default its
         //   author wrote for the one-argument call.
         if ($Reflection->getNumberOfParameters() >= 2) {
            $Parameter = $Reflection->getParameters()[1] ?? null;
            $wants = $Parameter !== null
               && $Parameter->isVariadic() === false
               && (
                  $Parameter->isOptional() === false
                  || self::accept($Parameter->getType())
               );
         }
         else {
            $wants = false;
         }

         if (self::$BindRequest === null) {
            self::initialize();
         }

         $Fiber = array_pop(self::$Pool);
         if ($Fiber === null) {
            $Reference = null;
            $Fiber = self::spawn($Reference);
            $fresh = true;
         }
         else {
            $Reference = array_pop(self::$PoolWeakRefs);
            if ($Reference === null || $Reference->get() !== $Fiber) {
               $Reference = WeakReference::create($Fiber);
            }
            $fresh = false;
            /** @var stdClass $ParkedCounter */
            $ParkedCounter = self::$Parked;
            $ParkedCounter->popped++;
         }
         // ! The pool's low-water mark: what stays below it went untaken
         $pooled = count(self::$Pool);
         if ($pooled < self::$low) {
            self::$low = $pooled;
         }

         $Cancellation = Cancellation::open($Fiber, $Reference);
         $Response->Cancellation = $Cancellation;
         $Response->linked = true;
         if ($DeferredRequest !== null) {
            /** @var Closure(Request,null|Cancellation):void $BindRequest */
            $BindRequest = self::$BindRequest;
            $BindRequest($DeferredRequest, $Cancellation);
         }
         $Response->Fiber = $Fiber;

         // ! Handled weakly for symmetry with Select::bind(): `$Response->Fiber`
         //   is what owns the pooled Fiber for this generation, and the worker-
         //   shared settler drops it at settle without allocating a closure or
         //   `&$Deadline` reference box per request.
         /** @var Closure(object,WeakReference<Fiber<mixed,mixed,mixed,mixed>>,bool):void $Settler */
         $Settler = self::$Settler;
         $Cancellation->guard($Response, $Reference, $Settler);

         // @ Transport/RST teardown owns the generation before user work.
         $Response->retain($Cancellation, $ConnectionScope, $Connection);
         if ($Cancellation->settled) {
            $Exchange?->finish(null);
            $Parent?->cancel();

            return $this;
         }

         // ! Publish the child as the request-global selection lease BEFORE
         //   user work starts. A sibling Response retained before defer() must
         //   not launch a competing job or SSE head from inside this Fiber.
         //   claim() does not terminalize the parent: a setup/scheduler failure
         //   can still restore it and flow into Catcher.
         if ($Exchange !== null) {
            $ObservedLease = $Exchange->Lease;
            if ($ObservedLease !== null && $ObservedLease->settled) {
               $ObservedLease = null;
            }
            if ($ObservedLease !== null && $ObservedLease !== $Parent) {
               $Cancellation->cancel();

               return $this;
            }

            $PreviousLease = $Exchange->claim($Cancellation);
            $claimed = $Exchange->Lease === $Cancellation;
         }

         // @ Move completed uploads only after every preflight and ownership
         //   attachment succeeded, with no callback between the two writes.
         if ($Request !== null && $DeferredRequest !== null && $Request->hasFiles) {
            $movedFiles = $Request->files;
            $DeferredRequest->files = $movedFiles;
            $Request->files = [];
            $uploads = true;
         }

         // ! The generation's budget rides with the job: the deferred loop
         //   bounds the boundary walk with it once the work's own deadline
         //   was spent, whatever Throwable the work ended on.
         $budget = $timeout > 0 ? $timeout : self::$deferredTimeout;
         // ! The generation's deadline: only allocated when a positive budget
         //   is active (`$deferredTimeout === 0` is unbounded and never armed).
         $Deadline = $budget > 0
            ? new Deadline(
               $Event,
               $Reference,
               $Cancellation,
               $budget,
               static fn (int|float $budget): Timeout => new Timeout($budget)
            )
            : null;
         $Response->Deadline = $Deadline;
         $isPoll = $Event::class === Poll::class;
         /** @var stdClass $ParkedSentinel */
         $ParkedSentinel = self::$Parked;
         $parked = $isPoll ? $ParkedSentinel : Scheduler::DETACH;
         // @ On nested handoffs, temporarily detach the parent generation from
         //   `$Package->Connection` and, on HTTP/2, `$Stream` before running
         //   the child inline (re-attaching both on rollback), so synchronous
         //   child completion neither leaves `$Parent` disarming
         //   `Decoder_HTTP2::guard()` nor triggers premature `$Parent->cancel()`
         //   via the close that follows the child's answer — `$Stream->close()`
         //   ahead of `Exchange::finish(200)`, or an HTTP/1.1 connection the
         //   client asked to close: the parent handed off, nobody left it.
         if (
            $Parent !== null
            && $Request !== null
            && $Parent->settled === false
         ) {
            Ownership::detach($Connection, $Parent);
            $H2 = $Request->stream === 0 ? null : $Package->decoded;
            if ($H2 instanceof Decoder_HTTP2 && isSet($H2->Streams[$Request->stream])) {
               $DetachedStream = $H2->Streams[$Request->stream];
               Ownership::detach($DetachedStream, $Parent);
            }
            $detachedParent = true;
         }
         self::$deferrals++;
         $job = [
            $work,
            $Response,
            $Package,
            $Current === null ? Language::$locale : Language::resolve(),
            $Cancellation,
            $Exchange,
            $wants,
            $budget,
            $Deadline,
            $parked,
            $Reference,
         ];
         if ($Current === null) {
            $Response->bind();
            try {
               $suspendedValue = $fresh
                  ? $Fiber->start($job)
                  : $Fiber->resume($job);
            }
            catch (Throwable $RunError) {
               $Response->unbind();

               throw $RunError;
            }
            $Response->unbind();
         }
         else {
            $suspendedValue = self::launch($Fiber, $Response, $fresh, $job);
         }
         $job = null;

         if ($Fiber->isSuspended() && $suspendedValue !== $parked && $suspendedValue !== Scheduler::DETACH) {
            if ($Cancellation->settled) { // @phpstan-ignore if.alwaysFalse
               if ($Response->evicting === false) { // @phpstan-ignore identical.alwaysTrue (eviction may admit while running)
                  $Response->Fiber = null;
                  $Response->Request?->clean();
               }
               if ($Cancellation->cancelled) {
                  $Exchange?->finish(null);
                  $Parent?->cancel();
               }
               else {
                  $Parent?->finish();
               }

               return $this;
            }

            if ($isPoll) {
               /** @var Poll $Event */
               /** @var Closure(object):void $Enter */
               $Enter = self::$Enter;
               /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void $Leave */
               $Leave = self::$Leave;
               $Event->attach($Fiber, $Response, $Enter, $Leave, $Cancellation, $ParkedSentinel);
            }
            else if ($Event::class === Select::class) {
               /** @var Select $Event */
               /** @var Closure(object):void $Enter */
               $Enter = self::$Enter;
               /** @var Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void $Leave */
               $Leave = self::$Leave;
               $Event->attach($Fiber, $Response, $Enter, $Leave, $Cancellation);
            }
            else {
               $Enter = static function () use ($Response): void {
                  $Response->bind();
               };
               $Leave = static function () use (
                  $Cancellation,
                  $Fiber,
                  $Response,
               ): void {
                  $Response->unbind();
                  // ! Cancellation can race a RUNNING segment that directly
                  //   suspends. Deterministically reclaim it at the boundary.
                  if (
                     $Cancellation->settled // @phpstan-ignore booleanAnd.leftAlwaysFalse
                     && $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
                  ) {
                     if ($Response->evicting === false) { // @phpstan-ignore identical.alwaysTrue (eviction may admit while running)
                        if ($Response->Fiber === $Fiber) {
                           $Response->Fiber = null;
                        }
                        $Response->Request?->clean();
                     }
                  }
                  else if (
                     $Response->retired
                     && $Response->confined === false
                     && $Fiber->isSuspended() // @phpstan-ignore booleanAnd.rightAlwaysTrue
                  ) {
                     $Response->confine();
                  }
               };

               $Event->bind($Fiber, $Enter, $Leave);
            }
            if ($Event->schedule($Fiber, $suspendedValue) === false) {
               // ? Select may have delivered a rejection through the Fiber,
               //   allowing Catcher to select a response before returning.
               if ($Cancellation->settled === false) { // @phpstan-ignore identical.alwaysTrue
                  throw new LogicException(
                     'HTTP deferred execution was rejected by the scheduler.'
                  );
               }
            }

            // @ Deadline — a parked deferral is bounded by the per-call budget
            //   or the server default, on every suspension: each expiry
            //   delivers a `Timeout` and re-arms the same budget, so work that
            //   catches one and parks again is interrupted again. Terminal
            //   disarming runs inside the primary `$Cancellation` guard above.
            if ($Deadline !== null && $Response->Deadline === $Deadline) {
               $Deadline->arm();
            }
            if ($Response->retired && $Response->confined === false && $Cancellation->settled === false) { // @phpstan-ignore booleanAnd.rightAlwaysTrue (schedule() may settle re-entrantly)
               $Response->confine();
            }

            // @ Hold — an HTTP/1.1 connection answers in request order (RFC
            //   9112 §9.3.2): the requests pipelined behind this parked
            //   deferral wait undecoded in the transport carry, charged, so
            //   a connection parks one deferral at a time. A nested handoff
            //   finds the slot taken and shares this Exchange.
            if (
               $Exchange !== null
               && $Request?->stream === 0
               && $Package->Decoder === null
            ) {
               $Hold = Exchange::acquire();
               $Package->Decoder = $Hold;
               $observedExchange = true;
               $Exchange->hold(
                  $Event,
                  $Package,
                  $Hold,
                  $Request->closeConnection,
                  $Cancellation,
               );
            }
         }

         // @ Commit the asynchronous selection only after inline completion
         //   or successful scheduler admission. Cancellation before commit is
         //   rollback; cancellation afterward closes the Exchange as no-status.
         if ($Exchange !== null) {
            $Cancellation->relay($Exchange);
            if ($observedExchange === false) {
               $Exchange->relay($Cancellation);
            }
         }

         // ! Settle the running parent generation before publishing the child
         //   lease. Propagate child cancellation so aborted HTTP/2 streams still
         //   mark the parent cancelled while normal completions finish cleanly.
         if ($Cancellation->cancelled) {
            $Parent?->cancel();
         }
         else {
            $Parent?->finish();
         }
         $this->Cancellation = $Cancellation;
         $this->linked = false;

         return $this;
      }
      catch (Throwable $Throwable) {
         // ? A synchronously completed child/SSE already selected the wire.
         //   Orchestration errors after that boundary cannot append a 500.
         if (
            $Cancellation !== null
            && $Cancellation->settled
            && $Cancellation->cancelled === false
            && $Exchange?->finished === true
         ) {
            $Parent?->finish();

            return $this;
         }

         $this->deferred = false;
         // ! Roll back sole upload ownership before cancellation observers can
         //   clean the rejected child. The caller/parent Request then resumes
         //   its normal lifecycle and remains responsible for final cleanup.
         if ($uploads && $Request !== null && $DeferredRequest !== null) {
            $DeferredRequest->files = [];
            $currentFiles = $Request->files;
            if ($currentFiles === []) {
               $Request->files = $movedFiles;
            }
            else {
               // ! A custom scheduler may re-enter application code during
               //   admission and add new uploads. Preserve both ownership
               //   maps instead of overwriting either branch. Distinct top-
               //   level keys retain their ordinary upload-record shape, and
               //   clean() recursively reclaims every tmp_name.
               $restoredFiles = $currentFiles;
               foreach ($movedFiles as $name => $file) {
                  $restoredName = $name;
                  while (array_key_exists($restoredName, $restoredFiles)) {
                     $restoredName = "deferred_{$restoredName}";
                  }
                  $restoredFiles[$restoredName] = $file;
               }
               $Request->files = $restoredFiles;
            }
            $uploads = false;
         }
         $Cancellation?->cancel();
         if (
            $detachedParent
            && $Parent !== null
            && $Parent->settled === false
         ) {
            Ownership::attach($Connection, $Parent);
            if ($DetachedStream !== null && $Parent->settled === false) {
               Ownership::attach($DetachedStream, $Parent);
            }
         }
         if (
            $claimed
            && $Exchange !== null
            && $Exchange->finished === false
            && $PreviousLease !== null
            && $PreviousLease->settled === false
            && ($Exchange->Lease === null || $Exchange->Lease->settled)
         ) {
            $Exchange->claim($PreviousLease);
         }
         if ($DeferredRequest !== null) {
            if ($uploads === false) {
               // ! The live Request still owns these paths on pre-commit
               //   rollback; release only the captured body reservation.
               $DeferredRequest->files = [];
            }
            $DeferredRequest->clean();
         }
         if (
            $Fiber !== null
            && $Response !== null // @phpstan-ignore notIdentical.alwaysTrue
            && $Response->Fiber === $Fiber
         ) {
            $Response->Fiber = null;
         }

         throw $Throwable;
      }
   }

   /**
    * Construct a fresh pooled worker Fiber on pool miss (cold helper kept out
    * of `enroll()` so OPcache tracing JIT compiles the warm-pool path without
    * recording `new Fiber(...)` / `WeakReference::create()`).
    *
    * @param null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> $Reference
    * @param-out WeakReference<Fiber<mixed,mixed,mixed,mixed>> $Reference
    * @return Fiber<mixed,mixed,mixed,mixed>
    */
   private static function spawn (null|WeakReference &$Reference): Fiber
   {
      $Loop = self::$Loop ??= self::loop(...);
      $Fiber = new Fiber($Loop);
      $Reference = WeakReference::create($Fiber);

      return $Fiber;
   }

   /**
    * Start or resume a deferred Fiber inside a nested Fiber using `try/finally`
    * so `FiberExit` unwind still restores the outer Response binding (kept out
    * of `defer()` so OPcache tracing JIT compiles `defer()` on the main stack).
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param array<int,mixed> $job
    */
   private static function launch (Fiber $Fiber, self $Response, bool $fresh, array $job): mixed
   {
      $Active = $Fiber;
      unset($Fiber);
      $Response->bind();
      try {
         return $fresh
            ? $Active->start($job)
            : $Active->resume($job);
      }
      finally {
         $Response->unbind();
      }
   }
   /**
    * Wait for the deferred work to complete and the response to be sent.
    *
    * Yields control back to the event loop. Outside work started by `defer()` —
    * a route that calls it directly, a job that already handed off, a `finally`
    * once the client left — it suspends nothing and returns at once (`$parked`
    * tells): never loop on it there. The Fiber is resumed based on the value
    * passed:
    * - `null` (default): tick-based — resumes on the next event loop iteration.
    * - `resource` (stream): read I/O-bound — resumes when `stream_select()` detects readability on the stream.
    * - `Readiness`: explicit read/write I/O-bound — resumes when `stream_select()` detects the requested readiness.
    *
    * A timed pause is `sleep()`, never a `Delay` handed here.
    *
    * @param Readiness|resource|null $value A readiness request, stream resource, or null for tick-based.
    *
    * @return Response The Response instance, for chaining.
    *
    * @throws InvalidArgumentException When `$value` is none of these.
    * @throws Eviction Once when eviction is enabled and the client left, or
    *    after repeated direct calls inside a cancelled, unparkable Fiber.
    */
   public function wait (mixed $value = null): self
   {
      return $this->suspend($value, bounded: true);
   }

   /**
    * Suspend or immediately return from a resource/direct wait.
    *
    * Direct calls (`$bounded = true`) inside a cancelled, unparkable Fiber
    * throw `Eviction` past `REFUSALS` so retry loops whose `finally` threw
    * cannot spin forever; `Scheduling` resource bridges (`$bounded = false`)
    * receive `$parked = false` and drive their own synchronous wait.
    *
    * @throws InvalidArgumentException When `$value` is none of these.
    * @throws Eviction When the client left (eviction on) or direct calls spin
    *    past `REFUSALS` in a cancelled, unparkable Fiber.
    */
   private function suspend (mixed $value = null, bool $bounded = false): self
   {
      if ($value !== null && $value instanceof Readiness === false && is_resource($value) === false) {
         throw new InvalidArgumentException('HTTP response wait expects Readiness, resource or null.');
      }

      // ? Guard: only suspend from a Fiber created by defer()
      $Current = Fiber::getCurrent();
      if ($Current === null || $this->Fiber !== $Current) {
         $this->parked = false;

         if (
            $bounded
            && $Current !== null
            && $this->Cancellation?->cancelled === true
            && ++$this->refusals > self::REFUSALS
         ) {
            throw new Eviction;
         }

         return $this;
      }
      // ! A compiled variable lives until its frame exits. Kept across the
      //   suspension it would make the parked stack reference its own Fiber
      //   — a self-cycle only the cycle collector can break — so an evicted
      //   generation could never be destroyed, and its finally never run, at
      //   the reactor's safe point. Release it before parking.
      unset($Current);

      // @ Suspend current Fiber until resumed by deferred work
      if ($this->evict === false) {
         Fiber::suspend($value);
         $this->parked = true;

         return $this;
      }

      $wasEvicted = $this->evicted;
      if ($wasEvicted) {
         Evictions::tell($this->evicted);
      }

      // @@ Once. A client departure during the wait wakes the Fiber to migrate
      //    onto its grace generation: if `Evictions::tell()` postpones delivery
      //    (inside an `Announcements` listener), re-park on the original wait
      //    target (`Readiness` / stream) rather than returning early on an
      //    unread socket.
      while (true) {
         $this->waiting = true;
         if ($this->evicting) {
            $this->pendingWait = $value;
            $this->postponed = $this->evicted;
         }

         try {
            Fiber::suspend($value);
         }
         catch (Throwable $Throwable) {
            $this->waiting = false;
            $this->postponed = false;
            $this->pendingWait = null;

            if ($Throwable instanceof FiberError && $this->Cancellation?->cancelled === true) {
               $this->Fiber = null;
               $this->parked = false;

               if ($bounded && ++$this->refusals > self::REFUSALS) {
                  throw new Eviction;
               }

               return $this;
            }

            throw $Throwable;
         }

         $this->waiting = false;
         $this->postponed = false;
         $this->pendingWait = null;

         if ($this->evicted) {
            Evictions::tell($this->evicted);

            if (
               ($wasEvicted === false || $this->evicting)
               && $value !== null
               && ($value instanceof Readiness === false || $value->deadline <= 0.0 || microtime(true) < $value->deadline)
            ) {
               $wasEvicted = true;
               $this->evicting = false;

               continue;
            }
         }

         break;
      }

      $this->parked = true;

      return $this;
   }

   /**
    * Suspend the current Fiber until the worker loop resumes it.
    *
    * @return bool False when the process ends and nothing can resume it: the
    *    work of a request that is over goes on without a wait, as in a Fiber
    *    that is destroyed.
    *
    * @throws Eviction When the request ended meanwhile, or while the work ran.
    */
   private function park (mixed $value): bool
   {
      // ?
      if ($this->evicted) {
         Evictions::tell($this->evicted);
      }

      $this->waiting = true;
      if ($this->evicting) {
         $this->pendingWait = $value;
         $this->postponed = $this->evicted;
      }

      try {
         Fiber::suspend($value);
      }
      catch (Throwable $Throwable) {
         $this->waiting = false;
         $this->postponed = false;
         $this->pendingWait = null;

         if ($Throwable instanceof FiberError && $this->Cancellation?->cancelled === true) {
            $this->Fiber = null;

            if (++$this->refusals > self::REFUSALS) {
               throw new Eviction;
            }

            return false;
         }

         throw $Throwable;
      }

      $this->waiting = false;
      $this->postponed = false;
      $this->pendingWait = null;

      // ?
      if ($this->evicted) { // @phpstan-ignore if.alwaysFalse (written while it was parked)
         Evictions::tell($this->evicted);
      }

      // :
      return true;
   }

   /**
    * Pause the deferred work for `$seconds` without blocking the worker.
    *
    * Parks the work's Fiber on one monotonic one-shot timer (a `Delay`) and
    * returns once it fires: the worker serves every other connection
    * meanwhile. The deferral budget keeps running while it sleeps — a
    * `Response\Timeout` is thrown from this call, and when eviction is enabled
    * an `Eviction` is thrown if the client leaves (otherwise the Fiber is
    * destroyed directly, running only its `finally` blocks). Outside work
    * started by `defer()`, and for `0`, it returns at once.
    *
    * @param int|float $seconds Seconds to pause: finite, zero or more.
    *
    * @return Response The Response instance, for chaining.
    *
    * @throws InvalidArgumentException When `$seconds` is negative, `NAN` or infinite.
    * @throws Eviction When the client left (eviction on), or after repeated
    *    calls inside a cancelled, unparkable Fiber.
    */
   public function sleep (int|float $seconds): self
   {
      // ? A zero-second sleep always returns at once (1.x contract); fast-path
      //   skips allocating a `Delay` object while keeping negative/NAN/INF
      //   validation on `new Delay($seconds)` below.
      if ($seconds === 0 || $seconds === 0.0) {
         return $this;
      }

      // ! Validated wherever it runs: a bad duration is a bug in or out of a Fiber.
      //   Positive finite durations reuse immutable cached `Delay` instances (1-slot
      //   MRU avoiding string allocation + hash lookup, backed by cap-64 lossless
      //   IEEE-754 `pack('d', ...)` map immune to `ini_get('precision')`).
      if ($seconds === self::$lastDelaySeconds && self::$LastDelay !== null) {
         $Delay = self::$LastDelay;
      }
      else if ($seconds > 0 && $seconds < INF) {
         $delayKey = is_int($seconds) ? "i{$seconds}" : 'f' . pack('d', $seconds);
         $Delay = self::$Delays[$delayKey] ?? null;
         if ($Delay === null) {
            $Delay = new Delay($seconds);
            // ? Sub-nanosecond positive float rounds to 0 ns: return at once
            //   without polluting `$Delays` or `$LastDelay`.
            if ($Delay->nanoseconds === 0) {
               return $this;
            }
            if (count(self::$Delays) < self::DELAY_CACHE_LIMIT) {
               self::$Delays[$delayKey] = $Delay;
            }
         }
         self::$lastDelaySeconds = $seconds;
         self::$LastDelay = $Delay;
      }
      else {
         $Delay = new Delay($seconds);
      }

      // ? Sub-nanosecond positive float rounds to 0 ns: returns at once
      if ($Delay->nanoseconds === 0) {
         return $this;
      }

      // ? No Fiber created by defer() to park
      $Current = Fiber::getCurrent();
      if ($Current === null || $this->Fiber !== $Current) {
         if (
            $Current !== null
            && $this->Cancellation?->cancelled === true
            && ++$this->refusals > self::REFUSALS
         ) {
            throw new Eviction;
         }

         return $this;
      }
      // ! Released before parking, as wait() does: kept across the suspension
      //   the parked stack would reference its own Fiber
      unset($Current);

      if ($this->evict === false) {
         Fiber::suspend($Delay);

         return $this;
      }

      $until = $Delay->offset((int) hrtime(true));

      // @@ Once. The end of the request wakes the work too: not told then (see
      //    `Evictions::tell()`), it sleeps the rest
      while (
         $this->park($Delay)
         && $this->Cancellation?->cancelled === true
         && ($left = $until - (int) hrtime(true)) > 0
      ) {
         $Delay = new Delay($left / 1_000_000_000);
      }

      // :
      return $this;
   }

   /**
    * Definitively terminates the HTTP Response.
    *
    * @param int|null $code The status code of the response.
    * @param string|null $context The context for additional information.
    *
    * @return Response Returns Response.
    */
   public function end (null|int $code = null, null|string $context = null): self
   {
      if ($this->committed || $this->opening || ($this->Exchange !== null && $this->Exchange->committed)) {
         throw new LogicException(
            'end() after open(): the response head was already committed; close the Writer instead.'
         );
      }
      // ?
      if ($this->sent === true) {
         return $this;
      }

      // @
      if ($code) {
         // @ Preset
         switch ($code) {
            case 416: // Range Not Satisfiable
               $this->code(416);
               // Clean prepared headers / header fields already set
               $this->Header->clean();
               $this->Body->raw = ' '; // Needs body non-empty
               break;
            default:
               $this->code( $code);
         }

         // @ Contextualize
         switch ($code) {
            case 416: // Range Not Satisfiable
               if ($context) {
                  $this->Header->set('Content-Range', 'bytes */' . $context);
               }
               break;
         }
      }

      $this->sent = true;

      return $this;
   }
}
