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


use function function_exists;
use function gzdeflate;
use function gzencode;
use function ltrim;
use function str_contains;
use function strlen;
use function strncasecmp;
use function substr;
use Closure;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


class Compression implements Middleware, Sealing
{
   // # Mirrors `Response\Raw\Header::$framing` bits (private const folds at compile time)
   private const int CONTENT_TYPE = 4;
   private const int GRPC_TYPE = 8;

   // * Config
   public private(set) int $level;
   public private(set) int $minSize;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param int $level Compression level (1-9, default: 6).
    * @param int $minSize Minimum body size to compress in bytes (default: 1024).
    */
   public function __construct (
      int $level = 6,
      int $minSize = 1024
   )
   {
      // * Config
      $this->level = $level;
      $this->minSize = $minSize;
   }

   public function process (object $Request, object $Response, Closure $next): object
   {
      // @ Pass through to handler first
      $Response = $next($Request, $Response);

      // @ One pass serves both cycles — a deferred generation runs it at
      //   settlement (`seal()`), against the Response chosen for the wire
      /** @var Request $Request */
      /** @var Response $Response */
      $this->compress($Request, $Response);

      // :
      return $Response;
   }

   public function seal (Request $Request, Response $Response): void
   {
      $this->compress($Request, $Response);
   }

   /**
    * Encode one representation — the shared half of both cycles, typed
    * loosely because the synchronous unit tests hand doubles.
    *
    * @param Request $Request
    * @param Response $Response
    */
   private function compress (object $Request, object $Response): void
   {
      // ? Never stamp Content-Encoding on a low-level streaming head (`Response::open()`):
      //   chunks are written incrementally through `Response\Writer` after the head leaves.
      // @phpstan-ignore instanceof.alwaysTrue (unit tests pass mock Response doubles)
      $isResponse = $Response instanceof Response;
      // @phpstan-ignore booleanAnd.leftAlwaysTrue (unit tests pass mock Response doubles)
      if ($isResponse && ($Response->opening || $Response->committed)) {
         return;
      }

      // ? Only compress cacheable responses (audit F-11): 2xx success / 3xx
      //   redirect. Skip 4xx/5xx error and auth-challenge bodies — they should
      //   not be re-encoded (keeps error representations out of the
      //   compression/validator surface).
      $code = $Response->code;
      if ($code < 200 || $code >= 400) {
         return;
      }

      // ? A representation already encoded must not be encoded again — a
      //   sealing pass may run after a synchronous pass already compressed
      //   (the wire-reporting `get()` reads an absent field as `''`)
      $Header = $Response->Header;
      if ((string) $Header->get('Content-Encoding') !== '') {
         return;
      }

      // ? Check body size meets minimum BEFORE inspecting Content-Type so small
      //   responses stay on the zero-overhead fast path.
      $body = $Response->Body->raw;
      if (strlen($body) < $this->minSize) {
         return;
      }

      // ? Never apply HTTP transport compression to gRPC frames — gRPC manages
      //   per-message compression inside its own 5-byte LPM framing (`grpc-encoding`)
      //   and rejects HTTP `Content-Encoding` / must not receive `Vary: Accept-Encoding`.
      //   Inline fast-reject avoids calling `exclude()` / `Header::get()` on non-gRPC.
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

      // ! Every eligible identity/compressed representation depends on the
      //   request's Accept-Encoding value. Emit Vary before negotiation so an
      //   identity response cannot prime either Bootgly's route cache or an
      //   upstream shared cache for a later compression-capable client.
      $Header->vary('Accept-Encoding');

      // ? Check Accept-Encoding
      $acceptEncoding = $Request->Header->get('Accept-Encoding') ?? '';

      // @ Compress with preferred encoding
      if (str_contains($acceptEncoding, 'gzip') && function_exists('gzencode')) {
         $compressed = gzencode($body, $this->level);
         if ($compressed !== false) {
            $Response->Body->raw = $compressed;
            $Response->Header->set('Content-Encoding', 'gzip');
         }
      }
      else if (str_contains($acceptEncoding, 'deflate') && function_exists('gzdeflate')) {
         $compressed = gzdeflate($body, $this->level);
         if ($compressed !== false) {
            $Response->Body->raw = $compressed;
            $Response->Header->set('Content-Encoding', 'deflate');
         }
      }
   }

   /**
    * Whether `$Header` carries a gRPC media type (`application/grpc` or
    * `application/grpc+*`, stripping optional `; params` and RFC 9110 OWS)
    * that must bypass HTTP transport compression and `Vary: Accept-Encoding`.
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
