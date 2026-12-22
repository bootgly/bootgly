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
 * A worker whose boot always fails is reforked a few times and then after a
 * growing delay — never once per boot time — and the slot serves again as
 * soon as the boot succeeds. A worker that died after it entered its event
 * loop — however young, a crash-on-request stream included — is reforked at
 * once, so a request that kills workers never backs a slot off.
 *
 * The schedule is read inside the master: the delay it orders when it sees a
 * death, and how long past its time the refork comes. The time between two
 * boots would measure the state save and the worker's boot as well, which take
 * as long as the disk and the host do.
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

require getenv('UDP_BACKOFF_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Events;

final class BackoffProbe extends UDP_Server_CLI
{
   // * Metadata
   // # The death whose refork is awaited (ns): the delay the master ordered for
   //   it, between `least` and `most`, and the moment it could be made `from`
   private array $death = [];
   // # Whether the worker just forked died during the state save, and when the
   //   turn that saved it ended
   private bool $died = false;
   private int $ended = 0;

   public static function boot (mixed $Environment): void
   {
   }

   public function handle (int $signal): void
   {
      $before = (int) hrtime(true);

      parent::handle($signal);

      $after = (int) hrtime(true);
      $due = Closure::bind(fn (): int => $this->casualties[0] ?? 0, $this, UDP_Server_CLI::class)();
      if ($signal === SIGCHLD && $due > 0 && $this->death === []) {
         $this->death = [
            'least' => $due - $after,
            'most' => $due - $before,
            // ! Due at once: a death that came during the save is known since
            //   the end of that turn, however late the master looks
            'from' => $due > $after ? $due : ($this->ended ?: $after),
         ];
      }
   }

   protected function revive (): void
   {
      parent::revive();

      $this->ended = $this->died ? (int) hrtime(true) : 0;
      $this->died = false;
   }

   public function instance ()
   {
      // @ One line per worker boot; an armed boot fails like a refused
      //   socket or a throwing application boot would
      $log = (string) getenv('UDP_BACKOFF_LOG');
      file_put_contents("{$log}.boots", hrtime(true) . "\n", FILE_APPEND);
      clearstatcache();
      if (is_file("{$log}.arm")) {
         exit(1);
      }

      return parent::instance();
   }

   protected function describe (): array
   {
      $log = (string) getenv('UDP_BACKOFF_LOG');
      $now = (int) hrtime(true);
      file_put_contents("{$log}.saves", "{$now}\n", FILE_APPEND);

      // @ One line per refork, in ms: the delay ordered, and how late it came
      $PID = $this->Process->Children->PIDs[0] ?? 0;
      if ($this->death !== [] && $PID > 0) {
         $line = json_encode([
            'least' => round($this->death['least'] / 1e6, 1),
            'most' => round($this->death['most'] / 1e6, 1),
            'late' => round(($now - $this->death['from']) / 1e6, 1),
         ]);
         $this->death = [];
         file_put_contents("{$log}.reforks", "{$line}\n", FILE_APPEND);
      }
      // ! A slow state save keeps the master inside revive() while the worker
      //   it just forked dies at boot: that SIGCHLD lands before the loop's
      //   wait and does not cut it short, so the master has to look again first
      usleep(100_000);
      // @ Look at the dead worker without reaping it: that is the master's to do
      $Info = [];
      $this->died = $PID > 0
         && pcntl_waitid(P_PID, $PID, $Info, WEXITED | WNOHANG | WNOWAIT)
         && ($Info['pid'] ?? 0) === $PID;

      return parent::describe();
   }
}

$Server = new BackoffProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('UDP_BACKOFF_PORT'),
   workers: 1,
));
$Server->on(Events::DatagramReceive, static function (string $input): string {
   if ($input === 'crash') {
      exit(3);
   }

   return (string) getmypid();
});
$Server->start();
PHP;

      // @ Find a free loopback port below the ephemeral range: no socket bound
      //   to port 0, here or in another process, takes it before the server does
      do {
         $port = random_int(20_000, 32_000);
         $Socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
         $free = @socket_bind($Socket, '127.0.0.1', $port);
         socket_close($Socket);
      } while ($free === false);
      $log = BOOTGLY_STORAGE_DIR . "revive-backoff-{$port}";
      foreach (['boots', 'saves', 'reforks', 'arm'] as $suffix) {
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
       * Whether the master ordered a refork $delay ms after it saw the death and
       * kept to it: never earlier and, due at once, within 250 ms — half of the
       * longest wait between two of its turns.
       */
      $Due = static fn (array $Refork, int $delay): bool => $Refork !== []
         && $Refork['least'] <= $delay && $delay <= $Refork['most']
         && $Refork['late'] >= 0 && ($delay > 0 || $Refork['late'] < 250);

      $Client = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
      stream_set_blocking($Client, false);

      $Environment = (array) getenv();
      $Environment['UDP_BACKOFF_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['UDP_BACKOFF_PORT'] = (string) $port;
      $Environment['UDP_BACKOFF_LOG'] = $log;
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
      $Serving = static function (float $seconds) use ($Client, $port, $Drain): int {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain();
            while (@stream_socket_recvfrom($Client, 65_535) !== false) {
               // drain late replies
            }
            stream_socket_sendto($Client, 'pid', 0, "127.0.0.1:{$port}");
            $read = [$Client];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 100_000) === 1) {
               $PID = (int) @stream_socket_recvfrom($Client, 65_535);
               if ($PID > 0) {
                  return $PID;
               }
            }
         } while (hrtime(true) < $deadline);

         return 0;
      };
      /** Send one crashing datagram. */
      $Crash = static function () use ($Client, $port): void {
         stream_socket_sendto($Client, 'crash', 0, "127.0.0.1:{$port}");
      };
      /** Whether $Condition holds within $seconds, draining meanwhile. */
      $Until = static function (Closure $Condition, float $seconds) use ($Drain): bool {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain();
            if ($Condition()) {
               return true;
            }
            usleep(20_000);
         } while (hrtime(true) < $deadline);

         return false;
      };
      /**
       * The worker that serves in place of $previous and what the master
       * recorded of its refork. The worker may answer first: that record is
       * due when there are as many as boots since $since.
       *
       * @return array{int,array<string,float>} [0, []] when none does within 10 s.
       */
      $Replace = static function (int $previous, int $since) use ($Count, $Reforks, $Serving, $Until): array {
         $PID = 0;
         $served = $Until(static function () use (&$PID, $previous, $Serving): bool {
            $PID = $Serving(0.2);

            return $PID > 0 && $PID !== $previous;
         }, 10.0);
         $boots = $Count('boots', $since);

         return $served && $Until(static fn (): bool => count($Reforks()) >= $boots, 10.0)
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
         //   The bounds are those of the first 3 s
         $Observed['still reforked (a fifth boot)'] = $Until(static fn (): bool => count($Reforks()) >= 5, 20.0);
         $window = $armed + 3_000_000_000;
         $Until(static fn (): bool => hrtime(true) >= $window, 3.0);
         $Observed['bounded (<= 6 boots in 3 s)'] = $Count('boots', $armed, $window) <= 6;
         $Observed['state saves bounded (<= 6 in 3 s)'] = $Count('saves', $armed, $window) <= 6;
         $Observed['crash loop logged'] = str_contains($output, 'times in a row');
         // @ The schedule itself, in order from the served worker's death:
         //   reforked at once, two immediate retries, then 0.5 s, then 1 s
         [$First, $Second, $Third, $Fourth, $Fifth] = $Reforks() + array_fill(0, 5, []);
         $Observed['reforked at once, as in its two retries'] = $Due($First, 0) && $Due($Second, 0) && $Due($Third, 0);
         $Observed['then after 0.5 s'] = $Due($Fourth, 500);
         $Observed['then after 1 s'] = $Due($Fifth, 1_000);
         // ! A host that stalls over the end of a wait makes that one late; a
         //   master that sleeps too long makes both
         $Observed['no wait outlasts its delay (under 250 ms)'] = min($Fourth['late'] ?? 250, $Fifth['late'] ?? 250) < 250;
         // @ And as the master logged it
         $from = strpos($output, "(PID: {$original}) crashed, reforking");
         preg_match_all(
            '/\(PID: \d+\) (?:crashed, reforking|died before serving (\d+) times in a row, reforking in ([\d.]+)s)/',
            $from === false ? '' : substr($output, $from),
            $Decisions,
            PREG_SET_ORDER
         );
         $Schedule = array_map(
            static fn (array $Decision): string => isSet($Decision[1]) ? "{$Decision[1]} in a row: {$Decision[2]}s" : 'at once',
            array_slice($Decisions, 0, 5)
         );
         $Observed['schedule logged: at once x3, then 0.5 s, then 1 s'] = $Schedule === [
            'at once', 'at once', 'at once', '3 in a row: 0.5s', '4 in a row: 1s',
         ];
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
         for ($kill = 0; $kill < 5 && $serving > 0; $kill++) {
            $Crash();
            [$serving, $Refork] = $Replace($serving, $armed);
            $immediate += (int) $Due($Refork, 0);
         }
         $Observed['served workers killed 5 times in a row reforked at once'] = $serving > 0 && $immediate === 5;
         $Observed['no backoff for served workers'] = substr_count($output, 'times in a row') === $logged;
         $Observed['master alive'] = $Alive();
         $evidence = json_encode([
            'reforks, in ms' => $Reforks(),
            'last words of the server' => substr(trim((string) preg_replace('/\e\[[0-9;]*m|\s+/', ' ', $output)), -300),
         ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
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
         fclose($Client);
         $cleanup = hrtime(true) + 500_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         $Observed['group clean'] = $master > 0 && posix_kill(-$master, 0) === false;
         foreach (['boots', 'saves', 'reforks', 'arm'] as $suffix) {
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
         fallback: "Observed: {$evidence}",
      )
         ->expect($Observed, Op::Identical, [
            'initial worker serves' => true,
            'still reforked (a fifth boot)' => true,
            'bounded (<= 6 boots in 3 s)' => true,
            'state saves bounded (<= 6 in 3 s)' => true,
            'crash loop logged' => true,
            'reforked at once, as in its two retries' => true,
            'then after 0.5 s' => true,
            'then after 1 s' => true,
            'no wait outlasts its delay (under 250 ms)' => true,
            'schedule logged: at once x3, then 0.5 s, then 1 s' => true,
            'master alive while backing off' => true,
            'slot serves again once its boot succeeds' => true,
            'served worker reforked at once' => true,
            'served workers killed 5 times in a row reforked at once' => true,
            'no backoff for served workers' => true,
            'master alive' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
