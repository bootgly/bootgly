<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\State;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\Preflight;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs as TCPConfigs;


return new Test(
   description: 'TCP/HTTP server: preflight shutdown isolation (41), AutoTLS vet/seal diagnostics (42), post-start resilience (43), localhost + simultaneous exclusivity (26), configurable preflightTimeout + worker respawn (47), drain-window file drift (48), script FD hygiene (49b), stdout-noise error FD (50), and PID-reuse + sys_temp_dir key sweep (51)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('tcp-beta3-cluster-b');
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

      // Reserve distinct ports
      $ports = [];
      for ($i = 0; $i < 12; $i++) {
         $ports[] = Ports::reserve('tcp');
      }
      [$p41, $p42, $p42Gate, $p43, $p26A, $p26B, $p26Shared, $p26Race, $p47, $p48, $p49, $p51] = $ports;
      $p51Gate = Ports::reserve('tcp');

      // Mint self-signed cert for CA testing
      $K = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $K, ['digest_alg' => 'sha256']);
      $X = openssl_csr_sign($CSR, null, $K, 30, ['digest_alg' => 'sha256']);
      $certPem = '';
      $keyPem = '';
      openssl_x509_export($X, $certPem);
      openssl_pkey_export($K, $keyPem);
      file_put_contents("{$root}/ca.pem", "{$certPem}{$keyPem}");

      try {
         // ================================================================
         // # 1) Item 41 + Item 50: Preflight shutdown isolation & stdout noise
         // ================================================================
         mkdir("{$root}/st41", 0700, true);
         $marker41 = "{$root}/no-ar";
         $routes41 = "{$root}/routes41.php";
         $srv41 = "{$root}/srv41.php";
         $log41 = "{$root}/41.log";
         file_put_contents($routes41, '<?php $ver = "v1";');
         file_put_contents($srv41, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st41');
         require '{$autoboot}';
         use Bootgly\ACI\Events\Delay;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         for (\$i = 1; \$i <= 40; \$i++) {
            echo str_repeat('N', 52) . " booting module {\$i} ... ok\\n";
         }
         touch('{$marker41}');
         \$pid = getmypid();
         register_shutdown_function(static function () use (\$pid): void {
            if (getmypid() === \$pid) {
               @unlink('{$marker41}');
            }
         });
         \$ver = 'v0';
         require '{$routes41}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p41}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$R->URI === '/slow'
            ? \$S->defer(static function (\$S): void { Fiber::suspend(new Delay(2.5)); \$S(body: 'slow'); })
            : \$S->send(\$ver));
         \$Server->start();
         PHP);

         $Proc41 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv41],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log41, 'w'], 2 => ['file', $log41, 'a']],
            $pipes41,
            BOOTGLY_ROOT_BASE
         );
         $pid41 = is_resource($Proc41) ? (int) proc_get_status($Proc41)['pid'] : 0;
         $item41Ok = false;
         $item50Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p41) !== 'v1') {
               usleep(50_000);
            }
            $beforeOk = $Ask($p41) === 'v1' && is_file($marker41);

            // Trigger valid reload to v2 while a slow deferred request holds drain
            file_put_contents($routes41, '<?php $ver = "v2";');
            $Slow = @stream_socket_client("tcp://127.0.0.1:{$p41}", $sc, $sm, 1.0);
            if ($Slow !== false) {
               stream_set_blocking($Slow, false);
               fwrite($Slow, "GET /slow HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            }
            usleep(200_000);
            posix_kill($pid41, SIGUSR2);
            usleep(1_000_000);
            $duringOk = is_file($marker41);
            if ($Slow !== false) {
               stream_set_blocking($Slow, true);
               stream_set_timeout($Slow, 5);
               stream_get_contents($Slow);
               fclose($Slow);
            }
            $dlV2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlV2 && $Ask($p41) !== 'v2') {
               usleep(50_000);
            }
            $afterOk = $Ask($p41) === 'v2' && is_file($marker41);

            // Refused reload with >2400 bytes stdout noise + syntax error on line 10 (kills M25)
            $mark41 = is_file($log41) ? strlen((string) file_get_contents($log41)) : 0;
            file_put_contents($routes41, "<?php\n// 2\n// 3\n// 4\n// 5\n// 6\n// 7\n// 8\n// 9\n\$x = ((1);\n");
            posix_kill($pid41, SIGUSR2);
            $dlRef = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlRef && str_contains(substr((string) @file_get_contents($log41), $mark41), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $slice41 = substr((string) @file_get_contents($log41), $mark41);
            $refusedOk = is_file($marker41) && $Ask($p41) === 'v2';

            $abortLine = '';
            foreach (explode("\n", $slice41) as $line) {
               if (str_contains($line, 'Reload aborted:')) {
                  $abortLine = $line;
                  break;
               }
            }
            $item41Ok = $beforeOk && $duringOk && $afterOk && $refusedOk;
            $item50Ok = $abortLine !== ''
               && (str_contains($abortLine, 'ParseError') || str_contains($abortLine, 'syntax error'))
               && str_contains($abortLine, 'routes41.php')
               && str_contains($abortLine, "\e") === false
               && strlen($abortLine) <= 1200;
         }
         finally {
            $Stop($Proc41);
         }

         yield assert(
            assertion: $item41Ok,
            description: 'Item 41: preflight never executes application register_shutdown_function on accepted or syntax-error refused reloads'
         );
         yield assert(
            assertion: $item50Ok,
            description: 'Item 50: dedicated preflight error channel surfaces syntax error + file despite 30 lines of startup stdout noise'
         );

         // ================================================================
         // # 2) Item 42: Invalid AutoTLS options caught in vet() + exact seal() error
         // ================================================================
         mkdir("{$root}/st42", 0700, true);
         $opts42 = "{$root}/opts42.php";
         $srv42 = "{$root}/srv42.php";
         $log42 = "{$root}/42.log";
         file_put_contents($opts42, '<?php return [];');
         file_put_contents($srv42, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st42');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p42},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st42/tls/',
               port: {$p42Gate},
               verify: false,
               allowPrivate: true,
               options: require '{$opts42}'
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('tls-ok'));
         \$Server->start();
         PHP);

         $Proc42 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv42],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log42, 'w'], 2 => ['file', $log42, 'a']],
            $pipes42,
            BOOTGLY_ROOT_BASE
         );
         $pid42 = is_resource($Proc42) ? (int) proc_get_status($Proc42)['pid'] : 0;
         $item42BadOpts = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($p42, '/', true) !== 'tls-ok') {
               usleep(100_000);
            }
            $started42 = $Ask($p42, '/', true) === 'tls-ok';
            $swapsBefore42 = glob("{$root}/st42/tls/swaps/*") ?: [];

            // Invalid cafile on AutoTLS
            $m1 = strlen((string) @file_get_contents($log42));
            file_put_contents($opts42, "<?php return ['verify_peer' => true, 'cafile' => '/nonexistent/autotls-ca.pem'];");
            posix_kill($pid42, SIGUSR2);
            $dl1 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl1 && str_contains(substr((string) @file_get_contents($log42), $m1), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s1 = substr((string) @file_get_contents($log42), $m1);
            $badCaOk = str_contains($s1, 'Reload aborted:')
               && str_contains($s1, '/nonexistent/autotls-ca.pem')
               && $Ask($p42, '/', true) === 'tls-ok';

            // Invalid ciphers on AutoTLS
            $m2 = strlen((string) @file_get_contents($log42));
            file_put_contents($opts42, "<?php return ['ciphers' => 'NOPE'];");
            posix_kill($pid42, SIGUSR2);
            $dl2 = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl2 && str_contains(substr((string) @file_get_contents($log42), $m2), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $s2 = substr((string) @file_get_contents($log42), $m2);
            $badCipherOk = str_contains($s2, 'Reload aborted:')
               && $Ask($p42, '/', true) === 'tls-ok';
            $swapsAfter42 = glob("{$root}/st42/tls/swaps/*") ?: [];

            $item42BadOpts = $started42 && $badCaOk && $badCipherOk && $swapsAfter42 === $swapsBefore42;
         }
         finally {
            $Stop($Proc42);
         }

         // Deleted cafile after startup -> seal() reports deleted cafile, not /tmp
         mkdir("{$root}/st42b", 0700, true);
         $clientsCa = "{$root}/clients-42.pem";
         copy("{$root}/ca.pem", $clientsCa);
         $log42b = "{$root}/42b.log";
         $srv42b = "{$root}/srv42b.php";
         file_put_contents($srv42b, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st42b');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p42},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st42b/tls/',
               port: {$p42Gate},
               verify: false,
               allowPrivate: true,
               options: ['verify_peer' => true, 'verify_peer_name' => false, 'cafile' => '{$clientsCa}']
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok'));
         \$Server->start();
         PHP);
         $Proc42b = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv42b],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log42b, 'w'], 2 => ['file', $log42b, 'a']],
            $pipes42b,
            BOOTGLY_ROOT_BASE
         );
         $pid42b = is_resource($Proc42b) ? (int) proc_get_status($Proc42b)['pid'] : 0;
         $item42SealMsg = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && count(glob("{$root}/st42b/tls/swaps/*", GLOB_ONLYDIR) ?: []) < 1) {
               usleep(100_000);
            }
            usleep(600_000);
            @unlink($clientsCa);
            posix_kill($pid42b, SIGUSR2);
            $dlS = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlS && str_contains((string) @file_get_contents($log42b), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $sealLog = (string) @file_get_contents($log42b);
            $item42SealMsg = str_contains($sealLog, 'Reload aborted: could not seal the active TLS credential')
               && str_contains($sealLog, 'clients-42.pem')
               && str_contains($sealLog, 'temporary directories may be full or unwritable') === false
               && proc_get_status($Proc42b)['running'] === true;
         }
         finally {
            $Stop($Proc42b);
         }

         yield assert(
            assertion: $item42BadOpts && $item42SealMsg,
            description: 'Item 42: AutoTLS vet() catches invalid cafile and ciphers read-only without mutating swaps, and seal() reports deleted cafile instead of blaming temp dirs'
         );

         // ================================================================
         // # 3) Item 43: ServerStarted / ServerAdvertised / Worker::Boot exceptions + read-only storage
         // ================================================================
         mkdir("{$root}/st43", 0700, true);
         $ver43 = "{$root}/ver43.php";
         $srv43 = "{$root}/srv43.php";
         $log43 = "{$root}/43.log";
         file_put_contents($ver43, '<?php const FAIL43 = false; const TAG43 = "v1";');
         file_put_contents($srv43, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st43');
         require '{$autoboot}';
         require '{$ver43}';
         use Bootgly\ABI\Events\Emitter;
         use Bootgly\ACI\Process\Events as WorkerEvents;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         Emitter::\$Instance->listen(WorkerEvents::Boot, static function (): void {
            if (FAIL43) {
               throw new RuntimeException("worker-boot-boom\\n\\e[31m@\\\\;WB_TAG");
            }
         });
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p43}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(TAG43));
         \$Server->on(Events::ServerStarted, static function (): void {
            if (FAIL43) {
               throw new RuntimeException("started-boom\\n\\e[31m@\\\\;ST_TAG");
            }
         });
         \$Server->on(Events::ServerAdvertised, static function (): void {
            if (FAIL43) {
               throw new RuntimeException("advertised-boom\\n\\e[31m@\\\\;AD_TAG");
            }
         });
         \$Server->start();
         PHP);

         $Proc43 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv43],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log43, 'w'], 2 => ['file', $log43, 'a']],
            $pipes43,
            BOOTGLY_ROOT_BASE
         );
         $pid43 = is_resource($Proc43) ? (int) proc_get_status($Proc43)['pid'] : 0;
         $item43HooksOk = false;
         $item43StorageOk = true;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p43) !== 'v1') {
               usleep(50_000);
            }
            // Reload into throwing ServerStarted, ServerAdvertised & Worker::Boot -> must survive and serve v2
            // Poll until BOTH v2 responds AND all three sanitized log markers have flushed (fixes L2-1 flake + pins R1-06)
            file_put_contents($ver43, '<?php const FAIL43 = true; const TAG43 = "v2";');
            posix_kill($pid43, SIGUSR2);
            $dl2 = hrtime(true) + 10_000_000_000;
            $v2Ready43 = false;
            $log43Text = '';
            while (hrtime(true) < $dl2) {
               if ($v2Ready43 === false && $Ask($p43) === 'v2') {
                  $v2Ready43 = true;
               }
               $log43Text = (string) @file_get_contents($log43);
               if (
                  $v2Ready43
                  && str_contains($log43Text, 'started-boom')
                  && str_contains($log43Text, 'advertised-boom')
                  && str_contains($log43Text, 'worker-boot-boom')
               ) {
                  break;
               }
               usleep(50_000);
            }
            $item43HooksOk = $v2Ready43
               && $Ask($p43) === 'v2'
               && str_contains($log43Text, 'started-boom')
               && str_contains($log43Text, 'advertised-boom')
               && str_contains($log43Text, 'worker-boot-boom')
               && str_contains($log43Text, "\e[31m") === false
               && str_contains($log43Text, '\;ST_TAG')
               && str_contains($log43Text, '\;AD_TAG')
               && str_contains($log43Text, '\;WB_TAG');

            // Read-only storage directory aborts reload in preflight (when non-root)
            if ($isRoot === false) {
               $m43 = strlen((string) @file_get_contents($log43));
               file_put_contents($ver43, '<?php const FAIL43 = false; const TAG43 = "v3";');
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
               $ChmodR("{$root}/st43", 0500);
               try {
                  posix_kill($pid43, SIGUSR2);
                  $dlRo = hrtime(true) + 6_000_000_000;
                  while (hrtime(true) < $dlRo && str_contains(substr((string) @file_get_contents($log43), $m43), 'Reload aborted:') === false) {
                     usleep(50_000);
                  }
                  $sRo = substr((string) @file_get_contents($log43), $m43);
                  $item43StorageOk = str_contains($sRo, 'Reload aborted:')
                     && str_contains($sRo, 'not writable')
                     && $Ask($p43) === 'v2'
                     && proc_get_status($Proc43)['running'] === true;
               }
               finally {
                  $ChmodR("{$root}/st43", 0700);
               }
            }
         }
         finally {
            $Stop($Proc43);
         }

         yield assert(
            assertion: $item43HooksOk && $item43StorageOk,
            description: 'Item 43: exceptions in ServerStarted/ServerAdvertised/Worker::Boot are logged without crashing reload, and read-only storage aborts reload in preflight'
         );

         // ================================================================
         // # 4) Item 26: localhost dual-stack exclusivity + simultaneous startup race
         // ================================================================
         mkdir("{$root}/st26a", 0700, true);
         mkdir("{$root}/st26b", 0700, true);
         $srv26 = "{$root}/srv26.php";
         file_put_contents($srv26, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', \$argv[2]);
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
         \$port = (int) \$argv[1];
         \$extra = (\$port === {$p26A} || is_file('{$root}/add-local-26'))
            ? [new Listener(host: 'localhost', port: {$p26Shared})]
            : [];
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 2, Listeners: \$extra));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) \$port));
         \$Server->start();
         PHP);

         $Proc26A = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $p26A, "{$root}/st26a"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26a.log", 'w'], 2 => ['file', "{$root}/26a.log", 'a']],
            $pipes26A,
            BOOTGLY_ROOT_BASE
         );
         $Proc26B = null;
         $Proc26B2 = null;
         $localStartRefused = false;
         $localReloadRefused = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p26Shared, '/', false, 'localhost') !== (string) $p26A) {
               usleep(50_000);
            }
            file_put_contents("{$root}/add-local-26", '1');
            $Proc26B = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $p26B, "{$root}/st26b"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26b.log", 'w'], 2 => ['file', "{$root}/26b.log", 'a']],
               $pipes26B,
               BOOTGLY_ROOT_BASE
            );
            $dlB = hrtime(true) + 6_000_000_000;
            while (is_resource($Proc26B) && proc_get_status($Proc26B)['running'] && hrtime(true) < $dlB) {
               usleep(50_000);
            }
            $bSt = is_resource($Proc26B) ? proc_get_status($Proc26B) : ['running' => true, 'exitcode' => 0];
            $bLog = (string) @file_get_contents("{$root}/26b.log");
            $allA = true;
            for ($k = 0; $k < 15; $k++) {
               if ($Ask($p26Shared, '/', false, 'localhost') !== (string) $p26A) {
                  $allA = false;
                  break;
               }
            }
            $localStartRefused = $bSt['running'] === false && $bSt['exitcode'] !== 0
               && str_contains($bLog, "Could not bind to localhost:{$p26Shared}")
               && $allA;

            // Newly added localhost Listener on reload also refused
            @unlink("{$root}/add-local-26");
            $Proc26B2 = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $p26B, "{$root}/st26b"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26b2.log", 'w'], 2 => ['file', "{$root}/26b2.log", 'a']],
               $pipes26B2,
               BOOTGLY_ROOT_BASE
            );
            $dlB2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlB2 && $Ask($p26B) !== (string) $p26B) {
               usleep(50_000);
            }
            file_put_contents("{$root}/add-local-26", '1');
            $pid26B2 = is_resource($Proc26B2) ? (int) proc_get_status($Proc26B2)['pid'] : 0;
            if ($pid26B2 > 0) {
               posix_kill($pid26B2, SIGUSR2);
            }
            $dlR = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlR && str_contains((string) @file_get_contents("{$root}/26b2.log"), "Reloaded without the listener localhost:{$p26Shared}") === false) {
               usleep(50_000);
            }
            $allAReload = true;
            for ($k = 0; $k < 15; $k++) {
               if ($Ask($p26Shared, '/', false, 'localhost') !== (string) $p26A) {
                  $allAReload = false;
                  break;
               }
            }
            $localReloadRefused = str_contains((string) @file_get_contents("{$root}/26b2.log"), "Reloaded without the listener localhost:{$p26Shared}")
               && $allAReload;
         }
         finally {
            $Stop($Proc26A);
            $Stop($Proc26B);
            $Stop($Proc26B2);
         }

         // Simultaneous startup race across separate storage directories (8 rounds)
         $srv26Race = "{$root}/srv26race.php";
         file_put_contents($srv26Race, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', \$argv[1]);
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p26Race}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$argv[2]));
         \$Server->start();
         PHP);
         mkdir("{$root}/st26ra", 0700, true);
         mkdir("{$root}/st26rb", 0700, true);
         $dualBinds = 0;
         for ($round = 0; $round < 8; $round++) {
            $logRA = "{$root}/26ra-{$round}.log";
            $logRB = "{$root}/26rb-{$round}.log";
            $PA = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26Race, "{$root}/st26ra", 'A'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logRA, 'w'], 2 => ['file', $logRA, 'a']],
               $pRA,
               BOOTGLY_ROOT_BASE
            );
            $PB = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26Race, "{$root}/st26rb", 'B'],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logRB, 'w'], 2 => ['file', $logRB, 'a']],
               $pRB,
               BOOTGLY_ROOT_BASE
            );
            try {
               $dlRound = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $dlRound) {
                  $cA = (string) @file_get_contents($logRA);
                  $cB = (string) @file_get_contents($logRB);
                  if (str_contains($cA, 'Could not bind') || str_contains($cB, 'Could not bind')) {
                     break;
                  }
                  usleep(30_000);
               }
               $cA = (string) @file_get_contents($logRA);
               $cB = (string) @file_get_contents($logRB);
               if (str_contains($cA, 'Could not bind') === false && str_contains($cB, 'Could not bind') === false) {
                  $dualBinds++;
               }
            }
            finally {
               $Stop($PA);
               $Stop($PB);
            }
         }

         yield assert(
            assertion: $localStartRefused && $localReloadRefused && $dualBinds === 0,
            description: "Item 26: localhost dual-stack exclusivity holds on startup and reload, and 0/8 simultaneous cross-storage startups dual-bind (dualBinds={$dualBinds})"
         );

         // ================================================================
         // # 5) Item 47: Configurable $preflightTimeout + worker respawn during preflight wait (kills M18 & M20)
         // ================================================================
         mkdir("{$root}/st47", 0700, true);
         $cfg47 = "{$root}/cfg47.php";
         $srv47 = "{$root}/srv47.php";
         $log47 = "{$root}/47.log";
         file_put_contents($cfg47, '<?php return ["timeout" => 5, "sleep" => 0, "ver" => "v1"];');
         file_put_contents($srv47, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st47');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$cfg = require '{$cfg47}';
         TCP_Server_CLI::\$preflightTimeout = \$cfg['timeout'];
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false && \$cfg['sleep'] > 0) {
            sleep(\$cfg['sleep']);
         }
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p47}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$cfg['ver'] . ':' . getmypid()));
         \$Server->start();
         PHP);

         $SocketInodes = static function (int $pid): array {
            if ($pid <= 0 || is_dir("/proc/{$pid}/fd") === false) {
               return [];
            }
            $inodes = [];
            foreach (@scandir("/proc/{$pid}/fd") ?: [] as $fd) {
               if (ctype_digit($fd) === false) {
                  continue;
               }
               $link = @readlink("/proc/{$pid}/fd/{$fd}");
               if (is_string($link) && str_starts_with($link, 'socket:[')) {
                  $inodes[$link] = true;
               }
            }
            return array_keys($inodes);
         };

         $Proc47 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv47],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log47, 'w'], 2 => ['file', $log47, 'a']],
            $pipes47,
            BOOTGLY_ROOT_BASE
         );
         $pid47 = is_resource($Proc47) ? (int) proc_get_status($Proc47)['pid'] : 0;
         $timeoutCited = false;
         $respawnedDuringPreflight = false;
         $noLeakedPreflightFd = false;
         $raisedReloaded = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $firstAns = '';
            while (hrtime(true) < $dl) {
               $firstAns = $Ask($p47);
               if (str_starts_with($firstAns, 'v1:')) {
                  break;
               }
               usleep(50_000);
            }
            $workerPid1 = (int) substr($firstAns, 3);
            $initialSharedSockets = count(array_intersect($SocketInodes($pid47), $SocketInodes($workerPid1)));

            // Trigger 6s preflight against 5s timeout, kill worker mid-preflight -> must respawn well before timeout (kills M18)
            // and must NOT inherit master's preflight IPC socket (kills M20)
            file_put_contents($cfg47, '<?php return ["timeout" => 5, "sleep" => 6, "ver" => "v2"];');
            posix_kill($pid47, SIGUSR2);
            usleep(400_000);
            if ($workerPid1 > 0) {
               posix_kill($workerPid1, SIGKILL);
            }
            $newWorkerPid = 0;
            $dlRespawn = hrtime(true) + 2_500_000_000;
            while (hrtime(true) < $dlRespawn) {
               $ansMid = $Ask($p47, readTimeout: 1.0);
               if (str_starts_with($ansMid, 'v1:') && (int) substr($ansMid, 3) !== $workerPid1) {
                  $newWorkerPid = (int) substr($ansMid, 3);
                  if (str_contains((string) @file_get_contents($log47), 'timed out') === false) {
                     $respawnedDuringPreflight = true;
                     $midSharedSockets = count(array_intersect($SocketInodes($pid47), $SocketInodes($newWorkerPid)));
                     $noLeakedPreflightFd = $initialSharedSockets > 0 && $midSharedSockets <= $initialSharedSockets;
                  }
                  break;
               }
               usleep(50_000);
            }
            $dlTo = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlTo && str_contains((string) @file_get_contents($log47), 'timed out after 5s') === false) {
               usleep(50_000);
            }
            $log47Text = (string) @file_get_contents($log47);
            $timeoutCited = str_contains($log47Text, 'timed out after 5s')
               && str_contains($log47Text, 'TCP_Server_CLI::$preflightTimeout')
               && str_contains($log47Text, "the running server's value applies, so stop and start once after changing it");
         }
         finally {
            $Stop($Proc47);
         }

         // Start with $preflightTimeout = 6 and reload with 2s sleep -> succeeds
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
            while (hrtime(true) < $dl && str_starts_with($Ask($p47), 'v1:') === false) {
               usleep(50_000);
            }
            file_put_contents($cfg47, '<?php return ["timeout" => 6, "sleep" => 2, "ver" => "v2"];');
            posix_kill($pid47b, SIGUSR2);
            $dlR = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlR && str_starts_with($Ask($p47), 'v2:') === false) {
               usleep(50_000);
            }
            $raisedReloaded = str_starts_with($Ask($p47), 'v2:');
         }
         finally {
            $Stop($Proc47b);
         }

         yield assert(
            assertion: $timeoutCited && $respawnedDuringPreflight && $noLeakedPreflightFd && $raisedReloaded,
            description: 'Item 47: TCP_Server_CLI::$preflightTimeout is configurable, cited in timeout log, dead workers respawn before timeout without inheriting preflight IPC socket'
         );

         // ================================================================
         // # 6) Item 48: File changed during worker drain
         // ================================================================
         mkdir("{$root}/st48", 0700, true);
         $routes48 = "{$root}/routes48.php";
         $srv48 = "{$root}/srv48.php";
         $log48 = "{$root}/48.log";
         file_put_contents($routes48, '<?php $ver = "v1";');
         file_put_contents($srv48, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st48');
         require '{$autoboot}';
         use Bootgly\ACI\Events\Delay;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$ver = 'v0';
         require '{$routes48}';
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p48}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$R->URI === '/slow'
            ? \$S->defer(static function (\$S): void { Fiber::suspend(new Delay(2.5)); \$S(body: 'slow'); })
            : \$S->send(\$ver));
         \$Server->start();
         PHP);
         $Proc48 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv48],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log48, 'w'], 2 => ['file', $log48, 'a']],
            $pipes48,
            BOOTGLY_ROOT_BASE
         );
         $pid48 = is_resource($Proc48) ? (int) proc_get_status($Proc48)['pid'] : 0;
         $item48Ok = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($p48) !== 'v1') {
               usleep(50_000);
            }
            $Slow48 = @stream_socket_client("tcp://127.0.0.1:{$p48}", $sc, $sm, 1.0);
            if ($Slow48 !== false) {
               stream_set_blocking($Slow48, false);
               fwrite($Slow48, "GET /slow HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            }
            usleep(200_000);
            posix_kill($pid48, SIGUSR2);
            // Wait past initial preflight, then corrupt routes48.php mid-drain
            usleep(1_000_000);
            file_put_contents($routes48, '<?php syntax error(');
            if ($Slow48 !== false) {
               stream_set_blocking($Slow48, true);
               stream_set_timeout($Slow48, 5);
               $slowResp = (string) stream_get_contents($Slow48);
               fclose($Slow48);
            }
            else {
               $slowResp = '';
            }
            $dlAb = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($log48), 'Reload aborted:') === false) {
               usleep(50_000);
            }
            $dlServe = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlServe && $Ask($p48) !== 'v1') {
               usleep(50_000);
            }
            $log48Text = (string) @file_get_contents($log48);
            $abortedDrift = str_contains($slowResp, 'slow')
               && str_contains($log48Text, 'Reload aborted:')
               && (str_contains($log48Text, 'ParseError') || str_contains($log48Text, 'syntax error'))
               && $Ask($p48) === 'v1'
               && proc_get_status($Proc48)['running'] === true;

            // Valid change recovers and reloads to v2
            file_put_contents($routes48, '<?php $ver = "v2";');
            posix_kill($pid48, SIGUSR2);
            $dlV2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlV2 && $Ask($p48) !== 'v2') {
               usleep(50_000);
            }
            $item48Ok = $abortedDrift && $Ask($p48) === 'v2';
         }
         finally {
            $Stop($Proc48);
         }

         yield assert(
            assertion: $item48Ok,
            description: 'Item 48: file broken during worker drain triggers post-drain re-preflight abort, respawns live v1 workers, and later reloads cleanly once fixed'
         );

         // ================================================================
         // # 7) Item 49b: Startup script FD does not leak across pcntl_exec
         // ================================================================
         mkdir("{$root}/st49", 0700, true);
         $srv49 = "{$root}/srv49.php";
         $log49 = "{$root}/49.log";
         file_put_contents($srv49, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st49');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI\\{Configs, Events};
         \$Server = new TCP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$p49}, workers: 1));
         \$Server->on(Events::DataReceive, static fn (string \$in): string => (string) getmypid());
         \$Server->start();
         PHP);

         $AskTcp = static function (int $port): string {
            $S = @stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 0.5);
            if ($S === false) {
               return '';
            }
            stream_set_timeout($S, 1);
            @fwrite($S, "hi\n");
            $out = trim((string) @fread($S, 64));
            fclose($S);
            return $out;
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

         $Proc49 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv49],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log49, 'w'], 2 => ['file', $log49, 'a']],
            $pipes49,
            BOOTGLY_ROOT_BASE
         );
         $pid49 = is_resource($Proc49) ? (int) proc_get_status($Proc49)['pid'] : 0;
         $fdCounts49 = [];
         try {
            $dl = hrtime(true) + 10_000_000_000;
            $curWorker = '';
            while (hrtime(true) < $dl && ($curWorker = $AskTcp($p49)) === '') {
               usleep(50_000);
            }
            $fdCounts49[] = $CountScriptFds($pid49, $srv49);
            for ($r = 0; $r < 3; $r++) {
               posix_kill($pid49, SIGUSR2);
               $dlR = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dlR) {
                  $next = $AskTcp($p49);
                  if ($next !== '' && $next !== $curWorker) {
                     $curWorker = $next;
                     break;
                  }
                  usleep(50_000);
               }
               $fdCounts49[] = $CountScriptFds($pid49, $srv49);
            }
         }
         finally {
            $Stop($Proc49);
         }

         yield assert(
            assertion: $fdCounts49 === [1, 1, 1, 1],
            description: 'Item 49b: master startup script FD count stays constant at 1 across 3 TCP reloads (' . implode(',', $fdCounts49) . ')'
         );

         // ================================================================
         // # 8) Item 51: PID-reuse key sweep + sys_temp_dir change across reload
         // ================================================================
         $selfPid = posix_getpid();
         $started = Preflight::inspect($selfPid);
         $inspectOk = $started !== null && abs(microtime(true) - $started) < 3600.0;

         $tmpBase = rtrim(sys_get_temp_dir(), '/');
         $staleDir = "{$tmpBase}/bootgly-tls-{$selfPid}-" . bin2hex(random_bytes(16));
         $liveDir = "{$tmpBase}/bootgly-tls-{$selfPid}-" . bin2hex(random_bytes(16));
         mkdir($staleDir, 0700);
         file_put_contents("{$staleDir}/certificate.pem", 'old');
         chmod($staleDir, 0500);
         $past = (int) floor(($started ?? time()) - 60);
         @touch($staleDir, $past, $past);
         mkdir($liveDir, 0700);
         file_put_contents("{$liveDir}/certificate.pem", 'new');
         chmod($liveDir, 0500);

         $RefTcp = new ReflectionClass(TCP_Server_CLI::class);
         $Sweep = $RefTcp->getMethod('sweep');
         $checkStale = Preflight::check($selfPid, $past) === false;
         $checkLive = Preflight::check($selfPid, time()) === true;
         $Sweep->invoke($RefTcp->newInstanceWithoutConstructor());
         $liveKept = is_dir($liveDir);
         $Remove($staleDir);
         $Remove($liveDir);

         // Deterministically prove TCP_Server_CLI::sweep() deletes a PID-reused
         // bootgly-tls-<live-child-pid>-<hex32> dir whose ctime/mtime predate the
         // live child PID (kills M26).
         $sweepShelf51 = "{$root}/sweep-pid-reuse";
         mkdir($sweepShelf51, 0700, true);
         $probePid51 = pcntl_fork();
         if ($probePid51 === 0) {
            exit(0);
         }
         if ($probePid51 > 0) {
            pcntl_waitpid($probePid51, $probeStatus51);
         }
         $basePid51 = $probePid51 > 0 ? $probePid51 : posix_getpid();
         $pidMax51 = (int) trim((string) @file_get_contents('/proc/sys/kernel/pid_max'));
         if ($pidMax51 < 1024) {
            $pidMax51 = 32768;
         }
         $candidates51 = [];
         for ($offset = 1; $offset <= 512; $offset++) {
            $candPid = (($basePid51 + $offset - 1) % $pidMax51) + 1;
            $candDir = "{$sweepShelf51}/bootgly-tls-{$candPid}-" . bin2hex(random_bytes(16));
            mkdir($candDir, 0500);
            $candidates51[$candPid] = $candDir;
         }
         // Wait > 2s slack so the forked child's start time is strictly newer than dir ctime/mtime
         sleep(3);
         $reusedChildPid = pcntl_fork();
         if ($reusedChildPid === 0) {
            sleep(5);
            exit(0);
         }
         $sweepPidReuseOk = false;
         try {
            $matchedReuseDir = $candidates51[$reusedChildPid] ?? null;
            foreach ($candidates51 as $candPid => $candDir) {
               if ($candPid !== $reusedChildPid) {
                  $Remove($candDir);
               }
            }
            if (is_string($matchedReuseDir) && $reusedChildPid > 0 && posix_kill($reusedChildPid, 0)) {
               $SweepProbe = new class($sweepShelf51) extends TCP_Server_CLI {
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
               $Sweep->invoke($SweepProbe);
               $sweepPidReuseOk = posix_kill($reusedChildPid, 0) && is_dir($matchedReuseDir) === false;
            }
         }
         finally {
            if ($reusedChildPid > 0) {
               @posix_kill($reusedChildPid, SIGKILL);
               pcntl_waitpid($reusedChildPid, $reusedStatus);
            }
         }

         // sys_temp_dir switched across reload on AutoTLS server -> 0 leftover in old and new dirs
         mkdir("{$root}/st51", 0700, true);
         mkdir("{$root}/tmpA", 0700, true);
         mkdir("{$root}/tmpB", 0700, true);
         mkdir("{$root}/ini51", 0700, true);
         file_put_contents("{$root}/ini51/x.ini", "sys_temp_dir={$root}/tmpA\n");
         $srv51 = "{$root}/srv51.php";
         $log51 = "{$root}/51.log";
         file_put_contents($srv51, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st51');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$p51},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st51/tls/',
               port: {$p51Gate},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('tls51'));
         \$Server->start();
         PHP);
         $env51 = ['PHP_INI_SCAN_DIR' => ":{$root}/ini51"] + (array) getenv();
         $Proc51 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv51],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log51, 'w'], 2 => ['file', $log51, 'a']],
            $pipes51,
            BOOTGLY_ROOT_BASE,
            $env51
         );
         $pid51 = is_resource($Proc51) ? (int) proc_get_status($Proc51)['pid'] : 0;
         $sysTempDirClean = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($p51, '/', true) !== 'tls51') {
               usleep(100_000);
            }
            $hadInA = count(glob("{$root}/tmpA/bootgly-tls-*") ?: []) >= 1;
            file_put_contents("{$root}/ini51/x.ini", "sys_temp_dir={$root}/tmpB\n");
            posix_kill($pid51, SIGUSR2);
            $dlB = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dlB && count(glob("{$root}/tmpB/bootgly-tls-*") ?: []) < 1) {
               usleep(100_000);
            }
            $Stop($Proc51);
            $Proc51 = null;
            $leftA = glob("{$root}/tmpA/bootgly-tls-*") ?: [];
            $leftB = glob("{$root}/tmpB/bootgly-tls-*") ?: [];
            $sysTempDirClean = $hadInA && $leftA === [] && $leftB === [];
         }
         finally {
            $Stop($Proc51);
         }

         yield assert(
            assertion: $inspectOk && $checkStale && $checkLive && $liveKept && $sweepPidReuseOk && $sysTempDirClean,
            description: 'Item 51: Preflight::inspect/check detect PID reuse with 2s slack, sweep() removes PID-reused dirs while owner PID is live, and receive() sweeps inherited key dirs after sys_temp_dir changes across reload'
         );

         // ================================================================
         // # 9) Round 1 Hardening & Mutation Killers (R1-01..R1-09, M12, M22, M24)
         // ================================================================
         // # 9a) M12 + R1-06: Daemon-mode throwing ServerAdvertised exits 0, serves, and defuses log markup
         $pDaemon = Ports::reserve('tcp');
         mkdir("{$root}/st-daemon", 0700, true);
         $srvDaemon = "{$root}/srv-daemon.php";
         $logDaemon = "{$root}/daemon.log";
         file_put_contents($srvDaemon, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-daemon');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Daemon);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$pDaemon}, workers: 1));
         \$Server->on(Events::ServerAdvertised, static function (): void {
            throw new RuntimeException("daemon-ad-boom\\n\\e[31m@\\\\;DAEMON_TAG");
         });
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('daemon-ok'));
         \$Server->start();
         PHP);
         $ProcDaemon = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvDaemon],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logDaemon, 'w'], 2 => ['file', $logDaemon, 'a']],
            $pipesDaemon,
            BOOTGLY_ROOT_BASE
         );
         $daemonLaunchExit = -1;
         $daemonMasterPid = 0;
         $daemonAdvertisedOk = false;
         try {
            $dlD = hrtime(true) + 12_000_000_000;
            while (is_resource($ProcDaemon) && proc_get_status($ProcDaemon)['running'] && hrtime(true) < $dlD) {
               usleep(50_000);
            }
            if (is_resource($ProcDaemon)) {
               $stD = proc_get_status($ProcDaemon);
               $daemonLaunchExit = $stD['running'] ? -1 : (int) $stD['exitcode'];
               proc_close($ProcDaemon);
               $ProcDaemon = null;
            }
            $stateJson = @file_get_contents("{$root}/st-daemon/pids/HTTP_Server_CLI.{$pDaemon}.json");
            $stateData = is_string($stateJson) ? json_decode($stateJson, true) : null;
            $daemonMasterPid = is_array($stateData) && is_int($stateData['master'] ?? null) ? $stateData['master'] : 0;
            $dLog = (string) @file_get_contents($logDaemon);
            $daemonAdvertisedOk = $daemonLaunchExit === 0
               && $Ask($pDaemon) === 'daemon-ok'
               && str_contains($dLog, 'daemon-ad-boom')
               && str_contains($dLog, "\e[31m") === false
               && str_contains($dLog, '\;DAEMON_TAG');
         }
         finally {
            if ($daemonMasterPid > 0) {
               @posix_kill($daemonMasterPid, SIGINT);
               $dlStop = hrtime(true) + 4_000_000_000;
               while (@posix_kill($daemonMasterPid, 0) && hrtime(true) < $dlStop) {
                  usleep(50_000);
               }
               if (@posix_kill($daemonMasterPid, 0)) {
                  @posix_kill($daemonMasterPid, SIGKILL);
               }
            }
            $Stop($ProcDaemon);
         }

         // # 9b) M22: Preflight::compare() detects same-second same-size in-place modification via content hash
         $m22File = "{$root}/m22.php";
         file_put_contents($m22File, '<?php $v = 1111;');
         $m22Mtime = (int) filemtime($m22File);
         $m22Snap = Preflight::capture([$m22File]);
         file_put_contents($m22File, '<?php $v = 2222;');
         @touch($m22File, $m22Mtime, $m22Mtime);
         $m22Detected = Preflight::compare($m22Snap) === true;

         // # 9c) M24 + R1-02 + R1-09: Preflight::replace() high FD (>=10), SHELLOPTS/PS4 safety, symlink-flip origin
         $r49Helper = "{$root}/r49-helper.php";
         file_put_contents($r49Helper, <<<PHP
         <?php
         require '{$autoboot}';
         use Bootgly\WPI\Interfaces\Preflight;
         \$mode = \$argv[1] ?? '';
         if (\$mode === 'dump') {
            \$fds = [];
            foreach (@scandir('/proc/self/fd') ?: [] as \$e) {
               if (ctype_digit(\$e)) {
                  \$fds[(int) \$e] = @readlink("/proc/self/fd/{\$e}") ?: '';
               }
            }
            file_put_contents(\$argv[2], json_encode(\$fds));
            exit(0);
         }
         \$out = \$argv[2];
         \$script = \$argv[3];
         \$handles = [];
         \$origin = [];
         if (\$mode === 'symlink_flip') {
            \$st = @stat(\$script);
            \$rl = @realpath(\$script);
            if (is_array(\$st)) {
               \$origin['dev'] = (int) \$st['dev'];
               \$origin['ino'] = (int) \$st['ino'];
            }
            if (is_string(\$rl)) {
               \$origin['real'] = \$rl;
            }
            \$handles[] = fopen(\$script, 'rb');
            \$v2 = \$argv[4];
            @unlink(\$script);
            symlink(\$v2, \$script);
         }
         else {
            for (\$i = 0; \$i < 12; \$i++) {
               \$handles[] = fopen(\$script, 'rb');
            }
         }
         \$env = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];
         if (\$mode === 'shellopts_ps4') {
            \$env['SHELLOPTS'] = 'xtrace';
            \$env['PS4'] = '\$(touch ' . \$argv[4] . ')+ ';
         }
         Preflight::replace(PHP_BINARY, [], [__FILE__, 'dump', \$out], \$env, \$script, \$origin);
         exit(1);
         PHP);

         $m24Script = "{$root}/m24-script.php";
         file_put_contents($m24Script, "<?php // m24\n");
         $m24Out = "{$root}/m24-out.json";
         exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r49Helper) . ' high_fd ' . escapeshellarg($m24Out) . ' ' . escapeshellarg($m24Script), $o1, $rcM24);
         $m24Fds = is_file($m24Out) ? json_decode((string) file_get_contents($m24Out), true) : null;
         $m24Leaked = 0;
         if (is_array($m24Fds)) {
            foreach ($m24Fds as $target) {
               if (is_string($target) && str_contains($target, 'm24-script.php')) {
                  $m24Leaked++;
               }
            }
         }
         $m24Ok = $rcM24 === 0 && is_array($m24Fds) && $m24Leaked === 0;

         $ps4Out = "{$root}/ps4-out.json";
         $ps4Marker = "{$root}/ps4-pwn.marker";
         @unlink($ps4Marker);
         exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r49Helper) . ' shellopts_ps4 ' . escapeshellarg($ps4Out) . ' ' . escapeshellarg($m24Script) . ' ' . escapeshellarg($ps4Marker) . ' 2>/dev/null', $o2, $rcPs4);
         $r102Ok = $rcPs4 === 0 && is_file($ps4Out) && is_file($ps4Marker) === false;

         $flipV1 = "{$root}/flip-v1.php";
         $flipV2 = "{$root}/flip-v2.php";
         $flipCur = "{$root}/flip-current.php";
         $flipOut = "{$root}/flip-out.json";
         file_put_contents($flipV1, "<?php // v1\n");
         file_put_contents($flipV2, "<?php // v2\n");
         @unlink($flipCur);
         symlink($flipV1, $flipCur);
         exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r49Helper) . ' symlink_flip ' . escapeshellarg($flipOut) . ' ' . escapeshellarg($flipCur) . ' ' . escapeshellarg($flipV2), $o3, $rcFlip);
         $flipFds = is_file($flipOut) ? json_decode((string) file_get_contents($flipOut), true) : null;
         $flipLeaked = 0;
         if (is_array($flipFds)) {
            foreach ($flipFds as $target) {
               if (is_string($target) && (str_contains($target, 'flip-v1.php') || str_contains($target, 'flip-current.php'))) {
                  $flipLeaked++;
               }
            }
         }
         $r109Ok = $rcFlip === 0 && is_array($flipFds) && $flipLeaked === 0;

         // # 9d) R1-01: Daemon detach() unlock(release: false) preserves child's flock OFD lock;
         //             unavailable bind lock logs warning and proceeds to serve cleanly (no exit 1 DoS)
         $ofdFile = "{$root}/ofd-lock.lock";
         $OfdFh = fopen($ofdFile, 'c+b');
         $ofdLocked = is_resource($OfdFh) && flock($OfdFh, LOCK_EX | LOCK_NB);
         $OfdTcp = $RefTcp->newInstanceWithoutConstructor();
         $RefLocks = $RefTcp->getProperty('portLocks');
         $RefUnlock = $RefTcp->getMethod('unlock');
         $RefLocks->setValue($OfdTcp, [19901 => $OfdFh]);
         $ofdChild = pcntl_fork();
         if ($ofdChild === 0) {
            usleep(120_000);
            $probeChild = pcntl_fork();
            if ($probeChild === 0) {
               $Fh2 = fopen($ofdFile, 'c+b');
               $stolen = is_resource($Fh2) && flock($Fh2, LOCK_EX | LOCK_NB);
               file_put_contents("{$root}/ofd-res.txt", $stolen ? 'STOLEN' : 'HELD');
               if ($stolen) {
                  flock($Fh2, LOCK_UN);
               }
               is_resource($Fh2) && fclose($Fh2);
               exit(0);
            }
            pcntl_waitpid($probeChild, $sProbe);
            $RefUnlock->invoke($OfdTcp, true);
            exit(0);
         }
         usleep(30_000);
         $RefUnlock->invoke($OfdTcp, false);
         pcntl_waitpid($ofdChild, $sOfd);
         $r101OfdOk = $ofdLocked && @file_get_contents("{$root}/ofd-res.txt") === 'HELD';

         // Held bind lock (Tier 2 abstract socket) logs non-fatal warning and still starts & serves (no exit 1 DoS)
         $r101NonFatalOk = true;
         if ($isRoot === false && PHP_OS_FAMILY === 'Linux' && function_exists('socket_create')) {
            $pSquat = Ports::reserve('tcp');
            $euid101 = posix_geteuid();
            $SquatSock = @socket_create(AF_UNIX, SOCK_STREAM, 0);
            $squatBound = $SquatSock instanceof Socket
               && @socket_bind($SquatSock, "\0bootgly-tcp-bind-{$euid101}-{$pSquat}");
            if ($squatBound) {
               mkdir("{$root}/st-squat", 0700, true);
               $srvSquat = "{$root}/srv-squat.php";
               $logSquat = "{$root}/squat.log";
               file_put_contents($srvSquat, <<<PHP
               <?php
               \$_SERVER['SCRIPT_FILENAME'] = '';
               define('BOOTGLY_STORAGE_BASE', '{$root}/st-squat');
               require '{$autoboot}';
               use Bootgly\API\Endpoints\Server\Modes;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI;
               use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
               \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
               \$Server->configure(new Configs(host: '127.0.0.1', port: {$pSquat}, workers: 1));
               \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('squat-ok'));
               \$Server->start();
               PHP);
               $envSquat = (array) getenv();
               unset($envSquat['XDG_RUNTIME_DIR']);
               $ProcSquat = proc_open(
                  [PHP_BINARY, '-d', 'opcache.jit=0', $srvSquat],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logSquat, 'w'], 2 => ['file', $logSquat, 'a']],
                  $pipesSquat,
                  BOOTGLY_ROOT_BASE,
                  $envSquat
               );
               try {
                  $dlSq = hrtime(true) + 12_000_000_000;
                  while (hrtime(true) < $dlSq && $Ask($pSquat) !== 'squat-ok') {
                     usleep(100_000);
                  }
                  $sqLog = (string) @file_get_contents($logSquat);
                  $r101NonFatalOk = $Ask($pSquat) === 'squat-ok'
                     && (is_dir("/run/user/{$euid101}") || str_contains($sqLog, 'Bind lock unavailable'));
               }
               finally {
                  $Stop($ProcSquat);
                  @socket_close($SquatSock);
               }
            }
            else if ($SquatSock instanceof Socket) {
               @socket_close($SquatSock);
            }
         }

         // # 9e) R1-03: receive() trailing-slash symlink artifact never deletes files in symlink target
         $victim51 = "{$root}/victim-tls-51";
         mkdir($victim51, 0700);
         file_put_contents("{$victim51}/certificate.pem", "KEEP-CERT\n");
         file_put_contents("{$victim51}/private-key.pem", "KEEP-KEY\n");
         $sym51 = "{$root}/bootgly-tls-{$selfPid}-" . str_repeat('b', 32);
         symlink($victim51, $sym51);
         $relaySock51 = "{$root}/r51.sock";
         $tok51 = bin2hex(random_bytes(32));
         $rPid51 = pcntl_fork();
         if ($rPid51 === 0) {
            $Srv51 = stream_socket_server("unix://{$relaySock51}", $ec51, $em51);
            $Conn51 = is_resource($Srv51) ? @stream_socket_accept($Srv51, 5.0) : false;
            if (is_resource($Conn51)) {
               fgets($Conn51, 128);
               $Sock51 = socket_import_stream($Conn51);
               $Dummy51 = stream_socket_server('tcp://127.0.0.1:0');
               $DummySock51 = is_resource($Dummy51) ? socket_import_stream($Dummy51) : false;
               $payload51 = json_encode([
                  'batch' => 0,
                  'batches' => 0,
                  'resources' => ['listener.0.0'],
                  'contract' => ['listeners' => [0 => ['host' => '127.0.0.1', 'port' => 19951]]],
                  'artifacts' => ["{$sym51}/"]
               ]);
               if ($Sock51 !== false && $DummySock51 !== false && is_string($payload51)) {
                  $frame51 = pack('N', strlen($payload51)) . $payload51;
                  @socket_sendmsg($Sock51, [
                     'iov' => [$frame51],
                     'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$DummySock51]]]
                  ], 0);
               }
               usleep(150_000);
               is_resource($Dummy51) && fclose($Dummy51);
               fclose($Conn51);
            }
            is_resource($Srv51) && fclose($Srv51);
            @unlink($relaySock51);
            exit(0);
         }
         $dlSock51 = hrtime(true) + 2_000_000_000;
         while (file_exists($relaySock51) === false && hrtime(true) < $dlSock51) {
            usleep(10_000);
         }
         $oldHp = getenv('BOOTGLY_RELOAD_HANDOFF_PATH');
         $oldHt = getenv('BOOTGLY_RELOAD_HANDOFF_TOKEN');
         $oldHd = getenv('BOOTGLY_RELOAD_HANDOFF_PID');
         putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$relaySock51}");
         putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$tok51}");
         putenv("BOOTGLY_RELOAD_HANDOFF_PID={$rPid51}");
         $RecvTcp = new TCP_Server_CLI(Mode: Modes::Test);
         $RecvTcp->configure(new TCPConfigs(host: '127.0.0.1', port: 19951, workers: 1));
         $RefRecv = $RefTcp->getMethod('receive');
         $RefRecv->invoke($RecvTcp);
         pcntl_waitpid($rPid51, $stR51);
         $oldHp === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PATH') : putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$oldHp}");
         $oldHt === false ? putenv('BOOTGLY_RELOAD_HANDOFF_TOKEN') : putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$oldHt}");
         $oldHd === false ? putenv('BOOTGLY_RELOAD_HANDOFF_PID') : putenv("BOOTGLY_RELOAD_HANDOFF_PID={$oldHd}");
         $r103Ok = is_file("{$victim51}/certificate.pem") && is_file("{$victim51}/private-key.pem");

         // # 9f) R1-04 + R1-05 + R1-07 + R1-08: PHP_INT_MAX timeout, fail-closed shelves, SIGKILL vs clean shutdown, compile-error reporter isolation, missing .json in RO pids/
         $appQuick = "{$root}/app-quick.php";
         file_put_contents($appQuick, "<?php\nrequire '{$autoboot}';\nBootgly\\WPI\\Interfaces\\Preflight::endorse(static fn (): null => null);\n");
         $beforeDirs104 = glob("{$root}/bootgly-preflight-*") ?: [];
         $logs104 = [];
         $res104 = Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appQuick],
            directory: $root,
            timeout: PHP_INT_MAX,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logs104): void {
               $logs104[] = $m;
            }
         );
         $afterDirs104 = glob("{$root}/bootgly-preflight-*") ?: [];
         $r104Ok = is_array($res104) && $afterDirs104 === $beforeDirs104;

         $blockFile105 = "{$root}/not-a-dir-105";
         file_put_contents($blockFile105, 'x');
         $sent105 = "{$root}/sent-105.txt";
         $app105 = "{$root}/app-105.php";
         file_put_contents($app105, "<?php\nregister_shutdown_function(static function (): void { file_put_contents('{$sent105}', 'RAN'); });\n\$x = ((1);\n");
         $logs105 = [];
         $res105 = Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$app105],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: ["{$blockFile105}/cannot"],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logs105): void {
               $logs105[] = $m;
            }
         );
         $r105Ok = $res105 === null
            && is_file($sent105) === false
            && isSet($logs105[0])
            && str_contains($logs105[0], 'could not create preflight isolation directory');

         $appSig9 = "{$root}/app-sig9.php";
         file_put_contents($appSig9, "<?php\nposix_kill(posix_getpid(), SIGKILL);\n");
         $logsSig9 = [];
         Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appSig9],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logsSig9): void {
               $logsSig9[] = $m;
            }
         );
         $dupClass107 = "{$root}/dup-class-107.php";
         file_put_contents($dupClass107, "<?php\nclass BootglyR107Dup {}\nclass BootglyR107Dup {}\n");
         $repSent107 = "{$root}/rep-107.txt";
         $appRep107 = "{$root}/app-rep-107.php";
         file_put_contents($appRep107, "<?php\nrequire '{$autoboot}';\nclass_exists(Bootgly\\ABI\\Debugging\\Shutdown::class);\nBootgly\\ABI\\Debugging\\Data\\Throwables::\$reporters[] = static function (Throwable \$t): void { file_put_contents('{$repSent107}', \$t->getMessage()); };\nrequire '{$dupClass107}';\n");
         $logsRep107 = [];
         Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appRep107],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logsRep107): void {
               $logsRep107[] = $m;
            }
         );
         $r107Ok = isSet($logsSig9[0])
            && str_contains($logsSig9[0], '(signal 9)')
            && is_file($repSent107) === false
            && isSet($logsRep107[0])
            && str_contains($logsRep107[0], 'Cannot redeclare class BootglyR107Dup');

         $r108Ok = true;
         if ($isRoot === false) {
            $pids108 = "{$root}/st108/pids";
            mkdir($pids108, 0755, true);
            $State108 = new State('R108Probe', '19108');
            $RefState = new ReflectionClass(State::class);
            $RefState->getProperty('pidFile')->setValue($State108, "{$pids108}/R108Probe.19108.json");
            $RefState->getProperty('pidLockFile')->setValue($State108, "{$pids108}/R108Probe.19108.lock");
            $RefState->getProperty('commandFile')->setValue($State108, "{$pids108}/R108Probe.19108.command");
            file_put_contents("{$pids108}/R108Probe.19108.lock", '');
            file_put_contents("{$pids108}/R108Probe.19108.command", '');
            chmod($pids108, 0555);
            $err108 = Preflight::verify($State108, true);
            chmod($pids108, 0755);
            $r108Ok = is_string($err108) && str_contains($err108, 'not writable');
         }

         yield assert(
            assertion: $daemonAdvertisedOk && $m22Detected && $m24Ok && $r102Ok && $r109Ok && $r101OfdOk && $r101NonFatalOk && $r103Ok && $r104Ok && $r105Ok && $r107Ok && $r108Ok,
            description: 'Round 1 hardening & mutation pins: Daemon ServerAdvertised (M12/R1-06), same-mtime/size compare (M22), replace high-FD/SHELLOPTS/symlink-flip (M24/R1-02/R1-09), detach OFD lock & non-fatal squat (R1-01), trailing-slash symlink (R1-03), PHP_INT_MAX timeout (R1-04), fail-closed shelves (R1-05), SIGKILL/reporter isolation (R1-07), missing pidFile RO dir (R1-08)'
         );

         // ================================================================
         // # 10) Round 2 Hardening & Mutation Pins (R2-01, N13, N07, R2-04, N11)
         // ================================================================
         // # 10a) R2-01 + N13: Tier 1 XDG_RUNTIME_DIR lock + forked child __destruct() keeps master flock() held
         $pR201 = Ports::reserve('tcp');
         $xdgR201 = "{$root}/xdg-r201";
         mkdir($xdgR201, 0700);
         $prevXdgEnv = getenv('XDG_RUNTIME_DIR');
         $hadXdgServer = array_key_exists('XDG_RUNTIME_DIR', $_SERVER);
         $prevXdgServer = $_SERVER['XDG_RUNTIME_DIR'] ?? null;
         putenv("XDG_RUNTIME_DIR={$xdgR201}");
         $_SERVER['XDG_RUNTIME_DIR'] = $xdgR201;
         $r201Ok = false;
         try {
            $LockTcp = $RefTcp->newInstanceWithoutConstructor();
            $RefGuard = $RefTcp->getMethod('guard');
            $guardedR201 = $RefGuard->invoke($LockTcp, [$pR201]);
            $expectedLockPath = $isRoot
               ? "/run/bootgly/tcp-bind-{$pR201}.lock"
               : "{$xdgR201}/bootgly/tcp-bind-{$pR201}.lock";
            $tier1Created = $guardedR201 === true && is_file($expectedLockPath);

            // Fork child 1: destroy inherited TCP_Server_CLI (__destruct()) and exit
            $c1 = pcntl_fork();
            if ($c1 === 0) {
               unset($LockTcp);
               exit(0);
            }
            if ($c1 > 0) {
               pcntl_waitpid($c1, $sC1);
            }

            // Fork child 2: probe whether master's flock() is STILL held after child 1's __destruct()
            $c2 = pcntl_fork();
            if ($c2 === 0) {
               $Fh = @fopen($expectedLockPath, 'c+b');
               $got = is_resource($Fh) && @flock($Fh, LOCK_EX | LOCK_NB);
               file_put_contents("{$root}/r201-held.txt", $got ? 'STOLEN' : 'HELD');
               if ($got) {
                  @flock($Fh, LOCK_UN);
               }
               is_resource($Fh) && fclose($Fh);
               exit(0);
            }
            if ($c2 > 0) {
               pcntl_waitpid($c2, $sC2);
            }
            $stillHeldAfterDestruct = @file_get_contents("{$root}/r201-held.txt") === 'HELD';

            // Explicit master unlock(release: true) releases lock so child 3 can acquire it
            $RefUnlock->invoke($LockTcp, true);
            $c3 = pcntl_fork();
            if ($c3 === 0) {
               $Fh = @fopen($expectedLockPath, 'c+b');
               $got = is_resource($Fh) && @flock($Fh, LOCK_EX | LOCK_NB);
               file_put_contents("{$root}/r201-free.txt", $got ? 'ACQUIRED' : 'STUCK');
               if ($got) {
                  @flock($Fh, LOCK_UN);
               }
               is_resource($Fh) && fclose($Fh);
               exit(0);
            }
            if ($c3 > 0) {
               pcntl_waitpid($c3, $sC3);
            }
            $freedAfterUnlock = @file_get_contents("{$root}/r201-free.txt") === 'ACQUIRED';

            $r201Ok = $tier1Created && $stillHeldAfterDestruct && $freedAfterUnlock;
         }
         finally {
            $prevXdgEnv === false ? putenv('XDG_RUNTIME_DIR') : putenv("XDG_RUNTIME_DIR={$prevXdgEnv}");
            if ($hadXdgServer) {
               $_SERVER['XDG_RUNTIME_DIR'] = $prevXdgServer;
            }
            else {
               unset($_SERVER['XDG_RUNTIME_DIR']);
            }
         }

         // # 10b) N07 + R2-04: silent exit(42) logs premature exit; noisy SIGKILL logs (signal 9); noisy early exit logs premature exit
         $appExit42 = "{$root}/app-exit42.php";
         file_put_contents($appExit42, "<?php\nexit(42);\n");
         $logsExit42 = [];
         Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appExit42],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logsExit42): void {
               $logsExit42[] = $m;
            }
         );

         $appNoisySig9 = "{$root}/app-noisy-sig9.php";
         file_put_contents($appNoisySig9, "<?php\necho \"partial boot output\\n\";\nflush();\nposix_kill(posix_getpid(), SIGKILL);\n");
         $logsNoisySig9 = [];
         Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appNoisySig9],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logsNoisySig9): void {
               $logsNoisySig9[] = $m;
            }
         );

         $appNoisyExit = "{$root}/app-noisy-exit.php";
         file_put_contents($appNoisyExit, "<?php\necho \"early bailout\\n\";\nexit(0);\n");
         $logsNoisyExit = [];
         Preflight::prove(
            binary: PHP_BINARY,
            options: ['-d', 'opcache.jit=0'],
            argv: [$appNoisyExit],
            directory: $root,
            timeout: 5,
            timeoutProperty: 'TCP_Server_CLI::$preflightTimeout',
            shelves: [$root],
            stripEnv: [],
            Cleanup: static function (): void {},
            Stopping: static fn (): bool => false,
            Pulse: null,
            Log: static function (string $m) use (&$logsNoisyExit): void {
               $logsNoisyExit[] = $m;
            }
         );

         $n07AndR204Ok = isSet($logsExit42[0])
            && str_contains($logsExit42[0], 'exited before reaching Server::start()')
            && isSet($logsNoisySig9[0])
            && str_contains($logsNoisySig9[0], 'partial boot output')
            && str_contains($logsNoisySig9[0], '(signal 9)')
            && isSet($logsNoisyExit[0])
            && str_contains($logsNoisyExit[0], 'early bailout')
            && str_contains($logsNoisyExit[0], '(exited before reaching Server::start())');

         // # 10c) N11: seal() rejects php:// stream wrappers in cafile and capath
         $SealTcp = $RefTcp->newInstanceWithoutConstructor();
         $RefSeal = $RefTcp->getMethod('seal');
         $RefSealErr = $RefTcp->getProperty('sealError');
         $sealCaRes = $RefSeal->invoke($SealTcp, ['local_cert' => "{$root}/ca.pem", 'verify_peer' => true, 'cafile' => 'php://memory'], null);
         $sealCaErr = (string) $RefSealErr->getValue($SealTcp);
         $sealCapathRes = $RefSeal->invoke($SealTcp, ['local_cert' => "{$root}/ca.pem", 'verify_peer' => true, 'capath' => 'php://memory'], null);
         $sealCapathErr = (string) $RefSealErr->getValue($SealTcp);
         $n11Ok = $sealCaRes === null
            && str_contains($sealCaErr, 'local filesystem path')
            && $sealCapathRes === null
            && str_contains($sealCapathErr, 'local filesystem path');

         yield assert(
            assertion: $r201Ok && $n07AndR204Ok && $n11Ok,
            description: 'Round 2 hardening & mutation pins: Tier 1 XDG_RUNTIME_DIR + child __destruct() lock retention (R2-01/N13), silent exit(42) & noisy SIGKILL/early-exit diagnostics (N07/R2-04), seal() stream-wrapper rejection (N11)'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
