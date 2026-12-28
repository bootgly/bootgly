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
   description: 'UDP_Server_CLI: reload preflight + post-drain drift recovery & Commands intact (44/R1-01/R1-03/R1-06), shutdown isolation (41), stdout-noise error FD (50), configurable preflightTimeout + worker respawn (47), read-only storage guard (43), busy-port reload rejection (63), symlink-flip deploy + boot-time flip + chdir (58/R1-02/R1-04), and script FD hygiene (49b)',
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

      $AskUdp = static function (int $port, string $payload = 'oi'): string {
         $S = @stream_socket_client("udp://127.0.0.1:{$port}", $c, $m, 0.5);
         if ($S === false) {
            return '';
         }
         stream_set_timeout($S, 0, 500_000);
         @fwrite($S, $payload);
         $reply = @fread($S, 256);
         fclose($S);

         return is_string($reply) ? trim($reply) : '';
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
               && str_contains($l47, 'UDP_Server_CLI::$preflightTimeout');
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
         // # 8) R1-06 Reflection pins: collide() wildcards (M10) & locate() symlink/is_link/PWD/reloaded (M13, R1-02, R1-04)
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
            assertion: $collideFailed === [] && in_array(false, $locateResults, true) === false,
            description: 'R1-06 Reflection pins: collide() wildcards/mapped/zones (' . implode(',', $collideFailed) . ') and locate() is_link/PWD/reloaded (' . json_encode($locateResults) . ')'
         );
      }
      finally {
         $Remove($ipcDir);
         $Remove($root);
      }
   })
);
