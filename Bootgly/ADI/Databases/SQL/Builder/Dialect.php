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


use function count;
use function explode;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function max;
use function preg_replace_callback;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use Closure;
use InvalidArgumentException;
use ReflectionMethod;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Waits;


/**
 * SQL dialect compiler contract.
 */
abstract class Dialect
{
   /**
    * SQL text in which a placeholder mark is only text: alternatives of an
    * extended (`x`) regular expression delimited by `~`. A literal or a
    * comment left open runs to the end of the text.
    */
   protected const string OPAQUE = <<<'REGEX'
   '[^']*+ (?: '' [^']*+ )*+ (?: ' | \z )
   | "[^"]*+ (?: "" [^"]*+ )*+ (?: " | \z )
   | --[^\n]*+
   | /\* [^*]*+ (?: \*+(?!/) [^*]*+ )*+ (?: \*/ | \z )
   REGEX;
   // @ The steps of PCRE one byte of text may take: four at most in the
   //   dialects here, `/` repeated in a PostgreSQL comment.
   private const int STEPS = 8;
   // @ The longest text that needs no more steps than PHP gives by default.
   private const int LENGTH = 100_000;

   // * Config
   // ...

   // * Data
   // ...

   // * Metadata
   /**
    * Whether `paginate()` stands for this dialect's `slice()`. It does not for
    * one that overrides `slice()` below the class that declares `paginate()`:
    * the inherited binder would lose that override.
    */
   public private(set) bool $paginated {
      get => $this->paginated ??= self::$paginations[static::class] ??= $this->compare();
   }
   // @ Composed once: a string built per call would be hashed whole to find
   //   its compiled expression.
   /** @var array<class-string<self>,array<string,string>> */
   private static array $patterns = [];
   /** @var array<class-string<self>,bool> */
   private static array $paginations = [];


   /**
    * Check if this dialect supports one feature capability.
    */
   public function check (Capabilities $Capability): bool
   {
      return true;
   }

   /**
    * Compile one membership predicate against a list of scalar or null values.
    *
    * Dialects without native array parameters expand non-empty lists to
    * `IN` / `NOT IN` and fold empty lists to `1 = 0` / `1 = 1`. When `$column`
    * is a closure, it is called only if the compiled SQL renders the column so
    * a bound `Expression` on the left side never leaks orphan parameters.
    *
    * @param string|Closure():string $column
    * @param array<array-key,mixed> $values
    * @param array<int,mixed> $parameters
    */
   public function contain (string|Closure $column, array $values, array &$parameters, bool $not = false): string
   {
      // ?: Empty list — constant predicate with zero bound parameters.
      if ($values === []) {
         return $not ? '1 = 1' : '1 = 0';
      }

      $left = $column instanceof Closure ? $column() : $column;
      $placeholders = [];

      foreach ($values as $value) {
         $placeholders[] = $this->bind($value, $parameters);
      }

      $list = implode(', ', $placeholders);
      $operator = $not ? 'NOT IN' : 'IN';

      // :
      return "{$left} {$operator} ({$list})";
   }

   /**
    * Compile one null-safe distinct comparison predicate.
    */
   public function differ (string $column, string $right, bool $not = false): string
   {
      $operator = $not ? 'IS NOT DISTINCT FROM' : 'IS DISTINCT FROM';

      // :
      return "{$column} {$operator} {$right}";
   }

   /**
    * Bind one value and return its placeholder.
    *
    * @param array<int,mixed> $parameters
    */
   public function bind (mixed $value, array &$parameters): string
   {
      $parameters[] = $value;

      return $this->mark(count($parameters));
   }

   /**
    * Tell whether the row-slicing binder is declared at or below `slice()`.
    */
   private function compare (): bool
   {
      $binder = new ReflectionMethod($this, 'paginate')->getDeclaringClass();
      $slicer = new ReflectionMethod($this, 'slice')->getDeclaringClass();

      return $binder->name === $slicer->name || $binder->isSubclassOf($slicer);
   }

   /**
    * Bind the values of one expression where its text marks them.
    *
    * Each `?` takes the next value and `??` writes a literal `?`, which only a
    * dialect whose placeholders do not start with `?` can have. A mark that
    * touches a name is written apart from it: `OR$1` is a name to PostgreSQL.
    *
    * @param array<int,mixed> $values
    * @param array<int,mixed> $parameters
    */
   public function express (string $SQL, array $values, array &$parameters): string
   {
      $count = count($values);
      $index = 0;

      $expressed = $this->scan($SQL, '(?<=[\w$\x80-\xFF])(?=\?(?!\?))|\?\?|\?\d*+', function (string $mark) use ($values, $count, &$index, &$parameters): string {
         // ?: The end of a name, right before a mark
         if ($mark === '') {
            return ' ';
         }

         // ?: A literal question mark
         if ($mark === '??') {
            if (str_starts_with($this->mark(1), '?')) {
               throw new InvalidArgumentException('SQL dialect reads every bare ? as a placeholder: ?? cannot write one.');
            }

            return '?';
         }

         // ? `?1` would read as the first placeholder followed by a digit
         if (strlen($mark) > 1) {
            throw new InvalidArgumentException("SQL expression marks have no number: write ? instead of {$mark}.");
         }

         // :
         $placeholder = $index < $count ? $this->bind($values[$index], $parameters) : '';
         $index++;

         return $placeholder;
      });

      // ?
      if ($index !== $count) {
         throw new InvalidArgumentException("SQL expression marks {$index} value(s) with ?, {$count} given.");
      }

      return $expressed;
   }

   /**
    * Compile one row locking clause.
    *
    * @param array<int,string> $tables
    */
   public function lock (Locks $Lock, null|Waits $Wait = null, array $tables = []): string
   {
      $SQL = $Lock->value;

      if ($tables !== []) {
         $names = implode(', ', $tables);
         $SQL = "{$SQL} OF {$names}";
      }

      // :
      return $Wait === null ? $SQL : "{$SQL} {$Wait->value}";
   }

   /**
    * Compile one row-slicing clause with its values bound.
    *
    * The twin of `slice()`: it binds the row count first and the offset after
    * it, so a compiled query can take the values of another page. A `null`
    * offset is one nobody asked for; zero is bound like any other. It is not
    * asked when there is neither a row count nor an offset. A dialect that has
    * only `slice()` keeps its text — see `$paginated`.
    *
    * @param array<int,mixed> $parameters
    */
   public function paginate (null|int $limited, null|int $offset, array &$parameters): string
   {
      return $this->slice($limited, $offset ?? 0);
   }

   /**
    * Compile one upsert clause limited to a list of updates.
    *
    * `$updates` maps each compiled column to `null` — take the value of the
    * refused row — or to an expression and its values. An empty list leaves
    * the existing row as it is, and no target means any unique key. Values are
    * bound in the order their text is written; `$predicate`, the one of a
    * partial unique index, is text alone; `$constraint` names a unique
    * constraint (`ON CONFLICT ON CONSTRAINT`); `$condition`, if given, filters
    * the `DO UPDATE SET` with a trailing `WHERE`.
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
      if ($constraint !== null && ($targets !== [] || $predicate !== null)) {
         throw new InvalidArgumentException('SQL conflict constraint cannot be combined with conflict targets or a target predicate.');
      }

      if ($constraint !== null && $this->check(Capabilities::ConflictConstraint) === false) {
         throw new InvalidArgumentException('SQL dialect does not support ON CONFLICT ON CONSTRAINT.');
      }

      if ($condition !== null && $this->check(Capabilities::ConflictCondition) === false) {
         throw new InvalidArgumentException('SQL dialect does not support DO UPDATE WHERE conditions.');
      }

      if ($condition !== null && $updates === []) {
         throw new InvalidArgumentException('SQL conflict update condition requires at least one column update.');
      }

      $SQL = ' ON CONFLICT';

      if ($constraint !== null) {
         $SQL = "{$SQL} ON CONSTRAINT {$constraint}";
      }
      else if ($targets !== []) {
         $target = implode(', ', $targets);
         $SQL = "{$SQL} ({$target})";
      }

      if ($predicate !== null) {
         $SQL = "{$SQL} WHERE {$predicate}";
      }

      // ?:
      if ($updates === []) {
         return "{$SQL} DO NOTHING";
      }

      $sets = [];

      foreach ($updates as $column => $update) {
         $value = $update === null ? "EXCLUDED.{$column}" : $this->append($update, $parameters);
         $sets[] = "{$column} = {$value}";
      }

      $list = implode(', ', $sets);
      $SQL = "{$SQL} DO UPDATE SET {$list}";

      if ($condition !== null) {
         $where = $this->append($condition, $parameters);
         $SQL = "{$SQL} WHERE {$where}";
      }

      // :
      return $SQL;
   }

   /**
    * Write one expression of an upsert clause, bound when it has values.
    *
    * @param array{SQL:string,values:array<int,mixed>} $expression
    * @param array<int,mixed> $parameters
    */
   protected function append (array $expression, array &$parameters): string
   {
      return $expression['values'] === []
         ? $expression['SQL']
         : $this->express($expression['SQL'], $expression['values'], $parameters);
   }

   /**
    * Replace every placeholder mark that is not inside opaque text.
    *
    * @param Closure(string):string $Replace
    */
   protected function scan (string $SQL, string $mark, Closure $Replace): string
   {
      $opaque = static::OPAQUE;
      $limit = null;

      // ! PHP limits the steps of an expression, and without the JIT of PCRE
      //   (off by default on Fedora and RHEL) a long text needs more. They
      //   are given before the scan: one that runs again binds values twice.
      if (strlen($SQL) > self::LENGTH) {
         $limit = (int) ini_get('pcre.backtrack_limit');

         ini_set('pcre.backtrack_limit', (string) max($limit, strlen($SQL) * self::STEPS));
      }

      try {
         $scanned = preg_replace_callback(
            self::$patterns[static::class][$mark] ??= "~(?: {$opaque} )(*SKIP)(*FAIL) | {$mark}~sx",
            static fn (array $matches): string => $Replace($matches[0]),
            $SQL
         );
      }
      finally {
         if ($limit !== null) {
            ini_set('pcre.backtrack_limit', (string) $limit);
         }
      }

      // ?
      if ($scanned === null) {
         throw new InvalidArgumentException('SQL placeholders could not be rewritten.');
      }

      return $scanned;
   }

   /**
    * Segment and quote one dotted identifier.
    */
   protected function segment (string $name, string $open, string $close, string $escape): string
   {
      $dot = strpos($name, '.');

      // ?: One segment, the common name
      if ($dot === false && $name !== '' && $name !== '*') {
         $name = str_replace($close, $escape, $name);

         return "{$open}{$name}{$close}";
      }

      $parts = explode('.', $name);

      // ?: Two of them: a table and its column
      if (count($parts) === 2 && $dot !== 0 && $parts[1] !== '' && $parts[0] !== '*' && $parts[1] !== '*') {
         [$table, $column] = str_replace($close, $escape, $parts);

         return "{$open}{$table}{$close}.{$open}{$column}{$close}";
      }

      $quoted = [];

      foreach ($parts as $part) {
         if ($part === '') {
            throw new InvalidArgumentException('SQL identifier segment cannot be empty.');
         }

         if ($part === '*') {
            $quoted[] = '*';

            continue;
         }

         $part = str_replace($close, $escape, $part);
         $quoted[] = "{$open}{$part}{$close}";
      }

      return implode('.', $quoted);
   }

   /**
    * Resolve PostgreSQL/SQLite ON CONFLICT handling when configured.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $conflicts
    */
   protected function resolve (array $assignments, array $conflicts, string $source = 'EXCLUDED'): string
   {
      if ($conflicts === []) {
         return '';
      }

      $target = implode(', ', $conflicts);
      $updates = [];

      foreach ($assignments as $column => $_) {
         if (in_array($column, $conflicts, true)) {
            continue;
         }

         $updates[] = "{$column} = {$source}.{$column}";
      }

      if ($updates === []) {
         return " ON CONFLICT ({$target}) DO NOTHING";
      }

      $assignments = implode(', ', $updates);

      return " ON CONFLICT ({$target}) DO UPDATE SET {$assignments}";
   }

   /**
    * Quote one SQL identifier name.
    */
   abstract public function quote (string $name): string;

   /**
    * Mark one positional parameter.
    */
   abstract public function mark (int $position): string;

   /**
    * Rebase placeholders in one compiled subquery by an offset.
    */
   abstract public function rebase (string $sql, int $offset): string;

   /**
    * Compile one ORDER BY expression.
    */
   abstract public function order (string $column, Orders $Order, null|Nulls $Nulls = null): string;

   /**
    * Compile one row-slicing clause.
    */
   abstract public function slice (null|int $limited, int $offset): string;

   /**
    * Compile one dialect-specific upsert clause.
    *
    * @param array<string,array<int,mixed>> $assignments
    * @param array<int,string> $conflicts
    */
   abstract public function upsert (array $assignments, array $conflicts): string;

   /**
    * Compile one text matching predicate.
    */
   abstract public function match (string $column, string $placeholder, Matches $Match): string;

   /**
    * Append mutation output columns.
    *
    * @param array<int,string> $columns
    */
   abstract public function output (string $sql, array $columns): string;
}
