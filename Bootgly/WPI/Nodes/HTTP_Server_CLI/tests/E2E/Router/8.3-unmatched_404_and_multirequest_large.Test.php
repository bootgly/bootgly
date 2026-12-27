<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Live E2E coverage for:
 * - Item 22: multi-request E2E test harness completes large responses (> 32 KiB)
 *   on the same connection instead of truncating and spilling into the next response.
 * - Item 17: unmatched routed request returns 404 with root intercept() middlewares.
 * - Item 27 & Item 31: multipart upload with accented UTF-8 filename, case-variant
 *   Boundary=, and trailing Content-Type parameter succeeds and keeps accents.
 */
$largeSize = 200_000;

return new Test(
   description: 'Multi-request E2E completes large bodies (>32 KiB), returns 404 with intercept() on miss, and accepts UTF-8 filename with trailing boundary params',

   requests: [
      static fn (): string => "GET /large HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "GET /large HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "GET /missing-route HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static function (): string {
         $body = "--XbO\r\n"
            . "Content-Disposition: form-data; name=\"doc\"; filename=\"Orçamento João.pdf\"\r\n"
            . "Content-Type: application/pdf\r\n\r\n"
            . "hello\r\n"
            . "--XbO--\r\n";

         return "POST /upload HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: multipart/form-data; Boundary=\"XbO\"; charset=utf-8\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n"
            . $body;
      },
   ],

   response: static function (Request $Request, Response $Response, Router $Router) use ($largeSize): Generator {
      $Router->intercept(new SecureHeaders);

      yield $Router->route('/large', static function (Request $Req, Response $Res) use ($largeSize): Response {
         return $Res(body: str_repeat('Z', $largeSize));
      }, GET);

      yield $Router->route('/upload', static function (Request $Req, Response $Res): Response {
         $file = $Req->files['doc'] ?? null;
         $name = is_array($file) ? (string) ($file['name'] ?? '') : '';

         return $Res(body: $name);
      }, POST);
   },

   test: static function (array $responses) use ($largeSize): bool|string {
      if (count($responses) !== 4) {
         return 'Expected 4 responses, got ' . count($responses);
      }

      // @ 1 & 2. Both large responses must start with HTTP/1.1 200 OK and carry the full 200 KB body
      foreach ([0, 1] as $idx) {
         $raw = $responses[$idx];
         $sep = strpos($raw, "\r\n\r\n");
         $body = $sep === false ? '' : substr($raw, $sep + 4);
         if (
            str_starts_with($raw, "HTTP/1.1 200 OK\r\n") === false
            || strlen($body) !== $largeSize
            || $body !== str_repeat('Z', $largeSize)
         ) {
            Vars::$labels = ["Response #{$idx} head & body length:"];
            dump(substr($raw, 0, 120), strlen($body));

            return "Multi-request response #{$idx} was truncated or misaligned (got " . strlen($body) . " bytes)";
         }
      }

      // @ 3. Unmatched route returns 404 Not Found with SecureHeaders from intercept()
      $miss = $responses[2];
      if (
         str_starts_with($miss, "HTTP/1.1 404 Not Found\r\n") === false
         || str_contains($miss, 'X-Frame-Options: SAMEORIGIN') === false
      ) {
         Vars::$labels = ['Unmatched response:'];
         dump($miss);

         return 'Unmatched route did not return 404 with intercept() middleware headers';
      }

      // @ 4. UTF-8 filename + Boundary="..." + trailing charset param
      $upload = $responses[3];
      $sep = strpos($upload, "\r\n\r\n");
      $uploadBody = $sep === false ? '' : substr($upload, $sep + 4);
      if (
         str_starts_with($upload, "HTTP/1.1 200 OK\r\n") === false
         || $uploadBody !== 'Orçamento João.pdf'
      ) {
         Vars::$labels = ['Upload response:'];
         dump($upload);

         return "Expected UTF-8 filename 'Orçamento João.pdf', got " . json_encode($uploadBody);
      }

      return true;
   }
);
