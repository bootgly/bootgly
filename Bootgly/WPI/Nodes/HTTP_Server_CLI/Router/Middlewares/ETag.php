<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares;


use function explode;
use function hash;
use function ltrim;
use function str_starts_with;
use function strncasecmp;
use function substr;
use function trim;
use Closure;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


class ETag implements Middleware, Sealing
{
   // # Mirrors `Response\Raw\Header::$framing` bits (private const folds at compile time)
   private const int CONTENT_TYPE = 4;
   private const int GRPC_TYPE = 8;

   // * Config
   public private(set) bool $weak;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param bool $weak Whether to generate weak ETags (default: true).
    */
   public function __construct (
      bool $weak = true
   )
   {
      // * Config
      $this->weak = $weak;
   }

   public function process (object $Request, object $Response, Closure $next): object
   {
      // @ Pass through to handler first
      $Response = $next($Request, $Response);

      // @ One pass serves both cycles — a deferred generation runs it at
      //   settlement (`seal()`), against the Response chosen for the wire
      /** @var Request $Request */
      /** @var Response $Response */
      $this->tag($Request, $Response);

      // :
      return $Response;
   }

   public function seal (Request $Request, Response $Response): void
   {
      $this->tag($Request, $Response);
   }

   /**
    * Validate and stamp one representation — the shared half of both cycles,
    * typed loosely because the synchronous unit tests hand doubles.
    *
    * @param Request $Request
    * @param Response $Response
    */
   private function tag (object $Request, object $Response): void
   {
      // ? Never compute ETag or revalidate 304 on a low-level streaming head (`Response::open()`),
      //   a trailer-bearing response (`$Response->trailers !== []`), or a gRPC response:
      //   304 forbids a body and trailers, and gRPC frames are not HTTP cacheable entities.
      // @phpstan-ignore instanceof.alwaysTrue (unit tests pass mock Response doubles)
      $isResponse = $Response instanceof Response;
      // @phpstan-ignore booleanAnd.leftAlwaysTrue (unit tests pass mock Response doubles)
      if ($isResponse && ($Response->opening || $Response->committed || $Response->trailers !== [])) {
         return;
      }

      // ? Only validate cacheable responses (audit F-11): 2xx success / 3xx
      //   redirect. Error and auth-challenge bodies (4xx/5xx) must never be
      //   ETagged or 304-revalidated — caching them risks serving a stale
      //   error or challenge as if it were the resource.
      $code = $Response->code;
      if ($code < 200 || $code >= 400) {
         return;
      }

      // ? Only compute ETag for non-empty bodies
      $body = $Response->Body->raw;
      if ($body === '') {
         return;
      }

      // ? Skip gRPC responses even when trailers were not yet populated.
      //   Inline fast-reject keeps non-gRPC responses free of method/hook/scan overhead.
      $Header = $Response->Header;
      if (
         (
            // @phpstan-ignore identical.alwaysFalse (unit tests pass mock Response doubles)
            $isResponse === false
            || ($Header->framing & self::GRPC_TYPE) !== 0
            || (
               ($type = $Header->type) !== 'text/html; charset=UTF-8'
               && $type !== 'text/plain; charset=UTF-8'
               && $type !== 'application/json'
            )
         )
         && self::exclude($Header)
      ) {
         return;
      }

      // @ Generate the ETag over the body as it will be delivered. Order this
      //   middleware OUTSIDE `Compression` so `$Response->Body->raw` is already
      //   the encoded (compressed) representation when this runs — otherwise
      //   the validator would not identify the bytes actually on the wire
      //   (audit F-11). The sealing walk preserves the order: innermost seals
      //   first, exactly as the synchronous unwind runs the post-`$next()`.
      $hash = hash('xxh3', $body);
      $etag = $this->weak ? 'W/"' . $hash . '"' : '"' . $hash . '"';
      $Header->set('ETag', $etag);

      // ? Conditional request — RFC 7232 §3.2 `If-None-Match`.
      $ifNoneMatch = $Request->Header->get('If-None-Match');
      if ($ifNoneMatch !== null && $this->compare($ifNoneMatch, $etag)) {
         $Response(code: 304, body: ''); // ! `__invoke` mutates in place
      }
   }

   /**
    * RFC 7232 §3.2 `If-None-Match` evaluation: `*` matches any current
    *   representation; otherwise the field is a comma-separated list of
    *   entity-tags compared against the response tag with the weak comparison
    *   function (§2.3.2) — the `W/` weakness prefix is ignored for the match.
    */
   private function compare (string $ifNoneMatch, string $etag): bool
   {
      $candidate = trim($ifNoneMatch);

      // ? `*` matches any current representation.
      if ($candidate === '*') {
         return true;
      }

      $current = $this->strip($etag);

      // @ Weak comparison against each listed entity-tag.
      foreach (explode(',', $candidate) as $tag) {
         if ($this->strip(trim($tag)) === $current) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Strip the optional `W/` weakness prefix, yielding the opaque entity-tag
    *   used by the weak comparison function.
    */
   private function strip (string $tag): string
   {
      if (str_starts_with($tag, 'W/')) {
         return substr($tag, 2);
      }

      return $tag;
   }

   /**
    * Whether `$Header` carries a gRPC media type (`application/grpc` or
    * `application/grpc+*`, stripping optional `; params` and OWS).
    *
    * @param ResponseHeader $Header
    */
   private static function exclude (object $Header): bool
   {
      // @phpstan-ignore instanceof.alwaysTrue (unit tests may pass mock Header doubles)
      if ($Header instanceof ResponseHeader && ($Header->framing & self::CONTENT_TYPE) === 0) {
         $rawType = $Header->type;
      }
      else {
         $rawType = (string) $Header->get('Content-Type');
         if ($rawType === '') {
            $rawType = $Header->type ?? ''; // @phpstan-ignore nullCoalesce.property (unit tests may pass mock Header doubles)
         }
      }

      if ($rawType === '') {
         return false;
      }

      $first = $rawType[0];
      if ($first === ' ' || $first === "\t") {
         $rawType = ltrim($rawType, " \t");
         if ($rawType === '') {
            return false;
         }
         $first = $rawType[0];
      }

      if ($first !== 'a' && $first !== 'A') {
         return false;
      }
      if (strncasecmp($rawType, 'application/grpc', 16) !== 0) {
         return false;
      }

      $next = $rawType[16] ?? '';
      if ($next === '' || $next === '+' || $next === ';') {
         return true;
      }
      if ($next === ' ' || $next === "\t") {
         $rest = ltrim(substr($rawType, 16), " \t");

         return $rest === '' || $rest[0] === ';';
      }

      // :
      return false;
   }
}
