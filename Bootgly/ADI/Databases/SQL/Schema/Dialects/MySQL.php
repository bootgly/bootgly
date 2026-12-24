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


use function implode;
use BackedEnum;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Dialect as QueryDialect;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Change;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Column;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Reference;
use Bootgly\ADI\Databases\SQL\Schema\Dialect;


/**
 * MySQL DDL compiler.
 */
class MySQL extends Dialect
{
   // * Config
   /**
    * Compile portable `Types::Timestamp` columns as `DATETIME` instead of
    * `TIMESTAMP` (`Types::Timestamptz` keeps `TIMESTAMP`).
    */
   public private(set) bool $datetime;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Create a MySQL DDL dialect compiler.
    */
   public function __construct (QueryDialect $Dialect, bool $datetime = Config::DEFAULT_DATETIME)
   {
      parent::__construct($Dialect);

      // * Config
      $this->datetime = $datetime;
   }

   /**
    * Check if MySQL supports one schema feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         Capabilities::AlterColumnNullability,
         Capabilities::AlterColumnUsing => false,
         default => true,
      };
   }

   /**
    * Compile CREATE TABLE.
    */
   public function create (Blueprint $Blueprint, bool $exists = false): Query
   {
      if ($Blueprint->columns === [] && $Blueprint->references === []) {
         throw new InvalidArgumentException('CREATE TABLE requires at least one column or constraint.');
      }

      $definitions = [];
      $constraints = [];

      foreach ($Blueprint->columns as $Column) {
         $definitions[] = $this->define($Column);

         // ? MySQL parses a column-level REFERENCES and ignores it, with no
         //   error and no warning: only the table-level constraint creates a
         //   foreign key. An inline reference is compiled as one.
         if ($Column->Reference !== null && $this->cover($Blueprint, $Column->Reference) === false) {
            $constraints[] = $this->reference($Column->Reference);
         }
      }

      foreach ($Blueprint->references as $Reference) {
         $constraints[] = $this->reference($Reference);
      }

      $definitions = [...$definitions, ...$constraints];

      $clause = $exists ? 'IF NOT EXISTS ' : '';
      $table = $this->quote($Blueprint->table);
      $definition = implode(', ', $definitions);

      return new Query("CREATE TABLE {$clause}{$table} ({$definition})");
   }

   /**
    * Compile ALTER TABLE.
    */
   public function alter (Blueprint $Blueprint): Query
   {
      $actions = [];

      foreach ($Blueprint->columns as $Column) {
         $definition = $this->define($Column);
         $actions[] = "ADD COLUMN {$definition}";

         // ? The same column-level REFERENCES MySQL ignores: the added
         //   column's foreign key follows it as its own table-level action.
         if ($Column->Reference !== null && $this->cover($Blueprint, $Column->Reference) === false) {
            $this->guard(Capabilities::AddConstraint);
            $reference = $this->reference($Column->Reference);
            $actions[] = "ADD {$reference}";
         }
      }

      foreach ($Blueprint->changes as $Change) {
         if ($Change->expression !== null) {
            $this->guard(Capabilities::AlterColumnUsing);
         }

         // ? The capability is about a standalone nullability action, which
         //   MySQL has none of. Inside a MODIFY the whole definition is
         //   restated, so the nullability rides along and needs no such action —
         //   guarding it there would refuse the one statement that is correct.
         if ($Change->nullable !== null && $Change->typed === false) {
            $this->guard(Capabilities::AlterColumnNullability);
         }

         if ($Change->defaulted || $Change->dropped) {
            $this->guard(Capabilities::AlterColumnDefault);
         }

         $name = $this->quote($Change->name);

         if ($Change->typed) {
            $this->guard(Capabilities::AlterColumnType);

            // ? MODIFY COLUMN takes a whole column definition, and every
            //   attribute the statement leaves out reverts to its default with
            //   no warning — the column's NOT NULL, DEFAULT, AUTO_INCREMENT,
            //   COMMENT and COLLATE all go. A change that names only a type
            //   cannot be compiled without destroying them, and a compiler
            //   never saw them to restate: refuse rather than emit the loss.
            if ($Change->nullable === null) {
               throw new InvalidArgumentException(
                  "MySQL cannot retype the column \"{$Change->name}\" on its own: "
                  . 'MODIFY COLUMN restates the whole definition, so state on the change '
                  . 'everything the column must keep: nullability, default, and generate() '
                  . 'for an AUTO_INCREMENT key. A COMMENT or COLLATE is not part of a '
                  . 'blueprint and needs a raw statement.'
               );
            }

            // ? MySQL forbids a literal DEFAULT on these, whatever the rest of
            //   the definition says. Emitting one compiles here and dies on the
            //   server with 1101 — the unconditional guard used to make the
            //   pairing unreachable, so opening it means gating it.
            if (
               $Change->defaulted
               && $Change->default !== null
               && $Change->default instanceof Expression === false
               && (
                  $Change->Type === Types::Text
                  || $Change->Type === Types::Json
                  || $Change->Type === Types::JsonB
               )
            ) {
               throw new InvalidArgumentException(
                  "MySQL cannot give the column \"{$Change->name}\" a literal default: "
                  . 'BLOB, TEXT and JSON columns take one only as an expression, '
                  . 'as in DEFAULT (JSON_OBJECT()).'
               );
            }

            // ? An identity supplies the value itself, so a default contradicts
            //   it — the server answers 1067 whichever order the clauses take.
            if ($Change->generated && $Change->defaulted) {
               throw new InvalidArgumentException(
                  "MySQL cannot give the generated column \"{$Change->name}\" a default: "
                  . 'an AUTO_INCREMENT column supplies its own values.'
               );
            }

            // ? An identity is never nullable — MySQL makes the column NOT NULL
            //   whatever the statement says, so honouring a stated `true` here
            //   would mean landing the opposite of what was asked, silently.
            if ($Change->generated && $Change->nullable === true) {
               throw new InvalidArgumentException(
                  "MySQL cannot make the column \"{$Change->name}\" both AUTO_INCREMENT and "
                  . 'nullable: a generated column is always NOT NULL.'
               );
            }

            // ? And only the integer types carry one at all; everything else
            //   answers 1063. This is decidable from the type alone.
            if (
               $Change->generated
               && $Change->Type !== Types::Integer
               && $Change->Type !== Types::BigInteger
               && $Change->Type !== Types::Boolean
            ) {
               throw new InvalidArgumentException(
                  "MySQL cannot make the column \"{$Change->name}\" AUTO_INCREMENT as a "
                  . "{$Change->Type->name}: only the integer types carry one."
               );
            }

            // ? And a column cannot be NOT NULL and default to NULL at once —
            //   the server answers 1067 rather than picking one.
            if ($Change->nullable === false && $Change->defaulted && $Change->default === null) {
               throw new InvalidArgumentException(
                  "MySQL cannot make the column \"{$Change->name}\" NOT NULL while it "
                  . 'defaults to NULL.'
               );
            }

            $type = $this->cast($Change);
            $definition = "MODIFY COLUMN {$name} {$type}";

            if ($Change->nullable === false) {
               $definition .= ' NOT NULL';
            }

            if ($Change->generated) {
               $definition .= ' AUTO_INCREMENT';
            }

            // @ Carried by the MODIFY itself: a separate ALTER COLUMN beside it
            //   targets a column the MODIFY has already redefined, which MySQL
            //   rejects outright.
            if ($Change->defaulted) {
               $value = $this->escape($Change->default);
               $definition .= " DEFAULT {$value}";
            }

            $actions[] = $definition;

            continue;
         }

         if ($Change->dropped) {
            $actions[] = "ALTER COLUMN {$name} DROP DEFAULT";

            continue;
         }

         if ($Change->defaulted) {
            $value = $this->escape($Change->default);
            $actions[] = "ALTER COLUMN {$name} SET DEFAULT {$value}";
         }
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

      foreach ($Blueprint->references as $Reference) {
         $this->guard(Capabilities::AddConstraint);
         $reference = $this->reference($Reference);
         $actions[] = "ADD {$reference}";
      }

      if ($actions === []) {
         throw new InvalidArgumentException('ALTER TABLE requires at least one schema action.');
      }

      $table = $this->quote($Blueprint->table);
      $action = implode(', ', $actions);

      return new Query("ALTER TABLE {$table} {$action}");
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

      return new Query("RENAME TABLE {$from} TO {$to}");
   }

   /**
    * Compile CREATE INDEX.
    */
   public function index (Index $Index): Query
   {
      $unique = $Index->unique ? 'UNIQUE ' : '';
      $name = $this->quote($Index->name);
      $table = $this->quote($Index->table);
      $columns = [];

      foreach ($Index->columns as $column) {
         $columns[] = $this->quote($column);
      }
      $columns = implode(', ', $columns);

      return new Query("CREATE {$unique}INDEX {$name} ON {$table} ({$columns})");
   }

   /**
    * Compile MySQL advisory lock acquisition.
    *
    * GET_LOCK names are session-scoped strings capped at 64 characters —
    * the integer key is namespaced under a `bootgly_` prefix.
    */
   public function lock (int $key): Query
   {
      $marker = $this->Dialect->mark(1);

      return new Query("SELECT GET_LOCK({$marker}, 0) AS `locked`", ["bootgly_{$key}"]);
   }

   /**
    * Compile MySQL advisory lock release.
    */
   public function unlock (int $key): Query
   {
      $marker = $this->Dialect->mark(1);

      return new Query("SELECT RELEASE_LOCK({$marker}) AS `unlocked`", ["bootgly_{$key}"]);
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
      $name = $this->quote($Name);
      $table = $this->quote($Table);

      return new Query("DROP INDEX {$name} ON {$table}");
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
      $this->guard(Capabilities::DropConstraint);

      $table = $this->quote($Table);
      $name = $this->quote($Name);

      return new Query("ALTER TABLE {$table} DROP FOREIGN KEY {$name}");
   }

   /**
    * Compile one column definition.
    */
   private function define (Column $Column): string
   {
      $segments = [
         $this->quote($Column->name),
         $this->cast($Column),
      ];

      if ($Column->nullable === false) {
         $segments[] = 'NOT NULL';
      }

      if ($Column->generated) {
         $segments[] = 'AUTO_INCREMENT';
      }

      if ($Column->defaulted) {
         $default = $this->escape($Column->default);
         $segments[] = "DEFAULT {$default}";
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

      return implode(' ', $segments);
   }

   /**
    * Check whether a table-level reference already declares an inline one.
    *
    * Both forms name a foreign key `<table>_<column>_<target>_fk`, and MySQL
    * keeps one namespace of foreign key names per database: compiling both
    * would fail the statement with 1826. Only a reference to the same target
    * under the same name, whose rules the inline one does not contradict or
    * add to, is covered — any other clash stays the server's refusal, never a
    * foreign key or a rule dropped in silence.
    */
   private function cover (Blueprint $Blueprint, Reference $Inline): bool
   {
      foreach ($Blueprint->references as $Reference) {
         if (
            $Reference->name === $Inline->name
            && $Reference->source === $Inline->source
            && $Reference->table === $Inline->table
            && $Reference->column === $Inline->column
            && ($Inline->Delete === null || $Inline->Delete === $Reference->Delete)
            && ($Inline->Update === null || $Inline->Update === $Reference->Update)
         ) {
            return true;
         }
      }

      return false;
   }

   /**
    * Compile one column type.
    */
   private function cast (Column|Change $Column): string
   {
      if ($Column->Type === Types::Decimal) {
         // ? Bare DECIMAL in MySQL defaults to DECIMAL(10, 0), silently rounding
         //   fractional values to integers on CREATE and MODIFY COLUMN.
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
         return "DECIMAL({$Column->precision}, {$Column->scale})";
      }

      return match ($Column->Type) {
         Types::BigInteger => 'BIGINT',
         Types::Boolean => 'BOOLEAN',
         Types::Date => 'DATE',
         Types::Float => 'DOUBLE',
         Types::Integer => 'INT',
         Types::Json => 'JSON',
         Types::JsonB => 'JSON',
         Types::String => "VARCHAR({$Column->length})",
         Types::Text => 'LONGTEXT',
         Types::Time => 'TIME',
         Types::Timestamp => $this->datetime ? 'DATETIME' : 'TIMESTAMP',
         Types::Timestamptz => 'TIMESTAMP',
         Types::Uuid => 'CHAR(36)',
      };
   }

   /**
    * Compile one foreign key reference as a table-level constraint — the only
    * form MySQL enforces.
    */
   private function reference (Reference $Reference): string
   {
      $column = $this->quote($Reference->column);

      $segments = [
         'REFERENCES',
         $this->quote($Reference->table),
         "({$column})",
      ];

      if ($Reference->Delete !== null) {
         $action = $this->refer($Reference->Delete);
         $segments[] = "ON DELETE {$action}";
      }

      if ($Reference->Update !== null) {
         $action = $this->refer($Reference->Update);
         $segments[] = "ON UPDATE {$action}";
      }

      $target = implode(' ', $segments);
      $constraint = $this->quote($Reference->name);
      $name = "CONSTRAINT {$constraint} ";
      $source = $this->quote($Reference->source);

      return "{$name}FOREIGN KEY ({$source}) {$target}";
   }
}
