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
use function chdir;
use function clearstatcache;
use function fclose;
use function getcwd;
use function hash;
use function ini_get;
use function is_array;
use function json_encode;
use function lstat;
use function realpath;
use function realpath_cache_get;
use function str_contains;
use ReflectionMethod;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The walk is anchored to the directories it enters, so neither a link raced
 * in nor PHP's realpath cache lets a file from outside the skill through. A
 * local writer inside a skill flips `p/config` between the real directory
 * (holding a decoy `secret.txt`) and a link to an outside `config` holding
 * the secret — here at the exact moments the attacks need, by a `file://`
 * wrapper that makes each swap in a child process (this process's realpath
 * cache stays as it is), with no timing involved. One skill per leg:
 *
 * - alpha: the realpath cache primed with `p` resolving out of the root (from
 *   a child's swap, `p` long restored on disk), with `config` a link exactly
 *   while a path through it is `lstat`ed and the real directory while
 *   `config` itself is: nothing outside is served or listed;
 * - beta: the walk `lstat`s `secret.txt` while `config` is a link: it records
 *   the decoy (by name, from inside the directory entered), never the outside
 *   file;
 * - gamma: no priming, `config` a link while `secret.txt` is `lstat`ed and
 *   again right before the `fopen()`: nothing outside is served or listed;
 * - delta: every check passed and the link swapped in right before the
 *   `fopen()`: `open()` refuses the handle (`fstat()` is not the file walked).
 *
 * (The working directory each walk leaves and comes back to: spec 1.30.)
 */
return new Test(
   description: 'RPC\MCP\Skills: an anchored walk — raced links and a primed realpath cache never serve an outside file',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $Swap = $Helpers['swap'];
      $Restore = $Helpers['restore'];
      $Hook = $Helpers['hook'];
      $root = Temporaries::reserve('mcp-skills-anchored');
      $outside = Temporaries::reserve('mcp-skills-anchored-outside');
      $real = (string) realpath($root);
      $away = (string) realpath($outside);
      $cwd = getcwd();
      $names = ['alpha', 'beta', 'gamma', 'delta'];
      $secret = "SECRET-OUTSIDE-THE-ROOT\n";
      $digest = hash('sha256', $secret);
      $Skill = static fn (string $name): string => "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
      $unknown = static fn (string $URI): string => json_encode(
         ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => "No skill is served at {$URI}"]],
         JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
      );

      try {
         // ! One skill per leg (a realpath cache entry is per path), each with
         //   p/config/secret.txt a decoy; outside the root, the secret
         $files = [];
         foreach ($names as $name) {
            $files["{$name}/SKILL.md"] = $Skill($name);
            $files["{$name}/p/config/secret.txt"] = "decoy\n";
         }
         $Helpers['write']($root, $files);
         $Helpers['write']($outside, ['app/config/secret.txt' => $secret]);
         $Skills = new Skills($root);
         $MCP = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Skills]);
         $Walk = new ReflectionMethod(Skills::class, 'walk');
         $Open = new ReflectionMethod(Skills::class, 'open');
         $Secret = lstat("{$away}/app/config/secret.txt");
         // ! The flips of one skill's p/config: a link to the outside config
         //   ('swapped' once made), or the real directory again — each child
         //   checks on its own whether there is anything to flip (a stat made
         //   here would run the hook again, from inside itself)
         $Link = static fn (string $name): string => $Swap("{$real}/{$name}/p/config", "{$away}/app/config");
         $Unlink = static fn (string $name): string => $Restore("{$real}/{$name}/p/config");
         // ! Both calls on one skill: what they answer, and whether the
         //   secret or its digest is in either
         $Ask = static function (string $name) use ($MCP, $Call): array {
            $read = $Call($MCP, 'resources/read', ['uri' => "skill://{$name}/p/config/secret.txt"]);
            $got = $Call($MCP, 'skills/get', ['uri' => "skill://{$name}/SKILL.md"]);

            return [$read, $got];
         };

         // @ alpha. The realpath cache primed: alpha/p resolves out of the
         //   root (resolved while a child had it swapped for a link, restored
         //   since)
         clearstatcache(true);
         $primer = $Swap("{$real}/alpha/p", "{$away}/app");
         realpath("{$real}/alpha/p/config/secret.txt");
         $restorer = $Restore("{$real}/alpha/p");
         $Cached = realpath_cache_get()["{$real}/alpha/p"] ?? null;
         $Disk = lstat("{$real}/alpha/p");
         if ((int) ini_get('realpath_cache_size') > 0) {
            yield assert(
               assertion: $primer === 'swapped' && $restorer === 'restored'
                  && is_array($Cached) && $Cached['realpath'] === "{$away}/app"
                  && is_array($Disk) && ($Disk['mode'] & 0o170000) === 0o040000,
               description: 'alpha/p is a directory on disk, and PHP\'s realpath cache resolves it out of the root'
            );
         }
         else {
            yield (new Assertion(description: 'Skills anchored walk: the realpath cache is off here (realpath_cache_size=0) — the primed-cache leg proves nothing more than the raced one'))->skip();
         }
         // ! config a link while a path through it is lstat-ed — the walk's
         //   entry, open()'s re-check — the real directory again for an lstat
         //   of config itself
         $flips = 0;
         [$read, $got] = $Hook(
            static function (string $event, string $path) use ($real, $Link, $Unlink, &$flips): void {
               if ($event !== 'lstat') {
                  return;
               }
               if ($path === "{$real}/alpha/p/config/secret.txt") {
                  $flips += $Link('alpha') === 'swapped' ? 1 : 0;
               }
               else if ($path === "{$real}/alpha/p/config") {
                  $Unlink('alpha');
               }
            },
            static fn (): array => $Ask('alpha')
         );
         $Unlink('alpha');
         yield assert(
            assertion: $flips > 0
               && $read === $unknown('skill://alpha/p/config/secret.txt') && str_contains($read, 'SECRET-OUTSIDE') === false
               && str_contains($got, $digest) === false,
            description: 'with the realpath cache primed out of the root and config raced, the outside file is never served nor listed'
         );

         // @ beta. The walk lstats secret.txt while config is a link: it
         //   records the decoy, read by name from inside the directory it
         //   entered
         $flips = 0;
         $Walked = $Hook(
            static function (string $event, string $path) use ($real, $Link, $Unlink, &$flips): void {
               if ($path === "{$real}/beta/p/config/secret.txt") {
                  if ($event === 'lstat') {
                     $flips += $Link('beta') === 'swapped' ? 1 : 0;
                  }
                  if ($event === 'lstatted') {
                     $Unlink('beta');
                  }
               }
            },
            static fn (): mixed => $Walk->invoke($Skills, 'beta', [], null)
         );
         $Unlink('beta');
         $Recorded = is_array($Walked) ? ($Walked['files']['p/config/secret.txt'] ?? null) : null;
         $Decoy = lstat("{$real}/beta/p/config/secret.txt");
         yield assert(
            assertion: $flips > 0 && is_array($Recorded) && is_array($Decoy) && is_array($Secret)
               && $Recorded['ino'] === $Decoy['ino'] && $Recorded['ino'] !== $Secret['ino'],
            description: 'the walk records the decoy it found inside the skill — never the outside file a link led to as it was stat-ed'
         );
         yield assert(
            assertion: $cwd !== false && getcwd() === $cwd,
            description: 'the walk gives the working directory back'
         );

         // @ gamma. No priming: config a link only while secret.txt is
         //   lstat-ed, and again right before the fopen()
         $flips = 0;
         [$read, $got] = $Hook(
            static function (string $event, string $path) use ($real, $Link, $Unlink, &$flips): void {
               if ($path !== "{$real}/gamma/p/config/secret.txt") {
                  return;
               }
               if ($event === 'lstat' || $event === 'fopen') {
                  $flips += $Link('gamma') === 'swapped' ? 1 : 0;
               }
               else if ($event === 'lstatted') {
                  $Unlink('gamma');
               }
            },
            static fn (): array => $Ask('gamma')
         );
         $Unlink('gamma');
         yield assert(
            assertion: $flips > 0
               && $read === $unknown('skill://gamma/p/config/secret.txt') && str_contains($read, 'SECRET-OUTSIDE') === false
               && str_contains($got, $digest) === false,
            description: 'with config a link while its file is stat-ed and opened, the outside file is never served nor listed'
         );

         // @ delta. Every check passed, the link swapped in right before the
         //   fopen()
         $Walked = $Walk->invoke($Skills, 'delta', [], null);
         $flips = 0;
         $Opened = $Hook(
            static function (string $event, string $path) use ($real, $Link, $Unlink, &$flips): void {
               if ($path !== "{$real}/delta/p/config/secret.txt") {
                  return;
               }
               if ($event === 'fopen') {
                  $flips += $Link('delta') === 'swapped' ? 1 : 0;
               }
               else if ($event === 'lstat') {
                  $Unlink('delta');
               }
            },
            static fn (): mixed => is_array($Walked) ? $Open->invoke($Skills, $Walked, 'p/config/secret.txt') : 'not walked'
         );
         $Unlink('delta');
         if (is_array($Opened)) {
            fclose($Opened[0]);
         }
         yield assert(
            assertion: $flips > 0 && $Opened === null,
            description: 'a link swapped in after every check, right before fopen(), is refused: the handle is not the file walked'
         );
         $Again = $Ask('delta');
         yield assert(
            assertion: str_contains($Again[0], '"text":"decoy\n"') && str_contains($Again[1], $digest) === false
               && getcwd() === $cwd,
            description: 'once nothing is swapped, the skill serves its own file again — and every call gave the working directory back'
         );
      }
      finally {
         chdir((string) $cwd);
         foreach ($names as $name) {
            $Restore("{$real}/{$name}/p/config");
         }
         $Restore("{$real}/alpha/p");
         clearstatcache(true);
         $Helpers['remove']($root);
         $Helpers['remove']($outside);
      }
   }
);
