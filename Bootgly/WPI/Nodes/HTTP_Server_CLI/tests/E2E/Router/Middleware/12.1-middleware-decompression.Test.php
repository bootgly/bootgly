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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\BodyParser;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


return new Test(
   description: 'Decompression inflates gzip, chunked deflate, duplicate HTTP/1.1 Content-Encoding headers, deferred handlers, and feeds BodyParser with updated sizes',

   requests: [
      static function (): string {
         $payload = (string) gzencode('{"route":"gzip","value":7}');
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: application/json\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $payload = (string) gzcompress('{"route":"chunked-deflate","value":9}');
         $chunkHex = dechex(strlen($payload));

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: application/json\r\n"
            . "Content-Encoding: deflate\r\n"
            . "Transfer-Encoding: chunked\r\n"
            . "\r\n"
            . "{$chunkHex}\r\n{$payload}\r\n0\r\n\r\n";
      },
      static function (): string {
         $payload = (string) gzencode((string) gzcompress('{"route":"layered","ok":true}'));
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: application/json\r\n"
            . "Content-Encoding: deflate\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $payload = (string) gzencode('deferred-plain-body');
         $length = strlen($payload);

         return "POST /deferred HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: text/plain\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
      static function (): string {
         $oversizedForBodyParser = str_repeat('X', 2049);
         $payload = (string) gzencode($oversizedForBodyParser);
         $length = strlen($payload);

         return "POST /parse HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Content-Type: text/plain\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$length}\r\n"
            . "\r\n"
            . $payload;
      },
   ],
   middlewares: [
      new Decompression(maxLayers: 2),
      new BodyParser(maxSize: 2048),
   ],
   response: static function (Request $Request, Response $Response): Response {
      if ($Request->URI === '/deferred') {
         return $Response->defer(static function (Response $Response, Request $Snapshot): void {
            $Response->wait();

            $Response(body: 'deferred:' . $Snapshot->input);
         });
      }

      return $Response(body: (string) json_encode([
         'input' => $Request->input(),
         'enc' => $Request->Header->get('Content-Encoding'),
         'len' => $Request->Header->get('Content-Length'),
         'bodyLength' => $Request->Body->length,
      ]));
   },

   test: static function (array $responses): bool|string {
      $expected0 = (string) json_encode([
         'input' => ['route' => 'gzip', 'value' => 7],
         'enc' => null,
         'len' => '26',
         'bodyLength' => 26,
      ]);
      if (str_contains($responses[0], 'HTTP/1.1 200 OK') === false || str_contains($responses[0], $expected0) === false) {
         return "Gzip /parse response mismatch: {$responses[0]}";
      }

      $expected1 = (string) json_encode([
         'input' => ['route' => 'chunked-deflate', 'value' => 9],
         'enc' => null,
         'len' => null,
         'bodyLength' => 37,
      ]);
      if (str_contains($responses[1], 'HTTP/1.1 200 OK') === false || str_contains($responses[1], $expected1) === false) {
         return "Chunked deflate /parse response mismatch: {$responses[1]}";
      }

      $expected2 = (string) json_encode([
         'input' => ['route' => 'layered', 'ok' => true],
         'enc' => null,
         'len' => '29',
         'bodyLength' => 29,
      ]);
      if (str_contains($responses[2], 'HTTP/1.1 200 OK') === false || str_contains($responses[2], $expected2) === false) {
         return "Duplicate header layered /parse response mismatch: {$responses[2]}";
      }

      if (str_contains($responses[3], 'HTTP/1.1 200 OK') === false || str_contains($responses[3], 'deferred:deferred-plain-body') === false) {
         return "Deferred /deferred response mismatch: {$responses[3]}";
      }

      if (
         str_contains($responses[4], 'HTTP/1.1 413 Request Entity Too Large') === false
         || str_contains($responses[4], 'Payload Too Large') === false
      ) {
         return "BodyParser post-decompression 413 mismatch: {$responses[4]}";
      }

      return true;
   }
);
