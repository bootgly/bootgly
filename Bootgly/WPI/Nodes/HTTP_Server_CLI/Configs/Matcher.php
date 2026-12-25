<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;


use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use InvalidArgumentException;


/**
 * Compiled route-pattern matcher evaluated at HTTP/2 `HEADERS` time so
 * opt-in routes can dispatch and stream their request bodies incrementally
 * before `END_STREAM`.
 *
 * Uses Bootgly's canonical `Router` pattern grammar: exact paths (`'/upload'`),
 * parameterized paths (`'/files/:id'`, `'/files/:id<int>'`,
 * `'/items/:code<alphanum>'`, `'/posts/:slug<slug>'`, `'/blobs/:id<uuid>'`),
 * catch-all tails (`'/ingest/:path*'`, `'/ingest/*'`, `'/*'`), and optional
 * leading HTTP method filters (`'POST /upload'`, `'POST|PUT /files/:id<int>'`).
 *
 * Static paths resolve in O(1) with zero regex execution; dynamic patterns
 * are partitioned by segment count, matching `Router`.
 */
final class Matcher
{
   /** @var array<string, true> */
   private const array METHODS = [
      'GET' => true,
      'POST' => true,
      'PUT' => true,
      'PATCH' => true,
      'DELETE' => true,
      'OPTIONS' => true,
      'HEAD' => true,
   ];
   /** @var array<string, string> */
   private const array CONSTRAINTS = [
      'int' => '[0-9]+',
      'alpha' => '[a-zA-Z]+',
      'alphanum' => '[a-zA-Z0-9]+',
      'slug' => '[a-zA-Z0-9_-]+',
      'uuid' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
   ];
   private const string CTLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";

   // * Data
   /** @var array<string, array<string, true>> Exact static paths keyed by method (`''` = any method). */
   private array $static = [];
   /**
    * Dynamic routes (`:param` / wildcard `*`).
    *
    * @var array<int, array{
    *    methods: array<int, string>,
    *    prefix: null|string,
    *    prefixLength: int,
    *    segments: null|int,
    *    regex: null|string
    * }>
    */
   private array $dynamic = [];

   // * Metadata
   /** Whether any method-agnostic static entry exists. */
   private bool $agnostic = false;
   /** Whether any dynamic entry exists. */
   private bool $hasDynamic = false;


   /**
    * @param array<array-key, mixed> $patterns
    *
    * @throws InvalidArgumentException When any pattern is malformed.
    */
   public function __construct (array $patterns)
   {
      $normalized = self::validate($patterns);

      foreach ($normalized as $entry) {
         $methods = $entry['methods'];
         $path = $entry['path'];

         // ?: Static exact path (no `:` param and no `*` wildcard)
         if (str_contains($path, ':') === false && str_contains($path, '*') === false) {
            if ($methods === []) {
               $this->static[''][$path] = true;
               $this->agnostic = true;
            }
            else {
               foreach ($methods as $method) {
                  $this->static[$method][$path] = true;
               }
            }
            continue;
         }

         $this->hasDynamic = true;

         // ?: Simple literal-prefix wildcard (`/*` or `/prefix/*`)
         if (str_contains($path, ':') === false) {
            $prefix = substr($path, 0, -1); // keeps trailing `/`
            $this->dynamic[] = [
               'methods' => $methods,
               'prefix' => $prefix,
               'prefixLength' => strlen($prefix),
               'segments' => null,
               'regex' => null,
            ];
            continue;
         }

         // @ Parameterized route compiled to an anchored PCRE
         $parts = explode('/', substr($path, 1));
         $regexParts = [];
         $wildcard = false;
         foreach ($parts as $part) {
            if ($part === '*') {
               $wildcard = true;
               $regexParts[] = '.+';
               continue;
            }
            if ($part[0] === ':') {
               $spec = substr($part, 1);
               if (str_ends_with($spec, '*')) {
                  $wildcard = true;
                  $regexParts[] = '.+';
               }
               else if (str_ends_with($spec, '>') && ($angle = strpos($spec, '<')) !== false) {
                  $constraint = substr($spec, $angle + 1, -1);
                  $regexParts[] = self::CONSTRAINTS[$constraint];
               }
               else {
                  $regexParts[] = '[^/]+';
               }
               continue;
            }

            $regexParts[] = preg_quote($part, '#');
         }

         $joined = implode('/', $regexParts);
         $this->dynamic[] = [
            'methods' => $methods,
            'prefix' => null,
            'prefixLength' => 0,
            'segments' => $wildcard ? null : count($parts),
            'regex' => "#\A/{$joined}\z#D",
         ];
      }
   }

   /**
    * Validate raw `$streamedRoutes` configuration entries.
    *
    * @param array<array-key, mixed> $patterns
    *
    * @return list<array{methods: array<int, string>, path: string}>
    *
    * @throws InvalidArgumentException When any entry is invalid.
    */
   public static function validate (array $patterns): array
   {
      $result = [];

      foreach ($patterns as $index => $pattern) {
         if (is_string($pattern) === false || $pattern === '') {
            throw new InvalidArgumentException(
               "`streamedRoutes` entry #{$index} must be a non-empty route pattern string."
            );
         }
         if (strcspn($pattern, self::CTLS) !== strlen($pattern)) {
            throw new InvalidArgumentException(
               "`streamedRoutes` entry #{$index} contains control characters."
            );
         }

         $methods = [];
         $path = $pattern;

         // ? Optional leading method prefix (`POST /upload` or `POST|PUT /upload`)
         $space = strpos($pattern, ' ');
         if ($space !== false) {
            $methodSpec = substr($pattern, 0, $space);
            $path = substr($pattern, $space + 1);
            if ($methodSpec === '' || $path === '' || str_contains($path, ' ')) {
               throw new InvalidArgumentException(
                  "`streamedRoutes` pattern '{$pattern}' has an invalid method/path layout."
               );
            }

            foreach (explode('|', $methodSpec) as $method) {
               if (isSet(self::METHODS[$method]) === false) {
                  throw new InvalidArgumentException(
                     "`streamedRoutes` pattern '{$pattern}' names unsupported HTTP method '{$method}'."
                  );
               }
               if (in_array($method, $methods, true) === false) {
                  $methods[] = $method;
               }
            }
         }

         if (
            $path[0] !== '/'
            || str_contains($path, '?')
            || str_contains($path, '#')
            || str_contains($path, ' ')
         ) {
            throw new InvalidArgumentException(
               "`streamedRoutes` pattern '{$pattern}' must specify an absolute path without query, fragment, or whitespace."
            );
         }

         // @ Normalize trailing slash (keep root `/`)
         if (strlen($path) > 1 && $path[-1] === '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
               throw new InvalidArgumentException(
                  "`streamedRoutes` pattern '{$pattern}' contains empty path segments."
               );
            }
         }

         if ($path !== '/') {
            $segments = explode('/', substr($path, 1));
            $lastIndex = count($segments) - 1;
            foreach ($segments as $segIndex => $segment) {
               if ($segment === '') {
                  throw new InvalidArgumentException(
                     "`streamedRoutes` pattern '{$pattern}' contains an empty path segment."
                  );
               }
               if ($segment === '*') {
                  if ($segIndex !== $lastIndex) {
                     throw new InvalidArgumentException(
                        "`streamedRoutes` pattern '{$pattern}' allows wildcard `*` only as the final segment."
                     );
                  }
                  continue;
               }
               if ($segment[0] === ':') {
                  $spec = substr($segment, 1);
                  if (str_contains($spec, ':')) {
                     throw new InvalidArgumentException(
                        "`streamedRoutes` pattern '{$pattern}' uses unsupported parameter syntax '{$segment}'; use canonical Router syntax `:name<type>` (e.g. `:id<int>`)."
                     );
                  }
                  if (str_ends_with($spec, '*')) {
                     if ($segIndex !== $lastIndex) {
                        throw new InvalidArgumentException(
                           "`streamedRoutes` pattern '{$pattern}' allows catch-all param '{$segment}' only as the final segment."
                        );
                     }
                     $paramName = substr($spec, 0, -1);
                     if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $paramName) !== 1) {
                        throw new InvalidArgumentException(
                           "`streamedRoutes` pattern '{$pattern}' has an invalid catch-all parameter name '{$segment}'."
                        );
                     }
                     continue;
                  }
                  if (str_contains($spec, '*')) {
                     throw new InvalidArgumentException(
                        "`streamedRoutes` pattern '{$pattern}' allows `*` only as a trailing catch-all modifier on a parameter (`:name*`)."
                     );
                  }
                  if (str_ends_with($spec, '>') && ($angle = strpos($spec, '<')) !== false) {
                     $paramName = substr($spec, 0, $angle);
                     $constraint = substr($spec, $angle + 1, -1);
                     if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $paramName) !== 1) {
                        throw new InvalidArgumentException(
                           "`streamedRoutes` pattern '{$pattern}' has an invalid parameter name '{$segment}'."
                        );
                     }
                     if (isSet(self::CONSTRAINTS[$constraint]) === false) {
                        throw new InvalidArgumentException(
                           "`streamedRoutes` pattern '{$pattern}' has an unknown parameter constraint '<{$constraint}>'."
                        );
                     }
                     continue;
                  }
                  if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $spec) !== 1) {
                     throw new InvalidArgumentException(
                        "`streamedRoutes` pattern '{$pattern}' has an invalid parameter segment '{$segment}'."
                     );
                  }
                  continue;
               }
               if (str_contains($segment, '*')) {
                  throw new InvalidArgumentException(
                     "`streamedRoutes` pattern '{$pattern}' allows wildcard `*` only as a standalone final segment."
                  );
               }
               if (str_contains($segment, ':')) {
                  throw new InvalidArgumentException(
                     "`streamedRoutes` pattern '{$pattern}' has a misplaced colon in segment '{$segment}'."
                  );
               }
            }
         }

         $result[] = [
            'methods' => $methods,
            'path' => $path,
         ];
      }

      // :
      return $result;
   }

   /**
    * Match an HTTP method and raw request-target (`:path`) against the compiled patterns.
    */
   public function match (string $method, string $target): bool
   {
      // ! Strip query string and trailing slash to match normalized route paths
      $mark = strpos($target, '?');
      $path = $mark === false ? $target : substr($target, 0, $mark);
      if (strlen($path) > 1 && $path[-1] === '/') {
         $path = rtrim($path, '/');
         if ($path === '') {
            $path = '/';
         }
      }

      // 1. O(1) static path lookup
      if (isSet($this->static[$method][$path])) {
         return true;
      }
      if ($this->agnostic && isSet($this->static[''][$path])) {
         return true;
      }

      // 2. Dynamic / wildcard lookup
      if ($this->hasDynamic === false) {
         return false;
      }

      $segCount = $path === '/' ? 0 : substr_count($path, '/');

      foreach ($this->dynamic as $entry) {
         if ($entry['methods'] !== [] && in_array($method, $entry['methods'], true) === false) {
            continue;
         }

         if ($entry['prefix'] !== null) {
            if (
               $entry['prefixLength'] === 1
               || (strlen($path) > $entry['prefixLength'] && str_starts_with($path, $entry['prefix']))
            ) {
               return true;
            }
            continue;
         }

         if ($entry['segments'] !== null && $entry['segments'] !== $segCount) {
            continue;
         }

         if ($entry['regex'] !== null && preg_match($entry['regex'], $path) === 1) {
            return true;
         }
      }

      // :
      return false;
   }
}
