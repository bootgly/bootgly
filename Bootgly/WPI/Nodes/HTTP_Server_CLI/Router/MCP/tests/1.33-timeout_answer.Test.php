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
use function Bootgly\ABI\remove_recursively;

use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Formatters\Line;
use Bootgly\ACI\Logs\Handlers\Stream;
use Bootgly\ACI\Logs\Logger;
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
 * A tool that outruns the route's `timeout` is answered as a timeout, not as
 * a crash: JSON-RPC `-32001 Request timed out` (HTTP 200) with the budget as
 * `data.timeout`, and the server logs it as it logs any deferral its budget
 * ended — the request target without its query. A tool that throws anything
 * else is still `-32603 Internal error`, and nothing is logged for it.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'park', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context): array {
      // ? A crashing tool
      if (($arguments['crash'] ?? false) === true) {
         throw new RuntimeException('crash');
      }
      // @ A tool that awaits I/O for the given seconds
      $WPI = WPI;
      $until = microtime(true) + (float) ($arguments['seconds'] ?? 0);
      while (microtime(true) < $until) {
         $WPI->Response->wait();
      }

      return ['content' => [['type' => 'text', 'text' => 'done']], 'isError' => false];
   }
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.33:']), timeout: 1);
// ! The server's log, tapped into a file both processes know
$directory = Temporaries::reserve('mcp-spec-timeout-answer');
$log = "{$directory}/server.log";
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
   public string $log = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $log, $directory): string {
      $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
      try {
         $Init = Client::call($hostPort, $testIndex, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
         ]);
         $headers['Mcp-Session-Id'] = $Init['headers']['mcp-session-id'] ?? '';
         // @ One call on its own connection, to a target that may carry a query
         $Send = static function (string $target, array $arguments) use ($hostPort, $testIndex, $headers): array {
            $body = (string) json_encode([
               'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'park', 'arguments' => $arguments]
            ]);
            $length = strlen($body);
            $fields = '';
            foreach ($headers as $name => $value) {
               $fields .= "{$name}: {$value}\r\n";
            }
            $start = hrtime(true);
            $Socket = stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
            if ($Socket === false) {
               throw new RuntimeException("connect failed: {$code} {$message}");
            }
            fwrite($Socket, "POST {$target} HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n{$fields}Content-Length: {$length}\r\n\r\n{$body}");
            stream_set_timeout($Socket, 6);
            $wire = (string) stream_get_contents($Socket);
            fclose($Socket);
            $elapsed = round((hrtime(true) - $start) / 1e9, 2);
            $split = strpos($wire, "\r\n\r\n");

            return [(int) substr($wire, 9, 3), json_decode($split === false ? '' : substr($wire, $split + 4), associative: true), $elapsed];
         };
         $Probe->answers['crash'] = $Send('/mcp', ['crash' => true]);
         $Probe->answers['past'] = $Send('/mcp?token=s3cr3t', ['seconds' => 3]);
         $Probe->log = (string) @file_get_contents($log);
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }
      finally {
         remove_recursively($directory);
      }

      return "GET /untap HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport, $log): Generator {
      // ! The worker's own tap, put back by `/untap`
      $Tapping = new class {
         public bool $tapped = false;
         public mixed $previous = null;
      };
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport, $log, $Tapping): Response {
         // ! The worker's log tapped for this spec (released by `/untap`)
         if ($Tapping->tapped === false) {
            $Tapping->previous = Logger::$Tap;
            $Tapping->tapped = true;
            Logger::$Tap = new Stream($log, new Line(Display::MESSAGE | Display::CONTEXT));
         }

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
      yield $Router->route('/untap', static function (Request $Request, Response $Response) use ($Tapping): Response {
         if ($Tapping->tapped) {
            Logger::$Tap = $Tapping->previous;
            $Tapping->tapped = false;
         }

         return $Response->send('untapped');
      }, [GET]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $Probe->answers, 'log' => $Probe->log]);
      [$code, $body, $elapsed] = $Probe->answers['past'] ?? [0, null, 0.0];
      $error = is_array($body) ? ($body['error'] ?? null) : null;

      yield new Assertion(
         description: 'A tool past timeout: 1 is answered -32001 "Request timed out" (HTTP 200) with data.timeout 1, after about 1 s',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$code, $error, $elapsed >= 1.0 && $elapsed < 2.5])
         ->to->be([200, ['code' => -32001, 'message' => 'Request timed out', 'data' => ['timeout' => 1]], true])
         ->assert();

      yield new Assertion(
         description: 'The overrun is logged once, with the request target and never its query',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            substr_count($Probe->log, 'MCP call timed out after 1s.'),
            str_contains($Probe->log, '/mcp'),
            str_contains($Probe->log, 's3cr3t')
         ])
         ->to->be([1, true, false])
         ->assert();

      [$code, $body] = $Probe->answers['crash'] ?? [0, null];
      yield new Assertion(
         description: 'A crashing tool is still -32603 Internal error (HTTP 200)',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$code, is_array($body) ? ($body['error'] ?? null) : null])
         ->to->be([200, ['code' => -32603, 'message' => 'Internal error']])
         ->assert();
   })
);
