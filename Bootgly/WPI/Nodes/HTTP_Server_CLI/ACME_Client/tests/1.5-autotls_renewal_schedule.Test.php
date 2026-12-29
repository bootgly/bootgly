<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Tests;


use const OPENSSL_KEYTYPE_RSA;
use function assert;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function gmdate;
use function intdiv;
use function is_dir;
use function is_file;
use function mkdir;
use function openssl_csr_export;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function random_bytes;
use function rmdir;
use function str_repeat;
use function sys_get_temp_dir;
use function time;
use function unlink;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionNamedType;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\CertificateSnapshot;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


return new Test(
   description: 'AutoTLS renewal schedule: lifetime-proportional default (1/3), explicit threshold clamp (Item 21 / TLS-19), and SemVer int $threshold',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-autotls-schedule-' . getmypid() . '-' . bin2hex(random_bytes(4));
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

      $MakeSnapshot = static function (int $validFrom, int $expires, bool $bootstrap = false): CertificateSnapshot {
         return new CertificateSnapshot(
            generation: '0123456789abcdef0123456789abcdef',
            certificate: '/tmp/cert.pem',
            key: $bootstrap ? null : '/tmp/key.pem',
            certificateHash: str_repeat('a', 64),
            keyHash: $bootstrap ? null : str_repeat('b', 64),
            validFrom: $validFrom,
            expires: $expires,
            bootstrap: $bootstrap,
            domains: ['localhost']
         );
      };

      // ! Build a tiny local OpenSSL CA that can issue real X.509 certs with
      //   exact arbitrary notBefore / notAfter timestamps (via `openssl ca`).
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
      $CAReq = openssl_csr_new(['commonName' => 'Schedule Test CA'], $CAKey, ['digest_alg' => 'sha256', 'config' => $caConf]);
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
         $cmd = 'openssl ca -batch -notext'
            . ' -config ' . escapeshellarg($caConf)
            . ' -startdate ' . escapeshellarg($startStr)
            . ' -enddate ' . escapeshellarg($endStr)
            . ' -in ' . escapeshellarg($csrFile)
            . ' -out ' . escapeshellarg($outFile)
            . ' 2>/dev/null';
         exec($cmd, $output, $code);
         $certPEM = $code === 0 && is_file($outFile) ? (string) file_get_contents($outFile) : '';

         return [$certPEM, $keyPEM];
      };

      try {
         // # 1. SemVer contract: public private(set) int $threshold
         $Prop = new ReflectionProperty(AutoTLS::class, 'threshold');
         $Type = $Prop->getType();
         $DefaultOmitted = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/default/",
            verify: false,
            allowPrivate: true
         );
         $DefaultNull = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/null/",
            threshold: null,
            verify: false,
            allowPrivate: true
         );
         $Explicit = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/explicit/",
            threshold: 30,
            verify: false,
            allowPrivate: true
         );

         yield assert(
            assertion: $Type instanceof ReflectionNamedType
               && $Type->getName() === 'int'
               && $Type->allowsNull() === false
               && $DefaultOmitted->threshold === AutoTLS::DEFAULT_THRESHOLD
               && $DefaultNull->threshold === AutoTLS::DEFAULT_THRESHOLD
               && $Explicit->threshold === 30,
            description: 'SemVer: AutoTLS::$threshold remains non-nullable int and defaults to 30 when omitted or null'
         );

         // # 2. Default (threshold: null) proportional 1/3 schedule across lifetimes
         $t0 = 1_800_000_000;
         $cases = [
            '90d' => [90 * 86400, 30 * 86400],
            '64d' => [64 * 86400, intdiv(64 * 86400, 3)],
            '45d' => [45 * 86400, 15 * 86400],
            '6d' => [6 * 86400, 2 * 86400],
            '1d' => [86400, 8 * 3600],
            '120s' => [120, 60],
            '30s' => [30, 10],
         ];
         foreach ($cases as $label => [$lifetime, $expectedWindow]) {
            $Snap = $MakeSnapshot($t0, $t0 + $lifetime);
            $sched = $DefaultOmitted->schedule($Snap);
            $schedNull = $DefaultNull->schedule($Snap);
            yield assert(
               assertion: $sched !== null
                  && $sched === $schedNull
                  && $sched['window'] === $expectedWindow
                  && $sched['lifetime'] === $lifetime
                  && $sched['due'] === ($t0 + $lifetime - $expectedWindow)
                  && $sched['clamped'] === false,
               description: "default proportional schedule ({$label}): window={$expectedWindow}s, unclamped"
            );
         }

         // Bootstrap snapshot returns null
         yield assert(
            assertion: $DefaultOmitted->schedule($MakeSnapshot($t0, $t0 + 30 * 86400, bootstrap: true)) === null,
            description: 'schedule() returns null for a self-signed bootstrap snapshot'
         );

         // # 3. Explicit threshold: respects < lifetime, clamps >= lifetime
         $Explicit20 = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/explicit20/",
            threshold: 20,
            verify: false,
            allowPrivate: true
         );
         $Explicit1 = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/explicit1/",
            threshold: 1,
            verify: false,
            allowPrivate: true
         );
         $Explicit89 = new AutoTLS(
            domains: ['localhost'],
            email: 'sched@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/explicit89/",
            threshold: 89,
            verify: false,
            allowPrivate: true
         );

         $s90 = $Explicit->schedule($MakeSnapshot($t0, $t0 + 90 * 86400));
         $s45e20 = $Explicit20->schedule($MakeSnapshot($t0, $t0 + 45 * 86400));
         $s30e30 = $Explicit->schedule($MakeSnapshot($t0, $t0 + 30 * 86400));
         $s6e30 = $Explicit->schedule($MakeSnapshot($t0, $t0 + 6 * 86400));
         $s1e1 = $Explicit1->schedule($MakeSnapshot($t0, $t0 + 86400));
         $s90e89 = $Explicit89->schedule($MakeSnapshot($t0, $t0 + 90 * 86400));

         yield assert(
            assertion: $s90 !== null && $s90['window'] === 30 * 86400 && $s90['clamped'] === false
               && $s45e20 !== null && $s45e20['window'] === 20 * 86400 && $s45e20['clamped'] === false
               && $s30e30 !== null && $s30e30['window'] === 10 * 86400 && $s30e30['clamped'] === true
               && $s6e30 !== null && $s6e30['window'] === 2 * 86400 && $s6e30['clamped'] === true
               && $s1e1 !== null && $s1e1['window'] === 8 * 3600 && $s1e1['clamped'] === true
               && $s90e89 !== null && $s90e89['window'] === 89 * 86400 && $s90e89['clamped'] === false
               && $s90e89['due'] === $t0 + 86400,
            description: 'explicit threshold applies when < lifetime, clamps to 1/3 with clamped=true when >= lifetime, and waits 24h for 89d on 90d cert'
         );

         // # 4. Real on-disk certificates: 6-day cert (default & explicit 30) and 45-day cert at 16d vs 15d remaining
         $now = time();

         // 4a) Fresh 6-day cert: neither default nor explicit threshold: 30 renews!
         [$cert6d, $key6d] = $MintCert($now - 60, $now + 6 * 86400 - 60);
         $Auto6Def = new AutoTLS(
            domains: ['localhost'],
            email: 'six@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls6-def/",
            verify: false,
            allowPrivate: true
         );
         $Auto6Def->Certificates->install($cert6d, $key6d, ['localhost']);
         $Auto6Exp = new AutoTLS(
            domains: ['localhost'],
            email: 'six@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls6-exp/",
            threshold: 30,
            verify: false,
            allowPrivate: true
         );
         $Auto6Exp->Certificates->install($cert6d, $key6d, ['localhost']);

         yield assert(
            assertion: $cert6d !== ''
               && $Auto6Def->renew() === false
               && $Auto6Exp->renew() === false,
            description: 'on-disk fresh 6-day certificate does not trigger renew() under default or explicit threshold: 30'
         );

         // 4b) Real 45-day cert with 16 days remaining (NOT due) vs 15 days remaining (DUE!)
         [$cert45_16d, $key45_16d] = $MintCert($now - 29 * 86400, $now + 16 * 86400);
         $Auto45NotDue = new AutoTLS(
            domains: ['localhost'],
            email: 'ff@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls45-16d/",
            verify: false,
            allowPrivate: true
         );
         $Auto45NotDue->Certificates->install($cert45_16d, $key45_16d, ['localhost']);

         [$cert45_15d, $key45_15d] = $MintCert($now - 30 * 86400 - 60, $now + 15 * 86400 - 60);
         $Auto45Due = new AutoTLS(
            domains: ['localhost'],
            email: 'ff@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls45-15d/",
            verify: false,
            allowPrivate: true
         );
         $Auto45Due->Certificates->install($cert45_15d, $key45_15d, ['localhost']);

         $notDueResult = $Auto45NotDue->renew();
         $dueTriggered = false;
         try {
            $Auto45Due->renew();
         }
         catch (Throwable) {
            // Attempting ACME against 127.0.0.1:1 proves renewal WAS triggered!
            $dueTriggered = true;
         }

         yield assert(
            assertion: $cert45_16d !== ''
               && $cert45_15d !== ''
               && $notDueResult === false
               && $dueTriggered === true,
            description: 'on-disk 45-day certificate without threshold is not due at 16 days remaining and IS due at 15 days remaining'
         );

         $DefaultOmitted->retire();
         $DefaultNull->retire();
         $Explicit->retire();
         $Explicit20->retire();
         $Explicit1->retire();
         $Explicit89->retire();
         $Auto6Def->retire();
         $Auto6Exp->retire();
         $Auto45NotDue->retire();
         $Auto45Due->retire();
      }
      finally {
         $Clean($root);
      }
   }
);
