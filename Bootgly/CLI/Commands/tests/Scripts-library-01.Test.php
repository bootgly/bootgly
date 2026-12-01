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
use const PHP_BINARY;
use function assert;
use function copy;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function is_dir;
use function is_link;
use function is_resource;
use function mkdir;
use function preg_replace;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function scandir;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function substr;
use function symlink;
use function unlink;
use function var_export;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A plain script of an application that only installed Bootgly with Composer
 * boots through `vendor/autoload.php` (CMD-35).
 *
 * Composer's `files` autoload requires the framework `autoboot.php`, so under
 * the CLI SAPI `CLI::autoboot()` validated the application's own script
 * against the framework registry and threw `Invalid script` before its first
 * line ran. An unregistered script now runs as an external consumer only when
 * no launcher moved the working directory AND the entry script lies outside
 * the framework root; everything else still throws.
 *
 * The legs that write inside a root or beside it use a private root under the
 * test temporaries: a copy of the root `autoboot.php` (its `__DIR__` makes the
 * copy `BOOTGLY_ROOT_DIR`) with links to the real `Bootgly.php` and `Bootgly/`.
 * They never write in the real root or its parent, so a read-only parent or a
 * `tmp/` linked out of the root changes nothing.
 */
return new Test(
   description: 'An unregistered script outside the framework root boots as a library consumer',
   test: function () {
      // ? proc_open unavailable — nothing to spawn
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'Library consumer legs: proc_open is unavailable, no script is spawned'))->skip();
         return;
      }

      // !
      $root = BOOTGLY_ROOT_DIR;
      $outside = Temporaries::reserve('scripts-library');
      // # A private framework root: its `autoboot.php` is a copy, its sources are links
      $private = "{$outside}/root";
      // # A sibling of the private root whose name starts with the root's own name
      $sibling = "{$outside}/root-consumer";
      $environment = getenv();
      // # No agent: the agent stdout wrapper is `Scripts-library-02`'s concern
      foreach ([
         'AI_AGENT', 'AMP_CURRENT_THREAD_ID', 'ANTIGRAVITY_AGENT', 'AUGMENT_AGENT', 'BOOTGLY_AGENT_STDOUT_REDIRECTED',
         'CLAUDECODE', 'CLAUDE_CODE', 'CODEX_SANDBOX', 'CODEX_THREAD_ID', 'COPILOT_CLI', 'CURSOR_AGENT',
         'GEMINI_CLI', 'OPENCODE', 'OPENCODE_CLIENT', 'REPL_ID',
      ] as $marker) {
         unset($environment[$marker]);
      }

      // # A stale `PWD` (the framework root) must not decide where the script lies
      $run = static function (array $command, string $cwd, string $PWD) use ($environment): array {
         $environment['PWD'] = $PWD;
         $Process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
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
      // # A consumer script that boots the root at `$base`
      $script = static function (string $base): string {
         return <<<PHP
         <?php
         require '{$base}autoboot.php';
         echo 'ran:', \$argv[1] ?? '', PHP_EOL;
         PHP;
      };
      $purge = static function (string $path) use (&$purge): void {
         foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }

            // ! A link is removed as itself, never followed: the private root links the real sources
            $child = "{$path}/{$entry}";
            is_link($child) || is_dir($child) === false ? unlink($child) : $purge($child);
         }

         rmdir($path);
      };

      // ? The scratch directory must lie outside the root, or the case proves nothing
      $real = realpath($outside);
      yield assert(
         assertion: $real !== false && str_starts_with("{$real}/", $root) === false,
         description: "the consumer directory lies outside the framework root ({$outside})"
      );

      try {
         // @ Library consumer: a plain script outside the root
         file_put_contents("{$outside}/run.php", $script($root));
         [$code, $output] = $run([PHP_BINARY, 'run.php', 'test'], $outside, $root);
         yield assert(
            assertion: $code === 0
               && str_contains($output, 'ran:test')
               && str_contains($output, 'Invalid script') === false,
            description: 'a consumer script outside the root boots and runs its own body and argv: '
               . var_export([$code, $output], true)
         );

         // @ ... wherever it moved the working directory before the require
         file_put_contents(
            "{$outside}/moved.php",
            <<<PHP
            <?php
            chdir('/');
            require '{$root}autoboot.php';
            echo 'ran:moved', PHP_EOL;
            PHP
         );
         [$code, $output] = $run([PHP_BINARY, 'moved.php'], $outside, $root);
         yield assert(
            assertion: $code === 0 && str_contains($output, 'ran:moved'),
            description: 'a consumer script that changed directory before the require boots: '
               . var_export([$code, $output], true)
         );

         // @ A launcher-like script that moved the working directory stays refused
         file_put_contents(
            "{$outside}/wrapper.php",
            <<<PHP
            <?php
            define('BOOTGLY_WORKING_BASE', __DIR__);
            define('BOOTGLY_WORKING_DIR', __DIR__ . '/');
            require '{$root}autoboot.php';
            echo 'ran', PHP_EOL;
            PHP
         );
         [$code, $output] = $run([PHP_BINARY, 'wrapper.php'], $outside, $root);
         yield assert(
            assertion: $code === 255
               && str_contains($output, 'not registered in bootstrap file')
               && str_contains($output, 'ran') === false,
            description: 'an unregistered script under a moved working directory still throws: '
               . var_export([$code, $output], true)
         );

         // @ No script file at all (`php -r`): the `-2` branch boots as before
         [$code, $output] = $run(
            [PHP_BINARY, '-r', "require '{$root}autoboot.php'; echo 'ran:inline', PHP_EOL;"],
            $outside,
            $root
         );
         yield assert(
            assertion: $code === 0 && str_contains($output, 'ran:inline'),
            description: 'an inline script still boots through the `-2` branch: '
               . var_export([$code, $output], true)
         );

         // ! The private root: a copy of the root `autoboot.php` beside links to the real sources
         mkdir($private, 0o700);
         copy("{$root}autoboot.php", "{$private}/autoboot.php");
         $linked = function_exists('symlink')
            && @symlink("{$root}Bootgly.php", "{$private}/Bootgly.php")
            && @symlink("{$root}Bootgly", "{$private}/Bootgly");

         // ? No link to the real sources — the private root cannot boot
         if ($linked === false) {
            yield (new Assertion(
               description: 'Private root legs (a sibling sharing its name, a script inside it, a link to that script): symlink() is unavailable or refused here'
            ))->skip();
            return;
         }

         // @ A consumer in a sibling directory that shares the root's name as a prefix boots
         mkdir($sibling, 0o700);
         file_put_contents("{$sibling}/run.php", $script("{$private}/"));
         [$code, $output] = $run([PHP_BINARY, 'run.php', 'sibling'], $sibling, "{$private}/");
         yield assert(
            assertion: $code === 0 && str_contains($output, 'ran:sibling'),
            description: 'a consumer script in a sibling sharing the root prefix boots: '
               . var_export([$code, $output], true)
         );

         // @ An unregistered script inside the root stays refused
         mkdir("{$private}/inside", 0o700);
         file_put_contents("{$private}/inside/run.php", $script("{$private}/"));
         [$code, $output] = $run([PHP_BINARY, "{$private}/inside/run.php", 'help'], $outside, "{$private}/");
         yield assert(
            assertion: $code === 255
               && str_contains($output, 'not registered in bootstrap file')
               && str_contains($output, 'ran:') === false,
            description: 'an unregistered script inside the root still throws: '
               . var_export([$code, $output], true)
         );

         // @ ... even when started through a link that lies outside the root
         if (@symlink("{$private}/inside/run.php", "{$outside}/link.php") === false) {
            yield (new Assertion(description: 'Link leg: symlink() refused a link outside the root to a script inside it'))->skip();
         }
         else {
            [$code, $output] = $run([PHP_BINARY, 'link.php', 'help'], $outside, "{$private}/");
            yield assert(
               assertion: $code === 255
                  && str_contains($output, 'not registered in bootstrap file'),
               description: 'a link outside the root to a script inside it still throws: '
                  . var_export([$code, $output], true)
            );
         }
      }
      finally {
         $purge($outside);
      }
   }
);
