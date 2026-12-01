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
 * A user row binds a session by its id: an array with an `id` key, or an
 * object with a public `id` property, whose id is a non-empty string binds as
 * an `Identity` with that id would — either shape resumes the other's session,
 * the bare string does not — and one whose id is an int binds as that int, so
 * `7` and `"7"` stay two principals. A row without such an id (none, an empty
 * string, a float, a bool, a private property) is still answered 500 before a
 * session opens — on `POST`, `GET` and `DELETE` — and leaves no record. A
 * session a row opened before 1.4.0 — bound then to the row's serialized form,
 * which a custom serialization can make alike for two users — is answered 404
 * to that row, never resumed by that form: the client initializes again.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
// ! A file store: its records can be counted — and written as an older
//   version wrote them
$store = Temporaries::reserve('mcp-identity-rows');
$Cache = new Cache(['driver' => 'file', 'path' => $store, 'prefix' => 'mcp-spec-1.37:']);
$Transport = new MCP($Server, Cache: $Cache);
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
   // # Bound by a string id: as an Identity with that id
   'row-alice' => static fn (): mixed => ['id' => 'alice', 'name' => 'Alice'],
   'object-alice' => static fn (): mixed => (object) ['id' => 'alice', 'name' => 'Alice'],
   'identity-alice' => static fn (): mixed => new Identity('alice'),
   'string-alice' => static fn (): mixed => 'alice',
   // # Bound by an int id: as that int
   'row-7' => static fn (): mixed => ['id' => 7, 'name' => 'Ana'],
   'object-7' => static fn (): mixed => new class {
      public int $id = 7;
   },
   'int-7' => static fn (): mixed => 7,
   'row-string-7' => static fn (): mixed => ['id' => '7'],
   'identity-7' => static fn (): mixed => new Identity('7'),
   // # No usable id
   'row-none' => static fn (): mixed => ['name' => 'Alice'],
   'row-empty' => static fn (): mixed => ['id' => ''],
   'row-float' => static fn (): mixed => ['id' => 7.5],
   'row-bool' => static fn (): mixed => ['id' => true],
   'object-none' => static fn (): mixed => (object) ['name' => 'Alice'],
   'object-private' => static fn (): mixed => new class {
      private string $id = 'alice';
   }
];
$Probe = new class {
   /** @var array<string,int> */
   public array $opened = [];
   /** @var array<string,int> */
   public array $resumed = [];
   /** @var array<string,array{0:int,1:bool}> */
   public array $refused = [];
   /** @var array<string,array{0:int,1:int}> */
   public array $methods = [];
   /** @var array<string,int> */
   public array $stored = [];
   /** @var array<string,int> */
   public array $upgraded = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $records, $Cache, $shapes): string {
      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      try {
         // @ Each row opens a session; every shape of its principal resumes it
         foreach (['row-alice' => ['row-alice', 'object-alice', 'identity-alice', 'string-alice'], 'row-7' => ['row-7', 'object-7', 'int-7', 'row-string-7', 'identity-7']] as $opener => $users) {
            $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Shape' => $opener]);
            $session = $Init['headers']['mcp-session-id'] ?? '';
            $Probe->opened[$opener] = $Init['code'];
            foreach ($users as $user) {
               $Probe->resumed["{$opener}→{$user}"] = $session === ''
                  ? 0
                  : Client::call($hostPort, $testIndex, $list, ['X-Shape' => $user, 'Mcp-Session-Id' => $session])['code'];
            }
         }

         // @ A row without a usable id opens nothing
         $Probe->stored['before'] = $records();
         foreach (['row-none', 'row-empty', 'row-float', 'row-bool', 'object-none', 'object-private'] as $shape) {
            $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Shape' => $shape]);
            $Probe->refused[$shape] = [$Init['code'], ($Init['headers']['mcp-session-id'] ?? '') !== ''];
         }

         // @ GET and DELETE without a session: a bound row reaches the session
         //   lookup (400), a row without a usable id is refused before it (500)
         foreach (['row-alice', 'object-7', 'row-none', 'object-private'] as $shape) {
            $Probe->methods[$shape] = [
               Client::exchange($hostPort, $testIndex, 'GET', ['X-Shape' => $shape, 'Accept' => 'text/event-stream'])['code'],
               Client::exchange($hostPort, $testIndex, 'DELETE', ['X-Shape' => $shape])['code']
            ];
         }
         $Probe->stored['after'] = $records();

         // @ A session a row opened before 1.4.0, as 1.2 and 1.3 stored it —
         //   bound to the row's serialized form: answered 404 to that row
         foreach (['row-alice', 'object-alice'] as $shape) {
            $serialized = serialize($shapes[$shape]());
            $legacy = bin2hex(random_bytes(16));
            $Cache->create("session:{$legacy}", ['principal' => hash('sha256', "serialized:{$serialized}"), 'revision' => '2025-06-18'], 60);
            $Probe->upgraded[$shape] = Client::call($hostPort, $testIndex, $list, ['X-Shape' => $shape, 'Mcp-Session-Id' => $legacy])['code'];
         }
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
      $evidence = json_encode([
         'error' => $Probe->error,
         'opened' => $Probe->opened,
         'resumed' => $Probe->resumed,
         'refused' => $Probe->refused,
         'methods' => $Probe->methods,
         'stored' => $Probe->stored,
         'upgraded' => $Probe->upgraded
      ]);

      yield new Assertion(
         description: 'An array row and an object row with an id open a session',
         fallback: "A user row was refused: {$evidence}"
      )
         ->expect($Probe->opened)
         ->to->be(['row-alice' => 200, 'row-7' => 200])
         ->assert();

      yield new Assertion(
         description: 'A string id binds as an Identity with that id: the array, the object and the Identity resume it, the bare string does not',
         fallback: "A row's session crossed or lost its principal: {$evidence}"
      )
         ->expect(array_intersect_key($Probe->resumed, array_flip(['row-alice→row-alice', 'row-alice→object-alice', 'row-alice→identity-alice', 'row-alice→string-alice'])))
         ->to->be(['row-alice→row-alice' => 200, 'row-alice→object-alice' => 200, 'row-alice→identity-alice' => 200, 'row-alice→string-alice' => 404])
         ->assert();

      yield new Assertion(
         description: 'An int id binds as that int: the int and the int rows resume it, the string "7" (row or Identity) does not',
         fallback: "An int row's session crossed identity types: {$evidence}"
      )
         ->expect(array_intersect_key($Probe->resumed, array_flip(['row-7→row-7', 'row-7→object-7', 'row-7→int-7', 'row-7→row-string-7', 'row-7→identity-7'])))
         ->to->be(['row-7→row-7' => 200, 'row-7→object-7' => 200, 'row-7→int-7' => 200, 'row-7→row-string-7' => 404, 'row-7→identity-7' => 404])
         ->assert();

      yield new Assertion(
         description: 'A row without a usable id is answered 500 before a session opens',
         fallback: "A row without a usable id opened a session: {$evidence}"
      )
         ->expect($Probe->refused)
         ->to->be([
            'row-none' => [500, false],
            'row-empty' => [500, false],
            'row-float' => [500, false],
            'row-bool' => [500, false],
            'object-none' => [500, false],
            'object-private' => [500, false]
         ])
         ->assert();

      yield new Assertion(
         description: 'GET and DELETE: a bound row reaches the session lookup (400), a row without a usable id is refused before it (500)',
         fallback: "A row reached the wrong side of the session lookup: {$evidence}"
      )
         ->expect($Probe->methods)
         ->to->be(['row-alice' => [400, 400], 'object-7' => [400, 400], 'row-none' => [500, 500], 'object-private' => [500, 500]])
         ->assert();

      yield new Assertion(
         description: 'A refused row leaves no record in the session store',
         fallback: "A refusal stored a session record: {$evidence}"
      )
         ->expect([($Probe->stored['before'] ?? 0) >= 2, ($Probe->stored['after'] ?? -1) === ($Probe->stored['before'] ?? -2)])
         ->to->be([true, true])
         ->assert();

      yield new Assertion(
         description: 'A session a row opened before 1.4.0 (bound to its serialized form) is answered 404 to that row',
         fallback: "A row resumed a session bound to its serialized form: {$evidence}"
      )
         ->expect($Probe->upgraded)
         ->to->be(['row-alice' => 404, 'object-alice' => 404])
         ->assert();
   })
);
