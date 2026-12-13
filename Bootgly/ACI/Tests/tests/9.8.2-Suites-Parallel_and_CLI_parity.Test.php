<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function array_merge;
use function array_values;
use function closedir;
use function count;
use function explode;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function ini_get;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function mkdir;
use function opendir;
use function proc_close;
use function proc_open;
use function readdir;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use function trim;
use function unlink;
use Generator;

use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites\Durations;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'TestCommand parallel pool, sharding, durations, crash recovery, fail-fast, and coverage export/merge parity',

   test: new Assertions(Case: function (): Generator {
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'proc_open unavailable'))->skip();
         return;
      }

      // ! Build a self-contained synthetic kit with 4 fast suites + optional failure/crash triggers
      $directory = Temporaries::reserve('parallel-e2e');
      $entry = "{$directory}/bootgly";
      $app = "{$directory}/projects/ParallelApp";
      $root = BOOTGLY_ROOT_DIR;

      $purge = static function (string $path) use (&$purge): void {
         if (is_dir($path) === false) {
            @unlink($path);
            return;
         }
         $Handle = @opendir($path);
         if ($Handle !== false) {
            while (($item = readdir($Handle)) !== false) {
               if ($item === '.' || $item === '..') {
                  continue;
               }
               $purge("{$path}/{$item}");
            }
            closedir($Handle);
         }
         @rmdir($path);
      };

      // ! Base sanitized environments
      $human = getenv();
      foreach ([...array_merge(...array_values(Agent::MARKERS)), 'AI_AGENT', 'BOOTGLY_AGENT_STDOUT_REDIRECTED', 'BOOTGLY_TTY', 'BOOTGLY_TEST_DEPTH', 'BOOTGLY_TEST_WORKER', 'BOOTGLY_TEST_WORKER_MODE', 'BOOTGLY_TEST_WORKER_COVERAGE', 'BOOTGLY_TEST_WORKER_STORAGE', 'BOOTGLY_STORAGE_DIR'] as $variable) {
         unset($human[$variable]);
      }
      $agent = $human;
      $agent['AI_AGENT'] = '1';

      $run = static function (array $arguments, array $environment, array $phpFlags = []) use ($entry, $app): array {
         $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0', ...$phpFlags, $entry, 'test', ...$arguments],
            $descriptors,
            $pipes,
            $app,
            $environment
         );
         if (is_resource($Process) === false) {
            return [-1, '', ''];
         }
         /** @var array<int, resource> $pipes */
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($Process);

         return [$code, $stdout, $stderr];
      };

      $parseJson = static function (string $stdout): null|array {
         $lines = explode("\n", trim($stdout));
         for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line !== '' && $line[0] === '{') {
               $decoded = json_decode($line, true);
               if (is_array($decoded)) {
                  return $decoded;
               }
            }
         }
         return null;
      };

      try {
         mkdir("{$app}/src", 0o700, true);
         foreach (['SuiteA', 'SuiteB', 'SuiteC', 'SuiteD'] as $name) {
            mkdir("{$app}/tests/{$name}", 0o700, true);
         }

         file_put_contents($entry, "<?php\n"
            . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
            . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
            . "(include '{$root}autoboot.php') || exit(1);\n");

         file_put_contents("{$directory}/projects/Bootgly.projects.php", "<?php\nreturn ['ParallelApp' => ['interfaces' => ['CLI']]];\n");

         file_put_contents("{$app}/src/Calc.php", "<?php\n"
            . "namespace ParallelApp;\n"
            . "class Calc {\n"
            . "   public static function add (int \$a, int \$b): int { return \$a + \$b; }\n"
            . "   public static function mul (int \$a, int \$b): int { return \$a * \$b; }\n"
            . "   public static function sub (int \$a, int \$b): int { return \$a - \$b; }\n"
            . "   public static function unused (): int { return 99; }\n"
            . "}\n");

         file_put_contents("{$app}/tests/autoboot.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Suites;\n"
            . "return new Suites(directories: [\n"
            . "   'tests/SuiteA/',\n"
            . "   'tests/SuiteB/',\n"
            . "   'tests/SuiteC/',\n"
            . "   'tests/SuiteD/',\n"
            . "]);\n");

         $suiteBootstrap = static fn (string $name): string => "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Suite;\n"
            . "return new Suite(\n"
            . "   autoBoot: __DIR__,\n"
            . "   autoInstance: true,\n"
            . "   autoReport: true,\n"
            . "   autoSummarize: true,\n"
            . "   exitOnFailure: true,\n"
            . "   suiteName: '{$name}',\n"
            . "   tests: ['1.1-case']\n"
            . ");\n";

         foreach (['SuiteA', 'SuiteB', 'SuiteC', 'SuiteD'] as $name) {
            file_put_contents("{$app}/tests/{$name}/autoboot.php", $suiteBootstrap($name));
         }

         file_put_contents("{$app}/tests/SuiteA/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "require_once dirname(__DIR__, 2) . '/src/Calc.php';\n"
            . "return new Test(description: 'SuiteA', test: new Assertions(Case: function (): Generator {\n"
            . "   if (getenv('CHECK_JIT_VALUE') === '1') {\n"
            . "      \$file = (string) getenv('JIT_PROBE_FILE');\n"
            . "      if (\$file !== '') { file_put_contents(\$file, (string) ini_get('opcache.jit')); }\n"
            . "   }\n"
            . "   if (getenv('POISON_SIGTERM') === '1' && function_exists('pcntl_signal')) {\n"
            . "      pcntl_signal(SIGTERM, static function (): void {});\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'add'))->expect(\\ParallelApp\\Calc::add(2, 3))->to->be(5)->assert();\n"
            . "   yield (new Assertion(description: 'storage isolated'))->expect(BOOTGLY_STORAGE_DIR !== '')->to->be(true)->assert();\n"
            . "}));\n");

         file_put_contents("{$app}/tests/SuiteB/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "require_once dirname(__DIR__, 2) . '/src/Calc.php';\n"
            . "return new Test(description: 'SuiteB', test: new Assertions(Case: function (): Generator {\n"
            . "   if (getenv('TRIGGER_CRASH') === '1') { exit(42); }\n"
            . "   if (getenv('TRIGGER_FAIL') === '1') {\n"
            . "      yield (new Assertion(description: 'forced fail'))->expect(1)->to->be(2)->assert();\n"
            . "      return;\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'mul'))->expect(\\ParallelApp\\Calc::mul(3, 4))->to->be(12)->assert();\n"
            . "   yield (new Assertion(description: 'optional skip'))->skip();\n"
            . "}));\n");

         file_put_contents("{$app}/tests/SuiteC/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "require_once dirname(__DIR__, 2) . '/src/Calc.php';\n"
            . "return new Test(description: 'SuiteC', test: new Assertions(Case: function (): Generator {\n"
            . "   if (getenv('POISON_SIGTERM') === '1' && function_exists('pcntl_signal_get_handler')) {\n"
            . "      yield (new Assertion(description: 'SIGTERM restored between suites'))->expect(pcntl_signal_get_handler(SIGTERM))->to->be(SIG_DFL)->assert();\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'sub'))->expect(\\ParallelApp\\Calc::sub(9, 4))->to->be(5)->assert();\n"
            . "}));\n");

         file_put_contents("{$app}/tests/SuiteD/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "return new Test(description: 'SuiteD', test: new Assertions(Case: function (): Generator {\n"
            . "   yield (new Assertion(description: 'ok'))->expect(true)->to->be(true)->assert();\n"
            . "   // @ Regression: nested `bootgly test` inside a parallel worker must never inherit BOOTGLY_TEST_WORKER\n"
            . "   if (getenv('NESTED_CHILD_GUARD') !== '1') {\n"
            . "      \$env = getenv();\n"
            . "      \$env['NESTED_CHILD_GUARD'] = '1';\n"
            . "      \$P = proc_open([PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0', '{$entry}', 'test', '4'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], \$p, '{$app}', \$env);\n"
            . "      \$out = is_resource(\$P) ? (string) stream_get_contents(\$p[1]) : '';\n"
            . "      if (is_resource(\$P)) { fclose(\$p[1]); fclose(\$p[2]); \$code = proc_close(\$P); } else { \$code = -1; }\n"
            . "      yield (new Assertion(description: 'nested bootgly test inside parallel worker exits cleanly'))\n"
            . "         ->expect(\$code === 0 && getenv('BOOTGLY_TEST_WORKER') === false)\n"
            . "         ->to->be(true)\n"
            . "         ->assert();\n"
            . "   }\n"
            . "}));\n");

         // @ 1) Strict Serial vs Parallel=2 parity in AI_AGENT=1 mode
         [$codeSerial, $outSerial] = $run([], $agent);
         [$codeParallel, $outParallel] = $run(['--parallel=2'], $agent);
         $jsonSerial = $parseJson($outSerial);
         $jsonParallel = $parseJson($outParallel);

         yield (new Assertion(description: 'serial and --parallel=2 return identical suites, cases, assertions, and skips'))
            ->expect(
               $codeSerial === 0 && $codeParallel === 0
               && $jsonSerial !== null && $jsonParallel !== null
               && $jsonSerial['result'] === 'passed' && $jsonParallel['result'] === 'passed'
               && $jsonSerial['suites'] === $jsonParallel['suites']
               && $jsonSerial['cases'] === $jsonParallel['cases']
               && $jsonSerial['assertions'] === $jsonParallel['assertions']
               && ($jsonSerial['skips'] ?? []) === ($jsonParallel['skips'] ?? [])
            )
            ->to->be(true)
            ->assert();

         // @ 2) Human mode --parallel=2 --durations=2 --durations-out + --durations-in
         $durationsFile = "{$directory}/durations.json";
         [$codeHuman, $outHuman, $errHuman] = $run([
            '--parallel=2',
            '--durations=2',
            "--durations-out={$durationsFile}",
         ], $human);

         yield (new Assertion(description: 'human --parallel=2 prints all 4 suites, slowest-suites profile, and PASSED verdict'))
            ->expect(
               $codeHuman === 0
               && str_contains($outHuman, 'SuiteA')
               && str_contains($outHuman, 'SuiteD')
               && str_contains($outHuman, 'Slowest 2 of 4 test suites')
               && str_contains($errHuman, '[test] PASSED — 4 suites: 0 failed, 0 skipped, 4 passed')
               && is_file($durationsFile)
               && count(Durations::read($durationsFile)->entries) === 4
            )
            ->to->be(true)
            ->assert();

         // @ 3) Sharding --shard=1/2 and --shard=2/2 with --durations-in
         [$codeS1, $outS1] = $run(['--shard=1/2', '--parallel=2', "--durations-in={$durationsFile}"], $agent);
         [$codeS2, $outS2] = $run(['--shard=2/2', '--parallel=2', "--durations-in={$durationsFile}"], $agent);
         $jsonS1 = $parseJson($outS1);
         $jsonS2 = $parseJson($outS2);

         yield (new Assertion(description: 'shards 1/2 and 2/2 partition all 4 suites disjointly with exact case/assertion sum'))
            ->expect(
               $codeS1 === 0 && $codeS2 === 0
               && $jsonS1 !== null && $jsonS2 !== null
               && $jsonS1['suites']['total'] === 4 && $jsonS2['suites']['total'] === 4
               && ($jsonS1['suites']['passed'] + $jsonS2['suites']['passed']) === 4
               && ($jsonS1['cases']['total'] + $jsonS2['cases']['total']) === $jsonSerial['cases']['total']
               && ($jsonS1['assertions'] + $jsonS2['assertions']) === $jsonSerial['assertions']
            )
            ->to->be(true)
            ->assert();

         // @ 4) Parallel worker crash recovery (sweeping mode replaces crashed slot and finishes remaining suites)
         [$codeCrash, $outCrash] = $run(['--parallel=2'], ['TRIGGER_CRASH' => '1'] + $agent);
         $jsonCrash = $parseJson($outCrash);
         yield (new Assertion(description: 'sweeping --parallel=2 survives a worker crash (exit 42), reports failure, and runs remaining suites'))
            ->expect(
               $codeCrash === 1
               && $jsonCrash !== null
               && $jsonCrash['result'] === 'failed'
               && $jsonCrash['suites']['total'] === 4
               && $jsonCrash['suites']['failed'] === 1
               && $jsonCrash['suites']['passed'] === 3
               && $jsonCrash['suites']['skipped'] === 0
            )
            ->to->be(true)
            ->assert();

         // @ 5) Parallel --fail-fast aborts remaining work and accounts for every registered suite
         [$codeFF, $outFF] = $run(['--parallel=2', '--fail-fast'], ['TRIGGER_FAIL' => '1'] + $agent);
         $jsonFF = $parseJson($outFF);
         yield (new Assertion(description: '--parallel=2 --fail-fast exits non-zero, reports the failure, and preserves suite total accounting'))
            ->expect(
               $codeFF === 1
               && $jsonFF !== null
               && $jsonFF['result'] === 'failed'
               && $jsonFF['suites']['total'] === 4
               && $jsonFF['suites']['failed'] >= 1
               && ($jsonFF['suites']['failed'] + $jsonFF['suites']['passed'] + $jsonFF['suites']['skipped']) === 4
               && isset($jsonFF['failures'][0]['message'])
            )
            ->to->be(true)
            ->assert();

         // @ 6) Sharded --coverage-export + standalone --coverage-merge
         //   (a) Native driver across --shard + --parallel=2 (always available, zero extensions)
         $nat1 = "{$directory}/nat-1.json";
         $nat2 = "{$directory}/nat-2.json";
         [$nc1] = $run(
            ['--shard=1/2', '--parallel=2', '--coverage-driver=native', "--coverage-export={$nat1}"],
            $human,
            ['-d', 'opcache.enable_cli=0']
         );
         [$nc2] = $run(
            ['--shard=2/2', '--parallel=2', '--coverage-driver=native', "--coverage-export={$nat2}"],
            $human,
            ['-d', 'opcache.enable_cli=0']
         );

         yield (new Assertion(description: 'sharded --parallel=2 --coverage-driver=native exports valid native snapshots'))
            ->expect(
               $nc1 === 0 && $nc2 === 0
               && is_file($nat1) && is_file($nat2)
               && Snapshot::read($nat1)->driver === 'native'
               && Snapshot::read($nat2)->driver === 'native'
            )
            ->to->be(true)
            ->assert();

         //   (b) Standalone --coverage-merge + --coverage-path + --coverage-floor
         //       (uses live PCOV --shard + --parallel=2 when ext-pcov is loaded,
         //       or deterministic Snapshot fixtures on extensionless hosts)
         $cov1 = "{$directory}/cov-1.json";
         $cov2 = "{$directory}/cov-2.json";
         if (extension_loaded('pcov')) {
            [$c1] = $run(
               ['--shard=1/2', '--parallel=2', '--coverage-driver=pcov', "--coverage-export={$cov1}"],
               $human,
               ['-d', 'pcov.enabled=1', "-d", "pcov.directory={$app}"]
            );
            [$c2] = $run(
               ['--shard=2/2', '--parallel=2', '--coverage-driver=pcov', "--coverage-export={$cov2}"],
               $human,
               ['-d', 'pcov.enabled=1', "-d", "pcov.directory={$app}"]
            );
         }
         else {
            $c1 = 0;
            $c2 = 0;
            (new Snapshot(driver: 'pcov', hits: ["{$app}/src/Calc.php" => [4 => 1, 5 => 1, 6 => 0, 7 => 0]], base: $directory))->write($cov1);
            (new Snapshot(driver: 'pcov', hits: ["{$app}/src/Calc.php" => [4 => 0, 5 => 0, 6 => 1, 7 => 0]], base: $directory))->write($cov2);
         }

         [$cmPass, $omPass, $emPass] = $run(
            [
               "--coverage-merge={$directory}/cov-*.json",
               "--coverage-path={$app}/src",
               '--coverage-floor=50',
               '--coverage-report=text',
            ],
            $human
         );
         [$cmFail, , $emFail] = $run(
            [
               "--coverage-merge={$directory}/cov-*.json",
               "--coverage-path={$app}/src",
               '--coverage-floor=99',
            ],
            $human
         );

         yield (new Assertion(description: 'sharded --coverage-export + standalone --coverage-merge passes floor 50% and fails floor 99%'))
            ->expect(
               $c1 === 0 && $c2 === 0
               && is_file($cov1) && is_file($cov2)
               && Snapshot::read($cov1)->driver === 'pcov'
               && $cmPass === 0
               && str_contains($emPass, '[test] PASSED — coverage merged')
               && str_contains($omPass, 'Calc.php')
               && $cmFail === 1
               && str_contains($emFail, 'below the floor of 99%')
            )
            ->to->be(true)
            ->assert();

         // @ 7) CLI flag validation refusals
         [$r1, , $er1] = $run(['--parallel=0'], $human);
         [$r2, , $er2] = $run(['--shard=3/2'], $human);
         [$r3, , $er3] = $run(['1', '--shard=1/2'], $human);
         [$r4, , $er4] = $run(['--durations=0'], $human);
         [$r5, , $er5] = $run(["--coverage-merge={$directory}/missing-*.json"], $human);
         [$r6, , $er6] = $run(["--coverage-merge={$cov1}", '--parallel=2'], $human);

         yield (new Assertion(description: 'invalid parallel, shard, durations, and coverage-merge combinations are refused upfront'))
            ->expect(
               $r1 === 1 && str_contains($er1, 'Invalid --parallel')
               && $r2 === 1 && str_contains($er2, 'Invalid --shard')
               && $r3 === 1 && str_contains($er3, '--shard cannot be combined')
               && $r4 === 1 && str_contains($er4, 'Invalid --durations')
               && $r5 === 1 && str_contains($er5, 'matched no files')
               && $r6 === 1 && str_contains($er6, 'drop execution flags')
            )
            ->to->be(true)
            ->assert();

         // @ 8) Signal disposition isolation across suites inside a single worker (and serial sweep)
         [$codeSig] = $run(['--parallel=1'], ['POISON_SIGTERM' => '1'] + $agent);
         yield (new Assertion(description: 'a custom SIGTERM handler installed in one suite is restored to SIG_DFL before the next suite runs'))
            ->expect($codeSig)
            ->to->be(0)
            ->assert();

         // @ 9) CMD-44: assertions re-exec preserves explicit `-d opcache.jit=0`
         $jitProbe = "{$directory}/jit-probe.txt";
         $jitCommand = [PHP_BINARY, '-d', 'zend.assertions=-1', '-d', 'opcache.jit=0', $entry, 'test', '1'];
         $jitPipes = [];
         $jitProcess = proc_open(
            $jitCommand,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $jitPipes,
            $app,
            ['CHECK_JIT_VALUE' => '1', 'JIT_PROBE_FILE' => $jitProbe] + $human
         );
         $jitCode = -1;
         if (is_resource($jitProcess)) {
            fclose($jitPipes[0]);
            stream_get_contents($jitPipes[1]);
            stream_get_contents($jitPipes[2]);
            fclose($jitPipes[1]);
            fclose($jitPipes[2]);
            $jitCode = proc_close($jitProcess);
         }
         $jitObserved = is_file($jitProbe) ? trim((string) file_get_contents($jitProbe)) : null;
         $jitExpected = ini_get('opcache.jit') === false
            ? ''
            : '0';

         yield (new Assertion(description: 'CMD-44: assertions re-exec under zend.assertions=-1 preserves -d opcache.jit=0'))
            ->expect(
               $jitCode === 0
               && ($jitObserved === $jitExpected || $jitObserved === 'disable')
            )
            ->to->be(true)
            ->assert();
      }
      finally {
         $purge($directory);
      }
   })
);
