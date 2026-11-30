<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\MCP_Client_CLI\tests;


use function array_map;
use function count;
use function json_decode;
use function json_encode;
use function str_contains;
use function usleep;
use Generator;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * The bytes on the wire, read back from the fake server: every POST is
 * `application/json`, accepting JSON and event streams; empty objects stay
 * objects (`capabilities`, the stateless client capabilities, `arguments`);
 * `initialize` carries no MCP header, every later message the agreed
 * revision and (legacy) the session id, `close()` deletes the session; the
 * stateless era names its method and tool (Base64 when not plain) and never
 * deletes. A legacy request past its deadline is cancelled on the session, a
 * stateless one is not, nor is an `initialize`.
 */
[$Routes] = require __DIR__ . '/routes.php';
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $A = [];
      $Fakes = [];
      try {
         Fake::prime($hostPort, $testIndex);
         $Headers = static fn (array $Request, array $names): array => array_map(static fn (string $name): null|string => $Request['headers'][$name] ?? null, $names);

         // @ Legacy
         $Fake = $Fakes[] = Fake::start([
            Fake::refuse(404, -32601, 'Method not found'),
            Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's-1']),
            ['status' => 202, 'headers' => [], 'body' => ''],
            Fake::answer('{"content":[]}'),
            ['status' => 200, 'headers' => [], 'body' => '']
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI("{$Fake->URL}?v=1", timeout: 3), 'App', '1');
         $Client->call('echo');
         $Client->close();
         $Requests = $Fake->stop();
         $names = ['content-type', 'accept', 'mcp-protocol-version', 'mcp-method', 'mcp-session-id'];
         $A['legacy: methods'] = Fake::trace($Requests);
         $A['legacy: targets'] = array_map(static fn (array $Request): string => $Request['target'], $Requests);
         $A['legacy: probe headers'] = $Headers($Requests[0], $names);
         $A['legacy: initialize headers'] = $Headers($Requests[1], $names);
         $A['legacy: initialized headers'] = $Headers($Requests[2], $names);
         $A['legacy: call headers'] = $Headers($Requests[3], $names);
         $A['legacy: delete headers'] = $Headers($Requests[4], ['mcp-protocol-version', 'mcp-session-id']);
         $A['legacy: empty objects'] = [
            str_contains($Requests[0]['body'], '"io.modelcontextprotocol/clientCapabilities":{}'),
            str_contains($Requests[1]['body'], '"capabilities":{}'),
            str_contains($Requests[3]['body'], '"arguments":{}')
         ];

         // @ Stateless
         $Fake = $Fakes[] = Fake::start([
            Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}'),
            Fake::answer('{"resultType":"complete","content":[]}')
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, timeout: 3), 'App', '1');
         $Client->call('café');
         $Client->close();
         $Requests = $Fake->stop();
         $A['stateless: methods'] = Fake::trace($Requests);
         $A['stateless: call headers'] = $Headers($Requests[1], ['content-type', 'mcp-protocol-version', 'mcp-method', 'mcp-name', 'mcp-session-id']);
         $A['stateless: empty objects'] = [
            str_contains($Requests[1]['body'], '"io.modelcontextprotocol/clientCapabilities":{}'),
            str_contains($Requests[1]['body'], '"arguments":{}')
         ];

         // @@ Past the deadline: cancelled per era
         $Cases = [
            'legacy call' => [[
               Fake::refuse(404, -32601, 'Method not found'),
               Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's-2']),
               ['status' => 202, 'headers' => [], 'body' => ''],
               ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '', 'hold' => 3],
               ['status' => 202, 'headers' => [], 'body' => '']
            ], 'call'],
            'stateless call' => [[
               Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}'),
               ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '', 'hold' => 3]
            ], 'call'],
            'initialize' => [[
               Fake::refuse(404, -32601, 'Method not found'),
               ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '', 'hold' => 3]
            ], 'call']
         ];
         foreach ($Cases as $case => [$script]) {
            $Fake = $Fakes[] = Fake::start($script);
            $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, timeout: 1), 'App', '1');
            $kind = null;
            try {
               $Client->call('echo');
            }
            catch (Failure $Failure) {
               $kind = $Failure->kind->name;
            }
            usleep(200_000);
            $Requests = $Fake->stop();
            $last = $Requests[count($Requests) - 1] ?? null;
            $cancel = json_decode($last['body'] ?? '', associative: true);
            $A["timeout: {$case}"] = [
               $kind,
               Fake::trace($Requests),
               $cancel['params']['requestId'] ?? null,
               $last['headers']['mcp-session-id'] ?? null
            ];
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($Fakes as $Fake) {
            $Fake->stop();
         }
      }
      $Probe->answers = $A;

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);
      $JSON = 'application/json';
      $accept = 'application/json, text/event-stream';

      $Expected = [
         'legacy: methods' => ['server/discover', 'initialize', 'notifications/initialized', 'tools/call', 'DELETE'],
         'legacy: targets' => ['/mcp?v=1', '/mcp?v=1', '/mcp?v=1', '/mcp?v=1', '/mcp?v=1'],
         'legacy: probe headers' => [$JSON, $accept, '2026-07-28', 'server/discover', null],
         'legacy: initialize headers' => [$JSON, $accept, null, null, null],
         'legacy: initialized headers' => [$JSON, $accept, '2025-11-25', null, 's-1'],
         'legacy: call headers' => [$JSON, $accept, '2025-11-25', null, 's-1'],
         'legacy: delete headers' => ['2025-11-25', 's-1'],
         'legacy: empty objects' => [true, true, true],
         'stateless: methods' => ['server/discover', 'tools/call'],
         'stateless: call headers' => [$JSON, '2026-07-28', 'tools/call', '=?base64?Y2Fmw6k=?=', null],
         'stateless: empty objects' => [true, true],
         'timeout: legacy call' => ['Timeout', ['server/discover', 'initialize', 'notifications/initialized', 'tools/call', 'notifications/cancelled'], 3, 's-2'],
         'timeout: stateless call' => ['Timeout', ['server/discover', 'tools/call'], null, null],
         'timeout: initialize' => ['Timeout', ['server/discover', 'initialize'], null, null]
      ];
      foreach ($Expected as $key => $value) {
         yield new Assertion(
            description: $key,
            fallback: "Failed — {$evidence}"
         )
            ->expect($A[$key] ?? null)
            ->to->be($value)
            ->assert();
      }
   })
);
