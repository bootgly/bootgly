<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data;


use RuntimeException;
use ValueError;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ABI\Data\JSON\Merge;


/**
 * JSON utilities: RFC 8785 (JCS) canonical encoding and RFC 7396 Merge Patch.
 *
 * Convenience facade delegating directly to `JSON\Canonical` and `JSON\Merge`.
 */
final class JSON
{
   /**
    * Encode a PHP value into RFC 8785 (JCS) canonical JSON.
    *
    * @param mixed $value JSON-compatible value.
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    *
    * @return string Canonical UTF-8 JSON bytes.
    *
    * @throws ValueError On invalid depth, exceeded depth, cycles, `NAN`/`INF`,
    *                    invalid UTF-8, leading-NUL `stdClass` property names or
    *                    unsupported types.
    * @throws RuntimeException When encoding a finite non-zero `float` while
    *                          `serialize_precision` is locked to a value other
    *                          than `-1`.
    */
   public static function encode (mixed $value, int $depth = 512): string
   {
      // :
      return Canonical::encode($value, $depth);
   }

   /**
    * Apply an RFC 7396 JSON Merge Patch to a target value.
    *
    * @param mixed $target Target JSON value.
    * @param mixed $patch RFC 7396 merge patch value.
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    *
    * @return mixed Merged result value.
    *
    * @throws ValueError On invalid depth, exceeded depth, circular references
    *                    or leading-NUL `stdClass` property names.
    */
   public static function apply (mixed $target, mixed $patch, int $depth = 512): mixed
   {
      // :
      return Merge::apply($target, $patch, $depth);
   }

   /**
    * Compute a minimal RFC 7396 JSON Merge Patch turning `$target` into `$result`.
    *
    * @param mixed $target Original JSON value.
    * @param mixed $result Desired JSON value.
    * @param int $depth Maximum container nesting depth (must be `>= 1`).
    *
    * @return mixed Minimal RFC 7396 merge patch.
    *
    * @throws ValueError On invalid depth, exceeded depth, circular references
    *                    or leading-NUL `stdClass` property names.
    */
   public static function diff (mixed $target, mixed $result, int $depth = 512): mixed
   {
      // :
      return Merge::diff($target, $result, $depth);
   }
}
