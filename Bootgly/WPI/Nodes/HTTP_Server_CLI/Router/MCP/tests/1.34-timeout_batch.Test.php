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
 * RES-13: the route's `timeout` bounds every message of a batch, not only the
 * first. The core answers each message's overrun and runs the next one, which
 * parks again: the deadline re-arms, so a batch of three tools that each park
 * 2 s under `timeout: 1` (a `2025-03-26` session, which keeps batches) is
 * answered three `-32001` in about 3 s — never `done` after about 5 s.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'park', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context): array {
      // @ A tool that awaits I/O for 2 s
      $WPI = WPI;
      $until = microtime(true) + 2.0;
      while (microtime(true) < $until) {
         $WPI->Response->wait();
      }

      return ['content' => [['type' => 'text', 'text' => 'done']], 'isError' => false];
   }
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.34:']), timeout: 1);
$Probe = new class {
   public int $code = 0;
   public mixed $body = null;
   public float $elapsed = 0.0;
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $Init = Client::call($hostPort, $testIndex, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
         ]);
         $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Session-Id' => $Init['headers']['mcp-session-id'] ?? '',
            'MCP-Protocol-Version' => '2025-03-26'
         ];
         $batch = [];
         foreach ([2, 3, 4] as $id) {
            $batch[] = ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'park', 'arguments' => new stdClass]];
         }
         $start = hrtime(true);
         // ! The client's own limit stays past every answer the assertions tell apart, parks run to their
         //   end included (~6 s): its default is the 3 s this batch is designed to take
         $Answer = Client::exchange($hostPort, $testIndex, 'POST', $headers, (string) json_encode($batch), timeout: 10.0);
         $Probe->elapsed = round((hrtime(true) - $start) / 1e9, 2);
         $Probe->code = $Answer['code'];
         $Probe->body = json_decode($Answer['body'], associative: true);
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
      $evidence = json_encode(['error' => $Probe->error, 'code' => $Probe->code, 'body' => $Probe->body, 'elapsed' => $Probe->elapsed]);
      $body = is_array($Probe->body) && array_is_list($Probe->body) ? $Probe->body : [];
      $codes = array_map(static fn (mixed $entry): mixed => is_array($entry) ? ($entry['error']['code'] ?? 'done') : null, $body);

      yield new Assertion(
         description: 'Every message of a batch past the route timeout is answered -32001',
         fallback: "A later message ran unbounded: {$evidence}"
      )
         ->expect([$Probe->code, array_column($body, 'id'), $codes])
         ->to->be([200, [2, 3, 4], [-32001, -32001, -32001]])
         ->assert();

      yield new Assertion(
         description: 'The batch is answered at about one budget per message (~3 s), not after its parks (~5 s)',
         fallback: "Unexpected timing: {$evidence}"
      )
         ->expect($Probe->elapsed >= 2.5 && $Probe->elapsed < 4.5)
         ->to->be(true)
         ->assert();
   })
);
