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
use function explode;
use function implode;
use function preg_replace;
use function str_contains;
use function strtolower;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Change;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Check;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Column;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Key;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Reference;
use Bootgly\ADI\Databases\SQL\Schema\Dialect;


/**
 * Shared private DDL compiler helpers for the built-in schema dialects.
 *
 * Kept out of `Schema\Dialect` so application dialects extending `Dialect`
 * never collide with internal helper method names or visibility.
 *
 * @phpstan-require-extends Dialect
 */
trait Compilable
{
   /**
    * Validate cross-engine blueprint invariants before compilation.
    */
   private function verify (Blueprint $Blueprint, bool $creating = false, bool $insensitive = false): void
   {
      if ($creating) {
         if ($Blueprint->changes !== []) {
            throw new InvalidArgumentException('CREATE TABLE does not support change().');
         }

         if ($Blueprint->drops !== []) {
            throw new InvalidArgumentException('CREATE TABLE does not support remove().');
         }

         if ($Blueprint->renames !== []) {
            throw new InvalidArgumentException('CREATE TABLE does not support rename().');
         }

         if ($Blueprint->unconstrains !== []) {
            throw new InvalidArgumentException('CREATE TABLE does not support unconstrain().');
         }

         if ($Blueprint->columns === []) {
            throw new InvalidArgumentException('CREATE TABLE requires at least one column.');
         }
      }

      $columns = [];
      $inline = 0;

      foreach ($Blueprint->columns as $Column) {
         $key = $insensitive ? strtolower($Column->name) : $Column->name;
         $columns[$key] = $Column;

         if ($Column->primary) {
            $inline++;
         }
      }

      $table = 0;

      foreach ($Blueprint->Keys as $Key) {
         if ($Key->Type === Keys::Primary) {
            foreach ($Key->columns as $column) {
               $key = $insensitive ? strtolower($column) : $column;

               if (isset($columns[$key]) && $columns[$key]->nullable) {
                  throw new InvalidArgumentException(
                     "Primary key column \"{$column}\" cannot be nullable."
                  );
               }
            }

            $table++;
         }
      }

      if ($inline > 0 && $table > 0) {
         throw new InvalidArgumentException(
            'Table cannot declare both a column primary key and a table primary key.'
         );
      }

      if ($inline + $table > 1) {
         throw new InvalidArgumentException('Table cannot declare more than one primary key.');
      }
   }

   /**
    * Validate explicit length on fixed-width `Types::Char` columns.
    */
   private function measure (Column|Change $Column): int
   {
      if ($Column->limited === false) {
         throw new InvalidArgumentException(
            "Types::Char column \"{$Column->name}\" requires ->limit(length)."
         );
      }

      if ($Column->length <= 0) {
         throw new InvalidArgumentException(
            "Types::Char column \"{$Column->name}\" length ({$Column->length}) must be positive."
         );
      }

      return $Column->length;
   }

   /**
    * Check whether a table-level reference already declares an inline one.
    *
    * An unnamed inline reference folds into any table-level reference to the
    * same columns and target (even when the table-level reference carries an
    * explicit `name:`); an explicitly named inline reference folds only under
    * the same name so distinct named keys are never dropped in silence.
    *
    * @param null|Closure(Reference): string $Resolve
    */
   private function cover (Blueprint $Blueprint, Reference $Inline, null|Closure $Resolve = null): bool
   {
      $inlineTable = $Resolve !== null ? $Resolve($Inline) : $Inline->table;

      foreach ($Blueprint->references as $Reference) {
         $referenceTable = $Resolve !== null ? $Resolve($Reference) : $Reference->table;

         if (
            ($Inline->named === false || $Reference->name === $Inline->name)
            && $Reference->sources === $Inline->sources
            && $referenceTable === $inlineTable
            && $Reference->columns === $Inline->columns
            && ($Inline->Delete === null || $Inline->Delete === $Reference->Delete)
            && ($Inline->Update === null || $Inline->Update === $Reference->Update)
         ) {
            return true;
         }
      }

      return false;
   }

   /**
    * Compile one table-level primary or unique key constraint.
    */
   private function constrain (Key $Key): string
   {
      $columns = [];

      foreach ($Key->columns as $column) {
         $columns[] = $this->quote($column);
      }

      $columns = implode(', ', $columns);
      $clause = match ($Key->Type) {
         Keys::Primary => "PRIMARY KEY ({$columns})",
         Keys::Unique => "UNIQUE ({$columns})",
      };

      if ($Key->name !== null) {
         $constraint = $this->quote($Key->name);

         return "CONSTRAINT {$constraint} {$clause}";
      }

      return $clause;
   }

   /**
    * Compile one table-level CHECK constraint.
    */
   private function enforce (Check $Check): string
   {
      $expression = (string) $Check->expression;

      if ($Check->name !== null) {
         $constraint = $this->quote($Check->name);

         return "CONSTRAINT {$constraint} CHECK ({$expression})";
      }

      return "CHECK ({$expression})";
   }

   /**
    * Compile one foreign key reference (inline or table-level).
    *
    * On inline references (`$table === false`), write `CONSTRAINT <name>` only
    * when the caller explicitly passed `name:` so unnamed inline keys keep the
    * engine's default name (preserving v1.5 PostgreSQL `_fkey` migration replay).
    */
   private function reference (Reference $Reference, bool $table = true, null|string $targetTable = null): string
   {
      $columns = [];

      foreach ($Reference->columns as $column) {
         $columns[] = $this->quote($column);
      }

      $columns = implode(', ', $columns);
      $segments = [
         'REFERENCES',
         $this->quote($targetTable ?? $Reference->table),
         "({$columns})",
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

      if ($table === false) {
         return $Reference->named ? "CONSTRAINT {$constraint} {$target}" : $target;
      }

      $sources = [];

      foreach ($Reference->sources as $source) {
         $sources[] = $this->quote($source);
      }

      $sources = implode(', ', $sources);

      return "CONSTRAINT {$constraint} FOREIGN KEY ({$sources}) {$target}";
   }

   /**
    * Qualify one index name with the table schema when available.
    */
   private function qualify (BackedEnum|Stringable|string $Table, BackedEnum|Stringable|string $Name): string
   {
      $name = $this->normalize($Name);

      if (str_contains($name, '.')) {
         return $this->quote($name);
      }

      $table = $this->normalize($Table);

      if (str_contains($table, '.') === false) {
         return $this->quote($name);
      }

      $segments = explode('.', $table);
      array_pop($segments);
      $schema = implode('.', $segments);

      return $this->quote("{$schema}.{$name}");
   }

   /**
    * Compile one standard CREATE [UNIQUE] INDEX statement.
    */
   private function catalog (Index $Index, string $name, string $table): Query
   {
      if ($Index->where !== null) {
         $this->guard(Capabilities::PartialIndex);
      }

      $unique = $Index->unique ? 'UNIQUE ' : '';
      $columns = [];

      foreach ($Index->columns as $column) {
         $columns[] = $this->quote($column);
      }

      $columns = implode(', ', $columns);
      $where = $Index->where !== null ? " WHERE {$Index->where}" : '';

      return new Query("CREATE {$unique}INDEX {$name} ON {$table} ({$columns}){$where}");
   }

   /**
    * Compile one follow-up CREATE INDEX query via `index()`, adding
    * `IF NOT EXISTS` when requested without bypassing dialect overrides.
    */
   private function follow (Index $Index, bool $exists = false): Query
   {
      $Query = $this->index($Index);

      if ($exists === false) {
         return $Query;
      }

      $gap = '(?:\s++|--[^\r\n]*+(?:\r\n|\r|\n)|(?&comment))';
      $SQL = (string) preg_replace(
         "/(?(DEFINE)(?<comment>\/\*(?:[^\/\*]++|\/(?!\*)|\*(?!\/)|(?&comment))*+\*\/))^{$gap}*+CREATE{$gap}++(?:UNIQUE{$gap}++)?+INDEX{$gap}++(?:CONCURRENTLY{$gap}++)?+(?!IF{$gap}++NOT{$gap}++EXISTS\\b)/i",
         '$0IF NOT EXISTS ',
         $Query->SQL,
         1
      );

      return $SQL === $Query->SQL
         ? $Query
         : new Query(
            $SQL,
            $Query->parameters,
            $Query->reading,
            Followers: $Query->Followers
         );
   }
}
