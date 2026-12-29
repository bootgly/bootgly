<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Dialects;


use function array_pop;
use function array_shift;
use function count;
use function explode;
use function implode;
use function str_contains;
use function strtolower;
use BackedEnum;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Change;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Column;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Key;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Reference;
use Bootgly\ADI\Databases\SQL\Schema\Dialect;


/**
 * SQLite DDL compiler.
 */
class SQLite extends Dialect
{
   use Compilable;

   // * Config
   public bool $transactions = true;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Check if SQLite supports one schema feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         Capabilities::AddConstraint,
         Capabilities::AlterColumnDefault,
         Capabilities::AlterColumnNullability,
         Capabilities::AlterColumnType,
         Capabilities::AlterColumnUsing,
         Capabilities::DropConstraint,
         Capabilities::GeneratedAlways,
         Capabilities::GeneratedColumn,
         Capabilities::MultiActionAlter => false,
         Capabilities::DropColumn,
         Capabilities::PartialIndex,
         Capabilities::RenameColumn => true,
      };
   }

   /**
    * Compile CREATE TABLE.
    */
   public function create (Blueprint $Blueprint, bool $exists = false): Query
   {
      $this->verify($Blueprint, creating: true, insensitive: true);

      if ($exists && $Blueprint->Indexes !== []) {
         $this->deduplicate($Blueprint);
      }

      // @ Promote a single-column table-level PRIMARY KEY over a generated
      //   column to SQLite's inline `INTEGER PRIMARY KEY AUTOINCREMENT`.
      $Promoted = null;

      foreach ($Blueprint->Keys as $Key) {
         if ($Key->Type !== Keys::Primary || count($Key->columns) !== 1) {
            continue;
         }

         $keyColumn = strtolower($Key->columns[0]);

         foreach ($Blueprint->columns as $Column) {
            if (strtolower($Column->name) === $keyColumn && $Column->generated) {
               $Promoted = $Key;

               break 2;
            }
         }
      }

      $definitions = [];

      foreach ($Blueprint->columns as $Column) {
         $definitions[] = $this->define($Column, $Blueprint, $Promoted);
      }

      foreach ($Blueprint->Keys as $Key) {
         if ($Key === $Promoted) {
            continue;
         }

         $definitions[] = $this->constrain($Key);
      }

      foreach ($Blueprint->Checks as $Check) {
         $definitions[] = $this->enforce($Check);
      }

      foreach ($Blueprint->references as $Reference) {
         $definitions[] = $this->reference($Reference, true, $this->target($Reference));
      }

      $Followers = [];

      foreach ($Blueprint->Indexes as $Index) {
         $this->scope($Index, blueprint: true);
         $Followers[] = $this->follow($Index, $exists);
      }

      $clause = $exists ? 'IF NOT EXISTS ' : '';
      $table = $this->quote($Blueprint->table);
      $definition = implode(', ', $definitions);

      return new Query("CREATE TABLE {$clause}{$table} ({$definition})", Followers: $Followers);
   }

   /**
    * Compile ALTER TABLE.
    */
   public function alter (Blueprint $Blueprint): Query
   {
      $this->verify($Blueprint, insensitive: true);

      if ($Blueprint->changes !== []) {
         foreach ($Blueprint->changes as $Change) {
            if ($Change->always) {
               $this->guard(Capabilities::GeneratedAlways);
            }

            if ($Change->expression !== null) {
               $this->guard(Capabilities::AlterColumnUsing);
            }

            if ($Change->nullable !== null) {
               $this->guard(Capabilities::AlterColumnNullability);
            }

            if ($Change->defaulted || $Change->dropped) {
               $this->guard(Capabilities::AlterColumnDefault);
            }

            if ($Change->typed) {
               $this->guard(Capabilities::AlterColumnType);
            }
         }
      }

      if ($Blueprint->unconstrains !== []) {
         $this->guard(Capabilities::DropConstraint);
      }

      if ($Blueprint->Keys !== [] || $Blueprint->Checks !== [] || $Blueprint->references !== []) {
         $this->guard(Capabilities::AddConstraint);
      }

      $actions = [];

      foreach ($Blueprint->columns as $Column) {
         $definition = $this->define($Column, $Blueprint);
         $actions[] = "ADD COLUMN {$definition}";
      }

      foreach ($Blueprint->renames as $Rename) {
         $this->guard(Capabilities::RenameColumn);
         $from = $this->quote($Rename->from);
         $to = $this->quote($Rename->to);
         $actions[] = "RENAME COLUMN {$from} TO {$to}";
      }

      foreach ($Blueprint->drops as $drop) {
         $this->guard(Capabilities::DropColumn);
         $column = $this->quote($drop);
         $actions[] = "DROP COLUMN {$column}";
      }

      $Indexes = [];

      foreach ($Blueprint->Indexes as $Index) {
         $this->scope($Index, blueprint: true);
         $Indexes[] = $this->follow($Index);
      }

      if ($actions === [] && $Indexes === []) {
         throw new InvalidArgumentException('ALTER TABLE requires at least one schema action.');
      }

      if (count($actions) > 1) {
         $this->guard(Capabilities::MultiActionAlter);
      }

      if ($actions === []) {
         $Head = array_shift($Indexes);

         return $Indexes === []
            ? $Head
            : new Query(
               $Head->SQL,
               $Head->parameters,
               $Head->reading,
               Followers: [...$Head->Followers, ...$Indexes]
            );
      }

      $table = $this->quote($Blueprint->table);

      return new Query("ALTER TABLE {$table} {$actions[0]}", Followers: $Indexes);
   }

   /**
    * Compile DROP TABLE.
    */
   public function drop (BackedEnum|Stringable|string $Table, bool $exists = true): Query
   {
      $clause = $exists ? 'IF EXISTS ' : '';
      $table = $this->quote($Table);

      return new Query("DROP TABLE {$clause}{$table}");
   }

   /**
    * Compile RENAME TABLE.
    */
   public function rename (BackedEnum|Stringable|string $From, BackedEnum|Stringable|string $To): Query
   {
      $from = $this->quote($From);
      $to = $this->quote($To);

      return new Query("ALTER TABLE {$from} RENAME TO {$to}");
   }

   /**
    * Compile CREATE INDEX.
    */
   public function index (Index $Index): Query
   {
      $this->scope($Index);

      // ? SQLite places schema qualification on the index name, never on the ON table.
      if (str_contains($Index->table, '.')) {
         $name = $this->qualify($Index->table, $Index->name);
         $segments = explode('.', $Index->table);
         $table = $this->quote(array_pop($segments));
      }
      else {
         $name = $this->quote($Index->name);
         $table = $this->quote($Index->table);
      }

      return $this->catalog($Index, $name, $table);
   }

   /**
    * Compile DROP INDEX.
    */
   public function unindex (
      BackedEnum|Stringable|string $Table,
      BackedEnum|Stringable|string $Name,
      bool $exists = true
   ): Query
   {
      $clause = $exists ? 'IF EXISTS ' : '';
      $name = $this->qualify($Table, $Name);

      return new Query("DROP INDEX {$clause}{$name}");
   }

   /**
    * Compile DROP CONSTRAINT.
    */
   public function unconstrain (
      BackedEnum|Stringable|string $Table,
      BackedEnum|Stringable|string $Name,
      bool $exists = true
   ): Query
   {
      $this->fail(Capabilities::DropConstraint);
   }

   /**
    * Refuse an explicit index schema prefix that differs from its table's schema.
    *
    * Standalone `Schema::index('items', ..., name: 'aux.u')` with an unqualified
    * table stays allowed for v1.5 compatibility (where SQLite had no other way
    * to index an attached table); blueprint indexes (`create()`/`alter()`) and
    * any schema-qualified table enforce exact ASCII case-insensitive matching.
    */
   private function scope (Index $Index, bool $blueprint = false): void
   {
      if (str_contains($Index->name, '.') === false) {
         return;
      }

      $qualified = str_contains($Index->table, '.');

      if ($qualified === false && $blueprint === false) {
         return;
      }

      if ($qualified) {
         $tableParts = explode('.', $Index->table);
         array_pop($tableParts);
         $tableSchema = implode('.', $tableParts);
      }
      else {
         $tableSchema = 'main';
      }

      $nameParts = explode('.', $Index->name);
      array_pop($nameParts);
      $nameSchema = implode('.', $nameParts);

      if (strtolower($nameSchema) !== strtolower($tableSchema)) {
         throw new InvalidArgumentException(
            "SQLite index cannot target a schema different from its table (\"{$Index->table}\" -> \"{$Index->name}\")."
         );
      }
   }

   /**
    * Refuse follow-up index names that `CREATE [UNIQUE] INDEX IF NOT EXISTS`
    * would silently skip on SQLite (ASCII case-insensitive, schema resolved to
    * the table's schema or `main`).
    */
   private function deduplicate (Blueprint $Blueprint): void
   {
      if (str_contains($Blueprint->table, '.')) {
         $parts = explode('.', $Blueprint->table);
         array_pop($parts);
         $originSchema = implode('.', $parts);
      }
      else {
         $originSchema = 'main';
      }

      $seen = [];

      foreach ($Blueprint->Indexes as $Index) {
         $effective = str_contains($Index->name, '.')
            ? strtolower($Index->name)
            : strtolower("{$originSchema}.{$Index->name}");

         if (isset($seen[$effective])) {
            throw new InvalidArgumentException(
               "Duplicate index or key name \"{$Index->name}\" in blueprint for table \"{$Blueprint->table}\": pass a distinct name:."
            );
         }

         $seen[$effective] = true;
      }
   }

   /**
    * Resolve the referenced table name for SQLite `REFERENCES`.
    *
    * SQLite forbids schema qualification on `REFERENCES`: strip the schema when
    * it matches the referring table's schema (`main` by default), and refuse
    * cross-schema foreign keys by name.
    */
   private function target (Reference $Reference): string
   {
      if (str_contains($Reference->table, '.') === false) {
         return $Reference->table;
      }

      $targetParts = explode('.', $Reference->table);
      $table = array_pop($targetParts);
      $targetSchema = implode('.', $targetParts);

      if (str_contains($Reference->origin, '.')) {
         $originParts = explode('.', $Reference->origin);
         array_pop($originParts);
         $originSchema = implode('.', $originParts);
      }
      else {
         $originSchema = 'main';
      }

      if (strtolower($targetSchema) !== strtolower($originSchema)) {
         throw new InvalidArgumentException(
            "SQLite foreign keys cannot reference a table in another schema (\"{$Reference->origin}\" -> \"{$Reference->table}\")."
         );
      }

      return $table;
   }

   /**
    * Compile one column definition.
    */
   private function define (Column $Column, Blueprint $Blueprint, null|Key $Promoted = null): string
   {
      if ($Column->always) {
         $this->guard(Capabilities::GeneratedAlways);
      }

      $promoted = $Promoted !== null
         && strtolower($Promoted->columns[0]) === strtolower($Column->name);
      $primary = $Column->primary || $promoted;

      if ($Column->generated && $primary === false) {
         $this->guard(Capabilities::GeneratedColumn);
      }

      $generated = $Column->generated && $primary;

      if ($generated && $promoted && $Promoted->name !== null) {
         $constraint = $this->quote($Promoted->name);
         $type = "INTEGER CONSTRAINT {$constraint} PRIMARY KEY AUTOINCREMENT";
      }
      else if ($generated) {
         $type = 'INTEGER PRIMARY KEY AUTOINCREMENT';
      }
      else {
         $type = $this->cast($Column);
      }

      $segments = [
         $this->quote($Column->name),
         $type,
      ];

      if ($Column->nullable === false && $generated === false) {
         $segments[] = 'NOT NULL';
      }

      if ($Column->defaulted && $generated === false) {
         $default = $this->escape($Column->default);
         $segments[] = "DEFAULT {$default}";
      }

      if ($Column->primary && $generated === false) {
         $segments[] = 'PRIMARY KEY';
      }

      if ($Column->unique) {
         $segments[] = 'UNIQUE';
      }

      foreach ($Column->checks as $check) {
         // @ An expression with bound values refuses to be text: DDL binds none.
         $segments[] = "CHECK ({$check})";
      }

      if ($Column->Reference !== null && $this->cover($Blueprint, $Column->Reference, $this->target(...)) === false) {
         $segments[] = $this->reference($Column->Reference, false, $this->target($Column->Reference));
      }

      return implode(' ', $segments);
   }

   /**
    * Compile one column type.
    *
    * `Types::Decimal` requires explicit `->size(precision, scale)` uniformly
    * across dialects and compiles to `TEXT` so exact decimal strings preserve
    * precision and trailing scale digits without IEEE-754 float rounding.
    */
   private function cast (Column|Change $Column): string
   {
      if ($Column->Type === Types::Char) {
         $this->measure($Column);

         return 'TEXT';
      }

      if ($Column->Type === Types::Decimal) {
         // ? Require explicit precision and scale uniformly across dialects so a
         //   portable decimal column never compiles to bare DECIMAL(10, 0) on MySQL.
         if ($Column->precision <= 0) {
            throw new InvalidArgumentException(
               "Types::Decimal column \"{$Column->name}\" requires ->size(precision, scale)."
            );
         }

         if ($Column->scale < 0 || $Column->scale > $Column->precision) {
            throw new InvalidArgumentException(
               "Types::Decimal column \"{$Column->name}\" scale ({$Column->scale}) must be between 0 and precision ({$Column->precision})."
            );
         }

         // :
         return 'TEXT';
      }

      if (
         $Column->Type === Types::Time
         || $Column->Type === Types::Timestamp
         || $Column->Type === Types::Timestamptz
      ) {
         if ($Column->sized) {
            if ($Column->precision < 0 || $Column->precision > 6) {
               throw new InvalidArgumentException(
                  "Types::{$Column->Type->name} column \"{$Column->name}\" precision ({$Column->precision}) must be between 0 and 6."
               );
            }

            if ($Column->scale !== 0) {
               throw new InvalidArgumentException(
                  "Types::{$Column->Type->name} column \"{$Column->name}\" scale ({$Column->scale}) must be 0."
               );
            }
         }

         // :
         return 'TEXT';
      }

      return match ($Column->Type) {
         Types::BigInteger => 'INTEGER',
         Types::Boolean => 'INTEGER',
         Types::Date => 'TEXT',
         Types::Float => 'REAL',
         Types::Integer => 'INTEGER',
         Types::Json => 'TEXT',
         Types::JsonB => 'TEXT',
         Types::SmallInteger => 'INTEGER',
         Types::String => 'TEXT',
         Types::Text => 'TEXT',
         Types::Uuid => 'TEXT',
      };
   }
}
