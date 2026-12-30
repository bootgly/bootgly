<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;


use function max;
use function strlen;
use Closure;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Throwable;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Events\Delay;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP;


/**
 * Pull-based streamed HTTP/2 request body reader.
 *
 * Attached to `Request\Raw\Body` when an HTTP/2 request matches an opt-in
 * streamed route at `HEADERS` time. Chunks are read inside a live
 * `Response::defer()` Fiber via `$Request->Body->read()`:
 * - Only the **stream** receive window reopens as the handler consumes chunks;
 *   the connection receive window is returned on arrival so one unread upload
 *   never stalls sibling streams.
 * - EOF (`null`) is returned ONLY after `END_STREAM` with matching declared
 *   `Content-Length`; a short body, length mismatch, size limit breach,
 *   timeout, peer `RST_STREAM`, or transport disconnect throws `Failure`.
 */
final class Reader
{
   use Redactable;


   /** Minimum real DATA octets required to refresh the streamed idle deadline. */
   public const int IDLE_QUANTUM = 16_384;
   /** Maximum coalesced byte size per queued chunk entry (prevents 1-byte DATA heap amplification). */
   private const int COALESCE_LIMIT = 16_384;

   // * Config
   /** Effective total decoded-body byte ceiling (`0` = unlimited; tightened by `BodyParser`). */
   public private(set) int $maxBytes;

   // * Data
   /** Optional per-stream wall-time override in seconds (`null` = server default, `0` = disabled). */
   public private(set) null|int $wallTimeout = null;
   /** Optional per-stream idle-time override in seconds (`null` = server default, `0` = disabled). */
   public private(set) null|int $idleTimeout = null;
   /** Real decoded octets required to refresh the streamed idle deadline. */
   public private(set) int $idleQuantum = self::IDLE_QUANTUM;
   /**
    * Validated trailing header fields received with `END_STREAM`, available
    * once EOF is reached.
    *
    * @var array<string, string|array<int, string>>
    */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   public private(set) array $trailers = [];

   // * Metadata
   /** Total decoded body octets received from the peer so far. */
   public private(set) int $received = 0;
   /** Undelivered decoded body octets currently queued in memory. */
   public private(set) int $buffered = 0;
   /** Whether `END_STREAM` arrived cleanly with matching `Content-Length`. */
   public private(set) bool $ended = false;
   /** Whether the reader was closed or failed. */
   public private(set) bool $closed = false;
   /** Whether a deferred Fiber is currently parked inside `read()`. */
   public private(set) bool $awaiting = false;
   /** Terminal stream failure, if any. */
   public private(set) null|Failure $Failure = null;

   /** @var array<int, array{0: string, 1: int}> Queued `[decodedData, wirePayloadBytes]` tuples. */
   #[Secret]
   private array $chunks = [];
   private int $head = 0;
   private int $tail = 0;
   /** Real decoded octets received since last idle-deadline refresh. */
   private int $idleProgress = 0;
   /** @var null|Closure(int): void Reopens stream receive window by consumed wire bytes. */
   private null|Closure $Replenish;
   /** @var null|Closure(int, int): void Releases `(releasedBytes, heldBefore)` from `Decoder_HTTP2\Bodies`. */
   private null|Closure $Release;
   /** @var null|Closure(Delay): bool Parks current deferred Fiber through `Response`. */
   private null|Closure $Park;
   /** @var null|Closure(null|int, null|int, null|int): void Applies per-stream wall/idle timeout overrides on `Decoder_HTTP2\Stream`. */
   private null|Closure $Tune;
   /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
   private null|WeakReference $Fiber = null;
   private null|Cancellation $Lease = null;
   private bool $woken = false;
   /** Whether `read()` has actually observed and returned `null` EOF. */
   private bool $eof = false;
   /** @var null|Closure(Delay): bool Worker-bound Response pause bridge. */
   private static null|Closure $Pause = null;
   /** @var null|Closure(null|Fiber<mixed,mixed,mixed,mixed>): bool Worker-bound Evictions check bridge. */
   private static null|Closure $Check = null;


   /**
    * Register the worker-level Response pause and eviction-check bridges once
    * per worker process (called by `Response::initialize()` so `Request` never
    * depends forward on `Response`).
    *
    * @internal
    * @param Closure(Delay): bool $Pause
    * @param null|Closure(null|Fiber<mixed,mixed,mixed,mixed>): bool $Check
    */
   public static function bind (Closure $Pause, null|Closure $Check = null): void
   {
      self::$Pause = $Pause;
      self::$Check = $Check;
   }


   /**
    * @param int $maxBytes Maximum total decoded body bytes allowed for this stream (`0` = unlimited).
    * @param null|Closure(int): void $Replenish
    * @param null|Closure(int, int): void $Release
    * @param null|Closure(Delay): bool $Park
    * @param null|Closure(null|int, null|int, null|int): void $Tune
    */
   public function __construct (
      int $maxBytes,
      null|Closure $Replenish = null,
      null|Closure $Release = null,
      null|Closure $Park = null,
      bool $ended = false,
      null|Closure $Tune = null,
   )
   {
      // * Config
      $this->maxBytes = max(0, $maxBytes);

      // * Metadata
      $this->Replenish = $Replenish;
      $this->Release = $Release;
      $this->Park = $Park;
      $this->ended = $ended;
      $this->Tune = $Tune;
   }

   /**
    * Tune per-stream inbound request-body timeouts and idle progress quantum
    * on an opted-in stream (e.g. long-lived gRPC bidi/client streams).
    *
    * Passing `0` for `$wallTimeout` or `$idleTimeout` disables that timeout on
    * this stream only (leaving ordinary HTTP defaults untouched everywhere else).
    * Passing `$idleQuantum = 1` refreshes the idle deadline on every non-empty
    * DATA chunk instead of the default `IDLE_QUANTUM` (16 KiB).
    *
    * @throws InvalidArgumentException When any timeout is negative or `$idleQuantum < 1`.
    */
   public function tune (
      null|int $wallTimeout = null,
      null|int $idleTimeout = null,
      null|int $idleQuantum = null
   ): void
   {
      if ($wallTimeout !== null && $wallTimeout < 0) {
         throw new InvalidArgumentException(
            'Reader::tune() requires a non-negative wallTimeout in seconds.'
         );
      }
      if ($idleTimeout !== null && $idleTimeout < 0) {
         throw new InvalidArgumentException(
            'Reader::tune() requires a non-negative idleTimeout in seconds.'
         );
      }
      if ($idleQuantum !== null && $idleQuantum < 1) {
         throw new InvalidArgumentException(
            'Reader::tune() requires a positive idleQuantum in bytes.'
         );
      }

      if ($wallTimeout !== null) {
         $this->wallTimeout = $wallTimeout;
      }
      if ($idleTimeout !== null) {
         $this->idleTimeout = $idleTimeout;
      }
      if ($idleQuantum !== null) {
         $this->idleQuantum = $idleQuantum;
      }

      if (
         $this->Tune !== null
         && $this->closed === false
         && $this->ended === false
         && $this->Failure === null
      ) {
         ($this->Tune)($wallTimeout, $idleTimeout, $idleQuantum);
      }
   }

   /**
    * Tighten the total decoded-body byte cap (e.g. from `BodyParser`).
    * Never raises an already lower non-zero server cap; a positive cap
    * still caps an unlimited (`0`) server ceiling.
    */
   public function limit (int $bytes): void
   {
      $cap = max(0, $bytes);
      if ($cap > 0 && ($this->maxBytes === 0 || $cap < $this->maxBytes)) {
         $this->maxBytes = $cap;
      }

      if ($this->maxBytes > 0 && $this->received > $this->maxBytes && $this->Failure === null) {
         $this->fail(
            Causes::TooLarge,
            "Streamed request body exceeded limit of {$this->maxBytes} bytes."
         );
      }
   }

   /**
    * Enqueue one inbound HTTP/2 DATA payload decoded by `Decoder_HTTP2`.
    *
    * Coalesces small consecutive frames up to `COALESCE_LIMIT` (16 KiB) in
    * place so 1-byte DATA floods cannot amplify per-entry PHP array overhead
    * beyond the `Decoder_HTTP2\Bodies` allocator footprint.
    *
    * @internal
    * @return bool Whether real DATA progress crossed `IDLE_QUANTUM` (16 KiB).
    */
   public function push (string $data, int $wireBytes): bool
   {
      if ($this->closed || $this->ended || $this->Failure !== null) {
         return false;
      }

      $bytes = strlen($data);
      $wire = max(0, $wireBytes);
      $this->received += $bytes;
      $this->buffered += $bytes;

      if ($bytes > 0 || $wire > 0) {
         $last = $this->tail - 1;
         if (
            $this->tail > $this->head
            && isSet($this->chunks[$last])
            && strlen($this->chunks[$last][0]) + $bytes <= self::COALESCE_LIMIT
         ) {
            $this->chunks[$last][1] += $wire;
            $this->chunks[$last][0] .= $data;
         }
         else {
            $this->chunks[$this->tail++] = [$data, $wire];
         }
      }

      $quantumHit = false;
      if ($bytes > 0) {
         $this->idleProgress += $bytes;
         if ($this->idleProgress >= $this->idleQuantum) {
            $this->idleProgress = 0;
            $quantumHit = true;
         }
      }

      $this->wake();

      // :
      return $quantumHit;
   }

   /**
    * Mark the request body cleanly complete after `END_STREAM` with matching
    * `Content-Length`, attaching validated trailers.
    *
    * @internal
    * @param array<string, string|array<int, string>> $trailers
    */
   public function finish (array $trailers = []): void
   {
      if ($this->closed || $this->ended || $this->Failure !== null) {
         return;
      }

      $this->trailers = $trailers;
      $this->ended = true;
      $this->Replenish = null;
      $this->Tune = null;

      $this->wake();
   }

   /**
    * Record a terminal failure, release all undelivered queued body bytes,
    * and wake any parked reader Fiber.
    *
    * @internal
    */
   public function fail (Causes $Cause, string $message = ''): Failure
   {
      $Failure = $this->Failure ??= new Failure($Cause, $message);

      $this->closed = true;
      $this->drain();
      $this->Replenish = null;
      $this->Tune = null;
      $this->wake();

      // :
      return $Failure;
   }

   /**
    * Pull the next decoded chunk of the streamed request body, parking the
    * deferred Fiber while waiting for peer `DATA` frames.
    *
    * @return null|string Next non-empty chunk, or `null` at verified EOF.
    *
    * @throws LogicException When called outside a live `Response::defer()` context.
    * @throws Failure On short body, length mismatch, size cap breach, timeout, reset, or disconnect.
    */
   public function read (): null|string
   {
      // ? Must execute inside a live deferred Fiber
      $Fiber = Fiber::getCurrent();
      if ($Fiber === null) {
         throw new LogicException(
            'Request\Raw\Body::read() must be called inside a live Response::defer() context.'
         );
      }

      if (self::$Check !== null) {
         (self::$Check)($Fiber);
      }

      $Token = Cancellation::fetch($Fiber);
      if ($Token === null || $Token->check()) {
         if ($this->Failure !== null) {
            throw $this->Failure;
         }
         throw new LogicException(
            'Request\Raw\Body::read() must be called inside a live Response::defer() context.'
         );
      }

      // @@
      while (true) {
         // 1. Deliver queued chunks first (even if END_STREAM already arrived)
         while ($this->head < $this->tail) {
            [$data, $wireBytes] = $this->chunks[$this->head];
            unset($this->chunks[$this->head]);
            $this->head++;
            if ($this->head === $this->tail) {
               $this->chunks = [];
               $this->head = 0;
               $this->tail = 0;
            }

            $bytes = strlen($data);
            $heldBefore = $this->buffered;
            $this->buffered = max(0, $heldBefore - $bytes);

            if ($bytes > 0 && $this->Release !== null) {
               ($this->Release)($bytes, $heldBefore);
            }
            if ($wireBytes > 0 && $this->ended === false && $this->closed === false && $this->Replenish !== null) {
               ($this->Replenish)($wireBytes);
            }

            if ($bytes > 0) {
               return $data;
            }
         }

         // 2. Terminal error (never silently report EOF)
         if ($this->Failure !== null) {
            throw $this->Failure;
         }

         // 3. Closed before observing verified EOF
         if ($this->closed && $this->eof === false) {
            throw new Failure(Causes::Closed, 'Streamed request body reader is closed.');
         }

         // 4. Verified EOF
         if ($this->ended) {
            $this->eof = true;
            return null;
         }

         $Park = $this->Park ?? self::$Pause;
         if ($Park === null) {
            throw new LogicException(
               'Request\Raw\Body::read() requires an active deferred Response transport.'
            );
         }

         // 4. Park until `push()`, `finish()`, `fail()`, or stream cancellation wakes us
         /** @var Fiber<mixed,mixed,mixed,mixed> $Fiber */
         $this->Fiber = WeakReference::create($Fiber);
         $this->Lease = $Token;
         $this->awaiting = true;
         $this->woken = false;
         // ! Release local Fiber handle before suspension to avoid a self-cycle
         //   that would delay Fiber destruction on cancellation.
         unset($Fiber);

         try {
            $parked = $Park(new Delay(60));
         }
         finally {
            $this->awaiting = false;
            $this->woken = false;
            $this->Fiber = null;
            $this->Lease = null;
         }

         if ($parked === false) {
            if ($this->Failure !== null) {
               throw $this->Failure;
            }
            if ($this->closed) {
               throw new Failure(Causes::Closed, 'Streamed request body reader is closed.');
            }
            throw new Failure(Causes::Disconnected, 'Streamed request body transport ended while awaiting data.');
         }

         $Fiber = Fiber::getCurrent();
         $Token = $Fiber === null ? null : Cancellation::fetch($Fiber);
         if ($Fiber === null || $Token === null || $Token->check()) {
            if ($this->Failure !== null) {
               throw $this->Failure;
            }
            if ($this->closed) {
               throw new Failure(Causes::Closed, 'Streamed request body reader is closed.');
            }
            throw new Failure(Causes::Reset, 'Streamed request body context cancelled while awaiting data.');
         }
      }
   }

   /**
    * Close this reader, wake any parked reader Fiber, and drop all internal
    * references and queued bytes.
    */
   public function close (): void
   {
      if (
         $this->closed
         && $this->chunks === []
         && $this->Replenish === null
         && $this->Release === null
         && $this->Park === null
         && $this->Tune === null
         && $this->Fiber === null
      ) {
         return;
      }

      $this->closed = true;
      $this->drain();
      $this->wake();
      $this->Replenish = null;
      $this->Release = null;
      $this->Park = null;
      $this->Tune = null;
      $this->Fiber = null;
      $this->Lease = null;
      $this->awaiting = false;
      $this->woken = false;
   }

   /**
    * Release all queued undelivered body bytes back to `Decoder_HTTP2\Bodies`.
    */
   private function drain (): void
   {
      $buffered = $this->buffered;
      $this->buffered = 0;
      $this->chunks = [];
      $this->head = 0;
      $this->tail = 0;

      if ($buffered > 0 && $this->Release !== null) {
         try {
            ($this->Release)($buffered, $buffered);
         }
         catch (Throwable) {
            // Teardown only.
         }
      }
   }

   /**
    * Schedule the parked reader Fiber on the worker reactor, if still active.
    */
   private function wake (): void
   {
      if (
         $this->awaiting === false
         || $this->woken
         || $this->Fiber === null
         || isSet(TCP_Server_CLI::$Event) === false
      ) {
         return;
      }

      $Fiber = $this->Fiber->get();
      if (
         $Fiber === null
         || $Fiber->isSuspended() === false
         || ($this->Lease !== null && Cancellation::fetch($Fiber) !== $this->Lease)
      ) {
         return;
      }

      $this->woken = true;
      TCP_Server_CLI::$Event->schedule($Fiber, null);
   }
}
