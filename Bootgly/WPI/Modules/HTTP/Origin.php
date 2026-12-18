<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP;


use function array_values;
use function in_array;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;
use InvalidArgumentException;

use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;


/**
 * Canonical HTTP `Origin` header parsing, validation, normalization and
 * allowlist matching (RFC 6454 / Fetch serialized origin `scheme://host[:port]`).
 *
 * Shared by `WS_Server_CLI\Configs`, `WS_Server_CLI\Handshake` and
 * `WS_Server_CLI\Upgrade` so every WebSocket entry point enforces one grammar
 * and one matching contract.
 */
final class Origin
{
   /** Strict host pattern for configured allowlist entries (ASCII DNS labels or bracketed IPv6). */
   private const string STRICT_PATTERN = '/^([a-z][a-z0-9+.\-]*):\/\/(\[[0-9a-f:.]+\]|[a-z0-9_](?:[a-z0-9_\-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_\-]*[a-z0-9_])?)*\.?)(?::([1-9]\d{0,4}))?$/D';
   /** Browser-sent incoming `Origin` pattern (ASCII printable non-delimiter host token or bracketed IPv6, RFC 6454 non-zero port). */
   private const string INCOMING_PATTERN = '/^([a-z][a-z0-9+.\-]*):\/\/(\[[0-9a-f:.]+\]|[^\x00-\x20\x7f-\xff\/?#@:\[\]\\\\,]+)(?::([1-9]\d{0,4}))?$/D';


   /**
    * Split a serialized origin into its lowercase scheme, RFC 5952 canonical
    * host and port (the scheme's default when absent; `0` when the scheme has
    * none).
    *
    * @param bool $strict Read a configured entry: its host must be ASCII
    *        letters, digits, hyphens and underscores in dot-separated labels
    *        that neither start nor end with a hyphen, or a valid bracketed IPv6
    *        address, with no leading-zero port. Without it (an incoming
    *        `Origin`), any ASCII printable non-delimiter host a browser may
    *        send passes; one that is not matches no listed entry, and an `['*']`
    *        endpoint admits it like any other valid serialized origin.
    *
    * @return null|array{string,string,int} `null` when `$origin` is not a
    *         serialized origin (a path, a trailing slash, userinfo, a query, a
    *         fragment, an out-of-range or leading-zero port, or a host the mode
    *         refuses).
    */
   public static function parse (string $origin, bool $strict = false): null|array
   {
      // ?
      $matched = preg_match(
         $strict ? self::STRICT_PATTERN : self::INCOMING_PATTERN,
         strtolower($origin),
         $Parts
      );
      if ($matched !== 1) {
         return null;
      }

      // !
      $scheme = $Parts[1];
      $host = $Parts[2];
      // ? Validate and RFC 5952-canonicalize bracketed IPv6 literals (reject `[:::]`, `[127.0.0.1]`)
      if ($host[0] === '[') {
         $packed = @inet_pton(substr($host, 1, -1));
         if ($packed === false || strlen($packed) !== 16) {
            return null;
         }

         $canonical = inet_ntop($packed);
         if ($canonical === false) {
            return null;
         }

         $host = "[{$canonical}]";
      }

      $port = isSet($Parts[3])
         ? (int) $Parts[3]
         : self::locate($scheme);
      if (isSet($Parts[3]) && ($port < 1 || $port > 65535)) {
         return null;
      }

      // :
      return [$scheme, $host, $port];
   }

   /**
    * The default port of an origin scheme, or `0` when it has none.
    */
   public static function locate (string $scheme): int
   {
      return match ($scheme) {
         'http' => 80,
         'https' => 443,
         default => 0,
      };
   }

   /**
    * Serialize an origin with its port made explicit (`0` omits it for schemes
    * with no default port).
    */
   public static function serialize (string $scheme, string $host, int $port): string
   {
      // :
      return $port === 0
         ? "{$scheme}://{$host}"
         : "{$scheme}://{$host}:{$port}";
   }

   /**
    * Validate and normalize a configured origin allowlist.
    *
    * Each valid entry is lowercased, RFC 5952-canonicalized for IPv6 hosts,
    * stripped of duplicates while preserving order, and serialized with its
    * default `http`/`https` port made explicit (`https://app.example.com:443`).
    *
    * @param array<mixed> $origins Raw origin entries from configuration.
    * @param bool $wildcard Whether `['*']` alone is accepted to opt out of
    *        same-origin checks (`Upgrade`); `false` refuses `*` completely.
    * @param string $label Context label used in exception messages.
    *
    * @return array<int,string>
    *
    * @throws InvalidArgumentException On any entry that is not a valid serialized origin.
    */
   public static function normalize (array $origins, bool $wildcard = false, string $label = 'origin'): array
   {
      // ? Every origin, alone (only when the caller opts into wildcard support)
      if ($wildcard && array_values($origins) === ['*']) {
         return ['*'];
      }

      // @@
      $normalized = [];
      $seen = [];
      foreach ($origins as $origin) {
         if (is_string($origin) === false) {
            throw new InvalidArgumentException("Every {$label} must be a string.");
         }
         if ($origin === '*') {
            if ($wildcard) {
               throw new InvalidArgumentException("The {$label} '*' must be the only entry.");
            }
            throw new InvalidArgumentException(
               "The {$label} '*' has a wildcard: list each origin (scheme://host[:port]), or leave origins empty to allow any origin."
            );
         }
         if (strtolower($origin) === 'null') {
            throw new InvalidArgumentException("The opaque origin 'null' is always refused: it cannot be allowed.");
         }
         if (str_contains($origin, '*')) {
            $safe = self::redact($origin);
            if ($wildcard) {
               throw new InvalidArgumentException(
                  "The {$label} '{$safe}' has a wildcard: list each origin (scheme://host[:port]); only ['*'] alone allows every origin."
               );
            }
            throw new InvalidArgumentException(
               "The {$label} '{$safe}' has a wildcard: list each origin (scheme://host[:port]) explicitly."
            );
         }
         if (preg_match('/[\x00-\x20\x7f]/', $origin) === 1) {
            $safe = self::redact($origin);
            throw new InvalidArgumentException(
               "The {$label} '{$safe}' has whitespace or a control character: write scheme://host[:port] alone."
            );
         }
         if (preg_match('/[\x80-\xff]/', $origin) === 1) {
            $safe = self::redact($origin);
            throw new InvalidArgumentException(
               "The {$label} '{$safe}' is not ASCII: write its host as a browser sends it (an IDN in punycode, xn--…)."
            );
         }

         $Parts = self::parse($origin, strict: true);
         if ($Parts === null) {
            $safe = self::redact($origin);
            throw new InvalidArgumentException(
               "The {$label} '{$safe}' is not a serialized origin: write scheme://host[:port], with no path, trailing slash or userinfo."
            );
         }

         $serialized = self::serialize(...$Parts);
         if (isSet($seen[$serialized]) === false) {
            $seen[$serialized] = true;
            $normalized[] = $serialized;
         }
      }

      // :
      return $normalized;
   }

   /**
    * Whether an incoming `Origin` header value is admitted by a normalized
    * allowlist (`normalize()`).
    *
    * Absent `Origin` (`null`, non-browser client) is admitted. A repeated
    * header (non-string), the opaque origin `'null'`, or a malformed/empty
    * value is always refused. `['*']` admits every valid serialized origin.
    *
    * @param array<int,string> $allowed Normalized allowlist from `normalize()`.
    */
   public static function admit (mixed $origin, array $allowed): bool
   {
      // ? No Origin: not a browser page
      if ($origin === null) {
         return true;
      }
      // ? A repeated Origin is no origin at all
      if (is_string($origin) === false) {
         return false;
      }
      // ? The opaque origin (a sandboxed frame, a file, a redirect chain)
      if (strtolower($origin) === 'null') {
         return false;
      }

      $Parts = self::parse($origin);
      if ($Parts === null) {
         return false;
      }

      // ? Wildcard allows every valid serialized origin (never `null`)
      if ($allowed === ['*']) {
         return true;
      }

      // :
      return in_array(self::serialize(...$Parts), $allowed, true);
   }

   /**
    * Redact URL userinfo and escape control bytes before interpolating an
    * invalid origin into an exception message.
    */
   private static function redact (string $origin): string
   {
      // :
      return Controls::escape(URI::redact($origin));
   }
}
