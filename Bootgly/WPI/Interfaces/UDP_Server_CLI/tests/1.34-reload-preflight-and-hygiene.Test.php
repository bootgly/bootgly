<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'UDP_Server_CLI: reload preflight (44), shutdown isolation (41), stdout-noise error FD (50), configurable preflightTimeout + worker respawn (47), read-only storage guard (43), and script FD hygiene (49b)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false
      || function_exists('socket_create') === false,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('udp-beta3-cluster-b');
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
      }
      finally {
         $Remove($root);
      }
   })
);
