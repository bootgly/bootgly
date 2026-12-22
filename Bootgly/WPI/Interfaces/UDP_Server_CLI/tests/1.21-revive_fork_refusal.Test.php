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
 * A refork the kernel refuses (RLIMIT_NPROC here; a cgroup pids.max or
 * ENOMEM alike) must leave the master serving with the workers it still has,
 * keep the slot queued and refork it once forks succeed again.
 */
return new Test(
   description: 'TCP-24: a refused refork keeps the master and its slot, and the slot returns once forks succeed',
   // ! RLIMIT_NPROC binds no process with CAP_SYS_RESOURCE: as root the
   //   refusal can never be produced, and a pass would prove nothing
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('posix_setrlimit') === false
      || function_exists('proc_open') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('UDP_REVIVE_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Events;

final class RefusalProbe extends UDP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }

   protected function revive (): void
   {
      // @ The master's own soft process limit, driven by the spec: an
      //   unprivileged process may lower it and raise it back to the hard one
      $hard = posix_getrlimit()['hard maxproc'] ?? 'unlimited';
      $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;
      $limit = (string) getenv('UDP_REVIVE_LIMIT');
      // ! A long-lived master: never a cached stat
      clearstatcache();
      if (is_file($limit)) {
         posix_setrlimit(POSIX_RLIMIT_NPROC, 1, $hard);
         @touch("{$limit}.applied");
      }
      else {
         posix_setrlimit(POSIX_RLIMIT_NPROC, $hard, $hard);
      }

      parent::revive();
   }
}

$Server = new RefusalProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('UDP_REVIVE_PORT'),
   workers: 2,
));
$Server->on(Events::DatagramReceive, static fn (string $input): string => (string) getmypid());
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
      $limit = BOOTGLY_STORAGE_DIR . "revive-refusal-{$port}.limit";
      @unlink($limit);
      @unlink("{$limit}.applied");

      $Environment = (array) getenv();
      $Environment['UDP_REVIVE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['UDP_REVIVE_PORT'] = (string) $port;
      $Environment['UDP_REVIVE_LIMIT'] = $limit;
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
      $Alive = static fn (): bool => is_resource($Process) && proc_get_status($Process)['running'];
      /**
       * The PIDs of the workers answering, once $workers of them did, $seconds
       * passed or the master is gone. The source picks the worker
       * (SO_REUSEPORT), so each question comes from a new one: a fixed set may
       * never reach them all.
       */
      $Census = static function (int $workers, float $seconds) use ($port, $Drain, $Alive): array {
         $PIDs = [];
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         do {
            $Drain();
            $Client = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            socket_set_option($Client, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 150_000]);
            @socket_sendto($Client, 'pid', 3, 0, '127.0.0.1', $port);
            if (@socket_recvfrom($Client, $reply, 64, 0, $address, $peer) > 0) {
               $PIDs[(int) $reply] = true;
            }
            socket_close($Client);
         } while (count($PIDs) < $workers && $Alive() && hrtime(true) < $deadline);
         $PIDs = array_keys($PIDs);
         sort($PIDs);

         return $PIDs;
      };
      $Idle = static function (float $seconds) use ($Drain): void {
         $deadline = hrtime(true) + (int) ($seconds * 1e9);
         while (hrtime(true) < $deadline) {
            $Drain();
            usleep(20_000);
         }
      };

      $Observed = [];
      $Workers = [];
      try {
         $Workers['at first'] = $Census(2, 10.0);
         $Observed['initial workers'] = count($Workers['at first']);
         [$victim, $survivor] = $Workers['at first'] + [0, 0];

         // @ Limit the master, then lose a worker
         touch($limit);
         $deadline = hrtime(true) + 10_000_000_000;
         while (is_file("{$limit}.applied") === false && $Alive() && hrtime(true) < $deadline) {
            usleep(20_000);
         }
         $Observed['limit applied'] = is_file("{$limit}.applied");
         if ($victim > 0) {
            posix_kill($victim, SIGKILL);
         }
         // @ Wait for the refusal, then for the retries of the next 2.5 s
         $deadline = hrtime(true) + 10_000_000_000;
         while (str_contains($output, 'could not be reforked') === false && $Alive() && hrtime(true) < $deadline) {
            $Idle(0.02);
         }
         $Idle(2.5);
         $Observed['master survives the refused fork'] = $Alive();
         $Workers['refused'] = $Census(1, 10.0);
         $Observed['survivor serves'] = $Workers['refused'] === [$survivor];
         $Observed['refusal logged once'] = substr_count($output, 'could not be reforked');

         // @ Lift the limit: the queued slot is reforked, by a retry that comes
         //   every second
         @unlink($limit);
         $Workers['lifted'] = $Census(2, 4.0);
         $Observed['slot reforked once forks succeed'] = count($Workers['lifted']) === 2
            && in_array($survivor, $Workers['lifted'], true)
            && in_array($victim, $Workers['lifted'], true) === false;
         $Observed['master alive'] = $Alive();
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
         @unlink($limit);
         @unlink("{$limit}.applied");
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "RefusalProbe.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
      }

      $words = json_encode([
         'workers that answered' => $Workers,
         'last words of the server' => substr(trim((string) preg_replace('/\e\[[0-9;]*m|\s+/', ' ', $output)), -300),
      ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
      yield new Assertion(
         description: 'a refused refork neither ends the master nor loses the slot',
         fallback: "Observed: {$words}",
      )
         ->expect($Observed, Op::Identical, [
            'initial workers' => 2,
            'limit applied' => true,
            'master survives the refused fork' => true,
            'survivor serves' => true,
            'refusal logged once' => 1,
            'slot reforked once forks succeed' => true,
            'master alive' => true,
            'group clean' => true,
         ])
         ->assert();
   }),
);
