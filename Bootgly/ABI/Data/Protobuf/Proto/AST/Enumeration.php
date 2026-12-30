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
 * Immutable AST node for a proto3 `enum` declaration.
 */
final class Enumeration
{
   // * Config
   /** Unqualified enum identifier. */
   public readonly string $name;
   /** Fully-qualified proto3 symbol name (without leading `.`). */
   public readonly string $fullName;
   /**
    * Declared enum values in source order.
    *
    * @var list<array{name:string,number:int}>
    */
   public readonly array $values;
   /** Whether `option allow_alias = true;` was declared on this enum. */
   public readonly bool $allowAlias;
   /**
    * Reserved numeric ranges (`[start, end]` inclusive).
    *
    * @var list<array{0:int,1:int}>
    */
   public readonly array $reservedNumbers;
   /**
    * Reserved value identifiers.
    *
    * @var list<string>
    */
   public readonly array $reservedNames;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Unqualified enum identifier.
    * @param string $fullName Fully-qualified symbol name.
    * @param list<array{name:string,number:int}> $values Declared enum values.
    * @param bool $allowAlias Whether alias numeric values are permitted.
    * @param list<array{0:int,1:int}> $reservedNumbers Reserved inclusive ranges.
    * @param list<string> $reservedNames Reserved value names.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      string $fullName,
      array $values = [],
      bool $allowAlias = false,
      array $reservedNumbers = [],
      array $reservedNames = [],
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->fullName = $fullName;
      $this->values = $values;
      $this->allowAlias = $allowAlias;
      $this->reservedNumbers = $reservedNumbers;
      $this->reservedNames = $reservedNames;
      $this->line = $line;
      $this->column = $column;
   }
}
