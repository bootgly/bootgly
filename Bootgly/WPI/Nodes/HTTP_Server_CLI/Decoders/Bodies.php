<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


use function array_pop;
use function count;
use function max;

use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;


/**
 * Worker-wide accountant for unfinished HTTP request bodies held in memory.
 *
 * One instance belongs to one HTTP/1 body decoder (`Decoder_Waiting`,
 * `Decoder_Chunked` or `Decoder_Downloading`) or to the aggregate body token
 * of one HTTP/2 connection or captured Request snapshot. `Request::$maxBodySize`
 * already bounds a SINGLE body; this bounds their cross-protocol SUM, which is
 * what peers opening N connections and finishing none of them actually spend.
 *
 * `reserve()` is absolute, not incremental: the caller states the bytes it is
 * about to hold and the ledger moves by the difference. A decoder therefore
 * cannot double-count a retry or under-release a partial drain — the two bug
 * classes an incremental ledger invites.
 *
 * Every reservation also states its allocator footprint (`Buffers::weigh()` of
 * each held string, summed), which the worker memory budget charges in its
 * Inbound share (`Shares::Inbound`, at most half of
 * `TCP_Server_CLI::$maxWorkerPendingBytes`). `$maxWorkerBodySize` stays a
 * subordinate ceiling on the raw bytes.
 *
 * Workers are single-process event loops, so the check and the increment are
 * one synchronous operation with no cross-thread race.
 */
final class Bodies
{
   /** Why a deferred request snapshot, or what it parses later, is refused. */
   public const string REFUSAL = 'HTTP deferred execution rejected: the worker retained-body budget is exhausted.';

   // * Config
   /**
    * Per-worker ceiling, in bytes, on the sum of every unfinished in-memory
    * HTTP/1 and HTTP/2 request body. HTTP/2's per-connection ceiling remains a
    * subordinate control. Multipart FILE parts are not counted here — they
    * stream to disk under `Decoder_Downloading\Downloads`, which has its own
    * aggregate — but multipart text parts are, because they are held in memory
    * exactly like a Content-Length body.
    */
   public static int $maxWorkerBodySize = 64 * 1024 * 1024; // @ 64 megabytes

   // * Data
   /** Bytes retained by every HTTP body decoder in this worker. */
   private static int $total = 0;
   /** Bytes retained by this decoder. */
   public protected(set) int $retained = 0;
   /**
    * Footprint of the parsed request head this decoder keeps with the body
    * (`Request\Frame::weigh()`), charged with it — see `hold()`.
    */
   public private(set) int $head = 0;

   // * Metadata
   /**
    * This decoder's footprint in the worker memory budget (Inbound share),
    * opened by its first charge: a body that completes in the read that
    * carried its head is never charged, so it never builds one.
    */
   private null|Buffers $Buffers = null;
   /** Footprint of the body bytes this decoder holds, the head excluded. */
   private int $footprint = 0;
   /** Whether `release()` returned everything this token held. */
   private bool $released = false;
   /** Whether `relax()` already credited the fixed deferred-generation overhead. */
   private bool $relaxed = false;
   /**
    * Worker-local pool of released private `Buffers(Shares::Inbound)` instances
    * detached on `Bodies::release()`. Because `Bodies` is `final` and `$Buffers`
    * is `private` and never exposed, pooling `$Buffers` (never `Bodies` itself)
    * avoids per-deferral `Buffers` allocation/destruction while guaranteeing
    * zero aliasing even if user code retains `$Request->Header->Bodies`.
    *
    * @var array<int,Buffers>
    */
   private static array $BuffersPool = [];
   private const int POOL_LIMIT = 1_024;


   /**
    * Read-only worker-wide body budget check for a single-packet inline body
    * that completes before opening a `Stream` or `Buffers` token (D6 fast lane).
    */
   public static function fit (int $bytes): bool
   {
      return $bytes <= 0 || $bytes <= self::$maxWorkerBodySize - self::$total;
   }

   /**
    * Hold exactly `$bytes` for this decoder, spending `$footprint` bytes of
    * the worker memory budget, and move both ledgers by the difference.
    * Returns false when growth does not fit either one, leaving the previous
    * reservation untouched — the caller must reject and then `release()`.
    *
    * @param int $bytes The raw bytes held once this reservation succeeds.
    * @param int $footprint Their allocator footprint: `Buffers::weigh()` of
    *                       each held string, summed.
    */
   public function reserve (int $bytes, int $footprint): bool
   {
      // !
      $wanted = max(0, $bytes);
      $growth = $wanted - $this->retained;

      // ? Shrinking always fits
      if ($growth > 0 && $growth > self::$maxWorkerBodySize - self::$total) {
         return false;
      }
      // ? The footprint — with the kept head — must fit the Inbound share
      //   of the worker budget
      $footprint = max(0, $footprint);
      $this->Buffers ??= array_pop(self::$BuffersPool) ?? new Buffers(Shares::Inbound);
      if ($this->Buffers->reserve($footprint + $this->head) === false) {
         return false;
      }

      // @
      $this->retained = $wanted;
      $this->footprint = $footprint;
      self::$total = max(0, self::$total + $growth);

      // :
      return true;
   }

   /**
    * Charge, with the body, the `$head` bytes of parsed request head the
    * decoder keeps until the body completes. Returns false when they do not
    * fit, leaving the previous reservation untouched — the caller must
    * reject the request.
    */
   public function hold (int $head): bool
   {
      // !
      $head = max(0, $head);

      // ?
      $this->Buffers ??= array_pop(self::$BuffersPool) ?? new Buffers(Shares::Inbound);
      if ($this->Buffers->reserve($this->footprint + $head) === false) {
         return false;
      }

      // @
      $this->head = $head;

      // :
      return true;
   }

   /**
    * Charge `$bytes` more of parsed request alongside the held head — what a
    * deferred snapshot parses after it was taken (its body fields, cookies,
    * query vars, refused languages, credentials). Returns false when they do
    * not fit, leaving the previous reservation untouched.
    */
   public function grow (int $bytes): bool
   {
      // ? Released: the request it charged for has ended — a parse made
      //   while it unwinds lives no longer than that and is not charged
      if ($this->released) {
         return true;
      }

      // :
      return $this->hold($this->head + max(0, $bytes));
   }

   /**
    * Credit up to `$credit` bytes of held head/generation overhead once (e.g.
    * when a deferred streaming response commits its head and transitions from
    * the Inbound bodies share to the dedicated active-stream cap, H-HSC-8).
    *
    * Keeps any remaining request-head bytes and every buffered body byte
    * (`$footprint`/`$retained`) charged in `Shares::Inbound`. Idempotent.
    *
    * @return int Bytes released from `Shares::Inbound`.
    */
   public function relax (int $credit): int
   {
      if ($this->released || $this->relaxed || $credit <= 0) {
         return 0;
      }

      $this->relaxed = true;
      $current = $this->head;
      if ($current === 0) {
         return 0;
      }

      $target = $current > $credit ? $current - $credit : 0;
      $released = $current - $target;

      if ($released > 0) {
         $this->hold($target);
      }

      // :
      return $released;
   }

   /**
    * Return everything this decoder holds. Idempotent: a decoder released on
    * completion and again on disconnect must not credit the ledger twice.
    */
   public function release (): void
   {
      if ($this->released && $this->head === 0 && $this->footprint === 0 && $this->retained === 0) {
         return;
      }

      // ! A token never charged has no footprint to return; detach and pool the
      //   private `Buffers` handle so a retained `Bodies` cannot alias it later.
      $Buffers = $this->Buffers;
      if ($Buffers !== null) {
         $this->Buffers = null;
         $Buffers->release();
         if (count(self::$BuffersPool) < self::POOL_LIMIT) {
            self::$BuffersPool[] = $Buffers;
         }
      }
      $this->footprint = 0;
      $this->head = 0;
      $this->released = true;

      // ?
      if ($this->retained === 0) {
         return;
      }

      // @
      self::$total = max(0, self::$total - $this->retained);
      $this->retained = 0;
   }

   public function __clone ()
   {
      // ! Never alias the private pooled `$Buffers` handle across a cloned
      //   `Bodies` token: releasing the original detaches `$Buffers` back to
      //   `$BuffersPool`, so an aliased clone could mutate another request's
      //   budget (`H-HSC-5`).
      $this->Buffers = null;
      $this->retained = 0;
      $this->head = 0;
      $this->footprint = 0;
      $this->released = false;
      $this->relaxed = false;
   }

   public function __destruct ()
   {
      if ($this->released === false || $this->head !== 0 || $this->footprint !== 0 || $this->retained !== 0) {
         $this->release();
      }
   }
}
