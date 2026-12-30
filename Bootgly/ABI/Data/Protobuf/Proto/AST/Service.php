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
 * Immutable AST node for a proto3 `service` declaration.
 */
final class Service
{
   // * Config
   /** Unqualified service identifier. */
   public readonly string $name;
   /** Fully-qualified proto3 service name (without leading `.`). */
   public readonly string $fullName;
   /**
    * RPC method declarations in source order.
    *
    * @var list<Method>
    */
   public readonly array $Methods;
   /** 1-based source line of declaration. */
   public readonly int $line;
   /** 1-based source column of declaration. */
   public readonly int $column;


   /**
    * @param string $name Unqualified service identifier.
    * @param string $fullName Fully-qualified service name.
    * @param list<Method> $Methods RPC methods.
    * @param int $line 1-based source line.
    * @param int $column 1-based source column.
    */
   public function __construct (
      string $name,
      string $fullName,
      array $Methods = [],
      int $line = 0,
      int $column = 0,
   )
   {
      // * Config
      $this->name = $name;
      $this->fullName = $fullName;
      $this->Methods = $Methods;
      $this->line = $line;
      $this->column = $column;
   }
}
