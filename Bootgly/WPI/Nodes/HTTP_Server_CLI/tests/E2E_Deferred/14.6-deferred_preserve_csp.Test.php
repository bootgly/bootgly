<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * `SecureHeaders` preserves a handler-set `Content-Security-Policy` on both
 * synchronous and deferred responses over the live wire (zero duplicate CSP
 * lines), while still stamping its configured fallback on routes that do not
 * set one.
 */
$defaultPolicy = "default-src 'self'";
$sandboxPolicy = "sandbox allow-scripts; default-src 'none'";
$preparedPolicy = "default-src 'none'; frame-ancestors 'self'";
$Probe = new class {
   /** @var array<string,mixed> */
   public array $deferredSet = [];
   /** @var array<string,mixed> */
   public array $deferredPrepared = [];
   /** @var array<string,mixed> */
   public array $deferredDefault = [];
   /** @var array<string,mixed> */
   public array $syncLower = [];
   /** @var array<string,mixed> */
   public array $syncDefault = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),
   middlewares: [new SecureHeaders(contentSecurityPolicy: $defaultPolicy)],

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Socket = Client::open($hostPort);
         $Probe->deferredSet = Client::send(
            $Socket,
            Client::request('/deferred/secure-headers/csp-set', $testIndex),
            4.0
         );
         $Probe->deferredPrepared = Client::send(
            $Socket,
            Client::request('/deferred/secure-headers/csp-prepared', $testIndex),
            4.0
         );
         $Probe->deferredDefault = Client::send(
            $Socket,
            Client::request('/deferred/secure-headers/csp-default', $testIndex),
            4.0
         );
         $Probe->syncLower = Client::send(
            $Socket,
            Client::request('/sync/secure-headers/csp-lower', $testIndex),
            4.0
         );
         $Probe->syncDefault = Client::send(
            $Socket,
            Client::request('/sync/secure-headers/csp-default', $testIndex),
            4.0
         );
         Client::close($Socket);
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $Probe->error = "{$class}: {$Throwable->getMessage()}";
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },

   response: static function (Request $Request, Response $Response, Router $Router) use ($sandboxPolicy, $preparedPolicy): Generator {
      yield $Router->route('/deferred/secure-headers/csp-set', static function (Request $Request, Response $Response) use ($sandboxPolicy) {
         return $Response->defer(static function (Response $Response) use ($sandboxPolicy): void {
            Routes::park($Response, 0.05);
            $Response->Header->set('Content-Security-Policy', $sandboxPolicy);
            $Response(body: 'deferred-set');
         });
      }, GET);

      yield $Router->route('/deferred/secure-headers/csp-prepared', static function (Request $Request, Response $Response) use ($preparedPolicy) {
         return $Response->defer(static function (Response $Response) use ($preparedPolicy): void {
            Routes::park($Response, 0.05);
            $Response(headers: ['Content-Security-Policy' => $preparedPolicy], body: 'deferred-prepared');
         });
      }, GET);

      yield $Router->route('/deferred/secure-headers/csp-default', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            Routes::park($Response, 0.05);
            $Response(body: 'deferred-default');
         });
      }, GET);

      yield $Router->route('/sync/secure-headers/csp-lower', static function (Request $Request, Response $Response) use ($sandboxPolicy) {
         $Response->Header->set('content-security-policy', $sandboxPolicy);

         return $Response(body: 'sync-lower');
      }, GET);

      yield $Router->route('/sync/secure-headers/csp-default', static function (Request $Request, Response $Response) {
         return $Response(body: 'sync-default');
      }, GET);

      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe, $defaultPolicy, $sandboxPolicy, $preparedPolicy): Generator {
      $extractCsp = static function (string $head): array {
         $matches = [];
         preg_match_all(
            '/^(content-security-policy):[ \t]*([^\r\n]*)$/im',
            str_replace("\r\n", "\n", $head),
            $matches
         );

         return [count($matches[0]), $matches[1][0] ?? null, $matches[2][0] ?? null];
      };
      $hasExactHeader = static function (string $head, string $line): bool {
         $normalized = str_replace("\r\n", "\n", $head);

         return str_contains("\n{$normalized}\n", "\n{$line}\n");
      };
      $evidence = json_encode([
         'error' => $Probe->error,
         'deferredSet' => $Probe->deferredSet['head'] ?? null,
         'deferredPrepared' => $Probe->deferredPrepared['head'] ?? null,
         'deferredDefault' => $Probe->deferredDefault['head'] ?? null,
         'syncLower' => $Probe->syncLower['head'] ?? null,
         'syncDefault' => $Probe->syncDefault['head'] ?? null,
      ]);

      $headSet = (string) ($Probe->deferredSet['head'] ?? '');
      yield new Assertion(
         description: 'Deferred route setting CSP via Header->set() keeps it verbatim with 1 wire line and all 6 other security headers',
         fallback: "Deferred set() CSP mismatch: {$evidence}"
      )
         ->expect([
            $Probe->deferredSet['code'] ?? 0,
            $extractCsp($headSet),
            $hasExactHeader($headSet, 'X-Content-Type-Options: nosniff'),
            $hasExactHeader($headSet, 'X-Frame-Options: SAMEORIGIN'),
            $hasExactHeader($headSet, 'X-XSS-Protection: 1; mode=block'),
            $hasExactHeader($headSet, 'Referrer-Policy: strict-origin-when-cross-origin'),
            $hasExactHeader($headSet, 'Permissions-Policy: camera=(), microphone=(), geolocation=()'),
            $hasExactHeader($headSet, 'Strict-Transport-Security: max-age=31536000; includeSubDomains'),
            (string) ($Probe->deferredSet['body'] ?? ''),
         ])
         ->to->be([
            200,
            [1, 'Content-Security-Policy', $sandboxPolicy],
            true,
            true,
            true,
            true,
            true,
            true,
            'deferred-set',
         ])
         ->assert();

      $headPrepared = (string) ($Probe->deferredPrepared['head'] ?? '');
      yield new Assertion(
         description: 'Deferred route setting CSP via __invoke(headers:) keeps it verbatim with 1 wire line',
         fallback: "Deferred prepare() CSP mismatch: {$evidence}"
      )
         ->expect([
            $Probe->deferredPrepared['code'] ?? 0,
            $extractCsp($headPrepared),
            (string) ($Probe->deferredPrepared['body'] ?? ''),
         ])
         ->to->be([200, [1, 'Content-Security-Policy', $preparedPolicy], 'deferred-prepared'])
         ->assert();

      $headDefDefault = (string) ($Probe->deferredDefault['head'] ?? '');
      yield new Assertion(
         description: 'Deferred route without custom CSP receives configured fallback CSP on the wire',
         fallback: "Deferred default CSP mismatch: {$evidence}"
      )
         ->expect([
            $Probe->deferredDefault['code'] ?? 0,
            $extractCsp($headDefDefault),
            (string) ($Probe->deferredDefault['body'] ?? ''),
         ])
         ->to->be([200, [1, 'Content-Security-Policy', $defaultPolicy], 'deferred-default'])
         ->assert();

      $headSyncLower = (string) ($Probe->syncLower['head'] ?? '');
      yield new Assertion(
         description: 'Sync route setting lowercase content-security-policy keeps exact casing and value with 1 wire line',
         fallback: "Sync lowercase CSP mismatch: {$evidence}"
      )
         ->expect([
            $Probe->syncLower['code'] ?? 0,
            $extractCsp($headSyncLower),
            $hasExactHeader($headSyncLower, 'X-Frame-Options: SAMEORIGIN'),
            (string) ($Probe->syncLower['body'] ?? ''),
         ])
         ->to->be([200, [1, 'content-security-policy', $sandboxPolicy], true, 'sync-lower'])
         ->assert();

      $headSyncDefault = (string) ($Probe->syncDefault['head'] ?? '');
      yield new Assertion(
         description: 'Sync route without custom CSP after custom-CSP requests receives configured fallback CSP cleanly',
         fallback: "Sync default CSP mismatch: {$evidence}"
      )
         ->expect([
            $Probe->syncDefault['code'] ?? 0,
            $extractCsp($headSyncDefault),
            (string) ($Probe->syncDefault['body'] ?? ''),
         ])
         ->to->be([200, [1, 'Content-Security-Policy', $defaultPolicy], 'sync-default'])
         ->assert();
   })
);
