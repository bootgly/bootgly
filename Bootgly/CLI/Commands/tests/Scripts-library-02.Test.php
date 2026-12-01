<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI;


use const BOOTGLY_ROOT_DIR;
use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use function assert;
use function count;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function is_dir;
use function is_file;
use function is_resource;
use function preg_replace;
use function proc_close;
use function proc_open;
use function rmdir;
use function scandir;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function substr;
use function unlink;
use function var_export;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A library consumer's own `test` argument is its own (ROOT-5).
 *
 * Booting through `vendor/autoload.php` (CMD-35) let a consumer script reach
 * two gates keyed on argv alone: the agent stdout wrapper re-ran any script
 * whose first argument is `test` in a child (its work ran twice and it exited
 * 1 with no JSON document), and `--coverage-driver=native` beside a `test`
 * argument started native coverage in it. Both now fire for a Bootgly launcher
 * (`bootgly` in the root or the working directory) only, and a launcher in its
 * working directory is the control of each: still redirected, and its native
 * coverage still started before the CLI boots.
 */
return new Test(
   description: 'The agent wrapper and native coverage leave a library consumer alone',
   test: function () {
      // ? proc_open unavailable — nothing to spawn
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'Library consumer agent and coverage legs: proc_open is unavailable, no script is spawned'))->skip();
         return;
      }

      // !
      $root = BOOTGLY_ROOT_DIR;
      $directory = Temporaries::reserve('scripts-library-agent');
      $ledger = "{$directory}/runs.log";
      // # What the launcher saw at shutdown: whether native coverage had started
      $probe = "{$directory}/coverage.log";
      $environment = getenv();
      unset($environment['BOOTGLY_AGENT_STDOUT_REDIRECTED']);
      $environment['AI_AGENT'] = '1';
      // # No agent at all: the coverage legs never run under the agent wrapper
      $plain = $environment;
      foreach ([
         'AI_AGENT', 'AMP_CURRENT_THREAD_ID', 'ANTIGRAVITY_AGENT', 'AUGMENT_AGENT',
         'CLAUDECODE', 'CLAUDE_CODE', 'CODEX_SANDBOX', 'CODEX_THREAD_ID', 'COPILOT_CLI', 'CURSOR_AGENT',
         'GEMINI_CLI', 'OPENCODE', 'OPENCODE_CLIENT', 'REPL_ID',
      ] as $marker) {
         unset($plain[$marker]);
      }

      $run = static function (array $command, array $environment) use ($directory): array {
         $Process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            $environment
         );
         if (is_resource($Process) === false) {
            return [-1, ''];
         }

         fclose($pipes[0]);
         $output = (string) stream_get_contents($pipes[1]);
         $output .= (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($Process);

         $output = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $output) ?? '';

         return [$code, substr($output, 0, 400)];
      };
      $read = static function () use ($ledger): array {
         $lines = is_file($ledger) ? file($ledger, FILE_IGNORE_NEW_LINES) : [];
         @unlink($ledger);

         return $lines === false ? [] : $lines;
      };
      $purge = static function (string $path) use (&$purge): void {
         foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }

            $child = "{$path}/{$entry}";
            is_dir($child) ? $purge($child) : unlink($child);
         }

         rmdir($path);
      };

      try {
         // @ A consumer script called with `test` under an agent runs once
         file_put_contents(
            "{$directory}/agent.php",
            <<<PHP
            <?php
            file_put_contents('{$ledger}', getmypid() . PHP_EOL, FILE_APPEND);
            require '{$root}autoboot.php';
            echo 'ran:', \$argv[1] ?? '', PHP_EOL;
            echo isset(\$GLOBALS['BOOTGLY_COVERAGE']) ? 'coverage:on' : 'coverage:off', PHP_EOL;
            PHP
         );
         [$code, $output] = $run([PHP_BINARY, 'agent.php', 'test'], $environment);
         $runs = $read();
         yield assert(
            assertion: $code === 0
               && count($runs) === 1
               && str_contains($output, 'ran:test')
               && str_contains($output, 'no JSON results document') === false,
            description: 'the agent wrapper does not re-run a consumer called with `test`: '
               . var_export([$code, count($runs), $output], true)
         );

         // @ ... nor does `--coverage-driver=native` start coverage in it (OPcache off: it could start)
         [$code, $output] = $run(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', 'agent.php', 'test', '--coverage-driver=native'],
            $plain
         );
         $read();
         yield assert(
            assertion: $code === 0 && str_contains($output, 'coverage:off'),
            description: 'native coverage does not start in a consumer called with `test`: '
               . var_export([$code, $output], true)
         );

         // @ Control: a launcher (`bootgly` in its working directory) is still redirected
         file_put_contents(
            "{$directory}/bootgly",
            <<<PHP
            <?php
            define('BOOTGLY_WORKING_BASE', __DIR__);
            define('BOOTGLY_WORKING_DIR', __DIR__ . '/');
            file_put_contents('{$ledger}', getenv('BOOTGLY_AGENT_STDOUT_REDIRECTED') . ':' . getmypid() . PHP_EOL, FILE_APPEND);
            register_shutdown_function(static function (): void {
               file_put_contents('{$probe}', isset(\$GLOBALS['BOOTGLY_COVERAGE']) ? 'coverage:on' : 'coverage:off');
            });
            (include '{$root}autoboot.php') || exit(1);
            PHP
         );
         [$code, $output] = $run([PHP_BINARY, "{$directory}/bootgly", 'test', '999999'], $environment);
         $runs = $read();
         $redirected = false;
         foreach ($runs as $line) {
            $redirected = $redirected || str_contains($line, '1:');
         }
         yield assert(
            assertion: str_starts_with($runs[0] ?? '', ':') && $redirected,
            description: 'a `bootgly` launcher running `test` under an agent is still redirected: '
               . var_export([$code, $runs, $output], true)
         );

         // @ Control: ... and its `--coverage-driver=native` still starts coverage before the CLI boots
         @unlink($probe);
         [$code, $output] = $run(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', "{$directory}/bootgly", 'test', '999999', '--coverage-driver=native'],
            $plain
         );
         $read();
         $coverage = is_file($probe) ? (string) file_get_contents($probe) : '';
         yield assert(
            assertion: $coverage === 'coverage:on',
            description: 'a `bootgly` launcher running `test` still starts native coverage before the CLI boots: '
               . var_export([$code, $coverage, $output], true)
         );
      }
      finally {
         $purge($directory);
      }
   }
);
