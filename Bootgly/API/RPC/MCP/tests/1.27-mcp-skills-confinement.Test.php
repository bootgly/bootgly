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
use function assert;
use function clearstatcache;
use function fclose;
use function hash;
use function implode;
use function ini_get;
use function is_array;
use function json_decode;
use function json_encode;
use function lstat;
use function realpath;
use function realpath_cache_get;
use function str_contains;
use ReflectionMethod;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The confinement of a skill's files never trusts a path resolved twice: a
 * directory swapped for a link between the walk's `lstat` of it and its
 * entry into it leaves the skill out — pinned by a `file://` wrapper that
 * makes the swap right after that very `lstat`, from another process, with no
 * timing involved — and `open()` refuses a walked file whose path PHP's
 * realpath cache resolves out of the skill (primed while its directory was a
 * link, from another process), the directory long restored on disk.
 */
return new Test(
   description: 'RPC\MCP\Skills: confinement — a directory swapped mid-walk, a realpath cache resolving out of the skill',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $Swap = $Helpers['swap'];
      $Restore = $Helpers['restore'];
      $root = Temporaries::reserve('mcp-skills-confinement');
      $outside = Temporaries::reserve('mcp-skills-outside');
      $real = (string) realpath($root);
      $Skill = static fn (string $name): string => "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
      $secret = "SECRET-OUTSIDE-THE-ROOT\n";
      // ! One call made while `$directory` is swapped for a link to `$target`
      //   right after the walk's lstat of it (the lstat that records it), so
      //   before the walk enters it: the answer, and the swap's own report
      //   ('swapped' once it was made)
      $Race = static function (MCP $MCP, string $method, array $params, string $directory, string $target) use ($Call, $Swap, $Restore, $Helpers): array {
         $swapped = '';
         try {
            $answer = $Helpers['hook'](
               static function (string $event, string $path) use ($directory, $target, $Swap, &$swapped): void {
                  if ($event === 'lstatted' && $path === $directory && $swapped === '') {
                     $swapped = $Swap($directory, $target);
                  }
               },
               static fn (): string => $Call($MCP, $method, $params)
            );
         }
         finally {
            $Restore($directory);
         }

         return [$answer, $swapped];
      };

      try {
         // ! Two skills with a subdirectory and one without; outside the root,
         //   a secret — and a skill-shaped directory, served from nowhere
         $Helpers['write']($root, [
            'alpha/SKILL.md' => $Skill('alpha'),
            'alpha/sub/a.txt' => "inside\n",
            'beta/SKILL.md' => $Skill('beta'),
            'beta/sub/a.txt' => "inside\n",
            'gamma/SKILL.md' => $Skill('gamma')
         ]);
         $Helpers['write']($outside, [
            'secret.txt' => $secret,
            'a.txt' => $secret,
            'skill/SKILL.md' => $Skill('gamma'),
            'skill/secret.txt' => $secret
         ]);
         $away = (string) realpath($outside);
         $reports = [];
         $Skills = new Skills($root, Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reports): void {
            $reports[] = $Throwable->getMessage();
         });
         $MCP = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Skills]);
         $unknown = static fn (string $URI): string => json_encode(
            ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => "No skill is served at {$URI}"]],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
         );

         // @ An ordinary read and a miss first: every class of the calls
         //   below loaded
         $Inside = json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/sub/a.txt']), true);
         $Call($MCP, 'resources/read', ['uri' => 'skill://alpha/nope']);
         yield assert(
            assertion: ($Inside['result']['contents'][0]['text'] ?? null) === "inside\n",
            description: 'a file of a subdirectory reads while nothing is swapped'
         );

         // @ The walk: alpha/sub swapped for a link out of the root right
         //   after the walk's lstat of it, before the walk enters it
         [$listed, $first] = $Race($MCP, 'skills/get', ['uri' => 'skill://alpha/SKILL.md'], "{$real}/alpha/sub", $outside);
         [$read, $second] = $Race($MCP, 'resources/read', ['uri' => 'skill://alpha/sub/secret.txt'], "{$real}/alpha/sub", $outside);
         yield assert(
            assertion: $first === 'swapped' && $second === 'swapped',
            description: 'the fixture swapped alpha/sub for a link right after the walk\'s lstat of it'
         );
         yield assert(
            assertion: $listed === $unknown('skill://alpha/SKILL.md') && str_contains($listed, hash('sha256', $secret)) === false,
            description: 'a directory swapped for a link between the walk\'s lstat and its entry leaves the skill out — the outside file is never listed'
         );
         yield assert(
            assertion: $read === $unknown('skill://alpha/sub/secret.txt') && str_contains($read, 'SECRET-OUTSIDE') === false,
            description: 'resources/read through that swap is refused — the outside file is never served'
         );
         yield assert(
            assertion: str_contains(implode("\n", $reports), "the skill 'alpha' is left out: a directory changed while it was walked."),
            description: 'the walk itself refuses the swapped directory, and reports it'
         );

         // @ The skill's own directory swapped the same way
         $reports = [];
         [$own, $third] = $Race($MCP, 'skills/get', ['uri' => 'skill://gamma/SKILL.md'], "{$real}/gamma", "{$outside}/skill");
         yield assert(
            assertion: $third === 'swapped'
               && $own === $unknown('skill://gamma/SKILL.md')
               && str_contains(implode("\n", $reports), "the skill 'gamma' is left out: a directory changed while it was walked."),
            description: 'a skill directory swapped for a link between its lstat and the walk\'s entry is left out, and reported'
         );
         $Again = json_decode($Call($MCP, 'resources/read', ['uri' => 'skill://alpha/sub/a.txt']), true);
         yield assert(
            assertion: ($Again['result']['contents'][0]['text'] ?? null) === "inside\n",
            description: 'once nothing is swapped, the same skill is served again'
         );

         // @ open(): a walked file whose path PHP's realpath cache resolves
         //   out of the skill — primed while beta/sub was a link, restored
         //   since on disk
         $Walk = new ReflectionMethod(Skills::class, 'walk');
         $Open = new ReflectionMethod(Skills::class, 'open');
         $Walked = $Walk->invoke($Skills, 'beta', [], null);
         $Inner = is_array($Walked) ? $Open->invoke($Skills, $Walked, 'sub/a.txt') : null;
         yield assert(
            assertion: is_array($Inner),
            description: 'a walked file in a subdirectory opens'
         );
         if (is_array($Inner)) {
            fclose($Inner[0]);
         }
         // (the cache forgotten first: what writing the fixture resolved
         //  would answer before the link is ever looked at)
         clearstatcache(true);
         $fourth = $Swap("{$real}/beta/sub", $outside);
         realpath("{$real}/beta/sub/a.txt");
         $fifth = $Restore("{$real}/beta/sub");
         $Cached = realpath_cache_get()["{$real}/beta/sub"] ?? null;
         $Disk = lstat("{$real}/beta/sub");
         $primed = is_array($Cached) && $Cached['realpath'] === $away
            && is_array($Disk) && ($Disk['mode'] & 0o170000) === 0o040000;
         $Escaped = is_array($Walked) ? $Open->invoke($Skills, $Walked, 'sub/a.txt') : 'not walked';
         if (is_array($Escaped)) {
            fclose($Escaped[0]);
         }
         $Answer = $Call($MCP, 'resources/read', ['uri' => 'skill://beta/sub/a.txt']);
         if ((int) ini_get('realpath_cache_size') > 0) {
            yield assert(
               assertion: $fourth === 'swapped' && $fifth === 'restored' && $primed,
               description: 'beta/sub is a directory again on disk, and PHP\'s realpath cache still resolves it out of the skill'
            );
            yield assert(
               assertion: $Escaped === null
                  && $Answer === $unknown('skill://beta/sub/a.txt') && str_contains($Answer, 'SECRET-OUTSIDE') === false,
               description: 'open() refuses a walked file whose path the realpath cache resolves out of the skill — the outside file is never served'
            );
         }
         else {
            yield (new Assertion(description: 'Skills confinement: the realpath cache is off here (realpath_cache_size=0) — open() is NOT checked against a primed cache'))->skip();
            // (no cache to prime: the path resolves on disk, to the skill's own file)
            $Served = json_decode($Answer, true);
            yield assert(
               assertion: $fourth === 'swapped' && $fifth === 'restored' && is_array($Escaped)
                  && ($Served['result']['contents'][0]['text'] ?? null) === "inside\n",
               description: 'with no realpath cache to prime, the walked file opens and its own contents are served — never the outside file'
            );
         }
      }
      finally {
         $Restore("{$real}/alpha/sub");
         $Restore("{$real}/beta/sub");
         $Restore("{$real}/gamma");
         clearstatcache(true);
         $Helpers['remove']($root);
         $Helpers['remove']($outside);
      }
   }
);
