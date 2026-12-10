<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'CLI queue run (--workers, --memory, --stop-when-empty, --drain, --sleep), schedule run on Watcher and zero ACI→WPI dependency',
   skip: function_exists('proc_open') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $dir = Temporaries::reserve('queue-cli');
      $store = "{$dir}/store";
      $outDir = "{$dir}/out";
      mkdir($store, 0775, true);
      mkdir($outDir, 0775, true);

      // Write a tiny project queues.php with a concrete handler class
      $queuesPhp = <<<PHP
<?php
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;

if (class_exists('CliQueueProbeHandler', false) === false) {
   final class CliQueueProbeHandler implements Handler
   {
      /** @var array<int,string> */
      public static array \$retained = [];

      public function handle (Job \$Job): void
      {
         \$out = (string) (\$Job->payload['out'] ?? '');
         \$id = (string) (\$Job->payload['id'] ?? '0');

         if (isset(\$Job->payload['started'])) {
            file_put_contents((string) \$Job->payload['started'], (string) posix_getpid());
         }
         if (isset(\$Job->payload['allocateMB'])) {
            self::\$retained[] = str_repeat('Q', (int) \$Job->payload['allocateMB'] * 1024 * 1024);
         }
         if (isset(\$Job->payload['sleepMs'])) {
            usleep((int) \$Job->payload['sleepMs'] * 1_000);
         }

         file_put_contents("{\$out}/job-{\$id}.log", posix_getpid() . "\\n", FILE_APPEND | LOCK_EX);
      }
   }
}

return [
   'driver' => 'file',
   'path' => '{$store}',
];
PHP;
      file_put_contents("{$dir}/queues.php", $queuesPhp);
      require_once "{$dir}/queues.php";

      $bootgly = BOOTGLY_ROOT_DIR . 'bootgly';

      $runCli = static function (array $args) use ($bootgly, $dir): array {
         $pipes = [];
         $proc = proc_open(
            [PHP_BINARY, $bootgly, ...$args],
            [
               0 => ['file', '/dev/null', 'r'],
               1 => ['pipe', 'w'],
               2 => ['pipe', 'w'],
            ],
            $pipes,
            $dir
         );
         if (is_resource($proc) === false) {
            return [-1, '', ''];
         }
         $stdout = (string) stream_get_contents($pipes[1]);
         $stderr = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($proc);

         return [$code, $stdout, $stderr];
      };

      // # 1. Multi-worker --stop-when-empty E2E via real CLI
      $Queues = new Queues(['driver' => 'file', 'path' => $store]);
      $Queue = $Queues->fetch('default');
      for ($i = 0; $i < 10; $i++) {
         /** @phpstan-ignore argument.type */
         $Queue->enqueue(new Job('CliQueueProbeHandler', ['out' => $outDir, 'id' => (string) $i]));
      }

      [$exit1] = $runCli(['queue', 'run', 'default', '--workers=2', '--stop-when-empty', '--sleep=0.02']);

      $allExactOnce = true;
      for ($i = 0; $i < 10; $i++) {
         $lines = @file("{$outDir}/job-{$i}.log", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
         if (is_array($lines) === false || count($lines) !== 1) {
            $allExactOnce = false;
            break;
         }
      }

      yield new Assertion(description: 'bootgly queue run --workers=2 --stop-when-empty drains all jobs exactly once and exits 0')
         ->expect([
            'exit' => $exit1,
            'allExactOnce' => $allExactOnce,
            'remaining' => $Queue->count(),
         ], Op::Identical, [
            'exit' => 0,
            'allExactOnce' => true,
            'remaining' => 0,
         ])
         ->assert();

      // # 2. --memory=SIZE recycle E2E via real CLI (Bytes::parse(), relative to host PHP baseline)
      $memDir = "{$dir}/mem";
      mkdir($memDir, 0775, true);
      $Queue->clear();
      $baselineMB = (int) ceil(memory_get_usage(true) / (1024 * 1024));
      $ceilingMB = max(20, $baselineMB + 12);
      $allocMB = $ceilingMB + 8;
      /** @phpstan-ignore argument.type */
      $HeavyCli = new Job('CliQueueProbeHandler', ['out' => $memDir, 'id' => 'heavy', 'allocateMB' => $allocMB]);
      $HeavyCli->postpone(time() - 2);
      /** @phpstan-ignore argument.type */
      $AfterCli = new Job('CliQueueProbeHandler', ['out' => $memDir, 'id' => 'after']);
      $AfterCli->postpone(time() - 1);
      $Queue->enqueue($HeavyCli);
      $Queue->enqueue($AfterCli);

      [$exit2] = $runCli(['queue', 'run', 'default', '--workers=1', "--memory={$ceilingMB}M", '--stop-when-empty', '--sleep=0.02']);
      $pidHeavy = trim((string) @file_get_contents("{$memDir}/job-heavy.log"));
      $pidAfter = trim((string) @file_get_contents("{$memDir}/job-after.log"));

      yield new Assertion(description: 'bootgly queue run --memory=SIZE recycles the worker cleanly and drains remaining jobs with a fresh PID')
         ->expect([
            'exit' => $exit2,
            'distinctPIDs' => $pidHeavy !== '' && $pidAfter !== '' && $pidHeavy !== $pidAfter,
            'remaining' => $Queue->count(),
         ], Op::Identical, [
            'exit' => 0,
            'distinctPIDs' => true,
            'remaining' => 0,
         ])
         ->assert();

      // # 3. Graceful SIGTERM drain E2E via real CLI
      $drainDir = "{$dir}/drain";
      mkdir($drainDir, 0775, true);
      $startedMarker = "{$drainDir}/started";
      $Queue->clear();
      /** @phpstan-ignore argument.type */
      $Queue->enqueue(new Job('CliQueueProbeHandler', [
         'out' => $drainDir,
         'id' => 'slow',
         'started' => $startedMarker,
         'sleepMs' => 120,
      ]));

      $pipes = [];
      $proc = proc_open(
         [PHP_BINARY, $bootgly, 'queue', 'run', 'default', '--workers=1', '--drain=5', '--sleep=0.02'],
         [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ],
         $pipes,
         $dir
      );
      $drainExit = -1;
      $workerPID = 0;
      if (is_resource($proc)) {
         $status = proc_get_status($proc);
         $supervisorPID = (int) $status['pid'];
         $deadline = hrtime(true) + 5_000_000_000;
         while (is_file($startedMarker) === false && hrtime(true) < $deadline) {
            usleep(10_000);
         }
         $workerPID = (int) trim((string) @file_get_contents($startedMarker));
         // Enqueue a due backlog job while slow is in-flight, then trigger graceful drain
         /** @phpstan-ignore argument.type */
         $Queue->enqueue(new Job('CliQueueProbeHandler', ['out' => $drainDir, 'id' => 'later']));
         posix_kill($supervisorPID, SIGTERM);
         stream_get_contents($pipes[1]);
         stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $drainExit = proc_close($proc);
      }

      yield new Assertion(description: 'bootgly queue run drains cleanly on SIGTERM without truncating the in-flight job or leaving orphan workers')
         ->expect([
            'drainExit' => $drainExit,
            'inFlightDone' => is_file("{$drainDir}/job-slow.log"),
            'laterPreserved' => is_file("{$drainDir}/job-later.log") === false && $Queue->count() === 1,
            'workerGone' => $workerPID > 0 && Process::check($workerPID) === false,
         ], Op::Identical, [
            'drainExit' => 0,
            'inFlightDone' => true,
            'laterPreserved' => true,
            'workerGone' => true,
         ])
         ->assert();

      // # 4. Invalid CLI options & unregistered driver rejected cleanly (M2, M3)
      $badExits = [];
      foreach ([
         ['queue', 'run', '--bogus'],
         ['queue', 'run', '--workers=0'],
         ['queue', 'run', '--memory=bogus'],
         ['queue', 'run', '--stop-when-empty=yes'],
         ['queue', 'run', '--drain=-1'],
         ['queue', 'run', '--drain=1e20'],
         ['queue', 'run', '--sleep=0'],
         ['queue', 'run', '--sleep=1e20'],
      ] as $args) {
         [$badCode] = $runCli($args);
         $badExits[] = $badCode !== 0;
      }

      // Below-baseline --memory surfaces warning and still exits cleanly on empty queue (L5)
      [$lowMemExit, $lowMemOut] = $runCli(['queue', 'run', 'default', '--memory=1M', '--stop-when-empty', '--sleep=0.02']);

      // Unregistered driver in queues.php must fail loudly without crash-looping
      $badDriverDir = "{$dir}/bad-driver";
      mkdir($badDriverDir, 0775, true);
      file_put_contents("{$badDriverDir}/queues.php", "<?php\nreturn ['driver' => 'nonexistent_driver'];\n");
      $bdPipes = [];
      $bdProc = proc_open(
         [PHP_BINARY, $bootgly, 'queue', 'run', '--stop-when-empty'],
         [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ],
         $bdPipes,
         $badDriverDir
      );
      $badDriverExit = 0;
      $badDriverOut = '';
      if (is_resource($bdProc)) {
         $badDriverOut = (string) stream_get_contents($bdPipes[1]) . (string) stream_get_contents($bdPipes[2]);
         fclose($bdPipes[1]);
         fclose($bdPipes[2]);
         $badDriverExit = proc_close($bdProc);
      }

      // Uncaught exception inside worker closure is surfaced to STDERR (R2-M7)
      $crashDriverDir = "{$dir}/crash-worker";
      mkdir($crashDriverDir, 0775, true);
      file_put_contents(
         "{$crashDriverDir}/queues.php",
         "<?php\nreturn ['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.2];\n"
      );
      $cwPipes = [];
      $cwProc = proc_open(
         [PHP_BINARY, $bootgly, 'queue', 'run', '--workers=1', '--drain=1', '--sleep=0.02'],
         [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ],
         $cwPipes,
         $crashDriverDir
      );
      $crashStderr = '';
      if (is_resource($cwProc)) {
         stream_set_blocking($cwPipes[2], false);
         $cwStatus = proc_get_status($cwProc);
         $cwPID = (int) $cwStatus['pid'];
         $cwDeadline = hrtime(true) + 3_000_000_000;
         while (str_contains($crashStderr, '[supervisor.worker]') === false && hrtime(true) < $cwDeadline) {
            $crashStderr .= (string) fread($cwPipes[2], 4096);
            usleep(10_000);
         }
         posix_kill($cwPID, SIGTERM);
         stream_set_blocking($cwPipes[2], true);
         stream_get_contents($cwPipes[1]);
         $crashStderr .= (string) stream_get_contents($cwPipes[2]);
         fclose($cwPipes[1]);
         fclose($cwPipes[2]);
         proc_close($cwProc);
      }

      // Non-pcntl fallback path also reports sanitized/redacted Throwables to STDERR (R2-L11, R3-L6)
      $fallbackDir = "{$dir}/fallback-stderr";
      mkdir($fallbackDir, 0775, true);
      $FallbackQueues = new Queues(['driver' => 'file', 'path' => "{$fallbackDir}/store"]);
      /** @phpstan-ignore argument.type */
      $FallbackQueues->fetch('default')->enqueue(new Job('CliQueueProbeHandler', ['out' => $fallbackDir, 'id' => 'fb']));
      file_put_contents(
         "{$fallbackDir}/queues.php",
         "<?php\nrequire_once '{$dir}/queues.php';\n"
         . "Bootgly\\ABI\\Events\\Emitter::\$Instance->listen(Bootgly\\ACI\\Queues\\Events::Processed, static function (): void {\n"
         . "   throw new RuntimeException(\"bad-sink https://alice:topsecret@example.test/hook \\x1b]52;c;abc\\x07 \\x9b31m\");\n"
         . "});\n"
         . "return ['driver' => 'file', 'path' => '{$fallbackDir}/store'];\n"
      );
      $fbPipes = [];
      $fbProc = proc_open(
         [PHP_BINARY, '-d', 'disable_functions=pcntl_fork', $bootgly, 'queue', 'run', 'default', '--stop-when-empty', '--sleep=0.02'],
         [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ],
         $fbPipes,
         $fallbackDir
      );
      $fallbackStderr = '';
      $fallbackExit = -1;
      if (is_resource($fbProc)) {
         stream_get_contents($fbPipes[1]);
         $fallbackStderr = (string) stream_get_contents($fbPipes[2]);
         fclose($fbPipes[1]);
         fclose($fbPipes[2]);
         $fallbackExit = proc_close($fbProc);
      }

      // # 5. ScheduleCommand on Watcher executes due tasks AND reacts promptly to SIGTERM (< 1s)
      $schedTickMarker = "{$dir}/sched.ticked";
      $schedPhp = <<<PHP
<?php
return static function (Bootgly\ACI\Schedule \$Schedule): void {
   \$Schedule->add('cli.probe', static function (): void {
      file_put_contents('{$schedTickMarker}', 'ran');
   })->repeat('* * * * *');
};
PHP;
      file_put_contents("{$dir}/schedule.php", $schedPhp);
      $schedScript = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
$Command = new Bootgly\commands\ScheduleCommand();
exit($Command->run(['run']) ? 0 : 1);
PHP;
      mkdir("{$dir}/storage", 0775, true);
      $sPipes = [];
      $sProc = proc_open(
         [PHP_BINARY, '-r', $schedScript, $dir, BOOTGLY_ROOT_DIR],
         [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
         ],
         $sPipes,
         $dir
      );
      $schedExit = -1;
      $schedMs = 9_999.0;
      if (is_resource($sProc)) {
         stream_set_blocking($sPipes[1], false);
         $sStatus = proc_get_status($sProc);
         $sPID = (int) $sStatus['pid'];
         // Wait until initial Schedule::tick() actually runs the registered task
         $deadline = hrtime(true) + 3_000_000_000;
         while (is_file($schedTickMarker) === false && hrtime(true) < $deadline) {
            fread($sPipes[1], 1024);
            usleep(10_000);
         }
         $t0 = hrtime(true);
         posix_kill($sPID, SIGTERM);
         stream_set_blocking($sPipes[1], true);
         stream_get_contents($sPipes[1]);
         stream_get_contents($sPipes[2]);
         fclose($sPipes[1]);
         fclose($sPipes[2]);
         $schedExit = proc_close($sProc);
         $schedMs = (hrtime(true) - $t0) / 1_000_000;
      }

      // # 6. Zero ACI -> WPI dependency across all worker/process/queue/command files
      $wpiLeaks = [];
      $targets = [
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Events/Watcher.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Process.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Process/Children.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Process/Supervisor.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Process/Supervisor/Restarts.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues/Drivers.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues/Drivers/Sync.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues/Events.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues/Queue.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Queues/Worker.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/commands/QueueCommand.php',
         BOOTGLY_ROOT_DIR . 'Bootgly/commands/ScheduleCommand.php',
      ];
      foreach ($targets as $file) {
         $contents = (string) file_get_contents($file);
         if (preg_match('/^\s*use\s+.*Bootgly\\\\WPI/m', $contents) === 1) {
            $wpiLeaks[] = basename($file);
         }
      }

      yield new Assertion(description: 'Invalid flags/drivers are refused, warnings/errors surface cleanly, ScheduleCommand runs tasks and stops promptly on Watcher, and CLI queue workers introduce zero ACI→WPI dependency')
         ->expect([
            'badExits' => $badExits,
            'lowMemWarned' => $lowMemExit === 0 && str_contains($lowMemOut, 'memory recycling is disabled'),
            'badDriverFailed' => $badDriverExit !== 0 && str_contains($badDriverOut, 'nonexistent_driver'),
            'crashReported' => str_contains($crashStderr, '[supervisor.worker]'),
            'fallbackReported' => $fallbackExit === 0 && str_contains($fallbackStderr, 'bad-sink'),
            'fallbackRedacted' => str_contains($fallbackStderr, 'topsecret') === false
               && str_contains($fallbackStderr, "\x1b") === false
               && str_contains($fallbackStderr, "\x9b") === false,
            'schedTicked' => @file_get_contents($schedTickMarker) === 'ran',
            'schedExit' => $schedExit,
            'schedPrompt' => $schedMs < 1_000.0,
            'wpiLeaks' => $wpiLeaks,
         ], Op::Identical, [
            'badExits' => array_fill(0, 8, true),
            'lowMemWarned' => true,
            'badDriverFailed' => true,
            'crashReported' => true,
            'fallbackReported' => true,
            'fallbackRedacted' => true,
            'schedTicked' => true,
            'schedExit' => 0,
            'schedPrompt' => true,
            'wpiLeaks' => [],
         ])
         ->assert();
   }),
);
