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


use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use function array_column;
use function assert;
use function base64_encode;
use function chmod;
use function count;
use function fclose;
use function file_put_contents;
use function fopen;
use function ftruncate;
use function function_exists;
use function hash;
use function hash_file;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;
use function lstat;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function microtime;
use function mkdir;
use function posix_geteuid;
use function sprintf;
use function str_contains;
use function symlink;
use function time;
use function usleep;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The files a skill serves: no symbolic link is followed, dot entries are
 * left out, a `skill://` URI is matched exactly against the URIs the walk
 * built (never decoded nor normalised), the file opened is confined to its
 * own skill's directory. The walk stops at its 513th entry and 8 levels, a
 * skill past 16 MiB is left out — none of them hashed — and the Authorizer
 * runs before any walk or hash. Digests are streamed, and cached only for
 * files untouched for 2 seconds.
 */
return new Test(
   description: 'RPC\MCP\Skills: files — links, traversal, bounds, streaming digests, cache',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $root = Temporaries::reserve('mcp-skills-files');
      $limits = Temporaries::reserve('mcp-skills-limits');
      $fresh = Temporaries::reserve('mcp-skills-fresh');
      $Skill = static fn (string $name): string => "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
      $Sparse = static function (string $path, int $size): void {
         $handle = fopen($path, 'wb');
         if ($handle !== false) {
            ftruncate($handle, $size);
            fclose($handle);
         }
      };
      $Hashes = new ReflectionProperty(Skills::class, 'hashes');
      $locked = '';

      try {
         // ! The files fixture
         $Helpers['write']($root, [
            'alpha/SKILL.md' => $Skill('alpha'),
            'alpha/notes/a.md' => "A\n",
            'alpha/a b%.md' => "spaced\n",
            'alpha/bad.md' => "not \xff UTF-8",
            'alpha/.hidden.md' => 'hidden',
            'alpha/.dir/x.md' => 'hidden',
            'beta/SKILL.md' => $Skill('beta')
         ]);
         symlink('../beta/SKILL.md', "{$root}/alpha/link.md");
         symlink('.', "{$root}/alpha/loop");
         symlink('alpha', "{$root}/linked");
         $deep = 'deep';
         for ($level = 1; $level <= 9; $level++) {
            $deep .= "/d{$level}";
         }
         $Helpers['write']($root, ['deep/SKILL.md' => $Skill('deep'), "{$deep}/x.md" => 'x']);

         $reports = [];
         $MCP = new MCP(
            name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true,
            Extensions: [new Skills(
               $root,
               directoryRead: true,
               Authorizer: static fn (string $name, mixed $context): bool => $context === 'admin' || $name !== 'beta',
               Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reports): void {
                  $reports[] = $Throwable->getMessage();
               }
            )]
         );
         $unknown = static fn (string $URI): string => json_encode(
            ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => "No skill is served at {$URI}"]],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
         );

         // @ The walk: no link, no dot entry
         $List = json_decode($Call($MCP, 'skills/list', [], 'admin'), true)['result'];
         yield assert(
            assertion: array_column($List['skills'], 'uri') === ['skill://alpha/SKILL.md', 'skill://beta/SKILL.md'],
            description: 'a symlinked skill directory is no skill; one nested past 8 levels is left out'
         );
         yield assert(
            assertion: array_column($List['skills'][0]['resources'], 'uri') === [
               'skill://alpha/SKILL.md', 'skill://alpha/a%20b%25.md', 'skill://alpha/bad.md', 'skill://alpha/notes/a.md'
            ],
            description: 'the manifest leaves out links (file and directory loop) and dot entries; names are percent-encoded'
         );
         $deepReported = false;
         foreach ($reports as $message) {
            $deepReported = $deepReported || (str_contains($message, "'deep'") && str_contains($message, 'deeper than 8'));
         }
         yield assert(
            assertion: $deepReported,
            description: 'the skill nested too deep is reported'
         );
         yield assert(
            assertion: json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/a%20b%25.md'], 'admin'), true)['result']['contents'][0]['text'] === "spaced\n"
               && $Call($MCP, 'resources/read', ['uri' => 'skill://alpha/a b%.md'], 'admin') === $unknown('skill://alpha/a b%.md'),
            description: 'a file reads by its exact URI only — never by a decoded spelling'
         );
         $Bad = json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/bad.md'], 'admin'), true)['result']['contents'][0];
         yield assert(
            assertion: $Bad === ['uri' => 'skill://alpha/bad.md', 'mimeType' => 'text/markdown', 'blob' => base64_encode("not \xff UTF-8")],
            description: 'a .md whose bytes are not UTF-8 is read as a blob'
         );

         // @ Traversal and every spelling a walk never built
         $traversals = [
            'skill://alpha/../beta/SKILL.md', 'skill://alpha/%2e%2e/beta/SKILL.md', 'skill://alpha/%2E%2E/beta/SKILL.md',
            'skill://alpha/notes/../SKILL.md', 'skill://alpha/./SKILL.md', 'skill://alpha//SKILL.md',
            "skill://alpha/SKILL.md\0", 'skill://alpha/notes%2Fa.md', 'skill://ALPHA/SKILL.md',
            'skill://alpha/link.md', 'skill://alpha/loop/SKILL.md', 'skill://alpha/.hidden.md', 'skill://alpha/.dir/x.md',
            'skill://linked/SKILL.md', 'skill://../alpha/SKILL.md', 'skill:///etc/passwd', 'skill://deep/SKILL.md'
         ];
         foreach ($traversals as $URI) {
            $shown = json_encode($URI, JSON_UNESCAPED_SLASHES);
            yield assert(
               assertion: $Call($MCP, 'resources/read', ['uri' => $URI], 'guest') === $unknown($URI),
               description: "resources/read refuses {$shown} as unknown"
            );
         }

         // @ The confinement: the jail is the skill's own directory
         $Open = new ReflectionMethod(Skills::class, 'open');
         $Skills = new Skills($root);
         $base = "{$root}/alpha";
         $Escaped = $Open->invoke($Skills, [
            'base' => $base, 'files' => ['../beta/SKILL.md' => lstat("{$root}/beta/SKILL.md")], 'directories' => ['' => true]
         ], '../beta/SKILL.md');
         $Own = $Open->invoke($Skills, [
            'base' => $base, 'files' => ['SKILL.md' => lstat("{$base}/SKILL.md")], 'directories' => ['' => true]
         ], 'SKILL.md');
         yield assert(
            assertion: $Escaped === null && is_array($Own),
            description: 'a path out of the skill directory is refused even inside the root; its own file opens'
         );
         if (is_array($Own)) {
            fclose($Own[0]);
         }

         // @ The bounds, the Authorizer first, nothing hashed past them
         $files = ['max-count/SKILL.md' => $Skill('max-count'), 'big-count/SKILL.md' => $Skill('big-count')];
         for ($index = 1; $index <= 600; $index++) {
            $file = sprintf('f%03d.txt', $index);
            if ($index <= 511) {
               $files["max-count/{$file}"] = 'x';
            }
            $files["big-count/{$file}"] = 'x';
         }
         $files['oversized/SKILL.md'] = $Skill('oversized');
         $files['near-limit/SKILL.md'] = $Skill('near-limit');
         $Helpers['write']($limits, $files);
         $Sparse("{$limits}/oversized/a.bin", 9 * 1_048_576);
         $Sparse("{$limits}/oversized/b.bin", 9 * 1_048_576);
         $Sparse("{$limits}/near-limit/large.bin", 16_777_216 - 4096);

         $Denying = new Skills($limits, Authorizer: static fn (string $name, mixed $context): bool => false);
         $Denied = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Denying]);
         $Call($Denied, 'skills/list');
         $Call($Denied, 'skills/get', ['uri' => 'skill://max-count/SKILL.md']);
         $Call($Denied, 'resources/read', ['uri' => 'skill://max-count/f001.txt']);
         yield assert(
            assertion: $Hashes->getValue($Denying) === 0,
            description: 'a skill the Authorizer denies is never hashed'
         );

         $limitReports = [];
         $Bounded = new Skills($limits, Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$limitReports): void {
            $limitReports[] = $Throwable->getMessage();
         });
         $Server = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Bounded]);
         $Listed = json_decode($Call($Server, 'skills/list'), true)['result']['skills'];
         $counts = [];
         foreach ($Listed as $Entry) {
            $counts[$Entry['frontmatter']['name']] = count($Entry['resources']);
         }
         yield assert(
            assertion: $counts === ['max-count' => 512, 'near-limit' => 2],
            description: 'a skill of exactly 512 entries is served; 600 entries or 18 MiB is left out'
         );
         yield assert(
            assertion: $Hashes->getValue($Bounded) === 514,
            description: 'the skills past a bound were never hashed (514 = the served files only)'
         );
         $joined = implode("\n", $limitReports);
         yield assert(
            assertion: str_contains($joined, "'big-count' is left out: more than 512 entries")
               && str_contains($joined, "'oversized' is left out: more than 16 MiB"),
            description: 'both are reported with their bound'
         );

         // @ A near-16 MiB file is hashed streaming, under a small peak
         $Streamed = new Skills($limits);
         $Streaming = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Streamed]);
         memory_reset_peak_usage();
         $before = memory_get_usage();
         $Near = json_decode($Call($Streaming, 'skills/get', ['uri' => 'skill://near-limit/SKILL.md']), true)['result']['skill'];
         $peak = memory_get_peak_usage() - $before;
         $Large = $Near['resources'][1] ?? [];
         $hex = hash_file('sha256', "{$limits}/near-limit/large.bin");
         yield assert(
            assertion: ($Large['digest'] ?? '') === "sha256:{$hex}" && ($Large['size'] ?? 0) === 16_777_216 - 4096,
            description: 'the near-16 MiB file digest equals hash_file()'
         );
         yield assert(
            assertion: $peak < 4 * 1_048_576,
            description: "it was hashed streaming: the peak grew by less than 4 MiB ({$peak} bytes)"
         );

         // @ The digest cache: a same-size rewrite within the same second is re-hashed
         mkdir("{$fresh}/fresh", 0o755, true);
         file_put_contents("{$fresh}/fresh/SKILL.md", $Skill('fresh'));
         $Cached = new Skills($fresh);
         $Cache = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Cached]);
         $Digest = static function () use ($Call, $Cache): string {
            $Resources = json_decode($Call($Cache, 'skills/get', ['uri' => 'skill://fresh/SKILL.md']), true)['result']['skill']['resources'];

            return $Resources[1]['digest'] ?? '';
         };
         $same = false;
         $first = '';
         $second = '';
         for ($attempt = 0; $attempt < 5 && $same === false; $attempt++) {
            while (microtime(true) - time() > 0.4) {
               usleep(20_000);
            }
            $start = time();
            file_put_contents("{$fresh}/fresh/f.txt", 'AAAA');
            $first = $Digest();
            file_put_contents("{$fresh}/fresh/f.txt", 'BBBB');
            $second = $Digest();
            $same = time() === $start;
         }
         $A = hash('sha256', 'AAAA');
         $B = hash('sha256', 'BBBB');
         yield assert(
            assertion: $same && $first === "sha256:{$A}" && $second === "sha256:{$B}",
            description: 'a same-size rewrite in the same second is re-hashed, never a stale digest'
         );
         usleep(2_200_000);
         $Digest();
         $counted = $Hashes->getValue($Cached);
         $Digest();
         yield assert(
            assertion: $Hashes->getValue($Cached) === $counted,
            description: 'a file untouched for 2 seconds is served from the digest cache'
         );

         // @ A file that cannot be read leaves its skill out (as root every
         //   file reads: 1.26 proves the same refusal with a FIFO)
         if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $Helpers['write']($fresh, ['locked/SKILL.md' => $Skill('locked'), 'locked/secret.md' => 'secret']);
            $locked = "{$fresh}/locked/secret.md";
            chmod($locked, 0o000);
            yield assert(
               assertion: str_contains($Call($Cache, 'skills/get', ['uri' => 'skill://locked/SKILL.md']), 'No skill is served at skill://locked/SKILL.md'),
               description: 'a skill with an unreadable file is left out — the manifest holds only what a read serves'
            );
         }
      }
      finally {
         if ($locked !== '') {
            chmod($locked, 0o644);
         }
         $Helpers['remove']($root);
         $Helpers['remove']($limits);
         $Helpers['remove']($fresh);
      }
   }
);
