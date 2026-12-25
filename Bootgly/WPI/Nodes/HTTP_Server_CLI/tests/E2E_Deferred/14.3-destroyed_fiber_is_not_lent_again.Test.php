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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * A client leaves while its deferral sleeps, and the `finally` of the work
 * throws: that error takes the place of the unwinding, so the Fiber PHP is
 * destroying reaches the end of its job as any other. It can never suspend
 * again, so it must not wait in the pool for the next deferral, of another
 * client.
 */
$Probe = new class {
   public bool $unwound = false;
   /** @var array<int,array{int,string}> */
   public array $next = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Socket = Client::open($hostPort);
         fwrite($Socket, Client::request('/lent/leave', $testIndex));
         $Other = Client::open($hostPort);
         $until = static function (string $mark) use ($Other, $testIndex): bool {
            $deadline = hrtime(true) + 8_000_000_000;

            do {
               usleep(5_000);
               $seen = Client::send($Other, Client::request('/lent/state', $testIndex), 6.0)['body'] === $mark;
            }
            while ($seen === false && hrtime(true) < $deadline);

            // :
            return $seen;
         };
         $until('sleeping');

         // @ Leave
         Client::close($Socket);
         $Probe->unwound = $until('unwound');

         for ($i = 0; $i < 2; $i++) {
            $answer = Client::send($Other, Client::request('/lent/next', $testIndex), 6.0);
            $Probe->next[] = [$answer['code'], $answer['code'] === 200 ? $answer['body'] : ''];
         }

         Client::close($Other);
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      /** @var stdClass $Shared */
      $Shared = $GLOBALS['BOOTGLY_E2E_LENT'] ??= (object) ['state' => ''];

      yield $Router->route('/lent/leave', static fn (Request $Request, Response $Response) => $Response->defer(
         static function (Response $Response) use ($Shared): void {
            try {
               $Shared->state = 'sleeping';
               $Response->sleep(30);
            }
            finally {
               $Shared->state = 'unwound';

               throw new RuntimeException('The cleanup failed.');
            }
         }
      ), GET);
      yield $Router->route('/lent/state', static fn (Request $Request, Response $Response) => $Response(body: $Shared->state), GET);
      yield $Router->route('/lent/next', static fn (Request $Request, Response $Response) => $Response->defer(
         static function (Response $Response): void {
            $Response->sleep(0.01);
            $Response(body: 'served');
         }
      ), GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      yield new Assertion(
         description: 'The deferrals that follow are served',
         fallback: 'A deferral took a Fiber that is gone: ' . json_encode([$Probe->error, $Probe->unwound, $Probe->next])
      )
         ->expect([$Probe->error, $Probe->unwound, $Probe->next])
         ->to->be(['', true, [[200, 'served'], [200, 'served']]])
         ->assert();
   })
);
