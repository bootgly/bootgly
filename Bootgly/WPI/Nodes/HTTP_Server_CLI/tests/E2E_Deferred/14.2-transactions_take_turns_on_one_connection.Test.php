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
use Bootgly\ADI\Databases\SQL;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Backend;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Several deferrals at once, each with a `transact()`, on a pool of one
 * connection: inside `defer()` a wait gives control back, for a connection
 * too. Each gets it when the one before is done — none is refused, as a wait
 * that holds the worker would be — and the worker answers others meanwhile.
 */
$Probe = new class {
   /** @var array<int,array<string,mixed>> */
   public array $answers = [];
   /** @var array<string,mixed> */
   public array $ping = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),
   skip: function_exists('pcntl_fork') === false,

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $Backend = null;

      try {
         $Backend = new Backend('pgsql', 0.0);
         $Sockets = [];

         for ($i = 0; $i < 3; $i++) {
            $Sockets[$i] = Client::open($hostPort);
            fwrite($Sockets[$i], Client::request("/turns/{$Backend->port}", $testIndex));
         }

         usleep(150_000);
         $Socket = Client::open($hostPort);
         $Probe->ping = Client::send($Socket, Client::request('/deferred/ping', $testIndex), 6.0);
         Client::close($Socket);

         foreach ($Sockets as $i => $Socket) {
            $deadline = hrtime(true) + 6_000_000_000;

            // @@ One after the other: the statement of each is held until now
            do {
               $Backend->release();
               $read = [$Socket];
               $write = $except = null;
            }
            while (stream_select($read, $write, $except, 0, 20_000) === 0 && hrtime(true) < $deadline);

            // ! Nothing more to send: its answer is on the way
            $Probe->answers[$i] = Client::send($Socket, '', 6.0);
            Client::close($Socket);
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         $Backend?->stop();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      /** @var stdClass $Shared */
      $Shared = $GLOBALS['BOOTGLY_E2E_TURNS'] ??= new stdClass;

      yield $Router->route('/turns/:port', function (Request $Request, Response $Response) use ($Shared) {
         $Shared->Database ??= new SQL([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => (int) $this->Params->port,
            'timeout' => 20.0,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => 1],
         ]);

         return $Response->defer(static function (Response $Response) use ($Shared): void {
            $Database = $Response->mount(new Database($Shared->Database), 'Database');

            try {
               $answer = $Database->transact(static fn (): string => $Database->query('SELECT 1 HOLD')->error ?? 'done');
            }
            catch (Throwable $Throwable) {
               $answer = $Throwable->getMessage();
            }

            $Response(body: $answer);
         });
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode([$Probe->error, $Probe->answers, $Probe->ping]);

      yield new Assertion(
         description: 'Every deferral gets its turn on the only connection',
         fallback: "A deferral was not served: {$evidence}"
      )
         ->expect([$Probe->error, array_column($Probe->answers, 'body')])
         ->to->be(['', ['done', 'done', 'done']])
         ->assert();

      // ! None of them can end before that answer; a wait that held the worker
      //   would hold it for a second
      yield new Assertion(
         description: 'The worker answers others meanwhile',
         fallback: "The worker was held: {$evidence}"
      )
         ->expect([$Probe->ping['body'] ?? null, ($Probe->ping['elapsed'] ?? 9.0) < 0.5])
         ->to->be(['pong', true])
         ->assert();
   })
);
