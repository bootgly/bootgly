<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces;


use const AF_UNIX;
use const BOOTGLY_ENVIRONMENT;
use const LOCK_EX;
use const LOCK_NB;
use const P_PID;
use const PCNTL_EPERM;
use const PHP_BINARY;
use const PHP_SAPI;
use const SCM_RIGHTS;
use const SIG_BLOCK;
use const SIG_DFL;
use const SIG_IGN;
use const SIG_SETMASK;
use const SIGALRM;
use const SIGCHLD;
use const SIGCONT;
use const SIGHUP;
use const SIGINT;
use const SIGIO;
use const SIGIOT;
use const SIGKILL;
use const SIGPIPE;
use const SIGQUIT;
use const SIGTERM;
use const SIGTSTP;
use const SIGURG;
use const SIGUSR1;
use const SIGUSR2;
use const SIGWINCH;
use const SO_KEEPALIVE;
use const SO_TYPE;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STDERR;
use const STDIN;
use const STDOUT;
use const STREAM_CLIENT_CONNECT;
use const STREAM_CRYPTO_METHOD_TLS_CLIENT;
use const STREAM_CRYPTO_METHOD_TLS_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_DGRAM;
use const STREAM_SOCK_STREAM;
use const TCP_NODELAY;
use const WEXITED;
use const WNOHANG;
use const WNOWAIT;
use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_pad;
use function array_slice;
use function array_values;
use function basename;
use function bin2hex;
use function chdir;
use function chmod;
use function constant;
use function count;
use function defined;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_get_contents;
use function fopen;
use function fread;
use function fsync;
use function function_exists;
use function fwrite;
use function get_included_files;
use function getcwd;
use function getenv;
use function getmypid;
use function glob;
use function hash;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function ini_parse_quantity;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_numeric;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function lstat;
use function max;
use function memory_get_usage;
use function method_exists;
use function microtime;
use function min;
use function mkdir;
use function net_get_interfaces;
use function openssl_x509_check_private_key;
use function openssl_x509_fingerprint;
use function pcntl_async_signals;
use function pcntl_exec;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_sigprocmask;
use function pcntl_strerror;
use function pcntl_waitid;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_get_last_error;
use function posix_getgrnam;
use function posix_getpid;
use function posix_getppid;
use function posix_getpwnam;
use function posix_getuid;
use function posix_initgroups;
use function posix_kill;
use function posix_setgid;
use function posix_setsid;
use function posix_setuid;
use function preg_match;
use function putenv;
use function random_bytes;
use function random_int;
use function range;
use function register_shutdown_function;
use function restore_error_handler;
use function rmdir;
use function round;
use function rtrim;
use function scandir;
use function socket_cmsg_space;
use function socket_create_pair;
use function socket_export_stream;
use function socket_get_option;
use function socket_import_stream;
use function socket_recvmsg;
use function socket_sendmsg;
use function socket_set_option;
use function str_contains;
use function stream_context_create;
use function stream_context_get_options;
use function stream_context_set_options;
use function stream_isatty;
use function stream_select;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function time;
use function umask;
use function unlink;
use function usleep;
use ArgumentCountError;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Socket;
use Throwable;
use WeakMap;

use const Bootgly\CLI;
use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Debugging\Shutdown;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\IO\IPC\Pipe as IPCPipe;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\Pipe as PipeHandler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metric;
use Bootgly\ACI\Observability\Probes\Lag;
use Bootgly\ACI\Observability\Probes\Transport;
use Bootgly\ACI\Process;
use Bootgly\ACI\Process\Events as Worker;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Endpoints\Server\Status;
use Bootgly\API\Environment;
use Bootgly\API\Environment\Container;
use Bootgly\API\Environments;
use Bootgly\API\Projects;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\CLI\Terminal;
use Bootgly\CLI\Terminal\Screen;
use Bootgly\CLI\UI\Components\Logs as LogsViewer;
use Bootgly\WPI\Endpoints\Configurable;
use Bootgly\WPI\Endpoints\Demotable;
use Bootgly\WPI\Endpoints\Servers;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Reporter;
use Bootgly\WPI\Endpoints\Servers\Resident;
use Bootgly\WPI\Event;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Commands;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Tap;


class TCP_Server_CLI implements Servers
{
   use Configurable;
   use Demotable;
   use Redactable;

   // # Configs
   /** The Configs carrying the socket — host, port and workers. */
   protected const string TRANSPORT = Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [Configs::class];
   // # Storage
   /**
    * @var array<string,int> The directories under the storage root this node's
    *      workers cannot do without (name => creation mode; `{uid}` is the
    *      runtime uid). On a root launch with a runtime `user` they are
    *      prepared before the fork, or the launch is refused. Every node's
    *      workers also get their own cache tree, `cache-<uid>` (compiled
    *      templates, default File caches — see `Cache\Config::locate()`), on
    *      the same terms but softly: without it they cache in a private
    *      temporary directory.
    */
   protected const array DIRECTORIES = [];
   // ! How long a master that just demoted waits for its workers to demote
   //   too: until then it cannot signal them. Microseconds.
   private const int DEMOTION_TIMEOUT = 5_000_000;

   private const string RELOAD_HANDOFF_PATH = 'BOOTGLY_RELOAD_HANDOFF_PATH';
   private const string RELOAD_HANDOFF_TOKEN = 'BOOTGLY_RELOAD_HANDOFF_TOKEN';
   private const string RELOAD_HANDOFF_PID = 'BOOTGLY_RELOAD_HANDOFF_PID';
   // Linux caps one SCM_RIGHTS control message at 253 descriptors. Keep room
   // for node-owned listeners (for example Auto-TLS' HTTP-01 gate).
   private const int RELOAD_HANDOFF_MAX_RESOURCES = 240;
   // Bound each Monitor turn so continuous logging cannot starve signals,
   // worker supervision, input handling or redraws.
   private const int LOG_DRAIN_FRAMES = 16;
   // A slot whose workers die before entering their event loop REVIVE_BURST
   // times in a row is a crash loop (a boot that always fails): it is
   // reforked after REVIVE_DELAY, doubled per further death, capped at
   // REVIVE_CAP — not once per boot time. Delays in nanoseconds.
   private const int REVIVE_BURST = 3;
   private const int REVIVE_DELAY = 500_000_000;
   private const int REVIVE_CAP = 5_000_000_000;
   // # Recycling
   /**
    * Exit status of a worker that recycled (`maxRequests` or `maxMemory`).
    * Its replacement was forked when the recycle began (the worker announced
    * it on its beacon), so the master only reaps it and logs the recycle. An
    * exit 75 the beacon never announced — at boot, from a handler — is a
    * crash like any other. 75 is `EX_TEMPFAIL`: done for now, retry.
    */
   public const int RECYCLE = 75;
   /**
    * What one dispatch of this node is, toward `maxRequests`: `'connection'`
    * — every accepted connection counts, by the transport itself — or a unit
    * the node counts on its own through `count()` (HTTP: `'request'`).
    */
   public const string DISPATCH = 'connection';
   // Every signal the master handles. One list: `start()` installs it and
   // `interacting()` re-installs it (Monitor's raw Input replaces some).
   private const array SIGNALS = [
      SIGALRM,  // Timer
      SIGUSR1,  // Custom command
      SIGURG,   // Node-specific out-of-band wake-up (Auto-TLS)
      SIGHUP,   // stop
      SIGINT,   // stop (CTRL + C)
      SIGQUIT,  // stop
      SIGTERM,  // stop
      SIGTSTP,  // pause (CTRL + Z)
      SIGCONT,  // resume
      SIGUSR2,  // reload
      SIGCHLD,  // recover
      SIGIOT,   // connection info
      SIGIO,    // connection stats
   ];

   // * Config
   // # Mode
   public Modes $Mode;
   // # Verbosity

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class, global: true);
         }

         return $this->Logger;
      }
   }

   protected null|string $domain;
   protected null|string $host;
   protected null|int $port;
   protected int $workers;
   /** @var array<string,mixed> */
   #[Secret(['passphrase'])]
   protected null|array $secure; // Secure SSL/TLS Stream Context
   protected null|string $user = null;
   protected null|string $group = null;

   // # SAPI
   public static null|string $Application = null;
   public static null|Decoder $Decoder = null;
   public static null|Encoder $Encoder = null;
   // # Application protocols (TLS-ALPN)
   //   ALPN token → per-connection installer, invoked by
   //   `Connection::handshake()` with the negotiated Connection. Registered
   //   by nodes (e.g. HTTP_Server_CLI maps 'h2' to its HTTP/2 decoder) —
   //   the transport layer never names higher-layer entities.
   /** @var array<string, Closure> */
   public static array $Protocols = [];
   // # Backpressure (async write state machine)
   //   Maximum memory one connection-level retention domain may keep, at
   //   allocator footprint (`Buffers::weigh()` of each held string).
   //   Enforced independently by the transport writer and by aggregate
   //   HTTP/2 protocol state (decoded heads + response tails). 12 MiB of
   //   footprint is what 4 MiB of output could already cost: `weigh()`
   //   charges a held string up to about 3 times its length.
   public static int $maxPendingBytes = 12582912; // 12 MiB
   //   Worker memory budget: the bytes every retention owner in one worker
   //   may hold between callbacks, charged at their allocator footprint
   //   (`Buffers::weigh()` of each held string). It covers TCP pending
   //   output/receive carry, protocol-level output backlogs, unfinished
   //   request bodies and WebSocket messages (at most half, `Shares::Inbound`)
   //   and the route cache (at most a quarter, `Shares::Resident`). `start()`
   //   lowers it to half of `memory_limit` (with a warning) when it would not
   //   fit. A zero value rejects every new retained byte; already-held bytes
   //   can always drain or be released.
   public static int $maxWorkerPendingBytes = 67108864; // 64 MiB
   //   Exact worker-local retained-byte diagnostic, maintained by Buffers.
   //   Configuration must use maxWorkerPendingBytes, never this counter.
   public static int $pendingBytes = 0;
   //   Elapsed-time budget (seconds) a deferred write may remain stalled
   //   before a generation-bound monotonic timer closes the connection.
   //   Replaces the previous synchronous `stream_select(..., 200_000)` retry.
   public static int $maxWriteWallTime = 30;
   // # Connection-exhaustion caps (audit F-2)
   //   Maximum simultaneously-admitted connections per worker, including
   //   pending TLS peers. New connections accepted past this ceiling are
   //   immediately shed (accepted then closed) to bound FD/memory under a
   //   connection-flood DoS. 0 =
   //   unlimited. Evaluated once per accept — never on the per-request hot
   //   path — so it does not affect throughput on established connections.
   public static int $maxConnections = 10000;
   //   Maximum simultaneously-established connections from a single peer IP.
   //   Opt-in (0 = unlimited) because reverse-proxy deployments collapse every
   //   client onto one source IP; enable it only when the peer IP is the real
   //   client. When > 0, accepts past it are shed.
   public static int $maxConnectionsPerIP = 0;
   //   Selector entries each worker keeps free for its own dependency I/O — the
   //   Fibers of deferred responses awaiting their DB/KV pools, the embedded
   //   HTTP client, notifiers — by shedding clients earlier. The selector
   //   admits 1000 entries per table (`Select::CAPACITY`) and client sockets
   //   share them: without a reserve, an idle-connection flood leaves every
   //   dependency wait refused. The listener takes one of these entries (a
   //   WebSocket relay one more), so size it to at least the sum of the
   //   `pool.max` of the worker's resources plus those; 0 disables it.
   public static int $headroom = 32;
   // # Idle connections
   //   Seconds an established connection may stay silent — no completed write
   //   since the previous supervisor tick and no pending work retained on it
   //   (see Ownership) — before the worker closes it. Whole seconds: the
   //   supervisor runs once a second — the worker's sweep on the event loop's
   //   recurring timers, or the static Timer's SIGALRM wheel on a loop
   //   without them — and checks each connection every N seconds, so a reap
   //   lands between N and N+1 seconds after the check that last saw
   //   activity. 0 disables it.
   public static int $connectionIdleTimeout = 15;
   // # TLS admission
   //   Absolute wall-time budget for a nonblocking TLS handshake. The
   //   Connection converts it to a monotonic deadline when the peer is
   //   accepted, so wall-clock adjustments cannot extend the negotiation.
   public static float $handshakeTimeout = 10.0;
   //   Maximum TLS handshakes that may be pending concurrently per worker.
   //   This is intentionally lower than the general connection ceiling:
   //   an unauthenticated peer must not reserve the full connection pool by
   //   opening sockets without sending a ClientHello. 0 does not disable the
   //   bound; Connection admission clamps it to one as a fail-closed policy.
   public static int $maxPendingHandshakes = 256;
   // # Reload — graceful drain budget (seconds) each worker gets to finish its
   //   in-flight connections before the master force-kills it during a reload.
   public static int $drainTimeout = 30;
   // # Recycling — set by the transport Configs (`maxRequests`, `jitter`,
   //   `maxMemory`). A worker past its dispatch limit (drawn once per worker
   //   within ±jitter of maxRequests) or past maxMemory bytes tells the
   //   master, which forks its replacement at once; it stops accepting,
   //   drains like a reload and exits with `RECYCLE`. A slot keeps one
   //   draining worker at most: a replacement past a limit while its slot's
   //   previous worker still drains serves on until that one is gone (the
   //   master's go). 0 keeps each trigger off.
   public static int $maxRequests = 0;
   public static float $jitter = 0.1;
   public static int $maxMemory = 0;
   // # Collectors — set by the transport Configs (`collectors`). On, each
   //   worker registers the transport and loop-lag probes on the
   //   observability registry when it boots (`observe()`); off, nothing
   //   is built and the hot paths gain no branch.
   public static bool $collectors = false;
   /** @var null|WeakMap<Metric,true> The instruments this process's probes registered — removed from the registry when a later boot arms its own. */
   private static null|WeakMap $Probed = null;
   /** @var null|WeakMap<Repeating,Lag> The loop-lag probe armed on each loop — cancelled when a later boot arms its own there. */
   private static null|WeakMap $Lags = null;
   /** @var array<string,true> */
   protected array $Events = [];
   // # Hooks — server lifecycle callbacks, set by the node `on()` overrides.
   /** Launch banner hook — fired on the process that owns the terminal (the launcher on Daemon mode) */
   protected null|Closure $onServerAdvertised = null;
   protected null|Closure $onServerStarted = null;
   protected null|Closure $onServerStopped = null;

   // * Metadata
   // !
   /** @var resource */
   protected $Socket;
   /** @var array<int,resource> Master-owned SO_REUSEPORT listener pool. */
   protected array $Listeners = [];
   /** @var array<int,int> Worker index reaped by the SIGCHLD dispatch => hrtime (ns) from which revive() may refork it. */
   private array $casualties = [];
   /**
    * Worker index => master end of its current worker's beacon pair. The
    * worker writes `!` on entering its event loop and `R` when it begins to
    * recycle (it left the accept set and drains): the master reads both in
    * `poll()` and wakes on them in `rest()`. The master writes `G` — the go —
    * once the slot's previous worker, still draining when this one was
    * forked, is gone (`permit()`): until then this one may not recycle.
    *
    * @var array<int,resource>
    */
   private array $Beacons = [];
   /**
    * Worker index => what its current worker said on its beacon so far
    * (`!`, `R`), kept until its recycle is relieved or its death classified
    * (`hear()`); `''` once its beacon closed without a word.
    *
    * @var array<int,string>
    */
   private array $words = [];
   /**
    * Workers the SIGCHLD dispatch reaped, `[index, PID, status, retired]`,
    * waiting for `classify()` — the dispatch only records them: their
    * beacons are read from loop context alone.
    *
    * @var array<int,array{int,int,int,bool}>
    */
   private array $deaths = [];
   /**
    * Retiree PID => hrtime (ns) past which the master kills it: `drainTimeout`
    * plus 5 s after it began to recycle, as `reload()` bounds a drain.
    *
    * @var array<int,int>
    */
   private array $deadlines = [];
   /** @var resource|null A worker's own end of its beacon pair, until its recycle is announced. */
   private $Beacon = null;
   /** @var array<int,int> Worker index => consecutive worker deaths before the event loop. */
   private array $streaks = [];
   /** Consecutive `pcntl_fork()` refusals in revive(); 0 once a fork succeeds. */
   private int $refusals = 0;

   public static Events & Loops & Scheduler $Event;

   protected Commands $Commands;
   protected Process $Process;
   protected bool $demoted = false;

   /** The first non-loopback IPv4 of the machine — null when none is resolvable */
   public null|string $network {
      get {
         if (function_exists('net_get_interfaces') === true) {
            foreach (net_get_interfaces() ?: [] as $interface) {
               foreach ($interface['unicast'] ?? [] as $unicast) {
                  $address = (string) ($unicast['address'] ?? '');
                  // ? family 2 = IPv4 (AF_INET, literal: the sockets extension is optional)
                  if (($unicast['family'] ?? 0) === 2 && $address !== '' && $address !== '127.0.0.1') {
                     return $address;
                  }
               }
            }
         }

         // :
         return null;
      }
   }
   // # Recycling — worker-local state behind `count()`, set when a worker
   //   boots. Public for the nodes to read; never assign it.
   /** Dispatches this worker counted. */
   public static int $dispatches = 0;
   /** This worker's own dispatch limit, drawn from maxRequests and jitter (0 = none). */
   public static int $quota = 0;
   /** Whether this worker counts dispatches: recycling is on and no limit passed yet. */
   public static bool $counting = false;
   /** Whether this worker is recycling: it drains and exits with `RECYCLE`. */
   public static bool $recycling = false;
   /**
    * Whether this worker waits for the master's go before it may recycle: it
    * was forked while its slot's previous worker still drained a recycle, and
    * a slot keeps one draining worker at most. Past a limit before the go,
    * it serves on — still accepting — and recycles once the go comes.
    */
   public static bool $gated = false;
   /**
    * Whether this worker is draining (`drain()`: a reload, a stop or a
    * recycle): it accepts no new connection and finishes the ones it serves.
    * A node refuses new long-lived work while it is set — an HTTP route's
    * protocol switch answers `503`. Public for the nodes to read; never
    * assign it.
    */
   public static bool $draining = false;
   // # State
   protected int $started = 0;
   protected bool $daemonized = false;
   /** @var array<int,resource> Keep /dev/null descriptors alive after detach(). */
   protected array $daemonStreams = [];
   /**
    * Per-process credential artifact retained for the active SSL context.
    *
    * @var null|array{directory:string,files:array<int,string>,handles:array<int,resource>}
    */
   protected null|array $credential = null;
   /** @var resource|null Launcher readiness channel, daemon child only. */
   protected $daemonReady = null;
   /** Why the startup readiness barrier failed — node-set, shipped to the daemon launcher. */
   protected string $fault = '';
   /**
    * Inside the startup readiness barrier. A worker lost here is a definitive
    * startup failure: it is reaped but never reforked (reforking would rebuild
    * the same failing boot), and node fallbacks stay inert — the launcher
    * reports the failure instead.
    */
   protected bool $starting = false;
   /**
    * Workers that recycled inside the startup barrier, PID => slot index: not
    * lost — each slot is reforked once the barrier ends. Emptied after it.
    *
    * @var array<int,int>
    */
   protected array $recycled = [];
   /** The re-admission retry a refused `resume()` armed (its deferred timer id), or null. */
   private null|int $retry = null;
   // # Reload — the launch command captured at start(), replayed verbatim by
   //   reload() via pcntl_exec so the master re-execs into a fresh PHP image
   //   (reloading all code) while keeping its PID. Absolute script path + saved
   //   cwd survive a daemon chdir.
   protected static string $binary = '';
   /** @var array<int,string> */
   protected static array $argv = [];
   protected static string $directory = '';
   // # Socket
   protected null|string $socket;
   /** @var array<array<mixed>|string> */
   public static array $context;
   // # Process
   //   Process-title prefix; nodes override it (e.g. `Bootgly_HTTP_Server`) so
   //   the master and workers are identifiable in `ps`.
   protected string $process = 'Bootgly_TCP_Server_CLI';
   // # Status
   protected Status $Status = Status::Booting;

   // /
   protected Connections $Connections;

   // @ Live-log viewer pipe (workers → master), opened pre-fork in every mode but Test.
   protected null|IPCPipe $LogPipe = null;
   // @ Live-log tap hub (master-only): the unix socket `logs -f` sessions attach to.
   protected null|Tap $LogTap = null;


   public function __construct (Modes $Mode = Modes::Monitor)
   {
      if (PHP_SAPI !== 'cli') {
         return;
      }


      // * Config
      // $domain
      $this->socket = 'tcp://';
      $this->host = null;
      $this->port = null;
      // $workers
      $this->secure = null;
      // # Mode
      $this->Mode = $Mode;

      // * Data
      // # SAPI
      // $Application
      if (__CLASS__ !== static::class) {
         self::$Application = static::class;
      }
      // $Decoder
      // $Encoder

      // * Metadata
      // # State
      $this->started = time();
      // # Status
      $this->Status = Status::Booting;


      // @
      // @ Configure Logger
      $this->Logger = new Logger(channel: 'TCP.Server.CLI', global: true);
      // @ Configure Debugging Vars
      Vars::$debug = true;
      Vars::$print = true;
      Vars::$exit = false;

      // @ Instance Bootables
      // ! Connection(s)
      $this->Connections = new Connections($this);

      // ! WPI\Events
      static::$Event = new Select($this->Connections); // @phpstan-ignore-line

      // ! @\Process
      // ? State stays unqualified (and unlocked) until start() knows the bound
      //   port — the port is the instance qualifier of the PID/lock files.
      $processId = defined('BOOTGLY_PROJECT') ? Projects::encode(BOOTGLY_PROJECT->folder) : static::class;
      $Process = $this->Process = new Process(id: $processId);
      $Process->Signals->handler = fn (int $signal) => $this->handle($signal);
      // ! @\Commands
      $this->Commands = new Commands($this);

      CLI->Commands->autoload(__CLASS__, Context: $this, Script: $this);

      // @ Register shutdown function to avoid orphaned children
      register_shutdown_function(function () use ($Process) {
         // ? Skip if this process daemonized (workers belong to daemon child)
         if ($this->daemonized) {
            return;
         }

         // ? Only the master should initiate shutdown signaling.
         //   Children must not signal back to the master on exit — otherwise
         //   a child exiting during teardown would queue SIGINT on the master
         //   and kill a subsequent test suite running in the same PHP process.
         if ($Process->level !== 'master') {
            return;
         }

         Shutdown::debug();

         // ? An orderly `stop()` already terminated the children and released
         //   the state, so there is nothing left to do — `stopping` is the flag
         //   it sets before doing any of it.
         if ($Process->stopping) {
            return;
         }

         // @ Abnormal master exit (an uncaught Throwable in a console command,
         //   a fatal, a bare `return` out of start()): a raw SIGINT leaves the
         //   workers to race their own teardown and abandons the published
         //   state file, so `project status` keeps advertising dead PIDs. Do the
         //   same teardown `stop()` does, minus the exit.
         $Process->stopping = true;
         $Process->Children->terminate();
         $Process->State->clean();
      });
   }
   public function __get (string $name): mixed
   {
      switch ($name) {
         case 'Socket':
            return $this->Socket;

         case 'Commands':
            return $this->Commands;
         case 'Connections':
            return $this->Connections;
         case 'Process':
            return $this->Process;

         case 'host':
            return $this->host;
         case 'port':
            return $this->port;
         case 'socket':
            return $this->socket;
         case 'secure':
            return $this->secure;
         case 'Status':
            return $this->Status;

         case '@test init':
            SAPI::$Environment = Environments::Test;

            if (self::$Application) {
               self::$Application::boot(Environments::Test);
            }

            return true;
         case '@test':
            if ($this->Process->level === 'master' && self::$Application && method_exists(self::$Application, 'test')) {
               self::$Application::test($this);
            }

            return true;
         case '@test end':
            $Environment = Environments::fetch(BOOTGLY_ENVIRONMENT);
            SAPI::$Environment = $Environment;

            if (self::$Application) {
               self::$Application::boot($Environment);
               return true;
            }

            SAPI::boot(reset: true);

            return true;
         case '@status':
            // @ Set log display none
            $display = Display::$segments;
            Display::show(Display::MESSAGE);

            CLI->Commands->find('status', From: $this)?->run();

            // @ Restore log display
            Display::show($display);
            return true;
         case '@log on':
            // @ A `logs -f` session attached: route this process's records into the
            //   pipe. Display is deliberately untouched (unlike Monitor's sink()) —
            //   per-mode terminal behavior stays exactly as it is.
            if ($this->LogPipe !== null) {
               Logger::$Tap ??= new PipeHandler($this->LogPipe);
            }
            return true;
         case '@log off':
            // ? The MASTER's Monitor tap is the TUI's food — sessions never disarm
            //   it. Workers always obey: their inherited Mode is a stale fork-time
            //   copy, and the master only sends `log off` when no viewer consumes.
            if ($this->Process->level === 'child' || $this->Mode !== Modes::Monitor) {
               Logger::$Tap = null;
            }
            return true;
      }

      return null;
   }
   /**
    * Configure the TCP Server.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new TCP_Server_CLI\Configs(host: '0.0.0.0', port: 8080, workers: 4))`.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @throws ArgumentCountError When no Configs ever carried the transport.
    * @throws InvalidArgumentException On a repeated or unsupported Configs.
    *
    * @return self The TCP Server instance, for chaining.
    */
   public function configure (Configuring ...$Configs): self
   {
      $this->Status = Status::Configuring;

      // @ One Configs per concern — the whole set is validated, then applied
      $this->apply($Configs);

      // :
      return $this;
   }
   /**
    * Apply one Configs to this server.
    *
    * Nodes override it to consume their own Configs and delegate the rest.
    *
    * @throws InvalidArgumentException On a Configs this node does not accept.
    */
   protected function adopt (Configuring $Config): void
   {
      // TODO validate configuration user data inputs

      if ($Config instanceof Configs) {
         // ? A parent's transport Configs would configure only half of a node
         //   extending this one — the socket without its protocol policy.
         //   Unreachable while CONFIGS names the same class as TRANSPORT: this
         //   is the backstop for a node whose two constants drift apart.
         $Transport = static::TRANSPORT;

         if ($Config instanceof $Transport === false) {
            $node = static::class;
            $received = $Config::class;

            throw new InvalidArgumentException(
               "{$node}->configure() does not accept {$received}."
            );
         }

         #$this->domain = $Config->domain;

         $this->host = $Config->host;
         $this->port = $Config->port;
         $this->workers = $Config->workers;

         $this->secure = $Config->secure;

         $this->user = $Config->user;
         $this->group = $Config->group;

         // @ Worker recycling — assigned whole, so a server configured later
         //   in the same process never inherits an earlier one's limits
         self::$maxRequests = $Config->maxRequests;
         self::$jitter = $Config->jitter;
         self::$maxMemory = $Config->maxMemory;
         // @ Collectors — assigned whole, like the recycling limits
         self::$collectors = $Config->collectors;

         // ? Root with no identity configured, inside a container: take the
         //   runtime account the kit image ships instead of running the workers
         //   as root. A host keeps its own behavior — an account that happens
         //   to carry the name there is nobody's default
         $defaulted = $this->user === null
            && Container::check() === true
            && posix_getuid() === 0
            && posix_getpwnam(self::RUNTIME_USER) !== false;
         if ($defaulted === true) {
            $this->user = self::RUNTIME_USER;
         }

         // ! The runtime identity is known from here on: install the log
         //   sinks — or withhold them from root — before any record
         $this->store();
         // ! A demotion nobody configured is said, never assumed
         if ($defaulted === true) {
            $this->Logger->log(notice: 'Runtime identity defaulted to "' . self::RUNTIME_USER . '": root launch with no user configured.@.;');
         }

         return;
      }

      $node = static::class;
      $received = $Config::class;

      throw new InvalidArgumentException(
         "{$node}->configure() does not accept {$received}."
      );
   }
   /**
    * Register an event handler for the TCP Server.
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
      if ($Event instanceof TCP_Server_CLI\Events === false) {
         throw new InvalidArgumentException('Invalid TCP Server event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }

      $this->Events[$Event->value] = true;

      // @
      // on Data
      SAPI::$Handler = $Callback;

      // :
      return $this;
   }
   public function handle (int $signal): void
   {
      switch ($signal) {
         // * Timer
         case SIGALRM:
            Timer::tick();
            break;

         // * Custom command
         case SIGUSR1:  // 10
            $line = $this->Commands->read();

            if ($line !== null) {
               [$command, $context] = array_pad(explode(':', $line, 2), 2, '');

               // @ Prepend command
               $command = '@' . $command;

               // @ Match context
               match ($context) { // @phpstan-ignore-line
                  'Connections' => $this->Connections->{$command},
                  default => $this->{$command}
               };
            }

            break;

         // ! Server
         // @ stop() — fast shutdown (in-flight connections dropped immediately)
         case SIGHUP:  // 1
         case SIGINT:  // 2 (CTRL + C)
         case SIGTERM: // 15
            $this->stop();
            break;
         // @ drain() — graceful worker shutdown: stop accepting, finish in-flight
         //   connections, then exit. The master has no in-flight work of its own,
         //   so it falls back to a fast stop(); reload() drives workers here.
         case SIGQUIT: // 3
            if ($this->Process->level === 'child') {
               $this->drain();
            }
            else {
               $this->stop();
            }
            break;
         // @ pause()
         case SIGTSTP: // 20 (CTRL + Z)
            match ($this->Mode) {
               Modes::Monitor => $this->Mode = Modes::Interactive,
               Modes::Interactive => $this->pause(),
               default => null
            };
            break;
         // @ resume()
         case SIGCONT: // 18
            $this->resume();
            break;
         // @ reload() — master-only: graceful re-exec (drain workers, then replace
         //   the master image with a fresh one so ALL code reloads, same PID). A
         //   worker that somehow receives it does nothing; the master drives the
         //   worker drain via SIGQUIT from inside reload().
         case SIGUSR2: // 12
            if ($this->Process->level === 'master') {
               $this->reload();
            }
            break;

         // @ recover() — the dispatch only reaps and records each death. The
         //   loop classifies them (`classify()`): a beacon read here would race
         //   the loop's own reads of it wherever signals arrive asynchronously
         //   (Monitor mode), and a child forked inside this dispatch would
         //   inherit pcntl's busy flag — its own handlers would never fire.
         case SIGCHLD: // 17
            if ($this->Process->level === 'master') {
               while ($dead = $this->Process->recover()) {
                  $this->deaths[] = $dead;
               }
            }
            break;

         // ! \Connection
         // ? @info
         // @ $connections
         case SIGIOT:  // 6
            try {
               CLI->Commands->find('connections', From: $this)?->run();
            }
            catch (Throwable) {
               // ! Signal callbacks must never let a diagnostic failure
               //   terminate the worker. Do not log exception-controlled
               //   text here: it may contain the remote state being guarded.
            }
            break;
         // @ $stats
         case SIGIO:   // 29
            CLI->Commands->find('stats', From: $this)?->run();
            break;
      }
   }
   public function start (): bool
   {
      // ! The log sinks first — installed, or on a root launch withheld — so
      //   not one record start() writes is ever written as root
      $this->store(starting: true);

      // ? The storage the demoted workers write must be theirs before the first
      //   request needs it — a server that could only answer errors from it
      //   does not start
      $refusal = $this->provision(static::DIRECTORIES);
      if ($refusal !== null) {
         $this->Logger->log(critical: "@\;Server not started: {$refusal}@\;");
         // ? A muted display (the live test suites mute theirs) would end the
         //   process without a word: the reason goes to STDERR then
         if (Display::$segments === Display::NONE) {
            fwrite(STDERR, "Server not started: {$refusal}\n");
         }
         exit(1);
      }
      // ! The workers' own cache tree — softly: they can cache elsewhere
      $this->provision(['cache-{uid}' => 0o700], strict: false);

      $this->Status = Status::Starting;

      // ! Capture the launch command NOW — before any daemon chdir — so reload()
      //   can re-exec a faithful copy of this master later (fresh PHP image =
      //   reloaded code, same PID). get_included_files()[0] is the absolute entry
      //   script, so it survives a working-directory change.
      $Included = get_included_files();
      self::$binary = PHP_BINARY;
      /** @var array<int,string> $argv */
      $argv = $_SERVER['argv'] ?? [];
      self::$argv = array_merge(
         [$Included[0] ?? ($argv[0] ?? '')],
         array_slice($argv, 1)
      );
      self::$directory = getcwd() ?: '';

      // @ Stamp the instance on every record from here on — the qualifier the
      //   registry keys this server by (the port is final since configure());
      //   the daemon master and every worker fork below inherit it
      Record::$qualifier = (string) ($this->port ?? 0);

      // ? Drop to the compact message line unless output is fully muted
      if (Display::$segments !== Display::NONE) {
         Display::show(Display::MESSAGE);
      }

      $this->Logger->log(notice: '@\;Starting Server...@.;');

      // @ Log what the server catches and survives — the `exceptions` channel.
      //   Before the fork, so every worker inherits it; Test mode skips it to
      //   keep E2E output byte-stable
      if ($this->Mode !== Modes::Test) {
         Reporter::register();
      }

      // @ Boot the application, or bail when no handler is wired (overridable).
      $this->loading();

      // @ Fit the worker memory budget under `memory_limit`: half of it stays
      //   for the memory no ledger sees (response builds, string growth, the
      //   application heap).
      $limit = (string) ini_get('memory_limit');
      $budget = self::$maxWorkerPendingBytes;
      $fitted = TCP_Server_CLI\Buffers::fit($budget, ini_parse_quantity($limit));
      if ($fitted < $budget) {
         $this->Logger->log(
            warning: "Worker memory budget (maxWorkerPendingBytes) lowered from {$budget} to {$fitted} bytes to fit memory_limit {$limit}: a worker keeps half its memory for what no budget sees. Raise memory_limit to at least twice the budget.@.;"
         );
         self::$maxWorkerPendingBytes = $fitted;
      }

      // ! The state identity must be final before a reload descriptor is
      //   inspected: State::adopt() validates the received regular file
      //   against this exact qualified pathname and inode.
      $State = $this->Process->State;
      $State->qualify((string) ($this->port ?? 0));

      // @ A reload never attempts to regain root. The old, already-demoted
      //   master hands its bound listeners and acquired instance lock to this
      //   fresh image through a short-lived same-UID SCM_RIGHTS relay.
      $handoff = $this->receive();
      if ($handoff === false) {
         $this->Logger->log(error: '@\;Reload aborted: the inherited listener handoff was invalid.@\;');
         exit(1);
      }

      // ? A memory ceiling no worker can honor is refused, as the Configs
      //   refuse every limit no worker could reach: one not above the memory
      //   a worker starts with recycles each worker at its first dispatch —
      //   and every replacement after it, a fork per dispatch — and one not
      //   below `memory_limit` is never reached (PHP's fatal error comes
      //   first). A reload never takes the serving instance down for it —
      //   its old workers are drained already: the fresh image turns the
      //   ceiling off and says why, as a worker born past it does. A
      //   Test-mode server never recycles.
      $maxMemory = self::$maxMemory;
      if ($maxMemory > 0 && $this->Mode !== Modes::Test) {
         // ! A worker starts as a copy of this booted master
         $baseline = memory_get_usage(true);
         $ceiling = ini_parse_quantity($limit);
         $refusal = match (true) {
            $maxMemory <= $baseline
               => "maxMemory ({$maxMemory} bytes) is not above the {$baseline} bytes a worker starts with: every worker would recycle at its first dispatch. Raise maxMemory.",
            $ceiling > 0 && $maxMemory >= $ceiling
               => "maxMemory ({$maxMemory} bytes) is not below memory_limit {$limit}: a worker would hit memory_limit — a fatal error, not a recycle — first. Lower maxMemory under memory_limit.",
            default => ''
         };
         if ($refusal !== '' && $handoff === true) {
            $this->Logger->log(error: "@\;Reloaded without a memory ceiling: {$refusal}@\;");
            self::$maxMemory = 0;
         }
         else if ($refusal !== '') {
            $this->Logger->log(critical: "@\;Server not started: {$refusal}@\;");
            // ? A muted display would end the process without a word
            if (Display::$segments === Display::NONE) {
               fwrite(STDERR, "Server not started: {$refusal}\n");
            }
            exit(1);
         }
      }

      // ? On an ordinary launch there is no handoff, so retain the early bind
      //   probe and its useful permission diagnostic.
      if ($this->Listeners === []) {
         $probeCode = 0;
         $probeMessage = '';
         $probeContext = stream_context_create(['socket' => ['so_reuseport' => true, 'ipv6_v6only' => false]]);
         try {
            $probeSocket = @stream_socket_server(
               'tcp://' . ($this->host ?? '0.0.0.0') . ':' . ($this->port ?? 0),
               $probeCode,
               $probeMessage,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               $probeContext
            );
         }
         catch (Throwable) {
            $probeSocket = false;
         }
         if ($probeSocket === false) {
            $message = '@\;Could not bind to ' . ($this->host ?? '0.0.0.0') . ':' . ($this->port ?? 0) . ': ' . $probeMessage;
            if ($probeCode === 13 || str_contains($probeMessage ?? '', 'Permission denied')) {
               $message .= '@\;Ports below 1024 require elevated privileges. Try running with `sudo`.@.;';
            }
            $this->Logger->log(error: $message);
            exit(1);
         }
         fclose($probeSocket);
      }

      // ! Daemonize BEFORE any worker or auxiliary fork. The child that
      //   continues from here is the final master and therefore the real
      //   parent/reaper of every process created below.
      if ($this->Mode === Modes::Daemon && $handoff !== true) {
         $this->detach();
         $this->inherit();
      }

      // ! Process
      // ? Acquire the qualified instance lock only after daemonization chose
      //   the final master PID. Project controls authenticate that PID as the
      //   kernel-reported owner of this exact flock; workers inherit the same
      //   descriptor but can never impersonate the master role.
      if ($State->lock(LOCK_EX | LOCK_NB) === false) {
         $this->Logger->log(
            error: '@\;Another instance is already running on port ' . ($this->port ?? 0) . '.@\;Use `project stop <name> <port>` to stop it or start this one on another port (PORT env).@.;'
         );
         exit(1);
      }
      if ($this->Commands->erase() === false) {
         $this->Logger->log(error: '@\;The process command channel could not be initialized safely.@.;');
         exit(1);
      }

      // @ Reclaim the state inodes of instances that are gone. `clean()` can
      //   only tombstone them — a demoted runtime UID cannot unlink from the
      //   shared directory — so without this the registry grows by one lock
      //   per instance forever, and a large enough directory pushes new
      //   listener descriptors past `FD_SETSIZE`, where the admission probe
      //   refuses and no server starts. Done here: our own lock is already
      //   held, and no worker has been forked yet.
      $State->sweep();

      // ? Signals
      // @ Install process signals
      $this->Process->Signals->install(self::SIGNALS);
      pcntl_signal(SIGPIPE, SIG_IGN, false);

      // @ Pre-fork setup hook (e.g. HTTP upload counter, WS broadcast bus).
      $this->booting();

      // ! Pre-bind one SO_REUSEPORT listener per worker in the master while it
      //   still has the launch privileges. Each worker inherits only its own
      //   accept queue; the demoted master retains the pool for crash recovery
      //   and a privilege-safe reload handoff.
      if ($this->Listeners === [] && $this->listen() === false) {
         exit(1);
      }

      // @ Monitor mode: open the live-log pipe before forking so workers inherit it.
      $this->pipe();

      // @ Fork process workers — each runs the overridable worker() boot body.
      $this->Logger->log(notice: "Forking {$this->workers} workers... @.;");
      // ! One beacon pair per slot, before the fork: `classify()` tells a
      //   worker that died at boot from one that served by its byte, and a
      //   recycle is announced on it. Test mode never reforks, so it never
      //   pays for them.
      $Pairs = [];
      for ($index = 0; $this->Mode !== Modes::Test && $index < $this->workers; $index++) {
         $Pairs[$index] = self::pair();
      }
      $this->Process->fork($this->workers, instance: function (Process $Process, int $index) use ($Pairs): void {
         foreach ($Pairs as $slot => $Pair) {
            if ($Pair === false) {
               continue;
            }
            fclose($Pair[0]);
            if ($slot === $index) {
               $this->Beacon = $Pair[1];
               continue;
            }
            fclose($Pair[1]);
         }

         $this->work($Process, $index);
      });
      foreach ($Pairs as $index => $Pair) {
         if ($Pair === false) {
            continue;
         }
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);
         $this->Beacons[$index] = $Pair[0];
      }

      // ? Test mode keeps the master inside the shared test-runner process and
      //   never hot-reloads. Retaining the pre-bound pool there would pin the
      //   port for every later suite in the same process; a respawned worker
      //   falls back to a fresh SO_REUSEPORT bind in instance().
      if ($this->Mode === Modes::Test) {
         foreach ($this->Listeners as $Listener) {
            fclose($Listener);
         }
         $this->Listeners = [];
      }

      // @ Set master process title
      $this->Process->title = $this->process . ': master process';

      // @ Publish the live-log tap socket — master-only, post-fork, pre-demote
      //   (its pathname joins the instance state saved just below).
      $this->tap();

      // @ Save full process state (master + workers + host + port). In Daemon
      //   mode detach() already installed the final master PID before workers
      //   were created, so every listed PID is its actual child.
      $this->Process->State->save($this->describe());

      // @ Drop privileges on master post-fork + post-save. Each worker already
      //   inherited one listener that the privileged master pre-bound, then
      //   demoted itself in `instance()`. The master now demotes permanently;
      //   reload transfers those descriptors instead of regaining privilege.
      $privileged = posix_getuid() === 0;
      $this->demote();
      // ! Until every worker has demoted too, the demoted master cannot signal
      //   it: a command, a stop or a test run sent in that window is refused
      // @phpstan-ignore booleanAnd.alwaysFalse, notIdentical.alwaysFalse (demote() changes the UID; PHPStan 2.3 remembers posix_getuid())
      if ($privileged && posix_getuid() !== 0) {
         $this->wait();
      }

      // ! Node-specific readiness is a barrier, not a notification. A node
      //   may require every worker to prove local initialization (for example
      //   an Auto-TLS credential activation) before startup can be advertised.
      $this->starting = true;
      $crossed = $this->ready();
      $this->starting = false;
      $this->recycled = [];

      if ($crossed === false) {
         $message = 'Server workers did not cross the startup readiness barrier.';
         if ($this->fault !== '') {
            $message .= " {$this->fault}";
         }

         $this->Process->stopping = true;
         $this->Process->Children->terminate();
         foreach ($this->Listeners as $Listener) {
            fclose($Listener);
         }
         $this->Listeners = [];
         $this->Process->State->clean();
         if (is_resource($this->daemonReady)) {
            // ! Daemon mode detached the terminal — ship the real reason to
            //   the waiting launcher through the readiness channel
            fwrite($this->daemonReady, "fail!{$message}");
            fclose($this->daemonReady);
            $this->daemonReady = null;
         }

         throw new RuntimeException($message);
      }

      // # Hook — the server is up and ready for connections (master, post-fork,
      //   post-demote). Set by the node `on(Events::ServerStarted, ...)`.
      if ($this->onServerStarted !== null) {
         ($this->onServerStarted)($this);
      }

      // @ A daemon launcher reports success only after state, workers,
      //   privilege drop and the node-specific startup hook all completed.
      $this->announce();

      // @ Launch banner on the modes that keep the terminal — on Daemon mode
      //   the launcher fires the same hook on its own side, before detaching
      if ($this->Mode !== Modes::Daemon && $this->onServerAdvertised !== null) {
         ($this->onServerAdvertised)($this);
      }

      // ... Continue to master process:
      switch ($this->Mode) {
         case Modes::Daemon:
            $this->daemonize();
            break;
         case Modes::Foreground:
            $this->serve();
            break;
         case Modes::Interactive:
            $this->interacting();
            break;
         case Modes::Monitor:
            $this->monitoring();
            break;
      }

      return true;
   }

   /**
    * The persisted master/worker topology — `retirees` lists the workers
    * still draining a recycle (their replacements are in `workers`).
    *
    * @return array<string,mixed>
    */
   protected function describe (): array
   {
      return [
         'master'  => $this->Process->master,
         'workers' => $this->Process->Children->PIDs,
         'retirees' => array_keys($this->Process->Children->retirees),
         'host'    => $this->host ?? '0.0.0.0',
         'port'    => $this->port ?? 0,
         'started' => $this->started,
         'status'  => $this->Status->name,
         'type'    => 'WPI',
         'tap'     => $this->LogTap === null ? '' : $this->LogTap->path,
         'project' => defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : ''
      ];
   }

   /**
    * Boot the application before forking, or exit when no handler is wired.
    *
    * Overridable so nodes can honor `Modes::Test` and emit a node-specific
    * "no handler" message; the base boots `Production`.
    */
   protected function loading (): void
   {
      if (self::$Application) {
         self::$Application::boot(Environments::fetch(BOOTGLY_ENVIRONMENT));
      }
      else if (isSet(SAPI::$Handler) === false) {
         $this->Logger->log(error: '@\;No handler defined. Call on(Events::DataReceive, ...) before start().@\;');
         exit(1);
      }
   }

   /**
    * Pre-fork setup hook, run on the master after signals are installed and
    * before any worker is forked. Default: nothing. Nodes override it to set up
    * inherited resources (HTTP upload counter, WS cross-worker broadcast bus).
    */
   protected function booting (): void
   {
      // ...
   }

   /**
    * Node-specific post-fork startup barrier. The default TCP server has no
    * extra worker proof beyond a successful fork; nodes may override it.
    */
   protected function ready (): bool
   {
      return true;
   }

   /**
    * Wait until the demoted master can signal every worker it forked as root.
    *
    * The master demotes right after the fork; each worker demotes only once
    * its listener is in place (`instance()`). In between, the worker is still
    * root and a signal from the master fails with `EPERM` — `kill(pid, 0)`
    * probes exactly that permission. No signal is dispatched here: a worker
    * that died in between is only peeked at (`waitid()` with `WNOWAIT`), so
    * its SIGCHLD is still handled where it always was — inside the startup
    * barrier, or by the supervision loop. Bounded: a worker still unreachable
    * after `DEMOTION_TIMEOUT` is named in a warning.
    */
   private function wait (): void
   {
      // !
      $deadline = hrtime(true) + self::DEMOTION_TIMEOUT * 1000;
      $peek = function_exists('pcntl_waitid');

      // @@
      while (true) {
         $pending = [];
         foreach ($this->Process->Children->PIDs as $PID) {
            if (@posix_kill($PID, 0) === true || posix_get_last_error() !== PCNTL_EPERM) {
               continue;
            }
            // ? Dead — a zombie keeps the credentials it died with
            $info = [];
            if ($peek && pcntl_waitid(P_PID, $PID, $info, WEXITED | WNOHANG | WNOWAIT) && (int) ($info['pid'] ?? 0) === $PID) {
               continue;
            }

            $pending[] = $PID;
         }
         // ?:
         if ($pending === []) {
            return;
         }
         if (hrtime(true) >= $deadline) {
            $PIDs = implode(', ', $pending);
            $this->Logger->log(
               warning: "@\;Workers still unreachable after the master demoted (PIDs: {$PIDs}): commands and stops cannot reach them until they demote.@\;"
            );

            return;
         }

         usleep(1000);
      }
   }

   /**
    * The per-worker boot body: process title, log routing, error handler,
    * `Worker::Boot` event, socket instance, per-worker wiring and the event
    * loop. Called by both the initial fork and the SIGCHLD recover path, so a
    * recovered worker is indistinguishable from an originally-forked one.
    */
   protected function work (Process $Process, int $index): void
   {
      // ! Synchronous delivery, whatever the master had at the fork: in
      //   Monitor mode its console turns asynchronous signals on, and a
      //   worker forked then would run a handler in the middle of a callback
      //   instead of at the loop's dispatch points
      pcntl_async_signals(false);

      // @ Signals — a loop that dispatches signals takes over, in this
      //   worker, every signal the master installed: each one keeps reaching
      //   `handle()`, now as a handler of the loop. Trapped before the mask
      //   below is lifted and before anything dispatches, so a signal sent
      //   since the fork is handled once, by the loop. A loop without the
      //   capability keeps the handlers this worker inherited, untouched.
      $Loop = self::$Event;
      if ($Loop instanceof Signalling) {
         $Signals = $this->Process->Signals;
         // ! The handler is read when the signal is dispatched, as the
         //   inherited one does: one assigned later still takes effect
         $Handler = static function (int $signal) use ($Signals): void {
            ($Signals->handler)($signal);
         };
         foreach ($Signals->installed as $signal) {
            try {
               $Loop->trap($signal, $Handler);
            }
            catch (LogicException $Refusal) {
               // ? Not the loop's to take — held by another loop, or
               //   installed with a callable the loop could not put back:
               //   the handler this worker inherited keeps the signal
               $this->Logger->log(
                  warning: "Signal {$signal} stays with the handler the worker inherited: {$Refusal->getMessage()}@.;"
               );
            }
         }
      }

      // ! A worker inherits the master's signal block mask across
      //   pcntl_fork(); a serving worker must field its own SIGQUIT/SIGTERM
      //   lifecycle signals.
      pcntl_sigprocmask(SIG_SETMASK, []);

      // ! A worker forked while the server is paused — a recycle's
      //   replacement, a crash's refork — boots paused: the master's status
      //   is this process's own until `instance()` sets its own
      $paused = $this->Status === Status::Paused;

      // The launcher handshake belongs only to the final daemon master. A
      // worker retaining the inherited descriptor would hide master failure.
      if (is_resource($this->daemonReady)) {
         fclose($this->daemonReady);
         $this->daemonReady = null;
      }

      // @ Fork hygiene — drop Timer tasks inherited from the parent: POSIX
      //   clears pending alarms on fork, so inherited tasks can never fire
      //   here, yet a non-empty inherited task map would stop the next
      //   `Timer::add()` from arming its alarm — leaving every timer this
      //   worker installs (e.g. the SSE supervisor) silently dead.
      Timer::del();

      // @ Fork hygiene — a worker forked (or reforked) from a master that owns
      //   the tap hub must not serve nor retain its descriptors. Its ARMED state
      //   rides in for free: the child inherits the master's Logger::$Tap, which
      //   is armed exactly while `logs -f` sessions are attached.
      $this->LogTap?->drop();
      $this->LogTap = null;

      // ! A hard-killed daemon master cannot signal its workers. Detect
      //   reparenting and stop locally so stale workers never outlive their
      //   supervisor or retain its inherited process-state lock forever.
      $master = $this->Process->master;
      $this->repeat(1, function () use ($master): void {
         if (posix_getppid() !== $master) {
            $this->stop();

            return;
         }

         // @ A gated worker awaits the master's go on this ticker too
         if (self::$gated) {
            $this->await();
         }

         // @ The connections' periodic checks ride this ticker: one wakeup
         //   a second per worker, whatever the number of connections
         Connections::sweep();
      });
      // ! Own the sweep before the first connection is accepted: none arms
      //   a timer of its own beside this ticker
      Connections::sweep();

      // @ Process title (node-specific prefix).
      $Process->title = $this->process . ': child process (Worker #' . Process::$index . ')';

      // @ Monitor mode routes worker logs to the master viewer pipe; Daemon
      //   detaches from the terminal — workers keep the inherited tty fd, so
      //   console display must be off (global sinks still persist records);
      //   otherwise per-worker stdout.
      if ($this->Mode === Modes::Monitor) {
         $this->sink();
      }
      else if ($this->Mode === Modes::Daemon) {
         Display::show(Display::NONE);
      }
      else {
         Display::show(Display::MESSAGE, Display::TIMESTAMP, Display::CHANNEL, Display::SEVERITY);
      }

      // @ Hot-path: restore the default error handler in the worker. The global
      //   Errors::collect handler is a userland callback hit on every suppressed
      //   warning (@fwrite/@fread EAGAIN under backpressure); the CLI default is
      //   a no-op for suppressed errors (zero cost).
      restore_error_handler();

      // @ Fresh worker-local retained-byte ledger. This runs after fork and
      //   before Worker::Boot can create any connection-owned buffer token.
      TCP_Server_CLI\Buffers::reset();

      // @ Events — worker booted (guarded: zero-alloc when no listeners).
      $Emitter = Emitter::$Instance;
      $Emitter->check(Worker::Boot) && $Emitter->emit(Worker::Boot, $index);

      // @ Adopt this worker's pre-bound SO_REUSEPORT listener.
      $this->instance();
      // ! Paused before the listener's admission below: a resume delivered
      //   there (asynchronous delivery) finds this worker paused, and wins
      if ($paused) {
         $this->Status = Status::Paused;
      }

      // ! The master probes every listener before forking, but the worker is
      //   the final owner of this selector. Refuse service before node wiring
      //   or loop entry if its exact inherited descriptor cannot be retained.
      if (self::$Event->add(
         $this->Socket,
         Select::EVENT_CONNECT,
         true
      ) === false) {
         $this->Logger->log(
            critical: '@\;Worker listener rejected by the event backend; refusing to enter the event loop.@\;'
         );
         exit(1);
      }
      // ? Paused — booted so, or by a pause delivered in that admission —
      //   and not resumed since: admitted above, then out of the accept set
      //   until the master resumes it (`resume()`)
      if ($this->Status === Status::Paused) {
         self::$Event->del($this->Socket, Select::EVENT_CONNECT);
      }

      // @ Collectors (off: nothing is built)
      $this->observe();

      // @ Per-worker wiring hook (e.g. WS cross-worker relay). Default: nothing.
      $this->wire($index);

      // @ Worker recycling: this worker's own limit, drawn once. A Test-mode
      //   master never reforks, so recycling there would only lose workers
      self::$dispatches = 0;
      self::$recycling = false;
      self::$quota = self::draw(self::$maxRequests, self::$jitter, $index, $this->workers);
      if ($this->Mode !== Modes::Test && (self::$quota > 0 || self::$maxMemory > 0)) {
         // ? No beacon (the master could not create its pair): this worker
         //   could not announce a recycle, so no replacement would serve its
         //   slot while it drains — it never recycles
         if ($this->Beacon === null) {
            $this->Logger->log(
               warning: "Worker #{$index} has no beacon to announce a recycle (the master could not create its pair): it will not recycle.@.;"
            );
            self::$quota = 0;
            self::$maxMemory = 0;
         }
         // ? Born at or past maxMemory (its boot took it there): every first
         //   dispatch would recycle it, and its replacements alike — a fork
         //   per dispatch. Its memory ceiling stays off; `maxRequests` holds
         $born = memory_get_usage(true);
         $maxMemory = self::$maxMemory;
         if ($maxMemory > 0 && $born >= $maxMemory) {
            $this->Logger->log(
               error: "Worker #{$index} booted with {$born} bytes, not under maxMemory ({$maxMemory} bytes): it will not recycle by memory. Raise maxMemory.@.;"
            );
            self::$maxMemory = 0;
         }
      }
      self::$counting = $this->Mode !== Modes::Test
         && (self::$quota > 0 || self::$maxMemory > 0);
      // ? Gated — forked while its slot's previous worker still drained its
      //   recycle (`revive()`): it may not recycle before the master's go
      //   (`permit()`), read from the beacon once a second. A worker that
      //   counts nothing — no beacon, recycling off — has nothing to wait for
      if (self::$gated && (self::$counting === false || $this->Beacon === null)) {
         self::$gated = false;
      }
      if (self::$gated && $this->Beacon !== null) {
         // ! Read by the worker's ticker (`await()`), never blocking it
         stream_set_blocking($this->Beacon, false);
      }

      // @ Booted: tell the master through the beacon, so a later death of
      //   this worker is never taken for a boot that fails. The beacon stays
      //   open: a recycle announces itself on it (`drain()`), the master's go
      //   arrives on it
      if ($this->Beacon !== null) {
         @fwrite($this->Beacon, '!');
      }

      // @ Event loop.
      self::$Event->loop();

      // @ Close the stream socket server.
      $this->stop();
   }

   /**
    * Register this worker's transport and loop-lag probes on the
    * observability registry — `Observability::$Instance`, built here when
    * none exists — when collectors are on. Once per registry; with
    * collectors off nothing is built: no registry, no instrument, no timer.
    */
   private function observe (): void
   {
      // ? Off
      if (self::$collectors === false) {
         return;
      }

      // ! The byte totals ride the stats branches
      Connections::$stats = true;

      // ! The registry stays the application's (its references hold), but
      //   the probes a previous boot armed leave it — their loop may no
      //   longer run: this boot arms its own
      $Observability = Observability::$Instance ??= new Observability;
      self::$Probed ??= new WeakMap;
      foreach ($Observability->Metrics->Metrics as $Metric) {
         if (isSet(self::$Probed[$Metric])) {
            $Observability->Metrics->remove($Metric);
         }
      }
      $carried = count($Observability->Metrics->Metrics);

      // @ Transport
      new Transport(
         Metrics: $Observability->Metrics,
         Accepted: static fn (): int => Connections::$accepted,
         Closed: static fn (): int => Connections::$closed,
         Active: static fn (): int => count(Connections::$Connections),
         Refused: static fn (string $reason): int => Connections::$refused[$reason] ?? 0,
         reasons: Connections::REFUSALS,
         Received: static fn (): int => Connections::$received,
         Sent: static fn (): int => Connections::$sent,
         labels: ['transport' => 'tcp']
      );

      // @ Loop lag — only on a loop with recurring timers (else no timer)
      $Loop = self::$Event;
      if ($Loop instanceof Repeating) {
         // ! One lag timer per loop: a previous boot's stops measuring here
         self::$Lags ??= new WeakMap;
         $Previous = self::$Lags[$Loop] ?? null;
         if ($Previous !== null) {
            $Loop->cancel($Previous->timer);
         }
         self::$Lags[$Loop] = new Lag($Observability->Metrics, $Loop);
      }

      // ! What the probes registered stays with this boot's registry
      foreach (array_slice($Observability->Metrics->Metrics, $carried) as $Metric) {
         self::$Probed[$Metric] = true;
      }
   }

   /**
    * Per-worker wiring hook, run inside each worker after `instance()` and
    * before the event loop. Default: nothing. Nodes override it to attach
    * per-worker event sources (e.g. the WS cross-worker relay socket).
    */
   protected function wire (int $index): void
   {
      // ...
   }

   /**
    * Prove that the configured event backend can retain one exact listener,
    * then restore its prior state. The descriptor itself remains open and at
    * the same number across the subsequent fork.
    *
    * @param resource $Listener
    */
   private function admit ($Listener): bool
   {
      if (
         self::$Event->add($Listener, Select::EVENT_CONNECT, true) === false
      ) {
         return false;
      }

      return self::$Event->del($Listener, Select::EVENT_CONNECT);
   }

   /**
    * Create a new instance of the server.
    * 
    * @return resource|false
    */
   public function instance ()
   {
      if ($this->Listeners !== []) {
         $index = max(0, Process::$index - 1);
         $selected = $this->Listeners[$index % count($this->Listeners)];
         foreach ($this->Listeners as $Listener) {
            if ($Listener !== $selected) {
               fclose($Listener);
            }
         }
         $this->Listeners = [];
         $this->Socket = $selected;
      }
      else if ($this->open() === false) {
         // ! `open()` already logged the specific cause, but this abort is
         //   silent to anyone who lowered the display level — and a server
         //   that refuses to start must always say so.
         $this->Logger->log(
            critical: '@\;Server not started: no listener could be bound.@\;'
         );
         exit(1);
      }

      if ($this->prepare($this->Socket) === false) {
         $this->Logger->log(error: '@\;Failed to prepare the inherited listener.@\;');
         exit(1);
      }

      // @ Drop privileges if configured
      $this->demote();

      $this->Status = Status::Running;

      return $this->Socket;
   }

   /** Bind the master-owned SO_REUSEPORT pool used by workers and reload. */
   private function listen (): bool
   {
      $this->Listeners = [];
      for ($index = 0; $index < max(1, $this->workers); $index++) {
         $Listener = $this->open(assign: false);
         if ($Listener === false) {
            foreach ($this->Listeners as $Bound) {
               fclose($Bound);
            }
            $this->Listeners = [];

            return false;
         }
         $this->Listeners[] = $Listener;
      }

      return true;
   }

   /** @return resource|false */
   private function open (bool $assign = true)
   {
      self::$context = [
         'socket' => [
            'backlog' => 102400,
            'so_reuseport' => true,
            'ipv6_v6only' => false
         ]
      ];
      if ( ! empty($this->secure) ) {
         self::$context['ssl'] = $this->secure;
      }

      $errorCode = 0;
      $errorMessage = '';
      try {
         $Listener = @stream_socket_server(
            'tcp://' . $this->host . ':' . $this->port,
            $errorCode,
            $errorMessage,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(self::$context)
         );
      }
      catch (Throwable) {
         $Listener = false;
      }
      if ($Listener === false) {
         $this->Logger->log(error: '@\;Could not create socket: ' . $errorMessage);

         return false;
      }
      if ($this->prepare($Listener) === false) {
         fclose($Listener);
         $this->Logger->log(error: '@\;Failed to prepare stream socket!@\;');

         return false;
      }
      if ($this->admit($Listener) === false) {
         fclose($Listener);
         $this->Logger->log(
            error: '@\;Listener rejected by the event backend during startup.@\;'
         );

         return false;
      }
      if ($assign) {
         $this->Socket = $Listener;
      }

      return $Listener;
   }

   /** @param resource $Listener */
   private function prepare ($Listener): bool
   {
      if (self::$context === []) {
         self::$context = [
            'socket' => [
               'backlog' => 102400,
               'so_reuseport' => true,
               'ipv6_v6only' => false
            ]
         ];
         if ( ! empty($this->secure) ) {
            self::$context['ssl'] = $this->secure;
         }
      }
      if (stream_context_set_options($Listener, self::$context) === false) { // @phpstan-ignore identical.alwaysFalse
         return false;
      }
      if ( ! empty($this->secure) ) {
         stream_socket_enable_crypto($Listener, false);
      }
      if (function_exists('socket_import_stream')) {
         try {
            $Socket = socket_import_stream($Listener);
         }
         catch (Throwable) {
            return false;
         }
         if ($Socket === false) {
            return false;
         }
         if (
            socket_set_option($Socket, SOL_SOCKET, SO_KEEPALIVE, 1) === false
            || socket_set_option($Socket, SOL_TCP, TCP_NODELAY, 1) === false
         ) {
            return false;
         }
      }

      return true;
   }

   /**
    * Demote the process from root to the configured user and group.
    * No-op if not running as root or no user is configured.
    *
    * This is a security best practice to minimize the potential impact of vulnerabilities in the server code.
    * Only takes effect when running as root with user/group configured.
    *
    * @return void
    */
   protected function demote (): void
   {
      if ($this->demoted || $this->user === null || posix_getuid() !== 0) {
         return;
      }

      $userInfo = posix_getpwnam($this->user);
      if ($userInfo === false) {
         $this->Logger->log(error: '@\;User "' . $this->user . '" not found. Cannot drop privileges.@\;');
         exit(1);
      }

      $UID = $userInfo['uid'];
      $GID = $userInfo['gid'];

      // @ Resolve group
      if ($this->group !== null) {
         $groupInfo = posix_getgrnam($this->group);
         if ($groupInfo === false) {
            $this->Logger->log(error: '@\;Group "' . $this->group . '" not found. Cannot drop privileges.@\;');
            exit(1);
         }
         $GID = $groupInfo['gid'];
      }

      // @ Only the final master publishes process state. Workers can reach
      //   demote() while the root master is atomically replacing its PID file;
      //   letting every child chown/post-check that pathname creates a real
      //   save-vs-own inode race. Helpers and workers still drop privileges,
      //   while the master performs the one ownership handoff after save().
      if (
         $this->Process->level === 'master'
         && $this->Process->State->own($UID, $GID) === false
      ) {
         $this->Logger->log(error: '@\;Failed to hand process state to the configured runtime identity.@\;');
         exit(1);
      }

      // @ Drop: group first, then user (order matters!)
      if (posix_setgid($GID) === false) {
         $this->Logger->log(error: '@\;Failed to set GID to ' . $GID . '.@\;');
         exit(1);
      }

      if (posix_initgroups($this->user, $GID) === false) {
         $this->Logger->log(error: '@\;Failed to init groups for user "' . $this->user . '".@\;');
         exit(1);
      }

      if (posix_setuid($UID) === false) {
         $this->Logger->log(error: '@\;Failed to set UID to ' . $UID . '.@\;');
         exit(1);
      }

      $this->demoted = true;

      // @ The sinks store() withheld: installed NOW, as the runtime identity
      $this->settle();
   }

   /**
    * Master supervision tick — run once per master-loop iteration in every
    * mode (Daemon, Foreground, Interactive, Monitor): it supervises the
    * workers (`heed()`, then `revive()`) and services the live-log tap.
    * Nodes override it for periodic master-side duties (e.g. the HTTP
    * Auto-TLS renewal pump). Deliberately not Timer-based: Monitor mode
    * wipes the master timers (`Timer::del(0)`) when dropping to
    * Interactive, which would silently kill a Timer-driven check.
    */
   protected function tick (): void
   {
      // @ What the workers did and said — a recycle frees its slot now —
      //   then the reforks
      $this->heed();
      $this->revive();

      // @ Service the live-log tap (accepts/reaps/drains). Monitor drains through
      //   flush() instead — a second reader here would steal the viewer's frames.
      if ($this->Mode !== Modes::Monitor) {
         $this->LogTap?->pump();
      }
   }

   /**
    * Refork the slots queued since — a worker that died (`classify()`) or
    * one that began to recycle (`relieve()`). Runs from the master loops'
    * tick() — plain execution context — because a child forked inside
    * `pcntl_signal_dispatch()` inherits its busy flag and goes signal-deaf.
    */
   protected function revive (): void
   {
      // ? A stop owns the workers: nothing is reforked behind it
      if ($this->Process->stopping) {
         return;
      }

      $now = (int) hrtime(true);

      // @@ Refork every slot whose time has come
      foreach ($this->casualties as $deadIndex => $due) {
         // ? Backing off a crash loop or a refused fork
         if ($due > $now) {
            continue;
         }

         $Pair = self::pair();
         // ! Gated: the slot's previous worker still drains its recycle — its
         //   replacement may not recycle before it is gone (`permit()`), so a
         //   slot never holds more than one retiree
         $gated = in_array($deadIndex, $this->Process->Children->retirees, true);

         // ! `@`: a refused fork (EAGAIN under RLIMIT_NPROC or a cgroup
         //   pids.max, ENOMEM) must reach the -1 branch below, not become an
         //   ErrorException that ends the master and every serving worker
         $newPID = @pcntl_fork();

         // ? Refused: the slot stays queued and is retried in a second
         if ($newPID === -1) {
            if ($Pair !== false) {
               fclose($Pair[0]);
               fclose($Pair[1]);
            }
            $this->refusals++;
            if ($this->refusals === 1) {
               $errno = pcntl_get_last_error();
               $error = pcntl_strerror($errno);
               $this->Logger->log(
                  error: "Worker #{$deadIndex} could not be reforked: pcntl_fork() failed ({$errno}: {$error}); retrying every second...@.;"
               );
            }
            $this->casualties[$deadIndex] = $now + 1_000_000_000;

            return;
         }

         // # Child process (new worker)
         if ($newPID === 0) {
            if ($this->Process->descend($deadIndex) === false) {
               exit(1);
            }

            // @ Keep only its own beacon end — and none of the master's
            //   supervision state
            foreach ($this->Beacons as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
            $this->Beacons = [];
            $this->words = [];
            $this->deaths = [];
            $this->deadlines = [];
            if ($Pair !== false) {
               fclose($Pair[0]);
               $this->Beacon = $Pair[1];
            }
            self::$gated = $gated;

            // ! Off the console: a child forked under the armed prompt inherits
            //   readline's state — its PHP exit would put the operator's
            //   terminal back in cooked mode beneath the master's prompt, and
            //   libedit's signal handlers re-raise every signal they catch to
            //   the whole process group, the master included
            //   (a Daemon master closed STDIN at detach(): nothing to drop)
            $Console = null;
            if (is_resource(STDIN) && stream_isatty(STDIN)) {
               fclose(STDIN);
               $Console = fopen('/dev/null', 'r');
               // @ Drop the inherited prompt once fd 0 is /dev/null: readline's
               //   restore misses the terminal, and PHP's handlers take back
               //   the signal slots
               $this->Commands->disarm();
            }

            // @ Run the SAME boot body as the initial fork, so a recovered
            //   worker gets the node process title, the monitor sink, the
            //   `Worker::Boot` event and per-worker wiring (e.g. the WS
            //   cross-worker relay) — not a bare TCP loop with a stale title.
            $this->work($this->Process, $deadIndex);

            exit(0);
         }

         // # Master process
         unset($this->casualties[$deadIndex]);
         unset($this->words[$deadIndex]);
         if ($Pair !== false) {
            fclose($Pair[1]);
            stream_set_blocking($Pair[0], false);
            $this->Beacons[$deadIndex] = $Pair[0];
         }
         $this->refusals = 0;
         $this->Process->Children->push($newPID, $deadIndex);

         $this->Logger->log(notice: "Worker #{$deadIndex} recovered (new PID: {$newPID})@.;");

         $this->Process->State->save($this->describe());
      }
   }
   /**
    * Heed what the workers did and said since the last turn: classify the
    * deaths reaped meanwhile (`classify()`), kill the retirees past their
    * deadline (`expire()`) — a retiree gone either way lets its slot's
    * worker recycle (`permit()`) and leaves the persisted state — then read
    * the live workers' beacons — a recycle frees its slot for an immediate
    * refork (`poll()`). Forks nothing: `revive()` does, after it.
    *
    * Called from loop context alone — every master loop's `tick()`, and a
    * node's startup barrier (`ready()`, before `audit()`) — with SIGCHLD
    * blocked meanwhile: an asynchronous dispatch (Monitor mode) can never
    * reap a child while its slot is read or changed here.
    */
   protected function heed (): void
   {
      // ! The dispatch waits for the end of this turn
      $mask = [];
      pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $mask);

      try {
         $left = $this->classify();
         $left = $this->expire() || $left;
         // @ The retirees that left, out of the persisted state — once per
         //   turn. `check()` keeps a stop race from resurrecting a tombstone.
         if ($left && $this->Process->State->check()) {
            $this->Process->State->save($this->describe());
         }

         $this->poll();
      }
      finally {
         pcntl_sigprocmask(SIG_SETMASK, $mask);
      }
   }
   /**
    * The workers a startup barrier lost: of the PIDs it began with, the ones
    * that left the serving set without recycling. A worker that recycled
    * inside the barrier (`recycled`) served and left on purpose — its slot is
    * reforked once the barrier ends. Call `heed()` first, so this turn's
    * deaths are classified.
    *
    * @param array<int,int> $Workers Slot index => PID when the barrier began.
    *
    * @return array<int,int> The lost ones, slot index => PID.
    */
   protected function audit (array $Workers): array
   {
      return array_diff($Workers, $this->Process->Children->PIDs, array_keys($this->recycled));
   }
   /**
    * Classify the workers reaped since the last turn — recorded by the
    * SIGCHLD dispatch, or reaped here for a child it could not see yet (one
    * that died before the master tracked it). A retiree is logged and lets
    * its slot's worker recycle (`permit()`): its slot was reforked when it
    * began to recycle. A serving worker's last words (`hear()`) and exit
    * status tell a recycle from a crash, and its slot is queued for
    * `revive()` (`schedule()`). Inside the startup barrier a dead worker is
    * never reforked — `ready()` sees it lost — unless it recycled.
    *
    * @return bool Whether a retiree left.
    */
   private function classify (): bool
   {
      // @ What the dispatch has not reaped yet
      while ($dead = $this->Process->recover()) {
         $this->deaths[] = $dead;
      }
      // ?:
      if ($this->deaths === []) {
         return false;
      }

      // !
      $Deaths = $this->deaths;
      $this->deaths = [];
      $left = false;

      // @ The reaped workers can no longer release their own private
      //   credential artifacts — a hard kill never runs its exit path. The
      //   reaper owns that cleanup.
      $this->sweep();

      // @@
      foreach ($Deaths as [$index, $PID, $status, $retired]) {
         // ? A retiree: its slot was reforked when it began to recycle —
         //   reaped, never reforked a second time; its slot's worker may
         //   recycle now
         if ($retired) {
            unset($this->deadlines[$PID]);
            $left = true;
            $exited = pcntl_wifexited($status);
            $code = $exited ? pcntl_wexitstatus($status) : -1;
            if ($code === self::RECYCLE) {
               $this->Logger->log(notice: "Worker #{$index} (PID: {$PID}) recycled.@.;");
            }
            else {
               $end = $exited ? "with status {$code}" : 'by a signal';
               $this->Logger->log(
                  warning: "Worker #{$index} (PID: {$PID}) ended {$end} while draining its recycle; its replacement serves the slot.@.;"
               );
            }
            $this->permit($index);

            continue;
         }

         // ! A recycle is proved, not claimed: the worker served (its beacon
         //   said `!`), announced it (`R`) and exited with RECYCLE — an exit
         //   75 alone (at boot, from a handler) is a crash like any other
         [$served, $recycling] = $this->hear($index);
         $recycled = $served
            && $recycling
            && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === self::RECYCLE;

         // ? A worker lost inside the startup barrier is reaped, not reforked:
         //   the replacement would rebuild the same failing boot, and the
         //   node's `ready()` fails startup (`audit()`). One that recycled is
         //   not lost: its slot is reforked once the barrier ends.
         if ($this->starting) {
            if ($recycled === false) {
               $this->Logger->log(
                  warning: "Worker #{$index} (PID: {$PID}) died before startup completed.@.;"
               );

               continue;
            }

            $this->recycled[$PID] = $index;
         }

         $this->schedule($index, $PID, $served, $recycled);
      }

      // :
      return $left;
   }
   /**
    * Kill the retirees still draining past their deadline — `drainTimeout`
    * plus 5 s after they began to recycle, as `reload()` bounds its drain.
    * A handler that blocks (a sleep, a call without a timeout) keeps the
    * retiree's own drain timer from ever firing.
    *
    * @return bool Whether a retiree left.
    */
   private function expire (): bool
   {
      // ?:
      if ($this->deadlines === []) {
         return false;
      }

      // !
      $now = (int) hrtime(true);
      $left = false;

      // @@
      foreach ($this->deadlines as $PID => $deadline) {
         if ($deadline <= $now && $this->kill($PID)) {
            $left = true;
         }
      }

      // :
      return $left;
   }
   /**
    * Kill a retiree past its deadline: SIGKILL it, reap it now and let its
    * slot's worker recycle (`permit()`) — its replacement already serves the
    * slot, so nothing is reforked. Runs inside `heed()`, with SIGCHLD
    * blocked: the reap is this one's, never the dispatch's.
    *
    * @return bool Whether it left — killed, or ended on its own meanwhile.
    */
   private function kill (int $PID): bool
   {
      unset($this->deadlines[$PID]);

      // ?: Not a retiree (any more)
      $index = $this->Process->Children->retirees[$PID] ?? null;
      if ($index === null) {
         return false;
      }

      // @
      posix_kill($PID, SIGKILL);
      $status = 0;
      // ?: Not reaped (a signal cut the wait): the next turn reaps it
      if (pcntl_waitpid($PID, $status) !== $PID) {
         return false;
      }
      $this->Process->Children->remove($PID);

      // ?: It had ended on its own meanwhile: an ordinary retiree death,
      //    classified next turn
      if (pcntl_wifsignaled($status) === false || pcntl_wtermsig($status) !== SIGKILL) {
         $this->deaths[] = [$index, $PID, $status, true];

         return true;
      }

      // @
      $this->sweep();
      $this->Logger->log(
         warning: "Worker #{$index} (PID: {$PID}) killed, still draining past its deadline (drainTimeout + 5 s); its replacement serves the slot.@.;"
      );
      $this->permit($index);

      // :
      return true;
   }
   /**
    * Let a slot's serving worker recycle: the slot's retiree is gone —
    * reaped (`classify()`) or killed past its deadline (`kill()`). Its
    * replacement, forked while it still drained (`revive()`), may not
    * recycle before this go (`count()`), so a slot never holds more than its
    * serving worker and one retiree; the worker reads the go from its beacon
    * (`await()`). A slot whose worker is not forked yet has no beacon: that
    * worker, forked with no retiree in its slot, is never gated.
    */
   private function permit (int $index): void
   {
      $End = $this->Beacons[$index] ?? null;
      if (is_resource($End)) {
         @fwrite($End, 'G');
      }
   }
   /**
    * Read what the workers said on their beacons since the last turn.
    *
    * `!` — the worker entered its event loop: a later death of it is never
    * taken for a boot that fails. `R` — it began to recycle: it left the
    * accept set and drains, so its slot is reforked at once (`relieve()`) on
    * the same pre-bound listener while it finishes its in-flight work. A
    * beacon closed without `R` (the worker is gone) is closed here too, so
    * `rest()` never wakes on it again; its words wait for the reaper
    * (`hear()`).
    */
   private function poll (): void
   {
      // @@ Each serving worker's beacon, read from the live set on every pass
      //    (`relieve()` drops entries as it goes)
      foreach (array_keys($this->Beacons) as $index) {
         $End = $this->Beacons[$index] ?? null; // @phpstan-ignore nullCoalesce.offset (relieve() drops entries during this walk)
         // ? Dropped meanwhile, or closed under this walk
         if (is_resource($End) === false) {
            unset($this->Beacons[$index]);

            continue;
         }

         $said = @fread($End, 16);

         // ? Nothing new
         if ($said === false || $said === '') {
            if (feof($End)) {
               $this->words[$index] ??= '';
               unset($this->Beacons[$index]);
               fclose($End);
            }

            continue;
         }

         $prior = $this->words[$index] ?? '';
         $this->words[$index] = "{$prior}{$said}";

         if (str_contains($said, 'R')) {
            $this->relieve($index);
         }
      }
   }
   /**
    * Relieve the worker of a slot that began to recycle: it leaves the slot
    * — kept as a retiree, reaped without a second refork when it exits,
    * killed if it outlives its deadline (`expire()`) — and the slot is
    * queued for an immediate refork, outside the crash backoff. The
    * replacement inherits the slot's pre-bound listener, so the slot accepts
    * again while the retiree still drains: no window without a worker
    * accepting.
    *
    * One retiree per slot: the replacement is forked gated (`revive()`) —
    * past a limit before this retiree is gone, it serves on instead of
    * recycling, until the master's go (`permit()`). So a slot never holds
    * more than its serving worker and one retiree, and the retiree's
    * in-flight work keeps its whole drain: a client that keeps a retiree
    * busy delays the next recycle of its slot — never past the retiree's
    * deadline — and cannot multiply the processes.
    */
   private function relieve (int $index): void
   {
      // ? Not a serving worker any more (reaped meanwhile): its words wait
      //   for `hear()`
      $PID = $this->Process->Children->PIDs[$index] ?? 0;
      if ($PID === 0 || $this->Process->Children->retire($PID) === false) {
         return;
      }

      // @ Its beacon has said all it can
      $End = $this->Beacons[$index] ?? null;
      unset($this->Beacons[$index], $this->words[$index]);
      if (is_resource($End)) {
         fclose($End);
      }

      // ! Bounded like a reload drain
      $now = (int) hrtime(true);
      $this->deadlines[$PID] = $now + (max(0, self::$drainTimeout) + 5) * 1_000_000_000;
      // ? Inside the startup barrier: recycled, not lost (`audit()`)
      if ($this->starting) {
         $this->recycled[$PID] = $index;
      }

      // @ A worker that served ends any crash streak of its slot
      $this->streaks[$index] = 0;
      $this->Logger->log(notice: "Worker #{$index} (PID: {$PID}) recycling, forking its replacement...@.;");
      $this->casualties[$index] = $now;
   }
   /**
    * Read a dead worker's last words — what its beacon said before (`poll()`)
    * and what is left on it — and close it.
    *
    * @return array{bool,bool} [served, recycling] — whether it entered its
    *         event loop (`!`) and whether it began to recycle (`R`). A slot
    *         that never had a beacon (its pair was refused) counts as served,
    *         never as recycling: neither can be proved.
    */
   private function hear (int $index): array
   {
      $End = $this->Beacons[$index] ?? null;
      $words = $this->words[$index] ?? null;
      unset($this->Beacons[$index], $this->words[$index]);

      // ?: Never opened
      if ($End === null && $words === null) {
         return [true, false];
      }

      // @ What is left on it
      $words ??= '';
      if (is_resource($End)) {
         $words .= (string) @fread($End, 16);
         fclose($End);
      }

      // :
      return [str_contains($words, '!'), str_contains($words, 'R')];
   }
   /**
    * Wait up to `$microseconds` between two master loop turns: a signal or a
    * byte on any worker's beacon (a recycle beginning) ends the wait early,
    * so the next `tick()` forks a replacement without waiting out the turn.
    */
   private function rest (int $microseconds): void
   {
      // ! The open beacons
      $Beacons = [];
      foreach ($this->Beacons as $End) {
         if (is_resource($End)) {
            $Beacons[] = $End;
         }
      }
      // ?: None to wake on (Test mode, every pair refused)
      if ($Beacons === []) {
         usleep($microseconds);

         return;
      }

      // @ A signal interrupts the select (false): the loop dispatches it next
      $Writes = null;
      $Excepts = null;
      @stream_select($Beacons, $Writes, $Excepts, 0, $microseconds);
   }
   /**
    * Create one connected pair of Unix sockets the master builds before the
    * fork — a worker's beacon, a node's cross-worker bus: close-on-exec where
    * ext-sockets offers `SOCK_CLOEXEC`, so a process a worker's handler starts
    * (`proc_open()`, `exec()`) never inherits the worker's ends — it would
    * hold the pair open past the worker. Elsewhere a plain stream pair, whose
    * ends such a process inherits: PHP has no `fcntl()` to set `FD_CLOEXEC`
    * after.
    *
    * @param int $type `STREAM_SOCK_STREAM` (a byte stream: the beacons) or
    *        `STREAM_SOCK_DGRAM` (datagrams: a node's cross-worker bus).
    *
    * @return array<int,resource>|false The two ends, or false when refused.
    */
   protected static function pair (int $type = STREAM_SOCK_STREAM): array|false
   {
      // @ Close-on-exec
      if (defined('SOCK_CLOEXEC') && function_exists('socket_create_pair')) {
         $Sockets = [];
         if (@socket_create_pair(AF_UNIX, $type | constant('SOCK_CLOEXEC'), 0, $Sockets) === false) {
            return false;
         }
         $Master = socket_export_stream($Sockets[0]);
         $Worker = socket_export_stream($Sockets[1]);
         if ($Master === false || $Worker === false) {
            if (is_resource($Master)) {
               fclose($Master);
            }
            if (is_resource($Worker)) {
               fclose($Worker);
            }

            return false;
         }

         // :
         return [$Master, $Worker];
      }

      // :
      return @stream_socket_pair(STREAM_PF_UNIX, $type, STREAM_IPPROTO_IP);
   }
   /**
    * Queue the slot of a worker that died for revive(). Its first deaths
    * are reforked on the next loop turn; a slot whose workers keep dying
    * before their event loop — a boot that always fails — is reforked after
    * a delay that doubles per death, up to `REVIVE_CAP`. A recycled worker
    * whose exit came before the master read its `R` (see `poll()`) is no
    * death: it is logged as a recycle and reforked on the next loop turn,
    * outside the backoff. Called by `classify()`, so it never forks.
    *
    * @param bool $served Whether the worker entered its event loop (`hear()`).
    * @param bool $recycled Whether it ended a recycle (`hear()` and its exit status).
    */
   private function schedule (int $index, int $PID, bool $served, bool $recycled): void
   {
      $now = (int) hrtime(true);

      // ?: A recycle never extends the streak (one that served ends it, as
      //    any served exit does) and is never delayed
      if ($recycled) {
         if ($served) {
            $this->streaks[$index] = 0;
         }
         $this->Logger->log(notice: "Worker #{$index} (PID: {$PID}) recycled, reforking...@.;");
         $this->casualties[$index] = $now;

         return;
      }

      // @ A worker that died before its event loop (no byte on its beacon)
      //   extends the slot's streak; one that served resets it — a worker
      //   killed by a request is reforked at once, however young
      $streak = $served ? 0 : ($this->streaks[$index] ?? 0) + 1;
      $this->streaks[$index] = $streak;

      // ?: Not a crash loop: refork on the next loop turn
      if ($streak < self::REVIVE_BURST) {
         $this->Logger->log(warning: "Worker #{$index} (PID: {$PID}) crashed, reforking...@.;");
         $this->casualties[$index] = $now;

         return;
      }

      $delay = min(self::REVIVE_CAP, self::REVIVE_DELAY << min($streak - self::REVIVE_BURST, 8));
      $seconds = $delay / 1_000_000_000;
      $this->Logger->log(
         error: "Worker #{$index} (PID: {$PID}) died before serving {$streak} times in a row, reforking in {$seconds}s...@.;"
      );
      $this->casualties[$index] = $now + $delay;
   }

   /**
    * Fork the final daemon master before any server child exists.
    * The launcher exits; only the session-leading child returns.
    */
   protected function detach (): void
   {
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         $this->Logger->log(error: '@\;Failed to create the daemon readiness channel!@\;');
         exit(1);
      }

      $PID = pcntl_fork();
      if ($PID === -1) {
         fclose($Pair[0]);
         fclose($Pair[1]);
         $this->Logger->log(error: '@\;Failed to fork daemon process!@\;');
         exit(1);
      }

      if ($PID > 0) {
         $this->daemonized = true;
         // ! The launcher's exit is a handoff — the daemon owns the project now
         if (defined('BOOTGLY_PROJECT')) {
            $Project = BOOTGLY_PROJECT;
            $Project->detached = true;
         }
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         $ready = '';
         $deadline = microtime(true) + 30.0;
         while (strlen($ready) < 5 && microtime(true) < $deadline) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
               break;
            }
            $seconds = (int) $remaining;
            $microseconds = (int) (($remaining - $seconds) * 1_000_000);
            $read = [$Pair[0]];
            $write = null;
            $except = null;
            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
            if ($selected === false) {
               continue;
            }
            if ($selected === 0) {
               break;
            }
            $chunk = fread($Pair[0], 5 - strlen($ready));
            if ($chunk === false || ($chunk === '' && feof($Pair[0]))) {
               break;
            }
            $ready .= $chunk;
         }

         // ? A failing master ships the reason right after the 5-byte verdict
         $fault = '';
         if ($ready === 'fail!') {
            $drain = microtime(true) + 2.0;
            while (strlen($fault) < 1024 && microtime(true) < $drain) {
               $remaining = $drain - microtime(true);
               if ($remaining <= 0) {
                  break;
               }
               $seconds = (int) $remaining;
               $microseconds = (int) (($remaining - $seconds) * 1_000_000);
               $read = [$Pair[0]];
               $write = null;
               $except = null;
               $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
               if ($selected !== 1) {
                  break;
               }
               $chunk = fread($Pair[0], 1024 - strlen($fault));
               if ($chunk === false || ($chunk === '' && feof($Pair[0]))) {
                  break;
               }
               $fault .= $chunk;
            }
         }
         fclose($Pair[0]);

         if ($ready === 'ready') {
            $this->Logger->log(notice: '@\;Daemon started (PID: ' . $PID . ')@\;@.;');

            // @ Launch banner — the daemon terminal is detached, so the
            //   launcher renders it (the project hook owns the presentation)
            if ($this->onServerAdvertised !== null) {
               ($this->onServerAdvertised)($this);
            }

            exit(0);
         }

         $groupAlive = posix_kill(-$PID, 0);
         $masterAlive = posix_kill($PID, 0);
         if ($groupAlive) {
            posix_kill(-$PID, SIGTERM);
         }
         else if ($masterAlive) {
            posix_kill($PID, SIGTERM);
         }
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         $stopDeadline = microtime(true) + 2.0;
         while ($reaped === 0 && microtime(true) < $stopDeadline) {
            usleep(50000);
            $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         }
         if (posix_kill(-$PID, 0)) {
            posix_kill(-$PID, SIGKILL);
         }
         else if ($reaped === 0 && posix_kill($PID, 0)) {
            posix_kill($PID, SIGKILL);
         }
         if ($reaped === 0) {
            pcntl_waitpid($PID, $status);
         }
         // ! This launcher never owns the post-detach child lock. Acquire the
         //   exact stable inode before cleanup so a losing duplicate launch
         //   cannot tombstone the already-running winner's state.
         if ($this->Process->State->lock(LOCK_EX | LOCK_NB)) {
            $this->Process->State->clean();
         }
         if ($fault !== '') {
            $this->Logger->log(error: "@\;{$fault}@\;");
         }
         $this->Logger->log(error: '@\;Daemon startup failed before readiness was acknowledged.@\;');
         exit(1);
      }

      fclose($Pair[0]);
      $this->daemonReady = $Pair[1];

      if (posix_setsid() === -1) {
         $this->Logger->log(error: '@\;Failed to create daemon session!@\;');
         exit(1);
      }

      if ($this->Process->claim() === false) {
         $this->Logger->log(error: '@\;Failed to claim daemon process ownership!@\;');
         exit(1);
      }
      Display::show(Display::NONE);

      fclose(STDIN);
      fclose(STDOUT);
      fclose(STDERR);
      $stdin = fopen('/dev/null', 'r');
      $stdout = fopen('/dev/null', 'w');
      $stderr = fopen('/dev/null', 'w');
      foreach ([$stdin, $stdout, $stderr] as $Stream) {
         if (is_resource($Stream)) {
            $this->daemonStreams[] = $Stream;
         }
      }
   }

   /**
    * Advertise the bound endpoint, user friendly: the Local URL always and
    * the Network URL when the bind covers external interfaces. Call it from
    * an `Events::ServerAdvertised` hook to compose the project banner. Muted
    * on the Test runner and on fully muted output.
    */
   public function advertise (): void
   {
      // ? The Test runner and muted output keep the stream clean
      if ($this->Mode === Modes::Test || Display::$segments === Display::NONE) {
         return;
      }

      // ! Scheme — nodes set `socket` as `http`/`https://`/`ws`...; normalize
      $scheme = rtrim($this->socket ?? 'tcp', ':/');
      $host = $this->host ?? '0.0.0.0';
      $port = $this->port ?? 0;

      // ? Specific bind — a single address line
      if ($host !== '0.0.0.0' && $host !== '::') {
         $this->Logger->log(info: "  Listening on @#cyan:{$scheme}://{$host}:{$port}@;@.;");

         return;
      }

      // @ Wildcard bind — Local plus the machine Network address
      $this->Logger->log(info: "  Local:   @#cyan:{$scheme}://localhost:{$port}@;@.;");
      if ($this->network !== null) {
         $this->Logger->log(info: "  Network: @#cyan:{$scheme}://{$this->network}:{$port}@;@.;");
      }
   }

   /** Acknowledge complete daemon startup to the waiting launcher. */
   protected function announce (): void
   {
      if (is_resource($this->daemonReady) === false) {
         return;
      }

      $written = fwrite($this->daemonReady, 'ready');
      fclose($this->daemonReady);
      $this->daemonReady = null;
      if ($written !== 5) {
         $this->Logger->log(error: '@\;Daemon readiness acknowledgement failed.@\;');
         $this->stop();
      }
   }

   protected function daemonize (): void
   {
      $this->Status = Status::Running;

      $this->Logger->log(info: 'Running in Daemon mode (no UI)...@.;');

      // @ Daemon master loop (Status changes via signal handlers).
      //   Child exits are reaped only through `recover()` — by the SIGCHLD
      //   handler, or by `tick()` for one it missed — never by a raw
      //   waitpid here, which could steal a worker exit and lose its refork.
      while ($this->Status !== Status::Stopping) { // @phpstan-ignore notIdentical.alwaysTrue
         pcntl_signal_dispatch();

         // @ Master supervision tick (node overrides)
         $this->tick();

         $this->rest(500_000); // 0.5s at most
      }
   }
   protected function serve (): void
   {
      $this->Status = Status::Running;

      $this->Logger->log(info: '@\;Running in Foreground mode (no UI)...@\;@.;');

      // @ Master loop (no fork): stay in the foreground as the container/service
      //   process. Logs go to stdout and SIGTERM/SIGINT stop via signal handlers.
      //   Master PID is already this process and was saved before the dispatch.
      //   Child exits are reaped only through `recover()` — by the SIGCHLD
      //   handler, or by `tick()` for one it missed — never by a raw
      //   waitpid here, which could steal a worker exit and lose its refork.
      while ($this->Status !== Status::Stopping) { // @phpstan-ignore notIdentical.alwaysTrue
         pcntl_signal_dispatch();

         // @ Master supervision tick (node overrides)
         $this->tick();

         $this->rest(500_000); // 0.5s at most
      }
   }
   protected function interacting (): void
   {
      // ! Running — unless paused: back from Monitor, a paused server stays
      //   paused (its workers do, and a replacement boots so), until `resume`
      if ($this->Status !== Status::Paused) {
         $this->Status = Status::Running;
      }

      Display::show(Display::MESSAGE);

      $this->Logger->log(info: '@\;Entering in Interactive mode...@\;');
      $this->Logger->log(debug: '>_ Type `@#Green:stop@;` to stop the Server or `@#Green:help@;` to list commands.@\;');
      $this->Logger->log(debug: '>_ Type `@#Green:monitor@;` to enter in Monitor mode.@\;');
      // ? Readline edits a terminal only (without it the console still reads lines)
      if ($this->Commands->editing) {
         $this->Logger->log(notice: '>_ Autocompletion and history enabled.@\\\;');
      }

      // ! Back from Monitor, the raw-mode Input left its own SIGINT/SIGTERM
      //   exits (exit 130/143, never stop()) and async signals behind: the
      //   master's handlers and manual dispatch come back first
      pcntl_async_signals(false);
      $this->Process->Signals->install(self::SIGNALS);

      // ! The prompt never blocks the master: it waits for input at most
      //   0.5 s and any signal cuts the wait short, so signals are dispatched
      //   and tick() runs (worker reforks, Auto-TLS renewal) while the
      //   operator is idle.
      //   `Stopping` is the only terminal status. `Paused` must NOT end the
      //   prompt: the master is the control channel, so it keeps dispatching
      //   signals, keeps supervising (a worker that dies while paused is
      //   still reforked) and keeps the prompt alive — which is the only way
      //   `resume` can ever be typed. Pausing acts on the workers, which
      //   drop their accept registration in `pause()`.
      $Supervise = function (): int|false {
         pcntl_signal_dispatch();
         $PIDs = $this->Process->Children->PIDs;
         $this->tick();

         // @ A signal that landed during tick() — a SIGCHLD, a stop — is
         //   handled now, not one wait later
         pcntl_signal_dispatch();

         // ?: Monitor, or stopping
         if ($this->Mode !== Modes::Interactive || $this->Status === Status::Stopping) {
            return false;
         }

         // : Wait 0.5 s at most, never past the next queued refork (0 polls
         //   one already due); after the workers changed, re-check soon — a
         //   SIGCHLD can still land between that dispatch and the wait,
         //   which it would not cut short
         $wait = $this->Process->Children->PIDs === $PIDs && $this->deaths === []
            ? 500_000
            : 50_000;
         // ? Recycling on: this wait cannot wake on a beacon, so look at them
         //   often — a recycle's replacement is forked while it drains
         if (self::$maxRequests > 0 || self::$maxMemory > 0) {
            $wait = min($wait, 50_000);
         }
         $now = (int) hrtime(true);
         foreach ($this->casualties as $due) {
            $wait = min($wait, max(0, intdiv($due - $now, 1_000)));
         }

         return $wait;
      };
      foreach ($this->Commands->prompting($Supervise) as $input) {
         $interact = $this->Commands->execute($input);
         $this->Logger->log(debug: '@\;');
         if ($interact === false) {
            usleep(100000 * $this->workers);
         }
      }

      // ? The terminal ended (Ctrl-D, a hangup) while nothing else ends the
      //   console: stop, as a typed `stop` would
      if ($this->Mode === Modes::Interactive && $this->Status !== Status::Stopping) {
         $this->stop();

         return;
      }

      if ($this->Mode === Modes::Monitor) {
         $this->monitoring();
      }
   }
   /**
    * Open the live-log pipe before forking so workers inherit it — in EVERY mode
    * except Test: the Monitor drains it into its viewer, and `logs -f` sessions
    * drain it through the tap hub. One socketpair at startup is the whole cost;
    * records only flow while `Logger::$Tap` is armed.
    */
   protected function pipe (): void
   {
      if ($this->Mode !== Modes::Test) {
         // One JSON record per datagram: nonblocking pressure drops a whole
         // record instead of exposing an unterminated stream prefix.
         $this->LogPipe = new IPCPipe(STREAM_SOCK_DGRAM);
         $this->LogPipe->open();
      }
   }
   /**
    * Publish the live-log tap: a per-instance unix socket external `logs -f`
    * sessions attach to. Master-only, post-fork (workers inherit nothing here),
    * pre-demote (binding in `storage/pids/` needs the launch privileges).
    *
    * Attach arms `Logger::$Tap` here and in every worker (via the command channel);
    * detach disarms — nobody attached means no writes and no measurable cost.
    */
   protected function tap (): void
   {
      // ? No tap for suite-embedded servers, and none without the pipe
      if ($this->Mode === Modes::Test || $this->LogPipe === null) {
         return;
      }

      $Tap = new Tap(path: $this->Process->State->tapFile, Pipe: $this->LogPipe);
      if ($Tap->open() === false) {
         $this->Logger->log(notice: 'Live-log tap unavailable (socket bind failed).@.;');
         return;
      }

      // ! Root boot: hand the socket to the configured runtime identity so the
      //   demoted operator flow can attach (mirrors the state-file delegation).
      //   Through hand(): the pathname sits in a directory the runtime identity
      //   owns after the first boot, and a chown() that followed a link there
      //   would hand it whatever the link points at.
      if (posix_getuid() === 0 && $this->user !== null) {
         $userInfo = posix_getpwnam($this->user);
         if ($userInfo !== false) {
            $GID = (int) $userInfo['gid'];
            if ($this->group !== null) {
               $groupInfo = posix_getgrnam($this->group);
               if ($groupInfo !== false) {
                  $GID = (int) $groupInfo['gid'];
               }
            }
            if ($this->hand($Tap->path, (int) $userInfo['uid'], $GID, 0140000) === false) {
               $this->Logger->log(warning: "The live-log tap socket was not handed to {$this->user}: not a plain socket — `logs -f` cannot attach.@.;");
            }
         }
      }

      $Tap->onAttach = function (): void {
         // @ Arm the master (Monitor already feeds the pipe through sink())
         if ($this->Mode !== Modes::Monitor && $this->LogPipe !== null) {
            Logger::$Tap ??= new PipeHandler($this->LogPipe);
         }
         // @ Arm every worker. The command slot is last-write-wins: an operator
         //   command typed inside the fan-out window can eat this one, leaving a
         //   split fleet until the session count next crosses 0↔1 — transient,
         //   self-healing, and bounded by the signal fan-out (~0.1s per worker).
         $this->Commands->save('log on')
            && $this->Process->Signals->send(SIGUSR1, master: false, children: true);
      };
      $Tap->onDetach = function (): void {
         // ? Monitor keeps its tap — it is the TUI's food
         if ($this->Mode !== Modes::Monitor) {
            Logger::$Tap = null;
            $this->Commands->save('log off')
               && $this->Process->Signals->send(SIGUSR1, master: false, children: true);
         }
      };

      $this->LogTap = $Tap;
   }
   /**
    * Route this process's logs into the Monitor pipe and silence stdout (Monitor mode only).
    *
    * Applied to both the master and every worker after fork, so all channels stream to the viewer.
    */
   protected function sink (): void
   {
      if ($this->Mode === Modes::Monitor && $this->LogPipe !== null) {
         Display::show(Display::NONE);
         Logger::$Tap = new PipeHandler($this->LogPipe);
      }
   }
   /**
    * Drain one bounded Monitor batch so the outer loop always regains control.
    *
    * @return int Number of complete frames delivered to the viewer.
    */
   protected function flush (LogsViewer $Viewer): int
   {
      // ? One drain point: with the tap hub up, it feeds the viewer AND the
      //   attached `logs -f` sessions from the same read.
      if ($this->LogTap !== null) {
         return $this->LogTap->pump($Viewer);
      }

      if ($this->LogPipe === null) {
         return 0;
      }

      $frames = 0;
      for (; $frames < self::LOG_DRAIN_FRAMES; $frames++) {
         $chunk = $this->LogPipe->read(PipeHandler::MAX_FRAME_BYTES);
         if ($chunk === false || $chunk === '') {
            break;
         }
         $Viewer->feed($chunk);
      }

      return $frames;
   }
   /**
    * Monitor mode: a full-screen, non-blocking live log viewer.
    *
    * Master + workers stream Records into a pipe; this loop drains them into a filterable viewer,
    * reads keystrokes, and redraws — replacing the old blocking `pcntl_wait` status dashboard.
    */
   protected function monitoring (): void
   {
      // ! Running — unless paused: a paused server entering Monitor stays
      //   paused (its workers do, and a replacement boots so), until `resume`
      if ($this->Status !== Status::Paused) {
         $this->Status = Status::Running;
      }

      // @ Route master logs into the pipe + silence stdout
      //   NOTE: file-change auto-reload (watch the project on disk → reload()) is a
      //   follow-up; the previous SAPI::check() watcher was a dead no-op (it watched
      //   SAPI::$production, which no project ever sets). `project reload` (SIGUSR2)
      //   is the working, canonical trigger — see reload().
      $this->sink();

      $Output = CLI->Terminal->Output;
      $Input = CLI->Terminal->Input;

      // @ Enter full-screen TUI (alternate screen buffer)
      $Output->write("\e[?1049h\e[2J\e[H");
      $Output->Cursor->hide();
      $Input->configure(blocking: false, canonical: false, echo: false);

      // @ Always restore the terminal on exit — covers SIGINT/SIGTERM/`project stop` paths
      //   that terminate from the signal handler and never reach the teardown below.
      //   Without this the TTY stays in raw mode (no echo) after the server stops.
      //   Only in this process: a worker forked meanwhile inherits the hook,
      //   and its exit must not reset the terminal the master still drives.
      $owner = getmypid();
      register_shutdown_function(static function () use ($Input, $Output, $owner): void {
         // ?
         if (getmypid() !== $owner) {
            return;
         }

         $Input->configure(blocking: true, canonical: true, echo: true);
         $Output->Cursor->show();
         $Output->write("\e[?1049l");
      });

      // @ Refresh terminal size on resize (SIGWINCH)
      pcntl_signal(SIGWINCH, static function (): void {
         [$columns, $lines] = Screen::measure();

         Terminal::$width = $columns;
         Terminal::$height = $lines;
      });

      $Viewer = new LogsViewer($Input, $Output);

      // @ Loop
      // ? Same invariant as `interacting()`: only `Stopping` ends the loop, so a
      //   paused master keeps dispatching signals and supervising its workers.
      while ($this->Mode === Modes::Monitor && $this->Status !== Status::Stopping) {
         // @ Dispatch pending signals (reforks, reload, shutdown, resize)
         pcntl_signal_dispatch();

         // @ Master supervision tick (node overrides)
         $this->tick();

         // @ Drain worker + master logs from the pipe
         $this->flush($Viewer);

         // @ Handle one keystroke (non-blocking)
         $key = $Input->read(8);
         if ($key !== false && $key !== '') {
            if ($Viewer->control($key) === false) {
               $this->Mode = Modes::Interactive;
               break;
            }
         }

         // @ Redraw + throttle (~30 fps)
         $Viewer->render();
         usleep(30000);
      }

      // @ Leave full-screen TUI + restore terminal
      pcntl_signal(SIGWINCH, SIG_DFL);
      $Input->configure(blocking: true, canonical: true, echo: true);
      $Output->Cursor->show();
      $Output->write("\e[?1049l");

      // @ Restore normal logging
      Logger::$Tap = null;
      Display::show(Display::MESSAGE);

      // @ Reconcile the tap with the Monitor exit: with sessions still attached the
      //   master re-arms (records keep flowing through tick()'s pump); with none,
      //   workers disarm too — Monitor's sink() had armed them unconditionally.
      if ($this->LogTap !== null && $this->Mode !== Modes::Monitor) {
         if ($this->LogTap->attached > 0 && $this->LogPipe !== null) {
            Logger::$Tap = new PipeHandler($this->LogPipe);
         }
         else {
            $this->Commands->save('log off')
               && $this->Process->Signals->send(SIGUSR1, master: false, children: true);
         }
      }

      // @ Enter Interactive mode if requested
      if ($this->Mode === Modes::Interactive) {
         Timer::del(0);
         $this->interacting();
      }
   }

   /**
    * Replace the SSL context options of the live listening socket
    * (hot certificate swap).
    *
    * `stream_socket_enable_crypto()` reads the listening socket's context
    * at every handshake, so subsequent accepted connections present the new
    * credentials; established connections keep the old ones until they
    * reconnect. In the master (no bound socket) only the stored
    * configuration is synchronized.
    *
    * @param array<string,mixed> $secure New SSL stream-context options.
    * @param null|array<string,mixed> $hashes Expected
    *        SHA-256 digests from a fully validated credential generation.
    */
   public function swap (#[SensitiveParameter] array $secure, null|array $hashes = null): bool
   {
      if (
         $hashes !== null
         && (
            is_string($hashes['certificate'] ?? null) === false
            || array_key_exists('key', $hashes) === false
            || (($hashes['key'] ?? null) !== null && is_string($hashes['key']) === false)
         )
      ) {
         return false;
      }
      /** @var null|array{certificate:string,key:null|string} $hashes */

      // ! The validated store path is never installed directly. PHP retains
      //   `local_cert`/`local_pk` as pathnames and opens them again for future
      //   handshakes, so replacing a store file after ACK would otherwise
      //   replace the live identity without another swap. Seal exact bounded
      //   bytes into a private, generation-local artifact and keep its
      //   read-only descriptors alive for the complete local generation.
      $sealed = null;
      if (is_string($secure['local_cert'] ?? null)) {
         $sealed = $this->seal($secure, $hashes);
         if ($sealed === null) {
            return false;
         }
         $secure = $sealed['secure'];
      }

      // ? Master / unbound socket: synchronize only after validating the
      //   exact bytes selected by the generation snapshot above.
      if (is_resource($this->Socket ?? null) === false) { // @phpstan-ignore nullCoalesce.property
         $this->secure = $secure;
         if (isset(self::$context) === false) {
            self::$context = [];
         }
         self::$context['ssl'] = $secure;
         $previous = $this->credential;
         $this->credential = $sealed['credential'] ?? null;
         $this->release($previous);

         return true;
      }

      // @ Apply on the live listening socket in ONE call — the stored
      //   configuration only advances when the application landed
      $previousOptions = stream_context_get_options($this->Socket)['ssl'] ?? [];
      if (stream_context_set_options($this->Socket, ['ssl' => $secure]) === false) { // @phpstan-ignore identical.alwaysFalse (defensive: the stub pins `true`, the engine may still refuse)
         $this->release($sealed['credential'] ?? null);
         return false;
      }
      $applied = stream_context_get_options($this->Socket)['ssl'] ?? null;
      if (
         is_array($applied) === false
         || ($applied['local_cert'] ?? null) !== ($secure['local_cert'] ?? null)
         || ($applied['local_pk'] ?? null) !== ($secure['local_pk'] ?? null)
      ) {
         stream_context_set_options($this->Socket, ['ssl' => $previousOptions]);
         $this->release($sealed['credential'] ?? null);
         return false;
      }

      // @ Synchronize the stored configuration
      $this->secure = $secure;
      self::$context['ssl'] = $secure;
      $previous = $this->credential;
      $this->credential = $sealed['credential'] ?? null;
      $this->release($previous);

      // :
      return true;
   }

   /**
    * Copy, verify and probe one credential into a private per-process
    * artifact. Reads use the same caps as the certificate store.
    *
    * @param array<string,mixed> $secure
    * @param null|array{certificate:string,key:null|string} $hashes
    * @return null|array{
    *    secure:array<string,mixed>,
    *    credential:array{directory:string,files:array<int,string>,handles:array<int,resource>}
    * }
    */
   private function seal (#[SensitiveParameter] array $secure, null|array $hashes): null|array
   {
      $certificate = $secure['local_cert'] ?? null;
      if (is_string($certificate) === false) {
         return null;
      }
      $leaf = @file_get_contents($certificate, false, null, 0, 1048577);
      if (is_string($leaf) === false || strlen($leaf) > 1048576) {
         return null;
      }

      $key = $secure['local_pk'] ?? null;
      if ($key !== null && is_string($key) === false) {
         return null;
      }
      $private = is_string($key)
         ? @file_get_contents($key, false, null, 0, 65537)
         : $leaf;
      if (
         is_string($private) === false
         || (is_string($key) && strlen($private) > 65536)
      ) {
         return null;
      }
      if (
         $hashes !== null
         && (
            hash('sha256', $leaf) !== $hashes['certificate']
            || (is_string($key) && hash('sha256', $private) !== $hashes['key'])
            || (is_string($key) === false && $hashes['key'] !== null)
         )
      ) {
         return null;
      }

      $passphrase = $secure['passphrase'] ?? null;
      $pair = is_string($passphrase) && $passphrase !== ''
         ? [$private, $passphrase]
         : $private;
      if (openssl_x509_check_private_key($leaf, $pair) === false) {
         return null;
      }

      try {
         $this->sweep();
         $directory = rtrim(sys_get_temp_dir(), '/')
            . '/bootgly-tls-' . posix_getpid() . '-' . bin2hex(random_bytes(16));
      }
      catch (Throwable) {
         return null;
      }
      if (mkdir($directory, 0700) === false) {
         return null;
      }

      $files = ["{$directory}/certificate.pem"];
      $Handles = [];
      $CertificateHandle = $this->persist($files[0], $leaf);
      if (is_resource($CertificateHandle) === false) {
         $this->release(['directory' => $directory, 'files' => $files, 'handles' => []]);
         return null;
      }
      $Handles[] = $CertificateHandle;
      $sealed = $secure;
      $sealed['local_cert'] = $files[0];

      if (is_string($key)) {
         $files[] = "{$directory}/private-key.pem";
         $KeyHandle = $this->persist($files[1], $private);
         if (is_resource($KeyHandle) === false) {
            $this->release(['directory' => $directory, 'files' => $files, 'handles' => $Handles]);
            return null;
         }
         $Handles[] = $KeyHandle;
         $sealed['local_pk'] = $files[1];
      }

      if (chmod($directory, 0500) === false || $this->probe($sealed, $leaf) === false) {
         $this->release(['directory' => $directory, 'files' => $files, 'handles' => $Handles]);
         return null;
      }

      return [
         'secure' => $sealed,
         'credential' => [
            'directory' => $directory,
            'files' => $files,
            'handles' => $Handles
         ]
      ];
   }

   /** Remove private credential artifacts left by dead local processes. */
   private function sweep (): void
   {
      $base = rtrim(sys_get_temp_dir(), '/') . '/';
      foreach (glob("{$base}bootgly-tls-*") ?: [] as $directory) {
         $name = basename($directory);
         if (
            preg_match('/^bootgly-tls-(\d+)-[a-f0-9]{32}$/', $name, $matches) !== 1
            || is_link($directory)
            || is_dir($directory) === false
         ) {
            continue;
         }
         $metadata = @lstat($directory);
         if (is_array($metadata) === false || $metadata['uid'] !== posix_getuid()) {
            continue;
         }

         $PID = (int) $matches[1];
         $status = @file_get_contents("/proc/{$PID}/status", false, null, 0, 4097);
         if (
            (is_string($status) && preg_match('/^State:\s+Z/m', $status) !== 1)
            || (is_string($status) === false && posix_kill($PID, 0))
         ) {
            continue;
         }

         $entries = @scandir($directory);
         if ($entries === false) {
            continue;
         }
         $files = [];
         $safe = true;
         foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            if ($entry !== 'certificate.pem' && $entry !== 'private-key.pem') {
               $safe = false;
               break;
            }
            $files[] = "{$directory}/{$entry}";
         }
         if ($safe === false) {
            continue;
         }

         @chmod($directory, 0700);
         foreach ($files as $file) {
            @unlink($file);
         }
         @rmdir($directory);
      }
   }

   /**
    * Create one complete read-only artifact and retain a read descriptor.
    *
    * @return resource|false
    */
   private function persist (string $file, #[SensitiveParameter] string $contents)
   {
      // 0666 & ~0266 = 0400. The writable descriptor can still receive the
      // verified bytes, while no pathname-based chmod race is introduced.
      $previousMask = umask(0266);
      try {
         $Handle = @fopen($file, 'x+b');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return false;
      }

      $complete = false;
      try {
         $length = strlen($contents);
         $offset = 0;
         while ($offset < $length) {
            $written = fwrite($Handle, substr($contents, $offset));
            if ($written === false || $written === 0) {
               break;
            }
            $offset += $written;
         }
         $complete = $offset === $length
            && fflush($Handle)
            && (!function_exists('fsync') || fsync($Handle));
      }
      finally {
         fclose($Handle);
      }

      if ($complete === false) {
         @unlink($file);
         return false;
      }

      return @fopen($file, 'rb');
   }

   /**
    * Release one superseded per-process credential artifact.
    *
    * @param null|array{directory:string,files:array<int,string>,handles:array<int,resource>} $credential
    */
   private function release (null|array $credential): void
   {
      if ($credential === null) {
         return;
      }
      foreach ($credential['handles'] as $Handle) {
         is_resource($Handle) && fclose($Handle);
      }
      @chmod($credential['directory'], 0700);
      foreach ($credential['files'] as $file) {
         @chmod($file, 0600);
         @unlink($file);
      }
      @rmdir($credential['directory']);
   }

   /**
    * Complete a local loopback TLS handshake with the candidate context.
    * This proves OpenSSL can load and present the selected credentials; a
    * successful context mutation alone does not prove the next handshake.
    *
    * @param array<string,mixed> $secure
    */
   private function probe (#[SensitiveParameter] array $secure, string $certificate): bool
   {
      $ServerContext = stream_context_create(['ssl' => $secure]);
      $ClientContext = stream_context_create([
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'capture_peer_cert' => true
         ]
      ]);
      $Listener = @stream_socket_server(
         'tcp://127.0.0.1:0',
         $code,
         $message,
         STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         $ServerContext
      );
      if ($Listener === false) {
         return false;
      }

      $Server = false;
      $Client = false;
      try {
         $address = stream_socket_get_name($Listener, false);
         if (is_string($address) === false || $address === '') {
            return false;
         }
         $Client = @stream_socket_client(
            "tcp://{$address}",
            $code,
            $message,
            2.0,
            STREAM_CLIENT_CONNECT,
            $ClientContext
         );
         $Server = @stream_socket_accept($Listener, 2.0);
         if ($Client === false || $Server === false) {
            return false;
         }

         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);

         $served = 0;
         $connected = 0;
         $deadline = microtime(true) + 2.0;
         while (microtime(true) < $deadline) {
            if ($served !== true) {
               $served = @stream_socket_enable_crypto(
                  $Server,
                  true,
                  STREAM_CRYPTO_METHOD_TLS_SERVER
               );
               if ($served === false) {
                  return false;
               }
            }
            if ($connected !== true) {
               $connected = @stream_socket_enable_crypto(
                  $Client,
                  true,
                  STREAM_CRYPTO_METHOD_TLS_CLIENT
               );
               if ($connected === false) {
                  return false;
               }
            }
            if ($served === true && $connected === true) {
               break;
            }
            usleep(1000);
         }
         if ($served !== true || $connected !== true) {
            return false;
         }

         $Peer = stream_context_get_options($Client)['ssl']['peer_certificate'] ?? null;
         $expected = openssl_x509_fingerprint($certificate, 'sha256');
         $actual = $Peer !== null
            ? openssl_x509_fingerprint($Peer, 'sha256')
            : false;

         return is_string($expected) && $expected !== '' && $actual === $expected;
      }
      finally {
         fclose($Listener);
         is_resource($Server) && fclose($Server);
         is_resource($Client) && fclose($Client);
      }
   }

   public function close (): bool
   {
      try {
         $closed = @fclose($this->Socket);
      }
      catch (Throwable) {
         $closed = false;
      }

      if ($closed === false) {
         $this->Logger->log(debug: '@\;Failed to close $this->Socket!');
      }

      return $closed;
   }

   public function resume (): bool
   {
      if ($this->Status !== Status::Paused) {
         match ($this->Process->level) {
            'master' => $this->Logger->log(error: "Server needs to be paused to resume!@\\;"),
            'child' => null,
            default => null
         };

         return false;
      }

      $children = (string) count($this->Process->Children->PIDs);
      if ($this->Process->level === 'master') {
         $this->Logger->log(critical: "Resuming {$children} worker(s)... @\\;");
      }

      // ? A worker's listener re-enters its selector. pause() freed that entry,
      //   and dependency waits may have taken it since: refused, the worker
      //   would report Running while nobody accepts. It stays Paused and
      //   retries every second — the waits end within their deadlines, and no
      //   client arrives while it is paused.
      if (
         $this->Process->level === 'child'
         && self::$Event->add($this->Socket, self::$Event::EVENT_CONNECT, true) === false
      ) {
         $this->Logger->log(critical: 'Worker listener refused by the selector on resume; retrying every second...@\\;');

         // ! One chain at a time: a later resume() or pause() takes it over
         if ($this->retry !== null) {
            self::$Event->cancel($this->retry);
         }

         $Retry = null;
         $Retry = function () use (&$Retry): void {
            // ? Stopped, or resumed by another route, meanwhile
            if ($this->Status !== Status::Paused) {
               $this->retry = null;

               return;
            }

            if (self::$Event->add($this->Socket, self::$Event::EVENT_CONNECT, true)) {
               $this->retry = null;
               $this->Status = Status::Running;

               return;
            }

            $this->retry = self::$Event->defer(microtime(true) + 1.0, $Retry);
         };
         $this->retry = self::$Event->defer(microtime(true) + 1.0, $Retry);

         return false;
      }

      // ! Back in: a retry a refused resume() left armed has nothing to do
      if ($this->retry !== null) {
         self::$Event->cancel($this->retry);
         $this->retry = null;
      }

      $this->Status = Status::Running;

      if ($this->Process->level === 'master') {
         // @ Resume the workers too — the signal leg lives HERE, not in the
         //   typed command, so a direct SIGCONT resumes the same server the
         //   console does. A worker resumed twice hits resume()'s Status
         //   guard and no-ops.
         $this->Process->Signals->send(SIGCONT, master: false);

         // @ Republish the state so `project show` stops reporting the pause.
         //   `check()` keeps a shutdown race from resurrecting a tombstone.
         if ($this->Process->State->check()) {
            $this->Process->State->save($this->describe());
         }
      }

      return true;
   }
   public function pause (): bool
   {
      // ? A refused resume() left a retry armed (only ever while Paused, or
      //   Stopping meanwhile): a pause cancels it, and a paused worker stays
      //   paused — the pause stands.
      if ($this->retry !== null) {
         self::$Event->cancel($this->retry);
         $this->retry = null;

         if ($this->Status === Status::Paused) {
            return true;
         }
      }

      if ($this->Status !== Status::Running) {
         match ($this->Process->level) {
            'master' => $this->Logger->log(error: "Server needs to be running to pause!@\\;"),
            'child' => null,
            default => null
         };

         return false;
      }

      $children = (string) count($this->Process->Children->PIDs);
      match ($this->Process->level) {
         'master' => $this->Logger->log(critical: "Pausing {$children} worker(s)... @\\;"),
         'child' => self::$Event->del($this->Socket, self::$Event::EVENT_CONNECT),
         default => null
      };

      $this->Status = Status::Paused;

      if ($this->Process->level === 'master') {
         // @ Pause the workers too: they own the accept registration, and
         //   dropping it is the actual pause. The signal leg lives HERE — not
         //   in the typed command — so a direct `kill -TSTP <master>` pauses
         //   the same server the console does, instead of depending on
         //   libreadline's job-control re-raise reaching the process group by
         //   accident (measured: it stops innocent same-group processes and
         //   misses whenever the prompt is detached).
         $this->Process->Signals->send(SIGTSTP, master: false);

         // @ Republish the state so `project show` reports the pause.
         //   `check()` keeps a shutdown race from resurrecting a tombstone.
         if ($this->Process->State->check()) {
            $this->Process->State->save($this->describe());
         }
      }

      return true;
   }
   public function stop (): void
   {
      // # Hook — the server is stopping (master only, before teardown). Set by
      //   the node `on(Events::ServerStopped, ...)`.
      if ($this->onServerStopped !== null && $this->Process->level === 'master') {
         ($this->onServerStopped)($this);
      }

      // @ Events — process shutting down (guarded: zero-alloc when no listeners)
      // ! A listener that throws must not keep the process from stopping:
      //   the failure is reported and the stop goes on
      $Emitter = Emitter::$Instance;
      try {
         $Emitter->check(Worker::Shutdown) && $Emitter->emit(Worker::Shutdown, $this->Process->level);
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'server.stop']);
      }

      $this->Status = Status::Stopping;
      $this->Process->stopping = true;

      Display::show(Display::MESSAGE);

      switch ($this->Process->level) {
         case 'master':
            // ! The serving workers, and the retirees still draining a recycle
            $children = (string) count($this->Process->Children->PIDs);
            $retirees = count($this->Process->Children->retirees);
            $retiring = $retirees > 0 ? " and {$retirees} retiring" : '';
            $this->Logger->log(critical: "Stopping {$children} worker(s){$retiring}...@\\;");

            $this->Process->Children->terminate();

            // @ The supervision state of the stopped workers (a Test-mode
            //   master lives on)
            foreach ($this->Beacons as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
            $this->Beacons = [];
            $this->words = [];
            $this->deaths = [];
            $this->deadlines = [];

            $this->Logger->log(critical: "{$children} worker(s){$retiring} stopped!@\\;");

            foreach ($this->Listeners as $Listener) {
               fclose($Listener);
            }
            $this->Listeners = [];

            // @ Tear down the live-log tap (sessions closed, pathname removed)
            $this->LogTap?->close();
            $this->LogTap = null;

            // @ Clean all per-project state files
            $this->Process->State->clean();

            // @ The node's own state of the stopped workers
            $this->conclude();

            // ? Test servers share the process with the native suite runner.
            //   Stopping one must return control instead of terminating every
            //   suite that follows it.
            if ($this->Mode === Modes::Test) {
               break;
            }

            $CI_CD = Environment::get('GITHUB_ACTIONS')
               || Environment::get('TRAVIS')
               || Environment::get('CIRCLECI')
               || Environment::get('GITLAB_CI')
               || Environment::get('GIT_EXEC_PATH'); // Git Hooks?
            if ($this->Mode === Modes::Foreground && $CI_CD) {
               break;
            }

            // ? `exit()` skips `finally`, so `interacting()`'s cleanup never
            //   runs on this path. Disarm the prompt (a no-op when none is
            //   installed — a typed `stop` already disarmed it) or the master
            //   shuts down with the callback handler live and stale sigaction
            //   slots. Covers Ctrl+C/SIGTERM, whose dispatch runs with the
            //   prompt installed.
            $this->Commands->disarm();

            exit(0);
         case 'child':
            // @ Resident protocols leave before the process does — best
            //   effort: what the socket does not take at once is lost
            $this->dismiss();

            // : A recycle tells the master it retired on purpose
            exit(self::$recycling ? self::RECYCLE : 0);
      }
   }

   /**
    * Count one dispatch of this worker toward its recycle.
    *
    * The node calls it once per dispatch — what one is belongs to the node
    * (`DISPATCH`): every accepted connection for TCP and WebSocket (counted by
    * the transport), every complete request for HTTP (keep-alive requests on
    * one connection count one each). Past the worker's own limit (drawn from
    * `maxRequests` ± `jitter` when it booted), or past `maxMemory` bytes of
    * real memory, the worker recycles: it stops counting and raises SIGQUIT
    * on itself, so once this dispatch returns it drains (`drain()`): it tells
    * the master — which forks its replacement on the slot's listener at once
    * — leaves the accept set, hands back its idle connections, finishes its
    * in-flight work and exits with `RECYCLE`.
    *
    * A slot keeps one draining worker at most: a worker forked while its
    * slot's previous worker still drained (`$gated`) stops counting at its
    * limit but serves on — still accepting — until the master's go, then
    * recycles (`await()`). So a slow download on the draining worker always
    * gets its whole `drainTimeout`, and the slot never holds a third process.
    *
    * A no-op (one static read) unless recycling is on in this worker.
    */
   public static function count (): void
   {
      // ? Off in this worker, or already past a limit
      if (self::$counting === false) {
         return;
      }

      self::$dispatches++;

      // ? Under both ceilings: keep serving
      if (
         (self::$quota === 0 || self::$dispatches < self::$quota)
         && (self::$maxMemory === 0 || memory_get_usage(true) < self::$maxMemory)
      ) {
         return;
      }

      // ? Held: the slot's previous worker still drains — serve on until the
      //   master's go lets this one recycle
      self::$counting = false;
      if (self::$gated) {
         return;
      }

      // @ Recycle — drained from the event loop once this dispatch returns
      self::$recycling = true;
      posix_kill(posix_getpid(), SIGQUIT);
   }

   /**
    * Draw one worker's own dispatch limit: `maxRequests` spread by ±`jitter`.
    *
    * Stratified: the spread is cut into one band per worker and worker
    * `index` draws at random inside its own band, so every worker gets a
    * different limit (never two in the same band, however few the workers)
    * and a reforked worker draws anew (so slots never fall into lockstep).
    * `random_int()` reads the system CSPRNG: forked workers share the seeded
    * `mt_rand()` state, and would draw the same numbers from it.
    *
    * @return int The limit, at least 1; 0 when `maxRequests` is 0 (off).
    */
   private static function draw (int $maxRequests, float $jitter, int $index, int $workers): int
   {
      // ? Recycling by dispatches is off
      if ($maxRequests <= 0) {
         return 0;
      }

      // !
      $workers = max(1, $workers);
      $band = 2.0 * $jitter / $workers;
      $floor = 1.0 - $jitter + $band * ($index % $workers);

      // @ A point inside this worker's band
      $fraction = $floor + $band * (random_int(0, 1_000_000) / 1_000_000);

      // :
      return max(1, (int) round($maxRequests * $fraction));
   }
   /**
    * Await the master's go, once a second, in a gated worker (`$gated`): the
    * `G` on its beacon (`permit()`) tells it its slot's previous worker is
    * gone. Let go, the worker may recycle — at once if it already passed a
    * limit while held (it stopped counting there, `count()`), and it says so.
    * A worker already draining (a reload, a stop) has nothing to recycle.
    */
   private function await (): void
   {
      // ? Let go already, or draining
      if (
         self::$gated === false
         || $this->Beacon === null
         || $this->Status === Status::Stopping
      ) {
         return;
      }
      // ? No go yet
      if (str_contains((string) @fread($this->Beacon, 16), 'G') === false) {
         return;
      }

      // @ Let go: one held past a limit meanwhile recycles now — drained
      //   from the event loop once this tick returns
      self::$gated = false;
      if (self::$counting === false && self::$recycling === false) {
         $PID = getmypid();
         $this->Logger->log(
            notice: "Worker (PID: {$PID}) held its recycle while its slot's previous worker drained; recycling now.@.;"
         );
         self::$recycling = true;
         posix_kill(posix_getpid(), SIGQUIT);
      }
   }

   /**
    * Gracefully drain a worker — for a reload, or for its own recycle: stop
    * accepting new connections (leave the SO_REUSEPORT group so nothing new is
    * routed here), let the in-flight connections finish, then break the event
    * loop so the worker exits cleanly via work() → stop(). Bounded by
    * `self::$drainTimeout` so a stuck peer can never pin it open.
    *
    * A recycle first says why and tells the master on its beacon (`R`), so
    * the replacement is forked at once instead of after this drain; then the
    * node closes the connections that carry no work (`shed()`) — at once, and
    * again at every drain tick — so idle clients reconnect to a serving
    * worker instead of holding this one. Idempotent: a second SIGQUIT (a
    * reload or a stop racing a recycle) finds the drain running and returns.
    *
    * Whatever the reason, the connections a resident protocol holds open (a
    * WebSocket session: `Resident`) are told to leave — at once, and again at
    * every drain tick, for one that finished its handshake since — so they
    * end politely (`1001 Going Away`) instead of holding the drain until
    * `drainTimeout` cuts them.
    */
   protected function drain (): void
   {
      // ? Only a worker drains; the master orchestrates via reload().
      if ($this->Process->level !== 'child') {
         return;
      }
      // ? Already draining
      if ($this->Status === Status::Stopping) {
         return;
      }

      $this->Status = Status::Stopping;
      self::$draining = true;

      // @ A recycle (`count()` raised it) says why, once, and tells the master
      if (self::$recycling) {
         $PID = getmypid();
         $dispatches = self::$dispatches;
         $unit = static::DISPATCH;
         $quota = self::$quota;
         $maxMemory = self::$maxMemory;
         $reason = $quota > 0 && $dispatches >= $quota
            ? "{$dispatches} {$unit}s reached its limit of {$quota}"
            : "its memory passed maxMemory ({$maxMemory} bytes) after {$dispatches} {$unit}s";
         $this->Logger->log(notice: "Worker (PID: {$PID}) recycling: {$reason}; draining...@.;");

         if ($this->Beacon !== null) {
            @fwrite($this->Beacon, 'R');
            fclose($this->Beacon);
            $this->Beacon = null;
         }
      }

      // @ Leave the accept set and close this worker's SO_REUSEPORT descriptor:
      //   no new connection is routed here; established sockets remain open.
      //   The master keeps its own copy of the listener for the replacement.
      if (is_resource($this->Socket)) {
         self::$Event->del($this->Socket, self::$Event::EVENT_CONNECT);
         @fclose($this->Socket);
      }

      // @ Resident protocols leave, whatever the drain's reason
      $this->dismiss();

      // @ A recycle hands back the connections that carry no work
      if (self::$recycling) {
         $this->shed();
      }

      // ? Already idle — break the loop at once (the common lightly-loaded case).
      if (count(Connections::$Connections) === 0) {
         self::$Event->loop = false; // @phpstan-ignore-line (property on the Select impl)
         return;
      }

      // @@ Otherwise poll once a second (the worker's timer owner): break the loop
      //    once the in-flight connections have drained or the budget expires.
      //    Breaking the loop returns from work() → stop() → the forked child exits.
      $deadline = time() + self::$drainTimeout;
      $this->repeat(1, function () use ($deadline): void {
         // @ A resident session established since leaves too
         $this->dismiss();

         // @ A connection whose work ended since is handed back too
         if (self::$recycling) {
            $this->shed();
         }

         if (count(Connections::$Connections) === 0 || time() >= $deadline) {
            self::$Event->loop = false; // @phpstan-ignore-line (property on the Select impl)
         }
      });
   }
   /**
    * Tell every resident protocol unit on this worker's connections (a
    * WebSocket session: `Resident`) to leave: the worker drains or stops. A
    * unit that throws is reported and the pass goes on.
    */
   private function dismiss (): void
   {
      // @@
      foreach (Connections::$Connections as $Connection) {
         $Unit = $Connection->decoded;
         if ($Unit instanceof Resident === false) {
            continue;
         }

         try {
            $Unit->retire();
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, [
               'interface' => 'WPI',
               'phase' => 'Retire',
               'peer' => $Connection->ip,
            ]);
         }
      }
   }
   /**
    * Run a worker-side task every `$interval` seconds, for the rest of the
    * worker's life, on the worker's one timer owner: the event loop when it
    * offers recurring timers (`Repeating`), the static `Timer` — the
    * one-second SIGALRM wheel — otherwise. Never both: with the loop as the
    * owner, the framework arms no alarm in the worker.
    *
    * @param int $interval Whole seconds between runs.
    * @param Closure():void $Task
    */
   protected function repeat (int $interval, Closure $Task): void
   {
      $Loop = self::$Event;
      if ($Loop instanceof Repeating) {
         $Loop->repeat((float) $interval, $Task);

         return;
      }

      Timer::add(interval: $interval, handler: $Task, persistent: true);
   }
   /**
    * Close, on a recycling worker's drain, the connections that carry no
    * work — the node knows what work is. Called when the drain begins and at
    * every drain tick. The transport cannot tell an idle raw TCP stream from
    * one about to speak, so the default closes none: those connections stay
    * until their peers close them, or `drainTimeout` ends the drain.
    */
   protected function shed (): void
   {
      // ...
   }

   /**
    * Release, on the master's orderly stop, what the node keeps for its
    * workers: called once every worker is gone, before the process exits
    * (or, in Test mode and on CI, returns to its caller). The transport
    * keeps nothing of its own, so the default releases nothing.
    */
   protected function conclude (): void
   {
      // ...
   }

   /**
    * Node-owned listeners transferred together with the TCP listener pool.
    * Keys are authenticated metadata; values must be listening stream sockets.
    *
    * @return array<string,resource>
    */
   protected function export (): array
   {
      return [];
   }

   /**
    * Validate and adopt node-owned descriptors received by SCM_RIGHTS.
    *
    * @param array<string,resource> $Resources
    */
   protected function import (array $Resources): bool
   {
      return $Resources === [];
   }

   /** Release node-owned state that must not survive the old image's exec. */
   protected function unload (): void
   {
   }

   /** Validate that a transferred descriptor is a listener on the exact port. */
   protected function validate (mixed $Listener, int $port): bool
   {
      if (is_resource($Listener) === false) {
         return false;
      }
      $address = @stream_socket_get_name($Listener, false);
      $separator = is_string($address) ? strrpos($address, ':') : false;
      if (
         $separator === false
         || is_numeric(substr($address, $separator + 1)) === false
         || (int) substr($address, $separator + 1) !== $port
      ) {
         return false;
      }
      try {
         $Socket = socket_import_stream($Listener);
      }
      catch (Throwable) {
         return false;
      }
      if ($Socket === false) {
         return false;
      }

      return @stream_socket_get_name($Listener, true) === false
         && socket_get_option($Socket, SOL_SOCKET, SO_TYPE) === SOCK_STREAM;
   }

   /**
    * Start a bounded same-UID relay that owns the listeners across pcntl_exec.
    * The relay has no elevated privilege: it only retains already-bound FDs.
    */
   private function relay (): bool
   {
      $Lock = $this->Process->State->export();
      if (is_resource($Lock) === false) {
         return false;
      }

      // ! `state.lock` is transport-owned and reserved before node hooks are
      //   consulted. A node cannot replace/collide with the instance lock.
      $Resources = ['state.lock' => $Lock];
      foreach ($this->Listeners as $index => $Listener) {
         if (is_resource($Listener) === false) {
            return false;
         }
         $Resources["listener.{$index}"] = $Listener;
      }
      foreach ($this->export() as $name => $Resource) {
         if (
            preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $name) !== 1
            || isset($Resources[$name])
            || is_resource($Resource) === false
         ) {
            return false;
         }
         $Resources[$name] = $Resource;
      }
      if (count($Resources) > self::RELOAD_HANDOFF_MAX_RESOURCES) {
         return false;
      }

      try {
         $token = bin2hex(random_bytes(32));
      }
      catch (Throwable) {
         return false;
      }
      $master = posix_getpid();
      $prefix = substr($token, 0, 16);
      $directory = sys_get_temp_dir() . "/bootgly-reload-{$master}-{$prefix}";
      if (mkdir($directory, 0700) === false) {
         return false;
      }
      if (chmod($directory, 0700) === false) {
         @rmdir($directory);
         return false;
      }
      $path = "{$directory}/handoff.sock";
      $code = 0;
      $message = '';
      $Relay = @stream_socket_server(
         "unix://{$path}",
         $code,
         $message,
         STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
      );
      if ($Relay === false || chmod($path, 0600) === false) {
         is_resource($Relay) && fclose($Relay);
         @unlink($path);
         @rmdir($directory);

         return false;
      }

      // ! `@`: a refused fork must abort the reload (the service stays
      //   intact), not become an ErrorException that ends the master
      $PID = @pcntl_fork();
      if ($PID < 0) {
         fclose($Relay);
         @unlink($path);
         @rmdir($directory);

         return false;
      }
      if ($PID > 0) {
         fclose($Relay);
         putenv(self::RELOAD_HANDOFF_PATH . '=' . $path);
         putenv(self::RELOAD_HANDOFF_TOKEN . '=' . $token);
         putenv(self::RELOAD_HANDOFF_PID . '=' . $PID);

         return true;
      }

      // # Relay child — retain the inherited State descriptor: it is the sole
      //   continuous lock bridge after the old master detaches before exec.
      //   Reset inherited handlers and unrelated launcher state only.
      // ! A relay's exit is a handoff — the project keeps serving elsewhere
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }
      if (is_resource($this->daemonReady)) {
         fclose($this->daemonReady);
         $this->daemonReady = null;
      }
      foreach ([
         SIGALRM, SIGUSR1, SIGURG, SIGHUP, SIGINT, SIGQUIT, SIGTERM,
         SIGTSTP, SIGCONT, SIGUSR2, SIGCHLD, SIGIOT, SIGIO
      ] as $signal) {
         pcntl_signal($signal, SIG_DFL);
      }
      // ! Forked from the SIGUSR2 dispatch: drop its inherited block mask.
      pcntl_sigprocmask(SIG_SETMASK, []);

      // ! Do not let an orphaned relay pin the stable instance lock/listeners
      //   for the full reload timeout. Poll readiness at one-second maximum
      //   intervals and verify the exact execing parent on every iteration.
      stream_set_blocking($Relay, false);
      $Client = false;
      $deadline = microtime(true) + self::$drainTimeout + 15.0;
      do {
         if (posix_getppid() !== $master) {
            break;
         }
         $remaining = $deadline - microtime(true);
         if ($remaining <= 0) {
            break;
         }
         $wait = min(1.0, $remaining);
         $seconds = (int) $wait;
         $microseconds = (int) (($wait - $seconds) * 1_000_000);
         $read = [$Relay];
         $write = null;
         $except = null;
         $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
         if ($selected === false) {
            usleep(10000);
            continue;
         }
         if ($selected === 1) {
            $Client = @stream_socket_accept($Relay, 0);
         }
      } while ($Client === false);
      fclose($Relay);
      if ($Client === false || posix_getppid() !== $master) {
         is_resource($Client) && fclose($Client);
         @unlink($path);
         @rmdir($directory);
         exit(1);
      }
      stream_set_blocking($Client, true);
      stream_set_timeout($Client, 5);
      $received = '';
      while (strlen($received) < 65 && str_contains($received, "\n") === false) {
         $chunk = fread($Client, 65 - strlen($received));
         if ($chunk === false || $chunk === '') {
            break;
         }
         $received .= $chunk;
      }
      if ($received !== "{$token}\n") {
         fclose($Client);
         @unlink($path);
         @rmdir($directory);
         exit(1);
      }
      try {
         $Control = socket_import_stream($Client);
      }
      catch (Throwable) {
         fclose($Client);
         @unlink($path);
         @rmdir($directory);
         exit(1);
      }
      if ($Control === false) {
         fclose($Client);
         @unlink($path);
         @rmdir($directory);
         exit(1);
      }
      $payload = json_encode([
         'resources' => array_keys($Resources),
         // Bound endpoint and demotion identity are immutable across a hot
         // reload. Changing either requires a full stop/start so the new
         // privileged bind and ownership transition can be performed.
         'contract' => [
            'host' => $this->host,
            'port' => $this->port,
            'user' => $this->user,
            'group' => $this->group,
            'mode' => $this->Mode->value
         ]
      ]);
      $sent = is_string($payload) ? @socket_sendmsg($Control, [
         'iov' => [$payload],
         'control' => [[
            'level' => SOL_SOCKET,
            'type' => SCM_RIGHTS,
            'data' => array_values($Resources)
         ]]
      ], 0) : false;
      $ack = $sent === strlen((string) $payload) ? fread($Client, 2) : false;
      fclose($Client);
      @unlink($path);
      @rmdir($directory);
      exit($ack === 'ok' ? 0 : 1);
   }

   /**
    * Receive a reload relay when present: null = ordinary launch, true =
    * validated reload, false = advertised handoff failed closed.
    */
   private function receive (): null|bool
   {
      $path = getenv(self::RELOAD_HANDOFF_PATH);
      $token = getenv(self::RELOAD_HANDOFF_TOKEN);
      $relayPID = getenv(self::RELOAD_HANDOFF_PID);
      foreach ([
         self::RELOAD_HANDOFF_PATH,
         self::RELOAD_HANDOFF_TOKEN,
         self::RELOAD_HANDOFF_PID
      ] as $name) {
         putenv($name);
      }
      if ($path === false && $token === false && $relayPID === false) {
         return null;
      }
      if (
         is_string($path) === false || $path === ''
         || is_string($token) === false || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
         || is_string($relayPID) === false
         || preg_match('/^[1-9][0-9]*$/D', $relayPID) !== 1
         || (int) $relayPID < 2
      ) {
         return false;
      }

      $Client = @stream_socket_client("unix://{$path}", $code, $message, 5.0);
      if ($Client === false) {
         return false;
      }
      stream_set_blocking($Client, true);
      stream_set_timeout($Client, 5);
      if (fwrite($Client, "{$token}\n") !== 65) {
         fclose($Client);
         return false;
      }
      try {
         $Control = socket_import_stream($Client);
      }
      catch (Throwable) {
         fclose($Client);
         return false;
      }
      if ($Control === false) {
         fclose($Client);
         return false;
      }
      $Message = [
         'name' => [],
         'buffer_size' => 16384,
         'controllen' => socket_cmsg_space(
            SOL_SOCKET,
            SCM_RIGHTS,
            self::RELOAD_HANDOFF_MAX_RESOURCES
         )
      ];
      $received = @socket_recvmsg($Control, $Message, 0);
      if (is_int($received) === false || $received < 2) {
         fclose($Client);
         return false;
      }
      $payload = implode('', array_filter(is_array($Message['iov'] ?? null) ? $Message['iov'] : [], is_string(...)));
      $decoded = json_decode($payload, true);
      $names = is_array($decoded) ? ($decoded['resources'] ?? null) : null;
      $contract = is_array($decoded) ? ($decoded['contract'] ?? null) : null;
      $Descriptors = [];
      foreach (is_array($Message['control'] ?? null) ? $Message['control'] : [] as $control) {
         if (
            is_array($control)
            && ($control['level'] ?? null) === SOL_SOCKET
            && ($control['type'] ?? null) === SCM_RIGHTS
            && is_array($control['data'] ?? null)
         ) {
            foreach ($control['data'] as $Descriptor) {
               // ! The sockets extension maps a received socket fd to a Socket
               //   object while a non-socket fd (the lock) arrives as a plain
               //   stream. Normalize to streams for the validations below.
               if ($Descriptor instanceof Socket) {
                  $Descriptor = socket_export_stream($Descriptor);
               }
               $Descriptors[] = $Descriptor;
            }
         }
      }
      if (
         is_array($names) === false
         || $contract !== [
            'host' => $this->host,
            'port' => $this->port,
            'user' => $this->user,
            'group' => $this->group,
            'mode' => $this->Mode->value
         ]
         || count($names) !== count($Descriptors)
         || count($names) < 1
         || count($names) > self::RELOAD_HANDOFF_MAX_RESOURCES
      ) {
         fclose($Client);
         foreach ($Descriptors as $Descriptor) {
            is_resource($Descriptor) && fclose($Descriptor);
         }
         return false;
      }
      $Resources = [];
      foreach ($names as $index => $name) {
         if (
            is_string($name) === false
            || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $name) !== 1
            || isset($Resources[$name])
            || is_resource($Descriptors[$index]) === false
         ) {
            fclose($Client);
            foreach ($Descriptors as $Descriptor) {
               is_resource($Descriptor) && fclose($Descriptor);
            }
            return false;
         }
         $Resources[$name] = $Descriptors[$index];
      }

      $Listeners = [];
      foreach ($Resources as $name => $Resource) {
         if (preg_match('/^listener\.(\d+)$/D', $name, $matches) === 1) {
            $Listeners[(int) $matches[1]] = $Resource;
            unset($Resources[$name]);
         }
      }
      $StateLock = $Resources['state.lock'] ?? null;
      unset($Resources['state.lock']);
      if (is_resource($StateLock) === false) {
         fclose($Client);
         foreach ([...$Listeners, ...$Resources] as $Descriptor) {
            is_resource($Descriptor) && fclose($Descriptor);
         }
         return false;
      }
      ksort($Listeners);
      if (
         $Listeners === []
         || array_keys($Listeners) !== range(0, count($Listeners) - 1)
      ) {
         fclose($Client);
         foreach ([$StateLock, ...$Listeners, ...$Resources] as $Descriptor) {
            is_resource($Descriptor) && fclose($Descriptor);
         }
         return false;
      }
      foreach ($Listeners as $Listener) {
         if ($this->validate($Listener, $this->port ?? 0) === false) {
            fclose($Client);
            foreach ([$StateLock, ...$Listeners, ...$Resources] as $Descriptor) {
               is_resource($Descriptor) && fclose($Descriptor);
            }
            return false;
         }
      }
      // A reload may lower the worker count. Descriptors with no consumer
      // must be closed before the fork; retaining an unused SO_REUSEPORT
      // queue in the master would black-hole a share of incoming connections.
      $needed = max(1, $this->workers);
      if (count($Listeners) > $needed) {
         foreach (array_slice($Listeners, $needed) as $Unused) {
            fclose($Unused);
         }
         $Listeners = array_slice($Listeners, 0, $needed);
      }

      self::$context = [
         'socket' => [
            'backlog' => 102400,
            'so_reuseport' => true,
            'ipv6_v6only' => false
         ]
      ];
      if ( ! empty($this->secure) ) {
         self::$context['ssl'] = $this->secure;
      }
      foreach ($Listeners as $Listener) {
         if (
            $this->prepare($Listener) === false
            || $this->admit($Listener) === false
         ) {
            fclose($Client);
            foreach ([$StateLock, ...$Listeners, ...$Resources] as $Descriptor) {
               is_resource($Descriptor) && fclose($Descriptor);
            }
            return false;
         }
      }
      if ($this->Process->State->adopt($StateLock) === false) {
         fclose($Client);
         foreach ([$StateLock, ...$Listeners, ...$Resources] as $Descriptor) {
            is_resource($Descriptor) && fclose($Descriptor);
         }
         return false;
      }
      if ($this->import($Resources) === false) {
         $this->Process->State->detach();
         fclose($Client);
         foreach ([...$Listeners, ...$Resources] as $Descriptor) {
            is_resource($Descriptor) && fclose($Descriptor);
         }
         return false;
      }

      $this->Listeners = array_values($Listeners);
      $acknowledged = fwrite($Client, 'ok') === 2;
      fclose($Client);
      if ($acknowledged === false) {
         $this->Process->State->detach();
         foreach ($this->Listeners as $Listener) {
            fclose($Listener);
         }
         $this->Listeners = [];
         foreach ($Resources as $Resource) {
            is_resource($Resource) && fclose($Resource);
         }
         return false;
      }

      // The relay exits immediately after ACK; reap it before signal handlers
      // are installed so the fresh master never begins with a zombie child.
      $PID = (int) $relayPID;
      $deadline = microtime(true) + 2.0;
      do {
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
         if ($reaped === $PID || $reaped === -1) {
            break;
         }
         usleep(10000);
      } while (microtime(true) < $deadline);
      if ($reaped === 0) {
         $process = @file_get_contents("/proc/{$PID}/status");
         if (
            is_string($process)
            && preg_match('/^PPid:\t(\d+)$/m', $process, $matches) === 1
            && (int) $matches[1] === posix_getpid()
         ) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      return true;
   }

   /**
    * Graceful hot-reload (master-only): drain every worker, then re-exec this
    * master into a fresh PHP image so the whole application — closures AND
    * autoloaded classes — is reloaded from disk. The master PID is preserved.
    *
    * In-flight connections are drained first (no dropped requests); there is a
    * brief window between the last old worker exiting and the fresh workers
    * binding where new connections are refused. Files loaded before fork reload
    * because the process image itself is replaced — unlike an in-place reboot,
    * which PHP cannot do for already-defined classes/closures.
    */
   protected function reload (): void
   {
      // ? Only the master reloads.
      if ($this->Process->level !== 'master') {
         return;
      }

      // ? Validate the captured launch command BEFORE tearing down workers, so a
      //   bad capture can never leave the service running without any worker.
      $entry = self::$argv[0] ?? '';
      if ($entry === '' || is_file($entry) === false) {
         $this->Logger->log(error: "Reload aborted: entry script '{$entry}' not found.@\\;");
         return;
      }

      $this->Logger->log(notice: '@\;Reloading (graceful re-exec)...@.;');

      // ! Establish the authenticated descriptor relay BEFORE draining a
      //   single worker. Failure leaves the current service fully intact.
      if ($this->relay() === false) {
         $this->Logger->log(error: '@\;Reload aborted: could not establish the listener handoff relay.@\;');
         return;
      }

      // ! Mark reloading so recover() does not refork the workers we drain.
      $this->Process->reloading = true;

      // ? Point of no return for the console: every path from here ends in
      //   `pcntl_exec` or `exit(1)`. Disarm the prompt now — placed AFTER the
      //   abort guards above, which return into a still-interactive master —
      //   or the image is replaced with a live readline callback handler and
      //   readline-prepped (raw) termios: the fresh master would snapshot RAW
      //   as the terminal's "original" state and leave the operator tty raw
      //   after its final shutdown.
      $this->Commands->disarm();
      // ! The same for the Monitor's TUI: the exec drops its restore hook, so
      //   leave the alternate screen and the raw input mode before it
      if ($this->Mode === Modes::Monitor) {
         CLI->Terminal->Input->configure(blocking: true, canonical: true, echo: true);
         CLI->Terminal->Output->Cursor->show();
         CLI->Terminal->Output->write("\e[?1049l");
      }

      // @ Drain every worker gracefully (SIGQUIT → worker drain()), then reap.
      //   Stragglers past the budget are force-killed by terminate()'s SIGKILL.
      $this->Process->Children->terminate(timeout: self::$drainTimeout + 5, signal: SIGQUIT);

      // The relay is now the sole bridge across exec. Close the old master's
      // copies so no inaccessible descriptor leaks into the fresh PHP image.
      foreach ($this->Listeners as $Listener) {
         fclose($Listener);
      }
      $this->Listeners = [];
      foreach ($this->Beacons as $End) {
         if (is_resource($End)) {
            fclose($End);
         }
      }
      $this->Beacons = [];
      $this->words = [];
      $this->deaths = [];
      $this->deadlines = [];
      foreach ($this->export() as $Resource) {
         fclose($Resource);
      }

      // @ The live-log tap and pipe never cross exec: close every session (they
      //   see EOF and degrade to files-only; the fresh master rebinds the socket)
      //   and both pipe ends — otherwise each reload leaks them into the new image.
      $this->LogTap?->close();
      $this->LogTap = null;
      if ($this->LogPipe !== null) {
         $this->LogPipe->close();
         $this->LogPipe = null;
      }

      // ! Close only the old master's duplicate. LOCK_UN would affect the
      //   relay's shared open-file description and recreate the very startup
      //   race this handoff prevents. The fresh image adopts the descriptor;
      //   Commands::erase() and State::save() supersede old state in place.
      $this->Process->State->detach();

      // Node resources not relayed to the fresh image may themselves survive
      // pcntl_exec. Release only this old master's descriptor copies after the
      // relay and drained children have made the handoff irreversible.
      $this->unload();

      // @ Restore the launch directory (a daemon may have chdir'd to /), then
      //   replace this process image with a fresh one. pcntl_exec keeps the PID.
      if (self::$directory !== '') {
         @chdir(self::$directory);
      }
      // ! reload() runs inside the SIGUSR2 dispatch, whose full block mask
      //   SURVIVES execve — without a reset the fresh master would be born
      //   deaf to every lifecycle signal (SIGTERM/SIGCHLD/SIGUSR2).
      pcntl_sigprocmask(SIG_SETMASK, []);
      // ! The exec is a handoff — the fresh image re-runs boot() and
      //   re-announces `Project.Boot`; no Shutdown belongs here (and the
      //   failure exit below must not announce one either)
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }
      pcntl_exec(self::$binary, self::$argv, getenv());

      // ? exec only returns on failure — workers are already gone. The relay
      //   owns the transferred lock at this point, so this detached process is
      //   deliberately unauthorized to tombstone the published topology.
      $this->Logger->log(error: 'Reload failed: could not re-exec the master.@\;');
      exit(1);
   }

   public function __destruct ()
   {
      foreach ($this->Listeners as $Listener) {
         is_resource($Listener) && fclose($Listener);
      }
      $this->Listeners = [];

      $this->release($this->credential);
      $this->credential = null;

      // @ Reset Opcache?
      /*
      if (function_exists('opcache_reset') && $this->Process->level === 'master') {
         opcache_reset();
      }
      */
   }
}
