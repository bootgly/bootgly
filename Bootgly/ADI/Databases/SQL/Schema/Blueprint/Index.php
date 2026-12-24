<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Blueprint;


use function array_values;
use function trim;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder\Expression;


/**
 * Table index definition.
 */
class Index
{
   // * Config
   public private(set) string $table;
   /** @var array<int,string> */
   public private(set) array $columns;
   public private(set) string $name;
   public private(set) bool $unique;
   public private(set) null|string|Expression $where = null;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param array<int,string> $columns
    */
   public function __construct (
      string $table,
      array $columns,
      null|string $name = null,
      bool $unique = false,
      null|string|Expression $where = null
   )
   {
      $columns = array_values($columns);

      if ($columns === []) {
         throw new InvalidArgumentException('Index requires at least one column.');
      }

      foreach ($columns as $column) {
         if (trim($column) === '') {
            throw new InvalidArgumentException('Index column name cannot be empty.');
         }
      }

      if ($name !== null && trim($name) === '') {
         throw new InvalidArgumentException('Index name cannot be empty.');
      }

      if ($where !== null && trim((string) $where) === '') {
         throw new InvalidArgumentException('Index predicate cannot be empty.');
      }

      // * Config
      $this->table = $table;
      $this->columns = $columns;
      $this->name = $name ?? $this->build($table, $columns, $unique);
      $this->unique = $unique;
      $this->where = $where;
   }

   /**
    * Build the conventional index name.
    *
    * @param array<int,string> $columns
    */
   private function build (string $table, array $columns, bool $unique): string
   {
      $type = $unique ? 'unique' : 'index';

      return Identifier::compose([$table, ...$columns, $type]);
   }
}
