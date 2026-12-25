<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\EvictionDrain;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_STORAGE_DIR;
use const FILE_APPEND;
use const PHP_BINARY;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use function assert;
use function count;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getmypid;
use function glob;
use function hrtime;
use function is_resource;
use function json_encode;
use function posix_kill;
use function posix_setsid;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function rmdir;
use function rtrim;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_client;
use function trim;
use function unlink;
use function usleep;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Backend;


if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--eviction-drain-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $port = (int) ($_SERVER['argv'][3] ?? 0);
   $dbPort = (int) ($_SERVER['argv'][4] ?? 0);
   $logFile = (string) ($_SERVER['argv'][5] ?? '');
   $maxRequests = (int) ($_SERVER['argv'][6] ?? 0);
   if (realpath("{$root}/autoboot.php") === false || $port < 1024 || $dbPort < 1024 || $logFile === '') {
      exit(2);
   }
   @posix_setsid();
   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";
   Display::show(Display::NONE);

   TCP_Server_CLI::$stopTimeout = 5;
   TCP_Server_CLI::$drainTimeout = 10;

   $SQL = null;
   $get = static function () use (&$SQL, $dbPort): SQL {
      return $SQL ??= new SQL([
         'driver' => 'pgsql',
         'host' => '127.0.0.1',
         'port' => $dbPort,
         'timeout' => 6.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 4],
      ]);
   };
   $note = static function (string $line) use ($logFile): void {
      @file_put_contents($logFile, "{$line}\n", FILE_APPEND);
   };

   $Server = new HTTP_Server_CLI(Modes::Foreground);
   $Server->configure(
      new Configs(host: '127.0.0.1', port: $port, workers: 1, maxRequests: $maxRequests, jitter: 0.0),
      new Response\Configs(
         deferredEviction: true,
         Resources: ['DB' => static fn (): Database => new Database($get())]
      )
   );
   $Server->on(Events::RequestReceived, static function (Request $Request, Response $Response) use ($note): Response {
      $path = explode('?', $Request->URI)[0];
      $PID = (string) getmypid();

      if ($path === '/ping') {
         return $Response(body: "pong:{$PID}");
      }

      if ($path === '/clean') {
         $tag = (string) ($Request->queries['tag'] ?? 'x');

         return $Response->defer(static function (Response $Deferred) use ($note, $tag): void {
            try {
               $note("{$tag}:parked");
               $Deferred->sleep(10);
            }
            catch (Eviction $Eviction) {
               $note("{$tag}:evicted");

               throw $Eviction;
            }
            finally {
               $note("{$tag}:finally-in");
               $Deferred->DB->fetch('SELECT 1');
               $note("{$tag}:step-1");
               $Deferred->DB->fetch('SELECT 2');
               $note("{$tag}:step-2");
            }
         });
      }

      if ($path === '/longfin') {
         return $Response->defer(static function (Response $Deferred) use ($note): void {
            try {
               $note('longfin:parked');
               $Deferred->sleep(10);
            }
            finally {
               $note('longfin:finally-in');
               $Deferred->sleep(3);
               $note('longfin:finally-out');
            }
         });
      }

      return $Response(code: 404, body: 'not found');
   });
   $Server->start();
   exit(0);
}


/**
 * Worker drains (reload via SIGUSR2, client leaving mid-drain, and graceful
 * stop via SIGTERM) wait for in-flight evicted `finally` blocks to finish all
 * their awaits before exiting, still bounded by the drain/stop deadline; a
 * fast stop (SIGINT) while evicted `finally` work waits exits with zero
 * uncaught `FiberError`.
 */
return new Test(
   description: 'Eviction: reload and graceful stop wait for evicted finally awaits, and fast stop produces no FiberError',
   skip: function_exists('pcntl_fork') === false || function_exists('proc_open') === false,
   test: function () {
      $Backend = null;
      $dir = Temporaries::reserve('wpi-eviction-drain');
      $port = $port2 = $port3 = $port4 = $port5 = 0;

      $spawn = static function (int $port, int $dbPort, string $logFile, string $errFile, int $maxRequests = 0): array {
         $cmd = [
            PHP_BINARY,
            '-d',
            'opcache.jit=0',
            __FILE__,
            '--eviction-drain-probe',
            BOOTGLY_ROOT_BASE,
            (string) $port,
            (string) $dbPort,
            $logFile,
            (string) $maxRequests,
         ];

         $Proc = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes
         );
         assert(is_resource($Proc));
         $status = proc_get_status($Proc);

         return ['Proc' => $Proc, 'PID' => (int) $status['pid']];
      };

      $ping = static function (int $port, float $timeout = 3.0): string {
         $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $Socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.3);
            if ($Socket === false) {
               usleep(25_000);
               continue;
            }
            @fwrite($Socket, "GET /ping HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            stream_set_blocking($Socket, false);
            $buf = '';
            $readUntil = hrtime(true) + 1_000_000_000;
            while (hrtime(true) < $readUntil) {
               $r = [$Socket];
               $w = $e = null;
               if (@stream_select($r, $w, $e, 0, 25_000) !== 1) {
                  continue;
               }
               $chunk = @fread($Socket, 4096);
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $buf .= $chunk;
            }
            @fclose($Socket);
            $parts = explode("\r\n\r\n", $buf, 2);
            if (count($parts) === 2 && str_contains($parts[1], 'pong:')) {
               return trim($parts[1]);
            }
            usleep(25_000);
         }

         return '';
      };

      $waitLog = static function (string $logFile, string $needle, float $timeout = 6.0): bool {
         $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            if (file_exists($logFile) && str_contains((string) file_get_contents($logFile), $needle)) {
               return true;
            }
            usleep(20_000);
         }

         return false;
      };

      $waitExit = static function (mixed $Proc, float $timeout = 8.0): bool {
         $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $status = proc_get_status($Proc);
            if ($status['running'] === false) {
               return true;
            }
            usleep(25_000);
         }

         return false;
      };

      $killGroup = static function (array $Handle): void {
         $PID = $Handle['PID'];
         if ($PID > 0) {
            @posix_kill(-$PID, SIGKILL);
            @posix_kill($PID, SIGKILL);
         }
         if (is_resource($Handle['Proc'])) {
            @proc_close($Handle['Proc']);
         }
      };

      $openRequest = static function (int $port, string $path): mixed {
         $Socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         assert(is_resource($Socket));
         @fwrite($Socket, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");

         return $Socket;
      };

      try {
         // ! Each DB statement takes 0.25 s, so two sequential awaits take ~0.5 s
         $Backend = new Backend('pgsql', 0.25);

         // # (1) Reload (SIGUSR2) while evicted finally runs two awaits +
         //   (2) Client leaves mid-reload drain -> both awaits reach peer
         $port = Ports::reserve();
         $logFile = "{$dir}/reload.log";
         $errFile = "{$dir}/reload.err";
         $Handle = $spawn($port, $Backend->port, $logFile, $errFile);
         try {
            $before = $ping($port, 5.0);

            // (1a) Client leaves first, enters finally, THEN SIGUSR2 arrives
            $Socket = $openRequest($port, '/clean?tag=usr2');
            $parked1 = $waitLog($logFile, 'usr2:parked');
            fclose($Socket);
            $entered1 = $waitLog($logFile, 'usr2:finally-in');
            @posix_kill($Handle['PID'], SIGUSR2);
            $done1 = $waitLog($logFile, 'usr2:step-2', 6.0);

            // Wait for fresh worker PID after reload
            $after1 = '';
            $deadline = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $deadline) {
               $pong = $ping($port, 1.0);
               if ($pong !== '' && $pong !== $before) {
                  $after1 = $pong;
                  break;
               }
               usleep(50_000);
            }

            // (1b) Client connected when SIGUSR2 begins drain, leaves 0.15 s into drain
            $Socket2 = $openRequest($port, '/clean?tag=drain');
            $parked2 = $waitLog($logFile, 'drain:parked');
            @posix_kill($Handle['PID'], SIGUSR2);
            usleep(150_000);
            fclose($Socket2);
            $done2 = $waitLog($logFile, 'drain:step-2', 6.0);

            $logReload = file_exists($logFile) ? (string) file_get_contents($logFile) : '';
            $errReload = file_exists($errFile) ? (string) file_get_contents($errFile) : '';

            yield assert(
               assertion: $before !== '' && $parked1 && $entered1 && $done1
                  && $after1 !== '' && $after1 !== $before
                  && $parked2 && $done2
                  && str_contains($logReload, 'usr2:evicted')
                  && str_contains($logReload, 'drain:evicted')
                  && str_contains($errReload, 'FiberError') === false,
               description: 'Reload waits for evicted finally awaits (both before and during drain) with Eviction delivered: '
                  . json_encode([$before, $after1, $parked1, $entered1, $done1, $parked2, $done2, $logReload, $errReload])
            );
         }
         finally {
            $killGroup($Handle);
         }

         // # (2) Graceful stop (SIGTERM) waits for evicted finally's two awaits
         $port2 = Ports::reserve();
         $logFile2 = "{$dir}/term.log";
         $errFile2 = "{$dir}/term.err";
         $Handle2 = $spawn($port2, $Backend->port, $logFile2, $errFile2);
         try {
            $ready2 = $ping($port2, 5.0) !== '';
            $Socket = $openRequest($port2, '/clean?tag=term');
            $parked = $waitLog($logFile2, 'term:parked');
            fclose($Socket);
            $entered = $waitLog($logFile2, 'term:finally-in');
            @posix_kill($Handle2['PID'], SIGTERM);
            $exited = $waitExit($Handle2['Proc'], 8.0);
            $log2 = file_exists($logFile2) ? (string) file_get_contents($logFile2) : '';
            $err2 = file_exists($errFile2) ? (string) file_get_contents($errFile2) : '';

            yield assert(
               assertion: $ready2 && $parked && $entered && $exited
                  && str_contains($log2, 'term:evicted')
                  && str_contains($log2, 'term:step-1')
                  && str_contains($log2, 'term:step-2')
                  && str_contains($err2, 'FiberError') === false,
               description: 'Graceful SIGTERM stop finishes evicted finally awaits with Eviction delivered and no FiberError: '
                  . json_encode([$ready2, $parked, $entered, $exited, $log2, $err2])
            );
         }
         finally {
            $killGroup($Handle2);
         }

         // # (3) Fast stop (SIGINT) while evicted finally sleeps: zero uncaught FiberError
         $port3 = Ports::reserve();
         $logFile3 = "{$dir}/int.log";
         $errFile3 = "{$dir}/int.err";
         $Handle3 = $spawn($port3, $Backend->port, $logFile3, $errFile3);
         try {
            $ready3 = $ping($port3, 5.0) !== '';
            $Socket = $openRequest($port3, '/longfin');
            $parked = $waitLog($logFile3, 'longfin:parked');
            fclose($Socket);
            $entered = $waitLog($logFile3, 'longfin:finally-in');
            @posix_kill($Handle3['PID'], SIGINT);
            $exited = $waitExit($Handle3['Proc'], 5.0);
            $err3 = file_exists($errFile3) ? (string) file_get_contents($errFile3) : '';

            yield assert(
               assertion: $ready3 && $parked && $entered && $exited
                  && str_contains($err3, 'FiberError') === false
                  && str_contains($err3, 'Fatal error') === false,
               description: 'Fast SIGINT stop while evicted finally waits produces zero FiberError: '
                  . json_encode([$ready3, $parked, $entered, $exited, $err3])
            );
         }
         finally {
            $killGroup($Handle3);
         }

         // # (4) Re-entering drain() while Status::Stopping (SIGUSR2 -> 100 ms -> SIGTERM)
         //   waits for evicted finally awaits instead of exiting early (TCP_Server_CLI::drain exit point 1)
         $port4 = Ports::reserve();
         $logFile4 = "{$dir}/reenter.log";
         $errFile4 = "{$dir}/reenter.err";
         $Handle4 = $spawn($port4, $Backend->port, $logFile4, $errFile4);
         try {
            $ready4 = $ping($port4, 5.0) !== '';
            $Socket = $openRequest($port4, '/clean?tag=reenter');
            $parked = $waitLog($logFile4, 'reenter:parked');
            fclose($Socket);
            $entered = $waitLog($logFile4, 'reenter:finally-in');
            @posix_kill($Handle4['PID'], SIGUSR2);
            usleep(100_000);
            @posix_kill($Handle4['PID'], SIGTERM);
            $exited = $waitExit($Handle4['Proc'], 8.0);
            $log4 = file_exists($logFile4) ? (string) file_get_contents($logFile4) : '';
            $err4 = file_exists($errFile4) ? (string) file_get_contents($errFile4) : '';

            yield assert(
               assertion: $ready4 && $parked && $entered && $exited
                  && str_contains($log4, 'reenter:evicted')
                  && str_contains($log4, 'reenter:step-1')
                  && str_contains($log4, 'reenter:step-2')
                  && str_contains($err4, 'FiberError') === false,
               description: 'Re-entering drain() via SIGUSR2 then SIGTERM still finishes evicted finally awaits: '
                  . json_encode([$ready4, $parked, $entered, $exited, $log4, $err4])
            );
         }
         finally {
            $killGroup($Handle4);
         }

         // # (5) Worker recycle (maxRequests: 2) waits for evicted finally awaits before replacing the worker
         $port5 = Ports::reserve();
         $logFile5 = "{$dir}/recycle.log";
         $errFile5 = "{$dir}/recycle.err";
         $Handle5 = $spawn($port5, $Backend->port, $logFile5, $errFile5, maxRequests: 2);
         try {
            $before5 = $ping($port5, 5.0);
            $Socket = $openRequest($port5, '/clean?tag=recycle');
            $parked = $waitLog($logFile5, 'recycle:parked');
            fclose($Socket);
            $entered = $waitLog($logFile5, 'recycle:finally-in');
            // ! Request #2 (after /ping #1 + /clean) triggers maxRequests recycle while evicted finally waits
            $done5 = $waitLog($logFile5, 'recycle:step-2', 6.0);
            $after5 = '';
            $deadline = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $deadline) {
               $pong = $ping($port5, 1.0);
               if ($pong !== '' && $pong !== $before5) {
                  $after5 = $pong;
                  break;
               }
               usleep(50_000);
            }
            $log5 = file_exists($logFile5) ? (string) file_get_contents($logFile5) : '';
            $err5 = file_exists($errFile5) ? (string) file_get_contents($errFile5) : '';

            yield assert(
               assertion: $before5 !== '' && $parked && $entered && $done5
                  && $after5 !== '' && $after5 !== $before5
                  && str_contains($log5, 'recycle:evicted')
                  && str_contains($log5, 'recycle:step-1')
                  && str_contains($log5, 'recycle:step-2')
                  && str_contains($err5, 'FiberError') === false,
               description: 'Worker recycle (maxRequests) waits for evicted finally awaits before replacing worker: '
                  . json_encode([$before5, $after5, $parked, $entered, $done5, $log5, $err5])
            );
         }
         finally {
            $killGroup($Handle5);
         }
      }
      finally {
         $Backend?->stop();
         foreach ([$port, $port2, $port3, $port4, $port5] as $p) {
            if ($p > 0) {
               foreach (glob(rtrim(BOOTGLY_STORAGE_DIR, '/') . "/pids/HTTP_Server_CLI.{$p}.*") ?: [] as $pidFile) {
                  @unlink($pidFile);
               }
            }
         }
         foreach ([
            'reload.log', 'reload.err',
            'term.log', 'term.err',
            'int.log', 'int.err',
            'reenter.log', 'reenter.err',
            'recycle.log', 'recycle.err',
         ] as $name) {
            $path = "{$dir}/{$name}";
            file_exists($path) && @unlink($path);
         }
         @rmdir($dir);
      }
   }
);
