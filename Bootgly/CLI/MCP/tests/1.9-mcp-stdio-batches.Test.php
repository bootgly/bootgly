<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP;


use function assert;
use function explode;
use function fopen;
use function fwrite;
use function json_encode;
use function rewind;
use function stream_get_contents;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC;
use Bootgly\CLI\MCP;


/**
 * MCP `2025-06-18` removed JSON-RPC batches: once the client's `initialize`
 * agreed that revision or a later one, a batch line is answered Invalid
 * Request (`id: null`, the whole batch) and none of its requests runs; a
 * single request still answers. A `2025-03-26` session keeps its batches.
 */
return new Test(
   description: 'CLI\MCP: a batch is refused on a 2025-06-18+ session, answered on a 2025-03-26 one',
   test: function () {
      // !
      $Calls = new class {
         public int $count = 0;
      };
      $Server = new RPC\MCP(
         name: 'Stdio',
         version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
         Caller: static function (string $name, array $arguments, mixed $context) use ($Calls): array {
            $Calls->count++;

            return ['content' => [['type' => 'text', 'text' => 'ok']]];
         }
      );
      $Serve = static function (string $revision, string $method = 'initialize') use ($Server): string {
         $Input = fopen('php://memory', 'w+');
         $Output = fopen('php://memory', 'w+');
         $Error = fopen('php://memory', 'w+');
         fwrite($Input,
            "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"{$method}\",\"params\":{\"protocolVersion\":\"{$revision}\"}}\n"
            . "[{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{}}},"
            . "{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{}}}]\n"
            . "{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{}}}\n"
         );
         rewind($Input);
         (new MCP($Server, input: $Input, output: $Output, error: $Error))->serving();
         rewind($Output);

         return (string) stream_get_contents($Output);
      };
      $refused = '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid Request: this MCP revision does not support JSON-RPC batches"}}';
      $one = static fn (int $id): string => "{\"jsonrpc\":\"2.0\",\"id\":{$id},\"result\":{\"content\":[{\"type\":\"text\",\"text\":\"ok\"}]}}";

      // @@ Revisions that removed batching
      foreach (['2025-06-18', '2025-11-25'] as $revision) {
         $Calls->count = 0;
         $lines = explode("\n", $Serve($revision));
         yield assert(
            assertion: ($lines[1] ?? null) === $refused && ($lines[2] ?? null) === $one(4) && $Calls->count === 1,
            description: "{$revision}: the batch is refused whole and none of it runs; a single request answers — " . json_encode($lines)
         );
      }

      // @ An `initialize` spelled with JSON escapes sets the revision too
      $Calls->count = 0;
      $lines = explode("\n", $Serve('2025-06-18', 'initi\\u0061lize'));
      yield assert(
         assertion: ($lines[1] ?? null) === $refused && $Calls->count === 1,
         description: '2025-06-18 agreed by an escaped "initi\\u0061lize": the batch is refused — ' . json_encode($lines)
      );

      // @ A revision that still has batches
      $Calls->count = 0;
      $lines = explode("\n", $Serve('2025-03-26'));
      yield assert(
         assertion: ($lines[1] ?? null) === "[{$one(2)},{$one(3)}]" && ($lines[2] ?? null) === $one(4) && $Calls->count === 3,
         description: '2025-03-26: the batch is answered — ' . json_encode($lines)
      );
   }
);
