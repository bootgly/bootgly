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


use const E_WARNING;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const INF;
use const LOCK_EX;
use const LOCK_NB;
use const PHP_INT_MAX;
use const PHP_SAPI;
use const SIG_IGN;
use const SIGALRM;
use const SIGCONT;
use const SIGHUP;
use const SIGINT;
use const SIGIO;
use const SIGIOT;
use const SIGPIPE;
use const SIGQUIT;
use const SIGTERM;
use const SIGTSTP;
use const SIGUSR1;
use const SIGUSR2;
use const STREAM_CLIENT_ASYNC_CONNECT;
use const STREAM_CLIENT_CONNECT;
use const WUNTRACED;
use function count;
use function defined;
use function fclose;
use function filter_var;
use function hrtime;
use function in_array;
use function intdiv;
use function is_resource;
use function max;
use function microtime;
use function min;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_wait;
use function posix_getpid;
use function register_shutdown_function;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_context_create;
use function stream_socket_client;
use function strpos;
use function substr;
use function time;
use ArgumentCountError;
use BackedEnum;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\Resolver;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process;
use Bootgly\API\Projects;
use Bootgly\WPI\Endpoints\Clients;
use Bootgly\WPI\Endpoints\Configurable;
use Bootgly\WPI\Event;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Commands;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Faults;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Suspects;


class TCP_Client_CLI implements Clients
{
   use Configurable;
   use Redactable;

   // # Configs
   /** The Configs carrying the socket — host, port and workers. */
   protected const string TRANSPORT = Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [Configs::class];
   /** What the log says of a dial that ended because nobody asks for it any more. */
   private const string ABANDONED = 'Unable to connect: the dial was abandoned, or another origin was configured.@\\;';

   // * Config
   /** Establishment budget in seconds — the name's lookup (with `$Resolution`), the TCP connect and the TLS handshake (0 = unbounded). */
   public int|float $connectTimeout = 5;
   /**
    * Optional absolute request deadline (`microtime(true)` epoch seconds).
    * This compatibility bound follows the system wall clock. Callers needing
    * a hard elapsed-time bound should also set `$monotonicDeadline`.
    */
   public null|float $deadline = null;
   /** Optional absolute `hrtime(true)` deadline in nanoseconds. */
   public null|int $monotonicDeadline = null;
   /**
    * Opt-in IP literal vetting through `$Resolution`.
    *
    * When `false` (default), IP literals (IPv4, bracketed/bare IPv6, mapped,
    * zoned) are dialed as given without calling `$Resolution`. When `true` and
    * `$Resolution` is set, IP literals pass through `$Resolution` alongside
    * host names with the target `$port`, letting a single resolve-once policy
    * vet both names, IP literals and ports (including across HTTP redirects).
    */
   public bool $resolveLiterals = false;

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class);
         }

         return $this->Logger;
      }
   }
   /**
    * Name resolution for the dial: `null` (the default) hands the configured
    * host to the socket as given, and PHP resolves a name there, blocking.
    *
    * With a resolver, `connect()` resolves a host name first and dials its
    * addresses (`tcp://{IP}:{port}`, an IPv6 one bracketed); the host stays the
    * name everywhere else, and TLS still verifies it (`peer_name`). By default
    * (`$resolveLiterals = false`), an IP literal is never resolved; set
    * `$resolveLiterals = true` to pass IP literals through `$Resolution` too.
    * The resolver receives the host, the wait bridge (only where the dial itself
    * parks: an adopted reactor, `schedule()`, a Fiber — else `null`), the dial's
    * deadline (`hrtime(true)` nanoseconds, `null` = unbounded), the client's
    * reactor and the target port (`int`); it returns the IP addresses to try, in
    * order (`[]` = unresolved). `HTTP_Client_CLI` and `WS_Client_CLI` install
    * `DNS_Client_CLI::resolve()`. Safe to replace between dials.
    *
    * @var null|Closure(string,null|Closure,null|int,Events&Loops&Scheduler,int):list<string>
    */
   public null|Closure $Resolution = null;

   // ! Event
   /** Reactor in use by THIS instance (each client owns its own by default). */
   public protected(set) Events & Loops & Scheduler $Event;

   #protected string $resource;
   // ! Defaulted, not merely typed: the encode and redirect paths read the
   //   origin before `configure()` may ever have been called
   protected null|string $host = null;
   protected null|int $port = null;
   protected int $workers;
   /** @var array<string,mixed>|null Secure SSL/TLS Stream Context */
   #[Secret(['passphrase'])]
   public protected(set) null|array $secure = null;
   // # Mode
   protected int $mode;
   public const int MODE_DEFAULT = 1;
   public const int MODE_MONITOR = 2;
   public const int MODE_TEST = 3;
   /**
    * Embedded/library mode: the client runs inside another process's runtime
    * (a server worker, a certifier child, a host application). No Process
    * state lock, no Commands/Terminal, no shutdown SIGINT broadcast and no
    * debugging-vars overwrite — the host owns all of those.
    */
   public const int MODE_EMBEDDED = 4;

   /** @var array<string,true> */
   protected array $Events = [];
   // # On
   // on Worker
   public null|Closure $onWorkerStarted = null;
   // on Client
   public null|Closure $onClientConnect = null;
   public null|Closure $onClientDisconnect = null;
   // on Data
   public null|Closure $onDataRead = null;
   /** Positive socket-write progress; receives accepted and total remaining bytes. */
   public null|Closure $onDataProgress = null;
   public null|Closure $onDataWrite = null;
   // # Wait bridge
   /**
    * Parking bridge injected by a host runtime — the same contract the HTTP
    * Server's Response Resources use (`Scheduling`): the Closure receives a
    * `Readiness` (or resource, or null) and parks the calling Fiber on it.
    * Only honored on an adopted reactor.
    */
   public private(set) null|Closure $Wait = null;

   // * Metadata
   /** @var resource */
   public $Socket;
   /**
    * Number of the origin configured: another host, port or TLS options change it, and so does
    * a client that abandons its work. A dial, a connection or a request that holds an earlier
    * one belongs to a previous origin, or to nobody.
    */
   public protected(set) int $origin = 0;

   // ! Process
   protected Process $Process;
   // ! Console
   protected Commands $Commands;

   // # Error
   /** @var array<int|string|null> */
   public array $error = [];
   // # Dialing
   /** In-flight async EVENT_CONNECT dials awaiting their deadline. */
   public protected(set) int $dialing = 0;
   // # Reactor ownership
   /** True while this client owns (and may destroy) its reactor; false after react(). */
   public protected(set) bool $owned = true;
   /** True while targeting a server-supplied redirect origin (`$Resolution` always vets IP literals). */
   protected bool $redirected = false;
   // # State
   protected int $started = 0;
   // # Status
   protected int $status = 0;
   protected const int STATUS_BOOTING = 1;
   protected const int STATUS_CONFIGURING = 2;
   protected const int STATUS_STARTING = 4;
   protected const int STATUS_RUNNING = 8;
   protected const int STATUS_PAUSED = 16;
   protected const int STATUS_STOPING = 32;


   // / Connection(s)
   public protected(set) Connections $Connections;


   public function __construct (int $mode = self::MODE_DEFAULT)
   {
      if (PHP_SAPI !== 'cli') {
         return;
      }

      // * Config
      // # Mode
      $this->mode = $mode;

      // * Data
      // ...

      // * Metadata
      // # Error
      $this->error = [];
      // # State
      $this->started = time();
      // # Status
      $this->status = self::STATUS_BOOTING;


      // @ Configure Debugging Vars
      // ? An embedded client never flips process-wide debugging state: the
      //   host process (e.g. a server worker) already configured it.
      if ($this->mode !== self::MODE_EMBEDDED) {
         Vars::$debug = true;
         Vars::$print = true;
         Vars::$exit = false;
      }

      // @ Instance Bootables
      // ! Connection(s)
      $this->Connections = new Connections($this);
      // ! Web\@\Events
      $this->Event = new Select($this->Connections); // @phpstan-ignore-line

      // @ Skip Process/Commands infrastructure in test and embedded modes
      if ($this->mode === self::MODE_TEST || $this->mode === self::MODE_EMBEDDED) {
         return;
      }

      // ! @\Process
      $processId = defined('BOOTGLY_PROJECT') ? Projects::encode(BOOTGLY_PROJECT->folder) : static::class;
      // ? Clients have no port to qualify instances: qualify by process PID (multi-instance)
      $Process = $this->Process = new Process(id: $processId, instance: (string) posix_getpid());
      $Process->State->lock(LOCK_EX | LOCK_NB);
      $Process->Signals->handler = fn (int $signal) => $this->handle($signal);
      // ! @\Commands
      $this->Commands = new Commands($this);

      // @ Register shutdown function to avoid orphaned children. A later
      //   unrelated fork inherits PHP shutdown callbacks, so only the process
      //   that registered this hook may stop this client's children. Never
      //   signal the shutting-down process itself.
      $owner = posix_getpid();
      register_shutdown_function(static function () use ($Process, $owner): void {
         if (posix_getpid() !== $owner) {
            return;
         }

         $Process->Signals->send(SIGINT, master: false);
      });
   }
   public function __get (string $name): mixed
   {
      switch ($name) {
         case 'Process':
            return $this->Process;

         // * Config
         case 'host':
            return $this->host;
         case 'port':
            return $this->port;
      }

      return null;
   }

   /**
    * Configure the TCP Client.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: 8080))`.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @throws ArgumentCountError When no Configs ever carried the transport.
    * @throws InvalidArgumentException On a repeated or unsupported Configs.
    *
    * @return self The TCP Client instance, for chaining.
    */
   public function configure (Configuring ...$Configs): self
   {
      $this->status = self::STATUS_CONFIGURING;

      // @ One Configs per concern — the whole set is validated, then applied
      $this->apply($Configs);

      // :
      return $this;
   }
   /**
    * Apply one Configs to this client.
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

         $this->point($Config, $Config->secure);

         return;
      }

      $node = static::class;
      $received = $Config::class;

      throw new InvalidArgumentException(
         "{$node}->configure() does not accept {$received}."
      );
   }
   /**
    * Point this client at the origin of a Configs.
    *
    * @param Configs $Config The Configs carrying the socket.
    * @param array<string,mixed>|null $secure Its TLS options, as resolved by the node.
    *
    * @return bool Whether the client leaves another origin.
    */
   protected function point (Configs $Config, #[SensitiveParameter] null|array $secure): bool
   {
      $configured = $this->host !== null;
      $moved = $this->host !== $Config->host
         || $this->port !== $Config->port
         || $this->secure !== $secure;

      $this->host = $Config->host;
      $this->port = $Config->port;
      $this->workers = $Config->workers;
      $this->secure = $secure;

      if ($moved) {
         $this->origin++;
      }

      // :
      return $configured && $moved;
   }
   /**
    * Register an event handler for the TCP Client.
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
      if ($Event instanceof TCP_Client_CLI\Events === false) {
         throw new InvalidArgumentException('Invalid TCP Client event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }

      $this->Events[$Event->value] = true;

      match ($Event) {
         TCP_Client_CLI\Events::WorkerStarted => $this->onWorkerStarted = $Callback,
         TCP_Client_CLI\Events::ClientConnect => $this->onClientConnect = $Callback,
         TCP_Client_CLI\Events::ClientDisconnect => $this->onClientDisconnect = $Callback,
         TCP_Client_CLI\Events::DataRead => $this->onDataRead = $Callback,
         TCP_Client_CLI\Events::DataProgress => $this->onDataProgress = $Callback,
         TCP_Client_CLI\Events::DataWrite => $this->onDataWrite = $Callback,
      };

      return $this;
   }
   /**
    * Adopt an external reactor already owned by another runtime (e.g. a
    * server worker). The client stops owning its loop: `halt()` releases only
    * its own accounting and `start()` refuses to run. Must be called before
    * any connection is opened. Event-driven mode cannot run on an adopted
    * reactor — `start()` throws.
    *
    * @param Events&Loops&Scheduler $Event The reactor to adopt.
    *
    * @return self The Client instance, for chaining.
    */
   public function react (Events & Loops & Scheduler $Event): self
   {
      // ? Adoption must precede any socket registration
      if ($this->Connections->Connections !== []) {
         throw new LogicException('Reactor adoption must happen before any connection is opened.');
      }

      $this->Event = $Event;
      $this->owned = false;

      // :
      return $this;
   }
   /**
    * Inject the parking bridge used by blocking waits on an adopted reactor.
    *
    * @param Closure $Wait The wait bridge (`fn (mixed $value = null): object`).
    *
    * @return self The Client instance, for chaining.
    */
   public function schedule (Closure $Wait): self
   {
      $this->Wait = $Wait;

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
            break;

         // ! Client
         // @ stop()
         case SIGHUP:  // 1
         case SIGINT:  // 2 (CTRL + C)
         case SIGQUIT: // 3
         case SIGTERM: // 15
            $this->stop();
            break;

         case SIGTSTP: // 20 (CTRL + Z)
            break;
         case SIGCONT: // 18
            break;
         case SIGUSR2: // 12
            break;

         case SIGIOT:  // 6
            break;
         case SIGIO:   // 29
            break;
      }
   }
   public function start (): bool
   {
      // ? Event-driven mode owns the reactor by definition
      if ($this->owned === false) {
         throw new LogicException('Event-driven mode owns the reactor; it cannot run on an adopted one.');
      }

      $this->status = self::STATUS_STARTING;

      if ($this->workers) {
         $this->Logger->log(info: 'Starting Client... ');

         // ! Process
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
            SIGIOT,   // info
            SIGIO,    // stats
         ]);
         pcntl_signal(SIGPIPE, SIG_IGN, false);

         // @ Fork process workers...
         $this->Process->fork($this->workers, instance: function (Process $Process, int $index): void {
            $Process->title = 'Bootgly_WPI_Client: child process (Worker #' . Process::$index . ')';

            Display::show(Display::MESSAGE, Display::TIMESTAMP, Display::CHANNEL, Display::SEVERITY);

            // @ Call On Worker instance
            if ($this->onWorkerStarted !== null) {
               ($this->onWorkerStarted)($this);
            }

            $this->stop();
         });

         // @ Set master process title
         $this->Process->title = 'Bootgly_WPI_Client: master process';

         // @ Save full process state
         $this->Process->State->save([
            'master'  => $this->Process->master,
            'workers' => $this->Process->Children->PIDs,
            'host'    => $this->host ?? '0.0.0.0',
            'port'    => $this->port ?? 0,
            'started' => time(),
            'type'    => 'WPI-Client'
         ]);
      }

      $this->Logger->log(debug: '@\;@\;');

      // ... Continue to master process:
      switch ($this->mode) {
         case self::MODE_DEFAULT:
         case self::MODE_TEST:
            if ($this->onWorkerStarted !== null) {
               ($this->onWorkerStarted)($this);
            }
            else {
               if ( $this->connect() ) {
                  $this->Event->loop();
               }
            }
            break;
         case self::MODE_MONITOR:
            $this->monitor();
            break;
      }

      return true;
   }

   private function monitor (): void
   {
      $this->status = self::STATUS_RUNNING;

      if (Display::$segments !== Display::NONE) {
         Display::show(Display::MESSAGE);
      }

      $this->Logger->log(info: 'Entering in Monitor mode...@\;');
      $this->Logger->log(debug: '>_ Type `CTRL + C` to stop the Client.@\;');

      // @ Loop
      while ($this->mode === self::MODE_MONITOR) {
         // @ Calls signal handlers for pending signals
         pcntl_signal_dispatch();

         // @ Suspends execution of the current process until a child has exited, or until a signal is delivered
         $pid = pcntl_wait($status, WUNTRACED);

         // @ Calls signal handlers for pending signals again
         pcntl_signal_dispatch();

         // If child is running?
         if ($pid === 0) {
            // ...
         }
         else if ($pid > 0) { // If a child has already exited?
            $this->Logger->log(error: '@\;Process child exited!@\;');
            $this->Process->Signals->send(SIGINT);
            break;
         }
         else if ($pid === -1) { // If error ignore
            // ...
         }
      }
   }

   /**
    * Open the connection with the server.
    *
    * Without `$Resolution`, or for an IP literal (bracketed or not) while
    * `$resolveLiterals` is `false`, the configured host is dialed as given.
    * With `$Resolution` (and `$resolveLiterals = true` for literals), the host
    * is resolved first and its addresses are dialed in turn: an address
    * that refuses, cannot be reached or stays silent through its share of the
    * budget is a suspect for a while (`Suspects`) and the next one is tried;
    * a TLS failure ends the dial. One budget — `connectTimeout`, `deadline`,
    * `monotonicDeadline`, taken before the lookup — covers the lookup and the
    * whole dial; each address's TCP stage gets the time left divided by the
    * addresses left, at least 2 seconds, and the TLS handshake the remainder.
    *
    * A dial belongs to the origin it started for: when `configure()` points the
    * client at another one while it waits, it fails and its socket is closed.
    *
    * @return resource|false
    */
   public function connect ()
   {
      return $this->launch();
   }
   /**
    * Dial the origin configured, for something (see `connect()`).
    *
    * Every dial of a client goes through here: the ones of `connect()`, and the ones a node makes
    * for a request of its own, which do not call `connect()`. A client that refuses, counts or
    * logs dials overrides this one.
    *
    * @param null|object $Cargo What the connection is for: its connect hook finds it in
    *    `Connection->Cargo`, whatever other dials do meanwhile.
    *
    * @return resource|false
    */
   protected function launch (null|object $Cargo = null)
   {
      // ! First: whatever is read, looked up or opened from here on is for this origin, or for nobody
      $origin = $this->origin;
      $Resolution = $this->Resolution;
      $host = (string) $this->host;
      $port = (int) $this->port;
      $literal = $host !== '' && (
         str_starts_with($host, '[')
         || str_contains($host, ':')
         || Resolver::normalize($host) !== null
      );

      // ? No resolver, empty host, or a caller-configured IP literal while
      //   `$resolveLiterals` is off (server-supplied redirect origins and
      //   guarded clients always pass through `$Resolution`):
      if ($Resolution === null || $host === '' || ($literal && $this->intercept() === false)) {
         $options = [
            'socket' => [
               // Setting this option to true will set SOL_TCP, NO_DELAY=1 appropriately,
               // thus disabling the TCP Nagle algorithm.
               'tcp_nodelay' => true,

               // Used to specify the IP address (either IPv4 or IPv6) and/or the port number
               // that PHP will use to access the network. The syntax is ip:port for IPv4 addresses,
               // and [ip]:port for IPv6 addresses. Setting the IP or the port to 0 will
               // let the system choose the IP and/or port.
               #'bindto' => $this->host . ':' . (55000 + $index)
            ]
         ];
         // @ Merge secure SSL/TLS context options
         if ( ! empty($this->secure) ) {
            $options['ssl'] = $this->secure;
         }

         [$Socket, $bound] = $this->establish("tcp://{$this->host}:{$this->port}", $options, quiet: false);
         if ($Socket === false) {
            $this->Logger->log(warning: 'Unable to connect! Socket not created.@\\;');

            return false;
         }

         $this->Socket = $Socket;

         if ($bound === true) {
            $this->Logger->log(warning: 'Unable to connect! Trying to connect in the future...@\\;');

            // @ Add to Event loop to future connection (deadline-bounded)
            $this->await($Socket);

            return $Socket;
         }

         // ! With the origin read before PHP looked the name up, blocking: a signal handler that
         //   configures another one runs only when the lookup returns
         if ($this->Connections->connect(origin: $origin, Cargo: $Cargo) === false) {
            $this->Logger->log(warning: $this->origin === $origin
               ? 'Unable to establish the TCP/TLS connection before its deadline.@\\;'
               : self::ABANDONED);
            return false;
         }

         return $Socket;
      }

      // ! One budget for the whole dial, taken before the lookup: the lookup spends it too
      $now = microtime(true);
      $nowMonotonic = (int) hrtime(true);
      $deadline = $this->deadline;
      $monotonicDeadline = $this->monotonicDeadline;
      // ! A span ahead of now on the monotonic clock, never past its last tick (a far or infinite span)
      $ahead = static function (float $seconds) use ($nowMonotonic): int {
         $span = $seconds * 1_000_000_000;

         return $span < PHP_INT_MAX - $nowMonotonic
            ? $nowMonotonic + (int) $span
            : PHP_INT_MAX;
      };
      if ($this->connectTimeout > 0) {
         $deadline = min($deadline ?? INF, $now + $this->connectTimeout);
         $monotonicDeadline = min($monotonicDeadline ?? PHP_INT_MAX, $ahead($this->connectTimeout));
      }
      // ! The lookup's deadline: the earlier of both clocks, on the monotonic one
      $limit = $monotonicDeadline;
      if ($deadline !== null) {
         $limit = min($limit ?? PHP_INT_MAX, $ahead(max(0.0, $deadline - $now)));
      }

      // @ Resolve — outside any error handler or try: a throwable delivered into a parked
      //   lookup (a cancelled deferral) unwinds the dial. The lookup parks only where the
      //   dial itself would: an adopted reactor, a wait bridge, a Fiber
      $Wait = $this->owned === false && $this->Wait !== null && Fiber::getCurrent() !== null
         ? $this->Wait
         : null;
      $resolved = $Resolution($host, $Wait, $limit, $this->Event, $port);

      // ? Another origin was configured meanwhile, whose port and TLS options are not for this
      //   name, or the client abandoned the dial
      if ($this->origin !== $origin) {
         $this->Connections->errors['connection']++;
         $this->Logger->log(warning: self::ABANDONED);

         return false;
      }

      // ! Only IP literals are dialed, each once: anything else in the answer is dropped
      $addresses = [];
      foreach ($resolved as $entry) {
         $address = Resolver::normalize($entry);
         if ($address !== null && in_array($address, $addresses, true) === false) {
            $addresses[] = $address;
         }
      }
      // ? Unresolved, or the lookup spent the budget
      if ($addresses === [] || ($limit !== null && (int) hrtime(true) >= $limit)) {
         $this->Connections->errors['connection']++;
         $reason = $addresses === [] ? 'the name did not resolve' : 'the lookup spent the budget';
         $this->Logger->log(warning: "Unable to connect: {$reason}.@\\;");

         return false;
      }

      // @ Optional node-level address vetting / per-hop policy before TCP SYN
      $addresses = $this->admit($addresses, $host, $port, $Cargo);
      if ($this->origin !== $origin) {
         $this->Connections->errors['connection']++;
         $this->Logger->log(warning: self::ABANDONED);

         return false;
      }
      if ($addresses === []) {
         return false;
      }

      // ! The order: fresh addresses with the families alternating (RFC 8305), then the suspects
      [$fresh, $suspects] = Suspects::split($addresses, $port);
      $addresses = [...$this->interleave($fresh), ...$suspects];

      // ! TLS checks the configured name (unbracketed for IPv6), never the address dialed
      $options = [
         'socket' => [
            'tcp_nodelay' => true
         ]
      ];
      if ($this->secure !== null) {
         $options['ssl'] = $this->secure;
         $options['ssl']['peer_name'] ??= str_starts_with($host, '[')
            && str_ends_with($host, ']')
            && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? substr($host, 1, -1)
            : $host;
      }

      // @@ Each address, until one connects or the budget is spent
      $left = count($addresses);
      foreach ($addresses as $address) {
         $target = str_contains($address, ':')
            ? "tcp://[{$address}]:{$port}"
            : "tcp://{$address}:{$port}";

         // ! This address's share: the time left over the addresses left, at least 2 seconds
         $dialDeadline = null;
         $dialMonotonicDeadline = null;
         if ($limit !== null) {
            $clock = (int) hrtime(true);
            $remaining = max(0, $limit - $clock);
            $share = min($remaining, max(2_000_000_000, intdiv($remaining, $left)));
            $dialMonotonicDeadline = $clock + $share;
            $dialDeadline = microtime(true) + $share / 1_000_000_000;
         }
         $left--;

         [$Socket, $bound] = $this->establish($target, $options, quiet: true);
         // ? Not even created, and the next address. An `errno` is the address's (no route): a
         //   suspect. None means the socket itself could not be made — the process out of
         //   descriptors or buffers, or a family it lacks — which no address is to blame for
         if ($Socket === false) {
            $this->Connections->errors['connection']++;
            if (($this->error['code'] ?? 0) !== 0) {
               Suspects::mark($address, $port);
            }

            continue;
         }

         $this->Socket = $Socket;

         // ? Binding failed: the event loop completes this dial (one address)
         if ($bound === true) {
            $this->Logger->log(warning: 'Unable to connect! Trying to connect in the future...@\\;');
            $this->await($Socket);

            return $Socket;
         }

         // ?: Connected
         if ($this->Connections->connect($deadline, $monotonicDeadline, $dialDeadline, $dialMonotonicDeadline, $origin, $Cargo)) {
            Suspects::clear($address, $port);

            return $Socket;
         }

         // ? Refused, or silent through its share: a suspect, and the next address
         $Fault = $this->Connections->Fault;
         if ($Fault === Faults::Refused || $Fault === Faults::Timeout) {
            Suspects::mark($address, $port);

            continue;
         }

         // ! Expired, a local fault or a failed handshake end the dial
         break;
      }

      $this->Logger->log(warning: $this->origin === $origin
         ? "Unable to establish the TCP/TLS connection to {$host}.@\\;"
         : self::ABANDONED);

      return false;
   }

   /**
    * Whether IP literals must pass through `$Resolution` on this dial even
    * when `$resolveLiterals` is `false`.
    *
    * @return bool
    */
   protected function intercept (): bool
   {
      // :
      return $this->resolveLiterals || $this->redirected;
   }

   /**
    * Filter or refuse canonical resolved IP addresses before dialing.
    *
    * Nodes enforcing an outbound address or per-hop policy override this hook
    * to vet the single DNS answer once and return the admitted addresses, or
    * `[]` to abort the dial before any TCP SYN is sent.
    *
    * @param list<string> $addresses Canonical resolved IP literals (non-empty).
    * @param string $host Configured host that was resolved.
    * @param int $port Target destination port.
    * @param null|object $Cargo Optional dial cargo handed to `launch()`.
    *
    * @return list<string> Admitted IP addresses to dial, or `[]` to refuse.
    */
   protected function admit (array $addresses, string $host, int $port, null|object $Cargo = null): array
   {
      // :
      return $addresses;
   }

   /**
    * Create the socket of one dial.
    *
    * @param string $target The dial target (`tcp://host:port`).
    * @param array<string,mixed> $options The stream context options.
    * @param bool $quiet Whether a failure warning is kept out of the error output.
    *
    * @return array{0:resource|false,1:bool} The socket (`false` when it was not created), and
    *    whether binding the local address failed.
    */
   private function establish (string $target, array $options, bool $quiet): array
   {
      $bound = false;

      try {
         $context = stream_context_create($options);

         // @ Set custom handler error
         // function ($code, $message, $file, $line)
         set_error_handler(function ($code, $message) use (&$bound, $quiet) {
            if ($code === E_WARNING && strpos($message, 'stream_socket_client(): Failed to bind') !== false) {
               $bound = true;

               return true;
            }

            // ? A multi-address dial reports its own failure once
            return $quiet && $code === E_WARNING && strpos($message, 'stream_socket_client()') !== false;
         });

         $Socket = stream_socket_client(
            $target,
            $this->error['code'],
            $this->error['message'],
            timeout: 0,
            flags: STREAM_CLIENT_ASYNC_CONNECT | STREAM_CLIENT_CONNECT,
            context: $context
         );
      }
      catch (Throwable) {
         $Socket = false;
      }
      finally {
         restore_error_handler();
      }

      // :
      return [$Socket, $bound];
   }

   /**
    * Alternate the address families, starting with the first address's (RFC 8305 §4).
    *
    * @param list<string> $addresses
    *
    * @return list<string>
    */
   private function interleave (array $addresses): array
   {
      $IPv6 = isSet($addresses[0]) && str_contains($addresses[0], ':');

      $first = [];
      $second = [];
      foreach ($addresses as $address) {
         if (str_contains($address, ':') === $IPv6) {
            $first[] = $address;
         }
         else {
            $second[] = $address;
         }
      }

      $alternated = [];
      $count = max(count($first), count($second));
      for ($index = 0; $index < $count; $index++) {
         if (isSet($first[$index])) {
            $alternated[] = $first[$index];
         }
         if (isSet($second[$index])) {
            $alternated[] = $second[$index];
         }
      }

      return $alternated;
   }

   /**
    * Register an async dial in the event loop, bounded by the connect deadline.
    *
    * Without the deadline the loop would keep the connect event armed forever
    * (a peer that never becomes writable = an infinite dial).
    *
    * @param resource $Socket
    *
    * @return void
    */
   protected function await ($Socket): void
   {
      $this->Event->add($Socket, Select::EVENT_CONNECT, true);

      // ! One absolute deadline bounds the dial (0 = unbounded, legacy behavior)
      $deadline = $this->deadline
         ?? ($this->connectTimeout > 0 ? microtime(true) + $this->connectTimeout : null);
      if ($deadline !== null) {
         $this->dialing++;
         $this->Event->defer($deadline, function () use ($Socket): void {
            $this->expire($Socket);
         });
      }
   }

   /**
    * Expire an async dial at its deadline.
    *
    * A dial that already resolved (a Connection was constructed, or the socket
    * was closed on failure) only releases its in-flight accounting; a dial
    * still connecting is cancelled and its socket closed.
    *
    * @param resource $Socket
    *
    * @return void
    */
   protected function expire ($Socket): void
   {
      // ! Every await() deadline pairs with exactly one expire()
      $this->dialing--;

      // ? Dial already resolved — nothing to cancel
      if (
         is_resource($Socket) === false
         || isSet($this->Connections->Connections[(int) $Socket])
      ) {
         $this->halt();

         return;
      }

      // @ Cancel the dial: it never became writable before its deadline
      $this->Event->del($Socket, Select::EVENT_CONNECT);
      fclose($Socket);
      $this->Connections->errors['connection']++;
      $this->Logger->log(warning: 'Unable to establish the TCP connection before its deadline.@\\;');

      $this->halt();
   }

   /**
    * Halt the event loop when no connection work remains.
    *
    * @return void
    */
   protected function halt (): void
   {
      // ? Live connections or in-flight dials keep the loop running
      if ($this->Connections->Connections !== [] || $this->dialing > 0) {
         return;
      }

      // ? An adopted reactor belongs to its host and must never be destroyed
      if ($this->owned === false) {
         return;
      }

      $this->Event->destroy();
   }

   public function stop (): void
   {
      $this->status = self::STATUS_STOPING;

      Display::show(Display::MESSAGE);

      $children = (string) count($this->Process->Children->PIDs);
      match ($this->Process->level) {
         'master' => $this->Logger->log(critical: "{$children} worker(s) stopped!@\\;"),
         'child' => null,
         default => null
      };

      exit(0);
   }
}
