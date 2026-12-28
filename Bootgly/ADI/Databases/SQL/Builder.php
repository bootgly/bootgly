<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL;


use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
use function get_class;
use function implode;
use function in_array;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function pack;
use function preg_replace_callback;
use function serialize;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtr;
use function substr;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use Stringable;

use Bootgly\ADI\Databases\SQL\Builder\Aliasable;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Aggregates;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Joins;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Junctions;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Modes;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Waits;
use Bootgly\ADI\Databases\SQL\Builder\Classifier;
use Bootgly\ADI\Databases\SQL\Builder\Conjunction;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Predicateable;
use Bootgly\ADI\Databases\SQL\Builder\Query;


/**
 * SQL query builder with Bootgly-compliant fluent verbs.
 * The lowercase $and/$or properties are a deliberate fluent-API exception:
 * they mirror SQL conjunction tokens and return pure Conjunction proxies.
 *
 * The public lists hold compiled identifiers. An `Expression` with bound
 * values stands there as an opaque token: its text is written, and its values
 * bound, when the clause it belongs to is compiled.
 *
 * @phpstan-type Predicate array{column:string|Expression,operator:null|Operators|Matches,value:mixed,junction:Junctions}
 * @phpstan-type PredicateExists array{exists:self|Query,not:bool,junction:Junctions}
 * @phpstan-type PredicateGroup array{filters:array<int,array<string,mixed>>,junction:Junctions}
 */
class Builder
{
   use Aliasable;
   use Predicateable;

   // * Config
   public private(set) Dialect $Dialect;

   // * Data
   public private(set) Modes $Mode = Modes::Select;
   public private(set) null|string $table = null;
   public private(set) null|string $sourceAlias = null;
   public private(set) bool $distinct = false;
   /** @var array<int,string> */
   public private(set) array $columns = [];
   /**
    * Joined tables: a comparison of two identifiers, or the predicates of an `ON` group.
    *
    * @var array<int,array{table:string,left:string,operator:null|Operators,right:string,join:Joins,filters:array<int,array<string,mixed>>}>
    */
   public private(set) array $joins = [];
   /** @var array<int,string> */
   public private(set) array $groups = [];
   /** @var array<int,array{column:string,order:Orders,nulls:null|Nulls}> */
   public private(set) array $orders = [];
   public private(set) null|int $limited = null;
   public private(set) int $offset = 0;
   public private(set) null|Locks $Lock = null;
   public private(set) null|Waits $Wait = null;
   /**
    * Assigned values by compiled column: quoted identifiers (raw SQL for an `Expression`
    * column) mapped to one value per row, as `set()` received them.
    *
    * @var array<string,array<int,mixed>>
    */
   public private(set) array $assignments = [];

   // * Metadata
   /** @var array<int,array{name:string,query:self|Query,recursive:bool}> */
   private array $ctes = [];
   /** @var array<string,string> */
   private array $tableAliases = [];
   /** @var array<string,string> */
   private array $columnAliases = [];
   /** @var array<string,string> */
   private array $expressionAliases = [];
   /** @var array<int,string> */
   private array $distincts = [];
   /** @var array<int,array{query:self|Query,alias:string}> */
   private array $projections = [];
   /** @var array<int,array{aggregate:Aggregates,column:string,alias:null|string,distinct:bool}> */
   private array $aggregations = [];
   private null|self|Query $Source = null;
   /** @var array<int,Predicate|PredicateExists|PredicateGroup> */
   private array $filters = [];
   /** @var array<int,Predicate|PredicateExists|PredicateGroup> */
   private array $havings = [];
   /** @var array<int,string> */
   private array $outputs = [];
   /** @var array<int,string> */
   private array $conflicts = [];
   /** @var null|array{targets:array<int,string>,updates:array<string,null|array{SQL:string,values:array<int,mixed>}>,predicate:null|string,constraint:null|string,condition:null|array{SQL:string,values:array<int,mixed>}} */
   private null|array $reconciliation = null;
   /** @var array<int,array{table:string,name:string}> */
   private array $lockings = [];
   // @ Whether an offset was asked for — zero included.
   private bool $skipping = false;
   // @ Expressions with bound values, by the number their token carries.
   /** @var array<int,Expression> */
   private array $Expressions = [];
   // @ Their numbers, by text and values.
   /** @var array<string,int> */
   private array $numbers = [];
   // @ Text of the expressions the running compilation has already bound, and
   //   whether the clause being written has to repeat it.
   /** @var array<int,string> */
   private array $expressed = [];
   private bool $sharing = false;
   // @ Whether a live builder is embedded: it may change after this one was
   //   compiled, so neither compile cache can be served.
   private bool $nested = false;
   // @ Expressions given to this builder. Only text the builder did not write
   //   does more than read: the query classifies each one on its own when
   //   somebody asks, and never the names and the clauses around it.
   /** @var array<int,string> */
   private array $raws = [];
   // @ The same for what the running compilation binds or embeds, and whether
   //   one of them is known to do more than read.
   /** @var array<int,string> */
   private array $embedded = [];
   private bool $effective = false;
   // @ Positions of the slice values the running compilation has bound, and of
   //   a row count it has written in the text.
   private null|int $counted = null;
   private null|int $skipped = null;
   private null|int $placed = null;
   /** @var array<int,array{method:string,arguments:array<int|string,mixed>}> */
   private array $actions = [];
   private bool $recording = true;
   private null|Query $Query = null;
   /** @var array<class-string<Dialect>,Query> */
   private array $Queries = [];
   // * Fluent API
   /**
    * Combine the next predicate with AND.
    */
   public Conjunction $and {
      get => new Conjunction($this, Junctions::And);
   }
   /**
    * Combine the next predicate with OR.
    */
   public Conjunction $or {
      get => new Conjunction($this, Junctions::Or);
   }


   /**
    * Create a SQL builder with one dialect strategy.
    */
   public function __construct (Dialect $Dialect = new PostgreSQL)
   {
      // * Config
      $this->Dialect = $Dialect;
   }

   /**
    * Record one fluent action for compile-time dialect replay.
    */
   private function record (string $method, mixed ...$arguments): void
   {
      $this->Query = null;
      $this->Queries = [];

      if ($this->recording === false) {
         return;
      }

      $this->actions[] = [
         'method' => $method,
         'arguments' => $arguments,
      ];
   }

   /**
    * Replay fluent actions into a builder with one dialect.
    *
   * @param array<int,array{method:string,arguments:array<int|string,mixed>}> $actions
    */
   private static function replay (array $actions, Dialect $Dialect): self
   {
      $Builder = new self($Dialect);
      $Builder->recording = false;

      foreach ($actions as $action) {
         $method = $action['method'];
         $Builder->$method(...$action['arguments']);
      }

      $Builder->recording = true;

      return $Builder;
   }

   /**
    * Select the SQL table for this query.
    */
   public function table (BackedEnum|Stringable|self|Query $Table, null|BackedEnum|Stringable $Alias = null): static
   {
      if ($Table instanceof self || $Table instanceof Query) {
         if ($Alias === null) {
            throw new InvalidArgumentException('SQL derived table requires an alias.');
         }

         $this->table = null;
         $this->Source = $Table;
         $this->sourceAlias = $this->identify($Alias, naming: true);
         $this->nested = $this->nested || $Table instanceof self;
         $this->record(__FUNCTION__, $Table, $Alias);

         return $this;
      }

      $this->table = $this->identify($Table);
      $this->Source = null;
      $this->sourceAlias = null;

      if ($Alias !== null) {
         $this->tableAliases[$this->table] = $this->identify($Alias, naming: true);
         unset($this->columnAliases[$this->table]);
      }
      else {
         $this->promote($this->table);
      }

      $this->record(__FUNCTION__, $Table, $Alias);

      return $this;
   }

   /**
    * Define one common table expression.
    */
   public function define (BackedEnum|Stringable $Name, self|Query $Query, bool $recursive = false): static
   {
      $this->ctes[] = [
         'name' => $this->identify($Name, naming: true),
         'query' => $Query,
         'recursive' => $recursive,
      ];
      $this->nested = $this->nested || $Query instanceof self;
      $this->record(__FUNCTION__, $Name, $Query, $recursive);

      return $this;
   }

   /**
    * Add selected query columns.
    */
   public function select (BackedEnum|Stringable ...$Columns): static
   {
      $this->Mode = Modes::Select;

      foreach ($this->quote($Columns) as $column) {
         $this->columns[] = $column;
      }

      $this->record(__FUNCTION__, ...$Columns);

      return $this;
   }

   /**
    * Add a scalar subquery projection with an alias to the SELECT list.
    *
    * The subquery is embedded at its exact position relative to `select()`,
    * `aggregate()` and `count()`, with bound parameters rebased in SQL order
    * before `FROM`, `JOIN` and `WHERE`.
    */
   public function project (self|Query $Query, BackedEnum|Stringable $Alias): static
   {
      $alias = $this->identify($Alias, naming: true);

      $this->Mode = Modes::Select;
      $this->projections[count($this->columns)] = [
         'query' => $Query,
         'alias' => $alias,
      ];
      $this->columns[] = "() AS {$alias}";
      $this->nested = $this->nested || $Query instanceof self;
      $this->record(__FUNCTION__, $Query, $Alias);

      return $this;
   }

   /**
    * Switch this builder to INSERT mode.
    */
   public function insert (): static
   {
      $this->Mode = Modes::Insert;

      if ($this->assignments !== []) {
         $this->measure();
      }

      $this->record(__FUNCTION__);

      return $this;
   }

   /**
    * Switch this builder to UPDATE mode.
    */
   public function update (): static
   {
      $this->Mode = Modes::Update;

      foreach ($this->assignments as $Values) {
         if (count($Values) !== 1) {
            throw new InvalidArgumentException('SQL update set values must be singular.');
         }
      }

      $this->record(__FUNCTION__);

      return $this;
   }

   /**
    * Switch this builder to DELETE mode.
    */
   public function delete (): static
   {
      $this->Mode = Modes::Delete;
      $this->record(__FUNCTION__);

      return $this;
   }

   /**
    * Select only distinct rows, or PostgreSQL `DISTINCT ON (...)` expressions.
    *
    * With no arguments, emits `SELECT DISTINCT`. With one or more columns or
    * expressions, emits `SELECT DISTINCT ON (...)` on dialects that support it
    * (PostgreSQL) and accumulates across repeated calls; combining bare
    * `DISTINCT` with `DISTINCT ON (...)` is refused.
    */
   public function distinct (BackedEnum|Stringable ...$Columns): static
   {
      // ?: Bare `SELECT DISTINCT`
      if ($Columns === []) {
         if ($this->distincts !== []) {
            throw new InvalidArgumentException('SQL select already uses DISTINCT ON; cannot combine with DISTINCT.');
         }

         $this->Mode = Modes::Select;
         $this->distinct = true;
         $this->record(__FUNCTION__);

         return $this;
      }

      // ?
      if ($this->Dialect->check(Capabilities::DistinctOn) === false) {
         throw new InvalidArgumentException('SQL dialect does not support DISTINCT ON.');
      }

      if ($this->distinct && $this->distincts === []) {
         throw new InvalidArgumentException('SQL select already uses DISTINCT; cannot combine with DISTINCT ON.');
      }

      $quoted = $this->quote($Columns);

      // @
      $this->Mode = Modes::Select;
      $this->distinct = true;

      foreach ($quoted as $column) {
         $this->distincts[] = $column;
      }

      $this->record(__FUNCTION__, ...$Columns);

      return $this;
   }

   /**
    * Assign one column value for INSERT or UPDATE.
    */
   public function set (BackedEnum|Stringable $Column, mixed $value, mixed ...$values): static
   {
      $Values = array_values([$value, ...$values]);

      if ($this->Mode === Modes::Update && count($Values) !== 1) {
         throw new InvalidArgumentException('SQL update set values must be singular.');
      }

      foreach ($Values as $item) {
         if (is_object($item) && ($item instanceof self || $item instanceof Query)) {
            throw new InvalidArgumentException('SQL set value cannot be a subquery.');
         }
      }

      $this->assignments[$this->identify($Column, naming: true)] = $Values;

      if ($this->Mode === Modes::Insert) {
         $this->measure();
      }

      $this->record(__FUNCTION__, $Column, $value, ...$values);

      return $this;
   }

   /**
    * Alias one table, column or expression.
    */
   public function alias (BackedEnum|Stringable $Identifier, BackedEnum|Stringable $Alias): static
   {
      $identifier = $this->identify($Identifier);
      $alias = $this->identify($Alias, naming: true);

      if ($Identifier instanceof Expression) {
         if (isset($this->columnAliases[$identifier])) {
            throw new InvalidArgumentException('SQL expression alias conflicts with an existing column alias.');
         }

         $this->expressionAliases[$identifier] = $alias;
         $this->record(__FUNCTION__, $Identifier, $Alias);

         return $this;
      }

      if ($identifier === $this->table) {
         $this->tableAliases[$identifier] = $alias;
         $this->record(__FUNCTION__, $Identifier, $Alias);

         return $this;
      }

      foreach ($this->joins as $Join) {
         if ($Join['table'] === $identifier) {
            $this->tableAliases[$identifier] = $alias;
            $this->record(__FUNCTION__, $Identifier, $Alias);

            return $this;
         }
      }

      if (isset($this->expressionAliases[$identifier])) {
         throw new InvalidArgumentException('SQL column alias conflicts with an existing expression alias.');
      }

      $this->columnAliases[$identifier] = $alias;
      $this->record(__FUNCTION__, $Identifier, $Alias);

      return $this;
   }

   /**
    * Add a selected aggregate expression.
    *
    * `distinct: true` aggregates each distinct value once — `COUNT(DISTINCT col)`.
    * It does not touch `distinct()`, which keeps meaning `SELECT DISTINCT` for the row.
    * A bare `*` is refused: `COUNT(*)` is `count()`, and no engine accepts `*` in any
    * other aggregate or after `DISTINCT`.
    */
   public function aggregate (Aggregates $Aggregate, BackedEnum|Stringable $Column, null|BackedEnum|Stringable $Alias = null, bool $distinct = false): static
   {
      $column = $this->identify($Column);

      // ?
      if ($column === '*') {
         throw new InvalidArgumentException('SQL aggregate cannot take *: use count() for COUNT(*).');
      }

      $alias = $Alias === null ? null : $this->identify($Alias, naming: true);

      $this->Mode = Modes::Select;
      // @ Keep the parts, not only the text: the column resolves in `read()`, so a
      //   table alias registered before or after this call still reaches it.
      $this->aggregations[count($this->columns)] = [
         'aggregate' => $Aggregate,
         'column' => $column,
         'alias' => $alias,
         'distinct' => $distinct,
      ];
      $this->columns[] = $this->summarize($Aggregate, $column, $alias, $distinct);
      $this->record(__FUNCTION__, $Aggregate, $Column, $Alias, $distinct);

      return $this;
   }

   /**
    * Count selected rows.
    */
   public function count (null|BackedEnum|Stringable $Alias = null): static
   {
      $expression = 'COUNT(*)';

      if ($Alias !== null) {
         $alias = $this->identify($Alias, naming: true);
         $expression = "{$expression} AS {$alias}";
      }

      $this->Mode = Modes::Select;
      $this->columns[] = $expression;
      $this->record(__FUNCTION__, $Alias);

      return $this;
   }

   /**
    * Filter rows with an EXISTS or NOT EXISTS subquery predicate.
    */
   public function exist (self|Query $Query, bool $not = false, Junctions $Junction = Junctions::And): static
   {
      $Junction = $this->filters === [] ? Junctions::And : $Junction;
      $this->filters[] = [
         'exists' => $Query,
         'not' => $not,
         'junction' => $Junction,
      ];

      if ($Query instanceof self) {
         $this->nested = true;
      }

      $this->record(__FUNCTION__, $Query, $not, $Junction);

      return $this;
   }

   /**
    * Filter rows with one parameterized SQL predicate.
    *
    * An `Expression` alone, with no operator, is the whole condition:
    * `filter(new Expression('spec @> ?::jsonb', [$spec]))`. It is written
    * between parentheses.
    */
   public function filter (BackedEnum|Stringable $Column, null|Operators $Operator = null, mixed $value = null, Junctions $Junction = Junctions::And): static
   {
      $Junction = $this->filters === [] ? Junctions::And : $Junction;
      $this->filters[] = $this->qualify($Column, $Operator, $value, $Junction);
      $this->record(__FUNCTION__, $Column, $Operator, $value, $Junction);

      return $this;
   }

   /**
    * Nest one grouped filter scope.
      *
      * The closure must be replayable for compile-time dialect selection.
    */
   public function nest (Closure $Group, Junctions $Junction = Junctions::And): static
   {
      $Junction = $this->filters === [] ? Junctions::And : $Junction;
      $this->filters[] = $this->scope($Group, $Junction);
      $this->record(__FUNCTION__, $Group, $Junction);

      return $this;
   }

   /**
    * Match text with LIKE, ILIKE, literal pattern or full-text predicates.
    *
    * Literal modes (`Contains`, `StartsWith`, `EndsWith` and their `*Insensitive`
    * counterparts) escape `!`, `%` and `_` with `!` in the bound value, wrap it
    * with `%` wildcards and emit `ESCAPE '!'` on every dialect (leaving literal
    * `\` intact regardless of MySQL `NO_BACKSLASH_ESCAPES` or PostgreSQL
    * `standard_conforming_strings`); `Like`, `Insensitive` and `Text` bind the
    * value verbatim.
    */
   public function match (BackedEnum|Stringable $Column, mixed $value, Matches $Match = Matches::Like, Junctions $Junction = Junctions::And): static
   {
      $Junction = $this->filters === [] ? Junctions::And : $Junction;

      if (is_string($value) === false) {
         throw new InvalidArgumentException('SQL text match value must be a string.');
      }

      // ! Literal modes escape `!`, `%` and `_` with `!` and wrap with `%`; raw modes bind verbatim.
      $this->filters[] = [
         'column' => $this->reserve($Column),
         'operator' => $Match,
         'value' => $this->escape($value, $Match),
         'junction' => $Junction,
      ];
      // @ Record the raw value so compile-time dialect replay never double-escapes it.
      $this->record(__FUNCTION__, $Column, $value, $Match, $Junction);

      return $this;
   }

   /**
    * Filter grouped rows with a parameterized SQL predicate.
    *
    * The predicate reads the column or the aggregate itself, except on MySQL,
    * where a selected one is named by its alias: no other name of a computed
    * column exists there. An `Expression` alone is the whole condition, as in
    * `filter()`.
    */
   public function having (BackedEnum|Stringable $Column, null|Operators $Operator = null, mixed $value = null, Junctions $Junction = Junctions::And): static
   {
      $Junction = $this->havings === [] ? Junctions::And : $Junction;
      $this->havings[] = $this->qualify($Column, $Operator, $value, $Junction);
      $this->record(__FUNCTION__, $Column, $Operator, $value, $Junction);

      return $this;
   }

   /**
    * Join another table through an identifier comparison or an `ON` group.
    *
    * With a closure as the second argument the `ON` clause is whatever its
    * `exist()`, `filter()`, `match()` and `nest()` calls add, and `$Operator`
    * and `$Right` stay out. Inside it an `Identifier` or an enum as a value is
    * a column; anything else is bound:
    *
    *     ->join($Posts, function (Builder $On): void {
    *        $On->filter($PostsOwner, Operators::Equal, $UsersId)
    *           ->filter($PostsStatus, Operators::Equal, 'live');
    *     }, Join: Joins::Left)
    *
    * The closure must be replayable for compile-time dialect selection.
    */
   public function join (
      BackedEnum|Stringable $Table,
      BackedEnum|Stringable|Closure $Left,
      null|Operators $Operator = null,
      null|BackedEnum|Stringable $Right = null,
      Joins $Join = Joins::Inner
   ): static
   {
      // ?
      if ($Join === Joins::Full && $this->Dialect->check(Capabilities::FullJoin) === false) {
         throw new InvalidArgumentException('SQL dialect does not support FULL JOIN.');
      }

      $table = $this->identify($Table);

      if ($Left instanceof Closure) {
         if ($Operator !== null || $Right !== null) {
            throw new InvalidArgumentException('SQL join group takes no operator and no right side.');
         }

         $this->joins[] = [
            'table' => $table,
            'left' => '',
            'operator' => null,
            'right' => '',
            'join' => $Join,
            'filters' => $this->scope($Left, Junctions::And)['filters'],
         ];
      }
      else {
         if ($Operator === null || $Right === null) {
            throw new InvalidArgumentException('SQL join requires an operator and a right side, or a closure.');
         }

         // ? `IN` and `BETWEEN` need a list no identifier can be; `ANY` and
         //   literal checks take no right-hand column either.
         $comparing = match ($Operator) {
            Operators::Between,
            Operators::In,
            Operators::NotBetween,
            Operators::NotIn => $Right instanceof Expression,
            Operators::Any,
            Operators::IsFalse,
            Operators::IsNotNull,
            Operators::IsNull,
            Operators::IsTrue,
            Operators::NotAny => false,
            default => true,
         };

         if ($comparing === false) {
            throw new InvalidArgumentException("SQL join cannot compare two columns with {$Operator->value}: use a closure.");
         }

         $this->joins[] = [
            'table' => $table,
            'left' => $this->identify($Left),
            'operator' => $Operator,
            'right' => $this->identify($Right),
            'join' => $Join,
            'filters' => [],
         ];
      }

      $this->promote($table);
      $this->record(__FUNCTION__, $Table, $Left, $Operator, $Right, $Join);

      return $this;
   }

   /**
    * Group selected rows by one or more columns.
    */
   public function group (BackedEnum|Stringable ...$Columns): static
   {
      foreach ($this->quote($Columns) as $column) {
         $this->groups[] = $column;
      }

      $this->record(__FUNCTION__, ...$Columns);

      return $this;
   }

   /**
    * Order selected rows by one column.
    */
   public function order (Orders $Order, BackedEnum|Stringable $Column, null|Nulls $Nulls = null): static
   {
      if ($Column instanceof Nulls) {
         throw new InvalidArgumentException('SQL order requires a column identifier.');
      }

      $this->orders[] = [
         'column' => $this->identify($Column),
         'order' => $Order,
         'nulls' => $Nulls,
      ];

      $this->record(__FUNCTION__, $Order, $Column, $Nulls);

      return $this;
   }

   /**
    * Limit selected row count and optional offset.
    *
    * An offset left out keeps the one `skip()` set. The offset is bound, so
    * every page of one size has one SQL text; an explicit one is written even
    * when it is zero, for the first page to share it. The row count is bound
    * too, except on PostgreSQL, whose planner needs to know it. The compiled
    * query serves other pages through `Query::slice()`.
    */
   public function limit (int $count, null|int $offset = null): static
   {
      if ($count < 0 || ($offset !== null && $offset < 0)) {
         throw new InvalidArgumentException('SQL limit and offset must be non-negative integers.');
      }

      $this->limited = $count;

      if ($offset !== null) {
         $this->offset = $offset;
         $this->skipping = true;
      }

      $this->record(__FUNCTION__, $count, $offset);

      return $this;
   }

   /**
    * Output mutation rows through RETURNING.
    */
   public function output (BackedEnum|Stringable ...$Columns): static
   {
      if ($this->Dialect->check(Capabilities::Output) === false) {
         throw new InvalidArgumentException('SQL dialect does not support RETURNING output.');
      }

      foreach ($this->quote($Columns) as $column) {
         $this->outputs[] = $column;
      }

      $this->record(__FUNCTION__, ...$Columns);

      return $this;
   }

   /**
    * Apply PostgreSQL ON CONFLICT upsert handling.
    */
   public function upsert (BackedEnum|Stringable ...$Columns): static
   {
      if ($this->Dialect->check(Capabilities::Upsert) === false) {
         throw new InvalidArgumentException('SQL dialect does not support upsert handling.');
      }

      if ($Columns === []) {
         throw new InvalidArgumentException('SQL upsert requires at least one conflict column.');
      }

      if ($this->reconciliation !== null) {
         throw new InvalidArgumentException('SQL insert already has reconcile() handling.');
      }

      $this->Mode = Modes::Insert;
      $conflicts = [];

      foreach ($Columns as $Column) {
         $conflicts[] = $this->identify($Column, naming: true);
      }

      $this->conflicts = $conflicts;
      $this->record(__FUNCTION__, ...$Columns);

      return $this;
   }

   /**
    * Insert, or update only the chosen columns of the row in conflict.
    *
    * `$Updates` lists columns, which take the value of the refused row, and
    * `'column' => Expression` pairs. An empty list leaves the existing row as
    * it is. `$Targets` names the unique key that is answered; `null` means any
    * unique key, the only form MySQL has. PostgreSQL requires a target or
    * `$Constraint` to update. `$Predicate` selects a partial unique index of
    * the target, and takes no bound value: the index is found from its text.
    * `$Constraint` names a unique constraint (`ON CONFLICT ON CONSTRAINT`,
    * PostgreSQL only) and is mutually exclusive with `$Targets` and
    * `$Predicate`. `$Condition` adds a trailing `WHERE` to `DO UPDATE SET`
    * (PostgreSQL and SQLite), with optional bound parameters.
    *
    *     ->reconcile([Columns::Name, 'visits' => new Expression('t.visits + ?', [1])], [Columns::Id])
    *
    * @param array<array-key,BackedEnum|Stringable> $Updates
    * @param null|array<int,BackedEnum|Stringable> $Targets
    */
   public function reconcile (
      array $Updates,
      null|array $Targets = null,
      null|Expression $Predicate = null,
      null|BackedEnum|Stringable $Constraint = null,
      null|Expression $Condition = null
   ): static
   {
      // ?
      if ($this->conflicts !== []) {
         throw new InvalidArgumentException('SQL insert already has upsert() handling.');
      }

      if ($Targets === []) {
         throw new InvalidArgumentException('SQL conflict target cannot be empty: pass null to answer any unique key.');
      }

      if ($Constraint !== null && ($Targets !== null || $Predicate !== null)) {
         throw new InvalidArgumentException('SQL conflict constraint cannot be combined with conflict targets or a target predicate.');
      }

      if ($Constraint !== null && $this->Dialect->check(Capabilities::ConflictConstraint) === false) {
         throw new InvalidArgumentException('SQL dialect does not support ON CONFLICT ON CONSTRAINT.');
      }

      if ($Targets !== null && $this->Dialect->check(Capabilities::Target) === false) {
         throw new InvalidArgumentException('SQL dialect has no conflict target: pass null to answer any unique key.');
      }

      if ($Targets === null && $Predicate !== null) {
         throw new InvalidArgumentException('SQL conflict predicate requires a conflict target.');
      }

      // ? A parameter says nothing of the index: SQLite never finds it, and
      //   PostgreSQL only while it plans each execution, the first five.
      if ($Predicate !== null && $Predicate->values !== []) {
         throw new InvalidArgumentException('SQL conflict predicate cannot have bound values: write them in its text.');
      }

      if ($Condition !== null && $this->Dialect->check(Capabilities::ConflictCondition) === false) {
         throw new InvalidArgumentException('SQL dialect does not support DO UPDATE WHERE conditions.');
      }

      if ($Condition !== null && $Updates === []) {
         throw new InvalidArgumentException('SQL conflict update condition requires at least one column update.');
      }

      if ($Targets === null && $Constraint === null && $Updates !== [] && $this->Dialect->check(Capabilities::Untargeted) === false) {
         throw new InvalidArgumentException('SQL dialect requires a conflict target to update.');
      }

      // !
      $constraint = $Constraint === null ? null : $this->identify($Constraint, naming: true);
      $targets = [];

      foreach ($Targets ?? [] as $Target) {
         $targets[] = $this->identify($Target, naming: true);
      }

      $updates = [];

      foreach ($Updates as $name => $Update) {
         if (is_int($name)) {
            if ($Update instanceof Expression) {
               throw new InvalidArgumentException('SQL conflict update expression requires its column: column => Expression.');
            }

            $column = $this->identify($Update, naming: true);
            $value = null;
         }
         else {
            if ($Update instanceof Expression === false) {
               throw new InvalidArgumentException("SQL conflict update of {$name} must be an Expression.");
            }

            $column = $this->identify(new Identifier($name), naming: true);
            $value = ['SQL' => $Update->SQL, 'values' => $Update->values];
         }

         if (array_key_exists($column, $updates)) {
            throw new InvalidArgumentException("SQL conflict updates the column {$column} twice.");
         }

         $updates[$column] = $value;
      }

      $condition = $Condition === null ? null : ['SQL' => $Condition->SQL, 'values' => $Condition->values];

      // @
      $this->Mode = Modes::Insert;
      $this->reconciliation = [
         'targets' => $targets,
         'updates' => $updates,
         'predicate' => $Predicate?->SQL,
         'constraint' => $constraint,
         'condition' => $condition,
      ];
      $this->record(__FUNCTION__, $Updates, $Targets, $Predicate, $Constraint, $Condition);

      return $this;
   }

   /**
    * Lock selected rows.
    *
    * `$Wait` tells what to do with a row another transaction holds, and
    * `$Tables` limits the lock to some of the joined tables (`OF`).
    *
    * @param array<int,BackedEnum|Stringable> $Tables
    */
   public function lock (Locks $Lock, null|Waits $Wait = null, array $Tables = []): static
   {
      // ?
      if ($this->Dialect->check(Capabilities::Lock) === false) {
         throw new InvalidArgumentException('SQL dialect does not support row locks.');
      }

      if (
         ($Lock === Locks::KeyShare || $Lock === Locks::NoKeyUpdate)
         && $this->Dialect->check(Capabilities::KeyLock) === false
      ) {
         throw new InvalidArgumentException("SQL dialect does not support {$Lock->value}.");
      }

      // !
      $lockings = [];

      foreach ($Tables as $Table) {
         $lockings[] = [
            'table' => $this->identify($Table, naming: true),
            'name' => $this->shorten($Table),
         ];
      }

      // @
      $this->Lock = $Lock;
      $this->Wait = $Wait;
      $this->lockings = $lockings;
      $this->record(__FUNCTION__, $Lock, $Wait, $Tables);

      return $this;
   }

   /**
    * Skip a number of selected rows.
    */
   public function skip (int $offset): static
   {
      if ($offset < 0) {
         throw new InvalidArgumentException('SQL offset must be a non-negative integer.');
      }

      $this->offset = $offset;
      $this->skipping = true;
      $this->record(__FUNCTION__, $offset);

      return $this;
   }

   /**
    * Compile this builder into SQL and ordered parameters.
    */
   public function compile (null|Dialect $Dialect = null): Query
   {
      if ($Dialect !== null) {
         $class = get_class($Dialect);

         if ($class !== get_class($this->Dialect)) {
            // ? An embedded builder may have changed since the last compilation.
            if ($this->nested) {
               return self::replay($this->actions, $Dialect)->compile();
            }

            $this->Queries[$class] ??= self::replay($this->actions, $Dialect)->compile();

            return $this->Queries[$class];
         }
      }

      if ($this->Query !== null && $this->nested === false) {
         return $this->Query;
      }

      $parameters = [];
      $this->expressed = [];
      $this->sharing = false;
      $this->embedded = [];
      $this->effective = false;
      $this->guard();
      $prefix = $this->ctes === [] ? '' : $this->prepend($parameters);

      $SQL = match ($this->Mode) {
         Modes::Delete => $this->remove($parameters),
         Modes::Insert => $this->create($parameters),
         Modes::Select => $this->read($parameters),
         Modes::Update => $this->change($parameters),
      };

      // @ Raw text decides with the mode: a CTE may write, and a subquery or an
      //   expression may lock.
      $reading = $this->Mode === Modes::Select
         && $this->Lock === null
         && $this->effective === false;
      $raws = $this->raws;

      if ($this->embedded !== []) {
         $raws = $raws === [] ? $this->embedded : [...$raws, ...$this->embedded];
      }

      if ($this->limited === null && $this->skipping === false) {
         $this->Query = new Query("{$prefix}{$SQL}", $parameters, $reading, null, null, null, $raws);
      }
      else {
         // ! `cut()` left where the slice is, unless the mode writes none.
         $slicing = $this->Mode === Modes::Select;
         $this->Query = new Query(
            "{$prefix}{$SQL}",
            $parameters,
            $reading,
            $slicing ? $this->counted : null,
            $slicing ? $this->skipped : null,
            $slicing && $this->placed !== null ? strlen($prefix) + $this->placed : null,
            $raws
         );
      }

      return $this->Query;
   }

   /**
    * Compile SELECT SQL.
    *
    * @param array<int,mixed> $parameters
    */
   private function read (array &$parameters): string
   {
      // ! Without tokens every text is written as it is.
      $marked = $this->Expressions !== [];
      // ! An expression in `GROUP BY`, `HAVING` or `ORDER BY` is the selected one
      //   only with the same placeholders, which anonymous ones cannot tell.
      $sharing = $marked && $this->Dialect->mark(1) !== $this->Dialect->mark(2);
      $projections = [];

      if ($sharing) {
         $this->sharing = true;
      }

      $select = 'SELECT';

      if ($this->distincts !== []) {
         $distincts = [];

         foreach ($this->distincts as $distinct) {
            $column = $this->tableAliases === [] ? $distinct : $this->target($distinct, exact: false);
            $distincts[] = $marked ? $this->write($column, $parameters) : $column;
         }

         $list = implode(', ', $distincts);
         $select = "SELECT DISTINCT ON ({$list})";
      }
      else if ($this->distinct) {
         $select = 'SELECT DISTINCT';
      }

      foreach ($this->columns as $index => $column) {
         $projected = $this->projections[$index] ?? null;

         if ($projected !== null) {
            $query = $this->embed($projected['query'], $parameters);
            $projections[] = "({$query}) AS {$projected['alias']}";

            continue;
         }

         $aggregation = $this->aggregations[$index] ?? null;

         if ($aggregation === null) {
            $projection = $this->render($column);
            $projections[] = $marked ? $this->write($projection, $parameters) : $projection;

            continue;
         }

         // @ An aggregate without its own alias still honours an `alias()` registered
         //   on its text as an `Expression`.
         $projection = $this->summarize(
            $aggregation['aggregate'],
            $this->target($aggregation['column'], exact: false),
            $aggregation['alias'] ?? $this->expressionAliases[$column] ?? null,
            $aggregation['distinct']
         );
         $projections[] = $marked ? $this->write($projection, $parameters) : $projection;
      }

      if ($sharing) {
         $this->sharing = false;
      }

      // ! After the projections: values are bound in the order of the text.
      $table = $this->derive($parameters);

      $columns = $projections === [] ? '*' : implode(', ', $projections);
      $SQL = "{$select} {$columns} FROM {$table}";

      foreach ($this->joins as $Join) {
         $table = $this->render($Join['table'], table: true);
         $table = $marked ? $this->write($table, $parameters) : $table;

         if ($Join['operator'] === null) {
            /** @var array<int,Predicate|PredicateExists|PredicateGroup> $predicates */
            $predicates = $Join['filters'];
            $on = $this->combine($predicates, $parameters, joining: true);
         }
         else {
            $left = $Join['left'];
            $right = $Join['right'];

            if ($this->tableAliases !== []) {
               $left = $this->target($left, exact: false);
               $right = $this->target($right, exact: false);
            }

            if ($Join['operator'] === Operators::Distinct || $Join['operator'] === Operators::NotDistinct) {
               $on = $this->Dialect->differ($left, $right, $Join['operator'] === Operators::NotDistinct);
            }
            else {
               $on = "{$left} {$Join['operator']->value} {$right}";
            }

            $on = $marked ? $this->write($on, $parameters) : $on;
         }

         $SQL = "{$SQL} {$Join['join']->value} {$table} ON {$on}";
      }

      if ($this->filters !== []) {
         $filters = $this->combine($this->filters, $parameters);
         $SQL = "{$SQL} WHERE {$filters}";
      }

      if ($sharing) {
         $this->sharing = true;
      }

      if ($this->groups !== []) {
         $groups = implode(', ', $this->refer($this->groups));
         $groups = $marked ? $this->write($groups, $parameters) : $groups;
         $SQL = "{$SQL} GROUP BY {$groups}";
      }

      if ($this->havings !== []) {
         $havings = $this->combine(
            $this->havings,
            $parameters,
            aliasing: $this->Dialect->check(Capabilities::Alias)
         );
         $SQL = "{$SQL} HAVING {$havings}";
      }

      if ($this->orders !== []) {
         $orders = [];

         foreach ($this->orders as $Order) {
            $column = $this->target($Order['column']);
            $orders[] = $this->Dialect->order($column, $Order['order'], $Order['nulls']);
         }

         // @ Written after the dialect: MySQL names the column twice to place nulls.
         $ordered = implode(', ', $orders);
         $ordered = $marked ? $this->write($ordered, $parameters) : $ordered;
         $SQL = "{$SQL} ORDER BY {$ordered}";
      }

      // @ Row slicing is dialect-specific text: only PostgreSQL takes OFFSET on
      //   its own, and the row count MySQL and SQLite require in its place is a
      //   different sentinel in each. Deciding it here emitted SQL two of the
      //   three dialects reject outright.
      if ($this->limited !== null || $this->skipping || $this->Dialect->paginated === false) {
         $SQL = "{$SQL}{$this->cut($parameters, strlen($SQL))}";
      }

      if ($this->Lock !== null) {
         $tables = [];

         foreach ($this->lockings as $Locking) {
            $tables[] = $this->tableAliases[$Locking['table']] ?? $Locking['name'];
         }

         $SQL = "{$SQL} {$this->Dialect->lock($this->Lock, $this->Wait, $tables)}";
      }

      return $SQL;
   }

   /**
    * Compile INSERT SQL.
    *
    * @param array<int,mixed> $parameters
    */
   private function create (array &$parameters): string
   {
      $columns = implode(', ', array_keys($this->assignments));
      $rows = [];
      $count = $this->measure();
      $assignments = array_values($this->assignments);

      for ($row = 0; $row < $count; $row++) {
         $values = [];

         foreach ($assignments as $Values) {
            $value = $Values[$row];
            $values[] = is_object($value)
               ? $this->bind($parameters, $value)
               : $this->Dialect->bind($value, $parameters);
         }

         $placeholders = implode(', ', $values);
         $rows[] = "({$placeholders})";
      }

      $values = implode(', ', $rows);
      $table = $this->table ?? '';
      $conflict = $this->resolve($parameters);
      $SQL = "INSERT INTO {$this->render($table, table: true)} ({$columns}) VALUES {$values}{$conflict}";

      return $this->emit($SQL, $parameters);
   }

   /**
    * Compile UPDATE SQL.
    *
    * @param array<int,mixed> $parameters
    */
   private function change (array &$parameters): string
   {
      $sets = [];

      foreach ($this->assignments as $column => $Values) {
         if (count($Values) !== 1) {
            throw new InvalidArgumentException('SQL update set values must be singular.');
         }

         $value = $Values[0];
         $placeholder = is_object($value)
            ? $this->bind($parameters, $value)
            : $this->Dialect->bind($value, $parameters);
         $sets[] = "{$column} = {$placeholder}";
      }

      $assignments = implode(', ', $sets);
      $filters = $this->combine($this->filters, $parameters);

      $table = $this->table ?? '';
      $SQL = "UPDATE {$this->render($table, table: true)} SET {$assignments} WHERE {$filters}";

      return $this->emit($SQL, $parameters);
   }

   /**
    * Compile DELETE SQL.
    *
    * @param array<int,mixed> $parameters
    */
   private function remove (array &$parameters): string
   {
      $filters = $this->combine($this->filters, $parameters);

      $table = $this->table ?? '';
      $SQL = "DELETE FROM {$this->render($table, table: true)} WHERE {$filters}";

      return $this->emit($SQL, $parameters);
   }

   /**
    * Validate the current builder state.
    */
   private function guard (): void
   {
      if ($this->table === null && $this->Source === null) {
         throw new InvalidArgumentException('SQL builder requires a table.');
      }

      // ?:
      if ($this->Mode === Modes::Select) {
         return;
      }

      if ($this->table === null) {
         throw new InvalidArgumentException('SQL derived tables are only valid for SELECT.');
      }

      if ($this->Expressions !== [] && str_starts_with($this->table, "\0")) {
         throw new InvalidArgumentException('SQL insert/update/delete table cannot be an expression with bound values.');
      }

      if ($this->Mode !== Modes::Delete && $this->assignments === []) {
         throw new InvalidArgumentException('SQL insert/update requires at least one set value.');
      }

      if ($this->Mode !== Modes::Insert) {
         if ($this->filters === []) {
            throw new InvalidArgumentException('SQL update/delete requires at least one filter.');
         }

         // ? Clauses these statements do not write: dropped, the statement would
         //   run on every row the filters alone match.
         $clause = match (true) {
            $this->joins !== [] => 'join()',
            $this->groups !== [] => 'group()',
            $this->havings !== [] => 'having()',
            $this->orders !== [] => 'order()',
            $this->limited !== null => 'limit()',
            $this->offset > 0 => 'skip()',
            $this->Lock !== null => 'lock()',
            default => null,
         };

         if ($clause !== null) {
            throw new InvalidArgumentException("SQL update/delete does not take {$clause}.");
         }
      }
   }

   /**
    * Bind one parameter value and return its positional placeholder.
    *
    * @param array<int,mixed> $parameters
    */
   private function bind (array &$parameters, mixed $value): string
   {
      if ($value instanceof Expression) {
         return $this->express($value, $parameters);
      }

      // ? The operators that take a subquery embed it; anywhere else it would
      //   reach the driver as a value.
      if ($value instanceof self || $value instanceof Query) {
         throw new InvalidArgumentException('SQL value cannot be a subquery.');
      }

      return $this->Dialect->bind($value, $parameters);
   }

   /**
    * Write one expression, binding its values.
    *
    * On numbered placeholders a selected expression keeps its numbers in
    * `GROUP BY`, `HAVING` and `ORDER BY`, so that the server sees the same one.
    * Anywhere else the values are bound again: two columns that take equal
    * expressions may give their values different types.
    *
    * @param array<int,mixed> $parameters
    */
   private function express (Expression $Expression, array &$parameters, null|int $number = null): string
   {
      if ($this->Mode === Modes::Select) {
         $this->embedded[] = $Expression->SQL;
      }

      // ?:
      if ($Expression->values === []) {
         return $Expression->SQL;
      }

      if ($this->sharing) {
         $number ??= $this->numbers[$this->sign($Expression)] ?? null;
      }

      // ?:
      if ($this->sharing === false || $number === null) {
         return $this->Dialect->express($Expression->SQL, $Expression->values, $parameters);
      }

      // :
      return $this->expressed[$number] ??= $this->Dialect->express($Expression->SQL, $Expression->values, $parameters);
   }

   /**
    * Number one expression with bound values: the same text with the same
    * values is the same expression.
    */
   private function register (Expression $Expression): int
   {
      $key = $this->sign($Expression);

      // ?:
      if (isset($this->numbers[$key])) {
         return $this->numbers[$key];
      }

      $number = count($this->Expressions);
      $this->Expressions[] = $Expression;
      $this->numbers[$key] = $number;

      // :
      return $number;
   }

   /**
    * Sign one expression by its text and its values, types included. A date
    * is the object itself, which the numbered expression keeps alive.
    */
   private function sign (Expression $Expression): string
   {
      $values = $Expression->values;

      foreach ($values as $index => $value) {
         if (is_object($value)) {
            $values[$index] = [spl_object_id($value)];
         }
         // @ Its bytes: the text of a float follows `serialize_precision`
         else if (is_float($value)) {
            $values[$index] = ['float', pack('e', $value)];
         }
      }

      // :
      return serialize([$Expression->SQL, $values]);
   }

   /**
    * Name the alias of one selected expression with bound values.
    */
   private function name (Expression $Expression): null|string
   {
      // ?
      if ($this->expressionAliases === [] || $Expression->values === []) {
         return null;
      }

      $number = $this->numbers[$this->sign($Expression)] ?? null;
      $token = "\0{$number}\0";
      $target = $this->target($token);

      // :
      return $number === null || $target === $token ? null : $target;
   }

   /**
    * Write the expressions whose tokens one compiled text holds, in its order.
    *
    * @param array<int,mixed> $parameters
    */
   private function write (string $text, array &$parameters): string
   {
      // ?:
      if ($this->Expressions === [] || str_contains($text, "\0") === false) {
         return $text;
      }

      return (string) preg_replace_callback(
         '/\0(\d+)\0/',
         function (array $matches) use (&$parameters): string {
            $number = (int) $matches[1];

            return $this->express($this->Expressions[$number], $parameters, $number);
         },
         $text
      );
   }

   /**
    * Compile the row-slicing clause, bound when the dialect can.
    *
    * @param array<int,mixed> $parameters
    * @param int $length The length of the text before it.
    */
   private function cut (array &$parameters, int $length): string
   {
      $this->counted = null;
      $this->skipped = null;
      $this->placed = null;

      // ?: A dialect that overrides only `slice()` keeps the text it writes
      if ($this->Dialect->paginated === false) {
         return $this->Dialect->slice($this->limited, $this->offset);
      }

      $from = count($parameters);
      $SQL = $this->Dialect->paginate($this->limited, $this->skipping ? $this->offset : null, $parameters);
      $bound = count($parameters) - $from;

      // @ The row count is bound first and the offset last.
      if ($this->limited !== null && ($bound === 2 || ($bound === 1 && $this->skipping === false))) {
         $this->counted = $from;
      }

      if ($bound > 0 && $this->skipping) {
         $this->skipped = $from + $bound - 1;
      }

      // @ A row count kept in the text: `Query::slice()` writes another there.
      if ($this->limited !== null && $this->counted === null) {
         $text = " LIMIT {$this->limited}";

         if (str_starts_with($SQL, $text) && ($SQL[strlen($text)] ?? ' ') === ' ') {
            $this->placed = $length + 7;
         }
      }

      // :
      return $SQL;
   }

   /**
    * Quote the last segment of one table name: `OF` takes no schema.
    */
   private function shorten (BackedEnum|Stringable $Table): string
   {
      $name = $Table instanceof BackedEnum ? (string) $Table->value : (string) $Table;
      $dot = strrpos($name, '.');

      // ?:
      if ($Table instanceof Expression || $dot === false) {
         return $this->identify($Table, naming: true);
      }

      // :
      return $this->identify(new Identifier(substr($name, $dot + 1)));
   }

   /**
    * Compile one aggregate call: `FUNC([DISTINCT ]column)[ AS alias]`.
    */
   private function summarize (Aggregates $Aggregate, string $column, null|string $alias, bool $distinct): string
   {
      $argument = $distinct ? "DISTINCT {$column}" : $column;
      $expression = "{$Aggregate->value}({$argument})";

      if ($alias === null) {
         return $expression;
      }

      return "{$expression} AS {$alias}";
   }

   /**
    * Render one aliased identifier reference when present.
    */
   private function target (string $identifier, bool $exact = true): string
   {
      // ? An alias exists in the statement only when its column is selected.
      if (
         $exact
         && ($this->columnAliases !== [] || $this->expressionAliases !== [])
         && in_array($identifier, $this->columns, true)
      ) {
         $alias = $this->columnAliases[$identifier] ?? $this->expressionAliases[$identifier] ?? null;

         if ($alias !== null) {
            return $alias;
         }
      }

      foreach ($this->tableAliases as $source => $alias) {
         $prefix = "{$source}.";

         if (str_starts_with($identifier, $prefix)) {
            $suffix = substr($identifier, strlen($prefix));

            return "{$alias}.{$suffix}";
         }
      }

      return $identifier;
   }

   /**
    * Spawn one nested builder with the current dialect.
    */
   private function spawn (): self
   {
      return new self($this->Dialect);
   }

   /**
    * Measure and validate INSERT row count.
    */
   private function measure (): int
   {
      $count = null;

      foreach ($this->assignments as $Values) {
         $size = count($Values);

         if ($count === null) {
            $count = $size;

            continue;
         }

         if ($count !== $size) {
            throw new InvalidArgumentException('SQL insert set columns must have the same value count.');
         }
      }

      return $count ?? 0;
   }

   /**
    * Compile the conflict handling of an INSERT when configured.
    *
    * @param array<int,mixed> $parameters
    */
   private function resolve (array &$parameters): string
   {
      if ($this->reconciliation !== null) {
         return $this->Dialect->reconcile(
            $this->assignments,
            $this->reconciliation['targets'],
            $this->reconciliation['updates'],
            $this->reconciliation['predicate'],
            $parameters,
            $this->reconciliation['constraint'],
            $this->reconciliation['condition']
         );
      }

      return $this->Dialect->upsert($this->assignments, $this->conflicts);
   }

   /**
    * Embed and merge one subquery into the current parameter list.
    *
    * @param array<int,mixed> $parameters
    */
   private function embed (self|Query $Embedded, array &$parameters): string
   {
      // @ A builder has already classified its own text; a compiled query is raw,
      //   and its flag is not read: `false` is what one written by hand has.
      if ($Embedded instanceof self) {
         $Query = $Embedded->compile($this->Dialect);

         // ?: Nothing left to classify in it
         if ($Query->raws === []) {
            $this->effective = $this->effective || $Query->reading === false;
         }
         else {
            $this->embedded = [...$this->embedded, ...$Query->raws];
         }
      }
      else {
         if ($Embedded->Followers !== []) {
            throw new InvalidArgumentException('SQL subquery cannot carry follow-up statements.');
         }

         $Query = $Embedded;
         $this->embedded[] = $Query->SQL;
      }

      $offset = count($parameters);
      $SQL = $this->Dialect->rebase($Query->SQL, $offset);

      foreach ($Query->parameters as $parameter) {
         $parameters[] = $parameter;
      }

      return $SQL;
   }

   /**
    * Compile common table expressions before the main statement.
    *
    * @param array<int,mixed> $parameters
    */
   private function prepend (array &$parameters): string
   {
      $ctes = [];
      $recursive = false;

      foreach ($this->ctes as $Cte) {
         $query = $this->embed($Cte['query'], $parameters);
         // @ The one place where a text inside a SELECT may write.
         $this->effective = $this->effective
            || ($Cte['query'] instanceof Query && Classifier::change($Cte['query']->SQL));
         $ctes[] = "{$Cte['name']} AS ({$query})";
         $recursive = $recursive || $Cte['recursive'];
      }

      $prefix = implode(', ', $ctes);
      $with = $recursive ? 'WITH RECURSIVE' : 'WITH';

      return "{$with} {$prefix} ";
   }

   /**
    * Compile the SELECT source table or derived subquery.
    *
    * @param array<int,mixed> $parameters
    */
   private function derive (array &$parameters): string
   {
      if ($this->Source === null) {
         $table = $this->render($this->table ?? '', true);

         return $this->Expressions === [] ? $table : $this->write($table, $parameters);
      }

      $query = $this->embed($this->Source, $parameters);
      $alias = $this->sourceAlias ?? '';

      return "({$query}) AS {$alias}";
   }

   /**
    * Escape SQL LIKE wildcards and wrap one literal match pattern.
    */
   private function escape (string $value, Matches $Match): string
   {
      if (
         $Match === Matches::Insensitive
         || $Match === Matches::Like
         || $Match === Matches::Text
      ) {
         return $value;
      }

      $escaped = strtr($value, [
         '!' => '!!',
         '%' => '!%',
         '_' => '!_',
      ]);

      return match ($Match) {
         Matches::Contains, Matches::ContainsInsensitive => "%{$escaped}%",
         Matches::EndsWith, Matches::EndsWithInsensitive => "%{$escaped}",
         Matches::StartsWith, Matches::StartsWithInsensitive => "{$escaped}%",
      };
   }

   /**
    * Append RETURNING output columns when configured.
    *
    * @param array<int,mixed> $parameters
    */
   private function emit (string $SQL, array &$parameters): string
   {
      if ($this->outputs === []) {
         return $SQL;
      }

      $outputs = [];

      foreach ($this->map($this->outputs) as $output) {
         $outputs[] = $this->write($output, $parameters);
      }

      return $this->Dialect->output($SQL, $outputs);
   }
}
