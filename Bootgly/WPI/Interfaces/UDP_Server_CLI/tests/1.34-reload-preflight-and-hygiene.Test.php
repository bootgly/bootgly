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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\UDP_Server_CLI;


return new Test(
   description: 'UDP_Server_CLI: reload preflight + post-drain drift recovery & Commands intact (44/R1-01/R1-03/R1-06), shutdown isolation (41), stdout-noise error FD (50), configurable preflightTimeout + worker respawn (47), read-only storage guard (43), busy-port reload rejection (63), symlink-flip deploy + boot-time flip + chdir + WorkingDirectory/PWD (58/70-UDP/R1-02/R1-04), reload widening fallback & instance-lock preflight (77/UDP-41), and script FD hygiene (49b)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false
      || function_exists('socket_create') === false,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('udp-beta3-cluster-b');
      // ! Dedicated sticky world-writable IPC dir so demoted workers can write
      //   synchronization markers even when the suite runs as root (UID 0).
      $ipcDir = Temporaries::reserve('udp-beta4-ipc');
      @chmod($ipcDir, 01777);
      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $isRoot = posix_geteuid() === 0;

      $Remove = static function (string $path) use (&$Remove): void {
         if (is_link($path) || is_dir($path) === false) {
            @unlink($path);
            return;
         }
         @chmod($path, 0700);
         foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $Remove("{$path}/{$entry}");
         }
         @rmdir($path);
      };

      $AskUdp = static function (int $port, string $payload = 'oi', string $host = '127.0.0.1'): string {
         $S = @stream_socket_client("udp://{$host}:{$port}", $c, $m, 0.5);
         if ($S === false) {
            return '';
         }
         stream_set_timeout($S, 0, 500_000);
         @fwrite($S, $payload);
         $reply = @fread($S, 256);
         fclose($S);

         return is_string($reply) ? trim($reply) : '';
      };

      $AskUdpUnconnected = static function (string $host, int $port, string $payload = 'oi'): string {
         $S = @stream_socket_server("udp://{$host}:0", $c, $m, STREAM_SERVER_BIND);
         if ($S === false) {
            return '';
         }
         stream_set_blocking($S, false);
         @stream_socket_sendto($S, $payload, 0, "{$host}:{$port}");
         $read = [$S];
         $write = null;
         $except = null;
         $reply = '';
         if (@stream_select($read, $write, $except, 0, 500_000) === 1) {
            $got = @stream_socket_recvfrom($S, 256);
            if (is_string($got)) {
               $reply = trim($got);
            }
         }
         fclose($S);

         return $reply;
      };

      $Stop = static function (mixed $Proc): void {
         if (is_resource($Proc) === false) {
            return;
         }
         $status = proc_get_status($Proc);
         if ($status['running'] && $status['pid'] > 0) {
            @posix_kill($status['pid'], SIGINT);
            $dl = hrtime(true) + 4_000_000_000;
            while (proc_get_status($Proc)['running'] && hrtime(true) < $dl) {
               usleep(50_000);
            }
            if (proc_get_status($Proc)['running']) {
               proc_terminate($Proc, SIGKILL);
            }
         }
         proc_close($Proc);
      };

      $CountScriptFds = static function (int $pid, string $scriptPath): int {
         if ($pid <= 0 || is_dir("/proc/{$pid}/fd") === false) {
            return -1;
         }
         $real = realpath($scriptPath);
         $count = 0;
         foreach (@scandir("/proc/{$pid}/fd") ?: [] as $e) {
            if (ctype_digit($e)) {
               $link = @readlink("/proc/{$pid}/fd/{$e}");
               if (is_string($link) && ($link === $real || $link === "{$real} (deleted)")) {
                  $count++;
               }
            }
         }
         return $count;
      };

      $p44 = Ports::reserve('udp');
      $p47 = Ports::reserve('udp');
      $p44d = Ports::reserve('udp');
      $p63a = Ports::reserve('udp');
      $p63b = Ports::reserve('udp');
      $p63c = Ports::reserve('udp');
      $p58 = Ports::reserve('udp');
      $pR101 = Ports::reserve('udp');
      $pR102 = Ports::reserve('udp');
      $p70 = Ports::reserve('udp');
      $p77w = Ports::reserve('udp');
      $p77f = Ports::reserve('udp');
      $p77v6 = Ports::reserve('udp');
      $p77t1 = Ports::reserve('udp');
      $p77t2 = Ports::reserve('udp');
      $p77a = Ports::reserve('udp');
      $p77b = Ports::reserve('udp');
      $p77s = Ports::reserve('udp');

      try {
         // ================================================================
         // # 1) Items 44, 41, 50, 43 & 49b on UDP_Server_CLI
         // ================================================================
         mkdir("{$root}/st44", 0700, true);
         $marker = "{$root}/udp-live";
         $routes = "{$root}/routes44.php";
         $srv = "{$root}/srv44.php";
         $log = "{$root}/44.log";
         file_put_contents($routes, '<?php $ver = "v1";');
         file_put_contents($srv, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st44');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         for (\$i = 1; \$i <= 40; \$i++) {
            echo str_repeat('U', 52) . " udp boot module {\$i} ... ok\\n";
         }
         touch('{$marker}');
         \$pid = getmypid();
         register_shutdown_function(static function () use (\$pid): void {
            if (getmypid() === \$pid) {
               @unlink('{$marker}');
            }
         });
         \$ver = 'v0';
         require '{$routes}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p44}, workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "{\$ver}:" . getmypid() . ":{\$in}");
         \$Server->start();
         PHP);

         $Proc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            BOOTGLY_ROOT_BASE
         );
         $pid = is_resource($Proc) ? (int) proc_get_status($Proc)['pid'] : 0;
         $preflightAbortOk = false;
         $shutdownIsoOk = false;
         $errorFdOk = false;
         $roStorageOk = true;
         $fdCounts = [];
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $firstReply = '';
            while (hrtime(true) < $dl) {
               $firstReply = $AskUdp($p44, 'ping');
               if (str_starts_with($firstReply, 'v1:')) {
                  break;
               }
               usleep(50_000);
            }
            $fdCounts[] = $CountScriptFds($pid, $srv);

            // Broken syntax, runtime exception, and premature die() all abort cleanly while keeping v1 serving
            $allKeptV1 = str_starts_with($firstReply, 'v1:') && is_file($marker);
            $syntaxAbortLine = '';
            foreach ([
               'syntax' => "<?php\n// 2\n// 3\n// 4\n// 5\n// 6\n// 7\n// 8\n// 9\n\$broken = ((1);\n",
               'throw' => '<?php throw new RuntimeException("udp-boom");',
               'die' => '<?php die();',
            ] as $label => $code) {
               $mark = strlen((string) @file_get_contents($log));
               file_put_contents($routes, $code);
               posix_kill($pid, SIGUSR2);
               $dlC = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dlC && str_contains(substr((string) @file_get_contents($log), $mark), 'Reload aborted:') === false) {
                  usleep(50_000);
               }
               $slice = substr((string) @file_get_contents($log), $mark);
               if ($label === 'syntax') {
                  foreach (explode("\n", $slice) as $line) {
                     if (str_contains($line, 'Reload aborted:')) {
                        $syntaxAbortLine = $line;
                        break;
                     }
                  }
               }
               if (
                  str_contains($slice, 'Reload aborted:') === false
                  || proc_get_status($Proc)['running'] === false
                  || $AskUdp($p44, 'ping') !== $firstReply
                  || is_file($marker) === false
               ) {
                  $allKeptV1 = false;
               }
            }
            $errorFdOk = $syntaxAbortLine !== ''
               && (str_contains($syntaxAbortLine, 'ParseError') || str_contains($syntaxAbortLine, 'syntax error'))
               && str_contains($syntaxAbortLine, 'routes44.php');

            // Read-only storage aborts UDP reload in preflight (non-root)
            if ($isRoot === false) {
               $markRo = strlen((string) @file_get_contents($log));
               file_put_contents($routes, '<?php $ver = "v2";');
               $ChmodR = static function (string $dir, int $mode) use (&$ChmodR): void {
                  foreach (@scandir($dir) ?: [] as $e) {
                     if ($e === '.' || $e === '..') {
                        continue;
                     }
                     $p = "{$dir}/{$e}";
                     if (is_dir($p)) {
                        $ChmodR($p, $mode);
                     }
                     else {
                        @chmod($p, $mode & 0666);
                     }
                  }
                  @chmod($dir, $mode);
               };
               $ChmodR("{$root}/st44", 0500);
               try {
                  posix_kill($pid, SIGUSR2);
                  $dlRo = hrtime(true) + 6_000_000_000;
                  while (hrtime(true) < $dlRo && str_contains(substr((string) @file_get_contents($log), $markRo), 'Reload aborted:') === false) {
                     usleep(50_000);
                  }
                  $sRo = substr((string) @file_get_contents($log), $markRo);
                  $roStorageOk = str_contains($sRo, 'Reload aborted:')
                     && str_contains($sRo, 'not writable')
                     && $AskUdp($p44, 'ping') === $firstReply;
               }
               finally {
                  $ChmodR("{$root}/st44", 0700);
               }
            }

            // 3 valid reloads: v2 -> v3 -> v4, marker stays intact, startup script FD stays 1!
            $curReply = $firstReply;
            foreach (['v2', 'v3', 'v4'] as $nextVer) {
               file_put_contents($routes, "<?php \$ver = '{$nextVer}';");
               posix_kill($pid, SIGUSR2);
               $dlN = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlN) {
                  $rep = $AskUdp($p44, 'ping');
                  if (str_starts_with($rep, "{$nextVer}:") && $rep !== $curReply) {
                     $curReply = $rep;
                     break;
                  }
                  usleep(50_000);
               }
               $fdCounts[] = $CountScriptFds($pid, $srv);
            }
            $preflightAbortOk = $allKeptV1 && str_starts_with($curReply, 'v4:');
            $shutdownIsoOk = is_file($marker);
         }
         finally {
            $Stop($Proc);
         }

         yield assert(
            assertion: $preflightAbortOk && $shutdownIsoOk && $errorFdOk && $roStorageOk && $fdCounts === [1, 1, 1, 1],
            description: 'UDP_Server_CLI reload preflight aborts syntax/throw/die/read-only-storage cleanly, preserves shutdown marker, surfaces error FD past stdout noise, and keeps script FD count at 1 (' . implode(',', $fdCounts) . ')'
         );

         // ================================================================
         // # 2) Item 47 on UDP: $preflightTimeout + worker respawn during preflight
         // ================================================================
         mkdir("{$root}/st47", 0700, true);
         $cfg47 = "{$root}/cfg47.php";
         $srv47 = "{$root}/srv47.php";
         $log47 = "{$root}/47.log";
         file_put_contents($cfg47, '<?php return ["timeout" => 2, "sleep" => 0, "ver" => "v1"];');
         file_put_contents($srv47, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st47');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg47}';
         UDP_Server_CLI::\$preflightTimeout = \$cfg['timeout'];
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false && \$cfg['sleep'] > 0) {
            sleep(\$cfg['sleep']);
         }
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p47}, workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => \$cfg['ver'] . ':' . getmypid());
         \$Server->start();
         PHP);

         $Proc47 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv47],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log47, 'w'], 2 => ['file', $log47, 'a']],
            $pipes47,
            BOOTGLY_ROOT_BASE
         );
         $pid47 = is_resource($Proc47) ? (int) proc_get_status($Proc47)['pid'] : 0;
         $udpTimeoutOk = false;
         $udpRespawnOk = false;
         $udpRaisedOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $first47 = '';
            while (hrtime(true) < $dl) {
               $first47 = $AskUdp($p47, 'ping');
               if (str_starts_with($first47, 'v1:')) {
                  break;
               }
               usleep(50_000);
            }
            $wPid1 = (int) substr($first47, 3);
            file_put_contents($cfg47, '<?php return ["timeout" => 2, "sleep" => 3, "ver" => "v2"];');
            posix_kill($pid47, SIGUSR2);
            usleep(300_000);
            if ($wPid1 > 0) {
               posix_kill($wPid1, SIGKILL);
            }
            $dlResp = hrtime(true) + 1_500_000_000;
            while (hrtime(true) < $dlResp) {
               $mid = $AskUdp($p47, 'ping');
               if (str_starts_with($mid, 'v1:') && (int) substr($mid, 3) !== $wPid1) {
                  $udpRespawnOk = true;
                  break;
               }
               usleep(50_000);
            }
            $dlTo = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlTo && str_contains((string) @file_get_contents($log47), 'timed out after 2s') === false) {
               usleep(50_000);
            }
            $l47 = (string) @file_get_contents($log47);
            $udpTimeoutOk = str_contains($l47, 'timed out after 2s')
               && str_contains($l47, 'UDP_Server_CLI::$preflightTimeout')
               && str_contains($l47, "the running server's value applies, so stop and start once after changing it");
         }
         finally {
            $Stop($Proc47);
         }

         file_put_contents($cfg47, '<?php return ["timeout" => 6, "sleep" => 2, "ver" => "v1"];');
         $Proc47b = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv47],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/47b.log", 'w'], 2 => ['file', "{$root}/47b.log", 'a']],
            $pipes47b,
            BOOTGLY_ROOT_BASE
         );
         $pid47b = is_resource($Proc47b) ? (int) proc_get_status($Proc47b)['pid'] : 0;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && str_starts_with($AskUdp($p47, 'ping'), 'v1:') === false) {
               usleep(50_000);
            }
            file_put_contents($cfg47, '<?php return ["timeout" => 6, "sleep" => 2, "ver" => "v2"];');
            posix_kill($pid47b, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlR && str_starts_with($AskUdp($p47, 'ping'), 'v2:') === false) {
               usleep(50_000);
            }
            $udpRaisedOk = str_starts_with($AskUdp($p47, 'ping'), 'v2:');
         }
         finally {
            $Stop($Proc47b);
         }

         yield assert(
            assertion: $udpTimeoutOk && $udpRespawnOk && $udpRaisedOk,
            description: 'Item 47 (UDP): UDP_Server_CLI::$preflightTimeout is configurable, cited in timeout log, and dead workers respawn during preflight wait'
         );

         // ================================================================
         // # 3) Item 44: post-drain drift re-check + live-worker recovery + lock & refork + Commands intact
         // ================================================================
         mkdir("{$root}/st44d", 0700, true);
         $routes44d = "{$root}/routes44d.php";
         $srv44d = "{$root}/srv44d.php";
         $slowEntered = "{$ipcDir}/slow-entered-44";
         $slowRelease = "{$ipcDir}/slow-release-44";
         file_put_contents($routes44d, '<?php $ver = "v1";');
         file_put_contents($srv44d, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st44d');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$ver = 'v0';
         require '{$routes44d}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Interactive);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p44d}, workers: 1));
         \$Server->on(Events::DatagramReceive, static function (string \$in) use (\$ver): string {
            if (\$in === 'slow') {
               file_put_contents('{$slowEntered}', (string) getmypid());
               \$limit = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < \$limit) {
                  clearstatcache(true, '{$slowRelease}');
                  if (is_file('{$slowRelease}')) {
                     break;
                  }
                  usleep(10_000);
               }
            }
            return "{\$ver}:{\$in}:" . getmypid();
         });
         \$Server->start();
         PHP);

         $pipes44d = [];
         $Proc44d = @proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv44d],
            [0 => ['pty'], 1 => ['pty'], 2 => ['pty']],
            $pipes44d,
            BOOTGLY_ROOT_BASE
         );
         if (is_resource($Proc44d) === false) {
            $Proc44d = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv44d],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes44d,
               BOOTGLY_ROOT_BASE
            );
         }
         foreach ([1, 2] as $fdIdx) {
            if (isSet($pipes44d[$fdIdx]) && is_resource($pipes44d[$fdIdx])) {
               stream_set_blocking($pipes44d[$fdIdx], false);
            }
         }
         $out44d = '';
         $Drain44d = static function () use (&$pipes44d, &$out44d): void {
            foreach ([1, 2] as $fdIdx) {
               if (isSet($pipes44d[$fdIdx]) === false || is_resource($pipes44d[$fdIdx]) === false) {
                  continue;
               }
               while (is_string($chunk = @fread($pipes44d[$fdIdx], 65_536)) && $chunk !== '') {
                  $out44d .= $chunk;
               }
            }
         };
         $pid44d = is_resource($Proc44d) ? (int) proc_get_status($Proc44d)['pid'] : 0;
         $driftSlowReplyOk = false;
         $driftAbortedOk = false;
         $driftRecoveredOk = false;
         $lockIntactOk = false;
         $postAbortReforkOk = false;
         $commandsStatusOk = false;
         $commandsReloadOk = false;
         $commandsStopOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $init44d = '';
            while (hrtime(true) < $dl) {
               $Drain44d();
               $init44d = $AskUdp($p44d, 'ping');
               if (str_starts_with($init44d, 'v1:ping:') && str_contains($out44d, 'Entering in Interactive mode...')) {
                  break;
               }
               usleep(50_000);
            }
            $workerPid1 = (int) substr($init44d, strlen('v1:ping:'));

            // Park the single worker inside its datagram handler so terminate() waits
            $SlowClient = @stream_socket_client("udp://127.0.0.1:{$p44d}", $sc, $sm, 1.0);
            if (is_resource($SlowClient)) {
               stream_set_timeout($SlowClient, 6);
               @fwrite($SlowClient, 'slow');
            }
            $dlEnter = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $dlEnter) {
               $Drain44d();
               clearstatcache(true, $slowEntered);
               if (is_file($slowEntered)) {
                  break;
               }
               usleep(20_000);
            }

            // Trigger reload via SIGUSR2: initial preflight passes while worker is busy,
            // then terminate() begins waiting for the worker.
            $Drain44d();
            $mark44d = strlen($out44d);
            posix_kill($pid44d, SIGUSR2);
            $dlReloading = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlReloading
               && str_contains(substr($out44d, $mark44d), 'Reloading (graceful re-exec)...') === false
            ) {
               $Drain44d();
               usleep(20_000);
            }

            // Corrupt the loaded file during worker termination, then release the worker
            file_put_contents($routes44d, "<?php\n\$broken = ((1);\n");
            file_put_contents($slowRelease, 'go');

            $slowReply = is_resource($SlowClient) ? trim((string) @fread($SlowClient, 256)) : '';
            if (is_resource($SlowClient)) {
               fclose($SlowClient);
            }
            $driftSlowReplyOk = $slowReply === "v1:slow:{$workerPid1}";

            // Wait for post-drain re-preflight abort
            $dlAbort = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlAbort
               && str_contains(substr($out44d, $mark44d), 'Reload aborted:') === false
            ) {
               $Drain44d();
               usleep(25_000);
            }
            $Drain44d();
            $slice44d = substr($out44d, $mark44d);
            $driftAbortedOk = str_contains($slice44d, 'Reload aborted:')
               && (str_contains($slice44d, 'ParseError') || str_contains($slice44d, 'syntax error'))
               && str_contains($slice44d, 'routes44d.php');

            // Master stays alive and respawns a fresh v1 worker from memory
            $dlRec = hrtime(true) + 8_000_000_000;
            $recoveredReply = '';
            while (hrtime(true) < $dlRec) {
               $Drain44d();
               $recoveredReply = $AskUdp($p44d, 'ping');
               if (str_starts_with($recoveredReply, 'v1:ping:')) {
                  break;
               }
               usleep(50_000);
            }
            $workerPid2 = str_starts_with($recoveredReply, 'v1:ping:')
               ? (int) substr($recoveredReply, strlen('v1:ping:'))
               : 0;
            $driftRecoveredOk = proc_get_status($Proc44d)['running'] === true
               && $workerPid1 > 0
               && $workerPid2 > 0
               && $workerPid2 !== $workerPid1;

            // M03 pin: State->clean() did not run before the drift check — state + kernel lock still held
            $pidFile44d = "{$root}/st44d/pids/UDP_Server_CLI.{$p44d}.json";
            $lockFile44d = "{$root}/st44d/pids/UDP_Server_CLI.{$p44d}.lock";
            clearstatcache(true);
            if (is_file($pidFile44d) && is_file($lockFile44d)) {
               $LockHandle = @fopen($lockFile44d, 'r+');
               if (is_resource($LockHandle)) {
                  $lockIntactOk = @flock($LockHandle, LOCK_EX | LOCK_NB) === false;
                  fclose($LockHandle);
               }
            }

            // M14 pin: Process->reloading was reset to false — killing the respawned worker reforks a new one
            if ($workerPid2 > 0) {
               posix_kill($workerPid2, SIGKILL);
               $dlRefork = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dlRefork) {
                  $Drain44d();
                  $afterKill = $AskUdp($p44d, 'ping');
                  if (str_starts_with($afterKill, 'v1:ping:')) {
                     $workerPid3 = (int) substr($afterKill, strlen('v1:ping:'));
                     if ($workerPid3 > 0 && $workerPid3 !== $workerPid2) {
                        $postAbortReforkOk = true;
                        break;
                     }
                  }
                  usleep(50_000);
               }
            }

            // Commands channel remained armed: `status` renders Worker #01 on the live server
            if (isSet($pipes44d[0]) && is_resource($pipes44d[0])) {
               $Drain44d();
               $markStatus = strlen($out44d);
               @fwrite($pipes44d[0], "status\n");
               $dlSt = hrtime(true) + 5_000_000_000;
               while (
                  hrtime(true) < $dlSt
                  && str_contains(substr($out44d, $markStatus), 'Worker #01') === false
               ) {
                  $Drain44d();
                  usleep(30_000);
               }
               $Drain44d();
               $commandsStatusOk = str_contains(substr($out44d, $markStatus), 'Worker #01');

               // Fix code and reload cleanly through Interactive `reload` command
               $markReloadCmd = strlen($out44d);
               file_put_contents($routes44d, '<?php $ver = "v2";');
               @fwrite($pipes44d[0], "reload\n");
               $dlV2 = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlV2) {
                  $Drain44d();
                  if (
                     str_contains(substr($out44d, $markReloadCmd), 'Entering in Interactive mode...')
                     && str_starts_with($AskUdp($p44d, 'ping'), 'v2:ping:')
                  ) {
                     $commandsReloadOk = true;
                     break;
                  }
                  usleep(50_000);
               }

               // Interactive `stop` command stops the reloaded master cleanly (exit 0)
               @fwrite($pipes44d[0], "stop\n");
               $dlStop = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dlStop && proc_get_status($Proc44d)['running']) {
                  $Drain44d();
                  usleep(30_000);
               }
               $Drain44d();
               $stFinal = proc_get_status($Proc44d);
               $commandsStopOk = $stFinal['running'] === false && $stFinal['exitcode'] === 0;
            }
         }
         finally {
            foreach ($pipes44d as $Pipe44d) {
               if (is_resource($Pipe44d)) {
                  @fclose($Pipe44d);
               }
            }
            $Stop($Proc44d);
         }

         $driftDiag = json_encode([
            'slowReply' => $driftSlowReplyOk,
            'aborted' => $driftAbortedOk,
            'recovered' => $driftRecoveredOk,
            'lockIntact' => $lockIntactOk,
            'postAbortRefork' => $postAbortReforkOk,
            'status' => $commandsStatusOk,
            'reload' => $commandsReloadOk,
            'stop' => $commandsStopOk,
         ]);
         yield assert(
            assertion: $driftSlowReplyOk
               && $driftAbortedOk
               && $driftRecoveredOk
               && $lockIntactOk
               && $postAbortReforkOk
               && $commandsStatusOk
               && $commandsReloadOk
               && $commandsStopOk,
            description: "Item 44 (UDP): post-drain file drift aborts reload, keeps state lock held, respawns + reforks live worker, and keeps Interactive Commands armed: {$driftDiag}"
         );

         // ================================================================
         // # 4) Item 63 + M12: busy-port reload rejection, same-port reload, free new-port reload & env scrub
         // ================================================================
         mkdir("{$root}/st63", 0700, true);
         $cfg63 = "{$root}/cfg63.php";
         $srv63 = "{$root}/srv63.php";
         $log63 = "{$root}/63.log";
         file_put_contents($cfg63, "<?php return ['port' => {$p63a}, 'ver' => 'v1'];");
         file_put_contents($srv63, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st63');
         \$preStartTarget = getenv('BOOTGLY_RELOAD_PREFLIGHT') === false
            && getenv('BOOTGLY_PREFLIGHT_UDP_TARGET') !== false
            ? 'preleaked'
            : 'preclean';
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg63}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: (int) \$cfg['port'], workers: 1));
         \$Server->on(Events::DatagramReceive, static function (string \$in) use (\$cfg, \$preStartTarget): string {
            \$leaked = getenv('BOOTGLY_PREFLIGHT_UDP_TARGET') !== false ? 'leaked' : 'clean';
            return "{\$cfg['ver']}:{\$cfg['port']}:" . getmypid() . ":{\$leaked}:{\$preStartTarget}";
         });
         \$Server->start();
         PHP);

         // Hold $p63b with a plain PHP UDP stream (carries SO_REUSEADDR on Linux)
         $Blocker63 = @stream_socket_server("udp://127.0.0.1:{$p63b}", $bc, $bm, STREAM_SERVER_BIND);
         // M12 pin: preset BOOTGLY_PREFLIGHT_UDP_TARGET in launch env — must be scrubbed
         // before workers boot AND must not defeat the busy-port probe on $p63b.
         $env63 = (array) getenv();
         $env63['BOOTGLY_PREFLIGHT_UDP_TARGET'] = "127.0.0.1:{$p63b}";
         $Proc63 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv63],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log63, 'w'], 2 => ['file', $log63, 'a']],
            $pipes63,
            BOOTGLY_ROOT_BASE,
            $env63
         );
         $pid63 = is_resource($Proc63) ? (int) proc_get_status($Proc63)['pid'] : 0;
         $busyPortAbortedOk = false;
         $samePortReloadOk = false;
         $freeNewPortReloadOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $rep63a = '';
            while (hrtime(true) < $dl) {
               $rep63a = $AskUdp($p63a, 'oi');
               if (str_starts_with($rep63a, "v1:{$p63a}:") && str_contains($rep63a, ':clean:')) {
                  break;
               }
               usleep(50_000);
            }

            // (a) Reload to occupied port $p63b -> aborts with port cited, $p63a keeps serving v1
            $mark63 = strlen((string) @file_get_contents($log63));
            file_put_contents($cfg63, "<?php return ['port' => {$p63b}, 'ver' => 'v2'];");
            posix_kill($pid63, SIGUSR2);
            $dlBusy = hrtime(true) + 6_000_000_000;
            while (
               hrtime(true) < $dlBusy
               && str_contains(substr((string) @file_get_contents($log63), $mark63), 'Reload aborted:') === false
            ) {
               usleep(50_000);
            }
            $slice63 = substr((string) @file_get_contents($log63), $mark63);
            $busyPortAbortedOk = is_resource($Blocker63)
               && str_starts_with($rep63a, "v1:{$p63a}:")
               && str_contains($rep63a, ':clean:')
               && str_contains($slice63, 'Reload aborted:')
               && str_contains($slice63, (string) $p63b)
               && proc_get_status($Proc63)['running'] === true
               && $AskUdp($p63a, 'oi') === $rep63a;

            // (b) Reload on same port $p63a -> skips exclusive probe, succeeds onto v2, env scrubbed before start()
            file_put_contents($cfg63, "<?php return ['port' => {$p63a}, 'ver' => 'v2'];");
            posix_kill($pid63, SIGUSR2);
            $dlSame = hrtime(true) + 10_000_000_000;
            $rep63Same = '';
            while (hrtime(true) < $dlSame) {
               $rep63Same = $AskUdp($p63a, 'oi');
               if (str_starts_with($rep63Same, "v2:{$p63a}:") && str_ends_with($rep63Same, ':clean:preclean')) {
                  $samePortReloadOk = true;
                  break;
               }
               usleep(50_000);
            }

            // (c) Reload to free new port $p63c -> probe passes, switches serving to $p63c cleanly
            file_put_contents($cfg63, "<?php return ['port' => {$p63c}, 'ver' => 'v3'];");
            posix_kill($pid63, SIGUSR2);
            $dlFree = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlFree) {
               $rep63New = $AskUdp($p63c, 'oi');
               if (str_starts_with($rep63New, "v3:{$p63c}:") && str_ends_with($rep63New, ':clean:preclean')) {
                  $freeNewPortReloadOk = true;
                  break;
               }
               usleep(50_000);
            }
         }
         finally {
            $Stop($Proc63);
            if (is_resource($Blocker63)) {
               fclose($Blocker63);
            }
         }

         yield assert(
            assertion: $busyPortAbortedOk && $samePortReloadOk && $freeNewPortReloadOk,
            description: 'Item 63 (UDP): reload to occupied port aborts while original port keeps serving, same-port reload succeeds, free new-port reload switches cleanly, and preset/reload target env is scrubbed'
         );

         // ================================================================
         // # 5) Item 58-UDP + R1-04: symlink-flip deploy (with chdir(__DIR__)) reloads with constant script FD count 1
         // ================================================================
         $deployDir = "{$root}/deploy58";
         mkdir("{$root}/st58", 0700, true);
         foreach (['1', '2', '3'] as $rel) {
            mkdir("{$deployDir}/versoes/{$rel}", 0700, true);
            file_put_contents("{$deployDir}/versoes/{$rel}/udp.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            chdir(__DIR__);
            define('BOOTGLY_STORAGE_BASE', '{$root}/st58');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
            \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p58}, workers: 1));
            \$Server->on(Events::DatagramReceive, static fn (string \$in): string => basename(__DIR__) . ':' . getmypid());
            \$Server->start();
            PHP);
         }
         symlink('versoes/1', "{$deployDir}/atual");

         $CountMatchingFds = static function (int $pid, string $basename): int {
            if ($pid <= 0 || is_dir("/proc/{$pid}/fd") === false) {
               return -1;
            }
            $count = 0;
            foreach (@scandir("/proc/{$pid}/fd") ?: [] as $e) {
               if (ctype_digit($e)) {
                  $link = @readlink("/proc/{$pid}/fd/{$e}");
                  if (is_string($link) && (str_ends_with($link, "/{$basename}") || str_ends_with($link, "/{$basename} (deleted)"))) {
                     $count++;
                  }
               }
            }
            return $count;
         };

         $log58 = "{$root}/58.log";
         $env58 = (array) getenv();
         $env58['PWD'] = $deployDir;
         $Proc58 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/udp.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log58, 'w'], 2 => ['file', $log58, 'a']],
            $pipes58,
            $deployDir,
            $env58
         );
         $pid58 = is_resource($Proc58) ? (int) proc_get_status($Proc58)['pid'] : 0;
         $symlinkVersions = [];
         $symlinkFds = [];
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl) {
               $rep = $AskUdp($p58, 'oi');
               if (str_starts_with($rep, '1:')) {
                  $symlinkVersions[] = '1';
                  break;
               }
               usleep(50_000);
            }
            $symlinkFds[] = $CountMatchingFds($pid58, 'udp.php');

            foreach (['2', '3'] as $nextRel) {
               @unlink("{$deployDir}/atual.next");
               symlink("versoes/{$nextRel}", "{$deployDir}/atual.next");
               rename("{$deployDir}/atual.next", "{$deployDir}/atual");
               posix_kill($pid58, SIGUSR2);
               $dlFlip = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlFlip) {
                  $rep = $AskUdp($p58, 'oi');
                  if (str_starts_with($rep, "{$nextRel}:")) {
                     $symlinkVersions[] = $nextRel;
                     break;
                  }
                  usleep(50_000);
               }
               $symlinkFds[] = $CountMatchingFds($pid58, 'udp.php');
            }
         }
         finally {
            $Stop($Proc58);
         }

         yield assert(
            assertion: $symlinkVersions === ['1', '2', '3']
               && $symlinkFds === [1, 1, 1]
               && str_contains((string) @file_get_contents($log58), 'Reload aborted:') === false,
            description: 'Item 58 + R1-04 (UDP): symlink-flip deploys with chdir(__DIR__) reload through atual -> versoes/{1,2,3} with constant script FD count 1 (' . implode(',', $symlinkFds) . ')'
         );

         // ================================================================
         // # 6) R1-01 + M08 + M09: hardlinked 3rd release mid-drain symlink flip & SIGTERM during re-prove
         // ================================================================
         $deployR101 = "{$root}/deployR101";
         mkdir("{$root}/stR101", 0700, true);
         $r101Entered = "{$ipcDir}/r101-entered";
         $r101Release = "{$ipcDir}/r101-release";
         $r101Reprove = "{$ipcDir}/r101-reprove";
         $r101Script = <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/stR101');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$tag = basename(__DIR__);
         \$ver = 'ok';
         require __DIR__ . '/routes.php';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$pR101}, workers: 1));
         \$Server->on(Events::DatagramReceive, static function (string \$in) use (\$tag, \$ver): string {
            if (\$in === 'slow') {
               file_put_contents('{$r101Entered}', (string) getmypid());
               \$limit = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < \$limit) {
                  clearstatcache(true, '{$r101Release}');
                  if (is_file('{$r101Release}')) {
                     break;
                  }
                  usleep(10_000);
               }
            }
            return "{\$tag}:{\$ver}:" . getmypid();
         });
         \$Server->start();
         PHP;
         foreach (['1', '2', '3'] as $rel) {
            mkdir("{$deployR101}/versoes/{$rel}", 0700, true);
         }
         file_put_contents("{$deployR101}/versoes/1/udp.php", $r101Script);
         file_put_contents("{$deployR101}/versoes/2/udp.php", $r101Script);
         // Hardlink release 3 entry script to release 2 (identical dev/ino/size/mtime/hash)
         link("{$deployR101}/versoes/2/udp.php", "{$deployR101}/versoes/3/udp.php");
         file_put_contents("{$deployR101}/versoes/1/routes.php", '<?php $ver = "ok";');
         file_put_contents("{$deployR101}/versoes/2/routes.php", '<?php $ver = "ok";');
         file_put_contents("{$deployR101}/versoes/3/routes.php", '<?php $broken = ((;');
         symlink('versoes/1', "{$deployR101}/atual");

         $logR101 = "{$root}/r101.log";
         $ProcR101 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/udp.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logR101, 'w'], 2 => ['file', $logR101, 'a']],
            $pipesR101,
            $deployR101
         );
         $pidR101 = is_resource($ProcR101) ? (int) proc_get_status($ProcR101)['pid'] : 0;
         $hardlinkAbortedOk = false;
         $hardlinkRecoveredOk = false;
         $reproveStopOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $initR101 = '';
            while (hrtime(true) < $dl) {
               $initR101 = $AskUdp($pR101, 'oi');
               if (str_starts_with($initR101, '1:ok:')) {
                  break;
               }
               usleep(50_000);
            }

            // (a) R1-01: park worker on slow, flip 1 -> 2 + SIGUSR2, mid-drain flip 2 -> 3 (hardlinked entry, broken routes)
            $SlowR101 = @stream_socket_client("udp://127.0.0.1:{$pR101}", $sc, $sm, 1.0);
            if (is_resource($SlowR101)) {
               stream_set_timeout($SlowR101, 6);
               @fwrite($SlowR101, 'slow');
            }
            $dlEnter = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $dlEnter) {
               clearstatcache(true, $r101Entered);
               if (is_file($r101Entered)) {
                  break;
               }
               usleep(20_000);
            }

            $markR101 = strlen((string) @file_get_contents($logR101));
            @unlink("{$deployR101}/atual.next");
            symlink('versoes/2', "{$deployR101}/atual.next");
            rename("{$deployR101}/atual.next", "{$deployR101}/atual");
            posix_kill($pidR101, SIGUSR2);
            $dlRel = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlRel
               && str_contains(substr((string) @file_get_contents($logR101), $markR101), 'Reloading (graceful re-exec)...') === false
            ) {
               usleep(20_000);
            }

            // Flip to hardlinked broken release 3 during drain, then release slow worker
            @unlink("{$deployR101}/atual.next");
            symlink('versoes/3', "{$deployR101}/atual.next");
            rename("{$deployR101}/atual.next", "{$deployR101}/atual");
            file_put_contents($r101Release, 'go');
            if (is_resource($SlowR101)) {
               @fread($SlowR101, 256);
               fclose($SlowR101);
            }

            $dlAb = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlAb
               && str_contains(substr((string) @file_get_contents($logR101), $markR101), 'Reload aborted:') === false
            ) {
               usleep(25_000);
            }
            $sliceR101 = substr((string) @file_get_contents($logR101), $markR101);
            $hardlinkAbortedOk = str_contains($sliceR101, 'Reload aborted:')
               && str_contains($sliceR101, 'versoes/3/routes.php');

            $dlRec = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlRec) {
               if (str_starts_with($AskUdp($pR101, 'oi'), '1:ok:')) {
                  $hardlinkRecoveredOk = proc_get_status($ProcR101)['running'] === true;
                  break;
               }
               usleep(50_000);
            }

            // (b) M09 pin: SIGTERM arriving during masked post-drain re-prove ends the master promptly
            @unlink($r101Entered);
            @unlink($r101Release);
            @unlink($r101Reprove);
            $SlowStop = @stream_socket_client("udp://127.0.0.1:{$pR101}", $sc, $sm, 1.0);
            if (is_resource($SlowStop)) {
               stream_set_timeout($SlowStop, 6);
               @fwrite($SlowStop, 'slow');
            }
            $dlEnter2 = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $dlEnter2) {
               clearstatcache(true, $r101Entered);
               if (is_file($r101Entered)) {
                  break;
               }
               usleep(20_000);
            }

            $markStop = strlen((string) @file_get_contents($logR101));
            @unlink("{$deployR101}/atual.next");
            symlink('versoes/2', "{$deployR101}/atual.next");
            rename("{$deployR101}/atual.next", "{$deployR101}/atual");
            posix_kill($pidR101, SIGUSR2);
            $dlRel2 = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlRel2
               && str_contains(substr((string) @file_get_contents($logR101), $markStop), 'Reloading (graceful re-exec)...') === false
            ) {
               usleep(20_000);
            }

            // Mutate routes.php so post-drain re-prove blocks for 7s, then release slow worker
            file_put_contents("{$deployR101}/versoes/2/routes.php", <<<PHP
            <?php
            \$ver = 'slow-reprove';
            if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false) {
               file_put_contents('{$r101Reprove}', '1');
               sleep(7);
            }
            PHP);
            file_put_contents($r101Release, 'go');
            if (is_resource($SlowStop)) {
               @fread($SlowStop, 256);
               fclose($SlowStop);
            }

            $dlRep = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $dlRep) {
               clearstatcache(true, $r101Reprove);
               if (is_file($r101Reprove)) {
                  break;
               }
               usleep(20_000);
            }
            if (is_file($r101Reprove)) {
               $stopSent = hrtime(true);
               posix_kill($pidR101, SIGTERM);
               $dlExit = $stopSent + 3_000_000_000;
               while (hrtime(true) < $dlExit && proc_get_status($ProcR101)['running']) {
                  usleep(20_000);
               }
               $stStop = proc_get_status($ProcR101);
               $reproveStopOk = $stStop['running'] === false
                  && $stStop['exitcode'] === 0
                  && (hrtime(true) - $stopSent) < 3_000_000_000;
            }
         }
         finally {
            $Stop($ProcR101);
         }

         $r101Diag = json_encode([
            'hardlinkAborted' => $hardlinkAbortedOk,
            'hardlinkRecovered' => $hardlinkRecoveredOk,
            'reproveStop' => $reproveStopOk,
         ]);
         yield assert(
            assertion: $hardlinkAbortedOk && $hardlinkRecoveredOk && $reproveStopOk,
            description: "R1-01 + M09 (UDP): mid-drain flip to hardlinked broken release aborts & recovers live worker, and SIGTERM interrupts masked re-prove promptly: {$r101Diag}"
         );

         // ================================================================
         // # 7) R1-02: symlink flip while fresh reloaded image boots preserves symlink for later reloads
         // ================================================================
         $deployR102 = "{$root}/deployR102";
         mkdir("{$root}/stR102", 0700, true);
         $r102Arm = "{$ipcDir}/r102-arm";
         $r102Boot2 = "{$ipcDir}/r102-boot2";
         $r102Go2 = "{$ipcDir}/r102-go2";
         foreach (['1', '2', '3', '4'] as $rel) {
            mkdir("{$deployR102}/versoes/{$rel}", 0700, true);
            file_put_contents("{$deployR102}/versoes/{$rel}/udp.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            define('BOOTGLY_STORAGE_BASE', '{$root}/stR102');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
            \$tag = basename(__DIR__);
            if (\$tag === '2' && getenv('BOOTGLY_RELOAD_PREFLIGHT') === false && is_file('{$r102Arm}')) {
               file_put_contents('{$r102Boot2}', (string) getmypid());
               \$lim = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < \$lim) {
                  clearstatcache(true, '{$r102Go2}');
                  if (is_file('{$r102Go2}')) {
                     break;
                  }
                  usleep(10_000);
               }
            }
            \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$pR102}, workers: 1));
            \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "{\$tag}:" . getmypid());
            \$Server->start();
            PHP);
         }
         symlink('versoes/1', "{$deployR102}/atual");

         $logR102 = "{$root}/r102.log";
         $ProcR102 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/udp.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logR102, 'w'], 2 => ['file', $logR102, 'a']],
            $pipesR102,
            $deployR102
         );
         $pidR102 = is_resource($ProcR102) ? (int) proc_get_status($ProcR102)['pid'] : 0;
         $r102Ok = false;
         $r102Fds = [];
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && str_starts_with($AskUdp($pR102, 'oi'), '1:') === false) {
               usleep(50_000);
            }
            $r102Fds[] = $CountMatchingFds($pidR102, 'udp.php');

            // Arm boot-2 gate, flip to release 2 + SIGUSR2
            file_put_contents($r102Arm, '1');
            @unlink("{$deployR102}/atual.next");
            symlink('versoes/2', "{$deployR102}/atual.next");
            rename("{$deployR102}/atual.next", "{$deployR102}/atual");
            posix_kill($pidR102, SIGUSR2);

            // Wait until real release 2 image is mid-boot BEFORE start()
            $dlB2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlB2) {
               clearstatcache(true, $r102Boot2);
               if (is_file($r102Boot2)) {
                  break;
               }
               usleep(20_000);
            }

            // Flip symlink to release 3 and send SIGUSR2 while release 2 is still booting
            @unlink("{$deployR102}/atual.next");
            symlink('versoes/3', "{$deployR102}/atual.next");
            rename("{$deployR102}/atual.next", "{$deployR102}/atual");
            posix_kill($pidR102, SIGUSR2);
            file_put_contents($r102Go2, 'go');

            $got3 = false;
            $dl3 = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl3) {
               if (str_starts_with($AskUdp($pR102, 'oi'), '3:')) {
                  $got3 = true;
                  break;
               }
               usleep(50_000);
            }
            $r102Fds[] = $CountMatchingFds($pidR102, 'udp.php');

            // Subsequent flip to release 4 still tracks atual/udp.php
            @unlink("{$deployR102}/atual.next");
            symlink('versoes/4', "{$deployR102}/atual.next");
            rename("{$deployR102}/atual.next", "{$deployR102}/atual");
            posix_kill($pidR102, SIGUSR2);
            $got4 = false;
            $dl4 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl4) {
               if (str_starts_with($AskUdp($pR102, 'oi'), '4:')) {
                  $got4 = true;
                  break;
               }
               usleep(50_000);
            }
            $r102Fds[] = $CountMatchingFds($pidR102, 'udp.php');
            $r102Ok = $got3 && $got4 && $r102Fds === [1, 1, 1];
         }
         finally {
            $Stop($ProcR102);
         }

         yield assert(
            assertion: $r102Ok,
            description: 'R1-02 (UDP): symlink flip during reloaded image boot preserves symlink for releases 3 and 4 with constant script FD count 1 (' . implode(',', $r102Fds) . ')'
         );

         // ================================================================
         // # 8) R1-06 + Item 77 Reflection pins: collide(), compare(), decode() & locate()
         // ================================================================
         $CollideRef = new ReflectionMethod(UDP_Server_CLI::class, 'collide');
         $collideCases = [
            'any4-vs-v4' => [[AF_INET, '0.0.0.0', 9000], [AF_INET, '127.0.0.1', 9000], true],
            'v4-vs-any4' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '0.0.0.0', 9000], true],
            'any4-vs-v6' => [[AF_INET, '0.0.0.0', 9000], [AF_INET6, '::1', 9000], false],
            'any6-vs-v4' => [[AF_INET6, '::', 9000], [AF_INET, '127.0.0.1', 9000], true],
            'v4-vs-any6' => [[AF_INET, '127.0.0.1', 9000], [AF_INET6, '::', 9000], true],
            'any6-vs-v6' => [[AF_INET6, '::', 9000], [AF_INET6, '::1', 9000], true],
            'mapped-vs-v4' => [[AF_INET6, '::ffff:127.0.0.1', 9000], [AF_INET, '127.0.0.1', 9000], true],
            'v4-distinct' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '127.0.0.2', 9000], false],
            'port-distinct' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '127.0.0.1', 9001], false],
            'zone-distinct' => [[AF_INET6, 'fe80::1%eth0', 9000], [AF_INET6, 'fe80::1%eth1', 9000], false],
            'zone-same' => [[AF_INET6, 'fe80::1%eth0', 9000], [AF_INET6, 'fe80::1%eth0', 9000], true],
         ];
         $collideFailed = [];
         foreach ($collideCases as $name => [$a, $b, $expected]) {
            $got = $CollideRef->invoke(null, $a, $b);
            if ($got !== $expected) {
               $collideFailed[] = $name;
            }
         }

         $CompareRef = new ReflectionMethod(UDP_Server_CLI::class, 'compare');
         $compareCases = [
            'v4-same' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '127.0.0.1', 9000], true],
            'v4-vs-any4' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '0.0.0.0', 9000], false],
            'v4-vs-any6' => [[AF_INET, '127.0.0.1', 9000], [AF_INET6, '::', 9000], false],
            'v6-canon' => [[AF_INET6, '::1', 9000], [AF_INET6, '0:0:0:0:0:0:0:1', 9000], true],
            'mapped-eq-v4' => [[AF_INET6, '::ffff:127.0.0.1', 9000], [AF_INET, '127.0.0.1', 9000], true],
            'port-diff' => [[AF_INET, '127.0.0.1', 9000], [AF_INET, '127.0.0.1', 9001], false],
         ];
         $compareFailed = [];
         foreach ($compareCases as $name => [$a, $b, $expected]) {
            $got = $CompareRef->invoke(null, $a, $b);
            if ($got !== $expected) {
               $compareFailed[] = $name;
            }
         }

         $DecodeRef = new ReflectionMethod(UDP_Server_CLI::class, 'decode');
         $decodeOk = $DecodeRef->invoke(null, '127.0.0.1:9000') === [AF_INET, '127.0.0.1', 9000]
            && $DecodeRef->invoke(null, '[::1]:9000') === [AF_INET6, '::1', 9000]
            && $DecodeRef->invoke(null, '[fe80::1%eth0]:9000') === [AF_INET6, 'fe80::1%eth0', 9000]
            && $DecodeRef->invoke(null, '127.0.0.1:0') === [AF_INET, '127.0.0.1', 0]
            && $DecodeRef->invoke(null, 'not-an-ip:9000') === null
            && $DecodeRef->invoke(null, '[fe80::1%bad zone]:9000') === null
            && $DecodeRef->invoke(null, "127.0.0.1:9000\0") === null
            && $DecodeRef->invoke(null, '127.0.0.1:70000') === null;

         $locRoot = "{$root}/loc";
         mkdir("{$locRoot}/versoes/1", 0700, true);
         mkdir("{$locRoot}/versoes/2", 0700, true);
         mkdir("{$locRoot}/sub", 0700, true);
         file_put_contents("{$locRoot}/versoes/1/udp.php", "<?php // 1\n");
         file_put_contents("{$locRoot}/versoes/2/udp.php", "<?php // 2\n");
         symlink('versoes/1', "{$locRoot}/atual");
         $v1Real = (string) realpath("{$locRoot}/versoes/1/udp.php");
         $v2Real = (string) realpath("{$locRoot}/versoes/2/udp.php");

         $LocateRef = new ReflectionMethod(UDP_Server_CLI::class, 'locate');
         $ProbeServer = new UDP_Server_CLI(Mode: Modes::Test);
         $prevSegments = Display::$segments;
         Display::show(Display::NONE);
         $locateResults = [];
         try {
            // M13 pin: `..` after symlink `atual` must NOT be collapsed
            $locateResults['is_link_dotdot'] = $LocateRef->invoke($ProbeServer, 'atual/../1/udp.php', $v1Real, $locRoot, '', false)
               === "{$locRoot}/atual/../1/udp.php";
            // Non-symlink `sub/..` collapses cleanly
            $locateResults['real_dir_dotdot'] = $LocateRef->invoke($ProbeServer, 'sub/../atual/udp.php', $v1Real, $locRoot, '', false)
               === "{$locRoot}/atual/udp.php";
            // R1-04 pin: relative launch after chdir(__DIR__) resolves through PWD
            $locateResults['pwd_fallback'] = $LocateRef->invoke($ProbeServer, 'atual/udp.php', $v1Real, "{$locRoot}/versoes/1", $locRoot, false)
               === "{$locRoot}/atual/udp.php";
            // R1-02 pin: symlink already pointing to v1 while running v2 -> kept on reload, rejected on initial launch
            $locateResults['reloaded_mismatch'] = $LocateRef->invoke($ProbeServer, "{$locRoot}/atual/udp.php", $v2Real, $locRoot, '', true)
               === "{$locRoot}/atual/udp.php";
            $locateResults['initial_mismatch'] = $LocateRef->invoke($ProbeServer, "{$locRoot}/atual/udp.php", $v2Real, $locRoot, '', false)
               === $v2Real;
         }
         finally {
            Display::show($prevSegments);
         }

         yield assert(
            assertion: $collideFailed === []
               && $compareFailed === []
               && $decodeOk
               && in_array(false, $locateResults, true) === false,
            description: 'R1-06 + Item 77 Reflection pins: collide() (' . implode(',', $collideFailed) . '), compare() (' . implode(',', $compareFailed) . '), decode() (' . ($decodeOk ? 'ok' : 'fail') . '), and locate() (' . json_encode($locateResults) . ')'
         );

         // ================================================================
         // # 9) Item 70-UDP + R1-01: cd atual with PWD, systemd WorkingDirectory without PWD, subdirectory entry script (`atual/bin/udp.php`) across 3 releases & subdir boot-time flip
         // ================================================================
         $deploy70 = "{$root}/deploy70";
         mkdir("{$root}/st70", 0700, true);
         $r70Arm = "{$ipcDir}/r70-sub-arm";
         $r70Boot2 = "{$ipcDir}/r70-sub-boot2";
         $r70Go2 = "{$ipcDir}/r70-sub-go2";
         foreach (['1', '2', '3', '4'] as $rel) {
            mkdir("{$deploy70}/versoes/{$rel}/bin", 0700, true);
            file_put_contents("{$deploy70}/versoes/{$rel}/config.php", "<?php return 'cfg-{$rel}';\n");
            file_put_contents("{$deploy70}/versoes/{$rel}/udp.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            \$cfg = require 'config.php';
            define('BOOTGLY_STORAGE_BASE', '{$root}/st70');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
            \$rel = basename(__DIR__);
            \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p70}, workers: 1));
            \$Server->on(Events::DatagramReceive, static function (string \$in) use (\$rel, \$cfg): string {
               \$DirRef = new ReflectionProperty(UDP_Server_CLI::class, 'directory');
               return "rel-{\$rel}:{\$cfg}:" . \$DirRef->getValue() . ':' . getmypid();
            });
            \$Server->start();
            PHP);
            file_put_contents("{$deploy70}/versoes/{$rel}/bin/udp.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            \$cfg = require 'config.php';
            \$rel = basename(dirname(__DIR__));
            if (\$rel === '2' && getenv('BOOTGLY_RELOAD_PREFLIGHT') === false && is_file('{$r70Arm}')) {
               file_put_contents('{$r70Boot2}', (string) getmypid());
               \$lim = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < \$lim) {
                  clearstatcache(true, '{$r70Go2}');
                  if (is_file('{$r70Go2}')) {
                     break;
                  }
                  usleep(10_000);
               }
            }
            define('BOOTGLY_STORAGE_BASE', '{$root}/st70');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
            \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p70}, workers: 1));
            \$Server->on(Events::DatagramReceive, static function (string \$in) use (\$rel, \$cfg): string {
               \$DirRef = new ReflectionProperty(UDP_Server_CLI::class, 'directory');
               return "rel-{\$rel}:{\$cfg}:" . \$DirRef->getValue() . ':' . getmypid();
            });
            \$Server->start();
            PHP);
         }

         $item70Results = [];
         $expectedDir70 = "{$deploy70}/atual";
         foreach ([
            'cd-rel-pwd' => ['udp.php', true],
            'cd-abs-pwd' => ["{$deploy70}/atual/udp.php", true],
            'cd-abs-nopwd' => ["{$deploy70}/atual/udp.php", false],
            'cd-abs-subdir-nopwd' => ["{$deploy70}/atual/bin/udp.php", false],
         ] as $label70 => [$scriptArg70, $withPwd70]) {
            @unlink($r70Arm);
            @unlink($r70Boot2);
            @unlink($r70Go2);
            @unlink("{$deploy70}/atual");
            symlink('versoes/1', "{$deploy70}/atual");
            $log70 = "{$root}/70-{$label70}.log";
            $env70 = (array) getenv();
            if ($withPwd70) {
               $env70['PWD'] = $expectedDir70;
            }
            else {
               unset($env70['PWD']);
            }
            $Proc70 = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $scriptArg70],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log70, 'w'], 2 => ['file', $log70, 'a']],
               $pipes70,
               $expectedDir70,
               $env70
            );
            $pid70 = is_resource($Proc70) ? (int) proc_get_status($Proc70)['pid'] : 0;
            $seen70 = [];
            $fds70 = [];
            try {
               $dl = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dl) {
                  $rep = $AskUdp($p70, 'oi');
                  if (str_starts_with($rep, "rel-1:cfg-1:{$expectedDir70}:")) {
                     $seen70[] = 'rel-1:cfg-1';
                     break;
                  }
                  usleep(50_000);
               }
               $fds70[] = $CountMatchingFds($pid70, 'udp.php');

               foreach (['2', '3'] as $nextRel) {
                  @unlink("{$deploy70}/atual.next");
                  symlink("versoes/{$nextRel}", "{$deploy70}/atual.next");
                  rename("{$deploy70}/atual.next", "{$deploy70}/atual");
                  posix_kill($pid70, SIGUSR2);
                  $dlFlip = hrtime(true) + 10_000_000_000;
                  while (hrtime(true) < $dlFlip) {
                     $rep = $AskUdp($p70, 'oi');
                     if (str_starts_with($rep, "rel-{$nextRel}:cfg-{$nextRel}:{$expectedDir70}:")) {
                        $seen70[] = "rel-{$nextRel}:cfg-{$nextRel}";
                        break;
                     }
                     usleep(50_000);
                  }
                  $fds70[] = $CountMatchingFds($pid70, 'udp.php');
               }
            }
            finally {
               $Stop($Proc70);
            }
            $item70Results[$label70] = $seen70 === ['rel-1:cfg-1', 'rel-2:cfg-2', 'rel-3:cfg-3']
               && $fds70 === [1, 1, 1]
               && str_contains((string) @file_get_contents($log70), 'Reload aborted:') === false;
         }

         // Subcase R1-01/M3 pin: subdirectory entry script (`atual/bin/udp.php`) preserves
         // symlinked WorkingDirectory across a mid-boot symlink flip (kills M3_no_bootflip_dir).
         @unlink($r70Arm);
         @unlink($r70Boot2);
         @unlink($r70Go2);
         @unlink("{$deploy70}/atual");
         symlink('versoes/1', "{$deploy70}/atual");
         $log70bf = "{$root}/70-subdir-bootflip.log";
         $env70bf = (array) getenv();
         unset($env70bf['PWD']);
         $Proc70bf = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', "{$deploy70}/atual/bin/udp.php"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log70bf, 'w'], 2 => ['file', $log70bf, 'a']],
            $pipes70bf,
            $expectedDir70,
            $env70bf
         );
         $pid70bf = is_resource($Proc70bf) ? (int) proc_get_status($Proc70bf)['pid'] : 0;
         $subBootFlipOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && str_starts_with($AskUdp($p70, 'oi'), "rel-1:cfg-1:{$expectedDir70}:") === false) {
               usleep(50_000);
            }
            file_put_contents($r70Arm, '1');
            @unlink("{$deploy70}/atual.next");
            symlink('versoes/2', "{$deploy70}/atual.next");
            rename("{$deploy70}/atual.next", "{$deploy70}/atual");
            posix_kill($pid70bf, SIGUSR2);

            $dlB2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlB2) {
               clearstatcache(true, $r70Boot2);
               if (is_file($r70Boot2)) {
                  break;
               }
               usleep(20_000);
            }

            // Flip atual -> versoes/3 while versoes/2/bin/udp.php is paused before start()
            @unlink("{$deploy70}/atual.next");
            symlink('versoes/3', "{$deploy70}/atual.next");
            rename("{$deploy70}/atual.next", "{$deploy70}/atual");
            posix_kill($pid70bf, SIGUSR2);
            file_put_contents($r70Go2, 'go');

            $got3bf = false;
            $dl3bf = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl3bf) {
               if (str_starts_with($AskUdp($p70, 'oi'), "rel-3:cfg-3:{$expectedDir70}:")) {
                  $got3bf = true;
                  break;
               }
               usleep(50_000);
            }
            @unlink("{$deploy70}/atual.next");
            symlink('versoes/4', "{$deploy70}/atual.next");
            rename("{$deploy70}/atual.next", "{$deploy70}/atual");
            posix_kill($pid70bf, SIGUSR2);
            $got4bf = false;
            $dl4bf = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl4bf) {
               if (str_starts_with($AskUdp($p70, 'oi'), "rel-4:cfg-4:{$expectedDir70}:")) {
                  $got4bf = true;
                  break;
               }
               usleep(50_000);
            }
            $subBootFlipOk = $got3bf && $got4bf;
         }
         finally {
            $Stop($Proc70bf);
            @unlink($r70Arm);
            @unlink($r70Boot2);
            @unlink($r70Go2);
         }
         $item70Results['cd-abs-subdir-bootflip'] = $subBootFlipOk;

         yield assert(
            assertion: in_array(false, $item70Results, true) === false,
            description: 'Item 70-UDP + R1-01: cd atual (relative, absolute, subdir with/without PWD, and subdir boot-time flip) preserves WorkingDirectory symlink across SIGUSR2 reloads for relative require config.php: ' . json_encode($item70Results)
         );

         // ================================================================
         // # 10) Item 77 Leg 1 (UDP-41): widening 127.0.0.1:P -> 0.0.0.0:P fallback, free widening, fail-closed double-failure, env hygiene & spoof rejection
         // ================================================================
         mkdir("{$root}/st77w", 0700, true);
         $cfg77w = "{$root}/cfg77w.php";
         $srv77w = "{$root}/srv77w.php";
         $log77w = "{$root}/77w.log";
         file_put_contents($cfg77w, "<?php return ['host' => '127.0.0.1', 'port' => {$p77w}];");
         file_put_contents($srv77w, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77w');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg77w}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: (string) \$cfg['host'], port: (int) \$cfg['port'], workers: 1));
         \$Server->on(Events::DatagramReceive, static function (string \$in): string {
            \$leakedReload = getenv('BOOTGLY_UDP_RELOAD') !== false ? 'leaked-reload' : 'clean-reload';
            \$leakedTarget = getenv('BOOTGLY_PREFLIGHT_UDP_TARGET') !== false ? 'leaked-target' : 'clean-target';
            return "ok {\$in}:{\$leakedReload}:{\$leakedTarget}:" . getmypid();
         });
         \$Server->start();
         PHP);

         // Start server on 127.0.0.1:$p77w FIRST so it never inherits $Blocker77w's FD across proc_open()
         $Blocker77w = false;
         $Proc77w = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77w],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77w, 'w'], 2 => ['file', $log77w, 'a']],
            $pipes77w,
            BOOTGLY_ROOT_BASE
         );
         $pid77w = is_resource($Proc77w) ? (int) proc_get_status($Proc77w)['pid'] : 0;
         $widenFallbackOk = false;
         $widenFallbackStateOk = false;
         $widenFallbackWarnOk = false;
         $widenFreeOk = false;
         $widenFreeStateOk = false;
         $widenCleanExitOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $init77w = '';
            while (hrtime(true) < $dl) {
               $init77w = $AskUdp($p77w, 'oi');
               if (str_starts_with($init77w, 'ok oi:clean-reload:clean-target:')) {
                  break;
               }
               usleep(50_000);
            }

            // Now bind sibling 127.0.0.2:$p77w in the test process (after proc_open, so fclose() releases it cleanly)
            $Blocker77w = @stream_socket_server("udp://127.0.0.2:{$p77w}", $bc, $bm, STREAM_SERVER_BIND);

            // (a) Widen 127.0.0.1:$p77w -> 0.0.0.0:$p77w while 127.0.0.2:$p77w is occupied -> fallback to 127.0.0.1:$p77w
            $mark77w = strlen((string) @file_get_contents($log77w));
            file_put_contents($cfg77w, "<?php return ['host' => '0.0.0.0', 'port' => {$p77w}];");
            posix_kill($pid77w, SIGUSR2);
            $dlFb = hrtime(true) + 10_000_000_000;
            $fbReply = '';
            $stateFb = null;
            while (hrtime(true) < $dlFb) {
               $slice = substr((string) @file_get_contents($log77w), $mark77w);
               if (str_contains($slice, "falling back to previous endpoint 127.0.0.1:{$p77w}")) {
                  $fbReply = $AskUdp($p77w, 'oi');
                  $stateFb = json_decode((string) @file_get_contents("{$root}/st77w/pids/UDP_Server_CLI.{$p77w}.json"), true);
                  if (
                     str_starts_with($fbReply, 'ok oi:clean-reload:clean-target:')
                     && $fbReply !== $init77w
                     && is_array($stateFb)
                     && ($stateFb['host'] ?? null) === '127.0.0.1'
                  ) {
                     break;
                  }
               }
               usleep(50_000);
            }
            $slice77w = substr((string) @file_get_contents($log77w), $mark77w);
            $widenFallbackWarnOk = is_resource($Blocker77w)
               && str_contains($slice77w, "Reload: could not bind 0.0.0.0:{$p77w}")
               && str_contains($slice77w, "falling back to previous endpoint 127.0.0.1:{$p77w}");
            $widenFallbackOk = str_starts_with($fbReply, 'ok oi:clean-reload:clean-target:')
               && $fbReply !== $init77w
               && proc_get_status($Proc77w)['running'] === true;
            $widenFallbackStateOk = is_array($stateFb) && ($stateFb['host'] ?? null) === '127.0.0.1';

            // (b) Release 127.0.0.2:$p77w and SIGUSR2 again -> widening to 0.0.0.0:$p77w now succeeds!
            if (is_resource($Blocker77w)) {
               fclose($Blocker77w);
               $Blocker77w = false;
            }
            posix_kill($pid77w, SIGUSR2);
            $dlFreeW = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlFreeW) {
               $stateFree = json_decode((string) @file_get_contents("{$root}/st77w/pids/UDP_Server_CLI.{$p77w}.json"), true);
               if (is_array($stateFree) && ($stateFree['host'] ?? null) === '0.0.0.0') {
                  $r1 = $AskUdp($p77w, 'oi');
                  $r2 = $AskUdpUnconnected('127.0.0.2', $p77w, 'oi');
                  if (
                     str_starts_with($r1, 'ok oi:clean-reload:clean-target:')
                     && str_starts_with($r2, 'ok oi:clean-reload:clean-target:')
                  ) {
                     $widenFreeOk = true;
                     $widenFreeStateOk = true;
                     break;
                  }
               }
               usleep(50_000);
            }

            // (c) Clean exit 0 on SIGINT
            posix_kill($pid77w, SIGINT);
            $dlInt = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlInt && proc_get_status($Proc77w)['running']) {
               usleep(30_000);
            }
            $st77w = proc_get_status($Proc77w);
            $widenCleanExitOk = $st77w['running'] === false && $st77w['exitcode'] === 0;
         }
         finally {
            $Stop($Proc77w);
            if (is_resource($Blocker77w)) {
               fclose($Blocker77w);
            }
         }

         // (d) Item 78: when reload changes endpoint (127.0.0.1:P -> 0.0.0.0:P) while a forked
         //     worker child still holds the old UDP socket (both Probe and Fallback hit EADDRINUSE),
         //     the server stays alive on 127.0.0.1:P while workers retry, answers once the child exits,
         //     widens cleanly on the next SIGUSR2, and exits 0 on SIGINT.
         mkdir("{$root}/st77f", 0700, true);
         $cfg77f = "{$root}/cfg77f.php";
         $srv77f = "{$root}/srv77f.php";
         $log77f = "{$root}/77f.log";
         file_put_contents($cfg77f, "<?php return ['host' => '127.0.0.1', 'port' => {$p77f}];");
         file_put_contents($srv77f, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77f');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg77f}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: (string) \$cfg['host'], port: (int) \$cfg['port'], workers: 1));
         \$Server->on(Events::DatagramReceive, static function (string \$in): string {
            if (\$in === 'hold' && pcntl_fork() === 0) {
               usleep(2_500_000);
               posix_kill(getmypid(), SIGKILL);
            }
            return "ok {\$in}:" . getmypid();
         });
         \$Server->start();
         PHP);
         $Proc77f = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77f],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77f, 'w'], 2 => ['file', $log77f, 'a']],
            $pipes77f,
            BOOTGLY_ROOT_BASE
         );
         $pid77f = is_resource($Proc77f) ? (int) proc_get_status($Proc77f)['pid'] : 0;
         $item78AliveOk = false;
         $item78ServedOk = false;
         $item78WidenedLaterOk = false;
         $item78ExitZeroOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $init78 = '';
            while (hrtime(true) < $dl) {
               $init78 = $AskUdp($p77f, 'oi');
               if (str_starts_with($init78, 'ok oi:')) {
                  break;
               }
               usleep(50_000);
            }
            $holdReply = $AskUdp($p77f, 'hold');
            $mark78 = strlen((string) @file_get_contents($log77f));
            file_put_contents($cfg77f, "<?php return ['host' => '0.0.0.0', 'port' => {$p77f}];");
            posix_kill($pid77f, SIGUSR2);

            $dlWarn78 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlWarn78) {
               $sl78 = substr((string) @file_get_contents($log77f), $mark78);
               if (str_contains($sl78, "keeping 127.0.0.1:{$p77f} (workers serve once they can bind it")) {
                  break;
               }
               usleep(40_000);
            }
            $sl78 = substr((string) @file_get_contents($log77f), $mark78);
            $st78Json = json_decode((string) @file_get_contents("{$root}/st77f/pids/UDP_Server_CLI.{$p77f}.json"), true);
            $item78AliveOk = str_starts_with($holdReply, 'ok hold:')
               && proc_get_status($Proc77f)['running'] === true
               && str_contains($sl78, "Reload: could not bind 0.0.0.0:{$p77f}")
               && str_contains($sl78, "keeping 127.0.0.1:{$p77f} (workers serve once they can bind it; datagrams may be lost while the other socket stays open)")
               && str_contains($sl78, 'Reload failed:') === false
               && is_array($st78Json)
               && ($st78Json['host'] ?? null) === '127.0.0.1';

            // Wait for the forked grandchild (~2.5s) to exit, then confirm fresh worker answers cleanly on 127.0.0.1:P
            usleep(2_800_000);
            $dlAns78 = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlAns78) {
               $rep78 = $AskUdp($p77f, 'oi');
               if (str_starts_with($rep78, 'ok oi:') && $rep78 !== $init78) {
                  $item78ServedOk = true;
                  break;
               }
               usleep(50_000);
            }

            // Next SIGUSR2 once child is gone widens cleanly to 0.0.0.0:P
            posix_kill($pid77f, SIGUSR2);
            $dlW78 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlW78) {
               $stW78 = json_decode((string) @file_get_contents("{$root}/st77f/pids/UDP_Server_CLI.{$p77f}.json"), true);
               if (
                  is_array($stW78)
                  && ($stW78['host'] ?? null) === '0.0.0.0'
                  && str_starts_with($AskUdpUnconnected('127.0.0.2', $p77f, 'oi'), 'ok oi:')
               ) {
                  $item78WidenedLaterOk = true;
                  break;
               }
               usleep(50_000);
            }

            posix_kill($pid77f, SIGINT);
            $dlExit78 = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlExit78 && proc_get_status($Proc77f)['running']) {
               usleep(30_000);
            }
            $stExit78 = proc_get_status($Proc77f);
            $item78ExitZeroOk = $stExit78['running'] === false && $stExit78['exitcode'] === 0;
         }
         finally {
            $Stop($Proc77f);
         }

         // (d2) Non-EADDRINUSE fallback failure (e.g. EADDRNOTAVAIL on unbindable previous IP) still fails closed with exit 1
         mkdir("{$root}/st77fn", 0700, true);
         $srv77fn = "{$root}/srv77fn.php";
         $log77fn = "{$root}/77fn.log";
         file_put_contents($srv77fn, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77fn');
         putenv('BOOTGLY_UDP_RELOAD=' . getmypid() . '::192.0.2.1:{$p77f}');
         \$held = @stream_socket_server('udp://127.0.0.2:{$p77f}', \$e1, \$m1, STREAM_SERVER_BIND);
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '0.0.0.0', port: {$p77f}, workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "ok {\$in}");
         \$Server->start();
         PHP);
         $Proc77fn = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77fn],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77fn, 'w'], 2 => ['file', $log77fn, 'a']],
            $pipes77fn,
            BOOTGLY_ROOT_BASE
         );
         $doubleFailClosedOk = false;
         try {
            $dlFn = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlFn && proc_get_status($Proc77fn)['running']) {
               usleep(30_000);
            }
            $st77fn = proc_get_status($Proc77fn);
            $l77fn = (string) @file_get_contents($log77fn);
            $doubleFailClosedOk = $st77fn['running'] === false
               && $st77fn['exitcode'] === 1
               && str_contains($l77fn, "Reload failed: could not bind 0.0.0.0:{$p77f}")
               && str_contains($l77fn, "fallback to previous endpoint 192.0.2.1:{$p77f} also failed");
         }
         finally {
            $Stop($Proc77fn);
         }

         // (e) Spoofed BOOTGLY_UDP_RELOAD carrying wrong PID + fallback endpoint on fresh start is rejected/ignored
         mkdir("{$root}/st77s", 0700, true);
         $srv77s = "{$root}/srv77s.php";
         $log77s = "{$root}/77s.log";
         file_put_contents($srv77s, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77s');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '0.0.0.0', port: {$p77s}, workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "ok {\$in}");
         \$Server->start();
         PHP);
         $Blocker77s = @stream_socket_server("udp://127.0.0.2:{$p77s}", $sc, $sm, STREAM_SERVER_BIND);
         $env77s = (array) getenv();
         $env77s['BOOTGLY_UDP_RELOAD'] = posix_getpid() . "::127.0.0.1:{$p77s}";
         $Proc77s = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77s],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77s, 'w'], 2 => ['file', $log77s, 'a']],
            $pipes77s,
            BOOTGLY_ROOT_BASE,
            $env77s
         );
         $spoofRejectedOk = false;
         try {
            $dlS = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlS && proc_get_status($Proc77s)['running']) {
               usleep(30_000);
            }
            $st77s = proc_get_status($Proc77s);
            $l77s = (string) @file_get_contents($log77s);
            $spoofRejectedOk = is_resource($Blocker77s)
               && $st77s['running'] === false
               && $st77s['exitcode'] === 1
               && str_contains($l77s, "Could not bind to 0.0.0.0:{$p77s} exclusively")
               && str_contains($l77s, 'falling back to previous endpoint') === false;
         }
         finally {
            $Stop($Proc77s);
            if (is_resource($Blocker77s)) {
               fclose($Blocker77s);
            }
         }

         // (f) R1-02 / M11 pin: live IPv6 widening fallback ([::1]:P -> [::]:P while 127.0.0.1:P is held),
         //     repeated SIGUSR2 while still occupied, then widening cleanly after release.
         $ipv6Probe = @socket_create(AF_INET6, SOCK_DGRAM, SOL_UDP);
         $hasIpv6 = $ipv6Probe !== false && @socket_bind($ipv6Probe, '::1', 0);
         if ($ipv6Probe !== false) {
            socket_close($ipv6Probe);
         }
         $ipv6Fallback1Ok = $hasIpv6 === false;
         $ipv6Fallback2Ok = $hasIpv6 === false;
         $ipv6WidenFreeOk = $hasIpv6 === false;
         $ipv6CleanExitOk = $hasIpv6 === false;
         if ($hasIpv6) {
            mkdir("{$root}/st77v6", 0700, true);
            $cfg77v6 = "{$root}/cfg77v6.php";
            $srv77v6 = "{$root}/srv77v6.php";
            $log77v6 = "{$root}/77v6.log";
            file_put_contents($cfg77v6, "<?php return ['host' => '[::1]', 'port' => {$p77v6}];");
            file_put_contents($srv77v6, <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            define('BOOTGLY_STORAGE_BASE', '{$root}/st77v6');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI;
            use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
            \$cfg = require '{$cfg77v6}';
            \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: (string) \$cfg['host'], port: (int) \$cfg['port'], workers: 1));
            \$Server->on(Events::DatagramReceive, static function (string \$in): string {
               \$leakedReload = getenv('BOOTGLY_UDP_RELOAD') !== false ? 'leaked-reload' : 'clean-reload';
               return "v6 {\$in}:{\$leakedReload}:" . getmypid();
            });
            \$Server->start();
            PHP);

            $BlockerV6 = false;
            $Proc77v6 = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv77v6],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77v6, 'w'], 2 => ['file', $log77v6, 'a']],
               $pipes77v6,
               BOOTGLY_ROOT_BASE
            );
            $pid77v6 = is_resource($Proc77v6) ? (int) proc_get_status($Proc77v6)['pid'] : 0;
            try {
               $dl = hrtime(true) + 10_000_000_000;
               $initV6 = '';
               while (hrtime(true) < $dl) {
                  $initV6 = $AskUdp($p77v6, 'oi', '[::1]');
                  if (str_starts_with($initV6, 'v6 oi:clean-reload:')) {
                     break;
                  }
                  usleep(50_000);
               }

               // Hold IPv4 127.0.0.1:$p77v6 AFTER proc_open so dual-stack [::]:$p77v6 hits EADDRINUSE
               $BlockerV6 = @stream_socket_server("udp://127.0.0.1:{$p77v6}", $vc, $vm, STREAM_SERVER_BIND);

               // SIGUSR2 #1: [::1]:P -> [::]:P falls back to bracketed [::1]:P (kills M11)
               $markV6a = strlen((string) @file_get_contents($log77v6));
               file_put_contents($cfg77v6, "<?php return ['host' => '[::]', 'port' => {$p77v6}];");
               posix_kill($pid77v6, SIGUSR2);
               $dlV6a = hrtime(true) + 10_000_000_000;
               $fbV6a = '';
               $stV6a = null;
               while (hrtime(true) < $dlV6a) {
                  $sl = substr((string) @file_get_contents($log77v6), $markV6a);
                  if (str_contains($sl, "falling back to previous endpoint [::1]:{$p77v6}")) {
                     $fbV6a = $AskUdp($p77v6, 'oi', '[::1]');
                     $stV6a = json_decode((string) @file_get_contents("{$root}/st77v6/pids/UDP_Server_CLI.{$p77v6}.json"), true);
                     if (
                        str_starts_with($fbV6a, 'v6 oi:clean-reload:')
                        && $fbV6a !== $initV6
                        && is_array($stV6a)
                        && ($stV6a['host'] ?? null) === '[::1]'
                     ) {
                        $ipv6Fallback1Ok = is_resource($BlockerV6);
                        break;
                     }
                  }
                  usleep(50_000);
               }

               // SIGUSR2 #2 while 127.0.0.1:$p77v6 is STILL occupied: stays alive on [::1]:P with fresh worker
               $markV6b = strlen((string) @file_get_contents($log77v6));
               posix_kill($pid77v6, SIGUSR2);
               $dlV6b = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlV6b) {
                  $sl = substr((string) @file_get_contents($log77v6), $markV6b);
                  if (str_contains($sl, "falling back to previous endpoint [::1]:{$p77v6}")) {
                     $fbV6b = $AskUdp($p77v6, 'oi', '[::1]');
                     $stV6b = json_decode((string) @file_get_contents("{$root}/st77v6/pids/UDP_Server_CLI.{$p77v6}.json"), true);
                     if (
                        str_starts_with($fbV6b, 'v6 oi:clean-reload:')
                        && $fbV6b !== $fbV6a
                        && is_array($stV6b)
                        && ($stV6b['host'] ?? null) === '[::1]'
                     ) {
                        $ipv6Fallback2Ok = true;
                        break;
                     }
                  }
                  usleep(50_000);
               }

               // Release 127.0.0.1:$p77v6 and SIGUSR2 #3: widens cleanly to dual-stack [::]:P
               if (is_resource($BlockerV6)) {
                  fclose($BlockerV6);
                  $BlockerV6 = false;
               }
               posix_kill($pid77v6, SIGUSR2);
               $dlV6c = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlV6c) {
                  $stV6c = json_decode((string) @file_get_contents("{$root}/st77v6/pids/UDP_Server_CLI.{$p77v6}.json"), true);
                  if (is_array($stV6c) && ($stV6c['host'] ?? null) === '[::]') {
                     $rv6 = $AskUdp($p77v6, 'oi', '[::1]');
                     $rv4 = $AskUdpUnconnected('127.0.0.1', $p77v6, 'oi');
                     if (
                        str_starts_with($rv6, 'v6 oi:clean-reload:')
                        && str_starts_with($rv4, 'v6 oi:clean-reload:')
                     ) {
                        $ipv6WidenFreeOk = true;
                        break;
                     }
                  }
                  usleep(50_000);
               }

               posix_kill($pid77v6, SIGINT);
               $dlV6Exit = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dlV6Exit && proc_get_status($Proc77v6)['running']) {
                  usleep(30_000);
               }
               $stV6Exit = proc_get_status($Proc77v6);
               $ipv6CleanExitOk = $stV6Exit['running'] === false && $stV6Exit['exitcode'] === 0;
            }
            finally {
               $Stop($Proc77v6);
               if (is_resource($BlockerV6)) {
                  fclose($BlockerV6);
               }
            }
         }

         // (g) R1-02 / M9 pin: deterministic TOCTOU lock fallback — target port lock grabbed
         //     between preflight and start() falls back cleanly to previous served port (kills M9).
         mkdir("{$root}/st77t", 0700, true);
         $boot77t = "{$ipcDir}/boot77t";
         $cfg77t = "{$root}/cfg77t.php";
         $srv77t = "{$root}/srv77t.php";
         $log77t = "{$root}/77t.log";
         file_put_contents($cfg77t, "<?php return ['host' => '127.0.0.1', 'port' => {$p77t1}];");
         file_put_contents($srv77t, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77t');
         \$GLOBALS['__toctouLockHold'] = null;
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') === false) {
            \$count = is_file('{$boot77t}') ? ((int) trim((string) file_get_contents('{$boot77t}')) + 1) : 1;
            file_put_contents('{$boot77t}', (string) \$count);
            if (\$count === 2) {
               // Simulate another instance claiming the target port lock right after preflight passed
               \$lockPath = '{$root}/st77t/pids/UDP_Server_CLI.{$p77t2}.lock';
               \$LockHold = @fopen(\$lockPath, 'c+b');
               if (is_resource(\$LockHold)) {
                  @chmod(\$lockPath, 0600);
                  @flock(\$LockHold, LOCK_EX | LOCK_NB);
                  \$GLOBALS['__toctouLockHold'] = \$LockHold;
               }
            }
         }
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg77t}';
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: (string) \$cfg['host'], port: (int) \$cfg['port'], workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "toctou {\$in}:" . getmypid());
         \$Server->start();
         PHP);
         $Proc77t = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77t],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77t, 'w'], 2 => ['file', $log77t, 'a']],
            $pipes77t,
            BOOTGLY_ROOT_BASE
         );
         $pid77t = is_resource($Proc77t) ? (int) proc_get_status($Proc77t)['pid'] : 0;
         $toctouLockFallbackOk = false;
         $toctouLockExitOk = false;
         try {
            $dlT1 = hrtime(true) + 10_000_000_000;
            $init77t = '';
            while (hrtime(true) < $dlT1) {
               $init77t = $AskUdp($p77t1, 'oi');
               if (str_starts_with($init77t, 'toctou oi:')) {
                  break;
               }
               usleep(50_000);
            }
            $mark77t = strlen((string) @file_get_contents($log77t));
            file_put_contents($cfg77t, "<?php return ['host' => '127.0.0.2', 'port' => {$p77t2}];");
            posix_kill($pid77t, SIGUSR2);
            $dlT2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlT2) {
               $slT = substr((string) @file_get_contents($log77t), $mark77t);
               if (
                  str_contains($slT, "Reload: another instance is already running on port {$p77t2}")
                  && str_contains($slT, "falling back to previous endpoint 127.0.0.1:{$p77t1}")
               ) {
                  $repT = $AskUdp($p77t1, 'oi');
                  $stT = json_decode((string) @file_get_contents("{$root}/st77t/pids/UDP_Server_CLI.{$p77t1}.json"), true);
                  if (
                     str_starts_with($repT, 'toctou oi:')
                     && $repT !== $init77t
                     && is_array($stT)
                     && ($stT['host'] ?? null) === '127.0.0.1'
                     && ($stT['port'] ?? null) === $p77t1
                  ) {
                     $toctouLockFallbackOk = proc_get_status($Proc77t)['running'] === true;
                     break;
                  }
               }
               usleep(50_000);
            }
            posix_kill($pid77t, SIGINT);
            $dlTExit = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlTExit && proc_get_status($Proc77t)['running']) {
               usleep(30_000);
            }
            $stTExit = proc_get_status($Proc77t);
            $toctouLockExitOk = $stTExit['running'] === false && $stTExit['exitcode'] === 0;
         }
         finally {
            $Stop($Proc77t);
         }

         $leg1Diag = json_encode([
            'fallbackReply' => $widenFallbackOk,
            'fallbackState' => $widenFallbackStateOk,
            'fallbackWarn' => $widenFallbackWarnOk,
            'freeWiden' => $widenFreeOk,
            'freeState' => $widenFreeStateOk,
            'cleanExit' => $widenCleanExitOk,
            'item78Alive' => $item78AliveOk,
            'item78Served' => $item78ServedOk,
            'item78WidenedLater' => $item78WidenedLaterOk,
            'item78ExitZero' => $item78ExitZeroOk,
            'doubleFailClosed' => $doubleFailClosedOk,
            'spoofRejected' => $spoofRejectedOk,
            'ipv6Fb1' => $ipv6Fallback1Ok,
            'ipv6Fb2' => $ipv6Fallback2Ok,
            'ipv6Free' => $ipv6WidenFreeOk,
            'ipv6Exit' => $ipv6CleanExitOk,
            'toctouLockFb' => $toctouLockFallbackOk,
            'toctouLockExit' => $toctouLockExitOk,
         ]);
         yield assert(
            assertion: $widenFallbackOk
               && $widenFallbackStateOk
               && $widenFallbackWarnOk
               && $widenFreeOk
               && $widenFreeStateOk
               && $widenCleanExitOk
               && $item78AliveOk
               && $item78ServedOk
               && $item78WidenedLaterOk
               && $item78ExitZeroOk
               && $doubleFailClosedOk
               && $spoofRejectedOk
               && $ipv6Fallback1Ok
               && $ipv6Fallback2Ok
               && $ipv6WidenFreeOk
               && $ipv6CleanExitOk
               && $toctouLockFallbackOk
               && $toctouLockExitOk,
            description: "Item 77 Leg 1 + Item 78 + R1-02 (UDP-41): IPv4 & IPv6 widening fallback (incl. repeated SIGUSR2), forked-child double-EADDRINUSE survival & later widen, non-EADDRINUSE fail-closed, free widening, TOCTOU lock fallback, env scrub, and spoofed handoff rejection: {$leg1Diag}"
         );

         // ================================================================
         // # 11) Item 77 Leg 2: moving instance B onto instance A's port in shared storage aborts in preflight, then succeeds once A stops
         // ================================================================
         mkdir("{$root}/st77l", 0700, true);
         $cfg77a = "{$root}/cfg77a.php";
         $cfg77b = "{$root}/cfg77b.php";
         $srv77l = "{$root}/srv77l.php";
         $log77a = "{$root}/77a.log";
         $log77b = "{$root}/77b.log";
         file_put_contents($cfg77a, "<?php return ['host' => '127.0.0.1', 'port' => {$p77a}, 'ver' => 'A'];");
         file_put_contents($cfg77b, "<?php return ['host' => '127.0.0.2', 'port' => {$p77b}, 'ver' => 'B1'];");
         file_put_contents($srv77l, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st77l');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI;
         use Bootgly\WPI\Interfaces\UDP_Server_CLI\\{Configs, Events};
         \$cfg = require \$argv[1];
         \$Server = new UDP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: (string) \$cfg['host'], port: (int) \$cfg['port'], workers: 1));
         \$Server->on(Events::DatagramReceive, static fn (string \$in): string => "{\$cfg['ver']}:ok {\$in}:" . getmypid());
         \$Server->start();
         PHP);

         $Proc77a = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv77l, $cfg77a],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77a, 'w'], 2 => ['file', $log77a, 'a']],
            $pipes77a,
            BOOTGLY_ROOT_BASE
         );
         $Proc77b = false;
         $leg2AbortedOk = false;
         $leg2KeptServingOk = false;
         $leg2SamePortOk = false;
         $leg2AfterStopOk = false;
         try {
            $dlA = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlA && str_starts_with($AskUdp($p77a, 'oi', '127.0.0.1'), 'A:ok oi:') === false) {
               usleep(50_000);
            }

            $Proc77b = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv77l, $cfg77b],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log77b, 'w'], 2 => ['file', $log77b, 'a']],
               $pipes77b,
               BOOTGLY_ROOT_BASE
            );
            $pid77b = is_resource($Proc77b) ? (int) proc_get_status($Proc77b)['pid'] : 0;
            $dlB = hrtime(true) + 10_000_000_000;
            $init77b = '';
            while (hrtime(true) < $dlB) {
               $init77b = $AskUdp($p77b, 'oi', '127.0.0.2');
               if (str_starts_with($init77b, 'B1:ok oi:')) {
                  break;
               }
               usleep(50_000);
            }

            // (a) Reload B (127.0.0.2:$p77b) onto A's port (127.0.0.2:$p77a) -> refused in preflight citing Another instance
            $mark77b = strlen((string) @file_get_contents($log77b));
            file_put_contents($cfg77b, "<?php return ['host' => '127.0.0.2', 'port' => {$p77a}, 'ver' => 'B-conflict'];");
            posix_kill($pid77b, SIGUSR2);
            $dlAb77 = hrtime(true) + 8_000_000_000;
            while (
               hrtime(true) < $dlAb77
               && str_contains(substr((string) @file_get_contents($log77b), $mark77b), 'Reload aborted:') === false
            ) {
               usleep(30_000);
            }
            $slice77b = substr((string) @file_get_contents($log77b), $mark77b);
            $leg2AbortedOk = str_contains($slice77b, 'Reload aborted:')
               && str_contains($slice77b, "Another instance is already running on port {$p77a}");
            $leg2KeptServingOk = proc_get_status($Proc77b)['running'] === true
               && $AskUdp($p77b, 'oi', '127.0.0.2') === $init77b;

            // (b) Reload B on its OWN port $p77b -> never self-conflicts with its own lock
            file_put_contents($cfg77b, "<?php return ['host' => '127.0.0.2', 'port' => {$p77b}, 'ver' => 'B2'];");
            posix_kill($pid77b, SIGUSR2);
            $dlSameB = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlSameB) {
               if (str_starts_with($AskUdp($p77b, 'oi', '127.0.0.2'), 'B2:ok oi:')) {
                  $leg2SamePortOk = true;
                  break;
               }
               usleep(50_000);
            }

            // (c) Stop A (leaving unlocked .lock inode behind); B can now cleanly move onto $p77a
            $Stop($Proc77a);
            $Proc77a = false;
            file_put_contents($cfg77b, "<?php return ['host' => '127.0.0.2', 'port' => {$p77a}, 'ver' => 'B3'];");
            posix_kill($pid77b, SIGUSR2);
            $dlMoveB = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlMoveB) {
               if (str_starts_with($AskUdp($p77a, 'oi', '127.0.0.2'), 'B3:ok oi:')) {
                  $leg2AfterStopOk = true;
                  break;
               }
               usleep(50_000);
            }
         }
         finally {
            $Stop($Proc77b);
            $Stop($Proc77a);
         }

         $leg2Diag = json_encode([
            'aborted' => $leg2AbortedOk,
            'keptServing' => $leg2KeptServingOk,
            'samePort' => $leg2SamePortOk,
            'afterStop' => $leg2AfterStopOk,
         ]);
         yield assert(
            assertion: $leg2AbortedOk && $leg2KeptServingOk && $leg2SamePortOk && $leg2AfterStopOk,
            description: "Item 77 Leg 2 (UDP): moving instance B onto instance A's locked port aborts in preflight while keeping B live, same-port reload never self-conflicts, and unlocked leftover lock permits reload once A stops: {$leg2Diag}"
         );
      }
      finally {
         $Remove($ipcDir);
         $Remove($root);
      }
   })
);
