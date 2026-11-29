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
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * The stateless revision is opt-in. Off (the default), `server/discover` is an
 * unknown method and a request carrying the modern `_meta` is answered as a
 * session request, exactly as before. On, each request picks its era:
 * `initialize` is always a session request, the modern `_meta` key makes a
 * request stateless, anything else stays a session request. `server/discover`
 * describes the server; the methods the revision removed answer Method not
 * found. The cache hints are checked at construction.
 */
return new Test(
   description: 'RPC\MCP: the stateless switch — off by default, eras per request, server/discover',
   test: function () {
      // !
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
      $initialized = 0;
      $Build = static function (bool $stateless) use (&$initialized): MCP {
         return new MCP(
            name: 'Tester',
            version: '1',
            Lister: static fn (mixed $context): array => [['name' => 'echo']],
            Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
            instructions: 'Use echo.',
            Resources: static fn (mixed $context): array => [],
            Reader: static fn (string $URI, mixed $context): array => [],
            Initializer: static function (string $revision, array $params, mixed $context) use (&$initialized): void {
               $initialized++;
            },
            stateless: $stateless
         );
      };
      $Off = $Build(false);
      $On = $Build(true);

      // @ The defaults
      $Default = new MCP('Tester', '1', static fn (): array => [], static fn (): array => []);
      yield assert(
         assertion: $Default->stateless === false && $Default->TTL === 0 && $Default->scope === 'private',
         description: 'stateless is off by default; the cache hints default to 0 and private'
      );
      yield assert(
         assertion: MCP::STATELESS === ['2026-07-28'],
         description: 'MCP::STATELESS lists the stateless revision'
      );
      yield assert(
         assertion: MCP::HEADER_MISMATCH === -32020 && MCP::MISSING_CAPABILITY === -32021 && MCP::UNSUPPORTED_VERSION === -32022,
         description: 'the stateless error codes have their constants'
      );

      // @ Off: no discovery, modern requests answered as session requests
      $answer = $Off->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"server/discover\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
         description: "off: server/discover is an unknown method (got {$answer})"
      );
      $answer = $Off->handle("{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/list\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":2,"result":{"tools":[{"name":"echo"}]}}',
         description: "off: a request with the modern _meta is answered as before (got {$answer})"
      );
      $answer = $Off->handle("{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"ping\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":3,"result":{}}',
         description: "off: ping with the modern _meta still answers (got {$answer})"
      );

      // @ On: server/discover
      $answer = $On->handle("{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"server/discover\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":4,"result":{"resultType":"complete","supportedVersions":["2026-07-28"],'
            . '"capabilities":{"tools":{"listChanged":false},"resources":{"listChanged":false,"subscribe":false}},'
            . '"instructions":"Use echo.","ttlMs":0,"cacheScope":"private",'
            . '"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "on: server/discover lists MCP::STATELESS, the capabilities, the instructions, the cache hints and the server (got {$answer})"
      );
      $answer = $On->handle('{"jsonrpc":"2.0","id":5,"method":"server/discover"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":5,"error":{"code":-32602,"message":"Invalid params: _meta io.modelcontextprotocol/protocolVersion is required"}}',
         description: "on: server/discover without the modern _meta is Invalid params (got {$answer})"
      );

      // @ On: the eras
      $answer = $On->handle('{"jsonrpc":"2.0","id":6,"method":"tools/list"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":6,"result":{"tools":[{"name":"echo"}]}}',
         description: "on: a request without the modern _meta is a session request, answered as before (got {$answer})"
      );
      $answer = $On->handle('{"jsonrpc":"2.0","id":7,"method":"tools/list","params":{"_meta":{"progressToken":1}}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":7,"result":{"tools":[{"name":"echo"}]}}',
         description: "on: a _meta without the revision key is a session request (got {$answer})"
      );
      $answer = $On->handle("{\"jsonrpc\":\"2.0\",\"id\":8,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"2025-06-18\",{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":8,"result":{"protocolVersion":"2025-06-18","capabilities":{"tools":{"listChanged":false},"resources":{"listChanged":false,"subscribe":false}},"serverInfo":{"name":"Tester","version":"1"},"instructions":"Use echo."}}'
            && $initialized === 1,
         description: "on: initialize is a session request whatever _meta it carries; the Initializer runs (got {$answer})"
      );
      $answer = $On->handle("{\"jsonrpc\":\"2.0\",\"id\":9,\"method\":\"tools/list\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":9,"result":{"resultType":"complete","tools":[{"name":"echo"}],"ttlMs":0,"cacheScope":"private","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}'
            && $initialized === 1,
         description: "on: the modern _meta key makes a request stateless; the Initializer is never called (got {$answer})"
      );

      // @@ On: the methods the stateless revision does not have
      foreach (['ping', 'notifications/initialized', 'resources/subscribe', 'resources/unsubscribe', 'logging/setLevel', 'subscriptions/listen', 'completion/complete'] as $index => $method) {
         $answer = $On->handle("{\"jsonrpc\":\"2.0\",\"id\":{$index},\"method\":\"{$method}\",\"params\":{{$meta}}}");
         yield assert(
            assertion: $answer === "{\"jsonrpc\":\"2.0\",\"id\":{$index},\"error\":{\"code\":-32601,\"message\":\"Method not found\"}}",
            description: "on: a stateless {$method} is Method not found (got {$answer})"
         );
      }
      $answer = $On->handle('{"jsonrpc":"2.0","id":10,"method":"ping"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":10,"result":{}}',
         description: "on: a session ping still answers (got {$answer})"
      );
      $answer = $On->handle("{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === null,
         description: 'on: a stateless notification is never answered'
      );

      // @@ The cache hints are checked at construction
      foreach ([[-1, 'private'], [0, 'shared'], [0, 'Public']] as [$TTL, $scope]) {
         $refused = false;
         try {
            new MCP('Tester', '1', static fn (): array => [], static fn (): array => [], TTL: $TTL, scope: $scope);
         }
         catch (InvalidArgumentException) {
            $refused = true;
         }
         yield assert(
            assertion: $refused,
            description: "TTL {$TTL} with scope '{$scope}' is refused at construction"
         );
      }
      $Public = new MCP('Tester', '1', static fn (): array => [], static fn (): array => [], stateless: true, TTL: 60_000, scope: 'public');
      $answer = $Public->handle("{\"jsonrpc\":\"2.0\",\"id\":11,\"method\":\"tools/list\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":11,"result":{"resultType":"complete","tools":[],"ttlMs":60000,"cacheScope":"public","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "the configured TTL and scope are the hints sent (got {$answer})"
      );
   }
);
