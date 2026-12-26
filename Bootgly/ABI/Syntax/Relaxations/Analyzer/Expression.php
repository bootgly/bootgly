<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax\Relaxations\Analyzer;


use const T_ARRAY;
use const T_ATTRIBUTE;
use const T_COMMENT;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DNUMBER;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_ARROW;
use const T_ELLIPSIS;
use const T_LNUMBER;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_PAAMAYIM_NEKUDOTAYIM;
use const T_STATIC;
use const T_STRING;
use const T_VARIABLE;
use const T_WHITESPACE;
use function array_slice;
use function bindec;
use function chr;
use function count;
use function hexdec;
use function implode;
use function is_array;
use function is_int;
use function ltrim;
use function mb_chr;
use function octdec;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtolower;
use function substr;


/**
 * Normalizes static constant expressions into canonical, collision-free strings
 * so a call-site argument can be proved equal to a parameter's secure default
 * without executing code.
 *
 * Recognizes booleans (`true`, `false`), `null`, integers (all bases and
 * numeric separators), floats, constant single- and double-quoted strings,
 * constant arrays (`[]` and `array()`), global/imported constants and class
 * constants (`Class::CONST`, `self::CONST`, `self::DEFAULT`, `Class::class`).
 * Late-static-bound `static::CONST` and dynamic expressions (variables, calls,
 * ternaries, unpacked arrays) normalize to `null` and are treated as
 * potentially relaxing.
 */
final class Expression
{
   /**
    * Normalize a slice of PHP tokens representing one expression.
    *
    * @param array<int,array{int,string,int}|string> $tokens Raw expression tokens
    * @param Context $Context Namespace and import context of the file
    * @param int $position Token index in the file (for namespace scope lookup)
    * @param null|string $self Canonical enclosing class FQCN for `self`, or null
    * @param null|string $parent Canonical parent class FQCN for `parent`, or null
    *
    * @return null|string Canonical value representation, or null when dynamic/unprovable
    */
   public static function normalize (
      array $tokens,
      Context $Context,
      int $position,
      null|string $self = null,
      null|string $parent = null
   ): null|string
   {
      // ! Keep significant tokens only
      /** @var array<int,array{int,string,int}|string> $significant */
      $significant = [];
      foreach ($tokens as $token) {
         if (is_array($token)
            && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
         ) {
            continue;
         }
         $significant[] = $token;
      }

      if ($significant === []) {
         return null;
      }

      // ! Unwrap redundant outer parentheses `(false)` → `false`
      while ($significant !== [] && $significant[0] === '(' && self::pair($significant, 0) === count($significant) - 1) {
         $significant = array_slice($significant, 1, -1);
      }
      $length = count($significant);
      if ($length === 0) {
         return null;
      }

      // @ Single-token literal or constant
      if ($length === 1) {
         return self::evaluate($significant[0], $Context, $position);
      }

      // @ Signed numeric literal (`-1`, `+0`, `-1.5`)
      if ($length === 2 && ($significant[0] === '+' || $significant[0] === '-') && is_array($significant[1])) {
         $sign = $significant[0] === '-' ? -1 : 1;
         if ($significant[1][0] === T_LNUMBER) {
            return self::convert($significant[1][1], $sign, false);
         }
         if ($significant[1][0] === T_DNUMBER) {
            return self::convert($significant[1][1], $sign, true);
         }

         return null;
      }

      // @ Class constant (`Class::CONST`, `self::DEFAULT`, `Class::class`)
      //   PHP tokenizes `::class` as `T_CLASS` and keyword constants (`::DEFAULT`,
      //   `::LIST`, `::EMPTY`) as keyword tokens, not `T_STRING`.
      if ($length === 3
         && is_array($significant[0])
         && is_array($significant[1]) && $significant[1][0] === T_PAAMAYIM_NEKUDOTAYIM
         && is_array($significant[2]) && $significant[2][0] !== T_VARIABLE
         && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $significant[2][1]) === 1
      ) {
         $resolved = self::resolve($significant[0], $Context, $position, $self, $parent);
         if ($resolved === null) {
            return null;
         }
         $member = $significant[2][1];
         if (strcasecmp($member, 'class') === 0) {
            $bytes = strlen($resolved);

            return "string:{$bytes}:{$resolved}";
         }
         $owner = strtolower($resolved);

         return "class_const:{$owner}::{$member}";
      }

      // @ Short array literal `[...]`
      if ($significant[0] === '[' && self::pair($significant, 0) === $length - 1) {
         return self::collect(array_slice($significant, 1, -1), $Context, $position, $self, $parent);
      }

      // @ Long array literal `array(...)`
      if (is_array($significant[0]) && $significant[0][0] === T_ARRAY
         && ($significant[1] ?? null) === '(' && self::pair($significant, 1) === $length - 1
      ) {
         return self::collect(array_slice($significant, 2, -1), $Context, $position, $self, $parent);
      }

      // : Dynamic or compound expression
      return null;
   }

   /**
    * Decode a `T_CONSTANT_ENCAPSED_STRING` token literal into its runtime string.
    *
    * @param string $literal Raw token text including its enclosing quotes
    *
    * @return null|string Decoded string, or null when malformed
    */
   public static function decode (string $literal): null|string
   {
      if (strlen($literal) < 2) {
         return null;
      }

      $quote = $literal[0];
      $body = substr($literal, 1, -1);

      // ?: Single-quoted — only `\\` and `\'` are escape sequences
      if ($quote === "'") {
         return (string) preg_replace('/\\\\([\'\\\\])/', '$1', $body);
      }

      // ?: Double-quoted constant string (no interpolation)
      if ($quote === '"') {
         return (string) preg_replace_callback(
            '/\\\\([nrtvef\\\\$"]|[xX][0-9A-Fa-f]{1,2}|u\{[0-9A-Fa-f]+\}|[0-7]{1,3})/',
            static function (array $match): string {
               $escape = $match[1];

               return match ($escape) {
                  'n'  => "\n",
                  'r'  => "\r",
                  't'  => "\t",
                  'v'  => "\v",
                  'e'  => "\e",
                  'f'  => "\f",
                  '\\' => '\\',
                  '$'  => '$',
                  '"'  => '"',
                  default => match (true) {
                     str_starts_with($escape, 'x') || str_starts_with($escape, 'X')
                        => chr(((int) hexdec(substr($escape, 1))) & 0xFF),
                     str_starts_with($escape, 'u{')
                        => (string) (mb_chr((int) hexdec(substr($escape, 2, -1)), 'UTF-8') ?: $match[0]),
                     default
                        => chr(((int) octdec($escape)) & 0xFF),
                  },
               };
            },
            $body
         );
      }

      return null;
   }

   /**
    * Normalize a single-token expression.
    *
    * @param array{int,string,int}|string $token
    */
   private static function evaluate (array|string $token, Context $Context, int $position): null|string
   {
      if (is_array($token) === false) {
         return null;
      }

      if ($token[0] === T_LNUMBER) {
         return self::convert($token[1], 1, false);
      }
      if ($token[0] === T_DNUMBER) {
         return self::convert($token[1], 1, true);
      }
      if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
         $decoded = self::decode($token[1]);
         if ($decoded === null) {
            return null;
         }
         $bytes = strlen($decoded);

         return "string:{$bytes}:{$decoded}";
      }

      if ($token[0] === T_STRING || $token[0] === T_NAME_FULLY_QUALIFIED) {
         $lower = strtolower(ltrim($token[1], '\\'));
         if ($lower === 'true' || $lower === 'false') {
            return "bool:{$lower}";
         }
         if ($lower === 'null') {
            return 'null';
         }
      }

      if ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED
         || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_RELATIVE
      ) {
         $resolved = $Context->refer($token[1], $token[0], $position);

         return $resolved === null ? null : "const:{$resolved}";
      }

      return null;
   }

   /**
    * Normalize an array body (elements inside `[...]` or `array(...)`) using
    * length-prefixed framing so string content can never spoof array separators.
    *
    * @param array<int,array{int,string,int}|string> $inner
    */
   private static function collect (
      array $inner,
      Context $Context,
      int $position,
      null|string $self,
      null|string $parent
   ): null|string
   {
      if ($inner === []) {
         return 'array:[]';
      }

      $elements = self::split($inner);
      $normalized = [];
      foreach ($elements as $element) {
         if ($element === []) {
            continue;
         }
         // ? Unpacked element `...$x` is dynamic
         if (is_array($element[0]) && $element[0][0] === T_ELLIPSIS) {
            return null;
         }

         $arrow = self::locate($element);
         if ($arrow !== -1) {
            $key = self::normalize(array_slice($element, 0, $arrow), $Context, $position, $self, $parent);
            $value = self::normalize(array_slice($element, $arrow + 1), $Context, $position, $self, $parent);
            if ($key === null || $value === null) {
               return null;
            }
            $keyBytes = strlen($key);
            $valueBytes = strlen($value);
            $normalized[] = "k:{$keyBytes}:{$key}:{$valueBytes}:{$value}";
         }
         else {
            $value = self::normalize($element, $Context, $position, $self, $parent);
            if ($value === null) {
               return null;
            }
            $valueBytes = strlen($value);
            $normalized[] = "v:{$valueBytes}:{$value}";
         }
      }

      $body = implode(';', $normalized);

      return "array:[{$body}]";
   }

   /**
    * Split significant array element tokens on top-level commas.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    *
    * @return array<int,array<int,array{int,string,int}|string>>
    */
   private static function split (array $tokens): array
   {
      $items = [];
      $current = [];
      $depth = 0;

      foreach ($tokens as $token) {
         if ($token === '(' || $token === '[' || $token === '{'
            || (is_array($token) && ($token[0] === T_ATTRIBUTE || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))
         ) {
            $depth++;
            $current[] = $token;
            continue;
         }
         if ($token === ')' || $token === ']' || $token === '}') {
            $depth--;
            $current[] = $token;
            continue;
         }
         if ($token === ',' && $depth === 0) {
            $items[] = $current;
            $current = [];
            continue;
         }
         $current[] = $token;
      }

      if ($current !== []) {
         $items[] = $current;
      }

      return $items;
   }

   /**
    * Find a top-level `=>` inside an array element, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private static function locate (array $tokens): int
   {
      $depth = 0;
      foreach ($tokens as $index => $token) {
         if ($token === '(' || $token === '[' || $token === '{'
            || (is_array($token) && ($token[0] === T_ATTRIBUTE || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES))
         ) {
            $depth++;
            continue;
         }
         if ($token === ')' || $token === ']' || $token === '}') {
            $depth--;
            continue;
         }
         if ($depth === 0 && is_array($token) && $token[0] === T_DOUBLE_ARROW) {
            return $index;
         }
      }

      return -1;
   }

   /**
    * Resolve a class reference token on the left side of `::`.
    * Late-static-bound `static::CONST` returns `null` because subclasses can
    * override the constant at runtime.
    *
    * @param array{int,string,int} $token
    */
   private static function resolve (
      array $token,
      Context $Context,
      int $position,
      null|string $self,
      null|string $parent
   ): null|string
   {
      if ($token[0] === T_STATIC) {
         return null;
      }
      if ($token[0] === T_STRING) {
         $lower = strtolower($token[1]);
         if ($lower === 'self') {
            return $self;
         }
         if ($lower === 'parent') {
            return $parent;
         }
      }
      if ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED
         || $token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_RELATIVE
      ) {
         return $Context->resolve($token[1], $token[0], $position);
      }

      return null;
   }

   /**
    * Normalize a PHP integer or float literal token.
    */
   private static function convert (string $raw, int $sign, bool $decimal): string
   {
      $clean = strtolower(str_replace('_', '', $raw));
      if ($decimal) {
         $value = (float) $clean * $sign;

         return sprintf('float:%.17G', $value);
      }

      $value = match (true) {
         str_starts_with($clean, '0x') => hexdec(substr($clean, 2)),
         str_starts_with($clean, '0b') => bindec(substr($clean, 2)),
         str_starts_with($clean, '0o') => octdec(substr($clean, 2)),
         strlen($clean) > 1 && $clean[0] === '0' => octdec(substr($clean, 1)),
         default => (int) $clean,
      };
      $signed = $value * $sign;

      return is_int($signed) ? "int:{$signed}" : sprintf('float:%.17G', (float) $signed);
   }

   /**
    * Find the matching closing `)` or `]` for an opener at `$open`, or -1.
    *
    * @param array<int,array{int,string,int}|string> $tokens
    */
   private static function pair (array $tokens, int $open): int
   {
      $opener = $tokens[$open];
      $closer = $opener === '(' ? ')' : ']';
      $depth = 0;
      $count = count($tokens);

      for ($i = $open; $i < $count; $i++) {
         $token = $tokens[$i];
         if ($token === $opener || ($opener === '[' && is_array($token) && $token[0] === T_ATTRIBUTE)) {
            $depth++;
         }
         else if ($token === $closer) {
            $depth--;
            if ($depth === 0) {
               return $i;
            }
         }
      }

      return -1;
   }
}
