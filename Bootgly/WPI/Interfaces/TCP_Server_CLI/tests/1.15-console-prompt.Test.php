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
 * The Interactive prompt never blocks the master's supervision: worker deaths
 * are reforked and stop/resume signals are honoured without a keystroke — on
 * libedit and on GNU readline — Ctrl-D stops, TAB completes, and a
 * non-terminal stdin is read as plain lines instead of being spun on.
 *
 * A turn that reforks ends with a save of the process state, which takes as
 * long as the disk does, and the master answers nothing meanwhile. So each
 * step below waits for what the master did, and "at once" is timed from the
 * end of that turn. The signals leg makes every such save take 0.6 s.
 */
return new Test(
   description: 'TCP-29, TCP-30: the Interactive prompt never spins on a non-terminal stdin, executes piped lines and survives TAB',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || is_dir('/proc/self/task') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('CONSOLE_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;

final class ConsoleProbe extends TCP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }

   public function instance ()
   {
      // @ One line per worker boot; an armed boot fails, as a refused socket would
      $arm = (string) getenv('CONSOLE_ARM');
      if ($arm !== '') {
         file_put_contents("{$arm}.boots", hrtime(true) . "\n", FILE_APPEND);
         clearstatcache();
         if (is_file($arm)) {
            exit(1);
         }
         file_put_contents("{$arm}.ready", "1\n", FILE_APPEND);
      }

      return parent::instance();
   }

   protected function publish (): void
   {
      // # A slow disk: like a flush, no signal cuts it short
      $until = hrtime(true) + (int) getenv('CONSOLE_FLUSH') * 1_000;
      while (($left = intdiv($until - hrtime(true), 1_000)) > 0) {
         usleep($left);
      }

      parent::publish();
   }
}

$Server = new ConsoleProbe(Modes::Interactive);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('CONSOLE_PORT'),
   workers: 4,
));
$Server->on(Events::DataReceive, static function (mixed ...$Arguments): string {
   return '';
});
$Server->start();
PHP;

      /** Live and zombie children of $master (Linux /proc). */
      $Children = static function (int $master): array {
         $Live = [];
         $Zombies = [];
         $raw = @file_get_contents("/proc/{$master}/task/{$master}/children");
         foreach (preg_split('/\s+/', trim((string) $raw)) ?: [] as $child) {
            $stat = $child === '' ? false : @file_get_contents("/proc/{$child}/stat");
            if (is_string($stat) === false) {
               continue;
            }
            $state = substr($stat, (int) strrpos($stat, ')') + 2, 1);
            $state === 'Z' ? $Zombies[] = (int) $child : $Live[] = (int) $child;
         }
         sort($Live);

         return [$Live, $Zombies];
      };
      /** CPU seconds (user + system) $PID used so far. */
      $CPU = static function (int $PID): float {
         $stat = (string) @file_get_contents("/proc/{$PID}/stat");
         $Fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

         return ((int) ($Fields[11] ?? 0) + (int) ($Fields[12] ?? 0)) / 100;
      };

      /**
       * Start one session-isolated console server on $stdio ('pty', 'null'
       * or 'pipe') and wait for its 4 workers.
       *
       * @return array{0:resource|false,1:array<int,resource>,2:int,3:int,4:string}
       */
      $Start = static function (string $stdio, array $Extra = []) use ($Script, $Children): array {
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }

         $Environment = (array) getenv();
         $Environment['CONSOLE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $Environment['CONSOLE_PORT'] = (string) $port;
         $Process = proc_open(
            [PHP_BINARY, '-r', $Script],
            match ($stdio) {
               'pty' => [0 => ['pty'], 1 => ['pty'], 2 => ['pty']],
               'pipe' => [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               default => [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            },
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Extra + $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         foreach ($Pipes as $index => $Pipe) {
            if ($index !== 0 || $stdio === 'pty') {
               stream_set_blocking($Pipe, false);
            }
         }

         $output = '';
         $deadline = hrtime(true) + 10_000_000_000;
         while (hrtime(true) < $deadline) {
            [$Live, $Zombies] = $Children($master);
            if (count($Live) === 4 && $Zombies === []) {
               break;
            }
            usleep(5_000);
         }

         return [$Process, $Pipes, $master, $port, $output];
      };
      /** Drain the server's output into $output. */
      $Drain = static function (array $Pipes, string &$output): void {
         foreach ([1, 2] as $index) {
            if (isSet($Pipes[$index]) === false || is_resource($Pipes[$index]) === false) {
               continue;
            }
            while (is_string($chunk = @fread($Pipes[$index], 65_536)) && $chunk !== '') {
               $output .= $chunk;
            }
         }
      };
      /** Whether $Condition holds within $seconds, draining meanwhile. */
      $Until = static function (callable $Condition, float $seconds, array $Pipes, string &$output) use ($Drain): bool {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain($Pipes, $output);
            if ($Condition()) {
               return true;
            }
            usleep(1_000);
         } while (hrtime(true) < $deadline);

         // ! Once more past the deadline: a pause of this runner is not the server's
         $Drain($Pipes, $output);

         return $Condition();
      };
      /** Whether the output after its first $mark bytes says $text within $seconds. */
      $Says = static function (string $text, int $mark, float $seconds, array $Pipes, string &$output) use ($Until): bool {
         return $Until(static function () use (&$output, $mark, $text): bool {
            return str_contains(substr($output, $mark), $text);
         }, $seconds, $Pipes, $output);
      };
      /** Whether the master process still runs. */
      $Running = static fn ($Process): bool => is_resource($Process) && proc_get_status($Process)['running'];
      /**
       * Whether a master told to stop at $mark bytes of output ends by itself:
       * its workers leave on their own SIGTERM, well under the 5 s after which
       * it kills them, then it exits 0 — once it cleaned its state, which takes
       * as long as the disk does.
       */
      $Stops = static function ($Process, int $mark, array $Pipes, string &$output) use ($Running, $Says, $Until): bool {
         return $Says('Stopping', $mark, 10.0, $Pipes, $output)
            && $Says('worker(s) stopped!', $mark, 3.0, $Pipes, $output)
            && $Until(static fn (): bool => $Running($Process) === false, 10.0, $Pipes, $output)
            && proc_get_status($Process)['exitcode'] === 0;
      };
      /** Whether the persisted state names a worker not in $Before: the turn that reforked it is over. */
      $Saved = static function (int $port, array $Before): bool {
         $JSON = (string) @file_get_contents(BOOTGLY_STORAGE_DIR . "pids/ConsoleProbe.{$port}.json");

         return array_diff((array) (json_decode($JSON, true)['workers'] ?? []), $Before) !== [];
      };
      /** The modes of the master's terminal, as `stty -a` lists them. */
      $Modes = static function (int $master): string {
         $terminal = (string) @readlink("/proc/{$master}/fd/0");
         $device = escapeshellarg($terminal);

         return $terminal === '' ? '' : (string) shell_exec("stty -F {$device} -a 2>/dev/null");
      };
      /** Evidence for a failure: where the master is held, its workers, and the end of its output. */
      $Look = static function (int $master, string $output) use ($Children): string {
         [$Live, $Zombies] = $Children($master);
         $stat = (string) @file_get_contents("/proc/{$master}/stat");
         $evidence = json_encode([
            'state' => substr($stat, (int) strrpos($stat, ')') + 2, 1),
            'held in' => (string) @file_get_contents("/proc/{$master}/wchan"),
            'live' => $Live,
            'zombies' => $Zombies,
            'output' => substr($output, -400),
         ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

         return "Failed — {$evidence}";
      };
      /** Tear the session group down and remove this run's state inodes. */
      $Finish = static function ($Process, array $Pipes, int $master, int $port): bool {
         if ($master > 0) {
            @posix_kill(-$master, SIGKILL);
         }
         foreach ($Pipes as $Pipe) {
            @fclose($Pipe);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 1_000_000_000;
         while ($master > 0 && @posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "ConsoleProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }

         return $master > 0 && @posix_kill(-$master, 0) === false;
      };

      // @ A non-terminal stdin at EOF: supervised headless, never spun on
      $Observed = [];
      [$Process, $Pipes, $master, $port, $output] = $Start('null');
      try {
         $Until(static fn (): bool => false, 0.5, $Pipes, $output);
         $spent = $CPU($master);
         $Until(static fn (): bool => false, 2.0, $Pipes, $output);
         $Observed['idle at EOF'] = $CPU($master) - $spent < 0.2;
         [$Before] = $Children($master);
         // ! Never PID 0: that is this runner's own process group
         $Before !== [] && posix_kill($Before[0], SIGKILL);
         $Observed['a death is reforked at EOF'] = $Until(static function () use ($Children, $master, $Before): bool {
            [$Live, $Zombies] = $Children($master);

            return count($Live) === 4 && $Zombies === [] && array_diff($Live, $Before) !== [];
         }, 1.5, $Pipes, $output);
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
      }
      yield new Assertion(
         description: 'with stdin at EOF (/dev/null) the master stays idle and keeps reforking',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'idle at EOF' => true,
            'a death is reforked at EOF' => true,
            'group clean' => true,
         ])
         ->assert();

      // @ Piped commands are executed, line by line
      $Observed = [];
      [$Process, $Pipes, $master, $port, $output] = $Start('pipe');
      try {
         fwrite($Pipes[0], "status\nstop\n");
         $Observed['piped stop exits 0'] = $Stops($Process, 0, $Pipes, $output);
         $Observed['piped status printed'] = str_contains($output, 'Worker #01');
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
      }
      yield new Assertion(
         description: 'piped status and stop are executed as lines',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'piped stop exits 0' => true,
            'piped status printed' => true,
            'group clean' => true,
         ])
         ->assert();

      // ? A pseudo-terminal
      try {
         $Probe = proc_open(['true'], [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $Ends);
         $terminal = is_resource($Probe) && proc_close($Probe) === 0;
      }
      catch (Throwable) {
         $terminal = false;
      }
      if ($terminal === false || function_exists('readline_callback_handler_install') === false) {
         yield (new Assertion(description: 'terminal legs: no pseudo-terminal or no readline here'))->skip();

         return;
      }

      // @ Terminal: worker deaths and stop/resume signals need no keystroke
      $Observed = [];
      [$Process, $Pipes, $master, $port, $output] = $Start('pty', ['CONSOLE_FLUSH' => '600000']);
      try {
         // ! Everything below happens under the armed prompt
         $Observed['the prompt is armed'] = $Says('>_: ', 0, 10.0, $Pipes, $output);

         // # Every worker killed 2 ms apart: the later deaths land inside the
         //   save that ends the first one's turn, and are reforked right after
         [$Before] = $Children($master);
         foreach ($Before as $PID) {
            posix_kill($PID, SIGKILL);
            usleep(2_000);
         }
         $Observed['a burst of deaths is reforked'] = $Until(static fn (): bool => $Saved($port, $Before), 10.0, $Pipes, $output)
            && $Until(static function () use ($Children, $master, $Before): bool {
               [$Live, $Zombies] = $Children($master);

               return count($Live) === 4 && $Zombies === [] && array_intersect($Live, $Before) === [];
            }, 0.4, $Pipes, $output);

         // # A worker reforked under the armed prompt exits through PHP: the
         //   operator's terminal stays in the prompt's raw mode
         [$Revived] = $Children($master);
         $Revived !== [] && posix_kill($Revived[0], SIGTERM);
         $Observed['a revived worker exiting keeps the terminal raw'] = $Until(static function () use ($Children, $master, $Revived): bool {
            [$Live, $Zombies] = $Children($master);

            return $Revived !== [] && in_array($Revived[0], [...$Live, ...$Zombies], true) === false;
         }, 10.0, $Pipes, $output) && str_contains($Modes($master), '-icanon');

         // # A resume after a typed pause: the pause is over once the prompt
         //   is back after it
         $mark = strlen($output);
         fwrite($Pipes[0], "pause\n");
         $paused = $Until(static function () use (&$output, $mark): bool {
            return preg_match('/Pausing.*>_: /s', substr($output, $mark)) === 1;
         }, 10.0, $Pipes, $output);
         $mark = strlen($output);
         posix_kill($master, SIGCONT);
         $Observed['SIGCONT resumes'] = $paused && $Says('Resuming', $mark, 1.5, $Pipes, $output);

         // # A stop that lands while the master reforks: inside the save that
         //   ends that turn, so it is due once the state names the replacement
         [$Before] = $Children($master);
         $Before !== [] && posix_kill($Before[0], SIGKILL);
         $replaced = $Until(static function () use ($Children, $master, $Before): bool {
            [$Live] = $Children($master);

            return array_diff($Live, $Before) !== [];
         }, 10.0, $Pipes, $output);
         $mark = strlen($output);
         posix_kill($master, SIGTERM);
         $Until(static function () use ($Saved, $port, $Before, &$output, $mark): bool {
            return $Saved($port, $Before) || str_contains(substr($output, $mark), 'Stopping');
         }, 10.0, $Pipes, $output);
         $Observed['a stop during a refork is answered at once'] = $replaced
            && $Says('Stopping', $mark, 0.4, $Pipes, $output);
         $Observed['a stop during a refork ends the master by itself'] = $Stops($Process, $mark, $Pipes, $output);
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
      }
      yield new Assertion(
         description: 'on a terminal, deaths are reforked and stop/resume signals are honoured without a keystroke',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'the prompt is armed' => true,
            'a burst of deaths is reforked' => true,
            'a revived worker exiting keeps the terminal raw' => true,
            'SIGCONT resumes' => true,
            'a stop during a refork is answered at once' => true,
            'a stop during a refork ends the master by itself' => true,
            'group clean' => true,
         ])
         ->assert();

      // @ Terminal: TAB completes in the prompt's scope; Ctrl-D stops
      $Observed = [];
      [$Process, $Pipes, $master, $port, $output] = $Start('pty');
      try {
         // ! Keys typed before the prompt is armed meet the kernel's own
         //   line discipline, which eats them: wait for the prompt
         $Observed['the prompt is armed'] = $Says('>_: ', 0, 10.0, $Pipes, $output);
         fwrite($Pipes[0], "\tsta\t");
         $Until(static fn (): bool => false, 0.5, $Pipes, $output);
         $Observed['TAB keeps the master'] = $Running($Process);
         // # A unique completion, then TAB on the empty word after it; then a
         //   regular-expression metacharacter in the completed text
         fwrite($Pipes[0], "\x15sto\t\t");
         $Until(static fn (): bool => false, 0.5, $Pipes, $output);
         fwrite($Pipes[0], "\x15s/\t");
         $Until(static fn (): bool => false, 0.5, $Pipes, $output);
         $Observed['TAB after a unique completion keeps the master'] = $Running($Process);
         // # TAB still completes: `hel` becomes `help`, run by Enter
         fwrite($Pipes[0], "\x15hel\t\n");
         $help = 'Stop the Server and all workers';
         $Observed['TAB completes a command'] = $Says($help, 0, 2.0, $Pipes, $output);
         $Observed['the prompt is back after it'] = $Says('>_: ', (int) strpos($output, $help), 10.0, $Pipes, $output);

         // # Ctrl-V makes libedit read the next key inside the call, with the
         //   terminal's own signal keys off meanwhile: a worker death then is
         //   reforked — never taken for a Ctrl-D. GNU readline never blocks in
         //   callback mode, and nothing tells when it took the key
         $libedit = readline_info('library_version') === 'EditLine wrapper';
         [$Before] = $Children($master);
         $mark = strlen($output);
         fwrite($Pipes[0], "\x16");
         $Observed['Ctrl-V is taken'] = $libedit
            ? $Until(static fn (): bool => str_contains($Modes($master), '-isig'), 10.0, $Pipes, $output)
            : $Until(static fn (): bool => false, 0.5, $Pipes, $output) === false;
         // ! The prompt still takes a read cut in its first 50 ms for a Ctrl-D,
         //   and stops the server: the death comes later than that
         usleep(100_000);
         // ! Never PID 0: that is this runner's own process group
         $Before !== [] && posix_kill($Before[0], SIGKILL);
         $Observed['a death after Ctrl-V is reforked, the master kept'] = $Until(static function () use ($Children, $master, $Before): bool {
            [$Live, $Zombies] = $Children($master);

            return count($Live) === 4 && $Zombies === [] && array_diff($Live, $Before) !== [];
         }, 2.0, $Pipes, $output) && $Running($Process);
         // ! On libedit the death ended the Ctrl-V and disarmed the prompt, which
         //   is back once the turn that reforks is over; elsewhere it stayed
         $Observed['the prompt is back after the refork'] = $libedit
            ? $Says('>_: ', $mark, 10.0, $Pipes, $output)
            : $Until(static fn (): bool => $Saved($port, $Before), 10.0, $Pipes, $output);

         // # Clear the line (Ctrl-U), then Ctrl-D on the empty line. GNU
         //   readline never blocks in callback mode, so its quoted-insert
         //   outlives the death and takes the first Ctrl-U literally: the
         //   second one clears the line there (a no-op on libedit)
         $mark = strlen($output);
         fwrite($Pipes[0], "\x15\x15\x04");
         $Observed['Ctrl-D stops with exit 0'] = $Stops($Process, $mark, $Pipes, $output);
         $Observed['Ctrl-D stopped the workers'] = str_contains($output, 'worker(s) stopped!');
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
      }
      yield new Assertion(
         description: 'on a terminal, TAB keeps the master and Ctrl-D stops it cleanly',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'the prompt is armed' => true,
            'TAB keeps the master' => true,
            'TAB after a unique completion keeps the master' => true,
            'TAB completes a command' => true,
            'the prompt is back after it' => true,
            'Ctrl-V is taken' => true,
            'a death after Ctrl-V is reforked, the master kept' => true,
            'the prompt is back after the refork' => true,
            'Ctrl-D stops with exit 0' => true,
            'Ctrl-D stopped the workers' => true,
            'group clean' => true,
         ])
         ->assert();

      // @ Terminal: a slot whose boots keep failing is backed off while the
      //   prompt idles — never spun on, never waiting for a keystroke — and
      //   serves again once its boot succeeds (TCP-24 behind the prompt)
      $Observed = [];
      $arm = BOOTGLY_STORAGE_DIR . 'console-arm-' . getmypid() . '-' . hrtime(true);
      [$Process, $Pipes, $master, $port, $output] = $Start('pty', ['CONSOLE_ARM' => $arm]);
      try {
         $Observed['the prompt is armed'] = $Says('>_: ', 0, 10.0, $Pipes, $output);
         // ! Every initial boot past its arm check first: a boot still before
         //   it would fail too and put a second slot in the crash loop
         $Ready = static fn (): int => count(@file("{$arm}.ready") ?: []);
         $Until(static fn (): bool => $Ready() >= 4, 5.0, $Pipes, $output);
         [$Before] = $Children($master);
         touch($arm);
         $since = (int) hrtime(true);
         $spent = $CPU($master);
         // ! Never PID 0: that is this runner's own process group
         $Before !== [] && posix_kill($Before[0], SIGKILL);
         /** The boots recorded since the slot lost its worker, up to $until. */
         $Boots = static fn (int $until): int => count(array_filter(
            @file("{$arm}.boots", FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line): bool => (int) $line >= $since && (int) $line <= $until
         ));
         // # The fourth boot is the first one backed off: awaited, for a slow
         //   host delays it. The spin is counted over the first 3 s
         $fourth = $Until(static fn (): bool => $Boots(PHP_INT_MAX) >= 4, 10.0, $Pipes, $output);
         $Until(static fn (): bool => hrtime(true) >= $since + 3_000_000_000, 3.0, $Pipes, $output);
         $Observed['backed off without a keystroke (a fourth boot, 7 at most in 3 s)'] = $fourth
            && $Boots($since + 3_000_000_000) <= 7;
         $Observed['idle while backing off'] = $CPU($master) - $spent < 0.3;
         @unlink($arm);
         // # A boot past the arm check, beside the three that never died
         $Observed['the slot serves again without a keystroke'] = $Until(static function () use ($Children, $master, $Ready): bool {
            [$Live, $Zombies] = $Children($master);

            return $Ready() >= 5 && count($Live) === 4 && $Zombies === [];
         }, 10.0, $Pipes, $output);
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
         @unlink($arm);
         @unlink("{$arm}.boots");
         @unlink("{$arm}.ready");
      }
      yield new Assertion(
         description: 'on a terminal, a slot whose boots keep failing is backed off without a spin or a keystroke',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'the prompt is armed' => true,
            'backed off without a keystroke (a fourth boot, 7 at most in 3 s)' => true,
            'idle while backing off' => true,
            'the slot serves again without a keystroke' => true,
            'group clean' => true,
         ])
         ->assert();

      // @ Terminal on GNU readline (preloaded): its blocking read restarts on
      //   every signal but SIGHUP/SIGTERM
      $GNU = null;
      foreach (['/usr/lib64/libreadline.so.8', '/usr/lib/x86_64-linux-gnu/libreadline.so.8', '/lib/x86_64-linux-gnu/libreadline.so.8'] as $library) {
         if (is_file($library)) {
            $GNU = $library;
            break;
         }
      }
      if ($GNU === null) {
         yield (new Assertion(description: 'GNU readline leg: no libreadline.so.8 here'))->skip();

         return;
      }
      // ? The preload must actually interpose it in PHP's readline (some builds refuse it)
      $Environment = (array) getenv();
      $Environment['LD_PRELOAD'] = $GNU;
      $Probe = proc_open(
         [PHP_BINARY, '-r', 'echo (int) (function_exists("readline_info") && readline_info("library_version") !== "EditLine wrapper");'],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
         $Ends,
         null,
         $Environment,
      );
      $mapped = is_resource($Probe) && stream_get_contents($Ends[1]) === '1';
      if (is_resource($Probe)) {
         fclose($Ends[1]);
         proc_close($Probe);
      }
      if ($mapped === false) {
         yield (new Assertion(description: 'GNU readline leg: the preload does not interpose libreadline here'))->skip();

         return;
      }
      $Observed = [];
      [$Process, $Pipes, $master, $port, $output] = $Start('pty', ['LD_PRELOAD' => $GNU]);
      try {
         $Observed['GNU readline mapped'] = str_contains((string) @file_get_contents("/proc/{$master}/maps"), 'libreadline.so');
         $Observed['the prompt is armed'] = $Says('>_: ', 0, 10.0, $Pipes, $output);
         [$Before] = $Children($master);
         $Before !== [] && posix_kill($Before[0], SIGKILL);
         $Observed['a death is reforked'] = $Until(static function () use ($Children, $master, $Before): bool {
            [$Live, $Zombies] = $Children($master);

            return count($Live) === 4 && $Zombies === [] && array_diff($Live, $Before) !== [];
         }, 1.5, $Pipes, $output);
         $mark = strlen($output);
         posix_kill($master, SIGINT);
         $Observed['SIGINT stops'] = $Stops($Process, $mark, $Pipes, $output);
         $evidence = $Look($master, $output);
      }
      finally {
         $Observed['group clean'] = $Finish($Process, $Pipes, $master, $port);
      }
      yield new Assertion(
         description: 'on GNU readline, a death is reforked and SIGINT stops without a keystroke',
         fallback: $evidence
      )
         ->expect($Observed, Op::Identical, [
            'GNU readline mapped' => true,
            'the prompt is armed' => true,
            'a death is reforked' => true,
            'SIGINT stops' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
