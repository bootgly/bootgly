<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Dialects;


use const PHP_INT_MAX;
use function array_key_first;
use function implode;
use function in_array;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;


/**
 * MySQL SQL dialect compiler hooks.
 */
class MySQL extends Dialect
{
   // @ Besides the standard text: backslash escapes in strings, names in
   //   backticks and `#` comments. `--` opens a comment only before a space,
   //   and the server runs the text of a `/*! … */` one.
   protected const string OPAQUE = <<<'REGEX'
   ' (?: [^'\\]++ | \\. | '' )*+ (?: ' | \z )
   | " (?: [^"\\]++ | \\. | "" )*+ (?: " | \z )
   | `[^`]*+ (?: `` [^`]*+ )*+ (?: ` | \z )
   | --(?= [\x00-\x20\x7F] | \z ) [^\n]*+
   | \# [^\n]*+
   | /\*(?!M?!) [^*]*+ (?: \*+(?!/) [^*]*+ )*+ (?: \*/ | \z )
   REGEX;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Check if MySQL supports one feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         Capabilities::ConflictCondition,
         Capabilities::ConflictConstraint,
         Capabilities::DistinctOn,
         Capabilities::FullJoin,
         Capabilities::KeyLock,
         Capabilities::Output,
         Capabilities::Target => false,
         // @ `HAVING` sees no column that is not selected or grouped: the alias is
         //   the one name of a computed column there.
         Capabilities::Alias,
         Capabilities::Lock,
         Capabilities::Untargeted,
         Capabilities::Upsert => true,
      };
   }

   /**
    * Compile one MySQL null-safe distinct comparison predicate (`<=>`).
    */
   public function differ (string $column, string $right, bool $not = false): string
   {
      // :
      return $not ? "{$column} <=> {$right}" : "NOT ({$column} <=> {$right})";
   }

   /**
    * Quote one MySQL identifier name.
    */
   public function quote (string $name): string
   {
      return $this->segment($name, '`', '`', '``');
   }

   /**
    * Mark one MySQL positional parameter.
    */
   public function mark (int $position): string
   {
      return '?';
   }

   /**
    * MySQL anonymous placeholders do not require SQL text rebasing.
    */
   public function rebase (string $sql, int $offset): string
   {
      return $sql;
   }

   /**
    * Compile one MySQL ORDER BY expression.
    */
   public function order (string $column, Orders $Order, null|Nulls $Nulls = null): string
   {
      if ($Nulls === Nulls::First) {
         return "{$column} IS NOT NULL ASC, {$column} {$Order->value}";
      }

      if ($Nulls === Nulls::Last) {
         return "{$column} IS NULL ASC, {$column} {$Order->value}";
      }

      return "{$column} {$Order->value}";
   }

   /**
    * MySQL row slicing.
    */
   public function slice (null|int $limited, int $offset): string
   {
      // ?
      if ($limited === null && $offset === 0) {
         return '';
      }

      // ! MySQL's grammar has no offset-only form — a bare `OFFSET n` is a 1064
      //   syntax error — so the row count is mandatory. The manual's own idiom
      //   for "every row after n" is the unsigned BIGINT maximum; `LIMIT -1`,
      //   which SQLite reads as unlimited, is a syntax error here.
      $count = $limited ?? '18446744073709551615';

      // ?:
      if ($offset === 0) {
         return " LIMIT {$count}";
      }

      // :
      return " LIMIT {$count} OFFSET {$offset}";
   }

   /**
    * MySQL row slicing with bound values.
    *
    * @param array<int,mixed> $parameters
    */
   public function paginate (null|int $limited, null|int $offset, array &$parameters): string
   {
      // ?
      if ($limited === null && $offset === null) {
         return '';
      }

      // ! The mandatory row count, as in `slice()`. The unsigned maximum it
      //   writes there is no PHP integer; the signed one still outnumbers
      //   the rows of any table.
      $SQL = " LIMIT {$this->bind($limited ?? PHP_INT_MAX, $parameters)}";

      // :
      return $offset === null ? $SQL : "{$SQL} OFFSET {$this->bind($offset, $parameters)}";
   }

   /**
    * Compile one MySQL upsert limited to a list of updates.
    *
    * MySQL has no conflict target: a row refused by any unique key of the
    * table is the one updated, so a target, predicate, constraint or trailing
    * update condition is refused.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $targets
    * @param array<string,null|array{SQL:string,values:array<int,mixed>}> $updates
    * @param array<int,mixed> $parameters
    * @param null|array{SQL:string,values:array<int,mixed>} $condition
    */
   public function reconcile (
      array $assignments,
      array $targets,
      array $updates,
      null|string $predicate,
      array &$parameters,
      null|string $constraint = null,
      null|array $condition = null
   ): string
   {
      // ?
      if ($targets !== [] || $predicate !== null) {
         throw new InvalidArgumentException('MySQL has no conflict target: its upsert answers any unique key.');
      }

      if ($constraint !== null) {
         throw new InvalidArgumentException('MySQL does not support ON CONFLICT ON CONSTRAINT.');
      }

      if ($condition !== null) {
         throw new InvalidArgumentException('MySQL does not support DO UPDATE WHERE conditions.');
      }

      $sets = [];

      foreach ($updates as $column => $update) {
         $value = $update === null ? "VALUES({$column})" : $this->append($update, $parameters);
         $sets[] = "{$column} = {$value}";
      }

      // @ Nothing to update: a column set to itself changes no row, and unlike
      //   `INSERT IGNORE` it hides no other error.
      if ($sets === []) {
         $column = array_key_first($assignments);
         $sets[] = "{$column} = {$column}";
      }

      $list = implode(', ', $sets);

      // :
      return " ON DUPLICATE KEY UPDATE {$list}";
   }

   /**
    * Compile MySQL ON DUPLICATE KEY handling when configured.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $conflicts
    */
   public function upsert (array $assignments, array $conflicts): string
   {
      if ($conflicts === []) {
         return '';
      }

      $updates = [];

      foreach ($assignments as $column => $_) {
         if (in_array($column, $conflicts, true)) {
            continue;
         }

         $updates[] = "{$column} = VALUES({$column})";
      }

      if ($updates === []) {
         $column = array_key_first($assignments);

         if ($column === null) {
            return '';
         }

         $updates[] = "{$column} = {$column}";
      }

      $assignments = implode(', ', $updates);

      return " ON DUPLICATE KEY UPDATE {$assignments}";
   }

   /**
    * Compile one MySQL text matching predicate.
    *
    * Literal modes emit `ESCAPE '!'` so `!`, `%`, `_` and `\` match literally
    * under both default `sql_mode` and `NO_BACKSLASH_ESCAPES` / `ANSI`.
    * Case-insensitive modes omit `LOWER()` and rely on MySQL's default `_ci`
    * column collation so B-Tree indexes remain usable; on `_cs` or `_bin`
    * columns, `LIKE` stays case-sensitive unless matched with an explicit
    * `COLLATE` clause or lowercase expression.
    */
   public function match (string $column, string $placeholder, Matches $Match): string
   {
      return match ($Match) {
         Matches::Contains,
         Matches::ContainsInsensitive,
         Matches::EndsWith,
         Matches::EndsWithInsensitive,
         Matches::StartsWith,
         Matches::StartsWithInsensitive => "{$column} LIKE {$placeholder} ESCAPE '!'",
         Matches::Insensitive,
         Matches::Like => "{$column} LIKE {$placeholder}",
         Matches::Text => "MATCH ({$column}) AGAINST ({$placeholder} IN NATURAL LANGUAGE MODE)",
      };
   }

   /**
    * MySQL does not support the canonical RETURNING path used by this builder.
    *
    * @param array<int,string> $columns
    */
   public function output (string $sql, array $columns): string
   {
      if ($columns === []) {
         return $sql;
      }

      throw new InvalidArgumentException('SQL dialect does not support RETURNING output.');
   }
}
