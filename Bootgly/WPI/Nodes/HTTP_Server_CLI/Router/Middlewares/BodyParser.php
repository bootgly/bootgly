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


use function max;
use function strlen;
use Closure;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


class BodyParser implements Middleware
{
   // * Config
   public private(set) int $maxSize;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param int $maxSize Maximum request body size in bytes (default: 1 MB).
    */
   public function __construct (
      int $maxSize = 1_048_576
   )
   {
      // * Config
      $this->maxSize = $maxSize;
   }

   public function process (object $Request, object $Response, Closure $next): object
   {
      // ! No mutation of Request::$maxBodySize here.
      //   Earlier revisions pushed $this->maxSize into the global
      //   Request::$maxBodySize to enable decoder-level rejection of
      //   oversized bodies. That mutation was PERMANENT and
      //   WORKER-WIDE, so a single BodyParser(maxSize: N) on one
      //   restrictive route would starve every *other* route on the
      //   same worker. Enforcement now happens strictly at middleware
      //   time via the Content-Length and body-length checks below,
      //   which are already route-local (scoped to $this->maxSize).
      //   For server-wide decoder caps use Request::$maxBodySize
      //   directly in application bootstrap — not per-route middleware.

      // ? Validate Content-Length against max size
      $contentLength = $Request->Header->get('Content-Length'); // @phpstan-ignore-line
      if ($contentLength !== null && (int) $contentLength > $this->maxSize) {
         return $Response(code: 413, body: 'Payload Too Large'); // @phpstan-ignore-line
      }

      // ?: Streamed HTTP/2 request — tighten the pull reader's byte cap
      //   instead of reading the buffered body
      if ($Request instanceof Request && $Request->Body->streamed) {
         $Request->Body->limit($this->maxSize);

         return $next($Request, $Response);
      }

      // ? Validate actual body size. A multipart body never lands in `input`:
      //   it is measured by the octets received, declared or not
      $body = $Request->input; // @phpstan-ignore-line
      if (max(strlen($body), (int) ($Request->Body->length ?? 0)) > $this->maxSize) { // @phpstan-ignore-line
         return $Response(code: 413, body: 'Payload Too Large'); // @phpstan-ignore-line
      }

      // :
      return $next($Request, $Response);
   }
}
