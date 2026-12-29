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


use function array_values;
use function implode;
use function str_contains;
use function substr;
use Closure;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;


/**
 * PostgreSQL SQL dialect compiler hooks.
 */
class PostgreSQL extends Dialect
{
   // @ Besides the standard text: `E'…'` strings with backslash escapes, which
   //   go on after a line break, nested comments, dollar quotes, and names,
   //   which may hold a `$`. A carriage return also ends a `--` comment.
   protected const string OPAQUE = <<<'REGEX'
   [eE]' (?: [^'\\]++ | \\. | '' | ' (?: [\x20\t\f\x0B]++ | --[^\n\r]*+ | (?&comment) )*+ [\n\r] (?: \s++ | --[^\n\r]*+ | (?&comment) )*+ ' )*+ (?: ' | \z )
   | '[^']*+ (?: '' [^']*+ )*+ (?: ' | \z )
   | "[^"]*+ (?: "" [^"]*+ )*+ (?: " | \z )
   | --[^\n\r]*+
   | (?<comment> /\* (?: [^*/]++ | \*+(?!/) | /(?!\*) | (?&comment) )*+ (?: \*/ | \z ) )
   | \$ (?<tag> (?: [A-Za-z_\x80-\xFF][A-Za-z0-9_\x80-\xFF]*+ )?+ ) \$ (?: [^$]++ | \$(?!\k<tag>\$) )*+ (?: \$\k<tag>\$ | \z )
   | [A-Za-z_\x80-\xFF][A-Za-z0-9_$\x80-\xFF]*+
   REGEX;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Check if PostgreSQL supports one feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return match ($Capability) {
         // @ `HAVING` never sees an alias.
         Capabilities::Alias,
         Capabilities::Untargeted => false,
         Capabilities::ConflictCondition,
         Capabilities::ConflictConstraint,
         Capabilities::DistinctOn,
         Capabilities::FullJoin,
         Capabilities::KeyLock,
         Capabilities::Lock,
         Capabilities::Output,
         Capabilities::Target,
         Capabilities::Upsert => true,
      };
   }

   /**
    * Compile one PostgreSQL array membership predicate (`= ANY($n)`).
    *
    * Binds the entire list (including an empty array as `{}`) as one array
    * parameter so every list size shares a single prepared statement and plan.
    * Under SQL three-valued logic, `NULL = ANY('{}')` evaluates to `FALSE`
    * (so `NOT (col = ANY('{}'))` matches `NULL` rows too, matching `1 = 1`),
    * while `NOT (NULL = ANY('{a}'))` evaluates to `NULL` (matching `NOT IN`).
    *
    * @param string|Closure():string $column
    * @param array<array-key,mixed> $values
    * @param array<int,mixed> $parameters
    */
   public function contain (string|Closure $column, array $values, array &$parameters, bool $not = false): string
   {
      $left = $column instanceof Closure ? $column() : $column;
      $placeholder = $this->bind(array_values($values), $parameters);

      // :
      return $not
         ? "NOT ({$left} = ANY({$placeholder}))"
         : "{$left} = ANY({$placeholder})";
   }

   /**
    * Quote one PostgreSQL identifier name.
    */
   public function quote (string $name): string
   {
      return $this->segment($name, '"', '"', '""');
   }

   /**
    * Mark one PostgreSQL positional parameter.
    */
   public function mark (int $position): string
   {
      return "\${$position}";
   }

   /**
    * Rebase PostgreSQL positional placeholders in one compiled subquery.
    */
   public function rebase (string $sql, int $offset): string
   {
      // ?: No mark in it, or nothing before it to count
      if (str_contains($sql, '$') === false || ($offset === 0 && $this->mark(1) === '$1')) {
         return $sql;
      }

      // :
      return $this->scan(
         $sql,
         '\$\d++',
         fn (string $mark): string => $this->mark($offset + (int) substr($mark, 1))
      );
   }

   /**
    * Compile one PostgreSQL ORDER BY expression.
    */
   public function order (string $column, Orders $Order, null|Nulls $Nulls = null): string
   {
      $nulls = $Nulls === null ? '' : " {$Nulls->value}";

      return "{$column} {$Order->value}{$nulls}";
   }

   /**
    * PostgreSQL row slicing.
    */
   public function slice (null|int $limited, int $offset): string
   {
      $SQL = '';

      if ($limited !== null) {
         $SQL = " LIMIT {$limited}";
      }

      // @ PostgreSQL is the one dialect whose grammar takes OFFSET on its own,
      //   so the offset-only form needs no row count to stand in for.
      if ($offset > 0) {
         $SQL = "{$SQL} OFFSET {$offset}";
      }

      // :
      return $SQL;
   }

   /**
    * PostgreSQL row slicing with a bound offset.
    *
    * The row count stays in the text. The plan of a statement is chosen once
    * for every value after its fifth execution, and with an unknown count the
    * planner supposes a tenth of the rows: it then walks the index of the
    * `ORDER BY` where the one of the filter answers, or plans each time.
    *
    * @param array<int,mixed> $parameters
    */
   public function paginate (null|int $limited, null|int $offset, array &$parameters): string
   {
      $SQL = $limited === null ? '' : " LIMIT {$limited}";

      // :
      return $offset === null ? $SQL : "{$SQL} OFFSET {$this->bind($offset, $parameters)}";
   }

   /**
    * Compile PostgreSQL ON CONFLICT handling when configured.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $conflicts
    */
   public function upsert (array $assignments, array $conflicts): string
   {
      return $this->resolve($assignments, $conflicts);
   }

   /**
    * Compile one PostgreSQL text matching predicate.
    *
    * Literal modes emit `ESCAPE '!'` so `!`, `%`, `_` and `\` match literally
    * under both `standard_conforming_strings = on` and `off`.
    */
   public function match (string $column, string $placeholder, Matches $Match): string
   {
      return match ($Match) {
         Matches::Contains,
         Matches::EndsWith,
         Matches::StartsWith => "{$column} LIKE {$placeholder} ESCAPE '!'",
         Matches::ContainsInsensitive,
         Matches::EndsWithInsensitive,
         Matches::StartsWithInsensitive => "{$column} ILIKE {$placeholder} ESCAPE '!'",
         Matches::Insensitive => "{$column} ILIKE {$placeholder}",
         Matches::Like => "{$column} LIKE {$placeholder}",
         Matches::Text => "to_tsvector('simple', {$column}) @@ plainto_tsquery('simple', {$placeholder})",
      };
   }

   /**
    * Append PostgreSQL RETURNING columns.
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
