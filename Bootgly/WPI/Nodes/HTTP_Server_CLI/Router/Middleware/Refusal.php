<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware;


use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_INT_MAX;
use function count;
use function is_callable;
use function is_object;
use function is_string;
use function json_encode;
use function ksort;
use function method_exists;
use function ord;
use function preg_match;
use function property_exists;
use function round;
use function str_ends_with;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;
use Closure;
use WeakMap;

use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Shared HTTP middleware refusal renderer and RFC 9110 §12.5.1 `Accept`
 * JSON-preference negotiator.
 *
 * Keeps `RateLimit` and `CORS` refusals on one canonical path without
 * coupling `WPI` to the `Web` platform:
 * - When a custom `$Fallback` is supplied, the response status is primed to
 *   `$code` before invoking it and normalized back to `$code` on return
 *   (including fresh `Response` instances, rejecting non-`Response` returns,
 *   preserving stamped refusal headers, and tracking deferred work for
 *   `Sealing`), while any exception thrown by `$Fallback` propagates untouched
 *   (letting outer boundaries such as `Web\API\Problems` render it while
 *   keeping headers already stamped on `$Response->Header`).
 * - Otherwise, `Vary: Accept` is emitted and the request's `Accept` header is
 *   negotiated: clients that prefer a specific JSON media range receive an
 *   RFC 9457 `application/problem+json` payload matching `Web\API\Problem`;
 *   all other clients keep the middleware's default text refusal body.
 *
 * @internal Core refusal helper shared by WPI middlewares.
 */
final class Refusal
{
   /** RFC 9457 problem details media type. */
   public const string CONTENT_TYPE = 'application/problem+json';

   /** JSON encoding flags matching `Web\API\Problem`. */
   private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
   /** Hard byte cap on `Accept` header scanning to bound worst-case CPU. */
   private const int MAX_ACCEPT_BYTES = 8192;
   /** Maximum comma-separated media ranges inspected per `Accept` header. */
   private const int MAX_ACCEPT_RANGES = 64;
   /** Maximum `;`-delimited parameters admitted on one media range. */
   private const int MAX_ACCEPT_PARAMS = 16;
   /** RFC 9110 §5.6.2 token characters (`tchar`). */
   private const string TCHAR =
      "!#\$%&'*+-.^_`|~"
      . '0123456789'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
      . 'abcdefghijklmnopqrstuvwxyz';
   /** RFC 9110 §12.4.2 quality value grammar (`0`..`1` with up to 3 decimals). */
   private const string QVALUE = '/^(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D';

   // * Metadata
   /**
    * Deferred refusal entries tracked per exchange (or request) so `Sealing`
    * keeps the refusal status and stamped headers intact on deferred work.
    *
    * @var null|WeakMap<object,array{code:int,headers:array<string,string>,vary:array<int,string>}>
    */
   private static null|WeakMap $Deferred = null;
   /**
    * Active synchronous `$Fallback` refusal context, allowing `Sealing` to see
    * refusals whose `defer()` closure runs to completion before `defer()` returns.
    *
    * @var null|array{code:int,headers:array<string,string>,vary:array<int,string>}
    */
   private static null|array $Active = null;


   /**
    * Answer a middleware refusal via `$Fallback` or `Accept`-negotiated
    * `application/problem+json` / text body.
    *
    * @param object $Request The incoming request (or unit-test double).
    * @param object $Response The response with refusal headers already stamped.
    * @param int $code HTTP status code (e.g. `403`, `429`).
    * @param string $body Plain/default text body when JSON is not preferred.
    * @param null|string $detail Optional RFC 9457 `detail` member (omitted when null).
    * @param null|string $title Optional RFC 9457 `title` member (defaults to HTTP status text).
    * @param null|Closure $Fallback Optional custom refusal callback `fn ($Request, $Response): object`.
    * @param array<string,string> $headers Stamped refusal headers to preserve if `$Fallback` swaps `Response` or defers.
    * @param array<int,string> $vary Stamped `Vary` tokens to preserve if `$Fallback` swaps `Response` or defers.
    */
   public static function respond (
      object $Request,
      object $Response,
      int $code,
      string $body,
      null|string $detail = null,
      null|string $title = null,
      null|Closure $Fallback = null,
      array $headers = [],
      array $vary = []
   ): object
   {
      // ?: Custom refusal callback
      if ($Fallback !== null) {
         self::mark($Response, $code);

         $entry = [
            'code' => $code,
            'headers' => $headers,
            'vary' => $vary,
         ];
         $previous = self::$Active;
         self::$Active = $entry;

         try {
            $Result = $Fallback($Request, $Response);
         }
         finally {
            self::$Active = $previous;
         }

         $Target = (
            is_object($Result)
            && (
               ($Response instanceof Response && $Result instanceof Response)
               || ($Response instanceof Response === false && (method_exists($Result, 'code') || property_exists($Result, 'code')))
            )
         )
            ? $Result
            : $Response;

         if ($Target !== $Response) {
            self::mark($Response, $code);
            self::preserve($Target, $headers, $vary);
         }

         self::mark($Target, $code);

         if ($Target instanceof Response && $Target->deferred) {
            $Key = Exchange::fetch($Request) ?? $Request;
            self::$Deferred ??= new WeakMap;
            self::$Deferred[$Key] = $entry;
         }

         return $Target;
      }

      // ! Negotiated refusal depends on Accept — inform shared caches
      $ResponseHeader = $Response->Header ?? null;
      if (is_object($ResponseHeader) && method_exists($ResponseHeader, 'vary')) {
         $ResponseHeader->vary('Accept');
      }

      // @ Inspect request Accept header
      $RequestHeader = $Request->Header ?? null;
      $accept = (is_object($RequestHeader) && method_exists($RequestHeader, 'get'))
         ? $RequestHeader->get('Accept')
         : null;

      // ! Clear any pre-existing Content-Type (preset/queued/outer middleware)
      //   so JSON refusals always win and text refusals never inherit a stale
      //   Content-Type such as `application/json`.
      if (is_object($ResponseHeader) && method_exists($ResponseHeader, 'remove')) {
         $ResponseHeader->remove('Content-Type');
      }

      if (self::prefer(is_string($accept) ? $accept : null)) {
         if (is_object($ResponseHeader) && method_exists($ResponseHeader, 'set')) {
            $ResponseHeader->set('Content-Type', self::CONTENT_TYPE);
         }

         $payload = self::encode($code, $detail, $title);
      }
      else {
         $payload = $body;
      }

      // : Write refusal status and body while preserving stamped headers
      if (is_callable($Response)) {
         $Result = $Response($code, [], $payload);

         return is_object($Result) ? $Result : $Response;
      }

      return self::mark($Response, $code);
   }

   /**
    * Seal a deferred refusal answer before serialization.
    *
    * Preserves refusal headers stamped prior to `$Fallback` (even if an error
    * boundary swapped the `Response`) and normalizes any accidental 2xx/3xx
    * status (such as `$Response(body: '...')` inside `defer()`) back to `$code`,
    * while allowing explicit 4xx/5xx error statuses (such as `503` Timeout or
    * `500` Catcher answers) to stand.
    */
   public static function seal (Request $Request, Response $Response, int $code): void
   {
      // ? Match either an async deferred refusal (tracked by Exchange) or a
      //   synchronously-completing `defer()` still inside `$Fallback`.
      $entry = null;
      $Deferred = self::$Deferred;
      if ($Deferred !== null) {
         $Key = Exchange::fetch($Request) ?? $Request;
         $entry = $Deferred[$Key] ?? null;
      }
      if ($entry === null) {
         $entry = self::$Active;
      }
      if ($entry === null || $entry['code'] !== $code) {
         return;
      }

      // @ Preserve stamped refusal headers and Vary tokens
      self::preserve($Response, $entry['headers'], $entry['vary']);

      // @ Prevent accidental 2xx/3xx status downgrade on deferred Fallback answers
      if ($Response->code < 400) {
         self::mark($Response, $code);
      }
   }

   /**
    * Encode an RFC 9457 problem details object as compact JSON matching
    * `Web\API\Problem` member order and flags.
    */
   public static function encode (
      int $code,
      null|string $detail = null,
      null|string $title = null
   ): string
   {
      // ! Title defaults from HTTP status text
      if ($title === null || $title === '') {
         $title = HTTP::RESPONSE_STATUS[$code] ?? 'Error';
      }

      // ! Members — standard RFC 9457 order
      $members = [
         'type' => 'about:blank',
         'title' => $title,
         'status' => $code,
      ];
      if ($detail !== null) {
         $members['detail'] = $detail;
      }

      // @
      $encoded = json_encode($members, self::JSON_FLAGS);

      // :
      return $encoded === false
         ? "{\"type\":\"about:blank\",\"title\":\"Error\",\"status\":{$code}}"
         : $encoded;
   }

   /**
    * Determine whether an `Accept` header explicitly prefers a JSON media type
    * over competing non-JSON types per RFC 9110 §12.5.1.
    *
    * Rules:
    * - Absent, empty, wildcard-only (`*\/*`, `application/*`), unterminated-quote,
    *   or over-cap (`> 8192` bytes or `> 64` ranges) headers fail closed (`false`).
    * - Specific JSON ranges are `application/problem+json`, `application/json`,
    *   and any valid `type/subtype+json` structured syntax suffix (including
    *   `application/*+json`).
    * - Distinct media-type parameters stay distinct entries so a parameterized
    *   variant cannot overwrite bare `type/subtype` weights; identical duplicates
    *   take the last `q` while preserving earliest `order` when `q` is unchanged.
    * - An explicit bare `application/problem+json` entry determines JSON's exact
    *   weight (`q=0` explicitly refuses `application/problem+json`).
    * - Otherwise the highest-`q` specific JSON range (`q > 0`) competes against
    *   the highest-`q` specific non-JSON range (ties break to whichever was
    *   listed earlier) and against `*\/*` / `text/*` wildcards only when no bare
    *   `text/html` range overrides them and the wildcard carries a strictly
    *   higher `q` than JSON.
    */
   public static function prefer (null|string $accept): bool
   {
      // ? Absent, empty, or oversized header fails safe to text
      if ($accept === null || $accept === '' || strlen($accept) > self::MAX_ACCEPT_BYTES) {
         return false;
      }

      // @ Bounded quote-aware split across comma-separated media ranges;
      //   fail closed on range-cap overflow or unterminated quotes so trailing
      //   `q=0` / competing weights can never be silently dropped.
      $segments = self::split($accept, ',', self::MAX_ACCEPT_RANGES, strict: true);
      if ($segments === null || $segments === []) {
         return false;
      }

      // @@ Parse valid entries; keep distinct parameterized media ranges separate,
      //    take last q on identical duplicates while preserving earliest order on equal q.
      /** @var array<string,array{media:string,type:string,subtype:string,q:int,order:int}> $ranges */
      $ranges = [];
      foreach ($segments as $order => $segment) {
         $parsed = self::parse($segment);
         if ($parsed === null) {
            continue;
         }

         $key = $parsed['key'];
         $existing = $ranges[$key] ?? null;

         $ranges[$key] = [
            'media' => $parsed['media'],
            'type' => $parsed['type'],
            'subtype' => $parsed['subtype'],
            'q' => $parsed['q'],
            'order' => ($existing !== null && $existing['q'] === $parsed['q'])
               ? $existing['order']
               : $order,
         ];
      }

      // ? No valid media ranges
      if ($ranges === []) {
         return false;
      }

      // ! Resolve JSON quality — explicit bare application/problem+json takes exact precedence
      $bestJsonQ = 0;
      $bestJsonOrder = PHP_INT_MAX;

      if (isSet($ranges[self::CONTENT_TYPE])) {
         $bestJsonQ = $ranges[self::CONTENT_TYPE]['q'];
         $bestJsonOrder = $ranges[self::CONTENT_TYPE]['order'];
      }
      else {
         foreach ($ranges as $entry) {
            if ($entry['q'] <= 0 || self::match($entry['media'], $entry['subtype']) === false) {
               continue;
            }

            if (
               $entry['q'] > $bestJsonQ
               || ($entry['q'] === $bestJsonQ && $entry['order'] < $bestJsonOrder)
            ) {
               $bestJsonQ = $entry['q'];
               $bestJsonOrder = $entry['order'];
            }
         }
      }

      // ? No acceptable specific JSON range (or explicitly rejected with q=0)
      if ($bestJsonQ <= 0) {
         return false;
      }

      // ! Compare against competing non-JSON specific types and text/full wildcards.
      //   When bare `text/html` is declared explicitly, less-specific `text/*`
      //   and `*/*` wildcards cannot override its weight (RFC 9110 §12.5.1).
      $explicitHtml = isSet($ranges['text/html']);
      $bestOtherQ = 0;
      $bestOtherOrder = PHP_INT_MAX;
      $bestWildcardQ = 0;

      foreach ($ranges as $entry) {
         if ($entry['q'] <= 0) {
            continue;
         }

         $media = $entry['media'];

         if ($media === '*/*' || $media === 'text/*') {
            if ($explicitHtml === false && $entry['q'] > $bestWildcardQ) {
               $bestWildcardQ = $entry['q'];
            }

            continue;
         }

         // ? Skip type wildcards (e.g. application/*) and JSON ranges
         if ($entry['subtype'] === '*' || self::match($media, $entry['subtype'])) {
            continue;
         }

         if (
            $entry['q'] > $bestOtherQ
            || ($entry['q'] === $bestOtherQ && $entry['order'] < $bestOtherOrder)
         ) {
            $bestOtherQ = $entry['q'];
            $bestOtherOrder = $entry['order'];
         }
      }

      // ?: Wildcard explicitly weighted above JSON
      if ($bestWildcardQ > $bestJsonQ) {
         return false;
      }

      // ?: Competing specific non-JSON type wins on strictly higher q, or earlier on tie
      if ($bestOtherQ > $bestJsonQ) {
         return false;
      }
      if ($bestOtherQ === $bestJsonQ && $bestOtherOrder < $bestJsonOrder) {
         return false;
      }

      // :
      return true;
   }

   /**
    * Check whether a normalized media type is a specific JSON range.
    */
   private static function match (string $media, string $subtype): bool
   {
      return $media === 'application/json'
         || (strlen($subtype) > 5 && str_ends_with($subtype, '+json'));
   }

   /**
    * Parse one `Accept` media-range entry into its normalized key, media type,
    * and integer quality (`0..1000`), or `null` when malformed or over cap.
    *
    * @return null|array{key:string,media:string,type:string,subtype:string,q:int}
    */
   private static function parse (string $segment): null|array
   {
      // ? Empty segment
      $segment = trim($segment, " \t");
      if ($segment === '') {
         return null;
      }

      // @ Split media-range and parameters outside quoted strings; reject
      //   unterminated quotes or excess parameter counts so a trailing q=0
      //   cannot be silently discarded.
      $parts = self::split($segment, ';', self::MAX_ACCEPT_PARAMS + 1, strict: true);
      if ($parts === null || $parts === []) {
         return null;
      }

      // ! Media range: type "/" subtype
      $range = trim($parts[0], " \t");
      $slash = strpos($range, '/');
      if ($slash === false || strpos($range, '/', $slash + 1) !== false) {
         return null;
      }

      $type = strtolower(substr($range, 0, $slash));
      $subtype = strtolower(substr($range, $slash + 1));

      if (
         $type === ''
         || $subtype === ''
         || strspn($type, self::TCHAR) !== strlen($type)
         || strspn($subtype, self::TCHAR) !== strlen($subtype)
      ) {
         return null;
      }

      // ? RFC 9110 §12.5.1 forbids "*/subtype" unless subtype is also "*"
      if ($type === '*' && $subtype !== '*') {
         return null;
      }

      // @@ Parse parameters (media-type params before q, weight q, accept-ext after q)
      $q = 1000;
      $weighted = false;
      $mediaParams = [];
      $total = count($parts);

      for ($index = 1; $index < $total; $index++) {
         $param = trim($parts[$index], " \t");
         if ($param === '') {
            continue;
         }

         $equals = strpos($param, '=');
         if ($equals === false) {
            // ? Token-only parameter is valid only as accept-ext after q (never bare q)
            if ($weighted === false) {
               return null;
            }

            $paramName = strtolower($param);
            if ($paramName === 'q' || strspn($paramName, self::TCHAR) !== strlen($paramName)) {
               return null;
            }

            continue;
         }

         $paramName = strtolower(trim(substr($param, 0, $equals), " \t"));
         $paramValue = trim(substr($param, $equals + 1), " \t");

         if ($paramName === '' || strspn($paramName, self::TCHAR) !== strlen($paramName)) {
            return null;
         }

         if ($paramName === 'q') {
            if ($weighted || preg_match(self::QVALUE, $paramValue) !== 1) {
               return null;
            }

            $q = (int) round((float) $paramValue * 1000);
            $weighted = true;

            continue;
         }

         // ? Parameter value must be a valid RFC 9110 token or well-formed quoted-string
         if (self::validate($paramValue) === false) {
            return null;
         }

         if ($weighted === false) {
            $mediaParams[$paramName] = $paramValue;
         }
      }

      // ! Build canonical range key preserving distinct media-type parameter sets
      $media = "{$type}/{$subtype}";
      $key = $media;
      if ($mediaParams !== []) {
         ksort($mediaParams);
         foreach ($mediaParams as $name => $value) {
            $key .= ";{$name}={$value}";
         }
      }

      // :
      return [
         'key' => $key,
         'media' => $media,
         'type' => $type,
         'subtype' => $subtype,
         'q' => $q,
      ];
   }

   /**
    * Validate an RFC 9110 parameter value (token or balanced quoted-string
    * free of disallowed C0/DEL control bytes per RFC 9110 §5.6.4).
    */
   private static function validate (string $value): bool
   {
      if ($value === '') {
         return false;
      }

      if ($value[0] !== '"') {
         return strspn($value, self::TCHAR) === strlen($value);
      }

      // @ Quoted-string: must close at the final byte with balanced escapes
      //   and contain only HTAB / SP / VCHAR / obs-text (no C0 controls or DEL)
      $length = strlen($value);
      if ($length < 2 || $value[$length - 1] !== '"') {
         return false;
      }

      $escaped = false;
      for ($index = 1; $index < $length; $index++) {
         $byte = $value[$index];
         $ord = ord($byte);
         if (($ord < 0x20 && $ord !== 0x09) || $ord === 0x7F) {
            return false;
         }

         if ($escaped) {
            $escaped = false;

            continue;
         }
         if ($byte === '\\') {
            $escaped = true;

            continue;
         }
         if ($byte === '"') {
            return $index === $length - 1;
         }
      }

      // :
      return false;
   }

   /**
    * Split a header value on a single-byte delimiter outside quoted strings,
    * bounded to `$limit` segments.
    *
    * When `$strict` is true, returns `null` if a quoted string is left
    * unterminated or more than `$limit` segments exist.
    *
    * @return null|array<int,string>
    */
   private static function split (
      string $value,
      string $delimiter,
      int $limit,
      bool $strict = false
   ): null|array
   {
      // !
      $segments = [];
      $count = 0;
      $start = 0;
      $quoted = false;
      $escaped = false;
      $length = strlen($value);

      // @@
      for ($index = 0; $index < $length; $index++) {
         $byte = $value[$index];

         if ($quoted) {
            if ($escaped) {
               $escaped = false;
            }
            else if ($byte === '\\') {
               $escaped = true;
            }
            else if ($byte === '"') {
               $quoted = false;
            }

            continue;
         }

         if ($byte === '"') {
            $quoted = true;

            continue;
         }

         if ($byte === $delimiter) {
            $segments[] = substr($value, $start, $index - $start);
            $count++;
            $start = $index + 1;

            if ($count >= $limit) {
               return $strict ? null : $segments;
            }
         }
      }

      // ? Unterminated quoted-string on strict parse
      if ($strict && $quoted) {
         return null;
      }

      $segments[] = substr($value, $start);

      // :
      return $segments;
   }

   /**
    * Preserve stamped refusal headers and `Vary` tokens on a replacement or
    * deferred `Response`.
    *
    * @param array<string,string> $headers
    * @param array<int,string> $vary
    */
   private static function preserve (object $Response, array $headers, array $vary): void
   {
      $Header = $Response->Header ?? null;
      if (is_object($Header) === false) {
         return;
      }

      if ($vary !== [] && method_exists($Header, 'vary')) {
         foreach ($vary as $token) {
            $Header->vary($token);
         }
      }

      if ($headers !== [] && method_exists($Header, 'set')) {
         $canGet = method_exists($Header, 'get');
         foreach ($headers as $name => $value) {
            $current = $canGet ? $Header->get($name) : null;
            if ($current === null || $current === '') {
               $Header->set($name, $value);
            }
         }
      }
   }

   /**
    * Mark a response-like object with the refusal status code when possible.
    */
   private static function mark (object $Response, int $code): object
   {
      if (method_exists($Response, 'code')) {
         $Result = $Response->code($code);

         return is_object($Result) ? $Result : $Response;
      }

      if (property_exists($Response, 'code')) {
         $Response->code = $code;
      }

      return $Response;
   }
}
