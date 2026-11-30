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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * RES-13: a deferral's budget bounds every suspension of its work, not only
 * the first. Work that catches the `Response\Timeout` and parks again is
 * interrupted again one budget later: a catch-and-repark is answered by the
 * Catcher's 503 at about two budgets, never after its 10 s park, and work
 * that catches three times is interrupted three times.
 */
$Probe = new class {
   /** @var array<string,mixed> */
   public array $repark = [];
   /** @var array<string,mixed> */
   public array $counted = [];
   /** @var array<string,mixed> */
   public array $after = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Socket = Client::open($hostPort);
         $Probe->repark = Client::send($Socket, Client::request('/deferred/rearm/repark', $testIndex), 6.0);
         Client::close($Socket);

         $Socket = Client::open($hostPort);
         $Probe->counted = Client::send($Socket, Client::request('/deferred/rearm/counted', $testIndex), 6.0);
         Client::close($Socket);

         // @ A pooled Fiber that ran a re-armed job serves the next one
         //   without a stale Timeout
         $Socket = Client::open($hostPort);
         $Probe->after = Client::send($Socket, Client::request('/deferred/rearm/quick', $testIndex), 6.0);
         Client::close($Socket);
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      yield $Router->route('/deferred/rearm/repark', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            try {
               Routes::park($Response, 10.0);
            }
            catch (Timeout) {
               // ? Swallowed: the work parks again
            }
            Routes::park($Response, 10.0);
            $Response->JSON->send(['escaped' => true]);
         }, timeout: 0.5);
      }, GET);
      yield $Router->route('/deferred/rearm/counted', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            $caught = 0;
            // @@
            for ($round = 0; $round < 3; $round++) {
               try {
                  Routes::park($Response, 10.0);
               }
               catch (Timeout) {
                  $caught++;
               }
            }
            $Response->JSON->send(['caught' => $caught]);
         }, timeout: 0.5);
      }, GET);
      yield $Router->route('/deferred/rearm/quick', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            Routes::park($Response, 0.8);
            $Response->JSON->send(['quick' => true]);
         }, timeout: 2.0);
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'repark' => $Probe->repark, 'counted' => $Probe->counted, 'after' => $Probe->after]);
      $counted = json_decode((string) ($Probe->counted['body'] ?? ''), true);
      $counted = is_array($counted) ? $counted : [];

      yield new Assertion(
         description: 'Work that catches the Timeout and parks again is interrupted again: 503 at about two budgets',
         fallback: "The second park ran unbounded: {$evidence}"
      )
         ->expect([$Probe->repark['code'] ?? 0, ($Probe->repark['elapsed'] ?? 99.0) >= 0.8 && ($Probe->repark['elapsed'] ?? 99.0) < 2.5])
         ->to->be([503, true])
         ->assert();

      yield new Assertion(
         description: 'Work that catches three times is interrupted three times, one budget apart',
         fallback: "Not every park was interrupted: {$evidence}"
      )
         ->expect([$Probe->counted['code'] ?? 0, $counted['caught'] ?? null, ($Probe->counted['elapsed'] ?? 99.0) >= 1.3 && ($Probe->counted['elapsed'] ?? 99.0) < 3.5])
         ->to->be([200, 3, true])
         ->assert();

      yield new Assertion(
         description: 'The next deferral on the worker runs to its end within its own budget',
         fallback: "A stale deadline reached the next job: {$evidence}"
      )
         ->expect([$Probe->after['code'] ?? 0, $Probe->after['body'] ?? null])
         ->to->be([200, '{"quick":true}'])
         ->assert();
   })
);
