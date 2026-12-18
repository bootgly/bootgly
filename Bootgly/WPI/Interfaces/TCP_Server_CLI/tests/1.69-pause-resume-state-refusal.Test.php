<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A TCP master outlives a refused process-state save during `pause()` and
 * `resume()` (`SIGTSTP` / `SIGCONT` in Interactive mode): with `pids/`
 * read-only and the state file read-only (`check()` returns true, `save()`
 * throws `RuntimeException`), both transitions keep the master alive, report
 * the refusal once per outage, and let `heed()` persist the new status once
 * the directory is writable again.
 */
return new Test(
   description: 'Supervision: pause() and resume() survive a refused state save and retry through heed()',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || function_exists('posix_geteuid') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('REFUSAL_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;

$Server = new TCP_Server_CLI(Modes::Interactive);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('REFUSAL_PORT'),
   workers: 1,
));
$Server->on(Events::DataReceive, static fn ($input): string => (string) getmypid());
$Server->start();
PHP;

      // @ Reserve a free loopback port and create an isolated storage root
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }

      $storage = (string) realpath(Temporaries::reserve('tcp-pause-resume-refusal'));
      chmod($storage, 0755);
      $pids = "{$storage}/pids";
      mkdir($pids, 0755, true);
      chmod($pids, 0755);

      $Environment = (array) getenv();
      $Environment['BOOTGLY_STORAGE_DIR'] = $storage;
      $Environment['REFUSAL_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['REFUSAL_PORT'] = (string) $port;

      $Process = proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment,
      );
      $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
      stream_set_blocking($Pipes[1], false);
      stream_set_blocking($Pipes[2], false);
      $output = '';
      $Read = static function () use ($Pipes, &$output): string {
         $output .= (string) stream_get_contents($Pipes[1]) . (string) stream_get_contents($Pipes[2]);

         return $output;
      };
      $ExpectCount = static function (string $needle, int $target, float $seconds) use ($Read): bool {
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         do {
            if (substr_count($Read(), $needle) >= $target) {
               return true;
            }
            usleep(20_000);
         } while (hrtime(true) < $deadline);

         return false;
      };
      $Settle = static function (float $seconds) use ($Read): void {
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $Read();
            usleep(50_000);
         }
         $Read();
      };
      $Ask = static function (float $seconds = 4.0) use ($port): int {
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
            if ($remaining <= 0.0) {
               break;
            }
            $timeout = max(0.05, min(1.0, $remaining));
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, $timeout);
            if ($Client === false) {
               usleep(20_000);
               continue;
            }
            $whole = (int) floor($timeout);
            $micro = (int) round(($timeout - $whole) * 1_000_000);
            stream_set_timeout($Client, $whole, $micro);
            @fwrite($Client, 'pid');
            $PID = (int) @fread($Client, 64);
            fclose($Client);
            if ($PID > 0) {
               return $PID;
            }
            usleep(20_000);
         }

         return 0;
      };
      $pidFile = "{$pids}/TCP_Server_CLI.{$port}.json";
      $StateStatus = static function () use ($pidFile): null|string {
         $JSON = @file_get_contents($pidFile);
         $Data = is_string($JSON) ? json_decode($JSON, true) : null;

         return is_array($Data) && is_string($Data['status'] ?? null) ? $Data['status'] : null;
      };

      $Observed = [];
      $Status = [];
      $clean = false;
      try {
         $up = $ExpectCount('Entering in Interactive mode', 1, 8.0);
         $before = $up ? $Ask() : 0;

         $pauseReported = false;
         $pauseAlive = false;
         $pauseOnce = false;
         $pauseResaved = false;
         $pausedState = null;
         $pausedSilent = false;
         $resumeReported = false;
         $resumeAlive = false;
         $resumeOnce = false;
         $resumeResaved = false;
         $resumedState = null;
         $after = 0;

         if ($up && is_file($pidFile)) {
            // # 1. Pause while state is readable (check() === true) but unwritable
            chmod($pidFile, 0444);
            chmod($pids, 0555);
            if ($master > 0) {
               posix_kill($master, SIGTSTP);
            }
            $pauseReported = $ExpectCount('The process state could not be saved', 1, 4.0);
            $pauseAlive = is_resource($Process) && (proc_get_status($Process)['running'] ?? false) === true;
            // @ Hold refusal across at least one extra supervision turn (~600 ms)
            $Settle(0.6);
            $pauseOnce = $pauseReported && substr_count($Read(), 'The process state could not be saved') === 1;

            // @ Restore permissions: heed() retries and writes Paused
            chmod($pids, 0755);
            chmod($pidFile, 0644);
            $pauseResaved = $ExpectCount('The process state is saved again', 1, 4.0);
            $pausedState = $StateStatus();
            $pausedSilent = $pauseResaved && $Ask(0.3) === 0;

            // # 2. Resume while state is readable (check() === true) but unwritable
            chmod($pidFile, 0444);
            chmod($pids, 0555);
            if ($master > 0) {
               posix_kill($master, SIGCONT);
            }
            $resumeReported = $ExpectCount('The process state could not be saved', 2, 4.0);
            $resumeAlive = is_resource($Process) && (proc_get_status($Process)['running'] ?? false) === true;
            // @ Hold refusal across at least one extra supervision turn (~600 ms)
            $Settle(0.6);
            $resumeOnce = $resumeReported && substr_count($Read(), 'The process state could not be saved') === 2;

            // @ Restore permissions: heed() retries and writes Running
            chmod($pids, 0755);
            chmod($pidFile, 0644);
            $resumeResaved = $ExpectCount('The process state is saved again', 2, 4.0);
            $resumedState = $StateStatus();
            $after = $resumeResaved ? $Ask() : 0;
         }

         $Status = is_resource($Process) ? proc_get_status($Process) : [];
         $Observed = [
            'server up and serves' => $up && $before > 0,
            'pause refusal reported once, master alive' => $pauseReported && $pauseAlive && $pauseOnce,
            'pause resaved as Paused' => $pauseResaved && $pausedState === 'Paused',
            'paused server does not answer' => $pausedSilent,
            'resume refusal reported once, master alive' => $resumeReported && $resumeAlive && $resumeOnce,
            'resume resaved as Running' => $resumeResaved && $resumedState === 'Running',
            'same worker serves after resume' => $after > 0 && $after === $before,
            'master alive at end' => ($Status['running'] ?? false) === true,
         ];
      }
      finally {
         @chmod($pids, 0755);
         @chmod($pidFile, 0644);
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         $Read();
         foreach ($Pipes as $Pipe) {
            @fclose($Pipe);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 1_000_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         $clean = $master > 0 && posix_kill(-$master, 0) === false;
         $Remove = static function (string $path) use (&$Remove): void {
            if (is_link($path) || is_dir($path) === false) {
               @unlink($path);

               return;
            }
            @chmod($path, 0700);
            foreach (scandir($path) ?: [] as $entry) {
               if ($entry !== '.' && $entry !== '..') {
                  $Remove("{$path}/{$entry}");
               }
            }
            @rmdir($path);
         };
         $Remove($storage);
      }
      $Observed['exact refusal and recovery counts'] = substr_count($output, 'The process state could not be saved') === 2
         && substr_count($output, 'The process state is saved again') === 2;
      $Observed['no crashes or uncaught exceptions'] = substr_count($output, 'crashed, reforking') === 0
         && str_contains($output, 'Uncaught') === false;
      $Observed['group clean'] = $clean;

      $evidence = json_encode([
         'master' => $master,
         'status' => array_intersect_key($Status, ['running' => 0, 'signaled' => 0, 'termsig' => 0, 'exitcode' => 0]),
         'output' => $output,
      ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

      yield new Assertion(
         description: 'pause() and resume() outlive refused state saves and heed() persists the status on retry',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Observed, Op::Identical, [
            'server up and serves' => true,
            'pause refusal reported once, master alive' => true,
            'pause resaved as Paused' => true,
            'paused server does not answer' => true,
            'resume refusal reported once, master alive' => true,
            'resume resaved as Running' => true,
            'same worker serves after resume' => true,
            'master alive at end' => true,
            'exact refusal and recovery counts' => true,
            'no crashes or uncaught exceptions' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
