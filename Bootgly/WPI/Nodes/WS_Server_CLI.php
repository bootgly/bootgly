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


use const STREAM_SOCK_DGRAM;
use function fclose;
use function is_resource;
use BackedEnum;
use Closure;
use InvalidArgumentException;

use Bootgly\ABI\Configs as Configuring;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Event;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Modules\WS\Server;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Relay;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


class WS_Server_CLI extends TCP_Server_CLI implements WS, Server
{
   // # Configs
   /** The Configs carrying the socket — host, port and workers. */
   protected const string TRANSPORT = WS_Server_CLI\Configs::class;
   /** @var array<int,class-string<Configuring>> Every Configs this node applies. */
   protected const array CONFIGS = [WS_Server_CLI\Configs::class];

   // * Config
   // ...inherited from TCP_Server_CLI

   // * Data
   // ...inherited from TCP_Server_CLI
   // # Hooks
   //   ServerStarted / ServerStopped are inherited from TCP_Server_CLI.
   //   Connected / Disconnected live on Session — they are fired from the
   //   decoder/encoder/session layer, which cannot depend on this node class.
   // # Cross-worker broadcast bus
   //   One datagram socketpair per worker, built on the master before fork so
   //   every worker (incl. SIGCHLD-recovered ones) inherits all ends.
   /** @var array<int, array<int, resource>> */
   protected array $buses = [];

   // * Metadata
   // ...inherited from TCP_Server_CLI
   // # Socket
   protected string $process = 'Bootgly_WS_Server';


   public function __construct (Modes $Mode = Modes::Daemon)
   {
      // \
      parent::__construct($Mode);

      // * Config
      $this->socket = $this->secure !== null
         ? 'wss'
         : 'ws';
      // @ Configure Logger
      $this->Logger = new Logger(channel: 'WS.Server.CLI', global: true);

      // ! A new server starts with no upgrade predicate, guards or origin
      //   allowlist (the slots are static); `on(HandshakeRequested)` sets the
      //   predicate in any order with `configure()`, and `configure()` applies
      //   `Guards` and `origins`.
      Handshake::$predicate = null;
      Handshake::$Guards = [];
      Handshake::$origins = [];

      // . Decoders, Encoders
      self::$Decoder = new Decoder_;
      // @ Shared, stateless frame decoder swapped in per-connection after the
      //   handshake (all per-connection state lives on the Session).
      Decoders::$Framing = new Decoder_Framing;

      switch ($Mode) {
         case Modes::Test:
            self::$Encoder = new Encoder_Testing;
            break;
         default:
            self::$Encoder = new Encoder_;
      }
   }

   /**
    * Configure the WebSocket Server.
    *
    * Every concern arrives as its own Configs value object, in any order:
    * `configure(new WS_Server_CLI\Configs(host: '0.0.0.0', port: 8080, workers: 4))`.
    *
    * @param Configuring ...$Configs One Configs per concern.
    *
    * @return self The WebSocket Server instance, for chaining.
    */
   public function configure (Configuring ...$Configs): self
   {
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
      // ? Anything else belongs to the transport — which also rejects it
      if ($Config instanceof WS_Server_CLI\Configs === false) {
         parent::adopt($Config);

         return;
      }

      parent::adopt($Config);

      // @ Resolve per-listener WebSocket scheme (`wss` when TLS, `ws` otherwise)
      foreach ($this->listeners as $index => $spec) {
         $this->listeners[$index]['scheme'] = ! empty($spec['secure'])
            ? 'wss'
            : 'ws';
      }

      if ($Config->host === '0.0.0.0') {
         $this->domain ??= 'localhost';
      }

      // * Config
      $this->socket = $this->secure !== null
         ? 'wss://'
         : 'ws://';

      // @ Session policy
      Session::$heartbeatInterval = $Config->heartbeatInterval;
      Session::$idleTimeout = $Config->idleTimeout;
      Session::$maxFrameSize = $Config->maxFrameSize;
      Session::$maxMessageSize = $Config->maxMessageSize;
      Session::$maxMessageWallTime = $Config->maxMessageWallTime;
      // @ Handshake policy
      Handshake::$subprotocols = $Config->subprotocols;
      Handshake::$compression = $Config->compression;
      Handshake::$Guards = $Config->Guards;
      Handshake::$origins = $Config->origins;
      // @ HTTP fallback for plain (non-upgrade) requests — e.g. the client page
      Handshake::$fallback = $Config->Fallback;
      // @ Connection-exhaustion caps
      if ($Config->maxConnections !== null) {
         self::$maxConnections = $Config->maxConnections;
      }
      if ($Config->maxConnectionsPerIP !== null) {
         self::$maxConnectionsPerIP = $Config->maxConnectionsPerIP;
      }
      if ($Config->headroom !== null) {
         self::$headroom = $Config->headroom;
      }
      // @ Memory budget: the worker ledger that also holds inbound WS bytes
      if ($Config->maxWorkerPendingBytes !== null) {
         self::$maxWorkerPendingBytes = $Config->maxWorkerPendingBytes;
      }
   }

   /**
    * Register an event handler for the WebSocket Server.
    *
    * @param Event&BackedEnum $Event The event to listen to.
    * @param Closure $Callback The event callback.
    *
    * @return self The WebSocket Server instance, for chaining.
    */
   public function on (
      Event & BackedEnum $Event,
      Closure $Callback
   ): self
   {
      if ($Event instanceof Events === false) {
         throw new InvalidArgumentException('Invalid WebSocket Server event.');
      }

      if (isset($this->Events[$Event->value])) {
         throw new InvalidArgumentException("The event '{$Event->value}' is already registered.");
      }
      $this->Events[$Event->value] = true;

      match ($Event) {
         Events::HandshakeRequested => Handshake::$predicate = $Callback,
         Events::Connected => Session::$onConnected = $Callback,
         Events::MessageReceived => $this->listen($Callback),
         Events::Disconnected => Session::$onDisconnected = $Callback,
         Events::ServerAdvertised => $this->onServerAdvertised = $Callback,
         Events::ServerStarted => $this->onServerStarted = $Callback,
         Events::ServerStopped => $this->onServerStopped = $Callback,
      };

      // :
      return $this;
   }

   private function listen (Closure $Callback): void
   {
      SAPI::$Handler = $Callback;
   }

   /**
    * Boot the Server API (honoring `Modes::Test`), or bail when no message
    * handler is wired. Overrides the base for the WS-specific error message.
    */
   protected function loading (): void
   {
      if (self::$Application) {
         self::$Application::boot(
            $this->Mode === Modes::Test
               ? Environments::Test
               : Environments::Production
         );
      }
      else if (isSet(SAPI::$Handler) === false) {
         $this->Logger->log(error: '@\;No message handler defined. Call on(Events::MessageReceived, ...) before start().@\;');
         exit(1);
      }
   }

   /**
    * Pre-fork setup: warn once on master start when authentication guards are
    * configured without an `origins` allowlist (H-WS-6), then build the
    * cross-worker broadcast bus — one datagram socketpair per worker
    * (close-on-exec where the platform allows), created on the master before
    * fork so every worker inherits all ends. A single worker needs no bus; one
    * the master cannot build is none at all, said once: broadcasts then reach
    * each worker's own members only.
    */
   protected function booting (): void
   {
      // ? Flag authentication guards configured without an Origin allowlist (H-WS-6).
      if (Handshake::$Guards !== [] && Handshake::$origins === []) {
         $this->Logger->log(
            warning: '@\;WS_Server_CLI has authentication Guards configured with no origins allowlist: browser handshakes from any Origin are accepted. List your page origins in `WS_Server_CLI\Configs(origins: [...])`.@\;'
         );
      }

      // ?
      if ($this->workers <= 1) {
         return;
      }

      // @@
      for ($worker = 0; $worker < $this->workers; $worker++) {
         $Pair = self::pair(STREAM_SOCK_DGRAM);
         if ($Pair === false) {
            foreach ($this->buses as $Built) {
               foreach ($Built as $End) {
                  fclose($End);
               }
            }
            $this->buses = [];
            $this->Logger->log(
               warning: '@\;The cross-worker broadcast bus could not be created: broadcasts reach only the members on the sender\'s own worker.@\;'
            );
            break;
         }
         $this->buses[$worker] = $Pair;
      }
   }

   /**
    * Per-worker wiring: attach this worker's cross-worker broadcast relay to the
    * event loop. No-op when running a single worker (no bus). Runs for both
    * initially-forked and SIGCHLD-recovered workers.
    */
   protected function wire (int $index): void
   {
      // @
      Relay::wire($this->buses, $index, $this->workers);
   }

   /**
    * A recycling worker's drain leaves the slot's cross-worker mailbox to the
    * replacement already serving the slot: read here, a broadcast meant for
    * the slot would reach this worker's emptied rooms instead. Its sessions
    * are closed with `1001 Going Away` by the transport, on every drain and
    * stop (`Session::retire()`). On a reload no replacement serves the slot:
    * its mailbox is read until this worker leaves, and a connection that never
    * sent a byte of its handshake is closed (`evict()`): it is no session yet,
    * so nothing else would end it before its idle timeout.
    */
   protected function shed (): void
   {
      // ? No replacement on a reload, and no worker serves until this one leaves
      if ($this->reloading) {
         $this->evict();

         return;
      }

      // @ The slot's mailbox belongs to its replacement now
      Relay::detach();
   }

   /**
    * Release the cross-worker bus before a hot reload execs the fresh image:
    * the fresh master builds its own, so this one must not survive the exec.
    */
   protected function unload (): void
   {
      // @
      $this->disband();

      parent::unload();
   }

   /**
    * Release the cross-worker bus on the master's orderly stop: its workers
    * are gone, and a master that lives on (Test mode) must not keep it.
    */
   protected function conclude (): void
   {
      // @ The bus of the stopped workers
      $this->disband();

      parent::conclude();
   }

   /**
    * Close every end of the cross-worker bus: the workers are gone (a stop),
    * or this image is about to be replaced (a reload).
    */
   private function disband (): void
   {
      // @@
      foreach ($this->buses as $Pair) {
         foreach ($Pair as $End) {
            if (is_resource($End)) {
               fclose($End);
            }
         }
      }
      $this->buses = [];
   }

   public static function boot (Environments $Environment): void
   {
      switch ($Environment) {
         case Environments::Test:
            // ! Test-suite wiring (Encoder_Testing dispatch + pretest) is implemented in Phase 7.
            self::$Encoder = new Encoder_Testing;
            break;
         default:
            self::$Encoder = new Encoder_;
      }
   }
}
