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


use const AF_INET;
use const AF_INET6;
use const BOOTGLY_ENVIRONMENT;
use const IPPROTO_IPV6;
use const IPV6_V6ONLY;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const PHP_BINARY;
use const PHP_SAPI;
use const SIG_BLOCK;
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
use const SIGUSR1;
use const SIGUSR2;
use const SO_REUSEPORT;
use const SOCK_DGRAM;
use const SOCKET_EADDRINUSE;
use const SOL_SOCKET;
use const SOL_UDP;
use const STDERR;
use const STDIN;
use const STDOUT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SOCK_STREAM;
use const WNOHANG;
use function array_diff;
use function array_key_first;
use function array_merge;
use function array_pop;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function chdir;
use function clearstatcache;
use function constant;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function file;
use function flock;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function get_included_files;
use function getcwd;
use function getenv;
use function hrtime;
use function implode;
use function in_array;
use function inet_pton;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_resource;
use function is_string;
use function max;
use function method_exists;
use function microtime;
use function min;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_sigprocmask;
use function pcntl_sigtimedwait;
use function pcntl_strerror;
use function pcntl_waitpid;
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
use function range;
use function realpath;
use function register_shutdown_function;
use function rtrim;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_export_stream;
use function socket_last_error;
use function socket_set_option;
use function socket_strerror;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_isatty;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function time;
use function usleep;
use ArgumentCountError;
use BackedEnum;
use Closure;
use Exception;
use InvalidArgumentException;
use LogicException;
use ReflectionProperty;
use RuntimeException;
use Socket;
use stdClass;
use Throwable;
use WeakMap;

use const Bootgly\CLI;
use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\ABI\Debugging\Shutdown;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metric;
use Bootgly\ACI\Observability\Probes\Lag;
use Bootgly\ACI\Observability\Probes\Transport;
use Bootgly\ACI\Process;
use Bootgly\ACI\Process\Interpreter;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Endpoints\Server\Status;
use Bootgly\API\Environment;
use Bootgly\API\Environment\Container;
use Bootgly\API\Environments;
use Bootgly\API\Projects;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Configurable;
use Bootgly\WPI\Endpoints\Demotable;
use Bootgly\WPI\Endpoints\Servers;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Reporter;
use Bootgly\WPI\Event;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Commands;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Connections\Connection\Lease;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Router;


class UDP_Server_CLI implements Servers
{
   use Configurable;
   use Demotable;

   // # Configs
   /** The Configs carrying the socket — host, port and workers. */
   protected const string TRANSPORT = Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [Configs::class];
   // A slot whose workers die before entering their event loop REVIVE_BURST
   // times in a row is a crash loop (a boot that always fails): it is
   // reforked after REVIVE_DELAY, doubled per further death, capped at
   // REVIVE_CAP — not once per boot time. Delays in nanoseconds.
   private const int REVIVE_BURST = 3;
   private const int REVIVE_DELAY = 500_000_000;
   private const int REVIVE_CAP = 5_000_000_000;
   // The marker a reload hands the fresh image: `<master PID>:<launcher mask>[:<served endpoint>]`,
   // which `pcntl_exec()` preserves — a fresh launch never carries it.
   private const string RELOAD = 'BOOTGLY_UDP_RELOAD';
   // Currently served UDP endpoint (`IPv4:port` or `[IPv6]:port`) passed to a
   // reload preflight child so endorse() probes a changed target exclusively
   // without colliding with the live server's own socket.
   private const string PREFLIGHT_TARGET = 'BOOTGLY_PREFLIGHT_UDP_TARGET';
   // Stop signals drained before execve and checked before forking on reload.
   private const array RELOAD_STOPS = [SIGHUP, SIGINT, SIGQUIT, SIGTERM];
   // Signals kept blocked across execve until the fresh master installs its
   // handlers: stops (including on PID 1) and a second SIGUSR2 stay pending in
   // the kernel instead of hitting SIG_DFL or being discarded by PID 1.
   private const array RELOAD_HOLD = [SIGHUP, SIGINT, SIGQUIT, SIGTERM, SIGUSR2];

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
   protected int $workers = 0;
   protected null|string $user = null;
   protected null|string $group = null;

   // # SAPI
   public static null|string $Application = null;
   public static null|Decoder $Decoder = null;
   public static null|Encoder $Encoder = null;
   /** @var array<string,true> */
   protected array $Events = [];
   // # Collectors — set by the Configs (`collectors`). On, each worker
   //   registers the transport and loop-lag probes on the observability
   //   registry when it boots (`observe()`); off, nothing is built.
   public static bool $collectors = false;
   // # Reload — maximum time (seconds) the master waits for the reload
   //   preflight child to boot the new image up to `start()`.
   //   The running master's value applies during a reload, so raising it
   //   requires a stop/start once before later reloads use the new budget.
   public static int $preflightTimeout = Preflight::DEFAULT_TIMEOUT;

   // * Metadata
   // !
   /** @var resource */
   protected $Socket;
   /** @var null|WeakMap<Metric,true> The instruments this process's probes registered — removed from the registry when a later boot arms its own. */
   private static null|WeakMap $Probed = null;
   /** @var null|WeakMap<Repeating,Lag> The loop-lag probe armed on each loop — cancelled when a later boot arms its own there. */
   private static null|WeakMap $Lags = null;

   public static Events & Loops & Scheduler $Event;

   protected Commands $Commands;
   protected final Process $Process;

   // # State
   protected int $started = 0;
   protected bool $daemonized = false;
   /** @var array<int,resource> */
   protected array $daemonStreams = [];
   /** @var resource|null Launcher readiness channel, daemon child only. */
   protected $daemonReady = null;
   /** The re-admission retry a refused `resume()` armed (its deferred timer id), or null. */
   private null|int $retry = null;
   /** @var array<int,int> Worker index reaped by the SIGCHLD dispatch (or reap()) => hrtime (ns) from which revive() may refork it. */
   private array $casualties = [];
   /** @var array<int,resource> Worker index => master end of the pair its current worker writes one byte to on entering its event loop. */
   private array $Beacons = [];
   /** @var resource|null A worker's own end of its beacon pair, until it enters its event loop. */
   private $Beacon = null;
   /** @var array<int,int> Worker index => consecutive worker deaths before the event loop. */
   private array $streaks = [];
   /** Consecutive `pcntl_fork()` refusals in revive(); 0 once a fork succeeds. */
   private int $refusals = 0;
   /** Whether the persisted process state lags behind: a supervision save failed (`publish()`), and each turn retries it. */
   private bool $stale = false;
   /** Whether the initial process state was published at least once: lets a start on a full disk retry until space frees up without resurrecting a tombstone after `clean()`. */
   private bool $published = false;
   // # Reload — launch command captured at start(), replayed by reload() via
   //   pcntl_exec so the master re-execs into a fresh image (same PID). UDP is
   //   connectionless, so reload has no in-flight connections to drain.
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
   /** @var array<int> The signal mask the launcher held: every worker — forked, revived or reloaded — serves under it. */
   protected static array $mask = [];
   /** Whether a SIGUSR2 asked for a reload that revive() has yet to run. */
   private bool $reloadPending = false;
   /** Whether a reload preflight check is currently in flight (guards against re-entrant reload in revive()). */
   private bool $proving = false;
   /** Pending stop recorded while preflight is in flight so Preflight::prove() cleans up before stop(). */
   private bool $stopPending = false;
   // # Socket
   protected null|string $socket;
   /**
    * The address the host resolved to once at start — [family, IP literal,
    * port] — that the exclusive probe and every worker bind.
    *
    * @var array{0:int,1:string,2:int}|array{}
    */
   private array $address = [];
   /**
    * The effective options of every worker socket: SO_REUSEPORT, and
    * IPV6_V6ONLY off on IPv6. SO_REUSEADDR is never set.
    *
    * @var array<array<bool|int|string>|string>
    */
   public static array $context;
   // # Status
   protected final Status $Status = Status::Booting;
   /** Re-entrant Configs application guard. */
   private bool $configuring = false;

   // /
   protected final Connections $Connections;


   /** @param Modes $Mode Runtime mode. */
   public function __construct (Modes $Mode = Modes::Monitor)
   {
      if (PHP_SAPI !== 'cli') {
         return;
      }

      // $domain
      $this->socket = 'udp://';
      $this->host = null;
      $this->port = null;
      // $workers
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
      $this->Logger = new Logger(channel: 'UDP.Server.CLI', global: true);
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

         $Process->Signals->send(SIGINT, master: false, children: true);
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
      }

      return null;
   }

   /**
    * Block every catchable process signal across one lifecycle transaction.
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
      if (pcntl_sigprocmask(SIG_BLOCK, $Signals, $PreviousSignals) === false) {
         throw new RuntimeException('Could not block signals for UDP lifecycle transaction.');
      }

      return $PreviousSignals;
   }

   /**
    * Restore the exact signal mask captured by mask().
    *
    * @param array<int> $Signals Previous process signal mask.
    */
   private static function unmask (array $Signals): void
   {
      if (pcntl_sigprocmask(SIG_SETMASK, $Signals) === false) {
         throw new RuntimeException('Could not restore signals after UDP lifecycle transaction.');
      }
   }

   /**
    * Parse a comma-separated signal mask handed across `reload()`.
    *
    * @return array<int>
    */
   private static function parse (string $encoded): array
   {
      if ($encoded === '') {
         return [];
      }

      $rtMin = defined('SIGRTMIN') ? (int) constant('SIGRTMIN') : 0;
      $rtMax = defined('SIGRTMAX') ? (int) constant('SIGRTMAX') : 0;
      $Signals = [];
      foreach (explode(',', $encoded) as $part) {
         if (preg_match('/^[1-9][0-9]*$/D', $part) !== 1) {
            continue;
         }
         $signal = (int) $part;
         if (
            ($signal >= 1 && $signal <= 31 && $signal !== SIGKILL && $signal !== SIGSTOP)
            || ($rtMin > 0 && $rtMax >= $rtMin && $signal >= $rtMin && $signal <= $rtMax)
         ) {
            $Signals[$signal] = $signal;
         }
      }

      return array_values($Signals);
   }
   /**
    * Configure the UDP Server.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new UDP_Server_CLI\Configs(host: '0.0.0.0', port: 8080, workers: 4))`.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @throws ArgumentCountError When no Configs ever carried the transport.
    * @throws InvalidArgumentException On a repeated or unsupported Configs.
    *
    * @return self The UDP Server instance, for chaining.
    */
   public function configure (Configuring ...$Configs): self
   {
      if ($this->configuring) {
         throw new RuntimeException('UDP server configuration is already active.');
      }
      $PreviousSignals = self::mask();
      $this->configuring = true;
      $Configuration = new stdClass;
      $ManagerSnapshot = null;
      $Connections = null;
      try {
         $StatusProperty = new ReflectionProperty(self::class, 'Status');
         $TransportedProperty = new ReflectionProperty(self::class, 'transported');
         if (
            $StatusProperty->isInitialized($this) === false
            || $TransportedProperty->isInitialized($this) === false
         ) {
            throw new RuntimeException('UDP server configuration state is unavailable.');
         }
         $Status = $StatusProperty->getRawValue($this);
         if (in_array($Status, [Status::Booting, Status::Configuring], true) === false) {
            $this->Logger->log(
               error: '@\\;configure() rejected: the server already crossed its pre-start boundary — use reload() to reconfigure.@\\;'
            );

            return $this;
         }

         $ConnectionsProperty = new ReflectionProperty(self::class, 'Connections');
         $ProcessProperty = new ReflectionProperty(self::class, 'Process');
         if ($ConnectionsProperty->isInitialized($this) === false) {
            throw new RuntimeException('UDP server admission manager is unavailable.');
         }
         if ($ProcessProperty->isInitialized($this) === false) {
            throw new RuntimeException('UDP server process state is unavailable.');
         }
         $Connections = $ConnectionsProperty->getRawValue($this);
         $Process = $ProcessProperty->getRawValue($this);
         $StoppingProperty = new ReflectionProperty(Process::class, 'stopping');
         $ReloadingProperty = new ReflectionProperty(Process::class, 'reloading');
         if ($Connections instanceof Connections === false) {
            throw new RuntimeException('UDP server admission manager is unavailable.');
         }
         if (
            $Process instanceof Process === false
            || $StoppingProperty->getRawValue($Process)
            || $ReloadingProperty->getRawValue($Process)
         ) {
            throw new RuntimeException('UDP server process already crossed its configuration boundary.');
         }

         $Properties = [];
         $previous = [];
         foreach (['host', 'port', 'workers', 'user', 'group'] as $name) {
            $Property = new ReflectionProperty(self::class, $name);
            if ($Property->isInitialized($this) === false) {
               throw new RuntimeException('UDP server transport state is unavailable.');
            }
            $Properties[$name] = $Property;
            $previous[$name] = $Property->getRawValue($this);
         }
         $transported = $TransportedProperty->getRawValue($this);

         $Begin = Closure::bind(
            static function (
               Connections $Connections,
               UDP_Server_CLI $Node,
               object $Configuration,
            ): array {
               if (
                  Connections::$Configuration !== null
                  || Connections::$Starting !== null
                  || Connections::$committing
                  || Connections::$Construction !== null
                  || Connections::$admissionDepth > 0
                  || Connections::$withdrawalDepth > 0
                  || Connections::$Peers !== []
                  || Lease::guard()
               ) {
                  throw new RuntimeException(
                     'UDP peer admission policy cannot change during active lifecycle work.'
                  );
               }
               if ($Connections->authorize() === false) {
                  throw new RuntimeException('UDP admission manager is no longer current.');
               }
               $ServerProperty = new ReflectionProperty(Connections::class, 'Server');
               $RouterProperty = new ReflectionProperty(Connections::class, 'Router');
               if (
                  $ServerProperty->isInitialized($Connections) === false
                  || $RouterProperty->isInitialized($Connections) === false
                  || $ServerProperty->getRawValue($Connections) !== $Node
               ) {
                  throw new RuntimeException('UDP admission manager graph is incomplete.');
               }

               $Snapshot = [
                  'peerCeiling' => $Connections->peerCeiling,
                  'IPCeiling' => $Connections->IPCeiling,
                  'idleTimeout' => $Connections->idleTimeout,
                  'datagramBatch' => $Connections->datagramBatch,
                  'Router' => $RouterProperty->getRawValue($Connections),
                  'configured' => $Connections->configured,
               ];
               Connections::$Configuration = $Configuration;
               $Connections->configured = false;

               return $Snapshot;
            },
            null,
            Connections::class,
         );
         $ManagerSnapshot = $Begin($Connections, $this, $Configuration);

         // @ One Configs per concern — the whole set is validated, then applied.
         try {
            $this->apply($Configs);
            if (
               $StatusProperty->getRawValue($this) !== $Status
               || $StoppingProperty->getRawValue($Process) // @phpstan-ignore booleanOr.rightAlwaysFalse
               || $ReloadingProperty->getRawValue($Process) // @phpstan-ignore booleanOr.rightAlwaysFalse
            ) {
               throw new RuntimeException('UDP server configuration was cancelled by lifecycle work.');
            }
            $StatusProperty->setRawValue($this, Status::Configuring);
            $Commit = Closure::bind(
               static function (
                  Connections $Connections,
                  object $Configuration,
               ): void {
                  if (
                     Connections::$Configuration !== $Configuration
                     || $Connections->authorize() === false
                  ) {
                     throw new RuntimeException(
                        'UDP admission manager changed before configuration commit.'
                     );
                  }
                  $Connections->configured = true;
               },
               null,
               Connections::class,
            );
            $Commit($Connections, $Configuration);
         }
         catch (Throwable $Throwable) {
            foreach ($Properties as $name => $Property) {
               $Property->setRawValue($this, $previous[$name]);
            }
            $TransportedProperty->setRawValue($this, $transported);
            if (
               $StoppingProperty->getRawValue($Process) === false
               && $ReloadingProperty->getRawValue($Process) === false
            ) {
               $StatusProperty->setRawValue($this, $Status);
            }
            $Rollback = Closure::bind(
               static function (
                  Connections $Connections,
                  object $Configuration,
                  array $Snapshot,
               ): void {
                  if (
                     Connections::$Configuration !== $Configuration
                     || $Connections->authorize() === false
                  ) {
                     $Connections->configured = false;
                     return;
                  }
                  $RouterProperty = new ReflectionProperty(Connections::class, 'Router');
                  $Connections->peerCeiling = $Snapshot['peerCeiling'];
                  $Connections->IPCeiling = $Snapshot['IPCeiling'];
                  $Connections->idleTimeout = $Snapshot['idleTimeout'];
                  $Connections->datagramBatch = $Snapshot['datagramBatch'];
                  $RouterProperty->setRawValue($Connections, $Snapshot['Router']);
                  // ! Publish readiness last: an interrupted rollback remains
                  //   fail-closed even when some raw values were restored.
                  $Connections->configured = $Snapshot['configured'];
               },
               null,
               Connections::class,
            );
            $Rollback($Connections, $Configuration, $ManagerSnapshot);

            throw $Throwable;
         }

         // :
         return $this;
      }
      finally {
         try {
            $this->configuring = false;
            $End = Closure::bind(
               static function (object $Configuration): void {
                  if (Connections::$Configuration === $Configuration) {
                     Connections::$Configuration = null;
                  }
               },
               null,
               Connections::class,
            );
            $End($Configuration);
         }
         finally {
            self::unmask($PreviousSignals);
         }
      }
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

         $Configure = Closure::bind(
            static function (
               UDP_Server_CLI $Node,
               Connections $Connections,
               Configs $Config,
            ): void {
               if (
                  Connections::$Configuration === null
                  || Connections::$committing
               ) {
                  throw new RuntimeException(
                     'UDP peer admission policy configuration is not active.'
                  );
               }
               if (
                  $Connections->authorize() === false
                  || Connections::$Construction !== null
                  || Connections::$admissionDepth > 0
                  || Connections::$withdrawalDepth > 0
                  || Connections::$Peers !== []
                  || Lease::guard()
               ) {
                  throw new RuntimeException(
                     'UDP peer admission policy cannot change during active lifecycle work.'
                  );
               }

               $ServerProperty = new ReflectionProperty(Connections::class, 'Server');
               $RouterProperty = new ReflectionProperty(Connections::class, 'Router');
               if (
                  $ServerProperty->isInitialized($Connections) === false
                  || $RouterProperty->isInitialized($Connections) === false
               ) {
                  throw new RuntimeException('UDP admission manager graph is incomplete.');
               }
               $Server = $ServerProperty->getRawValue($Connections);
               if ($Server !== $Node) {
                  throw new RuntimeException('UDP admission manager belongs to another server.');
               }
               $Read = Closure::bind(
                  static function (Configs $Config): array {
                     self::validate(
                        $Config->maxConnections,
                        $Config->maxConnectionsPerIP,
                        $Config->connectionIdleTimeout,
                        $Config->maxDatagramsPerTick,
                     );

                     return [
                        'host' => $Config->host,
                        'port' => $Config->port,
                        'workers' => $Config->workers,
                        // ? Root with no identity configured, inside a container,
                        //   takes the runtime account the kit image ships — the same
                        //   default as TCP
                        'user' => $Config->user ?? (
                           Container::check() === true && posix_getuid() === 0 && posix_getpwnam(Servers::RUNTIME_USER) !== false
                              ? Servers::RUNTIME_USER
                              : null
                        ),
                        'group' => $Config->group,
                        'maxConnections' => $Config->maxConnections,
                        'maxConnectionsPerIP' => $Config->maxConnectionsPerIP,
                        'connectionIdleTimeout' => $Config->connectionIdleTimeout,
                        'maxDatagramsPerTick' => $Config->maxDatagramsPerTick,
                     ];
                  },
                  null,
                  Configs::class,
               );
               $values = $Read($Config);
               $Router = new Router(
                  $Server,
                  $Connections,
                  $values['maxDatagramsPerTick'],
               );
               $Properties = [];
               foreach (['host', 'port', 'workers', 'user', 'group'] as $name) {
                  $Properties[$name] = new ReflectionProperty(
                     UDP_Server_CLI::class,
                     $name,
                  );
               }

               foreach ($Properties as $name => $Property) {
                  $Property->setRawValue($Node, $values[$name]);
               }
               $Connections->peerCeiling = $values['maxConnections'];
               $Connections->IPCeiling = $values['maxConnectionsPerIP'];
               $Connections->idleTimeout = $values['connectionIdleTimeout'];
               $Connections->datagramBatch = $values['maxDatagramsPerTick'];
               $RouterProperty->setRawValue($Connections, $Router);
            },
            null,
            Connections::class,
         );
         $ConnectionsProperty = new ReflectionProperty(self::class, 'Connections');
         if ($ConnectionsProperty->isInitialized($this) === false) {
            throw new RuntimeException('UDP server admission manager is unavailable.');
         }
         $Connections = $ConnectionsProperty->getRawValue($this);
         if ($Connections instanceof Connections === false) {
            throw new RuntimeException('UDP server admission manager is unavailable.');
         }
         $Configure($this, $Connections, $Config);
         // @ Collectors — assigned whole, so a later server never inherits it
         self::$collectors = $Config->collectors;

         // ! The runtime identity is known from here on: install the log
         //   sinks — or withhold them from root — before any record
         $this->store();
         // ! A demotion nobody configured is said, never assumed
         if ($Config->user === null && $this->user === Servers::RUNTIME_USER) {
            $this->Logger->log(notice: 'Runtime identity defaulted to "' . Servers::RUNTIME_USER . '": root launch with no user configured.@.;');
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
    * Register an event handler for the UDP Server.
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
      if ($Event instanceof UDP_Server_CLI\Events === false) {
         throw new InvalidArgumentException('Invalid UDP Server event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }

      $this->Events[$Event->value] = true;

      // @
      // on Datagram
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
            $lines = @file($this->Process->State->commandFile);

            if ($lines) {
               $line = $lines[count($lines) - 1];

               [$command, $context] = explode(':', rtrim($line));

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
         // @ stop()
         case SIGHUP:  // 1
         case SIGINT:  // 2 (CTRL + C)
         case SIGQUIT: // 3
         case SIGTERM: // 15
            if ($this->proving && $this->Process->level === 'master') {
               $this->stopPending = true;
               break;
            }
            $this->stop();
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
         // @ reload() — master-only: graceful re-exec (replace the master image so
         //   all code reloads, same PID). UDP is connectionless, so there is no
         //   in-flight drain; workers are stopped and the master re-execs.
         case SIGUSR2: // 12
            if ($this->Process->level === 'master') {
               // ! Never re-exec inside this dispatch: pcntl holds the signals
               //   queued behind this one until it returns, and the exec
               //   discards them — a stop among them would be lost. The
               //   master loops reload from plain loop context via revive().
               $this->reloadPending = true;
            }
            break;

         // @ recover()
         case SIGCHLD: // 17
            if ($this->Process->level === 'master') {
               while ($dead = $this->Process->recover()) {
                  [$deadIndex, $deadPID] = $dead;

                  // ! Never fork inside this dispatch: pcntl flags its
                  //   dispatcher busy while a user handler runs, and a child
                  //   forked in that window inherits the flag and the block
                  //   mask — its own signal handlers and timers would never
                  //   fire again. The master loops refork from plain loop
                  //   context via revive().
                  $this->schedule($deadIndex, $deadPID);
               }
            }
            break;

         // ! \Connection
         // ? @info
         // @ $connections
         case SIGIOT:  // 6
            CLI->Commands->find('connections', From: $this)?->run();
            break;
         // @ $stats
         case SIGIO:   // 29
            CLI->Commands->find('stats', From: $this)?->run();
            break;
      }
   }

   /** Check that this server still owns one coherent admission/event graph. */
   private function check (null|object $Starting = null): bool
   {
      try {
         $StatusProperty = new ReflectionProperty(self::class, 'Status');
         $TransportedProperty = new ReflectionProperty(self::class, 'transported');
         $ConfiguringProperty = new ReflectionProperty(self::class, 'configuring');
         $ConnectionsProperty = new ReflectionProperty(self::class, 'Connections');
         $ProcessProperty = new ReflectionProperty(self::class, 'Process');
         if (
            $StatusProperty->isInitialized($this) === false
            || $TransportedProperty->isInitialized($this) === false
            || $ConfiguringProperty->isInitialized($this) === false
            || $ConnectionsProperty->isInitialized($this) === false
            || $ProcessProperty->isInitialized($this) === false
            || $StatusProperty->getRawValue($this) !== (
               $Starting === null ? Status::Configuring : Status::Starting
            )
            || $TransportedProperty->getRawValue($this) !== true
            || $ConfiguringProperty->getRawValue($this) !== false
            || isSet(static::$Event) === false
            || static::$Event instanceof Select === false
         ) {
            return false;
         }
         $Connections = $ConnectionsProperty->getRawValue($this);
         $Process = $ProcessProperty->getRawValue($this);
         if (
            $Connections instanceof Connections === false
            || $Process instanceof Process === false
            || $Process->stopping
            || $Process->reloading
         ) {
            return false;
         }
         $Check = Closure::bind(
            static function (
               UDP_Server_CLI $Server,
               Connections $Connections,
               Select $Event,
               null|object $Starting,
            ): bool {
               if (
                  Connections::$Configuration !== null
                  || Connections::$committing
                  || (
                     $Starting !== null
                     && Connections::$Starting !== $Starting
                  )
                  || $Connections->configured === false
                  || $Connections->authorize() === false
               ) {
                  return false;
               }

               $ServerProperty = new ReflectionProperty(Connections::class, 'Server');
               $RouterProperty = new ReflectionProperty(Connections::class, 'Router');
               if (
                  $ServerProperty->isInitialized($Connections) === false
                  || $RouterProperty->isInitialized($Connections) === false
               ) {
                  return false;
               }
               $Router = $RouterProperty->getRawValue($Connections);
               if (
                  $ServerProperty->getRawValue($Connections) !== $Server
                  || $Router instanceof Router === false
               ) {
                  return false;
               }
               $RouterServer = new ReflectionProperty(Router::class, 'Server');
               $RouterConnections = new ReflectionProperty(Router::class, 'Connections');
               $EventConnections = new ReflectionProperty(Select::class, 'Connections');
               if (
                  $RouterServer->isInitialized($Router) === false
                  || $RouterConnections->isInitialized($Router) === false
                  || $EventConnections->isInitialized($Event) === false
               ) {
                  return false;
               }

               return $RouterServer->getRawValue($Router) === $Server
                  && $RouterConnections->getRawValue($Router) === $Connections
                  && $EventConnections->getRawValue($Event) === $Connections;
            },
            null,
            Connections::class,
         );

         return $Check($this, $Connections, static::$Event, $Starting);
      }
      catch (Throwable) {
         return false;
      }
   }

   /** Revalidate the claimed graph and cancellable process state before launch work. */
   private function launch (object $Starting): bool
   {
      if ($this->check($Starting) === false) {
         return false;
      }

      try {
         $ProcessProperty = new ReflectionProperty(self::class, 'Process');
         if ($ProcessProperty->isInitialized($this) === false) {
            return false;
         }
         $Process = $ProcessProperty->getRawValue($this);

         return $Process instanceof Process
            && $Process->stopping === false
            && $Process->reloading === false
            && $Process->Children->PIDs === [];
      }
      catch (Throwable) {
         return false;
      }
   }

   public function start (): bool
   {
      // ? Reload preflight probe (Item 44): if booted by a live master to
      //   verify the fresh image, complete the read-only check and terminate
      //   before touching storage, locks, ports, or shutdown hooks.
      $this->endorse();

      // ! The log sinks first — installed, or on a root launch withheld — so
      //   not one record start() writes is ever written as root
      $this->store(starting: true);

      $PreviousSignals = self::mask();
      $Starting = new stdClass;
      $Claimed = false;
      $Transitioned = false;
      $Launched = false;
      $Masked = true;
      $Release = Closure::bind(
         static function (object $Starting): void {
            if (Connections::$Starting === $Starting) {
               Connections::$Starting = null;
            }
         },
         null,
         Connections::class,
      );
      try {
         $ConnectionsProperty = new ReflectionProperty(self::class, 'Connections');
         if ($ConnectionsProperty->isInitialized($this) === false) {
            return false;
         }
         $Connections = $ConnectionsProperty->getRawValue($this);
         if ($Connections instanceof Connections === false) {
            return false;
         }
         $Claim = Closure::bind(
            static function (
               Connections $Connections,
               object $Starting,
            ): bool {
               if (
                  Connections::$Starting !== null
                  || Connections::$Configuration !== null
                  || Connections::$committing
                  || Connections::$Construction !== null
                  || Connections::$admissionDepth > 0
                  || Connections::$withdrawalDepth > 0
                  || Lease::guard()
                  || $Connections->authorize() === false
               ) {
                  return false;
               }
               Connections::$Starting = $Starting;

               return true;
            },
            null,
            Connections::class,
         );
         if ($Claim($Connections, $Starting) === false) {
            return false;
         }
         $Claimed = true;
         if ($this->check() === false) {
            $this->Logger->log(
               error: '@\\;start() rejected: this server no longer owns the current UDP admission manager and event graph.@\\;'
            );

            return false;
         }
         $StatusProperty = new ReflectionProperty(self::class, 'Status');
         $StatusProperty->setRawValue($this, Status::Starting);
         $Transitioned = true;
         if ($this->launch($Starting) === false) {
            $StatusProperty->setRawValue($this, Status::Configuring);
            $Transitioned = false;

            return false;
         }

      // ? Drop to the compact message line unless output is fully muted
      if (Display::$segments !== Display::NONE) {
         Display::show(Display::MESSAGE);
      }

      $this->Logger->log(notice: '@\;Starting Server...');
      if ($this->launch($Starting) === false) { // @phpstan-ignore identical.alwaysFalse
         return false;
      }

      // @ Log what the server catches and survives — the `exceptions` channel.
      //   Before the fork, so every worker inherits it; Test mode skips it to
      //   keep spec output byte-stable
      if ($this->Mode !== Modes::Test) {
         Reporter::register();
      }

      // @ Boot Server API
      if (self::$Application) {
         self::$Application::boot(Environments::fetch(BOOTGLY_ENVIRONMENT));
      }
      else if (isSet(SAPI::$Handler) === false) {
         $this->Logger->log(error: '@\;No handler defined. Call on(Events::DatagramReceive, ...) before start().@\;');
         exit(1);
      }
      if ($this->launch($Starting) === false) { // @phpstan-ignore identical.alwaysFalse
         return false;
      }

      // ! A reload hands the fresh image its PID, the launcher's own signal
      //   mask, and the previously served UDP endpoint (`<pid>:<mask>[:<endpoint>]`):
      //   cleared at once, so no worker and no later image ever inherits it.
      //   Parsed BEFORE locate() so a verified reload handoff preserves a
      //   symlinked argv[0] even if the symlink already flipped to a newer
      //   release while this image booted.
      $marker = getenv(self::RELOAD);
      putenv(self::RELOAD);
      $reloaded = false;
      $previousAddress = null;
      if (is_string($marker) && $marker !== '') {
         $parts = explode(':', $marker, 3);
         if (
            preg_match('/^[1-9][0-9]*$/D', $parts[0]) === 1
            && (int) $parts[0] === posix_getpid()
         ) {
            $reloaded = true;
            if (isSet($parts[1])) {
               $PreviousSignals = self::parse($parts[1]);
            }
            if (isSet($parts[2]) && $parts[2] !== '') {
               $previousAddress = self::decode($parts[2]);
            }
         }
      }

      // ! Clear any preflight-only target hint so no live server, worker, or
      //   process spawned by a worker ever inherits it.
      putenv(self::PREFLIGHT_TARGET);

      // ! Capture the launch command only after every pre-state application
      //   callback accepted the claimed start. A cancelled launch leaves the
      //   previous reload identity and log qualifier untouched.
      $Included = get_included_files();
      self::$binary = PHP_BINARY;
      // ! Before the process title is set: it is written over the command line
      self::$options = Interpreter::inspect();
      $realCwd = getcwd() ?: '';
      $serverPwd = $_SERVER['PWD'] ?? null;
      $envPwd = getenv('PWD');
      $workingDir = is_string($serverPwd) && $serverPwd !== ''
         ? $serverPwd
         : (is_string($envPwd) ? $envPwd : '');
      /** @var array<int,string> $argv */
      $argv = $_SERVER['argv'] ?? [];
      $invoked = $argv[0] ?? '';

      // @ Item 70-UDP: preserve the invoked working directory (without
      //   resolving symlinks) when `PWD` or an ancestor directory of an
      //   absolute `argv[0]` (e.g. systemd `WorkingDirectory=/path/atual`
      //   with `PWD` unset) stats to the exact `(dev, ino)` of `getcwd()`.
      $launchDir = $realCwd;
      $cwdStat = false;
      if ($realCwd !== '') {
         clearstatcache(true);
         $cwdStat = @stat($realCwd);
         if (is_array($cwdStat)) {
            $dirCandidates = [];
            if (
               $workingDir !== ''
               && str_starts_with($workingDir, '/')
               && str_contains($workingDir, "\0") === false
            ) {
               $dirCandidates[] = self::normalize($workingDir);
            }
            if (
               $invoked !== ''
               && str_starts_with($invoked, '/')
               && str_contains($invoked, "\0") === false
            ) {
               $argDir = dirname(self::normalize($invoked));
               while ($argDir !== '') {
                  if (in_array($argDir, $dirCandidates, true) === false) {
                     $dirCandidates[] = $argDir;
                  }
                  $parentDir = dirname($argDir);
                  if ($parentDir === $argDir) {
                     break;
                  }
                  $argDir = $parentDir;
               }
            }
            foreach ($dirCandidates as $dirCandidate) {
               // ? Skip physical candidates equal to `getcwd()` so `/bin/sh`'s
               //   synthesized `PWD` (or `cd -P`) never shadows a symlinked
               //   ancestor of an absolute `$invoked` entry path (R1-01).
               if ($dirCandidate === $realCwd) {
                  continue;
               }
               $dirStat = @stat($dirCandidate);
               if (
                  is_array($dirStat)
                  && (int) $dirStat['dev'] === (int) $cwdStat['dev']
                  && (int) $dirStat['ino'] === (int) $cwdStat['ino']
               ) {
                  $launchDir = $dirCandidate;
                  break;
               }
            }
         }
      }

      $resolvedEntry = $Included[0] ?? $invoked;
      $entry = $this->locate($invoked, $resolvedEntry, $launchDir, $workingDir, $reloaded);
      // ? Boot-time symlink flip during a verified reload handoff: walk
      //   `dirname($resolvedEntry)` and `dirname($entry)` in lockstep while
      //   their trailing path segments match so root-level (`atual/udp.php`)
      //   and subdirectory (`atual/bin/udp.php`) scripts alike preserve their
      //   symlinked working directory when `getcwd()` matches the old release.
      if (
         $launchDir === $realCwd
         && $reloaded
         && $entry !== $resolvedEntry
         && $resolvedEntry !== ''
         && is_array($cwdStat)
      ) {
         $resolvedDir = dirname($resolvedEntry);
         $entryDir = dirname($entry);
         while (true) {
            $resolvedDirStat = @stat($resolvedDir);
            if (
               is_array($resolvedDirStat)
               && (int) $resolvedDirStat['dev'] === (int) $cwdStat['dev']
               && (int) $resolvedDirStat['ino'] === (int) $cwdStat['ino']
            ) {
               if (
                  is_dir($entryDir)
                  && ($entryDirReal = @realpath($entryDir)) !== false
                  && $entryDirReal !== $entryDir
               ) {
                  $launchDir = $entryDir;
               }
               break;
            }
            if (basename($resolvedDir) !== basename($entryDir)) {
               break;
            }
            $nextResolvedDir = dirname($resolvedDir);
            $nextEntryDir = dirname($entryDir);
            if ($nextResolvedDir === $resolvedDir || $nextEntryDir === $entryDir) {
               break;
            }
            $resolvedDir = $nextResolvedDir;
            $entryDir = $nextEntryDir;
         }
      }

      self::$argv = array_merge(
         [$entry],
         array_slice($argv, 1)
      );
      self::$scriptOrigin = [];
      $entryOrigin = $resolvedEntry !== '' ? $resolvedEntry : $entry;
      if ($entryOrigin !== '') {
         clearstatcache(true, $entryOrigin);
         $originStat = @stat($entryOrigin);
         $originReal = @realpath($entryOrigin);
         if (is_array($originStat)) {
            self::$scriptOrigin['dev'] = (int) $originStat['dev'];
            self::$scriptOrigin['ino'] = (int) $originStat['ino'];
         }
         if (is_string($originReal)) {
            self::$scriptOrigin['real'] = $originReal;
         }
      }

      self::$directory = $launchDir;
      self::$mask = $PreviousSignals;
      Record::$qualifier = (string) ($this->port ?? 0);

      // ! Process
      // ? Qualify the state files with the bound port before the final master
      //   acquires its kernel-authenticated instance lock.
      $State = $this->Process->State;
      $State->qualify((string) ($this->port ?? 0));

      // ? Pre-flight: the port must be free before forking workers. PHP binds
      //   every UDP stream with SO_REUSEADDR, and Linux lets two such sockets
      //   share an address with no uid check — so the workers bind through
      //   ext-sockets, and this probe binds exclusively (neither SO_REUSEADDR
      //   nor SO_REUSEPORT): start() never lands on top of another socket.
      if (function_exists('socket_create') === false) {
         $this->Logger->log(
            error: '@\;UDP_Server_CLI needs ext-sockets to bind its port exclusively (install php-sockets).@.;'
         );
         exit(1);
      }
      $resolution = $this->resolve();
      if ($resolution !== '') {
         $this->Logger->log(error: "@\;Could not bind to {$this->host}:{$this->port}: {$resolution}@.;");
         exit(1);
      }
      $fallbackApplied = false;
      if (($this->port ?? 0) > 0) {
         $Probe = $this->bind(false);
         if ($Probe instanceof Socket) {
            socket_close($Probe);
         }
         else if ($reloaded && $Probe === SOCKET_EADDRINUSE) {
            if (
               $previousAddress !== null
               && $previousAddress[2] > 0
               && $this->address !== []
               && self::compare($previousAddress, $this->address) === false
            ) {
               // ? Item 77 / UDP-41: a reload widening or moving to a different
               //   endpoint hit EADDRINUSE (e.g. `127.0.0.1:P` -> `0.0.0.0:P`
               //   while another program holds `127.0.0.2:P`): fall back to the
               //   previously served endpoint instead of leaving workers in a
               //   bind-failure loop.
               $failedLabel = self::format($this->address);
               $failedReason = socket_strerror($Probe);
               [$prevFamily, $prevIP, $prevPort] = $previousAddress;
               $prevLabel = self::format($previousAddress);
               $this->address = $previousAddress;
               $this->host = $prevFamily === AF_INET6 ? "[{$prevIP}]" : $prevIP;
               $this->port = $prevPort;
               Record::$qualifier = (string) $prevPort;
               $State->qualify((string) $prevPort);

               $Fallback = $this->bind(false);
               if ($Fallback instanceof Socket) {
                  socket_close($Fallback);
                  $fallbackApplied = true;
                  $this->Logger->log(
                     warning: "@\;Reload: could not bind {$failedLabel} ({$failedReason}); falling back to previous endpoint {$prevLabel}.@.;"
                  );
               }
               else if ($Fallback === SOCKET_EADDRINUSE) {
                  // ? A reload changing the endpoint hit EADDRINUSE on both the
                  //   new and previous addresses (for example while a forked
                  //   worker child still holds an SO_REUSEPORT socket or a
                  //   foreign socket holds the port): keep the previous
                  //   endpoint so workers serve once they can bind it (while an
                  //   orphan SO_REUSEPORT socket stays open, datagrams may be
                  //   split and lost), instead of exiting.
                  $fallbackApplied = true;
                  $this->Logger->log(
                     warning: "@\;Reload: could not bind {$failedLabel} ({$failedReason}) and previous endpoint {$prevLabel} is still held by another socket; keeping {$prevLabel} (workers serve once they can bind it; datagrams may be lost while the other socket stays open).@.;"
                  );
               }
               else {
                  $fallbackReason = socket_strerror($Fallback);
                  $this->Logger->log(
                     error: "@\;Reload failed: could not bind {$failedLabel} ({$failedReason}) and fallback to previous endpoint {$prevLabel} also failed ({$fallbackReason}).@.;"
                  );
                  exit(1);
               }
            }
            else {
               // ? A reload found the same port taken in its gap: never exit —
               //   the workers back off and serve once they can bind it.
               $this->Logger->log(
                  warning: "@\;Reload: UDP port {$this->port} is held by another socket; the workers retry until they can bind it.@.;"
               );
            }
         }
         else {
            $reason = socket_strerror($Probe);
            [$family, $IP] = $this->address + [AF_INET, '0.0.0.0'];
            if ($family === AF_INET6) {
               $IP = "[{$IP}]";
            }
            $message = "@\;Could not bind to {$IP}:{$this->port} exclusively: {$reason}.";
            if ($Probe === 13) {
               $message .= '@\;Ports below 1024 require elevated privileges. Try running with `sudo`.@.;';
            }
            else if ($Probe === SOCKET_EADDRINUSE) {
               // ? The same project relaunched keeps its own message — the
               //   lock is read only when it exists, so a refused start
               //   creates nothing
               if (
                  is_file($State->pidLockFile)
                  && $State->lock(LOCK_EX | LOCK_NB) === false
               ) {
                  $message = "@\;Another instance is already running on port {$this->port}.@\;Use `project stop <name> <port>` to stop it or start this one on another port (PORT env).@.;";
               }
               else {
                  $State->lock(LOCK_UN);
                  $message .= "@\;Another socket — possibly another account's — holds this UDP port.@.;";
               }
            }
            $this->Logger->log(error: $message);
            exit(1);
         }
      }

      if ($this->launch($Starting) === false) { // @phpstan-ignore identical.alwaysFalse
         return false;
      }

      // ! Select the final daemon master before it acquires the lock or forks
      //   workers. The flock owner PID is then a stable kernel identity and
      //   every advertised worker is its real child.
      if ($this->Mode === Modes::Daemon) {
         $this->detach();
         $this->inherit();
      }

      if ($State->lock(LOCK_EX | LOCK_NB) === false) {
         // ? TOCTOU race: another instance grabbed the new port's lock between
         //   preflight and start(). On a verified reload moving from a distinct
         //   port, fall back cleanly to the previous served endpoint when free.
         if (
            $reloaded
            && $fallbackApplied === false
            && $previousAddress !== null
            && $previousAddress[2] > 0
            && $previousAddress[2] !== ($this->port ?? 0)
         ) {
            $failedPort = $this->port ?? 0;
            [$prevFamily, $prevIP, $prevPort] = $previousAddress;
            $prevLabel = self::format($previousAddress);
            $this->address = $previousAddress;
            $this->host = $prevFamily === AF_INET6 ? "[{$prevIP}]" : $prevIP;
            $this->port = $prevPort;
            Record::$qualifier = (string) $prevPort;
            $State->qualify((string) $prevPort);

            $Fallback = $this->bind(false);
            if ($Fallback instanceof Socket) {
               socket_close($Fallback);
               if ($State->lock(LOCK_EX | LOCK_NB)) {
                  $this->Logger->log(
                     warning: "@\;Reload: another instance is already running on port {$failedPort}; falling back to previous endpoint {$prevLabel}.@.;"
                  );
               }
               else {
                  $this->Logger->log(
                     error: "@\;Reload failed: another instance is already running on port {$failedPort} and fallback lock for {$prevLabel} could not be acquired.@.;"
                  );
                  exit(1);
               }
            }
            else {
               $fallbackReason = socket_strerror($Fallback);
               $this->Logger->log(
                  error: "@\;Reload failed: another instance is already running on port {$failedPort} and fallback to previous endpoint {$prevLabel} failed ({$fallbackReason}).@.;"
               );
               exit(1);
            }
         }
         else {
            $lockedPort = $this->port ?? 0;
            $this->Logger->log(
               error: "@\;Another instance is already running on port {$lockedPort}.@\;Use `project stop <name> <port>` to stop it or start this one on another port (PORT env).@.;"
            );
            exit(1);
         }
      }

      // ? Signals
      // @ Install process signals
      $this->Process->Signals->install([
         SIGALRM,  // Timer
         SIGUSR1,  // Custom command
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
      ]);
      pcntl_signal(SIGPIPE, SIG_IGN, false);
      if ($this->launch($Starting) === false) {
         return false;
      }

      // ? A stop signal held across a reload's execve (including when this
      //   master is PID 1) stays pending in the kernel: honour it now, before
      //   forking any worker, so no fresh worker ever serves after a stop.
      if ($reloaded) {
         $Stops = array_values(array_diff(self::RELOAD_STOPS, $PreviousSignals));
         if ($Stops !== []) {
            // ! On `--enable-zend-signals` PHP builds, `Signals->install()` can
            //   move a blocked pending stop from kernel `SigPnd` into `PCNTL_G`:
            //   dispatch first, then inspect any still-blocked kernel pending stop.
            pcntl_signal_dispatch();
            if ($this->Process->stopping) {
               return false;
            }
            if (function_exists('pcntl_sigtimedwait')) {
               $Info = [];
               $pending = @pcntl_sigtimedwait($Stops, $Info, 0, 1);
               if (is_int($pending) && $pending > 0) {
                  $this->stop();

                  return false;
               }
            }
            else {
               pcntl_sigprocmask(SIG_UNBLOCK, $Stops);
               pcntl_signal_dispatch();
               if ($this->Process->stopping) { // @phpstan-ignore if.alwaysFalse (signal handler sets $stopping via pcntl_signal_dispatch())
                  return false;
               }
               self::mask();
            }
         }
      }

      // ? Every worker binds its own socket from this descriptor table, right
      //   after the fork: prove the event backend retains one bound here
      //   (FD_SETSIZE), or refuse loudly now instead of reforking workers
      //   that can never read.
      $probeSocket = false;
      try {
         $probeSocket = @stream_socket_server(
            'udp://' . ($this->host ?? '0.0.0.0') . ':0',
            $probeCode,
            $probeMessage,
            STREAM_SERVER_BIND
         );
      }
      catch (Throwable) {
         $probeSocket = false;
      }
      if (
         $probeSocket === false
         || self::$Event->add($probeSocket, Select::EVENT_READ, null) === false
         || self::$Event->del($probeSocket, Select::EVENT_READ) === false
      ) {
         if ($probeSocket !== false) {
            fclose($probeSocket);
         }
         $this->Logger->log(error: '@\;Listener rejected by the event backend during startup.@\;');
         exit(1);
      }
      fclose($probeSocket);

      // ! One beacon pair per slot, before the fork: schedule() tells a
      //   worker that died at boot from one that served by its byte. Test
      //   mode never reforks, so it never pays for them.
      $Pairs = [];
      for ($index = 0; $this->Mode !== Modes::Test && $index < $this->workers; $index++) {
         $Pairs[$index] = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      }

      // @ Fork process workers — each runs the work() boot body
      $this->Process->fork($this->workers, instance: function (
         Process $Process,
         int $index,
      ) use (
         &$Claimed,
         &$Launched,
         $Release,
         $Starting,
         $Pairs,
      ): void {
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

         $this->work($Process, $index, function () use (&$Claimed, &$Launched, $Release, $Starting): void {
            $Launched = true;
            $Release($Starting);
            $Claimed = false;
         });
      });
      foreach ($Pairs as $index => $Pair) {
         if ($Pair === false) {
            continue;
         }
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);
         $this->Beacons[$index] = $Pair[0];
      }

      // @ Set master process title
      $this->Process->title = 'Bootgly_UDP_Server_CLI: master process';

      // @ Save full process state (master + workers + host + port + status).
      //   Through publish() so a full storage disk never kills a reload or
      //   prevents a start; the master loop retries until the save lands.
      $this->publish();

      // @ Report daemon success only after the final master owns the lock,
      //   workers exist, and their topology has been published.
      $this->announce();

      // ! The serving graph is now published in this process. Release the
      //   start claim before entering a mode loop that must receive signals.
      $Launched = true;
      $Release($Starting);
      $Claimed = false;
      self::unmask($PreviousSignals);
      $Masked = false;
      // @ Dispatch any signal held across a reload (a second SIGUSR2, a stop
      //   arriving during fork) before entering a mode loop
      pcntl_signal_dispatch();
      if ($this->Process->stopping) {
         return false;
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
      finally {
         try {
            if ($Transitioned && $Launched === false) {
               $StatusProperty = new ReflectionProperty(self::class, 'Status');
               if (
                  $StatusProperty->isInitialized($this)
                  && $StatusProperty->getRawValue($this) === Status::Starting
               ) {
                  $StatusProperty->setRawValue($this, Status::Configuring);
               }
            }
            if ($Claimed) {
               $Release($Starting);
            }
         }
         finally {
            if ($Masked) {
               self::unmask($PreviousSignals);
            }
         }
      }
   }

   /**
    * Create a new instance of the server.
    *
    * @return resource|false
    */
   public function instance ()
   {
      // @ Set context options
      self::$context = [];
      // Socket
      self::$context['socket'] = [
         // Allows multiple bindings to a same ip:port pair, even from separate processes.
         // With UDP this lets the kernel distribute datagrams across worker processes.
         'so_reuseport' => true,

         // Overrides the OS default regarding mapping IPv4 into IPv6.
         'ipv6_v6only' => false
      ];

      // ? ext-sockets binds without SO_REUSEADDR, which PHP's stream layer
      //   always sets on a UDP bind — the one bind path of this server
      if (function_exists('socket_create') === false) {
         $this->Logger->log(
            error: '@\;UDP_Server_CLI needs ext-sockets to bind its port exclusively (install php-sockets).@.;'
         );
         exit(1);
      }
      // ? A direct call (no start()) resolves the host here
      if ($this->address === []) {
         $resolution = $this->resolve();
         if ($resolution !== '') {
            $this->Logger->log(error: "@\;Could not create socket: {$resolution}");
            exit(1);
         }
      }

      // @ Create server socket — SO_REUSEPORT (siblings join; any other
      //   socket on the port refuses this bind, reforks included)
      $Bound = $this->bind(true);
      if ($Bound instanceof Socket === false) {
         $reason = socket_strerror($Bound);
         if ($Bound === SOCKET_EADDRINUSE) {
            $reason = "{$reason} — another socket holds it";
         }
         $this->Logger->log(error: "@\;Could not bind the UDP port {$this->port}: {$reason}.@\;");
         exit(1);
      }
      $Socket = socket_export_stream($Bound);
      if ($Socket === false) {
         socket_close($Bound);
         $this->Logger->log(error: '@\;Could not create socket: the bound UDP socket could not be exported.@\;');
         exit(1);
      }

      // ! Router::reading() drains a finite batch. The listener itself must
      //   still be nonblocking so an empty queue returns immediately instead
      //   of parking the worker outside signal/timer dispatch.
      if (stream_set_blocking($Socket, false) === false) {
         fclose($Socket);
         $this->Logger->log(error: '@\;Could not make the UDP socket nonblocking.');
         exit(1);
      }

      $this->Socket = $Socket;

      // @ Drop privileges if configured
      $this->demote();

      $this->Status = Status::Running;

      return $this->Socket;
   }

   /**
    * Resolve the configured host once into the IP literal every socket of
    * this server binds — a `host:0` bind, so the probe and the workers can
    * never land on different addresses of one name.
    *
    * @return string '' when resolved, or why the host cannot be bound.
    */
   private function resolve (): string
   {
      $host = $this->host ?? '0.0.0.0';
      $code = 0;
      $error = '';

      // @
      try {
         $Probe = @stream_socket_server("udp://{$host}:0", $code, $error, STREAM_SERVER_BIND);
      }
      catch (Throwable $Throwable) {
         return $Throwable->getMessage();
      }
      if ($Probe === false) {
         return (string) $error ?: "{$host} cannot be bound";
      }
      $name = (string) stream_socket_get_name($Probe, false);
      fclose($Probe);

      // @ "[IPv6]:port" or "IPv4:port"
      $separator = (int) strrpos($name, ':');
      $IP = substr($name, 0, $separator);
      $family = AF_INET;
      if (str_starts_with($IP, '[')) {
         $IP = substr($IP, 1, -1);
         $family = AF_INET6;

         // ? The socket name drops an IPv6 zone (`fe80::…%eth0`): carry the
         //   configured one, or a link-local address cannot be bound
         $zone = strpos($host, '%');
         if ($zone !== false) {
            $IP .= rtrim(substr($host, $zone), ']');
         }
      }
      $this->address = [$family, $IP, (int) ($this->port ?? 0)];

      // :
      return '';
   }

   /**
    * Bind a UDP socket to the resolved address without SO_REUSEADDR:
    * shared (SO_REUSEPORT) for a worker, exclusive for the start probe.
    *
    * @return Socket|int The bound socket, or the errno that refused it.
    */
   private function bind (bool $shared): Socket|int
   {
      [$family, $IP, $port] = $this->address + [AF_INET, '0.0.0.0', 0];

      // ! SOCK_CLOEXEC: a process a handler starts never inherits the socket
      //   (it would stay in the SO_REUSEPORT group after the worker exits).
      //   Darwin defines no such flag, and PHP has no fcntl() to set
      //   FD_CLOEXEC after: there a spawned process inherits the socket.
      $type = defined('SOCK_CLOEXEC') ? SOCK_DGRAM | constant('SOCK_CLOEXEC') : SOCK_DGRAM;
      $Bound = @socket_create($family, $type, SOL_UDP);
      if ($Bound === false) {
         return socket_last_error();
      }
      if (
         ($shared && @socket_set_option($Bound, SOL_SOCKET, SO_REUSEPORT, 1) === false)
         || ($family === AF_INET6 && @socket_set_option($Bound, IPPROTO_IPV6, IPV6_V6ONLY, 0) === false)
         || @socket_bind($Bound, $IP, $port) === false
      ) {
         $error = socket_last_error($Bound);
         socket_close($Bound);

         return $error;
      }

      // :
      return $Bound;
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
      if ($this->user === null || posix_getuid() !== 0) {
         return;
      }

      $userInfo = posix_getpwnam($this->user);
      if ($userInfo === false) {
         $this->Logger->log(error: '@\;User "' . $this->user . '" not found. Cannot drop privileges.@\;');
         exit(1);
      }

      $uid = $userInfo['uid'];
      $gid = $userInfo['gid'];

      // @ Resolve group
      if ($this->group !== null) {
         $groupInfo = posix_getgrnam($this->group);
         if ($groupInfo === false) {
            $this->Logger->log(error: '@\;Group "' . $this->group . '" not found. Cannot drop privileges.@\;');
            exit(1);
         }
         $gid = $groupInfo['gid'];
      }

      // @ Drop: group first, then user (order matters!)
      if (posix_setgid($gid) === false) {
         $this->Logger->log(error: '@\;Failed to set GID to ' . $gid . '.@\;');
         exit(1);
      }

      if (posix_initgroups($this->user, $gid) === false) {
         $this->Logger->log(error: '@\;Failed to init groups for user "' . $this->user . '".@\;');
         exit(1);
      }

      if (posix_setuid($uid) === false) {
         $this->Logger->log(error: '@\;Failed to set UID to ' . $uid . '.@\;');
         exit(1);
      }

      // @ The sinks store() withheld: installed NOW, as the runtime identity
      $this->settle();
   }

   /** Install inherited-resource hygiene and the worker parent watchdog. */
   protected function watch (): void
   {
      // ? The launcher handshake belongs only to the final daemon master. A
      //   worker retaining it would hide a startup failure from the parent.
      if (is_resource($this->daemonReady)) {
         fclose($this->daemonReady);
         $this->daemonReady = null;
      }

      // @ Fork hygiene — pending alarms do not survive fork, but the inherited
      //   task map would prevent the new worker timer from being armed.
      Timer::del();

      // ! A hard-killed master cannot signal its workers. Stop locally after
      //   reparenting so no worker keeps serving or pins the instance lock.
      $masterPID = $this->Process->master;
      Timer::add(
         interval: 1,
         handler: function () use ($masterPID): void {
            if (posix_getppid() !== $masterPID) {
               $this->stop();
            }
         },
         persistent: true
      );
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

      // @ Transport — live peers are the admitted ones still counted
      $Active = Closure::bind(
         static fn (): int => count(self::$Counted ?? []),
         null,
         Connections::class
      );
      new Transport(
         Metrics: $Observability->Metrics,
         Accepted: static fn (): int => Connections::$accepted,
         Closed: static fn (): int => Connections::$closed,
         Active: $Active,
         Refused: static fn (string $reason): int => Connections::$refused[$reason] ?? 0,
         reasons: Connections::REFUSALS,
         Received: static fn (): int => Connections::$received,
         Sent: static fn (): int => Connections::$sent,
         labels: ['transport' => 'udp'],
         Arrivals: static fn (): int => Connections::$arrivals,
         Departures: static fn (): int => Connections::$departures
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
    * The per-worker boot body: watchdog and fork hygiene, process title, log
    * display, socket instance, event registration and the event loop. Called
    * by both the initial fork and revive(), so a recovered worker is
    * indistinguishable from an originally-forked one.
    *
    * @param Process $Process The worker process, already descended.
    * @param int $index Zero-based worker index.
    * @param null|Closure $Publish Run once the worker serves (the initial
    *   fork releases its start claim there), before the launcher's mask is
    *   restored.
    */
   protected function work (Process $Process, int $index, null|Closure $Publish = null): void
   {
      // ! A worker revived while the server is paused stays paused: the
      //   master's state at the fork is inherited here, before instance()
      //   marks this process Running
      $paused = $this->Status === Status::Paused;

      $this->watch();

      $Process->title = 'Bootgly_UDP_Server_CLI: child process (Worker #' . Process::$index . ')';

      Display::show(Display::MESSAGE, Display::TIMESTAMP, Display::CHANNEL, Display::SEVERITY);

      // @ Create stream socket server
      $this->instance();

      // @ Collectors (off: nothing is built)
      $this->observe();

      // ? A socket the event backend refuses (FD_SETSIZE) is a worker that
      //   would never read: refuse service, as the TCP worker boot does
      if ($paused) {
         // @ Registered by the master's next resume (SIGCONT), which retries
         //   a refusal itself
         $this->Status = Status::Paused;
      }
      else if (self::$Event->add($this->Socket, Select::EVENT_READ, $this->Connections->Router) === false) {
         $this->Logger->log(critical: '@\;Worker socket rejected by the event backend; refusing to enter the event loop.@\;');
         exit(1);
      }

      if ($Publish !== null) {
         $Publish();
      }

      // ! Synchronous delivery, whatever the master had at the fork: in
      //   Monitor mode its console turns asynchronous signals on, and a
      //   worker forked then would run a handler in the middle of a callback
      //   instead of at the loop's dispatch points
      pcntl_async_signals(false);

      // @ Signals — a loop that dispatches signals takes over, in this
      //   worker, every signal the master installed: each one keeps reaching
      //   `handle()`, now as a handler of the loop. Trapped before the mask
      //   below is restored and before anything dispatches, so a signal sent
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

      // ! Serve under the launcher's mask — the start transaction blocked
      //   every signal, and a revived worker must never inherit more
      self::unmask(self::$mask);

      // @ Booted: tell the master through the beacon, so a later death of
      //   this worker is never taken for a boot that fails
      if ($this->Beacon !== null) {
         @fwrite($this->Beacon, '!');
         fclose($this->Beacon);
         $this->Beacon = null;
      }

      // Event Loop
      self::$Event->loop();

      // @ Close stream socket server
      $this->stop();
   }

   /**
    * Reap the orphans a container hands its init. As PID 1 this master is the
    * reaper of every process reparented to it — the children a worker leaves
    * behind among them — and no SIGCHLD dispatch reaps those. Outside PID 1
    * nothing is reaped here: `recover()` reaps per known PID, so an
    * application's `proc_open()` status is never stolen. A tracked worker
    * found here is reforked like one `recover()` reaped.
    */
   protected function reap (): void
   {
      if (posix_getpid() !== 1) {
         return;
      }

      // @@ Drain every reapable child, tracked or not
      while (($PID = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
         $index = array_search($PID, $this->Process->Children->PIDs, true);
         if ($index === false) {
            continue;
         }

         $this->Process->Children->remove($PID);
         if ($this->Process->stopping || $this->Process->reloading) {
            continue;
         }

         $this->schedule((int) $index, $PID);
      }
   }

   /**
    * Renew the workers: run the reload a SIGUSR2 asked for, and refork the
    * ones reaped by the SIGCHLD dispatch. Runs from the master loops — plain
    * execution context — because a child forked inside
    * `pcntl_signal_dispatch()` inherits its busy flag and goes signal-deaf,
    * and a reload there discards the signals still queued.
    */
   protected function revive (): void
   {
      // ? A reload replaces every worker, and this image with them: it is back
      //   here only when it was aborted, or gave way to a stop
      if ($this->reloadPending && $this->proving === false && $this->Process->stopping === false) {
         $this->reloadPending = false;
         $this->reload();
      }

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

         $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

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
            $this->proving = false;
            $this->stopPending = false;
            Preflight::detach();
            if ($this->Process->descend($deadIndex) === false) {
               exit(1);
            }

            // @ Keep only its own beacon end
            foreach ($this->Beacons as $End) {
               fclose($End);
            }
            $this->Beacons = [];
            if ($Pair !== false) {
               fclose($Pair[0]);
               $this->Beacon = $Pair[1];
            }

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

            // @ Run the SAME boot body as the initial fork
            $this->work($this->Process, $deadIndex);

            exit(0);
         }

         // # Master process
         unset($this->casualties[$deadIndex]);
         if ($Pair !== false) {
            fclose($Pair[1]);
            stream_set_blocking($Pair[0], false);
            $this->Beacons[$deadIndex] = $Pair[0];
         }
         $this->refusals = 0;
         $this->Process->Children->push($newPID, $deadIndex);

         $this->Logger->log(notice: "Worker #{$deadIndex} recovered (new PID: {$newPID})@.;");

         $this->publish();
      }
   }
   /**
    * Publish the process state from a supervision turn (`revive()`,
    * `pause()`, `resume()`, and the per-turn stale retry). A save that
    * fails — the master out of descriptors, a full disk, a refused state
    * directory — never ends the master and every serving worker: it is
    * reported once and retried on each turn until it lands. Meanwhile the
    * persisted state lags behind; its readers prove each PID against the
    * master before they signal it (`States::locate()`), so a stale worker
    * PID is never signalled.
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
    * Queue a worker slot the SIGCHLD dispatch (or reap()) found dead for
    * revive(). Its first deaths are reforked on the next loop turn; a slot
    * whose workers keep dying before their event loop — a boot that always
    * fails — is reforked after a delay that doubles per death, up to
    * `REVIVE_CAP`. Runs inside the dispatch, so it never forks.
    */
   private function schedule (int $index, int $PID): void
   {
      $now = (int) hrtime(true);

      // @ A worker that died before its event loop (no byte on its beacon)
      //   extends the slot's streak; one that served resets it — a worker
      //   killed by a request is reforked at once, however young
      $served = true;
      $End = $this->Beacons[$index] ?? null;
      if ($End !== null) {
         $served = @fread($End, 1) === '!';
         fclose($End);
         unset($this->Beacons[$index]);
      }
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
    * Microseconds the master may wait before its next turn: 0.5 s at most,
    * never past the next queued refork (0 polls one already due), and none
    * with a reload pending. After the workers changed it re-checks soon — a
    * SIGCHLD that lands between the turn's last dispatch and the wait would
    * not cut the wait short.
    *
    * @param array<int,int> $PIDs The workers before the turn's revive().
    */
   private function gauge (array $PIDs): int
   {
      // ?: A SIGUSR2 taken by the turn's last dispatch: its reload is next
      if ($this->reloadPending) {
         return 0;
      }

      $wait = $this->Process->Children->PIDs === $PIDs ? 500_000 : 50_000;

      // @@ The next queued refork
      $now = (int) hrtime(true);
      foreach ($this->casualties as $due) {
         $wait = min($wait, max(0, intdiv($due - $now, 1_000)));
      }

      // :
      return $wait;
   }

   /** Fork the final daemon master before any serving worker exists. */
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

      // # Parent process (CLI caller): return control to terminal
      if ($PID > 0) {
         $this->daemonized = true;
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
         fclose($Pair[0]);

         if ($ready === 'ready') {
            $this->Logger->log(notice: '@\;Daemon started (PID: ' . $PID . ')@\;@.;');
            exit(0);
         }

         if (posix_kill(-$PID, 0)) {
            posix_kill(-$PID, SIGTERM);
         }
         else if (posix_kill($PID, 0)) {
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
         if ($this->Process->State->lock(LOCK_EX | LOCK_NB)) {
            $this->Process->State->clean();
         }
         $this->Logger->log(error: '@\;Daemon startup failed before readiness was acknowledged.@\;');
         exit(1);
      }

      fclose($Pair[0]);
      $this->daemonReady = $Pair[1];

      // # Child process (new daemon master): become session leader
      if (posix_setsid() === -1) {
         $this->Logger->log(error: '@\;Failed to create daemon session!@\;');
         exit(1);
      }
      if ($this->Process->claim() === false) {
         $this->Logger->log(error: '@\;Failed to claim daemon process ownership!@\;');
         exit(1);
      }

      // @ Detach the standard descriptors from the launching terminal: pin fds
      //   0-2 on /dev/null so nothing in the daemon lineage — including the
      //   fresh image reload() re-execs, which inherits these descriptors —
      //   ever writes to the caller's TTY. The locals hold the streams open for
      //   the daemon's lifetime (this method only returns when Status leaves
      //   Running); console display is muted like the daemonized workers.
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

      $this->Logger->log(info: 'Running in Daemon mode (no UI)...');

      // @ Daemon master loop (Status changes via signal handlers).
      //   Child exits are reaped exclusively by the SIGCHLD handler
      //   (`recover()` drains every reapable worker) — a raw waitpid here
      //   would RACE it and could steal a worker exit, losing the refork.
      while ($this->Status === Status::Running) { // @phpstan-ignore identical.alwaysTrue
         pcntl_signal_dispatch();

         // @ Reap the orphans a container's init must (PID 1 only), retry a
         //   stale state save (`check()` keeps a stop race from resurrecting a
         //   tombstone), then refork the workers found dead
         $this->reap();
         if (
            $this->stale
            && $this->Process->stopping === false
            && ($this->Process->State->check() || ($this->published === false && $this->Process->State->held))
         ) {
            $this->publish();
         }
         $PIDs = $this->Process->Children->PIDs;
         $this->revive();

         // @ A signal that landed while revive() forked — a worker dying at
         //   boot, a stop — is handled now, not one wait later
         pcntl_signal_dispatch();

         usleep($this->gauge($PIDs));
      }
   }
   protected function serve (): void
   {
      $this->Status = Status::Running;

      $this->Logger->log(info: '@\;Running in Foreground mode (no UI)...@\;@.;');

      // @ Master loop (no fork): stay in the foreground as the container/service
      //   process. Logs go to stdout and SIGTERM/SIGINT stop via signal handlers.
      //   Master PID is already this process and was saved before the dispatch.
      //   Child exits are reaped exclusively by the SIGCHLD handler
      //   (`recover()` drains every reapable worker) — a raw waitpid here
      //   would RACE it and could steal a worker exit, losing the refork.
      while ($this->Status === Status::Running) { // @phpstan-ignore identical.alwaysTrue
         pcntl_signal_dispatch();

         // @ Reap the orphans a container's init must (PID 1 only), retry a
         //   stale state save (`check()` keeps a stop race from resurrecting a
         //   tombstone), then refork the workers found dead
         $this->reap();
         if (
            $this->stale
            && $this->Process->stopping === false
            && ($this->Process->State->check() || ($this->published === false && $this->Process->State->held))
         ) {
            $this->publish();
         }
         $PIDs = $this->Process->Children->PIDs;
         $this->revive();

         // @ A signal that landed while revive() forked — a worker dying at
         //   boot, a stop — is handled now, not one wait later
         pcntl_signal_dispatch();

         usleep($this->gauge($PIDs));
      }
   }
   protected function interacting (): void
   {
      $this->Status = Status::Running;

      Display::show(Display::MESSAGE);

      $this->Logger->log(info: '@\;Entering in Interactive mode...@\;');
      $this->Logger->log(debug: '>_ Type `@#Green:stop@;` to stop the Server or `@#Green:help@;` to list commands.@\;');
      $this->Logger->log(debug: '>_ Type `@#Green:monitor@;` to enter in Monitor mode.@\;');
      // ? Readline edits a terminal only (without it the console still reads lines)
      if ($this->Commands->editing) {
         $this->Logger->log(notice: '>_ Autocompletion and history enabled.@\\\;');
      }

      // @ Worker exits are reaped only by the SIGCHLD dispatch (`recover()`)
      //   — or by reap() as PID 1 — and reforked by revive(): a raw wait here
      //   would steal them, stopping the server on a crash and losing a worker
      //   that exits 0. The prompt never blocks this supervision: it waits for
      //   input at most 0.5 s, and any signal cuts the wait short.
      $Supervise = function (): int|false {
         // @ Calls signal handlers for pending signals
         pcntl_signal_dispatch();

         // @ Reap the orphans a container's init must (PID 1 only), retry a
         //   stale state save (`check()` keeps a stop race from resurrecting a
         //   tombstone), then refork the workers found dead
         $this->reap();
         if (
            $this->stale
            && $this->Process->stopping === false
            && ($this->Process->State->check() || ($this->published === false && $this->Process->State->held))
         ) {
            $this->publish();
         }
         $PIDs = $this->Process->Children->PIDs;
         $this->revive();

         // @ A signal that landed while revive() forked — a SIGCHLD, a stop —
         //   is handled now, not one wait later
         pcntl_signal_dispatch();

         // ?: Monitor, or stopping
         if ($this->Mode !== Modes::Interactive || $this->Status === Status::Stopping) {
            return false;
         }

         // :
         return $this->gauge($PIDs);
      };
      foreach ($this->Commands->prompting($Supervise) as $input) {
         $interact = $this->Commands->execute($input);

         $this->Logger->log(debug: '@\;');

         // @ Wait for command output before looping
         if ($interact === false) {
            usleep(100000 * $this->workers); // @ wait 0.1 s * qt workers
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
   protected function monitoring (): void
   {
      $this->Status = Status::Running;

      $this->Logger->log(info: '@\;Entering in Monitor mode...@\;');

      // NOTE: file-change auto-reload (watch the project on disk → reload()) is a
      //   follow-up; the previous SAPI::check() watcher was a dead no-op (it watched
      //   SAPI::$production, which no project ever sets). `project reload` (SIGUSR2)
      //   is the working, canonical trigger — see reload().

      // @ Set Logger to display messages, datetime and level
      Display::show(Display::MESSAGE, Display::TIMESTAMP, Display::CHANNEL, Display::SEVERITY);

      $Output = CLI->Terminal->Output;
      $Output->Cursor->hide();
      $Output->clear();
      $this->__get('@status');

      // @ Loop — worker exits are left to the SIGCHLD dispatch and revive(),
      //   as in interacting(): a raw wait would steal them
      $drawn = hrtime(true);
      while ($this->Mode === Modes::Monitor) {
         // @ Reap the orphans a container's init must (PID 1 only), retry a
         //   stale state save (`check()` keeps a stop race from resurrecting a
         //   tombstone), then refork the workers found dead
         $this->reap();
         if (
            $this->stale
            && $this->Process->stopping === false
            && ($this->Process->State->check() || ($this->published === false && $this->Process->State->held))
         ) {
            $this->publish();
         }
         $this->revive();

         // @ Redraw once a second, never per wake-up: a crash must not wipe
         //   its own log lines at once, nor a crash loop flood the terminal
         $elapsed = hrtime(true) - $drawn;
         if ($elapsed >= 1_000_000_000) {
            $this->__get('@status');

            $drawn = hrtime(true);
            $elapsed = 0;
         }

         // @ Sleep until the next redraw or the next due refork, whichever
         //   comes first; any signal (a SIGCHLD, a stop, a SIGTSTP switching
         //   to Interactive) cuts it short and is dispatched before the loop
         //   condition is checked again
         $wait = intdiv(1_000_000_000 - $elapsed, 1_000);
         $now = (int) hrtime(true);
         foreach ($this->casualties as $due) {
            $wait = min($wait, intdiv($due - $now, 1_000));
         }
         usleep(max(1, $wait));

         // @ Calls signal handlers for pending signals
         pcntl_signal_dispatch();
      }

      $Output->Cursor->show();

      // @ Enter in CLI mode
      if ($this->Mode === Modes::Interactive) {
         Timer::del(0); // @ Delete all timers
         $Output->clear();
         $this->interacting();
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

   /** @return array<string,mixed> The state document published for out-of-process readers. */
   protected function describe (): array
   {
      return [
         'master'  => $this->Process->master,
         'workers' => $this->Process->Children->PIDs,
         'host'    => $this->host ?? '0.0.0.0',
         'port'    => $this->port ?? 0,
         'started' => $this->started,
         'status'  => $this->Status->name,
         'type'    => 'WPI'
      ];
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

      // ? The TCP twin's rule: a refused re-registration never reports Running
      //   — the worker stays Paused and retries every second.
      if (
         $this->Process->level === 'child'
         && self::$Event->add($this->Socket, self::$Event::EVENT_READ, $this->Connections->Router) === false
      ) {
         $this->Logger->log(critical: 'Worker socket refused by the selector on resume; retrying every second...@\\;');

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

            if (self::$Event->add($this->Socket, self::$Event::EVENT_READ, $this->Connections->Router)) {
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
         //   typed command, mirroring the TCP twin.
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
      match ($this->Process->level) {
         'master' => $this->Logger->log(critical: "Pausing {$children} worker(s)... @\\;"),
         'child' => self::$Event->del($this->Socket, self::$Event::EVENT_READ),
         default => null
      };

      $this->Status = Status::Paused;

      if ($this->Process->level === 'master') {
         // @ Pause the workers too: they own the datagram-read registration,
         //   and dropping it is the actual pause. The signal leg lives HERE —
         //   not in the typed command — mirroring the TCP twin.
         $this->Process->Signals->send(SIGTSTP, master: false);

         // @ Republish the state so `project show` reports the pause.
         //   `check()` keeps a shutdown race from resurrecting a tombstone.
         if ($this->Process->State->check()) {
            $this->publish();
         }
      }

      return true;
   }
   public function stop (): void
   {
      $this->Status = Status::Stopping;
      $this->Process->stopping = true;

      Display::show(Display::MESSAGE);

      switch ($this->Process->level) {
         case 'master':
            $children = (string) count($this->Process->Children->PIDs);
            $this->Logger->log(critical: "Stopping {$children} worker(s)...@\\;");

            $this->Process->Children->terminate();

            // @ The beacons of the stopped workers (a Test-mode master lives on)
            foreach ($this->Beacons as $End) {
               fclose($End);
            }
            $this->Beacons = [];

            $this->Logger->log(critical: "{$children} worker(s) stopped!@\\;");

            // @ Clean all per-project state files
            $this->Process->State->clean();
            Preflight::sweep(static::shelve());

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

            // ? `exit()` skips the prompt's `finally`: a stop dispatched while
            //   the console waits must remove the readline handler itself, or
            //   the terminal is left raw (a no-op when none is installed)
            $this->Commands->disarm();

            exit(0);
         case 'child':
            exit(0);
      }
   }

   /**
    * Graceful hot-reload (master-only): stop the workers, then re-exec this
    * master into a fresh PHP image so the whole application reloads from disk.
    * The master PID is preserved. UDP is connectionless, so there is no in-flight
    * request drain — workers are stopped and the fresh master's workers bind the
    * port again. The port is free in between: a socket that takes it in that gap
    * is logged by the fresh master and refused to its workers, which back off
    * and serve once it leaves (the image carries a PID-bound marker, so it never
    * exits on that refusal). Files loaded before fork reload because the process
    * image is replaced (PHP cannot redefine already-loaded classes/closures in
    * place). The fresh image is given the options PHP was started with (`-d`,
    * `-c`, `-n`) and reads `php.ini` again.
    *
    * A stop is not lost to the exec: one that arrives before the workers are
    * gone ends this master as a stop does; one arriving after stays blocked
    * across `execve` via `RELOAD_HOLD` (including on PID 1 of a container)
    * until the fresh image installs its handlers, where `start()` honours it
    * before forking workers. A second SIGUSR2 in that window stays pending too
    * and triggers another reload once the fresh image is ready. Call it from
    * plain loop context only (`revive()`): inside a signal dispatch the stops
    * queued behind it are out of reach.
    */
   /**
    * Temporary directories eligible for reload preflight artifacts.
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

   /**
    * Syntactically normalize `.`, duplicate slashes, and non-symlink `..`
    * segments of an absolute path without resolving any symbolic link.
    */
   private static function normalize (string $candidate): string
   {
      $segments = [];
      foreach (explode('/', $candidate) as $part) {
         if ($part === '' || $part === '.') {
            continue;
         }
         if ($part === '..') {
            if ($segments !== [] && $segments[count($segments) - 1] !== '..') {
               $prefixPath = implode('/', $segments);
               $prefix = "/{$prefixPath}";
               clearstatcache(true, $prefix);
               if (@is_link($prefix) === false) {
                  array_pop($segments);
                  continue;
               }
            }
            if ($segments !== []) {
               $segments[] = '..';
            }
            continue;
         }
         $segments[] = $part;
      }
      $joined = implode('/', $segments);

      // :
      return "/{$joined}";
   }

   /**
    * Preserve the invoked entry-script path (without resolving symlinks) when
    * it points to the exact same `(dev, ino)` inode as PHP's resolved entry
    * script, so symlink-flip deploys (`atual -> versoes/2`) load the new
    * target on `reload()`. Falls back to `$working` (`PWD`) when the entry
    * script called `chdir()` before `start()`. On a verified reload handoff,
    * preserves a valid symlinked path even if the symlink already advanced to
    * a newer release while the fresh image booted.
    */
   private function locate (
      string $invoked,
      string $resolved,
      string $directory,
      string $working = '',
      bool $reloaded = false
   ): string
   {
      if (
         $invoked === ''
         || $resolved === ''
         || str_contains($invoked, "\0")
         || str_contains($resolved, "\0")
      ) {
         return $resolved;
      }

      // @ Build candidate absolute paths without calling realpath()
      $candidates = [];
      if (str_starts_with($invoked, '/')) {
         $candidates[] = self::normalize($invoked);
      }
      else {
         if ($directory !== '' && str_contains($directory, "\0") === false) {
            $base = rtrim($directory, '/');
            $candidates[] = self::normalize("{$base}/{$invoked}");
         }
         if (
            $working !== ''
            && str_starts_with($working, '/')
            && str_contains($working, "\0") === false
            && $working !== $directory
         ) {
            $workBase = rtrim($working, '/');
            $workCandidate = self::normalize("{$workBase}/{$invoked}");
            if (in_array($workCandidate, $candidates, true) === false) {
               $candidates[] = $workCandidate;
            }
         }
      }
      if ($candidates === []) {
         return $resolved;
      }

      clearstatcache(true);
      $resolvedStat = @stat($resolved);
      if (is_array($resolvedStat)) {
         foreach ($candidates as $normalized) {
            $candidateStat = @stat($normalized);
            if (
               is_array($candidateStat)
               && (int) $candidateStat['dev'] === (int) $resolvedStat['dev']
               && (int) $candidateStat['ino'] === (int) $resolvedStat['ino']
            ) {
               return $normalized;
            }
         }
      }

      // ? Inode did not match (e.g. symlink flipped again while booting):
      //   on a verified reload handoff keep the symlinked path so subsequent
      //   reloads keep tracking it; on an initial launch fall back safely to
      //   `$resolved` and warn so a dropped symlink path never fails silently.
      foreach ($candidates as $normalized) {
         if (is_file($normalized) === false) {
            continue;
         }
         $normalizedReal = @realpath($normalized);
         if (is_string($normalizedReal) && $normalizedReal !== $normalized) {
            if ($reloaded) {
               return $normalized;
            }

            $this->Logger->log(
               warning: "@\\;Entry symlink '{$normalized}' no longer matches the running script '{$resolved}'; reload will use '{$resolved}' until restart.@.;"
            );

            return $resolved;
         }
      }

      // :
      return $resolved;
   }

   /**
    * Format a resolved UDP endpoint tuple (`[family, IP, port]`) for the
    * preflight target or reload handoff environment variable, or `''` when
    * unresolved.
    *
    * @param array{0:int,1:string,2:int}|array{} $address
    */
   private static function format (array $address): string
   {
      if ($address === []) {
         return '';
      }

      [$family, $IP, $port] = $address;
      if ($family === AF_INET6) {
         return "[{$IP}]:{$port}";
      }

      // :
      return "{$IP}:{$port}";
   }

   /**
    * Decode a formatted UDP endpoint (`IPv4:port` or `[IPv6]:port`) passed via
    * `BOOTGLY_PREFLIGHT_UDP_TARGET` or `BOOTGLY_UDP_RELOAD`.
    *
    * @return null|array{0:int,1:string,2:int}
    */
   private static function decode (string $raw): null|array
   {
      if ($raw === '' || str_contains($raw, "\0")) {
         return null;
      }

      $separator = strrpos($raw, ':');
      if ($separator === false) {
         return null;
      }

      $host = substr($raw, 0, $separator);
      $portRaw = substr($raw, $separator + 1);
      if (preg_match('/^[0-9]+$/D', $portRaw) !== 1) {
         return null;
      }
      $port = (int) $portRaw;
      if ($port < 0 || $port > 65535) {
         return null;
      }

      if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
         $IP = substr($host, 1, -1);
         if ($IP === '') {
            return null;
         }
         $bare = $IP;
         $percent = strpos($IP, '%');
         if ($percent !== false) {
            $zone = substr($IP, $percent + 1);
            if ($zone === '' || preg_match('/^[A-Za-z0-9_.-]+$/D', $zone) !== 1) {
               return null;
            }
            $bare = substr($IP, 0, $percent);
         }
         $packed = @inet_pton($bare);
         if (is_string($packed) === false || strlen($packed) !== 16) {
            return null;
         }

         return [AF_INET6, $IP, $port];
      }

      if ($host === '') {
         return null;
      }
      $packed = @inet_pton($host);
      if (is_string($packed) === false || strlen($packed) !== 4) {
         return null;
      }

      // :
      return [AF_INET, $host, $port];
   }

   /**
    * Canonicalize a resolved IP literal and address family into its kernel
    * comparison form (IPv4, IPv4 wildcard, IPv6, IPv4-mapped IPv6, or
    * dual-stack IPv6 wildcard).
    *
    * @return null|array{kind:string,bin:string,zone:string}
    */
   private static function canonicalize (int $family, string $IP): null|array
   {
      $zone = '';
      if ($family === AF_INET6) {
         $percent = strpos($IP, '%');
         if ($percent !== false) {
            $zone = substr($IP, $percent + 1);
            $IP = substr($IP, 0, $percent);
         }
      }
      $packed = @inet_pton($IP);
      if (is_string($packed) === false) {
         return null;
      }

      if (strlen($packed) === 16) {
         // ? Dual-stack unspecified wildcard `::` (`IPV6_V6ONLY = 0`)
         if ($packed === "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0") {
            return ['kind' => 'any6', 'bin' => $packed, 'zone' => $zone];
         }
         // ? IPv4-mapped IPv6 `::ffff:a.b.c.d` overlaps IPv4 `a.b.c.d`
         if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $v4 = substr($packed, 12, 4);
            return [
               'kind' => $v4 === "\0\0\0\0" ? 'any4' : 'v4',
               'bin' => $v4,
               'zone' => ''
            ];
         }

         return ['kind' => 'v6', 'bin' => $packed, 'zone' => $zone];
      }

      // :
      return [
         'kind' => $packed === "\0\0\0\0" ? 'any4' : 'v4',
         'bin' => $packed,
         'zone' => ''
      ];
   }

   /**
    * Check whether two resolved UDP endpoints name the exact same canonical
    * address and port (as opposed to merely overlapping, e.g. `127.0.0.1:P`
    * vs `0.0.0.0:P`).
    *
    * @param array{0:int,1:string,2:int} $first
    * @param array{0:int,1:string,2:int} $second
    */
   private static function compare (array $first, array $second): bool
   {
      [$firstFamily, $firstIP, $firstPort] = $first;
      [$secondFamily, $secondIP, $secondPort] = $second;

      if ($firstPort !== $secondPort) {
         return false;
      }

      $A = self::canonicalize($firstFamily, $firstIP);
      $B = self::canonicalize($secondFamily, $secondIP);
      if ($A === null || $B === null) {
         return $firstFamily === $secondFamily && $firstIP === $secondIP;
      }

      // :
      return $A['kind'] === $B['kind']
         && $A['bin'] === $B['bin']
         && $A['zone'] === $B['zone'];
   }

   /**
    * Check whether two resolved UDP endpoints overlap on the kernel socket
    * table (accounting for canonical IPv4/IPv6 forms, IPv4-mapped IPv6,
    * dual-stack `[::]` with `IPV6_V6ONLY = 0`, and wildcard `0.0.0.0`).
    *
    * @param array{0:int,1:string,2:int} $current
    * @param array{0:int,1:string,2:int} $target
    */
   private static function collide (array $current, array $target): bool
   {
      [$curFamily, $curIP, $curPort] = $current;
      [$targetFamily, $targetIP, $targetPort] = $target;

      // ?: Different ports never collide
      if ($curPort !== $targetPort) {
         return false;
      }

      $A = self::canonicalize($curFamily, $curIP);
      $B = self::canonicalize($targetFamily, $targetIP);
      if ($A === null || $B === null) {
         return $curFamily === $targetFamily && $curIP === $targetIP;
      }

      // ?: Dual-stack `[::]` collides with any IPv4 or IPv6 bind on the same port
      if ($A['kind'] === 'any6' || $B['kind'] === 'any6') {
         return true;
      }

      // ?: Wildcard `0.0.0.0` collides with any IPv4 or IPv4-mapped bind on the same port
      if ($A['kind'] === 'any4' || $B['kind'] === 'any4') {
         return ($A['kind'] === 'v4' || $A['kind'] === 'any4')
            && ($B['kind'] === 'v4' || $B['kind'] === 'any4');
      }

      // : Specific addresses collide iff canonical IP and zone match
      return $A['kind'] === $B['kind']
         && $A['bin'] === $B['bin']
         && $A['zone'] === $B['zone'];
   }

   /**
    * Complete a reload preflight probe (Items 44, 63 & 77) when this process
    * was spawned by a live master with `BOOTGLY_RELOAD_PREFLIGHT`. Validates
    * application boot / handler wiring, `ext-sockets`, host resolution, state
    * writability, target instance-lock availability when switching ports, and
    * exclusive availability of a changed non-overlapping non-ephemeral UDP
    * endpoint without binding the live serving port or running application
    * shutdown callbacks.
    */
   private function endorse (): void
   {
      Preflight::endorse(function (): null|string {
         $this->Process->stopping = true;

         // ! Consume the live server's served UDP endpoint hint (and scrub any
         //   stray reload marker) immediately so nothing spawned during boot
         //   or validation ever inherits them.
         $rawTarget = getenv(self::PREFLIGHT_TARGET);
         putenv(self::PREFLIGHT_TARGET);
         putenv(self::RELOAD);

         if (self::$Application) {
            self::$Application::boot(Environments::fetch(BOOTGLY_ENVIRONMENT));
         }
         else if (isSet(SAPI::$Handler) === false) {
            return 'No handler defined. Call on(Events::DatagramReceive, ...) before start().';
         }

         if (function_exists('socket_create') === false) {
            return 'UDP_Server_CLI needs ext-sockets to bind its port exclusively (install php-sockets).';
         }

         $resolution = $this->resolve();
         if ($resolution !== '') {
            return "Could not bind to {$this->host}:{$this->port}: {$resolution}";
         }

         $current = is_string($rawTarget) && $rawTarget !== ''
            ? self::decode($rawTarget)
            : null;
         $targetPort = $this->port ?? 0;

         $State = clone $this->Process->State;
         $State->qualify((string) $targetPort);

         $stateError = Preflight::verify($State, commandChannel: false);
         if ($stateError !== null) {
            return $stateError;
         }

         // ? Item 77 (Leg 2): when reloading onto a different port in the same
         //   storage directory, probe the target port's instance lock without
         //   creating any file so a port already owned by another instance
         //   aborts cleanly in preflight (same-port reloads skip to avoid
         //   self-conflicting with the running server's own lock).
         if ($current !== null && $targetPort !== $current[2]) {
            $lockFile = $State->pidLockFile;
            clearstatcache(true, $lockFile);
            if (is_link($lockFile)) {
               return "process state lock file '{$lockFile}' is a symbolic link.";
            }
            if (is_file($lockFile)) {
               $LockProbe = @fopen($lockFile, 'r+b');
               if ($LockProbe === false) {
                  clearstatcache(true, $lockFile);
                  if (is_file($lockFile)) {
                     return "process state lock file '{$lockFile}' could not be opened for lock verification.";
                  }
               }
               else {
                  $free = @flock($LockProbe, LOCK_EX | LOCK_NB);
                  if ($free) {
                     @flock($LockProbe, LOCK_UN);
                  }
                  fclose($LockProbe);
                  if ($free === false) {
                     return "Another instance is already running on port {$targetPort}. Use `project stop <name> <port>` to stop it or start this one on another port (PORT env).";
                  }
               }
            }
         }

         // ? Item 63: when reloading onto a different non-ephemeral UDP endpoint,
         //   probe it exclusively via ext-sockets (neither SO_REUSEADDR nor
         //   SO_REUSEPORT — PHP's stream_socket_server() sets SO_REUSEADDR on
         //   UDP and misses occupied ports on Linux) so a busy port aborts
         //   reload cleanly instead of leaving the running server portless.
         if ($this->address !== [] && $this->address[2] > 0 && $current !== null && self::collide($current, $this->address) === false) {
            $Probe = $this->bind(false);
            if ($Probe instanceof Socket) {
               socket_close($Probe);
            }
            else {
               $reason = socket_strerror($Probe);
               [$targetFamily, $targetIP, $probePort] = $this->address;
               $label = $targetFamily === AF_INET6 ? "[{$targetIP}]" : $targetIP;
               if ($Probe === SOCKET_EADDRINUSE) {
                  return "Could not bind UDP port {$probePort} ({$label}:{$probePort}) exclusively: {$reason}. Another socket holds this UDP port.";
               }

               return "Could not bind UDP port {$probePort} ({$label}:{$probePort}) exclusively: {$reason}.";
            }
         }

         return null;
      });
   }

   /**
    * Preflight-probe the fresh PHP image on disk in an isolated child process
    * up to `start()` entry before stopping any UDP worker.
    *
    * @param bool $rechecking True when re-checking after worker termination (signals masked, no worker respawn pulse).
    * @param array<int,int> $stops Stop signals to peek via `pcntl_sigtimedwait()` when `$rechecking` is true.
    *
    * @return null|array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> Loaded-file snapshot on success, or `null` on failure/abort.
    */
   private function prove (bool $rechecking = false, array $stops = []): null|array
   {
      $binary = self::$binary !== '' ? self::$binary : PHP_BINARY;
      $hasWait = $rechecking && $stops !== [] && function_exists('pcntl_sigtimedwait');
      $currentTarget = self::format($this->address);
      $this->proving = true;

      try {
         return Preflight::prove(
            binary: $binary,
            options: self::$options,
            argv: self::$argv,
            directory: self::$directory,
            timeout: self::$preflightTimeout,
            timeoutProperty: 'UDP_Server_CLI::$preflightTimeout',
            shelves: static::shelve(),
            stripEnv: [
               self::RELOAD,
               'BOOTGLY_AGENT_STDOUT_REDIRECTED'
            ],
            Cleanup: function () use ($currentTarget): void {
               if (is_resource($this->Socket)) {
                  fclose($this->Socket);
               }
               foreach ($this->Beacons as $End) {
                  is_resource($End) && fclose($End);
               }
               $this->Beacons = [];
               if (is_resource($this->daemonReady)) {
                  fclose($this->daemonReady);
                  $this->daemonReady = null;
               }
               $this->Process->State->detach();

               // ! Set inside the middleman child only — never mutates the live
               //   master's environment, so workers respawned via Pulse never inherit it.
               $targetEnv = self::PREFLIGHT_TARGET;
               if ($currentTarget !== '') {
                  putenv("{$targetEnv}={$currentTarget}");
               }
               else {
                  putenv($targetEnv);
               }
            },
            Stopping: function () use ($hasWait, $stops): bool {
               if ($this->stopPending || $this->Process->stopping) {
                  return true;
               }
               if ($hasWait) {
                  $Info = [];
                  $caught = @pcntl_sigtimedwait($stops, $Info, 0, 1);
                  if (is_int($caught) && $caught > 0) {
                     $this->stopPending = true;
                     return true;
                  }
               }
               return false;
            },
            Pulse: $rechecking ? null : function (): void {
               $this->revive();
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
    * Honour a stop signal queued while a reload preflight was in flight.
    *
    * @return bool True when the master is stopping.
    */
   private function halt (): bool
   {
      if ($this->stopPending) {
         $this->stopPending = false;
         $this->stop();

         return true;
      }

      // :
      return $this->Process->stopping;
   }

   protected function reload (): void
   {
      // ? Only the master reloads.
      if ($this->Process->level !== 'master') {
         return;
      }

      // ? Validate the captured launch command BEFORE tearing down workers.
      $entry = self::$argv[0] ?? '';
      if ($entry !== '') {
         clearstatcache(true, $entry);
      }
      if ($entry === '' || is_file($entry) === false) {
         $this->Logger->log(error: "Reload aborted: entry script '{$entry}' not found.@\\;");
         return;
      }

      // ? Check pending stop BEFORE starting preflight.
      pcntl_signal_dispatch();
      if ($this->halt()) {
         return;
      }

      // ! Preflight-probe the fresh image on disk (Items 44 & 63) BEFORE
      //   masking signals or stopping workers so a syntax error, bad config,
      //   busy new UDP port, or unwritable state leaves the live server up.
      $capturedFiles = $this->prove();
      if ($capturedFiles === null) {
         $this->halt();

         return;
      }
      // ! For symlink-flip deploys, capture the canonical resolved entry path
      //   validated by preflight so a second flip during worker termination —
      //   even when two releases hardlink an unchanged entry script (`cp -al` /
      //   `rsync --link-dest`) — triggers the post-drain drift re-check.
      $provedEntry = array_key_first($capturedFiles);
      $provedReal = null;
      if (is_string($provedEntry)) {
         clearstatcache(true);
         $resolvedProved = @realpath($provedEntry);
         $provedReal = is_string($resolvedProved) ? $resolvedProved : $provedEntry;
      }

      // ! Hold every signal until the exec: from here a stop stays pending in
      //   the kernel, where it is looked for below. One pcntl caught earlier
      //   waits in its queue, which the exec discards: dispatched now.
      $Signals = self::mask();
      pcntl_signal_dispatch();
      if ($this->halt()) { // @phpstan-ignore if.alwaysFalse (signal handler sets $stopPending/$stopping via pcntl_signal_dispatch())
         self::unmask($Signals);

         return;
      }

      $this->Logger->log(notice: '@\;Reloading (graceful re-exec)...@.;');

      // ! Mark reloading so recover() does not refork the workers we stop.
      $this->Process->reloading = true;

      // @ Stop the workers (connectionless — no drain), then reap.
      $this->Process->Children->terminate();
      // @ The beacons never cross exec
      foreach ($this->Beacons as $End) {
         if (is_resource($End)) {
            fclose($End);
         }
      }
      $this->Beacons = [];

      // ? A stop that arrived while workers terminated is still pending:
      //   honour it before any drift re-check or exec.
      $Stops = array_values(array_diff(self::RELOAD_STOPS, self::$mask));
      $hasWait = function_exists('pcntl_sigtimedwait');
      $Info = [];
      $pending = $Stops !== [] && $hasWait
         ? @pcntl_sigtimedwait($Stops, $Info, 0, 1)
         : false;
      if (is_int($pending) && $pending > 0) {
         $this->stop();
         self::unmask($Signals);

         return;
      }

      // ? Item 44 / R1-01: if any loaded file changed on disk — or a symlink
      //   entry flipped to a different resolved release path (including when
      //   two releases hardlink the entry script) — while workers were
      //   terminating, re-run preflight before `pcntl_exec()`. If the changed
      //   files fail preflight, restore master state and respawn live workers
      //   from the running in-memory image while keeping `Commands` armed.
      clearstatcache(true);
      $currentEntry = @realpath($entry);
      $entryDrifted = $provedReal !== null
         && ($currentEntry === false || $currentEntry !== $provedReal);
      if (($capturedFiles !== [] && Preflight::compare($capturedFiles)) || $entryDrifted) {
         $rechecked = $this->prove(rechecking: true, stops: $Stops);
         if ($rechecked === null) {
            if ($this->stopPending || $this->Process->stopping) {
               $this->stopPending = false;
               $this->stop();
               self::unmask($Signals);

               return;
            }

            $this->Process->reloading = false;
            $this->casualties = [];
            $this->streaks = [];
            $this->refusals = 0;
            if ($hasWait) {
               $Info = [];
               @pcntl_sigtimedwait([SIGCHLD], $Info, 0, 1);
            }
            self::unmask($Signals);
            pcntl_signal_dispatch();
            if ($this->Process->stopping) { // @phpstan-ignore if.alwaysFalse (signal handler sets $stopping via pcntl_signal_dispatch())
               return;
            }

            // ! Queue every worker slot and return straight into revive()'s
            //   casualties loop (revive() is the sole caller of reload(), so
            //   all workers respawn immediately without re-entering revive()
            //   or letting a queued SIGUSR2 fire with zero live workers).
            for ($slot = 0; $slot < $this->workers; $slot++) {
               $this->casualties[$slot] = 0;
            }

            return;
         }

         // ? A stop that arrived right as re-preflight completed stays pending
         $Info = [];
         $pendingAfter = $Stops !== [] && $hasWait
            ? @pcntl_sigtimedwait($Stops, $Info, 0, 1)
            : false;
         if (is_int($pendingAfter) && $pendingAfter > 0) {
            $this->stop();
            self::unmask($Signals);

            return;
         }
      }

      // ? Point of no return for the console: every path from here ends in
      //   `pcntl_exec` or `exit()`. Placed AFTER the post-drain drift guard
      //   above so an aborted reload leaves the interactive prompt intact.
      $this->Commands->disarm();

      // @ Clear per-project state files; the fresh master rewrites them on start.
      $this->Process->State->clean();

      // @ Restore the launch directory (a daemon may have chdir'd to /), then
      //   replace this process image with a fresh one. pcntl_exec keeps the PID.
      $chdirOk = false;
      if (self::$directory !== '') {
         $chdirOk = @chdir(self::$directory);
      }
      // @ A SIGUSR2 that arrived before execve is already satisfied by the
      //   fresh image about to load from disk; one arriving after stays
      //   pending in the kernel until the fresh master installs its handlers.
      if ($hasWait) {
         $Info = [];
         @pcntl_sigtimedwait([SIGUSR2], $Info, 0, 1);
      }
      // ! Keep SIGUSR2 and the stop signals blocked across execve, on top of
      //   the launcher's own mask: until the fresh image installs its handlers
      //   in start(), SIGUSR2 would otherwise end the process by SIG_DFL and a
      //   stop sent to a PID 1 master would be discarded by the kernel. Only
      //   these signals stay held so anything booted before start() does not
      //   inherit an all-blocked mask; the launcher's mask travels in RELOAD
      //   and is restored once handlers are installed.
      $hold = array_values(array_unique([...self::$mask, ...self::RELOAD_HOLD]));
      pcntl_sigprocmask(SIG_SETMASK, $hold);
      // @ The fresh image knows it is this reload by the PID exec keeps, plus
      //   the launcher's own signal mask and previously served UDP endpoint.
      //   Export the preserved symlinked `PWD` when `chdir()` succeeded so
      //   `/bin/sh` in `Preflight::replace()` verifies `stat($PWD) === stat(.)`
      //   and keeps the logical symlink path instead of synthesizing physical `versoes/N`.
      $environment = getenv();
      unset($environment[self::PREFLIGHT_TARGET]);
      if ($chdirOk && str_starts_with(self::$directory, '/')) {
         $environment['PWD'] = self::$directory;
      }
      $masterPID = posix_getpid();
      $maskList = implode(',', self::$mask);
      $servedTarget = self::format($this->address);
      $environment[self::RELOAD] = $servedTarget !== ''
         ? "{$masterPID}:{$maskList}:{$servedTarget}"
         : "{$masterPID}:{$maskList}";
      // ! With the options of the launch in front: only `php.ini` is read again
      Preflight::replace(self::$binary, self::$options, self::$argv, $environment, $entry, self::$scriptOrigin);

      // ? exec only returns on failure.
      $this->Logger->log(error: 'Reload failed: could not re-exec the master.@\;');
      exit(1);
   }

   public function __destruct ()
   {
      // @ Reset Opcache?
      /*
      if (function_exists('opcache_reset') && $this->Process->level === 'master') {
         opcache_reset();
      }
      */
   }
}
