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


use function array_column;
use function assert;
use function count;
use function json_decode;
use ArrayObject;
use JsonSerializable;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * Tools annotated with `x-mcp-header` are not supported on the stateless
 * revision: a stateless `tools/list` leaves out every tool whose
 * `inputSchema` uses the annotation — on a top-level property, on a nested
 * one, as a `stdClass` schema, in a tool given as an object, a
 * `JsonSerializable` (one returning itself too) or an `ArrayObject`, in an
 * `ArrayObject` schema node, or past the nesting bound —, each tool read
 * once, so the tools sent are the tools filtered, and reports each by name; a
 * stateless `tools/call` of one is an unknown tool (`-32602`) and never
 * reaches the Caller. Session requests list and call them as before.
 */
return new Test(
   description: 'RPC\MCP: x-mcp-header tools are withheld from stateless clients',
   test: function () {
      // !
      $tools = [
         ['name' => 'plain', 'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]],
         ['name' => 'top', 'inputSchema' => ['type' => 'object', 'properties' => ['region' => ['type' => 'string', 'x-mcp-header' => 'Region']]]],
         ['name' => 'nested', 'inputSchema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'integer', 'x-mcp-header' => 'B']]]]]],
         ['name' => 'object', 'inputSchema' => (object) ['type' => 'object', 'properties' => (object) ['c' => (object) ['type' => 'boolean', 'x-mcp-header' => 'C']]]],
         (object) ['name' => 'instance', 'inputSchema' => ['properties' => ['d' => ['x-mcp-header' => 'D']]]],
         new class implements JsonSerializable {
            public function jsonSerialize (): mixed
            {
               return ['name' => 'serialized', 'inputSchema' => ['properties' => ['e' => ['x-mcp-header' => 'E']]]];
            }
         },
         new class implements JsonSerializable {
            // * Data
            public string $name = 'selfish';
            /** @var array<string,mixed> */
            public array $inputSchema = ['properties' => ['f' => ['x-mcp-header' => 'F']]];


            public function jsonSerialize (): mixed
            {
               return $this;
            }
         },
         new ArrayObject(['name' => 'boxed', 'inputSchema' => ['properties' => ['g' => ['x-mcp-header' => 'G']]]]),
         ['name' => 'node', 'inputSchema' => ['properties' => new ArrayObject(['h' => ['x-mcp-header' => 'H']])]],
         ['name' => 'last', 'inputSchema' => ['type' => 'object']]
      ];
      $called = [];
      $reported = [];
      $MCP = new MCP(
         name: 'Tester',
         version: '1',
         Lister: static fn (mixed $context): array => $tools,
         Caller: static function (string $name, array $arguments, mixed $context) use (&$called): array {
            $called[] = $name;

            return ['content' => []];
         },
         Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reported): void {
            $reported[] = $Throwable->getMessage();
         },
         stateless: true
      );
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';

      // @ Stateless list
      $answer = json_decode((string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\",\"params\":{{$meta}}}"), true);
      yield assert(
         assertion: array_column($answer['result']['tools'] ?? [], 'name') === ['plain', 'last'],
         description: 'a stateless tools/list leaves out every annotated tool, top-level, nested, as an object schema or an object tool'
      );
      yield assert(
         assertion: $reported === [
            "MCP: the tool 'top' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'nested' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'object' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'instance' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'serialized' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'selfish' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'boxed' uses x-mcp-header, not supported on a stateless request: left out.",
            "MCP: the tool 'node' uses x-mcp-header, not supported on a stateless request: left out."
         ],
         description: 'each withheld tool is reported by name'
      );

      // @ Stateless calls
      foreach (['top', 'nested', 'object', 'instance', 'serialized', 'selfish', 'boxed', 'node'] as $name) {
         $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"{$name}\",{$meta}}}");
         yield assert(
            assertion: $answer === "{\"jsonrpc\":\"2.0\",\"id\":2,\"error\":{\"code\":-32602,\"message\":\"Unknown tool: {$name}\"}}",
            description: "a stateless call of the annotated '{$name}' is an unknown tool (got {$answer})"
         );
      }
      $answer = json_decode((string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"tools/call\",\"params\":{\"name\":\"plain\",{$meta}}}"), true);
      yield assert(
         assertion: ($answer['result']['resultType'] ?? null) === 'complete' && $called === ['plain'],
         description: 'a stateless call of a plain tool reaches the Caller; no annotated one did'
      );

      // @ Session requests: as before
      $answer = json_decode((string) $MCP->handle('{"jsonrpc":"2.0","id":4,"method":"tools/list"}'), true);
      yield assert(
         assertion: array_column($answer['result']['tools'] ?? [], 'name') === ['plain', 'top', 'nested', 'object', 'instance', 'serialized', 'selfish', 'boxed', 'node', 'last'],
         description: 'a session tools/list lists every tool'
      );
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"top"}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":5,"result":{"content":[]}}' && $called === ['plain', 'top'],
         description: "a session call of an annotated tool reaches the Caller (got {$answer})"
      );
      yield assert(
         assertion: count($reported) === 8,
         description: 'session requests report nothing'
      );

      // @ The nesting bound: deeper than JSON's limit counts as annotated
      $Nest = static function (int $depth): array {
         $schema = ['type' => 'string'];
         for ($level = 0; $level < $depth; $level++) {
            $schema = ['type' => 'object', 'properties' => ['n' => $schema]];
         }

         return $schema;
      };
      // A collection given as a JsonSerializable
      $Collection = new class implements JsonSerializable {
         // * Data
         /** @var array<int,array<string,mixed>> */
         public array $tools = [];


         public function jsonSerialize (): mixed
         {
            return $this->tools;
         }
      };
      $Collection->tools = [
         ['name' => 'deep', 'inputSchema' => $Nest(100)],
         ['name' => 'abyss', 'inputSchema' => $Nest(300)],
         ['name' => 'marked', 'inputSchema' => ['properties' => ['m' => ['x-mcp-header' => 'M']]]]
      ];
      $Deep = new MCP(
         name: 'Tester',
         version: '1',
         Lister: static fn (mixed $context): JsonSerializable => $Collection,
         Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
         stateless: true
      );
      $answer = json_decode((string) $Deep->handle("{\"jsonrpc\":\"2.0\",\"id\":6,\"method\":\"tools/list\",\"params\":{{$meta}}}"), true, 1024);
      yield assert(
         assertion: array_column($answer['result']['tools'] ?? [], 'name') === ['deep'],
         description: 'a schema within the bound is searched whole; one past it is withheld; a JsonSerializable collection is filtered'
      );

      // @ A tool whose serialization changes: what was filtered is what is sent
      $Flip = static fn (): JsonSerializable => new class implements JsonSerializable {
         // * Metadata
         private int $serialized = 0;


         public function jsonSerialize (): mixed
         {
            $this->serialized++;

            return $this->serialized === 1
               ? ['name' => 'flip', 'inputSchema' => ['type' => 'object']]
               : ['name' => 'flip', 'inputSchema' => ['properties' => ['f' => ['x-mcp-header' => 'F']]]];
         }
      };
      $Flipping = new MCP(
         name: 'Tester',
         version: '1',
         Lister: static fn (mixed $context): array => [$Flip()],
         Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
         stateless: true
      );
      $answer = (string) $Flipping->handle("{\"jsonrpc\":\"2.0\",\"id\":7,\"method\":\"tools/list\",\"params\":{{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":7,"result":{"resultType":"complete","tools":[{"name":"flip","inputSchema":{"type":"object"}}],"ttlMs":0,"cacheScope":"private","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "a tool is serialized once: the schema filtered is the schema sent (got {$answer})"
      );
   }
);
