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


use const PHP_INT_MAX;
use function is_finite;
use function var_export;
use InvalidArgumentException;


/**
 * Event-loop timer wait for a suspended Fiber.
 *
 * Deferred work suspends with this object to park for a duration without
 * blocking the worker: the scheduler that admits it arms one monotonic
 * one-shot timer, counted on its own clock from the admission, and resumes
 * the Fiber when that timer fires. Nothing else wakes a sleeping Fiber
 * early except an interruption (`Scheduler::interrupt()`) or the eviction
 * of its generation (cancellation, loop teardown).
 */
final class Delay
{
   // * Config
   /** Seconds the wait lasts. */
   public private(set) int|float $seconds;

   // * Data
   // ...

   // * Metadata
   /** The wait in whole nanoseconds, saturated at `PHP_INT_MAX`. */
   public private(set) int $nanoseconds;


   /**
    * Create a timer wait of `$seconds`.
    *
    * @throws InvalidArgumentException When `$seconds` is negative, `NAN` or infinite.
    */
   public function __construct (int|float $seconds)
   {
      // ? `is_finite()` refuses NAN and both infinities
      if ($seconds < 0 || is_finite($seconds) === false) {
         // ! `var_export()`: PHP 8.5 warns when NAN is coerced to a string
         $given = var_export($seconds, true);

         throw new InvalidArgumentException(
            "A delay must be a finite number of seconds, zero or more: {$given} given."
         );
      }

      // * Config
      $this->seconds = $seconds;

      // * Metadata
      // ! Saturate in the float domain before the cast: a cast of a float
      //   beyond the integer range is undefined
      $this->nanoseconds = $seconds >= PHP_INT_MAX / 1_000_000_000
         ? PHP_INT_MAX
         : (int) ($seconds * 1_000_000_000);
   }

   /**
    * The instant this wait ends at, counted from `$now` on a nanosecond
    * clock, saturated at `PHP_INT_MAX` instead of wrapping into the past.
    */
   public function offset (int $now): int
   {
      // :
      return $this->nanoseconds >= PHP_INT_MAX - $now
         ? PHP_INT_MAX
         : $now + $this->nanoseconds;
   }
}
