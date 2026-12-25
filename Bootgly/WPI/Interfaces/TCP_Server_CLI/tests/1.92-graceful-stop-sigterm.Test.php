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
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--tcp-stop-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $port = (int) ($_SERVER['argv'][3] ?? 0);
   $stopTimeout = (int) ($_SERVER['argv'][4] ?? 5);
   $workers = max(1, (int) ($_SERVER['argv'][5] ?? 1));
   $drainTimeout = max(1, (int) ($_SERVER['argv'][6] ?? 30));
   $tickWindow = (int) ($_SERVER['argv'][7] ?? 0);
   $onStoppedSignal = (int) ($_SERVER['argv'][8] ?? 0);
   if (realpath("{$root}/autoboot.php") === false || $port < 1024 || $port > 65535) {
      exit(2);
   }
   @posix_setsid();
   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";
   Display::show(Display::NONE);

   TCP_Server_CLI::$stopTimeout = $stopTimeout;
   TCP_Server_CLI::$drainTimeout = $drainTimeout;

   if ($tickWindow > 0) {
      final class SlowTickStopProbe extends HTTP_Server_CLI
      {
         // * Data
         public static int $sleepMs = 0;

         protected function tick (): void
         {
            parent::tick();
            if (self::$sleepMs > 0) {
               $end = hrtime(true) + self::$sleepMs * 1_000_000;
               while (hrtime(true) < $end) {
                  usleep(10_000);
               }
            }
         }
      }
      SlowTickStopProbe::$sleepMs = $tickWindow;
      $Server = new SlowTickStopProbe(Modes::Foreground);
   }
   else {
      $Server = new HTTP_Server_CLI(Modes::Foreground);
   }
   $Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: $workers));
   if ($onStoppedSignal > 0) {
      $Server->on(Events::ServerStopped, static function () use ($onStoppedSignal): void {
         posix_kill(posix_getpid(), $onStoppedSignal);
      });
   }
   $Server->on(Events::RequestReceived, static function (Request $Request, Response $Response): Response {
      $path = explode('?', $Request->URI)[0];
      $PID = (string) getmypid();
      if ($path === '/defer') {
         return $Response->defer(static function (Response $Deferred) use ($PID): void {
            $until = hrtime(true) + 700_000_000;
            while (hrtime(true) < $until) {
               usleep(5_000);
               $Deferred->wait();
            }
            $Deferred(body: "deferred {$PID}");
         });
      }
      if ($path === '/defer-long') {
         return $Response->defer(static function (Response $Deferred) use ($PID): void {
            $until = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $until) {
               usleep(10_000);
               $Deferred->wait();
            }
            $Deferred(body: "long {$PID}");
         });
      }
      if ($path === '/download') {
         return $Response(body: str_repeat('d', 4_000_000));
      }

      return $Response(body: "ok {$PID}");
   });
   $Server->start();
   exit(0);
}


return new Test(
   description: 'SIGTERM gracefully drains in-flight requests up to stopTimeout (default 5 s), rejects new connections meanwhile, bounds stuck requests, and escalates immediately on a second SIGTERM, SIGINT, or stopTimeout = 0',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Get = static fn (string $path, string $conn = 'close'): string =>
         "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: {$conn}\r\n\r\n";

      $Run = static function (
         int $stopTimeout,
         Closure $Act,
         int $workers = 1,
         int $drainTimeout = 30,
         int $tickWindow = 0,
         int $onStoppedSignal = 0
      ) use ($Get): array {
         $port = Ports::reserve('tcp');
         $Process = proc_open(
            [
               PHP_BINARY,
               '-d',
               'opcache.jit=0',
               __FILE__,
               '--tcp-stop-probe',
               BOOTGLY_ROOT_BASE,
               (string) $port,
               (string) $stopTimeout,
               (string) $workers,
               (string) $drainTimeout,
               (string) $tickWindow,
               (string) $onStoppedSignal,
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         try {
            $ready = false;
            $deadline = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $deadline) {
               $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.3);
               if ($Client !== false) {
                  stream_set_timeout($Client, 1);
                  @fwrite($Client, $Get('/'));
                  $reply = (string) @stream_get_contents($Client);
                  fclose($Client);
                  if (str_contains($reply, '200 OK')) {
                     $ready = true;
                     break;
                  }
               }
               usleep(20_000);
            }
            $result = $ready ? $Act($Process, $port, $master) : ['error' => 'never served'];
         }
         finally {
            if ($master > 0) {
               posix_kill(-$master, SIGKILL);
            }
            if (is_resource($Process)) {
               proc_close($Process);
            }
            foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
               if (
                  str_starts_with((string) $file, "HTTP_Server_CLI.{$port}.")
                  || str_starts_with((string) $file, "SlowTickStopProbe.{$port}.")
               ) {
                  @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
               }
            }
         }

         return $result;
      };

      $WaitExit = static function (mixed $Process, float $maxSeconds): array {
         $start = hrtime(true);
         $deadline = $start + (int) ($maxSeconds * 1e9);
         while (hrtime(true) < $deadline) {
            $Status = proc_get_status($Process);
            if ($Status['running'] === false) {
               return [
                  'exited' => true,
                  'code' => $Status['signaled'] ? -$Status['termsig'] : $Status['exitcode'],
                  'elapsed' => (hrtime(true) - $start) / 1e9,
               ];
            }
            usleep(15_000);
         }

         return ['exited' => false, 'code' => -999, 'elapsed' => (hrtime(true) - $start) / 1e9];
      };

      // @ 1) SIGTERM drains an in-flight deferred response + download while closing idle keep-alive
      //   and refusing new connections immediately
      $Graceful = $Run(5, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         // # Open an idle keep-alive connection (must be shed by server without holding shutdown)
         $Idle = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Idle, 2);
         fwrite($Idle, $Get('/', 'keep-alive'));
         fread($Idle, 1024);

         // # Start an in-flight deferred request
         $Defer = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Defer, 5);
         fwrite($Defer, $Get('/defer'));

         // # Start a 4 MB download (withhold read briefly so it parks in flight)
         $Down = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Down, 5);
         fwrite($Down, $Get('/download'));
         usleep(150_000);

         $start = hrtime(true);
         posix_kill($master, SIGTERM);
         usleep(150_000);

         // # New connections must be refused immediately while workers drain
         $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 0.2);
         $newRefused = $Probe === false;
         if (is_resource($Probe)) {
            fclose($Probe);
         }

         $downData = (string) @stream_get_contents($Down);
         $deferData = (string) @stream_get_contents($Defer);
         fclose($Down);
         fclose($Defer);

         // ! Keep $Idle open until AFTER server exit so we prove HTTP_Server_CLI::shed() closed it
         $exit = $WaitExit($Process, 6.0);
         $total = (hrtime(true) - $start) / 1e9;
         stream_set_timeout($Idle, 0, 100_000);
         $idleRest = (string) @fread($Idle, 16);
         $idleClosed = $idleRest === '' && feof($Idle);
         fclose($Idle);

         return [
            'defer ok' => str_contains($deferData, '200 OK') && str_contains($deferData, 'deferred '),
            'download ok' => str_contains($downData, '200 OK') && str_contains($downData, str_repeat('d', 1024))
               && strlen(substr($downData, (int) strpos($downData, "\r\n\r\n") + 4)) === 4_000_000,
            'idle shed' => $idleClosed,
            'new refused' => $newRefused,
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'fast enough' => $total < 3.0,
         ];
      });

      // @ 2) A request exceeding stopTimeout (2 s) is cut at the budget and exits 0
      //   (bound < 3.0 s fails deterministically if SIGINT escalation falls back to 2 s SIGKILL)
      $Bounded = $Run(2, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Client, 6);
         fwrite($Client, $Get('/defer-long'));
         usleep(150_000);

         $start = hrtime(true);
         posix_kill($master, SIGTERM);
         $body = (string) @stream_get_contents($Client);
         fclose($Client);
         $exit = $WaitExit($Process, 6.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'cut' => $body === '',
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'within budget' => $total >= 1.8 && $total < 3.0,
         ];
      });

      // @ 3) Second SIGTERM, SIGINT, SIGHUP, and SIGQUIT during drain all cut the wait short immediately
      //   (bound < 1.2 s after 0.25 s pause catches any 2 s SIGKILL fallback or ignored SIGHUP/SIGQUIT)
      $Escalations = [];
      foreach ([
         'second-sigterm' => SIGTERM,
         'sigint-during-drain' => SIGINT,
         'sighup-during-drain' => SIGHUP,
         'sigquit-during-drain' => SIGQUIT,
      ] as $label => $second) {
         $Escalations[$label] = $Run(10, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit, $second): array {
            $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
            stream_set_timeout($Client, 6);
            fwrite($Client, $Get('/defer-long'));
            usleep(150_000);

            $start = hrtime(true);
            posix_kill($master, SIGTERM);
            usleep(250_000);
            posix_kill($master, $second);
            $body = (string) @stream_get_contents($Client);
            fclose($Client);
            $exit = $WaitExit($Process, 4.0);
            $total = (hrtime(true) - $start) / 1e9;

            return [
               'cut' => $body === '',
               'exited 0' => $exit['exited'] && $exit['code'] === 0,
               'immediate' => $total < 1.2,
            ];
         });
      }

      // @ 3b) Queued [SIGTERM, SIGINT] and [SIGTERM, SIGTERM] in PCNTL_G before
      //   pcntl_signal_dispatch(), plus a 2nd SIGTERM raised during onServerStopped
      //   (right before finish()'s SIG_BLOCK + pcntl_signal_dispatch()) all
      //   escalate immediately instead of blocking for stopTimeout.
      $QueuedEscalations = [];
      foreach (['queued-term-int' => SIGINT, 'queued-term-term' => SIGTERM] as $label => $second) {
         $QueuedEscalations[$label] = $Run(5, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit, $second): array {
            $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
            stream_set_timeout($Client, 6);
            fwrite($Client, $Get('/defer-long'));
            usleep(150_000);

            $start = hrtime(true);
            posix_kill($master, SIGTERM);
            usleep(25_000);
            posix_kill($master, $second);
            $body = (string) @stream_get_contents($Client);
            fclose($Client);
            $exit = $WaitExit($Process, 4.0);
            $total = (hrtime(true) - $start) / 1e9;

            return [
               'cut' => $body === '',
               'exited 0' => $exit['exited'] && $exit['code'] === 0,
               'immediate' => $total < 1.5,
            ];
         }, tickWindow: 300);
      }
      $QueuedEscalations['on-stopped-term'] = $Run(5, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Client, 6);
         fwrite($Client, $Get('/defer-long'));
         usleep(150_000);

         $start = hrtime(true);
         posix_kill($master, SIGTERM);
         $body = (string) @stream_get_contents($Client);
         fclose($Client);
         $exit = $WaitExit($Process, 4.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'cut' => $body === '',
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'immediate' => $total < 1.5,
         ];
      }, onStoppedSignal: SIGTERM);

      // @ 4) Direct SIGINT and stopTimeout = 0 are immediate fast shutdowns
      $Fast = [];
      foreach (['sigint' => [5, SIGINT], 'disabled' => [0, SIGTERM]] as $label => [$budget, $signal]) {
         $Fast[$label] = $Run($budget, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit, $signal): array {
            $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
            stream_set_timeout($Client, 4);
            fwrite($Client, $Get('/defer'));
            usleep(150_000);

            $start = hrtime(true);
            posix_kill($master, $signal);
            $body = (string) @stream_get_contents($Client);
            fclose($Client);
            $exit = $WaitExit($Process, 4.0);
            $total = (hrtime(true) - $start) / 1e9;

            return [
               'cut' => $body === '',
               'exited 0' => $exit['exited'] && $exit['code'] === 0,
               'immediate' => $total < 1.2,
            ];
         });
      }

      // @ 5) Process-group SIGTERM (`kill -TERM -<pgid>`, e.g. systemd
      //   KillMode=control-group) finishes in-flight requests, escalates on a
      //   second group SIGTERM, and exits cleanly with 4 idle workers.
      $GroupGraceful = $Run(5, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         $Defer = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Defer, 5);
         fwrite($Defer, $Get('/defer'));
         usleep(150_000);

         $start = hrtime(true);
         posix_kill(-$master, SIGTERM);
         usleep(100_000);

         $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 0.2);
         $newRefused = $Probe === false;
         if (is_resource($Probe)) {
            fclose($Probe);
         }

         $deferData = (string) @stream_get_contents($Defer);
         fclose($Defer);
         $exit = $WaitExit($Process, 6.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'defer ok' => str_contains($deferData, '200 OK') && str_contains($deferData, 'deferred '),
            'new refused' => $newRefused,
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'fast enough' => $total < 3.0,
         ];
      });

      $GroupSecond = $Run(10, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Client, 6);
         fwrite($Client, $Get('/defer-long'));
         usleep(150_000);

         $start = hrtime(true);
         posix_kill(-$master, SIGTERM);
         usleep(250_000);
         posix_kill(-$master, SIGTERM);
         $body = (string) @stream_get_contents($Client);
         fclose($Client);
         $exit = $WaitExit($Process, 4.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'cut' => $body === '',
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'immediate' => $total < 1.2,
         ];
      });

      $GroupIdle = $Run(5, static function (mixed $Process, int $port, int $master) use ($WaitExit): array {
         $start = hrtime(true);
         posix_kill(-$master, SIGTERM);
         $exit = $WaitExit($Process, 4.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'fast' => $total < 1.5,
         ];
      }, workers: 4);

      // @ 6) Reload drain interrupted by SIGINT (immediate), SIGTERM (clamped to
      //   stopTimeout=2 while closing listeners immediately), and SIGTERM + 2nd SIGTERM
      $ReloadInterrupt = [];
      foreach (['reload-int' => SIGINT, 'reload-term' => SIGTERM] as $label => $stopSig) {
         $ReloadInterrupt[$label] = $Run(2, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit, $stopSig): array {
            $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
            stream_set_timeout($Client, 6);
            fwrite($Client, $Get('/defer-long'));
            usleep(150_000);

            posix_kill($master, SIGUSR2);
            usleep(250_000);
            $start = hrtime(true);
            posix_kill($master, $stopSig);
            $newRefused = true;
            if ($stopSig === SIGTERM) {
               usleep(150_000);
               $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $pc, $pm, 0.2);
               $newRefused = $Probe === false;
               if (is_resource($Probe)) {
                  fclose($Probe);
               }
            }
            $body = (string) @stream_get_contents($Client);
            fclose($Client);
            $exit = $WaitExit($Process, 6.0);
            $total = (hrtime(true) - $start) / 1e9;

            return [
               'cut' => $body === '',
               'new refused' => $newRefused,
               'exited 0' => $exit['exited'] && $exit['code'] === 0,
               'bounded' => $stopSig === SIGINT
                  ? $total < 1.2
                  : ($total >= 1.7 && $total < 3.2),
            ];
         }, drainTimeout: 10);
      }
      $ReloadInterrupt['reload-term-term'] = $Run(5, static function (mixed $Process, int $port, int $master) use ($Get, $WaitExit): array {
         $Client = stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 2);
         stream_set_timeout($Client, 6);
         fwrite($Client, $Get('/defer-long'));
         usleep(150_000);

         posix_kill($master, SIGUSR2);
         usleep(250_000);
         $start = hrtime(true);
         posix_kill($master, SIGTERM);
         usleep(250_000);
         posix_kill($master, SIGTERM);
         $body = (string) @stream_get_contents($Client);
         fclose($Client);
         $exit = $WaitExit($Process, 4.0);
         $total = (hrtime(true) - $start) / 1e9;

         return [
            'cut' => $body === '',
            'new refused' => true,
            'exited 0' => $exit['exited'] && $exit['code'] === 0,
            'bounded' => $total < 1.2,
         ];
      }, drainTimeout: 10);

      // @ 7) Unit pins:
      //   - Neither finish() nor reload() ever sends SIGQUIT to workers (avoids
      //     zend_signal_deactivate() core dumps).
      //   - Re-entering drain() on an already-draining recycling worker with a
      //     shorter drainBudget tightens drainDeadline, flips $reloading = true,
      //     cancels the 1 s recycle timer, and re-arms at DRAIN_INTERVAL (0.25 s).
      $source = (string) file_get_contents(BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Interfaces/TCP_Server_CLI.php');
      $MethodCode = static function (string $name) use ($source): string {
         $pos = strpos($source, "function {$name} (");
         if ($pos === false) {
            return '';
         }
         $brace = strpos($source, '{', $pos);
         if ($brace === false) {
            return '';
         }
         $depth = 0;
         $len = strlen($source);
         $body = '';
         for ($i = $brace; $i < $len; $i++) {
            if ($source[$i] === '{') {
               $depth++;
            }
            else if ($source[$i] === '}') {
               $depth--;
               if ($depth === 0) {
                  $body = substr($source, $brace, $i - $brace + 1);
                  break;
               }
            }
         }
         $code = '';
         foreach (token_get_all("<?php {$body}") as $Token) {
            if (is_array($Token)) {
               if ($Token[0] === T_COMMENT || $Token[0] === T_DOC_COMMENT || $Token[0] === T_OPEN_TAG) {
                  continue;
               }
               $code .= $Token[1];
            }
            else {
               $code .= $Token;
            }
         }

         return $code;
      };
      $noSigquitInFinish = str_contains($MethodCode('finish'), 'SIGQUIT') === false;
      $noSigquitInReload = str_contains($MethodCode('reload'), 'SIGQUIT') === false
         && str_contains($MethodCode('reload'), 'SIGUSR2');

      $SavedEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $SavedPeers = Connections::$Connections;
      $SavedRecycling = TCP_Server_CLI::$recycling;
      $SavedDraining = TCP_Server_CLI::$draining;
      $SavedDrainTimeout = TCP_Server_CLI::$drainTimeout;
      $Tighten = [];
      try {
         $Loop = new class extends Select {
            /** @var list<float> */
            public array $repeats = [];
            /** @var list<int> */
            public array $cancelled = [];
            public int $defers = 0;
            private int $nextId = 1;

            public function __construct ()
            {
            }
            public function defer (float|int $deadline, Closure $Callback): int
            {
               $this->defers++;

               return $this->nextId++;
            }
            public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int
            {
               $this->repeats[] = $interval;

               return $this->nextId++;
            }
            public function cancel (int $ID): bool
            {
               $this->cancelled[] = $ID;

               return true;
            }
         };
         $Worker = new class extends TCP_Server_CLI {
            public function __construct ()
            {
            }
         };
         $Proc = new Process('DrainTightenUnit', (string) getmypid());
         Closure::bind(function (): void {
            $this->master = posix_getppid();
         }, $Proc, Process::class)();
         Closure::bind(function (Process $P): void {
            $this->Process = $P;
         }, $Worker, TCP_Server_CLI::class)($Proc);
         $Dummy = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
         $Dummy->decoded = null;
         Connections::$Connections = [1 => $Dummy];
         TCP_Server_CLI::$Event = $Loop;
         TCP_Server_CLI::$recycling = true;
         TCP_Server_CLI::$draining = false;
         TCP_Server_CLI::$drainTimeout = 30;

         $Tighten = Closure::bind(function () use ($Loop): array {
            $this->drain();
            $initialDeadline = $this->drainDeadline;
            $initialReloading = $this->reloading;
            $initialTimer = $this->drainTimer;
            $this->drainBudget = 2;
            $this->drain();
            $tightenedDeadline = $this->drainDeadline;
            // 3rd re-entry must be idempotent (no duplicate timer cancel / defer / repeat)
            $this->drain();
            $idempotent = $Loop->cancelled === [$initialTimer]
               && $Loop->defers === 1
               && $Loop->repeats === [1.0, 0.25];

            // Re-entry with expired deadline breaks the loop immediately
            $Loop->loop = true;
            $this->drainDeadline = (int) hrtime(true) - 1;
            $this->drain();
            $expiredBreaks = $Loop->loop === false;

            // Re-entry with empty connections breaks the loop immediately
            $Loop->loop = true;
            $this->drainDeadline = (int) hrtime(true) + 10_000_000_000;
            Connections::$Connections = [];
            $this->drain();
            $emptyBreaks = $Loop->loop === false;

            return [
               'initially recycling (not reloading)' => $initialReloading === false,
               'upgraded to reloading' => $this->reloading === true,
               'deadline tightened' => $tightenedDeadline < $initialDeadline - 20_000_000_000,
               'old 1 s timer cancelled' => $Loop->cancelled === [$initialTimer],
               'immediate pass deferred' => $Loop->defers === 1,
               'intervals upgraded 1.0 -> 0.25' => $Loop->repeats === [1.0, 0.25],
               '3rd re-entry idempotent' => $idempotent,
               'expired re-entry breaks loop' => $expiredBreaks,
               'empty re-entry breaks loop' => $emptyBreaks,
            ];
         }, $Worker, TCP_Server_CLI::class)();
      }
      finally {
         Connections::$Connections = $SavedPeers;
         TCP_Server_CLI::$recycling = $SavedRecycling;
         TCP_Server_CLI::$draining = $SavedDraining;
         TCP_Server_CLI::$drainTimeout = $SavedDrainTimeout;
         if ($SavedEvent !== null) {
            TCP_Server_CLI::$Event = $SavedEvent;
         }
      }

      yield new Assertion(description: 'default stopTimeout is 5 seconds, comfortably below docker stop (10 s)')
         ->expect(TCP_Server_CLI::$stopTimeout, Op::Identical, 5)
         ->assert();

      yield new Assertion(description: 'SIGTERM finishes in-flight deferred and download responses, sheds idle keep-alive, and refuses new connections')
         ->expect($Graceful, Op::Identical, [
            'defer ok' => true,
            'download ok' => true,
            'idle shed' => true,
            'new refused' => true,
            'exited 0' => true,
            'fast enough' => true,
         ])
         ->assert();

      yield new Assertion(description: 'a request exceeding stopTimeout is cut when the budget expires (via SIGINT, not 2 s SIGKILL) and exits 0')
         ->expect($Bounded, Op::Identical, [
            'cut' => true,
            'exited 0' => true,
            'within budget' => true,
         ])
         ->assert();

      yield new Assertion(description: 'a second SIGTERM, SIGINT, SIGHUP, or SIGQUIT during drain or queued in PCNTL_G / onServerStopped cuts the drain short immediately')
         ->expect([$Escalations, $QueuedEscalations], Op::Identical, [
            [
               'second-sigterm' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
               'sigint-during-drain' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
               'sighup-during-drain' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
               'sigquit-during-drain' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
            ],
            [
               'queued-term-int' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
               'queued-term-term' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
               'on-stopped-term' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
            ],
         ])
         ->assert();

      yield new Assertion(description: 'direct SIGINT and stopTimeout = 0 keep immediate fast shutdown')
         ->expect($Fast, Op::Identical, [
            'sigint' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
            'disabled' => ['cut' => true, 'exited 0' => true, 'immediate' => true],
         ])
         ->assert();

      yield new Assertion(description: 'process-group SIGTERM drains in-flight requests, escalates on a second group SIGTERM, and exits cleanly when idle')
         ->expect([$GroupGraceful, $GroupSecond, $GroupIdle], Op::Identical, [
            ['defer ok' => true, 'new refused' => true, 'exited 0' => true, 'fast enough' => true],
            ['cut' => true, 'exited 0' => true, 'immediate' => true],
            ['exited 0' => true, 'fast' => true],
         ])
         ->assert();

      yield new Assertion(description: 'reload drain honours SIGINT immediately, clamps SIGTERM to stopTimeout while closing listeners, and escalates on a second SIGTERM')
         ->expect($ReloadInterrupt, Op::Identical, [
            'reload-int' => ['cut' => true, 'new refused' => true, 'exited 0' => true, 'bounded' => true],
            'reload-term' => ['cut' => true, 'new refused' => true, 'exited 0' => true, 'bounded' => true],
            'reload-term-term' => ['cut' => true, 'new refused' => true, 'exited 0' => true, 'bounded' => true],
         ])
         ->assert();

      yield new Assertion(description: 'finish() and reload() never send SIGQUIT to workers, and SIGTERM re-entry tightens drainDeadline, upgrades the 1 s recycle timer to 0.25 s idempotently, and breaks on empty/expired state')
         ->expect([$noSigquitInFinish, $noSigquitInReload, $Tighten], Op::Identical, [
            true,
            true,
            [
               'initially recycling (not reloading)' => true,
               'upgraded to reloading' => true,
               'deadline tightened' => true,
               'old 1 s timer cancelled' => true,
               'immediate pass deferred' => true,
               'intervals upgraded 1.0 -> 0.25' => true,
               '3rd re-entry idempotent' => true,
               'expired re-entry breaks loop' => true,
               'empty re-entry breaks loop' => true,
            ],
         ])
         ->assert();
   }),
);
