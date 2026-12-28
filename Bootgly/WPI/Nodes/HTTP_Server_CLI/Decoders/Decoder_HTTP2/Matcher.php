<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;


use function array_slice;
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
 * routes registered with `Router::route(..., stream: true)` dispatch and
 * pull-stream their request bodies incrementally before `END_STREAM`.
 *
 * Built automatically by `Router::warm()` via `Matcher::compile()` with full
 * precedence and grammar parity against `Router::resolve()` (including static
 * shadow entries, segment-bucketed dynamic routes, inline/pre-set regex
 * constraints, and catch-all routes), and also constructible directly from
 * canonical Router pattern strings (`new Matcher(['POST /upload', ...])`).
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
   /**
    * Static paths keyed by method (`''` = any method): `true` = streamed,
    * `false` = buffered route shadowing a broader streamed entry.
    *
    * @var array<string, array<string, bool>>
    */
   private array $static = [];
   /**
    * Dynamic routes partitioned by first literal segment (`''` = param-first)
    * and segment count (`0` = catch-all), matching `Router::$dynamicCache`.
    *
    * @var array<string, array<int, array<int, array{
    *    methods: array<int, string>,
    *    prefix: null|string,
    *    prefixLength: int,
    *    regex: null|string,
    *    stream: bool
    * }>>>
    */
   private array $dynamic = [];
   /**
    * Catch-all (`/*`) method filter: `null` = no streamed catch-all,
    * `[]` = method-agnostic catch-all, non-empty list = specific methods.
    *
    * @var null|array<int, string>
    */
   private null|array $catchAll = null;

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
   public function __construct (array $patterns = [])
   {
      if ($patterns === []) {
         return;
      }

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

         // ?: Generic catch-all (`/*`)
         if ($path === '/*') {
            if ($methods === []) {
               $this->catchAll = [];
            }
            else if ($this->catchAll !== []) {
               $this->catchAll ??= [];
               foreach ($methods as $method) {
                  if (in_array($method, $this->catchAll, true) === false) {
                     $this->catchAll[] = $method;
                  }
               }
            }
            continue;
         }

         $this->hasDynamic = true;

         // ?: Simple literal-prefix wildcard (`/prefix/*`)
         if (str_contains($path, ':') === false) {
            $prefix = substr($path, 0, -1); // keeps trailing `/`
            $slash = strpos($prefix, '/', 1);
            $firstSeg = $slash !== false ? substr($prefix, 1, $slash - 1) : substr($prefix, 1);
            $this->dynamic[$firstSeg][0][] = [
               'methods' => $methods,
               'prefix' => $prefix,
               'prefixLength' => strlen($prefix),
               'regex' => null,
               'stream' => true,
            ];
            continue;
         }

         // @ Parameterized route compiled into Router-equivalent segment buckets
         $parts = explode('/', substr($path, 1));
         $firstSeg = $parts[0][0] === ':' ? '' : $parts[0];
         $lastIndex = count($parts) - 1;

         // ?: Pure literal-prefix trailing catch-all (`/:path*` or `/prefix/:path*`)
         $purePrefixCatchAll = $parts[$lastIndex][0] === ':' && str_ends_with($parts[$lastIndex], '*');
         if ($purePrefixCatchAll) {
            for ($i = 0; $i < $lastIndex; $i++) {
               if ($parts[$i][0] === ':') {
                  $purePrefixCatchAll = false;
                  break;
               }
            }
         }
         if ($purePrefixCatchAll) {
            $prefix = $lastIndex === 0
               ? '/'
               : '/' . implode('/', array_slice($parts, 0, -1)) . '/';
            $this->dynamic[$firstSeg][0][] = [
               'methods' => $methods,
               'prefix' => $prefix,
               'prefixLength' => strlen($prefix),
               'regex' => null,
               'stream' => true,
            ];
            continue;
         }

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
         $segCount = $wildcard ? 0 : count($parts);
         $this->dynamic[$firstSeg][$segCount][] = [
            'methods' => $methods,
            'prefix' => null,
            'prefixLength' => 0,
            'regex' => "#\A/{$joined}\z#D",
            'stream' => true,
         ];
      }
   }

   /**
    * Build a compiled matcher directly from `Router::warm()`'s resolved tables,
    * preserving exact `Router::resolve()` precedence (including buffered
    * routes that shadow broader streamed dynamic or catch-all entries).
    *
    * @param array<string, array<string, bool>> $static
    * @param array<string, array<int, array<int, array{
    *    methods: array<int, string>,
    *    prefix: null|string,
    *    prefixLength: int,
    *    regex: null|string,
    *    stream: bool
    * }>>> $dynamic
    * @param null|array<int, string> $catchAll
    */
   public static function compile (
      array $static,
      array $dynamic,
      null|array $catchAll
   ): self
   {
      $Matcher = new self;
      $Matcher->static = $static;
      $Matcher->agnostic = isSet($static['']);
      $Matcher->dynamic = $dynamic;
      $Matcher->hasDynamic = $dynamic !== [];
      $Matcher->catchAll = $catchAll;

      // :
      return $Matcher;
   }

   /**
    * Validate raw route pattern strings.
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
               "Streamed route pattern entry #{$index} must be a non-empty route pattern string."
            );
         }
         if (strcspn($pattern, self::CTLS) !== strlen($pattern)) {
            throw new InvalidArgumentException(
               "Streamed route pattern entry #{$index} contains control characters."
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
                  "Streamed route pattern '{$pattern}' has an invalid method/path layout."
               );
            }

            foreach (explode('|', $methodSpec) as $method) {
               if (isSet(self::METHODS[$method]) === false) {
                  throw new InvalidArgumentException(
                     "Streamed route pattern '{$pattern}' names unsupported HTTP method '{$method}'."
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
               "Streamed route pattern '{$pattern}' must specify an absolute path without query, fragment, or whitespace."
            );
         }

         // @ Normalize trailing slash (keep root `/`)
         if (strlen($path) > 1 && $path[-1] === '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
               throw new InvalidArgumentException(
                  "Streamed route pattern '{$pattern}' contains empty path segments."
               );
            }
         }

         if ($path !== '/') {
            $segments = explode('/', substr($path, 1));
            $lastIndex = count($segments) - 1;
            foreach ($segments as $segIndex => $segment) {
               if ($segment === '') {
                  throw new InvalidArgumentException(
                     "Streamed route pattern '{$pattern}' contains an empty path segment."
                  );
               }
               if ($segment === '*') {
                  if ($segIndex !== $lastIndex) {
                     throw new InvalidArgumentException(
                        "Streamed route pattern '{$pattern}' allows wildcard `*` only as the final segment."
                     );
                  }
                  continue;
               }
               if ($segment[0] === ':') {
                  $spec = substr($segment, 1);
                  if (str_contains($spec, ':')) {
                     throw new InvalidArgumentException(
                        "Streamed route pattern '{$pattern}' uses unsupported parameter syntax '{$segment}'; use canonical Router syntax `:name<type>` (e.g. `:id<int>`)."
                     );
                  }
                  if (str_ends_with($spec, '*')) {
                     if ($segIndex !== $lastIndex) {
                        throw new InvalidArgumentException(
                           "Streamed route pattern '{$pattern}' allows catch-all param '{$segment}' only as the final segment."
                        );
                     }
                     $paramName = substr($spec, 0, -1);
                     if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $paramName) !== 1) {
                        throw new InvalidArgumentException(
                           "Streamed route pattern '{$pattern}' has an invalid catch-all parameter name '{$segment}'."
                        );
                     }
                     continue;
                  }
                  if (str_contains($spec, '*')) {
                     throw new InvalidArgumentException(
                        "Streamed route pattern '{$pattern}' allows `*` only as a trailing catch-all modifier on a parameter (`:name*`)."
                     );
                  }
                  if (str_ends_with($spec, '>') && ($angle = strpos($spec, '<')) !== false) {
                     $paramName = substr($spec, 0, $angle);
                     $constraint = substr($spec, $angle + 1, -1);
                     if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $paramName) !== 1) {
                        throw new InvalidArgumentException(
                           "Streamed route pattern '{$pattern}' has an invalid parameter name '{$segment}'."
                        );
                     }
                     if (isSet(self::CONSTRAINTS[$constraint]) === false) {
                        throw new InvalidArgumentException(
                           "Streamed route pattern '{$pattern}' has an unknown parameter constraint '<{$constraint}>'."
                        );
                     }
                     continue;
                  }
                  if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $spec) !== 1) {
                     throw new InvalidArgumentException(
                        "Streamed route pattern '{$pattern}' has an invalid parameter segment '{$segment}'."
                     );
                  }
                  continue;
               }
               if (str_contains($segment, '*')) {
                  throw new InvalidArgumentException(
                     "Streamed route pattern '{$pattern}' allows wildcard `*` only as a standalone final segment."
                  );
               }
               if (str_contains($segment, ':')) {
                  throw new InvalidArgumentException(
                     "Streamed route pattern '{$pattern}' has a misplaced colon in segment '{$segment}'."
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

      // 1. O(1) static path lookup (method-specific shadows agnostic;
      //    RFC 9110 §9.3.2: on HEAD, match explicit HEAD first; otherwise
      //    resolve identically to GET — explicit GET before method-less)
      $hit = $this->static[$method][$path] ?? null;
      if ($hit !== null) {
         return $hit;
      }
      if ($method === 'HEAD') {
         $hit = $this->static['GET'][$path] ?? null;
         if ($hit !== null) {
            return $hit;
         }
      }
      if ($this->agnostic) {
         $hit = $this->static[''][$path] ?? null;
         if ($hit !== null) {
            return $hit;
         }
      }

      // 2. Dynamic / wildcard lookup (same bucket precedence and explicit-HEAD
      //    before GET-parity resolution as Router::resolve())
      if ($this->hasDynamic && $path !== '' && $path !== '/') {
         $slash = strpos($path, '/', 1);
         $first = $slash !== false ? substr($path, 1, $slash - 1) : substr($path, 1);
         $segCount = substr_count($path, '/');
         $isHead = $method === 'HEAD';
         /** @var null|bool $headFallback */
         $headFallback = null;

         for ($bucketIdx = 0; $bucketIdx < 2; $bucketIdx++) {
            $segBucket = $bucketIdx === 0
               ? ($this->dynamic[$first] ?? null)
               : ($this->dynamic[''] ?? null);
            if ($segBucket === null) {
               continue;
            }

            for ($scIdx = 0; $scIdx < 2; $scIdx++) {
               $bucket = $scIdx === 0
                  ? ($segBucket[$segCount] ?? null)
                  : ($segBucket[0] ?? null);
               if ($bucket === null) {
                  continue;
               }

               foreach ($bucket as $entry) {
                  $fallback = false;
                  $methods = $entry['methods'];
                  if ($isHead) {
                     if ($methods === [] || in_array('HEAD', $methods, true) === false) {
                        if (
                           $headFallback === null
                           && ($methods === [] || in_array('GET', $methods, true))
                        ) {
                           $fallback = true;
                        }
                        else {
                           continue;
                        }
                     }
                     else if ($headFallback !== null && in_array('GET', $methods, true)) {
                        continue;
                     }
                  }
                  else if ($methods !== [] && in_array($method, $methods, true) === false) {
                     continue;
                  }

                  if ($entry['prefix'] !== null) {
                     if (
                        strlen($path) > $entry['prefixLength']
                        && str_starts_with($path, $entry['prefix'])
                        && str_contains($path, "\n") === false
                     ) {
                        if ($fallback) {
                           $headFallback = $entry['stream'];
                           continue;
                        }
                        return $entry['stream'];
                     }
                     continue;
                  }

                  if ($entry['regex'] !== null && preg_match($entry['regex'], $path) === 1) {
                     if ($fallback) {
                        $headFallback = $entry['stream'];
                        continue;
                     }
                     return $entry['stream'];
                  }
               }
            }
         }

         if ($headFallback !== null) {
            return $headFallback;
         }
      }

      // 3. Catch-all (`/*`) fallback
      if ($this->catchAll !== null) {
         return $this->catchAll === []
            || in_array($method, $this->catchAll, true)
            || ($method === 'HEAD' && in_array('GET', $this->catchAll, true));
      }

      // :
      return false;
   }
}
