<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI;


use const PHP_INT_MAX;
use const ZLIB_ENCODING_RAW;
use function deflate_init;
use function hrtime;
use function inflate_init;
use function intdiv;
use function is_int;
use function max;
use function min;
use function pack;
use function strlen;
use function substr;
use function time;
use Closure;
use DeflateContext;
use InflateContext;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Timer;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Resident;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Modules\WS\Deflater;
use Bootgly\WPI\Modules\WS\Inflater;
use Bootgly\WPI\Nodes\WS_Server_CLI\Channels;
use Bootgly\WPI\Nodes\WS_Server_CLI\Channels\Channel;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Relay;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session\Policy;


class Session implements Disconnecting, Resident
{
   // * Config
   // @ Session policy defaults, set by WS_Server_CLI::configure(). A session
   //   built with a Policy (an HTTP route's upgrade) never reads them.
   public static int $heartbeatInterval = Configs::HEARTBEAT_INTERVAL;       // seconds between server pings (0 disables)
   public static null|int $idleTimeout = null;      // seconds of inbound silence before reaping, with the heartbeat off
   public static int $maxFrameSize = Configs::MAX_FRAME_SIZE;               // 1 MiB — close 1009 on exceed
   public static int $maxMessageSize = Configs::MAX_MESSAGE_SIZE;           // 8 MiB — close 1009 on exceed
   public static int $maxMessageWallTime = Configs::MAX_MESSAGE_WALL_TIME;  // seconds from an inbound message's first byte to its final frame — close 1008 (clamped to >= 1)
   // # Hooks (set by WS_Server_CLI::on()).
   public static null|Closure $onConnected = null;
   public static null|Closure $onDisconnected = null;
   /**
    * The limits and handlers of this session's endpoint — an HTTP route's
    * `Upgrade` — or `null` for the dedicated server's sessions, which read
    * the statics above live.
    */
   public private(set) null|Policy $Policy;


   // * Data
   public Connection $Connection;
   public string $ip;
   public int $port;
   // @ Negotiated
   public string $subprotocol = '';
   /**
    * The negotiated permessage-deflate parameters — non-empty once
    * compression was negotiated.
    *
    * @var array<string, mixed>
    */
   public array $extensions = [];
   // @ Compression (permessage-deflate, RFC 7692) — the server always
   //   imposes no context takeover in both directions (see `compress()`).
   /** The inflater of the message being inflated — set only inside `inflate()`, null between messages. */
   public null|InflateContext $Inflator = null;
   /**
    * The compressor this session's outbound messages go through (null =
    * outbound uncompressed). It is shared by every session of the worker
    * with the same window: never feed it directly — bytes added to it reach
    * another session's next message. Send through `send()`.
    */
   public null|DeflateContext $Deflator = null;
   /** Always true once compressed — informational (the server imposes it). */
   public bool $clientNoContextTakeover = false;
   /** Always true once compressed — informational (the server imposes it). */
   public bool $serverNoContextTakeover = false;
   public int $serverWindowBits = 15;
   // @ Authentication (resolved by handshake guards, if any)
   public mixed $identity = null;
   public mixed $claims = null;
   public mixed $tokenHeaders = null;
   // @ Rooms (channels this session has joined)
   /** @var array<string, Channel> */
   public array $Channels = [];

   // * Metadata
   public readonly int $id;
   // @ Lifecycle
   public string $handshake = '';                   // pending 101 bytes; '' once sent
   public bool $established = false;
   public bool $disconnected = false;
   /** Whether the Connected handler is running: a teardown then holds its Disconnected until it returns. */
   private bool $connecting = false;
   // @ Framing
   public string $carry = '';                       // trailing partial-frame bytes between reads
   public string $reassembly = '';                  // concatenated fragment payloads
   public int $reassemblyOpcode = 0;                // opcode of the first fragment; 0 = idle
   public bool $reassemblyCompressed = false;       // RSV1 of the first fragment (Phase 4)
   public string $utf8Pending = '';                 // trailing incomplete UTF-8 bytes carried between text fragments
   public null|Message $Message = null;             // completed message surfaced to the encoder
   public string $outbox = '';                      // server-queued control frames (pong / close)
   private bool $buffered = false;
   private static bool $internal = false;
   /** @phpstan-ignore property.onlyWritten (read via Closure::bind by-ref alias from Decoder_Framing) */
   private static bool $anyBuffered = false;
   /**
    * Worker-ledger reservation for the inbound bytes held between reads
    * (`carry` + `reassembly`), at their allocator footprint, in the Inbound
    * share — see `hold()`.
    */
   public private(set) Buffers $Buffers {
      get {
         if ($this->buffered === false) {
            $this->Buffers = new Buffers(Shares::Inbound);
            $this->buffered = true;
         }
         if (self::$internal === false) {
            self::$anyBuffered = true;
         }

         return $this->Buffers;
      }
   }
   /** Monotonic `hrtime()` nanosecond past which the unfinished inbound message is reaped (0 = nothing unfinished). */
   public private(set) int $deadline = 0;
   /** @var array<int,DeflateContext> Worker-shared compressors, by window bits. */
   private static array $Deflators = [];
   // @ Liveness
   public int $lastActivity = 0;
   public bool $awaitingPong = false;
   /**
    * The supervisor's static `Timer` task id; 0 when there is none — the
    * supervisor then rides the worker's supervision sweep (`$watched`).
    */
   public int $timer = 0;
   /** Whether the supervisor runs as the connection's periodic check on the worker's sweep. */
   public private(set) bool $watched = false;
   // # Policy — read from the endpoint's Policy, else from the statics, live
   /** Seconds between heartbeat pings sent to an idle peer (`0` disables them). */
   public int $heartbeat {
      get => $this->Policy !== null ? $this->Policy->heartbeatInterval : self::$heartbeatInterval;
   }
   /**
    * Seconds of inbound silence before the session is reaped, when the
    * heartbeat is off (`heartbeat` `0`); `null` keeps it off.
    */
   public null|int $timeout {
      get => $this->Policy !== null ? $this->Policy->idleTimeout : self::$idleTimeout;
   }
   /** Maximum size, in bytes, of a single inbound frame. */
   public int $frameLimit {
      get => $this->Policy !== null ? $this->Policy->maxFrameSize : self::$maxFrameSize;
   }
   /** Maximum size, in bytes, of a reassembled inbound message. */
   public int $messageLimit {
      get => $this->Policy !== null ? $this->Policy->maxMessageSize : self::$maxMessageSize;
   }
   /** Seconds an unfinished inbound message may stay held (clamped to at least one where used). */
   public int $wallTime {
      get => $this->Policy !== null ? $this->Policy->maxMessageWallTime : self::$maxMessageWallTime;
   }
   /** The Connected handler of this session. */
   public null|Closure $Connected {
      get => $this->Policy !== null ? $this->Policy->Connected : self::$onConnected;
   }
   /** The Disconnected handler of this session. */
   public null|Closure $Disconnected {
      get => $this->Policy !== null ? $this->Policy->Disconnected : self::$onDisconnected;
   }


   /**
    * @param Connection $Connection The transport connection this session runs on.
    * @param null|Policy $Policy The endpoint's limits and handlers; `null` reads
    *        the statics `WS_Server_CLI` configures.
    */
   public function __construct (Connection $Connection, null|Policy $Policy = null)
   {
      // * Config
      $this->Policy = $Policy;

      // * Data
      $this->Connection = $Connection;
      $this->ip = $Connection->ip;
      $this->port = $Connection->port;

      // * Metadata
      $this->id = $Connection->id;
      $this->lastActivity = time();
   }

   public function __destruct ()
   {
      // @ A session freed without disconnect() still returns its inbound hold
      $this->release();
   }

   /**
    * Mark the connection established, install the heartbeat supervisor, and
    * fire the Connected hook. A session already disconnected (its `101` could
    * not be written: the client was gone) is left as it is — no supervisor,
    * no Connected for a connection that no longer exists.
    *
    * A session that goes while its Connected handler runs (a greeting whose
    * write fails) is torn down at once, but its Disconnected runs only after
    * the handler has returned, thrown or been unwound (a handler that
    * suspended, its Fiber destroyed): the pair always comes in order.
    */
   public function establish (): void
   {
      // ?
      if ($this->established || $this->disconnected) {
         return;
      }
      $this->established = true;
      $this->lastActivity = time();

      // @ Replace the transport's short idle reaper with the WS supervisor:
      //   the inherited connection timer assumes request/response traffic; a
      //   long-lived socket is governed by ping/pong + idle-timeout instead.
      //   Without a heartbeat the tick also bounds how late an unfinished
      //   message's deadline is enforced (`maxMessageWallTime`).
      //   Each policy hook is read into a local before it reaches a call: a
      //   hook read passed straight as an argument crashed PHP 8.5's tracing JIT.
      $heartbeat = $this->heartbeat;
      $timeout = $this->timeout ?? 30;
      $wallTime = $this->wallTime;
      $interval = $heartbeat > 0
         ? $heartbeat
         : min($timeout, max(1, $wallTime));
      if ($interval < 1) {
         $interval = 1;
      }

      // ? One timer owner per worker: on a loop with recurring timers the
      //   supervisor takes the place of the transport's idle expiration as
      //   the connection's periodic check on the worker's sweep
      if ($this->Connection->watch($interval, $this->supervise(...))) {
         $this->watched = true;
      }
      else {
         // ! Install the supervisor BEFORE cancelling the inherited timer so
         //   the timer status set never empties — otherwise Timer::del() would
         //   disarm the worker's SIGALRM and Timer::add() would not re-arm it
         //   (a stale empty runtime bucket keeps `$tasks` non-empty).
         $inherited = $this->Connection->timers;

         $timer = Timer::add(interval: $interval, handler: [$this, 'supervise']);
         if ($timer !== false) {
            $this->timer = $timer;
            $this->Connection->timers = [$timer];
         }
         else {
            $this->Connection->timers = [];
         }

         foreach ($inherited as $id) {
            Timer::del($id);
         }
      }

      // # Hook — synchronous: it must not suspend (await I/O), because the
      //   session's frames flow only once it returns. A handler that throws is
      //   reported, and the session it could not set up is closed (1011).
      $Connected = $this->Connected;
      if ($Connected !== null) {
         $this->connecting = true;
         try {
            $Connected($this);
         }
         catch (Throwable $Throwable) {
            $this->report($Throwable, 'Connected');
            $this->close(1011);
         }
         // ! Also when a handler that suspended is unwound (its Fiber
         //   destroyed): the hold ends with the handler, however it ends
         finally {
            $this->connecting = false;

            // ? A session that went while the handler ran: its Disconnected,
            //   held by the teardown, runs now — after its Connected
            if ($this->disconnected) {
               $this->notify();
            }
         }
      }
   }

   /**
    * Mark the connection disconnected, stop the supervisor, and fire the
    * Disconnected hook. Idempotent.
    *
    * Disconnected fires only for a session that was established — the one
    * Connected fired for — and never before its Connected handler has
    * returned: a session that goes while that handler runs gets its
    * Disconnected once the handler is done. A session whose `101` could not be
    * written (the client was gone) is torn down without either hook. Handlers
    * that keep a pair (a presence counter, a registry, join/leave broadcasts)
    * stay even and in order.
    */
   public function disconnect (): void
   {
      // ?
      if ($this->disconnected) {
         return;
      }
      $this->disconnected = true;

      // @ Drop the held inbound bytes and return them to the worker ledger.
      $this->carry = '';
      $this->reassembly = '';
      $this->reassemblyOpcode = 0;
      $this->release();

      // @ Stop the heartbeat supervisor, on the owner that runs it.
      if ($this->watched) {
         $this->watched = false;
         $this->Connection->watch(0);
      }
      $timer = $this->timer;
      $this->timer = 0;
      if ($timer !== 0) {
         Timer::del($timer);
      }

      // @ Leave every joined channel (also breaks the Channel->Session cycle).
      foreach ($this->Channels as $name => $Channel) {
         $Channel->leave($this);
         if ($Channel->count() === 0) {
            Channels::drop($name);
         }
      }
      $this->Channels = [];

      // # Hook — held while the Connected handler runs: `establish()` fires
      //   it once that handler returns
      if ($this->connecting === false) {
         $this->notify();
      }
   }

   /**
    * Fire the Disconnected hook — only after a Connected: a session never
    * established gets neither. A handler that throws is reported; the
    * teardown goes on.
    */
   private function notify (): void
   {
      // ?
      $Disconnected = $this->Disconnected;
      if ($Disconnected === null || $this->established === false) {
         return;
      }

      try {
         $Disconnected($this);
      }
      catch (Throwable $Throwable) {
         $this->report($Throwable, 'Disconnected');
      }
   }

   /**
    * Close an established session with `1001 Going Away` because the worker
    * is leaving (a recycle, a reload, a stop), so its client reconnects to a
    * serving worker. A session still in its handshake, or already closing, is
    * left as it is.
    */
   public function retire (): void
   {
      // ?
      if ($this->established === false || $this->disconnected) {
         return;
      }

      // @
      $this->close(1001, 'Going Away');
   }

   /**
    * Report a session handler's failure on the `exceptions` channel.
    */
   private function report (Throwable $Throwable, string $phase): void
   {
      Throwables::notify($Throwable, [
         'interface' => 'WPI',
         'phase' => $phase,
         'peer' => $this->ip,
      ]);
   }

   /**
    * Hold the inbound bytes this session keeps between reads — a partial
    * frame of `$carry` bytes and an unfinished message of `$reassembly`
    * bytes — on the worker ledger, charged at their allocator footprint
    * (`Buffers::weigh()`).
    *
    * Inbound holds of the whole worker — these and unfinished HTTP bodies —
    * share at most half of `TCP_Server_CLI::$maxWorkerPendingBytes`
    * (`Shares::Inbound`), so pending output always keeps room. When a hold
    * does not fit, the session holding the most inbound bytes is closed with
    * 1009 if it holds more than this one would, and the hold is tried again. Holding anything starts the unfinished-message
    * deadline (`maxMessageWallTime`), which a running deadline never
    * restarts; holding nothing ends it.
    *
    * @return bool Whether the bytes may be held; `false` means this session
    *              must be closed with 1009.
    */
   public function hold (int $carry, int $reassembly): bool
   {
      // ? Nothing unfinished remains: release the ledger and end the deadline
      //   only when no fragmented message is open (`reassemblyOpcode === 0`).
      //   A 0-byte fragmented message still owns an open reassembly state and
      //   must arm `maxMessageWallTime` (H-WS-8).
      if ($carry <= 0 && $reassembly <= 0) {
         if ($this->reassemblyOpcode === 0) {
            $this->release();
         }
         else {
            if ($this->buffered) {
               self::$internal = true;
               try {
                  $this->Buffers->release();
               }
               finally {
                  self::$internal = false;
               }
            }
            $this->arm();
         }

         return true;
      }

      // !
      $wanted = Buffers::weigh($carry) + Buffers::weigh($reassembly);
      self::$internal = true;
      try {
         $Buffers = $this->Buffers;
      }
      finally {
         self::$internal = false;
      }

      // @@ Fit the hold, evicting larger inbound holders
      while ($Buffers->reserve($wanted) === false) {
         if ($this->evict($wanted) === false) {
            return false;
         }
      }

      $this->arm();

      // :
      return true;
   }

   /**
    * Close (1009) the established session of this worker that holds the most
    * inbound bytes, if it holds more than `$wanted`.
    *
    * @return bool Whether a session was closed (its bytes are released).
    */
   private function evict (int $wanted): bool
   {
      // !
      $Largest = null;
      $largest = $wanted;

      // @@
      self::$internal = true;
      try {
         foreach (Connections::$Connections as $Connection) {
            $Session = $Connection->decoded;
            if (
               $Session instanceof self === false
               || $Session === $this
               || $Session->disconnected
               || $Session->buffered === false
            ) {
               continue;
            }

            $retained = $Session->Buffers->retained;
            if ($retained <= $largest) {
               continue;
            }

            $Largest = $Session;
            $largest = $retained;
         }
      }
      finally {
         self::$internal = false;
      }

      // ?
      if ($Largest === null) {
         return false;
      }

      // @
      $Largest->close(1009);

      // :
      return true;
   }

   /** Return this session's inbound hold to the worker ledger and end its deadline. */
   private function release (): void
   {
      if ($this->buffered) {
         self::$internal = true;
         try {
            $this->Buffers->release();
         }
         finally {
            self::$internal = false;
         }
      }
      $this->deadline = 0;
   }

   /**
    * Start the unfinished-message deadline (`maxMessageWallTime`, at least one
    * second) unless one is already running.
    */
   private function arm (): void
   {
      // ?
      if ($this->deadline !== 0) {
         return;
      }

      // @ Overflow-safe monotonic deadline (mirrors Decoder_HTTP2).
      $now = (int) hrtime(true);
      $wallTime = $this->wallTime; // a local: see establish()
      $seconds = max(1, $wallTime);
      $this->deadline = $seconds > intdiv(PHP_INT_MAX - $now, 1_000_000_000)
         ? PHP_INT_MAX
         : $now + ($seconds * 1_000_000_000);
   }

   /**
    * Send a text (default) or binary message to this client.
    *
    * `$fragment` > 0 splits the (post-compression) payload into frames of at
    * most that many bytes — one text/binary frame (FIN=0) followed by
    * continuation frames, the last with FIN=1. RSV1 marks the message, so the
    * compression bit rides only on the first frame.
    */
   public function send (string $payload, bool $binary = false, int $fragment = 0): bool
   {
      $opcode = $binary
         ? WS::OPCODE_BINARY
         : WS::OPCODE_TEXT;

      $rsv1 = 0;
      if ($this->Deflator !== null) {
         [$payload, $rsv1] = $this->deflate($payload);
      }

      // ? Single frame (default).
      if ($fragment <= 0 || strlen($payload) <= $fragment) {
         return $this->deliver(Frame::encode($opcode, $payload, true, $rsv1));
      }

      // @ Fragmented: the first frame carries the opcode (+RSV1); the rest are
      //   continuation frames; only the final fragment sets FIN.
      $frames = '';
      $length = strlen($payload);
      $first = true;
      for ($offset = 0; $offset < $length; $offset += $fragment) {
         $chunk = substr($payload, $offset, $fragment);
         $fin = ($offset + $fragment) >= $length;
         $frames .= Frame::encode(
            $first ? $opcode : WS::OPCODE_CONTINUATION,
            $chunk,
            $fin,
            $first ? $rsv1 : 0
         );
         $first = false;
      }

      // :
      return $this->deliver($frames);
   }

   /**
    * Send a ping control frame and arm the pong-wait.
    */
   public function ping (string $payload = ''): bool
   {
      $this->awaitingPong = true;

      return $this->deliver(Frame::encode(WS::OPCODE_PING, $payload));
   }

   /**
    * Send a close frame and end the connection.
    *
    * The connection ends through the transport's lingering close, once the
    * output owed before the Close frame is on the wire: what the peer still
    * sends is discarded instead of resetting the connection. A session that
    * already sent its Close (or lost its connection) sends nothing more.
    *
    * @return bool Whether this call sent the Close frame: written, or queued
    *         behind the output owed before it — `false` when the session had
    *         already closed or the write failed (the peer is gone).
    */
   public function close (int $code = 1000, string $reason = ''): bool
   {
      // ? One Close per session (RFC 6455 §5.5.1)
      if ($this->disconnected) {
         return false;
      }

      $sent = $this->deliver(Frame::encode(WS::OPCODE_CLOSE, pack('n', $code) . $reason));
      $this->disconnect();

      // @ Linger once the owed output drains — never an immediate close
      $this->Connection->finish();

      // :
      return $sent;
   }

   /**
    * Write an already-encoded frame to this client's socket (Channels\Member).
    * A session that sent its Close frame writes nothing more (RFC 6455
    * §5.5.1): it returns `false`.
    */
   public function deliver (#[SensitiveParameter] string $frame): bool
   {
      // ? No data after the Close frame
      if ($this->disconnected) {
         return false;
      }

      return $this->Connection->writing($this->Connection->Socket, strlen($frame), $frame);
   }

   /**
    * Join a channel (room).
    *
    * A disconnected session joins nothing — its teardown already left every
    * channel, and nothing would remove it again: the channel is returned
    * without it (a detached, empty one when no session holds that name).
    */
   public function join (string $channel): Channel
   {
      // ?: A session that is gone (a write that failed before the join, a
      //   client that left during an await) never enters a room
      if ($this->disconnected) {
         return Channels::find($channel) ?? new Channel($channel);
      }

      $Channel = Channels::fetch($channel);
      $Channel->join($this);
      $this->Channels[$channel] = $Channel;

      return $Channel;
   }

   /**
    * Leave a channel (room).
    */
   public function leave (string $channel): void
   {
      $Channel = $this->Channels[$channel] ?? null;
      if ($Channel === null) {
         return;
      }

      $Channel->leave($this);
      if ($Channel->count() === 0) {
         Channels::drop($channel);
      }
      unSet($this->Channels[$channel]);
   }

   /**
    * Broadcast a message to every member of a channel.
    *
    * @return int The number of members the message was sent to.
    */
   public function broadcast (string $channel, string $payload, bool $binary = false, bool $self = false): int
   {
      $opcode = $binary
         ? WS::OPCODE_BINARY
         : WS::OPCODE_TEXT;

      // @ Encode once, uncompressed — one frame serves every member, whether
      //   or not each one negotiated compression, so it carries no RSV1.
      $frame = Frame::encode($opcode, $payload);

      // @ Cross-worker fan-out: peer workers deliver to their own members.
      Relay::publish($channel, $frame);

      // ? No-create local lookup: a missing room here is a no-op, never a
      //   phantom channel in the registry.
      $Channel = Channels::find($channel);
      if ($Channel === null) {
         return 0;
      }

      // : Local recipient count (cross-worker recipients are not counted).
      return $Channel->broadcast($frame, $self ? null : $this);
   }

   /**
    * Enable permessage-deflate for this session from the negotiated params.
    *
    * The server imposes `server_no_context_takeover` and
    * `client_no_context_takeover` (RFC 7692 §7.1.1), so a compressed session
    * holds no zlib memory of its own: outbound messages share one compressor
    * per worker and window, flushed in full after every message, and each
    * inbound message is inflated by a fresh inflater.
    *
    * @param array<string, mixed> $params
    */
   public function compress (array $params): void
   {
      // * Config
      $params['server_no_context_takeover'] = true;
      $params['client_no_context_takeover'] = true;
      $this->extensions = $params;
      $this->serverNoContextTakeover = true;
      $this->clientNoContextTakeover = true;
      $bits = $params['server_max_window_bits'] ?? 15;
      $this->serverWindowBits = is_int($bits) ? $bits : 15;

      // @ One worker-shared compressor per window bound.
      $Deflator = self::$Deflators[$this->serverWindowBits]
         ?? deflate_init(ZLIB_ENCODING_RAW, ['window' => $this->serverWindowBits, 'level' => -1]);
      // ? Without a compressor, outbound messages go uncompressed (legal);
      //   inbound compressed messages still inflate.
      if ($Deflator === false) {
         $this->Deflator = null;
         return;
      }
      self::$Deflators[$this->serverWindowBits] = $Deflator;
      $this->Deflator = $Deflator;
   }

   /**
    * Inflate a compressed inbound message payload (RSV1).
    *
    * @return string|int|false Plaintext, 1009 when it exceeds the configured
    *   allowance, or false for invalid compressed data (close 1007).
    */
   public function inflate (string $payload): string|int|false
   {
      // ?
      if ($this->extensions === []) {
         return $payload;
      }

      // ! A fresh inflater per message (client_no_context_takeover is
      //   imposed): a full window decodes any client compressor window <= 15,
      //   and a back-reference to an earlier message is invalid data (1007).
      $Inflator = inflate_init(ZLIB_ENCODING_RAW, ['window' => 15]);
      if ($Inflator === false) {
         return false;
      }

      // @ Incremental inflation checks every bounded output part before it is
      //   retained, so the configured limit governs allocation as well as wire.
      //   `false` signals invalid compressed data — the decoder closes 1007.
      $this->Inflator = $Inflator;
      $limit = $this->messageLimit; // a local: see establish()
      try {
         $out = Inflater::inflate($Inflator, $payload, $limit);
      }
      finally {
         $this->Inflator = null;
      }

      // :
      return $out;
   }

   /**
    * Deflate an outbound message payload.
    *
    * @return array{string, int} The compressed payload and the RSV1 bit (0x40).
    */
   public function deflate (string $payload): array
   {
      // ?
      if ($this->Deflator === null) {
         return [$payload, 0];
      }

      // @ A full flush per message: the shared compressor carries nothing
      //   from one message (or session) into the next.
      $out = Deflater::deflate($this->Deflator, $payload, false);
      // ? zlib failed: the context state is unknown — drop it from the pool
      //   (the next handshake creates another) and send this one plain.
      if ($out === false) {
         if ((self::$Deflators[$this->serverWindowBits] ?? null) === $this->Deflator) {
            unset(self::$Deflators[$this->serverWindowBits]);
         }
         $this->Deflator = null;

         return [$payload, 0];
      }

      // :
      return [$out, 0x40];
   }

   /**
    * Heartbeat / liveness supervisor (periodic). Pings only an idle peer and
    * reaps it on a missed pong, peer EOF, or idle-timeout.
    */
   public function supervise (): void
   {
      $Connection = $this->Connection;

      // ? Already closing/closed.
      if ($this->disconnected || $Connection->status > Connections::STATUS_ESTABLISHED) {
         $this->disconnect();
         return;
      }

      // ? Peer closed the socket.
      if (@Probe::end($Connection->Socket)) {
         $this->disconnect();
         $Connection->close();
         return;
      }

      // ? An unfinished inbound message outlived its deadline — the peer keeps
      //   bytes flowing (so it is never idle) but never completes it.
      if ($this->deadline !== 0 && hrtime(true) >= $this->deadline) {
         $this->close(1008);
         return;
      }

      // # Heartbeat mode
      $heartbeat = $this->heartbeat;
      if ($heartbeat > 0) {
         // ? Recent inbound activity — peer is alive, reset the pong-wait.
         if ((time() - $this->lastActivity) < $heartbeat) {
            $this->awaitingPong = false;
            return;
         }
         // ? A prior ping went unanswered and the peer is still silent — dead.
         if ($this->awaitingPong) {
            $this->disconnect();
            $Connection->close();
            return;
         }
         // @ Probe the idle peer.
         $this->ping();
         return;
      }

      // # Idle-timeout mode (heartbeat disabled).
      $idle = $this->timeout;
      if ($idle !== null && $idle > 0 && (time() - $this->lastActivity) >= $idle) {
         $this->disconnect();
         $Connection->close();
      }
   }
}
