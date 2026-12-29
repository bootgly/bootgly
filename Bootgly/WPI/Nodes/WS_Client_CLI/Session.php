<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Client_CLI;


use const ZLIB_ENCODING_RAW;
use function deflate_init;
use function hrtime;
use function inflate_init;
use function is_int;
use function max;
use function pack;
use function strlen;
use function substr;
use function time;
use DeflateContext;
use InflateContext;
use InvalidArgumentException;

use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Timer;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Modules\WS\Deflater;
use Bootgly\WPI\Modules\WS\Inflater;
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame;


/**
 * Per-connection client state: the negotiated session, the framing buffers, the
 * permessage-deflate contexts, and the outbound API (send / ping / close).
 *
 * Compression keeps one context per direction: the client deflates its
 * OUTBOUND messages with the negotiated client window (dropping the window
 * after each message under `client_no_context_takeover`) and inflates the
 * server's INBOUND messages with a full window.
 */
class Session
{
   // * Data
   public WS_Client_CLI $Client;                    // owning client (instance hooks + policy)
   public Connection $Connection;
   public string $key;                              // the Sec-WebSocket-Key we sent (verifies accept)
   // @ Negotiated
   public string $subprotocol = '';
   /** @var array<string, mixed> */
   public array $extensions = [];
   // @ Offered — what the client sent, used to validate the server's response.
   /** @var array<string> */
   public array $offeredSubprotocols = [];
   public bool $offeredCompression = false;
   // @ Compression (permessage-deflate, RFC 7692 — client roles)
   public null|InflateContext $Inflator = null;
   public null|DeflateContext $Deflator = null;
   public bool $clientNoContextTakeover = false;
   public bool $serverNoContextTakeover = false;
   public int $clientWindowBits = 15;

   // * Metadata
   // @ Lifecycle
   public bool $established = false;
   public bool $disconnected = false;
   public bool $closing = false;        // a graceful close was initiated (suppresses client reconnect)
   public bool $closeAfterWrite = false; // close transport only after the queued close frame drains
   public int $closeTimer = 0;           // one-shot monotonic close-drain deadline
   // @ Framing
   public string $carry = '';                       // trailing partial-frame bytes between reads
   public string $reassembly = '';                  // concatenated fragment payloads
   public int $reassemblyOpcode = 0;                // opcode of the first fragment; 0 = idle
   public bool $reassemblyCompressed = false;       // RSV1 of the first fragment
   public string $utf8Pending = '';                 // trailing incomplete UTF-8 bytes
   public null|Message $Message = null;             // completed message surfaced to the node
   // @ Liveness
   public int $lastActivity = 0;
   public bool $awaitingPong = false;
   /**
    * The supervisor's timer id (0 = none): a recurring timer of the client's
    * event loop when it offers them, a static `Timer` task otherwise.
    */
   public int $timer = 0;
   /** The loop that owns `$timer`; null while the static `Timer` does. */
   private null|Repeating $Loop = null;
   public null|string $pong = null;                 // latest server PING payload parked while output is backpressured


   public function __construct (Connection $Connection, string $key, WS_Client_CLI $Client)
   {
      // * Data
      $this->Client = $Client;
      $this->Connection = $Connection;
      $this->key = $key;

      // * Metadata
      $this->lastActivity = time();
   }

   /**
    * Mark the connection established (the 101 was verified), install the
    * optional heartbeat supervisor, and fire the Connected hook.
    */
   public function establish (): void
   {
      // ?
      if ($this->established) {
         return;
      }
      $this->established = true;
      $this->lastActivity = time();

      // @ Liveness supervisor — always armed so an abrupt TCP EOF (a peer reset
      //   with no WS close frame) is reaped and `Disconnected` fires instead of
      //   the loop hanging. When heartbeat is enabled it also pings idle peers.
      //   Interval = the heartbeat cadence, or 1s as a pure EOF reaper.
      $interval = $this->Client->heartbeatInterval > 0
         ? $this->Client->heartbeatInterval
         : 1;
      // ? One timer owner: a loop with recurring timers runs the supervisor
      //   itself — its id never joins `Connection::$timers` (static `Timer`
      //   ids), and disconnect() reaches it on every close path
      $Loop = $this->Client->Event;
      if ($Loop instanceof Repeating) {
         try {
            $this->timer = $Loop->repeat((float) $interval, $this->supervise(...));
            $this->Loop = $Loop;
         }
         catch (InvalidArgumentException) {
            // ? An interval beyond what the loop can schedule never comes
            //   due: the session runs unsupervised
         }
      }
      else {
         $timer = Timer::add(interval: $interval, handler: [$this, 'supervise']);
         if ($timer !== false) {
            $this->timer = $timer;
            $this->Connection->timers[] = $timer;
         }
      }

      // # Hook
      if ($this->Client->onConnected !== null) {
         ($this->Client->onConnected)($this);
      }
   }

   /**
    * Mark the connection disconnected, stop the supervisor, and fire the
    * Disconnected hook. Idempotent.
    */
   public function disconnect (): void
   {
      // @ A completed/aborted transport no longer needs the close-drain guard.
      $this->disarm();

      // ?
      if ($this->disconnected) {
         return;
      }
      $this->disconnected = true;
      $this->pong = null;

      // @ Stop the heartbeat supervisor, on the owner that runs it.
      $Loop = $this->Loop;
      $this->Loop = null;
      $timer = $this->timer;
      $this->timer = 0;
      if ($timer !== 0) {
         if ($Loop !== null) {
            $Loop->cancel($timer);
         }
         else {
            Timer::del($timer);
         }
      }

      // # Hook
      if ($this->Client->onDisconnected !== null) {
         ($this->Client->onDisconnected)($this);
      }
   }

   /**
    * Send a text (default) or binary message to the server.
    *
    * `$fragment` > 0 splits the (post-compression) payload into frames of at
    * most that many bytes — one text/binary frame (FIN=0) followed by
    * continuation frames, the last with FIN=1.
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
      $sent = $this->deliver(Frame::encode(WS::OPCODE_PING, $payload));
      if ($sent) {
         $this->awaitingPong = true;
      }

      return $sent;
   }

   /**
    * Send a close frame and tear the connection down.
    *
    * On a session that dropped, there is nothing left to close: its reconnection, if any, is given
    * up, and `WS_Client_CLI->connect()` returns, at the end of the dial when the client is dialing.
    *
    * @return bool Whether a close was initiated here, or is still draining.
    */
   public function close (int $code = 1000, string $reason = ''): bool
   {
      // ? Dropped already
      if ($this->disconnected && $this->closing === false) {
         $this->closing = true;
         $this->Client->cancel($this);

         return false;
      }

      // ? Idempotent while a close is draining; never enqueue a second close
      //   frame. Once disconnected there is no close left to initiate.
      if ($this->closing) {
         return $this->disconnected === false
            && $this->Connection->status === Connection::STATUS_ESTABLISHED;
      }

      $this->closing = true;
      $this->closeAfterWrite = true;
      if ($this->queue(
         Frame::encode(WS::OPCODE_CLOSE, pack('n', $code) . $reason),
         allowClosing: true
      ) === false) {
         $this->closeAfterWrite = false;
         $this->disconnect();
         $this->Connection->close();

         return false;
      }

      // ? A normal WS client has a write-completion router which performs the
      //   close. Keep standalone Session use deterministic when the frame was
      //   accepted immediately but no router is installed.
      if (
         $this->Connection->output === ''
         && $this->Connection->status === Connection::STATUS_ESTABLISHED
      ) {
         $this->closeAfterWrite = false;
         $this->disconnect();
         $this->Connection->close();
      }
      else if ($this->Connection->output !== '') {
         // ! Read dispatch precedes write dispatch in Select. Stop reading so
         //   a simultaneous peer EOF cannot discard the queued close frame.
         $this->Connection->draining = true;
         $this->Client->Event->del(
            $this->Connection->Socket,
            $this->Client->Event::EVENT_READ
         );
         $this->arm();
      }

      return true;
   }

   /**
    * Bound a backpressured close-frame drain with the monotonic event clock.
    */
   private function arm (): void
   {
      $timeout = $this->Client->closeTimeout;
      if ($timeout <= 0.0) {
         $this->expire();

         return;
      }

      $nanoseconds = (int) max(1.0, $timeout * 1_000_000_000);
      $this->closeTimer = $this->Client->Event->defer(
         (int) hrtime(true) + $nanoseconds,
         function (): void {
            // ! Select removes a one-shot before dispatching it.
            $this->closeTimer = 0;
            $this->expire();
         }
      );
   }

   /**
    * Force transport teardown when the peer never drains the close frame.
    */
   private function expire (): void
   {
      if ($this->closeAfterWrite === false || $this->disconnected) {
         return;
      }

      $this->closeAfterWrite = false;
      $this->disconnect();
      $this->Connection->close();
   }

   /** Cancel the one-shot close deadline after drain or disconnect. */
   private function disarm (): void
   {
      if ($this->closeTimer === 0) {
         return;
      }

      $this->Client->Event->cancel($this->closeTimer);
      $this->closeTimer = 0;
   }

   /**
    * Queue an already-encoded frame and opportunistically flush it.
    *
    * A successful return means the complete frame was accepted by the local
    * output queue, not necessarily by the kernel. A short/zero socket write
    * retains the suffix and arms write readiness until every queued byte has
    * drained. Later frames append in order and can never replace that suffix.
    */
   public function deliver (string $frame): bool
   {
      return $this->queue($frame);
   }

   /**
    * Internal queue path; only close() may enqueue while closing is already
    * true, which preserves reconnect suppression if the synchronous write fails.
    */
   private function queue (string $frame, bool $allowClosing = false): bool
   {
      $Connection = $this->Connection;
      if (
         $this->disconnected
         || ($this->closing && $allowClosing === false)
         || $Connection->status !== Connection::STATUS_ESTABLISHED
      ) {
         return false;
      }

      // @ A ping answer parked while output was backpressured rides ahead of
      //   the next frame queued (§5.5.2), so steady sending never starves it
      //   and a close never drops it.
      if ($this->pong !== null) {
         $answer = Frame::encode(WS::OPCODE_PONG, $this->pong);
         $frame = "{$answer}{$frame}";
         $this->pong = null;
      }

      // ? Preserve the authoritative suffix from an earlier short write.
      if ($Connection->output !== '') {
         $Connection->output .= $frame;
         if ($this->Client->Event->add(
            $Connection->Socket,
            $this->Client->Event::EVENT_WRITE,
            $Connection
         ) === false) {
            $Connection->close();

            return false;
         }

         return true;
      }

      $Connection->output = $frame;
      $accepted = $Connection->writing($Connection->Socket, strlen($frame));
      if ($accepted === false) {
         return false;
      }

      // ? Zero/short progress yields from writing(); keep the connection in
      //   the readiness loop. The completion hook removes this registration.
      if ($Connection->output !== '') {
         if ($this->Client->Event->add(
            $Connection->Socket,
            $this->Client->Event::EVENT_WRITE,
            $Connection
         ) === false) {
            $Connection->close();

            return false;
         }
      }

      return true;
   }

   /**
    * Enable permessage-deflate for this session from the negotiated params.
    *
    * @param array<string, mixed> $params
    */
   public function compress (array $params): void
   {
      // * Config
      $this->extensions = $params;
      $this->serverNoContextTakeover = (bool) ($params['server_no_context_takeover'] ?? false);
      $this->clientNoContextTakeover = (bool) ($params['client_no_context_takeover'] ?? false);
      $bits = $params['client_max_window_bits'] ?? 15;
      $this->clientWindowBits = is_int($bits) ? $bits : 15;

      // @ The inflater always uses a full window so it can decode any server
      //   compressor window <= 15; the deflater honors the negotiated bound.
      $Inflator = inflate_init(ZLIB_ENCODING_RAW, ['window' => 15]);
      $Deflator = deflate_init(ZLIB_ENCODING_RAW, ['window' => $this->clientWindowBits, 'level' => -1]);

      // ? Disable compression entirely if either context could not be created.
      if ($Inflator === false || $Deflator === false) {
         $this->Inflator = null;
         $this->Deflator = null;
         return;
      }
      $this->Inflator = $Inflator;
      $this->Deflator = $Deflator;
   }

   /**
    * Inflate a compressed inbound (server) message payload (RSV1).
    *
    * @return string|int|false Plaintext, 1009 when it exceeds the configured
    *   allowance, or false for invalid compressed data (close 1007).
    */
   public function inflate (string $payload): string|int|false
   {
      // ?
      if ($this->Inflator === null) {
         return $payload;
      }

      // @ Incremental inflation checks every bounded output part before it is
      //   retained, so the configured limit governs allocation as well as wire.
      $out = Inflater::inflate(
         $this->Inflator,
         $payload,
         $this->Client->maxMessageSize
      );
      // ? Overflow advanced this context; the decoder closes the Session and
      //   no later message may continue from the partial dictionary.
      if (is_int($out)) {
         $this->Inflator = null;

         return $out;
      }
      // : `false` signals invalid compressed data — the decoder closes 1007.
      if ($out === false) {
         return false;
      }

      // @ Per-message context reset when the server negotiated no-context-takeover.
      if ($this->serverNoContextTakeover) {
         $Inflator = inflate_init(ZLIB_ENCODING_RAW, ['window' => 15]);
         $this->Inflator = $Inflator !== false
            ? $Inflator
            : null;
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

      // @ Without client context takeover, a full flush per message drops the
      //   window, so the server can inflate each message on its own.
      $out = Deflater::deflate(
         $this->Deflator,
         $payload,
         $this->clientNoContextTakeover === false
      );
      if ($out === false) {
         return [$payload, 0];
      }

      // :
      return [$out, 0x40];
   }

   /**
    * Heartbeat / liveness supervisor (periodic). Pings only an idle peer and
    * reaps it on a missed pong or peer EOF.
    */
   public function supervise (): void
   {
      $Connection = $this->Connection;

      // ? Already closing/closed.
      if ($this->disconnected || $this->closing) {
         return;
      }

      // ? Peer closed the socket (EOF) — reap an abrupt TCP close that sent no
      //   WS close frame, firing `Disconnected` and ending the loop.
      if (@Probe::end($Connection->Socket)) {
         $this->disconnect();
         $Connection->close();
         return;
      }

      // ? Heartbeat disabled — the supervisor is a pure EOF reaper; never ping.
      if ($this->Client->heartbeatInterval <= 0) {
         return;
      }

      // ? Recent inbound activity — peer is alive, reset the pong-wait.
      if ((time() - $this->lastActivity) < $this->Client->heartbeatInterval) {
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
   }
}
