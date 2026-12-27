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
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'TCP/HTTP server: exclusive bind probe on startup and reload (TCP-10/132), static TLS pre-bind validation (TCP-123), and read-only reload preflight (TCP-120)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('tcp-rc1-bind-tls-preflight');
      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';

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

      // Reserve 7 distinct loopback ports together
      $Held = [];
      $ports = [];
      for ($i = 0; $i < 7; $i++) {
         $S = stream_socket_server('tcp://127.0.0.1:0');
         $name = (string) stream_socket_get_name($S, false);
         $ports[] = (int) substr($name, (int) strrpos($name, ':') + 1);
         $Held[] = $S;
      }
      foreach ($Held as $S) {
         fclose($S);
      }
      [$pA, $pShared, $pB, $pReload, $pTls, $pTlsExtra, $pAutoGate] = $ports;

      $Ask = static function (int $port): string {
         $S = @stream_socket_client("tcp://127.0.0.1:{$port}", $c, $m, 0.5);
         if ($S === false) {
            return '';
         }
         stream_set_timeout($S, 1);
         @fwrite($S, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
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
            posix_kill($status['pid'], SIGINT);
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

      // Mint two distinct cert/key pairs for static TLS validation tests
      $Mint = static function (string $cn): array {
         $K = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         $CSR = openssl_csr_new(['commonName' => $cn], $K, ['digest_alg' => 'sha256']);
         $X = openssl_csr_sign($CSR, null, $K, 30, ['digest_alg' => 'sha256']);
         $cert = '';
         $key = '';
         openssl_x509_export($X, $cert);
         openssl_pkey_export($K, $key);
         return [$cert, $key];
      };
      [$certA, $keyA] = $Mint('a.local');
      [$certB, $keyB] = $Mint('b.local');
      file_put_contents("{$root}/a.crt", $certA);
      file_put_contents("{$root}/a.key", $keyA);
      file_put_contents("{$root}/a.pem", "{$certA}{$keyA}");
      file_put_contents("{$root}/b.key", $keyB);
      file_put_contents("{$root}/bad-ca.pem", "not a cert\n");
      $encKey = '';
      openssl_pkey_export(openssl_pkey_get_private($keyA), $encKey, 'pass123');
      file_put_contents("{$root}/a-enc.key", $encKey);
      $numKey = '';
      openssl_pkey_export(openssl_pkey_get_private($keyA), $numKey, '123456');
      file_put_contents("{$root}/a-num.key", $numKey);
      file_put_contents("{$root}/b.pem", "{$certB}{$keyB}");

      try {
         // ================================================================
         // # 1) Item 26 (TCP-10 & TCP-132): exclusive bind on start + reload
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
         \$extra = (\$port === {$pA} || file_exists('{$root}/add-shared'))
            ? [new Listener(host: '127.0.0.1', port: {$pShared})]
            : [];
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 2, Listeners: \$extra));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send((string) \$port));
         \$Server->start();
         PHP);

         $ProcA = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $pA, "{$root}/st26a"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26a.log", 'w'], 2 => ['file', "{$root}/26a.log", 'a']],
            $p1,
            BOOTGLY_ROOT_BASE
         );
         $ProcB = null;
         $ProcB2 = null;
         $startRefused = false;
         $sameProjMsg = false;
         $reloadRefused = false;
         $restartWorked = false;
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($pShared) !== (string) $pA) {
               usleep(50_000);
            }

            // 1a) Second server with overlapping Listener refused on startup
            file_put_contents("{$root}/add-shared", '1');
            $ProcB = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $pB, "{$root}/st26b"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26b.log", 'w'], 2 => ['file', "{$root}/26b.log", 'a']],
               $p2,
               BOOTGLY_ROOT_BASE
            );
            $dlB = hrtime(true) + 5_000_000_000;
            while (is_resource($ProcB) && proc_get_status($ProcB)['running'] && hrtime(true) < $dlB) {
               usleep(50_000);
            }
            $bSt = is_resource($ProcB) ? proc_get_status($ProcB) : ['running' => true, 'exitcode' => 0];
            $bLog = (string) @file_get_contents("{$root}/26b.log");
            $onlyA = true;
            for ($k = 0; $k < 12; $k++) {
               if ($Ask($pShared) !== (string) $pA) {
                  $onlyA = false;
                  break;
               }
            }
            $startRefused = $bSt['running'] === false && $bSt['exitcode'] !== 0
               && str_contains($bLog, "Could not bind to 127.0.0.1:{$pShared}")
               && $onlyA;

            // 1b) Same-project relaunch preserves "Another instance is already running"
            $ProcDup = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $pA, "{$root}/st26a"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26dup.log", 'w'], 2 => ['file', "{$root}/26dup.log", 'a']],
               $pDup,
               BOOTGLY_ROOT_BASE
            );
            $dlDup = hrtime(true) + 5_000_000_000;
            while (is_resource($ProcDup) && proc_get_status($ProcDup)['running'] && hrtime(true) < $dlDup) {
               usleep(50_000);
            }
            $dupSt = is_resource($ProcDup) ? proc_get_status($ProcDup) : ['running' => true, 'exitcode' => 0];
            $Stop($ProcDup);
            $sameProjMsg = $dupSt['running'] === false && $dupSt['exitcode'] !== 0
               && str_contains((string) @file_get_contents("{$root}/26dup.log"), "Another instance is already running on port {$pA}");

            // 1c) Reload adding overlapping Listener refuses to share port
            @unlink("{$root}/add-shared");
            $ProcB2 = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $pB, "{$root}/st26b"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26b2.log", 'w'], 2 => ['file', "{$root}/26b2.log", 'a']],
               $p3,
               BOOTGLY_ROOT_BASE
            );
            $dlB2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlB2 && $Ask($pB) !== (string) $pB) {
               usleep(50_000);
            }
            file_put_contents("{$root}/add-shared", '1');
            $pidB2 = is_resource($ProcB2) ? (int) proc_get_status($ProcB2)['pid'] : 0;
            if ($pidB2 > 0) {
               posix_kill($pidB2, SIGUSR2);
            }
            $dlR = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dlR && str_contains((string) @file_get_contents("{$root}/26b2.log"), "Reloaded without the listener 127.0.0.1:{$pShared}") === false) {
               usleep(50_000);
            }
            $onlyAReload = true;
            for ($k = 0; $k < 12; $k++) {
               if ($Ask($pShared) !== (string) $pA) {
                  $onlyAReload = false;
                  break;
               }
            }
            $reloadRefused = str_contains((string) @file_get_contents("{$root}/26b2.log"), "Reloaded without the listener 127.0.0.1:{$pShared}")
               && $Ask($pB) === (string) $pB
               && $onlyAReload;

            // 1d) Stop A -> restart A works cleanly
            $Stop($ProcA);
            $ProcA = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srv26, (string) $pA, "{$root}/st26a"],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/26a2.log", 'w'], 2 => ['file', "{$root}/26a2.log", 'a']],
               $p4,
               BOOTGLY_ROOT_BASE
            );
            $dlA2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlA2 && $Ask($pShared) !== (string) $pA) {
               usleep(50_000);
            }
            $restartWorked = $Ask($pShared) === (string) $pA;
         }
         finally {
            $Stop($ProcA);
            $Stop($ProcB);
            $Stop($ProcB2);
         }

         yield assert(
            assertion: $startRefused && $sameProjMsg && $reloadRefused && $restartWorked,
            description: 'Item 26 (TCP-10/132): exclusive bind rejects overlapping Bootgly server on startup and reload, preserves same-project lock message, and allows clean restart'
         );

         // ================================================================
         // # 2) Item 25 (TCP-123): static TLS pre-bind validation on startup
         // ================================================================
         mkdir("{$root}/st25", 0700, true);
         $RunBadTls = static function (string $configExpr, string $tag) use ($root, $autoboot, $pTls): array {
            $script = "{$root}/srv25-{$tag}.php";
            file_put_contents($script, <<<PHP
            <?php
            \$_SERVER['SCRIPT_FILENAME'] = '';
            define('BOOTGLY_STORAGE_BASE', '{$root}/st25');
            require '{$autoboot}';
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
            \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$pTls}, workers: 1, {$configExpr}));
            \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('ok'));
            \$Server->start();
            PHP);
            $log = "{$root}/25-{$tag}.log";
            $P = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $script],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
               $pipes,
               BOOTGLY_ROOT_BASE
            );
            $dl = hrtime(true) + 5_000_000_000;
            while (is_resource($P) && proc_get_status($P)['running'] && hrtime(true) < $dl) {
               usleep(50_000);
            }
            $st = is_resource($P) ? proc_get_status($P) : ['running' => true, 'exitcode' => 0];
            if ($st['running']) {
               proc_terminate($P, SIGKILL);
            }
            is_resource($P) && proc_close($P);
            return [$st['running'] === false && $st['exitcode'] !== 0, (string) @file_get_contents($log)];
         };

         [$exMiss, $logMiss] = $RunBadTls("secure: ['local_cert' => '/nonexistent/missing-main.pem']", 'miss');
         [$exKey, $logKey] = $RunBadTls("secure: ['local_cert' => '{$root}/a.crt', 'local_pk' => '/nonexistent/missing.key']", 'key');
         [$exPair, $logPair] = $RunBadTls("secure: ['local_cert' => '{$root}/a.crt', 'local_pk' => '{$root}/b.key']", 'pair');
         [$exList, $logList] = $RunBadTls("Listeners: [new Listener(host: '127.0.0.1', port: {$pTlsExtra}, secure: ['local_cert' => '/nonexistent/listener-cert.pem'])]", 'list');
         [$exCa, $logCa] = $RunBadTls("secure: ['local_cert' => '{$root}/a.crt', 'local_pk' => '{$root}/a.key', 'verify_peer' => true, 'cafile' => '{$root}/bad-ca.pem']", 'ca');
         [$exSniPk, $logSniPk] = $RunBadTls("secure: ['local_cert' => '{$root}/a.pem', 'SNI_server_certs' => ['a.local' => ['local_cert' => '{$root}/a.pem']]]", 'snipk');
         [$exSniEnc, $logSniEnc] = $RunBadTls("secure: ['local_cert' => '{$root}/a.pem', 'passphrase' => 'pass123', 'SNI_server_certs' => ['a.local' => ['local_cert' => '{$root}/a.crt', 'local_pk' => '{$root}/a-enc.key']]]", 'snienc');
         [$exUri, $logUri] = $RunBadTls("secure: ['local_cert' => 'file://{$root}/a.pem']", 'uri');
         [$exCapath, $logCapath] = $RunBadTls("secure: ['local_cert' => '{$root}/a.pem', 'verify_peer' => true, 'capath' => '/nonexistent/capath']", 'capath');

         // Verify Stringable (SplFileInfo) & valid encrypted main key & valid SNI pass vet()
         $vetUnitScript = <<<PHP
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st25');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Interfaces\TCP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
         \$Vet = new ReflectionMethod(TCP_Server_CLI::class, 'vet');
         \$S1 = new HTTP_Server_CLI(Modes::Test);
         \$S1->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, secure: [
            'local_cert' => new SplFileInfo('{$root}/a.crt'),
            'local_pk' => new SplFileInfo('{$root}/a-enc.key'),
            'passphrase' => 'pass123',
            'SNI_server_certs' => ['a.local' => new SplFileInfo('{$root}/a.pem'), '127.0.0.1' => '{$root}/b.pem']
         ]));
         \$S2 = new TCP_Server_CLI(Modes::Test);
         \$S2->configure(new TCP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: [
            'local_cert' => '{$root}/a.pem',
            'cafile' => '/nonexistent/raw-tcp-ca.pem'
         ]));
         \$S3 = new TCP_Server_CLI(Modes::Test);
         \$S3->configure(new TCP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: [
            'local_cert' => '{$root}/a.crt',
            'local_pk' => '{$root}/a-num.key',
            'passphrase' => 123456,
            'verify_peer' => 0,
            'cafile' => '/nonexistent/ignored-when-vp0.pem'
         ]));
         \$S4 = new TCP_Server_CLI(Modes::Test);
         \$S4->configure(new TCP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: [
            'SNI_server_certs' => ['a.local' => '{$root}/a.pem']
         ]));
         \$S5 = new TCP_Server_CLI(Modes::Test);
         \$S5->configure(new TCP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: [
            'SNI_server_certs' => ['a.local' => '{$root}/a.pem'],
            'ciphers' => 'NOPE'
         ]));
         echo json_encode([
            'valid_ok' => \$Vet->invoke(\$S1) === null,
            'raw_ca_rejected' => \$Vet->invoke(\$S2) !== null,
            'int_pass_vp0_ok' => \$Vet->invoke(\$S3) === null,
            'sni_only_ok' => \$Vet->invoke(\$S4) === null,
            'sni_only_badcipher' => \$Vet->invoke(\$S5) !== null
         ]);
         PHP;
         $vetOut = '';
         $PVet = proc_open([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $vetUnitScript], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pv, BOOTGLY_ROOT_BASE);
         if (is_resource($PVet)) {
            $vetOut = (string) stream_get_contents($pv[1]);
            fclose($pv[1]);
            fclose($pv[2]);
            proc_close($PVet);
         }
         $vetRes = json_decode(trim($vetOut), true);

         yield assert(
            assertion: $exMiss && str_contains($logMiss, '/nonexistent/missing-main.pem')
               && $exKey && str_contains($logKey, '/nonexistent/missing.key')
               && $exPair && str_contains($logPair, 'does not match private key') && str_contains($logPair, "{$root}/b.key")
               && $exList && str_contains($logList, '/nonexistent/listener-cert.pem')
               && $exCa && str_contains($logCa, "{$root}/bad-ca.pem")
               && $exSniPk && str_contains($logSniPk, 'local_pk')
               && $exSniEnc && str_contains($logSniEnc, 'must not be encrypted')
               && $exUri && str_contains($logUri, 'not a URI')
               && $exCapath && str_contains($logCapath, '/nonexistent/capath')
               && is_array($vetRes)
               && ($vetRes['valid_ok'] ?? false) === true
               && ($vetRes['raw_ca_rejected'] ?? false) === true
               && ($vetRes['int_pass_vp0_ok'] ?? false) === true
               && ($vetRes['sni_only_ok'] ?? false) === true
               && ($vetRes['sni_only_badcipher'] ?? false) === true,
            description: 'Item 25 (TCP-123): vet() refuses missing/mismatched/SNI-incomplete/SNI-encrypted/URI/capath/raw-TCP-cafile/SNI-only-badcipher, and accepts Stringable/127.0.0.1-SNI/int-passphrase/verify_peer=0/SNI-only'
         );

         // ================================================================
         // # 3) Item 24 (TCP-120) + Item 25 reload: broken versions aborted
         //      in preflight while running server stays alive, then valid v2 reloads
         // ================================================================
         mkdir("{$root}/st24", 0700, true);
         $routes24 = "{$root}/routes24.php";
         $srv24 = "{$root}/srv24.php";
         file_put_contents($routes24, '<?php $gen = "v1"; $extra = [];');
         $events24 = "{$root}/24-events.log";
         $fds24 = "{$root}/24-fds.log";
         file_put_contents($events24, '');
         file_put_contents($fds24, '');
         file_put_contents($srv24, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st24');
         require '{$autoboot}';
         use Bootgly\ABI\Events\Emitter;
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\API\Projects\Project;
         use Bootgly\API\Projects\Project\Events as ProjectEvents;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         Emitter::\$Instance->listen(ProjectEvents::Shutdown, static function (): void {
            file_put_contents('{$events24}', "SHUTDOWN\\n", FILE_APPEND);
         });
         \$Project = new Project(
            boot: static function (): void {
               if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false && is_dir('/proc/self/fd')) {
                  \$leaked = [];
                  foreach (scandir('/proc/self/fd') ?: [] as \$entry) {
                     if (ctype_digit(\$entry)) {
                        \$target = (string) @readlink("/proc/self/fd/{\$entry}");
                        if (str_contains(\$target, 'socket:') || str_contains(\$target, '.lock')) {
                           \$leaked[\$entry] = \$target;
                        }
                     }
                  }
                  file_put_contents('{$fds24}', json_encode(\$leaked));
               }
               \$gen = 'v0';
               \$extra = [];
               require '{$routes24}';
               \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
               \$Server->configure(new Configs(...['host' => '127.0.0.1', 'port' => {$pReload}, 'workers' => 1, ...\$extra]));
               \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$gen));
               \$Server->start();
            },
            exportable: false,
            name: 'PreflightSpec'
         );
         \$Project->boot();
         PHP);

         $baselineSocketCmd = <<<'PHP'
            $count = 0;
            if (is_dir('/proc/self/fd')) {
               foreach (scandir('/proc/self/fd') ?: [] as $e) {
                  if (ctype_digit($e) && str_contains((string) @readlink("/proc/self/fd/{$e}"), 'socket:')) {
                     $count++;
                  }
               }
            }
            echo $count;
            PHP;
         $baseProc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $baselineSocketCmd],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $basePipes,
            BOOTGLY_ROOT_BASE
         );
         $baselineSockets = 0;
         if (is_resource($baseProc)) {
            $baselineSockets = (int) trim((string) stream_get_contents($basePipes[1]));
            fclose($basePipes[1]);
            proc_close($baseProc);
         }

         $log24 = "{$root}/24.log";
         $Proc24 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srv24],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log24, 'w'], 2 => ['file', $log24, 'a']],
            $p24,
            BOOTGLY_ROOT_BASE
         );
         $pid24 = is_resource($Proc24) ? (int) proc_get_status($Proc24)['pid'] : 0;
         $preflightOk = false;
         $leakedFds24 = [];
         try {
            $dl = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dl && $Ask($pReload) !== 'v1') {
               usleep(50_000);
            }
            $allKeptV1 = $Ask($pReload) === 'v1';
            $masterFds24 = [];
            if ($pid24 > 0 && is_dir("/proc/{$pid24}/fd")) {
               foreach (scandir("/proc/{$pid24}/fd") ?: [] as $fdEntry) {
                  if (ctype_digit($fdEntry)) {
                     $fdTarget = (string) @readlink("/proc/{$pid24}/fd/{$fdEntry}");
                     if (str_contains($fdTarget, 'socket:') || str_contains($fdTarget, '.lock')) {
                        $masterFds24[$fdTarget] = true;
                     }
                  }
               }
            }
            foreach ([
               'syntax' => '<?php syntax error(',
               'dup' => "<?php use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Configs\\Listener; \$extra = ['Listeners' => [new Listener(host: '127.0.0.1', port: {$pReload})]];",
               'throw' => '<?php throw new RuntimeException("startup-boom");',
               'die' => '<?php die();',
               'badcert' => "<?php \$extra = ['secure' => ['local_cert' => '/nonexistent/reload-missing.pem']];",
               'ansi-throw' => "<?php fwrite(STDERR, str_repeat(\"\\e[31mX\\e[0m\", 9000)); throw new RuntimeException('ansi-tail-boom');"
            ] as $label => $code) {
               $mark = is_file($log24) ? strlen((string) file_get_contents($log24)) : 0;
               file_put_contents($routes24, $code);
               posix_kill($pid24, SIGUSR2);
               $dlCase = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $dlCase && str_contains(substr((string) @file_get_contents($log24), $mark), 'Reload aborted:') === false) {
                  usleep(50_000);
               }
               $slice = substr((string) @file_get_contents($log24), $mark);
               if (
                  str_contains($slice, 'Reload aborted:') === false
                  || proc_get_status($Proc24)['running'] === false
                  || $Ask($pReload) !== 'v1'
               ) {
                  $allKeptV1 = false;
               }
            }
            // Zero Project.Shutdown events across all 6 aborted preflight reloads!
            $noShutdownFired = trim((string) @file_get_contents($events24)) === '';
            // Fixed v2 with Latin-1 bytes + 80 KB multibyte UTF-8 `é` (R3-F1) +
            // `setsid` escapee background child (R3-F6 Descendants pin!) reloads cleanly!
            $orphanFile = "{$root}/orphan.pid";
            $orphanCode = "if (function_exists('posix_setsid')) { @posix_setsid(); } file_put_contents("
               . var_export($orphanFile, true) . ', (string) getmypid()); sleep(30);';
            $orphanCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($orphanCode) . ' >/dev/null 2>&1 &';
            file_put_contents(
               $routes24,
               "<?php fwrite(STDERR, \"\\xE9\\xFF\\n\"); echo str_repeat(\"\\xC3\\xA9\", 41000); "
               . "if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false) { "
               . 'exec(' . var_export($orphanCmd, true) . '); '
               . "usleep(150_000); } \$gen = 'v2'; \$extra = [];"
            );
            posix_kill($pid24, SIGUSR2);
            $dlV2 = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlV2 && $Ask($pReload) !== 'v2') {
               usleep(50_000);
            }
            $orphanPid = (int) trim((string) @file_get_contents($orphanFile));
            $orphanStatus = $orphanPid > 0 ? @file_get_contents("/proc/{$orphanPid}/status") : false;
            $orphanKilled = $orphanPid > 0
               && (
                  posix_kill($orphanPid, 0) === false
                  || (is_string($orphanStatus) && preg_match('/^State:\s+Z/m', $orphanStatus) === 1)
               );
            $fullLog24 = (string) @file_get_contents($log24);
            $throwLineClean = false;
            $ansiTailCaptured = str_contains($fullLog24, 'ansi-tail-boom')
               && str_contains($fullLog24, 'could not spawn preflight check process') === false;
            foreach (explode("\n", $fullLog24) as $logLine) {
               if (str_contains($logLine, 'startup-boom')) {
                  $throwLineClean = str_contains($logLine, '\\u001b') === false
                     && str_contains($logLine, "\e") === false
                     && strlen($logLine) <= 1200;
                  break;
               }
            }
            $childFdsRaw = @file_get_contents($fds24);
            $childFdsDecoded = is_string($childFdsRaw) ? json_decode($childFdsRaw, true) : null;
            $childFdsList = is_array($childFdsDecoded) ? $childFdsDecoded : null;
            $childSocketCount = 0;
            $leakedFds24 = [];
            if ($childFdsList !== null) {
               foreach ($childFdsList as $fdNum => $fdTarget) {
                  $targetStr = (string) $fdTarget;
                  if (str_contains($targetStr, 'socket:')) {
                     $childSocketCount++;
                  }
                  if (str_contains($targetStr, '.lock') || isset($masterFds24[$targetStr])) {
                     $leakedFds24[$fdNum] = $targetStr;
                  }
               }
            }
            // ? Zero .lock FDs, zero sockets shared with the master (listeners,
            //   beacons, LogTap, LogPipe), and no extra sockets beyond what a
            //   fresh standalone PHP process opens (e.g. Xdebug 3.5's control
            //   socket on itself), which also catches a leaked prove() $Pair[1].
            $noLeakedFds = $childFdsList !== null
               && count($masterFds24) >= 3
               && $leakedFds24 === []
               && $childSocketCount <= $baselineSockets;
            $v2Ans = $Ask($pReload);
            $preflightOk = $allKeptV1
               && $v2Ans === 'v2'
               && str_contains($fullLog24, 'startup-boom')
               && str_contains($fullLog24, '/nonexistent/reload-missing.pem')
               && $throwLineClean
               && $ansiTailCaptured
               && $noShutdownFired
               && $noLeakedFds
               && $orphanKilled;
         }
         finally {
            $Stop($Proc24);
         }

         // After stop, port $pReload MUST be immediately rebindable (no orphan holding socket!)
         $rebindProbe = @stream_socket_server("tcp://127.0.0.1:{$pReload}", $rebindEc, $rebindEm);
         $rebindAfterStop = $rebindProbe !== false;
         is_resource($rebindProbe) && fclose($rebindProbe);

         $fdsDiag = $noLeakedFds
            ? 'ok'
            : ('no(base=' . $baselineSockets . ',master=' . count($masterFds24) . ',child=' . trim((string) @file_get_contents($fds24)) . ')');
         $diag24 = 'v1=' . ($allKeptV1 ? 'ok' : 'no') . " v2={$v2Ans} ansi=" . ($throwLineClean ? 'ok' : 'no')
            . ' tail=' . ($ansiTailCaptured ? 'ok' : 'no')
            . ' shut=' . ($noShutdownFired ? 'ok' : 'no') . " fds={$fdsDiag}"
            . ' orphan=' . ($orphanKilled ? 'killed' : "alive:{$orphanPid}")
            . ' rebind=' . ($rebindAfterStop ? 'ok' : 'no');
         yield assert(
            assertion: $preflightOk && $rebindAfterStop,
            description: "Item 24 (TCP-120), Item 25 reload & R1/R3: syntax/dup/throw/die/badcert/81KB-ANSI-throw abort cleanly with ANSI-free capped log, zero Project.Shutdown, zero leaked FDs, setsid orphan killed by Descendants, Latin-1 + 80KB UTF-8 boot reloads to v2, and stop frees port immediately ({$diag24})"
         );

         // ================================================================
         // # 4) Item 24 AutoTLS read-only preflight: broken reload does NOT
         //      create any extra swap namespace under `{path}/swaps/`
         // ================================================================
         mkdir("{$root}/st24a", 0700, true);
         $routesAuto = "{$root}/routes24a.php";
         $srvAuto = "{$root}/srv24a.php";
         file_put_contents($routesAuto, '<?php // ok');
         file_put_contents($srvAuto, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st24a');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$pTls},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'a@b.test',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st24a/tls/',
               port: {$pAutoGate},
               verify: false,
               allowPrivate: true
            )
         ));
         require '{$routesAuto}';
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('auto-v1'));
         \$Server->start();
         PHP);
         $logAuto = "{$root}/24a.log";
         $ProcAuto = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvAuto],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logAuto, 'w'], 2 => ['file', $logAuto, 'a']],
            $pAuto,
            BOOTGLY_ROOT_BASE
         );
         $pidAuto = is_resource($ProcAuto) ? (int) proc_get_status($ProcAuto)['pid'] : 0;
         $autoPreflightClean = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && count(glob("{$root}/st24a/tls/swaps/*", GLOB_ONLYDIR) ?: []) < 1) {
               usleep(100_000);
            }
            usleep(500_000);
            $swapsDirsBefore = glob("{$root}/st24a/tls/swaps/*", GLOB_ONLYDIR) ?: [];
            $swapsBefore = glob("{$root}/st24a/tls/swaps/*") ?: [];
            file_put_contents($routesAuto, '<?php throw new RuntimeException("post-configure-boom");');
            posix_kill($pidAuto, SIGUSR2);
            $dlAb = hrtime(true) + 6_000_000_000;
            while (hrtime(true) < $dlAb && str_contains((string) @file_get_contents($logAuto), 'post-configure-boom') === false) {
               usleep(50_000);
            }
            $swapsAfter = glob("{$root}/st24a/tls/swaps/*") ?: [];
            $autoPreflightClean = count($swapsDirsBefore) === 1
               && $swapsAfter === $swapsBefore
               && proc_get_status($ProcAuto)['running'] === true;
         }
         finally {
            $Stop($ProcAuto);
         }

         yield assert(
            assertion: $autoPreflightClean,
            description: 'Item 24 AutoTLS: reload preflight after configure() mutates zero swap namespaces when the fresh image throws before start()'
         );

         // ================================================================
         // # 5) R2-M1, R3-F2 (php.ini prepend added/removed live & quoted -d),
         //      R2-M2 (reload under ulimit -Sn 160 with 45 workers, FDs >= 3 closed),
         //      R3-F6 (sweep() cleans dead-PID bootgly-preflight-* dir), and
         //      R4-F4 (SIGKILLing master terminates middleman + preflight child)
         // ================================================================
         mkdir("{$root}/st-r2m1", 0700, true);
         mkdir("{$root}/r2-ini", 0700, true);
         file_put_contents("{$root}/r2-prior.php", "<?php function r2_prior_helper (): string { return 'chained'; }\n");
         file_put_contents("{$root}/r2-new.php", "<?php function r2_new_helper (): string { return 'fresh-ini'; }\n");
         // R4-F1: emit a PHP Startup warning on stdout alongside auto_prepend_file
         $r4WarnIni = "display_errors = 1\ndisplay_startup_errors = 1\nextension = nonexistent_bootgly_r4_test.so\n";
         file_put_contents("{$root}/r2-ini/php.ini", "{$r4WarnIni}auto_prepend_file = {$root}/r2-prior.php\n");
         $verR2 = "{$root}/r2-ver";
         $srvR2M1 = "{$root}/srv-r2m1.php";
         file_put_contents($srvR2M1, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         // R4-F3: defined-but-empty env var must survive preflight and reload
         if (getenv('BOOTGLY_EMPTY_TEST') !== '') {
            throw new RuntimeException('empty-env-dropped');
         }
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-r2m1');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$v = trim((string) file_get_contents('{$verR2}'));
         \$h = match (\$v) {
            'v3' => 'removed:' . (function_exists('r2_prior_helper') ? 'yes' : 'no'),
            'v4' => r2_new_helper(),
            default => r2_prior_helper()
         };
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$pReload}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send("{\$v}:{\$h}"));
         \$Server->start();
         PHP);

         $r2IniOk = false;
         $r3IniChangedOk = false;
         $r2QuotedOk = false;
         foreach (['ini', 'quoted'] as $modeR2) {
            file_put_contents($verR2, 'v1');
            $cmdR2 = $modeR2 === 'ini'
               ? ['env', 'BOOTGLY_EMPTY_TEST=', "PHPRC={$root}/r2-ini", PHP_BINARY, '-d', 'opcache.jit=0', $srvR2M1]
               : ['env', 'BOOTGLY_EMPTY_TEST=', PHP_BINARY, '-d', 'opcache.jit=0', '-d', "auto_prepend_file=\"{$root}/r2-prior.php\"", $srvR2M1];
            $ProcR2 = proc_open(
               $cmdR2,
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/r2-{$modeR2}.log", 'w'], 2 => ['file', "{$root}/r2-{$modeR2}.log", 'a']],
               $pR2,
               BOOTGLY_ROOT_BASE
            );
            $pidR2 = is_resource($ProcR2) ? (int) proc_get_status($ProcR2)['pid'] : 0;
            try {
               $dl = hrtime(true) + 8_000_000_000;
               while (hrtime(true) < $dl && $Ask($pReload) !== 'v1:chained') {
                  usleep(50_000);
               }
               if ($Ask($pReload) === 'v1:chained') {
                  file_put_contents($verR2, 'v2');
                  posix_kill($pidR2, SIGUSR2);
                  $dl2 = hrtime(true) + 8_000_000_000;
                  while (hrtime(true) < $dl2 && $Ask($pReload) !== 'v2:chained') {
                     usleep(50_000);
                  }
                  if ($Ask($pReload) === 'v2:chained') {
                     if ($modeR2 === 'ini') {
                        $r2IniOk = true;
                        // R3-F2a + R4-F1: remove auto_prepend_file (keeping startup warning on stdout) & delete old file -> reloads to v3!
                        file_put_contents("{$root}/r2-ini/php.ini", "{$r4WarnIni}; removed\n");
                        rename("{$root}/r2-prior.php", "{$root}/r2-prior.bak");
                        file_put_contents($verR2, 'v3');
                        posix_kill($pidR2, SIGUSR2);
                        $dl3 = hrtime(true) + 8_000_000_000;
                        while (hrtime(true) < $dl3 && $Ask($pReload) !== 'v3:removed:no') {
                           usleep(50_000);
                        }
                        // R3-F2b + R4-F1: add new auto_prepend_file (with startup warning on stdout) -> reloads to v4!
                        if ($Ask($pReload) === 'v3:removed:no') {
                           file_put_contents("{$root}/r2-ini/php.ini", "{$r4WarnIni}auto_prepend_file = {$root}/r2-new.php\n");
                           file_put_contents($verR2, 'v4');
                           posix_kill($pidR2, SIGUSR2);
                           $dl4 = hrtime(true) + 8_000_000_000;
                           while (hrtime(true) < $dl4 && $Ask($pReload) !== 'v4:fresh-ini') {
                              usleep(50_000);
                           }
                           $r3IniChangedOk = $Ask($pReload) === 'v4:fresh-ini';
                        }
                        rename("{$root}/r2-prior.bak", "{$root}/r2-prior.php");
                     }
                     else {
                        $r2QuotedOk = true;
                     }
                  }
               }
            }
            finally {
               $Stop($ProcR2);
            }
         }

         mkdir("{$root}/st-r2m2", 0700, true);
         $verR2M2 = "{$root}/r2m2-ver";
         file_put_contents($verR2M2, 'v1');
         $srvR2M2 = "{$root}/srv-r2m2.php";
         file_put_contents($srvR2M2, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-r2m2');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$v = trim((string) file_get_contents('{$verR2M2}'));
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$pReload}, workers: 45));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$v));
         \$Server->start();
         PHP);
         // ! Close any descriptors inherited from the test runner / host before
         //   lowering RLIMIT_NOFILE: 45 workers hold ~100 steady-state FDs
         //   (45 listeners + 45 beacons + ~10 base, ~145 peak during fork),
         //   which fits cleanly under 160 while still > 50% of the cap so a
         //   preflight that doubled parent FDs without a middleman hits EMFILE.
         $phpBinArg = escapeshellarg(PHP_BINARY);
         $srvM2Arg = escapeshellarg($srvR2M2);
         $m2Shell = 'if [ -d /proc/$$/fd ]; then for fd in /proc/$$/fd/*; do n=${fd##*/}; case "$n" in ""|*[!0-9]*) continue ;; esac; [ "$n" -gt 2 ] && eval "exec ${n}>&-" 2>/dev/null || true; done; fi; '
            . "ulimit -Sn 160 && exec {$phpBinArg} -d opcache.jit=0 {$srvM2Arg}";
         $ProcM2 = proc_open(
            ['bash', '-c', $m2Shell],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/r2-m2.log", 'w'], 2 => ['file', "{$root}/r2-m2.log", 'a']],
            $pM2,
            BOOTGLY_ROOT_BASE
         );
         $pidM2 = is_resource($ProcM2) ? (int) proc_get_status($ProcM2)['pid'] : 0;
         $r2NofileOk = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl && $Ask($pReload) !== 'v1') {
               usleep(100_000);
            }
            if ($Ask($pReload) === 'v1') {
               file_put_contents($verR2M2, 'v2');
               posix_kill($pidM2, SIGUSR2);
               $dl2 = hrtime(true) + 12_000_000_000;
               while (hrtime(true) < $dl2 && $Ask($pReload) !== 'v2') {
                  usleep(100_000);
               }
               $r2NofileOk = $Ask($pReload) === 'v2';
            }
         }
         finally {
            $Stop($ProcM2);
         }

         // R3-F6: sweep() cleans abandoned dead-PID bootgly-preflight-<pid>-<hex16> dir
         $sweepDir = rtrim(sys_get_temp_dir(), '/') . '/bootgly-preflight-9999999-' . bin2hex(random_bytes(8));
         mkdir($sweepDir, 0700);
         file_put_contents("{$sweepDir}/prepend.php", "<?php\n");
         file_put_contents("{$sweepDir}/mark", '');
         $sweepCmd = "require " . var_export($autoboot, true) . "; \$Ref = new ReflectionClass(Bootgly\\WPI\\Interfaces\\TCP_Server_CLI::class); \$Ref->getMethod('sweep')->invoke(\$Ref->newInstanceWithoutConstructor());";
         $PSweep = proc_open([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $sweepCmd], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pSw, BOOTGLY_ROOT_BASE);
         is_resource($PSweep) && proc_close($PSweep);
         $sweepCleaned = is_dir($sweepDir) === false;
         if ($sweepCleaned === false) {
            $Remove($sweepDir);
         }

         // R4-F4: SIGKILLing the master during a hanging preflight causes both
         // the middleman and the preflight child to self-terminate promptly
         mkdir("{$root}/st-r4f4", 0700, true);
         $r4HangFlag = "{$root}/r4-hang";
         $r4PidsFile = "{$root}/r4-pids";
         $srvR4F4 = "{$root}/srv-r4f4.php";
         file_put_contents($srvR4F4, <<<PHP
         <?php
         if (getenv('BOOTGLY_RELOAD_PREFLIGHT') !== false && file_exists('{$r4HangFlag}')) {
            file_put_contents('{$r4PidsFile}', getmypid() . ' ' . posix_getppid());
            sleep(20);
         }
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-r4f4');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(host: '127.0.0.1', port: {$pReload}, workers: 1));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('r4'));
         \$Server->start();
         PHP);
         $ProcR4 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvR4F4],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/r4-f4.log", 'w'], 2 => ['file', "{$root}/r4-f4.log", 'a']],
            $pR4,
            BOOTGLY_ROOT_BASE
         );
         $pidR4 = is_resource($ProcR4) ? (int) proc_get_status($ProcR4)['pid'] : 0;
         $r4ParentDeathOk = false;
         $r4ChildPid = 0;
         $r4MidPid = 0;
         $IsDead = static function (int $pid): bool {
            if ($pid <= 0) {
               return false;
            }
            if (posix_kill($pid, 0) === false) {
               return true;
            }
            $st = @file_get_contents("/proc/{$pid}/status");
            return is_string($st) && preg_match('/^State:\s+Z/m', $st) === 1;
         };
         try {
            $dl = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $dl && $Ask($pReload) !== 'r4') {
               usleep(50_000);
            }
            if ($Ask($pReload) === 'r4') {
               touch($r4HangFlag);
               posix_kill($pidR4, SIGUSR2);
               $dlPid = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $dlPid && is_file($r4PidsFile) === false) {
                  usleep(25_000);
               }
               $parts = preg_split('/\s+/', trim((string) @file_get_contents($r4PidsFile))) ?: [];
               $r4ChildPid = (int) ($parts[0] ?? 0);
               $r4MidPid = (int) ($parts[1] ?? 0);
               if ($r4ChildPid > 0 && $r4MidPid > 0) {
                  posix_kill($pidR4, SIGKILL);
                  $dlDead = hrtime(true) + 2_000_000_000;
                  while (hrtime(true) < $dlDead && ($IsDead($r4ChildPid) === false || $IsDead($r4MidPid) === false)) {
                     usleep(25_000);
                  }
                  $r4ParentDeathOk = $IsDead($r4ChildPid) && $IsDead($r4MidPid);
               }
            }
         }
         finally {
            if ($r4MidPid > 0) {
               @posix_kill(-$r4MidPid, SIGKILL);
               @posix_kill($r4MidPid, SIGKILL);
            }
            if ($r4ChildPid > 0) {
               @posix_kill($r4ChildPid, SIGKILL);
            }
            $Stop($ProcR4);
            if ($pidR4 > 0) {
               foreach ([rtrim(sys_get_temp_dir(), '/'), '/dev/shm'] as $tmpBase) {
                  foreach (glob("{$tmpBase}/bootgly-preflight-{$pidR4}-*") ?: [] as $leftDir) {
                     $Remove($leftDir);
                  }
               }
            }
         }

         yield assert(
            assertion: $r2IniOk,
            description: 'R2-M1 & R4-F1/F3: reload preflight survives PHP startup warnings on stdout, preserves defined-but-empty env vars, and chains php.ini auto_prepend_file'
         );
         yield assert(
            assertion: $r3IniChangedOk,
            description: 'R3-F2 & R4-F1: reload preflight tracks live php.ini auto_prepend_file removal and addition under PHP startup warnings'
         );
         yield assert(
            assertion: $r2QuotedOk,
            description: 'R2-M1: reload preflight preserves quoted -d auto_prepend_file across reload'
         );
         yield assert(
            assertion: $r2NofileOk,
            description: 'R2-M2: reload preflight succeeds under ulimit -Sn 160 with 45 workers (~100 steady-state master FDs)'
         );
         yield assert(
            assertion: $sweepCleaned,
            description: 'R3-F6: sweep() removes abandoned dead-PID bootgly-preflight-* directories'
         );
         yield assert(
            assertion: $r4ParentDeathOk,
            description: 'R4-F4: SIGKILLing master during a hanging preflight terminates both middleman and preflight child'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
