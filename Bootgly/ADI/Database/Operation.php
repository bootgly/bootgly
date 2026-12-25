<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use function microtime;
use Closure;

use Bootgly\ACI\Events\Readiness;
use Bootgly\ADI\Database\Announcements;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Driver;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Operation\Result;
use Bootgly\ADI\Database\Pool;


/**
 * Pending database operation.
 *
 * Protocol implementations will advance this object until Result is available
 * or an error is set. Platform code awaits Readiness without ADI knowing about
 * HTTP responses or Fibers.
 */
class Operation
{
   // * Config
   public null|Connection $Connection;
   /** @var array<int|string,mixed> */
   public array $parameters;
   public float $timeout;

   // * Data
   public null|Pool $Pool = null;
   public null|Pool $FallbackPool = null;
   public null|Driver $Protocol = null;
   public OperationStates $state = OperationStates::Pending;
   public private(set) null|Readiness $Readiness = null;
   public protected(set) null|Result $Result = null;
   public private(set) null|string $error = null;
   public private(set) bool $finished = false;
   /** Keep the assigned pool connection reserved after this operation completes. */
   public bool $lock = false;
   /** Release a previously reserved pool connection after this operation completes. */
   public bool $unlock = false;
   /** CancelRequest was sent; the main operation still resolves, fails or expires later. */
   public bool $cancelled = false;
   /** The caller withdrew this work; unlike `cancelled`, a refused cancel sets it too. */
   public bool $revoked = false;
   /** Operation was retried through its fallback pool. */
   public bool $fallback = false;
   /** Failure should count against the owning pool health. */
   public bool $quarantine = false;
   /**
    * Completion hook armed by a parked awaiter, invoked once when this
    * operation finishes — whichever execution context finishes it.
    *
    * An awaiter parked on socket readiness uses "readable" as a proxy for
    * "finished"; a co-located sibling advancing the shared connection can
    * consume that readability and finish this operation, so the completion
    * itself must be able to reschedule the awaiter. When a pool call finishes
    * it, the hook runs as that call returns (see `Announcements`). By then the
    * call may run a failed operation again on its `FallbackPool`: `finished` is
    * `false`, and whoever waits goes on, arming the hook again.
    */
   public null|Closure $Waker = null;

   // * Metadata
   public private(set) float $deadline;
   /** Monotonic retry counter incremented by `retry()`. */
   public private(set) int $attempts = 0;
   /** Another pool may still run it, should it fail. */
   public bool $retriable {
      get => $this->FallbackPool !== null
         && $this->FallbackPool !== $this->Pool
         && $this->fallback === false
         && $this->cancelled === false
         && $this->revoked === false;
   }


   /**
    * Create a pending operation.
    *
    * @param array<int|string,mixed> $parameters
    */
   public function __construct (null|Connection $Connection, array $parameters = [], float $timeout = 0.0)
   {
      // * Config
      $this->Connection = $Connection;
      $this->parameters = $parameters;
      $this->timeout = $timeout;

      // * Metadata
      // @ Skip microtime() syscall when no timeout is configured.
      $this->deadline = $timeout > 0.0 ? microtime(true) + $timeout : 0.0;
   }

   /**
    * Attach event-loop readiness to this operation.
    */
   public function await (Readiness $Readiness): self
   {
      $this->Readiness = $Readiness;

      return $this;
   }

   /**
    * Resolve this operation with a result.
    */
   public function resolve (Result $Result): self
   {
      $this->Result = $Result;
      $this->Readiness = null;
      $this->finished = true;
      $this->state = OperationStates::Finished;

      // @ Completion edge: wake a parked awaiter whose readiness proxy this
      //   completion may have consumed (see $Waker).
      $Waker = $this->Waker;

      if ($Waker !== null) {
         $this->Waker = null;
         Announcements::wake($Waker, $this);
      }

      return $this;
   }

   /**
    * Fail this operation with an error message.
    */
   public function fail (string $error): self
   {
      $this->error = $error;
      $this->Readiness = null;
      $this->finished = true;
      $this->state = OperationStates::Failed;

      // @ Completion edge: failure finishes the operation too (see $Waker).
      $Waker = $this->Waker;

      if ($Waker !== null) {
         $this->Waker = null;
         Announcements::wake($Waker, $this);
      }

      return $this;
   }

   /**
    * Retry this operation from a clean pending state.
    */
   public function retry (null|Connection $Connection = null): self
   {
      $this->Connection = $Connection;
      $this->Pool = null;
      $this->Protocol = null;
      $this->Readiness = null;
      $this->Result = null;
      $this->error = null;
      $this->finished = false;
      $this->cancelled = false;
      // ! `revoked` is deliberately not reset: it records the caller's
      //   withdrawal, and another attempt does not undo that. What it gates is
      //   failover in fallback(), not dispatch — an operation re-armed by hand
      //   after a withdrawal still runs.
      $this->quarantine = false;
      $this->state = OperationStates::Pending;
      $this->deadline = $this->timeout > 0.0 ? microtime(true) + $this->timeout : 0.0;
      $this->attempts++;

      return $this;
   }

   /**
    * Expire this operation when its deadline is reached.
    */
   public function expire (): bool
   {
      if ($this->finished || $this->deadline <= 0.0 || microtime(true) < $this->deadline) {
         return false;
      }

      $this->fail("Database operation timed out after {$this->timeout} seconds.");

      return true;
   }
}
