<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_DIR;
use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use function array_column;
use function array_merge;
use function array_multisort;
use function array_values;
use function assert;
use function explode;
use function fclose;
use function file;
use function file_put_contents;
use function getenv;
use function is_array;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function stream_get_contents;
use function substr;
use function trim;
use function unlink;
use function var_export;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;


/**
 * PHP hands a child none of its parent's `-d`. A process that lost
 * `auto_prepend_file` writes to the real storage directory although the run
 * redirected it there, and one that lost `zend.exception_ignore_args=0` finds
 * no secret in a trace because the trace has no arguments: both pass in
 * silence. So every kind of process the runner starts is asked what it was
 * given: the assertions re-exec, the parallel and sharded workers, those of a
 * coverage run, and an isolated `JIT: false` child.
 */
return new Test(
   description: 'test: every runner this one starts keeps the auto_prepend_file and zend.exception_ignore_args it was given',

   test: function () {
      $directory = Temporaries::reserve('test-settings');
      $app = "{$directory}/projects/App";
      $seen = "{$directory}/seen.jsonl";

      // ! What the runner itself reads from the environment stays out of the children
      $clean = getenv();
      foreach ([
         ...array_merge(...array_values(Agent::MARKERS)),
         'AI_AGENT',
         'BOOTGLY_AGENT_STDOUT_REDIRECTED',
         'BOOTGLY_STORAGE_DIR',
         'BOOTGLY_TEST_DEPTH',
         'BOOTGLY_TEST_ISOLATE_DIR',
         'BOOTGLY_TEST_ISOLATE_TOKEN',
         'BOOTGLY_TEST_WORKER',
         'BOOTGLY_TEST_WORKER_COVERAGE',
         'BOOTGLY_TEST_WORKER_MODE',
         'BOOTGLY_TEST_WORKER_SOCKET',
         'BOOTGLY_TTY',
      ] as $variable) {
         unset($clean[$variable]);
      }
      $clean['BOOTGLY_SPEC_SEEN'] = $seen;

      // @ Run PHP and read both of its outputs as one
      $execute = static function (array $command, array $environment) use ($app): array {
         $Process = proc_open(
            [PHP_BINARY, ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            // ! One level below the directory the runner starts its children in
            "{$app}/tests",
            $environment
         );
         if (is_resource($Process) === false) {
            throw new RuntimeException('Could not run the settings probe.');
         }
         /** @var array<int,resource> $pipes */
         $PID = proc_get_status($Process)['pid'];
         $output = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);

         return [proc_close($Process), $output, $PID];
      };

      // @ Run `bootgly test` and read what each suite saw, in suite order
      $probe = static function (array $settings, array $arguments, array $environment = []) use ($execute, $directory, $seen, $clean): array {
         @unlink($seen);
         $options = [];
         foreach ($settings as $setting => $value) {
            $options[] = '-d';
            $options[] = "{$setting}={$value}";
         }
         [$code, $output, $PID] = $execute(
            [...$options, "{$directory}/bootgly", 'test', ...$arguments],
            $environment + $clean
         );

         $suites = [];
         foreach (is_file($seen) ? (array) file($seen, FILE_IGNORE_NEW_LINES) : [] as $line) {
            $suite = json_decode((string) $line, true);
            if (is_array($suite)) {
               // ? `child`: the suite ran in a process the runner started
               $suites[] = ['suite' => $suite['suite'], 'child' => $suite['PID'] !== $PID] + $suite;
            }
         }
         array_multisort(array_column($suites, 'suite'), $suites);
         foreach ($suites as $index => $suite) {
            unset($suites[$index]['PID']);
         }
         $report = json_encode(['exit' => $code, 'suites' => $suites]) . ($code === 0 ? '' : ' ' . substr(trim($output), -600));

         return [$code, $suites, $report];
      };

      try {
         // ! A kit with one project: two plain suites and one that asks for its own process
         mkdir("{$directory}/ini", 0o700, true);
         mkdir("{$directory}/prepends", 0o700, true);
         $root = var_export(BOOTGLY_ROOT_DIR, true);
         file_put_contents(
            "{$directory}/bootgly",
            "<?php\n"
            . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
            . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
            . "(include {$root} . 'autoboot.php') || exit(1);\n"
         );
         foreach (['One' => 'true', 'Two' => 'true', 'Isolated' => 'false'] as $suite => $JIT) {
            mkdir("{$app}/tests/{$suite}", 0o700, true);
            file_put_contents("{$app}/tests/{$suite}/autoboot.php", <<<SUITE
            <?php
            use Bootgly\\ACI\\Tests\\Suite;

            return new Suite(
               autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true,
               JIT: {$JIT}, suiteName: '{$suite}', tests: ['1.1-probe']
            );
            SUITE);
            file_put_contents("{$app}/tests/{$suite}/1.1-probe.Test.php", <<<'CASE'
            <?php
            use Bootgly\ACI\Tests\Suite\Test;

            return new Test(description: 'probe', test: function () {
               $frame = (static fn (string $argument): array => (new Exception)->getTrace()[0])('probe');
               file_put_contents((string) getenv('BOOTGLY_SPEC_SEEN'), json_encode([
                  'suite' => basename(__DIR__),
                  'PID' => getmypid(),
                  'asserting' => ini_get('zend.assertions') === '1',
                  'prepended' => $GLOBALS['BOOTGLY_SPEC_PREPENDED'] ?? null,
                  'arguments' => isset($frame['args']),
                  'jit_tuning' => ini_get('opcache.jit_hot_func') . '/' . ini_get('opcache.jit_hot_return') . '/' . ini_get('opcache.jit_max_exit_counters'),
               ]) . "\n", FILE_APPEND | LOCK_EX);
               if (getenv('BOOTGLY_SPEC_LEAK') === '1') {
                  chdir('/');
                  ini_set('zend.exception_ignore_args', '1');
               }

               yield assert(assertion: true, description: 'ran');
            });
            CASE);
         }
         file_put_contents("{$directory}/projects/Bootgly.projects.php", "<?php\nreturn ['App' => ['interfaces' => ['CLI']]];\n");
         file_put_contents(
            "{$app}/tests/autoboot.php",
            "<?php\nreturn new Bootgly\\ACI\\Tests\\Suites(directories: ['tests/One/', 'tests/Two/', 'tests/Isolated/']);\n"
         );
         // ! One file for the command line, by a path relative to where the
         //   runner is started, and another one named by php.ini
         foreach (['given', 'configured'] as $source) {
            file_put_contents("{$directory}/prepends/{$source}.php", "<?php\n\$GLOBALS['BOOTGLY_SPEC_PREPENDED'] = '{$source}';\n");
         }
         $given = '../../../prepends/given.php';
         file_put_contents("{$directory}/ini/zz-prepend.ini", "auto_prepend_file = \"{$directory}/prepends/configured.php\"\n");
         $scanned = (string) getenv('PHP_INI_SCAN_DIR');
         $configured = ['PHP_INI_SCAN_DIR' => "{$scanned}:{$directory}/ini"];

         $asserting = ['zend.assertions' => '1', 'bootgly.assertions' => '1', 'opcache.jit' => '0'];
         $bare = ['zend.assertions' => '-1', 'opcache.jit' => '0'];
         [, $ambientTuning] = $execute(
            ['-r', 'echo ini_get("opcache.jit_hot_func"), "/", ini_get("opcache.jit_hot_return"), "/", ini_get("opcache.jit_max_exit_counters");'],
            $clean
         );
         $defaultJitTuning = trim($ambientTuning);
         [$ambientHotFunc, $ambientHotReturn, $ambientMaxExits] = explode('/', $defaultJitTuning);
         $expect = static fn (string $suite, bool $child, null|string $prepended, bool $arguments, null|string $jitTuning = null): array => [
            'suite' => $suite, 'child' => $child, 'asserting' => true, 'prepended' => $prepended, 'arguments' => $arguments,
            'jit_tuning' => $jitTuning ?? $defaultJitTuning,
         ];

         // # 1. The assertions re-exec — both values of zend.exception_ignore_args: one of them is not php.ini's
         foreach (['0' => true, '1' => false] as $ignore => $arguments) {
            [$code, $suites, $report] = $probe(
               $bare + ['auto_prepend_file' => $given, 'zend.exception_ignore_args' => (string) $ignore],
               ['1']
            );
            yield assert(
               assertion: $code === 0 && $suites === [$expect('One', false, 'given', $arguments)],
               description: "the assertions re-exec keeps a relative auto_prepend_file and zend.exception_ignore_args={$ignore}: {$report}"
            );
         }

         // # 2. An empty value turns off the file php.ini names; without it, that file runs
         foreach (['the assertions re-exec' => [$bare, ['1'], false], '--parallel=2' => [$asserting, ['--parallel=2'], true]] as $name => [$settings, $command, $child]) {
            $names = $child ? ['Isolated', 'One', 'Two'] : ['One'];
            foreach (['configured' => [], 'none' => ['auto_prepend_file' => '']] as $source => $setting) {
               [$code, $suites, $report] = $probe(
                  $settings + $setting + ['zend.exception_ignore_args' => '0'],
                  $command,
                  $configured
               );
               $expected = [];
               foreach ($names as $suite) {
                  $expected[] = $expect($suite, $child, $source === 'none' ? null : $source, true);
               }
               yield assert(
                  assertion: $code === 0 && $suites === $expected,
                  description: "{$name} with a prepend file in php.ini and " . ($source === 'none' ? 'an empty auto_prepend_file' : 'no auto_prepend_file')
                     . " given runs {$source}: {$report}"
               );
            }
         }

         // # 3. Workers: they start in the project's directory, not in the caller's
         $settings = ['auto_prepend_file' => $given, 'zend.exception_ignore_args' => '0'];
         $pooled = [$expect('Isolated', true, 'given', true), $expect('One', true, 'given', true), $expect('Two', true, 'given', true)];
         foreach (['--parallel=2', '--shard=1/1 --parallel=2', '--parallel=2 --coverage --coverage-driver=nothing'] as $command) {
            [$code, $suites, $report] = $probe($asserting + $settings, explode(' ', $command));
            yield assert(
               assertion: $code === 0 && $suites === $pooled,
               description: "every worker of {$command} keeps both settings: {$report}"
            );
         }

         // # 4. A serial shard runs in the re-executed process itself
         [$code, $suites, $report] = $probe(
            $bare + ['auto_prepend_file' => "{$directory}/prepends/given.php"] + $settings,
            ['--shard=1/1']
         );
         yield assert(
            assertion: $code === 0
               && $suites === [$expect('Isolated', false, 'given', true), $expect('One', false, 'given', true), $expect('Two', false, 'given', true)],
            description: "a serial --shard keeps an absolute auto_prepend_file and zend.exception_ignore_args=0: {$report}"
         );

         // # 5. An isolated `JIT: false` child, started after a suite moved the
         //      process and hid the arguments: it gets what the run was given
         // ! The runner isolates a suite when its JIT is on. With no threshold
         //   it compiles nothing, so a miscompiled runner cannot fail this case
         $isolatedMaxExits = $ambientMaxExits === '16384' ? '24576' : '16384';
         $JIT = [
            'opcache.enable' => '1',
            'opcache.enable_cli' => '1',
            'opcache.jit' => 'tracing',
            'opcache.jit_buffer_size' => '64M',
            'opcache.jit_hot_func' => '0',
            'opcache.jit_hot_loop' => '0',
            'opcache.jit_hot_return' => '0',
            'opcache.jit_hot_side_exit' => '0',
            'opcache.jit_max_exit_counters' => $isolatedMaxExits,
         ];
         $options = [];
         foreach ($JIT as $setting => $value) {
            $options[] = '-d';
            $options[] = "{$setting}={$value}";
         }
         [, $capable] = $execute(
            [...$options, '-r', 'echo (function_exists("opcache_get_status") ? @opcache_get_status(false) : [])["jit"]["on"] ?? false ? "on" : "off";'],
            $clean
         );
         // ? Built without the JIT, or turned off by Xdebug or PCOV
         if (trim($capable) !== 'on') {
            yield (new Assertion(description: 'an isolated `JIT: false` child keeps both settings: the JIT cannot be turned on here'))->skip();
         }
         else {
            [$code, $suites, $report] = $probe($JIT + $asserting + $settings, [], ['BOOTGLY_SPEC_LEAK' => '1']);
            $isolatedJitTuning = "0/0/{$isolatedMaxExits}";
            yield assert(
               assertion: $code === 0
                  && $suites === [
                     $expect('Isolated', true, 'given', true, $isolatedJitTuning),
                     $expect('One', false, 'given', true, $isolatedJitTuning),
                     $expect('Two', false, 'given', false, $isolatedJitTuning),
                  ],
               description: "an isolated `JIT: false` child keeps both settings after a suite changed them for the runner: {$report}"
            );
         }

         // # 6. Non-ambient wrapper-supplied tracing-JIT tuning flags survive
         //      both assertions re-exec and parallel worker spawns
         $tunedHotFunc = $ambientHotFunc === '48' ? '49' : '48';
         $tunedHotReturn = $ambientHotReturn === '64' ? '65' : '64';
         $tunedMaxExits = $ambientMaxExits === '32768' ? '16384' : '32768';
         $tunedJitTuning = "{$tunedHotFunc}/{$tunedHotReturn}/{$tunedMaxExits}";
         $tuned = [
            'opcache.jit_hot_func' => $tunedHotFunc,
            'opcache.jit_hot_return' => $tunedHotReturn,
            'opcache.jit_max_exit_counters' => $tunedMaxExits,
         ];
         [$code, $suites, $report] = $probe($bare + $tuned + $settings, ['1']);
         yield assert(
            assertion: $code === 0 && $suites === [$expect('One', false, 'given', true, $tunedJitTuning)],
            description: "the assertions re-exec preserves JIT tuning directives: {$report}"
         );
         [$code, $suites, $report] = $probe($asserting + $tuned + $settings, ['--parallel=2']);
         yield assert(
            assertion: $code === 0
               && $suites === [
                  $expect('Isolated', true, 'given', true, $tunedJitTuning),
                  $expect('One', true, 'given', true, $tunedJitTuning),
                  $expect('Two', true, 'given', true, $tunedJitTuning),
               ],
            description: "parallel workers preserve JIT tuning directives: {$report}"
         );
      }
      finally {
         remove_recursively($directory);
      }
   }
);
