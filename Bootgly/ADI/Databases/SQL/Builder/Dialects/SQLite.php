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


use function implode;
use function str_contains;
use function substr;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;


/**
 * SQLite SQL dialect compiler hooks.
 */
class SQLite extends Dialect
{
   // @ Besides the standard text: names in backticks and in brackets.
   protected const string OPAQUE = <<<'REGEX'
   '[^']*+ (?: '' [^']*+ )*+ (?: ' | \z )
   | "[^"]*+ (?: "" [^"]*+ )*+ (?: " | \z )
   | `[^`]*+ (?: `` [^`]*+ )*+ (?: ` | \z )
   | \[ [^\]]*+ (?: \] | \z )
   | --[^\n]*+
   | /\* [^*]*+ (?: \*+(?!/) [^*]*+ )*+ (?: \*/ | \z )
   REGEX;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Check if SQLite supports one feature capability.
    *
    * `RETURNING` stays disabled even on libsqlite ≥ 3.35: the `sqlite3`
    * extension steps such statements twice (an internal step + reset happens
    * inside `SQLite3::query()`/`SQLite3Stmt::execute()` before the fetch),
    * which would duplicate every write. Generated keys arrive through
    * `Result->inserted` instead.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         // @ It takes the alias, but a column of the same name comes first.
         Capabilities::Alias,
         Capabilities::ConflictConstraint,
         Capabilities::DistinctOn,
         Capabilities::KeyLock,
         Capabilities::Lock,
         Capabilities::Output => false,
         Capabilities::ConflictCondition,
         Capabilities::FullJoin,
         Capabilities::Target,
         Capabilities::Untargeted,
         Capabilities::Upsert => true,
      };
   }

   /**
    * Quote one SQLite identifier name.
    */
   public function quote (string $name): string
   {
      return $this->segment($name, '"', '"', '""');
   }

   /**
    * Mark one SQLite positional parameter.
    */
   public function mark (int $position): string
   {
      return "?{$position}";
   }

   /**
    * Rebase SQLite numbered placeholders in one compiled subquery.
    */
   public function rebase (string $sql, int $offset): string
   {
      // ?: No mark in it, or nothing before it to count
      if (str_contains($sql, '?') === false || ($offset === 0 && $this->mark(1) === '?1')) {
         return $sql;
      }

      // :
      return $this->scan(
         $sql,
         '\?\d++',
         fn (string $mark): string => $this->mark($offset + (int) substr($mark, 1))
      );
   }

   /**
    * Compile one SQLite ORDER BY expression.
    */
   public function order (string $column, Orders $Order, null|Nulls $Nulls = null): string
   {
      $nulls = $Nulls === null ? '' : " {$Nulls->value}";

      return "{$column} {$Order->value}{$nulls}";
   }

   /**
    * SQLite row slicing.
    */
   public function slice (null|int $limited, int $offset): string
   {
      // ?
      if ($limited === null && $offset === 0) {
         return '';
      }

      // ! SQLite admits only `LIMIT expr [OFFSET expr]`, so the row count is
      //   mandatory here too. It reads a negative one as unlimited and rejects
      //   MySQL's unsigned maximum outright, so the two sentinels cannot be
      //   shared.
      $count = $limited ?? -1;

      // ?:
      if ($offset === 0) {
         return " LIMIT {$count}";
      }

      // :
      return " LIMIT {$count} OFFSET {$offset}";
   }

   /**
    * SQLite row slicing with a bound offset.
    *
    * The row count stays in the text: recent versions of SQLite plan with the
    * value of a bound one, and compile the statement again on each execution.
    * A bound offset does not do that.
    *
    * @param array<int,mixed> $parameters
    */
   public function paginate (null|int $limited, null|int $offset, array &$parameters): string
   {
      // ?
      if ($limited === null && $offset === null) {
         return '';
      }

      // ! The mandatory row count, as in `slice()`: negative is unlimited.
      $count = $limited ?? -1;
      $SQL = " LIMIT {$count}";

      // :
      return $offset === null ? $SQL : "{$SQL} OFFSET {$this->bind($offset, $parameters)}";
   }

   /**
    * Compile SQLite ON CONFLICT handling when configured.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $conflicts
    */
   public function upsert (array $assignments, array $conflicts): string
   {
      return $this->resolve($assignments, $conflicts);
   }

   /**
    * Compile one SQLite text matching predicate.
    *
    * Literal modes emit `ESCAPE '!'` so `!`, `%`, `_` and `\` match literally
    * on SQLite (which has no default `LIKE` escape character). Case-insensitive
    * literal modes use `LOWER(...) LIKE LOWER(...) ESCAPE '!'` so matching
    * stays case-insensitive even when `PRAGMA case_sensitive_like = ON` is
    * enabled (where SQLite ignores `COLLATE NOCASE` on `LIKE`).
    */
   public function match (string $column, string $placeholder, Matches $Match): string
   {
      return match ($Match) {
         Matches::Contains,
         Matches::EndsWith,
         Matches::StartsWith => "{$column} LIKE {$placeholder} ESCAPE '!'",
         Matches::ContainsInsensitive,
         Matches::EndsWithInsensitive,
         Matches::StartsWithInsensitive => "LOWER({$column}) LIKE LOWER({$placeholder}) ESCAPE '!'",
         Matches::Insensitive => "{$column} LIKE {$placeholder} COLLATE NOCASE",
         Matches::Like => "{$column} LIKE {$placeholder}",
         Matches::Text => "{$column} MATCH {$placeholder}",
      };
   }

   /**
    * Append SQLite RETURNING columns.
    *
    * @param array<int,string> $columns
    */
   public function output (string $sql, array $columns): string
   {
      if ($columns === []) {
         return $sql;
      }

      $output = implode(', ', $columns);

      return "{$sql} RETURNING {$output}";
   }
}
