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


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function assert;
use function chdir;
use function chmod;
use function clearstatcache;
use function count;
use function fclose;
use function getcwd;
use function getenv;
use function is_array;
use function is_resource;
use function json_decode;
use function json_encode;
use function lstat;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP;


/**
 * The worker's working directory a walk leaves is the one it comes back to —
 * by its name, and only when it is the very directory left (device and
 * inode) — or `/`:
 *
 * - a plain one is given back, and nothing is reported;
 * - one this worker cannot read, or enter again by its name — removed,
 *   closed to its user (mode 0), under a directory closed to its user (still
 *   read from inside, its name never entered again), outside `open_basedir`
 *   (a child started outside it, `/` outside it too) — still serves the
 *   skill: the worker is left at `/` (under that `open_basedir`, at the
 *   skills root) and the Reporter is told once, from there — never from
 *   inside the skill;
 * - one whose name is given to another directory right before the walk
 *   enters it again, or while a skill is walked, or that is removed while a
 *   skill is walked, fails the call and leaves the worker at `/` — never in
 *   the directory the name leads to, never inside the skill. Each rename is
 *   made from another process, by a `file://` wrapper, at the exact moment:
 *   no timing involved.
 */
return new Test(
   description: 'RPC\MCP\Skills: the working directory — given back, or left at /, never wherever its name leads',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $Call = $Helpers['call'];
      $Hook = $Helpers['hook'];
      $Run = $Helpers['run'];
      $root = Temporaries::reserve('mcp-skills-cwd');
      $real = (string) realpath($root);
      $cwd = getcwd();
      $Slash = lstat('/');
      $made = [];
      $internal = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'Internal error']]);
      // ! Whether an answer serves delta/x.txt
      $served = static fn (string $answer): bool => (json_decode($answer, true)['result']['contents'][0]['text'] ?? null) === "X\n";
      // ! Whether the working directory is the directory of a stat
      $at = static function (mixed $Stat): bool {
         clearstatcache();
         $Here = @lstat('.');

         return is_array($Stat) && is_array($Here) && $Here['dev'] === $Stat['dev'] && $Here['ino'] === $Stat['ino'];
      };
      // ! The name of `$directory` given to `$impostor` (the directory itself
      //   kept as `<directory>.away`), from another process: 'renamed' once made
      $Rename = static fn (string $directory, string $impostor): string => $Run(
         'rename($argv[1], "{$argv[1]}.away") && rename($argv[2], $argv[1]) && print "renamed";',
         $directory, $impostor
      );

      try {
         $Helpers['write']($root, [
            'delta/SKILL.md' => "---\nname: delta\ndescription: Skill delta.\n---\n",
            'delta/x.txt' => "X\n"
         ]);
         // (the Reporter keeps each message and where the worker was as it ran)
         $reports = [];
         $Skills = new Skills($root, Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reports): void {
            $reports[] = [$Throwable->getMessage(), getcwd()];
         });
         $MCP = new MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Skills]);
         $Read = static fn (): string => $Call($MCP, 'resources/read', ['uri' => 'skill://delta/x.txt']);

         // @ A plain working directory: given back
         $home = Temporaries::reserve('mcp-skills-cwd-home');
         $made[] = $home;
         chdir($home);
         $Home = lstat('.');
         $answer = $Read();
         $back = getcwd() === realpath($home) && $at($Home);
         chdir((string) $cwd);
         yield assert(
            assertion: $served($answer) && $back && $reports === [],
            description: 'a plain working directory: the skill is served, the very directory is given back, nothing is reported'
         );

         // @ Removed before the call (getcwd() fails on Linux)
         $gone = Temporaries::reserve('mcp-skills-cwd-gone');
         chdir($gone);
         rmdir($gone);
         $first = $Read();
         $second = $Read();
         $landed = getcwd();
         $there = $at($Slash);
         $told = $reports;
         $reports = [];
         chdir((string) $cwd);
         yield assert(
            assertion: $served($first) && $served($second) && $landed === '/' && $there
               && count($told) === 1
               && str_contains($told[0][0], 'cannot be read or entered again')
               && str_contains($told[0][0], "leave the worker at '/'")
               && $told[0][1] === '/',
            description: 'a working directory removed before the call: the skill is still served, the worker is left at / — and the Reporter is told once, from there'
         );

         // @ Closed to this worker's user (mode 0: a launch directory the
         //   worker's user cannot enter once it was dropped to it)
         $closed = Temporaries::reserve('mcp-skills-cwd-closed');
         $made[] = $closed;
         $shut = (string) realpath($closed);
         chdir($closed);
         chmod($closed, 0);
         clearstatcache();
         if (@lstat('.') === false) {
            $answer = $Read();
            $landed = getcwd();
            $there = $at($Slash);
            $told = $reports;
            $reports = [];
            chdir((string) $cwd);
            chmod($closed, 0o700);
            yield assert(
               assertion: $served($answer) && $landed === '/' && $there
                  && count($told) === 1
                  && str_contains($told[0][0], "the working directory '{$shut}' cannot be read or entered again")
                  && $told[0][1] === '/',
               description: 'a working directory closed to the worker\'s user: the skill is still served, the worker is left at / — and the Reporter is told once, naming it'
            );
         }
         else {
            chdir((string) $cwd);
            chmod($closed, 0o700);
            yield (new Assertion(description: 'Skills working directory: this user enters a mode-0 directory (root, CAP_DAC_READ_SEARCH) — a working directory closed to the worker is NOT checked here'))->skip();
         }

         // @ Under a directory closed to this worker's user (a launch
         //   directory below a home the worker's user may not cross once it
         //   was dropped to it): read from inside it still, but its name is
         //   never entered again
         $above = Temporaries::reserve('mcp-skills-cwd-above');
         $made[] = $above;
         $base = (string) realpath($above);
         $under = "{$base}/under";
         mkdir($under, 0o755);
         chdir($under);
         chmod($above, 0o600);
         clearstatcache();
         if (@lstat('.') !== false && @chdir($under) === false) {
            $answer = $Read();
            $landed = getcwd();
            $there = $at($Slash);
            $told = $reports;
            $reports = [];
            chdir((string) $cwd);
            chmod($above, 0o700);
            yield assert(
               assertion: $served($answer) && $landed === '/' && $there
                  && count($told) === 1
                  && str_contains($told[0][0], "the working directory '{$under}' cannot be read or entered again")
                  && $told[0][1] === '/',
               description: 'a working directory under a directory closed to the worker\'s user (read from inside it, its name never entered again): the skill is still served, the worker is left at / — and the Reporter is told once, naming it'
            );
         }
         else {
            chdir((string) $cwd);
            chmod($above, 0o700);
            yield (new Assertion(description: 'Skills working directory: this user crosses a closed directory (root, CAP_DAC_READ_SEARCH) — a working directory whose name the worker cannot enter again is NOT checked here'))->skip();
         }

         // @ Outside open_basedir: a child confined to the framework and the
         //   skills root, started from a directory outside both (and / is
         //   outside it too)
         $elsewhere = Temporaries::reserve('mcp-skills-elsewhere');
         $made[] = $elsewhere;
         $environment = getenv();
         unset($environment['BOOTGLY_STORAGE_DIR']);
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d', 'open_basedir=' . BOOTGLY_ROOT_BASE . ":{$real}",
               '-r', <<<'PHP'
               require $_SERVER['argv'][1];
               $reports = [];
               $Skills = new \Bootgly\API\RPC\MCP\Skills($_SERVER['argv'][2], Reporter: static function (\Throwable $Throwable) use (&$reports): void {
                  $reports[] = [$Throwable->getMessage(), getcwd()];
               });
               $MCP = new \Bootgly\API\RPC\MCP(name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true, Extensions: [$Skills]);
               $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass];
               $answer = $MCP->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'skill://delta/x.txt', '_meta' => $meta]], JSON_UNESCAPED_SLASHES));
               echo json_encode(['answer' => $answer, 'cwd' => getcwd(), 'reports' => $reports], JSON_UNESCAPED_SLASHES);
               PHP,
               BOOTGLY_ROOT_DIR . 'autoboot.php',
               $real
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            $elsewhere,
            $environment
         );
         $output = '';
         $error = 'unspawned';
         if (is_resource($Process)) {
            fclose($Pipes[0]);
            $output = (string) stream_get_contents($Pipes[1]);
            $error = (string) stream_get_contents($Pipes[2]);
            fclose($Pipes[1]);
            fclose($Pipes[2]);
            proc_close($Process);
         }
         $Child = json_decode($output, true);
         $confined = is_array($Child) && $served((string) ($Child['answer'] ?? '')) && ($Child['cwd'] ?? null) === $real
            && count($Child['reports'] ?? []) === 1
            && str_contains((string) ($Child['reports'][0][0] ?? ''), 'cannot be read or entered again')
            && ($Child['reports'][0][1] ?? null) === $real;
         yield assert(
            assertion: $confined,
            description: 'a working directory outside open_basedir (/ too): the skill is still served, the worker is left at the skills root — and the Reporter is told once, from there'
               . ($confined ? '' : " (child: {$output}{$error})")
         );

         // @ The name given to another directory right before the walk
         //   enters it again (as the walk lstat-s its working directory)
         $origin = Temporaries::reserve('mcp-skills-cwd-origin');
         $impostor = Temporaries::reserve('mcp-skills-cwd-impostor');
         $made[] = $origin;
         $made[] = $impostor;
         $here = (string) realpath($origin);
         $Impostor = lstat($impostor);
         chdir($origin);
         $renamed = '';
         $walked = false;
         $refused = $Hook(
            static function (string $event, string $path) use ($real, $here, $impostor, $Rename, &$renamed, &$walked): void {
               if ($event !== 'lstat') {
                  return;
               }
               if ($path === $here && $renamed === '') {
                  $renamed = $Rename($here, $impostor);
               }
               else if ($path === "{$real}/delta/SKILL.md" && $renamed !== '') {
                  $walked = true;
               }
            },
            $Read
         );
         $landed = getcwd();
         $there = $at($Slash);
         $intruded = $at($Impostor);
         chdir((string) $cwd);
         yield assert(
            assertion: $renamed === 'renamed' && $refused === $internal && $walked === false
               && $landed === '/' && $there && $intruded === false,
            description: 'the working directory\'s name given to another directory right before the walk enters it again: the call fails before anything is walked, the worker is left at / — never in the directory the name leads to'
         );

         // @ The name given to another directory while the skill is walked
         //   (as its SKILL.md is lstat-ed, from inside it)
         $left = Temporaries::reserve('mcp-skills-cwd-left');
         $decoy = Temporaries::reserve('mcp-skills-cwd-decoy');
         $made[] = $left;
         $made[] = $decoy;
         $gate = (string) realpath($left);
         $Decoy = lstat($decoy);
         chdir($left);
         $renamed = '';
         $unrestored = $Hook(
            static function (string $event, string $path) use ($real, $gate, $decoy, $Rename, &$renamed): void {
               if ($event === 'lstat' && $path === "{$real}/delta/SKILL.md" && $renamed === '') {
                  $renamed = $Rename($gate, $decoy);
               }
            },
            $Read
         );
         $landed = getcwd();
         $there = $at($Slash);
         $intruded = $at($Decoy);
         chdir((string) $cwd);
         yield assert(
            assertion: $renamed === 'renamed' && $unrestored === $internal
               && $landed === '/' && $there && $intruded === false,
            description: 'the working directory\'s name given to another directory while the skill is walked: the walk never comes back to it, the call fails and the worker is left at / — never in the directory the name leads to'
         );

         // @ Removed while the skill is walked (as its SKILL.md is lstat-ed)
         $origin = Temporaries::reserve('mcp-skills-cwd-removed');
         $made[] = $origin;
         chdir($origin);
         $removed = '';
         $unremoved = $Hook(
            static function (string $event, string $path) use ($real, $origin, $Run, &$removed): void {
               if ($event === 'lstat' && $path === "{$real}/delta/SKILL.md" && $removed === '') {
                  $removed = $Run('rmdir($argv[1]) && print "removed";', $origin);
               }
            },
            $Read
         );
         $landed = getcwd();
         chdir((string) $cwd);
         yield assert(
            assertion: $removed === 'removed' && $unremoved === $internal && $landed === '/',
            description: 'a working directory removed while a skill is walked fails the call, and leaves the worker at / — never inside the skill'
         );
      }
      finally {
         chdir((string) $cwd);
         foreach ($made as $directory) {
            @chmod($directory, 0o700);
            $Helpers['remove']($directory);
            $Helpers['remove']("{$directory}.away");
         }
         $Helpers['remove']($root);
      }
   }
);
