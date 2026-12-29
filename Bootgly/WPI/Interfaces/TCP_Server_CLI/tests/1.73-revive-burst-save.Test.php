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
 * The workers reforked in one supervision turn are saved once, after the last
 * of them — live, on a four-worker Foreground TCP server that records what
 * each supervision save names. A save waits for the disk: one per refork
 * would keep every next slot empty for as long as the disk takes.
 *
 * - Four workers die while the master is stopped, so one turn sees the four
 *   deaths: it makes one save, and that save names the four replacements.
 * - Two workers die the same way and the kernel refuses the second refork
 *   (RLIMIT_NPROC, lowered right after the first one): the first replacement
 *   is saved in that turn all the same, and the refused slot is reforked and
 *   saved once forks succeed again.
 */
return new Test(
   description: 'Supervision: the workers reforked in one turn are saved once, after the last of them',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('posix_setrlimit') === false
      || function_exists('proc_open') === false
      || is_dir('/proc/self') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('BURST_AUTOBOOT');

use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;

final class BurstProbe extends TCP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }

   // # The master's own soft process limit: an unprivileged process may lower
   //   it and raise it back to the hard one
   public static function limit (null|int $soft = null): void
   {
      $hard = posix_getrlimit()['hard maxproc'] ?? 'unlimited';
      $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;
      posix_setrlimit(POSIX_RLIMIT_NPROC, $soft ?? $hard, $hard);
   }
   public static function refuse (): bool
   {
      // ! A long-lived master: never a cached stat
      clearstatcache();

      return is_file((string) getenv('BURST_REFUSE'));
   }

   protected function tick (): void
   {
      if (self::refuse() === false) {
         self::limit();
      }

      parent::tick();
   }

   // # What each supervision save names, in order
   protected function publish (): void
   {
      $PIDs = array_values($this->Process->Children->PIDs);
      file_put_contents((string) getenv('BURST_SAVES'), json_encode($PIDs) . "\n", FILE_APPEND);

      parent::publish();
   }
}
// # While the flag file exists, the fork after a logged refork is refused —
//   between two slots of the same turn
final class Refuser extends Handler
{
   protected function write (string $formatted, Record $Record): bool
   {
      if (str_contains($Record->message, 'recovered (new PID') && BurstProbe::refuse()) {
         BurstProbe::limit(1);
      }

      return true;
   }
}

$Server = new BurstProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('BURST_PORT'),
   workers: 4,
));
$Server->on(Events::DataReceive, static fn ($input): string => (string) getmypid());
$Server->Logger->Handlers->push(new Refuser);
$Server->start();
PHP;

      // @ Reserve a free loopback port.
      $port = Ports::reserve('tcp');
      $saves = BOOTGLY_STORAGE_DIR . "revive-burst-save-{$port}.saves";
      $refuse = BOOTGLY_STORAGE_DIR . "revive-burst-save-{$port}.refuse";
      @unlink($saves);
      @unlink($refuse);

      $Environment = (array) getenv();
      $Environment['BURST_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['BURST_PORT'] = (string) $port;
      $Environment['BURST_SAVES'] = $saves;
      $Environment['BURST_REFUSE'] = $refuse;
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
      /** Whether $Condition holds before a deadline that only a hung server meets. */
      $Until = static function (callable $Condition) use ($Read): bool {
         $deadline = hrtime(true) + 10_000_000_000;
         do {
            $Read();
            if ($Condition()) {
               return true;
            }
            usleep(5_000);
         } while (hrtime(true) < $deadline);

         // ! Once more past the deadline: a pause of this runner is not the server's
         return $Condition();
      };
      /** The state letter of $PID: `T` stopped, `Z` exited and not reaped yet. */
      $Look = static function (int $PID): string {
         $stat = (string) @file_get_contents("/proc/{$PID}/stat");

         return substr($stat, (int) strrpos($stat, ')') + 2, 1);
      };
      /** The worker PIDs the persisted process state lists, sorted. */
      $Listed = static function () use ($port): array {
         $JSON = (string) @file_get_contents(BOOTGLY_STORAGE_DIR . "pids/BurstProbe.{$port}.json");
         $PIDs = array_values((array) (json_decode($JSON, true)['workers'] ?? []));
         sort($PIDs);

         return $PIDs;
      };
      /** The worker PIDs each supervision save named so far, sorted, one list per save. */
      $Saves = static function () use ($saves): array {
         $Lists = [];
         foreach (@file($saves, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $PIDs = (array) json_decode($line, true);
            sort($PIDs);
            $Lists[] = $PIDs;
         }

         return $Lists;
      };
      /** Kill $Victims while the master is stopped, so its next turn sees every death. */
      $Kill = static function (array $Victims) use ($master, $Look, $Until): bool {
         posix_kill($master, SIGSTOP);
         $stopped = $Until(static fn (): bool => $Look($master) === 'T');
         foreach ($Victims as $PID) {
            posix_kill($PID, SIGKILL);
         }
         $dead = $Until(static fn (): bool => array_filter(
            $Victims,
            static fn (int $PID): bool => $Look($PID) !== 'Z'
         ) === []);
         posix_kill($master, SIGCONT);

         return $stopped && $dead;
      };
      /** Whether the persisted state lists four workers, none of $Gone. */
      $Renewed = static function (array $Gone) use ($Listed): bool {
         $PIDs = $Listed();

         return count($PIDs) === 4 && array_intersect($PIDs, $Gone) === [];
      };

      // ! RLIMIT_NPROC binds no process with CAP_SYS_RESOURCE: as root the
      //   refusal can never be produced
      $root = posix_geteuid() === 0;
      $Burst = [];
      $Refused = [];
      $First = [];
      $Partial = [];
      $clean = false;
      try {
         $up = $Until(static fn (): bool => str_contains($Read(), 'Running in Foreground mode') && $Renewed([]));
         $Initial = $up ? $Listed() : [];
         // ! start() routes its initial state save through publish() (`TCP-117`),
         //   so snapshot the baseline save count once the initial state is live.
         $baseline = $up ? count($Saves()) : 0;

         // @ Four deaths in one turn
         $Burst['initial start publish recorded'] = $baseline === 1;
         $Burst['four workers up, killed while the master is stopped'] = $up && $Kill($Initial);
         $Burst['the four slots are reforked'] = $up && $Until(static fn (): bool => $Renewed($Initial));
         $First = array_slice($Saves(), $baseline);
         $Second = $Listed();
         $Burst['one save, and it names the four replacements'] = $First === [$Second];

         // @ Two deaths in one turn, the second refork refused
         if ($root === false && $Burst['the four slots are reforked']) {
            touch($refuse);
            $Victims = array_slice($Second, 0, 2);
            $Refused['two workers killed while the master is stopped'] = $Kill($Victims);
            $Refused['the second refork is refused'] = $Until(
               static fn (): bool => str_contains($Read(), 'could not be reforked')
            );
            $Until(static fn (): bool => count($Saves()) > $baseline + count($First));
            $Partial = $Saves()[$baseline + count($First)] ?? [];
            $Refused['the first one is saved in that turn'] = count($Partial) === 3
               && array_intersect($Partial, $Victims) === []
               && array_diff(array_slice($Second, 2), $Partial) === [];
            @unlink($refuse);
            $Refused['the refused slot is reforked and saved once forks succeed'] = $Until(
               static fn (): bool => $Renewed($Victims)
            );
         }
         $Status = is_resource($Process) ? proc_get_status($Process) : [];
         $Burst['master alive'] = ($Status['running'] ?? false) === true;
      }
      finally {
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
         @unlink($saves);
         @unlink($refuse);
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "BurstProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
      }
      $Burst['group clean'] = $clean;

      // ! Evidence for a failure: what each save named, and what the server logged
      $evidence = json_encode(
         ['burst' => $First, 'refused' => $Partial, 'output' => $output],
         JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
      );

      yield new Assertion(
         description: 'four deaths seen in one turn are reforked and saved once, with the four replacements',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Burst, Op::Identical, [
            'initial start publish recorded' => true,
            'four workers up, killed while the master is stopped' => true,
            'the four slots are reforked' => true,
            'one save, and it names the four replacements' => true,
            'master alive' => true,
            'group clean' => true,
         ])
         ->assert();

      if ($root) {
         yield (new Assertion(description: 'refused refork leg: root is bound by no process limit'))->skip();

         return;
      }

      yield new Assertion(
         description: 'a refused refork does not cost the save of the one before it',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Refused, Op::Identical, [
            'two workers killed while the master is stopped' => true,
            'the second refork is refused' => true,
            'the first one is saved in that turn' => true,
            'the refused slot is reforked and saved once forks succeed' => true,
         ])
         ->assert();
   }),
);
