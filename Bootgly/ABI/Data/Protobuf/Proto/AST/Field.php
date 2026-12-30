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
 * Immutable AST node for a proto3 scalar, enum, message, repeated, optional,
 * or oneof-member field.
 */
final class Field
{
   // * Config
   /** Field identifier as declared in `.proto`. */
   public readonly string $name;
   /** Proto3 field number (`1..536870911`, excluding `19000..19999`). */
   public readonly int $number;
   /** Raw type token as written in `.proto`. */
   public readonly string $type;
   /** Resolved scalar name or fully-qualified symbol (without leading `.`), or `''` before resolution. */
   public readonly string $resolvedType;
   /**
    * Resolved type kind (`'scalar'`, `'message'`, `'enum'`, or `''` before resolution).
    *
    * @var ''|'enum'|'message'|'scalar'
    */
   public readonly string $resolvedKind;
   /** Whether the field is declared `repeated`. */
   public readonly bool $repeated;
   /** Whether the field is declared `optional`. */
   public readonly bool $optional;
   /** Explicit `[packed = true|false]` option value, or `null` for proto3 default. */
   public readonly null|bool $packed;
   /** Whether `[deprecated = true]` was declared. */
   public readonly bool $deprecated;
   /** Owning `oneof` group name, or `null` for regular fields. */
   public readonly null|string $oneof;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Field name.
    * @param int $number Proto3 field number.
    * @param string $type Raw type reference.
    * @param string $resolvedType Resolved scalar or fully-qualified symbol.
    * @param ''|'enum'|'message'|'scalar' $resolvedKind Resolved kind.
    * @param bool $repeated Whether repeated.
    * @param bool $optional Whether explicitly optional.
    * @param null|bool $packed Explicit packed option, or `null`.
    * @param bool $deprecated Whether deprecated.
    * @param null|string $oneof Owning oneof group name, or `null`.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      int $number,
      string $type,
      string $resolvedType = '',
      string $resolvedKind = '',
      bool $repeated = false,
      bool $optional = false,
      null|bool $packed = null,
      bool $deprecated = false,
      null|string $oneof = null,
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->number = $number;
      $this->type = $type;
      $this->resolvedType = $resolvedType;
      $this->resolvedKind = $resolvedKind;
      $this->repeated = $repeated;
      $this->optional = $optional;
      $this->packed = $packed;
      $this->deprecated = $deprecated;
      $this->oneof = $oneof;
      $this->line = $line;
      $this->column = $column;
   }
}
