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


use function array_keys;
use function assert;
use function count;
use function json_decode;
use function str_contains;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP;


/**
 * Protocol extensions: an `Extension` is validated at construction; the
 * server refuses a key twice, a core method (either era, or one answered
 * Method not found on purpose), any `rpc.` name, a method or an owned prefix
 * another extension took — exact names, never wildcards. Its methods answer
 * through the core's result rules, only in the eras it serves; it is
 * advertised under `capabilities.extensions` by `server/discover`, and by
 * `initialize` only when it serves the session revisions too.
 */
return new Test(
   description: 'RPC\MCP: protocol extensions — validation, dispatch per era, advertising',
   test: function () {
      // !
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
      $Lister = static fn (mixed $context): array => [];
      $Caller = static fn (string $name, array $arguments, mixed $context): array => ['content' => []];
      $Refused = static function (callable $Build): string {
         try {
            $Build();
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }

         return '';
      };
      $Echo = static fn (array $params, mixed $context): array => ['echo' => $params['value'] ?? null];

      // @ The extension entity checks itself
      foreach (['skills', 'io.modelcontextprotocol/', '/skills', 'io..x/y', 'io.-a/y', 'io.a-/y', 'io.x/-y', 'io.x/y-'] as $key) {
         yield assert(
            assertion: $Refused(static fn (): Extension => new Extension($key)) !== '',
            description: "a malformed key is refused: '{$key}'"
         );
      }
      yield assert(
         assertion: (new Extension('com.example.app/notes_v2.beta'))->key === 'com.example.app/notes_v2.beta'
            && (new Extension('notes/x'))->key === 'notes/x',
         description: 'a key of dot-separated labels, a slash and a name is taken'
      );
      $Checks = [
         'settings that are a list' => static fn (): Extension => new Extension('a.b/c', settings: ['x', 'y']),
         'a method that is no Closure' => static fn (): Extension => new Extension('a.b/c', Methods: ['x/y' => 'strlen']),
         'a method without a name' => static fn (): Extension => new Extension('a.b/c', Methods: [$Echo]),
         'prefixes without a Reader' => static fn (): Extension => new Extension('a.b/c', prefixes: ['note://']),
         'a Reader without prefixes' => static fn (): Extension => new Extension('a.b/c', Reader: static fn (): false => false),
         'an empty prefix' => static fn (): Extension => new Extension('a.b/c', prefixes: [''], Reader: static fn (): false => false),
         'an empty result type' => static fn (): Extension => new Extension('a.b/c', types: ['']),
         'a negative TTL' => static fn (): Extension => new Extension('a.b/c', TTL: -1),
         'a scope other than private or public' => static fn (): Extension => new Extension('a.b/c', scope: 'shared')
      ];
      foreach ($Checks as $case => $Build) {
         yield assert(
            assertion: $Refused($Build) !== '',
            description: "Extension refuses {$case}"
         );
      }
      $Plain = new Extension('a.b/c');
      yield assert(
         assertion: $Plain->settings === [] && $Plain->Methods === [] && $Plain->legacy === false
            && $Plain->prefixes === [] && $Plain->Reader === null && $Plain->types === []
            && $Plain->TTL === 0 && $Plain->scope === 'private',
         description: 'the defaults: no settings, no methods, stateless only, nothing owned, 0 and private'
      );

      // @ The server refuses what would replace or shadow a core method — exact names
      $Build = static fn (array $Extensions): MCP => new MCP(
         name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true, Extensions: $Extensions
      );
      $reserved = [
         'initialize', 'notifications/initialized', 'notifications/cancelled', 'ping', 'server/discover',
         'tools/list', 'tools/call', 'resources/list', 'resources/templates/list', 'resources/read',
         'prompts/list', 'prompts/get', 'resources/subscribe', 'resources/unsubscribe', 'logging/setLevel',
         'subscriptions/listen', 'completion/complete', 'rpc.discover', 'rpc.'
      ];
      foreach ($reserved as $method) {
         $message = $Refused(static fn (): MCP => $Build([new Extension('a.b/c', Methods: [$method => $Echo])]));
         yield assert(
            assertion: $message !== '' && str_contains($message, "'{$method}'"),
            description: "the method '{$method}' cannot be taken by an extension (named in the refusal)"
         );
      }
      $Allowed = $Build([
         new Extension('a.b/c', Methods: [
            'resources/directory/read' => $Echo,
            'tasks/get' => $Echo,
            'tasks/update' => $Echo,
            'tasks/cancel' => $Echo,
            'tools/call/x' => $Echo,
            'rpc' => $Echo
         ])
      ]);
      yield assert(
         assertion: $Allowed instanceof MCP,
         description: 'names under core prefixes, the Tasks methods and near misses are allowed: never a wildcard'
      );
      yield assert(
         assertion: $Refused(static fn (): MCP => $Build([new Extension('a.b/c'), new Extension('a.b/c')])) !== '',
         description: 'a key given twice is refused'
      );
      yield assert(
         assertion: $Refused(static fn (): MCP => $Build([
            new Extension('a.b/c', Methods: ['x/get' => $Echo]),
            new Extension('a.b/d', Methods: ['x/get' => $Echo])
         ])) !== '',
         description: 'a method another extension took is refused'
      );
      $Reader = static fn (string $URI, mixed $context): false => false;
      foreach ([['note://', 'note://'], ['note://', 'note://a/'], ['note://a/', 'note://']] as [$first, $second]) {
         yield assert(
            assertion: $Refused(static fn (): MCP => $Build([
               new Extension('a.b/c', prefixes: [$first], Reader: $Reader),
               new Extension('a.b/d', prefixes: [$second], Reader: $Reader)
            ])) !== '',
            description: "overlapping owned prefixes are refused ('{$first}' and '{$second}')"
         );
      }
      yield assert(
         assertion: $Refused(static fn (): MCP => $Build(['not an extension'])) !== '',
         description: 'an element that is not an MCP\Extension is refused'
      );

      // @ Dispatch per era
      $received = [];
      $Server = $Build([
         new Extension('com.example/echo', Methods: [
            'echo/say' => $Echo,
            'echo/empty' => static fn (array $params, mixed $context): array => [],
            'echo/meta' => static function (array $params, mixed $context, array $meta) use (&$received): array {
               $received[] = [$context, $meta];

               return [];
            },
            'echo/task' => static fn (array $params, mixed $context): array => ['resultType' => 'task', 'taskId' => 't'],
            'echo/odd' => static fn (array $params, mixed $context): array => ['resultType' => 'odd']
         ], types: ['task']),
         new Extension('com.example/old', settings: ['level' => 2], Methods: [
            'old/say' => $Echo
         ], legacy: true)
      ]);
      yield assert(
         assertion: $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/say\",\"params\":{\"value\":\"hi\",{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","echo":"hi","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: 'a stateless call of an extension method answers through the core result rules'
      );
      yield assert(
         assertion: $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/empty\",\"params\":{{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: 'an empty extension result is {"resultType":"complete"} (no cache hints: not a core list)'
      );
      yield assert(
         assertion: $Server->handle('{"jsonrpc":"2.0","id":1,"method":"echo/say","params":{"value":"hi"}}')
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
         description: 'a session call of a stateless-only extension method is Method not found'
      );
      yield assert(
         assertion: $Server->handle('{"jsonrpc":"2.0","id":1,"method":"old/say","params":{"value":"hi"}}')
            === '{"jsonrpc":"2.0","id":1,"result":{"echo":"hi"}}'
            && $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"old/say\",\"params\":{\"value\":\"hi\",{$meta}}}")
               === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","echo":"hi","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: 'an extension that opts into the session era answers in both'
      );
      yield assert(
         assertion: $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/nope\",\"params\":{{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
         description: 'an unknown method under an extension prefix stays Method not found'
      );
      $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/meta\",\"params\":{{$meta}}}", 'alice');
      $Server->handle('{"jsonrpc":"2.0","id":1,"method":"echo/meta"}', 'bob');
      yield assert(
         assertion: count($received) === 1 && $received[0][0] === 'alice'
            && $received[0][1]['io.modelcontextprotocol/protocolVersion'] === '2026-07-28',
         description: 'an extension method that declares the third parameter receives the stateless _meta (and the context)'
      );
      yield assert(
         assertion: json_decode((string) $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/task\",\"params\":{{$meta}}}"), true)['result']['resultType'] === 'task'
            && $Server->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/odd\",\"params\":{{$meta}}}")
               === '{"jsonrpc":"2.0","id":1,"error":{"code":-32603,"message":"Internal error"}}',
         description: 'a result type an extension declares is kept; an undeclared one is an internal error'
      );

      // @ Advertising
      $Bare = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true);
      $None = $Build([]);
      $discover = "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"server/discover\",\"params\":{{$meta}}}";
      $initialize = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}';
      yield assert(
         assertion: $None->handle($discover) === $Bare->handle($discover)
            && $None->handle($initialize) === $Bare->handle($initialize)
            && str_contains((string) $None->handle($discover), 'extensions') === false,
         description: 'no extension: server/discover and initialize are byte-identical, no extensions member'
      );
      $Discovered = json_decode((string) $Server->handle($discover), false);
      yield assert(
         assertion: str_contains((string) $Server->handle($discover), '"extensions":{"com.example/echo":{},"com.example/old":{"level":2}}'),
         description: 'server/discover advertises every extension: empty settings as {}, others as their object'
      );
      yield assert(
         assertion: $Discovered->result->capabilities->extensions->{'com.example/echo'} instanceof stdClass,
         description: 'the empty settings decode as an object'
      );
      yield assert(
         assertion: str_contains((string) $Server->handle($initialize), '"extensions":{"com.example/old":{"level":2}}')
            && str_contains((string) $Server->handle($initialize), 'com.example/echo') === false,
         description: 'initialize advertises only the extensions that serve the session era'
      );
      $Stateless = $Build([new Extension('com.example/echo', Methods: ['echo/say' => $Echo])]);
      yield assert(
         assertion: $Stateless->handle($initialize) === $Bare->handle($initialize),
         description: 'with only stateless extensions, initialize is byte-identical to a server without any'
      );

      // @ The switch off: every request is a session one
      $Off = new MCP(
         name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller,
         Extensions: [new Extension('com.example/echo', Methods: ['echo/say' => $Echo])]
      );
      yield assert(
         assertion: $Off->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"echo/say\",\"params\":{{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
         description: 'stateless off: a stateless-only extension is never served'
      );

      // @ Errors raised by an extension method travel as any closure's
      $Faulty = $Build([new Extension('com.example/f', Methods: [
         'f/throw' => static function (array $params, mixed $context): never {
            throw new Fault(-32021, 'Missing capability', ['requiredCapabilities' => ['extensions' => ['com.example/f' => new stdClass]]]);
         },
         'f/crash' => static function (array $params, mixed $context): never {
            throw new RuntimeException('secret detail');
         }
      ])]);
      yield assert(
         assertion: $Faulty->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"f/throw\",\"params\":{{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32021,"message":"Missing capability","data":{"requiredCapabilities":{"extensions":{"com.example/f":{}}}}}}',
         description: 'a Fault from an extension method reaches the client, a stdClass in its data as {}'
      );
      yield assert(
         assertion: $Faulty->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"f/crash\",\"params\":{{$meta}}}")
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32603,"message":"Internal error"}}',
         description: 'any other exception is an internal error, its message withheld'
      );
      yield assert(
         assertion: array_keys((array) $Discovered->result->capabilities) === ['tools', 'extensions'],
         description: 'an extension without owned prefixes adds no resources capability'
      );
   }
);
