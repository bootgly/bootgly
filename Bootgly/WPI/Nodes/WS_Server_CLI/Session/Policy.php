<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI\Session;


use Closure;

use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;


/**
 * The limits and handlers of the sessions one WebSocket endpoint opens.
 *
 * A `Session` built with a Policy reads its limits and handlers from it, and
 * never from the process-wide statics `WS_Server_CLI` configures: the
 * sessions an `HTTP_Server_CLI` route upgrades (`WS_Server_CLI\Upgrade`) carry
 * their endpoint's own Policy, so two endpoints never share one. A session
 * without a Policy (the dedicated server's) reads the statics live.
 *
 * Immutable: an endpoint that changes a handler builds a new Policy, which
 * applies to the sessions it opens from then on.
 */
class Policy
{
   // * Config
   // # Limits
   /** Seconds between heartbeat pings sent to an idle peer (`0` disables them). */
   public private(set) int $heartbeatInterval;
   /**
    * Seconds of inbound silence before the session is closed, when the
    * heartbeat is off (`heartbeatInterval` `0`); `null` keeps it off.
    */
   public private(set) null|int $idleTimeout;
   /** Maximum size, in bytes, of a single inbound frame — close `1009` past it. */
   public private(set) int $maxFrameSize;
   /** Maximum size, in bytes, of a reassembled inbound message — close `1009` past it. */
   public private(set) int $maxMessageSize;
   /**
    * Seconds an unfinished inbound message may stay held, from its first held
    * byte to its final frame — close `1008` past it (at least one).
    */
   public private(set) int $maxMessageWallTime;
   // # Handlers
   /** The message handler: `fn (Session $Session, Message $Message): null|string`. */
   public private(set) null|Closure $Handler;
   /** Runs once the session is established: `fn (Session $Session): void`. */
   public private(set) null|Closure $Connected;
   /** Runs once the session is disconnected: `fn (Session $Session): void`. */
   public private(set) null|Closure $Disconnected;


   /**
    * @param int $heartbeatInterval Seconds between heartbeat pings (`0` disables them).
    * @param null|int $idleTimeout Seconds of silence before closing, when `$heartbeatInterval`
    *        is `0`; `null` keeps it off. With the heartbeat on, a peer that answers pings is
    *        never closed as idle (one that misses a pong is).
    * @param int $maxFrameSize Maximum inbound frame size, in bytes.
    * @param int $maxMessageSize Maximum inbound message size, in bytes.
    * @param int $maxMessageWallTime Seconds an unfinished inbound message may stay held.
    * @param null|Closure $Handler The message handler.
    * @param null|Closure $Connected The Connected handler.
    * @param null|Closure $Disconnected The Disconnected handler.
    */
   public function __construct (
      int $heartbeatInterval = Configs::HEARTBEAT_INTERVAL,
      null|int $idleTimeout = null,
      int $maxFrameSize = Configs::MAX_FRAME_SIZE,
      int $maxMessageSize = Configs::MAX_MESSAGE_SIZE,
      int $maxMessageWallTime = Configs::MAX_MESSAGE_WALL_TIME,
      null|Closure $Handler = null,
      null|Closure $Connected = null,
      null|Closure $Disconnected = null
   )
   {
      // * Config
      // # Limits
      $this->heartbeatInterval = $heartbeatInterval;
      $this->idleTimeout = $idleTimeout;
      $this->maxFrameSize = $maxFrameSize;
      $this->maxMessageSize = $maxMessageSize;
      $this->maxMessageWallTime = $maxMessageWallTime;
      // # Handlers
      $this->Handler = $Handler;
      $this->Connected = $Connected;
      $this->Disconnected = $Disconnected;
   }
}
