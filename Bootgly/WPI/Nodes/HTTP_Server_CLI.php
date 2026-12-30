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
use const BOOTGLY_STORAGE_DIR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const LOCK_UN;
use const PCNTL_EINTR;
use const SIG_BLOCK;
use const SIG_DFL;
use const SIG_SETMASK;
use const SIG_UNBLOCK;
use const SIGALRM;
use const SIGCHLD;
use const SIGCONT;
use const SIGHUP;
use const SIGINT;
use const SIGIO;
use const SIGIOT;
use const SIGKILL;
use const SIGQUIT;
use const SIGTERM;
use const SIGTSTP;
use const SIGURG;
use const SIGUSR1;
use const SIGUSR2;
use const SOCKET_EADDRINUSE;
use const STDERR;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_DGRAM;
use const STREAM_SOCK_STREAM;
use const WNOHANG;
use function array_diff;
use function array_diff_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_shift;
use function array_values;
use function basename;
use function chdir;
use function clearstatcache;
use function cli_set_process_title;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_get_contents;
use function flock;
use function fopen;
use function fread;
use function fstat;
use function function_exists;
use function fwrite;
use function getcwd;
use function getenv;
use function gmdate;
use function hash;
use function hash_equals;
use function hexdec;
use function hrtime;
use function implode;
use function in_array;
use function intdiv;
use function is_a;
use function is_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_finite;
use function is_int;
use function is_link;
use function is_numeric;
use function is_resource;
use function is_string;
use function is_writable;
use function json_decode;
use function ksort;
use function lchgrp;
use function lchown;
use function lstat;
use function ltrim;
use function max;
use function microtime;
use function min;
use function mkdir;
use function opcache_invalidate;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_sigprocmask;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_geteuid;
use function posix_getgrnam;
use function posix_getpid;
use function posix_getppid;
use function posix_getpwnam;
use function posix_getuid;
use function posix_initgroups;
use function posix_kill;
use function posix_setgid;
use function posix_setuid;
use function posix_strerror;
use function preg_match;
use function preg_split;
use function readlink;
use function realpath;
use function round;
use function rtrim;
use function scandir;
use function sort;
use function spl_object_id;
use function sprintf;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strncmp;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function time;
use function trim;
use function umask;
use function usleep;
use BackedEnum;
use Closure;
use Exception;
use Generator;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Stringable;
use Throwable;
use WeakReference;

use const Bootgly\ABI\BOOTSTRAP_FILENAME;
use const Bootgly\WPI;
use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Throwables\Exceptions;
use Bootgly\ABI\Events\Selector;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Handlers\Syslog;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\States;
use Bootgly\ACI\Tests\Fixture;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Endpoints\Server\Status;
use Bootgly\API\Environments;
use Bootgly\API\Projects;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Reporter;
use Bootgly\WPI\Event;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events as TCP_Client_Events;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP\Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Access;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CertificateSnapshot;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Census;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2_Only;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource as ResponseResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test as E2ETest;


class HTTP_Server_CLI extends TCP_Server_CLI implements HTTP, Server
{
   // # Configs
   /** The Configs carrying the socket — host, port and workers. */
   protected const string TRANSPORT = HTTP_Server_CLI\Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [
      HTTP_Server_CLI\Configs::class,
      Request\Configs::class,
      Response\Configs::class
   ];
   // # Recycling
   /**
    * One dispatch toward `maxRequests` is one complete request — counted by
    * the encoder, so every request a keep-alive connection carries counts.
    */
   public const string DISPATCH = 'request';
   // # Storage
   /**
    * @var array<string,int> What the workers write under the storage root: the
    *      session key and records — owner-only, as `Session\Handlers\Cache`
    *      requires — and the multipart file uploads (`BOOTGLY_UPLOADS_DIR`,
    *      owner-only; its absent ancestors are made root's and traversable).
    *      Every node's workers also get their own `cache-<uid>`, softly — see
    *      `TCP_Server_CLI::DIRECTORIES`.
    *      `storage/cache` is never handed over: root-run code (a root CLI, the
    *      test runner) includes what it finds there.
    */
   protected const array DIRECTORIES = [
      'sessions' => 0o700,
      'temp/files/downloaded' => 0o700
   ];

   // * Config
   // ...inherited from TCP_Server_CLI

   // * Data
   // ...inherited from TCP_Server_CLI
   // # HTTP/2
   /**
    * Per-listener HTTP protocol mode map (`index => Protocols`) when multiple
    * listeners are configured; empty for single-listener servers so direct
    * mutations of `HTTP_Server_CLI::$protocols` continue to apply.
    *
    * @var array<int,Protocols>
    */
   public static array $modes = [];
   // # Listeners
   /**
    * Per-listener health endpoint path map (`index => null|string`) when
    * listeners diverge from `$health`; empty when every listener shares `$health`.
    *
    * @var array<int,null|string>
    */
   public static array $healths = [];
   /**
    * Per-listener bound local port map (`index => port`), updated from
    * configured listeners and resolved in workers when `port === 0`.
    *
    * @var array<int,int>
    */
   public static array $ports = [];
   // # Protocol upgrades
   /**
    * @var array<class-string, array{wire: Closure(array<int,array<int,resource>>, int, int): void, detach: Closure(): void, limit: int}>
    *      The protocols this process's routes upgrade to, keyed by their
    *      endpoint class and registered by each endpoint's constructor (a
    *      WebSocket `WS_Server_CLI\Upgrade`) — at the top level of a route
    *      file, before the workers fork. Each entry wires the protocol's
    *      cross-worker plumbing into a worker (`wire`, given the protocol's
    *      bus — one datagram socketpair per worker, none with one worker —,
    *      the worker index and the worker count), detaches it from a worker
    *      that drains for a recycle (`detach`), and says how many bytes one
    *      message of the protocol may hold in a worker (`limit`, checked
    *      against the worker memory budget at boot). The node never names the
    *      protocol: it only runs these hooks.
    */
   public static array $Upgrades = [];
   /**
    * @var array<class-string, array<int, array<int, resource>>> Each
    *      registered protocol's cross-worker bus, built on the master before
    *      the fork (`booting()`).
    */
   protected array $buses = [];

   // * Metadata
   // ...inherited from TCP_Server_CLI
   /**
    * How many other workers this worker's server runs: set when the worker
    * is wired, 0 before that and in the master. A protocol endpoint built
    * after the fork reads it to warn that its sessions cannot reach those
    * workers. Public for the protocols to read; never assign it.
    */
   public static int $siblings = 0;
   // # Socket
   protected string $process = 'Bootgly_HTTP_Server';
   // # HTTP/2
   /**
    * Served HTTP protocol mode adopted from `Configs(protocols:)` for the
    * primary listener.
    */
   public static Protocols $protocols = Protocols::Auto;
   /**
    * Whether HTTP/2 is served at all — gates both the TLS-ALPN
    * advertisement and the cleartext prior-knowledge preface probe.
    * Driven by `Configs(enableHTTP2:)`; `false` makes the server
    * HTTP/1.x-only.
    *
    * @deprecated 1.5.0 Use `HTTP_Server_CLI::$protocols`; removed in 2.0.0.
    */
   public static bool $enableHTTP2 = true;
   /** @var null|Closure(Decoder_HTTP2, Connection): void */
   private static null|Closure $AttachHTTP2 = null;
   // # Health
   /**
    * @var null|string Built-in health-check endpoint path (K8s
    * liveness/readiness probes). Driven by `Configs(health:)`; when set
    * (e.g. `'/health'`), GET/HEAD requests to this exact path are answered
    * by `Encoders\Check` BEFORE the middleware pipeline — user middlewares
    * can never break a probe. `null` (default) disables it.
    */
   public static null|string $health = null;
   // # Metrics
   /**
    * @var null|string Built-in metrics endpoint path (Prometheus text
    * exposition). Driven by `Configs(metrics:)`; when set (e.g.
    * `'/metrics'`), GET/HEAD requests to this path (any query) are answered
    * by `Encoders\Exposition` BEFORE the middleware pipeline, with every
    * worker's metrics merged. `null` (default) disables it.
    */
   public static null|string $metrics = null;
   /**
    * @var null|Access Who may scrape the metrics endpoint — `Configs(Access:)`,
    * or this host's loopback addresses. `null` while the endpoint is off.
    */
   public static null|Access $Access = null;
   /**
    * @var null|Census The per-worker metric snapshots of this server instance,
    * built at boot when the metrics endpoint is on; `null` otherwise.
    */
   public static null|Census $Census = null;
   // # Auto-TLS
   /**
    * Auto-TLS (ACME) configuration — set by
    * `Configs(AutoTLS: new AutoTLS(...))`; null keeps Auto-TLS off.
    */
   public protected(set) null|AutoTLS $AutoTLS = null;
   /**
    * Listener indices managed by `$AutoTLS` (0 = primary, 1+ = extra listeners).
    *
    * @var list<int>
    */
   protected array $autoTLSListeners = [];
   /**
    * @var resource|null HTTP-01 gate socket — bound on the validation port
    * by the master pre-demote; inherited by the helper child.
    */
   protected $Gate = null;
   /** Port-80 helper child PID (0 = none). */
   public protected(set) int $helper = 0;
   public protected(set) bool $helperReady = false;
   /** The ready helper survived a re-exec and still runs the previous image. */
   private bool $helperInherited = false;
   /** Authenticated /proc start time of the helper carried through re-exec. */
   private string $helperStarted = '';
   /** Seconds a forked helper has to acknowledge readiness before it is stopped (`guard()`). */
   private static float $helperAckTimeout = 2.0;
   /** Remote master whose helper serves this instance's exact spool. */
   protected int $validator = 0;
   /** Certifier (issuance) child PID (0 = none). */
   public protected(set) int $certifier = 0;
   /** Last renewal-need check (unix ts). */
   protected int $checked = 0;
   /** Last helper watchdog + manifest watch (unix ts). */
   protected int $watched = 0;
   /** Certificate path currently applied on the sockets (manifest watch). */
   protected string $applied = '';
   /** Generation acknowledged by every current worker. */
   protected string $appliedGeneration = '';
   /** Request attempt acknowledged by this process for the active generation. */
   protected string $appliedAttempt = '';
   /** Generation currently waiting for worker convergence. */
   protected null|CertificateSnapshot $PendingSnapshot = null;
   /** Unique rendezvous attempt currently waiting for worker convergence. */
   protected string $pendingAttempt = '';
   protected float $pendingSince = 0.0;
   protected int $pendingAttempts = 0;
   protected bool $swapFallbackQueued = false;
   /** Validated active snapshot captured for degraded startup/respawn activation (TLS-13). */
   private null|CertificateSnapshot $BootSnapshot = null;
   /** Whether `{path}/swaps/` could not be written (degraded start/swap; retried by manifest watch). */
   private bool $swapsDegraded = false;
   /** Whether the current unwritable-swaps outage has already been logged once. */
   private bool $swapsReported = false;
   /** Consecutive failed certifier exits for master in-memory backoff (TLS-20). */
   private int $certifierFailures = 0;
   /** Earliest unix timestamp for the next certifier fork under master in-memory backoff (TLS-20). */
   private int $certifierRetry = 0;
   /** Whether the active in-memory `$certifierRetry` represents a failure whose backoff could not be persisted to `order.json`. */
   private bool $backoffUnpersisted = false;
   /** Signal that terminated the last failed certifier when it did not persist `order.json` (0 on normal exit). */
   private int $certifierSignal = 0;
   /** Last backoff `retry` timestamp logged by `supervise()` (log once per failure/boot). */
   private int $announced = 0;
   /** Certificate generation for which an explicit-threshold clamp warning was already logged. */
   private string $thresholdWarned = '';
   /** Whether `loading()` auto-wired the default `$Router->routing()` listener for direct routes. */
   private bool $autoWired = false;
   /** Whether the current start crossed the node-specific ownership barrier. */
   private bool $startupReady = false;
   public static int $swapAckTimeout = 3;
   public static int $swapAckRetries = 2;
   /**
    * Challenge path chartered by this instance and its process-unique owner ID.
    */
   protected null|string $chartered = null;
   protected string $challengeOwner = '';
   /** @var null|Closure(Packages): bool */
   private static null|Closure $HasTransfer = null;
   /** @var null|Closure(Connection, int): bool */
   private static null|Closure $Awaits = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $Settle = null;
   /**
    * @var array<int,int> A reload's drain: the `writes` of each connection its
    *      last pass left open, by connection id.
    */
   private array $passed = [];

   public static Request $Request;
   public static Response $Response;
   public static Router $Router;


   public function __construct (Modes $Mode = Modes::Daemon)
   {
      // * Config
      // ...inherited from TCP_Server_CLI

      // * Data
      // ...inherited from TCP_Server_CLI

      // * Metadata
      // ...inherited from TCP_Server_CLI


      // \
      parent::__construct($Mode);
      Context::anchor();
      $this->challengeOwner = static::class . '#' . spl_object_id($this);
      // * Config
      $this->socket = $this->secure !== null
         ? 'https'
         : 'http';
      // @ Configure Logger
      $this->Logger = new Logger(channel: 'HTTP.Server.CLI', global: true);

      // . Request, Response, Router
      self::$Request = new Request;
      self::$Response = new Response;
      self::$Router = new Router;

      // . Decoders, Encoders
      self::$Decoder = new Decoder_;
      self::$Decoders = [];
      self::$ListenerProtocols = [];
      self::$modes = [];
      self::$healths = [];
      self::$ports = [];
      Decoder_HTTP2::$Streamed = null;

      switch ($Mode) {
         case Modes::Test:
            self::$Encoder = new Encoder_Testing;
            break;
         default:
            self::$Encoder = new Encoder_;
      }

      $WPI = WPI;
      // # HTTP
      $WPI->Server = $this;
      $WPI->Response = &self::$Response;
      $WPI->Request = &self::$Request;
      $WPI->Router = &self::$Router;
   }
   public function __get (string $name): mixed
   {
      switch ($name) {
         // * Auto-TLS
         // @ Hot certificate swap — generation-record dispatch: the certifier
         //   wakes the master, the master applies + relays to every worker,
         //   and each worker swaps its own listening socket.
         case '@swap':
            $this->exchange();
            return true;
      }

      return parent::__get($name);
   }

   /**
    * A swap request is a dedicated generation record, not a command-file
    * payload. SIGURG is only the wake-up edge; coalescing is harmless because
    * every process reads and applies the latest desired generation. A
    * draining worker (a recycle's retiree) ignores it: it left the accept
    * set, so no handshake would ever present the new certificate, and its
    * established connections keep the one they negotiated.
    */
   public function handle (int $signal): void
   {
      if (
         $signal === SIGURG
         && $this->Status !== Status::Stopping
         && $this->AutoTLS !== null
         && ($desired = $this->AutoTLS->Swaps->fetch()) !== null
         && (
            $desired['generation'] !== $this->appliedGeneration
            || $desired['attempt'] !== $this->appliedAttempt
         )
      ) {
         $this->exchange();
      }

      parent::handle($signal);
   }

   /**
    * Configure the HTTP Server.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new HTTP_Server_CLI\Configs(host: '0.0.0.0', port: 8080, workers: 4))`.
    *
    * @param Configuring ...$Configs `HTTP_Server_CLI\Configs`, `Request\Configs` and/or `Response\Configs`.
    *
    * @return self The HTTP Server instance, for chaining 
    */
   public function configure (Configuring ...$Configs): self
   {
      // ? configure() is a PRE-START contract. Only the initial Booting and
      //   repeat Configuring states are legal: Starting has already crossed
      //   the worker-fork boundary, while Paused/Stopping are equally live.
      if (in_array($this->Status, [Status::Booting, Status::Configuring], true) === false) {
         $this->Logger->log(
            error: '@\\;configure() rejected: the server already crossed its pre-start boundary — use reload() to reconfigure.@\\;'
         );

         return $this;
      }

      parent::configure(...$Configs);

      // :
      return $this;
   }
   /**
    * Apply one Configs to this server.
    *
    * @throws InvalidArgumentException On a Configs this node does not accept.
    */
   protected function adopt (Configuring $Config): void
   {
      // # Request limits
      if ($Config instanceof Request\Configs) {
         if ($Config->maxFileSize !== null) {
            Request::$maxFileSize = $Config->maxFileSize;
         }
         if ($Config->maxBodySize !== null) {
            Request::$maxBodySize = $Config->maxBodySize;
         }
         if ($Config->maxHeaderFields !== null) {
            Request::$maxHeaderFields = $Config->maxHeaderFields;
         }
         if ($Config->maxMultipartFieldSize !== null) {
            Request::$maxMultipartFieldSize = $Config->maxMultipartFieldSize;
         }
         if ($Config->maxMultipartHeaderSize !== null) {
            Request::$maxMultipartHeaderSize = $Config->maxMultipartHeaderSize;
         }
         if ($Config->maxMultipartFields !== null) {
            Request::$maxMultipartFields = $Config->maxMultipartFields;
         }
         if ($Config->maxMultipartFiles !== null) {
            Request::$maxMultipartFiles = $Config->maxMultipartFiles;
         }
         if ($Config->downloadsMaxBytesOnDisk !== null) {
            Downloads::$maxBytesOnDisk = $Config->downloadsMaxBytesOnDisk;
         }
         if ($Config->maxStreamBodySize !== null) {
            Request::$maxStreamBodySize = $Config->maxStreamBodySize;
         }
         if ($Config->maxStreamIdleTime !== null) {
            Decoder_HTTP2::$maxStreamIdleTime = $Config->maxStreamIdleTime;
         }
         if ($Config->maxStreamWallTime !== null) {
            Decoder_HTTP2::$maxStreamWallTime = $Config->maxStreamWallTime;
         }
         if ($Config->maxBodyTime !== null) {
            Request::$maxBodyTime = $Config->maxBodyTime;
            Decoder_HTTP2::$maxRequestWallTime = $Config->maxBodyTime;
         }

         return;
      }

      // # Response
      if ($Config instanceof Response\Configs) {
         // @ Deferred responses — budget before a parked defer() is answered 503
         if ($Config->deferredTimeout !== null) {
            Response::$deferredTimeout = $Config->deferredTimeout;
         }
         if ($Config->deferredEviction !== null) {
            Response::$deferredEviction = $Config->deferredEviction;
         }
         if ($Config->maxStreams !== null) {
            Response::$maxStreams = $Config->maxStreams;
         }
         if ($Config->Resources !== null) {
            self::$Response->Resources->load($Config->Resources);
         }

         return;
      }

      // ? Anything else belongs to the transport — which also rejects it
      if ($Config instanceof HTTP_Server_CLI\Configs === false) {
         parent::adopt($Config);

         return;
      }

      // ! Server — assemble every listener specification (primary at 0, extras
      //   at 1..N-1) so Auto-TLS, safe defaults, ALPN and decoders resolve
      //   consistently across all listeners.
      $user = $Config->user;
      $group = $Config->group;
      $health = $Config->health;
      /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,AutoTLS:null|AutoTLS,protocols:Protocols,health:null|string}> $raw */
      $raw = [
         [
            'host' => $Config->host,
            'port' => $Config->port,
            'secure' => $Config->secure,
            'AutoTLS' => $Config->AutoTLS,
            'protocols' => $Config->protocols,
            'health' => $health
         ]
      ];
      foreach ($Config->Listeners as $Listener) {
         /** @var HTTP_Server_CLI\Configs\Listener $Listener */
         $raw[] = [
            'host' => $Listener->host ?? $Config->host,
            'port' => $Listener->port,
            'secure' => $Listener->secure,
            'AutoTLS' => $Listener->AutoTLS,
            'protocols' => $Listener->protocols,
            'health' => $Listener->health === null
               ? $health
               : ($Listener->health === false ? null : $Listener->health)
         ];
      }

      $AutoTLS = null;
      $autoTLSListeners = [];
      foreach ($raw as $index => $item) {
         if ($item['AutoTLS'] !== null) {
            $AutoTLS ??= $item['AutoTLS'];
            $autoTLSListeners[] = $index;
         }
      }

      // @ Auto-TLS — resolve the typed config into a plain SSL context array.
      //   Reconfiguration tears the previous Auto-TLS runtime down (helper,
      //   certifier, gate, chartered challenge path — see halt()), but only
      //   AFTER the new configuration proved servable.
      $autoTLSSecure = null;
      if ($AutoTLS !== null) {
         if (posix_getuid() === 0 && $user === null) {
            throw new RuntimeException(
               'Auto-TLS started as root requires the server `user` option before credential storage is accessed.'
            );
         }
         if (posix_getuid() === 0 && $user !== null) {
            $userInfo = posix_getpwnam($user);
            if ($userInfo === false) {
               throw new RuntimeException(
                  "Auto-TLS runtime user `{$user}` does not exist."
               );
            }
            if ($userInfo['uid'] === 0) {
               throw new RuntimeException(
                  'Auto-TLS runtime user must be non-root on a privileged launch.'
               );
            }
         }
         if (posix_getuid() === 0 && $group !== null && posix_getgrnam($group) === false) {
            throw new RuntimeException(
               "Auto-TLS runtime group `{$group}` does not exist."
            );
         }

         // ? Any listener port equal to the HTTP-01 validation port is a contradiction
         foreach ($raw as $item) {
            if ($item['port'] === $AutoTLS->port) {
               // ? Thrown, not logged: the sinks are not held yet at configure time
               throw new RuntimeException(
                  "Auto-TLS: the server port ({$item['port']}) cannot be the HTTP-01 validation port — the CA validates over plain HTTP."
               );
            }
         }

         // ! The NEW configuration must prove servable BEFORE the previous
         //   runtime is torn down — a throwing forge() leaves the old
         //   Auto-TLS untouched (rollback-safe transition). During a reload
         //   preflight probe, never mutate the certificate store or swap
         //   rendezvous of the live running server.
         $preflight = getenv(self::RELOAD_PREFLIGHT_TOKEN);
         $preflighting = is_string($preflight) && preg_match('/^[a-f0-9]{64}$/D', $preflight) === 1;
         $degraded = false;
         if ($preflighting) {
            if (Context::prepare($AutoTLS->path, create: false) === false) {
               $reason = Context::$reason;
               throw new RuntimeException(
                  "Auto-TLS storage directory `{$AutoTLS->path}` could not be prepared safely: {$reason}"
               );
            }
            $Snapshot = $AutoTLS->snapshot();
            // ? When `$AutoTLS->path` does not exist yet or no valid unexpired
            //   certificate is stored, real boot will create directories and
            //   write a bootstrap cert. Verify without creating anything that
            //   no existing path component is a symlink and that the nearest
            //   existing ancestor is a writable directory (under the runtime
            //   identity when launching as root).
            $pathTarget = rtrim($AutoTLS->path, '/');
            clearstatcache(true, $pathTarget);
            $pathMissing = @lstat($pathTarget) === false;
            if ($pathMissing || $Snapshot === null || $Snapshot->expires <= time()) {
               $probeTarget = $pathMissing
                  ? $pathTarget
                  : rtrim($AutoTLS->Certificates->path, '/');
               $pathError = $this->inspect($probeTarget, $user, $group);
               if ($pathError !== null) {
                  throw new RuntimeException(
                     "Auto-TLS storage directory `{$AutoTLS->path}` cannot be prepared: {$pathError}"
                  );
               }
            }
            // ? When `challenges` lives outside `$AutoTLS->path`, `booting()`
            //   validates and creates it on real boot even if a valid unexpired
            //   certificate is already stored. Verify it read-only here without
            //   mutating disk so an uncreatable or unsafe `challenges` path
            //   aborts in preflight instead of crashing after draining workers.
            if (str_starts_with($AutoTLS->challenges, $AutoTLS->path) === false) {
               if (Context::prepare($AutoTLS->challenges, create: false) === false) {
                  $reason = Context::$reason;
                  throw new RuntimeException(
                     "Auto-TLS challenge directory `{$AutoTLS->challenges}` could not be prepared safely: {$reason}"
                  );
               }
               $challengesTarget = rtrim($AutoTLS->challenges, '/');
               clearstatcache(true, $challengesTarget);
               if (is_link($challengesTarget) || is_dir($challengesTarget) === false) {
                  $challengesError = $this->inspect($challengesTarget, $user, $group);
                  if ($challengesError !== null) {
                     throw new RuntimeException(
                        "Auto-TLS challenge directory `{$AutoTLS->challenges}` cannot be prepared: {$challengesError}"
                     );
                  }
               }
            }
         }
         else {
            $AutoTLS->forge();
            $Snapshot = $AutoTLS->snapshot();
            if ($Snapshot === null) {
               throw new RuntimeException(
                  'Auto-TLS did not produce a fully validated startup credential.'
               );
            }
            // No swap pathname operation is allowed while privileged. A storage
            // tree from an earlier run belongs to the runtime identity, so the
            // initial rendezvous is deferred until start() irreversibly demotes
            // the master. Workers join it inside their fail-closed wire(). When
            // `{path}/swaps/` cannot be written on a valid store (TLS-13), start
            // degraded and let the 15 s manifest watch publish once it is writable.
            if (posix_geteuid() !== 0) {
               if ($AutoTLS->Swaps->request($Snapshot) === null) {
                  $degraded = true;
               }
            }
         }

         if ($this->AutoTLS !== null) {
            $CurrentSwaps = $this->AutoTLS->Swaps;
            $CandidateSwaps = $AutoTLS->Swaps;
            // ? Same rollback-safe contract as forge() above: a teardown that
            //   cannot prove it retired its auxiliary children leaves the
            //   PREVIOUS runtime in place, so supervise() keeps watching them
            //   and retries. Proceeding would publish the new configuration
            //   over a helper still bound to the old spool, with nothing left
            //   supervising it.
            if ($this->halt() === false) {
               // The candidate may already own a freshly published rendezvous.
               // A different rejected object has no server owner; release only
               // that candidate while retaining the old configuration's lease.
               if ($CurrentSwaps !== $CandidateSwaps) {
                  $AutoTLS->retire();
               }
               throw new RuntimeException(
                  'Auto-TLS could not prove its previous auxiliary children were retired;'
                  . ' the running configuration is unchanged.'
               );
            }
            // Reusing the same AutoTLS object is a valid pre-start refresh;
            // only retire a namespace that the replacement will not own.
            if ($CurrentSwaps !== $CandidateSwaps) {
               $this->AutoTLS->retire();
            }
            $this->watched = 0;
            $this->checked = 0;
         }

         $this->AutoTLS = $AutoTLS;
         $this->autoTLSListeners = $autoTLSListeners;
         $this->managed = [];
         foreach ($autoTLSListeners as $listenerIndex) {
            $this->managed[$listenerIndex] = $AutoTLS->bits;
         }

         // ! Enable responders under an instance-owned lease. Other server
         //   objects keep their own paths; responders search all charters.
         $this->chartered = Challenges::charter(
            $this->challengeOwner,
            $AutoTLS->challenges
         );

         // ? Publication is not activation. The startup readiness barrier
         //   advances these only after every forked worker has bound, sealed,
         //   probed and durably acknowledged this exact request attempt.
         $this->applied = '';
         $this->appliedGeneration = '';
         $this->appliedAttempt = '';
         $this->PendingSnapshot = null;
         $this->pendingAttempt = '';
         $this->swapFallbackQueued = false;
         $this->BootSnapshot = $Snapshot;
         $this->swapsDegraded = $degraded;
         $this->swapsReported = false;
         $this->certifierFailures = 0;
         $this->certifierRetry = 0;
         $this->backoffUnpersisted = false;
         $this->certifierSignal = 0;
         $this->announced = 0;
         $autoTLSSecure = $Snapshot !== null
            ? $AutoTLS->options + $Snapshot->secure()
            : $AutoTLS->options;
      }
      else {
         // ! Reconfiguration is never sticky: a manual array or null fully
         //   leaves Auto-TLS management — halt() also releases the challenge
         //   hook this instance chartered. Sibling leases remain intact.
         if ($this->AutoTLS !== null) {
            // ? Leaving Auto-TLS management is the one transition that must
            //   never be taken on trust. `supervise()` returns immediately once
            //   `AutoTLS` is null, so a helper that halt() could not prove
            //   retired would keep answering on the validation port with
            //   nothing watching it and nothing left to retire it.
            if ($this->halt() === false) {
               throw new RuntimeException(
                  'Auto-TLS could not prove its auxiliary children were retired; management'
                  . ' is retained rather than abandoning a live HTTP-01 responder.'
               );
            }
            $this->AutoTLS->retire();
            $this->watched = 0;
            $this->checked = 0;
         }

         $this->AutoTLS = null;
         $this->autoTLSListeners = [];
         $this->managed = [];
         $this->applied = '';
         $this->appliedGeneration = '';
         $this->appliedAttempt = '';
         $this->PendingSnapshot = null;
         $this->pendingAttempt = '';
         $this->swapFallbackQueued = false;
         $this->BootSnapshot = null;
         $this->swapsDegraded = false;
         $this->swapsReported = false;
         $this->certifierFailures = 0;
         $this->certifierRetry = 0;
         $this->backoffUnpersisted = false;
         $this->certifierSignal = 0;
         $this->announced = 0;
      }

      // @ Resolve every listener's TLS context (Auto-TLS credential, safe
      //   server defaults, ALPN offer) and HTTP protocol mode.
      $resolved = [];
      $modes = [];
      foreach ($raw as $index => $item) {
         $listenerSecure = $item['AutoTLS'] !== null ? $autoTLSSecure : $item['secure'];
         $mode = $item['protocols'];

         // ? Safe server defaults: PHP's SSL context inherits verify_peer=true,
         //   which makes OpenSSL send a CertificateRequest — browsers then prompt
         //   for a CLIENT certificate (accidental mTLS). A public server must not
         //   request one unless explicitly configured; user options keep
         //   precedence, so real mTLS stays one override away.
         if ($listenerSecure !== null) {
            $listenerSecure += [
               'verify_peer'      => false,
               'verify_peer_name' => false,
            ];
            if ($mode !== Protocols::HTTP1) {
               if ($mode === Protocols::HTTP2) {
                  $listenerSecure['alpn_protocols'] = 'h2';
               }
               else {
                  $listenerSecure['alpn_protocols'] ??= 'h2,http/1.1';
               }
            }
            else if (
               isSet($listenerSecure['alpn_protocols'])
               && (is_string($listenerSecure['alpn_protocols']) || $listenerSecure['alpn_protocols'] instanceof Stringable)
            ) {
               $tokens = [];
               foreach (explode(',', (string) $listenerSecure['alpn_protocols']) as $token) {
                  $token = trim($token);
                  if ($token !== '' && strtolower($token) !== 'h2') {
                     $tokens[] = $token;
                  }
               }
               $listenerSecure['alpn_protocols'] = $tokens !== []
                  ? implode(',', $tokens)
                  : 'http/1.1';
            }
         }

         $modes[$index] = $mode;
         $resolved[$index] = [
            'host' => $item['host'],
            'port' => $item['port'],
            'secure' => $listenerSecure,
            'scheme' => $listenerSecure !== null ? 'https' : 'http'
         ];
      }

      parent::adopt($Config);

      // ! The resolved per-listener contexts (Auto-TLS credential, safe server
      //   defaults, ALPN offer) replace the raw ones the transport just adopted.
      $this->listeners = $resolved;
      $this->secure = $resolved[0]['secure'];

      $this->negotiate($modes);

      // @ Health endpoint — opt-in; unconditional assign so statics never
      //   inherit a previous configuration in the same process
      $healths = [];
      $healthUniform = true;
      $ports = [];
      foreach ($raw as $index => $item) {
         $ports[$index] = $item['port'];
         $healths[$index] = $item['health'];
         if ($item['health'] !== $health) {
            $healthUniform = false;
         }
      }
      self::$health = $health;
      self::$healths = $healthUniform ? [] : $healths;
      self::$ports = $ports;

      // @ Metrics endpoint — opt-in, the same unconditional assign; its
      //   snapshot directory is set up at boot, once the instance is named
      self::$metrics = $Config->metrics;
      self::$Access = $Config->metrics !== null
         ? ($Config->Access ?? new Access)
         : null;
      self::$Census = null;

      if ($Config->host === '0.0.0.0') {
         $this->domain ??= 'localhost';
      }

      // * Config
      $this->socket = $this->secure !== null
         ? 'https://'
         : 'http://';

      // @ Connection-exhaustion caps (audit F-2)
      if ($Config->maxConnections !== null) {
         self::$maxConnections = $Config->maxConnections;
      }
      if ($Config->maxConnectionsPerIP !== null) {
         self::$maxConnectionsPerIP = $Config->maxConnectionsPerIP;
      }
      if ($Config->headroom !== null) {
         self::$headroom = $Config->headroom;
      }
      // @ Idle connections — retained deferred work counts as activity
      if ($Config->connectionIdleTimeout !== null) {
         self::$connectionIdleTimeout = $Config->connectionIdleTimeout;
      }
      // @ Memory budget: the worker ledger behind bodies, the route cache and output
      if ($Config->maxWorkerPendingBytes !== null) {
         self::$maxWorkerPendingBytes = $Config->maxWorkerPendingBytes;
      }
   }

   /**
    * Set the protocol of every listener — decoder, ALPN installer — from its
    * mode and from whether `$listeners` gives it TLS.
    *
    * @param array<int,Protocols> $modes Listener index => mode, for every listener.
    */
   private function negotiate (array $modes): void
   {
      // @ HTTP protocols — Auto (default) serves HTTP/1.x + HTTP/2 (TLS-ALPN
      //   `h2,http/1.1` + cleartext prior knowledge); HTTP1 serves HTTP/1.x
      //   only; HTTP2 serves HTTP/2 only (TLS-ALPN `h2` + `Decoder_HTTP2_Only`).
      $multi = count($modes) > 1;
      $anyHTTP2 = false;
      $allHTTP2 = true;
      $anyTLSH2 = false;
      foreach ($modes as $index => $mode) {
         if ($mode !== Protocols::HTTP1) {
            $anyHTTP2 = true;
            $anyTLSH2 = $anyTLSH2 || $this->listeners[$index]['secure'] !== null;
         }
         if ($mode !== Protocols::HTTP2) {
            $allHTTP2 = false;
         }
      }
      self::$protocols = $modes[0];
      self::$enableHTTP2 = $anyHTTP2;
      self::$modes = $multi ? $modes : [];

      self::$Decoder = $allHTTP2
         ? new Decoder_HTTP2_Only
         : new Decoder_;

      self::$Decoders = [];
      if ($allHTTP2 === false) {
         $HTTP2Only = null;
         foreach ($modes as $index => $mode) {
            if ($mode === Protocols::HTTP2) {
               $HTTP2Only ??= new Decoder_HTTP2_Only;
               self::$Decoders[$index] = $HTTP2Only;
            }
         }
      }

      $InstallHTTP2 = $anyTLSH2
         ? static function (Connection $Connection): void {
            $Decoder = new Decoder_HTTP2;
            $Connection->Decoder = $Decoder;
            $Connection->decoded = $Decoder;
            self::$AttachHTTP2 ??= Closure::bind(
               static function (Decoder_HTTP2 $Decoder, Connection $Connection): void {
                  $Decoder->attach($Connection);
               },
               null,
               Decoder_HTTP2::class
            );
            (self::$AttachHTTP2)($Decoder, $Connection);
         }
         : null;

      if ($InstallHTTP2 !== null && $this->listeners[0]['secure'] !== null && $modes[0] !== Protocols::HTTP1) {
         self::$Protocols['h2'] = $InstallHTTP2;
      }
      else {
         // ? Statics survive re-configuration in the same process — never
         //   inherit a previous instance's installer.
         unset(self::$Protocols['h2']);
      }

      self::$ListenerProtocols = [];
      if ($multi) {
         foreach ($modes as $index => $mode) {
            self::$ListenerProtocols[$index] = (
               $InstallHTTP2 !== null
               && $this->listeners[$index]['secure'] !== null
               && $mode !== Protocols::HTTP1
            )
               ? ['h2' => $InstallHTTP2]
               : [];
         }
      }
   }

   /**
    * Start the HTTP server and retire its Auto-TLS namespace lease when any
    * setup/readiness exception aborts startup before the server can own it.
    */
   public function start (): bool
   {
      $this->startupReady = false;
      try {
         return parent::start();
      }
      catch (Throwable $Throwable) {
         $this->abort();
         throw $Throwable;
      }
   }

   /** Retire a pre-readiness Auto-TLS lease after startup aborts. */
   private function abort (): void
   {
      $AutoTLS = $this->AutoTLS;
      if ($this->startupReady === false && $AutoTLS !== null) {
         $AutoTLS->retire();
      }
   }

   /**
    * Register an event handler for the HTTP Server.
    *
    * @param Event&BackedEnum $Event The event to listen to.
    * @param Closure $Callback The event callback.
    *
    * @return self The HTTP Server instance, for chaining.
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback
   ): self
   {
      if ($Event instanceof Events === false) {
         throw new InvalidArgumentException('Invalid HTTP Server event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }
      $this->Events[$Event->value] = true;

      match ($Event) {
         Events::RequestReceived => $this->listen($Callback),
         Events::ServerAdvertised => $this->onServerAdvertised = $Callback,
         Events::ServerStarted => $this->onServerStarted = $Callback,
         Events::ServerStopped => $this->onServerStopped = $Callback,
      };

      // :
      return $this;
   }

   private function listen (Closure $Callback, bool $auto = false): void
   {
      if (isset(SAPI::$Middlewares) === false) {
         SAPI::$Middlewares = new Middlewares;
      }

      $this->autoWired = $auto;
      SAPI::$Handler = $Callback;
   }

   /**
    * Boot the Server API (honoring `Modes::Test`), or bail when no request
    * handler is wired. Overrides the base for the HTTP-specific error message.
    *
    * ! Honor server Mode: under `Modes::Test` the constructor installs
    *   `Encoder_Testing`; booting `Production` here would flip it back to
    *   `Encoder_` right before fork, leaving workers racing SIGUSR1
    *   (`@test init`) against the first request and serving 503 from `Encoder_`
    *   before the handler is installed.
    */
   protected function loading (): void
   {
      // ? Self-contained Modes::Test suites (HTTP/2, ACME, Metrics, …) wire
      //   their own RequestReceived handler and production Encoder_ before
      //   start(): skip booting the index-based E2E test harness so Encoder_ is
      //   preserved and tests/E2E/*.Test.php is never loaded (avoiding static
      //   Upgrade/state leaks across persistent parallel workers).
      if (
         $this->Mode === Modes::Test
         && (self::$Encoder instanceof Encoder_Testing) === false
         && (isSet(SAPI::$Handler) || self::$Router->populated)
      ) {
         if (isSet(SAPI::$Handler) === false) {
            $this->listen(
               static fn (Request $Request, Response $Response, Router $Router): Generator => $Router->routing(),
               auto: true
            );
         }

         return;
      }

      if (self::$Application) {
         self::$Application::boot(
            $this->Mode === Modes::Test
               ? Environments::Test
               : Environments::Production
         );
      }

      if (
         isSet(SAPI::$Handler) === false
         && (self::$Encoder instanceof Encoder_Testing) === false
      ) {
         if (self::$Router->populated) {
            $this->listen(
               static fn (Request $Request, Response $Response, Router $Router): Generator => $Router->routing(),
               auto: true
            );
         }
         else if (self::$Application === null) {
            $this->Logger->log(error: '@\;No request handler defined. Call on(Events::RequestReceived, ...) before start().@\;');
            exit(1);
         }
      }
   }

   /**
    * Pre-fork setup: warn when a full request body cannot fit the worker
    * memory budget, initialize the stable cross-worker upload controller
    * inode, then purge temp files orphaned by a previous crashed run.
    */
   protected function booting (): void
   {
      // ? Unfinished in-memory bodies hold at most half of the worker memory
      //   budget and at most `Bodies::$maxWorkerBodySize` raw bytes: a body of
      //   `maxBodySize` that fits neither is always refused. The raw compare
      //   runs first, so weigh() never sees a size near PHP_INT_MAX.
      $body = Request::$maxBodySize;
      $share = intdiv(max(0, self::$maxWorkerPendingBytes), 2);
      $raw = Bodies::$maxWorkerBodySize;
      if ($body > $raw) {
         $this->Logger->log(
            warning: "A request body of maxBodySize ({$body} bytes) cannot fit the raw ceiling on unfinished bodies per worker (Bodies::\$maxWorkerBodySize, {$raw} bytes): such non-multipart bodies, or multipart text fields, are refused (503 on HTTP/1.1, 413 on HTTP/2). Raise that ceiling or lower maxBodySize.@.;"
         );
      }
      else if ($body > $share || Buffers::weigh($body) > $share) {
         $this->Logger->log(
            warning: "A request body of maxBodySize ({$body} bytes) cannot fit what unfinished bodies may hold ({$share} bytes, half of maxWorkerPendingBytes, at their allocator footprint): such non-multipart bodies, or multipart text fields, are refused (503 on HTTP/1.1, 413 on HTTP/2). Raise maxWorkerPendingBytes (and memory_limit) or lower maxBodySize.@.;"
         );
      }
      // ? HTTP/2 also caps the bodies of one connection
      $http2 = self::$enableHTTP2 && self::$protocols !== Protocols::HTTP1;
      if (self::$enableHTTP2 && self::$modes !== []) {
         $http2 = false;
         foreach (self::$modes as $mode) {
            if ($mode !== Protocols::HTTP1) {
               $http2 = true;
               break;
            }
         }
      }
      if ($http2 && $body > Decoder_HTTP2::$maxConnectionBodySize) {
         $limit = Decoder_HTTP2::$maxConnectionBodySize;
         $this->Logger->log(
            warning: "A request body of maxBodySize ({$body} bytes) cannot fit the {$limit} bytes one HTTP/2 connection may hold (Decoder_HTTP2::\$maxConnectionBodySize): over HTTP/2 such bodies are refused with 413.@.;"
         );
      }

      // @ On a mounted-project root launch with a runtime user, softly
      //   provision the remaining per-project runtime directories so demoted
      //   workers can write under a root-owned project storage subtree.
      if (Context::$project !== '' && posix_getuid() === 0 && $this->user !== null) {
         $this->provision([
            'files' => 0o700,
            'queues' => 0o700,
            'schedule' => 0o700,
            'security/jwt' => 0o700,
         ], strict: false);
      }

      // @ Keep the controller inode under the protected per-service process
      //   state namespace. Workers and a re-executed demoted master reopen
      //   independent descriptors without gaining pathname replacement rights.
      if (Downloads::init(
         path: $this->Process->State->pidLockFile . '.downloads',
         user: $this->user,
         group: $this->group,
      ) === false) {
         // ! Safe degraded mode: keep non-upload routes available, but every
         //   positive multipart file reservation fails closed in reserve().
         //   Never silently advertise an aggregate ceiling that is disabled.
         $this->Logger->log(
            critical: '@\;Aggregate download disk controller unavailable: multipart file writes will fail closed until the server is restarted with a valid counter inode and advisory locking.@.;'
         );
      }
      // @ Purge temp files orphaned by a previous (crashed) run before the
      //   first worker fork — no upload is in-flight yet, so a full sweep is
      //   safe (audit F-10). Filesystem deletion is never performed with root
      //   authority (audit H2). The shared counter is reset to 0 by init().
      // ! The metrics endpoint's snapshot directory — before the purge, which
      //   empties it with the runtime identity's authority
      if (self::$metrics !== null) {
         $this->census();
      }
      $this->purge();
      // @ A root server that does not demote verifies deferred RateLimit SysV
      //   stores directly before forking workers.
      if (posix_getuid() === 0 && $this->user === null) {
         try {
            RateLimit::verify();
         }
         catch (Throwable $Error) {
            $this->refuse(Reporter::defuse($Error->getMessage()));
         }
      }
      // ? A root launch: the instance directory was made by the purge's
      //   demoted child — the workers must find it, the runtime user's own
      if (self::$Census !== null && posix_getuid() === 0 && $this->user !== null) {
         $this->census(created: true);
      }

      // @ Auto-TLS — own the storage tree, bind the HTTP-01 gate and fork
      //   the port-80 helper. Master-side, pre-fork and PRE-DEMOTE: binding
      //   a port < 1024 is impossible after privileges are dropped.
      if ($this->AutoTLS !== null) {
         $this->prime();
      }

      // @@ Protocol upgrades the routes registered (built at the top level of
      //    their route files, so before this fork)
      $share = intdiv(max(0, self::$maxWorkerPendingBytes), 2);
      foreach (self::$Upgrades as $class => $Upgrade) {
         // ? One message must fit what unfinished inbound data may hold
         $limit = $Upgrade['limit'];
         if ($limit > $share || Buffers::weigh($limit) > $share) {
            $this->Logger->log(
               warning: "A message of up to {$limit} bytes, which the routes upgrading to {$class} accept, cannot fit what unfinished inbound data may hold ({$share} bytes, half of maxWorkerPendingBytes, at its allocator footprint): such messages are refused. Raise maxWorkerPendingBytes (and memory_limit) or lower the endpoint's message limit.@.;"
            );
         }

         // ? One worker relays to no one
         if ($this->workers <= 1) {
            continue;
         }

         // @@ One datagram socketpair per worker, inherited by every worker
         $Pairs = [];
         for ($worker = 0; $worker < $this->workers; $worker++) {
            $Pair = self::pair(STREAM_SOCK_DGRAM);
            if ($Pair === false) {
               foreach ($Pairs as $Built) {
                  foreach ($Built as $End) {
                     fclose($End);
                  }
               }
               $Pairs = [];
               $this->Logger->log(
                  warning: "@\\;The cross-worker bus of {$class} could not be created: its sessions reach only the ones on their own worker.@\\;"
               );
               break;
            }
            $Pairs[$worker] = $Pair;
         }
         if ($Pairs !== []) {
            $this->buses[$class] = $Pairs;
         }
      }
   }

   /**
    * Prepare the metrics endpoint's snapshot directory —
    * `<storage>/observability/<instance>/`, owner-only — or refuse the launch.
    *
    * On a root launch with a runtime `user`, `observability/` is provisioned
    * like every directory the workers write (created and handed over, or
    * refused) and the instance directory is made inside it by `purge()`'s
    * demoted child — root never creates a name below a directory another
    * identity owns; a second call (`created: true`) checks it after the
    * purge. Otherwise the process is the runtime identity: it creates both.
    * Either way a link, an inode of another kind, a directory of another
    * owner or one that others can read refuses the launch. The directory is
    * emptied by `purge()` — here when no demotion follows, in its demoted
    * child otherwise.
    *
    * @param bool $created Only check the instance directory the demoted child made.
    */
   private function census (bool $created = false): void
   {
      // ! `<ShortClass or project>.<port>` — one directory per instance
      $instance = basename($this->Process->State->pidFile, '.json');
      $directories = [
         'observability' => 0o700,
         "observability/{$instance}" => 0o700,
      ];
      $base = Context::locate();
      $localRoot = Context::$project !== '' && Context::$root !== ''
         ? rtrim(Context::$root, '/')
         : '';
      $prefix = Context::$project !== '' && $localRoot === ''
         ? 'projects/' . Context::$project . '/'
         : '';
      $displayPrefix = $localRoot !== ''
         ? "{$localRoot}/"
         : "storage/{$prefix}";
      $directory = "{$base}observability/{$instance}";

      // @
      $demoted = posix_getuid() === 0 && $this->user !== null;
      $refusal = $demoted && $created === false
         ? $this->provision(['observability' => 0o700])
         : null;
      if ($demoted === false || $created) {
         $UID = posix_geteuid();
         if ($created) {
            $user = posix_getpwnam((string) $this->user);
            $UID = $user === false ? -1 : (int) $user['uid'];
         }
         // ? Prepare project ancestors fail-closed and verify every ancestor
         //   inside project/kit storage is a plain directory (never a symlink)
         if ($created === false && Context::prepare($directory) === false) {
            $cause = Context::$reason;
            $reason = $cause !== '' ? " ({$cause})" : '';
            $refusal = "{$displayPrefix}observability could not be prepared safely{$reason}: the metrics endpoint keeps its snapshots there.";
         }
         if ($refusal === null) {
            if ($localRoot !== '') {
               $ancestors = [$localRoot];
            }
            else {
               $storage = BOOTGLY_STORAGE_DIR === '/'
                  ? '/'
                  : rtrim(BOOTGLY_STORAGE_DIR, '/');
               $ancestors = [$storage];
               if (Context::$project !== '') {
                  $projectsRoot = $storage === '/'
                     ? '/projects'
                     : "{$storage}/projects";
                  $ancestors[] = $projectsRoot;
                  $ancestors[] = "{$projectsRoot}/" . Context::$project;
               }
            }
            foreach ($ancestors as $ancestor) {
               clearstatcache(true, $ancestor);
               $ancestorState = @lstat($ancestor);
               if (
                  is_array($ancestorState) === false
                  || ((int) $ancestorState['mode'] & 0170000) !== 0040000
               ) {
                  $refusal = "{$displayPrefix}observability has an unsafe ancestor (`{$ancestor}`): the metrics endpoint keeps its snapshots there.";
                  break;
               }
            }
         }
         if ($refusal === null) {
            foreach ($directories as $name => $mode) {
               $path = "{$base}{$name}";
               $label = $name;
               if ($created === false && @lstat($path) === false) {
                  $previousMask = umask(0077);
                  try {
                     @mkdir($path, $mode);
                  }
                  finally {
                     umask($previousMask);
                  }
               }
               clearstatcache(true, $path);
               $entry = @lstat($path);
               if (is_array($entry) === false || ((int) $entry['mode'] & 0170000) !== 0040000) {
                  $made = $created
                     ? "the startup child running as {$this->user} did not create it — see the cleanup line above"
                     : 'a link, another kind of file, or it could not be created';
                  $refusal = "{$displayPrefix}{$label} is not a plain directory ({$made}): the metrics endpoint keeps its snapshots there.";
                  break;
               }
               if ((int) $entry['uid'] !== $UID) {
                  $refusal = "{$displayPrefix}{$label} belongs to another user: the metrics endpoint's snapshots must be this process' own.";
                  break;
               }
               if (((int) $entry['mode'] & 0o077) !== 0) {
                  $refusal = "{$displayPrefix}{$label} is open to other users: run `chmod 700 {$path}` before starting.";
                  break;
               }
            }
         }
      }
      // ? Without its snapshot directory the endpoint could only answer
      //   this worker's own metrics: the launch is refused
      if ($refusal !== null) {
         $this->refuse($refusal);
      }

      // ? The check after the purge: the endpoint is ready
      if ($created) {
         return;
      }

      self::$Census = new Census($directory);
      // @ Nothing from a previous run is merged: emptied now when no
      //   demotion follows (the directory is this process' own), else by the
      //   purge's demoted child
      if ($demoted === false) {
         self::$Census->clear();
      }

      // ? Without a token, any process on an allowed address reads the
      //   metrics — and so does every client of a reverse proxy on one that
      //   adds no forwarding header: said at every start
      $Access = self::$Access;
      if ($Access !== null && $Access->guarded === false) {
         $path = self::$metrics;
         $allow = implode(', ', $Access->allow);
         $this->Logger->log(
            warning: "Metrics endpoint {$path} is served without a token to {$allow}: a reverse proxy on one of these addresses must not forward it, or set a token.@.;"
         );
      }
   }

   /**
    * Run the startup orphan sweep with only the configured runtime authority.
    *
    * The download directory is intentionally runtime-owned and replaceable.
    * A privileged pathname sweep beneath it would therefore let that identity
    * redirect deletion into a root-only tree. On a privileged launch, isolate
    * the operation in a short-lived child and irreversibly demote it first.
    * Failure is safe: startup may leave stale temp files, but never retries the
    * deletion as root. Worker reconciliation still repairs the byte counter.
    */
   private function purge (): void
   {
      // A process with neither real nor effective UID 0 already has only its
      // runtime filesystem authority; no privilege-separation fork is needed.
      if (posix_getuid() !== 0 && posix_geteuid() !== 0) {
         Downloads::sweep();
         return;
      }

      // demote() can safely establish the configured identity only from a
      // real-root launch. Never attempt the sweep under an ambiguous setuid
      // identity or when no runtime user was configured.
      if (posix_getuid() !== 0 || $this->user === null) {
         if (posix_getuid() !== 0 && posix_geteuid() === 0 && RateLimit::$deferred > 0) {
            $this->refuse('deferred RateLimit shared-memory verification cannot demote safely from a setuid-root process.');
         }
         $this->Logger->log(
            critical: '@\;Startup upload orphan cleanup skipped: no safe non-root runtime identity is available.@.;'
         );
         return;
      }

      // ! Preload Reporter and its sanitizers before fork()+demote() in case
      //   the framework tree is not readable by the runtime identity.
      Reporter::defuse('');
      $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $PID = pcntl_fork();
      if ($PID < 0) {
         if (is_array($Pair)) {
            fclose($Pair[0]);
            fclose($Pair[1]);
         }
         if (RateLimit::$deferred > 0) {
            $this->refuse('privilege-separation fork failed before deferred RateLimit verification.');
         }
         $this->Logger->log(
            critical: '@\;Startup upload orphan cleanup skipped: privilege-separation fork failed.@.;'
         );
         return;
      }

      if ($PID === 0) {
         // # Sweep child
         // ! As in `guard()`: what it throws ends here. The master reads the
         //   signal as a sweep that was not completed, and goes on: `exit(1)`
         //   would refuse the start
         try {
            $this->reclaim($Pair);
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'uploads.purge']);
            $this->perish();
         }
      }

      if (is_array($Pair)) {
         fclose($Pair[1]);
      }

      $status = 0;
      $reaped = $this->await($PID, $status, 5_000_000_000);
      $timedOut = $reaped === 0;

      if ($reaped === 0) {
         posix_kill($PID, SIGTERM);
         $reaped = $this->await($PID, $status, 500_000_000);
      }
      if ($reaped === 0) {
         posix_kill($PID, SIGKILL);
         $reaped = $this->await($PID, $status, 1_000_000_000);
      }

      $payload = '';
      if (is_array($Pair)) {
         stream_set_blocking($Pair[0], false);
         $raw = @stream_get_contents($Pair[0], 4096);
         if (is_string($raw)) {
            $payload = $raw;
         }
         fclose($Pair[0]);
      }

      // Never start workers while an untracked cleanup child may still be
      // traversing the upload tree. Parent exit also lets the system reaper
      // adopt a child stuck in uninterruptible kernel I/O.
      if ($reaped !== $PID && $reaped !== -1) {
         $this->refuse('the upload cleanup child could not be stopped and reaped safely.');
      }
      if ($reaped === -1) {
         $this->refuse('the upload cleanup child status could not be verified.');
      }

      if (str_starts_with($payload, 'ERR:')) {
         $reason = trim(substr($payload, 4));
         $this->refuse($reason !== '' ? $reason : 'Deferred RateLimit verification failed.');
      }

      $verified = is_array($Pair)
         ? trim($payload) === 'OK'
         : ($timedOut === false && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
      if (RateLimit::$deferred > 0 && $verified === false) {
         $this->refuse('Deferred RateLimit verification did not complete in the demoted child.');
      }

      if (
         $timedOut
         || pcntl_wifexited($status) === false
         || pcntl_wexitstatus($status) !== 0
      ) {
         // Never fall back to a privileged sweep after a child failure.
         $this->Logger->log(
            critical: '@\;Startup upload orphan cleanup was not completed by the demoted child.@.;'
         );
         // ? An explicit exit(1) from the demoted child signals a fatal
         //   startup preflight failure (demotion or deferred RateLimit probe):
         //   abort before forking workers.
         if ($timedOut === false && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 1) {
            if (is_resource($this->daemonReady)) {
               @fwrite($this->daemonReady, 'fail!Startup upload orphan cleanup was not completed by the demoted child.');
               @fclose($this->daemonReady);
               $this->daemonReady = null;
            }
            exit(1);
         }
      }
   }

   /**
    * Startup sweep child body: drop root for good, verify the deferred
    * RateLimit stores, then remove what a previous run left behind.
    *
    * @param array<int,resource>|false $Pair The channel to the master: this child answers on its second end.
    */
   private function reclaim (false|array $Pair): never
   {
      if (is_array($Pair)) {
         fclose($Pair[0]);
      }
      // Auxiliary children must not retain descriptors that represent the
      // serving process or share the upload controller's flock identity.
      // ! An auxiliary child's exit is a handoff — the project keeps serving
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }
      $this->unlock(release: false);
      $this->Process->State->detach();
      Downloads::destroy();
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS !== null) {
         $AutoTLS->Swaps->release();
      }

      if (is_resource($this->daemonReady)) {
         fclose($this->daemonReady);
         $this->daemonReady = null;
      }
      $this->forget();

      foreach ($this->Listeners as $Listener) {
         fclose($Listener);
      }
      $this->Listeners = [];

      // The master's handlers can stop or reload the server and must never
      // execute inside this filesystem-only auxiliary child.
      foreach ([
         SIGALRM, SIGUSR1, SIGURG, SIGHUP, SIGINT, SIGQUIT, SIGTERM,
         SIGTSTP, SIGCONT, SIGUSR2, SIGCHLD, SIGIOT, SIGIO
      ] as $signal) {
         pcntl_signal($signal, SIG_DFL);
      }
      pcntl_sigprocmask(SIG_SETMASK, []);

      $this->demote();
      if (posix_geteuid() === 0) {
         if (is_array($Pair)) {
            @fclose($Pair[1]);
         }
         exit(1);
      }

      // @ Verify deferred RateLimit SysV shared-memory stores under the
      //   real runtime UID before workers serve live traffic.
      try {
         RateLimit::verify();
      }
      catch (Throwable $Error) {
         $message = trim(Reporter::defuse($Error->getMessage()));
         if ($message === '') {
            $message = 'Deferred RateLimit verification failed.';
         }
         $message = substr($message, 0, 4092);
         if (is_array($Pair)) {
            @fwrite($Pair[1], "ERR:{$message}");
            @fclose($Pair[1]);
         }
         elseif (defined('STDERR') && is_resource(STDERR)) {
            @fwrite(STDERR, "Server not started: {$message}\n");
         }
         exit(1);
      }
      if (is_array($Pair)) {
         @fwrite($Pair[1], "OK\n");
         @fclose($Pair[1]);
      }

      // @ The metrics endpoint's instance directory first — the sweep may
      //   outlast this child's budget: made by the runtime identity inside
      //   the `observability/` it was handed (the master checks it before
      //   forking the workers), then emptied
      $Census = self::$Census;
      if ($Census !== null) {
         if (@lstat($Census->directory) === false) {
            @mkdir($Census->directory, 0o700);
         }
         $Census->clear();
      }
      Downloads::sweep();
      exit(0);
   }

   /**
    * Refuse startup, reporting a sanitized reason to the logger, the daemon
    * readiness channel (when detached) and STDERR (when display is silenced and
    * STDERR is still open) before exiting.
    */
   private function refuse (string $reason): never
   {
      $defused = Reporter::defuse($reason);
      $this->Logger->log(critical: "@\\;Server not started: {$defused}@\\;");
      if (is_resource($this->daemonReady)) {
         @fwrite($this->daemonReady, substr("fail!Server not started: {$defused}", 0, 1029));
         @fclose($this->daemonReady);
         $this->daemonReady = null;
      }
      if (Display::$segments === Display::NONE && defined('STDERR') && is_resource(STDERR)) {
         @fwrite(STDERR, "Server not started: {$defused}\n");
      }

      exit(1);
   }

   /**
    * Wait for one exact auxiliary child without allowing signals or a blocking
    * filesystem operation to make startup wait forever.
    *
    * @param int $status Raw wait status, populated only when `$PID` is reaped.
    * @param int $timeoutNS Monotonic timeout in nanoseconds.
    *
    * @return int `$PID` when reaped, `0` on timeout, or `-1` on wait failure.
    */
   private function await (int $PID, int &$status, int $timeoutNS): int
   {
      $deadline = (int) hrtime(true) + $timeoutNS;
      do {
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         if ($reaped === $PID) {
            return $reaped;
         }
         if ($reaped === -1) {
            if (pcntl_get_last_error() !== PCNTL_EINTR) {
               return -1;
            }
            $reaped = 0;
         }

         if ((int) hrtime(true) >= $deadline) {
            break;
         }
         usleep(10_000);
      } while (true);

      return $reaped;
   }

   /** Reap one exited child, or prove that no process remains at its PID. */
   private function reap (int $PID, int $timeoutNS = 10_000_000): bool
   {
      if ($PID < 2) {
         return true;
      }
      $status = 0;
      $reaped = $this->await($PID, $status, $timeoutNS);

      return $reaped === $PID
         || ($reaped === -1 && posix_kill($PID, 0) === false);
   }

   /** @return array<string,resource> */
   protected function export (): array
   {
      $AutoTLS = $this->AutoTLS;
      if (is_resource($this->Gate) === false || $AutoTLS === null) {
         return [];
      }

      $name = 'http01.gate';
      if ($this->helper > 1 && $this->helperReady) {
         if ($this->ping($this->helper) === false) {
            if ($this->reap($this->helper) === false) {
               return ['!http01.gate' => $this->Gate];
            }
            $this->helper = 0;
            $this->helperReady = false;
            $this->helperInherited = false;
            $this->helperStarted = '';

            return [$name => $this->Gate];
         }
         $started = $this->identify($this->helper);
         if (
            $started === null
            || ($this->helperStarted !== '' && $started !== $this->helperStarted)
         ) {
            // An invalid resource name makes the base relay fail before worker
            // drain. Silently downgrading to Gate-only would orphan a live but
            // untracked helper if /proc identity proof transiently failed.
            return ['!http01.gate' => $this->Gate];
         }
         $this->helperStarted = $started;
         $spool = substr(hash('sha256', $AutoTLS->challenges), 0, 20);
         $name .= ".{$this->helper}.{$started}.{$spool}";
      }

      return [$name => $this->Gate];
   }

   /** @param array<string,resource> $Resources */
   protected function import (array $Resources): bool
   {
      if ($Resources === []) {
         return true;
      }
      $name = array_key_first($Resources);
      $Gate = $Resources[$name];
      if (
         count($Resources) !== 1
         || preg_match('/^http01\.gate(?:\.([1-9][0-9]*)\.([1-9][0-9]*)\.([a-f0-9]{20}))?$/D', $name, $matches) !== 1
         || is_resource($Gate) === false
      ) {
         return false;
      }
      // ? Auto-TLS left the configuration, or its validation port moved: this
      //   gate has no use here
      $AutoTLS = $this->AutoTLS;
      $usable = $AutoTLS !== null && $this->validate($Gate, $AutoTLS->port);
      /** @var resource $Gate */
      // The authenticated relay carried process identity as metadata on the
      // already-validated Gate. pcntl_exec preserves this master's PID, so a
      // live direct child with the same /proc start time is the exact helper
      // from the previous image, not a recycled PID. The spool hash detects a
      // configuration change before readiness/issuance is advertised.
      $PID = isset($matches[1]) ? (int) $matches[1] : 0;
      $started = $matches[2] ?? '';
      $spool = $matches[3] ?? '';
      $inherited = $PID > 1 && $started !== '';
      $authenticated = $inherited && $this->verify($PID, $started);
      // ? The spool hash detects a configuration change: a helper that answers
      //   from the previous challenge directory cannot serve this image.
      $adoptable = $usable
         && $authenticated
         && hash_equals(
            $spool,
            substr(hash('sha256', $AutoTLS->challenges), 0, 20)
         );

      // ? Retire the inherited helper, never refuse the handoff.
      //
      // !! This runs on the FRESH image. The old one has already drained its
      //   workers, closed its listeners and `pcntl_exec`ed itself away, so a
      //   `false` here reaches `start()`'s `exit(1)` with nothing left to fall
      //   back into: the refusal IS the outage, ports 80 and 443 released while
      //   the operator's console reported the reload as sent. That is the
      //   opposite of `export()`, whose refusal is safe precisely because it
      //   runs before a single worker is drained.
      //
      //   Both reasons to distrust the inherited helper are recoverable here,
      //   because `pcntl_exec` preserved the parentage: it is a live DIRECT
      //   CHILD of this exact PID, so `terminate()` retires it deterministically
      //   and `prime()`/`supervise()` fork a fresh one on the current spool.
      //   The cost is the brief HTTP-01 pause this handoff exists to remove —
      //   the pre-fix behaviour — instead of the whole service. `started` is
      //   deliberately omitted so an unprovable generation cannot re-enter the
      //   fail-closed branch inside `terminate()`.
      $retired = $inherited === false || $adoptable || $this->terminate($PID);
      // ?: Nothing here answers on the old gate: `prime()` binds the new one
      if ($usable === false) {
         fclose($Gate);
         if ($retired === false) {
            $this->Logger->log(
               critical: "@\\;Auto-TLS: the former HTTP-01 helper (PID {$PID}) could not be proved retired: it may still hold its validation port.@\\;"
            );
         }

         return true;
      }
      if ($retired === false) {
         // Retirement itself could not be proved. Only here is the ambiguity
         // real: continuing would leave a second responder on this port,
         // answering from a spool this image does not own.
         return false;
      }

      $this->Gate = $Gate;
      if ($adoptable) {
         $this->helper = $PID;
         $this->helperReady = true;
         $this->helperInherited = true;
         $this->helperStarted = $started;
      }

      return true;
   }

   /** Give up a listener; Auto-TLS goes with the last one it secures. */
   protected function forfeit (int $index): void
   {
      parent::forfeit($index);

      unset(self::$ports[$index]);
      if (self::$healths !== []) {
         unset(self::$healths[$index]);
      }

      // ?
      if ($this->AutoTLS === null || in_array($index, $this->autoTLSListeners, true) === false) {
         return;
      }

      $this->autoTLSListeners = array_values(array_diff($this->autoTLSListeners, [$index]));
      if ($this->autoTLSListeners === []) {
         $this->halt();
         $this->AutoTLS->retire();
         $this->AutoTLS = null;
      }
   }

   /** @return array<string,mixed> */
   protected function recall (): array
   {
      return [
         ...parent::recall(),
         'protocols' => (self::$modes[0] ?? self::$protocols)->name,
         'health' => self::$healths === [] ? self::$health : (self::$healths[0] ?? null),
         // ! Auto-TLS renews its certificate: only one of the same domains can go on doing it
         'domains' => in_array(0, $this->autoTLSListeners, true) ? $this->AutoTLS?->domains : null
      ];
   }

   /**
    * Add the primary listener of the previous image, with its own protocol
    * mode. One that Auto-TLS secured stays with it when this configuration
    * gives it the same options; otherwise it keeps the certificate it had,
    * which nothing renews.
    */
   protected function restore (array $former, #[SensitiveParameter] array $primary): int
   {
      $modes = self::$modes !== [] ? self::$modes : [0 => self::$protocols];
      $healths = self::$healths;

      $index = parent::restore($former, $primary);

      $modes[$index] = Protocols::Auto;
      foreach (Protocols::cases() as $Protocol) {
         if ($Protocol->name === ($primary['protocols'] ?? null)) {
            $modes[$index] = $Protocol;
         }
      }
      $this->negotiate($modes);

      self::$ports[$index] = (int) $this->listeners[$index]['port'];
      // ? An older image (v1.5.9 / v1.6.0-beta.1) sends no `health` key in
      //   `$primary`: keep the new server's default `self::$health` instead of
      //   silently disabling health on the retained address.
      $restoredHealth = array_key_exists('health', $primary)
         ? (is_string($primary['health']) ? $primary['health'] : null)
         : self::$health;
      if ($healths !== [] || $restoredHealth !== self::$health) {
         if ($healths === []) {
            foreach ($this->listeners as $listenerIndex => $_) {
               $healths[$listenerIndex] = self::$health;
            }
         }
         $healths[$index] = $restoredHealth;
         self::$healths = $healths;
      }

      // ?
      $AutoTLS = $this->AutoTLS;
      $secure = $this->listeners[$index]['secure'];
      if ($AutoTLS === null || $secure === null || $AutoTLS->domains !== ($primary['domains'] ?? null)) {
         return $index;
      }
      $Snapshot = $AutoTLS->snapshot();
      if ($Snapshot !== null) {
         $managed = $this->compose($AutoTLS, $Snapshot, $index);
         // ! The certificate is what Auto-TLS changes: the rest has to be the same
         $certificate = ['local_cert' => true, 'local_pk' => true];
         $before = array_diff_key($secure, $certificate);
         $after = array_diff_key($managed, $certificate);
         ksort($before);
         ksort($after);
         if ($before === $after) {
            $this->listeners[$index]['secure'] = $managed;
            $this->autoTLSListeners[] = $index;
         }
      }

      // :
      return $index;
   }

   protected function transpose (int $index): void
   {
      $modes = self::$modes;

      parent::transpose($index);

      [$modes[0], $modes[$index]] = [$modes[$index], $modes[0]];
      $this->negotiate($modes);
      if (isSet(self::$ports[0], self::$ports[$index])) {
         [self::$ports[0], self::$ports[$index]] = [self::$ports[$index], self::$ports[0]];
      }
      if (self::$healths !== []) {
         $primaryHealth = self::$healths[0] ?? null;
         $otherHealth = self::$healths[$index] ?? null;
         self::$healths[0] = $otherHealth;
         self::$healths[$index] = $primaryHealth;
         self::$health = $otherHealth;
      }
      $listeners = [];
      foreach ($this->autoTLSListeners as $listener) {
         $listeners[] = match ($listener) {
            0 => $index,
            $index => 0,
            default => $listener
         };
      }
      sort($listeners);
      $this->autoTLSListeners = $listeners;
   }

   /** Remove the metrics snapshots of an instance that a reload renamed, as a stop does. */
   protected function dissolve (State $Former): void
   {
      $instance = basename($Former->pidFile, '.json');
      $directory = Context::locate("observability/{$instance}");
      // ? Only a directory of this process' own
      $entry = @lstat($directory);
      if (
         is_array($entry)
         && ((int) $entry['mode'] & 0170000) === 0040000
         && (int) $entry['uid'] === posix_geteuid()
      ) {
         new Census($directory)->remove();
      }
   }

   /** Do not carry the old Auto-TLS namespace lease through pcntl_exec. */
   protected function unload (): void
   {
      // @ The protocol buses: the fresh image builds its own
      $this->disband();

      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS !== null) {
         $AutoTLS->Swaps->release();
      }
      parent::unload();
   }

   /**
    * Close the protocol upgrades' cross-worker buses and forget the
    * protocols the routes registered: the workers are gone (a stop), or this
    * image is about to be replaced (a reload).
    */
   private function disband (): void
   {
      // @@
      foreach ($this->buses as $Pairs) {
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }
      $this->buses = [];
      self::$Upgrades = [];
   }

   /**
    * Do not advertise startup until every current worker has bound its socket,
    * sealed/probed the startup credential and persisted an ACK for the exact
    * published attempt. On an unprivileged launch ACKs may predate this barrier;
    * after a privileged launch the already-forked workers join the publication
    * created here by the demoted master.
    */
   protected function ready (): bool
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         $this->startupReady = true;
         return true;
      }

      // exchange() creates a deferred initial rendezvous only now, after the
      // master has irreversibly dropped to the runtime identity. request()
      // also performs the lease-proved stale-namespace sweep.
      $AutoTLS->Swaps->sweep();
      $crossed = $this->exchange();
      $Workers = $this->Process->Children->PIDs;
      $deadline = microtime(true)
         + ((self::$swapAckRetries + 1) * max(1, self::$swapAckTimeout))
         + 1.0;

      if ($crossed === false) {
         // ? Degraded start/reload (TLS-13): when a valid certificate is in
         //   the store and only `{path}/swaps/` could not be written, activate
         //   the validated snapshot on the master, signal workers on their
         //   beacons and require every worker to prove activation via `!`.
         if ($this->swapsDegraded === false || $this->activate($AutoTLS) === false) {
            $this->fault = $this->diagnose($Workers);
            if ($this->halt() === false) {
               $this->fault .= ' Auto-TLS auxiliary children could not be proved retired.';
            }
            $AutoTLS->retire();
            return false;
         }

         $this->notify('D');

         while (microtime(true) < $deadline) {
            pcntl_signal_dispatch();
            $this->heed();
            if ($this->audit($Workers) !== [] || $this->attest($Workers)) {
               break;
            }
            usleep(10000);
         }

         $this->heed();
         $ready = $this->audit($Workers) === [] && $this->attest($Workers);
      }
      else {
         // ! A worker that dies inside the barrier can never acknowledge — its
         //   startup credential was rejected, or it crashed. The barrier reaps
         //   without reforking (`$starting`), so a lost worker is a definitive
         //   failure: fail fast instead of waiting out the whole ACK budget.
         //   A worker that recycled served and left on purpose: not lost
         //   (`audit()`) — its slot is reforked once the barrier ends, and the
         //   acknowledgements awaited are the remaining workers'. `heed()`
         //   classifies each turn's deaths and reads the beacons first.
         while ($this->PendingSnapshot !== null && microtime(true) < $deadline) {
            pcntl_signal_dispatch();
            $this->heed();
            if ($this->audit($Workers) !== []) {
               break;
            }
            $this->reconcile();
            if ($this->PendingSnapshot === null) {
               break;
            }
            usleep(10000);
         }

         $this->heed();
         if ($this->swapsDegraded) {
            // ? Store became unwritable mid-barrier after `request.json` landed:
            //   workers activated locally and prove readiness via `!`.
            while (microtime(true) < $deadline) {
               pcntl_signal_dispatch();
               $this->heed();
               if ($this->audit($Workers) !== [] || $this->attest($Workers)) {
                  break;
               }
               usleep(10000);
            }
            $this->heed();
            $ready = $this->audit($Workers) === [] && $this->attest($Workers);
         }
         else {
            $desired = $AutoTLS->Swaps->fetch();
            $ready = $desired !== null
               && $this->audit($Workers) === []
               && $this->PendingSnapshot === null
               && $this->swapFallbackQueued === false
               && $this->appliedGeneration === $desired['generation']
               && $this->appliedAttempt === $desired['attempt'];
         }
      }
      if ($ready === false) {
         $this->fault = $this->diagnose($Workers);
         if ($this->halt() === false) {
            $this->fault .= ' Auto-TLS auxiliary children could not be proved retired.';
         }
         $AutoTLS->retire();
      }
      else if ($this->helperInherited && is_resource($this->Gate)) {
         // Workers are already serving with the fresh image. Replace the old
         // responder only after the new helper acknowledges readiness; until
         // that exact point, the inherited helper keeps HTTP-01 continuous.
         if ($this->guard(replace: true) === false) {
            $this->fault = 'Auto-TLS inherited helper ownership could not be retired safely.';
            if ($this->halt() === false) {
               $this->fault .= ' Its auxiliary children could not be proved retired either.';
            }
            $AutoTLS->retire();

            return false;
         }

         // start() published the imported helper before entering this barrier.
         // Publish the replacement immediately rather than leaving stale
         // topology until the 15-second watchdog tick.
         if ($this->Process->State->check()) {
            $this->publish();
         }
      }

      if ($ready) {
         $this->startupReady = true;
      }

      return $ready;
   }

   /**
    * Compose the reason the Auto-TLS startup barrier failed — the demoted
    * master probes the credential store it shares with the demoted workers
    * (an EACCES here IS their error), then the workers' own negative
    * acknowledgements, then the barrier bookkeeping itself.
    *
    * @param array<int,int> $Workers Worker PIDs when the barrier opened.
    */
   private function diagnose (array $Workers): string
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return '';
      }

      // # Store reachability, segment by segment — a root-owned 0700
      //   ancestor blocks traversal into an otherwise owned tree
      $walk = '';
      $previous = null;
      foreach (explode('/', trim($AutoTLS->path, '/')) as $segment) {
         if ($segment === '') {
            continue;
         }

         $walk .= "/{$segment}";
         $status = @stat($walk);
         if ($status === false) {
            $uid = posix_geteuid();
            $detail = 'it does not exist or cannot be read';
            if (is_array($previous)) {
               $mode = $previous['mode'] & 0777;
               $owner = $previous['uid'];
               if ($owner !== $uid || ($mode & 0100) === 0) {
                  $octal = sprintf('%03o', $mode);
                  $detail = "its parent is mode {$octal} owned by uid {$owner} — not traversable by uid {$uid}";
               }
            }

            return "Auto-TLS credential store unreachable at `{$walk}` (uid {$uid}): {$detail}.";
         }
         $previous = $status;
      }

      // # Sealing failure (e.g. all temporary directories full or unwritable)
      if ($this->sealError !== '') {
         return "Auto-TLS: {$this->sealError}.";
      }

      // # Failed worker acknowledgements carry their own reason
      $desired = $AutoTLS->Swaps->fetch();
      $generation = $desired['generation'] ?? null;
      $attempt = $desired['attempt'] ?? null;
      if (is_string($generation) && is_string($attempt)) {
         foreach ($AutoTLS->Swaps->collect($generation, $attempt) as $ack) {
            if ($ack['success'] === false && $ack['error'] !== '') {
               return "Auto-TLS worker {$ack['pid']} rejected the startup credential: {$ack['error']}";
            }
         }
      }

      // # Workers lost inside the barrier acknowledged nothing
      $lost = array_values($this->audit($Workers));
      if ($lost !== []) {
         $list = implode(', ', $lost);

         return "Auto-TLS worker(s) {$list} exited inside the startup barrier before acknowledging the credential.";
      }

      // :
      return 'Auto-TLS: the workers did not acknowledge the startup credential within the barrier budget.';
   }

   /**
    * Master supervision tick — the Auto-TLS pump (helper watchdog, manifest
    * watch and the renewal-need check that forks the certifier child).
    */
   protected function tick (): void
   {
      parent::tick();

      // @ Metrics endpoint — fold the snapshots of the workers that are gone
      //   (recycled, crashed, killed) into the retired totals
      $Census = self::$Census;
      if ($Census !== null) {
         $Children = $this->Process->Children;
         $Census->fold([...array_values($Children->PIDs), ...array_keys($Children->retirees)]);
      }

      if ($this->AutoTLS === null) {
         return;
      }

      $this->supervise();
   }

   /**
    * A worker's drain — its own recycle or the server's reload — hands back
    * the connections that carry no work, so their clients reconnect to a
    * serving worker instead of holding this one: an HTTP/1 keep-alive
    * connection between two requests (it answered one; it holds no partial
    * request, no request body, stream, deferred response or pending output)
    * is closed; an HTTP/2 connection gets a GOAWAY at once
    * (`Decoder_HTTP2::retire()`) and is closed once no stream is open on it.
    * A connection with unread input is left for the loop to read: its request
    * is answered — with `Connection: close`.
    *
    * A connection that never answered a request is left alone by a recycle:
    * its client may be sending its first request right now, and the
    * replacement serves everyone else. A reload leaves the server without a
    * worker until the last one is gone, so it closes that connection too when
    * nothing was ever read from it (`evict()`).
    *
    * A reload does not cut a request already on the wire: a connection just
    * opened, or answered since the pass before, is left one pass
    * (`DRAIN_INTERVAL`) to speak. The first pass has no pass before it: it
    * leaves every connection that was not seen idle for a whole second. Nor
    * does a drain of either kind cut a request that has arrived in part inside
    * a TLS record, which only `expired` tells (`Packages::reading()`).
    */
   protected function shed (): void
   {
      // @@ The protocol upgrades leave the slot's bus to the replacement — a
      //    reload forks none: the slot's sessions are read for until it leaves
      if ($this->reloading === false) {
         foreach (self::$Upgrades as $Upgrade) {
            ($Upgrade['detach'])();
         }
      }
      // @ And nobody serves meanwhile: a client that never spoke leaves too
      else {
         $this->evict();
      }

      // @@ The connections that carry no work
      $HasTransfer = self::$HasTransfer ??= Closure::bind(
         static function (Packages $Package): bool {
            return $Package->Transfer !== null
               && (
                  $Package->Transfer->uploading !== []
                  || $Package->Transfer->stagedUploading !== []
                  || $Package->Transfer->pendingResponses !== []
                  || $Package->Transfer->downloading !== []
               );
         },
         null,
         Packages::class
      );
      // ! Whether the first pass of a reload awaits an answered connection: the
      //   one-second sweep has not seen its last answer, or saw it less than a
      //   whole second ago (`used` is the wall second it did, hence the 2) —
      //   that it was seen alone says nothing of its age
      $Awaits = self::$Awaits ??= Closure::bind(
         static function (Connection $Connection, int $now): bool {
            return $Connection->writes !== $Connection->expiredWrites
               || $now - $Connection->used < 2;
         },
         null,
         Connection::class
      );
      $now = time();
      $passed = $this->passed;
      $this->passed = [];
      /** @var array<int,resource> $Sockets */
      $Sockets = [];
      foreach (Connections::$Connections as $id => $Connection) {
         // ? A TLS handshake, a closing connection, or no answer yet — or a
         //   lingering one: its own deadline ends it, and a close now would
         //   answer what the peer still sends with a reset
         if (
            $Connection->status !== Connections::STATUS_ESTABLISHED
            || $Connection->writes === 0
            || $Connection->lingering > 0
         ) {
            continue;
         }

         // ! Whether its next request may be on its way (read before
         //   `retire()`, whose GOAWAY is a write): part of a TLS record is
         //   here, or a reload finds it answered since the pass before
         $awaited = ($Connection->encrypted && $Connection->expired)
            || (
               $this->reloading
               && (
                  isSet($passed[$id])
                     ? $Connection->writes !== $passed[$id]
                     : ($Awaits)($Connection, $now)
               )
            );

         // # HTTP/2 — no new stream here; closed once its streams are done
         $Decoder = $Connection->Decoder;
         $retired = false;
         if ($Decoder instanceof Decoder_HTTP2) {
            $retired = $Decoder->retired;
            // ! A GOAWAY the socket refuses closes the connection
            $Decoder->retire();

            if (
               $Decoder->opened > 0
               || $Connection->status !== Connections::STATUS_ESTABLISHED // @phpstan-ignore notIdentical.alwaysFalse (retire() may close it)
            ) {
               continue;
            }
            // ? Already told the peer via GOAWAY on a prior pass and no stream
            //   remains open: a new stream would be refused, so PING answers or
            //   queued control frames are not work worth another pass (`TCP-114`)
            if ($retired) {
               $awaited = false;
            }
         }
         // ? A request body arriving, a stream (SSE), a download
         else if ($Decoder !== null) {
            continue;
         }

         if ($this->reloading) {
            $this->passed[$id] = $Connection->writes;
         }

         // ? A request that may be on the wire, or work the transport still owns
         if (
            $awaited
            || $Connection->carry !== ''
            || $Connection->pendingBuffer !== ''
            || $Connection->writeRegistered
            || ($HasTransfer)($Connection)
            || Ownership::check($Connection)
         ) {
            continue;
         }

         if (is_resource($Connection->Socket) === false) {
            continue;
         }

         if ($retired) {
            $Settle = self::$Settle ??= Closure::bind(
               static function (Connection $Target): void {
                  Connection::settle($Target);
               },
               null,
               Connection::class
            );
            ($Settle)($Connection);
            continue;
         }

         $Sockets[$id] = $Connection->Socket;
      }
      $this->discharge($Sockets);
   }

   /** @return array<string,mixed> Persisted HTTP and Auto-TLS topology. */
   protected function describe (): array
   {
      $state = parent::describe();
      if ($this->AutoTLS !== null) {
         $state['AutoTLS'] = [
            'validation' => $this->AutoTLS->port,
            'challenges' => $this->AutoTLS->challenges,
            // Only a locally owned, acknowledged helper is advertised. A
            // delegated server may consume a lease but never re-export it.
            'helper' => is_resource($this->Gate) ? $this->helper : 0,
            'ready' => is_resource($this->Gate) && $this->helperReady
         ];
      }

      return $state;
   }

   /**
    * Per-worker wiring: drop the inherited HTTP-01 gate descriptor — it
    * belongs to the master (rebind on helper respawn) and the helper child.
    */
   protected function wire (int $index): void
   {
      // @ Resolve ephemeral bound ports (`port: 0`) so `$Request->serverPort`
      //   reports the real kernel-assigned listening port on every listener.
      foreach ($this->Sockets as $listenerIndex => $Socket) {
         if ((self::$ports[$listenerIndex] ?? 0) === 0 && is_resource($Socket)) {
            $bound = @stream_socket_get_name($Socket, false);
            if (is_string($bound)) {
               $colon = strrpos($bound, ':');
               if ($colon !== false) {
                  self::$ports[$listenerIndex] = (int) substr($bound, $colon + 1);
               }
            }
         }
      }

      // @ Metrics endpoint — the request telemetry (once per registry), this
      //   worker's first snapshot, then one every `Census::INTERVAL` seconds
      $Census = self::$Census;
      $Observability = Observability::$Instance;
      if ($Census !== null && $Observability !== null) {
         $held = false;
         foreach ($Observability->Metrics->Metrics as $Metric) {
            if ($Metric->name === 'http_requests_total') {
               $held = true;
               break;
            }
         }
         if ($held === false) {
            new Telemetry($Observability)->boot();
         }

         $Census->write($Observability->gather());
         $this->repeat(Census::INTERVAL, static function () use ($Census): void {
            $Observability = Observability::$Instance;
            if ($Observability !== null) {
               $Census->write($Observability->gather());
            }
         });
      }

      // @@ Protocol upgrades: each protocol joins this worker to its bus
      self::$siblings = max(0, $this->workers - 1);
      foreach (self::$Upgrades as $class => $Upgrade) {
         ($Upgrade['wire'])($this->buses[$class] ?? [], $index, $this->workers);
      }

      // @ Warm declarative Router sets before the first connection arrives so
      //   streamed HTTP/2 routes (`route(..., stream: true)`) are active on stream 1
      if (self::$Encoder instanceof Encoder_Testing) {
         Decoder_HTTP2::$Streamed = null;
      }
      else {
         $Router = self::$Router;
         if ($Router->cached === false) {
            if ($this->autoWired || isSet(SAPI::$Handler) === false) {
               if ($Router->populated) {
                  $Router->warm();
               }
            }
            else {
               $Ref = new ReflectionFunction(SAPI::$Handler);
               $Return = $Ref->getReturnType();
               if (
                  $Ref->isGenerator()
                  || ($Return instanceof ReflectionNamedType && $Return->getName() === Generator::class)
               ) {
                  // ! `Router::warm()` reverts `$Router` in-place on abort or
                  //   throw so `$Router` and `$Router->Route` preserve identity
                  //   for captured `use ($Router)` groups and pre-bound closures;
                  //   snapshot `Route` mutable fields and worker-persistent
                  //   `Response` config (`Header`, `Body`, `Resources`, `View`)
                  //   against rollback.
                  $BaselineRoute = $Router->Route;
                  $BaselineParams = clone $BaselineRoute->Params;
                  $baselinePath = $BaselineRoute->path;
                  $baselineMiddlewares = $BaselineRoute->Middlewares;
                  $Response = self::$Response;
                  $BaselineHeader = $Response->Header;
                  $BaselineBody = $Response->Body;
                  $BaselineResources = $Response->Resources;
                  /**
                   * @var Closure(Resources):array{
                   *    Attach:null|(Closure(ResponseResource):mixed)|(Closure(ResponseResource,Response):ResponseResource),
                   *    Context:null|object,
                   *    resources:array<string,ResponseResource>,
                   *    definitions:array<string,Closure>,
                   *    ephemeral:bool,
                   *    Scoped:array<int,ResponseResource>,
                   *    resettable:bool,
                   *    Reference:null|WeakReference<Response>
                   * } $CaptureResources
                   */
                  $CaptureResources = Closure::bind(
                     static fn (Resources $Target): array => [
                        'Attach' => $Target->Attach,
                        'Context' => $Target->Context,
                        'resources' => $Target->resources,
                        'definitions' => $Target->definitions,
                        'ephemeral' => $Target->ephemeral,
                        'Scoped' => $Target->Scoped,
                        'resettable' => $Target->resettable,
                        'Reference' => $Target->Reference,
                     ],
                     null,
                     Resources::class
                  );
                  $resourcesSnapshot = $CaptureResources($BaselineResources);
                  $MountedView = $resourcesSnapshot['resources']['View'] ?? null;
                  $baselineViewLayout = '';
                  $baselineViewShared = [];
                  if ($MountedView instanceof View) {
                     $baselineViewLayout = $MountedView->layout;
                     $baselineViewShared = $MountedView->shared;
                  }
                  /** @var Closure(Header):array{0:array<string,string|true>,1:int} $CaptureHeader */
                  $CaptureHeader = Closure::bind(
                     static fn (Header $Header): array => [$Header->preset, $Header->presetFraming],
                     null,
                     Header::class
                  );
                  [$baselinePreset, $baselinePresetFraming] = $CaptureHeader($BaselineHeader);
                  Router::$Warming = $Router;
                  try {
                     // @ Drain through `Router::warm()` so pre-start `intercept()`
                     //   middlewares are cleared before advancing `SAPI::$Handler`
                     //   and aborts unwind before `flatten()` executes. Pass the
                     //   worker's persistent `self::$Response` so pre-yield config
                     //   (`$Response->View->layout`, `$Response->Header->preset()`)
                     //   survives onto live requests.
                     $Router->warm((static function () use ($Router, $Response): Generator {
                        $Routes = (SAPI::$Handler)(new Request, $Response, $Router);
                        if ($Routes instanceof Generator === false) {
                           throw new RuntimeException('Speculative warm-up aborted: non-Generator handler.');
                        }
                        foreach ($Routes as $Yielded) {
                           if ($Yielded instanceof Response) {
                              throw new RuntimeException('Speculative warm-up aborted: handler yielded a Response.');
                           }
                           yield $Yielded;
                        }
                     })());
                  }
                  catch (Throwable) {
                     // @ Reverted in-place by `Router::warm()`; first real request runs normally
                  }
                  finally {
                     Router::$Warming = null;
                     if (self::$Router->cached === false) {
                        $BaselineRoute->Params = $BaselineParams;
                        $BaselineRoute->path = $baselinePath;
                        $BaselineRoute->Middlewares = $baselineMiddlewares;
                        $Router->Route = $BaselineRoute;
                        // @ Preserve original `Header` object identity on abort and
                        //   restore worker-persistent preset state in-place.
                        $Response->Header = $BaselineHeader;
                        /** @var Closure(Header,array<string,string|true>,int):void $RestoreHeader */
                        $RestoreHeader = Closure::bind(
                           static function (Header $Header, array $preset, int $presetFraming): void {
                              $Header->preset = $preset;
                              $Header->presetFraming = $presetFraming;
                              $Header->dirty = true;
                              $Header->clean();
                           },
                           null,
                           Header::class
                        );
                        $RestoreHeader($BaselineHeader, $baselinePreset, $baselinePresetFraming);
                        $Response->Body = $BaselineBody;
                        // @ Preserve original `Resources` object identity on abort,
                        //   restore all 8 internal fields in-place, restore pre-mounted
                        //   `View` config (`$layout` + `$shared`), and clean any newly
                        //   mounted resources that were not in the baseline (RSRC-28).
                        $CurrentResources = $Response->Resources;
                        $baselineIds = [];
                        foreach ($resourcesSnapshot['resources'] as $BaseResource) {
                           $baselineIds[spl_object_id($BaseResource)] = true;
                        }
                        /** @var array<int,ResponseResource> $Added */
                        $Added = [];
                        foreach ($BaselineResources->resources as $Mounted) {
                           $id = spl_object_id($Mounted);
                           if (isSet($baselineIds[$id]) === false) {
                              $Added[$id] = $Mounted;
                           }
                        }
                        if ($CurrentResources !== $BaselineResources) {
                           foreach ($CurrentResources->resources as $Mounted) {
                              $id = spl_object_id($Mounted);
                              if (isSet($baselineIds[$id]) === false) {
                                 $Added[$id] = $Mounted;
                              }
                           }
                        }
                        /**
                         * @var Closure(Resources,array{
                         *    Attach:null|(Closure(ResponseResource):mixed)|(Closure(ResponseResource,Response):ResponseResource),
                         *    Context:null|object,
                         *    resources:array<string,ResponseResource>,
                         *    definitions:array<string,Closure>,
                         *    ephemeral:bool,
                         *    Scoped:array<int,ResponseResource>,
                         *    resettable:bool,
                         *    Reference:null|WeakReference<Response>
                         * }):void $RestoreResources
                         */
                        $RestoreResources = Closure::bind(
                           static function (Resources $Target, array $state): void {
                              $Target->Attach = $state['Attach'];
                              $Target->Context = $state['Context'];
                              $Target->resources = $state['resources'];
                              $Target->definitions = $state['definitions'];
                              $Target->ephemeral = $state['ephemeral'];
                              $Target->Scoped = $state['Scoped'];
                              $Target->resettable = $state['resettable'];
                              $Target->Reference = $state['Reference'];
                           },
                           null,
                           Resources::class
                        );
                        $RestoreResources($BaselineResources, $resourcesSnapshot);
                        $Response->Resources = $BaselineResources;
                        if ($MountedView instanceof View) {
                           $MountedView->layout = $baselineViewLayout;
                           $MountedView->shared = $baselineViewShared;
                        }
                        foreach ($Added as $NewResource) {
                           try {
                              $NewResource->clean();
                           }
                           catch (Throwable) {
                              // @ Keep warm-up rollback atomic even if a newly mounted resource throws on clean()
                           }
                        }
                     }
                     // @ Scrub every per-request field on `self::$Response` so Request #1
                     //   (including pre-reset `RequestEvents::Received` listeners) never
                     //   observes warm-up state while keeping worker-persistent config.
                     /** @var Closure(Response):void $ScrubResponse */
                     $ScrubResponse = Closure::bind(
                        static function (Response $Target): void {
                           $Target->Package = null;
                           $Target->Request = null;
                           $Target->Router = null;
                           $Target->RouteParams = null;
                           $Target->routePath = '';
                           $Target->RouteMiddlewares = [];
                           $Target->Exchange = null;
                           $Target->Cancellation = null;
                           $Target->linked = false;
                           $Target->Route = null;
                           $Target->Owner = $Target;

                           $Target->source = null;
                           $Target->type = null;
                           $Target->trailers = [];
                           $Target->cache = 0;
                           $Target->cacheable = true;
                           $Target->cacheGeneration = Cache::$generation;
                           if ($Target->scoped) {
                              $Target->Scope = new stdClass;
                              $Target->scoped = false;
                           }
                           $Target->content = '';
                           $Target->files = [];

                           $Target->chunked = false;
                           $Target->encoded = false;
                           $Target->hints = '';
                           $Target->stream = false;
                           $Target->initied = false;
                           $Target->prepared = true;
                           $Target->processed = true;
                           $Target->sent = false;
                           $Target->deferred = false;
                           $Target->relaxed = false;
                           if ($Target->committed || $Target->opening) {
                              $Target->opening = false;
                              $Target->committed = false;
                              $Target->Writer = null;
                              $Target->budget = 0;
                              $Target->retired = false;
                              if ($Target->confined) {
                                 $Target->confined = false;
                                 if (Response::$Confines !== null && isSet(Response::$Confines[$Target])) {
                                    Response::$Confines[$Target]->release();
                                    unset(Response::$Confines[$Target]);
                                 }
                              }
                              if ($Target->counted) {
                                 $Target->counted = false;
                                 if (Response::$streams > 0) {
                                    Response::$streams--;
                                 }
                              }
                           }
                           $Target->Header->clean();
                           $Target->Body->raw = '';
                           $Resources = $Target->Resources;
                           if ($Resources->resettable) {
                              $Resources->reset();
                           }
                           if ($Target->code !== 200) {
                              $Target->code(200);
                           }
                           $Target->touches = 0;
                        },
                        null,
                        Response::class
                     );
                     $ScrubResponse($Response);
                  }
               }
            }
         }
         Decoder_HTTP2::$Streamed = $Router->cached
            ? $Router->Streamed
            : null;
      }

      if (is_resource($this->Gate)) {
         fclose($this->Gate);
      }
      $this->Gate = null;

      // The privileged first boot cannot publish into its runtime-writable
      // tree until the master demotes after forking. Wait here, before the
      // event loop, for that publication; then join its exact lease, activate
      // the generation and durably ACK it. No Auto-TLS worker serves during
      // this rendezvous window or after a bounded failure.
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return;
      }

      // ? Degraded start or refork (TLS-13): check once in case the rendezvous
      //   store recovered before fork; otherwise activate the validated
      //   snapshot directly through the same seal, probe and hash check.
      $desired = $AutoTLS->Swaps->fetch();
      $degraded = $desired === null && $this->swapsDegraded;

      if ($desired === null && $degraded === false) {
         $master = $this->Process->master;
         $budget = max(
            5,
            ((self::$swapAckRetries + 1) * max(1, self::$swapAckTimeout)) + 1
         );
         $deadline = microtime(true) + $budget;
         do {
            $desired = $AutoTLS->Swaps->fetch();
            if ($desired !== null) {
               break;
            }
            if (str_contains($this->peek(), 'D')) {
               $degraded = true;
               break;
            }
            if (posix_getppid() !== $master) {
               break;
            }
            usleep(10000);
         } while (microtime(true) < $deadline);
      }

      $activated = $desired !== null
         ? $this->exchange()
         : ($degraded && $this->activate($AutoTLS));

      if ($activated === false) {
         $this->Logger->log(
            critical: '@\\;Auto-TLS: worker startup credential activation/acknowledgement failed; refusing to accept traffic.@\\;'
         );
         exit(1);
      }
   }

   public function stop (): void
   {
      // @ Metrics endpoint — a stopping worker leaves its last counts for the
      //   master to fold (a recycle, a reload, a stop)
      if (isset($this->Process) && $this->Process->level === 'child') {
         $Census = self::$Census;
         $Observability = Observability::$Instance;
         if ($Census !== null && $Observability !== null) {
            $Census->write($Observability->gather());
         }
      }

      // @ Tear down cross-worker upload counter (master only). The
      //   `ServerStopped` hook itself is fired by the base `stop()`.
      if (isset($this->Process) && $this->Process->level === 'master') {
         Downloads::destroy();

         // ? A helper that survives this teardown still self-exits: its own
         //   loop leaves as soon as `posix_getppid()` stops being this master.
         //   Worth a line anyway — an unproved retirement during shutdown is
         //   how a stale responder reaches the next start().
         if ($this->halt() === false) {
            $this->Logger->log(
               critical: '@\;Auto-TLS: could not prove its auxiliary children were retired during shutdown.@\;'
            );
         }
      }

      parent::stop();

      // Test/CI stop paths return to their caller instead of exiting. Retire
      // this stopped server's descriptor explicitly so a retained object cannot
      // pin its namespace until PHP shutdown.
      if ($this->AutoTLS !== null && $this->Process->level === 'master') {
         $this->AutoTLS->retire();
      }
   }

   /**
    * Remove the metrics endpoint's instance directory on the master's orderly
    * stop: its workers are gone, so no snapshot outlives the server.
    */
   protected function conclude (): void
   {
      // @ The protocol buses of the stopped workers
      $this->disband();

      // ? Still root before the demotion: never work by name inside a
      //   directory the runtime user owns
      if (posix_geteuid() === 0 && $this->user !== null) {
         return;
      }

      self::$Census?->remove();
   }

   /**
    * Keep a draining worker open while evicted deferrals are still running
    * their `finally` blocks during the grace window, still bounded by
    * `drainDeadline`.
    */
   protected function linger (): bool
   {
      // :
      return Evictions::count() > 0;
   }

   /**
    * Stage Auto-TLS for reload only after the base class' preflight check has
    * proved the fresh image boots cleanly.
    */
   protected function stage (): bool
   {
      // The certifier cannot survive a code/config reload, but a proven ready
      // helper can: pcntl_exec preserves this master PID, and the relay carries
      // both its Gate and authenticated process generation to the fresh image.
      if ($this->halt(preserveGate: true, preserveHelper: true) === false) {
         $this->Logger->log(
            error: '@\\;Reload aborted: the live HTTP-01 helper generation could not be authenticated safely.@\\;'
         );

         return false;
      }

      return true;
   }

   /**
    * Reload (SIGUSR2 re-exec): retain the ready HTTP-01 helper and bound gate
    * through the base class' same-UID descriptor handoff. The fresh image
    * replaces that inherited responder only after a new helper is ready.
    */
   protected function reload (): void
   {
      // ? Mirror the base feasibility guards BEFORE tearing anything down:
      //   an aborted reload must not leave the gate closed and the helper
      //   gone with nothing for the watchdog to refork
      if ($this->Process->level !== 'master') {
         return;
      }

      parent::reload();

      // ? A pending stop cancelled the reload: never re-charter Auto-TLS
      if ($this->Process->stopping) {
         return;
      }

      // parent::reload() returns only when preflight, staging or handoff
      // failed before worker drain. Restore HTTP-01 availability on the
      // still-running image.
      if ($this->AutoTLS !== null) {
         $this->chartered = Challenges::charter(
            $this->challengeOwner,
            $this->AutoTLS->challenges
         );
         if ($this->helper > 0 && $this->ping($this->helper) === false) {
            if ($this->reap($this->helper)) {
               $this->helper = 0;
               $this->helperReady = false;
               $this->helperInherited = false;
               $this->helperStarted = '';
            }
         }
         // The next master tick re-evaluates Auto-TLS helper availability.
         $this->watched = 0;
      }
   }

   /**
    * Auto-TLS teardown: the helper/certifier children never orphan and the
    * gate descriptor never leaks. Kills are parentage-checked — a recycled
    * PID belonging to an unrelated process is never signaled — and the
    * signaled children are reaped (bounded) so no zombie survives a
    * stop/reload/reconfigure.
    */
   private function halt (bool $preserveGate = false, bool $preserveHelper = false): bool
   {
      $keepHelper = false;
      $started = null;
      if ($preserveGate && $preserveHelper && $this->helper > 1 && $this->helperReady) {
         if ($this->ping($this->helper)) {
            $started = $this->identify($this->helper);
            if (
               $started === null
               || ($this->helperStarted !== '' && $started !== $this->helperStarted)
            ) {
               return false;
            }
            $keepHelper = true;
         }
         else {
            if ($this->reap($this->helper) === false) {
               return false;
            }
         }
      }

      if ($keepHelper) {
         /** @var string $started */
         $this->helperStarted = $started;
      }
      else {
         if ($this->helper > 0) {
            if ($this->terminate($this->helper, started: $this->helperStarted) === false) {
               return false;
            }
         }
         $this->helper = 0;
         $this->helperReady = false;
         $this->helperInherited = false;
         $this->helperStarted = '';
      }
      $this->validator = 0;
      if ($this->certifier > 0) {
         if ($this->terminate($this->certifier) === false) {
            return false;
         }
         $this->certifier = 0;
      }

      if ($preserveGate === false && is_resource($this->Gate)) {
         fclose($this->Gate);
         $this->Gate = null;
      }

      // @ Release only this server's lease; sibling responders stay active.
      Challenges::release($this->challengeOwner);
      $this->chartered = null;

      return true;
   }

   /**
    * Auto-TLS boot (master, pre-fork, pre-demote): chown the certificate
    * storage tree to the target user (the demoted certifier writes it),
    * bind the HTTP-01 gate socket and fork the persistent port-80 helper.
    */
   private function prime (): void
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return;
      }

      // ! Binding privileged ports as root without a configured demotion
      //   identity would run application workers and writable Auto-TLS state
      //   as root. Refuse that production footgun explicitly.
      if (posix_getuid() === 0 && $this->user === null) {
         throw new RuntimeException(
            'Auto-TLS started as root requires the server `user` option so workers, helper and certifier are demoted after privileged binds.'
         );
      }

      // ? Validate/prepare project storage ancestors before handing off the tree
      if (Context::prepare($AutoTLS->path) === false) {
         $reason = Context::$reason;
         throw new RuntimeException(
            "Auto-TLS storage tree `{$AutoTLS->path}` could not be prepared safely: {$reason}"
         );
      }

      // @ Hand the storage tree to the demoted runtime user
      if ($this->own($AutoTLS->path) === false) {
         throw new RuntimeException(
            "Auto-TLS storage tree `{$AutoTLS->path}` could not be handed to the runtime identity safely."
         );
      }
      // ! configure() calls forge() while this process is still root, and for a
      //   configuration whose identity changed — a flipped `staging`, an edited
      //   `domains` — that mints a store the previous boot never saw. It lands
      //   root-owned INSIDE a tree an earlier boot already handed over, and
      //   walk() refuses to descend into a directory the runtime identity can
      //   rewrite (correctly: that is the check/use window it exists to close).
      //   So the new subtree is reachable only by naming it. Left behind, the
      //   demoted workers cannot read the startup credential and the readiness
      //   barrier expires reporting readiness rather than permissions.
      $store = $AutoTLS->Certificates->path;

      if (is_dir($store) && $this->own($store) === false) {
         throw new RuntimeException(
            "Auto-TLS certificate store `{$store}` could not be handed to the runtime identity safely."
         );
      }

      if (str_starts_with($AutoTLS->challenges, $AutoTLS->path) === false) {
         if (Context::prepare($AutoTLS->challenges) === false) {
            $reason = Context::$reason;
            throw new RuntimeException(
               "Auto-TLS challenge directory `{$AutoTLS->challenges}` could not be prepared safely: {$reason}"
            );
         }
         if (is_dir($AutoTLS->challenges) === false) {
            if (mkdir($AutoTLS->challenges, 0700, true) === false && is_dir($AutoTLS->challenges) === false) {
               throw new RuntimeException(
                  "Auto-TLS challenge directory `{$AutoTLS->challenges}` could not be created."
               );
            }
         }
         if ($this->own($AutoTLS->challenges) === false) {
            throw new RuntimeException(
               "Auto-TLS challenge tree `{$AutoTLS->challenges}` could not be handed to the runtime identity safely."
            );
         }
      }

      $this->relocate();
      if ($this->bind() === false) {
         throw new RuntimeException('Auto-TLS helper ownership could not be established safely.');
      }
      if (
         is_resource($this->Gate)
         && $this->helper === 0
         && $this->guard() === false
      ) {
         throw new RuntimeException('Auto-TLS helper ownership could not be established safely.');
      }
   }

   /** The host of the validation gate: the one, or the wildcard, that covers every Auto-TLS listener. */
   private function place (): string
   {
      $endpoints = $this->resolve();
      $targets = $this->autoTLSListeners !== [] ? $this->autoTLSListeners : [0];
      $gateHost = $endpoints[$targets[0]]['host'] ?? ($this->host ?? '0.0.0.0');
      $hasV6 = false;
      $hasV4Wildcard = false;
      $hasV6Wildcard = false;
      foreach ($targets as $listenerIndex) {
         $candidate = TCP_Server_CLI\Configs::normalize($endpoints[$listenerIndex]['host'] ?? $gateHost);
         if ($candidate === '::') {
            $hasV6Wildcard = true;
            break;
         }
         if ($candidate === '0.0.0.0') {
            $hasV4Wildcard = true;
         }
         else if (str_contains($candidate, ':')) {
            $hasV6 = true;
         }
      }
      if ($hasV6Wildcard || ($hasV4Wildcard && $hasV6)) {
         $gateHost = '::';
      }
      else if ($hasV4Wildcard) {
         $gateHost = '0.0.0.0';
      }

      // :
      return $gateHost;
   }

   /**
    * Open the validation gate — exclusive: no `so_reuseport`.
    *
    * @return resource|false
    */
   private function mount (string $host, int $port, null|int &$code, null|string &$message)
   {
      return @stream_socket_server(
         'tcp://' . self::format($host, $port),
         $code,
         $message,
         STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         stream_context_create($host === '::' ? ['socket' => ['ipv6_v6only' => false]] : [])
      );
   }

   /**
    * Release a gate handed over by a reload when the Auto-TLS listeners are on
    * another host now, so that `bind()` opens it where they are: a CA asks the
    * new address. One this process cannot open there stays, and that is said.
    */
   private function relocate (): void
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null || is_resource($this->Gate) === false) {
         return;
      }
      // ? Not bound: there is no other host to leave
      $kept = stream_socket_get_name($this->Gate, false);
      if (is_string($kept) === false) {
         return;
      }
      $host = $this->place();
      // ? There already — or a name, which no address contradicts
      if ($this->validate($this->Gate, $AutoTLS->port, $host)) {
         return;
      }

      // ! The kernel checks the right to the port and the host before whether the
      //   address is free: only then is it this gate that takes it
      $code = 0;
      $message = '';
      $Probe = $this->mount($host, $AutoTLS->port, $code, $message);
      if ($Probe !== false) {
         fclose($Probe);
      }
      // ? PHP gives the message of a refused bind, never its number
      else if ($message !== posix_strerror(SOCKET_EADDRINUSE)) {
         $wanted = self::format($host, $AutoTLS->port);
         $this->Logger->log(
            critical: "@\\;Auto-TLS: the HTTP-01 responder stays on {$kept}, not on {$wanted}: {$message}. Until a restart, a certificate is issued or renewed only if the CA reaches it there.@\\;"
         );

         return;
      }

      if ($this->helper > 0 && $this->terminate($this->helper, started: $this->helperStarted) === false) {
         $this->Logger->log(
            critical: "@\\;Auto-TLS: the HTTP-01 responder stays on {$kept}: its helper (PID {$this->helper}) could not be proved retired. Until a restart, a certificate is issued or renewed only if the CA reaches it there.@\\;"
         );

         return;
      }
      $this->helper = 0;
      $this->helperReady = false;
      $this->helperInherited = false;
      $this->helperStarted = '';
      fclose($this->Gate);
      $this->Gate = null;
   }

   /**
    * Bind the validation gate, or consume a proven same-spool helper lease.
    */
   private function bind (): bool
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null || is_resource($this->Gate)) {
         return true;
      }

      // @ Bind the gate WITHOUT so_reuseport — deliberately exclusive: with
      //   it the kernel would balance real user traffic between this
      //   token-only socket and any later-started :80 server, black-holing
      //   half its connections; an exclusive bind fails loudly instead.
      //
      // ! Attempted BEFORE any delegated lease (audit M7). A lease lives in
      //   runtime-writable state JSON, so a compromised runtime UID can forge
      //   every field it is checked against and keep an arbitrary parent/child
      //   pair alive to satisfy the liveness probes — a victim that trusted it
      //   skipped binding while no responder existed at all, silently failing
      //   issuance. The kernel is the authority the attacker cannot forge: if
      //   this exclusive bind SUCCEEDS, nothing held the port and every lease
      //   claiming readiness for it was false.
      $error_code = 0;
      $error_message = '';
      $Gate = $this->mount($this->place(), $AutoTLS->port, $error_code, $error_message);

      if ($Gate !== false) {
         $this->Gate = $Gate;
         $this->validator = 0;

         // @ The final daemon master already exists (TCP detach happens before
         //   booting()), so every mode can fork an owned helper here.
         return $this->guard();
      }

      // ?: The port is genuinely held by someone. Only now may a same-spool
      //    lease explain WHO holds it — the claim is corroborated by the
      //    kernel refusing this bind, never accepted on its own word.
      if ($this->delegate($AutoTLS)) {
         return true;
      }

      $this->helperReady = false;
      $this->Logger->log(
         error: "@\\;Auto-TLS: could not prove or bind an HTTP-01 responder on port {$AutoTLS->port} ({$error_message}); renewal is paused until a same-spool helper or the port becomes available.@\\;"
      );

      return true;
   }

   /**
    * Consume another Bootgly master's readiness lease only when its live
    * helper serves this exact validation port and challenge directory.
    */
   private function delegate (AutoTLS $AutoTLS): bool
   {
      $previous = $this->validator;
      $this->validator = 0;
      $this->helperReady = false;

      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $projectsPrefix = "{$storage}/projects/";
      $legacyPrefix = "{$storage}/pids/";
      $activeProject = Context::$project;
      $projectRoot = $activeProject !== '' ? Context::locate() : '';
      $isolatedSpool = $projectRoot !== ''
         && str_starts_with($AutoTLS->challenges, $projectRoot);
      $EUID = posix_geteuid();
      $allowedUIDs = [0, $EUID];
      if ($this->user !== null) {
         $userInfo = posix_getpwnam($this->user);
         if (is_array($userInfo)) {
            $allowedUIDs[] = (int) $userInfo['uid'];
         }
      }

      foreach (States::list() as $state) {
         if (
            is_link($state)
            || $state === $this->Process->State->pidFile
            || str_ends_with($state, '.json') === false
         ) {
            continue;
         }

         // ? Resolve candidate project scope and state basename
         $candidateProject = null;
         $basename = '';
         if (str_starts_with($state, $projectsPrefix)) {
            $relative = substr($state, strlen($projectsPrefix));
            $parts = explode('/', $relative);
            if (count($parts) === 3 && $parts[1] === 'pids' && str_ends_with($parts[2], '.json')) {
               $candidateProject = $parts[0];
               $basename = substr($parts[2], 0, -5);
            }
         }
         elseif (str_starts_with($state, $legacyPrefix)) {
            $relative = substr($state, strlen($legacyPrefix));
            if (str_contains($relative, '/') === false && str_ends_with($relative, '.json')) {
               $candidateProject = '';
               $basename = substr($relative, 0, -5);
            }
         }
         if ($candidateProject === null || $basename === '') {
            continue;
         }

         // ? Per-project isolated challenge spool: never delegate across projects
         if ($isolatedSpool) {
            if ($candidateProject !== '') {
               if ($candidateProject !== $activeProject) {
                  continue;
               }
            }
            elseif ($basename !== $activeProject && str_starts_with($basename, "{$activeProject}.") === false) {
               continue;
            }
         }

         // ? Verify the sibling .lock file is regular/0600 and owned by root,
         //   this process or the configured runtime user
         $lockFile = substr($state, 0, -5) . '.lock';
         if (is_link($lockFile)) {
            continue;
         }
         $lockBefore = @lstat($lockFile);
         if (
            is_array($lockBefore) === false
            || ((int) $lockBefore['mode'] & 0170000) !== 0100000
            || ((int) $lockBefore['mode'] & 0777) !== 0600
            || in_array((int) $lockBefore['uid'], $allowedUIDs, true) === false
         ) {
            continue;
         }

         // ? Confirm the lock is actively held (contended) without following links
         $Lock = @fopen($lockFile, 'rb');
         if ($Lock !== false) {
            try {
               $lockOpened = @fstat($Lock);
               clearstatcache(true, $lockFile);
               $lockAfter = @lstat($lockFile);
               if (
                  is_array($lockOpened) === false
                  || is_array($lockAfter) === false
                  || $lockOpened['dev'] !== $lockBefore['dev']
                  || $lockOpened['ino'] !== $lockBefore['ino']
                  || $lockAfter['dev'] !== $lockBefore['dev']
                  || $lockAfter['ino'] !== $lockBefore['ino']
               ) {
                  continue;
               }
               if (@flock($Lock, LOCK_EX | LOCK_NB)) {
                  @flock($Lock, LOCK_UN);
                  continue;
               }
            }
            finally {
               fclose($Lock);
            }
         }
         elseif ((int) $lockBefore['uid'] === $EUID) {
            continue;
         }

         $decoded = $this->decode($state);
         if (
            $isolatedSpool
            && $candidateProject === ''
            && (
               is_string($decoded['project'] ?? null) === false
               || $decoded['project'] === ''
               || Projects::encode($decoded['project']) !== $activeProject
            )
         ) {
            continue;
         }
         $master = is_array($decoded) ? ($decoded['master'] ?? null) : null;
         $lease = is_array($decoded) ? ($decoded['AutoTLS'] ?? null) : null;
         $helper = is_array($lease) ? ($lease['helper'] ?? null) : null;
         if (
            is_int($master) === false || $master < 2
            || is_array($lease) === false
            || ($lease['validation'] ?? null) !== $AutoTLS->port
            || ($lease['challenges'] ?? null) !== $AutoTLS->challenges
            || ($lease['ready'] ?? null) !== true
            || is_int($helper) === false || $helper < 2
            || posix_kill($master, 0) === false
            || posix_kill($helper, 0) === false
         ) {
            continue;
         }

         // ? Canonical kernel-backed authentication proving $master holds this lock
         try {
            $CandidateState = new State($basename, null, project: $candidateProject);
         }
         catch (Throwable) {
            continue;
         }
         if (
            $CandidateState->pidFile !== $state
            || $CandidateState->pidLockFile !== $lockFile
            || $CandidateState->authenticate($master) === false
         ) {
            continue;
         }

         // ? Verify $helper is a live, non-zombie direct child of $master with
         //   trusted UID and the ACME helper process title
         $status = @file_get_contents("/proc/{$helper}/status");
         if (
            is_string($status) === false
            || preg_match('/^State:\s+Z/m', $status) === 1
            || preg_match('/^PPid:\s+(\d+)\s*$/m', $status, $matches) !== 1
            || (int) $matches[1] !== $master
            || preg_match('/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/m', $status, $helperUIDs) !== 1
            || (int) $helperUIDs[1] !== (int) $helperUIDs[2]
            || (int) $helperUIDs[2] !== (int) $helperUIDs[3]
            || (int) $helperUIDs[3] !== (int) $helperUIDs[4]
            || in_array((int) $helperUIDs[1], $allowedUIDs, true) === false
         ) {
            continue;
         }

         $cmdline = @file_get_contents("/proc/{$helper}/cmdline");
         if (
            is_string($cmdline) === false
            || str_contains($cmdline, ': ACME helper') === false
         ) {
            continue;
         }

         $this->validator = $master;
         $this->helperReady = true;
         if ($previous !== $master) {
            $this->Logger->log(
               info: "@\\;Auto-TLS: sharing the ready HTTP-01 helper owned by master {$master}; validation port {$AutoTLS->port} and spool `{$AutoTLS->challenges}` match exactly.@\\;"
            );
         }

         return true;
      }

      return false;
   }

   /** @return null|array<string,mixed> Read one locked process-state object. */
   private function decode (string $file): null|array
   {
      if (is_link($file) || is_file($file) === false) {
         return null;
      }
      $before = @lstat($file);
      $Handle = @fopen($file, 'rb');
      if ($Handle === false || flock($Handle, LOCK_SH) === false) {
         is_resource($Handle) && fclose($Handle);
         return null;
      }

      try {
         $opened = fstat($Handle);
         $after = @lstat($file);
         if (
            is_array($before) === false || is_array($opened) === false || is_array($after) === false
            || $before['dev'] !== $opened['dev']
            || $before['ino'] !== $opened['ino']
            || $after['dev'] !== $opened['dev']
            || $after['ino'] !== $opened['ino']
         ) {
            return null;
         }
         $JSON = stream_get_contents($Handle, 65537);
      }
      finally {
         flock($Handle, LOCK_UN);
         fclose($Handle);
      }
      if (is_string($JSON) === false || strlen($JSON) > 65536) {
         return null;
      }
      $decoded = json_decode($JSON, true);
      if (is_array($decoded) === false) {
         return null;
      }
      foreach ($decoded as $key => $_) {
         if (is_string($key) === false) {
            return null;
         }
      }
      /** @var array<string,mixed> $decoded */

      return $decoded;
   }

   /**
    * Verify without creating any directory that `$target` crosses no existing
    * symlink and that its nearest existing ancestor is a writable, searchable
    * directory. When launching as root with a runtime `user`/`group`, performs
    * the check in a short-lived demoted child matching `TCP_Server_CLI::vet()`.
    */
   private function inspect (string $target, null|string $user, null|string $group): null|string
   {
      $Probe = static function (string $path): null|string {
         $walk = '';
         foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
               continue;
            }
            $walk .= "/{$segment}";
            clearstatcache(true, $walk);
            $st = @lstat($walk);
            if ($st === false) {
               break;
            }
            if (((int) $st['mode'] & 0170000) === 0120000) {
               return "path crosses a symlink at '{$walk}'.";
            }
         }

         $cursor = $path;
         while ($cursor !== '') {
            clearstatcache(true, $cursor);
            $st = @lstat($cursor);
            if (is_array($st)) {
               if (((int) $st['mode'] & 0170000) === 0120000) {
                  return "path '{$cursor}' is a symbolic link.";
               }
               if (((int) $st['mode'] & 0170000) !== 0040000 || is_dir($cursor) === false) {
                  return "path '{$cursor}' is not a directory.";
               }
               if (is_writable($cursor) === false || is_executable($cursor) === false) {
                  return "ancestor directory '{$cursor}' is not writable.";
               }

               return null;
            }
            if ($cursor === '/') {
               break;
            }
            $parent = dirname($cursor);
            if ($parent === $cursor) {
               break;
            }
            $cursor = $parent;
         }

         return "could not resolve an existing writable ancestor for '{$path}'.";
      };

      if (posix_getuid() === 0 && $user !== null) {
         $userInfo = posix_getpwnam($user);
         if ($userInfo === false) {
            return "runtime user '{$user}' not found.";
         }
         $UID = $userInfo['uid'];
         $GID = $userInfo['gid'];
         if ($group !== null) {
            $groupInfo = posix_getgrnam($group);
            if ($groupInfo === false) {
               return "runtime group '{$group}' not found.";
            }
            $GID = $groupInfo['gid'];
         }

         $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            return "could not create channel to verify Auto-TLS path as runtime user '{$user}'.";
         }
         $PID = @pcntl_fork();
         if ($PID < 0) {
            fclose($Pair[0]);
            fclose($Pair[1]);

            return "could not fork process to verify Auto-TLS path as runtime user '{$user}'.";
         }
         if ($PID === 0) {
            fclose($Pair[0]);
            $result = 'OK';
            if (
               @posix_setgid($GID) === false
               || @posix_initgroups($user, $GID) === false
               || @posix_setuid($UID) === false
            ) {
               $result = "ERR:could not drop privileges to verify Auto-TLS path as runtime user '{$user}'.";
            }
            else {
               $error = $Probe($target);
               if ($error !== null) {
                  $result = "ERR:{$error} (as runtime user '{$user}')";
               }
            }
            @fwrite($Pair[1], $result);
            @fflush($Pair[1]);
            fclose($Pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
         }

         fclose($Pair[1]);
         stream_set_timeout($Pair[0], 5);
         $payload = (string) @stream_get_contents($Pair[0], 4096);
         fclose($Pair[0]);
         $hasErrno = function_exists('pcntl_get_last_error') && defined('PCNTL_EINTR');
         do {
            $reaped = pcntl_waitpid($PID, $status);
         } while ($reaped === -1 && $hasErrno && pcntl_get_last_error() === PCNTL_EINTR);

         if ($payload !== 'OK') {
            if (str_starts_with($payload, 'ERR:')) {
               return substr($payload, 4);
            }

            return "Auto-TLS storage path verification failed as runtime user '{$user}'.";
         }

         return null;
      }

      return $Probe($target);
   }

   /**
    * Fork the port-80 helper child on the already-bound gate. Never joins
    * `Process->Children` — `recover()` must not refork it as a TLS worker.
    */
   private function guard (bool $replace = false): bool
   {
      if (is_resource($this->Gate) === false) {
         return true;
      }

      $replacing = $replace
         && $this->helperInherited
         && $this->helper > 1;
      $previous = $replacing ? $this->helper : 0;
      $previousStarted = $replacing ? $this->helperStarted : '';

      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         $this->Logger->log(error: '@\\;Auto-TLS: could not create the helper readiness channel.@\\;');
         return true;
      }

      $master = posix_getpid();
      $PID = pcntl_fork();

      if ($PID < 0) {
         fclose($Pair[0]);
         fclose($Pair[1]);
         $this->Logger->log(error: '@\\;Auto-TLS: failed to fork the HTTP-01 helper.@\\;');
         return true;
      }

      // ?: Master
      if ($PID > 0) {
         if ($replacing === false) {
            $this->helper = $PID;
            $this->helperReady = false;
            $this->helperStarted = '';
         }
         fclose($Pair[1]);

         stream_set_blocking($Pair[0], false);
         $ready = '';
         $deadline = microtime(true) + self::$helperAckTimeout;
         while (strlen($ready) < 5 && microtime(true) < $deadline) {
            $remaining = max(0.0, $deadline - microtime(true));
            $seconds = (int) $remaining;
            $microseconds = (int) (($remaining - $seconds) * 1_000_000);
            $read = [$Pair[0]];
            $write = [];
            $selected = Selector::poll($read, $write, $seconds, $microseconds);
            if ($selected !== 1) {
               break;
            }
            $chunk = fread($Pair[0], 5 - strlen($ready));
            if ($chunk === false || ($chunk === '' && feof($Pair[0]))) {
               break;
            }
            $ready .= $chunk;
         }
         fclose($Pair[0]);
         $started = $this->identify($PID);
         if (
            $ready === 'ready'
            && $started !== null
            && $this->verify($PID, $started)
         ) {
            // The candidate accepts fresh validations before the inherited
            // helper stops accepting. SIGQUIT then drains sockets the old
            // image had already accepted, avoiding a cutover reset.
            //
            // ! Accepted cost: this BLOCKS the caller until retirement is
            //   proved — and one caller is supervise(), which runs from the
            //   master tick. The old helper bounds its own drain (its clients
            //   carry 5 s deadlines and it exits once the set empties), so the
            //   stall is typically short and the 9 s ceiling is headroom, but
            //   during it the master dispatches no signals and respawns no
            //   worker. That is deliberate. The two ways to remove it are both
            //   worse: retiring asynchronously would give up the definitive
            //   ownership proof this whole handoff is built on, and dispatching
            //   signals inside the wait would let a second reload re-enter
            //   while a helper retirement is half-done.
            if (
               $replacing
               && $this->terminate(
                  $previous,
                  graceful: true,
                  started: $previousStarted
               ) === false
            ) {
               $this->terminate($PID, started: $started);
               $this->Logger->log(
                  critical: '@\\;Auto-TLS: inherited HTTP-01 helper retirement could not be proved; stopping instead of losing process ownership.@\\;'
               );
               return false;
            }

            $this->helper = $PID;
            $this->helperReady = true;
            $this->helperInherited = false;
            $this->helperStarted = $started;
            return true;
         }

         if ($this->terminate($PID, started: $started ?? '') === false) {
            $this->Logger->log(
               critical: '@\\;Auto-TLS: failed helper candidate could not be stopped without losing process ownership.@\\;'
            );
            return false;
         }
         $status = 0;
         $previousIdentity = $replacing ? $this->identify($previous) : null;
         $previousState = $replacing
            ? $this->await($previous, $status, 10_000_000)
            : -1;
         if (
            $replacing
            && $previousState === 0
            && ($previousIdentity === null || $previousIdentity === $previousStarted)
         ) {
            // Candidate failure is fail-safe: retain the proven responder and
            // let the watchdog retry replacement with the next fresh child.
            $this->helper = $previous;
            $this->helperReady = true;
            $this->helperInherited = true;
            $this->helperStarted = $previousStarted;
         }
         else {
            if (
               $replacing
               && (
                  ($previousState === 0 && $previousIdentity !== $previousStarted)
                  || ($previousState === -1 && posix_kill($previous, 0))
               )
            ) {
               $this->Logger->log(
                  critical: '@\\;Auto-TLS: inherited HTTP-01 helper identity changed unexpectedly.@\\;'
               );
               return false;
            }
            $this->helper = 0;
            $this->helperReady = false;
            $this->helperInherited = false;
            $this->helperStarted = '';
         }
         $this->Logger->log(error: '@\\;Auto-TLS: HTTP-01 helper did not acknowledge readiness.@\\;');
         return true;
      }

      // # Helper child
      // ! It stands on the application's frames: what it throws must end here,
      //   not in the `catch`, the `finally` or the code around `start()`
      try {
         // ! An auxiliary child's exit is a handoff — the project keeps serving
         if (defined('BOOTGLY_PROJECT')) {
            $Project = BOOTGLY_PROJECT;
            $Project->detached = true;
         }
         $this->forget();
         fclose($Pair[0]);
         $this->attend($Pair[1], $master);
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'autotls.helper']);
         $this->perish();
      }
   }

   /**
    * Helper child body: a minimal blocking HTTP/1.0 responder on the gate —
    * ACME tokens answered from the shared dir, everything else redirected
    * to HTTPS (308). Runs demoted; SIGQUIT stops new accepts and drains the
    * bounded set of validation sockets already owned by this helper.
    *
    * @param resource $Ready
    */
   private function attend ($Ready, int $master): never
   {
      cli_set_process_title("{$this->process}: ACME helper");
      $this->unlock(release: false);
      $this->Process->State->detach();

      // The helper reads only the challenge spool. Closing its inherited swap
      // lease copy avoids extending a retired server namespace after re-exec.
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS !== null) {
         $AutoTLS->Swaps->release();
      }

      // The helper must not keep the daemon launcher's master-only readiness
      // descriptor alive if the master fails during the rest of startup.
      if (is_resource($this->daemonReady)) {
         fclose($this->daemonReady);
         $this->daemonReady = null;
      }

      // ! The master's signal handlers must not run here
      foreach ([
         SIGALRM, SIGUSR1, SIGURG, SIGHUP, SIGINT, SIGQUIT, SIGTERM,
         SIGTSTP, SIGCONT, SIGUSR2, SIGCHLD, SIGIOT, SIGIO
      ] as $signal) {
         pcntl_signal($signal, SIG_DFL);
      }
      pcntl_sigprocmask(SIG_SETMASK, []);
      $draining = false;
      pcntl_signal(SIGQUIT, static function () use (&$draining): void {
         $draining = true;
      });

      // The helper owns only the HTTP-01 gate. On a re-exec boot it also
      // inherits the transferred HTTPS listener pool; retaining those copies
      // would keep the service port bound after its master/workers stop.
      foreach ($this->Listeners as $Listener) {
         fclose($Listener);
      }
      $this->Listeners = [];

      $this->demote();

      /** @var resource $Gate */
      $Gate = $this->Gate;
      stream_set_blocking($Gate, false);
      $offset = 0;
      while ($offset < 5) {
         $written = @fwrite($Ready, substr('ready', $offset));
         // ? A master that stopped waiting closed the pair, and reports this
         //   helper itself
         if ($written === false || $written === 0) {
            $this->perish();
         }
         $offset += $written;
      }
      fclose($Ready);

      /** @var array<int,array{socket:resource,head:string,response:string,offset:int,deadline:float}> $clients */
      $clients = [];
      $accepting = true;
      while (true) {
         pcntl_signal_dispatch();

         // ? Orphaned (master killed without stop()) — leave with it
         if (posix_getppid() !== $master) {
            exit(0);
         }

         if ($draining && $accepting) {
            fclose($Gate);
            $accepting = false;
         }
         if ($draining && $clients === []) {
            exit(0);
         }

         $read = $accepting ? [$Gate] : [];
         $write = [];
         foreach ($clients as $client) {
            if ($client['response'] === '') {
               $read[] = $client['socket'];
            }
            else {
               $write[] = $client['socket'];
            }
         }
         Selector::poll($read, $write, 1, 0);

         // @ Accept every queued connection without blocking. A fixed cap
         //   bounds descriptors/memory under a validation-port flood.
         foreach ($read as $index => $Readable) {
            if ($accepting === false || $Readable !== $Gate) {
               continue;
            }
            unset($read[$index]);
            while (($Socket = @stream_socket_accept($Gate, 0)) !== false) {
               stream_set_blocking($Socket, false);
               if (count($clients) >= 128) {
                  fclose($Socket);
                  continue;
               }
               $clients[(int) $Socket] = [
                  'socket' => $Socket,
                  'head' => '',
                  'response' => '',
                  'offset' => 0,
                  'deadline' => microtime(true) + 5.0
               ];
            }
         }

         // @ Incremental bounded reads — slow clients coexist; none owns the
         //   helper loop while waiting for its next byte.
         foreach ($read as $Readable) {
            $ID = (int) $Readable;
            if (isset($clients[$ID]) === false) {
               continue;
            }
            $chunk = @fread($Readable, 2048);
            if ($chunk !== false && $chunk !== '') {
               $clients[$ID]['head'] .= $chunk;
            }
            $head = $clients[$ID]['head'];
            if (
               strpos($head, "\r\n\r\n") !== false
               || strlen($head) >= 8192
               || feof($Readable)
            ) {
               $clients[$ID]['response'] = $this->answer($head);
               $clients[$ID]['deadline'] = microtime(true) + 2.0;
            }
         }

         // @ Nonblocking writes with a separate short deadline.
         foreach ($write as $Writable) {
            $ID = (int) $Writable;
            $client = $clients[$ID] ?? null;
            if ($client === null) {
               continue;
            }
            $remaining = substr($client['response'], $client['offset']);
            $written = @fwrite($Writable, $remaining);
            if ($written !== false && $written > 0) {
               $clients[$ID]['offset'] += $written;
            }
            if ($clients[$ID]['offset'] >= strlen($client['response'])) {
               fclose($Writable);
               unset($clients[$ID]);
            }
         }

         $now = microtime(true);
         foreach ($clients as $ID => $client) {
            if ($now >= $client['deadline']) {
               fclose($client['socket']);
               unset($clients[$ID]);
            }
         }
      }
   }

   /**
    * Write one helper response: 200 with the key authorization for a known
    * ACME token, 404 for an unknown one, 308 to HTTPS for everything else.
    *
    */
   private function answer (string $head): string
   {
      // ? Request line — the version is anchored so a malformed line cannot
      //   reach the target handling below (audit 2026-07-27 L2).
      if (preg_match('/^(GET|HEAD) (\S+) HTTP\/1\.[01]/', $head, $matches) !== 1) {
         return "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
      }
      $method = $matches[1];
      $URI = $matches[2];

      // ? Origin-form only (RFC 9112 §3.2.1). The target is appended verbatim
      //   to a trusted authority in the 308 below, so anything able to
      //   re-point that URL must be refused here: a target not starting with
      //   `/` reads as userinfo/authority (`:pw@evil.test/path` yields
      //   `https://victim.test:pw@evil.test/path`), and a `//` prefix makes the
      //   Location protocol-relative. Control bytes are excluded too — `\S+`
      //   rejects whitespace but not NUL, ESC or the rest of C0/DEL.
      if (
         $URI[0] !== '/'
         || ($URI[1] ?? '') === '/'
         || preg_match('/[\x00-\x1F\x7F]/', $URI) === 1
      ) {
         return "HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
      }

      // ?: ACME HTTP-01 token
      if (strncmp($URI, '/.well-known/acme-challenge/', 28) === 0) {
         $token = substr($URI, 28);
         $mark = strpos($token, '?');
         if ($mark !== false) {
            $token = substr($token, 0, $mark);
         }

         $authorization = Challenges::load($token);
         if ($authorization === null) {
            return "HTTP/1.1 404 Not Found\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
         }

         $length = strlen($authorization);
         $body = $method === 'HEAD' ? '' : $authorization;
         return "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nCache-Control: no-store\r\nConnection: close\r\nContent-Length: {$length}\r\n\r\n{$body}";
      }

      // : Everything else → HTTPS (the Caddy model)
      //   (the helper only exists under Auto-TLS — see guard()/prime())
      $domains = $this->AutoTLS->domains ?? [];
      $host = $domains[0] ?? $this->domain ?? 'localhost';
      if (preg_match('/^Host:[ \t]*([^\r\n]+)/mi', $head, $matches) === 1) {
         $candidate = strtolower(trim($matches[1]));
         // Hostnames may carry one :port suffix; bracketed/raw IPv6 is never
         // split at its first colon and is not reflected unless configured.
         if (str_starts_with($candidate, '[')) {
            $end = strpos($candidate, ']');
            $candidate = $end !== false ? substr($candidate, 1, $end - 1) : '';
         }
         else if (substr_count($candidate, ':') === 1) {
            $candidate = explode(':', $candidate, 2)[0];
         }

         // ? Only a configured SAN is reflected — an arbitrary Host would
         //   make this an open redirect
         if (in_array($candidate, $domains, true)) {
            $host = $candidate;
         }
      }
      $targetPort = $this->AutoTLS?->publicPort;
      if ($targetPort === null) {
         $targetPort = $this->port;
         if ($this->autoTLSListeners !== []) {
            $endpoints = $this->resolve();
            $targetPort = $endpoints[$this->autoTLSListeners[0]]['port'] ?? $this->port;
         }
      }
      $port = $targetPort !== null && $targetPort !== 443 ? ":{$targetPort}" : '';

      $authority = str_contains($host, ':') ? "[{$host}]" : $host;

      return "HTTP/1.1 308 Permanent Redirect\r\nLocation: https://{$authority}{$port}{$URI}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
   }

   /**
    * Auto-TLS master pump: helper watchdog + manifest watch (15s) and the
    * renewal-need check (60s while no valid certificate — first boot,
    * backoff-guarded — else every 12h) that forks the certifier child.
    */
   private function supervise (): void
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return;
      }

      $now = time();

      // # Reap a finished certifier and advance master in-memory backoff on
      //   failure so a full/unwritable store (where `AutoTLS::record()` cannot
      //   persist `order.json`) cannot spend a certificate every 60 s (TLS-20).
      if ($this->certifier > 0) {
         $status = 0;
         $reaped = pcntl_waitpid($this->certifier, $status, WNOHANG);
         if ($reaped === $this->certifier) {
            $this->certifier = 0;
            if (pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) {
               $this->certifierFailures = 0;
               $this->certifierRetry = 0;
               $this->backoffUnpersisted = false;
               $this->certifierSignal = 0;
               $this->announced = 0;
               $Snapshot = $AutoTLS->snapshot(allowBootstrap: false);
               $schedule = $Snapshot !== null ? $AutoTLS->schedule($Snapshot) : null;
               if ($Snapshot !== null && $schedule !== null && $now < $schedule['due']) {
                  if ($schedule['clamped'] && $this->thresholdWarned !== $Snapshot->generation) {
                     $this->thresholdWarned = $Snapshot->generation;
                     $lifetimeDays = round($schedule['lifetime'] / 86400, 1);
                     $windowHours = round($schedule['window'] / 3600, 1);
                     $this->Logger->log(
                        warning: "@\\;Auto-TLS: configured threshold ({$AutoTLS->threshold}d) is >= certificate lifetime ({$lifetimeDays}d); clamping renewal window to {$windowHours}h (1/3 of lifetime).@\\;"
                     );
                  }
                  $this->checked = min($now + 43200, $schedule['due']);
               }
            }
            else {
               $backoff = $AutoTLS->backoff;
               if ($backoff['retry'] > $now) {
                  $this->certifierFailures = 0;
                  $this->certifierRetry = 0;
                  $this->backoffUnpersisted = false;
                  $this->certifierSignal = 0;
               }
               else {
                  $this->certifierFailures++;
                  $delays = [60, 300, 900, 3600, 21600];
                  $delay = $delays[$this->certifierFailures - 1] ?? 21600;
                  $this->certifierRetry = $now + $delay;
                  $this->backoffUnpersisted = true;
                  $signal = pcntl_wifsignaled($status)
                     ? (int) pcntl_wtermsig($status)
                     : 0;
                  // ? `SIGUSR1` is the certifier's own `perish(SIGUSR1)` sentinel
                  //   after logging a caught issuance failure (never an external
                  //   kill such as OOM `SIGKILL` or `SIGTERM`).
                  $this->certifierSignal = $signal === SIGUSR1 ? 0 : $signal;
                  $schedule = $AutoTLS->schedule();
                  if ($schedule === null || $now >= $schedule['due']) {
                     $this->announced = $this->certifierRetry;
                     $until = gmdate('Y-m-d H:i:s', $this->certifierRetry);
                     $cause = $this->certifierSignal > 0
                        ? "the certifier was killed by signal {$this->certifierSignal}"
                        : 'backoff could not be persisted to disk';
                     $this->Logger->log(
                        warning: "@\\;Auto-TLS: issuance waiting until {$until} UTC ({$this->certifierFailures} failed attempt(s); {$cause}).@\\;"
                     );
                  }
               }
            }
         }
         else if ($reaped === -1 && $this->ping($this->certifier) === false) {
            $this->certifier = 0;
         }
      }

      // # Swap convergence is checked every master tick (0.5s in daemon /
      //   foreground), independently from the slower manifest/helper watch.
      $this->reconcile();

      // # Helper watchdog + manifest watch (every 15s)
      if ($now - $this->watched >= 15) {
         $this->watched = $now;

         // @ (Re)fork the helper — covers a dead helper, a failed first
         //   fork and the deferred Daemon-mode start (the gate fd is still
         //   open in the master, so the fresh child inherits it)
         $replacementAttempted = false;
         if ($this->helperInherited && is_resource($this->Gate)) {
            $replacementAttempted = true;
            if ($this->guard(replace: true) === false) {
               $this->Logger->log(
                  critical: '@\\;Auto-TLS: inherited helper ownership became ambiguous; stopping safely.@\\;'
               );
               $this->stop();
               return;
            }
         }
         else if ($this->validator > 0) {
            if ($this->delegate($AutoTLS) === false && $this->bind() === false) {
               $this->stop();
               return;
            }
         }
         else if ($this->helper > 0 && $this->ping($this->helper) === false) {
            if ($this->reap($this->helper)) {
               $this->helper = 0;
               $this->helperReady = false;
               $this->helperInherited = false;
               $this->helperStarted = '';
            }
         }
         if (
            $replacementAttempted === false
            && $this->helper === 0
            && is_resource($this->Gate)
         ) {
            if ($this->guard() === false) {
               $this->stop();
               return;
            }
         }
         else if (is_resource($this->Gate) === false && $this->validator === 0) {
            if ($this->bind() === false) {
               $this->stop();
               return;
            }
         }

         // Refresh the exported local helper PID/readiness after watchdog
         // recovery. The initial state is saved later by start().
         if ($this->Process->State->check()) {
            $this->publish();
         }

         // @ Manifest watch — generation identity, not a reusable pathname,
         //   covers cross-instance issuance and lost wake-up signals.
         $Snapshot = $AutoTLS->snapshot();
         if (
            $Snapshot !== null
            && $Snapshot->generation !== $this->appliedGeneration
            && $Snapshot->generation !== $this->PendingSnapshot?->generation
         ) {
            $this->exchange();
         }
      }

      // # Renewal-need check — the next check is scheduled from the state
      //   we just observed: hourly-scale only while a valid certificate is
      //   far from its threshold; 60s while bootstrapped or due (the
      //   backoff file gates the actual attempts)
      if ($now < $this->checked) {
         return;
      }

      // ? A certifier is still active (or exited mid-tick and awaits reaping
      //   with backoff accounting at the top of the next supervise() turn)
      if ($this->certifier > 0) {
         return;
      }

      $Snapshot = $AutoTLS->snapshot(allowBootstrap: false);
      $schedule = $Snapshot !== null ? $AutoTLS->schedule($Snapshot) : null;
      if (
         $Snapshot !== null
         && $schedule !== null
         && $schedule['clamped']
         && $this->thresholdWarned !== $Snapshot->generation
      ) {
         $this->thresholdWarned = $Snapshot->generation;
         $lifetimeDays = round($schedule['lifetime'] / 86400, 1);
         $windowHours = round($schedule['window'] / 3600, 1);
         $this->Logger->log(
            warning: "@\\;Auto-TLS: configured threshold ({$AutoTLS->threshold}d) is >= certificate lifetime ({$lifetimeDays}d); clamping renewal window to {$windowHours}h (1/3 of lifetime).@\\;"
         );
      }

      if ($schedule !== null && $now < $schedule['due']) {
         $this->certifierFailures = 0;
         $this->certifierRetry = 0;
         $this->backoffUnpersisted = false;
         $this->certifierSignal = 0;
         $this->announced = 0;
         $this->checked = min($now + 43200, $schedule['due']);

         return;
      }

      // ? Persisted backoff (`order.json`) — announce the deadline and last
      //   error once per boot/failure without forking a redundant certifier.
      $backoff = $AutoTLS->backoff;
      if ($backoff['retry'] > $now) {
         $this->backoffUnpersisted = false;
         $this->certifierSignal = 0;
         if ($this->announced !== $backoff['retry']) {
            $this->announced = $backoff['retry'];
            $until = gmdate('Y-m-d H:i:s', $backoff['retry']);
            $error = Reporter::defuse($backoff['error']);
            $suffix = $error !== '' ? " — last error: {$error}" : '';
            $this->Logger->log(
               warning: "@\\;Auto-TLS: issuance waiting until {$until} UTC ({$backoff['attempts']} failed attempt(s)){$suffix}@\\;"
            );
         }
         $this->checked = min($backoff['retry'], $now + 60);

         return;
      }

      if ($now < $this->certifierRetry) {
         if ($this->backoffUnpersisted && $this->announced !== $this->certifierRetry) {
            $this->announced = $this->certifierRetry;
            $until = gmdate('Y-m-d H:i:s', $this->certifierRetry);
            $cause = $this->certifierSignal > 0
               ? "the certifier was killed by signal {$this->certifierSignal}"
               : 'backoff could not be persisted to disk';
            $this->Logger->log(
               warning: "@\\;Auto-TLS: issuance waiting until {$until} UTC ({$this->certifierFailures} failed attempt(s); {$cause}).@\\;"
            );
         }
         $this->checked = min($this->certifierRetry, $now + 60);

         return;
      }

      $this->checked = $now + 60;

      // A locally owned gate must have a helper that explicitly reached its
      // event loop before an ACME validation can be triggered.
      if ($this->helperReady === false) {
         return;
      }

      $this->certify();
   }

   /**
    * Whether a PID is a live child of THIS process (`/proc` parentage
    * check) — `posix_kill($PID, 0)` alone would confuse a recycled PID
    * owned by an unrelated process with our helper/certifier.
    */
   private function ping (int $PID): bool
   {
      $status = @file_get_contents("/proc/{$PID}/status");
      if (is_string($status) === false) {
         return false;
      }

      // :
      return preg_match('/^State:\s+Z/m', $status) !== 1
         && preg_match('/^PPid:\t(\d+)$/m', $status, $matches) === 1
         && (int) $matches[1] === posix_getpid();
   }

   /** Read one child process generation from Linux /proc (stat field 22). */
   private function identify (int $PID): null|string
   {
      if ($PID < 2) {
         return null;
      }
      $stat = @file_get_contents("/proc/{$PID}/stat");
      $separator = is_string($stat) ? strrpos($stat, ') ') : false;
      if ($separator === false) {
         return null;
      }

      // Fields after comm begin at #3 (state); starttime #22 is index 19.
      $fields = preg_split('/\s+/', trim(substr($stat, $separator + 2)));
      $started = is_array($fields) ? ($fields[19] ?? null) : null;

      return is_string($started) && preg_match('/^[1-9][0-9]*$/D', $started) === 1
         ? $started
         : null;
   }

   /** Verify one live direct child and, when supplied, its process generation. */
   private function verify (int $PID, string $started = ''): bool
   {
      return $this->ping($PID)
         && ($started === '' || $this->identify($PID) === $started);
   }

   /**
    * Stop and reap one exact auxiliary child. A graceful helper retirement
    * first drains accepted validation sockets. Once authenticated, the exact
    * child remains unreaped throughout this routine, so its PID cannot recycle
    * between escalation signals.
    */
   private function terminate (int $PID, bool $graceful = false, string $started = ''): bool
   {
      if ($PID < 2) {
         return true;
      }
      $status = 0;
      $observed = $started !== '' ? $this->identify($PID) : null;
      $reaped = pcntl_waitpid($PID, $status, WNOHANG);
      if ($reaped === $PID) {
         return true;
      }
      if ($reaped === -1) {
         return posix_kill($PID, 0) === false;
      }
      // waitpid()==0 proves this is still our unreaped child. A transient
      // /proc read failure is therefore not a reason to lose ownership; a
      // contradictory non-null generation remains a hard fail-closed signal.
      if ($observed !== null && $observed !== $started) {
         return false;
      }

      if (posix_kill($PID, $graceful ? SIGQUIT : SIGTERM) === false) {
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         return $reaped === $PID
            || ($reaped === -1 && posix_kill($PID, 0) === false);
      }

      $reaped = $this->await(
         $PID,
         $status,
         $graceful ? 9_000_000_000 : 2_000_000_000
      );
      if ($reaped === $PID) {
         return true;
      }
      if ($reaped === -1) {
         return posix_kill($PID, 0) === false;
      }

      posix_kill($PID, SIGTERM);
      $reaped = $this->await($PID, $status, 500_000_000);
      if ($reaped === $PID) {
         return true;
      }
      if ($reaped === -1) {
         return posix_kill($PID, 0) === false;
      }

      if (posix_kill($PID, SIGKILL) === false) {
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         return $reaped === $PID
            || ($reaped === -1 && posix_kill($PID, 0) === false);
      }

      // SIGKILL cannot be handled, so this child is already on its way out and
      // a generous exact wait preserves the no-zombie contract.
      //
      // !! It must NOT be a bare blocking `pcntl_waitpid()`. Every master
      //   signal is installed with `restart_syscalls = false`
      //   (`ACI/Process/Signals.php`), so any signal — a worker exiting is
      //   enough — interrupts the wait, `pcntl_waitpid()` returns -1 with
      //   EINTR, and the just-killed child is still an unreaped zombie, so
      //   `posix_kill($PID, 0)` is true and this reports lost ownership. The
      //   callers read that as ambiguity and stop the whole server. `await()`
      //   already loops on EINTR; reuse it rather than repeating the hole.
      $reaped = $this->await($PID, $status, 5_000_000_000);

      return $reaped === $PID
         || ($reaped === -1 && posix_kill($PID, 0) === false);
   }

   /**
    * End this auxiliary child on a failure, its caller having reported it.
    *
    * The child is a copy of the whole process: `exit()` would run the shutdown
    * functions and the destructors of the application in it, beside a server
    * that goes on. PHP has no exit that skips them, so the child kills itself.
    */
   private function perish (int $signal = SIGKILL): never
   {
      // ! Disarm timers and async PHP signal callbacks before terminating so no
      //   foreign handler can run or invoke `exit()` (running destructors/shutdown)
      //   inside a dying auxiliary child.
      pcntl_alarm(0);
      pcntl_async_signals(false);
      try {
         // ? Until a root launch demotes, what it logs is only held in memory:
         //   the system logger gets it, as when such a process exits
         if (Display::$segments === Display::NONE) {
            Memory::hold()?->replay(new Syslog);
         }
      }
      finally {
         if ($signal !== SIGKILL) {
            try {
               pcntl_signal($signal, SIG_DFL);
               // ! Unblock ONLY `$signal` (never `SIG_SETMASK, []`) so any pending
               //   foreign blocked signal (`SIGTERM`, `SIGQUIT`, `SIGALRM`, `SIGUSR2`)
               //   stays masked and cannot hijack termination or containment.
               pcntl_sigprocmask(SIG_UNBLOCK, [$signal]);
               posix_kill(posix_getpid(), $signal);
            }
            catch (Throwable) {
               // @ Fall through to unconditional SIGKILL containment
            }
         }
         posix_kill(posix_getpid(), SIGKILL);
      }

      exit(1);
   }

   /**
    * Fork the certifier child: obtain/renew the certificate in background
    * (lock-, threshold- and backoff-guarded by `AutoTLS::renew()`), then
    * signal the master to hot-swap. Never joins `Process->Children`.
    */
   private function certify (): void
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return;
      }

      $PID = pcntl_fork();

      if ($PID < 0) {
         $this->Logger->log(error: '@\\;Auto-TLS: failed to fork the certifier.@\\;');
         return;
      }

      // ?: Master
      if ($PID > 0) {
         $this->certifier = $PID;
         return;
      }

      // # Certifier child
      // ! As in `guard()`: what it throws ends here
      try {
         $this->issue($AutoTLS);
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'autotls.certifier']);
         $this->perish(SIGUSR1);
      }
   }

   /**
    * Certifier child body: renew the certificate, publish its generation and
    * wake the master.
    */
   private function issue (AutoTLS $AutoTLS): never
   {
      cli_set_process_title("{$this->process}: ACME certifier");
      // ! An auxiliary child's exit is a handoff — the project keeps serving
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }

      $this->unlock(release: false);
      $this->Process->State->detach();
      $master = $this->Process->master;

      foreach ([
         SIGALRM, SIGUSR1, SIGURG, SIGHUP, SIGINT, SIGQUIT, SIGTERM,
         SIGTSTP, SIGCONT, SIGUSR2, SIGCHLD, SIGIOT, SIGIO
      ] as $signal) {
         pcntl_signal($signal, SIG_DFL);
      }

      // ! A stalled CA must not turn a hard-killed master into a permanent
      //   orphan holding renew.lock. SIGALRM interrupts blocking transport
      //   syscalls; async dispatch then verifies the exact original parent.
      pcntl_async_signals(true);
      pcntl_signal(SIGALRM, static function () use ($master): void {
         if (posix_getppid() !== $master) {
            exit(1);
         }
         pcntl_alarm(1);
      });
      if (posix_getppid() !== $master) {
         exit(1);
      }
      pcntl_alarm(1);

      // The certifier never accepts application traffic.
      $this->forget();
      foreach ($this->Listeners as $Listener) {
         fclose($Listener);
      }
      $this->Listeners = [];

      // ! The inherited HTTP-01 gate belongs to the master/helper — the
      //   certifier must not hold the descriptor open
      if (is_resource($this->Gate)) {
         fclose($this->Gate);
         $this->Gate = null;
      }

      try {
         $swapped = $AutoTLS->renew();
      }
      catch (Throwable $Throwable) {
         // ! Backoff already recorded by renew(); the server keeps serving
         //   the current certificate — zero availability impact
         // ! A CA's problem document or resource URL reaches this message — made inert
         $message = Reporter::defuse($Throwable->getMessage());
         $backoff = $AutoTLS->backoff;
         $retryNote = $backoff['retry'] > time()
            ? ' (next retry at ' . gmdate('Y-m-d H:i:s', $backoff['retry']) . ' UTC)'
            : '';
         $this->Logger->log(
            error: "@\\;Auto-TLS: issuance failed{$retryNote} — {$message}@\\;"
         );
         $this->perish(SIGUSR1);
      }

      // @ Publish the exact desired generation, then wake the master. The
      //   manifest watch remains a fallback when either operation fails.
      if ($swapped) {
         $Snapshot = $AutoTLS->snapshot(allowBootstrap: false);
         if ($Snapshot === null || $AutoTLS->Swaps->request($Snapshot) === null) {
            $this->Logger->log(
               error: '@\\;Auto-TLS: certificate installed but its generation request could not be published — the manifest watch will recover.@\\;'
            );
            exit(1);
         }

         if (posix_kill($this->Process->master, SIGURG) === false) {
            $this->Logger->log(
               error: '@\\;Auto-TLS: generation published but the master wake-up failed — the manifest watch will recover.@\\;'
            );
            exit(1);
         }
      }

      pcntl_alarm(0);
      exit(0);
   }

   /**
    * Apply one exact generation. Workers acknowledge their local result;
    * the master advances `appliedGeneration` only after every current worker
    * reports matching hashes.
    */
   private function exchange (): bool
   {
      $AutoTLS = $this->AutoTLS;
      if ($AutoTLS === null) {
         return false;
      }

      // ? Block async swap/reload signals during Monitor mode and restore the
      //   caller's exact prior mask via SIG_SETMASK (never SIG_UNBLOCK, which
      //   would clobber ext/pcntl's handler mask and strand pending signals).
      $previous = [];
      $masked = function_exists('pcntl_sigprocmask')
         && pcntl_sigprocmask(SIG_BLOCK, [SIGURG, SIGUSR1, SIGUSR2], $previous);

      try {
         return $this->transact($AutoTLS);
      }
      finally {
         if ($masked) {
            pcntl_sigprocmask(SIG_SETMASK, $previous);
         }
      }
   }

   /**
    * Inner implementation of `exchange()`, run with rotation signals masked.
    */
   private function transact (AutoTLS $AutoTLS): bool
   {
      $desired = $AutoTLS->Swaps->fetch();
      $generation = $desired['generation'] ?? null;
      $Snapshot = $AutoTLS->snapshot($generation);
      $level = isset($this->Process) ? $this->Process->level : 'master';
      // Once the currently published attempt is already applied, the
      // manifest watcher is allowed to advance to a newer generation and
      // publish a fresh attempt. A genuinely pending attempt remains pinned.
      if (
         $level === 'master'
         && ($desired === null || $desired['attempt'] === $this->appliedAttempt)
         && ($CurrentSnapshot = $AutoTLS->snapshot()) !== null
         && ($Snapshot === null || $CurrentSnapshot->generation !== $Snapshot->generation)
      ) {
         $Snapshot = $CurrentSnapshot;
         $desired = null;
      }
      // A stale request from a previous process/generation cannot pin the
      // master. Only the master may replace it with the current validated
      // manifest; workers wait for that authoritative publication.
      if ($Snapshot === null && $level === 'master') {
         $Snapshot = $AutoTLS->snapshot();
         $desired = null;
      }

      // ! The store no longer supplies the exact bytes this attempt pinned —
      //   it was removed, or replaced by other bytes. Structurally valid
      //   replacements are mismatches too: only the acknowledged hashes are
      //   the generation.
      $mismatch = $Snapshot === null
         || ($desired !== null && (
            $Snapshot->certificateHash !== $desired['certificateHash']
            || $Snapshot->keyHash !== $desired['keyHash']
         ));

      // ! Listener indices managed by Auto-TLS (`[0]` when injected directly
      //   without `configure()`).
      $targets = $this->autoTLSListeners !== [] ? $this->autoTLSListeners : [0];

      // A replacement worker is forked from the master and inherits its
      // still-retained private credential artifact. If the writable store was
      // removed or changed, recover from that exact inherited artifact instead
      // of adopting the new bytes or entering a crash loop. The pinned hashes
      // are the authority: swap() re-verifies the inherited bytes against them,
      // so an artifact from another generation is refused here just the same —
      // no dependency on the master having already recorded convergence.
      if (
         $level === 'child'
         && $mismatch
         && $desired !== null
      ) {
         $endpoints = $this->resolve();
         $recoverable = true;
         foreach ($targets as $listenerIndex) {
            if (empty($endpoints[$listenerIndex]['secure'])) {
               $recoverable = false;
               break;
            }
         }
         if ($recoverable) {
            /** @var array<int,array<string,mixed>> $inheritedUpdates */
            $inheritedUpdates = [];
            foreach ($targets as $listenerIndex) {
               /** @var array<string,mixed> $inherited */
               $inherited = $endpoints[$listenerIndex]['secure'];
               $inheritedUpdates[$listenerIndex] = $inherited;
            }
            $success = $this->replace($inheritedUpdates, [
               'certificate' => $desired['certificateHash'],
               'key' => $desired['keyHash']
            ]);
            $acknowledged = $AutoTLS->Swaps->acknowledge(
               $desired['attempt'],
               $desired['generation'],
               posix_getpid(),
               $success,
               $desired['certificateHash'],
               $desired['keyHash'],
               $success ? '' : ($this->sealError !== '' ? $this->sealError : 'replacement worker rejected the inherited active artifact')
            );
            if ($success && $acknowledged) {
               $this->appliedGeneration = $desired['generation'];
               $this->appliedAttempt = $desired['attempt'];
            }

            // ! Worker activation is its own result (TLS-15): leaving
            //   `appliedGeneration`/`appliedAttempt` unset lets a later wake-up
            //   retry the ACK once the store is writable without crash-looping.
            return $success;
         }
      }

      if (
         $Snapshot === null
         || $mismatch
         || (
            $Snapshot->bootstrap
            && (
               ($this->BootSnapshot !== null && $this->BootSnapshot->bootstrap === false)
               || ($this->appliedGeneration !== '' && $Snapshot->generation !== $this->appliedGeneration)
            )
         )
      ) {
         if ($level === 'child' && $desired !== null) {
            $AutoTLS->Swaps->acknowledge(
               $desired['attempt'],
               $desired['generation'],
               posix_getpid(),
               false,
               $desired['certificateHash'],
               $desired['keyHash'],
               'generation failed full validation or attempted a live bootstrap downgrade'
            );
         }
         $this->Logger->log(
            error: '@\\;Auto-TLS: requested generation failed hash/chain/pair/window/SAN validation — serving continues on the current certificate.@\\;'
         );
         return false;
      }

      if ($level === 'child' && $desired === null) {
         return false;
      }

      // # Worker — validate the same bytes again inside swap(), apply, probe
      //   the resulting context and publish an exact-generation acknowledgement.
      if ($level === 'child') {
         /** @var array<int,array<string,mixed>> $updates */
         $updates = [];
         foreach ($targets as $listenerIndex) {
            $updates[$listenerIndex] = $this->compose($AutoTLS, $Snapshot, $listenerIndex);
         }
         $success = $this->replace($updates, $Snapshot->hash());
         $acknowledged = $AutoTLS->Swaps->acknowledge(
            $desired['attempt'],
            $Snapshot->generation,
            posix_getpid(),
            $success,
            $Snapshot->certificateHash,
            $Snapshot->keyHash,
            $success ? '' : ($this->sealError !== '' ? $this->sealError : 'worker stream context rejected the validated generation')
         );
         if ($success) {
            $this->BootSnapshot = $Snapshot;
         }
         if ($success && $acknowledged) {
            $this->applied = $Snapshot->certificate;
            $this->appliedGeneration = $Snapshot->generation;
            $this->appliedAttempt = $desired['attempt'];
         }

         // ! Worker activation is its own result (TLS-15): leaving
         //   `appliedGeneration`/`appliedAttempt` unset lets a later wake-up
         //   retry the ACK once the store is writable without crash-looping.
         return $success;
      }

      // # Master — publish before signaling. Repeated/coalesced wake-ups only
      //   redispatch the same ATTEMPT. A new publication, even for the same
      //   generation, has a fresh identity and cannot consume stale ACKs.
      if (
         $desired === null
         || $desired['generation'] !== $Snapshot->generation
         || $desired['certificateHash'] !== $Snapshot->certificateHash
         || $desired['keyHash'] !== $Snapshot->keyHash
      ) {
         $attempt = $AutoTLS->Swaps->request($Snapshot);
         if ($attempt === null) {
            $this->swapsDegraded = true;
            if ($this->swapsReported === false) {
               $this->swapsReported = true;
               $this->Logger->log(
                  error: "@\\;Auto-TLS: could not publish the swap rendezvous at `{$AutoTLS->path}swaps`; serving continues on the current certificate until the store is writable.@\\;"
               );
            }
            return false;
         }
         $desired = $AutoTLS->Swaps->fetch();
         if ($desired === null || $desired['attempt'] !== $attempt) {
            if ($AutoTLS->Swaps->probe() === false) {
               $this->swapsDegraded = true;
               if ($this->swapsReported === false) {
                  $this->swapsReported = true;
                  $this->Logger->log(
                     error: "@\\;Auto-TLS: desired swap attempt could not be read back safely at `{$AutoTLS->path}swaps`; serving continues on the current certificate until the store is writable.@\\;"
                  );
               }
            }
            else {
               $this->Logger->log(error: '@\\;Auto-TLS: desired swap attempt could not be read back safely.@\\;');
            }
            return false;
         }
         $this->swapsDegraded = false;
      }

      // ? Degraded mode with an already-matching request.json on disk (e.g.
      //   mid-barrier or mid-swap disk full): verify the store accepts writes
      //   BEFORE re-sealing and signaling workers, preventing a 15 s storm.
      if ($this->swapsDegraded) {
         if ($AutoTLS->Swaps->probe() === false) {
            return false;
         }
         $this->swapsDegraded = false;
      }

      /** @var array<int,array<string,mixed>> $updates */
      $updates = [];
      foreach ($targets as $listenerIndex) {
         $updates[$listenerIndex] = $this->compose($AutoTLS, $Snapshot, $listenerIndex);
      }
      if ($this->replace($updates, $Snapshot->hash()) === false) {
         $detail = $this->sealError !== '' ? " ({$this->sealError})" : '';
         $this->Logger->log(error: "@\\;Auto-TLS: master rejected the validated swap generation{$detail}.@\\;");
         return false;
      }
      // ! Keep `BootSnapshot` synchronized with the master's live sealed
      //   artifact so a replacement worker forked after a mid-swap degradation
      //   verifies against the active generation rather than a superseded one.
      $this->BootSnapshot = $Snapshot;

      if (
         $this->PendingSnapshot?->generation !== $Snapshot->generation
         || $this->pendingAttempt !== $desired['attempt']
      ) {
         $this->PendingSnapshot = $Snapshot;
         $this->pendingAttempt = $desired['attempt'];
         $this->pendingSince = microtime(true);
         $this->pendingAttempts = 0;
         $this->swapFallbackQueued = false;
      }

      if ($this->Process->Children->PIDs === []) {
         $this->complete($Snapshot);
         return $this->PendingSnapshot === null;
      }

      $this->Process->Signals->send(SIGURG, master: false, children: true);
      return true;
   }

   /**
    * Validate, seal, probe and install the active Auto-TLS snapshot without
    * writing a rendezvous file under `{path}/swaps/` (TLS-13 degraded start,
    * reload or worker respawn). Fails closed on any hash, chain, pair, window,
    * SAN, sealing or probe failure.
    */
   private function activate (AutoTLS $AutoTLS): bool
   {
      $targets = $this->autoTLSListeners !== [] ? $this->autoTLSListeners : [0];
      $Snapshot = $AutoTLS->snapshot();
      $Boot = $this->BootSnapshot;
      $level = isset($this->Process) ? $this->Process->level : 'master';

      // ! Never silently downgrade a CA-issued active generation back to a
      //   leftover self-signed bootstrap.pem, and pin both master and child
      //   degraded activation to the exact validated boot generation.
      $downgrade = $Snapshot !== null
         && $Boot !== null
         && $Boot->bootstrap === false
         && $Snapshot->bootstrap === true;
      $mismatch = $Snapshot === null
         || $downgrade
         || (
            $Boot !== null
            && (
               $Snapshot->generation !== $Boot->generation
               || $Snapshot->certificateHash !== $Boot->certificateHash
               || $Snapshot->keyHash !== $Boot->keyHash
            )
         );

      // ? Replacement worker forked after a degraded boot whose store was
      //   later modified or removed: recover from the master's inherited
      //   sealed artifact verified against the boot snapshot's pinned hashes.
      if ($level === 'child' && $mismatch && $Boot !== null) {
         $endpoints = $this->resolve();
         $recoverable = true;
         foreach ($targets as $listenerIndex) {
            if (empty($endpoints[$listenerIndex]['secure'])) {
               $recoverable = false;
               break;
            }
         }
         if ($recoverable) {
            /** @var array<int,array<string,mixed>> $inheritedUpdates */
            $inheritedUpdates = [];
            foreach ($targets as $listenerIndex) {
               /** @var array<string,mixed> $inherited */
               $inherited = $endpoints[$listenerIndex]['secure'];
               $inheritedUpdates[$listenerIndex] = $inherited;
            }

            return $this->replace($inheritedUpdates, $Boot->hash());
         }

         return false;
      }

      if ($Snapshot === null || $mismatch) {
         if ($level === 'master') {
            $this->Logger->log(
               error: '@\\;Auto-TLS: degraded startup generation did not match the validated credential or attempted a bootstrap downgrade; refusing to start.@\\;'
            );
         }

         return false;
      }

      /** @var array<int,array<string,mixed>> $updates */
      $updates = [];
      foreach ($targets as $listenerIndex) {
         $updates[$listenerIndex] = $this->compose($AutoTLS, $Snapshot, $listenerIndex);
      }
      if ($this->replace($updates, $Snapshot->hash()) === false) {
         if ($level === 'master') {
            $detail = $this->sealError !== '' ? " ({$this->sealError})" : '';
            $this->Logger->log(error: "@\\;Auto-TLS: master rejected the validated swap generation{$detail}.@\\;");
         }

         return false;
      }

      if ($level === 'master') {
         $this->applied = $Snapshot->certificate;
         $this->BootSnapshot = $Snapshot;
      }

      // :
      return true;
   }

   /**
    * Build the TLS context for one Auto-TLS listener with safe defaults and its
    * per-listener ALPN offer.
    *
    * @return array<string,mixed>
    */
   private function compose (AutoTLS $AutoTLS, CertificateSnapshot $Snapshot, int $listener): array
   {
      $secure = $AutoTLS->options + $Snapshot->secure();
      $secure += [
         'verify_peer'      => false,
         'verify_peer_name' => false,
      ];
      $mode = self::$modes[$listener] ?? self::$protocols;
      if ($mode !== Protocols::HTTP1 && self::$enableHTTP2) {
         if ($mode === Protocols::HTTP2) {
            $secure['alpn_protocols'] = 'h2';
         }
         else {
            $secure['alpn_protocols'] ??= 'h2,http/1.1';
         }
      }
      else if (
         $mode === Protocols::HTTP1
         && isSet($secure['alpn_protocols'])
         && (is_string($secure['alpn_protocols']) || $secure['alpn_protocols'] instanceof Stringable)
      ) {
         $tokens = [];
         foreach (explode(',', (string) $secure['alpn_protocols']) as $token) {
            $token = trim($token);
            if ($token !== '' && strtolower($token) !== 'h2') {
               $tokens[] = $token;
            }
         }
         $secure['alpn_protocols'] = $tokens !== []
            ? implode(',', $tokens)
            : 'http/1.1';
      }

      // :
      return $secure;
   }

   /**
    * Annotate non-Auto HTTP protocol modes in `advertise()` for multi-listener
    * banners.
    */
   protected function annotate (int $index): string
   {
      $mode = self::$modes[$index] ?? self::$protocols;

      return match ($mode) {
         Protocols::HTTP1 => ' [HTTP/1.1]',
         Protocols::HTTP2 => ' [HTTP/2]',
         Protocols::Auto => ''
      };
   }

   /** Check worker acknowledgements without blocking the master loop. */
   private function reconcile (): void
   {
      $Snapshot = $this->PendingSnapshot;
      $AutoTLS = $this->AutoTLS;
      if ($Snapshot === null || $AutoTLS === null || $this->Process->level !== 'master') {
         return;
      }

      $attempt = $this->pendingAttempt;
      if ($attempt === '') {
         $this->retry('the pending request attempt is missing');
         return;
      }
      $acks = $AutoTLS->Swaps->collect($Snapshot->generation, $attempt);
      $missing = [];
      $failed = [];
      foreach ($this->Process->Children->PIDs as $PID) {
         $ack = $acks[$PID] ?? null;
         if ($ack === null) {
            $missing[] = $PID;
            continue;
         }
         if (
            $ack['success'] === false
            || $ack['attempt'] !== $attempt
            || $ack['certificateHash'] !== $Snapshot->certificateHash
            || $ack['keyHash'] !== $Snapshot->keyHash
         ) {
            $failed[] = $PID;
         }
      }

      if ($missing === [] && $failed === []) {
         $this->complete($Snapshot);
         return;
      }
      if ($failed !== [] || microtime(true) - $this->pendingSince >= self::$swapAckTimeout) {
         $reason = $failed !== []
            ? 'worker rejection: ' . implode(',', $failed)
            : 'missing acknowledgements: ' . implode(',', $missing);
         $this->retry($reason, rejected: $failed !== []);
      }
   }

   private function complete (CertificateSnapshot $Snapshot): void
   {
      $AutoTLS = $this->AutoTLS;
      $attempt = $this->pendingAttempt;
      if (
         $AutoTLS === null
         || $attempt === ''
         || $AutoTLS->Swaps->complete($Snapshot, $attempt) === false
      ) {
         $this->retry('the applied-generation record could not be persisted');
         return;
      }
      $AutoTLS->Swaps->prune($Snapshot->generation, $attempt);
      $this->applied = $Snapshot->certificate;
      $this->appliedGeneration = $Snapshot->generation;
      $this->appliedAttempt = $attempt;
      $this->BootSnapshot = $Snapshot;
      $this->PendingSnapshot = null;
      $this->pendingAttempt = '';
      $this->pendingAttempts = 0;
      $this->swapFallbackQueued = false;
      $this->swapsDegraded = false;
      $this->swapsReported = false;
      $this->Logger->log(
         info: "@\\;Auto-TLS: generation `{$Snapshot->generation}` acknowledged by every worker; certificate `{$Snapshot->certificate}` is active.@\\;"
      );
   }

   private function retry (string $reason, bool $rejected = false): void
   {
      $Snapshot = $this->PendingSnapshot;
      if ($Snapshot === null) {
         return;
      }

      // ? Unwritable rendezvous store (TLS-13): never schedule a SIGUSR2
      //   reload fallback loop when `{path}/swaps/` itself cannot be written;
      //   drop the pending attempt and let the 15 s manifest watch publish
      //   once the store is writable again.
      $AutoTLS = $this->AutoTLS;
      if ($rejected === false && $AutoTLS !== null && $AutoTLS->Swaps->probe() === false) {
         $this->PendingSnapshot = null;
         $this->pendingAttempt = '';
         $this->pendingAttempts = 0;
         $this->swapFallbackQueued = false;
         $this->swapsDegraded = true;
         if ($this->swapsReported === false) {
            $this->swapsReported = true;
            $this->Logger->log(
               error: "@\\;Auto-TLS: could not persist swap convergence at `{$AutoTLS->path}swaps` ({$reason}); serving continues on the current certificate until the store is writable.@\\;"
            );
         }
         return;
      }

      if ($this->pendingAttempts < self::$swapAckRetries) {
         $this->pendingAttempts++;
         $this->pendingSince = microtime(true);
         $this->Logger->log(
            warning: "@\\;Auto-TLS: generation `{$Snapshot->generation}` has not converged ({$reason}); retry {$this->pendingAttempts}/" . self::$swapAckRetries . '.@\\;'
         );
         $this->Process->Signals->send(SIGURG, master: false, children: true);
         return;
      }

      if ($this->swapFallbackQueued) {
         return;
      }
      $this->swapFallbackQueued = true;
      $this->PendingSnapshot = null;
      $this->pendingAttempt = '';
      $this->Logger->log(
         critical: "@\\;Auto-TLS: generation `{$Snapshot->generation}` failed to converge ({$reason}); scheduling bounded SIGUSR2 reload fallback.@\\;"
      );

      // ? The startup barrier owns its own failure path: a server that never
      //   started has nothing to reload into, and re-execing the master here
      //   would only rebuild the boot that just failed — the launcher must
      //   report the failure instead. Test mode records the exhausted state
      //   without replacing the harness.
      if ($this->starting === false && $this->Mode !== Modes::Test) {
         if (posix_kill($this->Process->master, SIGUSR2) === false) {
            $this->Logger->log(
               critical: '@\\;Auto-TLS: SIGUSR2 fallback delivery failed; the generation remains unapplied and will be retried by the manifest watch.@\\;'
            );
            $this->swapFallbackQueued = false;
         }
      }
   }

   /**
    * Recursively hand a storage tree to the configured runtime user/group
    * (the demoted certifier and helper must read/write it). Root-created
    * ancestors inside the storage dir are handed over too — the runtime
    * identity must be able to TRAVERSE into its own tree.
    *
    * Shared project containers (`storage/projects` and
    * `storage/projects/<scope>`) are never chowned: a target equal to either
    * is refused, and ancestor handoff for any target beneath
    * `storage/projects/<scope>/` is capped at `storage/projects/<scope>` even
    * when no project context is mounted.
    */
   private function own (string $directory): bool
   {
      // ? Only meaningful when running as root with a target user
      if (posix_getuid() !== 0 || ($this->user === null && $this->group === null)) {
         return true;
      }

      clearstatcache(true);

      if ($directory === '' || str_contains($directory, "\0")) {
         return false;
      }

      // ! Derive the canonical kit storage root and shared projects container
      $kitStorage = '';
      $kitPrefix = '';
      $projects = '';
      $relativePrefixes = [];
      $anchor = null;
      if (defined('BOOTGLY_STORAGE_DIR')) {
         $rawStorage = BOOTGLY_STORAGE_DIR;
         $rawPrefix = rtrim($rawStorage, '/');
         $storageAbsolute = str_starts_with($rawStorage, '/');
         if ($rawPrefix !== '' || $storageAbsolute) {
            if (str_contains($rawStorage, "\0")) {
               return false;
            }
            // ! Capture the shared process-wide relative anchor before early validation returns
            $anchor = $storageAbsolute === false ? Context::anchor() : null;
            $sawNamedSegment = false;
            foreach (explode('/', $rawStorage) as $segment) {
               if ($segment === '' || $segment === '.') {
                  continue;
               }
               if ($segment === '..') {
                  if ($storageAbsolute || $sawNamedSegment) {
                     return false;
                  }
                  continue;
               }
               $sawNamedSegment = true;
            }

            if ($storageAbsolute) {
               [$kitStorage] = self::normalize($rawStorage);
            }
            else {
               if ($anchor === null) {
                  return false;
               }

               $relativePrefixes[] = $rawPrefix;
               [$lexicalStorage] = self::normalize($rawStorage);
               if (
                  $lexicalStorage !== ''
                  && in_array($lexicalStorage, $relativePrefixes, true) === false
               ) {
                  $relativePrefixes[] = $lexicalStorage;
               }

               $anchorBase = rtrim($anchor, '/');
               [$kitStorage] = self::normalize("{$anchorBase}/{$rawStorage}");
            }

            if ($kitStorage !== '') {
               $kitPrefix = $kitStorage === '/' ? '/' : "{$kitStorage}/";
               $projects = $kitStorage === '/' ? '/projects' : "{$kitStorage}/projects";
            }
         }
      }

      // ! Resolve relative paths against cwd (anchoring relative storage prefixes) and lexically normalize
      $candidate = $directory;
      if (str_starts_with($candidate, '/') === false) {
         $currentCwd = getcwd();
         if (is_string($currentCwd) === false) {
            return false;
         }

         $rewritten = false;
         if ($relativePrefixes !== [] && $currentCwd === $anchor) {
            $stripped = $candidate;
            while (str_starts_with($stripped, './') === true) {
               $stripped = substr($stripped, 2);
            }
            $candidates = $stripped !== '' && $stripped !== $candidate
               ? [$candidate, $stripped]
               : [$candidate];
            foreach ($candidates as $candidatePath) {
               foreach ($relativePrefixes as $prefix) {
                  if ($candidatePath === $prefix || str_starts_with($candidatePath, "{$prefix}/")) {
                     $tail = substr($candidatePath, strlen($prefix));
                     $candidate = $tail === ''
                        ? $kitStorage
                        : ($kitStorage === '/' ? $tail : "{$kitStorage}{$tail}");
                     $rewritten = true;

                     break 2;
                  }
               }
            }
         }
         if ($rewritten === false) {
            $cwdBase = rtrim($currentCwd, '/');
            $candidate = "{$cwdBase}/{$candidate}";
         }
      }

      [$normalized, $traversed, $touchedStorage] = self::normalize(
         $candidate,
         $kitStorage,
         $kitPrefix
      );
      if ($normalized === '' || $normalized === '/' || ($traversed && $touchedStorage)) {
         return false;
      }

      // ? Never chown `/`, kit storage, any ancestor of `storage/projects`,
      //   `storage/projects`, or a direct project root `storage/projects/<scope>`,
      //   and cap ancestor handoff at the project root for any target inside
      //   `storage/projects/<scope>/` while keeping kit-level targets capped at
      //   kit storage even when a project context is mounted.
      $storage = $kitStorage;
      $effectiveKit = $kitStorage;
      $effectiveProjects = $projects;
      $localRoot = '';
      if (Context::$project !== '' && Context::$root !== '') {
         [$normalizedRoot] = self::normalize(Context::$root);
         if ($normalizedRoot !== '' && $normalizedRoot !== '/') {
            $localRoot = $normalizedRoot;
         }
      }
      if ($localRoot !== '' && ($normalized === $localRoot || str_starts_with("{$localRoot}/", "{$normalized}/"))) {
         return false;
      }
      if ($localRoot !== '' && str_starts_with($normalized, "{$localRoot}/")) {
         $storage = $localRoot;
         $effectiveKit = $localRoot;
         $effectiveProjects = '';
      }
      elseif ($projects !== '') {
         if (
            $normalized === '/'
            || $normalized === $kitStorage
            || $normalized === $projects
            || str_starts_with("{$projects}/", "{$normalized}/")
         ) {
            return false;
         }

         $projectsPrefix = "{$projects}/";
         if (str_starts_with($normalized, $projectsPrefix)) {
            $tail = explode('/', substr($normalized, strlen($projectsPrefix)), 2);
            if (count($tail) < 2) {
               return false;
            }

            $storage = "{$projects}/{$tail[0]}";
         }
      }

      if (is_link($normalized) || is_dir($normalized) === false) {
         return false;
      }

      // ? Never operate through a symlinked ANCESTOR or root — a runtime
      //   user with write access could aim a privileged recursive chown
      //   elsewhere (containment; name-based, re-checked per boot)
      $walk = '';
      foreach (explode('/', trim($normalized, '/')) as $segment) {
         if ($segment === '') {
            continue;
         }

         $walk .= "/{$segment}";
         if (is_link($walk)) {
            return false;
         }
      }

      // ! Resolve the configured runtime user to its numeric UID (`0` when
      //   only a group is configured); refuse if a named user cannot resolve.
      $targetUID = 0;
      if ($this->user !== null) {
         $userInfo = posix_getpwnam($this->user);
         if (is_array($userInfo)) {
            $targetUID = (int) $userInfo['uid'];
         }
         elseif (preg_match('/^[0-9]+$/', $this->user) === 1) {
            $targetUID = (int) $this->user;
         }
         else {
            return false;
         }
      }

      // ! Inspect `/` and process UID-map/capabilities once so canonical kit
      //   resolution and ancestor verification share the same host-root model.
      $rootStatus = @lstat('/');
      $hostRootUID = is_array($rootStatus) ? (int) $rootStatus['uid'] : 0;
      $hostRootMapped = true;
      $hasDacOverride = false;
      if ($hostRootUID !== 0) {
         $uidMap = @file_get_contents('/proc/self/uid_map');
         if (is_string($uidMap)) {
            $parsedMap = false;
            $mapped = false;
            foreach (explode("\n", $uidMap) as $line) {
               if (preg_match('/^\s*(\d+)\s+\d+\s+(\d+)/', $line, $matches) !== 1) {
                  continue;
               }
               $parsedMap = true;
               $insideStart = (int) $matches[1];
               $rangeLength = (int) $matches[2];
               if ($hostRootUID >= $insideStart && ($hostRootUID - $insideStart) < $rangeLength) {
                  $mapped = true;

                  break;
               }
            }
            if ($parsedMap) {
               $hostRootMapped = $mapped;
            }
         }
         if ($hostRootMapped) {
            $procStatus = @file_get_contents('/proc/self/status');
            if (
               is_string($procStatus)
               && preg_match('/^CapEff:\s*([0-9a-fA-F]+)/m', $procStatus, $matches) === 1
            ) {
               $hasDacOverride = (((int) hexdec(substr($matches[1], -1))) & 0x2) !== 0;
            }
         }
      }

      // ? Also enforce the same boundary against realpath aliases (e.g. when
      //   `BOOTGLY_STORAGE_DIR` crosses a symlinked prefix such as `/var/run`
      //   and the target is passed through its canonical real path). Resolve
      //   `$kitStorage` component by component so every ancestor and symlink
      //   hop is authenticated as trusted root/host-root even before `storage/`
      //   exists on disk.
      if ($effectiveProjects !== '') {
         $realTarget = realpath($normalized);
         if ($realTarget === false || $realTarget === '/' || $realTarget !== $normalized) {
            return false;
         }
         $realKit = self::canonicalize(
            $kitStorage,
            $targetUID,
            $hostRootUID,
            $hostRootMapped,
            $hasDacOverride
         );
         if ($realKit !== null) {
            $realKitPrefix = $realKit === '/' ? '/' : "{$realKit}/";
            if ($traversed && $realKit !== $kitStorage) {
               [, , $touchedRealStorage] = self::normalize(
                  $candidate,
                  $realKit,
                  $realKitPrefix
               );
               if ($touchedRealStorage) {
                  return false;
               }
            }
            if (
               $realTarget === $realKit
               || str_starts_with($realKitPrefix, "{$realTarget}/")
            ) {
               return false;
            }
            if ($storage === $kitStorage && str_starts_with($realTarget, $realKitPrefix)) {
               $storage = $realKit;
               $effectiveKit = $realKit;
            }

            // ? Bootgly forbids `storage/projects` from being a symlink
            //   (`Context::prepare()` and `Storage\Drivers\Local` reject
            //   `is_link($projects)`). Never follow a symlink at
            //   `storage/projects` here either — derive `$realProjects` solely
            //   from the verified canonical `$realKit`.
            $realProjects = $realKit === '/' ? '/projects' : "{$realKit}/projects";
            $realProjectsPrefix = "{$realProjects}/";
            if (
               $realTarget === $realProjects
               || str_starts_with($realProjectsPrefix, "{$realTarget}/")
            ) {
               return false;
            }

            if (str_starts_with($realTarget, $realProjectsPrefix)) {
               $realTail = explode('/', substr($realTarget, strlen($realProjectsPrefix)), 2);
               if (count($realTail) < 2) {
                  return false;
               }

               $realScope = "{$realProjectsPrefix}{$realTail[0]}";
               $storagePrefix = $storage === '/' ? '/' : "{$storage}/";
               if (
                  $storage === ''
                  || str_starts_with($realTarget, $storagePrefix) === false
                  || strlen($realScope) > strlen($storage)
               ) {
                  $storage = $realScope;
                  $effectiveKit = $realKit;
                  $effectiveProjects = $realProjects;
               }
            }
         }
      }

      // ! Root-created ancestors (a privileged recursive mkdir defaults them
      //   to 0700 root) would strand the demoted runtime outside its own
      //   tree. Hand every root-owned ancestor inside the capped storage root
      //   over as well — the directories themselves only, never their contents.
      $chain = [];
      $ancestor = $normalized;
      while (true) {
         $ancestor = dirname($ancestor);
         if (
            $ancestor === $storage
            || $ancestor === '/'
            || $ancestor === '.'
            || strlen($ancestor) <= strlen($storage)
         ) {
            break;
         }
         $chain[] = $ancestor;
      }
      $inStorage = $storage !== '' && $storage !== '/' && $ancestor === $storage;
      if ($inStorage === false) {
         $chain = [];
      }

      // ? Verify the target directory, every intermediate ancestor in `$chain`,
      //   the storage cap (or custom parent outside storage), and every
      //   ancestor above them up to `/` BEFORE walking the target tree —
      //   reject symlinks, non-directories, unsafe permissions, foreign owners,
      //   and any root-owned intermediate ancestor beneath a non-root-owned
      //   parent (while still allowing a newly minted root-owned target leaf
      //   beneath an already runtime-owned `$chain`).
      clearstatcache(true, $normalized);
      $targetStatus = @lstat($normalized);
      if (
         is_array($targetStatus) === false
         || ((int) $targetStatus['mode'] & 0170000) !== 0040000
      ) {
         return false;
      }
      $targetDirUID = (int) $targetStatus['uid'];
      if ($targetDirUID !== 0 && $targetDirUID !== $targetUID) {
         return false;
      }
      $sawRoot = false;
      $chainEntries = [];
      foreach ($chain as $parent) {
         clearstatcache(true, $parent);
         $status = @lstat($parent);
         if (
            is_array($status) === false
            || ((int) $status['mode'] & 0170000) !== 0040000
            || ((int) $status['mode'] & 0022) !== 0
         ) {
            return false;
         }
         $parentUID = (int) $status['uid'];
         if ($parentUID !== 0 && $parentUID !== $targetUID) {
            return false;
         }
         if ($parentUID === 0) {
            $sawRoot = true;
         }
         elseif ($sawRoot) {
            return false;
         }
         $chainEntries[] = [$parent, $status['dev'], $status['ino']];
      }

      // ? Validate the storage cap directories (or the immediate parent of a
      //   custom path outside kit storage) and all ancestors above them up to `/`.
      if ($inStorage) {
         $caps = [$storage];
         $capCursor = $storage;
         while (
            $effectiveKit !== ''
            && $effectiveKit !== '/'
            && $capCursor !== $effectiveKit
            && strlen($capCursor) > strlen($effectiveKit)
            && str_starts_with($capCursor, "{$effectiveKit}/")
         ) {
            $capCursor = dirname($capCursor);
            $caps[] = $capCursor;
         }
         if (
            $effectiveProjects !== ''
            && $effectiveProjects !== '/'
            && in_array($effectiveProjects, $caps, true) === false
            && str_starts_with($storage, "{$effectiveProjects}/")
         ) {
            $caps[] = $effectiveProjects;
         }

         foreach ($caps as $cap) {
            clearstatcache(true, $cap);
            $capStatus = @lstat($cap);
            if (
               is_array($capStatus) === false
               || ((int) $capStatus['mode'] & 0170000) !== 0040000
            ) {
               return false;
            }
            $capUID = (int) $capStatus['uid'];
            if ($capUID !== 0 && $capUID !== $targetUID) {
               return false;
            }
            if ($capUID === 0) {
               $sawRoot = true;
            }
            elseif ($sawRoot) {
               return false;
            }
            $capMode = (int) $capStatus['mode'];
            if (($capMode & 0002) !== 0) {
               return false;
            }
            if (($capMode & 0020) !== 0) {
               $sharedRoot = $effectiveProjects !== ''
                  && ($cap === $effectiveKit || $cap === $effectiveProjects);
               if ($sharedRoot === false || ($capMode & 01000) === 0 || $capUID !== 0) {
                  return false;
               }
            }
         }

         $above = $caps[count($caps) - 1];
      }
      else {
         $customParent = dirname($normalized);
         if ($customParent !== '/' && $customParent !== '.') {
            clearstatcache(true, $customParent);
            $parentStatus = @lstat($customParent);
            if (
               is_array($parentStatus) === false
               || ((int) $parentStatus['mode'] & 0170000) !== 0040000
               || ((int) $parentStatus['mode'] & 0022) !== 0
            ) {
               return false;
            }
            $customParentUID = (int) $parentStatus['uid'];
            if ($customParentUID !== 0 && $customParentUID !== $targetUID) {
               return false;
            }
            if ($customParentUID === 0) {
               $sawRoot = true;
            }
            $above = $customParent;
         }
         else {
            $above = $normalized;
         }
      }

      while ($above !== '/' && $above !== '.') {
         $above = dirname($above);
         clearstatcache(true, $above);
         $aboveStatus = @lstat($above);
         if (
            is_array($aboveStatus) === false
            || ((int) $aboveStatus['mode'] & 0170000) !== 0040000
         ) {
            return false;
         }
         $aboveMode = (int) $aboveStatus['mode'];
         if (($aboveMode & 0022) !== 0 && ($aboveMode & 01000) === 0) {
            return false;
         }
         $aboveUID = (int) $aboveStatus['uid'];
         $isHostRoot = $aboveUID === 0;
         $verifiedToRoot = false;
         if ($isHostRoot === false && $hostRootUID !== 0 && $aboveUID === $hostRootUID) {
            if ($hostRootMapped === false) {
               // ! When `$hostRootUID` is absent from `/proc/self/uid_map`, every
               //   inode reporting it is an unmapped host UID (e.g. host root).
               $isHostRoot = true;
            }
            elseif ($above === '/') {
               // ! `/` itself defined `$hostRootUID` via `lstat('/')`.
               $isHostRoot = true;
            }
            elseif (
               in_array($above, ['/tmp', '/var/tmp', '/dev/shm'], true)
               && ($aboveMode & 01000) !== 0
               && ($aboveMode & 0002) !== 0
            ) {
               // ! Sticky world-writable system temp roots: verify every strict
               //   ancestor up to `/` is a real, non-writable root/host-root dir.
               $chainValid = true;
               $tempAncestor = dirname($above);
               while (true) {
                  clearstatcache(true, $tempAncestor);
                  if (is_link($tempAncestor) === true) {
                     $chainValid = false;

                     break;
                  }
                  $tempStatus = @lstat($tempAncestor);
                  if (
                     is_array($tempStatus) === false
                     || ((int) $tempStatus['mode'] & 0170000) !== 0040000
                     || ((int) $tempStatus['mode'] & 0022) !== 0
                  ) {
                     $chainValid = false;

                     break;
                  }
                  $tempUID = (int) $tempStatus['uid'];
                  if (in_array($tempUID, [0, $hostRootUID], true) === false) {
                     $chainValid = false;

                     break;
                  }
                  if (
                     $tempUID === $hostRootUID
                     && (
                        ($hasDacOverride === true && is_writable($tempAncestor) === true)
                        || ($hasDacOverride === false && $tempAncestor !== '/')
                     )
                  ) {
                     $chainValid = false;

                     break;
                  }
                  if ($tempAncestor === '/') {
                     break;
                  }
                  $tempParent = dirname($tempAncestor);
                  if ($tempParent === $tempAncestor) {
                     $chainValid = false;

                     break;
                  }
                  $tempAncestor = $tempParent;
               }
               $isHostRoot = $chainValid;
               $verifiedToRoot = $chainValid;
            }
            elseif ($hasDacOverride && ($aboveMode & 0002) === 0) {
               // ! With CAP_DAC_OVERRIDE intact, container UID 0 cannot write
               //   unmapped host-root 0755/0555 dirs (is_writable === false),
               //   whereas mapped nobody (65534) dirs report is_writable === true.
               clearstatcache(true, $above);
               $isHostRoot = is_writable($above) === false;
            }
         }
         if ($isHostRoot === false && $aboveUID !== $targetUID) {
            return false;
         }
         if (($aboveMode & 0022) !== 0 && $isHostRoot === false) {
            return false;
         }
         if ($isHostRoot) {
            $sawRoot = true;
         }
         elseif ($sawRoot) {
            return false;
         }
         if ($above === '/' || $verifiedToRoot) {
            break;
         }
      }
      // ---

      $previousCwd = getcwd();
      if (is_string($previousCwd) === false) {
         return false;
      }

      try {
         // @ Pin the verified target directory inode before walking it (audit C6).
         //   Every ancestor handoff below GRANTS the runtime identity write
         //   access, so it must never run while this walk is still active.
         if ($this->descend($normalized) === false) {
            return false;
         }
         clearstatcache(true);
         $here = @lstat('.');
         if (
            is_array($here) === false
            || ((int) $here['mode'] & 0170000) !== 0040000
            || $here['dev'] !== $targetStatus['dev']
            || $here['ino'] !== $targetStatus['ino']
         ) {
            return false;
         }
         if ($this->walk($targetUID) === false) {
            return false;
         }

         // ---

         // @ Hand over root-owned ancestors bottom-up on each pinned inode so
         //   no multi-component pathname lookup crosses an attacker-writable dir.
         $sawRoot = false;
         foreach ($chainEntries as [$parent, $expectedDev, $expectedIno]) {
            if ($this->descend($parent) === false) {
               return false;
            }
            clearstatcache(true);
            $status = @lstat('.');
            if (
               is_array($status) === false
               || ((int) $status['mode'] & 0170000) !== 0040000
               || ((int) $status['mode'] & 0022) !== 0
               || $status['dev'] !== $expectedDev
               || $status['ino'] !== $expectedIno
            ) {
               return false;
            }
            $parentUID = (int) $status['uid'];
            if ($parentUID !== 0 && $parentUID !== $targetUID) {
               return false;
            }
            if ($parentUID !== 0) {
               if ($sawRoot) {
                  return false;
               }
               continue;
            }
            $sawRoot = true;
            if ($this->user !== null && @lchown('.', $targetUID) === false) {
               return false;
            }
            if ($this->group !== null && @lchgrp('.', $this->group) === false) {
               return false;
            }
         }

         // :
         return true;
      }
      finally {
         if (@chdir($previousCwd) === false) {
            @chdir('/');
         }
      }
   }

   /**
    * Pin the current working directory to `$path` by descending one path
    * component at a time from `/`, verifying at each step that the entry is a
    * real directory whose `dev`/`ino` and kernel-resolved `getcwd()` match.
    */
   private function descend (string $path): bool
   {
      if (str_starts_with($path, '/') === false || @chdir('/') === false) {
         return false;
      }

      $built = '';
      foreach (explode('/', ltrim($path, '/')) as $segment) {
         if ($segment === '') {
            continue;
         }
         if ($segment === '.' || $segment === '..') {
            return false;
         }

         $built .= "/{$segment}";
         clearstatcache(true);
         $before = @lstat($segment);
         if (
            is_array($before) === false
            || ((int) $before['mode'] & 0170000) !== 0040000
         ) {
            return false;
         }
         if (@chdir($segment) === false) {
            return false;
         }
         clearstatcache(true);
         $after = @lstat('.');
         if (
            is_array($after) === false
            || ((int) $after['mode'] & 0170000) !== 0040000
            || $after['dev'] !== $before['dev']
            || $after['ino'] !== $before['ino']
         ) {
            return false;
         }
         if (getcwd() !== $built) {
            return false;
         }
      }

      // :
      return $built !== '';
   }

   /**
    * Lexically normalize a POSIX path without touching the filesystem,
    * collapsing repeated `/` and `.` segments, resolving `..`, and optionally
    * tracking whether any intermediate or final prefix touched `$storage`.
    *
    * @return array{0:string,1:bool,2:bool} `[normalizedPath, sawParentTraversal, touchedStorage]`
    */
   private static function normalize (
      string $path,
      string $storage = '',
      string $storagePrefix = ''
   ): array
   {
      if ($path === '') {
         return ['', false, false];
      }

      $absolute = str_starts_with($path, '/');
      $parts = [];
      $traversed = false;
      $touchedStorage = $storage === '/' && $absolute;

      $matchesStorage = static function () use (
         &$parts,
         $absolute,
         $storage,
         $storagePrefix
      ): bool {
         if ($storage === '') {
            return false;
         }
         $current = ($absolute ? '/' : '') . implode('/', $parts);
         if ($current === '') {
            $current = $absolute ? '/' : '.';
         }

         return $current === $storage
            || str_starts_with("{$current}/", $storagePrefix);
      };

      foreach (explode('/', $path) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            $traversed = true;
            if ($touchedStorage === false && $matchesStorage()) {
               $touchedStorage = true;
            }
            if ($parts !== [] && $parts[count($parts) - 1] !== '..') {
               array_pop($parts);
            }
            elseif ($absolute === false) {
               $parts[] = '..';
            }
            if ($touchedStorage === false && $matchesStorage()) {
               $touchedStorage = true;
            }

            continue;
         }
         $parts[] = $segment;
         if ($touchedStorage === false && $matchesStorage()) {
            $touchedStorage = true;
         }
      }

      $normalized = ($absolute ? '/' : '') . implode('/', $parts);
      if ($normalized === '') {
         $normalized = $absolute ? '/' : '.';
      }
      if ($touchedStorage === false && $matchesStorage()) {
         $touchedStorage = true;
      }

      // :
      return [$normalized, $traversed, $touchedStorage];
   }

   /**
    * Resolve `$path` component by component into its canonical filesystem path,
    * authenticating every strict ancestor directory and every symlink hop as
    * trusted root/host-root. Allows absent trailing segments only from literal
    * `$path` components (never through a dangling symlink) and leaves the final
    * existing directory's owner and mode to the caller's cap checks.
    */
   private static function canonicalize (
      string $path,
      int $targetUID,
      int $hostRootUID,
      bool $hostRootMapped,
      bool $hasDacOverride
   ): null|string
   {
      if (str_starts_with($path, '/') === false) {
         return null;
      }

      clearstatcache(true, '/');
      $rootStat = @lstat('/');
      if (
         is_array($rootStat) === false
         || ((int) $rootStat['mode'] & 0170000) !== 0040000
      ) {
         return null;
      }

      $rootMode = (int) $rootStat['mode'];
      $rootIsHostRoot = $hostRootUID !== 0 && (int) $rootStat['uid'] === $hostRootUID;

      $current = '/';
      $parentMode = $rootMode;
      $parentIsHostRoot = $rootIsHostRoot;
      $inRuntimeDir = false;
      $missing = false;
      $expansions = 0;

      $queue = [];
      foreach (explode('/', ltrim($path, '/')) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         $queue[] = [$segment, false];
      }

      // @@ Walk each path segment, authenticating ancestors and symlink hops
      while ($queue !== []) {
         [$segment, $fromLink] = array_shift($queue);
         if ($segment === '..') {
            if ($missing || $inRuntimeDir) {
               return null;
            }
            $current = dirname($current);
            clearstatcache(true, $current);
            $parentStat = @lstat($current);
            if (
               is_array($parentStat) === false
               || ((int) $parentStat['mode'] & 0170000) !== 0040000
            ) {
               return null;
            }
            $parentMode = (int) $parentStat['mode'];
            $parentIsHostRoot = $hostRootUID !== 0
               && (int) $parentStat['uid'] === $hostRootUID;

            continue;
         }

         $next = $current === '/' ? "/{$segment}" : "{$current}/{$segment}";
         if ($missing) {
            if ($fromLink) {
               return null;
            }
            $current = $next;

            continue;
         }

         clearstatcache(true, $next);
         $stat = @lstat($next);
         if (is_array($stat) === false) {
            if ($fromLink) {
               return null;
            }
            $missing = true;
            $current = $next;

            continue;
         }

         $mode = (int) $stat['mode'];
         $type = $mode & 0170000;
         $uid = (int) $stat['uid'];

         // ?: Existing directory component
         if ($type === 0040000) {
            // ?: Final directory of `$path` — its owner and mode are strictly
            //    validated by `$caps` so unsafe `storage/` caps still reject
            //    instead of falling back to custom-path handling.
            if ($queue === []) {
               $current = $next;

               break;
            }

            $isSystemTempRoot = in_array($next, ['/tmp', '/var/tmp', '/dev/shm'], true)
               && ($mode & 01000) !== 0
               && ($mode & 0002) !== 0;

            $isTrustedRoot = $uid === 0;
            if ($isTrustedRoot === false && $hostRootUID !== 0 && $uid === $hostRootUID) {
               if ($hostRootMapped === false) {
                  $isTrustedRoot = true;
               }
               elseif ($isSystemTempRoot) {
                  $isTrustedRoot = true;
               }
               elseif (($mode & 0002) === 0 && $hasDacOverride && is_writable($next) === false) {
                  $isTrustedRoot = true;
               }
            }
            if ($isTrustedRoot === false) {
               if (
                  $targetUID !== 0
                  && $uid === $targetUID
                  && ($mode & 0022) === 0
               ) {
                  $inRuntimeDir = true;
               }
               else {
                  return null;
               }
            }
            elseif (($mode & 0022) !== 0 && ($mode & 01000) === 0) {
               return null;
            }

            $current = $next;
            $parentMode = $mode;
            $parentIsHostRoot = $hostRootUID !== 0 && $uid === $hostRootUID;

            continue;
         }

         // ?: Symlink component — authenticate hop and expand inline
         if ($type === 0120000) {
            if ($inRuntimeDir) {
               return null;
            }
            $isTrustedLink = $uid === 0
               || (
                  $hostRootUID !== 0
                  && $uid === $hostRootUID
                  && ($parentMode & 0022) === 0
                  && $parentIsHostRoot
               );
            if ($isTrustedLink === false) {
               return null;
            }
            if (++$expansions > 16) {
               return null;
            }
            $linkTarget = @readlink($next);
            if (is_string($linkTarget) === false) {
               return null;
            }
            if (str_starts_with($linkTarget, '/')) {
               $current = '/';
               $parentMode = $rootMode;
               $parentIsHostRoot = $rootIsHostRoot;
            }

            $linkSegments = [];
            foreach (explode('/', ltrim($linkTarget, '/')) as $linkSegment) {
               if ($linkSegment === '' || $linkSegment === '.') {
                  continue;
               }
               $linkSegments[] = [$linkSegment, true];
            }
            if ($linkSegments !== []) {
               $queue = [...$linkSegments, ...$queue];
            }

            continue;
         }

         // : Non-directory, non-symlink component
         return null;
      }

      if ($missing === false) {
         clearstatcache(true, $path);
         if (realpath($path) !== $current) {
            return null;
         }
      }

      // :
      return $current;
   }

   /**
    * Hand the currently pinned directory (`.`) to the runtime identity,
    * contents before the directory that holds them (audit C6).
    *
    * A privileged walk is only safe while the runtime identity cannot rewrite
    * the names it resolves. All operations stay strictly on `.` and single
    * child components inside the pinned directory: a directory is only ever
    * entered while it is still root-owned and root-only-writable, verified by
    * `dev`/`ino` across `chdir()`, and chowned only AFTER everything inside it.
    */
   private function walk (int $targetUID): bool
   {
      clearstatcache(true);
      $status = @lstat('.');
      if (
         is_array($status) === false
         || ((int) $status['mode'] & 0170000) !== 0040000
      ) {
         return false;
      }

      // ?: Already the runtime identity's — this subtree was handed over by an
      //    earlier boot and there is nothing left to transfer. Descending would
      //    resolve names inside a directory that identity can rewrite, which is
      //    precisely the check/use window this ordering exists to close. Refuse
      //    any foreign-owned subtree outright.
      $uid = (int) $status['uid'];
      if ($uid !== 0) {
         return $uid === $targetUID;
      }

      // ? Root-owned but group/other-writable is equally rewritable.
      if (((int) $status['mode'] & 0022) !== 0) {
         return false;
      }

      $entries = @scandir('.');
      if ($entries === false) {
         return false;
      }

      // @@ Contents first
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }

         clearstatcache(true, $entry);
         $entryStatus = @lstat($entry);
         if (is_array($entryStatus) === false) {
            return false;
         }
         $entryType = (int) $entryStatus['mode'] & 0170000;

         // ? A symlink anywhere in the managed tree makes the handoff
         //   ambiguous. Refuse the boot instead of silently skipping it.
         if ($entryType === 0120000) {
            return false;
         }

         // @ Descend before owning: walk() chowns the pinned subdirectory itself
         //   once its own contents are done, so no directory on the path being
         //   resolved is ever writable by the runtime identity.
         if ($entryType === 0040000) {
            $entryUID = (int) $entryStatus['uid'];
            if ($entryUID !== 0) {
               if ($entryUID !== $targetUID) {
                  return false;
               }

               continue;
            }
            if (((int) $entryStatus['mode'] & 0022) !== 0) {
               return false;
            }
            if (@chdir($entry) === false) {
               return false;
            }
            clearstatcache(true);
            $child = @lstat('.');
            if (
               is_array($child) === false
               || ((int) $child['mode'] & 0170000) !== 0040000
               || $child['dev'] !== $entryStatus['dev']
               || $child['ino'] !== $entryStatus['ino']
            ) {
               @chdir('..');
               return false;
            }
            $ok = $this->walk($targetUID);
            if (@chdir('..') === false) {
               return false;
            }
            if ($ok === false) {
               return false;
            }

            continue;
         }

         $entryUID = (int) $entryStatus['uid'];
         if ($entryUID !== 0 && $entryUID !== $targetUID) {
            return false;
         }
         if ($entryUID === 0) {
            if ($this->user !== null && @lchown($entry, $targetUID) === false) {
               return false;
            }
            if ($this->group !== null && @lchgrp($entry, $this->group) === false) {
               return false;
            }
         }
      }

      // ---

      // @ The pinned directory last — after this it belongs to the runtime identity.
      if ($this->user !== null && @lchown('.', $targetUID) === false) {
         return false;
      }
      if ($this->group !== null && @lchgrp('.', $this->group) === false) {
         return false;
      }

      // :
      return true;
   }

   public function instance ()
   {
      $Socket = parent::instance();

      // @ Per-worker upload-counter hygiene (audit F-10). Runs in every
      //   (re)spawned worker — both the initial fork and the SIGCHLD refork
      //   reach the worker through `$this->instance()`. Sweep temp files
      //   orphaned by a crashed worker (older than `ORPHAN_TTL`, so a live
      //   in-flight upload is untouched) and reconcile the shared counter
      //   against the bytes actually on disk, healing any reservation a dead
      //   worker stranded on the shared counter.
      //
      // ! A root worker exists when no valid non-root runtime user was
      //   configured. Do not traverse the runtime-replaceable download path
      //   with that authority. Startup already skipped its privileged sweep;
      //   worker cleanup must preserve the same fail-safe boundary (audit H2).
      if (posix_geteuid() === 0) {
         $this->Logger->log(
            critical: '@\;Worker upload orphan cleanup skipped: the worker still has root authority.@.;'
         );
         return $Socket;
      }

      Downloads::sweep(Downloads::ORPHAN_TTL);
      Downloads::reconcile();

      return $Socket;
   }

   public static function boot (Environments $Environment, string $testsDir = 'E2E'): void
   {
      switch ($Environment) {
         case Environments::Test:
            try {
               // @ Propagate Test environment to SAPI so that Request::decode()
               //   parses & strips the `X-Bootgly-Test: N` harness header on
               //   the very first request. Without this, a worker booted via
               //   start() (before SIGUSR1 `@test init` has been dispatched)
               //   would leave Environment=Production, the header would be
               //   exposed to user code, and SAPI::$testIndexHeader would
               //   stay null — Encoder_Testing would then call an
               //   uninitialized SAPI::$Handler and return 500 / 503.
               SAPI::$Environment = Environments::Test;

               self::$Encoder = new Encoder_Testing;

               if (
                  isset(SAPI::$Suite)
                  && isset(SAPI::$Tests[self::class])
               ) {
                  break;
               }

               // @ Convert namespace to path (backslash -> forward slash)
               $classPath = str_replace('\\', '/', __CLASS__);

               // * Data
               // !
               $bootstrap = BOOTGLY_ROOT_DIR . $classPath . '/tests/' . $testsDir . '/' . BOOTSTRAP_FILENAME;
               $Bootstrap = new File($bootstrap);
               // ?
               if ($Bootstrap->exists === false) {
                  throw new Exception("Test Suite file not found: \n {$bootstrap}");
               }
               // @ Reset Cache of Test case file
               if (function_exists('opcache_invalidate')) {
                  opcache_invalidate($bootstrap, true);
               }
               clearstatcache(false, $bootstrap);

               $Suite = include $Bootstrap->file;
               // ?
               if ($Suite instanceof Suite === false) {
                  throw new Exception("Test Suite instance not found: \n {$bootstrap}");
               }
               self::pretest($Suite, $testsDir);
            }
            catch (Throwable $Throwable) {
               Exceptions::report($Throwable);
            }

            break;
         default:
            self::$Encoder = new Encoder_;
      }
   }

   /**
    * @param null|string $specs Absolute spec-directory override — lets a
    *                           platform (e.g. Web) run its own E2E specs
    *                           through this server's Test mode.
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

      SAPI::$Suite = $Suite;
      SAPI::$Tests[self::class] = [];
      SAPI::$tests[self::class] = [];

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
         SAPI::$Tests[self::class][] = $test;
         SAPI::$tests[self::class][] = $case;

         // @ Expand handler queue for multi-request tests
         if ($test->requests !== []) {
            $extra = count($test->requests) - 1;
            for ($i = 0; $i < $extra; $i++) {
               SAPI::$Tests[self::class][] = $test;
            }
         }
      }

      $Suite->tests = SAPI::$tests[self::class];
      // ! No case runs until the harness starts one
      $Suite->case = 0;
   }
   /** Load one Test in an isolated local variable scope. */
   private static function load (File $File): mixed
   {
      return require $File;
   }
   protected static function test (TCP_Server_CLI $TCP_Server_CLI): bool
   {
      Display::show(Display::NONE);

      self::boot(Environments::Test);

      // @ MODE_TEST skips per-project State lock + shutdown SIGINT, so multiple
      //   test suites can run sequentially in the same master PHP process
      //   without blocking on flock() or tearing down the master on each
      //   client destruction.
      $TCP_Client_CLI = new TCP_Client_CLI(mode: TCP_Client_CLI::MODE_TEST);
      $TCP_Client_CLI->configure(new TCP_Client_CLI\Configs(
         // ? Wildcard listeners are unconnectable as-is — drive the harness
         //   through the matching loopback
         host: match ($TCP_Server_CLI->host) {
            '0.0.0.0' => '127.0.0.1',
            '[::]' => '[::1]',
            default => $TCP_Server_CLI->host ?? 'localhost',
         },
         port: $TCP_Server_CLI->port ?? 80,
      ));
      // ! Whether the harness ever reached the server — a connect failure never
      //   runs the handler below, and would otherwise read as a green suite
      $connected = false;
      $TCP_Client_CLI->on(
         TCP_Client_Events::ClientConnect,
         static function ($Socket, $Connection)
         use ($TCP_Client_CLI, &$connected) 
         {
            $connected = true;

            Display::show(Display::MESSAGE);

            // ! Suite
            $Suite = SAPI::$Suite;
            $Suite->separate($Suite->name);

            // @ Reconnection closure (for tests that close the connection)
            $closing = false;
            $reconnect = static function () use ($TCP_Client_CLI, &$Socket, &$closing): void {
               $closing = false;
               $context = stream_context_create([
                  'socket' => ['tcp_nodelay' => true]
               ]);
               $newSocket = @stream_socket_client(
                  "tcp://{$TCP_Client_CLI->host}:{$TCP_Client_CLI->port}",
                  $errno,
                  $errstr,
                  timeout: 5,
                  context: $context
               );
               if ($newSocket !== false) {
                  stream_set_blocking($newSocket, false);
                  $Socket = $newSocket;
               }
            };
            // @ Detect whether a response will leave the server-side socket
            //   closed or lingering: `Connection: close` in the header block,
            //   bare 4xx/5xx parser rejections (`reject()` omits `Connection:
            //   close` and calls `linger()`), HTTP/1.0 without keep-alive, or
            //   an empty answer.
            $willClose = static function (string $response): bool {
               if ($response === '') {
                  return true;
               }
               // ? Skip leading 1xx interim blocks (100 Continue, 103 Early Hints)
               //   so the final response header block decides connection persistence.
               $offset = 0;
               while (true) {
                  $headerEnd = strpos($response, "\r\n\r\n", $offset);
                  $head = $headerEnd === false
                     ? substr($response, $offset)
                     : substr($response, $offset, $headerEnd + 2 - $offset);
                  if ($headerEnd === false || preg_match('/^HTTP\/\d\.\d 1\d\d\b/', $head) !== 1) {
                     break;
                  }
                  $next = $headerEnd + 4;
                  if ($next >= strlen($response) || str_starts_with(substr($response, $next, 5), 'HTTP/') === false) {
                     break;
                  }
                  $offset = $next;
               }
               if (preg_match('/\r\nConnection:[^\r\n]*\bclose\b/i', $head) === 1) {
                  return true;
               }
               if (
                  preg_match('/^HTTP\/\d\.\d [45]\d\d\b/', $head) === 1
                  && preg_match('/\r\n(?:Content-Length|Transfer-Encoding):/i', $head) !== 1
               ) {
                  return true;
               }
               if (
                  str_starts_with($head, 'HTTP/1.0 ')
                  && preg_match('/\r\nConnection:[^\r\n]*\bkeep-alive\b/i', $head) !== 1
               ) {
                  return true;
               }

               return false;
            };

            // @ Inject `X-Bootgly-Test: N` into the first HTTP request of a
            //   raw byte payload. Used for index-based handler dispatch (see
            //   `Server::boot($testIndex)` and `Encoder_Testing::encode()`).
            //   Leaves payloads that don't start with an HTTP request-line
            //   (pipelined/smuggled bytes, non-HTTP fuzz) untouched.
            $injectTestIndex = static function (string $bytes, int $testIndex): string {
               // Find the end of the request-line (first CRLF).
               $EOL = strpos($bytes, "\r\n");
               if ($EOL === false) {
                  return $bytes;
               }
               // Heuristic: only inject if the request-line looks like
               //   `METHOD SP request-target SP HTTP/x.y`.
               $requestLine = substr($bytes, 0, $EOL);
               if (! preg_match('#^[A-Z]+ \S+ HTTP/\d\.\d$#', $requestLine)) {
                  return $bytes;
               }
               return substr($bytes, 0, $EOL + 2)
                  . "X-Bootgly-Test: {$testIndex}\r\n"
                  . substr($bytes, $EOL + 2);
            };
            // ! Optional per-read timeout override for harness self-tests (default: 2 s)
            $readTimeout = 2;
            $configured = getenv('BOOTGLY_TEST_HARNESS_TIMEOUT');
            if ($configured !== false && is_numeric($configured)) {
               $parsed = (float) $configured;
               if (is_finite($parsed) && $parsed > 0) {
                  $readTimeout = $parsed;
               }
            }
            $probeTimeout = min(2.0, max(0.2, (float) $readTimeout));
            $probeTotalUs = (int) round($probeTimeout * 1_000_000);
            $probeSeconds = intdiv($probeTotalUs, 1_000_000);
            $probeMicroseconds = $probeTotalUs % 1_000_000;

            // @ Complete a response whose body exceeded one socket read: when
            //   the headers advertise a Content-Length bigger than the bytes
            //   already received, keep reading exactly the missing remainder
            //   (large bodies — e.g. the built-in debug page — span several
            //   TCP reads).
            $completeBody = static function (string $input, string $request = '') use ($Connection, &$Socket, $readTimeout): string {
               // ? HEAD responses carry Content-Length without a body (RFC 9110 §9.3.2)
               if (strncmp($request, 'HEAD ', 5) === 0) {
                  return $input;
               }
               // ? Only whole-header responses with a known body length
               $headerEnd = strpos($input, "\r\n\r\n");
               if ($headerEnd === false) {
                  return $input;
               }
               // ? Bodiless statuses (1xx/204/304) may still advertise a length
               if (preg_match('#^HTTP/\d\.\d (?:1\d\d|204|304) #', $input) === 1) {
                  return $input;
               }
               if (preg_match('#\r\nContent-Length: (\d+)\r\n#', substr($input, 0, $headerEnd + 2), $matches) !== 1) {
                  return $input;
               }

               $missing = ((int) $matches[1]) - (strlen($input) - $headerEnd - 4);
               if ($missing <= 0) {
                  return $input;
               }

               // @ Read exactly the missing remainder
               if ($Connection->reading($Socket, $missing, $readTimeout)) {
                  $input .= $Connection->input;
               }
               else {
                  // ! A premature EOF mid-body leaves `$Connection->expired`
                  //   false after `Packages::receive()` breaks on `@feof()`:
                  //   flag it so a truncated response never passes as complete.
                  $Connection->expired = true;
               }

               return $input;
            };

            // @ Describe a Throwable a request closure raised, like a crashed case
            $describe = static function (Throwable $Throwable): string {
               $origin = $Throwable::class;

               return "{$origin}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}";
            };

            // @@ Iterate Test Cases
            // ! Every case runs and is recorded: the runner owns the stop
            //   (`--fail-fast` exits inside `fail()`). Dispatch is index-based
            //   (`X-Bootgly-Test`), so a failed case never shifts a later one —
            //   but its connection may still carry a late response or a
            //   half-written request, so every failure reconnects. Only a server
            //   that cannot take a write ends the loop; the cases after it are
            //   settled as not reached by `summarize()`.
            // !
            $testFiles = SAPI::$tests[self::class] ?? [];
            $specIndex = 0;
            // ! Consecutive cases that timed out without the server answering
            //   in between. A timeout alone is not a hung server — a case may
            //   hold its request open on purpose — so after `$limit` of them a
            //   liveness probe decides: any HTTP answer on a fresh connection
            //   means the server is alive and the run goes on; silence means
            //   every later case would only wait out the same timeout.
            $timeouts = 0;
            $limit = 3;
            $unresponsive = "the server stopped answering ({$limit} consecutive timeouts and an unanswered liveness probe): the run stops here";
            // @ Probe liveness with a request the parser rejects before any
            //   handler runs — no spec state is touched
            $alive = static function () use ($TCP_Client_CLI, $probeTimeout, $probeSeconds, $probeMicroseconds): bool {
               $Probe = @stream_socket_client("tcp://{$TCP_Client_CLI->host}:{$TCP_Client_CLI->port}", $errno, $error, $probeTimeout);
               if ($Probe === false) {
                  return false;
               }
               stream_set_timeout($Probe, $probeSeconds, $probeMicroseconds);
               @fwrite($Probe, "BOOTGLY-PROBE\r\n\r\n");
               $answer = @fread($Probe, 16);
               @fclose($Probe);

               return is_string($answer) && str_starts_with($answer, 'HTTP/');
            };
            foreach ($testFiles as $index => $value) {
               // @ Reset connection state from previous test — both signals a
               //   dead peer leaves behind: `expired` (the unsized fast lane read
               //   '') and `peerEOF` (the sized read hit EOF and `fail()` closed)
               $Connection->expired = false;
               $Connection->Connection->peerEOF = false;
               $Connection->input = '';

               // @ Detect dead/stale connection from previous test's reject/close
               //   without burning a 10ms wait per healthy case: reconnect upfront
               //   when the previous response signalled close/reject, and do a
               //   non-blocking poll otherwise (a late EOF is caught at once by
               //   `Packages::receive()` and retried below).
               if ($closing) {
                  $reconnect();
               }
               else {
                  $r = [$Socket]; $w = [];
                  $ready = Selector::poll($r, $w, 0, 0);
                  if (@feof($Socket) || (is_int($ready) && $ready > 0)) {
                     // @@ Drain stale data from socket buffer
                     while (@fread($Socket, 65535) !== '' && !@feof($Socket)) {}
                     // @ Reconnect with fresh socket
                     $reconnect();
                  }
               }

               /** @var Test|null $test */
               $test = SAPI::$Tests[self::class][$specIndex] ?? null;

               if ($test instanceof Test) {
                  $test->index(case: $test->case ?? ((int) $index + 1), file: $test->file ?? $value);
               }
               // @ Init Test
               $Suite->case = $test->case ?? ((int) $index + 1);

               // ? Not a live spec, or declared skipped — recorded once, and the
               //   dispatch slots stay aligned (a multi-request spec holds one
               //   slot per request)
               if (($test instanceof E2ETest) === false || $test->skip === true) {
                  $Suite->skip(file: $value);
                  $specIndex += $test instanceof E2ETest ? max(1, count($test->requests)) : 1;
                  continue;
               }

               $Test = $Suite->test($test);
               if ($Test === null) {
                  $specIndex++;
                  continue;
               }

               // @ Fixture lifecycle — early prepare() so request: closure can
               //   read seeded state. Idempotent: base Tester::pretest() will
               //   call prepare() again later as a no-op.
               $test->Fixture?->prepare();

               // @ Multi-request test
               if ($test->requests !== []) {
                  $responses = [];
                  $failure = null;
                  $unreachable = false;
                  $expired = false;

                  foreach ($test->requests as $reqIndex => $requestClosure) {
                     $ordinal = $reqIndex + 1;
                     // ! Server
                     $responseLength = $test->responseLengths[$reqIndex] ?? null;
                     // ! Client
                     // ? Request
                     try {
                        $requestArguments = ["{$TCP_Client_CLI->host}:{$TCP_Client_CLI->port}", $specIndex + $reqIndex];
                        $requestArguments = self::inject($requestArguments, $requestClosure, $test->Fixture);

                        $requestData = $requestClosure(...$requestArguments);
                     }
                     catch (Throwable $Throwable) {
                        $failure = "request #{$ordinal}: {$describe($Throwable)}";
                        break;
                     }
                     // @ Inject handler-dispatch header (index-based).
                     $requestData = $injectTestIndex($requestData, $specIndex + $reqIndex);
                     $requestLength = strlen($requestData);
                     if ($reqIndex > 0 && $closing) {
                        $reconnect();
                     }
                     // @ Send Request to Server
                     $Connection->output = $requestData;
                     if ( ! $Connection->writing($Socket, $requestLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                        // @ Reconnect and retry
                        $reconnect();
                        if ( ! $Connection->writing($Socket, $requestLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                           $failure = "server unreachable: request #{$ordinal} could not be written after a reconnect";
                           $unreachable = true;
                           break;
                        }
                     }
                     // ? Response
                     $timeout = $readTimeout;
                     $input = '';
                     // @ Get Response from Server
                     if ( $Connection->reading($Socket, $responseLength, $timeout) ) {
                        $input = $completeBody($Connection->input, $requestData);
                     }
                     // @ Reconnect and retry if response is empty (half-closed
                     //   connection). A sized read never sets `expired`: on a
                     //   peer RST it lands in `fail()`, which flags `peerEOF`
                     //   and returns TRUE — so without that signal here the
                     //   retry was unreachable and a close landing after the
                     //   stale-socket window failed the next case (~1 in 26).
                     //   PHPStan keeps the per-case reset values across the
                     //   `reading()` call, hence the ignores — not dead code.
                     if ($input === '' && ($Connection->expired || $Connection->Connection->peerEOF)) { // @phpstan-ignore identical.alwaysTrue, booleanOr.leftAlwaysFalse, booleanOr.rightAlwaysFalse, booleanAnd.alwaysFalse
                        $reconnect();
                        $Connection->expired = false;
                        $Connection->Connection->peerEOF = false;
                        $Connection->output = $requestData;
                        if ($Connection->writing($Socket, $requestLength)) {
                           if ($Connection->reading($Socket, $responseLength, $timeout)) {
                              $input = $completeBody($Connection->input, $requestData);
                           }
                        }
                     }

                     if ($Connection->expired) { // @phpstan-ignore if.alwaysFalse
                        $failure = "request #{$ordinal}: the connection expired before a complete response ({$timeout} s)";
                        $expired = true;
                        break;
                     }
                     if ($input === '' && $Connection->Connection->peerEOF) { // @phpstan-ignore identical.alwaysTrue, booleanAnd.rightAlwaysFalse
                        $failure = "request #{$ordinal}: the connection closed before a response after a reconnect";
                        break;
                     }

                     $closing = $willClose($input);
                     $responses[] = $input;
                  }

                  $specIndex += count($test->requests);

                  if ($failure !== null) {
                     $test->Fixture?->dispose();

                     // ? The counter moves only with the server: a timeout
                     //   adds one, an answer resets it, a request that never
                     //   reached the server leaves it (PHPStan keeps the
                     //   per-case reset across `reading()`)
                     if ($expired) { // @phpstan-ignore if.alwaysFalse
                        $timeouts++;
                     }
                     else if ($responses !== []) {
                        $timeouts = 0;
                     }
                     $stopped = $timeouts >= $limit && $alive() === false;
                     if ($timeouts >= $limit) {
                        $timeouts = 0;
                     }
                     if ($stopped) {
                        $failure .= "; {$unresponsive}";
                     }

                     $Test->fail($failure);
                     // ? A server that cannot take a write — or that stopped
                     //   answering — serves no later case
                     if ($unreachable || $stopped || Suite::$exitOnFailure) {
                        break;
                     }
                     $reconnect();

                     continue;
                  }

                  // @ Execute Test
                  $Test->test($responses);
                  // @ Output Test result
                  if ($Test->passed) {
                     $timeouts = 0;
                     $Test->pass();
                  }
                  else {
                     $timeouts = 0;
                     $Test->fail();
                     if (Suite::$exitOnFailure) {
                        break;
                     }
                     $reconnect();
                  }

                  continue;
               }

               // @ Single-request test (existing behavior)
               $specIndex++;

               // ! Server
               $responseLength = $test->responseLength;
               // ! Client
               // ? Request
               $request = $test->request;
               try {
                  if ($request !== null) {
                     $requestArguments = ["{$TCP_Client_CLI->host}:{$TCP_Client_CLI->port}", $specIndex - 1];
                     $requestArguments = self::inject($requestArguments, $request, $test->Fixture);

                     $requestResult = $request(...$requestArguments);
                  }
                  else {
                     $requestResult = '';
                  }
               }
               catch (Throwable $Throwable) {
                  $test->Fixture?->dispose();

                  $Test->fail("request: {$describe($Throwable)}");
                  if (Suite::$exitOnFailure) {
                     break;
                  }
                  $reconnect();

                  continue;
               }

               // @ Generator: yield chunks with delay for server event loop
               if ($requestResult instanceof Generator) {
                  // ! Generator chunks cannot be rewound for a peerEOF retry:
                  //   give a lingering server FIN a 5ms window to surface on the
                  //   rare chunked cases so chunk #1 never writes to a closing peer.
                  $r = [$Socket]; $w = [];
                  $ready = Selector::poll($r, $w, 0, 5000);
                  if (@feof($Socket) || (is_int($ready) && $ready > 0)) {
                     while (@fread($Socket, 65535) !== '' && !@feof($Socket)) {}
                     $reconnect();
                  }
                  $injected = false;
                  $failure = null;
                  $unreachable = false;
                  try {
                     foreach ($requestResult as $chunk) {
                        /** @var string $chunk */
                        if (! $injected) {
                           $chunk = $injectTestIndex($chunk, $specIndex - 1);
                           $injected = true;
                        }
                        $chunkLength = strlen($chunk);
                        $Connection->output = $chunk;
                        if ( ! $Connection->writing($Socket, $chunkLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                           $reconnect();
                           if ( ! $Connection->writing($Socket, $chunkLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                              $failure = 'server unreachable: a request chunk could not be written after a reconnect';
                              $unreachable = true;
                              break;
                           }
                        }
                        usleep(10000); // 10ms for server event loop to process
                     }
                  }
                  catch (Throwable $Throwable) {
                     $failure = "request: {$describe($Throwable)}";
                  }

                  if ($failure !== null) {
                     $test->Fixture?->dispose();

                     $Test->fail($failure);
                     if ($unreachable || Suite::$exitOnFailure) {
                        break;
                     }
                     $reconnect();

                     continue;
                  }

                  // ? Response
                  $timeout = $readTimeout;
                  $input = '';
                  if ( $Connection->reading($Socket, $responseLength, $timeout) ) {
                     $input = $completeBody($Connection->input);
                  }
                  $closing = $willClose($input);

                  // @ Execute Test
                  $Test->test($input);
                  /** @var bool $expired PHPStan keeps the per-case reset across `reading()` */
                  $expired = $Connection->expired;
                  if ($expired === false && $Test->passed) {
                     $timeouts = 0;
                     $Test->pass();
                  }
                  else {
                     $stopped = false;
                     $message = null;
                     if ($expired) {
                        $timeouts++;
                        $message = "the connection expired before a complete response ({$timeout} s)";
                        if ($timeouts >= $limit) {
                           $timeouts = 0;
                           $stopped = $alive() === false;
                           if ($stopped) {
                              $message .= "; {$unresponsive}";
                           }
                        }
                     }
                     else {
                        $timeouts = 0;
                     }

                     $Test->fail($message);
                     if ($stopped || Suite::$exitOnFailure) {
                        break;
                     }
                     $reconnect();
                  }

                  continue;
               }

               $requestData = $requestResult;
               // @ Inject handler-dispatch header (index-based).
               //   `$specIndex` was pre-incremented above for single-request
               //   tests, so the correct slot is `$specIndex - 1`.
               $requestData = $injectTestIndex($requestData, $specIndex - 1);
               $requestLength = strlen($requestData);
               // @ Send Request to Server
               $Connection->output = $requestData;
               if ( ! $Connection->writing($Socket, $requestLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                  // @ Reconnect and retry
                  $reconnect();
                  if ( ! $Connection->writing($Socket, $requestLength) ) { // @phpstan-ignore booleanNot.alwaysTrue
                     $test->Fixture?->dispose();

                     // ? A server that cannot take a write serves no later case
                     $Test->fail('server unreachable: the request could not be written after a reconnect');
                     break;
                  }
               }
               // ? Response
               $timeout = $readTimeout;
               $input = '';
               // @ Get Response from Server
               if ( $Connection->reading($Socket, $responseLength, $timeout) ) {
                  $input = $completeBody($Connection->input, $requestData);
               }
               // @ Reconnect and retry if response is empty (half-closed
               //   connection) — `peerEOF` is the signal a sized read leaves
               //   behind on a peer RST; `expired` alone was unreachable here
               //   (PHPStan keeps the reset values across `reading()`)
               if ($input === '' && ($Connection->expired || $Connection->Connection->peerEOF)) { // @phpstan-ignore booleanOr.leftAlwaysFalse, booleanOr.rightAlwaysFalse, booleanAnd.alwaysFalse
                  $reconnect();
                  $Connection->expired = false;
                  $Connection->Connection->peerEOF = false;
                  $Connection->output = $requestData;
                  if ($Connection->writing($Socket, $requestLength)) {
                     if ($Connection->reading($Socket, $responseLength, $timeout)) {
                        $input = $completeBody($Connection->input, $requestData);
                     }
                  }
               }

               // @ Execute Test
               $closing = $willClose($input);
               $Test->test($input);
               /** @var bool $expired PHPStan keeps the per-case reset across `reading()` */
               $expired = $Connection->expired;
               // @ Output Test result
               if ($expired === false && $Test->passed) {
                  $timeouts = 0;
                  $Test->pass();
               }
               else {
                  $stopped = false;
                  $message = null;
                  if ($expired) {
                     $timeouts++;
                     $message = "the connection expired before a complete response ({$timeout} s)";
                     if ($timeouts >= $limit) {
                        $timeouts = 0;
                        $stopped = $alive() === false;
                        if ($stopped) {
                           $message .= "; {$unresponsive}";
                        }
                     }
                  }
                  else {
                     $timeouts = 0;
                  }

                  $Test->fail($message);
                  if ($stopped || Suite::$exitOnFailure) {
                     break;
                  }
                  $reconnect();
               }
            }

            $Suite->summarize();

            // @ Reset CLI Logger
            Display::show(Display::MESSAGE);

            // @ Destroy Client Event Loop
            $TCP_Client_CLI->Event->destroy();
         }
      );
      $TCP_Client_CLI->start();

      // ? The harness never connected — no case ran; fail loudly
      if ($connected === false) { // @phpstan-ignore identical.alwaysTrue
         Display::show(Display::MESSAGE);

         SAPI::$Suite->abort(new RuntimeException(
            "E2E harness never connected to {$TCP_Client_CLI->host}:{$TCP_Client_CLI->port}: no case ran."
         ));

         return false;
      }

      return true;
   }
   private static function check (null|ReflectionType $Type, Fixture $Fixture): bool
   {
      if ($Type === null) {
         return true;
      }

      if ($Type instanceof ReflectionUnionType) {
         foreach ($Type->getTypes() as $Inner) {
            if (self::check($Inner, $Fixture)) {
               return true;
            }
         }

         return false;
      }

      if ($Type instanceof ReflectionIntersectionType) {
         foreach ($Type->getTypes() as $Inner) {
            if (self::check($Inner, $Fixture) === false) {
               return false;
            }
         }

         return true;
      }

      if ($Type instanceof ReflectionNamedType) {
         $name = $Type->getName();
         if ($name === 'mixed' || $name === 'object') {
            return true;
         }
         if ($Type->isBuiltin()) {
            return false;
         }

         return is_a($Fixture, $name);
      }

      return false;
   }
   /**
    * @param array<int,mixed> $arguments
    *
    * @return array<int,mixed>
    */
   private static function inject (array $arguments, Closure $Closure, null|Fixture $Fixture): array
   {
      $arguments = array_values($arguments);

      if ($Fixture === null) {
         return $arguments;
      }

      $Function = new ReflectionFunction($Closure);
      $parameters = $Function->getParameters();
      $Parameter = $parameters[count($arguments)] ?? null;

      if ($Parameter === null) {
         foreach ($parameters as $Candidate) {
            if ($Candidate->isVariadic()) {
               $Parameter = $Candidate;
               break;
            }
         }
      }

      if ($Parameter === null) {
         return $arguments;
      }

      if (self::check($Parameter->getType(), $Fixture) === false) {
         return $arguments;
      }

      $arguments[] = $Fixture;

      return $arguments;
   }
}
