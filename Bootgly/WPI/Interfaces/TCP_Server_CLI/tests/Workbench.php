<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\tests;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function fclose;
use function fwrite;
use function hrtime;
use function is_resource;
use function stream_set_blocking;
use function stream_socket_pair;
use Closure;
use ReflectionClassConstant;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Events;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;


require_once __DIR__ . '/Framer.php';
require_once __DIR__ . '/Loop.php';
require_once __DIR__ . '/Responder.php';
require_once __DIR__ . '/Wire.php';


/**
 * Shared workbench of the gathered-write specs: installs the loop double,
 * the `Framer` decoder and the `Responder` encoder as the server's, opens
 * real connections over a `Wire` or a socket pair, and puts back what it
 * replaced.
 *
 * Required (not autoloaded) by each spec that uses it, so the class is
 * declared once across the suite run.
 */
final class Workbench
{
   /** Runs `settle()` makes at most. */
   private const int ATTEMPTS = 5;

   /** The event-loop double installed as the server's loop. */
   public private(set) Loop $Loop;
   /** The decoder of the last connection opened — a fresh one per connection. */
   public private(set) Framer $Framer;

   /** @var array<int,Connection> The connections opened, closed by `restore()`. */
   private array $Connections = [];
   /** @var array<int,resource> The peer ends of the socket pairs, closed by `restore()`. */
   private array $peers = [];

   // # What the workbench replaced, put back by `restore()`
   private null|(Events&Loops&Scheduler) $Event;
   private null|Decoder $Decoder;
   private null|Encoder $Encoder;
   /** @var null|array<mixed> */
   private null|array $context;
   private int $timeout;
   private bool $stats;
   /** @var array<string,int> */
   private array $counters;


   public function __construct ()
   {
      // ! What the specs replace
      $this->Event = new ReflectionProperty(TCPServer::class, 'Event')->isInitialized()
         ? TCPServer::$Event
         : null;
      $this->Decoder = TCPServer::$Decoder;
      $this->Encoder = TCPServer::$Encoder;
      $this->context = new ReflectionProperty(TCPServer::class, 'context')->isInitialized()
         ? TCPServer::$context
         : null;
      $this->timeout = TCPServer::$connectionIdleTimeout;
      $this->stats = Connections::$stats;
      $this->counters = [
         'reads' => Connections::$reads,
         'read' => Connections::$read,
         'received' => Connections::$received,
         'writes' => Connections::$writes,
         'written' => Connections::$written,
         'sent' => Connections::$sent,
      ];

      // @ The doubles serve. A TLS context an earlier suite left would make
      //   every connection handshake, and an idle timeout would arm a
      //   reaping timer per connection.
      $this->Loop = new Loop;
      $this->Framer = new Framer;
      TCPServer::$Event = $this->Loop;
      TCPServer::$Decoder = $this->Framer;
      TCPServer::$Encoder = new Responder;
      TCPServer::$context = [];
      TCPServer::$connectionIdleTimeout = 0;
      Responder::reset();
   }

   /**
    * Open a connection over a fresh `Wire` that serves `$input` and accepts
    * the writes as `$script` says. A new exchange starts: a fresh `Framer`,
    * responses numbered from 1, no hooks.
    *
    * @param array<int,null|int> $script
    */
   public function connect (string $input, array $script = []): Connection
   {
      $this->renew();

      $Socket = Wire::open($input, $script);
      $Connection = new Connection($Socket, '127.0.0.1', 40100);
      $this->Connections[] = $Connection;

      return $Connection;
   }

   /**
    * Open a connection over one end of a socket pair, `$input` already sent
    * from the other end — the peer, returned beside it. A new exchange
    * starts, as with `connect()`.
    *
    * @return array{0:Connection,1:resource}
    */
   public function pair (string $input): array
   {
      $this->renew();

      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('The gathered-write workbench could not open a socket pair.');
      }
      [$Socket, $Peer] = $Pair;
      $this->peers[] = $Peer;
      stream_set_blocking($Socket, false);
      stream_set_blocking($Peer, false);
      fwrite($Peer, $input);

      $Connection = new Connection($Socket, '127.0.0.1', 40100);
      $this->Connections[] = $Connection;

      return [$Connection, $Peer];
   }

   /**
    * Run `$Scenario` until one run lasts less than the gather's age bound —
    * so no response of it was written early for its age, and what it
    * observes is exact — at most `ATTEMPTS` times; the last run stands
    * otherwise.
    *
    * @param Closure():array<string,mixed> $Scenario
    *
    * @return array<string,mixed>
    */
   public function settle (Closure $Scenario): array
   {
      $bound = (int) new ReflectionClassConstant(Packages::class, 'GATHER_NS')->getValue();

      // @@
      $attempt = 1;
      while (true) {
         $started = (int) hrtime(true);
         $outcome = $Scenario();

         // ?:
         if ((int) hrtime(true) - $started < $bound || $attempt >= self::ATTEMPTS) {
            return $outcome;
         }

         $attempt++;
      }
   }

   /**
    * Close every connection and peer the workbench opened, then put back
    * what it replaced.
    */
   public function restore (): void
   {
      // @@ A connection still open closes — its lingering and write
      //    deadline timers go with it — while its loop is still installed.
      foreach ($this->Connections as $Connection) {
         $Connection->close();
      }
      foreach ($this->peers as $Peer) {
         if (is_resource($Peer)) {
            fclose($Peer);
         }
      }
      $this->Connections = [];
      $this->peers = [];

      // @ Put back. A loop the server never had cannot be taken away (a
      //   typed static has no unset): the double stays, idle.
      if ($this->Event !== null) {
         TCPServer::$Event = $this->Event;
      }
      TCPServer::$Decoder = $this->Decoder;
      TCPServer::$Encoder = $this->Encoder;
      if ($this->context !== null) {
         TCPServer::$context = $this->context;
      }
      TCPServer::$connectionIdleTimeout = $this->timeout;
      Connections::$stats = $this->stats;
      Connections::$reads = $this->counters['reads'];
      Connections::$read = $this->counters['read'];
      Connections::$received = $this->counters['received'];
      Connections::$writes = $this->counters['writes'];
      Connections::$written = $this->counters['written'];
      Connections::$sent = $this->counters['sent'];
      Responder::reset();
   }

   /**
    * Start a new exchange: a fresh `Framer` as the server's decoder, the
    * responses numbered from 1, no hooks.
    */
   private function renew (): void
   {
      $this->Framer = new Framer;
      TCPServer::$Decoder = $this->Framer;
      Responder::reset();
   }
}
