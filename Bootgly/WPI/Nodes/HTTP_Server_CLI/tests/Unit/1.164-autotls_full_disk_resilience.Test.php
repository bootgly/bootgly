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
   description: 'HTTP server (Auto-TLS): full-disk and unwritable-store resilience (TLS-3, TLS-13, TLS-15, TLS-16, TLS-20)',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('autotls-full-disk');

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

      $RunChild = static function (array $command, array $env = [], float $timeout = 45.0): array {
         $baseEnv = $_ENV;
         $baseEnv['PATH'] = (string) (getenv('PATH') ?: '/usr/bin:/bin');
         $fullEnv = $env + $baseEnv;

         $Proc = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $fullEnv
         );
         $output = '';
         $exit = -1;
         if (is_resource($Proc)) {
            stream_set_blocking($Pipes[1], false);
            $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
            do {
               $output .= (string) stream_get_contents($Pipes[1]);
               $status = proc_get_status($Proc);
               if ($status['running'] === false) {
                  break;
               }
               usleep(10_000);
            }
            while (hrtime(true) < $deadline);
            if ($status['running']) {
               proc_terminate($Proc, SIGKILL);
            }
            $output .= (string) stream_get_contents($Pipes[1]);
            fclose($Pipes[1]);
            $exit = proc_close($Proc);
         }

         return ['exit' => $exit, 'output' => $output];
      };

      try {
         // ================================================================
         // # Child 1: Isolated storage process running TLS-3, TLS-13, TLS-15,
         //   TLS-20, SEC-1/2, LIFE-1/2/3, CONC-1, FS-1 without touching the
         //   repo's `storage/pids/` or mutating the shared test runner state.
         // ================================================================
         $mainScript = <<<'PHP'
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Handlers;
            use Bootgly\ACI\Logs\Handlers\File;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CertificateSnapshot;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;

            [, $autoboot, $root] = $argv;
            $storage = "{$root}/storage";
            mkdir($storage, 0700, true);
            define('BOOTGLY_STORAGE_BASE', $storage);
            require $autoboot;

            $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
            $TestProject = require $projectFile;
            if (defined('BOOTGLY_PROJECT') === false) {
               define('BOOTGLY_PROJECT', $TestProject);
            }

            Display::show(Display::NONE);
            $logFile = "{$root}/server.log";
            Logger::$Sinks = new Handlers;
            Logger::$Sinks->push(new File($logFile));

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

            $ReservePort = static function (): int {
               $Socket = stream_socket_server('tcp://127.0.0.1:0');
               if ($Socket === false) {
                  return 0;
               }
               $name = (string) stream_socket_get_name($Socket, false);
               fclose($Socket);
               $colon = strrpos($name, ':');

               return $colon !== false ? (int) substr($name, $colon + 1) : 0;
            };

            $IssueCert = static function (string $CN, string $SAN) use ($root): array {
               $cnf = "{$root}/openssl-" . bin2hex(random_bytes(4)) . '.cnf';
               file_put_contents($cnf, <<<INI
               [req]
               distinguished_name = dn
               req_extensions = ext
               [dn]
               [ext]
               subjectAltName = {$SAN}
               INI);
               $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
               $CSR = openssl_csr_new(['commonName' => $CN], $Key, ['digest_alg' => 'sha256', 'config' => $cnf, 'req_extensions' => 'ext']);
               $X509 = openssl_csr_sign($CSR, null, $Key, 90, ['digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'ext']);
               $leaf = '';
               $priv = '';
               openssl_x509_export($X509, $leaf);
               openssl_pkey_export($Key, $priv);
               @unlink($cnf);

               return [$leaf, $priv];
            };

            $ProbeTLS = static function (int $port): array {
               $Context = stream_context_create([
                  'ssl' => [
                     'verify_peer' => false,
                     'verify_peer_name' => false,
                     'allow_self_signed' => true,
                     'capture_peer_cert' => true
                  ]
               ]);
               $Socket = @stream_socket_client(
                  "ssl://127.0.0.1:{$port}",
                  $code,
                  $message,
                  5,
                  STREAM_CLIENT_CONNECT,
                  $Context
               );
               if ($Socket === false) {
                  return ['ok' => false, 'cn' => ''];
               }
               stream_set_timeout($Socket, 5);
               $options = stream_context_get_options($Socket);
               $X509 = $options['ssl']['peer_certificate'] ?? null;
               $parsed = $X509 !== null ? openssl_x509_parse($X509) : false;
               $cn = is_array($parsed) ? (string) ($parsed['subject']['CN'] ?? '') : '';

               fwrite($Socket, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
               $raw = '';
               while (is_resource($Socket)) {
                  $chunk = @fread($Socket, 4096);
                  if ($chunk === false || $chunk === '') {
                     break;
                  }
                  $raw .= $chunk;
               }
               fclose($Socket);

               return ['ok' => str_contains($raw, '200 OK'), 'cn' => $cn];
            };

            $StopServer = static function (HTTP_Server_CLI $Server): void {
               $Server->Process->stopping = true;
               $Server->Process->Children->terminate();
               if ($Server->helper > 0) {
                  @posix_kill($Server->helper, SIGTERM);
                  usleep(100000);
                  @pcntl_waitpid($Server->helper, $status, WNOHANG);
               }
               if ($Server->certifier > 0) {
                  @posix_kill($Server->certifier, SIGKILL);
                  @pcntl_waitpid($Server->certifier, $status);
               }
               $Server->Process->State->clean();
               $Server->AutoTLS?->retire();
            };

            $WaitZombie = static function (int $PID): void {
               $deadline = microtime(true) + 3.0;
               while (microtime(true) < $deadline) {
                  $status = @file_get_contents("/proc/{$PID}/status");
                  if (is_string($status) === false || preg_match('/^State:\s+Z/m', $status) === 1) {
                     return;
                  }
                  usleep(5000);
               }
            };

            $results = [];

            // # 1. TLS-3: Swaps::probe/request/complete/encode & AutoTLS::record/renew & FS-1 Certificates
            $store3 = "{$root}/tls3/";
            $AutoTLS3 = new AutoTLS(
               domains: ['localhost'],
               email: 'tls3@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: $store3,
               port: $ReservePort(),
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $AutoTLS3->forge();
            $Snapshot3 = $AutoTLS3->snapshot();
            $initialAttempt = $Snapshot3 !== null ? $AutoTLS3->Swaps->request($Snapshot3) : null;
            $results['tls3_setup'] = $Snapshot3 !== null && is_string($initialAttempt) && $AutoTLS3->Swaps->probe() === true;

            $nsDir = rtrim($AutoTLS3->Swaps->path, '/');
            chmod($nsDir, 0500);
            $roProbeThrew = false;
            $roProbe = true;
            try {
               $roProbe = $AutoTLS3->Swaps->probe();
            }
            catch (Throwable) {
               $roProbeThrew = true;
            }
            finally {
               chmod($nsDir, 0700);
            }

            $lockedStore3 = "{$root}/tls3-locked/";
            $AutoTLS3Locked = new AutoTLS(
               domains: ['localhost'],
               email: 'tls3-locked@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: $lockedStore3,
               port: $ReservePort(),
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $AutoTLS3Locked->forge();
            $Snapshot3Locked = $AutoTLS3Locked->snapshot();
            chmod(rtrim($lockedStore3, '/'), 0500);
            $roThrew = false;
            $roRequest = 'unset';
            $roComplete = true;
            try {
               $roRequest = $Snapshot3Locked !== null ? $AutoTLS3Locked->Swaps->request($Snapshot3Locked) : 'missing';
               $roComplete = $Snapshot3Locked !== null ? $AutoTLS3Locked->Swaps->complete($Snapshot3Locked, (string) $initialAttempt) : true;
            }
            catch (Throwable) {
               $roThrew = true;
            }
            finally {
               chmod(rtrim($lockedStore3, '/'), 0700);
               $AutoTLS3Locked->retire();
            }
            $results['tls3_ro'] = $roProbeThrew === false && $roProbe === false && $roThrew === false && $roRequest === null && $roComplete === false;

            // Rename collision (`request.json` occupied by directory) -> null + zero .tmp leaks
            $requestFile = "{$nsDir}/request.json";
            @unlink($requestFile);
            mkdir($requestFile, 0700);
            $renameThrew = false;
            $renameResult = 'unset';
            try {
               $renameResult = $AutoTLS3->Swaps->request($Snapshot3);
            }
            catch (Throwable) {
               $renameThrew = true;
            }
            $leakedTmp = glob("{$nsDir}/*.tmp") ?: [];
            @rmdir($requestFile);
            $results['tls3_rename'] = $renameThrew === false && $renameResult === null && $leakedTmp === [];

            // Swaps::encode() warning suppression (kills M1a fwrite & M1b ftruncate!)
            class WarnStream
            {
               public mixed $context;
               private string $mode = 'write';

               public function stream_open (string $path): bool
               {
                  $this->mode = str_contains($path, 'trunc') ? 'trunc' : 'write';
                  return true;
               }
               public function stream_truncate (int $size): bool
               {
                  if ($this->mode === 'trunc') {
                     trigger_error('simulated ftruncate failure', E_USER_WARNING);
                     return false;
                  }
                  return true;
               }
               public function stream_seek (int $offset, int $whence = SEEK_SET): bool
               {
                  return true;
               }
               public function stream_tell (): int
               {
                  return 0;
               }
               public function stream_write (string $data): int
               {
                  trigger_error('simulated fwrite ENOSPC', E_USER_WARNING);
                  return 0;
               }
            }
            stream_wrapper_register('warnstream', WarnStream::class);
            $Encode = new ReflectionMethod($AutoTLS3->Swaps, 'encode');
            $encWriteThrew = false;
            $encWriteRes = true;
            $HWrite = fopen('warnstream://write', 'r+b');
            try {
               $encWriteRes = $Encode->invoke($AutoTLS3->Swaps, $HWrite, str_repeat('b', 64));
            }
            catch (Throwable) {
               $encWriteThrew = true;
            }
            finally {
               is_resource($HWrite) && fclose($HWrite);
            }
            $encTruncThrew = false;
            $encTruncRes = true;
            $HTrunc = fopen('warnstream://trunc', 'r+b');
            try {
               $encTruncRes = $Encode->invoke($AutoTLS3->Swaps, $HTrunc, str_repeat('b', 64));
            }
            catch (Throwable) {
               $encTruncThrew = true;
            }
            finally {
               is_resource($HTrunc) && fclose($HTrunc);
            }
            stream_wrapper_unregister('warnstream');
            $results['tls3_encode'] = $encWriteThrew === false && $encWriteRes === false && $encTruncThrew === false && $encTruncRes === false;

            // AutoTLS::record() & AutoTLS::renew()
            $certDir3 = rtrim($AutoTLS3->Certificates->path, '/');
            $Record = new ReflectionMethod($AutoTLS3, 'record');
            chmod($certDir3, 0500);
            $recordRoThrew = false;
            try {
               $Record->invoke($AutoTLS3, 1, 'disk full');
            }
            catch (Throwable) {
               $recordRoThrew = true;
            }
            finally {
               chmod($certDir3, 0700);
            }
            $orderDir = "{$certDir3}/order.json";
            @unlink($orderDir);
            mkdir($orderDir, 0700);
            $recordRenameThrew = false;
            try {
               $Record->invoke($AutoTLS3, 2, 'rename collision');
            }
            catch (Throwable) {
               $recordRenameThrew = true;
            }
            $leakedOrderTmp = glob("{$certDir3}/order.json.*.tmp") ?: [];
            @rmdir($orderDir);
            $results['tls3_record'] = $recordRoThrew === false && $recordRenameThrew === false && $leakedOrderTmp === [];

            $lockedParent = "{$root}/locked-parent";
            mkdir($lockedParent, 0500);
            $AutoTLSUncreatable = new AutoTLS(
               domains: ['localhost'],
               email: 'tls3-mkdir@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: "{$lockedParent}/child/",
               port: $ReservePort(),
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $renewEx = null;
            try {
               $AutoTLSUncreatable->renew();
            }
            catch (Throwable $Throwable) {
               $renewEx = $Throwable;
            }
            finally {
               chmod($lockedParent, 0700);
            }
            $results['tls3_renew_mkdir'] = $renewEx instanceof RuntimeException && ($renewEx instanceof ErrorException) === false;

            // FS-1: Certificates::forge() & commit() rename collision throws RuntimeException with zero .tmp leaks
            $fs1Store = "{$root}/fs1/";
            $AutoTLSFs1 = new AutoTLS(
               domains: ['localhost'],
               email: 'fs1@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: $fs1Store,
               port: $ReservePort(),
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $fs1CertDir = rtrim($AutoTLSFs1->Certificates->path, '/');
            mkdir("{$fs1CertDir}/bootstrap.pem", 0700, true);
            $forgeRenameEx = null;
            try {
               $AutoTLSFs1->Certificates->forge(['localhost'], 2048);
            }
            catch (Throwable $Throwable) {
               $forgeRenameEx = $Throwable;
            }
            $fs1BootstrapTmp = glob("{$fs1CertDir}/bootstrap.pem.*.tmp") ?: [];
            @rmdir("{$fs1CertDir}/bootstrap.pem");

            mkdir("{$fs1CertDir}/current.json", 0700, true);
            $Commit = new ReflectionMethod($AutoTLSFs1->Certificates, 'commit');
            $commitRenameEx = null;
            try {
               $Commit->invoke($AutoTLSFs1->Certificates, ['generation' => 'x']);
            }
            catch (Throwable $Throwable) {
               $commitRenameEx = $Throwable;
            }
            $fs1ManifestTmp = glob("{$fs1CertDir}/current.json.*.tmp") ?: [];
            @rmdir("{$fs1CertDir}/current.json");
            $AutoTLSFs1->retire();
            $results['fs1_certificates_rename'] = $forgeRenameEx instanceof RuntimeException
               && ($forgeRenameEx instanceof ErrorException) === false
               && $fs1BootstrapTmp === []
               && $commitRenameEx instanceof RuntimeException
               && ($commitRenameEx instanceof ErrorException) === false
               && $fs1ManifestTmp === [];

            $AutoTLS3->retire();

            // # 2. TLS-13 fail-closed empty store
            $emptyStore = "{$root}/empty-ro/";
            mkdir($emptyStore, 0500);
            $emptyRefused = false;
            $EmptyServer = new HTTP_Server_CLI(Modes::Test);
            try {
               Challenges::configure(null);
               $EmptyServer->configure(new HTTP_Server_CLI\Configs(
                  host: '127.0.0.1',
                  port: $ReservePort(),
                  workers: 1,
                  AutoTLS: new AutoTLS(
                     domains: ['localhost'],
                     email: 'empty@bootgly.test',
                     directory: 'https://127.0.0.1:9/directory',
                     path: $emptyStore,
                     port: $ReservePort(),
                     options: ['verify_peer' => false],
                     allowPrivate: true
                  )
               ));
            }
            catch (RuntimeException) {
               $emptyRefused = true;
            }
            finally {
               chmod($emptyStore, 0700);
            }
            $results['tls13_empty_refused'] = $emptyRefused;

            // # 3. TLS-13 degraded start, convergence, retry(), TLS-15 real respawn (both branches),
            //      SEC-1/2, LIFE-1/2/3, CONC-1, TLS-20
            $store13 = "{$root}/tls13/";
            $AutoTLSSeed = new AutoTLS(
               domains: ['localhost'],
               email: 'tls13@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: $store13,
               port: $ReservePort(),
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $AutoTLSSeed->forge();
            $AutoTLSSeed->retire();
            if (is_dir("{$store13}swaps")) {
               $Remove("{$store13}swaps");
            }
            chmod(rtrim($store13, '/'), 0500);

            $port13 = $ReservePort();
            $gate13 = $ReservePort();
            @unlink($logFile);
            Challenges::configure(null);
            new ReflectionProperty(HTTP_Server_CLI::class, 'helperAckTimeout')->setValue(null, 30.0);
            $Server13 = new HTTP_Server_CLI(Modes::Test);
            try {
               $Server13->configure(new HTTP_Server_CLI\Configs(
                  host: '127.0.0.1',
                  port: $port13,
                  workers: 2,
                  AutoTLS: new AutoTLS(
                     domains: ['localhost'],
                     email: 'tls13@bootgly.test',
                     directory: 'https://127.0.0.1:9/directory',
                     path: $store13,
                     port: $gate13,
                     options: ['verify_peer' => false],
                     allowPrivate: true
                  )
               ));
               $Server13->on(
                  Events::RequestReceived,
                  static fn ($Request, Response $Response): Response => $Response->send('degraded-ok')
               );
               HTTP_Server_CLI::$Encoder = new Encoder_;

               $degradedStarted = $Server13->start();
               usleep(200000);
               $degradedTLS = $ProbeTLS($port13);
               $results['tls13_degraded_start'] = $degradedStarted === true
                  && $degradedTLS['ok'] === true
                  && $degradedTLS['cn'] === 'localhost';

               $SwapsDegradedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'swapsDegraded');
               $AppliedGenProp = new ReflectionProperty(HTTP_Server_CLI::class, 'appliedGeneration');
               $BootSnapshotProp = new ReflectionProperty(HTTP_Server_CLI::class, 'BootSnapshot');
               $WatchedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'watched');
               $CheckedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'checked');
               $PendingProp = new ReflectionProperty(HTTP_Server_CLI::class, 'PendingSnapshot');
               $FallbackProp = new ReflectionProperty(HTTP_Server_CLI::class, 'swapFallbackQueued');
               $AttemptsProp = new ReflectionProperty(HTTP_Server_CLI::class, 'pendingAttempts');
               $CredentialProp = new ReflectionProperty(TCP_Server_CLI::class, 'credential');
               $Supervise = new ReflectionMethod($Server13, 'supervise');
               $Tick = new ReflectionMethod($Server13, 'tick');
               $Exchange = new ReflectionMethod($Server13, 'exchange');
               $Activate = new ReflectionMethod($Server13, 'activate');
               $Retry = new ReflectionMethod($Server13, 'retry');

               // Pump manifest watch while unwritable -> still 1 error log line
               $WatchedProp->setValue($Server13, 0);
               $CheckedProp->setValue($Server13, time() + 3600);
               $Supervise->invoke($Server13);
               $logContent = (string) @file_get_contents($logFile);
               $results['tls13_log_once'] = substr_count($logContent, 'could not publish the swap rendezvous') === 1
                  && str_contains($logContent, "{$store13}swaps")
                  && $SwapsDegradedProp->getValue($Server13) === true
                  && $AppliedGenProp->getValue($Server13) === '';

               // Mend store & converge
               chmod(rtrim($store13, '/'), 0700);
               $WatchedProp->setValue($Server13, 0);
               $CheckedProp->setValue($Server13, time() + 3600);
               $Supervise->invoke($Server13);
               $healedConverged = false;
               $deadline = microtime(true) + 5.0;
               while (microtime(true) < $deadline) {
                  pcntl_signal_dispatch();
                  $Tick->invoke($Server13);
                  if ($AppliedGenProp->getValue($Server13) !== '' && $SwapsDegradedProp->getValue($Server13) === false) {
                     $healedConverged = true;
                     break;
                  }
                  usleep(50000);
               }
               $results['tls13_healed'] = $healedConverged;

               // retry() rules
               $Snap13 = $Server13->AutoTLS->snapshot();
               $ns13 = rtrim($Server13->AutoTLS->Swaps->path, '/');
               $savedRetries = HTTP_Server_CLI::$swapAckRetries;
               HTTP_Server_CLI::$swapAckRetries = 0;

               chmod($ns13, 0500);
               $PendingProp->setValue($Server13, $Snap13);
               $FallbackProp->setValue($Server13, false);
               $AttemptsProp->setValue($Server13, 0);
               $Retry->invoke($Server13, 'missing acknowledgements: 999999', false);
               $noFallbackWhenUnwritable = $PendingProp->getValue($Server13) === null
                  && $FallbackProp->getValue($Server13) === false
                  && $SwapsDegradedProp->getValue($Server13) === true;

               $PendingProp->setValue($Server13, $Snap13);
               $FallbackProp->setValue($Server13, false);
               $AttemptsProp->setValue($Server13, 0);
               $Retry->invoke($Server13, 'worker rejection: 999999', true);
               $fallbackOnReject = $FallbackProp->getValue($Server13) === true;

               chmod($ns13, 0700);
               $PendingProp->setValue($Server13, $Snap13);
               $FallbackProp->setValue($Server13, false);
               $AttemptsProp->setValue($Server13, 0);
               $Retry->invoke($Server13, 'missing acknowledgements: 999999', false);
               $fallbackWhenWritable = $FallbackProp->getValue($Server13) === true;
               $FallbackProp->setValue($Server13, false);
               $SwapsDegradedProp->setValue($Server13, false);
               HTTP_Server_CLI::$swapAckRetries = $savedRetries;
               $results['tls13_retry'] = $noFallbackWhenUnwritable && $fallbackOnReject && $fallbackWhenWritable;

               // # 4. TLS-15 real respawn (M10b normal worker branch + M10a inherited-artifact branch!)
               $desired15 = $Server13->AutoTLS->Swaps->fetch();
               $gen15 = (string) ($desired15['generation'] ?? '');
               $att15 = (string) ($desired15['attempt'] ?? '');
               $genBlocker = "{$ns13}/{$gen15}";
               $Remove($genBlocker);
               file_put_contents($genBlocker, 'blocked');

               $respawnNormalOk = false;
               $respawnInheritedOk = false;
               try {
                  // 4a. Normal branch: store valid, ACK write blocked at {$ns13}/{$gen15}
                  $PIDsBefore = $Server13->Process->Children->PIDs;
                  $dead = reset($PIDsBefore);
                  if (is_int($dead) && $dead > 1) {
                     posix_kill($dead, SIGKILL);
                     $deadline = microtime(true) + 5.0;
                     do {
                        pcntl_signal_dispatch();
                        $Tick->invoke($Server13);
                        $PIDsAfter = $Server13->Process->Children->PIDs;
                        $new = array_values(array_diff($PIDsAfter, $PIDsBefore));
                        if (count($PIDsAfter) === count($PIDsBefore) && $new !== []) {
                           usleep(350000);
                           pcntl_signal_dispatch();
                           $Tick->invoke($Server13);
                           $stillSame = array_values(array_diff($Server13->Process->Children->PIDs, $PIDsBefore)) === $new;
                           $acksNow = $Server13->AutoTLS->Swaps->collect($gen15, $att15);
                           $noAckWritten = isSet($acksNow[$new[0]]) === false;
                           $tlsNow = $ProbeTLS($port13);
                           $respawnNormalOk = $stillSame && $noAckWritten && $tlsNow['ok'] && $tlsNow['cn'] === 'localhost';
                           break;
                        }
                        usleep(50000);
                     } while (microtime(true) < $deadline);
                  }

                  // 4b. Inherited-artifact recovery branch (M10a): tamper store cert while ACK is STILL blocked!
                  $origCertBytes = (string) file_get_contents($Snap13->certificate);
                  try {
                     file_put_contents($Snap13->certificate, 'corrupted-pem');
                     $PIDsBefore2 = $Server13->Process->Children->PIDs;
                     $dead2 = reset($PIDsBefore2);
                     if (is_int($dead2) && $dead2 > 1) {
                        posix_kill($dead2, SIGKILL);
                        $deadline = microtime(true) + 5.0;
                        do {
                           pcntl_signal_dispatch();
                           $Tick->invoke($Server13);
                           $PIDsAfter2 = $Server13->Process->Children->PIDs;
                           $new2 = array_values(array_diff($PIDsAfter2, $PIDsBefore2));
                           if (count($PIDsAfter2) === count($PIDsBefore2) && $new2 !== []) {
                              usleep(350000);
                              pcntl_signal_dispatch();
                              $Tick->invoke($Server13);
                              $stillSame2 = array_values(array_diff($Server13->Process->Children->PIDs, $PIDsBefore2)) === $new2;
                              $acksNow2 = $Server13->AutoTLS->Swaps->collect($gen15, $att15);
                              $noAckWritten2 = isSet($acksNow2[$new2[0]]) === false;
                              $tlsNow2 = $ProbeTLS($port13);
                              $respawnInheritedOk = $stillSame2 && $noAckWritten2 && $tlsNow2['ok'] && $tlsNow2['cn'] === 'localhost';
                              break;
                           }
                           usleep(50000);
                        } while (microtime(true) < $deadline);
                     }
                  }
                  finally {
                     file_put_contents($Snap13->certificate, $origCertBytes);
                  }
               }
               finally {
                  @unlink($genBlocker);
               }
               $results['tls15_respawn_both'] = $respawnNormalOk && $respawnInheritedOk;

               // # 5. LIFE-1 (BootSnapshot tracks master replace() before complete()) & LIFE-3 (no 15s storm)
               [$leafG2, $keyG2] = $IssueCert('ca-v2.localhost', 'DNS:localhost,DNS:ca-v2.localhost');
               $Server13->AutoTLS->Certificates->install($leafG2, $keyG2, ['localhost']);
               $SnapG2 = $Server13->AutoTLS->snapshot(allowBootstrap: false);
               $Exchange->invoke($Server13);
               $BootAfterReplace = $BootSnapshotProp->getValue($Server13);
               $life1Ok = $SnapG2 !== null
                  && $BootAfterReplace !== null
                  && $BootAfterReplace->generation === $SnapG2->generation
                  && $BootAfterReplace->certificateHash === $SnapG2->certificateHash;

               // LIFE-3: simulate mid-swap degradation with matching request.json still readable on disk
               $PendingProp->setValue($Server13, null);
               $SwapsDegradedProp->setValue($Server13, true);
               $credBeforeStorm = $CredentialProp->getValue($Server13)['directory'] ?? '';
               chmod($ns13, 0500);
               $stormBlocked = true;
               try {
                  for ($i = 0; $i < 3; $i++) {
                     if ($Exchange->invoke($Server13) !== false || $PendingProp->getValue($Server13) !== null) {
                        $stormBlocked = false;
                     }
                  }
                  $credAfterStorm = $CredentialProp->getValue($Server13)['directory'] ?? '';
                  $stormBlocked = $stormBlocked && $credBeforeStorm !== '' && $credAfterStorm === $credBeforeStorm;
               }
               finally {
                  chmod($ns13, 0700);
               }
               $results['life1_and_life3'] = $life1Ok && $stormBlocked;

               // # 6. SEC-1 & R2-SEC-1: activate() and transact() refuse CA->bootstrap downgrade
               //      (both degraded appliedGeneration === '' and mid-swap appliedGeneration === bootGen)
               $manifest13 = "{$Server13->AutoTLS->Certificates->path}current.json";
               $savedManifest = (string) file_get_contents($manifest13);
               try {
                  @unlink($manifest13);
                  // Store now falls back to bootstrap.pem while BootSnapshot is CA-issued G2!
                  $downgradeActivateBlocked = $Activate->invoke($Server13, $Server13->AutoTLS) === false;

                  // R2-SEC-1 case 1: degraded CA-V2 (appliedGeneration === '') + writable swaps + unlinked current.json
                  $savedAppliedGen = $AppliedGenProp->getValue($Server13);
                  $AppliedGenProp->setValue($Server13, '');
                  $SwapsDegradedProp->setValue($Server13, false);
                  $PendingProp->setValue($Server13, null);
                  $downgradeTransactDegraded = $Exchange->invoke($Server13) === false
                     && $BootSnapshotProp->getValue($Server13)?->bootstrap === false;

                  // R2-SEC-1 case 2: mid-swap CA-V2 where appliedGeneration is still bootstrap's generation
                  $BootSnap = $Server13->AutoTLS->snapshot();
                  $AppliedGenProp->setValue($Server13, $BootSnap?->generation ?? '');
                  $downgradeTransactMidSwap = $Exchange->invoke($Server13) === false
                     && $BootSnapshotProp->getValue($Server13)?->bootstrap === false;

                  $AppliedGenProp->setValue($Server13, $savedAppliedGen);
               }
               finally {
                  file_put_contents($manifest13, $savedManifest);
               }
               $results['sec1_no_downgrade'] = $downgradeActivateBlocked
                  && $downgradeTransactDegraded
                  && $downgradeTransactMidSwap;

               // # 7. SEC-2 & LIFE-2: attest() fails closed without beacons (M8a/b), notify('D')/peek() works at FD >= 1024 (M13c/d)
               $Attest = new ReflectionMethod(TCP_Server_CLI::class, 'attest');
               $Notify = new ReflectionMethod(TCP_Server_CLI::class, 'notify');
               $Peek = new ReflectionMethod(TCP_Server_CLI::class, 'peek');
               $BeaconsProp = new ReflectionProperty(TCP_Server_CLI::class, 'Beacons');
               $BeaconProp = new ReflectionProperty(TCP_Server_CLI::class, 'Beacon');
               $WordsProp = new ReflectionProperty(TCP_Server_CLI::class, 'words');
               $GatedProp = new ReflectionProperty(TCP_Server_CLI::class, 'gated');

               $savedBeacons = $BeaconsProp->getValue($Server13);
               $savedWords = $WordsProp->getValue($Server13);
               $savedBeacon = $BeaconProp->getValue($Server13);
               $savedGated = $GatedProp->getValue();
               $DummyFds = [];
               $Pair = false;
               try {
                  // Missing beacons -> MUST fail closed (false)!
                  $BeaconsProp->setValue($Server13, []);
                  $WordsProp->setValue($Server13, []);
                  $attestMissingFalse = $Attest->invoke($Server13, [0 => 12345]) === false;
                  $WordsProp->setValue($Server13, [0 => '']);
                  $attestEmptyFalse = $Attest->invoke($Server13, [0 => 12345]) === false;
                  $WordsProp->setValue($Server13, [0 => '!']);
                  $attestBangTrue = $Attest->invoke($Server13, [0 => 12345]) === true;

                  // Push pair above FD 1024 when rlimit permits to prove LIFE-2 (no stream_select FD_SETSIZE cliff)
                  $rlimit = function_exists('posix_getrlimit') ? posix_getrlimit() : [];
                  $softNofile = is_int($rlimit['soft openfiles'] ?? null) ? $rlimit['soft openfiles'] : 1024;
                  if ($softNofile >= 1150) {
                     for ($f = 0; $f < 1040; $f++) {
                        $fd = @fopen('/dev/null', 'r');
                        if ($fd === false) {
                           break;
                        }
                        $DummyFds[] = $fd;
                     }
                  }
                  $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  $peekDOk = false;
                  $peekGOk = false;
                  if ($Pair !== false) {
                     $BeaconsProp->setValue($Server13, [0 => $Pair[0]]);
                     $BeaconProp->setValue($Server13, $Pair[1]);
                     $peekEmpty = $Peek->invoke($Server13) === '';
                     $Notify->invoke($Server13, 'D');
                     $peekDOk = $peekEmpty && str_contains($Peek->invoke($Server13), 'D');
                     $GatedProp->setValue(null, true);
                     $Notify->invoke($Server13, 'G');
                     $peekGOk = str_contains($Peek->invoke($Server13), 'G') && $GatedProp->getValue() === false;
                  }
               }
               finally {
                  if (is_array($Pair)) {
                     is_resource($Pair[0]) && fclose($Pair[0]);
                     is_resource($Pair[1]) && fclose($Pair[1]);
                  }
                  foreach ($DummyFds as $fd) {
                     is_resource($fd) && fclose($fd);
                  }
                  $BeaconsProp->setValue($Server13, $savedBeacons);
                  $WordsProp->setValue($Server13, $savedWords);
                  $BeaconProp->setValue($Server13, $savedBeacon);
                  $GatedProp->setValue(null, $savedGated);
               }
               $results['sec2_and_life2'] = $attestMissingFalse && $attestEmptyFalse && $attestBangTrue && $peekDOk && $peekGOk;

               // # 8. TLS-20 & CONC-1: master certifier backoff ladder + no unaccounting bottom waitpid
               $CertifierProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifier');
               $FailuresProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifierFailures');
               $RetryProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifierRetry');
               $HelperReadyProp = new ReflectionProperty(HTTP_Server_CLI::class, 'helperReady');

               $SpawnExit = static function (int $code, bool $kill = false) use ($WaitZombie): int {
                  $PID = pcntl_fork();
                  if ($PID === 0) {
                     if ($kill) {
                        posix_kill(posix_getpid(), SIGKILL);
                     }
                     exit($code);
                  }
                  $WaitZombie($PID);
                  return $PID;
               };

               // Make cert appear due (unlink current.json so check() is false)
               @unlink($manifest13);
               $HelperReadyProp->setValue($Server13, true);
               $FailuresProp->setValue($Server13, 0);
               $RetryProp->setValue($Server13, 0);
               $WatchedProp->setValue($Server13, time() + 3600);

               $expectedDelays = [60, 300, 900, 3600, 21600, 21600];
               $ladderOk = true;
               $gatedForkOk = true;
               foreach ($expectedDelays as $step => $expectedDelay) {
                  $nowBefore = time();
                  $childPID = $SpawnExit(1, $step === 0);
                  $CertifierProp->setValue($Server13, $childPID);
                  $CheckedProp->setValue($Server13, 0);
                  $Supervise->invoke($Server13);

                  $failures = $FailuresProp->getValue($Server13);
                  $retryAt = $RetryProp->getValue($Server13);
                  if (
                     $Server13->certifier !== 0
                     || $failures !== $step + 1
                     || $retryAt < $nowBefore + $expectedDelay
                     || $retryAt > $nowBefore + $expectedDelay + 5
                  ) {
                     $ladderOk = false;
                  }
                  $CheckedProp->setValue($Server13, 0);
                  $Supervise->invoke($Server13);
                  if ($Server13->certifier !== 0) {
                     $gatedForkOk = false;
                  }
               }

               $okChild = $SpawnExit(0);
               $CertifierProp->setValue($Server13, $okChild);
               $CheckedProp->setValue($Server13, time() + 3600);
               $Supervise->invoke($Server13);
               $resetOnZero = $Server13->certifier === 0
                  && $FailuresProp->getValue($Server13) === 0
                  && $RetryProp->getValue($Server13) === 0;

               // CONC-1: a certifier that exits MID-supervise() (alive at top waitpid, dead before certify())
               // must NOT be reaped without backoff accounting or replaced immediately (kills CONC-1 mutant!)
               $midChild = pcntl_fork();
               if ($midChild === 0) {
                  usleep(120000);
                  exit(1);
               }
               $AutoTLSProp = new ReflectionProperty(HTTP_Server_CLI::class, 'AutoTLS');
               $OrigAutoTLS = $AutoTLSProp->getValue($Server13);
               $SlowAutoTLS = new class (
                  $OrigAutoTLS->domains,
                  $OrigAutoTLS->email,
                  $OrigAutoTLS->directory,
                  $OrigAutoTLS->path,
                  $OrigAutoTLS->port,
                  $OrigAutoTLS->options,
                  $midChild,
                  $WaitZombie
               ) extends AutoTLS {
                  private int $watchPid;
                  private Closure $waitFn;

                  public function __construct (
                     array $domains,
                     string $email,
                     string $directory,
                     string $path,
                     int $port,
                     array $options,
                     int $watchPid,
                     Closure $waitFn
                  )
                  {
                     parent::__construct(
                        domains: $domains,
                        email: $email,
                        directory: $directory,
                        path: $path,
                        port: $port,
                        options: $options,
                        allowPrivate: true
                     );
                     $this->watchPid = $watchPid;
                     $this->waitFn = $waitFn;
                  }

                  public function snapshot (null|string $generation = null, bool $allowBootstrap = true): null|CertificateSnapshot
                  {
                     ($this->waitFn)($this->watchPid);
                     return parent::snapshot($generation, $allowBootstrap);
                  }
               };
               $AutoTLSProp->setValue($Server13, $SlowAutoTLS);
               $CertifierProp->setValue($Server13, $midChild);
               $WatchedProp->setValue($Server13, 0);
               $CheckedProp->setValue($Server13, 0);
               $Supervise->invoke($Server13);
               $AutoTLSProp->setValue($Server13, $OrigAutoTLS);
               $SlowAutoTLS->retire();
               $keptSameCertifier = $Server13->certifier === $midChild && $FailuresProp->getValue($Server13) === 0;
               $WaitZombie($midChild);
               $WatchedProp->setValue($Server13, time() + 3600);
               $CheckedProp->setValue($Server13, 0);
               $Supervise->invoke($Server13);
               $accountedNextTick = $Server13->certifier === 0
                  && $FailuresProp->getValue($Server13) === 1
                  && $RetryProp->getValue($Server13) >= time() + 55;
               $results['tls20_and_conc1'] = $ladderOk && $gatedForkOk && $resetOnZero && $keptSameCertifier && $accountedNextTick;

               // # 9. M13c/M13d end-to-end: deferred root-like degraded startup where workers inherit
               //      swapsDegraded=false and rely on ready()'s notify('D') -> wire()'s peek() 'D'
               $storeDeferred = "{$root}/tls13-deferred/";
               $SeedDef = new AutoTLS(
                  domains: ['localhost'],
                  email: 'def@bootgly.test',
                  directory: 'https://127.0.0.1:9/directory',
                  path: $storeDeferred,
                  port: $ReservePort(),
                  options: ['verify_peer' => false],
                  allowPrivate: true
               );
               $SeedDef->forge();
               $SeedDef->retire();
               if (is_dir("{$storeDeferred}swaps")) {
                  $Remove("{$storeDeferred}swaps");
               }
               chmod(rtrim($storeDeferred, '/'), 0500);
               $portDef = $ReservePort();
               $gateDef = $ReservePort();
               $DeferredServer = new class (Modes::Test) extends HTTP_Server_CLI {
                  protected function booting (): void
                  {
                     // Simulate privileged launch where swapsDegraded is unknown pre-fork
                     new ReflectionProperty(HTTP_Server_CLI::class, 'swapsDegraded')->setValue($this, false);
                     parent::booting();
                  }
               };
               $deferredOk = false;
               try {
                  $DeferredServer->configure(new HTTP_Server_CLI\Configs(
                     host: '127.0.0.1',
                     port: $portDef,
                     workers: 2,
                     AutoTLS: new AutoTLS(
                        domains: ['localhost'],
                        email: 'def@bootgly.test',
                        directory: 'https://127.0.0.1:9/directory',
                        path: $storeDeferred,
                        port: $gateDef,
                        options: ['verify_peer' => false],
                        allowPrivate: true
                     )
                  ));
                  $DeferredServer->on(
                     Events::RequestReceived,
                     static fn ($Request, Response $Response): Response => $Response->send('deferred-d-ok')
                  );
                  $t0 = microtime(true);
                  $defStarted = $DeferredServer->start();
                  $defElapsed = microtime(true) - $t0;
                  usleep(150000);
                  $defTLS = $ProbeTLS($portDef);
                  $deferredOk = $defStarted === true && $defElapsed < 4.0 && $defTLS['ok'] === true && $defTLS['cn'] === 'localhost';
               }
               finally {
                  chmod(rtrim($storeDeferred, '/'), 0700);
                  $StopServer($DeferredServer);
               }
               $results['m13_deferred_notify_peek'] = $deferredOk;
            }
            finally {
               chmod(rtrim($store13, '/'), 0700);
               $StopServer($Server13);
               Challenges::configure(null);
            }

            echo 'MAIN ' . json_encode($results) . "\n";
            PHP;

         $mainRun = $RunChild(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $mainScript, '--', BOOTGLY_ROOT_DIR . 'autoboot.php', $root],
            timeout: 45.0
         );
         $mainData = preg_match('/^MAIN (.+)$/m', $mainRun['output'], $mainMatch) === 1
            ? json_decode($mainMatch[1], true)
            : null;
         $mainDiag = "exit={$mainRun['exit']} out=" . substr(trim($mainRun['output']), 0, 300);

         yield assert(
            assertion: $mainRun['exit'] === 0 && is_array($mainData),
            description: "isolated Auto-TLS resilience harness ran cleanly ({$mainDiag})"
         );

         $mainAssertions = [
            'tls3_setup' => 'TLS-3 setup: healthy AutoTLS store creates snapshot, request and writable probe',
            'tls3_ro' => 'TLS-3: unwritable swaps store degrades cleanly without ErrorException (probe=false, request=null, complete=false)',
            'tls3_rename' => 'TLS-3: Swaps::write() rename collision returns null without ErrorException and leaves zero .tmp files',
            'tls3_encode' => 'TLS-3: Swaps::encode() suppresses fwrite/ftruncate warnings without ErrorException',
            'tls3_record' => 'TLS-3/TLS-20: AutoTLS::record() degrades cleanly without ErrorException or .tmp leaks',
            'tls3_renew_mkdir' => 'TLS-3: AutoTLS::renew() raises contracted RuntimeException instead of bare mkdir ErrorException',
            'fs1_certificates_rename' => 'TLS-3/FS-1: Certificates::forge() and commit() suppress rename errors and leave zero .tmp private keys',
            'tls13_empty_refused' => 'TLS-13 fail-closed: unwritable store with no valid certificate still refuses startup',
            'tls13_degraded_start' => 'TLS-13: Auto-TLS server with valid certificate starts degraded and serves HTTPS when swaps/ is unwritable',
            'tls13_log_once' => 'TLS-13: degraded start logs exactly one error naming {path}swaps and leaves appliedGeneration unset',
            'tls13_healed' => 'TLS-13: 15 s manifest watch publishes and converges once the store becomes writable',
            'tls13_retry' => 'TLS-13: retry() suppresses SIGUSR2 fallback on unwritable swaps/ while preserving it on explicit rejection or writable store',
            'tls15_respawn_both' => 'TLS-15: replacement worker activates and serves without crash-looping while ACK writes fail (both normal and inherited-artifact recovery branches)',
            'life1_and_life3' => 'TLS-13/LIFE-1/LIFE-3: BootSnapshot tracks master replace() and degraded watch probes before re-sealing/signaling',
            'sec1_no_downgrade' => 'TLS-13/SEC-1/R2-SEC-1: activate() and transact() refuse CA-to-bootstrap downgrade across degraded and mid-swap states',
            'sec2_and_life2' => 'TLS-13/SEC-2/LIFE-2: attest() fails closed without beacons and peek() reads D/G directly above FD 1024',
            'tls20_and_conc1' => 'TLS-20/CONC-1: master certifier backoff enforces 60s -> 5m -> 15m -> 1h -> 6h ladder, resets on exit 0, and never drops mid-tick exit status',
            'm13_deferred_notify_peek' => 'TLS-13/M13c-d: deferred degraded boot wakes workers via ready() notify(D) -> wire() peek(D) within barrier'
         ];
         foreach ($mainAssertions as $key => $description) {
            yield assert(
               assertion: is_array($mainData) && ($mainData[$key] ?? false) === true,
               description: $description
            );
         }

         // ================================================================
         // # Child 2: TLS-16 — TMPDIR unwritable (seal/persist/reload preflight)
         // ================================================================
         $tls16Tmp = "{$root}/tls16-tmp";
         $tls16Storage = "{$root}/tls16-storage";
         mkdir($tls16Tmp, 0700);
         mkdir($tls16Storage, 0700);
         $tls16Script = <<<'PHP'
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Handlers;
            use Bootgly\ACI\Logs\Handlers\File;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;

            [, $autoboot, $storage, $tmpDir] = $argv;
            define('BOOTGLY_STORAGE_BASE', $storage);
            require $autoboot;

            Display::show(Display::NONE);
            $log = "{$storage}/tls16.log";
            Logger::$Sinks = new Handlers;
            Logger::$Sinks->push(new File($log));

            $AutoTLS = new AutoTLS(
               domains: ['localhost'],
               email: 'tls16@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: "{$storage}/autotls/",
               port: 18698,
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $AutoTLS->forge();
            $Snap = $AutoTLS->snapshot();
            $secure = ($Snap?->secure() ?? []) + ['verify_peer' => false, 'verify_peer_name' => false];

            $Server = new HTTP_Server_CLI(Modes::Test);
            $Server->configure(new HTTP_Server_CLI\Configs(
               host: '127.0.0.1',
               port: 18699,
               workers: 1,
               secure: $secure
            ));
            $swapped = $Server->swap($secure);

            chmod($tmpDir, 0500);
            $Seal = new ReflectionMethod(TCP_Server_CLI::class, 'seal');
            $Release = new ReflectionMethod(TCP_Server_CLI::class, 'release');
            $Persist = new ReflectionMethod(TCP_Server_CLI::class, 'persist');
            $Reload = new ReflectionMethod(TCP_Server_CLI::class, 'reload');
            $ArgvProp = new ReflectionProperty(TCP_Server_CLI::class, 'argv');

            // 1) Item 6: when TMPDIR is unwritable but /dev/shm is available, seal() falls back to /dev/shm
            $fallbackOk = true;
            if (is_dir('/dev/shm') && is_writable('/dev/shm')) {
               $fb = $Seal->invoke($Server, $secure, null);
               $fallbackOk = is_array($fb) && str_starts_with($fb['credential']['directory'], '/dev/shm/bootgly-tls-');
               if (is_array($fb)) {
                  $Release->invoke($Server, $fb['credential']);
               }
            }

            // 2) TLS-16: when ALL candidate temporary directories are unwritable, seal()/persist() degrade
            //    without ErrorException and reload() aborts before touching workers naming tried dirs
            $LockedServer = new class (Modes::Test, $tmpDir) extends HTTP_Server_CLI {
               public static string $onlyShelf = '';

               public function __construct (Modes $Mode, string $shelf)
               {
                  self::$onlyShelf = $shelf;
                  parent::__construct($Mode);
               }

               protected static function shelve (): array
               {
                  return [self::$onlyShelf];
               }
            };
            chmod($tmpDir, 0700);
            $LockedServer->configure(new HTTP_Server_CLI\Configs(
               host: '127.0.0.1',
               port: 18699,
               workers: 1,
               secure: $secure
            ));
            $lockedSwapped = $LockedServer->swap($secure);
            chmod($tmpDir, 0500);

            $sealThrew = false;
            $sealResult = 'unset';
            try {
               $sealResult = $Seal->invoke($LockedServer, $secure, null);
            }
            catch (Throwable) {
               $sealThrew = true;
            }

            $persistThrew = false;
            $persistResult = 'unset';
            try {
               $persistResult = $Persist->invoke($LockedServer, "{$tmpDir}/cert.pem", 'data');
            }
            catch (Throwable) {
               $persistThrew = true;
            }

            $reloadThrew = false;
            $reloadAborted = false;
            try {
               $ArgvProp->setValue(null, [$autoboot]);
               $Reload->invoke($LockedServer);
               $reloadLog = (string) @file_get_contents($log);
               $reloadAborted = $LockedServer->Process->reloading === false
                  && str_contains($reloadLog, 'Reload aborted: could not seal the active TLS credential')
                  && str_contains($reloadLog, $tmpDir);
            }
            catch (Throwable) {
               $reloadThrew = true;
            }
            finally {
               chmod($tmpDir, 0700);
               $AutoTLS->retire();
            }

            echo 'TLS16 ' . json_encode([
               'ok' => $swapped && $lockedSwapped && $fallbackOk
                  && $sealThrew === false && $sealResult === null
                  && $persistThrew === false && $persistResult === false
                  && $reloadThrew === false && $reloadAborted
            ]) . "\n";
            PHP;

         $tls16Run = $RunChild(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $tls16Script, '--', BOOTGLY_ROOT_DIR . 'autoboot.php', $tls16Storage, $tls16Tmp],
            env: ['TMPDIR' => $tls16Tmp]
         );
         $tls16Data = preg_match('/^TLS16 (.+)$/m', $tls16Run['output'], $tls16Match) === 1
            ? json_decode($tls16Match[1], true)
            : null;
         yield assert(
            assertion: $tls16Run['exit'] === 0 && is_array($tls16Data) && ($tls16Data['ok'] ?? false) === true,
            description: 'TLS-16: seal()/persist() degrade without ErrorException and reload() aborts before touching workers when TMPDIR is unwritable'
         );

         // ================================================================
         // # Child 3: Real fwrite EFBIG suppression under `ulimit -S -f 0`
         //   (kills M2c Swaps::write, M4c Certificates::write, M5a AutoTLS::record, M6c TCP_Server_CLI::persist)
         // ================================================================
         $efbigStorage = "{$root}/efbig-storage";
         mkdir($efbigStorage, 0700);
         $efbigSeed = <<<'PHP'
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;

            [, $autoboot, $storage] = $argv;
            define('BOOTGLY_STORAGE_BASE', $storage);
            require $autoboot;

            $AutoTLS = new AutoTLS(
               domains: ['localhost'],
               email: 'efbig@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: "{$storage}/autotls/",
               port: 18697,
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $AutoTLS->forge();
            $Snap = $AutoTLS->snapshot();
            if ($Snap !== null) {
               $AutoTLS->Swaps->request($Snap);
            }
            echo 'SEED ' . json_encode([
               'instance' => $AutoTLS->instance,
               'certDir' => $AutoTLS->Certificates->path
            ]) . "\n";
            PHP;
         $seedRun = $RunChild([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $efbigSeed, '--', BOOTGLY_ROOT_DIR . 'autoboot.php', $efbigStorage]);
         $seedData = preg_match('/^SEED (.+)$/m', $seedRun['output'], $seedMatch) === 1
            ? json_decode($seedMatch[1], true)
            : null;

         $efbigScript = <<<'PHP'
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;

            [, $autoboot, $storage, $certDir] = $argv;
            define('BOOTGLY_STORAGE_BASE', $storage);
            require $autoboot;

            $AutoTLS = new AutoTLS(
               domains: ['localhost'],
               email: 'efbig@bootgly.test',
               directory: 'https://127.0.0.1:9/directory',
               path: "{$storage}/autotls/",
               port: 18697,
               options: ['verify_peer' => false],
               allowPrivate: true
            );
            $Snap = $AutoTLS->snapshot();

            // 1. Swaps::write() -> false without ErrorException (M2c)
            $SwapsWrite = new ReflectionMethod($AutoTLS->Swaps, 'write');
            $swapsFile = "{$AutoTLS->Swaps->path}efbig.json";
            $swapsThrew = false;
            $swapsRes = true;
            // Create namespace dir while still able to enter? No, point directly to an existing writable dir via Swaps::request/write
            $nsPath = glob("{$storage}/autotls/swaps/*/request.json")[0] ?? '';
            $swapsOk = false;
            if ($nsPath !== '') {
               $existingNs = basename(dirname($nsPath));
               $Swaps2 = new Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Swaps("{$storage}/autotls/swaps/", $existingNs);
               $SwapsWrite2 = new ReflectionMethod($Swaps2, 'write');
               try {
                  $swapsRes = $SwapsWrite2->invoke($Swaps2, dirname($nsPath) . '/efbig-test.json', ['payload' => str_repeat('x', 200)]);
               }
               catch (Throwable) {
                  $swapsThrew = true;
               }
               $swapsTmp = glob(dirname($nsPath) . '/efbig-test.json.*.tmp') ?: [];
               $swapsOk = $swapsThrew === false && $swapsRes === false && $swapsTmp === [];
            }

            // 2. Certificates::write() -> throws RuntimeException, NOT ErrorException (M4c)
            $CertWrite = new ReflectionMethod($AutoTLS->Certificates, 'write');
            $certEx = null;
            $certTarget = "{$certDir}efbig-cert.pem";
            try {
               $CertWrite->invoke($AutoTLS->Certificates, $certTarget, str_repeat('c', 200), 0600);
            }
            catch (Throwable $Throwable) {
               $certEx = $Throwable;
            }
            $certOk = $certEx instanceof RuntimeException
               && ($certEx instanceof ErrorException) === false
               && is_file($certTarget) === false;

            // 3. AutoTLS::record() -> degrades without ErrorException or .tmp leak (M5a)
            $Record = new ReflectionMethod($AutoTLS, 'record');
            $recThrew = false;
            try {
               $Record->invoke($AutoTLS, 1, 'efbig test');
            }
            catch (Throwable) {
               $recThrew = true;
            }
            $recTmp = glob("{$certDir}order.json.*.tmp") ?: [];
            $recOk = $recThrew === false && $recTmp === [];

            // 4. TCP_Server_CLI::persist() -> false without ErrorException or file leak (M6c)
            $Server = new HTTP_Server_CLI(Modes::Test);
            $Persist = new ReflectionMethod(TCP_Server_CLI::class, 'persist');
            $persistTarget = "{$storage}/efbig-persist.pem";
            $persistThrew = false;
            $persistRes = true;
            try {
               $persistRes = $Persist->invoke($Server, $persistTarget, str_repeat('p', 200));
            }
            catch (Throwable) {
               $persistThrew = true;
            }
            $persistOk = $persistThrew === false && $persistRes === false && is_file($persistTarget) === false;

            echo 'EFBIG ' . json_encode([
               'ok' => $swapsOk && $certOk && $recOk && $persistOk,
               'swapsOk' => $swapsOk,
               'certOk' => $certOk,
               'recOk' => $recOk,
               'persistOk' => $persistOk
            ]) . "\n";
            PHP;

         $efbigScriptFile = "{$root}/efbig.php";
         file_put_contents($efbigScriptFile, "<?php\n{$efbigScript}");
         $efbigCmd = sprintf(
            'trap "" XFSZ; ulimit -S -f 0; exec %s -d opcache.jit=0 %s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($efbigScriptFile),
            escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php'),
            escapeshellarg($efbigStorage),
            escapeshellarg((string) ($seedData['certDir'] ?? ''))
         );
         $efbigRun = $RunChild(['sh', '-c', $efbigCmd]);
         $efbigData = preg_match('/^EFBIG (.+)$/m', $efbigRun['output'], $efbigMatch) === 1
            ? json_decode($efbigMatch[1], true)
            : null;
         yield assert(
            assertion: $efbigRun['exit'] === 0 && is_array($efbigData) && ($efbigData['ok'] ?? false) === true,
            description: 'TLS-3/TLS-16/TLS-20: real EFBIG (ulimit -S -f 0) fwrite failures degrade cleanly across Swaps, Certificates, AutoTLS and TCP_Server_CLI'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
