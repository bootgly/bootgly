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
use const LOCK_SH;
use const LOCK_UN;
use const MSG_CTRUNC;
use const MSG_TRUNC;
use const OPENSSL_KEYTYPE_RSA;
use const P_PID;
use const PCNTL_EINTR;
use const PCNTL_EPERM;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const PHP_SAPI;
use const POSIX_F_OK;
use const SCM_RIGHTS;
use const SIG_BLOCK;
use const SIG_DFL;
use const SIG_IGN;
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
use const SIGPIPE;
use const SIGQUIT;
use const SIGSTOP;
use const SIGTERM;
use const SIGTSTP;
use const SIGURG;
use const SIGUSR1;
use const SIGUSR2;
use const SIGWINCH;
use const SO_KEEPALIVE;
use const SO_RCVTIMEO;
use const SO_SNDTIMEO;
use const SO_TYPE;
use const SOCK_STREAM;
use const SOCKET_EADDRINUSE;
use const SOCKET_EINTR;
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
use const STREAM_SHUT_WR;
use const STREAM_SOCK_DGRAM;
use const STREAM_SOCK_STREAM;
use const TCP_NODELAY;
use const WEXITED;
use const WNOHANG;
use const WNOWAIT;
use function array_chunk;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pad;
use function array_pop;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function chdir;
use function chmod;
use function class_exists;
use function clearstatcache;
use function constant;
use function count;
use function ctype_digit;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_exists;
use function file_get_contents;
use function flock;
use function fopen;
use function fread;
use function fstat;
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
use function inet_pton;
use function ini_get;
use function ini_parse_quantity;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_float;
use function is_int;
use function is_link;
use function is_readable;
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
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_error_string;
use function openssl_pkey_export;
use function openssl_pkey_get_private;
use function openssl_pkey_new;
use function openssl_x509_check_private_key;
use function openssl_x509_export;
use function openssl_x509_fingerprint;
use function openssl_x509_read;
use function pack;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_sigprocmask;
use function pcntl_sigtimedwait;
use function pcntl_strerror;
use function pcntl_waitid;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_access;
use function posix_get_last_error;
use function posix_geteuid;
use function posix_getgid;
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
use function posix_strerror;
use function preg_match;
use function preg_quote;
use function putenv;
use function random_bytes;
use function random_int;
use function range;
use function readlink;
use function realpath;
use function register_shutdown_function;
use function restore_error_handler;
use function rmdir;
use function round;
use function rtrim;
use function scandir;
use function set_error_handler;
use function socket_bind;
use function socket_close;
use function socket_cmsg_space;
use function socket_create;
use function socket_create_pair;
use function socket_export_stream;
use function socket_get_option;
use function socket_getsockname;
use function socket_import_stream;
use function socket_last_error;
use function socket_recv;
use function socket_recvmsg;
use function socket_send;
use function socket_sendmsg;
use function socket_set_option;
use function sort;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_context_create;
use function stream_context_get_options;
use function stream_context_set_options;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_isatty;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function time;
use function trim;
use function umask;
use function unlink;
use function unpack;
use function usleep;
use ArgumentCountError;
use BackedEnum;
use Closure;
use Exception;
use InvalidArgumentException;
use LogicException;
use OpenSSLCertificateSigningRequest;
use RuntimeException;
use SensitiveParameter;
use Socket;
use Stringable;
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
use Bootgly\ABI\Events\Selector;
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
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Observability\Metrics\Gauge;
use Bootgly\ACI\Observability\Probes\Lag;
use Bootgly\ACI\Observability\Probes\Transport;
use Bootgly\ACI\Process;
use Bootgly\ACI\Process\Events as Worker;
use Bootgly\ACI\Process\Interpreter;
use Bootgly\ACI\Process\State;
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
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Commands;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Tap;
use Io\Poll\Context;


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
   // State folder of the running server, told to a reload preflight child: the
   // state lock is handed over, so the new version must keep its state there.
   private const string PREFLIGHT_STATE = 'BOOTGLY_PREFLIGHT_STATE';
   protected const string RELOAD_PREFLIGHT_TOKEN = Preflight::TOKEN;
   // Maximum AF_UNIX socket pathname length safe across POSIX kernels
   // (104 - 1 on BSD/macOS, safely under Linux's 108 - 1) so stream_socket_server()
   // never silently truncates the handoff path.
   private const int RELOAD_HANDOFF_MAX_PATH = 103;
   // Linux caps one SCM_RIGHTS control message at 253 descriptors. Transfer
   // descriptors in stop-and-wait batches under that ceiling so high-core
   // multi-listener servers (L × W > 253) reload cleanly, bounded overall.
   private const int RELOAD_HANDOFF_BATCH_SIZE = 200;
   private const int RELOAD_HANDOFF_MAX_RESOURCES = 4096;
   // Stop signals drained before execve during reload().
   private const array RELOAD_STOPS = [SIGHUP, SIGINT, SIGQUIT, SIGTERM];
   // Signals kept blocked across execve until the fresh master installs its
   // handlers: stops (including on PID 1) and a second SIGUSR2 stay pending in
   // the kernel instead of hitting SIG_DFL or being discarded by PID 1.
   private const array RELOAD_HOLD = [SIGHUP, SIGINT, SIGQUIT, SIGTERM, SIGUSR2];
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
   // # Reload
   /**
    * Seconds between two passes of a reload's drain. No port of the server
    * answers until its last worker is gone, so the passes come faster than
    * the once a second of a recycle. A node may leave a connection that was
    * just used, or just opened, one pass to speak: its next request may be on
    * the wire.
    */
   protected const float DRAIN_INTERVAL = 0.25;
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
   /**
    * Resolved listener specifications (`0` = primary, followed by any extra
    * `Configs\Listener` entries).
    *
    * @var array<int,array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}>
    */
   #[Secret(['passphrase'])]
   protected array $listeners = [];
   protected null|string $user = null;
   protected null|string $group = null;

   // # SAPI
   public static null|string $Application = null;
   public static null|Decoder $Decoder = null;
   /**
    * Per-listener entry decoder overrides, keyed by listener index. Installed
    * once per accepted connection by `Connections::admit()`; absent indices use
    * `self::$Decoder`.
    *
    * @var array<int,Decoder>
    */
   public static array $Decoders = [];
   public static null|Encoder $Encoder = null;
   // # Application protocols (TLS-ALPN)
   //   ALPN token → per-connection installer, invoked by
   //   `Connection::handshake()` with the negotiated Connection. Registered
   //   by nodes (e.g. HTTP_Server_CLI maps 'h2' to its HTTP/2 decoder) —
   //   the transport layer never names higher-layer entities.
   /** @var array<string, Closure> */
   public static array $Protocols = [];
   /**
    * Per-listener TLS-ALPN protocol installer maps, keyed by listener index.
    * Absent indices fall back to `self::$Protocols`; an empty map (`[]`)
    * disables ALPN upgrades on that listener even when other listeners advertise
    * them.
    *
    * @var array<int,array<string,Closure>>
    */
   public static array $ListenerProtocols = [];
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
   //   Event-loop entries each worker keeps free for its own dependency I/O —
   //   the Fibers of deferred responses awaiting their DB/KV pools, the
   //   embedded HTTP client, notifiers — by shedding clients earlier. The loop
   //   watches `$Event->capacity` descriptors (`Select`: 1000 entries per
   //   table; `Poll`: the worker's soft open-file limit minus the descriptors
   //   open at its first read; a loop without `Events\Capacity`:
   //   `Select::CAPACITY`) and client sockets share them: without a reserve, an
   //   idle-connection flood leaves every dependency wait refused. The listener
   //   takes one of these entries (a WebSocket relay one more), so size it to
   //   at least the sum of the `pool.max` of the worker's resources plus those;
   //   0 disables it.
   public static int $headroom = 32;
   // # Idle connections
   //   Seconds an established connection may stay idle — no completed write,
   //   no >= 4 KiB inbound progress (`Packages::READ_PROGRESS_QUANTUM`,
   //   excluding incomplete HTTP/1.1 headers and discard/idle decoders), and
   //   no pending work retained on it (see Ownership) — before the worker
   //   closes it. Whole seconds: the supervisor runs once a second — the
   //   worker's sweep on the event loop's recurring timers, or the static
   //   Timer's SIGALRM wheel on a loop without them — so a reap lands between
   //   N and N+1 seconds after the last observed activity. 0 disables idle
   //   expiration (protocol-level deadlines such as HTTP/1.1 5 s headers,
   //   30 s chunked / 5 s trailer, and 60 s Content-Length / multipart body
   //   deadlines remain enforced).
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
   // # Reload — maximum time (seconds) the master waits for the reload
   //   preflight child to boot the new image up to `start()`.
   //   The running master's value applies during a reload, so raising it
   //   requires a stop/start once before later reloads use the new budget.
   public static int $preflightTimeout = Preflight::DEFAULT_TIMEOUT;
   // # Stop — graceful drain budget (seconds) on SIGTERM: each worker stops
   //   accepting, closes idle connections and finishes its in-flight requests
   //   (reusing the reload drain) for at most this many seconds, after which
   //   stragglers receive a fast stop (SIGINT, then SIGKILL 2 s later). Default
   //   5 s keeps worst-case teardown (7 s) below `docker stop`'s 10 s SIGKILL.
   //   A second SIGTERM or SIGINT during the drain cuts it short immediately;
   //   0 disables the stop drain (immediate fast shutdown).
   public static int $stopTimeout = 5;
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
   /** @var array<int,resource> Worker-owned listening sockets, keyed by listener index (`0` = primary). */
   protected array $Sockets = [];
   /** @var array<int,array{index:int,secure:bool}> Worker listening socket metadata, keyed by `(int) $Socket`. */
   public private(set) array $listening = [];
   /** @var array<int,resource> Master-owned SO_REUSEPORT listener pool (flat across all listeners and workers). */
   protected array $Listeners = [];
   /** @var array<int,array<int,int>> Listener index => keys in `$Listeners` for each worker slot. */
   private array $pool = [];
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
   /**
    * Whether this worker drains because the whole server reloads — nothing
    * serves meanwhile, and no replacement takes its slot — and not alone, for
    * its own recycle.
    */
   protected bool $reloading = false;
   /** @var null|Closure(Connection, int): bool */
   private static null|Closure $Mute = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $Settle = null;
   /** @var array<int,int> Worker index => consecutive worker deaths before the event loop. */
   private array $streaks = [];
   /** Consecutive `pcntl_fork()` refusals in revive(); 0 once a fork succeeds. */
   private int $refusals = 0;
   /** Whether the persisted process state lags behind: a supervision save failed (`publish()`), and each turn retries it. */
   private bool $stale = false;
   /** Whether the initial process state was published at least once: lets a start on a full disk retry until space frees up without resurrecting a tombstone after `clean()`. */
   private bool $published = false;
   /** @var array<int> The launcher's signal mask, carried across `reload()` so the fresh master restores it once handlers are installed. */
   private static array $mask = [];
   /** Whether a SIGUSR2 asked for a reload that `revive()` has yet to run. */
   private bool $reloadPending = false;
   /** Whether a reload preflight check is currently in flight (guards against re-entrant reload in `revive()`). */
   private bool $proving = false;
   /** Last OpenSSL / stream diagnostic captured during `probe()`. */
   private string $probeError = '';
   /**
    * Cross-installation per-port bind reservation locks held from before
    * `reserve()` until after `listen()` binds the listening sockets.
    *
    * @var array<int,Socket|resource>
    */
   private array $portLocks = [];
   /** Pending master stop recorded by `handle()` and executed from plain loop context (`0` = none, `1` = graceful SIGTERM, `2` = immediate fast stop). */
   private int $stopPending = 0;
   /** Whether a second SIGTERM or SIGINT interrupted an active `finish()` drain. */
   private bool $interrupted = false;
   /** Whether the next `stop()` on this master drains in-flight work before exiting (armed by SIGTERM). */
   private bool $graceful = false;
   /** Worker-side drain budget override (seconds; 0 = `$drainTimeout`). */
   private int $drainBudget = 0;
   /** Worker-side monotonic drain deadline (ns) read by the drain ticker. */
   private int $drainDeadline = 0;
   /** @var null|Closure(): void Worker-side drain tick callback, retained so re-entry can upgrade a 1 s recycle timer to `DRAIN_INTERVAL`. */
   private null|Closure $DrainPass = null;
   /** Worker-side drain repeat timer id (0 when none), cancelled when upgrading from recycle (1 s) to reload/stop (`DRAIN_INTERVAL`). */
   private int $drainTimer = 0;
   /** Last timer id registered by `repeat()` on a `Repeating` loop (0 when none). */
   private int $lastTimer = 0;
   /** PID of the active reload handoff relay child while `reload()` drains workers (0 when none). */
   private int $relayPID = 0;
   /** Socket pathname of the active reload handoff relay while `reload()` drains workers. */
   private string $relayPath = '';

   public static Events & Loops & Scheduler $Event;

   protected Commands $Commands;
   protected Process $Process;
   /** Whether this process, or the image it was reloaded from, dropped from root to its identity. */
   protected bool $demoted = false;
   /**
    * Listener index => the socket `claim()` bound for it on a reload, until `listen()` pools it.
    *
    * @var array<int,resource>
    */
   private array $Claimed = [];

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
    * Whether this worker is draining (`drain()`: a reload or a recycle — set
    * as soon as the recycle is decided): it accepts no new connection and
    * finishes the ones it serves. A node hands each connection back with the
    * answer it gives while it is set — HTTP/1 says `Connection: close` — and
    * refuses new long-lived work: an HTTP route's protocol switch answers
    * `503`. Public for the nodes to read; never assign it.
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
    * @var null|array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}
    */
   protected null|array $credential = null;
   /**
    * Per-listener sealed credential artifacts retained by this process.
    *
    * @var array<int,array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}>
    */
   protected array $credentials = [];
   /** @var resource|null Launcher readiness channel, daemon child only. */
   protected $daemonReady = null;
   /** Why the startup readiness barrier failed — node-set, shipped to the daemon launcher. */
   protected string $fault = '';
   /** Why the most recent TLS credential sealing failed (names tried directories). */
   protected string $sealError = '';
   /**
    * Listener indices whose TLS lifecycle is managed externally (e.g. Auto-TLS)
    * and therefore skipped by static `secure:` file pre-validation, mapped to
    * their configured RSA key size in bits (`listenerIndex => bits`).
    *
    * @var array<int,int>
    */
   protected array $managed = [];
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
   /**
    * The interpreter options of the launch (`-d`, `-c`, `-n`): never in `argv`,
    * so a re-exec without them would turn off what the command line turned on.
    *
    * @var array<int,string>
    */
   private static array $options = [];
   /** @var array<int,string> */
   protected static array $argv = [];
   /** @var array{dev?:int,ino?:int,real?:string} Initial entry-script identity captured at start(). */
   private static array $scriptOrigin = [];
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

      // ! WPI\Events — Io\Poll on PHP 8.6+, Select elsewhere
      static::$Event = class_exists(Context::class)
         ? new Poll($this->Connections) // @phpstan-ignore assign.propertyType (Loop constructors take an invariant by-reference Connections interface)
         : new Select($this->Connections); // @phpstan-ignore assign.propertyType (Loop constructors take an invariant by-reference Connections interface)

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
         case 'Sockets':
            return $this->Sockets;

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

         // @ Resolved listener specifications — primary first, then any extras
         $scheme = rtrim($this->socket ?? 'tcp', ':/');
         $listeners = [
            [
               'host' => $Config->host,
               'port' => $Config->port,
               'secure' => $Config->secure,
               'scheme' => $scheme
            ]
         ];
         foreach ($Config->Listeners as $Listener) {
            $listeners[] = [
               'host' => $Listener->host ?? $Config->host,
               'port' => $Listener->port,
               'secure' => $Listener->secure,
               'scheme' => $scheme
            ];
         }
         $this->listeners = $listeners;

         // @ Reset per-listener protocol/decoder overrides so a later server in
         //   the same process never inherits an earlier one's maps
         self::$Decoders = [];
         self::$ListenerProtocols = [];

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
         // @ stop() — fast shutdown (in-flight connections dropped immediately).
         //   On the master, deferred out of `pcntl_signal_dispatch()` so any
         //   signals queued behind SIGTERM in `PCNTL_G` drain first and
         //   `finish()` never runs inside `pcntl_signal_dispatch()`'s hidden
         //   all-signal block mask.
         case SIGHUP:  // 1
         case SIGINT:  // 2 (CTRL + C)
            if ($this->Process->level === 'master') {
               if ($this->Process->stopping) {
                  $this->interrupted = true;
               }
               else {
                  $this->stopPending = 2;
               }
            }
            else {
               $this->stop();
            }
            break;
         // @ stop() — graceful shutdown on SIGTERM (drains in-flight work up to
         //   `stopTimeout` seconds, below `docker stop`'s 10 s ceiling). On a
         //   master, a first SIGTERM arms graceful stop (`stopPending = 1`) and
         //   a second SIGTERM upgrades it to immediate fast stop (`2`, or sets
         //   `$interrupted` if `stop()` is already running). On a worker,
         //   SIGTERM enters or tightens the bounded drain idempotently so both
         //   process-group SIGTERM (`kill -TERM -<pgid>`, systemd
         //   `KillMode=control-group`) and the master's `finish()` SIGTERM
         //   converge on one drain without sending SIGQUIT into PHP shutdown.
         case SIGTERM: // 15
            if ($this->Process->level === 'master') {
               if ($this->Process->stopping) {
                  $this->interrupted = true;
               }
               else {
                  $this->stopPending = $this->stopPending > 0 ? 2 : 1;
               }
            }
            else if ($this->Mode !== Modes::Test && self::$stopTimeout > 0) {
               $this->drainBudget = self::$stopTimeout;
               $this->drain();
            }
            else {
               $this->stop();
            }
            break;
         // @ drain() — graceful worker shutdown (self-recycle via `count()` or
         //   external SIGQUIT). On the master, falls back to immediate stop.
         case SIGQUIT: // 3
            if ($this->Process->level === 'child') {
               $this->drain();
            }
            else if ($this->Process->stopping) {
               $this->interrupted = true;
            }
            else {
               $this->stopPending = 2;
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
         // @ reload() — on the master, defers graceful re-exec out of signal
         //   dispatch; on a worker, enters graceful drain (`reload()` signals
         //   workers with SIGUSR2 instead of SIGQUIT so exiting workers never
         //   core-dump during `zend_signal_deactivate()`).
         case SIGUSR2: // 12
            if ($this->Process->level === 'master') {
               // ! Never re-exec inside this dispatch: pcntl holds the signals
               //   queued behind this one until it returns, and the exec
               //   discards them — a stop among them would be lost. The
               //   master loops reload from plain loop context via revive().
               $this->reloadPending = true;
            }
            else {
               $this->drain();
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
      // ? Reload preflight probe (Item 24 / TCP-120): if booted by a live
      //   master to verify the fresh image, complete the read-only check and
      //   exit before touching storage, locks, ports, or Project.Shutdown.
      $this->endorse();
      // ! Scrub any stale or externally supplied preflight state marker so
      //   neither this master nor its forked workers ever inherit it.
      putenv(self::PREFLIGHT_STATE);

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
      //   reloaded code, same PID). Preserve the invoked path from `argv[0]`
      //   (anchored against launch `getcwd()`, without resolving symlinks)
      //   whenever it stats to the same `(dev, ino)` as `get_included_files()[0]`,
      //   so symlink-flip deploys (`php atual/servidor.php`) load the new target
      //   on reload while `$scriptOrigin` retains the resolved launch inode so
      //   `Preflight::replace()` still closes the old entry-script FD.
      $Included = get_included_files();
      self::$binary = PHP_BINARY;
      // ! Before the process title is set: it is written over the command line
      self::$options = Interpreter::inspect();
      /** @var array<int,string> $argv */
      $argv = $_SERVER['argv'] ?? [];
      $realCwd = getcwd() ?: '';
      $resolvedEntry = $Included[0] ?? ($argv[0] ?? '');
      $originStat = false;
      $originReal = false;
      if ($resolvedEntry !== '') {
         clearstatcache(true, $resolvedEntry);
         $originStat = @stat($resolvedEntry);
         $originReal = @realpath($resolvedEntry);
      }

      // ! Lexically normalize an absolute path while preserving symlinks (only
      //   collapsing `..` when the immediately preceding segment is not a link).
      $Normalize = static function (string $path): string {
         $parts = [];
         foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
               continue;
            }
            if ($segment === '..') {
               if ($parts !== []) {
                  $last = $parts[count($parts) - 1];
                  if ($last !== '..') {
                     $prefix = '/' . implode('/', $parts);
                     if (is_link($prefix) === false) {
                        array_pop($parts);
                        continue;
                     }
                  }
               }
               else {
                  continue;
               }
            }
            $parts[] = $segment;
         }

         return '/' . implode('/', $parts);
      };

      // ! Preserve the invoked launch directory by its symlink path whenever
      //   `PWD` (or, under systemd `WorkingDirectory` without `PWD`, the parent
      //   of an absolute `argv[0]`) stats to the same `(dev, ino)` as `getcwd()`.
      $invoked = $argv[0] ?? '';
      $directory = $realCwd;
      if ($realCwd !== '') {
         clearstatcache(true, $realCwd);
         $cwdStat = @stat($realCwd);
         if (is_array($cwdStat)) {
            $MatchesCwd = static function (string $candidate) use ($cwdStat, $Normalize): null|string {
               if ($candidate === '' || $candidate[0] !== '/') {
                  return null;
               }
               $normalized = $Normalize($candidate);
               clearstatcache(true, $normalized);
               $st = @stat($normalized);
               if (
                  is_array($st)
                  && (int) $st['dev'] === (int) $cwdStat['dev']
                  && (int) $st['ino'] === (int) $cwdStat['ino']
               ) {
                  return $normalized;
               }

               return null;
            };

            $rawPwd = is_string($_SERVER['PWD'] ?? null)
               ? $_SERVER['PWD']
               : getenv('PWD');
            $preserved = is_string($rawPwd) ? $MatchesCwd($rawPwd) : null;
            if (($preserved === null || $preserved === $realCwd) && $invoked !== '' && $invoked[0] === '/') {
               $cursor = dirname($Normalize($invoked));
               while ($cursor !== '/') {
                  $candidate = $MatchesCwd($cursor);
                  if ($candidate !== null && $candidate !== $realCwd) {
                     $preserved = $candidate;
                     break;
                  }
                  $parent = dirname($cursor);
                  if ($parent === $cursor) {
                     break;
                  }
                  $cursor = $parent;
               }
            }
            if ($preserved !== null) {
               $directory = $preserved;
            }
         }
      }

      $entry = $resolvedEntry;
      if ($invoked !== '' && is_array($originStat)) {
         $handoffPath = getenv(self::RELOAD_HANDOFF_PATH);
         $handoffToken = getenv(self::RELOAD_HANDOFF_TOKEN);
         $handoffPid = getenv(self::RELOAD_HANDOFF_PID);
         $reloading = is_string($handoffPath) && $handoffPath !== '' && strlen($handoffPath) <= self::RELOAD_HANDOFF_MAX_PATH
            && is_string($handoffToken) && preg_match('/^[a-f0-9]{64}$/D', $handoffToken) === 1
            && is_string($handoffPid) && preg_match('/^[1-9][0-9]*$/D', $handoffPid) === 1
            && (int) $handoffPid >= 2;

         /** @var array<int,string> $candidates */
         $candidates = [];
         if ($invoked[0] === '/') {
            $candidates[] = $invoked;
         }
         else {
            if ($directory !== '') {
               $candidates[] = rtrim($directory, '/') . "/{$invoked}";
            }
            if ($realCwd !== '' && $realCwd !== $directory) {
               $candidates[] = rtrim($realCwd, '/') . "/{$invoked}";
            }
            $pwd = is_string($_SERVER['PWD'] ?? null) ? $_SERVER['PWD'] : getenv('PWD');
            if (is_string($pwd) && $pwd !== '' && $pwd[0] === '/' && $pwd !== $directory && $pwd !== $realCwd) {
               $candidates[] = rtrim($pwd, '/') . "/{$invoked}";
            }
         }

         $matched = false;
         $fallbackSymlink = null;
         foreach ($candidates as $candidate) {
            $normalized = $Normalize($candidate);
            clearstatcache(true, $normalized);
            $invokedStat = @stat($normalized);
            if (
               is_array($invokedStat)
               && (int) $invokedStat['dev'] === (int) $originStat['dev']
               && (int) $invokedStat['ino'] === (int) $originStat['ino']
            ) {
               $entry = $normalized;
               $matched = true;
               break;
            }
            if (
               $reloading
               && $fallbackSymlink === null
               && is_file($normalized)
               && ($normReal = @realpath($normalized)) !== false
               && $normReal !== $normalized
            ) {
               $fallbackSymlink = $normalized;
            }
         }
         if ($matched === false && $fallbackSymlink !== null) {
            $entry = $fallbackSymlink;
         }
      }

      self::$argv = array_merge(
         [$entry],
         array_slice($argv, 1)
      );
      self::$scriptOrigin = [];
      if (is_array($originStat)) {
         self::$scriptOrigin['dev'] = (int) $originStat['dev'];
         self::$scriptOrigin['ino'] = (int) $originStat['ino'];
      }
      if (is_string($originReal)) {
         self::$scriptOrigin['real'] = $originReal;
      }
      self::$directory = $directory;
      // ! Snapshot the launcher's signal mask before receive() — a reload
      //   replaces this with the original mask carried in the relay envelope.
      //   SIG_BLOCK rejects an empty list in PHP, so probe with SIGWINCH and
      //   restore the exact prior mask immediately.
      $Mask = [];
      pcntl_sigprocmask(SIG_BLOCK, [SIGWINCH], $Mask);
      pcntl_sigprocmask(SIG_SETMASK, $Mask);
      self::$mask = $Mask;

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
      // ! What the old image did not hand over is bound now, before any setup:
      //   a listener that cannot be bound leaves the configuration here
      if ($handoff === true && $this->listen(reloaded: true) === false) {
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

      // ? On an ordinary launch there is no handoff, so validate static TLS
      //   credentials (Item 25 / TCP-123) and retain the early bind probes
      //   BEFORE opening any port or daemonizing.
      if ($handoff !== true) {
         $tlsError = $this->vet();
         if ($tlsError !== null) {
            $this->Logger->log(error: "@\\;Server not started: {$tlsError}@\\;");
            if (Display::$segments === Display::NONE) {
               fwrite(STDERR, "Server not started: {$tlsError}\n");
            }
            exit(1);
         }

         $Probes = [];
         /** @var array<int,array<int,string>> $boundByPort */
         $boundByPort = [];
         foreach ($this->resolve() as $spec) {
            $probeCode = 0;
            $probeMessage = '';
            $probeContext = stream_context_create(['socket' => ['so_reuseport' => true, 'ipv6_v6only' => false]]);
            $address = self::format($spec['host'], $spec['port']);
            try {
               $probeSocket = @stream_socket_server(
                  "tcp://{$address}",
                  $probeCode,
                  $probeMessage,
                  STREAM_SERVER_BIND,
                  $probeContext
               );
            }
            catch (Throwable) {
               $probeSocket = false;
            }
            if ($probeSocket === false) {
               foreach ($Probes as $Opened) {
                  fclose($Opened);
               }
               $message = "@\\;Could not bind to {$address}: {$probeMessage}";
               if ($probeCode === 13 || str_contains($probeMessage ?? '', 'Permission denied')) {
                  $message .= '@\;Ports below 1024 require elevated privileges. Try running with `sudo`.@.;';
               }
               $this->Logger->log(error: $message);
               exit(1);
            }
            $Probes[] = $probeSocket;
            // ? Kernel-resolved endpoint collision check: catches hostname/IP
            //   aliases (`localhost` vs `::1`, `127.1` vs `127.0.0.1`) that
            //   Linux `SO_REUSEPORT` would otherwise merge or shadow silently.
            $resolved = self::locate($probeSocket);
            if ($resolved !== null) {
               foreach ($boundByPort[$resolved['port']] ?? [] as $existingHost) {
                  if (Configs::collide($existingHost, $resolved['host'])) {
                     foreach ($Probes as $Opened) {
                        fclose($Opened);
                     }
                     $this->Logger->log(
                        error: "@\\;Conflicting listeners resolved to the same bound endpoint ({$resolved['host']}:{$resolved['port']}).@.;"
                     );
                     exit(1);
                  }
               }
               $boundByPort[$resolved['port']][] = $resolved['host'];
            }
         }
         foreach ($Probes as $Opened) {
            fclose($Opened);
         }

         // ? Serialize simultaneous startups across separate installations
         //   (`BOOTGLY_STORAGE_DIR` different) on the same non-ephemeral
         //   port(s) from before `reserve()` until after `listen()` binds them.
         $lockPorts = [];
         foreach ($this->resolve() as $spec) {
            if ($spec['port'] > 0) {
               $lockPorts[$spec['port']] = $spec['port'];
            }
         }
         if ($lockPorts !== []) {
            $lockList = array_values($lockPorts);
            sort($lockList);
            if ($this->guard($lockList) === false) {
               $portText = implode(', ', $lockList);
               $this->Logger->log(
                  warning: "@\\;Bind lock unavailable for port(s) {$portText}; proceeding with direct exclusive port probe.@\\;"
               );
            }
         }

         // ? The probes above set `so_reuseport`, which silently shares a port
         //   held by another Bootgly server of the same UID (TCP-10 / TCP-132).
         //   Re-probe each non-ephemeral endpoint exclusively, one at a time.
         foreach ($this->resolve() as $spec) {
            [$free, $probeCode, $probeMessage] = self::reserve($spec['host'], $spec['port']);
            if ($free) {
               continue;
            }

            $this->unlock();
            $address = self::format($spec['host'], $spec['port']);
            // ? Preserve the same-project lock message without creating a lock
            //   file when this refused start is for a different port/project.
            if (is_file($State->pidLockFile) && $State->lock(LOCK_EX | LOCK_NB) === false) {
               $message = '@\;Another instance is already running on port ' . ($this->port ?? 0) . '.@\;Use `project stop <name> <port>` to stop it or start this one on another port (PORT env).@.;';
            }
            else {
               $State->lock(LOCK_UN);
               $message = "@\\;Could not bind to {$address}: {$probeMessage}";
               if ($probeCode === 13 || str_contains($probeMessage, 'Permission denied')) {
                  $message .= '@\;Ports below 1024 require elevated privileges. Try running with `sudo`.@.;';
               }
            }
            $this->Logger->log(error: $message);
            exit(1);
         }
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

      // ? Never carry lifecycle signals (`self::SIGNALS`) inside the preserved
      //   launcher mask: a server launched from a signal-masked parent (e.g.
      //   inside a signal handler or supervisor) unblocks `self::SIGNALS` when
      //   handlers are installed, so stripping them here keeps `$Stops` live
      //   during `reload()` and prevents a reloaded master from re-blocking
      //   SIGTERM/SIGUSR2/SIGCHLD/SIGURG on handoff.
      self::$mask = array_values(array_diff(self::$mask, self::SIGNALS));

      // ? A reload kept SIGUSR2 and the stop signals blocked across execve:
      //   now that the fresh master owns its handlers, restore the launcher's
      //   non-server mask and dispatch anything held — a pending stop (PID 1
      //   included) ends the server before any worker is forked, and a second
      //   SIGUSR2 is queued for the first loop turn.
      if ($handoff === true) {
         if (@pcntl_sigprocmask(SIG_SETMASK, self::$mask) === false) {
            @pcntl_sigprocmask(SIG_SETMASK, []);
         }
         pcntl_signal_dispatch();
         if ($this->halt() || $this->Process->stopping) {
            $this->unlock();
            return false;
         }
      }
      else {
         @pcntl_sigprocmask(SIG_UNBLOCK, self::SIGNALS);
         pcntl_signal_dispatch();
         if ($this->halt() || $this->Process->stopping) {
            $this->unlock();
            return false;
         }
      }

      // @ Pre-fork setup hook (e.g. HTTP upload counter, WS broadcast bus).
      $this->booting();

      // ! Pre-bind one SO_REUSEPORT listener per worker in the master while it
      //   still has the launch privileges. Each worker inherits only its own
      //   accept queue; the demoted master retains the pool for crash recovery
      //   and a privilege-safe reload handoff.
      if ($handoff !== true) {
         $bound = $this->listen();
         $this->unlock();
         if ($bound === false) {
            exit(1);
         }
      }

      // @ Monitor mode: open the live-log pipe before forking so workers inherit it.
      $this->pipe();

      // @ Fork process workers — each runs the overridable worker() boot body.
      $this->Logger->log(notice: "Forking {$this->workers} workers... @.;");
      // ! One beacon pair per slot, before the fork: `classify()` tells a
      //   worker that died at boot from one that served by its byte, `attest()`
      //   proves startup readiness when a node uses the beacon barrier, and a
      //   recycle is announced on it.
      $Pairs = [];
      for ($index = 0; $index < $this->workers; $index++) {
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
         $this->pool = [];
      }

      // @ Set master process title
      $this->Process->title = $this->process . ': master process';

      // @ Publish the live-log tap socket — master-only, post-fork, pre-demote
      //   (its pathname joins the instance state saved just below).
      $this->tap();

      // @ Save full process state (master + workers + host + port). In Daemon
      //   mode detach() already installed the final master PID before workers
      //   were created, so every listed PID is its actual child. Routed through
      //   publish() so a full storage disk never ends a reload or blocks a start;
      //   heed() retries every turn until the save lands.
      $this->publish();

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
         $this->vacate();
         $this->sweep();
         foreach ($this->Beacons as $End) {
            is_resource($End) && fclose($End);
         }
         $this->Beacons = [];
         $this->words = [];
         foreach ($this->Listeners as $Listener) {
            fclose($Listener);
         }
         $this->Listeners = [];
         $this->pool = [];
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
      //   On initial startup (`$handoff !== true`), an exception propagates so
      //   daemon launchers and startup callers observe the failure; on `SIGUSR2`
      //   reload (`$handoff === true`), catch and log so the live reloaded
      //   server stays online.
      if ($this->onServerStarted !== null) {
         if ($handoff === true) {
            try {
               ($this->onServerStarted)($this);
            }
            catch (Throwable $Throwable) {
               Throwables::notify($Throwable, ['origin' => 'server.started']);
               $class = $Throwable::class;
               $safe = Reporter::defuse($Throwable->getMessage());
               $this->Logger->log(
                  error: "@\\;Unhandled exception in ServerStarted listener ({$class}): {$safe}@\\;"
               );
            }
         }
         else {
            ($this->onServerStarted)($this);
         }
      }

      // @ A daemon launcher reports success only after state, workers,
      //   privilege drop and the node-specific startup hook all completed.
      $this->announce();

      // @ Launch banner on the modes that keep the terminal — on Daemon mode
      //   the launcher fires the same hook on its own side, before detaching
      if ($this->Mode !== Modes::Daemon && $this->onServerAdvertised !== null) {
         try {
            ($this->onServerAdvertised)($this);
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'server.advertised']);
            $class = $Throwable::class;
            $safe = Reporter::defuse($Throwable->getMessage());
            $this->Logger->log(
               error: "@\\;Unhandled exception in ServerAdvertised listener ({$class}): {$safe}@\\;"
            );
         }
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
      $state = [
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

      $endpoints = $this->resolve();
      if (count($endpoints) > 1) {
         $state['listeners'] = array_map(
            static fn (array $spec): array => [
               'host' => $spec['host'],
               'port' => $spec['port'],
               'scheme' => rtrim($spec['scheme'], ':/')
            ],
            array_values($endpoints)
         );
      }

      // :
      return $state;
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
      $this->stopPending = 0;
      $this->interrupted = false;
      $this->drainBudget = 0;
      $this->drainDeadline = 0;
      $this->DrainPass = null;
      $this->drainTimer = 0;
      $this->lastTimer = 0;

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
      $this->forget();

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
      if ($Emitter->check(Worker::Boot)) {
         try {
            $Emitter->emit(Worker::Boot, $index);
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'worker.boot', 'worker' => $index]);
            $class = $Throwable::class;
            $safe = Reporter::defuse($Throwable->getMessage());
            $this->Logger->log(
               error: "@\\;Worker #{$index} boot listener threw ({$class}): {$safe}@\\;"
            );
         }
      }

      // @ Adopt this worker's pre-bound SO_REUSEPORT listener.
      $this->instance();
      // ! Paused before the listener's admission below: a resume delivered
      //   there (asynchronous delivery) finds this worker paused, and wins
      if ($paused) {
         $this->Status = Status::Paused;
      }

      // ! The master probes every listener before forking, but the worker is
      //   the final owner of this selector. Refuse service before node wiring
      //   or loop entry if any exact inherited descriptor cannot be retained.
      if ($this->enlist() === false) {
         $this->Logger->log(
            critical: '@\;Worker listener rejected by the event backend; refusing to enter the event loop.@\;'
         );
         exit(1);
      }
      // ? Paused — booted so, or by a pause delivered in that admission —
      //   and not resumed since: admitted above, then out of the accept set
      //   until the master resumes it (`resume()`)
      if ($this->Status === Status::Paused) {
         foreach ($this->gather() as $Socket) {
            self::$Event->del($Socket, Events::EVENT_CONNECT);
         }
      }

      // @ Collectors (off: nothing is built)
      $this->observe();

      // @ Per-worker wiring hook (e.g. WS cross-worker relay). Default: nothing.
      $this->wire($index);

      // @ Worker recycling: this worker's own limit, drawn once. A Test-mode
      //   master never reforks, so recycling there would only lose workers
      self::$dispatches = 0;
      self::$recycling = false;
      self::$draining = false;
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

      // @ Poll readiness telemetry — observable scalars on PHP 8.6's `Io\Poll` loop
      if ($Loop instanceof Poll) {
         $Observability->Metrics
            ->push(new Gauge(
               name: 'event_loop_poll_scanning',
               help: 'Whether PHP 8.6 Io\\Poll buffered-reader per-wait scan is active on this worker (1 = scanning, 0 = edge-clean).',
               observe: static fn (): int => $Loop->scanning ? 1 : 0
            ))
            ->push(new Counter(
               name: 'event_loop_poll_forced_rearms_total',
               help: 'Forced same-mask modifyEvents() rearms performed by the Io\\Poll loop.',
               observe: static fn (): int => $Loop->rearms
            ))
            ->push(new Counter(
               name: 'event_loop_poll_exemptions_total',
               help: 'Read dispatches exempted from forced rearm via the Drain contract.',
               observe: static fn (): int => $Loop->exemptions
            ))
            ->push(new Counter(
               name: 'event_loop_poll_revisits_total',
               help: 'Non-core read dispatches queued for buffered unread bytes.',
               observe: static fn (): int => $Loop->revisits
            ));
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
         self::$Event->add($Listener, Events::EVENT_CONNECT, true) === false
      ) {
         return false;
      }

      return self::$Event->del($Listener, Events::EVENT_CONNECT);
   }

   /**
    * Effective list of listener specifications — primary (`0`) synced to
    * `$host`/`$port`/`$secure`, followed by any additional listeners.
    *
    * @return array<int,array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}>
    */
   protected function resolve (): array
   {
      $scheme = rtrim($this->socket ?? 'tcp', ':/');
      if ($this->listeners === []) {
         return [[
            'host' => $this->host ?? '0.0.0.0',
            'port' => $this->port ?? 0,
            'secure' => $this->secure,
            'scheme' => $scheme
         ]];
      }

      $endpoints = $this->listeners;
      if (isSet($endpoints[0])) {
         $primary = $endpoints[0];
         $endpoints[0] = [
            'host' => $this->host ?? $primary['host'],
            'port' => $this->port ?? $primary['port'],
            'secure' => $this->secure,
            'scheme' => $primary['scheme'] !== '' ? $primary['scheme'] : $scheme
         ];
      }

      // :
      return $endpoints;
   }

   /**
    * Active worker listening sockets (falling back to the primary `$Socket`
    * when a test or subclass assigned it directly without running `instance()`).
    *
    * @return array<int,resource>
    */
   private function gather (): array
   {
      if ($this->Sockets !== []) {
         return $this->Sockets;
      }
      if (is_resource($this->Socket ?? null)) { // @phpstan-ignore nullCoalesce.property
         return [0 => $this->Socket];
      }

      // :
      return [];
   }

   /**
    * Register every worker listening socket on the event loop atomically.
    * On any refusal, rolls back the sockets registered in this attempt.
    */
   private function enlist (): bool
   {
      $Sockets = $this->gather();
      if ($Sockets === []) {
         return false;
      }

      $Added = [];
      foreach ($Sockets as $Socket) {
         if (self::$Event->add($Socket, self::$Event::EVENT_CONNECT, true) === false) {
            foreach ($Added as $Registered) {
               self::$Event->del($Registered, self::$Event::EVENT_CONNECT);
            }

            return false;
         }
         $Added[] = $Socket;
      }

      // :
      return true;
   }

   /**
    * Build the stream-context array for one listener's optional TLS options.
    *
    * @param null|array<string,mixed> $secure
    *
    * @return array<string,array<string,mixed>>
    */
   private function build (#[SensitiveParameter] null|array $secure): array
   {
      $context = [
         'socket' => [
            'backlog' => 102400,
            'so_reuseport' => true,
            'ipv6_v6only' => false
         ]
      ];
      if (! empty($secure)) {
         $context['ssl'] = $secure;
      }

      // :
      return $context;
   }

   /**
    * Format a bind host and port for `stream_socket_server()` (bracketing raw IPv6).
    */
   protected static function format (string $host, int $port): string
   {
      if (str_contains($host, ':') && str_starts_with($host, '[') === false) {
         return "[{$host}]:{$port}";
      }

      // :
      return "{$host}:{$port}";
   }

   /**
    * Optional per-listener suffix shown in `advertise()` (nodes override it to
    * surface protocol modes such as HTTP/1.1 or HTTP/2).
    */
   protected function annotate (int $index): string
   {
      return '';
   }

   /**
    * Create a new instance of the server.
    * 
    * @return resource|false
    */
   public function instance ()
   {
      $endpoints = $this->resolve();
      $this->Sockets = [];
      $this->listening = [];

      if ($this->Listeners !== []) {
         $index = max(0, Process::$index - 1);
         $kept = [];

         if ($this->pool !== []) {
            foreach ($this->pool as $listenerIndex => $keys) {
               if ($keys === []) {
                  continue;
               }
               $slotKey = $keys[$index % count($keys)];
               if (isSet($this->Listeners[$slotKey])) {
                  $this->Sockets[$listenerIndex] = $this->Listeners[$slotKey];
                  $kept[$slotKey] = true;
               }
            }
         }
         else {
            $slotKey = $index % count($this->Listeners);
            $this->Sockets[0] = $this->Listeners[$slotKey];
            $kept[$slotKey] = true;
         }

         foreach ($this->Listeners as $key => $Listener) {
            if (isSet($kept[$key]) === false) {
               fclose($Listener);
            }
         }
         $this->Listeners = [];
         $this->pool = [];

         if (isSet($this->Sockets[0]) === false) {
            foreach ($this->Sockets as $Opened) {
               fclose($Opened);
            }
            $this->Sockets = [];
            $this->Logger->log(
               critical: '@\;Server not started: primary listener missing from inherited pool.@\;'
            );
            exit(1);
         }
         $this->Socket = $this->Sockets[0];
      }
      else {
         $Opened = [];
         /** @var array<int,array<int,string>> $boundByPort */
         $boundByPort = [];
         foreach (array_keys($endpoints) as $listenerIndex) {
            $Bound = $this->open(assign: true, listener: $listenerIndex);
            if ($Bound === false) {
               foreach ($Opened as $Socket) {
                  fclose($Socket);
               }
               $this->Sockets = [];
               $this->listening = [];
               // ! `open()` already logged the specific cause, but this abort is
               //   silent to anyone who lowered the display level — and a server
               //   that refuses to start must always say so.
               $this->Logger->log(
                  critical: '@\;Server not started: no listener could be bound.@\;'
               );
               exit(1);
            }
            $Opened[] = $Bound;
            $resolved = self::locate($Bound);
            if ($resolved !== null) {
               foreach ($boundByPort[$resolved['port']] ?? [] as $existingHost) {
                  if (Configs::collide($existingHost, $resolved['host'])) {
                     foreach ($Opened as $Socket) {
                        fclose($Socket);
                     }
                     $this->Sockets = [];
                     $this->listening = [];
                     $this->Logger->log(
                        critical: "@\\;Server not started: conflicting listeners resolved to {$resolved['host']}:{$resolved['port']}.@\\;"
                     );
                     exit(1);
                  }
               }
               $boundByPort[$resolved['port']][] = $resolved['host'];
            }
         }
      }

      foreach ($this->Sockets as $listenerIndex => $Socket) {
         if ($this->prepare($Socket, $listenerIndex) === false) {
            foreach ($this->Sockets as $Opened) {
               fclose($Opened);
            }
            $this->Sockets = [];
            $this->listening = [];
            $this->Logger->log(error: '@\;Failed to prepare the inherited listener.@\;');
            exit(1);
         }
         $this->listening[(int) $Socket] = [
            'index' => $listenerIndex,
            'secure' => ! empty($endpoints[$listenerIndex]['secure'] ?? null)
         ];
      }

      // @ Drop privileges if configured
      $this->demote();

      $this->Status = Status::Running;

      return $this->Socket;
   }

   /**
    * Bind the master-owned SO_REUSEPORT pool across every configured listener and worker.
    *
    * @param bool $reloaded Whether the pool holds the listeners the previous image handed over.
    *    They are kept, and an additional listener that cannot be bound is left out with a critical
    *    record: there is no previous image to fall back to. The primary one is always required. A
    *    listener that binds, but not once per worker, goes on with one socket for all of them.
    */
   private function listen (bool $reloaded = false): bool
   {
      if ($reloaded === false) {
         $this->Listeners = [];
         $this->pool = [];
      }
      $endpoints = $this->resolve();
      $workers = max(1, $this->workers);
      /** @var array<int,array<int,string>> $boundByPort */
      $boundByPort = [];
      foreach ($this->pool as $keys) {
         $resolved = self::locate($this->Listeners[$keys[0] ?? -1] ?? null);
         if ($resolved !== null) {
            $boundByPort[$resolved['port']][] = $resolved['host'];
         }
      }

      foreach ($endpoints as $listenerIndex => $spec) {
         // ? Handed over by the previous image: kept as it is, however many
         //   workers there are now — they share its sockets
         if (isSet($this->pool[$listenerIndex])) {
            continue;
         }

         $bindPort = $spec['port'];
         /** @var array<int,resource> $Bound */
         $Bound = [];
         $failure = '';

         for ($worker = 0; $worker < $workers; $worker++) {
            // ! On a reload, `claim()` may hold the first one already
            $Listener = $worker === 0 ? ($this->Claimed[$listenerIndex] ?? null) : null;
            // ? On reload, newly added non-ephemeral ports not already held by
            //   this server must pass an exclusive (non-`so_reuseport`) probe so
            //   another Bootgly server's port is never silently shared (TCP-132).
            //   First resolve with `so_reuseport` to preserve internal alias
            //   collision diagnostics (e.g. `127.1` vs `127.0.0.1`).
            if ($reloaded && $worker === 0 && $Listener === null && $bindPort > 0) {
               $probeAddress = self::format($spec['host'], $bindPort);
               $guardedPort = $this->guard([$bindPort]);
               if ($guardedPort === false) {
                  $this->Logger->log(
                     warning: "@\\;Bind lock unavailable for port {$bindPort}; proceeding with direct exclusive port probe.@\\;"
                  );
               }
               $reuseProbe = @stream_socket_server(
                  "tcp://{$probeAddress}",
                  $pCode,
                  $pMsg,
                  STREAM_SERVER_BIND,
                  stream_context_create(['socket' => ['so_reuseport' => true, 'ipv6_v6only' => false]])
               );
               if ($reuseProbe !== false) {
                  $resolvedProbe = self::locate($reuseProbe);
                  fclose($reuseProbe);
                  $collidesSelf = false;
                  if ($resolvedProbe !== null) {
                     foreach ($boundByPort[$resolvedProbe['port']] ?? [] as $existingHost) {
                        if (Configs::collide($existingHost, $resolvedProbe['host'])) {
                           $collidesSelf = true;
                           break;
                        }
                     }
                  }
                  if ($collidesSelf === false) {
                     $probeTargetHost = $resolvedProbe['host'] ?? $spec['host'];
                     [$free, , $probeMessage] = self::reserve($probeTargetHost, $bindPort);
                     if ($free === false) {
                        if ($guardedPort) {
                           $this->unlock();
                        }
                        $this->Logger->log(error: "@\\;Could not bind to {$probeAddress}: {$probeMessage}");
                        $failure = 'it could not be bound';
                        break;
                     }
                  }
               }
            }
            $Listener ??= $this->open(assign: false, listener: $listenerIndex, port: $bindPort);
            if ($reloaded && $worker === 0 && $this->portLocks !== []) {
               $this->unlock();
            }
            // ? `open()` logged the cause
            if ($Listener === false) {
               // ?: Out of descriptors, most likely: one is enough, the others are given back
               if ($reloaded && $worker > 0) {
                  foreach (array_slice($Bound, 1) as $Spare) {
                     fclose($Spare);
                  }
                  $Bound = [$Bound[0]];
                  $address = self::format($spec['host'], $bindPort);
                  $this->Logger->log(
                     warning: "@\\;The {$workers} workers share one socket on {$address}: another one could not be opened.@\\;"
                  );
                  break;
               }
               $failure = 'it could not be bound';
               break;
            }
            $Bound[] = $Listener;
            // ? Kernel-resolved endpoint collision check across distinct
            //   listener indices (catches hostname/IP aliases on SO_REUSEPORT)
            //   and ephemeral `port: 0` pinning across sibling workers.
            if ($worker === 0) {
               $resolved = self::locate($Listener);
               if ($resolved !== null) {
                  foreach ($boundByPort[$resolved['port']] ?? [] as $existingHost) {
                     if (Configs::collide($existingHost, $resolved['host'])) {
                        $failure = 'another listener is bound to the same endpoint';
                        $this->Logger->log(
                           error: "@\\;Conflicting listeners resolved to the same bound endpoint ({$resolved['host']}:{$resolved['port']}).@.;"
                        );
                        break 2;
                     }
                  }
                  $boundByPort[$resolved['port']][] = $resolved['host'];
                  if ($bindPort === 0 && $workers > 1) {
                     $bindPort = $resolved['port'];
                  }
               }
            }
         }

         if ($failure !== '') {
            foreach ($Bound as $Listener) {
               fclose($Listener);
            }
            // ? Serve without it: the others still answer
            if ($reloaded && $listenerIndex > 0) {
               $address = self::format($spec['host'], $spec['port']);
               $this->Logger->log(critical: "@\\;Reloaded without the listener {$address}: {$failure}.@\\;");
               $this->forfeit($listenerIndex);
               continue;
            }

            foreach ($this->Listeners as $Listener) {
               fclose($Listener);
            }
            $this->Listeners = [];
            $this->pool = [];

            return false;
         }

         $this->pool[$listenerIndex] = [];
         foreach ($Bound as $Listener) {
            $key = count($this->Listeners);
            $this->Listeners[$key] = $Listener;
            $this->pool[$listenerIndex][] = $key;
         }
      }
      $this->Claimed = [];

      return true;
   }

   /**
    * Give up an additional listener a reload could not bind, so that nothing
    * reports, prepares or waits for it. The next reload tries it again.
    */
   protected function forfeit (int $index): void
   {
      unset($this->listeners[$index]);
   }

   /**
    * What the primary listener serves, for the image after a reload: see
    * `restore()`. Nodes add what their own listeners carry.
    *
    * @return array<string,mixed> Only what JSON carries unchanged is handed over.
    */
   protected function recall (): array
   {
      $spec = $this->resolve()[0];

      // :
      return ['secure' => $spec['secure'], 'scheme' => $spec['scheme']];
   }

   /**
    * Add the primary listener of the previous image to the configuration, as
    * it was: with its own TLS options, never with those of another listener.
    *
    * @param array{host:string,port:int} $former Its address.
    * @param array<string,mixed> $primary What it served — see `recall()`.
    *
    * @return int Its listener index.
    */
   protected function restore (array $former, #[SensitiveParameter] array $primary): int
   {
      // ! After every other one, so that no listener changes its index
      $listeners = $this->resolve();
      $index = (int) array_key_last($listeners) + 1;
      /** @var null|array<string,mixed> $secure */
      $secure = $primary['secure'] ?? null;
      $scheme = $primary['scheme'] ?? null;

      $listeners[$index] = [
         'host' => $former['host'],
         'port' => $former['port'],
         'secure' => $secure,
         'scheme' => is_string($scheme) ? $scheme : $listeners[0]['scheme']
      ];
      $this->listeners = $listeners;

      // :
      return $index;
   }

   /**
    * Make an additional listener the primary one, and the primary one an
    * additional: each keeps its address and everything it is configured with.
    */
   protected function transpose (int $index): void
   {
      $listeners = $this->resolve();
      [$listeners[0], $listeners[$index]] = [$listeners[$index], $listeners[0]];
      $this->listeners = $listeners;

      $this->host = $listeners[0]['host'];
      $this->port = $listeners[0]['port'];
      $this->secure = $listeners[0]['secure'];
      $this->socket = "{$listeners[0]['scheme']}://";

      // @@ What is kept by listener index
      $Decoders = self::$Decoders;
      $Protocols = self::$ListenerProtocols;
      unset(
         self::$Decoders[0], self::$Decoders[$index],
         self::$ListenerProtocols[0], self::$ListenerProtocols[$index]
      );
      foreach ([0 => $index, $index => 0] as $to => $from) {
         if (isSet($Decoders[$from])) {
            self::$Decoders[$to] = $Decoders[$from];
         }
         if (isSet($Protocols[$from])) {
            self::$ListenerProtocols[$to] = $Protocols[$from];
         }
      }
   }

   /**
    * The instance of the former primary port ended by a reload that moved it:
    * nodes remove what they keep under its name, as `conclude()` does on a stop.
    */
   protected function dissolve (State $Former): void
   {
      // ...
   }

   /**
    * Claim the configured primary address on a reload: bind it, unless the
    * previous image serves it already, and lock its instance when the port is
    * another one.
    *
    * @param array<int,array{host:string,port:int}> $Relayed The addresses of the previous image.
    * @param array<int,array<int,resource>> $Grouped Its listeners, by the same index. The former
    *    primary one is closed here when it is what holds the wanted address.
    * @param array<int,array{host:string,port:int}> $Named The addresses of the configuration.
    *
    * @return array{string,null|resource} Why the address cannot be taken (`''` when it is), and the
    *    socket bound on it, if any.
    */
   private function claim (array $Relayed, array &$Grouped, array $Named): array
   {
      $endpoint = $Named[0];
      $former = $Relayed[0];
      $Listener = null;
      $State = $this->Process->State;
      $moved = $endpoint['port'] !== $former['port'];

      // ? The port names the instance. One that another instance holds is not
      //   bound, not even for a moment: the kernel would hand it clients of that
      //   instance
      $locked = $moved && is_file($State->pidLockFile);
      if ($locked && $State->lock(LOCK_EX | LOCK_NB) === false) {
         return ['the instance lock of its port could not be taken', null];
      }

      if (in_array($endpoint, $Relayed, true) === false) {
         // ? A listener bound by root, before the server dropped its privileges,
         //   shares its port with no socket of this identity. On the same port
         //   the former primary has to leave first; a port only root binds
         //   (EACCES) is no reason to give it up.
         if (
            $this->demoted
            && $moved === false
            && $endpoint['port'] > 0
            && in_array($former, $Named, true) === false
         ) {
            $code = 0;
            $message = '';
            $address = self::format($endpoint['host'], $endpoint['port']);
            $Probe = @stream_socket_server(
               "tcp://{$address}",
               $code,
               $message,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create($this->build(null))
            );
            if ($Probe !== false) {
               fclose($Probe);
            }
            // ? PHP gives the message of a refused bind, never its number
            else if ($message === posix_strerror(SOCKET_EADDRINUSE)) {
               foreach ($Grouped[0] as $Socket) {
                  fclose($Socket);
               }
               unset($Grouped[0]);
            }
         }

         // ? Newly claimed primary port not already held by any relayed socket
         //   of this server: refuse if another Bootgly server of this UID holds
         //   it via `so_reuseport` (TCP-132), while preserving self-alias and
         //   same-port host widening diagnostics.
         $guardedClaim = false;
         if ($endpoint['port'] > 0) {
            $probeAddress = self::format($endpoint['host'], $endpoint['port']);
            $guardedClaim = $this->guard([$endpoint['port']]);
            if ($guardedClaim === false) {
               $this->Logger->log(
                  warning: "@\\;Bind lock unavailable for port {$endpoint['port']}; proceeding with direct exclusive port probe.@\\;"
               );
            }
            $reuseProbe = @stream_socket_server(
               "tcp://{$probeAddress}",
               $pCode,
               $pMsg,
               STREAM_SERVER_BIND,
               stream_context_create(['socket' => ['so_reuseport' => true, 'ipv6_v6only' => false]])
            );
            if ($reuseProbe !== false) {
               $resolvedProbe = self::locate($reuseProbe);
               fclose($reuseProbe);
               $heldBySelf = false;
               if ($resolvedProbe !== null) {
                  foreach ($Grouped as $Group) {
                     $served = self::locate($Group[0] ?? null);
                     if (
                        $served !== null
                        && $served['port'] === $resolvedProbe['port']
                        && Configs::collide($served['host'], $resolvedProbe['host'])
                     ) {
                        $heldBySelf = true;
                        break;
                     }
                  }
               }
               if ($heldBySelf === false) {
                  $probeTargetHost = $resolvedProbe['host'] ?? $endpoint['host'];
                  [$free, , $probeMessage] = self::reserve($probeTargetHost, $endpoint['port']);
                  if ($free === false) {
                     if ($guardedClaim) {
                        $this->unlock();
                     }
                     $this->Logger->log(error: "@\\;Could not bind to {$probeAddress}: {$probeMessage}");
                     $locked && $State->lock(LOCK_UN);

                     return ['it could not be bound', null];
                  }
               }
            }
         }

         // ? `open()` logs the cause
         $Listener = $this->open(assign: false);
         if ($guardedClaim) {
            $this->unlock();
         }
         if ($Listener === false) {
            $locked && $State->lock(LOCK_UN);

            return ['it could not be bound', null];
         }

         // ? A name may lead to the address of another listener
         $bound = self::locate($Listener);
         foreach ($Grouped as $index => $Group) {
            $served = in_array($Relayed[$index], $Named, true) ? self::locate($Group[0] ?? null) : null;
            if (
               $bound !== null && $served !== null
               && $bound['port'] === $served['port']
               && Configs::collide($bound['host'], $served['host'])
            ) {
               fclose($Listener);
               $locked && $State->lock(LOCK_UN);

               return ['another listener is bound to the same endpoint', null];
            }
         }
      }

      // ? No lock file yet: only creating it can fail
      if ($moved && $locked === false && $State->lock(LOCK_EX | LOCK_NB) === false) {
         return ['the instance lock of its port could not be taken', $Listener];
      }

      // :
      return ['', $Listener];
   }

   /**
    * Go on under the former primary address, when the configured one cannot be
    * claimed on a reload. An address is only ever served as it is configured
    * or, when the configuration names it nowhere, as the previous image served
    * it; the refused one becomes an additional listener, or leaves.
    *
    * @param array{host:string,port:int} $former The former primary address.
    * @param null|int $index The additional listener that names it, if any.
    * @param null|array<string,mixed> $primary What was served there (`recall()`), if known.
    * @param string $refusal Why the configured address cannot be claimed.
    * @param bool $served Whether the configured address can still be served.
    *
    * @return null|int The listener index of the refused address from now on; null when no address
    *    can go on without being exposed.
    */
   private function retain (
      array $former,
      null|int $index,
      #[SensitiveParameter] null|array $primary,
      string $refusal,
      bool $served
   ): null|int
   {
      $listeners = $this->resolve();
      $wanted = self::format($listeners[0]['host'], $listeners[0]['port']);
      $kept = self::format($former['host'], $former['port']);
      $named = $index !== null;

      if ($index === null) {
         // ? Never guess what an address served, nor answer for one that the
         //   configuration secures in another way: in cleartext, or asking its
         //   clients for less
         $risk = $primary === null ? "what {$kept} was serving is not known" : '';
         /** @var null|array<string,mixed> $secure */
         $secure = $primary['secure'] ?? null;
         // ! What a server presents, not what it demands
         $presented = [
            'local_cert' => true, 'local_pk' => true, 'passphrase' => true,
            'SNI_server_certs' => true, 'alpn_protocols' => true
         ];
         $literal = @inet_pton($former['host']) !== false;
         foreach ($primary === null ? [] : $listeners as $spec) {
            $host = Configs::normalize($spec['host']);
            if (
               empty($spec['secure'])
               || $spec['port'] !== $former['port']
               // ? A name, on either side, may lead to the address of the other
               || ($literal && @inet_pton($host) !== false && Configs::collide($host, $former['host']) === false)
            ) {
               continue;
            }

            $address = self::format($spec['host'], $spec['port']);
            if (empty($secure)) {
               $risk = "{$kept} would answer in cleartext for {$address}, which is configured with TLS";
            }
            else if (array_diff_key($spec['secure'], $presented) != array_diff_key($secure, $presented)) {
               $risk = "{$kept} would answer for {$address}, which is configured with other TLS options";
            }
         }
         if ($primary === null || $risk !== '') {
            $this->Logger->log(
               critical: "@\\;Server ended by the reload: {$wanted} cannot be the primary address, {$refusal}, and {$risk}. Start the server again.@\\;"
            );

            return null;
         }

         $index = $this->restore($former, $primary);
      }

      // @ The former address names the instance: it is the primary one
      $this->transpose($index);
      if ($served === false) {
         $this->forfeit($index);
      }
      $this->Process->State->qualify((string) $former['port']);
      Record::$qualifier = (string) $former['port'];

      $listeners = $this->resolve();
      $modes = [];
      foreach ([0, $index] as $listener) {
         $modes[] = empty($listeners[$listener]['secure'] ?? null) ? 'in cleartext' : 'over TLS';
      }
      if ($named && $served) {
         $this->Logger->log(
            warning: "@\\;Reloaded with {$kept} still the primary listener, not {$wanted}: {$refusal}. Both answer as configured, {$kept} {$modes[0]} and {$wanted} {$modes[1]}, and the instance keeps the port {$former['port']}. A restart moves it.@\\;"
         );

         return $index;
      }

      $how = $named ? 'as configured' : 'as before the reload';
      $other = $served ? "{$wanted} answers {$modes[1]}, as an additional listener" : "{$wanted} has no listener";
      $this->Logger->log(
         critical: "@\\;Reloaded on the former address {$kept}, not on {$wanted}: {$refusal}. {$kept} answers {$modes[0]}, {$how}; {$other}. The next reload tries it again; a server launched as root takes a restart.@\\;"
      );

      // :
      return $index;
   }

   /**
    * Probe one TCP endpoint exclusively (without `so_reuseport`, bind-only) so
    * a port already bound by another Bootgly server of the same UID fails with
    * `EADDRINUSE` instead of silently sharing traffic.
    *
    * When `$host` is a hostname (e.g. `localhost` resolving to both `::1` and
    * `127.0.0.1`), first resolve the exact numeric IP that a `so_reuseport`
    * bind selects so the exclusive probe checks that exact address rather than
    * silently falling through to a free fallback address family.
    *
    * @return array{bool,int,string} [free, code, message]
    */
   private static function reserve (string $host, int $port): array
   {
      if ($port === 0) {
         return [true, 0, ''];
      }

      $probeHost = $host;
      if (@inet_pton(Configs::normalize($host)) === false) {
         $reuseCode = 0;
         $reuseMessage = '';
         $reuseAddress = self::format($host, $port);
         try {
            $ReuseSocket = @stream_socket_server(
               "tcp://{$reuseAddress}",
               $reuseCode,
               $reuseMessage,
               STREAM_SERVER_BIND,
               stream_context_create(['socket' => ['so_reuseport' => true, 'ipv6_v6only' => false]])
            );
         }
         catch (Throwable) {
            $ReuseSocket = false;
         }
         if ($ReuseSocket === false) {
            return [false, (int) $reuseCode, (string) $reuseMessage];
         }
         $resolved = self::locate($ReuseSocket);
         fclose($ReuseSocket);
         if ($resolved !== null) {
            $probeHost = $resolved['host'];
         }
      }

      $code = 0;
      $message = '';
      $address = self::format($probeHost, $port);
      try {
         $Socket = @stream_socket_server(
            "tcp://{$address}",
            $code,
            $message,
            STREAM_SERVER_BIND,
            stream_context_create(['socket' => ['ipv6_v6only' => false]])
         );
      }
      catch (Throwable) {
         $Socket = false;
      }
      if ($Socket !== false) {
         fclose($Socket);

         return [true, 0, ''];
      }

      // :
      return [false, (int) $code, (string) $message];
   }

   /**
    * Acquire cross-installation per-port reservation locks (sorted ascending to
    * avoid deadlock) held from before `reserve()` until after `listen()` binds
    * the real listening sockets.
    *
    * Tier 1 (preferred): `flock()` inside a verified per-UID `0700` runtime
    * directory (`/run/bootgly` for root; `$XDG_RUNTIME_DIR/bootgly` or
    * `/run/user/<euid>/bootgly` for non-root) that foreign UIDs cannot squat.
    * Tier 2 (fallback): Linux abstract Unix socket `\0bootgly-tcp-bind-<euid>-<port>`
    * with `/proc/net/unix` + `/proc/<pid>/fd` ownership inspection so a foreign
    * local user squatting the name cannot stall startup.
    * Tier 3 (last resort): `flock()` in a temporary shelf, skipping foreign-owned
    * or symlinked lock paths cleanly.
    *
    * @param array<int,int> $ports Sorted positive TCP port numbers.
    */
   private function guard (array $ports): bool
   {
      $euid = function_exists('posix_geteuid') ? posix_geteuid() : 0;

      // @ Tier 1: resolve/create a private per-UID 0700 runtime directory
      $privateDir = null;
      if ($euid === 0) {
         $rootParents = is_dir('/run') ? ['/run'] : ['/var/run'];
         foreach ($rootParents as $base) {
            $baseStat = @lstat($base);
            if (
               is_array($baseStat) === false
               || ((int) $baseStat['mode'] & 0170000) !== 0040000
               || (int) $baseStat['uid'] !== 0
               || ((int) $baseStat['mode'] & 0022) !== 0
            ) {
               continue;
            }
            $candidate = "{$base}/bootgly";
            if (file_exists($candidate) === false && is_link($candidate) === false) {
               $previousMask = umask(0077);
               @mkdir($candidate, 0700);
               umask($previousMask);
            }
            $dirStat = @lstat($candidate);
            if (
               is_array($dirStat)
               && ((int) $dirStat['mode'] & 0170000) === 0040000
               && (int) $dirStat['uid'] === 0
               && ((int) $dirStat['mode'] & 0077) === 0
            ) {
               $privateDir = $candidate;
               break;
            }
         }
      }
      else {
         $userParents = [];
         $xdg = $_SERVER['XDG_RUNTIME_DIR'] ?? getenv('XDG_RUNTIME_DIR');
         if (is_string($xdg) && $xdg !== '') {
            $trimmed = rtrim($xdg, '/');
            if ($trimmed !== '' && $trimmed[0] === '/' && str_contains($trimmed, "\0") === false) {
               $userParents[] = $trimmed;
            }
         }
         $runUser = "/run/user/{$euid}";
         if (in_array($runUser, $userParents, true) === false) {
            $userParents[] = $runUser;
         }
         foreach ($userParents as $base) {
            if (realpath($base) !== $base) {
               continue;
            }
            $baseStat = @lstat($base);
            if (
               is_array($baseStat) === false
               || ((int) $baseStat['mode'] & 0170000) !== 0040000
               || (int) $baseStat['uid'] !== $euid
               || ((int) $baseStat['mode'] & 0077) !== 0
            ) {
               continue;
            }
            $candidate = "{$base}/bootgly";
            if (file_exists($candidate) === false && is_link($candidate) === false) {
               $previousMask = umask(0077);
               @mkdir($candidate, 0700);
               umask($previousMask);
            }
            $dirStat = @lstat($candidate);
            if (
               is_array($dirStat)
               && ((int) $dirStat['mode'] & 0170000) === 0040000
               && (int) $dirStat['uid'] === $euid
               && ((int) $dirStat['mode'] & 0077) === 0
            ) {
               $privateDir = $candidate;
               break;
            }
         }
      }

      /**
       * Inspect `/proc/net/unix` and `/proc/<pid>/fd` to determine whether an
       * abstract Unix socket `@bootgly-tcp-bind-<euid>-<port>` is held by a
       * same-UID process or squatted by a foreign UID.
       *
       * @return array{inode:null|string,owned:bool,blind:bool}
       */
      $InspectAbstract = static function (int $port, int $uid): array {
         $table = @file_get_contents('/proc/net/unix');
         if (is_string($table) === false) {
            return ['inode' => null, 'owned' => false, 'blind' => true];
         }
         $needle = "@bootgly-tcp-bind-{$uid}-{$port}";
         $inode = null;
         foreach (explode("\n", $table) as $line) {
            $trimmed = trim($line);
            if (str_ends_with($trimmed, $needle) === false) {
               continue;
            }
            if (preg_match('/\s(\d+)\s+' . preg_quote($needle, '/') . '$/D', $trimmed, $m) === 1) {
               $inode = $m[1];
               break;
            }
         }
         if ($inode === null) {
            return ['inode' => null, 'owned' => false, 'blind' => false];
         }

         $procs = @scandir('/proc');
         if ($procs === false) {
            return ['inode' => $inode, 'owned' => false, 'blind' => true];
         }
         $target = "socket:[{$inode}]";
         $blind = false;
         foreach ($procs as $entry) {
            if (ctype_digit($entry) === false) {
               continue;
            }
            $procPath = "/proc/{$entry}";
            $pst = @lstat($procPath);
            if (is_array($pst) === false || (int) $pst['uid'] !== $uid) {
               continue;
            }
            $fds = @scandir("{$procPath}/fd");
            if ($fds === false) {
               if (is_dir($procPath)) {
                  $blind = true;
               }
               continue;
            }
            foreach ($fds as $fd) {
               if (ctype_digit($fd) === false) {
                  continue;
               }
               if (@readlink("{$procPath}/fd/{$fd}") === $target) {
                  return ['inode' => $inode, 'owned' => true, 'blind' => false];
               }
            }
         }

         return ['inode' => $inode, 'owned' => false, 'blind' => $blind];
      };

      $useAbstract = PHP_OS_FAMILY === 'Linux' && function_exists('socket_create');
      $deadline = hrtime(true) + 5_000_000_000;

      foreach ($ports as $port) {
         if ($port < 1 || isSet($this->portLocks[$port])) {
            continue;
         }

         $acquired = false;
         $portStart = hrtime(true);
         $portDeadline = $deadline;
         $squatInode = null;
         $squatAt = 0;

         while (true) {
            if ($privateDir !== null) {
               $path = "{$privateDir}/tcp-bind-{$port}.lock";
               $previousMask = umask(0177);
               try {
                  $Handle = is_link($path) ? false : @fopen($path, 'c+b');
               }
               finally {
                  umask($previousMask);
               }
               if (is_resource($Handle)) {
                  $st = @lstat($path);
                  $fst = @fstat($Handle);
                  if (
                     is_array($st)
                     && is_array($fst)
                     && ((int) $st['mode'] & 0170000) === 0100000
                     && (int) $st['uid'] === $euid
                     && $st['dev'] === $fst['dev']
                     && $st['ino'] === $fst['ino']
                  ) {
                     if (@flock($Handle, LOCK_EX | LOCK_NB)) {
                        $this->portLocks[$port] = $Handle;
                        $acquired = true;
                        break;
                     }
                     fclose($Handle);
                  }
                  else {
                     fclose($Handle);
                     $privateDir = null;
                     continue;
                  }
               }
               else {
                  $privateDir = null;
                  continue;
               }
            }
            else if ($useAbstract) {
               $Lock = @socket_create(AF_UNIX, SOCK_STREAM, 0);
               if ($Lock instanceof Socket) {
                  if (@socket_bind($Lock, "\0bootgly-tcp-bind-{$euid}-{$port}")) {
                     $this->portLocks[$port] = $Lock;
                     $acquired = true;
                     break;
                  }
                  $errno = socket_last_error($Lock);
                  socket_close($Lock);
                  if ($errno !== SOCKET_EADDRINUSE) {
                     // ? Abstract namespace unavailable (e.g. restricted sandbox): fall back to Tier 3
                     $useAbstract = false;
                     continue;
                  }

                  // ? Check whether a foreign UID is squatting the abstract name
                  $probe = $InspectAbstract($port, $euid);
                  if ($probe['inode'] !== null && $probe['owned'] === false && $probe['blind'] === false) {
                     $now = hrtime(true);
                     if ($squatInode === $probe['inode'] && ($now - $squatAt) >= 20_000_000) {
                        break;
                     }
                     if ($squatInode !== $probe['inode']) {
                        $squatInode = $probe['inode'];
                        $squatAt = $now;
                     }
                  }
                  else {
                     $squatInode = null;
                     $squatAt = 0;
                     if ($probe['inode'] !== null && $probe['owned'] === false && $probe['blind']) {
                        $portDeadline = min($portDeadline, $portStart + 1_000_000_000);
                     }
                  }
               }
               else {
                  $useAbstract = false;
                  continue;
               }
            }
            else {
               $shelf = static::shelve()[0] ?? rtrim(sys_get_temp_dir(), '/');
               $path = "{$shelf}/bootgly-tcp-bind-{$euid}-{$port}.lock";
               if (is_link($path)) {
                  break;
               }
               $previousMask = umask(0177);
               try {
                  $Handle = @fopen($path, 'c+b');
               }
               finally {
                  umask($previousMask);
               }
               if (is_resource($Handle)) {
                  $st = @lstat($path);
                  $fst = @fstat($Handle);
                  if (
                     is_array($st)
                     && is_array($fst)
                     && ((int) $st['mode'] & 0170000) === 0100000
                     && (int) $st['uid'] === $euid
                     && $st['dev'] === $fst['dev']
                     && $st['ino'] === $fst['ino']
                  ) {
                     if (@flock($Handle, LOCK_EX | LOCK_NB)) {
                        $this->portLocks[$port] = $Handle;
                        $acquired = true;
                        break;
                     }
                     fclose($Handle);
                  }
                  else {
                     fclose($Handle);
                     break;
                  }
               }
               else {
                  break;
               }
            }

            if (hrtime(true) >= $portDeadline) {
               break;
            }
            usleep(5_000);
         }

         if ($acquired === false) {
            $this->unlock();

            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Release every cross-installation per-port reservation lock held by this
    * process. Pass `$release: false` in forked children (e.g. `detach()`,
    * `reclaim()`, `attend()`, `issue()`) so `flock()` handles are closed
    * without `LOCK_UN`, keeping the master's Open File Description lock intact
    * while releasing any inherited Tier 2 abstract UNIX bind-lock socket
    * before `listen()` binds.
    */
   protected function unlock (bool $release = true): void
   {
      foreach ($this->portLocks as $Lock) {
         if ($Lock instanceof Socket) {
            @socket_close($Lock);
         }
         else if (is_resource($Lock)) {
            if ($release) {
               @flock($Lock, LOCK_UN);
            }
            @fclose($Lock);
         }
      }
      $this->portLocks = [];
   }

   /**
    * Validate every TLS endpoint before opening ports on startup or approving a
    * reload preflight (TCP-123 / Item 42): checks file existence, readability
    * (under the configured worker identity when starting as root), PEM
    * validity, certificate/key match, `SNI_server_certs` entries, `cafile` /
    * `capath` when `verify_peer` is omitted or enabled, and a loopback OpenSSL
    * handshake probe. Managed (Auto-TLS) listeners validate `cafile`/`capath`
    * always and probe the full TLS options (`ciphers`, `cafile`, `capath`,
    * etc.) read-only without mutating the Auto-TLS store — using an active
    * stored certificate when present, or a throwaway self-signed RSA keypair
    * in a temporary directory outside the Auto-TLS store when unseeded.
    *
    * @return null|string Null when all TLS endpoints are valid; exact error message otherwise.
    */
   private function vet (): null|string
   {
      $targets = [];
      $managedTargets = [];
      foreach ($this->resolve() as $index => $spec) {
         if (empty($spec['secure'])) {
            continue;
         }
         $managed = array_key_exists($index, $this->managed);
         $managedBits = $managed ? $this->managed[$index] : 0;
         $entry = ['spec' => $spec, 'managed' => $managed, 'bits' => $managedBits];
         $targets[$index] = $entry;
         if ($managed) {
            $managedTargets[$index] = $entry;
         }
      }
      if ($targets === []) {
         return null;
      }

      $Normalize = static function (mixed $value): null|string {
         if ($value instanceof Stringable) {
            return (string) $value;
         }

         return is_string($value) ? $value : null;
      };

      $Check = function (
         #[SensitiveParameter] array $endpoints,
         bool $skipManagedCert = false
      ) use ($Normalize): null|string {
         foreach ($endpoints as $entry) {
            $spec = $entry['spec'];
            $isManaged = $entry['managed'];
            /** @var array<string,mixed> $secure */
            $secure = $spec['secure'];
            $address = self::format($spec['host'], $spec['port']);
            $defaultPass = $secure['passphrase'] ?? null;
            $probeSecure = $secure;
            $primaryCertPEM = '';
            $firstSniHost = '';
            $firstSniCertPEM = '';

            /** @var array<int,array{0:mixed,1:mixed,2:mixed,3:bool,4:string}> $pairs */
            $pairs = [];
            if ($isManaged) {
               if ($skipManagedCert === false && array_key_exists('local_cert', $secure)) {
                  $pairs[] = [$secure['local_cert'], $secure['local_pk'] ?? null, $defaultPass, false, ''];
               }
            }
            else if (array_key_exists('local_cert', $secure)) {
               $pairs[] = [$secure['local_cert'], $secure['local_pk'] ?? null, $defaultPass, false, ''];
            }
            else if (empty($secure['SNI_server_certs'])) {
               return "TLS listener {$address} has no `local_cert` configured.";
            }

            if ($isManaged === false && array_key_exists('SNI_server_certs', $secure) && $secure['SNI_server_certs'] !== null) {
               if (is_array($secure['SNI_server_certs']) === false) {
                  return "TLS SNI_server_certs for {$address} must be an array.";
               }
               $normalizedSni = [];
               foreach ($secure['SNI_server_certs'] as $sniHost => $sniEntry) {
                  $sniHostName = (string) $sniHost;
                  if ($sniEntry instanceof Stringable) {
                     $sniEntry = (string) $sniEntry;
                  }
                  if (is_string($sniEntry)) {
                     $pairs[] = [$sniEntry, null, null, true, $sniHostName];
                     $normalizedSni[$sniHost] = $sniEntry;
                  }
                  else if (is_array($sniEntry)) {
                     if (array_key_exists('local_pk', $sniEntry) === false || $sniEntry['local_pk'] === null) {
                        return "TLS SNI entry '{$sniHost}' for {$address} must specify 'local_pk' when using array syntax.";
                     }
                     $sniCert = $Normalize($sniEntry['local_cert'] ?? null);
                     $sniKey = $Normalize($sniEntry['local_pk']);
                     $pairs[] = [$sniCert, $sniKey, null, true, $sniHostName];
                     $normalizedSni[$sniHost] = [
                        ...$sniEntry,
                        'local_cert' => $sniCert ?? '',
                        'local_pk' => $sniKey ?? ''
                     ];
                  }
                  else {
                     return "TLS SNI entry '{$sniHost}' for {$address} must be a certificate path or array.";
                  }
               }
               $probeSecure['SNI_server_certs'] = $normalizedSni;
            }

            foreach ($pairs as $pairIndex => [$rawCertPath, $rawKeyPath, $passphrase, $isSni, $sniHostName]) {
               $certPath = $Normalize($rawCertPath);
               if ($certPath === null || $certPath === '') {
                  return "TLS certificate path for {$address} must be a non-empty string.";
               }
               if (str_contains($certPath, '://')) {
                  return "TLS certificate path '{$certPath}' for {$address} must be a local filesystem path, not a URI.";
               }
               clearstatcache(true, $certPath);
               if (is_file($certPath) === false) {
                  return "TLS certificate file '{$certPath}' for {$address} does not exist.";
               }
               $certPEM = @file_get_contents($certPath, false, null, 0, 1048577);
               if (is_string($certPEM) === false) {
                  return "TLS certificate file '{$certPath}' for {$address} is not readable.";
               }
               if (strlen($certPEM) > 1048576) {
                  return "TLS certificate file '{$certPath}' for {$address} exceeds the 1 MiB limit.";
               }

               $keyLabel = $certPath;
               if ($rawKeyPath !== null) {
                  $keyPath = $Normalize($rawKeyPath);
                  if ($keyPath === null || $keyPath === '') {
                     return "TLS private key path for {$address} must be a non-empty string.";
                  }
                  if (str_contains($keyPath, '://')) {
                     return "TLS private key path '{$keyPath}' for {$address} must be a local filesystem path, not a URI.";
                  }
                  clearstatcache(true, $keyPath);
                  if (is_file($keyPath) === false) {
                     return "TLS private key file '{$keyPath}' for {$address} does not exist.";
                  }
                  $keyPEM = @file_get_contents($keyPath, false, null, 0, 65537);
                  if (is_string($keyPEM) === false) {
                     return "TLS private key file '{$keyPath}' for {$address} is not readable.";
                  }
                  if (strlen($keyPEM) > 65536) {
                     return "TLS private key file '{$keyPath}' for {$address} exceeds the 64 KiB limit.";
                  }
                  $keyLabel = $keyPath;
                  if ($isSni === false && $pairIndex === 0) {
                     $probeSecure['local_pk'] = $keyPath;
                  }
               }
               else {
                  $keyPEM = $certPEM;
               }

               if ($isSni === false && $pairIndex === 0) {
                  $probeSecure['local_cert'] = $certPath;
                  $primaryCertPEM = $certPEM;
               }
               else if ($isSni && $firstSniCertPEM === '' && $sniHostName !== '') {
                  $firstSniHost = $sniHostName;
                  $firstSniCertPEM = $certPEM;
               }

               $X509 = @openssl_x509_read($certPEM);
               if ($X509 === false) {
                  return "TLS certificate file '{$certPath}' for {$address} is not a valid PEM certificate.";
               }
               if ($isSni) {
                  // ! PHP ignores `passphrase` for SNI_server_certs entries and
                  //   OpenSSL prompts interactively on TTY for encrypted SNI keys.
                  if (
                     str_contains($keyPEM, 'BEGIN ENCRYPTED PRIVATE KEY')
                     || str_contains($keyPEM, 'Proc-Type: 4,ENCRYPTED')
                  ) {
                     return "TLS SNI private key file '{$keyLabel}' for {$address} must not be encrypted.";
                  }
                  $keyArg = $keyPEM;
               }
               else {
                  $passString = is_string($passphrase) || is_int($passphrase) || is_float($passphrase) || $passphrase instanceof Stringable
                     ? (string) $passphrase
                     : '';
                  if ($passString !== '') {
                     $probeSecure['passphrase'] = $passString;
                     $keyArg = [$keyPEM, $passString];
                  }
                  else {
                     $keyArg = $keyPEM;
                  }
               }
               if (@openssl_pkey_get_private($keyArg) === false) {
                  return $isSni
                     ? "TLS SNI private key file '{$keyLabel}' for {$address} is not a valid unencrypted private key."
                     : "TLS private key file '{$keyLabel}' for {$address} is not a valid private key (or passphrase is incorrect).";
               }
               if (@openssl_x509_check_private_key($X509, $keyArg) === false) {
                  return "TLS certificate '{$certPath}' does not match private key '{$keyLabel}' for {$address}.";
               }
            }

            // ? PHP's OpenSSL wrapper loads `cafile`/`capath` whenever
            //   `verify_peer` is omitted or truthy (skip when `false`, `0`, etc.).
            if (array_key_exists('verify_peer', $secure) === false || ! empty($secure['verify_peer'])) {
               if (array_key_exists('cafile', $secure) && $secure['cafile'] !== null) {
                  $cafile = $Normalize($secure['cafile']);
                  if ($cafile === null || $cafile === '') {
                     return "TLS CA file path for {$address} must be a non-empty string.";
                  }
                  if (str_contains($cafile, '://')) {
                     return "TLS CA file path '{$cafile}' for {$address} must be a local filesystem path, not a URI.";
                  }
                  clearstatcache(true, $cafile);
                  if (is_file($cafile) === false) {
                     return "TLS CA file '{$cafile}' for {$address} does not exist.";
                  }
                  $caPEM = @file_get_contents($cafile, false, null, 0, 1048577);
                  if (is_string($caPEM) === false) {
                     return "TLS CA file '{$cafile}' for {$address} is not readable.";
                  }
                  if (@openssl_x509_read($caPEM) === false) {
                     return "TLS CA file '{$cafile}' for {$address} is not a valid PEM certificate.";
                  }
                  $probeSecure['cafile'] = $cafile;
               }
               if (array_key_exists('capath', $secure) && $secure['capath'] !== null) {
                  $capath = $Normalize($secure['capath']);
                  if ($capath === null || $capath === '') {
                     return "TLS CA directory path for {$address} must be a non-empty string.";
                  }
                  if (str_contains($capath, '://')) {
                     return "TLS CA directory path '{$capath}' for {$address} must be a local filesystem path, not a URI.";
                  }
                  clearstatcache(true, $capath);
                  if (is_dir($capath) === false) {
                     return "TLS CA directory '{$capath}' for {$address} does not exist.";
                  }
                  if (is_readable($capath) === false) {
                     return "TLS CA directory '{$capath}' for {$address} is not readable.";
                  }
                  $probeSecure['capath'] = $capath;
               }
            }

            if ($primaryCertPEM !== '') {
               if ($this->probe($probeSecure, $primaryCertPEM) === false) {
                  $detail = $this->probeError !== '' ? " ({$this->probeError})" : '';
                  return "TLS listener {$address} failed OpenSSL handshake probe{$detail} (check certificate, ciphers, SNI_server_certs, or client verification options).";
               }
            }
            else if ($firstSniCertPEM !== '' && $firstSniHost !== '') {
               $probeHost = str_starts_with($firstSniHost, '*.')
                  ? 'probe.' . substr($firstSniHost, 2)
                  : $firstSniHost;
               if ($this->probe($probeSecure, $firstSniCertPEM, $probeHost) === false) {
                  $detail = $this->probeError !== '' ? " ({$this->probeError})" : '';
                  return "TLS listener {$address} failed OpenSSL handshake probe{$detail} (check certificate, ciphers, SNI_server_certs, or client verification options).";
               }
            }
            else if ($isManaged && $skipManagedCert === false) {
               // ? Unseeded Auto-TLS listener (first enable or new domain set):
               //   generate a throwaway self-signed RSA keypair outside the
               //   Auto-TLS store so OpenSSL `options` (e.g. `ciphers`) are
               //   probed during preflight without mutating the Auto-TLS store.
               //   Start fast at 2048 bits; if the probe fails and the
               //   configured Auto-TLS key size is >= 3072 bits (e.g. 4096 bits
               //   with `@SECLEVEL=3`), retry once at 3072 bits (OpenSSL's
               //   `@SECLEVEL=3` minimum) without paying 4096-bit keygen cost.
               $configuredBits = $entry['bits'];
               $probeSizes = $configuredBits >= 3072 ? [2048, 3072] : [2048];
               $probed = false;
               $probeFailure = null;
               foreach ($probeSizes as $probeBits) {
                  $vetDir = null;
                  $vetCnf = null;
                  $vetFile = null;
                  try {
                     $owner = posix_getpid();
                     $vetTicks = Preflight::tick($owner);
                     $vetPrefix = $vetTicks !== null
                        ? "bootgly-vet-{$owner}-{$vetTicks}"
                        : "bootgly-vet-{$owner}";
                     foreach (static::shelve() as $shelf) {
                        $candidate = "{$shelf}/{$vetPrefix}-" . bin2hex(random_bytes(8));
                        $previousMask = umask(0077);
                        $created = @mkdir($candidate, 0700);
                        umask($previousMask);
                        if ($created) {
                           $vetDir = $candidate;
                           break;
                        }
                     }
                     if ($vetDir === null) {
                        return "TLS listener {$address} could not create a temporary directory to probe Auto-TLS options.";
                     }

                     $vetCnf = "{$vetDir}/openssl.cnf";
                     $cnfBody = "[req]\ndistinguished_name = dn\n[dn]\n";
                     $previousMask = umask(0177);
                     try {
                        $CnfHandle = @fopen($vetCnf, 'x+b');
                     }
                     finally {
                        umask($previousMask);
                     }
                     if (is_resource($CnfHandle) === false) {
                        return "TLS listener {$address} could not write temporary OpenSSL config to probe Auto-TLS options.";
                     }
                     $cnfWritten = @fwrite($CnfHandle, $cnfBody);
                     $cnfFlushed = @fflush($CnfHandle);
                     fclose($CnfHandle);
                     if ($cnfWritten !== strlen($cnfBody) || $cnfFlushed === false) {
                        return "TLS listener {$address} could not write temporary OpenSSL config to probe Auto-TLS options.";
                     }

                     $args = [
                        'digest_alg' => 'sha256',
                        'config' => $vetCnf
                     ];
                     $Key = @openssl_pkey_new([
                        'private_key_bits' => $probeBits,
                        'private_key_type' => OPENSSL_KEYTYPE_RSA
                     ]);
                     $Request = $Key !== false
                        ? @openssl_csr_new(['commonName' => 'localhost'], $Key, $args)
                        : false;
                     $X509 = $Request instanceof OpenSSLCertificateSigningRequest
                        ? @openssl_csr_sign($Request, null, $Key, 1, $args)
                        : false;
                     $vetCert = '';
                     $vetKey = '';
                     if (
                        $Key === false
                        || $X509 === false
                        || @openssl_x509_export($X509, $vetCert) === false
                        || @openssl_pkey_export($Key, $vetKey) === false
                     ) {
                        return "TLS listener {$address} could not generate a temporary certificate to probe Auto-TLS options.";
                     }

                     $vetFile = "{$vetDir}/probe.pem";
                     $combined = "{$vetCert}{$vetKey}";
                     $previousMask = umask(0177);
                     try {
                        $PemHandle = @fopen($vetFile, 'x+b');
                     }
                     finally {
                        umask($previousMask);
                     }
                     if (is_resource($PemHandle) === false) {
                        return "TLS listener {$address} could not write a temporary certificate to probe Auto-TLS options.";
                     }
                     $pemWritten = @fwrite($PemHandle, $combined);
                     $pemFlushed = @fflush($PemHandle);
                     fclose($PemHandle);
                     if ($pemWritten !== strlen($combined) || $pemFlushed === false) {
                        return "TLS listener {$address} could not write a temporary certificate to probe Auto-TLS options.";
                     }
                     @chmod($vetFile, 0600);

                     $probeSecure['local_cert'] = $vetFile;
                     $probeSecure['local_pk'] = $vetFile;
                     if ($this->probe($probeSecure, $vetCert)) {
                        $probed = true;
                        break;
                     }
                     $detail = $this->probeError !== '' ? " ({$this->probeError})" : '';
                     $probeFailure = "TLS listener {$address} failed OpenSSL handshake probe{$detail} (check certificate, ciphers, SNI_server_certs, or client verification options).";
                  }
                  finally {
                     if ($vetFile !== null) {
                        @unlink($vetFile);
                     }
                     if ($vetCnf !== null) {
                        @unlink($vetCnf);
                     }
                     if ($vetDir !== null) {
                        @rmdir($vetDir);
                     }
                  }
               }
               if ($probed === false) {
                  return $probeFailure
                     ?? "TLS listener {$address} failed OpenSSL handshake probe (check certificate, ciphers, SNI_server_certs, or client verification options).";
               }
            }
         }

         return null;
      };

      // ? When launching as root with a runtime `user`, workers will open the
      //   TLS files AFTER demotion — verify readability under that exact UID/GID
      //   in a short-lived forked child so root's DAC_OVERRIDE never hides an
      //   unreadable `0600 root:root` key/CA file. Managed Auto-TLS bootstrap
      //   certs forged by root are handed over during demote(), so the demoted
      //   child validates their user-supplied `cafile`/`capath` while the parent
      //   completes their OpenSSL options probe below.
      if ($this->demoted === false && posix_getuid() === 0 && $this->user !== null) {
         $userInfo = posix_getpwnam($this->user);
         if ($userInfo === false) {
            return "User \"{$this->user}\" not found. Cannot verify TLS files as runtime identity.";
         }
         $UID = $userInfo['uid'];
         $GID = $userInfo['gid'];
         if ($this->group !== null) {
            $groupInfo = posix_getgrnam($this->group);
            if ($groupInfo === false) {
               return "Group \"{$this->group}\" not found. Cannot verify TLS files as runtime identity.";
            }
            $GID = $groupInfo['gid'];
         }

         $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            return "Could not create channel to verify TLS files as runtime user '{$this->user}'.";
         }
         $PID = @pcntl_fork();
         if ($PID < 0) {
            fclose($Pair[0]);
            fclose($Pair[1]);

            return "Could not fork process to verify TLS files as runtime user '{$this->user}'.";
         }
         if ($PID === 0) {
            fclose($Pair[0]);
            $result = 'OK';
            if (
               @posix_setgid($GID) === false
               || @posix_initgroups($this->user, $GID) === false
               || @posix_setuid($UID) === false
            ) {
               $result = "ERR:Could not drop privileges to verify TLS files as runtime user '{$this->user}'.";
            }
            else {
               $error = $Check($targets, true);
               if ($error !== null) {
                  $result = "ERR:{$error} (as runtime user '{$this->user}')";
               }
            }
            @fwrite($Pair[1], $result);
            @fflush($Pair[1]);
            fclose($Pair[1]);
            // ! Skip PHP shutdown functions and destructors in this probe child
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

            return "TLS credential verification failed as runtime user '{$this->user}'.";
         }

         return $managedTargets !== [] ? $Check($managedTargets, false) : null;
      }

      // :
      return $Check($targets);
   }

   /**
    * Complete a reload preflight probe (TCP-120 / Items 41-43, 48, 50) when
    * this process was spawned by a live master with `BOOTGLY_RELOAD_PREFLIGHT`.
    * Runs `loading()`, TLS validation (`vet()`, including Auto-TLS options),
    * and read-only state/storage writability validation (`Preflight::verify()`),
    * then terminates via `SIGKILL` so no application shutdown handler runs.
    */
   private function endorse (): void
   {
      Preflight::endorse(function (): null|string {
         $this->Process->stopping = true;

         $served = getenv(self::PREFLIGHT_STATE);
         putenv(self::PREFLIGHT_STATE);

         $this->loading();

         $tlsError = $this->vet();
         if ($tlsError !== null) {
            return $tlsError;
         }

         $State = clone $this->Process->State;
         $State->qualify((string) ($this->port ?? 0));

         // ? Another state folder cannot adopt the lock the running server hands
         //   over: refuse here, with the server up, instead of ending the fresh
         //   image. A folder that is gone (an old release removed) is the same.
         if (is_string($served) && $served !== '') {
            $folder = dirname($State->pidLockFile);
            clearstatcache(true);
            $servedStat = @stat($served);
            $folderStat = @stat($folder);
            if (
               is_array($servedStat) === false
               || is_array($folderStat) === false
               || $servedStat['dev'] !== $folderStat['dev']
               || $servedStat['ino'] !== $folderStat['ino']
            ) {
               return "the new version keeps its state in '{$folder}', and the running server in '{$served}'. Stop and start once with BOOTGLY_STORAGE_DIR set to a folder outside the releases: a reload keeps the environment of the running server.";
            }
         }

         return Preflight::verify($State, commandChannel: true);
      });
   }

   /**
    * Node-level pre-drain staging hook for `reload()`, invoked after the fresh
    * image passes preflight and signals are masked, immediately before `relay()`.
    * Returning `false` aborts the reload cleanly without draining workers.
    */
   protected function stage (): bool
   {
      return true;
   }

   /**
    * Preflight-probe the fresh PHP image on disk in an isolated child process
    * up to `start()` entry before tearing down any worker or auxiliary process.
    *
    * @param bool $rechecking True when re-checking after worker drain (signals masked, no worker respawn pulse).
    * @param array<int,int> $stops Stop signals to peek via `pcntl_sigtimedwait()` when `$rechecking` is true.
    *
    * @return null|array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> Loaded-file snapshot on success, or `null` on failure/abort.
    */
   private function prove (bool $rechecking = false, array $stops = []): null|array
   {
      $binary = self::$binary !== '' ? self::$binary : PHP_BINARY;
      $hasWait = $rechecking && $stops !== [] && function_exists('pcntl_sigtimedwait');
      $this->proving = true;

      try {
         return Preflight::prove(
            binary: $binary,
            options: self::$options,
            argv: self::$argv,
            directory: self::$directory,
            timeout: self::$preflightTimeout,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: static::shelve(),
            stripEnv: [
               self::RELOAD_HANDOFF_PATH,
               self::RELOAD_HANDOFF_TOKEN,
               self::RELOAD_HANDOFF_PID,
               'BOOTGLY_AGENT_STDOUT_REDIRECTED'
            ],
            Cleanup: function (): void {
               $this->unlock();
               foreach ($this->Listeners as $Listener) {
                  is_resource($Listener) && fclose($Listener);
               }
               $this->Listeners = [];
               if (is_resource($this->Socket)) {
                  fclose($this->Socket);
               }
               foreach ($this->Beacons as $End) {
                  is_resource($End) && fclose($End);
               }
               $this->Beacons = [];
               foreach ($this->export() as $Resource) {
                  is_resource($Resource) && fclose($Resource);
               }
               // ! `drop()` closes the child's duplicated tap FDs WITHOUT unlinking
               //   the live master's socket path on disk.
               $this->LogTap?->drop();
               $this->LogTap = null;
               if ($this->LogPipe !== null) {
                  $this->LogPipe->close();
                  $this->LogPipe = null;
               }
               if (is_resource($this->daemonReady)) {
                  fclose($this->daemonReady);
                  $this->daemonReady = null;
               }
               $this->Process->State->detach();
               $this->forget();
               // ! Only the preflight child carries it, never this server
               $served = dirname($this->Process->State->pidLockFile);
               putenv(self::PREFLIGHT_STATE . "={$served}");
            },
            Stopping: function () use ($hasWait, $stops): bool {
               if ($this->stopPending > 0 || $this->Process->stopping) {
                  return true;
               }
               if ($hasWait) {
                  $Info = [];
                  $caught = @pcntl_sigtimedwait($stops, $Info, 0, 1);
                  if (is_int($caught) && $caught > 0) {
                     $this->stopPending = $caught === SIGTERM ? 1 : 2;
                     return true;
                  }
               }
               return false;
            },
            Pulse: $rechecking ? null : function (): void {
               $this->heed();
               $this->revive();
               if ($this->LogTap !== null && $this->Mode !== Modes::Monitor) {
                  $this->LogTap->pump();
               }
            },
            Log: function (string $message): void {
               $this->Logger->log(error: $message);
            }
         );
      }
      finally {
         $this->proving = false;
      }
   }

   /**
    * Resolve the normalized kernel-bound endpoint `(host, port)` of a socket.
    *
    * @return null|array{host:string,port:int}
    */
   private static function locate (mixed $Socket): null|array
   {
      if (is_resource($Socket) === false) {
         return null;
      }
      $name = @stream_socket_get_name($Socket, false);
      if (is_string($name) === false) {
         return null;
      }
      $separator = strrpos($name, ':');
      if ($separator === false) {
         return null;
      }
      $portText = substr($name, $separator + 1);
      if (preg_match('/^\d+$/D', $portText) !== 1) {
         return null;
      }
      $host = Configs::normalize(substr($name, 0, $separator));
      if (@inet_pton($host) === false) {
         return null;
      }

      return [
         'host' => $host,
         'port' => (int) $portText
      ];
   }

   /** @return resource|false */
   private function open (bool $assign = true, int $listener = 0, null|int $port = null)
   {
      $endpoints = $this->resolve();
      if (isSet($endpoints[$listener]) === false) {
         return false;
      }
      $spec = $endpoints[$listener];
      $bindPort = $port ?? $spec['port'];
      $context = $this->build($spec['secure']);
      if ($listener === 0) {
         self::$context = $context;
      }

      $address = self::format($spec['host'], $bindPort);
      $errorCode = 0;
      $errorMessage = '';
      try {
         $Listener = @stream_socket_server(
            "tcp://{$address}",
            $errorCode,
            $errorMessage,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create($context)
         );
      }
      catch (Throwable) {
         $Listener = false;
      }
      if ($Listener === false) {
         $this->Logger->log(error: "@\\;Could not create socket on {$address}: {$errorMessage}");

         return false;
      }
      if ($this->prepare($Listener, $listener) === false) {
         fclose($Listener);
         $this->Logger->log(error: "@\\;Failed to prepare stream socket on {$address}!@\\;");

         return false;
      }
      if ($this->admit($Listener) === false) {
         fclose($Listener);
         $this->Logger->log(
            error: "@\\;Listener on {$address} rejected by the event backend during startup.@\\;"
         );

         return false;
      }
      if ($assign) {
         $this->Sockets[$listener] = $Listener;
         if ($listener === 0) {
            $this->Socket = $Listener;
         }
         $this->listening[(int) $Listener] = [
            'index' => $listener,
            'secure' => ! empty($spec['secure'])
         ];
      }

      return $Listener;
   }

   /** @param resource $Listener */
   private function prepare ($Listener, int $listener = 0): bool
   {
      $endpoints = $this->resolve();
      $secure = $endpoints[$listener]['secure'] ?? ($listener === 0 ? $this->secure : null);
      $context = $this->build($secure);
      if ($listener === 0) {
         self::$context = $context;
      }
      if (stream_context_set_options($Listener, $context) === false) { // @phpstan-ignore identical.alwaysFalse
         return false;
      }
      // ! Workers may share a listener (a reload that raised them): the one
      //   that loses the race for a connection must not sleep in accept() —
      //   it would leave the queues only it reads unread. An accepted socket
      //   does not inherit the flag.
      if (stream_set_blocking($Listener, false) === false) {
         return false;
      }
      if ( ! empty($secure) ) {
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
      // ? A stop always takes precedence over a queued reload or refork
      if ($this->halt() || $this->Process->stopping) {
         return;
      }

      // ? A reload replaces every worker, and this image with them: it is back
      //   here only when it was aborted, or gave way to a stop
      if ($this->reloadPending && $this->proving === false) {
         $this->reloadPending = false;
         $this->reload();
      }

      // ? A stop owns the workers: nothing is reforked behind it
      if ($this->halt() || $this->Process->stopping) {
         return;
      }

      $now = (int) hrtime(true);
      $reforked = false;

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

            break;
         }

         // # Child process (new worker)
         if ($newPID === 0) {
            $this->proving = false;
            Preflight::detach();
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
         $reforked = true;

         $this->Logger->log(notice: "Worker #{$deadIndex} recovered (new PID: {$newPID})@.;");
      }

      // @ One save for the whole pass: a save waits for the disk, and one per
      //   slot would keep every next slot empty behind it
      if ($reforked) {
         $this->publish();
      }
   }
   /**
    * Publish the process state from a supervision turn (`revive()`,
    * `heed()`, `pause()`, `resume()`, and node overrides such as Auto-TLS
    * `ready()` / `supervise()`). A save that fails — the master out of
    * descriptors, a full disk, a refused state directory — never ends the
    * master and every serving worker: it is reported once and retried on
    * each turn (`heed()`) until it lands. Meanwhile the persisted state
    * lags behind; its readers prove each PID against the master before
    * they signal it (`States::locate()`), so a stale worker PID is never
    * signalled.
    */
   protected function publish (): void
   {
      try {
         $this->Process->State->save($this->describe());
      }
      catch (Exception $Exception) {
         // ? Reported once per outage, not on every turn
         if ($this->stale === false) {
            $this->Logger->log(
               error: "The process state could not be saved ({$Exception->getMessage()}); retrying every turn...@.;"
            );
         }
         $this->stale = true;

         return;
      }

      // ? Saved again after a turn that could not
      $this->published = true;
      if ($this->stale) {
         $this->stale = false;
         $this->Logger->log(notice: 'The process state is saved again.@.;');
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
         //   turn — and a save an earlier turn could not make (`publish()`).
         //   `check()` keeps a stop race from resurrecting a tombstone; before
         //   the first save ever landed (a start on a full disk), holding the
         //   instance lock lets `publish()` retry until space frees up.
         if (
            ($left && $this->Process->State->check())
            || (
               $this->stale
               && $this->Process->stopping === false
               && ($this->Process->State->check() || ($this->published === false && $this->Process->State->held))
            )
         ) {
            $this->publish();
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
    * Whether every worker from the barrier snapshot has sent `!` on its beacon
    * (proving it crossed `wire()` and entered its event loop) or recycled
    * cleanly after serving. Call `heed()` first so beacon bytes are current.
    *
    * @param array<int,int> $Workers Slot index => PID when the barrier began.
    */
   protected function attest (array $Workers): bool
   {
      foreach ($Workers as $index => $PID) {
         if (isSet($this->recycled[$PID])) {
            continue;
         }
         if (str_contains($this->words[$index] ?? '', '!') === false) {
            return false;
         }
      }

      // :
      return true;
   }
   /**
    * Send a one-byte startup notice to every serving worker over its beacon
    * pair (used by a node's startup barrier before workers enter their loop).
    */
   protected function notify (string $byte): void
   {
      foreach ($this->Beacons as $End) {
         if (is_resource($End)) {
            @fwrite($End, $byte);
         }
      }
   }
   /**
    * Non-blocking read of any startup notice sent by the master on this
    * worker's beacon (before the event loop starts). Preserves any `'G'`
    * go-byte for `await()` if one ever arrived early. Uses non-blocking
    * `@fread()` directly rather than `stream_select()` so high FDs
    * (`>= FD_SETSIZE`, common under `Io\Poll`) never fail silently.
    */
   protected function peek (): string
   {
      if (is_resource($this->Beacon) === false) {
         return '';
      }

      stream_set_blocking($this->Beacon, false);
      $bytes = @fread($this->Beacon, 16);
      if (is_string($bytes) === false || $bytes === '') {
         return '';
      }
      if (str_contains($bytes, 'G')) {
         self::$gated = false;
      }

      // :
      return $bytes;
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

      // @ A signal interrupts the wait (false): the loop dispatches it next
      $Writes = [];
      Selector::poll($Beacons, $Writes, 0, $microseconds);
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
         $this->unlock(release: false);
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
            $write = [];
            $selected = Selector::poll($read, $write, $seconds, $microseconds);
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
               $write = [];
               $selected = Selector::poll($read, $write, $seconds, $microseconds);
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
               try {
                  ($this->onServerAdvertised)($this);
               }
               catch (Throwable $Throwable) {
                  Throwables::notify($Throwable, ['origin' => 'server.advertised']);
                  $class = $Throwable::class;
                  $safe = Reporter::defuse($Throwable->getMessage());
                  $this->Logger->log(
                     error: "@\\;Unhandled exception in ServerAdvertised listener ({$class}): {$safe}@\\;"
                  );
               }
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
    * Advertise the bound endpoint(s), user friendly: the Local URL always and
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

      $endpoints = $this->resolve();
      $network = $this->network;

      // ? Single listener — keep the established compact layout
      if (count($endpoints) <= 1) {
         $scheme = rtrim($this->socket ?? 'tcp', ':/');
         $host = $this->host ?? '0.0.0.0';
         $port = $this->port ?? 0;

         if ($host !== '0.0.0.0' && $host !== '::' && $host !== '[::]') {
            $address = self::format($host, $port);
            $this->Logger->log(info: "  Listening on @#cyan:{$scheme}://{$address}@;@.;");

            return;
         }

         $this->Logger->log(info: "  Local:   @#cyan:{$scheme}://localhost:{$port}@;@.;");
         if ($network !== null) {
            $this->Logger->log(info: "  Network: @#cyan:{$scheme}://{$network}:{$port}@;@.;");
         }

         return;
      }

      // @@ Multiple listeners — list every bound endpoint with its scheme and optional note
      foreach ($endpoints as $index => $spec) {
         $scheme = rtrim($spec['scheme'], ':/');
         $host = $spec['host'];
         $port = $spec['port'];
         $note = $this->annotate($index);

         if ($host !== '0.0.0.0' && $host !== '::' && $host !== '[::]') {
            $address = self::format($host, $port);
            $this->Logger->log(info: "  Listening on @#cyan:{$scheme}://{$address}@;{$note}@.;");
            continue;
         }

         $this->Logger->log(info: "  Local:   @#cyan:{$scheme}://localhost:{$port}@;{$note}@.;");
         if ($network !== null) {
            $this->Logger->log(info: "  Network: @#cyan:{$scheme}://{$network}:{$port}@;{$note}@.;");
         }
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
         if ($this->halt()) {
            break;
         }

         // @ Master supervision tick (node overrides)
         $this->tick();

         // @ A signal that landed during tick() — a reload, a stop — is
         //   handled now, not one wait later
         pcntl_signal_dispatch();
         if ($this->halt()) {
            break;
         }
         if ($this->reloadPending || $this->Status === Status::Stopping) {
            continue;
         }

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
         if ($this->halt()) {
            break;
         }

         // @ Master supervision tick (node overrides)
         $this->tick();

         // @ A signal that landed during tick() — a reload, a stop — is
         //   handled now, not one wait later
         pcntl_signal_dispatch();
         if ($this->halt()) {
            break;
         }
         if ($this->reloadPending || $this->Status === Status::Stopping) {
            continue;
         }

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
         if ($this->halt()) {
            return false;
         }
         $PIDs = $this->Process->Children->PIDs;
         $this->tick();

         // @ A signal that landed during tick() — a SIGCHLD, a stop — is
         //   handled now, not one wait later
         pcntl_signal_dispatch();
         if ($this->halt()) {
            return false;
         }

         // ?: Monitor, or stopping
         if ($this->Mode !== Modes::Interactive || $this->Status === Status::Stopping) {
            return false;
         }
         // ?: A SIGUSR2 taken by the turn's last dispatch: its reload is next
         if ($this->reloadPending) {
            return 0;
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
         if ($this->halt()) {
            break;
         }

         // @ Master supervision tick (node overrides)
         $this->tick();
         pcntl_signal_dispatch();
         if ($this->halt()) {
            break;
         }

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
         if ($this->reloadPending) {
            continue;
         }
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
    * Replace the SSL context options of a live listening socket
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
   public function swap (
      #[SensitiveParameter] array $secure,
      null|array $hashes = null
   ): bool
   {
      return $this->install(0, $secure, $hashes);
   }

   /**
    * Apply a TLS credential update to one listener index while keeping
    * `swap()`'s public two-argument signature intact for subclasses that
    * override it (listener `0` delegates through `swap()`).
    *
    * @param array<string,mixed> $secure
    * @param null|array<string,mixed> $hashes
    */
   protected function rotate (
      int $listener,
      #[SensitiveParameter] array $secure,
      null|array $hashes = null
   ): bool
   {
      if ($listener === 0) {
         return $this->swap($secure, $hashes);
      }

      return $this->install($listener, $secure, $hashes);
   }

   /**
    * Atomically rotate TLS credentials across multiple listeners sharing one
    * certificate generation: seals the generation once, probes every distinct
    * staged SSL option set, applies the staged contexts to every target socket
    * with full rollback on any failure, and releases superseded artifacts only
    * after every target succeeds.
    *
    * Single-listener calls delegate through `rotate()` (and `swap()` for
    * listener `0`); multi-listener atomic rotations (`count($listeners) >= 2`)
    * run directly through `replace()` so subclasses intercepting multi-listener
    * swaps should override `replace()`.
    *
    * @param array<int,array<string,mixed>> $listeners Listener index => SSL stream-context options.
    * @param null|array<string,mixed> $hashes Expected SHA-256 digests.
    */
   protected function replace (
      #[SensitiveParameter] array $listeners,
      null|array $hashes = null
   ): bool
   {
      if ($listeners === []) {
         return false;
      }
      if (count($listeners) === 1) {
         $index = array_key_first($listeners);

         return $this->rotate($index, $listeners[$index], $hashes);
      }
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

      $firstIndex = array_key_first($listeners);
      $firstSecure = $listeners[$firstIndex];
      $sourceCert = $firstSecure['local_cert'] ?? null;
      $sourceKey = $firstSecure['local_pk'] ?? null;
      $sourcePassphrase = $firstSecure['passphrase'] ?? null;
      // ! TLS rotations always supply a string `local_cert` (sealed + probed
      //   before mutating any master state or bound listening socket). Rejecting
      //   cert-less/options-only payloads unconditionally prevents stripping
      //   credentials on unbound masters or marking plain sockets `secure => true`.
      if (
         is_string($sourceCert) === false
         || ($sourceKey !== null && is_string($sourceKey) === false)
      ) {
         return false;
      }

      foreach ($listeners as $index => $secure) {
         if ($index < 0 || ($this->listeners !== [] && isSet($this->listeners[$index]) === false)) {
            return false;
         }
         if (
            ($secure['local_cert'] ?? null) !== $sourceCert
            || ($secure['local_pk'] ?? null) !== $sourceKey
            || ($secure['passphrase'] ?? null) !== $sourcePassphrase
         ) {
            return false;
         }
      }

      // ? Bound worker vs unbound master: pre-verify every target socket is a
      //   live resource BEFORE sealing or probing (fail fast without disk/socket
      //   work).
      $bound = $this->Sockets !== [] || is_resource($this->Socket ?? null); // @phpstan-ignore nullCoalesce.property
      /** @var array<int,resource> $Targets */
      $Targets = [];
      if ($bound) {
         foreach (array_keys($listeners) as $index) {
            $Target = $this->Sockets[$index] ?? ($index === 0 ? ($this->Socket ?? null) : null); // @phpstan-ignore nullCoalesce.property
            if (is_resource($Target) === false) {
               return false;
            }
            $Targets[$index] = $Target;
         }
      }

      // ! Seal the shared generation ONCE so all target listeners converge on
      //   the exact same verified bytes (no cross-listener TOCTOU and O(1)
      //   sealed directory), then probe every distinct per-listener SSL option
      //   set before mutating any live listening socket.
      $sealed = $this->seal($firstSecure, $hashes);
      if ($sealed === null) {
         return false;
      }
      /** @var array<int,array<string,mixed>> $staged */
      $staged = [];
      $firstCanonical = $sealed['secure'];
      ksort($firstCanonical);
      $probed = [$firstCanonical];
      foreach ($listeners as $index => $secure) {
         $secure['local_cert'] = $sealed['secure']['local_cert'];
         $secure['local_pk'] = $sealed['secure']['local_pk'];
         $canonical = $secure;
         ksort($canonical);
         $alreadyProbed = false;
         foreach ($probed as $candidate) {
            if ($candidate === $canonical) {
               $alreadyProbed = true;
               break;
            }
         }
         if ($alreadyProbed === false) {
            if ($this->probe($secure, $sealed['leaf']) === false) {
               $this->release($sealed['credential']);

               return false;
            }
            $probed[] = $canonical;
         }
         $staged[$index] = $secure;
      }

      // @ Phase 1: apply staged SSL options to every bound target socket; roll
      //   back all already-mutated sockets cleanly on the first refusal.
      /** @var array<int,array{Socket:resource,previous:array<string,mixed>,applied:array<string,mixed>}> $appliedTargets */
      $appliedTargets = [];
      foreach ($Targets as $index => $Target) {
         $secure = $staged[$index];
         $previousOptions = stream_context_get_options($Target)['ssl'] ?? [];
         if (stream_context_set_options($Target, ['ssl' => $secure]) === false) { // @phpstan-ignore identical.alwaysFalse (defensive: the stub pins `true`, the engine may still refuse)
            $ok = false;
         }
         else {
            $applied = stream_context_get_options($Target)['ssl'] ?? null;
            $ok = is_array($applied)
               && ($applied['local_cert'] ?? null) === ($secure['local_cert'] ?? null)
               && ($applied['local_pk'] ?? null) === ($secure['local_pk'] ?? null);
         }

         if ($ok === false) {
            self::revert($Target, $previousOptions, $secure);
            foreach ($appliedTargets as $Applied) {
               self::revert($Applied['Socket'], $Applied['previous'], $Applied['applied']);
            }
            $this->release($sealed['credential']);

            return false;
         }

         $appliedTargets[$index] = [
            'Socket' => $Target,
            'previous' => $previousOptions,
            'applied' => $secure
         ];
      }

      // @ Phase 2: commit metadata and release superseded artifacts only once
      //   every target listener has landed on the new generation.
      /** @var array<string,array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}> $previousArtifacts */
      $previousArtifacts = [];
      foreach ($staged as $index => $secure) {
         if (isSet($this->listeners[$index])) {
            $this->listeners[$index]['secure'] = $secure;
         }
         if (isSet($appliedTargets[$index])) {
            $this->listening[(int) $appliedTargets[$index]['Socket']] = [
               'index' => $index,
               'secure' => true
            ];
         }
         if ($index === 0) {
            $this->secure = $secure;
            if (isset(self::$context) === false) {
               self::$context = [];
            }
            self::$context['ssl'] = $secure;
         }

         $previous = $this->credentials[$index] ?? ($index === 0 ? $this->credential : null);
         if ($previous !== null) {
            $previousArtifacts[$previous['directory']] = $previous;
         }
         $this->credentials[$index] = $sealed['credential'];
         if ($index === 0) {
            $this->credential = $sealed['credential'];
         }
      }

      // ? Release each distinct superseded directory only when no remaining
      //   listener still references it.
      $activeDirectories = [];
      foreach ($this->credentials as $artifact) {
         $activeDirectories[$artifact['directory']] = true;
      }
      if ($this->credential !== null) {
         $activeDirectories[$this->credential['directory']] = true;
      }
      foreach ($previousArtifacts as $directory => $previous) {
         if (isSet($activeDirectories[$directory]) === false) {
            $this->release($previous);
         }
      }

      // :
      return true;
   }

   /**
    * Apply a TLS credential update to a single listener index without mutable
    * cross-call target state.
    *
    * @param array<string,mixed> $secure
    * @param null|array<string,mixed> $hashes
    */
   private function install (
      int $index,
      #[SensitiveParameter] array $secure,
      null|array $hashes = null
   ): bool
   {
      if ($index < 0 || ($this->listeners !== [] && isSet($this->listeners[$index]) === false)) {
         return false;
      }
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

      $sourceCert = $secure['local_cert'] ?? null;
      $sourceKey = $secure['local_pk'] ?? null;
      if (
         is_string($sourceCert) === false
         || ($sourceKey !== null && is_string($sourceKey) === false)
      ) {
         return false;
      }

      // ? Bound worker vs unbound master: fail closed before sealing when a
      //   bound worker's target socket is missing/closed.
      $bound = $this->Sockets !== [] || is_resource($this->Socket ?? null); // @phpstan-ignore nullCoalesce.property
      $Target = $this->Sockets[$index] ?? ($index === 0 ? ($this->Socket ?? null) : null); // @phpstan-ignore nullCoalesce.property
      if ($bound && is_resource($Target) === false) {
         return false;
      }

      // ! The validated store path is never installed directly. PHP retains
      //   `local_cert`/`local_pk` as pathnames and opens them again for future
      //   handshakes, so replacing a store file after ACK would otherwise
      //   replace the live identity without another swap. Seal exact bounded
      //   bytes into a private, generation-local artifact and keep its
      //   read-only descriptors alive for the complete local generation.
      $sealed = $this->seal($secure, $hashes);
      if ($sealed === null) {
         return false;
      }
      $secure = $sealed['secure'];

      // ? Master / unbound socket: synchronize only after validating the
      //   exact bytes selected by the generation snapshot above.
      if (is_resource($Target) === false) {
         if (isSet($this->listeners[$index])) {
            $this->listeners[$index]['secure'] = $secure;
         }
         if ($index === 0) {
            $this->secure = $secure;
            if (isset(self::$context) === false) {
               self::$context = [];
            }
            self::$context['ssl'] = $secure;
         }
         $previous = $this->credentials[$index] ?? ($index === 0 ? $this->credential : null);
         $this->credentials[$index] = $sealed['credential'];
         if ($index === 0) {
            $this->credential = $sealed['credential'];
         }
         if ($previous !== null) {
            $referenced = $this->credential !== null && $this->credential['directory'] === $previous['directory'];
            if ($referenced === false) {
               foreach ($this->credentials as $artifact) {
                  if ($artifact['directory'] === $previous['directory']) {
                     $referenced = true;
                     break;
                  }
               }
            }
            if ($referenced === false) {
               $this->release($previous);
            }
         }

         return true;
      }

      // @ Apply on the live listening socket in ONE call — the stored
      //   configuration only advances when the application landed
      $previousOptions = stream_context_get_options($Target)['ssl'] ?? [];
      if (stream_context_set_options($Target, ['ssl' => $secure]) === false) { // @phpstan-ignore identical.alwaysFalse (defensive: the stub pins `true`, the engine may still refuse)
         $this->release($sealed['credential']);
         return false;
      }
      $applied = stream_context_get_options($Target)['ssl'] ?? null;
      if (
         is_array($applied) === false
         || ($applied['local_cert'] ?? null) !== ($secure['local_cert'] ?? null)
         || ($applied['local_pk'] ?? null) !== ($secure['local_pk'] ?? null)
      ) {
         self::revert($Target, $previousOptions, $secure);
         $this->release($sealed['credential']);
         return false;
      }

      // @ Synchronize the stored configuration
      if (isSet($this->listeners[$index])) {
         $this->listeners[$index]['secure'] = $secure;
      }
      $this->listening[(int) $Target] = ['index' => $index, 'secure' => true];
      if ($index === 0) {
         $this->secure = $secure;
         self::$context['ssl'] = $secure;
      }
      $previous = $this->credentials[$index] ?? ($index === 0 ? $this->credential : null);
      $this->credentials[$index] = $sealed['credential'];
      if ($index === 0) {
         $this->credential = $sealed['credential'];
      }
      if ($previous !== null) {
         $referenced = $this->credential !== null && $this->credential['directory'] === $previous['directory'];
         if ($referenced === false) {
            foreach ($this->credentials as $artifact) {
               if ($artifact['directory'] === $previous['directory']) {
                  $referenced = true;
                  break;
               }
            }
         }
         if ($referenced === false) {
            $this->release($previous);
         }
      }

      // :
      return true;
   }

   /**
    * Restore a socket's previous SSL stream-context options on failed rotation.
    *
    * PHP's `stream_context_set_options()` merges keys rather than replacing the
    * `ssl` array (`[]` is a no-op), so newly introduced keys absent from
    * `$previous` are cleared explicitly and combined-PEM contexts get
    * `local_pk = local_cert` so no unlinked temp key path survives rollback.
    *
    * @param resource $Target
    * @param array<string,mixed> $previous
    * @param array<string,mixed> $applied
    */
   private static function revert (
      $Target,
      #[SensitiveParameter] array $previous,
      #[SensitiveParameter] array $applied
   ): void
   {
      $restore = $previous;
      $previousCert = $previous['local_cert'] ?? null;
      if (
         (is_string($previousCert) || $previousCert instanceof Stringable)
         && isSet($previous['local_pk']) === false
      ) {
         $restore['local_pk'] = (string) $previousCert;
      }
      // ! PHP ext/openssl on SERVER sockets checks key existence and coerces
      //   null to ""/0 for several SSL options (e.g. `cafile => null` -> ""
      //   breaks handshakes with "failed loading CA names from cafile",
      //   `crypto_method => null` -> 0 breaks 2-arg enable_crypto,
      //   `security_level => null` -> 0 downgrades SECLEVEL). Meanwhile
      //   `verify_peer` and `verify_peer_name` default to `false` on server
      //   sockets (explicit mTLS sockets already carry `verify_peer => true`
      //   in `$previous`, preserved by `array_key_exists()` above). Restore
      //   each newly introduced key strictly to PHP ext/openssl's real server
      //   default, leaving options with no safe unset sentinel untouched.
      $defaultCiphers = defined('OPENSSL_DEFAULT_STREAM_CIPHERS')
         ? (string) constant('OPENSSL_DEFAULT_STREAM_CIPHERS')
         : 'DEFAULT';
      foreach ($applied as $key => $_) {
         if (array_key_exists($key, $restore)) {
            continue;
         }
         match ($key) {
            'local_cert', 'local_pk', 'passphrase', 'alpn_protocols' => $restore[$key] = '',
            'ciphers' => $restore[$key] = $defaultCiphers,
            'SNI_enabled', 'disable_compression', 'single_dh_use' => $restore[$key] = true,
            'verify_peer', 'verify_peer_name', 'allow_self_signed', 'capture_peer_cert', 'capture_peer_cert_chain', 'capture_session_meta', 'honor_cipher_order', 'no_ticket' => $restore[$key] = false,
            'capath', 'ecdh_curve', 'peer_name', 'ciphersuites', 'min_proto_version', 'max_proto_version' => $restore[$key] = null,
            default => null
         };
      }
      if ($restore !== []) {
         stream_context_set_options($Target, ['ssl' => $restore]);
      }
   }

   /**
    * Detach inherited master credential artifact handles in a forked child
    * process without deleting the master's live files on disk.
    */
   protected function forget (): void
   {
      $closed = [];
      foreach ($this->credentials as $artifact) {
         if (isSet($closed[$artifact['directory']])) {
            continue;
         }
         $closed[$artifact['directory']] = true;
         foreach ($artifact['handles'] as $Handle) {
            is_resource($Handle) && fclose($Handle);
         }
      }
      if (
         $this->credential !== null
         && isSet($closed[$this->credential['directory']]) === false
      ) {
         foreach ($this->credential['handles'] as $Handle) {
            is_resource($Handle) && fclose($Handle);
         }
      }
      $this->credentials = [];
      $this->credential = null;
   }

   /**
    * Copy, verify and probe one credential into a private per-process
    * artifact. Reads use the same caps as the certificate store.
    *
    * @param array<string,mixed> $secure
    * @param null|array{certificate:string,key:null|string} $hashes
    * @return null|array{
    *    secure:array<string,mixed>,
    *    leaf:string,
    *    credential:array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}
    * }
    */
   private function seal (#[SensitiveParameter] array $secure, null|array $hashes): null|array
   {
      $this->sealError = '';

      $certificate = $secure['local_cert'] ?? null;
      if (is_string($certificate) === false || $certificate === '') {
         $this->sealError = "TLS credential has no valid 'local_cert' path";
         return null;
      }
      clearstatcache(true, $certificate);
      if (is_file($certificate) === false) {
         $this->sealError = "TLS certificate file '{$certificate}' does not exist";
         return null;
      }
      $leaf = @file_get_contents($certificate, false, null, 0, 1048577);
      if (is_string($leaf) === false) {
         $this->sealError = "TLS certificate file '{$certificate}' is not readable";
         return null;
      }
      if (strlen($leaf) > 1048576) {
         $this->sealError = "TLS certificate file '{$certificate}' exceeds the 1 MiB limit";
         return null;
      }

      $key = $secure['local_pk'] ?? null;
      if ($key !== null && is_string($key) === false) {
         $this->sealError = "TLS credential has an invalid 'local_pk' path";
         return null;
      }
      // ? A sealed combined PEM stores `local_pk === local_cert` so PHP's
      //   merging `stream_context_set_options()` overwrites any prior split key.
      //   When re-sealing that inherited artifact against a combined-PEM hash
      //   (`key === null`), treat it as combined rather than a separate key file.
      if ($key === $certificate && ($hashes === null || $hashes['key'] === null)) {
         $key = null;
      }
      if (is_string($key)) {
         clearstatcache(true, $key);
         if (is_file($key) === false) {
            $this->sealError = "TLS private key file '{$key}' does not exist";
            return null;
         }
         $private = @file_get_contents($key, false, null, 0, 65537);
         if (is_string($private) === false) {
            $this->sealError = "TLS private key file '{$key}' is not readable";
            return null;
         }
         if (strlen($private) > 65536) {
            $this->sealError = "TLS private key file '{$key}' exceeds the 64 KiB limit";
            return null;
         }
      }
      else {
         $private = $leaf;
      }
      if (
         $hashes !== null
         && (
            hash('sha256', $leaf) !== $hashes['certificate']
            || (is_string($key) && hash('sha256', $private) !== $hashes['key'])
            || (is_string($key) === false && $hashes['key'] !== null)
         )
      ) {
         $this->sealError = 'TLS credential content did not match the expected hash';
         return null;
      }

      $passphrase = $secure['passphrase'] ?? null;
      $pair = is_string($passphrase) && $passphrase !== ''
         ? [$private, $passphrase]
         : $private;
      if (@openssl_x509_check_private_key($leaf, $pair) === false) {
         $this->sealError = "TLS certificate '{$certificate}' does not match its private key";
         return null;
      }

      // ? Validate client verification CA options before creating a temporary
      //   copy so a deleted `cafile` or `capath` reports its exact path instead
      //   of blaming temporary directories.
      if (array_key_exists('verify_peer', $secure) === false || ! empty($secure['verify_peer'])) {
         if (array_key_exists('cafile', $secure) && $secure['cafile'] !== null) {
            $cafile = $secure['cafile'] instanceof Stringable
               ? (string) $secure['cafile']
               : (is_string($secure['cafile']) ? $secure['cafile'] : '');
            if ($cafile === '') {
               $this->sealError = 'TLS CA file path must be a non-empty string';
               return null;
            }
            if (str_contains($cafile, '://')) {
               $this->sealError = 'TLS CA file must be a local filesystem path';
               return null;
            }
            clearstatcache(true, $cafile);
            if (is_file($cafile) === false) {
               $this->sealError = "TLS CA file '{$cafile}' does not exist";
               return null;
            }
            $caPEM = @file_get_contents($cafile, false, null, 0, 1048577);
            if (is_string($caPEM) === false) {
               $this->sealError = "TLS CA file '{$cafile}' is not readable";
               return null;
            }
            if (@openssl_x509_read($caPEM) === false) {
               $this->sealError = "TLS CA file '{$cafile}' is not a valid PEM certificate";
               return null;
            }
         }
         if (array_key_exists('capath', $secure) && $secure['capath'] !== null) {
            $capath = $secure['capath'] instanceof Stringable
               ? (string) $secure['capath']
               : (is_string($secure['capath']) ? $secure['capath'] : '');
            if ($capath === '') {
               $this->sealError = 'TLS CA directory path must be a non-empty string';
               return null;
            }
            if (str_contains($capath, '://')) {
               $this->sealError = 'TLS CA directory must be a local filesystem path';
               return null;
            }
            clearstatcache(true, $capath);
            if (is_dir($capath) === false) {
               $this->sealError = "TLS CA directory '{$capath}' does not exist";
               return null;
            }
            if (is_readable($capath) === false) {
               $this->sealError = "TLS CA directory '{$capath}' is not readable";
               return null;
            }
         }
      }

      $credential = $this->place($leaf, is_string($key) ? $private : null);
      if ($credential === null) {
         return null;
      }

      $sealed = $secure;
      $sealed['local_cert'] = $credential['files'][0];
      // ! Always write `local_pk` explicitly for combined PEMs so swapping
      //   from split `(local_cert, local_pk)` overwrites any stale `local_pk`
      //   retained by PHP's merging `stream_context_set_options()`.
      $sealed['local_pk'] = $credential['files'][1] ?? $credential['files'][0];

      if ($this->probe($sealed, $leaf) === false) {
         $this->release($credential);
         $this->sealError = $this->probeError !== ''
            ? "OpenSSL handshake probe failed: {$this->probeError}"
            : 'OpenSSL handshake probe failed (check certificate, ciphers, or client verification options)';
         return null;
      }

      return [
         'secure' => $sealed,
         'leaf' => $leaf,
         'credential' => $credential
      ];
   }

   /**
    * Write one private TLS credential copy in the first temporary directory
    * that accepts it whole and allows locking the directory to mode `0500`.
    *
    * @return null|array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}
    */
   private function place (#[SensitiveParameter] string $leaf, #[SensitiveParameter] null|string $private): null|array
   {
      $this->sealError = '';
      $owner = posix_getpid();
      $ticks = Preflight::tick($owner);
      $prefix = $ticks !== null
         ? "bootgly-tls-{$owner}-{$ticks}"
         : "bootgly-tls-{$owner}";
      try {
         $this->sweep();
         $token = bin2hex(random_bytes(16));
      }
      catch (Throwable) {
         return null;
      }

      $contents = ['certificate.pem' => $leaf];
      if ($private !== null) {
         $contents['private-key.pem'] = $private;
      }

      $shelves = static::shelve();
      foreach ($shelves as $base) {
         $directory = "{$base}/{$prefix}-{$token}";
         if (@mkdir($directory, 0700) === false) {
            continue;
         }

         $files = [];
         $Handles = [];
         foreach ($contents as $name => $content) {
            $file = "{$directory}/{$name}";
            $files[] = $file;
            $Handle = $this->persist($file, $content);
            if (is_resource($Handle) === false) {
               // ? Directory full or unwritable: clean up and try the next candidate
               $this->release(['directory' => $directory, 'files' => $files, 'handles' => $Handles, 'owner' => $owner]);
               continue 2;
            }
            $Handles[] = $Handle;
         }

         if (@chmod($directory, 0500) === false) {
            $this->release(['directory' => $directory, 'files' => $files, 'handles' => $Handles, 'owner' => $owner]);
            continue;
         }

         return [
            'directory' => $directory,
            'files' => $files,
            'handles' => $Handles,
            'owner' => $owner
         ];
      }

      $tried = implode(', ', $shelves);
      $this->sealError = "could not store private TLS credential copy in any temporary directory (tried: {$tried})";

      return null;
   }

   /**
    * Temporary directories eligible for private credential copies and reload
    * handoff relays: the configured temporary directory first, falling back to
    * `/dev/shm` when the first is full, unwritable or unusable.
    *
    * @return array<int,string>
    */
   protected static function shelve (): array
   {
      $candidates = [];
      foreach ([rtrim(sys_get_temp_dir(), '/'), '/dev/shm'] as $directory) {
         if ($directory !== '' && in_array($directory, $candidates, true) === false) {
            $candidates[] = $directory;
         }
      }

      // :
      return $candidates;
   }

   /** Release every private credential artifact retained by this process. */
   private function vacate (): void
   {
      $released = [];
      foreach ($this->credentials as $artifact) {
         if (isSet($released[$artifact['directory']])) {
            continue;
         }
         $released[$artifact['directory']] = true;
         $this->release($artifact);
      }
      $this->credentials = [];
      if (
         $this->credential !== null
         && isSet($released[$this->credential['directory']]) === false
      ) {
         $this->release($this->credential);
      }
      $this->credential = null;
   }

   /** Remove private credential artifacts left by dead or PID-reused local processes. */
   private function sweep (): void
   {
      $activeDirs = [];
      if ($this->credential !== null) {
         $activeDirs[$this->credential['directory']] = true;
      }
      foreach ($this->credentials as $artifact) {
         $activeDirs[$artifact['directory']] = true;
      }

      $directories = [];
      foreach (static::shelve() as $base) {
         foreach (glob("{$base}/bootgly-tls-*") ?: [] as $directory) {
            $directories[] = $directory;
         }
      }
      $uid = posix_getuid();
      foreach ($directories as $directory) {
         if (isSet($activeDirs[$directory])) {
            continue;
         }
         $name = basename($directory);
         if (
            preg_match('/^bootgly-tls-(\d+)(?:-(\d+))?-[a-f0-9]{32}$/D', $name, $matches) !== 1
            || is_link($directory)
            || is_dir($directory) === false
         ) {
            continue;
         }
         $metadata = @lstat($directory);
         if (is_array($metadata) === false || (int) $metadata['uid'] !== $uid) {
            continue;
         }

         $PID = (int) $matches[1];
         if (isSet($matches[2])) {
            $liveTicks = Preflight::tick($PID);
            if ($liveTicks !== null) {
               if ($liveTicks === (int) $matches[2]) {
                  continue;
               }
            }
            else {
               $artifactTime = max((int) $metadata['mtime'], (int) $metadata['ctime']);
               if (Preflight::check($PID, $artifactTime)) {
                  continue;
               }
            }
         }
         else {
            $artifactTime = max((int) $metadata['mtime'], (int) $metadata['ctime']);
            if (Preflight::check($PID, $artifactTime)) {
               continue;
            }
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
            $file = "{$directory}/{$entry}";
            $fileStat = @lstat($file);
            if (
               is_array($fileStat) === false
               || ((int) $fileStat['mode'] & 0170000) !== 0100000
               || (int) $fileStat['uid'] !== $uid
            ) {
               $safe = false;
               break;
            }
            $files[] = $file;
         }
         if ($safe === false) {
            continue;
         }

         // ? Cross-PID-namespace / shared-`/tmp` protection: live owners hold a
         //   shared `flock(LOCK_SH)` on their open key copy descriptors. Probe
         //   each regular file with `LOCK_EX | LOCK_NB` before mutating mode or
         //   unlinking so another container's live keys are never swept.
         $locked = false;
         foreach ($files as $file) {
            $Probe = @fopen($file, 'rb');
            if ($Probe === false) {
               $locked = true;
               break;
            }
            $probeStat = @fstat($Probe);
            clearstatcache(true, $file);
            $afterStat = @lstat($file);
            if (
               is_array($probeStat) === false
               || is_array($afterStat) === false
               || ((int) $probeStat['mode'] & 0170000) !== 0100000
               || $probeStat['dev'] !== $afterStat['dev']
               || $probeStat['ino'] !== $afterStat['ino']
            ) {
               fclose($Probe);
               $locked = true;
               break;
            }
            if (@flock($Probe, LOCK_EX | LOCK_NB) === false) {
               fclose($Probe);
               $locked = true;
               break;
            }
            @flock($Probe, LOCK_UN);
            fclose($Probe);
         }
         if ($locked) {
            continue;
         }

         @chmod($directory, 0700);
         foreach ($files as $file) {
            @unlink($file);
         }
         @rmdir($directory);
      }

      // @ Reclaim abandoned preflight private directories left by dead or
      //   PID-reused masters.
      Preflight::sweep(static::shelve());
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

      // ! Hold a non-blocking shared lock from creation through read handoff so
      //   another process in a different PID namespace sharing `/tmp` never
      //   observes an unlocked window on a live key copy.
      @flock($Handle, LOCK_SH | LOCK_NB);

      $complete = false;
      $Read = false;
      try {
         $length = strlen($contents);
         $offset = 0;
         while ($offset < $length) {
            $written = @fwrite($Handle, substr($contents, $offset));
            if ($written === false || $written === 0) {
               break;
            }
            $offset += $written;
         }
         $complete = $offset === $length
            && @fflush($Handle)
            && (!function_exists('fsync') || @fsync($Handle));
         if ($complete) {
            $Read = @fopen($file, 'rb');
            if (is_resource($Read)) {
               @flock($Read, LOCK_SH | LOCK_NB);
            }
         }
      }
      finally {
         fclose($Handle);
      }

      if ($complete === false || is_resource($Read) === false) {
         @unlink($file);
         return false;
      }

      return $Read;
   }

   /**
    * Release one superseded per-process credential artifact.
    *
    * @param null|array{directory:string,files:array<int,string>,handles:array<int,resource>,owner?:int} $credential
    */
   private function release (null|array $credential): void
   {
      if ($credential === null) {
         return;
      }
      foreach ($credential['handles'] as $Handle) {
         is_resource($Handle) && fclose($Handle);
      }
      // ? Only the process that sealed this artifact may unlink its files and
      //   remove its directory — forked children inherit `$this->credential`/
      //   `$this->credentials` and must never delete the master's live files.
      if (($credential['owner'] ?? null) !== posix_getpid()) {
         return;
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
   private function probe (
      #[SensitiveParameter] array $secure,
      string $certificate,
      null|string $serverName = null
   ): bool
   {
      $this->probeError = '';
      while (openssl_error_string() !== false) {
      }
      $captured = '';
      $Capture = static function (int $severity, string $message) use (&$captured): bool {
         if ($captured === '' && $message !== '') {
            $captured = $message;
         }

         return true;
      };

      // ? Only tolerate server-side peer verification failure when `verify_peer`
      //   is actually enabled. `peer_fingerprint` alone with `verify_peer => false`
      //   never asks clients for a certificate and would refuse every client.
      $verifiesPeer = ! empty($secure['verify_peer']);
      $ServerContext = stream_context_create(['ssl' => $secure]);
      $clientSSL = [
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
         'capture_peer_cert' => true,
         'SNI_enabled' => $serverName !== null
      ];
      if ($serverName !== null) {
         $clientSSL['peer_name'] = $serverName;
      }
      $ClientContext = stream_context_create(['ssl' => $clientSSL]);
      $Listener = @stream_socket_server(
         'tcp://127.0.0.1:0',
         $code,
         $message,
         STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         $ServerContext
      );
      if ($Listener === false) {
         $this->probeError = (string) $message;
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
         $serverHalfClosed = false;
         $deadline = microtime(true) + 2.0;
         while (microtime(true) < $deadline) {
            if ($served === 0) {
               set_error_handler($Capture);
               try {
                  $served = stream_socket_enable_crypto(
                     $Server,
                     true,
                     STREAM_CRYPTO_METHOD_TLS_SERVER
                  );
               }
               finally {
                  restore_error_handler();
               }
               if ($served === false) {
                  // ? Without client verification, any server handshake error is
                  //   fatal. With client verification (`verify_peer` /
                  //   `peer_fingerprint`), OpenSSL still enforces server-side
                  //   `cafile`/`capath`/key/ciphers BEFORE sending ServerHello;
                  //   the anonymous probe client is refused only AFTER the
                  //   server presented its certificate. Half-close server writes
                  //   (TCP FIN, never RST) so an early setup failure wakes the
                  //   client with EOF immediately without discarding queued bytes.
                  if ($verifiesPeer === false) {
                     $this->probeError = self::explain($captured);
                     return false;
                  }
                  if ($serverHalfClosed === false) {
                     $serverHalfClosed = true;
                     @stream_socket_shutdown($Server, STREAM_SHUT_WR);
                  }
               }
            }
            if ($connected === 0) {
               $connected = @stream_socket_enable_crypto(
                  $Client,
                  true,
                  STREAM_CRYPTO_METHOD_TLS_CLIENT
               );
               if ($connected === false) {
                  $this->probeError = self::explain($captured);
                  return false;
               }
            }
            if ($connected === true && ($served === true || ($verifiesPeer && $served === false))) {
               break;
            }
            usleep(1000);
         }
         if (
            $connected !== true
            || ($verifiesPeer === false && $served !== true)
            || ($verifiesPeer && $served === 0)
         ) {
            $this->probeError = self::explain($captured);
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

   /** Resolve the captured stream warning or most recent OpenSSL error string. */
   private static function explain (string $captured): string
   {
      if ($captured !== '') {
         return $captured;
      }

      $sslErr = openssl_error_string();

      // :
      return is_string($sslErr) ? $sslErr : '';
   }

   public function close (): bool
   {
      $Sockets = $this->gather();
      if ($Sockets === []) {
         $this->Logger->log(debug: '@\;Failed to close $this->Socket!');

         return false;
      }

      $closed = true;
      foreach ($Sockets as $Socket) {
         try {
            if (@fclose($Socket) === false) {
               $closed = false;
            }
         }
         catch (Throwable) {
            $closed = false;
         }
      }
      $this->Sockets = [];
      $this->listening = [];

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

      // ? A worker's listener(s) re-enter its selector atomically. pause() freed
      //   those entries, and dependency waits may have taken them since: refused,
      //   the worker would report Running while one or more listeners accept
      //   nothing. It rolls back, stays Paused and retries every second.
      if (
         $this->Process->level === 'child'
         && $this->enlist() === false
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

            if ($this->enlist()) {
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
            $this->publish();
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
      if ($this->Process->level === 'master') {
         $this->Logger->log(critical: "Pausing {$children} worker(s)... @\\;");
      }
      else if ($this->Process->level === 'child') {
         foreach ($this->gather() as $Socket) {
            self::$Event->del($Socket, self::$Event::EVENT_CONNECT);
         }
      }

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
            $this->publish();
         }
      }

      return true;
   }
   /**
    * Execute a deferred master stop recorded by `handle()` from plain loop
    * context — outside `pcntl_signal_dispatch()`'s all-signal mask, after any
    * queued SIGINT or second SIGTERM in `PCNTL_G` has already been drained.
    */
   private function halt (): bool
   {
      if ($this->stopPending === 0) {
         return false;
      }

      $pending = $this->stopPending;
      $this->stopPending = 0;
      $this->graceful = $pending === 1;
      $this->stop();

      return true;
   }

   public function stop (): void
   {
      $graceful = $this->graceful;
      $this->graceful = false;
      $this->stopPending = 0;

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
            $budget = ($graceful && $this->Mode !== Modes::Test) ? max(0, self::$stopTimeout) : 0;
            $draining = $budget > 0 && ($this->Process->Children->PIDs !== [] || $this->Process->Children->retirees !== []);
            $this->Logger->log(
               critical: $draining
                  ? "Stopping {$children} worker(s){$retiring} (draining up to {$budget}s)...@\\;"
                  : "Stopping {$children} worker(s){$retiring}...@\\;"
            );

            // @ Close the master's listening sockets BEFORE draining workers so
            //   no new connection is accepted into an orphaned backlog queue
            //   while workers finish their in-flight requests (each worker
            //   closes its own listener upon receiving SIGTERM).
            if ($draining) {
               foreach ($this->Listeners as $Listener) {
                  fclose($Listener);
               }
               $this->Listeners = [];
               $this->pool = [];

               $this->finish($budget);
            }
            else {
               // @ Fast stop: SIGINT ends workers immediately without entering
               //   their first-SIGTERM graceful drain.
               $this->Process->Children->terminate(signal: SIGINT);
            }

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
            $this->pool = [];

            // @ Tear down the live-log tap (sessions closed, pathname removed)
            $this->LogTap?->close();
            $this->LogTap = null;

            // @ Clean all per-project state files
            $this->Process->State->clean();

            // @ The node's own state of the stopped workers
            $this->conclude();

            // @ Release master's private TLS copies and sweep dead-worker leftovers
            $this->vacate();
            $this->sweep();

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
    * Gracefully drain every worker (serving and retiring) on SIGTERM for up to
    * `$timeout` seconds by sending SIGTERM, reaping workers as they finish, and
    * cutting the wait short immediately when a second SIGTERM, SIGINT, SIGHUP,
    * or SIGQUIT arrives. Stragglers past the budget (or after an interruption)
    * receive a fast SIGINT followed by SIGKILL 2 s later.
    */
   private function finish (int $timeout): void
   {
      $this->interrupted = false;

      /** @var array<int,int> $PIDs PID => PID */
      $PIDs = [];
      foreach ($this->Process->Children->PIDs as $PID) {
         $PIDs[$PID] = $PID;
      }
      foreach ($this->Process->Children->retirees as $PID => $_) {
         $PIDs[$PID] = $PID;
      }
      if ($PIDs === []) {
         return;
      }

      // @ Reap any worker that already left (e.g. idle worker stopped by a
      //   process-group SIGTERM) before sending SIGTERM to the survivors
      foreach ($PIDs as $PID) {
         $result = pcntl_waitpid($PID, $status, WNOHANG);
         if ($result > 0 || ($result === -1 && posix_kill($PID, 0) === false)) {
            unset($PIDs[$PID]);
            $this->Process->Children->remove($PID);
         }
      }
      if ($PIDs === []) {
         return;
      }

      // @ Ask every surviving worker to drain via SIGTERM (never SIGQUIT:
      //   during PHP shutdown `zend_signal_deactivate()` unblocks SIGQUIT and
      //   re-raises it under `SIG_DFL`, producing a core dump whenever an idle
      //   worker already entered `exit()` from a process-group SIGTERM; SIGTERM
      //   never dumps core and on a live worker enters the bounded drain
      //   idempotently).
      foreach ($PIDs as $PID) {
         @posix_kill($PID, SIGTERM);
      }

      $deadline = (int) hrtime(true) + $timeout * 1_000_000_000;
      $hasWait = function_exists('pcntl_sigtimedwait');
      $Signals = [...self::RELOAD_STOPS, SIGCHLD];
      $PreviousMask = [];
      if ($hasWait) {
         pcntl_sigprocmask(SIG_BLOCK, $Signals, $PreviousMask);
         // ! Drain any stop signal that PHP's C handler moved into `PCNTL_G`
         //   right before `SIG_BLOCK` (e.g. during `onServerStopped`)
         pcntl_signal_dispatch();
      }

      try {
         // @@ Reap workers as they leave; a second SIGTERM or SIGINT/SIGHUP/SIGQUIT escalates immediately
         while (true) {
            foreach ($PIDs as $PID) {
               $result = pcntl_waitpid($PID, $status, WNOHANG);
               if ($result > 0 || ($result === -1 && posix_kill($PID, 0) === false)) {
                  unset($PIDs[$PID]);
                  $this->Process->Children->remove($PID);
               }
            }
            if ($PIDs === []) {
               return;
            }
            if ($this->interrupted) { // @phpstan-ignore if.alwaysFalse (handle() sets $interrupted during pcntl_signal_dispatch())
               $this->Logger->log(warning: 'Graceful stop interrupted; stopping remaining worker(s) immediately...@\;');
               break;
            }

            $remaining = $deadline - (int) hrtime(true);
            if ($remaining <= 0) {
               break;
            }

            $slice = min(50_000_000, $remaining);
            if ($hasWait) {
               $Info = [];
               $caught = @pcntl_sigtimedwait($Signals, $Info, 0, $slice);
               if (in_array($caught, self::RELOAD_STOPS, true)) {
                  $this->Logger->log(warning: 'Graceful stop interrupted; stopping remaining worker(s) immediately...@\;');
                  break;
               }
            }
            else {
               usleep(max(1, intdiv($slice, 1_000)));
               pcntl_signal_dispatch();
            }
         }
      }
      finally {
         if ($hasWait) {
            pcntl_sigprocmask(SIG_SETMASK, $PreviousMask);
         }
      }

      // @ Remaining workers (budget expired or interrupted): fast SIGINT
      //   (always stops immediately), then SIGKILL 2 s later so worst-case
      //   teardown stays under docker stop's 10 s.
      $this->Process->Children->terminate(timeout: 2, signal: SIGINT);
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
      self::$draining = true;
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
         self::$draining = true;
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
    * A reload hands them back too: until the last worker is gone no port of
    * the server answers, so a connection nobody is using must not hold it.
    * Its passes run every `DRAIN_INTERVAL`, the first on the loop's next turn
    * and never here: a handler that waits on a loop of its own dispatches
    * this signal in the middle of its request, whose connection looks idle.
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
      $limit = $this->drainBudget > 0 ? $this->drainBudget : self::$drainTimeout;
      $this->drainBudget = 0;
      $deadline = (int) hrtime(true) + $limit * 1_000_000_000;

      // ? Already draining — a reload or group SIGTERM that finds a drain
      //   running switches it to eager idle-shedding, tightens its deadline if
      //   the new budget is shorter, and upgrades a 1 s recycle timer to
      //   `DRAIN_INTERVAL` (250 ms) with an immediate deferred pass.
      if ($this->Status === Status::Stopping) {
         $upgraded = $this->reloading === false;
         $this->reloading = true;
         if ($this->drainDeadline === 0 || $deadline < $this->drainDeadline) {
            $this->drainDeadline = $deadline;
         }
         if (isSet(self::$Event)) {
            if ((count(Connections::$Connections) === 0 && $this->linger() === false) || hrtime(true) >= $this->drainDeadline) {
               $this->DrainPass = null;
               self::$Event->loop = false; // @phpstan-ignore-line (property on the loop implementations)

               return;
            }
            if ($upgraded && $this->DrainPass !== null) {
               $Loop = self::$Event;
               if ($this->drainTimer > 0) {
                  $Loop->cancel($this->drainTimer);
                  $this->drainTimer = 0;
               }
               $Loop->defer((int) hrtime(true), $this->DrainPass);
               if ($Loop instanceof Repeating) {
                  $this->drainTimer = $Loop->repeat(self::DRAIN_INTERVAL, $this->DrainPass);
               }
            }
         }

         return;
      }

      // ? Not yet in the event loop (signal arrived before work() set `$Event`)
      if (isSet(self::$Event) === false) {
         $this->stop();

         return;
      }

      $this->Status = Status::Stopping;
      $this->reloading = self::$recycling === false;
      $this->drainDeadline = $deadline;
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

      // @ Leave the accept set and close all of this worker's SO_REUSEPORT
      //   descriptors: no new connection is routed here; established sockets
      //   remain open. The master keeps its own copy for the replacement.
      foreach ($this->gather() as $Socket) {
         if (is_resource($Socket)) {
            self::$Event->del($Socket, self::$Event::EVENT_CONNECT);
            @fclose($Socket);
         }
      }
      $this->Sockets = [];
      $this->listening = [];

      // @ Resident protocols leave, whatever the drain's reason
      try {
         $this->dismiss();
      }
      catch (Throwable $Throwable) {
         Throwables::notify($Throwable, ['origin' => 'worker.drain', 'phase' => 'dismiss']);
      }

      // @ A recycle hands back the connections that carry no work
      if (self::$recycling) {
         try {
            $this->shed();
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'worker.drain', 'phase' => 'shed']);
         }
      }

      // ? Already idle — break the loop at once (the common lightly-loaded case).
      if (count(Connections::$Connections) === 0 && $this->linger() === false) {
         self::$Event->loop = false; // @phpstan-ignore-line (property on the loop implementations)
         return;
      }

      // @@ Otherwise poll (on the worker's timer owner): break the loop once the
      //    in-flight connections and lingering cleanups have drained or the
      //    budget expires. Breaking the loop returns from work() → stop() → the
      //    forked child exits.
      $Pass = function (): void {
         try {
            // @ A resident session established since leaves too
            $this->dismiss();

            // @ A connection whose work ended since is handed back too
            $this->shed();
         }
         catch (Throwable $Throwable) {
            Throwables::notify($Throwable, ['origin' => 'worker.drain', 'phase' => 'tick']);
         }

         if ((count(Connections::$Connections) === 0 && $this->linger() === false) || hrtime(true) >= $this->drainDeadline) {
            $this->DrainPass = null;
            self::$Event->loop = false; // @phpstan-ignore-line (property on the loop implementations)
         }
      };

      // ? A reload: on the loop's next turn, then every `DRAIN_INTERVAL`
      $this->DrainPass = $Pass;
      $Loop = self::$Event;
      if ($this->reloading) {
         $Loop->defer((int) hrtime(true), $Pass);
         if ($Loop instanceof Repeating) {
            $this->drainTimer = $Loop->repeat(self::DRAIN_INTERVAL, $Pass);

            return;
         }
      }

      $this->lastTimer = 0;
      $this->repeat(1, $Pass);
      $this->drainTimer = $this->lastTimer;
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
         $this->lastTimer = $Loop->repeat((float) $interval, $Task);

         return;
      }

      Timer::add(interval: $interval, handler: $Task, persistent: true);
   }
   /**
    * Close, on a worker's drain — its own recycle or, with `$reloading` set,
    * the whole server's reload —, the connections that carry no work: the node
    * knows what work is. Called when the drain begins and at every drain tick.
    * The transport cannot tell an idle raw TCP stream from one about to speak,
    * so the default closes none: those connections stay until their peers
    * close them, or `drainTimeout` ends the drain. A node whose protocol has
    * the client speak first can (`evict()`).
    */
   protected function shed (): void
   {
      // ...
   }
   /**
    * Check whether this worker still has detached work ending after its
    * connections closed (e.g. evicted deferrals finishing their `finally`
    * blocks during the grace window). A drain waits while this returns true,
    * still bounded by `drainDeadline`.
    */
   protected function linger (): bool
   {
      return false;
   }
   /**
    * Close, on a reload, the connections that never said a word: nothing was
    * read from them, nor written to them. A browser's preconnect, a proxy's
    * pool and a port probe leave such connections open, and nothing else would
    * end one before its idle timeout. For a node whose protocol has the client
    * speak first. A client about to speak is not cut: one opened — or done with
    * its TLS handshake — less than a pass (`DRAIN_INTERVAL`) ago, or whose
    * first TLS record has not arrived whole, is left for a later pass.
    */
   protected function evict (): void
   {
      $Mute = self::$Mute ??= Closure::bind(
         static function (Connection $Connection, int $since): bool {
            return $Connection->writes === 0
               && $Connection->readBytes === 0
               && $Connection->startedNS <= $since
               && ($Connection->encrypted && $Connection->expired) === false;
         },
         null,
         Packages::class
      );
      $since = (int) hrtime(true) - (int) (self::DRAIN_INTERVAL * 1_000_000_000);

      // @@
      /** @var array<int,resource> $Sockets */
      $Sockets = [];
      foreach (Connections::$Connections as $id => $Connection) {
         // ? A TLS handshake or a close in progress ends by its own deadline
         if (
            $Connection->status === Connections::STATUS_ESTABLISHED
            && $Connection->lingering === 0
            && ($Mute)($Connection, $since)
            && is_resource($Connection->Socket)
         ) {
            $Sockets[$id] = $Connection->Socket;
         }
      }

      $this->discharge($Sockets);
   }
   /**
    * Close the connections of a drain whose sockets have nothing to read.
    *
    * @param array<int,resource> $Sockets Each connection's socket, by connection id.
    */
   protected function discharge (array $Sockets): void
   {
      // ?
      if ($Sockets === []) {
         return;
      }

      // ! Input already waiting (a request, or the peer's close) is read by
      //   the loop first — keys are kept by the poll. Poll in bounded chunks
      //   so a draining worker with thousands of idle connections never
      //   doubles its kernel watches or fails open on one bad descriptor.
      // @@ Close the silent ones — connections with bytes still queued in kernel
      //    `SO_SNDBUF` (in-flight response during graceful reload) linger via
      //    `finish()`, while drained TCP/TLS sockets close in 0 ms (H-HSC-32).
      $Settle = self::$Settle ??= Closure::bind(
         static function (Connection $Connection): void {
            Connection::settle($Connection);
         },
         null,
         Connection::class
      );
      foreach (array_chunk($Sockets, 512, preserve_keys: true) as $Chunk) {
         $Readable = $Chunk;
         $Writes = [];
         if (Selector::poll($Readable, $Writes, 0) === false) {
            continue;
         }

         // @@ Close the silent ones in this chunk
         foreach ($Chunk as $id => $Socket) {
            if (isSet($Readable[$id])) {
               continue;
            }

            $Connection = Connections::$Connections[$id] ?? null;
            if ($Connection === null) {
               continue;
            }
            ($Settle)($Connection);
         }
      }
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

   /**
    * Validate that a transferred descriptor is a TCP listener on the expected
    * port (or any valid ephemeral port when `$port === 0`) and matching IP
    * literal when `$host` is an explicit IP address.
    */
   protected function validate (mixed $Listener, int $port, null|string $host = null): bool
   {
      if (is_resource($Listener) === false) {
         return false;
      }
      $streamType = stream_get_meta_data($Listener)['stream_type'];
      if (str_starts_with($streamType, 'tcp_socket') === false) {
         return false;
      }
      $bound = self::locate($Listener);
      if (
         $bound === null
         || $bound['port'] < 1
         || $bound['port'] > 65_535
         || ($port > 0 && $bound['port'] !== $port)
      ) {
         return false;
      }
      if ($host !== null) {
         $expectedHost = Configs::normalize($host);
         if (@inet_pton($expectedHost) !== false && $bound['host'] !== $expectedHost) {
            return false;
         }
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
      $sockAddr = '';
      $sockPort = 0;
      if (@socket_getsockname($Socket, $sockAddr, $sockPort) === false || $sockPort !== $bound['port']) {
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
      if ($this->pool !== []) {
         foreach ($this->pool as $listenerIndex => $keys) {
            foreach ($keys as $workerIndex => $key) {
               $Listener = $this->Listeners[$key] ?? null;
               if (is_resource($Listener) === false) {
                  return false;
               }
               $Resources["listener.{$listenerIndex}.{$workerIndex}"] = $Listener;
            }
         }
      }
      else {
         foreach ($this->Listeners as $index => $Listener) {
            if (is_resource($Listener) === false) {
               return false;
            }
            $Resources["listener.0.{$index}"] = $Listener;
         }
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
      $prefix = substr($token, 0, 8);
      $shelves = static::shelve();
      $directory = '';
      $path = '';
      $Relay = false;
      $tooLong = [];
      foreach ($shelves as $base) {
         $candidateDir = "{$base}/bootgly-reload-{$master}-{$prefix}";
         $candidatePath = "{$candidateDir}/s";
         if (strlen($candidatePath) > self::RELOAD_HANDOFF_MAX_PATH) {
            $tooLong[] = $base;
            continue;
         }
         if (@mkdir($candidateDir, 0700) === false) {
            continue;
         }
         if (@chmod($candidateDir, 0700) === false) {
            @rmdir($candidateDir);
            continue;
         }
         $code = 0;
         $message = '';
         $Bound = @stream_socket_server(
            "unix://{$candidatePath}",
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
         );
         if ($Bound === false || @chmod($candidatePath, 0600) === false) {
            is_resource($Bound) && fclose($Bound);
            @unlink($candidatePath);
            @rmdir($candidateDir);
            continue;
         }

         $directory = $candidateDir;
         $path = $candidatePath;
         $Relay = $Bound;
         break;
      }

      if ($Relay === false) {
         if ($tooLong !== [] && count($tooLong) === count($shelves)) {
            $maxPath = self::RELOAD_HANDOFF_MAX_PATH;
            $tried = implode(', ', $tooLong);
            $this->Logger->log(
               error: "@\\;The listener handoff socket path in '{$tried}' exceeds the {$maxPath}-byte UNIX socket limit; set a shorter TMPDIR.@\\;"
            );
         }

         return false;
      }

      $artifacts = [];
      foreach ($this->credentials as $Entry) {
         $artifacts[] = $Entry['directory'];
      }
      if ($this->credential !== null) {
         $artifacts[] = $this->credential['directory'];
      }
      $artifacts = array_values(array_unique($artifacts));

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
         $this->relayPID = $PID;
         $this->relayPath = $path;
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
      $this->forget();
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
         $write = [];
         $selected = Selector::poll($read, $write, $seconds, $microseconds);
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
      @socket_set_option($Control, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 5, 'usec' => 0]);
      @socket_set_option($Control, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 5, 'usec' => 0]);

      // The fresh image matches its own endpoints with the `listeners` sent
      // here. The rest is what an image up to 1.5.7 compares whole: without it,
      // a downgrade by a reload would be refused.
      $endpoints = $this->resolve();
      $contract = [
         'host' => $this->host,
         'port' => $this->port,
         'listeners' => array_map(
            static fn (array $spec): array => [
               'host' => $spec['host'],
               'port' => $spec['port']
            ],
            $endpoints
         ),
         'user' => $this->user,
         'group' => $this->group,
         'mode' => $this->Mode->value
      ];

      // @ Transfer descriptors in stop-and-wait batches under the Linux
      //   SCM_RIGHTS per-message FD cap (`RELOAD_HANDOFF_BATCH_SIZE`).
      //   Each batch payload is 4-byte length-prefixed and the `socket_sendmsg`
      //   head is capped at 32 KiB (safely below Linux's 36,544-byte AF_UNIX
      //   SOCK_STREAM skb split) with any tail streamed via `socket_send`.
      $Batches = array_chunk($Resources, self::RELOAD_HANDOFF_BATCH_SIZE, true);
      $totalBatches = count($Batches);
      $ok = true;
      foreach ($Batches as $batchIndex => $Batch) {
         if (posix_getppid() !== $master) {
            $ok = false;
            break;
         }
         $envelope = [
            'batch' => $batchIndex,
            'batches' => $totalBatches,
            'resources' => array_keys($Batch)
         ];
         if ($batchIndex === 0) {
            $envelope['contract'] = $contract;
            // ! Beside the contract, where an image up to 1.5.7 ignores them
            $envelope['demoted'] = $this->demoted;
            $envelope['mask'] = self::$mask;
            $primary = $this->recall();
            $encoded = json_encode($primary);
            // ? Only what arrives as it left: an option holding an object does not
            if (is_string($encoded) && json_decode($encoded, true) === $primary) {
               $envelope['primary'] = $primary;
            }
            if ($artifacts !== []) {
               $envelope['artifacts'] = $artifacts;
            }
         }
         $payload = json_encode($envelope);
         if (is_string($payload) === false) {
            $ok = false;
            break;
         }
         $frame = pack('N', strlen($payload)) . $payload;
         $frameLength = strlen($frame);
         $headLength = min($frameLength, 32_768);
         $head = substr($frame, 0, $headLength);
         $batchDeadline = hrtime(true) + 5_000_000_000;

         $sent = false;
         do {
            $sent = @socket_sendmsg($Control, [
               'iov' => [$head],
               'control' => [[
                  'level' => SOL_SOCKET,
                  'type' => SCM_RIGHTS,
                  'data' => array_values($Batch)
               ]]
            ], 0);
            if ($sent !== false) {
               break;
            }
            if (socket_last_error($Control) !== SOCKET_EINTR) {
               break;
            }
         } while (hrtime(true) < $batchDeadline);

         if (is_int($sent) === false || $sent < 1) {
            $ok = false;
            break;
         }

         $offset = $sent;
         while ($offset < $frameLength) {
            if (hrtime(true) >= $batchDeadline) {
               $ok = false;
               break 2;
            }
            $remaining = substr($frame, $offset);
            $written = @socket_send($Control, $remaining, strlen($remaining), 0);
            if ($written === false) {
               if (socket_last_error($Control) === SOCKET_EINTR && hrtime(true) < $batchDeadline) {
                  continue;
               }
               $ok = false;
               break 2;
            }
            if ($written === 0) {
               $ok = false;
               break 2;
            }
            $offset += $written;
         }

         $expectedAck = ($batchIndex + 1 < $totalBatches) ? 'go' : 'ok';
         $ack = '';
         while (strlen($ack) < 2) {
            if (hrtime(true) >= $batchDeadline) {
               break;
            }
            $chunk = '';
            $bytes = @socket_recv($Control, $chunk, 2 - strlen($ack), 0);
            if ($bytes === false) {
               if (socket_last_error($Control) === SOCKET_EINTR && hrtime(true) < $batchDeadline) {
                  continue;
               }
               break;
            }
            if ($bytes === 0 || is_string($chunk) === false || $chunk === '') {
               break;
            }
            $ack .= $chunk;
         }
         if ($ack !== $expectedAck) {
            $ok = false;
            break;
         }
      }
      fclose($Client);
      @unlink($path);
      @rmdir($directory);
      exit($ok ? 0 : 1);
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
         is_string($path) === false || $path === '' || strlen($path) > self::RELOAD_HANDOFF_MAX_PATH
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
      @socket_set_option($Control, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 5, 'usec' => 0]);
      @socket_set_option($Control, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 5, 'usec' => 0]);

      /** @var array<int,array{host:string,port:int}> $Relayed */
      $Relayed = [];
      /** @var null|array<string,mixed> $primary */
      $primary = null;
      /** @var array<int,string> $artifacts */
      $artifacts = [];
      $SweepArtifacts = static function () use (&$artifacts): void {
         foreach ($artifacts as $directory) {
            if (
               $directory === ''
               || str_ends_with($directory, '/')
               || is_link($directory)
               || is_dir($directory) === false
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
               $file = "{$directory}/{$entry}";
               if (is_link($file)) {
                  $safe = false;
                  break;
               }
               $files[] = $file;
            }
            if ($safe === false) {
               continue;
            }
            @chmod($directory, 0700);
            foreach ($files as $file) {
               @chmod($file, 0600);
               @unlink($file);
            }
            @rmdir($directory);
         }
         $artifacts = [];
      };
      $maxBatches = intdiv(
         self::RELOAD_HANDOFF_MAX_RESOURCES + self::RELOAD_HANDOFF_BATCH_SIZE - 1,
         self::RELOAD_HANDOFF_BATCH_SIZE
      );
      /** @var array<string,resource> $Resources */
      $Resources = [];
      $totalBatches = null;
      $batchIndex = 0;

      /**
       * Close the control channel and every received descriptor on fail-closed abort.
       *
       * @param resource $Channel
       * @param array<int|string,mixed> $Collected
       * @param array<int|string,mixed> $Extra
       */
      $Abort = static function ($Channel, array $Collected, array $Extra = []) use ($SweepArtifacts): false {
         $SweepArtifacts();
         if (is_resource($Channel)) {
            fclose($Channel);
         }
         foreach ($Collected as $Descriptor) {
            if (is_resource($Descriptor)) {
               fclose($Descriptor);
            }
         }
         foreach ($Extra as $Descriptor) {
            if (is_resource($Descriptor)) {
               fclose($Descriptor);
            }
         }

         return false;
      };

      // @@ Receive every stop-and-wait SCM_RIGHTS batch
      do {
         $batchDeadline = hrtime(true) + 5_000_000_000;
         $Message = [];
         $received = false;
         do {
            $Message = [
               'name' => [],
               'buffer_size' => 65536,
               'controllen' => socket_cmsg_space(
                  SOL_SOCKET,
                  SCM_RIGHTS,
                  self::RELOAD_HANDOFF_BATCH_SIZE
               )
            ];
            $received = @socket_recvmsg($Control, $Message, 0);
            if ($received !== false) {
               break;
            }
            if (socket_last_error($Control) !== SOCKET_EINTR) {
               break;
            }
         } while (hrtime(true) < $batchDeadline);

         // ! Always extract received descriptors before any error branch so
         //   `$Abort()` closes them on truncated or malformed envelopes.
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
            is_int($received) === false
            || $received < 1
            || ((int) ($Message['flags'] ?? 0) & (MSG_TRUNC | MSG_CTRUNC)) !== 0
         ) {
            return $Abort($Client, $Resources, $Descriptors);
         }

         $raw = implode('', array_filter(is_array($Message['iov'] ?? null) ? $Message['iov'] : [], is_string(...)));
         while (strlen($raw) < 4) {
            if (hrtime(true) >= $batchDeadline) {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $chunk = '';
            $bytes = @socket_recv($Control, $chunk, 4 - strlen($raw), 0);
            if ($bytes === false) {
               if (socket_last_error($Control) === SOCKET_EINTR && hrtime(true) < $batchDeadline) {
                  continue;
               }
               return $Abort($Client, $Resources, $Descriptors);
            }
            if ($bytes === 0 || is_string($chunk) === false || $chunk === '') {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $raw .= $chunk;
         }
         $header = unpack('Nlength', substr($raw, 0, 4));
         $expectedLength = is_array($header) ? (int) ($header['length'] ?? 0) : 0;
         if ($expectedLength < 2 || $expectedLength > 2_097_152) {
            return $Abort($Client, $Resources, $Descriptors);
         }
         $payload = substr($raw, 4);
         while (strlen($payload) < $expectedLength) {
            if (hrtime(true) >= $batchDeadline) {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $chunk = '';
            $bytes = @socket_recv($Control, $chunk, $expectedLength - strlen($payload), 0);
            if ($bytes === false) {
               if (socket_last_error($Control) === SOCKET_EINTR && hrtime(true) < $batchDeadline) {
                  continue;
               }
               return $Abort($Client, $Resources, $Descriptors);
            }
            if ($bytes === 0 || is_string($chunk) === false || $chunk === '') {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $payload .= $chunk;
         }
         if (strlen($payload) !== $expectedLength) {
            return $Abort($Client, $Resources, $Descriptors);
         }

         $decoded = json_decode($payload, true);
         $names = is_array($decoded) ? ($decoded['resources'] ?? null) : null;
         $reportedBatch = is_array($decoded) ? ($decoded['batch'] ?? null) : null;
         $reportedBatches = is_array($decoded) ? ($decoded['batches'] ?? null) : null;
         $contract = is_array($decoded) ? ($decoded['contract'] ?? null) : null;

         if ($batchIndex === 0) {
            $contract = is_array($contract) ? $contract : [];
            // ? An image up to 1.5.7 does not tell: a `user` on a process that is not root
            $demoted = is_array($decoded) ? ($decoded['demoted'] ?? isset($contract['user'])) : false;
            $this->demoted = $demoted === true && posix_getuid() !== 0;
            // ? Launcher's original signal mask handed over from reload()
            if (is_array($decoded) && isSet($decoded['mask']) && is_array($decoded['mask'])) {
               $rtMin = defined('SIGRTMIN') ? (int) constant('SIGRTMIN') : 0;
               $rtMax = defined('SIGRTMAX') ? (int) constant('SIGRTMAX') : 0;
               $Restored = [];
               foreach ($decoded['mask'] as $signal) {
                  if (
                     is_int($signal)
                     && (
                        ($signal >= 1 && $signal <= 31 && $signal !== SIGKILL && $signal !== SIGSTOP)
                        || ($rtMin > 0 && $rtMax >= $rtMin && $signal >= $rtMin && $signal <= $rtMax)
                     )
                  ) {
                     $Restored[$signal] = $signal;
                  }
               }
               self::$mask = array_values($Restored);
            }
            $served = is_array($decoded) ? ($decoded['primary'] ?? null) : null;
            if (
               is_array($served)
               && array_key_exists('secure', $served)
               && ($served['secure'] === null || is_array($served['secure']))
            ) {
               /** @var array<string,mixed> $served */
               $primary = $served;
            }
            if (is_array($decoded) && isSet($decoded['artifacts']) && is_array($decoded['artifacts'])) {
               $euid = posix_geteuid();
               $selfPid = posix_getpid();
               $selfTicks = Preflight::tick($selfPid);
               $shelves = static::shelve();
               $pattern = '/^bootgly-tls-' . $selfPid . '(?:-(\d+))?-[a-f0-9]{32}$/D';
               /** @var array<string,string> $verified */
               $verified = [];
               foreach ($decoded['artifacts'] as $candidate) {
                  if (
                     is_string($candidate) === false
                     || $candidate === ''
                     || $candidate[0] !== '/'
                     || str_ends_with($candidate, '/')
                     || str_contains($candidate, "\0")
                  ) {
                     continue;
                  }
                  $name = basename($candidate);
                  $parent = dirname($candidate);
                  if (
                     preg_match($pattern, $name, $artifactMatches) !== 1
                     || (isSet($artifactMatches[1]) && $artifactMatches[1] !== '' && $selfTicks !== null && (int) $artifactMatches[1] !== $selfTicks)
                     || $parent === '/'
                     || $candidate !== "{$parent}/{$name}"
                     || (realpath($parent) !== $parent && in_array($parent, $shelves, true) === false)
                  ) {
                     continue;
                  }
                  $st = @lstat($candidate);
                  if (
                     is_array($st) === false
                     || ((int) $st['mode'] & 0170000) !== 0040000
                     || (int) $st['uid'] !== $euid
                     || ((int) $st['mode'] & 0077) !== 0
                  ) {
                     continue;
                  }
                  $verified[$candidate] = $candidate;
               }
               $artifacts = array_values($verified);
            }
            foreach (is_array($contract['listeners'] ?? null) ? $contract['listeners'] : [] as $index => $listener) {
               $host = is_array($listener) ? ($listener['host'] ?? null) : null;
               $port = is_array($listener) ? ($listener['port'] ?? null) : null;
               if (is_int($index) === false || is_string($host) === false || is_int($port) === false) {
                  return $Abort($Client, $Resources, $Descriptors);
               }
               $Relayed[$index] = ['host' => Configs::normalize($host), 'port' => $port];
            }
            if (
               isset($Relayed[0]) === false
               || is_int($reportedBatches) === false
               || $reportedBatches < 1
               || $reportedBatches > $maxBatches
            ) {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $totalBatches = $reportedBatches;
         }

         if (
            is_array($names) === false
            || array_is_list($names) === false
            || $reportedBatch !== $batchIndex
            || $reportedBatches !== $totalBatches
            || count($names) !== count($Descriptors)
            || count($names) < 1
            || count($names) > self::RELOAD_HANDOFF_BATCH_SIZE
            || count($Resources) + count($names) > self::RELOAD_HANDOFF_MAX_RESOURCES
         ) {
            return $Abort($Client, $Resources, $Descriptors);
         }

         foreach ($names as $index => $name) {
            if (
               is_string($name) === false
               || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $name) !== 1
               || isset($Resources[$name])
               || is_resource($Descriptors[$index]) === false
            ) {
               return $Abort($Client, $Resources, $Descriptors);
            }
            $Resources[$name] = $Descriptors[$index];
         }

         $batchIndex++;
         if ($batchIndex < $totalBatches) {
            $ackSent = false;
            do {
               $ackSent = @socket_send($Control, 'go', 2, 0);
               if ($ackSent !== false || socket_last_error($Control) !== SOCKET_EINTR) {
                  break;
               }
            } while (hrtime(true) < $batchDeadline);
            if ($ackSent !== 2) {
               return $Abort($Client, $Resources);
            }
         }
      } while ($batchIndex < $totalBatches);

      /** @var array<int,array<int,resource>> $Grouped */
      $Grouped = [];
      $AllListeners = [];
      foreach ($Resources as $name => $Resource) {
         if (preg_match('/^listener\.(\d+)\.(\d+)$/D', $name, $matches) === 1) {
            $listenerIndex = (int) $matches[1];
            $workerIndex = (int) $matches[2];
            if (isset($Grouped[$listenerIndex][$workerIndex])) {
               return $Abort($Client, $Resources, $AllListeners);
            }
            $Grouped[$listenerIndex][$workerIndex] = $Resource;
            $AllListeners[] = $Resource;
            unset($Resources[$name]);
         }
         else if (preg_match('/^listener\.(\d+)$/D', $name, $matches) === 1) {
            $workerIndex = (int) $matches[1];
            if (isset($Grouped[0][$workerIndex])) {
               return $Abort($Client, $Resources, $AllListeners);
            }
            $Grouped[0][$workerIndex] = $Resource;
            $AllListeners[] = $Resource;
            unset($Resources[$name]);
         }
      }
      $StateLock = $Resources['state.lock'] ?? null;
      unset($Resources['state.lock']);
      if (is_resource($StateLock) === false) {
         return $Abort($Client, $Resources, $AllListeners);
      }

      // ? Every address of the previous image comes with its listeners
      ksort($Grouped);
      ksort($Relayed);
      if (array_keys($Grouped) !== array_keys($Relayed)) {
         return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
      }

      // ? ...each listener bound to its address, and no two on the same one
      /** @var array<int,array<int,string>> $boundByPort */
      $boundByPort = [];
      foreach ($Grouped as $position => $Group) {
         ksort($Group);
         if (array_keys($Group) !== range(0, count($Group) - 1)) {
            return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
         }
         $pinnedHost = $Relayed[$position]['host'];
         $pinnedPort = $Relayed[$position]['port'];
         $groupBound = null;
         foreach ($Group as $Listener) {
            if ($this->validate($Listener, $pinnedPort, $pinnedHost) === false) {
               return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
            }
            if ($groupBound === null) {
               $bound = self::locate($Listener);
               if ($bound === null || $bound['port'] < 1) {
                  return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
               }
               $groupBound = $bound;
               // ? Ephemeral `port: 0` & hostname listeners: pin sibling workers
               //   to worker 0's exact kernel-assigned IP and port so `$boundByPort`
               //   is authoritative for every worker in the group.
               if ($pinnedPort === 0) {
                  $pinnedPort = $bound['port'];
               }
               if (@inet_pton($pinnedHost) === false) {
                  $pinnedHost = $bound['host'];
               }
            }
         }
         if ($groupBound === null) {
            return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
         }
         // ? Cross-listener kernel endpoint collision check on reload (mirrors
         //   start()/listen()/instance() for reloaded `port: 0` & hostname endpoints).
         foreach ($boundByPort[$groupBound['port']] ?? [] as $existingHost) {
            if (Configs::collide($existingHost, $groupBound['host'])) {
               return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
            }
         }
         $boundByPort[$groupBound['port']][] = $groupBound['host'];
         $Grouped[$position] = $Group;
      }

      // @ The handoff is complete. Release the relay before anything is bound:
      //   its copies keep every former address taken, the ones that left the
      //   configuration included.
      $ackDeadline = hrtime(true) + 5_000_000_000;
      $ackSent = false;
      do {
         $ackSent = @socket_send($Control, 'ok', 2, 0);
         if ($ackSent !== false || socket_last_error($Control) !== SOCKET_EINTR) {
            break;
         }
      } while (hrtime(true) < $ackDeadline);
      if ($ackSent !== 2) {
         return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
      }
      fclose($Client);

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

      // !! Never refuse the handoff for a changed configuration: the old image
      //   has drained its workers and replaced itself, so a refusal IS the outage.
      //
      // ? Only root changes identity. Compared with the one this process has, not
      //   with the one configured before: it is said for as long as they differ.
      if (posix_getuid() !== 0) {
         // ! With no `user`, a restart in a container takes the default one
         $user = $this->user ?? ($this->demoted && Container::check() ? self::RUNTIME_USER : null);
         $account = $user === null ? false : posix_getpwnam($user);
         $team = $this->group === null || $user === null ? false : posix_getgrnam($this->group);
         $differs = $account === false
            ? $user !== null || $this->demoted
            : $account['uid'] !== posix_getuid()
               || ($this->group === null ? $account['gid'] : ($team['gid'] ?? -1)) !== posix_getgid();
         if ($differs) {
            $UID = posix_getuid();
            $GID = posix_getgid();
            $this->Logger->log(
               warning: "@\\;Reloaded with the user and group of the running server (uid {$UID}, gid {$GID}): those of the configuration take a restart.@\\;"
            );
         }
      }

      // @ Before any address is claimed, close what this configuration gives up:
      //   what the node cannot use, and every listener no address of it names.
      //   The former primary one waits: the server may have to stay on it.
      if ($this->import($Resources) === false) {
         return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
      }
      $Name = static fn (array $spec): array => [
         'host' => Configs::normalize($spec['host']),
         'port' => $spec['port']
      ];
      $Named = array_map($Name, $this->resolve());
      foreach ($Grouped as $position => $Group) {
         if ($position > 0 && in_array($Relayed[$position], $Named, true) === false) {
            foreach ($Group as $Listener) {
               fclose($Listener);
            }
            unset($Grouped[$position]);
         }
      }

      // ? A primary address that cannot be claimed leaves the server on its former
      //   one, under the lock it already holds
      $State = $this->Process->State;
      $former = $Relayed[0];
      $Former = clone $State;
      $Former->qualify((string) $former['port']);
      [$refusal, $Claimed] = $this->claim($Relayed, $Grouped, $Named);
      $claimedIndex = 0;
      if ($refusal !== '') {
         // ? The lock only names the instance: an address handed over goes on
         //   without it, and so does one bound now, unless a lock file says that
         //   another instance may have it
         $served = in_array($Named[0], $Relayed, true)
            || ($Claimed !== null && is_file($State->pidLockFile) === false);
         if ($Claimed !== null && $served === false) {
            fclose($Claimed);
            $Claimed = null;
         }
         $index = array_search($former, $Named, true);
         $claimedIndex = $this->retain($former, $index === false ? null : $index, $primary, $refusal, $served);
         if ($claimedIndex === null) {
            // ! `retain()` said why. The instance ends as a stop would end it
            $SweepArtifacts();
            if ($Former->adopt($StateLock)) {
               $this->dissolve($Former);
               $Former->clean();
            }
            exit(1);
         }
      }
      if ($Claimed !== null) {
         $this->Claimed = [$claimedIndex => $Claimed];
      }

      // ? When `retain()` kept a former TLS listener whose options still point
      //   at the previous master's private artifact directory, re-seal it into
      //   an artifact owned by this fresh image BEFORE deleting the old dirs.
      if ($artifacts !== []) {
         foreach ($this->resolve() as $listenerIndex => $spec) {
            if (is_array($spec['secure']) === false) {
               continue;
            }
            $certRef = is_string($spec['secure']['local_cert'] ?? null) ? $spec['secure']['local_cert'] : '';
            $keyRef = is_string($spec['secure']['local_pk'] ?? null) ? $spec['secure']['local_pk'] : '';
            $matchedDir = null;
            foreach ($artifacts as $artifactDir) {
               $prefixDir = "{$artifactDir}/";
               if (str_starts_with($certRef, $prefixDir) || str_starts_with($keyRef, $prefixDir)) {
                  $matchedDir = $artifactDir;
                  break;
               }
            }
            if ($matchedDir === null) {
               continue;
            }
            $sealed = $this->seal($spec['secure'], null);
            if ($sealed !== null) {
               if (isset($this->listeners[$listenerIndex])) {
                  $this->listeners[$listenerIndex]['secure'] = $sealed['secure'];
               }
               if ($listenerIndex === 0) {
                  $this->secure = $sealed['secure'];
                  $this->credential = $sealed['credential'];
               }
               $this->credentials[$listenerIndex] = $sealed['credential'];
            }
            else {
               // ? Only keep the old artifact directory when the files still
               //   exist on disk (e.g. all temp shelves became unwritable
               //   mid-reload). If the files vanished, refuse honestly instead
               //   of claiming the listener still answers over TLS.
               clearstatcache(true, $certRef);
               $keyMissing = $keyRef !== '' && is_file($keyRef) === false;
               if ($certRef === '' || is_file($certRef) === false || $keyMissing) {
                  $this->Logger->log(
                     critical: '@\;Server ended by the reload: retained TLS listener lost its credential files before re-sealing.@\;'
                  );
                  $SweepArtifacts();
                  if ($Former->adopt($StateLock)) {
                     $this->dissolve($Former);
                     $Former->clean();
                  }
                  exit(1);
               }
               $artifacts = array_values(array_diff($artifacts, [$matchedDir]));
            }
         }
      }

      // @ Take each relayed listener whose address is still served, whatever its
      //   position. The former primary one is closed when it moved, and an address
      //   that joined the configuration is bound by `listen()`.
      $Matched = [];
      foreach (array_map($Name, $this->resolve()) as $listenerIndex => $endpoint) {
         foreach ($Grouped as $position => $Group) {
            if ($Relayed[$position] === $endpoint) {
               $Matched[$listenerIndex] = $Group;
               unset($Grouped[$position]);
               break;
            }
         }
      }
      foreach ($Grouped as $Group) {
         foreach ($Group as $Listener) {
            fclose($Listener);
         }
      }

      // A reload may lower the worker count. Descriptors with no consumer
      // per listener must be closed before the fork; retaining an unused
      // SO_REUSEPORT queue in the master would black-hole incoming connections.
      $needed = max(1, $this->workers);
      /** @var array<int,resource> $FlatListeners */
      $FlatListeners = [];
      /** @var array<int,array<int,int>> $Pool */
      $Pool = [];
      foreach ($Matched as $listenerIndex => $Group) {
         foreach (array_slice($Group, $needed) as $Unused) {
            fclose($Unused);
         }

         $Pool[$listenerIndex] = [];
         foreach (array_slice($Group, 0, $needed) as $Listener) {
            if (
               $this->prepare($Listener, $listenerIndex) === false
               || $this->admit($Listener) === false
            ) {
               return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
            }
            $key = count($FlatListeners);
            $FlatListeners[$key] = $Listener;
            $Pool[$listenerIndex][] = $key;
         }
      }

      // ? The primary port names the instance. With another one, `claim()` took its
      //   lock: the former instance ends here, as a stop would end it.
      if ($former['port'] !== ($this->port ?? 0)) {
         if ($Former->adopt($StateLock)) {
            $this->dissolve($Former);
            $Former->clean();
            $Former->detach();
         }
         else {
            fclose($StateLock);
         }
      }
      else if ($State->adopt($StateLock) === false) {
         return $Abort($Client, $Resources, [$StateLock, ...$AllListeners]);
      }

      $SweepArtifacts();

      $this->Listeners = $FlatListeners;
      $this->pool = $Pool;

      return true;
   }

   /**
    * Block every catchable process signal across a reload transaction.
    *
    * @return array<int> Previous process signal mask.
    */
   private static function mask (): array
   {
      $Signals = array_values(array_diff(range(1, 31), [SIGKILL, SIGSTOP]));
      if (defined('SIGRTMIN') && defined('SIGRTMAX')) {
         /** @var int $RTMin */
         $RTMin = constant('SIGRTMIN');
         /** @var int $RTMax */
         $RTMax = constant('SIGRTMAX');
         $Signals = array_merge($Signals, range($RTMin, $RTMax));
      }
      $PreviousSignals = [];
      pcntl_sigprocmask(SIG_BLOCK, $Signals, $PreviousSignals);

      return $PreviousSignals;
   }

   /**
    * Restore a signal mask captured by `mask()`.
    *
    * @param array<int> $Signals Previous process signal mask.
    */
   private static function unmask (array $Signals): void
   {
      pcntl_sigprocmask(SIG_SETMASK, $Signals);
   }

   /**
    * Tear down an established reload relay when a pending stop cancels the
    * reload before `pcntl_exec()`.
    */
   private function cancel (): void
   {
      foreach ([
         self::RELOAD_HANDOFF_PATH,
         self::RELOAD_HANDOFF_TOKEN,
         self::RELOAD_HANDOFF_PID
      ] as $name) {
         putenv($name);
      }

      if ($this->relayPID >= 2) {
         @posix_kill($this->relayPID, SIGKILL);
         $hasErrno = function_exists('pcntl_get_last_error') && defined('PCNTL_EINTR');
         do {
            $reaped = pcntl_waitpid($this->relayPID, $status);
         } while ($reaped === -1 && $hasErrno && pcntl_get_last_error() === PCNTL_EINTR);
         $this->relayPID = 0;
      }

      if ($this->relayPath !== '') {
         @unlink($this->relayPath);
         @rmdir(dirname($this->relayPath));
         $this->relayPath = '';
      }
   }

   /**
    * Graceful hot-reload (master-only): drain every worker, then re-exec this
    * master into a fresh PHP image so the whole application — closures AND
    * autoloaded classes — is reloaded from disk. The master PID is preserved.
    *
    * In-flight work is drained first (no dropped requests), for `drainTimeout`
    * seconds at most. An HTTP or a WebSocket server closes the connections that
    * carry none (`shed()`), so they do not hold the reload; a raw TCP one, which
    * cannot tell them apart, waits for their peers or for `drainTimeout`. New
    * connections wait in the listen backlog from the moment the workers drain
    * until the fresh ones accept. Files loaded before fork reload because the
    * process image itself is replaced — unlike an in-place reboot, which PHP
    * cannot do for already-defined classes/closures. The fresh image is given
    * the options PHP was started with (`-d`, `-c`, `-n`) and reads `php.ini`
    * again.
    *
    * A stop is not lost around the reload: one queued with SIGUSR2 or arriving
    * during the worker drain ends this master via `stop()` instead of
    * re-executing; one arriving after that look stays blocked across `execve`
    * (including on PID 1) until the fresh image installs its handlers, where
    * `start()` honours it before forking workers. A second SIGUSR2 in that
    * window stays pending too and triggers another reload once the fresh image
    * is ready. Call it from plain loop context only (`revive()`).
    */
   protected function reload (): void
   {
      // ? Only the master reloads.
      if ($this->Process->level !== 'master') {
         return;
      }

      // ? Validate the captured launch command BEFORE tearing down workers, so a
      //   bad capture can never leave the service running without any worker.
      //   When a root launch used a symlink path whose parent directory is no
      //   longer traversable after demotion (EACCES = 13), fall back to the
      //   resolved target captured at startup with a warning. A missing or
      //   dangling symlink (ENOENT) refuses cleanly without mutating $argv[0].
      $entry = self::$argv[0] ?? '';
      if ($entry !== '') {
         clearstatcache(true, $entry);
      }
      if ($entry === '' || is_file($entry) === false) {
         $fallback = self::$scriptOrigin['real'] ?? '';
         if ($fallback !== '') {
            clearstatcache(true, $fallback);
         }
         if (
            $entry !== ''
            && function_exists('posix_access')
            && function_exists('posix_get_last_error')
            && defined('POSIX_F_OK')
            && posix_access($entry, POSIX_F_OK) === false
            && posix_get_last_error() === 13
            && $fallback !== ''
            && $fallback !== $entry
            && is_file($fallback)
         ) {
            $this->Logger->log(
               warning: "@\\;Reload: invoked entry script '{$entry}' is not accessible after demotion; falling back to resolved launch path '{$fallback}'.@\\;"
            );
            $entry = $fallback;
            self::$argv[0] = $fallback;
         }
         else {
            $this->Logger->log(error: "Reload aborted: entry script '{$entry}' not found.@\\;");
            return;
         }
      }

      // ? Check pending stop BEFORE starting any reload preflight.
      pcntl_signal_dispatch();
      if ($this->stopPending > 0 || $this->Process->stopping) {
         $this->halt();

         return;
      }

      $this->Logger->log(notice: '@\;Reloading (graceful re-exec)...@.;');

      // ! Prove every active sealed TLS credential can still be sealed into a
      //   temporary directory BEFORE spawning preflight, establishing the relay
      //   or draining a single worker — full or unwritable temporary directories
      //   otherwise tear down serving workers only for the fresh image to fail.
      if ($this->credential !== null || $this->credentials !== []) {
         /** @var array<string,array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}> $recoveredByDir */
         $recoveredByDir = [];
         /** @var array<string,array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}> $staleArtifacts */
         $staleArtifacts = [];
         try {
            foreach ($this->resolve() as $index => $endpoint) {
               if (
                  is_array($endpoint['secure']) === false
                  || (isSet($this->credentials[$index]) === false && ($index !== 0 || $this->credential === null))
               ) {
                  continue;
               }
               $artifact = $this->credentials[$index] ?? ($index === 0 ? $this->credential : null);
               $missing = false;
               if ($artifact !== null) {
                  foreach ($artifact['files'] as $file) {
                     clearstatcache(true, $file);
                     if (is_file($file) === false) {
                        $missing = true;
                        break;
                     }
                  }
               }
               if ($artifact !== null && $missing) {
                  // ? The private copy vanished (e.g. /tmp age cleanup). Recover
                  //   its bytes from the open descriptors once per shared
                  //   directory and install the live copy on every listener
                  //   sharing it, releasing old handles only after the loop.
                  $oldDir = $artifact['directory'];
                  if (isSet($recoveredByDir[$oldDir])) {
                     $recovered = $recoveredByDir[$oldDir];
                  }
                  else {
                     $contents = [];
                     foreach ($artifact['handles'] as $Handle) {
                        if (is_resource($Handle) === false) {
                           $contents = [];
                           break;
                        }
                        $bytes = @stream_get_contents($Handle, -1, 0);
                        if (is_string($bytes) === false || $bytes === '') {
                           $contents = [];
                           break;
                        }
                        $contents[] = $bytes;
                     }
                     $recovered = count($contents) === count($artifact['files'])
                        ? $this->place($contents[0], $contents[1] ?? null)
                        : null;
                     if ($recovered === null) {
                        $reason = $this->sealError !== ''
                           ? $this->sealError
                           : 'tried: ' . implode(', ', static::shelve()) . '; temporary directories may be full or unwritable';
                        $this->Logger->log(
                           error: "@\\;Reload aborted: could not seal the active TLS credential ({$reason}).@\\;"
                        );

                        return;
                     }
                     $recoveredByDir[$oldDir] = $recovered;
                     $staleArtifacts[$oldDir] = $artifact;
                  }
                  $recoveredSecure = $endpoint['secure'];
                  $recoveredSecure['local_cert'] = $recovered['files'][0];
                  $recoveredSecure['local_pk'] = $recovered['files'][1] ?? $recovered['files'][0];
                  if (isSet($this->listeners[$index])) {
                     $this->listeners[$index]['secure'] = $recoveredSecure;
                  }
                  if ($index === 0) {
                     $this->secure = $recoveredSecure;
                     if (isSet(self::$context)) {
                        self::$context['ssl'] = $recoveredSecure;
                     }
                     $this->credential = $recovered;
                  }
                  $this->credentials[$index] = $recovered;
                  continue;
               }
               $check = $this->seal($endpoint['secure'], null);
               if ($check === null) {
                  $reason = $this->sealError !== ''
                     ? $this->sealError
                     : 'tried: ' . implode(', ', static::shelve()) . '; temporary directories may be full or unwritable';
                  $this->Logger->log(
                     error: "@\\;Reload aborted: could not seal the active TLS credential ({$reason}).@\\;"
                  );

                  return;
               }
               $this->release($check['credential']);
            }
         }
         finally {
            if ($staleArtifacts !== []) {
               // ! If recovery aborted midway after replacing a shared artifact,
               //   upgrade any remaining listener still pointing to that old
               //   directory before releasing the stale handles.
               foreach ($this->credentials as $idx => $cred) {
                  $dir = $cred['directory'];
                  if (isSet($recoveredByDir[$dir])) {
                     $rec = $recoveredByDir[$dir];
                     $this->credentials[$idx] = $rec;
                     if (isSet($this->listeners[$idx]) && is_array($this->listeners[$idx]['secure'])) {
                        $this->listeners[$idx]['secure']['local_cert'] = $rec['files'][0];
                        $this->listeners[$idx]['secure']['local_pk'] = $rec['files'][1] ?? $rec['files'][0];
                     }
                     if ($idx === 0) {
                        $this->credential = $rec;
                        if (is_array($this->secure)) {
                           $this->secure['local_cert'] = $rec['files'][0];
                           $this->secure['local_pk'] = $rec['files'][1] ?? $rec['files'][0];
                        }
                        if (isSet(self::$context) && is_array(self::$context['ssl'] ?? null)) {
                           self::$context['ssl']['local_cert'] = $rec['files'][0];
                           self::$context['ssl']['local_pk'] = $rec['files'][1] ?? $rec['files'][0];
                        }
                     }
                  }
               }
               foreach ($staleArtifacts as $stale) {
                  $this->release($stale);
               }
            }
         }
      }

      // ! Preflight-probe the fresh image on disk (Item 24 / TCP-120 & Item 25
      //   / TCP-123) BEFORE masking signals, stopping auxiliary processes or
      //   draining workers so a syntax error, bad config or missing TLS file
      //   leaves the running server completely untouched.
      clearstatcache(true);
      $entryBefore = realpath($entry);
      $capturedFiles = $this->prove();
      if ($capturedFiles === null) {
         if ($this->stopPending > 0 || $this->Process->stopping) {
            $this->halt();
         }

         return;
      }

      // ? Detect symlink-flip drift during the preflight window itself (even
      //   when releases hardlink an unchanged entry script via `cp -al`): if
      //   `$entry` now resolves outside the proved manifest, re-prove once
      //   before draining workers.
      $provedEntry = $capturedFiles !== []
         ? array_key_first($capturedFiles)
         : (is_string($entryBefore) ? $entryBefore : null);
      clearstatcache(true);
      $currentEntry = realpath($entry);
      $entryDrifted = is_string($provedEntry) && $provedEntry !== ''
         && (
            $currentEntry === false
            || ($currentEntry !== $provedEntry && isSet($capturedFiles[$currentEntry]) === false)
         );
      if ($entryDrifted) {
         clearstatcache(true);
         $entryBefore = realpath($entry);
         $capturedFiles = $this->prove();
         if ($capturedFiles === null) {
            if ($this->stopPending > 0 || $this->Process->stopping) {
               $this->halt();
            }

            return;
         }
         $provedEntry = $capturedFiles !== []
            ? array_key_first($capturedFiles)
            : (is_string($entryBefore) ? $entryBefore : null);
      }

      // ! Hold every signal until the exec: from here a stop stays pending in
      //   the kernel, where it is looked for below. One pcntl caught earlier
      //   waits in its queue, which the exec discards: dispatched now.
      $Signals = self::mask();
      pcntl_signal_dispatch();
      if ($this->stopPending > 0 || $this->Process->stopping) {
         self::unmask($Signals);
         $this->halt();

         return;
      }

      // ! Node-specific pre-drain staging (e.g. Auto-TLS helper auth + certifier
      //   retirement). Only runs once the fresh image has passed preflight.
      if ($this->stage() === false) {
         self::unmask($Signals);

         return;
      }

      // ! Establish the authenticated descriptor relay BEFORE draining a
      //   single worker. Failure leaves the current service fully intact.
      if ($this->relay() === false) {
         $tried = implode(', ', static::shelve());
         $this->Logger->log(
            error: "@\\;Reload aborted: could not establish the listener handoff relay. Tried: {$tried}.@\\;"
         );
         self::unmask($Signals);

         return;
      }

      // ! Mark reloading so recover() does not refork the workers we drain.
      $this->Process->reloading = true;

      // @ Drain every worker gracefully via SIGUSR2 (never SIGQUIT, which
      //   core-dumps exiting workers during `zend_signal_deactivate()`), while
      //   polling pending stop signals so SIGINT ends the reload immediately
      //   and SIGTERM bounds remaining drain to `$stopTimeout`.
      $Stops = array_values(array_diff(self::RELOAD_STOPS, self::$mask));
      /** @var array<int,int> $PIDs PID => PID */
      $PIDs = [];
      foreach ($this->Process->Children->PIDs as $PID) {
         $PIDs[$PID] = $PID;
      }
      foreach ($this->Process->Children->retirees as $PID => $_) {
         $PIDs[$PID] = $PID;
      }
      foreach ($PIDs as $PID) {
         $result = pcntl_waitpid($PID, $status, WNOHANG);
         if ($result > 0 || ($result === -1 && posix_kill($PID, 0) === false)) {
            unset($PIDs[$PID]);
            $this->Process->Children->remove($PID);
         }
      }
      foreach ($PIDs as $PID) {
         @posix_kill($PID, SIGUSR2);
      }

      $deadline = (int) hrtime(true) + (self::$drainTimeout + 5) * 1_000_000_000;
      $hasWait = function_exists('pcntl_sigtimedwait');
      $Wait = array_values(array_unique([...$Stops, SIGCHLD]));
      $stopped = false;
      while ($PIDs !== []) {
         foreach ($PIDs as $PID) {
            $result = pcntl_waitpid($PID, $status, WNOHANG);
            if ($result > 0 || ($result === -1 && posix_kill($PID, 0) === false)) {
               unset($PIDs[$PID]);
               $this->Process->Children->remove($PID);
            }
         }
         if ($PIDs === []) {
            break;
         }

         $remaining = $deadline - (int) hrtime(true);
         if ($remaining <= 0) {
            break;
         }

         $slice = min(50_000_000, $remaining);
         if ($hasWait) {
            $Info = [];
            $caught = @pcntl_sigtimedwait($Wait, $Info, 0, $slice);
            if ($caught === SIGTERM && $stopped === false && $this->Mode !== Modes::Test && self::$stopTimeout > 0) {
               $stopped = true;
               $this->cancel();
               foreach ($this->Listeners as $Listener) {
                  fclose($Listener);
               }
               $this->Listeners = [];
               $this->pool = [];
               foreach ($PIDs as $PID) {
                  @posix_kill($PID, SIGTERM);
               }
               $deadline = min($deadline, (int) hrtime(true) + self::$stopTimeout * 1_000_000_000);
               $this->Logger->log(warning: 'Reload interrupted by SIGTERM; draining remaining worker(s) within stop timeout...@\;');
            }
            else if (is_int($caught) && $caught > 0 && in_array($caught, $Stops, true)) {
               $stopped = true;
               $this->cancel();
               break;
            }
         }
         else {
            usleep(max(1, intdiv($slice, 1_000)));
         }
      }

      if ($stopped) {
         if ($PIDs !== []) {
            $this->Process->Children->terminate(timeout: 2, signal: SIGINT);
         }
         $this->stop();
         self::unmask($Signals);

         return;
      }

      if ($PIDs !== []) {
         $this->Process->Children->terminate(timeout: 2, signal: SIGINT);
      }

      // ? A stop that arrived right as the last worker left is still pending:
      //   cancel the relay and stop cleanly while this master still holds the
      //   instance lock and listeners.
      $Info = [];
      $pending = $Stops !== [] && $hasWait
         ? @pcntl_sigtimedwait($Stops, $Info, 0, 1)
         : false;
      if (is_int($pending) && $pending > 0) {
         $this->cancel();
         $this->stop();
         self::unmask($Signals);

         return;
      }

      // ? Item 48 / R1-02: if any loaded file changed on disk OR the invoked
      //   entry symlink flipped to a different release while workers were
      //   draining (including hardlinked entry scripts), re-run preflight
      //   before `pcntl_exec()`. If the changed files fail preflight, cancel
      //   the relay and respawn the live workers from the current in-memory
      //   image so the server stays up.
      clearstatcache(true);
      $currentEntry = realpath($entry);
      $entryDrifted = is_string($provedEntry) && $provedEntry !== ''
         && (
            $currentEntry === false
            || ($currentEntry !== $provedEntry && isSet($capturedFiles[$currentEntry]) === false)
         );
      if (($capturedFiles !== [] && Preflight::compare($capturedFiles)) || $entryDrifted) {
         $rechecked = $this->prove(rechecking: true, stops: $Stops);
         if ($rechecked === null) {
            $this->cancel();
            if ($this->stopPending > 0 || $this->Process->stopping) {
               $this->stop();
               self::unmask($Signals);

               return;
            }

            $this->Process->reloading = false;
            foreach ($this->Beacons as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
            $this->Beacons = [];
            $this->words = [];
            $this->deaths = [];
            $this->deadlines = [];
            $this->casualties = [];
            $this->streaks = [];
            self::unmask($Signals);

            for ($slot = 0; $slot < $this->workers; $slot++) {
               $this->casualties[$slot] = 0;
            }
            $this->revive();

            return;
         }
      }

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

      // The relay is now the sole bridge across exec. Close the old master's
      // copies so no inaccessible descriptor leaks into the fresh PHP image.
      foreach ($this->Listeners as $Listener) {
         fclose($Listener);
      }
      $this->Listeners = [];
      $this->pool = [];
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

      // ! Keep master private TLS directories on disk across `pcntl_exec()` so
      //   a fallback `retain()`/`restore()` in the fresh image can still read
      //   and re-seal them (`receive()` deletes every handed-off directory in
      //   every outcome). Close only the open handles now so no FD leaks across
      //   execve, and sweep dead-worker copies left by timed-out drains.
      foreach ($this->credentials as &$Entry) {
         foreach ($Entry['handles'] as $Handle) {
            if (is_resource($Handle)) {
               fclose($Handle);
            }
         }
         $Entry['handles'] = [];
      }
      unset($Entry);
      $this->sweep();

      // Node resources not relayed to the fresh image may themselves survive
      // pcntl_exec. Release only this old master's descriptor copies after the
      // relay and drained children have made the handoff irreversible.
      $this->unload();

      // @ Restore the launch directory (a daemon may have chdir'd to /), then
      //   replace this process image with a fresh one. pcntl_exec keeps the PID.
      if (self::$directory !== '') {
         @chdir(self::$directory);
      }
      // @ A SIGUSR2 that arrived before execve is already satisfied by the
      //   fresh image about to load from disk; one arriving after stays
      //   pending in the kernel until the fresh master installs its handlers.
      if (function_exists('pcntl_sigtimedwait')) {
         $Info = [];
         @pcntl_sigtimedwait([SIGUSR2], $Info, 0, 1);
      }
      // ! Keep SIGUSR2 and the stop signals blocked across execve, on top of
      //   the launcher's own mask: until the fresh master installs its handlers
      //   in start(), SIGUSR2 would otherwise kill the process by SIG_DFL and a
      //   stop sent to a PID 1 master would be discarded by the kernel. Only
      //   these signals stay held so anything booted before start() does not
      //   inherit an all-blocked mask; the launcher's mask travels in the relay
      //   envelope and is restored once handlers are installed.
      $hold = array_values(array_unique([...self::$mask, ...self::RELOAD_HOLD]));
      pcntl_sigprocmask(SIG_SETMASK, $hold);
      // ! The exec is a handoff — the fresh image re-runs boot() and
      //   re-announces `Project.Boot`; no Shutdown belongs here (and the
      //   failure exit below must not announce one either)
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }
      // ! With the options of the launch in front: only `php.ini` is read again
      $environment = getenv();
      unset($environment[self::PREFLIGHT_STATE]);
      Preflight::replace(self::$binary, self::$options, self::$argv, $environment, $entry, self::$scriptOrigin);

      // ? exec only returns on failure — workers are already gone. The relay
      //   owns the transferred lock at this point, so this detached process is
      //   deliberately unauthorized to tombstone the published topology.
      $this->Logger->log(error: 'Reload failed: could not re-exec the master.@\;');
      exit(1);
   }

   public function __destruct ()
   {
      // ! Never send `LOCK_UN` from a destructor: a forked helper child (such
      //   as `HTTP_Server_CLI::booting()`'s upload-sweep child) inherits the
      //   master's `flock()` Open File Description and would drop the master's
      //   reservation lock on exit before `listen()` binds. Closing the FD via
      //   `fclose()` releases the kernel lock automatically when the last
      //   holder exits.
      $this->unlock(release: false);
      foreach ($this->Listeners as $Listener) {
         is_resource($Listener) && fclose($Listener);
      }
      $this->Listeners = [];
      $this->pool = [];

      $this->vacate();

      // @ Reset Opcache?
      /*
      if (function_exists('opcache_reset') && $this->Process->level === 'master') {
         opcache_reset();
      }
      */
   }
}
