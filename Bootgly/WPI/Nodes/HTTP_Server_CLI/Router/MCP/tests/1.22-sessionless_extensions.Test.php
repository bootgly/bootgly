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
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP\Extension;
use Bootgly\API\RPC\MCP\Skills;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Protocol extensions over Streamable HTTP, without a session: a Skills
 * server is discovered, listed, read and browsed by a `2026-07-28` client,
 * the Authorizer scoping it by the request identity (a denied skill answers
 * as an unknown one); a Tasks extension answers `tasks/get` with any
 * `Mcp-Name` (the `taskId` is not compared) and its `-32021` is a `400`; an
 * unknown extension method is a `404`. A session client on the same endpoint
 * sees no extension.
 */
$root = Temporaries::reserve('mcp-router-skills');
mkdir("{$root}/demo", 0o755, true);
mkdir("{$root}/secret", 0o755, true);
file_put_contents("{$root}/demo/SKILL.md", "---\nname: demo\ndescription: A demo skill.\n---\n# Demo\n");
file_put_contents("{$root}/secret/SKILL.md", "---\nname: secret\ndescription: Only for alice.\n---\n");
$key = 'io.modelcontextprotocol/tasks';
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
   stateless: true,
   Extensions: [
      new Skills(
         $root,
         directoryRead: true,
         // (the context is the Request: its identity scopes the skills)
         Authorizer: static fn (string $name, mixed $context): bool
            => $name !== 'secret' || ($context instanceof Request && $context->identity === 'alice')
      ),
      new Extension(key: $key, Methods: [
         'tasks/get' => static function (array $params, mixed $context, array $meta) use ($key): array {
            $extensions = $meta['io.modelcontextprotocol/clientCapabilities']['extensions'] ?? null;
            if (is_array($extensions) === false || array_key_exists($key, $extensions) === false) {
               throw new Fault(RPC\MCP::MISSING_CAPABILITY, 'Missing required client capability', [
                  'requiredCapabilities' => ['extensions' => [$key => new stdClass]]
               ]);
            }

            return ['taskId' => $params['taskId'] ?? null, 'status' => 'working'];
         }
      ])
   ]
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.22:']));
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $root, $key): string {
      try {
         $A = [];
         $Message = static fn (string $method, array $params = [], bool $tasks = false): array => [
            'jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params + ['_meta' => [
               'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
               'io.modelcontextprotocol/clientCapabilities' => $tasks ? ['extensions' => [$key => new stdClass]] : new stdClass
            ]]
         ];
         $Headers = static fn (string $method, null|string $name = null, string $user = 'bob'): array => [
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method, 'X-User' => $user
         ] + ($name === null ? [] : ['Mcp-Name' => $name]);
         $Send = static fn (string $method, array $params = [], null|string $name = null, string $user = 'bob', bool $tasks = false): array
            => Client::call($hostPort, $testIndex, $Message($method, $params, $tasks), $Headers($method, $name, $user));

         // @ Skills
         $Discover = $Send('server/discover');
         $A['discover'] = [$Discover['code'], array_keys($Discover['json']['result']['capabilities']['extensions'] ?? [])];
         $Bob = $Send('skills/list');
         $Alice = $Send('skills/list', user: 'alice');
         $A['list'] = [
            $Bob['code'],
            array_column($Bob['json']['result']['skills'] ?? [], 'uri'),
            array_column($Alice['json']['result']['skills'] ?? [], 'uri')
         ];
         $Read = $Send('resources/read', ['uri' => 'skill://demo/SKILL.md'], 'skill://demo/SKILL.md');
         $A['read'] = [$Read['code'], $Read['json']['result']['contents'][0]['mimeType'] ?? null, $Read['json']['result']['ttlMs'] ?? null];
         $Mismatch = $Send('resources/read', ['uri' => 'skill://demo/SKILL.md'], 'skill://other/SKILL.md');
         $A['mismatch'] = [$Mismatch['code'], $Mismatch['json']['error']['code'] ?? null];
         $Browse = $Send('resources/directory/read', ['uri' => 'skill://demo']);
         $A['browse'] = [$Browse['code'], array_column($Browse['json']['result']['resources'] ?? [], 'name')];
         $Denied = $Send('skills/get', ['uri' => 'skill://secret/SKILL.md']);
         $Missing = $Send('skills/get', ['uri' => 'skill://nothing/SKILL.md']);
         $A['denied'] = [$Denied['code'], $Denied['json']['error'] ?? null, $Missing['code'], $Missing['json']['error']['message'] ?? null];

         // @ Tasks
         $Task = $Send('tasks/get', ['taskId' => 'task-1'], 'task-1', tasks: true);
         $Other = $Send('tasks/get', ['taskId' => 'task-1'], 'not-the-task-id', tasks: true);
         $Undeclared = $Send('tasks/get', ['taskId' => 'task-1'], 'task-1');
         $A['tasks'] = [
            $Task['code'], $Task['json']['result']['status'] ?? null, $Other['code'],
            $Undeclared['code'], $Undeclared['json']['error']['code'] ?? null,
            $Undeclared['json']['error']['data'] ?? null, str_contains($Undeclared['body'], '{"io.modelcontextprotocol/tasks":{}}')
         ];
         $Unknown = $Send('skills/nothing');
         $A['unknown'] = [$Unknown['code'], $Unknown['json']['error']['code'] ?? null];

         // @ A session client sees no extension
         $Init = Client::call($hostPort, $testIndex, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
         ], ['X-User' => 'alice']);
         $session = ['X-User' => 'alice', 'Mcp-Session-Id' => $Init['headers']['mcp-session-id'] ?? ''];
         $Legacy = Client::call($hostPort, $testIndex, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'skills/list'], $session);
         $A['session'] = [
            $Init['code'], array_keys($Init['json']['result']['capabilities'] ?? []),
            $Legacy['code'], $Legacy['json']['error']['code'] ?? null
         ];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }
      finally {
         foreach (['demo', 'secret'] as $skill) {
            @unlink("{$root}/{$skill}/SKILL.md");
            @rmdir("{$root}/{$skill}");
         }
         @rmdir($root);
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         $Request->identity = $Request->Header->get('X-User');

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);
      $Checks = [
         'server/discover advertises both extensions without a session' =>
            ['discover', [200, ['io.modelcontextprotocol/skills', 'io.modelcontextprotocol/tasks']]],
         'skills/list is scoped by the request identity' =>
            ['list', [200, ['skill://demo/SKILL.md'], ['skill://demo/SKILL.md', 'skill://secret/SKILL.md']]],
         'resources/read of a skill file, its Mcp-Name compared, with the Skills cache hints' =>
            ['read', [200, 'text/markdown', 0]],
         'a resources/read whose Mcp-Name differs from the URI is 400 -32020' =>
            ['mismatch', [400, -32020]],
         'resources/directory/read lists the skill directory' =>
            ['browse', [200, ['SKILL.md']]],
         'a denied skill answers 200 with the unknown-skill error, as a missing one' =>
            ['denied', [200, ['code' => -32602, 'message' => 'No skill is served at skill://secret/SKILL.md'], 200, 'No skill is served at skill://nothing/SKILL.md']],
         'tasks/get answers with any Mcp-Name; without the capability it is 400 -32021, its data an object' =>
            ['tasks', [200, 'working', 200, 400, -32021, ['requiredCapabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => []]]], true]],
         'an unknown extension method is 404 -32601' =>
            ['unknown', [404, -32601]],
         'a session client: no extension in initialize, an extension method is -32601' =>
            ['session', [200, ['tools'], 200, -32601]]
      ];

      foreach ($Checks as $description => [$field, $expected]) {
         yield new Assertion(
            description: $description,
            fallback: "Failed — {$evidence}"
         )
            ->expect($A[$field] ?? null)
            ->to->be($expected)
            ->assert();
      }
   })
);
