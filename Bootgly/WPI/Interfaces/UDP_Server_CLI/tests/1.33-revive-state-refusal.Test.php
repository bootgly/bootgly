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
 * A UDP master outlives a refused process-state save across `revive()`,
 * `pause()`, and `resume()`, and every master loop (`daemonize()`, `serve()`,
 * `interacting()`, `monitoring()`) retries a stale save behind `check()` so
 * no tombstoned state is ever resurrected.
 */
return new Test(
   description: 'Supervision: UDP master outlives refused state saves in revive/pause/resume and retries across all 4 master loops',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      // # 1. Live Foreground revive() state refusal (UDP twin of TCP 1.68)
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('UDP_REFUSAL_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Events;

final class UdpStateRefusalProbe extends UDP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }

   protected function revive (): void
   {
      clearstatcache();
      $refuse = is_file((string) getenv('UDP_REFUSAL_FLAG'));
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

$Server = new UdpStateRefusalProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('UDP_REFUSAL_PORT'),
   workers: 1,
));
$Server->on(Events::DatagramReceive, static fn (string $input): string => (string) getmypid());
$Server->start();
PHP;

      $Reservation = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }
      $flag = BOOTGLY_STORAGE_DIR . "udp-revive-state-refusal-{$port}.flag";
      @unlink($flag);

      $Environment = (array) getenv();
      $Environment['UDP_REFUSAL_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['UDP_REFUSAL_PORT'] = (string) $port;
      $Environment['UDP_REFUSAL_FLAG'] = $flag;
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
      $AskUdp = static function (int $targetPort, float $seconds = 4.0): int {
         $Client = @stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
         if ($Client === false) {
            return 0;
         }
         stream_set_blocking($Client, false);
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         $PID = 0;
         while ($PID <= 0 && hrtime(true) < $deadline) {
            stream_socket_sendto($Client, 'pid', 0, "127.0.0.1:{$targetPort}");
            $read = [$Client];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 150_000) === 1) {
               $PID = (int) @stream_socket_recvfrom($Client, 64);
            }
         }
         fclose($Client);

         return $PID;
      };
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
      $Listed = static function () use ($port): null|array {
         $JSON = @file_get_contents(BOOTGLY_STORAGE_DIR . "pids/UdpStateRefusalProbe.{$port}.json");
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
         $first = $up ? $AskUdp($port) : 0;

         touch($flag);
         if ($first > 0) {
            posix_kill($first, SIGKILL);
         }
         $reforked = $Expect('recovered (new PID: ', 4.0);
         @unlink($flag);
         $refork = preg_match('/recovered \(new PID: (\d+)\)/', $Read(), $Match) === 1 ? (int) $Match[1] : 0;

         $resaved = $Expect('The process state is saved again', 4.0);
         $Workers = $Listed();
         $answer = $refork > 0 ? $AskUdp($port) : 0;
         $settle = hrtime(true) + 400_000_000;
         while (hrtime(true) < $settle) {
            $Read();
            usleep(50_000);
         }

         $Status = is_resource($Process) ? proc_get_status($Process) : [];
         $Observed = [
            'server up, a worker serves' => $up && $first > 0,
            'the crash is reforked' => $reforked && $refork > 0 && $refork !== $first,
            'and saved by a later turn, with the refork' => $resaved && $Workers === [$refork],
            'the refork serves' => $refork > 0 && $answer === $refork,
            'master alive' => ($Status['running'] ?? false) === true,
         ];
      }
      finally {
         @unlink($flag);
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
         $state = BOOTGLY_STORAGE_DIR . "pids/UdpStateRefusalProbe.{$port}.json";
         if (is_dir($state)) {
            @rmdir($state);
         }
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "UdpStateRefusalProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
      }
      $Observed['exact refusal and recovery counts'] = substr_count($output, 'The process state could not be saved') === 1
         && substr_count($output, 'The process state is saved again') === 1;
      $Observed['only the induced crash'] = substr_count($output, 'crashed, reforking') === 1
         && str_contains($output, 'Uncaught') === false;
      $Observed['group clean'] = $clean;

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
         description: 'a UDP refork whose state save fails leaves the master serving; a later turn saves the state',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Observed, Op::Identical, [
            'server up, a worker serves' => true,
            'the crash is reforked' => true,
            'and saved by a later turn, with the refork' => true,
            'the refork serves' => true,
            'master alive' => true,
            'exact refusal and recovery counts' => true,
            'only the induced crash' => true,
            'group clean' => true,
         ])
         ->assert();

      // # 2. Live Interactive pause() and resume() state refusal
      if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
         $InteractiveScript = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('UDP_REFUSAL_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Events;

$Server = new UDP_Server_CLI(Modes::Interactive);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('UDP_REFUSAL_PORT'),
   workers: 1,
));
$Server->on(Events::DatagramReceive, static fn (string $input): string => (string) getmypid());
$Server->start();
PHP;

         $Reservation2 = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
         $name2 = is_resource($Reservation2) ? (string) stream_socket_get_name($Reservation2, false) : '';
         $port2 = (int) substr($name2, (int) strrpos($name2, ':') + 1);
         if (is_resource($Reservation2)) {
            fclose($Reservation2);
         }

         $storage = (string) realpath(Temporaries::reserve('udp-pause-resume-refusal'));
         chmod($storage, 0755);
         $pids = "{$storage}/pids";
         mkdir($pids, 0755, true);
         chmod($pids, 0755);

         $Environment2 = (array) getenv();
         $Environment2['BOOTGLY_STORAGE_DIR'] = $storage;
         $Environment2['UDP_REFUSAL_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $Environment2['UDP_REFUSAL_PORT'] = (string) $port2;

         $Process2 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $InteractiveScript],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes2,
            BOOTGLY_ROOT_BASE,
            $Environment2,
         );
         $master2 = is_resource($Process2) ? (int) proc_get_status($Process2)['pid'] : 0;
         stream_set_blocking($Pipes2[1], false);
         stream_set_blocking($Pipes2[2], false);
         $output2 = '';
         $Read2 = static function () use ($Pipes2, &$output2): string {
            $output2 .= (string) stream_get_contents($Pipes2[1]) . (string) stream_get_contents($Pipes2[2]);

            return $output2;
         };
         $ExpectCount2 = static function (string $needle, int $target, float $seconds) use ($Read2): bool {
            $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
            do {
               if (substr_count($Read2(), $needle) >= $target) {
                  return true;
               }
               usleep(20_000);
            } while (hrtime(true) < $deadline);

            return false;
         };
         $Settle2 = static function (float $seconds) use ($Read2): void {
            $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
            while (hrtime(true) < $deadline) {
               $Read2();
               usleep(50_000);
            }
            $Read2();
         };
         $pidFile2 = "{$pids}/UDP_Server_CLI.{$port2}.json";
         $StateStatus2 = static function () use ($pidFile2): null|string {
            $JSON = @file_get_contents($pidFile2);
            $Data = is_string($JSON) ? json_decode($JSON, true) : null;

            return is_array($Data) && is_string($Data['status'] ?? null) ? $Data['status'] : null;
         };

         $Observed2 = [];
         $clean2 = false;
         try {
            $up2 = $ExpectCount2('Entering in Interactive mode', 1, 8.0);
            $before2 = $up2 ? $AskUdp($port2) : 0;

            $pauseReported = false;
            $pauseAlive = false;
            $pauseOnce = false;
            $pauseResaved = false;
            $pausedStatus = null;
            $pausedSilent = false;
            $resumeReported = false;
            $resumeAlive = false;
            $resumeOnce = false;
            $resumeResaved = false;
            $resumedStatus = null;
            $after2 = 0;

            if ($up2 && is_file($pidFile2)) {
               // @ Pause while state is readable (check() === true) but unwritable
               chmod($pidFile2, 0444);
               chmod($pids, 0555);
               if ($master2 > 0) {
                  posix_kill($master2, SIGTSTP);
               }
               $pauseReported = $ExpectCount2('The process state could not be saved', 1, 4.0);
               $pauseAlive = is_resource($Process2) && (proc_get_status($Process2)['running'] ?? false) === true;
               // @ Hold refusal across at least one extra supervision turn (~600 ms)
               $Settle2(0.6);
               $pauseOnce = $pauseReported && substr_count($Read2(), 'The process state could not be saved') === 1;

               // @ Restore permissions: interacting() retries and writes Paused
               chmod($pids, 0755);
               chmod($pidFile2, 0644);
               $pauseResaved = $ExpectCount2('The process state is saved again', 1, 4.0);
               $pausedStatus = $StateStatus2();
               $pausedSilent = $pauseResaved && $AskUdp($port2, 0.3) === 0;

               // @ Resume while state is readable (check() === true) but unwritable
               chmod($pidFile2, 0444);
               chmod($pids, 0555);
               if ($master2 > 0) {
                  posix_kill($master2, SIGCONT);
               }
               $resumeReported = $ExpectCount2('The process state could not be saved', 2, 4.0);
               $resumeAlive = is_resource($Process2) && (proc_get_status($Process2)['running'] ?? false) === true;
               // @ Hold refusal across at least one extra supervision turn (~600 ms)
               $Settle2(0.6);
               $resumeOnce = $resumeReported && substr_count($Read2(), 'The process state could not be saved') === 2;

               // @ Restore permissions: interacting() retries and writes Running
               chmod($pids, 0755);
               chmod($pidFile2, 0644);
               $resumeResaved = $ExpectCount2('The process state is saved again', 2, 4.0);
               $resumedStatus = $StateStatus2();
               $after2 = $resumeResaved ? $AskUdp($port2) : 0;
            }

            $Observed2 = [
               'up and serves' => $up2 && $before2 > 0,
               'pause refusal reported once, master alive' => $pauseReported && $pauseAlive && $pauseOnce,
               'pause resaved as Paused' => $pauseResaved && $pausedStatus === 'Paused',
               'paused server does not answer' => $pausedSilent,
               'resume refusal reported once, master alive' => $resumeReported && $resumeAlive && $resumeOnce,
               'resume resaved as Running' => $resumeResaved && $resumedStatus === 'Running',
               'same worker serves after resume' => $after2 > 0 && $after2 === $before2,
            ];
         }
         finally {
            @chmod($pids, 0755);
            @chmod($pidFile2, 0644);
            if ($master2 > 0) {
               posix_kill(-$master2, SIGKILL);
            }
            $Read2();
            foreach ($Pipes2 as $Pipe) {
               @fclose($Pipe);
            }
            if (is_resource($Process2)) {
               proc_close($Process2);
            }
            $cleanup = hrtime(true) + 1_000_000_000;
            while ($master2 > 0 && posix_kill(-$master2, 0) && hrtime(true) < $cleanup) {
               usleep(10_000);
            }
            $clean2 = $master2 > 0 && posix_kill(-$master2, 0) === false;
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
         $Observed2['exact refusal and recovery counts'] = substr_count($output2, 'The process state could not be saved') === 2
            && substr_count($output2, 'The process state is saved again') === 2;
         $Observed2['no crashes or uncaught exceptions'] = substr_count($output2, 'crashed, reforking') === 0
            && str_contains($output2, 'Uncaught') === false;
         $Observed2['group clean'] = $clean2;

         yield new Assertion(
            description: 'UDP pause() and resume() survive refused state saves and retry in interacting()',
            fallback: "Failed — {$output2}"
         )
            ->expect($Observed2, Op::Identical, [
               'up and serves' => true,
               'pause refusal reported once, master alive' => true,
               'pause resaved as Paused' => true,
               'paused server does not answer' => true,
               'resume refusal reported once, master alive' => true,
               'resume resaved as Running' => true,
               'same worker serves after resume' => true,
               'exact refusal and recovery counts' => true,
               'no crashes or uncaught exceptions' => true,
               'group clean' => true,
            ])
            ->assert();
      }

      // # 3. Token pin: only start() and publish() call State::save(); all 4
      //   master loops contain the exact check()-guarded stale retry sequence,
      //   and revive/pause/resume route through publish().
      $Tokens = token_get_all((string) file_get_contents(BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Interfaces/UDP_Server_CLI.php'));
      $count = count($Tokens);
      $Ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
      $Step = static function (int $index, int $direction) use ($Tokens, $Ignored, $count): int {
         do {
            $index += $direction;
         } while ($index >= 0 && $index < $count && is_array($Tokens[$index]) && in_array($Tokens[$index][0], $Ignored, true));

         return $index;
      };
      $Is = static fn (int $index, int $kind): bool => is_array($Tokens[$index] ?? null) && $Tokens[$index][0] === $kind;

      /** @var array<string,array<int,string>> $Calls */
      $Calls = [];
      /** @var array<string,array<int,string>> $Bodies */
      $Bodies = [];
      $method = null;
      $depth = 0;
      $entered = 0;
      for ($index = 0; $index < $count; $index++) {
         $Token = $Tokens[$index];
         if ($Is($index, T_FUNCTION) && $method === null && $Is($Step($index, -1), T_USE) === false) {
            $next = $Step($index, 1);
            if (($Tokens[$next] ?? null) === '&') {
               $next = $Step($next, 1);
            }
            if ($Is($next, T_STRING)) {
               $method = $Tokens[$next][1];
               $entered = $depth;
            }
         }
         if ($Token === '{' || (is_array($Token) && in_array($Token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
         }
         if ($Token === '}') {
            $depth--;
            if ($method !== null && $depth === $entered) {
               $method = null;
            }
         }
         if ($method === null) {
            continue;
         }
         if ($depth > $entered && (is_array($Token) === false || in_array($Token[0], $Ignored, true) === false)) {
            $Bodies[$method][] = is_array($Token)
               ? ($Token[0] === T_IF ? strtolower($Token[1]) : $Token[1])
               : $Token;
         }
         if (is_array($Token) === false || in_array($Token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) === false) {
            continue;
         }

         $previous = $Step($index, -1);
         if (($Tokens[$Step($index, 1)] ?? null) === '(' && $Is($previous, T_FUNCTION) === false) {
            $Calls[$method][] = strtolower(ltrim($Token[1], '\\'));
         }
      }

      $Callers = static fn (array $Names): array => array_keys(array_filter(
         $Calls,
         static fn (array $Called): bool => array_intersect($Names, $Called) !== []
      ));
      $ContainsSequence = static function (array $Haystack, array $Needle): bool {
         $haystackCount = count($Haystack);
         $needleCount = count($Needle);
         if ($needleCount === 0 || $haystackCount < $needleCount) {
            return false;
         }
         $limit = $haystackCount - $needleCount;
         for ($offset = 0; $offset <= $limit; $offset++) {
            if (array_slice($Haystack, $offset, $needleCount) === $Needle) {
               return true;
            }
         }

         return false;
      };
      $RetryGuard = [
         'if', '(', '$this', '->', 'stale', '&&', '$this', '->', 'Process', '->', 'State', '->', 'check', '(', ')', ')',
         '{', '$this', '->', 'publish', '(', ')', ';', '}',
      ];

      yield new Assertion(description: 'only start() and publish() call save(); all 4 master loops and revive/pause/resume use publish() with exact check() retry guards')
         ->expect(
            [
               'save callers' => $Callers(['save']),
               'publish callers' => $Callers(['publish']),
               'loops guard retry with check()' => array_values(array_filter(
                  ['daemonize', 'serve', 'interacting', 'monitoring'],
                  static fn (string $loop): bool => $ContainsSequence($Bodies[$loop] ?? [], $RetryGuard)
               )),
            ],
            Op::Identical,
            [
               'save callers' => ['start', 'publish'],
               'publish callers' => ['revive', 'daemonize', 'serve', 'interacting', 'monitoring', 'resume', 'pause'],
               'loops guard retry with check()' => ['daemonize', 'serve', 'interacting', 'monitoring'],
            ],
         )
         ->assert();
   }),
);
