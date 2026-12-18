<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_STORAGE_DIR;
use const LOCK_EX;
use const LOCK_UN;
use const PHP_BINARY;
use function array_diff;
use function array_values;
use function assert;
use function chmod;
use function clearstatcache;
use function dirname;
use function escapeshellarg;
use function exec;
use function fclose;
use function feof;
use function fflush;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function is_float;
use function is_int;
use function is_link;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function microtime;
use function mkdir;
use function mktime;
use function posix_geteuid;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function rmdir;
use function scandir;
use function shell_exec;
use function str_contains;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function symlink;
use function trim;
use function umask;
use function uniqid;
use function unlink;
use function usleep;
use ReflectionMethod;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Context;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Schedule;
use Bootgly\ACI\Schedule\Events;
use Bootgly\ACI\Schedule\Lock;
use Bootgly\ACI\Schedule\State;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Schedule\State & Lock: per-project isolation, concurrent writers, corrupt state recovery/refusal, mkdir errors and safe lock ids',
   test: function () {
      $suffix = getmypid() . '_' . uniqid();
      $alpha = "SchedAlpha_{$suffix}";
      $beta = "SchedBeta_{$suffix}";
      $readOnly = "SchedReadOnly_{$suffix}";
      $corruptNoBak = "SchedCorrupt_{$suffix}";
      $corruptBoth = "SchedCorruptBoth_{$suffix}";
      $badDir = "SchedBadDir_{$suffix}";
      $releaseSlug = "SchedRelease_{$suffix}";
      $previous = Context::$project;

      $removeTree = static function (string $path) use (&$removeTree): void {
         if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
         }
         $entries = @scandir($path);
         if ($entries === false) {
            return;
         }
         foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $removeTree("{$path}/{$entry}");
         }
         @rmdir($path);
      };

      try {
         // # 1. Read-only construction never creates schedule/ or state.json.lock
         Context::bind($readOnly);
         $FreshState = new State();
         $freshDir = dirname($FreshState->file);
         $freshMissingDir = is_dir($freshDir) === false;
         $freshMissingLock = is_file("{$freshDir}/state.json.lock") === false;
         $freshZero = $FreshState->fetch('unseen') === 0;

         mkdir($freshDir, 0700, true);
         file_put_contents($FreshState->file, '{"existing":12345}');
         $ExistingState = new State();
         $existingRead = $ExistingState->fetch('existing') === 12345;
         $existingStillNoLock = is_file("{$freshDir}/state.json.lock") === false;

         yield assert(
            assertion: $freshMissingDir === true
               && $freshMissingLock === true
               && $freshZero === true
               && $existingRead === true
               && $existingStillNoLock === true,
            description: 'read-only new State() creates neither schedule/ nor state.json.lock, and reads existing state.json without creating a lock file'
         );

         // # 2. Per-project isolation
         Context::bind($alpha);
         $AlphaState = new State();
         $AlphaLock = new Lock('cleanup');

         Context::bind($beta);
         $BetaState = new State();
         $BetaLock = new Lock('cleanup');

         $alphaAcquired = $AlphaLock->acquire();
         $betaAcquired = $BetaLock->acquire();
         $AlphaState->update('cleanup', 1000);
         $BetaState->update('cleanup', 2000);

         Context::bind($alpha);
         $AlphaReloaded = new State();
         Context::bind($beta);
         $BetaReloaded = new State();

         $AlphaLock->release();
         $BetaLock->release();

         yield assert(
            assertion: str_contains($AlphaState->file, "projects/{$alpha}/schedule/state.json")
               && str_contains($BetaState->file, "projects/{$beta}/schedule/state.json")
               && str_contains($AlphaLock->file, "projects/{$alpha}/schedule/cleanup.lock")
               && str_contains($BetaLock->file, "projects/{$beta}/schedule/cleanup.lock")
               && $alphaAcquired === true
               && $betaAcquired === true
               && $AlphaReloaded->fetch('cleanup') === 1000
               && $BetaReloaded->fetch('cleanup') === 2000,
            description: 'two projects with same-named job "cleanup" have isolated state files and non-colliding locks'
         );

         // # 3. In-process stale-snapshot concurrent writers and non-resurrection of externally removed jobs
         Context::bind($alpha);
         $WriterA = new State();
         $WriterB = new State();
         $WriterA->update('backup', 1000);
         $WriterB->update('report', 2000);
         $WriterA->update('backup', 3000);
         $WriterB->update('backup', 1500);
         $WriterB->update('other', 4000);

         $Merged = new State();
         $mergedOk = $Merged->fetch('backup') === 3000
            && $Merged->fetch('report') === 2000
            && $Merged->fetch('other') === 4000;

         // Externally remove 'report' from both state.json and state.json.bak while $WriterB still caches it
         $pruned = '{"cleanup":1000,"backup":3000,"other":4000}';
         file_put_contents($WriterB->file, $pruned);
         file_put_contents("{$WriterB->file}.bak", $pruned);
         $WriterB->update('fresh', 5000);

         $AfterPrune = new State();
         yield assert(
            assertion: $mergedOk === true
               && $AfterPrune->fetch('backup') === 3000
               && $AfterPrune->fetch('other') === 4000
               && $AfterPrune->fetch('fresh') === 5000
               && $AfterPrune->fetch('report') === 0
               && $WriterB->fetch('report') === 0,
            description: 'stale-snapshot writers re-read on-disk state under flock without dropping sibling keys or resurrecting externally deleted jobs'
         );

         // # 4. True multi-process concurrent writers
         if (function_exists('proc_open') === true) {
            $workerScript = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
$State = new Bootgly\ACI\Schedule\State();
$prefix = $argv[4];
for ($i = 0; $i < 15; $i++) {
   $State->update("{$prefix}_{$i}", 10000 + $i);
}
PHP;
            $pipesA = [];
            $pipesB = [];
            $ProcessA = proc_open(
               [PHP_BINARY, '-r', $workerScript, BOOTGLY_ROOT_DIR, BOOTGLY_STORAGE_DIR, $alpha, 'procA'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipesA
            );
            $ProcessB = proc_open(
               [PHP_BINARY, '-r', $workerScript, BOOTGLY_ROOT_DIR, BOOTGLY_STORAGE_DIR, $alpha, 'procB'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipesB
            );

            $exitA = -1;
            $exitB = -1;
            if (is_resource($ProcessA)) {
               stream_get_contents($pipesA[1]);
               stream_get_contents($pipesA[2]);
               fclose($pipesA[1]);
               fclose($pipesA[2]);
               $exitA = proc_close($ProcessA);
            }
            if (is_resource($ProcessB)) {
               stream_get_contents($pipesB[1]);
               stream_get_contents($pipesB[2]);
               fclose($pipesB[1]);
               fclose($pipesB[2]);
               $exitB = proc_close($ProcessB);
            }

            Context::bind($alpha);
            $AfterRace = new State();
            $allPresent = true;
            for ($i = 0; $i < 15; $i++) {
               if ($AfterRace->fetch("procA_{$i}") !== 10000 + $i || $AfterRace->fetch("procB_{$i}") !== 10000 + $i) {
                  $allPresent = false;
                  break;
               }
            }
            $decoded = json_decode((string) file_get_contents($AfterRace->file), true);

            yield assert(
               assertion: $exitA === 0 && $exitB === 0 && $allPresent === true && is_array($decoded),
               description: 'two concurrent OS processes updating state.json preserve every single entry and keep valid JSON'
            );
         }

         // # 5. Corrupt state.json WITH valid backup recovers without resetting Catchups::Once
         Context::bind($beta);
         $Seed = new State();
         $past = mktime(3, 0, 0, 6, 1, 2026);
         $now = mktime(10, 0, 0, 6, 11, 2026);
         $Seed->update('cu_once', $past);

         // Corrupt state.json externally while state.json.bak holds the valid snapshot
         file_put_contents($Seed->file, '{corrupt-json-truncated');

         $stderrOutput = '';
         if (function_exists('proc_open') === true) {
            $recoverScript = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
$past = (int) $argv[4];
$now = (int) $argv[5];
$State = new Bootgly\ACI\Schedule\State();
$fetched = $State->fetch('cu_once');
$ran = 0;
$Schedule = new Bootgly\ACI\Schedule();
$Schedule->add('cu_once', static function () use (&$ran): void {
   $ran++;
})->repeat(Bootgly\ACI\Schedule\Frequencies::Daily, at: '03:00')
  ->recover(Bootgly\ACI\Schedule\Catchups::Once);
$Schedule->recover($now);
echo "fetched={$fetched};ran={$ran}";
PHP;
            $pipes = [];
            $Process = proc_open(
               [PHP_BINARY, '-r', $recoverScript, BOOTGLY_ROOT_DIR, BOOTGLY_STORAGE_DIR, $beta, (string) $past, (string) $now],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes
            );
            $stdout = '';
            $exit = -1;
            if (is_resource($Process)) {
               $stdout = (string) stream_get_contents($pipes[1]);
               $stderrOutput = (string) stream_get_contents($pipes[2]);
               fclose($pipes[1]);
               fclose($pipes[2]);
               $exit = proc_close($Process);
            }

            $Healed = new State();
            yield assert(
               assertion: $exit === 0
                  && $stdout === "fetched={$past};ran=1"
                  && str_contains($stderrOutput, 'detected corrupt state file')
                  && is_file("{$Seed->file}.corrupt") === true
                  && file_get_contents("{$Seed->file}.corrupt") === '{corrupt-json-truncated'
                  && $Healed->fetch('cu_once') === $now,
               description: 'corrupt state.json logs loudly, recovers from state.json.bak without resetting Catchups::Once, quarantines corrupt bytes, and heals atomically'
            );
         }

         // # 6. Corrupt state.json WITHOUT backup (and when BOTH state.json and state.json.bak are corrupt)
         Context::bind($corruptNoBak);
         $corruptDir = Context::locate('schedule/');
         mkdir($corruptDir, 0755, true);
         $corruptFile = "{$corruptDir}state.json";
         file_put_contents($corruptFile, '{corrupt-without-backup');

         Context::bind($corruptBoth);
         $bothDir = Context::locate('schedule/');
         mkdir($bothDir, 0755, true);
         $bothFile = "{$bothDir}state.json";
         $bothBak = "{$bothDir}state.json.bak";
         file_put_contents($bothFile, '[]');
         file_put_contents($bothBak, '{corrupt-backup');

         if (function_exists('proc_open') === true) {
            $noBakScript = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
try {
   new Bootgly\ACI\Schedule\State();
   echo 'no-throw';
}
catch (RuntimeException $Exception) {
   echo 'threw:' . $Exception->getMessage();
}
PHP;
            $runCorruptProbe = static function (string $slug) use ($noBakScript): array {
               $pipes = [];
               $Process = proc_open(
                  [PHP_BINARY, '-r', $noBakScript, BOOTGLY_ROOT_DIR, BOOTGLY_STORAGE_DIR, $slug],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $pipes
               );
               $stdout = '';
               $stderr = '';
               if (is_resource($Process)) {
                  $stdout = (string) stream_get_contents($pipes[1]);
                  $stderr = (string) stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  proc_close($Process);
               }
               return [$stdout, $stderr];
            };

            [$stdoutNoBak, $stderrNoBak] = $runCorruptProbe($corruptNoBak);
            [$stdoutBoth, $stderrBoth] = $runCorruptProbe($corruptBoth);

            yield assert(
               assertion: str_contains($stdoutNoBak, 'threw:Corrupt schedule state file')
                  && str_contains($stderrNoBak, 'no valid backup available')
                  && file_get_contents($corruptFile) === '{corrupt-without-backup'
                  && str_contains($stdoutBoth, 'threw:Corrupt schedule state file')
                  && str_contains($stderrBoth, 'no valid backup available')
                  && file_get_contents($bothFile) === '[]'
                  && file_get_contents($bothBak) === '{corrupt-backup',
               description: 'corrupt state.json with no backup or corrupt backup logs loudly, throws RuntimeException, and preserves files untouched'
            );
         }

         // # 7. State::parse() rejects non-object JSON and non-numeric timestamps
         Context::bind($alpha);
         $Parser = new State();
         $Parse = new ReflectionMethod(State::class, 'parse');
         $checkReject = static function (string $payload, string $expectedNeedle) use ($Parser, $Parse): bool {
            $reason = '';
            $result = $Parse->invokeArgs($Parser, [$payload, &$reason]);
            return $result === null && str_contains($reason, $expectedNeedle);
         };
         $okReason = '';
         $emptyObj = $Parse->invokeArgs($Parser, ['{}', &$okReason]);
         $validObj = $Parse->invokeArgs($Parser, ['{"a":100,"b":"200"}', &$okReason]);

         yield assert(
            assertion: $checkReject('[]', 'expected JSON object')
               && $checkReject('[1,2]', 'expected JSON object')
               && $checkReject('"str"', 'expected JSON object')
               && $checkReject('123', 'expected JSON object')
               && $checkReject('{"job":"not-a-number"}', 'non-numeric timestamp')
               && $checkReject('{"job":true}', 'non-numeric timestamp')
               && $checkReject('{"job":null}', 'non-numeric timestamp')
               && $emptyObj === []
               && $validObj === ['a' => 100, 'b' => 200],
            description: 'State::parse() rejects non-object JSON ([], "str", 123) and non-numeric timestamps while accepting valid JSON objects'
         );

         // # 8. Non-directory schedule path throws RuntimeException on State::__construct(), State::update(), and Lock
         Context::bind($badDir);
         $badParent = dirname(Context::locate('schedule'));
         mkdir($badParent, 0755, true);
         $BadState = new State();
         file_put_contents("{$badParent}/schedule", 'not-a-directory');

         $stateReadThrew = false;
         try {
            new State();
         }
         catch (RuntimeException) {
            $stateReadThrew = true;
         }

         $stateDirThrew = false;
         try {
            $BadState->update('job', 1000);
         }
         catch (RuntimeException) {
            $stateDirThrew = true;
         }

         $lockDirThrew = false;
         try {
            new Lock('job');
         }
         catch (RuntimeException) {
            $lockDirThrew = true;
         }

         yield assert(
            assertion: $stateReadThrew === true && $stateDirThrew === true && $lockDirThrew === true,
            description: 'State::__construct(), State::update(), and Lock all throw RuntimeException when schedule/ is a non-directory'
         );

         // # 9. Schedule::dispatch() emits Events::Failed when Lock throws and releases Lock when State::update() throws
         $Emitter = Emitter::$Instance;
         $lockFailedPayload = null;
         $listener = static function (Emission $Emission) use (&$lockFailedPayload): void {
            $lockFailedPayload = $Emission->payload;
         };
         $Emitter->listen(Events::Failed, $listener);
         $lockJobRan = 0;
         try {
            Context::bind($badDir);
            @unlink("{$badParent}/schedule");
            $BadSchedule = new Schedule();
            file_put_contents("{$badParent}/schedule", 'not-a-directory');
            $BadSchedule->add('lock_boom', static function () use (&$lockJobRan): void {
               $lockJobRan++;
            })->repeat('* * * * *')->lock();
            $BadSchedule->tick(mktime(10, 0, 0, 6, 11, 2026));
         }
         finally {
            $Emitter->forget(Events::Failed, $listener);
         }

         Context::bind($releaseSlug);
         $releaseDir = Context::locate('schedule/');
         mkdir("{$releaseDir}state.json.lock", 0700, true);
         $ReleaseSchedule = new Schedule();
         $releaseJobRan = 0;
         $ReleaseSchedule->add('release_test', static function () use (&$releaseJobRan): void {
            $releaseJobRan++;
         })->repeat('* * * * *')->lock();
         $updateThrew = false;
         try {
            $ReleaseSchedule->tick(mktime(10, 0, 0, 6, 11, 2026));
         }
         catch (RuntimeException) {
            $updateThrew = true;
         }
         $ProbeLock = new Lock('release_test');
         $reacquired = $ProbeLock->acquire();
         $ProbeLock->release();

         yield assert(
            assertion: $lockJobRan === 0
               && is_array($lockFailedPayload)
               && $lockFailedPayload[0] === 'lock_boom'
               && $lockFailedPayload[1] instanceof Throwable
               && $releaseJobRan === 1
               && $updateThrew === true
               && $reacquired === true,
            description: 'Schedule::dispatch() emits Events::Failed when Lock throws and releases Lock in finally even when State::update() throws'
         );

         // # 10. Job ID sanitization in Lock prevents slash failure, traversal, and collisions
         Context::bind($alpha);
         $SlashLock = new Lock('reports/daily');
         $UnderscoreLock = new Lock('reports_daily');
         $StateNameLock = new Lock('state.json');
         $TraversalLock = new Lock('../escape');
         $NullLock = new Lock("bad\0id");

         $slashRan = 0;
         $Schedule = new Schedule();
         $Schedule->add('reports/daily', static function () use (&$slashRan): void {
            $slashRan++;
         })->repeat('* * * * *')->lock();
         $Schedule->tick(mktime(10, 0, 0, 6, 11, 2026));

         $schedDir = dirname($SlashLock->file);
         yield assert(
            assertion: $SlashLock->file !== $UnderscoreLock->file
               && $StateNameLock->file !== "{$schedDir}/state.json.lock"
               && dirname($TraversalLock->file) === $schedDir
               && dirname($NullLock->file) === $schedDir
               && $NullLock->acquire() === true
               && $slashRan === 1,
            description: 'Lock sanitizes slashes/dots/NULs without collisions, keeps files inside schedule/, and executes locked slash-named jobs'
         );
         $NullLock->release();

         // # 11. Isolated storage permissions (umask 0002 & 0077, standard & sticky 1775) + symlink refusals
         if (function_exists('proc_open') === true) {
            $hardeningBase = Temporaries::reserve('schedule-hardening');
            try {
               $probe = static function (string $storageDir, string $code): array {
                  $bootstrap = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
PHP;
                  $pipes = [];
                  $Process = proc_open(
                     [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$code}", BOOTGLY_ROOT_DIR, $storageDir],
                     [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return [-1, '', ''];
                  }
                  $stdout = (string) stream_get_contents($pipes[1]);
                  $stderr = (string) stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  $exit = proc_close($Process);

                  return [$exit, $stdout, $stderr];
               };

               $probeBounded = static function (string $storageDir, string $code, float $timeout = 5.0): array {
                  $bootstrap = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
PHP;
                  $pipes = [];
                  $Process = proc_open(
                     [PHP_BINARY, '-d', 'opcache.jit=0', '-r', "{$bootstrap}\n{$code}", BOOTGLY_ROOT_DIR, $storageDir],
                     [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return [-1, '', '', false];
                  }
                  stream_set_blocking($pipes[1], false);
                  stream_set_blocking($pipes[2], false);
                  $stdout = '';
                  $stderr = '';
                  $exit = -1;
                  $timedOut = false;
                  $deadline = microtime(true) + $timeout;
                  while (true) {
                     $stdout .= (string) @stream_get_contents($pipes[1]);
                     $stderr .= (string) @stream_get_contents($pipes[2]);
                     $status = proc_get_status($Process);
                     if ($status['running'] === false) {
                        $exit = (int) $status['exitcode'];
                        break;
                     }
                     if (microtime(true) >= $deadline) {
                        $timedOut = true;
                        @proc_terminate($Process, 9);
                        break;
                     }
                     usleep(10_000);
                  }
                  if ($timedOut === false) {
                     stream_set_blocking($pipes[1], true);
                     stream_set_blocking($pipes[2], true);
                  }
                  $stdout .= (string) @stream_get_contents($pipes[1]);
                  $stderr .= (string) @stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  $closed = proc_close($Process);
                  if ($exit === -1) {
                     $exit = $closed;
                  }

                  return [$exit, $stdout, $stderr, $timedOut];
               };

               $readLine = static function (mixed $stream, float $timeout = 5.0): string {
                  if (is_resource($stream) === false) {
                     return '';
                  }
                  stream_set_blocking($stream, false);
                  $buffer = '';
                  $deadline = microtime(true) + $timeout;
                  while (microtime(true) < $deadline) {
                     $remaining = $deadline - microtime(true);
                     if ($remaining <= 0.0) {
                        break;
                     }
                     $read = [$stream];
                     $write = null;
                     $except = null;
                     $sec = (int) $remaining;
                     $usec = (int) (($remaining - $sec) * 1_000_000);
                     $ready = @stream_select($read, $write, $except, $sec, $usec);
                     if ($ready === false) {
                        break;
                     }
                     if ($ready === 0) {
                        continue;
                     }
                     $chunk = @fread($stream, 1);
                     if ($chunk === false || $chunk === '') {
                        if (feof($stream) === true) {
                           break;
                        }
                        continue;
                     }
                     if ($chunk === "\n") {
                        break;
                     }
                     $buffer .= $chunk;
                  }

                  return trim($buffer);
               };

               $expectedProjectMode = posix_geteuid() === 0 ? 0755 : 0700;
               $cases = [
                  'std-0002' => [0755, 0002, 0755],
                  'std-0077' => [0755, 0077, 0755],
                  'acl-0002' => [01775, 0002, 01775],
                  'acl-0077' => [01775, 0077, 01775],
               ];
               $permResults = [];
               foreach ($cases as $label => [$storageMode, $mask, $expectedProjectsMode]) {
                  // State::update() without Lock
                  $stateStorage = "{$hardeningBase}/{$label}-state";
                  mkdir($stateStorage, 0755, true);
                  chmod($stateStorage, $storageMode);
                  [$sExit] = $probe($stateStorage, <<<PHP
umask({$mask});
Bootgly\\ABI\\Context::bind('StateOnly');
\$State = new Bootgly\\ACI\\Schedule\\State();
\$State->update('tick', 100);
PHP);
                  $sProjectsStat = @lstat("{$stateStorage}/projects");
                  $sProjectStat = @lstat("{$stateStorage}/projects/StateOnly");
                  $sSchedStat = @lstat("{$stateStorage}/projects/StateOnly/schedule");
                  $sLockStat = @lstat("{$stateStorage}/projects/StateOnly/schedule/state.json.lock");
                  $permResults["{$label}-state"] = $sExit === 0
                     && is_array($sProjectsStat) && (((int) $sProjectsStat['mode'] & 07777) === $expectedProjectsMode)
                     && is_array($sProjectStat) && (((int) $sProjectStat['mode'] & 07777) === $expectedProjectMode)
                     && is_array($sSchedStat) && (((int) $sSchedStat['mode'] & 07777) === 0700)
                     && is_array($sLockStat) && (((int) $sLockStat['mode'] & 07777) === 0600);

                  // Lock without State
                  $lockStorage = "{$hardeningBase}/{$label}-lock";
                  mkdir($lockStorage, 0755, true);
                  chmod($lockStorage, $storageMode);
                  [$lExit] = $probe($lockStorage, <<<PHP
umask({$mask});
Bootgly\\ABI\\Context::bind('LockOnly');
\$Lock = new Bootgly\\ACI\\Schedule\\Lock('job');
\$Lock->acquire();
\$Lock->release();
PHP);
                  $lProjectsStat = @lstat("{$lockStorage}/projects");
                  $lProjectStat = @lstat("{$lockStorage}/projects/LockOnly");
                  $lSchedStat = @lstat("{$lockStorage}/projects/LockOnly/schedule");
                  $lLockStat = @lstat("{$lockStorage}/projects/LockOnly/schedule/job.lock");
                  $permResults["{$label}-lock"] = $lExit === 0
                     && is_array($lProjectsStat) && (((int) $lProjectsStat['mode'] & 07777) === $expectedProjectsMode)
                     && is_array($lProjectStat) && (((int) $lProjectStat['mode'] & 07777) === $expectedProjectMode)
                     && is_array($lSchedStat) && (((int) $lSchedStat['mode'] & 07777) === 0700)
                     && is_array($lLockStat) && (((int) $lLockStat['mode'] & 07777) === 0600);
               }

               yield assert(
                  assertion: $permResults['std-0002-state'] === true
                     && $permResults['std-0077-state'] === true
                     && $permResults['acl-0002-state'] === true
                     && $permResults['acl-0077-state'] === true
                     && $permResults['std-0002-lock'] === true
                     && $permResults['std-0077-lock'] === true
                     && $permResults['acl-0002-lock'] === true
                     && $permResults['acl-0077-lock'] === true,
                  description: 'State::update() (without Lock) and Lock both create storage/projects as 0755 (or 1775 under sticky storage), schedule/ as 0700, and lock files as 0600 under umask 0002 and 0077'
               );

               // # 12. Symlink, hardlink, and lock-sealing hardening for State and Lock
               $symStorage = "{$hardeningBase}/sym-projects";
               $symTarget = "{$hardeningBase}/sym-victim";
               mkdir($symStorage, 0755, true);
               mkdir($symTarget, 0755, true);
               symlink($symTarget, "{$symStorage}/projects");

               [$symExit, $symOut] = $probe($symStorage, <<<'PHP'
Bootgly\ABI\Context::bind('SymApp');
$stateRefused = false;
try {
   (new Bootgly\ACI\Schedule\State())->update('job', 100);
}
catch (RuntimeException) {
   $stateRefused = true;
}
$lockRefused = false;
try {
   new Bootgly\ACI\Schedule\Lock('job');
}
catch (RuntimeException) {
   $lockRefused = true;
}
echo json_encode(['state' => $stateRefused, 'lock' => $lockRefused]);
PHP);
               $symData = json_decode($symOut, true);

               // Symlinked state.json.corrupt must never clobber its target during recovery
               $corruptStorage = "{$hardeningBase}/sym-corrupt";
               $corruptSched = "{$corruptStorage}/projects/CorruptLink/schedule";
               $corruptVictim = "{$hardeningBase}/corrupt-victim.txt";
               mkdir("{$corruptStorage}/projects", 0755, true);
               mkdir("{$corruptStorage}/projects/CorruptLink", $expectedProjectMode);
               mkdir($corruptSched, 0700);
               chmod("{$corruptStorage}/projects/CorruptLink", $expectedProjectMode);
               chmod($corruptSched, 0700);
               file_put_contents($corruptVictim, 'victim-untouched');
               file_put_contents("{$corruptSched}/state.json", '{broken-json');
               file_put_contents("{$corruptSched}/state.json.bak", '{"kept":777}');
               symlink($corruptVictim, "{$corruptSched}/state.json.corrupt");

               [$corruptLinkExit, $corruptLinkOut] = $probe($corruptStorage, <<<'PHP'
Bootgly\ABI\Context::bind('CorruptLink');
$State = new Bootgly\ACI\Schedule\State();
$State->update('after', 900);
echo json_encode(['kept' => $State->fetch('kept'), 'after' => $State->fetch('after')]);
PHP);
               $corruptLinkData = json_decode($corruptLinkOut, true);

               // 12a. Symlinked state.json pointing to outside secret (with valid backup) & symlinked state.json.bak
               $symStateStorage = "{$hardeningBase}/sym-state";
               $symStateSched = "{$symStateStorage}/projects/SymState/schedule";
               $symStateUpdSched = "{$symStateStorage}/projects/SymStateUpd/schedule";
               $symBakSched = "{$symStateStorage}/projects/SymBak/schedule";
               $secretOutside = "{$hardeningBase}/secret-outside.txt";
               $secretBakJson = "{$hardeningBase}/secret-bak.json";
               mkdir("{$symStateStorage}/projects", 0755, true);
               foreach (['SymState', 'SymStateUpd', 'SymBak'] as $projectSlug) {
                  mkdir("{$symStateStorage}/projects/{$projectSlug}", $expectedProjectMode);
                  chmod("{$symStateStorage}/projects/{$projectSlug}", $expectedProjectMode);
                  mkdir("{$symStateStorage}/projects/{$projectSlug}/schedule", 0700);
                  chmod("{$symStateStorage}/projects/{$projectSlug}/schedule", 0700);
               }
               file_put_contents($secretOutside, 'TOP_SECRET_OUTSIDE_CONTENT');
               file_put_contents($secretBakJson, '{"leaked":999}');
               file_put_contents("{$symStateSched}/state.json.bak", '{"kept":123}');
               symlink($secretOutside, "{$symStateSched}/state.json");
               file_put_contents("{$symStateUpdSched}/state.json.bak", '{"kept":123}');
               file_put_contents("{$symBakSched}/state.json", '{corrupt-primary');
               symlink($secretBakJson, "{$symBakSched}/state.json.bak");

               [$symStateExit, $symStateOut] = $probe($symStateStorage, <<<PHP
Bootgly\\ABI\\Context::bind('SymState');
\$ctorRefused = false;
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException) {
   \$ctorRefused = true;
}

Bootgly\\ABI\\Context::bind('SymStateUpd');
\$StateUpd = new Bootgly\\ACI\\Schedule\\State();
symlink('{$secretOutside}', \$StateUpd->file);
\$updateRefused = false;
try {
   \$StateUpd->update('job', 500);
}
catch (RuntimeException) {
   \$updateRefused = true;
}

Bootgly\\ABI\\Context::bind('SymBak');
\$bakRefused = false;
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException) {
   \$bakRefused = true;
}

echo json_encode([
   'ctorRefused' => \$ctorRefused,
   'updateRefused' => \$updateRefused,
   'bakRefused' => \$bakRefused,
]);
PHP);
               $symStateData = json_decode($symStateOut, true);
               $noCorruptLeak = is_file("{$symStateSched}/state.json.corrupt") === false
                  && is_link("{$symStateSched}/state.json.corrupt") === false
                  && is_file("{$symStateUpdSched}/state.json.corrupt") === false
                  && is_link("{$symStateUpdSched}/state.json.corrupt") === false
                  && file_get_contents($secretOutside) === 'TOP_SECRET_OUTSIDE_CONTENT';

               // 12b. Symlinked schedule/ leaf is refused by BOTH State::update() and new Lock()
               $symLeafStorage = "{$hardeningBase}/sym-leaf";
               $symLeafVictim = "{$hardeningBase}/sym-leaf-victim";
               mkdir("{$symLeafStorage}/projects", 0755, true);
               mkdir("{$symLeafStorage}/projects/SymLeaf", $expectedProjectMode);
               chmod("{$symLeafStorage}/projects/SymLeaf", $expectedProjectMode);
               mkdir($symLeafVictim, 0700, true);
               symlink($symLeafVictim, "{$symLeafStorage}/projects/SymLeaf/schedule");

               [$symLeafExit, $symLeafOut] = $probe($symLeafStorage, <<<'PHP'
Bootgly\ABI\Context::bind('SymLeaf');
$stateRefused = false;
try {
   (new Bootgly\ACI\Schedule\State())->update('job', 100);
}
catch (RuntimeException) {
   $stateRefused = true;
}
$lockRefused = false;
try {
   new Bootgly\ACI\Schedule\Lock('job');
}
catch (RuntimeException) {
   $lockRefused = true;
}
echo json_encode(['state' => $stateRefused, 'lock' => $lockRefused]);
PHP);
               $symLeafData = json_decode($symLeafOut, true);

               // 12c. Symlinked state.json.lock and job.lock are refused without touching targets
               $symLockStorage = "{$hardeningBase}/sym-lock";
               $symLockSched = "{$symLockStorage}/projects/SymLock/schedule";
               $stateLockVictim = "{$hardeningBase}/state-lock-victim.txt";
               $jobLockVictim = "{$hardeningBase}/job-lock-victim.txt";
               mkdir("{$symLockStorage}/projects", 0755, true);
               mkdir("{$symLockStorage}/projects/SymLock", $expectedProjectMode);
               chmod("{$symLockStorage}/projects/SymLock", $expectedProjectMode);
               mkdir($symLockSched, 0700);
               chmod($symLockSched, 0700);
               file_put_contents($stateLockVictim, 'state-lock-untouched');
               chmod($stateLockVictim, 0644);
               file_put_contents($jobLockVictim, 'job-lock-untouched');
               chmod($jobLockVictim, 0644);
               symlink($stateLockVictim, "{$symLockSched}/state.json.lock");
               symlink($jobLockVictim, "{$symLockSched}/job.lock");

               [$symLockExit, $symLockOut] = $probe($symLockStorage, <<<'PHP'
Bootgly\ABI\Context::bind('SymLock');
$stateRefused = false;
try {
   (new Bootgly\ACI\Schedule\State())->update('job', 100);
}
catch (RuntimeException) {
   $stateRefused = true;
}
$lockRefused = false;
try {
   (new Bootgly\ACI\Schedule\Lock('job'))->acquire();
}
catch (RuntimeException) {
   $lockRefused = true;
}
echo json_encode(['state' => $stateRefused, 'lock' => $lockRefused]);
PHP);
               $symLockData = json_decode($symLockOut, true);
               clearstatcache(true, $stateLockVictim);
               clearstatcache(true, $jobLockVictim);
               $stateLockVictimStat = @lstat($stateLockVictim);
               $jobLockVictimStat = @lstat($jobLockVictim);

               // 12d. Pre-existing 0644 state.json.lock and job.lock are sealed to 0600 on update() and acquire();
               // state.json.lock atomically rotates to a new inode so a retained O_RDONLY fd cannot later stall read() or update()
               $sealStorage = "{$hardeningBase}/seal-lock";
               $sealSched = "{$sealStorage}/projects/SealLock/schedule";
               $sealStateLock = "{$sealSched}/state.json.lock";
               mkdir("{$sealStorage}/projects", 0755, true);
               mkdir("{$sealStorage}/projects/SealLock", $expectedProjectMode);
               chmod("{$sealStorage}/projects/SealLock", $expectedProjectMode);
               mkdir($sealSched, 0700);
               chmod($sealSched, 0700);
               file_put_contents($sealStateLock, '');
               chmod($sealStateLock, 0644);
               file_put_contents("{$sealSched}/job.lock", '');
               chmod("{$sealSched}/job.lock", 0644);

               clearstatcache(true, $sealStateLock);
               $sealBeforeStat = @lstat($sealStateLock);
               $sealInoBefore = is_array($sealBeforeStat) ? (int) $sealBeforeStat['ino'] : -1;

               $retainedRoCode = <<<'PHP'
$fd = @fopen($argv[1], 'rb');
if ($fd === false) {
   fwrite(STDERR, "open-failed\n");
   exit(2);
}
fwrite(STDOUT, "OPENED\n");
fflush(STDOUT);
$cmd = fgets(STDIN);
if ($cmd === false || trim($cmd) !== 'LOCK') {
   fclose($fd);
   exit(3);
}
if (flock($fd, LOCK_EX | LOCK_NB) === false) {
   fwrite(STDERR, "flock-failed\n");
   fclose($fd);
   exit(4);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
fgets(STDIN);
flock($fd, LOCK_UN);
fclose($fd);
PHP;

               $sealHolderPipes = [];
               $SealHolder = proc_open(
                  [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $retainedRoCode, $sealStateLock],
                  [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $sealHolderPipes
               );
               $sealOpened = '';
               $sealExit = -1;
               $sealOut = '';
               $sealTimedOut = false;
               $sealData = null;
               $sealedStateLockStat = false;
               $sealedJobLockStat = false;
               $sealInoAfter = -1;
               $sealLeftovers = -1;
               $sealLocked = '';
               $sealPostExit = -1;
               $sealPostOut = '';
               $sealPostTimedOut = false;
               $sealPostData = null;
               $sealHolderExit = -1;

               try {
                  if (is_resource($SealHolder)) {
                     $sealOpened = $readLine($sealHolderPipes[1], 5.0);
                  }

                  [$sealExit, $sealOut, , $sealTimedOut] = $probeBounded($sealStorage, <<<'PHP'
Bootgly\ABI\Context::bind('SealLock');
$State = new Bootgly\ACI\Schedule\State();
$State->update('sealed', 42);
$Lock = new Bootgly\ACI\Schedule\Lock('job');
$acquired = $Lock->acquire();
$Lock->release();
echo json_encode(['acquired' => $acquired, 'ts' => $State->fetch('sealed')]);
PHP);
                  $sealData = json_decode($sealOut, true);
                  clearstatcache(true, $sealStateLock);
                  clearstatcache(true, "{$sealSched}/job.lock");
                  $sealedStateLockStat = @lstat($sealStateLock);
                  $sealedJobLockStat = @lstat("{$sealSched}/job.lock");
                  $sealInoAfter = is_array($sealedStateLockStat) ? (int) $sealedStateLockStat['ino'] : -1;
                  $sealLeftovers = 0;
                  foreach ((array) @scandir($sealSched) as $entry) {
                     if (is_string($entry) && str_contains($entry, '.seal-')) {
                        $sealLeftovers++;
                     }
                  }

                  if (is_resource($SealHolder) && $sealOpened === 'OPENED') {
                     fwrite($sealHolderPipes[0], "LOCK\n");
                     fflush($sealHolderPipes[0]);
                     $sealLocked = $readLine($sealHolderPipes[1], 5.0);
                  }

                  [$sealPostExit, $sealPostOut, , $sealPostTimedOut] = $probeBounded($sealStorage, <<<'PHP'
Bootgly\ABI\Context::bind('SealLock');
$Read = new Bootgly\ACI\Schedule\State();
$before = $Read->fetch('sealed');
$Read->update('after_rotate', 99);
$Verify = new Bootgly\ACI\Schedule\State();
echo json_encode([
   'before' => $before,
   'sealed' => $Verify->fetch('sealed'),
   'afterRotate' => $Verify->fetch('after_rotate'),
]);
PHP);
                  $sealPostData = json_decode($sealPostOut, true);

                  if (is_resource($SealHolder) && is_resource($sealHolderPipes[0])) {
                     @fwrite($sealHolderPipes[0], "EXIT\n");
                     @fflush($sealHolderPipes[0]);
                     @fclose($sealHolderPipes[0]);
                  }
                  if (is_resource($SealHolder)) {
                     $reapDeadline = microtime(true) + 3.0;
                     while (microtime(true) < $reapDeadline) {
                        $holderStatus = proc_get_status($SealHolder);
                        if ($holderStatus['running'] === false) {
                           $sealHolderExit = (int) $holderStatus['exitcode'];
                           break;
                        }
                        usleep(10_000);
                     }
                  }
               }
               finally {
                  foreach ($sealHolderPipes as $pipe) {
                     if (is_resource($pipe)) {
                        @fclose($pipe);
                     }
                  }
                  if (is_resource($SealHolder)) {
                     $holderStatus = proc_get_status($SealHolder);
                     if ($holderStatus['running'] === true) {
                        @proc_terminate($SealHolder, 9);
                     }
                     $closedCode = @proc_close($SealHolder);
                     if ($sealHolderExit === -1) {
                        $sealHolderExit = $closedCode;
                     }
                  }
               }

               // 12e. Hardlinked lock files (nlink === 2) are independently refused by State::read(), State::update(), and Lock::acquire()
               $hardStorage = "{$hardeningBase}/hard-lock";
               $hardSched = "{$hardStorage}/projects/HardLock/schedule";
               $hardStateTarget = "{$hardeningBase}/hard-state-target.txt";
               $hardJobTarget = "{$hardeningBase}/hard-job-target.txt";
               mkdir("{$hardStorage}/projects", 0755, true);
               mkdir("{$hardStorage}/projects/HardLock", $expectedProjectMode);
               chmod("{$hardStorage}/projects/HardLock", $expectedProjectMode);
               mkdir($hardSched, 0700);
               chmod($hardSched, 0700);
               file_put_contents($hardStateTarget, 'hard-state-untouched');
               chmod($hardStateTarget, 0644);
               file_put_contents($hardJobTarget, 'hard-job-untouched');
               chmod($hardJobTarget, 0644);

               [$hardExit, $hardOut] = $probe($hardStorage, <<<PHP
Bootgly\\ABI\\Context::bind('HardLock');
\$PreState = new Bootgly\\ACI\\Schedule\\State();
\$linkedState = link('{$hardStateTarget}', '{$hardSched}/state.json.lock');
\$linkedJob = link('{$hardJobTarget}', '{$hardSched}/job.lock');
\$readRefused = false;
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException) {
   \$readRefused = true;
}
\$updateRefused = false;
try {
   \$PreState->update('job', 100);
}
catch (RuntimeException) {
   \$updateRefused = true;
}
\$lockRefused = false;
try {
   (new Bootgly\\ACI\\Schedule\\Lock('job'))->acquire();
}
catch (RuntimeException) {
   \$lockRefused = true;
}
echo json_encode([
   'linkedState' => \$linkedState,
   'linkedJob' => \$linkedJob,
   'read' => \$readRefused,
   'update' => \$updateRefused,
   'lock' => \$lockRefused,
]);
PHP);
               $hardData = json_decode($hardOut, true);
               clearstatcache(true, "{$hardSched}/state.json");
               clearstatcache(true, $hardStateTarget);
               clearstatcache(true, $hardJobTarget);
               $hardStateTargetStat = @lstat($hardStateTarget);
               $hardJobTargetStat = @lstat($hardJobTarget);

               yield assert(
                  assertion: $symExit === 0
                     && is_array($symData)
                     && ($symData['state'] ?? false) === true
                     && ($symData['lock'] ?? false) === true
                     && is_dir("{$symTarget}/SymApp") === false
                     && $corruptLinkExit === 0
                     && is_array($corruptLinkData)
                     && ($corruptLinkData['kept'] ?? 0) === 777
                     && ($corruptLinkData['after'] ?? 0) === 900
                     && file_get_contents($corruptVictim) === 'victim-untouched'
                     && is_link("{$corruptSched}/state.json.corrupt") === true
                     && $symStateExit === 0
                     && is_array($symStateData)
                     && ($symStateData['ctorRefused'] ?? false) === true
                     && ($symStateData['updateRefused'] ?? false) === true
                     && ($symStateData['bakRefused'] ?? false) === true
                     && $noCorruptLeak === true
                     && $symLeafExit === 0
                     && is_array($symLeafData)
                     && ($symLeafData['state'] ?? false) === true
                     && ($symLeafData['lock'] ?? false) === true
                     && is_file("{$symLeafVictim}/state.json") === false
                     && is_file("{$symLeafVictim}/state.json.lock") === false
                     && is_file("{$symLeafVictim}/job.lock") === false
                     && $symLockExit === 0
                     && is_array($symLockData)
                     && ($symLockData['state'] ?? false) === true
                     && ($symLockData['lock'] ?? false) === true
                     && file_get_contents($stateLockVictim) === 'state-lock-untouched'
                     && is_array($stateLockVictimStat) && (((int) $stateLockVictimStat['mode'] & 0777) === 0644)
                     && file_get_contents($jobLockVictim) === 'job-lock-untouched'
                     && is_array($jobLockVictimStat) && (((int) $jobLockVictimStat['mode'] & 0777) === 0644)
                     && $sealOpened === 'OPENED'
                     && $sealTimedOut === false
                     && $sealExit === 0
                     && is_array($sealData)
                     && ($sealData['acquired'] ?? false) === true
                     && ($sealData['ts'] ?? 0) === 42
                     && is_array($sealedStateLockStat) && (((int) $sealedStateLockStat['mode'] & 0777) === 0600)
                     && $sealInoBefore > 0 && $sealInoAfter > 0 && $sealInoAfter !== $sealInoBefore
                     && $sealLeftovers === 0
                     && is_array($sealedJobLockStat) && (((int) $sealedJobLockStat['mode'] & 0777) === 0600)
                     && $sealLocked === 'LOCKED'
                     && $sealPostTimedOut === false
                     && $sealPostExit === 0
                     && is_array($sealPostData)
                     && ($sealPostData['before'] ?? 0) === 42
                     && ($sealPostData['sealed'] ?? 0) === 42
                     && ($sealPostData['afterRotate'] ?? 0) === 99
                     && $sealHolderExit === 0
                     && $hardExit === 0
                     && is_array($hardData)
                     && ($hardData['linkedState'] ?? false) === true
                     && ($hardData['linkedJob'] ?? false) === true
                     && ($hardData['read'] ?? false) === true
                     && ($hardData['update'] ?? false) === true
                     && ($hardData['lock'] ?? false) === true
                     && is_file("{$hardSched}/state.json") === false
                     && file_get_contents($hardStateTarget) === 'hard-state-untouched'
                     && is_array($hardStateTargetStat) && (((int) $hardStateTargetStat['mode'] & 0777) === 0644)
                     && file_get_contents($hardJobTarget) === 'hard-job-untouched'
                     && is_array($hardJobTargetStat) && (((int) $hardJobTargetStat['mode'] & 0777) === 0644),
                  description: "State & Lock refuse symlinked projects/leaf/state/backup/locks and hardlinked locks without leaking or mutating targets, seal pre-existing 0644 locks to 0600, and atomically rotate state.json.lock to isolate retained O_RDONLY fds (sym={$symOut}, corrupt={$corruptLinkOut}, symState={$symStateOut}, symLeaf={$symLeafOut}, symLock={$symLockOut}, seal={$sealOut}, sealPost={$sealPostOut}, hard={$hardOut})"
               );

               // # 12f. Read-only ancestor symlink refusal, unmounted symlinked BOOTGLY_STORAGE_DIR, writable schedule/, and foreign-owned locks
               // 12f-1. State::__construct() (read()) refuses symlinked schedule/ AND symlinked storage/projects/ without loading external state.json
               $f1LeafStorage = "{$hardeningBase}/f1-read-leaf";
               $f1LeafVictim = "{$hardeningBase}/f1-read-leaf-victim";
               mkdir("{$f1LeafStorage}/projects", 0755, true);
               mkdir("{$f1LeafStorage}/projects/ReadLeaf", $expectedProjectMode);
               chmod("{$f1LeafStorage}/projects/ReadLeaf", $expectedProjectMode);
               mkdir($f1LeafVictim, 0700, true);
               file_put_contents("{$f1LeafVictim}/state.json", '{"leaked":999}');
               symlink($f1LeafVictim, "{$f1LeafStorage}/projects/ReadLeaf/schedule");

               [$f1LeafExit, $f1LeafOut] = $probe($f1LeafStorage, <<<'PHP'
Bootgly\ABI\Context::bind('ReadLeaf');
$refused = false;
$leaked = 0;
try {
   $State = new Bootgly\ACI\Schedule\State();
   $leaked = $State->fetch('leaked');
}
catch (RuntimeException) {
   $refused = true;
}
echo json_encode(['refused' => $refused, 'leaked' => $leaked]);
PHP);
               $f1LeafData = json_decode($f1LeafOut, true);

               $f1ProjStorage = "{$hardeningBase}/f1-read-proj";
               $f1ProjVictim = "{$hardeningBase}/f1-read-proj-victim";
               mkdir($f1ProjStorage, 0755, true);
               mkdir("{$f1ProjVictim}/ReadProj/schedule", 0700, true);
               file_put_contents("{$f1ProjVictim}/ReadProj/schedule/state.json", '{"leaked":888}');
               symlink($f1ProjVictim, "{$f1ProjStorage}/projects");

               [$f1ProjExit, $f1ProjOut] = $probe($f1ProjStorage, <<<'PHP'
Bootgly\ABI\Context::bind('ReadProj');
$refused = false;
$leaked = 0;
try {
   $State = new Bootgly\ACI\Schedule\State();
   $leaked = $State->fetch('leaked');
}
catch (RuntimeException) {
   $refused = true;
}
echo json_encode(['refused' => $refused, 'leaked' => $leaked]);
PHP);
               $f1ProjData = json_decode($f1ProjOut, true);

               // 12f-2. Unmounted State::read()/update() and Lock::__construct()/acquire() refuse symlinked BOOTGLY_STORAGE_DIR without reading or creating files outside storage
               $f2ReadVictim = "{$hardeningBase}/f2-read-victim";
               $f2ReadLink = "{$hardeningBase}/f2-read-link";
               mkdir("{$f2ReadVictim}/schedule", 0700, true);
               file_put_contents("{$f2ReadVictim}/schedule/state.json", '{"leaked":777}');
               symlink($f2ReadVictim, $f2ReadLink);

               [$f2ReadExit, $f2ReadOut] = $probe($f2ReadLink, <<<'PHP'
Bootgly\ABI\Context::reset();
$readRefused = false;
$leaked = 0;
try {
   $State = new Bootgly\ACI\Schedule\State();
   $leaked = $State->fetch('leaked');
}
catch (RuntimeException) {
   $readRefused = true;
}
echo json_encode(['readRefused' => $readRefused, 'leaked' => $leaked]);
PHP);
               $f2ReadData = json_decode($f2ReadOut, true);

               $f2PreVictim = "{$hardeningBase}/f2-pre-victim";
               $f2PreLink = "{$hardeningBase}/f2-pre-link";
               mkdir($f2PreVictim, 0700, true);
               symlink($f2PreVictim, $f2PreLink);

               [$f2PreExit, $f2PreOut] = $probe($f2PreLink, <<<'PHP'
Bootgly\ABI\Context::reset();
$stateRefused = false;
try {
   (new Bootgly\ACI\Schedule\State())->update('job', 100);
}
catch (RuntimeException) {
   $stateRefused = true;
}
$lockRefused = false;
try {
   (new Bootgly\ACI\Schedule\Lock('job'))->acquire();
}
catch (RuntimeException) {
   $lockRefused = true;
}
echo json_encode(['state' => $stateRefused, 'lock' => $lockRefused]);
PHP);
               $f2PreData = json_decode($f2PreOut, true);
               $f2PreEmpty = array_values(array_diff((array) @scandir($f2PreVictim), ['.', '..'])) === [];

               $f2SwapStorage = "{$hardeningBase}/f2-swap-storage";
               $f2SwapAside = "{$hardeningBase}/f2-swap-aside";
               $f2SwapVictim = "{$hardeningBase}/f2-swap-victim";
               mkdir($f2SwapStorage, 0755, true);
               mkdir($f2SwapVictim, 0700, true);

               [$f2SwapExit, $f2SwapOut] = $probe($f2SwapStorage, <<<PHP
Bootgly\\ABI\\Context::reset();
\$State = new Bootgly\\ACI\\Schedule\\State();
\$Lock = new Bootgly\\ACI\\Schedule\\Lock('job');
rename('{$f2SwapStorage}', '{$f2SwapAside}');
symlink('{$f2SwapVictim}', '{$f2SwapStorage}');
\$readRefused = false;
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException) {
   \$readRefused = true;
}
\$updateRefused = false;
try {
   \$State->update('job', 100);
}
catch (RuntimeException) {
   \$updateRefused = true;
}
\$acquireRefused = false;
try {
   \$Lock->acquire();
}
catch (RuntimeException) {
   \$acquireRefused = true;
}
echo json_encode(['read' => \$readRefused, 'update' => \$updateRefused, 'acquire' => \$acquireRefused]);
PHP);
               $f2SwapData = json_decode($f2SwapOut, true);
               $f2SwapEmpty = array_values(array_diff((array) @scandir($f2SwapVictim), ['.', '..'])) === [];

               // 12f-3. Pre-existing 0775 / 0777 schedule/ is ALWAYS independently refused by State::read(), State::update(), and Lock::acquire()
               $openDirCases = [
                  '0775-0644' => [0775, 0644],
                  '0775-0600' => [0775, 0600],
                  '0777-0644' => [0777, 0644],
                  '0777-0600' => [0777, 0600],
                  '0775-none' => [0775, null],
               ];
               $openDirOk = true;
               $openDirDetail = [];
               foreach ($openDirCases as $label => [$dirMode, $lockMode]) {
                  $openStorage = "{$hardeningBase}/f3-{$label}";
                  $openSched = "{$openStorage}/projects/OpenSched/schedule";
                  mkdir("{$openStorage}/projects", 0755, true);
                  mkdir("{$openStorage}/projects/OpenSched", $expectedProjectMode);
                  chmod("{$openStorage}/projects/OpenSched", $expectedProjectMode);
                  mkdir($openSched, 0700);
                  chmod($openSched, 0700);
                  if ($lockMode !== null) {
                     file_put_contents("{$openSched}/state.json.lock", '');
                     chmod("{$openSched}/state.json.lock", $lockMode);
                     file_put_contents("{$openSched}/job.lock", '');
                     chmod("{$openSched}/job.lock", $lockMode);
                  }

                  [$openExit, $openOut] = $probe($openStorage, <<<PHP
Bootgly\\ABI\\Context::bind('OpenSched');
\$PreState = new Bootgly\\ACI\\Schedule\\State();
chmod('{$openSched}', {$dirMode});
\$readRefused = false;
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException) {
   \$readRefused = true;
}
\$stateRefused = false;
try {
   \$PreState->update('job', 100);
}
catch (RuntimeException) {
   \$stateRefused = true;
}
\$Lock = new Bootgly\\ACI\\Schedule\\Lock('job');
\$lockRefused = false;
try {
   \$Lock->acquire();
}
catch (RuntimeException) {
   \$lockRefused = true;
}
echo json_encode(['read' => \$readRefused, 'state' => \$stateRefused, 'lock' => \$lockRefused]);
PHP);
                  $openData = json_decode($openOut, true);
                  clearstatcache(true, "{$openSched}/state.json");
                  clearstatcache(true, "{$openSched}/state.json.lock");
                  clearstatcache(true, "{$openSched}/job.lock");
                  $noState = is_file("{$openSched}/state.json") === false;
                  if ($lockMode !== null) {
                     $sStat = @lstat("{$openSched}/state.json.lock");
                     $jStat = @lstat("{$openSched}/job.lock");
                     $locksIntact = is_array($sStat) && (((int) $sStat['mode'] & 0777) === $lockMode)
                        && is_array($jStat) && (((int) $jStat['mode'] & 0777) === $lockMode);
                  }
                  else {
                     $locksIntact = is_file("{$openSched}/state.json.lock") === false
                        && is_file("{$openSched}/job.lock") === false;
                  }
                  $casePass = $openExit === 0
                     && is_array($openData)
                     && ($openData['read'] ?? false) === true
                     && ($openData['state'] ?? false) === true
                     && ($openData['lock'] ?? false) === true
                     && $noState === true
                     && $locksIntact === true;
                  if ($casePass === false) {
                     $openDirOk = false;
                     $openDirDetail[] = "{$label}:{$openOut}";
                  }
               }

               $f3FailJson = (string) json_encode($openDirDetail);
               yield assert(
                  assertion: $f1LeafExit === 0
                     && is_array($f1LeafData)
                     && ($f1LeafData['refused'] ?? false) === true
                     && ($f1LeafData['leaked'] ?? -1) === 0
                     && $f1ProjExit === 0
                     && is_array($f1ProjData)
                     && ($f1ProjData['refused'] ?? false) === true
                     && ($f1ProjData['leaked'] ?? -1) === 0
                     && $f2ReadExit === 0
                     && is_array($f2ReadData)
                     && ($f2ReadData['readRefused'] ?? false) === true
                     && ($f2ReadData['leaked'] ?? -1) === 0
                     && $f2PreExit === 0
                     && is_array($f2PreData)
                     && ($f2PreData['state'] ?? false) === true
                     && ($f2PreData['lock'] ?? false) === true
                     && $f2PreEmpty === true
                     && $f2SwapExit === 0
                     && is_array($f2SwapData)
                     && ($f2SwapData['read'] ?? false) === true
                     && ($f2SwapData['update'] ?? false) === true
                     && ($f2SwapData['acquire'] ?? false) === true
                     && $f2SwapEmpty === true
                     && $openDirOk === true,
                  description: "State::read() refuses symlinked schedule/ and storage/projects/, unmounted State & Lock refuse symlinked BOOTGLY_STORAGE_DIR without reading or writing outside storage, and 0775/0777 schedule/ is always refused (f1Leaf={$f1LeafOut}, f1Proj={$f1ProjOut}, f2Read={$f2ReadOut}, f2Pre={$f2PreOut}, f2Swap={$f2SwapOut}, f3Fail={$f3FailJson})"
               );

               // 12f-4. Foreign-owned (uid=1) state.json.lock and job.lock (0600 and 0644, held with LOCK_EX) are immediately rejected without stalling
               $probeNs = static function (array $command): bool {
                  $Process = @proc_open(
                     $command,
                     [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return false;
                  }
                  $deadline = microtime(true) + 5.0;
                  do {
                     $status = proc_get_status($Process);
                     if ($status['running'] === false) {
                        proc_close($Process);
                        return $status['exitcode'] === 0;
                     }
                     usleep(10_000);
                  }
                  while (microtime(true) < $deadline);
                  proc_terminate($Process, 9);
                  proc_close($Process);
                  return false;
               };

               $chownProbe = "{$hardeningBase}/chown-probe";
               mkdir($chownProbe, 0755);
               $nsPrefix = null;
               if (posix_geteuid() === 0 && $probeNs(['sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])) {
                  $nsPrefix = [];
               }
               elseif (
                  posix_geteuid() !== 0
                  && $probeNs(['unshare', '--user', '--map-root-user', 'true'])
                  && $probeNs(['unshare', '--user', '--map-root-user', '--map-auto', 'sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])
               ) {
                  $nsPrefix = ['unshare', '--user', '--map-root-user', '--map-auto'];
               }
               @rmdir($chownProbe);

               if ($nsPrefix !== null) {
                  $foreignBase = Temporaries::reserve('schedule-foreign');
                  chmod($foreignBase, 0755);
                  try {
                     $foreignDriver = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';

$storage = rtrim($argv[2], '/');
$chowned = [];
$holders = [];
register_shutdown_function(static function () use (&$holders, &$chowned): void {
   foreach ($holders as [$Proc, $pipes]) {
      foreach ($pipes as $pipe) {
         if (is_resource($pipe)) {
            @fclose($pipe);
         }
      }
      if (is_resource($Proc)) {
         @proc_terminate($Proc, 9);
         @proc_close($Proc);
      }
   }
   foreach ($chowned as $path) {
      @chown($path, 0);
   }
});

$holderCode = <<<'HOLDER'
$openAsTarget = ($argv[3] === '1');
if ($openAsTarget === true && function_exists('posix_setuid')) {
   if (@posix_setuid(1) === false) {
      fwrite(STDERR, "setuid-failed\n");
      exit(2);
   }
}
$a = @fopen($argv[1], 'r+');
$b = @fopen($argv[2], 'r+');
if ($a === false || $b === false) {
   fwrite(STDERR, "open-failed\n");
   exit(3);
}
if ($openAsTarget === false && function_exists('posix_setuid')) {
   @posix_setuid(1);
}
if (flock($a, LOCK_EX | LOCK_NB) === false || flock($b, LOCK_EX | LOCK_NB) === false) {
   fwrite(STDERR, "flock-failed\n");
   exit(4);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
fgets(STDIN);
flock($a, LOCK_UN);
flock($b, LOCK_UN);
fclose($a);
fclose($b);
HOLDER;

$roHolderCode = <<<'ROHOLDER'
$openAsTarget = ($argv[2] === '1');
if ($openAsTarget === true && function_exists('posix_setuid')) {
   if (@posix_setuid(1) === false) {
      fwrite(STDERR, "ro-setuid-failed\n");
      exit(2);
   }
}
$handle = @fopen($argv[1], 'r');
if ($handle === false) {
   fwrite(STDERR, "ro-open-failed\n");
   exit(3);
}
if ($openAsTarget === false && function_exists('posix_setuid')) {
   @posix_setuid(1);
}
if (flock($handle, LOCK_EX | LOCK_NB) === false) {
   fwrite(STDERR, "ro-flock-failed\n");
   exit(4);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
fgets(STDIN);
flock($handle, LOCK_UN);
fclose($handle);
ROHOLDER;

$idleRoHolderCode = <<<'IDLEROHOLDER'
$openAsTarget = ($argv[2] === '1');
if ($openAsTarget === true && function_exists('posix_setuid')) {
   if (@posix_setuid(1) === false) {
      fwrite(STDERR, "idle-ro-setuid-failed\n");
      exit(2);
   }
}
$handle = @fopen($argv[1], 'r');
if ($handle === false) {
   fwrite(STDERR, "idle-ro-open-failed\n");
   exit(3);
}
if ($openAsTarget === false && function_exists('posix_setuid')) {
   @posix_setuid(1);
}
fwrite(STDOUT, "OPENED\n");
fflush(STDOUT);
$command = trim((string) fgets(STDIN));
if ($command !== 'LOCK') {
   fclose($handle);
   exit(5);
}
if (flock($handle, LOCK_EX | LOCK_NB) === false) {
   fwrite(STDERR, "idle-ro-flock-failed\n");
   fclose($handle);
   exit(4);
}
fwrite(STDOUT, "LOCKED\n");
fflush(STDOUT);
fgets(STDIN);
flock($handle, LOCK_UN);
fclose($handle);
IDLEROHOLDER;

$parentStat = @lstat(dirname($storage));
$canTraverseAsUid1 = is_array($parentStat) && (((int) $parentStat['mode'] & 0001) === 0001);
$rootParentStat = @lstat(dirname(dirname($storage)));
$canTraverseAsUid1 = $canTraverseAsUid1 && is_array($rootParentStat) && (((int) $rootParentStat['mode'] & 0001) === 0001);

mkdir("{$storage}/projects", 0755, true);
chmod($storage, 0755);
chmod("{$storage}/projects", 0755);

$results = [];
foreach (['mode0600' => 0600, 'mode0644' => 0644] as $label => $mode) {
   $slug = "Foreign_{$label}";
   $projDir = "{$storage}/projects/{$slug}";
   $schedDir = "{$projDir}/schedule";
   mkdir($schedDir, 0755, true);
   chmod($projDir, 0755);
   chmod($schedDir, 0755);

   Bootgly\ABI\Context::bind($slug);
   $PreState = new Bootgly\ACI\Schedule\State();

   $stateLock = "{$schedDir}/state.json.lock";
   $jobLock = "{$schedDir}/job.lock";
   file_put_contents($stateLock, '');
   chmod($stateLock, $mode);
   file_put_contents($jobLock, '');
   chmod($jobLock, $mode);

   $chowned[] = $stateLock;
   $chowned[] = $jobLock;
   chown($stateLock, 1);
   chown($jobLock, 1);

   $hPipes = [];
   $Holder = proc_open(
      [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $holderCode, $stateLock, $jobLock, $canTraverseAsUid1 ? '1' : '0'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $hPipes
   );
   $holderIdx = count($holders);
   $holders[$holderIdx] = [$Holder, $hPipes];
   $ready = is_resource($Holder) ? trim((string) fgets($hPipes[1])) : '';

   $readRefused = false;
   try {
      new Bootgly\ACI\Schedule\State();
   }
   catch (RuntimeException) {
      $readRefused = true;
   }

   $updateRefused = false;
   try {
      $PreState->update('job', 100);
   }
   catch (RuntimeException) {
      $updateRefused = true;
   }

   $lockRefused = false;
   try {
      (new Bootgly\ACI\Schedule\Lock('job'))->acquire();
   }
   catch (RuntimeException) {
      $lockRefused = true;
   }

   if (is_resource($Holder)) {
      @fclose($hPipes[0]);
      @fclose($hPipes[1]);
      @fclose($hPipes[2]);
      @proc_close($Holder);
      unset($holders[$holderIdx]);
   }

   clearstatcache(true, "{$schedDir}/state.json");
   clearstatcache(true, $stateLock);
   clearstatcache(true, $jobLock);
   $sStat = @lstat($stateLock);
   $jStat = @lstat($jobLock);

   @chown($stateLock, 0);
   @chown($jobLock, 0);

   $results[$label] = [
      'locked' => $ready === 'LOCKED',
      'readRefused' => $readRefused,
      'updateRefused' => $updateRefused,
      'lockRefused' => $lockRefused,
      'noState' => is_file("{$schedDir}/state.json") === false,
      'stateModeIntact' => is_array($sStat) && (((int) $sStat['mode'] & 0777) === $mode),
      'jobModeIntact' => is_array($jStat) && (((int) $jStat['mode'] & 0777) === $mode),
   ];
}

// UID-0-owned 0755 schedule/ + UID-0-owned 0644 state.json.lock held with LOCK_EX by uid=1:
// new State() must not stall, State::update() must fail immediately without sealing to 0600,
// a follow-up new State() must still not stall, and tightening schedule/ to 0700 while uid=1
// keeps its open O_RDONLY LOCK_EX fd must still allow new State() without stalling
$roSlug = 'Foreign_roLock';
$roProjDir = "{$storage}/projects/{$roSlug}";
$roSchedDir = "{$roProjDir}/schedule";
mkdir($roSchedDir, 0755, true);
chmod($roProjDir, 0755);
chmod($roSchedDir, 0755);
file_put_contents("{$roSchedDir}/state.json", '{"kept":54321}');
$roStateLock = "{$roSchedDir}/state.json.lock";
file_put_contents($roStateLock, '');
chmod($roStateLock, 0644);

$roPipes = [];
$RoHolder = proc_open(
   [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $roHolderCode, $roStateLock, $canTraverseAsUid1 ? '1' : '0'],
   [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
   $roPipes
);
$roHolderIdx = count($holders);
$holders[$roHolderIdx] = [$RoHolder, $roPipes];
$roReady = is_resource($RoHolder) ? trim((string) fgets($roPipes[1])) : '';

Bootgly\ABI\Context::bind($roSlug);
$roThrew = false;
$roKept = 0;
$RoState = null;
try {
   $RoState = new Bootgly\ACI\Schedule\State();
   $roKept = $RoState->fetch('kept');
}
catch (RuntimeException) {
   $roThrew = true;
}

$roUpdateRefused = false;
try {
   if ($RoState !== null) {
      $RoState->update('blocked', 99999);
   }
}
catch (RuntimeException) {
   $roUpdateRefused = true;
}

clearstatcache(true, $roStateLock);
$roAfterUpdateStat = @lstat($roStateLock);
$roAfterUpdateModeIntact = is_array($roAfterUpdateStat) && (((int) $roAfterUpdateStat['mode'] & 0777) === 0644);

$roAfterUpdateThrew = false;
$roAfterUpdateKept = 0;
$roAfterUpdateBlocked = -1;
try {
   $RoAfterUpdate = new Bootgly\ACI\Schedule\State();
   $roAfterUpdateKept = $RoAfterUpdate->fetch('kept');
   $roAfterUpdateBlocked = $RoAfterUpdate->fetch('blocked');
}
catch (RuntimeException) {
   $roAfterUpdateThrew = true;
}

chmod($roSchedDir, 0700);
$roHardenedDirThrew = false;
$roHardenedDirKept = 0;
try {
   $RoHardenedDir = new Bootgly\ACI\Schedule\State();
   $roHardenedDirKept = $RoHardenedDir->fetch('kept');
}
catch (RuntimeException) {
   $roHardenedDirThrew = true;
}

if (is_resource($RoHolder)) {
   @fclose($roPipes[0]);
   @fclose($roPipes[1]);
   @fclose($roPipes[2]);
   @proc_close($RoHolder);
   unset($holders[$roHolderIdx]);
}

clearstatcache(true, $roStateLock);
$roLockStat = @lstat($roStateLock);
$results['roLock'] = [
   'locked' => $roReady === 'LOCKED',
   'threw' => $roThrew,
   'kept' => $roKept,
   'updateRefused' => $roUpdateRefused,
   'afterUpdateModeIntact' => $roAfterUpdateModeIntact,
   'afterUpdateThrew' => $roAfterUpdateThrew,
   'afterUpdateKept' => $roAfterUpdateKept,
   'afterUpdateBlocked' => $roAfterUpdateBlocked,
   'hardenedDirThrew' => $roHardenedDirThrew,
   'hardenedDirKept' => $roHardenedDirKept,
   'modeIntact' => is_array($roLockStat) && (((int) $roLockStat['mode'] & 0777) === 0644),
];

// Retained idle O_RDONLY fd attack: uid=1 opens UID-0 0644 state.json.lock O_RDONLY without locking yet;
// UID-0 State::update() atomically rotates to a brand-new 0600 inode; uid=1 then acquires LOCK_EX on its
// retained old fd (stranded on the unlinked old inode); UID-0 new State() and State::update() both complete immediately
$idleSlug = 'Foreign_idleRoLock';
$idleProjDir = "{$storage}/projects/{$idleSlug}";
$idleSchedDir = "{$idleProjDir}/schedule";
mkdir($idleSchedDir, 0755, true);
chmod($idleProjDir, 0755);
chmod($idleSchedDir, 0755);
$idleStateLock = "{$idleSchedDir}/state.json.lock";
file_put_contents($idleStateLock, '');
chmod($idleStateLock, 0644);
clearstatcache(true, $idleStateLock);
$idleBeforeStat = @lstat($idleStateLock);
$idleInoBefore = is_array($idleBeforeStat) ? (int) $idleBeforeStat['ino'] : -1;

$idlePipes = [];
$IdleHolder = proc_open(
   [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $idleRoHolderCode, $idleStateLock, $canTraverseAsUid1 ? '1' : '0'],
   [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
   $idlePipes
);
$idleHolderIdx = count($holders);
$holders[$idleHolderIdx] = [$IdleHolder, $idlePipes];
$idleOpened = is_resource($IdleHolder) ? trim((string) fgets($idlePipes[1])) : '';

Bootgly\ABI\Context::bind($idleSlug);
$idleUpdate1Ok = false;
try {
   $IdleState = new Bootgly\ACI\Schedule\State();
   $IdleState->update('rotated', 777);
   $idleUpdate1Ok = true;
}
catch (RuntimeException) {
   $idleUpdate1Ok = false;
}

clearstatcache(true, $idleStateLock);
$idleAfterStat = @lstat($idleStateLock);
$idleInoAfter = is_array($idleAfterStat) ? (int) $idleAfterStat['ino'] : -1;
$idleModeAfter = is_array($idleAfterStat) ? ((int) $idleAfterStat['mode'] & 0777) : -1;
$idleSealLeftovers = 0;
foreach ((array) @scandir($idleSchedDir) as $entry) {
   if (is_string($entry) && str_contains($entry, '.seal-')) {
      $idleSealLeftovers++;
   }
}

$idleLocked = '';
if (is_resource($IdleHolder) && $idleOpened === 'OPENED') {
   fwrite($idlePipes[0], "LOCK\n");
   fflush($idlePipes[0]);
   $idleLocked = trim((string) fgets($idlePipes[1]));
}

$idleReadVal = 0;
$idleReadThrew = false;
$idleUpdate2Ok = false;
$idleVerifyRotated = 0;
$idleVerifyRotated2 = 0;
try {
   $IdleRead = new Bootgly\ACI\Schedule\State();
   $idleReadVal = $IdleRead->fetch('rotated');
   $IdleRead->update('rotated2', 888);
   $idleUpdate2Ok = true;
   $IdleVerify = new Bootgly\ACI\Schedule\State();
   $idleVerifyRotated = $IdleVerify->fetch('rotated');
   $idleVerifyRotated2 = $IdleVerify->fetch('rotated2');
}
catch (RuntimeException) {
   $idleReadThrew = true;
}

if (is_resource($IdleHolder)) {
   @fclose($idlePipes[0]);
   @fclose($idlePipes[1]);
   @fclose($idlePipes[2]);
   @proc_close($IdleHolder);
   unset($holders[$idleHolderIdx]);
}

$results['idleRoLock'] = [
   'opened' => $idleOpened === 'OPENED',
   'update1Ok' => $idleUpdate1Ok,
   'mode0600' => $idleModeAfter === 0600,
   'inodeRotated' => $idleInoBefore > 0 && $idleInoAfter > 0 && $idleInoAfter !== $idleInoBefore,
   'sealLeftovers' => $idleSealLeftovers,
   'lockedOldInode' => $idleLocked === 'LOCKED',
   'readThrew' => $idleReadThrew,
   'readVal' => $idleReadVal,
   'update2Ok' => $idleUpdate2Ok,
   'verifyRotated' => $idleVerifyRotated,
   'verifyRotated2' => $idleVerifyRotated2,
];

// Foreign-owned (uid=1) schedule/ directory: new State() throws RuntimeException immediately
$fDirSlug = 'Foreign_dir';
$fDirProj = "{$storage}/projects/{$fDirSlug}";
$fDirSched = "{$fDirProj}/schedule";
mkdir($fDirSched, 0755, true);
chmod($fDirProj, 0755);
chmod($fDirSched, 0755);
file_put_contents("{$fDirSched}/state.json", '{"leaked":777}');
$chowned[] = $fDirSched;
chown($fDirSched, 1);

Bootgly\ABI\Context::bind($fDirSlug);
$fDirReadRefused = false;
$fDirLeaked = 0;
try {
   $FDirState = new Bootgly\ACI\Schedule\State();
   $fDirLeaked = $FDirState->fetch('leaked');
}
catch (RuntimeException) {
   $fDirReadRefused = true;
}

@chown($fDirSched, 0);

$results['foreignDir'] = [
   'readRefused' => $fDirReadRefused,
   'leaked' => $fDirLeaked,
];

echo json_encode($results);
PHP;
                     $foreignStorage = "{$foreignBase}/storage";
                     mkdir($foreignStorage, 0755, true);
                     chmod($foreignStorage, 0755);

                     $hasSetsid = trim((string) shell_exec('command -v setsid 2>/dev/null')) !== '';
                     $fPipes = [];
                     $ForeignProc = proc_open(
                        [
                           ...($hasSetsid === true ? ['setsid'] : []),
                           ...$nsPrefix,
                           'sh', '-c',
                           'trap \'chown -R 0 "$0" 2>/dev/null || true\' EXIT; "$@"',
                           $foreignBase,
                           PHP_BINARY, '-d', 'opcache.jit=0', '-r', $foreignDriver,
                           BOOTGLY_ROOT_DIR, $foreignStorage,
                        ],
                        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $fPipes
                     );
                     $foreignOut = '';
                     $foreignErr = '';
                     $foreignExit = -1;
                     $foreignTimedOut = false;
                     if (is_resource($ForeignProc)) {
                        $status = proc_get_status($ForeignProc);
                        $procPid = (int) $status['pid'];
                        $deadline = microtime(true) + 15.0;
                        $running = $status['running'];
                        if ($running === false) {
                           $foreignExit = (int) $status['exitcode'];
                        }
                        while ($running === true && microtime(true) < $deadline) {
                           usleep(20_000);
                           $status = proc_get_status($ForeignProc);
                           if ($status['running'] === false) {
                              $running = false;
                              $foreignExit = (int) $status['exitcode'];
                              break;
                           }
                        }
                        if ($running === true) {
                           $foreignTimedOut = true;
                           if ($hasSetsid === true && $procPid > 0 && function_exists('posix_kill') === true) {
                              @posix_kill(-$procPid, 15);
                              usleep(50_000);
                              @posix_kill(-$procPid, 9);
                           }
                           @proc_terminate($ForeignProc, 9);
                           stream_set_blocking($fPipes[1], false);
                           stream_set_blocking($fPipes[2], false);
                        }
                        $foreignOut = trim((string) stream_get_contents($fPipes[1]));
                        $foreignErr = trim((string) stream_get_contents($fPipes[2]));
                        fclose($fPipes[1]);
                        fclose($fPipes[2]);
                        $closedCode = proc_close($ForeignProc);
                        if ($foreignExit === -1) {
                           $foreignExit = $closedCode;
                        }
                     }
                     $foreignData = json_decode($foreignOut, true);
                     $checkForeignLeg = static fn (mixed $leg): bool => is_array($leg)
                        && ($leg['locked'] ?? false) === true
                        && ($leg['readRefused'] ?? false) === true
                        && ($leg['updateRefused'] ?? false) === true
                        && ($leg['lockRefused'] ?? false) === true
                        && ($leg['noState'] ?? false) === true
                        && ($leg['stateModeIntact'] ?? false) === true
                        && ($leg['jobModeIntact'] ?? false) === true;

                     yield assert(
                        assertion: $foreignTimedOut === false
                           && $foreignExit === 0
                           && is_array($foreignData)
                           && $checkForeignLeg($foreignData['mode0600'] ?? null) === true
                           && $checkForeignLeg($foreignData['mode0644'] ?? null) === true
                           && is_array($foreignData['roLock'] ?? null)
                           && ($foreignData['roLock']['locked'] ?? false) === true
                           && ($foreignData['roLock']['threw'] ?? true) === false
                           && ($foreignData['roLock']['kept'] ?? 0) === 54321
                           && ($foreignData['roLock']['updateRefused'] ?? false) === true
                           && ($foreignData['roLock']['afterUpdateModeIntact'] ?? false) === true
                           && ($foreignData['roLock']['afterUpdateThrew'] ?? true) === false
                           && ($foreignData['roLock']['afterUpdateKept'] ?? 0) === 54321
                           && ($foreignData['roLock']['afterUpdateBlocked'] ?? -1) === 0
                           && ($foreignData['roLock']['hardenedDirThrew'] ?? true) === false
                           && ($foreignData['roLock']['hardenedDirKept'] ?? 0) === 54321
                           && ($foreignData['roLock']['modeIntact'] ?? false) === true
                           && is_array($foreignData['idleRoLock'] ?? null)
                           && ($foreignData['idleRoLock']['opened'] ?? false) === true
                           && ($foreignData['idleRoLock']['update1Ok'] ?? false) === true
                           && ($foreignData['idleRoLock']['mode0600'] ?? false) === true
                           && ($foreignData['idleRoLock']['inodeRotated'] ?? false) === true
                           && ($foreignData['idleRoLock']['sealLeftovers'] ?? -1) === 0
                           && ($foreignData['idleRoLock']['lockedOldInode'] ?? false) === true
                           && ($foreignData['idleRoLock']['readThrew'] ?? true) === false
                           && ($foreignData['idleRoLock']['readVal'] ?? 0) === 777
                           && ($foreignData['idleRoLock']['update2Ok'] ?? false) === true
                           && ($foreignData['idleRoLock']['verifyRotated'] ?? 0) === 777
                           && ($foreignData['idleRoLock']['verifyRotated2'] ?? 0) === 888
                           && is_array($foreignData['foreignDir'] ?? null)
                           && ($foreignData['foreignDir']['readRefused'] ?? false) === true
                           && ($foreignData['foreignDir']['leaked'] ?? -1) === 0,
                        description: "foreign-owned (uid=1) locks and schedule/ are rejected without stalling, contended UID-0 0644 state.json.lock refuses State::update() without sealing, and sealing an uncontended 0644 lock atomically rotates the inode so a retained uid=1 O_RDONLY fd cannot later stall State::read() or State::update() (exit={$foreignExit}, out={$foreignOut}, err={$foreignErr})"
                     );
                  }
                  finally {
                     $probeNs([...$nsPrefix, 'sh', '-c', 'chown -R 0 "$0" 2>/dev/null || true', $foreignBase]);
                     $removeTree($foreignBase);
                  }
               }

               // # 12g. Unprivileged concurrent 0644 -> 0600 lock rotation retry loops (probe-window handoff, barrier-synchronized writers + reader, & in-place chmod fail-fast)
               // 12g-1. Probe-window handoff retry: contended 0644 lock rotates to fresh 0600 sibling mid-probe while old inode stays locked
               $handoffDriver = <<<'PHP'
Bootgly\ABI\Context::bind('RotHandoff');
$State = new Bootgly\ACI\Schedule\State();
$lockPath = "{$State->file}.lock";
$tmpPath = "{$lockPath}.handoff-tmp";

$rotatorCode = <<<'ROTATOR'
$lockPath = $argv[1];
$tmpPath = $argv[2];
$old = @fopen($lockPath, 'c+');
if ($old === false || @flock($old, LOCK_EX | LOCK_NB) === false) {
   fwrite(STDERR, "rotator-lock-failed\n");
   exit(2);
}
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
usleep(20_000);
$prevMask = umask(0077);
$new = @fopen($tmpPath, 'x+b');
umask($prevMask);
if ($new === false) {
   fwrite(STDERR, "rotator-create-failed\n");
   @flock($old, LOCK_UN);
   fclose($old);
   exit(3);
}
fclose($new);
if (@rename($tmpPath, $lockPath) === false) {
   fwrite(STDERR, "rotator-rename-failed\n");
   @unlink($tmpPath);
   @flock($old, LOCK_UN);
   fclose($old);
   exit(4);
}
usleep(60_000);
@flock($old, LOCK_UN);
fclose($old);
ROTATOR;

$rPipes = [];
$Rotator = proc_open(
   [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $rotatorCode, $lockPath, $tmpPath],
   [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
   $rPipes
);
$ready = '';
$updateOk = false;
$updateErr = '';
$rotatorExit = -1;
$rotatorErr = '';
$handoffVal = 0;

try {
   if (is_resource($Rotator)) {
      stream_set_blocking($rPipes[1], false);
      $buf = '';
      $deadline = microtime(true) + 3.0;
      while (microtime(true) < $deadline) {
         $rem = $deadline - microtime(true);
         if ($rem <= 0.0) {
            break;
         }
         $read = [$rPipes[1]];
         $write = null;
         $except = null;
         $sec = (int) $rem;
         $usec = (int) (($rem - $sec) * 1_000_000);
         $sel = @stream_select($read, $write, $except, $sec, $usec);
         if ($sel === false) {
            break;
         }
         if ($sel === 0) {
            continue;
         }
         $ch = @fread($rPipes[1], 1);
         if ($ch === false || $ch === '') {
            if (feof($rPipes[1]) === true) {
               break;
            }
            continue;
         }
         if ($ch === "\n") {
            break;
         }
         $buf .= $ch;
      }
      $ready = trim($buf);
   }

   if ($ready === 'READY') {
      try {
         $State->update('handoff', 7);
         $updateOk = true;
      }
      catch (RuntimeException $Exception) {
         $updateErr = $Exception->getMessage();
      }
   }

   if (is_resource($Rotator)) {
      $waitDeadline = microtime(true) + 3.0;
      while (microtime(true) < $waitDeadline) {
         $st = proc_get_status($Rotator);
         if ($st['running'] === false) {
            $rotatorExit = (int) $st['exitcode'];
            break;
         }
         usleep(10_000);
      }
      stream_set_blocking($rPipes[2], false);
      $rotatorErr = trim((string) @stream_get_contents($rPipes[2]));
   }

   $Verify = new Bootgly\ACI\Schedule\State();
   $handoffVal = $Verify->fetch('handoff');
}
finally {
   foreach ($rPipes as $pipe) {
      if (is_resource($pipe)) {
         @fclose($pipe);
      }
   }
   if (is_resource($Rotator)) {
      $st = proc_get_status($Rotator);
      if ($st['running'] === true) {
         @proc_terminate($Rotator, 9);
      }
      $closed = @proc_close($Rotator);
      if ($rotatorExit === -1) {
         $rotatorExit = $closed;
      }
   }
}

echo json_encode([
   'ready' => $ready,
   'updateOk' => $updateOk,
   'updateErr' => $updateErr,
   'rotatorExit' => $rotatorExit,
   'rotatorErr' => $rotatorErr,
   'handoffVal' => $handoffVal,
]);
PHP;
               $handoffExit = -1;
               $handoffOut = '';
               $handoffErr = '';
               $handoffTimedOut = false;
               $handoffData = null;
               $handoffInoBefore = -1;
               $handoffInoAfter = -1;
               $handoffModeAfter = -1;
               $handoffLeftovers = -1;
               for ($handoffAttempt = 0; $handoffAttempt < 2; $handoffAttempt++) {
                  $handoffStorage = "{$hardeningBase}/rot-handoff-{$handoffAttempt}";
                  $handoffSched = "{$handoffStorage}/projects/RotHandoff/schedule";
                  $handoffLock = "{$handoffSched}/state.json.lock";
                  mkdir("{$handoffStorage}/projects", 0755, true);
                  mkdir("{$handoffStorage}/projects/RotHandoff", $expectedProjectMode);
                  chmod("{$handoffStorage}/projects/RotHandoff", $expectedProjectMode);
                  mkdir($handoffSched, 0700);
                  chmod($handoffSched, 0700);
                  file_put_contents($handoffLock, '');
                  chmod($handoffLock, 0644);
                  clearstatcache(true, $handoffLock);
                  $handoffBeforeStat = @lstat($handoffLock);
                  $handoffInoBefore = is_array($handoffBeforeStat) ? (int) $handoffBeforeStat['ino'] : -1;

                  [$handoffExit, $handoffOut, $handoffErr, $handoffTimedOut] = $probeBounded($handoffStorage, $handoffDriver, 8.0);
                  $handoffData = json_decode($handoffOut, true);
                  clearstatcache(true, $handoffLock);
                  $handoffAfterStat = @lstat($handoffLock);
                  $handoffInoAfter = is_array($handoffAfterStat) ? (int) $handoffAfterStat['ino'] : -1;
                  $handoffModeAfter = is_array($handoffAfterStat) ? ((int) $handoffAfterStat['mode'] & 0777) : -1;
                  $handoffLeftovers = 0;
                  foreach ((array) @scandir($handoffSched) as $entry) {
                     if (is_string($entry) && (str_contains($entry, '.seal-') || str_contains($entry, '.handoff-'))) {
                        $handoffLeftovers++;
                     }
                  }

                  // ? Retry once when the only failure is a scheduler stall pushing rotation past update()'s 50ms probe window
                  $handoffUpdateErr = is_array($handoffData) && is_string($handoffData['updateErr'] ?? null)
                     ? $handoffData['updateErr']
                     : '';
                  $handoffProbeMissed = $handoffTimedOut === false
                     && $handoffExit === 0
                     && trim($handoffErr) === ''
                     && is_array($handoffData)
                     && ($handoffData['ready'] ?? '') === 'READY'
                     && ($handoffData['rotatorExit'] ?? -1) === 0
                     && ($handoffData['updateOk'] ?? false) === false
                     && str_contains($handoffUpdateErr, 'Refusing to seal contended exposed schedule lock')
                     && $handoffModeAfter === 0600
                     && $handoffInoBefore > 0 && $handoffInoAfter > 0 && $handoffInoAfter !== $handoffInoBefore
                     && $handoffLeftovers === 0;
                  if ($handoffProbeMissed === false) {
                     break;
                  }
               }

               // 12g-2. Barrier-synchronized concurrent writers + reader across fresh 0644 -> 0600 rotation (5 rounds)
               $rotWriterCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
$State = new Bootgly\ACI\Schedule\State();
$gate = @fopen($argv[4], 'r');
if ($gate === false) {
   fwrite(STDERR, "gate-open-failed\n");
   exit(2);
}
file_put_contents($argv[5], '1');
flock($gate, LOCK_SH);
flock($gate, LOCK_UN);
fclose($gate);
$State->update($argv[6], (int) $argv[7]);
echo json_encode(['ok' => true, 'val' => $State->fetch($argv[6])]);
PHP;
               $rotReaderCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', rtrim($argv[2], '/'));
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[1], '/') . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
class_exists(Bootgly\ACI\Schedule\State::class);
$gate = @fopen($argv[4], 'r');
if ($gate === false) {
   fwrite(STDERR, "gate-open-failed\n");
   exit(2);
}
file_put_contents($argv[5], '1');
flock($gate, LOCK_SH);
flock($gate, LOCK_UN);
fclose($gate);
$allSeed = true;
for ($i = 0; $i < 5; $i++) {
   $Read = new Bootgly\ACI\Schedule\State();
   if ($Read->fetch('seed') !== 1) {
      $allSeed = false;
   }
}
echo json_encode(['ok' => true, 'allSeed' => $allSeed]);
PHP;

               $rotRoundsOk = true;
               $rotRoundFailures = [];
               for ($round = 0; $round < 5; $round++) {
                  $roundStorage = "{$hardeningBase}/rot-race-{$round}";
                  $roundSlug = "RotRace{$round}";
                  $roundSched = "{$roundStorage}/projects/{$roundSlug}/schedule";
                  $roundLock = "{$roundSched}/state.json.lock";
                  mkdir("{$roundStorage}/projects", 0755, true);
                  mkdir("{$roundStorage}/projects/{$roundSlug}", $expectedProjectMode);
                  chmod("{$roundStorage}/projects/{$roundSlug}", $expectedProjectMode);
                  mkdir($roundSched, 0700);
                  chmod($roundSched, 0700);
                  file_put_contents("{$roundSched}/state.json", '{"seed":1}');
                  chmod("{$roundSched}/state.json", 0600);
                  file_put_contents($roundLock, '');
                  chmod($roundLock, 0644);
                  clearstatcache(true, $roundLock);
                  $roundBeforeStat = @lstat($roundLock);
                  $roundInoBefore = is_array($roundBeforeStat) ? (int) $roundBeforeStat['ino'] : -1;

                  $barrierFile = "{$roundStorage}/barrier.lock";
                  $gate = @fopen($barrierFile, 'c+');
                  $gateLocked = is_resource($gate) && flock($gate, LOCK_EX);
                  $readyFlags = [
                     "{$roundStorage}/w0.ready",
                     "{$roundStorage}/w1.ready",
                     "{$roundStorage}/r0.ready",
                  ];
                  $keyA = "writer_a_{$round}";
                  $valA = 100 + $round;
                  $keyB = "writer_b_{$round}";
                  $valB = 200 + $round;

                  $roundProcs = [];
                  $roundPipes = [];
                  $roundExits = [-1, -1, -1];
                  $roundOuts = ['', '', ''];
                  $roundErrs = ['', '', ''];
                  $roundTimedOut = false;

                  try {
                     $commands = [
                        0 => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $rotWriterCode, BOOTGLY_ROOT_DIR, $roundStorage, $roundSlug, $barrierFile, $readyFlags[0], $keyA, (string) $valA],
                        1 => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $rotWriterCode, BOOTGLY_ROOT_DIR, $roundStorage, $roundSlug, $barrierFile, $readyFlags[1], $keyB, (string) $valB],
                        2 => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $rotReaderCode, BOOTGLY_ROOT_DIR, $roundStorage, $roundSlug, $barrierFile, $readyFlags[2]],
                     ];
                     foreach ($commands as $idx => $cmd) {
                        $pipes = [];
                        $Proc = proc_open(
                           $cmd,
                           [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                           $pipes
                        );
                        if (is_resource($Proc)) {
                           stream_set_blocking($pipes[1], false);
                           stream_set_blocking($pipes[2], false);
                           $roundProcs[$idx] = $Proc;
                           $roundPipes[$idx] = $pipes;
                        }
                     }

                     $armDeadline = microtime(true) + 5.0;
                     while (microtime(true) < $armDeadline) {
                        $allArmed = true;
                        $anyExited = false;
                        foreach ($readyFlags as $idx => $flag) {
                           if (is_file($flag) === false) {
                              $allArmed = false;
                           }
                           if (isset($roundProcs[$idx]) && is_resource($roundProcs[$idx])) {
                              $st = proc_get_status($roundProcs[$idx]);
                              if ($st['running'] === false) {
                                 $anyExited = true;
                                 if ($roundExits[$idx] === -1) {
                                    $roundExits[$idx] = (int) $st['exitcode'];
                                 }
                              }
                           }
                        }
                        if ($allArmed === true || $anyExited === true) {
                           break;
                        }
                        usleep(2000);
                     }

                     // ! Allow armed children to enter flock(LOCK_SH) before releasing the shared barrier
                     usleep(5000);
                     if (is_resource($gate)) {
                        flock($gate, LOCK_UN);
                        fclose($gate);
                        $gate = null;
                     }

                     $runDeadline = microtime(true) + 10.0;
                     while (true) {
                        $stillRunning = false;
                        foreach ($roundProcs as $idx => $Proc) {
                           if (is_resource($Proc) === false) {
                              continue;
                           }
                           $roundOuts[$idx] .= (string) @stream_get_contents($roundPipes[$idx][1]);
                           $roundErrs[$idx] .= (string) @stream_get_contents($roundPipes[$idx][2]);
                           if ($roundExits[$idx] === -1) {
                              $st = proc_get_status($Proc);
                              if ($st['running'] === false) {
                                 $roundExits[$idx] = (int) $st['exitcode'];
                              }
                              else {
                                 $stillRunning = true;
                              }
                           }
                        }
                        if ($stillRunning === false) {
                           break;
                        }
                        if (microtime(true) >= $runDeadline) {
                           $roundTimedOut = true;
                           foreach ($roundProcs as $Proc) {
                              if (is_resource($Proc)) {
                                 @proc_terminate($Proc, 9);
                              }
                           }
                           break;
                        }
                        usleep(10_000);
                     }

                     foreach ($roundProcs as $idx => $Proc) {
                        if ($roundTimedOut === false) {
                           stream_set_blocking($roundPipes[$idx][1], true);
                           stream_set_blocking($roundPipes[$idx][2], true);
                        }
                        $roundOuts[$idx] .= (string) @stream_get_contents($roundPipes[$idx][1]);
                        $roundErrs[$idx] .= (string) @stream_get_contents($roundPipes[$idx][2]);
                        fclose($roundPipes[$idx][1]);
                        fclose($roundPipes[$idx][2]);
                        $closed = proc_close($Proc);
                        if ($roundExits[$idx] === -1) {
                           $roundExits[$idx] = $closed;
                        }
                        unset($roundProcs[$idx], $roundPipes[$idx]);
                     }
                  }
                  finally {
                     if (is_resource($gate)) {
                        @flock($gate, LOCK_UN);
                        @fclose($gate);
                     }
                     foreach ($roundPipes as $pipes) {
                        foreach ($pipes as $pipe) {
                           if (is_resource($pipe)) {
                              @fclose($pipe);
                           }
                        }
                     }
                     foreach ($roundProcs as $Proc) {
                        if (is_resource($Proc)) {
                           @proc_terminate($Proc, 9);
                           @proc_close($Proc);
                        }
                     }
                  }

                  clearstatcache(true, $roundLock);
                  $roundAfterStat = @lstat($roundLock);
                  $roundInoAfter = is_array($roundAfterStat) ? (int) $roundAfterStat['ino'] : -1;
                  $roundModeAfter = is_array($roundAfterStat) ? ((int) $roundAfterStat['mode'] & 0777) : -1;
                  $roundLeftovers = 0;
                  foreach ((array) @scandir($roundSched) as $entry) {
                     if (is_string($entry) && str_contains($entry, '.seal-')) {
                        $roundLeftovers++;
                     }
                  }
                  $roundFinal = json_decode((string) @file_get_contents("{$roundSched}/state.json"), true);
                  $w0Data = json_decode(trim($roundOuts[0]), true);
                  $w1Data = json_decode(trim($roundOuts[1]), true);
                  $r0Data = json_decode(trim($roundOuts[2]), true);

                  $roundPass = $gateLocked === true
                     && $roundTimedOut === false
                     && $roundExits === [0, 0, 0]
                     && trim($roundErrs[0]) === ''
                     && trim($roundErrs[1]) === ''
                     && trim($roundErrs[2]) === ''
                     && is_array($w0Data) && ($w0Data['ok'] ?? false) === true
                     && is_array($w1Data) && ($w1Data['ok'] ?? false) === true
                     && is_array($r0Data) && ($r0Data['ok'] ?? false) === true && ($r0Data['allSeed'] ?? false) === true
                     && $roundModeAfter === 0600
                     && $roundInoBefore > 0 && $roundInoAfter > 0 && $roundInoAfter !== $roundInoBefore
                     && $roundLeftovers === 0
                     && is_array($roundFinal)
                     && ($roundFinal['seed'] ?? null) === 1
                     && ($roundFinal[$keyA] ?? null) === $valA
                     && ($roundFinal[$keyB] ?? null) === $valB;
                  if ($roundPass === false) {
                     $rotRoundsOk = false;
                     $rotRoundFailures[] = [
                        'round' => $round,
                        'exits' => $roundExits,
                        'errs' => $roundErrs,
                        'outs' => $roundOuts,
                        'mode' => $roundModeAfter,
                        'rotated' => $roundInoAfter !== $roundInoBefore,
                        'leftovers' => $roundLeftovers,
                        'final' => $roundFinal,
                     ];
                  }
               }

               $rotFailJson = (string) json_encode($rotRoundFailures);
               yield assert(
                  assertion: $handoffTimedOut === false
                     && $handoffExit === 0
                     && trim($handoffErr) === ''
                     && is_array($handoffData)
                     && ($handoffData['ready'] ?? '') === 'READY'
                     && ($handoffData['updateOk'] ?? false) === true
                     && ($handoffData['rotatorExit'] ?? -1) === 0
                     && ($handoffData['handoffVal'] ?? 0) === 7
                     && $handoffModeAfter === 0600
                     && $handoffInoBefore > 0 && $handoffInoAfter > 0 && $handoffInoAfter !== $handoffInoBefore
                     && $handoffLeftovers === 0
                     && $rotRoundsOk === true,
                  description: "Concurrent 0644 -> 0600 lock rotation retries succeed on probe-window handoff and across 5 barrier-synchronized dual-writer + reader rounds with 0600 rotated inodes, zero .seal-* leftovers, and both writers' keys preserved (handoff={$handoffOut}, handoffErr={$handoffErr}, roundsFail={$rotFailJson})"
               );

               // 12g-3. In-place chmod 0600 on contended 0644 lock (same inode, no rename) still fails fast instead of blocking on flock()
               $inplaceDriver = <<<'PHP'
Bootgly\ABI\Context::bind('RotInplace');
$State = new Bootgly\ACI\Schedule\State();
$lockPath = "{$State->file}.lock";

$holderCode = <<<'HOLDER'
$lockPath = $argv[1];
$fd = @fopen($lockPath, 'c+');
if ($fd === false || @flock($fd, LOCK_EX | LOCK_NB) === false) {
   if (is_resource($fd)) {
      @fclose($fd);
   }
   fwrite(STDERR, "holder-lock-failed\n");
   exit(2);
}
try {
   fwrite(STDOUT, "READY\n");
   fflush(STDOUT);
   usleep(15_000);
   if (@chmod($lockPath, 0600) === false) {
      fwrite(STDERR, "holder-chmod-failed\n");
      exit(3);
   }
   usleep(1_500_000);
}
finally {
   @flock($fd, LOCK_UN);
   @fclose($fd);
}
HOLDER;

$hPipes = [];
$Holder = proc_open(
   [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $holderCode, $lockPath],
   [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
   $hPipes
);
$ready = '';
$updateOk = false;
$updateErr = '';
$updateElapsed = -1.0;
$holderErr = '';

try {
   if (is_resource($Holder)) {
      stream_set_blocking($hPipes[1], false);
      $buf = '';
      $deadline = microtime(true) + 3.0;
      while (microtime(true) < $deadline) {
         $rem = $deadline - microtime(true);
         if ($rem <= 0.0) {
            break;
         }
         $read = [$hPipes[1]];
         $write = null;
         $except = null;
         $sec = (int) $rem;
         $usec = (int) (($rem - $sec) * 1_000_000);
         $sel = @stream_select($read, $write, $except, $sec, $usec);
         if ($sel === false) {
            break;
         }
         if ($sel === 0) {
            continue;
         }
         $ch = @fread($hPipes[1], 1);
         if ($ch === false || $ch === '') {
            if (feof($hPipes[1]) === true) {
               break;
            }
            continue;
         }
         if ($ch === "\n") {
            break;
         }
         $buf .= $ch;
      }
      $ready = trim($buf);
   }

   if ($ready === 'READY') {
      $t0 = microtime(true);
      try {
         $State->update('inplace_chmod', 1);
         $updateOk = true;
      }
      catch (RuntimeException $Exception) {
         $updateErr = $Exception->getMessage();
      }
      $updateElapsed = microtime(true) - $t0;
   }

   if (is_resource($Holder)) {
      stream_set_blocking($hPipes[2], false);
      $holderErr = trim((string) @stream_get_contents($hPipes[2]));
   }
}
finally {
   foreach ($hPipes as $pipe) {
      if (is_resource($pipe)) {
         @fclose($pipe);
      }
   }
   if (is_resource($Holder)) {
      $st = proc_get_status($Holder);
      if ($st['running'] === true) {
         @proc_terminate($Holder, 9);
      }
      @proc_close($Holder);
   }
}

echo json_encode([
   'ready' => $ready,
   'updateOk' => $updateOk,
   'updateErr' => $updateErr,
   'elapsed' => $updateElapsed,
   'holderErr' => $holderErr,
]);
PHP;
               $inplaceExit = -1;
               $inplaceOut = '';
               $inplaceErr = '';
               $inplaceTimedOut = false;
               $inplaceData = null;
               $inplaceUpdateErr = '';
               $inplaceElapsed = -1.0;
               $inplaceInoBefore = -1;
               $inplaceInoAfter = -1;
               $inplaceModeAfter = -1;
               $inplaceLeftovers = -1;
               $inplaceSched = '';
               for ($inplaceAttempt = 0; $inplaceAttempt < 4; $inplaceAttempt++) {
                  $inplaceStorage = "{$hardeningBase}/rot-inplace-{$inplaceAttempt}";
                  $inplaceSched = "{$inplaceStorage}/projects/RotInplace/schedule";
                  $inplaceLock = "{$inplaceSched}/state.json.lock";
                  mkdir("{$inplaceStorage}/projects", 0755, true);
                  mkdir("{$inplaceStorage}/projects/RotInplace", $expectedProjectMode);
                  chmod("{$inplaceStorage}/projects/RotInplace", $expectedProjectMode);
                  mkdir($inplaceSched, 0700);
                  chmod($inplaceSched, 0700);
                  file_put_contents($inplaceLock, '');
                  chmod($inplaceLock, 0644);
                  clearstatcache(true, $inplaceLock);
                  $inplaceBeforeStat = @lstat($inplaceLock);
                  $inplaceInoBefore = is_array($inplaceBeforeStat) ? (int) $inplaceBeforeStat['ino'] : -1;

                  [$inplaceExit, $inplaceOut, $inplaceErr, $inplaceTimedOut] = $probeBounded($inplaceStorage, $inplaceDriver, 8.0);
                  $inplaceData = json_decode($inplaceOut, true);
                  $inplaceUpdateErr = is_array($inplaceData) && is_string($inplaceData['updateErr'] ?? null)
                     ? $inplaceData['updateErr']
                     : '';
                  $inplaceElapsed = is_array($inplaceData) && (is_float($inplaceData['elapsed'] ?? null) || is_int($inplaceData['elapsed'] ?? null))
                     ? (float) $inplaceData['elapsed']
                     : -1.0;
                  clearstatcache(true, $inplaceLock);
                  $inplaceAfterStat = @lstat($inplaceLock);
                  $inplaceInoAfter = is_array($inplaceAfterStat) ? (int) $inplaceAfterStat['ino'] : -1;
                  $inplaceModeAfter = is_array($inplaceAfterStat) ? ((int) $inplaceAfterStat['mode'] & 0777) : -1;
                  $inplaceLeftovers = 0;
                  foreach ((array) @scandir($inplaceSched) as $entry) {
                     if (is_string($entry) && str_contains($entry, '.seal-')) {
                        $inplaceLeftovers++;
                     }
                  }

                  // ? Retry when a scheduler stall pushed chmod(0600) outside update()'s 50ms probe window (either before initial fstat() or after the probe threw)
                  $inplaceBaseOk = $inplaceTimedOut === false
                     && $inplaceExit === 0
                     && trim($inplaceErr) === ''
                     && is_array($inplaceData)
                     && ($inplaceData['ready'] ?? '') === 'READY'
                     && ($inplaceData['holderErr'] ?? '') === ''
                     && $inplaceInoBefore > 0 && $inplaceInoAfter === $inplaceInoBefore
                     && $inplaceLeftovers === 0;
                  $inplaceChmodBeforeProbe = $inplaceBaseOk
                     && ($inplaceData['updateOk'] ?? false) === true
                     && $inplaceModeAfter === 0600
                     && is_file("{$inplaceSched}/state.json") === true;
                  $inplaceChmodAfterProbe = $inplaceBaseOk
                     && ($inplaceData['updateOk'] ?? true) === false
                     && str_contains($inplaceUpdateErr, 'Refusing to seal contended exposed schedule lock')
                     && $inplaceModeAfter === 0644
                     && is_file("{$inplaceSched}/state.json") === false;
                  if ($inplaceChmodBeforeProbe === false && $inplaceChmodAfterProbe === false) {
                     break;
                  }
               }

               $inplaceTimedOutLabel = $inplaceTimedOut ? 'true' : 'false';
               yield assert(
                  assertion: $inplaceTimedOut === false
                     && $inplaceExit === 0
                     && trim($inplaceErr) === ''
                     && is_array($inplaceData)
                     && ($inplaceData['ready'] ?? '') === 'READY'
                     && ($inplaceData['updateOk'] ?? true) === false
                     && ($inplaceData['holderErr'] ?? '') === ''
                     && $inplaceElapsed >= 0.0 && $inplaceElapsed < 0.8
                     && str_contains($inplaceUpdateErr, 'Refusing to seal contended exposed schedule lock')
                     && $inplaceModeAfter === 0600
                     && $inplaceInoBefore > 0 && $inplaceInoAfter === $inplaceInoBefore
                     && $inplaceLeftovers === 0
                     && is_file("{$inplaceSched}/state.json") === false,
                  description: "In-place chmod 0600 on a contended 0644 state.json.lock (same inode, no rename) still fails fast with RuntimeException without stalling on blocking flock() (timedOut={$inplaceTimedOutLabel}, exit={$inplaceExit}, elapsed={$inplaceElapsed}, out={$inplaceOut}, err={$inplaceErr}, inoBefore={$inplaceInoBefore}, inoAfter={$inplaceInoAfter}, modeAfter={$inplaceModeAfter})"
               );

               // # 13. Real setfacl -d on state.json.lock & .seal-<nonce>, backup failure throws RuntimeException, and Context::$reason surfaced
               $aclSchedBase = "{$hardeningBase}/acl-sched";
               $aclSchedDir = "{$aclSchedBase}/projects/AclApp/schedule";
               mkdir($aclSchedDir, 0700, true);
               $aclReady = false;
               $aclSkipReason = 'setfacl unavailable';
               if (trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
                  $aclOut = [];
                  $aclRc = 1;
                  @exec('setfacl -d -m u::rwX,g::rwX,o::rX ' . escapeshellarg($aclSchedDir) . ' 2>/dev/null', $aclOut, $aclRc);
                  if ($aclRc === 0) {
                     $canary = "{$aclSchedDir}/.acl-canary";
                     $prevMask = umask(0077);
                     try {
                        $canaryHandle = @fopen($canary, 'x+b');
                        if (is_resource($canaryHandle)) {
                           fclose($canaryHandle);
                        }
                     }
                     finally {
                        umask($prevMask);
                     }
                     clearstatcache(true, $canary);
                     $canaryStat = @lstat($canary);
                     @unlink($canary);
                     if (is_array($canaryStat) && (((int) $canaryStat['mode'] & 0077) !== 0)) {
                        $aclReady = true;
                     }
                     else {
                        $aclSkipReason = 'filesystem did not honor setfacl -d default ACL over umask(0077)';
                     }
                  }
                  else {
                     $aclSkipReason = 'setfacl -d failed on temporary filesystem';
                  }
               }
               if ($aclReady === true) {
                  [$aclExit, $aclOut, $aclErr] = $probe($aclSchedBase, <<<'PHP'
Bootgly\ABI\Context::bind('AclApp');
$State = new Bootgly\ACI\Schedule\State();
$State->update('first', 100);
$lock = dirname($State->file) . '/state.json.lock';
clearstatcache(true, $lock);
$firstStat = @lstat($lock);
$firstMode = is_array($firstStat) ? ((int) $firstStat['mode'] & 0777) : -1;
$firstIno = is_array($firstStat) ? (int) $firstStat['ino'] : -1;

// Force exposed 0644 lock so next update() rotates through .seal-<nonce> under default ACL
chmod($lock, 0644);
$State->update('second', 200);
clearstatcache(true, $lock);
$sealedStat = @lstat($lock);
$sealedMode = is_array($sealedStat) ? ((int) $sealedStat['mode'] & 0777) : -1;
$sealedIno = is_array($sealedStat) ? (int) $sealedStat['ino'] : -1;

echo json_encode([
   'firstMode' => $firstMode,
   'sealedMode' => $sealedMode,
   'rotated' => $firstIno > 0 && $sealedIno > 0 && $sealedIno !== $firstIno,
]);
PHP);
                  $aclData = json_decode($aclOut, true);
                  yield assert(
                     assertion: $aclExit === 0
                        && is_array($aclData)
                        && ($aclData['firstMode'] ?? -1) === 0600
                        && ($aclData['sealedMode'] ?? -1) === 0600
                        && ($aclData['rotated'] ?? false) === true,
                     description: "Schedule\\State seals both initial state.json.lock and rotated .seal-<nonce> to 0600 under real setfacl -d default ACL (out={$aclOut}, err={$aclErr})"
                  );
               }
               else {
                  yield (new Assertion(description: "Schedule\\State default POSIX ACL sealing skipped ({$aclSkipReason})"))->skip();
               }

               // Backup write failure throws RuntimeException while keeping $this->runs synced with persisted primary
               $bakFailBase = "{$hardeningBase}/bak-fail";
               $bakFailDir = "{$bakFailBase}/projects/BakFail/schedule";
               mkdir("{$bakFailDir}/state.json.bak", 0700, true);
               chmod("{$bakFailBase}/projects/BakFail", 0700);
               [$bakExit, $bakOut, $bakErr] = $probe($bakFailBase, <<<'PHP'
Bootgly\ABI\Context::bind('BakFail');
$State = new Bootgly\ACI\Schedule\State();
$threw = false;
$message = '';
try {
   $State->update('persisted', 555);
}
catch (RuntimeException $Exception) {
   $threw = true;
   $message = $Exception->getMessage();
}
$Reloaded = new Bootgly\ACI\Schedule\State();
echo json_encode([
   'threw' => $threw,
   'message' => $message,
   'inMemory' => $State->fetch('persisted'),
   'onDisk' => $Reloaded->fetch('persisted'),
]);
PHP);
               $bakData = json_decode($bakOut, true);
               yield assert(
                  assertion: $bakExit === 0
                     && is_array($bakData)
                     && ($bakData['threw'] ?? false) === true
                     && str_contains((string) ($bakData['message'] ?? ''), 'backup')
                     && ($bakData['inMemory'] ?? 0) === 555
                     && ($bakData['onDisk'] ?? 0) === 555,
                  description: "Schedule\\State::update() throws RuntimeException when state.json.bak replacement fails while updating in-memory runs to match persisted primary (out={$bakOut}, err={$bakErr})"
               );

               // Context::$reason is surfaced by both Schedule\State and Schedule\Lock when Context::prepare() refuses unsafe ancestor
               $reasonParent = "{$hardeningBase}/reason-gw";
               mkdir($reasonParent, 0755, true);
               chmod($reasonParent, 0775);
               [$reasonExit, $reasonOut, $reasonErr] = $probe("{$reasonParent}/unused", <<<PHP
Bootgly\\ABI\\Context::bind('ReasonApp', '{$reasonParent}/storage/');
\$stateMsg = '';
try {
   new Bootgly\\ACI\\Schedule\\State();
}
catch (RuntimeException \$Exception) {
   \$stateMsg = \$Exception->getMessage();
}
\$lockMsg = '';
try {
   new Bootgly\\ACI\\Schedule\\Lock('job');
}
catch (RuntimeException \$Exception) {
   \$lockMsg = \$Exception->getMessage();
}
echo json_encode(['stateMsg' => \$stateMsg, 'lockMsg' => \$lockMsg]);
PHP);
               chmod($reasonParent, 0755);
               $reasonData = json_decode($reasonOut, true);
               yield assert(
                  assertion: $reasonExit === 0
                     && is_array($reasonData)
                     && str_contains((string) ($reasonData['stateMsg'] ?? ''), 'chmod +t')
                     && str_contains((string) ($reasonData['stateMsg'] ?? ''), '1775')
                     && str_contains((string) ($reasonData['lockMsg'] ?? ''), 'chmod +t')
                     && str_contains((string) ($reasonData['lockMsg'] ?? ''), '1775'),
                  description: "Schedule\\State and Schedule\\Lock surface Context::\$reason (including chmod +t guidance) on Context::prepare() refusal (out={$reasonOut}, err={$reasonErr})"
               );
            }
            finally {
               $removeTree($hardeningBase);
            }
         }
      }
      finally {
         Context::bind($previous);
         foreach ([$alpha, $beta, $readOnly, $corruptNoBak, $corruptBoth, $badDir, $releaseSlug] as $project) {
            $removeTree(BOOTGLY_STORAGE_DIR . "projects/{$project}");
         }
      }
   }
);
