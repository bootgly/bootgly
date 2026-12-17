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


use function implode;
use function in_array;
use function is_string;
use function preg_match;
use Closure;
use InvalidArgumentException;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


class CORS implements Middleware, Sealing
{
   // * Config
   /** @var array<string> */
   public private(set) array $origins;
   /** @var array<string> */
   public private(set) array $methods;
   /** @var array<string> */
   public private(set) array $headers;
   public private(set) int $maxAge;
   public private(set) bool $credentials;
   /**
    * Response header names exposed to the calling script.
    *
    * Sent as `Access-Control-Expose-Headers` on actual (non-preflight) CORS
    * responses for allowed origins only — never on a preflight, never on a
    * rejected origin. Empty omits the header.
    *
    * @var array<int,string>
    */
   public private(set) array $expose;
   /**
    * Optional custom refusal callback invoked when a cross-origin request is rejected.
    *
    * Receives `($Request, $Response)` after `Vary: Origin` has been set (with
    * no `Access-Control-Allow-*` headers) and the response status has been
    * primed to `403`. Returning a response keeps `403`; throwing (e.g. a
    * `Web\API\Problem`) propagates cleanly with `Vary: Origin` intact.
    *
    * @var null|Closure(Request,Response):object
    */
   public private(set) null|Closure $Fallback;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param array<string> $origins Allowed origins. Defaults to an empty
    *        allowlist (audit F-8): restrictive by default — every cross-origin
    *        request is rejected until origins are explicitly configured. Pass
    *        `['*']` to opt in to a wildcard (origin-independent) policy.
    * @param array<string> $methods Allowed HTTP methods.
    * @param array<string> $headers Allowed request headers.
    * @param int $maxAge Preflight cache duration in seconds.
    * @param bool $credentials Whether to allow credentials.
    *        NOTE: Cannot be true when $origins is ['*'] — the CORS spec forbids
    *        wildcard origin with credentials. $credentials will be forced to false
    *        in that case.
    * @param array<int|string,mixed> $expose Response header names the browser may
    *        expose to the calling script (e.g. `Mcp-Session-Id`,
    *        `WWW-Authenticate`). Each must be an RFC 9110 token.
    * @param null|Closure(Request,Response):object $Fallback Optional custom
    *        refusal callback invoked on `403` after `Vary: Origin` has been
    *        stamped (with no `Access-Control-Allow-*` headers). When null, the
    *        refusal answers `application/problem+json` if `Accept` prefers JSON
    *        (with `Vary: Origin, Accept`) and `'Origin not allowed'` otherwise.
    *
    * @throws InvalidArgumentException When an exposed header name is not an RFC 9110 token.
    */
   public function __construct (
      array $origins = [],
      array $methods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'],
      array $headers = ['Content-Type', 'Authorization'],
      int $maxAge = 86400,
      bool $credentials = false,
      array $expose = [],
      null|Closure $Fallback = null
   )
   {
      // ? Exposed header names are RFC 9110 tokens (field-name syntax).
      $names = [];
      foreach ($expose as $name) {
         if (is_string($name) === false || preg_match("/^[!#\$%&'*+.^_`|~0-9A-Za-z-]+\$/D", $name) !== 1) {
            throw new InvalidArgumentException('CORS exposed header names must be RFC 9110 tokens.');
         }

         $names[] = $name;
      }

      // ! Wildcard origin + credentials is forbidden by the CORS spec (Fetch §3.2)
      if ($origins === ['*'] && $credentials === true) {
         $credentials = false;
      }

      // * Config
      $this->origins = $origins;
      $this->methods = $methods;
      $this->headers = $headers;
      $this->maxAge = $maxAge;
      $this->credentials = $credentials;
      $this->expose = $names;
      $this->Fallback = $Fallback;
   }

   public function process (object $Request, object $Response, Closure $next): object
   {
      // ! Build CORS headers
      $origin = $Request->Header->get('Origin'); // @phpstan-ignore-line

      $wildcard = ($this->origins === ['*']);

      // ! Every non-wildcard policy depends on the request Origin, including
      //   the no-Origin representation. Emit Vary before validation so that
      //   response cannot prime a shared/route cache for a later CORS request.
      if ($wildcard === false) {
         $Response->Header->vary('Origin'); // @phpstan-ignore-line
      }

      // ? Validate origin against the allowlist (skipped only for wildcard).
      //   With the restrictive default (empty allowlist, audit F-8) a
      //   cross-origin request is rejected unless an origin is explicitly
      //   configured.
      if ($origin !== null && $wildcard === false) {
         if (in_array($origin, $this->origins, true) === false) {
            return Refusal::respond(
               $Request,
               $Response,
               code: 403,
               body: 'Origin not allowed',
               detail: 'Origin not allowed',
               Fallback: $this->Fallback,
               vary: ['Origin']
            );
         }
      }

      // @ Access-Control-Allow-Origin (audit F-8):
      //   - wildcard config         → constant `*` (origin-independent).
      //   - allowlist + valid Origin → reflect it AND emit `Vary: Origin`, so a
      //     shared cache (CDN/proxy) can never serve origin A's response (incl.
      //     `Allow-Credentials: true`) to origin B.
      //   - allowlist + no Origin   → not a CORS request: emit no ACAO and
      //     never fall back to `*` (Vary was emitted above).
      if ($wildcard) {
         $Response->Header->set('Access-Control-Allow-Origin', '*'); // @phpstan-ignore-line
      }
      else if ($origin !== null) {
         $Response->Header->set('Access-Control-Allow-Origin', $origin); // @phpstan-ignore-line
      }

      $Response->Header->set('Access-Control-Allow-Methods', implode(', ', $this->methods)); // @phpstan-ignore-line
      $Response->Header->set('Access-Control-Allow-Headers', implode(', ', $this->headers)); // @phpstan-ignore-line
      $Response->Header->set('Access-Control-Max-Age', (string) $this->maxAge); // @phpstan-ignore-line

      if ($this->credentials) {
         $Response->Header->set('Access-Control-Allow-Credentials', 'true'); // @phpstan-ignore-line
      }

      // ? Preflight — short-circuit OPTIONS requests
      if ($Request->method === 'OPTIONS') { // @phpstan-ignore-line
         return $Response(code: 204); // @phpstan-ignore-line
      }

      // @ Access-Control-Expose-Headers — actual responses only (Fetch: a
      //   preflight response never carries it), and only where an
      //   Access-Control-Allow-Origin was emitted above (a rejected origin
      //   returned 403 already; no Origin under an allowlist is no CORS).
      if ($this->expose !== [] && ($wildcard || $origin !== null)) {
         $Response->Header->set('Access-Control-Expose-Headers', implode(', ', $this->expose)); // @phpstan-ignore-line
      }

      // :
      return $next($Request, $Response);
   }

   /**
    * Seal a deferred `403` refusal produced by a custom `$Fallback` so `Vary: Origin`
    * stays attached and an accidental 2xx/3xx status is normalized back to `403`.
    */
   public function seal (Request $Request, Response $Response): void
   {
      Refusal::seal($Request, $Response, 403);
   }
}
