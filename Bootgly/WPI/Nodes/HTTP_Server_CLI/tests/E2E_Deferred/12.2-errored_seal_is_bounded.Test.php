<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * RES-15: deferred work that throws is answered by the Catcher, and the
 * errored answer still goes through the sealing pass and the Session save —
 * both bounded by the boundary walk's deadline (the work's budget, counted
 * from the error and again from each expiry). A seal that parks 10 s on the errored answer is
 * interrupted one budget later and the answer goes out: `500` at about one
 * budget, never after the seal's park.
 */
$Parker = new class implements Middleware, Sealing {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      return $Next($Request, $Response);
   }

   public function seal (Request $Request, Response $Response): void
   {
      // ? Only the errored answer parks
      if ($Response->code !== 500) {
         return;
      }

      // ! Parked on the generation's own Response, bound to this segment
      $WPI = WPI;
      Routes::park($WPI->Response, 10.0);
   }
};
$Probe = new class {
   /** @var array<string,mixed> */
   public array $errored = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Socket = Client::open($hostPort);
         $Probe->errored = Client::send($Socket, Client::request('/deferred/errored/seal', $testIndex), 6.0);
         Client::close($Socket);
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $Probe->error = "{$class}: {$Throwable->getMessage()}";
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Parker): Generator {
      yield $Router->route('/deferred/errored/seal', static function (Request $Request, Response $Response) {
         return $Response->defer(static function (Response $Response): void {
            throw new RuntimeException('RES-15 errored work');
         }, timeout: 1.0);
      }, GET, [$Parker]);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'code' => $Probe->errored['code'] ?? null, 'elapsed' => $Probe->errored['elapsed'] ?? null]);
      $elapsed = $Probe->errored['elapsed'] ?? 99.0;

      yield new Assertion(
         description: 'A seal that parks on the errored answer is interrupted one budget later: 500 at about one budget',
         fallback: "The errored seal ran unbounded: {$evidence}"
      )
         ->expect([$Probe->errored['code'] ?? 0, $elapsed >= 0.8 && $elapsed < 3.0])
         ->to->be([500, true])
         ->assert();

      yield new Assertion(
         description: 'The keep-alive connection still answers',
         fallback: "final ping failed: {$response}"
      )
         ->expect(str_starts_with($response, 'HTTP/1.1 200'))
         ->to->be(true)
         ->assert();
   })
);
