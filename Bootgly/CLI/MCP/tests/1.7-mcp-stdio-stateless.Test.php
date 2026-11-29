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
use function fopen;
use function fwrite;
use function rewind;
use function stream_get_contents;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC;
use Bootgly\CLI\MCP;


/**
 * Over stdio the stateless revision needs nothing of the transport: each
 * line is one request. With the core's switch on, a dual-era client's
 * `server/discover` probe is answered and a stateless `tools/call` follows
 * with no `initialize`; a session client on the same process keeps its
 * flow. With the switch off, the probe is Method not found — the client
 * falls back to `initialize`.
 */
return new Test(
   description: 'CLI\MCP: the stateless revision over stdio — the probe on and off',
   test: function () {
      // !
      $Build = static fn (bool $stateless): RPC\MCP => new RPC\MCP(
         name: 'Stdio',
         version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
         Caller: static fn (string $name, array $arguments, mixed $context): array => [
            'content' => [['type' => 'text', 'text' => "{$name}:{$context}"]]
         ],
         stateless: $stateless
      );
      $Serve = static function (RPC\MCP $Server, string $input): array {
         $Input = fopen('php://memory', 'w+');
         $Output = fopen('php://memory', 'w+');
         $Error = fopen('php://memory', 'w+');
         fwrite($Input, $input);
         rewind($Input);
         $status = (new MCP($Server, context: 'alice', input: $Input, output: $Output, error: $Error))->serving();
         rewind($Output);

         return [$status, (string) stream_get_contents($Output)];
      };
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
      $server = '"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Stdio","version":"1"}}';

      // @ Switch on: probe, call, then a session client on the same process
      [$status, $stdout] = $Serve($Build(true),
         "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"server/discover\",\"params\":{{$meta}}}\n"
         . "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{},{$meta}}}\n"
         . "{\"jsonrpc\":\"2.0\",\"method\":\"notifications/cancelled\",\"params\":{\"requestId\":2,{$meta}}}\n"
         . "{\"jsonrpc\":\"2.0\",\"id\":3,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"2025-11-25\"}}\n"
         . "{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"tools/call\",\"params\":{\"name\":\"echo\",\"arguments\":{}}}\n"
      );
      yield assert(
         assertion: $status === 0,
         description: 'on: end of input returns 0'
      );
      yield assert(
         assertion: $stdout === "{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"resultType\":\"complete\",\"supportedVersions\":[\"2026-07-28\"],\"capabilities\":{\"tools\":{\"listChanged\":false}},\"ttlMs\":0,\"cacheScope\":\"private\",{$server}}}\n"
            . "{\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{\"resultType\":\"complete\",\"content\":[{\"type\":\"text\",\"text\":\"echo:alice\"}],{$server}}}\n"
            . "{\"jsonrpc\":\"2.0\",\"id\":3,\"result\":{\"protocolVersion\":\"2025-11-25\",\"capabilities\":{\"tools\":{\"listChanged\":false}},\"serverInfo\":{\"name\":\"Stdio\",\"version\":\"1\"}}}\n"
            . "{\"jsonrpc\":\"2.0\",\"id\":4,\"result\":{\"content\":[{\"type\":\"text\",\"text\":\"echo:alice\"}]}}\n",
         description: "on: the probe and a stateless call answer, the cancellation gets no line, a session client keeps its flow: {$stdout}"
      );

      // @ Switch off: the probe is Method not found
      [$status, $stdout] = $Serve($Build(false),
         "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"server/discover\",\"params\":{{$meta}}}\n"
      );
      yield assert(
         assertion: $status === 0 && $stdout === "{\"jsonrpc\":\"2.0\",\"id\":1,\"error\":{\"code\":-32601,\"message\":\"Method not found\"}}\n",
         description: "off: the probe is Method not found, so the client falls back to initialize: {$stdout}"
      );
   }
);
