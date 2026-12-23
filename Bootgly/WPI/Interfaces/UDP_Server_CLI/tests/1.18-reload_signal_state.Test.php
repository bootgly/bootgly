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
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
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
   if (realpath("{$root}/autoboot.php") === false || $port < 1024 || $port > 65535) {
      exit(2);
   }
   // ? First launch only — the replayed image already leads its session and
   //   must run under whatever mask reload() handed it (never re-applied,
   //   or the replay would mask the very inheritance under test).
   $session = @posix_setsid();
   if ($session !== false && $session !== -1) {
      // @ The launcher's own mask: every worker serves under exactly this.
      pcntl_sigprocmask(SIG_SETMASK, [SIGWINCH]);
   }

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";
   Display::show(Display::NONE);

   // ! A spec-only class: its state inodes are this spec's alone to remove.
   //   It sends its reloading master a SIGTERM at one exact moment, which no
   //   signal sent from outside can hit
   final class ReloadProbe extends UDP_Server_CLI
   {
      /**
       * When the SIGTERM comes: `before` reload() holds the signals, `during`
       * its teardown or `after` its last look for a stop.
       */
      public static string $moment = '';
      /** Whether this image took a SIGUSR2. */
      private bool $asked = false;


      public static function boot (mixed $Environment): void
      {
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
            posix_kill(posix_getpid(), SIGTERM);
         }

         parent::revive();
      }
      protected function reload (): void
      {
         // @ pcntl_exec() converts its arguments after all that reload() does
         if (self::$moment === 'after') {
            self::$argv[] = new class {
               public function __toString (): string
               {
                  posix_kill(posix_getpid(), SIGTERM);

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
            posix_kill(posix_getppid(), SIGTERM);
         }

         parent::stop();
      }
   }

   ReloadProbe::$moment = $moment;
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
   description: 'A reloaded UDP master and its workers keep the launcher signal mask and the PHP options of the launch, and no stop is lost around the reload',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || is_readable('/proc/self/status') === false,
   test: new Assertions(Case: function (): Generator {
      /**
       * A free loopback UDP port below the ephemeral range: no socket bound to
       * port 0, here or in another process, takes it before the server does.
       */
      $Reserve = static function (): int {
         do {
            $port = random_int(20_000, 32_000);
            $Socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            $free = @socket_bind($Socket, '127.0.0.1', $port);
            socket_close($Socket);
         } while ($free === false);

         return $port;
      };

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
      /** Launch the embedded probe on $port: [process, master PID]. */
      $Launch = static function (int $port, string $moment) use ($Environment): array {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'serialize_precision=7', __FILE__, '--udp-reload-probe', BOOTGLY_ROOT_BASE, (string) $port, $moment],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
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
            if ($Poll($port, static fn (array $Data): bool => $Data['pid'] !== $PID, 0.0) !== null) {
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
      $Run = static function (string $moment, Closure $Act) use ($Reserve, $Launch, $Poll, $Teardown): array {
         $port = $Reserve();
         [$Process, $master] = $Launch($port, $moment);
         try {
            $Served = $Poll($port, static fn (array $Data): bool => true, 10.0);
            $observed = $Served === null ? 'never served' : $Act($Process, $port, $master, $Served);
         }
         finally {
            $clean = $Teardown($Process, $master);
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

      // @ A plain reload: the fresh image and its workers keep the launcher mask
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

      // @ A stop is honoured whenever it comes around the reload — never left
      //   in a queue that the exec discards. `queued`: the master, frozen
      //   until both signals are pending, takes them in one dispatch
      $Stops = [];
      foreach (['queued', 'before', 'during', 'after'] as $moment) {
         $Stops[$moment] = $Run($moment, static function (mixed $Process, int $port, int $master, array $Served) use ($moment, $End): string {
            if ($moment === 'queued') {
               posix_kill($master, SIGSTOP);
            }
            posix_kill($master, SIGUSR2);
            if ($moment === 'queued') {
               posix_kill($master, SIGTERM);
               posix_kill($master, SIGCONT);
            }

            return $End($Process, $port, $Served['pid']);
         });
      }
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

      yield new Assertion(description: 'a stop caught with the reload, before it holds the signals, during its teardown or after its last look ends the master')
         ->expect($Stops, Op::Identical, [
            'queued' => ['exit 0', true],
            'before' => ['exit 0', true],
            'during' => ['exit 0', true],
            // ! Past that look nothing of this image runs again: the default
            //   action ends the PID the fresh image would have kept
            'after' => ['signal ' . SIGTERM, true],
         ])
         ->assert();
   }),
);
