<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\CORS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


return new Test(
   description: 'CORS answers application/problem+json on JSON Accept, keeps text otherwise, and honors Fallback (sync, fresh, deferred, boundary) over the wire',

   requests: [
      static fn (): string => "POST /cors/default HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "accept: text/plain;q=0.5\r\n"
         . "Accept: application/json;q=0.9\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
      static fn (): string => "POST /cors/default HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
      static fn (): string => "POST /cors/default HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
      static fn (): string => "POST /cors/fallback HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "Accept: application/json\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
      static fn (): string => "POST /cors/deferred HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "Accept: application/json\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
      static fn (): string => "POST /cors/boundary HTTP/1.1\r\n"
         . "Host: localhost\r\n"
         . "Origin: https://evil.example.com\r\n"
         . "Accept: application/json\r\n"
         . "Content-Length: 0\r\n"
         . "\r\n",
   ],

   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      // @ Default negotiated CORS refusal (with expose configured to verify no leak)
      yield $Router->route('/cors/default', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'handler reached');
      }, POST, middlewares: [
         new CORS(origins: ['https://app.example.com'], expose: ['X-Request-Id'])
      ]);

      // @ Custom Fallback explicitly attempting code: 200 to prove BOTH priming and post-return real-Response normalization
      yield $Router->route('/cors/fallback', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'handler reached');
      }, POST, middlewares: [
         new CORS(
            origins: ['https://app.example.com'],
            Fallback: static function (Request $Request, Response $Response): Response {
               $primed = $Response->code;
               $Response->Header->set('Content-Type', 'application/json');

               return $Response(code: 200, body: "{\"error\":\"custom_cors\",\"primed\":{$primed}}");
            }
         )
      ]);

      // @ Custom Fallback deferring work and using `$Response(body: ...)` (default 200) — sealed back to 403
      yield $Router->route('/cors/deferred', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'handler reached');
      }, POST, middlewares: [
         new CORS(
            origins: ['https://app.example.com'],
            Fallback: static fn (Request $Request, Response $Response): Response
               => $Response->defer(static function (Response $Response): void {
                  $Response->Header->set('Content-Type', 'application/json');
                  $Response(body: '{"error":"deferred_cors"}');
               })
         )
      ]);

      // @ Outer boundary catching a Fallback throw (mirrors Web\API\Problems)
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
                  body: "{\"type\":\"about:blank\",\"title\":\"Forbidden\",\"status\":{$primed},\"detail\":\"{$detail}\"}"
               );
            }
         }
      };

      yield $Router->route('/cors/boundary', static function (Request $Request, Response $Response): Response {
         return $Response(body: 'handler reached');
      }, POST, middlewares: [
         $Boundary,
         new CORS(
            origins: ['https://app.example.com'],
            Fallback: static function (Request $Request, Response $Response): never {
               throw new RuntimeException('boundary origin refusal');
            }
         )
      ]);
   },

   test: static function (array $responses): bool|string {
      [$json, $browser, $absent, $fallback, $deferred, $boundary] = $responses;
      $expectedProblem = '{"type":"about:blank","title":"Forbidden","status":403,"detail":"Origin not allowed"}';

      $split = static fn (string $raw): array => explode("\r\n\r\n", $raw, 2);

      [$head, $body] = $split($json);
      if (
         str_starts_with($head, "HTTP/1.1 403 Forbidden\r\n") === false
         || str_contains($head, "\r\nContent-Type: application/problem+json") === false
         || str_contains($head, "\r\nVary: Origin, Accept") === false
         || str_contains($head, 'Access-Control-Allow-')
         || str_contains($head, 'Access-Control-Expose-Headers')
         || $body !== $expectedProblem
      ) {
         return "CORS JSON refusal mismatch: {$json}";
      }

      foreach (['browser' => $browser, 'absent' => $absent] as $label => $response) {
         [$head, $body] = $split($response);
         if (
            str_starts_with($head, "HTTP/1.1 403 Forbidden\r\n") === false
            || str_contains($head, "\r\nContent-Type: text/html; charset=UTF-8") === false
            || str_contains($head, "\r\nVary: Origin, Accept") === false
            || str_contains($head, 'Access-Control-Allow-')
            || str_contains($head, 'Access-Control-Expose-Headers')
            || $body !== 'Origin not allowed'
         ) {
            return "CORS {$label} text refusal mismatch: {$response}";
         }
      }

      $customCases = [
         'fallback' => [$fallback, 'application/json', '{"error":"custom_cors","primed":403}'],
         'deferred' => [$deferred, 'application/json', '{"error":"deferred_cors"}'],
         'boundary' => [$boundary, 'application/problem+json', '{"type":"about:blank","title":"Forbidden","status":403,"detail":"boundary origin refusal"}'],
      ];
      foreach ($customCases as $label => [$response, $contentType, $expectedBody]) {
         [$head, $body] = $split($response);
         if (
            str_starts_with($head, "HTTP/1.1 403 Forbidden\r\n") === false
            || str_contains($head, "\r\nContent-Type: {$contentType}") === false
            || str_contains($head, "\r\nVary: Origin") === false
            || str_contains($head, 'Vary: Origin, Accept')
            || str_contains($head, 'Access-Control-Allow-')
            || $body !== $expectedBody
         ) {
            return "CORS {$label} refusal mismatch: {$response}";
         }
      }

      return true;
   }
);
