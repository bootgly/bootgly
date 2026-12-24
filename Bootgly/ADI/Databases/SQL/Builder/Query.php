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


use function strspn;
use function substr_replace;
use InvalidArgumentException;
use Stringable;


/**
 * Compiled SQL query and ordered parameters.
 */
class Query implements Stringable
{
   // * Config
   public private(set) string $SQL;
   /** @var array<int,mixed> */
   public private(set) array $parameters;
   /**
    * Follow-up statements compiled together with this query (e.g. indexes
    * declared inside `Schema::create()` on dialects that emit `CREATE INDEX`
    * separately). Executed in order by the migration and seed runners;
    * refused by `query()`.
    *
    * @var array<int,self>
    */
   public private(set) array $Followers = [];

   // * Data
   // ...

   // * Metadata
   /**
    * Whether the query only reads, so that a replica may answer it. The texts
    * it embeds are read once, when somebody asks.
    */
   public bool $reading {
      get => $this->raws === [] ? $this->read : $this->classify();
   }
   private bool $read;
   /**
    * Texts the builder did not write and nobody has classified yet.
    *
    * @var array<int,string>
    */
   public private(set) array $raws = [];
   // @ Positions in `$parameters` of the bound row count and offset.
   private null|int $limit = null;
   private null|int $offset = null;
   // @ Position in `$SQL` of a row count the dialect keeps in the text.
   private null|int $place = null;


   /**
    * @param array<int,mixed> $parameters
    * @param null|int $limit Position in `$parameters` of the bound row count.
    * @param null|int $offset Position in `$parameters` of the bound offset.
    * @param null|int $place Position in `$sql` of a row count written as text.
    * @param array<int,string> $raws Texts in `$sql` that decide with `$reading`.
    * @param array<int,self> $Followers Follow-up statements to run in order after this one.
    */
   public function __construct (
      string $sql,
      array $parameters = [],
      bool $reading = false,
      null|int $limit = null,
      null|int $offset = null,
      null|int $place = null,
      array $raws = [],
      array $Followers = []
   )
   {
      // * Config
      $this->SQL = $sql;
      $this->parameters = $parameters;

      // * Metadata
      $this->read = $reading;

      if ($Followers !== []) {
         // @@ Flatten nested followers so every entry is a single runnable statement.
         foreach ($Followers as $Follower) {
            $this->adopt($Follower);
         }
      }

      if ($this->read && $raws !== []) {
         $this->raws = $raws;
      }

      if ($limit !== null) {
         $this->limit = $limit;
      }

      if ($offset !== null) {
         $this->offset = $offset;
      }

      if ($place !== null) {
         $this->place = $place;
      }
   }

   /**
    * Take another slice of rows without compiling again.
    *
    * Returns a copy whose row count and offset are the given ones; a value
    * left out keeps the compiled one. Another offset keeps the SQL text;
    * another row count keeps it on MySQL, and is written in it on PostgreSQL
    * and SQLite. The query must have been compiled with the clause it is given
    * a value for: `limit()` for the row count, `skip()` or the offset of
    * `limit()` — zero included — for the offset.
    */
   public function slice (null|int $count = null, null|int $offset = null): static
   {
      // ?
      if ($this->Followers !== []) {
         throw new InvalidArgumentException('SQL query with followers cannot be sliced.');
      }

      if (($count !== null && $count < 0) || ($offset !== null && $offset < 0)) {
         throw new InvalidArgumentException('SQL limit and offset must be non-negative integers.');
      }

      if ($count !== null && $this->limit === null && $this->place === null) {
         throw new InvalidArgumentException('SQL query was compiled with no row count: call limit() on the builder.');
      }

      if ($offset !== null && $this->offset === null) {
         throw new InvalidArgumentException('SQL query was compiled with no bound offset: call skip() on the builder, zero included.');
      }

      // @
      $Query = clone $this;

      if ($count !== null && $this->limit !== null) {
         $Query->parameters[$this->limit] = $count;
      }
      else if ($count !== null && $this->place !== null) {
         $Query->SQL = substr_replace(
            $this->SQL,
            (string) $count,
            $this->place,
            strspn($this->SQL, '0123456789', $this->place)
         );
      }

      if ($offset !== null) {
         $Query->parameters[$this->offset] = $offset;
      }

      // :
      return $Query;
   }

   /**
    * Split this query and its followers into single-statement queries, in order.
    *
    * @return array<int,self>
    */
   public function split (): array
   {
      // ?: Single statement — already runnable on its own.
      if ($this->Followers === []) {
         return [$this];
      }

      $Head = clone $this;
      $Head->Followers = [];

      // :
      return [$Head, ...$this->Followers];
   }

   /**
    * Adopt one follow-up query, flattening any followers it carries.
    */
   private function adopt (self $Follower): void
   {
      foreach ($Follower->split() as $Statement) {
         if ($this->read && $Statement->reading === false) {
            $this->read = false;
         }

         $this->Followers[] = $Statement;
      }
   }

   /**
    * Classify the texts the query embeds, once.
    */
   private function classify (): bool
   {
      $this->read = Classifier::weigh($this->raws) === false;
      $this->raws = [];

      // :
      return $this->read;
   }

   /**
    * Render the compiled SQL string.
    */
   public function __toString (): string
   {
      if ($this->Followers !== []) {
         throw new InvalidArgumentException(
            'SQL query with followers cannot be cast to string: iterate $Query->split() in order.'
         );
      }

      return $this->SQL;
   }
}
