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
use Bootgly\CLI\Scripts;
use Bootgly\WPI\Interfaces\Preflight;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;


return new Test(
   description: 'TCP/HTTP server & CLI/Scripts v1.6.0-beta.5 Cluster A: full-release symlink storage guard + PREFLIGHT_STATE scrub (72), hidepid /proc fallback in sweep (73), symlink bootgly launcher + WorkingDirectory reload & Scripts::validate() security (70), AutoTLS 4096-bit @SECLEVEL=3 3072-bit probe retry (75), AutoTLS external challenges preflight (74), spilled php://temp cleanup before SIGKILL (71), and cross-container flock protection on TLS key copies (76)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $isRoot = posix_geteuid() === 0;
      $runtimeUser = null;
      $runtimeUid = posix_geteuid();
      $runtimeGid = posix_getegid();
      if ($isRoot) {
         $info = posix_getpwnam('bootgly') ?: posix_getpwnam('nobody');
         if (is_array($info)) {
            $runtimeUser = $info['name'];
            $runtimeUid = (int) $info['uid'];
            $runtimeGid = (int) $info['gid'];
         }
      }

      if ($isRoot) {
         $root = rtrim(sys_get_temp_dir(), '/') . '/bootgly-b5a-' . getmypid() . '-' . bin2hex(random_bytes(6));
         mkdir($root, 0755, true);
         @chmod($root, 0755);
      }
      else {
         $root = Temporaries::reserve('tcp-beta5-cluster-a');
      }

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $userNamed = $isRoot && $runtimeUser !== null ? "user: '{$runtimeUser}'," : '';
      $userArray = $isRoot && $runtimeUser !== null ? "'user' => '{$runtimeUser}'," : '';

      $Own = static function (string $dir, int $mode = 0700) use ($isRoot, $runtimeUid, $runtimeGid): void {
         if (is_dir($dir) === false) {
            mkdir($dir, $mode, true);
         }
         @chmod($dir, $mode);
         if ($isRoot) {
            @chown($dir, $runtimeUid);
            @chgrp($dir, $runtimeGid);
         }
      };

      $Remove = static function (string $path) use (&$Remove): void {
         if (is_link($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path) === false) {
            @chmod($path, 0600);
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

      $Ask = static function (int $port, string $path = '/', bool $TLS = false, string $host = '127.0.0.1', float $readTimeout = 3.0): string {
         $target = $TLS ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
         $Ctx = $TLS
            ? stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]])
            : stream_context_create();
         $S = @stream_socket_client($target, $c, $m, min(1.0, $readTimeout), STREAM_CLIENT_CONNECT, $Ctx);
         if ($S === false) {
            return '';
         }
         $sec = (int) floor($readTimeout);
         $usec = (int) (($readTimeout - $sec) * 1_000_000);
         stream_set_timeout($S, $sec, $usec);
         @fwrite($S, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         $raw = (string) @stream_get_contents($S);
         fclose($S);
         $sep = strpos($raw, "\r\n\r\n");

         return $sep !== false ? trim(substr($raw, $sep + 4)) : '';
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

      $ports = [];
      for ($i = 0; $i < 16; $i++) {
         $ports[] = Ports::reserve('tcp');
      }
      [
         $p72Own, $p72Shared, $p72Scrub,
         $p70A, $p70B, $p70C, $p70Wd,
         $p75, $p75Gate,
         $p74A, $p74AGate, $p74B, $p74BGate,
         $p71,
         $p76Live, $p76Gate
      ] = $ports;

      $RefTcp = new ReflectionClass(TCP_Server_CLI::class);
      $RefSweep = $RefTcp->getMethod('sweep');
      $RefPlace = $RefTcp->getMethod('place');
      $RefPersist = $RefTcp->getMethod('persist');
      $RefRelease = $RefTcp->getMethod('release');

      try {
         // ================================================================
         // # 1) Item 72: Full-release symlink deploy storage guard & PREFLIGHT_STATE scrub
         // ================================================================
         $d72 = "{$root}/d72";
         mkdir("{$d72}/versoes/1", 0755, true);
         mkdir("{$d72}/versoes/2", 0755, true);
         @chmod($d72, 0755);
         @chmod("{$d72}/versoes", 0755);
         foreach ([1, 2] as $rel) {
            @chmod("{$d72}/versoes/{$rel}", 0755);
            file_put_contents("{$d72}/versoes/{$rel}/servidor.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            if (getenv('BOOTGLY_STORAGE_DIR') === false) {
               define('BOOTGLY_STORAGE_BASE', __DIR__ . '/storage');
            }
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: (int) \$argv[1], workers: 1, {$userNamed}));
            \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('rel-' . basename(__DIR__) . ':' . (getenv('BOOTGLY_PREFLIGHT_STATE') === false ? 'clean' : 'leaked')));
            \$Server->start();
            PHP);
            @chmod("{$d72}/versoes/{$rel}/servidor.php", 0644);
         }

         // Leg 72A: Separate per-release storage -> preflight aborts cleanly, v1 keeps serving, no lock in v2
         // ! On a root+user launch, the demoted preflight child must be able to
         //   inspect `versoes/2/storage/pids` to reach `endorse()`'s state check.
         if ($isRoot) {
            mkdir("{$d72}/versoes/2/storage/pids", 0755, true);
            @chmod("{$d72}/versoes/2/storage", 0755);
            @chmod("{$d72}/versoes/2/storage/pids", 0755);
         }
         symlink('versoes/1', "{$d72}/atual");
         $log72A = "{$root}/72a.log";
         $env72A = (array) getenv();
         unset($env72A['BOOTGLY_STORAGE_DIR'], $env72A['BOOTGLY_PREFLIGHT_STATE']);
         $Proc72A = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/servidor.php', (string) $p72Own],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log72A, 'w'], 2 => ['file', $log72A, 'a']],
            $pipes72A,
            $d72,
            $env72A
         );
         $pid72A = is_resource($Proc72A) ? (int) proc_get_status($Proc72A)['pid'] : 0;
         $item72OwnRefused = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p72Own) !== 'rel-1:clean') {
               usleep(50_000);
            }
            $before72A = $Ask($p72Own);
            @unlink("{$d72}/atual");
            symlink('versoes/2', "{$d72}/atual");
            posix_kill($pid72A, SIGUSR2);
            $dlAb = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log72A), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $log72AText = (string) @file_get_contents($log72A);
            $item72OwnRefused = $before72A === 'rel-1:clean'
               && str_contains($log72AText, 'Reload aborted:')
               && str_contains($log72AText, 'BOOTGLY_STORAGE_DIR')
               && str_contains($log72AText, 'versoes/2/storage')
               && str_contains($log72AText, 'versoes/1/storage')
               && $Ask($p72Own) === 'rel-1:clean'
               && proc_get_status($Proc72A)['running'] === true
               && (glob("{$d72}/versoes/2/storage/pids/*.lock") ?: []) === [];
         }
         finally {
            $Stop($Proc72A);
         }

         // Leg 72B: Shared BOOTGLY_STORAGE_DIR outside releases -> reloads cleanly to rel-2
         $shared72 = "{$root}/st72-shared";
         $storageMode = $isRoot ? 0755 : 0700;
         mkdir($shared72, $storageMode, true);
         @chmod($shared72, $storageMode);
         @unlink("{$d72}/atual");
         symlink('versoes/1', "{$d72}/atual");
         $log72B = "{$root}/72b.log";
         $env72B = ['BOOTGLY_STORAGE_DIR' => $shared72] + $env72A;
         $Proc72B = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', 'atual/servidor.php', (string) $p72Shared],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log72B, 'w'], 2 => ['file', $log72B, 'a']],
            $pipes72B,
            $d72,
            $env72B
         );
         $pid72B = is_resource($Proc72B) ? (int) proc_get_status($Proc72B)['pid'] : 0;
         $item72SharedOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p72Shared) !== 'rel-1:clean') {
               usleep(50_000);
            }
            @unlink("{$d72}/atual");
            symlink('versoes/2', "{$d72}/atual");
            posix_kill($pid72B, SIGUSR2);
            $dl2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl2 && $Ask($p72Shared) !== 'rel-2:clean') {
               usleep(50_000);
            }
            $log72BText = (string) @file_get_contents($log72B);
            $item72SharedOk = $Ask($p72Shared) === 'rel-2:clean'
               && str_contains($log72BText, 'Reload aborted:') === false;
         }
         finally {
            $Stop($Proc72B);
         }

         // Leg 72C: Spoofed BOOTGLY_PREFLIGHT_STATE is scrubbed by start() AND
         // runtime-poisoned BOOTGLY_PREFLIGHT_STATE is scrubbed by reload() before pcntl_exec()
         $shared72C = "{$root}/st72-scrub";
         mkdir($shared72C, $storageMode, true);
         @chmod($shared72C, $storageMode);
         $srv72C = "{$root}/srv72c.php";
         $log72C = "{$root}/72c.log";
         file_put_contents($srv72C, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         \$bootMarker = getenv('BOOTGLY_PREFLIGHT_STATE');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         final class ReloadScrubServer extends HTTP_Server_CLI
         {
            protected function stage (): bool
            {
               putenv('BOOTGLY_PREFLIGHT_STATE=/poisoned/at/runtime');
               return parent::stage();
            }
         }
         \$Server = new ReloadScrubServer(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p72Scrub}, workers: 1, {$userNamed}));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(
            'boot=' . (\$bootMarker === false ? 'clean' : \$bootMarker)
            . ':worker=' . (getenv('BOOTGLY_PREFLIGHT_STATE') === false ? 'clean' : 'leaked')
         ));
         \$Server->start();
         PHP);
         @chmod($srv72C, 0644);
         $env72C = [
            'BOOTGLY_STORAGE_DIR' => $shared72C,
            'BOOTGLY_PREFLIGHT_STATE' => '/spoofed/state/dir'
         ] + $env72A;
         $Proc72C = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv72C],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log72C, 'w'], 2 => ['file', $log72C, 'a']],
            $pipes72C,
            $d72,
            $env72C
         );
         $pid72C = is_resource($Proc72C) ? (int) proc_get_status($Proc72C)['pid'] : 0;
         $item72ScrubOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p72Scrub) !== 'boot=/spoofed/state/dir:worker=clean') {
               usleep(50_000);
            }
            $startClean = $Ask($p72Scrub) === 'boot=/spoofed/state/dir:worker=clean';
            $m72C = strlen((string) @file_get_contents($log72C));
            posix_kill($pid72C, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlR && str_contains(substr((string) @file_get_contents($log72C), $m72C), 'Forking 1 worker') === false) {
               usleep(50_000);
            }
            $dlReady = hrtime(true) + 6_000_000_000;
            $after72C = '';
            while (hrtime(true) < $dlReady && ($after72C = $Ask($p72Scrub)) !== 'boot=clean:worker=clean') {
               usleep(50_000);
            }
            $log72CText = (string) @file_get_contents($log72C);
            $item72ScrubOk = $startClean
               && $after72C === 'boot=clean:worker=clean'
               && str_contains($log72CText, 'Reload aborted:') === false;
         }
         finally {
            $Stop($Proc72C);
         }

         yield assert(
            assertion: $item72OwnRefused && $item72SharedOk && $item72ScrubOk,
            description: 'Item 72: full-release symlink deploy aborts cleanly in preflight when storage dirs differ, succeeds with shared BOOTGLY_STORAGE_DIR, and scrubs BOOTGLY_PREFLIGHT_STATE on start/reload'
         );

         // ================================================================
         // # 2) Item 73: hidepid / unreadable /proc/<pid>/stat fallback in sweep()
         // ================================================================
         $shelf73 = "{$root}/shelf73";
         mkdir($shelf73, 0700, true);
         $SweepHost73 = new class($shelf73) extends TCP_Server_CLI {
            // * Data
            public static string $forcedShelf = '';

            public function __construct (string $shelf)
            {
               self::$forcedShelf = $shelf;
            }
            protected static function shelve (): array
            {
               return [self::$forcedShelf];
            }
         };

         // Dead PID & real zombie child still get swept through else -> Preflight::check()
         $deadTls73 = "{$shelf73}/bootgly-tls-99999996-12345-" . bin2hex(random_bytes(16));
         $deadPre73 = "{$shelf73}/bootgly-preflight-99999996-12345-" . bin2hex(random_bytes(8));
         $deadVet73 = "{$shelf73}/bootgly-vet-99999996-12345-" . bin2hex(random_bytes(8));
         mkdir($deadTls73, 0700);
         file_put_contents("{$deadTls73}/certificate.pem", 'dead');
         chmod($deadTls73, 0500);
         mkdir($deadPre73, 0700);
         file_put_contents("{$deadPre73}/prepend.php", "<?php\n");
         mkdir($deadVet73, 0700);
         file_put_contents("{$deadVet73}/probe.pem", "pem\n");

         $zPid73 = pcntl_fork();
         if ($zPid73 === 0) {
            exit(0);
         }
         $zombieOk73 = false;
         if ($zPid73 > 0) {
            try {
               $dlZ = hrtime(true) + 3_000_000_000;
               while (hrtime(true) < $dlZ && Preflight::tick($zPid73) !== null) {
                  usleep(10_000);
               }
               $zTls73 = "{$shelf73}/bootgly-tls-{$zPid73}-12345-" . bin2hex(random_bytes(16));
               $zPre73 = "{$shelf73}/bootgly-preflight-{$zPid73}-12345-" . bin2hex(random_bytes(8));
               mkdir($zTls73, 0700);
               file_put_contents("{$zTls73}/certificate.pem", 'zombie');
               chmod($zTls73, 0500);
               mkdir($zPre73, 0700);
               file_put_contents("{$zPre73}/prepend.php", "<?php\n");

               $RefSweep->invoke($SweepHost73);
               $zombieOk73 = is_dir($deadTls73) === false
                  && is_dir($deadPre73) === false
                  && is_dir($deadVet73) === false
                  && is_dir($zTls73) === false
                  && is_dir($zPre73) === false;
            }
            finally {
               pcntl_waitpid($zPid73, $stZ73);
            }
         }

         // Pin structurally that BOTH Preflight::sweep() and TCP_Server_CLI::sweep()
         // use an unconditional `else { ... check($PID, $artifactTime) ... }` after
         // `if ($liveTicks !== null)` (kills `is_dir('/proc/self')` and semantic
         // equivalents such as `file_exists('/proc/self')`).
         $ExtractMethod = static function (ReflectionMethod $Method): string {
            $lines = file((string) $Method->getFileName());
            if (is_array($lines) === false) {
               return '';
            }
            return implode('', array_slice($lines, $Method->getStartLine() - 1, $Method->getEndLine() - $Method->getStartLine() + 1));
         };
         $preflightSweepSrc = $ExtractMethod(new ReflectionMethod(Preflight::class, 'sweep'));
         $tcpSweepSrc = $ExtractMethod($RefSweep);
         $noProcSelfGate73 = preg_match(
            '/if\s*\(\s*\$liveTicks\s*!==\s*null\s*\)\s*\{\s*if\s*\(\s*\$liveTicks\s*===\s*\(int\)\s*\$matches\[2\]\s*\)\s*\{\s*continue;\s*\}\s*\}\s*else\s*\{\s*\$artifactTime\s*=\s*max\([^;]+\);\s*if\s*\(\s*self::check\(\$PID,\s*\$artifactTime\)\s*\)\s*\{\s*continue;\s*\}\s*\}/s',
            $preflightSweepSrc
         ) === 1
            && preg_match(
               '/if\s*\(\s*\$liveTicks\s*!==\s*null\s*\)\s*\{\s*if\s*\(\s*\$liveTicks\s*===\s*\(int\)\s*\$matches\[2\]\s*\)\s*\{\s*continue;\s*\}\s*\}\s*else\s*\{\s*\$artifactTime\s*=\s*max\([^;]+\);\s*if\s*\(\s*Preflight::check\(\$PID,\s*\$artifactTime\)\s*\)\s*\{\s*continue;\s*\}\s*\}/s',
               $tcpSweepSrc
            ) === 1;

         yield assert(
            assertion: $zombieOk73 && $noProcSelfGate73,
            description: 'Item 73: Preflight::sweep() and TCP_Server_CLI::sweep() always fall back to Preflight::check() when tick() returns null (hidepid-safe while still sweeping dead and zombie owners)'
         );

         // ================================================================
         // # 3) Item 70: CLI/Scripts::validate() symlink resolution & TCP_Server_CLI::start() preserved CWD
         // ================================================================
         $d70 = "{$root}/d70";
         $st70 = "{$root}/st70";
         mkdir($st70, $storageMode, true);
         @chmod($st70, $storageMode);
         mkdir("{$d70}/t/site", 0755, true);
         @chmod($d70, 0755);
         @chmod("{$d70}/t", 0755);
         @chmod("{$d70}/t/site", 0755);

         foreach ([1, 2, 3] as $rel) {
            $relDir = "{$d70}/versoes/{$rel}";
            mkdir("{$relDir}/projects/App", 0755, true);
            @chmod("{$d70}/versoes", 0755);
            @chmod($relDir, 0755);
            @chmod("{$relDir}/projects", 0755);
            @chmod("{$relDir}/projects/App", 0755);
            copy(BOOTGLY_ROOT_DIR . 'bootgly', "{$relDir}/bootgly");
            copy(BOOTGLY_ROOT_DIR . 'autoboot.php', "{$relDir}/autoboot.php");
            @chmod("{$relDir}/bootgly", 0755);
            @chmod("{$relDir}/autoboot.php", 0644);
            symlink(BOOTGLY_ROOT_DIR . 'Bootgly.php', "{$relDir}/Bootgly.php");
            symlink(BOOTGLY_ROOT_DIR . 'Bootgly', "{$relDir}/Bootgly");
            symlink(BOOTGLY_ROOT_DIR . 'scripts', "{$relDir}/scripts");
            file_put_contents("{$relDir}/projects/Bootgly.projects.php", "<?php return ['App' => []];\n");
            file_put_contents("{$relDir}/projects/App/App.Project.php", <<<PHP
            <?php
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\API\Projects\Project;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            return new Project(name: 'App', exportable: false, boot: static function (array \$a = [], array \$o = []): void {
               \$port = (int) getenv('BOOTGLY_TEST_PORT_70');
               \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
               \$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1, {$userNamed}));
               \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('v' . basename(BOOTGLY_ROOT_DIR)));
               \$Server->start();
            });
            PHP);
            file_put_contents("{$relDir}/config.php", "<?php return 'cfg-{$rel}';\n");
            file_put_contents("{$relDir}/srv-wd.php", <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            require __DIR__ . '/autoboot.php';
            \$cfg = require 'config.php';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p70Wd}, workers: 1, {$userNamed}));
            \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$cfg));
            \$Server->start();
            PHP);
            @chmod("{$relDir}/projects/Bootgly.projects.php", 0644);
            @chmod("{$relDir}/projects/App/App.Project.php", 0644);
            @chmod("{$relDir}/config.php", 0644);
            @chmod("{$relDir}/srv-wd.php", 0644);
         }
         symlink('versoes/1', "{$d70}/atual");
         symlink('../../atual/bootgly', "{$d70}/t/site/bootgly");

         // Leg 70A: Scripts::validate() security & symlink resolution unit assertions
         $spoofDir70 = "{$root}/spoof70";
         $stalePwd70 = "{$root}/stalepwd70";
         mkdir("{$spoofDir70}/sub", 0700, true);
         mkdir("{$stalePwd70}/sub", 0700, true);
         file_put_contents("{$spoofDir70}/sub/bootgly", "<?php echo 'evil';\n");
         file_put_contents("{$spoofDir70}/evil.php", "<?php echo 'evil';\n");
         symlink(BOOTGLY_ROOT_DIR . 'bootgly', "{$stalePwd70}/sub/bootgly");
         symlink("{$spoofDir70}/evil.php", "{$spoofDir70}/link-evil.php");
         symlink(BOOTGLY_ROOT_DIR . 'bootgly', "{$spoofDir70}/link-bootgly");
         symlink(BOOTGLY_ROOT_DIR . 'scripts/observability-ship.php', "{$spoofDir70}/link-builtin.php");

         $RunValidate = static function (string $script, string $pwd, string $cwd): int {
            $oldPwd = $_SERVER['PWD'] ?? null;
            $oldScript = $_SERVER['SCRIPT_FILENAME'] ?? null;
            $oldCwd = getcwd() ?: BOOTGLY_ROOT_BASE;
            chdir($cwd);
            $_SERVER['PWD'] = $pwd;
            $_SERVER['SCRIPT_FILENAME'] = $script;
            try {
               return (new Scripts())->validate();
            }
            finally {
               chdir($oldCwd);
               if ($oldPwd === null) {
                  unset($_SERVER['PWD']);
               }
               else {
                  $_SERVER['PWD'] = $oldPwd;
               }
               if ($oldScript === null) {
                  unset($_SERVER['SCRIPT_FILENAME']);
               }
               else {
                  $_SERVER['SCRIPT_FILENAME'] = $oldScript;
               }
            }
         };
         $scripts70UnitOk = $RunValidate('link-bootgly', $spoofDir70, $spoofDir70) === 1
            && $RunValidate("{$spoofDir70}/link-bootgly", $spoofDir70, $spoofDir70) === 1
            && $RunValidate('link-builtin.php', $spoofDir70, $spoofDir70) === 0
            && $RunValidate("{$spoofDir70}/link-builtin.php", $spoofDir70, $spoofDir70) === 0
            && $RunValidate('link-evil.php', $spoofDir70, $spoofDir70) === -1
            && $RunValidate("{$spoofDir70}/link-evil.php", $spoofDir70, $spoofDir70) === -1
            && $RunValidate('sub/bootgly', $stalePwd70, $spoofDir70) === -1
            && $RunValidate('link-bootgly/../../evil.php', $spoofDir70, $spoofDir70) === -1
            && $RunValidate("bootgly\0evil", $spoofDir70, $spoofDir70) === -1
            && $RunValidate("/tmp/bootgly\0evil", $spoofDir70, $spoofDir70) === -1
            && $RunValidate('nonexistent-rel-script.php', "/tmp/bad\0pwd", $spoofDir70) === -1;

         // Leg 70B: All 3 Item 70 `bootgly` symlink-deploy cases
         $Run70Case = static function (string $subDir, string $scriptArg, int $port, string $logFile, bool $setPwd) use ($d70, $st70, $Ask, $Stop): bool {
            @unlink("{$d70}/atual");
            symlink('versoes/1', "{$d70}/atual");
            $workDir = $subDir === '.' ? $d70 : "{$d70}/{$subDir}";
            $env = [
               'BOOTGLY_STORAGE_DIR' => $st70,
               'BOOTGLY_TEST_PORT_70' => (string) $port
            ] + (array) getenv();
            unset($env['BOOTGLY_PREFLIGHT_STATE'], $env['AI_AGENT'], $env['BOOTGLY_AGENT_STDOUT_REDIRECTED']);
            if ($setPwd) {
               $env['PWD'] = $workDir;
            }
            $Proc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $scriptArg, 'project', 'App', 'start'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
               $pipes,
               $workDir,
               $env
            );
            $pid = is_resource($Proc) ? (int) proc_get_status($Proc)['pid'] : 0;
            try {
               $dl = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dl && $Ask($port) !== 'v1') {
                  usleep(50_000);
               }
               if ($Ask($port) !== 'v1') {
                  return false;
               }
               @unlink("{$d70}/atual");
               symlink('versoes/2', "{$d70}/atual");
               posix_kill($pid, SIGUSR2);
               $dl2 = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dl2 && $Ask($port) !== 'v2') {
                  usleep(50_000);
               }
               $logText = (string) @file_get_contents($logFile);
               return $Ask($port) === 'v2'
                  && str_contains($logText, 'Invalid script') === false
                  && str_contains($logText, 'Reload aborted:') === false;
            }
            finally {
               $Stop($Proc);
            }
         };

         $case70_1 = $Run70Case('atual', 'bootgly', $p70A, "{$root}/70a.log", true);
         $case70_2 = $Run70Case('.', 'atual/bootgly', $p70B, "{$root}/70b.log", true);
         $case70_3 = $Run70Case('t/site', 'bootgly', $p70C, "{$root}/70c.log", true);

         // Leg 70C: systemd WorkingDirectory (PWD unset!) + relative `require 'config.php'` across 2 reloads
         @unlink("{$d70}/atual");
         symlink('versoes/1', "{$d70}/atual");
         $log70Wd = "{$root}/70wd.log";
         $env70Wd = ['BOOTGLY_STORAGE_DIR' => $st70] + (array) getenv();
         unset($env70Wd['PWD'], $env70Wd['BOOTGLY_PREFLIGHT_STATE']);
         $Proc70Wd = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', "{$d70}/atual/srv-wd.php"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log70Wd, 'w'], 2 => ['file', $log70Wd, 'a']],
            $pipes70Wd,
            "{$d70}/atual",
            $env70Wd
         );
         $pid70Wd = is_resource($Proc70Wd) ? (int) proc_get_status($Proc70Wd)['pid'] : 0;
         $case70WdOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p70Wd) !== 'cfg-1') {
               usleep(50_000);
            }
            $w1 = $Ask($p70Wd) === 'cfg-1';
            @unlink("{$d70}/atual");
            symlink('versoes/2', "{$d70}/atual");
            posix_kill($pid70Wd, SIGUSR2);
            $dl2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl2 && $Ask($p70Wd) !== 'cfg-2') {
               usleep(50_000);
            }
            $w2 = $Ask($p70Wd) === 'cfg-2';
            @unlink("{$d70}/atual");
            symlink('versoes/3', "{$d70}/atual");
            posix_kill($pid70Wd, SIGUSR2);
            $dl3 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl3 && $Ask($p70Wd) !== 'cfg-3') {
               usleep(50_000);
            }
            $w3 = $Ask($p70Wd) === 'cfg-3';
            $case70WdOk = $w1 && $w2 && $w3
               && str_contains((string) @file_get_contents($log70Wd), 'Reload aborted:') === false;
         }
         finally {
            $Stop($Proc70Wd);
         }

         yield assert(
            assertion: $scripts70UnitOk && $case70_1 && $case70_2 && $case70_3 && $case70WdOk,
            description: 'Item 70: Scripts::validate() resolves symlinks safely without stale-PWD spoofing, all 3 bootgly symlink-deploy invocations reload to v2, and systemd WorkingDirectory (no PWD) preserves CWD symlink across reloads'
         );

         // ================================================================
         // # 4) Item 75: AutoTLS bits: 4096 + HIGH:@SECLEVEL=3 3072-bit probe retry
         // ================================================================
         mkdir("{$root}/st75", 0755, true);
         $Own("{$root}/tmp75", 0700);
         $Own("{$root}/tls75", 0700);
         $opts75 = "{$root}/opts75.php";
         $srv75 = "{$root}/srv75.php";
         $log75 = "{$root}/75.log";
         file_put_contents($opts75, '<?php return [];');
         @chmod($opts75, 0644);
         file_put_contents($srv75, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st75');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$extra = require '{$opts75}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(...['host' => '127.0.0.1', 'port' => {$p75}, 'workers' => 1, {$userArray} ...\$extra]));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok75:' . getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv75, 0644);
         $env75 = ['TMPDIR' => "{$root}/tmp75"] + (array) getenv();
         $Proc75 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv75],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log75, 'w'], 2 => ['file', $log75, 'a']],
            $pipes75,
            BOOTGLY_ROOT_BASE,
            $env75
         );
         $pid75 = is_resource($Proc75) ? (int) proc_get_status($Proc75)['pid'] : 0;
         $item75Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $w75Init = '';
            while (hrtime(true) < $dl && str_starts_with($w75Init = $Ask($p75), 'ok75:') === false) {
               usleep(50_000);
            }

            // Negative control 1: bits: 2048 + @SECLEVEL=3 MUST still fail preflight
            $m75a = strlen((string) @file_get_contents($log75));
            file_put_contents($opts75, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$root}/tls75/s2048/', port: {$p75Gate}, bits: 2048, verify: false, allowPrivate: true, options: ['ciphers' => 'HIGH:@SECLEVEL=3'])];");
            posix_kill($pid75, SIGUSR2);
            $dl1 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl1 && str_contains(substr((string) @file_get_contents($log75), $m75a), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s75a = substr((string) @file_get_contents($log75), $m75a);
            $fail2048Ok = str_contains($s75a, 'OpenSSL handshake probe')
               && (glob("{$root}/tmp75/bootgly-vet-*") ?: []) === [];

            // Negative control 2: bits: 4096 + invalid cipher 'NADA' MUST still fail preflight & clean both vet dirs
            $m75b = strlen((string) @file_get_contents($log75));
            file_put_contents($opts75, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$root}/tls75/snada/', port: {$p75Gate}, bits: 4096, verify: false, allowPrivate: true, options: ['ciphers' => 'NADA'])];");
            posix_kill($pid75, SIGUSR2);
            $dl2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl2 && str_contains(substr((string) @file_get_contents($log75), $m75b), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s75b = substr((string) @file_get_contents($log75), $m75b);
            $failNadaOk = str_contains($s75b, 'OpenSSL handshake probe')
               && (glob("{$root}/tmp75/bootgly-vet-*") ?: []) === [];

            // Positive boundary leg: exact bits: 3072 + HIGH:@SECLEVEL=3 passes preflight via 3072-bit retry
            $m75c = strlen((string) @file_get_contents($log75));
            file_put_contents($opts75, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$root}/tls75/s3072/', port: {$p75Gate}, bits: 3072, verify: false, allowPrivate: true, options: ['ciphers' => 'HIGH:@SECLEVEL=3'])];");
            posix_kill($pid75, SIGUSR2);
            $dl3 = hrtime(true) + 15_000_000_000;
            $w75_3072 = '';
            while (hrtime(true) < $dl3 && str_starts_with($w75_3072 = $Ask($p75, '/', true), 'ok75:') === false) {
               usleep(100_000);
            }
            $s75c = substr((string) @file_get_contents($log75), $m75c);
            $pass3072Ok = str_starts_with($w75_3072, 'ok75:')
               && $w75_3072 !== $w75Init
               && is_dir("{$root}/tls75/s3072/certificates")
               && str_contains($s75c, 'Reload aborted:') === false
               && (glob("{$root}/tmp75/bootgly-vet-*") ?: []) === [];

            // Positive leg: unseeded bits: 4096 + HIGH:@SECLEVEL=3 passes preflight via 3072-bit retry and serves HTTPS
            $m75d = strlen((string) @file_get_contents($log75));
            file_put_contents($opts75, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$root}/tls75/s4096/', port: {$p75Gate}, bits: 4096, verify: false, allowPrivate: true, options: ['ciphers' => 'HIGH:@SECLEVEL=3'])];");
            posix_kill($pid75, SIGUSR2);
            $dl4 = hrtime(true) + 20_000_000_000;
            $w75_4096 = $w75_3072;
            while (hrtime(true) < $dl4) {
               $cur = $Ask($p75, '/', true);
               if (str_starts_with($cur, 'ok75:') && $cur !== $w75_3072) {
                  $w75_4096 = $cur;
                  break;
               }
               usleep(100_000);
            }
            $s75d = substr((string) @file_get_contents($log75), $m75d);
            $pass4096Ok = str_starts_with($w75_4096, 'ok75:')
               && $w75_4096 !== $w75_3072
               && is_dir("{$root}/tls75/s4096/certificates")
               && str_contains($s75d, 'Reload aborted:') === false
               && (glob("{$root}/tmp75/bootgly-vet-*") ?: []) === [];

            $item75Ok = $fail2048Ok && $failNadaOk && $pass3072Ok && $pass4096Ok;
         }
         finally {
            $Stop($Proc75);
         }

         yield assert(
            assertion: $item75Ok,
            description: 'Item 75: unseeded AutoTLS vet() retries once at 3072 bits when bits >= 3072 (accepts 3072 and 4096 + @SECLEVEL=3, still rejects 2048 + @SECLEVEL=3 and invalid ciphers, leaks zero bootgly-vet-* dirs)'
         );

         // ================================================================
         // # 5) Item 74: AutoTLS external challenges directory preflight validation
         // ================================================================
         mkdir("{$root}/st74a", 0755, true);
         mkdir("{$root}/st74b", 0755, true);
         $Own("{$root}/w74", 0700);
         $roParent74 = "{$root}/ro-parent-74";
         mkdir($roParent74, 0500, true);
         $badChallenges74 = $isRoot ? '/nao/pode' : "{$roParent74}/desafios";
         $goodChallenges74 = "{$root}/w74/x/desafios";

         // Leg 74A: HTTP -> enable AutoTLS with uncreatable challenges -> refused in preflight, HTTP stays up
         $opts74A = "{$root}/opts74a.php";
         $srv74A = "{$root}/srv74a.php";
         $log74A = "{$root}/74a.log";
         file_put_contents($opts74A, '<?php return [];');
         @chmod($opts74A, 0644);
         file_put_contents($srv74A, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st74a');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$extra = require '{$opts74A}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(...['host' => '127.0.0.1', 'port' => {$p74A}, 'workers' => 1, {$userArray} ...\$extra]));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok74a'));
         \$Server->start();
         PHP);
         @chmod($srv74A, 0644);
         $Proc74A = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv74A],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log74A, 'w'], 2 => ['file', $log74A, 'a']],
            $pipes74A,
            BOOTGLY_ROOT_BASE
         );
         $pid74A = is_resource($Proc74A) ? (int) proc_get_status($Proc74A)['pid'] : 0;
         $leg74AOk = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p74A) !== 'ok74a') {
               usleep(50_000);
            }
            file_put_contents($opts74A, "<?php return ['AutoTLS' => new Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\AutoTLS(domains: ['localhost'], email: 'a@b.test', directory: 'https://127.0.0.1:1/directory', path: '{$root}/w74/tls74a/', challenges: '{$badChallenges74}', port: {$p74AGate}, verify: false, allowPrivate: true)];");
            posix_kill($pid74A, SIGUSR2);
            $dlAb = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log74A), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $log74AText = (string) @file_get_contents($log74A);
            $leg74AOk = str_contains($log74AText, 'Reload aborted:')
               && str_contains($log74AText, 'challenge directory')
               && $Ask($p74A) === 'ok74a'
               && proc_get_status($Proc74A)['running'] === true;
         }
         finally {
            $Stop($Proc74A);
         }

         // Leg 74B + 74C: AutoTLS already active (valid cert stored!) -> bad challenges refused; good external challenges accepted
         $opts74B = "{$root}/opts74b.php";
         $srv74B = "{$root}/srv74b.php";
         $log74B = "{$root}/74b.log";
         file_put_contents($opts74B, '<?php return null;');
         @chmod($opts74B, 0644);
         file_put_contents($srv74B, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st74b');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$ch = require '{$opts74B}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p74B},
            workers: 1,
            {$userNamed}
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st74b/tls/',
               challenges: \$ch,
               port: {$p74BGate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv74B, 0644);
         $Proc74B = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv74B],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log74B, 'w'], 2 => ['file', $log74B, 'a']],
            $pipes74B,
            BOOTGLY_ROOT_BASE
         );
         $pid74B = is_resource($Proc74B) ? (int) proc_get_status($Proc74B)['pid'] : 0;
         $leg74BOk = false;
         $leg74COk = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            $w74Before = '';
            while (hrtime(true) < $dl && ($w74Before = $Ask($p74B, '/', true)) === '') {
               usleep(100_000);
            }
            // Bad challenges with existing valid cert -> must abort in preflight, keep HTTPS up
            $m74B = strlen((string) @file_get_contents($log74B));
            file_put_contents($opts74B, "<?php return '{$badChallenges74}';");
            posix_kill($pid74B, SIGUSR2);
            $dlAb = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlAb && str_contains(substr((string) @file_get_contents($log74B), $m74B), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s74B = substr((string) @file_get_contents($log74B), $m74B);
            $leg74BOk = $w74Before !== ''
               && str_contains($s74B, 'Reload aborted:')
               && str_contains($s74B, 'challenge directory')
               && $Ask($p74B, '/', true) === $w74Before
               && proc_get_status($Proc74B)['running'] === true;

            // Control: creatable external challenges -> reloads cleanly and creates dir
            $m74C = strlen((string) @file_get_contents($log74B));
            file_put_contents($opts74B, "<?php return '{$goodChallenges74}';");
            posix_kill($pid74B, SIGUSR2);
            $dlC = hrtime(true) + 12_000_000_000;
            $w74After = $w74Before;
            while (hrtime(true) < $dlC) {
               $cur = $Ask($p74B, '/', true);
               if ($cur !== '' && $cur !== $w74Before) {
                  $w74After = $cur;
                  break;
               }
               usleep(100_000);
            }
            $s74C = substr((string) @file_get_contents($log74B), $m74C);
            $leg74COk = $w74After !== ''
               && $w74After !== $w74Before
               && is_dir($goodChallenges74)
               && str_contains($s74C, 'Reload aborted:') === false;
         }
         finally {
            $Stop($Proc74B);
            @chmod($roParent74, 0700);
         }

         // Leg 74D: Direct preflight symlink / non-directory challenges check in an
         // isolated subprocess with its own BOOTGLY_STORAGE_BASE so this test never
         // creates or pollutes `<repo>/storage/pids` across UID 1000 / UID 0 runs.
         $st74d = "{$root}/st74d";
         mkdir($st74d, $storageMode, true);
         @chmod($st74d, $storageMode);
         $symCh74 = "{$root}/sym-ch-74";
         mkdir("{$root}/real-ch-74", 0755);
         symlink("{$root}/real-ch-74", $symCh74);
         $fileCh74 = "{$root}/file-ch-74";
         file_put_contents($fileCh74, 'x');
         @chmod($fileCh74, 0644);
         $probe74D = "{$root}/probe74d.php";
         file_put_contents($probe74D, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$st74d}');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs};
         \$out = ['sym' => '', 'file' => ''];
         foreach (['sym' => '{$symCh74}', 'file' => '{$fileCh74}'] as \$key => \$challengesPath) {
            try {
               \$H = new HTTP_Server_CLI(Mode: Modes::Test);
               \$H->configure(new Configs(
                  host: '127.0.0.1',
                  port: {$p74A},
                  workers: 1,
                  {$userNamed}
                  AutoTLS: new AutoTLS(
                     domains: ['localhost'],
                     email: 'a@b.test',
                     directory: 'https://127.0.0.1:1/directory',
                     path: '{$root}/st74b/tls/',
                     challenges: \$challengesPath,
                     port: {$p74AGate},
                     verify: false,
                     allowPrivate: true
                  )
               ));
            }
            catch (RuntimeException \$E) {
               \$out[\$key] = \$E->getMessage();
            }
         }
         echo json_encode(\$out);
         PHP);
         @chmod($probe74D, 0644);
         $env74D = [Preflight::TOKEN => str_repeat('b', 64)] + (array) getenv();
         unset($env74D['BOOTGLY_STORAGE_DIR'], $env74D['BOOTGLY_PREFLIGHT_STATE']);
         $Proc74D = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $probe74D],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes74D,
            BOOTGLY_ROOT_BASE,
            $env74D
         );
         $leg74DOk = false;
         if (is_resource($Proc74D)) {
            $out74D = (string) stream_get_contents($pipes74D[1]);
            fclose($pipes74D[1]);
            fclose($pipes74D[2]);
            $rc74D = proc_close($Proc74D);
            $decoded74D = json_decode(trim($out74D), true);
            $leg74DOk = $rc74D === 0
               && is_array($decoded74D)
               && str_contains((string) ($decoded74D['sym'] ?? ''), 'symlink')
               && str_contains((string) ($decoded74D['file'] ?? ''), 'not a directory');
         }

         yield assert(
            assertion: $leg74AOk && $leg74BOk && $leg74COk && $leg74DOk,
            description: 'Item 74: AutoTLS preflight validates external challenges dir (uncreatable, symlink, non-dir) even with a valid stored cert, while allowing creatable external challenges'
         );

         // ================================================================
         // # 6) Item 71: Spilled php://temp (> 2 MB) cleaned before SIGKILL across reloads & errors
         // ================================================================
         mkdir("{$root}/st71", 0755, true);
         $Own("{$root}/tmp71", 0700);
         $mode71 = "{$root}/mode71.php";
         $srv71 = "{$root}/srv71.php";
         $log71 = "{$root}/71.log";
         file_put_contents($mode71, '<?php return "ok";');
         @chmod($mode71, 0644);
         file_put_contents($srv71, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st71');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Spilled = fopen('php://temp', 'w+');
         fwrite(\$Spilled, str_repeat('x', 3_000_000));
         \$m = require '{$mode71}';
         if (\$m === 'throw') {
            throw new RuntimeException('boom-71');
         }
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         if (\$m === 'bad-tls') {
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p71}, workers: 1, {$userNamed} secure: ['local_cert' => '/nonexistent/71.pem']));
         }
         else {
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$p71}, workers: 1, {$userNamed}));
         }
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) getmypid()));
         \$Server->start();
         PHP);
         @chmod($srv71, 0644);
         $env71 = ['TMPDIR' => "{$root}/tmp71"] + (array) getenv();
         $Proc71 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv71],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log71, 'w'], 2 => ['file', $log71, 'a']],
            $pipes71,
            BOOTGLY_ROOT_BASE,
            $env71
         );
         $pid71 = is_resource($Proc71) ? (int) proc_get_status($Proc71)['pid'] : 0;
         $item71Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $w71 = '';
            while (hrtime(true) < $dl && ($w71 = $Ask($p71)) === '') {
               usleep(50_000);
            }
            $cStart71 = count(glob("{$root}/tmp71/php*") ?: []);

            // Accepted reload #1 & #2
            $wPrev71 = $w71;
            $reloads71Ok = $w71 !== '';
            $countsAfterReload = true;
            for ($r = 0; $r < 2; $r++) {
               posix_kill($pid71, SIGUSR2);
               $dlR = hrtime(true) + 10_000_000_000;
               $wNext71 = $wPrev71;
               while (hrtime(true) < $dlR) {
                  $cur = $Ask($p71);
                  if ($cur !== '' && $cur !== $wPrev71) {
                     $wNext71 = $cur;
                     break;
                  }
                  usleep(50_000);
               }
               if ($wNext71 === '' || $wNext71 === $wPrev71) {
                  $reloads71Ok = false;
               }
               $wPrev71 = $wNext71;
               if (count(glob("{$root}/tmp71/php*") ?: []) !== 1) {
                  $countsAfterReload = false;
               }
            }

            // Vet-error reload (endorse error path)
            $m71a = strlen((string) @file_get_contents($log71));
            file_put_contents($mode71, '<?php return "bad-tls";');
            posix_kill($pid71, SIGUSR2);
            $dlE1 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlE1 && str_contains(substr((string) @file_get_contents($log71), $m71a), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $cVet71 = count(glob("{$root}/tmp71/php*") ?: []);

            // Throw-error reload ($prependBase shutdown path)
            $m71b = strlen((string) @file_get_contents($log71));
            file_put_contents($mode71, '<?php return "throw";');
            posix_kill($pid71, SIGUSR2);
            $dlE2 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlE2 && str_contains(substr((string) @file_get_contents($log71), $m71b), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $cThrow71 = count(glob("{$root}/tmp71/php*") ?: []);

            $Stop($Proc71);
            $Proc71 = null;
            $cEnd71 = count(glob("{$root}/tmp71/php*") ?: []);
            $item71Ok = $reloads71Ok
               && $countsAfterReload
               && ($isRoot ? $cStart71 <= 1 : $cStart71 === 1)
               && $cVet71 === 1
               && $cThrow71 === 1
               && $cEnd71 === 0;
         }
         finally {
            $Stop($Proc71);
         }

         yield assert(
            assertion: $item71Ok,
            description: 'Item 71: spilled php://temp (> 2 MB) temporary files unlink cleanly before SIGKILL across pass, vet-error, and throw-error preflights'
         );

         // ================================================================
         // # 7) Item 76: Cross-container shared-/tmp flock protection on TLS key copies
         // ================================================================
         $shelf76 = "{$root}/shelf76";
         mkdir($shelf76, 0700, true);
         $SweepHost76 = new class($shelf76) extends TCP_Server_CLI {
            // * Data
            public static string $forcedShelf = '';

            public function __construct (string $shelf)
            {
               self::$forcedShelf = $shelf;
            }
            protected static function shelve (): array
            {
               return [self::$forcedShelf];
            }
         };

         // Simulate a live owner in another PID namespace (dead PID 99999991 in this
         // namespace!) holding persist()'s LOCK_SH on its sealed key copy files.
         $foreignDir76 = "{$shelf76}/bootgly-tls-99999991-12345-" . bin2hex(random_bytes(16));
         $PairReady76 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $PairDone76 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $holder76 = is_array($PairReady76) && is_array($PairDone76) ? pcntl_fork() : -1;
         if ($holder76 === 0) {
            fclose($PairReady76[0]);
            fclose($PairDone76[1]);
            mkdir($foreignDir76, 0700);
            $H1 = $RefPersist->invoke($SweepHost76, "{$foreignDir76}/certificate.pem", 'cert-76');
            $H2 = $RefPersist->invoke($SweepHost76, "{$foreignDir76}/private-key.pem", 'key-76');
            chmod($foreignDir76, 0500);
            $placed76 = $RefPlace->invoke($SweepHost76, 'cert-live', 'key-live');
            $liveDir76 = is_array($placed76) ? $placed76['directory'] : '';
            fwrite($PairReady76[1], (is_resource($H1) && is_resource($H2) && $liveDir76 !== '' ? $liveDir76 : 'ERR') . "\n");
            fclose($PairReady76[1]);
            stream_set_timeout($PairDone76[0], 10);
            fread($PairDone76[0], 4);
            fclose($PairDone76[0]);
            // Exit without deleting $foreignDir76 (simulating container crash / SIGKILL)
            if (is_array($placed76)) {
               $RefRelease->invoke($SweepHost76, $placed76);
            }
            if (is_resource($H1)) {
               fclose($H1);
            }
            if (is_resource($H2)) {
               fclose($H2);
            }
            exit(0);
         }
         $lockHeldSurvives76 = false;
         $lockReleasedSwept76 = false;
         if ($holder76 > 0 && is_array($PairReady76) && is_array($PairDone76)) {
            try {
               fclose($PairReady76[1]);
               fclose($PairDone76[0]);
               stream_set_timeout($PairReady76[0], 5);
               $liveDir76 = trim((string) fgets($PairReady76[0]));
               fclose($PairReady76[0]);

               // While $holder76 is alive, sweep() MUST spare $foreignDir76 despite
               // PID 99999991 being absent in this namespace, AND keep its 0500 mode!
               $RefSweep->invoke($SweepHost76);
               clearstatcache(true, $foreignDir76);
               $stForeign = @lstat($foreignDir76);
               $lockHeldSurvives76 = $liveDir76 !== '' && $liveDir76 !== 'ERR'
                  && is_dir($foreignDir76)
                  && is_file("{$foreignDir76}/certificate.pem")
                  && is_array($stForeign) && (((int) $stForeign['mode'] & 0777) === 0500)
                  && is_dir($liveDir76);

               // Let $holder76 exit so kernel drops LOCK_SH -> next sweep() MUST reclaim $foreignDir76
               fwrite($PairDone76[1], 'go');
               fclose($PairDone76[1]);
               pcntl_waitpid($holder76, $stH76);
               $holder76 = -1;

               $RefSweep->invoke($SweepHost76);
               $lockReleasedSwept76 = is_dir($foreignDir76) === false;
            }
            finally {
               if ($holder76 > 0) {
                  @posix_kill($holder76, SIGKILL);
                  pcntl_waitpid($holder76, $stH76);
               }
            }
         }

         // Leg 76B: Symlink entry inside candidate bootgly-tls-* dir is never followed or swept
         $symTarget76 = "{$root}/target76.txt";
         file_put_contents($symTarget76, 'keep-me');
         $symDir76 = "{$shelf76}/bootgly-tls-99999992-12345-" . bin2hex(random_bytes(16));
         mkdir($symDir76, 0700);
         symlink($symTarget76, "{$symDir76}/certificate.pem");
         $RefSweep->invoke($SweepHost76);
         $symSafe76 = is_dir($symDir76) && is_file($symTarget76) && file_get_contents($symTarget76) === 'keep-me';

         // Leg 76C: Live 2-worker AutoTLS server keeps 3 key dirs across reload and leaves 0 on stop
         mkdir("{$root}/st76", 0755, true);
         $Own("{$root}/tmp76", 0700);
         $srv76 = "{$root}/srv76.php";
         $log76 = "{$root}/76.log";
         file_put_contents($srv76, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st76');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p76Live},
            workers: 2,
            {$userNamed}
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st76/tls/',
               port: {$p76Gate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok76'));
         \$Server->start();
         PHP);
         @chmod($srv76, 0644);
         $env76 = ['TMPDIR' => "{$root}/tmp76"] + (array) getenv();
         $Proc76 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv76],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log76, 'w'], 2 => ['file', $log76, 'a']],
            $pipes76,
            BOOTGLY_ROOT_BASE,
            $env76
         );
         $pid76 = is_resource($Proc76) ? (int) proc_get_status($Proc76)['pid'] : 0;
         $liveCleanup76Ok = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($p76Live, '/', true) !== 'ok76') {
               usleep(100_000);
            }
            $cStart76 = count(glob("{$root}/tmp76/bootgly-tls-*") ?: []);
            $m76 = strlen((string) @file_get_contents($log76));
            posix_kill($pid76, SIGUSR2);
            $dlR = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dlR && str_contains(substr((string) @file_get_contents($log76), $m76), 'Forking 2 workers') === false) {
               usleep(100_000);
            }
            $dlReady = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlReady && $Ask($p76Live, '/', true) !== 'ok76') {
               usleep(100_000);
            }
            $cReload76 = 0;
            $dlSweep76 = hrtime(true) + 3_000_000_000;
            while (hrtime(true) < $dlSweep76) {
               $cReload76 = count(glob("{$root}/tmp76/bootgly-tls-*") ?: []);
               if ($cReload76 === 3) {
                  break;
               }
               usleep(50_000);
            }
            $Stop($Proc76);
            $Proc76 = null;
            $cStop76 = count(glob("{$root}/tmp76/bootgly-tls-*") ?: []);
            $liveCleanup76Ok = $cStart76 === 3 && $cReload76 === 3 && $cStop76 === 0;
         }
         finally {
            $Stop($Proc76);
         }

         yield assert(
            assertion: $lockHeldSurvives76 && $lockReleasedSwept76 && $symSafe76 && $liveCleanup76Ok,
            description: 'Item 76: persist() LOCK_SH protects key copies across PID namespaces, sweep() reclaims unlocked dirs without following symlinks, and live AutoTLS stop/reload leaves 0 dirs'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
