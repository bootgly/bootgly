<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


// ! Embedded fixture: reload() replays this exact file through pcntl_exec.
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--tcp-reload-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $port = (int) ($_SERVER['argv'][3] ?? 0);
   $moment = (string) ($_SERVER['argv'][4] ?? '');
   $signal = (int) ($_SERVER['argv'][5] ?? SIGTERM);
   $bootFile = (string) ($_SERVER['argv'][6] ?? '');
   $workerFile = (string) ($_SERVER['argv'][7] ?? '');
   if (realpath("{$root}/autoboot.php") === false || $port < 1024 || $port > 65535) {
      exit(2);
   }

   // @ Record each image boot and fire boot-window signals BEFORE autoboot/start
   //   installs handlers (deterministically exercising TCP-102 and PID-1 stop).
   //   Skip during reload preflight probes, which validate boot without execing.
   if (getenv('BOOTGLY_RELOAD_PREFLIGHT') === false) {
      $boot = (int) getenv('TCP_PROBE_BOOT') + 1;
      putenv("TCP_PROBE_BOOT={$boot}");
      if ($bootFile !== '') {
         @file_put_contents($bootFile, "{$boot}\n", FILE_APPEND);
      }
      if ($boot === 2 && ($moment === 'boot-usr2' || $moment === 'boot-term')) {
         posix_kill(posix_getpid(), $moment === 'boot-usr2' ? SIGUSR2 : $signal);
      }

      // ? First launch only — the replayed image already leads its session and
      //   must run under whatever mask reload() handed it.
      $session = @posix_setsid();
      if ($session !== false && $session !== -1) {
         if ($moment === 'masked-boot') {
            pcntl_sigprocmask(SIG_SETMASK, [SIGWINCH, SIGTERM, SIGUSR2, SIGCHLD, SIGURG]);
         }
         else {
            pcntl_sigprocmask(SIG_SETMASK, [SIGWINCH]);
         }
      }
   }

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";
   if ($moment !== 'aborted' && str_starts_with($moment, 'tmpdir-') === false && str_starts_with($moment, 'state-') === false) {
      Display::show(Display::NONE);
   }

   final class TCPReloadProbe extends TCP_Server_CLI
   {
      public static string $moment = '';
      public static int $signal = SIGTERM;
      public static string $failFlag = '';
      public static string $workerFile = '';
      private bool $asked = false;


      protected static function shelve (): array
      {
         $forced = getenv('TCP_PROBE_ONLY_SHELF');
         if (is_string($forced) && $forced !== '') {
            return [$forced];
         }

         return parent::shelve();
      }


      public static function boot (mixed $Environment): void
      {
      }

      protected function work (Process $Process, int $index): void
      {
         if (self::$workerFile !== '') {
            @file_put_contents(self::$workerFile, getmypid() . "\n", FILE_APPEND);
         }

         parent::work($Process, $index);
      }

      public function handle (int $signal): void
      {
         $this->asked = $this->asked || $signal === SIGUSR2;

         parent::handle($signal);
      }
      protected function revive (): void
      {
         if (self::$moment === 'before' && $this->asked) {
            posix_kill(posix_getpid(), self::$signal);
         }

         parent::revive();
      }
      protected function publish (): void
      {
         // @ Simulate ENOSPC on State::save() while $failFlag exists (TCP-117)
         if (self::$failFlag !== '' && is_file(self::$failFlag)) {
            $Prev = Closure::bind(
               static function (TCP_Server_CLI $Server): void {
                  try {
                     throw new RuntimeException('Simulated ENOSPC on state commit');
                  }
                  catch (RuntimeException $Exception) {
                     if ($Server->stale === false) {
                        $Server->Logger->log(
                           error: "The process state could not be saved ({$Exception->getMessage()}); retrying every turn...@.;"
                        );
                     }
                     $Server->stale = true;
                  }
               },
               null,
               TCP_Server_CLI::class
            );
            $Prev($this);

            return;
         }

         parent::publish();
      }
      protected function reload (): void
      {
         if (self::$moment === 'after') {
            $signal = self::$signal;
            self::$argv[] = new class($signal) {
               private int $signal;

               public function __construct (int $signal)
               {
                  $this->signal = $signal;
               }

               public function __toString (): string
               {
                  posix_kill(posix_getpid(), $this->signal);

                  return '';
               }
            };
         }

         parent::reload();
      }
      protected function drain (): void
      {
         if (self::$moment === 'during' && $this->Process->level === 'child') {
            posix_kill(posix_getppid(), self::$signal);
         }

         parent::drain();
      }
   }

   TCPReloadProbe::$moment = $moment;
   TCPReloadProbe::$signal = $signal;
   TCPReloadProbe::$failFlag = (string) getenv('TCP_PROBE_FAIL_STATE');
   TCPReloadProbe::$workerFile = $workerFile;
   $Server = new TCPReloadProbe(Modes::Foreground);
   $Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: 1));
   $Server->on(Events::DataReceive, static function (string $input): string {
      return json_encode([
         'pid' => getmypid(),
      ]);
   });
   $Server->start();
   exit(0);
}


return new Test(
   description: 'A TCP server honours stop signals around and across reload, survives a second SIGUSR2 during boot, survives a failed initial/reload state save, and aborts cleanly when TMPDIR is read-only or too long',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || is_readable('/proc/self/status') === false,
   test: new Assertions(Case: function (): Generator {
      $isRoot = posix_geteuid() === 0;
      $Temp = Temporaries::reserve('tcp-reload-signals');
      @chmod($Temp, 0o755);
      $roDir = "{$Temp}/ro-tmp";
      $roLog = "{$Temp}/ro.log";
      $midBase = is_dir('/tmp') && is_writable('/tmp') ? '/tmp' : sys_get_temp_dir();
      $midDir = "{$midBase}/b191-" . getmypid() . '-' . bin2hex(random_bytes(4));
      if (strlen($midDir) < 60) {
         $midDir .= str_repeat('x', 60 - strlen($midDir));
      }
      $longDir = "{$Temp}/l";
      if (strlen($longDir) < 85) {
         $longDir .= str_repeat('x', 85 - strlen($longDir));
      }
      $longLog = "{$Temp}/long.log";
      $failFlag = "{$Temp}/fail-state.flag";
      $stateLog = "{$Temp}/state.log";
      $copy = "{$Temp}/ephemeral-tcp-probe.php";
      $abortLog = "{$Temp}/abort-tcp.log";
      $longSockDir = "{$midBase}/b191l-" . getmypid() . '-' . bin2hex(random_bytes(4));
      if (strlen($longSockDir) < 103) {
         $longSockDir .= str_repeat('s', 103 - strlen($longSockDir));
      }
      $longSockPath = "{$longSockDir}/s";
      $maskSockDir = "{$midBase}/b191m-" . getmypid() . '-' . bin2hex(random_bytes(4));
      $maskSockPath = "{$maskSockDir}/s";
      $acmeDir = "{$Temp}/acme-challenges";

      /** Ask the worker on $port until $Accept takes a reply, within $seconds. */
      $Poll = static function (int $port, Closure $Accept, float $seconds): null|array {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
            if ($Client !== false) {
               stream_set_timeout($Client, 0, 200_000);
               @fwrite($Client, "state\n");
               $Data = json_decode((string) @fread($Client, 256), true);
               fclose($Client);
               if (is_array($Data) && $Accept($Data)) {
                  return $Data;
               }
            }
            usleep(10_000);
         } while (hrtime(true) < $deadline);

         return null;
      };
      /** The SigBlk mask /proc reports for one PID, as a signal list. */
      $Blocked = static function (int $PID): null|array {
         $status = $PID > 0 ? @file_get_contents("/proc/{$PID}/status") : false;
         if (is_string($status) === false || preg_match('/^SigBlk:\s*([0-9a-f]+)/m', $status, $Match) !== 1) {
            return null;
         }
         $bits = (int) hexdec(substr($Match[1], -15));
         $Signals = [];
         for ($signal = 1; $signal <= 60; $signal++) {
            if ($bits & (1 << ($signal - 1))) {
               $Signals[] = $signal;
            }
         }

         return $Signals;
      };
      $End = static function (mixed $Process, int $port, int $PID) use ($Poll): string {
         $deadline = hrtime(true) + 10_000_000_000;
         do {
            $Status = proc_get_status($Process);
            if ($Status['running'] === false) {
               return $Status['signaled'] ? "signal {$Status['termsig']}" : "exit {$Status['exitcode']}";
            }
            if ($PID > 0 && $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $PID, 0.0) !== null) {
               return 'reloaded';
            }
            usleep(10_000);
         } while (hrtime(true) < $deadline);

         return 'neither';
      };
      $Teardown = static function (mixed $Process, int $master): bool {
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 500_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }

         return $master > 0 && posix_kill(-$master, 0) === false;
      };
      $Run = static function (
         string $moment,
         Closure $Act,
         int $signal = SIGTERM,
         array $extraEnv = [],
         string $script = __FILE__,
         string $logFile = '/dev/null'
      ) use ($Temp, $Poll, $Teardown): array {
         $port = Ports::reserve('tcp');
         $bootFile = "{$Temp}/boots.{$port}";
         $workerFile = "{$Temp}/workers.{$port}";
         @unlink($bootFile);
         @unlink($workerFile);
         // ! World-writable under $Temp so a master that demotes from root to the
         //   workspace owner on start() can still append across pcntl_exec().
         touch($bootFile);
         @chmod($bootFile, 0o666);
         touch($workerFile);
         @chmod($workerFile, 0o666);
         if ($logFile !== '/dev/null') {
            touch($logFile);
            @chmod($logFile, 0o666);
         }
         $Environment = $extraEnv + (array) getenv();
         unset($Environment['TCP_PROBE_BOOT']);
         if (isSet($extraEnv['TCP_PROBE_FAIL_STATE']) === false) {
            unset($Environment['TCP_PROBE_FAIL_STATE']);
         }
         if (isSet($extraEnv['TCP_PROBE_ONLY_SHELF']) === false) {
            unset($Environment['TCP_PROBE_ONLY_SHELF']);
         }
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d',
               'opcache.jit=0',
               $script,
               '--tcp-reload-probe',
               BOOTGLY_ROOT_BASE,
               (string) $port,
               $moment,
               (string) $signal,
               $bootFile,
               $workerFile,
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         try {
            $Served = $Poll($port, static fn (array $Data): bool => true, 10.0);
            $observed = $Served === null
               ? 'never served'
               : $Act($Process, $port, $master, $Served, $bootFile, $workerFile);
         }
         finally {
            $clean = $Teardown($Process, $master);
            @unlink($bootFile);
            @unlink($workerFile);
            foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
               if (str_starts_with((string) $file, "TCPReloadProbe.{$port}.")) {
                  @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
               }
            }
         }

         return [$observed, $clean];
      };

      try {
         // @ 1) Plain reload preserves the launcher's signal mask on the fresh master
         $Reload = $Run('', static function (mixed $Process, int $port, int $master, array $Served) use ($Poll, $Blocked, $End): array {
            posix_kill($master, SIGUSR2);
            $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
            $settled = hrtime(true) + 10_000_000_000;
            $Mask = $Blocked($master);
            while ($Mask !== [SIGWINCH] && hrtime(true) < $settled) {
               usleep(10_000);
               $Mask = $Blocked($master);
            }
            posix_kill($master, SIGTERM);

            return [
               'reloaded' => $After !== null && $After['pid'] !== $Served['pid'],
               'master mask' => $Mask,
               'stopped' => $End($Process, $port, $After['pid'] ?? 0),
            ];
         });

         // @ 1b) Launcher starting with TCP_Server_CLI::SIGNALS blocked (e.g. inside a pcntl_signal_dispatch handler)
         //       still strips own handled signals from $mask so post-reload SIGTERM/SIGUSR2 are never blocked (D33 98.01)
         $MaskedReload = $Run('masked-boot', static function (mixed $Process, int $port, int $master, array $Served) use ($Poll, $Blocked, $End): array {
            $beforeMask = $Blocked($master);
            posix_kill($master, SIGUSR2);
            $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
            $settled = hrtime(true) + 10_000_000_000;
            $afterMask = $Blocked($master);
            while ($afterMask !== [SIGWINCH] && hrtime(true) < $settled) {
               usleep(10_000);
               $afterMask = $Blocked($master);
            }
            posix_kill($master, SIGTERM);

            return [
               'before mask' => $beforeMask,
               'reloaded' => $After !== null && $After['pid'] !== $Served['pid'],
               'after mask' => $afterMask,
               'stopped' => $End($Process, $port, $After['pid'] ?? 0),
            ];
         });

         // @ 2) TCP-25 + UDP-38 (TCP side): stops around and across exec never get lost;
         //   `during-*` cleans up relay dirs (`cancel()`), `boot-term` forks 0 fresh workers
         $Stops = [];
         foreach ([
            'queued' => ['queued', SIGTERM],
            'before' => ['before', SIGTERM],
            'during-term' => ['during', SIGTERM],
            'during-int' => ['during', SIGINT],
            'during-hup' => ['during', SIGHUP],
            'during-quit' => ['during', SIGQUIT],
            'after-term' => ['after', SIGTERM],
            'after-int' => ['after', SIGINT],
            'boot-term' => ['boot-term', SIGTERM],
         ] as $key => [$moment, $sig]) {
            $Stops[$key] = $Run($moment, static function (
               mixed $Process,
               int $port,
               int $master,
               array $Served,
               string $bootFile,
               string $workerFile
            ) use ($moment, $sig, $End): array {
               if ($moment === 'queued') {
                  posix_kill($master, SIGSTOP);
               }
               posix_kill($master, SIGUSR2);
               if ($moment === 'queued') {
                  posix_kill($master, $sig);
                  posix_kill($master, SIGCONT);
               }
               $end = $End($Process, $port, $Served['pid']);
               $boots = substr_count((string) @file_get_contents($bootFile), "\n");
               $workers = substr_count((string) @file_get_contents($workerFile), "\n");
               $relayLeft = glob(rtrim(sys_get_temp_dir(), '/') . "/bootgly-reload-{$master}-*") ?: [];

               return [$end, $boots, $workers, $relayLeft === []];
            }, $sig);
         }

         // @ 3) TCP-102: second SIGUSR2 during fresh boot triggers a clean third boot
         $SecondReload = $Run('boot-usr2', static function (
            mixed $Process,
            int $port,
            int $master,
            array $Served,
            string $bootFile
         ) use ($Poll, $End): array {
            posix_kill($master, SIGUSR2);
            $deadline = hrtime(true) + 10_000_000_000;
            $boots = 0;
            while ($boots < 3 && hrtime(true) < $deadline) {
               $boots = substr_count((string) @file_get_contents($bootFile), "\n");
               if ($boots < 3) {
                  usleep(20_000);
               }
            }
            $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
            $running = proc_get_status($Process)['running'];
            posix_kill($master, SIGTERM);

            return [
               'boots' => $boots,
               'running' => $running,
               'served' => $After !== null,
               'stopped' => $End($Process, $port, $After['pid'] ?? 0),
            ];
         });

         // @ 4) TCP-118: read-only TMPDIR and overly long TMPDIR abort cleanly without killing the server;
         //   a 60-char TMPDIR succeeds with the shorter handoff path.
         $ReadOnlyTmp = null;
         if ($isRoot === false) {
            mkdir($roDir, 0o700);
            $ReadOnlyTmp = $Run('tmpdir-ro', static function (
               mixed $Process,
               int $port,
               int $master,
               array $Served
            ) use ($roDir, $roLog, $Poll, $End): array {
               chmod($roDir, 0o500);
               posix_kill($master, SIGUSR2);
               $deadline = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $deadline) {
                  if (str_contains((string) @file_get_contents($roLog), 'Reload aborted:')) {
                     break;
                  }
                  usleep(20_000);
               }
               $After = $Poll($port, static fn (array $Data): bool => true, 3.0);
               $running = proc_get_status($Process)['running'];
               $log = (string) @file_get_contents($roLog);
               posix_kill($master, SIGTERM);

               return [
                  'running' => $running,
                  'same worker' => ($After['pid'] ?? 0) === $Served['pid'],
                  'aborted' => str_contains($log, 'Reload aborted: could not establish the listener handoff relay.'),
                  'stopped' => $End($Process, $port, 0),
               ];
            }, SIGTERM, ['TMPDIR' => $roDir, 'TCP_PROBE_ONLY_SHELF' => $roDir], __FILE__, $roLog);
         }

         // ! 60-char TMPDIR (created directly under /tmp so an outer long TMPDIR
         //   never pushes strlen($midDir) past 69): fits under 103-byte UNIX limit.
         //   When invoked as root, master demotes to the workspace UID before reload.
         mkdir($midDir, 0o755);
         if ($isRoot) {
            @chmod($midDir, 0o777);
         }
         $MidTmp = $Run('tmpdir-mid', static function (
            mixed $Process,
            int $port,
            int $master,
            array $Served
         ) use ($Poll, $End): array {
            posix_kill($master, SIGUSR2);
            $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
            posix_kill($master, SIGTERM);

            return [
               'reloaded' => $After !== null && $After['pid'] !== $Served['pid'],
               'stopped' => $End($Process, $port, $After['pid'] ?? 0),
            ];
         }, SIGTERM, ['TMPDIR' => $midDir]);

         // ! 85-char TMPDIR: exceeds 103 bytes with `/bootgly-reload-<pid>-<8>/s` — aborted cleanly, zero stray entries
         mkdir($longDir, 0o755);
         $LongTmp = $Run('tmpdir-long', static function (
            mixed $Process,
            int $port,
            int $master,
            array $Served
         ) use ($longDir, $longLog, $Poll, $End): array {
            posix_kill($master, SIGUSR2);
            $deadline = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $deadline) {
               if (str_contains((string) @file_get_contents($longLog), 'Reload aborted:')) {
                  break;
               }
               usleep(20_000);
            }
            $After = $Poll($port, static fn (array $Data): bool => true, 3.0);
            $running = proc_get_status($Process)['running'];
            $log = (string) @file_get_contents($longLog);
            $leftover = glob("{$longDir}/*") ?: [];
            posix_kill($master, SIGTERM);

            return [
               'running' => $running,
               'same worker' => ($After['pid'] ?? 0) === $Served['pid'],
               'limit message' => str_contains($log, 'exceeds the 103-byte UNIX socket limit'),
               'aborted' => str_contains($log, 'Reload aborted: could not establish the listener handoff relay.'),
               'leftover' => $leftover,
               'stopped' => $End($Process, $port, 0),
            ];
         }, SIGTERM, ['TMPDIR' => $longDir, 'TCP_PROBE_ONLY_SHELF' => $longDir], __FILE__, $longLog);

         // @ 5) TCP-117 (BUGS): a failed state commit at start() or reload() never
         //   kills the server; once space frees up, heed() retries and publishes it
         //   both at initial boot and after reload, and stop() leaves no tombstone.
         //   (Under root with a non-root workspace, start() demotes the master to
         //   the workspace UID while a root-owned storage/pids stays unwritable to
         //   the demoted master, so recovery requires matching storage ownership.)
         $demotesAcrossStorage = $isRoot
            && @fileowner(BOOTGLY_ROOT_BASE) !== 0
            && @fileowner(rtrim(BOOTGLY_STORAGE_DIR, '/')) === 0;
         file_put_contents($failFlag, '1');
         @chmod($failFlag, 0o666);
         $StateFull = $Run('state-full', static function (
            mixed $Process,
            int $port,
            int $master,
            array $Served
         ) use ($failFlag, $demotesAcrossStorage, $Poll, $End): array {
            // # Started despite failed initial publish()
            $startedServing = $Served['pid'] > 0;
            $jsonPath = BOOTGLY_STORAGE_DIR . "pids/TCPReloadProbe.{$port}.json";
            $missingInitially = is_file($jsonPath) === false;

            // # Free disk: heed() retries publish() and writes the state JSON
            @unlink($failFlag);
            $recovered = true;
            if ($demotesAcrossStorage === false) {
               $deadline = hrtime(true) + 5_000_000_000;
               while (is_file($jsonPath) === false && hrtime(true) < $deadline) {
                  usleep(50_000);
               }
               $recovered = is_file($jsonPath);
            }

            // # Fail disk again, reload, then free disk and confirm post-reload state recovery
            file_put_contents($failFlag, '1');
            @chmod($failFlag, 0o666);
            posix_kill($master, SIGUSR2);
            $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
            $reloadedServing = $After !== null && $After['pid'] !== $Served['pid'];
            @unlink($failFlag);
            $postReloadRecovered = $demotesAcrossStorage;
            if ($demotesAcrossStorage === false) {
               $deadline = hrtime(true) + 5_000_000_000;
               while ($reloadedServing && hrtime(true) < $deadline) {
                  $Data = json_decode((string) @file_get_contents($jsonPath), true);
                  if (is_array($Data) && in_array($After['pid'], (array) ($Data['workers'] ?? []), true)) {
                     $postReloadRecovered = true;
                     break;
                  }
                  usleep(50_000);
               }
            }

            posix_kill($master, SIGTERM);
            $stopped = $End($Process, $port, $After['pid'] ?? 0);
            $cleanedAfterStop = trim((string) @file_get_contents($jsonPath)) === '';

            return [
               'started' => $startedServing,
               'missing initially' => $missingInitially,
               'recovered' => $recovered,
               'reloaded' => $reloadedServing,
               'post-reload recovered' => $postReloadRecovered,
               'cleaned after stop' => $cleanedAfterStop,
               'stopped' => $stopped,
            ];
         }, SIGTERM, ['TCP_PROBE_FAIL_STATE' => $failFlag], __FILE__, $stateLog);

         // @ 6) Aborted reload clears reloadPending (one abort log, no spin)
         copy(__FILE__, $copy);
         @chmod($copy, 0o644);
         $Aborted = $Run('aborted', static function (
            mixed $Process,
            int $port,
            int $master,
            array $Served
         ) use ($copy, $abortLog, $Poll, $End): array {
            @unlink($copy);
            posix_kill($master, SIGUSR2);
            $deadline = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $deadline) {
               if (substr_count((string) @file_get_contents($abortLog), 'Reload aborted:') >= 1) {
                  break;
               }
               usleep(20_000);
            }
            usleep(400_000);
            $After = $Poll($port, static fn (array $Data): bool => true, 3.0);
            $aborts = substr_count((string) @file_get_contents($abortLog), 'Reload aborted:');
            posix_kill($master, SIGTERM);

            return [
               'same worker' => ($After['pid'] ?? 0) === $Served['pid'],
               'aborts' => $aborts,
               'stopped' => $End($Process, $port, 0),
            ];
         }, SIGTERM, [], $copy, $abortLog);

         // @ 7) Unit pins:
         //   - IMPROVEMENTS TCP-117: start() bind probe uses STREAM_SERVER_BIND alone
         //     (no STREAM_SERVER_LISTEN), refusing client connects while detecting EADDRINUSE
         //   - TCP receive() rejects path > 103 bytes
         //   - UDP parse() filters invalid NPTL/non-RT signals (32, 33, SIGKILL, SIGSTOP, 999)
         //   - HTTP_Server_CLI::reload() exits early without re-chartering when stopping
         $tcpSrc = (string) file_get_contents(BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Interfaces/TCP_Server_CLI.php');
         $probePos = strpos($tcpSrc, '$probeSocket = @stream_socket_server(');
         $probeSlice = $probePos !== false ? substr($tcpSrc, $probePos, 300) : '';
         $probeBindOnly = str_contains($probeSlice, 'STREAM_SERVER_BIND')
            && str_contains($probeSlice, 'STREAM_SERVER_LISTEN') === false;

         $probePort = Ports::reserve('tcp');
         $bindOnly = @stream_socket_server(
            "tcp://127.0.0.1:{$probePort}",
            $bCode,
            $bMsg,
            STREAM_SERVER_BIND,
            stream_context_create(['socket' => ['so_reuseport' => true]])
         );
         $connectRefused = false;
         if (is_resource($bindOnly)) {
            $Try = @stream_socket_client("tcp://127.0.0.1:{$probePort}", $cCode, $cMsg, 0.2);
            $connectRefused = $Try === false;
            if (is_resource($Try)) {
               fclose($Try);
            }
            fclose($bindOnly);
         }
         $nonReuse = @stream_socket_server(
            "tcp://127.0.0.1:{$probePort}",
            $nCode,
            $nMsg,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
         );
         $collisionDetected = false;
         if (is_resource($nonReuse)) {
            $ProbeConflict = @stream_socket_server(
               "tcp://127.0.0.1:{$probePort}",
               $pCode,
               $pMsg,
               STREAM_SERVER_BIND,
               stream_context_create(['socket' => ['so_reuseport' => true]])
            );
            $collisionDetected = $ProbeConflict === false;
            if (is_resource($ProbeConflict)) {
               fclose($ProbeConflict);
            }
            fclose($nonReuse);
         }

         $prevPathEnv = getenv('BOOTGLY_RELOAD_HANDOFF_PATH');
         $prevTokEnv = getenv('BOOTGLY_RELOAD_HANDOFF_TOKEN');
         $prevPidEnv = getenv('BOOTGLY_RELOAD_HANDOFF_PID');
         $prevTmpEnv = getenv('TMPDIR');
         $savedArgv = Closure::bind(static fn (): array => TCP_Server_CLI::$argv, null, TCP_Server_CLI::class)();
         $savedMask = Closure::bind(static fn (): array => TCP_Server_CLI::$mask, null, TCP_Server_CLI::class)();
         $savedDisplay = Display::$segments;
         Display::show(Display::NONE);
         $Real105 = false;
         $MaskSrv = false;
         $HeedProc = null;
         try {
            // # Non-vacuous receive() path > 103 guard: bind a real 105-byte UNIX listener
            //   (fits Linux sun_path <= 107) and prove receive() refuses BEFORE connecting.
            @mkdir($longSockDir, 0o700, true);
            $Real105 = @stream_socket_server("unix://{$longSockPath}", $lsCode, $lsMsg);
            $receiveRejectLong = false;
            if (is_resource($Real105) && strlen($longSockPath) === 105) {
               putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$longSockPath}");
               putenv('BOOTGLY_RELOAD_HANDOFF_TOKEN=' . str_repeat('a', 64));
               putenv('BOOTGLY_RELOAD_HANDOFF_PID=' . posix_getpid());
               $DummyTCP = (new ReflectionClass(TCP_Server_CLI::class))->newInstanceWithoutConstructor();
               $rejected = Closure::bind(
                  fn (): bool => $this->receive() === false,
                  $DummyTCP,
                  TCP_Server_CLI::class
               )();
               $accepted = @stream_socket_accept($Real105, 0.05);
               $receiveRejectLong = $rejected && $accepted === false;
               if (is_resource($accepted)) {
                  fclose($accepted);
               }
            }

            // # Non-vacuous TCP_Server_CLI::receive() signal-mask filtering (F12):
            //   deliver a real batch-0 handoff frame containing invalid signals 32, 33,
            //   SIGKILL (9), SIGSTOP (19), 0, 999 alongside valid SIGWINCH (28) & SIGTERM (15).
            @mkdir($maskSockDir, 0o700, true);
            $MaskSrv = @stream_socket_server("unix://{$maskSockPath}", $msCode, $msMsg);
            $tcpParsedMask = [];
            if (is_resource($MaskSrv)) {
               $tokenHex = str_repeat('b', 64);
               $maskChild = pcntl_fork();
               if ($maskChild === 0) {
                  $Peer = @stream_socket_accept($MaskSrv, 3.0);
                  if (is_resource($Peer)) {
                     @fread($Peer, 65);
                     $JSON = (string) json_encode([
                        'resources' => [],
                        'batch' => 0,
                        'batches' => 1,
                        'contract' => ['listeners' => []],
                        'mask' => [28, 9, 19, 32, 33, 0, 999, 15],
                     ]);
                     @fwrite($Peer, pack('N', strlen($JSON)) . $JSON);
                     fclose($Peer);
                  }
                  fclose($MaskSrv);
                  exit(0);
               }
               if ($maskChild > 0) {
                  Closure::bind(static function (): void {
                     TCP_Server_CLI::$mask = [];
                  }, null, TCP_Server_CLI::class)();
                  putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$maskSockPath}");
                  putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$tokenHex}");
                  putenv("BOOTGLY_RELOAD_HANDOFF_PID={$maskChild}");
                  $MaskTCP = (new ReflectionClass(TCP_Server_CLI::class))->newInstanceWithoutConstructor();
                  Closure::bind(function (): void {
                     $this->receive();
                  }, $MaskTCP, TCP_Server_CLI::class)();
                  pcntl_waitpid($maskChild, $maskStatus);
                  $tcpParsedMask = Closure::bind(static fn (): array => TCP_Server_CLI::$mask, null, TCP_Server_CLI::class)();
               }
            }

            $UdpParse = Closure::bind(
               static fn (string $encoded): array => UDP_Server_CLI::parse($encoded),
               null,
               UDP_Server_CLI::class
            );
            $parsedMask = $UdpParse('28,9,19,32,33,0,999,abc,15');

            // # Non-vacuous HTTP_Server_CLI::reload() Auto-TLS stopping guard:
            //   use valid $argv[0], initialized AutoTLS, and overly long TMPDIR so
            //   parent::reload() returns cleanly on relay abort; verify $watched stays
            //   123 when stopping=true and resets to 0 when stopping=false.
            @mkdir($acmeDir, 0o700, true);
            Closure::bind(static function (array $args): void {
               TCP_Server_CLI::$argv = $args;
            }, null, TCP_Server_CLI::class)([__FILE__]);
            putenv("TMPDIR={$longDir}");
            $AutoTLS = (new ReflectionClass(AutoTLS::class))->newInstanceWithoutConstructor();
            Closure::bind(function (string $dir): void {
               $this->challenges = "{$dir}/";
            }, $AutoTLS, AutoTLS::class)($acmeDir);
            $DummyHTTP = new class extends HTTP_Server_CLI {
               public function __construct () {}
            };
            $DummyProc = new Process('HTTPReloadGuard', (string) getmypid());
            $DummyLogger = new Logger(channel: 'HTTPReloadGuard', global: true);
            Closure::bind(function (Process $P, Logger $L): void {
               $this->Process = $P;
               $this->Logger = $L;
            }, $DummyHTTP, TCP_Server_CLI::class)($DummyProc, $DummyLogger);
            Closure::bind(function (AutoTLS $A): void {
               $this->AutoTLS = $A;
               $this->challengeOwner = 'test-owner';
               $this->watched = 123;
            }, $DummyHTTP, HTTP_Server_CLI::class)($AutoTLS);

            $DummyProc->stopping = true;
            Closure::bind(function (): void {
               $this->reload();
            }, $DummyHTTP, HTTP_Server_CLI::class)();
            $watchedWhenStopping = Closure::bind(fn (): int => $this->watched, $DummyHTTP, HTTP_Server_CLI::class)();

            $DummyProc->stopping = false;
            Closure::bind(function (): void {
               $this->reload();
            }, $DummyHTTP, HTTP_Server_CLI::class)();
            $watchedWhenRunning = Closure::bind(fn (): int => $this->watched, $DummyHTTP, HTTP_Server_CLI::class)();
            $httpReloadGuard = $watchedWhenStopping === 123 && $watchedWhenRunning === 0;

            // # Non-vacuous heed() $published & stopping tombstone guard (TCP-117):
            //   hold instance lock then tombstone state (check()=false, held=true);
            //   heed() retries only when stale && !stopping && !published.
            $HeedTCP = new class extends TCP_Server_CLI {
               public int $publishes = 0;
               public function __construct () {}
               protected function publish (): void { $this->publishes++; }
               protected function classify (): bool { return false; }
               protected function expire (): bool { return false; }
               protected function poll (): void {}
            };
            $HeedProc = new Process('HeedGuard', (string) getmypid());
            $HeedProc->State->lock();
            Closure::bind(function (Process $P): void {
               $this->Process = $P;
               $this->stale = true;
               $this->published = false;
            }, $HeedTCP, TCP_Server_CLI::class)($HeedProc);
            Closure::bind(function (): void {
               $this->heed();
            }, $HeedTCP, TCP_Server_CLI::class)();
            $heedRetriedUnpublished = $HeedTCP->publishes === 1;

            Closure::bind(function (): void {
               $this->published = true;
               $this->heed();
            }, $HeedTCP, TCP_Server_CLI::class)();
            $heedSkippedPublished = $HeedTCP->publishes === 1;

            $HeedProc->stopping = true;
            Closure::bind(function (): void {
               $this->published = false;
               $this->heed();
            }, $HeedTCP, TCP_Server_CLI::class)();
            $heedSkippedStopping = $HeedTCP->publishes === 1;
         }
         finally {
            Display::show($savedDisplay);
            Closure::bind(static function (array $args): void {
               TCP_Server_CLI::$argv = $args;
            }, null, TCP_Server_CLI::class)($savedArgv);
            Closure::bind(static function (array $M): void {
               TCP_Server_CLI::$mask = $M;
            }, null, TCP_Server_CLI::class)($savedMask);
            $prevPathEnv === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PATH') : putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$prevPathEnv}");
            $prevTokEnv === false ? putenv('BOOTGLY_RELOAD_HANDOFF_TOKEN') : putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$prevTokEnv}");
            $prevPidEnv === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PID') : putenv("BOOTGLY_RELOAD_HANDOFF_PID={$prevPidEnv}");
            $prevTmpEnv === false ? putenv('TMPDIR') : putenv("TMPDIR={$prevTmpEnv}");
            if (is_resource($Real105)) {
               fclose($Real105);
            }
            if (is_resource($MaskSrv)) {
               fclose($MaskSrv);
            }
            if ($HeedProc !== null) {
               $HeedProc->State->clean();
               @unlink(BOOTGLY_STORAGE_DIR . 'pids/HeedGuard.' . getmypid() . '.json');
               @unlink(BOOTGLY_STORAGE_DIR . 'pids/HeedGuard.' . getmypid() . '.lock');
            }
         }

         $UnitPins = [
            'bind probe uses STREAM_SERVER_BIND only' => $probeBindOnly,
            'bind-only probe refuses connects' => $connectRefused,
            'bind-only probe detects EADDRINUSE' => $collisionDetected,
            'receive() rejects live 105-byte path before connect' => $receiveRejectLong,
            'TCP receive() filters invalid signals' => $tcpParsedMask === [28, 15],
            'UDP parse() filters invalid signals' => $parsedMask === [28, 15],
            'HTTP reload() skips re-charter only when stopping' => $httpReloadGuard,
            'heed() respects $published and stopping on tombstoned state' => $heedRetriedUnpublished
               && $heedSkippedPublished
               && $heedSkippedStopping,
         ];
      }
      finally {
         if (is_dir($roDir)) {
            @chmod($roDir, 0o700);
            @rmdir($roDir);
         }
         @unlink($roLog);
         if (is_dir($midDir)) {
            foreach (glob("{$midDir}/bootgly-reload-*") ?: [] as $dir) {
               foreach (glob("{$dir}/*") ?: [] as $f) {
                  @unlink($f);
               }
               @rmdir($dir);
            }
            @rmdir($midDir);
         }
         if (is_dir($longDir)) {
            @rmdir($longDir);
         }
         @unlink($longLog);
         @unlink($failFlag);
         @unlink($stateLog);
         @unlink($copy);
         @unlink($abortLog);
         @unlink($longSockPath);
         if (is_dir($longSockDir)) {
            @rmdir($longSockDir);
         }
         @unlink($maskSockPath);
         if (is_dir($maskSockDir)) {
            @rmdir($maskSockDir);
         }
         if (is_dir($acmeDir)) {
            foreach (glob("{$acmeDir}/*") ?: [] as $f) {
               @unlink($f);
            }
            @rmdir($acmeDir);
         }
         @rmdir($Temp);
      }

      yield new Assertion(description: 'a TCP reload preserves the launcher signal mask on the fresh master')
         ->expect($Reload, Op::Identical, [
            [
               'reloaded' => true,
               'master mask' => [SIGWINCH],
               'stopped' => 'exit 0',
            ],
            true,
         ])
         ->assert();

      yield new Assertion(description: 'a TCP master booted with its own handled signals blocked strips them from the saved mask and responds to SIGTERM after reload')
         ->expect($MaskedReload, Op::Identical, [
            [
               'before mask' => [SIGWINCH],
               'reloaded' => true,
               'after mask' => [SIGWINCH],
               'stopped' => 'exit 0',
            ],
            true,
         ])
         ->assert();

      yield new Assertion(description: 'every stop signal around and across a TCP reload ends cleanly, removes relay dirs, and forks zero fresh workers on boot-term')
         ->expect($Stops, Op::Identical, [
            'queued' => [['exit 0', 1, 1, true], true],
            'before' => [['exit 0', 1, 1, true], true],
            'during-term' => [['exit 0', 1, 1, true], true],
            'during-int' => [['exit 0', 1, 1, true], true],
            'during-hup' => [['exit 0', 1, 1, true], true],
            'during-quit' => [['exit 0', 1, 1, true], true],
            'after-term' => [['exit 0', 2, 1, true], true],
            'after-int' => [['exit 0', 2, 1, true], true],
            'boot-term' => [['exit 0', 2, 1, true], true],
         ])
         ->assert();

      yield new Assertion(description: 'a second SIGUSR2 during fresh TCP master boot stays pending and triggers a clean reload')
         ->expect($SecondReload, Op::Identical, [
            [
               'boots' => 3,
               'running' => true,
               'served' => true,
               'stopped' => 'exit 0',
            ],
            true,
         ])
         ->assert();

      if ($isRoot) {
         yield (new Assertion(description: 'read-only TMPDIR leg: root bypasses chmod 0500 directory permissions'))->skip();
      }
      else {
         yield new Assertion(description: 'a read-only TMPDIR aborts reload cleanly without ending the server')
            ->expect($ReadOnlyTmp, Op::Identical, [
               [
                  'running' => true,
                  'same worker' => true,
                  'aborted' => true,
                  'stopped' => 'exit 0',
               ],
               true,
            ])
            ->assert();
      }

      yield new Assertion(description: 'a 60-char TMPDIR reloads while an overly long TMPDIR aborts cleanly with zero stray entries')
         ->expect([$MidTmp, $LongTmp], Op::Identical, [
            [
               [
                  'reloaded' => true,
                  'stopped' => 'exit 0',
               ],
               true,
            ],
            [
               [
                  'running' => true,
                  'same worker' => true,
                  'limit message' => true,
                  'aborted' => true,
                  'leftover' => [],
                  'stopped' => 'exit 0',
               ],
               true,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'a failed state save at start or reload keeps the server alive, recovers after reload, cleans up on stop, and an aborted reload logs once')
         ->expect([$StateFull, $Aborted], Op::Identical, [
            [
               [
                  'started' => true,
                  'missing initially' => true,
                  'recovered' => true,
                  'reloaded' => true,
                  'post-reload recovered' => true,
                  'cleaned after stop' => true,
                  'stopped' => 'exit 0',
               ],
               true,
            ],
            [
               [
                  'same worker' => true,
                  'aborts' => 1,
                  'stopped' => 'exit 0',
               ],
               true,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'bind probe uses STREAM_SERVER_BIND alone, receive()/parse() enforce bounds and OS-valid signals, HTTP reload() honours stopping, and heed() guards tombstoned state')
         ->expect($UnitPins, Op::Identical, [
            'bind probe uses STREAM_SERVER_BIND only' => true,
            'bind-only probe refuses connects' => true,
            'bind-only probe detects EADDRINUSE' => true,
            'receive() rejects live 105-byte path before connect' => true,
            'TCP receive() filters invalid signals' => true,
            'UDP parse() filters invalid signals' => true,
            'HTTP reload() skips re-charter only when stopping' => true,
            'heed() respects $published and stopping on tombstoned state' => true,
         ])
         ->assert();
   }),
);
