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


use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_IP;
use const PREG_UNMATCHED_AS_NULL;
use function checkdate;
use function count;
use function filter_var;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function substr;
use InvalidArgumentException;


/**
 * String format, UTF-8 length and delimiter-safe regex helpers for
 * `Validation\Schema`.
 *
 * Supported formats: `uuid`, `date` (RFC 3339 full-date with calendar
 * validation), `date-time` (RFC 3339), `email`, `uri` (RFC 3986, pure
 * linear string scan with zero PCRE backtracking), `ipv4` and `ipv6`.
 * All formats reject NUL bytes and trailing newlines.
 */
final class Formats
{
   /**
    * Supported JSON Schema `format` names.
    *
    * @var array<string,true>
    */
   private const array SUPPORTED = [
      'uuid' => true,
      'date' => true,
      'date-time' => true,
      'email' => true,
      'uri' => true,
      'ipv4' => true,
      'ipv6' => true,
   ];
   /** C0 controls, space and DEL — forbidden inside emails. */
   private const string EMAIL_FORBIDDEN =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x20\x7F";
   /** ASCII hexadecimal digits for RFC 3986 `%XX` and IPvFuture validation. */
   private const string HEX = '0123456789ABCDEFabcdef';
   /** Printable ASCII bytes permitted in an RFC 3986 URI (excludes controls, space, DEL and `"<>\\^`{|}`). */
   private const string URI_ALLOWED =
      "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~:/?#[]@!$&'()*+,;=%";
   /** RFC 3986 §3.1 scheme continuation bytes. */
   private const string URI_SCHEME =
      'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+.-';
   /** RFC 3986 §3.2.1 userinfo allowed bytes (`%` already validated as `%XX`). */
   private const string URI_USERINFO =
      "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=:%";
   /** RFC 3986 §3.2.2 reg-name allowed bytes (`%` already validated as `%XX`). */
   private const string URI_HOST =
      "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=%";
   /** RFC 3986 §3.2.2 IPvFuture tail bytes (`unreserved / sub-delims / ":"`). */
   private const string URI_FUTURE_TAIL =
      "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=:";
   /** Bounded cache entry count for compiled PCRE patterns (prevents worker growth). */
   private const int CACHE_LIMIT = 512;
   /** Maximum single pattern byte length eligible for caching. */
   private const int CACHE_MAX_PATTERN_BYTES = 1024;
   /** Maximum aggregate compiled bytes kept in the worker-local cache. */
   private const int CACHE_MAX_BYTES = 262_144;


   /**
    * Whether `$format` is a supported `format` keyword value.
    */
   public static function recognize (string $format): bool
   {
      // :
      return isset(self::SUPPORTED[$format]);
   }

   /**
    * Compile a JSON Schema ECMA-262 `pattern` into a delimiter-safe PCRE regex.
    *
    * Uses `~` as delimiter with a backslash-parity escape pass so unescaped
    * `/`, `\/`, `~`, `\~`, `\\~` and `#` all compile accurately, and appends
    * `uD` for UTF-8 codepoint matching without `$` matching before a trailing
    * newline.
    *
    * @throws InvalidArgumentException When the pattern is invalid UTF-8,
    *                                  contains NUL bytes or fails PCRE compilation.
    */
   public static function compile (string $pattern): string
   {
      /** @var array<string,string> $cache */
      static $cache = [];
      static $cachedBytes = 0;

      // ?: Cached compiled pattern
      if (isset($cache[$pattern])) {
         return $cache[$pattern];
      }

      // ? Reject NUL bytes and invalid UTF-8 upfront
      if (str_contains($pattern, "\0")) {
         throw new InvalidArgumentException('JSON Schema pattern must not contain NUL bytes.');
      }
      if (preg_match('//u', $pattern) !== 1) {
         throw new InvalidArgumentException('JSON Schema pattern must be valid UTF-8.');
      }

      // @@ Escape unescaped `~` while preserving already-escaped `\~` and backslash pairs
      $escaped = '';
      $length = strlen($pattern);
      $backslashes = 0;

      for ($index = 0; $index < $length; $index++) {
         $character = $pattern[$index];

         if ($character === '\\') {
            $backslashes++;
            $escaped .= '\\';

            continue;
         }

         if ($character === '~' && ($backslashes & 1) === 0) {
            $escaped .= '\\~';
         }
         else {
            $escaped .= $character;
         }

         $backslashes = 0;
      }

      // ? A trailing odd backslash would escape the closing delimiter
      if (($backslashes & 1) === 1) {
         throw new InvalidArgumentException("Invalid JSON Schema pattern: {$pattern}.");
      }

      $compiled = "~{$escaped}~uD";

      // ? Probe compilation on empty string — syntax errors throw fail-closed
      if (@preg_match($compiled, '') === false) {
         throw new InvalidArgumentException("Invalid JSON Schema pattern: {$pattern}.");
      }

      // @ Cache short patterns within strict entry and byte caps
      if ($length <= self::CACHE_MAX_PATTERN_BYTES) {
         $entryBytes = $length + strlen($compiled);
         if (count($cache) >= self::CACHE_LIMIT || $cachedBytes + $entryBytes > self::CACHE_MAX_BYTES) {
            $cache = [];
            $cachedBytes = 0;
         }
         $cache[$pattern] = $compiled;
         $cachedBytes += $entryBytes;
      }

      // :
      return $compiled;
   }

   /**
    * Test whether `$value` matches a JSON Schema `pattern`.
    *
    * Returns `true` on match, `false` on non-match, or `null` when PCRE fails
    * at runtime (`PREG_BACKTRACK_LIMIT_ERROR`, `PREG_RECURSION_LIMIT_ERROR`,
    * invalid UTF-8 in `$value`), so callers can abort fail-closed without
    * inverting errors inside `not`/`if`/`anyOf`/`oneOf`/`contains`.
    *
    * @throws InvalidArgumentException When `$pattern` itself is invalid.
    */
   public static function match (string $pattern, string $value): null|bool
   {
      $compiled = self::compile($pattern);
      $matched = @preg_match($compiled, $value);

      // :
      return $matched === false ? null : ($matched === 1);
   }

   /**
    * Count Unicode code points in `$value`, or return `null` on invalid UTF-8.
    *
    * Pure PHP + PCRE: requires neither `ext-mbstring` nor `ext-iconv`.
    */
   public static function measure (string $value): null|int
   {
      // ?: Pure ASCII fast path (exact `=== 0` so PCRE errors never skip UTF-8 check)
      if (preg_match('/[\x80-\xFF]/', $value) === 0) {
         return strlen($value);
      }

      $length = @preg_match_all('/./su', $value);

      // :
      return $length === false ? null : $length;
   }

   /**
    * Validate `$value` against a supported JSON Schema `format`.
    *
    * @throws InvalidArgumentException When `$format` is not supported.
    */
   public static function check (string $format, string $value): bool
   {
      // ? Unknown format fails closed at schema level and direct call
      if (isset(self::SUPPORTED[$format]) === false) {
         throw new InvalidArgumentException("Unsupported JSON Schema format: {$format}.");
      }

      // ? No supported format permits NUL bytes
      if (str_contains($value, "\0")) {
         return false;
      }

      // :
      return match ($format) {
         'uuid' => preg_match(
            '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/',
            $value
         ) === 1,
         'date' => self::parse($value, false),
         'date-time' => self::parse($value, true),
         'email' => strcspn($value, self::EMAIL_FORBIDDEN) === strlen($value)
            && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
         'uri' => self::inspect($value),
         'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
         'ipv6' => str_contains($value, '%') === false
            && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
      };
   }

   /**
    * Validate RFC 3339 `date` (`YYYY-MM-DD`) or `date-time` with calendar and
    * leap-second verification.
    */
   private static function parse (string $value, bool $time): bool
   {
      if ($time === false) {
         if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $matches) !== 1) {
            return false;
         }

         $year = (int) $matches[1];
         $month = (int) $matches[2];
         $day = (int) $matches[3];

         // : Year 0000 is proleptic Gregorian leap year (same rule as 2000)
         return checkdate($month, $day, $year === 0 ? 2000 : $year);
      }

      // @ RFC 3339 §5.6 full-date ("T" / "t") full-time
      $matched = preg_match(
         '/\A(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:([Zz])|([+-])(\d{2}):(\d{2}))\z/',
         $value,
         $matches,
         PREG_UNMATCHED_AS_NULL
      );
      if ($matched !== 1) {
         return false;
      }

      $year = (int) $matches[1];
      $month = (int) $matches[2];
      $day = (int) $matches[3];
      $hour = (int) $matches[4];
      $minute = (int) $matches[5];
      $second = (int) $matches[6];

      if (checkdate($month, $day, $year === 0 ? 2000 : $year) === false) {
         return false;
      }
      if ($hour > 23 || $minute > 59 || $second > 60) {
         return false;
      }

      $offsetMinutes = 0;
      if ($matches[7] === null) {
         $offsetHour = (int) $matches[9];
         $offsetMinute = (int) $matches[10];
         if ($offsetHour > 23 || $offsetMinute > 59) {
            return false;
         }

         $offsetMinutes = $offsetHour * 60 + $offsetMinute;
         if ($matches[8] === '-') {
            $offsetMinutes = -$offsetMinutes;
         }
      }

      // ? RFC 3339 §5.7: leap second `:60` is valid only at 23:59 UTC
      if ($second === 60) {
         $utcMinutes = (($hour * 60 + $minute - $offsetMinutes) % 1440 + 1440) % 1440;

         return $utcMinutes === 23 * 60 + 59;
      }

      // :
      return true;
   }

   /**
    * Validate an RFC 3986 URI (hierarchical or opaque) via pure linear string
    * scanning — zero PCRE backtracking and zero PCRE recursion risk.
    */
   private static function inspect (string $URI): bool
   {
      $length = strlen($URI);

      // ? Non-empty printable ASCII within the RFC 3986 allowed character set
      if ($length === 0 || strspn($URI, self::URI_ALLOWED) !== $length) {
         return false;
      }

      // ? Every `%` must introduce two hexadecimal digits
      $offset = 0;
      while (($percent = strpos($URI, '%', $offset)) !== false) {
         if ($percent + 2 >= $length || strspn($URI, self::HEX, $percent + 1, 2) !== 2) {
            return false;
         }
         $offset = $percent + 3;
      }

      // @ Scheme (`ALPHA *( ALPHA / DIGIT / "+" / "-" / "." ) ":"`)
      $colon = strpos($URI, ':');
      if ($colon === false || $colon === 0) {
         return false;
      }
      $lead = $URI[0];
      if (($lead < 'A' || $lead > 'Z') && ($lead < 'a' || $lead > 'z')) {
         return false;
      }
      if ($colon > 1 && strspn($URI, self::URI_SCHEME, 1, $colon - 1) !== $colon - 1) {
         return false;
      }

      $rest = substr($URI, $colon + 1);
      // ? Bare `scheme:` with nothing after `:`
      if ($rest === '') {
         return false;
      }

      // @ Fragment (`#...`, no second raw `#` per §3.5 and no stray `[`/`]`)
      $hash = strpos($rest, '#');
      if ($hash !== false) {
         $fragment = substr($rest, $hash + 1);
         $rest = substr($rest, 0, $hash);
         if (strcspn($fragment, '#[]') !== strlen($fragment)) {
            return false;
         }
      }

      // @ Query (`?...`, no stray `[`/`]`)
      $question = strpos($rest, '?');
      if ($question !== false) {
         $query = substr($rest, $question + 1);
         $rest = substr($rest, 0, $question);
         if (strcspn($query, '[]') !== strlen($query)) {
            return false;
         }
      }

      // ?: Opaque / path-only URI (no `//authority`)
      if (str_starts_with($rest, '//') === false) {
         return strcspn($rest, '[]') === strlen($rest);
      }

      // @ Hierarchical authority + path
      $afterSlashes = substr($rest, 2);
      $slash = strpos($afterSlashes, '/');
      if ($slash === false) {
         $authority = $afterSlashes;
         $path = '';
      }
      else {
         $authority = substr($afterSlashes, 0, $slash);
         $path = substr($afterSlashes, $slash);
      }

      if (strcspn($path, '[]') !== strlen($path)) {
         return false;
      }

      // ! Optional userinfo
      $userinfo = null;
      $hostPort = $authority;
      $at = strpos($authority, '@');
      if ($at !== false) {
         $userinfo = substr($authority, 0, $at);
         $hostPort = substr($authority, $at + 1);

         if (strspn($userinfo, self::URI_USERINFO) !== strlen($userinfo)) {
            return false;
         }
      }

      // @ IP-literal host (`[IPv6]` or `[vN.IPvFuture]` / `[VN.IPvFuture]` per RFC 3986 §3.2.2)
      if (str_starts_with($hostPort, '[')) {
         $close = strpos($hostPort, ']');
         if ($close === false) {
            return false;
         }

         $literal = substr($hostPort, 1, $close - 1);
         $tail = substr($hostPort, $close + 1);
         if ($tail !== '') {
            if ($tail[0] !== ':' || strspn($tail, '0123456789', 1) !== strlen($tail) - 1) {
               return false;
            }
         }

         if (str_contains($literal, '%') === false && filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return true;
         }

         // # IPvFuture (`("v" / "V") 1*HEXDIG "." 1*( unreserved / sub-delims / ":" )`)
         if ($literal === '' || ($literal[0] !== 'v' && $literal[0] !== 'V')) {
            return false;
         }
         $dot = strpos($literal, '.');
         if ($dot === false || $dot < 2 || $dot + 1 >= strlen($literal)) {
            return false;
         }
         if (strspn($literal, self::HEX, 1, $dot - 1) !== $dot - 1) {
            return false;
         }

         return strspn($literal, self::URI_FUTURE_TAIL, $dot + 1) === strlen($literal) - $dot - 1;
      }

      // @ Registered name / IPv4 + optional port
      if (strcspn($hostPort, '[]@') !== strlen($hostPort)) {
         return false;
      }

      $portColon = strrpos($hostPort, ':');
      $host = $portColon === false ? $hostPort : substr($hostPort, 0, $portColon);
      $port = $portColon === false ? null : substr($hostPort, $portColon + 1);

      if ($port !== null && strspn($port, '0123456789') !== strlen($port)) {
         return false;
      }
      if ($host === '' && ($userinfo !== null || $port !== null || $path === '')) {
         return false;
      }

      // :
      return strspn($host, self::URI_HOST) === strlen($host);
   }
}
