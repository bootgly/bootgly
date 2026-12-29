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


use function array_key_exists;
use function explode;
use function implode;
use function is_array;
use function is_bool;
use function preg_match;
use function rawurldecode;
use function str_starts_with;
use function strtr;
use function substr;
use InvalidArgumentException;


/**
 * Local JSON Pointer (RFC 6901) resolver for JSON Schema `$ref` values.
 *
 * Only local document-fragment references (`#` and `#/...`) are permitted;
 * remote URIs, relative files and non-pointer anchors are refused fail-closed.
 * Fragment percent-encoding is decoded before splitting `/` per RFC 6901 §6,
 * and `format()`/`append()` percent-encode literal `%` as `%25` alongside
 * `~0`/`~1` so `decode(format($tokens)) === $tokens` is an exact bijection.
 */
final class Pointer
{
   /**
    * Decode a local JSON Pointer URI fragment (`#` or `#/...`) into unescaped tokens.
    *
    * @return list<string>
    *
    * @throws InvalidArgumentException When `$reference` is non-local or has
    *                                  invalid percent- or `~`-escapes.
    */
   public static function decode (string $reference): array
   {
      // ?: Document root
      if ($reference === '#') {
         return [];
      }

      // ? Must be a local URI fragment
      if (str_starts_with($reference, '#') === false) {
         throw new InvalidArgumentException(
            "JSON Schema \$ref must be a local JSON Pointer ('#' or '#/...'), got '{$reference}'."
         );
      }

      $fragment = substr($reference, 1);

      // ? Validate percent-escapes on the entire fragment before decoding (RFC 6901 §6)
      if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) !== 0) {
         throw new InvalidArgumentException("Invalid percent-encoding in JSON Schema \$ref '{$reference}'.");
      }

      $decoded = rawurldecode($fragment);
      if (preg_match('//u', $decoded) !== 1) {
         throw new InvalidArgumentException("Invalid UTF-8 in JSON Schema \$ref '{$reference}'.");
      }

      // ? Non-empty JSON Pointer must start with `/` (refuses `$anchor` fragments like `#foo`)
      if (str_starts_with($decoded, '/') === false) {
         throw new InvalidArgumentException(
            "JSON Schema \$ref must be a local JSON Pointer ('#' or '#/...'), got '{$reference}'."
         );
      }

      $tokens = [];
      $segments = explode('/', substr($decoded, 1));

      // @@ Validate `~` escapes and apply RFC 6901 single-pass `~1`/`~0` unescaping
      foreach ($segments as $segment) {
         if (preg_match('/~(?![01])/', $segment) !== 0) {
            throw new InvalidArgumentException("Invalid JSON Pointer escape in JSON Schema \$ref '{$reference}'.");
         }

         $tokens[] = strtr($segment, ['~1' => '/', '~0' => '~']);
      }

      // :
      return $tokens;
   }

   /**
    * Format unescaped reference tokens into a canonical local JSON Pointer string
    * that round-trips bijectively through `decode()`.
    *
    * @param list<string> $tokens
    */
   public static function format (array $tokens): string
   {
      // ?:
      if ($tokens === []) {
         return '#';
      }

      $encoded = [];
      foreach ($tokens as $token) {
         $encoded[] = strtr($token, ['%' => '%25', '~' => '~0', '/' => '~1']);
      }
      $joined = implode('/', $encoded);

      // :
      return "#/{$joined}";
   }

   /**
    * Append one unescaped token to an existing canonical local JSON Pointer.
    */
   public static function append (string $pointer, string $token): string
   {
      $escaped = strtr($token, ['%' => '%25', '~' => '~0', '/' => '~1']);

      // :
      return $pointer === '#' ? "#/{$escaped}" : "{$pointer}/{$escaped}";
   }

   /**
    * Navigate a normalized schema document using pre-decoded pointer `$tokens`.
    *
    * @param array<string,mixed>|bool $document
    * @param list<string> $tokens
    *
    * @return array<string,mixed>|bool
    *
    * @throws InvalidArgumentException When the path is missing or does not
    *                                  resolve to a schema.
    */
   public static function navigate (array|bool $document, array $tokens): array|bool
   {
      // ?:
      if ($tokens === []) {
         return $document;
      }

      $current = $document;
      foreach ($tokens as $token) {
         if (is_array($current) === false || array_key_exists($token, $current) === false) {
            $reference = self::format($tokens);
            throw new InvalidArgumentException("Unresolvable JSON Schema \$ref '{$reference}'.");
         }

         /** @var mixed $current */
         $current = $current[$token];
      }

      if (is_bool($current) === false && is_array($current) === false) {
         $reference = self::format($tokens);
         throw new InvalidArgumentException("JSON Schema \$ref '{$reference}' does not resolve to a schema.");
      }

      /** @var array<string,mixed>|bool $current */
      // :
      return $current;
   }

   /**
    * Resolve a local JSON Pointer `$reference` against a normalized schema document.
    *
    * @param array<string,mixed>|bool $document
    *
    * @return array<string,mixed>|bool
    *
    * @throws InvalidArgumentException When `$reference` is invalid, missing or
    *                                  does not resolve to a schema.
    */
   public static function resolve (array|bool $document, string $reference): array|bool
   {
      // :
      return self::navigate($document, self::decode($reference));
   }
}
