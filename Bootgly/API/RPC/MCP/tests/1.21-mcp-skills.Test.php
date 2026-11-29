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
use function array_map;
use function array_unique;
use function assert;
use function base64_decode;
use function base64_encode;
use function count;
use function filesize;
use function hash;
use function hash_file;
use function in_array;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_contains;
use InvalidArgumentException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP;


/**
 * The Skills helper over a root directory: `skills/list` (paged, opaque
 * cursor), `skills/get`, `resources/read` of `skill://` files and
 * `resources/directory/read` when `directoryRead` is on. The manifest holds
 * every file a read serves — SKILL.md included — with digests equal to the
 * file's SHA-256; a skill the Authorizer denies answers exactly as one that
 * does not exist, on every path, and never reaches the application Reader.
 */
return new Test(
   description: 'RPC\MCP\Skills: list, get, read, directory read, Authorizer, paging',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $root = Temporaries::reserve('mcp-skills-list');
      $pages = Temporaries::reserve('mcp-skills-pages');

      try {
         $Helpers['write']($root, [
            'alpha/SKILL.md' => "---\nname: alpha\ndescription: The first skill.\n---\n# Alpha\n",
            'alpha/notes/guide.md' => "# Guide\n",
            'alpha/data.bin' => "\xff\xfe\x00binary",
            'alpha/nested/SKILL.md' => "---\nname: nested\ndescription: Only a supporting file.\n---\n",
            'alpha/.secret' => 'hidden',
            'alpha/.git/config' => 'hidden',
            'beta/SKILL.md' => "---\nname: beta\ndescription: The second skill.\n---\n",
            'broken/README.md' => 'no SKILL.md here',
            'Bad_Name/SKILL.md' => "---\nname: Bad_Name\ndescription: Not a skill name.\n---\n"
         ]);
         $files = [];
         for ($index = 1; $index <= 55; $index++) {
            $name = sprintf('s%02d', $index);
            $files["{$name}/SKILL.md"] = "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
            $files["alpha-pages/f{$name}.txt"] = $name;
         }
         $files['alpha-pages/SKILL.md'] = "---\nname: alpha-pages\ndescription: Many files.\n---\n";
         $Helpers['write']($pages, $files);
         $Call = $Helpers['call'];

         $reported = [];
         $authorized = [];
         $read = [];
         $Skills = new Skills(
            root: $root,
            directoryRead: true,
            TTL: 60000,
            Authorizer: static function (string $name, mixed $context) use (&$authorized): bool {
               $authorized[] = [$name, $context];

               return $context === 'admin' || $name !== 'beta';
            },
            Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reported): void {
               $reported[] = $Throwable->getMessage();
            }
         );
         $MCP = new MCP(
            name: 'Tester', version: '1',
            Lister: static fn (mixed $context): array => [],
            Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
            Resources: static fn (mixed $context): array => [],
            Reader: static function (string $URI, mixed $context) use (&$read): array {
               $read[] = $URI;

               return [];
            },
            stateless: true,
            Extensions: [$Skills]
         );

         // @ The construction
         yield assert(
            assertion: $Skills->key === 'io.modelcontextprotocol/skills' && $Skills->legacy === false
               && $Skills->settings === ['directoryRead' => true] && $Skills->prefixes === ['skill://']
               && $Skills->TTL === 60000 && $Skills->scope === 'private' && $Skills->directoryRead === true,
            description: 'Skills is the stateless-only skills extension, owning skill://'
         );
         $Refused = static function (callable $Build): bool {
            try {
               $Build();
            }
            catch (InvalidArgumentException) {
               return true;
            }

            return false;
         };
         yield assert(
            assertion: $Refused(static fn (): Skills => new Skills("{$root}/missing"))
               && $Refused(static fn (): Skills => new Skills("{$root}/alpha/SKILL.md"))
               && $Refused(static fn (): Skills => new Skills($root, scope: 'public', Authorizer: static fn (): bool => true))
               && $Refused(static fn (): Skills => new Skills($root, TTL: -1))
               && $Skills instanceof Extension,
            description: 'a root that is no directory, an Authorizer with the public scope and a negative TTL are refused'
         );
         yield assert(
            assertion: $Refused(static fn (): MCP => new MCP(
               name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [],
               Extensions: [$Skills, new Extension('com.example/dir', Methods: ['resources/directory/read' => static fn (): array => []])]
            ))
               && $Refused(static fn (): MCP => new MCP(
                  name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [],
                  Extensions: [new Extension('com.example/dir', Methods: ['resources/directory/read' => static fn (): array => []]), $Skills]
               ))
               && $Refused(static fn (): MCP => new MCP(
                  name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [],
                  Extensions: [$Skills, new Skills($root)]
               )),
            description: 'Skills goes through the same validation: a second resources/directory/read (either order), a second skills key'
         );
         yield assert(
            assertion: str_contains($Call($MCP, 'server/discover'), '"extensions":{"io.modelcontextprotocol/skills":{"directoryRead":true}}')
               && str_contains($Call($MCP, 'server/discover'), '"resources":{"listChanged":false,"subscribe":false}')
               && str_contains((string) $MCP->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}'), 'skills') === false,
            description: 'advertised by server/discover with the resources capability; never by initialize'
         );

         // @ skills/list
         $List = json_decode($Call($MCP, 'skills/list', [], 'admin'), true)['result'];
         yield assert(
            assertion: array_column($List['skills'], 'uri') === ['skill://alpha/SKILL.md', 'skill://beta/SKILL.md']
               && $List['resultType'] === 'complete' && $List['ttlMs'] === 60000 && $List['cacheScope'] === 'private'
               && isset($List['nextCursor']) === false,
            description: 'skills/list: the skills by name — not a bad name, not one without SKILL.md — with the cache hints'
         );
         $Alpha = $List['skills'][0];
         yield assert(
            assertion: $Alpha['frontmatter'] === ['name' => 'alpha', 'description' => 'The first skill.'],
            description: 'the frontmatter as written'
         );
         $expected = [];
         foreach (['SKILL.md', 'data.bin', 'nested/SKILL.md', 'notes/guide.md'] as $relative) {
            $hex = hash_file('sha256', "{$root}/alpha/{$relative}");
            $expected[] = [
               'uri' => "skill://alpha/{$relative}",
               'digest' => "sha256:{$hex}",
               'size' => filesize("{$root}/alpha/{$relative}")
            ];
         }
         yield assert(
            assertion: $Alpha['resources'] === $expected,
            description: 'the manifest: every regular file but dot entries, SKILL.md included, digests equal to hash_file()'
         );
         $readable = true;
         foreach ($Alpha['resources'] as $Resource) {
            $Content = json_decode($Call($MCP, 'resources/read', ['uri' => $Resource['uri']], 'admin'), true)['result']['contents'][0] ?? [];
            $bytes = isset($Content['blob']) ? base64_decode($Content['blob']) : ($Content['text'] ?? null);
            $hex = $bytes === null ? '' : hash('sha256', $bytes);
            $readable = $readable && $bytes !== null && "sha256:{$hex}" === $Resource['digest'];
         }
         yield assert(
            assertion: $readable,
            description: 'every manifest entry is readable, its bytes hashing to its digest'
         );
         $Data = json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/data.bin'], 'admin'), true)['result'];
         $Guide = json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/notes/guide.md'], 'admin'), true)['result'];
         yield assert(
            assertion: $Data['contents'] === [['uri' => 'skill://alpha/data.bin', 'mimeType' => 'application/octet-stream', 'blob' => base64_encode("\xff\xfe\x00binary")]]
               && $Guide['contents'] === [['uri' => 'skill://alpha/notes/guide.md', 'mimeType' => 'text/markdown', 'text' => "# Guide\n"]]
               && $Guide['ttlMs'] === 60000 && $Guide['cacheScope'] === 'private',
            description: 'resources/read: UTF-8 as text, anything else as a base64 blob, with the Skills cache hints'
         );
         yield assert(
            assertion: count($reported) === 1 && str_contains($reported[0], "'broken'") && str_contains($reported[0], 'SKILL.md'),
            description: 'the skill without SKILL.md is reported once'
         );
         $Call($MCP, 'skills/list', [], 'admin');
         yield assert(
            assertion: count($reported) === 1,
            description: 'the same defect is not reported again'
         );

         // @ skills/get
         $Get = json_decode($Call($MCP, 'skills/get', ['uri' => 'skill://alpha/SKILL.md'], 'admin'), true)['result'];
         yield assert(
            assertion: $Get === ['resultType' => 'complete', 'skill' => $Alpha, 'ttlMs' => 60000, 'cacheScope' => 'private', '_meta' => $Get['_meta']],
            description: 'skills/get answers the same entry as the list'
         );
         $unknown = static fn (string $URI): string => "{\"jsonrpc\":\"2.0\",\"id\":1,\"error\":{\"code\":-32602,\"message\":\"No skill is served at {$URI}\"}}";
         foreach (['skill://alpha/nested/SKILL.md', 'skill://alpha/notes/guide.md', 'skill://alpha', 'skill://gamma/SKILL.md', 'skill://broken/SKILL.md', 'other://alpha/SKILL.md'] as $URI) {
            yield assert(
               assertion: $Call($MCP, 'skills/get', ['uri' => $URI], 'admin') === $unknown($URI),
               description: "skills/get {$URI}: no skill is served there"
            );
         }

         // @ The helper's own code for an unknown skill, without the core's mapping
         $Code = static function (callable $Run): null|int {
            try {
               $Run();
            }
            catch (Fault $Fault) {
               return $Fault->getCode();
            }

            return null;
         };
         $Reader = $Skills->Reader;
         yield assert(
            assertion: $Code(static fn (): mixed => $Skills->Methods['skills/get'](['uri' => 'skill://gamma/SKILL.md'], 'admin')) === -32602
               && $Code(static fn (): mixed => $Skills->Methods['resources/directory/read'](['uri' => 'skill://gamma'], 'admin')) === -32602
               && $Reader !== null && $Code(static fn (): mixed => $Reader('skill://gamma/SKILL.md', 'admin')) === -32602,
            description: 'an unknown skill is -32602 at the helper itself (never -32002) — get, directory read and the Reader'
         );

         // @ Denied answers exactly as unknown, on every path
         $Guest = json_decode($Call($MCP, 'skills/list', [], 'guest'), true)['result'];
         yield assert(
            assertion: $Guest['skills'] === [$Alpha],
            description: 'skills/list: a denied skill is simply absent'
         );
         $paths = [
            ['skills/get', 'skill://beta/SKILL.md', 'skill://gamma/SKILL.md'],
            ['resources/read', 'skill://beta/SKILL.md', 'skill://gamma/SKILL.md'],
            ['resources/directory/read', 'skill://beta', 'skill://gamma']
         ];
         foreach ($paths as [$method, $denied, $missing]) {
            yield assert(
               assertion: $Call($MCP, $method, ['uri' => $denied], 'guest') === $unknown($denied)
                  && $Call($MCP, $method, ['uri' => $missing], 'guest') === $unknown($missing),
               description: "{$method}: a denied skill and a missing one answer alike"
            );
         }
         yield assert(
            assertion: $read === [],
            description: 'no skill:// URI — served, denied or unknown — ever reached the application Reader'
         );
         yield assert(
            assertion: str_contains($Call($MCP, 'resources/read', ['uri' => 'skill://beta/SKILL.md'], 'admin'), '"text":"---\nname: beta'),
            description: 'the same file reads for a caller the Authorizer lets in'
         );
         yield assert(
            assertion: in_array(['beta', 'guest'], $authorized, true),
            description: 'the Authorizer gets the skill name and the call context'
         );

         // @ resources/directory/read
         $Root = json_decode($Call($MCP, 'resources/directory/read', ['uri' => 'skill://alpha'], 'admin'), true)['result'];
         yield assert(
            assertion: $Root['resources'] === [
               ['uri' => 'skill://alpha/SKILL.md', 'name' => 'SKILL.md', 'mimeType' => 'text/markdown'],
               ['uri' => 'skill://alpha/data.bin', 'name' => 'data.bin', 'mimeType' => 'application/octet-stream'],
               ['uri' => 'skill://alpha/nested', 'name' => 'nested', 'mimeType' => 'inode/directory'],
               ['uri' => 'skill://alpha/notes', 'name' => 'notes', 'mimeType' => 'inode/directory']
            ] && $Root['resultType'] === 'complete' && $Root['ttlMs'] === 60000 && $Root['cacheScope'] === 'private'
               && isset($Root['nextCursor']) === false,
            description: 'resources/directory/read: one level, subdirectories as inode/directory, the cache hints'
         );
         yield assert(
            assertion: json_decode($Call($MCP, 'resources/directory/read', ['uri' => 'skill://alpha/notes'], 'admin'), true)['result']['resources']
               === [['uri' => 'skill://alpha/notes/guide.md', 'name' => 'guide.md', 'mimeType' => 'text/markdown']],
            description: 'a subdirectory URI has no trailing slash'
         );
         yield assert(
            assertion: $Call($MCP, 'resources/directory/read', ['uri' => 'skill://alpha/SKILL.md'], 'admin')
               === '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"skill://alpha/SKILL.md is not a directory resource"}}'
               && $Call($MCP, 'resources/directory/read', ['uri' => 'skill://alpha/'], 'admin') === $unknown('skill://alpha/')
               && $Call($MCP, 'resources/directory/read', ['uri' => 'skill://alpha/.git'], 'admin') === $unknown('skill://alpha/.git'),
            description: 'a file is not a directory resource; a trailing slash or a dot directory is not served'
         );
         $Off = new MCP(
            name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [],
            stateless: true, Extensions: [new Skills($root)]
         );
         yield assert(
            assertion: $Call($Off, 'resources/directory/read', ['uri' => 'skill://alpha']) === '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}'
               && str_contains($Call($Off, 'server/discover'), '"io.modelcontextprotocol/skills":{"directoryRead":false}')
               && str_contains($Call($Off, 'resources/list'), '"resources":[]'),
            description: 'directoryRead off: the method is unknown, the setting says so; resources/list answers on a Skills-only server'
         );

         // @ Paging
         $Paged = new MCP(
            name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [],
            stateless: true, Extensions: [new Skills($pages, directoryRead: true)]
         );
         $First = json_decode($Call($Paged, 'skills/list'), true)['result'];
         $Second = json_decode($Call($Paged, 'skills/list', ['cursor' => $First['nextCursor'] ?? '']), true)['result'];
         $names = array_map(static fn (array $Skill): string => $Skill['frontmatter']['name'], [...$First['skills'], ...$Second['skills']]);
         yield assert(
            assertion: count($First['skills']) === 50 && isset($First['nextCursor'])
               && count($Second['skills']) === 6 && isset($Second['nextCursor']) === false
               && $names[0] === 'alpha-pages' && $names[55] === 's55' && count(array_unique($names)) === 56,
            description: 'skills/list pages by 50 with an opaque nextCursor, no skill twice or lost'
         );
         foreach (['', 'nope', base64_encode('v2:s10'), 'djE6Li4vZXRj', '!!!!', 12] as $cursor) {
            $shown = json_encode($cursor);
            yield assert(
               assertion: $Call($Paged, 'skills/list', ['cursor' => $cursor]) === '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Invalid params: cursor"}}',
               description: "a cursor this server did not give is refused: {$shown}"
            );
         }
         $Directory = json_decode($Call($Paged, 'resources/directory/read', ['uri' => 'skill://alpha-pages']), true)['result'];
         $Rest = json_decode($Call($Paged, 'resources/directory/read', ['uri' => 'skill://alpha-pages', 'cursor' => $Directory['nextCursor'] ?? '']), true)['result'];
         yield assert(
            assertion: count($Directory['resources']) === 50 && count($Rest['resources']) === 6 && isset($Rest['nextCursor']) === false,
            description: 'resources/directory/read pages its entries the same way'
         );
      }
      finally {
         $Helpers['remove']($root);
         $Helpers['remove']($pages);
      }
   }
);
