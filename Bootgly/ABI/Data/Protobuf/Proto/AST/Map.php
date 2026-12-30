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
 * Immutable AST node for a proto3 `map<K, V>` field.
 */
final class Map
{
   // * Config
   /** Map field identifier as declared in `.proto`. */
   public readonly string $name;
   /** Proto3 field number (`1..536870911`, excluding `19000..19999`). */
   public readonly int $number;
   /** Raw key scalar type name. */
   public readonly string $keyType;
   /** Raw value type token as written in `.proto`. */
   public readonly string $valueType;
   /** Resolved value scalar name or fully-qualified symbol, or `''` before resolution. */
   public readonly string $resolvedValueType;
   /**
    * Resolved value kind (`'scalar'`, `'message'`, `'enum'`, or `''` before resolution).
    *
    * @var ''|'enum'|'message'|'scalar'
    */
   public readonly string $resolvedValueKind;
   /** Whether `[deprecated = true]` was declared. */
   public readonly bool $deprecated;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Field identifier.
    * @param int $number Proto3 field number.
    * @param string $keyType Map key scalar type name.
    * @param string $valueType Raw map value type reference.
    * @param string $resolvedValueType Resolved value scalar or FQ symbol.
    * @param ''|'enum'|'message'|'scalar' $resolvedValueKind Resolved value kind.
    * @param bool $deprecated Whether deprecated.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      int $number,
      string $keyType,
      string $valueType,
      string $resolvedValueType = '',
      string $resolvedValueKind = '',
      bool $deprecated = false,
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->number = $number;
      $this->keyType = $keyType;
      $this->valueType = $valueType;
      $this->resolvedValueType = $resolvedValueType;
      $this->resolvedValueKind = $resolvedValueKind;
      $this->deprecated = $deprecated;
      $this->line = $line;
      $this->column = $column;
   }
}
