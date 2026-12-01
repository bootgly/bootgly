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
use const PHP_BINARY;
use function assert;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function is_array;
use function json_decode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_repeat;
use function substr;
use function trim;
use function usleep;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * What `skills/list` costs a long-lived worker: nothing that stays. A child
 * PHP turns the tracing JIT on, lists 5 skills of 11 files 50 times to warm
 * up, then 200 times measured: the memory left behind stays under 64 KiB — an
 * object built per opened file once kept ~96 bytes each under the tracing JIT
 * (1.1 MB here). The child's JIT state is reported; when it has no JIT, the
 * leg is skipped, loudly.
 */
return new Test(
   description: 'RPC\MCP\Skills: memory — skills/list leaves nothing behind under the tracing JIT',
   test: function () {
      // !
      $Helpers = require __DIR__ . '/skills.php';
      $root = Temporaries::reserve('mcp-skills-memory');
      $skills = "{$root}/skills";
      $files = [];
      for ($index = 1; $index <= 5; $index++) {
         $files["s{$index}/SKILL.md"] = "---\nname: s{$index}\ndescription: Skill s{$index}.\n---\n";
         for ($file = 1; $file <= 10; $file++) {
            $files["s{$index}/f{$file}.txt"] = str_repeat('x', 512);
         }
      }
      // ! The child: an autoloader over this tree, 50 calls to warm up (its
      //   files 2 seconds old first, so every digest is cached by then), 200
      //   measured, and what it listed
      $probe = <<<'PHP'
      <?php
      [, $base, $root] = $argv;
      spl_autoload_register(static function (string $class) use ($base): void {
         $path = str_replace('\\', '/', $class);
         $file = "{$base}/{$path}.php";
         if (is_file($file)) {
            require $file;
         }
      });
      set_time_limit(60);
      usleep(2_100_000);
      $Server = new Bootgly\API\RPC\MCP(
         name: 'T', version: '1', Lister: static fn (): array => [], Caller: static fn (): array => [], stateless: true,
         Extensions: [new Bootgly\API\RPC\MCP\Skills($root)]
      );
      $request = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'skills/list', 'params' => ['_meta' => [
         'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
         'io.modelcontextprotocol/clientCapabilities' => new stdClass
      ]]], JSON_UNESCAPED_SLASHES);
      for ($call = 0; $call < 50; $call++) {
         $answer = (string) $Server->handle($request);
      }
      gc_collect_cycles();
      $before = memory_get_usage();
      for ($call = 0; $call < 200; $call++) {
         $answer = (string) $Server->handle($request);
      }
      gc_collect_cycles();
      $growth = memory_get_usage() - $before;
      $listed = json_decode($answer, true)['result']['skills'] ?? [];
      $resources = 0;
      foreach ($listed as $Listed) {
         $resources += count($Listed['resources']);
      }
      $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
      echo json_encode([
         'jit' => is_array($status) && ($status['jit']['on'] ?? false) === true,
         'growth' => $growth,
         'skills' => count($listed),
         'resources' => $resources
      ]);
      PHP;

      try {
         $Helpers['write']($skills, $files);
         file_put_contents("{$root}/probe.php", $probe);

         // @ The child, the tracing JIT on — killed, never waited on, past 120 s
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d', 'opcache.enable_cli=1',
               '-d', 'opcache.jit=tracing',
               '-d', 'opcache.jit_buffer_size=64M',
               '-d', 'display_errors=stderr',
               "{$root}/probe.php", BOOTGLY_ROOT_BASE, $skills
            ],
            [0 => ['pipe', 'r'], 1 => ['file', "{$root}/stdout", 'w'], 2 => ['file', "{$root}/stderr", 'w']],
            $pipes
         );
         if ($Process !== false) {
            fclose($pipes[0]);
            $deadline = hrtime(true) + 120_000_000_000;
            $status = proc_get_status($Process);
            while ($status['running'] === true && hrtime(true) < $deadline) {
               usleep(20_000);
               $status = proc_get_status($Process);
            }
            if ($status['running'] === true) {
               proc_terminate($Process, 9);
            }
            proc_close($Process);
         }
         $output = (string) @file_get_contents("{$root}/stdout");
         $errors = trim((string) @file_get_contents("{$root}/stderr"));
         $Report = json_decode($output, true);

         // ? A child that never answered proves nothing: a failure, never a pass
         $shown = substr("stdout: '{$output}', stderr: '{$errors}'", 0, 600);
         yield assert(
            assertion: is_array($Report) && isset($Report['jit'], $Report['growth'], $Report['skills'], $Report['resources']),
            description: "the memory probe answered ({$shown})"
         );
         if (is_array($Report) === false) {
            return;
         }
         // ? No JIT in the child: the growth under it is not measured here
         if ($Report['jit'] !== true) {
            yield (new Assertion(description: 'Skills memory: the tracing JIT is off in the child (no OPcache JIT here) — the growth of skills/list under the JIT is NOT verified'))->skip();

            return;
         }

         yield assert(
            assertion: $Report['skills'] === 5 && $Report['resources'] === 55,
            description: 'the last measured call listed the 5 skills and their 55 files'
         );
         // (an Assertion: its description — the JIT state and the growth — is shown on a pass too)
         yield (new Assertion(
            description: "200 skills/list calls under the tracing JIT (on in the child) leave {$Report['growth']} bytes behind — under 64 KiB"
         ))
            ->expect($Report['growth'] < 65_536)
            ->to->be(true)
            ->assert();
      }
      finally {
         $Helpers['remove']($root);
      }
   }
);
