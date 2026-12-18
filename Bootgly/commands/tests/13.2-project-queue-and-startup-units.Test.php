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


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use function array_diff;
use function array_values;
use function assert;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fread;
use function function_exists;
use function getenv;
use function hash;
use function hrtime;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function json_decode;
use function mkdir;
use function posix_geteuid;
use function posix_kill;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function rewind;
use function rmdir;
use function rtrim;
use function scandir;
use function str_contains;
use function stream_get_contents;
use function stream_set_blocking;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

use const Bootgly\CLI;
use Bootgly\ACI\Process\Inits;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\CLI\Terminal\Output;


return new Test(
   description: '`project <Name> queue` mounts the project without starting a server; `startup` composes queue units, schedule ExecReload, Redis After=, and per-project staging',
   skip: function_exists('proc_open') === false,
   test: function () {
      // # 1. In-process guards on ProjectCommand::queue()
      $Command = new ProjectCommand;
      $render = static function (callable $call): string {
         $Host = new Output('php://memory');
         $Terminal = CLI->Terminal;
         $Restore = $Terminal->Output;
         $Terminal->Output = $Host;
         try {
            $call();
         }
         finally {
            $Terminal->Output = $Restore;
         }
         rewind($Host->stream);
         return (string) stream_get_contents($Host->stream);
      };

      $refusedRun = null;
      $outRun = $render(static function () use ($Command, &$refusedRun): void {
         $refusedRun = $Command->queue(['Demo/HTTP_Server_CLI', 'run'], ['dry-run' => true]);
      });

      $refusedList = null;
      $outList = $render(static function () use ($Command, &$refusedList): void {
         $refusedList = $Command->queue(['Demo/HTTP_Server_CLI', 'list'], ['workers' => '2']);
      });

      $helped = null;
      $outHelp = $render(static function () use ($Command, &$helped): void {
         $helped = $Command->queue(['Demo/HTTP_Server_CLI', 'purge'], []);
      });

      yield assert(
         assertion: $refusedRun === false && str_contains($outRun, 'Unknown option')
            && $refusedList === false && str_contains($outList, 'Unknown option')
            && $helped === false && str_contains($outHelp, 'queue'),
         description: 'project queue refuses unknown flags before mount, refuses run-only flags on list, and prints help on invalid action'
      );

      // # 2. Scratch multi-project kit: project <Name> queue run|list + compose/startup + audit/reload/scrub
      $base = Temporaries::reserve('project-queue-startup');
      $activeProcesses = [];
      $fallbackCleanup = [];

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

      $terminate = static function (mixed $Process, array $pipes): void {
         if (is_resource($Process) === false) {
            return;
         }
         $status = proc_get_status($Process);
         if ($status['running'] === true && (int) $status['pid'] > 0) {
            @posix_kill((int) $status['pid'], SIGKILL);
         }
         foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
               @fclose($pipe);
            }
         }
         @proc_close($Process);
      };

      try {
         mkdir("{$base}/storage", 0755, true);
         mkdir("{$base}/projects/Alpha/configs/database", 0755, true);
         mkdir("{$base}/projects/Alpha/configs/cache", 0755, true);
         mkdir("{$base}/projects/Beta", 0755, true);
         mkdir("{$base}/projects/Gamma", 0755, true);
         mkdir("{$base}/projects/Broken", 0755, true);
         mkdir("{$base}/alpha-store", 0755, true);
         mkdir("{$base}/beta-store", 0755, true);
         mkdir("{$base}/alpha-out", 0755, true);

         // ! Kit-root decoy queues.php with invalid driver — mounted projects MUST ignore it
         file_put_contents("{$base}/queues.php", "<?php\nreturn ['driver' => 'kit_root_decoy_driver'];\n");

         file_put_contents("{$base}/projects/Bootgly.projects.php", <<<'PHP'
<?php
return [
   'Alpha'  => ['interfaces' => ['WPI']],
   'Beta'   => ['interfaces' => ['CLI']],
   'Gamma'  => ['interfaces' => ['CLI']],
   'Broken' => ['interfaces' => ['CLI']],
];
PHP);

         foreach (['Alpha', 'Beta', 'Gamma', 'Broken'] as $name) {
            file_put_contents("{$base}/projects/{$name}/{$name}.Project.php", <<<PHP
<?php
use Bootgly\\API\\Projects\\Project;

return new Project(
   boot: static function (): void {
      echo 'BOOT_ENTRY_RAN:{$name};';
   },
   exportable: false,
   name: '{$name}'
);
PHP);
         }

         // Alpha: WPI + schedule.php + queues.php + configs/database + configs/cache
         file_put_contents("{$base}/projects/Alpha/schedule.php", "<?php\nreturn static function (): void {};\n");
         file_put_contents("{$base}/projects/Alpha/queues.php", <<<PHP
<?php
use Bootgly\\ACI\\Queues\\Handler;
use Bootgly\\ACI\\Queues\\Job;

if (class_exists('AlphaQueueMountHandler', false) === false) {
   final class AlphaQueueMountHandler implements Handler
   {
      public function handle (Job \$Job): void
      {
         \$out = (string) (\$Job->payload['out'] ?? '');
         \$marker = (defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->folder : 'none')
            . '|' . Bootgly\\ABI\\Context::\$project;
         file_put_contents("{\$out}/alpha.done", \$marker);
      }
   }
}

return [
   'driver' => 'file',
   'path' => '{$base}/alpha-store',
];
PHP);

         // Beta: CLI-only with ONLY queues.php (no schedule.php)
         file_put_contents("{$base}/projects/Beta/queues.php", <<<PHP
<?php
return [
   'driver' => 'file',
   'path' => '{$base}/beta-store',
];
PHP);

         // Broken: invalid queues.php returning a scalar (must fail loudly, exit non-zero)
         file_put_contents("{$base}/projects/Broken/queues.php", "<?php\nreturn 42;\n");

         // Seed one job in Alpha's store and one in Beta's store
         require_once "{$base}/projects/Alpha/queues.php";
         /** @phpstan-ignore argument.type */
         (new Queues(['driver' => 'file', 'path' => "{$base}/alpha-store"]))->fetch('emails')->enqueue(
            new Job('AlphaQueueMountHandler', ['out' => "{$base}/alpha-out"])
         );
         /** @phpstan-ignore argument.type */
         (new Queues(['driver' => 'file', 'path' => "{$base}/beta-store"]))->fetch('default')->enqueue(
            new Job('AlphaQueueMountHandler', ['out' => "{$base}/alpha-out"])
         );

         $runProbe = static function (string $code, null|string $workBase = null, null|array $envOverride = null) use ($base): array {
            $targetBase = $workBase ?? $base;
            $bootstrap = <<<'PHP'
putenv('COLUMNS=200');
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\QueueCommand, Script: Bootgly\CLI);
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
$Project = new Bootgly\commands\ProjectCommand;
PHP;
            $pipes = [];
            $env = $envOverride !== null ? [...getenv(), ...$envOverride] : null;
            $Process = proc_open(
               [PHP_BINARY, '-r', "{$bootstrap}\n{$code}", $targetBase, BOOTGLY_ROOT_BASE],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes,
               $targetBase,
               $env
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

         // # 2a. `project Alpha queue run emails --stop-when-empty` mounts Alpha, drains emails, skips boot entry
         [$runExit, $runOut] = $runProbe(
            "exit(\$Project->run(['Alpha', 'queue', 'run', 'emails'], ['workers' => '1', 'stop-when-empty' => true, 'sleep' => '0.02']) ? 0 : 1);"
         );
         $betaRemaining = (new Queues(['driver' => 'file', 'path' => "{$base}/beta-store"]))->fetch('default')->count();

         yield assert(
            assertion: $runExit === 0
               && is_file("{$base}/alpha-out/alpha.done") === true
               && file_get_contents("{$base}/alpha-out/alpha.done") === 'Alpha|Alpha'
               && str_contains($runOut, 'BOOT_ENTRY_RAN') === false
               && $betaRemaining === 1,
            description: 'project Alpha queue run mounts Alpha + Context, runs Alpha/queues.php without booting server, and leaves Beta untouched'
         );

         // # 2b. `project Gamma queue list` (no Gamma/queues.php) ignores kit-root decoy queues.php
         [$gammaExit, $gammaOut] = $runProbe(
            "exit(\$Project->run(['Gamma', 'queue', 'list'], []) ? 0 : 1);"
         );
         // # 2c. `project Broken queue run` (invalid queues.php) fails loudly with non-zero exit
         [$brokenExit, $brokenOut, $brokenErr] = $runProbe(
            "exit(\$Project->run(['Broken', 'queue', 'run'], ['stop-when-empty' => true]) ? 0 : 1);"
         );

         yield assert(
            assertion: $gammaExit === 0
               && str_contains($gammaOut, 'No queues found.')
               && $brokenExit !== 0
               && $brokenOut !== ''
               && str_contains($brokenErr, '[queue.boot]')
               && str_contains($brokenErr, 'must return an array or Config'),
            description: 'mounted project ignores kit-root decoy queues.php; invalid project queues.php fails loudly with non-zero exit'
         );

         // # 3. compose() emits server + schedule (with ExecReload) + queue (without ExecReload) + DB & Redis After=
         [$composeExit, $composeOut] = $runProbe(<<<'PHP'
$Compose = new ReflectionMethod(Bootgly\commands\ProjectCommand::class, 'compose');
$AlphaServices = $Compose->invoke($Project, 'Alpha', BOOTGLY_WORKING_DIR . 'projects/Alpha/', 'deploy', false);
$BetaServices = $Compose->invoke($Project, 'Beta', BOOTGLY_WORKING_DIR . 'projects/Beta/', 'deploy', false);
$GammaServices = $Compose->invoke($Project, 'Gamma', BOOTGLY_WORKING_DIR . 'projects/Gamma/', 'deploy', false);

$summary = [
   'alpha' => array_map(static fn (Bootgly\ACI\Process\Service $S): array => [
      'unit' => $S->unit,
      'reload' => $S->reload,
      'after' => $S->after,
      'rendered' => $S->render(),
   ], $AlphaServices),
   'beta' => array_map(static fn (Bootgly\ACI\Process\Service $S): array => [
      'unit' => $S->unit,
      'reload' => $S->reload,
      'after' => $S->after,
      'rendered' => $S->render(),
   ], $BetaServices),
   'gammaCount' => count($GammaServices),
];
echo json_encode($summary);
PHP);
         $summary = json_decode($composeOut, true);
         $alphaUnits = is_array($summary) ? ($summary['alpha'] ?? []) : [];
         $betaUnits = is_array($summary) ? ($summary['beta'] ?? []) : [];

         yield assert(
            assertion: $composeExit === 0
               && count($alphaUnits) === 3
               && $alphaUnits[0]['unit'] === 'bootgly-Alpha.service'
               && $alphaUnits[0]['reload'] === '/bin/kill -USR2 $MAINPID'
               && $alphaUnits[1]['unit'] === 'bootgly-Alpha.schedule.service'
               && $alphaUnits[1]['reload'] === '/bin/kill -USR2 $MAINPID'
               && str_contains($alphaUnits[1]['rendered'], "ExecReload=/bin/kill -USR2 \$MAINPID\n")
               && str_contains($alphaUnits[1]['rendered'], "project Alpha schedule run\n")
               && $alphaUnits[2]['unit'] === 'bootgly-Alpha.queue.service'
               && $alphaUnits[2]['reload'] === ''
               && str_contains($alphaUnits[2]['rendered'], 'ExecReload=') === false
               && str_contains($alphaUnits[2]['rendered'], "project Alpha queue run\n")
               && str_contains($alphaUnits[2]['rendered'], "StartLimitIntervalSec=0\n")
               && str_contains($alphaUnits[2]['rendered'], 'StartLimitBurst=') === false
               && $alphaUnits[0]['after'] === [
                  'postgresql.service', 'mysql.service', 'mysqld.service', 'mariadb.service',
                  'redis.service', 'redis-server.service', 'valkey.service',
               ]
               && count($betaUnits) === 1
               && $betaUnits[0]['unit'] === 'bootgly-Beta.queue.service'
               && $betaUnits[0]['after'] === ['redis.service', 'redis-server.service', 'valkey.service']
               && ($summary['gammaCount'] ?? -1) === 0,
            description: 'compose() generates server + schedule (ExecReload) + queue units with DB & Redis After= and StartLimitIntervalSec=0'
         );

         // # 4. Non-root staging creates distinct per-project directories & Gamma CLI without workers reports both files
         if (Inits::detect() === Inits::Systemd && posix_geteuid() !== 0) {
            [$stageAlphaExit] = $runProbe("exit(\$Project->run(['Alpha', 'startup'], []) ? 0 : 1);");
            [$stageBetaExit] = $runProbe("exit(\$Project->run(['Beta', 'startup'], []) ? 0 : 1);");
            [$stageGammaExit, $stageGammaOut] = $runProbe("exit(\$Project->run(['Gamma', 'startup'], []) ? 0 : 1);");

            $alphaStageDir = "{$base}/storage/projects/Alpha/systemd";
            $betaStageDir = "{$base}/storage/projects/Beta/systemd";
            $projectsMode = fileperms("{$base}/storage/projects") & 0777;
            $alphaMode = fileperms($alphaStageDir) & 0777;
            $betaMode = fileperms($betaStageDir) & 0777;
            $alphaUnitMode = is_file("{$alphaStageDir}/bootgly-Alpha.service")
               ? (fileperms("{$alphaStageDir}/bootgly-Alpha.service") & 0777) : -1;
            $alphaSchedUnitMode = is_file("{$alphaStageDir}/bootgly-Alpha.schedule.service")
               ? (fileperms("{$alphaStageDir}/bootgly-Alpha.schedule.service") & 0777) : -1;
            $alphaQueueUnitMode = is_file("{$alphaStageDir}/bootgly-Alpha.queue.service")
               ? (fileperms("{$alphaStageDir}/bootgly-Alpha.queue.service") & 0777) : -1;
            $betaQueueUnitMode = is_file("{$betaStageDir}/bootgly-Beta.queue.service")
               ? (fileperms("{$betaStageDir}/bootgly-Beta.queue.service") & 0777) : -1;

            yield assert(
               assertion: $stageAlphaExit === 1
                  && $stageBetaExit === 1
                  && $stageGammaExit === 1
                  && $alphaUnitMode === 0600
                  && $alphaSchedUnitMode === 0600
                  && $alphaQueueUnitMode === 0600
                  && $betaQueueUnitMode === 0600
                  && ($projectsMode & 0055) === 0055
                  && $alphaMode === 0700
                  && $betaMode === 0700
                  && str_contains($stageGammaOut, 'schedule.php')
                  && str_contains($stageGammaOut, 'queues.php'),
               description: 'non-root startup stages each project into its own 0700 storage/projects/<scope>/systemd/ with 0600 .service units under traversable projects/ and reports schedule.php or queues.php when absent'
            );
         }

         // # 5. audit() inspects both per-project projects/<encoded>/pids/ and legacy pids/
         [$auditExit, $auditOut] = $runProbe(<<<'PHP'
$encoded = Bootgly\API\Projects::encode('Alpha');
$projectPids = BOOTGLY_STORAGE_DIR . "projects/{$encoded}/pids";
$legacyPids = BOOTGLY_STORAGE_DIR . 'pids';
if (is_dir($projectPids) === false) {
   mkdir($projectPids, 0755, true);
}
if (is_dir($legacyPids) === false) {
   mkdir($legacyPids, 0755, true);
}

// Hold locks on an oversized state in projects/<encoded>/pids and a legacy state in pids/
$Lock1 = fopen("{$projectPids}/{$encoded}.8081.lock", 'c+');
flock($Lock1, LOCK_EX);
file_put_contents("{$projectPids}/{$encoded}.8081.json", str_repeat('x', 70000));

$Lock2 = fopen("{$legacyPids}/{$encoded}.8082.lock", 'c+');
flock($Lock2, LOCK_EX);
file_put_contents("{$legacyPids}/{$encoded}.8082.json", str_repeat('x', 70000));

$Audit = new ReflectionMethod(Bootgly\commands\ProjectCommand::class, 'audit');
$found = $Audit->invoke($Project, 'Alpha');
flock($Lock1, LOCK_UN);
fclose($Lock1);
flock($Lock2, LOCK_UN);
fclose($Lock2);
sort($found);
echo json_encode($found);
PHP);

         yield assert(
            assertion: $auditExit === 0 && $auditOut === '["8081","8082"]',
            description: "audit() discovers held state files across both storage/projects/<scope>/pids/ and legacy storage/pids/ — got: {$auditOut}"
         );

         // # 6. Role-aware reload() and install() conflict separation + QueueCommand SIGUSR2 defense-in-depth
         if (function_exists('pcntl_signal') && function_exists('posix_kill')) {
            $spawnWorker = static function (string $code) use ($base, &$activeProcesses): array {
               $bootstrap = <<<'PHP'
putenv('COLUMNS=200');
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\QueueCommand, Script: Bootgly\CLI);
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
$Project = new Bootgly\commands\ProjectCommand;
PHP;
               $pipes = [];
               $Proc = proc_open(
                  [PHP_BINARY, '-r', "{$bootstrap}\n{$code}", $base, BOOTGLY_ROOT_BASE],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $pipes,
                  $base
               );
               if (is_resource($Proc)) {
                  stream_set_blocking($pipes[1], false);
                  stream_set_blocking($pipes[2], false);
                  $activeProcesses[] = [$Proc, $pipes];
               }
               return [$Proc, $pipes];
            };
            $waitOutput = static function (array $pipes, string &$buf, string $needle, float $timeoutSec = 4.0): bool {
               $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
               while (hrtime(true) < $deadline) {
                  $buf .= (string) fread($pipes[1], 4096);
                  if (str_contains($buf, $needle)) {
                     return true;
                  }
                  usleep(10_000);
               }
               return false;
            };

            $stripAnsi = static fn (string $text): string => (string) preg_replace('/\e\[[0-9;]*m/', '', $text);

            // Start Alpha's queue supervisor (role=queue) and schedule worker (role=schedule)
            [$QueueProc, $qPipes] = $spawnWorker(
               "exit(\$Project->queue(['Alpha', 'run', 'emails'], ['workers' => '1', 'sleep' => '0.05']) ? 0 : 1);"
            );
            $qOut = '';
            $qStarted = is_resource($QueueProc) && $waitOutput($qPipes, $qOut, 'Queue worker started');
            $qPID = is_resource($QueueProc) ? (int) proc_get_status($QueueProc)['pid'] : 0;

            // Check install() conflict while ONLY queue supervisor is running (must NOT flag .schedule.service)
            $queueOnlyConflictOk = true;
            $qStagePlain = '';
            if (Inits::detect() === Inits::Systemd && posix_geteuid() !== 0) {
               [, $qStageOut] = $runProbe("exit(\$Project->run(['Alpha', 'startup'], []) ? 0 : 1);");
               $qStagePlain = $stripAnsi($qStageOut);
               $queueOnlyConflictOk = str_contains($qStagePlain, 'before starting bootgly-Alpha.queue.service')
                  && str_contains($qStagePlain, 'before starting bootgly-Alpha.schedule.service') === false
                  && str_contains($qStagePlain, 'before starting bootgly-Alpha.service') === false;
            }

            // Start Alpha's schedule worker beside the queue supervisor
            [$SchedProc, $sPipes] = $spawnWorker(
               "exit(\$Project->schedule(['Alpha', 'run'], []) ? 0 : 1);"
            );
            $sOut = '';
            $sStarted = is_resource($SchedProc) && $waitOutput($sPipes, $sOut, 'Schedule worker started.');
            $sPID = is_resource($SchedProc) ? (int) proc_get_status($SchedProc)['pid'] : 0;

            // Reload Alpha: must signal ONLY the schedule worker (1 instance), NEVER the queue supervisor
            [$reloadExit, $reloadOut] = $runProbe("exit(\$Project->reload(['Alpha']) ? 0 : 1);");
            $reloadPlain = $stripAnsi($reloadOut);
            $schedReloaded = is_resource($SchedProc) && $waitOutput($sPipes, $sOut, 'Schedule reloaded');
            $queueStillAlive = is_resource($QueueProc) && proc_get_status($QueueProc)['running'] === true;

            // Defense-in-depth: direct SIGUSR2 to queue supervisor must also keep it alive
            if ($qPID > 0) {
               posix_kill($qPID, SIGUSR2);
               usleep(50_000);
            }
            $queueSurvivedDirectUsr2 = is_resource($QueueProc) && proc_get_status($QueueProc)['running'] === true;

            // Stop queue supervisor cleanly and check install() conflict while ONLY schedule worker is running
            if ($qPID > 0 && is_resource($QueueProc)) {
               posix_kill($qPID, SIGTERM);
               stream_set_blocking($qPipes[1], true);
               stream_set_blocking($qPipes[2], true);
               stream_get_contents($qPipes[1]);
               stream_get_contents($qPipes[2]);
               fclose($qPipes[1]);
               fclose($qPipes[2]);
               proc_close($QueueProc);
               $QueueProc = null;
            }

            $schedOnlyConflictOk = true;
            $sStagePlain = '';
            if (Inits::detect() === Inits::Systemd && posix_geteuid() !== 0) {
               [, $sStageOut] = $runProbe("exit(\$Project->run(['Alpha', 'startup'], []) ? 0 : 1);");
               $sStagePlain = $stripAnsi($sStageOut);
               $schedOnlyConflictOk = str_contains($sStagePlain, 'before starting bootgly-Alpha.schedule.service')
                  && str_contains($sStagePlain, 'before starting bootgly-Alpha.queue.service') === false
                  && str_contains($sStagePlain, 'before starting bootgly-Alpha.service') === false;
            }

            // Stop schedule worker cleanly
            if ($sPID > 0 && is_resource($SchedProc)) {
               posix_kill($sPID, SIGTERM);
               stream_set_blocking($sPipes[1], true);
               stream_set_blocking($sPipes[2], true);
               stream_get_contents($sPipes[1]);
               stream_get_contents($sPipes[2]);
               fclose($sPipes[1]);
               fclose($sPipes[2]);
               proc_close($SchedProc);
               $SchedProc = null;
            }
            $activeProcesses = [];

            yield assert(
               assertion: $qStarted === true
                  && $sStarted === true
                  && $reloadExit === 0
                  && str_contains($reloadPlain, '1 instance(s)')
                  && $schedReloaded === true
                  && $queueStillAlive === true
                  && $queueSurvivedDirectUsr2 === true
                  && $queueOnlyConflictOk === true
                  && $schedOnlyConflictOk === true,
               description: "reload() reloads only schedule workers (skipping queue supervisors), QueueCommand ignores SIGUSR2, and install() matches conflicts strictly by role — reload={$reloadPlain}; qStage={$qStagePlain}; sStage={$sStagePlain}"
            );
         }

         // # 7. scrub() cleans per-project PID state under storage/projects/<scope>/pids/ even under sticky 1775 storage/
         $stickyBase = "{$base}/sticky-scrub";
         mkdir("{$stickyBase}/storage", 0755, true);
         chmod("{$stickyBase}/storage", 01775);
         mkdir("{$stickyBase}/projects/Alpha", 0755, true);
         file_put_contents("{$stickyBase}/projects/Bootgly.projects.php", "<?php return ['Alpha' => ['interfaces' => ['CLI']]];");

         [$scrubExit, $scrubOut] = $runProbe(<<<'PHP'
Bootgly\ABI\Context::bind('Alpha');
$State = new Bootgly\ACI\Process\State('Alpha', '99999');
$locked = $State->lock(LOCK_EX | LOCK_NB);
$State->save([
   'master' => 99999,
   'workers' => [99999],
   'type' => 'CLI',
   'role' => 'cli',
   'started' => time(),
   'project' => 'Alpha',
]);
$State->lock(LOCK_UN);
$pidFile = $State->pidFile;

// Simulate unmounted `project Alpha stop` calling scrub()
Bootgly\ABI\Context::reset();
$Scrub = new ReflectionMethod(Bootgly\commands\ProjectCommand::class, 'scrub');
$cleaned = $Scrub->invoke($Project, 'Alpha', '99999', 99999);

// Negative case: scrub() returns false on a symlinked .command file without touching $cmdVictim and leaves the lock free
Bootgly\ABI\Context::bind('Alpha');
$StateFail = new Bootgly\ACI\Process\State('Alpha', '99998');
$failLocked = $StateFail->lock(LOCK_EX | LOCK_NB);
$StateFail->save([
   'master' => 99998,
   'workers' => [99998],
   'type' => 'CLI',
   'role' => 'cli',
   'started' => time(),
   'project' => 'Alpha',
]);
$StateFail->lock(LOCK_UN);
$cmdVictim = BOOTGLY_WORKING_BASE . '/scrub-cmd-victim.txt';
file_put_contents($cmdVictim, 'untouched');
symlink($cmdVictim, $StateFail->commandFile);

Bootgly\ABI\Context::reset();
$failCleaned = $Scrub->invoke($Project, 'Alpha', '99998', 99998);
$probeHandle = fopen($StateFail->pidLockFile, 'c+b');
$relocked = is_resource($probeHandle) && flock($probeHandle, LOCK_EX | LOCK_NB);
if (is_resource($probeHandle)) {
   flock($probeHandle, LOCK_UN);
   fclose($probeHandle);
}

echo json_encode([
   'locked' => $locked,
   'cleaned' => $cleaned,
   'pidFile' => $pidFile,
   'contents' => is_file($pidFile) ? file_get_contents($pidFile) : null,
   'legacyExists' => is_dir(BOOTGLY_STORAGE_DIR . 'pids'),
   'failLocked' => $failLocked,
   'failCleaned' => $failCleaned,
   'relocked' => $relocked,
   'cmdVictimIntact' => file_get_contents($cmdVictim) === 'untouched',
]);
PHP, $stickyBase);
         $scrubData = json_decode($scrubOut, true);

         yield assert(
            assertion: $scrubExit === 0
               && is_array($scrubData)
               && ($scrubData['locked'] ?? false) === true
               && ($scrubData['cleaned'] ?? false) === true
               && str_contains((string) ($scrubData['pidFile'] ?? ''), 'projects/Alpha/pids/Alpha.99999.json')
               && ($scrubData['contents'] ?? null) === ''
               && ($scrubData['legacyExists'] ?? true) === false
               && ($scrubData['failLocked'] ?? false) === true
               && ($scrubData['failCleaned'] ?? true) === false
               && ($scrubData['relocked'] ?? false) === true
               && ($scrubData['cmdVictimIntact'] ?? false) === true,
            description: "scrub() cleans per-project PID state under storage/projects/<scope>/pids/ even under sticky 1775 storage/, and returns false on a symlinked .command file without touching the target while leaving the lock free — got: {$scrubOut}"
         );

         // # 8. Non-root install() rejects non-sticky 0775 storage/ ancestor and falls back to verified 0700 /tmp/bootgly-<euid>/systemd-<hash>/
         if (Inits::detect() === Inits::Systemd && posix_geteuid() !== 0) {
            $untrustedBase = "{$base}/untrusted-kit";
            mkdir("{$untrustedBase}/storage", 0755, true);
            chmod("{$untrustedBase}/storage", 0775);
            mkdir("{$untrustedBase}/projects/Beta", 0755, true);
            file_put_contents("{$untrustedBase}/projects/Bootgly.projects.php", "<?php return ['Beta' => ['interfaces' => ['CLI']]];");
            file_put_contents("{$untrustedBase}/projects/Beta/Beta.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(boot: static function (): void {}, exportable: false, name: 'Beta');
PHP);
            file_put_contents("{$untrustedBase}/projects/Beta/queues.php", "<?php return ['driver' => 'file'];\n");

            $euid = posix_geteuid();
            $tempRoot = rtrim(sys_get_temp_dir(), '/');
            $digest = substr(hash('sha256', "{$untrustedBase}/storage/\0Beta"), 0, 16);
            $expectedFallback = "{$tempRoot}/bootgly-{$euid}/systemd-{$digest}";
            $fallbackCleanup[] = $expectedFallback;

            [$fbExit, $fbOut] = $runProbe("exit(\$Project->run(['Beta', 'startup'], []) ? 0 : 1);", $untrustedBase);
            $fallbackUnit = "{$expectedFallback}/bootgly-Beta.queue.service";
            $primaryUnit = "{$untrustedBase}/storage/projects/Beta/systemd/bootgly-Beta.queue.service";
            $userTempMode = is_dir(dirname($expectedFallback)) ? (fileperms(dirname($expectedFallback)) & 0777) : -1;
            $fallbackMode = is_dir($expectedFallback) ? (fileperms($expectedFallback) & 0777) : -1;
            $fallbackUnitMode = is_file($fallbackUnit) ? (fileperms($fallbackUnit) & 0777) : -1;

            // # 8b. Explicit symlinked systemd/ leaf fails outright WITHOUT falling back to /tmp
            $symLeafBase = "{$base}/sym-leaf-kit";
            $symLeafTarget = "{$base}/sym-leaf-target";
            mkdir("{$symLeafBase}/storage/projects/Beta", 0700, true);
            mkdir($symLeafTarget, 0700, true);
            symlink($symLeafTarget, "{$symLeafBase}/storage/projects/Beta/systemd");
            mkdir("{$symLeafBase}/projects/Beta", 0755, true);
            file_put_contents("{$symLeafBase}/projects/Bootgly.projects.php", "<?php return ['Beta' => ['interfaces' => ['CLI']]];");
            file_put_contents("{$symLeafBase}/projects/Beta/Beta.Project.php", "<?php\nuse Bootgly\\API\\Projects\\Project;\nreturn new Project(boot: static function (): void {}, exportable: false, name: 'Beta');\n");
            file_put_contents("{$symLeafBase}/projects/Beta/queues.php", "<?php return ['driver' => 'file'];\n");

            $symDigest = substr(hash('sha256', "{$symLeafBase}/storage/\0Beta"), 0, 16);
            $symFallback = "{$tempRoot}/bootgly-{$euid}/systemd-{$symDigest}";
            $fallbackCleanup[] = $symFallback;
            [$symLeafExit, $symLeafOut] = $runProbe("exit(\$Project->run(['Beta', 'startup'], []) ? 0 : 1);", $symLeafBase);

            // # 8c. Pre-existing 0755 systemd/ leaf fails outright WITHOUT falling back to /tmp
            $openLeafBase = "{$base}/open-leaf-kit";
            mkdir("{$openLeafBase}/storage/projects/Beta/systemd", 0755, true);
            chmod("{$openLeafBase}/storage/projects/Beta", 0700);
            chmod("{$openLeafBase}/storage/projects/Beta/systemd", 0755);
            mkdir("{$openLeafBase}/projects/Beta", 0755, true);
            file_put_contents("{$openLeafBase}/projects/Bootgly.projects.php", "<?php return ['Beta' => ['interfaces' => ['CLI']]];");
            file_put_contents("{$openLeafBase}/projects/Beta/Beta.Project.php", "<?php\nuse Bootgly\\API\\Projects\\Project;\nreturn new Project(boot: static function (): void {}, exportable: false, name: 'Beta');\n");
            file_put_contents("{$openLeafBase}/projects/Beta/queues.php", "<?php return ['driver' => 'file'];\n");

            $openDigest = substr(hash('sha256', "{$openLeafBase}/storage/\0Beta"), 0, 16);
            $openFallback = "{$tempRoot}/bootgly-{$euid}/systemd-{$openDigest}";
            $fallbackCleanup[] = $openFallback;
            [$openLeafExit, $openLeafOut] = $runProbe("exit(\$Project->run(['Beta', 'startup'], []) ? 0 : 1);", $openLeafBase);

            // # 8d. Untrusted/symlinked TMPDIR falls through to /tmp/bootgly-<euid>/systemd-<hash>/
            $badTmpTarget = "{$base}/bad-tmp-target";
            $badTmpLink = "{$base}/bad-tmp-link";
            mkdir($badTmpTarget, 0755, true);
            symlink($badTmpTarget, $badTmpLink);
            $tmpFallback = "/tmp/bootgly-{$euid}/systemd-{$digest}";
            $fallbackCleanup[] = $tmpFallback;
            $removeTree($tmpFallback);
            clearstatcache(true, $tmpFallback);
            $tmpFallbackCleared = is_dir($tmpFallback) === false;
            [$tmpFbExit, $tmpFbOut] = $runProbe(
               "exit(\$Project->run(['Beta', 'startup'], []) ? 0 : 1);",
               $untrustedBase,
               ['TMPDIR' => $badTmpLink]
            );
            $tmpFallbackUnit = "{$tmpFallback}/bootgly-Beta.queue.service";
            $tmpFallbackUnitMode = is_file($tmpFallbackUnit) ? (fileperms($tmpFallbackUnit) & 0777) : -1;
            $badTmpEmpty = array_values(array_diff((array) @scandir($badTmpTarget), ['.', '..'])) === [];

            yield assert(
               assertion: $fbExit === 1
                  && is_file($primaryUnit) === false
                  && is_file($fallbackUnit) === true
                  && $userTempMode === 0700
                  && $fallbackMode === 0700
                  && $fallbackUnitMode === 0600
                  && str_contains($fbOut, $fallbackUnit)
                  && $symLeafExit === 1
                  && str_contains($symLeafOut, 'Refusing to stage')
                  && is_file("{$symLeafTarget}/bootgly-Beta.queue.service") === false
                  && is_dir($symFallback) === false
                  && $openLeafExit === 1
                  && str_contains($openLeafOut, 'Refusing to stage')
                  && is_file("{$openLeafBase}/storage/projects/Beta/systemd/bootgly-Beta.queue.service") === false
                  && is_dir($openFallback) === false
                  && $tmpFallbackCleared === true
                  && $tmpFbExit === 1
                  && is_file($tmpFallbackUnit) === true
                  && $tmpFallbackUnitMode === 0600
                  && str_contains($tmpFbOut, $tmpFallbackUnit)
                  && $badTmpEmpty === true,
               description: "non-root startup falls back to 0700/0600 /tmp staging on 0775 storage (skipping symlinked TMPDIR) while refusing explicit symlink and 0755 systemd/ leaf without falling back — fb={$fbOut}; sym={$symLeafOut}; open={$openLeafOut}; tmpFb={$tmpFbOut}"
            );
         }
      }
      finally {
         foreach ($activeProcesses as [$Proc, $procPipes]) {
            $terminate($Proc, $procPipes);
         }
         foreach ($fallbackCleanup as $fallbackDir) {
            $removeTree($fallbackDir);
            @rmdir(dirname($fallbackDir));
         }
         $removeTree($base);
      }
   }
);
