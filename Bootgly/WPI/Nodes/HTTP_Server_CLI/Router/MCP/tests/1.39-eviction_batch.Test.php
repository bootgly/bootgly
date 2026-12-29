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
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * With `Response::$deferredEviction = true`, an MCP batch (`2025-03-26`) whose
 * client disconnects during the first tool call unwinds `Eviction` (an
 * `Abandonment`) straight out of `RPC\JSON`: the remaining calls in the batch
 * never start and `Reporter` is never invoked.
 */
$dir = Temporaries::reserve('wpi-mcp-eviction-batch');
$callsFile = "{$dir}/calls.log";
$reportsFile = "{$dir}/reports.log";

$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [[
      'name' => 'slow',
      'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]]
   ]],
   Caller: static function (string $name, array $arguments, mixed $context) use ($callsFile): array {
      $id = (string) ($arguments['id'] ?? '?');
      @file_put_contents($callsFile, "{$id}\n", FILE_APPEND);
      WPI->Response->sleep(0.5);

      return ['content' => [['type' => 'text', 'text' => $id]], 'isError' => false];
   },
   Reporter: static function (Throwable $Throwable) use ($reportsFile): void {
      @file_put_contents($reportsFile, $Throwable::class . "\n", FILE_APPEND);
   }
);
$Transport = new MCP(
   $Server,
   Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.39:'])
);

$Probe = new class {
   /** @var array<int,string> */
   public array $calls = [];
   /** @var array<int,string> */
   public array $reports = [];
   public int $stayedCode = 0;
   /** @var array<int,string> */
   public array $stayedIds = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $dir, $callsFile, $reportsFile): string {
      try {
         @unlink($callsFile);
         @unlink($reportsFile);

         $Init = Client::call($hostPort, $testIndex, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
               'protocolVersion' => '2025-03-26',
               'capabilities' => new stdClass,
               'clientInfo' => ['name' => 'spec', 'version' => '1'],
            ],
         ]);
         $sessionId = $Init['headers']['mcp-session-id'] ?? '';
         $batch = (string) json_encode([
            ['jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/call', 'params' => ['name' => 'slow', 'arguments' => ['id' => '1']]],
            ['jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/call', 'params' => ['name' => 'slow', 'arguments' => ['id' => '2']]],
            ['jsonrpc' => '2.0', 'id' => 12, 'method' => 'tools/call', 'params' => ['name' => 'slow', 'arguments' => ['id' => '3']]],
         ]);

         // @ Open raw connection, send batch, wait until call 1 starts, then disconnect
         $Socket = @stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
         if ($Socket === false) {
            throw new RuntimeException("Connect failed: {$code} {$message}");
         }
         $length = strlen($batch);
         $wire = "POST /mcp HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n"
            . "Content-Type: application/json\r\nAccept: application/json, text/event-stream\r\n"
            . "Mcp-Session-Id: {$sessionId}\r\nMCP-Protocol-Version: 2025-03-26\r\n"
            . "Content-Length: {$length}\r\n\r\n{$batch}";
         @fwrite($Socket, $wire);

         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            if (file_exists($callsFile) && str_contains((string) file_get_contents($callsFile), "1\n")) {
               break;
            }
            usleep(10_000);
         }
         // @ Client leaves mid-first-call
         fclose($Socket);
         // ! Wait longer than call 1's 0.5 s sleep so calls 2/3 would have run if swallowed
         usleep(700_000);

         $Probe->calls = file_exists($callsFile)
            ? array_values(array_filter(explode("\n", trim((string) file_get_contents($callsFile))), static fn (string $v): bool => $v !== ''))
            : [];
         $Probe->reports = file_exists($reportsFile)
            ? array_values(array_filter(explode("\n", trim((string) file_get_contents($reportsFile))), static fn (string $v): bool => $v !== ''))
            : [];

         // @ Control: a client that stays receives all three batch answers
         $Stayed = Client::exchange($hostPort, $testIndex, 'POST', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Session-Id' => $sessionId,
            'MCP-Protocol-Version' => '2025-03-26',
         ], $batch, timeout: 6.0);
         $Probe->stayedCode = $Stayed['code'];
         $decoded = json_decode($Stayed['body'], associative: true);
         if (is_array($decoded) && array_is_list($decoded)) {
            $Probe->stayedIds = array_map(
               static fn (mixed $row): string => is_array($row) ? (string) ($row['result']['content'][0]['text'] ?? '') : '',
               $decoded
            );
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable->getMessage();
      }
      finally {
         @unlink($callsFile);
         @unlink($reportsFile);
         @rmdir($dir);
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport) {
         $saved = Response::$deferredEviction;
         Response::$deferredEviction = true;
         try {
            return $Transport($Request, $Response);
         }
         finally {
            Response::$deferredEviction = $saved;
         }
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode([
         'error' => $Probe->error,
         'calls' => $Probe->calls,
         'reports' => $Probe->reports,
         'stayedCode' => $Probe->stayedCode,
         'stayedIds' => $Probe->stayedIds,
      ]);

      yield new Assertion(
         description: 'A batch whose client leaves during call 1 never starts calls 2 or 3 and never invokes Reporter',
         fallback: "Batch continued or reported Eviction: {$evidence}"
      )
         ->expect([$Probe->error, $Probe->calls, $Probe->reports])
         ->to->be(['', ['1'], []])
         ->assert();

      yield new Assertion(
         description: 'Control: a client that stays still receives all three batch answers',
         fallback: "Staying batch failed: {$evidence}"
      )
         ->expect([$Probe->stayedCode, $Probe->stayedIds])
         ->to->be([200, ['1', '2', '3']])
         ->assert();
   })
);
