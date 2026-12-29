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


use function array_push;
use function ini_get;
use function intdiv;
use function preg_match;
use function preg_match_all;
use function strcspn;
use function strlen;
use function strpos;
use function substr;


/**
 * Reads PHP `serialize()` bytes without rebuilding any value.
 *
 * `unserialize()` resolves an enum (`E:`) token through the autoloader whatever
 * its `allowed_classes` says, and leaves a placeholder where it refuses the
 * class of an object, however deep. So a store whose bytes are not trusted has
 * to find what they name before it decodes them.
 */
final class Serialized
{
   /** The kinds of name a token carries: `O:` or `C:`, and `E:`. */
   public const int OBJECTS = 0;
   public const int ENUMS = 1;
   /**
    * What may name each of them: a value starts right after a `;`, or at the
    * first byte. After any other token comes a key, or the end: `unserialize()`
    * takes neither an object nor an enum there, and never looks its class up.
    *
    * A name that runs over the start of another token has a `;` in it, so it is
    * the name of no class.
    */
   private const array COMPILED = ['/;O:\d+:"\K[^":]*/', '/;E:\d+:"\K[^":]*/'];
   /** The same, for a PCRE that does not compile: it tries at each first byte. */
   private const array INTERPRETED = ['/(?<=;)O:\d+:"\K[^":]*/', '/(?<=;)E:\d+:"\K[^":]*/'];
   /**
    * The same in the body of a `Serializable` object, where anything may precede
    * one. The name is looked at and not consumed: another may start inside it.
    * With a `;` in it, or with no colon after it, PHP takes none for a class.
    */
   private const array EMBEDDED = ['/[OC]:\d+:"(?=([^":;]*)":)/', '/E:\d+:"(?=([^":;]*):)/'];

   // * Metadata
   /** Whether PCRE compiles its patterns here, as it does by default. */
   private static null|bool $compiled = null;


   /**
    * List what may be the classes of one kind the bytes name.
    *
    * None they do name is missing, but text that reads like one is listed too.
    * It costs a small part of `enumerate()`, and it is enough when every name in
    * it is a welcome one.
    *
    * @param string $bytes The `serialize()` bytes, trusted or not.
    * @param int $kind `OBJECTS` or `ENUMS`.
    * @param bool $body Whether the bytes may hold the body of a `Serializable`
    *    object: false when they were seen to hold no `C:`.
    *
    * @return null|array<int,string> The names as written, or null when this is
    *    not the way to tell: `enumerate()` is.
    */
   public static function guess (string $bytes, int $kind, bool $body = true): null|array
   {
      self::$compiled ??= (bool) ini_get('pcre.jit');

      // ? In a body anything may precede a token
      if (
         $body
         && strpos($bytes, 'C:') !== false
         && (
            $bytes[0] === 'C'
            || (self::$compiled ? preg_match('/;C:\d+:"/', $bytes) !== 0 : strpos($bytes, ';C:') !== false)
         )
      ) {
         // : A scan that failed proves nothing
         return preg_match_all(self::EMBEDDED[$kind], $bytes, $matches) === false
            ? null
            : $matches[1];
      }

      $type = $kind === self::ENUMS ? 'E' : 'O';
      if (self::$compiled) {
         $count = preg_match_all(self::COMPILED[$kind], $bytes, $matches);
      }
      else {
         // ! In a long text `strpos()` costs a small part of the pattern
         $count = strpos($bytes, ";{$type}:") === false
            ? 0
            : preg_match_all(self::INTERPRETED[$kind], $bytes, $matches);
      }
      // ?
      if ($count === false) {
         return null;
      }
      $classes = $count === 0 ? [] : $matches[0];

      // ? The whole value is one
      if ($bytes !== '' && $bytes[0] === $type) {
         $quote = strpos($bytes, '"');
         $classes[] = $quote === false
            ? ''
            : substr($bytes, $quote + 1, strcspn($bytes, '":', $quote + 1));
      }

      // :
      return $classes;
   }

   /**
    * List the classes the bytes name.
    *
    * They are read token by token, each text stepped over by its own length: a
    * string value that holds `;E:3:"…"` names nothing. A few long texts cost
    * less than any scan of them; a long list costs more than decoding it.
    *
    * Malformed bytes are read as far as `unserialize()` goes: what follows the
    * token where it gives up may be listed or not.
    *
    * @param string $bytes The `serialize()` bytes, trusted or not.
    * @param int $limit Tokens to read before half of the bytes are behind them,
    *    and three times as many in all; 0 reads every one.
    *
    * @return null|array{0:array<int,string>,1:array<int,string>} The names as
    *    written, of objects and of enums. Null when there are more tokens than
    *    the limit, or when the bytes hold what this reader cannot place — an
    *    escaped (`S:`) string, which PHP reads and never writes, or no token at
    *    all — and so must not be decoded. A `Serializable` body is read by its
    *    class, by rules unknown here: whatever may be a name in it is listed.
    */
   public static function enumerate (string $bytes, int $limit = 0): null|array
   {
      // !
      $objects = [];
      $enums = [];
      $size = strlen($bytes);
      $half = $limit === 0 ? 0 : intdiv($size, 2);
      $most = $limit === 0 ? $size : $limit * 3;
      $offset = 0;

      // @@ Each turn consumes one token
      for ($count = 1; $offset < $size; $count++) {
         // ?
         if (($offset < $half && $count > $limit) || $count > $most) {
            return null;
         }

         $type = $bytes[$offset];
         // ? One with no text: it goes up to the byte that closes it
         if ($type !== 's' && $type !== 'O' && $type !== 'E' && $type !== 'C') {
            $close = match ($type) {
               'i', 'N', 'b', 'd', 'r', 'R' => ';',
               'a' => '{',
               '}' => '}',
               default => null
            };
            $end = $close === null ? false : strpos($bytes, $close, $offset);
            if ($end === false) {
               return null;
            }
            $offset = $end + 1;

            continue;
         }

         // ! `type:length:"text`
         $start = $offset + 2 > $size ? false : strpos($bytes, ':"', $offset + 2);
         // ? No length
         if ($start === false || $start === $offset + 2) {
            return null;
         }
         $length = (int) substr($bytes, $offset + 2, $start - $offset - 2);
         $start += 2;
         // ? Longer than the bytes left
         if ($length < 0 || $length > $size - $start) {
            return null;
         }

         // ?: Closed by `";`
         if ($type === 's') {
            $offset = $start + $length + 2;

            continue;
         }
         if ($type === 'E') {
            $enums[] = substr($bytes, $start, strcspn($bytes, ':', $start, $length));
            $offset = $start + $length + 2;

            continue;
         }

         $objects[] = substr($bytes, $start, $length);
         // ! `":number:{`, how many properties or how long the body is
         $offset = strpos($bytes, '{', $start + $length);
         if ($offset === false) {
            return null;
         }
         $offset++;

         if ($type === 'C') {
            // ! Up to the brace: it may start with any number of zeros
            $number = $start + $length + 2;
            // ? No length: a negative one would copy the rest of the bytes each time
            if ($offset - 1 <= $number) {
               return null;
            }
            $length = (int) substr($bytes, $number, $offset - 1 - $number);
            // ? As above
            if ($length < 0 || $length > $size - $offset) {
               return null;
            }
            $body = substr($bytes, $offset, $length);
            foreach (self::EMBEDDED as $kind => $pattern) {
               // ? A scan that failed proves nothing
               if (preg_match_all($pattern, $body, $matches) === false) {
                  return null;
               }
               // ! In place: a copy of the list for each body takes quadratic time
               if ($kind === self::OBJECTS) {
                  array_push($objects, ...$matches[1]);
               }
               else {
                  array_push($enums, ...$matches[1]);
               }
            }
            $offset += $length;
         }
      }

      // :
      return [$objects, $enums];
   }
}
