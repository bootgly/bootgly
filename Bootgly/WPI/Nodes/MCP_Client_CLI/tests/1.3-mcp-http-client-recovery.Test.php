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
use function array_slice;
use function json_encode;
use Generator;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Rejection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * The probe table and the recoveries on a real wire: `200` + `-32601` and
 * `400` + `-32602` are legacy; `401` fails with the challenge and no
 * fallback; a `503` or a probe past its deadline fail and leave no era
 * cached (the next client on the endpoint probes again). A lost session
 * (`404`) gets one new `initialize`; `-32020` one refresh and one retry. A
 * `503` on a call is not replayed; a session id the client refuses is never
 * sent back, not even in a `DELETE`; a `307` — on a call or on the `DELETE` —
 * is not followed, so the token goes out once.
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
         $initialize = static fn (string $session): array => Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => $session]);
         $accepted = ['status' => 202, 'headers' => [], 'body' => ''];
         $discovery = Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}');
         $ok = Fake::answer('{"content":[]}');
         // ! Run the calls (one client each) against one fake; the methods it saw and what each call raised
         $Run = static function (array $script, int $clients = 1, int|float $timeout = 3, bool $close = false) use (&$Fakes): array {
            $Fake = $Fakes[] = Fake::start($script);
            $raised = [];
            $tokens = 0;
            for ($index = 0; $index < $clients; $index++) {
               $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, Token: static function () use (&$tokens): string {
                  return 'tok-' . ++$tokens;
               }, timeout: $timeout), 'App', '1');
               try {
                  $Client->call('echo');
                  if ($close) {
                     $Client->close();
                  }
                  $raised[] = null;
               }
               catch (Failure $Failure) {
                  $raised[] = [$Failure->kind->name, $Failure->status, $Failure->challenge];
               }
               catch (Rejection $Rejection) {
                  $raised[] = ['Rejection', $Rejection->getCode()];
               }
            }
            $Requests = $Fake->stop();

            return [
               Fake::trace($Requests),
               $raised,
               array_map(static fn (array $Request): null|string => $Request['headers']['authorization'] ?? null, $Requests),
               array_map(static fn (array $Request): string => $Request['target'], $Requests),
               array_map(static fn (array $Request): array => [$Request['headers']['mcp-session-id'] ?? null, $Request['headers']['mcp-protocol-version'] ?? null], $Requests)
            ];
         };

         // @ The probe table
         $A['200 + -32601'] = $Run([Fake::refuse(200, -32601, 'Method not found'), $initialize('s'), $accepted, $ok])[0];
         $A['400 + -32602'] = $Run([Fake::refuse(400, -32602, 'Invalid params'), $initialize('s'), $accepted, $ok])[0];
         $A['401'] = $Run([['status' => 401, 'headers' => ['WWW-Authenticate' => 'Bearer resource_metadata="https://rs.example/m"'], 'body' => '']]);
         $A['503, then'] = $Run([['status' => 503, 'headers' => [], 'body' => ''], $discovery, $ok], clients: 2);
         $A['timeout, then'] = $Run([['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '', 'hold' => 3], $discovery, $ok], clients: 2, timeout: 1);

         // @ The recoveries
         $A['404'] = $Run([Fake::refuse(404, -32601, 'Method not found'), $initialize('s-1'), $accepted, ['status' => 404, 'headers' => [], 'body' => ''], $initialize('s-2'), $accepted, $ok]);
         $A['-32020'] = $Run([$discovery, Fake::refuse(400, -32020, 'Header mismatch'), Fake::answer('{"resultType":"complete","tools":[{"name":"echo"}]}'), $ok]);
         $A['503 on a call'] = $Run([Fake::refuse(404, -32601, 'Method not found'), $initialize('s'), $accepted, ['status' => 503, 'headers' => [], 'body' => '']]);
         $A['307 on a call'] = $Run([Fake::refuse(404, -32601, 'Method not found'), $initialize('s'), $accepted, ['status' => 307, 'headers' => ['Location' => '/elsewhere'], 'body' => '']]);
         $A['a refused session id'] = $Run([Fake::refuse(404, -32601, 'Method not found'), $initialize('bad session'), $ok], close: true);
         $deleted = ['status' => 200, 'headers' => [], 'body' => ''];
         $A['a refused revision'] = $Run([Fake::refuse(404, -32601, 'Method not found'), Fake::answer('{"protocolVersion":"1999-01-01","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's-old']), $deleted]);
         $A['no tools'] = $Run([Fake::refuse(404, -32601, 'Method not found'), Fake::answer('{"protocolVersion":"2025-06-18","capabilities":{}}', headers: ['Mcp-Session-Id' => 's-bare']), $deleted]);
         $A['307 on the DELETE'] = $Run([Fake::refuse(404, -32601, 'Method not found'), $initialize('s'), $accepted, $ok, ['status' => 307, 'headers' => ['Location' => '/elsewhere'], 'body' => '']], close: true);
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
      $legacy = ['server/discover', 'initialize', 'notifications/initialized', 'tools/call'];

      $Expected = [
         '200 + -32601: legacy' => [$A['200 + -32601'] ?? null, $legacy],
         '400 + -32602: legacy' => [$A['400 + -32602'] ?? null, $legacy],
         '401: an Authentication failure with the challenge, no fallback' => [
            array_slice($A['401'] ?? [], 0, 4),
            [['server/discover'], [['Authentication', 401, 'Bearer resource_metadata="https://rs.example/m"']], ['Bearer tok-1'], ['/mcp']]
         ],
         '503 on the probe: a Transport failure; the next client probes again' => [
            [$A['503, then'][0] ?? null, $A['503, then'][1] ?? null],
            [['server/discover', 'server/discover', 'tools/call'], [['Transport', 503, null], null]]
         ],
         'a probe past its deadline: a Timeout failure; the next client probes again' => [
            [$A['timeout, then'][0] ?? null, $A['timeout, then'][1] ?? null],
            [['server/discover', 'server/discover', 'tools/call'], [['Timeout', 0, null], null]]
         ],
         '404: one new initialize, one resend' => [
            [$A['404'][0] ?? null, $A['404'][1] ?? null],
            [[...$legacy, 'initialize', 'notifications/initialized', 'tools/call'], [null]]
         ],
         '-32020: one refresh, one retry' => [
            [$A['-32020'][0] ?? null, $A['-32020'][1] ?? null],
            [['server/discover', 'tools/call', 'tools/list', 'tools/call'], [null]]
         ],
         '503 on a call: a Transport failure, not replayed' => [
            [$A['503 on a call'][0] ?? null, $A['503 on a call'][1] ?? null],
            [$legacy, [['Transport', 503, null]]]
         ],
         '307 on a call: not followed, the token sent once per request' => [
            array_slice($A['307 on a call'] ?? [], 0, 4),
            [$legacy, [['Protocol', 307, null]], ['Bearer tok-1', 'Bearer tok-2', 'Bearer tok-3', 'Bearer tok-4'], ['/mcp', '/mcp', '/mcp', '/mcp']]
         ],
         'a refused session id: never sent back (no DELETE)' => [
            [$A['a refused session id'][0] ?? null, $A['a refused session id'][1][0][0] ?? null],
            [['server/discover', 'initialize'], 'Protocol']
         ],
         'a revision refused: the session it opened ended (DELETE under the revision asked for)' => [
            [$A['a refused revision'][0] ?? null, $A['a refused revision'][1][0][0] ?? null, $A['a refused revision'][4][2] ?? null],
            [['server/discover', 'initialize', 'DELETE'], 'Version', ['s-old', '2025-11-25']]
         ],
         'no tools offered: the session it opened ended (DELETE under the revision agreed)' => [
            [$A['no tools'][0] ?? null, $A['no tools'][1][0][0] ?? null, $A['no tools'][4][2] ?? null],
            [['server/discover', 'initialize', 'DELETE'], 'Protocol', ['s-bare', '2025-06-18']]
         ],
         '307 on the DELETE: not followed' => [
            [$A['307 on the DELETE'][0] ?? null, $A['307 on the DELETE'][1] ?? null, $A['307 on the DELETE'][3] ?? null],
            [[...$legacy, 'DELETE'], [null], ['/mcp', '/mcp', '/mcp', '/mcp', '/mcp']]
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
