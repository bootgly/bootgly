<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\JSON;


use function array_is_list;
use function array_key_exists;
use function count;
use function get_object_vars;
use function is_array;
use function is_object;
use function is_string;
use function spl_object_id;
use stdClass;
use ValueError;


/**
 * JSON Merge Patch (RFC 7396) apply and minimal diff.
 *
 * Works natively on both PHP representations of decoded JSON:
 *
 * - **`stdClass` mode** (`json_decode($json)`): exact `stdClass` instances are
 *   JSON objects (preserving empty `{}` unambiguously) and PHP `[]` is an empty
 *   JSON array. Property names starting with `\0` are refused on `stdClass`
 *   (matching PHP's `json_decode(..., false)` `JSON_ERROR_INVALID_PROPERTY_NAME`).
 *   `apply()` copies every modified object path without mutating `$target` or
 *   `$patch` in-place; untouched `$target` `stdClass` subtrees and replacement
 *   list elements are structurally shared with the inputs (untouched `$target`
 *   subtrees are not deeply re-validated — callers needing full-document
 *   validation can encode via `Canonical::encode()`).
 * - **Array mode** (`json_decode($json, true)`): non-list associative arrays
 *   and empty `[]` count as JSON objects (PHP arrays cannot distinguish `{}`
 *   from `[]`); non-empty lists replace whole, and leading-`\0` keys remain
 *   valid in pure array mode.
 *
 * Per RFC 7396, a `null` object member in a patch always means "delete key", so
 * merge patches cannot represent setting an object member to an explicit `null`.
 */
final class Merge
{
   /**
    * Apply an RFC 7396 JSON Merge Patch to a target value.
    *
    * A non-object patch replaces `$target` whole. An object patch merges
    * recursively into `$target` (replacing a non-object `$target` with an empty
    * object matching `$patch`'s shape — `stdClass` or `[]`); `null` members
    * remove keys and lists replace whole.
    *
    * Modified object paths are allocated fresh so caller `$target` and `$patch`
    * `stdClass` objects are never mutated in-place; untouched `$target`
    * `stdClass` subtrees and replacement list elements are structurally shared.
    * Depth, cycle and leading-NUL guards apply to traversed object paths and
    * replacement `$patch` values (untouched `$target` subtrees are not deeply
    * re-validated).
    *
    * @param mixed $target Target JSON value.
    * @param mixed $patch RFC 7396 merge patch value.
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    *
    * @return mixed Merged result value.
    *
    * @throws ValueError On `$depth < 1`, exceeded depth, circular `stdClass`
    *                    references or leading-NUL property names on `stdClass`
    *                    in traversed paths or replacement `$patch` values.
    */
   public static function apply (mixed $target, mixed $patch, int $depth = 512): mixed
   {
      // ?
      if ($depth < 1) {
         throw new ValueError("JSON merge depth must be at least 1, got {$depth}.");
      }

      // ! Activate strict `stdClass` mode whenever either input is a `stdClass`
      $strict = (is_object($target) === true && $target::class === stdClass::class)
         || (is_object($patch) === true && $patch::class === stdClass::class);

      /** @var array<int,true> $visitingTarget */
      $visitingTarget = [];
      /** @var array<int,true> $visitingPatch */
      $visitingPatch = [];

      // :
      return self::merge($target, $patch, $depth, 0, $strict, $visitingTarget, $visitingPatch);
   }

   /**
    * Compute a minimal RFC 7396 JSON Merge Patch turning `$target` into `$result`.
    *
    * When either `$target` or `$result` is not a JSON object, validates `$result`
    * against `$depth` and cycle bounds and returns it whole. Otherwise emits
    * `null` for removed keys, recurses on shared object members (omitting
    * unchanged subtrees, even across reordered keys or distinct `stdClass`
    * instances), and emits added or changed members (comparing lists
    * structurally and emitting changed lists whole).
    *
    * Note (RFC 7396 limitation): a merge patch cannot distinguish setting a key
    * to `null` from deleting it. When `$result` keeps an existing `null` member
    * unchanged it is omitted (preserving it under `apply()`); when `$result`
    * introduces or changes a member to `null`, `diff()` emits `null`, which
    * `apply()` interprets as deletion per RFC 7396.
    *
    * @param mixed $target Original JSON value.
    * @param mixed $result Desired JSON value.
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    *
    * @return mixed Minimal RFC 7396 merge patch (`stdClass` or `array` matching
    *               `$result`'s shape when both inputs are objects; in array mode,
    *               a non-empty map patch whose changed/removed keys form a
    *               sequential `0..n-1` list is wrapped as `stdClass` so
    *               `apply()` and `json_encode()` keep object semantics).
    *
    * @throws ValueError On `$depth < 1`, exceeded depth, circular `stdClass`
    *                    references or leading-NUL property names on `stdClass`.
    */
   public static function diff (mixed $target, mixed $result, int $depth = 512): mixed
   {
      // ?
      if ($depth < 1) {
         throw new ValueError("JSON merge depth must be at least 1, got {$depth}.");
      }

      // ! Activate strict `stdClass` mode whenever either input is a `stdClass`
      $strict = (is_object($target) === true && $target::class === stdClass::class)
         || (is_object($result) === true && $result::class === stdClass::class);

      /** @var array<int,true> $visitingTarget */
      $visitingTarget = [];
      /** @var array<int,true> $visitingResult */
      $visitingResult = [];

      // :
      return self::compute($target, $result, $depth, 0, $strict, $visitingTarget, $visitingResult);
   }

   /**
    * Recursive RFC 7396 merge implementation.
    *
    * @param array<int,true> $visitingTarget
    * @param array<int,true> $visitingPatch
    */
   private static function merge (
      mixed $target,
      mixed $patch,
      int $depth,
      int $level,
      bool $strict,
      array &$visitingTarget,
      array &$visitingPatch
   ): mixed
   {
      $targetIsObject = is_object($target) === true && $target::class === stdClass::class;
      $patchIsObject = is_object($patch) === true && $patch::class === stdClass::class;
      $strict = $strict || $targetIsObject || $patchIsObject;

      // ?: Non-object patch replaces target whole (RFC 7396 §2)
      if ($patchIsObject === false && self::check($patch, $strict) === false) {
         self::inspect($patch, $depth, $level, $visitingPatch);

         return $patch;
      }

      // ? Container nesting bound
      if ($level >= $depth) {
         throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
      }

      // ? Cycle guard on patch `stdClass`
      $patchId = null;
      if ($patchIsObject === true) {
         /** @var stdClass $patch */
         $patchId = spl_object_id($patch);
         if (isset($visitingPatch[$patchId]) === true) {
            throw new ValueError('Circular reference detected in JSON merge patch.');
         }
         $visitingPatch[$patchId] = true;
      }

      // ! Target shape: keep object target's shape; otherwise start empty in patch's shape
      $targetId = null;
      $asObject = $targetIsObject;

      try {
         if ($targetIsObject === true) {
            /** @var stdClass $target */
            $targetId = spl_object_id($target);
            if (isset($visitingTarget[$targetId]) === true) {
               throw new ValueError('Circular reference detected in JSON merge target.');
            }
            $visitingTarget[$targetId] = true;
            $base = self::extract($target);
         }
         else if (self::check($target, $strict) === true) {
            /** @var array<int|string,mixed> $base */
            $base = $target;
         }
         else {
            $base = [];
            $asObject = $patchIsObject;
         }

         /** @var array<int|string,mixed> $entries */
         $entries = $patchIsObject === true ? self::extract($patch) : $patch;

         // @@ Apply every patch member
         foreach ($entries as $key => $value) {
            if ($value === null) {
               unset($base[$key]);
            }
            else {
               $existing = array_key_exists($key, $base) === true ? $base[$key] : null;
               $base[$key] = self::merge(
                  $existing,
                  $value,
                  $depth,
                  $level + 1,
                  $strict,
                  $visitingTarget,
                  $visitingPatch
               );
            }
         }
      }
      finally {
         if ($targetId !== null) {
            unset($visitingTarget[$targetId]);
         }
         if ($patchId !== null) {
            unset($visitingPatch[$patchId]);
         }
      }

      // : Never mutate caller's `stdClass` in-place; refuse leading-NUL `stdClass` keys
      return $asObject === true ? self::wrap($base) : $base;
   }

   /**
    * Recursive minimal RFC 7396 diff implementation.
    *
    * @param array<int,true> $visitingTarget
    * @param array<int,true> $visitingResult
    */
   private static function compute (
      mixed $target,
      mixed $result,
      int $depth,
      int $level,
      bool $strict,
      array &$visitingTarget,
      array &$visitingResult
   ): mixed
   {
      $targetIsObject = is_object($target) === true && $target::class === stdClass::class;
      $resultIsObject = is_object($result) === true && $result::class === stdClass::class;
      $strict = $strict || $targetIsObject || $resultIsObject;

      $targetIsMap = $targetIsObject === true || self::check($target, $strict) === true;
      $resultIsMap = $resultIsObject === true || self::check($result, $strict) === true;

      // ?: Not two JSON objects — validate and return result whole
      if ($targetIsMap === false || $resultIsMap === false) {
         self::inspect($result, $depth, $level, $visitingResult);

         return $result;
      }

      // ? Container nesting bound
      if ($level >= $depth) {
         throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
      }

      // ? Cycle guards on `stdClass` inputs
      $targetId = null;
      if ($targetIsObject === true) {
         /** @var stdClass $target */
         $targetId = spl_object_id($target);
         if (isset($visitingTarget[$targetId]) === true) {
            throw new ValueError('Circular reference detected in JSON diff target.');
         }
         $visitingTarget[$targetId] = true;
      }

      $resultId = null;
      $patch = [];
      try {
         if ($resultIsObject === true) {
            /** @var stdClass $result */
            $resultId = spl_object_id($result);
            if (isset($visitingResult[$resultId]) === true) {
               throw new ValueError('Circular reference detected in JSON diff result.');
            }
            $visitingResult[$resultId] = true;
         }

         /** @var array<int|string,mixed> $targetEntries */
         $targetEntries = $targetIsObject === true ? self::extract($target) : $target;
         /** @var array<int|string,mixed> $resultEntries */
         $resultEntries = $resultIsObject === true ? self::extract($result) : $result;

         // @@ Removed members become `null`
         foreach ($targetEntries as $key => $value) {
            if (array_key_exists($key, $resultEntries) === false) {
               $patch[$key] = null;
            }
         }

         // @@ Added and changed members
         foreach ($resultEntries as $key => $value) {
            if (array_key_exists($key, $targetEntries) === false) {
               self::inspect($value, $depth, $level + 1, $visitingResult);
               $patch[$key] = $value;

               continue;
            }

            $existing = $targetEntries[$key];
            $existingIsObject = is_object($existing) === true && $existing::class === stdClass::class;
            $valueIsObject = is_object($value) === true && $value::class === stdClass::class;
            $childStrict = $strict || $existingIsObject || $valueIsObject;

            $existingIsMap = $existingIsObject === true || self::check($existing, $childStrict) === true;
            $valueIsMap = $valueIsObject === true || self::check($value, $childStrict) === true;

            if ($existingIsMap === true && $valueIsMap === true) {
               $nested = self::compute(
                  $existing,
                  $value,
                  $depth,
                  $level + 1,
                  $childStrict,
                  $visitingTarget,
                  $visitingResult
               );
               $empty = $nested instanceof stdClass
                  ? get_object_vars($nested) === []
                  : $nested === [];

               if ($empty === false) {
                  $patch[$key] = $nested;
               }
            }
            else if (self::differ($existing, $value, $depth, $level + 1, $visitingTarget, $visitingResult) === true) {
               self::inspect($value, $depth, $level + 1, $visitingResult);
               $patch[$key] = $value;
            }
         }
      }
      finally {
         if ($targetId !== null) {
            unset($visitingTarget[$targetId]);
         }
         if ($resultId !== null) {
            unset($visitingResult[$resultId]);
         }
      }

      // : Preserve result's object shape (`stdClass` vs array), wrapping
      //   sequential integer-keyed map patches (`0..n-1`) as `stdClass` so
      //   `apply()` and `json_encode()` never misread them as JSON arrays.
      return ($resultIsObject === true || ($patch !== [] && array_is_list($patch) === true))
         ? self::wrap($patch)
         : $patch;
   }

   /**
    * Structural inequality check for lists, scalars and nested object maps.
    *
    * Compares exact `stdClass` and non-empty associative arrays order-independently
    * (including across mixed `stdClass`/associative pairs), while keeping empty `[]`
    * unequal to empty `new stdClass()` so `stdClass` mode's `[]` vs `{}` stays intact.
    *
    * @param array<int,true> $visitingA
    * @param array<int,true> $visitingB
    */
   private static function differ (
      mixed $a,
      mixed $b,
      int $depth,
      int $level,
      array &$visitingA,
      array &$visitingB
   ): bool
   {
      $aIsObject = is_object($a) === true && $a::class === stdClass::class;
      $bIsObject = is_object($b) === true && $b::class === stdClass::class;
      $aIsAssoc = is_array($a) === true && $a !== [] && array_is_list($a) === false;
      $bIsAssoc = is_array($b) === true && $b !== [] && array_is_list($b) === false;

      // # Object maps (`stdClass` / non-empty associative arrays, order-independent)
      if (($aIsObject === true || $aIsAssoc === true) && ($bIsObject === true || $bIsAssoc === true)) {
         if ($level >= $depth) {
            throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
         }

         $idA = null;
         if ($aIsObject === true) {
            /** @var stdClass $a */
            $idA = spl_object_id($a);
            if (isset($visitingA[$idA]) === true) {
               throw new ValueError('Circular reference detected while comparing JSON values.');
            }
            $visitingA[$idA] = true;
         }

         $idB = null;
         try {
            if ($bIsObject === true) {
               /** @var stdClass $b */
               $idB = spl_object_id($b);
               if (isset($visitingB[$idB]) === true) {
                  throw new ValueError('Circular reference detected while comparing JSON values.');
               }
               $visitingB[$idB] = true;
            }

            /** @var array<int|string,mixed> $varsA */
            $varsA = $aIsObject === true ? self::extract($a) : $a;
            /** @var array<int|string,mixed> $varsB */
            $varsB = $bIsObject === true ? self::extract($b) : $b;
            if (count($varsA) !== count($varsB)) {
               return true;
            }

            foreach ($varsA as $key => $item) {
               if (array_key_exists($key, $varsB) === false) {
                  return true;
               }
               if (self::differ($item, $varsB[$key], $depth, $level + 1, $visitingA, $visitingB) === true) {
                  return true;
               }
            }

            return false;
         }
         finally {
            if ($idA !== null) {
               unset($visitingA[$idA]);
            }
            if ($idB !== null) {
               unset($visitingB[$idB]);
            }
         }
      }

      // # Arrays (lists, empty `[]`, or list vs associative mismatch)
      if (is_array($a) === true && is_array($b) === true) {
         if ($level >= $depth) {
            throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
         }
         if (count($a) !== count($b)) {
            return true;
         }
         if ($a === []) {
            return false;
         }
         if (array_is_list($a) !== array_is_list($b)) {
            return true;
         }

         // @@ Lists are order-sensitive
         foreach ($a as $index => $item) {
            if (self::differ($item, $b[$index], $depth, $level + 1, $visitingA, $visitingB) === true) {
               return true;
            }
         }

         return false;
      }

      // : Scalars, mismatched types (`[]` vs `stdClass`, etc.) and non-`stdClass` objects
      return $a !== $b;
   }

   /**
    * Validate that an emitted diff subtree respects `$depth`, has no circular
    * `stdClass` references and carries no leading-NUL `stdClass` property names.
    *
    * @param array<int,true> $visiting
    */
   private static function inspect (mixed $value, int $depth, int $level, array &$visiting): void
   {
      if (is_array($value) === true) {
         if ($level >= $depth) {
            throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
         }
         foreach ($value as $item) {
            self::inspect($item, $depth, $level + 1, $visiting);
         }

         return;
      }

      if (is_object($value) === true && $value::class === stdClass::class) {
         if ($level >= $depth) {
            throw new ValueError("JSON merge maximum nesting depth of {$depth} exceeded.");
         }

         $id = spl_object_id($value);
         if (isset($visiting[$id]) === true) {
            throw new ValueError('Circular reference detected in JSON merge value.');
         }

         $visiting[$id] = true;
         try {
            foreach (self::extract($value) as $item) {
               self::inspect($item, $depth, $level + 1, $visiting);
            }
         }
         finally {
            unset($visiting[$id]);
         }
      }
   }

   /**
    * Extract properties from an exact `stdClass`, refusing leading-NUL keys.
    *
    * @return array<int|string,mixed>
    */
   private static function extract (stdClass $Object): array
   {
      $entries = get_object_vars($Object);
      foreach ($entries as $key => $_) {
         if (is_string($key) === true && $key !== '' && $key[0] === "\0") {
            throw new ValueError('JSON object property name cannot start with a NUL byte on stdClass.');
         }
      }

      // :
      return $entries;
   }

   /**
    * Convert an entry map to `stdClass`, refusing leading-NUL property names
    * (matching PHP's `json_decode(..., false)` `JSON_ERROR_INVALID_PROPERTY_NAME`).
    *
    * @param array<int|string,mixed> $entries
    */
   private static function wrap (array $entries): stdClass
   {
      foreach ($entries as $key => $_) {
         if (is_string($key) === true && $key !== '' && $key[0] === "\0") {
            throw new ValueError('JSON object property name cannot start with a NUL byte on stdClass.');
         }
      }

      // :
      return (object) $entries;
   }

   /**
    * Check whether a PHP value is an associative JSON-object array.
    *
    * In array mode (`$strict === false`), empty `[]` counts as `{}`.
    * In `stdClass` mode (`$strict === true`), empty `[]` is an empty JSON list.
    *
    * @phpstan-assert-if-true array<int|string,mixed> $value
    */
   private static function check (mixed $value, bool $strict): bool
   {
      // ?:
      if (is_array($value) === false) {
         return false;
      }
      if ($value === []) {
         return $strict === false;
      }

      // :
      return array_is_list($value) === false;
   }
}
