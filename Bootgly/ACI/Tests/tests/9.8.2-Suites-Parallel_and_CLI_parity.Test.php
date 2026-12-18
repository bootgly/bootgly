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
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const SIGTERM;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function chmod;
use function clearstatcache;
use function closedir;
use function count;
use function ctype_digit;
use function explode;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function function_exists;
use function fwrite;
use function getenv;
use function ini_get;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function opendir;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function readdir;
use function readlink;
use function rmdir;
use function scandir;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strtolower;
use function symlink;
use function trim;
use function unlink;
use function usleep;
use Generator;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites\Durations;
use Bootgly\ACI\Tests\Suites\Workers;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'TestCommand parallel pool, sharding, durations, crash recovery, fail-fast, signal isolation, security guards, and coverage parity',

   test: new Assertions(Case: function (): Generator {
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'proc_open unavailable'))->skip();
         return;
      }

      // ! Build a self-contained synthetic kit with 4 fast suites + targeted failure/crash/signal triggers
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
      foreach ([
         ...array_merge(...array_values(Agent::MARKERS)),
         'AI_AGENT',
         'BOOTGLY_AGENT_STDOUT_REDIRECTED',
         'BOOTGLY_TTY',
         'BOOTGLY_TEST_DEPTH',
         'BOOTGLY_TEST_WORKER',
         'BOOTGLY_TEST_WORKER_SOCKET',
         'BOOTGLY_TEST_WORKER_MODE',
         'BOOTGLY_TEST_WORKER_COVERAGE',
         'BOOTGLY_TEST_WORKER_STORAGE',
         'BOOTGLY_STORAGE_DIR',
      ] as $variable) {
         unset($human[$variable]);
      }
      $agent = $human;
      $agent['AI_AGENT'] = '1';

      $run = static function (
         array $arguments,
         array $environment,
         array $phpFlags = [],
         null|string $cwd = null,
         null|string $stdin = null,
         null|string $launcher = null
      ) use ($entry, $app): array {
         $descriptors = [
            0 => $stdin === null ? ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'] : ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0', ...$phpFlags, $launcher ?? $entry, 'test', ...$arguments],
            $descriptors,
            $pipes,
            $cwd ?? $app,
            $environment
         );
         if (is_resource($Process) === false) {
            return [-1, '', ''];
         }
         /** @var array<int, resource> $pipes */
         if ($stdin !== null && isset($pipes[0]) && is_resource($pipes[0])) {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
         }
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

         $suiteBootstrap = static fn (string $name, string $extra = ''): string => "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Suite;\n"
            . $extra
            . "return new Suite(\n"
            . "   autoBoot: __DIR__,\n"
            . "   autoInstance: true,\n"
            . "   autoReport: true,\n"
            . "   autoSummarize: true,\n"
            . "   exitOnFailure: true,\n"
            . "   suiteName: '{$name}',\n"
            . "   tests: ['1.1-case']\n"
            . ");\n";

         file_put_contents("{$app}/tests/SuiteA/autoboot.php", $suiteBootstrap('SuiteA'));
         file_put_contents("{$app}/tests/SuiteB/autoboot.php", $suiteBootstrap('SuiteB'));
         file_put_contents(
            "{$app}/tests/SuiteC/autoboot.php",
            $suiteBootstrap(
               'SuiteC',
               "if (getenv('THROW_AUTOBOOT') === '1') { if (getenv('PRE_THROW_NOISE') === '1') { echo \"PRE_THROW_NOISE\\n\"; } throw new \\RuntimeException('BROKEN_BOOT_MARKER'); }\n"
            )
         );
         file_put_contents("{$app}/tests/SuiteD/autoboot.php", $suiteBootstrap('SuiteD'));

         $fdProbeCode = <<<'PHP'
   $fdProbe = (string) getenv('FD_PROBE_FILE');
   if ($fdProbe !== '') {
      $environ = is_readable('/proc/self/environ') ? (string) @file_get_contents('/proc/self/environ') : '';
      $hasTokenEnv = str_contains($environ, 'BOOTGLY_TEST_WORKER=');
      $childCode = '$u=[];if(is_readable("/proc/net/unix")){foreach(file("/proc/net/unix",FILE_IGNORE_NEW_LINES)?:[] as $l){$p=preg_split("/\\s+/",trim($l));if(is_array($p)&&isset($p[6])&&ctype_digit($p[6])){$u[$p[6]]=$p[7]??"";}}}foreach(scandir("/proc/self/fd")?:[] as $f){if(ctype_digit($f)&&(int)$f>2){$t=(string)@readlink("/proc/self/fd/$f");if(str_starts_with($t,"socket:")||str_starts_with($t,"pipe:")){$in=preg_match("/^socket:\\[(\\d+)\\]$/",$t,$m)?$m[1]:"";echo $t."\t".($in!==""?($u[$in]??""):"")."\n";}}}';
      $childTargets = [];
      $unixPaths = [];
      if (is_dir('/proc/self/fd')) {
         $P = proc_open([PHP_BINARY, '-r', $childCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
         if (is_resource($P)) {
            $raw = trim((string) stream_get_contents($p[1]));
            foreach ($raw === '' ? [] : explode("\n", $raw) as $entry) {
               $parts = explode("\t", $entry, 2);
               $childTargets[] = $parts[0];
               if (isset($parts[1]) && $parts[1] !== '') {
                  $unixPaths[$parts[0]] = $parts[1];
               }
            }
            fclose($p[1]); fclose($p[2]); proc_close($P);
         }
      }
      file_put_contents($fdProbe, json_encode(['suite' => '__SUITE__', 'token_in_env' => $hasTokenEnv, 'child_targets' => $childTargets, 'unix_paths' => $unixPaths, 'depth' => (string) getenv('BOOTGLY_TEST_DEPTH')]) . "\n", FILE_APPEND | LOCK_EX);
   }
PHP;
         $fdProbeA = str_replace('__SUITE__', 'SuiteA', $fdProbeCode);
         $fdProbeB = str_replace('__SUITE__', 'SuiteB', $fdProbeCode);

         file_put_contents("{$app}/tests/SuiteA/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "require_once dirname(__DIR__, 2) . '/src/Calc.php';\n"
            . "return new Test(description: 'SuiteA', test: new Assertions(Case: function (): Generator {\n"
            . "   \$storageProbe = (string) getenv('STORAGE_PROBE_FILE');\n"
            . "   if (\$storageProbe !== '') {\n"
            . "      file_put_contents(\$storageProbe, getmypid() . ':' . BOOTGLY_STORAGE_DIR . \"\\n\", FILE_APPEND | LOCK_EX);\n"
            . "      usleep(60_000);\n"
            . "   }\n"
            . $fdProbeA . "\n"
            . "   \$iniProbe = (string) getenv('CHECK_INI_FILE');\n"
            . "   if (\$iniProbe !== '') {\n"
            . "      file_put_contents(\$iniProbe, json_encode([\n"
            . "         'jit' => ini_get('opcache.jit'),\n"
            . "         'jit_buf' => ini_get('opcache.jit_buffer_size'),\n"
            . "         'mem' => ini_get('memory_limit'),\n"
            . "         'enable_cli' => ini_get('opcache.enable_cli'),\n"
            . "      ]));\n"
            . "   }\n"
            . "   if (getenv('POISON_STATE') === '1') {\n"
            . "      if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, static function (): void {}); }\n"
            . "      if (function_exists('pcntl_alarm')) { pcntl_alarm(5); }\n"
            . "      if (function_exists('pcntl_sigprocmask')) { pcntl_sigprocmask(SIG_BLOCK, [SIGTERM]); }\n"
            . "      if (function_exists('cli_set_process_title')) { @cli_set_process_title('bootgly-poisoned-title'); }\n"
            . "   }\n"
            . "   if (getenv('NON_UTF8_FAIL') === '1') {\n"
            . "      yield (new Assertion(description: \"non-utf8-\xFF\xFE-payload\"))->expect(1)->to->be(2)->assert();\n"
            . "      return;\n"
            . "   }\n"
            . "   if (getenv('FF_FAIL_FAST') === '1') {\n"
            . "      \$waitPid = (string) getenv('FF_CHILD_PID_FILE');\n"
            . "      if (\$waitPid !== '' && function_exists('pcntl_fork')) {\n"
            . "         \$deadline = microtime(true) + 2.0;\n"
            . "         while (is_file(\$waitPid) === false && microtime(true) < \$deadline) { usleep(20_000); }\n"
            . "      }\n"
            . "      else {\n"
            . "         usleep(100_000);\n"
            . "      }\n"
            . "      yield (new Assertion(description: 'deterministic fail-fast trigger'))->expect(1)->to->be(2)->assert();\n"
            . "      return;\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'add'))->expect(\\ParallelApp\\Calc::add(2, 3))->to->be(5)->assert();\n"
            . "   yield (new Assertion(description: 'storage present'))->expect(BOOTGLY_STORAGE_DIR !== '')->to->be(true)->assert();\n"
            . "}));\n");

         file_put_contents("{$app}/tests/SuiteB/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "require_once dirname(__DIR__, 2) . '/src/Calc.php';\n"
            . "return new Test(description: 'SuiteB', test: new Assertions(Case: function (): Generator {\n"
            . "   \$storageProbe = (string) getenv('STORAGE_PROBE_FILE');\n"
            . "   if (\$storageProbe !== '') {\n"
            . "      file_put_contents(\$storageProbe, getmypid() . ':' . BOOTGLY_STORAGE_DIR . \"\\n\", FILE_APPEND | LOCK_EX);\n"
            . "      usleep(60_000);\n"
            . "   }\n"
            . $fdProbeB . "\n"
            . "   if (getenv('TRIGGER_CRASH') === '1') {\n"
            . "      fwrite(STDOUT, 'PARTIAL_BEFORE_CRASH');\n"
            . "      exit(42);\n"
            . "   }\n"
            . "   if (getenv('TRIGGER_SIGKILL') === '1' && function_exists('posix_kill')) {\n"
            . "      \$orphanFile = (string) getenv('ORPHAN_PID_FILE');\n"
            . "      if (\$orphanFile !== '' && function_exists('pcntl_fork')) {\n"
            . "         \$child = pcntl_fork();\n"
            . "         if (\$child === 0) {\n"
            . "            if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, SIG_IGN); }\n"
            . "            \$tmp = \$orphanFile . '.tmp';\n"
            . "            file_put_contents(\$tmp, (string) getmypid());\n"
            . "            rename(\$tmp, \$orphanFile);\n"
            . "            sleep(15);\n"
            . "            exit(0);\n"
            . "         }\n"
            . "         if (\$child > 0) {\n"
            . "            \$wait = microtime(true) + 1.5;\n"
            . "            while (is_file(\$orphanFile) === false && microtime(true) < \$wait) { usleep(10_000); }\n"
            . "         }\n"
            . "      }\n"
            . "      posix_kill((int) getmypid(), SIGKILL);\n"
            . "   }\n"
            . "   if (getenv('FF_SLOW_SIBLING') === '1') {\n"
            . "      \$ffChildFile = (string) getenv('FF_CHILD_PID_FILE');\n"
            . "      if (\$ffChildFile !== '' && function_exists('pcntl_fork')) {\n"
            . "         \$child = pcntl_fork();\n"
            . "         if (\$child === 0) {\n"
            . "            if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, SIG_IGN); }\n"
            . "            \$tmp = \$ffChildFile . '.tmp';\n"
            . "            file_put_contents(\$tmp, (string) getmypid());\n"
            . "            rename(\$tmp, \$ffChildFile);\n"
            . "            sleep(15);\n"
            . "            exit(0);\n"
            . "         }\n"
            . "      }\n"
            . "      sleep(8);\n"
            . "   }\n"
            . "   if (getenv('HOLD_FOR_SIGNAL') === '1') {\n"
            . "      \$readyFile = (string) getenv('SIGNAL_READY_FILE');\n"
            . "      if (\$readyFile !== '') { file_put_contents(\$readyFile, (string) getmypid()); }\n"
            . "      sleep(6);\n"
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
            . "   if (getenv('POISON_STATE') === '1') {\n"
            . "      if (function_exists('pcntl_signal_get_handler') === false) {\n"
            . "         yield (new Assertion(description: 'pcntl unavailable for signal isolation check'))->skip();\n"
            . "      }\n"
            . "      else {\n"
            . "         \$remainingAlarm = function_exists('pcntl_alarm') ? pcntl_alarm(0) : 0;\n"
            . "         \$blocked = [];\n"
            . "         if (function_exists('pcntl_sigprocmask')) { pcntl_sigprocmask(SIG_SETMASK, [], \$blocked); }\n"
            . "         \$title = function_exists('cli_get_process_title') ? (string) cli_get_process_title() : '';\n"
            . "         yield (new Assertion(description: 'SIGTERM, alarm, sigprocmask, and process title restored between suites'))\n"
            . "            ->expect(\n"
            . "               pcntl_signal_get_handler(SIGTERM) === SIG_DFL\n"
            . "               && \$remainingAlarm === 0\n"
            . "               && in_array(SIGTERM, \$blocked, true) === false\n"
            . "               && \$title !== 'bootgly-poisoned-title'\n"
            . "            )\n"
            . "            ->to->be(true)\n"
            . "            ->assert();\n"
            . "      }\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'sub'))->expect(\\ParallelApp\\Calc::sub(9, 4))->to->be(5)->assert();\n"
            . "}));\n");

         file_put_contents("{$app}/tests/SuiteD/1.1-case.Test.php", "<?php\n"
            . "use Bootgly\\ACI\\Tests\\Assertion;\n"
            . "use Bootgly\\ACI\\Tests\\Assertions;\n"
            . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "return new Test(description: 'SuiteD', test: new Assertions(Case: function (): Generator {\n"
            . "   \$plantDir = (string) getenv('PLANT_DURATIONS_DIR');\n"
            . "   if (\$plantDir !== '' && is_dir(\$plantDir) === false) { @mkdir(\$plantDir, 0o700, true); }\n"
            . "   if (getenv('POISON_STATE') === '1' && function_exists('pcntl_signal_get_handler')) {\n"
            . "      \$remainingAlarm = function_exists('pcntl_alarm') ? pcntl_alarm(0) : 0;\n"
            . "      \$title = function_exists('cli_get_process_title') ? (string) cli_get_process_title() : '';\n"
            . "      yield (new Assertion(description: 'SuiteD also sees clean signal/alarm/title state'))\n"
            . "         ->expect(pcntl_signal_get_handler(SIGTERM) === SIG_DFL && \$remainingAlarm === 0 && \$title !== 'bootgly-poisoned-title')\n"
            . "         ->to->be(true)\n"
            . "         ->assert();\n"
            . "   }\n"
            . "   yield (new Assertion(description: 'ok'))->expect(true)->to->be(true)->assert();\n"
            . "   // @ Regression: nested `bootgly test` inside a parallel worker must never inherit worker env or lose depth headroom\n"
            . "   if (getenv('NESTED_CHILD_GUARD') !== '1') {\n"
            . "      \$env = getenv();\n"
            . "      \$env['NESTED_CHILD_GUARD'] = '1';\n"
            . "      \$P = proc_open([PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0', '{$entry}', 'test', '4'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], \$p, '{$app}', \$env);\n"
            . "      if (is_resource(\$P)) { stream_get_contents(\$p[1]); fclose(\$p[1]); fclose(\$p[2]); \$code = proc_close(\$P); } else { \$code = -1; }\n"
            . "      yield (new Assertion(description: 'nested bootgly test inside parallel worker exits cleanly'))\n"
            . "         ->expect(\$code === 0 && getenv('BOOTGLY_TEST_WORKER') === false && getenv('BOOTGLY_TEST_WORKER_SOCKET') === false)\n"
            . "         ->to->be(true)\n"
            . "         ->assert();\n"
            . "   }\n"
            . "}));\n");

         // @ 1) Strict Serial vs Parallel=2 parity + storage isolation + zero control FD/token leak + depth headroom + --parallel=auto
         $hostTargets = [];
         if (is_dir('/proc/self/fd')) {
            foreach (scandir('/proc/self/fd') ?: [] as $fdName) {
               if (ctype_digit($fdName) && (int) $fdName > 2) {
                  $target = (string) @readlink("/proc/self/fd/{$fdName}");
                  if (str_starts_with($target, 'socket:') || str_starts_with($target, 'pipe:')) {
                     $hostTargets[] = $target;
                  }
               }
            }
         }
         $storageProbe = "{$directory}/storage-probe.txt";
         $fdProbe = "{$directory}/fd-probe.json";
         [$codeSerial, $outSerial] = $run([], $agent);
         [$codeParallel, $outParallel] = $run(
            ['--parallel=2'],
            ['STORAGE_PROBE_FILE' => $storageProbe, 'FD_PROBE_FILE' => $fdProbe] + $agent
         );
         [$codeAuto, $outAuto] = $run(['--parallel=auto'], $agent);
         $jsonSerial = $parseJson($outSerial);
         $jsonParallel = $parseJson($outParallel);
         $jsonAuto = $parseJson($outAuto);

         $storageLines = is_file($storageProbe) ? array_filter(explode("\n", trim((string) file_get_contents($storageProbe)))) : [];
         $slotDirs = [];
         foreach ($storageLines as $line) {
            [, $dir] = explode(':', $line, 2);
            $slotDirs[$dir] = true;
         }
         $defaultStorage = "{$directory}/storage/";
         $isolatedStorage = count($slotDirs) >= 2 && isset($slotDirs[$defaultStorage]) === false;
         $fdLines = is_file($fdProbe) ? array_filter(explode("\n", trim((string) file_get_contents($fdProbe)))) : [];
         $fdBySuite = [];
         foreach ($fdLines as $fdLine) {
            $row = json_decode($fdLine, true);
            if (is_array($row) && is_string($row['suite'] ?? null)) {
               $fdBySuite[$row['suite']] = $row;
            }
         }
         $fdBothClean = isset($fdBySuite['SuiteA'], $fdBySuite['SuiteB']);
         $hasXdebug = extension_loaded('xdebug');
         $leakedBySuite = [];
         foreach (['SuiteA', 'SuiteB'] as $probedSuite) {
            $row = $fdBySuite[$probedSuite] ?? null;
            if (is_array($row) === false || is_array($row['child_targets'] ?? null) === false) {
               $fdBothClean = false;
               $leakedBySuite[$probedSuite] = ['probe-missing'];
               continue;
            }
            $unixPaths = is_array($row['unix_paths'] ?? null) ? $row['unix_paths'] : [];
            $leaked = [];
            foreach (array_diff($row['child_targets'], $hostTargets) as $target) {
               if (is_string($target) === false) {
                  continue;
               }
               $unixPath = is_string($unixPaths[$target] ?? null) ? $unixPaths[$target] : '';
               // ? Workers control sockets live under the temporary parallel
               //   workspace (ending in `/c.sock`) and pipes never belong here.
               //   Xdebug 3.5+ opens an abstract Linux control socket
               //   (`@xdebug-ctrl.<pid>`) per PHP process without SOCK_CLOEXEC;
               //   filter only those explicitly identified Xdebug sockets.
               if (
                  $hasXdebug
                  && str_starts_with($target, 'socket:')
                  && $unixPath !== ''
                  && str_contains(strtolower($unixPath), 'xdebug')
                  && str_contains($unixPath, '/c.sock') === false
                  && str_contains($unixPath, $directory) === false
                  && str_contains($unixPath, 'bootgly-tests-') === false
               ) {
                  continue;
               }
               $leaked[] = $unixPath !== '' ? "{$target}({$unixPath})" : $target;
            }
            $leakedBySuite[$probedSuite] = $leaked;
            if (($row['token_in_env'] ?? true) !== false || $leaked !== [] || ($row['depth'] ?? '') !== '1') {
               $fdBothClean = false;
            }
         }

         yield (new Assertion(
            description: 'serial, --parallel=2, and --parallel=auto match identically with isolated storage, zero control FD/token leak in both slots, and preserved depth',
            fallback: 'Block 1 details: ' . json_encode([
               'codes' => [$codeSerial, $codeParallel, $codeAuto],
               'isolatedStorage' => $isolatedStorage,
               'slotDirs' => array_keys($slotDirs),
               'leakedBySuite' => $leakedBySuite,
               'fdBySuite' => $fdBySuite,
            ])
         ))
            ->expect(
               $codeSerial === 0 && $codeParallel === 0 && $codeAuto === 0
               && $jsonSerial !== null && $jsonParallel !== null && $jsonAuto !== null
               && $jsonSerial['result'] === 'passed' && $jsonParallel['result'] === 'passed' && $jsonAuto['result'] === 'passed'
               && $jsonSerial['suites'] === $jsonParallel['suites']
               && $jsonSerial['cases'] === $jsonParallel['cases']
               && $jsonSerial['assertions'] === $jsonParallel['assertions']
               && ($jsonSerial['skips'] ?? []) === ($jsonParallel['skips'] ?? [])
               && $isolatedStorage
               && $fdBothClean
            )
            ->to->be(true)
            ->assert();

         // @ 2) Human mode --parallel=2 --durations=2 --durations-out + preserved 1-based Suite::separate() index + serial sharded durations + runtime write failure honesty
         $durationsFile = "{$directory}/durations.json";
         $serialDurFile = "{$directory}/serial-durations.json";
         [$codeHuman, $outHuman, $errHuman] = $run([
            '--parallel=2',
            '--output=case',
            '--durations=2',
            "--durations-out={$durationsFile}",
         ], $human);

         [$codeSerialShard, $outSerialShard] = $run([
            '--shard=1/2',
            '--durations=2',
            "--durations-out={$serialDurFile}",
         ], $human);

         yield (new Assertion(description: 'human --parallel=2 prints preserved 1-based suite indices (never (0)), slowest-suites profile, and serial --shard durations works'))
            ->expect(
               $codeHuman === 0
               && str_contains($outHuman, '(0)') === false
               && str_contains($outHuman, 'SuiteA')
               && str_contains($outHuman, 'SuiteD')
               && str_contains($outHuman, 'Slowest 2 of 4 test suites')
               && str_contains($errHuman, '[test] PASSED — 4 suites: 0 failed, 0 skipped, 4 passed')
               && is_file($durationsFile)
               && count(Durations::read($durationsFile)->entries) === 4
               && $codeSerialShard === 0
               && str_contains($outSerialShard, 'Slowest 2 of 2 test suites')
               && is_file($serialDurFile)
               && count(Durations::read($serialDurFile)->entries) === 2
            )
            ->to->be(true)
            ->assert();

         // @ Runtime --durations-out write failure produces honest FAILED verdict in BOTH human and AI_AGENT=1 modes
         $plantedHuman = "{$directory}/planted-human.json";
         $plantedAgent = "{$directory}/planted-agent.json";
         [$codePlantH, , $errPlantH] = $run(
            ["--durations-out={$plantedHuman}"],
            ['PLANT_DURATIONS_DIR' => $plantedHuman] + $human
         );
         [$codePlantA, $outPlantA] = $run(
            ["--durations-out={$plantedAgent}"],
            ['PLANT_DURATIONS_DIR' => $plantedAgent] + $agent
         );
         $jsonPlantA = $parseJson($outPlantA);

         yield (new Assertion(description: 'runtime --durations-out write failure reports FAILED (durations failed) in human mode and result=failed in AI_AGENT=1'))
            ->expect(
               $codePlantH === 1
               && str_contains($errPlantH, '[test] FAILED')
               && str_contains($errPlantH, 'durations failed')
               && str_contains($errPlantH, 'PASSED') === false
               && str_contains($errPlantH, 'coverage failed') === false
               && $codePlantA === 1
               && $jsonPlantA !== null
               && $jsonPlantA['result'] === 'failed'
            )
            ->to->be(true)
            ->assert();

         // @ 3) Sharding --shard=1/2 and --shard=2/2 with --durations-in: disjoint suite identities + exact skip accounting + empty shard coverage parity
         [$codeS1, $outS1] = $run(['--shard=1/2', '--parallel=2', "--durations-in={$durationsFile}"], $agent);
         [$codeS2, $outS2] = $run(['--shard=2/2', '--parallel=2', "--durations-in={$durationsFile}"], $agent);
         $jsonS1 = $parseJson($outS1);
         $jsonS2 = $parseJson($outS2);

         // Also verify human output lists disjoint suite names across shards 1/2 and 2/2
         [$codeS1H, $outS1H] = $run(['--shard=1/2', '--parallel=2', "--durations-in={$durationsFile}"], $human);
         [$codeS2H, $outS2H] = $run(['--shard=2/2', '--parallel=2', "--durations-in={$durationsFile}"], $human);
         $suitesIn1 = [];
         $suitesIn2 = [];
         foreach (['SuiteA', 'SuiteB', 'SuiteC', 'SuiteD'] as $suiteName) {
            if (str_contains($outS1H, $suiteName)) {
               $suitesIn1[] = $suiteName;
            }
            if (str_contains($outS2H, $suiteName)) {
               $suitesIn2[] = $suiteName;
            }
         }
         $unionSuites = array_values(array_unique([...$suitesIn1, ...$suitesIn2]));
         sort($unionSuites);

         yield (new Assertion(description: 'shards 1/2 and 2/2 run disjoint suite sets summing to all 4 suites with exact skipped counts'))
            ->expect(
               $codeS1 === 0 && $codeS2 === 0 && $codeS1H === 0 && $codeS2H === 0
               && $jsonS1 !== null && $jsonS2 !== null
               && $jsonS1['suites']['total'] === 4 && $jsonS2['suites']['total'] === 4
               && $jsonS1['suites']['skipped'] === (4 - $jsonS1['suites']['passed'])
               && $jsonS2['suites']['skipped'] === (4 - $jsonS2['suites']['passed'])
               && ($jsonS1['suites']['passed'] + $jsonS2['suites']['passed']) === 4
               && ($jsonS1['cases']['total'] + $jsonS2['cases']['total']) === $jsonSerial['cases']['total']
               && ($jsonS1['assertions'] + $jsonS2['assertions']) === $jsonSerial['assertions']
               && array_intersect($suitesIn1, $suitesIn2) === []
               && $unionSuites === ['SuiteA', 'SuiteB', 'SuiteC', 'SuiteD']
            )
            ->to->be(true)
            ->assert();

         // @ Empty shard (--shard=5/5 with 4 suites) parity between serial and parallel under coverage gate
         $emptyExport = "{$directory}/empty-shard.json";
         [$codeEmptySer, , $errEmptySer] = $run(
            ['--shard=5/5', '--coverage-driver=native', '--coverage-floor=1'],
            $human,
            ['-d', 'opcache.enable_cli=0']
         );
         [$codeEmptyPar, , $errEmptyPar] = $run(
            ['--shard=5/5', '--parallel=2', '--coverage-driver=native', '--coverage-floor=1', "--coverage-export={$emptyExport}"],
            $human,
            ['-d', 'opcache.enable_cli=0']
         );
         yield (new Assertion(description: 'empty shard --shard=5/5 fails coverage floor consistently in both serial and parallel modes'))
            ->expect(
               $codeEmptySer === 1 && $codeEmptyPar === 1
               && str_contains($errEmptySer, 'no executable statement was measured')
               && str_contains($errEmptyPar, 'no executable statement was measured')
               && is_file($emptyExport)
               && Snapshot::read($emptyExport)->hits === []
            )
            ->to->be(true)
            ->assert();

         // @ 4) Crash recovery: coverage-loss detection, no green checkmark on exit(42), SIGKILL non-salvage + grandchild cleanup, uncaught autoboot exception, non-UTF-8 failure encoding
         [$codeCrashCov, $outCrashCov, $errCrashCov] = $run(
            ['--parallel=2', '--coverage-driver=native'],
            ['TRIGGER_CRASH' => '1'] + $agent,
            ['-d', 'opcache.enable_cli=0']
         );
         $jsonCrashCov = $parseJson($outCrashCov);

         [$codeCrashHuman, $outCrashHuman, $errCrashHuman] = $run(
            ['--parallel=2'],
            ['TRIGGER_CRASH' => '1'] + $human
         );

         yield (new Assertion(description: 'worker exit(42) flags coverage loss in AI_AGENT=1 and prints red crash diagnostic (never green checkmark) in human mode'))
            ->expect(
               $codeCrashCov === 1
               && $jsonCrashCov !== null
               && $jsonCrashCov['result'] === 'failed'
               && $jsonCrashCov['suites']['failed'] === 1
               && $jsonCrashCov['suites']['passed'] === 3
               && $jsonCrashCov['suites']['skipped'] === 0
               && ($jsonCrashCov['coverage']['gate'] ?? null) === 'failed'
               && str_contains($errCrashCov, 'before exporting its coverage snapshot')
               && $codeCrashHuman === 1
               && str_contains($outCrashHuman, 'worker crashed')
               && str_contains($outCrashHuman, 'exited abruptly')
               && str_contains($outCrashHuman, '✓ (2)') === false
               && str_contains($errCrashHuman, '1 failed, 0 skipped, 3 passed')
            )
            ->to->be(true)
            ->assert();

         if (function_exists('posix_kill')) {
            $orphanPidFile = "{$directory}/orphan-pid.txt";
            [$codeKill, $outKill, $errKill] = $run(
               ['--parallel=2'],
               ['TRIGGER_SIGKILL' => '1', 'ORPHAN_PID_FILE' => $orphanPidFile] + $human
            );
            $orphanPid = is_file($orphanPidFile) ? (int) trim((string) file_get_contents($orphanPidFile)) : 0;
            usleep(100_000);
            $canFork = function_exists('pcntl_fork');
            $orphanDead = $canFork
               ? ($orphanPid > 0 && posix_kill($orphanPid, 0) === false)
               : true;

            yield (new Assertion(description: 'SIGKILL non-salvaged worker crash renders signal diagnostic, replaces worker, and reaps process-group grandchild'))
               ->expect(
                  $codeKill === 1
                  && str_contains($outKill, 'worker crashed')
                  && str_contains($outKill, 'killed by signal')
                  && str_contains($errKill, '1 failed, 0 skipped, 3 passed')
                  && $orphanDead
               )
               ->to->be(true)
               ->assert();
         }

         [$codeBootH, $outBootH] = $run(['--parallel=2', '--view=heatmap'], ['THROW_AUTOBOOT' => '1'] + $human);
         [$codeBootC, $outBootC] = $run(['--parallel=2', '--output=case'], ['THROW_AUTOBOOT' => '1', 'PRE_THROW_NOISE' => '1'] + $human);
         [$codeUtf8, $outUtf8] = $run(['--parallel=2'], ['NON_UTF8_FAIL' => '1'] + $agent);
         $jsonUtf8 = $parseJson($outUtf8);

         yield (new Assertion(description: 'uncaught autoboot exceptions surface with red ✘ header even after pre-throw stdout and non-UTF-8 failures encode cleanly'))
            ->expect(
               $codeBootH === 1 && str_contains($outBootH, 'BROKEN_BOOT_MARKER')
               && $codeBootC === 1
               && str_contains($outBootC, 'PRE_THROW_NOISE')
               && str_contains($outBootC, '(3)')
               && str_contains($outBootC, '✘')
               && str_contains($outBootC, 'BROKEN_BOOT_MARKER')
               && $codeUtf8 === 1
               && $jsonUtf8 !== null
               && $jsonUtf8['result'] === 'failed'
               && $jsonUtf8['suites']['failed'] === 1
               && $jsonUtf8['suites']['passed'] === 3
            )
            ->to->be(true)
            ->assert();

         // @ 5) Deterministic --parallel=2 --fail-fast: aborts slow sibling & SIGTERM-ignoring grandchild < 4.5s, accounts in-flight skipped, skips partial coverage export
         $ffChildPidFile = "{$directory}/ff-child-pid.txt";
         $ffExport = "{$directory}/ff-partial.json";
         $ffStart = microtime(true);
         [$codeFF, $outFF, $errFF] = $run(
            ['--parallel=2', '--fail-fast', '--coverage-driver=native', "--coverage-export={$ffExport}"],
            ['FF_FAIL_FAST' => '1', 'FF_SLOW_SIBLING' => '1', 'FF_CHILD_PID_FILE' => $ffChildPidFile] + $agent,
            ['-d', 'opcache.enable_cli=0']
         );
         $ffElapsed = microtime(true) - $ffStart;
         $jsonFF = $parseJson($outFF);
         $ffChildPid = is_file($ffChildPidFile) ? (int) trim((string) file_get_contents($ffChildPidFile)) : 0;
         usleep(100_000);
         $ffChildDead = (function_exists('pcntl_fork') && function_exists('posix_kill'))
            ? ($ffChildPid > 0 && posix_kill($ffChildPid, 0) === false)
            : true;

         [$codeFFH, , $errFFH] = $run(
            ['--parallel=2', '--fail-fast'],
            ['FF_FAIL_FAST' => '1', 'FF_SLOW_SIBLING' => '1'] + $human
         );

         yield (new Assertion(description: '--parallel=2 --fail-fast aborts in-flight worker + SIGTERM-ignoring grandchild quickly, skips >= 2 suites, and withholds partial coverage'))
            ->expect(
               $codeFF === 1
               && $ffElapsed < 4.5
               && $ffChildDead
               && $jsonFF !== null
               && $jsonFF['result'] === 'failed'
               && $jsonFF['suites']['total'] === 4
               && $jsonFF['suites']['failed'] === 1
               && $jsonFF['suites']['skipped'] >= 2
               && ($jsonFF['suites']['failed'] + $jsonFF['suites']['passed'] + $jsonFF['suites']['skipped']) === 4
               && str_contains($errFF, 'skipped because parallel workers were aborted by --fail-fast')
               && is_file($ffExport) === false
               && $codeFFH === 1
               && str_contains($errFFH, '[test] FAILED — 4 suites: 1 failed, 3 skipped, 0 passed')
            )
            ->to->be(true)
            ->assert();

         // @ 6) Sharded --coverage-export + standalone --coverage-merge (Native CSV + PCOV 70% union proof + nothing gate refusal + symlink report refusal)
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
         [$ncMerge, , $ecMerge] = $run(["--coverage-merge={$nat1},{$nat2}"], $human);
         [$ncDirect, $ocDirect] = $run(
            ['--parallel=2', '--coverage', '--coverage-driver=native'],
            $human,
            ['-d', 'opcache.enable_cli=0']
         );

         $SnapNat1 = is_file($nat1) ? Snapshot::read($nat1) : null;
         $SnapNat2 = is_file($nat2) ? Snapshot::read($nat2) : null;

         yield (new Assertion(description: 'Native parallel export records included files, merges via CSV, and direct --parallel=2 --coverage works'))
            ->expect(
               $nc1 === 0 && $nc2 === 0 && $ncMerge === 0 && $ncDirect === 0
               && $SnapNat1 !== null && $SnapNat2 !== null
               && $SnapNat1->driver === 'native' && $SnapNat2->driver === 'native'
               && $SnapNat1->included !== [] && $SnapNat2->included !== []
               && str_contains($ecMerge, '[test] PASSED — coverage merged')
               && str_contains($ocDirect, 'TOTAL')
            )
            ->to->be(true)
            ->assert();

         //   (b) Standalone --coverage-merge floor 70% (each shard alone fails 70%, union 75% passes!)
         $cov1 = "{$directory}/cov-1.json";
         $cov2 = "{$directory}/cov-2.json";
         if (extension_loaded('pcov')) {
            [$c1] = $run(
               ['--shard=1/2', '--parallel=2', '--coverage-driver=pcov', "--coverage-export={$cov1}"],
               $human,
               ['-d', 'pcov.enabled=1', '-d', "pcov.directory={$app}"]
            );
            [$c2] = $run(
               ['--shard=2/2', '--parallel=2', '--coverage-driver=pcov', "--coverage-export={$cov2}"],
               $human,
               ['-d', 'pcov.enabled=1', '-d', "pcov.directory={$app}"]
            );
         }
         else {
            $c1 = 0;
            $c2 = 0;
            (new Snapshot(driver: 'pcov', hits: ["{$app}/src/Calc.php" => [4 => 1, 5 => 1, 6 => 0, 7 => 0]], base: $directory))->write($cov1);
            (new Snapshot(driver: 'pcov', hits: ["{$app}/src/Calc.php" => [4 => 0, 5 => 0, 6 => 1, 7 => 0]], base: $directory))->write($cov2);
         }

         [$cmSingle1] = $run(["--coverage-merge={$cov1}", "--coverage-path={$app}/src", '--coverage-floor=70'], $human);
         [$cmSingle2] = $run(["--coverage-merge={$cov2}", "--coverage-path={$app}/src", '--coverage-floor=70'], $human);
         [$cmPass, $omPass, $emPass] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-path={$app}/src", '--coverage-floor=70', '--coverage-report=text'],
            $human
         );
         [$cmPassAgent, $omPassAgent] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-path={$app}/src", '--coverage-floor=70'],
            $agent
         );
         $jsonMergeAgent = $parseJson($omPassAgent);
         [$cmFail, , $emFail] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-path={$app}/src", '--coverage-floor=99'],
            $human
         );

         $nothingSnap = "{$directory}/nothing.json";
         (new Snapshot(driver: 'nothing', hits: [], base: $directory))->write($nothingSnap);
         [$cmNothingGate, , $emNothingGate] = $run(["--coverage-merge={$nothingSnap}", '--coverage-floor=10'], $human);

         $reportLink = "{$directory}/report-link.xml";
         @symlink("{$directory}/target.xml", $reportLink);
         $reportOut = "{$directory}/report-out.xml";
         $reportDirTarget = "{$directory}/report-dir-target";
         @mkdir($reportDirTarget, 0o700);
         [$cmSymlinkReport, , $emSymlinkReport] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-report=clover:{$reportLink}"],
            $human
         );
         [$cmFileUriReport, , $emFileUriReport] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-report=clover:file://{$reportLink}"],
            $human
         );
         [$cmFilterUriReport, , $emFilterUriReport] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-report=clover:php://filter/resource={$reportLink}"],
            $human
         );
         [$cmValidReport] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-report=clover:{$reportOut}"],
            $human
         );
         [$cmDirReport, , $emDirReport] = $run(
            ["--coverage-merge={$directory}/cov-*.json", "--coverage-report=clover:{$reportDirTarget}"],
            $human
         );
         clearstatcache(true, $reportOut);
         $reportModeOk = is_file($reportOut)
            && str_contains((string) file_get_contents($reportOut), '<coverage')
            && (DIRECTORY_SEPARATOR === '\\' || ((fileperms($reportOut) & 0o777) === 0o600));

         yield (new Assertion(description: 'merged union passes floor 70% while shards fail 70%; persist() writes 0600 clover and refuses symlink/dir/URI bypasses'))
            ->expect(
               $c1 === 0 && $c2 === 0
               && $cmSingle1 === 1 && $cmSingle2 === 1
               && $cmPass === 0
               && str_contains($emPass, '[test] PASSED — coverage merged')
               && str_contains($omPass, 'Calc.php')
               && $cmPassAgent === 0 && $jsonMergeAgent !== null && $jsonMergeAgent['result'] === 'passed'
               && $cmFail === 1 && str_contains($emFail, 'below the floor of 99%')
               && $cmNothingGate === 1 && str_contains($emNothingGate, 'nothing driver')
               && $cmSymlinkReport === 1 && str_contains($emSymlinkReport, 'symlink')
               && $cmFileUriReport === 1 && str_contains($emFileUriReport, 'only allows')
               && $cmFilterUriReport === 1 && str_contains($emFilterUriReport, 'only allows')
               && $cmValidReport === 0 && $reportModeOk
               && $cmDirReport === 1 && str_contains($emDirReport, 'the report could not be written to')
            )
            ->to->be(true)
            ->assert();

         // @ 7) CLI flag refusals, --durations-in missing vs corrupt, ACI worker exemption, and Workers security/redaction contract
         $corruptDur = "{$directory}/corrupt-dur.json";
         file_put_contents($corruptDur, '{"version":999,"durations":{}}');
         $existingDir = "{$directory}/existing-dir";
         @mkdir($existingDir, 0o700);
         $worldDir = "{$directory}/world-dir";
         @mkdir($worldDir, 0o777);
         @chmod($worldDir, 0o777);
         $wsLink = "{$directory}/ws-link";
         @symlink($existingDir, $wsLink);

         [$r1, , $er1] = $run(['--parallel=0'], $human);
         [$r2, , $er2] = $run(['--shard=3/2'], $human);
         [$r3, , $er3] = $run(['1', '--shard=1/2'], $human);
         [$r4, , $er4] = $run(['--durations=0'], $human);
         [$r5, , $er5] = $run(["--coverage-merge={$directory}/missing-*.json"], $human);
         [$r6, , $er6] = $run(["--coverage-merge={$cov1}", '--parallel=2'], $human);
         [$r7, , $er7] = $run(["--durations-in={$directory}/absent-dur.json", '1'], $human);
         [$r8, , $er8] = $run(["--durations-in={$corruptDur}"], $human);
         [$r9, , $er9] = $run(["--durations-out={$existingDir}"], $human);
         [$r10, , $er10] = $run(["--coverage-export={$existingDir}"], $human);

         // @ ACI/autoboot.php skips agent stdout wrapper when BOOTGLY_TEST_WORKER=1,
         //   and STILL activates it when BOOTGLY_TEST_WORKER= (blank string)
         [$wExemptCode] = $run([], ['BOOTGLY_TEST_WORKER' => '1'] + $agent, [], $app, "QUIT\n");
         [$wBlankCode, $wBlankOut] = $run(['1'], ['BOOTGLY_TEST_WORKER' => ''] + $agent);
         $wBlankJson = $parseJson($wBlankOut);

         $wsGuardsOk = true;
         $badWorkspaces = ['/', '/.', '/..', $wsLink, "{$wsLink}/."];
         if (DIRECTORY_SEPARATOR !== '\\') {
            $badWorkspaces[] = $worldDir;
         }
         foreach ($badWorkspaces as $badWs) {
            try {
               new Workers(1, true, $badWs, $app, [PHP_BINARY], ['SECRET_TOKEN' => 'super-secret-value']);
               $wsGuardsOk = false;
            }
            catch (InvalidArgumentException) {
               // expected
            }
         }
         $Pool = new Workers(1, true, $existingDir, $app, [PHP_BINARY], ['SECRET_TOKEN' => 'super-secret-value']);
         $debugInfo = $Pool->__debugInfo();
         $redacted = str_contains((string) json_encode($debugInfo), 'super-secret-value') === false;

         yield (new Assertion(description: 'CLI refusals, ACI worker exemption/blank guard, Workers workspace/mode/dot guards, and #[Secret] redaction all hold'))
            ->expect(
               $r1 === 1 && str_contains($er1, 'Invalid --parallel')
               && $r2 === 1 && str_contains($er2, 'Invalid --shard')
               && $r3 === 1 && str_contains($er3, '--shard cannot be combined')
               && $r4 === 1 && str_contains($er4, 'Invalid --durations')
               && $r5 === 1 && str_contains($er5, 'matched no files')
               && $r6 === 1 && str_contains($er6, 'drop execution flags')
               && $r7 === 0 && str_contains($er7, 'file not found, continuing')
               && $r8 === 1 && str_contains($er8, 'invalid schema')
               && $r9 === 1 && str_contains($er9, '--durations-out path is not writable')
               && $r10 === 1 && str_contains($er10, '--coverage-export path is not writable')
               && $wExemptCode === 0
               && $wBlankCode === 0 && $wBlankJson !== null && $wBlankJson['result'] === 'passed'
               && $wsGuardsOk && $redacted
            )
            ->to->be(true)
            ->assert();

         // @ 8) Full signal, alarm, sigprocmask, and process-title isolation across BOTH --parallel=1 and --parallel=2, plus SIGTERM exit 143
         [$codeSig1] = $run(['--parallel=1'], ['POISON_STATE' => '1'] + $agent);
         [$codeSig2] = $run(['--parallel=2'], ['POISON_STATE' => '1'] + $agent);

         $termOk = true;
         if (function_exists('posix_kill')) {
            $readyFile = "{$directory}/signal-ready.txt";
            $TermProc = proc_open(
               [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.jit=0', $entry, 'test', '--parallel=2'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $termPipes,
               $app,
               ['HOLD_FOR_SIGNAL' => '1', 'SIGNAL_READY_FILE' => $readyFile] + $human
            );
            if (is_resource($TermProc)) {
               $termStatus = proc_get_status($TermProc);
               $termPid = (int) $termStatus['pid'];
               $waitUntil = microtime(true) + 3.0;
               while (is_file($readyFile) === false && microtime(true) < $waitUntil) {
                  usleep(25_000);
               }
               if ($termPid > 0) {
                  posix_kill($termPid, SIGTERM);
               }
               stream_get_contents($termPipes[1]);
               $termErr = (string) stream_get_contents($termPipes[2]);
               fclose($termPipes[1]);
               fclose($termPipes[2]);
               $termCode = proc_close($TermProc);
               $termOk = $termCode === 143 && str_contains($termErr, '[test] INTERRUPTED');
            }
            else {
               $termOk = false;
            }
         }

         yield (new Assertion(
            description: 'signal/alarm/sigprocmask/title isolation holds across serial and --parallel=2, and SIGTERM preserves exit 143',
            fallback: 'Block 8 details: ' . json_encode(['sig1' => $codeSig1, 'sig2' => $codeSig2, 'termOk' => $termOk])
         ))
            ->expect($codeSig1 === 0 && $codeSig2 === 0 && $termOk)
            ->to->be(true)
            ->assert();

         // @ 9) CMD-44 + empty-string opcache.* normalization: assertions re-exec AND --parallel=2 preserve opcache.jit, jit_buffer_size, memory_limit, and Off directives
         $iniReexecFile = "{$directory}/ini-reexec.json";
         $iniParFile = "{$directory}/ini-par.json";
         $iniOffFile = "{$directory}/ini-off.json";
         $iniParOffFile = "{$directory}/ini-par-off.json";
         $hasOpcache = extension_loaded('Zend OPcache') && ini_get('opcache.jit') !== false;
         $targetJit = ini_get('opcache.jit') === '0' ? '1235' : '0';

         $runRaw = static function (array $phpFlags, array $cmdArgs, array $env) use ($entry, $app): int {
            $P = proc_open(
               [PHP_BINARY, ...$phpFlags, $entry, 'test', ...$cmdArgs],
               [0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $p,
               $app,
               $env
            );
            if (is_resource($P) === false) {
               return -1;
            }
            stream_get_contents($p[1]);
            stream_get_contents($p[2]);
            fclose($p[1]);
            fclose($p[2]);

            return proc_close($P);
         };

         $reexecCode = $runRaw(
            ['-d', 'zend.assertions=-1', '-d', "opcache.jit={$targetJit}", '-d', 'opcache.jit_buffer_size=33M', '-d', 'memory_limit=237M'],
            ['1'],
            ['CHECK_INI_FILE' => $iniReexecFile] + $human
         );
         $parIniCode = $runRaw(
            ['-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', "opcache.jit={$targetJit}", '-d', 'opcache.jit_buffer_size=33M', '-d', 'memory_limit=237M'],
            ['--parallel=2'],
            ['CHECK_INI_FILE' => $iniParFile] + $human
         );
         $offCode = $runRaw(
            ['-d', 'zend.assertions=-1', '-d', 'opcache.enable_cli=Off', '-d', 'opcache.jit=Off'],
            ['1'],
            ['CHECK_INI_FILE' => $iniOffFile] + $human
         );
         $parOffCode = $runRaw(
            ['-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.enable_cli=Off', '-d', 'opcache.jit=Off'],
            ['--parallel=2'],
            ['CHECK_INI_FILE' => $iniParOffFile] + $human
         );

         $reexecData = is_file($iniReexecFile) ? json_decode((string) file_get_contents($iniReexecFile), true) : null;
         $parIniData = is_file($iniParFile) ? json_decode((string) file_get_contents($iniParFile), true) : null;
         $offData = is_file($iniOffFile) ? json_decode((string) file_get_contents($iniOffFile), true) : null;
         $parOffData = is_file($iniParOffFile) ? json_decode((string) file_get_contents($iniParOffFile), true) : null;

         $opcacheOk = $hasOpcache === false || (
            ($reexecData['jit'] ?? null) === $targetJit
            && ($reexecData['jit_buf'] ?? null) === '33M'
            && ($parIniData['jit'] ?? null) === $targetJit
            && ($parIniData['jit_buf'] ?? null) === '33M'
            && (($offData['enable_cli'] ?? null) === '0' || ($offData['enable_cli'] ?? null) === '')
            && ($offData['jit'] ?? null) === '0'
            && (($parOffData['enable_cli'] ?? null) === '0' || ($parOffData['enable_cli'] ?? null) === '')
            && ($parOffData['jit'] ?? null) === '0'
         );

         yield (new Assertion(description: 'CMD-44: re-exec and --parallel=2 preserve non-default opcache.jit, jit_buffer_size, memory_limit, and Off directives'))
            ->expect(
               $reexecCode === 0 && $parIniCode === 0 && $offCode === 0 && $parOffCode === 0
               && is_array($reexecData) && is_array($parIniData) && is_array($offData) && is_array($parOffData)
               && ($reexecData['mem'] ?? null) === '237M'
               && ($parIniData['mem'] ?? null) === '237M'
               && $opcacheOk
            )
            ->to->be(true)
            ->assert();

         // @ 10) Interactive kit-root scope picker (`pick()`) combined with `--parallel=2` and relative launcher
         $ttyEnv = ['BOOTGLY_TTY' => '1'] + $human;
         [$codePick, $outPick, $errPick] = $run(
            ['--parallel=2'],
            $ttyEnv,
            [],
            $directory,
            "\n",
            './bootgly'
         );
         yield (new Assertion(description: 'interactive kit-root pick() with --parallel=2 and relative launcher resolves worker cwd instead of [test] no scope'))
            ->expect(
               $codePick === 0
               && str_contains($errPick, 'no scope') === false
               && str_contains($errPick, '[test] PASSED — 4 suites: 0 failed, 0 skipped, 4 passed')
               && str_contains($outPick, 'SuiteA')
            )
            ->to->be(true)
            ->assert();
      }
      finally {
         $purge($directory);
      }
   })
);
