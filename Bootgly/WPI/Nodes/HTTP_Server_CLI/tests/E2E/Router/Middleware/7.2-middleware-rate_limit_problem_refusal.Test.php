<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


$Clock = new Clock(1000);
$DefaultLimit = new RateLimit(
   limit: 1,
   window: 60,
   algorithm: Algorithms::Fixed,
   clock: $Clock,
   Cache: new Cache(['driver' => 'memory', 'prefix' => 'e2e-rl-default:', 'clock' => $Clock]),
   scope: 'e2e-mw7-default'
);
$GlobalLimit = new RateLimit(
   limit: 10,
   window: 60,
   globalLimit: 1,
   algorithm: Algorithms::Fixed,
   key: static fn (Request $Request): null|string => $Request->Header->get('X-Client'),
   clock: $Clock,
   Cache: new Cache(['driver' => 'memory', 'prefix' => 'e2e-rl-global:', 'clock' => $Clock]),
   scope: 'e2e-mw7-global'
);
$FallbackLimit = new RateLimit(
   limit: 1,
   window: 60,
   algorithm: Algorithms::Fixed,
   clock: $Clock,
   Cache: new Cache(['driver' => 'memory', 'prefix' => 'e2e-rl-fallback:', 'clock' => $Clock]),
   scope: 'e2e-mw7-fallback',
   Fallback: static function (Request $Request, Response $Response): Response {
      $primed = $Response->code;
      $Response->Header->set('Content-Type', 'application/json');

      return $Response(code: 200, body: "{\"error\":\"custom_rate_limit\",\"primed\":{$primed}}");
   }
);
$DeferredLimit = new RateLimit(
   limit: 1,
   window: 60,
   algorithm: Algorithms::Fixed,
   clock: $Clock,
   Cache: new Cache(['driver' => 'memory', 'prefix' => 'e2e-rl-deferred:', 'clock' => $Clock]),
   scope: 'e2e-mw7-deferred',
   Fallback: static fn (Request $Request, Response $Response): Response
      => $Response->defer(static function (Response $Response): void {
         $Response->sleep(0.005);
         $Response->Header->set('Content-Type', 'application/json');
         $Response(body: '{"error":"deferred_rate_limit"}');
      })
);
$BoundaryLimit = new RateLimit(
   limit: 1,
   window: 60,
   algorithm: Algorithms::Fixed,
   clock: $Clock,
   Cache: new Cache(['driver' => 'memory', 'prefix' => 'e2e-rl-boundary:', 'clock' => $Clock]),
   scope: 'e2e-mw7-boundary',
   Fallback: static function (Request $Request, Response $Response): never {
      throw new RuntimeException('boundary rate limit');
   }
);

return new Test(
   description: 'RateLimit answers application/problem+json on JSON Accept (per-key & global), keeps text otherwise, and preserves headers through Fallback (sync, fresh, deferred, boundary)',

   requests: [
      // # Default per-key route: 1st passes, 2nd multi-header JSON 429, 3rd browser text 429, 4th absent-Accept text 429
      static fn (): string => "POST /rl/default HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/default HTTP/1.1\r\nHost: localhost\r\naccept: text/plain;q=0.4\r\nAccept: application/json;q=0.9\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/default HTTP/1.1\r\nHost: localhost\r\nAccept: text/html,application/xhtml+xml,*/*;q=0.8\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/default HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n",
      // # Global-limit route: client-1 passes, client-2 hits globalLimit with JSON Accept, client-3 with absent Accept
      static fn (): string => "POST /rl/global HTTP/1.1\r\nHost: localhost\r\nX-Client: c1\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/global HTTP/1.1\r\nHost: localhost\r\nX-Client: c2\r\nAccept: application/problem+json\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/global HTTP/1.1\r\nHost: localhost\r\nX-Client: c3\r\nContent-Length: 0\r\n\r\n",
      // # Custom Fallback route (Accept: application/json, attempts code: 200)
      static fn (): string => "POST /rl/fallback HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/fallback HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      // # Deferred Fallback route (Sealing keeps 429 and headers)
      static fn (): string => "POST /rl/deferred HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/deferred HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      // # Throwing Fallback behind outer boundary (mirrors Web\API\Problems)
      static fn (): string => "POST /rl/boundary HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
      static fn (): string => "POST /rl/boundary HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nContent-Length: 0\r\n\r\n",
   ],

   response: static function (Request $Request, Response $Response, Router $Router) use (
      $DefaultLimit,
      $GlobalLimit,
      $FallbackLimit,
      $DeferredLimit,
      $BoundaryLimit
   ): Generator {
      yield $Router->route('/rl/default', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'allowed');
      }, POST, middlewares: [$DefaultLimit]);

      yield $Router->route('/rl/global', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'allowed');
      }, POST, middlewares: [$GlobalLimit]);

      yield $Router->route('/rl/fallback', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'allowed');
      }, POST, middlewares: [$FallbackLimit]);

      yield $Router->route('/rl/deferred', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'allowed');
      }, POST, middlewares: [$DeferredLimit]);

      $Boundary = new class implements Middleware {
         public function process (object $Request, object $Response, Closure $Next): object
         {
            try {
               return $Next($Request, $Response);
            }
            catch (RuntimeException $Exception) {
               $primed = $Response->code;
               $Response->Header->set('Content-Type', 'application/problem+json');
               $detail = $Exception->getMessage();

               return $Response(
                  code: $primed,
                  body: "{\"type\":\"about:blank\",\"title\":\"Too Many Requests\",\"status\":{$primed},\"detail\":\"{$detail}\"}"
               );
            }
         }
      };

      yield $Router->route('/rl/boundary', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'allowed');
      }, POST, middlewares: [$Boundary, $BoundaryLimit]);
   },

   test: static function (array $responses): bool|string {
      [
         $ok1, $json429, $browser429, $absent429,
         $okGlobal, $globalJson429, $globalText429,
         $ok2, $fallback429,
         $ok4, $deferred429,
         $ok5, $boundary429,
      ] = $responses;
      $expectedProblem = '{"type":"about:blank","title":"Too Many Requests","status":429}';

      $split = static fn (string $raw): array => explode("\r\n\r\n", $raw, 2);

      foreach (['ok1' => $ok1, 'okGlobal' => $okGlobal, 'ok2' => $ok2, 'ok4' => $ok4, 'ok5' => $ok5] as $label => $response) {
         [$head, $body] = $split($response);
         if (str_starts_with($head, "HTTP/1.1 200 OK\r\n") === false || $body !== 'allowed') {
            return "RateLimit {$label} pass-through mismatch: {$response}";
         }
      }

      [$head, $body] = $split($json429);
      if (
         str_starts_with($head, "HTTP/1.1 429 Too Many Requests\r\n") === false
         || str_contains($head, "\r\nContent-Type: application/problem+json") === false
         || str_contains($head, "\r\nX-RateLimit-Limit: 1") === false
         || str_contains($head, "\r\nX-RateLimit-Remaining: 0") === false
         || str_contains($head, "\r\nX-RateLimit-Reset: 1060") === false
         || str_contains($head, "\r\nRetry-After: 60") === false
         || str_contains($head, "\r\nVary: Accept") === false
         || $body !== $expectedProblem
      ) {
         return "RateLimit JSON 429 mismatch: {$json429}";
      }

      foreach (['browser' => $browser429, 'absent' => $absent429] as $label => $response) {
         [$head, $body] = $split($response);
         if (
            str_starts_with($head, "HTTP/1.1 429 Too Many Requests\r\n") === false
            || str_contains($head, "\r\nContent-Type: text/html; charset=UTF-8") === false
            || str_contains($head, "\r\nX-RateLimit-Limit: 1") === false
            || str_contains($head, "\r\nX-RateLimit-Remaining: 0") === false
            || str_contains($head, "\r\nX-RateLimit-Reset: 1060") === false
            || str_contains($head, "\r\nRetry-After: 60") === false
            || str_contains($head, "\r\nVary: Accept") === false
            || $body !== 'Too Many Requests'
         ) {
            return "RateLimit {$label} text 429 mismatch: {$response}";
         }
      }

      [$head, $body] = $split($globalJson429);
      if (
         str_starts_with($head, "HTTP/1.1 429 Too Many Requests\r\n") === false
         || str_contains($head, "\r\nContent-Type: application/problem+json") === false
         || str_contains($head, "\r\nX-RateLimit-Limit: 10") === false
         || str_contains($head, "\r\nX-RateLimit-Remaining: 9") === false
         || str_contains($head, "\r\nX-RateLimit-Reset: 1060") === false
         || str_contains($head, "\r\nRetry-After: 60") === false
         || str_contains($head, "\r\nVary: Accept") === false
         || $body !== $expectedProblem
      ) {
         return "RateLimit global JSON 429 mismatch: {$globalJson429}";
      }

      [$head, $body] = $split($globalText429);
      if (
         str_starts_with($head, "HTTP/1.1 429 Too Many Requests\r\n") === false
         || str_contains($head, "\r\nContent-Type: text/html; charset=UTF-8") === false
         || str_contains($head, "\r\nX-RateLimit-Limit: 10") === false
         || str_contains($head, "\r\nX-RateLimit-Remaining: 9") === false
         || str_contains($head, "\r\nX-RateLimit-Reset: 1060") === false
         || str_contains($head, "\r\nRetry-After: 60") === false
         || str_contains($head, "\r\nVary: Accept") === false
         || $body !== 'Too Many Requests'
      ) {
         return "RateLimit global text 429 mismatch: {$globalText429}";
      }

      $customCases = [
         'fallback' => [$fallback429, 'application/json', '{"error":"custom_rate_limit","primed":429}'],
         'deferred' => [$deferred429, 'application/json', '{"error":"deferred_rate_limit"}'],
         'boundary' => [$boundary429, 'application/problem+json', '{"type":"about:blank","title":"Too Many Requests","status":429,"detail":"boundary rate limit"}'],
      ];
      foreach ($customCases as $label => [$response, $contentType, $expectedBody]) {
         [$head, $body] = $split($response);
         if (
            str_starts_with($head, "HTTP/1.1 429 Too Many Requests\r\n") === false
            || str_contains($head, "\r\nContent-Type: {$contentType}") === false
            || str_contains($head, "\r\nX-RateLimit-Limit: 1") === false
            || str_contains($head, "\r\nX-RateLimit-Remaining: 0") === false
            || str_contains($head, "\r\nX-RateLimit-Reset: 1060") === false
            || str_contains($head, "\r\nRetry-After: 60") === false
            || str_contains($head, "\r\nVary:")
            || $body !== $expectedBody
         ) {
            return "RateLimit {$label} 429 mismatch: {$response}";
         }
      }

      return true;
   }
);
