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


use function array_key_exists;
use function array_values;
use function count;
use function is_array;
use function is_bool;
use function is_string;
use function trim;
use InvalidArgumentException;
use UnexpectedValueException;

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
    * Restore a serialized foreign key reference, backfilling composite lists
    * from v1.5 single-column payloads.
    *
    * @param array<string,mixed> $data
    */
   public function __unserialize (array $data): void
   {
      if (isset($data['origin']) && is_string($data['origin'])) {
         $this->origin = $data['origin'];
      }

      if (isset($data['source']) && is_string($data['source'])) {
         $this->source = $data['source'];
      }

      if (isset($data['sources']) && is_array($data['sources'])) {
         $sources = [];
         foreach ($data['sources'] as $item) {
            if (is_string($item) === false || trim($item) === '') {
               throw new UnexpectedValueException('Foreign key column name must be a non-empty string.');
            }
            $sources[] = $item;
         }
         $this->sources = $sources;
      }

      if (isset($data['table']) && is_string($data['table'])) {
         $this->table = $data['table'];
      }

      if (isset($data['column']) && is_string($data['column'])) {
         $this->column = $data['column'];
      }

      if (isset($data['columns']) && is_array($data['columns'])) {
         $columns = [];
         foreach ($data['columns'] as $item) {
            if (is_string($item) === false || trim($item) === '') {
               throw new UnexpectedValueException('Foreign key column name must be a non-empty string.');
            }
            $columns[] = $item;
         }
         $this->columns = $columns;
      }

      if (isset($data['name']) && is_string($data['name'])) {
         $this->name = $data['name'];
      }

      if (
         array_key_exists('Delete', $data)
         && ($data['Delete'] === null || $data['Delete'] instanceof References)
      ) {
         $this->Delete = $data['Delete'];
      }

      if (
         array_key_exists('Update', $data)
         && ($data['Update'] === null || $data['Update'] instanceof References)
      ) {
         $this->Update = $data['Update'];
      }

      if (isset($data['named']) && is_bool($data['named'])) {
         $this->named = $data['named'];
      }

      // @ Backfill v1.5 single-column payloads whose composite lists are absent or empty.
      if ($this->sources === [] && isset($this->source)) {
         $this->sources = [$this->source];
      }

      if ($this->columns === [] && isset($this->column)) {
         $this->columns = [$this->column];
      }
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
