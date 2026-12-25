<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder;


use const PREG_OFFSET_CAPTURE;
use function crc32;
use function implode;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;


/**
 * Classifier of SQL text by the server that may answer it.
 *
 * It is biased toward the primary: a word read out of its context — inside a
 * string literal, as a column name — costs one read on the primary, while a
 * lock or a write sent to a replica is lost with no error.
 *
 * An answer depends on the text alone, and an application repeats its texts:
 * each one is read once and its answer kept.
 */
class Classifier
{
   private const string WRITES = '/\b(?:ALTER|CREATE|DELETE|DROP|INSERT|MERGE|TRUNCATE|UPDATE)\b/';
   // @ Functions whose effect or answer lives in the primary.
   private const string FUNCTIONS = '/\b(?:PG_(?:TRY_)?ADVISORY_\w+|PG_BACKEND_PID|PG_NOTIFY|CURRVAL|LASTVAL|NEXTVAL|SETVAL'
      . '|GET_LOCK|IS_FREE_LOCK|IS_USED_LOCK|LAST_INSERT_ID|RELEASE_ALL_LOCKS|RELEASE_LOCK)\b/';
   // @ Bounds of each list of texts, in bytes: the ones with their values
   //   written in them never repeat, and would grow it without end. `ENTRY` is
   //   what the list itself spends on each one.
   private const int BYTES = 1_048_576;
   private const int ENTRY = 64;
   private const int LENGTH = 4096;

   // * Metadata
   // # Texts already read, under the number of each: where the answer is `true`,
   //   its CRC-32; where it is `false`, the complement of it.
   /** @var array<int,string> */
   private static array $checked = [];
   /** @var array<int,string> */
   private static array $affecting = [];
   /** @var array<int,string> */
   private static array $changing = [];
   // # The list each one replaced when it was full, and the bytes of each
   /** @var array<int,string> */
   private static array $agedChecked = [];
   /** @var array<int,string> */
   private static array $agedAffecting = [];
   /** @var array<int,string> */
   private static array $agedChanging = [];
   private static int $sizeChecked = 0;
   private static int $sizeAffecting = 0;
   private static int $sizeChanging = 0;


   /**
    * Check whether one SQL statement is safe to route to a replica.
    */
   public static function check (string $SQL): bool
   {
      // ? Only SELECT, SHOW, EXPLAIN and WITH may read
      $read = match ($SQL[0] ?? '') {
         'S', 's', 'W', 'w', 'E', 'e', ' ', "\n", "\t", "\r", "\0", "\x0B" => true,
         default => false,
      };

      if ($read === false) {
         return false;
      }

      // ?: Too long to keep
      if (strlen($SQL) > self::LENGTH) {
         return self::read(strtoupper($SQL));
      }

      $number = crc32($SQL);

      // ?: The number only finds the text: it is compared whole
      if ((self::$checked[$number] ?? null) === $SQL) {
         return true;
      }

      if ((self::$checked[~$number] ?? null) === $SQL) {
         return false;
      }

      // ! What `settle()` does, written out: this is the one question a text
      //   that never repeats is asked, and the call costs it a tenth more.
      $answer = match ($SQL) {
         self::$agedChecked[$number] ?? null => true,
         self::$agedChecked[~$number] ?? null => false,
         default => self::read(strtoupper($SQL)),
      };
      self::$sizeChecked += strlen($SQL) + self::ENTRY;

      if (self::$sizeChecked > self::BYTES) {
         self::$agedChecked = self::$checked;
         self::$checked = [];
         self::$sizeChecked = strlen($SQL) + self::ENTRY;
      }

      self::$checked[$answer ? $number : ~$number] = $SQL;

      // :
      return $answer;
   }

   /**
    * Check whether one SQL text, a statement or a part of it, does more than
    * read: lock rows, write them somewhere, carry a second statement, or call
    * a function whose effect or answer lives in the primary.
    */
   public static function affect (string $SQL): bool
   {
      // ?:
      if (strlen($SQL) > self::LENGTH) {
         return self::scan(strtoupper($SQL));
      }

      $number = crc32($SQL);

      // ?:
      if ((self::$affecting[~$number] ?? null) === $SQL) {
         return false;
      }

      if ((self::$affecting[$number] ?? null) === $SQL) {
         return true;
      }

      // :
      return self::settle(self::$affecting, self::$agedAffecting, self::$sizeAffecting, $number, $SQL);
   }

   /**
    * Check whether any of several texts does more than read. Each one is read
    * on its own — `FOR` in one and `UPDATE` in another lock nothing — and the
    * answer is kept for the texts together.
    *
    * @param array<int,string> $texts
    */
   public static function weigh (array $texts): bool
   {
      // ! No engine takes a NUL: no text is equal to several of them.
      $text = implode("\0", $texts);
      $number = 0;
      $short = strlen($text) <= self::LENGTH;

      if ($short) {
         $number = crc32($text);

         // ?:
         if ((self::$affecting[~$number] ?? null) === $text) {
            return false;
         }

         if ((self::$affecting[$number] ?? null) === $text) {
            return true;
         }
      }

      $effect = false;

      // @@
      foreach ($texts as $SQL) {
         if (self::affect($SQL)) {
            $effect = true;

            break;
         }
      }

      // :
      return $short
         ? self::settle(self::$affecting, self::$agedAffecting, self::$sizeAffecting, $number, $text, answer: $effect)
         : $effect;
   }

   /**
    * Check whether one SQL text holds a word that writes.
    */
   public static function change (string $SQL): bool
   {
      // ?:
      if (strlen($SQL) > self::LENGTH) {
         return preg_match(self::WRITES, strtoupper($SQL)) !== 0;
      }

      $number = crc32($SQL);

      // ?:
      if ((self::$changing[~$number] ?? null) === $SQL) {
         return false;
      }

      if ((self::$changing[$number] ?? null) === $SQL) {
         return true;
      }

      // :
      return self::settle(self::$changing, self::$agedChanging, self::$sizeChanging, $number, $SQL, changing: true);
   }

   /**
    * Answer for one text the list does not hold, and keep it there. A full
    * list makes place for a new one and stays behind it until that one is full
    * too: a text in use moves to the new list the next time it is asked for.
    *
    * @param array<int,string> $texts
    * @param array<int,string> $aged The list `$texts` replaced.
    * @param int $size The bytes `$texts` holds.
    * @param bool $changing Whether `change()` asks, and not `affect()`.
    * @param null|bool $answer The answer, when it is known.
    */
   private static function settle (
      array &$texts, array &$aged, int &$size, int $number, string $SQL, bool $changing = false, null|bool $answer = null
   ): bool
   {
      $answer ??= match ($SQL) {
         $aged[$number] ?? null => true,
         $aged[~$number] ?? null => false,
         default => $changing
            ? preg_match(self::WRITES, strtoupper($SQL)) !== 0
            : self::scan(strtoupper($SQL)),
      };
      $size += strlen($SQL) + self::ENTRY;

      // ?
      if ($size > self::BYTES) {
         $aged = $texts;
         $texts = [];
         $size = strlen($SQL) + self::ENTRY;
      }

      $texts[$answer ? $number : ~$number] = $SQL;

      // :
      return $answer;
   }

   /**
    * Read one statement, in upper case.
    */
   private static function read (string $SQL): bool
   {
      // ?: The common one
      if (str_starts_with($SQL, 'SELECT ')) {
         return self::scan($SQL) === false;
      }

      $SQL = ltrim($SQL);

      // :
      return match (substr($SQL, 0, strcspn($SQL, " \t\r\n("))) {
         'SELECT' => self::scan($SQL) === false,
         'SHOW' => self::follow($SQL) === false,
         // @ PostgreSQL also reads the British spelling.
         'EXPLAIN' => str_contains($SQL, 'ANALYZE') === false
            && str_contains($SQL, 'ANALYSE') === false
            && self::follow($SQL) === false,
         'WITH' => preg_match(self::WRITES, $SQL) === 0 && self::scan($SQL) === false,
         default => false,
      };
   }

   /**
    * Scan one text, in upper case, for an effect.
    *
    * A piece of each word is looked for first: most texts hold none, and an
    * expression is much slower than a search. One that PCRE gives up on, at a
    * limit of its own, counts as found.
    */
   private static function scan (string $SQL): bool
   {
      // ?
      if ((str_contains($SQL, ';') || str_contains($SQL, '/*')) && self::follow($SQL)) {
         return true;
      }

      if (str_contains($SQL, 'FOR') && self::lock($SQL, 'FOR')) {
         return true;
      }

      $locking = str_contains($SQL, 'LOCK');

      if ($locking && self::lock($SQL, 'LOCK')) {
         return true;
      }

      if (str_contains($SQL, 'INTO') && preg_match('/\bINTO\b/', $SQL) !== 0) {
         return true;
      }

      // :
      return (
         (str_contains($SQL, 'G_') && str_contains($SQL, 'PG_'))
         || (str_contains($SQL, 'VAL') && (str_contains($SQL, 'TVAL') || str_contains($SQL, 'RRVAL')))
         || ($locking && str_contains($SQL, '_LOCK'))
         || str_contains($SQL, 'LAST_INS')
      ) && preg_match(self::FUNCTIONS, $SQL) !== 0;
   }

   /**
    * Check whether more than one statement runs: after a `;`, or inside a
    * comment that MySQL (`/*!`) or MariaDB (`/*M!`) executes.
    */
   private static function follow (string $SQL): bool
   {
      return (str_contains($SQL, ';') && preg_match('/;\s*+\S/', $SQL) !== 0)
         || (str_contains($SQL, '/*') && (str_contains($SQL, '/*!') || str_contains($SQL, '/*M!')));
   }

   /**
    * Check whether the first `FOR` or `LOCK` comes before a word that names a
    * row lock.
    */
   private static function lock (string $SQL, string $word): bool
   {
      // ! The first place where each word may be; the expressions start there.
      $offset = (int) strpos($SQL, $word);
      $share = strpos($SQL, 'SHARE', $offset);
      // @ `LOCK IN SHARE MODE` is the one form that starts with `LOCK`.
      $update = $word === 'FOR' ? strpos($SQL, 'UPDATE', $offset) : false;

      // ?
      if ($share === false && $update === false) {
         return false;
      }

      $found = preg_match("/\\b{$word}\\b/", $SQL, $matches, PREG_OFFSET_CAPTURE, $offset);

      if ($found !== 1) {
         return $found === false;
      }

      // :
      return preg_match(
         $word === 'FOR' ? '/\b(?:SHARE|UPDATE)\b/' : '/\bSHARE\b/',
         $SQL,
         offset: max($matches[0][1], min($share === false ? $update : $share, $update === false ? $share : $update))
      ) !== 0;
   }
}
