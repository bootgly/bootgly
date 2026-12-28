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


use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_INT;
use function array_pop;
use function array_shift;
use function count;
use function explode;
use function filter_var;
use function implode;
use function is_int;
use function is_string;
use function max;
use function ord;
use function preg_match;
use function str_contains;
use function str_replace;
use function strlen;
use function substr;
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
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Identifier;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Dialect;


/**
 * PostgreSQL DDL compiler.
 */
class PostgreSQL extends Dialect
{
   use Compilable;

   // * Config
   public bool $transactions = true;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Check if PostgreSQL supports one schema feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         Capabilities::AddConstraint,
         Capabilities::AlterColumnDefault,
         Capabilities::AlterColumnNullability,
         Capabilities::AlterColumnType,
         Capabilities::AlterColumnUsing,
         Capabilities::DropColumn,
         Capabilities::DropConstraint,
         Capabilities::GeneratedAlways,
         Capabilities::GeneratedColumn,
         Capabilities::MultiActionAlter,
         Capabilities::PartialIndex,
         Capabilities::RenameColumn => true,
      };
   }

   /**
    * Compile CREATE TABLE.
    */
   public function create (Blueprint $Blueprint, bool $exists = false): Query
   {
      $this->verify($Blueprint, creating: true);

      if ($exists && $Blueprint->Indexes !== []) {
         $this->deduplicate($Blueprint);
      }

      $definitions = [];

      foreach ($Blueprint->columns as $Column) {
         $definitions[] = $this->define($Column, $Blueprint);
      }

      foreach ($Blueprint->Keys as $Key) {
         $definitions[] = $this->constrain($Key);
      }

      foreach ($Blueprint->Checks as $Check) {
         $definitions[] = $this->enforce($Check);
      }

      foreach ($Blueprint->references as $Reference) {
         $definitions[] = $this->reference($Reference, true);
      }

      $Followers = [];

      foreach ($Blueprint->Indexes as $Index) {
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
      $this->verify($Blueprint);

      $actions = [];

      foreach ($Blueprint->columns as $Column) {
         $definition = $this->define($Column, $Blueprint);
         $actions[] = "ADD COLUMN {$definition}";
      }

      foreach ($Blueprint->changes as $Change) {
         if ($Change->always) {
            throw new InvalidArgumentException(
               "PostgreSQL cannot change column \"{$Change->name}\" to GENERATED ALWAYS in alter(): declare it in create() or add()."
            );
         }

         $name = $this->quote($Change->name);

         if ($Change->typed) {
            $type = $this->cast($Change);
            $action = "ALTER COLUMN {$name} TYPE {$type}";

            if ($Change->expression !== null) {
               $action = "{$action} USING {$Change->expression}";
            }

            $actions[] = $action;
         }

         if ($Change->nullable !== null) {
            $action = $Change->nullable ? 'DROP NOT NULL' : 'SET NOT NULL';
            $actions[] = "ALTER COLUMN {$name} {$action}";
         }

         if ($Change->dropped) {
            $actions[] = "ALTER COLUMN {$name} DROP DEFAULT";
         }
         elseif ($Change->defaulted) {
            $value = $this->escape($Change->default);
            $actions[] = "ALTER COLUMN {$name} SET DEFAULT {$value}";
         }
      }

      // ! Kept apart from the action list on purpose — see the refusal below.
      $renames = [];

      foreach ($Blueprint->renames as $Rename) {
         $this->guard(Capabilities::RenameColumn);
         $from = $this->quote($Rename->from);
         $to = $this->quote($Rename->to);
         $renames[] = "RENAME COLUMN {$from} TO {$to}";
      }

      // @ Constraint drops precede column drops and constraint adds so dropping
      //   and replacing a CHECK/UNIQUE/FK of the same name works in one alter().
      foreach ($Blueprint->unconstrains as $name) {
         $this->guard(Capabilities::DropConstraint);
         $constraint = $this->quote($name);
         $actions[] = "DROP CONSTRAINT {$constraint}";
      }

      foreach ($Blueprint->drops as $drop) {
         $column = $this->quote($drop);
         $actions[] = "DROP COLUMN {$column}";
      }

      foreach ($Blueprint->Keys as $Key) {
         $this->guard(Capabilities::AddConstraint);
         $actions[] = "ADD {$this->constrain($Key)}";
      }

      foreach ($Blueprint->Checks as $Check) {
         $this->guard(Capabilities::AddConstraint);
         $actions[] = "ADD {$this->enforce($Check)}";
      }

      foreach ($Blueprint->references as $Reference) {
         $this->guard(Capabilities::AddConstraint);
         $reference = $this->reference($Reference, true);
         $actions[] = "ADD {$reference}";
      }

      // ? PostgreSQL's ALTER TABLE has two disjoint forms: a comma-separated
      //   list of actions, and one rename. A rename belongs to the separable
      //   list in no version, so chaining it with anything — including a second
      //   rename — is a syntax error the server answers with, and this compiler
      //   emits one statement, so it cannot split them itself. Refused with the
      //   shape that works: the manual's own recipe was the failing combination.
      if ($renames !== [] && ($actions !== [] || count($renames) > 1)) {
         throw new InvalidArgumentException(
            'PostgreSQL renames a column in an ALTER TABLE of its own: give each rename '
            . 'its own alter(), with no other action beside it.'
         );
      }

      $Indexes = [];

      foreach ($Blueprint->Indexes as $Index) {
         $Indexes[] = $this->follow($Index);
      }

      $actions = $renames === [] ? $actions : $renames;

      if ($actions === [] && $Indexes === []) {
         throw new InvalidArgumentException('ALTER TABLE requires at least one schema action.');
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
      $action = implode(', ', $actions);

      return new Query("ALTER TABLE {$table} {$action}", Followers: $Indexes);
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
      return $this->catalog($Index, $this->quote($Index->name), $this->quote($Index->table));
   }

   /**
    * Compile PostgreSQL advisory lock acquisition.
    */
   public function lock (int $key): Query
   {
      $marker = $this->Dialect->mark(1);

      return new Query("SELECT pg_try_advisory_lock({$marker}) AS \"locked\"", [$key]);
   }

   /**
    * Compile PostgreSQL advisory lock release.
    */
   public function unlock (int $key): Query
   {
      $marker = $this->Dialect->mark(1);

      return new Query("SELECT pg_advisory_unlock({$marker}) AS \"unlocked\"", [$key]);
   }

   /**
    * Compile the resync of identity sequences left behind by one INSERT's explicit keys.
    *
    * An identity (or serial) column accepts an explicit value without advancing its sequence,
    * so the next generated id would collide with the written one. The statement moves each
    * sequence to the highest explicit integer key — only when the sequence is behind it: a
    * sequence already past the key when the statement runs is left untouched. Reading and moving
    * are two steps, so a concurrent insert into the same table can slip between them; seed while
    * nothing else writes to the seeded tables. The seeding role needs SELECT/USAGE and UPDATE on
    * the sequence; without them the statement fails.
    *
    * @param array<string,array<int,mixed>> $assignments
    */
   public function resync (string $table, array $assignments): null|Query
   {
      // ? A raw (`Expression`) table is not a quoted name `pg_get_serial_sequence` can parse
      if (preg_match('/^"(?:[^"]|"")+"(?:\."(?:[^"]|"")+")*$/', $table) !== 1) {
         return null;
      }

      // ! Highest explicit integer key per column
      $keys = [];
      foreach ($assignments as $column => $values) {
         // ? Only one quoted identifier names a column (an `Expression` key is raw SQL)
         if (preg_match('/^"((?:[^"]|"")+)"$/', $column, $matches) !== 1) {
            continue;
         }

         $name = str_replace('""', '"', $matches[1]);
         foreach ($values as $value) {
            $key = match (true) {
               is_int($value) => $value,
               is_string($value) => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
               default => null,
            };

            if ($key !== null) {
               $keys[$name] = max($keys[$name] ?? $key, $key);
            }
         }
      }

      // ?: No integer key was written — nothing can collide
      if ($keys === []) {
         return null;
      }

      // @ One (column, key) row per candidate — `pg_get_serial_sequence` yields NULL for a
      //   column without a sequence, which leaves its row inert
      $parameters = [$table];
      $rows = [];
      foreach ($keys as $name => $key) {
         // ! An all-digit column name came back as an int array key — bind it as text
         $parameters[] = (string) $name;
         $parameters[] = $key;
         $count = count($parameters);
         $rows[] = "({$this->Dialect->mark($count - 1)}, {$this->Dialect->mark($count)}::bigint)";
      }
      $values = implode(', ', $rows);
      $marker = $this->Dialect->mark(1);

      // : Forward-only — `nextval` runs only when the sequence is behind the key
      $SQL = implode(' ', [
         'SELECT setval("identity"."sequence", "keys"."key", true)',
         "FROM (VALUES {$values}) AS \"keys\" (\"column\", \"key\")",
         "CROSS JOIN LATERAL (SELECT pg_get_serial_sequence({$marker}, \"keys\".\"column\")::regclass AS \"sequence\") AS \"identity\"",
         'WHERE CASE WHEN pg_sequence_last_value("identity"."sequence") >= "keys"."key" THEN false',
         'ELSE nextval("identity"."sequence") <= "keys"."key" END',
      ]);

      return new Query($SQL, $parameters);
   }

   /**
    * Compile DROP INDEX.
    *
    * PostgreSQL indexes are schema-scoped; the table argument supplies schema
    * qualification when passed as schema.table.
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
      $clause = $exists ? 'IF EXISTS ' : '';
      $table = $this->quote($Table);
      $name = $this->quote($Name);

      return new Query("ALTER TABLE {$table} DROP CONSTRAINT {$clause}{$name}");
   }

   /**
    * Refuse follow-up index names that `CREATE [UNIQUE] INDEX IF NOT EXISTS`
    * would silently skip against earlier indexes or pg_class relations created
    * by the same `CREATE TABLE` (matching PostgreSQL's 63-byte UTF-8 truncation
    * and `makeObjectName()` rules).
    */
   private function deduplicate (Blueprint $Blueprint): void
   {
      $base = $Blueprint->table;

      if (str_contains($base, '.')) {
         $parts = explode('.', $base);
         $base = array_pop($parts);
      }

      $seen = [
         $this->truncate($base) => true,
      ];
      $constraints = [];

      // @ Collect inline constraints and generated sequences in SQL order, matching
      //   PostgreSQL's transformIndexConstraints() deduplication by ordered columns.
      foreach ($Blueprint->columns as $Column) {
         if ($Column->generated) {
            $this->reserve($seen, $base, $Column->name, 'seq');
         }

         if ($Column->primary) {
            $constraints[$Column->name] = [
               'primary' => true,
               'name' => null,
               'column' => $Column->name,
            ];
         }

         if ($Column->unique && isset($constraints[$Column->name]) === false) {
            $constraints[$Column->name] = [
               'primary' => false,
               'name' => null,
               'column' => $Column->name,
            ];
         }
      }

      foreach ($Blueprint->Keys as $Key) {
         $signature = implode("\0", $Key->columns);

         if (isset($constraints[$signature])) {
            if ($Key->Type === Keys::Primary) {
               $constraints[$signature]['primary'] = true;
               if ($Key->name !== null) {
                  $constraints[$signature]['name'] = $Key->name;
               }
            }
            else if ($constraints[$signature]['name'] === null && $Key->name !== null) {
               $constraints[$signature]['name'] = $Key->name;
            }
         }
         else {
            $constraints[$signature] = [
               'primary' => $Key->Type === Keys::Primary,
               'name' => $Key->name,
               'column' => $Key->columns[0],
            ];
         }
      }

      // @ Reserve explicit constraint names before unnamed implicit names.
      foreach ($constraints as $constraint) {
         if ($constraint['name'] !== null) {
            $seen[$this->truncate($constraint['name'])] = true;
         }
      }

      foreach ($constraints as $constraint) {
         if ($constraint['name'] !== null) {
            continue;
         }

         if ($constraint['primary']) {
            $this->reserve($seen, $base, null, 'pkey');
         }
         else {
            $this->reserve($seen, $base, $constraint['column'], 'key');
         }
      }

      foreach ($Blueprint->Indexes as $Index) {
         $effective = $this->truncate($Index->name);

         if (isset($seen[$effective])) {
            throw new InvalidArgumentException(
               "Duplicate index or key name \"{$Index->name}\" in blueprint for table \"{$Blueprint->table}\": pass a distinct name:."
            );
         }

         $seen[$effective] = true;
      }
   }

   /**
    * Reserve one PostgreSQL implicit pg_class name (`ChooseRelationName`).
    *
    * @param array<string,true> $seen
    */
   private function reserve (array &$seen, string $name1, null|string $name2, string $label): void
   {
      $candidate = $this->label($name1, $name2, $label);
      $counter = 0;

      while (isset($seen[$candidate])) {
         $counter++;
         $candidate = $this->label($name1, $name2, "{$label}{$counter}");
      }

      $seen[$candidate] = true;
   }

   /**
    * Build one PostgreSQL implicit relation name (`makeObjectName`).
    */
   private function label (string $name1, null|string $name2, string $label): string
   {
      $overhead = strlen($label) + ($name2 !== null ? 2 : 1);
      $available = Identifier::LIMIT - $overhead;
      $length1 = strlen($name1);
      $length2 = $name2 !== null ? strlen($name2) : 0;

      while ($length1 + $length2 > $available) {
         if ($length1 > $length2) {
            $length1--;
         }
         else {
            $length2--;
         }
      }

      $first = $this->truncate($name1, $length1);

      if ($name2 === null) {
         return "{$first}_{$label}";
      }

      $second = $this->truncate($name2, $length2);

      return "{$first}_{$second}_{$label}";
   }

   /**
    * Truncate a PostgreSQL identifier to `$limit` bytes on a UTF-8 character
    * boundary (matching `truncate_identifier()` / `pg_utf8_mbcliplen`).
    */
   private function truncate (string $name, int $limit = Identifier::LIMIT): string
   {
      if (strlen($name) <= $limit) {
         return $name;
      }

      $end = $limit;

      while ($end > 0 && (ord($name[$end]) & 0xC0) === 0x80) {
         $end--;
      }

      return substr($name, 0, $end);
   }

   /**
    * Compile one column definition.
    */
   private function define (Column $Column, Blueprint $Blueprint): string
   {
      $segments = [
         $this->quote($Column->name),
         $this->cast($Column),
      ];

      if ($Column->generated) {
         if ($Column->always) {
            $this->guard(Capabilities::GeneratedAlways);
         }

         $segments[] = $Column->always
            ? 'GENERATED ALWAYS AS IDENTITY'
            : 'GENERATED BY DEFAULT AS IDENTITY';
      }

      if ($Column->nullable === false) {
         $segments[] = 'NOT NULL';
      }

      if ($Column->defaulted) {
         $segments[] = 'DEFAULT ' . $this->escape($Column->default);
      }

      if ($Column->primary) {
         $segments[] = 'PRIMARY KEY';
      }

      if ($Column->unique) {
         $segments[] = 'UNIQUE';
      }

      foreach ($Column->checks as $check) {
         // @ An expression with bound values refuses to be text: DDL binds none.
         $segments[] = "CHECK ({$check})";
      }

      if ($Column->Reference !== null && $this->cover($Blueprint, $Column->Reference) === false) {
         $segments[] = $this->reference($Column->Reference, false);
      }

      return implode(' ', $segments);
   }

   /**
    * Compile one column type.
    */
   private function cast (Column|Change $Column): string
   {
      if ($Column->Type === Types::Char) {
         $length = $this->measure($Column);

         return "CHAR({$length})";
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
         return "NUMERIC({$Column->precision}, {$Column->scale})";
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

         $base = match ($Column->Type) {
            Types::Time => 'TIME',
            Types::Timestamp => 'TIMESTAMP',
            Types::Timestamptz => 'TIMESTAMPTZ',
         };

         // :
         return $Column->sized ? "{$base}({$Column->precision})" : $base;
      }

      return match ($Column->Type) {
         Types::BigInteger => 'BIGINT',
         Types::Boolean => 'BOOLEAN',
         Types::Date => 'DATE',
         Types::Float => 'DOUBLE PRECISION',
         Types::Integer => 'INTEGER',
         Types::Json => 'JSON',
         Types::JsonB => 'JSONB',
         Types::SmallInteger => 'SMALLINT',
         Types::String => "VARCHAR({$Column->length})",
         Types::Text => 'TEXT',
         Types::Uuid => 'UUID',
      };
   }
}
