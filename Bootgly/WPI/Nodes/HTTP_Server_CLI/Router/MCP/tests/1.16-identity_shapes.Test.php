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
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC;
use Bootgly\API\Security\Identity;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * A session binds to an `Identity` with an id, a non-empty string, an int
 * or no identity (anonymous) — a user row by its id (`1.37`). Any other
 * identity shape — an array or another object without an id, an empty
 * string, an `Identity` with an empty id, a float, a bool —
 * is a wiring error: the request is answered 500 before a session opens —
 * on `POST`, `GET` and `DELETE` alike, before any session is looked up —
 * and leaves no record in the session store.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => (string) json_encode($arguments)]],
      'isError' => false
   ]
);
$initialize = [
   'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
   'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
];
// ! A file store: its records can be counted
$store = Temporaries::reserve('mcp-identity-shapes');
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'file', 'path' => $store, 'prefix' => 'mcp-spec-1.16:']));
$records = static function () use ($store): int {
   $count = 0;
   $Files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS));
   foreach ($Files as $File) {
      if (str_ends_with($File->getFilename(), '.cache')) {
         $count++;
      }
   }

   return $count;
};
$shapes = [
   'identity' => static fn (): mixed => new Identity('alice'),
   'string' => static fn (): mixed => 'alice',
   'int' => static fn (): mixed => 7,
   'anonymous' => static fn (): mixed => null,
   'array' => static fn (): mixed => ['name' => 'alice'],
   'object' => static fn (): mixed => (object) ['name' => 'alice'],
   'empty' => static fn (): mixed => '',
   'unnamed' => static fn (): mixed => new Identity(''),
   'float' => static fn (): mixed => 1.5,
   'bool' => static fn (): mixed => true
];
$Probe = new class {
   /** @var array<string,array{0:int,1:bool}> */
   public array $answers = [];
   /** @var array<string,array{0:int,1:int}> */
   public array $methods = [];
   /** @var array<string,int> */
   public array $stored = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $initialize, $shapes, $records): string {
      try {
         foreach ($shapes as $shape => $value) {
            // ! The supported shapes opened their sessions: refusals follow
            if ($shape === 'array') {
               $Probe->stored['before'] = $records();
            }
            $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Shape' => $shape]);
            $Probe->answers[$shape] = [$Init['code'], ($Init['headers']['mcp-session-id'] ?? '') !== ''];
         }

         // @ GET and DELETE without a session: a supported shape is refused
         //   for the missing session (400), any other before it (500)
         foreach (['string', 'array', 'object', 'unnamed', 'float'] as $shape) {
            $Probe->methods[$shape] = [
               Client::exchange($hostPort, $testIndex, 'GET', ['X-Shape' => $shape, 'Accept' => 'text/event-stream'])['code'],
               Client::exchange($hostPort, $testIndex, 'DELETE', ['X-Shape' => $shape])['code']
            ];
         }
         $Probe->stored['after'] = $records();
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport, $shapes): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport, $shapes): Response {
         $shape = (string) $Request->Header->get('X-Shape');
         $Request->identity = isset($shapes[$shape]) ? $shapes[$shape]() : null;

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $Probe->answers, 'methods' => $Probe->methods, 'stored' => $Probe->stored]);

      yield new Assertion(
         description: 'An Identity with an id, a non-empty string, an int and no identity open a session',
         fallback: "A supported identity shape was refused: {$evidence}"
      )
         ->expect(array_intersect_key($Probe->answers, array_flip(['identity', 'string', 'int', 'anonymous'])))
         ->to->be(['identity' => [200, true], 'string' => [200, true], 'int' => [200, true], 'anonymous' => [200, true]])
         ->assert();

      yield new Assertion(
         description: 'Any other identity shape is answered 500 before a session opens',
         fallback: "An unsupported identity shape opened a session: {$evidence}"
      )
         ->expect(array_intersect_key($Probe->answers, array_flip(['array', 'object', 'empty', 'unnamed', 'float', 'bool'])))
         ->to->be(['array' => [500, false], 'object' => [500, false], 'empty' => [500, false], 'unnamed' => [500, false], 'float' => [500, false], 'bool' => [500, false]])
         ->assert();

      yield new Assertion(
         description: 'GET and DELETE refuse any other identity shape 500 too, before the missing session (400) is seen',
         fallback: "An unsupported identity shape reached the session lookup: {$evidence}"
      )
         ->expect($Probe->methods)
         ->to->be(['string' => [400, 400], 'array' => [500, 500], 'object' => [500, 500], 'unnamed' => [500, 500], 'float' => [500, 500]])
         ->assert();

      yield new Assertion(
         description: 'A refused identity leaves no record in the session store',
         fallback: "A refusal stored a session record: {$evidence}"
      )
         ->expect([($Probe->stored['before'] ?? 0) >= 4, ($Probe->stored['after'] ?? -1) === ($Probe->stored['before'] ?? -2)])
         ->to->be([true, true])
         ->assert();
   })
);
