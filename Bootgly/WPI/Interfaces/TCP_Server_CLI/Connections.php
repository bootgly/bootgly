<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;

#use const PHP_EOL;


use function array_fill_keys;
use function count;
use function explode;
use function fclose;
use function is_resource;
use function max;
use function min;
use function spl_object_id;
use function str_starts_with;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function substr;
use function time;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI;
use Bootgly\WPI\Connections\Packages;
use Bootgly\WPI\Connections\Peer;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


class Connections implements WPI\Connections
{
   // * Config
   public Server $Server;

   public null|float $timeout;

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class, global: true);
         }

         return $this->Logger;
      }
   }
   // ...

   // * Metadata
   // @ Remote
   //   Declaration defaults mirror the constructor: transport code (e.g.
   //   `Packages::reading()`, `Packages::fail()`) reads these statics
   //   unconditionally, so they must be readable in processes that never
   //   construct a server (socketless tests, tooling).
   /** @var array<int,Connection> */
   public static array $Connections = [];
   // @ Limiter
   /** @var array<string,bool> */
   public static array $blacklist = [];
   /** @var array<string,int> Live admitted-connection count per peer IP (audit F-2). */
   public static array $ipConnections = [];
   /** Live admitted TLS connections that have not completed their handshake. */
   public static int $pendingHandshakes = 0;
   // @ Stats
   public static bool $stats = false;
   // Connections
   public int $connections;
   // Errors
   /** @var array<string,int> */
   public static array $errors = [
      'connection' => 0,
      'read' => 0,
      'write' => 0
   ];
   // Packages
   public static int $reads = 0;
   public static int $writes = 0;
   public static int $read = 0;
   public static int $written = 0;
   // @ Totals — monotonic for the worker's life, read by the transport probe
   //   (`collectors`): `stats reset` never zeroes them. Admission and
   //   closing bump them on every path (one increment per connection); the
   //   byte totals ride the `$stats` branches, so they move only while
   //   `$stats` is on — the worker turns it on when collectors are on.
   /** Connections registered since the worker booted (a `loop` shed included). */
   public static int $accepted = 0;
   /** Registered connections closed since the worker booted. */
   public static int $closed = 0;
   /** @var array<string,int> Connections refused, by reason (`REFUSALS`). */
   public static array $refused = [
      'accept' => 0, 'peer' => 0, 'blacklist' => 0, 'capacity' => 0,
      'headroom' => 0, 'ip' => 0, 'handshakes' => 0, 'loop' => 0
   ];
   /** Bytes read from clients while `$stats` is on. */
   public static int $received = 0;
   /** Bytes written to clients while `$stats` is on. */
   public static int $sent = 0;
   // @ Supervision
   //   The periodic checks of a worker's connections — the idle expiration,
   //   a WebSocket session's supervisor — ride one sweep, run once a second
   //   on the worker's event loop when it offers recurring timers: one
   //   wakeup for the whole worker, whatever the number of connections.
   /** @var array<int,Connection> Connections with a periodic check, by object id. */
   private static array $Supervised = [];
   /** The loop the sweep runs on; null while none runs in this process. */
   private static null|Repeating $Sweeper = null;
   // The sweep's own timer on that loop; 0 while the worker's ticker runs it
   private static int $sweep = 0;
   // @ Status
   public const int STATUS_INITIAL = 0;
   public const int STATUS_CONNECTING = 1;
   public const int STATUS_ESTABLISHED = 2;
   public const int STATUS_CLOSING = 4;
   public const int STATUS_CLOSED = 8;
   // # Accept
   //   At most this many connections are accepted per listener readiness:
   //   enough to drain a burst in a few passes, bounded so a flood cannot
   //   hold one pass on admissions alone.
   protected const int ACCEPTS = 64;
   /**
    * Why a connection was refused: `accept` (the accept of the connection a
    * listener readiness reported failed, e.g. out of descriptors, or an
    * accepted socket could not be set up or built; the empty backlog that
    * ends a drain is no refusal), `peer` (the peer's address could not be
    * read), `blacklist`,
    * `capacity` (`maxConnections`), `headroom` (the selector's reserve),
    * `ip` (`maxConnectionsPerIP`), `handshakes` (`maxPendingHandshakes`),
    * `loop` (the event backend refused the socket — counted after the
    * connection was registered, so it is also accepted and closed).
    *
    * @var list<string>
    */
   public const array REFUSALS = [
      'accept', 'peer', 'blacklist', 'capacity', 'headroom', 'ip', 'handshakes', 'loop'
   ];

   public Packages $Packages;


   public function __construct (Server &$Server)
   {
      $this->Server = $Server;

      // * Config
      $this->timeout = 5;

      // * Data
      // ..

      // * Metadata
      // @ Remote
      self::$Connections = []; // Connections peers
      // @ Supervision
      self::$Supervised = [];
      self::$Sweeper = null;
      self::$sweep = 0;
      // @ Limiter
      self::$blacklist = [];   // Connections blacklist defined by limit methods
      self::$ipConnections = []; // Live admitted-connection count per peer IP
      self::$pendingHandshakes = 0;
      // @ Stats
      // ! Off by default: 4 static increments per request, only consumed by
      //   the `stats` command — which lazily enables collection when first
      //   invoked. Connection idle expiration does NOT depend on this flag
      //   (it is gated by `Connection->expiration` and fed by the always-on
      //   `Connection->writes` counter).
      self::$stats = false;
      // Connections
      $this->connections = 0;  // Connections count
      // Errors
      self::$errors = [
         'connection' => 0,  // Socket Connection errors
         'read' => 0,        // Socket Reading errors
         'write' => 0        // Socket Writing errors
         // 'except' => 0
      ];
      // Packages
      self::$reads = 0;        // Socket Read count
      self::$writes = 0;       // Socket Write count
      self::$read = 0;         // Socket Reads in bytes
      self::$written = 0;      // Socket Writes in bytes
      // Totals — a fresh registry starts them again
      self::$accepted = 0;
      self::$closed = 0;
      self::$refused = array_fill_keys(self::REFUSALS, 0);
      self::$received = 0;
      self::$sent = 0;
   }
   public function __get (string $name): mixed
   {
      // Remove @ in name if exists (eg.: @connections -> connections)
      if (str_starts_with($name, '@')) {
         $name = substr($name, 1);
      }

      CLI->Commands->route([
         __CLASS__,
         ...explode(" ", $name)
      ], From: $this->Server);

      return null;
   }

   /**
    * May a new connection from `$ip` be admitted under the configured
    * concurrency ceilings? (audit F-2)
    *
    * Returns false when accepting it would reach the global ceiling
    * (`Server::$maxConnections`), the selector ceiling that keeps
    * `Server::$headroom` entries free for the worker's own dependency waits
    * (`Select::CAPACITY` minus the headroom), or this peer's per-IP ceiling
    * (`Server::$maxConnectionsPerIP`, opt-in). The global and per-IP ceilings
    * are disabled by a 0 value. Mirrors `Connection::check()` (true = proceed) and is isolated so
    * it is unit-testable without a live socket. The boolean view of the
    * ceilings `classify()` names, kept as public API: the accept path
    * (`admit()`, the drain's guard in `connect()`) consults `classify()`.
    */
   public static function check (string $ip): bool
   {
      // :
      return self::classify($ip) === null;
   }
   /**
    * Name the ceiling a new connection would be refused for: `capacity`,
    * `headroom` or, given its peer's `$ip`, `ip`; null when none is reached.
    * Without an `$ip` only the worker-wide ceilings are consulted.
    */
   private static function classify (null|string $ip = null): null|string
   {
      // ?: Global ceiling.
      if (
         Server::$maxConnections > 0
         && count(self::$Connections) >= Server::$maxConnections
      ) {
         return 'capacity';
      }

      // ?: Selector headroom: a client holds at most one read and one write
      //    entry, so capping the census keeps the reserve free in both tables
      //    for the worker's own dependency waits (the listener and a WS relay
      //    take theirs from it). Clamped so a worker always admits clients.
      if (count(self::$Connections) >= Select::CAPACITY - min(max(0, Server::$headroom), Select::CAPACITY - 2)) {
         return 'headroom';
      }

      // ?: Per-IP ceiling (opt-in; 0 = unlimited, reverse-proxy-safe default).
      if (
         $ip !== null
         && Server::$maxConnectionsPerIP > 0
         && (self::$ipConnections[$ip] ?? 0) >= Server::$maxConnectionsPerIP
      ) {
         return 'ip';
      }

      // :
      return null;
   }

   // Accept connection from client / Open connection with client / Connect with client
   /**
    * Put a connection under the worker's supervision sweep: once a second,
    * `sweep()` runs `Connection::inspect()` on every connection whose
    * periodic check is due.
    *
    * @return bool False when the worker's loop offers no recurring timers —
    *              the connection is not supervised here.
    */
   public static function supervise (Connection $Connection): bool
   {
      $Loop = Server::$Event ?? null;
      // ?:
      if ($Loop instanceof Repeating === false) {
         return false;
      }

      // ? A loop nobody sweeps yet — one driven without the worker's ticker —
      //   gets a timer of its own, armed once
      if (self::$Sweeper !== $Loop) {
         // ! Connections supervised on another loop are not this one's
         self::$Supervised = [];
         self::$sweep = $Loop->repeat(1.0, self::sweep(...));
         self::$Sweeper = $Loop;
      }

      self::$Supervised[spl_object_id($Connection)] = $Connection;

      // :
      return true;
   }
   /**
    * Take a connection off the worker's supervision sweep.
    */
   public static function release (Connection $Connection): void
   {
      unset(self::$Supervised[spl_object_id($Connection)]);
   }
   /**
    * Run the periodic check of every supervised connection that is due.
    *
    * Called once a second by whoever keeps that cadence on the worker's
    * loop: the worker's own ticker — which thereby owns the sweep, so no
    * second timer wakes the loop — or the timer `supervise()` arms on a loop
    * driven without one.
    */
   public static function sweep (): void
   {
      // ? Whoever runs the sweep on a loop owns it there: a connection
      //   supervised from now on joins it instead of arming a timer
      $Loop = Server::$Event ?? null;
      if ($Loop instanceof Repeating && self::$Sweeper !== $Loop) {
         self::$Supervised = [];
         self::$Sweeper = $Loop;
         self::$sweep = 0;
      }

      $now = time();

      // @@ A check may close its connection, or another one: the walk is over
      //    the set as it stood, and a released connection reads `due` 0
      foreach (self::$Supervised as $Connection) {
         // ?
         if ($Connection->due === 0 || $now < $Connection->due) {
            continue;
         }

         try {
            $Connection->inspect($now);
         }
         catch (Throwable $Throwable) {
            // @ Reported; one failing check must not starve the others
            Throwables::notify($Throwable, ['origin' => 'loop.repeat', 'id' => self::$sweep]);
         }
      }
   }

   /**
    * Accept the connections the listener's readiness reported: the one that
    * woke the loop, then whatever else waits in the listener's backlog, up
    * to `ACCEPTS` per readiness.
    *
    * The drain stops at the empty backlog, when the worker starts recycling,
    * before an accept a worker-wide ceiling already reached would refuse
    * (`capacity`, `headroom`, `handshakes`), and at the first refusal that
    * is not about its peer alone (`REFUSALS`: any but `peer`, `blacklist`
    * and `ip`): the rest of the backlog stays queued for a later pass.
    *
    * @return bool Whether at least one of them was admitted.
    */
   public function connect (): bool
   {
      // !
      $admitted = false;

      // @@ Drain the backlog in this pass: one accept per readiness let a
      //    connection burst wait for the worker's passes, and a pass serves
      //    every request of every ready connection — seconds under HTTP/2
      //    multiplexing, where one read carries a whole batch of streams.
      for ($accepts = 0; $accepts < self::ACCEPTS; $accepts++) {
         // ? The backlog beyond the reported connection, while it can be admitted
         if ($accepts > 0) {
            // ? Recycling: the dispatch limit is spent — the rest of the
            //   backlog is left to the slot's next worker
            if (Server::$recycling) {
               break;
            }
            // ? A worker-wide ceiling already reached would refuse the next
            //   connection: it stays queued until a pass makes room
            if (
               self::classify() !== null
               || (
                  isSet(Server::$context['ssl'])
                  && self::$pendingHandshakes >= max(1, Server::$maxPendingHandshakes)
               )
            ) {
               break;
            }
         }

         $Socket = $this->accept($accepts === 0);
         if ($Socket === false) {
            break;
         }

         $refusal = $this->admit($Socket);
         if ($refusal === null) {
            $admitted = true;

            continue;
         }

         // ? Refused for a reason beyond its peer — the event loop, a
         //   connection that could not be built, a worker-wide ceiling (which
         //   the guard above would catch on the next accept as well): the
         //   rest would be accepted only to be closed
         if ($refusal !== 'peer' && $refusal !== 'blacklist' && $refusal !== 'ip') {
            break;
         }
      }

      // :
      return $admitted;
   }

   /**
    * Accept one pending connection from the listener and set it up.
    *
    * @param bool $reported Whether the listener's readiness reported it: its
    *   failure is counted as an `accept` refusal. A later accept of the same
    *   readiness does not wait, and an empty backlog ends the drain uncounted.
    *
    * @return resource|false The accepted socket, or false.
    */
   protected function accept (bool $reported)
   {
      $Socket = false;

      try {
         /** @var resource|false $Socket */
         $Socket = @stream_socket_accept($this->Server->Socket, $reported ? null : 0);
         if ($Socket === false) {
            if ($reported) {
               self::$errors['connection']++;
               self::$refused['accept']++;
            }

            return false;
         }

         stream_set_timeout($Socket, 0);

         stream_set_blocking($Socket, false); // +15% performance

         stream_set_read_buffer($Socket, 0);

         #stream_set_chunk_size($Socket, 65535);

         #stream_set_read_buffer($Socket, 65535);
         #stream_set_write_buffer($Socket, 65535);
      }
      catch (Throwable) {
         // ? An accepted socket that could not be set up is a refusal; a
         //   later accept that threw on an empty backlog is not
         $accepted = is_resource($Socket);
         if ($accepted) {
            @fclose($Socket);
         }

         if ($reported || $accepted) {
            self::$errors['connection']++;
            self::$refused['accept']++;
         }

         return false;
      }

      // :
      return $Socket;
   }

   /**
    * Admit one accepted socket: identify its peer, check it against the
    * blacklist and the ceilings, register it and add it to the event loop.
    *
    * @param resource $Socket The accepted socket; closed when it is refused.
    *
    * @return null|string Null when the connection was admitted; otherwise why
    *   it was refused (`REFUSALS`), the reason it was counted under.
    */
   protected function admit ($Socket): null|string
   {
      // ! Resolve the kernel-owned peer identity before constructing a
      //   Connection. A reset socket can still be returned by accept() after
      //   getpeername has become unavailable; no partially initialized object
      //   may escape into blacklist, limiter, TLS, or event-loop paths.
      $peer = @stream_socket_get_name($Socket, true);
      if ($peer === false) {
         self::$errors['connection']++;
         self::$refused['peer']++;
         @fclose($Socket);

         return 'peer';
      }

      [$IP, $port] = Peer::parse($peer);
      if ($IP === '' || $port < 1 || $port > 65_535) {
         self::$errors['connection']++;
         self::$refused['peer']++;
         @fclose($Socket);

         return 'peer';
      }

      try {
         // @ Instance only a fully identified connection.
         $Connection = new Connection($Socket, $IP, $port);
      }
      catch (Throwable) {
         self::$errors['connection']++;
         self::$refused['accept']++;
         @fclose($Socket);

         return 'accept';
      }

      // @ Check connection
      if ( $Connection->check() === false ) {
         self::$errors['connection']++;
         self::$refused['blacklist']++;
         $Connection->close();
         return 'blacklist';
      }

      // ? Concurrency ceilings (audit F-2): shed when the global or this peer's
      //   per-IP limit is reached, bounding FD/memory under a connection flood.
      //   Consulted once per accept; the per-request hot path is untouched.
      $refusal = self::classify($Connection->ip);
      if ($refusal !== null) {
         self::$errors['connection']++;
         self::$refused[$refusal]++;
         $Connection->close();
         return $refusal;
      }

      // ? Pending TLS ceiling: apply after peer/global admission but before
      //   any crypto work. The fail-closed minimum prevents a direct static
      //   assignment of zero/negative values from silently disabling the
      //   unauthenticated-handshake bound.
      if (
         $Connection->handshaking
         && self::$pendingHandshakes >= max(1, Server::$maxPendingHandshakes)
      ) {
         self::$errors['connection']++;
         self::$refused['handshakes']++;
         $Connection->close();
         return 'handshakes';
      }

      // @ Set stats
      $this->connections++;

      // @ Set Connection
      self::$Connections[(int) $Socket] = $Connection;
      // ! Counted where it is registered: whatever closes it from here on
      //   (`Connection::close()`) counts it closed
      self::$accepted++;
      // @ Track all admitted peers before crypto (balanced by close()).
      self::$ipConnections[$Connection->ip] =
         (self::$ipConnections[$Connection->ip] ?? 0) + 1;
      if ($Connection->handshaking) {
         self::$pendingHandshakes++;
      }

      // @ Add Connection Data read to Event loop
      $added = Server::$Event->add($Socket, Server::$Event::EVENT_READ, $Connection);
      #Server::$Event->add($Socket, Server::$Event::EVENT_WRITE, $Connection);

      // ? Event loop full (select FD ceiling): shed the connection — an accepted
      //   socket that is never registered would stay ESTABLISHED and unread forever
      if ($added === false) {
         self::$errors['connection']++;
         self::$refused['loop']++;
         $this->close($Socket);

         return 'loop';
      }

      // @ Worker recycling: a node whose dispatch is the connection counts
      //   each admitted one here (HTTP counts its requests instead)
      if (Server::$counting && $this->Server::DISPATCH === 'connection') {
         Server::count();
      }

      // :
      return null;
   }

   /**
    * Close connection with client
    *
    * @param resource $Connection
    *
    * @return bool
    */
   public function close ($Connection): bool
   {
      // @ Close all Connections
      #if ($Connection === null) {
      #   foreach(self::$Connections as $Connection) {
      #      $Connection->close();
      #   }

      #   return true;
      #}

      $connection = (int) $Connection;

      // @ Close specific Connection
      if ( isSet(self::$Connections[$connection]) ) {
         $closed = self::$Connections[$connection]->close();
      }
      else {
         $closed = false;
      }

      // @ On success
      if ($closed) {
         // Remove closed connection from @peers
         #unset(self::$Connections[$connection]);

         return true;
      }

      return false;
   }
}
