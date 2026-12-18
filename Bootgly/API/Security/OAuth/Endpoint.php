<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth;


use function explode;
use function preg_match;
use function rawurldecode;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Data\URI;


/**
 * Strict OAuth 2.1 URI validation, RFC 8707 canonicalization, RFC 9728 §3.3
 * resource matching and RFC 9728 / RFC 8414 well-known URI derivation.
 *
 * Every URI accepted here is absolute and hierarchical, carries no userinfo
 * and no fragment (`#`), and contains no dot-segments (`.` or `..`) in its
 * path. HTTPS is mandatory unless `$insecure` explicitly allows `http://`
 * (or the URI is an RFC 8252 loopback redirect URI `http://127.0.0.1` /
 * `http://[::1]`).
 */
final class Endpoint
{
   /** Strict DNS registered hostname or IPv4 literal (no percent-encoding, sub-delims, leading dot, or `..`). */
   private const string HOSTNAME = '/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*\.?$/D';
   /** Maximum iterative percent-decoding passes on a path segment. */
   private const int DECODE_PASSES = 4;
   /**
    * Canonicalize an RFC 8707 target resource identifier.
    *
    * Lowercases scheme and host, removes any trailing dot on a registered
    * hostname, omits default ports (`:443` for `https`, `:80` for `http`),
    * normalizes a bare root path `/` to empty, and preserves non-root paths
    * and queries verbatim (case-sensitive). Fragments, userinfo and dot-segments
    * are refused.
    *
    * @throws InvalidArgumentException When the URI is not a valid RFC 8707 resource identifier.
    */
   public static function normalize (#[SensitiveParameter] string $URI, bool $insecure = false): string
   {
      // !
      $Parsed = self::parse($URI, $insecure, query: true, loopback: false);
      if ($Parsed === null) {
         throw new InvalidArgumentException('OAuth resource URI must be an absolute HTTPS URI without userinfo, fragment, or dot-segments.');
      }

      // :
      return self::compose($Parsed, dropRootSlash: true);
   }

   /**
    * Validate an OAuth 2.1 endpoint or issuer URI and return it unchanged.
    *
    * Enforces absolute `https://` (or `http://` when `$insecure`), no userinfo,
    * no fragment, no dot-segments, and (when `$query === false`, e.g. RFC 8414
    * `issuer` identifiers) no query component.
    *
    * @throws InvalidArgumentException When the URI is invalid.
    */
   public static function validate (#[SensitiveParameter] string $URI, bool $insecure = false, bool $query = true): string
   {
      // !
      $Parsed = self::parse($URI, $insecure, query: $query, loopback: false);
      if ($Parsed === null) {
         $detail = $query
            ? 'an absolute HTTPS URI without userinfo, fragment, or dot-segments'
            : 'an absolute HTTPS URI without userinfo, query, fragment, or dot-segments';

         throw new InvalidArgumentException("OAuth URI must be {$detail}.");
      }

      // :
      return $URI;
   }

   /**
    * Validate an OAuth 2.1 `redirect_uri` (OAuth 2.1 §8.4.2 / RFC 8252 §7.3).
    *
    * Accepts `https://` URIs and native-app loopback `http://127.0.0.1[:port]`
    * / `http://[::1][:port]` URIs (plus arbitrary `http://` when `$insecure`),
    * refusing userinfo, fragments and dot-segments.
    *
    * @throws InvalidArgumentException When the redirect URI is invalid.
    */
   public static function redirect (#[SensitiveParameter] string $URI, bool $insecure = false): string
   {
      // !
      $Parsed = self::parse($URI, $insecure, query: true, loopback: true);
      if ($Parsed === null) {
         throw new InvalidArgumentException('OAuth redirect URI must be HTTPS or loopback HTTP without userinfo, fragment, or dot-segments.');
      }

      // :
      return $URI;
   }

   /**
    * Check RFC 9728 §3.3 protected-resource `resource` identity match.
    *
    * Compares the metadata document's `resource` value (`$actual`) against the
    * requested protected resource URL (`$expected`) exactly apart from a single
    * trailing slash (no case folding, no default-port normalization). When
    * `$root` is true (document came from the root `/.well-known/oauth-protected-resource`
    * fallback), the exact origin (`scheme://host[:port]`) of `$expected` is
    * accepted as well.
    */
   public static function match (
      #[SensitiveParameter] string $expected,
      #[SensitiveParameter] string $actual,
      bool $root = false,
      bool $insecure = false
   ): bool
   {
      // ? Both must be valid resource URIs under the active scheme policy
      $Expected = self::parse($expected, $insecure, query: true, loopback: false);
      $Actual = self::parse($actual, $insecure, query: true, loopback: false);
      if ($Expected === null || $Actual === null) {
         return false;
      }

      // ? Exact match apart from an optional single trailing slash on the path (no query folding)
      if (self::trim($expected) === self::trim($actual)) {
         return true;
      }

      // ?: Root fallback may advertise the exact origin of the requested URL
      if ($root) {
         $origin = self::extract($expected);
         if ($origin !== null && self::trim($actual) === $origin) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Build the RFC 9728 §3.1 protected-resource metadata well-known candidate URIs.
    *
    * When the resource has a non-root path or a query component, returns the
    * path/query-inserted candidate first
    * (`/.well-known/oauth-protected-resource<path>[?<query>]`, `root: false`)
    * followed by the root fallback (`/.well-known/oauth-protected-resource`,
    * `root: true`). Otherwise returns only the root candidate (`root: true`).
    *
    * @return list<array{URI:string,root:bool}>
    *
    * @throws InvalidArgumentException When `$resource` is not a valid resource URI.
    */
   public static function discover (#[SensitiveParameter] string $resource, bool $insecure = false): array
   {
      // !
      $Parsed = self::parse($resource, $insecure, query: true, loopback: false);
      if ($Parsed === null) {
         throw new InvalidArgumentException('OAuth protected resource URI is invalid.');
      }

      $origin = self::format($Parsed);
      $path = $Parsed->path === '/' ? '' : $Parsed->path;
      $query = $Parsed->query === null ? '' : "?{$Parsed->query}";
      $candidates = [];

      // @ Path/query-inserted well-known candidate (RFC 9728 §3.1)
      if ($path !== '' || $query !== '') {
         $candidates[] = [
            'URI' => "{$origin}/.well-known/oauth-protected-resource{$path}{$query}",
            'root' => false,
         ];
      }

      // @ Root well-known fallback
      $candidates[] = [
         'URI' => "{$origin}/.well-known/oauth-protected-resource",
         'root' => true,
      ];

      // :
      return $candidates;
   }

   /**
    * Build the RFC 8414 §3 (+ OIDC Discovery fallback) authorization-server
    * metadata candidate URIs for an issuer identifier.
    *
    * @return list<string>
    *
    * @throws InvalidArgumentException When `$issuer` is not a valid RFC 8414 issuer URI.
    */
   public static function locate (#[SensitiveParameter] string $issuer, bool $insecure = false): array
   {
      // !
      $Parsed = self::parse($issuer, $insecure, query: false, loopback: false);
      if ($Parsed === null) {
         throw new InvalidArgumentException('OAuth issuer URI must be an absolute HTTPS URI without userinfo, query, fragment, or dot-segments.');
      }

      $origin = self::format($Parsed);
      $path = rtrim($Parsed->path, '/');

      // ?: Path-less issuer
      if ($path === '') {
         return [
            "{$origin}/.well-known/oauth-authorization-server",
            "{$origin}/.well-known/openid-configuration",
         ];
      }

      // : Path-bearing issuer (RFC 8414 §3 insertion, OIDC insertion, OIDC append)
      return [
         "{$origin}/.well-known/oauth-authorization-server{$path}",
         "{$origin}/.well-known/openid-configuration{$path}",
         "{$origin}{$path}/.well-known/openid-configuration",
      ];
   }

   /**
    * Parse and strictly validate a candidate OAuth URI.
    */
   private static function parse (#[SensitiveParameter] string $raw, bool $insecure, bool $query, bool $loopback): null|URI
   {
      // ? Fragments are explicitly forbidden across RFC 8707, RFC 8414, RFC 9728 and OAuth 2.1
      if ($raw === '' || str_contains($raw, '#')) {
         return null;
      }

      $Parsed = URI::parse($raw);
      if ($Parsed === null) {
         return null;
      }

      // ? Userinfo is never permitted in OAuth URIs
      if ($Parsed->userinfo !== null) {
         return null;
      }
      // ? Query forbidden on RFC 8414 issuer identifiers
      if ($query === false && $Parsed->query !== null) {
         return null;
      }
      // ? Refuse percent-encoded, sub-delim or malformed non-IPv6 hostnames
      if (str_starts_with($Parsed->host, '[') === false && preg_match(self::HOSTNAME, $Parsed->host) !== 1) {
         return null;
      }

      // ? Scheme policy
      $scheme = $Parsed->scheme;
      if ($scheme !== 'https') {
         $allowedLoopback = $loopback
            && $scheme === 'http'
            && ($Parsed->hostname === '127.0.0.1' || $Parsed->hostname === '::1');
         if ($allowedLoopback === false && ($insecure === false || $scheme !== 'http')) {
            return null;
         }
      }

      // ? Refuse literal, single- and multi-encoded dot-segments, encoded slashes/backslashes, NUL and malformed escapes
      if ($Parsed->path !== '') {
         foreach (explode('/', $Parsed->path) as $segment) {
            if (str_contains($segment, '%') && preg_match('/%(?![0-9A-Fa-f]{2})/', $segment) === 1) {
               return null;
            }
            $decoded = $segment;
            for ($pass = 0; $pass <= self::DECODE_PASSES; $pass++) {
               if (
                  $decoded === '.'
                  || $decoded === '..'
                  || str_contains($decoded, '/')
                  || str_contains($decoded, '\\')
                  || str_contains($decoded, "\0")
               ) {
                  return null;
               }
               $next = rawurldecode($decoded);
               if ($next === $decoded) {
                  break;
               }
               if ($pass === self::DECODE_PASSES) {
                  return null;
               }
               $decoded = $next;
            }
         }
      }

      // :
      return $Parsed;
   }

   /**
    * Recompose a parsed URI in canonical form (lowercase scheme/host, no
    * trailing hostname dot, default port omitted).
    */
   private static function compose (URI $Parsed, bool $dropRootSlash): string
   {
      // !
      $host = $Parsed->host;
      if (str_starts_with($host, '[') === false && str_ends_with($host, '.')) {
         $host = substr($host, 0, -1);
      }

      $default = $Parsed->scheme === 'https' ? 443 : 80;
      $port = ($Parsed->port === null || $Parsed->port === $default) ? '' : ":{$Parsed->port}";
      $path = ($dropRootSlash && $Parsed->path === '/') ? '' : $Parsed->path;
      $query = $Parsed->query === null ? '' : "?{$Parsed->query}";

      // :
      return "{$Parsed->scheme}://{$host}{$port}{$path}{$query}";
   }

   /**
    * Build the origin (`scheme://host[:port]`) of a parsed URI, keeping its
    * non-default port.
    */
   private static function format (URI $Parsed): string
   {
      // !
      $default = $Parsed->scheme === 'https' ? 443 : 80;
      $port = ($Parsed->port === null || $Parsed->port === $default) ? '' : ":{$Parsed->port}";

      // :
      return "{$Parsed->scheme}://{$Parsed->host}{$port}";
   }

   /**
    * Extract the verbatim origin (`scheme://authority`) from a validated URI
    * string without case folding or port normalization.
    */
   private static function extract (string $raw): null|string
   {
      // !
      $separator = strpos($raw, '://');
      if ($separator === false) {
         return null;
      }
      $authorityStart = $separator + 3;
      $pathPos = strpos($raw, '/', $authorityStart);
      $queryPos = strpos($raw, '?', $authorityStart);

      $end = strlen($raw);
      if ($pathPos !== false && $pathPos < $end) {
         $end = $pathPos;
      }
      if ($queryPos !== false && $queryPos < $end) {
         $end = $queryPos;
      }

      // :
      return substr($raw, 0, $end);
   }

   /**
    * Drop a single trailing `/` from a URI string when no query is present.
    */
   private static function trim (string $raw): string
   {
      // ?:
      if (str_contains($raw, '?') === false && str_ends_with($raw, '/')) {
         return substr($raw, 0, -1);
      }

      // :
      return $raw;
   }
}
