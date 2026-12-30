<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf;


use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function intdiv;
use function is_int;
use function strcmp;
use function strlen;
use function strspn;
use function substr;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;


/**
 * Pure-PHP 64-bit unsigned integer codec for proto3 `uint64` and `fixed64`
 * values — requires no `ext-bcmath` or `ext-gmp`.
 *
 * Values in `0..PHP_INT_MAX` (`0..9223372036854775807`) stay native PHP `int`.
 * Values in `9223372036854775808..18446744073709551615` (`2^63..2^64 - 1`) are
 * represented as canonical unsigned decimal strings and converted to/from raw
 * 64-bit two's-complement bit patterns in O(1) integer arithmetic.
 */
final class Unsigned
{
   /** Largest unsigned 64-bit integer (`2^64 - 1`). */
   public const string MAX = '18446744073709551615';
   /** Largest signed 64-bit integer as a decimal string (`2^63 - 1`). */
   private const string MAX_SIGNED = '9223372036854775807';


   /**
    * Convert a raw 64-bit two's-complement bit pattern into its canonical PHP
    * representation (`int` for `0..PHP_INT_MAX`, decimal `string` above).
    *
    * @param int $bits Raw 64-bit unsigned integer bits.
    *
    * @return int|string Non-negative `int` or canonical unsigned decimal string.
    */
   public static function decode (int $bits): int|string
   {
      // ?: Non-negative 64-bit bit patterns already fit signed PHP `int`
      if ($bits >= 0) {
         return $bits;
      }

      // @ Exact unsigned divmod by 10 via logical right shift by 1 (hi in [2^62, 2^63 - 1])
      $hi = ($bits >> 1) & PHP_INT_MAX;
      $quotient = intdiv($hi, 5);
      $remainder = (($hi % 5) << 1) | ($bits & 1);

      // :
      return "{$quotient}{$remainder}";
   }

   /**
    * Convert a non-negative `int` or canonical unsigned decimal string
    * (`'0'`..`'18446744073709551615'`) into its raw 64-bit bit pattern.
    *
    * Rejects negative numbers, signs (`+`/`-`), leading zeros (`'01'`),
    * whitespace, non-digits and values exceeding `2^64 - 1`.
    *
    * @param int|string $value Non-negative integer or canonical decimal string.
    *
    * @return int Raw 64-bit two's-complement bit pattern.
    *
    * @throws Failure With `Kinds::IntegerOverflow` or `Kinds::InvalidValue`.
    */
   public static function encode (int|string $value): int
   {
      // ?: Fast path for native PHP integers
      if (is_int($value)) {
         if ($value < 0) {
            throw new Failure(
               Kinds::IntegerOverflow,
               "Unsigned 64-bit integer cannot be negative: {$value}."
            );
         }

         return $value;
      }

      $length = strlen($value);
      if ($length === 0) {
         throw new Failure(
            Kinds::InvalidValue,
            "Invalid unsigned 64-bit decimal string: ''."
         );
      }

      // ? Fast-path oversized strings (> 20 chars) with bounded error preview
      if ($length > 20) {
         $preview = $length > 32 ? substr($value, 0, 32) : $value;
         $suffix = $length > 32 ? '...' : '';

         if ($value[0] !== '0' && strspn($value, '0123456789') === $length) {
            throw new Failure(
               Kinds::IntegerOverflow,
               "Unsigned 64-bit integer exceeds maximum 18446744073709551615: '{$preview}{$suffix}'."
            );
         }

         throw new Failure(
            Kinds::InvalidValue,
            "Invalid unsigned 64-bit decimal string: '{$preview}{$suffix}'."
         );
      }

      // ? Enforce canonical unsigned ASCII decimal form (no leading zeros, signs or spaces)
      if (($length > 1 && $value[0] === '0') || strspn($value, '0123456789') !== $length) {
         throw new Failure(
            Kinds::InvalidValue,
            "Invalid unsigned 64-bit decimal string: '{$value}'."
         );
      }

      if ($length < 19 || ($length === 19 && strcmp($value, self::MAX_SIGNED) <= 0)) {
         return (int) $value;
      }
      if ($length === 20 && strcmp($value, self::MAX) > 0) {
         throw new Failure(
            Kinds::IntegerOverflow,
            "Unsigned 64-bit integer exceeds maximum 18446744073709551615: '{$value}'."
         );
      }

      // @ Split into prefix (<= 1844674407370955161) and last digit so $hi <= PHP_INT_MAX
      $prefix = (int) substr($value, 0, -1);
      $last = (int) $value[$length - 1];
      $hi = ($prefix * 5) + intdiv($last, 2);

      // :
      return ($hi << 1) | ($last & 1);
   }

   /**
    * Compare two unsigned 64-bit values (`int|string`) in numerical order.
    *
    * @param int|string $left Left unsigned 64-bit operand.
    * @param int|string $right Right unsigned 64-bit operand.
    *
    * @return int `-1`, `0`, or `1`.
    *
    * @throws Failure On invalid or overflowing operands.
    */
   public static function compare (int|string $left, int|string $right): int
   {
      // ! Flip bit 63 to map unsigned [0, 2^64-1] monotonically onto signed [PHP_INT_MIN, PHP_INT_MAX]
      $a = self::encode($left) ^ PHP_INT_MIN;
      $b = self::encode($right) ^ PHP_INT_MIN;

      // :
      return $a <=> $b;
   }
}
