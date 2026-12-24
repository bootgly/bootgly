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
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * A worker whose boot always fails is reforked a few times and then after a
 * growing delay — never once per boot time — and the slot serves again as
 * soon as the boot succeeds. A worker that died after it entered its event
 * loop — however young, a crash-on-request stream included — is reforked at
 * once, so a request that kills workers never backs a slot off.
 *
 * The schedule is read from the master's own turns. A turn that reforks ends
 * with a save of the process state, which takes as long as the disk does, and
 * the next death is seen only after it: the time between two boots measures
 * that save too. So "at once" is the very turn that saw the death, and a delay
 * is the first turn past it — which a slow host can only make come later.
 */
return new Test(
   description: 'TCP-24: a slot that keeps dying at boot is reforked after a capped backoff, and recovers on its own',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('TCP_BACKOFF_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;

final class BackoffProbe extends TCP_Server_CLI
{
   // * Metadata
   // # The empty slot: when each turn that found it so began (ns), and when
   //   the first of them had queued its refork
   private array $turns = [];
   private int $queued = 0;

   public static function boot (mixed $Environment): void
   {
   }

   protected function heed (): void
   {
      $began = (int) hrtime(true);

      parent::heed();

      // ? The slot has its worker
      if ($this->Process->Children->PIDs !== []) {
         return;
      }

      if ($this->turns === []) {
         $this->queued = (int) hrtime(true);
      }
      $this->turns[] = $began;
   }

   public function instance ()
   {
      // @ One line per worker boot; an armed boot fails like a refused
      //   socket or a throwing application boot would
      $log = (string) getenv('TCP_BACKOFF_LOG');
      file_put_contents("{$log}.boots", hrtime(true) . "\n", FILE_APPEND);
      clearstatcache();
      if (is_file("{$log}.arm")) {
         exit(1);
      }

      return parent::instance();
   }

   protected function describe (): array
   {
      $log = (string) getenv('TCP_BACKOFF_LOG');
      $now = (int) hrtime(true);
      file_put_contents("{$log}.saves", "{$now}\n", FILE_APPEND);

      // @ One line per refork: when the death was seen (ns) and, in ms, the
      //   turns since then, how long the slot waited, and the age of the last
      //   turn that passed it by
      if ($this->turns !== [] && $this->Process->Children->PIDs !== []) {
         $seen = $this->turns[0];
         $passed = $this->turns[count($this->turns) - 2] ?? $seen;
         $line = json_encode([
            'seen' => $seen,
            'turns' => array_map(static fn (int $began): int => intdiv($began - $seen, 1_000_000), $this->turns),
            'waited' => intdiv($now - $seen, 1_000_000),
            'passed' => intdiv($passed - $this->queued, 1_000_000),
         ]);
         $this->turns = [];
         file_put_contents("{$log}.reforks", "{$line}\n", FILE_APPEND);
      }

      return parent::describe();
   }
}

$Server = new BackoffProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('TCP_BACKOFF_PORT'),
   workers: 1,
));
$Server->on(Events::DataReceive, static function ($input): string {
   if ($input === 'crash') {
      // ! When this worker died, for how long the master took to see it
      file_put_contents(getenv('TCP_BACKOFF_LOG') . '.crashes', hrtime(true) . "\n", FILE_APPEND);
      exit(3);
   }

   return (string) getmypid();
});
$Server->start();
PHP;

      // @ Reserve a free loopback port.
      $port = Ports::reserve('tcp');
      $log = BOOTGLY_STORAGE_DIR . "tcp-revive-backoff-{$port}";
      foreach (['boots', 'saves', 'reforks', 'crashes', 'arm'] as $suffix) {
         @unlink("{$log}.{$suffix}");
      }
      /** hrtime stamps written to "{$log}.{$suffix}" at or after $since. */
      $Count = static function (string $suffix, int $since, int $until = PHP_INT_MAX) use ($log): int {
         $Lines = @file("{$log}.{$suffix}", FILE_IGNORE_NEW_LINES) ?: [];

         return count(array_filter($Lines, static fn (string $line): bool => (int) $line >= $since && (int) $line <= $until));
      };
      /** What the master recorded of each refork, in order. */
      $Reforks = static fn (): array => array_map(
         static fn (string $line): array => (array) json_decode($line, true),
         @file("{$log}.reforks", FILE_IGNORE_NEW_LINES) ?: []
      );
      /**
       * Whether a refork waited $delay ms and not one turn more — the last turn
       * that passed the slot by came before that — or, due at once, was made by
       * the turn that saw the death.
       */
      $Due = static fn (array $Refork, int $delay): bool => $delay === 0
         ? count($Refork['turns'] ?? []) === 1
         : ($Refork['waited'] ?? 0) >= $delay && ($Refork['passed'] ?? $delay) < $delay;

      $Environment = (array) getenv();
      $Environment['TCP_BACKOFF_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['TCP_BACKOFF_PORT'] = (string) $port;
      $Environment['TCP_BACKOFF_LOG'] = $log;
      $Process = proc_open(
         [PHP_BINARY, '-r', $Script],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment,
      );
      $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
      stream_set_blocking($Pipes[1], false);
      stream_set_blocking($Pipes[2], false);
      $output = '';
      $Drain = static function () use ($Pipes, &$output): void {
         $output .= (string) stream_get_contents($Pipes[1]) . (string) stream_get_contents($Pipes[2]);
      };
      /** The PID of the worker answering within $seconds, or 0. */
      $Serving = static function (float $seconds) use ($port, $Drain): int {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain();
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
            if ($Client !== false) {
               stream_set_timeout($Client, 0, 200_000);
               fwrite($Client, 'pid');
               $PID = (int) fread($Client, 64);
               fclose($Client);
               if ($PID > 0) {
                  return $PID;
               }
            }
            usleep(50_000);
         } while (hrtime(true) < $deadline);

         return 0;
      };
      /** Send one crashing request. */
      $Crash = static function () use ($port): void {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
         if ($Client !== false) {
            @fwrite($Client, 'crash');
            fclose($Client);
         }
      };
      /** Whether $Condition holds within $seconds, draining meanwhile. */
      $Until = static function (callable $Condition, float $seconds) use ($Drain): bool {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain();
            if ($Condition()) {
               return true;
            }
            usleep(20_000);
         } while (hrtime(true) < $deadline);

         // ! Once more past the deadline: a pause of this runner is not the server's
         $Drain();

         return $Condition();
      };
      /**
       * The worker that serves in place of $previous and what the master
       * recorded of its refork — written once the worker is forked, so it may
       * answer first: that record is due when there are as many as boots.
       *
       * @return array{int,array<string,mixed>} [0, []] when none does within 15 s.
       */
      $Replace = static function (int $previous, int $since) use ($Count, $Reforks, $Serving, $Until): array {
         $PID = 0;
         $served = $Until(static function () use (&$PID, $previous, $Serving): bool {
            $PID = $Serving(0.2);

            return $PID > 0 && $PID !== $previous;
         }, 15.0);
         $boots = $Count('boots', $since);

         return $served && $Until(static fn (): bool => count($Reforks()) >= $boots, 15.0)
            ? [$PID, $Reforks()[$boots - 1] ?? []]
            : [0, []];
      };
      $Alive = static fn (): bool => is_resource($Process) && proc_get_status($Process)['running'];

      $Observed = [];
      $evidence = '';
      try {
         $original = $Serving(10.0);
         $Observed['initial worker serves'] = $original > 0;

         // @ Every boot fails from now on: lose the serving worker
         touch("{$log}.arm");
         $armed = (int) hrtime(true);
         if ($original > 0) {
            posix_kill($original, SIGKILL);
         }
         // # Its refork and the four after it, awaited: a slow host delays them.
         //   The spin is counted over the first 3 s
         $Observed['still reforked (a fifth boot)'] = $Until(static fn (): bool => count($Reforks()) >= 5, 30.0);
         $window = $armed + 3_000_000_000;
         $Until(static fn (): bool => hrtime(true) >= $window, 3.0);
         $Observed['bounded (<= 6 boots in 3 s)'] = $Count('boots', $armed, $window) <= 6;
         $Observed['state saves bounded (<= 6 in 3 s)'] = $Count('saves', $armed, $window) <= 6;
         $Observed['crash loop logged'] = str_contains($output, 'times in a row');
         // @ The schedule itself: two immediate retries, then 0.5 s, then 1 s
         [, $First, $Second, $Third, $Fourth] = $Reforks() + array_fill(0, 5, []);
         $Observed['two immediate retries (in the turn that saw the death)'] = $Due($First, 0) && $Due($Second, 0);
         $Observed['then 0.5 s'] = $Due($Third, 500);
         $Observed['then doubled to 1 s'] = $Due($Fourth, 1_000);
         // ! The shortest wait between two of those turns: a slow host makes
         //   some longer, a master that sleeps too long makes them all
         $Waits = [];
         foreach ([$Third, $Fourth] as $Refork) {
            $Turns = $Refork['turns'] ?? [];
            foreach (array_slice($Turns, 1) as $index => $turn) {
               $Waits[] = $turn - $Turns[$index];
            }
         }
         $Observed['a turn every 0.5 s meanwhile (under 900 ms)'] = $Waits !== [] && min($Waits) < 900;
         $Observed['master alive while backing off'] = $Alive();

         // @ The boot succeeds again: the slot serves on its next refork
         @unlink("{$log}.arm");
         [$recovered] = $Replace($original, $armed);
         $Observed['slot serves again once its boot succeeds'] = $recovered > 0;

         // @ A worker that served is reforked at once: its death resets the streak
         if ($recovered > 0) {
            posix_kill($recovered, SIGKILL);
         }
         [$serving, $Refork] = $Replace($recovered, $armed);
         $Observed['served worker reforked at once'] = $serving > 0 && $Due($Refork, 0);

         // @ A worker killed by a request had served: however young, it is
         //   reforked at once — a crash-on-request stream never backs a slot off
         $logged = substr_count($output, 'times in a row');
         $immediate = 0;
         $Lags = [];
         for ($kill = 0; $kill < 5 && $serving > 0; $kill++) {
            $Crash();
            [$serving, $Refork] = $Replace($serving, $armed);
            $immediate += (int) $Due($Refork, 0);
            $Crashes = @file("{$log}.crashes", FILE_IGNORE_NEW_LINES) ?: [];
            if (isset($Crashes[$kill], $Refork['seen'])) {
               $Lags[] = intdiv($Refork['seen'] - (int) $Crashes[$kill], 1_000_000);
            }
         }
         $Observed['served workers killed 5 times in a row reforked at once'] = $serving > 0 && $immediate === 5;
         // ! The fastest of the five: a slow host delays some of them, a master
         //   that a death does not wake sees each one when its rest ends
         $Observed['a death wakes the master (the fastest seen under 250 ms)'] = count($Lags) === 5 && min($Lags) < 250;
         $Observed['no backoff for served workers'] = substr_count($output, 'times in a row') === $logged;
         $Observed['master alive'] = $Alive();
         $evidence = json_encode([
            'reforks' => $Reforks(),
            'deaths seen after (ms)' => $Lags,
            'boots in 3 s' => $Count('boots', $armed, $window),
            'saves in 3 s' => $Count('saves', $armed, $window),
            'output' => substr($output, -400),
         ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
      }
      finally {
         // ! The whole session group; never PID 0/-1 (this runner's group).
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         foreach ($Pipes as $Pipe) {
            @fclose($Pipe);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 500_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         $Observed['group clean'] = $master > 0 && posix_kill(-$master, 0) === false;
         foreach (['boots', 'saves', 'reforks', 'crashes', 'arm'] as $suffix) {
            @unlink("{$log}.{$suffix}");
         }
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "BackoffProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
      }

      yield new Assertion(
         description: 'a boot crash loop is backed off, logged, and recovers on its own',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Observed, Op::Identical, [
            'initial worker serves' => true,
            'still reforked (a fifth boot)' => true,
            'bounded (<= 6 boots in 3 s)' => true,
            'state saves bounded (<= 6 in 3 s)' => true,
            'crash loop logged' => true,
            'two immediate retries (in the turn that saw the death)' => true,
            'then 0.5 s' => true,
            'then doubled to 1 s' => true,
            'a turn every 0.5 s meanwhile (under 900 ms)' => true,
            'master alive while backing off' => true,
            'slot serves again once its boot succeeds' => true,
            'served worker reforked at once' => true,
            'served workers killed 5 times in a row reforked at once' => true,
            'a death wakes the master (the fastest seen under 250 ms)' => true,
            'no backoff for served workers' => true,
            'master alive' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
