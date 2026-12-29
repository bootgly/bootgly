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

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;


/**
 * Table-level primary or unique key constraint definition.
 */
class Key
{
   // * Config
   public private(set) string $table;
   public private(set) Keys $Type;
   /** @var array<int,string> */
   public private(set) array $columns;
   public private(set) null|string $name;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param array<int,string> $columns
    */
   public function __construct (
      string $table,
      Keys $Type,
      array $columns,
      null|string $name = null
   )
   {
      $columns = array_values($columns);

      if ($columns === []) {
         throw new InvalidArgumentException('Table key constraint requires at least one column.');
      }

      foreach ($columns as $column) {
         if (trim($column) === '') {
            throw new InvalidArgumentException('Table key column name cannot be empty.');
         }
      }

      if ($name !== null && trim($name) === '') {
         throw new InvalidArgumentException('Constraint name cannot be empty.');
      }

      // * Config
      $this->table = $table;
      $this->Type = $Type;
      $this->columns = $columns;
      $this->name = $name ?? ($Type === Keys::Unique ? $this->build($table, $columns) : null);
   }

   /**
    * Build the conventional unique constraint name.
    *
    * @param array<int,string> $columns
    */
   private function build (string $table, array $columns): string
   {
      return Identifier::compose([$table, ...$columns, 'unique']);
   }
}
