<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\ACME_Swap;


use const OPENSSL_KEYTYPE_RSA;
use const SIGKILL;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function gmdate;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function mkdir;
use function openssl_csr_export;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function preg_match;
use function random_bytes;
use function rmdir;
use function str_contains;
use function substr_count;
use function sys_get_temp_dir;
use function time;
use function unlink;
use function usleep;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;


return new Test(
   description: 'ACME(supervise): proportional renewal scheduling, threshold clamp warning (Item 21 / TLS-19), and in-memory backoff logging (Item 52)',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-supervise-res-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir($root, 0700, true);

      $Clean = static function (string $dir): void {
         if (is_dir($dir) === false) {
            return;
         }
         $Iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
         );
         foreach ($Iterator as $Entry) {
            $Entry->isDir() ? @rmdir($Entry->getPathname()) : @unlink($Entry->getPathname());
         }
         @rmdir($dir);
      };

      $WaitZombie = static function (int $PID): void {
         for ($i = 0; $i < 100; $i++) {
            $stat = @file_get_contents("/proc/{$PID}/status");
            if (is_string($stat) === false || preg_match('/^State:\s+Z/m', $stat) === 1) {
               return;
            }
            usleep(10000);
         }
      };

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

      // ! Local OpenSSL CA for arbitrary exact notBefore/notAfter certs
      $caDir = "{$root}/ca";
      mkdir("{$caDir}/newcerts", 0700, true);
      file_put_contents("{$caDir}/index.txt", '');
      file_put_contents("{$caDir}/serial", "1000\n");
      $caConf = "{$caDir}/ca.cnf";
      file_put_contents($caConf, <<<INI
[ca]
default_ca = CA_default
[CA_default]
dir = {$caDir}
database = {$caDir}/index.txt
new_certs_dir = {$caDir}/newcerts
serial = {$caDir}/serial
certificate = {$caDir}/ca.pem
private_key = {$caDir}/ca.key
default_md = sha256
policy = policy_any
x509_extensions = v3_ext
unique_subject = no
[policy_any]
commonName = supplied
[req]
distinguished_name = dn
[dn]
[v3_ext]
subjectAltName = DNS:localhost
INI);

      $CAKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CAReq = openssl_csr_new(['commonName' => 'Supervise Test CA'], $CAKey, ['digest_alg' => 'sha256', 'config' => $caConf]);
      $CACert = openssl_csr_sign($CAReq, null, $CAKey, 365, ['digest_alg' => 'sha256', 'config' => $caConf]);
      $caCertPEM = '';
      $caKeyPEM = '';
      openssl_x509_export($CACert, $caCertPEM);
      openssl_pkey_export($CAKey, $caKeyPEM);
      file_put_contents("{$caDir}/ca.pem", $caCertPEM);
      file_put_contents("{$caDir}/ca.key", $caKeyPEM);

      $MintCert = static function (int $startTs, int $endTs) use ($caDir, $caConf): array {
         $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         $Req = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256', 'config' => $caConf]);
         $csrPEM = '';
         $keyPEM = '';
         openssl_csr_export($Req, $csrPEM);
         openssl_pkey_export($Key, $keyPEM);

         $id = bin2hex(random_bytes(4));
         $csrFile = "{$caDir}/req-{$id}.csr";
         $outFile = "{$caDir}/cert-{$id}.pem";
         file_put_contents($csrFile, $csrPEM);

         $startStr = gmdate('YmdHis', $startTs) . 'Z';
         $endStr = gmdate('YmdHis', $endTs) . 'Z';
         exec(
            'openssl ca -batch -notext'
               . ' -config ' . escapeshellarg($caConf)
               . ' -startdate ' . escapeshellarg($startStr)
               . ' -enddate ' . escapeshellarg($endStr)
               . ' -in ' . escapeshellarg($csrFile)
               . ' -out ' . escapeshellarg($outFile)
               . ' 2>/dev/null',
            $output,
            $code
         );
         $certPEM = $code === 0 && is_file($outFile) ? (string) file_get_contents($outFile) : '';

         return [$certPEM, $keyPEM];
      };

      $savedDisplay = Display::$segments;
      $SavedSinks = Logger::$Sinks;
      $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
      $logFile = "{$root}/supervise.log";
      Display::show(Display::NONE);
      Logger::$Sinks = new Handlers;
      Logger::$Sinks->push(new File($logFile));

      $Supervise = new ReflectionMethod(HTTP_Server_CLI::class, 'supervise');
      $WatchedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'watched');
      $CheckedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'checked');
      $HelperReadyProp = new ReflectionProperty(HTTP_Server_CLI::class, 'helperReady');
      $CertifierProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifier');
      $FailuresProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifierFailures');
      $RetryProp = new ReflectionProperty(HTTP_Server_CLI::class, 'certifierRetry');
      $UnpersistedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'backoffUnpersisted');
      $AnnouncedProp = new ReflectionProperty(HTTP_Server_CLI::class, 'announced');

      try {
         $now = time();

         // # 1. Item 21 / TLS-19: 6-day cert with default threshold never forks and never warns
         [$cert6d, $key6d] = $MintCert($now - 60, $now + 6 * 86400 - 60);
         $Auto6Def = new AutoTLS(
            domains: ['localhost'],
            email: 'sup6@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls6-def/",
            port: 18260,
            verify: false,
            allowPrivate: true
         );
         $Auto6Def->Certificates->install($cert6d, $key6d, ['localhost']);

         $Server6Def = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server6Def->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $Auto6Def));
         $WatchedProp->setValue($Server6Def, $now + 3600);
         $CheckedProp->setValue($Server6Def, 0);
         $HelperReadyProp->setValue($Server6Def, true);
         @unlink($logFile);

         $Supervise->invoke($Server6Def);
         $checked6Def = $CheckedProp->getValue($Server6Def);
         $log6Def = (string) @file_get_contents($logFile);

         yield assert(
            assertion: $Server6Def->certifier === 0
               && is_int($checked6Def)
               && $checked6Def >= $now + 43195
               && $checked6Def <= $now + 43205
               && str_contains($log6Def, 'clamping renewal window') === false,
            description: 'supervise() on a fresh 6-day cert (default threshold) schedules next check at 12h without forking or warning'
         );
         $Auto6Def->retire();

         // # 2. TLS-19: short-lived 6-hour cert (due in 4h < 12h) wakes at earlier due time, not 12h
         [$cert6h, $key6h] = $MintCert($now - 60, $now + 6 * 3600 - 60);
         $Auto6h = new AutoTLS(
            domains: ['localhost'],
            email: 'sup6h@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls6h/",
            port: 18261,
            verify: false,
            allowPrivate: true
         );
         $Auto6h->Certificates->install($cert6h, $key6h, ['localhost']);
         $expected6h = $Auto6h->schedule();

         $Server6h = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server6h->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $Auto6h));
         $WatchedProp->setValue($Server6h, $now + 3600);
         $CheckedProp->setValue($Server6h, 0);
         $HelperReadyProp->setValue($Server6h, true);

         $Supervise->invoke($Server6h);
         $checked6h = $CheckedProp->getValue($Server6h);

         yield assert(
            assertion: $Server6h->certifier === 0
               && $expected6h !== null
               && $checked6h === $expected6h['due']
               && $checked6h < $now + 43200,
            description: 'supervise() on a 6-hour cert schedules the next check at the earlier due time (4h) instead of 12h'
         );
         $Auto6h->retire();

         // # 3. TLS-19: 6-day cert with explicit threshold: 30 clamps, logs warning ONCE per generation, and does not fork
         $Auto6Exp = new AutoTLS(
            domains: ['localhost'],
            email: 'sup6exp@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls6-exp/",
            threshold: 30,
            port: 18262,
            verify: false,
            allowPrivate: true
         );
         $Auto6Exp->Certificates->install($cert6d, $key6d, ['localhost']);

         $Server6Exp = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server6Exp->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $Auto6Exp));
         $WatchedProp->setValue($Server6Exp, $now + 3600);
         $CheckedProp->setValue($Server6Exp, 0);
         $HelperReadyProp->setValue($Server6Exp, true);
         @unlink($logFile);

         $Supervise->invoke($Server6Exp);
         // Second tick with checked reset must NOT spam a duplicate warning
         $CheckedProp->setValue($Server6Exp, 0);
         $Supervise->invoke($Server6Exp);
         $log6Exp = (string) @file_get_contents($logFile);

         yield assert(
            assertion: $Server6Exp->certifier === 0
               && substr_count($log6Exp, 'configured threshold (30d) is >= certificate lifetime') === 1
               && str_contains($log6Exp, 'clamping renewal window to 48h'),
            description: 'supervise() with explicit threshold: 30 on a 6-day cert logs the clamp warning once and does not loop'
         );
         $Auto6Exp->retire();

         // # 4a. Item 52: full-disk non-zero certifier exit without persisted order.json logs `backoff could not be persisted to disk` once
         $Auto52 = new AutoTLS(
            domains: ['localhost'],
            email: 'sup52@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls52/",
            port: 18263,
            verify: false,
            allowPrivate: true
         );
         $Auto52->forge(); // bootstrap only — issuance is due, no order.json exists

         $Server52 = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server52->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $Auto52));
         $WatchedProp->setValue($Server52, $now + 3600);
         $HelperReadyProp->setValue($Server52, true);
         @unlink($logFile);

         // Simulate certifier exiting non-zero (disk full / unwritable order.json) while $checked is still in the future (60s window!)
         $failedExitPID = $SpawnExit(1);
         $CertifierProp->setValue($Server52, $failedExitPID);
         $CheckedProp->setValue($Server52, $now + 60);

         $Supervise->invoke($Server52);
         $logAfterExitReap = (string) @file_get_contents($logFile);
         $retryAtExit = $RetryProp->getValue($Server52);

         // Subsequent tick when $checked reaches 0 while still inside certifierRetry must NOT duplicate the log or fork
         $CheckedProp->setValue($Server52, 0);
         $Supervise->invoke($Server52);
         $logAfterExitWait = (string) @file_get_contents($logFile);

         yield assert(
            assertion: $Server52->certifier === 0
               && $FailuresProp->getValue($Server52) === 1
               && is_int($retryAtExit) && $retryAtExit >= $now + 55
               && substr_count($logAfterExitReap, 'Auto-TLS: issuance waiting until ') === 1
               && str_contains($logAfterExitReap, 'backoff could not be persisted to disk')
               && str_contains($logAfterExitReap, 'killed by signal') === false
               && substr_count($logAfterExitWait, 'Auto-TLS: issuance waiting until ') === 1,
            description: 'Item 52: non-zero certifier exit without persisted order.json immediately logs in-memory `backoff could not be persisted to disk` once without duplicating or forking'
         );

         // # 4b. Item 64 (TLS-23): certifier terminated by a signal (SIGKILL / OOM) logs `the certifier was killed by signal 9`
         //   instead of blaming disk persistence, and a later normal exit(1) clears the signal cause back to disk persistence.
         @unlink($logFile);
         $FailuresProp->setValue($Server52, 0);
         $RetryProp->setValue($Server52, 0);
         $UnpersistedProp->setValue($Server52, false);
         $AnnouncedProp->setValue($Server52, 0);
         $killedPID = $SpawnExit(1, kill: true);
         $CertifierProp->setValue($Server52, $killedPID);
         $CheckedProp->setValue($Server52, $now + 60);

         $Supervise->invoke($Server52);
         $logAfterKillReap = (string) @file_get_contents($logFile);
         $retryAtKill = $RetryProp->getValue($Server52);

         // Subsequent tick while still inside certifierRetry must NOT duplicate the signal log or fork
         $CheckedProp->setValue($Server52, 0);
         $Supervise->invoke($Server52);
         $logAfterKillWait = (string) @file_get_contents($logFile);

         // A subsequent non-zero exit (without signal) must report disk persistence again, never stale signal 9
         @unlink($logFile);
         $nextExitPID = $SpawnExit(1);
         $CertifierProp->setValue($Server52, $nextExitPID);
         $CheckedProp->setValue($Server52, $now + 60);
         $Supervise->invoke($Server52);
         $logAfterRecoveryExit = (string) @file_get_contents($logFile);

         // # 4c. Item 64 deferred-announcement path (line 4165): certifier killed while a long-lived
         //   cert is not yet due (reap suppresses log), then announced once a due cert is present
         //   inside the in-memory retry window (zero wall-clock race, unconditional assertion).
         $nowDef = time();
         [$certDue, $keyDue] = $MintCert($nowDef - 3600, $nowDef + 60);
         $AutoDef = new AutoTLS(
            domains: ['localhost'],
            email: 'sup64def@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls64def/",
            port: 18266,
            verify: false,
            allowPrivate: true
         );
         $AutoDef->Certificates->install($cert6d, $key6d, ['localhost']);
         $ServerDef = new HTTP_Server_CLI(Mode: Modes::Test);
         $ServerDef->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $AutoDef));
         $WatchedProp->setValue($ServerDef, $nowDef + 3600);
         $HelperReadyProp->setValue($ServerDef, true);
         @unlink($logFile);

         $killedDefPID = $SpawnExit(1, kill: true);
         $CertifierProp->setValue($ServerDef, $killedDefPID);
         $CheckedProp->setValue($ServerDef, $nowDef + 60);
         $Supervise->invoke($ServerDef);
         $logDefBeforeDue = (string) @file_get_contents($logFile);

         $AutoDef->Certificates->install($certDue, $keyDue, ['localhost']);
         $CheckedProp->setValue($ServerDef, 0);
         $Supervise->invoke($ServerDef);
         $logDefAfterDue = (string) @file_get_contents($logFile);
         $AutoDef->retire();

         yield assert(
            assertion: $Server52->certifier === 0
               && is_int($retryAtKill) && $retryAtKill >= $now + 55
               && substr_count($logAfterKillReap, 'Auto-TLS: issuance waiting until ') === 1
               && str_contains($logAfterKillReap, 'the certifier was killed by signal 9')
               && str_contains($logAfterKillReap, 'backoff could not be persisted to disk') === false
               && substr_count($logAfterKillWait, 'Auto-TLS: issuance waiting until ') === 1
               && str_contains($logAfterRecoveryExit, 'backoff could not be persisted to disk')
               && str_contains($logAfterRecoveryExit, 'killed by signal') === false
               && str_contains($logDefBeforeDue, 'issuance waiting until') === false
               && substr_count($logDefAfterDue, 'Auto-TLS: issuance waiting until ') === 1
               && str_contains($logDefAfterDue, 'the certifier was killed by signal 9')
               && str_contains($logDefAfterDue, 'backoff could not be persisted to disk') === false,
            description: 'Item 64 (TLS-23): signal-killed certifier logs `the certifier was killed by signal 9` on both immediate and deferred announcements without blaming disk, and clears signal cause on subsequent normal exit'
         );

         // # 5. L1-02: healthy-disk 1s reap skew produces 0 false disk warnings & clears $certifierRetry,
         //   and operator deleting `order.json` triggers immediate retry without false warnings
         $Record = new ReflectionMethod(AutoTLS::class, 'record');
         $Record->invoke($Auto52, 1, 'persisted error', null);
         $persistedRetry = $Auto52->backoff['retry'];
         while (time() < $persistedRetry - 59) {
            usleep(50000);
         }
         @unlink($logFile);
         $FailuresProp->setValue($Server52, 0);
         $RetryProp->setValue($Server52, 0);
         $UnpersistedProp->setValue($Server52, false);
         $AnnouncedProp->setValue($Server52, 0);
         $failedPersisted = $SpawnExit(1, kill: true);
         $CertifierProp->setValue($Server52, $failedPersisted);
         $CheckedProp->setValue($Server52, $persistedRetry);
         $Supervise->invoke($Server52);
         $retryClearedAfterReap = $RetryProp->getValue($Server52) === 0
            && $UnpersistedProp->getValue($Server52) === false;
         $logPersisted = (string) @file_get_contents($logFile);

         // Operator deletes `order.json` to force immediate retry after fixing an outage
         @unlink("{$Auto52->Certificates->path}order.json");
         $CheckedProp->setValue($Server52, 0);
         $Supervise->invoke($Server52);
         $immediateRetryPID = $Server52->certifier;
         if ($immediateRetryPID > 0) {
            posix_kill($immediateRetryPID, SIGKILL);
            pcntl_waitpid($immediateRetryPID, $reapStatus);
            $CertifierProp->setValue($Server52, 0);
         }
         $logAfterDelete = (string) @file_get_contents($logFile);

         yield assert(
            assertion: $retryClearedAfterReap
               && str_contains($logPersisted, 'backoff could not be persisted to disk') === false
               && str_contains($logPersisted, 'killed by signal') === false
               && $immediateRetryPID > 0
               && str_contains($logAfterDelete, 'backoff could not be persisted to disk') === false
               && str_contains($logAfterDelete, 'killed by signal') === false,
            description: 'L1-02: healthy-disk 1s reap skew clears in-memory retry with 0 false disk warnings, and deleting order.json triggers immediate retry'
         );

         // # 6. L1-04 / L2-5: exit-0 certifier reap logs single master-side clamp warning once
         //   and updates $checked to $schedule["due"] for sub-60s certificates
         $AutoExit0Clamp = new AutoTLS(
            domains: ['localhost'],
            email: 'exit0-clamp@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls-exit0-clamp/",
            threshold: 30,
            port: 18264,
            verify: false,
            allowPrivate: true
         );
         $AutoExit0Clamp->Certificates->install($cert6d, $key6d, ['localhost']);
         $ServerExit0Clamp = new HTTP_Server_CLI(Mode: Modes::Test);
         $ServerExit0Clamp->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $AutoExit0Clamp));
         $WatchedProp->setValue($ServerExit0Clamp, time() + 3600);
         $HelperReadyProp->setValue($ServerExit0Clamp, true);
         @unlink($logFile);

         $okClampPID = $SpawnExit(0);
         $CertifierProp->setValue($ServerExit0Clamp, $okClampPID);
         $CheckedProp->setValue($ServerExit0Clamp, time() + 60);
         $Supervise->invoke($ServerExit0Clamp);
         $countAfterReap = substr_count((string) @file_get_contents($logFile), 'clamping renewal window');

         // Subsequent supervisor check for same generation must NOT duplicate the warning
         $CheckedProp->setValue($ServerExit0Clamp, 0);
         $Supervise->invoke($ServerExit0Clamp);
         $countAfterNextCheck = substr_count((string) @file_get_contents($logFile), 'clamping renewal window');
         $AutoExit0Clamp->retire();

         $nowShort = time();
         [$cert60s, $key60s] = $MintCert($nowShort - 2, $nowShort + 58);
         $AutoShort = new AutoTLS(
            domains: ['localhost'],
            email: 'exit0-short@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls-exit0-short/",
            port: 18265,
            verify: false,
            allowPrivate: true
         );
         $AutoShort->Certificates->install($cert60s, $key60s, ['localhost']);
         $shortSchedule = $AutoShort->schedule();
         $ServerShort = new HTTP_Server_CLI(Mode: Modes::Test);
         $ServerShort->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $AutoShort));
         $WatchedProp->setValue($ServerShort, $nowShort + 3600);
         $HelperReadyProp->setValue($ServerShort, true);
         $okShortPID = $SpawnExit(0);
         $CertifierProp->setValue($ServerShort, $okShortPID);
         $CheckedProp->setValue($ServerShort, $nowShort + 60);
         $Supervise->invoke($ServerShort);
         $checkedShortAfterReap = $CheckedProp->getValue($ServerShort);
         $AutoShort->retire();

         yield assert(
            assertion: $countAfterReap === 1
               && $countAfterNextCheck === 1
               && $shortSchedule !== null
               && $checkedShortAfterReap === $shortSchedule['due']
               && $checkedShortAfterReap < $nowShort + 58,
            description: 'L1-04 / L2-5: exit-0 certifier reap logs one master-side clamp warning and pulls $checked down to due for sub-60s certs'
         );

         // # 7. Item 52 guard: when a valid non-due cert is already installed, reaping an exit-1 certifier (e.g. swap publish error) must NOT log an issuance backoff warning
         $Auto52->Certificates->install($cert6d, $key6d, ['localhost']);
         @unlink("{$Auto52->Certificates->path}order.json");
         @unlink($logFile);
         $FailuresProp->setValue($Server52, 0);
         $RetryProp->setValue($Server52, 0);
         $AnnouncedProp->setValue($Server52, 0);
         $failedSwapPub = $SpawnExit(1);
         $CertifierProp->setValue($Server52, $failedSwapPub);
         $CheckedProp->setValue($Server52, $now + 60);
         $Supervise->invoke($Server52);
         $logInstalled = (string) @file_get_contents($logFile);

         yield assert(
            assertion: str_contains($logInstalled, 'issuance waiting until') === false,
            description: 'Item 52: reaping a non-zero certifier when a fresh non-due cert is installed does not emit a false issuance-backoff warning'
         );

         $Auto52->retire();
      }
      finally {
         Display::show($savedDisplay);
         Logger::$Sinks = $SavedSinks;
         TCP_Server_CLI::$context = $savedContext;
         $Clean($root);
      }
   }
);
