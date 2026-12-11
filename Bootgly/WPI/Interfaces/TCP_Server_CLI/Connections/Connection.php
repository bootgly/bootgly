<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;


use function fclose;
use function hrtime;
use function is_callable;
use function max;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_enable_crypto;
use function time;
use Closure;
use Throwable;

use Bootgly\ACI\Events\Timer;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as Server;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;


class Connection extends Packages
{
   // * Config
   /** @var resource */
   public $Socket;

   /**
    * Static `Timer` ids this connection owns, deleted on close.
    *
    * @var array<int>
    */
   public array $timers;
   public int $expiration;

   // * Data
   // @ Remote
   public string $ip;
   public int $port;

   // * Metadata
   public readonly int $id;
   public bool $encrypted;
   public bool $handshaking = false;
   public int $handshakeTimer = 0;
   public int $status;
   // @ State
   public int $started;
   public int $used;
   // @ Stats
   #public int $reads;
   public int $writes;
   // Last `writes` value observed by `expire()` / `inspect()` (activity detection)
   protected int $expiredWrites;
   // @ Supervision
   /**
    * Wall second of this connection's next periodic check on the worker's
    * supervision sweep (see `watch()`); 0 while it has none there.
    */
   public private(set) int $due = 0;
   // Seconds between two periodic checks on the sweep
   private int $cadence = 0;
   // The check a protocol installed in place of the idle expiration
   private null|Closure $Watcher = null;
   // Cached private bridges (no public or protected API/property widening).
   /** @var null|Closure(): void */
   private static null|Closure $Evaluate = null;
   /** @var null|Closure(self): void */
   private static null|Closure $StampStart = null;
   /** @var null|Closure(self, int): bool */
   private static null|Closure $InspectPackage = null;
   /** @var null|Closure(self, int, int, int): int */
   private static null|Closure $ReclaimProbe = null;


   /**
    * @param resource $Socket
    */
   public function __construct (&$Socket, string $IP, int $port)
   {
      $this->Socket = $Socket;
      $this->ip = $IP;
      $this->port = $port;

      // * Config
      $this->timers = [];
      // ! Seeded from the server knob; a subclass may still overwrite it
      //   before guard() arms the timer on the TLS path
      $this->expiration = Server::$connectionIdleTimeout;

      // * Metadata
      $this->id = (int) $Socket;
      $this->encrypted = false;
      $this->handshaking = isSet(Server::$context['ssl']);
      $this->handshakeTimer = 0;
      $this->status = $this->handshaking
         ? Connections::STATUS_CONNECTING
         : Connections::STATUS_ESTABLISHED;
      // @ State
      $this->started = time();
      $this->used = time();
      // @ Stats
      #$this->reads = 0;
      $this->writes = 0;
      $this->expiredWrites = 0;

      parent::__construct($this);

      if ($this->handshaking) {
         // ! Defense in depth: Connections::connect() already makes accepted
         //   sockets nonblocking. Preserve the invariant for any other caller
         //   before the first readiness-driven crypto step.
         stream_set_blocking($this->Socket, false);
         $this->arm();
      }
      else {
         $this->guard();
      }
   }

   /** Arm the absolute monotonic TLS-handshake deadline. */
   private function arm (): void
   {
      $timeoutNS = (int) (max(0.001, Server::$handshakeTimeout) * 1_000_000_000);
      $deadlineNS = (int) hrtime(true) + $timeoutNS;

      $this->handshakeTimer = Server::$Event->defer(
         $deadlineNS,
         function (): void {
            if (
               $this->handshaking
               && $this->status <= Connections::STATUS_ESTABLISHED
            ) {
               Connections::$errors['connection']++;
               $this->close();
            }
         }
      );
   }

   /** Install idle expiration only after transport establishment. */
   private function guard (): void
   {
      // ! Idle expiration is gated by its own config, NOT by the stats
      //   flag: reaping idle connections is a resource-protection concern
      //   and must work with stats collection disabled (the default).
      if ($this->expiration > 0) {
         // ? One timer owner per worker: on a loop with recurring timers
         //   the expiration rides the worker's supervision sweep, and the
         //   static Timer holds no task for this connection
         if ($this->watch($this->expiration)) {
            return;
         }

         $timer = Timer::add(
            interval: $this->expiration,
            handler: [$this, 'expire'],
            args: [$this->expiration]
         );

         // @ Set Connection timeout expiration
         if ($timer) {
            $this->timers[] = $timer;
         }

         /*
         // @ Set Connection limit
         $this->timers[] = Timer::add(
            interval: 5,
            handler: [$this, 'limit'],
            args: [1000]
         );
         */
      }
   }

   public function handshake (): bool|int
   {
      if ($this->handshaking === false) {
         return true;
      }

      try {
         $negotiation = @stream_socket_enable_crypto(
            $this->Socket,
            true,
            STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
         );
      }
      catch (Throwable) {
         $negotiation = false;
      }

      // @ Check negotiation
      if ($negotiation === false) {
         $this->close();
         return false;
      }
      else if ($negotiation === 0) {
         return 0;
      }
      else {
         if (
            isSet(Connections::$Connections[$this->id])
            && Connections::$pendingHandshakes > 0
         ) {
            Connections::$pendingHandshakes--;
         }

         $this->handshaking = false;
         $this->encrypted = true;
         $this->status = Connections::STATUS_ESTABLISHED;
         // @ Reset connection age upon TLS handshake completion so a slow
         //   handshake cannot be evicted immediately by Tier 2(c) before the
         //   peer's first application request arrives (H-HSC-16).
         $now = time();
         $this->started = $now;
         $this->used = $now;
         self::$StampStart ??= Closure::bind(
            static function (Packages $Connection): void {
               $Connection->startedNS = (int) hrtime(true);
            },
            null,
            Packages::class
         );
         (self::$StampStart)($this);

         if ($this->handshakeTimer > 0) {
            Server::$Event->cancel($this->handshakeTimer);
            $this->handshakeTimer = 0;
         }

         // @ ALPN: hand the connection to the negotiated application
         //   protocol's installer (e.g. 'h2' → HTTP/2 decoder). Registered
         //   by nodes via `Server::$Protocols`; TLS-only cost.
         if (Server::$Protocols !== []) {
            $meta = stream_get_meta_data($this->Socket);
            $protocol = $meta['crypto']['alpn_protocol'] ?? '';

            if ($protocol !== '' && isSet(Server::$Protocols[$protocol])) {
               (Server::$Protocols[$protocol])($this);
            }
         }

         $this->guard();
      }

      return true;
   }

   public function check (): bool
   {
      // @ Check blacklist
      // Blocked IP
      if ( isSet(Connections::$blacklist[$this->ip]) ) {
         // TODO add timer to unblock
         return false;
      }

      return true;
   }
   /**
    * Run a periodic check for this connection on the worker's supervision
    * sweep: every `$interval` whole seconds, the first one between
    * `$interval - 1` and `$interval + 1` seconds from now (the due second is
    * counted on the wall clock), in place of the check in force. Without
    * `$Check` it is the idle expiration (`expire()`); a protocol with a
    * liveness rule of its own — a WebSocket session's ping/pong supervisor —
    * passes it. A non-positive `$interval` stops the periodic check.
    *
    * The sweep runs once a second on the worker's event loop (see
    * `Connections::sweep()`), so a check lands between `$interval` and
    * `$interval + 1` seconds after the previous one.
    *
    * @param int $interval Whole seconds between two checks.
    * @param null|Closure():void $Check The check to run; null for the idle expiration.
    *
    * @return bool False when a check was asked for and the worker's loop
    *              offers no recurring timers: nothing was installed, and the
    *              caller keeps the static `Timer`. Stopping the check, or
    *              asking for one on a closed connection, answers true on
    *              any loop.
    */
   public function watch (int $interval, null|Closure $Check = null): bool
   {
      // ? Stopped — also what a closed connection gets
      if ($interval <= 0 || $this->status > Connections::STATUS_ESTABLISHED) {
         $this->due = 0;
         $this->Watcher = null;
         Connections::release($this);

         return true;
      }

      // ?: No sweep on this worker's loop
      if (Connections::supervise($this) === false) {
         return false;
      }

      // ? An interval beyond what a loop can schedule never comes due
      if ($interval > Select::HORIZON) {
         $this->due = 0;
         $this->Watcher = null;
         Connections::release($this);

         return true;
      }

      $this->cadence = $interval;
      $this->Watcher = $Check;
      $this->due = time() + $interval;

      // :
      return true;
   }
   /**
    * Run this connection's periodic check when it is due, sync read/write
    * activity between ticks, poll body-decoder deadlines, and enforce any
    * protocol-armed header-read deadline — called once a second by
    * `Connections::sweep()`.
    *
    * @param int $now The current wall second.
    */
   public function inspect (int $now): void
   {
      // ? Already closing/closed — nothing left to inspect.
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return;
      }

      // @ Sync read activity and check protocol-armed HTTP/1.1 header-read
      //   deadline via private Packages scope (keeps Connection's protected
      //   property surface unchanged for subclasses).
      self::$InspectPackage ??= Closure::bind(
         static function (Packages $Connection, int $now): bool {
            if ($Connection->readBytes - $Connection->expiredReadBytes >= Packages::READ_PROGRESS_QUANTUM) {
               $Connection->expiredReadBytes = $Connection->readBytes;
               $Connection->expiredReads = $Connection->readCount;
               $Connection->readAt = $now;
               $Connection->readAtNS = (int) hrtime(true);
            }
            else if ($Connection->Decoder === null && $Connection->expiredReads !== $Connection->readCount) {
               $Connection->expiredReads = $Connection->readCount;
               $Connection->readAt = $now;
               $Connection->readAtNS = (int) hrtime(true);
            }

            return $Connection->carryDeadline !== 0
               && $Connection->Decoder === null
               && $Connection->lingering === 0
               && $Connection->closeAfterDrain === false
               && $now >= $Connection->carryDeadline;
         },
         null,
         Packages::class
      );
      $headerExpired = (self::$InspectPackage)($this, $now);

      // ? Poll stateful body-decoder expiration on silent peers (e.g. chunked
      //   body / trailer deadlines when the peer stops sending bytes).
      if ($this->Decoder !== null) {
         $expire = [$this->Decoder, 'expire'];
         if (is_callable($expire) && $expire()) {
            $this->close();

            return;
         }
      }

      // ? Protocol-armed header-read deadline (HTTP/1.1 slow-header / CRLF
      //   drips): enforced even when `connectionIdleTimeout === 0`, while
      //   never firing on raw TCP, custom decoders, or draining/lingering closes.
      if ($headerExpired) {
         $this->close();

         return;
      }

      // ? Unsupervised connection (`connectionIdleTimeout === 0`): still sync
      //   write activity so Tier 3 reclaim and diagnostics observe fresh writes.
      if ($this->due === 0) {
         if ($this->Watcher === null && $this->expiredWrites !== $this->writes) {
            $this->expiredWrites = $this->writes;
            $this->used = $now;
         }

         return;
      }

      if ($now < $this->due) {
         // @ TCP-92: keep `$used` and `$due` in step with write activity
         //   between periodic checks so an idle keep-alive connection expires
         //   after 1× `connectionIdleTimeout` instead of 2×. Only runs for
         //   default idle supervision (`$Watcher === null`).
         if ($this->Watcher === null && $this->expiredWrites !== $this->writes) {
            $this->expiredWrites = $this->writes;
            $this->used = $now;
            $this->due = $now + $this->cadence;
         }

         return;
      }

      // ! Moved on before the check runs: a sweep entered again from inside
      //   the check does not run it twice
      $this->due = $now + $this->cadence;

      // @
      try {
         $Watcher = $this->Watcher;
         if ($Watcher !== null) {
            $Watcher();
         }
         else {
            $this->expire($this->cadence);
         }
      }
      finally {
         // ! Re-armed from the clock once the check ran, as a timer would be:
         //   the sweep read `$now` once, and the wall second may have moved
         //   on since — earlier checks of the walk, or this one, took time.
         //   A check that stopped itself (closed, `watch(0)`) stays stopped
         if ($this->due !== 0) {
            $this->due = time() + $this->cadence;
         }
      }
   }

   public function expire (int $timeout): bool
   {
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }

      // ! Per-instance snapshot (was a per-method `static` shared by every
      //   Connection in the worker — one busy connection masked the
      //   idleness of all others).
      // @ Activity since the previous tick: a completed write, or pending
      //   work still owned by this transport — a deferred exchange parked on
      //   the reactor writes nothing until it settles. Either renews the
      //   lease; neither is permanent: once the owner detaches and the reply
      //   is flushed, the following silent ticks reap it like any idle peer.
      if ($this->expiredWrites !== $this->writes || Ownership::check($this)) {
         $this->expiredWrites = $this->writes;
         $this->used = time();
      }

      if ((time() - $this->used) >= $timeout) {
         return $this->close();
      }

      return false;
   }
   public function limit (int $packages): bool
   {
      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }

      static $writes = 0;

      if (($this->writes - $writes) >= $packages) {
         Connections::$blacklist[$this->ip] = true;
         return $this->close();
      }

      $writes = $this->writes;

      return false;
   }

   public function close (): true
   {
      // ! A direct backpressured upload may retain its caller-supplied handler
      //   reference between EVENT_WRITE callbacks. Every transport-close path
      //   drops that cursor immediately instead of waiting for cycle collection.
      try {
         $this->release();
      }
      catch (Throwable) {
         // Transport teardown must still reach the descriptor and CLOSED state.
      }

      if ($this->status > Connections::STATUS_ESTABLISHED) {
         return true;
      }

      // ! Commit the terminal transition before invoking any owner. A
      //   re-entrant close becomes a no-op and a re-entrant/late attach is
      //   notified immediately instead of entering the fresh owner storage.
      $this->status = Connections::STATUS_CLOSING;

      // ! Keep the accepted descriptor independently of extension callbacks;
      //   public package state can be mutated during teardown, but the socket
      //   selected for this terminal transition must still be closed.
      $Socket = $this->Socket;

      // ! Capture and clear protocol slots before ANY ownership callback.
      //   Re-entrant close cannot rediscover either teardown target, while the
      //   local references guarantee both original targets are still notified.
      $Decoder = $this->Decoder;
      $this->Decoder = null;
      $Decoded = $this->decoded;
      $this->decoded = null;

      if ($this->handshakeTimer > 0) {
         $timer = $this->handshakeTimer;
         $this->handshakeTimer = 0;

         try {
            Server::$Event->cancel($timer);
         }
         catch (Throwable) {
            // A scheduler failure cannot suppress transport teardown.
         }
      }

      // ! Cancel per-connection timers on the first close transition. The
      //   persistent expire() task holds [$this, 'expire'] in the static
      //   Timer::$tasks map — a GC root — so __destruct() (which also dels)
      //   can never run while the timer lives: without this, every closed
      //   connection is retained for the worker lifetime and its timer keeps
      //   firing. Safe re-entrancy: tick() checks the task status only after
      //   the callback returns, so a del from inside expire()->close() still
      //   suppresses the requeue.
      $timers = $this->timers;
      $this->timers = [];
      foreach ($timers as $id) {
         try {
            Timer::del($id);
         }
         catch (Throwable) {
            // Continue closing even if a timer backend rejects cancellation.
         }
      }
      // ! The worker's sweep holds this connection — and its check may hold
      //   the protocol unit — until it is released: same retention, same
      //   remedy
      $this->due = 0;
      $this->Watcher = null;
      Connections::release($this);

      // @ Protocol-independent pending work (for example, an HTTP deferred
      //   exchange waiting on a database socket) must terminate even though it
      //   is not the active connection decoder and will not be resumed by
      //   removing this client socket from the selector.
      try {
         Ownership::close($this);
      }
      catch (Throwable) {
         // Registry teardown is subordinate to closing the client descriptor.
      }

      // @ Stateful decoder cleanup: an incomplete protocol body owns resources
      //   independently from the decoded request/session. Abort it first on
      //   every transport close path, including abrupt peer EOF.
      if ($Decoder instanceof Disconnecting) {
         try {
            $Decoder->disconnect();
         }
         catch (Throwable) {
            // A protocol cleanup failure cannot strand the closing socket.
         }
      }

      // @ Protocol-unit cleanup: a decoded session (e.g. a WebSocket Session)
      //   runs its teardown exactly once on any close path.
      if ($Decoded instanceof Disconnecting) {
         try {
            $Decoded->disconnect();
         }
         catch (Throwable) {
            // Continue to selector removal and fclose after extension failure.
         }
      }

      // @ Receive-carry hygiene: a closing connection never revisits its
      //   bytes — do not pin a retained fragment until object destruction.
      $this->carry = '';
      $this->carried = false;

      // @ Request-data hygiene: the Connection is a self-cycle (Packages
      //   stores back the very object that inherits it), so refcounting alone
      //   never frees this graph — the cycle collector does, later. What must
      //   not wait for it is request data: the decoded Request (its body), the
      //   L0 template and its key are released here, on every close path, so
      //   the cycle retains only an empty shell until collection.
      $this->Template = null;
      $this->known = '';

      /*
      if ( isSet(Server::$context['ssl'] ) {
         try {
            stream_set_blocking($Socket, true);
            stream_socket_enable_crypto($Socket, false);
            stream_set_blocking($Socket, false);
         }
         catch (\Throwable) {}
      }
      */

      $this->writeRegistered = false;

      try {
         Server::$Event->del($Socket, Server::$Event::EVENT_READ);
      }
      catch (Throwable) {
         // The write lane and descriptor still require independent cleanup.
      }
      try {
         Server::$Event->del($Socket, Server::$Event::EVENT_WRITE);
      }
      catch (Throwable) {
         // Descriptor closure remains the authoritative teardown boundary.
      }

      try {
         @fclose($Socket);
      }
      catch (Throwable) {
         // ...
      }

      $this->status = Connections::STATUS_CLOSED;

      // @ Destroy itself + release its per-IP slot (audit F-2). The decrement
      //   is gated on membership so it stays balanced: a connection shed by the
      //   per-IP ceiling (closed before it was ever established) is not counted
      //   and therefore not decremented.
      if ( isSet(Connections::$Connections[$this->id]) ) {
         unset(Connections::$Connections[$this->id]);
         Connections::$closed++;
         self::$Evaluate ??= Closure::bind(
            static function (): void {
               Connections::evaluate();
            },
            null,
            Connections::class
         );
         (self::$Evaluate)();

         if ($this->handshaking && Connections::$pendingHandshakes > 0) {
            Connections::$pendingHandshakes--;
         }

         if ( isSet(Connections::$ipConnections[$this->ip]) ) {
            if ( --Connections::$ipConnections[$this->ip] <= 0 ) {
               unset(Connections::$ipConnections[$this->ip]);
            }
         }
      }

      return true;
   }

   /**
    * Return the cached `Packages`-scoped reclaim classifier closure so
    * `Connections::select()` invokes it directly (one frame per candidate)
    * without importing its later sibling `Packages`.
    *
    * Closure returns:
    *   `0`   — spare
    *   `< 0` — Tier 2 (stalled), anchor = `-$score - 1`
    *   `> 0` — Tier 3 (idle keep-alive), anchor = `$score - 1`
    *
    * @return Closure(self, int, int, int): int
    */
   private static function probe (): Closure // @phpstan-ignore method.unused (fetched once via Closure::bind from Connections)
   {
      return self::$ReclaimProbe ??= Closure::bind(
         static function (Connection $Candidate, int $now, int $nowNS, int $minAge): int {
            // ? Tier 2(a): stateless incomplete HTTP head (slow-headers / CRLF drip)
            if (
               $Candidate->Decoder === null
               && $Candidate->carryStarted > 0
               && ($now - $Candidate->carryStarted) >= $minAge
            ) {
               return -1 - $Candidate->carryStarted;
            }
            // ? Tier 2(b): persistently stalled outbound write (slow-read),
            //   anchored on `$pendingSince` (refreshed only per WRITE_PROGRESS_QUANTUM
            //   so active multi-second downloads are spared while 1 B/s trickles evict).
            //   Monotonic `$pendingSinceNS` prevents wall-second quantization from
            //   cutting the grace window short at ~1.01 s.
            if ($Candidate->pendingBuffer !== '' && $Candidate->pendingSince > 0) {
               $age = $now - $Candidate->pendingSince;
               if (
                  $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Candidate->pendingSinceNS === 0
                        || ($nowNS - $Candidate->pendingSinceNS) >= $minAge * 1_000_000_000
                     )
                  )
               ) {
                  return -1 - $Candidate->pendingSince;
               }
            }
            // ? Tier 2(c): stateless silent socket that never received an answer
            //   and holds no active/queued outbound transfers or recent reads;
            //   monotonic `$startedNS` guards against integer `time()` rollover
            //   prematurely evicting fresh sockets at ~1.1 s (H-HSC-16).
            if (
               $Candidate->Decoder === null
               && $Candidate->writes === 0
               && $Candidate->pendingBuffer === ''
               && $Candidate->uploading === []
               && $Candidate->stagedUploading === []
               && $Candidate->pendingResponses === []
               && $Candidate->directUploadRemaining === 0
               && $Candidate->downloading === []
               && $Candidate->writeRegistered === false
               && $Candidate->expiredReads === $Candidate->readCount
            ) {
               $anchor = max(0, $Candidate->started, $Candidate->readAt);
               $age = $now - $anchor;
               if (
                  $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Candidate->startedNS === 0
                        || $anchor !== $Candidate->started
                        || ($nowNS - $Candidate->startedNS) >= $minAge * 1_000_000_000
                     )
                  )
               ) {
                  return -1 - $anchor;
               }
            }
            // ? Tier 2(d) / Tier 3 stateful decoder reclamation (exact object
            //   identity `$ReclaimableDecoder`, strictly outbound-idle so active
            //   draining HTTP/2 or pipelined HTTP/1.1 downloads are never evicted):
            //   - `$reclaimIdle === true`: settled, answered idle HTTP/2 keep-alive
            //     (`opened === 0`) → Tier 3 (`+$readAt + 1`, never preempts Tier 2).
            //   - `$reclaimIdle === false`: stalled HTTP/1.1 body/trailer, unsettled
            //     or zero-stream HTTP/2, or stalled incomplete HTTP/2 body → Tier 2(d)
            //     (`-1 - $readAt`) when inbound progress stays below `READ_PROGRESS_QUANTUM`.
            if (
               $Candidate->Decoder !== null
               && $Candidate->Decoder === $Candidate->ReclaimableDecoder
               && $Candidate->pendingBuffer === ''
               && $Candidate->uploading === []
               && $Candidate->stagedUploading === []
               && $Candidate->pendingResponses === []
               && $Candidate->directUploadRemaining === 0
               && $Candidate->writeRegistered === false
            ) {
               $readAt = $Candidate->readAt > 0 ? $Candidate->readAt : max(0, $Candidate->started);
               $age = $now - $readAt;
               $aged = $age > $minAge
                  || (
                     $age === $minAge
                     && (
                        $Candidate->readAtNS === 0
                        || $Candidate->readAt <= 0
                        || ($nowNS - $Candidate->readAtNS) >= $minAge * 1_000_000_000
                     )
                  );
               if ($aged) {
                  if ($Candidate->reclaimIdle) {
                     return $readAt + 1;
                  }
                  if (($Candidate->readBytes - $Candidate->expiredReadBytes) < Packages::READ_PROGRESS_QUANTUM) {
                     return -1 - $readAt;
                  }
               }
            }
            // ? Tier 3: idle answered stateless keep-alive with no active or
            //   queued transfers and no unobserved writes since last sweep.
            if (
               $Candidate->Decoder === null
               && $Candidate->writes > 0
               && isSet($Candidate->expiredWrites)
               && $Candidate->expiredWrites === $Candidate->writes
               && $Candidate->carry === ''
               && $Candidate->pendingBuffer === ''
               && $Candidate->uploading === []
               && $Candidate->stagedUploading === []
               && $Candidate->pendingResponses === []
               && $Candidate->directUploadRemaining === 0
               && $Candidate->downloading === []
               && $Candidate->writeRegistered === false
               && ($now - $Candidate->used) >= $minAge
            ) {
               return $Candidate->used + 1;
            }

            // :
            return 0;
         },
         null,
         Packages::class
      );
   }

   public function __destruct ()
   {
      // @ Fallback for construction/test paths that let the object die
      //   without an explicit close transition.
      $this->release();

      // ? Half-constructed instances (constructor threw) have no timers yet
      if (isSet($this->timers) === false) { // @phpstan-ignore isset.initializedProperty
         return;
      }

      if ($this->handshakeTimer > 0) {
         Server::$Event->cancel($this->handshakeTimer);
      }

      foreach ($this->timers as $id) {
         Timer::del($id);
      }
   }
}
