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
use const SIGTERM;
use function assert;
use function chmod;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function getmypid;
use function is_file;
use function is_resource;
use function mkdir;
use function posix_geteuid;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function realpath;
use function str_contains;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function time;
use function unlink;
use function usleep;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\commands\ProjectCommand;


return new Test(
   description: 'Commands: seed/migrate lock errors emit full path on STDERR, seed --dry-run reports honestly, and schedule work logs job failures',
   test: function () {
      $base = (string) realpath(Temporaries::reserve('cmd-sql-dryrun-schedule'));
      $kit = "{$base}/kit";
      $sqlite = "{$base}/app.sqlite";
      $marker = "{$base}/seeded.marker";
      $runner = "{$base}/run.php";
      $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

      mkdir("{$kit}/projects/App/configs/database", 0755, true);
      mkdir("{$kit}/projects/App/database/migrations", 0755, true);
      mkdir("{$kit}/projects/App/database/seeders", 0755, true);
      mkdir("{$kit}/projects/App/storage", 0700, true);
      file_put_contents($sqlite, '');

      file_put_contents("{$kit}/projects/Bootgly.projects.php", <<<'PHP'
<?php
return ['App' => ['interfaces' => ['CLI']]];
PHP);

      file_put_contents("{$kit}/projects/App/App.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(boot: static function (): void {}, exportable: false, name: 'App');
PHP);

      file_put_contents("{$kit}/projects/App/configs/database/database.Config.php", <<<PHP
<?php
use Bootgly\\API\\Environment\\Configs\\Config;
return new Config(scope: 'database')
   ->Default->bind(key: '', default: 'sqlite')
   ->Connections->SQLite->Driver->bind(key: '', default: 'sqlite')
   ->Database->bind(key: '', default: '{$sqlite}')
   ->Pool->Min->bind(key: '', default: 0)->Max->bind(key: '', default: 1);
PHP);

      file_put_contents("{$kit}/projects/App/database/seeders/demo.seed.php", <<<PHP
<?php
use Bootgly\ADI\Databases\SQL\Seed\Seeder;
return new Seeder(static function () {
   file_put_contents('{$marker}', '1');
   return null;
});
PHP);

      file_put_contents("{$kit}/projects/App/schedule.php", <<<'PHP'
<?php
use Bootgly\ACI\Schedule;
use Bootgly\ACI\Schedule\Frequencies;
return static function (Schedule $Schedule): void {
   $Schedule->add("failing\x1b[31m-https://u:secret@example.test/", static function (): void {
      throw new RuntimeException('boom failure');
   })->repeat(Frequencies::Secondly);
   $Schedule->add('locked-job', static function (): void {
   })->repeat(Frequencies::Secondly)->lock();
};
PHP);

      file_put_contents($runner, <<<'PHP'
<?php
$tree = $argv[1];
$kit = $argv[2];
define('BOOTGLY_WORKING_BASE', rtrim($kit, '/'));
define('BOOTGLY_WORKING_DIR', rtrim($kit, '/') . '/');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($tree, '/') . '/autoboot.php';

Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ProjectCommand, Script: Bootgly\CLI);
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
$Command = new Bootgly\commands\ProjectCommand;
$args = array_slice($argv, 3);
$opts = [];
$pos = [];
foreach ($args as $arg) {
   if (str_starts_with($arg, '--')) {
      $opts[substr($arg, 2)] = true;
   }
   else {
      $pos[] = $arg;
   }
}
exit($Command->run($pos, $opts) ? 0 : 1);
PHP);

      $exec = static function (array $args) use ($runner, $kit): array {
         $env = getenv();
         unset($env['BOOTGLY_STORAGE_DIR']);
         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, $runner, BOOTGLY_ROOT_BASE, $kit, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kit,
            $env
         );
         if (is_resource($Process) === false) {
            return ['code' => -1, 'out' => '', 'err' => ''];
         }
         $out = (string) stream_get_contents($pipes[1]);
         $err = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $code = proc_close($Process);

         return ['code' => $code, 'out' => $out, 'err' => $err];
      };

      try {
         // # 1. Item 34: seed run --dry-run runs closure and reports honestly (never "nothing was executed")
         $dry = $exec(['App', 'seed', 'run', '--dry-run']);
         $helpOption = (new ProjectCommand)->options;
         $dryRunDesc = '';
         foreach ($helpOption as $desc => $flags) {
            if ($flags === ['--dry-run']) {
               $dryRunDesc = (string) $desc;
               break;
            }
         }
         yield assert(
            assertion: $dry['code'] === 0
               && is_file($marker) === true
               && str_contains($dry['out'], 'Dry run only; seeder closures ran, returned SQL was not executed.')
               && str_contains($dry['out'], 'nothing was executed') === false
               && $dryRunDesc === 'Preview returned SQL without executing it (seed)',
            description: "seed run --dry-run and option description report closure execution honestly: dry={$dry['out']} opt={$dryRunDesc}"
         );
         @unlink($marker);

         // # 2. Item 12 CLI: live PID lock reports active lock; unwritable lock dir emits full path on STDERR
         $seedLockDir = "{$kit}/projects/App/storage/locks/seeders";
         $migLockDir = "{$kit}/projects/App/storage/locks/migrations";
         mkdir($seedLockDir, 0700, true);
         mkdir($migLockDir, 0700, true);
         $pid = (int) getmypid();
         $now = time();
         file_put_contents("{$seedLockDir}/App.lock", "pid={$pid}\ntime={$now}\n");
         $activeSeed = $exec(['App', 'seed', 'run']);
         @unlink("{$seedLockDir}/App.lock");
         yield assert(
            assertion: $activeSeed['code'] === 1
               && str_contains($activeSeed['out'], 'Seeder lock is already active.')
               && str_contains($activeSeed['err'], '[project.seed] Seeder lock is already active.'),
            description: "Live seed lock reports active lock: out={$activeSeed['out']} err={$activeSeed['err']}"
         );

         if ($isRoot === false) {
            remove_recursively("{$kit}/projects/App/storage/locks");
            chmod("{$kit}/projects/App/storage", 0500);
            $roSeed = $exec(['App', 'seed', 'run']);
            $roMig = $exec(['App', 'migrate', 'up']);
            chmod("{$kit}/projects/App/storage", 0700);
            yield assert(
               assertion: $roSeed['code'] === 1
                  && str_contains($roSeed['err'], '[project.seed] Could not create SQL lock directory')
                  && str_contains($roSeed['err'], "{$kit}/projects/App/storage/locks/seeders")
                  && str_contains($roSeed['err'], 'already active') === false
                  && $roMig['code'] === 1
                  && str_contains($roMig['err'], '[project.migrate] Could not create SQL lock directory')
                  && str_contains($roMig['err'], "{$kit}/projects/App/storage/locks/migrations")
                  && str_contains($roMig['err'], 'already active') === false,
               description: "Unwritable storage emits full uncropped path on STDERR for seed and migrate: seed={$roSeed['err']} mig={$roMig['err']}"
            );
         }

         // # 3. Item 13: schedule run logs failing jobs AND lock failures on STDERR via Events::Failed
         // ! Plant a directory where `locked-job.lock` belongs so opening the lock fails
         mkdir("{$kit}/projects/App/storage/schedule/locked-job.lock", 0700, true);
         $env = getenv();
         unset($env['BOOTGLY_STORAGE_DIR']);
         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, $runner, BOOTGLY_ROOT_BASE, $kit, 'App', 'schedule', 'run'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $kit,
            $env
         );
         $schedErr = '';
         if (is_resource($Process)) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = time() + 5;
            while (
               time() < $deadline
               && (
                  str_contains($schedErr, 'boom failure') === false
                  || str_contains($schedErr, '[schedule.job locked-job]') === false
               )
            ) {
               $read = [$pipes[2]];
               $write = null;
               $except = null;
               if (@stream_select($read, $write, $except, 0, 200_000) > 0) {
                  $chunk = (string) stream_get_contents($pipes[2]);
                  if ($chunk !== '') {
                     $schedErr .= $chunk;
                  }
               }
               else {
                  usleep(50_000);
               }
            }
            proc_terminate($Process, SIGTERM);
            usleep(100_000);
            $schedErr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($Process);
         }
         yield assert(
            assertion: str_contains($schedErr, '[schedule.job ')
               && str_contains($schedErr, 'boom failure')
               && str_contains($schedErr, "\x1b[31m") === false
               && str_contains($schedErr, 'secret') === false
               && str_contains($schedErr, '[schedule.job locked-job]'),
            description: "Schedule worker reports job throws (redacted/escaped) and lock failures to STDERR: {$schedErr}"
         );
      }
      finally {
         @chmod("{$kit}/projects/App/storage", 0700);
         remove_recursively($base);
      }
   }
);
