<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Validation\Schema;


use function array_is_list;
use function array_key_exists;
use function count;
use function floor;
use function get_object_vars;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function max;
use function ord;
use function preg_match;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use InvalidArgumentException;
use OverflowException;
use stdClass;
use ValueError;

use Bootgly\ABI\Data\JSON\Canonical;


/**
 * Fail-closed JSON Schema (Draft 2020-12) upfront normalizer and static verifier.
 *
 * Converts `stdClass` schema objects into PHP arrays (keeping `const`, `enum`,
 * metadata and `x-*` values verbatim), rejects unsupported keywords and invalid
 * keyword arguments across the entire schema tree (even in unvisited branches),
 * pre-encodes `const`/`enum` lookup tables within the shared `$limit` node
 * budget, compiles every `pattern` upfront, validates every local `$ref` target
 * against actual schema positions, and rejects unguarded `$ref` cycles and
 * overly deep `$ref` chains.
 */
final class Specification
{
   /** Maximum preview byte length interpolated into `const`/`enum` issues. */
   private const int PREVIEW_MAX_BYTES = 256;
   /** Exact IEEE-754 double equal to `2^63` (`PHP_INT_MAX + 1`). */
   private const float TWO_POW_63 = 9223372036854775808.0;
   /**
    * Primitive JSON Schema type names.
    *
    * @var array<string,true>
    */
   private const array TYPES = [
      'object' => true,
      'array' => true,
      'string' => true,
      'integer' => true,
      'number' => true,
      'boolean' => true,
      'null' => true,
   ];
   /**
    * Supported validation and reference keywords.
    *
    * @var array<string,true>
    */
   private const array VALIDATION = [
      '$defs' => true,
      'definitions' => true,
      '$ref' => true,
      'type' => true,
      'enum' => true,
      'const' => true,
      'minLength' => true,
      'maxLength' => true,
      'pattern' => true,
      'format' => true,
      'minimum' => true,
      'maximum' => true,
      'exclusiveMinimum' => true,
      'exclusiveMaximum' => true,
      'multipleOf' => true,
      'items' => true,
      'prefixItems' => true,
      'contains' => true,
      'minContains' => true,
      'maxContains' => true,
      'minItems' => true,
      'maxItems' => true,
      'uniqueItems' => true,
      'properties' => true,
      'required' => true,
      'additionalProperties' => true,
      'minProperties' => true,
      'maxProperties' => true,
      'propertyNames' => true,
      'dependentRequired' => true,
      'allOf' => true,
      'anyOf' => true,
      'oneOf' => true,
      'not' => true,
      'if' => true,
      'then' => true,
      'else' => true,
   ];
   /**
    * Allowed non-validation metadata annotations (in addition to `x-*`).
    *
    * `$id` is accepted at document root (`#`) only; embedded `$id` and
    * `$vocabulary` are refused fail-closed.
    *
    * @var array<string,true>
    */
   private const array METADATA = [
      '$schema' => true,
      '$id' => true,
      '$anchor' => true,
      '$comment' => true,
      'title' => true,
      'description' => true,
      'default' => true,
      'examples' => true,
      'readOnly' => true,
      'writeOnly' => true,
      'deprecated' => true,
   ];

   // * Config
   /** Compiled maximum schema/container/`$ref` nesting depth. */
   public private(set) int $depth;
   /** Compiled maximum visited schema×value node limit. */
   public private(set) int $limit;

   // * Metadata
   /**
    * Normalized root JSON Schema node.
    *
    * @var array<string,mixed>|bool
    */
   public private(set) array|bool $root;
   /**
    * Pre-encoded canonical `const`/`enum` lookup tables for `$root`.
    *
    * @var array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>}
    */
   public private(set) array $compiled;
   /**
    * Normalized Stage-2 discriminator schemas paired with their compiled lookup tables.
    *
    * @var array<string,array<int|string,array{0:array<string,mixed>|bool,1:array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>}}>>
    */
   public private(set) array $stages;


   /**
    * @param array<string,mixed>|bool $root
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param array<string,array<int|string,array{0:array<string,mixed>|bool,1:array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>}}>> $stages
    */
   private function __construct (
      array|bool $root,
      array $compiled,
      array $stages,
      int $depth,
      int $limit
   )
   {
      // * Config
      $this->depth = $depth;
      $this->limit = $limit;

      // * Metadata
      $this->root = $root;
      $this->compiled = $compiled;
      $this->stages = $stages;
   }

   /**
    * Normalize, verify, and precompile a JSON Schema document (and optional
    * Stage-2 discriminator schemas) once into an immutable `Specification`
    * reusable across repeated `Schema::check()` and `Schema::extract()` calls.
    *
    * @param array<string,mixed>|bool|stdClass $schema Root JSON Schema.
    * @param array<string,array<int|string,array<string,mixed>|bool|stdClass>> $stages
    *        Optional two-stage discriminator schemas.
    * @param int $depth Maximum container/schema/`$ref` nesting depth (must be `>= 1`).
    * @param int $limit Maximum visited schema nodes during compilation and default runtime limit (must be `>= 1`).
    *
    * @throws InvalidArgumentException On invalid `$depth`/`$limit`, unsupported keywords,
    *                                  invalid schema/stages or `$ref` errors.
    */
   public static function compile (
      array|bool|stdClass $schema,
      array $stages = [],
      int $depth = 64,
      int $limit = 10_000
   ): self
   {
      // ?
      if ($depth < 1) {
         throw new InvalidArgumentException("Validation depth must be at least 1, got {$depth}.");
      }
      if ($limit < 1) {
         throw new InvalidArgumentException("Validation limit must be at least 1, got {$limit}.");
      }

      // ! Upfront fail-closed root and Stage-2 compilation under a shared `$nodes` budget
      $compiled = [];
      $nodes = 0;
      $root = self::prepare($schema, $depth, $limit, $compiled, $nodes);

      $preparedStages = [];
      foreach ($stages as $field => $map) {
         if (is_string($field) === false || $field === '') { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse
            throw new InvalidArgumentException('Stage discriminator field name must be a non-empty string.');
         }
         if (is_array($map) === false) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse
            throw new InvalidArgumentException("Stage map for discriminator '{$field}' must be an array.");
         }

         $preparedMap = [];
         foreach ($map as $key => $stageSchema) {
            if (is_array($stageSchema) === false && is_bool($stageSchema) === false && ($stageSchema instanceof stdClass && $stageSchema::class === stdClass::class) === false) { // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse, instanceof.alwaysTrue, booleanAnd.alwaysFalse
               throw new InvalidArgumentException("Stage schema for '{$field}={$key}' must be a boolean, array or stdClass.");
            }
            $stageCompiled = [];
            $normalized = self::prepare($stageSchema, $depth, $limit, $stageCompiled, $nodes);
            $preparedMap[$key] = [$normalized, $stageCompiled];
         }

         $preparedStages[$field] = $preparedMap;
      }

      // :
      return new self($root, $compiled, $preparedStages, $depth, $limit);
   }


   /**
    * Normalize and statically verify a JSON Schema document fail-closed.
    *
    * @internal
    *
    * @param array<string,mixed>|bool|stdClass $schema
    * @param int $depth Maximum schema nesting and `$ref` chain depth (must be `>= 1`).
    * @param int $limit Maximum visited schema nodes during preparation (must be `>= 1`).
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    *        Populated with pre-encoded canonical `const`/`enum` lookup tables keyed by schema pointer.
    * @param int $nodes Optional shared node counter across root and Stage-2 discriminator schemas.
    *
    * @return array<string,mixed>|bool
    *
    * @throws InvalidArgumentException On invalid `$depth`/`$limit`, unsupported keyword,
    *                                  invalid keyword value, invalid regex/format,
    *                                  non-local/missing/non-schema `$ref`, cycle,
    *                                  schema depth overflow or schema node limit overflow.
    */
   public static function prepare (
      array|bool|stdClass $schema,
      int $depth = 64,
      int $limit = 10_000,
      array &$compiled = [],
      int &$nodes = 0
   ): array|bool
   {
      // ?
      if ($depth < 1) {
         throw new InvalidArgumentException("Schema depth must be at least 1, got {$depth}.");
      }
      if ($limit < 1) {
         throw new InvalidArgumentException("Schema limit must be at least 1, got {$limit}.");
      }

      /** @var array<int,true> $visiting */
      $visiting = [];
      /** @var array<string,true> $positions */
      $positions = [];
      /** @var list<array{0:string,1:string}> $refs */
      $refs = [];
      $compiled = [];

      // @ Pass 1: normalize stdClass schemas and validate every keyword fail-closed
      $strictObjects = $schema instanceof stdClass;
      $normalized = self::normalize(
         $schema,
         '#',
         $depth,
         0,
         $limit,
         $nodes,
         $strictObjects,
         $visiting,
         $positions,
         $refs,
         $compiled
      );

      // @ Pass 2: resolve every `$ref` against real schema positions and reject cycles / deep chains
      /** @var array<string,array{0:int,1:int}> $heights Memoized `[maxHops, maxStackFrames]` per target */
      $heights = [];
      foreach ($refs as [$source, $reference]) {
         $tokens = Pointer::decode($reference);
         $target = Pointer::format($tokens);

         if (isset($positions[$target]) === false) {
            throw new InvalidArgumentException(
               "JSON Schema \$ref '{$reference}' at '{$source}' does not target a valid schema."
            );
         }

         /** @var array<string,true> $active */
         $active = [];
         [$hops, $stack] = self::trace($normalized, $tokens, $target, $depth, 0, $active, $heights);
         if ($hops + 1 > $depth || $stack + 1 > $depth * 4) {
            throw new InvalidArgumentException(
               "JSON Schema \$ref chain maximum depth {$depth} exceeded at '{$source}'."
            );
         }
      }

      // :
      return $normalized;
   }

   /**
    * Encode a pure-JSON PHP value canonically (RFC 8785) for exact `enum`,
    * `const` and `uniqueItems` comparison.
    *
    * Refuses arbitrary PHP objects (`JsonSerializable`, `BackedEnum`, subclasses
    * of `stdClass`), resources, non-finite floats and invalid UTF-8 with
    * `ValueError`; refuses depth/visit overflow, circular `stdClass` references
    * and leading-NUL `stdClass` property names with `OverflowException` so
    * callers can abort fail-closed without inverting inside `not`/`if`/`contains`.
    *
    * @internal
    *
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    * @param int $level Starting nesting level of `$value` (default `0`).
    * @param int $visits Optional shared visit counter incremented per traversed node.
    * @param int $limit Optional visit cap (`0` = unlimited).
    *
    * @throws InvalidArgumentException When `$depth` is less than 1.
    * @throws ValueError When `$value` is not a valid JSON value.
    * @throws OverflowException When `$depth`, `$limit`, a circular `stdClass`
    *                           reference or a leading-NUL `stdClass` key is hit.
    */
   public static function encode (mixed $value, int $depth = 64, int $level = 0, int &$visits = 0, int $limit = 0): string
   {
      if ($depth < 1) {
         throw new InvalidArgumentException("Encoding depth must be at least 1, got {$depth}.");
      }

      /** @var array<int,true> $visiting */
      $visiting = [];
      self::ensure($value, $depth, $level, $visiting, $visits, $limit);
      $normalized = self::promote($value);

      // : `+ 2` so empty containers at `$level === $depth` still encode after `ensure()` passed
      return Canonical::encode($normalized, $depth - $level + 2);
   }

   /**
    * Normalize one schema node and recursively validate all subschemas.
    *
    * @param array<int,true> $visiting
    * @param array<string,true> $positions
    * @param list<array{0:string,1:string}> $refs
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    *
    * @return array<string,mixed>|bool
    */
   private static function normalize (
      mixed $schema,
      string $pointer,
      int $depth,
      int $level,
      int $limit,
      int &$nodes,
      bool $strictObjects,
      array &$visiting,
      array &$positions,
      array &$refs,
      array &$compiled
   ): array|bool
   {
      $nodes++;
      if ($nodes > $limit) {
         throw new InvalidArgumentException("JSON Schema node limit {$limit} exceeded at '{$pointer}'.");
      }
      if ($level > $depth) {
         throw new InvalidArgumentException("JSON Schema maximum depth {$depth} exceeded at '{$pointer}'.");
      }

      // ?: Boolean schema
      if (is_bool($schema)) {
         $positions[$pointer] = true;

         return $schema;
      }

      // ? Must be an associative array or exact stdClass (strict stdClass mode refuses PHP array lists)
      $objectId = null;
      $nodeStrict = $strictObjects;
      if ($schema instanceof stdClass && $schema::class === stdClass::class) {
         $objectId = spl_object_id($schema);
         if (isset($visiting[$objectId])) {
            throw new InvalidArgumentException("Circular stdClass reference in JSON Schema at '{$pointer}'.");
         }
         $visiting[$objectId] = true;
         $nodeStrict = true;
         $entries = self::unwrap($schema, $pointer, $limit, $nodes, false, true);
      }
      else if (is_array($schema) && $strictObjects === false) {
         $entries = self::unwrap($schema, $pointer, $limit, $nodes, false, false);
      }
      else {
         throw new InvalidArgumentException("JSON Schema at '{$pointer}' must be a boolean, object or map.");
      }

      $positions[$pointer] = true;

      try {
         return self::validate(
            $entries,
            $pointer,
            $depth,
            $level,
            $limit,
            $nodes,
            $nodeStrict,
            $visiting,
            $positions,
            $refs,
            $compiled
         );
      }
      finally {
         if ($objectId !== null) {
            unset($visiting[$objectId]);
         }
      }
   }

   /**
    * Validate every keyword of a schema map fail-closed and normalize nested subschemas.
    *
    * @param array<string,mixed> $entries
    * @param array<int,true> $visiting
    * @param array<string,true> $positions
    * @param list<array{0:string,1:string}> $refs
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    *
    * @return array<string,mixed>
    */
   private static function validate (
      array $entries,
      string $pointer,
      int $depth,
      int $level,
      int $limit,
      int &$nodes,
      bool $strictObjects,
      array &$visiting,
      array &$positions,
      array &$refs,
      array &$compiled
   ): array
   {
      /** @var array<string,mixed> $result */
      $result = [];

      foreach ($entries as $keyword => $value) {
         // ? Reject any unsupported keyword outside known validation, metadata or `x-*`
         if (
            isset(self::VALIDATION[$keyword]) === false
            && isset(self::METADATA[$keyword]) === false
            && str_starts_with($keyword, 'x-') === false
         ) {
            throw new InvalidArgumentException(
               "Unsupported JSON Schema keyword '{$keyword}' at '{$pointer}'."
            );
         }

         // ?: Metadata annotations and `x-*` extensions
         if (isset(self::VALIDATION[$keyword]) === false) {
            // ? Embedded non-root `$id` changes base-URI resolution — refuse fail-closed
            if ($keyword === '$id') {
               if ($pointer !== '#') {
                  throw new InvalidArgumentException(
                     "Embedded JSON Schema '\$id' at '{$pointer}' is not supported."
                  );
               }
               if (is_string($value) === false) {
                  throw new InvalidArgumentException("Keyword '\$id' at '{$pointer}' must be a string.");
               }
            }

            $result[$keyword] = $value;

            continue;
         }

         $childPointer = Pointer::append($pointer, $keyword);

         switch ($keyword) {
            case '$defs':
            case 'definitions':
               $isStdObject = $value instanceof stdClass && $value::class === stdClass::class;
               if ($isStdObject === false && ($strictObjects === true || is_array($value) === false)) {
                  throw new InvalidArgumentException("Keyword '{$keyword}' at '{$pointer}' must be an object.");
               }
               /** @var array<mixed>|stdClass $value */
               $map = self::unwrap($value, $childPointer, $limit, $nodes, true, $strictObjects);
               $defs = [];
               foreach ($map as $name => $defSchema) {
                  $defs[$name] = self::normalize(
                     $defSchema,
                     Pointer::append($childPointer, (string) $name),
                     $depth,
                     $level + 1,
                     $limit,
                     $nodes,
                     $strictObjects,
                     $visiting,
                     $positions,
                     $refs,
                     $compiled
                  );
               }
               $result[$keyword] = $defs;
               break;

            case '$ref':
               if (is_string($value) === false) {
                  throw new InvalidArgumentException("Keyword '\$ref' at '{$pointer}' must be a string.");
               }
               Pointer::decode($value);
               $refs[] = [$pointer, $value];
               $result[$keyword] = $value;
               break;

            case 'type':
               if (is_string($value)) {
                  if (isset(self::TYPES[$value]) === false) {
                     throw new InvalidArgumentException("Unsupported JSON Schema type '{$value}' at '{$pointer}'.");
                  }
                  $result[$keyword] = $value;
               }
               else if (is_array($value) && $value !== [] && array_is_list($value)) {
                  $seen = [];
                  foreach ($value as $type) {
                     if (is_string($type) === false || isset(self::TYPES[$type]) === false) {
                        throw new InvalidArgumentException("Invalid JSON Schema type entry at '{$pointer}'.");
                     }
                     if (isset($seen[$type])) {
                        throw new InvalidArgumentException("Duplicate JSON Schema type '{$type}' at '{$pointer}'.");
                     }
                     $seen[$type] = true;
                  }
                  $result[$keyword] = $value;
               }
               else {
                  throw new InvalidArgumentException("Keyword 'type' at '{$pointer}' must be a valid type or non-empty list of unique types.");
               }
               break;

            case 'enum':
               if (is_array($value) === false || array_is_list($value) === false) {
                  throw new InvalidArgumentException("Keyword 'enum' at '{$pointer}' must be a list.");
               }
               /** @var array<string,true> $lookup */
               $lookup = [];
               /** @var list<mixed> $reconcilable */
               $reconcilable = [];
               /** @var list<mixed> $snapshot */
               $snapshot = [];
               $preview = '';
               $truncated = false;
               foreach ($value as $index => $candidate) {
                  try {
                     $canonical = self::encode($candidate, $depth, 0, $nodes, $limit);
                  }
                  catch (ValueError|OverflowException $Exception) {
                     throw new InvalidArgumentException(
                        "Invalid JSON value in 'enum[{$index}]' at '{$pointer}': {$Exception->getMessage()}",
                        previous: $Exception
                     );
                  }
                  $copied = self::duplicate($candidate);
                  $snapshot[] = $copied;
                  $lookup[$canonical] = true;
                  if (str_contains($canonical, '{}')) {
                     $reconcilable[] = $copied;
                  }
                  if ($truncated === false) {
                     $piece = $preview === '' ? $canonical : ",{$canonical}";
                     if (strlen($preview) + strlen($piece) > self::PREVIEW_MAX_BYTES) {
                        $preview = self::truncate("{$preview}{$piece}", self::PREVIEW_MAX_BYTES);
                        $truncated = true;
                     }
                     else {
                        $preview .= $piece;
                     }
                  }
               }
               $compiled['enum'][$pointer] = [$lookup, $preview, $reconcilable];
               $result[$keyword] = $snapshot;
               break;

            case 'const':
               try {
                  $canonical = self::encode($value, $depth, 0, $nodes, $limit);
               }
               catch (ValueError|OverflowException $Exception) {
                  throw new InvalidArgumentException(
                     "Invalid JSON value in 'const' at '{$pointer}': {$Exception->getMessage()}",
                     previous: $Exception
                  );
               }
               $compiled['const'][$pointer] = [$canonical, self::truncate($canonical, self::PREVIEW_MAX_BYTES)];
               $result[$keyword] = self::duplicate($value);
               break;

            case 'minLength':
            case 'maxLength':
            case 'minItems':
            case 'maxItems':
            case 'minContains':
            case 'maxContains':
            case 'minProperties':
            case 'maxProperties':
               if (
                  is_float($value)
                  && is_finite($value)
                  && floor($value) === $value
                  && $value >= 0.0
                  && $value < self::TWO_POW_63
               ) {
                  $value = (int) $value;
               }
               if (is_int($value) === false || $value < 0) {
                  throw new InvalidArgumentException("Keyword '{$keyword}' at '{$pointer}' must be a non-negative integer.");
               }
               $result[$keyword] = $value;
               break;

            case 'pattern':
               if (is_string($value) === false) {
                  throw new InvalidArgumentException("Keyword 'pattern' at '{$pointer}' must be a string.");
               }
               Formats::compile($value);
               $result[$keyword] = $value;
               break;

            case 'format':
               if (is_string($value) === false || Formats::recognize($value) === false) {
                  $display = is_string($value) ? "'{$value}'" : 'non-string';
                  throw new InvalidArgumentException("Unsupported JSON Schema format {$display} at '{$pointer}'.");
               }
               $result[$keyword] = $value;
               break;

            case 'minimum':
            case 'maximum':
            case 'exclusiveMinimum':
            case 'exclusiveMaximum':
               if ((is_int($value) === false && is_float($value) === false) || is_finite((float) $value) === false) {
                  throw new InvalidArgumentException("Keyword '{$keyword}' at '{$pointer}' must be a finite number.");
               }
               $result[$keyword] = $value;
               break;

            case 'multipleOf':
               if ((is_int($value) === false && is_float($value) === false) || is_finite((float) $value) === false || $value <= 0) {
                  throw new InvalidArgumentException("Keyword 'multipleOf' at '{$pointer}' must be a strictly positive finite number.");
               }
               $result[$keyword] = $value;
               break;

            case 'uniqueItems':
               if (is_bool($value) === false) {
                  throw new InvalidArgumentException("Keyword 'uniqueItems' at '{$pointer}' must be a boolean.");
               }
               $result[$keyword] = $value;
               break;

            case 'items':
            case 'contains':
            case 'additionalProperties':
            case 'propertyNames':
            case 'not':
            case 'if':
            case 'then':
            case 'else':
               $result[$keyword] = self::normalize(
                  $value,
                  $childPointer,
                  $depth,
                  $level + 1,
                  $limit,
                  $nodes,
                  $strictObjects,
                  $visiting,
                  $positions,
                  $refs,
                  $compiled
               );
               break;

            case 'prefixItems':
            case 'allOf':
            case 'anyOf':
            case 'oneOf':
               if (is_array($value) === false || $value === [] || array_is_list($value) === false) {
                  throw new InvalidArgumentException("Keyword '{$keyword}' at '{$pointer}' must be a non-empty list of schemas.");
               }
               $list = [];
               foreach ($value as $index => $subschema) {
                  $list[] = self::normalize(
                     $subschema,
                     Pointer::append($childPointer, (string) $index),
                     $depth,
                     $level + 1,
                     $limit,
                     $nodes,
                     $strictObjects,
                     $visiting,
                     $positions,
                     $refs,
                     $compiled
                  );
               }
               $result[$keyword] = $list;
               break;

            case 'properties':
               $isStdObject = $value instanceof stdClass && $value::class === stdClass::class;
               if ($isStdObject === false && ($strictObjects === true || is_array($value) === false)) {
                  throw new InvalidArgumentException("Keyword 'properties' at '{$pointer}' must be an object.");
               }
               /** @var array<mixed>|stdClass $value */
               $map = self::unwrap($value, $childPointer, $limit, $nodes, true, $strictObjects);
               $properties = [];
               foreach ($map as $name => $propSchema) {
                  $properties[$name] = self::normalize(
                     $propSchema,
                     Pointer::append($childPointer, (string) $name),
                     $depth,
                     $level + 1,
                     $limit,
                     $nodes,
                     $strictObjects,
                     $visiting,
                     $positions,
                     $refs,
                     $compiled
                  );
               }
               $result[$keyword] = $properties;
               break;

            case 'required':
               if (is_array($value) === false || array_is_list($value) === false) {
                  throw new InvalidArgumentException("Keyword 'required' at '{$pointer}' must be a list of strings.");
               }
               $seen = [];
               foreach ($value as $name) {
                  $nodes++;
                  if ($nodes > $limit) {
                     throw new InvalidArgumentException("JSON Schema node limit {$limit} exceeded at '{$childPointer}'.");
                  }
                  if (is_string($name) === false) {
                     throw new InvalidArgumentException("Keyword 'required' at '{$pointer}' must contain only strings.");
                  }
                  if (isset($seen[$name])) {
                     throw new InvalidArgumentException("Duplicate entry '{$name}' in 'required' at '{$pointer}'.");
                  }
                  $seen[$name] = true;
               }
               $result[$keyword] = $value;
               break;

            case 'dependentRequired':
               $isStdObject = $value instanceof stdClass && $value::class === stdClass::class;
               if ($isStdObject === false && ($strictObjects === true || is_array($value) === false)) {
                  throw new InvalidArgumentException("Keyword 'dependentRequired' at '{$pointer}' must be an object.");
               }
               /** @var array<mixed>|stdClass $value */
               $map = self::unwrap($value, $childPointer, $limit, $nodes, true, $strictObjects);
               $dependent = [];
               foreach ($map as $trigger => $needed) {
                  if (is_array($needed) === false || array_is_list($needed) === false) {
                     throw new InvalidArgumentException("Keyword 'dependentRequired.{$trigger}' at '{$pointer}' must be a list of strings.");
                  }
                  $seen = [];
                  foreach ($needed as $name) {
                     $nodes++;
                     if ($nodes > $limit) {
                        throw new InvalidArgumentException("JSON Schema node limit {$limit} exceeded at '{$childPointer}'.");
                     }
                     if (is_string($name) === false) {
                        throw new InvalidArgumentException("Keyword 'dependentRequired.{$trigger}' at '{$pointer}' must contain only strings.");
                     }
                     if (isset($seen[$name])) {
                        throw new InvalidArgumentException("Duplicate entry '{$name}' in 'dependentRequired.{$trigger}' at '{$pointer}'.");
                     }
                     $seen[$name] = true;
                  }
                  $dependent[$trigger] = $needed;
               }
               $result[$keyword] = $dependent;
               break;
         }
      }

      // :
      return $result;
   }

   /**
    * Extract map entries from an associative array or exact `stdClass`.
    *
    * When `$allowNumericKeys` is `true` (for user-named maps such as
    * `properties`, `$defs`, `definitions` and `dependentRequired`), numeric
    * array keys (e.g. `'200'`, `'0'` from `json_decode(..., true)`) are
    * accepted as property names; schema objects themselves reject integer keys.
    *
    * @param array<mixed>|stdClass $container
    *
    * @return array<string,mixed>
    */
   private static function unwrap (
      array|stdClass $container,
      string $pointer,
      int $limit,
      int &$nodes,
      bool $allowNumericKeys = false,
      bool $strictObjects = false
   ): array
   {
      if ($container instanceof stdClass) {
         $entries = get_object_vars($container);
         $count = count($entries);
         if ($nodes + $count > $limit) {
            throw new InvalidArgumentException("JSON Schema node limit {$limit} exceeded at '{$pointer}'.");
         }
         $nodes += $count;
         foreach ($entries as $key => $_) {
            if (is_string($key) && $key !== '' && $key[0] === "\0") {
               throw new InvalidArgumentException(
                  "JSON Schema stdClass at '{$pointer}' contains a property name starting with a NUL byte."
               );
            }
         }

         /** @var array<string,mixed> $result */
         $result = [];
         foreach ($entries as $key => $value) {
            $result[(string) $key] = $value;
         }

         return $result;
      }

      if ($strictObjects === true) {
         throw new InvalidArgumentException("Expected JSON Schema object at '{$pointer}', got array.");
      }

      $count = count($container);
      if ($nodes + $count > $limit) {
         throw new InvalidArgumentException("JSON Schema node limit {$limit} exceeded at '{$pointer}'.");
      }
      $nodes += $count;

      if ($allowNumericKeys === false) {
         // ? A non-empty list is a JSON array, not a schema object
         if ($container !== [] && array_is_list($container)) {
            throw new InvalidArgumentException("Expected JSON Schema object/map at '{$pointer}', got list.");
         }

         /** @var array<string,mixed> $result */
         $result = [];
         foreach ($container as $key => $value) {
            if (is_string($key) === false) {
               throw new InvalidArgumentException("Expected string keys in JSON Schema object/map at '{$pointer}'.");
            }
            $result[$key] = $value;
         }

         return $result;
      }

      /** @var array<string,mixed> $result */
      $result = [];
      foreach ($container as $key => $value) {
         $result[(string) $key] = $value;
      }

      // :
      return $result;
   }

   /**
    * Detect unguarded same-instance `$ref` cycles and compute exact `[maxHops, maxStackFrames]`
    * (rejecting deep chains and combinator-amplified stacks in both top-down and bottom-up
    * order) while permitting recursive schemas guarded by child-instance keywords.
    *
    * @param array<string,mixed>|bool $document
    * @param list<string> $tokens
    * @param array<string,true> $active
    * @param array<string,array{0:int,1:int}> $heights
    *
    * @return array{0:int,1:int}
    */
   private static function trace (
      array|bool $document,
      array $tokens,
      string $target,
      int $depth,
      int $frames,
      array &$active,
      array &$heights
   ): array
   {
      // ?: Already proven cycle-free — return exact memoized `[hops, stackFrames]`
      if (isset($heights[$target])) {
         return $heights[$target];
      }
      // ? Back-edge on active same-instance stack: infinite recursion
      if (isset($active[$target])) {
         throw new InvalidArgumentException("Circular JSON Schema \$ref detected at '{$target}'.");
      }
      // ? Bound `$ref` indirection depth and total call-stack frames linearly in `$depth`
      if (count($active) >= $depth || $frames > $depth * 4) {
         throw new InvalidArgumentException("JSON Schema \$ref chain maximum depth {$depth} exceeded at '{$target}'.");
      }

      $node = Pointer::navigate($document, $tokens);
      if (is_bool($node)) {
         $heights[$target] = [0, 1];

         return [0, 1];
      }

      $active[$target] = true;
      try {
         // ! Pass `$frames` unchanged so each `$ref` hop counts +1 once (matching bottom-up & runtime)
         $metrics = self::scan($document, $node, $depth, $frames, $active, $heights);
      }
      finally {
         unset($active[$target]);
      }

      $heights[$target] = $metrics;

      // :
      return $metrics;
   }

   /**
    * Walk same-instance keywords of `$node` checking for cyclic `$ref` chains
    * and returning `[maxHops, maxStackFrames]` from `$node`.
    *
    * @param array<string,mixed>|bool $document
    * @param array<string,mixed> $node
    * @param array<string,true> $active
    * @param array<string,array{0:int,1:int}> $heights
    *
    * @return array{0:int,1:int}
    */
   private static function scan (
      array|bool $document,
      array $node,
      int $depth,
      int $frames,
      array &$active,
      array &$heights
   ): array
   {
      $maxFramesLimit = $depth * 4;
      if ($frames > $maxFramesLimit) {
         throw new InvalidArgumentException("JSON Schema recursion depth {$depth} exceeded.");
      }

      $maxHops = 0;
      $maxStack = 1;

      if (array_key_exists('$ref', $node) && is_string($node['$ref'])) {
         $nextTokens = Pointer::decode($node['$ref']);
         $nextTarget = Pointer::format($nextTokens);
         [$childHops, $childStack] = self::trace($document, $nextTokens, $nextTarget, $depth, $frames + 1, $active, $heights);
         $hops = $childHops + 1;
         $stack = $childStack + 1;
         if ($hops > $depth || $stack > $maxFramesLimit) {
            throw new InvalidArgumentException("JSON Schema \$ref chain maximum depth {$depth} exceeded at '{$nextTarget}'.");
         }
         $maxHops = max($maxHops, $hops);
         $maxStack = max($maxStack, $stack);
      }

      foreach (['allOf', 'anyOf', 'oneOf'] as $combinator) {
         if (array_key_exists($combinator, $node) && is_array($node[$combinator])) {
            foreach ($node[$combinator] as $branch) {
               if (is_array($branch)) {
                  /** @var array<string,mixed> $branch */
                  [$childHops, $childStack] = self::scan($document, $branch, $depth, $frames + 1, $active, $heights);
                  $stack = $childStack + 1;
                  if ($stack > $maxFramesLimit) {
                     throw new InvalidArgumentException("JSON Schema recursion depth {$depth} exceeded.");
                  }
                  $maxHops = max($maxHops, $childHops);
                  $maxStack = max($maxStack, $stack);
               }
            }
         }
      }

      foreach (['not', 'if', 'then', 'else'] as $keyword) {
         if (array_key_exists($keyword, $node) && is_array($node[$keyword])) {
            /** @var array<string,mixed> $branch */
            $branch = $node[$keyword];
            [$childHops, $childStack] = self::scan($document, $branch, $depth, $frames + 1, $active, $heights);
            $stack = $childStack + 1;
            if ($stack > $maxFramesLimit) {
               throw new InvalidArgumentException("JSON Schema recursion depth {$depth} exceeded.");
            }
            $maxHops = max($maxHops, $childHops);
            $maxStack = max($maxStack, $stack);
         }
      }

      // :
      return [$maxHops, $maxStack];
   }

   /**
    * Ensure `$value` consists strictly of pure JSON PHP values (`null`, `bool`,
    * `int`, finite `float`, `string`, `array`, exact `stdClass`) within `$depth`
    * and `$limit`.
    *
    * Prevents `Canonical::encode()` from unwrapping `JsonSerializable` or
    * `BackedEnum` objects when testing JSON Schema equality. Throws
    * `OverflowException` on abortable structural hazards (depth/limit overflow,
    * circular `stdClass`, leading-NUL `stdClass` keys) and `ValueError` on
    * benign non-JSON PHP types.
    *
    * @param array<int,true> $visiting
    */
   private static function ensure (
      mixed $value,
      int $depth,
      int $level,
      array &$visiting,
      int &$visits,
      int $limit
   ): void
   {
      if ($level > $depth) {
         throw new OverflowException("maximum depth {$depth} exceeded");
      }

      if ($limit > 0) {
         $visits++;
         if ($visits > $limit) {
            throw new OverflowException("validation limit {$limit} exceeded");
         }
      }

      if ($value === null || is_bool($value) || is_int($value)) {
         return;
      }

      if (is_string($value)) {
         if (preg_match('//u', $value) !== 1) {
            throw new OverflowException('invalid UTF-8 string');
         }

         return;
      }

      if (is_float($value)) {
         if (is_finite($value) === false) {
            throw new ValueError('Non-finite float is not a valid JSON value.');
         }

         return;
      }

      if (is_array($value)) {
         foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('//u', $key) !== 1) {
               throw new OverflowException('invalid UTF-8 string');
            }
            self::ensure($item, $depth, $level + 1, $visiting, $visits, $limit);
         }

         return;
      }

      if (is_object($value) && $value::class === stdClass::class) {
         $id = spl_object_id($value);
         if (isset($visiting[$id])) {
            throw new OverflowException('circular reference detected');
         }

         $entries = get_object_vars($value);
         $visiting[$id] = true;
         try {
            foreach ($entries as $key => $item) {
               if (is_string($key)) {
                  if ($key !== '' && $key[0] === "\0") {
                     throw new OverflowException('invalid property name');
                  }
                  if (preg_match('//u', $key) !== 1) {
                     throw new OverflowException('invalid UTF-8 string');
                  }
               }
               self::ensure($item, $depth, $level + 1, $visiting, $visits, $limit);
            }
         }
         finally {
            unset($visiting[$id]);
         }

         return;
      }

      throw new ValueError('Unsupported non-JSON PHP value.');
   }

   /**
    * Recursively promote lossless integral floats in `[-2^63, 2^63)` to `int`
    * without mutating caller objects, so `1 << 60` and `(float) (1 << 60)`
    * (and `PHP_INT_MIN` and `-2^63`) canonicalize identically in `const`/`enum`/`uniqueItems`.
    */
   private static function promote (mixed $value): mixed
   {
      if (is_float($value)) {
         if (floor($value) === $value && $value >= -self::TWO_POW_63 && $value < self::TWO_POW_63) {
            return (int) $value;
         }

         return $value;
      }

      if (is_array($value)) {
         $changed = false;
         $copy = [];
         foreach ($value as $key => $item) {
            $next = self::promote($item);
            if ($next !== $item) {
               $changed = true;
            }
            $copy[$key] = $next;
         }

         return $changed ? $copy : $value;
      }

      if ($value instanceof stdClass && $value::class === stdClass::class) {
         $changed = false;
         $entries = get_object_vars($value);
         $copy = [];
         foreach ($entries as $key => $item) {
            $next = self::promote($item);
            if ($next !== $item) {
               $changed = true;
            }
            $copy[$key] = $next;
         }

         if ($changed === false) {
            return $value;
         }

         return (object) $copy;
      }

      // :
      return $value;
   }

   /**
    * Deep-copy arrays and `stdClass` containers inside validated `const`/`enum`
    * values (detaching any PHP references too) so later caller mutations never
    * desynchronize a compiled `Specification`'s canonical lookup tables from its
    * stored values.
    */
   private static function duplicate (mixed $value): mixed
   {
      if (is_array($value)) {
         $copy = [];
         foreach ($value as $key => $item) {
            $copy[$key] = self::duplicate($item);
         }

         return $copy;
      }

      if ($value instanceof stdClass && $value::class === stdClass::class) {
         $copy = [];
         foreach (get_object_vars($value) as $key => $item) {
            $copy[$key] = self::duplicate($item);
         }

         return (object) $copy;
      }

      // :
      return $value;
   }

   /**
    * Truncate a UTF-8 canonical JSON string cleanly to at most `$maxBytes` bytes.
    */
   private static function truncate (string $text, int $maxBytes): string
   {
      if (strlen($text) <= $maxBytes) {
         return $text;
      }

      $slice = substr($text, 0, $maxBytes);
      // @ Trim any trailing incomplete UTF-8 sequence (continuation bytes then lead byte)
      while ($slice !== '' && (ord($slice[strlen($slice) - 1]) & 0xC0) === 0x80) {
         $slice = substr($slice, 0, -1);
      }
      if ($slice !== '' && ord($slice[strlen($slice) - 1]) >= 0xC0) {
         $slice = substr($slice, 0, -1);
      }

      // :
      return "{$slice}...";
   }
}
