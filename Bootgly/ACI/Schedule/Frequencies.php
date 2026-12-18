<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule;


use function count;
use function explode;
use function preg_match;
use InvalidArgumentException;


/**
 * Named cadences that resolve to a 5-field (or 6-field sub-minute) cron expression.
 *
 * The optional `$at` ("HH:MM" or "HH:MM:SS") sets the time-of-day for cadences
 * coarser than one minute (`Hourly` uses only its minute and optional second).
 * Supplying `:SS` produces a 6-field cron expression; omitting it preserves the
 * standard 5-field output.
 */
enum Frequencies
{
   case Secondly;
   case Minutely;
   case Hourly;
   case Daily;
   case Weekly;
   case Monthly;


   /**
    * Resolve this cadence to a cron expression.
    */
   public function resolve (null|string $at = null): string
   {
      // ! Time-of-day ("HH:MM" or "HH:MM:SS"), defaulting to midnight
      [$hour, $minute, $second] = $this->parse($at);

      if ($second !== null) {
         // :
         return match ($this) {
            self::Secondly => '* * * * * *',
            self::Minutely => "$second * * * * *",
            self::Hourly   => "$second $minute * * * *",
            self::Daily    => "$second $minute $hour * * *",
            self::Weekly   => "$second $minute $hour * * 0",
            self::Monthly  => "$second $minute $hour 1 * *",
         };
      }

      // :
      return match ($this) {
         self::Secondly => '* * * * * *',
         self::Minutely => '* * * * *',
         self::Hourly   => "$minute * * * *",
         self::Daily    => "$minute $hour * * *",
         self::Weekly   => "$minute $hour * * 0",
         self::Monthly  => "$minute $hour 1 * *",
      };
   }

   /**
    * Parse an "HH:MM" or "HH:MM:SS" string into [hour, minute, second|null].
    *
    * @return array{0: int, 1: int, 2: null|int}
    *
    * @throws InvalidArgumentException When `$at` has more than three parts or non-digit seconds.
    */
   private function parse (null|string $at): array
   {
      $hour = 0;
      $minute = 0;
      $second = null;

      // ?
      if ($at !== null && $at !== '') {
         $parts = explode(':', $at);
         if (count($parts) > 3) {
            throw new InvalidArgumentException("Invalid schedule time: {$at}");
         }

         $hour = (int) $parts[0];
         $minute = (int) ($parts[1] ?? 0);
         if (isSet($parts[2]) && $parts[2] !== '') {
            if (preg_match('/^\d+$/D', $parts[2]) !== 1) {
               throw new InvalidArgumentException("Invalid schedule time: {$at}");
            }

            $second = (int) $parts[2];
         }
      }

      // :
      return [$hour, $minute, $second];
   }
}
