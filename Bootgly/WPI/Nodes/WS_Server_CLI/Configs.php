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


use Closure;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Argument;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs as TCPConfigs;
use Bootgly\WPI\Modules\HTTP\Origin;


/**
 * Server configuration of a WebSocket Server.
 *
 * Handed to `WS_Server_CLI->configure()`, which accepts one Configs per
 * concern and applies them in any order.
 *
 * Named arguments only: `$Named` is a guard slot no named call ever fills, so
 * a positional `new Configs('0.0.0.0', 8080, 4)` is rejected by the engine
 * (and flagged by static analysis) before it can silently bind the wrong
 * values.
 */
class Configs extends TCPConfigs
{
   // # Session policy defaults
   //   The one source of these defaults: the constructor below, `Session`'s
   //   statics, `Session\Policy` and `Upgrade` all read them.
   /** Default seconds between heartbeat pings sent to an idle peer. */
   public const int HEARTBEAT_INTERVAL = 30;
   /** Default maximum size, in bytes, of a single inbound frame (1 MiB). */
   public const int MAX_FRAME_SIZE = 1048576;
   /** Default maximum size, in bytes, of a reassembled inbound message (8 MiB). */
   public const int MAX_MESSAGE_SIZE = 8388608;
   /** Default seconds an unfinished inbound message may stay held. */
   public const int MAX_MESSAGE_WALL_TIME = 60;

   // * Config
   // # Session policy
   /** Seconds between heartbeat pings sent to an idle peer. */
   public private(set) int $heartbeatInterval;
   /**
    * Seconds of silence before a session is closed, when `heartbeatInterval`
    * is `0`; `null` keeps it off.
    */
   public private(set) null|int $idleTimeout;
   /** Maximum size, in bytes, of a single inbound frame. */
   public private(set) int $maxFrameSize;
   /** Maximum size, in bytes, of a reassembled inbound message. */
   public private(set) int $maxMessageSize;
   /**
    * Seconds an unfinished inbound message (or a frame spanning reads) may stay
    * held, from its first held byte to its final frame — past it the session
    * closes 1008. At least one; there is no off switch.
    */
   public private(set) int $maxMessageWallTime;
   // # Handshake policy
   /** @var array<string> Server-supported subprotocols, in preference order. */
   public private(set) array $subprotocols;
   /** Per-message deflate (RFC 7692) negotiation. */
   public private(set) bool $compression;
   /** @var array<object> Handshake authentication guards. */
   public private(set) array $Guards;
   /**
    * Browser origins allowed to upgrade, as serialized origins
    * (`scheme://host[:port]`, lowercased with default `http`/`https` ports made
    * explicit). Empty keeps origin checking off (preserving cross-origin
    * dedicated servers by default); non-empty refuses any browser handshake
    * whose `Origin` is not listed with `403` before guards run (clients that
    * send no `Origin` are still admitted).
    *
    * @var array<int,string>
    */
   public private(set) array $origins;
   // # Connection-exhaustion caps
   /** Maximum established connections per worker. */
   public private(set) null|int $maxConnections;
   /** Maximum established connections per client IP. */
   public private(set) null|int $maxConnectionsPerIP;
   /** Selector entries each worker keeps free for its own dependency I/O (see `TCP_Server_CLI::$headroom`). */
   public private(set) null|int $headroom;
   // # Memory budget
   /**
    * Worker-wide bytes held between reads, at their allocator footprint —
    * pending output and inbound holds (partial frames, unfinished messages;
    * at most half) share it (see `TCP_Server_CLI::$maxWorkerPendingBytes`);
    * an inbound hold that does not fit closes the largest inbound holder (while
    * it holds more than the asking session would), or the asking session, with
    * 1009. Lowered to half of `memory_limit` at start, with a warning, when it
    * does not fit. `null` keeps the transport default (64 MiB).
    */
   public private(set) null|int $maxWorkerPendingBytes;
   // # HTTP fallback
   /** Responder for plain (non-upgrade) requests — e.g. the client page. */
   public private(set) null|Closure $Fallback;


   /**
    * @param Argument $Named Guard slot — never pass it; it only rejects positional calls.
    * @param null|array<string,mixed> $secure Secure SSL/TLS Stream Context options.
    * @param array<string> $subprotocols Server-supported subprotocols, in preference order.
    * @param array<object> $Guards Handshake authentication guards.
    * @param array<string> $origins Browser origins allowed to upgrade (`scheme://host[:port]`, an ASCII host — an IDN in punycode —, no wildcard, path, trailing slash or userinfo); empty keeps origin checking off.
    * @param int $maxRequests Dispatches after which a worker recycles (`0` = never) — see `TCP_Server_CLI\Configs`.
    * @param float $jitter Spread of each worker's limit, a fraction from `0` to `1`.
    * @param int|string $maxMemory Memory ceiling of a worker in bytes, or a size such as `"512M"`; `0` = none.
    * @param bool $collectors Register the transport and loop-lag probes in each worker — see `TCP_Server_CLI\Configs`.
    * @param array<array-key,mixed> $Listeners Additional listeners (`TCP_Server_CLI\Configs\Listener`) served under the same master and worker pool.
    *
    * @throws InvalidArgumentException When an `origins` entry is not a valid serialized origin, a recycling option is out of range, or `Listeners` is invalid (see `TCP_Server_CLI\Configs`).
    */
   public function __construct (
      Argument $Named = Argument::Undefined,
      null|string $host = null,
      null|int $port = null,
      null|int $workers = null,
      #[SensitiveParameter] null|array $secure = null,
      null|string $user = null,
      null|string $group = null,
      int $heartbeatInterval = self::HEARTBEAT_INTERVAL,
      null|int $idleTimeout = null,
      int $maxFrameSize = self::MAX_FRAME_SIZE,
      int $maxMessageSize = self::MAX_MESSAGE_SIZE,
      int $maxMessageWallTime = self::MAX_MESSAGE_WALL_TIME,
      array $subprotocols = [],
      bool $compression = true,
      array $Guards = [],
      array $origins = [],
      null|int $maxConnections = null,
      null|int $maxConnectionsPerIP = null,
      null|int $headroom = null,
      null|int $maxWorkerPendingBytes = null,
      null|Closure $Fallback = null,
      int $maxRequests = 0,
      float $jitter = 0.1,
      int|string $maxMemory = 0,
      bool $collectors = false,
      array $Listeners = []
   )
   {
      parent::__construct(
         host: $host,
         port: $port,
         workers: $workers,
         secure: $secure,
         user: $user,
         group: $group,
         maxRequests: $maxRequests,
         jitter: $jitter,
         maxMemory: $maxMemory,
         collectors: $collectors,
         Listeners: $Listeners
      );

      // * Config
      // # Session policy
      $this->heartbeatInterval = $heartbeatInterval;
      $this->idleTimeout = $idleTimeout;
      $this->maxFrameSize = $maxFrameSize;
      $this->maxMessageSize = $maxMessageSize;
      $this->maxMessageWallTime = $maxMessageWallTime;
      // # Handshake policy
      $this->subprotocols = $subprotocols;
      $this->compression = $compression;
      $this->Guards = $Guards;
      $this->origins = Origin::normalize($origins, label: 'WS_Server_CLI origin');
      // # Connection-exhaustion caps
      $this->maxConnections = $maxConnections;
      $this->maxConnectionsPerIP = $maxConnectionsPerIP;
      $this->headroom = $headroom;
      // # Memory budget
      $this->maxWorkerPendingBytes = $maxWorkerPendingBytes;
      // # HTTP fallback
      $this->Fallback = $Fallback;
   }
}
