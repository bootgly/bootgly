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
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Events;


// ! Embedded fixture: reload() replays this exact file through pcntl_exec.
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--udp-reload-probe'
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

   // @ Record each image boot (and fire boot-window signals BEFORE autoboot/start
   //   installs handlers, deterministically exercising TCP-102 and UDP-38).
   //   Skip during reload preflight probes, which validate boot without execing.
   if (getenv('BOOTGLY_RELOAD_PREFLIGHT') === false) {
      $boot = (int) getenv('UDP_PROBE_BOOT') + 1;
      putenv("UDP_PROBE_BOOT={$boot}");
      if ($bootFile !== '') {
         @file_put_contents($bootFile, "{$boot}\n", FILE_APPEND);
      }
      if ($boot === 2 && ($moment === 'boot-usr2' || $moment === 'boot-term')) {
         posix_kill(posix_getpid(), $moment === 'boot-usr2' ? SIGUSR2 : $signal);
      }

      // ? First launch only — the replayed image already leads its session and
      //   must run under whatever mask reload() handed it (never re-applied,
      //   or the replay would mask the very inheritance under test).
      $session = @posix_setsid();
      if ($session !== false && $session !== -1) {
         // @ The launcher's own mask: every worker serves under exactly this.
         pcntl_sigprocmask(SIG_SETMASK, [SIGWINCH]);
      }
   }

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";
   if ($moment !== 'aborted') {
      Display::show(Display::NONE);
   }

   // ! A spec-only class: its state inodes are this spec's alone to remove.
   //   It sends its reloading master a stop signal at one exact moment, which no
   //   signal sent from outside can hit.
   final class ReloadProbe extends UDP_Server_CLI
   {
      /**
       * When the signal comes: `before` reload() holds the signals, `during`
       * its teardown or `after` its last look for a stop.
       */
      public static string $moment = '';
      /** Signal sent at `$moment`. */
      public static int $signal = SIGTERM;
      /** Worker boot counter file (proves 0 fresh workers forked on `boot-term`). */
      public static string $workerFile = '';
      /** Whether this image took a SIGUSR2. */
      private bool $asked = false;


      public static function boot (mixed $Environment): void
      {
      }

      protected function work (Process $Process, int $index, null|Closure $Publish = null): void
      {
         if (self::$workerFile !== '') {
            @file_put_contents(self::$workerFile, getmypid() . "\n", FILE_APPEND);
         }

         parent::work($Process, $index, $Publish);
      }

      public function handle (int $signal): void
      {
         $this->asked = $this->asked || $signal === SIGUSR2;

         parent::handle($signal);
      }
      protected function revive (): void
      {
         // @ Caught after the dispatch that took the SIGUSR2
         if (self::$moment === 'before' && $this->asked) {
            posix_kill(posix_getpid(), self::$signal);
         }

         parent::revive();
      }
      protected function reload (): void
      {
         // @ pcntl_exec() converts its arguments after all that reload() does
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
      public function stop (): void
      {
         // @ The worker that reload() stops, while its master waits for it
         if (self::$moment === 'during' && $this->Process->level === 'child') {
            posix_kill(posix_getppid(), self::$signal);
         }

         parent::stop();
      }
   }

   ReloadProbe::$moment = $moment;
   ReloadProbe::$signal = $signal;
   ReloadProbe::$workerFile = $workerFile;
   $Server = new ReloadProbe(Modes::Foreground);
   $Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: 1));
   $Server->on(Events::DatagramReceive, static function (string $input): string {
      $Mask = [];
      pcntl_sigprocmask(SIG_BLOCK, [SIGWINCH], $Mask);
      pcntl_sigprocmask(SIG_SETMASK, $Mask);
      sort($Mask);

      return json_encode([
         'pid' => getmypid(),
         'mask' => $Mask,
         // # What the command line set, then what `php.ini` did
         'settings' => ini_get('serialize_precision') . ' ' . ini_get('precision'),
      ]);
   });
   $Server->start();
   exit(0);
}


return new Test(
   description: 'A reloaded UDP master and its workers keep the launcher signal mask and PHP options, honour every stop signal around and across exec, survive a second reload during boot, and do not spin on an aborted reload',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || is_readable('/proc/self/status') === false,
   test: new Assertions(Case: function (): Generator {
      $Client = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
      stream_set_blocking($Client, false);
      /** Ask the worker on $port until $Accept takes a reply, within a hard deadline. */
      $Poll = static function (int $port, Closure $Accept, float $seconds) use ($Client): null|array {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            stream_socket_sendto($Client, 'state', 0, "127.0.0.1:{$port}");
            $read = [$Client];
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 50_000);
            // @@ A late reply still counts: only another server's is dropped
            while (($reply = @stream_socket_recvfrom($Client, 65_535, 0, $peer)) !== false) {
               $Data = json_decode($reply, true);
               if ($peer === "127.0.0.1:{$port}" && is_array($Data) && $Accept($Data)) {
                  return $Data;
               }
            }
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
      // ! The machine's own `php.ini` files, then this spec's
      $Settings = Temporaries::reserve('udp-reload-settings');
      file_put_contents("{$Settings}/probe.ini", "serialize_precision = 5\nprecision = 5\n");
      $Environment = ['PHP_INI_SCAN_DIR' => ":{$Settings}"] + (array) getenv();
      unset($Environment['UDP_PROBE_BOOT']);

      /** Launch the embedded probe on $port: [process, master PID]. */
      $Launch = static function (
         int $port,
         string $moment,
         int $signal = SIGTERM,
         string $bootFile = '',
         string $workerFile = '',
         string $script = __FILE__,
         string $logFile = '/dev/null'
      ) use ($Environment): array {
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d',
               'serialize_precision=7',
               $script,
               '--udp-reload-probe',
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

         return [$Process, is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0];
      };
      /**
       * How a master told to stop ended: `exit N` or `signal N`. `reloaded`
       * when a worker other than $PID serves instead — the stop was lost.
       */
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
         } while (hrtime(true) < $deadline);

         return 'neither';
      };
      /** Tear the whole session group down: true when nothing is left. */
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
      /**
       * Hand one serving probe to $Act and leave nothing of it behind: [what
       * $Act observed, whether the session group is gone].
       */
      $Run = static function (
         string $moment,
         Closure $Act,
         int $signal = SIGTERM,
         string $script = __FILE__,
         string $logFile = '/dev/null'
      ) use ($Launch, $Poll, $Teardown, $Settings): array {
         $port = Ports::reserve('udp');
         $bootFile = "{$Settings}/boots.{$port}";
         $workerFile = "{$Settings}/workers.{$port}";
         @unlink($bootFile);
         @unlink($workerFile);
         touch($bootFile);
         @chmod($bootFile, 0o666);
         touch($workerFile);
         @chmod($workerFile, 0o666);
         [$Process, $master] = $Launch($port, $moment, $signal, $bootFile, $workerFile, $script, $logFile);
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
            // @ This run's state inodes, by their literal prefix (a killed
            //   master never reached its teardown)
            foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
               if (str_starts_with((string) $file, "ReloadProbe.{$port}.")) {
                  @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
               }
            }
         }

         return [$observed, $clean];
      };

      // @ 1) Plain reload: fresh image and workers keep the launcher mask and -d options
      $Reload = $Run('', static function (mixed $Process, int $port, int $master, array $Served) use ($Poll, $Blocked, $End, $Settings): array {
         file_put_contents("{$Settings}/probe.ini", "serialize_precision = 6\nprecision = 6\n");
         posix_kill($master, SIGUSR2);
         $After = $Poll($port, static fn (array $Data): bool => $Data['pid'] !== $Served['pid'], 10.0);
         // ! The reloaded master may still be inside its start transaction
         //   (every signal blocked) on a loaded host: read until it settles
         $settled = hrtime(true) + 10_000_000_000;
         $Mask = $Blocked($master);
         while ($Mask !== [SIGWINCH] && hrtime(true) < $settled) {
            usleep(10_000);
            $Mask = $Blocked($master);
         }
         // @ The reloaded master still answers SIGTERM.
         posix_kill($master, SIGTERM);

         return [
            'worker mask before' => $Served['mask'],
            'reloaded worker mask' => $After['mask'] ?? null,
            'reloaded master mask' => $Mask,
            'the -d of the launch and the php.ini of the moment' => [$Served['settings'], $After['settings'] ?? null],
            'reloaded master on SIGTERM' => $End($Process, $port, $After['pid'] ?? 0),
         ];
      });

      // @ 2) Stop signals around and across exec — queued, before, during, after, and boot-window.
      //   Includes SIGINT, SIGHUP, SIGQUIT in `during` (proving boots === 1, stopped before exec)
      //   and SIGINT in `after` (proving RELOAD_HOLD covers every stop signal, not SIGTERM alone).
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

            return [$end, $boots, $workers];
         }, $sig);
      }

      // @ 3) TCP-102: a second SIGUSR2 arriving during the fresh image's boot
      //   (before start() installs handlers) stays pending instead of killing
      //   the process with signal 12, then triggers a clean third boot.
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
         $end = $End($Process, $port, $After['pid'] ?? 0);

         return [
            'boots' => $boots,
            'running' => $running,
            'served' => $After !== null && $After['mask'] === [SIGWINCH],
            'stopped' => $end,
         ];
      });

      // @ 4) TEST-18(1): an aborted reload (launch script deleted) clears
      //   reloadPending so it logs `Reload aborted` once instead of spinning,
      //   and the same worker keeps serving.
      $copy = "{$Settings}/ephemeral-probe.php";
      $abortLog = "{$Settings}/abort.log";
      copy(__FILE__, $copy);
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
         // ! Give the master loop several turns to catch a missing reloadPending reset
         usleep(400_000);
         $After = $Poll($port, static fn (array $Data): bool => true, 3.0);
         $aborts = substr_count((string) @file_get_contents($abortLog), 'Reload aborted:');
         posix_kill($master, SIGTERM);
         $end = $End($Process, $port, 0);

         return [
            'same worker' => ($After['pid'] ?? 0) === $Served['pid'],
            'aborts' => $aborts,
            'stopped' => $end,
         ];
      }, SIGTERM, $copy, $abortLog);
      @unlink($copy);
      @unlink($abortLog);

      // @ 5) TEST-18(2): gauge() returns 0 when reloadPending is set, and
      //   500_000 when idle with unchanged worker PIDs.
      $Server = new UDP_Server_CLI(Modes::Test);
      $Gauge = Closure::bind(
         static function (UDP_Server_CLI $Server): array {
            $PIDs = $Server->Process->Children->PIDs;
            $Server->reloadPending = false;
            $idle = $Server->gauge($PIDs);
            $Server->reloadPending = true;
            $pending = $Server->gauge($PIDs);
            $Server->reloadPending = false;

            return ['idle' => $idle, 'pending' => $pending];
         },
         null,
         UDP_Server_CLI::class
      );
      $Gauged = $Gauge($Server);

      fclose($Client);
      @unlink("{$Settings}/probe.ini");
      @rmdir($Settings);

      yield new Assertion(description: 'reload re-execs under the launcher mask, never the one it holds the signals with, and with the -d of the launch')
         ->expect($Reload, Op::Identical, [
            [
               'worker mask before' => [SIGWINCH],
               'reloaded worker mask' => [SIGWINCH],
               'reloaded master mask' => [SIGWINCH],
               'the -d of the launch and the php.ini of the moment' => ['7 5', '7 6'],
               'reloaded master on SIGTERM' => 'exit 0',
            ],
            true,
         ])
         ->assert();

      yield new Assertion(description: 'every stop signal around and across a reload ends the master cleanly without forking a fresh worker')
         ->expect($Stops, Op::Identical, [
            'queued' => [['exit 0', 1, 1], true],
            'before' => [['exit 0', 1, 1], true],
            'during-term' => [['exit 0', 1, 1], true],
            'during-int' => [['exit 0', 1, 1], true],
            'during-hup' => [['exit 0', 1, 1], true],
            'during-quit' => [['exit 0', 1, 1], true],
            'after-term' => [['exit 0', 2, 1], true],
            'after-int' => [['exit 0', 2, 1], true],
            'boot-term' => [['exit 0', 2, 1], true],
         ])
         ->assert();

      yield new Assertion(description: 'a second SIGUSR2 arriving during fresh-image boot stays pending and triggers a clean reload instead of killing the server')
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

      yield new Assertion(description: 'an aborted reload clears reloadPending (one abort log, same worker keeps serving) and gauge() yields 0 while a reload is pending')
         ->expect([$Aborted, $Gauged], Op::Identical, [
            [
               [
                  'same worker' => true,
                  'aborts' => 1,
                  'stopped' => 'exit 0',
               ],
               true,
            ],
            [
               'idle' => 500_000,
               'pending' => 0,
            ],
         ])
         ->assert();
   }),
);
