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
 * `SecureHeaders` with a custom `permissionsPolicy` seals deferred responses
 * at settlement with that exact header value on the wire.
 */
$policy = 'camera=(self), microphone=(), geolocation=(self)';
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answer = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),
   middlewares: [new SecureHeaders(permissionsPolicy: $policy)],

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Socket = Client::open($hostPort);
         $Probe->answer = Client::send(
            $Socket,
            Client::request('/deferred/secure-headers/custom-policy', $testIndex),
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

   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      yield $Router->route('/deferred/secure-headers/custom-policy', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            Routes::park($Response, 0.05);
            $Response(body: 'custom-policy');
         });
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe, $policy): Generator {
      $head = (string) ($Probe->answer['head'] ?? '');
      $evidence = json_encode(['error' => $Probe->error, 'answer' => $Probe->answer]);

      yield new Assertion(
         description: 'A deferred response carries the custom Permissions-Policy header on the wire',
         fallback: "Custom Permissions-Policy missing on deferred wire: {$evidence}"
      )
         ->expect([
            $Probe->answer['code'] ?? 0,
            stripos($head, "\r\nPermissions-Policy: {$policy}") !== false,
            (string) ($Probe->answer['body'] ?? ''),
         ])
         ->to->be([200, true, 'custom-policy'])
         ->assert();
   })
);
