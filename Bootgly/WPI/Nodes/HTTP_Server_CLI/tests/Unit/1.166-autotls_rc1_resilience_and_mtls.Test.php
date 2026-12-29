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
   description: 'HTTP server (Auto-TLS): cleaned-tmp reload, /dev/shm fallback, zero reload key leaks, mTLS probe (TLS-14), pending order resume (TLS-17), backoff log (TLS-4) and publicPort redirect',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false
      || function_exists('proc_open') === false
      || posix_geteuid() === 0,
   test: new Assertions(Case: function (): Generator {
      $root = Temporaries::reserve('autotls-rc1');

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
            $status = ['running' => true];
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
         // # Child 1: Unit + in-process contracts for:
         //   - Item 7 (TLS-14): mTLS probe matrix (TLS 1.2/1.3, cafile, capath,
         //     verify_peer_name, peer_fingerprint, invalid/missing cafile, key
         //     mismatch, bad ciphers, public swap())
         //   - Item 6: Certificates::forge() /dev/shm fallback + tried dirs error
         //   - Item 35: reload() missing private copy recovery from open handle
         //     + abort naming tried dirs when all shelves are unwritable
         //   - Item 14 (TLS-4): AutoTLS::$backoff + supervise() defused log once
         //   - Item 16: AutoTLS::$publicPort validation & 308 redirect formatting
         //   - Item 11 (TLS-17): ACME_Client::resume() matrix (valid, processing
         //     timeout keeps pending, invalid/pending/ready/expired/404 discard,
         //     429/503 keep, fresh order valid-before-finalize still fails)
         // ================================================================
         $unitScript = <<<'PHP'
            use Bootgly\ACI\Logs\Data\Display;
            use Bootgly\ACI\Logs\Handlers;
            use Bootgly\ACI\Logs\Handlers\File;
            use Bootgly\ACI\Logs\Logger;
            use Bootgly\API\Endpoints\Server\Modes;
            use Bootgly\WPI\Interfaces\TCP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Certificates;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\OrderException;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\ProtocolException;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\ServerException;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;

            [, $autoboot, $root] = $argv;
            $storage = "{$root}/unit-storage";
            mkdir($storage, 0700, true);
            define('BOOTGLY_STORAGE_BASE', $storage);
            require $autoboot;

            Display::show(Display::NONE);
            $logFile = "{$root}/unit.log";
            Logger::$Sinks = new Handlers;
            Logger::$Sinks->push(new File($logFile));

            // Helper: mint self-signed CA + signed leaf/client pairs
            $Mint = static function (string $cn, null|array $ca = null, string $san = '') use ($root): array {
               $cnf = "{$root}/mint-" . bin2hex(random_bytes(4)) . '.cnf';
               $ext = $san !== '' ? "subjectAltName = {$san}\n" : '';
               file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\nx509_extensions = ext\n[dn]\n[ext]\n{$ext}");
               $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
               $CSR = openssl_csr_new(['commonName' => $cn], $Key, ['digest_alg' => 'sha256', 'config' => $cnf, 'req_extensions' => 'ext']);
               $X509 = openssl_csr_sign($CSR, $ca ? $ca[0] : null, $ca ? $ca[1] : $Key, 30, ['digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'ext']);
               $cert = '';
               $priv = '';
               openssl_x509_export($X509, $cert);
               openssl_pkey_export($Key, $priv);
               @unlink($cnf);
               return [$cert, $priv];
            };

            $pki = "{$root}/pki";
            mkdir($pki, 0700, true);
            [$srv1Cert, $srv1Key] = $Mint('localhost', null, 'DNS:localhost');
            [$srv2Cert, $srv2Key] = $Mint('other', null, 'DNS:other');
            [$caCert, $caKey] = $Mint('client-ca');
            [$cliCert, $cliKey] = $Mint('good', [$caCert, $caKey]);
            file_put_contents("{$pki}/server1.crt", $srv1Cert);
            file_put_contents("{$pki}/server1.key", $srv1Key);
            file_put_contents("{$pki}/server2.key", $srv2Key);
            file_put_contents("{$pki}/clientca.crt", $caCert);
            file_put_contents("{$pki}/good.crt", $cliCert);
            file_put_contents("{$pki}/garbage.pem", "not a pem\n");

            $results = [];

            // # 1) TLS-14: probe() matrix + public swap()
            $Ref = new ReflectionClass(TCP_Server_CLI::class);
            $Dummy = $Ref->newInstanceWithoutConstructor();
            $Probe = $Ref->getMethod('probe');
            $base = [
               'local_cert' => "{$pki}/server1.crt",
               'local_pk' => "{$pki}/server1.key",
               'verify_peer' => false,
               'verify_peer_name' => false
            ];
            $mtls = ['verify_peer' => true, 'cafile' => "{$pki}/clientca.crt"] + $base;
            $fp = (string) openssl_x509_fingerprint($cliCert, 'sha256');
            $probeCases = [
               'plain' => [$base, true],
               'mtls' => [$mtls, true],
               'mtls_12' => [['max_proto_version' => STREAM_CRYPTO_PROTO_TLSv1_2] + $mtls, true],
               'mtls_13' => [['min_proto_version' => STREAM_CRYPTO_PROTO_TLSv1_3] + $mtls, true],
               'mtls_capath' => [['verify_peer' => true, 'capath' => $pki] + $base, true],
               'mtls_vname' => [['verify_peer_name' => true, 'peer_name' => 'good'] + $mtls, true],
               'mtls_fp' => [['peer_fingerprint' => ['sha256' => $fp]] + $mtls, true],
               'fp_only_rejected' => [['peer_fingerprint' => ['sha256' => $fp]] + $base, false],
               'ca_missing' => [['cafile' => "{$pki}/nope.crt"] + $mtls, false],
               'ca_garbage' => [['cafile' => "{$pki}/garbage.pem"] + $mtls, false],
               'key_mismatch_plain' => [['local_pk' => "{$pki}/server2.key"] + $base, false],
               'key_mismatch_mtls' => [['local_pk' => "{$pki}/server2.key"] + $mtls, false],
               'cert_missing' => [['local_cert' => "{$pki}/nope.crt"] + $mtls, false],
               'bad_cipher' => [['ciphers' => 'NOPE'] + $mtls, false]
            ];
            $probeOk = true;
            foreach ($probeCases as $name => [$sec, $want]) {
               if ($Probe->invoke($Dummy, $sec, $srv1Cert) !== $want) {
                  $probeOk = false;
               }
            }
            $SwapSrv = new TCP_Server_CLI(Modes::Test);
            $SwapSrv->configure(new TCP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: $mtls));
            $results['tls14_probe_and_swap'] = $probeOk && $SwapSrv->swap($mtls) === true && $SwapSrv->swap($base) === true;

            // # 2) Item 6: Certificates::forge() fallback to /dev/shm when TMPDIR is unwritable
            $roTmp = "{$root}/ro-tmp";
            mkdir($roTmp, 0500);
            $shmAvailable = is_dir('/dev/shm') && is_writable('/dev/shm');
            $forgeOk = true;
            if ($shmAvailable) {
               $prevTmp = getenv('TMPDIR');
               putenv("TMPDIR={$roTmp}");
               $forgeOk = false;
               try {
                  $Certs6 = new Certificates("{$root}/certs6/", 'id6');
                  $Certs6->forge(['localhost'], 2048);
                  $forgeOk = $Certs6->snapshot(['localhost']) !== null;
               }
               finally {
                  $prevTmp === false ? putenv('TMPDIR') : putenv("TMPDIR={$prevTmp}");
                  chmod($roTmp, 0700);
               }
            }
            $results['item6_forge_shm_fallback'] = $forgeOk;

            // # 3) Item 35: missing private copy recovered from open descriptor handles;
            //      and still aborts when all shelves are unwritable, naming tried dirs
            $Server35 = new HTTP_Server_CLI(Modes::Test);
            $Server35->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: $base));
            $swapped35 = $Server35->swap($base);
            $CredProp = new ReflectionProperty(TCP_Server_CLI::class, 'credential');
            $cred35 = $CredProp->getValue($Server35);
            $dir35 = $cred35['directory'];
            chmod($dir35, 0700);
            foreach ($cred35['files'] as $f35) {
               chmod($f35, 0600);
               unlink($f35);
            }
            rmdir($dir35);
            $missingBefore = is_dir($dir35) === false;
            $ArgvProp = new ReflectionProperty(TCP_Server_CLI::class, 'argv');
            $ArgvProp->setValue(null, [$autoboot]);
            @unlink($logFile);
            $Reload = new ReflectionMethod(TCP_Server_CLI::class, 'reload');
            $Reload->invoke($Server35);
            $log35 = (string) @file_get_contents($logFile);
            // Sealing check PASSED (recovered from open handles!), so it reached preflight abort (not seal abort!)
            $recoveredPastSeal = $missingBefore
               && str_contains($log35, 'could not seal the active TLS credential') === false
               && (
                  str_contains($log35, 'failed preflight check')
                  || str_contains($log35, 'exited before reaching Server::start()')
               );

            // Now with all shelves unwritable + missing copy -> MUST abort at seal naming tried dir
            $Locked35 = new class (Modes::Test, $roTmp) extends HTTP_Server_CLI {
               public static string $shelf = '';
               public function __construct (Modes $Mode, string $shelf)
               {
                  self::$shelf = $shelf;
                  parent::__construct($Mode);
               }
               protected static function shelve (): array
               {
                  return [self::$shelf];
               }
            };
            $Locked35->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, secure: $base));
            $Locked35->swap($base);
            $credL = $CredProp->getValue($Locked35);
            chmod($credL['directory'], 0700);
            foreach ($credL['files'] as $fL) {
               chmod($fL, 0600);
               unlink($fL);
            }
            rmdir($credL['directory']);
            chmod($roTmp, 0500);
            @unlink($logFile);
            $Reload->invoke($Locked35);
            chmod($roTmp, 0700);
            $log35Fail = (string) @file_get_contents($logFile);
            $results['item35_handle_recovery_and_full_refusal'] = $swapped35
               && $recoveredPastSeal
               && str_contains($log35Fail, 'could not seal the active TLS credential')
               && str_contains($log35Fail, $roTmp);

            // # 4) Item 14 (TLS-4): AutoTLS::$backoff + supervise() defused warning once without forking
            $Auto14 = new AutoTLS(
               domains: ['localhost'],
               email: 't14@bootgly.test',
               directory: 'https://127.0.0.1:1/directory',
               path: "{$root}/tls14/",
               port: 18248,
               verify: false,
               allowPrivate: true
            );
            $Auto14->forge();
            $Record14 = new ReflectionMethod(AutoTLS::class, 'record');
            $Record14->invoke($Auto14, 2, "evil \e[31mred\e[0m @\\;forged\nline", 300);
            $bo = $Auto14->backoff;
            $backoffReadsError = $bo['attempts'] === 2 && $bo['retry'] > time() + 200 && str_contains($bo['error'], 'evil');

            $Srv14 = new HTTP_Server_CLI(Modes::Test);
            $Srv14->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 0, workers: 1, AutoTLS: $Auto14));
            new ReflectionProperty(HTTP_Server_CLI::class, 'watched')->setValue($Srv14, time() + 3600);
            new ReflectionProperty(HTTP_Server_CLI::class, 'checked')->setValue($Srv14, 0);
            new ReflectionProperty(HTTP_Server_CLI::class, 'helperReady')->setValue($Srv14, true);
            @unlink($logFile);
            $Supervise = new ReflectionMethod(HTTP_Server_CLI::class, 'supervise');
            $Supervise->invoke($Srv14);
            new ReflectionProperty(HTTP_Server_CLI::class, 'checked')->setValue($Srv14, 0);
            $Supervise->invoke($Srv14);
            $log14 = (string) @file_get_contents($logFile);
            $results['item14_backoff_log_defused_once'] = $backoffReadsError
               && $Srv14->certifier === 0
               && substr_count($log14, 'Auto-TLS: issuance waiting until ') === 1
               && str_contains($log14, 'UTC (2 failed attempt(s))')
               && str_contains($log14, "\e[31m") === false
               && str_contains($log14, 'evil');
            $Auto14->retire();

            // # 5) Item 16: publicPort validation & 308 redirect Location formatting
            $badPortsOk = true;
            foreach ([0, -1, 65536] as $badPort) {
               $threw = false;
               try {
                  new AutoTLS(domains: ['localhost'], email: 'a@b.test', publicPort: $badPort);
               }
               catch (InvalidArgumentException) {
                  $threw = true;
               }
               if ($threw === false) {
                  $badPortsOk = false;
               }
            }
            $Answer = new ReflectionMethod(HTTP_Server_CLI::class, 'answer');
            $CheckRedir = static function (null|int $publicPort) use ($root, $Answer): string {
               $Auto = new AutoTLS(
                  domains: ['localhost'],
                  email: 'r@b.test',
                  directory: 'https://127.0.0.1:1/directory',
                  path: "{$root}/tls16/",
                  port: 18248,
                  verify: false,
                  allowPrivate: true,
                  publicPort: $publicPort
               );
               $Srv = new HTTP_Server_CLI(Modes::Test);
               $Srv->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 18247, workers: 1, AutoTLS: $Auto));
               $resp = (string) $Answer->invoke($Srv, "GET /x?a=1 HTTP/1.1\r\nHost: localhost:80\r\n\r\n");
               $Auto->retire();
               return $resp;
            };
            $rDef = $CheckRedir(null);
            $r443 = $CheckRedir(443);
            $r8443 = $CheckRedir(8443);
            $results['item16_public_port_redirect'] = $badPortsOk
               && str_contains($rDef, "Location: https://localhost:18247/x?a=1\r\n")
               && str_contains($r443, "Location: https://localhost/x?a=1\r\n")
               && str_contains($r8443, "Location: https://localhost:8443/x?a=1\r\n");

            // # 6) Item 11 (TLS-17): ACME_Client::resume() edge-case contract + fresh valid-before-finalize error
            //   Run a tiny local mock ACME responder on an ephemeral port in a forked child
            file_put_contents("{$pki}/ca-pair.pem", "{$srv1Cert}{$srv1Key}");
            $MockListen = stream_socket_server(
               'ssl://127.0.0.1:0',
               $ec,
               $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(['ssl' => ['local_cert' => "{$pki}/ca-pair.pem"]])
            );
            $mockAddr = (string) stream_socket_get_name($MockListen, false);
            $mockPort = (int) substr($mockAddr, (int) strrpos($mockAddr, ':') + 1);
            $mockBase = "https://127.0.0.1:{$mockPort}";
            $mockPid = pcntl_fork();
            if ($mockPid === 0) {
               $procCount = 0;
               while (true) {
                  $S = @stream_socket_accept($MockListen, 10);
                  if ($S === false) {
                     break;
                  }
                  $head = '';
                  while (($line = fgets($S)) !== false && rtrim($line) !== '') {
                     $head .= $line;
                  }
                  $len = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                  $body = '';
                  while (strlen($body) < $len && !feof($S)) {
                     $chunk = fread($S, $len - strlen($body));
                     if ($chunk === false || $chunk === '') {
                        break;
                     }
                     $body .= $chunk;
                  }
                  [$method, $path] = explode(' ', "{$head}  ");
                  $status = '200 OK';
                  $loc = '';
                  $ct = 'application/json';
                  $resp = '{}';
                  if ($path === '/directory') {
                     $resp = (string) json_encode([
                        'newNonce' => "{$mockBase}/nonce",
                        'newAccount' => "{$mockBase}/acct",
                        'newOrder' => "{$mockBase}/new-valid-early",
                        'revokeCert' => "{$mockBase}/x",
                        'keyChange' => "{$mockBase}/x"
                     ]);
                  }
                  else if ($path === '/acct') {
                     $status = '201 Created';
                     $loc = "{$mockBase}/acct/1";
                     $resp = '{"status":"valid"}';
                  }
                  else if ($path === '/new-valid-early') {
                     $status = '201 Created';
                     $loc = "{$mockBase}/ord/valid";
                     $resp = (string) json_encode([
                        'status' => 'valid',
                        'finalize' => "{$mockBase}/fin/1",
                        'authorizations' => [],
                        'certificate' => "{$mockBase}/cert/1"
                     ]);
                  }
                  else if ($path === '/ord/empty-cert') {
                     $resp = (string) json_encode(['status' => 'valid', 'certificate' => "{$mockBase}/cert/empty"]);
                  }
                  else if ($path === '/cert/empty') {
                     $resp = '';
                     $ct = 'application/pem-certificate-chain';
                  }
                  else if ($path === '/ord/valid') {
                     $resp = (string) json_encode(['status' => 'valid', 'certificate' => "{$mockBase}/cert/1"]);
                  }
                  else if ($path === '/ord/invalid') {
                     $resp = '{"status":"invalid"}';
                  }
                  else if ($path === '/ord/pending') {
                     $resp = '{"status":"pending"}';
                  }
                  else if ($path === '/ord/ready') {
                     $resp = '{"status":"ready"}';
                  }
                  else if ($path === '/ord/expired') {
                     $resp = '{"status":"processing","expires":"2020-01-01T00:00:00Z"}';
                  }
                  else if ($path === '/ord/404') {
                     $status = '404 Not Found';
                     $ct = 'application/problem+json';
                     $resp = '{"type":"urn:ietf:params:acme:error:malformed","detail":"gone"}';
                  }
                  else if ($path === '/ord/429') {
                     $status = '429 Too Many Requests';
                     $ct = 'application/problem+json';
                     $resp = '{"type":"urn:ietf:params:acme:error:rateLimited","detail":"slow"}';
                  }
                  else if ($path === '/ord/503') {
                     $status = '503 Service Unavailable';
                     $ct = 'application/problem+json';
                     $resp = '{"type":"urn:ietf:params:acme:error:serverInternal","detail":"busy"}';
                  }
                  else if ($path === '/ord/processing') {
                     $procCount++;
                     $resp = $procCount <= 2
                        ? '{"status":"processing"}'
                        : (string) json_encode(['status' => 'valid', 'certificate' => "{$mockBase}/cert/1"]);
                  }
                  else if ($path === '/cert/1') {
                     $ct = 'application/pem-certificate-chain';
                     $resp = $srv1Cert;
                  }
                  fwrite(
                     $S,
                     "HTTP/1.1 {$status}\r\nContent-Type: {$ct}\r\nReplay-Nonce: " . bin2hex(random_bytes(8)) . "\r\n"
                     . ($loc !== '' ? "Location: {$loc}\r\n" : '')
                     . 'Content-Length: ' . strlen($resp) . "\r\nConnection: close\r\n\r\n"
                     . ($method === 'HEAD' ? '' : $resp)
                  );
                  fclose($S);
               }
               exit(0);
            }
            fclose($MockListen);

            try {
               $Acct11 = new Account("{$root}/acct11/", 2048);
               $Client11 = new ACME_Client(
                  $Acct11,
                  "{$mockBase}/directory",
                  verify: false,
                  polls: 2,
                  wait: 0.05,
                  allowPrivate: true
               );
               $Client11->register('r11@bootgly.test', true);

               // 6a) Resumed `valid` downloads directly
               $resumedValid = $Client11->resume("{$mockBase}/ord/valid") === $srv1Cert;

               // 6b) Fresh order reaching `valid` BEFORE finalize still throws ProtocolException!
               $freshValidThrew = false;
               try {
                  $Client11->order(['localhost'], 2048);
               }
               catch (ProtocolException) {
                  $freshValidThrew = true;
               }

               // 6c) Terminal states (`invalid`, `pending`, `ready`, expired, 404) return null
               $discardsOk = $Client11->resume("{$mockBase}/ord/invalid") === null
                  && $Client11->resume("{$mockBase}/ord/pending") === null
                  && $Client11->resume("{$mockBase}/ord/ready") === null
                  && $Client11->resume("{$mockBase}/ord/expired") === null
                  && $Client11->resume("{$mockBase}/ord/404") === null;

               // 6d) Transient 429 and 503 rethrow ServerException (keep pending order!)
               $transient429 = false;
               try {
                  $Client11->resume("{$mockBase}/ord/429");
               }
               catch (ServerException $E) {
                  $transient429 = $E->status === 429;
               }
               $transient503 = false;
               try {
                  $Client11->resume("{$mockBase}/ord/503");
               }
               catch (ServerException $E) {
                  $transient503 = $E->status === 503;
               }

               // 6e) Processing poll-budget timeout throws OrderException (keeps pending!),
               //     and subsequent resume() downloads once valid!
               $procTimeoutThrew = false;
               try {
                  $Client11->resume("{$mockBase}/ord/processing");
               }
               catch (OrderException) {
                  $procTimeoutThrew = true;
               }
               $procThenValid = $Client11->resume("{$mockBase}/ord/processing") === $srv1Cert;

               // 6f) Resumed order returning an empty certificate chain MUST be
               //     discarded by AutoTLS::renew() (not stuck retrying forever!)
               $AutoEmpty = new AutoTLS(
                  domains: ['localhost'],
                  email: 'empty@bootgly.test',
                  directory: "{$mockBase}/directory",
                  path: "{$root}/tls-empty/",
                  port: 18248,
                  verify: false,
                  allowPrivate: true
               );
               $AutoEmpty->forge();
               $HoldEmpty = new ReflectionMethod(AutoTLS::class, 'hold');
               $HoldEmpty->invoke($AutoEmpty, "{$mockBase}/ord/empty-cert", $srv1Key);
               $emptyDiscarded = false;
               try {
                  $AutoEmpty->renew();
               }
               catch (Throwable) {
                  $emptyDiscarded = (glob("{$root}/tls-empty/certificates/*/pending.*") ?: []) === [];
               }
               $AutoEmpty->retire();

               $results['item11_resume_contract'] = $resumedValid
                  && $freshValidThrew
                  && $discardsOk
                  && $transient429
                  && $transient503
                  && $procTimeoutThrew
                  && $procThenValid
                  && $emptyDiscarded;
            }
            finally {
               posix_kill($mockPid, SIGKILL);
               pcntl_waitpid($mockPid, $st);
            }

            echo 'UNIT ' . json_encode($results) . "\n";
            PHP;

         $unitRun = $RunChild(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $unitScript, '--', BOOTGLY_ROOT_DIR . 'autoboot.php', $root],
            timeout: 45.0
         );
         $unitData = preg_match('/^UNIT (.+)$/m', $unitRun['output'], $um) === 1
            ? json_decode($um[1], true)
            : null;
         $unitDiag = "exit={$unitRun['exit']} out=" . substr(trim($unitRun['output']), 0, 400);

         yield assert(
            assertion: $unitRun['exit'] === 0 && is_array($unitData),
            description: "Auto-TLS RC1 unit harness ran cleanly ({$unitDiag})"
         );
         foreach ([
            'tls14_probe_and_swap' => 'TLS-14: probe() accepts mTLS (TLS 1.2/1.3, cafile, capath, verify_peer_name, peer_fingerprint) and rejects missing/invalid cafile, key mismatch and bad ciphers; swap(mTLS) succeeds',
            'item6_forge_shm_fallback' => 'Item 6: Certificates::forge() falls back to /dev/shm when TMPDIR is unwritable',
            'item35_handle_recovery_and_full_refusal' => 'Item 35: reload() recovers cleaned private TLS copy from open descriptors and still aborts naming tried dirs when all shelves are unwritable',
            'item14_backoff_log_defused_once' => 'Item 14 (TLS-4): AutoTLS::$backoff exposes last error and supervise() logs defused error + UTC deadline once without forking',
            'item16_public_port_redirect' => 'Item 16: AutoTLS::$publicPort validates 1-65535 and drives 308 redirect URL (omitting :443)',
            'item11_resume_contract' => 'Item 11 (TLS-17): ACME_Client::resume() downloads valid, keeps pending on processing-timeout/429/503, discards invalid/pending/ready/expired/404, while fresh order() still rejects valid-before-finalize'
         ] as $key => $desc) {
            yield assert(
               assertion: is_array($unitData) && ($unitData[$key] ?? false) === true,
               description: $desc
            );
         }

         // ================================================================
         // # Child 2: Live end-to-end Auto-TLS server tests:
         //   - Item 37: 3 live SIGUSR2 reloads + stop leave 0 bootgly-tls-* dirs
         //   - Item 7 (TLS-14): live AutoTLS mTLS server accepts client cert & refuses anonymous
         //   - Item 11 (TLS-17): live slow CA (4 s processing) + 2 reloads + stop/start ->
         //     1 order, 1 finalize, 0600 pending.key.pem + pending.json cleaned after install, CA cert live!
         // ================================================================
         $e2ePort1 = $ReservePort();
         $e2eGate1 = $ReservePort();
         $e2ePort2 = $ReservePort();
         $e2eGate2 = $ReservePort();
         $e2eCaPort = $ReservePort();

         // Mint PKI for live mTLS + slow CA (CA needs basicConstraints=CA:TRUE under OpenSSL 3)
         $cnf = "{$root}/live.cnf";
         file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\nx509_extensions = ext\n[dn]\n[ca_ext]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\n[ext]\nsubjectAltName = DNS:localhost\n");
         $caOpts = ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'x509_extensions' => 'ca_ext'];
         $opts = ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'x509_extensions' => 'ext', 'req_extensions' => 'ext'];
         $caK = openssl_pkey_new($caOpts);
         $caX = openssl_csr_sign(openssl_csr_new(['commonName' => 'RC1 Test CA'], $caK, $caOpts), null, $caK, 30, $caOpts);
         openssl_x509_export($caX, $caPem);
         openssl_pkey_export($caK, $caKeyPem);
         $cliK = openssl_pkey_new($opts);
         $cliX = openssl_csr_sign(openssl_csr_new(['commonName' => 'client-ok'], $cliK, $opts), $caX, $caK, 30, $opts);
         openssl_x509_export($cliX, $cliPem);
         openssl_pkey_export($cliK, $cliKeyPem);
         file_put_contents("{$root}/ca.crt", $caPem);
         file_put_contents("{$root}/ca-pair.pem", "{$caPem}{$caKeyPem}");
         file_put_contents("{$root}/cli.crt", $cliPem);
         file_put_contents("{$root}/cli.key", $cliKeyPem);

         // --- 2a) Item 37 + Item 7 live AutoTLS mTLS server with 2 reloads ---
         $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $srvMtls = "{$root}/srv-mtls.php";
         file_put_contents($srvMtls, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-mtls');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$e2ePort1},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'mtls@example.com',
               directory: 'https://127.0.0.1:1/directory',
               path: '{$root}/st-mtls/tls/',
               port: {$e2eGate1},
               verify: false,
               options: ['verify_peer' => true, 'verify_peer_name' => false, 'cafile' => '{$root}/ca.crt'],
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('mtls-ok'));
         \$Server->start();
         PHP);
         mkdir("{$root}/st-mtls", 0700, true);
         $tmpMtls = (is_dir('/tmp') && is_writable('/tmp') ? '/tmp' : rtrim(sys_get_temp_dir(), '/')) . '/b165-' . bin2hex(random_bytes(4));
         mkdir($tmpMtls, 0700, true);

         $AskHTTPS = static function (int $port, null|string $cert = null, null|string $key = null): array {
            $SSL = ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true, 'capture_peer_cert' => true];
            if ($cert !== null && $key !== null) {
               $SSL['local_cert'] = $cert;
               $SSL['local_pk'] = $key;
            }
            $S = @stream_socket_client("ssl://127.0.0.1:{$port}", $c, $m, 1.5, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $SSL]));
            if ($S === false) {
               return ['ok' => false, 'body' => '', 'issuer' => ''];
            }
            stream_set_timeout($S, 1);
            $peer = stream_context_get_options($S)['ssl']['peer_certificate'] ?? null;
            $parsed = $peer !== null ? openssl_x509_parse($peer) : false;
            $issuer = is_array($parsed) ? (string) ($parsed['issuer']['CN'] ?? '') : '';
            @fwrite($S, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $raw = (string) @stream_get_contents($S);
            fclose($S);
            return ['ok' => str_contains($raw, '200 OK'), 'body' => $raw, 'issuer' => $issuer];
         };

         $envMtls = ['TMPDIR' => $tmpMtls] + (array) getenv();
         $ProcMtls = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvMtls],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/mtls.log", 'w'], 2 => ['file', "{$root}/mtls.log", 'a']],
            $PipesMtls,
            BOOTGLY_ROOT_BASE,
            $envMtls
         );
         $pidMtls = is_resource($ProcMtls) ? (int) proc_get_status($ProcMtls)['pid'] : 0;
         $mtlsWithCert = false;
         $mtlsWithoutCertRefused = false;
         $mtlsAfterReloads = false;
         $item37ZeroLeftovers = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl) {
               $ans = $AskHTTPS($e2ePort1, "{$root}/cli.crt", "{$root}/cli.key");
               if ($ans['ok'] && str_contains($ans['body'], 'mtls-ok')) {
                  $mtlsWithCert = true;
                  break;
               }
               usleep(100_000);
            }
            if ($mtlsWithCert) {
               $anon = $AskHTTPS($e2ePort1);
               $mtlsWithoutCertRefused = $anon['ok'] === false;
               for ($r = 0; $r < 2; $r++) {
                  posix_kill($pidMtls, SIGUSR2);
                  usleep(1_500_000);
               }
               $dl2 = hrtime(true) + 8_000_000_000;
               while (hrtime(true) < $dl2) {
                  $ans2 = $AskHTTPS($e2ePort1, "{$root}/cli.crt", "{$root}/cli.key");
                  if ($ans2['ok'] && str_contains($ans2['body'], 'mtls-ok')) {
                     $mtlsAfterReloads = true;
                     break;
                  }
                  usleep(100_000);
               }
            }
         }
         finally {
            if ($pidMtls > 0) {
               posix_kill($pidMtls, SIGINT);
               $dlStop = hrtime(true) + 5_000_000_000;
               while (is_resource($ProcMtls) && proc_get_status($ProcMtls)['running'] && hrtime(true) < $dlStop) {
                  usleep(50_000);
               }
               if (is_resource($ProcMtls) && proc_get_status($ProcMtls)['running']) {
                  proc_terminate($ProcMtls, SIGKILL);
               }
            }
            is_resource($ProcMtls) && proc_close($ProcMtls);
            $leftovers = glob("{$tmpMtls}/bootgly-tls-*") ?: [];
            $item37ZeroLeftovers = $leftovers === [];
            $Remove($tmpMtls);
         }

         yield assert(
            assertion: $mtlsWithCert && $mtlsWithoutCertRefused && $mtlsAfterReloads,
            description: 'TLS-14 live: Auto-TLS server with mTLS (verify_peer + cafile) starts, accepts client cert, refuses anonymous client, and survives reloads'
         );
         yield assert(
            assertion: $item37ZeroLeftovers,
            description: 'Item 37 live: multiple SIGUSR2 reloads + stop leave zero bootgly-tls-* private key directories behind'
         );

         // --- 2b) Item 11 (TLS-17): live slow CA (4 s processing) + reload + stop/restart ---
         $caScript = "{$root}/slow-ca.php";
         file_put_contents($caScript, <<<PHP
         <?php
         \$base = 'https://127.0.0.1:{$e2eCaPort}';
         \$wait = 4;
         \$opts = ['config' => '{$cnf}', 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'x509_extensions' => 'ext'];
         \$caKey = openssl_pkey_get_private((string) file_get_contents('{$root}/ca-pair.pem'));
         \$caCert = openssl_x509_read((string) file_get_contents('{$root}/ca.crt'));
         \$b64 = static fn (string \$t): string => (string) base64_decode(strtr(\$t, '-_', '+/'));
         \$L = stream_socket_server('ssl://127.0.0.1:{$e2eCaPort}', \$c, \$m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => '{$root}/ca-pair.pem']]));
         \$orders = 0; \$fin = []; \$certs = [];
         while (true) {
            \$s = @stream_socket_accept(\$L, 30);
            if (\$s === false) { break; }
            \$head = ''; \$body = '';
            while ((\$line = fgets(\$s)) !== false && rtrim(\$line) !== '') { \$head .= \$line; }
            \$len = preg_match('/content-length:\s*(\d+)/i', \$head, \$mm) ? (int) \$mm[1] : 0;
            while (strlen(\$body) < \$len && !feof(\$s)) { \$body .= (string) fread(\$s, \$len - strlen(\$body)); }
            [\$method, \$path] = explode(' ', "{\$head}  ");
            [, \$what, \$n] = explode('/', "{\$path}//");
            \$st = '200 OK'; \$loc = ''; \$ct = 'application/json';
            if (\$what === 'acct') { \$st = '201 Created'; \$loc = "{\$base}/acct/1"; }
            if (\$what === 'new') { \$n = ++\$orders; \$st = '201 Created'; \$loc = "{\$base}/ord/{\$n}"; echo "order {\$n}\\n"; flush(); }
            if (\$what === 'fin') {
               \$csr = \$b64(json_decode(\$b64(json_decode(\$body)->payload))->csr);
               \$csr = "-----BEGIN CERTIFICATE REQUEST-----\\n" . chunk_split(base64_encode(\$csr), 64, "\\n") . "-----END CERTIFICATE REQUEST-----\\n";
               openssl_x509_export(openssl_csr_sign(\$csr, \$caCert, \$caKey, 90, \$opts), \$certs[\$n]);
               \$fin[\$n] = time(); echo "finalize {\$n}\\n"; flush();
            }
            \$state = !isset(\$fin[\$n]) ? 'ready' : (time() - \$fin[\$n] < \$wait ? 'processing' : 'valid');
            \$resp = (string) json_encode(match (\$what) {
               'directory' => ['newNonce' => "{\$base}/nonce", 'newAccount' => "{\$base}/acct", 'newOrder' => "{\$base}/new", 'revokeCert' => "{\$base}/x", 'keyChange' => "{\$base}/x"],
               'acct' => ['status' => 'valid'],
               'authz' => ['status' => 'valid', 'identifier' => ['type' => 'dns', 'value' => 'localhost'], 'challenges' => []],
               'new', 'ord', 'fin' => ['status' => \$state, 'finalize' => "{\$base}/fin/{\$n}", 'authorizations' => ["{\$base}/authz/{\$n}"], 'certificate' => "{\$base}/cert/{\$n}"],
               default => new stdClass
            });
            if (\$what === 'cert') { \$resp = \$certs[\$n] ?? ''; \$ct = 'application/pem-certificate-chain'; }
            fwrite(\$s, "HTTP/1.1 {\$st}\\r\\nContent-Type: {\$ct}\\r\\nReplay-Nonce: " . bin2hex(random_bytes(8)) . "\\r\\n" . (\$loc ? "Location: {\$loc}\\r\\n" : '') . 'Content-Length: ' . strlen(\$resp) . "\\r\\nConnection: close\\r\\n\\r\\n" . (\$method === 'HEAD' ? '' : \$resp));
            fclose(\$s);
         }
         PHP);
         $srvSlow = "{$root}/srv-slow.php";
         mkdir("{$root}/st-slow", 0700, true);
         file_put_contents($srvSlow, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-slow');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$e2ePort2},
            workers: 1,
            AutoTLS: new AutoTLS(
               domains: ['localhost'],
               email: 'slow@example.com',
               directory: 'https://127.0.0.1:{$e2eCaPort}/directory',
               path: '{$root}/st-slow/tls/',
               port: {$e2eGate2},
               verify: false,
               allowPrivate: true
            )
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('slow-ok'));
         \$Server->start();
         PHP);

         $caLog = "{$root}/slow-ca.log";
         $ProcCA = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $caScript],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $caLog, 'w'], 2 => ['file', $caLog, 'a']],
            $PipesCA,
            BOOTGLY_ROOT_BASE
         );
         usleep(400_000);
         $ProcSlow = null;
         $pendingModesOk = false;
         $ordersCount = -1;
         $finCount = -1;
         $liveIssuer = '';
         $pendingCleaned = false;
         try {
            // Boot 1: wait for finalize 1 to land, verify 0600 pending files, reload once, then stop
            $ProcSlow = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srvSlow],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/slow1.log", 'w'], 2 => ['file', "{$root}/slow1.log", 'a']],
               $PipesS1,
               BOOTGLY_ROOT_BASE
            );
            $pidS1 = is_resource($ProcSlow) ? (int) proc_get_status($ProcSlow)['pid'] : 0;
            $dlFin = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $dlFin && str_contains((string) @file_get_contents($caLog), 'finalize 1') === false) {
               usleep(100_000);
            }
            $pendKeys = glob("{$root}/st-slow/tls/certificates/*/pending.key.pem") ?: [];
            $pendMetas = glob("{$root}/st-slow/tls/certificates/*/pending.json") ?: [];
            if ($pendKeys !== [] && $pendMetas !== []) {
               $pendingModesOk = ((int) @fileperms($pendKeys[0]) & 0777) === 0600
                  && ((int) @fileperms($pendMetas[0]) & 0777) === 0600;
            }
            if ($pidS1 > 0) {
               posix_kill($pidS1, SIGUSR2);
               usleep(1_500_000);
               posix_kill($pidS1, SIGINT);
               $dlStop1 = hrtime(true) + 5_000_000_000;
               while (is_resource($ProcSlow) && proc_get_status($ProcSlow)['running'] && hrtime(true) < $dlStop1) {
                  usleep(50_000);
               }
               if (is_resource($ProcSlow) && proc_get_status($ProcSlow)['running']) {
                  proc_terminate($ProcSlow, SIGKILL);
               }
               proc_close($ProcSlow);
               $ProcSlow = null;
            }

            // Boot 2: resumes order 1 once CA finishes its 4 s processing -> installs & swaps!
            $ProcSlow = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', $srvSlow],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/slow2.log", 'w'], 2 => ['file', "{$root}/slow2.log", 'a']],
               $PipesS2,
               BOOTGLY_ROOT_BASE
            );
            $dlLive = hrtime(true) + 15_000_000_000;
            while (hrtime(true) < $dlLive) {
               $ans = $AskHTTPS($e2ePort2);
               if ($ans['ok'] && $ans['issuer'] === 'RC1 Test CA') {
                  $liveIssuer = $ans['issuer'];
                  break;
               }
               usleep(200_000);
            }
            $caText = (string) @file_get_contents($caLog);
            $ordersCount = substr_count($caText, 'order ');
            $finCount = substr_count($caText, 'finalize ');
            $dlClean = hrtime(true) + 3_000_000_000;
            while (hrtime(true) < $dlClean && (glob("{$root}/st-slow/tls/certificates/*/pending.*") ?: []) !== []) {
               usleep(100_000);
            }
            $pendingCleaned = (glob("{$root}/st-slow/tls/certificates/*/pending.*") ?: []) === [];
         }
         finally {
            if (is_resource($ProcSlow)) {
               $pidS2 = (int) proc_get_status($ProcSlow)['pid'];
               if ($pidS2 > 0) {
                  posix_kill($pidS2, SIGINT);
               }
               usleep(300_000);
               if (proc_get_status($ProcSlow)['running']) {
                  proc_terminate($ProcSlow, SIGKILL);
               }
               proc_close($ProcSlow);
            }
            if (is_resource($ProcCA)) {
               proc_terminate($ProcCA, SIGKILL);
               proc_close($ProcCA);
            }
         }

         $modesTag = $pendingModesOk ? 'ok' : 'fail';
         $cleanTag = $pendingCleaned ? 'ok' : 'fail';
         yield assert(
            assertion: $pendingModesOk && $ordersCount === 1 && $finCount === 1 && $liveIssuer === 'RC1 Test CA' && $pendingCleaned,
            description: "Item 11 (TLS-17) live: reload + restart during slow CA issuance issues 1 order / 1 finalize with 0600 pending files cleaned after install (orders={$ordersCount}, finalize={$finCount}, issuer={$liveIssuer}, modes={$modesTag}, cleaned={$cleanTag})"
         );

         // --- 2c) R1-H1 live: fallback retain() keeps former AutoTLS HTTPS serving
         //         when new primary port is occupied + AutoTLS removed, with 0 leftovers
         $h1PortA = $ReservePort();
         $h1PortB = $ReservePort();
         $h1Gate = $ReservePort();
         $h1Blocker = stream_socket_server("tcp://127.0.0.1:{$h1PortB}");
         $h1Tmp = (is_dir('/tmp') && is_writable('/tmp') ? '/tmp' : rtrim(sys_get_temp_dir(), '/')) . '/b165h1-' . bin2hex(random_bytes(4));
         mkdir($h1Tmp, 0700, true);
         mkdir("{$root}/st-h1", 0700, true);
         file_put_contents("{$root}/h1-mode", 'autotls');
         $srvH1 = "{$root}/srv-h1.php";
         file_put_contents($srvH1, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-h1');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         \$mode = trim((string) file_get_contents('{$root}/h1-mode'));
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         if (\$mode === 'autotls') {
            \$Server->configure(new Configs(
               host: '127.0.0.1',
               port: {$h1PortA},
               workers: 1,
               AutoTLS: new AutoTLS(
                  domains: ['localhost'],
                  email: 'h1@example.com',
                  directory: 'https://127.0.0.1:1/directory',
                  path: '{$root}/st-h1/tls/',
                  port: {$h1Gate},
                  verify: false,
                  allowPrivate: true
               )
            ));
         }
         else {
            \$Server->configure(new Configs(host: '127.0.0.1', port: {$h1PortB}, workers: 1));
         }
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send('h1-retained'));
         \$Server->start();
         PHP);
         $envH1 = ['TMPDIR' => $h1Tmp] + (array) getenv();
         $ProcH1 = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvH1],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/h1.log", 'w'], 2 => ['file', "{$root}/h1.log", 'a']],
            $PipesH1,
            BOOTGLY_ROOT_BASE,
            $envH1
         );
         $pidH1 = is_resource($ProcH1) ? (int) proc_get_status($ProcH1)['pid'] : 0;
         $h1Before = false;
         $h1After1 = false;
         $h1After2 = false;
         $h1ZeroLeft = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl) {
               $ans = $AskHTTPS($h1PortA);
               if ($ans['ok'] && str_contains($ans['body'], 'h1-retained')) {
                  $h1Before = true;
                  break;
               }
               usleep(100_000);
            }
            if ($h1Before) {
               // Wipe the master's private TLS dir before fallback reload (Item 35 + R1-H1 + R2-M3 combined!)
               foreach (glob("{$h1Tmp}/bootgly-tls-{$pidH1}-*") ?: [] as $masterDir) {
                  $Remove($masterDir);
               }
               file_put_contents("{$root}/h1-mode", 'plain-taken');
               posix_kill($pidH1, SIGUSR2);
               $dl1 = hrtime(true) + 8_000_000_000;
               while (hrtime(true) < $dl1 && str_contains((string) @file_get_contents("{$root}/h1.log"), 'answers over TLS, as before the reload') === false) {
                  usleep(100_000);
               }
               $dl1b = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dl1b) {
                  $ans1 = $AskHTTPS($h1PortA);
                  if ($ans1['ok'] && str_contains($ans1['body'], 'h1-retained')) {
                     $h1After1 = true;
                     break;
                  }
                  usleep(100_000);
               }
               // Second fallback reload must also re-seal cleanly and keep serving HTTPS!
               posix_kill($pidH1, SIGUSR2);
               usleep(1_500_000);
               $dl2 = hrtime(true) + 6_000_000_000;
               while (hrtime(true) < $dl2) {
                  $ans2 = $AskHTTPS($h1PortA);
                  if ($ans2['ok'] && str_contains($ans2['body'], 'h1-retained')) {
                     $h1After2 = true;
                     break;
                  }
                  usleep(100_000);
               }
            }
         }
         finally {
            if ($pidH1 > 0) {
               posix_kill($pidH1, SIGINT);
               $dlStopH1 = hrtime(true) + 5_000_000_000;
               while (is_resource($ProcH1) && proc_get_status($ProcH1)['running'] && hrtime(true) < $dlStopH1) {
                  usleep(50_000);
               }
               if (is_resource($ProcH1) && proc_get_status($ProcH1)['running']) {
                  proc_terminate($ProcH1, SIGKILL);
               }
            }
            is_resource($ProcH1) && proc_close($ProcH1);
            is_resource($h1Blocker) && fclose($h1Blocker);
            $h1ZeroLeft = (glob("{$h1Tmp}/bootgly-tls-*") ?: []) === [];
            $Remove($h1Tmp);
         }

         yield assert(
            assertion: $h1Before && $h1After1 && $h1After2 && $h1ZeroLeft,
            description: 'R1-H1 & R2-M3 live: fallback retain() recovers wiped master private copy and keeps former Auto-TLS primary answering HTTPS across reloads when new port is occupied and Auto-TLS is removed, leaving zero private key dirs after stop'
         );

         // --- 2d) R3-F3 live: two listeners sharing one AutoTLS recover cleanly
         //         when the master's private copy is wiped before SIGUSR2 reload
         $shPort1 = $ReservePort();
         $shPort2 = $ReservePort();
         $shGate = $ReservePort();
         $shTmp = (is_dir('/tmp') && is_writable('/tmp') ? '/tmp' : rtrim(sys_get_temp_dir(), '/')) . '/b165sh-' . bin2hex(random_bytes(4));
         mkdir($shTmp, 0700, true);
         mkdir("{$root}/st-sh", 0700, true);
         file_put_contents("{$root}/sh-ver", 'v1');
         $srvSh = "{$root}/srv-sh.php";
         file_put_contents($srvSh, <<<PHP
         <?php
         \$_SERVER['SCRIPT_FILENAME'] = '';
         define('BOOTGLY_STORAGE_BASE', '{$root}/st-sh');
         require '{$autoboot}';
         use Bootgly\API\Endpoints\Server\Modes;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI;
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\\{AutoTLS, Configs, Events};
         use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
         \$v = trim((string) file_get_contents('{$root}/sh-ver'));
         \$TLS = new AutoTLS(
            domains: ['localhost'],
            email: 'shared@example.com',
            directory: 'https://127.0.0.1:1/directory',
            path: '{$root}/st-sh/tls/',
            port: {$shGate},
            verify: false,
            allowPrivate: true
         );
         \$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
         \$Server->configure(new Configs(
            host: '127.0.0.1',
            port: {$shPort1},
            workers: 1,
            AutoTLS: \$TLS,
            Listeners: [new Listener(host: '127.0.0.1', port: {$shPort2}, AutoTLS: \$TLS)]
         ));
         \$Server->on(Events::RequestReceived, static fn (\$R, \$S) => \$S->send(\$v));
         \$Server->start();
         PHP);
         $envSh = ['TMPDIR' => $shTmp] + (array) getenv();
         $ProcSh = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $srvSh],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$root}/sh.log", 'w'], 2 => ['file', "{$root}/sh.log", 'a']],
            $PipesSh,
            BOOTGLY_ROOT_BASE,
            $envSh
         );
         $pidSh = is_resource($ProcSh) ? (int) proc_get_status($ProcSh)['pid'] : 0;
         $shBefore = false;
         $shAfter = false;
         $shZeroLeft = false;
         try {
            $dl = hrtime(true) + 12_000_000_000;
            while (hrtime(true) < $dl) {
               $a1 = $AskHTTPS($shPort1);
               $a2 = $AskHTTPS($shPort2);
               if ($a1['ok'] && str_contains($a1['body'], 'v1') && $a2['ok'] && str_contains($a2['body'], 'v1')) {
                  $shBefore = true;
                  break;
               }
               usleep(100_000);
            }
            if ($shBefore) {
               foreach (glob("{$shTmp}/bootgly-tls-{$pidSh}-*") ?: [] as $masterDir) {
                  $Remove($masterDir);
               }
               file_put_contents("{$root}/sh-ver", 'v2');
               posix_kill($pidSh, SIGUSR2);
               $dl2 = hrtime(true) + 10_000_000_000;
               while (hrtime(true) < $dl2) {
                  $b1 = $AskHTTPS($shPort1);
                  $b2 = $AskHTTPS($shPort2);
                  if ($b1['ok'] && str_contains($b1['body'], 'v2') && $b2['ok'] && str_contains($b2['body'], 'v2')) {
                     $shAfter = true;
                     break;
                  }
                  usleep(100_000);
               }
            }
         }
         finally {
            if ($pidSh > 0) {
               posix_kill($pidSh, SIGINT);
               $dlStopSh = hrtime(true) + 5_000_000_000;
               while (is_resource($ProcSh) && proc_get_status($ProcSh)['running'] && hrtime(true) < $dlStopSh) {
                  usleep(50_000);
               }
               if (is_resource($ProcSh) && proc_get_status($ProcSh)['running']) {
                  proc_terminate($ProcSh, SIGKILL);
               }
            }
            is_resource($ProcSh) && proc_close($ProcSh);
            $shZeroLeft = (glob("{$shTmp}/bootgly-tls-*") ?: []) === [];
            $Remove($shTmp);
         }

         yield assert(
            assertion: $shBefore && $shAfter && $shZeroLeft,
            description: 'R3-F3 live: two listeners sharing one AutoTLS recover a wiped master private directory and reload cleanly to v2 on both ports with zero leftovers'
         );
      }
      finally {
         $Remove($root);
      }
   })
);
