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

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * A stateless request's `_meta` is checked before the method runs: a revision
 * that is not a string, or client capabilities missing or not an object, is
 * Invalid params (`-32602`); a revision this server does not speak
 * statelessly — a session revision included — is `-32022` with the
 * supported list (`MCP::STATELESS` only, never `MCP::VERSIONS`) and the
 * requested one. A method that does not exist stays Method not found.
 */
return new Test(
   description: 'RPC\MCP: the stateless _meta — Invalid params and Unsupported protocol version',
   test: function () {
      // !
      $called = 0;
      $MCP = new MCP(
         name: 'Tester',
         version: '1',
         Lister: static function (mixed $context) use (&$called): array {
            $called++;

            return [];
         },
         Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
         stateless: true
      );
      $revision = 'io.modelcontextprotocol/protocolVersion';
      $capabilities = 'io.modelcontextprotocol/clientCapabilities';

      // @@ Invalid params
      $cases = [
         'a number revision' => "{\"{$revision}\":20260728,\"{$capabilities}\":{}}",
         'a null revision' => "{\"{$revision}\":null,\"{$capabilities}\":{}}",
         'an object revision' => "{\"{$revision}\":{},\"{$capabilities}\":{}}",
         'no client capabilities' => "{\"{$revision}\":\"2026-07-28\"}",
         'null client capabilities' => "{\"{$revision}\":\"2026-07-28\",\"{$capabilities}\":null}",
         'a string as client capabilities' => "{\"{$revision}\":\"2026-07-28\",\"{$capabilities}\":\"all\"}",
         'a list as client capabilities' => "{\"{$revision}\":\"2026-07-28\",\"{$capabilities}\":[1]}"
      ];
      foreach ($cases as $case => $meta) {
         $answer = (string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\",\"params\":{\"_meta\":{$meta}}}");
         $decoded = json_decode($answer, true);

         yield assert(
            assertion: ($decoded['error']['code'] ?? null) === -32602,
            description: "{$case}: Invalid params (got {$answer})"
         );
      }

      // @@ Unsupported protocol version
      foreach (['2099-01-01', '2025-11-25', '2024-11-05', ''] as $requested) {
         $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/list\",\"params\":{\"_meta\":{\"{$revision}\":\"{$requested}\",\"{$capabilities}\":{}}}}");

         yield assert(
            assertion: $answer === "{\"jsonrpc\":\"2.0\",\"id\":2,\"error\":{\"code\":-32022,\"message\":\"Unsupported protocol version\",\"data\":{\"supported\":[\"2026-07-28\"],\"requested\":\"{$requested}\"}}}",
            description: "revision '{$requested}' in _meta: -32022 listing only MCP::STATELESS (got {$answer})"
         );
      }
      $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"server/discover\",\"params\":{\"_meta\":{\"{$revision}\":\"2025-06-18\",\"{$capabilities}\":{}}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":3,"error":{"code":-32022,"message":"Unsupported protocol version","data":{"supported":["2026-07-28"],"requested":"2025-06-18"}}}',
         description: "server/discover with a session revision: -32022 (got {$answer})"
      );

      // @ A capabilities object with members and a client info pass
      $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"tools/list\",\"params\":{\"_meta\":{\"{$revision}\":\"2026-07-28\",\"{$capabilities}\":{\"elicitation\":{}},\"io.modelcontextprotocol/clientInfo\":{\"name\":\"c\",\"version\":\"1\"}}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":4,"result":{"resultType":"complete","tools":[],"ttlMs":0,"cacheScope":"private","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "a well-formed _meta is served (got {$answer})"
      );
      yield assert(
         assertion: $called === 1,
         description: 'no refused request reached the application'
      );

      // @ An unknown method stays Method not found, whatever its _meta
      $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":5,\"method\":\"tools/unknown\",\"params\":{\"_meta\":{\"{$revision}\":7}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":5,"error":{"code":-32601,"message":"Method not found"}}',
         description: "an unknown method: Method not found (got {$answer})"
      );
   }
);
