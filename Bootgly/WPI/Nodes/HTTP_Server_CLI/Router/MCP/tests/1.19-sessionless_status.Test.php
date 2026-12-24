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
 * The status of a sessionless answer follows its error: `-32601` (an unknown
 * method, a method the stateless revision removed) → `404`; `-32021` raised
 * by the Caller → `400`; any other error — `-32602` for an unknown resource —
 * `200`. An answer that is not `200` is JSON even to a client that prefers a
 * stream; a `200` — a success or an error — follows the client's `Accept`.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']], ['name' => 'needs', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context): array {
      if ($name === 'needs') {
         throw new RPC\JSON\Fault(RPC\MCP::MISSING_CAPABILITY, 'Missing required client capability', [
            'requiredCapabilities' => ['sampling' => new stdClass]
         ]);
      }

      return ['content' => [['type' => 'text', 'text' => $name]], 'isError' => false];
   },
   Resources: static fn (mixed $context): array => [['uri' => 'file:///a', 'name' => 'a']],
   Reader: static function (string $URI, mixed $context): array {
      throw new RPC\JSON\Fault(RPC\MCP::RESOURCE_NOT_FOUND, 'Resource not found', ['uri' => $URI]);
   },
   stateless: true
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.19:']));
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $meta): string {
      try {
         $A = [];
         $Send = static function (string $method, array $params, null|string $name, string $accept) use ($hostPort, $testIndex, $meta): array {
            $Answer = Client::call($hostPort, $testIndex, [
               'jsonrpc' => '2.0', 'id' => 3, 'method' => $method, 'params' => $params + ['_meta' => $meta]
            ], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method, 'Accept' => $accept] + ($name === null ? [] : ['Mcp-Name' => $name]));

            return [$Answer['code'], $Answer['headers']['content-type'] ?? '', $Answer['json']['error']['code'] ?? null];
         };

         $A['unknown-method'] = $Send('nope/nope', [], null, 'application/json, text/event-stream');
         $A['removed-method'] = $Send('ping', [], null, 'application/json, text/event-stream');
         $A['unknown-method-stream'] = $Send('nope/nope', [], null, 'text/event-stream');
         $A['missing-capability'] = $Send('tools/call', ['name' => 'needs', 'arguments' => []], 'needs', 'text/event-stream');
         $A['unknown-resource'] = $Send('resources/read', ['uri' => 'file:///zz'], 'file:///zz', 'application/json');
         $A['unknown-resource-stream'] = $Send('resources/read', ['uri' => 'file:///zz'], 'file:///zz', 'text/event-stream');
         $A['success-stream'] = $Send('tools/call', ['name' => 'echo', 'arguments' => []], 'echo', 'text/event-stream');

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'an unknown or removed method is 404 with -32601, as JSON even to a stream-only client',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['unknown-method'] ?? null, $A['removed-method'] ?? null, $A['unknown-method-stream'] ?? null])
         ->to->be([
            [404, 'application/json', -32601],
            [404, 'application/json', -32601],
            [404, 'application/json', -32601]
         ])
         ->assert();

      yield new Assertion(
         description: 'a missing client capability raised by the Caller is 400 with -32021, as JSON',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['missing-capability'] ?? null)
         ->to->be([400, 'application/json', -32021])
         ->assert();

      yield new Assertion(
         description: 'an unknown resource is 200 with -32602, on a stream to a stream-only client',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['unknown-resource'] ?? null, $A['unknown-resource-stream'] ?? null])
         ->to->be([[200, 'application/json', -32602], [200, 'text/event-stream', -32602]])
         ->assert();

      yield new Assertion(
         description: 'a success follows the Accept: one event on a stream',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['success-stream'] ?? null)
         ->to->be([200, 'text/event-stream', null])
         ->assert();
   })
);
