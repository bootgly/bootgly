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


use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const PHP_INT_MAX;
use function filter_var;
use function hrtime;
use function implode;
use function intdiv;
use function max;
use function min;
use function preg_match;
use function str_ends_with;
use function str_starts_with;
use function strpos;
use function substr;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Configs as Configuring;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI\Event;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Modules\WS\Client;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Client_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\WS_Client_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Client_CLI\Events;
use Bootgly\WPI\Nodes\WS_Client_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame;
use Bootgly\WPI\Nodes\WS_Client_CLI\Session;


/**
 * Native WebSocket client (RFC 6455 / RFC 7692), wire-compatible with
 * `WS_Server_CLI`. Connects over the TCP client transport, performs the upgrade
 * handshake, then exchanges masked frames with permessage-deflate, streaming
 * UTF-8 validation, fragmentation, ping/pong, and wss/TLS.
 *
 * ```php
 * $Client = new WS_Client_CLI();
 * $Client->configure(new WS_Client_CLI\Configs(host: '127.0.0.1', port: 8083));
 * $Client
 *    ->on(Events::Connected, fn (Session $S) => $S->send('hello'))
 *    ->on(Events::MessageReceived, fn (Session $S, Message $M) => print($M->payload))
 *    ->on(Events::Disconnected, fn (Session $S) => print('closed'));
 * $Client->connect('/');   // blocks: runs the event loop until the connection closes
 * ```
 */
class WS_Client_CLI extends TCP_Client_CLI implements WS, Client
{
   // # Configs
   /** The Configs carrying the socket — host and port. */
   protected const string TRANSPORT = Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [Configs::class];

   // * Config
   // ...inherited from TCP_Client_CLI

   // * Data
   protected bool $compression = true;
   // # Session policy (set by adopt(); read by Session + the frame decoder).
   //   Instance-scoped so multiple clients in one process do not share policy.
   public protected(set) int $heartbeatInterval = 0;
   public protected(set) int $maxFrameSize = 1048576;
   public protected(set) int $maxMessageSize = 8388608;
   // # Graceful close: maximum monotonic drain wait for the close frame.
   //   Zero means do not wait (force-close if the frame backpressures).
   public protected(set) float $closeTimeout = 5.0;
   // # Hooks (set by on(); fired by Session + the read loop). Instance-scoped so
   //   registering a handler on one client never clobbers another's.
   public private(set) null|Closure $onConnected = null;
   public private(set) null|Closure $onMessageReceived = null;
   public private(set) null|Closure $onDisconnected = null;
   // # Handshake policy
   protected int $handshakeTimeout = 10;    // seconds to receive + verify the 101 (0 = unbounded)
   // # Reconnect policy
   protected bool $reconnect = false;
   protected int $reconnectAttempts = 0;    // 0 = unlimited
   protected int $reconnectDelay = 1;       // base backoff (seconds)
   protected int $reconnectMaxDelay = 30;   // backoff cap (seconds)
   protected int $reconnectTimeout = 60;    // total monotonic time budget for the whole campaign (0 = unbounded)
   public null|Session $Session = null;
   protected Decoder_ $Decoder;
   protected Decoder_Framing $Framing;
   // # Handshake (armed by connect(), re-used on every re-dial)
   protected string $key = '';
   #[Secret]
   protected string $request = '';          // the encoded upgrade GET (its Authorization line included)
   protected string $URI = '/';
   /** @var array<string,string> */
   #[Secret(HTTP::SECRET_HEADERS)]
   protected array $headers = [];
   /** @var array<string> */
   protected array $subprotocols = [];      // offered subprotocols (validate the server's choice)

   // * Metadata
   protected int $armed = 0;                // origin the handshake was armed for (its URI and headers go to no other)
   protected int $attempt = 0;              // consecutive reconnect attempts (reset on connect)
   protected int $scheduled = 0;            // number of the reconnection its timer will make (0 = none waits)
   private static int $schedules = 0;       // reconnections scheduled so far, which number them
   protected bool $cancelled = false;       // the application gave up the campaign (`cancel()`)
   protected int $reconnectStartedAt = 0;   // monotonic nanoseconds when the current reconnect campaign began (0 = idle)
   protected bool $wired = false;
   // # Concurrency (open()/run() — many clients on one shared loop)
   protected static bool $multi = false;    // concurrent mode active (set by open(), cleared by connect()/run())
   protected static int $open = 0;          // live concurrently-opened connections
   /** First open()ed client — later ones adopt its reactor so run() pumps ONE loop. */
   protected static null|self $Leader = null;
   /** True while this client runs on an adopted (leader) reactor instead of its own. */
   protected bool $adopted = false;


   public function __construct (int $mode = self::MODE_DEFAULT)
   {
      // \
      parent::__construct($mode);

      // @ Resolve names on the reactor (a parked lookup on a worker), never inside the socket call
      $this->Resolution = new DNS_Client_CLI()->resolve(...);

      // @ Configure Logger
      $this->Logger = new Logger(channel: 'WS.Client.CLI');

      // . Decoders (handshake response, then frame stream)
      $this->Decoder = new Decoder_;
      $this->Framing = new Decoder_Framing;
   }

   /**
    * Configure the WebSocket Client.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new WS_Client_CLI\Configs(host: '127.0.0.1', port: 8083))`.
    *
    * Another host, port or TLS options are another origin. A session already open goes on with
    * the previous one, but the client does not reconnect: the URI and the headers given to
    * `connect()`, credentials included, were for that origin. `connect()` returns when the
    * session drops; call it again for the new origin.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @return self The WebSocket Client instance, for chaining.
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

      // @ Auto-set peer_name for hostname verification if secure transport is enabled.
      if ($secure !== null && ! isSet($secure['peer_name'])) {
         $secure['peer_name'] = str_starts_with($host, '[')
            && str_ends_with($host, ']')
            && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? substr($host, 1, -1)
            : $host;
      }

      $this->point($Config, $secure);

      // @ permessage-deflate offer toggle.
      $this->compression = $Config->compression;
      // @ Handshake policy — bound the wait for the server's 101 so a peer that
      //   accepts TCP but never answers the upgrade cannot stall the loop forever.
      $this->handshakeTimeout = $Config->handshakeTimeout;
      $this->closeTimeout = max(0.0, $Config->closeTimeout);
      // @ Reconnect policy — auto re-dial with capped exponential backoff after an
      //   abrupt drop. Graceful closes (user/server close, fault) never reconnect.
      $this->reconnect = $Config->reconnect;
      $this->reconnectAttempts = $Config->reconnectAttempts;
      $this->reconnectDelay = $Config->reconnectDelay;
      $this->reconnectMaxDelay = $Config->reconnectMaxDelay;
      $this->reconnectTimeout = $Config->reconnectTimeout;

      // @ Session policy (instance-scoped)
      $this->heartbeatInterval = $Config->heartbeatInterval;
      $this->maxFrameSize = $Config->maxFrameSize;
      $this->maxMessageSize = $Config->maxMessageSize;
   }

   /**
    * Register an event handler for the WebSocket Client.
    *
    * @param Event&BackedEnum $Event The event to listen to.
    * @param Closure $Callback The event callback.
    *
    * @return self The WebSocket Client instance, for chaining.
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback
   ): self
   {
      if ($Event instanceof Events === false) {
         throw new InvalidArgumentException('Invalid WebSocket Client event.');
      }

      if (isSet($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }
      $this->Events[$Event->value] = true;

      match ($Event) {
         Events::Connected => $this->onConnected = $Callback,
         Events::MessageReceived => $this->onMessageReceived = $Callback,
         Events::Disconnected => $this->onDisconnected = $Callback,
      };

      // :
      return $this;
   }

   /**
    * Open a WebSocket connection: arm the upgrade request, dial the server, and
    * run the event loop until the connection closes (blocking).
    *
    * Overrides the inherited arg-less TCP `connect()` — the added parameters are
    * all optional, so the override stays substitutable.
    *
    * @param array<string,string> $headers Extra request headers (e.g. `Origin`, `Authorization`).
    * @param array<string> $subprotocols Subprotocols to offer, in preference order.
    *
    * @return resource|false The connected socket, or false on dial failure.
    */
   public function connect (string $URI = '/', #[SensitiveParameter] array $headers = [], array $subprotocols = [])
   {
      // ! Single blocking connection — an abrupt drop reconnects (if enabled) and a
      //   graceful close tears down the whole loop so this call returns.
      self::$multi = false;

      // ? A former follower must never pump (or destroy) the old shared loop
      if ($this->adopted) {
         $this->adopted = false;
         $this->Event = new Select($this->Connections); // @phpstan-ignore-line
      }

      // ! Arm the handshake template — re-used on every (re)dial.
      $this->URI = $URI;
      $this->headers = $headers;
      $this->subprotocols = $subprotocols;
      $this->armed = $this->origin;
      $this->attempt = 0;
      $this->scheduled = 0;
      $this->cancelled = false;
      $this->reconnectStartedAt = 0;
      // ? The session of an earlier call is over: a late close() on it gives up nothing of this one
      if ($this->Session?->disconnected) {
         $this->Session->closing = true;
      }
      $this->wire();

      // @ Install the SIGALRM handler so the liveness supervisor + reconnect
      //   backoff timers can run under a direct connect() (no fork installs it);
      //   without it an alarm would terminate the process with signal 14.
      Timer::init(function () { Timer::tick(); });

      // @ Dial. On failure, retry with backoff when reconnect is enabled, else bail.
      $Socket = $this->dial();
      if ($Socket === false) {
         // ? Or another origin was configured while it waited: nothing to dial again
         if ($this->reconnect === false || $this->armed !== $this->origin) {
            return false;
         }
         $this->retry();
         // ? Another origin was configured since that check: nothing waits, and nothing would end the loop
         if ($this->scheduled === 0) {
            return false;
         }
      }

      // @@ Re-enable + run the event loop until the connection closes (and, when
      //   reconnect is on, until the attempt budget is exhausted). A prior
      //   connection on this shared loop may have stopped it via destroy().
      $this->Event->loop = true; // @phpstan-ignore-line (property on the Select impl)
      $this->Event->loop();

      // :
      return $Socket;
   }

   /**
    * Open a WebSocket connection WITHOUT running the event loop (non-blocking) — for
    * driving SEVERAL clients concurrently on one shared loop. Usage: construct every
    * client, call open() on each, then run() once. Reconnect does not apply here; an
    * abrupt drop simply removes the client from the shared loop.
    *
    * @param array<string,string> $headers Extra request headers (e.g. `Origin`, `Authorization`).
    * @param array<string> $subprotocols Subprotocols to offer, in preference order.
    *
    * @return resource|false The connected socket, or false on dial failure.
    */
   public function open (string $URI = '/', #[SensitiveParameter] array $headers = [], array $subprotocols = [])
   {
      // ! Concurrent mode — the shared loop stops only when the LAST connection
      //   closes (see the onClientDisconnect router).
      self::$multi = true;

      // ! Shared loop: the first open()ed client leads; later ones adopt its
      //   reactor so every concurrent socket lands in the loop run() pumps.
      if (self::$Leader === null) {
         self::$Leader = $this;
      }
      else if (self::$Leader !== $this) {
         $this->adopted = true;
         $this->Event = self::$Leader->Event;
      }

      // ! Arm the handshake template.
      $this->URI = $URI;
      $this->headers = $headers;
      $this->subprotocols = $subprotocols;
      $this->armed = $this->origin;
      $this->attempt = 0;
      $this->scheduled = 0;
      $this->cancelled = false;
      $this->reconnectStartedAt = 0;
      // ? The session of an earlier call is over: a late close() on it gives up nothing of this one
      if ($this->Session?->disconnected) {
         $this->Session->closing = true;
      }
      $this->wire();

      // @ Install the SIGALRM handler for the per-session liveness supervisors.
      Timer::init(function () { Timer::tick(); });

      // @ Dial without running the loop; count the live connection for run().
      try {
         $Socket = $this->dial();
      }
      catch (Throwable $Throwable) {
         if (self::$Leader === $this && self::$open === 0) {
            self::$Leader = null;
            self::$multi = false;
         }
         else if ($this->adopted) {
            $this->adopted = false;
            $this->Event = new Select($this->Connections); // @phpstan-ignore-line
         }

         throw $Throwable;
      }

      if ($Socket !== false) {
         self::$open++;
      }
      else if (self::$Leader === $this && self::$open === 0) {
         // ? A failed leader with no live followers must not stay pinned:
         //   a later, unrelated open() group would adopt a dead reactor
         self::$Leader = null;
         self::$multi = false;
      }
      else if ($this->adopted) {
         // ? A failed follower releases the adopted reactor immediately
         $this->adopted = false;
         $this->Event = new Select($this->Connections); // @phpstan-ignore-line
      }

      // :
      return $Socket;
   }

   /**
    * Run the shared event loop until every concurrently-opened connection (open())
    * has closed. Pairs with open(); returns once the last one is gone.
    */
   public static function run (): void
   {
      // ? Nothing opened — nothing to run; release the concurrency latch.
      if (self::$open <= 0 || self::$Leader === null) {
         self::$multi = false;
         self::$Leader = null;
         return;
      }

      self::$Leader->Event->loop = true; // @phpstan-ignore-line (property on the Select impl)
      self::$Leader->Event->loop();

      self::$multi = false;
      self::$Leader = null;
   }

   /**
    * Generate a fresh nonce, build the upgrade request, and dial the server.
    * Re-used by connect() and the reconnect backoff timer.
    *
    * @return resource|false The connected socket, or false on dial failure.
    */
   private function dial ()
   {
      $this->key = Handshake::generate();
      $this->request = $this->build($this->URI, $this->headers, $this->subprotocols);

      // @ parent::connect() creates the Connection, which fires onClientConnect
      //   (queues the upgrade GET) inside its constructor.
      $Socket = parent::connect();

      // @ Arm the handshake deadline — a peer that accepts TCP but never answers
      //   the upgrade must not stall the event loop forever. Expiring counts as a
      //   handshake reject (graceful close), so it never triggers a reconnect.
      if ($Socket !== false && $this->handshakeTimeout > 0) {
         $Session = $this->Session;
         $this->defer($this->handshakeTimeout, function () use ($Session): void {
            if ($Session === null || $Session->established || $Session->disconnected) {
               return;
            }

            $Session->closing = true;
            $Session->disconnect();
            $Session->Connection->close();
         });
      }

      // :
      return $Socket;
   }

   /**
    * Schedule an auto-reconnect with capped exponential backoff, or stop the
    * event loop once the attempt budget is exhausted, another origin is configured
    * or the application gave the reconnection up.
    */
   protected function retry (): void
   {
      // ? Given up while the client was dialing
      if ($this->cancelled) {
         $this->Event->destroy();
         return;
      }

      // ? Another origin was configured: the armed request, credentials included, is not for it
      if ($this->armed !== $this->origin) {
         $this->Logger->log(warning: 'Not reconnecting: another origin was configured.@\\;');
         $this->Event->destroy();
         return;
      }

      // ? Scheduled already: a TLS handshake that fails closes its connection, whose disconnect
      //   hook comes here, and ends the dial, whose caller does too
      if ($this->scheduled !== 0) {
         return;
      }

      // ! Stamp the campaign start on its first attempt, so the monotonic budget
      //   below measures the whole reconnect campaign (not a single backoff).
      //   $attempt is reset to 0 on every successful (re)connection, so each new
      //   campaign re-stamps here.
      if ($this->attempt === 0) {
         $this->reconnectStartedAt = (int) hrtime(true);
      }

      // ? Budget exhausted (attempt cap) — give up and end the loop.
      if ($this->reconnectAttempts > 0 && $this->attempt >= $this->reconnectAttempts) {
         $this->Event->destroy();
         return;
      }

      // ? Budget exhausted (monotonic campaign timeout) — give up even under unlimited
      //   attempts, so a permanently dead port (connection refused forever) cannot re-dial endlessly.
      if ($this->reconnectTimeout > 0) {
         $budget = $this->reconnectTimeout > intdiv(PHP_INT_MAX, 1_000_000_000)
            ? PHP_INT_MAX
            : $this->reconnectTimeout * 1_000_000_000;
         if (((int) hrtime(true) - $this->reconnectStartedAt) >= $budget) {
            $this->Event->destroy();
            return;
         }
      }

      // @ Capped exponential backoff, in whole seconds (>= 1s, the SIGALRM
      //   granularity of the static Timer), on the client's timer owner.
      $delay = (int) min(
         $this->reconnectMaxDelay,
         $this->reconnectDelay * (2 ** min($this->attempt, 16))
      );
      if ($delay < 1) {
         $delay = 1;
      }
      $this->attempt++;
      $this->Logger->log(debug: "Reconnecting (attempt {$this->attempt}) in {$delay}s...@\\;");

      $scheduled = ++self::$schedules;
      $this->scheduled = $scheduled;
      $this->defer($delay, function () use ($scheduled): void {
         // ? The client was asked to connect again meanwhile: this campaign is over
         if ($this->scheduled !== $scheduled) {
            return;
         }
         $this->scheduled = 0;

         if ($this->armed !== $this->origin || $this->dial() === false) {
            $this->retry();
         }
      });
   }

   /**
    * Give up the reconnection after a session dropped: the event loop ends, and `connect()`
    * returns. One that waits is not made. One the client is dialing ends with its dial, and the
    * connection it opens, if any, is closed. Called by `Session->close()`.
    *
    * @param Session $Session The session that dropped; one the client has replaced since changes nothing.
    */
   public function cancel (Session $Session): void
   {
      // ?
      if ($this->Session !== $Session) {
         return;
      }

      $this->cancelled = true;
      // ? Nothing waits: the client is dialing, or the Disconnected hook runs, before anything is
      //   scheduled. Whatever comes next finds it cancelled
      if ($this->scheduled === 0) {
         return;
      }

      $this->scheduled = 0;
      $this->Event->destroy();
   }

   /**
    * Run a task once, `$seconds` from now, on the client's one timer owner:
    * its event loop when the loop offers recurring timers (`Repeating` — the
    * session supervisor rides it too), the static `Timer` otherwise.
    *
    * @param int $seconds Whole seconds to wait.
    * @param Closure():void $Task
    */
   private function defer (int $seconds, Closure $Task): void
   {
      $Loop = $this->Event;
      if ($Loop instanceof Repeating) {
         // ! Monotonic nanoseconds; capped so the deadline stays an integer
         $Loop->defer(
            (int) hrtime(true) + min($seconds, 1_000_000_000) * 1_000_000_000,
            $Task
         );

         return;
      }

      Timer::add(interval: $seconds, handler: $Task, persistent: false);
   }

   /**
    * Build the RFC 6455 upgrade GET request.
    *
    * @param array<string,string> $headers
    * @param array<string> $subprotocols
    */
   private function build (string $URI, #[SensitiveParameter] array $headers, array $subprotocols): string
   {
      // ? Reject CR/LF injection and malformed tokens — fail locally with a clear
      //   error rather than emit a corrupt or attacker-shaped request head (the
      //   demo feeds the URI/headers from environment variables).
      $token = '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/';
      if (preg_match('/[\r\n]/', $URI) === 1 || strpos($URI, ' ') !== false) {
         throw new InvalidArgumentException('Invalid request URI: CR/LF and spaces are not allowed.');
      }
      foreach ($headers as $name => $value) {
         if (preg_match($token, $name) !== 1) {
            throw new InvalidArgumentException("Invalid header name: '{$name}'.");
         }
         if (preg_match('/[\r\n]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid value for header '{$name}': CR/LF is not allowed.");
         }
      }
      foreach ($subprotocols as $subprotocol) {
         if (preg_match($token, $subprotocol) !== 1) {
            throw new InvalidArgumentException("Invalid subprotocol token: '{$subprotocol}'.");
         }
      }

      // @ Host header: include the port unless it is the scheme default.
      $host = (string) $this->host;
      $port = (int) $this->port;
      $defaultPort = $this->secure !== null
         ? 443
         : 80;
      $authority = $port === $defaultPort
         ? $host
         : "{$host}:{$port}";

      $request = "GET {$URI} HTTP/1.1\r\n"
         . "Host: {$authority}\r\n"
         . "Upgrade: websocket\r\n"
         . "Connection: Upgrade\r\n"
         . "Sec-WebSocket-Key: {$this->key}\r\n"
         . "Sec-WebSocket-Version: 13\r\n";

      // @ Subprotocol offer.
      if ($subprotocols !== []) {
         $request .= 'Sec-WebSocket-Protocol: ' . implode(', ', $subprotocols) . "\r\n";
      }
      // @ permessage-deflate offer.
      if ($this->compression) {
         $request .= 'Sec-WebSocket-Extensions: ' . Handshake::offer() . "\r\n";
      }
      // @ Caller-supplied headers (Origin, Authorization, ...).
      foreach ($headers as $name => $value) {
         $request .= "{$name}: {$value}\r\n";
      }

      // :
      return "{$request}\r\n";
   }

   /**
    * Wire the connect/write/read/disconnect callbacks on the event loop.
    * Idempotent — only wires once.
    */
   private function wire (): void
   {
      if ($this->wired) {
         return;
      }
      $this->wired = true;

      // @ Instance-agnostic routers — each callback resolves the owning client from
      //   the Connection back-ref, so ONE shared closure serves N concurrent
      //   connections (each WS_Client_CLI owns exactly one connection + Session).

      // @ On TCP connect: create the session and queue the upgrade GET.
      $this->onClientConnect = function ($Socket, $Connection) {
         if ($Connection->Client instanceof self === false) {
            return;
         }
         $Client = $Connection->Client;

         // ? Another origin was configured between the request and its dial, by a signal handler
         if ($Client->armed !== $Connection->origin) {
            $Connection->close();

            return;
         }

         $Session = new Session($Connection, $Client->key, $Client);
         // @ Carry what we offered so the decoder can reject unoffered choices.
         $Session->offeredSubprotocols = $Client->subprotocols;
         $Session->offeredCompression = $Client->compression;
         $Dropped = $Client->Session;
         $Client->Session = $Session;
         // ? The application closed the session that dropped while this dial waited: no session
         //   begins. From here on, it closes this one
         if ($Client->cancelled) {
            $Client->Session = $Dropped;
            $Connection->close();

            return;
         }

         $Connection->output = $Client->request;
         $Client->Event->add($Socket, $Client->Event::EVENT_WRITE, $Connection);
      };

      // @ After the request flushes, switch the socket to reading the response.
      $this->onDataWrite = function ($Socket, $Connection) {
         $Owner = $Connection->Client;
         if ($Owner !== null) {
            $Owner->Event->del($Socket, $Owner->Event::EVENT_WRITE);
         }

         if ($Owner instanceof self) {
            $Session = $Owner->Session;
            if ($Session !== null && $Session->closeAfterWrite) {
               $Session->closeAfterWrite = false;
               $Session->disconnect();
               $Connection->close();

               return;
            }
         }

         if ($Owner !== null) {
            $Owner->Event->add($Socket, $Owner->Event::EVENT_READ, $Connection);
         }

         // @ Answer the latest server ping parked while output was
         //   backpressured — once, now that the queue drained (§5.5.3)
         if ($Owner instanceof self && $Owner->Session?->pong !== null) {
            $payload = $Owner->Session->pong;
            $Owner->Session->pong = null;
            $Owner->Session->deliver(Frame::encode(WS::OPCODE_PONG, $payload));
         }
      };

      // @ On read: drive the handshake → framing decode loop.
      $this->onDataRead = function ($Socket, $Connection) {
         if ($Connection->Client instanceof self === false) {
            return;
         }
         $Client = $Connection->Client;

         $Session = $Client->Session;
         if ($Session === null || $Session->disconnected) {
            return;
         }

         // @ Prepend any carried partial-frame bytes from a previous read.
         $buffer = $Session->carry . $Connection->input;
         $Session->carry = '';

         while ($buffer !== '') {
            $Decoder = $Session->established
               ? $Client->Framing
               : $Client->Decoder;
            $result = $Decoder->decode($Session, $buffer);

            // ? Incomplete — buffer and wait for more bytes.
            if ($result === null) {
               $Session->carry = $buffer;
               break;
            }

            $consumed = $result['consumed'];

            // ? Handshake response invalid — drop the TCP connection (no reconnect).
            if (isSet($result['fail'])) {
               // @ Every refusal reason is a framework string (no peer bytes)
               $Client->Logger->log(warning: "Handshake refused: {$result['fail']}@\\;");
               $Session->closing = true;
               $Session->disconnect();
               $Connection->close();
               return;
            }

            // ? Close received/sent or protocol fault — tear down.
            if (isSet($result['stop'])) {
               // Session::close() may be waiting for a backpressured close
               // frame to drain; its write-completion router owns teardown.
               if ($Session->closeAfterWrite === false) {
                  $Connection->close();
               }
               return;
            }

            // ? 101 verified — establish (fires Connected), then decode any
            //   frames coalesced into this same read with the frame decoder.
            if (isSet($result['established'])) {
               $buffer = substr($buffer, $consumed);
               $Client->attempt = 0;   // reset the backoff after a successful (re)connection
               $Client->reconnectStartedAt = 0;
               $Session->establish();
               continue;
            }

            // ? A complete message — surface it to the handler.
            if (isSet($result['message'])) {
               $buffer = substr($buffer, $consumed);
               $Message = $Session->Message;
               $Session->Message = null;
               if ($Client->onMessageReceived !== null && $Message !== null) {
                  ($Client->onMessageReceived)($Session, $Message);
               }
               continue;
            }

            // ? Control handled / intermediate fragment — advance and continue.
            if ($consumed <= 0) {
               $Session->carry = $buffer;
               break;
            }
            $buffer = substr($buffer, $consumed);
         }
      };

      // @ On TCP disconnect: fire the Disconnected hook, then either schedule a
      //   reconnect (abrupt drop + reconnect enabled) or stop the event loop so
      //   the blocking connect() returns.
      $this->onClientDisconnect = function ($Connection) {
         if ($Connection->Client instanceof self === false) {
            return;
         }
         $Client = $Connection->Client;

         $Session = $Client->Session;
         // ? A connection that ended before its session began (a TLS handshake that failed): the one
         //   the client holds is of an earlier connection, and says nothing of this one
         if ($Session?->Connection !== $Connection) {
            $Session = null;
         }
         $Session?->disconnect();

         // ? Concurrent mode (open()/run()): drop this connection and stop the
         //   shared loop only when the LAST one closes. No per-client reconnect.
         if (self::$multi) {
            self::$open--;
            if (self::$open <= 0) {
               $Client->Event->loop = false; // @phpstan-ignore-line (property on the Select impl)
            }
            return;
         }

         // ? Single blocking connect(): reconnect only on an abrupt transport drop —
         //   not after a graceful close (user/server close frame, protocol fault, or
         //   handshake reject, which set Session->closing). Given up, retry() ends the loop.
         if ($Client->reconnect && ($Session === null || $Session->closing === false)) {
            $Client->retry();
         }
         else {
            $Client->Event->destroy();
         }
      };
   }

   /**
    * Tear down this client for reuse / test isolation: drop the current session,
    * clear the transport callbacks this client wired and leave any adopted
    * shared reactor. Instance hooks (`on*`) and policy persist — a subsequent
    * `connect()` re-wires.
    */
   public function reset (): void
   {
      $this->Session = null;
      $this->wired = false;

      $this->onClientConnect = null;
      $this->onClientDisconnect = null;
      $this->onDataRead = null;
      $this->onDataWrite = null;

      // ? A former follower gets its own reactor back
      if ($this->adopted) {
         $this->adopted = false;
         $this->Event = new Select($this->Connections); // @phpstan-ignore-line
      }
   }
}
