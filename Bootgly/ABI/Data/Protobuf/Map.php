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
 * Declares a proto3 `map<K, V>` field on a concrete `Message` property.
 *
 * Each map entry is serialized on the wire as a length-delimited embedded
 * message containing `key = 1` and `value = 2`.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Map
{
   // * Config
   /** Field number (`1..536870911`, excluding `19000..19999`). */
   public private(set) int $number;
   /** Proto3 map key type (must satisfy `Types::index()`). */
   public private(set) Types $Key;
   /** Proto3 map value type. */
   public private(set) Types $Value;
   /**
    * Target class name when `$Value` is `Types::Message` (required concrete
    * `Message` subclass) or `Types::Enum` (optional int-backed `BackedEnum`).
    */
   public private(set) null|string $class;


   /**
    * @param int $number Field number (`1..536870911`, excluding `19000..19999`).
    * @param Types $Key Map key type (integral, `Bool` or `String`).
    * @param Types $Value Map value type.
    * @param null|string $class Message or int-backed enum class name for values.
    *
    * @throws Failure On an out-of-range/reserved field number or illegal key type.
    */
   public function __construct (
      int $number,
      Types $Key,
      Types $Value,
      null|string $class = null,
   )
   {
      // ? Validate field number and map key legality
      if ($number < 1 || $number > Field::MAX_NUMBER) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf map field number {$number} is outside the valid range 1..536870911."
         );
      }
      if ($number >= Field::RESERVED_MIN && $number <= Field::RESERVED_MAX) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf map field number {$number} falls inside the reserved range 19000..19999."
         );
      }
      if ($Key->index() === false) {
         throw new Failure(
            Kinds::InvalidSchema,
            "Protobuf map field #{$number} uses illegal key type '{$Key->value}'."
         );
      }

      // * Config
      $this->number = $number;
      $this->Key = $Key;
      $this->Value = $Value;
      $this->class = $class;
   }
}
