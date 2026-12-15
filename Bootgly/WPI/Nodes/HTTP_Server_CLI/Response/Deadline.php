<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use const PHP_INT_MAX;
use function hrtime;
use Closure;
use Fiber;
use Throwable;
use WeakReference;

use Bootgly\ACI\Events\Scheduler;
use Bootgly\WPI\Events\Cancellation;


/**
 * The deadline of one deferred generation (`Response::defer()`): the expiry
 * armed on the scheduler for the work's budget, re-armed on every expiry
 * while the work runs, and stopped for good once the generation settles or
 * a Throwable reaches the boundary walk.
 *
 * The armed expiry is the only holder of this object outside the job, and
 * it captures nothing else: a stopped deadline leaves no cycle behind for
 * the collector, and the work's Fiber is held weakly, so a pooled Fiber is
 * never retained by a stale deadline.
 *
 * @internal
 */
final class Deadline
{
   // * Config
   public private(set) Scheduler $Scheduler;
   /** The seconds each expiry is counted from the previous one (the first from arm()). */
   public private(set) int|float $budget;

   // * Data
   /** The generation's token: a settled generation is never interrupted; `null` when the owner stops it itself. */
   protected null|Cancellation $Cancellation;
   /** @var WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
   protected WeakReference $Reference;
   /** @var Closure(int|float):Throwable Builds the Throwable each expiry delivers. */
   protected Closure $Interruption;

   // * Metadata
   /** The expiry armed on the scheduler; `null` while none is. */
   private null|int $ID = null;
   /** Stopped: no expiry is armed again and none delivers. */
   public private(set) bool $stopped = false;


   /**
    * @param Fiber<mixed,mixed,mixed,mixed>|WeakReference<Fiber<mixed,mixed,mixed,mixed>> $Fiber The work's Fiber (or an existing weak reference to it).
    * @param null|Cancellation $Cancellation The generation's token; `null` when the owner stops the deadline itself.
    * @param Closure(int|float):Throwable $Interruption Builds the Throwable each expiry delivers.
    */
   public function __construct (
      Scheduler $Scheduler,
      Fiber|WeakReference $Fiber,
      null|Cancellation $Cancellation,
      int|float $budget,
      Closure $Interruption
   )
   {
      // * Config
      $this->Scheduler = $Scheduler;
      $this->budget = $budget;

      // * Data
      $this->Cancellation = $Cancellation;
      $this->Reference = $Fiber instanceof WeakReference ? $Fiber : WeakReference::create($Fiber);
      $this->Interruption = $Interruption;
   }

   /**
    * Arm the next expiry, one budget from now. A stopped deadline or a
    * settled generation arms nothing.
    */
   public function arm (): void
   {
      // ?
      if ($this->stopped || $this->Cancellation?->check() === true) {
         return;
      }

      // ! A budget beyond the monotonic clock's remaining nanosecond headroom
      //   would wrap to a deadline in the past. Clamp in the integer domain: a
      //   float round-trip would overflow the sum and demote the deadline to
      //   the wall-clock timer bucket.
      $now = (int) hrtime(true);
      $headroom = PHP_INT_MAX - $now;
      $nanoseconds = $this->budget >= $headroom / 1_000_000_000
         ? $headroom
         : (int) ($this->budget * 1_000_000_000);

      // @
      $this->ID = $this->Scheduler->defer($now + $nanoseconds, $this->expire(...));
   }

   /**
    * Stop the deadline: cancel the armed expiry and never deliver again.
    */
   public function stop (): void
   {
      $this->stopped = true;

      // ?
      if ($this->ID === null) {
         return;
      }

      // @
      $this->Scheduler->cancel($this->ID);
      $this->ID = null;
   }

   /**
    * Deliver one expiry: re-arm the same budget, then interrupt the parked
    * work with the Throwable the Interruption builds.
    */
   private function expire (): void
   {
      // ! The scheduler dropped this expiry before calling it
      $this->ID = null;

      // ? Settled meanwhile — completion, handoff or teardown — or the
      //   boundary walk owns the budget now
      if ($this->stopped || $this->Cancellation?->check() === true) {
         return;
      }
      $Fiber = $this->Reference->get();
      if ($Fiber === null) {
         return;
      }

      // ! Re-arm BEFORE delivering: interrupt() resumes the Fiber
      //   synchronously, and the work may park again
      $this->arm();

      // @
      $this->Scheduler->interrupt($Fiber, ($this->Interruption)($this->budget));
   }
}
