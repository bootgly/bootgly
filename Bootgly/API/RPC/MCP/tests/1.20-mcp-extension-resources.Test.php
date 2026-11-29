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


use function assert;
use function json_decode;
use function rtrim;
use function str_contains;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * An extension that owns URI prefixes composes with the resources methods:
 * it makes them exist even when the application gave no `Resources`/`Reader`
 * (empty lists, the `resources` capability declared); a URI under its
 * prefixes is answered only by its `Reader` — never the application's — with
 * its own cache hints, `false` being an unknown resource (`-32602` stateless,
 * `-32002` on a session request). In an era the extension does not serve, it
 * is as if it were not configured.
 */
return new Test(
   description: 'RPC\MCP: extension resources — composition, owned prefixes, cache hints, eras',
   test: function () {
      // !
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
      $Lister = static fn (mixed $context): array => [];
      $Caller = static fn (string $name, array $arguments, mixed $context): array => ['content' => []];
      $Notes = static fn (bool $legacy = false): Extension => new Extension(
         key: 'com.example/notes',
         legacy: $legacy,
         prefixes: ['note://'],
         Reader: static fn (string $URI, mixed $context): array|false => $URI === 'note://a'
            ? [['uri' => $URI, 'mimeType' => 'text/plain', 'text' => "note a for {$context}"]]
            : false,
         TTL: 5000,
         scope: 'public'
      );
      $Call = static function (MCP $Server, string $method, string $params = '', bool $stateless = true, mixed $context = null) use ($meta): string {
         $plain = rtrim($params, ',');

         return (string) $Server->handle(
            $stateless
               ? "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"{$method}\",\"params\":{{$params}{$meta}}}"
               : "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"{$method}\",\"params\":{{$plain}}}",
            $context
         );
      };
      $server = '"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}';

      // @ An extension-only server: the resources methods exist, empty
      $Only = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true, TTL: 9, Extensions: [$Notes()]);
      yield assert(
         assertion: $Call($Only, 'resources/list') === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",\"resources\":[],\"ttlMs\":9,\"cacheScope\":\"private\",{$server}}}",
         description: 'resources/list on an extension-only server answers an empty list with the core cache hints'
      );
      yield assert(
         assertion: $Call($Only, 'resources/templates/list') === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",\"resourceTemplates\":[],\"ttlMs\":9,\"cacheScope\":\"private\",{$server}}}",
         description: 'resources/templates/list answers an empty list too'
      );
      yield assert(
         assertion: str_contains($Call($Only, 'server/discover'), '"resources":{"listChanged":false,"subscribe":false}'),
         description: 'the resources capability is declared beside the extension'
      );
      yield assert(
         assertion: $Call($Only, 'resources/read', '"uri":"note://a",', context: 'alice')
            === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",\"contents\":[{\"uri\":\"note://a\",\"mimeType\":\"text/plain\",\"text\":\"note a for alice\"}],\"ttlMs\":5000,\"cacheScope\":\"public\",{$server}}}",
         description: 'an owned URI is read by the extension, with its own cache hints — never the core ones'
      );
      yield assert(
         assertion: $Call($Only, 'resources/read', '"uri":"note://b",')
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Resource not found","data":{"uri":"note://b"}}}',
         description: 'Reader false on a stateless request: -32602 with the URI in data'
      );
      yield assert(
         assertion: $Call($Only, 'resources/read', '"uri":"file:///etc/passwd",')
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Resource not found","data":{"uri":"file:///etc/passwd"}}}',
         description: 'a URI no one owns, with no application Reader: unknown'
      );

      // @ The session era: a stateless-only extension is as if absent
      $Bare = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true);
      $initialize = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}';
      foreach (['resources/list', 'resources/templates/list', 'resources/read'] as $method) {
         yield assert(
            assertion: $Call($Only, $method, '"uri":"note://a",', stateless: false) === $Call($Bare, $method, '"uri":"note://a",', stateless: false)
               && $Call($Only, $method, '"uri":"note://a",', stateless: false) === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
            description: "a session {$method} on a stateless-only extension server is Method not found, as without it"
         );
      }
      yield assert(
         assertion: $Only->handle($initialize) === $Bare->handle($initialize),
         description: 'initialize declares no resources for a stateless-only extension'
      );

      // @ An extension that serves the session era too
      $Both = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true, Extensions: [$Notes(true)]);
      yield assert(
         assertion: $Call($Both, 'resources/read', '"uri":"note://a",', stateless: false, context: 'bob')
            === '{"jsonrpc":"2.0","id":1,"result":{"contents":[{"uri":"note://a","mimeType":"text/plain","text":"note a for bob"}]}}',
         description: 'a session read of an owned URI: the extension answers, no stateless fields'
      );
      yield assert(
         assertion: $Call($Both, 'resources/read', '"uri":"note://b",', stateless: false)
            === '{"jsonrpc":"2.0","id":1,"error":{"code":-32002,"message":"Resource not found","data":{"uri":"note://b"}}}',
         description: 'Reader false on a session request: -32002'
      );
      yield assert(
         assertion: str_contains((string) $Both->handle($initialize), '"resources":{"listChanged":false,"subscribe":false}'),
         description: 'initialize declares resources for an extension serving the session era'
      );

      // @ Beside the application's resources: owned prefixes never reach its Reader
      $seen = [];
      $Mixed = new MCP(
         name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller,
         Resources: static fn (mixed $context): array => [['uri' => 'app://x', 'name' => 'x']],
         Templates: static fn (mixed $context): array => [['uriTemplate' => 'app://{id}', 'name' => 'app']],
         Reader: static function (string $URI, mixed $context) use (&$seen): array {
            $seen[] = $URI;

            return [['uri' => $URI, 'text' => 'app']];
         },
         stateless: true,
         TTL: 9,
         Extensions: [$Notes()]
      );
      $Call($Mixed, 'resources/read', '"uri":"note://a",');
      $Call($Mixed, 'resources/read', '"uri":"note://zzz",');
      $Call($Mixed, 'resources/read', '"uri":"NOTE://a",');
      $Call($Mixed, 'resources/read', '"uri":"Note://zzz",');
      $Call($Mixed, 'resources/read', '"uri":"app://x",');
      yield assert(
         assertion: $seen === ['app://x'],
         description: 'owned URIs — read or not found, in any letter case — never reach the application Reader; other URIs do'
      );
      yield assert(
         assertion: str_contains($Call($Mixed, 'resources/read', '"uri":"NOTE://a",'), '"code":-32602,"message":"Resource not found"'),
         description: 'an owned prefix in another letter case is the extension\'s, not found by it'
      );
      $Answer = json_decode($Call($Mixed, 'resources/read', '"uri":"app://x",'), true);
      yield assert(
         assertion: $Answer['result']['ttlMs'] === 9 && $Answer['result']['cacheScope'] === 'private',
         description: 'an application read keeps the core cache hints'
      );
      yield assert(
         assertion: json_decode($Call($Mixed, 'resources/list'), true)['result']['resources'] === [['uri' => 'app://x', 'name' => 'x']]
            && json_decode($Call($Mixed, 'resources/templates/list'), true)['result']['resourceTemplates'] === [['uriTemplate' => 'app://{id}', 'name' => 'app']],
         description: 'the lists stay the application\'s'
      );
      $seen = [];
      $Call($Mixed, 'resources/read', '"uri":"note://a",', stateless: false);
      yield assert(
         assertion: $seen === ['note://a'],
         description: 'in an era the extension does not serve, its prefix is not owned: the application Reader answers'
      );

      // @ Overlapping prefixes are refused in any letter case
      $refused = false;
      try {
         new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, Extensions: [
            $Notes(),
            new Extension(key: 'com.example/upper', prefixes: ['NOTE://deep/'], Reader: static fn (string $URI): false => false)
         ]);
      }
      catch (InvalidArgumentException $Exception) {
         $refused = str_contains($Exception->getMessage(), "cannot own the prefix 'NOTE://deep/', overlapping 'note://'");
      }
      yield assert(
         assertion: $refused,
         description: 'a prefix overlapping another in another letter case is refused at construction'
      );

      // @ Letter case is ignored up to the authority only: the path is exact
      $paths = [];
      $Pathed = new MCP(
         name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true,
         Resources: static fn (mixed $context): array => [],
         Reader: static function (string $URI, mixed $context) use (&$paths): array {
            $paths[] = $URI;

            return [['uri' => $URI, 'text' => 'app']];
         },
         Extensions: [
            new Extension(key: 'com.example/upper', prefixes: ['docs://host/Private/'], Reader: static fn (string $URI): array => [['uri' => $URI, 'text' => 'upper']]),
            new Extension(key: 'com.example/lower', prefixes: ['docs://host/private/'], Reader: static fn (string $URI): array => [['uri' => $URI, 'text' => 'lower']])
         ]
      );
      $Texts = [];
      foreach (['DOCS://HOST/Private/a', 'docs://host/private/a', 'docs://host/PRIVATE/a'] as $URI) {
         $Texts[] = json_decode($Call($Pathed, 'resources/read', "\"uri\":\"{$URI}\","), true)['result']['contents'][0]['text'] ?? null;
      }
      yield assert(
         assertion: $Texts === ['upper', 'lower', 'app'] && $paths === ['docs://host/PRIVATE/a'],
         description: 'prefixes differing in path case are distinct owners; the scheme and host match in any case, the path exactly'
      );
      $Refusals = [];
      foreach ([['do', 'DOCS://host/'], ['docs', 'DOCS:'], ['a:b', 'A:B://h/'], ['DOCS:', 'docs:x']] as [$first, $second]) {
         try {
            new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, Extensions: [
               new Extension(key: 'com.example/first', prefixes: [$first], Reader: static fn (string $URI): false => false),
               new Extension(key: 'com.example/second', prefixes: [$second], Reader: static fn (string $URI): false => false)
            ]);
            $Refusals[] = false;
         }
         catch (InvalidArgumentException) {
            $Refusals[] = true;
         }
      }
      yield assert(
         assertion: $Refusals === [true, true, true, true],
         description: 'prefixes some URI falls under both are refused, whatever part of each is compared in any case'
      );

      // @ The extension Reader receives a stateless request's _meta when it declares it
      $metas = [];
      $Metered = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true, Extensions: [
         new Extension(key: 'com.example/meta', prefixes: ['meta://'], Reader: static function (string $URI, mixed $context, array $meta) use (&$metas): array {
            $metas[] = $meta['io.modelcontextprotocol/protocolVersion'] ?? null;

            return [['uri' => $URI, 'text' => 'm']];
         })
      ]);
      $Call($Metered, 'resources/read', '"uri":"meta://x",');
      yield assert(
         assertion: $metas === ['2026-07-28'],
         description: 'an extension Reader that declares a third parameter receives the request _meta'
      );

      // @ A legacy extension's own resources/* method answers session requests
      $Browse = new MCP(name: 'Tester', version: '1', Lister: $Lister, Caller: $Caller, stateless: true, Extensions: [
         new Extension(key: 'com.example/browse', legacy: true, Methods: [
            'resources/directory/read' => static fn (array $params, mixed $context): array => ['resources' => []]
         ])
      ]);
      yield assert(
         assertion: $Call($Browse, 'resources/directory/read', '"uri":"x://",', stateless: false) === '{"jsonrpc":"2.0","id":1,"result":{"resources":[]}}',
         description: 'a legacy extension method under resources/ answers a session request, though the server reads no resources'
      );
   }
);
