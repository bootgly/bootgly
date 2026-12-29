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
 * A session kept alive past its first lifetime still counts (`sessions: 1`):
 * one kept alive only by requests (no streams, TTL 2 s — its principal's
 * index lives 7 s unless renewed) and one kept alive only by an open `GET`
 * stream (TTL 2 s, so 15 s per renewal and an index of 20 s, renewed by the
 * stream's ticks) are both ended by the principal's next `initialize` — and
 * the ended session's stream closes at its next tick.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$Requests = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.28-requests:']), TTL: 2, streams: 0, sessions: 1);
$Streams = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.28-streams:']), TTL: 2, sessions: 1);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      $Open = static function (string $route) use ($hostPort, $testIndex, $initialize): string {
         return Client::call($hostPort, $testIndex, $initialize, ['X-Route' => $route, 'X-User' => 'alice'])['headers']['mcp-session-id'] ?? '';
      };
      $Use = static function (string $route, string $session) use ($hostPort, $testIndex, $list): int {
         return Client::call($hostPort, $testIndex, $list, ['X-Route' => $route, 'X-User' => 'alice', 'Mcp-Session-Id' => $session])['code'];
      };
      try {
         $A = [];

         // ! The two legs use two stores (two indexes), so they overlap: the
         //   stream leg's 22 s run while the request leg keeps its session up
         // @ Kept alive only by its open stream for 22 s — past the index's first 20 s
         $streamed = $Open('streams');
         $Socket = stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
         if ($Socket === false) {
            throw new RuntimeException("connect failed: {$code} {$message}");
         }
         fwrite($Socket, "GET /mcp HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nX-Route: streams\r\nX-User: alice\r\nAccept: text/event-stream\r\nMcp-Session-Id: {$streamed}\r\n\r\n");
         stream_set_blocking($Socket, false);
         $opened = microtime(true);

         // @ Kept alive by requests for 9 s — past the index's first 7 s
         $kept = $Open('requests');
         $alive = [];
         for ($tick = 0; $tick < 9; $tick++) {
            usleep(1_000_000);
            $alive[] = $Use('requests', $kept);
         }
         $newer = $Open('requests');
         // ! Every keep-alive answered: the session lived the whole 9 s, so
         //   only the index decides the next 404
         $A['requests'] = [array_values(array_unique($alive)), $Use('requests', $kept), $Use('requests', $newer)];

         // @ The rest of the stream leg's 22 s
         $left = 22.0 - (microtime(true) - $opened);
         if ($left > 0) {
            usleep((int) ($left * 1_000_000));
         }
         $newest = $Open('streams');
         $A['streams'] = [$Use('streams', $streamed), $Use('streams', $newest)];

         // @@ The ended session's stream closes at its next tick (every 5 s)
         $wire = '';
         $closed = false;
         $deadline = microtime(true) + 8.0;
         while (microtime(true) < $deadline) {
            $read = [$Socket];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 100_000) !== 1) {
               continue;
            }
            $chunk = fread($Socket, 65536);
            if ($chunk === false || $chunk === '') {
               $closed = feof($Socket);
               if ($closed) {
                  break;
               }
               continue;
            }
            $wire .= $chunk;
            if (str_contains($wire, "\r\n0\r\n\r\n")) {
               $closed = true;
               break;
            }
         }
         fclose($Socket);
         $A['stream'] = [str_starts_with($wire, 'HTTP/1.1 200'), $closed];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Requests, $Streams): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Requests, $Streams): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = $Request->Header->get('X-Route') === 'streams' ? $Streams : $Requests;

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'a session kept alive by requests still counts: the next initialize ends it',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['requests'] ?? null)
         ->to->be([[200], 404, 200])
         ->assert();

      yield new Assertion(
         description: 'a session kept alive only by its stream still counts: the next initialize ends it',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['streams'] ?? null)
         ->to->be([404, 200])
         ->assert();

      yield new Assertion(
         description: 'the ended session\'s open stream closes at its next tick',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['stream'] ?? null)
         ->to->be([true, true])
         ->assert();
   })
);
