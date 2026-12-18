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
use function preg_replace_callback;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;


/**
 * PostgreSQL SQL dialect compiler hooks.
 */
class PostgreSQL extends Dialect
{
   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   // ...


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
      $rebased = preg_replace_callback(
         '/\$(\d+)/',
         fn (array $matches): string => $this->mark($offset + (int) $matches[1]),
         $sql
      );

      if ($rebased === null) {
         throw new InvalidArgumentException('SQL subquery placeholders could not be rewritten.');
      }

      return $rebased;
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
