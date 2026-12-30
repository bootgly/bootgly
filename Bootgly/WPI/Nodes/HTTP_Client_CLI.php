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


use const BOOTGLY_ROOT_DIR;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const PHP_EOL;
use const PHP_INT_MAX;
use const SIGTERM;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PEEK;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function array_any;
use function array_search;
use function array_shift;
use function array_unshift;
use function basename;
use function count;
use function ctype_digit;
use function dechex;
use function fclose;
use function filter_var;
use function fread;
use function function_exists;
use function fwrite;
use function getmypid;
use function hrtime;
use function in_array;
use function is_finite;
use function is_resource;
use function is_string;
use function ltrim;
use function max;
use function microtime;
use function min;
use function mt_rand;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal_dispatch;
use function pcntl_waitpid;
use function posix_kill;
use function register_shutdown_function;
use function spl_object_id;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_recvfrom;
use function stream_socket_server;
use function stripos;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;
use function usleep;
use BackedEnum;
use Closure;
use Exception;
use Fiber;
use Generator;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use TypeError;
use UnexpectedValueException;
use WeakMap;

use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Client as CAPI;
use Bootgly\WPI\Event;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP\Client\RetryAfter;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Hop;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Encoder;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Waiting;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Stream;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Suite\Test as E2ETest;


class HTTP_Client_CLI extends TCP_Client_CLI implements HTTP
{
   // # Configs
   /** The Configs carrying the socket — host and port. */
   protected const string TRANSPORT = Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [Configs::class];

   // * Config
   // | Redirect
   /**
    * Maximum number of redirects to follow per request. `0` disables redirects: every 3xx is
    * returned as the final Response. Past the limit the request fails with code 0 and status
    * `'Too Many Redirects'` (never retried).
    */
   public int $maxRedirects = 10;
   /**
    * Follow a redirect that steps down from `https` to `http`.
    *
    * Refused by default: a 307/308 replays the original headers and body, so
    * the downgraded leg would carry them in the clear.
    */
   public bool $allowInsecureRedirect = false;
   /**
    * Destination policy for redirects.
    *
    * Called on every hop — the same origin included — with the target's host
    * (lowercased; an IPv6 literal without brackets, no trailing dot), port and
    * scheme (`true` = https), before anything is sent there. Anything but
    * `true`, or a throw, refuses the hop: the request fails with code 0 and
    * status `'Redirect Refused'` (never retried). `null` follows every http(s)
    * target; `pin()` installs a policy that keeps the client on its origin.
    * In batch and event-driven modes, a hop the policy allows but that needs
    * another connection is delivered as the final 3xx — those modes never
    * re-dial.
    *
    * It runs on the event loop: it must neither block nor call this client.
    *
    * @var null|Closure(string,int,bool):bool
    */
   public null|Closure $Redirection = null;
   /**
    * Outbound SSRF & per-hop redirect guard (`null` = disabled).
    *
    * When set, every request and redirect hop is screened pre-DNS (credentials,
    * scheme, canonical host / internal hostnames, port), resolved strictly once
    * through `$Resolution` (including IP literals, without mutating
    * `$resolveLiterals`), vetted post-DNS against `$scopes`, `$mixed` and
    * `$taint`, and passed to `Guard::$Veto` before TCP connect or pooled reuse.
    */
   public null|Guard $Guard = null;
   /**
    * Request headers a redirect carries to another origin — names compared
    * case-insensitively. Every other header the caller set (credentials, API
    * keys, a `Host`) stays with the origin that received it; a 307/308 that
    * replays the body also carries the fields describing it (`Content-Type`,
    * `Content-Length`, `Content-Encoding`, `Content-Language`).
    *
    * @var array<int,string>
    */
   public array $crossOriginHeaders = ['accept', 'accept-encoding', 'accept-language', 'user-agent'];
   /**
    * Longest request-target a redirect may produce, in bytes. A longer one —
    * a hostile `Location`, or relative references compounding hop after hop —
    * fails the request with code 0 and status `'Redirect Refused'`.
    */
   public const int TARGET_LIMIT = 8192;
   /**
    * Fields describing a replayed (307/308) body — they follow it to another origin.
    *
    * @var array<int,string>
    */
   private const array REPRESENTATION = ['content-encoding', 'content-language', 'content-length', 'content-type'];
   /**
    * TLS options scoped to the origin they were configured for — dropped on a
    * hop to another origin: its client identity is never presented elsewhere
    * and a loosened verification falls back to PHP's secure defaults.
    *
    * @var array<int,string>
    */
   private const array ORIGIN_OPTIONS = [
      'allow_self_signed',
      'local_cert',
      'local_pk',
      'passphrase',
      'SNI_server_name',
      'verify_peer',
      'verify_peer_name',
   ];
   /** The h2 offer added to the TLS options (ALPN) — event-driven mode, which speaks HTTP/1.1 only, makes none. */
   private const string OFFER = 'h2,http/1.1';
   /** HTTP/1.1 inbound streaming backpressure high watermark (pauses EVENT_READ). */
   private const int STREAM_HIGH_WATER = 65_536;
   /** HTTP/1.1 inbound streaming backpressure low watermark (resumes EVENT_READ). */
   private const int STREAM_LOW_WATER = 32_768;
   /** HTTP/1.1 outbound `$Source` transport buffer watermark. */
   private const int H1_WRITE_WATERMARK = 65_536;
   /** HTTP/2 outbound upload pump transport backlog cap (HCLI-26). */
   private const int H2_WRITE_WATERMARK = 262_144;
   // | Timeout
   /** Connection timeout in seconds (0 = no timeout). */
   public int|float $connectTimeout = 30;
   /** Response timeout in seconds (0 = no timeout). */
   public int|float $timeout = 30;
   /** Idle peer timeout in seconds while awaiting progress (0 = disabled). */
   public int|float $idleTimeout = 0 {
      set (int|float $value) {
         if (is_finite((float) $value) === false || $value < 0) {
            throw new InvalidArgumentException('Invalid $idleTimeout: expected a non-negative finite number of seconds.');
         }

         $this->idleTimeout = $value;
      }
   }
   /**
    * Maximum response bytes (headers + undelivered body) per request — 16 MiB by default, on
    * HTTP/1.1 and HTTP/2 alike. `0` removes the limit (an explicit opt-out). Past it the request
    * fails with code 0 and status `'Response Too Large'` (never retried). On buffered calls a
    * declared `Content-Length` past it fails at the head on both protocols; with a `$Sink`,
    * delivered chunks free their undelivered charge so streams may exceed the cap. The response
    * head has its own fixed cap (`Decoder_::MAX_HEADER_BYTES`), whatever this allows.
    */
   public int $maxResponseBytes = 16_777_216;
   /**
    * Optional cumulative wire-byte cap (headers + raw body bytes) per request leg,
    * enforced even when streaming to a `$Sink` (`0` = disabled, default, allowing
    * multi-GiB `$Sink` downloads bounded only by `$maxResponseBytes` undelivered).
    * Past it the request fails with code 0 and status `'Response Too Large'`.
    */
   public int $maxWireBytes = 0;
   /**
    * Maximum bytes of answers an HTTP/2 server may make one connection owe it — SETTINGS and PING
    * acknowledgements, WINDOW_UPDATE replenishes — counted since the connection last drained its
    * output (a single read's answers included), so a server that does not read them cannot grow
    * the client. Uploads, request heads and bodies never count. Past it the connection is closed
    * and every request on it fails with code 0 and status `'Control Flood'` (never retried).
    * `0` removes the limit; budgets far below the default can trip on a bursty server that does
    * read. HTTP/1.1 is not affected (it owes the server no answers).
    */
   public int $maxControlBytes = 1_048_576;
   /**
    * Maximum interim (1xx) responses accepted before the final one, per HTTP/1.1 or HTTP/2
    * response leg (a redirect leg and a retry count from zero). Past this limit the request
    * fails with code 0 and status `'Invalid Response'` (never retried), and interim heads are
    * charged to `maxResponseBytes`.
    */
   public const int INTERIM_LIMIT = 64;
   // | Retry
   /** Maximum number of retries on connection/timeout failure (0 = disabled). */
   public int $maxRetries = 0;
   /** Base backoff delay in seconds — doubles on each retry attempt. */
   public int|float $retryDelay = 1.0;
   /** Backoff delay cap in seconds. */
   public int|float $retryMaxDelay = 30.0;
   /** Wall-clock retry campaign budget per request in seconds (0 = unbounded). */
   public int|float $retryTimeout = 60.0;
   /** Proportional jitter fraction applied to each backoff delay. */
   public float $retryJitter = 0.25;
   /**
    * Opt-in HTTP-level retry status codes (e.g. [429, 503]), honoring Retry-After.
    *
    * @var array<int,int>
    */
   public array $retryOn = [];
   /** Retry-After header clamp in seconds. */
   public const int MAX_RETRY_AFTER = 300;
   /**
    * Methods that may reach the origin twice with the effect of once (RFC 9110 §9.2.2): a
    * request the origin may have processed goes out again only with one of these.
    *
    * @var array<int,string>
    */
   private const array IDEMPOTENT = ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PUT', 'TRACE'];
   // | HTTP/2
   /**
    * null (default): offer h2 via TLS-ALPN when `secure` is set; cleartext stays HTTP/1.1.
    * true: also speak h2c prior-knowledge on cleartext connections (explicit opt-in).
    * false: never negotiate HTTP/2.
    * Synchronous and batch modes: an event-driven client speaks HTTP/1.1 only and never offers h2.
    */
   public null|bool $enableHTTP2 = null;
   /**
    * Opt in to aborting an active HTTP/2 request-body upload (`RST_STREAM(NO_ERROR)`)
    * immediately when the server closes the response stream (`END_STREAM`), even on
    * `2xx` responses (e.g. gRPC `:status: 200` Trailers-Only errors on client/bidi streams).
    * Default `false` preserves RFC 9113 §8.1 behavior of completing `2xx` uploads first.
    */
   public bool $abortEarly = false;
   /**
    * Require HTTP/2 on every connection (never silently downgrade to HTTP/1.1).
    *
    * On TLS (`secure !== null`), offers strictly `alpn_protocols: 'h2'` and fails
    * with code 0 `'HTTP/2 Required'` when ALPN does not negotiate `'h2'`.
    * On cleartext, requires `enableHTTP2 === true` (`h2c` prior knowledge);
    * otherwise fails deterministically with code 0 `'HTTP/2 Required'`.
    */
   public bool $requireHTTP2 = false;

   // * Data
   // # Protocol
   public Encoder $Encoder;
   // # Hooks
   protected null|Closure $onResponse = null;
   protected null|Closure $httpOnConnect = null;
   protected null|Closure $httpOnRead = null;
   protected null|Closure $httpOnWrite = null;

   // * Metadata
   protected bool $eventDriven = false;
   /**
    * Monotonic timestamp (nanoseconds from `hrtime(true)`) when the latest
    * sync/batch request opened its post-connect response window, or `0`.
    */
   public private(set) int $dispatchedAt = 0;
   public int $bytesReceived = 0;
   // # Pool
   /** Per-origin connection pool (sync/batch modes). */
   public protected(set) Pool $Pool;
   /** @var array<int,Request> Requests queued beyond the pool capacity (batch overflow) */
   protected array $Queue = [];
   /** Internal boolean state bitmask (`FLAG_*`) — packs 6 internal flags in one backed slot. */
   private int $flags = 0;
   private const int FLAG_STARVED = 1;
   private const int FLAG_WARMED = 2;
   private const int FLAG_FRESH = 4;
   private const int FLAG_WOKEN = 8;
   private const int FLAG_LOOPING = 16;
   private const int FLAG_STEPPING = 32;
   // # Tests
   /**
    * How many cases in a row may fail before the harness of the tests stops: a
    * client that lost its answers waits its whole timeout in every one of them.
    */
   private const int FAILURES = 3;
   /** The mock server that `test()` forked last, `0` when none runs. */
   private static int $mock = 0;
   // # Retry
   /** Re-dispatches in progress: requests changing connection, in none of the pending maps. */
   protected int $placing = 0;
   /** @var array<int,array{Request:Request,timer:int}> Armed backoff campaigns, keyed by Request object id. */
   protected array $Retries = [];
   // # HTTP/2 multiplexing
   /** @var array<int,Session> h2 Sessions keyed by socket ID */
   public protected(set) array $Sessions = [];
   /** @var array<int,array<int,Request>> Pending h2 requests keyed by socket ID → stream ID */
   protected array $pendingStreams = [];
   // # Request pipeline
   /** @var array<int,Request> Pending requests keyed by socket ID */
   protected array $pendingRequests = [];
   /** Whether wire() callbacks are configured on the event loop */
   protected bool $wired = false;
   /** Whether requests are being batched (deferred drain) */
   protected bool $batching = false;
   /**
    * The request prepared by `request()` (event-driven): every connection opened sends it, and an
    * answer whose connection stays open uses it up.
    */
   protected null|Request $nextRequest = null;
   /** Cached Request template for event-driven reuse (avoids allocation per cycle) */
   protected null|Request $cachedRequest = null;
   /**
    * The origin the application configured, while a redirect hop holds the client at its target
    * (`null`: the client is at the origin configured).
    */
   private null|Configs $Home = null;
   /**
    * Canonical event-driven wire memo, isolated from the Request's public
    * diagnostic mirrors so application callbacks cannot replace trusted bytes.
    *
    * @var WeakMap<Request,array{
    *    wire:string,
    *    host:null|string,
    *    port:null|int,
    *    method:string,
    *    URI:string,
    *    protocol:string,
    *    headers:array<string,string|array<int,string>>,
    *    body:string
    * }>
    */
   #[Secret]
   private WeakMap $Encodings;
   // # Streaming & per-call cancellation
   /** @var WeakMap<Response,Request> Maps each Response returned by `request()` to its owning Request for O(1) `cancel()`. */
   private WeakMap $Requests;
   /** @var array<int,Request> Active streaming requests (`$Request->Stream !== null`), keyed by Request object id. */
   private array $Streams = [];
   /**
    * Pending one-shot request streaming handlers (`key: null`), consumed on the next keyless `request()`.
    *
    * @var array{receive?:Closure(string,Response):mixed,send?:Closure}
    */
   #[Secret]
   private array $nextStream = [];
   /**
    * Named reusable request streaming handlers keyed by `$key`.
    *
    * @var array<string,array{receive?:Closure(string,Response):mixed,send?:Closure}>
    */
   #[Secret]
   private array $streamHandlers = [];
   /** Number of active requests with an `$idleTimeout` (including buffered calls without streaming handlers). */
   private int $idleTracked = 0;
   /** Re-entrancy guard depth while a streaming `Receive` or `Send` callback is executing on the caller stack/Fiber. */
   private int $streaming = 0;
   /** Epoch incremented by `dispose()` so an evicted Fiber's later unwind never underflows `$streaming`. */
   private int $streamingEpoch = 0;
   // # Parked drain (adopted reactor)
   /** @var null|resource Episode notifier read end — the parked Fiber waits on it. */
   private $Notify = null;
   /** @var null|resource Episode notifier write end — wake() signals it. */
   private $Notified = null;
   /** Whether a drain episode is parked on this client. */
   public bool $parked {
      get => $this->Notify !== null;
   }
   /** First exception thrown by `$Resolution` during a reactor-loop `dial()`, rethrown after the loop exits cleanly. */
   private null|Throwable $DialException = null;

   public function __construct (int $mode = self::MODE_DEFAULT)
   {
      // * Config
      // ...

      // * Data
      // ...

      // * Metadata
      $this->eventDriven = false;
      $this->bytesReceived = 0;
      // # Pool
      $this->Pool = new Pool;
      // # Request encoding
      $this->Encodings = new WeakMap;
      // # Per-call cancel lookup
      $this->Requests = new WeakMap;

      // \
      parent::__construct($mode);

      // @ Resolve names on the reactor (a parked lookup on a worker), never inside the socket call
      $this->Resolution = new DNS_Client_CLI()->resolve(...);

      // @ Configure Logger
      $this->Logger = new Logger(channel: 'HTTP.Client.CLI');

      // . Request/Encoder
      $this->Encoder = new Encoder_;
   }

   /**
    * Configure the HTTP Client.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: 8080))`.
    *
    * Another host, port or TLS options are another origin, and a request belongs to the one it
    * was made for: it never goes, credentials included, to another.
    *
    * - Synchronous and batch modes: every request not answered yet ends with code 0, the one
    *   whose connection is still opening included, when that dial ends. `drain()` first to keep
    *   them. A call made by a timer or a signal handler while a `request()` waits stays in
    *   force after that request returns. The pool is built again whatever changed: configuring
    *   the same origin closes its connections too, and the request waiting on one fails, unless
    *   it may go out again: an idempotent method, sent on a reused connection, with no byte of
    *   the answer received.
    * - Event-driven mode: a request already sent is still answered, by the origin that got it,
    *   and its redirect is delivered, not followed. One prepared by `request()` before is
    *   dropped: call `configure()` first. The next request of a response callback is sent on a
    *   new connection, dialed right after the callback, and the previous one is closed; a dial
    *   that fails calls back with code 0 `'Connection Failed'`, and what that callback asks for
    *   waits for `connect()`.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @return self The HTTP Client instance, for chaining.
    */
   public function configure (Configuring ...$Configs): self
   {
      parent::configure(...$Configs);

      // :
      return $this;
   }
   /**
    * Apply one Configs to this client.
    *
    * @throws InvalidArgumentException On a Configs this node does not accept.
    */
   protected function adopt (Configuring $Config): void
   {
      // ? Anything else belongs to the transport — which also rejects it
      if ($Config instanceof Configs === false) {
         parent::adopt($Config);

         return;
      }

      $this->turn(function () use ($Config): array {
         // # HTTP/2
         if ($Config->enableHTTP2 !== null) {
            $this->enableHTTP2 = $Config->enableHTTP2;
         }

         // ! Where a redirect hop left the client is not an origin of its own: configured there,
         //   it leaves its own origin all the same
         $hopped = $this->Home !== null;
         if ($hopped) {
            $this->Home = null;
            $this->redirected = false;
            $this->origin++;
         }

         return $this->aim($Config, $hopped);
      });
   }
   /**
    * Point the client at an origin — the one configured, or the target of a redirect hop — and
    * end what belongs to the previous one.
    *
    * @param Configs $Config The Configs carrying the origin.
    * @param bool $moved Whether the client leaves its origin even for the same host, port and TLS options.
    *
    * @return array<int,Connection> The pooled connections of the previous origin, for `turn()` to close.
    */
   private function aim (Configs $Config, bool $moved = false): array
   {
      // ! The resolution below rewrites `$secure` before the transport is ever handed it
      $secure = $Config->secure;
      $pool = $Config->pool;

      // @ Auto-set peer_name for hostname verification if secure transport is enabled
      if ($secure !== null && !isset($secure['peer_name'])) {
         $secure['peer_name'] = str_starts_with($Config->host, '[')
            && str_ends_with($Config->host, ']')
            && filter_var(substr($Config->host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? substr($Config->host, 1, -1)
            : $Config->host;
      }
      // @ Offer h2 via TLS-ALPN unless HTTP/2 is disabled
      if ($secure !== null && $this->enableHTTP2 !== false && $this->eventDriven === false) {
         if ($this->requireHTTP2) {
            $secure['alpn_protocols'] = 'h2';
         }
         else {
            $secure['alpn_protocols'] ??= self::OFFER;
         }
      }

      // @ With the resolved context (peer name, ALPN offer)
      $moved = $this->point($Config, $secure) || $moved;

      // ? Another origin, or other TLS options: what is not answered yet was made for the
      //   previous one, credentials included, and ends here
      if ($moved && $this->eventDriven) {
         // ! What is in flight is answered on its own connection; the templates are not sent
         $this->nextRequest = null;
         $this->cachedRequest = null;
      }
      else if ($moved) {
         $this->scrap();
      }

      // ---
      // ! The pool is per-origin by construction: reconfiguring retires every
      //   pooled connection from the previous origin.
      $Retired = $this->Pool->busy + $this->Pool->idle;

      // ? Keep the previous pool bounds when none are given (redirect reconfigure)
      $pool ??= ['min' => $this->Pool->min, 'max' => $this->Pool->max];

      // ! Replaced before the connections close: the disconnect hook sends an unsent
      //   request of the same origin again, and its new connection belongs to this pool
      $this->Pool = new Pool($pool);
      $this->flags &= ~self::FLAG_WARMED;

      // :
      return $Retired;
   }
   /**
    * Point the client at another origin in one step, out of the reach of signal handlers: one that
    * calls `configure()`, `abort()` or `request()` runs right before the step or right after it.
    *
    * @param Closure():array<int,Connection> $Step It returns the connections it retires, closed last.
    */
   private function turn (Closure $Step): void
   {
      // ! Without the extension there is no handler to hold
      $held = function_exists('pcntl_async_signals') && pcntl_async_signals(false);
      try {
         $Retired = $Step();
      }
      finally {
         if ($held) {
            pcntl_async_signals(true);
         }
      }

      try {
         // @ The signals that came meanwhile
         if ($held) {
            pcntl_signal_dispatch();
         }
      }
      finally {
         // ! Outside the step: a close may dial again for an unsent request of the same origin
         foreach ($Retired as $Connection) {
            $Connection->close();
         }
      }
   }
   /**
    * Take the client back to the origin the application configured, when a redirect hop holds it
    * elsewhere.
    */
   private function restore (): void
   {
      // ?
      if ($this->Home === null) {
         return;
      }

      $this->turn(function (): array {
         $Home = $this->Home;
         // ? A signal handler configured an origin, or took the client back, right before
         if ($Home === null) {
            return [];
         }
         $this->Home = null;
         $this->redirected = false;

         return $this->aim($Home);
      });
   }

   /**
    * Pin redirects to the origin this client is configured for now.
    *
    * Installs a `Redirection` policy that follows a hop only when it keeps the
    * exact scheme, host and port — the policy the embedded HTTP response
    * resource applies by default. The pin does not move when the client is
    * reconfigured later: call `pin()` again. `$Redirection = null` removes it.
    *
    * @return static
    * @throws LogicException When the client has no origin configured yet.
    */
   public function pin (): static
   {
      // ? An unconfigured client has no origin to pin — never the loopback default
      if ($this->host === null || $this->port === null) {
         throw new LogicException('pin() needs a configured origin — call configure() first.');
      }

      // ! Captured now: every hop re-targets this client, the pin must not follow it
      $Origin = $this->anchor('');
      $pinned = $Origin === null
         ? null
         : [$Origin->hostname, $Origin->port, $this->secure !== null];

      // ? An origin that is not a valid URI host pins nothing: every hop is refused
      $this->Redirection = static fn (string $host, int $port, bool $secure): bool =>
         [$host, $port, $secure] === $pinned;

      // :
      return $this;
   }

   /**
    * Register an event handler for the HTTP Client.
    *
    * Accepts two event families:
    * - `HTTP_Client_CLI\Request\Events` (`Receive` / `Send`) for per-request
    *   streaming over HTTP/1.1 and HTTP/2 (works in sync, `batch()`, and
    *   adopted-reactor / `Response\Resources\HTTP` modes). Passing `$key = null`
    *   registers a one-shot handler consumed by the next keyless `request()`;
    *   passing a non-empty `$key` registers a reusable named handler bound via
    *   `request(..., key: $key)` and removable via `forget()`.
    * - `HTTP_Client_CLI\Events` (`WorkerStarted`, `ClientConnect`, `DataRead`,
    *   `DataWrite`, `ResponseReceive`, `ClientDisconnect`) for legacy
    *   event-driven HTTP/1.1 mode (`$key` must be `null`).
    *
    * @param Event&BackedEnum $Event The event to listen to.
    * @param Closure $Callback The event callback.
    * @param null|string $key Optional stream handler key (`Request\Events` only; `null` = one-shot).
    *
    * @return self
    * @throws InvalidArgumentException On an unsupported event, duplicate client event, or invalid key.
    * @throws LogicException When called re-entrantly from inside a streaming callback, or when mixing event-driven mode with request streaming, batching, `$idleTimeout`, or adopted reactors.
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback,
      null|string $key = null
   ): self
   {
      if ($this->streaming > 0) {
         throw new LogicException(
            'Cannot re-enter HTTP_Client_CLI::on() from inside a streaming Receive or Send callback; use a separate client or resource.'
         );
      }

      // ?: Per-request streaming events (`Receive` / `Send`)
      if ($Event instanceof RequestEvents) {
         if ($this->eventDriven) {
            throw new LogicException('Request streaming events are not supported in event-driven mode.');
         }
         if ($key === '') {
            throw new InvalidArgumentException('Request streaming key cannot be an empty string; pass null for a one-shot handler.');
         }

         if ($key === null) {
            if ($Event === RequestEvents::Receive) {
               /** @var Closure(string,Response):mixed $Callback */
               $this->nextStream['receive'] = $Callback;
            }
            else {
               $this->nextStream['send'] = $Callback;
            }
         }
         else {
            if ($Event === RequestEvents::Receive) {
               /** @var Closure(string,Response):mixed $Callback */
               $this->streamHandlers[$key]['receive'] = $Callback;
            }
            else {
               $this->streamHandlers[$key]['send'] = $Callback;
            }
         }

         return $this;
      }

      if ($Event instanceof Events === false) {
         throw new InvalidArgumentException('Invalid HTTP Client event.');
      }

      if ($key !== null) {
         throw new InvalidArgumentException("Client event '{$Event->value}' does not accept a key.");
      }

      if (
         $this->nextStream !== []
         || $this->streamHandlers !== []
         || $this->Streams !== []
         || $this->batching
         || $this->idleTimeout > 0
      ) {
         throw new LogicException('Cannot enter event-driven mode while request streaming, batching, or idleTimeout is active.');
      }

      // ? The two ownership models are exclusive: event-driven owns its loop
      if ($this->owned === false) {
         throw new LogicException('An adopted-reactor client cannot enter event-driven mode.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }
      $this->Events[$Event->value] = true;

      // @ Mark as event-driven mode
      $this->eventDriven = true;
      // ? Configured before: this mode speaks HTTP/1.1 only, so the h2 offer is taken back
      if (($this->secure['alpn_protocols'] ?? null) === self::OFFER) {
         unset($this->secure['alpn_protocols']);
      }

      match ($Event) {
         Events::WorkerStarted => $this->onWorkerStarted = $Callback,
         Events::ClientConnect => $this->httpOnConnect = $Callback,
         Events::ClientDisconnect => $this->onClientDisconnect = $Callback,
         Events::DataRead => $this->httpOnRead = $Callback,
         Events::DataWrite => $this->httpOnWrite = $Callback,
         Events::ResponseReceive => $this->onResponse = $Callback,
      };

      return $this;
   }

   /**
    * Remove registered per-request streaming event handler(s).
    *
    * - `forget(Request\Events::Receive, key: 'sse')` removes only `Receive` for `'sse'`.
    * - `forget(key: 'sse')` removes all handlers under `'sse'`.
    * - `forget(Request\Events::Receive)` removes the pending one-shot `Receive` handler.
    * - `forget()` clears all pending one-shot handlers.
    *
    * @param null|(Event&BackedEnum) $Event Specific `Request\Events` case, or `null` for all events of the key.
    * @param null|string $key Named handler key, or `null` for pending one-shot handlers.
    *
    * @return self
    * @throws InvalidArgumentException On an unsupported event or empty string key.
    * @throws LogicException When called re-entrantly from inside a streaming callback.
    */
   public function forget (
      null|(Event & BackedEnum) $Event = null,
      null|string $key = null
   ): self
   {
      if ($this->streaming > 0) {
         throw new LogicException(
            'Cannot re-enter HTTP_Client_CLI::forget() from inside a streaming Receive or Send callback; use a separate client or resource.'
         );
      }

      if ($Event !== null && $Event instanceof RequestEvents === false) {
         throw new InvalidArgumentException('Only HTTP_Client_CLI\\Request\\Events handlers can be forgotten.');
      }
      if ($key === '') {
         throw new InvalidArgumentException('Request streaming key cannot be an empty string; pass null for one-shot handlers.');
      }

      if ($key === null) {
         if ($Event === null) {
            $this->nextStream = [];
         }
         else {
            unset($this->nextStream[$Event->value]);
         }
      }
      else if ($Event === null) {
         unset($this->streamHandlers[$key]);
      }
      else {
         unset($this->streamHandlers[$key][$Event->value]);
         if (isset($this->streamHandlers[$key]) && $this->streamHandlers[$key] === []) {
            unset($this->streamHandlers[$key]);
         }
      }

      return $this;
   }

   /**
    * Wire unified connect/read/write callbacks on the event loop.
    * Idempotent — only wires once until reset by drain().
    *
    * @return void
    */
   private function wire (): void
   {
      if ($this->wired) {
         return;
      }
      $this->wired = true;

      $HTTP_Client_CLI = $this;

      // @ On client connection: encode and queue the request for writing
      $this->onClientConnect = function ($Socket, $Connection) use ($HTTP_Client_CLI) {
         /** @var null|Request $Carried The request of this dial, if any */
         $Carried = $Connection->Cargo;
         $Connection->Cargo = null;
         // ! While nobody else holds the connection: closed by a signal handler, its socket tells
         //   nothing any more
         $meta = $Connection->encrypted ? stream_get_meta_data($Socket) : [];

         // @ Call user's connect hook if set
         $guardChanged = false;
         $requestChanged = false;
         if ($HTTP_Client_CLI->httpOnConnect !== null) {
            $BeforeGuard = $HTTP_Client_CLI->Guard;
            $Prepared = $HTTP_Client_CLI->nextRequest;
            $fresh = ($HTTP_Client_CLI->flags & self::FLAG_FRESH) !== 0;
            ($HTTP_Client_CLI->httpOnConnect)($Socket, $Connection);

            // ? What the hook prepares is for this connection, which has a request already: it
            //   goes nowhere, and the one prepared before stays
            if (
               $Carried !== null
               && $HTTP_Client_CLI->nextRequest !== $Prepared
               && $Connection->origin === $HTTP_Client_CLI->origin
            ) {
               $HTTP_Client_CLI->nextRequest = $Prepared;
               if ($fresh) {
                  $HTTP_Client_CLI->flags |= self::FLAG_FRESH;
               }
               else {
                  $HTTP_Client_CLI->flags &= ~self::FLAG_FRESH;
               }
            }
            $guardChanged = $HTTP_Client_CLI->Guard !== $BeforeGuard;
            $requestChanged = $HTTP_Client_CLI->nextRequest !== $Prepared;
         }

         // ! In the registry from the end of that hook on, which does not see it there: an abort()
         //   before the check below left its number, and one after it finds the connection
         if ($Connection->status === Connection::STATUS_ESTABLISHED) {
            $Connections = $HTTP_Client_CLI->Connections;
            $Connections->Connections[$Connection->id] = $Connection;
         }

         // ! With no request of its own (event-driven), the one prepared: read before the check
         //   below, so one prepared for another origin never passes it
         $Template = $Carried ?? $HTTP_Client_CLI->nextRequest;

         // ? Another origin was configured, by the hook or a signal handler, or the hook closed
         //   the connection, or the carried call was cancelled/completed while dialing
         if (
            $Connection->origin !== $HTTP_Client_CLI->origin
            || $Connection->status !== Connection::STATUS_ESTABLISHED
            || ($Carried !== null && ($Carried->origin !== $Connection->origin || $Carried->cancelled || $Carried->completed))
         ) {
            $Connection->close();
            return;
         }

         // # HTTP/2 negotiation (sync/batch modes)
         if ($HTTP_Client_CLI->eventDriven === false) {
            $h2 = false;
            if ($Connection->encrypted) {
               // @ TLS: honor the ALPN-negotiated protocol
               $h2 = ($meta['crypto']['alpn_protocol'] ?? '') === 'h2';
            }
            else if ($HTTP_Client_CLI->enableHTTP2 === true) {
               // @ Cleartext: h2c prior knowledge (explicit opt-in)
               $h2 = true;
            }

            if ($h2 === false && $HTTP_Client_CLI->requireHTTP2) {
               if ($Template !== null) {
                  $Template->Response->code = 0;
                  $Template->Response->status = 'HTTP/2 Required';
                  $Template->completed = true;
                  $HTTP_Client_CLI->unwatch($Template);
                  $Template->connectionState = 'idle';
                  $HTTP_Client_CLI->detach($Template);
                  if ($Template->Stream !== null) {
                     $Template->Stream->chunks = [];
                     $Template->Stream->undelivered = 0;
                     $Template->Stream->pendingTrailers = [];
                     $Template->Stream->eofPending = false;
                     $Template->Stream->sourceEnded = true;
                     $Template->Stream->socketId = 0;
                     $Template->Stream->streamId = 0;
                  }
               }
               $Connection->close();
               $HTTP_Client_CLI->promote();
               $HTTP_Client_CLI->limit();
               if (($HTTP_Client_CLI->flags & self::FLAG_STEPPING) !== 0) {
                  $HTTP_Client_CLI->signal();
               }
               $HTTP_Client_CLI->halt();

               return;
            }

            if ($h2) {
               $socketId = (int) $Socket;

               // ! One Session per h2 connection — the constructor queues the
               //   client preface + SETTINGS into its outbox
               $Session = new Session;
               $Session->limit = $HTTP_Client_CLI->maxResponseBytes;
               $Session->wireLimit = $HTTP_Client_CLI->maxWireBytes;
               $Session->interimLimit = self::INTERIM_LIMIT;
               $Session->outputLimit = self::H2_WRITE_WATERMARK;
               $Session->quota = $HTTP_Client_CLI->maxControlBytes;
               $Session->confirmWrite = true;
               $HTTP_Client_CLI->Sessions[$socketId] = $Session;

               $HTTP_Client_CLI->Pool->attach(
                  $Connection,
                  capacity: $Session->capacity,
                  busy: $Template !== null
               );

               if ($Template !== null) {
                  // ? A fresh Session refusing the stream is a permanent
                  //   per-request failure (header list beyond the peer cap)
                  if ($HTTP_Client_CLI->submit($Session, $Connection, $Template) === 0) {
                     $Template->Response->code = 0;
                     $Template->Response->status = 'Request Header Fields Too Large';
                     $Template->completed = true;
                     $HTTP_Client_CLI->unwatch($Template);
                     $Template->connectionState = 'idle';
                     $HTTP_Client_CLI->detach($Template);

                     $HTTP_Client_CLI->Pool->release($Connection);
                     if (($HTTP_Client_CLI->flags & self::FLAG_STEPPING) !== 0) {
                        $HTTP_Client_CLI->signal();
                     }
                  }
               }

               // @ Ship preface + SETTINGS (+ HEADERS/DATA) and arm reads immediately
               $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_READ, $Connection);
               $HTTP_Client_CLI->flush($Session, $Connection);

               if ($Template !== null && $Template->Stream?->Source !== null && $Template->completed === false) {
                  $HTTP_Client_CLI->signal();
               }

               return;
            }
         }

         // @ Register the fresh h1 connection in the per-origin pool (sync/batch)
         if ($HTTP_Client_CLI->eventDriven === false) {
            $HTTP_Client_CLI->Pool->attach($Connection, capacity: 1, busy: $Template !== null);
         }

         // ? Warm-up dial — the connection parks idle in the pool
         if ($Template === null) {
            return;
         }

         // ? Event-driven connect hook installed/changed `$Guard` (including on `move()`
         //   reconnections where `$Carried !== null`) or prepared a new `$nextRequest`
         //   after `admit()` already ran — enforce Guard before sending
         $Guard = $HTTP_Client_CLI->Guard;
         if (
            $HTTP_Client_CLI->eventDriven
            && $Guard !== null
            && ($guardChanged || ($Carried === null && $requestChanged))
         ) {
            $guardHost = $HTTP_Client_CLI->host ?? '';
            $guardPort = (int) ($HTTP_Client_CLI->port ?? 0);
            $guardSecure = $HTTP_Client_CLI->secure !== null;
            $Refusal = $Guard->screen($guardHost, $guardPort, $guardSecure);
            if ($Refusal === null) {
               $peer = $Connection->address;
               [$Refusal, $vetted, $public] = $Guard->vet($peer !== '' ? [$peer] : [], false);
               if ($Refusal === null && $Guard->Veto !== null) {
                  $normHost = Guard::normalize($guardHost);
                  $Hop = new Hop(
                     host: $normHost,
                     port: $guardPort,
                     secure: $guardSecure,
                     URI: $Template->URI,
                     method: $Template->method,
                     code: 0,
                     hop: 0,
                     same: true,
                     originHost: $normHost,
                     originPort: $guardPort,
                     originSecure: $guardSecure,
                     addresses: $vetted,
                     public: $public
                  );
                  $approved = $Guard->approve($Hop);
                  if (
                     $Connection->origin !== $HTTP_Client_CLI->origin
                     || $Connection->status !== Connection::STATUS_ESTABLISHED // @phpstan-ignore notIdentical.alwaysFalse ($Veto callback may close $Connection)
                     || ($Carried === null && $HTTP_Client_CLI->nextRequest !== $Template)
                  ) {
                     $Connection->close();
                     return;
                  }
                  if ($approved === false || $HTTP_Client_CLI->Guard !== $Guard) {
                     $Refusal = Reasons::Redirect;
                  }
               }
            }
            if ($Refusal !== null) {
               $HTTP_Client_CLI->flags &= ~self::FLAG_FRESH;
               $Refused = $Carried === null ? $HTTP_Client_CLI->copy($Template) : $Template;
               $Refused->Response->code = 0;
               $Refused->Response->refusal = $Refusal;
               $Refused->Response->status = $Refusal->describe();
               $Refused->connectionState = 'idle';
               $Refused->completed = true;

               $now = (int) hrtime(true);
               try {
                  $HTTP_Client_CLI->deliver($Refused, $now);
                  if ($Carried !== null) {
                     $Follow = $HTTP_Client_CLI->take(false);
                     if ($Follow !== null) {
                        $HTTP_Client_CLI->move($Follow, $now);
                     }
                  }
               }
               finally {
                  $Connection->close();
                  $HTTP_Client_CLI->halt();
               }
               return;
            }
         }

         // @ Event-driven: nextRequest is a shared template — keep it for other
         //   connections. A per-socket copy tracks the decode state, and holds the
         //   headers and the body a 100 Continue or a followed 307/308 sends.
         // @ Sync/batch, or dialed for one (`move()`): one-to-one mapping.
         if ($Carried === null) {
            $HTTP_Client_CLI->flags &= ~self::FLAG_FRESH;

            $HTTP_Client_CLI->send($HTTP_Client_CLI->copy($Template), $Connection, $Template);
         }
         else {
            $HTTP_Client_CLI->send($Template, $Connection);
         }
      };

      // @ On read: decode response using per-request state
      $this->onDataRead = function ($Socket, $Connection) use ($HTTP_Client_CLI) {
         // # One monotonic arrival timestamp follows this chunk through decoding
         //   to the logical response callback. Parser work must not inflate wire
         //   latency or move an in-window final byte beyond the cutoff.
         $receivedNS = (int) hrtime(true);
         if ($HTTP_Client_CLI->httpOnRead !== null) {
            ($HTTP_Client_CLI->httpOnRead)($Socket, $Connection, $receivedNS);
         }

         $socketId = (int) $Socket;

         // # HTTP/2 (multiplexed Session)
         $Session = $HTTP_Client_CLI->Sessions[$socketId] ?? null;
         if ($Session !== null) {
            $HTTP_Client_CLI->receive($Session, $Connection, $socketId);
            return;
         }

         $Request = $HTTP_Client_CLI->pendingRequests[$socketId] ?? null;
         // ? Nothing was asked for since the last answer: these bytes answer no request
         if ($Request === null || $Request->connectionState === 'idle') {
            return;
         }
         // ? Complete final response already arrived while finishing the upload:
         //   never re-parse or overwrite it; unsolicited trailing bytes poison reuse
         if ($Request->connectionState === 'answered') {
            if ($Connection->input !== '') {
               $Request->Response->closeConnection = true;
            }
            return;
         }

         // @ Accumulate new bytes into per-request pending buffer
         $newBytes = $Connection->input;
         $newSize = strlen($newBytes);
         $Stream = $Request->Stream;
         $hasSink = $Stream !== null && $Stream->Sink !== null && $Stream->discarding === false;

         if ($newSize > 0) {
            $HTTP_Client_CLI->bytesReceived += $newSize;
            $Request->bytesReceived += $newSize;

            // ? Lost to a signal handler since it was found, and sent again on another connection.
            //   With bytes received, from here on, a request that is lost ends
            if (($HTTP_Client_CLI->pendingRequests[$socketId] ?? null) !== $Request) { // @phpstan-ignore nullCoalesce.offset (a signal handler runs between any two steps)
               return;
            }

            // @ Peer made progress: refresh the idle clock when armed
            if ($Stream !== null) {
               $HTTP_Client_CLI->arm($Request);
            }

            // ? Buffered responses enforce the raw wire cap directly; streamed `$Sink`
            //   responses bound head + currently undelivered bytes so delivered chunks
            //   free their charge and multi-GiB streams pass small caps (HCLI-27)
            if (
               ($hasSink === false && $HTTP_Client_CLI->maxResponseBytes > 0 && $Request->bytesReceived > $HTTP_Client_CLI->maxResponseBytes)
               || ($HTTP_Client_CLI->maxWireBytes > 0 && $Request->bytesReceived > $HTTP_Client_CLI->maxWireBytes)
            ) {
               $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
               return;
            }

            // @ Avoid string concat when buffer is empty (direct assignment)
            if ($Request->pendingBuffer === '') {
               $Request->pendingBuffer = $newBytes;
            }
            else {
               $Request->pendingBuffer .= $newBytes;
            }
         }
         else if ($Request->pendingBuffer === '') {
            return; // @ No new data and no pending buffer, nothing to process
         }

         $buffer = $Request->pendingBuffer;
         $size = strlen($buffer);

         parse_response:
         $parsed = $Request->Decoder->decode($buffer, $size, $Request->method);

         if ($parsed === null) {
            // @ Streaming `$Sink`: emit any decoded slice immediately (mid-chunk included)
            if ($hasSink) {
               if ($Request->Decoder instanceof Decoder_Chunked || $Request->Decoder instanceof Decoder_Waiting) {
                  $emitted = $Request->Decoder->pull();
                  if ($emitted !== '') {
                     $Stream->chunks[] = $emitted;
                     $Stream->undelivered += strlen($emitted);
                     if (
                        $HTTP_Client_CLI->maxResponseBytes > 0
                        && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
                     ) {
                        $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                        return;
                     }
                     if ($Stream->undelivered >= self::STREAM_HIGH_WATER && $Stream->paused === false) {
                        $Stream->paused = true;
                        $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
                        $HTTP_Client_CLI->arm($Request);
                     }
                     $HTTP_Client_CLI->signal();
                  }
               }
               else if (
                  $HTTP_Client_CLI->maxResponseBytes > 0
                  && $Request->headBytes + $size > $HTTP_Client_CLI->maxResponseBytes
               ) {
                  $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                  return;
               }
            }

            // ? A body decoder (chunked, waiting) owns every byte it was fed —
            //   clear the pending buffer so the next read cannot re-feed bytes
            //   already absorbed into it (HCLI-1). Decoder_ is stateless and
            //   re-parses its buffer (an incomplete head), so it keeps it.
            if ($Request->Decoder instanceof Decoder_ === false) {
               $Request->pendingBuffer = '';
            }

            return; // @ Incomplete headers or chunk data, wait for more
         }

         // @ Handle 1xx informational: slice consumed bytes, wait for final response
         if ($parsed['interim'] ?? false) {
            // ? Interims are bounded by count, not only by bytes: past the
            //   limit the origin is streaming heads, never a final response
            if (++$Request->interims > $HTTP_Client_CLI::INTERIM_LIMIT) {
               $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Invalid Response', $receivedNS);
               return;
            }

            $Request->headBytes += (int) $parsed['consumed'];
            if (
               ($HTTP_Client_CLI->maxResponseBytes > 0 && $Request->headBytes > $HTTP_Client_CLI->maxResponseBytes)
               || ($HTTP_Client_CLI->maxWireBytes > 0 && $Request->headBytes > $HTTP_Client_CLI->maxWireBytes)
            ) {
               $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
               return;
            }

            $Request->pendingBuffer = substr($buffer, (int) $parsed['consumed']);

            // @ 100 Continue: server accepted Expect, now send deferred body
            if ($parsed['code'] === 100
               && $Request->connectionState === 'waiting-100-continue'
            ) {
               $Request->connectionState = 'waiting';

               if ($Stream !== null && $Stream->Source !== null) {
                  $Stream->sourceWaiting = false;
                  $HTTP_Client_CLI->signal();
                  if ($Request->pendingBuffer !== '') {
                     $buffer = $Request->pendingBuffer;
                     $size = strlen($buffer);
                     goto parse_response;
                  }
                  return;
               }

               // ? Guard against entering EVENT_WRITE with nothing to write (HCLI-12):
               //   an empty output returns early from writing() without firing onDataWrite.
               //   Append (never overwrite) so a premature 100 cannot drop an unsent head.
               if ($Request->Body->raw !== '') {
                  $Connection->output .= $Request->Body->raw;
                  // ! Keep EVENT_READ armed alongside EVENT_WRITE so an early
                  //   final response (e.g. 413 after 100) is read immediately
                  $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_READ, $Connection);
                  $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE, $Connection);
                  if ($Request->pendingBuffer !== '') {
                     $buffer = $Request->pendingBuffer;
                     $size = strlen($buffer);
                     goto parse_response;
                  }
                  return;
               }
            }

            // @ Non-100 interim (e.g. 102 Processing): process pending buffer immediately
            //   — the pending buffer keeps mirroring it: a final head split
            //   across reads is still whole on the next read (HCLI-17)
            if ($Request->pendingBuffer !== '') {
               $buffer = $Request->pendingBuffer;
               $size = strlen($buffer);
               goto parse_response;
            }

            return;
         }

         // ? A decode failure — malformed framing, a head past its cap, a bad
         //   chunk — is never a completion: the request fails with the
         //   decoder's own status (an oversize body and malformed framing are
         //   different answers) and the poisoned connection is dropped
         //   (HCLI-3/HCLI-11/HCLI-19, M2)
         if (isSet($parsed['failed'])) {
            $HTTP_Client_CLI->reject($Request, $Connection, $socketId, (string) $parsed['status'], $receivedNS);
            return;
         }

         // @ Handle chunked / waiting body complete
         if (isSet($parsed['complete'])) {
            /** @var array<string,string|array<int,string>> $trailers */
            $trailers = isSet($parsed['trailers']) ? $parsed['trailers'] : [];

            if ($hasSink) {
               $emitted = ($Request->Decoder instanceof Decoder_Chunked || $Request->Decoder instanceof Decoder_Waiting)
                  ? $Request->Decoder->pull()
                  : '';
               if ($emitted !== '') {
                  $Stream->chunks[] = $emitted;
                  $Stream->undelivered += strlen($emitted);
               }
               if ($Request->Decoder instanceof Decoder_Chunked && $Request->Decoder->trailerBytes > 0) {
                  $Request->headBytes += $Request->Decoder->trailerBytes;
               }
               if (
                  $HTTP_Client_CLI->maxResponseBytes > 0
                  && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
               ) {
                  $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                  return;
               }
               if ($trailers !== []) {
                  if ($Stream->chunks !== [] || $Stream->inSink) {
                     $Stream->pendingTrailers = $trailers;
                  }
                  else {
                     $Request->Response->attach($trailers);
                  }
               }
               $Request->Response->Body->raw = '';
               $Request->Response->Body->length = (int) $parsed['bodyLength'];
               $Request->Response->Body->downloaded = (int) $parsed['bodyLength'];
            }
            else {
               if ($trailers !== []) {
                  $Request->Response->attach($trailers);
               }
               $Request->Response->Body->raw = ($Stream !== null && $Stream->discarding) ? '' : (string) $parsed['body'];
               $Request->Response->Body->length = (int) $parsed['bodyLength'];
               $Request->Response->Body->downloaded = (int) $parsed['bodyLength'];
               $Request->Response->Body->waiting = false;
            }

            // @ Restore any pipelined bytes after the body
            $Request->pendingBuffer = (string) $parsed['leftover'];

            // @ Restore default decoder
            $Request->Decoder = new Decoder_;
         }
         else {
            $consumed = (int) $parsed['consumed'];
            if ($consumed > 0) {
               $Request->headBytes += $parsed['chunked']
                  ? $consumed
                  : $consumed - (int) $parsed['bodyDownloaded'];
            }
            else {
               $headSeparator = strpos($buffer, "\r\n\r\n");
               $Request->headBytes += $headSeparator === false ? 0 : $headSeparator + 4;
            }

            // @ Populate Response DTO from parsed data
            $Response = $Request->Response;
            $Response->protocol = (string) $parsed['protocol'];
            $Response->code = (int) $parsed['code'];
            $Response->status = (string) $parsed['status'];
            $Response->address = $Connection->address;
            $Response->closeConnection = (bool) $parsed['closeConnection'];
            // ? Final response without 100-continue, 4xx/5xx error, or 3xx with a
            //   streamed `$Source` / wire close aborts any remaining upload and
            //   prevents connection reuse (RFC 9110 §10.1.1, RFC 9112 §9.5/§9.6)
            $waiting100 = $Request->connectionState === 'waiting-100-continue';
            $uploadPending = $Connection->output !== ''
               || $Connection->sending
               || ($Stream !== null && $Stream->Source !== null && $Stream->sourceEnded === false);
            if (
               $waiting100
               || (
                  $uploadPending
                  && (
                     $Response->code >= 400
                     || (
                        $Response->code >= 300
                        && ($Response->closeConnection || ($Stream !== null && $Stream->Source !== null))
                     )
                  )
               )
            ) {
               $Response->closeConnection = true;
               if ($Connection->output !== '' && $Connection->sending === false) {
                  $Connection->output = '';
               }
               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
               if ($Stream !== null && $Stream->Source !== null) {
                  $Stream->sourceEnded = true;
               }
            }
            if ($Response->trailers !== []) {
               $Response->attach([]);
            }

            $Response->Header->define((string) $parsed['headerRaw']);
            $Response->Header->build();
            $Response->Body->raw = ($Stream !== null && $Stream->Sink !== null) ? '' : (string) $parsed['bodyRaw'];
            $Response->Body->length = (int) $parsed['bodyLength'];
            $Response->Body->downloaded = (int) $parsed['bodyDownloaded'];
            $Response->Body->waiting = (bool) $parsed['bodyWaiting'];

            // ? Head alone past maxResponseBytes / maxWireBytes fails immediately (buffered & streamed)
            if (
               ($HTTP_Client_CLI->maxResponseBytes > 0 && $Request->headBytes > $HTTP_Client_CLI->maxResponseBytes)
               || ($HTTP_Client_CLI->maxWireBytes > 0 && $Request->headBytes > $HTTP_Client_CLI->maxWireBytes)
            ) {
               $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
               return;
            }

            // ? Streamed `$Sink` or active `$Source`: decide followed 3xx redirects and
            //   `retryOn` statuses at the head so discarding bodies never reach `$Sink`
            //   and remaining `$Source` chunks stop immediately
            if ($Stream !== null && ($Stream->Sink !== null || ($Stream->Source !== null && $Stream->sourceEnded === false))) {
               $willClose = $Response->closeConnection
                  || ($parsed['bodyWaiting'] && $parsed['chunked'] === false && $Response->Body->length === $Response->Body->downloaded);
               $Refusal = $HTTP_Client_CLI->screen($Request, $Connection, $willClose);
               if ($Connection->origin !== $HTTP_Client_CLI->origin || $Request->cancelled || $Request->completed) {
                  return;
               }
               if ($Refusal !== null) {
                  $HTTP_Client_CLI->reject($Request, $Connection, $socketId, $Refusal->describe(redirect: true), $receivedNS, $Refusal);
                  return;
               }
               $hasSink = $Stream->Sink !== null && $Stream->discarding === false;
               if ($Stream->discarding) {
                  $Response->Body->raw = '';
                  if (
                     $HTTP_Client_CLI->maxResponseBytes > 0
                     && $Request->bytesReceived > $HTTP_Client_CLI->maxResponseBytes
                  ) {
                     $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                     return;
                  }
               }
            }

            // ? A declared Content-Length past the cap fails now on buffered, discarding,
            //   or `$maxWireBytes`-capped calls, before its body is downloaded — unbounded
            //   streamed `$Sink` calls free bytes as they deliver
            if (
               $parsed['chunked'] === false
               && (
                  ($hasSink === false && $HTTP_Client_CLI->maxResponseBytes > 0 && $Request->headBytes + (int) $parsed['bodyLength'] > $HTTP_Client_CLI->maxResponseBytes)
                  || ($HTTP_Client_CLI->maxWireBytes > 0 && $Request->headBytes + (int) $parsed['bodyLength'] > $HTTP_Client_CLI->maxWireBytes)
               )
            ) {
               $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
               return;
            }

            // @ Handle chunked transfer-encoding switch
            if ($parsed['chunked']) {
               // @ Slice headers from pending buffer; remaining bytes = initial chunk data
               $chunkInit = substr($buffer, $consumed);
               // @ Hand off to chunked decoder; clear pending buffer (decoder owns the bytes now)
               $Request->pendingBuffer = '';
               if ($hasSink) {
                  $Response->Body->raw = '';
               }
               $Chunked = new Decoder_Chunked(
                  $HTTP_Client_CLI->maxResponseBytes,
                  streaming: $hasSink,
                  headBytes: $Request->headBytes,
                  wireLimit: $HTTP_Client_CLI->maxWireBytes
               );
               $Chunked->init();
               if ($chunkInit !== '') {
                  $Chunked->feed($chunkInit);
               }
               $Request->Decoder = $Chunked;

               // @ Try immediate decode: all chunk data may already be buffered
               $chunkedResult = $Chunked->decode('', 0, $Request->method);

               // ? A chunk declared past the cap — or an unparseable size line —
               //   in the same read as the headers fails here, before any body
               //   byte counts (HCLI-3/HCLI-19)
               if ($chunkedResult !== null && isSet($chunkedResult['failed'])) {
                  $HTTP_Client_CLI->reject($Request, $Connection, $socketId, (string) $chunkedResult['status'], $receivedNS);
                  return;
               }

               if ($hasSink) {
                  $emitted = $Chunked->pull();
                  if ($emitted !== '') {
                     $Stream->chunks[] = $emitted;
                     $Stream->undelivered += strlen($emitted);
                     if (
                        $HTTP_Client_CLI->maxResponseBytes > 0
                        && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
                     ) {
                        $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                        return;
                     }
                  }
               }

               if ($chunkedResult !== null) {
                  $trailers = $chunkedResult['trailers'];
                  if ($hasSink) {
                     if ($Chunked->trailerBytes > 0) {
                        $Request->headBytes += $Chunked->trailerBytes;
                        if (
                           $HTTP_Client_CLI->maxResponseBytes > 0
                           && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
                        ) {
                           $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                           return;
                        }
                     }
                     if ($trailers !== []) {
                        if ($Stream->chunks !== [] || $Stream->inSink) {
                           $Stream->pendingTrailers = $trailers;
                        }
                        else {
                           $Request->Response->attach($trailers);
                        }
                     }
                     $Request->Response->Body->raw = '';
                  }
                  else {
                     if ($trailers !== []) {
                        $Request->Response->attach($trailers);
                     }
                     $Request->Response->Body->raw = ($Stream !== null && $Stream->discarding) ? '' : (string) $chunkedResult['body'];
                     $Request->Response->Body->waiting = false;
                  }
                  $Request->Response->Body->length = (int) $chunkedResult['bodyLength'];
                  $Request->Response->Body->downloaded = (int) $chunkedResult['bodyLength'];
                  $Request->pendingBuffer = (string) $chunkedResult['leftover'];
                  $Request->Decoder = new Decoder_;
                  // @ Fall through to response completion
               }
               else {
                  if ($hasSink && $Stream->chunks !== []) {
                     if ($Stream->undelivered >= self::STREAM_HIGH_WATER && $Stream->paused === false) {
                        $Stream->paused = true;
                        $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
                        $HTTP_Client_CLI->arm($Request);
                     }
                     $HTTP_Client_CLI->signal();
                  }
                  // @ Still incomplete, wait for more data
                  return;
               }
            }
            else if ($parsed['bodyWaiting']) {
               // @ Body not yet complete: hand it off to the collector with the
               //   bytes already read — the head is never parsed again (H-HCLI-4).
               $initialBody = (string) $parsed['bodyRaw'];
               $Request->pendingBuffer = '';
               $Waiting = new Decoder_Waiting(
                  $Response->Body->length === $Response->Body->downloaded
                     ? null
                     : $Response->Body->length,
                  $initialBody,
                  streaming: $hasSink
               );
               $Request->Decoder = $Waiting;

               if ($hasSink) {
                  $Response->Body->raw = '';
                  $emitted = $Waiting->pull();
                  if ($emitted !== '') {
                     $Stream->chunks[] = $emitted;
                     $Stream->undelivered += strlen($emitted);
                     if (
                        $HTTP_Client_CLI->maxResponseBytes > 0
                        && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
                     ) {
                        $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                        return;
                     }
                     if ($Stream->undelivered >= self::STREAM_HIGH_WATER && $Stream->paused === false) {
                        $Stream->paused = true;
                        $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
                        $HTTP_Client_CLI->arm($Request);
                     }
                     $HTTP_Client_CLI->signal();
                  }
               }

               return;
            }
            else {
               // @ Complete body in first read
               if ($hasSink) {
                  $initialBody = (string) $parsed['bodyRaw'];
                  $Response->Body->raw = '';
                  if ($initialBody !== '') {
                     $Stream->chunks[] = $initialBody;
                     $Stream->undelivered += strlen($initialBody);
                     if (
                        $HTTP_Client_CLI->maxResponseBytes > 0
                        && $Request->headBytes + $Stream->undelivered > $HTTP_Client_CLI->maxResponseBytes
                     ) {
                        $HTTP_Client_CLI->reject($Request, $Connection, $socketId, 'Response Too Large', $receivedNS);
                        return;
                     }
                  }
               }
               // @ Slice consumed bytes; preserve any pipelined/leftover bytes
               $Request->pendingBuffer = $consumed >= $size ? '' : substr($buffer, $consumed);
            }
         }

         // ? Final response while request upload is not yet finished (RFC 9110 §10.1.1, RFC 9112 §9.5/§9.6)
         $waiting100 = $Request->connectionState === 'waiting-100-continue';
         $uploadPending = $Connection->output !== ''
            || $Connection->sending
            || ($Stream !== null && $Stream->Source !== null && $Stream->sourceEnded === false);
         if ($waiting100) {
            // ! Final answer without 100 Continue: the promised body was never sent,
            //   so this connection must close and never carry another request
            $Request->Response->closeConnection = true;
            if ($Connection->output !== '' && $Connection->sending === false) {
               $Connection->output = '';
            }
            $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
            if ($Stream !== null && $Stream->Source !== null) {
               $Stream->sourceEnded = true;
            }
         }
         else if ($uploadPending) {
            $sourceStalled = $Stream !== null
               && $Stream->Source !== null
               && $Stream->sourceEnded === false
               && $Stream->sourceWaiting
               && $Connection->output === ''
               && $Connection->sending === false
               && ($Stream->Sink === null || ($Stream->chunks === [] && $Stream->inSink === false));
            $stopUpload = $Request->Response->code >= 400
               || $Request->Response->closeConnection
               || ($Stream !== null && $Stream->discarding)
               || ($Request->Response->code >= 300 && $Stream !== null && $Stream->Source !== null)
               || $sourceStalled;
            if ($stopUpload) {
               $Request->Response->closeConnection = true;
               if ($Connection->output !== '' && $Connection->sending === false) {
                  $Connection->output = '';
               }
               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
               if ($Stream !== null && $Stream->Source !== null) {
                  $Stream->sourceEnded = true;
               }
            }
            else {
               // @ Keep-alive 2xx (or buffered keep-alive 3xx): finish writing the
               //   request body before finalizing so the server receives it whole
               $Request->connectionState = 'answered';
               if ($Request->pendingBuffer !== '') {
                  $Request->Response->closeConnection = true;
               }
               if (
                  $Stream !== null
                  && (
                     ($hasSink && ($Stream->chunks !== [] || $Stream->inSink))
                     || ($Stream->Source !== null && $Stream->sourceEnded === false && $Connection->output === '')
                  )
               ) {
                  $HTTP_Client_CLI->signal();
               }
               return;
            }
         }

         $HTTP_Client_CLI->finalize($Request, $Connection, $socketId, $receivedNS);
      };

      // @ After write completes, switch to read mode (or pump HTTP/2 & streaming sources)
      $this->onDataWrite = function ($Socket, $Connection) use ($HTTP_Client_CLI) {
         $Session = $HTTP_Client_CLI->Sessions[$Connection->id] ?? null;
         if ($Session !== null) {
            // @ Confirm queued outbound frames reached the socket; release any
            //   half-closed (remote) streams whose upload just finished
            $uploaded = $Session->confirm(0);

            // @ HTTP/2: ensure EVENT_READ stays armed and pump next bounded upload slice (HCLI-26)
            $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_READ, $Connection);
            $Session->pump(0);
            if ($Session->outbox !== '') {
               $Connection->output .= $Session->outbox;
               $Session->outbox = '';
            }
            else {
               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
            }

            $wake = false;
            $harvested = false;
            if ($Session->done !== []) {
               $harvested = true;
               if ($HTTP_Client_CLI->harvest($Session, $Connection, $Connection->id) || ($HTTP_Client_CLI->flags & self::FLAG_STEPPING) !== 0) {
                  $wake = true;
               }
               $HTTP_Client_CLI->flush($Session, $Connection);
               $HTTP_Client_CLI->promote();
            }

            // ?: Fast lane when no streaming or idle-tracked requests exist on this client
            if ($HTTP_Client_CLI->Streams === [] && $HTTP_Client_CLI->idleTracked === 0) {
               if ($wake) {
                  $HTTP_Client_CLI->signal();
               }
               if ($harvested) {
                  $HTTP_Client_CLI->halt();
               }
               return;
            }

            // @ Refresh idle timers ONLY for streams with outbound upload activity,
            //   and wake open `$Source` streams blocked on transport room or their own write
            foreach ($HTTP_Client_CLI->pendingStreams[$Connection->id] ?? [] as $streamId => $Pending) {
               $PStream = $Pending->Stream;
               if ($PStream === null || $Pending->completed) {
                  continue;
               }
               $H2Stream = $Session->Streams[$streamId] ?? null;
               $wasUploading = isSet($uploaded[$streamId]);
               $stillUploading = $H2Stream !== null && $H2Stream->uploading;

               if ($wasUploading || $stillUploading) {
                  $HTTP_Client_CLI->arm($Pending);
               }

               if ($PStream->Source !== null && $PStream->sourceEnded === false && $PStream->discarding === false) {
                  if ($wasUploading) {
                     $PStream->sourceWaiting = false;
                     $wake = true;
                  }
                  else if (
                     $PStream->sourceWaiting === false
                     && $H2Stream !== null
                     && $H2Stream->remaining === 0
                     && (
                        ($Session->window > 0 && $H2Stream->window > 0)
                        || ($PStream->sourceDeclared !== null && $PStream->sourceSent === $PStream->sourceDeclared)
                     )
                  ) {
                     $wake = true;
                  }
               }
            }
            if ($wake) {
               $HTTP_Client_CLI->signal();
            }
            if ($harvested) {
               $HTTP_Client_CLI->halt();
            }
            return;
         }

         $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
         $Request = $HTTP_Client_CLI->pendingRequests[$Connection->id] ?? null;
         if ($Request === null || $Request->Stream === null || $Request->Stream->paused === false) {
            $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_READ, $Connection);
         }

         // @ Complete final response was held until the request body finished writing
         if (
            $Request !== null
            && $Request->connectionState === 'answered'
            && ($Request->Stream === null || $Request->Stream->Source === null || $Request->Stream->sourceEnded)
         ) {
            if ($HTTP_Client_CLI->httpOnWrite !== null) {
               ($HTTP_Client_CLI->httpOnWrite)($Socket, $Connection, $Request);
            }
            if (($HTTP_Client_CLI->pendingRequests[$Connection->id] ?? null) === $Request && $Request->connectionState === 'answered') { // @phpstan-ignore nullCoalesce.offset, identical.alwaysTrue (httpOnWrite hook may mutate pendingRequests or connectionState)
               $HTTP_Client_CLI->finalize($Request, $Connection, $Connection->id, (int) hrtime(true));
            }
            return;
         }

         // @ HTTP/1.1 streaming `$Source`: wake caller to pull next upload chunk (unless discarding)
         if (
            $Request !== null
            && $Request->connectionState !== 'waiting-100-continue'
            && $Request->Stream !== null
            && $Request->Stream->Source !== null
            && $Request->Stream->sourceEnded === false
            && $Request->Stream->discarding === false
         ) {
            $Request->Stream->sourceWaiting = false;
            $HTTP_Client_CLI->arm($Request);
            $HTTP_Client_CLI->signal();
         }

         if ($HTTP_Client_CLI->httpOnWrite !== null) {
            // ? The third argument is the exact logical Request whose final
            //   encoded byte just reached the socket API. Existing callbacks
            //   that declare fewer arguments remain valid in PHP.
            ($HTTP_Client_CLI->httpOnWrite)($Socket, $Connection, $Request);
         }
      };

      // @ Partial write progress: confirm individual HTTP/2 streams whose DATA
      //   already left the socket even while a large sibling keeps output busy
      if ($this->onDataProgress === null) {
         $this->onDataProgress = function ($Socket, $Connection, $Package, int $sent, int $remaining) use ($HTTP_Client_CLI): void {
            $Session = $HTTP_Client_CLI->Sessions[$Connection->id] ?? null;
            if ($Session === null) {
               return;
            }

            $hadDone = $Session->done !== [];
            $uploaded = $Session->confirm($remaining);
            if ($uploaded === []) {
               return;
            }

            $wake = false;
            if ($HTTP_Client_CLI->Streams !== [] || $HTTP_Client_CLI->idleTracked > 0) {
               foreach ($uploaded as $streamId => $_) {
                  $Pending = $HTTP_Client_CLI->pendingStreams[$Connection->id][$streamId] ?? null;
                  if ($Pending === null || $Pending->Stream === null || $Pending->completed) {
                     continue;
                  }
                  $PStream = $Pending->Stream;
                  $HTTP_Client_CLI->arm($Pending);
                  if ($PStream->Source !== null && $PStream->sourceEnded === false && $PStream->discarding === false) {
                     $PStream->sourceWaiting = false;
                     $wake = true;
                  }
               }
            }
            if ($wake) {
               $HTTP_Client_CLI->signal();
            }

            if ($remaining > 0 && $hadDone === false && $Session->done !== []) { // @phpstan-ignore booleanAnd.alwaysFalse, notIdentical.alwaysFalse (confirm() mutates $Session->done)
               $socketId = $Connection->id;
               $HTTP_Client_CLI->Event->defer((int) hrtime(true), static function () use ($HTTP_Client_CLI, $Session, $Connection, $socketId): void {
                  if (($HTTP_Client_CLI->Sessions[$socketId] ?? null) !== $Session || $Session->done === []) { // @phpstan-ignore identical.alwaysFalse (Session->done may be drained before deferred callback runs)
                     return;
                  }
                  $wake = $HTTP_Client_CLI->harvest($Session, $Connection, $socketId);
                  $HTTP_Client_CLI->flush($Session, $Connection);
                  $HTTP_Client_CLI->promote();
                  if ($wake || ($HTTP_Client_CLI->flags & self::FLAG_STEPPING) !== 0) {
                     $HTTP_Client_CLI->signal();
                  }
                  $HTTP_Client_CLI->halt();
               });
            }
         };
      }

      // @ On transport EOF: a LEGAL close-delimited body (RFC 7230 §3.3.3 —
      //   no Content-Length, no chunked framing) is terminated by the
      //   connection close itself, so the response is finalized here instead
      //   of dying in the waiting decoder until the deadline. A chunked or
      //   Content-Length body cut short by EOF is TRUNCATED, not legal — it
      //   fails immediately while retaining its incomplete-body metadata.
      $this->onClientDisconnect = function ($Connection) use ($HTTP_Client_CLI) {
         $completedNS = (int) hrtime(true);
         // @ Pool bookkeeping first — the connection is gone either way
         if ($HTTP_Client_CLI->eventDriven === false) {
            $HTTP_Client_CLI->Pool->drop($Connection);
         }

         // ? Local write deadline expiration (Packages::writing() -> fail())
         //   must fail closed with 0 Timeout instead of delivering an early 2xx
         //   on a truncated upload (Decision A3)
         $expired = $Connection->peerEOF === false && (
            ($HTTP_Client_CLI->deadline !== null && microtime(true) >= $HTTP_Client_CLI->deadline)
            || (
               $HTTP_Client_CLI->monotonicDeadline !== null
               && $completedNS >= $HTTP_Client_CLI->monotonicDeadline
            )
         );

         // # HTTP/2: deliver streams with an already-complete 2xx response; fail the rest
         $Session = $HTTP_Client_CLI->Sessions[$Connection->id] ?? null;
         if ($Session !== null) {
            unset($HTTP_Client_CLI->Sessions[$Connection->id]);
            $PendingStreams = $HTTP_Client_CLI->pendingStreams[$Connection->id] ?? [];
            unset($HTTP_Client_CLI->pendingStreams[$Connection->id]);

            $wake = false;
            foreach ($PendingStreams as $streamId => $PendingRequest) {
               $record = $Session->done[$streamId] ?? null;
               if ($record !== null) {
                  unset($Session->done[$streamId]);
                  if ($HTTP_Client_CLI->conclude($PendingRequest, $record, $Session, $Connection, closed: true)) {
                     $wake = true;
                  }
                  continue;
               }
               if ($expired === false && $Session->abandon($streamId, reset: false)) {
                  $record = $Session->done[$streamId];
                  unset($Session->done[$streamId]);
                  if ($HTTP_Client_CLI->conclude($PendingRequest, $record, $Session, $Connection, closed: true)) {
                     $wake = true;
                  }
                  continue;
               }

               if ($expired) {
                  $PendingRequest->Response->reset();
                  $PendingRequest->Response->code = 0;
                  $PendingRequest->Response->status = 'Timeout';
               }
               else {
                  $PendingRequest->Response->code = 0;
                  $PendingRequest->Response->status = 'Connection Closed';
               }
               $PendingRequest->completed = true;
               $HTTP_Client_CLI->unwatch($PendingRequest);
               $PendingRequest->connectionState = 'idle';
               if ($PendingRequest->Stream !== null) {
                  $PendingRequest->Stream->chunks = [];
                  $PendingRequest->Stream->undelivered = 0;
                  $PendingRequest->Stream->sourceEnded = true;
                  $PendingRequest->Stream->socketId = 0;
                  $PendingRequest->Stream->streamId = 0;
               }
               $HTTP_Client_CLI->detach($PendingRequest);
            }

            if ($wake || ($HTTP_Client_CLI->flags & self::FLAG_STEPPING) !== 0) {
               $HTTP_Client_CLI->signal();
            }
            $HTTP_Client_CLI->promote();
            $HTTP_Client_CLI->halt();

            return;
         }

         $Request = $HTTP_Client_CLI->pendingRequests[$Connection->id] ?? null;
         // ? Answered, and nothing asked for since: the close ends no request
         if ($Request !== null && $Request->connectionState === 'idle') {
            unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);
         }
         else if ($Request !== null && $Request->connectionState === 'answered') {
            if ($expired) {
               unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);
               $Request->Response->reset();
               $Request->Response->code = 0;
               $Request->Response->status = 'Timeout';
               $Request->completed = true;
               $HTTP_Client_CLI->unwatch($Request);
               $Request->connectionState = 'idle';
               if ($Request->Stream !== null) {
                  $Request->Stream->chunks = [];
                  $Request->Stream->undelivered = 0;
                  $Request->Stream->sourceEnded = true;
                  $Request->Stream->socketId = 0;
                  $Request->Stream->streamId = 0;
               }
               $HTTP_Client_CLI->detach($Request);

               if ($HTTP_Client_CLI->eventDriven) {
                  $HTTP_Client_CLI->deliver($Request, $completedNS);
                  $HTTP_Client_CLI->advance($Request, $Connection, $HTTP_Client_CLI->take(false), $completedNS);
               }
            }
            else {
               // @ Complete final response already arrived while finishing the upload —
               //   the peer closed the connection, so deliver it instead of an error
               $Request->Response->closeConnection = true;
               $HTTP_Client_CLI->finalize($Request, $Connection, $Connection->id, $completedNS, closed: true);
            }
         }
         else if ($Request !== null) {
            $Response = $Request->Response;
            $Stream = $Request->Stream;
            $hasSink = $Stream !== null && $Stream->Sink !== null && $Stream->discarding === false;
            // ! A chunked body is never ended by the close (read before settle()
            //   swaps its decoder out)
            $chunked = $Request->Decoder instanceof Decoder_Chunked;
            // @ A body still being collected reaches the Response first: the
            //   close ends a close-delimited body, or truncates a sized one
            $HTTP_Client_CLI->settle($Request);
            $closeDelimited =
               $Connection->peerEOF
               && $Response->code > 0
               && $Response->Body->waiting
               && $chunked === false
               && $Response->Body->length === $Response->Body->downloaded;

            if ($closeDelimited) {
               // ! A LEGAL close-delimited body (RFC 7230 §3.3.3 — no
               //   Content-Length, no chunked framing) is terminated by the
               //   connection close itself.
               unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);
               if ($Stream !== null) {
                  $Stream->socketId = 0;
                  $Stream->sourceEnded = true;
               }

               $target = $HTTP_Client_CLI->eventDriven
                  ? null
                  : $HTTP_Client_CLI->redirect($Request, $Connection, closing: true);

               if ($target instanceof Reasons) {
                  $Response->code = 0;
                  $Response->refusal = $target;
                  $Response->status = $target->describe(redirect: true);
                  $Response->Body->waiting = false;
                  $Request->completed = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  $Request->connectionState = 'idle';
                  $HTTP_Client_CLI->detach($Request);
               }
               else if ($target !== null) {
                  $Request->pendingBuffer = '';
                  $Request->Decoder = new Decoder_;
                  $Request->connectionState = 'redirect';
                  $Request->redirectTarget = $target;
                  $Request->completed = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  unset($HTTP_Client_CLI->Streams[spl_object_id($Request)]);
               }
               else if ($hasSink && ($Stream->chunks !== [] || $Stream->inSink)) {
                  $Stream->eofPending = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  $HTTP_Client_CLI->signal();
               }
               else {
                  $Response->Body->waiting = false;
                  $Request->completed = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  $Request->connectionState = 'idle';
                  $HTTP_Client_CLI->detach($Request);

                  if ($HTTP_Client_CLI->eventDriven) {
                     $HTTP_Client_CLI->deliver($Request, $completedNS);

                     $HTTP_Client_CLI->advance($Request, $Connection, $HTTP_Client_CLI->take(false), $completedNS);
                  }
               }
            }
            else if (
               $HTTP_Client_CLI->eventDriven === false
               && $Request->reused
               && $Request->replayed === false
               && $Request->bytesReceived === 0
               && ($Stream === null || (($Stream->Source === null || $Stream->sourceRead === false) && $Stream->delivered === false))
               && (
                  in_array(strtoupper($Request->method), self::IDEMPOTENT, true)
                  || $HTTP_Client_CLI->compare($Request, $Connection)
               )
            ) {
               // ! Stale-reuse replay (keep-alive race): a request dispatched on
               //   a REUSED pooled connection that died before ANY response byte
               //   is re-dispatched once, without consuming maxRetries. Never
               //   replays an already-read `$Source` or already-delivered `$Sink`.
               $Request->replayed = true;
               $Request->reused = false;

               $Request->pendingBuffer = '';
               $Request->Response->reset();
               $Request->Decoder = new Decoder_;
               $Request->connectionState = 'waiting';
               $Request->completed = false;
               $Request->headBytes = 0;
               $Stream?->clear();

               if ($HTTP_Client_CLI->replay($Request, $Connection) === false) {
                  // ? Replay dial failed — surface the transport failure
                  $Response->code = 0;
                  if ($Response->refusal === null && $Request->cancelled === false) {
                     $Response->status = 'Connection Closed';
                  }
                  $Request->completed = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  $Request->connectionState = 'idle';
                  $HTTP_Client_CLI->detach($Request);
               }
            }
            else {
               // ! EOF before a declared Content-Length/chunk terminator (or
               //   before complete headers) is a transport failure, never a
               //   successful close-delimited response. A non-EOF close with a
               //   pending request fails fast instead of waiting for a timeout.
               // ! "Truncated" once the head was parsed (code > 0) — a status
               //   line without a reason phrase leaves `status` empty
               $Response->status = match (true) {
                  $Connection->peerEOF === false => 'Connection Lost',
                  $Response->code === 0 => 'Connection Closed',
                  default => 'Truncated Response'
               };
               $Response->code = 0;
               $Request->completed = true;
               $HTTP_Client_CLI->unwatch($Request);
               $Request->connectionState = 'idle';
               unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);
               $HTTP_Client_CLI->detach($Request);
               if ($Stream !== null) {
                  $Stream->chunks = [];
                  $Stream->undelivered = 0;
                  $Stream->sourceEnded = true;
                  $Stream->socketId = 0;
               }

               if ($HTTP_Client_CLI->eventDriven) {
                  $HTTP_Client_CLI->deliver($Request, $completedNS);
               }
            }
         }

         // @ Feed queued requests into the freed capacity
         if ($HTTP_Client_CLI->eventDriven === false) {
            $HTTP_Client_CLI->promote();
         }

         // ? Stop the loop when no pending work remains
         $HTTP_Client_CLI->halt();
      };
   }

   /**
    * Build the current leg's origin, with a path, as a URI.
    *
    * @param string $path Origin-form path (and query), or `''`.
    *
    * @return null|URI null when the configured host is not a valid URI host.
    */
   private function anchor (string $path): null|URI
   {
      $host = $this->host ?? '127.0.0.1';
      $scheme = $this->secure !== null ? 'https' : 'http';
      $port = $this->port ?? 80;

      // :
      return URI::parse("{$scheme}://{$host}:{$port}{$path}");
   }

   /**
    * Resolve a redirect `Location` against the current leg — RFC 3986 §5,
    * through the shared ABI `URI` resolver.
    *
    * @param string $location The Location header value.
    * @param string $currentURI The current request-target (origin-form, or `*`).
    * @param string $method Effective method of the redirected request.
    * @param string $protocol Textual protocol bound to the Request state.
    *
    * @return Reasons|array{host: string, name: string, port: int, path: string, secure: bool, same: bool}
    *         The target — `host` as dialed, `name` in comparison form, `same`
    *         when scheme, host and port all match the current leg — or a
    *         deterministic refusal reason (`Reasons::Credentials` or `Reasons::Redirect`).
    */
   private function resolve (
      string $location,
      string $currentURI,
      string $method,
      string $protocol
   ): Reasons|array
   {
      // ! The current leg is the base — the asterisk-form targets the origin itself
      $Base = $this->anchor($currentURI === '*' ? '' : $currentURI);
      $Target = $Base?->resolve($location);

      // ? Only http(s) is requested as HTTP — anything else is not a target
      if (
         $Base === null
         || $Target === null
         || ($Target->scheme !== 'http' && $Target->scheme !== 'https')
      ) {
         return Reasons::Redirect;
      }

      // ? Credentials in the authority are forbidden (RFC 9110 §4.2.4)
      if ($Target->userinfo !== null) {
         return Reasons::Credentials;
      }

      // ! Request-target: an empty path is `*` for OPTIONS (RFC 9112 §3.2.4),
      //   `/` otherwise (§3.2.1)
      $path = match (true) {
         $Target->path !== '' => $Target->path,
         $method === 'OPTIONS' && $Target->query === null => '*',
         default => '/',
      };
      if ($Target->query !== null) {
         $path = "{$path}?{$Target->query}";
      }
      // ? Relative references compound hop after hop: the target is bounded
      if (strlen($path) > self::TARGET_LIMIT || Request::check($method, $path, $protocol) === false) {
         return Reasons::Redirect;
      }

      $secure = $Target->scheme === 'https';
      $port = $Target->port ?? ($secure ? 443 : 80);

      // :
      return [
         'host' => $Target->host,
         'name' => $Target->hostname,
         'port' => $port,
         'path' => $path,
         'secure' => $secure,
         'same' => $Target->hostname === $Base->hostname
            && $port === $Base->port
            && $secure === ($this->secure !== null),
      ];
   }

   /**
    * Decide at the response head whether a streamed `$Sink` response will be
    * followed as a redirect or retried via `retryOn`, so its body never reaches
    * `$Sink`. Strictly side-effect-free on `$Request` (mutations run in
    * `redirect()` only once the 3xx response completes cleanly). Evaluates
    * `$Redirection` and `Guard::$Veto` at most once per hop.
    *
    * @param Request $Request The request whose final response head was just parsed.
    * @param Connection $Connection The connection carrying it.
    * @param bool $closing Whether the connection closes after this response.
    *
    * @return null|Reasons Non-null policy refusal when a redirect was refused at the head.
    */
   private function screen (Request $Request, Connection $Connection, bool $closing): null|Reasons
   {
      $Stream = $Request->Stream;
      if ($Stream === null) {
         return null;
      }

      // @ Side-effect-free redirect check at the head (re-used on completion)
      $target = $this->judge($Request, $Connection, $closing);
      if ($target instanceof Reasons) {
         return $target;
      }
      $Stream->redirectScreened = true;
      if ($target !== null) {
         $Stream->redirectTarget = $target;
         $Stream->discarding = true;
         return null;
      }

      // @ HTTP-level `retryOn` check at the head (sync mode only, never after `$Source` read or `$Sink` delivery)
      $Response = $Request->Response;
      if (
         $this->batching === false
         && $this->maxRetries > 0
         && $Request->retryCount < $this->maxRetries
         && $this->retryOn !== []
         && in_array($Response->code, $this->retryOn, true)
         && $Stream->delivered === false
         && ($Stream->Source === null || $Stream->sourceRead === false)
      ) {
         $delay = $this->delay($Request, $Response);
         if ($delay !== null) {
            $Stream->retryDelayCached = $delay;
            $Stream->discarding = true;
         }
      }

      return null;
   }

   /**
    * Evaluate redirect eligibility and policy without mutating `$Request`.
    *
    * @param Request $Request The request whose Response head was parsed.
    * @param Connection $Connection The connection that carried it.
    * @param bool $closing Whether its connection closes after this response.
    *
    * @return null|Reasons|array{host: string, name: string, port: int, path: string, secure: bool, same: bool}
    */
   private function judge (Request $Request, Connection $Connection, bool $closing): null|Reasons|array
   {
      // !
      $Response = $Request->Response;
      $code = $Response->code;

      // ? Redirects disabled, or not a redirect: the 3xx is the answer
      if (
         $this->maxRedirects <= 0
         || ($code !== 301 && $code !== 302 && $code !== 303 && $code !== 307 && $code !== 308)
      ) {
         return null;
      }

      // ? No target named: the 3xx is the answer
      $location = $Response->Header->get('Location');
      if ($location === null || $location === '') {
         return null;
      }

      // ? The client left the origin that answers (event-driven): not a base to resolve from,
      //   and nothing of this request goes to the new one
      if ($Connection->origin !== $this->origin) {
         return null;
      }

      // ! 301/302/303 turn into GET (HEAD stays HEAD); 307/308 keep the
      //   method and the body (RFC 9110 §15.4)
      $changing = $code === 301 || $code === 302 || $code === 303;
      $method = $changing && $Request->method !== 'HEAD' ? 'GET' : $Request->method;

      // ? A 307/308 cannot replay a `$Source` that was already read
      if ($changing === false && $Request->Stream?->Source !== null && $Request->Stream->sourceRead) {
         return null;
      }

      // ? A Location this client may not request is never a silent final 3xx
      $target = $this->resolve($location, $Request->URI, $method, $Request->protocol);
      if ($target instanceof Reasons) {
         return $target;
      }

      // ? The hop cap fails loudly
      if ($Request->redirectCount >= $this->maxRedirects) {
         return Reasons::Hops;
      }

      // ? A step down from https to http would put the headers and body a
      //   307/308 replays on the wire in the clear — refused by default, per hop
      if ($this->secure !== null && $target['secure'] === false && $this->allowInsecureRedirect === false) {
         return Reasons::Downgrade;
      }

      // ? Outbound SSRF Guard pre-DNS checks on the redirect target
      $Guard = $this->Guard;
      if ($Guard !== null) {
         $Reason = $Guard->screen($target['host'], $target['port'], $target['secure']);
         if ($Reason !== null) {
            return $Reason;
         }
      }

      // ? The caller's destination policy — a throw refuses too
      if ($this->Redirection !== null) {
         try {
            $allowed = ($this->Redirection)($target['name'], $target['port'], $target['secure']);
         }
         catch (Throwable) {
            $allowed = false;
         }

         // ? The policy configured another origin, or aborted: the hop was for the previous one
         if ($Connection->origin !== $this->origin) {
            return null;
         }
         if ($allowed !== true) {
            return Reasons::Redirect;
         }
      }

      // ? Event-driven and batch modes cannot re-dial: a hop the verdicts above
      //   allow but that needs another connection is delivered as the final 3xx
      if (($target['same'] === false || $closing) && ($this->eventDriven || $this->batching)) {
         return null;
      }

      // ? Same-origin pooled reuse redirect: vet connected peer IP + taint + `$Veto`
      //   without re-resolving DNS (cross-origin / closing hops vet in `launch()` -> `admit()`)
      $Guard = $this->Guard;
      if ($Guard !== null && $target['same'] && $closing === false) {
         $peer = $Connection->address;
         $tainted = $Request->tainted || ($peer !== '' && $Guard->probe($peer));
         [$Reason, $vetted, $public] = $Guard->vet($peer !== '' ? [$peer] : [], $tainted);
         if ($Reason !== null) {
            return $Reason;
         }
         if ($Guard->Veto !== null) {
            $Hop = $this->build(
               $Request,
               $target['name'],
               $target['port'],
               $target['secure'],
               $target['path'],
               $method,
               $code,
               $Request->redirectCount + 1,
               true,
               $vetted,
               $public
            );
            $approved = $Guard->approve($Hop);
            if ($Connection->origin !== $this->origin || $Request->cancelled || $Request->completed) {
               return null;
            }
            if ($approved === false || $this->Guard !== $Guard) {
               return Reasons::Redirect;
            }
         }
      }

      // :
      return $target;
   }

   /**
    * Decide one redirect — the single decision point of HTTP/1.1 and HTTP/2,
    * run on a complete response before anything about its Request moves.
    *
    * @param Request $Request The request whose Response is complete.
    * @param Connection $Connection The connection that carried it.
    * @param bool $closing Whether its connection closes after this response.
    *
    * @return null|Reasons|array{host: string, name: string, port: int, path: string, secure: bool, same: bool}
    *         null: not followed, the Response is final; a Reasons case: the request
    *         fails with code 0 and typed refusal; the target: followed — the
    *         Request is already rewritten for it.
    */
   private function redirect (Request $Request, Connection $Connection, bool $closing): null|Reasons|array
   {
      $code = $Request->Response->code;
      if ($this->maxRedirects <= 0 || ($code !== 301 && $code !== 302 && $code !== 303 && $code !== 307 && $code !== 308)) {
         return null;
      }

      $target = null;
      // ? Already evaluated at the response head for a streamed `$Sink`/`$Source` call (apply mutations now)
      if ($Request->Stream?->redirectScreened) {
         $target = $Request->Stream->redirectTarget;
         $Request->Stream->redirectTarget = null;
         $Request->Stream->redirectScreened = false;
         if ($target === null || $Connection->origin !== $this->origin) {
            return null;
         }
         if (($target['same'] === false || $closing) && ($this->eventDriven || $this->batching)) {
            return null;
         }
      }
      else {
         $target = $this->judge($Request, $Connection, $closing);
         if ($target === null || $target instanceof Reasons) {
            return $target;
         }
      }

      $changing = $code === 301 || $code === 302 || $code === 303;
      $method = $changing && $Request->method !== 'HEAD' ? 'GET' : $Request->method;

      // ? Defense in depth: never follow 307/308 if `$Source` was read since screening
      if ($changing === false && $Request->Stream?->Source !== null && $Request->Stream->sourceRead) {
         return null;
      }

      // ! Asked for again meanwhile, the request of an event-driven connection may be the very
      //   one prepared, which goes to its own target
      if ($Request === $this->nextRequest) {
         $this->nextRequest = $this->copy($Request);
      }

      // @ Arm per-request public-origin taint from the peer that answered this hop
      if (
         $this->Guard !== null
         && $Request->tainted === false
         && $Connection->address !== ''
         && $this->Guard->probe($Connection->address)
      ) {
         $Request->tainted = true;
      }

      // @ Followed — only now does the Request change
      $Request->redirectCount++;
      $Request->redirectCode = $code;
      $Request->redirectSame = $target['same'];
      if ($Request->originalMethod === '') {
         $Request->originalMethod = $Request->method;
         $Request->originalBody = $Request->Body->raw;
      }
      if ($changing) {
         $Request->method = $method;
         $Request->clear();
         if ($Request->Stream !== null) {
            $Request->Stream->Source = null;
            $Request->Stream->sourceRead = false;
            $Request->Stream->sourceEnded = true;
            $Request->Stream->sourceDeclared = null;
         }
      }

      // ! Headers belong to the origin that received them (compared with the
      //   previous leg, so a return trip never gets them back): another origin
      //   receives only the allowlist, plus the fields of a replayed body
      if ($target['same'] === false) {
         $portable = [];
         foreach ($this->crossOriginHeaders as $name) {
            $portable[] = strtolower($name);
         }
         $replayed = $Request->Body->raw !== '' || ($Request->Stream?->Source !== null);

         foreach ($Request->Header->fields as $name => $value) {
            $field = strtolower($name);

            if (
               in_array($field, $portable, true) === false
               && ($replayed === false || in_array($field, self::REPRESENTATION, true) === false)
            ) {
               $Request->Header->remove($name);
            }
         }
      }

      // ! The URI changes in place, bypassing __invoke(), so the memoized
      //   encoding must be dropped by hand (HCLI-5)
      $Request->URI = $target['path'];
      $Request->encoded = null;

      // :
      return $target;
   }

   /**
    * Remember one canonical encoding and every input that defines it.
    */
   private function remember (Request $Request, string $wire, null|string $host, null|int $port): void
   {
      $Request->encoded = $wire;
      $Request->encodedHost = $host;
      $Request->encodedPort = $port;

      $this->Encodings[$Request] = [
         'wire' => $wire,
         'host' => $host,
         'port' => $port,
         'method' => $Request->method,
         'URI' => $Request->URI,
         'protocol' => $Request->protocol,
         'headers' => $Request->Header->fields,
         'body' => $Request->Body->raw,
      ];
   }

   /**
    * Recall a canonical encoding only while every bound input is unchanged.
    */
   private function recall (Request $Request): null|string
   {
      $memo = $this->Encodings[$Request] ?? null;
      if (
         $memo === null
         || Request::check($Request->method, $Request->URI, $Request->protocol) === false
         || $Request->encoded !== $memo['wire']
         || $Request->encodedHost !== $memo['host']
         || $Request->encodedPort !== $memo['port']
         || $this->host !== $memo['host']
         || $this->port !== $memo['port']
         || $Request->method !== $memo['method']
         || $Request->URI !== $memo['URI']
         || $Request->protocol !== $memo['protocol']
         || $Request->Header->fields !== $memo['headers']
         || $Request->Body->raw !== $memo['body']
      ) {
         return null;
      }

      return $memo['wire'];
   }

   /**
    * Encode and dispatch a Request on an established Connection.
    *
    * @param Request $Request The per-connection Request (decode state holder).
    * @param Connection $Connection The transport connection.
    * @param null|Request $Template Encode source when the Request is a
    * per-socket clone (event-driven mode); defaults to the Request itself.
    * @param bool $held Whether the connection carries the Request already (a redirect leg). It is
    * not registered again: lost to a signal handler, it may be on another connection by now.
    *
    * @return void
    */
   private function send (
      Request $Request, Connection $Connection, null|Request $Template = null, bool $held = false
   ): void
   {
      // !
      $Template ??= $Request;
      $Socket = $Connection->Socket;

      // ? Validate before registering ownership or changing request timing.
      if (Request::check($Template->method, $Template->URI, $Template->protocol) === false) {
         throw new InvalidArgumentException('Invalid HTTP client request-line.');
      }

      // ! Before confirm(): of the origin it finds, even when a signal handler configures another
      //   one right after it, which leaves an event-driven connection open
      $host = $this->host;
      $port = $this->port;

      if ($held === false) {
         $this->pendingRequests[$Connection->id] = $Request;
      }
      // ?
      if ($this->confirm($Request, $Connection) === false) {
         return;
      }

      // @ Track connected peer IP & send timestamp
      $Request->Response->address = $Connection->address;
      $Request->sentAt = microtime(true);
      $Stream = $Request->Stream;
      if ($Stream !== null) {
         $Stream->socketId = $Connection->id;
         $Stream->streamId = 0;
      }

      // @ Streaming request body (`$Source`): emit headers only; `service()` pulls chunks
      if ($Stream !== null && $Stream->Source !== null) {
         if ($Stream->sourceChunked) {
            $Template->Header->set('Transfer-Encoding', 'chunked');
         }
         $headerRaw = $Template->Header->build();
         $length = null;
         $Connection->output = $this->Encoder::encode(
            $Template->method,
            $Template->URI,
            $Template->protocol,
            $headerRaw,
            '',
            $host ?? '127.0.0.1',
            $port ?? 80,
            $length
         );
         if (strcasecmp(trim((string) $Template->Header->get('Expect'), " \t"), '100-continue') === 0) {
            $Request->connectionState = 'waiting-100-continue';
            $Stream->sourceWaiting = true;
         }
         else {
            $Stream->sourceWaiting = false;
         }

         // ! Keep EVENT_READ armed alongside EVENT_WRITE for full-duplex / early errors
         $this->Event->add($Socket, $this->Event::EVENT_READ, $Connection);
         $this->Event->add($Socket, $this->Event::EVENT_WRITE, $Connection);

         $this->watch($Request);
         $this->arm($Request);
         $this->signal();
         return;
      }

      // @ Reuse the memoized encoding: the same Request object, re-dispatched
      //   to the origin its bytes were built for (event-driven hot path)
      $memo = $this->eventDriven ? $this->recall($Template) : null;
      if ($memo !== null) {
         $Connection->output = $memo;
      }
      else {
         $headerRaw = $Template->Header->build();
         $length = null;

         // @ Detect Expect: 100-continue — send headers only, defer body (anchored via Header::get)
         if (
            $Template->Body->raw !== ''
            && ($expect = $Template->Header->get('Expect')) !== null
            && strcasecmp(trim($expect, " \t"), '100-continue') === 0
         ) {
            $Connection->output = $this->Encoder::encode(
               $Template->method,
               $Template->URI,
               $Template->protocol,
               $headerRaw,
               host: $host ?? '127.0.0.1',
               port: $port ?? 80,
               length: $length
            );
            $Request->connectionState = 'waiting-100-continue';
         }
         else {
            $Connection->output = $this->Encoder::encode(
               $Template->method,
               $Template->URI,
               $Template->protocol,
               $headerRaw,
               $Template->Body->raw,
               $host ?? '127.0.0.1',
               $port ?? 80,
               $length
            );

            // ! Memoized on the Request, not on a method+URI key: the bytes
            //   carry this object's headers, body and origin (HCLI-5). The
            //   Expect path is deliberately excluded — replaying its
            //   headers-only encoding would skip the 100-continue state.
            if ($this->eventDriven) {
               $this->remember($Template, $Connection->output, $host, $port);
            }
         }
      }

      // ! Keep EVENT_READ armed alongside EVENT_WRITE so an early final
      //   response (e.g. 413) is read immediately instead of waiting on a
      //   stalled upload (RFC 9112 §9.5, HCLI-56)
      $this->Event->add($Socket, $this->Event::EVENT_READ, $Connection);
      $this->Event->add($Socket, $this->Event::EVENT_WRITE, $Connection);

      // @ Every dispatch arms its own response deadline (sync/batch)
      if ($this->eventDriven === false) {
         $this->watch($Request);
         if ($Stream !== null) {
            $this->arm($Request);
         }
      }
   }

   /**
    * Whether a connection still serves the client, asked right after every registration of a
    * request on it, in `send()` and `submit()`: a signal handler that called `configure()` or
    * `abort()` right before found no request to end there. From here on, it does, and it finds the
    * connection, which is in the registry from the end of the application's connect hook. (The
    * next request of an event-driven connection, whose failure calls back, is checked where it is
    * registered.)
    *
    * @param Request $Request The request just registered, with none of its bytes written.
    * @param Connection $Connection The connection it is registered on.
    *
    * @return bool When false, the connection is closed, and the request ended or, one that may go
    *    out again, was sent on another connection.
    */
   private function confirm (Request $Request, Connection $Connection): bool
   {
      // ?:
      if ($Connection->origin === $this->origin && $Connection->status === Connection::STATUS_ESTABLISHED) {
         return true;
      }

      // @ close() fires the disconnect hook, which ends what the connection carries
      $Connection->close();
      // ? That hook, here or in a signal handler, has settled the request: ended, or sent again
      if (
         ($this->pendingRequests[$Connection->id] ?? null) !== $Request
         && in_array($Request, $this->pendingStreams[$Connection->id] ?? [], true) === false
      ) {
         // ? Ended before the redirect that brought it here reset its Response
         if ($Request->completed && $Request->Response->status === '') {
            $this->fail($Request);
         }

         return false;
      }
      // ! Closed before this registration, that hook did not see it, nor what the connect hook has
      //   registered since. Whatever state the request came in (a redirect leg was ended, and reset
      //   since), it ends here, with a status
      unset(
         $this->pendingRequests[$Connection->id],
         $this->pendingStreams[$Connection->id],
         $this->Sessions[$Connection->id]
      );
      $this->Pool->drop($Connection);
      $this->fail($Request);

      // :
      return false;
   }

   /**
    * Call the response callback of an event-driven request.
    *
    * The loop goes on while the callback runs, whatever it closes: what it asks for is in no
    * pending map yet. The caller halts afterwards.
    *
    * @param Request $Request The request that ended.
    * @param int $receivedNS The monotonic time its answer, or its failure, arrived at.
    *
    * @return void
    */
   private function deliver (Request $Request, int $receivedNS): void
   {
      // ?
      if ($this->onResponse === null) {
         return;
      }

      $this->placing++;
      try {
         ($this->onResponse)($Request, $Request->Response, $receivedNS);
      }
      finally {
         $this->placing--;
      }
   }

   /**
    * Take the request prepared, when the answer just delivered is the one that sends it: no
    * connection has sent it yet, and no `abort()` came after it.
    *
    * @param bool $staying Whether the answer leaves its connection open: it uses up a request
    *    already sent, too, and a later `connect()` does not send it again. One not sent, which
    *    an `abort()` came after, stays for that `connect()`.
    *
    * @return null|Request
    */
   private function take (bool $staying): null|Request
   {
      $Next = $this->nextRequest;
      // ?
      if ($Next === null) {
         return null;
      }

      $fresh = ($this->flags & self::FLAG_FRESH) !== 0;
      $due = $fresh && $Next->origin === $this->origin;
      if ($due || ($staying && $fresh === false)) {
         $this->nextRequest = null;
      }

      // :
      return $due ? $Next : null;
   }

   /**
    * Go on after the callback of an answer, when the connection that brought it sends nothing.
    *
    * @param Request $Request The request that was answered.
    * @param Connection $Connection The connection that carried it.
    * @param null|Request $Next The request to send on another connection, if any.
    * @param int $receivedNS The monotonic arrival time of the answer.
    *
    * @return void
    */
   private function advance (Request $Request, Connection $Connection, null|Request $Next, int $receivedNS): void
   {
      // ! Another connection takes the place of one that belongs to a previous origin: the one
      //   dialed below, or one the callback opened
      $closing = $Request->Response->closeConnection || (
         $Connection->origin !== $this->origin
         && ($Next !== null || array_any(
            $this->Connections->Connections, fn (Connection $Other): bool => $Other->origin === $this->origin
         ))
      );

      if ($Next !== null) {
         $this->move($Next, $receivedNS);
      }

      // ! Last: with nothing pending, the disconnect hook stops the loop
      if ($closing) {
         $Connection->close();
      }
      // ? Closed already, by its peer or by the callback, which held the loop
      if ($Connection->status !== Connection::STATUS_ESTABLISHED) {
         $this->halt();
      }
   }

   /**
    * Send an event-driven request on a new connection, to the origin the client is configured
    * for now.
    *
    * The loop goes on meanwhile, however the dial ends: the caller halts afterwards.
    *
    * @param Request $Next The request to send.
    * @param int $receivedNS The monotonic arrival time of the answer it follows.
    *
    * @return void
    */
   private function move (Request $Next, int $receivedNS): void
   {
      $this->placing++;
      try {
         // ! Its own copy: other connections may hold the one prepared
         $Request = $this->copy($Next);
         // ? Nobody holds this request: the failure reaches the callback. One whose origin the
         //   client left, or abandoned, since it was taken is not worth a dial
         if ($Next->origin !== $this->origin || $this->launch($Request) === false) {
            // ? Its connection opened, and was lost to a signal handler (or refused and
            //   already delivered by `onClientConnect`): do not deliver a second time
            if ($Request->Response->status === 'Connection Lost' || $Request->completed) {
               return;
            }

            if ($Request->Response->refusal === null) {
               $Request->Response->status = 'Connection Failed';
            }
            $Request->connectionState = 'idle';
            $Request->completed = true;

            $this->deliver($Request, $receivedNS);
         }
      }
      finally {
         $this->placing--;
      }
   }

   /**
    * Copy an event-driven request for another connection, with decode state of its own.
    *
    * @param Request $Request The request to copy.
    *
    * @return Request
    */
   private function copy (Request $Request): Request
   {
      $Copy = new Request;
      $Copy($Request->method, $Request->URI);
      $Copy->protocol = $Request->protocol;
      $Copy->Header->fields = $Request->Header->fields;
      $Copy->Body->encode($Request->Body->raw);
      $Copy->connectionState = 'waiting';
      $Copy->origin = $Request->origin;

      // :
      return $Copy;
   }

   /**
    * Compare what a connection still has to write with the whole encoded request: equal, no
    * byte of the request was sent (`Packages::writing()` keeps exactly the bytes the socket
    * did not take).
    *
    * Encoded again here, on a lost connection, so that no dispatch pays for it.
    *
    * @param Request $Request The HTTP/1.1 request dispatched on the connection.
    * @param Connection $Connection The connection that was lost.
    *
    * @return bool
    */
   private function compare (Request $Request, Connection $Connection): bool
   {
      // ! With `Expect: 100-continue` only the head was given to the connection
      $body = $Request->connectionState === 'waiting-100-continue' ? '' : $Request->Body->raw;

      // ? Lost in the middle of a write, to a signal handler: the origin may have read all of it
      if ($Connection->sending) {
         return false;
      }
      // ? Shorter than head and body: a part was sent, and a large body is not copied to see it
      if (strlen($Connection->output) <= strlen($body)) {
         return false;
      }

      // :
      return $Connection->output === $this->Encoder::encode(
         $Request->method,
         $Request->URI,
         $Request->protocol,
         $Request->Header->build(),
         $body,
         $this->host ?? '127.0.0.1',
         $this->port ?? 80
      );
   }

   /**
    * Arm the response deadline for a dispatched request.
    *
    * Every dispatch (initial send, retry, replay, redirect leg, queue
    * promotion) gets its own response window — bounded additionally by the
    * caller-supplied absolute deadlines. A firing timer withdraws the
    * request from every pipeline stage: overflow queue, h1 connection,
    * h2 stream (sibling streams keep their connection).
    *
    * @param Request $Request The dispatched request.
    * @param bool $queued Whether the request is parked for a later promotion.
    *
    * @return void
    */
   private function watch (Request $Request, bool $queued = false): void
   {
      // ! Withdraw the previous dispatch's window first: a re-armed request
      //   must have its deadline REPLACED, never doubled — the earliest of a
      //   stacked pair always wins and would kill an on-time response (HCLI-6)
      $this->unwatch($Request);

      // ! Combine the response timeout with the caller deadlines
      $deadline = $this->deadline;
      $monotonicDeadline = $this->monotonicDeadline;
      // ? A queued request is not awaiting a response yet, so it must not spend
      //   its response window waiting for capacity: only the caller's absolute
      //   deadlines bound that wait. Its own window opens on dispatch (HCLI-6).
      if ($queued === false && $this->timeout > 0) {
         $responseDeadline = microtime(true) + $this->timeout;
         // ! Never past the clock's last tick (a timeout beyond the int range of nanoseconds)
         $nowMonotonic = (int) hrtime(true);
         if ($Request->sentAt > 0.0) {
            $this->dispatchedAt = $nowMonotonic;
         }
         $span = $this->timeout * 1_000_000_000;
         $responseMonotonicDeadline = $span < PHP_INT_MAX - $nowMonotonic
            ? $nowMonotonic + (int) $span
            : PHP_INT_MAX;
         $deadline = $deadline === null
            ? $responseDeadline
            : min($deadline, $responseDeadline);
         $monotonicDeadline = $monotonicDeadline === null
            ? $responseMonotonicDeadline
            : min($monotonicDeadline, $responseMonotonicDeadline);
      }

      // ? Unbounded by configuration
      if ($deadline === null && $monotonicDeadline === null) {
         return;
      }

      $Timeout = function () use ($Request): void {
         // @ This callback may be registered against both clocks. Cancel
         //   its sibling before mutating transport state.
         $this->unwatch($Request);

         // ? Already concluded — a late timer is a no-op
         if ($Request->completed) {
            return;
         }

         // @ Timeout: mark request as timed out
         $Request->Response->code = 0;
         $Request->Response->status = 'Timeout';
         $this->settle($Request);
         $Request->completed = true;
         $Request->connectionState = 'idle';
         $this->detach($Request);
         if ($Request->Stream !== null) {
            $Request->Stream->chunks = [];
            $Request->Stream->undelivered = 0;
            $Request->Stream->sourceEnded = true;
            $Request->Stream->socketId = 0;
            $Request->Stream->streamId = 0;
         }

         // @ Purge from the batch overflow queue
         foreach ($this->Queue as $index => $Queued) {
            if ($Queued === $Request) {
               unset($this->Queue[$index]);
            }
         }

         // @ Close pending h1 connections carrying this request
         foreach ($this->pendingRequests as $socketID => $PendingRequest) {
            if ($PendingRequest === $Request) {
               unset($this->pendingRequests[$socketID]);
               $Connection = $this->Connections->Connections[$socketID] ?? null;
               // ! close() fires the disconnect hook: pool drop + promote
               $Connection?->close();
            }
         }

         // # HTTP/2: cancel only the timed-out stream — sibling streams
         //   keep the multiplexed connection alive
         foreach ($this->pendingStreams as $socketID => $Streams) {
            foreach ($Streams as $stream => $PendingRequest) {
               if ($PendingRequest !== $Request) {
                  continue;
               }

               unset($this->pendingStreams[$socketID][$stream]);
               if ($this->pendingStreams[$socketID] === []) {
                  unset($this->pendingStreams[$socketID]);
               }

               $Session = $this->Sessions[$socketID] ?? null;
               $Connection = $this->Connections->Connections[$socketID] ?? null;
               if ($Session !== null && $Connection !== null) {
                  // ! Stalled on writes — read before the RST below queues output
                  $stalled = $Connection->output !== '';

                  $Session->reset($stream, Errors::Cancel);
                  // @ The local reset record is moot — the request timed out
                  unset($Session->done[$stream]);
                  $this->flush($Session, $Connection);

                  // ? A stalled connection with no other stream is never pooled
                  //   with its backlog; close() fires the disconnect hook
                  if ($stalled && $Session->opened === 0) {
                     $Connection->close();
                  }
                  else {
                     $this->Pool->release($Connection);
                  }
               }
            }
         }

         // @ Feed queued requests into the stream just given back: no other event may come
         $this->promote();
         $this->limit();
         if (($this->flags & self::FLAG_STEPPING) !== 0) {
            $this->signal();
         }

         // ? Stop the loop when no pending work remains
         $this->halt();
      };

      // ! Held on the Request so that any later stage can withdraw them
      if ($deadline !== null) {
         $Request->timers[] = $this->Event->defer($deadline, $Timeout);
      }
      if ($monotonicDeadline !== null) {
         $Request->timers[] = $this->Event->defer($monotonicDeadline, $Timeout);
      }
   }

   /**
    * Withdraw the response deadline armed for a request.
    *
    * Safe on already-fired IDs and on a request that was never watched.
    *
    * @param Request $Request The re-dispatched or concluding request.
    *
    * @return void
    */
   private function unwatch (Request $Request): void
   {
      if ($Request->Stream !== null) {
         if ($Request->Stream->idleTimer !== 0) {
            $this->Event->cancel($Request->Stream->idleTimer);
            $Request->Stream->idleTimer = 0;
         }
         $Request->Stream->idleDeadline = 0;
         $Request->Stream->idleRemaining = 0;
         if ($Request->Stream->resumeTimer !== 0) {
            $this->Event->cancel($Request->Stream->resumeTimer);
            $Request->Stream->resumeTimer = 0;
         }
      }

      // ?
      if ($Request->timers === []) {
         return;
      }

      // @ cancel() is O(1) per ID and IDs are never reused
      foreach ($Request->timers as $timerID) {
         $this->Event->cancel($timerID);
      }

      $Request->timers = [];
   }

   /**
    * Arm or refresh the per-request idle peer timeout (monotonic clock).
    * Never armed while `$Sink` or `$Source` is running (`idlePaused`), while
    * HTTP/1.1 reading is paused on backpressure, or once the peer finished.
    *
    * @param Request $Request
    * @param bool $resume When `true`, resumes the remaining budget captured on `pause()`
    *   instead of resetting a fresh full `$idleTimeout` (used when `$Source` yields `''`).
    */
   private function arm (Request $Request, bool $resume = false): void
   {
      $Stream = $Request->Stream;
      if ($Stream === null) {
         return;
      }

      if ($Stream->idleTimer !== 0) {
         $this->Event->cancel($Stream->idleTimer);
         $Stream->idleTimer = 0;
      }
      if ($resume === false) {
         $Stream->idleRemaining = 0;
      }

      $idle = $Stream->idleTimeout;
      if (
         $idle === null
         || $idle <= 0.0
         || $Request->completed
         || $Request->cancelled
         || $Stream->eofPending
         || $Stream->idlePaused
         || $Stream->paused
      ) {
         $Stream->idleDeadline = 0;
         return;
      }

      // ? On HTTP/2, if the stream receive window is exhausted while awaiting `$Sink`,
      //   the peer cannot send — do not blame peer silence
      if ($Stream->streamId > 0) {
         $Session = $this->Sessions[$Stream->socketId] ?? null;
         $H2Stream = $Session?->Streams[$Stream->streamId] ?? null;
         if ($H2Stream !== null && $H2Stream->streaming && $H2Stream->supply <= 0) {
            $Stream->idleDeadline = 0;
            return;
         }
      }

      $now = (int) hrtime(true);
      if ($resume && $Stream->idleRemaining > 0) {
         $span = $Stream->idleRemaining;
         $Stream->idleRemaining = 0;
         $deadline = $span < PHP_INT_MAX - $now ? $now + $span : PHP_INT_MAX;
      }
      else {
         $span = $idle * 1_000_000_000;
         $deadline = $span < PHP_INT_MAX - $now ? $now + (int) $span : PHP_INT_MAX;
      }

      $Stream->idleDeadline = $deadline;
      $Stream->idleTimer = $this->Event->defer($deadline, function () use ($Request): void {
         $this->elapse($Request);
      });
   }

   /**
    * Handle an expired per-request idle peer timer.
    */
   private function elapse (Request $Request): void
   {
      $Stream = $Request->Stream;
      if ($Stream !== null) {
         $Stream->idleTimer = 0;
         $Stream->idleDeadline = 0;
         $Stream->idleRemaining = 0;
      }
      if (
         $Request->completed
         || $Request->cancelled
         || ($Stream !== null && ($Stream->idlePaused || $Stream->paused || $Stream->eofPending))
      ) {
         return;
      }

      $this->terminate($Request, keepHead: false, status: 'Timeout');
   }

   /**
    * Pause the per-request idle peer timer while `$Sink` or `$Source` runs.
    */
   private function pause (Request $Request): void
   {
      $Stream = $Request->Stream;
      if ($Stream === null) {
         return;
      }

      $Stream->idlePaused = true;
      if ($Stream->idleTimer !== 0) {
         $this->Event->cancel($Stream->idleTimer);
         $Stream->idleTimer = 0;
         if ($Stream->idleDeadline > 0) {
            $Stream->idleRemaining = max(1, $Stream->idleDeadline - (int) hrtime(true));
         }
         $Stream->idleDeadline = 0;
      }
   }

   /**
    * Open an HTTP/2 stream for a Request on a negotiated Session.
    *
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    * @param Request $Request The request to submit.
    *
    * @return int The allocated stream ID, or 0 when the Session cannot open. With an ID the request
    *    was consumed: it is in flight, or it ended with its connection (`confirm()`).
    */
   private function submit (Session $Session, Connection $Connection, Request $Request): int
   {
      // !
      $scheme = $this->secure !== null ? 'https' : 'http';
      $host = $this->host ?? '127.0.0.1';
      $port = $this->port ?? 80;
      $default = $scheme === 'https' ? 443 : 80;
      $authority = $port === $default ? $host : "{$host}:{$port}";

      // @ Keep per-connection limits in sync when caller adjusts knobs between pooled calls
      $Session->limit = $this->maxResponseBytes;
      $Session->wireLimit = $this->maxWireBytes;
      $Session->quota = $this->maxControlBytes;

      // @ Open the stream (HEADERS[+DATA] queued into the Session outbox)
      $Stream = $Request->Stream;
      $stream = $Session->open(
         $Request->method,
         $scheme,
         $authority,
         $Request->URI,
         $Request->headers,
         $Request->Body->raw,
         streaming: $Stream?->Sink !== null,
         source: $Stream?->Source !== null,
         queued: strlen($Connection->output),
         tracked: $Stream !== null,
         abortEarly: $this->abortEarly
      );

      // ? No capacity / closing Session
      if ($stream === 0) {
         return 0;
      }

      if ($Stream !== null) {
         $Stream->socketId = $Connection->id;
         $Stream->streamId = $stream;
      }

      $this->pendingStreams[$Connection->id][$stream] = $Request;
      // ?
      if ($this->confirm($Request, $Connection) === false) {
         return $stream;
      }

      $Request->Response->address = $Connection->address;
      $Request->sentAt = microtime(true);

      // @ Every dispatch arms its own response deadline (and idle timer if configured)
      $this->watch($Request);
      if ($Stream !== null) {
         $this->arm($Request);
         if ($Stream->Source !== null && $Stream->sourceEnded === false) {
            $Stream->sourceWaiting = false;
            $this->signal();
         }
      }

      // :
      return $stream;
   }

   /**
    * Ship queued Session frames to the connection output.
    *
    * EVENT_READ stays armed — control frames must flow while reading, or
    * WINDOW_UPDATE exchanges deadlock.
    *
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    *
    * @return void
    */
   private function flush (Session $Session, Connection $Connection): void
   {
      // ? Nothing queued, or nowhere to write it: the request just submitted ended with its connection
      if ($Session->outbox === '' || $Connection->status !== Connection::STATUS_ESTABLISHED) {
         return;
      }

      $Connection->output .= $Session->outbox;
      $Session->outbox = '';

      $this->Event->add($Connection->Socket, $this->Event::EVENT_READ, $Connection);
      $this->Event->add($Connection->Socket, $this->Event::EVENT_WRITE, $Connection);
   }

   /**
    * Dispatch a Request on a pool-acquired Connection (h1 send or h2 stream).
    *
    * @param Request $Request The request to dispatch.
    * @param Connection $Connection A connection acquired from the pool.
    *
    * @return bool False when the connection could not take the request
    * (it was released back / retired) — the caller must queue or dial.
    */
   private function dispatch (Request $Request, Connection $Connection): bool
   {
      // ? The client left its origin, or abandoned it, while it was held here: a retired
      //   connection closed on the way ran a dial of the queue, and that dial waited
      if ($Request->origin !== $this->origin) {
         $this->Pool->release($Connection);
         $this->fail($Request);

         // : The request was consumed (failed) — nothing left to queue
         return true;
      }

      // ? Dialed for a previous origin: it came to the pool while a signal handler was moving the
      //   client, after the pool of that origin was emptied
      if ($Connection->origin !== $Request->origin) {
         // @ close() fires the disconnect hook: pool drop
         $Connection->close();

         return false;
      }

      // ? Guard screening, IP vetting & `$Veto` on pooled connection reuse without re-resolving DNS
      $Guard = $this->Guard;
      if ($Guard !== null) {
         $guardHost = $this->host ?? '';
         $guardPort = (int) ($this->port ?? 0);
         $guardSecure = $this->secure !== null;
         $Reason = $Guard->screen($guardHost, $guardPort, $guardSecure);
         if ($Reason !== null) {
            $this->Pool->release($Connection);
            $this->refuse($Request, $Reason, redirect: $Request->redirectCount > 0);

            return true;
         }
         $peer = $Connection->address;
         [$Reason, $vetted, $public] = $Guard->vet($peer !== '' ? [$peer] : [], $Request->tainted);
         if ($Reason !== null) {
            $this->Pool->release($Connection);
            $this->refuse($Request, $Reason, redirect: $Request->redirectCount > 0);

            return true;
         }
         if ($Guard->Veto !== null) {
            $Hop = $this->build(
               $Request,
               Guard::normalize($guardHost),
               $guardPort,
               $guardSecure,
               $Request->URI,
               $Request->method,
               $Request->redirectCode,
               $Request->redirectCount,
               $Request->redirectSame,
               $vetted,
               $public
            );
            $approved = $Guard->approve($Hop);
            if ($Request->origin !== $this->origin) {
               if ($Connection->origin !== $this->origin) {
                  $Connection->close();
               }
               else if ($Connection->status === Connection::STATUS_ESTABLISHED) {
                  $this->Pool->release($Connection);
               }
               if ($Request->cancelled === false && $Request->completed === false) {
                  $this->fail($Request);
               }

               return true;
            }
            if ($Request->cancelled || $Request->completed) {
               if ($Connection->origin !== $this->origin) {
                  $Connection->close();
               }
               else if ($Connection->status === Connection::STATUS_ESTABLISHED) {
                  $this->Pool->release($Connection);
               }

               return true;
            }
            if ($Connection->status !== Connection::STATUS_ESTABLISHED) {
               return false;
            }
            if ($approved === false || $this->Guard !== $Guard) {
               $this->Pool->release($Connection);
               $this->refuse($Request, Reasons::Redirect, redirect: true);

               return true;
            }
         }
      }

      $Session = $this->Sessions[$Connection->id] ?? null;

      // ?: HTTP/1.1 — one request per connection
      if ($Session === null) {
         if ($this->requireHTTP2) {
            $Connection->close();

            return false;
         }
         $Request->reused = true;
         $this->send($Request, $Connection);

         return true;
      }

      // @ HTTP/2 — one stream on the multiplexed Session
      try {
         $stream = $this->submit($Session, $Connection, $Request);
      }
      catch (Throwable $Throwable) {
         $this->Pool->release($Connection);
         $Request->connectionState = 'idle';
         $Request->completed = true;
         $this->unwatch($Request);
         $this->detach($Request);

         throw $Throwable;
      }
      if ($stream !== 0) {
         $this->flush($Session, $Connection);

         return true;
      }

      // ? The Session cannot open new streams (GOAWAY / connection error)
      if ($Session->closing || $Session->error !== null) {
         // ! Retire it: cap to the in-flight count so acquire() skips it
         $this->Pool->cap($Connection, max(1, $Session->opened));

         if ($Session->opened === 0) {
            // @ close() fires the disconnect hook: pool drop
            $Connection->close();
         }
         else {
            $this->Pool->release($Connection);
         }

         return false;
      }

      // ? Stream capacity race (pool bookkeeping ahead of the Session) —
      //   release and let the caller queue for a later promotion
      if ($Session->capacity <= 0) {
         $this->Pool->release($Connection);

         return false;
      }

      // ? A healthy Session with spare capacity refusing a stream is a
      //   PERMANENT per-request failure (header list beyond the peer's
      //   cap) — requeueing would loop forever; fail the request instead
      $this->Pool->release($Connection);

      $Request->Response->code = 0;
      $Request->Response->status = 'Request Header Fields Too Large';
      $Request->completed = true;
      $this->unwatch($Request);
      $Request->connectionState = 'idle';
      $this->detach($Request);

      // : The request was consumed (failed) — nothing left to queue
      return true;
   }

   /**
    * Consume inbound bytes on an HTTP/2 connection and route completions.
    *
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    * @param int $socketId The connection socket ID.
    *
    * @return void
    */
   private function receive (Session $Session, Connection $Connection, int $socketId): void
   {
      // !
      $input = $Connection->input;
      $bytes = strlen($input);
      if ($bytes > 0) {
         $this->bytesReceived += $bytes;
      }

      // @ Confirm streams whose DATA already left the transport output before
      //   feeding new frames (prevents a large sibling from starving a completed stream)
      $backlog = strlen($Connection->output);
      $uploaded = $Session->confirm($backlog);

      // @ Feed the engine — the transport backlog bounds the peer-induced debt
      $ok = $Session->feed($input, $backlog);

      // @ Sync the pool stream capacity with the (possibly updated) peer SETTINGS
      $this->Pool->cap($Connection, max(1, $Session->capacity + $Session->opened));

      // @ Route live streaming updates (headers, chunks, send-window credit)
      $wake = false;
      if ($uploaded !== [] && ($this->Streams !== [] || $this->idleTracked > 0)) {
         foreach ($uploaded as $stream => $_) {
            $Pending = $this->pendingStreams[$socketId][$stream] ?? null;
            if ($Pending === null || $Pending->Stream === null || $Pending->completed) {
               continue;
            }
            $PStream = $Pending->Stream;
            $this->arm($Pending);
            if ($PStream->Source !== null && $PStream->sourceEnded === false && $PStream->discarding === false) {
               $PStream->sourceWaiting = false;
               $wake = true;
            }
         }
      }

      if ($Session->updated !== [] || $Session->credited !== [] || $Session->progressed !== []) {
         $events = $Session->collect();

         if ($events['progressed'] !== []) {
            foreach ($events['progressed'] as $stream => $_) {
               $Request = $this->pendingStreams[$socketId][$stream] ?? null;
               if ($Request !== null && $Request->Stream !== null && $Request->completed === false) {
                  $this->arm($Request);
               }
            }
         }

         if ($events['updated'] !== []) {
            foreach ($events['updated'] as $stream => $_) {
               $Request = $this->pendingStreams[$socketId][$stream] ?? null;
               $H2Stream = $Session->Streams[$stream] ?? null;
               if ($Request === null || $H2Stream === null || $Request->Stream === null) {
                  continue;
               }

               $ReqStream = $Request->Stream;
               if ($H2Stream->headed && $ReqStream->headed === false) {
                  $Response = $Request->Response;
                  $Response->protocol = 'HTTP/2';
                  $Response->code = $H2Stream->code;
                  $Response->status = '';
                  $Response->address = $Connection->address;
                  $Response->closeConnection = false;
                  $Response->Header->define($H2Stream->head);
                  $Response->Header->build();
                  $Response->Body->raw = '';
                  $Response->Body->waiting = true;
                  $ReqStream->headed = true;
                  if (($this->flags & self::FLAG_STEPPING) !== 0) {
                     $wake = true;
                  }

                  $Refusal = $this->screen($Request, $Connection, closing: $Session->closing);
                  if ($Connection->origin !== $this->origin) {
                     $Session->reset($stream, Errors::Cancel);
                     unset($Session->done[$stream], $this->pendingStreams[$socketId][$stream]);
                     if (($this->pendingStreams[$socketId] ?? []) === []) {
                        unset($this->pendingStreams[$socketId]);
                     }
                     $this->Pool->release($Connection);
                     $this->fail($Request);
                     continue;
                  }
                  if ($Request->cancelled || $Request->completed) {
                     continue;
                  }
                  if ($Refusal !== null) {
                     $status = $Refusal->describe(redirect: true);
                     $Response->refusal = $Refusal;
                     $Response->status = $status;
                     $Session->reset($stream, Errors::Cancel, $status);
                     continue;
                  }
               }

               if ($ReqStream->discarding) {
                  $H2Stream->discarding = true;
                  // ? Fail fast if a discarded response declares content-length past maxResponseBytes
                  if (
                     $this->maxResponseBytes > 0
                     && $H2Stream->length !== null
                     && $H2Stream->headless === false
                     && $H2Stream->code !== 204
                     && $H2Stream->code !== 304
                     && $H2Stream->headBytes + $H2Stream->length > $this->maxResponseBytes
                  ) {
                     $Session->reset($stream, Errors::Cancel, 'Response Too Large');
                     continue;
                  }
                  // @ Followed 3xx / retryOn body never reaches `$Sink`: drop & keep flow control moving
                  if ($H2Stream->chunks !== []) {
                     $dropped = 0;
                     foreach ($H2Stream->chunks as $chunk) {
                        $dropped += strlen($chunk);
                     }
                     $H2Stream->chunks = [];
                     if (
                        $this->maxResponseBytes > 0
                        && $H2Stream->headBytes + $H2Stream->received > $this->maxResponseBytes
                     ) {
                        $Session->reset($stream, Errors::Cancel, 'Response Too Large');
                        continue;
                     }
                     if ($Session->acknowledge($stream, $dropped, strlen($Connection->output)) === false) {
                        $ok = false;
                        break;
                     }
                  }
                  $this->arm($Request);
                  continue;
               }

               $hadChunks = $H2Stream->chunks !== [];
               if ($hadChunks) {
                  foreach ($H2Stream->chunks as $chunk) {
                     $len = strlen($chunk);
                     $ReqStream->chunks[] = $chunk;
                     $ReqStream->undelivered += $len;
                     $Request->Response->Body->downloaded += $len;
                  }
                  $H2Stream->chunks = [];
                  if ($ReqStream->paused === false) {
                     $wake = true;
                  }
               }
               if ($ReqStream->Source !== null && $ReqStream->sourceEnded === false) {
                  if ($H2Stream->ended === false || $hadChunks) {
                     $ReqStream->sourceWaiting = false;
                  }
                  $wake = true;
               }
               $this->arm($Request);
            }
         }

         if ($events['credited'] !== []) {
            foreach ($events['credited'] as $stream => $_) {
               $Request = $this->pendingStreams[$socketId][$stream] ?? null;
               $H2Stream = $Session->Streams[$stream] ?? null;
               if ($Request === null || $Request->Stream === null || $H2Stream === null) {
                  continue;
               }
               $ReqStream = $Request->Stream;
               if (
                  $ReqStream->Source !== null
                  && $ReqStream->sourceEnded === false
                  && $ReqStream->sourceWaiting === false
                  && $ReqStream->discarding === false
                  && $H2Stream->remaining === 0
                  && (
                     ($Session->window > 0 && $H2Stream->window > 0)
                     || ($ReqStream->sourceDeclared !== null && $ReqStream->sourceSent === $ReqStream->sourceDeclared)
                  )
               ) {
                  $wake = true;
               }
            }
         }
      }

      // @ Route completed exchanges
      if ($Session->done !== []) {
         if ($this->harvest($Session, $Connection, $socketId) || ($this->flags & self::FLAG_STEPPING) !== 0) {
            $wake = true;
         }
      }

      // @ Ship control frames / drained request-body backlog
      $this->flush($Session, $Connection);

      // @ Best-effort immediate non-blocking write when no open stream remains
      //   (e.g. RST_STREAM(NO_ERROR) after an early 413/3xx) so frames leave
      //   before halt() stops the loop
      if (
         $ok
         && $Session->opened === 0
         && $Connection->output !== ''
         && $Connection->status === Connection::STATUS_ESTABLISHED
         && $Connection->sending === false
      ) {
         $Connection->writing($Connection->Socket);
      }

      // ? Connection error — the GOAWAY was flushed above (best-effort)
      if ($ok === false) {
         if ($Session->quota > 0 && $Session->debt > $Session->quota) {
            $this->Logger->log(
               warning: "HTTP/2 peer control flood ({$Session->debt} bytes of answers owed): connection closed@\\;"
            );
         }

         // @ close() fires the disconnect hook: it fails the remaining
         //   pendingStreams, drops from the pool, promotes and halts
         $Connection->close();
         if ($wake) {
            $this->signal();
         }
         // ? Closed already, while the answers above held the loop
         $this->halt();

         return;
      }

      if ($wake) {
         $this->signal();
      }
      else {
         // @ Feed queued requests into any freed capacity
         $this->promote();
      }

      // ? Stop the loop when no pending work remains
      $this->halt();
   }

   /**
    * Drain `$Session->done` completion records and route each to `conclude()`.
    *
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    * @param int $socketId The connection socket ID.
    *
    * @return bool `true` when any concluded stream still needs `service()` delivery.
    */
   private function harvest (Session $Session, Connection $Connection, int $socketId): bool
   {
      if ($Session->done === []) {
         return false;
      }

      $done = $Session->done;
      $Session->done = [];
      $wake = false;

      // ! Held: a request that goes out again is in no pending map until it is placed. The caller halts afterwards
      try {
         $this->placing++;
         foreach ($done as $stream => $record) {
            $Request = $this->pendingStreams[$socketId][$stream] ?? null;
            if ($Request === null) {
               continue;
            }

            unset($this->pendingStreams[$socketId][$stream]);
            if (($this->pendingStreams[$socketId] ?? []) === []) {
               unset($this->pendingStreams[$socketId]);
            }

            if ($this->conclude($Request, $record, $Session, $Connection)) {
               $wake = true;
            }
         }
      }
      finally {
         $this->placing--;
      }

      // :
      return $wake;
   }

   /**
    * Conclude one HTTP/2 exchange: populate the Response, handle redirects
    * and retryable stream errors, release the pool stream.
    *
    * @param Request $Request The concluded request.
    * @param array{stream:int,code:int,headerRaw:string,body:string,trailers:array<string,string|array<int,string>>,error:null|Errors,retryable:bool,status:null|string,chunks?:array<int,string>} $record
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    * @param bool $closed Whether the transport connection is already closed (peer EOF).
    *
    * @return bool `true` when queued streaming chunks still need `service()` delivery.
    */
   private function conclude (
      Request $Request,
      array $record,
      Session $Session,
      Connection $Connection,
      bool $closed = false
   ): bool
   {
      $Response = $Request->Response;
      $Stream = $Request->Stream;

      // # Stream error
      if ($record['error'] !== null) {
         if ($closed === false) {
            $this->Pool->release($Connection);
         }

         // ! A stream the server refused (REFUSED_STREAM / past a GOAWAY point)
         //   was provably never processed — transparently re-dispatch it once,
         //   any method, without consuming maxRetries. Never replays a stream
         //   whose `$Source` was already read or whose `$Sink` received data.
         // ? A connection error found HERE proves nothing about what the server
         //   did with the request: only an idempotent method goes out again
         if (
            $record['retryable']
            && $Request->replayed === false
            && ($Stream === null || (($Stream->Source === null || $Stream->sourceRead === false) && $Stream->delivered === false))
            && (
               $record['error'] === Errors::RefusedStream
               || in_array(strtoupper($Request->method), self::IDEMPOTENT, true)
            )
         ) {
            $Request->replayed = true;
            $Request->Response->reset();
            $Request->connectionState = 'waiting';
            $Request->completed = false;
            $Request->headBytes = 0;
            $Stream?->clear();

            if ($this->replay($Request)) {
               return false;
            }
         }

         // ! A local cancel names its own failure — the response cap reports
         //   'Response Too Large' (deterministic, never retried), not the
         //   RST_STREAM code it sent; preserve any Guard refusal or cancel status
         $Response->code = 0;
         if (($Response->refusal === null || $Response->status === '') && $Request->cancelled === false) {
            $Response->status = $record['status'] ?? "HTTP/2 Stream Error: {$record['error']->name}";
         }
         $Request->completed = true;
         $this->unwatch($Request);
         $Request->connectionState = 'idle';
         $this->detach($Request);
         if ($Stream !== null) {
            $Stream->chunks = [];
            $Stream->undelivered = 0;
            $Stream->pendingTrailers = [];
            $Stream->sourceEnded = true;
            $Stream->socketId = 0;
            $Stream->streamId = 0;
         }

         return false;
      }

      // # Response
      $hasSink = $Stream !== null && $Stream->Sink !== null;
      if ($Stream === null || $Stream->headed === false) {
         $Response->protocol = 'HTTP/2';
         $Response->code = $record['code'];
         $Response->status = ''; // h2 has no reason-phrase
         $Response->address = $Connection->address;
         $Response->closeConnection = false;
         $Response->Header->define($record['headerRaw']);
         $Response->Header->build();

         if ($hasSink) {
            $Stream->headed = true;
            $Refusal = $this->screen($Request, $Connection, closing: $closed || $Session->closing);
            if ($Connection->origin !== $this->origin) {
               if ($closed === false) {
                  $this->Pool->release($Connection);
               }
               $this->fail($Request);

               return false;
            }
            if ($Request->cancelled || $Request->completed) {
               if ($closed === false) {
                  $this->Pool->release($Connection);
               }

               return false;
            }
            if ($Refusal !== null) {
               if ($closed === false) {
                  $this->Pool->release($Connection);
               }
               $Response->code = 0;
               $Response->refusal = $Refusal;
               $Response->status = $Refusal->describe(redirect: true);
               $Request->completed = true;
               $this->unwatch($Request);
               $Request->connectionState = 'idle';
               $this->detach($Request);
               $Stream->chunks = [];
               $Stream->undelivered = 0;
               $Stream->sourceEnded = true;
               $Stream->socketId = 0;
               $Stream->streamId = 0;

               return false;
            }
         }
      }

      if ($hasSink && $Stream->discarding === false) {
         if (isSet($record['chunks'])) {
            foreach ($record['chunks'] as $chunk) {
               $len = strlen($chunk);
               $Stream->chunks[] = $chunk;
               $Stream->undelivered += $len;
               $Response->Body->downloaded += $len;
            }
         }
         $Response->Body->raw = '';
         $Response->Body->length = $Response->Body->downloaded;
      }
      else {
         $Response->Body->raw = ($Stream !== null && $Stream->discarding) ? '' : $record['body'];
         $Response->Body->length = strlen($record['body']);
         $Response->Body->downloaded = $Response->Body->length;
         $Response->Body->waiting = false;
      }

      // # Redirect — the same decision point as the HTTP/1.1 path
      $target = $this->redirect($Request, $Connection, closing: $closed || $Session->closing);
      // ? The redirect policy configured another origin, or aborted, with this request in no
      //   pending map: it ends here, as the others did there
      if ($Connection->origin !== $this->origin) {
         if ($closed === false) {
            $this->Pool->release($Connection);
         }
         $this->fail($Request);

         return false;
      }
      if ($Request->cancelled || $Request->completed) {
         if ($closed === false) {
            $this->Pool->release($Connection);
         }

         return false;
      }
      if ($target instanceof Reasons) {
         // ? Refused, past the hop cap or a downgrade: the request fails loudly
         $Response->code = 0;
         $Response->refusal = $target;
         $Response->status = $target->describe(redirect: true);
         if ($Stream !== null) {
            $Stream->chunks = [];
            $Stream->undelivered = 0;
         }
      }
      else if ($target !== null) {
         if ($closed === false && $Session->closing === false && $target['same']) {
            // @ Same origin: a NEW stream on the same Session (the finished
            //   stream and the new one cancel out in the pool accounting)
            $Response->reset();
            $Request->connectionState = 'waiting';
            $Request->headBytes = 0;
            $Stream?->clear();

            if ($this->submit($Session, $Connection, $Request) !== 0) {
               return false;
            }
         }

         // @ Cross-origin (or closed / no capacity): finish here — the sync
         //   follow() loop reconfigures and re-dials
         $Request->connectionState = 'redirect';
         $Request->redirectTarget = $target;
         if ($closed === false) {
            $this->Pool->release($Connection);
         }
         $Request->completed = true;
         $this->unwatch($Request);
         unset($this->Streams[spl_object_id($Request)]);
         if ($Stream !== null) {
            $Stream->chunks = [];
            $Stream->undelivered = 0;
            $Stream->socketId = 0;
            $Stream->streamId = 0;
         }

         return false;
      }

      // # Completion
      if ($closed === false) {
         $this->Pool->release($Connection);
      }

      if ($Stream !== null) {
         $Stream->socketId = 0;
         $Stream->streamId = 0;
         $Stream->sourceEnded = true;
      }

      if ($hasSink && $Stream->discarding === false && ($Stream->chunks !== [] || $Stream->inSink || $Stream->paused)) {
         if ($record['trailers'] !== []) {
            $Stream->pendingTrailers = $record['trailers'];
         }
         $Response->Body->waiting = true;
         $Stream->eofPending = true;
         $this->unwatch($Request);

         return true;
      }

      if ($record['trailers'] !== [] && $Response->code > 0) {
         $Response->attach($record['trailers']);
      }
      $Response->Body->waiting = false;
      $Request->completed = true;
      $this->unwatch($Request);
      $Request->connectionState = 'idle';
      $this->detach($Request);

      return false;
   }

   /**
    * Finalize a completed HTTP/1.1 response: decide redirects, deliver or
    * release/close the connection, and advance queued work.
    *
    * Called once the response is complete AND any upload that had to finish
    * first has either written its last byte to the socket, been aborted, or
    * ended with a peer close (`$closed = true`).
    *
    * @param Request $Request The completed HTTP/1.1 request.
    * @param Connection $Connection The transport connection.
    * @param int $socketId The connection socket ID.
    * @param int $receivedNS Monotonic completion timestamp.
    * @param bool $closed Whether the transport connection is already closed (peer EOF).
    *
    * @return void
    */
   private function finalize (
      Request $Request,
      Connection $Connection,
      int $socketId,
      int $receivedNS,
      bool $closed = false
   ): void
   {
      $Socket = $Connection->Socket;
      $Stream = $Request->Stream;
      $hasSink = $Stream !== null && $Stream->Sink !== null && $Stream->discarding === false;

      if ($closed) {
         $Request->Response->closeConnection = true;
      }

      // @ Response complete — a redirect is decided once, before anything
      //   about the Request moves (M3)
      $target = $this->redirect($Request, $Connection, $Request->Response->closeConnection);
      if ($Request->cancelled || $Request->completed) {
         return;
      }

      // ? Refused, past the hop cap or a downgrade: the request fails loudly
      if ($target instanceof Reasons) {
         $this->reject($Request, $Connection, $socketId, $target->describe(redirect: true), $receivedNS, $target);
         return;
      }

      if ($target !== null) {
         $Request->pendingBuffer = '';
         $Request->Decoder = new Decoder_;

         if ($closed === false && $target['same'] && $Request->Response->closeConnection === false) {
            // @ Same origin + keep-alive: reuse the connection
            $Request->Response->reset();
            $Request->connectionState = 'waiting';
            // ! Each redirect leg gets its own maxResponseBytes budget
            $Request->bytesReceived = 0;
            $Request->headBytes = 0;
            $Request->interims = 0;
            $Request->Stream?->clear();

            $this->send($Request, $Connection, held: true);
         }
         else {
            // @ Another connection: the sync follow() loop re-dials. halt()
            //   (not a bare destroy) keeps batch siblings and scheduled
            //   retries alive.
            $Request->connectionState = 'redirect';
            $Request->redirectTarget = $target;
            $Request->completed = true;
            $this->unwatch($Request);
            unset($this->pendingRequests[$socketId], $this->Streams[spl_object_id($Request)]);
            if ($Stream !== null) {
               $Stream->socketId = 0;
               $Stream->sourceEnded = true;
            }
            if ($closed === false) {
               $Connection->close();
               $this->halt();
            }
         }

         return;
      }

      // @ Response complete — branch by mode
      if ($this->eventDriven) {
         // @ Event-driven: fire hook, reuse connection
         $Request->connectionState = 'idle';
         $this->deliver($Request, $receivedNS);
         $next = $this->take($Request->Response->closeConnection === false);
         // ! Before the check below: of the origin it finds, even when a signal handler configures
         //   another one right after it
         $host = $this->host;
         $port = $this->port;

         // ? Nothing to send, or not on this connection: it closes, was closed by the
         //   callback, or belongs to a previous origin
         if (
            $next === null
            || $closed
            || $Request->Response->closeConnection
            || $Connection->origin !== $this->origin
            || $Connection->status !== Connection::STATUS_ESTABLISHED
         ) {
            if ($closed) {
               unset($this->pendingRequests[$socketId]);
            }
            $this->advance($Request, $Connection, $next, $receivedNS);
         }
         // @ Auto-send the request prepared, by the callback or before it
         else {
            // ? Guard screening, IP vetting & `$Veto` before reusing the keep-alive socket
            $Guard = $this->Guard;
            if ($Guard !== null) {
               $guardHost = $host ?? '';
               $guardPort = (int) ($port ?? 0);
               $guardSecure = $this->secure !== null;
               $Refusal = $Guard->screen($guardHost, $guardPort, $guardSecure);
               if ($Refusal === null) {
                  $peer = $Connection->address;
                  [$Refusal, $vetted, $public] = $Guard->vet($peer !== '' ? [$peer] : [], false);
                  if ($Refusal === null && $Guard->Veto !== null) {
                     $normHost = Guard::normalize($guardHost);
                     $Hop = new Hop(
                        host: $normHost,
                        port: $guardPort,
                        secure: $guardSecure,
                        URI: $next->URI,
                        method: $next->method,
                        code: 0,
                        hop: 0,
                        same: true,
                        originHost: $normHost,
                        originPort: $guardPort,
                        originSecure: $guardSecure,
                        addresses: $vetted,
                        public: $public
                     );
                     $approved = $Guard->approve($Hop);
                     if (
                        $Connection->origin !== $this->origin
                        || $Connection->status !== Connection::STATUS_ESTABLISHED // @phpstan-ignore notIdentical.alwaysFalse ($Veto callback may close $Connection)
                     ) {
                        unset($this->pendingRequests[$socketId]);
                        $Connection->close();
                        $this->halt();
                        return;
                     }
                     if ($approved === false || $this->Guard !== $Guard) {
                        $Refusal = Reasons::Redirect;
                     }
                  }
               }

               if ($Refusal !== null) {
                  unset($this->pendingRequests[$socketId]);
                  $this->flags &= ~self::FLAG_FRESH;
                  $Refused = $this->copy($next);
                  $Refused->Response->code = 0;
                  $Refused->Response->refusal = $Refusal;
                  $Refused->Response->status = $Refusal->describe();
                  $Refused->connectionState = 'idle';
                  $Refused->completed = true;

                  try {
                     $this->deliver($Refused, $receivedNS);
                     $Follow = $this->take(false);
                     if ($Follow !== null) {
                        $this->move($Follow, $receivedNS);
                     }
                  }
                  finally {
                     $Connection->close();
                     $this->halt();
                  }
                  return;
               }
            }

            // @ Reuse the memoized encoding — valid only for this very
            //   Request at the origin its bytes were built for
            $memo = $this->recall($next);

            // ? The response callback receives this same mutable Request.
            //   Revalidate after it returns and before consuming the queued
            //   request or changing transport (`recall()` did it for a memo).
            if ($memo === null && Request::check($next->method, $next->URI, $next->protocol) === false) {
               throw new InvalidArgumentException('Invalid HTTP client request-line.');
            }

            // ! Whether a connection was given this very Request before
            $repeated = $next->reused;
            $next->reused = true;

            // @ Reuse the Request of this connection when the same one is asked for (avoid
            //   allocation): what it holds is what a 100 Continue or a followed 307/308 sends
            if (
               $next->method === $Request->method
               && $next->URI === $Request->URI
               && $next->Header->fields === $Request->Header->fields
               && $next->Body->raw === $Request->Body->raw
            ) {
               $Pending = $Request;
               $Pending->pendingBuffer = '';
               $Pending->connectionState = 'waiting';
               $Pending->completed = false;
               $Pending->bytesReceived = 0;
               $Pending->headBytes = 0;
               $Pending->interims = 0;
               // ! A new logical request on the same object: its redirect
               //   budget starts over and prior trailers never leak onto a failed leg
               $Pending->redirectCount = 0;
               $Pending->redirectCode = 0;
               $Pending->redirectSame = true;
               $Pending->tainted = false;
               $Pending->Response->refusal = null;
               $Pending->Response->address = $Connection->address;
               $Pending->Response->attach([]);
               // @ Skip Response->reset() — a memo hit skips repopulation,
               // so Response retains correct data from previous cycle
               // $Request stays in pendingRequests[$socketId]
            }
            else {
               // ? The cached Request another connection already keeps its answer in: this
               //   one gets its own, and only the encoded bytes are shared
               $Pending = $repeated ? $this->copy($next) : $next;
               $this->pendingRequests[$socketId] = $Pending;
            }

            // ? Closed by a signal handler since the check above, which found no request here
            if ($Connection->status !== Connection::STATUS_ESTABLISHED) { // @phpstan-ignore notIdentical.alwaysFalse (a signal handler runs between any two steps)
               unset($this->pendingRequests[$socketId]);
               $Pending->connectionState = 'idle';
               $Pending->completed = true;
               $this->advance($Request, $Connection, $next, $receivedNS);
               return;
            }

            if ($memo !== null) {
               $Connection->output = $memo;
            }
            else {
               $headerRaw = $next->Header->build();
               $length = null;

               // @ Detect Expect: 100-continue — send headers only, defer body
               if (
                  strcasecmp(trim((string) $next->Header->get('Expect'), " \t"), '100-continue') === 0
                  && $next->Body->raw !== ''
               ) {
                  $Connection->output = $this->Encoder::encode(
                     $next->method,
                     $next->URI,
                     $next->protocol,
                     $headerRaw,
                     host: $host ?? '127.0.0.1',
                     port: $port ?? 80,
                     length: $length
                  );
                  $Pending->connectionState = 'waiting-100-continue';
               }
               else {
                  $Connection->output = $this->Encoder::encode(
                     $next->method,
                     $next->URI,
                     $next->protocol,
                     $headerRaw,
                     $next->Body->raw,
                     $host ?? '127.0.0.1',
                     port: $port ?? 80,
                     length: $length
                  );

                  // ? Only the cached Request comes back, and only one that did is worth
                  //   remembering: targets in rotation never pay for it
                  if ($repeated && $next === $this->cachedRequest) {
                     $this->remember($next, $Connection->output, $host, $port);
                  }
               }
            }

            // ! Keep EVENT_READ armed alongside EVENT_WRITE so an early final
            //   response (e.g. 413 on a reused keep-alive connection) is read immediately
            $this->Event->add($Socket, $this->Event::EVENT_READ, $Connection);
            $this->Event->add($Socket, $this->Event::EVENT_WRITE, $Connection);
         }

         return;
      }

      // @ Sync/batch: release or close the HTTP/1.1 connection
      unset($this->pendingRequests[$socketId]);
      $closing = $closed
         || $Request->Response->closeConnection
         || $Connection->output !== ''
         || $Connection->sending
         || ($Stream !== null && $Stream->Source !== null && $Stream->sourceEnded === false);
      if ($Stream !== null) {
         $Stream->socketId = 0;
         $Stream->sourceEnded = true;
      }

      if ($closed === false) {
         if ($closing) {
            // @ close() fires the disconnect hook: pool drop + promote + halt
            $Connection->close();
         }
         else {
            // @ Park the connection idle — it leaves the select sets;
            //   liveness is re-checked at acquire()
            $this->Event->del($Socket, $this->Event::EVENT_WRITE);
            $this->Event->del($Socket, $this->Event::EVENT_READ);
            $this->Pool->release($Connection);
         }
      }

      if ($hasSink && ($Stream->chunks !== [] || $Stream->inSink)) {
         // @ Drain remaining decoded chunks (or let an active suspended `$Sink` return)
         //   before marking `$Request->completed = true`
         $Stream->eofPending = true;
         $this->unwatch($Request);
         if ($closed === false && $Stream->inSink) {
            $this->promote();
         }
         $this->signal();
      }
      else {
         if ($Stream !== null && $Stream->pendingTrailers !== []) {
            $Request->Response->attach($Stream->pendingTrailers);
            $Stream->pendingTrailers = [];
         }
         $Request->Response->Body->waiting = false;
         $Request->completed = true;
         $this->unwatch($Request);
         $Request->connectionState = 'idle';
         $this->detach($Request);

         if ($closed === false) {
            // @ Feed queued requests into the freed capacity
            $this->promote();

            if (($this->flags & self::FLAG_STEPPING) !== 0) {
               $this->signal();
            }

            // ? Stop the loop when no pending work remains
            $this->halt();
         }
      }
   }

   /**
    * Warm the pool up to its configured minimum (lazy, first request only).
    *
    * @return void
    */
   private function warm (): void
   {
      // ? Warm-up runs once per configuration, sync/batch modes only (never
      //   pre-dials a guarded client so every request resolves strictly once
      //   with full `$Request` context and zero speculative pool penalties)
      if (($this->flags & self::FLAG_WARMED) !== 0 || $this->eventDriven || $this->Guard !== null) {
         return;
      }
      $this->flags |= self::FLAG_WARMED;

      // @@ Dial the configured minimum sequentially (blocking TCP+TLS)
      while ($this->Pool->created < $this->Pool->min) {
         $before = $this->Pool->created;
         if ($this->connect() === false || $this->Pool->created === $before) {
            $this->Pool->penalize();
            break;
         }
      }
   }

   /**
    * Feed queued requests into freed pool capacity.
    *
    * @return void
    */
   protected function promote (): void
   {
      // ? Reactor-stack code never dials on an adopted reactor — wake the
      //   owner Fiber: it services the queue between parks (BG-13)
      if ($this->owned === false && Fiber::getCurrent() === null) {
         $this->wake();
         return;
      }

      // ? Nothing queued, or a fatal dial exception is already unwinding drain()
      if ($this->Queue === [] || $this->DialException !== null) {
         return;
      }

      // ! Held: a request taken off the queue is in no pending map until it is placed
      $this->placing++;

      try {
         // @@
         $attempts = 0;
         do {
            $Connection = $this->Pool->acquire();
            // ? Closing a dead connection inside acquire() may have triggered a nested promotion that recorded a fatal dial exception
            if ($this->DialException !== null) { // @phpstan-ignore notIdentical.alwaysFalse (re-entrant close() hooks may set $DialException)
               if ($Connection !== null) {
                  $this->Pool->release($Connection);
               }

               break;
            }
            // ? No capacity — wait for the next release
            if ($Connection === null && $this->Pool->created >= $this->Pool->max) {
               break;
            }

            $starved = ($this->flags & self::FLAG_STARVED) !== 0;
            $Request = array_shift($this->Queue);
            // ? Served meanwhile: closing a dead connection, acquire() ran the
            //   disconnect hook, which promotes too
            if ($Request === null) { // @phpstan-ignore identical.alwaysFalse (re-entrant close() hooks empty the queue)
               if ($Connection !== null) {
                  $this->Pool->release($Connection);
               }

               break;
            }

            if ($Connection !== null) {
               try {
                  if ($this->dispatch($Request, $Connection)) {
                     continue;
                  }
               }
               catch (Throwable $Throwable) {
                  // ? Closing a retired connection inside dispatch() triggered a nested promotion that threw synchronously
                  if (
                     $Request->completed === false
                     && in_array($Request, $this->Queue, true) === false
                     && in_array($Request, $this->pendingRequests, true) === false
                  ) {
                     $tracked = false;
                     // @@
                     foreach ($this->pendingStreams as $Streams) {
                        if (in_array($Request, $Streams, true)) {
                           $tracked = true;
                           break;
                        }
                     }
                     if ($tracked === false) {
                        array_unshift($this->Queue, $Request);
                        if ((($this->flags & self::FLAG_STARVED) !== 0) !== $starved) {
                           $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
                        }
                     }
                  }

                  if (($this->flags & self::FLAG_LOOPING) !== 0) {
                     $this->DialException ??= $Throwable;
                     $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

                     break;
                  }

                  throw $Throwable;
               }
               // ? Closing the retired connection inside dispatch() may have recorded a fatal dial exception
               if ($this->DialException !== null) { // @phpstan-ignore notIdentical.alwaysFalse (re-entrant close() hooks may set $DialException)
                  array_unshift($this->Queue, $Request);
                  if ((($this->flags & self::FLAG_STARVED) !== 0) !== $starved) {
                     $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
                  }

                  break;
               }

               // ? Retired connection / capacity race — put it back; retry
               //   within a bounded number of passes (retired connections
               //   leave the pool, so each pass makes progress)
               $spent = ++$attempts > $this->Pool->max;
               if ($spent === false || $this->Pool->created >= $this->Pool->max) {
                  array_unshift($this->Queue, $Request);
                  // ? Closing the retired connection, dispatch() ran a nested promotion:
                  //   its limit() did not see this request
                  if ((($this->flags & self::FLAG_STARVED) !== 0) !== $starved) {
                     $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
                  }
                  if ($spent) {
                     break;
                  }

                  continue;
               }
               // : No connection takes it, and the pool has room: dialed below, as request() does
            }

            try {
               $dialed = $this->dial($Request);
            }
            catch (Throwable $Throwable) {
               $Request->connectionState = 'idle';
               $Request->completed = true;
               if ($Request->Response->code === 0 && $Request->Response->status === '') {
                  $Request->Response->status = 'Connection Failed';
               }
               $this->unwatch($Request);
               $this->detach($Request);

               if (($this->flags & self::FLAG_LOOPING) !== 0) {
                  $this->DialException ??= $Throwable;
                  $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

                  break;
               }

               throw $Throwable;
            }

            if ($dialed === false) {
               // ? Dial failed — surface the failure and try the next queued
               $Request->Response->code = 0;
               if ($Request->Response->refusal === null && $Request->cancelled === false) {
                  $Request->Response->status = 'Connection Failed';
               }
               $Request->completed = true;
               $this->unwatch($Request);
               $this->detach($Request);
            }
         }
         while ($this->Queue !== [] && $this->DialException === null);
      }
      finally {
         try {
            // ? Asked here too: with a request in flight, a promotion does not pay for the call.
            //   Runs in finally so a synchronous dial() throw also syncs FLAG_STARVED via limit().
            if (($this->flags & self::FLAG_STARVED) !== 0 || ($this->pendingRequests === [] && $this->pendingStreams === [])) {
               $this->limit();
            }
         }
         finally {
            $this->placing--;
         }
      }
   }

   /**
    * Bound the wait of the queued requests.
    *
    * A queued request waits for a request in flight, which has a response window of its
    * own. With nothing in flight, dialing or retrying (an HTTP/2 server that allows no
    * stream), nothing else ends that wait: the queued requests get their response window
    * here, and give it back when something is in flight again.
    *
    * Called after every change of the queue.
    *
    * @return void
    */
   private function limit (): void
   {
      $starved = $this->Queue !== []
         && $this->pendingRequests === []
         && $this->pendingStreams === []
         && $this->Retries === []
         && $this->dialing === 0;

      // ? Only a change arms: a server that keeps sending frames must not renew the windows
      if ($starved === (($this->flags & self::FLAG_STARVED) !== 0)) {
         return;
      }
      if ($starved) {
         $this->flags |= self::FLAG_STARVED;
      }
      else {
         $this->flags &= ~self::FLAG_STARVED;
      }

      // @@
      foreach ($this->Queue as $Request) {
         $this->watch($Request, queued: $starved === false);
      }

      // ? In flight again: the dispatch arms the socket it needs
      if ($starved === false) {
         return;
      }

      // @@ Listen to the idle HTTP/2 connections, which a loop stopped by `halt()` forgot:
      //    only their server can allow a stream again, or close
      foreach ($this->Sessions as $id => $Session) {
         $Connection = $this->Connections->Connections[$id] ?? null;
         if ($Connection !== null) {
            $this->Event->add($Connection->Socket, $this->Event::EVENT_READ, $Connection);
         }
      }
   }

   /**
    * Re-dispatch a request on another connection: a pooled one, a fresh dial, or
    * the queue when the pool is full.
    *
    * `acquire()` and `dispatch()` close the dead and retired connections they meet,
    * and each close runs the disconnect hook, which halts the loop when nothing is
    * pending. The request is in no pending map until it is placed, so it is held here.
    *
    * @param Request $Request The request, already reset for the new attempt.
    * @param null|Connection $Lost The HTTP/1.1 connection it is still registered on, if any: it
    *    leaves it only once it is held here.
    *
    * @return bool False when no connection could be dialed — the caller fails it.
    */
   private function replay (Request $Request, null|Connection $Lost = null): bool
   {
      // ! Cancel previous attempt's response/idle timers before re-dialling so an
      //   old idle clock cannot fire mid-dial and settle the request out from under connect()
      $this->unwatch($Request);

      try {
         $this->placing++;
         if ($Lost !== null) {
            unset($this->pendingRequests[$Lost->id]);
         }

         if ($this->DialException === null) {
            try {
               $Connection = $this->Pool->acquire();
               if ($this->DialException !== null) { // @phpstan-ignore notIdentical.alwaysFalse (re-entrant close() hooks may set $DialException)
                  if ($Connection !== null) {
                     $this->Pool->release($Connection);
                  }
               }
               else if ($Connection !== null && $this->dispatch($Request, $Connection)) {
                  return true;
               }
            }
            catch (Throwable $Throwable) {
               // ? Closing a dead/retired connection inside acquire()/dispatch() triggered a nested promotion that threw synchronously
               if (
                  $Request->completed === false
                  && in_array($Request, $this->Queue, true) === false
                  && in_array($Request, $this->pendingRequests, true) === false
               ) {
                  $tracked = false;
                  // @@
                  foreach ($this->pendingStreams as $Streams) {
                     if (in_array($Request, $Streams, true)) {
                        $tracked = true;
                        break;
                     }
                  }
                  if ($tracked === false) {
                     $this->Queue[] = $Request;
                     $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
                     $this->limit();
                     $this->wake();
                  }
               }

               if (($this->flags & self::FLAG_LOOPING) !== 0) {
                  $this->DialException ??= $Throwable;
                  $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

                  return false;
               }

               throw $Throwable;
            }

            if ($this->DialException === null && $this->Pool->created < $this->Pool->max) { // @phpstan-ignore identical.alwaysTrue (re-entrant close() hooks inside acquire()/dispatch() may set $DialException)
               try {
                  return $this->dial($Request);
               }
               catch (Throwable $Throwable) {
                  $Request->connectionState = 'idle';
                  $Request->completed = true;
                  if ($Request->Response->code === 0 && $Request->Response->status === '') {
                     $Request->Response->status = 'Connection Failed';
                  }
                  $this->unwatch($Request);
                  $this->detach($Request);

                  if (($this->flags & self::FLAG_LOOPING) !== 0) {
                     $this->DialException ??= $Throwable;
                     $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

                     return false;
                  }

                  throw $Throwable;
               }
            }
         }

         // ? Pool momentarily full (or drain() is already unwinding a fatal dial
         //   exception) — queue for the next promotion (the owner Fiber makes it
         //   on an adopted reactor)
         $this->Queue[] = $Request;
         $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
         $this->limit();
         $this->wake();
         // ? Emptied by a signal handler since it was found full: no release will promote it
         if ($this->DialException === null && $this->Pool->created < $this->Pool->max) {
            $this->promote();
         }

         // :
         return true;
      }
      finally {
         $this->placing--;
         // ! The halts held back above are settled here: when the request was
         //   not placed, no later event would stop the loop
         $this->halt();
      }
   }

   /**
    * Whether any request still has transport, queue, retry, dial or
    * undelivered streaming work remaining.
    *
    * @return bool
    */
   private function pending (): bool
   {
      return $this->pendingRequests !== []
         || $this->pendingStreams !== []
         || $this->Queue !== []
         || $this->Retries !== []
         || $this->dialing > 0
         || $this->Streams !== [];
   }

   /**
    * Halt the event loop when no pending client work remains.
    *
    * @return void
    */
   protected function halt (): void
   {
      // ? Pending work keeps the loop running
      if ($this->pending()) {
         return;
      }

      // ? An adopted reactor belongs to its host and must never be destroyed —
      //   quiescence is signalled to the parked drain episode instead
      if ($this->owned === false) {
         $this->wake();
         return;
      }

      // ? A request is changing connection: whoever holds it halts afterwards
      if ($this->placing > 0) {
         return;
      }

      $this->Event->destroy();
   }

   /**
    * Leave the owned event loop (or wake the parked Fiber on an adopted reactor)
    * so `service()` can run `$Sink` / `$Source` on the caller's stack/Fiber.
    */
   private function signal (): void
   {
      if ($this->owned === false) {
         $this->wake();
         return;
      }

      if ($this->eventDriven === false) {
         $this->Event->loop = false; // @phpstan-ignore-line (property on Select/Poll impl)
      }
   }

   /**
    * Wake the parked drain episode, if one is open.
    */
   private function wake (): void
   {
      if ($this->Notified !== null && ($this->flags & self::FLAG_WOKEN) === 0) {
         $this->flags |= self::FLAG_WOKEN;
         @fwrite($this->Notified, "\0");
      }
   }
   /**
    * Fail the in-flight HTTP/1.x response on its connection: the answer is refused (its framing
    * is invalid, or it is past a size cap) and the connection it poisoned is dropped.
    *
    * Every consumer is told: the synchronous caller sees a completed code 0 response, and an
    * event-driven consumer — which holds no Request to poll — gets its `ResponseReceive`
    * callback with that response (HCLI-18).
    *
    * @param Request $Request The request whose response is refused.
    * @param Connection $Connection The connection carrying it.
    * @param int $socketId The connection socket ID.
    * @param string $status The failure status (`'Response Too Large'`, `'Invalid Response'`, ...).
    * @param int $receivedNS The monotonic arrival time of the read that refused it.
    * @param null|Reasons $Refusal Deterministic policy refusal reason, if applicable.
    */
   private function reject (
      Request $Request,
      Connection $Connection,
      int $socketId,
      string $status,
      int $receivedNS,
      null|Reasons $Refusal = null
   ): void
   {
      // !
      $Response = $Request->Response;
      $Response->code = 0;
      $Response->status = $status;
      if ($Refusal !== null) {
         $Response->refusal = $Refusal;
      }
      $this->settle($Request);

      $Request->completed = true;
      $this->unwatch($Request);
      $Request->connectionState = 'idle';
      unset($this->pendingRequests[$socketId]);
      $this->detach($Request);
      if ($Request->Stream !== null) {
         $Request->Stream->chunks = [];
         $Request->Stream->undelivered = 0;
         $Request->Stream->pendingTrailers = [];
         $Request->Stream->sourceEnded = true;
         $Request->Stream->socketId = 0;
         $Request->Stream->streamId = 0;
      }

      // @ Event-driven: the failure IS the response callback
      if ($this->eventDriven) {
         $this->deliver($Request, $receivedNS);
      }

      // @ close() fires the disconnect hook: pool drop + promote + halt
      $Connection->close();
      // ? The callback closed it: that hook ran while the callback held the loop
      if ($this->eventDriven) {
         $this->halt();
      }
   }
   /**
    * Move the bytes of a body still being collected into the Response body — the
    * one hand-over of a body that never completed in its decoder (connection
    * close, truncation, timeout, abort, refusal). The collector owns the bytes
    * until here: mirroring them into `Body` on every read would share the
    * string, and each later append would copy it whole (H-HCLI-4).
    *
    * @param Request $Request The request whose body is settled.
    */
   private function settle (Request $Request): void
   {
      $Decoder = $Request->Decoder;
      // ? A chunked body: its decoded bytes, never the chunk framing the head
      //   read left in the Body (HCLI-32); its length stays unknown
      if ($Decoder instanceof Decoder_Chunked) {
         $drained = $Decoder->drain();
         $Body = $Request->Response->Body;
         if ($Request->Stream?->Sink === null) {
            $Body->raw = $drained['body'];
            $Body->downloaded = strlen($drained['body']);
         }
         $Request->Decoder = new Decoder_;

         return;
      }
      // ? Only a waiting body has bytes outside the Response
      if ($Decoder instanceof Decoder_Waiting === false) {
         return;
      }

      // @
      $received = $Decoder->received;
      $drained = $Decoder->drain();
      $Body = $Request->Response->Body;
      if ($Request->Stream?->Sink !== null) {
         $Body->raw = '';
         $Body->downloaded = $received;
      }
      else {
         $Body->raw = $drained['body'];
         $Body->downloaded = $received;
      }
      // ? A close-delimited body is as long as what arrived
      if ($drained['length'] === null) {
         $Body->length = $Body->downloaded;
      }

      $Request->Decoder = new Decoder_;
   }
   /**
    * Fail a request deterministically (code 0) outside any dispatch terminal.
    *
    * @param Request $Request The request to fail.
    */
   private function fail (Request $Request): void
   {
      $this->unwatch($Request);
      $this->settle($Request);

      // ! Abort terminal: a scrapped request must never surface a partial
      //   success — force code 0 with a named status, preserving only an
      //   already-named code-0 terminal. `Body->waiting` is deliberately kept:
      //   partial bytes are never blessed as complete (same contract as the
      //   wire-truncation terminals).
      $Response = $Request->Response;
      if ($Response->code !== 0 || $Response->status === '') {
         $Response->code = 0;
         $Response->status = $Request->bytesReceived > 0
            ? 'Truncated Response'
            : 'Connection Failed';
      }
      // ! The abort is terminal: no further retry campaign may re-enter a
      //   drain this client just declared unusable
      $Request->retryCount = $this->maxRetries;
      $Request->connectionState = 'idle';
      $Request->completed = true;
      $this->detach($Request);
      if ($Request->Stream !== null) {
         $Request->Stream->chunks = [];
         $Request->Stream->undelivered = 0;
         $Request->Stream->pendingTrailers = [];
         $Request->Stream->eofPending = false;
         $Request->Stream->sourceEnded = true;
         $Request->Stream->socketId = 0;
         $Request->Stream->streamId = 0;
      }
   }
   /**
    * Tear down every in-flight request deterministically (parked-drain abort) —
    * the same reclamation the per-request timeout performs, for the whole set.
    */
   private function scrap (): void
   {
      // ! Snapshot-and-clear FIRST: Connection::close() fires the disconnect
      //   hook synchronously, and a populated map would let its stale-reuse
      //   replay re-dispatch (and its terminals rename) what is being scrapped
      $Queued = $this->Queue;
      $this->Queue = [];
      $Pending = $this->pendingRequests;
      $this->pendingRequests = [];
      $Streams = $this->pendingStreams;
      $this->pendingStreams = [];
      $Retrying = $this->Retries;
      $this->Retries = [];
      $ActiveStreams = $this->Streams;
      $this->Streams = [];
      $this->idleTracked = 0;
      $this->Requests = new WeakMap;
      $this->flags &= ~self::FLAG_STARVED;
      $this->DialException = null;

      // @ Queued — never dispatched
      foreach ($Queued as $Request) {
         $this->fail($Request);
      }

      // @ Retry campaigns — cancel each armed backoff and settle its request
      foreach ($Retrying as $campaign) {
         $this->Event->cancel($campaign['timer']);
         $this->fail($campaign['Request']);
      }

      // @ h1 in flight — fail, then close (the hook finds nothing to replay)
      foreach ($Pending as $socketID => $Request) {
         // ? Event-driven, and answered already: its Response stays as delivered
         if ($this->eventDriven === false || $Request->connectionState !== 'idle') {
            $this->fail($Request);
         }
         $Connection = $this->Connections->Connections[$socketID] ?? null;
         $Connection?->close();
      }

      // @ h2 streams — closing the connection cancels every stream.
      //   ? h2 keeps no per-Request byte count, so fail() cannot distinguish
      //   a truncated stream: 'Connection Failed' is the deliberate name here
      foreach ($Streams as $socketID => $Requests) {
         foreach ($Requests as $Request) {
            $this->fail($Request);
         }
         $Connection = $this->Connections->Connections[$socketID] ?? null;
         $Connection?->close();
      }

      // @ Streaming requests that already left transport maps (`eofPending`)
      foreach ($ActiveStreams as $Request) {
         if ($Request->completed === false) {
            $this->fail($Request);
         }
      }

      // ? A retry waits with no connection open: no disconnect hook halts the loop, and the call
      //   that waits for that retry would never return. A client with nothing to tear down keeps
      //   its loop, and the timers of the caller in it
      if ($Retrying !== [] || $ActiveStreams !== []) {
         $this->halt();
      }
   }

   /**
    * Release active cancel/streaming lookup entries for a settled request so
    * holding its `Response` never retains the `Request`, its upload body or
    * its `$Sink`/`$Source` closures in memory.
    */
   private function detach (Request $Request): void
   {
      if ($this->batching || $Request->Stream !== null || count($this->Requests) > 0) {
         unset($this->Requests[$Request->Response]);
      }

      $Stream = $Request->Stream;
      if ($Stream !== null) {
         if ($this->Streams !== []) {
            unset($this->Streams[spl_object_id($Request)]);
         }
         if ($Stream->idleTracked) {
            $Stream->idleTracked = false;
            if ($this->idleTracked > 0) {
               $this->idleTracked--;
            }
         }
      }
   }

   /**
    * Cancel one in-flight request without disturbing sibling calls.
    *
    * On HTTP/2, sends `RST_STREAM(CANCEL)` for that stream while keeping the
    * multiplexed connection and its connection-level flow-control window whole.
    * On HTTP/1.1, closes only that call's connection. Clears queued/retrying
    * state and timers for the call and wakes any parked drain episode.
    *
    * @param Response $Response The Response returned by `request()`.
    *
    * @return bool `true` if the call was active and cancelled; `false` if already settled or unknown.
    */
   public function cancel (Response $Response): bool
   {
      $Request = $this->Requests[$Response] ?? null;
      if ($Request === null || $Request->completed || $Request->cancelled) {
         return false;
      }

      // :
      return $this->terminate($Request, keepHead: false, status: 'Cancelled');
   }

   /**
    * Tear down a single active Request cleanly (cancel, throwing sink/source,
    * `$Sink` returning `false`, or per-request `$idleTimeout`).
    *
    * @param Request $Request The active request to terminate.
    * @param bool $keepHead Keep an already-parsed status/headers when `$Sink` voluntarily stops (`return false`).
    * @param string $status Code-0 status assigned when `$keepHead` is false.
    *
    * @return bool `true` when the request was active and torn down.
    */
   private function terminate (Request $Request, bool $keepHead = false, string $status = 'Cancelled'): bool
   {
      if ($Request->completed || $Request->cancelled) {
         return false;
      }

      $Request->cancelled = $status === 'Cancelled';
      $this->unwatch($Request);
      $this->settle($Request);

      if ($keepHead === false) {
         $Request->Response->code = 0;
         $Request->Response->status = $status;
      }
      else {
         $Request->Response->Body->waiting = false;
      }

      $Request->completed = true;
      $Request->connectionState = 'idle';

      $id = spl_object_id($Request);
      $this->detach($Request);

      $Stream = $Request->Stream;
      if ($Stream !== null) {
         $Stream->chunks = [];
         $Stream->undelivered = 0;
         $Stream->pendingTrailers = [];
         $Stream->eofPending = false;
         $Stream->sourceEnded = true;
         $Stream->paused = false;
         $Stream->deferredAck = 0;
         $Stream->socketId = 0;
         $Stream->streamId = 0;
      }

      // @ Purge from overflow queue
      foreach ($this->Queue as $index => $Queued) {
         if ($Queued === $Request) {
            unset($this->Queue[$index]);
         }
      }

      // @ Cancel armed retry backoff campaign if any
      if (isSet($this->Retries[$id])) {
         $this->Event->cancel($this->Retries[$id]['timer']);
         unset($this->Retries[$id]);
      }

      // @ HTTP/1.1: close only this call's connection
      foreach ($this->pendingRequests as $socketID => $PendingRequest) {
         if ($PendingRequest !== $Request) {
            continue;
         }

         unset($this->pendingRequests[$socketID]);
         $Connection = $this->Connections->Connections[$socketID] ?? null;
         $Connection?->close();
      }

      // @ HTTP/2: cancel only this stream — sibling streams and connection window stay whole
      foreach ($this->pendingStreams as $socketID => $Streams) {
         foreach ($Streams as $stream => $PendingRequest) {
            if ($PendingRequest !== $Request) {
               continue;
            }

            unset($this->pendingStreams[$socketID][$stream]);
            if ($this->pendingStreams[$socketID] === []) {
               unset($this->pendingStreams[$socketID]);
            }

            $Session = $this->Sessions[$socketID] ?? null;
            $Connection = $this->Connections->Connections[$socketID] ?? null;
            if ($Session !== null && $Connection !== null) {
               $Session->reset($stream, Errors::Cancel);
               unset($Session->done[$stream]);
               $this->flush($Session, $Connection);

               // @ Best-effort immediate non-blocking flush of queued HEADERS / RST_STREAM
               //   so the peer sees CANCEL even when no other stream keeps the loop running
               if ($Connection->output !== '' && $Connection->status === Connection::STATUS_ESTABLISHED) {
                  $Connection->writing($Connection->Socket);
               }

               if ($Connection->output !== '' && $Session->opened === 0) {
                  $Connection->close();
               }
               else if ($Connection->status === Connection::STATUS_ESTABLISHED) {
                  $this->Pool->release($Connection);
               }
            }
         }
      }

      $this->promote();
      $this->limit();
      if ($this->Streams !== [] || $this->owned === false || ($this->flags & self::FLAG_STEPPING) !== 0) {
         $this->signal();
      }
      $this->halt();

      // :
      return true;
   }

   /**
    * Re-arm HTTP/1.1 reading once `$Sink` drained below `STREAM_LOW_WATER`.
    * Never invokes `$Connection->reading()` synchronously inside `service()`
    * so the reactor, sibling clients and `$timeout` timers always get a turn;
    * schedules a 0-ns deferred catch-up read when bytes may sit in userland/TLS
    * buffers or behind edge-triggered `Poll` (PHP 8.6).
    *
    * @param Request $Request The paused streaming request.
    */
   private function resume (Request $Request): void
   {
      $Stream = $Request->Stream;
      if ($Stream === null || $Stream->paused === false || $Stream->socketId === 0) {
         return;
      }

      $socketId = $Stream->socketId;
      $Connection = $this->Connections->Connections[$socketId] ?? null;
      $Stream->paused = false;
      if ($Connection === null || $Connection->status !== Connection::STATUS_ESTABLISHED) {
         return;
      }

      $Socket = $Connection->Socket;
      $this->Event->add($Socket, $this->Event::EVENT_READ, $Connection);
      $this->arm($Request);

      if ($Stream->resumeTimer === 0 && is_resource($Socket)) {
         $meta = stream_get_meta_data($Socket);
         if ($meta['unread_bytes'] > 0 || $meta['eof'] || $Connection->encrypted || $this->Event instanceof Poll) {
            $Stream->resumeTimer = $this->Event->defer((int) hrtime(true), function () use ($Request, $socketId): void {
               $RStream = $Request->Stream;
               if ($RStream !== null) {
                  $RStream->resumeTimer = 0;
               }
               if ($Request->completed || $Request->cancelled || $RStream === null || $RStream->paused) {
                  return;
               }
               $Conn = $this->Connections->Connections[$socketId] ?? null;
               if ($Conn !== null && $Conn->status === Connection::STATUS_ESTABLISHED && is_resource($Conn->Socket)) {
                  $Conn->reading($Conn->Socket);
               }
            });
         }
      }
   }

   /**
    * Deliver queued inbound `$Sink` chunks and pull outbound `$Source` chunks
    * strictly on the caller's stack / Fiber (never inside a reactor callback).
    *
    * @return bool `true` when any chunk, EOF finalization or outbound write progressed.
    */
   private function service (): bool
   {
      if ($this->Streams === []) {
         return false;
      }

      $worked = false;

      // ! Iterate a snapshot: callbacks or cancel() may mutate `$this->Streams`
      $Requests = $this->Streams;
      foreach ($Requests as $id => $Request) {
         $Stream = $Request->Stream;
         if ($Stream === null || $Request->completed || $Request->cancelled) {
            unset($this->Streams[$id]);
            continue;
         }

         // # 1. Deliver queued inbound chunks to `$Sink`
         $Sink = $Stream->Sink;
         $isHTTP2 = $Request->Response->protocol === 'HTTP/2';
         if (
            $Sink !== null
            && $Stream->discarding === false
            && $Stream->chunks !== []
            && ($isHTTP2 === false || $Stream->paused === false)
         ) {
            while ($Stream->chunks !== []) {
               $chunk = array_shift($Stream->chunks);
               $bytes = strlen($chunk);
               $Stream->undelivered = max(0, $Stream->undelivered - $bytes);
               $Stream->delivered = true;
               $worked = true;

               $this->pause($Request);
               $epoch = $this->streamingEpoch;
               $Stream->inSink = true;
               $this->streaming++;
               try {
                  $keep = $Sink($chunk, $Request->Response);
               }
               catch (Throwable $Throwable) {
                  $Stream->inSink = false;
                  $this->terminate($Request, keepHead: false, status: 'Cancelled');
                  throw $Throwable;
               }
               finally {
                  $Stream->inSink = false;
                  if ($this->streamingEpoch === $epoch) {
                     $this->streaming--;
                  }
                  $Stream->idlePaused = false;
               }

               // ? `$Sink` cancelled this call directly via `$Client->cancel($Response)`
               if ($Request->cancelled || $Request->completed) {
                  break;
               }

               // ? `$Sink` returned `false` — end the call cleanly
               if ($keep === false) {
                  if ($Stream->eofPending && $Stream->chunks === []) {
                     if ($Stream->pendingTrailers !== []) {
                        $Request->Response->attach($Stream->pendingTrailers);
                        $Stream->pendingTrailers = [];
                     }
                     $Stream->eofPending = false;
                     $Request->Response->Body->waiting = false;
                     $Request->completed = true;
                     $Request->connectionState = 'idle';
                     $this->detach($Request);
                  }
                  else {
                     $this->terminate($Request, keepHead: true);
                  }
                  break;
               }

               // ? `$Sink` returned strict `0` on HTTP/2: accept bytes locally,
               //   hold per-stream `WINDOW_UPDATE` credit, and pause further chunk
               //   delivery until `credit($Response, $bytes)` resumes this stream.
               if ($keep === 0 && $isHTTP2) {
                  $Stream->deferredAck += $bytes;
                  $Stream->paused = true;
                  $this->arm($Request);
                  break;
               }

               // @ Acknowledge consumption for HTTP/2 stream flow control or HTTP/1.1 watermark
               if ($Stream->streamId > 0 && $Stream->socketId > 0) {
                  $socketId = $Stream->socketId;
                  $Session = $this->Sessions[$socketId] ?? null;
                  $Connection = $this->Connections->Connections[$socketId] ?? null;
                  if ($Session !== null && $Connection !== null) {
                     if ($Session->acknowledge($Stream->streamId, $bytes, strlen($Connection->output)) === false) {
                        // @ Drain `$Session->done` so every stream on this connection reports `'Control Flood'`
                        if ($Session->done !== []) {
                           $done = $Session->done;
                           $Session->done = [];
                           foreach ($done as $doneStream => $record) {
                              $DoneRequest = $this->pendingStreams[$socketId][$doneStream] ?? null;
                              if ($DoneRequest === null) {
                                 continue;
                              }
                              unset($this->pendingStreams[$socketId][$doneStream]);
                              if (($this->pendingStreams[$socketId] ?? []) === []) {
                                 unset($this->pendingStreams[$socketId]);
                              }
                              $this->conclude($DoneRequest, $record, $Session, $Connection);
                           }
                        }
                        $this->flush($Session, $Connection);
                        $Connection->close();
                        break;
                     }
                     $this->flush($Session, $Connection);
                  }
               }
               else if ($isHTTP2 === false && $Stream->paused && $Stream->undelivered <= self::STREAM_LOW_WATER) {
                  $this->resume($Request);
               }

               // @ Wake a ping-pong `$Source` after `$Sink` observed peer progress
               if ($Stream->Source !== null && $Stream->sourceEnded === false) {
                  $Stream->sourceWaiting = false;
               }

               $this->arm($Request);
            }

            if ($Request->cancelled || $Request->completed) {
               continue;
            }
         }

         // # 2. Finalize response whose wire EOF arrived once all queued chunks drained
         if ($Stream->eofPending && $Stream->chunks === [] && ($isHTTP2 === false || $Stream->paused === false)) {
            if ($Stream->pendingTrailers !== []) {
               $Request->Response->attach($Stream->pendingTrailers);
               $Stream->pendingTrailers = [];
            }
            $Stream->eofPending = false;
            $Stream->sourceEnded = true;
            $Request->Response->Body->waiting = false;
            $Request->completed = true;
            $Request->connectionState = 'idle';
            $this->unwatch($Request);
            $this->detach($Request);
            $worked = true;
            continue;
         }

         // # 3. Pull next outbound chunk from `$Source` when transport & window have credit
         if ($this->supply($Request)) {
            $worked = true;
         }
      }

      if ($worked && $this->Queue !== []) {
         $this->promote();
      }

      // :
      return $worked;
   }

   /**
    * Pull one outbound chunk from a streaming request's `$Source` when transport
    * and flow-control windows have room (shared by `service()` and `push()`).
    *
    * @param Request $Request The active streaming request.
    *
    * @return bool `true` when outbound bytes, EOF, or abandoned-upload completion progressed.
    */
   private function supply (Request $Request): bool
   {
      $Stream = $Request->Stream;
      if ($Stream === null) {
         return false;
      }

      $Source = $Stream->Source;
      if (
         $Request->completed
         || $Request->cancelled
         || $Source === null
         || $Stream->sourceEnded
         || $Stream->discarding
         || $Stream->socketId <= 0
         || $Request->connectionState === 'waiting-100-continue'
      ) {
         return false;
      }

      $Connection = $this->Connections->Connections[$Stream->socketId] ?? null;
      if ($Connection === null || $Connection->status !== Connection::STATUS_ESTABLISHED) {
         return false;
      }

      $streamId = $Stream->streamId;
      $Session = $streamId > 0 ? ($this->Sessions[$Stream->socketId] ?? null) : null;
      $H2Stream = ($streamId > 0 && $Session !== null) ? ($Session->Streams[$streamId] ?? null) : null;

      // ? `$Source` already returned `''` ("nothing yet") and the complete
      //   response already arrived with no remaining `$Sink` chunks — nothing
      //   will ever wake `$Source` again, so conclude the request now
      if ($Stream->sourceWaiting) {
         if ($Stream->Sink === null || ($Stream->chunks === [] && $Stream->inSink === false)) {
            if (
               $streamId === 0
               && $Request->connectionState === 'answered'
               && $Connection->output === ''
               && $Connection->sending === false
            ) {
               $Request->Response->closeConnection = true;
               $Stream->sourceEnded = true;
               $this->finalize($Request, $Connection, $Stream->socketId, (int) hrtime(true));

               return true;
            }
            if (
               $Session !== null
               && $H2Stream !== null
               && $H2Stream->ended
               && $H2Stream->remaining === 0
               && $H2Stream->uploading === false
            ) {
               $socketId = $Stream->socketId;
               $Session->abandon($streamId, reset: true);
               $this->flush($Session, $Connection);
               $this->harvest($Session, $Connection, $socketId);
               if (
                  $Session->opened === 0
                  && $Connection->output !== ''
                  && $Connection->status === Connection::STATUS_ESTABLISHED
                  && $Connection->sending === false
               ) {
                  $Connection->writing($Connection->Socket);
               }
               $this->promote();
               $this->halt();

               return true;
            }
         }

         return false;
      }

      if ($streamId > 0) {
         if ($Session === null || $H2Stream === null || $H2Stream->sourceEnded || $H2Stream->remaining > 0) {
            return false;
         }
         $room = self::H2_WRITE_WATERMARK - (strlen($Connection->output) + strlen($Session->outbox));
         if ($room <= 0) {
            return false;
         }
         // ? Declared Content-Length already fully sent: RFC 9113 §6.9.1 permits
         //   0-byte DATA(END_STREAM) even when send window is 0; poll `$Source` for EOF
         if ($Stream->sourceDeclared !== null && $Stream->sourceSent === $Stream->sourceDeclared) {
            $budget = 1;
         }
         else {
            $budget = min($Session->window, $H2Stream->window, $room);
            if ($budget <= 0) {
               return false;
            }
         }
      }
      else {
         $budget = self::H1_WRITE_WATERMARK - strlen($Connection->output);
         if ($budget <= 0) {
            return false;
         }
      }

      // ! Always pass a positive `$budget` (`>= 1`) so `fread($fh, $budget)` sources
      //   never crash with `ValueError` on their EOF poll; overflow is rejected below.
      if ($Stream->sourceDeclared !== null) {
         $left = $Stream->sourceDeclared - $Stream->sourceSent;
         if ($left > 0) {
            $budget = min($budget, $left);
         }
      }

      $Stream->sourceRead = true;
      $this->pause($Request);
      $epoch = $this->streamingEpoch;
      $this->streaming++;
      try {
         $chunk = $Source($budget);
      }
      catch (Throwable $Throwable) {
         $this->terminate($Request, keepHead: false, status: 'Cancelled');
         throw $Throwable;
      }
      finally {
         if ($this->streamingEpoch === $epoch) {
            $this->streaming--;
         }
         $Stream->idlePaused = false;
      }

      // ? On an adopted reactor, `$Source` may have suspended while the peer sent an
      //   early response, discarding redirect head, or same-origin redirect transition
      $transition = $this->verify($Request, $Source, $Connection, $streamId);
      if ($transition !== null) {
         return $transition;
      }

      if ($chunk !== null && is_string($chunk) === false) {
         $this->terminate($Request, keepHead: false, status: 'Cancelled');
         throw new UnexpectedValueException('HTTP client streamed request body must return null or string.');
      }

      // ?: Nothing yet — wait for peer data, window credit or write drain
      //    without resetting the peer's idle deadline (zero upload progress)
      if ($chunk === '') {
         $Stream->sourceWaiting = true;
         // ? Complete response already arrived with nothing queued to write or
         //   deliver to `$Sink` — nobody will wake `$Source` again, conclude now
         if ($Stream->Sink === null || ($Stream->chunks === [] && $Stream->inSink === false)) {
            if (
               $Session === null
               && $Request->connectionState === 'answered'
               && $Connection->output === ''
               && $Connection->sending === false
            ) {
               $Request->Response->closeConnection = true;
               $Stream->sourceEnded = true;
               $this->finalize($Request, $Connection, $Stream->socketId, (int) hrtime(true));

               return true;
            }
            if (
               $Session !== null
               && $H2Stream->ended
               && $H2Stream->remaining === 0
               && $H2Stream->uploading === false
            ) {
               $socketId = $Stream->socketId;
               $Session->abandon($streamId, reset: true);
               $this->flush($Session, $Connection);
               $this->harvest($Session, $Connection, $socketId);
               if (
                  $Session->opened === 0
                  && $Connection->output !== ''
                  && $Connection->status === Connection::STATUS_ESTABLISHED
                  && $Connection->sending === false
               ) {
                  $Connection->writing($Connection->Socket);
               }
               $this->promote();
               $this->halt();

               return true;
            }
         }
         $this->arm($Request, resume: true);

         return false;
      }

      // ?: End of body (`null`)
      if ($chunk === null) {
         if ($Stream->sourceDeclared !== null && $Stream->sourceSent !== $Stream->sourceDeclared) {
            $this->terminate($Request, keepHead: false, status: 'Cancelled');
            throw new UnexpectedValueException(
               "HTTP client streamed request body ended after {$Stream->sourceSent} byte(s); declared Content-Length is {$Stream->sourceDeclared}."
            );
         }

         $Stream->sourceEnded = true;
         if ($Session !== null) {
            $socketId = $Stream->socketId;
            $Session->end($Stream->streamId, strlen($Connection->output));
            $this->flush($Session, $Connection);
            if ($Session->done !== []) {
               $this->harvest($Session, $Connection, $socketId);
               $this->flush($Session, $Connection);
               $this->promote();
               $this->halt();
            }
         }
         else if ($Stream->sourceChunked) {
            $Connection->output .= "0\r\n\r\n";
            $this->Event->add($Connection->Socket, $this->Event::EVENT_WRITE, $Connection);
         }
         else if (
            $Request->connectionState === 'answered'
            && $Connection->output === ''
            && $Connection->sending === false
         ) {
            $this->finalize($Request, $Connection, $Stream->socketId, (int) hrtime(true));

            return true;
         }
         $this->arm($Request);

         return true;
      }

      // @ Non-empty body chunk
      $len = strlen($chunk);
      if ($Stream->sourceDeclared !== null && $len > $Stream->sourceDeclared - $Stream->sourceSent) {
         $this->terminate($Request, keepHead: false, status: 'Cancelled');
         throw new UnexpectedValueException(
            "HTTP client streamed request body exceeded declared Content-Length of {$Stream->sourceDeclared} byte(s)."
         );
      }
      $Stream->sourceSent += $len;

      if ($Session !== null) {
         $Session->write($Stream->streamId, $chunk, false, strlen($Connection->output));
         $this->flush($Session, $Connection);
      }
      else {
         if ($Stream->sourceChunked) {
            $hex = dechex($len);
            $Connection->output .= "{$hex}\r\n{$chunk}\r\n";
         }
         else {
            $Connection->output .= $chunk;
         }
         $this->Event->add($Connection->Socket, $this->Event::EVENT_WRITE, $Connection);
      }
      $this->arm($Request);

      // :
      return true;
   }

   /**
    * Wake and immediately pump outbound `$Source` bytes for an active streaming
    * request (imperative `send()` / `finish()` bridge).
    *
    * Clears `$Stream->sourceWaiting`, pulls newly available chunks into the
    * transport while windows admit, performs a best-effort non-blocking write
    * so frames hit the socket immediately, and wakes an adopted reactor.
    *
    * @param Response $Response The Response returned by `request()`.
    *
    * @return bool `true` when the request is active with an open `$Source`; `false` otherwise.
    * @throws LogicException When re-entered from inside a streaming Receive or Send callback.
    */
   public function push (Response $Response): bool
   {
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::push() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      $Request = $this->Requests[$Response] ?? null;
      if ($Request === null || $Request->completed || $Request->cancelled) {
         return false;
      }

      $Stream = $Request->Stream;
      if ($Stream === null || $Stream->Source === null || $Stream->sourceEnded || $Stream->discarding) {
         return false;
      }

      $Stream->sourceWaiting = false;

      // ? Still queued awaiting pool capacity: attempt immediate promotion
      if ($Stream->socketId === 0) {
         if ($this->Queue !== []) {
            $this->promote();
         }
         if ($Stream->socketId === 0) { // @phpstan-ignore identical.alwaysTrue (promote() may attach a socket)
            if ($this->owned === false) {
               $this->wake();
            }

            return ! ($Request->completed || $Request->cancelled); // @phpstan-ignore booleanOr.leftAlwaysFalse, booleanOr.rightAlwaysFalse (promote() may fail or cancel $Request synchronously)
         }
      }

      // @@ Pull newly available bytes until `$Source` yields `''`/`null`, stream ends, or send window fills
      while ($this->supply($Request)) {
         // continue pumping while `$Source` yields bytes and windows admit
      }

      // @ Best-effort immediate non-blocking write so imperative send()/finish()
      //   delivers frames to the kernel socket right away
      if ($Stream->socketId > 0) {
         $Connection = $this->Connections->Connections[$Stream->socketId] ?? null;
         if (
            $Connection !== null
            && $Connection->output !== ''
            && $Connection->status === Connection::STATUS_ESTABLISHED
            && $Connection->sending === false
         ) {
            $Connection->writing($Connection->Socket);
         }
      }

      if ($this->owned === false) {
         $this->wake();
      }

      // :
      return true;
   }

   /**
    * Acknowledge consumed HTTP/2 inbound stream bytes and unpause per-stream
    * `$Sink` delivery after `$Sink` returned `0` (per-stream backpressure credit).
    *
    * Replenishes ONLY this stream's HTTP/2 receive window via `Session::acknowledge()`
    * without affecting sibling multiplexed streams, flushes `WINDOW_UPDATE`
    * promptly, and resumes delivery of any queued `$Stream->chunks`.
    *
    * @param Response $Response The Response returned by `request()`.
    * @param int $bytes Consumed bytes to credit back to the HTTP/2 stream receive window (`0` = all deferred bytes, `> 0` = explicit byte count).
    *
    * @return bool `true` when the request is active and credited/resumed; `false` otherwise.
    * @throws InvalidArgumentException When `$bytes` is negative.
    * @throws LogicException When re-entered from inside a streaming Receive or Send callback.
    */
   public function credit (Response $Response, int $bytes = 0): bool
   {
      if ($bytes < 0) {
         throw new InvalidArgumentException('Invalid credit byte count: expected a non-negative integer.');
      }
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::credit() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      $Request = $this->Requests[$Response] ?? null;
      if ($Request === null || $Request->completed || $Request->cancelled) {
         return false;
      }

      $Stream = $Request->Stream;
      if ($Stream === null) {
         return false;
      }

      $ack = $bytes === 0 ? $Stream->deferredAck : min($Stream->deferredAck, $bytes);
      if ($ack > 0) {
         $Stream->deferredAck -= $ack;

         if ($Stream->streamId > 0 && $Stream->socketId > 0) {
            $socketId = $Stream->socketId;
            $Session = $this->Sessions[$socketId] ?? null;
            $Connection = $this->Connections->Connections[$socketId] ?? null;
            if ($Session !== null && $Connection !== null) {
               if ($Session->acknowledge($Stream->streamId, $ack, strlen($Connection->output)) === false) {
                  if ($Session->done !== []) {
                     $done = $Session->done;
                     $Session->done = [];
                     foreach ($done as $doneStream => $record) {
                        $DoneRequest = $this->pendingStreams[$socketId][$doneStream] ?? null;
                        if ($DoneRequest === null) {
                           continue;
                        }
                        unset($this->pendingStreams[$socketId][$doneStream]);
                        if (($this->pendingStreams[$socketId] ?? []) === []) {
                           unset($this->pendingStreams[$socketId]);
                        }
                        $this->conclude($DoneRequest, $record, $Session, $Connection);
                     }
                  }
                  $this->flush($Session, $Connection);
                  $Connection->close();

                  return false;
               }
               $this->flush($Session, $Connection);

               if (
                  $Connection->output !== ''
                  && $Connection->status === Connection::STATUS_ESTABLISHED
                  && $Connection->sending === false
               ) {
                  $Connection->writing($Connection->Socket);
               }
            }
         }
      }

      if ($Request->Response->protocol === 'HTTP/2' && $Stream->paused) {
         $Stream->paused = false;
         $this->arm($Request);
      }

      if ($Stream->chunks !== [] || $Stream->eofPending) {
         $this->signal();
      }

      // :
      return true;
   }

   /**
    * Advance pending client I/O and streaming callbacks without resetting batch mode.
    *
    * Works in both standalone (`owned = true`) and adopted-reactor (`owned = false`,
    * inside `HTTP_Server_CLI::defer()`) modes. Returns `true` immediately as soon as
    * `$Until !== null && $Until() === true`, or `false` when no work remains pending
    * or `$deadlineNs` (monotonic `hrtime(true)` nanoseconds) is reached.
    *
    * Unlike `drain()`, `step()` preserves `$this->batching` so callers managing
    * multiplexed open streams can open, push, cancel and step streams incrementally.
    *
    * @param null|Closure():bool $Until Optional wake predicate evaluated on the caller stack/Fiber.
    * @param null|int $deadlineNs Optional monotonic `hrtime(true)` deadline in nanoseconds.
    *
    * @return bool `true` when `$Until` became true; `false` when quiescent or deadline expired.
    * @throws LogicException When re-entered from inside a streaming callback or called without a parking Fiber/bridge on an adopted reactor.
    */
   public function step (null|Closure $Until = null, null|int $deadlineNs = null): bool
   {
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::step() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      if ($Until !== null && $Until() === true) {
         return true;
      }

      // ? A batch may have waited since its requests were dispatched
      if ($this->batching && $this->pendingRequests !== []) {
         $this->probe();
      }

      if ($this->pending() === false) {
         return $Until !== null && $Until() === true;
      }

      $this->DialException = null;
      $epoch = $this->streamingEpoch;
      $wasStepping = ($this->flags & self::FLAG_STEPPING) !== 0;
      $this->flags |= self::FLAG_STEPPING;

      try {
         // @ Adopted reactor: park the calling Fiber between readiness slices
         if ($this->owned === false) {
            return $this->parking($Until, $deadlineNs);
         }

         $deadlineTimer = 0;
         if ($deadlineNs !== null) {
            if ((int) hrtime(true) >= $deadlineNs) {
               // @ Deliver already-queued streaming work once before reporting expiry
               if ($this->service() && $Until !== null && $Until() === true) {
                  return true;
               }

               return false;
            }
            $deadlineTimer = $this->Event->defer($deadlineNs, function (): void {
               $this->signal();
            });
         }

         try {
            while ($this->pending()) {
               if ($this->service()) {
                  if ($Until !== null && $Until() === true) {
                     return true;
                  }
                  continue;
               }
               if ($this->Queue !== []) {
                  $queued = count($this->Queue);
                  $this->promote();
                  if ($this->DialException !== null) {
                     break;
                  }
                  if ($Until !== null && $Until() === true) {
                     return true;
                  }
                  if ($this->pending() === false) {
                     break;
                  }
                  if (count($this->Queue) < $queued) {
                     continue;
                  }
               }

               if ($Until !== null && $Until() === true) {
                  return true;
               }
               if ($deadlineNs !== null && (int) hrtime(true) >= $deadlineNs) {
                  return false;
               }

               $this->Event->loop = true; // @phpstan-ignore-line (property on the Select/Poll impl)
               if ($this->pending() === false) { // @phpstan-ignore identical.alwaysFalse (signal handler or timer may settle requests)
                  $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)
                  break;
               }
               $this->flags |= self::FLAG_LOOPING;
               try {
                  $this->Event->loop();
               }
               finally {
                  $this->flags &= ~self::FLAG_LOOPING;
               }
               if ($this->DialException !== null) {
                  break;
               }
               if ($Until !== null && $Until() === true) {
                  return true;
               }
            }

            if ($this->DialException !== null) {
               $Exception = $this->DialException;
               $this->DialException = null;

               throw $Exception;
            }

            if ($this->service() && $Until !== null && $Until() === true) {
               return true;
            }

            $this->halt();

            return $Until !== null && $Until() === true;
         }
         finally {
            if ($deadlineTimer !== 0) {
               $this->Event->cancel($deadlineTimer);
            }
         }
      }
      finally {
         if ($this->streamingEpoch === $epoch) {
            if ($wasStepping) {
               $this->flags |= self::FLAG_STEPPING;
            }
            else {
               $this->flags &= ~self::FLAG_STEPPING;
            }
         }
      }
   }

   /**
    * Verify that a streaming `$Source` request is still bound to the same live
    * exchange after `$Source` returns (an adopted-reactor suspension may have
    * delivered an early response, discarding head, redirect, cancel, or close).
    *
    * @return null|bool `null` when still active; `true` when transitioned with
    *   queued chunks/EOF ready for `$Sink`; `false` when transitioned with nothing queued.
    */
   private function verify (
      Request $Request,
      Closure $Source,
      Connection $Connection,
      int $streamId
   ): null|bool
   {
      $Stream = $Request->Stream;
      if (
         $Stream !== null
         && $Request->cancelled === false
         && $Request->completed === false
         && $Stream->sourceEnded === false
         && $Stream->discarding === false
         && $Stream->eofPending === false
         && $Stream->Source === $Source
         && $Stream->socketId === $Connection->id
         && $Stream->streamId === $streamId
         && $Connection->status === Connection::STATUS_ESTABLISHED
      ) {
         return null;
      }

      if ($Stream !== null) {
         if ($Stream->idleTimer === 0) {
            $this->arm($Request, resume: true);
         }

         return $Stream->chunks !== [] || $Stream->eofPending;
      }

      return false;
   }

   /**
    * Follow cross-origin redirects (sync mode).
    *
    * Each hop re-targets the client. Restoring the caller's origin is the
    * CALLER's job — `request()` does it after its retry loops, because a retry
    * of a redirected request must re-dispatch against the leg's origin.
    *
    * @param Request $Request The redirected request.
    *
    * @return void
    */
   private function follow (Request $Request): void
   {
      // ? Nothing to follow — every sync request passes through here
      /** @phpstan-ignore identical.alwaysFalse, booleanAnd.alwaysFalse */
      if ($Request->connectionState !== 'redirect' || $Request->redirectTarget === null) {
         return;
      }

      {
         // @@ Each leg clears `redirectTarget`; a further hop re-populates it
         /** @phpstan-ignore notIdentical.alwaysTrue */
         while ($Request->connectionState === 'redirect' && $Request->redirectTarget !== null) {
            // ! The hop was decided — policy, downgrade, headers — by redirect()
            //   before it got here; this loop only re-dials. Reset response/byte
            //   counters before `turn()` (so an origin change reports 'Connection Failed'),
            //   while keeping `$Request` completed and outside `$this->Streams` across
            //   `turn()` so cross-origin `aim()` -> `scrap()` never fails the redirecting request.
            $resolved = $Request->redirectTarget;
            $Request->redirectTarget = null;

            $Request->Response->reset();
            $Request->bytesReceived = 0;
            $Request->headBytes = 0;
            $Request->interims = 0;
            $Request->reused = false;

            // ! Release idle-tracking count before `turn()` so same-origin closing hops
            //   never double-increment `$idleTracked` and cross-origin `scrap()` stays balanced
            if ($Request->Stream !== null && $Request->Stream->idleTracked) {
               $Request->Stream->idleTracked = false;
               if ($this->idleTracked > 0) {
                  $this->idleTracked--;
               }
            }

            // @ Reconfigure for the new target (retires the previous origin's pool), and take
            //   the request there
            $this->turn(function () use ($Request, $resolved): array {
               // ? Another origin was configured since the hop was decided
               if ($Request->origin !== $this->origin) {
                  return [];
               }

               // ! The origin of the application, kept when the first hop leaves it
               $Home = $this->Home ?? new Configs(
                  host: $this->host ?? '127.0.0.1', port: $this->port ?? 80, workers: $this->workers, secure: $this->secure
               );

               // ! The same origin keeps the leg's TLS context. Another one gets the
               //   caller's options minus those scoped to the origin they were
               //   configured for (client identity, loosened verification, SNI):
               //   a CA bundle or a pinned fingerprint still apply there
               $secure = null;
               if ($resolved['same']) {
                  $secure = $this->secure;
               }
               else if ($resolved['secure']) {
                  $secure = $Home->secure ?? [];
                  foreach (self::ORIGIN_OPTIONS as $option) {
                     unset($secure[$option]);
                  }
                  $secure['peer_name'] = $resolved['name'];
               }

               $Retired = $this->aim(new Configs(
                  host: $resolved['host'], port: $resolved['port'], workers: $this->workers, secure: $secure
               ));
               $Request->origin = $this->origin;

               // ? The client never left, or the chain came back
               $home = $this->host === $Home->host && $this->port === $Home->port && $this->secure === $Home->secure;
               $this->Home = $home ? null : $Home;
               $this->redirected = $home === false;

               return $Retired;
            });

            // ? Another origin was configured, or the client abandoned its work: the request ends here
            if ($Request->origin !== $this->origin) {
               $this->fail($Request);

               return;
            }

            // @ Arm the target leg only AFTER `turn()` / `scrap()` finished retiring the previous origin
            $Request->connectionState = 'waiting';
            $Request->completed = false;
            if ($Request->Stream !== null) {
               $Request->Stream->clear();
               if ($Request->Stream->Sink !== null) {
                  $this->Requests[$Request->Response] = $Request;
               }
               if ($Request->Stream->Sink !== null || $Request->Stream->Source !== null) {
                  $this->Streams[spl_object_id($Request)] = $Request;
               }
               if ($Request->Stream->idleTimeout !== null && $Request->Stream->idleTracked === false) {
                  $Request->Stream->idleTracked = true;
                  $this->idleTracked++;
               }
            }

            $this->wire();

            try {
               $dialed = $this->dial($Request);
            }
            catch (Throwable $Throwable) {
               $Request->connectionState = 'idle';
               $Request->completed = true;
               if ($Request->Response->code === 0 && $Request->Response->status === '') {
                  $Request->Response->status = 'Connection Failed';
               }
               $this->unwatch($Request);
               $this->detach($Request);

               throw $Throwable;
            }

            if ($dialed === false) {
               // ? The leg could not be dialed. Retrying it would only re-dial
               //   the same unreachable target, so name the failure precisely
               //   and let retry() veto it (preserving any Guard refusal or cancel).
               $Request->Response->code = 0;
               if ($Request->Response->refusal === null && $Request->cancelled === false) {
                  $Request->Response->status = 'Redirect Failed';
               }
               $Request->connectionState = 'idle';
               $Request->completed = true;
               $this->unwatch($Request);
               $this->detach($Request);

               break;
            }

            $this->drain();
         }
      }
   }

   /**
    * Compute the next retry backoff delay for a request.
    *
    * Capped exponential backoff + proportional jitter; a Retry-After response
    * header (delta-seconds or HTTP-date) may extend the wait; the wall-clock
    * campaign budget may veto the retry entirely.
    *
    * @param Request $Request The failed request.
    * @param null|Response $Response Response carrying Retry-After (HTTP-level retry).
    *
    * @return null|float Delay in seconds, or null to give up.
    */
   private function delay (Request $Request, null|Response $Response = null): null|float
   {
      // ! Capped exponential backoff
      $delay = min(
         (float) $this->retryMaxDelay,
         (float) $this->retryDelay * (2 ** min($Request->retryCount, 16))
      );
      // ! Proportional jitter
      if ($this->retryJitter > 0) {
         $delay += $delay * $this->retryJitter * (mt_rand(0, 1000) / 1000);
      }

      // @ Retry-After may extend the wait (server-solicited pacing; clamped to MAX_RETRY_AFTER here)
      if ($Response !== null) {
         $after = RetryAfter::parse($Response->Header->get('Retry-After'));
         if ($after !== null) {
            $delay = max($delay, (float) min($after, self::MAX_RETRY_AFTER));
         }
      }

      // ? Wall-clock campaign budget (stamped at the first failure)
      if ($this->retryTimeout > 0) {
         if ($Request->retryStartedAt === 0.0) {
            $Request->retryStartedAt = microtime(true);
         }

         $elapsed = microtime(true) - $Request->retryStartedAt;
         if ($elapsed + $delay > $this->retryTimeout) {
            return null;
         }
      }

      // :
      return $delay;
   }

   /**
    * Handle retry for a failed request (sync/batch modes).
    *
    * Network-failure retries stay idempotent-only; HTTP-level retries
    * ($HTTP = true, opt-in via $retryOn) are server-solicited and allowed
    * for any method. The re-dispatch is SCHEDULED on the event loop with a
    * capped exponential backoff — never a blocking sleep.
    *
    * @param Request $Request The failed request.
    * @param bool $HTTP Whether this is an HTTP-level (status-based) retry.
    *
    * @return bool True if a retry was scheduled.
    */
   private function retry (Request $Request, bool $HTTP = false): bool
   {
      // ? Retry budget
      if ($this->maxRetries <= 0 || $Request->retryCount >= $this->maxRetries) {
         return false;
      }

      // ? Another origin was configured meanwhile: the request does not go there
      if ($Request->origin !== $this->origin) {
         return false;
      }

      // ? Cancelled calls or streams past first chunk/source read never retry
      if (
         $Request->cancelled
         || ($Request->Stream !== null && ($Request->Stream->delivered || ($Request->Stream->Source !== null && $Request->Stream->sourceRead)))
      ) {
         return false;
      }

      // ? Deterministic client / policy failures never become transient by retrying
      if (
         $Request->Response->refusal !== null
         || (
            $Request->Response->code === 0
            && (
               $Request->Response->status === 'Cancelled'
               || $Request->Response->status === 'Response Too Large'
               || $Request->Response->status === 'Control Flood'
               || $Request->Response->status === 'Response Header Fields Too Large'
               || $Request->Response->status === 'Invalid Response'
               || $Request->Response->status === 'Invalid Chunked Encoding'
               || $Request->Response->status === 'Request Header Fields Too Large'
               || $Request->Response->status === 'HTTP/2 Required'
               || $Request->Response->status === 'Insecure Redirect'
               || $Request->Response->status === 'Redirect Failed'
               || $Request->Response->status === 'Redirect Refused'
               || $Request->Response->status === 'Too Many Redirects'
            )
         )
      ) {
         return false;
      }

      // ? Network-failure retries: only idempotent methods (or never-sent requests)
      if ($HTTP === false) {
         $method = strtoupper($Request->method);
         $idempotent = in_array($method, self::IDEMPOTENT, true);

         if (!$idempotent && $Request->sentAt > 0) {
            return false;
         }
      }

      // ? Backoff delay vetoed by the campaign budget (reuse delay pre-computed at head for streamed retryOn)
      $delay = ($HTTP && $Request->Stream?->retryDelayCached !== null)
         ? $Request->Stream->retryDelayCached
         : $this->delay($Request, $HTTP ? $Request->Response : null);
      if ($delay === null) {
         return false;
      }

      // ! Reset the request transport state
      $Request->retryCount++;
      $Request->pendingBuffer = '';
      $Request->Response->reset();
      $Request->Decoder = new Decoder_;
      $Request->connectionState = 'waiting';
      $Request->completed = false;
      $Request->bytesReceived = 0;
      $Request->headBytes = 0;
      $Request->interims = 0;
      $Request->reused = false;
      if ($Request->Stream !== null) {
         $Request->Stream->clear();
         if ($Request->Stream->Sink !== null) {
            $this->Requests[$Request->Response] = $Request;
         }
         if ($Request->Stream->Sink !== null || $Request->Stream->Source !== null) {
            $this->Streams[spl_object_id($Request)] = $Request;
         }
         if ($Request->Stream->idleTimeout !== null && $Request->Stream->idleTracked === false) {
            $Request->Stream->idleTracked = true;
            $this->idleTracked++;
         }
      }

      $Dispatch = function () use ($Request): void {
         // ? A torn-down campaign (scrap cancelled it, or the reactor fired
         //   this timer past an ineffective same-tick cancel) must never
         //   re-dispatch: its Response was already handed back
         $id = spl_object_id($Request);
         if (isSet($this->Retries[$id]) === false) {
            $this->halt();
            return;
         }

         // ! Held before it leaves the campaigns: a signal handler that closes the idle
         //   connections before replay() holds it would stop the loop
         try {
            $this->placing++;
            unset($this->Retries[$id]);

            // ? Defense in depth: a request completed by any other path while
            //   its backoff was armed must never be re-dispatched
            //   (the flag mutates between scheduling and firing)
            /** @phpstan-ignore booleanNot.alwaysTrue, booleanAnd.leftAlwaysTrue */
            if (!$Request->completed && $this->replay($Request) === false) {
               // ? Dial failed — the request stays failed
               $Request->completed = true;
               $this->unwatch($Request);
               $this->detach($Request);
               if ($Request->Response->code === 0 && $Request->Response->status === '') {
                  $Request->Response->status = 'Connection Failed';
               }
            }
         }
         finally {
            $this->placing--;
            $this->halt();
         }
      };

      // @ Schedule the re-dispatch on the event loop
      // ! Held until it is in the campaigns: a signal handler that closes the last connection
      //   before would stop the loop, and take its timer
      try {
         $this->placing++;
         $timerID = $this->Event->defer(microtime(true) + $delay, $Dispatch);
         $this->Retries[spl_object_id($Request)] = ['Request' => $Request, 'timer' => $timerID];
      }
      finally {
         $this->placing--;
      }

      return true;
   }

   /**
    * Dial a new connection for a request (sync/batch modes).
    *
    * @param Request $Request The request the new connection must carry.
    *
    * @return bool True when the dial established a connection.
    */
   protected function dial (Request $Request): bool
   {
      // ? Reactor-stack code never dials on an adopted reactor: queue the
      //   request and wake the owner Fiber — it dials between parks (BG-13)
      if ($this->owned === false && Fiber::getCurrent() === null) {
         $this->Queue[] = $Request;
         if ($Request->timers === []) {
            $this->watch($Request, queued: true);
         }
         $this->wake();

         return true;
      }

      // ? The client left its origin, or abandoned it, while it was held (see `dispatch()`)
      if ($Request->origin !== $this->origin) {
         return false;
      }

      // :
      return $this->launch($Request) !== false;
   }

   /**
    * Force IP literals through `$Resolution` whenever `$Guard` is installed,
    * without mutating `$this->resolveLiterals`.
    *
    * @return bool
    */
   protected function intercept (): bool
   {
      // :
      return $this->Guard !== null || parent::intercept();
   }

   /**
    * Guard every dial entry point (`connect()`, `warm()`, `move()`, `replay()`,
    * `follow()`, `dial()`) with pre-DNS screening and single-lookup IP pinning.
    *
    * @param null|object $Cargo Optional dial cargo (`Request`).
    *
    * @return resource|false
    */
   protected function launch (null|object $Cargo = null)
   {
      if (
         $this->requireHTTP2
         && $this->secure !== null
         && $this->eventDriven === false
         && ($this->secure['alpn_protocols'] ?? null) !== 'h2'
      ) {
         $this->secure['alpn_protocols'] = 'h2';
      }

      $Guard = $this->Guard;
      if ($Guard === null) {
         return parent::launch($Cargo);
      }

      // ? Pre-DNS screening before any resolver call or socket creation
      $Reason = $Guard->screen($this->host ?? '', (int) ($this->port ?? 0), $this->secure !== null);
      if ($Reason !== null) {
         if ($Cargo instanceof Request) {
            $Cargo->Response->code = 0;
            $Cargo->Response->refusal = $Reason;
            $Cargo->Response->status = $Reason->describe(redirect: $Cargo->redirectCount > 0);
         }

         return false;
      }

      // ? Never allow a null `$Resolution` to bypass Guard's resolve-once IP pinning
      if ($this->Resolution === null) {
         $Fallback = new DNS_Client_CLI()->resolve(...);
         $this->Resolution = $Fallback;
         try {
            return parent::launch($Cargo);
         }
         finally {
            if ($this->Resolution === $Fallback) {
               $this->Resolution = null;
            }
         }
      }

      // :
      return parent::launch($Cargo);
   }

   /**
    * Vet resolved canonical IP addresses through `$Guard` and invoke
    * `Guard::$Veto` before any TCP SYN is sent.
    *
    * @param list<string> $addresses Canonical resolved IP literals (non-empty).
    * @param string $host Configured host that was resolved.
    * @param int $port Target destination port.
    * @param null|object $Cargo Optional dial cargo (`Request`).
    *
    * @return list<string> Admitted IP addresses to dial, or `[]` to abort before TCP SYN.
    */
   protected function admit (array $addresses, string $host, int $port, null|object $Cargo = null): array
   {
      $Guard = $this->Guard;
      if ($Guard === null) {
         return $addresses;
      }

      $Request = $Cargo instanceof Request ? $Cargo : null;
      $tainted = $Request !== null && $Request->tainted;

      [$Reason, $vetted, $public] = $Guard->vet($addresses, $tainted);
      if ($Reason !== null) {
         if ($Request !== null) {
            $Request->Response->code = 0;
            $Request->Response->refusal = $Reason;
            $Request->Response->status = $Reason->describe(redirect: $Request->redirectCount > 0);
         }

         return [];
      }

      if ($Guard->Veto !== null) {
         $VetoRequest = $Request ?? ($this->eventDriven ? $this->nextRequest : null);
         if ($VetoRequest !== null) {
            $Hop = $this->build(
               $VetoRequest,
               Guard::normalize($host),
               $port,
               $this->secure !== null,
               $VetoRequest->URI,
               $VetoRequest->method,
               $VetoRequest->redirectCode,
               $VetoRequest->redirectCount,
               $VetoRequest->redirectSame,
               $vetted,
               $public
            );
         }
         else {
            $normHost = Guard::normalize($host);
            $secure = $this->secure !== null;
            $Hop = new Hop(
               host: $normHost,
               port: $port,
               secure: $secure,
               URI: '/',
               method: '',
               code: 0,
               hop: 0,
               same: true,
               originHost: $normHost,
               originPort: $port,
               originSecure: $secure,
               addresses: $vetted,
               public: $public
            );
         }

         $origin = $this->origin;
         $approved = $Guard->approve($Hop);
         if (
            $this->origin !== $origin
            || ($Request === null && $this->eventDriven && $this->nextRequest !== $VetoRequest)
            || ($Request !== null && ($Request->origin !== $this->origin || $Request->cancelled || $Request->completed))
         ) {
            return [];
         }
         if ($approved === false || $this->Guard !== $Guard) {
            if ($Request !== null) {
               $Request->Response->code = 0;
               $Request->Response->refusal = Reasons::Redirect;
               $Request->Response->status = Reasons::Redirect->describe(redirect: true);
            }

            return [];
         }
      }

      // :
      return $vetted;
   }

   /**
    * Build an immutable `Guard\Hop` snapshot for `Guard::$Veto`.
    *
    * @param array<int,string> $addresses
    *
    * @return Hop
    */
   private function build (
      Request $Request,
      string $host,
      int $port,
      bool $secure,
      string $URI,
      string $method,
      int $code,
      int $hop,
      bool $same,
      array $addresses,
      bool $public
   ): Hop
   {
      $Home = $this->Home;
      $originHost = $Request->originHost !== ''
         ? $Request->originHost
         : Guard::normalize($Home !== null ? $Home->host : ($this->host ?? ''));
      $originPort = $Request->originPort !== 0
         ? $Request->originPort
         : ($Home !== null ? $Home->port : ($this->port ?? ($this->secure !== null ? 443 : 80)));
      $originSecure = $Request->originHost !== ''
         ? $Request->originSecure
         : ($Home !== null ? $Home->secure !== null : $this->secure !== null);

      // :
      return new Hop(
         host: $host,
         port: $port,
         secure: $secure,
         URI: $URI,
         method: $method,
         code: $code,
         hop: $hop,
         same: $same,
         originHost: $originHost,
         originPort: $originPort,
         originSecure: $originSecure,
         addresses: $addresses,
         public: $public
      );
   }

   /**
    * Fail a request immediately with a deterministic policy refusal before any
    * transport I/O, releasing streaming/cancel/idle bookkeeping cleanly.
    *
    * @param Request $Request
    * @param Reasons $Reason
    * @param bool $redirect
    *
    * @return void
    */
   private function refuse (Request $Request, Reasons $Reason, bool $redirect = false): void
   {
      $Request->Response->code = 0;
      $Request->Response->refusal = $Reason;
      $Request->Response->status = $Reason->describe(redirect: $redirect);
      $Request->completed = true;
      $Request->connectionState = 'idle';
      $this->unwatch($Request);
      $this->detach($Request);
      if ($Request->Stream !== null) {
         $Request->Stream->chunks = [];
         $Request->Stream->undelivered = 0;
         $Request->Stream->pendingTrailers = [];
         $Request->Stream->eofPending = false;
         $Request->Stream->sourceEnded = true;
         $Request->Stream->socketId = 0;
         $Request->Stream->streamId = 0;
      }
   }
   /**
    * Run the event loop until all pending requests complete.
    *
    * Ends batch mode (`batch()`) on every way out — with nothing to drain, and
    * when a throw cuts the wait, as a deferral `Timeout` delivered into a parked
    * Fiber does. The
    * interrupted batch's requests stay pending: the next `request()` or
    * `drain()` waits for them too, unless `abort()` drops them first.
    *
    * @return void
    */
   public function drain (): void
   {
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::drain() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      $epoch = $this->streamingEpoch;
      $this->DialException = null;

      try {
         // ? A batch may have waited since its requests were dispatched
         if ($this->batching && $this->pendingRequests !== []) {
            $this->probe();
         }

         // ? Nothing to drain
         if ($this->pending() === false) {
            return;
         }

         // @ Adopted reactor: park the calling Fiber instead of pumping the
         //   host loop (BG-13)
         if ($this->owned === false) {
            $this->parking();

            return;
         }

         // @ Feed any queued requests left stranded by a prior interrupted drain
         //   into free pool capacity before entering the reactor loop
         if ($this->Queue !== []) {
            $this->promote();
            if ($this->pending() === false) {
               return;
            }
         }

         // ? Fast lane for buffered-only drains: zero closure allocation or service loop overhead
         if ($this->Streams === []) {
            $this->Event->loop = true; // @phpstan-ignore-line (property on the Select/Poll impl)
            if ($this->pending() === false) { // @phpstan-ignore identical.alwaysFalse (signal handler may settle requests between checks)
               $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

               return;
            }
            $this->flags |= self::FLAG_LOOPING;
            try {
               $this->Event->loop();
            }
            finally {
               $this->flags &= ~self::FLAG_LOOPING;
            }
            if ($this->DialException !== null) {
               $Exception = $this->DialException;
               $this->DialException = null;

               throw $Exception;
            }

            return;
         }

         // @@ Pump the owned reactor, leaving the loop on every streaming signal
         //    so `$Sink` and `$Source` run strictly on the caller's stack
         $pending = $this->pending(...);
         while ($pending()) {
            if ($this->service()) {
               continue;
            }
            if ($this->Queue !== []) {
               $queued = count($this->Queue);
               $this->promote();
               if ($this->DialException !== null || $this->pending() === false) {
                  break;
               }
               if (count($this->Queue) < $queued) {
                  continue;
               }
            }

            // @ Re-arm the persistent reactor (a previous drain or signal stopped it)
            $this->Event->loop = true; // @phpstan-ignore-line (property on the Select/Poll impl)
            // ? A signal handler ended everything since the check above, with the loop still off:
            //   nothing would stop it. From here on, what ends the last request does
            if ($this->pending() === false) {
               $this->Event->loop = false; // @phpstan-ignore-line (property on the Select/Poll impl)

               break;
            }
            $this->flags |= self::FLAG_LOOPING;
            try {
               $this->Event->loop();
            }
            finally {
               $this->flags &= ~self::FLAG_LOOPING;
            }
            if ($this->DialException !== null) {
               break;
            }
         }

         if ($this->DialException !== null) {
            $Exception = $this->DialException;
            $this->DialException = null;

            throw $Exception;
         }

         $this->halt();
      }
      finally {
         // @ Reset for next batch of requests — on every exit, except when a
         //   prior eviction already handed this carried client to a newer epoch
         if ($this->streamingEpoch === $epoch) {
            $this->batching = false;
         }
      }
   }
   /**
    * Move the unsent requests of a batch off the reused connections their origin closed
    * since the dispatch.
    *
    * `acquire()` proved each connection when the request was dispatched, and the first
    * write comes only with `drain()`. A closed connection still takes the bytes, so the
    * loss would show when the request can no longer be told from one the origin read.
    *
    * One byte is peeked at, without waiting, on each connection with nothing written yet. A
    * single synchronous request drains right after its dispatch and never comes here.
    *
    * @return void
    */
   private function probe (): void
   {
      // @@
      foreach ($this->pendingRequests as $id => $Request) {
         // ! Read on every pass: a close() below runs the disconnect hook, which moves requests
         $Connection = $this->Connections->Connections[$id] ?? null;

         // ? Dialed for this request, lost to that hook, already answered, or its bytes are on their way
         if (
            $Request->reused === false
            || $Request->connectionState === 'answered'
            || $Connection === null
            || $Connection->output === ''
         ) {
            continue;
         }

         try {
            $peeked = @stream_socket_recvfrom($Connection->Socket, 1, STREAM_PEEK);
         }
         // ? Closed by a signal handler since it was read: its hook has moved the request
         catch (TypeError) {
            continue;
         }

         // ? Nothing to read (`false`) is what a live connection answers. Anything else is its
         //   end, or bytes nobody asked for — unless a part of the request was sent: then it
         //   may be an early answer
         if ($peeked !== false && $this->compare($Request, $Connection)) {
            // @ close() fires the disconnect hook, which sends the request again
            $Connection->close();
         }
      }
   }
   /**
    * Abandon every queued, in-flight and retrying request and close every
    * connection — pooled keep-alive ones included.
    *
    * A request whose connection is still opening is abandoned too: it is never
    * sent, and its call returns when that dial ends, with its socket closed.
    * An event-driven client keeps the request prepared, sent by its next
    * `connect()` only.
    *
    * The client stays usable: the next `request()` dials afresh. The pool
    * floor (`pool['min']`) is not re-warmed — warm-up is per configuration,
    * and the pool re-fills on demand up to `pool['max']`. Abandoned requests
    * terminalize with code 0 (`'Connection Failed'`, or `'Truncated
    * Response'` once bytes arrived) and a parked drain episode, if one is
    * open, is woken to observe the quiescence — its notifier is closed by
    * the parked Fiber itself when it resumes; `unpark()` is for one that
    * never will.
    *
    * @return void
    */
   public function abort (): void
   {
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::abort() from inside a streaming Receive or Send callback; use cancel() or a separate client.');
      }

      $this->dispose();
   }
   /**
    * Unconditional lifecycle teardown used by embedded response-resource
    * cancellation and eviction hooks even when the deferred Fiber suspended
    * inside `$Sink` or `$Source`.
    *
    * @internal
    * @return void
    */
   public function dispose (): void
   {
      // ! Reset re-entrancy depth and bump epoch so a carried client is immediately
      //   reusable while an evicted suspended Fiber awaits GC unwind in the graveyard
      $this->streaming = 0;
      $this->streamingEpoch++;
      $this->nextStream = [];
      if ($this->owned === false) {
         $this->streamHandlers = [];
      }

      // ? On a redirect hop: the call that made it ends here, and the client goes home
      $this->restore();

      // ! A dial that waits belongs to nobody from here on: it closes its socket when it wakes
      $this->origin++;

      $this->scrap();

      // @ Idle keep-alive connections hold reactor registrations too — sweep
      //   the whole registry, not only the pool (a dial that never reached
      //   the pool is a live socket all the same)
      // ! Local handle: close() unsets from the registry through the same
      //   protected(set) property — iterate a copy, never the live map
      $Connections = $this->Connections->Connections;
      foreach ($Connections as $Connection) {
         $Connection->close();
      }

      $this->batching = false;
      $this->flags &= ~self::FLAG_STEPPING;
      $this->wake();
   }
   /**
    * Retire the parked drain episode of a context that will never resume.
    *
    * The episode notifier is this client's own pair of descriptors, closed
    * by `parking()` when the parked Fiber resumes. An evicted Fiber (its
    * generation settled) never does, so the settled path retires the pair
    * itself. Never call it while the parked Fiber can still resume — the
    * reactor still holds the read end.
    *
    * @return void
    */
   public function unpark (): void
   {
      // ! Local handles: the evicted Fiber's own finally re-enters here on
      //   collection, and its is_resource() guards then see closed streams
      $Notify = $this->Notify;
      $Notified = $this->Notified;
      $this->Notify = null;
      $this->Notified = null;
      $this->flags &= ~self::FLAG_WOKEN;

      if (is_resource($Notify)) {
         fclose($Notify);
      }
      if (is_resource($Notified)) {
         fclose($Notified);
      }
   }
   /**
    * Park the calling Fiber until this client is quiescent, `$Until` returns
    * `true`, or `$deadlineNs` is reached (adopted reactor).
    *
    * Condition-first: every wake re-probes the live predicate — spurious wakes
    * are normal, and readiness, expiry and sibling wakeups are by design
    * indistinguishable (`Fiber::suspend()` always returns null).
    *
    * @param null|Closure():bool $Until Optional wake predicate (`step()`).
    * @param null|int $deadlineNs Optional monotonic `hrtime(true)` deadline (`step()`).
    *
    * @return bool `true` when `$Until` became true; `false` otherwise.
    */
   private function parking (null|Closure $Until = null, null|int $deadlineNs = null): bool
   {
      // ? The bridge and a current Fiber are the parking prerequisites
      if ($this->Wait === null) {
         throw new LogicException('Parking requires the wait bridge — call schedule() first.');
      }
      if (Fiber::getCurrent() === null) {
         throw new LogicException('Parking requires a Fiber — drain() must run inside a deferred context.');
      }
      if ($this->Notify !== null) {
         throw new LogicException('A drain episode is already parked on this client.');
      }

      $Wait = $this->Wait;

      // ? Fast-path: already-queued streaming chunks may satisfy `$Until` or settle
      //   without allocating an episode notifier socketpair
      if ($this->service()) {
         if ($Until !== null && $Until() === true) {
            return true;
         }
         if ($this->pending() === false) {
            return false;
         }
      }

      // ! Episode notifier — the Fiber waits on the read end; every reactor-
      //   side transition signals the write end through wake()
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('Unable to open the drain episode notifier.');
      }
      [$Notify, $Notified] = $Pair;
      stream_set_blocking($Notify, false);
      stream_set_blocking($Notified, false);
      $this->Notify = $Notify;
      $this->Notified = $Notified;
      $this->flags &= ~self::FLAG_WOKEN;

      $Readiness = Readiness::read($Notify, microtime(true));
      $deadlineTimer = 0;

      if ($deadlineNs !== null && (int) hrtime(true) < $deadlineNs) {
         $deadlineTimer = $this->Event->defer($deadlineNs, function (): void {
            $this->wake();
         });
      }

      try {
         // @@ Park until quiescent, predicate matched, or deadline expired
         $stalled = 0;
         $starving = false;
         while ($this->pending()) {
            // @ Deliver inbound `$Sink` chunks & pull outbound `$Source` chunks on
            //   the calling Fiber before promoting queued requests into freed capacity
            if ($this->service()) {
               $starving = false;
               $stalled = 0;
               if ($Until !== null && $Until() === true) {
                  return true;
               }
               continue;
            }

            // @ Service queued dials on the Fiber before re-parking — reactor-
            //   stack code enqueues instead of dialing (BG-13)
            $queued = count($this->Queue);
            $this->promote();
            if ($Until !== null && $Until() === true) {
               return true;
            }
            if ($this->pending() === false) {
               break;
            }
            if (count($this->Queue) < $queued) {
               $starving = false;
               $stalled = 0;
               continue;
            }

            if ($deadlineNs !== null && (int) hrtime(true) >= $deadlineNs) {
               return false;
            }

            // ? Capacity starvation: a whole silent deadline elapsed and even
            //   a fresh promote() pass could not pair the queue with capacity
            //   while nothing is in flight or armed — fail the queue loud.
            //   Only a request without a timer needs it: limit() gave the others
            //   their response window, which ends the wait by its own name
            if (
               $deadlineNs === null
               && $starving
               && $this->pendingRequests === []
               && $this->pendingStreams === []
               && $this->Retries === []
               && $this->dialing === 0
               && $this->Streams === []
               && array_any($this->Queue, static fn (Request $Request): bool => $Request->timers === [])
            ) {
               $this->Logger->log(
                  warning: 'Parked drain aborted: queued requests starved for capacity.@\\;'
               );
               $this->scrap();
               break;
            }
            $starving = false;

            // ! Parked waits always carry a finite deadline; the per-request
            //   windows are enforced by watch() timers on the host reactor
            $waitSpan = max(1.0, (float) $this->connectTimeout);
            if ($deadlineNs !== null) {
               $remainingSec = max(0.001, ($deadlineNs - (int) hrtime(true)) / 1_000_000_000);
               $waitSpan = min($waitSpan, $remainingSec);
            }
            $deadline = microtime(true) + $waitSpan;
            $before = hrtime(true);
            try {
               $Wait($Readiness->renew($deadline));
            }
            catch (RuntimeException $Rejection) {
               // ? Anything but the selector admission rejection is not ours
               if (strpos($Rejection->getMessage(), 'selector admission') === false) {
                  throw $Rejection;
               }

               // ? The reactor refused the notifier (fd budget) — fail every
               //   in-flight request deterministically and stop parking
               $this->Logger->log(
                  warning: 'Parked drain aborted: selector admission rejected the episode notifier.@\\;'
               );
               $this->scrap();
               break;
            }
            $waited = (int) hrtime(true) - $before;

            // @ Drain the wake bytes
            $drained = false;
            while (($bytes = @fread($Notify, 8192)) !== '' && $bytes !== false) {
               $drained = true;
            }
            $this->flags &= ~self::FLAG_WOKEN;

            if ($Until !== null && $Until() === true) {
               return true;
            }

            // ? Non-suspending-wait tripwire: a cancelled deferral makes the
            //   bridge return instantly forever — fail loud, never hot-spin
            if ($waited < 100_000 && $drained === false && ($deadlineNs === null || (int) hrtime(true) < $deadlineNs)) {
               if (++$stalled >= 8) {
                  $this->Logger->log(
                     warning: 'Parked drain aborted: the wait bridge stopped suspending.@\\;'
                  );
                  $this->scrap();
                  break;
               }
            }
            else {
               $stalled = 0;
            }

            // ! Starvation candidate: the full deadline elapsed with no wake —
            //   judged only at the TOP of the next iteration, after promote()
            //   had a fresh chance to pair the queue with released capacity
            $starving = ($deadlineNs === null && $drained === false && microtime(true) >= $deadline);
         }

         if ($this->service() && $Until !== null && $Until() === true) {
            return true;
         }

         return $Until !== null && $Until() === true;
      }
      finally {
         if ($deadlineTimer !== 0) {
            $this->Event->cancel($deadlineTimer);
         }
         // ? Only this episode's handles: an evicted Fiber unwinds here on
         //   collection, possibly after unpark() retired the pair and a later
         //   context parked a new one on this client
         if ($this->Notify === $Notify) {
            $this->Notify = null;
            $this->Notified = null;
            $this->flags &= ~self::FLAG_WOKEN;
         }
         if (is_resource($Notify)) {
            fclose($Notify);
         }
         if (is_resource($Notified)) {
            fclose($Notified);
         }
      }
   }
   /**
    * Enter batch mode: subsequent request() calls are deferred
    * until drain() is called. Enables concurrent request execution.
    *
    * @return void
    */
   public function batch (): void
   {
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::batch() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      $this->batching = true;
   }

   /**
    * Send an HTTP request.
    *
    * In event-driven mode (after `on()` was called): prepares one request, in
    * the place of the one prepared before. Every connection opened from then on
    * by `connect()` sends it. When none did, the next answer does, once, right
    * after its callback, which is where most requests are prepared: on the
    * connection that answered, or on a new one when that one closes. The answer
    * of a connection that stays open uses the prepared request up: a `connect()`
    * with no `request()` before it opens an idle connection then. One that a
    * `connect()` sent stays prepared after an answer that closes its connection
    * or a failure (code 0), of this request or of another in flight, and the
    * next `connect()` sends it again; one that an answer sent does not. A
    * failure sends nothing by itself: to try a request again, prepare it again
    * and call `connect()`.
    *
    * In synchronous mode (default): connects, sends the request,
    * and waits for the response. One made by a signal handler while the client follows a
    * redirect of another call fails with code 0 `'Connection Failed'`, and nothing is sent:
    * the client is at the target of the redirect then, not at the origin configured.
    *
    * Passing a `Generator` in `$body` streams request body chunks incrementally
    * (`string` = bytes, empty `''` chunks skipped, generator end = EOF).
    * Registering `Request\Events::Receive` / `Request\Events::Send` via `on()`
    * streams response chunks and/or credit-aware full-duplex request chunks on
    * the caller's stack/Fiber (one-shot when `$key === null`, or reusable when
    * bound by `$key`). Configure peer silence limits via `$this->idleTimeout`.
    *
    * @param string $method HTTP method.
    * @param string $URI Request URI.
    * @param array<string,string|array<int,string>> $headers Additional headers.
    * @param mixed $body Request body (`string`, `array` for JSON, `Generator` for streamed upload, or `null`).
    * @param null|string $key Optional named streaming handler key registered via `on(Request\Events::*, ..., key: $key)`.
    *
    * @return self|Response Self in event-driven mode, Response in sync mode.
    * @throws InvalidArgumentException When method, URI, key, body/Send conflict, or framing headers are invalid.
    * @throws LogicException When re-entered from inside a streaming callback or streaming is used in event-driven mode.
    */
   public function request (
      string $method = 'GET',
      string $URI = '/',
      #[SensitiveParameter] array $headers = [],
      #[SensitiveParameter] mixed $body = null,
      null|string $key = null
   ): self|Response
   {
      // ? Never allow re-entrant dispatch on the same client from inside a streaming callback
      if ($this->streaming > 0) {
         throw new LogicException('Cannot re-enter HTTP_Client_CLI::request() from inside a streaming Receive or Send callback; use a separate client or resource.');
      }

      // ! Resolve streaming handlers (`Receive` / `Send`) for this request
      $Sink = null;
      $Source = null;
      if ($key !== null) {
         if ($this->eventDriven) {
            throw new LogicException('Streamed requests with $key are not supported in event-driven mode.');
         }
         if ($key === '') {
            throw new InvalidArgumentException('Request streaming key cannot be an empty string; pass null for default/one-shot handling.');
         }
         $handlers = $this->streamHandlers[$key] ?? null;
         if ($handlers === null || $handlers === []) {
            throw new InvalidArgumentException("No request streaming handlers registered for key '{$key}'.");
         }
         $Sink = $handlers[RequestEvents::Receive->value] ?? null;
         $Source = $handlers[RequestEvents::Send->value] ?? null;
      }
      else if ($this->nextStream !== []) {
         $handlers = $this->nextStream;
         $this->nextStream = [];
         $Sink = $handlers[RequestEvents::Receive->value] ?? null;
         $Source = $handlers[RequestEvents::Send->value] ?? null;
      }

      // ? Adapt Generator `$body` into a budget-respecting streamed producer
      if ($body instanceof Generator) {
         if ($this->eventDriven) {
            throw new LogicException('Generator request bodies are not supported in event-driven mode.');
         }
         if ($Source !== null) {
            throw new InvalidArgumentException('Cannot pass both a Generator $body and a Request\\Events::Send handler to HTTP_Client_CLI::request().');
         }
         $Source = self::adapt($body);
         $body = null;
      }
      else if ($body !== null && $Source !== null) {
         throw new InvalidArgumentException('Cannot pass both $body and a Request\\Events::Send handler to HTTP_Client_CLI::request().');
      }

      $effectiveIdle = $this->idleTimeout > 0 ? (float) $this->idleTimeout : null;
      if ($this->eventDriven && ($Sink !== null || $Source !== null || $effectiveIdle !== null)) {
         throw new LogicException('Streamed Request\\Events, Generator bodies and $idleTimeout are not supported in event-driven mode.');
      }

      // ! First: the request is for this origin, whatever a signal handler configures from here on
      $origin = $this->origin;

      // @ Event-driven mode: reuse cached Request when method+URI match (avoid allocation)
      $Cached = $this->cachedRequest;
      if ($this->eventDriven
         && $Cached !== null
         && $Cached->method === $method
         && $Cached->URI === $URI
         && $headers === []
         && $body === null
      ) {
         // ? This branch bypasses Request::__invoke(), so validate before the
         //   cached template can select any private memo or transport.
         if (Request::check($method, $URI, $Cached->protocol) === false) {
            throw new InvalidArgumentException('Invalid HTTP client request-line.');
         }

         // ? Not for the origin configured meanwhile
         if ($origin === $this->origin) {
            $Cached->origin = $origin;
            $this->nextRequest = $Cached;
            $this->flags |= self::FLAG_FRESH;
         }
         return $this;
      }

      // @ Create and prepare request with transport state
      $Request = new Request;
      $Request($method, $URI, $headers, $body);
      $Request->connectionState = 'waiting';
      $Request->origin = $origin;

      // @ Configure per-request streaming / idle state when opted in
      if ($Sink !== null || $Source !== null || $effectiveIdle !== null) {
         $Stream = new Stream(Sink: $Sink, Source: $Source, idleTimeout: $effectiveIdle);

         if ($Source !== null) {
            $cl = $Request->Header->get('Content-Length');
            $te = $Request->Header->get('Transfer-Encoding');
            if ($cl !== null && $te !== null) {
               throw new InvalidArgumentException('Cannot supply both Content-Length and Transfer-Encoding with a streamed request body.');
            }
            if ($cl !== null) {
               $clTrim = trim($cl, " \t");
               if ($clTrim === '' || ctype_digit($clTrim) === false) {
                  throw new InvalidArgumentException('Invalid Content-Length header for streamed request body.');
               }
               $clSig = ltrim($clTrim, '0');
               $declared = $clSig === '' ? 0 : (int) $clSig;
               if ($clSig !== '' && (string) $declared !== $clSig) {
                  throw new InvalidArgumentException('Content-Length header exceeds maximum supported integer for streamed request body.');
               }
               $Stream->sourceChunked = false;
               $Stream->sourceDeclared = $declared;
            }
            else if ($te !== null) {
               if (strcasecmp(trim($te, " \t"), 'chunked') !== 0) {
                  throw new InvalidArgumentException('Only Transfer-Encoding: chunked is supported with a streamed request body.');
               }
               $Stream->sourceChunked = true;
            }
            else {
               $Stream->sourceChunked = true;
            }
         }

         $Request->Stream = $Stream;
      }

      // @ Event-driven mode: cache and return self
      if ($this->eventDriven) {
         // ? Not for the origin configured meanwhile
         if ($origin === $this->origin) {
            $this->nextRequest = $Request;
            $this->flags |= self::FLAG_FRESH;
            // ? With headers or a body, it is not what a later call without them asks for
            $this->cachedRequest = $headers === [] && $body === null ? $Request : null;
         }
         $this->wire();
         return $this;
      }

      // @ Register for O(1) per-call `cancel($Response)` whenever the caller can observe
      //   `$Response` before completion (batch mode or `$Sink`), and register active streams
      if ($this->batching || $Sink !== null) {
         $this->Requests[$Request->Response] = $Request;
      }
      if ($Sink !== null || $Source !== null) {
         $this->Streams[spl_object_id($Request)] = $Request;
      }
      if ($effectiveIdle !== null) {
         $Request->Stream->idleTracked = true;
         $this->idleTracked++;
      }

      // ? Strict HTTP/2 enforcement: refuse cleartext without h2c or TLS with HTTP/2 disabled
      if (
         $this->requireHTTP2
         && (
            ($this->secure === null && $this->enableHTTP2 !== true)
            || ($this->secure !== null && $this->enableHTTP2 === false)
         )
      ) {
         $Request->Response->code = 0;
         $Request->Response->status = 'HTTP/2 Required';
         $Request->completed = true;
         $Request->connectionState = 'idle';
         $this->unwatch($Request);
         $this->detach($Request);
         if ($Request->Stream !== null) {
            $Request->Stream->sourceEnded = true;
         }

         return $Request->Response;
      }

      // ? A redirect hop of another call holds the client at its target: not an origin of this
      //   request, which ends like any other the client cannot send
      if ($this->Home !== null) {
         $this->Logger->log(warning: 'Request not sent: the client is following a redirect of another one.@\\;');
         $this->fail($Request);

         return $Request->Response;
      }

      // ? Guard pre-DNS screening before pool warm-up, pooled reuse or dial
      if ($this->Guard !== null) {
         $guardHost = $this->host ?? '';
         $guardPort = $this->port ?? 0;
         $guardSecure = $this->secure !== null;
         $Reason = $this->Guard->screen($guardHost, $guardPort, $guardSecure);
         if ($Reason !== null) {
            $this->refuse($Request, $Reason);

            return $Request->Response;
         }
         $Request->originHost = Guard::normalize($guardHost);
         $Request->originPort = $guardPort;
         $Request->originSecure = $guardSecure;
      }

      // @ Sync/batch mode — the reactor is persistent (constructor-built)
      if ($this->batching === false) {
         $this->dispatchedAt = 0;
      }
      $this->wire();

      // @ Warm the pool minimum, then acquire an idle pooled connection or dial
      try {
         $this->warm();

         // @@ Reuse a pooled connection (h1 keep-alive or h2 stream) — a
         //    dispatch may retire a stale/GOAWAY'd connection and report
         //    false; each bounded retry then makes progress (the pool shrank).
         //    Hold `$placing` so a dead parked h2 connection drained inside
         //    `Pool::check()` -> `reading()` -> `close()` never tears down the
         //    reactor before this request is placed or dialed (HCLI-33 / HCLI-35).
         $placed = false;
         $this->placing++;
         try {
            for ($attempt = 0; $attempt <= $this->Pool->max; $attempt++) {
               $Connection = $this->Pool->acquire();
               if ($Connection === null) {
                  break;
               }

               if ($this->dispatch($Request, $Connection)) {
                  $placed = true;
                  break;
               }
            }
         }
         finally {
            $this->placing--;
         }

         if ($placed === false && $this->Pool->created < $this->Pool->max) {
            // @ Connect (fires connect callback which sends the request)
            if ($this->dial($Request) === false) {
               // @ Retry on connection failure — a scheduled retry continues
               //   through the normal drain/redirect/retry pipeline below
               if ($this->retry($Request) === false) {
                  // ? Contract: code 0 always names why no response was produced
                  if ($Request->Response->code === 0 && $Request->Response->status === '') {
                     $Request->Response->status = 'Connection Failed';
                  }
                  $Request->completed = true;
                  $this->unwatch($Request);
                  $this->detach($Request);

                  return $Request->Response;
               }
            }
         }
         else if ($placed === false) {
            // @ Pool exhausted — queue until a connection frees (batch overflow)
            $this->Queue[] = $Request;
            // ! Queued requests are not dispatched yet: only the caller's absolute
            //   deadlines bound their wait for capacity, unless nothing is in flight
            $this->watch($Request, queued: ($this->flags & self::FLAG_STARVED) === 0);
            // ? Emptied by a signal handler since it was found full: no release will promote it
            if ($this->Pool->created < $this->Pool->max) {
               $this->promote();
            }
            // ? Asked here too: with a request in flight, a batch does not pay for the call
            if (($this->flags & self::FLAG_STARVED) !== 0 || ($this->pendingRequests === [] && $this->pendingStreams === [])) {
               $this->limit();
            }
         }
      }
      catch (Throwable $Throwable) {
         $index = array_search($Request, $this->Queue, true);
         if ($index !== false) {
            unset($this->Queue[$index]);
         }
         $Request->connectionState = 'idle';
         $Request->completed = true;
         $this->unwatch($Request);
         $this->detach($Request);

         throw $Throwable;
      }

      // @ Batch mode: return Response reference (filled later by drain())
      if ($this->batching) {
         // ? Requests of an earlier batch wait with their windows open, and this one is in
         //   flight now. Without a batch, the drain below does it
         if (($this->flags & self::FLAG_STARVED) !== 0) {
            $this->limit();
         }

         return $Request->Response;
      }

      try {
         // @ Sync mode: drain and return completed Response
         $this->drain();

         // @ Follow cross-origin redirects (sync mode only)
         $this->follow($Request);

         // @ Retry if failed (timeout or connection reset) — capped by maxRetries
         while ($Request->Response->code === 0 && $Request->cancelled === false && $this->retry($Request)) {
            $this->drain();
            $this->follow($Request);
         }

         // @ HTTP-level retry (opt-in via $retryOn, e.g. 429/503) — honors Retry-After
         while (
            $this->retryOn !== []
            && $Request->cancelled === false
            && in_array($Request->Response->code, $this->retryOn, true)
            && $this->retry($Request, HTTP: true)
         ) {
            $this->drain();
            $this->follow($Request);
         }
      }
      finally {
         // ! Every redirect hop re-targets this long-lived, pool-owning client, so the redirect
         //   target would silently become its permanent destination (HCLI-7). The restore comes
         //   AFTER the retry loops, never between them: the Request carries the redirect target's
         //   URI from the moment it is redirected, so a retry must re-dispatch against the leg's
         //   origin — restoring earlier would send that URI, and a 307/308 body with it, to the
         //   origin the caller configured.
         // ? Only from where a hop of this call left the client: an origin configured meanwhile
         //   stays
         if ($Request->origin === $this->origin) {
            $this->restore();
         }
      }

      return $Request->Response;
   }

   /**
    * Adapt a PHP `Generator` request body into a budget-respecting streamed producer closure.
    *
    * Lazily advances `$Body` only when the transport has write credit, slices
    * chunks larger than `$budget` without losing bytes or overflowing watermarks,
    * skips empty yielded `''` chunks, and ends cleanly on generator exhaustion.
    *
    * @param Generator<mixed,mixed,mixed,mixed> $Body
    *
    * @return Closure(int): (null|string)
    */
   private static function adapt (Generator $Body): Closure
   {
      $started = false;
      $pending = '';
      $offset = 0;
      $length = 0;

      return static function (int $budget) use ($Body, &$started, &$pending, &$offset, &$length): null|string {
         if ($offset < $length) {
            $take = $length - $offset;
            if ($take <= $budget) {
               $slice = $offset === 0 ? $pending : substr($pending, $offset);
               $pending = '';
               $offset = 0;
               $length = 0;

               return $slice;
            }

            $slice = substr($pending, $offset, $budget);
            $offset += $budget;

            return $slice;
         }

         while (true) {
            if ($started === false) {
               $started = true;
            }
            else {
               $Body->next();
            }

            if ($Body->valid() === false) {
               return null;
            }

            $chunk = $Body->current();
            if (is_string($chunk) === false) {
               throw new UnexpectedValueException('HTTP client Generator $body must yield strings.');
            }
            if ($chunk === '') {
               continue;
            }

            $len = strlen($chunk);
            if ($len <= $budget) {
               return $chunk;
            }

            $pending = $chunk;
            $offset = $budget;
            $length = $len;

            return substr($chunk, 0, $budget);
         }
      };
   }

   // # Testing
   /**
    * Pre-test setup: load E2E test specifications.
    *
    * @param null|Suite $Suite The test suite.
    * @param string $testsDir The spec directory under this node's `tests/`.
    * @param null|string $specs Absolute spec-directory override — the same seam
    *                           `HTTP_Server_CLI::pretest()` offers.
    *
    * @return void
    */
   public static function pretest (null|Suite $Suite, string $testsDir = 'E2E', null|string $specs = null): void
   {
      if ($Suite === null) {
         return;
      }

      $originalTests = $Suite->tests;
      $target = $Suite->target ?? 0;

      $selected = [];
      if ($target > 0) {
         $index = $target - 1;
         if (isset($originalTests[$index])) {
            $selected[$index] = $originalTests[$index];
         }
      }
      else {
         foreach ($originalTests as $index => $case) {
            $selected[$index] = $case;
         }
      }

      CAPI::$Suite = $Suite;
      CAPI::$Tests[self::class] = [];
      CAPI::$tests[self::class] = [];

      // @ Convert namespace to path (backslash -> forward slash)
      $classPath = str_replace('\\', '/', __CLASS__);
      $specs ??= BOOTGLY_ROOT_DIR . $classPath . '/tests/' . $testsDir;

      foreach ($selected as $index => $case) {
         // ! The spec being loaded — a spec that fails to load is blamed on
         //   itself (Suite::abort())
         $Suite->case = $index + 1;
         $file = "{$specs}/{$case}.Test.php";
         $Test_Case_File = new File($file);
         // ? Fail closed like Suite::autoboot() — a missing or invalid spec
         //   must abort the run, never silently shrink it (`_` = private spec)
         if ($Test_Case_File->exists === false) {
            if (basename($case)[0] === '_') {
               continue;
            }

            throw new Exception("Test case not found: \n {$file}");
         }

         $test = self::load($Test_Case_File);
         // ?
         if ($test instanceof E2ETest === false) {
            throw new Exception("Test case must return a Test instance: \n {$file}");
         }

         $test->index(case: $index + 1, file: $case);
         CAPI::$Tests[self::class][] = $test;
         CAPI::$tests[self::class][] = $case;
      }

      $Suite->tests = CAPI::$tests[self::class];
      // ! No case runs until the harness starts one
      $Suite->case = 0;
   }
   /** Load one Test in an isolated local variable scope. */
   private static function load (File $File): mixed
   {
      return require $File;
   }
   /**
    * Run E2E tests using a mock TCP server.
    *
    * The mock server's listener is bound before the server is forked, so the
    * client's first connection queues on it however late the forked server
    * reaches its first accept; a port that cannot be bound fails the run at
    * once instead of leaving the client to dial nothing.
    *
    * @param int $port Mock server port; `0` takes a free port, which the client dials.
   * @param array<string,mixed>|null $secure Secure SSL/TLS context for mock server (local_cert, local_pk, etc.)
    *
    * @throws RuntimeException When the mock server cannot listen on the port, or cannot be forked.
    *
    * @return bool True if tests completed.
    */
   public static function test (int $port = 9999, #[SensitiveParameter] null|array $secure = null): bool
   {
      Display::show(Display::NONE);

      $Stop = static function (): void {
         if (self::$mock > 0) {
            posix_kill(self::$mock, SIGTERM);
            pcntl_waitpid(self::$mock, $status);
            self::$mock = 0;
         }
      };
      // ! A fail-fast run ends the process inside a case: no `finally` runs there.
      //   A fork that a case makes ends with the same hook, and owns no mock
      $owner = getmypid();
      register_shutdown_function(static function () use ($owner, $Stop): void {
         if (getmypid() === $owner) {
            $Stop();
         }
      });
      // ! Start a mock server at one spec, in place of the one before it
      $Start = static function (int $specIndex) use ($port, $secure, $Stop): int {
         $Stop();

         // ! The listener, bound before the fork: connections queue on it from now on
         $serverContext = $secure !== null
            ? stream_context_create(['ssl' => $secure])
            : stream_context_create();
         $server = @stream_socket_server(
            "tcp://127.0.0.1:{$port}",
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $serverContext
         );
         // ? A mock server that cannot listen fails the run loudly
         if ($server === false) {
            throw new RuntimeException("The HTTP client E2E mock server cannot listen on 127.0.0.1:{$port}: {$errstr} ({$errno}).");
         }
         // ! The port bound (a free one when `0` was asked) is the one the client dials
         $address = (string) stream_socket_get_name($server, false);

         // @ Start mock TCP server in background (fork)
         $process_id = pcntl_fork();
         // ? The child: the mock server, on the inherited listener (blocking, synchronous)
         if ($process_id === 0) {
            self::serving($server, $specIndex, $secure !== null);
            exit(0);
         }

         // ! The listener is the mock server's alone: its connections queue there
         //   until it accepts them, so the client dials at once
         fclose($server);
         if ($process_id === -1) {
            throw new RuntimeException('The HTTP client E2E mock server cannot be forked.');
         }
         self::$mock = $process_id;

         // :
         return (int) substr($address, (int) strrpos($address, ':') + 1);
      };

      // @ Run tests as client
      try {
         self::testing($Start, $secure !== null ? [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
         ] : null);
      }
      finally {
         // @ Cleanup
         $Stop();
      }

      return true;
   }
   /**
    * Serve the mock answers, one connection at a time, until no client comes.
    *
    * @param resource $server The listener.
    * @param int $specIndex The spec whose answer comes first.
    * @param bool $secure Whether the connections are TLS.
    */
   private static function serving ($server, int $specIndex, bool $secure): void
   {
      $requestIndex = 0;

      // @@ Accept one connection at a time (blocking)
      while ($client = @stream_socket_accept($server, 10)) {
         // @@ Enable TLS on accepted client if SSL configured
         if ($secure) {
            $crypto = @stream_socket_enable_crypto(
               $client,
               true,
               STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
            );
            if ($crypto !== true) {
               @fclose($client);
               continue;
            }
         }

         // @@ Serve requests on this connection (keep-alive specs reuse it)
         $serve = true;
         while ($serve) {
            // @@ Read request headers (blocking)
            $input = '';
            while (true) {
               $chunk = @fread($client, 65536);
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $input .= $chunk;
               // @ Check if we have complete HTTP request headers (\r\n\r\n)
               if (strpos($input, "\r\n\r\n") !== false) {
                  break;
               }
            }

            // ? Peer closed between keep-alive requests
            if ($input === '') {
               break;
            }

            // @ Handle Expect: 100-continue — two-phase response
            $has100Continue = stripos($input, 'Expect: 100-continue') !== false;
            if ($has100Continue) {
               // @ Send interim 100 Continue
               @fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");

               // @ Read body (sent after client receives 100)
               $body = '';
               $bodyChunk = @fread($client, 65536);
               if ($bodyChunk !== false && $bodyChunk !== '') {
                  $body = $bodyChunk;
               }
               $input .= $body;
            }

            // @ Get response for this request
            /** @var E2ETest|null $spec */
            $spec = CAPI::$Tests[self::class][$specIndex] ?? null;
            // ? A declared-skipped spec sends no request — step over it, as
            //   the client cursor does
            while ($spec instanceof E2ETest && $spec->skip === true) {
               $specIndex++;
               /** @var E2ETest|null $spec */
               $spec = CAPI::$Tests[self::class][$specIndex] ?? null;
            }

            if ($spec === null) {
               $response = "HTTP/1.1 500 Internal Server Error\r\n\r\n";
            } else if ($spec->responses !== []) {
               // Multi-request test
               $responseFactory = $spec->responses[$requestIndex] ?? null;
               $requestIndex++;
               if ($requestIndex >= count($spec->responses)) {
                  $requestIndex = 0;
                  $specIndex++;
               }

               if ($responseFactory instanceof Closure === false) {
                  $response = "HTTP/1.1 500 Internal Server Error\r\n\r\n";
               } else {
                  $response = $responseFactory($input);
               }
            } else {
               // Single-request test
               $responseFactory = $spec->response;
               $specIndex++;
               $response = $responseFactory($input);
            }

            // @ Send response (string or Generator for chunked/multi-phase sends)
            if ($response instanceof Generator) {
               foreach ($response as $chunk) {
                  @fwrite($client, (string) $chunk); // @phpstan-ignore cast.string
                  usleep(10000); // 10ms between chunks
               }
            } else {
               @fwrite($client, $response);
            }

            // ?: Keep the connection open while a keep-alive spec still has
            //    responses queued for it
            $serve = $spec instanceof E2ETest
               && $spec->keepAlive
               && $requestIndex > 0;
         }

         // @ Allow client to read before we close
         usleep(10000); // 10ms
         @fclose($client);
      }

      @fclose($server);
   }
   /**
    * Run client tests against the mock server (sequential sync mode).
    *
    * Each request completes before the next starts, keeping
    * client and mock server in lock-step order. After a failed case both start
    * again at the case that follows it. After `FAILURES` of them in a row the
    * others are not reached.
    *
    * @param Closure(int): int $Start Starts the mock server at a spec and answers its port.
   * @param array<string,mixed>|null $secure Secure SSL/TLS context options for the client.
    *
    * @return void
    */
   protected static function testing (Closure $Start, #[SensitiveParameter] null|array $secure = null): void
   {
      Display::show(Display::MESSAGE);

      $Suite = CAPI::$Suite;
      $Suite->separate($Suite->name);

      $testFiles = CAPI::$tests[self::class] ?? [];
      $specIndex = 0;

      // ? Both harness arrays must be 1:1 (one spec per test file) — the
      //   parent and the mock-server cursors advance per spec, so any extra
      //   slot silently shifts the mapping and skips trailing specs
      $specs = count(CAPI::$Tests[self::class] ?? []);
      $files = count($testFiles);
      if ($specs !== $files) {
         throw new LogicException(
            "HTTP client E2E harness misaligned: {$specs} spec slot(s) for {$files} test file(s)."
         );
      }

      // ! One HTTP client for every case (lightweight test mode), and its mock server
      $Connect = static function (int $specIndex) use ($Start, $secure): self {
         $HTTP_Client_CLI = new self(self::MODE_TEST);
         $HTTP_Client_CLI->configure(
            new Configs(host: '127.0.0.1', port: $Start($specIndex), secure: $secure)
         );

         return $HTTP_Client_CLI;
      };
      $HTTP_Client_CLI = $Connect($specIndex);

      // # Run each test synchronously (sequential mode)
      // Each request completes before the next starts, keeping
      // client and mock server in lock-step order.
      // ! Lock-step also means a failed spec may leave the mock cursor off by
      //   the requests it did or did not send, and the client with what it was
      //   answered: both start again at the next spec. A fail-fast run stops
      //   there, and any other one when that keeps happening: it says so in the
      //   last failure. `summarize()` settles the specs after it as not reached.
      $failures = 0;
      $Stop = static function () use (&$failures, &$specIndex, $specs): string {
         $failures++;
         $left = $specs - $specIndex;

         return $failures === self::FAILURES && $left > 0
            ? "The harness of the HTTP client stops here: {$failures} cases failed in a row. Not reached: {$left}."
            : '';
      };
      foreach ($testFiles as $index => $value) {
         /** @var E2ETest|null $spec */
         $spec = CAPI::$Tests[self::class][$specIndex] ?? null;

         if (!($spec instanceof E2ETest)) {
            $specIndex++;
            $Suite->skip(file: $value);
            continue;
         }

         // @ Init Test — before the requests, so a throw is blamed on this case
         if ($spec instanceof Test) { // @phpstan-ignore instanceof.alwaysTrue
            $spec->index(case: $spec->case ?? ((int) $index + 1), file: $spec->file ?? $value);
         }

         $Suite->case = $spec->case ?? ((int) $index + 1);

         // ? Declared skipped — the mock steps over it too
         if ($spec->skip === true) {
            $specIndex++;
            $Suite->skip(file: $value);
            continue;
         }

         $Test = $Suite->test($spec);
         if ($Test === null) {
            $specIndex++;
            continue;
         }

         // @ Collect responses
         $responses = [];

         try {
            if ($spec->requests !== []) {
               // @ Multi-request test: send each sub-request synchronously
               foreach ($spec->requests as $requestClosure) {
                  $responses[] = $requestClosure($HTTP_Client_CLI);
               }
            }
            else {
               // @ Single-request test
               $requestClosure = $spec->request;
               $responses[] = $requestClosure($HTTP_Client_CLI);
            }
         }
         catch (Throwable $Throwable) {
            $specIndex++;

            $origin = $Throwable::class;
            $stop = $Stop();
            $Test->fail(
               "request: {$origin}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}"
               . ($stop !== '' ? PHP_EOL . $stop : '')
            );
            if (Suite::$exitOnFailure || $stop !== '') {
               break;
            }
            $HTTP_Client_CLI = $Connect($specIndex);
            continue;
         }

         $specIndex++;

         // @ Assert results
         if (count($responses) > 1) {
            $Test->test(...$responses);
         }
         else {
            $Test->test($responses[0]);
         }

         if ($Test->passed) {
            $failures = 0;
            $Test->pass();
         }
         else {
            $stop = $Stop();
            $Test->fail($stop !== '' ? $Test->AssertionError?->getMessage() . PHP_EOL . $stop : null);
            if (Suite::$exitOnFailure || $stop !== '') {
               break;
            }
            $HTTP_Client_CLI = $Connect($specIndex);
         }
      }

      $Suite->summarize();

      Display::show(Display::MESSAGE);
   }
}
