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
use function array_shift;
use function array_unshift;
use function basename;
use function count;
use function ctype_digit;
use function fclose;
use function fread;
use function fwrite;
use function getmypid;
use function hrtime;
use function in_array;
use function is_resource;
use function is_string;
use function max;
use function microtime;
use function min;
use function mt_rand;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function register_shutdown_function;
use function spl_object_id;
use function str_replace;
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
use function strtotime;
use function strtoupper;
use function substr;
use function time;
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
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Encoder;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Waiting;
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
   // | Timeout
   /** Connection timeout in seconds (0 = no timeout). */
   public int|float $connectTimeout = 30;
   /** Response timeout in seconds (0 = no timeout). */
   public int|float $timeout = 30;
   /**
    * Maximum raw response bytes (headers + body) per request — 16 MiB by default, on HTTP/1.1
    * and HTTP/2 alike. `0` removes the limit (an explicit opt-out). Past it the request fails
    * with code 0 and status `'Response Too Large'`; on HTTP/1.1 a declared `Content-Length` past
    * it fails before its body is downloaded (HTTP/2 counts the bytes as they arrive). The
    * response head has its own fixed cap (`Decoder_::MAX_HEADER_BYTES`), whatever this allows.
    */
   public int $maxResponseBytes = 16_777_216;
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
    * Maximum interim (1xx) responses accepted before the final one, per HTTP/1.1 response leg
    * (a redirect leg and a retry count from zero). RFC 9110 sets no maximum; past this one the
    * request fails with code 0 and status `'Invalid Response'` (never retried), so an origin
    * cannot stream interims forever. HTTP/2 interims are not counted.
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
    */
   public null|bool $enableHTTP2 = null;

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
   public int $bytesReceived = 0;
   // # Pool
   /** Per-origin connection pool (sync/batch modes). */
   public protected(set) Pool $Pool;
   /** @var array<int,Request> Requests queued beyond the pool capacity (batch overflow) */
   protected array $Queue = [];
   /** Whether the queue waits with nothing in flight that could free capacity: its response windows are open. */
   private bool $starved = false;
   /** Whether the pool minimum was already warmed up. */
   private bool $warmed = false;
   // # Tests
   /**
    * How many cases in a row may fail before the harness of the tests stops: a
    * client that lost its answers waits its whole timeout in every one of them.
    */
   private const int FAILURES = 3;
   /** The mock server that `test()` forked last, `0` when none runs. */
   private static int $mock = 0;
   // # Retry
   /** Retry re-dispatches scheduled on the event loop. */
   protected int $retrying = 0;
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
   /** Next Request for the connect callback (set before connect()) */
   protected null|Request $nextRequest = null;
   /** Cached Request template for event-driven reuse (avoids allocation per cycle) */
   protected null|Request $cachedRequest = null;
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
   // # Parked drain (adopted reactor)
   /** @var null|resource Episode notifier read end — the parked Fiber waits on it. */
   private $Notify = null;
   /** @var null|resource Episode notifier write end — wake() signals it. */
   private $Notified = null;
   /** Whether a drain episode is parked on this client. */
   public bool $parked {
      get => $this->Notify !== null;
   }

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
    * Another host, port or TLS options end every request not answered yet (code 0): it was
    * made for the previous origin and does not go to the new one. `drain()` first to keep them.
    * Three cases are not covered: an event-driven client keeps the connection it is using, and
    * sends the next request on it; on an adopted reactor, a connection still opening in a Fiber
    * stays in use for the new origin; and a call made by the loop while a synchronous
    * `request()` waits is undone when that request returns.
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

      // ! Client — the resolution below rewrites `$secure` before the
      //   transport is ever handed it
      $host = $Config->host;
      $secure = $Config->secure;
      $pool = $Config->pool;
      $enableHTTP2 = $Config->enableHTTP2;

      // @ Auto-set peer_name for hostname verification if secure transport is enabled
      if ($secure !== null && !isset($secure['peer_name'])) {
         $secure['peer_name'] = $host;
      }

      // # HTTP/2
      if ($enableHTTP2 !== null) {
         $this->enableHTTP2 = $enableHTTP2;
      }
      // @ Offer h2 via TLS-ALPN unless HTTP/2 is disabled
      if ($secure !== null && $this->enableHTTP2 !== false) {
         $secure['alpn_protocols'] ??= 'h2,http/1.1';
      }

      // ? Another origin, or other TLS options: what is pending or queued was made for
      //   the previous one, credentials included. It fails here, before the host changes
      if (
         $this->eventDriven === false
         && ($this->host !== $Config->host || $this->port !== $Config->port || $this->secure !== $secure)
      ) {
         $this->scrap();
      }

      parent::adopt($Config);

      // ! The resolved context (peer name, ALPN offer) replaces the raw one the
      //   transport just adopted.
      $this->secure = $secure;

      // ---
      // ! The pool is per-origin by construction: reconfiguring retires every
      //   pooled connection from the previous origin.
      $Retired = $this->Pool->busy + $this->Pool->idle;

      // ? Keep the previous pool bounds when none are given (redirect reconfigure)
      $pool ??= ['min' => $this->Pool->min, 'max' => $this->Pool->max];

      // ! Replaced before the connections close: the disconnect hook sends an unsent
      //   request of the same origin again, and its new connection belongs to this pool
      $this->Pool = new Pool($pool);
      $this->warmed = false;

      foreach ($Retired as $Connection) {
         $Connection->close();
      }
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
    * @param Event&BackedEnum $Event The event to listen to.
    * @param Closure $Callback The event callback.
    *
    * @return self
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback
   ): self
   {
      if ($Event instanceof Events === false) {
         throw new InvalidArgumentException('Invalid HTTP Client event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }
      $this->Events[$Event->value] = true;

      // ? The two ownership models are exclusive: event-driven owns its loop
      if ($this->owned === false) {
         throw new LogicException('An adopted-reactor client cannot enter event-driven mode.');
      }

      // @ Mark as event-driven mode
      $this->eventDriven = true;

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
         // @ Call user's connect hook if set
         if ($HTTP_Client_CLI->httpOnConnect !== null) {
            ($HTTP_Client_CLI->httpOnConnect)($Socket, $Connection);
         }

         $Template = $HTTP_Client_CLI->nextRequest;

         // # HTTP/2 negotiation (sync/batch modes)
         if ($HTTP_Client_CLI->eventDriven === false) {
            $h2 = false;
            if ($Connection->encrypted) {
               // @ TLS: honor the ALPN-negotiated protocol
               $meta = stream_get_meta_data($Socket);
               $h2 = ($meta['crypto']['alpn_protocol'] ?? '') === 'h2';
            }
            else if ($HTTP_Client_CLI->enableHTTP2 === true) {
               // @ Cleartext: h2c prior knowledge (explicit opt-in)
               $h2 = true;
            }

            if ($h2) {
               $socketId = (int) $Socket;

               // ! One Session per h2 connection — the constructor queues the
               //   client preface + SETTINGS into its outbox
               $Session = new Session;
               $Session->limit = $HTTP_Client_CLI->maxResponseBytes;
               $Session->quota = $HTTP_Client_CLI->maxControlBytes;
               $HTTP_Client_CLI->Sessions[$socketId] = $Session;

               $HTTP_Client_CLI->Pool->attach(
                  $Connection,
                  capacity: $Session->capacity,
                  busy: $Template !== null
               );

               if ($Template !== null) {
                  $HTTP_Client_CLI->nextRequest = null;

                  // ? A fresh Session refusing the stream is a permanent
                  //   per-request failure (header list beyond the peer cap)
                  if ($HTTP_Client_CLI->submit($Session, $socketId, $Template) === 0) {
                     $Template->Response->code = 0;
                     $Template->Response->status = 'Request Header Fields Too Large';
                     $Template->completed = true;
                     $HTTP_Client_CLI->unwatch($Template);
                     $Template->connectionState = 'idle';

                     $HTTP_Client_CLI->Pool->release($Connection);
                  }
               }

               // @ Ship preface + SETTINGS (+ HEADERS/DATA) in one write
               $HTTP_Client_CLI->flush($Session, $Connection);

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

         // @ Event-driven: nextRequest is a shared template — keep it for other
         //   connections. Create a per-socket Request for decode state tracking.
         // @ Sync/batch: one-to-one mapping — consume nextRequest.
         if ($HTTP_Client_CLI->eventDriven) {
            $Request = new Request;
            $Request($Template->method, $Template->URI);
            $Request->connectionState = 'waiting';

            $HTTP_Client_CLI->send($Request, $Connection, $Template);
         }
         else {
            $HTTP_Client_CLI->nextRequest = null;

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
         if ($Request === null) {
            return;
         }

         // @ Accumulate new bytes into per-request pending buffer
         $newBytes = $Connection->input;
         $newSize = strlen($newBytes);

         if ($newSize > 0) {
            $HTTP_Client_CLI->bytesReceived += $newSize;
            $Request->bytesReceived += $newSize;

            if (
               $HTTP_Client_CLI->maxResponseBytes > 0
               && $Request->bytesReceived > $HTTP_Client_CLI->maxResponseBytes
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

            $Request->pendingBuffer = substr($buffer, (int) $parsed['consumed']);

            // @ 100 Continue: server accepted Expect, now send deferred body
            if ($parsed['code'] === 100
               && $Request->connectionState === 'waiting-100-continue'
            ) {
               $Connection->output = $Request->Body->raw;
               $Request->connectionState = 'waiting';
               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
               $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE, $Connection);
               return;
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

         // @ Handle chunked transfer complete
         if (isSet($parsed['complete'])) {
            $Request->Response->Body->raw = (string) $parsed['body'];
            $Request->Response->Body->length = (int) $parsed['bodyLength'];
            $Request->Response->Body->downloaded = (int) $parsed['bodyLength'];
            $Request->Response->Body->waiting = false;

            // @ Restore any pipelined bytes after the chunked body
            $Request->pendingBuffer = (string) $parsed['leftover'];

            // @ Restore default decoder
            $Request->Decoder = new Decoder_;
         }
         else {
            $consumed = (int) $parsed['consumed'];

            // @ Populate Response DTO from parsed data
            $Response = $Request->Response;
            $Response->protocol = (string) $parsed['protocol'];
            $Response->code = (int) $parsed['code'];
            $Response->status = (string) $parsed['status'];
            $Response->closeConnection = (bool) $parsed['closeConnection'];

            $Response->Header->define((string) $parsed['headerRaw']);
            $Response->Header->build();
            $Response->Body->raw = (string) $parsed['bodyRaw'];
            $Response->Body->length = (int) $parsed['bodyLength'];
            $Response->Body->downloaded = (int) $parsed['bodyDownloaded'];
            $Response->Body->waiting = (bool) $parsed['bodyWaiting'];

            // ? A declared Content-Length past the cap fails now, before its
            //   body is downloaded (chunked sizes already fail fast) — counted
            //   like the wire guard: every byte already read that is not body
            //   (the head, any interim) plus the declared body
            if (
               $parsed['bodyWaiting']
               && $parsed['chunked'] === false
               && $HTTP_Client_CLI->maxResponseBytes > 0
               && $Request->bytesReceived - (int) $parsed['bodyDownloaded'] + (int) $parsed['bodyLength']
                  > $HTTP_Client_CLI->maxResponseBytes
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
               $Chunked = new Decoder_Chunked($HTTP_Client_CLI->maxResponseBytes);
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

               if ($chunkedResult !== null) {
                  $Request->Response->Body->raw = (string) $chunkedResult['body'];
                  $Request->Response->Body->length = (int) $chunkedResult['bodyLength'];
                  $Request->Response->Body->downloaded = (int) $chunkedResult['bodyLength'];
                  $Request->Response->Body->waiting = false;
                  $Request->pendingBuffer = (string) $chunkedResult['leftover'];
                  $Request->Decoder = new Decoder_;
                  // @ Fall through to fire response callback
               }
               else {
                  // @ Still incomplete, wait for more data
                  return;
               }
            }
            else if ($parsed['bodyWaiting']) {
               // @ Body not yet complete: hand it off to the collector with the
               //   bytes already read — the head is never parsed again, and the
               //   collector owns every body byte from here (H-HCLI-4). A
               //   Content-Length body waits for its length; a close-delimited
               //   one (length === downloaded) for the connection close.
               $Request->pendingBuffer = '';
               $Request->Decoder = new Decoder_Waiting(
                  $Response->Body->length === $Response->Body->downloaded
                     ? null
                     : $Response->Body->length,
                  $Response->Body->raw
               );

               return;
            }
            else {
               // @ Slice consumed bytes; preserve any pipelined/leftover bytes
               $Request->pendingBuffer = $consumed >= $size ? '' : substr($buffer, $consumed);
            }
         }

         // @ Response complete — a redirect is decided once, before anything
         //   about the Request moves (M3)
         $target = $HTTP_Client_CLI->redirect($Request, $Request->Response->closeConnection);

         // ? Refused, past the hop cap or a downgrade: the request fails loudly
         if (is_string($target)) {
            $HTTP_Client_CLI->reject($Request, $Connection, $socketId, $target, $receivedNS);
            return;
         }

         if ($target !== null) {
            $Request->pendingBuffer = '';
            $Request->Decoder = new Decoder_;

            if ($target['same'] && $Request->Response->closeConnection === false) {
               // @ Same origin + keep-alive: reuse the connection
               $Request->Response->reset();
               $Request->connectionState = 'waiting';
               // ! Each redirect leg gets its own maxResponseBytes budget
               $Request->bytesReceived = 0;
               $Request->interims = 0;

               $HTTP_Client_CLI->send($Request, $Connection);
            }
            else {
               // @ Another connection: the sync follow() loop re-dials. halt()
               //   (not a bare destroy) keeps batch siblings and scheduled
               //   retries alive.
               $Request->connectionState = 'redirect';
               $Request->redirectTarget = $target;
               unset($HTTP_Client_CLI->pendingRequests[$socketId]);
               $Connection->close();
               $HTTP_Client_CLI->halt();
            }

            return;
         }

         // @ Response complete — branch by mode
         if ($HTTP_Client_CLI->eventDriven) {
            // @ Event-driven: fire hook, reuse connection
            $Request->connectionState = 'idle';

            if ($HTTP_Client_CLI->onResponse !== null) {
               ($HTTP_Client_CLI->onResponse)($Request, $Request->Response, $receivedNS);
            }

            // @ Handle connection close
            if ($Request->Response->closeConnection) {
               unset($HTTP_Client_CLI->pendingRequests[$socketId]);
               $Connection->close();
               return;
            }

            // @ Auto-send next request if callback queued one via request()
            if ($HTTP_Client_CLI->nextRequest !== null) {
               $next = $HTTP_Client_CLI->nextRequest;

               // ? The response callback receives this same mutable Request.
               //   Revalidate after it returns and before consuming the queued
               //   request or changing transport.
               if (Request::check($next->method, $next->URI, $next->protocol) === false) {
                  throw new InvalidArgumentException('Invalid HTTP client request-line.');
               }
               $HTTP_Client_CLI->nextRequest = null;

               // @ Reuse existing Request object when method+URI match (avoid allocation)
               if ($next->method === $Request->method && $next->URI === $Request->URI) {
                  $Request->pendingBuffer = '';
                  $Request->connectionState = 'waiting';
                  $Request->completed = false;
                  $Request->bytesReceived = 0;
                  $Request->interims = 0;
                  // ! A new logical request on the same object: its redirect
                  //   budget starts over
                  $Request->redirectCount = 0;
                  // @ Skip Response->reset() — a memo hit skips repopulation,
                  // so Response retains correct data from previous cycle
                  // $Request stays in pendingRequests[$socketId]
               }
               else {
                  $HTTP_Client_CLI->pendingRequests[$socketId] = $next;
               }

               // @ Reuse the memoized encoding — valid only for this very
               //   Request at the origin its bytes were built for (HCLI-4/5)
               $memo = $HTTP_Client_CLI->recall($next);
               if ($memo !== null) {
                  $Connection->output = $memo;
               }
               else {
                  $headerRaw = $next->Header->build();
                  $length = null;

                  // @ Detect Expect: 100-continue — send headers only, defer body
                  if (stripos($headerRaw, 'Expect: 100-continue') !== false
                     && $next->Body->raw !== ''
                  ) {
                     $Connection->output = $HTTP_Client_CLI->Encoder::encode(
                        $next->method,
                        $next->URI,
                        $next->protocol,
                        $headerRaw,
                        host: $HTTP_Client_CLI->host ?? '127.0.0.1',
                        port: $HTTP_Client_CLI->port ?? 80,
                        length: $length
                     );
                     $next->connectionState = 'waiting-100-continue';
                  }
                  else {
                     $Connection->output = $HTTP_Client_CLI->Encoder::encode(
                        $next->method,
                        $next->URI,
                        $next->protocol,
                        $headerRaw,
                        $next->Body->raw,
                        $HTTP_Client_CLI->host ?? '127.0.0.1',
                        $HTTP_Client_CLI->port ?? 80,
                        $length
                     );

                     $HTTP_Client_CLI->remember($next, $Connection->output);
                  }
               }

               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
               $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE, $Connection);
            }
         }
         else {
            // @ Sync/batch: mark complete, release the connection to the pool
            $Request->completed = true;
            $HTTP_Client_CLI->unwatch($Request);
            $Request->connectionState = 'idle';
            unset($HTTP_Client_CLI->pendingRequests[$socketId]);

            if ($Request->Response->closeConnection) {
               // @ close() fires the disconnect hook: pool drop + promote + halt
               $Connection->close();
            }
            else {
               // @ Park the connection idle — it leaves the select sets;
               //   liveness is re-checked at acquire()
               $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_READ);
               $HTTP_Client_CLI->Pool->release($Connection);
            }

            // @ Feed queued requests into the freed capacity
            $HTTP_Client_CLI->promote();

            // ? Stop the loop when no pending work remains
            $HTTP_Client_CLI->halt();
         }
      };

      // @ After write completes, switch to read mode
      $this->onDataWrite = function ($Socket, $Connection) use ($HTTP_Client_CLI) {
         $HTTP_Client_CLI->Event->del($Socket, $HTTP_Client_CLI->Event::EVENT_WRITE);
         $HTTP_Client_CLI->Event->add($Socket, $HTTP_Client_CLI->Event::EVENT_READ, $Connection);

         if ($HTTP_Client_CLI->httpOnWrite !== null) {
            // ? The third argument is the exact logical Request whose final
            //   encoded byte just reached the socket API. Existing callbacks
            //   that declare fewer arguments remain valid in PHP.
            $Request = $HTTP_Client_CLI->pendingRequests[$Connection->id] ?? null;
            ($HTTP_Client_CLI->httpOnWrite)($Socket, $Connection, $Request);
         }
      };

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

         // # HTTP/2: fail every in-flight stream of the dead Session
         $Session = $HTTP_Client_CLI->Sessions[$Connection->id] ?? null;
         if ($Session !== null) {
            unset($HTTP_Client_CLI->Sessions[$Connection->id]);

            foreach ($HTTP_Client_CLI->pendingStreams[$Connection->id] ?? [] as $PendingRequest) {
               $PendingRequest->Response->code = 0;
               $PendingRequest->Response->status = 'Connection Closed';
               $PendingRequest->completed = true;
               $HTTP_Client_CLI->unwatch($PendingRequest);
               $PendingRequest->connectionState = 'idle';
            }
            unset($HTTP_Client_CLI->pendingStreams[$Connection->id]);

            $HTTP_Client_CLI->promote();
            $HTTP_Client_CLI->halt();

            return;
         }

         $Request = $HTTP_Client_CLI->pendingRequests[$Connection->id] ?? null;
         if ($Request !== null) {
            $Response = $Request->Response;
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
               $Response->Body->waiting = false;
               $Request->completed = true;
               $HTTP_Client_CLI->unwatch($Request);
               $Request->connectionState = 'idle';
               unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);

               if ($HTTP_Client_CLI->eventDriven && $HTTP_Client_CLI->onResponse !== null) {
                  ($HTTP_Client_CLI->onResponse)($Request, $Response, $completedNS);
               }
            }
            else if (
               $HTTP_Client_CLI->eventDriven === false
               && $Request->reused
               && $Request->replayed === false
               && $Request->bytesReceived === 0
               && (
                  in_array(strtoupper($Request->method), self::IDEMPOTENT, true)
                  || $HTTP_Client_CLI->compare($Request, $Connection)
               )
            ) {
               // ! Stale-reuse replay (keep-alive race): a request dispatched on
               //   a REUSED pooled connection that died before ANY response byte
               //   is re-dispatched once, without consuming maxRetries. The
               //   origin may have read it before it closed: only an idempotent
               //   method goes out again — or any method, while the connection
               //   still holds every byte of the request (none was sent)
               $Request->replayed = true;
               $Request->reused = false;
               unset($HTTP_Client_CLI->pendingRequests[$Connection->id]);

               $Request->pendingBuffer = '';
               $Request->Response->reset();
               $Request->Decoder = new Decoder_;
               $Request->connectionState = 'waiting';
               $Request->completed = false;

               if ($HTTP_Client_CLI->replay($Request) === false) {
                  // ? Replay dial failed — surface the transport failure
                  $Response->code = 0;
                  $Response->status = 'Connection Closed';
                  $Request->completed = true;
                  $HTTP_Client_CLI->unwatch($Request);
                  $Request->connectionState = 'idle';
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

               if ($HTTP_Client_CLI->eventDriven && $HTTP_Client_CLI->onResponse !== null) {
                  ($HTTP_Client_CLI->onResponse)($Request, $Response, $completedNS);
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
    * @return null|array{host: string, name: string, port: int, path: string, secure: bool, same: bool}
    *         The target — `host` as dialed, `name` in comparison form, `same`
    *         when scheme, host and port all match the current leg — or null
    *         when it is not an http(s) URI this client may request.
    */
   private function resolve (
      string $location,
      string $currentURI,
      string $method,
      string $protocol
   ): null|array
   {
      // ! The current leg is the base — the asterisk-form targets the origin itself
      $Base = $this->anchor($currentURI === '*' ? '' : $currentURI);
      $Target = $Base?->resolve($location);

      // ? Only http(s) is requested as HTTP, never with credentials in the
      //   authority (RFC 9110 §4.2.4) — anything else is not a target
      if (
         $Base === null
         || $Target === null
         || ($Target->scheme !== 'http' && $Target->scheme !== 'https')
         || $Target->userinfo !== null
      ) {
         return null;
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
         return null;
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
    * Decide one redirect — the single decision point of HTTP/1.1 and HTTP/2,
    * run on a complete response before anything about its Request moves.
    *
    * @param Request $Request The request whose Response is complete.
    * @param bool $closing Whether its connection closes after this response.
    *
    * @return null|string|array{host: string, name: string, port: int, path: string, secure: bool, same: bool}
    *         null: not followed, the Response is final; a string: the request
    *         fails with code 0 and this status; the target: followed — the
    *         Request is already rewritten for it.
    */
   private function redirect (Request $Request, bool $closing): null|string|array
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

      // ! 301/302/303 turn into GET (HEAD stays HEAD); 307/308 keep the
      //   method and the body (RFC 9110 §15.4)
      $changing = $code === 301 || $code === 302 || $code === 303;
      $method = $changing && $Request->method !== 'HEAD' ? 'GET' : $Request->method;

      // ? A Location this client may not request is never a silent final 3xx
      $target = $this->resolve($location, $Request->URI, $method, $Request->protocol);
      if ($target === null) {
         return 'Redirect Refused';
      }

      // ? The hop cap fails loudly
      if ($Request->redirectCount >= $this->maxRedirects) {
         return 'Too Many Redirects';
      }

      // ? A step down from https to http would put the headers and body a
      //   307/308 replays on the wire in the clear — refused by default, per hop
      if ($this->secure !== null && $target['secure'] === false && $this->allowInsecureRedirect === false) {
         return 'Insecure Redirect';
      }

      // ? The caller's destination policy — a throw refuses too
      if ($this->Redirection !== null) {
         try {
            $allowed = ($this->Redirection)($target['name'], $target['port'], $target['secure']);
         }
         catch (Throwable) {
            $allowed = false;
         }

         if ($allowed !== true) {
            return 'Redirect Refused';
         }
      }

      // ? Event-driven and batch modes cannot re-dial: a hop the verdicts above
      //   allow but that needs another connection is delivered as the final 3xx
      if (($target['same'] === false || $closing) && ($this->eventDriven || $this->batching)) {
         return null;
      }

      // @ Followed — only now does the Request change
      $Request->redirectCount++;
      if ($Request->originalMethod === '') {
         $Request->originalMethod = $Request->method;
         $Request->originalBody = $Request->Body->raw;
      }
      if ($changing) {
         $Request->method = $method;
         $Request->clear();
      }

      // ! Headers belong to the origin that received them (compared with the
      //   previous leg, so a return trip never gets them back): another origin
      //   receives only the allowlist, plus the fields of a replayed body
      if ($target['same'] === false) {
         $portable = [];
         foreach ($this->crossOriginHeaders as $name) {
            $portable[] = strtolower($name);
         }
         $replayed = $Request->Body->raw !== '';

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
   private function remember (Request $Request, string $wire): void
   {
      $Request->encoded = $wire;
      $Request->encodedHost = $this->host;
      $Request->encodedPort = $this->port;

      $this->Encodings[$Request] = [
         'wire' => $wire,
         'host' => $this->host,
         'port' => $this->port,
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
    *
    * @return void
    */
   private function send (Request $Request, Connection $Connection, null|Request $Template = null): void
   {
      // !
      $Template ??= $Request;
      $Socket = $Connection->Socket;

      // ? Validate before registering ownership or changing request timing.
      if (Request::check($Template->method, $Template->URI, $Template->protocol) === false) {
         throw new InvalidArgumentException('Invalid HTTP client request-line.');
      }

      $this->pendingRequests[$Connection->id] = $Request;

      // @ Track when request was sent for timeout detection
      $Request->sentAt = microtime(true);

      // @ Reuse the memoized encoding: the same Request object, re-dispatched
      //   to the origin its bytes were built for (event-driven hot path)
      $memo = $this->eventDriven ? $this->recall($Template) : null;
      if ($memo !== null) {
         $Connection->output = $memo;
      }
      else {
         $headerRaw = $Template->Header->build();
         $length = null;

         // @ Detect Expect: 100-continue — send headers only, defer body
         if (stripos($headerRaw, 'Expect: 100-continue') !== false
            && $Template->Body->raw !== ''
         ) {
            $Connection->output = $this->Encoder::encode(
               $Template->method,
               $Template->URI,
               $Template->protocol,
               $headerRaw,
               host: $this->host ?? '127.0.0.1',
               port: $this->port ?? 80,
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
               $this->host ?? '127.0.0.1',
               $this->port ?? 80,
               $length
            );

            // ! Memoized on the Request, not on a method+URI key: the bytes
            //   carry this object's headers, body and origin (HCLI-5). The
            //   Expect path is deliberately excluded — replaying its
            //   headers-only encoding would skip the 100-continue state.
            if ($this->eventDriven) {
               $this->remember($Template, $Connection->output);
            }
         }
      }

      $this->Event->del($Socket, $this->Event::EVENT_READ);
      $this->Event->add($Socket, $this->Event::EVENT_WRITE, $Connection);

      // @ Every dispatch arms its own response deadline (sync/batch)
      if ($this->eventDriven === false) {
         $this->watch($Request);
      }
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
    * Open an HTTP/2 stream for a Request on a negotiated Session.
    *
    * @param Session $Session The h2 connection engine.
    * @param int $socketId The connection socket ID.
    * @param Request $Request The request to submit.
    *
    * @return int The allocated stream ID, or 0 when the Session cannot open.
    */
   private function submit (Session $Session, int $socketId, Request $Request): int
   {
      // !
      $scheme = $this->secure !== null ? 'https' : 'http';
      $host = $this->host ?? '127.0.0.1';
      $port = $this->port ?? 80;
      $default = $scheme === 'https' ? 443 : 80;
      $authority = $port === $default ? $host : "{$host}:{$port}";

      // @ Open the stream (HEADERS[+DATA] queued into the Session outbox)
      $stream = $Session->open(
         $Request->method,
         $scheme,
         $authority,
         $Request->URI,
         $Request->headers,
         $Request->Body->raw
      );

      // ? No capacity / closing Session
      if ($stream === 0) {
         return 0;
      }

      $this->pendingStreams[$socketId][$stream] = $Request;
      $Request->sentAt = microtime(true);

      // @ Every dispatch arms its own response deadline
      $this->watch($Request);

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
      // ? Nothing queued
      if ($Session->outbox === '') {
         return;
      }

      $Connection->output .= $Session->outbox;
      $Session->outbox = '';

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
      $Session = $this->Sessions[$Connection->id] ?? null;

      // ?: HTTP/1.1 — one request per connection
      if ($Session === null) {
         $Request->reused = true;
         $this->send($Request, $Connection);

         return true;
      }

      // @ HTTP/2 — one stream on the multiplexed Session
      $stream = $this->submit($Session, $Connection->id, $Request);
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

      // @ Feed the engine — the transport backlog bounds the peer-induced debt
      $ok = $Session->feed($input, strlen($Connection->output));

      // @ Sync the pool stream capacity with the (possibly updated) peer SETTINGS
      $this->Pool->cap($Connection, max(1, $Session->capacity + $Session->opened));

      // @ Route completed exchanges
      if ($Session->done !== []) {
         $done = $Session->done;
         $Session->done = [];

         foreach ($done as $stream => $record) {
            $Request = $this->pendingStreams[$socketId][$stream] ?? null;
            if ($Request === null) {
               continue;
            }

            unset($this->pendingStreams[$socketId][$stream]);
            if (($this->pendingStreams[$socketId] ?? []) === []) {
               unset($this->pendingStreams[$socketId]);
            }

            $this->conclude($Request, $record, $Session, $Connection, $socketId);
         }
      }

      // @ Ship control frames / drained request-body backlog
      $this->flush($Session, $Connection);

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

         return;
      }

      // @ Feed queued requests into any freed capacity
      $this->promote();

      // ? Stop the loop when no pending work remains
      $this->halt();
   }

   /**
    * Conclude one HTTP/2 exchange: populate the Response, handle redirects
    * and retryable stream errors, release the pool stream.
    *
    * @param Request $Request The concluded request.
    * @param array{stream:int,code:int,headerRaw:string,body:string,error:null|Errors,retryable:bool,status:null|string} $record
    * @param Session $Session The h2 connection engine.
    * @param Connection $Connection The transport connection.
    * @param int $socketId The connection socket ID.
    *
    * @return void
    */
   private function conclude (
      Request $Request,
      array $record,
      Session $Session,
      Connection $Connection,
      int $socketId
   ): void
   {
      $Response = $Request->Response;

      // # Stream error
      if ($record['error'] !== null) {
         $this->Pool->release($Connection);

         // ! A stream the server refused (REFUSED_STREAM / past a GOAWAY point)
         //   was provably never processed — transparently re-dispatch it once,
         //   any method, without consuming maxRetries.
         // ? A connection error found HERE proves nothing about what the server
         //   did with the request: only an idempotent method goes out again
         if (
            $record['retryable']
            && $Request->replayed === false
            && (
               $record['error'] === Errors::RefusedStream
               || in_array(strtoupper($Request->method), self::IDEMPOTENT, true)
            )
         ) {
            $Request->replayed = true;
            $Request->Response->reset();
            $Request->connectionState = 'waiting';
            $Request->completed = false;

            if ($this->replay($Request)) {
               return;
            }
         }

         // ! A local cancel names its own failure — the response cap reports
         //   'Response Too Large' (deterministic, never retried), not the
         //   RST_STREAM code it sent
         $Response->code = 0;
         $Response->status = $record['status'] ?? "HTTP/2 Stream Error: {$record['error']->name}";
         $Request->completed = true;
         $this->unwatch($Request);
         $Request->connectionState = 'idle';

         return;
      }

      // # Response
      $Response->protocol = 'HTTP/2';
      $Response->code = $record['code'];
      $Response->status = ''; // h2 has no reason-phrase
      $Response->closeConnection = false;
      $Response->Header->define($record['headerRaw']);
      $Response->Header->build();
      $Response->Body->raw = $record['body'];
      $Response->Body->length = strlen($record['body']);
      $Response->Body->downloaded = strlen($record['body']);
      $Response->Body->waiting = false;

      // # Redirect — the same decision point as the HTTP/1.1 path
      $target = $this->redirect($Request, closing: false);
      if (is_string($target)) {
         // ? Refused, past the hop cap or a downgrade: the request fails loudly
         $Response->code = 0;
         $Response->status = $target;
      }
      else if ($target !== null) {
         if ($target['same']) {
            // @ Same origin: a NEW stream on the same Session (the finished
            //   stream and the new one cancel out in the pool accounting)
            $Response->reset();
            $Request->connectionState = 'waiting';

            if ($this->submit($Session, $socketId, $Request) !== 0) {
               return;
            }
         }

         // @ Cross-origin (or no capacity): finish here — the sync
         //   follow() loop reconfigures and re-dials
         $Request->connectionState = 'redirect';
         $Request->redirectTarget = $target;
      }

      // # Completion
      $this->Pool->release($Connection);

      $Request->completed = true;
      $this->unwatch($Request);
      if ($Request->connectionState !== 'redirect') {
         $Request->connectionState = 'idle';
      }

   }

   /**
    * Warm the pool up to its configured minimum (lazy, first request only).
    *
    * @return void
    */
   private function warm (): void
   {
      // ? Warm-up runs once per configuration, sync/batch modes only
      if ($this->warmed || $this->eventDriven) {
         return;
      }
      $this->warmed = true;

      // @@ Dial the configured minimum sequentially (blocking TCP+TLS)
      while ($this->Pool->created < $this->Pool->min) {
         $this->nextRequest = null; // idle attach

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

      // ? Nothing queued: the case of almost every response
      if ($this->Queue === []) {
         return;
      }

      // ! Held: a request taken off the queue is in no pending map until it is placed
      $this->placing++;

      try {
         // @@
         $attempts = 0;
         do {
            $Connection = $this->Pool->acquire();
            // ? No capacity — wait for the next release
            if ($Connection === null && $this->Pool->created >= $this->Pool->max) {
               break;
            }

            $starved = $this->starved;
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
               if ($this->dispatch($Request, $Connection)) {
                  continue;
               }

               // ? Retired connection / capacity race — put it back; retry
               //   within a bounded number of passes (retired connections
               //   leave the pool, so each pass makes progress)
               $spent = ++$attempts > $this->Pool->max;
               if ($spent === false || $this->Pool->created >= $this->Pool->max) {
                  array_unshift($this->Queue, $Request);
                  // ? Closing the retired connection, dispatch() ran a nested promotion:
                  //   its limit() did not see this request
                  if ($this->starved !== $starved) {
                     $this->watch($Request, queued: $this->starved === false);
                  }
                  if ($spent) {
                     break;
                  }

                  continue;
               }
               // : No connection takes it, and the pool has room: dialed below, as request() does
            }

            if ($this->dial($Request) === false) {
               // ? Dial failed — surface the failure and try the next queued
               $Request->Response->code = 0;
               $Request->Response->status = 'Connection Failed';
               $Request->completed = true;
               $this->unwatch($Request);
            }
         }
         while ($this->Queue !== []);

         // ? Asked here too: with a request in flight, a promotion does not pay for the call
         if ($this->starved || ($this->pendingRequests === [] && $this->pendingStreams === [])) {
            $this->limit();
         }
      }
      finally {
         $this->placing--;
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
         && $this->retrying === 0
         && $this->dialing === 0;

      // ? Only a change arms: a server that keeps sending frames must not renew the windows
      if ($starved === $this->starved) {
         return;
      }
      $this->starved = $starved;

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
    *
    * @return bool False when no connection could be dialed — the caller fails it.
    */
   private function replay (Request $Request): bool
   {
      $this->placing++;

      try {
         $Connection = $this->Pool->acquire();
         if ($Connection !== null && $this->dispatch($Request, $Connection)) {
            return true;
         }

         if ($this->Pool->created < $this->Pool->max) {
            return $this->dial($Request);
         }

         // ? Pool momentarily full — queue for the next promotion (the owner
         //   Fiber makes it on an adopted reactor)
         $this->Queue[] = $Request;
         $this->watch($Request, queued: $this->starved === false);
         $this->limit();
         $this->wake();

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
    * Halt the event loop when no pending client work remains.
    *
    * @return void
    */
   protected function halt (): void
   {
      // ? Pending work keeps the loop running
      if (
         $this->pendingRequests !== []
         || $this->pendingStreams !== []
         || $this->Queue !== []
         || $this->retrying > 0
         || $this->dialing > 0
      ) {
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
    * Wake the parked drain episode, if one is open.
    */
   private function wake (): void
   {
      if ($this->Notified !== null) {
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
    */
   private function reject (Request $Request, Connection $Connection, int $socketId, string $status, int $receivedNS): void
   {
      // !
      $Response = $Request->Response;
      $Response->code = 0;
      $Response->status = $status;
      $this->settle($Request);

      $Request->completed = true;
      $this->unwatch($Request);
      $Request->connectionState = 'idle';
      unset($this->pendingRequests[$socketId]);

      // @ Event-driven: the failure IS the response callback
      if ($this->eventDriven && $this->onResponse !== null) {
         ($this->onResponse)($Request, $Response, $receivedNS);
      }

      // @ close() fires the disconnect hook: pool drop + promote + halt
      $Connection->close();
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
         $Body->raw = $drained['body'];
         $Body->downloaded = strlen($drained['body']);
         $Request->Decoder = new Decoder_;

         return;
      }
      // ? Only a waiting body has bytes outside the Response
      if ($Decoder instanceof Decoder_Waiting === false) {
         return;
      }

      // @
      $drained = $Decoder->drain();
      $Body = $Request->Response->Body;
      $Body->raw = $drained['body'];
      $Body->downloaded = strlen($drained['body']);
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
      $this->starved = false;

      // @ Queued — never dispatched
      foreach ($Queued as $Request) {
         $this->fail($Request);
      }

      // @ Retry campaigns — cancel each armed backoff and settle its request
      foreach ($Retrying as $campaign) {
         $this->Event->cancel($campaign['timer']);
         $this->retrying--;
         $this->fail($campaign['Request']);
      }
      if ($this->retrying < 0) {
         $this->retrying = 0;
      }

      // @ h1 in flight — fail, then close (the hook finds nothing to replay)
      foreach ($Pending as $socketID => $Request) {
         $this->fail($Request);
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

      // ? A retry waits with no connection open: no disconnect hook halts the loop, and the call
      //   that waits for that retry would never return. A client with nothing to tear down keeps
      //   its loop, and the timers of the caller in it
      if ($Retrying !== []) {
         $this->halt();
      }
   }

   /**
    * Follow cross-origin redirects (sync mode).
    *
    * Each hop re-targets the client. Restoring the caller's origin is the
    * CALLER's job — `request()` does it after its retry loops, because a retry
    * of a redirected request must re-dispatch against the leg's origin.
    *
    * @param Request $Request The redirected request.
    * @param array<string,mixed>|null $configured The caller's TLS options, carried
    *                                             across every hop.
    *
    * @return void
    */
   private function follow (Request $Request, null|array $configured): void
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
            //   before it got here; this loop only re-dials
            $resolved = $Request->redirectTarget;
            $Request->redirectTarget = null;

            $Request->Response->reset();
            $Request->connectionState = 'waiting';
            $Request->completed = false;
            $Request->bytesReceived = 0;
            $Request->interims = 0;
            $Request->reused = false;

            // ! The same origin keeps the leg's TLS context. Another one gets the
            //   caller's options minus those scoped to the origin they were
            //   configured for (client identity, loosened verification, SNI):
            //   a CA bundle or a pinned fingerprint still apply there
            $secure = null;
            if ($resolved['same']) {
               $secure = $this->secure;
            }
            else if ($resolved['secure']) {
               $secure = $configured ?? [];
               foreach (self::ORIGIN_OPTIONS as $option) {
                  unset($secure[$option]);
               }
               $secure['peer_name'] = $resolved['name'];
            }

            // @ Reconfigure for the new target (retires the previous origin's pool)
            $this->configure(
               new Configs(host: $resolved['host'], port: $resolved['port'], secure: $secure)
            );

            $this->wire();

            if ($this->dial($Request) === false) {
               // ? The leg could not be dialed. Retrying it would only re-dial
               //   the same unreachable target, so name the failure precisely
               //   and let retry() veto it.
               $Request->Response->code = 0;
               $Request->Response->status = 'Redirect Failed';
               $Request->connectionState = 'idle';
               $Request->completed = true;
               $this->unwatch($Request);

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

      // @ Retry-After may extend the wait (server-solicited pacing)
      if ($Response !== null) {
         $after = $this->parse($Response->Header->get('Retry-After'));
         if ($after !== null) {
            $delay = max($delay, (float) $after);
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
    * Parse a Retry-After header value (RFC 9110 §10.2.3).
    *
    * @param null|string $value Delta-seconds or IMF-fixdate.
    *
    * @return null|int Seconds to wait (clamped), or null when absent/invalid.
    */
   private function parse (null|string $value): null|int
   {
      // ?
      if ($value === null || $value === '') {
         return null;
      }

      // ?: Delta-seconds form
      if (ctype_digit($value)) {
         return min((int) $value, self::MAX_RETRY_AFTER);
      }

      // ?: HTTP-date form
      $timestamp = strtotime($value);
      if ($timestamp === false) {
         return null;
      }

      // :
      return min(max(0, $timestamp - time()), self::MAX_RETRY_AFTER);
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

      // ? Deterministic failures never become transient by retrying
      if (
         $Request->Response->status === 'Response Too Large'
         || $Request->Response->status === 'Control Flood'
         || $Request->Response->status === 'Response Header Fields Too Large'
         || $Request->Response->status === 'Invalid Response'
         || $Request->Response->status === 'Invalid Chunked Encoding'
         || $Request->Response->status === 'Request Header Fields Too Large'
         || $Request->Response->status === 'Insecure Redirect'
         || $Request->Response->status === 'Redirect Failed'
         || $Request->Response->status === 'Redirect Refused'
         || $Request->Response->status === 'Too Many Redirects'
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

      // ? Backoff delay vetoed by the campaign budget
      $delay = $this->delay($Request, $HTTP ? $Request->Response : null);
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
      $Request->interims = 0;
      $Request->reused = false;

      // @ Schedule the re-dispatch on the event loop
      $this->retrying++;
      $timerID = $this->Event->defer(microtime(true) + $delay, function () use ($Request): void {
         // ? A torn-down campaign (scrap cancelled it, or the reactor fired
         //   this timer past an ineffective same-tick cancel) must never
         //   re-dispatch: its Response was already handed back
         $id = spl_object_id($Request);
         if (isSet($this->Retries[$id]) === false) {
            $this->halt();
            return;
         }
         unset($this->Retries[$id]);
         $this->retrying--;

         // ? Defense in depth: a request completed by any other path while
         //   its backoff was armed must never be re-dispatched
         //   (the flag mutates between scheduling and firing)
         /** @phpstan-ignore if.alwaysFalse */
         if ($Request->completed) {
            $this->halt();
            return;
         }

         if ($this->replay($Request)) {
            return;
         }

         // ? Dial failed — the request stays failed
         $Request->completed = true;
         $this->unwatch($Request);
         if ($Request->Response->code === 0 && $Request->Response->status === '') {
            $Request->Response->status = 'Connection Failed';
         }
         $this->halt();
      });
      $this->Retries[spl_object_id($Request)] = ['Request' => $Request, 'timer' => $timerID];

      return true;
   }

   /**
    * Dial a new connection with the request claimed as the connect handoff.
    *
    * The claim is the single `$nextRequest` slot the connect callback consumes;
    * a failed dial releases it so no later dial can ship a stale request.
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

      // ! Claim — exactly one dial is ever in flight per client
      $this->nextRequest = $Request;

      $connected = false;
      try {
         $connected = $this->connect() !== false;
      }
      finally {
         // ? A failed dial releases the claim; a successful one was already
         //   consumed by the connect callback
         if ($connected === false && $this->nextRequest === $Request) {
            $this->nextRequest = null;
         }
      }

      // :
      return $connected;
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
      try {
         // ? A batch may have waited since its requests were dispatched
         if ($this->batching && $this->pendingRequests !== []) {
            $this->probe();
         }

         // ? Nothing to drain
         if (
            $this->pendingRequests === []
            && $this->pendingStreams === []
            && $this->Queue === []
            && $this->retrying === 0
            && $this->dialing === 0
         ) {
            return;
         }

         // @ Adopted reactor: park the calling Fiber instead of pumping the
         //   host loop (BG-13)
         if ($this->owned === false) {
            $this->parking();

            return;
         }

         // @ Re-arm the persistent reactor (a previous drain may have stopped it)
         $this->Event->loop = true; // @phpstan-ignore-line (property on the Select impl)
         $this->Event->loop();
      }
      finally {
         // @ Reset for next batch of requests — on every exit: an empty drain,
         //   and a throw (a deferral `Timeout` delivered into the parked Fiber)
         //   that cuts the wait
         $this->batching = false;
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

         // ? Nothing to read (`false`) is what a live connection answers. Anything else is its
         //   end, or bytes nobody asked for — unless a part of the request was sent: then it
         //   may be an early answer
         if (
            $Request->reused
            && $Connection !== null
            && $Connection->output !== ''
            && @stream_socket_recvfrom($Connection->Socket, 1, STREAM_PEEK) !== false
            && $this->compare($Request, $Connection)
         ) {
            // @ close() fires the disconnect hook, which sends the request again
            $Connection->close();
         }
      }
   }
   /**
    * Abandon every queued, in-flight and retrying request and close every
    * connection — pooled keep-alive ones included.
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

      if (is_resource($Notify)) {
         fclose($Notify);
      }
      if (is_resource($Notified)) {
         fclose($Notified);
      }
   }
   /**
    * Park the calling Fiber until this client is quiescent (adopted reactor).
    *
    * Condition-first: every wake re-probes the live predicate — spurious wakes
    * are normal, and readiness, expiry and sibling wakeups are by design
    * indistinguishable (`Fiber::suspend()` always returns null).
    */
   private function parking (): void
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
      $Wait = $this->Wait;

      $Readiness = Readiness::read($Notify, microtime(true));

      $pending = fn (): bool => $this->pendingRequests !== []
         || $this->pendingStreams !== []
         || $this->Queue !== []
         || $this->retrying > 0
         || $this->dialing > 0;

      try {
         // @@ Park until quiescent
         $stalled = 0;
         $starving = false;
         while ($pending()) {
            // @ Service queued dials on the Fiber before re-parking — reactor-
            //   stack code enqueues instead of dialing (BG-13)
            $this->promote();
            if (
               $this->pendingRequests === []
               && $this->pendingStreams === []
               && $this->Queue === []
               && $this->retrying === 0
               && $this->dialing === 0
            ) {
               break;
            }

            // ? Capacity starvation: a whole silent deadline elapsed and even
            //   a fresh promote() pass could not pair the queue with capacity
            //   while nothing is in flight or armed — fail the queue loud.
            //   Only a request without a timer needs it: limit() gave the others
            //   their response window, which ends the wait by its own name
            if (
               $starving
               && $this->pendingRequests === []
               && $this->pendingStreams === []
               && $this->retrying === 0
               && $this->dialing === 0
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
            $deadline = microtime(true) + max(1.0, (float) $this->connectTimeout);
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

            // ? Non-suspending-wait tripwire: a cancelled deferral makes the
            //   bridge return instantly forever — fail loud, never hot-spin
            if ($waited < 100_000 && $drained === false) {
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
            $starving = ($drained === false && microtime(true) >= $deadline);
         }
      }
      finally {
         // ? Only this episode's handles: an evicted Fiber unwinds here on
         //   collection, possibly after unpark() retired the pair and a later
         //   context parked a new one on this client
         if ($this->Notify === $Notify) {
            $this->Notify = null;
            $this->Notified = null;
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
      $this->batching = true;
   }

   /**
    * Send an HTTP request.
    *
    * In event-driven mode (after `on()` was called): prepares the request
    * and marks it as pending for auto-send by the event loop.
    *
    * In synchronous mode (default): connects, sends the request,
    * and waits for the response.
    *
    * @param string $method HTTP method.
    * @param string $URI Request URI.
    * @param array<string,string> $headers Additional headers.
    * @param mixed $body Request body.
    *
    * @return self|Response Self in event-driven mode, Response in sync mode.
    * @throws InvalidArgumentException When method or URI cannot form a safe request-line.
    */
   public function request (
      string $method = 'GET',
      string $URI = '/',
      #[SensitiveParameter] array $headers = [],
      mixed $body = null
   ): self|Response
   {
      // @ Event-driven mode: reuse cached Request when method+URI match (avoid allocation)
      if ($this->eventDriven
         && $this->cachedRequest !== null
         && $this->cachedRequest->method === $method
         && $this->cachedRequest->URI === $URI
         && $headers === []
         && $body === null
      ) {
         // ? This branch bypasses Request::__invoke(), so validate before the
         //   cached template can select any private memo or transport.
         if (Request::check($method, $URI, $this->cachedRequest->protocol) === false) {
            throw new InvalidArgumentException('Invalid HTTP client request-line.');
         }

         $this->nextRequest = $this->cachedRequest;
         return $this;
      }

      // @ Create and prepare request with transport state
      $Request = new Request;
      $Request($method, $URI, $headers, $body);
      $Request->connectionState = 'waiting';

      $this->nextRequest = $Request;

      // @ Event-driven mode: cache and return self
      if ($this->eventDriven) {
         $this->cachedRequest = $Request;
         $this->wire();
         return $this;
      }

      // @ Sync/batch mode — the reactor is persistent (constructor-built)
      $this->wire();

      // @ Warm the pool minimum, then acquire an idle pooled connection or dial
      $this->warm();

      // @@ Reuse a pooled connection (h1 keep-alive or h2 stream) — a
      //    dispatch may retire a stale/GOAWAY'd connection and report
      //    false; each bounded retry then makes progress (the pool shrank)
      $placed = false;
      for ($attempt = 0; $attempt <= $this->Pool->max; $attempt++) {
         $Connection = $this->Pool->acquire();
         if ($Connection === null) {
            break;
         }

         $this->nextRequest = null;
         if ($this->dispatch($Request, $Connection)) {
            $placed = true;
            break;
         }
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

               return $Request->Response;
            }
         }
      }
      else if ($placed === false) {
         // @ Pool exhausted — queue until a connection frees (batch overflow)
         $this->nextRequest = null;
         $this->Queue[] = $Request;
         // ! Queued requests are not dispatched yet: only the caller's absolute
         //   deadlines bound their wait for capacity, unless nothing is in flight
         $this->watch($Request, queued: $this->starved === false);
         // ? Asked here too: with a request in flight, a batch does not pay for the call
         if ($this->starved || ($this->pendingRequests === [] && $this->pendingStreams === [])) {
            $this->limit();
         }
      }

      // @ Batch mode: return Response reference (filled later by drain())
      if ($this->batching) {
         // ? Requests of an earlier batch wait with their windows open, and this one is in
         //   flight now. Without a batch, the drain below does it
         if ($this->starved) {
            $this->limit();
         }

         return $Request->Response;
      }

      // ! The caller's origin. Every redirect hop re-targets this long-lived,
      //   pool-owning client and nothing else puts it back, so the redirect
      //   target would silently become its permanent destination (HCLI-7).
      //   The restore happens AFTER the retry loops, never between them: the
      //   Request carries the redirect target's URI from the moment it is
      //   redirected, so a retry must re-dispatch against the leg's origin —
      //   restoring earlier would send that URI, and a 307/308 body with it, to
      //   the origin the caller configured. `$configured` doubles as the TLS
      //   carry across hops: a redirect must not drop `verify_peer`, the CA
      //   bundle, the client certificate or a pinned fingerprint.
      $host = $this->host;
      $port = $this->port;
      $workers = $this->workers;
      $configured = $this->secure;

      try {
         // @ Sync mode: drain and return completed Response
         $this->drain();

         // @ Follow cross-origin redirects (sync mode only)
         $this->follow($Request, $configured);

         // @ Retry if failed (timeout or connection reset) — capped by maxRetries
         while ($Request->Response->code === 0 && $this->retry($Request)) {
            $this->drain();
            $this->follow($Request, $configured);
         }

         // @ HTTP-level retry (opt-in via $retryOn, e.g. 429/503) — honors Retry-After
         while (
            $this->retryOn !== []
            && in_array($Request->Response->code, $this->retryOn, true)
            && $this->retry($Request, HTTP: true)
         ) {
            $this->drain();
            $this->follow($Request, $configured);
         }
      }
      finally {
         // ? Only when a hop actually moved the client: a restore is a full
         //   re-target, and it would retire the pool of a chain that ended home
         if ($this->host !== $host || $this->port !== $port || $this->secure !== $configured) {
            $this->configure(
               new Configs(host: $host ?? '127.0.0.1', port: $port ?? 80, secure: $configured)
            );
         }

         // ! Last, not first: `Configs` defaults `workers` to 0 and `configure()`
         //   applies it unconditionally, so it would overwrite the restore with
         //   0 — every hop zeroed it on the way here
         $this->workers = $workers;
      }

      return $Request->Response;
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
