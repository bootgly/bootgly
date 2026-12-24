<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Ended sessions do not count against the bound (`sessions: 2`, TTL 2 s, no
 * streams): a session that expired — newer than a live one — is pruned from
 * its principal's index, so the next `initialize` ends nothing; `DELETE`
 * drops its id from the index at once, and the live session older than it
 * survives the next `initialize`. A route of the same store with a shorter
 * session lifetime keeps an index of its own: it never shortens the longer
 * route's, so that route's bound still holds after the short index lapsed —
 * and a capped session is served only by the routes keeping its index (`404`
 * on the other lifetime's route, so it can never outlive that index there).
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.27:']), TTL: 2, streams: 0, sessions: 2);
$Long = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.27:']), TTL: 60, streams: 0, sessions: 2);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      $Open = static function (string $user, string $route = 'short') use ($hostPort, $testIndex, $initialize): string {
         return Client::call($hostPort, $testIndex, $initialize, ['X-User' => $user, 'X-Route' => $route])['headers']['mcp-session-id'] ?? '';
      };
      $Use = static function (string $user, string $session, string $route = 'short') use ($hostPort, $testIndex, $list): int {
         return Client::call($hostPort, $testIndex, $list, ['X-User' => $user, 'X-Route' => $route, 'Mcp-Session-Id' => $session])['code'];
      };
      $Index = static function (string $user): mixed {
         $Store = new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.27:']);

         return $Store->fetch('principal:' . hash('sha256', "value:{$user}") . ':2');
      };
      try {
         $A = [];

         // @ An expired session newer than a live one
         $live = $Open('alice');
         $expired = $Open('alice');
         // @@ The older kept alive; the newer never resumed (expires in 2 s)
         for ($tick = 0; $tick < 3; $tick++) {
            usleep(800_000);
            $Use('alice', $live);
         }
         $newest = $Open('alice');
         $A['expired'] = [$Use('alice', $live), $Use('alice', $expired), $Use('alice', $newest)];

         // @ DELETE of the newer session drops its id from the index
         $older = $Open('bob');
         $deleted = $Open('bob');
         $A['delete'] = Client::exchange($hostPort, $testIndex, 'DELETE', ['X-User' => 'bob', 'Mcp-Session-Id' => $deleted])['code'];
         $A['dropped'] = $Index('bob') === [$older];
         $fresh = $Open('bob');
         $A['after-delete'] = [$Use('bob', $older), $Use('bob', $fresh), $Index('bob') === [$older, $fresh]];

         // @ Two lifetimes on one store: the short route's index lapses
         //   without shortening the long route's
         $x1 = $Open('carol', 'long');
         $Open('carol');
         usleep(8_000_000);
         $x2 = $Open('carol', 'long');
         $x3 = $Open('carol', 'long');
         $A['lifetimes'] = [$Use('carol', $x1, 'long'), $Use('carol', $x2, 'long'), $Use('carol', $x3, 'long')];

         // @ A capped session is served only by routes keeping its index
         $short = $Open('dave');
         $long = $Open('dave', 'long');
         $A['crossed'] = [$Use('dave', $short, 'long'), $Use('dave', $long), $Use('dave', $short), $Use('dave', $long, 'long')];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport, $Long): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport, $Long): Response {
         $Request->identity = $Request->Header->get('X-User');

         return ($Request->Header->get('X-Route') === 'long' ? $Long : $Transport)($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'an expired session newer than a live one is pruned: the live one survives the next initialize',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['expired'] ?? null)
         ->to->be([200, 404, 200])
         ->assert();

      yield new Assertion(
         description: 'DELETE drops the id from the index; the older session survives the next initialize',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['delete'] ?? 0, $A['dropped'] ?? null, $A['after-delete'] ?? null])
         ->to->be([204, true, [200, 200, true]])
         ->assert();

      yield new Assertion(
         description: 'a shorter lifetime on the same store never shortens the longer route\'s index: its bound holds',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['lifetimes'] ?? null)
         ->to->be([404, 200, 200])
         ->assert();

      yield new Assertion(
         description: 'a capped session on a route of another lifetime gets 404; on its own it is served',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['crossed'] ?? null)
         ->to->be([404, 404, 200, 200])
         ->assert();
   })
);
