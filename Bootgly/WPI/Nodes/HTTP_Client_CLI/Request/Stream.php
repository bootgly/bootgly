<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;


use Closure;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;


/**
 * Per-request streaming state (response `$Sink`, request `$Source`, idle clock,
 * backpressure watermarks and transport stream binding).
 *
 * Allocated on `Request::$Stream` only when a request opts into `$Sink`,
 * `$Source`, or `$idleTimeout` — buffered requests keep `null` with zero cost.
 */
final class Stream
{
   use Redactable;


   // * Config
   /**
    * Optional response body sink: `Closure(string $chunk, Response $Response): mixed`.
    * Returning `false` cancels the call cleanly; throwing cancels and propagates.
    *
    * @var null|Closure(string,Response):mixed
    */
   public null|Closure $Sink;
   /**
    * Optional request body source: `Closure(int=): (null|string)`.
    * Non-empty string = bytes to send; `''` = nothing yet; `null` = end of body.
    *
    * @var null|Closure
    */
   public null|Closure $Source;
   /**
    * Idle peer timeout in seconds (`null` or `0.0` = disabled).
    * Runs only while awaiting peer progress — paused while `$Sink` or `$Source` runs.
    */
   public null|float $idleTimeout;

   // * Data
   // # Inbound (`$Sink`)
   /** @var array<int,string> Decoded inbound body chunks awaiting delivery on the caller's Fiber/stack. */
   public array $chunks = [];
   /** Undelivered body bytes currently queued in `$chunks`. */
   public int $undelivered = 0;
   /** Whether at least one chunk has already been delivered to `$Sink` (disables retry). */
   public bool $delivered = false;
   /** Whether this response leg's body is being discarded (followed 3xx or `retryOn` status). */
   public bool $discarding = false;
   /** Whether HTTP/1.1 `EVENT_READ` is paused above high watermark, or HTTP/2 per-stream `$Sink` delivery & window replenishment is paused (`return 0`). */
   public bool $paused = false;
   /** HTTP/2 inbound bytes accepted by `$Sink` with deferred stream `WINDOW_UPDATE` (`credit()`). */
   public int $deferredAck = 0;
   /** Whether the wire response reached EOF and is awaiting remaining `$chunks` delivery. */
   public bool $eofPending = false;
   /** Whether `$Sink` is currently executing (possibly suspended on an embedded Fiber) for this request. */
   public bool $inSink = false;
   /** Whether final response head was already populated on `$Request->Response` (HTTP/2 streaming). */
   public bool $headed = false;
   // # Outbound (`$Source`)
   /** Whether `$Source` has been invoked at least once (prevents replaying on redirect/retry). */
   public bool $sourceRead = false;
   /** Whether `$Source` has returned `null` (or was closed by early response/cancel). */
   public bool $sourceEnded = false;
   /** Whether `$Source` returned `''` ("nothing yet") and is awaiting an event to poll again. */
   public bool $sourceWaiting = false;
   /** On HTTP/1.1: whether outbound `$Source` bytes are framed with `Transfer-Encoding: chunked`. */
   public bool $sourceChunked = true;
   /** On HTTP/1.1 with explicit `Content-Length`: expected total bytes (`null` = chunked). */
   public null|int $sourceDeclared = null;
   /** Total bytes emitted by `$Source` so far. */
   public int $sourceSent = 0;
   // # Transport binding & idle clock
   /** Active socket ID carrying this streaming request (`0` = none). */
   public int $socketId = 0;
   /** Active HTTP/2 stream ID (`0` = HTTP/1.1 or unattached). */
   public int $streamId = 0;
   /** Active monotonic idle-timeout timer ID (`0` = none). */
   public int $idleTimer = 0;
   /** Active monotonic idle-timeout deadline in nanoseconds (`0` = none). */
   public int $idleDeadline = 0;
   /** Remaining idle-timeout budget in nanoseconds captured on `pause()` (`0` = full timeout). */
   public int $idleRemaining = 0;
   /** Active deferred resume-read timer ID (`0` = none). */
   public int $resumeTimer = 0;
   /** Whether the idle timer is paused while `$Sink` or `$Source` runs. */
   public bool $idlePaused = false;
   /** Whether this request is counted in `HTTP_Client_CLI::$idleTracked`. */
   public bool $idleTracked = false;
   /** Pre-computed backoff delay when a `retryOn` leg was accepted at the head. */
   public null|float $retryDelayCached = null;
   /**
    * Validated response trailers held until any queued `$chunks` finish draining into `$Sink`.
    *
    * @var array<string,string|array<int,string>>
    */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   public array $pendingTrailers = [];
   /**
    * Redirect target already decided at the response head so `redirect()` never
    * evaluates `$Redirection` twice for the same hop.
    *
    * @var null|array{host:string,name:string,port:int,path:string,secure:bool,same:bool}
    */
   public null|array $redirectTarget = null;
   /** Whether redirect eligibility was already screened at the response head for this hop. */
   public bool $redirectScreened = false;


   /**
    * @param null|Closure(string,Response):mixed $Sink
    * @param null|Closure $Source
    * @param null|float $idleTimeout
    */
   public function __construct (
      null|Closure $Sink = null,
      null|Closure $Source = null,
      null|float $idleTimeout = null
   )
   {
      // * Config
      $this->Sink = $Sink;
      $this->Source = $Source;
      $this->idleTimeout = $idleTimeout;
      $this->sourceEnded = $Source === null;
   }

   /**
    * Reset per-leg streaming transport state (redirect leg or retry attempt).
    *
    * @return void
    */
   public function clear (): void
   {
      $this->chunks = [];
      $this->undelivered = 0;
      $this->discarding = false;
      $this->paused = false;
      $this->deferredAck = 0;
      $this->eofPending = false;
      $this->inSink = false;
      $this->headed = false;
      $this->sourceEnded = $this->Source === null;
      $this->sourceWaiting = false;
      $this->sourceSent = 0;
      $this->socketId = 0;
      $this->streamId = 0;
      $this->idlePaused = false;
      $this->idleDeadline = 0;
      $this->idleRemaining = 0;
      $this->retryDelayCached = null;
      $this->pendingTrailers = [];
      $this->redirectTarget = null;
      $this->redirectScreened = false;
   }
}
