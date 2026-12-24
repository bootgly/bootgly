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
use function count;
use function is_array;
use function trim;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\References;


/**
 * Foreign key reference definition.
 */
class Reference
{
   // * Config
   public private(set) string $origin;
   public private(set) string $source;
   /** @var array<int,string> */
   public private(set) array $sources = [];
   public private(set) string $table;
   public private(set) string $column;
   /** @var array<int,string> */
   public private(set) array $columns = [];
   public private(set) string $name;

   // * Data
   public private(set) null|References $Delete = null;
   public private(set) null|References $Update = null;

   // * Metadata
   public private(set) bool $named = false;


   /**
    * @param string|array<int,string> $source
    * @param string|array<int,string> $column
    */
   public function __construct (
      string $origin,
      string|array $source,
      string $table,
      string|array $column = 'id',
      null|string $name = null
   )
   {
      $sources = is_array($source) ? array_values($source) : [$source];
      $columns = is_array($column) ? array_values($column) : [$column];

      if ($sources === [] || $columns === []) {
         throw new InvalidArgumentException('Foreign key requires at least one column.');
      }

      if (count($sources) !== count($columns)) {
         throw new InvalidArgumentException('Foreign key source and reference column counts must match.');
      }

      if (trim($table) === '') {
         throw new InvalidArgumentException('Foreign key target table cannot be empty.');
      }

      foreach ($sources as $item) {
         if (trim($item) === '') {
            throw new InvalidArgumentException('Foreign key column name cannot be empty.');
         }
      }

      foreach ($columns as $item) {
         if (trim($item) === '') {
            throw new InvalidArgumentException('Foreign key column name cannot be empty.');
         }
      }

      if ($name !== null && trim($name) === '') {
         throw new InvalidArgumentException('Constraint name cannot be empty.');
      }

      // * Config
      $this->origin = $origin;
      $this->source = $sources[0];
      $this->sources = $sources;
      $this->table = $table;
      $this->column = $columns[0];
      $this->columns = $columns;
      $this->name = $name ?? $this->build($origin, $sources, $table);

      // * Metadata
      $this->named = $name !== null;
   }

   /**
    * Set the ON DELETE action.
    */
   public function delete (References $Reference): self
   {
      $this->Delete = $Reference;

      return $this;
   }

   /**
    * Set the ON UPDATE action.
    */
   public function update (References $Reference): self
   {
      $this->Update = $Reference;

      return $this;
   }

   /**
    * Build the conventional foreign key constraint name.
    *
    * @param array<int,string> $sources
    */
   private function build (string $origin, array $sources, string $table): string
   {
      return Identifier::compose([$origin, ...$sources, $table, 'fk']);
   }
}
