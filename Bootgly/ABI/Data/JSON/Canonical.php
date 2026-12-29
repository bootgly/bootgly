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


use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_LINE_TERMINATORS;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;
use function array_is_list;
use function get_debug_type;
use function get_object_vars;
use function implode;
use function ini_get;
use function ini_set;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_object;
use function is_string;
use function json_encode;
use function ltrim;
use function ord;
use function rtrim;
use function sort;
use function spl_object_id;
use function str_repeat;
use function strcspn;
use function stripos;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function usort;
use BackedEnum;
use JsonException;
use JsonSerializable;
use RuntimeException;
use stdClass;
use ValueError;


/**
 * JSON Canonicalization Scheme (JCS, RFC 8785) encoder.
 *
 * Produces a single, deterministic UTF-8 JSON byte sequence for any JSON value
 * — suitable for cryptographic signatures, content addressing, deduplication
 * hashes and cross-language verification without external extensions:
 *
 * - No insignificant whitespace; `/` and valid non-ASCII UTF-8 (including
 *   `U+2028` and `U+2029`) stay unescaped; control characters `U+0000`–`U+001F`
 *   use the RFC 8785 §3.2.2.2 short escapes (`\b`, `\t`, `\n`, `\f`, `\r`) or
 *   lowercase `\u00xx`; invalid UTF-8 and lone UTF-16 surrogates throw.
 * - Numbers follow RFC 8785 §3.2.2.3 (ECMAScript `Number::toString`): `int`
 *   encodes verbatim for 64-bit PHP fidelity (per RFC 8785 / I-JSON RFC 7493,
 *   integers outside `[-9007199254740991, 9007199254740991]` — `±(2^53 - 1)` —
 *   must be passed as strings for cross-language IEEE-754 JCS signatures);
 *   `float` uses shortest round-trip IEEE-754 decimal digits (`-0.0` → `0`,
 *   fixed decimal in `[1e-6, 1e21)`, scientific with lowercase `e` and explicit
 *   `+` outside); `NAN` and `INF` throw.
 * - Object keys are sorted by UTF-16 code unit order (RFC 8785 §3.2.3), so
 *   supplementary plane characters (`U+10000`–`U+10FFFF`) sort before high BMP
 *   code points (`U+E000`–`U+FFFF`).
 * - Arrays encode as `[...]` when lists (`[]` → `[]`) and as `{...}` when
 *   associative; exact `stdClass` always encodes as `{...}` (`(object) []` →
 *   `{}`) and rejects property names starting with `\0` (preventing PHP
 *   mangled-property differentials with `json_encode()`); `JsonSerializable`
 *   unwraps with cycle and root-to-leaf depth guards; `BackedEnum` encodes its
 *   scalar backing value; other objects and resources throw.
 */
final class Canonical
{
   /** `json_encode` flags matching RFC 8785 §3.2.2.2 string serialization verbatim. */
   private const int STRING_FLAGS =
      JSON_THROW_ON_ERROR
      | JSON_UNESCAPED_UNICODE
      | JSON_UNESCAPED_SLASHES
      | JSON_UNESCAPED_LINE_TERMINATORS;
   /** UTF-8 lead bytes (`U+E000`–`U+10FFFF`) where UTF-16 order can diverge from UTF-8 order. */
   private const string HIGH_UTF8_LEADS = "\xEE\xEF\xF0\xF1\xF2\xF3\xF4";


   /**
    * Encode a PHP value into its RFC 8785 canonical JSON representation.
    *
    * PHP `int` values encode verbatim for 64-bit fidelity; per RFC 8785 and
    * I-JSON (RFC 7493), callers targeting cross-language IEEE-754 JCS
    * verification must pass integers outside `[-9007199254740991,
    * 9007199254740991]` (`±(2^53 - 1)`) as strings.
    *
    * @param mixed $value JSON-compatible value (`null`, `bool`, `int`, `float`,
    *                     `string`, `array`, `stdClass`, `JsonSerializable`,
    *                     `BackedEnum`).
    * @param int $depth Maximum container nesting depth and root-to-leaf
    *                   `JsonSerializable` unwrap depth (must be `>= 1`).
    *
    * @return string Canonical UTF-8 JSON bytes.
    *
    * @throws ValueError On `$depth < 1`, exceeded depth, circular object
    *                    references, `NAN`/`INF`, invalid UTF-8, leading-NUL
    *                    `stdClass` property names or unsupported types.
    * @throws RuntimeException When encoding a finite non-zero `float` while
    *                          `serialize_precision` is locked to a value other
    *                          than `-1`.
    */
   public static function encode (mixed $value, int $depth = 512): string
   {
      // ?
      if ($depth < 1) {
         throw new ValueError("Canonical JSON depth must be at least 1, got {$depth}.");
      }

      // ! Shortest round-trip float formatting requires `serialize_precision = -1`;
      //   float-free payloads remain usable even if the INI setting is locked
      $precision = ini_get('serialize_precision');
      $changed = false;
      if ($precision !== '-1' && ini_set('serialize_precision', '-1') !== false) {
         $changed = true;
      }

      try {
         /** @var array<int,true> $visiting */
         $visiting = [];

         // :
         return self::serialize($value, $depth, 0, $visiting, 0);
      }
      finally {
         if ($precision !== false && ($changed === true || ini_get('serialize_precision') !== $precision)) {
            ini_set('serialize_precision', $precision);
         }
      }
   }

   /**
    * Serialize one value recursively with depth and cycle guards.
    *
    * `$unwraps` is threaded by value along each root-to-leaf path (never reset
    * at container boundaries) so total recursion depth stays strictly `O($depth)`
    * while arbitrarily many sibling `JsonSerializable` values still encode.
    *
    * @param array<int,true> $visiting Active ancestor object IDs.
    */
   private static function serialize (
      mixed $value,
      int $depth,
      int $level,
      array &$visiting,
      int $unwraps
   ): string
   {
      // ?: Null and booleans
      if ($value === null) {
         return 'null';
      }
      if (is_bool($value) === true) {
         return $value === true ? 'true' : 'false';
      }

      // ?: Numbers
      if (is_int($value) === true) {
         return (string) $value;
      }
      if (is_float($value) === true) {
         return self::format($value);
      }

      // ?: Strings
      if (is_string($value) === true) {
         return self::quote($value);
      }

      // ?: Arrays (lists vs associative objects)
      if (is_array($value) === true) {
         if ($level >= $depth) {
            throw new ValueError("Canonical JSON maximum nesting depth of {$depth} exceeded.");
         }

         if ($value === []) {
            return '[]';
         }

         if (array_is_list($value) === true) {
            $items = [];
            foreach ($value as $item) {
               $items[] = self::serialize($item, $depth, $level + 1, $visiting, $unwraps);
            }
            $joined = implode(',', $items);

            return "[{$joined}]";
         }

         return self::map($value, $depth, $level + 1, $visiting, $unwraps);
      }

      // ?: Objects (`JsonSerializable`, `BackedEnum`, exact `stdClass` only)
      if (is_object($value) === true) {
         $id = spl_object_id($value);
         if (isset($visiting[$id]) === true) {
            throw new ValueError('Circular reference detected while encoding canonical JSON.');
         }

         if ($value instanceof JsonSerializable) {
            if ($unwraps >= $depth) {
               throw new ValueError("Canonical JSON maximum nesting depth of {$depth} exceeded.");
            }

            $visiting[$id] = true;
            try {
               return self::serialize($value->jsonSerialize(), $depth, $level, $visiting, $unwraps + 1);
            }
            finally {
               unset($visiting[$id]);
            }
         }

         if ($value instanceof BackedEnum) {
            $backing = $value->value;

            return is_int($backing) === true ? (string) $backing : self::quote($backing);
         }

         if ($value::class === stdClass::class) {
            if ($level >= $depth) {
               throw new ValueError("Canonical JSON maximum nesting depth of {$depth} exceeded.");
            }

            $entries = get_object_vars($value);
            // ? Refuse leading-NUL property names on `stdClass` (PHP `json_encode`
            //   drops them as mangled private/protected names, causing differentials)
            foreach ($entries as $key => $_) {
               if (is_string($key) === true && $key !== '' && $key[0] === "\0") {
                  throw new ValueError('Canonical JSON cannot encode stdClass property name starting with a NUL byte.');
               }
            }

            $visiting[$id] = true;
            try {
               return self::map($entries, $depth, $level + 1, $visiting, $unwraps);
            }
            finally {
               unset($visiting[$id]);
            }
         }

         $class = $value::class;
         throw new ValueError("Canonical JSON cannot encode object of type {$class}.");
      }

      // ? Unsupported PHP types (resources)
      $type = get_debug_type($value);
      throw new ValueError("Canonical JSON cannot encode value of type {$type}.");
   }

   /**
    * Encode a JSON object with keys sorted by UTF-16 code unit order (RFC 8785 §3.2.3).
    *
    * @param array<int|string,mixed> $entries
    * @param array<int,true> $visiting
    */
   private static function map (array $entries, int $depth, int $level, array &$visiting, int $unwraps): string
   {
      // ?:
      if ($entries === []) {
         return '{}';
      }

      // ! Validate and pre-encode every key once; only invoke UTF-16 sort when needed
      /** @var list<string> $keys */
      $keys = [];
      /** @var array<int|string,string> $encoded */
      $encoded = [];
      $wide = false;

      foreach ($entries as $key => $value) {
         $name = (string) $key;
         $encoded[$name] = self::quote($name);
         if ($wide === false && strcspn($name, self::HIGH_UTF8_LEADS) !== strlen($name)) {
            $wide = true;
         }
         $keys[] = $name;
      }

      // @ Sort keys by UTF-16 code unit order (C fast path for ASCII / BMP <= U+D7FF)
      if ($wide === true) {
         usort($keys, self::compare(...));
      }
      else {
         sort($keys, SORT_STRING);
      }

      // @@
      $members = [];
      foreach ($keys as $key) {
         $serialized = self::serialize($entries[$key], $depth, $level, $visiting, $unwraps);
         $members[] = "{$encoded[$key]}:{$serialized}";
      }
      $joined = implode(',', $members);

      // :
      return "{{$joined}}";
   }

   /**
    * Validate strict UTF-8 and escape a string per RFC 8785 §3.2.2.2.
    */
   private static function quote (string $value): string
   {
      try {
         // :
         return json_encode($value, self::STRING_FLAGS);
      }
      catch (JsonException $Exception) {
         throw new ValueError('Canonical JSON string contains invalid UTF-8.', previous: $Exception);
      }
   }

   /**
    * Format an IEEE-754 double per RFC 8785 §3.2.2.3 (ECMAScript `Number::toString`).
    */
   private static function format (float $value): string
   {
      // ? Non-finite IEEE-754 values have no JSON representation
      if (is_nan($value) === true || is_infinite($value) === true) {
         throw new ValueError('Canonical JSON cannot encode NAN or INF.');
      }

      // ?: Both +0.0 and -0.0 serialize as `0`
      if ($value == 0.0) {
         return '0';
      }

      // ! Strip sign and format positive magnitude
      $negative = $value < 0.0;
      if ($negative === true) {
         $value = -$value;
      }

      // ? Re-assert `-1` in case a `JsonSerializable` callback altered it, or fail closed if locked
      if (ini_get('serialize_precision') !== '-1' && ini_set('serialize_precision', '-1') === false) {
         throw new RuntimeException('Canonical JSON requires `serialize_precision = -1` to format floats accurately.');
      }

      // ! Shortest round-trip decimal digits via PHP's Gay dtoa (locale-invariant)
      $raw = json_encode($value, JSON_THROW_ON_ERROR);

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
      $digits = $trimmed;

      // @ ECMA-262 §6.1.6.1.20 Number::toString(m, 10)
      $k = strlen($digits);
      $n = $exponent + $k;

      if ($k <= $n && $n <= 21) {
         $zeros = str_repeat('0', $n - $k);
         $formatted = "{$digits}{$zeros}";
      }
      else if (0 < $n && $n <= 21) {
         $whole = substr($digits, 0, $n);
         $fraction = substr($digits, $n);
         $formatted = "{$whole}.{$fraction}";
      }
      else if (-6 < $n && $n <= 0) {
         $zeros = str_repeat('0', -$n);
         $formatted = "0.{$zeros}{$digits}";
      }
      else {
         $e = $n - 1;
         if ($k === 1) {
            $significant = $digits;
         }
         else {
            $lead = $digits[0];
            $tail = substr($digits, 1);
            $significant = "{$lead}.{$tail}";
         }
         $formatted = $e > 0
            ? "{$significant}e+{$e}"
            : "{$significant}e{$e}";
      }

      // :
      return $negative === true ? "-{$formatted}" : $formatted;
   }

   /**
    * Compare two validated UTF-8 strings by UTF-16 code unit order (RFC 8785 §3.2.3).
    *
    * Valid UTF-8 scalar values partition into three disjoint UTF-16 lead-unit regions:
    *   0: `U+0000`–`U+D7FF`    (UTF-8 lead `<= 0xED`) → UTF-16 `0x0000`–`0xD7FF`
    *   1: `U+10000`–`U+10FFFF` (UTF-8 lead `>= 0xF0`) → UTF-16 `0xD800`–`0xDBFF` (+ low surrogate)
    *   2: `U+E000`–`U+FFFF`    (UTF-8 lead `0xEE`–`0xEF`) → UTF-16 `0xE000`–`0xFFFF`
    * Within each region, UTF-16 code unit order matches UTF-8 byte order; across
    * regions, the first differing character's lead byte determines order directly.
    */
   private static function compare (string $a, string $b): int
   {
      // ?:
      if ($a === $b) {
         return 0;
      }

      $lengthA = strlen($a);
      $lengthB = strlen($b);
      if ($lengthA === 0 || $lengthB === 0) {
         return $lengthA <=> $lengthB;
      }

      // ! Avoid allocating `$a ^ $b` when strings already differ at byte 0
      if ($a[0] !== $b[0]) {
         $offset = 0;
      }
      else {
         $offset = strspn($a ^ $b, "\x00");
         if ($offset === $lengthA || $offset === $lengthB) {
            return $lengthA <=> $lengthB;
         }
      }

      $byteA = ord($a[$offset]);
      $byteB = ord($b[$offset]);

      // ?: Continuation bytes share the same lead byte and therefore the same UTF-16 region
      if (($byteA & 0xC0) === 0x80) {
         return $byteA <=> $byteB;
      }

      // @ Lead bytes: compare UTF-16 region first, then raw byte value
      $regionA = $byteA <= 0xED ? 0 : ($byteA >= 0xF0 ? 1 : 2);
      $regionB = $byteB <= 0xED ? 0 : ($byteB >= 0xF0 ? 1 : 2);

      // :
      return ($regionA <=> $regionB) ?: ($byteA <=> $byteB);
   }
}
