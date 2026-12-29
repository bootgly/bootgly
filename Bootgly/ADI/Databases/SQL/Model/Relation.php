<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Model;


use function array_is_list;
use function count;
use function is_array;
use function is_string;
use function trim;
use Attribute;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Model\Auxiliaries\Relations;


/**
 * Entity relationship mapping metadata.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class Relation
{
   // * Config
   public private(set) Relations $Type;
   /** @var class-string */
   public private(set) string $target;
   public private(set) string $local;
   public private(set) string $foreign;
   public private(set) null|string $table;
   public private(set) null|string $pivotLocal;
   public private(set) null|string $pivotForeign;
   public private(set) null|string $name;
   public private(set) bool $lazy;
   /** @var array<string,array{order:Orders,nulls:null|Nulls}> */
   public private(set) array $order = [];

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param class-string $target
    * @param array<string,Orders|array{0:Orders,1?:null|Nulls}> $order
    */
   public function __construct (
      Relations $Type,
      string $target,
      string $local,
      string $foreign,
      null|string $table = null,
      null|string $pivotLocal = null,
      null|string $pivotForeign = null,
      null|string $name = null,
      bool $lazy = false,
      array $order = []
   )
   {
      if ($local === '' || $foreign === '') {
         throw new InvalidArgumentException('ORM relation keys cannot be empty.');
      }

      if ($name === '') {
         throw new InvalidArgumentException('ORM relation name cannot be empty.');
      }

      // * Config
      $this->Type = $Type;
      $this->target = $target;
      $this->local = $local;
      $this->foreign = $foreign;
      $this->table = $table;
      $this->pivotLocal = $pivotLocal;
      $this->pivotForeign = $pivotForeign;
      $this->name = $name;
      $this->lazy = $lazy;
      $this->order = $order === [] ? [] : $this->normalize($order);
   }

   /**
    * Validate and normalize relation ORDER BY declarations.
    *
    * @param array<mixed,mixed> $order
    * @return array<string,array{order:Orders,nulls:null|Nulls}>
    */
   private function normalize (array $order): array
   {
      $normalized = [];

      foreach ($order as $column => $spec) {
         if (is_string($column) === false || trim($column) === '') {
            throw new InvalidArgumentException('ORM relation order column must be a non-empty string.');
         }

         if ($spec instanceof Orders) {
            $normalized[$column] = [
               'order' => $spec,
               'nulls' => null,
            ];

            continue;
         }

         if (
            is_array($spec)
            && array_is_list($spec)
            && (count($spec) === 1 || count($spec) === 2)
            && $spec[0] instanceof Orders
            && (($spec[1] ?? null) === null || $spec[1] instanceof Nulls)
         ) {
            $normalized[$column] = [
               'order' => $spec[0],
               'nulls' => $spec[1] ?? null,
            ];

            continue;
         }

         throw new InvalidArgumentException(
            'ORM relation order must map column names to Orders or [Orders, Nulls].'
         );
      }

      return $normalized;
   }
}
