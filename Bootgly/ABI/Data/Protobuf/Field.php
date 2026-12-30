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


use Attribute;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Field\Types;


/**
 * Declares a proto3 scalar, enum, repeated or nested-message field on a
 * concrete `Message` property.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Field
{
   /** Largest valid protobuf field number (`2^29 - 1`). */
   public const int MAX_NUMBER = 536_870_911;
   /** Start of the protobuf implementation-reserved field number range. */
   public const int RESERVED_MIN = 19_000;
   /** End of the protobuf implementation-reserved field number range. */
   public const int RESERVED_MAX = 19_999;

   // * Config
   /** Field number (`1..536870911`, excluding `19000..19999`). */
   public private(set) int $number;
   /** Proto3 wire/value type. */
   public private(set) Types $Type;
   /** Whether the field holds a repeated list of elements. */
   public private(set) bool $repeated;
   /**
    * Whether explicit proto3 `optional` presence is enabled (`null` = unset;
    * any non-null value including defaults is serialized on the wire).
    */
   public private(set) bool $optional;
   /**
    * Target class name for `Types::Message` (concrete `Message` subclass) or
    * `Types::Enum` (optional int-backed `BackedEnum`).
    */
   public private(set) null|string $class;
   /**
    * Whether repeated packable scalars encode in packed wire form (proto3
    * default `true`; decoding always accepts both packed and unpacked forms).
    */
   public private(set) bool $packed;


   /**
    * @param int $number Field number (`1..536870911`, excluding `19000..19999`).
    * @param Types $Type Proto3 field type.
    * @param bool $repeated Whether the field is repeated.
    * @param bool $optional Whether explicit proto3 `optional` presence applies.
    * @param null|string $class Message or int-backed enum class name.
    * @param bool $packed Whether repeated packable scalars encode packed.
    *
    * @throws Failure On an out-of-range/reserved field number or incompatible flags.
    */
   public function __construct (
      int $number,
      Types $Type,
      bool $repeated = false,
      bool $optional = false,
      null|string $class = null,
      bool $packed = true,
   )
   {
      // ? Validate field number range and reserved band
      if ($number < 1 || $number > self::MAX_NUMBER) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf field number {$number} is outside the valid range 1..536870911."
         );
      }
      if ($number >= self::RESERVED_MIN && $number <= self::RESERVED_MAX) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf field number {$number} falls inside the reserved range 19000..19999."
         );
      }
      if ($repeated && $optional) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf field #{$number} cannot be both repeated and optional."
         );
      }

      // * Config
      $this->number = $number;
      $this->Type = $Type;
      $this->repeated = $repeated;
      $this->optional = $optional;
      $this->class = $class;
      $this->packed = $packed;
   }
}
