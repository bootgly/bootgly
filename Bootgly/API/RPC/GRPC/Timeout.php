<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


use const PHP_INT_MAX;
use function intdiv;
use function strlen;
use function strspn;
use function substr;


/**
 * Pure-integer codec for the gRPC over HTTP/2 `grpc-timeout` header.
 *
 * Parses `1..8` ASCII digits followed by one unit (`H`, `M`, `S`, `m`, `u`,
 * `n`) into nanoseconds with overflow saturation at `PHP_INT_MAX`, and formats
 * non-negative nanoseconds into the finest valid `<= 8`-digit wire string
 * without rounding deadlines down.
 */
final class Timeout
{
   /** Largest 8-digit integer permitted by the `grpc-timeout` wire grammar. */
   public const int MAX_VALUE = 99_999_999;

   /** Nanoseconds per microsecond (`u`). */
   private const int NS_PER_US = 1_000;
   /** Nanoseconds per millisecond (`m`). */
   private const int NS_PER_MS = 1_000_000;
   /** Nanoseconds per second (`S`). */
   private const int NS_PER_S = 1_000_000_000;
   /** Nanoseconds per minute (`M`). */
   private const int NS_PER_M = 60_000_000_000;
   /** Nanoseconds per hour (`H`). */
   private const int NS_PER_H = 3_600_000_000_000;
   /** Largest whole hour count that fits in signed 64-bit nanoseconds (`intdiv(PHP_INT_MAX, NS_PER_H)`). */
   private const int MAX_HOURS = 2_562_047;


   /**
    * Parse a `grpc-timeout` header value into nanoseconds.
    *
    * Saturates at `PHP_INT_MAX` on overflow without floating-point drift and
    * returns `null` on any grammar violation (empty, `> 8` digits, signs,
    * whitespace or unknown unit).
    *
    * @param string $header Raw `grpc-timeout` wire value.
    *
    * @return null|int Non-negative timeout duration in nanoseconds, or `null` when invalid.
    */
   public static function parse (string $header): null|int
   {
      $length = strlen($header);
      // ? 1..8 ASCII digits + 1 unit byte => length 2..9
      if ($length < 2 || $length > 9) {
         return null;
      }

      $digitLength = $length - 1;
      $digits = substr($header, 0, $digitLength);
      if (strspn($digits, '0123456789') !== $digitLength) {
         return null;
      }

      $value = (int) $digits;
      $unit = $header[$digitLength];

      // :
      return match ($unit) {
         'n' => $value,
         'u' => $value * self::NS_PER_US,
         'm' => $value * self::NS_PER_MS,
         'S' => $value * self::NS_PER_S,
         'M' => $value * self::NS_PER_M,
         'H' => $value > self::MAX_HOURS ? PHP_INT_MAX : $value * self::NS_PER_H,
         default => null,
      };
   }

   /**
    * Format a duration in nanoseconds into the shortest valid `<= 8`-digit
    * `grpc-timeout` wire value (`n` -> `u` -> `m` -> `S` -> `M` -> `H`).
    *
    * Non-positive values clamp to `'0n'`. Unit coarsening rounds up (ceiling
    * division) so a caller's deadline is never truncated down toward zero.
    *
    * @param int $nanoseconds Remaining duration in nanoseconds.
    *
    * @return string Wire-formatted `grpc-timeout` value.
    */
   public static function format (int $nanoseconds): string
   {
      // ? Clamp expired / negative budgets to immediate expiry
      if ($nanoseconds <= 0) {
         return '0n';
      }

      if ($nanoseconds <= self::MAX_VALUE) {
         return "{$nanoseconds}n";
      }

      $micros = intdiv($nanoseconds - 1, self::NS_PER_US) + 1;
      if ($micros <= self::MAX_VALUE) {
         return "{$micros}u";
      }

      $millis = intdiv($nanoseconds - 1, self::NS_PER_MS) + 1;
      if ($millis <= self::MAX_VALUE) {
         return "{$millis}m";
      }

      $seconds = intdiv($nanoseconds - 1, self::NS_PER_S) + 1;
      if ($seconds <= self::MAX_VALUE) {
         return "{$seconds}S";
      }

      $minutes = intdiv($nanoseconds - 1, self::NS_PER_M) + 1;
      if ($minutes <= self::MAX_VALUE) {
         return "{$minutes}M";
      }

      $hours = intdiv($nanoseconds - 1, self::NS_PER_H) + 1;
      if ($hours > self::MAX_VALUE) {
         return '99999999H';
      }

      // :
      return "{$hours}H";
   }
}
