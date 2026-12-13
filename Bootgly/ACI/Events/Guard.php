<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Events;


use function array_key_last;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function pcntl_async_signals;
use function pcntl_signal_dispatch;
use Closure;
use Throwable;


/**
 * Single-level asynchronous-signal critical section and iterative destructor
 * containment primitive for event-loop internals.
 *
 * Designed for zero steady-state overhead when `pcntl_async_signals()` is off
 * (the standard Bootgly worker mode under `Signalling`): `mask()` returns
 * immediately without touching signal state, and `sync(false)` skips all signal
 * syscalls. Re-entering or mutating an event loop from an asynchronous signal
 * handler (`pcntl_async_signals(true)`) is outside the `Signalling` contract
 * (see `.docs/PHP/BUGS.md` `PHP-3` and `.docs/PHP/FEATURES.md`).
 */
final class Guard
{
   /**
    * Mask asynchronous signal delivery for a single-level critical section.
    *
    * Records in `$async` whether asynchronous signals were active on entry so
    * `sync()` can restore them. Takes no object/Closure parameter so normal
    * return pops zero GC-collectable values and never triggers cyclic GC while
    * signals are masked. If a pending signal throws on `DO_ICALL` of
    * `pcntl_async_signals(false)` (PHP `PHP-3`), `$async` is recorded as `true`
    * so the caller's `finally` runs `sync($async, ..., $OnGuard)` before
    * re-enabling signals, and the throwable propagates.
    */
   public static function mask (bool &$async): void
   {
      if (pcntl_async_signals() === false) {
         $async = false;

         return;
      }

      try {
         $async = pcntl_async_signals(false);
      }
      catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
         $async = true;
         try {
            pcntl_async_signals(false);
         }
         catch (Throwable $Retry) { // @phpstan-ignore catch.neverThrown
            self::discard($Retry);
         }

         throw $Throwable;
      }
   }

   /**
    * Restore asynchronous signal delivery after a critical section, running
    * `$OnGuard` before re-enabling signals so a child's signal handler cannot
    * act on inherited parent kernel state.
    *
    * @param null|Closure():mixed $OnGuard Optional fork/process guard.
    */
   public static function sync (
      bool $async,
      bool $dispatch = true,
      null|Closure $OnGuard = null,
   ): void
   {
      if ($async === false) {
         if ($OnGuard !== null) {
            $OnGuard();
         }

         return;
      }

      try {
         try {
            if ($OnGuard !== null) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $OnGuard();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               finally {
                  if ($gc) {
                     gc_enable();
                  }
               }
            }
         }
         finally {
            pcntl_async_signals(true);
         }
         if ($dispatch) {
            pcntl_signal_dispatch();
         }
      }
      finally {
         if ($OnGuard !== null) {
            $OnGuard();
         }
      }
   }

   /**
    * Drop a contained `Throwable` iteratively so any exception thrown by its
    * destructor (at any depth) is also contained instead of aborting teardown.
    *
    * @param-out null $Throwable
    * @param null|Closure():mixed $OnGuard Optional fork/process guard between steps.
    */
   public static function discard (
      null|Throwable &$Throwable,
      null|Closure $OnGuard = null,
   ): void
   {
      $Current = $Throwable;
      $Throwable = null;

      try {
         while ($Current !== null) {
            if ($OnGuard !== null) {
               $OnGuard();
            }
            try {
               $Current = null;
            }
            catch (Throwable $Next) { // @phpstan-ignore catch.neverThrown
               $Current = $Next;
               unset($Next);
            }
         }
      }
      finally {
         if ($OnGuard !== null) {
            $OnGuard();
         }
      }
   }

   /**
    * Clear a map entry-by-entry so a throwing destructor cannot abort teardown
    * into bulk unwind, and `$OnGuard` runs between destructors.
    *
    * @template T
    * @param array<int,T> $Items
    * @param null|Closure():mixed $OnGuard Optional fork/process guard between steps.
    */
   public static function drain (
      array &$Items,
      null|Throwable &$First,
      null|Closure $OnGuard = null,
   ): void
   {
      $Snapshot = $Items;
      $Items = [];

      while ($Snapshot !== []) {
         if ($OnGuard !== null) {
            $OnGuard();
         }
         $key = array_key_last($Snapshot);
         try {
            unset($Snapshot[$key]);
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            if ($OnGuard !== null) {
               $OnGuard();
            }
            if ($First === null) {
               $First = $Throwable;
            }
            else {
               self::discard($Throwable, $OnGuard);
            }
         }
         finally {
            if ($OnGuard !== null) {
               $OnGuard();
            }
         }
      }
   }
}
