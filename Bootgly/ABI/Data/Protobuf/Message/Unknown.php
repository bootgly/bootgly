<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Message;


use function is_int;
use function is_string;
use function strlen;

use Bootgly\ABI\Data\Protobuf\Failure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Field;


/**
 * Immutable raw wire field captured during decoding for lossless round-trip
 * re-encoding.
 *
 * Represents either an undeclared field number or a declared field number
 * received with an unexpected wire type (per proto3 conformance semantics):
 * - wire `0` (varint): raw 64-bit unsigned bits stored as PHP `int`;
 * - wire `1` (64-bit fixed): exact 8-byte raw `string`;
 * - wire `2` (length-delimited): raw payload `string`;
 * - wire `5` (32-bit fixed): exact 4-byte raw `string`.
 */
final class Unknown
{
   // * Config
   /** Wire field number (`1..536870911`). */
   public private(set) int $number;
   /** Wire type (`0`, `1`, `2`, or `5`). */
   public private(set) int $wire;
   /** Raw wire payload matching `$wire`. */
   public private(set) int|string $value;


   /**
    * @param int $number Wire field number (`1..536870911`).
    * @param int $wire Wire type (`0`, `1`, `2`, or `5`).
    * @param int|string $value Raw wire value matching `$wire`.
    *
    * @throws Failure On invalid field number, unsupported wire type or value/wire mismatch.
    */
   public function __construct (
      int $number,
      int $wire,
      int|string $value,
   )
   {
      // ? Validate wire tag bounds and value shape
      if ($number < 1 || $number > Field::MAX_NUMBER) {
         throw new Failure(
            Kinds::InvalidFieldNumber,
            "Unknown field number {$number} is outside the valid range 1..536870911."
         );
      }
      if ($wire !== 0 && $wire !== 1 && $wire !== 2 && $wire !== 5) {
         throw new Failure(
            Kinds::UnsupportedWireType,
            "Unknown field #{$number} uses unsupported wire type {$wire}."
         );
      }
      if ($wire === 0 && is_int($value) === false) {
         throw new Failure(
            Kinds::WireTypeMismatch,
            "Unknown field #{$number} with wire type 0 requires an int value."
         );
      }
      if ($wire === 1 && (is_string($value) === false || strlen($value) !== 8)) {
         throw new Failure(
            Kinds::WireTypeMismatch,
            "Unknown field #{$number} with wire type 1 requires an 8-byte string."
         );
      }
      if ($wire === 2 && is_string($value) === false) {
         throw new Failure(
            Kinds::WireTypeMismatch,
            "Unknown field #{$number} with wire type 2 requires a string payload."
         );
      }
      if ($wire === 5 && (is_string($value) === false || strlen($value) !== 4)) {
         throw new Failure(
            Kinds::WireTypeMismatch,
            "Unknown field #{$number} with wire type 5 requires a 4-byte string."
         );
      }

      // * Config
      $this->number = $number;
      $this->wire = $wire;
      $this->value = $value;
   }
}
