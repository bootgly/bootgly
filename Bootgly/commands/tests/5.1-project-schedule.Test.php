<?php

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function assert;
use function escapeshellarg;
use function fclose;
use function file_put_contents;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function mkdir;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function rewind;
use function rmdir;
use function scandir;
use function shell_exec;
use function str_contains;
use function stream_get_contents;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function uniqid;
use function unlink;

use const Bootgly\CLI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\CLI\Terminal\Output;


return new Test(
   description: '`project <Name> schedule` mounts the project and drives the schedule command — no server started',
   test: function () {
      // # Guards run in-process (they never reach the mount)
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

      $refused = null;
      $output = $render(static function () use ($Command, &$refused): void {
         $refused = $Command->schedule(['Demo/HTTP_Server_CLI', 'run'], ['dry-run' => true]);
      });
      yield assert(
         assertion: $refused === false && str_contains($output, 'Unknown option'),
         description: 'an option outside the schedule set is refused with the admit() alert'
      );

      $helped = null;
      $output = $render(static function () use ($Command, &$helped): void {
         $helped = $Command->schedule(['Demo/HTTP_Server_CLI', 'purge'], []);
      });
      yield assert(
         assertion: $helped === false && str_contains($output, 'schedule'),
         description: 'a missing name or unknown action falls back to the schedule help'
      );

      $listWaitRefused = null;
      $output = $render(static function () use ($Command, &$listWaitRefused): void {
         $listWaitRefused = $Command->schedule(['Demo/HTTP_Server_CLI', 'list'], ['wait' => 'auto']);
      });
      yield assert(
         assertion: $listWaitRefused === false && str_contains($output, 'Unknown option'),
         description: '--wait is refused on schedule list (accepted only on schedule run)'
      );

      $badWait = null;
      $output = $render(static function () use ($Command, &$badWait): void {
         $badWait = $Command->schedule(['Demo/HTTP_Server_CLI', 'run'], ['wait' => 'not-a-target']);
      });
      yield assert(
         assertion: $badWait === false && str_contains($output, 'Invalid'),
         description: 'invalid --wait target is refused on schedule run before mounting'
      );

      // # The real flow (mount + list) — BOOTGLY_PROJECT is once-per-process,
      //   so it runs in a child over a scratch working base
      $base = sys_get_temp_dir() . '/bootgly-schedule-' . uniqid();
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
         mkdir("{$base}/projects/Sched", 0o775, true);
         mkdir("{$base}/storage", 0o755, true);

         file_put_contents(
            "{$base}/projects/Bootgly.projects.php",
            "<?php return ['Sched' => ['interfaces' => ['CLI']]];"
         );
         file_put_contents("{$base}/projects/Sched/Sched.Project.php", <<<'PROJECT'
         <?php

         use Bootgly\API\Projects\Project;

         return new Project(
            boot: static function (): void {
               echo 'entry-ran;';
            },
            exportable: false,
            name: 'Sched'
         );
         PROJECT);
         file_put_contents("{$base}/projects/Sched/schedule.php", <<<'SCHEDULE'
         <?php

         use Bootgly\ACI\Schedule;

         return static function (Schedule $Schedule): void {
            $Schedule->add('sched.probe', static function (): void {})->repeat('*/5 * * * *');
            $Schedule->add('sched.sub', static function (): void {})->repeat('*/10 * * * * *');
         };
         SCHEDULE);

         $environment = 'BOOTGLY_SCHEDULE_ROOT=' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' BOOTGLY_SCHEDULE_BASE=' . escapeshellarg($base);
         $fixture = escapeshellarg(__DIR__ . '/fixtures/schedule_probe.php');
         $output = (string) shell_exec("{$environment} " . escapeshellarg(PHP_BINARY) . " {$fixture} 2>/dev/null");

         yield assert(
            assertion: str_contains($output, 'sched.probe')
               && str_contains($output, '*/5 * * * *')
               && preg_match('/sched\.probe(?:\e\[[0-9;]*m)*\s+\*\/5 \* \* \* \*\s+(?:\e\[[0-9;]*m)*next:\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?!:\d{2})/', $output) === 1
               && str_contains($output, 'sched.sub')
               && str_contains($output, '*/10 * * * * *')
               && preg_match('/sched\.sub(?:\e\[[0-9;]*m)*\s+\*\/10 \* \* \* \* \*\s+(?:\e\[[0-9;]*m)*next:\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $output) === 1,
            description: 'schedule list formats 5-field next as Y-m-d H:i and 6-field next as Y-m-d H:i:s — got: ' . trim($output)
         );

         yield assert(
            assertion: str_contains($output, 'mounted:Sched;') && str_contains($output, 'entry-ran;') === false,
            description: 'the project is mounted (constant defined) and its boot entry never runs'
         );

         yield assert(
            assertion: str_contains($output, 'stamp:;')
               && is_dir("{$base}/storage/projects/Sched/schedule") === false,
            description: '`schedule list` mounts the project without claiming an instance or creating schedule/ state dir'
         );

         yield assert(
            assertion: str_contains($output, 'enrolled:pid;'),
            description: 'enroll() (the `run` branch) stamps the worker PID as the record instance after the mount'
         );

         // # A from-scratch create scaffolds schedule.php (tokens filled, zero jobs → hint)
         $output = (string) shell_exec(
            "{$environment} BOOTGLY_SCHEDULE_CREATE=1 " . escapeshellarg(PHP_BINARY) . " {$fixture} 2>/dev/null"
         );

         yield assert(
            assertion: str_contains($output, 'scaffold:yes;') && str_contains($output, 'token:filled;'),
            description: 'projects create materializes a schedule.php with its run instructions — got: '
               . trim($output)
         );

         yield assert(
            assertion: str_contains($output, 'No jobs registered'),
            description: 'the scaffolded (all-commented) schedule lists a hint instead of silence'
         );

         // # `project Sched schedule run --wait=127.0.0.1:<port> --wait-timeout=0` invokes wait() before mounting
         $closedPort = 0;
         $Probe = @stream_socket_server('tcp://127.0.0.1:0', $probeErr, $probeErrStr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         if (is_resource($Probe)) {
            $name = (string) stream_socket_get_name($Probe, false);
            $pos = strrpos($name, ':');
            $closedPort = $pos !== false ? (int) substr($name, $pos + 1) : 0;
            fclose($Probe);
         }
         $waitScript = <<<'PHP'
putenv('COLUMNS=200');
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
exit((new Bootgly\commands\ProjectCommand)->schedule(['Sched', 'run'], ['wait' => "127.0.0.1:{$argv[3]}", 'wait-timeout' => '0']) ? 0 : 1);
PHP;
         $waitPipes = [];
         $WaitProcess = $closedPort > 0
            ? proc_open(
               [PHP_BINARY, '-r', $waitScript, $base, BOOTGLY_ROOT_BASE, (string) $closedPort],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $waitPipes,
               $base
            )
            : false;
         $waitExit = -1;
         $waitOut = '';
         if (is_resource($WaitProcess)) {
            $waitOut = (string) stream_get_contents($waitPipes[1]);
            fclose($waitPipes[1]);
            fclose($waitPipes[2]);
            $waitExit = proc_close($WaitProcess);
         }

         $waitPlain = (string) preg_replace('/\e\[[0-9;]*m/', '', $waitOut);

         if ($closedPort === 0) {
            yield (new Assertion(description: 'could not allocate ephemeral IPv4 port for project schedule --wait probe'))->skip();
         }
         else {
            yield assert(
               assertion: $waitExit !== 0
                  && str_contains($waitPlain, "Waiting for dependencies: 127.0.0.1:{$closedPort}")
                  && str_contains($waitPlain, 'Timed out after 0s'),
               description: "project schedule run executes wait() and refuses on wait timeout — out={$waitOut}"
            );
         }
      }
      finally {
         $removeTree($base);
      }
   }
);
