<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema;


use function array_map;
use function is_array;
use function trim;
use BackedEnum;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Change;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Check;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Column;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Key;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Reference;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Rename;


/**
 * Table blueprint collected before dialect-specific DDL compilation.
 */
class Blueprint
{
   // * Config
   public private(set) string $table;

   // * Data
   /** @var array<int,Column> */
   public private(set) array $columns = [];
   /** @var array<int,Change> */
   public private(set) array $changes = [];
   /** @var array<int,string> */
   public private(set) array $drops = [];
   /** @var array<int,string> */
   public private(set) array $unconstrains = [];
   /** @var array<int,Reference> */
   public private(set) array $references = [];
   /** @var array<int,Rename> */
   public private(set) array $renames = [];
   /** @var array<int,Check> */
   public private(set) array $Checks = [];
   /** @var array<int,Index> */
   public private(set) array $Indexes = [];
   /** @var array<int,Key> */
   public private(set) array $Keys = [];

   // * Metadata
   // ...


   public function __construct (BackedEnum|Stringable|string $Table)
   {
      // * Config
      $this->table = $this->normalize($Table);
   }

   /**
    * Add one column to the table blueprint.
    */
   public function add (BackedEnum|Stringable|string $Column, Types $Type = Types::Text): Column
   {
      $Column = new Column($this->table, $this->normalize($Column), $Type);
      $this->columns[] = $Column;

      return $Column;
   }

   /**
    * Remove one column in an ALTER TABLE blueprint.
    */
   public function remove (BackedEnum|Stringable|string $Column): self
   {
      $this->drops[] = $this->normalize($Column);

      return $this;
   }

   /**
    * Change one column type in an ALTER TABLE blueprint.
    */
   public function change (BackedEnum|Stringable|string $Column, Types $Type): Change
   {
      $Change = new Change($this->normalize($Column), $Type);
      $this->changes[] = $Change;

      return $Change;
   }

   /**
    * Rename one column in an ALTER TABLE blueprint.
    */
   public function rename (BackedEnum|Stringable|string $From, BackedEnum|Stringable|string $To): self
   {
      $this->renames[] = new Rename($this->normalize($From), $this->normalize($To));

      return $this;
   }

   /**
    * Add one table-level primary or unique key constraint.
    *
    * @param BackedEnum|Stringable|string|array<int,BackedEnum|Stringable|string> $Columns
    */
   public function constrain (
      Keys $Key,
      BackedEnum|Stringable|string|array $Columns,
      null|string $name = null
   ): Key
   {
      $columns = is_array($Columns)
         ? array_map($this->normalize(...), $Columns)
         : [$this->normalize($Columns)];

      $Constraint = new Key($this->table, $Key, $columns, $name);
      $this->Keys[] = $Constraint;

      return $Constraint;
   }

   /**
    * Add one table-level CHECK constraint.
    */
   public function check (string|Expression $expression, null|string $name = null): Check
   {
      $Check = new Check($expression, $name);
      $this->Checks[] = $Check;

      return $Check;
   }

   /**
    * Drop one named constraint (CHECK, UNIQUE, PRIMARY KEY or FOREIGN KEY) in
    * an ALTER TABLE blueprint (PostgreSQL and MySQL 8.0.19+; refused on SQLite).
    */
   public function unconstrain (BackedEnum|Stringable|string $Name): self
   {
      $name = $this->normalize($Name);

      if (trim($name) === '') {
         throw new InvalidArgumentException('Constraint name cannot be empty.');
      }

      $this->unconstrains[] = $name;

      return $this;
   }

   /**
    * Add one table index definition.
    *
    * `$where` is trusted raw SQL written into the DDL verbatim (like `check()`);
    * never build it from user input, and bound `Expression` objects are refused.
    *
    * @param BackedEnum|Stringable|string|array<int,BackedEnum|Stringable|string> $Columns
    */
   public function index (
      BackedEnum|Stringable|string|array $Columns,
      null|string $name = null,
      bool $unique = false,
      null|string|Expression $where = null
   ): Index
   {
      $columns = is_array($Columns)
         ? array_map($this->normalize(...), $Columns)
         : [$this->normalize($Columns)];

      $Index = new Index($this->table, $columns, $name, $unique, $where);
      $this->Indexes[] = $Index;

      return $Index;
   }

   /**
    * Add one table-level foreign key reference.
    *
    * @param BackedEnum|Stringable|string|array<int,BackedEnum|Stringable|string> $Column
    * @param BackedEnum|Stringable|string|array<int,BackedEnum|Stringable|string> $Reference
    */
   public function reference (
      BackedEnum|Stringable|string|array $Column,
      BackedEnum|Stringable|string $Table,
      BackedEnum|Stringable|string|array $Reference = 'id',
      null|string $name = null
   ): Reference
   {
      $source = is_array($Column)
         ? array_map($this->normalize(...), $Column)
         : $this->normalize($Column);
      $target = is_array($Reference)
         ? array_map($this->normalize(...), $Reference)
         : $this->normalize($Reference);

      $Foreign = new Reference(
         $this->table,
         $source,
         $this->normalize($Table),
         $target,
         $name
      );
      $this->references[] = $Foreign;

      return $Foreign;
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
