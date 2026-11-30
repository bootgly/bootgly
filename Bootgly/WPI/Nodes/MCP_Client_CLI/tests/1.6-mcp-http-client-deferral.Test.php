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


use function json_encode;
use function urlencode;
use function usleep;
use Generator;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * One client kept across two requests of the same worker: while the first
 * request's call is parked on the fake server's held answer, the second
 * request — another deferred context — is refused with a `LogicException`,
 * and the first still gets its answer. And the `x-mcp-header` annotations on
 * the wire: a stateless call to an annotated tool sends its `Mcp-Param-*`
 * headers (Base64 when not plain), a null argument none.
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

         // @ A parked client met from another deferred context
         // (the call's answer held open 2 s, then the connection closed: read to its end)
         $Fake = $Fakes[] = Fake::start([
            Fake::refuse(404, -32601, 'Method not found'),
            Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's']),
            ['status' => 202, 'headers' => [], 'body' => ''],
            Fake::answer('{"content":[{"type":"text","text":"parked"}]}', hold: 2)
         ]);
         $target = "/park?port={$Fake->port}&path=" . urlencode($Fake->path);
         $First = Fake::send($hostPort, $target);
         usleep(500_000);
         $Second = Fake::send($hostPort, $target);
         $Answer = Fake::receive($Second);
         $A['second'] = [$Answer['code'], $Answer['json']];
         $Answer = Fake::receive($First);
         $A['first'] = [$Answer['code'], $Answer['json']];
         $A['parked: methods'] = Fake::trace($Fake->stop());

         // @ x-mcp-header on the wire
         $Fake = $Fakes[] = Fake::start([
            Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}'),
            Fake::answer((string) json_encode(['resultType' => 'complete', 'tools' => [[
               'name' => 'annotated',
               'inputSchema' => ['type' => 'object', 'properties' => [
                  'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
                  'count' => ['type' => 'integer', 'x-mcp-header' => 'Count'],
                  'opt' => ['type' => 'string', 'x-mcp-header' => 'Opt']
               ]]
            ]]])),
            Fake::answer('{"resultType":"complete","content":[]}')
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, timeout: 3), 'App', '1');
         $Client->list();
         $Client->call('annotated', ['region' => 'São Paulo', 'count' => 3, 'opt' => null]);
         $Requests = $Fake->stop();
         $call = $Requests[2]['headers'] ?? [];
         $A['x-mcp-header'] = [
            Fake::trace($Requests),
            $call['mcp-param-region'] ?? null,
            $call['mcp-param-count'] ?? null,
            isset($call['mcp-param-opt'])
         ];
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

      $Expected = [
         'the second request meets the parked client: a LogicException' => [$A['second'] ?? null, [200, ['error' => 'LogicException']]],
         'the first request still gets its answer' => [$A['first'] ?? null, [200, ['text' => 'parked']]],
         'one call reached the server' => [$A['parked: methods'] ?? null, ['server/discover', 'initialize', 'notifications/initialized', 'tools/call']],
         'x-mcp-header: Mcp-Param headers on the wire, Base64 when not plain, a null argument omitted' => [
            $A['x-mcp-header'] ?? null,
            [['server/discover', 'tools/list', 'tools/call'], '=?base64?U8OjbyBQYXVsbw==?=', '3', false]
         ]
      ];
      foreach ($Expected as $description => [$actual, $value]) {
         yield new Assertion(
            description: $description,
            fallback: "Failed — {$evidence}"
         )
            ->expect($actual)
            ->to->be($value)
            ->assert();
      }
   })
);
