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


use const PHP_BINARY;
use function array_key_first;
use function array_keys;
use function assert;
use function base64_encode;
use function count;
use function fclose;
use function fopen;
use function function_exists;
use function fwrite;
use function implode;
use function intdiv;
use function json_decode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function microtime;
use function mkdir;
use function posix_mkfifo;
use function proc_close;
use function proc_open;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;
use function unlink;
use function usleep;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * What a skill may cost a worker: a SKILL.md is read up to its frontmatter
 * (64 KiB at most), never whole; a directory of exactly 8 levels is served;
 * numeric file and directory names reach the wire as strings; a file swapped
 * for a FIFO after the walk is never opened; one `skills/list` call walks at
 * most 100 skills; the digest cache holds one full page of files and the
 * defect memory 1024 entries, evicting the oldest.
 */
return new Test(
   description: 'RPC\MCP\Skills: bounds — frontmatter read, depth, numeric names, FIFOs, cache sizes',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $root = Temporaries::reserve('mcp-skills-bounds');
      $Skill = static fn (string $name): string => "---\nname: {$name}\ndescription: Skill {$name}.\n---\n";
      $Large = static function (string $path, string $head, int $megabytes): void {
         $handle = fopen($path, 'wb');
         if ($handle === false) {
            return;
         }
         fwrite($handle, $head);
         $chunk = str_repeat("x\n", 524_288);
         for ($index = 0; $index < $megabytes; $index++) {
            fwrite($handle, $chunk);
         }
         fclose($handle);
      };

      try {
         $deep = 'deep8';
         for ($level = 1; $level <= 8; $level++) {
            $deep .= "/d{$level}";
         }
         $Helpers['write']($root, [
            'deep8/SKILL.md' => $Skill('deep8'),
            "{$deep}/x.md" => 'x',
            'nums/SKILL.md' => $Skill('nums'),
            'nums/10/x.md' => 'x',
            'nums/2024' => 'y',
            'pipe/SKILL.md' => $Skill('pipe'),
            'pipe/p.md' => 'p'
         ]);
         mkdir("{$root}/large");
         mkdir("{$root}/open");
         $Large("{$root}/large/SKILL.md", $Skill('large'), 12);
         $Large("{$root}/open/SKILL.md", "---\nname: open\ndescription: Never closed.\n", 12);

         $reports = [];
         $Skills = new Skills($root, directoryRead: true, Reporter: static function (Throwable $Throwable) use (&$reports): void {
            $reports[] = $Throwable->getMessage();
         });
         $MCP = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Skills]);

         // @ A 12 MiB SKILL.md: only its head is read
         memory_reset_peak_usage();
         $before = memory_get_usage();
         $Listed = json_decode($Call($MCP, 'skills/list'), true)['result']['skills'];
         $peak = memory_get_peak_usage() - $before;
         $names = [];
         foreach ($Listed as $Entry) {
            $names[] = $Entry['frontmatter']['name'];
         }
         yield assert(
            assertion: $names === ['deep8', 'large', 'nums', 'pipe'] && $peak < 4 * 1_048_576,
            description: "a 12 MiB SKILL.md is listed from its head, a 12 MiB unclosed one refused, a depth of 8 served — peak +{$peak} bytes"
         );
         yield assert(
            assertion: str_contains(implode("\n", $reports), "'open' is left out: SKILL.md frontmatter — the frontmatter is not closed by a --- line within the first 64 KiB"),
            description: 'the unclosed frontmatter is reported with its bound'
         );

         // @ The 64 KiB cut keeps whole lines only: a --- line crossing it is no close
         $Pad = static function (int $length): string {
            $padding = str_repeat("# padding\n", intdiv($length, 10) - 1);

            $tail = str_repeat('#', $length - strlen($padding) - 1);

            return "{$padding}{$tail}\n";
         };
         $head = "---\nname: cut\ndescription: Cut.\n";
         $padding = $Pad(65_533 - strlen($head));
         $fitting = $Pad(65_532 - strlen($head));
         $Helpers['write']($root, [
            'cut/SKILL.md' => "{$head}{$padding}---x: no close\n---\nbody\n",
            'fit/SKILL.md' => "---\nname: fit\ndescription: Fit.\n{$fitting}---\nbody\n"
         ]);
         $carriage = str_replace("\n", "\r", "---\nname: cr\ndescription: CR only.\n---\n{$padding}{$padding}");
         $Helpers['write']($root, ['cr/SKILL.md' => $carriage]);
         $Carriage = json_decode($Call($MCP, 'skills/get', ['uri' => 'skill://cr/SKILL.md']), true);
         yield assert(
            assertion: strlen($carriage) > 65_536 && ($Carriage['result']['skill']['frontmatter']['name'] ?? null) === 'cr',
            description: 'a SKILL.md over 64 KiB with CR-only line breaks keeps its whole lines'
         );
         $Helpers['remove']("{$root}/cr");
         $Cut = json_decode($Call($MCP, 'skills/get', ['uri' => 'skill://cut/SKILL.md']), true);
         $Fit = json_decode($Call($MCP, 'skills/get', ['uri' => 'skill://fit/SKILL.md']), true);
         yield assert(
            assertion: substr("{$head}{$padding}---", 65_533, 3) === '---' && strlen("{$head}{$padding}") === 65_533
               && ($Cut['error']['message'] ?? null) === 'No skill is served at skill://cut/SKILL.md'
               && ($Fit['result']['skill']['frontmatter']['name'] ?? null) === 'fit',
            description: 'a --- cut at byte 65536 mid-line does not close the frontmatter; a --- line ending at byte 65536 does'
         );

         // @ Numeric names are strings on the wire
         $Directory = $Call($MCP, 'resources/directory/read', ['uri' => 'skill://nums']);
         $Inner = json_decode($Call($MCP, 'resources/directory/read', ['uri' => 'skill://nums/10']), true)['result']['resources'] ?? [];
         yield assert(
            assertion: str_contains($Directory, '{"uri":"skill://nums/10","name":"10","mimeType":"inode/directory"}')
               && str_contains($Directory, '{"uri":"skill://nums/2024","name":"2024","mimeType":"application/octet-stream"}')
               && $Inner === [['uri' => 'skill://nums/10/x.md', 'name' => 'x.md', 'mimeType' => 'text/markdown']],
            description: 'a directory or file named by digits is listed with a string name, and its children found'
         );

         // @ A file swapped for a FIFO after the walk is not opened (nor waited on)
         if (function_exists('posix_mkfifo')) {
            $Walk = new ReflectionMethod(Skills::class, 'walk');
            $Open = new ReflectionMethod(Skills::class, 'open');
            $Walked = $Walk->invoke($Skills, 'pipe', [], null);
            unlink("{$root}/pipe/p.md");
            posix_mkfifo("{$root}/pipe/p.md", 0o600);
            // ! A releaser: a FIFO opened for reading would block until a writer
            //   comes — it comes after 2 seconds (read-write never blocks), so a
            //   regression fails slow instead of hanging the suite
            $Releaser = proc_open(
               [PHP_BINARY, '-r', 'usleep(2000000); $h = @fopen($argv[1], "r+"); if ($h) { fclose($h); }', "{$root}/pipe/p.md"],
               [],
               $pipes
            );
            $start = microtime(true);
            $Opened = $Open->invoke($Skills, $Walked, 'p.md');
            yield assert(
               assertion: $Opened === null && microtime(true) - $start < 1.0
                  && str_contains($Call($MCP, 'skills/get', ['uri' => 'skill://pipe/SKILL.md']), '"skill":') === true
                  && str_contains($Call($MCP, 'resources/read', ['uri' => 'skill://pipe/p.md']), 'No skill is served at skill://pipe/p.md'),
               description: 'a file turned into a FIFO after the walk is refused at once; the walk then leaves it out'
            );
            if ($Releaser !== false) {
               proc_close($Releaser);
            }
         }
         else {
            yield assert(assertion: false, description: 'posix_mkfifo is required to prove a FIFO is never opened');
         }

         // @ One skills/list call walks at most 100 skills, listed or left out
         $many = Temporaries::reserve('mcp-skills-attempts');
         $files = ['ok/SKILL.md' => $Skill('ok')];
         for ($index = 0; $index < 150; $index++) {
            $files[sprintf('b%03d/SKILL.md', $index)] = "---\nname: never-closed\n";
         }
         $Helpers['write']($many, $files);
         $walks = 0;
         $Walking = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [
            new Skills($many, Authorizer: static fn (string $name, mixed $context): bool => $name !== 'ok' || $context !== 'guest', Reporter: static function () use (&$walks): void {
               $walks++;
            })
         ]);
         $Mark = static fn (string $name): string => rtrim(strtr(base64_encode("v1:{$name}"), '+/', '-_'), '=');
         try {
            $First = json_decode($Call($Walking, 'skills/list'), true)['result'];
            $firstWalks = $walks;
            $Second = json_decode($Call($Walking, 'skills/list', ['cursor' => $First['nextCursor'] ?? '']), true)['result'];
            yield assert(
               assertion: $First['skills'] === [] && ($First['nextCursor'] ?? null) === $Mark('b099') && $firstWalks === 100
                  && count($Second['skills']) === 1 && $Second['skills'][0]['frontmatter']['name'] === 'ok'
                  && isset($Second['nextCursor']) === false && $walks === 150,
               description: 'after 100 skills walked a page ends, short, with a cursor after the last one walked; the next call goes on'
            );
            $Hidden = json_decode($Call($Walking, 'skills/list', ['cursor' => $Mark('b049')], 'guest'), true)['result'];
            $Spent = json_decode($Call($Walking, 'skills/list', ['cursor' => $Mark('a')], 'guest'), true)['result'];
            yield assert(
               assertion: $Hidden['skills'] === [] && isset($Hidden['nextCursor']) === false
                  && $Spent['skills'] === [] && ($Spent['nextCursor'] ?? null) === $Mark('b099'),
               description: 'spent walks give a cursor only when a skill this caller may see follows'
            );
         }
         finally {
            $Helpers['remove']($many);
         }

         // @ Listed skills count toward the 100 walks too
         $mixed = Temporaries::reserve('mcp-skills-mixed');
         $files = [];
         for ($index = 0; $index < 120; $index++) {
            $name = sprintf('s%03d', $index);
            $files["{$name}/SKILL.md"] = $index < 60 ? "---\nname: never-closed\n" : $Skill($name);
         }
         $Helpers['write']($mixed, $files);
         try {
            $Mixed = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [new Skills($mixed)]);
            $Page = json_decode($Call($Mixed, 'skills/list'), true)['result'];
            yield assert(
               assertion: count($Page['skills']) === 40 && ($Page['nextCursor'] ?? null) === $Mark('s099'),
               description: '60 skills left out then 60 listed: the call stops after 100 walks with 40 listed'
            );
         }
         finally {
            $Helpers['remove']($mixed);
         }

         // @ The digest cache: one full page of files, the oldest evicted
         $Bound = new ReflectionClassConstant(Skills::class, 'DIGESTS');
         yield assert(
            assertion: $Bound->getValue() === 50 * 512,
            description: 'the digest cache holds every file of one full page (50 skills of 512 entries)'
         );
         $Digests = new ReflectionProperty(Skills::class, 'digests');
         $fake = [];
         for ($index = 0; $index < 50 * 512; $index++) {
            $fake["fake:{$index}"] = 'sha256:x';
         }
         $Digests->setValue($Skills, $fake);
         usleep(2_200_000);
         $Call($MCP, 'skills/get', ['uri' => 'skill://nums/SKILL.md']);
         $Cached = $Digests->getValue($Skills);
         yield assert(
            assertion: count($Cached) === 50 * 512 && isset($Cached['fake:0']) === false && isset($Cached['fake:3'])
               && str_starts_with((string) array_keys($Cached)[50 * 512 - 1], 'fake:') === false,
            description: 'a full cache evicts its oldest digest for a new one, never growing'
         );

         // @ The defect memory: 1024 entries, the oldest forgotten
         $Report = new ReflectionMethod(Skills::class, 'report');
         $Reports = new ReflectionProperty(Skills::class, 'reports');
         $Reports->setValue($Skills, []);
         for ($index = 0; $index < 1100; $index++) {
            $Report->invoke($Skills, 'reason', "/path/{$index}", 0, [], null);
         }
         $Remembered = $Reports->getValue($Skills);
         yield assert(
            assertion: count($Remembered) === 1024 && array_key_first($Remembered) === '/path/76:0',
            description: 'the defect memory keeps the newest 1024 paths'
         );
      }
      finally {
         $Helpers['remove']($root);
      }
   }
);
