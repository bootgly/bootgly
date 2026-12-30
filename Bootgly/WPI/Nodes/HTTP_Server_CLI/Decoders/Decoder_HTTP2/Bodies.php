<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;


use function array_key_first;
use function count;
use function max;
use function min;

use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies as WorkerBodies;


/**
 * Inbound HTTP/2 request-body accountant.
 *
 * One instance belongs to one Decoder_HTTP2 connection. `$retained` bounds
 * the sum of that connection's unfinished stream bodies; `$Worker` owns
 * the connection's absolute token in the shared HTTP/1 + HTTP/2 worker ledger,
 * which also charges the bodies' allocator footprint — each stream body is
 * its own string, so the footprint is `Buffers::weigh()` of each, summed.
 * What the form parsers of the connection hold is charged there by each of them
 * and counted here too: with it, the whole footprint stays within
 * `FOOTPRINT` times the ceiling, so one connection never takes the share of
 * every other body.
 * Workers are single-process event loops, so both checks and increments are
 * one synchronous operation with no cross-thread race.
 */
final class Bodies
{
   // ! About what the allocator spends on strings of the worst size: one of some
   //   700 kB takes a whole chunk of 2 MiB (`Buffers::weigh()`). A lower
   //   factor would refuse bodies whose octets fit the ceiling.
   private const int FOOTPRINT = 3;
   // ! Bounded ring of recently early-answered stream IDs (RFC 9113 §8.1).
   //   Caps per-connection memory while letting in-flight DATA/RST/trailers
   //   after an early answer (e.g. middleware 401) drain with zero churn.
   private const int EARLY_CAP = 256;
   // ! Bounded FIFO set of stream IDs the server ended early via refusal,
   //   reset, or expiry while a request body was still in flight (DEC-18).
   private const int ENDED_TRAILERS_CAP = 64;

   // * Config
   /** Per-connection ceiling. */
   public readonly int $limit;
   /** HTTP/2-only per-worker ceiling, subordinate to the shared aggregate. */
   public readonly int $worker;
   // * Data
   /** This connection's token in the cross-protocol worker ledger. */
   private WorkerBodies $Worker;
   /** Bytes retained by every HTTP/2 connection in this worker. */
   private static int $total = 0;
   /** Bytes retained by this connection. */
   public protected(set) int $retained;
   // * Metadata
   /** Footprint of what the form parsers of this connection hold in memory. */
   public private(set) int $parsed = 0;
   /**
    * Octets of bodies the server itself ended that may still arrive: the peer
    * had the credit to send them before it could know.
    */
   public private(set) int $late = 0;
   /** Allocator footprint of this connection's stream bodies. */
   private int $footprint = 0;
   /**
    * Recently early-answered stream IDs mapped to remaining granted receive credit.
    *
    * @var array<int, int>
    */
   private array $early = [];
   /**
    * Stream IDs the server refused, reset, or expired while a request body was
    * still in flight (DEC-18). A late trailing `HEADERS(END_STREAM)` on one of
    * these decodes HPACK, charges churn, and drops cleanly without GOAWAY.
    *
    * @var array<int, true>
    */
   private array $endedTrailers = [];
   /**
    * Highest client stream ID opened when `$incompleteAborts` first latched on
    * a dispatched connection (DEC-16; `0` when unlatched). Only pre-latch
    * active uploads (`$id <= $latchedPeak` with >= 4 KiB prior progress) may
    * renew the connection idle lease; new rotating uploads (`> $latchedPeak`)
    * stay blocked (H-HSC-20 / R13-H1).
    */
   public private(set) int $latchedPeak = 0;
   /**
    * Per-stream real DATA byte accumulators toward the 4 KiB renewal quantum
    * (populated ONLY after the connection latches, for eligible pre-latch
    * streams — zero overhead on healthy unlatched connections, R2-01/R2-03b).
    *
    * @var array<int, int>
    */
   private array $progress = [];
   /**
    * Frozen set of pre-latch streams that had already received >= 4 KiB of
    * real DATA when `$latchedPeak` first latched (DEC-16, R1-05, R2-01).
    *
    * @var array<int, true>
    */
   private array $latchedProgressed = [];


   public function __construct (int $limit, int $worker)
   {
      $this->Worker = new WorkerBodies;
      $this->retained = 0;
      $this->limit = max(0, $limit);
      $this->worker = max(0, $worker);
   }

   /**
    * Atomically reserve `$bytes` more decoded body bytes for a stream whose
    * body already holds `$held` bytes, against every ceiling. The footprint
    * grows by what that one body string grows by.
    * The caller must release every successful reservation.
    */
   public function reserve (int $bytes, int $held): bool
   {
      if ($bytes <= 0) {
         return true;
      }

      $held = max(0, $held);
      $growth = Buffers::weigh($held + $bytes) - Buffers::weigh($held);
      if (
         $bytes > $this->limit - $this->retained
         || ($this->parsed > 0 && $this->parsed + $this->footprint + $growth > $this->limit * self::FOOTPRINT)
         || $bytes > $this->worker - self::$total
         || $this->Worker->reserve(
            $this->retained + $bytes,
            $this->footprint + $growth
         ) === false
      ) {
         return false;
      }

      $this->retained += $bytes;
      $this->footprint += $growth;
      self::$total += $bytes;

      return true;
   }

   /**
    * Count `$bytes` more of footprint held by a form parser (fewer when
    * negative). The parser has charged them to the worker ledger already.
    *
    * @return bool Whether the connection is still within `FOOTPRINT` times its ceiling.
    */
   public function count (int $bytes): bool
   {
      $this->parsed = max(0, $this->parsed + $bytes);

      // :
      return $this->parsed + $this->footprint <= $this->limit * self::FOOTPRINT;
   }

   /**
    * Expect up to `$bytes` more octets of a body the server has just ended:
    * the credit left to its stream. `$most` is the credit left to the whole
    * connection, which bounds all that can still be on its way.
    */
   public function expect (int $bytes, int $most): void
   {
      $this->late = max(0, min($this->late + max(0, $bytes), $most));
   }

   /**
    * Discard a DATA payload of a stream that is gone.
    *
    * @return bool Whether it was expected. An empty one never is.
    */
   public function discard (int $bytes): bool
   {
      // ?
      if ($bytes <= 0 || $bytes > $this->late) {
         return false;
      }

      $this->late -= $bytes;

      // :
      return true;
   }

   /**
    * Record an early-answered stream ID and its remaining granted receive
    * credit so in-flight DATA (including empty END_STREAM frames), a single
    * in-flight RST_STREAM, or trailing HEADERS from the peer can be discarded
    * without charging rapid-reset churn (RFC 9113 §5.1 / §8.1).
    */
   public function remember (int $stream, int $credit, int $most): void
   {
      if ($stream <= 0) {
         return;
      }

      if (isSet($this->early[$stream]) === false && count($this->early) >= self::EARLY_CAP) {
         unset($this->early[array_key_first($this->early)]);
      }

      $this->early[$stream] = max(0, min($credit, $most));
   }

   /**
    * Admit and discard one in-flight DATA frame for a recently early-answered
    * stream within the receive window credit we granted it. Empty DATA frames
    * without END_STREAM are never admitted for free (preserves rapid-reset
    * flood bounds).
    *
    * @return bool Whether the frame was expected and discarded cleanly.
    */
   public function admit (int $stream, int $bytes, bool $end): bool
   {
      $credit = $this->early[$stream] ?? null;
      if ($credit === null) {
         return false;
      }

      if ($bytes < 0 || $bytes > $credit) {
         unset($this->early[$stream]);

         return false;
      }

      if ($bytes === 0 && $end === false) {
         return false;
      }

      if ($end) {
         unset($this->early[$stream], $this->endedTrailers[$stream]);
      }
      else {
         $this->early[$stream] = $credit - $bytes;
      }

      if ($bytes > 0 && $this->late > 0) {
         $this->late = max(0, $this->late - $bytes);
      }

      // :
      return true;
   }

   /**
    * Consume a recently early-answered stream ID once (e.g. an in-flight
    * peer RST_STREAM or trailing HEADERS arriving after our NO_ERROR reset).
    */
   public function forget (int $stream): bool
   {
      if (isSet($this->early[$stream]) === false) {
         return false;
      }

      unset($this->early[$stream]);

      // :
      return true;
   }

   /**
    * Record a stream ID ended early by server refusal, reset, or expiry while
    * a request body was still coming (DEC-18), bounded to `ENDED_TRAILERS_CAP`.
    */
   public function track (int $stream): void
   {
      if ($stream <= 0) {
         return;
      }

      if (
         isSet($this->endedTrailers[$stream]) === false
         && count($this->endedTrailers) >= self::ENDED_TRAILERS_CAP
      ) {
         unset($this->endedTrailers[array_key_first($this->endedTrailers)]);
      }

      $this->endedTrailers[$stream] = true;
   }

   /**
    * Consume a server-ended-early stream ID once for a late trailing HEADERS
    * frame (DEC-18).
    */
   public function consume (int $stream): bool
   {
      if (isSet($this->endedTrailers[$stream]) === false) {
         return false;
      }

      unset($this->endedTrailers[$stream]);

      // :
      return true;
   }

   /**
    * Read-only budget check for a single-packet inline buffered body that
    * completes before allocating a `Stream` (D6 fast lane).
    */
   public function fit (int $bytes): bool
   {
      if ($bytes <= 0) {
         return true;
      }

      $growth = Buffers::weigh($bytes);

      return $bytes <= $this->limit - $this->retained
         && ($this->parsed === 0 || $this->parsed + $this->footprint + $growth <= $this->limit * self::FOOTPRINT)
         && $bytes <= $this->worker - self::$total
         && WorkerBodies::fit($bytes);
   }

   /**
    * Charge `$bytes` of real inbound DATA toward an eligible pre-latch stream's
    * 4 KiB renewal quantum (DEC-16). Invoked ONLY when latched and eligible.
    *
    * @return bool `true` when another 4 KiB quantum completed, `false` otherwise.
    */
   public function advance (int $stream, int $bytes): bool
   {
      if ($bytes <= 0 || isSet($this->latchedProgressed[$stream]) === false) {
         return false;
      }

      $next = ($this->progress[$stream] ?? 0) + $bytes;
      if ($next < 4_096) {
         $this->progress[$stream] = $next;

         return false;
      }

      $this->progress[$stream] = 0;

      // :
      return true;
   }

   /**
    * Whether stream `$stream` had already transferred >= 4 KiB of real DATA
    * BEFORE the connection latched (DEC-16).
    */
   public function check (int $stream): bool
   {
      return isSet($this->latchedProgressed[$stream]);
   }

   /**
    * Release per-stream progress tracking when stream `$stream` ends or closes.
    */
   public function drop (int $stream): void
   {
      if ($this->latchedPeak === 0 && $this->progress === [] && $this->latchedProgressed === []) {
         return;
      }

      unset($this->progress[$stream], $this->latchedProgressed[$stream]);
   }

   /**
    * Stamp (once, recording the pre-latch >= 4 KiB eligible streams) or clear
    * the pre-refusal stream-ID high-water mark (DEC-16).
    *
    * @param array<int, true> $eligible
    */
   public function latch (int $peak, array $eligible = []): void
   {
      if ($peak <= 0) {
         $this->latchedPeak = 0;
         $this->latchedProgressed = [];
         $this->progress = [];
         return;
      }

      if ($this->latchedPeak === 0) {
         $this->latchedPeak = $peak;
         $this->latchedProgressed = $eligible;
         $this->progress = [];
      }
   }

   /**
    * Drop all early-answered and per-stream tracking records on connection teardown.
    */
   public function clear (): void
   {
      $this->early = [];
      $this->endedTrailers = [];
      $this->latchedPeak = 0;
      $this->progress = [];
      $this->latchedProgressed = [];
      $this->late = 0;
   }

   /**
    * Release `$bytes` of one stream body (whose held size before this release
    * was `$heldBefore`, or `$bytes` when releasing an entire buffered body),
    * saturating against duplicate cleanup while keeping `$footprint` exact and
    * symmetric with `reserve()`.
    */
   public function release (int $bytes, null|int $heldBefore = null): void
   {
      if ($bytes <= 0 || $this->retained === 0) {
         return;
      }

      $released = min($bytes, $this->retained);
      $wanted = $this->retained - $released;
      if ($wanted === 0) {
         $footprint = 0;
      }
      else {
         $before = max($released, $heldBefore ?? $released);
         $shrink = Buffers::weigh($before) - Buffers::weigh($before - $released);
         $footprint = max(0, $this->footprint - $shrink);
      }
      // Shrinking an absolute token always fits, even if configuration was
      // lowered below the currently live total after this reservation.
      $this->Worker->reserve($wanted, $footprint);
      $this->retained = $wanted;
      $this->footprint = $footprint;
      self::$total = max(0, self::$total - $released);
   }

   public function __destruct ()
   {
      $this->release($this->retained);
   }
}
