<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Blueprint;


use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use BackedEnum;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Defaults;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;


/**
 * Column definition collected by a table blueprint.
 */
class Column
{
   // * Config
   public private(set) string $table;
   public private(set) string $name;
   public private(set) Types $Type;

   // * Data
   public bool $nullable {
      get => $this->Nullable;
      set (bool $value) {
         $this->Nullable = $value;
      }
   }
   public private(set) bool $generated = false;
   public private(set) bool $always = false;
   public private(set) bool $primary = false;
   public private(set) bool $unique = false;
   public private(set) bool $defaulted = false;
   public null|bool|float|int|string|Stringable|Defaults $default {
      get => $this->Default;
      set (mixed $value) {
         if ($value === Defaults::None) {
            $this->defaulted = false;
            $this->Default = null;

            return;
         }

         if (
            $value === null
            || is_bool($value)
            || is_float($value)
            || is_int($value)
            || is_string($value)
            || $value instanceof Stringable
         ) {
            $this->defaulted = true;
            $this->Default = $value;

            return;
         }

         throw new InvalidArgumentException('Schema column default must be scalar, Stringable or Expression.');
      }
   }
   /** Default string length; dialect compilers ignore it for fixed-size types. */
   public private(set) int $length = 255;
   public private(set) bool $limited = false;
   public private(set) int $precision = 0;
   public private(set) int $scale = 0;
   public private(set) bool $sized = false;
   public private(set) null|Reference $Reference = null;
   /** @var array<int,string|Expression> */
   public private(set) array $checks = [];

   // * Metadata
   private null|bool|float|int|string|Stringable $Default = null;
   private bool $Nullable = false;


   public function __construct (string $table, string $name, Types $Type)
   {
      // * Config
      $this->table = $table;
      $this->name = $name;
      $this->Type = $Type;
   }

   /**
    * Set a type length where supported by the dialect.
    */
   public function limit (int $length): self
   {
      $this->length = $length;
      $this->limited = true;

      return $this;
   }

   /**
    * Set numeric precision and scale, or temporal fractional seconds precision
    * (`0`–`6` with scale `0` on `Types::Time`, `Types::Timestamp`, and
    * `Types::Timestamptz`), where supported by the dialect.
    */
   public function size (int $precision, int $scale = 0): self
   {
      $this->precision = $precision;
      $this->scale = $scale;
      $this->sized = true;

      return $this;
   }

   /**
    * Generate values with the dialect's identity/autoincrement mechanism.
    *
    * When `$always` is `true`, PostgreSQL compiles `GENERATED ALWAYS AS IDENTITY`
    * (refusing explicit values unless `OVERRIDING SYSTEM VALUE` is used);
    * MySQL and SQLite refuse the option.
    */
   public function generate (bool $always = false): self
   {
      $this->generated = true;
      $this->always = $always;

      return $this;
   }

   /**
    * Add one column constraint.
    */
   public function constrain (Keys $Key): self
   {
      match ($Key) {
         Keys::Primary => $this->primary = true,
         Keys::Unique => $this->unique = true,
      };

      return $this;
   }

   /**
    * Add one CHECK expression.
    */
   public function check (string|Expression $expression): self
   {
      $this->checks[] = $expression;

      return $this;
   }

   /**
    * Add one inline foreign key reference.
    */
   public function reference (
      BackedEnum|Stringable|string $Table,
      BackedEnum|Stringable|string $Column = 'id',
      null|string $name = null
   ): self
   {
      $this->Reference = new Reference(
         $this->table,
         $this->name,
         $this->normalize($Table),
         $this->normalize($Column),
         $name
      );

      return $this;
   }

   /**
    * Normalize one backed enum, Stringable or scalar identifier name.
    */
   private function normalize (BackedEnum|Stringable|string $Identifier): string
   {
      if ($Identifier instanceof BackedEnum) {
         return (string) $Identifier->value;
      }

      return (string) $Identifier;
   }
}
