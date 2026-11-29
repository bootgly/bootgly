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


use function array_column;
use function assert;
use function base64_encode;
use function count;
use function explode;
use function file_put_contents;
use function fopen;
use function fwrite;
use function hash;
use function implode;
use function json_decode;
use function json_encode;
use function mkdir;
use function rewind;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use function strlen;
use function trim;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC;
use Bootgly\API\RPC\MCP\Skills;
use Bootgly\CLI\MCP;


/**
 * Agent Skills over stdio: the same `Skills` extension a Web server mounts
 * serves a local agent line by line — discovered, listed, fetched and read
 * with no `initialize`, scoped by the transport's context (the Authorizer
 * sees `context:`), a binary file sent as a base64 blob. A session client on
 * the same process sees no extension.
 */
return new Test(
   description: 'CLI\MCP: Agent Skills served over stdio',
   test: function () {
      // !
      $root = Temporaries::reserve('mcp-stdio-skills');
      $markdown = "---\nname: demo\ndescription: A demo skill.\n---\n# Demo\n";
      $binary = "\x00\xFF\x01binary";
      mkdir("{$root}/demo/assets", 0o755, true);
      mkdir("{$root}/secret", 0o755, true);
      file_put_contents("{$root}/demo/SKILL.md", $markdown);
      file_put_contents("{$root}/demo/assets/logo.bin", $binary);
      file_put_contents("{$root}/secret/SKILL.md", "---\nname: secret\ndescription: Only for bob.\n---\n");

      try {
         $Serve = static function (string $context, string ...$lines) use ($root): array {
            $Server = new RPC\MCP(
               name: 'Stdio',
               version: '1',
               Lister: static fn (mixed $context): array => [],
               Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
               stateless: true,
               Extensions: [new Skills($root, Authorizer: static fn (string $name, mixed $context): bool => $name !== 'secret' || $context === 'bob')]
            );
            $Input = fopen('php://memory', 'w+');
            $Output = fopen('php://memory', 'w+');
            $Error = fopen('php://memory', 'w+');
            $text = implode("\n", $lines);
            fwrite($Input, "{$text}\n");
            rewind($Input);
            $status = (new MCP($Server, context: $context, input: $Input, output: $Output, error: $Error))->serving();
            rewind($Output);
            $Answers = [];
            foreach (explode("\n", trim((string) stream_get_contents($Output))) as $line) {
               $Answers[] = json_decode($line, true);
            }

            return [$status, $Answers];
         };
         $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
         $Line = static fn (int $id, string $method, string $params = ''): string
            => "{\"jsonrpc\":\"2.0\",\"id\":{$id},\"method\":\"{$method}\",\"params\":{{$params}{$meta}}}";

         // @ Discover, list, get, read text and blob — as alice
         [$status, $Answers] = $Serve('alice',
            $Line(1, 'server/discover'),
            $Line(2, 'skills/list'),
            $Line(3, 'skills/get', '"uri":"skill://demo/SKILL.md",'),
            $Line(4, 'resources/read', '"uri":"skill://demo/SKILL.md",'),
            $Line(5, 'resources/read', '"uri":"skill://demo/assets/logo.bin",'),
            $Line(6, 'skills/get', '"uri":"skill://secret/SKILL.md",'),
            '{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}',
            '{"jsonrpc":"2.0","id":8,"method":"skills/list","params":{}}'
         );
         yield assert(
            assertion: $status === 0 && count($Answers) === 8,
            description: 'end of input returns 0, one line per request'
         );
         yield assert(
            assertion: ($Answers[0]['result']['capabilities']['extensions'] ?? null) === ['io.modelcontextprotocol/skills' => ['directoryRead' => false]]
               && isset($Answers[0]['result']['capabilities']['resources']),
            description: 'server/discover advertises the Skills extension and the resources capability'
         );
         $Entry = $Answers[1]['result']['skills'][0] ?? [];
         $markdownDigest = hash('sha256', $markdown);
         $binaryDigest = hash('sha256', $binary);
         yield assert(
            assertion: array_column($Answers[1]['result']['skills'] ?? [], 'uri') === ['skill://demo/SKILL.md']
               && $Entry['resources'] === [
                  ['uri' => 'skill://demo/SKILL.md', 'digest' => "sha256:{$markdownDigest}", 'size' => strlen($markdown)],
                  ['uri' => 'skill://demo/assets/logo.bin', 'digest' => "sha256:{$binaryDigest}", 'size' => strlen($binary)]
               ],
            description: 'skills/list hides the skill the context may not see; the manifest carries digests and sizes'
         );
         yield assert(
            assertion: ($Answers[2]['result']['skill']['uri'] ?? null) === 'skill://demo/SKILL.md'
               && ($Answers[3]['result']['contents'][0]['text'] ?? null) === $markdown
               && ($Answers[4]['result']['contents'][0]['blob'] ?? null) === base64_encode($binary),
            description: 'skills/get answers the entry; resources/read sends the Markdown as text and the binary as a blob'
         );
         yield assert(
            assertion: ($Answers[5]['error'] ?? null) === ['code' => -32602, 'message' => 'No skill is served at skill://secret/SKILL.md'],
            description: 'a skill the context may not see answers as an unknown one'
         );
         yield assert(
            assertion: isset($Answers[6]['result']['capabilities']['resources']) === false
               && str_contains((string) json_encode($Answers[6]), 'extensions') === false
               && ($Answers[7]['error']['code'] ?? null) === -32601,
            description: 'a session client: no extension in initialize, skills/list is Method not found'
         );

         // @ As bob, the secret skill is listed
         [, $Answers] = $Serve('bob', $Line(1, 'skills/list'));
         yield assert(
            assertion: array_column($Answers[0]['result']['skills'] ?? [], 'uri') === ['skill://demo/SKILL.md', 'skill://secret/SKILL.md'],
            description: 'another context sees the skills its Authorizer allows'
         );
      }
      finally {
         @unlink("{$root}/demo/assets/logo.bin");
         @unlink("{$root}/demo/SKILL.md");
         @unlink("{$root}/secret/SKILL.md");
         @rmdir("{$root}/demo/assets");
         @rmdir("{$root}/demo");
         @rmdir("{$root}/secret");
         @rmdir($root);
      }
   }
);
