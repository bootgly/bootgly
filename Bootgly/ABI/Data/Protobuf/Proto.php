<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf;


use Closure;

use Bootgly\ABI\Data\Protobuf\Proto\AST\Document;
use Bootgly\ABI\Data\Protobuf\Proto\Fault;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;
use Bootgly\ABI\Data\Protobuf\Proto\Lexer;
use Bootgly\ABI\Data\Protobuf\Proto\Parser;
use Bootgly\ABI\Data\Protobuf\Proto\Resolver;
use Bootgly\ABI\Data\Protobuf\Proto\Writer;


/**
 * Pure-PHP Protocol Buffers (proto3) schema parser, import/symbol resolver,
 * and PHP code generator facade (`Bootgly\ABI\Data\Protobuf\Proto`).
 *
 * Operates strictly on PHP strings and a caller-provided `Closure(string):string`
 * import reader seam — zero filesystem I/O, zero third-party dependencies, and
 * strict `ABI` layer separation.
 */
final class Proto
{
   /** Default maximum size of a single `.proto` source file in bytes (1 MiB). */
   public const int MAX_BYTES = 1_048_576;
   /** Default maximum message, enum, option-block, and import nesting depth. */
   public const int MAX_DEPTH = 64;
   /** Default maximum number of transitive imported `.proto` files. */
   public const int MAX_IMPORTS = 128;
   /** Default maximum token count per `.proto` file. */
   public const int MAX_TOKENS = Lexer::MAX_TOKENS;


   /**
    * Parse a single proto3 source string into an immutable `AST\Document`.
    *
    * @param string $source Raw UTF-8 proto3 source text.
    * @param string $name Source file label used in diagnostics.
    * @param int $maxBytes Maximum accepted source byte length (`>= 0`).
    * @param int $maxDepth Maximum nested message/enum/option depth (`>= 1`).
    * @param int $maxTokens Maximum token count (`>= 1`).
    *
    * @return Document
    *
    * @throws Fault On syntax, proto2/edition, encoding, or resource-limit failures.
    */
   public static function parse (
      string $source,
      string $name = 'schema.proto',
      int $maxBytes = self::MAX_BYTES,
      int $maxDepth = self::MAX_DEPTH,
      int $maxTokens = self::MAX_TOKENS,
   ): Document
   {
      // :
      return Parser::parse($source, $name, $maxBytes, $maxDepth, $maxTokens);
   }

   /**
    * Load, parse, resolve, and semantically validate an entry `.proto` file and
    * all of its transitive imports in deterministic topological order.
    *
    * @param string $entry Safe relative path of the entry `.proto` file.
    * @param Closure(string):string $Load Callback returning UTF-8 proto3 source for a normalized relative path.
    * @param int $maxBytes Maximum bytes per `.proto` file (`>= 0`).
    * @param int $maxDepth Maximum nesting and import chain depth (`>= 1`).
    * @param int $maxImports Maximum transitive imported files excluding `$entry` (`>= 0`).
    * @param int $maxTokens Maximum token count per `.proto` file (`>= 1`).
    *
    * @return array<string,Document> Resolved documents ordered dependencies-first, entry-last.
    *
    * @throws Fault On path traversal, circular/missing/excess imports, or semantic violations.
    */
   public static function resolve (
      string $entry,
      Closure $Load,
      int $maxBytes = self::MAX_BYTES,
      int $maxDepth = self::MAX_DEPTH,
      int $maxImports = self::MAX_IMPORTS,
      int $maxTokens = self::MAX_TOKENS,
   ): array
   {
      // :
      return Resolver::resolve($entry, $Load, $maxBytes, $maxDepth, $maxImports, $maxTokens);
   }

   /**
    * Generate deterministic, license-free Bootgly PHP classes (messages, enums,
    * server service descriptors, and typed multiplexed clients) from resolved
    * `AST\Document`s.
    *
    * @param array<string,Document> $Documents Resolved documents (typically from `self::resolve()`).
    * @param null|string $namespace Optional target PHP namespace override.
    *
    * @return array<string,string> Safe relative `.php` paths mapped to PHP source code.
    *
    * @throws Fault On unresolved symbols, invalid identifiers, or name/path collisions.
    */
   public static function generate (
      array $Documents,
      null|string $namespace = null,
   ): array
   {
      // :
      return Writer::generate($Documents, $namespace);
   }

   /**
    * Convenience pipeline: resolve an in-memory entry `.proto` source (plus any
    * imports supplied by `$Load`) and generate PHP source files in one call.
    *
    * @param string $source Raw UTF-8 proto3 source text for `$name`.
    * @param string $name Safe relative entry `.proto` name.
    * @param null|Closure(string):string $Load Optional loader for imported `.proto` files.
    * @param null|string $namespace Optional target PHP namespace override.
    * @param int $maxBytes Maximum bytes per `.proto` file (`>= 0`).
    * @param int $maxDepth Maximum nesting and import chain depth (`>= 1`).
    * @param int $maxImports Maximum transitive imported files (`>= 0`).
    * @param int $maxTokens Maximum token count per `.proto` file (`>= 1`).
    *
    * @return array<string,string> Safe relative `.php` paths mapped to PHP source code.
    *
    * @throws Fault On any lexing, parsing, import, semantic, or codegen error.
    */
   public static function compile (
      string $source,
      string $name = 'schema.proto',
      null|Closure $Load = null,
      null|string $namespace = null,
      int $maxBytes = self::MAX_BYTES,
      int $maxDepth = self::MAX_DEPTH,
      int $maxImports = self::MAX_IMPORTS,
      int $maxTokens = self::MAX_TOKENS,
   ): array
   {
      $entry = Resolver::normalize($name, $name);

      $Reader = static function (string $path) use ($entry, $source, $Load): string {
         if ($path === $entry) {
            return $source;
         }
         if ($Load === null) {
            throw new Fault(
               Kinds::ImportNotFound,
               "Import '{$path}' cannot be loaded because no import loader was provided.",
               $entry,
            );
         }

         return $Load($path);
      };

      $Documents = self::resolve($entry, $Reader, $maxBytes, $maxDepth, $maxImports, $maxTokens);

      // :
      return self::generate($Documents, $namespace);
   }
}
