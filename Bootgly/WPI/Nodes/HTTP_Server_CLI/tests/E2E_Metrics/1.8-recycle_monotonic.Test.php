<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;


/**
 * Worker recycling never makes the cluster's request count go back: a
 * Foreground server (tokenless default policy, two workers, `maxRequests: 4`)
 * recycles its workers several times under scrapes; every scrape answers 200,
 * `http_requests_total` never decreases, and once the master has folded the
 * retired workers it equals every request answered before the last scrape,
 * only the two serving workers keep a file beside the retired totals, and
 * an orderly stop (SIGTERM, outside Test mode and CI) removes the instance
 * directory.
 */
return new Test(
   description: 'Metrics: recycled workers keep their counts — the total never goes back',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: function () {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('METRICS_RECYCLE_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;

$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new HTTP_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('METRICS_RECYCLE_PORT'),
   workers: 2,
   maxRequests: 4,
   jitter: 0.0,
   metrics: '/metrics',
));
$Server->on(Events::RequestReceived, static function (Request $Request, Response $Response): Response {
   return $Response(body: (string) getmypid());
});
$Server->start();
PHP;

      // @ Reserve a free loopback port
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }

      $Environment = (array) getenv();
      $Environment['METRICS_RECYCLE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['METRICS_RECYCLE_PORT'] = (string) $port;
      // ! The production stop path: a CI environment makes a Foreground stop
      //   return instead of exit
      unset(
         $Environment['GITHUB_ACTIONS'],
         $Environment['TRAVIS'],
         $Environment['CIRCLECI'],
         $Environment['GITLAB_CI'],
         $Environment['GIT_EXEC_PATH'],
      );
      $Process = proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'memory_limit=256M', '-r', $Script],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment,
      );
      $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
      stream_set_blocking($Pipes[1], false);
      stream_set_blocking($Pipes[2], false);
      $output = '';
      $Read = static function () use ($Pipes, &$output): void {
         $output .= (string) stream_get_contents($Pipes[1]) . (string) stream_get_contents($Pipes[2]);
      };

      // ! One request on its own connection: [status, body]
      $Ask = static function (string $target) use ($port): array {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return [0, ''];
         }
         stream_set_timeout($Client, 5);
         @fwrite($Client, "GET {$target} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         $raw = (string) stream_get_contents($Client);
         fclose($Client);
         $at = strpos($raw, "\r\n\r\n");
         $status = preg_match('#^HTTP/1\.1 (\d{3})#', $raw, $Match) === 1 ? (int) $Match[1] : 0;

         return [$status, $at === false ? '' : substr($raw, $at + 4)];
      };
      $Total = static function (string $body): float {
         preg_match_all('/^http_requests_total(?:\{[^}]*\})? ([^ \n]+)$/m', $body, $Matches);

         return array_sum(array_map('floatval', $Matches[1]));
      };

      $Totals = [];
      $Statuses = [];
      $Workers = [];
      $answered = 0;
      $final = -1.0;
      $directory = '';
      $Files = [];
      $removed = false;
      try {
         // @ Wait until it accepts
         $deadline = hrtime(true) + 8_000_000_000;
         do {
            $Read();
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
            usleep(50_000);
         } while ($Client === false && hrtime(true) < $deadline);
         if ($Client !== false) {
            fclose($Client);
         }

         // @@ Waves of requests, a scrape after each: workers recycle under it
         for ($wave = 0; $wave < 6; $wave++) {
            for ($request = 0; $request < 3; $request++) {
               [$status, $body] = $Ask('/app');
               if ($status === 200) {
                  $answered++;
                  $Workers[(int) $body] = true;
               }
            }
            // ! Let the recycled workers stop, write and be folded
            usleep(1_200_000);
            [$status, $body] = $Ask('/metrics');
            $Statuses[] = $status;
            $Totals[] = $Total($body);
            $answered += $status === 200 ? 1 : 0;
            $Read();
         }

         // @ Every snapshot rewritten, every retired worker folded
         sleep(7);
         [$status, $body] = $Ask('/metrics');
         $Statuses[] = $status;
         $final = $Total($body);
         $Read();

         // ! What the instance directory holds once every retiree is folded
         foreach ((array) glob(BOOTGLY_STORAGE_DIR . "observability/*.{$port}/*") as $file) {
            $Files[] = basename((string) $file);
         }
         sort($Files);

         // @ An orderly stop of the master removes the instance directory
         if ($master > 0) {
            posix_kill($master, SIGTERM);
         }
         $deadline = hrtime(true) + 10_000_000_000;
         do {
            usleep(100_000);
            clearstatcache();
            $removed = glob(BOOTGLY_STORAGE_DIR . "observability/*.{$port}", GLOB_ONLYDIR) === [];
         } while ($removed === false && hrtime(true) < $deadline);
         $Read();
      }
      finally {
         // ! The whole session group; never PID 0/-1 (this runner's group)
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
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, "HTTP_Server_CLI.{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
         // ! A master killed here never removes its snapshot directory
         foreach ((array) glob(BOOTGLY_STORAGE_DIR . "observability/*.{$port}", GLOB_ONLYDIR) as $directory) {
            foreach ((array) glob("{$directory}/{,.}*", GLOB_BRACE) as $file) {
               if (is_file((string) $file)) {
                  @unlink((string) $file);
               }
            }
            @rmdir((string) $directory);
         }
      }

      $monotonic = true;
      for ($index = 1; $index < count($Totals); $index++) {
         $monotonic = $monotonic && $Totals[$index] >= $Totals[$index - 1];
      }
      yield assert(
         assertion: count($Statuses) === 7 && array_unique($Statuses) === [200],
         description: 'every scrape (tokenless loopback default) answered 200 — got ' . json_encode($Statuses)
      );
      yield assert(
         assertion: count($Workers) > 2,
         description: 'the workers recycled under the scrapes — ' . count($Workers) . ' worker PIDs answered'
      );
      yield assert(
         assertion: $monotonic,
         description: 'http_requests_total never decreased — got ' . json_encode($Totals)
      );
      yield assert(
         assertion: $final === (float) $answered,
         description: "once folded, the total is every request answered before the last scrape ({$answered}) — got {$final}"
      );
      $workers = count(array_filter($Files, static fn (string $file): bool => str_starts_with($file, 'worker-')));
      yield assert(
         assertion: $workers === 2 && in_array('retired.json', $Files, true),
         description: 'the master folded every retired worker: two worker files beside retired.json — got ' . json_encode($Files)
      );
      yield assert(
         assertion: $removed,
         description: 'an orderly stop (SIGTERM) removed the instance directory'
      );
      yield assert(
         assertion: str_contains($output, 'crashed') === false,
         description: 'no worker crashed'
      );
   }
);
