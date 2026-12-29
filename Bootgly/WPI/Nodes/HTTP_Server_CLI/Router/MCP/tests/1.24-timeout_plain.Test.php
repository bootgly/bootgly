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
 * `timeout` on the plain path: the call's deferral is bounded by the route's
 * budget, not the server default (here 1 s, set by an outermost middleware
 * around the route and restored after it). With `timeout: 3` a tool parked
 * 2 s completes and one parked 5 s is answered JSON-RPC `-32001` (HTTP 200)
 * after 3 s; with `timeout: 0` the server default bounds it. The sessionless
 * path honours `timeout` the same way.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'park', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context): array {
      // @ A tool that awaits I/O for the given seconds
      $WPI = WPI;
      $until = microtime(true) + (float) ($arguments['seconds'] ?? 0);
      while (microtime(true) < $until) {
         $WPI->Response->wait();
      }

      return ['content' => [['type' => 'text', 'text' => 'done']], 'isError' => false];
   },
   stateless: true
);
$Bounded = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.24-bounded:']), timeout: 3);
$Default = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.24-default:']));
// ! The server default, for this route only — restored after it
$Harness = new class implements Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      $saved = Response::$deferredTimeout;
      Response::$deferredTimeout = 1;
      try {
         return $Next($Request, $Response);
      }
      finally {
         Response::$deferredTimeout = $saved;
      }
   }
};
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
      $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
      // @ One timed call: [status, JSON-RPC error code or 'ok', elapsed seconds]
      $Call = static function (string $route, float $seconds, array $headers, bool $stateless = false) use ($hostPort, $testIndex, $meta): array {
         $params = ['name' => 'park', 'arguments' => ['seconds' => $seconds]];
         if ($stateless) {
            $params['_meta'] = $meta;
            $headers += ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'park'];
         }
         $start = hrtime(true);
         $Answer = Client::exchange(
            $hostPort,
            $testIndex,
            'POST',
            $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-Route' => $route, 'X-User' => 'alice'],
            (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => $params]),
            timeout: 6.0
         );
         $elapsed = (hrtime(true) - $start) / 1e9;
         $decoded = json_decode($Answer['body'], true);
         $outcome = is_array($decoded) ? ($decoded['error']['code'] ?? (isSet($decoded['result']) ? 'ok' : 'none')) : 'none';

         return [$Answer['code'], $outcome, round($elapsed, 2)];
      };
      try {
         $A = [];
         $session = static function (string $route) use ($hostPort, $testIndex, $initialize): array {
            $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => $route, 'X-User' => 'alice']);

            return ['Mcp-Session-Id' => $Init['headers']['mcp-session-id'] ?? ''];
         };
         $Bounded = $session('bounded');
         $A['bounded-within'] = $Call('bounded', 2.0, $Bounded);
         $A['bounded-past'] = $Call('bounded', 5.0, $Bounded);
         $A['default-past'] = $Call('default', 2.0, $session('default'));
         $A['sessionless-within'] = $Call('bounded', 2.0, [], true);
         $A['sessionless-past'] = $Call('bounded', 5.0, [], true);

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Bounded, $Default, $Harness): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Bounded, $Default): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = $Request->Header->get('X-Route') === 'default' ? $Default : $Bounded;

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE], middlewares: [$Harness]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);
      $Within = static fn (mixed $answer, float $from, float $to): bool => is_array($answer)
         && $answer[2] >= $from && $answer[2] < $to;

      yield new Assertion(
         description: 'with timeout: 3 a tool parked 2 s completes, past the 1 s server default',
         fallback: "Failed — {$evidence}"
      )
         ->expect([($A['bounded-within'] ?? [])[0] ?? 0, ($A['bounded-within'] ?? [])[1] ?? null])
         ->to->be([200, 'ok'])
         ->assert();

      yield new Assertion(
         description: 'a tool parked 5 s is answered -32001 (HTTP 200) after the route\'s 3 s',
         fallback: "Failed — {$evidence}"
      )
         ->expect([($A['bounded-past'] ?? [])[0] ?? 0, ($A['bounded-past'] ?? [])[1] ?? null, $Within($A['bounded-past'] ?? null, 3.0, 4.5)])
         ->to->be([200, -32001, true])
         ->assert();

      yield new Assertion(
         description: 'with timeout: 0 the server default (1 s) bounds the call',
         fallback: "Failed — {$evidence}"
      )
         ->expect([($A['default-past'] ?? [])[1] ?? null, $Within($A['default-past'] ?? null, 1.0, 1.9)])
         ->to->be([-32001, true])
         ->assert();

      yield new Assertion(
         description: 'the sessionless path honours timeout: 2 s completes, 5 s is -32001 after 3 s',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            ($A['sessionless-within'] ?? [])[1] ?? null,
            ($A['sessionless-past'] ?? [])[1] ?? null,
            $Within($A['sessionless-past'] ?? null, 3.0, 4.5)
         ])
         ->to->be(['ok', -32001, true])
         ->assert();
   })
);
