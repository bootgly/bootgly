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
 * MCP `2025-06-18` removed JSON-RPC batches: on a session that agreed that
 * revision or a later one, a batch `POST` (leading whitespace or not) is
 * answered `400` with `-32600 Invalid Request` and no id, and none of its
 * requests runs; a single request still answers. A `2025-03-26` or
 * `2024-11-05` session keeps its batches. The revision is the one the session
 * agreed, not the request's `MCP-Protocol-Version`: a batch without that header
 * is judged by the session's record.
 */
// ! Tool runs, counted across both workers
$Runs = new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.32-runs:']);
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context) use ($Runs): array {
      $Runs->increment('runs');

      return ['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false];
   }
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.32:']));
$Probe = new class {
   /** @var array<string,array{0:int,1:mixed}> */
   public array $answers = [];
   /** @var array<string,int> */
   public array $runs = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $Runs): string {
      $call = static fn (int $id): string => "{\"jsonrpc\":\"2.0\",\"id\":{$id},\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{}}}";
      try {
         foreach (['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'] as $revision) {
            $Init = Client::call($hostPort, $testIndex, [
               'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
               'params' => ['protocolVersion' => $revision, 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
            ]);
            $headers = [
               'Content-Type' => 'application/json',
               'Accept' => 'application/json, text/event-stream',
               'Mcp-Session-Id' => $Init['headers']['mcp-session-id'] ?? '',
               'MCP-Protocol-Version' => $revision
            ];
            $shapes = [
               'batch' => "[{$call(2)},{$call(3)}]",
               'spaced' => " \n[{$call(4)}]",
               'single' => $call(5),
               // ? No MCP-Protocol-Version: the session's own revision decides
               'headerless' => "[{$call(6)}]"
            ];
            foreach ($shapes as $shape => $body) {
               $sent = $shape === 'headerless' ? array_diff_key($headers, ['MCP-Protocol-Version' => true]) : $headers;
               $before = (int) $Runs->fetch('runs');
               $Answer = Client::exchange($hostPort, $testIndex, 'POST', $sent, $body);
               $Probe->runs["{$revision}:{$shape}"] = (int) $Runs->fetch('runs') - $before;
               $Probe->answers["{$revision}:{$shape}"] = [$Answer['code'], json_decode($Answer['body'], associative: true)];
            }
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', $Transport, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $Probe->answers, 'runs' => $Probe->runs]);
      $Shape = static function (string $key) use ($Probe): array {
         [$code, $body] = $Probe->answers[$key] ?? [0, null];
         $body = is_array($body) ? $body : [];

         return [
            $code,
            array_is_list($body) ? array_column($body, 'id') : [array_key_exists('id', $body) ? $body['id'] : 'none', $body['error']['code'] ?? 'none']
         ];
      };

      yield new Assertion(
         description: 'A 2025-06-18+ session: a batch is answered 400 with -32600 and no id, leading whitespace or not',
         fallback: "A batch was served on a revision without batches: {$evidence}"
      )
         ->expect([
            $Shape('2025-11-25:batch'), $Shape('2025-11-25:spaced'), $Shape('2025-11-25:headerless'),
            $Shape('2025-06-18:batch'), $Shape('2025-06-18:spaced'), $Shape('2025-06-18:headerless')
         ])
         ->to->be(array_fill(0, 6, [400, [null, -32600]]))
         ->assert();

      yield new Assertion(
         description: 'A 2025-06-18+ session: no request of a refused batch runs; a single one runs once',
         fallback: "Tool runs: {$evidence}"
      )
         ->expect([
            $Probe->runs['2025-11-25:batch'] ?? -1, $Probe->runs['2025-11-25:spaced'] ?? -1,
            $Probe->runs['2025-11-25:headerless'] ?? -1, $Probe->runs['2025-11-25:single'] ?? -1,
            $Probe->runs['2025-06-18:batch'] ?? -1, $Probe->runs['2025-06-18:headerless'] ?? -1
         ])
         ->to->be([0, 0, 0, 1, 0, 0])
         ->assert();

      yield new Assertion(
         description: 'A 2025-06-18+ session: a single request still answers',
         fallback: "A single request was refused: {$evidence}"
      )
         ->expect([$Shape('2025-11-25:single'), $Shape('2025-06-18:single')])
         ->to->be([[200, [5, 'none']], [200, [5, 'none']]])
         ->assert();

      yield new Assertion(
         description: 'A 2025-03-26 or 2024-11-05 session keeps its batches',
         fallback: "A batch was refused on a revision with batches: {$evidence}"
      )
         ->expect([
            $Shape('2025-03-26:batch'), $Shape('2025-03-26:spaced'), $Shape('2025-03-26:headerless'),
            $Shape('2024-11-05:batch'), $Shape('2024-11-05:single'), $Shape('2024-11-05:headerless'),
            $Probe->runs['2025-03-26:batch'] ?? -1
         ])
         ->to->be([[200, [2, 3]], [200, [4]], [200, [6]], [200, [2, 3]], [200, [5, 'none']], [200, [6]], 2])
         ->assert();
   })
);
