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
 * The sessionless path (core switch on): a `2026-07-28` client discovers,
 * lists and calls without a session — JSON or one-event stream, no
 * `Mcp-Session-Id` minted — while a `2025-11-25` client keeps its session on
 * the same endpoint, interleaved; a tool annotated with `x-mcp-header` is
 * listed to the session client only; a notification is `202`. With the switch
 * off the router is unchanged: the same request is refused for its missing
 * session.
 */
$build = static fn (bool $stateless): RPC\MCP => new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [
      ['name' => 'echo', 'inputSchema' => ['type' => 'object']],
      ['name' => 'region', 'inputSchema' => ['type' => 'object', 'properties' => ['r' => ['type' => 'string', 'x-mcp-header' => 'Region']]]]
   ],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => (string) json_encode([$name, $arguments])]],
      'isError' => false
   ],
   stateless: $stateless
);
$On = new MCP($build(true), Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.17:']));
$Off = new MCP($build(false), Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.17-off:']));
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
$initialize = [
   'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
   'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
];
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $meta, $initialize): string {
      try {
         $A = [];
         $Message = static fn (string $method, array $params = [], int $id = 7): array => [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params + ['_meta' => $meta]
         ];
         $Headers = static fn (string $method, null|string $name = null): array => [
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method
         ] + ($name === null ? [] : ['Mcp-Name' => $name]);
         $Names = static fn (array $Answer): array => array_column($Answer['json']['result']['tools'] ?? [], 'name');

         // @ Discovery, listing and a call without a session
         $Discover = Client::call($hostPort, $testIndex, $Message('server/discover'), $Headers('server/discover'));
         $A['discover'] = [
            $Discover['code'],
            $Discover['json']['result']['supportedVersions'] ?? null,
            isset($Discover['headers']['mcp-session-id'])
         ];
         $List = Client::call($hostPort, $testIndex, $Message('tools/list'), $Headers('tools/list'));
         $A['list'] = [$List['code'], $Names($List), isset($List['headers']['mcp-session-id'])];
         $Call = Client::call($hostPort, $testIndex, $Message('tools/call', ['name' => 'echo', 'arguments' => ['a' => 1]]), $Headers('tools/call', 'echo') + ['Accept' => 'application/json']);
         $A['call'] = [
            $Call['code'],
            $Call['headers']['content-type'] ?? '',
            $Call['json']['result']['content'][0]['text'] ?? null,
            $Call['json']['result']['resultType'] ?? null
         ];
         $Stream = Client::call($hostPort, $testIndex, $Message('tools/call', ['name' => 'echo', 'arguments' => ['b' => 2]]), $Headers('tools/call', 'echo') + ['Accept' => 'text/event-stream']);
         $A['stream'] = [$Stream['code'], $Stream['headers']['content-type'] ?? '', $Stream['json']['result']['content'][0]['text'] ?? null];
         $Notification = Client::exchange($hostPort, $testIndex, 'POST', ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $Headers('notifications/cancelled'), (string) json_encode([
            'jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 7, '_meta' => $meta]
         ]));
         $A['notification'] = [$Notification['code'], $Notification['body']];

         // @ A session client on the same endpoint, interleaved with the sessionless one
         $Init = Client::call($hostPort, $testIndex, $initialize, ['X-User' => 'alice']);
         $session = ['X-User' => 'alice', 'Mcp-Session-Id' => $Init['headers']['mcp-session-id'] ?? ''];
         $Legacy = Client::call($hostPort, $testIndex, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
         $Between = Client::call($hostPort, $testIndex, $Message('tools/call', ['name' => 'echo', 'arguments' => []]), $Headers('tools/call', 'echo'));
         $Again = Client::call($hostPort, $testIndex, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => []]], $session);
         $A['interleaved'] = [$Init['code'], $Legacy['code'], $Names($Legacy), $Between['code'], $Again['code'], isset($Again['json']['result']['resultType'])];

         // @ Switch off: the router is unchanged
         $Off = Client::call($hostPort, $testIndex, $Message('tools/call', ['name' => 'echo', 'arguments' => []]), $Headers('tools/call', 'echo') + ['X-Switch' => 'off']);
         $A['off'] = [$Off['code'], $Off['json']['error']['code'] ?? null, $Off['json']['error']['message'] ?? null];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($On, $Off): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($On, $Off): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = $Request->Header->get('X-Switch') === 'off' ? $Off : $On;

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'server/discover answers without a session, listing only the stateless revision',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['discover'] ?? null)
         ->to->be([200, ['2026-07-28'], false])
         ->assert();

      yield new Assertion(
         description: 'tools/list without a session leaves the x-mcp-header tool out',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['list'] ?? null)
         ->to->be([200, ['echo'], false])
         ->assert();

      yield new Assertion(
         description: 'tools/call without a session answers JSON with its resultType',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['call'] ?? null)
         ->to->be([200, 'application/json', '["echo",{"a":1}]', 'complete'])
         ->assert();

      yield new Assertion(
         description: 'a client that prefers a stream gets one event',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['stream'] ?? null)
         ->to->be([200, 'text/event-stream', '["echo",{"b":2}]'])
         ->assert();

      yield new Assertion(
         description: 'a notification is 202 with no body',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['notification'] ?? null)
         ->to->be([202, ''])
         ->assert();

      yield new Assertion(
         description: 'a session client keeps its session, sees every tool and session answers, interleaved with the sessionless one',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['interleaved'] ?? null)
         ->to->be([200, 200, ['echo', 'region'], 200, 200, false])
         ->assert();

      yield new Assertion(
         description: 'switch off: the sessionless request is refused for its missing session, as before',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['off'] ?? null)
         ->to->be([400, -32000, 'Bad Request: Mcp-Session-Id header is required'])
         ->assert();
   })
);
