<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use function array_key_exists;
use function assert;
use function is_array;
use function is_string;
use function json_decode;
use function str_contains;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON;
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP;


/**
 * Tasks (`io.modelcontextprotocol/tasks`) has no helper: an application
 * expresses it with a plain `Extension` over its own store — `tasks/get`,
 * `tasks/update`, `tasks/cancel` — and a Caller that declares the metadata
 * argument, answering a flat `CreateTaskResult` (`resultType: "task"`) only to
 * a client that declares the extension, `-32021` otherwise. What the
 * framework must carry for that: the `{}` capability reaching the closures,
 * the `"task"` result type accepted because the extension declares it,
 * `stdClass` in Fault data sent as `{}`, empty results as
 * `{"resultType":"complete"}`.
 */
return new Test(
   description: 'RPC\MCP: Tasks expressed through the extension mechanism',
   test: function () {
      // !
      $key = 'io.modelcontextprotocol/tasks';
      $Store = new class {
         /** @var array<string,array<string,mixed>> */
         public array $tasks = [];
         public int $next = 0;
      };
      $Declares = static function (mixed $meta) use ($key): bool {
         $capabilities = is_array($meta) ? ($meta['io.modelcontextprotocol/clientCapabilities'] ?? null) : null;
         $extensions = is_array($capabilities) ? ($capabilities['extensions'] ?? null) : null;

         // (a conforming `{}` decodes to `[]`: presence, never truthiness)
         return is_array($extensions) && array_key_exists($key, $extensions);
      };
      $Missing = static fn (): Fault => new Fault(
         MCP::MISSING_CAPABILITY,
         'Missing required client capability',
         ['requiredCapabilities' => ['extensions' => [$key => new stdClass]]]
      );
      $seen = [];
      $Guard = static function (mixed $meta) use ($Declares, $Missing, &$seen): void {
         $seen[] = $Declares($meta);
         if ($Declares($meta) === false) {
            throw $Missing();
         }
      };
      $Find = static function (array $params) use ($Store): string {
         $id = $params['taskId'] ?? null;
         if (is_string($id) === false || isset($Store->tasks[$id]) === false) {
            throw new Fault(JSON::INVALID_PARAMS, 'Unknown task');
         }

         return $id;
      };
      $Tasks = new Extension(
         key: $key,
         Methods: [
            'tasks/get' => static function (array $params, mixed $context, array $meta) use ($Guard, $Find, $Store): array {
               $Guard($meta);

               return $Store->tasks[$Find($params)];
            },
            'tasks/update' => static function (array $params, mixed $context, array $meta) use ($Guard, $Find, $Store): array {
               $Guard($meta);
               $id = $Find($params);
               $Store->tasks[$id]['status'] = 'working';
               $Store->tasks[$id]['lastUpdatedAt'] = '2026-11-29T10:00:01Z';

               return [];
            },
            'tasks/cancel' => static function (array $params, mixed $context, array $meta) use ($Guard, $Find, $Store): array {
               $Guard($meta);
               $Store->tasks[$Find($params)]['status'] = 'cancelled';

               return [];
            }
         ],
         types: ['task']
      );
      // (the metadata argument has a default: a session request calls the Caller without it)
      $Caller = static function (string $name, array $arguments, mixed $context, null|array $meta = null) use ($Declares, $Missing, $Store): array {
         if ($name !== 'render' || $meta === null) {
            return ['content' => [['type' => 'text', 'text' => 'now']]];
         }
         if ($Declares($meta) === false) {
            throw $Missing();
         }
         $Store->next++;
         $id = "task-{$Store->next}";
         $Store->tasks[$id] = [
            'resultType' => 'complete',
            'taskId' => $id,
            'status' => 'working',
            'createdAt' => '2026-11-29T10:00:00Z',
            'lastUpdatedAt' => '2026-11-29T10:00:00Z',
            'ttlMs' => 60000
         ];

         return ['resultType' => 'task'] + $Store->tasks[$id] + ['pollIntervalMs' => 1000];
      };
      $MCP = new MCP(
         name: 'Tester', version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'render', 'inputSchema' => ['type' => 'object']]],
         Caller: $Caller,
         stateless: true,
         Extensions: [$Tasks]
      );
      $Request = static function (string $method, string $params, bool $declared = true) use ($MCP): string {
         $capabilities = $declared ? '{"extensions":{"io.modelcontextprotocol/tasks":{}}}' : '{}';

         return (string) $MCP->handle(
            "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"{$method}\",\"params\":{{$params}\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",\"io.modelcontextprotocol/clientCapabilities\":{$capabilities}}}}"
         );
      };
      $missing = '{"jsonrpc":"2.0","id":1,"error":{"code":-32021,"message":"Missing required client capability","data":{"requiredCapabilities":{"extensions":{"io.modelcontextprotocol/tasks":{}}}}}}';

      // @ Advertised, settings `{}`
      yield assert(
         assertion: str_contains($Request('server/discover', ''), '"extensions":{"io.modelcontextprotocol/tasks":{}}'),
         description: 'server/discover advertises the Tasks extension with {}'
      );

      // @ create → get → update → cancel
      $Created = json_decode($Request('tools/call', '"name":"render","arguments":{},'), true)['result'];
      yield assert(
         assertion: $Created['resultType'] === 'task' && $Created['taskId'] === 'task-1' && $Created['status'] === 'working'
            && $Created['ttlMs'] === 60000 && $Created['pollIntervalMs'] === 1000
            && isset($Created['task']) === false,
         description: 'tools/call answers a flat CreateTaskResult: the "task" result type the extension declares is kept'
      );
      yield assert(
         assertion: $seen === [] && $Store->tasks !== [],
         description: 'the {} capability in _meta reached the Caller as declared (array_key_exists on a decoded {})'
      );
      $Got = json_decode($Request('tasks/get', '"taskId":"task-1",'), true)['result'];
      yield assert(
         assertion: $Got['taskId'] === 'task-1' && $Got['resultType'] === 'complete' && $seen === [true],
         description: 'tasks/get reads the store; the extension method got the capability too'
      );
      $server = '"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}';
      yield assert(
         assertion: $Request('tasks/update', '"taskId":"task-1",') === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",{$server}}}"
            && $Request('tasks/cancel', '"taskId":"task-1",') === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",{$server}}}",
         description: 'the empty tasks/update and tasks/cancel results answer {"resultType":"complete"}'
      );
      yield assert(
         assertion: $Store->tasks['task-1']['status'] === 'cancelled'
            && json_decode($Request('tasks/get', '"taskId":"task-1",'), true)['result']['status'] === 'cancelled',
         description: 'the cancel reached the store'
      );
      yield assert(
         assertion: $Request('tasks/get', '"taskId":"task-9",') === '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Unknown task"}}',
         description: 'an unknown task is -32602'
      );

      // @ A client that does not declare it: -32021, Fault data {} sent as {}
      yield assert(
         assertion: $Request('tools/call', '"name":"render","arguments":{},', declared: false) === $missing,
         description: 'tools/call without the capability: -32021 with requiredCapabilities, the empty object as {}'
      );
      foreach (['tasks/get', 'tasks/update', 'tasks/cancel'] as $method) {
         yield assert(
            assertion: $Request($method, '"taskId":"task-1",', declared: false) === $missing,
            description: "{$method} without the capability: -32021"
         );
      }
      yield assert(
         assertion: json_decode($Request('tools/call', '"name":"other","arguments":{},', declared: false), true)['result']['resultType'] === 'complete',
         description: 'a tool that answers at once still answers a client without the capability'
      );

      // @ The "task" result type is accepted only because the extension declares it
      $Undeclared = new MCP(
         name: 'Tester', version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'render']],
         Caller: $Caller,
         stateless: true,
         Extensions: [new Extension(key: $key, Methods: $Tasks->Methods)]
      );
      yield assert(
         assertion: $Undeclared->handle('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"render","arguments":{},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{"extensions":{"io.modelcontextprotocol/tasks":{}}}}}}')
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32603,"message":"Internal error"}}',
         description: 'without types: ["task"], the same result is an internal error'
      );
      yield assert(
         assertion: $MCP->handle('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"render","arguments":{}}}')
            === '{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"now"}]}}',
         description: 'a session tools/call of the same tool runs it at once: the Caller gets no metadata argument'
      );
      yield assert(
         assertion: $MCP->handle('{"jsonrpc":"2.0","id":1,"method":"tasks/get","params":{"taskId":"task-1"}}')
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
         description: 'a session-era tasks/get (the wire-incompatible 2025-11-25 Tasks) never reaches the extension'
      );
   }
);
