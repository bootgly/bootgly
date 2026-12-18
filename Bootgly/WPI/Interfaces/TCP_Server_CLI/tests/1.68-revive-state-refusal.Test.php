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


/**
 * A master outlives a process-state save that fails with an I/O error —
 * live, on a one-worker Foreground TCP server whose state file is a
 * directory while the master reforks a crashed worker: the save's
 * `rename()` fails, and its warning reaches the master as an
 * `ErrorException` (the process error handler turns every warning into
 * one), not as the save's own `RuntimeException`. The master reports the
 * save it could not make, the refork serves, and a later turn saves the
 * state with the refork in it.
 */
return new Test(
   description: 'Supervision: a master outlives a process-state save that fails with an I/O error, and saves it later',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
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

final class StateRefusalProbe extends TCP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }

   // # While the flag file exists, each refork finds a directory where the
   //   state file was: the save writes its temporary file, then its
   //   `rename()` over the state fails. The file is back after the turn
   protected function revive (): void
   {
      clearstatcache();
      $refuse = is_file((string) getenv('REFUSAL_FLAG'));
      $file = $this->Process->State->pidFile;
      $aside = "{$file}.aside";
      $swapped = $refuse && is_file($file) && rename($file, $aside) && mkdir($file);
      try {
         parent::revive();
      }
      finally {
         if ($swapped) {
            rmdir($file);
            rename($aside, $file);
         }
      }
   }
}

$Server = new StateRefusalProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('REFUSAL_PORT'),
   workers: 1,
));
$Server->on(Events::DataReceive, static fn ($input): string => (string) getmypid());
$Server->start();
PHP;

      // @ Reserve a free loopback port.
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }
      $flag = BOOTGLY_STORAGE_DIR . "revive-state-refusal-{$port}.flag";
      @unlink($flag);

      $Environment = (array) getenv();
      $Environment['REFUSAL_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['REFUSAL_PORT'] = (string) $port;
      $Environment['REFUSAL_FLAG'] = $flag;
      $Process = proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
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
      /** One connection; the answering worker PID or 0. */
      $Ask = static function () use ($port): int {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return 0;
         }
         stream_set_timeout($Client, 4);
         @fwrite($Client, 'pid');
         $PID = (int) fread($Client, 64);
         fclose($Client);

         return $PID;
      };
      /** Wait until the log says $line; whether it did. */
      $Expect = static function (string $line, float $seconds) use ($Read): bool {
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         do {
            if (str_contains($Read(), $line)) {
               return true;
            }
            usleep(20_000);
         } while (hrtime(true) < $deadline);

         return false;
      };
      /** The worker PIDs the persisted process state lists; null when unreadable. */
      $Listed = static function () use ($port): null|array {
         $JSON = @file_get_contents(BOOTGLY_STORAGE_DIR . "pids/StateRefusalProbe.{$port}.json");
         $State = is_string($JSON) ? json_decode($JSON, true) : null;

         return is_array($State) && is_array($State['workers'] ?? null) ? $State['workers'] : null;
      };

      $Observed = [];
      $clean = false;
      $first = 0;
      $refork = 0;
      $answer = 0;
      $Status = [];
      $Workers = null;
      try {
         $up = $Expect('Running in Foreground mode', 8.0);
         $first = $up ? $Ask() : 0;

         // # The worker crashes while the state file cannot be replaced
         touch($flag);
         if ($first > 0) {
            posix_kill($first, SIGKILL);
         }
         $reforked = $Expect('recovered (new PID: ', 4.0);
         @unlink($flag);
         $refork = preg_match('/recovered \(new PID: (\d+)\)/', $Read(), $Match) === 1 ? (int) $Match[1] : 0;

         // # A later turn saves the state, then says so
         $resaved = $Expect('The process state is saved again', 4.0);
         $Workers = $Listed();
         $answer = $refork > 0 ? $Ask() : 0;
         $settle = hrtime(true) + 500_000_000;
         while (hrtime(true) < $settle) {
            $Read();
            usleep(50_000);
         }

         // ! Read once: only the first read after an exit reports its code
         $Status = is_resource($Process) ? proc_get_status($Process) : [];
         $Observed = [
            'server up, a worker serves' => $up && $first > 0,
            'the crash is reforked' => $reforked && $refork > 0 && $refork !== $first,
            'the refused state save is reported' => str_contains($output, 'The process state could not be saved'),
            'and saved by a later turn, with the refork' => $resaved && $Workers === [$refork],
            'the refork serves' => $refork > 0 && $answer === $refork,
            'master alive' => ($Status['running'] ?? false) === true,
         ];
      }
      finally {
         @unlink($flag);
         // ! The whole session group; never PID 0/-1 (this runner's group).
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
         // ! The state, its directory stand-in if the master died inside the
         //   swap, and any temporary file a refused rename left
         $state = BOOTGLY_STORAGE_DIR . "pids/StateRefusalProbe.{$port}.json";
         if (is_dir($state)) {
            @rmdir($state);
         }
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "StateRefusalProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
      }
      $Observed['only the induced crash'] = substr_count($output, 'crashed, reforking') === 1
         && str_contains($output, 'Uncaught') === false;
      $Observed['group clean'] = $clean;

      // ! Evidence for a failure: the PIDs, how the master ended, and what
      //   the server logged
      $evidence = json_encode([
         'master' => $master,
         'first' => $first,
         'refork' => $refork,
         'answer' => $answer,
         'listed' => $Workers,
         'status' => array_intersect_key($Status, ['running' => 0, 'signaled' => 0, 'termsig' => 0, 'exitcode' => 0]),
         'output' => $output,
      ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

      yield new Assertion(
         description: 'a refork whose state save fails with an I/O error leaves the master serving; a later turn saves the state',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Observed, Op::Identical, [
            'server up, a worker serves' => true,
            'the crash is reforked' => true,
            'the refused state save is reported' => true,
            'and saved by a later turn, with the refork' => true,
            'the refork serves' => true,
            'master alive' => true,
            'only the induced crash' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
