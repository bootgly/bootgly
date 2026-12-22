<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


use function array_is_list;
use function array_values;
use function count;
use function is_array;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use function trim;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


final class Cookies
{
   use Redactable;


   // * Config
   /**
    * Maximum number of cookie name=value pairs parsed across all `Cookie`
    * header lines (H-HSC-17, CVE-2025-58186). Bounds CPU and memory work when
    * an attacker packs thousands of pairs into one request head.
    */
   private const int MAX_COOKIES = 256;
   //   Cumulative bound on scanned non-empty `;`-separated segments across all
   //   `Cookie` header lines so degenerate `=;=;...` lines cannot spin the loop.
   private const int MAX_SEGMENTS = 512;

   // * Data
   private Header $Header;

   /**
    * The ledger token of the deferred request snapshot these cookies are
    * parsed for (`Request::capture()`): it is charged what the parsed
    * cookies keep, and a parse that does not fit is refused.
    */
   public null|Bodies $Bodies = null;
   /**
    * The parsed cookies — masked whole in a debug dump (session ids and
    * remember tokens travel here).
    *
    * @var array<int, array<string, string>>
    */
   #[Secret]
   public protected(set) array $cookies {
      get {
         if (isSet($this->cookies) === false) {
            $cookies = $this->build();
            // ? A deferred snapshot pays for what it parses
            if ($this->Bodies?->grow(Buffers::tally($cookies)) === false) {
               throw new Refusal(Bodies::REFUSAL);
            }
            $this->cookies = $cookies;
         }

         return $this->cookies;
      }
   }

   // * Metadata
   // ...


   public function __construct (Header $Header)
   {
      $this->Header = $Header;


      // * Config
      // ...

      // * Data
      // ...

      // * Metadata
      // ...
   }

   public function get (string $name): string
   {
      foreach ($this->cookies as $cookie) {
         if ( isSet($cookie[$name]) ) {
            return $cookie[$name];
         }
      }

      return '';
   }

   /**
    * @return array<int, array<string, string>>
    */
   private function build (): array
   {
      // ! Header keys are normalized to lowercase at parse time.
      $fields = $this->Header->fields;
      $rawCookies = $fields['cookie'] ?? null;

      // ?
      if ($rawCookies === null) {
         return [];
      }

      // ? Single Cookie header line (common case): keep the multi-line loop in
      //   a separate function (`collect()`) so a trace returning from `scan()`
      //   guards on caller `func` and can never jump from multi-line back to
      //   the single-line return site under PHP 8.5/8.6 tracing JIT (`PHP-7 #1`).
      if (is_array($rawCookies) === false) {
         $line = trim((string) $rawCookies);
         if ($line === '') {
            return [];
         }

         [$cookie] = self::scan($line, self::MAX_COOKIES, self::MAX_SEGMENTS);

         return $cookie === [] ? [] : [$cookie];
      }

      // :
      return self::collect($rawCookies);
   }

   /**
    * Parse multiple `Cookie` header lines under the cumulative `MAX_COOKIES`
    * and `MAX_SEGMENTS` caps.
    *
    * @param array<int|string, mixed> $rawCookies
    *
    * @return array<int, array<string, string>>
    */
   private static function collect (array $rawCookies): array
   {
      $cookieLines = array_is_list($rawCookies) ? $rawCookies : array_values($rawCookies);
      $cookies = [];
      $remainingCookies = self::MAX_COOKIES;
      $remainingSegments = self::MAX_SEGMENTS;
      $total = count($cookieLines);

      // @@
      for ($index = 0; $index < $total; $index++) {
         $line = trim((string) $cookieLines[$index]);
         if ($line === '') {
            continue;
         }

         [$cookie, $parsed, $scanned] = self::scan(
            $line,
            $remainingCookies,
            $remainingSegments
         );
         $remainingCookies -= $parsed;
         $remainingSegments -= $scanned;

         if ($cookie !== []) {
            $cookies[] = $cookie;
         }

         if ($remainingCookies <= 0 || $remainingSegments <= 0) {
            break;
         }
      }

      // :
      return $cookies;
   }

   /**
    * Scan one trimmed `Cookie` header line into a name=>value bucket under the
    * runtime `$cookieLimit` / `$segmentLimit` budgets. Breaking explicitly on
    * `$end === false` (instead of relying on `$offset = $length` to exit
    * `while ($offset < $length)`) avoids a PHP 8.5/8.6 OPcache tracing-JIT
    * bug where `$offset` fails to advance past `$length` on the final segment
    * after single-line warmup (`PHP-7 #1`).
    *
    * @return array{0: array<string, string>, 1: int, 2: int}
    */
   private static function scan (string $line, int $cookieLimit, int $segmentLimit): array
   {
      $cookie = [];
      $offset = 0;
      $length = strlen($line);
      $parsed = 0;
      $scanned = 0;

      // @@ Linear scan: skip consecutive delimiters in C via strspn() and
      //    bound both valid pairs (`MAX_COOKIES`) and empty-key segments
      //    (`MAX_SEGMENTS`).
      while ($offset < $length) {
         if ($parsed >= $cookieLimit || $scanned >= $segmentLimit) {
            break;
         }

         $offset += strspn($line, "; \t", $offset);
         if ($offset >= $length) {
            break;
         }

         $end = strpos($line, ';', $offset);
         if ($end === false) {
            $segment = trim(substr($line, $offset));
            $last = true;
         }
         else {
            $segment = trim(substr($line, $offset, $end - $offset));
            $offset = $end + 1;
            $last = false;
         }

         if ($segment !== '') {
            $scanned++;
            $eq = strpos($segment, '=');
            if ($eq === false) {
               $key = $segment;
               $value = '';
            }
            else {
               $key = trim(substr($segment, 0, $eq));
               $value = trim(substr($segment, $eq + 1));
            }

            if ($key !== '') {
               $cookie[$key] = $value;
               $parsed++;
            }
         }

         if ($last) {
            break;
         }
      }

      return [$cookie, $parsed, $scanned];
   }
}
