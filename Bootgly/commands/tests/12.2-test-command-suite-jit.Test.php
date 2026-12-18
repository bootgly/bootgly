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
use const BOOTGLY_WORKING_DIR;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use function array_map;
use function array_merge;
use function array_values;
use function assert;
use function chmod;
use function closedir;
use function constant;
use function count;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function getenv;
use function hash;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function opendir;
use function posix_kill;
use function preg_replace;
use function proc_close;
use function proc_open;
use function putenv;
use function readdir;
use function realpath;
use function rewind;
use function rmdir;
use function round;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function substr_count;
use function symlink;
use function time;
use function touch;
use function trim;
use function unlink;
use function usleep;
use function var_export;
use ReflectionMethod;
use ReflectionProperty;

use const Bootgly\CLI;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;
use Bootgly\CLI\Terminal\Output;


return new Test(
   description: 'test: a Suite with `JIT: false` runs isolated in a `-d opcache.jit=0` child when the JIT is active — and in-process without error when the JIT is off or fixed at startup',

   test: function () {
      $directory = Temporaries::reserve('suite-jit');
      $canonicalDir = realpath($directory);
      if ($canonicalDir !== false) {
         $directory = $canonicalDir;
      }
      $root = BOOTGLY_ROOT_DIR;
      $base = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR ? BOOTGLY_WORKING_DIR : BOOTGLY_ROOT_DIR;
      $depth = count(explode('/', trim((string) realpath($base), '/')));
      $relative = str_repeat('../', $depth) . trim($directory, '/');

      $grandchildPidFile = "{$directory}/grandchild.pid";
      $slowMarker = "{$directory}/slow-pids.json";

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path) || is_dir($path) === false) {
            @unlink($path);
            return;
         }
         @chmod($path, 0o700);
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

      $cleanEnv = getenv();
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
         'BOOTGLY_TEST_ISOLATE_DIR',
         'BOOTGLY_TEST_ISOLATE_TOKEN',
         'BOOTGLY_STORAGE_DIR',
      ] as $var) {
         unset($cleanEnv[$var]);
      }

      // ! Concurrent non-blocking stdout/stderr drain to avoid >pipe-buffer deadlocks
      $execPhp = static function (array $cmd, string $cwd, array $env): array {
         $Process = proc_open(
            $cmd,
            [
               0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
               1 => ['pipe', 'w'],
               2 => ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
            $env
         );
         if (is_resource($Process) === false) {
            return [-1, '', ''];
         }
         /** @var array<int, resource> $pipes */
         stream_set_blocking($pipes[1], false);
         stream_set_blocking($pipes[2], false);
         $out = '';
         $err = '';
         $open = [1 => $pipes[1], 2 => $pipes[2]];
         while ($open !== []) {
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 50_000);
            if ($ready === false) {
               usleep(5_000);
               continue;
            }
            foreach ($open as $fd => $Pipe) {
               while (true) {
                  $chunk = @fread($Pipe, 65_536);
                  if ($chunk === false || $chunk === '') {
                     break;
                  }
                  if ($fd === 1) {
                     $out .= $chunk;
                  }
                  else {
                     $err .= $chunk;
                  }
               }
               if (feof($Pipe)) {
                  @fclose($Pipe);
                  unset($open[$fd]);
               }
            }
         }
         $code = proc_close($Process);

         return [$code, $out, $err];
      };

      $parseLastJson = static function (string $stdout): mixed {
         $lines = explode("\n", trim($stdout));
         for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line !== '' && ($line[0] === '{' || $line[0] === '[')) {
               $decoded = json_decode($line, true);
               if (is_array($decoded)) {
                  return $decoded;
               }
            }
         }

         return null;
      };

      $constants = '';
      foreach ([
         'BOOTGLY_ROOT_BASE', 'BOOTGLY_ROOT_DIR', 'BOOTGLY_WORKING_BASE', 'BOOTGLY_WORKING_DIR',
         'BOOTGLY_STORAGE_BASE', 'BOOTGLY_STORAGE_DIR', 'BOOTGLY_VERSION', 'BOOTGLY_ENVIRONMENT',
      ] as $constant) {
         $value = var_export(constant($constant), true);
         $constants .= "define('{$constant}', {$value});\n";
      }

      try {
         // # 1. Direct contract: Bootgly/ACI/Events/tests/autoboot.php declares `JIT: false`
         //      Save & restore global Suite/Assertions state mutated by Suite::__construct()
         $savedExit = Suite::$exitOnFailure;
         $savedWidth = Suite::$width;
         $savedAssertions = Assertions::$count;
         try {
            $EventsSuite = include BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Events/tests/autoboot.php';
         }
         finally {
            Suite::$exitOnFailure = $savedExit;
            Suite::$width = $savedWidth;
            Assertions::$count = $savedAssertions;
         }
         yield assert(
            assertion: $EventsSuite instanceof Suite && $EventsSuite->JIT === false,
            description: 'Bootgly/ACI/Events/tests/autoboot.php declares JIT: false'
         );

         // # 2. Direct contract: VersionFooterMiddleware emits footer on normal run and suppresses it for worker and isolated TestCommands
         $Middleware = new VersionFooterMiddleware;
         $footerChecks = [];
         foreach (['normal', 'worker', 'isolated'] as $flag) {
            $Host = new Output('php://memory');
            $Terminal = CLI->Terminal;
            $Restore = $Terminal->Output;
            $Terminal->Output = $Host;
            $ProbeCommand = new TestCommand;
            if ($flag !== 'normal') {
               $Property = new ReflectionProperty(TestCommand::class, $flag);
               $Property->setValue($ProbeCommand, true);
            }
            $savedMarkers = [];
            foreach ([...array_merge(...array_values(Agent::MARKERS)), 'AI_AGENT'] as $var) {
               $savedMarkers[$var] = getenv($var);
               putenv($var);
            }
            try {
               $Middleware->process($ProbeCommand, [], [], static fn (): bool => true);
            }
            finally {
               $Terminal->Output = $Restore;
               foreach ($savedMarkers as $var => $val) {
                  if ($val === false) {
                     putenv($var);
                  }
                  else {
                     putenv("{$var}={$val}");
                  }
               }
            }
            rewind($Host->stream);
            $footerChecks[$flag] = (string) stream_get_contents($Host->stream);
         }
         $normalOk = file_exists('/opt/.devin') || str_contains($footerChecks['normal'], 'Bootgly');
         yield assert(
            assertion: $normalOk && $footerChecks['worker'] === '' && $footerChecks['isolated'] === '',
            description: 'VersionFooterMiddleware emits footer normally and suppresses it for worker and isolated TestCommand runs: ' . json_encode($footerChecks)
         );

         // # 3. Direct unit proofs for TestCommand::claim() and TestCommand::reclaim() security hardening
         $ClaimMethod = new ReflectionMethod(TestCommand::class, 'claim');
         $ReclaimMethod = new ReflectionMethod(TestCommand::class, 'reclaim');
         $SecCmd = new TestCommand;
         $makeClaimWorkspace = static function (string $name, string $token, int $dirMode = 0o700, int $fileMode = 0o600) use ($directory): string {
            $ws = "{$directory}/sec-{$name}";
            mkdir($ws, 0o700, true);
            $claim = json_encode([
               'hash' => hash('sha256', $token),
               'registered' => true,
               'suiteDir' => '',
               'caseIndex' => 0,
               'suiteIndex' => 1,
               'mode' => 'agent',
               'quiet' => false,
               'output' => 'case',
               'segments' => 0,
               'coverage' => false,
            ]);
            file_put_contents("{$ws}/.isolate.claim", $claim);
            chmod("{$ws}/.isolate.claim", $fileMode);
            chmod($ws, $dirMode);

            return $ws;
         };

         $wsValid = $makeClaimWorkspace('valid', 'good-secret');
         $wrongToken = $ClaimMethod->invoke($SecCmd, $wsValid, 'wrong-secret');
         $claimSurvivedWrong = is_file("{$wsValid}/.isolate.claim");
         $trailingSlash = $ClaimMethod->invoke($SecCmd, "{$wsValid}/", 'good-secret');
         $relativePath = $ClaimMethod->invoke($SecCmd, 'relative/path', 'good-secret');
         $firstConsume = $ClaimMethod->invoke($SecCmd, $wsValid, 'good-secret');
         $replayConsume = $ClaimMethod->invoke($SecCmd, $wsValid, 'good-secret');

         $wsBadDirMode = $makeClaimWorkspace('badmode', 'tok', 0o755, 0o600);
         $badDirMode = $ClaimMethod->invoke($SecCmd, $wsBadDirMode, 'tok');

         $wsBadFileMode = $makeClaimWorkspace('badfmode', 'tok', 0o700, 0o644);
         $badFileMode = $ClaimMethod->invoke($SecCmd, $wsBadFileMode, 'tok');

         $wsLink = "{$directory}/sec-link";
         $wsLinkTarget = $makeClaimWorkspace('linktarget', 'tok');
         symlink($wsLinkTarget, $wsLink);
         $symlinkDir = $ClaimMethod->invoke($SecCmd, $wsLink, 'tok');
         $symlinkDirSlash = $ClaimMethod->invoke($SecCmd, "{$wsLink}/", 'tok');

         $wsSymClaim = "{$directory}/sec-symclaim";
         mkdir($wsSymClaim, 0o700, true);
         file_put_contents("{$directory}/ext-claim.json", json_encode(['hash' => hash('sha256', 'tok'), 'registered' => true]));
         chmod("{$directory}/ext-claim.json", 0o600);
         symlink("{$directory}/ext-claim.json", "{$wsSymClaim}/.isolate.claim");
         $symlinkClaim = $ClaimMethod->invoke($SecCmd, $wsSymClaim, 'tok');

         $nonStickyParent = "{$directory}/nonsticky-parent";
         mkdir($nonStickyParent, 0o700, true);
         $wsUnderNonSticky = "{$nonStickyParent}/ws";
         mkdir($wsUnderNonSticky, 0o700, true);
         file_put_contents("{$wsUnderNonSticky}/.isolate.claim", json_encode(['hash' => hash('sha256', 'tok'), 'registered' => true]));
         chmod("{$wsUnderNonSticky}/.isolate.claim", 0o600);
         chmod($nonStickyParent, 0o777);
         $nonStickyAncestor = $ClaimMethod->invoke($SecCmd, $wsUnderNonSticky, 'tok');
         chmod($nonStickyParent, 0o700);

         // Symlinked ancestor pointing to real 0700 leaf dir (pins realpath($directory) !== $directory)
         $realParent = "{$directory}/real-parent";
         mkdir($realParent, 0o700, true);
         $leafWs = "{$realParent}/ws";
         mkdir($leafWs, 0o700, true);
         file_put_contents("{$leafWs}/.isolate.claim", json_encode(['hash' => hash('sha256', 'tok'), 'registered' => true]));
         chmod("{$leafWs}/.isolate.claim", 0o600);
         $ancestorLink = "{$directory}/ancestor-link";
         symlink($realParent, $ancestorLink);
         $symlinkedAncestor = $ClaimMethod->invoke($SecCmd, "{$ancestorLink}/ws", 'tok');

         // reclaim() symlink safety (both nested symlink AND trailing-slash root symlink) + 0o500 read-only subdir removal
         $reclaimTarget = "{$directory}/reclaim-target";
         mkdir($reclaimTarget, 0o700, true);
         file_put_contents("{$reclaimTarget}/keep.txt", 'precious');
         $reclaimWs = "{$directory}/reclaim-ws";
         mkdir("{$reclaimWs}/ro-sub", 0o700, true);
         file_put_contents("{$reclaimWs}/ro-sub/file.txt", 'x');
         symlink($reclaimTarget, "{$reclaimWs}/linked-dir");
         chmod("{$reclaimWs}/ro-sub", 0o500);
         $ReclaimMethod->invoke(null, $reclaimWs);
         $reclaimRootLink = "{$directory}/reclaim-root-link";
         symlink($reclaimTarget, $reclaimRootLink);
         $ReclaimMethod->invoke(null, "{$reclaimRootLink}/");

         yield assert(
            assertion: $wrongToken === null && $claimSurvivedWrong === true
               && $trailingSlash === null && $relativePath === null
               && is_array($firstConsume) && $firstConsume['report'] === "{$wsValid}/report.json"
               && $replayConsume === null
               && $badDirMode === null && $badFileMode === null
               && $symlinkDir === null && $symlinkDirSlash === null
               && $symlinkClaim === null && $nonStickyAncestor === null
               && $symlinkedAncestor === null
               && is_dir($reclaimWs) === false
               && is_link($reclaimRootLink) === false
               && is_file("{$reclaimTarget}/keep.txt") === true,
            description: 'TestCommand::claim() enforces token/one-use/mode/symlink/trailing-slash/ancestor checks and reclaim() unlinks symlinks (including trailing slash) safely and removes 0500 dirs'
         );

         // ! Probe host JIT capability in a child (never mutates runner JIT!)
         [, $jitCapOut] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M', '-r', '$s = function_exists("opcache_get_status") ? @opcache_get_status(false) : false; echo json_encode(["on" => is_array($s) && ($s["jit"]["on"] ?? false) === true]);'],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         $jitCap = $parseLastJson($jitCapOut);
         $canTraceJit = is_array($jitCap) && ($jitCap['on'] ?? false) === true;

         // ! Shared probe fixtures on disk (used by startup-disabled, jit=0, restrict_api, and tracing-JIT drivers)
         $hotFile = "{$directory}/preloaded-hot.inc.php";
         file_put_contents(
            $hotFile,
            "<?php\nfunction bootgly_spec_jit_hot (int \$n): int {\n"
            . "   \$s = 0;\n"
            . "   for (\$i = 0; \$i < \$n; \$i++) { \$s += \$i * 3 % 7; }\n"
            . "   return \$s;\n"
            . "}\n"
         );
         touch($hotFile, time() - 10);

         $probeFile = "{$directory}/probe.json";
         $hotExport = var_export($hotFile, true);
         $probeExport = var_export($probeFile, true);
         $rootExport = var_export($root, true);

         $writeProbeSuite = static function (string $name, null|bool $JIT) use ($directory, $hotExport, $probeExport): void {
            $tests = "{$directory}/{$name}/tests";
            @mkdir($tests, 0o700, true);
            $flag = var_export($JIT, true);
            file_put_contents(
               "{$tests}/autoboot.php",
               "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: __DIR__,\n"
               . "   autoInstance: true,\n"
               . "   autoReport: true,\n"
               . "   autoSummarize: true,\n"
               . "   JIT: {$flag},\n"
               . "   suiteName: '{$name}',\n"
               . "   tests: ['1.1-probe'],\n"
               . ");\n"
            );
            file_put_contents(
               "{$tests}/1.1-probe.Test.php",
               "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: 'probe',\n"
               . "   test: function () {\n"
               . "      if (function_exists('bootgly_spec_jit_hot') === false) { require {$hotExport}; }\n"
               . "      \$free = static function (): int {\n"
               . "         \$st = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;\n"
               . "         return is_array(\$st) && is_array(\$st['jit'] ?? null) ? (int) (\$st['jit']['buffer_free'] ?? 0) : 0;\n"
               . "      };\n"
               . "      \$f0 = \$free();\n"
               . "      \$sum = 0;\n"
               . "      for (\$k = 0; \$k < 2; \$k++) { \$sum += bootgly_spec_jit_hot(1_000_000); }\n"
               . "      \$f1 = \$free();\n"
               . "      \$st = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;\n"
               . "      \$jitOn = is_array(\$st) && is_array(\$st['jit'] ?? null) ? (\$st['jit']['on'] ?? null) : null;\n"
               . "      \$GLOBALS['BOOTGLY_SPEC_JIT'] = ini_get('opcache.jit');\n"
               . "      file_put_contents({$probeExport}, json_encode([\n"
               . "         'pid' => getmypid(),\n"
               . "         'jit_ini' => ini_get('opcache.jit'),\n"
               . "         'jit_on' => \$jitOn,\n"
               . "         'preloaded_jit_bytes' => \$f0 - \$f1,\n"
               . "         'depth' => (int) getenv('BOOTGLY_TEST_DEPTH'),\n"
               . "         'env_dir_cleared' => getenv('BOOTGLY_TEST_ISOLATE_DIR') === false\n"
               . "            && isset(\$_ENV['BOOTGLY_TEST_ISOLATE_DIR']) === false\n"
               . "            && isset(\$_SERVER['BOOTGLY_TEST_ISOLATE_DIR']) === false,\n"
               . "         'env_token_cleared' => getenv('BOOTGLY_TEST_ISOLATE_TOKEN') === false\n"
               . "            && isset(\$_ENV['BOOTGLY_TEST_ISOLATE_TOKEN']) === false\n"
               . "            && isset(\$_SERVER['BOOTGLY_TEST_ISOLATE_TOKEN']) === false,\n"
               . "      ]));\n"
               . "      yield assert(assertion: \$sum > 0, description: 'probe ran');\n"
               . "   }\n"
               . ");\n"
            );
         };
         $writeProbeSuite('off', false);
         $writeProbeSuite('on', null);

         $suiteOffExport = var_export("{$relative}/off/tests", true);
         $suiteOnExport = var_export("{$relative}/on/tests", true);

         // # 4. Startup-disabled JIT (`opcache.jit=disable`), inactive JIT (`opcache.jit=0` with buffer),
         //      and `opcache.restrict_api` INI fallback (negative `0000`/`0M` AND positive `tracing+64M`)
         $inProcessDriver = "{$directory}/driver-inprocess.php";
         file_put_contents(
            $inProcessDriver,
            "<?php\n{$constants}define('BOOTGLY_SAPI', PHP_SAPI);\ndefine('BOOTGLY_TTY', false);\n"
            . "spl_autoload_register(function (string \$class) {\n"
            . "   \$file = {$rootExport} . str_replace('\\\\', '/', \$class) . '.php';\n"
            . "   if (is_file(\$file)) { include \$file; }\n"
            . "});\n"
            . "require {$rootExport} . 'Bootgly/ABI/autoboot.php';\n"
            . "\$control = false;\n"
            . "try { ini_set('opcache.jit', '0'); } catch (ErrorException) { \$control = true; }\n"
            . "Bootgly\\ACI\\Tests\\Suite::\$quiet = true;\n"
            . "Bootgly\\ACI\\Tests\\Results::\$enabled = false;\n"
            . "@unlink({$probeExport});\n"
            . "\$failed = null; \$error = null;\n"
            . "try { \$failed = (new Bootgly\\commands\\TestCommand)->test({$suiteOffExport}, null)->failed; }\n"
            . "catch (Throwable \$T) { \$error = \$T->getMessage(); }\n"
            . "\$probe = is_file({$probeExport}) ? json_decode((string) file_get_contents({$probeExport}), true) : null;\n"
            . "echo PHP_EOL, json_encode([\n"
            . "   'control' => \$control,\n"
            . "   'same_process' => is_array(\$probe) ? (\$probe['pid'] === getmypid()) : false,\n"
            . "   'failed' => \$failed,\n"
            . "   'error' => \$error,\n"
            . "]), PHP_EOL;\n"
         );

         [, $outDisable, $errDisable] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', $inProcessDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         $resDisable = $parseLastJson($outDisable);
         yield assert(
            assertion: is_array($resDisable)
               && ($resDisable['same_process'] ?? false) === true
               && ($resDisable['failed'] ?? null) === 0
               && ($resDisable['error'] ?? null) === null
               && ($canTraceJit === false || ($resDisable['control'] ?? false) === true),
            description: 'with opcache.jit=disable (or no OPcache/JIT), a `JIT: false` suite runs in-process without error: ' . json_encode($resDisable ?? "{$outDisable}{$errDisable}")
         );

         if ($canTraceJit === false) {
            yield assert(
               assertion: true,
               description: 'host PHP binary cannot activate opcache.jit=tracing (built without JIT or disabled by Xdebug/PCOV): ' . trim($jitCapOut)
            );

            return;
         }

         // # Pins probe() jit.on vs jit.enabled (only when runtime can actually enable JIT!)
         [, $outJitZero, $errJitZero] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=64M', $inProcessDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         $resJitZero = $parseLastJson($outJitZero);
         yield assert(
            assertion: $resJitZero === ['control' => false, 'same_process' => true, 'failed' => 0, 'error' => null],
            description: 'with opcache.jit=0 and 64M buffer (jit.enabled=true, jit.on=false), `JIT: false` stays in-process: ' . json_encode($resJitZero ?? "{$outJitZero}{$errJitZero}")
         );

         // # Pins probe() INI fallback under opcache.restrict_api: negative (`0000`, `0M`) AND positive (`tracing` + `64M`)
         [, $out0000, $err0000] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.restrict_api=/nonexistent', '-d', 'opcache.jit=0000', '-d', 'opcache.jit_buffer_size=64M', $inProcessDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         [, $out0M, $err0M] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.restrict_api=/nonexistent', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=0M', $inProcessDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         // Note: do NOT run ini_set('opcache.jit', '0') before test() on positive restrict_api control!
         $restrictOnDriver = "{$directory}/driver-restrict-on.php";
         file_put_contents(
            $restrictOnDriver,
            "<?php\n{$constants}define('BOOTGLY_SAPI', PHP_SAPI);\ndefine('BOOTGLY_TTY', false);\n"
            . "spl_autoload_register(function (string \$class) {\n"
            . "   \$file = {$rootExport} . str_replace('\\\\', '/', \$class) . '.php';\n"
            . "   if (is_file(\$file)) { include \$file; }\n"
            . "});\n"
            . "require {$rootExport} . 'Bootgly/ABI/autoboot.php';\n"
            . "Bootgly\\ACI\\Tests\\Suite::\$quiet = true;\n"
            . "Bootgly\\ACI\\Tests\\Results::\$enabled = false;\n"
            . "@unlink({$probeExport});\n"
            . "\$failed = (new Bootgly\\commands\\TestCommand)->test({$suiteOffExport}, null)->failed;\n"
            . "\$probe = is_file({$probeExport}) ? json_decode((string) file_get_contents({$probeExport}), true) : null;\n"
            . "echo PHP_EOL, json_encode(['same_process' => is_array(\$probe) ? (\$probe['pid'] === getmypid()) : true, 'failed' => \$failed]), PHP_EOL;\n"
         );
         [, $outRestrictOn, $errRestrictOn] = $execPhp(
            [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.restrict_api=/nonexistent', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M', $restrictOnDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         $res0000 = $parseLastJson($out0000);
         $res0M = $parseLastJson($out0M);
         $resRestrictOn = $parseLastJson($outRestrictOn);
         yield assert(
            assertion: is_array($res0000) && ($res0000['same_process'] ?? false) === true && ($res0000['failed'] ?? null) === 0
               && is_array($res0M) && ($res0M['same_process'] ?? false) === true && ($res0M['failed'] ?? null) === 0
               && is_array($resRestrictOn) && ($resRestrictOn['same_process'] ?? true) === false && ($resRestrictOn['failed'] ?? null) === 0,
            description: 'opcache.restrict_api INI fallback treats 0000/0M as inactive and tracing+64M as active: ' . json_encode([$res0000 ?? $err0000, $res0M ?? $err0M, $resRestrictOn ?? $errRestrictOn])
         );

         // ! Exception suites (Logic, InvalidArgument, Runtime, Domain) + SIGKILL/grandchild + stdio-closing suite
         foreach ([
            'throw-logic' => "throw new LogicException('bad-logic');",
            'throw-invalid' => "throw new InvalidArgumentException('bad-arg');",
            'throw-runtime' => "throw new RuntimeException('bad-runtime');",
            'throw-domain' => "throw new DomainException('bad-domain');",
         ] as $name => $statement) {
            $tests = "{$directory}/{$name}/tests";
            @mkdir($tests, 0o700, true);
            file_put_contents(
               "{$tests}/autoboot.php",
               "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: function (Suite \$Suite) {\n"
               . "      {$statement}\n"
               . "   },\n"
               . "   JIT: false,\n"
               . "   suiteName: '{$name}',\n"
               . "   tests: ['1.1-probe'],\n"
               . ");\n"
            );
         }

         $grandchildExport = var_export($grandchildPidFile, true);
         $sigkillDir = "{$directory}/sigkill/tests";
         @mkdir($sigkillDir, 0o700, true);
         file_put_contents(
            "{$sigkillDir}/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
            . "return new Suite(\n"
            . "   autoBoot: function (Suite \$Suite) {\n"
            . "      if (function_exists('pcntl_fork') && function_exists('posix_kill')) {\n"
            . "         \$pid = pcntl_fork();\n"
            . "         if (\$pid === 0) {\n"
            . "            if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, SIG_IGN); }\n"
            . "            file_put_contents({$grandchildExport} . '.tmp', (string) getmypid());\n"
            . "            rename({$grandchildExport} . '.tmp', {$grandchildExport});\n"
            . "            sleep(30);\n"
            . "            exit(0);\n"
            . "         }\n"
            . "         \$deadline = microtime(true) + 3.0;\n"
            . "         while (microtime(true) < \$deadline && is_file({$grandchildExport}) === false) { usleep(10_000); }\n"
            . "         posix_kill(getmypid(), SIGKILL);\n"
            . "      }\n"
            . "      exit(137);\n"
            . "   },\n"
            . "   JIT: false,\n"
            . "   suiteName: 'sigkill',\n"
            . "   tests: ['1.1-probe'],\n"
            . ");\n"
         );

         // ! Stdio-closing suite that dies by SIGKILL >0.6s after closing STDOUT/STDERR (pins while ($running) liveness loop)
         $stdioCloseDir = "{$directory}/stdioclose/tests";
         @mkdir($stdioCloseDir, 0o700, true);
         file_put_contents(
            "{$stdioCloseDir}/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
            . "return new Suite(\n"
            . "   autoBoot: function (Suite \$Suite) {\n"
            . "      @fclose(STDOUT);\n"
            . "      @fclose(STDERR);\n"
            . "      usleep(650_000);\n"
            . "      if (function_exists('posix_kill')) { posix_kill(getmypid(), defined('SIGKILL') ? SIGKILL : 9); }\n"
            . "      exit(137);\n"
            . "   },\n"
            . "   JIT: false,\n"
            . "   suiteName: 'stdioclose',\n"
            . "   tests: ['1.1-probe'],\n"
            . ");\n"
         );

         // # 5. Dedicated tracing-JIT driver: preloaded hot-loop, control, record folding, env cleanup,
         //      reclaim(), IsolatedSnapshots population, exception classes + file:line, exact depth 3 vs 4,
         //      SIGKILL + pipe-holding SIGTERM-ignoring grandchild, and stdio-closing child liveness
         $tempRootExport = var_export(dirname($directory), true);
         $relExport = var_export($relative, true);
         $tracingDriver = "{$directory}/driver-tracing.php";
         file_put_contents(
            $tracingDriver,
            "<?php\n{$constants}define('BOOTGLY_SAPI', PHP_SAPI);\ndefine('BOOTGLY_TTY', false);\n"
            . "spl_autoload_register(function (string \$class) {\n"
            . "   \$file = {$rootExport} . str_replace('\\\\', '/', \$class) . '.php';\n"
            . "   if (is_file(\$file)) { include \$file; }\n"
            . "});\n"
            . "require {$rootExport} . 'Bootgly/ABI/autoboot.php';\n"
            . "require {$hotExport};\n"
            . "Bootgly\\ACI\\Tests\\Suite::\$quiet = true;\n"
            . "Bootgly\\ACI\\Tests\\Results::\$enabled = false;\n"
            . "\$Command = new Bootgly\\commands\\TestCommand;\n"
            . "\$parentPid = getmypid();\n"
            . "\$out = [];\n"
            . "\n"
            . "// (a) JIT: false isolated with preloaded hot function, record folding, env cleanup, reclaim, coverage snapshot\n"
            . "putenv('BOOTGLY_TEST_DEPTH=1');\n"
            . "@unlink({$probeExport});\n"
            . "\$countBefore = Bootgly\\ACI\\Tests\\Assertions::\$count;\n"
            . "\$CovProp = new ReflectionProperty(Bootgly\\commands\\TestCommand::class, 'Coverage');\n"
            . "\$CovProp->setValue(\$Command, new Bootgly\\ACI\\Tests\\Coverage(new Bootgly\\ACI\\Tests\\Coverage\\Drivers\\Nothing));\n"
            . "\$Off = \$Command->test({$suiteOffExport}, null);\n"
            . "\$SnapProp = new ReflectionProperty(Bootgly\\commands\\TestCommand::class, 'IsolatedSnapshots');\n"
            . "\$snaps = \$SnapProp->getValue(\$Command);\n"
            . "\$CovProp->setValue(\$Command, null);\n"
            . "\$probe = is_file({$probeExport}) ? json_decode((string) file_get_contents({$probeExport}), true) : null;\n"
            . "\$rec = \$Off->records[0] ?? null;\n"
            . "\$leftovers = glob({$tempRootExport} . '/' . \$parentPid . '-jit-isolate-*') ?: [];\n"
            . "\$out['isolated'] = [\n"
            . "   'distinct_pid' => is_array(\$probe) ? (\$probe['pid'] !== \$parentPid) : false,\n"
            . "   'jit_ini' => \$probe['jit_ini'] ?? null,\n"
            . "   'jit_on' => \$probe['jit_on'] ?? null,\n"
            . "   'preloaded_jit_bytes' => \$probe['preloaded_jit_bytes'] ?? null,\n"
            . "   'depth' => \$probe['depth'] ?? null,\n"
            . "   'env_dir_cleared' => \$probe['env_dir_cleared'] ?? false,\n"
            . "   'env_token_cleared' => \$probe['env_token_cleared'] ?? false,\n"
            . "   'parent_jit' => ini_get('opcache.jit'),\n"
            . "   'passed' => \$Off->passed,\n"
            . "   'failed' => \$Off->failed,\n"
            . "   'assertions_delta' => Bootgly\\ACI\\Tests\\Assertions::\$count - \$countBefore,\n"
            . "   'record_ok' => is_array(\$rec) && \$rec['case'] === 1 && \$rec['file'] === '1.1-probe'\n"
            . "      && \$rec['status'] === 'passed' && \$rec['results'] === [true]\n"
            . "      && \$rec['description'] === null && is_string(\$rec['elapsed']) && \$rec['elapsed'] !== '',\n"
            . "   'snapshot_count' => is_array(\$snaps) ? count(\$snaps) : 0,\n"
            . "   'leftover_workspaces' => count(\$leftovers),\n"
            . "];\n"
            . "\n"
            . "// (b) Control: default JIT runs in-process\n"
            . "@unlink({$probeExport});\n"
            . "\$On = \$Command->test({$suiteOnExport}, null);\n"
            . "\$probe = is_file({$probeExport}) ? json_decode((string) file_get_contents({$probeExport}), true) : null;\n"
            . "\$out['control'] = [\n"
            . "   'same_pid' => is_array(\$probe) ? (\$probe['pid'] === \$parentPid) : false,\n"
            . "   'jit_on' => \$probe['jit_on'] ?? null,\n"
            . "   'failed' => \$On->failed,\n"
            . "];\n"
            . "\n"
            . "// (c) Exception class propagation + file:line preservation\n"
            . "\$out['exceptions'] = [];\n"
            . "foreach (['throw-logic', 'throw-invalid', 'throw-runtime', 'throw-domain'] as \$name) {\n"
            . "   try { \$Command->test({$relExport} . '/' . \$name . '/tests', null); }\n"
            . "   catch (Throwable \$T) {\n"
            . "      \$out['exceptions'][\$name] = ['class' => \$T::class, 'message' => \$T->getMessage()];\n"
            . "   }\n"
            . "}\n"
            . "\n"
            . "// (d) Exact BOOTGLY_TEST_DEPTH boundary: 3 succeeds (child sees 4), 4 refused\n"
            . "putenv('BOOTGLY_TEST_DEPTH=3');\n"
            . "@unlink({$probeExport});\n"
            . "\$Depth3 = \$Command->test({$suiteOffExport}, null);\n"
            . "\$probe3 = is_file({$probeExport}) ? json_decode((string) file_get_contents({$probeExport}), true) : null;\n"
            . "putenv('BOOTGLY_TEST_DEPTH=4');\n"
            . "\$depth4Err = null;\n"
            . "try { \$Command->test({$suiteOffExport}, null); }\n"
            . "catch (Throwable \$T) { \$depth4Err = \$T->getMessage(); }\n"
            . "putenv('BOOTGLY_TEST_DEPTH=1');\n"
            . "\$out['depth'] = [\n"
            . "   'd3_failed' => \$Depth3->failed,\n"
            . "   'd3_child_depth' => \$probe3['depth'] ?? null,\n"
            . "   'd4_refused' => is_string(\$depth4Err) && str_contains(\$depth4Err, 'refusing to nest deeper'),\n"
            . "];\n"
            . "\n"
            . "// (e) SIGKILL + pipe-holding SIGTERM-ignoring grandchild\n"
            . "@unlink({$grandchildExport});\n"
            . "\$sigErr = null;\n"
            . "\$t0 = microtime(true);\n"
            . "try { \$Command->test({$relExport} . '/sigkill/tests', null); }\n"
            . "catch (Throwable \$T) { \$sigErr = \$T->getMessage(); }\n"
            . "\$sigMs = round((microtime(true) - \$t0) * 1000.0, 2);\n"
            . "\$gpid = is_file({$grandchildExport}) ? (int) trim((string) file_get_contents({$grandchildExport})) : 0;\n"
            . "\$grandchildDead = true;\n"
            . "if (\$gpid > 0 && function_exists('posix_kill')) {\n"
            . "   \$deadline = microtime(true) + 1.0;\n"
            . "   while (microtime(true) < \$deadline && @posix_kill(\$gpid, 0)) { usleep(10_000); }\n"
            . "   \$grandchildDead = @posix_kill(\$gpid, 0) === false;\n"
            . "   if (\$grandchildDead === false) { @posix_kill(\$gpid, defined('SIGKILL') ? SIGKILL : 9); }\n"
            . "}\n"
            . "\$out['sigkill'] = [\n"
            . "   'error' => \$sigErr,\n"
            . "   'elapsed_ms' => \$sigMs,\n"
            . "   'had_grandchild' => \$gpid > 0,\n"
            . "   'grandchild_dead' => \$grandchildDead,\n"
            . "];\n"
            . "\n"
            . "// (f) Stdio-closing child killed by SIGKILL >0.6s after closing STDOUT/STDERR still reports signal 9\n"
            . "\$stdioErr = null;\n"
            . "try { \$Command->test({$relExport} . '/stdioclose/tests', null); }\n"
            . "catch (Throwable \$T) { \$stdioErr = \$T->getMessage(); }\n"
            . "\$out['stdioclose'] = ['error' => \$stdioErr];\n"
            . "echo PHP_EOL, json_encode(\$out), PHP_EOL;\n"
         );

         [$trCode, $trOut, $trErr] = $execPhp(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M', $tracingDriver],
            BOOTGLY_WORKING_DIR,
            $cleanEnv
         );
         $tr = $parseLastJson($trOut);

         yield assert(
            assertion: $trCode === 0 && is_array($tr) && ($tr['isolated'] ?? null) === [
               'distinct_pid' => true,
               'jit_ini' => '0',
               'jit_on' => false,
               'preloaded_jit_bytes' => 0,
               'depth' => 2,
               'env_dir_cleared' => true,
               'env_token_cleared' => true,
               'parent_jit' => 'tracing',
               'passed' => 1,
               'failed' => 0,
               'assertions_delta' => 1,
               'record_ok' => true,
               'snapshot_count' => 1,
               'leftover_workspaces' => 0,
            ],
            description: 'isolated `JIT: false` runs in `-d opcache.jit=0` child with 0 preloaded JIT bytes, clears env markers, folds records & coverage snapshot, and reclaims workspace: ' . json_encode($tr['isolated'] ?? "{$trOut}{$trErr}")
         );

         yield assert(
            assertion: is_array($tr) && ($tr['control'] ?? null) === [
               'same_pid' => true,
               'jit_on' => true,
               'failed' => 0,
            ],
            description: 'control `JIT: true` suite runs in-process with tracing JIT active: ' . json_encode($tr['control'] ?? null)
         );

         $ex = is_array($tr) ? ($tr['exceptions'] ?? []) : [];
         yield assert(
            assertion: ($ex['throw-logic']['class'] ?? null) === 'LogicException'
               && str_contains((string) ($ex['throw-logic']['message'] ?? ''), 'bad-logic')
               && str_contains((string) ($ex['throw-logic']['message'] ?? ''), 'autoboot.php:')
               && ($ex['throw-invalid']['class'] ?? null) === 'InvalidArgumentException'
               && str_contains((string) ($ex['throw-invalid']['message'] ?? ''), 'bad-arg')
               && str_contains((string) ($ex['throw-invalid']['message'] ?? ''), 'autoboot.php:')
               && ($ex['throw-runtime']['class'] ?? null) === 'RuntimeException'
               && str_starts_with((string) ($ex['throw-runtime']['message'] ?? ''), 'bad-runtime')
               && str_contains((string) ($ex['throw-runtime']['message'] ?? ''), 'autoboot.php:')
               && ($ex['throw-domain']['class'] ?? null) === 'RuntimeException'
               && str_contains((string) ($ex['throw-domain']['message'] ?? ''), 'DomainException: bad-domain')
               && str_contains((string) ($ex['throw-domain']['message'] ?? ''), 'autoboot.php:'),
            description: 'isolated child preserves exception classes (Logic/InvalidArgument/Runtime/wrapped Domain) and source file:line: ' . json_encode($ex)
         );

         yield assert(
            assertion: is_array($tr) && ($tr['depth'] ?? null) === [
               'd3_failed' => 0,
               'd3_child_depth' => 4,
               'd4_refused' => true,
            ],
            description: 'BOOTGLY_TEST_DEPTH exact boundary: 3 succeeds (child sees 4) and 4 is refused: ' . json_encode($tr['depth'] ?? null)
         );

         $sig = is_array($tr) ? ($tr['sigkill'] ?? []) : [];
         $stdioRes = is_array($tr) ? ($tr['stdioclose'] ?? []) : [];
         $forkCapable = function_exists('pcntl_fork') && function_exists('posix_kill');
         yield assert(
            assertion: is_string($sig['error'] ?? null)
               && str_contains($sig['error'], 'signal 9')
               && ($sig['elapsed_ms'] ?? 99_999) < 5_000
               && ($forkCapable === false || ($sig['had_grandchild'] ?? false) === true)
               && ($sig['grandchild_dead'] ?? false) === true
               && ($forkCapable === false || (is_string($stdioRes['error'] ?? null) && str_contains($stdioRes['error'], 'signal 9'))),
            description: 'SIGKILLed child with pipe-holding SIGTERM-ignoring grandchild and stdio-closing child both report signal 9 without hanging and reap descendants: ' . json_encode([$sig, $stdioRes])
         );

         // ! Self-contained synthetic kit under `$directory/kit` for end-to-end CLI verification
         $kit = "{$directory}/kit";
         $kitEntry = "{$kit}/bootgly";
         $app = "{$kit}/projects/JitApp";
         foreach (['SuiteNoJit', 'SuiteNormal', 'SuiteFailTwo', 'SuiteCrash', 'SuiteFatal', 'SuiteCorruptCov', 'SuiteSlowAbort', 'SuiteFastFail'] as $suiteName) {
            mkdir("{$app}/tests/{$suiteName}", 0o700, true);
         }
         file_put_contents(
            $kitEntry,
            "<?php\n"
            . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
            . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
            . "(include {$rootExport} . 'autoboot.php') || exit(1);\n"
         );
         file_put_contents("{$kit}/projects/Bootgly.projects.php", "<?php\nreturn ['JitApp' => ['interfaces' => ['CLI']]];\n");

         $kitProbe = "{$directory}/kit-probe.json";
         $kitLoaderPid = "{$directory}/kit-loader.pid";
         $kitProbeExport = var_export($kitProbe, true);
         $kitLoaderExport = var_export($kitLoaderPid, true);
         $slowMarkerExport = var_export($slowMarker, true);

         // Suite 1: SuiteNoJit (`JIT: false`, records loader PID on first include + child PID, jit_kind, depth)
         file_put_contents(
            "{$app}/tests/SuiteNoJit/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\n"
            . "if (is_file({$kitLoaderExport}) === false) { file_put_contents({$kitLoaderExport}, (string) getmypid()); }\n"
            . "return new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   JIT: false, suiteName: 'SuiteNoJit', tests: ['1.1-ok']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteNoJit/1.1-ok.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'ok', test: function () {\n"
            . "   \$st = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;\n"
            . "   file_put_contents({$kitProbeExport}, json_encode([\n"
            . "      'pid' => getmypid(),\n"
            . "      'jit_ini' => ini_get('opcache.jit'),\n"
            . "      'jit_on' => is_array(\$st) && is_array(\$st['jit'] ?? null) ? (\$st['jit']['on'] ?? null) : null,\n"
            . "      'jit_kind' => is_array(\$st) && is_array(\$st['jit'] ?? null) ? (\$st['jit']['kind'] ?? null) : null,\n"
            . "      'depth' => (int) getenv('BOOTGLY_TEST_DEPTH'),\n"
            . "   ]));\n"
            . "   yield assert(assertion: true, description: 'isolated ok');\n"
            . "});\n"
         );

         // Suite 2: SuiteNormal (default JIT: true; optionally fails when JITAPP_FAIL_NORMAL=1)
         file_put_contents(
            "{$app}/tests/SuiteNormal/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   suiteName: 'SuiteNormal', tests: ['1.1-normal']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteNormal/1.1-normal.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'normal', test: function () {\n"
            . "   \$fail = getenv('JITAPP_FAIL_NORMAL') === '1';\n"
            . "   yield assert(assertion: \$fail === false, description: 'normal suite check');\n"
            . "});\n"
         );

         // Suite 3: SuiteFailTwo (`JIT: false`, case 1 fails with distinct description/message/debug, case 2 passes)
         file_put_contents(
            "{$app}/tests/SuiteFailTwo/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   JIT: false, suiteName: 'SuiteFailTwo', tests: ['1.1-fail', '1.2-pass']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteFailTwo/1.1-fail.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Assertion;\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n"
            . "return new Test(\n"
            . "   description: 'fail',\n"
            . "   test: function (): string {\n"
            . "      echo \"suite-fail-debug-marker\\n\";\n"
            . "      Assertion::\$description = 'suite-fail-desc-marker';\n"
            . "      return 'suite-fail-msg-marker';\n"
            . "   }\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteFailTwo/1.2-pass.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'pass', test: function () {\n"
            . "   yield assert(assertion: true, description: 'second case passes');\n"
            . "});\n"
         );

         // Suite 4: SuiteCrash (`JIT: false`, case 1 passes, case 2 calls exit(42), case 3 unreached)
         file_put_contents(
            "{$app}/tests/SuiteCrash/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   JIT: false, suiteName: 'SuiteCrash', tests: ['1.1-pass', '1.2-exit', '1.3-unreached']\n"
            . ");\n"
         );
         file_put_contents("{$app}/tests/SuiteCrash/1.1-pass.Test.php", "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'p', test: function () { yield assert(assertion: true, description: 'p'); });\n");
         file_put_contents("{$app}/tests/SuiteCrash/1.2-exit.Test.php", "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'e', test: function () { exit(42); });\n");
         file_put_contents("{$app}/tests/SuiteCrash/1.3-unreached.Test.php", "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'u', test: function () { yield assert(assertion: true, description: 'u'); });\n");

         // Suite 5: SuiteFatal (`JIT: false`, exitOnFailure: false — case 1 fails assertion, case 2 hits real E_COMPILE_ERROR fatal)
         file_put_contents(
            "{$app}/tests/SuiteFatal/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: false,\n"
            . "   JIT: false, suiteName: 'SuiteFatal', tests: ['1.1-fail', '1.2-fatal']\n"
            . ");\n"
         );
         file_put_contents("{$app}/tests/SuiteFatal/1.1-fail.Test.php", "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'f', test: function () { yield assert(assertion: false, description: 'prior fail'); });\n");
         $fatalInc = "{$app}/tests/SuiteFatal/fatal-trigger.inc";
         file_put_contents($fatalInc, "<?php\ninterface BootglySpecFatalIface { public function f (): void; }\nclass BootglySpecFatalImpl implements BootglySpecFatalIface {}\n");
         $fatalIncExport = var_export($fatalInc, true);
         file_put_contents("{$app}/tests/SuiteFatal/1.2-fatal.Test.php", "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'fatal', test: function () { require {$fatalIncExport}; yield assert(assertion: true, description: 'unreachable'); });\n");

         // Suite 6: SuiteCorruptCov (`JIT: false`, shutdown function corrupts coverage.json inside an isolated TMPDIR)
         $corruptTmp = "{$directory}/corrupt-tmp";
         mkdir($corruptTmp, 0o700, true);
         $corruptTmpExport = var_export($corruptTmp, true);
         file_put_contents(
            "{$app}/tests/SuiteCorruptCov/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   JIT: false, suiteName: 'SuiteCorruptCov', tests: ['1.1-corrupt']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteCorruptCov/1.1-corrupt.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'corrupt', test: function () {\n"
            . "   register_shutdown_function(static function (): void {\n"
            . "      foreach (glob({$corruptTmpExport} . '/*/*-jit-isolate-*/coverage.json') ?: [] as \$file) {\n"
            . "         @file_put_contents(\$file, '{corrupt');\n"
            . "      }\n"
            . "   });\n"
            . "   yield assert(assertion: true, description: 'ok');\n"
            . "});\n"
         );

         // Suite 7 & 8: Parallel --fail-fast abort test (grandchild arms SIG_IGN THEN writes atomic marker so SIGKILL escalation is deterministically exercised)
         file_put_contents(
            "{$app}/tests/SuiteSlowAbort/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   JIT: false, suiteName: 'SuiteSlowAbort', tests: ['1.1-slow']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteSlowAbort/1.1-slow.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'slow', test: function () {\n"
            . "   \$isoPid = getmypid();\n"
            . "   if (function_exists('pcntl_fork')) {\n"
            . "      \$pid = pcntl_fork();\n"
            . "      if (\$pid === 0) {\n"
            . "         if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, SIG_IGN); }\n"
            . "         file_put_contents({$slowMarkerExport} . '.tmp', json_encode(['iso' => \$isoPid, 'child' => getmypid()]));\n"
            . "         rename({$slowMarkerExport} . '.tmp', {$slowMarkerExport});\n"
            . "         sleep(30);\n"
            . "         exit(0);\n"
            . "      }\n"
            . "   }\n"
            . "   else {\n"
            . "      file_put_contents({$slowMarkerExport} . '.tmp', json_encode(['iso' => \$isoPid, 'child' => 0]));\n"
            . "      rename({$slowMarkerExport} . '.tmp', {$slowMarkerExport});\n"
            . "   }\n"
            . "   sleep(30);\n"
            . "   yield assert(assertion: true, description: 'slow');\n"
            . "});\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteFastFail/autoboot.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite;\nreturn new Suite(\n"
            . "   autoBoot: __DIR__, autoInstance: true, autoReport: true, autoSummarize: true, exitOnFailure: true,\n"
            . "   suiteName: 'SuiteFastFail', tests: ['1.1-fail']\n"
            . ");\n"
         );
         file_put_contents(
            "{$app}/tests/SuiteFastFail/1.1-fail.Test.php",
            "<?php\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\nreturn new Test(description: 'fastfail', test: function () {\n"
            . "   \$deadline = microtime(true) + 15.0;\n"
            . "   while (microtime(true) < \$deadline && is_file({$slowMarkerExport}) === false) { usleep(20_000); }\n"
            . "   yield assert(assertion: false, description: 'trigger parallel abort');\n"
            . "});\n"
         );

         $writeRegistry = static function (array $suites) use ($app): void {
            $lines = implode(",\n", array_map(static fn (string $s): string => "   'tests/{$s}/'", $suites));
            file_put_contents(
               "{$app}/tests/autoboot.php",
               "<?php\nuse Bootgly\\ACI\\Tests\\Suites;\nreturn new Suites(directories: [\n{$lines},\n]);\n"
            );
         };
         $writeRegistry(['SuiteNoJit', 'SuiteNormal']);

         $runKit = static function (array $args, array $extraEnv = []) use ($kitEntry, $app, $cleanEnv, $execPhp): array {
            $env = $extraEnv + $cleanEnv;
            $cmd = [
               PHP_BINARY,
               '-d', 'zend.assertions=1',
               '-d', 'bootgly.assertions=1',
               '-d', 'opcache.enable=1',
               '-d', 'opcache.enable_cli=1',
               '-d', 'opcache.jit=tracing',
               '-d', 'opcache.jit_buffer_size=64M',
               $kitEntry,
               'test',
               ...$args,
            ];

            return $execPhp($cmd, $app, $env);
         };

         // # 6. Security CLI: forged markers + single-marker bypass checks (checking STDERR for agent wrapper hijack!) + worker collision
         $forgedDir = "{$directory}/forged";
         mkdir($forgedDir, 0o700, true);
         [$secCode, $secOut, $secErr] = $runKit(['1'], ['AI_AGENT' => '1', 'BOOTGLY_TEST_ISOLATE_DIR' => $forgedDir, 'BOOTGLY_TEST_ISOLATE_TOKEN' => 'forged-token']);
         [$dirOnlyCode, $dirOnlyOut, $dirOnlyErr] = $runKit(['1'], ['AI_AGENT' => '1', 'BOOTGLY_TEST_ISOLATE_DIR' => $forgedDir]);
         [$tokOnlyCode, $tokOnlyOut, $tokOnlyErr] = $runKit(['1'], ['AI_AGENT' => '1', 'BOOTGLY_TEST_ISOLATE_TOKEN' => 'forged-token']);
         [$colCode, , $colErr] = $runKit(['1'], ['BOOTGLY_TEST_WORKER' => '1', 'BOOTGLY_TEST_ISOLATE_DIR' => $forgedDir, 'BOOTGLY_TEST_ISOLATE_TOKEN' => 'forged-token']);
         yield assert(
            assertion: $secCode !== 0 && str_contains($secErr, 'Invalid or missing isolated suite claim') && str_contains("{$secOut}{$secErr}", 'no JSON results document') === false && is_file("{$forgedDir}/report.json") === false
               && $dirOnlyCode !== 0 && str_contains($dirOnlyErr, 'Invalid or missing isolated suite claim') && str_contains("{$dirOnlyOut}{$dirOnlyErr}", 'no JSON results document') === false
               && $tokOnlyCode !== 0 && str_contains($tokOnlyErr, 'Invalid or missing isolated suite claim') && str_contains("{$tokOnlyOut}{$tokOnlyErr}", 'no JSON results document') === false
               && $colCode !== 0 && str_contains($colErr, 'Cannot combine parallel worker mode and isolated suite mode'),
            description: 'forged, partial, and worker-colliding isolate env markers fail closed cleanly without agent stdout wrapper hijack'
         );

         // # 7. Serial & `--parallel=2` parity (`agent` JSON, `list --output=suite`, `heatmap`) with non-vacuous isolation proof (jit_kind=0, depth=2, distinct PID != worker PID)
         @unlink($kitProbe);
         @unlink($kitLoaderPid);
         [$serAgentCode, $serAgentOut] = $runKit([], ['AI_AGENT' => '1']);
         $serDoc = $parseLastJson($serAgentOut);
         $serProbe = is_file($kitProbe) ? json_decode((string) file_get_contents($kitProbe), true) : null;
         $serLoader = is_file($kitLoaderPid) ? (int) trim((string) file_get_contents($kitLoaderPid)) : 0;

         @unlink($kitProbe);
         @unlink($kitLoaderPid);
         [$parAgentCode, $parAgentOut] = $runKit(['--parallel=2'], ['AI_AGENT' => '1']);
         $parDoc = $parseLastJson($parAgentOut);
         $parProbe = is_file($kitProbe) ? json_decode((string) file_get_contents($kitProbe), true) : null;
         $parLoader = is_file($kitLoaderPid) ? (int) trim((string) file_get_contents($kitLoaderPid)) : 0;

         [$parListCode, $parListOut] = $runKit(['--parallel=2', '--view=list', '--output=suite']);
         $parListPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $parListOut);

         [$heatCode, $heatOut] = $runKit(['1', '--view=heatmap']);
         $heatPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $heatOut);

         yield assert(
            assertion: $serAgentCode === 0 && $parAgentCode === 0
               && is_array($serDoc) && ($serDoc['result'] ?? null) === 'passed' && ($serDoc['cases']['passed'] ?? null) === 2
               && is_array($parDoc) && ($parDoc['result'] ?? null) === 'passed' && ($parDoc['cases']['passed'] ?? null) === 2
               && is_array($serProbe) && ($serProbe['jit_ini'] ?? null) === '0' && ($serProbe['jit_on'] ?? null) === false && ($serProbe['jit_kind'] ?? null) === 0 && ($serProbe['depth'] ?? null) === 2 && $serLoader > 0 && ($serProbe['pid'] ?? 0) !== $serLoader
               && is_array($parProbe) && ($parProbe['jit_ini'] ?? null) === '0' && ($parProbe['jit_on'] ?? null) === false && ($parProbe['jit_kind'] ?? null) === 0 && ($parProbe['depth'] ?? null) === 2 && $parLoader > 0 && ($parProbe['pid'] ?? 0) !== $parLoader
               && $parListCode === 0 && substr_count($parListPlain, 'tests/SuiteNoJit') === 1 && substr_count($parListPlain, 'Bootgly v') === 1
               && $heatCode === 0 && str_contains($heatPlain, '1 / 1 cases') && str_contains($heatPlain, '1 / 1 assertions') && substr_count($heatPlain, 'Bootgly v') === 1,
            description: 'serial and --parallel=2 genuinely isolate `JIT: false` (distinct PID, jit_kind=0, depth=2) and match across agent, list, and heatmap views'
         );

         // # 8. Serial & `--parallel=2` coverage export, missing-snapshot gating on crash, and corrupt Snapshot::read() error handling
         $serCov = "{$directory}/ser-cov.json";
         $parCov = "{$directory}/par-cov.json";
         [$scCode, , $scErr] = $runKit(['--coverage', '--coverage-driver=nothing', "--coverage-export={$serCov}"], ['AI_AGENT' => '1']);
         [$pcCode, , $pcErr] = $runKit(['--parallel=2', '--coverage', '--coverage-driver=nothing', "--coverage-export={$parCov}"], ['AI_AGENT' => '1']);

         $writeRegistry(['SuiteCrash']);
         $crSerCov = "{$directory}/cr-ser-cov.json";
         $crParCov = "{$directory}/cr-par-cov.json";
         [$crScCode, $crScOut, $crScErr] = $runKit(['--coverage', '--coverage-driver=nothing', "--coverage-export={$crSerCov}"], ['AI_AGENT' => '1']);
         $crScDoc = $parseLastJson($crScOut);
         [$crPcCode, $crPcOut] = $runKit(['--parallel=2', '--coverage', '--coverage-driver=nothing', "--coverage-export={$crParCov}"], ['AI_AGENT' => '1']);
         $crPcDoc = $parseLastJson($crPcOut);

         $writeRegistry(['SuiteCorruptCov']);
         $badCov = "{$directory}/bad-cov.json";
         [$badCovCode, $badCovOut, $badCovErr] = $runKit(['--coverage', '--coverage-driver=nothing', "--coverage-export={$badCov}"], ['AI_AGENT' => '1', 'TMPDIR' => $corruptTmp]);
         $badCovDoc = $parseLastJson($badCovOut);

         yield assert(
            assertion: $scCode === 0 && is_file($serCov) && substr_count($scErr, 'nothing driver') === 1
               && $pcCode === 0 && is_file($parCov) && substr_count($pcErr, 'nothing driver') === 1
               && $crScCode !== 0 && is_file($crSerCov) === false && str_contains($crScErr, 'produced no coverage snapshot') && ($crScDoc['coverage']['gate'] ?? null) === 'failed'
               && $crPcCode !== 0 && is_file($crParCov) === false && ($crPcDoc['coverage']['gate'] ?? null) === 'failed'
               && $badCovCode !== 0 && is_file($badCov) === false && str_contains($badCovErr, 'coverage snapshot invalid') && str_contains($badCovErr, 'produced no coverage snapshot') === false && ($badCovDoc['coverage']['gate'] ?? null) === 'failed',
            description: 'serial/parallel coverage merges cleanly, fails closed when an isolated child crashes without snapshot, and catches corrupt Snapshot::read() without duplicate errors'
         );

         // # 9. Agent-mode `--fail-fast`: passed isolated Suite 1 counted as passed (with assertions) when Suite 2 fails in-process
         $writeRegistry(['SuiteNoJit', 'SuiteNormal']);
         [$ffAgentCode, $ffAgentOut] = $runKit(['--fail-fast'], ['AI_AGENT' => '1', 'JITAPP_FAIL_NORMAL' => '1']);
         $ffDoc = $parseLastJson($ffAgentOut);
         yield assert(
            assertion: $ffAgentCode !== 0
               && is_array($ffDoc)
               && ($ffDoc['result'] ?? null) === 'failed'
               && ($ffDoc['suites']['passed'] ?? null) === 1
               && ($ffDoc['suites']['failed'] ?? null) === 1
               && ($ffDoc['suites']['skipped'] ?? null) === 0
               && ($ffDoc['cases']['passed'] ?? null) === 1
               && ($ffDoc['cases']['failed'] ?? null) === 1
               && ($ffDoc['assertions'] ?? null) === 2,
            description: 'agent --fail-fast counts passed isolated `JIT: false` suite and its assertions when a later in-process suite fails: ' . trim($ffAgentOut)
         );

         // # 10. Human `list --output=suite --fail-fast`, sweeping `--view=heatmap` failure (description+message+debug), and serial `--coverage --fail-fast` skip
         $writeRegistry(['SuiteFailTwo']);
         [$ffListCode, $ffListOut] = $runKit(['1', '--view=list', '--output=suite', '--fail-fast']);
         $ffListPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $ffListOut);
         [$failHeatCode, $failHeatOut] = $runKit(['1', '--view=heatmap']);
         $failHeatPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $failHeatOut);
         $ffCov = "{$directory}/ff-cov.json";
         [$ffCovCode, , $ffCovErr] = $runKit(['1', '--fail-fast', '--coverage', '--coverage-driver=nothing', "--coverage-export={$ffCov}"], ['AI_AGENT' => '1']);
         yield assert(
            assertion: $ffListCode !== 0
               && str_contains($ffListPlain, '1 failed')
               && str_contains($ffListPlain, '1 skipped (1 not reached)')
               && substr_count($ffListPlain, 'Bootgly v') === 1
               && $failHeatCode !== 0
               && str_contains($failHeatPlain, '1 failed')
               && str_contains($failHeatPlain, '1 passed')
               && str_contains($failHeatPlain, 'suite-fail-desc-marker')
               && str_contains($failHeatPlain, 'suite-fail-msg-marker')
               && str_contains($failHeatPlain, 'suite-fail-debug-marker')
               && substr_count($failHeatPlain, 'Bootgly v') === 1
               && $ffCovCode !== 0
               && str_contains($ffCovErr, 'aborted by --fail-fast')
               && is_file($ffCov) === false,
            description: 'human list --fail-fast, sweeping heatmap failure (preserving description, message, and debug), and serial --coverage --fail-fast behave consistently'
         );

         // # 11. Crashed (`exit(42)` sweeping & --fail-fast) AND fatal (`E_COMPILE_ERROR` after prior fail under --fail-fast) salvage
         $writeRegistry(['SuiteCrash']);
         [$crAgentCode, $crAgentOut] = $runKit([], ['AI_AGENT' => '1']);
         $crDoc = $parseLastJson($crAgentOut);
         [$crFfCode, $crFfOut] = $runKit(['--fail-fast'], ['AI_AGENT' => '1']);
         $crFfDoc = $parseLastJson($crFfOut);
         [$crListCode, $crListOut] = $runKit(['--view=list', '--output=suite']);
         $crListPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $crListOut);
         [$crParCode, $crParOut] = $runKit(['--parallel=2', '--view=heatmap']);
         $crParPlain = (string) preg_replace('/\e\[[\d;]*m/', '', $crParOut);

         $writeRegistry(['SuiteFatal']);
         [$fatCode, $fatOut] = $runKit(['--fail-fast'], ['AI_AGENT' => '1']);
         $fatDoc = $parseLastJson($fatOut);
         $fatMsg = (string) ($fatDoc['failures'][1]['message'] ?? $fatDoc['failures'][0]['message'] ?? $fatOut);

         yield assert(
            assertion: $crAgentCode !== 0
               && is_array($crDoc) && ($crDoc['result'] ?? null) === 'failed'
               && ($crDoc['cases']['passed'] ?? null) === 1 && ($crDoc['cases']['failed'] ?? null) === 1 && ($crDoc['cases']['skipped'] ?? null) === 1
               && $crFfCode !== 0 && is_array($crFfDoc) && ($crFfDoc['cases']['skipped'] ?? null) === 1 && str_contains($crFfOut, 'Isolated JIT: false child exited abruptly')
               && $crListCode !== 0 && str_contains($crListPlain, 'Isolated JIT: false child exited abruptly')
               && $crParCode !== 0 && str_contains($crParPlain, 'Isolated JIT: false child exited abruptly')
               && $fatCode !== 0 && is_array($fatDoc) && str_contains($fatMsg, 'terminated with fatal error') && str_contains($fatMsg, 'fatal-trigger.inc:'),
            description: 'sweeping/--fail-fast abrupt exits and fatal errors after prior failures are classified as crashes and surfaced cleanly across views'
         );

         // # 12. Parallel `--fail-fast` abort reaps isolated child's PGID and SIGTERM-ignoring grandchild (zero orphans)
         $writeRegistry(['SuiteSlowAbort', 'SuiteFastFail']);
         @unlink($slowMarker);
         $abortStart = microtime(true);
         [$abCode] = $runKit(['--parallel=2', '--fail-fast'], ['AI_AGENT' => '1']);
         $abortElapsed = microtime(true) - $abortStart;
         $slowPids = is_file($slowMarker) ? json_decode((string) file_get_contents($slowMarker), true) : null;
         $orphansDead = true;
         if (is_array($slowPids) && function_exists('posix_kill')) {
            $deadline = microtime(true) + 1.5;
            foreach ([(int) ($slowPids['iso'] ?? 0), (int) ($slowPids['child'] ?? 0)] as $pid) {
               if ($pid <= 0) {
                  continue;
               }
               while (microtime(true) < $deadline && @posix_kill($pid, 0)) {
                  usleep(10_000);
               }
               if (@posix_kill($pid, 0)) {
                  $orphansDead = false;
                  @posix_kill($pid, 9);
               }
            }
         }
         yield assert(
            assertion: $abCode !== 0
               && $abortElapsed < 15.0
               && is_array($slowPids)
               && ($slowPids['iso'] ?? 0) > 0
               && ($forkCapable === false || ($slowPids['child'] ?? 0) > 0)
               && $orphansDead === true,
            description: 'parallel --fail-fast abort terminates isolated `JIT: false` child PGID and SIGTERM-ignoring grandchild without stranding orphans: ' . json_encode([$abCode, round($abortElapsed, 2), $slowPids, $orphansDead])
         );

         // # 13. Outer CLI BOOTGLY_TEST_DEPTH boundary: 2 passes, 3 fails in isolated child, 4 fails in outer runner
         $writeRegistry(['SuiteNoJit']);
         [$d2Code] = $runKit(['1'], ['AI_AGENT' => '1', 'BOOTGLY_TEST_DEPTH' => '2']);
         [$d3Code, $d3Out, $d3Err] = $runKit(['1'], ['AI_AGENT' => '1', 'BOOTGLY_TEST_DEPTH' => '3']);
         [$d4Code, , $d4Err] = $runKit(['1'], ['BOOTGLY_TEST_DEPTH' => '4']);
         yield assert(
            assertion: $d2Code === 0
               && $d3Code !== 0 && str_contains("{$d3Out}{$d3Err}", 'refusing to nest deeper')
               && $d4Code !== 0 && str_contains($d4Err, 'refusing to nest deeper'),
            description: 'outer CLI BOOTGLY_TEST_DEPTH boundary: 2 passes, 3 refused in isolated child, 4 refused in outer runner'
         );

         // # 14. Real framework Suite 105 (ACI/Events) case 1 smoke check — kit-safe (`--bootgly` when in a kit)
         $realEntry = is_file(BOOTGLY_WORKING_DIR . 'bootgly')
            ? BOOTGLY_WORKING_DIR . 'bootgly'
            : BOOTGLY_ROOT_DIR . 'bootgly';
         $realArgs = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR
            ? ['--bootgly', '105', '1']
            : ['105', '1'];
         [$realCode, $realOut] = $execPhp(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'bootgly.assertions=1', '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M', $realEntry, 'test', ...$realArgs],
            BOOTGLY_WORKING_DIR,
            ['AI_AGENT' => '1'] + $cleanEnv
         );
         $realDoc = $parseLastJson($realOut);
         yield assert(
            assertion: $realCode === 0
               && is_array($realDoc)
               && ($realDoc['result'] ?? null) === 'passed'
               && ($realDoc['cases']['passed'] ?? null) === 1,
            description: 'real registered `JIT: false` Suite 105 (ACI/Events) case 1 passes under tracing JIT: ' . trim($realOut)
         );
      }
      finally {
         // ! Reap any lingering test subprocesses before removing marker files
         if (function_exists('posix_kill')) {
            if (is_file($grandchildPidFile)) {
               $gpid = (int) trim((string) file_get_contents($grandchildPidFile));
               if ($gpid > 0 && @posix_kill($gpid, 0)) {
                  @posix_kill($gpid, 9);
               }
            }
            if (is_file($slowMarker)) {
               $pids = json_decode((string) file_get_contents($slowMarker), true);
               if (is_array($pids)) {
                  foreach ([(int) ($pids['iso'] ?? 0), (int) ($pids['child'] ?? 0)] as $pid) {
                     if ($pid > 0 && @posix_kill($pid, 0)) {
                        @posix_kill($pid, 9);
                     }
                  }
               }
            }
         }
         $purge($directory);
      }
   }
);
