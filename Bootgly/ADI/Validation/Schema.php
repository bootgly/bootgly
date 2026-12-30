<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Validation;


use const PHP_INT_MIN;
use function array_is_list;
use function array_key_exists;
use function count;
use function floor;
use function get_object_vars;
use function implode;
use function intdiv;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function ltrim;
use function pack;
use function rtrim;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function stripos;
use function strlen;
use function strpos;
use function substr;
use function unpack;
use InvalidArgumentException;
use OverflowException;
use stdClass;
use ValueError;
use WeakMap;

use Bootgly\ADI\Validation\Schema\Formats;
use Bootgly\ADI\Validation\Schema\Pointer;
use Bootgly\ADI\Validation\Schema\Specification;


/**
 * JSON Schema (Draft 2020-12) validator and annotation extractor.
 *
 * Complements `Validation\Renderer` (which renders rule sets to Draft 2020-12
 * schemas) by validating values directly against JSON Schema documents,
 * supporting both standard conditional schemas (`if`/`then`/`else` + `const`)
 * and two-stage discriminated schemas (`$stages`), plus annotation extraction
 * (`extract()` for `x-ref` and other `x-*` annotations).
 *
 * Strict fail-closed contract:
 * - Unknown validation keywords (outside supported Draft 2020-12 keywords,
 *   standard metadata annotations and `x-*` extensions; `$id` is allowed at
 *   document root only and `$vocabulary` is refused), invalid keyword
 *   arguments, unsupported `format` names, invalid `pattern` regexes, remote
 *   or non-schema `$ref`s, unguarded `$ref` cycles and oversized schema DAGs
 *   throw `InvalidArgumentException` upfront — even inside unvisited branches.
 * - Recursion depth (`$depth`), live call-stack frames (`$depth * 4`), `$ref`
 *   chain depth and visited schema×value nodes (`$limit`, shared across
 *   `required`, `dependentRequired`, `properties`, `additionalProperties: false`,
 *   Stage 1 and Stage 2) are strictly bounded; hitting any bound — or
 *   encountering PCRE runtime errors, invalid UTF-8 strings/keys, circular
 *   `stdClass` values, leading-NUL `stdClass` keys or non-JSON values in
 *   `uniqueItems` — fails closed and never inverts inside `not`, `if`,
 *   `anyOf`, `oneOf` or `contains`.
 *
 * Draft 2020-12 numeric & PHP `{}` vs `[]` rules:
 * - Per Draft 2020-12 §4.2.1, `type: integer` accepts `int` and finite
 *   zero-fraction floats (`1.0`, `2.0`, `-0.0`); non-finite floats (`NAN`,
 *   `INF`, `-INF`) and `bool` are always rejected.
 * - Exact `stdClass` (`json_decode($json)`) is always a JSON object (never
 *   `array`) and refuses leading-NUL property names.
 * - Non-list associative arrays are always JSON objects; non-empty lists are
 *   always JSON arrays.
 * - Empty PHP `[]` is evaluated concretely: when a schema does not exclusively
 *   require `'object'` or `'array'`, `[]` is tested as a JSON array (`[]`) and
 *   then as a JSON object (`{}`) — passing if either concrete JSON value
 *   satisfies the entire schema node (`const`/`enum`, combinators, `$ref` and
 *   `if`/`then`/`else` included) with exact parity in `extract()`.
 */
final class Schema
{
   /** Exact IEEE-754 double equal to `2^63` (`PHP_INT_MAX + 1`). */
   private const float TWO_POW_63 = 9223372036854775808.0;


   /**
    * Precompile a JSON Schema document and optional Stage-2 discriminator
    * schemas once into a reusable `Specification` for repeated `Schema::check()`
    * and `Schema::extract()` calls without re-normalizing or re-verifying the
    * schema tree on each invocation.
    *
    * Validated `const` and `enum` values are deep-copied during compilation;
    * opaque `x-*` and metadata annotations (`default`, `examples`, etc.) keep
    * caller object handles by reference and should not be mutated after compiling.
    *
    * @param array<string,mixed>|bool|stdClass $schema Root JSON Schema.
    * @param array<string,array<int|string,array<string,mixed>|bool|stdClass>> $stages
    *        Optional two-stage discriminator schemas.
    * @param int $depth Maximum container/schema/`$ref` nesting depth (must be `>= 1`).
    * @param int $limit Maximum visited schema nodes during compilation and default runtime limit (must be `>= 1`).
    *
    * @return Specification
    *
    * @throws InvalidArgumentException On invalid `$depth`/`$limit`, unsupported
    *                                  keywords, invalid schema/stages or `$ref` errors.
    */
   public static function compile (
      array|bool|stdClass $schema,
      array $stages = [],
      int $depth = 64,
      int $limit = 10_000
   ): Specification
   {
      // :
      return Specification::compile($schema, $stages, $depth, $limit);
   }

   /**
    * Validate `$value` against a JSON Schema document (or precompiled
    * `Specification`) and optional Stage-2 discriminated schemas, returning
    * `"$.path: message"` issues (`[]` = valid).
    *
    * @param array<string,mixed>|bool|stdClass|Specification $schema Root JSON Schema or precompiled `Specification`.
    * @param mixed $value Value to validate (array mode or `stdClass` mode).
    * @param array<string,array<int|string,array<string,mixed>|bool|stdClass>> $stages
    *        Two-stage discriminator schemas: `['discriminatorField' => ['valueA' => $stageSchemaA, ...]]`.
    *        Must be empty when `$schema` is a precompiled `Specification`.
    * @param null|int $depth Maximum container/schema/`$ref` nesting depth (`>= 1`; defaults to `Specification::$depth` or `64`).
    * @param null|int $limit Maximum visited schema×value nodes (`>= 1`; defaults to `Specification::$limit` or `10_000`).
    * @param string $path Root path prefix for reported issues (defaults to `'$'`).
    *
    * @return list<string>
    *
    * @throws InvalidArgumentException On invalid `$depth`/`$limit`, unsupported
    *                                  keywords, invalid schema/stages or `$ref` errors.
    */
   public static function check (
      array|bool|stdClass|Specification $schema,
      mixed $value,
      array $stages = [],
      null|int $depth = null,
      null|int $limit = null,
      string $path = '$'
   ): array
   {
      if ($schema instanceof Specification) {
         if ($stages !== []) {
            throw new InvalidArgumentException(
               'Cannot pass $stages alongside a precompiled Specification; pass $stages to Schema::compile().'
            );
         }
         $depth ??= $schema->depth;
         $limit ??= $schema->limit;
         if ($depth < 1) {
            throw new InvalidArgumentException("Validation depth must be at least 1, got {$depth}.");
         }
         if ($limit < 1) {
            throw new InvalidArgumentException("Validation limit must be at least 1, got {$limit}.");
         }

         $Specification = $schema;
      }
      else {
         $depth ??= 64;
         $limit ??= 10_000;
         $Specification = Specification::compile($schema, $stages, $depth, $limit);
      }

      $root = $Specification->root;
      $compiled = $Specification->compiled;
      $preparedStages = $Specification->stages;

      $visits = 0;
      $aborted = false;
      /** @var list<string> $issues */
      $issues = [];
      /** @var array<string,true> $refs */
      $refs = [];
      /** @var WeakMap<stdClass,array<int|string,mixed>> $Objects */
      $Objects = new WeakMap;

      // @ Stage 1 — root / envelope schema
      self::evaluate($root, $root, $value, $path, $depth, 0, 0, $limit, $visits, $aborted, $refs, $issues, $compiled, '#', null, $Objects);

      // ?: Return Stage 1 issues immediately (or no Stage 2 configured)
      if ($issues !== [] || $aborted === true || $preparedStages === []) {
         return $issues;
      }

      // @ Stage 2 — discriminated schemas
      $entries = self::read($value, $path, $aborted, $issues, $Objects);
      if ($entries === null) {
         if ($issues === []) {
            $issues[] = "{$path}: expected object";
         }

         return $issues;
      }

      foreach ($preparedStages as $field => $map) {
         if (array_key_exists($field, $entries) === false) {
            $issues[] = "{$path}.{$field}: required";

            continue;
         }

         $discriminator = $entries[$field];
         if (
            is_float($discriminator)
            && is_finite($discriminator)
            && floor($discriminator) === $discriminator
            && $discriminator >= -self::TWO_POW_63
            && $discriminator < self::TWO_POW_63
         ) {
            $discriminator = (int) $discriminator;
         }
         if ((is_string($discriminator) === false && is_int($discriminator) === false) || array_key_exists($discriminator, $map) === false) {
            $issues[] = "{$path}.{$field}: unsupported discriminator value";

            continue;
         }

         [$stageRoot, $stageCompiled] = $map[$discriminator];
         /** @var array<string,true> $stageRefs */
         $stageRefs = [];
         self::evaluate($stageRoot, $stageRoot, $value, $path, $depth, 0, 0, $limit, $visits, $aborted, $stageRefs, $issues, $stageCompiled, '#', null, $Objects);
         if ($aborted === true) {
            break;
         }
      }

      // :
      return $issues;
   }

   /**
    * Walk `$schema` (or precompiled `Specification`), resolving `$defs`/`$ref`,
    * `allOf`/`anyOf`/`oneOf`, `if`/`then`/`else`, `contains` and `$stages` over
    * `$value`, and return every node whose active schema declares `$annotation`
    * (e.g. `'x-ref'`).
    *
    * @param array<string,mixed>|bool|stdClass|Specification $schema Root JSON Schema or precompiled `Specification`.
    * @param mixed $value Value to traverse.
    * @param string $annotation Annotation keyword to extract (e.g. `'x-ref'`).
    * @param array<string,array<int|string,array<string,mixed>|bool|stdClass>> $stages
    *        Optional two-stage discriminator schemas (must be empty when `$schema` is a `Specification`).
    * @param null|int $depth Maximum nesting depth (`>= 1`; defaults to `Specification::$depth` or `64`).
    * @param null|int $limit Maximum visited schema×value nodes (`>= 1`; defaults to `Specification::$limit` or `10_000`).
    * @param string $path Root path prefix (defaults to `'$'`).
    *
    * @return list<array{path:string, annotation:mixed, value:mixed}>
    *
    * @throws InvalidArgumentException On invalid arguments/schema, `$ref` errors,
    *                                  leading-NUL `stdClass` keys, PCRE/UTF-8
    *                                  errors or depth/visit overflow.
    */
   public static function extract (
      array|bool|stdClass|Specification $schema,
      mixed $value,
      string $annotation,
      array $stages = [],
      null|int $depth = null,
      null|int $limit = null,
      string $path = '$'
   ): array
   {
      // ?
      if ($annotation === '') {
         throw new InvalidArgumentException('Annotation name must not be empty.');
      }

      if ($schema instanceof Specification) {
         if ($stages !== []) {
            throw new InvalidArgumentException(
               'Cannot pass $stages alongside a precompiled Specification; pass $stages to Schema::compile().'
            );
         }
         $depth ??= $schema->depth;
         $limit ??= $schema->limit;
         if ($depth < 1) {
            throw new InvalidArgumentException("Validation depth must be at least 1, got {$depth}.");
         }
         if ($limit < 1) {
            throw new InvalidArgumentException("Validation limit must be at least 1, got {$limit}.");
         }

         $Specification = $schema;
      }
      else {
         $depth ??= 64;
         $limit ??= 10_000;
         $Specification = Specification::compile($schema, $stages, $depth, $limit);
      }

      $root = $Specification->root;
      $compiled = $Specification->compiled;
      $preparedStages = $Specification->stages;

      $visits = 0;
      /** @var list<array{path:string, annotation:mixed, value:mixed}> $found */
      $found = [];
      /** @var array<string,true> $dedup */
      $dedup = [];
      /** @var array<string,true> $refs */
      $refs = [];
      /** @var WeakMap<stdClass,array<int|string,mixed>> $Objects */
      $Objects = new WeakMap;

      // @ Walk Stage 1 (root / envelope)
      self::collect($root, $root, $value, $annotation, $path, '#', $depth, 0, 0, $limit, $visits, $refs, $found, $dedup, $compiled, '#', null, $Objects);

      // @ Walk Stage 2 (matched discriminator schemas)
      if ($preparedStages !== []) {
         $entries = self::unpack($value, $path, $Objects);
         if ($entries !== null) {
            foreach ($preparedStages as $field => $map) {
               if (array_key_exists($field, $entries) === false) {
                  continue;
               }
               $discriminator = $entries[$field];
               if (
                  is_float($discriminator)
                  && is_finite($discriminator)
                  && floor($discriminator) === $discriminator
                  && $discriminator >= -self::TWO_POW_63
                  && $discriminator < self::TWO_POW_63
               ) {
                  $discriminator = (int) $discriminator;
               }
               if ((is_string($discriminator) === false && is_int($discriminator) === false) || array_key_exists($discriminator, $map) === false) {
                  continue;
               }

               [$stageRoot, $stageCompiled] = $map[$discriminator];
               /** @var array<string,true> $stageRefs */
               $stageRefs = [];
               self::collect($stageRoot, $stageRoot, $value, $annotation, $path, '#', $depth, 0, 0, $limit, $visits, $stageRefs, $found, $dedup, $stageCompiled, '#', null, $Objects);
            }
         }
      }

      // :
      return $found;
   }

   /**
    * Evaluate one normalized schema node against `$value`.
    *
    * When `$value === []` enters an instance node with `$emptyKind === null`,
    * dispatches cleanly to concrete `'array'` and/or `'object'` evaluation
    * (`apply()`) so every keyword (`type`, `const`, `enum`, combinators, `$ref`,
    * `if`/`then`/`else`) sees one sound concrete JSON value with zero state
    * leakage or order dependence.
    *
    * @param array<string,mixed>|bool $root
    * @param array<string,mixed>|bool $schema
    * @param array<string,true> $refs Active `$ref` pointers at this instance node (passed by ref with `finally` unwind).
    * @param list<string> $issues
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    */
   private static function evaluate (
      array|bool $root,
      array|bool $schema,
      mixed $value,
      string $path,
      int $depth,
      int $level,
      int $frames,
      int $limit,
      int &$visits,
      bool &$aborted,
      array &$refs,
      array &$issues,
      array $compiled,
      string $schemaPointer,
      null|string $emptyKind,
      WeakMap $Objects
   ): void
   {
      // ? Already aborted by depth/visit/PCRE/UTF-8/NUL/cycle bound
      if ($aborted === true) {
         return;
      }

      // ? Visit budget bound
      $visits++;
      if ($visits > $limit) {
         $aborted = true;
         $issues[] = "{$path}: validation limit {$limit} exceeded";

         return;
      }

      // ? Container depth and live call-stack frame bounds
      if ($level > $depth || $frames > $depth * 4) {
         $aborted = true;
         $issues[] = "{$path}: maximum depth {$depth} exceeded";

         return;
      }

      // ?: Boolean schema
      if (is_bool($schema)) {
         if ($schema === false) {
            $issues[] = "{$path}: schema does not allow any value";
         }

         return;
      }

      // @ Empty PHP `[]` at an unresolved instance node: evaluate concrete interpretations
      if ($value === [] && $emptyKind === null) {
         /** @var null|list<string> $explicitTypes */
         $explicitTypes = null;
         if (array_key_exists('type', $schema)) {
            /** @var string|list<string> $rawType */
            $rawType = $schema['type'];
            $explicitTypes = is_array($rawType) ? $rawType : [$rawType];
         }

         $tryArray = $explicitTypes === null || self::contain($explicitTypes, 'array');
         $tryObject = $explicitTypes === null || self::contain($explicitTypes, 'object');

         // ?: Exclusively `'object'` (e.g. `type: object`) — single concrete pass
         if ($tryObject && $tryArray === false) {
            self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $issues, $compiled, $schemaPointer, 'object', $Objects);

            return;
         }

         // ?: Exclusively `'array'` or neither (e.g. `type: array` or `type: string`) — single concrete pass
         if ($tryArray === false || $tryObject === false) {
            self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $issues, $compiled, $schemaPointer, 'array', $Objects);

            return;
         }

         // # Both `'array'` and `'object'` allowed: pass if either concrete JSON value conforms
         $arrayIssues = [];
         self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $arrayIssues, $compiled, $schemaPointer, 'array', $Objects);
         if ($aborted === true) {
            foreach ($arrayIssues as $issue) {
               $issues[] = $issue;
            }

            return;
         }
         if ($arrayIssues === []) {
            return;
         }

         $objectIssues = [];
         self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $objectIssues, $compiled, $schemaPointer, 'object', $Objects);
         if ($aborted === true) {
            foreach ($objectIssues as $issue) {
               $issues[] = $issue;
            }

            return;
         }
         if ($objectIssues === []) {
            return;
         }

         // ! Both interpretations failed: prefer non-type-mismatch side or deduplicate merged issues
         $arrayType = self::detect($arrayIssues, $path);
         $objectType = self::detect($objectIssues, $path);

         if ($objectType && $arrayType === false) {
            foreach ($arrayIssues as $issue) {
               $issues[] = $issue;
            }
         }
         else if ($arrayType) {
            foreach ($objectIssues as $issue) {
               $issues[] = $issue;
            }
         }
         else {
            /** @var array<string,true> $seen */
            $seen = [];
            foreach ($objectIssues as $issue) {
               if (isset($seen[$issue]) === false) {
                  $seen[$issue] = true;
                  $issues[] = $issue;
               }
            }
            foreach ($arrayIssues as $issue) {
               if (isset($seen[$issue]) === false) {
                  $seen[$issue] = true;
                  $issues[] = $issue;
               }
            }
         }

         return;
      }

      // @ Non-empty value or already-concrete empty `[]`
      self::apply($root, $schema, $value, $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $issues, $compiled, $schemaPointer, $emptyKind, $Objects);
   }

   /**
    * Apply all keywords of a concrete schema map to `$value` (when `$value === []`,
    * `$emptyKind` is strictly `'array'` or `'object'`).
    *
    * @param array<string,mixed>|bool $root
    * @param array<string,mixed> $schema
    * @param array<string,true> $refs
    * @param list<string> $issues
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    */
   private static function apply (
      array|bool $root,
      array $schema,
      mixed $value,
      string $path,
      int $depth,
      int $level,
      int $frames,
      int $limit,
      int &$visits,
      bool &$aborted,
      array &$refs,
      array &$issues,
      array $compiled,
      string $schemaPointer,
      null|string $emptyKind,
      WeakMap $Objects
   ): void
   {
      // @ `type`
      if (array_key_exists('type', $schema)) {
         /** @var string|list<string> $rawType */
         $rawType = $schema['type'];
         $allowedTypes = is_array($rawType) ? $rawType : [$rawType];

         $matched = false;
         foreach ($allowedTypes as $type) {
            if (self::match($type, $value, $emptyKind)) {
               $matched = true;
               break;
            }
         }
         if ($matched === false) {
            $expected = implode('|', $allowedTypes);
            $issues[] = "{$path}: expected {$expected}";

            return;
         }
      }

      // @ `$ref` (Draft 2020-12: sibling keywords also evaluate!)
      if (array_key_exists('$ref', $schema) && is_string($schema['$ref'])) {
         $tokens = Pointer::decode($schema['$ref']);
         $canonical = Pointer::format($tokens);
         if (isset($refs[$canonical])) {
            throw new InvalidArgumentException("Circular JSON Schema \$ref detected at '{$canonical}'.");
         }
         if (count($refs) >= $depth) {
            $aborted = true;
            $issues[] = "{$path}: maximum depth {$depth} exceeded";

            return;
         }

         $target = Pointer::navigate($root, $tokens);
         $refs[$canonical] = true;
         try {
            self::evaluate($root, $target, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $issues, $compiled, $canonical, $emptyKind, $Objects);
         }
         finally {
            unset($refs[$canonical]);
         }
         if ($aborted === true) {
            return;
         }
      }

      // @ `const` (exact canonical JSON equality, O(1) precompiled target)
      if (array_key_exists('const', $schema)) {
         [$expected, $preview] = $compiled['const'][$schemaPointer] ?? [
            $rawExpected = Specification::encode($schema['const'], $depth),
            $rawExpected,
         ];
         $canonicalInput = ($value === [] && $emptyKind === 'object') ? new stdClass : $value;
         $actual = null;
         try {
            $actual = Specification::encode($canonicalInput, $depth, $level, $visits, $limit);
         }
         catch (OverflowException $Exception) {
            $aborted = true;
            $issues[] = "{$path}: {$Exception->getMessage()}";

            return;
         }
         catch (ValueError) {
            // non-JSON value never equals any JSON const
         }

         if ($actual !== $expected) {
            $matched = false;
            if (
               $actual !== null
               && is_array($value)
               && $value !== []
               && str_contains($actual, '[]')
               && str_contains($expected, '{}')
            ) {
               try {
                  $matched = self::reconcile($value, $schema['const'], $depth, $level, $visits, $limit, false);
               }
               catch (OverflowException $Exception) {
                  $aborted = true;
                  $issues[] = "{$path}: {$Exception->getMessage()}";

                  return;
               }
            }

            if ($matched === false) {
               $issues[] = "{$path}: must equal {$preview}";
            }
         }
      }

      // @ `enum` (exact canonical JSON equality, O(1) precompiled lookup)
      if (array_key_exists('enum', $schema) && is_array($schema['enum'])) {
         $canonicalInput = ($value === [] && $emptyKind === 'object') ? new stdClass : $value;
         $actual = null;
         try {
            $actual = Specification::encode($canonicalInput, $depth, $level, $visits, $limit);
         }
         catch (OverflowException $Exception) {
            $aborted = true;
            $issues[] = "{$path}: {$Exception->getMessage()}";

            return;
         }
         catch (ValueError) {
            // non-JSON value never equals any enum entry
         }

         if (isset($compiled['enum'][$schemaPointer])) {
            [$lookup, $preview, $reconcilable] = $compiled['enum'][$schemaPointer];
            $matched = $actual !== null && isset($lookup[$actual]);
            if (
               $matched === false
               && $reconcilable !== []
               && $actual !== null
               && is_array($value)
               && $value !== []
               && str_contains($actual, '[]')
            ) {
               try {
                  foreach ($reconcilable as $candidate) {
                     if (self::reconcile($value, $candidate, $depth, $level, $visits, $limit, false)) {
                        $matched = true;
                        break;
                     }
                  }
               }
               catch (OverflowException $Exception) {
                  $aborted = true;
                  $issues[] = "{$path}: {$Exception->getMessage()}";

                  return;
               }
            }

            if ($matched === false) {
               $issues[] = "{$path}: must be one of [{$preview}]";
            }
         }
         else {
            $matched = false;
            $encoded = [];
            $reconcilable = [];
            foreach ($schema['enum'] as $candidate) {
               $canonical = Specification::encode($candidate, $depth);
               $encoded[] = $canonical;
               if ($actual !== null && $actual === $canonical) {
                  $matched = true;
               }
               else if (str_contains($canonical, '{}')) {
                  $reconcilable[] = $candidate;
               }
            }
            if (
               $matched === false
               && $reconcilable !== []
               && $actual !== null
               && is_array($value)
               && $value !== []
               && str_contains($actual, '[]')
            ) {
               try {
                  foreach ($reconcilable as $candidate) {
                     if (self::reconcile($value, $candidate, $depth, $level, $visits, $limit, false)) {
                        $matched = true;
                        break;
                     }
                  }
               }
               catch (OverflowException $Exception) {
                  $aborted = true;
                  $issues[] = "{$path}: {$Exception->getMessage()}";

                  return;
               }
            }
            if ($matched === false) {
               $list = implode(',', $encoded);
               $issues[] = "{$path}: must be one of [{$list}]";
            }
         }
      }

      // @ String keywords
      if (is_string($value)) {
         if (array_key_exists('minLength', $schema) || array_key_exists('maxLength', $schema)) {
            $length = Formats::measure($value);
            if ($length === null) {
               $aborted = true;
               $issues[] = "{$path}: invalid UTF-8 string";

               return;
            }
            if (array_key_exists('minLength', $schema) && is_int($schema['minLength']) && $length < $schema['minLength']) {
               $issues[] = "{$path}: at least {$schema['minLength']} characters";
            }
            if (array_key_exists('maxLength', $schema) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
               $issues[] = "{$path}: at most {$schema['maxLength']} characters";
            }
         }

         if (array_key_exists('pattern', $schema) && is_string($schema['pattern'])) {
            $matched = Formats::match($schema['pattern'], $value);
            if ($matched === null) {
               $aborted = true;
               $issues[] = "{$path}: pattern evaluation failed";

               return;
            }
            if ($matched === false) {
               $issues[] = "{$path}: does not match {$schema['pattern']}";
            }
         }

         if (array_key_exists('format', $schema) && is_string($schema['format'])) {
            if (Formats::check($schema['format'], $value) === false) {
               $issues[] = "{$path}: expected format {$schema['format']}";
            }
         }
      }

      // @ Number keywords (exact mixed int/float comparisons above 2^53)
      if (is_int($value) || is_float($value)) {
         $hasNumeric = array_key_exists('minimum', $schema)
            || array_key_exists('maximum', $schema)
            || array_key_exists('exclusiveMinimum', $schema)
            || array_key_exists('exclusiveMaximum', $schema)
            || array_key_exists('multipleOf', $schema);

         if ($hasNumeric) {
            if (is_float($value) && is_finite($value) === false) {
               $issues[] = "{$path}: expected finite number";
            }
            else {
               if (array_key_exists('minimum', $schema) && (is_int($schema['minimum']) || is_float($schema['minimum'])) && self::compare($value, $schema['minimum']) < 0) {
                  $issues[] = "{$path}: minimum {$schema['minimum']}";
               }
               if (array_key_exists('maximum', $schema) && (is_int($schema['maximum']) || is_float($schema['maximum'])) && self::compare($value, $schema['maximum']) > 0) {
                  $issues[] = "{$path}: maximum {$schema['maximum']}";
               }
               if (array_key_exists('exclusiveMinimum', $schema) && (is_int($schema['exclusiveMinimum']) || is_float($schema['exclusiveMinimum'])) && self::compare($value, $schema['exclusiveMinimum']) <= 0) {
                  $issues[] = "{$path}: must be greater than {$schema['exclusiveMinimum']}";
               }
               if (array_key_exists('exclusiveMaximum', $schema) && (is_int($schema['exclusiveMaximum']) || is_float($schema['exclusiveMaximum'])) && self::compare($value, $schema['exclusiveMaximum']) >= 0) {
                  $issues[] = "{$path}: must be less than {$schema['exclusiveMaximum']}";
               }
               if (array_key_exists('multipleOf', $schema) && (is_int($schema['multipleOf']) || is_float($schema['multipleOf']))) {
                  if (self::divide($value, $schema['multipleOf']) === false) {
                     $issues[] = "{$path}: must be a multiple of {$schema['multipleOf']}";
                  }
               }
            }
         }
      }

      $trackPointer = $compiled !== [];

      // @ Array & Object keywords (always concrete when `$value === []`)
      if ($value === []) {
         if ($emptyKind === 'object') {
            self::inspect($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $issues, $compiled, $schemaPointer, $Objects);
         }
         else {
            self::iterate($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $issues, $compiled, $schemaPointer, $Objects);
         }
         if ($aborted === true) {
            return;
         }
      }
      else if (is_array($value) && array_is_list($value)) {
         self::iterate($root, $schema, $value, $path, $depth, $level, $frames, $limit, $visits, $aborted, $issues, $compiled, $schemaPointer, $Objects);
         if ($aborted === true) {
            return;
         }
      }
      else if (($value instanceof stdClass && $value::class === stdClass::class) || is_array($value)) {
         $entries = self::read($value, $path, $aborted, $issues, $Objects);
         if ($aborted === true) {
            return;
         }
         if ($entries !== null) {
            self::inspect($root, $schema, $entries, $path, $depth, $level, $frames, $limit, $visits, $aborted, $issues, $compiled, $schemaPointer, $Objects);
            if ($aborted === true) {
               return;
            }
         }
      }

      // @ `allOf`
      if (array_key_exists('allOf', $schema) && is_array($schema['allOf'])) {
         $allPointer = $trackPointer ? Pointer::append($schemaPointer, 'allOf') : '';
         foreach ($schema['allOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $branchPointer = $trackPointer ? Pointer::append($allPointer, (string) $index) : '';
            self::evaluate($root, $branch, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $issues, $compiled, $branchPointer, $emptyKind, $Objects);
            if ($aborted === true) {
               return;
            }
         }
      }

      // @ `anyOf`
      if (array_key_exists('anyOf', $schema) && is_array($schema['anyOf'])) {
         $anyPointer = $trackPointer ? Pointer::append($schemaPointer, 'anyOf') : '';
         $matched = false;
         foreach ($schema['anyOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $branchIssues = [];
            $branchPointer = $trackPointer ? Pointer::append($anyPointer, (string) $index) : '';
            self::evaluate($root, $branch, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $branchIssues, $compiled, $branchPointer, $emptyKind, $Objects);
            if ($aborted === true) {
               foreach ($branchIssues as $issue) {
                  $issues[] = $issue;
               }

               return;
            }
            if ($branchIssues === []) {
               $matched = true;
               break;
            }
         }

         if ($matched === false) {
            $issues[] = "{$path}: does not match any allowed schema";
         }
      }

      // @ `oneOf`
      if (array_key_exists('oneOf', $schema) && is_array($schema['oneOf'])) {
         $onePointer = $trackPointer ? Pointer::append($schemaPointer, 'oneOf') : '';
         $matches = 0;
         foreach ($schema['oneOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $branchIssues = [];
            $branchPointer = $trackPointer ? Pointer::append($onePointer, (string) $index) : '';
            self::evaluate($root, $branch, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $branchIssues, $compiled, $branchPointer, $emptyKind, $Objects);
            if ($aborted === true) {
               foreach ($branchIssues as $issue) {
                  $issues[] = $issue;
               }

               return;
            }
            if ($branchIssues === []) {
               $matches++;
               if ($matches > 1) {
                  break;
               }
            }
         }

         if ($matches === 0) {
            $issues[] = "{$path}: must match exactly one schema (matched 0)";
         }
         else if ($matches > 1) {
            $issues[] = "{$path}: must match exactly one schema (matched multiple)";
         }
      }

      // @ `not`
      if (array_key_exists('not', $schema)) {
         /** @var array<string,mixed>|bool $notSchema */
         $notSchema = $schema['not'];
         $branchIssues = [];
         $notPointer = $trackPointer ? Pointer::append($schemaPointer, 'not') : '';
         self::evaluate($root, $notSchema, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $branchIssues, $compiled, $notPointer, $emptyKind, $Objects);
         if ($aborted === true) {
            foreach ($branchIssues as $issue) {
               $issues[] = $issue;
            }

            return;
         }
         if ($branchIssues === []) {
            $issues[] = "{$path}: must not match forbidden schema";
         }
      }

      // @ `if` / `then` / `else`
      if (array_key_exists('if', $schema)) {
         /** @var array<string,mixed>|bool $ifSchema */
         $ifSchema = $schema['if'];
         $probeIssues = [];
         $ifPointer = $trackPointer ? Pointer::append($schemaPointer, 'if') : '';
         self::evaluate($root, $ifSchema, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $probeIssues, $compiled, $ifPointer, $emptyKind, $Objects);
         if ($aborted === true) {
            foreach ($probeIssues as $issue) {
               $issues[] = $issue;
            }

            return;
         }

         if ($probeIssues === []) {
            if (array_key_exists('then', $schema)) {
               /** @var array<string,mixed>|bool $thenSchema */
               $thenSchema = $schema['then'];
               $thenPointer = $trackPointer ? Pointer::append($schemaPointer, 'then') : '';
               self::evaluate($root, $thenSchema, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $issues, $compiled, $thenPointer, $emptyKind, $Objects);
            }
         }
         else if (array_key_exists('else', $schema)) {
            /** @var array<string,mixed>|bool $elseSchema */
            $elseSchema = $schema['else'];
            $elsePointer = $trackPointer ? Pointer::append($schemaPointer, 'else') : '';
            self::evaluate($root, $elseSchema, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $issues, $compiled, $elsePointer, $emptyKind, $Objects);
         }
      }
   }

   /**
    * Evaluate array keywords on a JSON array instance.
    *
    * @param array<string,mixed>|bool $root
    * @param array<string,mixed> $schema
    * @param list<mixed> $items
    * @param list<string> $issues
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    */
   private static function iterate (
      array|bool $root,
      array $schema,
      array $items,
      string $path,
      int $depth,
      int $level,
      int $frames,
      int $limit,
      int &$visits,
      bool &$aborted,
      array &$issues,
      array $compiled,
      string $schemaPointer,
      WeakMap $Objects
   ): void
   {
      $total = count($items);
      $trackPointer = $compiled !== [];

      if (array_key_exists('minItems', $schema) && is_int($schema['minItems']) && $total < $schema['minItems']) {
         $issues[] = "{$path}: at least {$schema['minItems']} items";
      }
      if (array_key_exists('maxItems', $schema) && is_int($schema['maxItems']) && $total > $schema['maxItems']) {
         $issues[] = "{$path}: at most {$schema['maxItems']} items";
      }

      // @ `uniqueItems` in O(N) via canonical JSON (aborts fail-closed on non-JSON/invalid UTF-8/overflow)
      if (($schema['uniqueItems'] ?? false) === true && $total > 1) {
         $seen = [];
         foreach ($items as $index => $item) {
            try {
               $encoded = Specification::encode($item, $depth, $level + 1, $visits, $limit);
            }
            catch (OverflowException $Exception) {
               $aborted = true;
               $issues[] = "{$path}[{$index}]: {$Exception->getMessage()}";

               return;
            }
            catch (ValueError) {
               $aborted = true;
               $issues[] = "{$path}[{$index}]: invalid JSON value";

               return;
            }

            if (isset($seen[$encoded])) {
               $issues[] = "{$path}: items must be unique";
               break;
            }
            $seen[$encoded] = true;
         }
      }

      // @ `prefixItems` (Draft 2020-12 tuples)
      $start = 0;
      if (array_key_exists('prefixItems', $schema) && is_array($schema['prefixItems'])) {
         $start = count($schema['prefixItems']);
         $prefixBase = $trackPointer ? Pointer::append($schemaPointer, 'prefixItems') : '';
         foreach ($schema['prefixItems'] as $index => $prefixSchema) {
            if ($index >= $total) {
               break;
            }
            /** @var array<string,mixed>|bool $prefixSchema */
            /** @var array<string,true> $childRefs */
            $childRefs = [];
            $prefixPointer = $trackPointer ? Pointer::append($prefixBase, (string) $index) : '';
            self::evaluate($root, $prefixSchema, $items[$index], "{$path}[{$index}]", $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $prefixPointer, null, $Objects);
            if ($aborted === true) {
               return;
            }
         }
      }

      // @ `items` (all items, or items after `prefixItems` per Draft 2020-12)
      if (array_key_exists('items', $schema)) {
         /** @var array<string,mixed>|bool $itemSchema */
         $itemSchema = $schema['items'];
         $itemsPointer = $trackPointer ? Pointer::append($schemaPointer, 'items') : '';
         for ($index = $start; $index < $total; $index++) {
            /** @var array<string,true> $childRefs */
            $childRefs = [];
            self::evaluate($root, $itemSchema, $items[$index], "{$path}[{$index}]", $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $itemsPointer, null, $Objects);
            if ($aborted === true) {
               return;
            }
         }
      }

      // @ `contains` + `minContains` / `maxContains`
      if (array_key_exists('contains', $schema)) {
         /** @var array<string,mixed>|bool $containsSchema */
         $containsSchema = $schema['contains'];
         $containsPointer = $trackPointer ? Pointer::append($schemaPointer, 'contains') : '';
         $matches = 0;
         foreach ($items as $index => $item) {
            $itemIssues = [];
            /** @var array<string,true> $childRefs */
            $childRefs = [];
            self::evaluate($root, $containsSchema, $item, "{$path}[{$index}]", $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $itemIssues, $compiled, $containsPointer, null, $Objects);
            if ($aborted === true) {
               foreach ($itemIssues as $issue) {
                  $issues[] = $issue;
               }

               return;
            }
            if ($itemIssues === []) {
               $matches++;
            }
         }

         $minContains = array_key_exists('minContains', $schema) && is_int($schema['minContains'])
            ? $schema['minContains']
            : 1;
         $maxContains = array_key_exists('maxContains', $schema) && is_int($schema['maxContains'])
            ? $schema['maxContains']
            : null;

         if ($matches < $minContains) {
            $issues[] = "{$path}: at least {$minContains} matching items required";
         }
         if ($maxContains !== null && $matches > $maxContains) {
            $issues[] = "{$path}: at most {$maxContains} matching items allowed";
         }
      }
   }

   /**
    * Evaluate object keywords on a JSON object instance.
    *
    * Charges `$visits` on every `required`, `dependentRequired`, `properties`
    * lookup and rejected `additionalProperties: false` check, and avoids
    * O(|entries|) scans when neither `propertyNames` nor an effective
    * `additionalProperties` applies.
    *
    * @param array<string,mixed>|bool $root
    * @param array<string,mixed> $schema
    * @param array<int|string,mixed> $entries
    * @param list<string> $issues
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    */
   private static function inspect (
      array|bool $root,
      array $schema,
      array $entries,
      string $path,
      int $depth,
      int $level,
      int $frames,
      int $limit,
      int &$visits,
      bool &$aborted,
      array &$issues,
      array $compiled,
      string $schemaPointer,
      WeakMap $Objects
   ): void
   {
      $total = count($entries);
      $trackPointer = $compiled !== [];

      if (array_key_exists('minProperties', $schema) && is_int($schema['minProperties']) && $total < $schema['minProperties']) {
         $issues[] = "{$path}: at least {$schema['minProperties']} properties";
      }
      if (array_key_exists('maxProperties', $schema) && is_int($schema['maxProperties']) && $total > $schema['maxProperties']) {
         $issues[] = "{$path}: at most {$schema['maxProperties']} properties";
      }

      // @ `required` (charged against `$limit`)
      if (array_key_exists('required', $schema) && is_array($schema['required'])) {
         foreach ($schema['required'] as $required) {
            /** @var string $required */
            $visits++;
            if ($visits > $limit) {
               $aborted = true;
               $issues[] = "{$path}: validation limit {$limit} exceeded";

               return;
            }
            if (array_key_exists($required, $entries) === false) {
               $issues[] = "{$path}.{$required}: required";
            }
         }
      }

      // @ `dependentRequired` (charged against `$limit`)
      if (array_key_exists('dependentRequired', $schema) && is_array($schema['dependentRequired'])) {
         foreach ($schema['dependentRequired'] as $trigger => $needed) {
            /** @var string $trigger */
            $visits++;
            if ($visits > $limit) {
               $aborted = true;
               $issues[] = "{$path}: validation limit {$limit} exceeded";

               return;
            }
            if (array_key_exists($trigger, $entries) === false) {
               continue;
            }
            /** @var list<string> $needed */
            foreach ($needed as $required) {
               $visits++;
               if ($visits > $limit) {
                  $aborted = true;
                  $issues[] = "{$path}: validation limit {$limit} exceeded";

                  return;
               }
               if (array_key_exists($required, $entries) === false) {
                  $issues[] = "{$path}.{$required}: required when {$trigger} is present";
               }
            }
         }
      }

      /** @var array<int|string,array<string,mixed>|bool> $properties */
      $properties = array_key_exists('properties', $schema) && is_array($schema['properties'])
         ? $schema['properties']
         : [];
      $hasAdditional = array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== true;
      $hasPropertyNames = array_key_exists('propertyNames', $schema);

      // ?: No per-member constraints — avoid O(|entries|) scan completely
      if ($properties === [] && $hasAdditional === false && $hasPropertyNames === false) {
         return;
      }

      $propertiesBase = $trackPointer && $properties !== [] ? Pointer::append($schemaPointer, 'properties') : '';

      // ?: Only `properties` constraints — iterate the smaller of `$properties` and `$entries` (charged per probe)
      if ($hasAdditional === false && $hasPropertyNames === false) {
         if ($total === 0) {
            return;
         }
         if (count($properties) < $total) {
            foreach ($properties as $propKey => $propSchema) {
               if (array_key_exists($propKey, $entries) === false) {
                  $visits++;
                  if ($visits > $limit) {
                     $aborted = true;
                     $issues[] = "{$path}: validation limit {$limit} exceeded";

                     return;
                  }

                  continue;
               }
               $keyName = (string) $propKey;
               /** @var array<string,true> $childRefs */
               $childRefs = [];
               $propPointer = $trackPointer ? Pointer::append($propertiesBase, $keyName) : '';
               self::evaluate($root, $propSchema, $entries[$propKey], "{$path}.{$keyName}", $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $propPointer, null, $Objects);
               if ($aborted === true) {
                  return;
               }
            }
         }
         else {
            foreach ($entries as $key => $item) {
               $keyName = (string) $key;
               if (array_key_exists($keyName, $properties) === false) {
                  $visits++;
                  if ($visits > $limit) {
                     $aborted = true;
                     $issues[] = "{$path}: validation limit {$limit} exceeded";

                     return;
                  }

                  continue;
               }
               /** @var array<string,true> $childRefs */
               $childRefs = [];
               $propPointer = $trackPointer ? Pointer::append($propertiesBase, $keyName) : '';
               self::evaluate($root, $properties[$keyName], $item, "{$path}.{$keyName}", $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $propPointer, null, $Objects);
               if ($aborted === true) {
                  return;
               }
            }
         }

         return;
      }

      $additionalPointer = $trackPointer && $hasAdditional ? Pointer::append($schemaPointer, 'additionalProperties') : '';
      $namesPointer = $trackPointer && $hasPropertyNames ? Pointer::append($schemaPointer, 'propertyNames') : '';

      // @@ Walk object members (every iteration charges `$visits` via `evaluate()` or `additionalProperties: false`)
      foreach ($entries as $key => $item) {
         $keyName = (string) $key;
         $childPath = "{$path}.{$keyName}";

         if ($hasPropertyNames) {
            /** @var array<string,mixed>|bool $nameSchema */
            $nameSchema = $schema['propertyNames'];
            /** @var array<string,true> $nameRefs */
            $nameRefs = [];
            self::evaluate($root, $nameSchema, $keyName, $childPath, $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $nameRefs, $issues, $compiled, $namesPointer, null, $Objects);
            if ($aborted === true) {
               return;
            }
         }

         if (array_key_exists($keyName, $properties)) {
            /** @var array<string,true> $childRefs */
            $childRefs = [];
            $propPointer = $trackPointer ? Pointer::append($propertiesBase, $keyName) : '';
            self::evaluate($root, $properties[$keyName], $item, $childPath, $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $propPointer, null, $Objects);
            if ($aborted === true) {
               return;
            }
         }
         else if ($hasAdditional) {
            /** @var array<string,mixed>|bool $additional */
            $additional = $schema['additionalProperties'];
            if ($additional === false) {
               $visits++;
               if ($visits > $limit) {
                  $aborted = true;
                  $issues[] = "{$childPath}: validation limit {$limit} exceeded";

                  return;
               }
               $issues[] = "{$childPath}: unknown property";
            }
            else if ($additional !== true) {
               /** @var array<string,true> $childRefs */
               $childRefs = [];
               self::evaluate($root, $additional, $item, $childPath, $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $childRefs, $issues, $compiled, $additionalPointer, null, $Objects);
               if ($aborted === true) {
                  return;
               }
            }
         }
      }
   }

   /**
    * Recursively collect active annotations matching `$annotation` along `$value`.
    *
    * @param array<string,mixed>|bool $root
    * @param array<string,mixed>|bool $schema
    * @param array<string,true> $refs Active `$ref` pointers at this instance node.
    * @param list<array{path:string, annotation:mixed, value:mixed}> $found
    * @param array<string,true> $dedup
    * @param array{const?:array<string,array{0:string,1:string}>,enum?:array<string,array{0:array<string,true>,1:string,2:list<mixed>}>} $compiled
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    */
   private static function collect (
      array|bool $root,
      array|bool $schema,
      mixed $value,
      string $annotation,
      string $path,
      string $instancePointer,
      int $depth,
      int $level,
      int $frames,
      int $limit,
      int &$visits,
      array &$refs,
      array &$found,
      array &$dedup,
      array $compiled,
      string $schemaPointer,
      null|string $emptyKind,
      WeakMap $Objects
   ): void
   {
      $visits++;
      if ($visits > $limit) {
         throw new InvalidArgumentException("Validation limit {$limit} exceeded at {$path}.");
      }
      if ($level > $depth || $frames > $depth * 4) {
         throw new InvalidArgumentException("Maximum depth {$depth} exceeded at {$path}.");
      }
      if (is_bool($schema)) {
         return;
      }

      // ! Resolve concrete `'array'`/`'object'` interpretation once when `$value === []` enters an instance node
      if ($value === [] && $emptyKind === null) {
         /** @var null|list<string> $explicitTypes */
         $explicitTypes = null;
         if (array_key_exists('type', $schema)) {
            /** @var string|list<string> $rawType */
            $rawType = $schema['type'];
            $explicitTypes = is_array($rawType) ? $rawType : [$rawType];
         }

         $tryArray = $explicitTypes === null || self::contain($explicitTypes, 'array');
         $tryObject = $explicitTypes === null || self::contain($explicitTypes, 'object');

         if ($tryObject && $tryArray === false) {
            $emptyKind = 'object';
         }
         else if ($tryArray === false || $tryObject === false) {
            $emptyKind = 'array';
         }
         else {
            $aborted = false;
            $arrayProbe = [];
            self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $arrayProbe, $compiled, $schemaPointer, 'array', $Objects);
            if ($aborted === true) {
               throw new InvalidArgumentException($arrayProbe[0] ?? "Extraction limit exceeded at {$path}.");
            }
            if ($arrayProbe === []) {
               $emptyKind = 'array';
            }
            else {
               $aborted = false;
               $objectProbe = [];
               self::apply($root, $schema, [], $path, $depth, $level, $frames, $limit, $visits, $aborted, $refs, $objectProbe, $compiled, $schemaPointer, 'object', $Objects);
               if ($aborted === true) {
                  throw new InvalidArgumentException($objectProbe[0] ?? "Extraction limit exceeded at {$path}.");
               }
               if ($objectProbe === []) {
                  $emptyKind = 'object';
               }
               else {
                  $arrayType = self::detect($arrayProbe, $path);
                  $emptyKind = $arrayType ? 'object' : 'array';
               }
            }
         }
      }

      // @ Record annotation declared on this active schema node (keyed by canonical RFC 6901 instance pointer)
      if (array_key_exists($annotation, $schema)) {
         $tag = $schema[$annotation];
         try {
            $encodedTag = Specification::encode($tag, $depth, 0, $visits, $limit);
         }
         catch (OverflowException $Exception) {
            throw new InvalidArgumentException("{$path}: {$Exception->getMessage()}", previous: $Exception);
         }
         catch (ValueError) {
            $encodedTag = '';
         }
         $dedupKey = "{$instancePointer}\0{$encodedTag}";
         if ($encodedTag === '' || isset($dedup[$dedupKey]) === false) {
            if ($encodedTag !== '') {
               $dedup[$dedupKey] = true;
            }
            $found[] = ['path' => $path, 'annotation' => $tag, 'value' => $value];
         }
      }

      // @ Follow `$ref` (and continue with sibling keywords)
      if (array_key_exists('$ref', $schema) && is_string($schema['$ref'])) {
         $tokens = Pointer::decode($schema['$ref']);
         $canonical = Pointer::format($tokens);
         if (isset($refs[$canonical])) {
            throw new InvalidArgumentException("Circular JSON Schema \$ref detected at '{$canonical}'.");
         }
         if (count($refs) >= $depth) {
            throw new InvalidArgumentException("Maximum depth {$depth} exceeded at {$path}.");
         }

         $target = Pointer::navigate($root, $tokens);
         $refs[$canonical] = true;
         try {
            self::collect($root, $target, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $canonical, $emptyKind, $Objects);
         }
         finally {
            unset($refs[$canonical]);
         }
      }

      $trackPointer = $compiled !== [];

      // @ Array items (`prefixItems` + `items` + `contains`) or Object members (`properties` + `additionalProperties`)
      if (is_array($value) && $value !== [] && array_is_list($value)) {
         $total = count($value);
         $start = 0;

         if (array_key_exists('prefixItems', $schema) && is_array($schema['prefixItems'])) {
            $start = count($schema['prefixItems']);
            $prefixBase = $trackPointer ? Pointer::append($schemaPointer, 'prefixItems') : '';
            foreach ($schema['prefixItems'] as $index => $prefixSchema) {
               if ($index >= $total) {
                  break;
               }
               /** @var array<string,mixed>|bool $prefixSchema */
               /** @var array<string,true> $childRefs */
               $childRefs = [];
               $prefixPointer = $trackPointer ? Pointer::append($prefixBase, (string) $index) : '';
               self::collect($root, $prefixSchema, $value[$index], $annotation, "{$path}[{$index}]", Pointer::append($instancePointer, (string) $index), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $prefixPointer, null, $Objects);
            }
         }

         if (array_key_exists('items', $schema)) {
            /** @var array<string,mixed>|bool $itemSchema */
            $itemSchema = $schema['items'];
            $itemsPointer = $trackPointer ? Pointer::append($schemaPointer, 'items') : '';
            for ($index = $start; $index < $total; $index++) {
               /** @var array<string,true> $childRefs */
               $childRefs = [];
               self::collect($root, $itemSchema, $value[$index], $annotation, "{$path}[{$index}]", Pointer::append($instancePointer, (string) $index), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $itemsPointer, null, $Objects);
            }
         }

         if (array_key_exists('contains', $schema)) {
            /** @var array<string,mixed>|bool $containsSchema */
            $containsSchema = $schema['contains'];
            $containsPointer = $trackPointer ? Pointer::append($schemaPointer, 'contains') : '';
            foreach ($value as $index => $item) {
               $itemPath = "{$path}[{$index}]";
               $aborted = false;
               $probe = [];
               /** @var array<string,true> $probeRefs */
               $probeRefs = [];
               self::evaluate($root, $containsSchema, $item, $itemPath, $depth, $level + 1, $frames + 1, $limit, $visits, $aborted, $probeRefs, $probe, $compiled, $containsPointer, null, $Objects);
               if ($aborted === true) {
                  throw new InvalidArgumentException($probe[0] ?? "Extraction limit exceeded at {$itemPath}.");
               }
               if ($probe === []) {
                  /** @var array<string,true> $childRefs */
                  $childRefs = [];
                  self::collect($root, $containsSchema, $item, $annotation, $itemPath, Pointer::append($instancePointer, (string) $index), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $containsPointer, null, $Objects);
               }
            }
         }
      }
      else if ($value !== []) {
         $entries = self::unpack($value, $path, $Objects);
         if ($entries !== null && $entries !== []) {
            /** @var array<int|string,array<string,mixed>|bool> $properties */
            $properties = array_key_exists('properties', $schema) && is_array($schema['properties'])
               ? $schema['properties']
               : [];
            $additional = array_key_exists('additionalProperties', $schema) && is_array($schema['additionalProperties'])
               ? $schema['additionalProperties']
               : null;

            if ($properties !== [] || $additional !== null) {
               $propertiesBase = $trackPointer && $properties !== [] ? Pointer::append($schemaPointer, 'properties') : '';
               $additionalPointer = $trackPointer && $additional !== null ? Pointer::append($schemaPointer, 'additionalProperties') : '';

               if ($additional === null && count($properties) < count($entries)) {
                  foreach ($properties as $propKey => $propSchema) {
                     if (array_key_exists($propKey, $entries) === false) {
                        $visits++;
                        if ($visits > $limit) {
                           throw new InvalidArgumentException("Validation limit {$limit} exceeded at {$path}.");
                        }

                        continue;
                     }
                     $keyName = (string) $propKey;
                     /** @var array<string,true> $childRefs */
                     $childRefs = [];
                     $propPointer = $trackPointer ? Pointer::append($propertiesBase, $keyName) : '';
                     self::collect($root, $propSchema, $entries[$propKey], $annotation, "{$path}.{$keyName}", Pointer::append($instancePointer, $keyName), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $propPointer, null, $Objects);
                  }
               }
               else {
                  foreach ($entries as $key => $item) {
                     $keyName = (string) $key;

                     if (array_key_exists($keyName, $properties)) {
                        /** @var array<string,true> $childRefs */
                        $childRefs = [];
                        $propPointer = $trackPointer ? Pointer::append($propertiesBase, $keyName) : '';
                        self::collect($root, $properties[$keyName], $item, $annotation, "{$path}.{$keyName}", Pointer::append($instancePointer, $keyName), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $propPointer, null, $Objects);
                     }
                     else if ($additional !== null) {
                        /** @var array<string,mixed> $additional */
                        /** @var array<string,true> $childRefs */
                        $childRefs = [];
                        self::collect($root, $additional, $item, $annotation, "{$path}.{$keyName}", Pointer::append($instancePointer, $keyName), $depth, $level + 1, $frames + 1, $limit, $visits, $childRefs, $found, $dedup, $compiled, $additionalPointer, null, $Objects);
                     }
                     else {
                        $visits++;
                        if ($visits > $limit) {
                           throw new InvalidArgumentException("Validation limit {$limit} exceeded at {$path}.");
                        }
                     }
                  }
               }
            }
         }
      }

      // @ `allOf` — every branch is active
      if (array_key_exists('allOf', $schema) && is_array($schema['allOf'])) {
         $allPointer = $trackPointer ? Pointer::append($schemaPointer, 'allOf') : '';
         foreach ($schema['allOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $branchPointer = $trackPointer ? Pointer::append($allPointer, (string) $index) : '';
            self::collect($root, $branch, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $branchPointer, $emptyKind, $Objects);
         }
      }

      // @ `anyOf` — every matching branch is active
      if (array_key_exists('anyOf', $schema) && is_array($schema['anyOf'])) {
         $anyPointer = $trackPointer ? Pointer::append($schemaPointer, 'anyOf') : '';
         foreach ($schema['anyOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $aborted = false;
            $probe = [];
            $branchPointer = $trackPointer ? Pointer::append($anyPointer, (string) $index) : '';
            self::evaluate($root, $branch, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $probe, $compiled, $branchPointer, $emptyKind, $Objects);
            if ($aborted === true) {
               throw new InvalidArgumentException($probe[0] ?? "Extraction limit exceeded at {$path}.");
            }
            if ($probe === []) {
               self::collect($root, $branch, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $branchPointer, $emptyKind, $Objects);
            }
         }
      }

      // @ `oneOf` — active only when exactly one branch matches
      if (array_key_exists('oneOf', $schema) && is_array($schema['oneOf'])) {
         $onePointer = $trackPointer ? Pointer::append($schemaPointer, 'oneOf') : '';
         /** @var list<array{0:array<string,mixed>|bool,1:string}> $matching */
         $matching = [];
         foreach ($schema['oneOf'] as $index => $branch) {
            /** @var array<string,mixed>|bool $branch */
            $aborted = false;
            $probe = [];
            $branchPointer = $trackPointer ? Pointer::append($onePointer, (string) $index) : '';
            self::evaluate($root, $branch, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $probe, $compiled, $branchPointer, $emptyKind, $Objects);
            if ($aborted === true) {
               throw new InvalidArgumentException($probe[0] ?? "Extraction limit exceeded at {$path}.");
            }
            if ($probe === []) {
               $matching[] = [$branch, $branchPointer];
            }
         }
         if (count($matching) === 1) {
            self::collect($root, $matching[0][0], $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $matching[0][1], $emptyKind, $Objects);
         }
      }

      // @ `if` / `then` / `else`
      if (array_key_exists('if', $schema)) {
         /** @var array<string,mixed>|bool $ifSchema */
         $ifSchema = $schema['if'];
         $aborted = false;
         $probe = [];
         $ifPointer = $trackPointer ? Pointer::append($schemaPointer, 'if') : '';
         self::evaluate($root, $ifSchema, $value, $path, $depth, $level, $frames + 1, $limit, $visits, $aborted, $refs, $probe, $compiled, $ifPointer, $emptyKind, $Objects);
         if ($aborted === true) {
            throw new InvalidArgumentException($probe[0] ?? "Extraction limit exceeded at {$path}.");
         }

         if ($probe === []) {
            self::collect($root, $ifSchema, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $ifPointer, $emptyKind, $Objects);

            if (array_key_exists('then', $schema)) {
               /** @var array<string,mixed>|bool $thenSchema */
               $thenSchema = $schema['then'];
               $thenPointer = $trackPointer ? Pointer::append($schemaPointer, 'then') : '';
               self::collect($root, $thenSchema, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $thenPointer, $emptyKind, $Objects);
            }
         }
         else if (array_key_exists('else', $schema)) {
            /** @var array<string,mixed>|bool $elseSchema */
            $elseSchema = $schema['else'];
            $elsePointer = $trackPointer ? Pointer::append($schemaPointer, 'else') : '';
            self::collect($root, $elseSchema, $value, $annotation, $path, $instancePointer, $depth, $level, $frames + 1, $limit, $visits, $refs, $found, $dedup, $compiled, $elsePointer, $emptyKind, $Objects);
         }
      }
   }

   /**
    * Structurally reconcile an array-mode `$actual` value containing nested
    * empty PHP arrays (`[]`) against a `const`/`enum` `$expected` value,
    * honoring the same empty-container tolerance as root evaluation while
    * preserving strict `stdClass` separation once `$actual` steps into an
    * explicit `stdClass`.
    *
    * @param array<int,true> $visitingActual
    * @param array<int,true> $visitingExpected
    *
    * @throws OverflowException On `$depth`, `$limit`, or circular `stdClass` overflow.
    */
   private static function reconcile (
      mixed $actual,
      mixed $expected,
      int $depth,
      int $level,
      int &$visits,
      int $limit,
      bool $strict,
      array &$visitingActual = [],
      array &$visitingExpected = []
   ): bool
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

      // ?: Ambiguous empty PHP array in array mode matches both `[]` and `{}`
      if ($strict === false && $actual === []) {
         if ($expected === []) {
            return true;
         }

         return is_object($expected)
            && $expected::class === stdClass::class
            && get_object_vars($expected) === [];
      }

      $actualIsObject = is_object($actual) && $actual::class === stdClass::class;
      $expectedIsObject = is_object($expected) && $expected::class === stdClass::class;
      $actualIsAssoc = is_array($actual) && $actual !== [] && array_is_list($actual) === false;
      $expectedIsAssoc = is_array($expected) && $expected !== [] && array_is_list($expected) === false;

      // # Object maps (`stdClass` or non-empty associative array)
      if (($actualIsObject || $actualIsAssoc) && ($expectedIsObject || $expectedIsAssoc)) {
         $idActual = null;
         if ($actualIsObject) {
            /** @var stdClass $actual */
            $idActual = spl_object_id($actual);
            if (isset($visitingActual[$idActual])) {
               throw new OverflowException('circular reference detected');
            }
            $visitingActual[$idActual] = true;
         }

         $idExpected = null;
         try {
            if ($expectedIsObject) {
               /** @var stdClass $expected */
               $idExpected = spl_object_id($expected);
               if (isset($visitingExpected[$idExpected])) {
                  throw new OverflowException('circular reference detected');
               }
               $visitingExpected[$idExpected] = true;
            }

            /** @var array<int|string,mixed> $varsActual */
            $varsActual = $actualIsObject ? get_object_vars($actual) : $actual;
            /** @var array<int|string,mixed> $varsExpected */
            $varsExpected = $expectedIsObject ? get_object_vars($expected) : $expected;

            if (count($varsActual) !== count($varsExpected)) {
               return false;
            }

            $childStrict = $strict || $actualIsObject;
            foreach ($varsActual as $key => $item) {
               if (array_key_exists($key, $varsExpected) === false) {
                  return false;
               }
               if (self::reconcile($item, $varsExpected[$key], $depth, $level + 1, $visits, $limit, $childStrict, $visitingActual, $visitingExpected) === false) {
                  return false;
               }
            }

            return true;
         }
         finally {
            if ($idActual !== null) {
               unset($visitingActual[$idActual]);
            }
            if ($idExpected !== null) {
               unset($visitingExpected[$idExpected]);
            }
         }
      }

      // # Lists (including strict-mode `[] === []`)
      if (is_array($actual) && is_array($expected) && array_is_list($actual) && array_is_list($expected)) {
         if (count($actual) !== count($expected)) {
            return false;
         }

         foreach ($actual as $index => $item) {
            if (self::reconcile($item, $expected[$index], $depth, $level + 1, $visits, $limit, $strict, $visitingActual, $visitingExpected) === false) {
               return false;
            }
         }

         return true;
      }

      // # JSON numbers (`1 === 1.0`, `-0.0 === 0`, exact 64-bit integer promotion)
      if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
         if (is_float($actual) && is_finite($actual) && floor($actual) === $actual && $actual >= -self::TWO_POW_63 && $actual < self::TWO_POW_63) {
            $actual = (int) $actual;
         }
         if (is_float($expected) && is_finite($expected) && floor($expected) === $expected && $expected >= -self::TWO_POW_63 && $expected < self::TWO_POW_63) {
            $expected = (int) $expected;
         }
         if (is_float($actual) && $actual === 0.0) {
            $actual = 0;
         }
         if (is_float($expected) && $expected === 0.0) {
            $expected = 0;
         }

         return $actual === $expected;
      }

      // : Exact scalar match
      return $actual === $expected;
   }

   /**
    * Match a single JSON Schema primitive `type` (Draft 2020-12 §4.2.1).
    */
   private static function match (string $type, mixed $value, null|string $emptyKind = null): bool
   {
      // :
      return match ($type) {
         'object' => ($value instanceof stdClass && $value::class === stdClass::class)
            || (is_array($value) && ($value === [] ? $emptyKind !== 'array' : array_is_list($value) === false)),
         'array' => is_array($value) && ($value === [] ? $emptyKind !== 'object' : array_is_list($value)),
         'string' => is_string($value),
         'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
         'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
         'boolean' => is_bool($value),
         'null' => $value === null,
         default => false,
      };
   }

   /**
    * Whether `$list` contains `$needle` strictly.
    *
    * @param list<string> $list
    */
   private static function contain (array $list, string $needle): bool
   {
      foreach ($list as $item) {
         if ($item === $needle) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Whether any issue in `$issues` is a root `type` mismatch at `$path`.
    *
    * @param list<string> $issues
    */
   private static function detect (array $issues, string $path): bool
   {
      $prefix = "{$path}: expected ";
      foreach ($issues as $issue) {
         if (str_starts_with($issue, $prefix)) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Read object entries from an exact `stdClass` (cached once per call in `$Objects`)
    * or zero-copy associative/empty PHP array, aborting fail-closed on leading-NUL
    * `stdClass` keys so they never invert inside `not`/`if`/`anyOf`/`oneOf`/`contains`.
    *
    * @param list<string> $issues
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    *
    * @return null|array<int|string,mixed>
    */
   private static function read (mixed $value, string $path, bool &$aborted, array &$issues, WeakMap $Objects): null|array
   {
      if ($value instanceof stdClass && $value::class === stdClass::class) {
         if (isset($Objects[$value])) {
            return $Objects[$value];
         }

         $raw = get_object_vars($value);
         foreach ($raw as $key => $_) {
            if (is_string($key) && $key !== '' && $key[0] === "\0") {
               $aborted = true;
               $issues[] = "{$path}: invalid property name";

               return null;
            }
         }

         $Objects[$value] = $raw;

         return $raw;
      }

      if (is_array($value) && ($value === [] || array_is_list($value) === false)) {
         return $value;
      }

      // :
      return null;
   }

   /**
    * Read object entries during `extract()`, throwing on leading-NUL `stdClass` keys.
    *
    * @param WeakMap<stdClass,array<int|string,mixed>> $Objects
    *
    * @return null|array<int|string,mixed>
    */
   private static function unpack (mixed $value, string $path, WeakMap $Objects): null|array
   {
      if ($value instanceof stdClass && $value::class === stdClass::class) {
         if (isset($Objects[$value])) {
            return $Objects[$value];
         }

         $raw = get_object_vars($value);
         foreach ($raw as $key => $_) {
            if (is_string($key) && $key !== '' && $key[0] === "\0") {
               throw new InvalidArgumentException("Invalid stdClass property name starting with NUL byte at {$path}.");
            }
         }

         $Objects[$value] = $raw;

         return $raw;
      }

      if (is_array($value) && ($value === [] || array_is_list($value) === false)) {
         return $value;
      }

      // :
      return null;
   }

   /**
    * Exact mathematical ordering for finite `int|float` operands without
    * PHP's 53-bit `int → float` precision loss above `2^53`.
    */
   private static function compare (int|float $a, int|float $b): int
   {
      // ?: Same native type — exact
      if (is_int($a) === is_int($b)) {
         return $a <=> $b;
      }

      if (is_float($a)) {
         return -self::compare($b, $a);
      }

      // ! `$a` is `int`, `$b` is finite `float`
      if ($b >= self::TWO_POW_63) {
         return -1;
      }
      if ($b < -self::TWO_POW_63) {
         return 1;
      }

      $floor = floor($b);
      $cmp = $a <=> (int) $floor;
      if ($cmp !== 0) {
         return $cmp;
      }

      // : `$a === (int) floor($b)` — any positive fractional part makes `$a < $b`
      return $b > $floor ? -1 : 0;
   }

   /**
    * Exact pure-PHP divisibility check for JSON Schema `multipleOf`.
    *
    * 1. Unified exact power-of-2 divisor fast path (`compute()`) for BOTH `int`
    *    and `float` divisors at any exponent (`2^-1074 .. 2^1023`).
    * 2. Lossless integral-float promotion in `[-2^63, 2^63)` (+ `+2^63` → `PHP_INT_MIN`)
    *    with exact 64-bit integer modulo.
    * 3. Exact binary odd-mantissa/exponent decomposition (`factor()`) for ALL
    *    integral floats `|value| > 2^63` against integer, integral-float `>= 2^63`,
    *    and fractional decimal divisors (zero shortest-decimal drift).
    * 4. Exact decimal significand/exponent decomposition (`split()`) with
    *    prime-factor cancellation of `2` and `5` for fractional decimal cases
    *    (`0.3 / 0.1`, `1.15 / 0.05`).
    */
   private static function divide (int|float $value, int|float $multiple): bool
   {
      // ?: Zero is a multiple of every positive number
      if ($value == 0) {
         return true;
      }

      // ?: Unified exact power-of-2 divisor check (int or float, any exponent)
      $exp = self::compute($multiple);
      if ($exp !== null) {
         if (is_int($value)) {
            if ($exp <= 0) {
               return true;
            }
            if ($exp <= 62) {
               return ($value & ((1 << $exp) - 1)) === 0;
            }

            return $exp === 63 && $value === PHP_INT_MIN;
         }

         $unpacked = unpack('P', pack('e', $value < 0.0 ? -$value : $value));
         if ($unpacked === false || is_int($unpacked[1] ?? null) === false) {
            return false;
         }
         $bits = $unpacked[1];
         $biased = ($bits >> 52) & 0x7FF;
         $frac = $bits & 0x000FFFFFFFFFFFFF;
         if ($biased > 0) {
            $m = (1 << 52) | $frac;
            $e = $biased - 1075;
         }
         else {
            $m = $frac;
            $e = -1074;
         }
         $tz = 0;
         while (($m & 1) === 0) {
            $m >>= 1;
            $tz++;
         }

         return ($e + $tz) >= $exp;
      }

      // ! Preserve sign symmetry at `+2^63` (`|+2^63| === |PHP_INT_MIN|`)
      if (is_float($value) && $value === self::TWO_POW_63) {
         $value = PHP_INT_MIN;
      }

      // ! Lossless promotion of integral floats in `[-2^63, 2^63)` to exact 64-bit `int`
      if (is_float($multiple) && floor($multiple) === $multiple && $multiple < self::TWO_POW_63) {
         $multiple = (int) $multiple;
      }
      if (is_float($value) && floor($value) === $value && $value >= -self::TWO_POW_63 && $value < self::TWO_POW_63) {
         $value = (int) $value;
      }

      // ?: No non-zero 64-bit signed `int` can be a multiple of a divisor `> 2^63`
      if (is_int($value) && $multiple > self::TWO_POW_63) {
         return false;
      }

      // ?: Exact 64-bit integer path (`multiple > 0` prevents `PHP_INT_MIN % -1`)
      if (is_int($value) && is_int($multiple)) {
         return ($value % $multiple) === 0;
      }

      // ?: Exact binary divisibility for ALL integral floats `|value| > 2^63` (`|$value| = mv * 2^ev`, `mv` odd)
      if (is_float($value) && floor($value) === $value) {
         $factored = self::factor($value);
         if ($factored === null) {
            return false;
         }
         [$mv, $ev] = $factored;

         // # Case 1: positive `int` divisor (`md * 2^d2`, `md` odd)
         if (is_int($multiple)) {
            $md = $multiple;
            $d2 = 0;
            while (($md & 1) === 0) {
               $md >>= 1;
               $d2++;
            }

            return $ev >= $d2 && ($mv % $md) === 0;
         }

         // # Case 2: integral `float` divisor `> 2^63` (`md * 2^ed`, `md` odd)
         if (floor($multiple) === $multiple) {
            $divisorFactored = self::factor($multiple);
            if ($divisorFactored === null) {
               return false;
            }
            [$md, $ed] = $divisorFactored;

            return $ev >= $ed && ($mv % $md) === 0;
         }

         // # Case 3: fractional decimal `float` divisor (`md * 10^(-k)`, `k = -ed > 0`)
         [$md, $ed] = self::split($multiple);
         $k = -$ed;
         if ($k <= 0) {
            return false;
         }

         // @ Cancel up to `ev + k` factors of 2 and up to `k` factors of 5 from `md`
         $maxTwos = $ev + $k;
         for ($twos = 0; $twos < $maxTwos && ($md & 1) === 0; $twos++) {
            $md >>= 1;
         }
         for ($fives = 0; $fives < $k && ($md % 5) === 0; $fives++) {
            $md = intdiv($md, 5);
         }

         return ($md & 1) !== 0 && ($mv % $md) === 0;
      }

      [$md, $ed] = self::split($multiple);

      // ?: Special case `PHP_INT_MIN` = -2^63 (magnitude overflows signed 64-bit int)
      if ($value === PHP_INT_MIN) {
         if ($ed > 0) {
            return false;
         }

         $twos = -$ed;
         while ($twos > 0 && ($md & 1) === 0) {
            $md >>= 1;
            $twos--;
         }
         $fives = -$ed;
         while ($fives > 0 && ($md % 5) === 0) {
            $md = intdiv($md, 5);
            $fives--;
         }

         // : Remaining divisor must divide 2^63 (any positive power of 2 in signed 64-bit int)
         return ($md & ($md - 1)) === 0;
      }

      [$mv, $ev] = self::split($value < 0 ? -$value : $value);

      // ? `mv` has no trailing zeros, so `mv / (md * 10^k)` with `k >= 1` is never an integer
      $diff = $ev - $ed;
      if ($diff < 0) {
         return false;
      }

      // @ Cancel factors of 2 and 5 from `md` against `10^diff = 2^diff * 5^diff`
      $twos = $diff;
      while ($twos > 0 && ($md & 1) === 0) {
         $md >>= 1;
         $twos--;
      }
      $fives = $diff;
      while ($fives > 0 && ($md % 5) === 0) {
         $md = intdiv($md, 5);
         $fives--;
      }

      // : By Euclid's lemma, `md` is now coprime to remaining `2^twos * 5^fives`
      return ($mv % $md) === 0;
   }

   /**
    * Return the integer exponent `$k` when positive `$number === 2^$k`
    * (for both `int` and normal/subnormal IEEE-754 `float`), or `null`.
    */
   private static function compute (int|float $number): null|int
   {
      if (is_int($number)) {
         if ($number <= 0 || ($number & ($number - 1)) !== 0) {
            return null;
         }
         $exponent = 0;
         while (($number & 1) === 0) {
            $number >>= 1;
            $exponent++;
         }

         return $exponent;
      }

      if ($number <= 0.0) {
         return null;
      }

      $unpacked = unpack('P', pack('e', $number));
      if ($unpacked === false || is_int($unpacked[1] ?? null) === false) {
         return null;
      }
      $bits = $unpacked[1];
      $biased = ($bits >> 52) & 0x7FF;
      $mantissa = $bits & 0x000FFFFFFFFFFFFF;

      if ($biased > 0 && $biased < 0x7FF && $mantissa === 0) {
         return $biased - 1023;
      }
      if ($biased === 0 && $mantissa > 0 && ($mantissa & ($mantissa - 1)) === 0) {
         $tz = 0;
         while (($mantissa & 1) === 0) {
            $mantissa >>= 1;
            $tz++;
         }

         return -1074 + $tz;
      }

      // :
      return null;
   }

   /**
    * Decompose a finite normal IEEE-754 double `|$value| > 2^63` into
    * `[oddMantissa, binaryExponent]` where `|$value| = oddMantissa * 2^binaryExponent`.
    *
    * @return null|array{0:int,1:int}
    */
   private static function factor (float $value): null|array
   {
      $unpacked = unpack('P', pack('e', $value < 0.0 ? -$value : $value));
      if ($unpacked === false || is_int($unpacked[1] ?? null) === false) {
         return null;
      }
      $bits = $unpacked[1];
      $biased = ($bits >> 52) & 0x7FF;
      $mantissa = (1 << 52) | ($bits & 0x000FFFFFFFFFFFFF);
      $exponent = $biased - 1075;

      while (($mantissa & 1) === 0) {
         $mantissa >>= 1;
         $exponent++;
      }

      // :
      return [$mantissa, $exponent];
   }

   /**
    * Decompose a strictly positive finite number into `[mantissa, exponent]`
    * with trailing decimal zeros stripped (`number = mantissa * 10^exponent`).
    *
    * @return array{0:int,1:int}
    */
   private static function split (int|float $number): array
   {
      if (is_int($number)) {
         $exponent = 0;
         while ($number % 10 === 0) {
            $number = intdiv($number, 10);
            $exponent++;
         }

         return [$number, $exponent];
      }

      // ! Shortest round-trip decimal representation via RFC 8785 Canonical
      $raw = Specification::encode($number, 1);

      $ePosition = stripos($raw, 'e');
      if ($ePosition !== false) {
         $mantissa = substr($raw, 0, $ePosition);
         $exponent = (int) substr($raw, $ePosition + 1);
      }
      else {
         $mantissa = $raw;
         $exponent = 0;
      }

      $dotPosition = strpos($mantissa, '.');
      if ($dotPosition !== false) {
         $fractionLength = strlen($mantissa) - $dotPosition - 1;
         $before = substr($mantissa, 0, $dotPosition);
         $after = substr($mantissa, $dotPosition + 1);
         $digits = "{$before}{$after}";
         $exponent -= $fractionLength;
      }
      else {
         $digits = $mantissa;
      }

      $digits = ltrim($digits, '0');
      $trimmed = rtrim($digits, '0');
      $exponent += strlen($digits) - strlen($trimmed);

      // : IEEE-754 shortest decimal mantissa has at most 17 digits (< PHP_INT_MAX)
      return [(int) $trimmed, $exponent];
   }
}
