<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto\AST;


/**
 * Immutable AST node for a proto3 `oneof` group inside a `message`.
 */
final class OneOf
{
   // * Config
   /** Oneof group identifier. */
   public readonly string $name;
   /**
    * Member fields belonging to this oneof group in source order.
    *
    * @var list<Field>
    */
   public readonly array $Fields;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Oneof group identifier.
    * @param list<Field> $Fields Member fields.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      array $Fields = [],
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->Fields = $Fields;
      $this->line = $line;
      $this->column = $column;
   }
}
