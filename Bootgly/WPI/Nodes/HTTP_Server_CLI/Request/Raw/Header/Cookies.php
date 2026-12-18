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

      // ! Indexed `for` over a list (not `foreach` over a conditional 1-element
      //   array): PHP 8.5/8.6 OPcache tracing JIT miscompiles `FE_FETCH_R` after
      //   single-line warmup and silently drops subsequent `Cookie` header lines.
      $cookieLines = is_array($rawCookies)
         ? (array_is_list($rawCookies) ? $rawCookies : array_values($rawCookies))
         : [$rawCookies];
      $cookies = [];
      $parsed = 0;
      $scanned = 0;
      $total = count($cookieLines);

      // @@
      for ($index = 0; $index < $total; $index++) {
         $line = trim((string) $cookieLines[$index]);
         if ($line === '') {
            continue;
         }

         $cookie = [];
         $offset = 0;
         $length = strlen($line);

         // @@ Linear scan: skip consecutive delimiters in C via strspn() and
         //    bound both valid pairs (`MAX_COOKIES`) and empty-key segments
         //    (`MAX_SEGMENTS`).
         while ($offset < $length) {
            $offset += strspn($line, "; \t", $offset);
            if ($offset >= $length) {
               break;
            }

            $end = strpos($line, ';', $offset);
            if ($end === false) {
               $segment = trim(substr($line, $offset));
               $offset = $length;
            }
            else {
               $segment = trim(substr($line, $offset, $end - $offset));
               $offset = $end + 1;
            }

            if ($segment === '') {
               continue;
            }
            if (++$scanned > self::MAX_SEGMENTS) {
               break;
            }

            $eq = strpos($segment, '=');
            if ($eq === false) {
               $key = $segment;
               $value = '';
            }
            else {
               $key = trim(substr($segment, 0, $eq));
               $value = trim(substr($segment, $eq + 1));
            }

            if ($key === '') {
               continue;
            }

            $cookie[$key] = $value;
            if (++$parsed >= self::MAX_COOKIES) {
               break;
            }
         }

         if ($cookie !== []) {
            $cookies[] = $cookie;
         }

         if ($parsed >= self::MAX_COOKIES || $scanned > self::MAX_SEGMENTS) {
            break;
         }
      }

      // :
      return $cookies;
   }
}
