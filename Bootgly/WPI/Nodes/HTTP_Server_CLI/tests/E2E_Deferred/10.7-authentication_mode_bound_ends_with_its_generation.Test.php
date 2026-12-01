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

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Bearer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * The guard bound of the deferring mode belongs to its generation: a guard
 * chain still parked once that generation settled is never interrupted by
 * it. The chain here runs on a Fiber the application owns and schedules on
 * the reactor itself (`TCP_Server_CLI::$Event`, an internal but visible
 * surface) — no eviction or disarm reaches it when the request it re-entered
 * the mode for is answered, so the deadline's own generation check is the
 * only thing that keeps the bound from cutting it.
 *
 * Asserted: no `Timeout` reaches the parked chain, and its park ends at
 * about its own 1.5 s — never at the 0.3 s bound.
 */
$Server = new class {
   /** @var array<int,array{0:string,1:float}> */
   public array $log = [];
   public bool $inner = false;
   public float $started = 0.0;
};
$Bearer = new Bearer(
   Resolver: static function (string $token, Request $Request) use ($Server): mixed {
      // ? The outer chain, on the deferral's own Fiber: authenticated at once
      if ($token !== 'tok-inner' || $Server->inner === false) {
         return $token === 'tok-inner' ? 'alice' : null;
      }
      $Server->inner = false;

      // ! The inner chain, on the application's Fiber: it parks raw on the
      //   reactor — wait() suspends only a Fiber defer() created
      [$Never, $Hold] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($Never, false);
      $Server->log[] = ['park', microtime(true) - $Server->started];
      try {
         Fiber::suspend(Readiness::read($Never, microtime(true) + 1.5));
         $Server->log[] = ['resumed', microtime(true) - $Server->started];
      }
      catch (Throwable $Throwable) {
         $Server->log[] = [$Throwable::class, microtime(true) - $Server->started];

         throw $Throwable;
      }
      finally {
         fclose($Never);
         fclose($Hold);
      }

      return 'inner';
   }
);
$Mode = new Authentication(new Authenticating($Bearer), deferred: true, timeout: 0.3);
$Probe = new class {
   /** @var array<string,array<string,mixed>> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         // @ The outer request is answered at once; its inner chain stays parked
         $Socket = Client::open($hostPort);
         $Probe->answers['outer'] = Client::send($Socket, Client::request('/am7/outer', $testIndex, ['Authorization' => 'Bearer tok-inner']), 4.0);
         Client::close($Socket);
         // @@ Read the inner chain's log until it ended (past the 0.3 s bound
         //    and the 1.5 s park), for 4 s at most
         $deadline = microtime(true) + 4.0;
         do {
            usleep(250_000);
            $Socket = Client::open($hostPort);
            $Probe->answers['log'] = Client::send($Socket, Client::request('/am7/log', $testIndex), 4.0);
            Client::close($Socket);
            $body = (string) ($Probe->answers['log']['body'] ?? '');
         } while (
            str_contains($body, '"settled"') === false
            && str_contains($body, '"threw ') === false
            && microtime(true) < $deadline
         );
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $Probe->error = "{$class}: {$Throwable->getMessage()}";
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Mode, $Server): Generator {
      yield $Router->route('/am7/outer', static function (Request $Request, Response $Response) use ($Mode, $Server) {
         // @ Re-enter the mode on an application Fiber the reactor schedules:
         //   the stacked chain arms its bound on this request's generation
         $Server->started = microtime(true);
         $Server->inner = true;
         $Inner = new Fiber(static function () use ($Mode, $Request, $Response, $Server): void {
            try {
               $Mode->process($Request, $Response, static fn (object $Request, object $Response): object => $Response);
               $Server->log[] = ['settled', microtime(true) - $Server->started];
            }
            catch (Throwable $Throwable) {
               $class = $Throwable::class;
               $Server->log[] = ["threw {$class}", microtime(true) - $Server->started];
            }
         });
         $value = $Inner->start();
         TCP_Server_CLI::$Event->schedule($Inner, $value);

         // : The generation completes while the inner chain is parked
         return $Response(body: 'outer');
      }, GET, middlewares: [$Mode]);
      yield $Router->route('/am7/log', static function (Request $Request, Response $Response) use ($Server) {
         $Response->JSON->send($Server->log);

         return $Response;
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);
      $log = json_decode((string) ($A['log']['body'] ?? ''), true);
      $log = is_array($log) ? $log : [];
      // ! When the inner park ended, if it did
      $resumed = 0.0;
      foreach ($log as $entry) {
         if (is_array($entry) && ($entry[0] ?? null) === 'resumed') {
            $resumed = (float) ($entry[1] ?? 0.0);
         }
      }

      yield new Assertion(
         description: 'The request that re-entered the mode is answered at once',
         fallback: "The outer request was not answered: {$evidence}"
      )
         ->expect([$A['outer']['code'] ?? 0, $A['outer']['body'] ?? null])
         ->to->be([200, 'outer'])
         ->assert();

      yield new Assertion(
         description: 'A guard chain parked past its settled generation is never interrupted by its bound',
         fallback: "A stale guard deadline interrupted a chain after its generation settled: {$evidence}"
      )
         ->expect([
            array_values(array_filter(array_column($log, 0), static fn (mixed $label): bool => str_contains((string) $label, 'Timeout'))),
            $resumed >= 1.4
         ])
         ->to->be([[], true])
         ->assert();
   })
);
