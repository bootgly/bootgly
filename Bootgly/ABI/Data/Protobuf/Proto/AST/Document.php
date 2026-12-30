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
 * Immutable AST root for a single parsed (or resolved) `.proto` document.
 */
final class Document
{
   // * Config
   /** Normalized source file name (e.g. `benchmark.proto`). */
   public readonly string $name;
   /** Declared proto3 package name (e.g. `benchmark.v1`), or `''` if omitted. */
   public readonly string $package;
   /** Declared `option php_namespace = "...";` value, or `null` if omitted. */
   public readonly null|string $phpNamespace;
   /**
    * File-level scalar options keyed by option name.
    *
    * @var array<string,bool|float|int|string>
    */
   public readonly array $options;
   /**
    * Declared import directives in source order.
    *
    * @var list<array{path:string,public:bool}>
    */
   public readonly array $imports;
   /**
    * Top-level enum declarations in source order.
    *
    * @var list<Enumeration>
    */
   public readonly array $Enums;
   /**
    * Top-level message declarations in source order.
    *
    * @var list<Message>
    */
   public readonly array $Messages;
   /**
    * Top-level service declarations in source order.
    *
    * @var list<Service>
    */
   public readonly array $Services;
   /**
    * Source coordinates (`[line, column]`) for each import directive index.
    *
    * @var array<int,array{0:int,1:int}>
    */
   public readonly array $importLocations;


   /**
    * @param string $name Normalized source file name.
    * @param string $package Declared package name, or `''`.
    * @param null|string $phpNamespace Declared `php_namespace` option, or `null`.
    * @param array<string,bool|float|int|string> $options File-level scalar options.
    * @param list<array{path:string,public:bool}> $imports Import directives.
    * @param list<Enumeration> $Enums Top-level enums.
    * @param list<Message> $Messages Top-level messages.
    * @param list<Service> $Services Top-level services.
    * @param array<int,array{0:int,1:int}> $importLocations Line/column per import index.
    */
   public function __construct (
      string $name,
      string $package = '',
      null|string $phpNamespace = null,
      array $options = [],
      array $imports = [],
      array $Enums = [],
      array $Messages = [],
      array $Services = [],
      array $importLocations = [],
   )
   {
      // * Config
      $this->name = $name;
      $this->package = $package;
      $this->phpNamespace = $phpNamespace;
      $this->options = $options;
      $this->imports = $imports;
      $this->Enums = $Enums;
      $this->Messages = $Messages;
      $this->Services = $Services;
      $this->importLocations = $importLocations;
   }
}
