<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder;


use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function is_scalar;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Junctions;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;


/**
 * SQL builder predicate composition helpers.
 *
 * @phpstan-type Predicate array{column:string|Expression,operator:null|Operators|Matches,value:mixed,junction:Junctions}
 * @phpstan-type PredicateExists array{exists:object,not:bool,junction:Junctions}
 * @phpstan-type PredicateGroup array{filters:array<int,array<string,mixed>>,junction:Junctions}
 */
trait Predicateable
{
   /**
    * Bind one parameter value.
    *
    * @param array<int,mixed> $parameters
    */
   abstract private function bind (array &$parameters, mixed $value): string;

   /**
    * Embed and merge one subquery.
    *
    * @param array<int,mixed> $parameters
    */
   abstract private function embed (self|Query $Embedded, array &$parameters): string;

   /**
    * Write one expression, binding its values.
    *
    * @param array<int,mixed> $parameters
    */
   abstract private function express (Expression $Expression, array &$parameters): string;

   /**
    * Quote one enum or object identifier.
    */
   abstract private function identify (BackedEnum|Stringable $Identifier, bool $naming = false): string;

   /**
    * Name the alias of one selected expression with bound values.
    */
   abstract private function name (Expression $Expression): null|string;

   /**
    * Spawn one nested builder.
    */
   abstract private function spawn (): self;

   /**
    * Render one aliased identifier reference when present.
    */
   abstract private function target (string $identifier, bool $exact = true): string;

   /**
    * Join all filters into one SQL predicate.
    *
    * `$joining` is for an `ON` group, where an identifier value is a column,
    * and `$aliasing` for a `HAVING` that names selected columns by alias.
    *
    * @param array<int,Predicate|PredicateExists|PredicateGroup> $Predicates
    * @param array<int,mixed> $parameters
    */
   private function combine (array $Predicates, array &$parameters, bool $joining = false, bool $aliasing = false): string
   {
      $filters = [];

      foreach ($Predicates as $index => $Filter) {
         $prefix = $index > 0 ? "{$Filter['junction']->value} " : '';

         if (isset($Filter['filters'])) {
            /** @var array<int,Predicate|PredicateExists|PredicateGroup> $nested */
            $nested = $Filter['filters'];
            $group = $this->combine($nested, $parameters, $joining, $aliasing);

            if ($group === '') {
               continue;
            }

            $filters[] = "{$prefix}({$group})";

            continue;
         }

         if (isset($Filter['exists'])) {
            $Embedded = $Filter['exists'];

            if ($Embedded instanceof self || $Embedded instanceof Query) {
               $query = $this->embed($Embedded, $parameters);
               $verb = $Filter['not'] ? 'NOT EXISTS' : 'EXISTS';
               $filters[] = "{$prefix}{$verb} ({$query})";
            }

            continue;
         }

         $filters[] = "{$prefix}{$this->compare($Filter, $parameters, $joining, $aliasing)}";
      }

      return implode(' ', $filters);
   }

   /**
    * Compile one filter comparison.
    *
    * @param array{column:string|Expression,operator:null|Operators|Matches,value:mixed,junction:Junctions} $Filter
    * @param array<int,mixed> $parameters
    */
   private function compare (array $Filter, array &$parameters, bool $joining = false, bool $aliasing = false): string
   {
      $Column = $Filter['column'];
      $Operator = $Filter['operator'];
      $value = $Filter['value'];

      if ($Operator === Operators::Any || $Operator === Operators::NotAny) {
         if (is_array($value) === false) {
            throw new InvalidArgumentException("SQL {$Operator->value} filter requires an array value.");
         }

         if ($Column instanceof Expression) {
            $called = false;
            // @ Defer bound Expression expansion so dialects that fold `[]` to
            //   `1 = 0` / `1 = 1` never leak orphan left-hand parameters.
            $left = function () use ($Column, &$parameters, $aliasing, &$called): string {
               $called = true;

               return ($aliasing ? $this->name($Column) : null) ?? $this->express($Column, $parameters);
            };
            $compiled = $this->Dialect->contain($left, $value, $parameters, $Operator === Operators::NotAny);

            // ? Validate bound LHS Expression marks even when folded to `1 = 0` / `1 = 1`,
            //   without mutating `$parameters`, `$this->expressed` or `$this->embedded`.
            if ($called === false && $Column->values !== []) {
               $discard = [];
               $this->Dialect->express($Column->SQL, $Column->values, $discard);
            }

            return $compiled;
         }

         $left = $aliasing || $this->tableAliases !== [] ? $this->target($Column, exact: $aliasing) : $Column;

         return $this->Dialect->contain($left, $value, $parameters, $Operator === Operators::NotAny);
      }

      if ($Column instanceof Expression) {
         $column = ($aliasing ? $this->name($Column) : null) ?? $this->express($Column, $parameters);
      }
      else {
         $column = $aliasing || $this->tableAliases !== [] ? $this->target($Column, exact: $aliasing) : $Column;
      }

      // ?: A whole condition — on its own, whatever its text joins
      if ($Operator === null) {
         return "({$column})";
      }

      if ($Operator instanceof Matches) {
         $placeholder = $this->bind($parameters, $value);

         return $this->Dialect->match($column, $placeholder, $Operator);
      }

      if ($Operator === Operators::Distinct || $Operator === Operators::NotDistinct) {
         if ($value instanceof self || $value instanceof Query) {
            $right = "({$this->embed($value, $parameters)})";
         }
         else {
            $right = is_object($value)
               ? $this->relate($value, $parameters, $joining)
               : $this->Dialect->bind($value, $parameters);
         }

         return $this->Dialect->differ($column, $right, $Operator === Operators::NotDistinct);
      }

      // ?: The common one: `validate()` leaves a single value to comparisons only
      if ($value !== null && is_array($value) === false && is_object($value) === false) {
         return "{$column} {$Operator->value} {$this->Dialect->bind($value, $parameters)}";
      }

      if ($Operator === Operators::Between || $Operator === Operators::NotBetween) {
         if (is_array($value) === false || count($value) !== 2) {
            throw new InvalidArgumentException("SQL {$Operator->value} filter requires exactly two values.");
         }

         $values = array_values($value);
         $start = is_object($values[0])
            ? $this->relate($values[0], $parameters, $joining)
            : $this->Dialect->bind($values[0], $parameters);
         $end = is_object($values[1])
            ? $this->relate($values[1], $parameters, $joining)
            : $this->Dialect->bind($values[1], $parameters);

         return "{$column} {$Operator->value} {$start} AND {$end}";
      }

      if ($Operator === Operators::In || $Operator === Operators::NotIn) {
         if ($value instanceof self || $value instanceof Query) {
            $query = $this->embed($value, $parameters);

            return "{$column} {$Operator->value} ({$query})";
         }

         if (is_array($value) === false || $value === []) {
            throw new InvalidArgumentException("SQL {$Operator->value} filter requires a non-empty array value.");
         }

         $placeholders = [];

         foreach ($value as $item) {
            $placeholders[] = is_object($item)
               ? $this->relate($item, $parameters, $joining)
               : $this->Dialect->bind($item, $parameters);
         }

         $values = implode(', ', $placeholders);

         return "{$column} {$Operator->value} ({$values})";
      }

      if (
         $Operator === Operators::IsFalse
         || $Operator === Operators::IsNotNull
         || $Operator === Operators::IsNull
         || $Operator === Operators::IsTrue
      ) {
         return "{$column} {$Operator->value}";
      }

      // @ Only an object can be a column or an expression.
      $placeholder = is_object($value)
         ? $this->relate($value, $parameters, $joining)
         : $this->Dialect->bind($value, $parameters);

      return "{$column} {$Operator->value} {$placeholder}";
   }

   /**
    * Write one predicate value: a column in an `ON` group, bound anywhere else.
    *
    * @param array<int,mixed> $parameters
    */
   private function relate (mixed $value, array &$parameters, bool $joining): string
   {
      if ($joining && ($value instanceof BackedEnum || $value instanceof Identifier)) {
         return $this->target($this->identify($value), exact: false);
      }

      return $this->bind($parameters, $value);
   }

   /**
    * Keep the column of one predicate: an expression with bound values stays
    * an object, since a group's predicates outlive the builder that made them.
    */
   private function reserve (BackedEnum|Stringable $Column): string|Expression
   {
      return $Column instanceof Expression && $Column->values !== []
         ? $Column
         : $this->identify($Column);
   }

   /**
    * Build one predicate from the arguments of `filter()` or `having()`.
    *
    * @return Predicate
    */
   private function qualify (BackedEnum|Stringable $Column, null|Operators $Operator, mixed $value, Junctions $Junction): array
   {
      if ($Operator !== null) {
         $this->validate($Operator, $value);
      }
      else if ($Column instanceof Expression === false) {
         throw new InvalidArgumentException('SQL filter requires an operator: only an Expression can be a whole condition.');
      }
      else if ($value !== null) {
         throw new InvalidArgumentException('SQL whole condition takes no value: bind it in the Expression.');
      }

      if ($value instanceof self) {
         $this->nested = true;
      }

      // :
      return [
         'column' => $Column instanceof Expression ? $this->reserve($Column) : $this->identify($Column),
         'operator' => $Operator,
         'value' => $value,
         'junction' => $Junction,
      ];
   }

   /**
    * Build one nested filter group.
    *
    * @return PredicateGroup
    */
   private function scope (Closure $Scope, Junctions $Junction): array
   {
      $Group = $this->spawn();
      $Scope($Group);

      if ($Group->filters === []) {
         throw new InvalidArgumentException('SQL nested filter requires at least one filter.');
      }

      // ? Only predicates leave the group: anything else would be dropped.
      foreach ($Group->actions as $action) {
         if (in_array($action['method'], ['exist', 'filter', 'match', 'nest'], true) === false) {
            throw new InvalidArgumentException("SQL group accepts only exist(), filter(), match() and nest(), not {$action['method']}().");
         }
      }

      $this->nested = $this->nested || $Group->nested;

      if ($Group->raws !== []) {
         $this->raws = [...$this->raws, ...$Group->raws];
      }

      return [
         'filters' => $Group->filters,
         'junction' => $Junction,
      ];
   }

   /**
    * Validate one filter value as early as possible.
    */
   private function validate (Operators $Operator, mixed $value): void
   {
      // ?: A comparison takes any value but a subquery, and a test takes none
      if (is_object($value) === false && is_array($value) === false) {
         $comparing = match ($Operator) {
            Operators::Distinct,
            Operators::Equal,
            Operators::Greater,
            Operators::GreaterOrEqual,
            Operators::Less,
            Operators::LessOrEqual,
            Operators::NotDistinct,
            Operators::Unequal => true,
            Operators::IsFalse,
            Operators::IsNotNull,
            Operators::IsNull,
            Operators::IsTrue => $value === null,
            default => false,
         };

         if ($comparing) {
            return;
         }
      }

      $matching = $Operator === Operators::Any || $Operator === Operators::NotAny;

      if ($matching) {
         if (is_array($value) === false) {
            throw new InvalidArgumentException("SQL {$Operator->value} filter requires an array value.");
         }

         foreach ($value as $item) {
            if ($item !== null && is_scalar($item) === false) {
               throw new InvalidArgumentException("SQL {$Operator->value} filter accepts only scalar or null elements.");
            }
         }

         // ? `NOT (x = ANY(ARRAY[…, NULL]))` is never true: no row and no error.
         if ($Operator === Operators::NotAny && in_array(null, $value, true)) {
            throw new InvalidArgumentException('SQL NOT ANY filter cannot hold null: no row would ever match.');
         }

         return;
      }

      $listing = $Operator === Operators::In || $Operator === Operators::NotIn;
      $ranging = $Operator === Operators::Between || $Operator === Operators::NotBetween;
      $distincting = $Operator === Operators::Distinct || $Operator === Operators::NotDistinct;

      if ($value instanceof self || $value instanceof Query) {
         if ($listing || $distincting) {
            return;
         }

         throw new InvalidArgumentException('SQL subquery requires Operators::In, Operators::NotIn, Operators::Distinct or Operators::NotDistinct.');
      }

      if ($ranging && (is_array($value) === false || count($value) !== 2)) {
         throw new InvalidArgumentException("SQL {$Operator->value} filter requires exactly two values.");
      }

      if ($listing && (is_array($value) === false || $value === [])) {
         throw new InvalidArgumentException("SQL {$Operator->value} filter requires a non-empty array value.");
      }

      if (is_array($value) && ($listing || $ranging)) {
         foreach ($value as $item) {
            if (is_object($item) && ($item instanceof self || $item instanceof Query)) {
               throw new InvalidArgumentException("SQL {$Operator->value} filter cannot hold a subquery in its list.");
            }
         }

         // ? `x NOT IN (…, NULL)` is never true: no row and no error.
         if ($Operator === Operators::NotIn && in_array(null, $value, true)) {
            throw new InvalidArgumentException('SQL NOT IN filter cannot hold null: no row would ever match.');
         }
      }

      if (
         (
            $Operator === Operators::IsFalse
            || $Operator === Operators::IsNotNull
            || $Operator === Operators::IsNull
            || $Operator === Operators::IsTrue
         )
         && $value !== null
      ) {
         throw new InvalidArgumentException('SQL literal filters do not accept values.');
      }
   }
}
