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


use function preg_match;
use Closure;
use InvalidArgumentException;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


class SecureHeaders implements Middleware, Sealing
{
   // * Config
   /** Default `Content-Security-Policy` header value applied when the response does not already set one. */
   public private(set) string $contentSecurityPolicy;
   public private(set) bool $hsts;
   public private(set) int $hstsMaxAge;
   /** Configured `Permissions-Policy` header value. */
   public private(set) string $permissionsPolicy;
   /** Whether the HSTS header appends the `includeSubDomains` directive. */
   public private(set) bool $hstsIncludeSubDomains;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param string $contentSecurityPolicy Default CSP header value applied when the response does not already set one.
    * @param bool $hsts Whether to enable HSTS.
    * @param int $hstsMaxAge HSTS max-age in seconds (default: 1 year).
    * @param string $permissionsPolicy Permissions-Policy header value (visible ASCII with optional internal SP/HTAB).
    * @param bool $hstsIncludeSubDomains Whether to include `includeSubDomains` in the HSTS header (default: `true`).
    *
    * @throws InvalidArgumentException When `$permissionsPolicy` is empty, has leading/trailing whitespace, or contains non-ASCII or disallowed control characters.
    */
   public function __construct (
      string $contentSecurityPolicy = "default-src 'self'",
      bool $hsts = true,
      int $hstsMaxAge = 31536000,
      string $permissionsPolicy = 'camera=(), microphone=(), geolocation=()',
      bool $hstsIncludeSubDomains = true
   )
   {
      // ? Require visible ASCII with optional internal SP/HTAB and no leading/trailing whitespace
      if (preg_match('/^[\x21-\x7E](?:[\x20\x09\x21-\x7E]*[\x21-\x7E])?$/D', $permissionsPolicy) !== 1) {
         throw new InvalidArgumentException(
            'SecureHeaders permissionsPolicy must be a non-empty single-line ASCII header value without leading or trailing whitespace.'
         );
      }

      // * Config
      $this->contentSecurityPolicy = $contentSecurityPolicy;
      $this->hsts = $hsts;
      $this->hstsMaxAge = $hstsMaxAge;
      $this->permissionsPolicy = $permissionsPolicy;
      $this->hstsIncludeSubDomains = $hstsIncludeSubDomains;
   }

   /**
    * Apply security headers to the response returned by `$next`, preserving any
    * valid non-empty ASCII `Content-Security-Policy` already set on the response.
    *
    * @param object $Request
    * @param object $Response
    * @param Closure $next
    *
    * @return object
    */
   public function process (object $Request, object $Response, Closure $next): object
   {
      // @ Pass through to handler first
      $Response = $next($Request, $Response);

      // @ One pass serves both cycles — a deferred generation runs it at
      //   settlement (`seal()`), against the Response chosen for the wire
      $this->stamp($Response);

      // :
      return $Response;
   }

   /**
    * Set the security headers on a deferred Response about to be serialized
    * — the post-`$next()` half `process()` could not apply to the deferred
    * copy, on every answer chosen for the wire (the work's, an error
    * boundary's or the Catcher's). Preserves any valid non-empty ASCII
    * `Content-Security-Policy` already set on `$Response`.
    *
    * @param Request $Request The generation's captured Request snapshot.
    * @param Response $Response The Response chosen for the wire.
    */
   public function seal (Request $Request, Response $Response): void
   {
      $this->stamp($Response);
   }

   /**
    * Set the security headers — the shared half of both cycles, typed loosely
    * because the synchronous unit tests hand doubles.
    *
    * Preserves any valid non-empty ASCII `Content-Security-Policy` already
    * present on `$Response` (set by the handler, an upstream middleware, or a
    * preset); absent, empty, OWS-only, control-byte, or non-ASCII values
    * receive `$this->contentSecurityPolicy`.
    *
    * @param Response $Response
    */
   private function stamp (object $Response): void
   {
      // @ Set security headers
      $Response->Header->set('X-Content-Type-Options', 'nosniff'); // @phpstan-ignore-line
      $Response->Header->set('X-Frame-Options', 'SAMEORIGIN'); // @phpstan-ignore-line
      $Response->Header->set('X-XSS-Protection', '1; mode=block'); // @phpstan-ignore-line
      $Response->Header->set('Referrer-Policy', 'strict-origin-when-cross-origin'); // @phpstan-ignore-line

      // ? Preserve a valid non-empty ASCII Content-Security-Policy already set
      //   on the response (real Header::get() returns '' when absent; test
      //   doubles may return null). Empty, OWS-only, C0/DEL, and non-ASCII
      //   values enforce zero directives under RFC 9110 / W3C CSP3 and fall
      //   back to $this->contentSecurityPolicy.
      $policy = (string) $Response->Header->get('Content-Security-Policy'); // @phpstan-ignore-line
      if (preg_match('/^[\x09\x20]*[\x21-\x7E][\x09\x20-\x7E]*$/D', $policy) !== 1) {
         // ? Clear or mask any empty/invalid queued or preset CSP on real
         //   responses so it cannot shadow set() in Header::build().
         // @phpstan-ignore instanceof.alwaysTrue (unit tests pass mock Response doubles)
         if ($Response instanceof Response) {
            $Response->Header->remove('Content-Security-Policy');
         }

         $Response->Header->set('Content-Security-Policy', $this->contentSecurityPolicy); // @phpstan-ignore-line
      }

      $Response->Header->set('Permissions-Policy', $this->permissionsPolicy); // @phpstan-ignore-line

      if ($this->hsts) {
         $Response->Header->set( // @phpstan-ignore-line
            'Strict-Transport-Security',
            $this->hstsIncludeSubDomains
               ? "max-age={$this->hstsMaxAge}; includeSubDomains"
               : "max-age={$this->hstsMaxAge}"
         );
      }
   }
}
