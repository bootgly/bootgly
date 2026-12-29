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
 * No session on the sessionless path: an `Mcp-Session-Id` — a live session of
 * the caller's, another principal's or an unknown one — is ignored, never
 * echoed, never renewed, and never reaches the application's closures — whose
 * request keeps its cookie parser charged to the snapshot's ledger; no
 * session is minted. A session client that sends a
 * stateless header with a modern body is served sessionless (its session id
 * ignored): the one change a session client can observe. Its session stays
 * live and is renewed by its own next session request. `GET` and `DELETE`
 * serve sessions only.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => $context instanceof Request
         ? (string) json_encode([$context->identity, $context->Header->get('Mcp-Session-Id'), $context->Header->Cookies->Bodies !== null])
         : ''
      ]],
      'isError' => false
   ],
   stateless: true
);
$Store = new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.20:']);
$Transport = new MCP($Server, Cache: $Store);
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $meta, $Store): string {
      try {
         $A = [];
         $call = ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => [], '_meta' => $meta]];
         $stateless = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'echo'];
         $Init = Client::call($hostPort, $testIndex, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
         ], ['X-User' => 'alice']);
         $id = $Init['headers']['mcp-session-id'] ?? '';
         $key = "session:{$id}";
         $A['init'] = [$Init['code'], strlen($id), $Store->remain($key) <= 60];

         // @ The session client sends a stateless header with a modern body
         $Mine = Client::call($hostPort, $testIndex, $call, ['X-User' => 'alice', 'Mcp-Session-Id' => $id] + $stateless);
         $A['mine'] = [
            $Mine['code'],
            $Mine['json']['result']['content'][0]['text'] ?? null,
            $Mine['json']['result']['resultType'] ?? null,
            isset($Mine['headers']['mcp-session-id']),
            $Store->remain($key) <= 60
         ];
         // @ Another principal's session id, an unknown one, none
         $Theirs = Client::call($hostPort, $testIndex, $call, ['X-User' => 'bob', 'Mcp-Session-Id' => $id] + $stateless);
         $unknown = str_repeat('f', 32);
         $Unknown = Client::call($hostPort, $testIndex, $call, ['X-User' => 'bob', 'Mcp-Session-Id' => $unknown] + $stateless);
         $None = Client::call($hostPort, $testIndex, $call, ['X-User' => 'bob'] + $stateless);
         $A['ignored'] = [
            [$Theirs['code'], $Theirs['json']['result']['content'][0]['text'] ?? null, isset($Theirs['headers']['mcp-session-id'])],
            [$Unknown['code'], $Unknown['json']['result']['content'][0]['text'] ?? null, isset($Unknown['headers']['mcp-session-id'])],
            [$None['code'], $None['json']['result']['content'][0]['text'] ?? null, isset($None['headers']['mcp-session-id'])],
            $Store->remain($key) <= 60,
            $Store->check("session:{$unknown}")
         ];

         // @ The session is still live: its own session request renews it
         $Legacy = Client::call($hostPort, $testIndex, ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list'], ['X-User' => 'alice', 'Mcp-Session-Id' => $id]);
         $A['legacy'] = [$Legacy['code'], $Store->remain($key) > 60];

         // @ GET and DELETE serve sessions only
         $A['get'] = Client::exchange($hostPort, $testIndex, 'GET', ['Accept' => 'text/event-stream', 'MCP-Protocol-Version' => '2026-07-28'])['code'];
         $A['delete'] = Client::exchange($hostPort, $testIndex, 'DELETE', ['MCP-Protocol-Version' => '2026-07-28'])['code'];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         $Request->identity = $Request->Header->get('X-User');

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'a session client opens a session (provisional lifetime)',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['init'] ?? null)
         ->to->be([200, 32, true])
         ->assert();

      yield new Assertion(
         description: 'its stateless header with a modern body is served sessionless: no session echoed, renewed or seen by the tool (its cookies still charged)',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['mine'] ?? null)
         ->to->be([200, '["alice",null,true]', 'complete', false, true])
         ->assert();

      yield new Assertion(
         description: "another principal's, an unknown or no session id: ignored, nothing minted or renewed",
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['ignored'] ?? null)
         ->to->be([[200, '["bob",null,true]', false], [200, '["bob",null,true]', false], [200, '["bob",null,true]', false], true, false])
         ->assert();

      yield new Assertion(
         description: 'the session stays live and its own session request renews it',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['legacy'] ?? null)
         ->to->be([200, true])
         ->assert();

      yield new Assertion(
         description: 'GET and DELETE without a session are refused as before (400)',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['get'] ?? null, $A['delete'] ?? null])
         ->to->be([400, 400])
         ->assert();
   })
);
