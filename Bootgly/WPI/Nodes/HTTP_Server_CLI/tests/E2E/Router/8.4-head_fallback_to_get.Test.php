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
 * Live HTTP/1.1 E2E coverage for RFC 9110 §9.3.2 HEAD-to-GET fallback across
 * root, static, dynamic, explicit-HEAD, POST-only, and missing routes.
 */
return new Test(
   description: 'HEAD falls back to GET on root, static, and dynamic routes with exact Content-Length, empty body, explicit HEAD precedence, and 404 on non-GET/missing',

   requests: [
      static fn (): string => "HEAD / HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /a HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /items/42 HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /explicit HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /post-only HTTP/1.1\r\nHost: localhost\r\n\r\n",
      static fn (): string => "HEAD /missing HTTP/1.1\r\nHost: localhost\r\n\r\n",
   ],

   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      $Router->intercept(new SecureHeaders);

      yield $Router->route('/', static fn (Request $Req, Response $Res): Response => $Res->send("root\n"), GET);
      yield $Router->route('/a', static fn (Request $Req, Response $Res): Response => $Res->send("a\n"), GET);
      yield $Router->route('/items/:id', static fn (Request $Req, Response $Res): Response => $Res->send("item:{$Router->Route->Params->id}\n"), GET);
      yield $Router->route('/explicit', static fn (Request $Req, Response $Res): Response => $Res->send("from-get\n"), GET);
      yield $Router->route('/explicit', static function (Request $Req, Response $Res): Response {
         $Res->Header->set('X-Handler', 'head');

         return $Res->send("from-head-explicit\n");
      }, HEAD);
      yield $Router->route('/post-only', static fn (Request $Req, Response $Res): Response => $Res->send("posted\n"), POST);
   },

   test: static function (array $responses): bool|string {
      $count = count($responses);
      if ($count !== 6) {
         return "Expected 6 responses, got {$count}";
      }

      $checks = [
         [0, '200 OK', 5, null],
         [1, '200 OK', 2, null],
         [2, '200 OK', 8, null],
         [3, '200 OK', 19, 'X-Handler: head'],
         [4, '404 Not Found', 0, null],
         [5, '404 Not Found', 0, null],
      ];

      foreach ($checks as [$idx, $status, $expectedLen, $extraHeader]) {
         $raw = $responses[$idx];
         $sep = strpos($raw, "\r\n\r\n");
         $head = $sep === false ? $raw : substr($raw, 0, $sep);
         $body = $sep === false ? '' : substr($raw, $sep + 4);
         $cl = preg_match('/^Content-Length:\s*([0-9]+)$/im', $head, $m) === 1 ? (int) $m[1] : -1;

         if (
            str_starts_with($head, "HTTP/1.1 {$status}\r\n") === false
            || $cl !== $expectedLen
            || $body !== ''
            || str_contains($head, 'X-Frame-Options: SAMEORIGIN') === false
            || ($extraHeader !== null && str_contains($head, $extraHeader) === false)
         ) {
            Vars::$labels = ["HEAD response #{$idx}:"];
            dump($raw);

            return "Response #{$idx} mismatch (expected {$status}, Content-Length: {$expectedLen}, empty body)";
         }
      }

      return true;
   }
);
