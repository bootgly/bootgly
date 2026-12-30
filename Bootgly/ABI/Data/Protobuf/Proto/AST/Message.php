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
 * Immutable AST node for a proto3 `message` declaration (top-level or nested).
 */
final class Message
{
   // * Config
   /** Unqualified message identifier. */
   public readonly string $name;
   /** Fully-qualified proto3 symbol name (without leading `.`). */
   public readonly string $fullName;
   /**
    * Non-oneof regular and repeated fields in source order.
    *
    * @var list<Field>
    */
   public readonly array $Fields;
   /**
    * Map fields in source order.
    *
    * @var list<Map>
    */
   public readonly array $Maps;
   /**
    * Oneof groups in source order.
    *
    * @var list<OneOf>
    */
   public readonly array $OneOfs;
   /**
    * Nested message declarations in source order.
    *
    * @var list<Message>
    */
   public readonly array $Messages;
   /**
    * Nested enum declarations in source order.
    *
    * @var list<Enumeration>
    */
   public readonly array $Enums;
   /**
    * Reserved field-number ranges (`[start, end]` inclusive).
    *
    * @var list<array{0:int,1:int}>
    */
   public readonly array $reservedNumbers;
   /**
    * Reserved field names.
    *
    * @var list<string>
    */
   public readonly array $reservedNames;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Unqualified message identifier.
    * @param string $fullName Fully-qualified symbol name.
    * @param list<Field> $Fields Regular and repeated fields.
    * @param list<Map> $Maps Map fields.
    * @param list<OneOf> $OneOfs Oneof groups.
    * @param list<Message> $Messages Nested messages.
    * @param list<Enumeration> $Enums Nested enums.
    * @param list<array{0:int,1:int}> $reservedNumbers Reserved inclusive ranges.
    * @param list<string> $reservedNames Reserved field names.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      string $fullName,
      array $Fields = [],
      array $Maps = [],
      array $OneOfs = [],
      array $Messages = [],
      array $Enums = [],
      array $reservedNumbers = [],
      array $reservedNames = [],
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->fullName = $fullName;
      $this->Fields = $Fields;
      $this->Maps = $Maps;
      $this->OneOfs = $OneOfs;
      $this->Messages = $Messages;
      $this->Enums = $Enums;
      $this->reservedNumbers = $reservedNumbers;
      $this->reservedNames = $reservedNames;
      $this->line = $line;
      $this->column = $column;
   }
}
