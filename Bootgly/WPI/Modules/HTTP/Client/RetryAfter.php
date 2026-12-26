<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP\Client;


use const PHP_INT_MAX;
use function ctype_digit;
use function gmdate;
use function intdiv;
use function ltrim;
use function max;
use function preg_match;
use function preg_replace;
use function time;
use function trim;
use DateTimeImmutable;
use DateTimeZone;


/**
 * RFC 9110 §10.2.3 `Retry-After` header parser (delay-seconds and HTTP-date).
 *
 * Returns raw non-negative seconds (`null` when absent or malformed) without
 * applying any client-specific retry clamp — callers such as `HTTP_Client_CLI`
 * enforce their own backoff ceiling while consumers like `MCP_Client_CLI`
 * surface the server's exact hint.
 */
final class RetryAfter
{
   /** IMF-fixdate (RFC 9110 §5.6.7): `Sun, 06 Nov 1994 08:49:37 GMT`. */
   private const string IMF_FIXDATE = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2}) GMT$/D';
   /** Obsolete RFC 850 date: `Sunday, 06-Nov-94 08:49:37 GMT`. */
   private const string RFC850_DATE = '/^(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday), (\d{2}-(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec))-(\d{2}) (\d{2}:\d{2}:\d{2}) GMT$/D';
   /** Obsolete ANSI C asctime() date: `Sun Nov  6 08:49:37 1994`. */
   private const string ASCTIME_DATE = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) (?: \d|\d{2}) \d{2}:\d{2}:\d{2} \d{4})$/D';


   /**
    * Parse a `Retry-After` header value into raw non-negative integer seconds.
    *
    * Accepts RFC 9110 §10.2.3 delay-seconds (`1*DIGIT`, overflow-clamped to
    * `PHP_INT_MAX`) and RFC 9110 §5.6.7 HTTP-date (IMF-fixdate, RFC 850, and
    * asctime). A valid date in the past yields `0`. Any absent or malformed
    * value returns `null`.
    *
    * @param null|string $value Raw `Retry-After` header field value.
    * @param null|int $now Reference Unix timestamp in seconds (`null` = `time()`).
    *
    * @return null|int Raw non-negative seconds to wait, or `null` when absent/invalid.
    */
   public static function parse (null|string $value, null|int $now = null): null|int
   {
      // ? Absent or blank
      if ($value === null) {
         return null;
      }
      $trimmed = trim($value, " \t");
      if ($trimmed === '') {
         return null;
      }

      // ?: Delay-seconds form (`1*DIGIT`, overflow-safe)
      if (ctype_digit($trimmed)) {
         $significant = ltrim($trimmed, '0');
         if ($significant === '') {
            return 0;
         }
         $seconds = (int) $significant;

         return (string) $seconds === $significant ? $seconds : PHP_INT_MAX;
      }

      // ?: HTTP-date form (RFC 9110 §5.6.7)
      $reference = $now ?? time();
      $Date = null;
      $UTC = new DateTimeZone('UTC');
      if (preg_match(self::IMF_FIXDATE, $trimmed, $matches) === 1) {
         $Date = DateTimeImmutable::createFromFormat('!d M Y H:i:s', $matches[1], $UTC);
      }
      else if (preg_match(self::RFC850_DATE, $trimmed, $matches) === 1) {
         // @ RFC 9110 §5.6.7: 2-digit year > 50 years in future maps to previous century
         $currentYear = (int) gmdate('Y', $reference);
         $year = intdiv($currentYear, 100) * 100 + (int) $matches[2];
         if ($year - $currentYear > 50) {
            $year -= 100;
         }
         else if ($currentYear - $year > 50) {
            $year += 100;
         }
         $Date = DateTimeImmutable::createFromFormat('!d-M-Y H:i:s', "{$matches[1]}-{$year} {$matches[3]}", $UTC);
      }
      else if (preg_match(self::ASCTIME_DATE, $trimmed, $matches) === 1) {
         $normalized = preg_replace('/  +/', ' ', $matches[1]) ?? $matches[1];
         $Date = DateTimeImmutable::createFromFormat('!M j H:i:s Y', $normalized, $UTC);
      }

      if ($Date === false || $Date === null) {
         return null;
      }
      $errors = DateTimeImmutable::getLastErrors();
      if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
         return null;
      }

      // : Past HTTP-date resolves to 0; future resolves to raw seconds delta
      return max(0, $Date->getTimestamp() - $reference);
   }
}
