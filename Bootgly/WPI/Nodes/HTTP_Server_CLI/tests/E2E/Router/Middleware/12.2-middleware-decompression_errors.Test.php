<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


return new Test(
   description: 'Decompression rejects unsupported encodings (415), invalid/raw deflate (400), gzip & JSON structural bombs (413), allows empty HEAD (200), and keeps the worker healthy',

   requests: [
      static function (): string {
         $payload = 'ignored-brotli';
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: br\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $payload = 'corrupt-gzip-bytes';
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $rawDeflate = (string) gzdeflate('{"bypass":"raw-rfc1951"}');
         $length = strlen($rawDeflate);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: deflate\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $rawDeflate;
      },
      static function (): string {
         $bomb = (string) gzencode(str_repeat("\0", 2_097_152));
         $length = strlen($bomb);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $bomb;
      },
      static function (): string {
         $jsonBomb = '[' . str_repeat('[0],', 240_000) . '[0]]';
         $compressed = (string) gzencode($jsonBomb);
         $length = strlen($compressed);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: application/json\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $compressed;
      },
      static function (): string {
         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: \r\n"
            . "Content-Length: 5\r\n"
            . "\r\n"
            . 'plain';
      },
      static function (): string {
         $payload = (string) gzencode((string) gzcompress('chained-default-refused'));
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: deflate, gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $emptyBlocks = "\x78\x01" . str_repeat("\x00\x00\x00\xff\xff", 6_554) . "\x01\x00\x00\xff\xff\x00\x00\x00\x01";
         $length = strlen($emptyBlocks);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: deflate\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $emptyBlocks;
      },
      static function (): string {
         return "HEAD /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Encoding: gzip\r\n"
            . "\r\n";
      },
      static function (): string {
         return "GET /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "\r\n";
      },
   ],
   middlewares: [new Decompression],
   response: static function (Request $Request, Response $Response): Response {
      return $Response(body: 'ok:' . ($Request->Header->get('Content-Encoding') ?? 'none'));
   },

   test: static function (array $responses): bool|string {
      if (
         str_contains($responses[0], 'HTTP/1.1 415 Unsupported Media Type') === false
         || stripos($responses[0], 'Accept-Encoding: gzip, deflate') === false
         || str_contains($responses[0], 'Unsupported Media Type') === false
      ) {
         return "Expected 415 with Accept-Encoding on br: {$responses[0]}";
      }

      if (str_contains($responses[1], 'HTTP/1.1 400 Bad Request') === false) {
         return "Expected 400 on corrupt gzip: {$responses[1]}";
      }

      if (str_contains($responses[2], 'HTTP/1.1 400 Bad Request') === false) {
         return "Expected 400 on raw RFC 1951 deflate bypass: {$responses[2]}";
      }

      if (
         str_contains($responses[3], 'HTTP/1.1 413 Request Entity Too Large') === false
         || str_contains($responses[3], 'Content Too Large') === false
      ) {
         return "Expected 413 on 2 MiB gzip bomb: {$responses[3]}";
      }

      if (
         str_contains($responses[4], 'HTTP/1.1 413 Request Entity Too Large') === false
         || str_contains($responses[4], 'Content Too Large') === false
      ) {
         return "Expected 413 on compressed JSON structural bomb: {$responses[4]}";
      }

      if (
         str_contains($responses[5], 'HTTP/1.1 415 Unsupported Media Type') === false
         || stripos($responses[5], 'Accept-Encoding: gzip, deflate') === false
      ) {
         return "Expected 415 on empty Content-Encoding header: {$responses[5]}";
      }

      if (
         str_contains($responses[6], 'HTTP/1.1 415 Unsupported Media Type') === false
         || stripos($responses[6], 'Accept-Encoding: gzip, deflate') === false
      ) {
         return "Expected 415 on chained deflate, gzip under default maxLayers=1: {$responses[6]}";
      }

      if (str_contains($responses[7], 'HTTP/1.1 400 Bad Request') === false) {
         return "Expected 400 on 32 KiB empty-block deflate flood: {$responses[7]}";
      }

      if (str_contains($responses[8], 'HTTP/1.1 200 OK') === false) {
         return "Expected 200 on empty HEAD with Content-Encoding: gzip: {$responses[8]}";
      }

      if (str_contains($responses[9], 'HTTP/1.1 200 OK') === false || str_contains($responses[9], 'ok:none') === false) {
         return "Expected healthy 200 follow-up after bomb rejections: {$responses[9]}";
      }

      return true;
   }
);
