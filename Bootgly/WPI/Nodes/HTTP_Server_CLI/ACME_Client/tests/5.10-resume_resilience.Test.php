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


use const BOOTGLY_ROOT_DIR;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_BINARY;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function assert;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function chmod;
use function chunk_split;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function getenv;
use function getmypid;
use function glob;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function openssl_csr_get_public_key;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function openssl_x509_export;
use function pcntl_fork;
use function pcntl_waitpid;
use function preg_match;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_repeat;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function strtr;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Account;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\OrderException;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\ProtocolException;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Exceptions\ServerException;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


return new Test(
   description: 'ACME resume resilience: created-age ceiling for stuck processing orders (Item 45) and single finalize retry on ready (Item 46)',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-acme-resume-' . getmypid() . '-' . bin2hex(random_bytes(4));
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

      $TLSConfig = "{$root}/ca.cnf";
      file_put_contents(
         $TLSConfig,
         "[req]\ndistinguished_name = dn\nreq_extensions = v3\nx509_extensions = v3\n[dn]\n[v3]\nsubjectAltName = DNS:localhost\n"
      );
      $openSSLOpts = [
         'config' => $TLSConfig,
         'digest_alg' => 'sha256',
         'private_key_bits' => 2048,
         'private_key_type' => OPENSSL_KEYTYPE_RSA,
         'req_extensions' => 'v3',
         'x509_extensions' => 'v3'
      ];

      // ! Test CA root + TLS server cert for mock HTTPS listener
      $CAKey = openssl_pkey_new($openSSLOpts);
      $CAReq = openssl_csr_new(['commonName' => 'Test Resume CA'], $CAKey, $openSSLOpts);
      $CACert = openssl_csr_sign($CAReq, null, $CAKey, 90, $openSSLOpts);
      $CACertPEM = '';
      openssl_x509_export($CACert, $CACertPEM);

      $TLSKey = openssl_pkey_new($openSSLOpts);
      $TLSReq = openssl_csr_new(['commonName' => 'localhost'], $TLSKey, $openSSLOpts);
      $TLSCert = openssl_csr_sign($TLSReq, $CACert, $CAKey, 90, $openSSLOpts);
      $tlsCertFile = "{$root}/tls.cert.pem";
      $tlsKeyFile = "{$root}/tls.key.pem";
      $tlsCertPEM = '';
      $tlsKeyPEM = '';
      openssl_x509_export($TLSCert, $tlsCertPEM);
      openssl_pkey_export($TLSKey, $tlsKeyPEM);
      file_put_contents($tlsCertFile, $tlsCertPEM);
      file_put_contents($tlsKeyFile, $tlsKeyPEM);

      // ! Pre-minted client keypair + matching signed certificate
      $LeafKey = openssl_pkey_new($openSSLOpts);
      $LeafReq = openssl_csr_new(['commonName' => 'localhost'], $LeafKey, $openSSLOpts);
      $LeafCert = openssl_csr_sign($LeafReq, $CACert, $CAKey, 90, $openSSLOpts);
      $leafCertPEM = '';
      $leafKeyPEM = '';
      openssl_x509_export($LeafCert, $leafCertPEM);
      openssl_pkey_export($LeafKey, $leafKeyPEM);
      $leafDetails = openssl_pkey_get_details($LeafKey);
      $leafPubPEM = is_array($leafDetails) ? ($leafDetails['key'] ?? '') : '';

      $HTTP = static function (
         int $code,
         string $status,
         string $body,
         array $headers = [],
         bool $withNonce = true
      ): string {
         $fields = [
            "HTTP/1.1 {$code} {$status}"
         ];
         if ($withNonce) {
            $fields[] = 'Replay-Nonce: ' . bin2hex(random_bytes(8));
         }
         $fields[] = 'Content-Length: ' . strlen($body);
         $fields[] = 'Connection: close';
         foreach ($headers as $name => $value) {
            $fields[] = "{$name}: {$value}";
         }

         return implode("\r\n", $fields) . "\r\n\r\n{$body}";
      };

      /**
       * Spin up a scripted local TLS ACME mock CA for one scenario.
       *
       * @param Closure(string, string, string, string): string $Responder
       * @param Closure(string): mixed $Action
       * @return array{mixed, null|Throwable, array<int,array{method:string,path:string,body:string}>}
       */
      $Run = static function (
         int $maxRequests,
         Closure $Responder,
         Closure $Action
      ) use ($tlsCertFile, $tlsKeyFile): array {
         $Context = stream_context_create([
            'ssl' => [
               'local_cert' => $tlsCertFile,
               'local_pk' => $tlsKeyFile,
               'verify_peer' => false
            ]
         ]);
         $Listener = stream_socket_server(
            'tls://127.0.0.1:0',
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $Context
         );
         if ($Listener === false) {
            return [null, new RuntimeException("TLS mock failed: {$message}", $code), []];
         }
         $address = stream_socket_get_name($Listener, false);
         $separator = is_string($address) ? strrpos($address, ':') : false;
         $port = $separator === false ? 0 : (int) substr($address, $separator + 1);
         $capture = (string) tempnam(sys_get_temp_dir(), 'bootgly-acme-res-');
         $PID = $port > 0 ? pcntl_fork() : -1;

         if ($PID === 0) {
            $base = "https://127.0.0.1:{$port}";
            $requests = [];
            for ($i = 0; $i < $maxRequests; $i++) {
               $Peer = @stream_socket_accept($Listener, 5.0);
               if ($Peer === false) {
                  break;
               }
               stream_set_timeout($Peer, 5);
               $input = '';
               while (! str_contains($input, "\r\n\r\n") && ! feof($Peer)) {
                  $chunk = @fread($Peer, 8192);
                  if ($chunk === false || $chunk === '') {
                     break;
                  }
                  $input .= $chunk;
               }
               $headEnd = strpos($input, "\r\n\r\n");
               $head = $headEnd === false ? $input : substr($input, 0, $headEnd);
               $body = $headEnd === false ? '' : substr($input, $headEnd + 4);
               preg_match('/^Content-Length:\s*(\d+)\s*$/mi', $head, $matches);
               $length = (int) ($matches[1] ?? 0);
               while (strlen($body) < $length && ! feof($Peer)) {
                  $chunk = @fread($Peer, $length - strlen($body));
                  if ($chunk === false || $chunk === '') {
                     break;
                  }
                  $body .= $chunk;
               }
               $lineEnd = strpos($head, "\r\n");
               $line = $lineEnd === false ? $head : substr($head, 0, $lineEnd);
               [$method, $path] = explode(' ', "{$line}  ");
               $requests[] = [
                  'method' => $method,
                  'path' => $path,
                  'body' => $body
               ];

               $rawResponse = $Responder($base, $method, $path, $body);
               $offset = 0;
               while ($offset < strlen($rawResponse)) {
                  $written = @fwrite($Peer, substr($rawResponse, $offset));
                  if ($written === false || $written === 0) {
                     break;
                  }
                  $offset += $written;
               }
               @fflush($Peer);
               @fclose($Peer);
            }

            file_put_contents($capture, (string) json_encode($requests));
            fclose($Listener);
            exit(0);
         }

         fclose($Listener);
         $value = null;
         $error = null;
         try {
            $value = $Action("https://127.0.0.1:{$port}");
         }
         catch (Throwable $Caught) {
            $error = $Caught;
         }

         if ($PID > 0) {
            pcntl_waitpid($PID, $status);
         }
         $raw = @file_get_contents($capture);
         @unlink($capture);
         $decoded = is_string($raw) ? json_decode($raw, true) : null;

         return [$value, $error, is_array($decoded) ? $decoded : []];
      };

      $SignFromJWS = static function (string $body) use ($CACert, $CAKey, $openSSLOpts): array {
         $JWS = json_decode($body, true);
         $b64 = is_array($JWS) && is_string($JWS['payload'] ?? null) ? $JWS['payload'] : '';
         $pad = (4 - strlen($b64) % 4) % 4;
         $payload = json_decode((string) base64_decode(strtr($b64, '-_', '+/') . str_repeat('=', $pad), true), true);
         $csrB64 = is_array($payload) && is_string($payload['csr'] ?? null) ? $payload['csr'] : '';
         $csrPad = (4 - strlen($csrB64) % 4) % 4;
         $der = (string) base64_decode(strtr($csrB64, '-_', '+/') . str_repeat('=', $csrPad), true);
         $PEM = "-----BEGIN CERTIFICATE REQUEST-----\n"
            . chunk_split(base64_encode($der), 64)
            . "-----END CERTIFICATE REQUEST-----\n";
         $Pub = openssl_csr_get_public_key($PEM);
         $pubDetails = $Pub !== false ? openssl_pkey_get_details($Pub) : false;
         $pubPEM = is_array($pubDetails) ? ($pubDetails['key'] ?? '') : '';
         $Signed = openssl_csr_sign($PEM, $CACert, $CAKey, 90, $openSSLOpts);
         $certPEM = '';
         if ($Signed !== false) {
            openssl_x509_export($Signed, $certPEM);
         }

         return [$certPEM, $pubPEM];
      };

      try {
         // # 1. Parameter security: ACME_Client::resume() marks $key #[SensitiveParameter]
         $KeyParam = new ReflectionParameter([ACME_Client::class, 'resume'], 'key');
         yield assert(
            assertion: $KeyParam->getAttributes(SensitiveParameter::class) !== [],
            description: 'ACME_Client::resume() $key carries #[SensitiveParameter]'
         );

         // # 2. Item 45 — ACME_Client::resume() ceiling matrix (stuck processing without expires)
         [$res45, $err45, $req45] = $Run(
            12,
            static function (string $base, string $method, string $path) use ($HTTP, $leafCertPEM): string {
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/stuck-no-expires') {
                  return $HTTP(200, 'OK', '{"status":"processing"}', ['Content-Type' => 'application/json']);
               }
               if ($path === '/ord/old-valid') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'valid',
                     'certificate' => "{$base}/cert/old"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/cert/old') {
                  return $HTTP(200, 'OK', $leafCertPEM, ['Content-Type' => 'application/pem-certificate-chain']);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafCertPEM): array {
               $Client = new ACME_Client(
                  new Account("{$root}/acct45/", 2048),
                  "{$base}/directory",
                  verify: false,
                  polls: 2,
                  wait: 0.05,
                  allowPrivate: true
               );
               $Client->register('item45@bootgly.test', true);

               // 2a) Old created (30 days ago), stuck processing without expires → null (abandon!)
               $oldAbandoned = $Client->resume("{$base}/ord/stuck-no-expires", created: time() - 30 * 86400) === null;
               // 2b) Exactly at PENDING_CEILING (24h) → null (abandon!)
               $atCeilingAbandoned = $Client->resume("{$base}/ord/stuck-no-expires", created: time() - ACME_Client::PENDING_CEILING) === null;
               // 2c) Malformed / zero / negative / far-future created → null (cannot pin stuck order!)
               $zeroAbandoned = $Client->resume("{$base}/ord/stuck-no-expires", created: 0) === null;
               $negAbandoned = $Client->resume("{$base}/ord/stuck-no-expires", created: -100) === null;
               $futureAbandoned = $Client->resume("{$base}/ord/stuck-no-expires", created: time() + ACME_Client::PENDING_SKEW + 60) === null;
               // 2d) Already valid order with 30-day-old created → STILL downloads!
               $oldValidDownloaded = $Client->resume("{$base}/ord/old-valid", created: time() - 30 * 86400) === $leafCertPEM;
               // 2e) Fresh created (60s old), stuck processing → keeps polling and throws OrderException!
               $freshThrew = false;
               try {
                  $Client->resume("{$base}/ord/stuck-no-expires", created: time() - 60);
               }
               catch (OrderException) {
                  $freshThrew = true;
               }

               return [
                  'oldAbandoned' => $oldAbandoned,
                  'atCeilingAbandoned' => $atCeilingAbandoned,
                  'zeroAbandoned' => $zeroAbandoned,
                  'negAbandoned' => $negAbandoned,
                  'futureAbandoned' => $futureAbandoned,
                  'oldValidDownloaded' => $oldValidDownloaded,
                  'freshThrew' => $freshThrew
               ];
            }
         );

         yield assert(
            assertion: $err45 === null
               && is_array($res45)
               && $res45['oldAbandoned'] === true
               && $res45['atCeilingAbandoned'] === true
               && $res45['zeroAbandoned'] === true
               && $res45['negAbandoned'] === true
               && $res45['futureAbandoned'] === true
               && $res45['oldValidDownloaded'] === true
               && $res45['freshThrew'] === true,
            description: 'Item 45: ACME_Client::resume() abandons stuck processing orders past PENDING_CEILING or with invalid/future created, downloads valid orders, and keeps fresh processing orders'
         );

         // # 3. Item 45 end-to-end AutoTLS::renew(): 30-day-old pending.json stuck in processing → abandons #1, issues #2!
         [$res45e2e, $err45e2e, $req45e2e] = $Run(
            10,
            static function (string $base, string $method, string $path, string $body) use ($HTTP, $SignFromJWS): string {
               static $issuedCert = '';
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/1') {
                  // Stuck in processing forever, NO expires field
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'processing',
                     'finalize' => "{$base}/fin/1",
                     'authorizations' => ["{$base}/auth/1"]
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/order') {
                  return $HTTP(201, 'Created', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/2",
                     'authorizations' => ["{$base}/auth/2"]
                  ]), ['Content-Type' => 'application/json', 'Location' => "{$base}/ord/2"]);
               }
               if ($path === '/auth/2') {
                  return $HTTP(200, 'OK', '{"status":"valid","challenges":[]}', ['Content-Type' => 'application/json']);
               }
               if ($path === '/ord/2') {
                  $status = $issuedCert === '' ? 'ready' : 'valid';
                  $payload = [
                     'status' => $status,
                     'finalize' => "{$base}/fin/2",
                     'authorizations' => ["{$base}/auth/2"]
                  ];
                  if ($status === 'valid') {
                     $payload['certificate'] = "{$base}/cert/2";
                  }

                  return $HTTP(200, 'OK', (string) json_encode($payload), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/2') {
                  [$issuedCert] = $SignFromJWS($body);

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'valid',
                     'finalize' => "{$base}/fin/2",
                     'certificate' => "{$base}/cert/2"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/cert/2') {
                  return $HTTP(200, 'OK', $issuedCert, ['Content-Type' => 'application/pem-certificate-chain']);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM): array {
               $AutoTLS = new AutoTLS(
                  domains: ['localhost'],
                  email: 'item45e2e@bootgly.test',
                  directory: "{$base}/directory",
                  path: "{$root}/tls45e2e/",
                  port: 18251,
                  verify: false,
                  allowPrivate: true
               );
               $AutoTLS->forge();
               $store = $AutoTLS->Certificates->path;
               // Plant a 30-day-old pending.json + pending.key.pem for order #1
               file_put_contents("{$store}pending.key.pem", $leafKeyPEM);
               file_put_contents("{$store}pending.json", (string) json_encode([
                  'order' => "{$base}/ord/1",
                  'identity' => $AutoTLS->identity,
                  'keyHash' => hash('sha256', $leafKeyPEM),
                  'created' => time() - 30 * 86400
               ]));

               $installed = $AutoTLS->renew();
               $pendingLeft = glob("{$store}pending.*") ?: [];
               $healthy = $AutoTLS->check();
               $AutoTLS->retire();

               return [
                  'installed' => $installed,
                  'pendingLeft' => $pendingLeft,
                  'healthy' => $healthy
               ];
            }
         );

         $paths45 = [];
         foreach ($req45e2e as $r) {
            $paths45[] = $r['path'];
         }
         yield assert(
            assertion: $err45e2e === null
               && is_array($res45e2e)
               && $res45e2e['installed'] === true
               && $res45e2e['healthy'] === true
               && $res45e2e['pendingLeft'] === []
               && in_array('/ord/1', $paths45, true)
               && in_array('/order', $paths45, true)
               && in_array('/fin/2', $paths45, true),
            description: 'Item 45 end-to-end: AutoTLS::renew() abandons 30-day-old stuck processing order without expires, places order #2, and installs the certificate'
         );

         // # 4. Item 45 malformed pending.json metadata: missing/non-int created or bad finalize URL is discarded
         $AutoBadMeta = new AutoTLS(
            domains: ['localhost'],
            email: 'badmeta@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            path: "{$root}/tls-badmeta/",
            port: 18252,
            verify: false,
            allowPrivate: true
         );
         $AutoBadMeta->forge();
         $badMetaStore = $AutoBadMeta->Certificates->path;
         $ResumePrivate = new ReflectionMethod(AutoTLS::class, 'resume');
         $DummyClient = new ACME_Client(
            $AutoBadMeta->Account,
            $AutoBadMeta->directory,
            verify: false,
            allowPrivate: true
         );
         $badMetaOK = true;
         foreach ([
            ['order' => 'https://127.0.0.1:1/ord/1', 'identity' => $AutoBadMeta->identity, 'keyHash' => hash('sha256', $leafKeyPEM)],
            ['order' => 'https://127.0.0.1:1/ord/1', 'identity' => $AutoBadMeta->identity, 'keyHash' => hash('sha256', $leafKeyPEM), 'created' => 'bad'],
            ['order' => 'https://127.0.0.1:1/ord/1', 'identity' => $AutoBadMeta->identity, 'keyHash' => hash('sha256', $leafKeyPEM), 'created' => 0],
            ['order' => 'https://127.0.0.1:1/ord/1', 'identity' => $AutoBadMeta->identity, 'keyHash' => hash('sha256', $leafKeyPEM), 'created' => time(), 'finalize' => 'http://evil.test/fin'],
         ] as $badPayload) {
            file_put_contents("{$badMetaStore}pending.key.pem", $leafKeyPEM);
            file_put_contents("{$badMetaStore}pending.json", (string) json_encode($badPayload));
            $resumed = $ResumePrivate->invoke($AutoBadMeta, $DummyClient);
            if ($resumed !== null || is_file("{$badMetaStore}pending.json") || is_file("{$badMetaStore}pending.key.pem")) {
               $badMetaOK = false;
            }
         }
         $AutoBadMeta->retire();

         yield assert(
            assertion: $badMetaOK,
            description: 'AutoTLS::resume() discards pending.json with missing/invalid created or non-HTTPS finalize URL before any network call'
         );

         // # 5. Item 46 — ACME_Client::resume() on `ready`: matrix of re-finalize behaviors
         [$res46, $err46, $req46] = $Run(
            22,
            static function (string $base, string $method, string $path, string $body) use ($HTTP, $SignFromJWS, $leafCertPEM): string {
               static $state = [];
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }

               // 5a) ready → finalize → processing → valid
               if ($path === '/ord/ready-proc') {
                  $st = $state['ready-proc'] ?? 'ready';
                  if ($st === 'processing') {
                     $state['ready-proc'] = 'valid';
                     return $HTTP(200, 'OK', (string) json_encode([
                        'status' => 'valid',
                        'finalize' => "{$base}/fin/ready-proc",
                        'certificate' => "{$base}/cert/ready-proc"
                     ]), ['Content-Type' => 'application/json']);
                  }

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => $st,
                     'finalize' => "{$base}/fin/ready-proc"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-proc') {
                  [$cert] = $SignFromJWS($body);
                  $state['cert-ready-proc'] = $cert;
                  $state['ready-proc'] = 'processing';

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'processing',
                     'finalize' => "{$base}/fin/ready-proc"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/cert/ready-proc') {
                  return $HTTP(200, 'OK', (string) ($state['cert-ready-proc'] ?? ''), ['Content-Type' => 'application/pem-certificate-chain']);
               }

               // 5b) ready → finalize returns valid immediately
               if ($path === '/ord/ready-direct') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/ready-direct"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-direct') {
                  [$cert] = $SignFromJWS($body);
                  $state['cert-ready-direct'] = $cert;

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'valid',
                     'certificate' => "{$base}/cert/ready-direct"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/cert/ready-direct') {
                  return $HTTP(200, 'OK', (string) ($state['cert-ready-direct'] ?? ''), ['Content-Type' => 'application/pem-certificate-chain']);
               }

               // 5c) ready → finalize returns 403 orderNotReady (first finalize just finished!) → re-poll sees valid!
               if ($path === '/ord/ready-race') {
                  $seen = (int) ($state['ready-race-polls'] ?? 0);
                  $state['ready-race-polls'] = $seen + 1;
                  if ($seen === 0) {
                     return $HTTP(200, 'OK', (string) json_encode([
                        'status' => 'ready',
                        'finalize' => "{$base}/fin/ready-race"
                     ]), ['Content-Type' => 'application/json']);
                  }

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'valid',
                     'certificate' => "{$base}/cert/race"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-race') {
                  return $HTTP(403, 'Forbidden', (string) json_encode([
                     'type' => 'urn:ietf:params:acme:error:orderNotReady',
                     'detail' => 'already valid'
                  ]), ['Content-Type' => 'application/problem+json']);
               }
               if ($path === '/cert/race') {
                  return $HTTP(200, 'OK', $leafCertPEM, ['Content-Type' => 'application/pem-certificate-chain']);
               }

               // 5d) ready → finalize returns 400 badCSR → abandon (null)
               if ($path === '/ord/ready-400') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/ready-400"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-400') {
                  return $HTTP(400, 'Bad Request', (string) json_encode([
                     'type' => 'urn:ietf:params:acme:error:badCSR',
                     'detail' => 'rejected'
                  ]), ['Content-Type' => 'application/problem+json']);
               }

               // 5e) ready → finalize returns 200 ready → next poll STILL ready → abandon without 2nd finalize!
               if ($path === '/ord/ready-stuck') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/ready-stuck"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-stuck') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/ready-stuck"
                  ]), ['Content-Type' => 'application/json']);
               }

               // 5f) ready → finalize returns 503 → rethrow ServerException (transient!)
               if ($path === '/ord/ready-503') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/ready-503"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/ready-503') {
                  return $HTTP(503, 'Service Unavailable', (string) json_encode([
                     'type' => 'urn:ietf:params:acme:error:serverInternal',
                     'detail' => 'busy'
                  ]), ['Content-Type' => 'application/problem+json']);
               }

               // 5g) ready with unapproved foreign finalize origin → null without contacting foreign host
               if ($path === '/ord/ready-foreign') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => 'https://unapproved.example.invalid/fin'
                  ]), ['Content-Type' => 'application/json']);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM, $leafCertPEM): array {
               $Client = new ACME_Client(
                  new Account("{$root}/acct46/", 2048),
                  "{$base}/directory",
                  verify: false,
                  polls: 4,
                  wait: 0.05,
                  allowPrivate: true
               );
               $Client->register('item46@bootgly.test', true);

               $certProc = $Client->resume("{$base}/ord/ready-proc", created: time(), key: $leafKeyPEM, domains: ['localhost']);
               $certDirect = $Client->resume("{$base}/ord/ready-direct", created: time(), key: $leafKeyPEM, domains: ['localhost']);
               $certRace = $Client->resume("{$base}/ord/ready-race", created: time(), key: $leafKeyPEM, domains: ['localhost']);
               $abandoned400 = $Client->resume("{$base}/ord/ready-400", created: time(), key: $leafKeyPEM, domains: ['localhost']) === null;
               $abandonedStuck = $Client->resume("{$base}/ord/ready-stuck", created: time(), key: $leafKeyPEM, domains: ['localhost']) === null;
               $abandonedForeign = $Client->resume("{$base}/ord/ready-foreign", created: time(), key: $leafKeyPEM, domains: ['localhost']) === null;
               $threw503 = false;
               try {
                  $Client->resume("{$base}/ord/ready-503", created: time(), key: $leafKeyPEM, domains: ['localhost']);
               }
               catch (ServerException $Exception) {
                  $threw503 = $Exception->status === 503;
               }

               return [
                  'procOK' => is_string($certProc) && str_contains($certProc, 'BEGIN CERTIFICATE'),
                  'directOK' => is_string($certDirect) && str_contains($certDirect, 'BEGIN CERTIFICATE'),
                  'raceOK' => $certRace === $leafCertPEM,
                  'abandoned400' => $abandoned400,
                  'abandonedStuck' => $abandonedStuck,
                  'abandonedForeign' => $abandonedForeign,
                  'threw503' => $threw503
               ];
            }
         );

         $stuckFinalizes = 0;
         $procFinalizePubOK = false;
         foreach ($req46 as $r) {
            if ($r['path'] === '/fin/ready-stuck') {
               $stuckFinalizes++;
            }
            if ($r['path'] === '/fin/ready-proc') {
               [, $sentPub] = $SignFromJWS($r['body']);
               $procFinalizePubOK = $sentPub === $leafPubPEM;
            }
         }

         yield assert(
            assertion: $err46 === null
               && is_array($res46)
               && $res46['procOK'] === true
               && $procFinalizePubOK === true
               && $res46['directOK'] === true
               && $res46['raceOK'] === true
               && $res46['abandoned400'] === true
               && $res46['abandonedStuck'] === true
               && $stuckFinalizes === 1
               && $res46['abandonedForeign'] === true
               && $res46['threw503'] === true,
            description: 'Item 46: ACME_Client::resume() re-finalizes ready once with stored key, recovers orderNotReady race, abandons 4xx/stuck-ready/foreign-origin, and rethrows 5xx'
         );

         // # 6. Item 46 end-to-end AutoTLS::renew(): pending order #1 in `ready` → 0 newOrder, 1 finalize, CA cert installed!
         [$res46e2e, $err46e2e, $req46e2e] = $Run(
            7,
            static function (string $base, string $method, string $path, string $body) use ($HTTP, $SignFromJWS): string {
               static $signed = '';
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/1') {
                  if ($signed !== '') {
                     return $HTTP(200, 'OK', (string) json_encode([
                        'status' => 'valid',
                        'finalize' => "{$base}/fin/1",
                        'certificate' => "{$base}/cert/1"
                     ]), ['Content-Type' => 'application/json']);
                  }

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/1"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/1') {
                  [$signed] = $SignFromJWS($body);

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'processing',
                     'finalize' => "{$base}/fin/1"
                  ]), ['Content-Type' => 'application/json', 'Retry-After' => '1']);
               }
               if ($path === '/cert/1') {
                  return $HTTP(200, 'OK', $signed, ['Content-Type' => 'application/pem-certificate-chain']);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM): array {
               $AutoTLS = new AutoTLS(
                  domains: ['localhost'],
                  email: 'item46e2e@bootgly.test',
                  directory: "{$base}/directory",
                  path: "{$root}/tls46e2e/",
                  port: 18253,
                  verify: false,
                  allowPrivate: true
               );
               $AutoTLS->forge();
               $Hold = new ReflectionMethod(AutoTLS::class, 'hold');
               $Hold->invoke($AutoTLS, "{$base}/ord/1", $leafKeyPEM, "{$base}/fin/1");

               $meta = json_decode((string) file_get_contents("{$AutoTLS->Certificates->path}pending.json"), true);
               $savedFinalize = is_array($meta) && ($meta['finalize'] ?? null) === "{$base}/fin/1";

               $installed = $AutoTLS->renew();
               $healthy = $AutoTLS->check();
               $pendingLeft = glob("{$AutoTLS->Certificates->path}pending.*") ?: [];
               $AutoTLS->retire();

               return [
                  'savedFinalize' => $savedFinalize,
                  'installed' => $installed,
                  'healthy' => $healthy,
                  'pendingLeft' => $pendingLeft
               ];
            }
         );

         $newOrders46 = 0;
         $finalizes46 = 0;
         foreach ($req46e2e as $r) {
            if ($r['path'] === '/order') {
               $newOrders46++;
            }
            if ($r['path'] === '/fin/1') {
               $finalizes46++;
            }
         }

         yield assert(
            assertion: $err46e2e === null
               && is_array($res46e2e)
               && $res46e2e['savedFinalize'] === true
               && $res46e2e['installed'] === true
               && $res46e2e['healthy'] === true
               && $res46e2e['pendingLeft'] === []
               && $newOrders46 === 0
               && $finalizes46 === 1,
            description: 'Item 46 end-to-end: AutoTLS::renew() resumes ready pending order with 0 newOrder, 1 finalize using stored key, and installs the certificate'
         );

         // # 7. Mutation kills (L2-1/M1, L2-3/M4, L2-4/M12):
         //   - 30-day-old `ready` order returns null with 0 finalize calls
         //   - near-ceiling `Retry-After: 5` caps wait and returns null in < 3s
         //   - `polls: 1` + `403 orderNotReady` grants one extra poll to observe `valid`
         [$resMut, $errMut, $reqMut] = $Run(
            12,
            static function (string $base, string $method, string $path) use ($HTTP, $leafCertPEM): string {
               static $onrPolls = 0;
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/old-ready') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/old-ready"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/ord/near-ceiling') {
                  return $HTTP(200, 'OK', '{"status":"processing"}', [
                     'Content-Type' => 'application/json',
                     'Retry-After' => '5'
                  ]);
               }
               if ($path === '/ord/polls1-onr') {
                  $onrPolls++;
                  if ($onrPolls === 1) {
                     return $HTTP(200, 'OK', (string) json_encode([
                        'status' => 'ready',
                        'finalize' => "{$base}/fin/polls1-onr"
                     ]), ['Content-Type' => 'application/json']);
                  }

                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'valid',
                     'certificate' => "{$base}/cert/polls1"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/polls1-onr') {
                  return $HTTP(403, 'Forbidden', (string) json_encode([
                     'type' => 'urn:ietf:params:acme:error:orderNotReady',
                     'detail' => 'already finalized'
                  ]), ['Content-Type' => 'application/problem+json']);
               }
               if ($path === '/cert/polls1') {
                  return $HTTP(200, 'OK', $leafCertPEM, ['Content-Type' => 'application/pem-certificate-chain']);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM, $leafCertPEM): array {
               $Account = new Account("{$root}/acct-mut/", 2048);
               $Client2 = new ACME_Client(
                  $Account,
                  "{$base}/directory",
                  verify: false,
                  polls: 2,
                  wait: 10.0,
                  allowPrivate: true
               );
               $Client2->register('mut@bootgly.test', true);

               $oldReadyNull = $Client2->resume(
                  "{$base}/ord/old-ready",
                  created: time() - 30 * 86400,
                  key: $leafKeyPEM,
                  domains: ['localhost']
               ) === null;

               $t0 = microtime(true);
               $nearCeilingNull = $Client2->resume(
                  "{$base}/ord/near-ceiling",
                  created: time() - (ACME_Client::PENDING_CEILING - 1)
               ) === null;
               $nearElapsed = microtime(true) - $t0;

               $Client1 = new ACME_Client(
                  $Account,
                  "{$base}/directory",
                  verify: false,
                  polls: 1,
                  wait: 0.05,
                  allowPrivate: true
               );
               $polls1OnrCert = $Client1->resume(
                  "{$base}/ord/polls1-onr",
                  created: time(),
                  key: $leafKeyPEM,
                  domains: ['localhost']
               );

               return [
                  'oldReadyNull' => $oldReadyNull,
                  'nearCeilingNull' => $nearCeilingNull,
                  'nearElapsed' => $nearElapsed,
                  'polls1OnrOK' => $polls1OnrCert === $leafCertPEM
               ];
            }
         );

         $oldReadyFinalizes = 0;
         foreach ($reqMut as $r) {
            if ($r['path'] === '/fin/old-ready') {
               $oldReadyFinalizes++;
            }
         }

         yield assert(
            assertion: $errMut === null
               && is_array($resMut)
               && $resMut['oldReadyNull'] === true
               && $oldReadyFinalizes === 0
               && $resMut['nearCeilingNull'] === true
               && $resMut['nearElapsed'] < 3.0
               && $resMut['polls1OnrOK'] === true,
            description: 'Mutation kills: 30d-old ready sends 0 finalizes (M1), near-ceiling caps Retry-After wait < 3s (M4), and polls: 1 orderNotReady polls once more (M12)'
         );

         // # 8. L1-03: Transient ProtocolException on newNonce 503 HTML / finalize 307
         //   and local TMPDIR failure during CSR DER build propagate and preserve pending.json
         [$resL103a, $errL103a] = $Run(
            5,
            static function (string $base, string $method, string $path) use ($HTTP): string {
               static $nonceCount = 0;
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json'], withNonce: false);
               }
               if ($path === '/nonce') {
                  $nonceCount++;
                  if ($nonceCount === 1) {
                     return $HTTP(200, 'OK', '');
                  }

                  return $HTTP(503, 'Service Unavailable', '<html>503 Proxy Outage</html>', ['Content-Type' => 'text/html'], withNonce: false);
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/1') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/1"
                  ]), ['Content-Type' => 'application/json'], withNonce: false);
               }
               if ($path === '/fin/1') {
                  return $HTTP(400, 'Bad Request', '{"type":"urn:ietf:params:acme:error:badNonce","detail":"stale"}', ['Content-Type' => 'application/problem+json'], withNonce: false);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM): array {
               $Auto = new AutoTLS(
                  domains: ['localhost'],
                  email: 'l103a@bootgly.test',
                  directory: "{$base}/directory",
                  path: "{$root}/tls-l103a/",
                  port: 18254,
                  verify: false,
                  allowPrivate: true
               );
               $Auto->forge();
               $Hold = new ReflectionMethod(AutoTLS::class, 'hold');
               $Hold->invoke($Auto, "{$base}/ord/1", $leafKeyPEM, "{$base}/fin/1");
               $threwProto = false;
               try {
                  $Auto->renew();
               }
               catch (ProtocolException) {
                  $threwProto = true;
               }
               $kept = is_file("{$Auto->Certificates->path}pending.json");
               $Auto->retire();

               return ['threwProto' => $threwProto, 'kept' => $kept];
            }
         );

         [$resL103b, $errL103b, $reqL103b] = $Run(
            5,
            static function (string $base, string $method, string $path) use ($HTTP): string {
               if ($path === '/directory') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'newNonce' => "{$base}/nonce",
                     'newAccount' => "{$base}/account",
                     'newOrder' => "{$base}/order"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/nonce') {
                  return $HTTP(200, 'OK', '');
               }
               if ($path === '/account') {
                  return $HTTP(201, 'Created', '{"status":"valid"}', [
                     'Content-Type' => 'application/json',
                     'Location' => "{$base}/acct/1"
                  ]);
               }
               if ($path === '/ord/1') {
                  return $HTTP(200, 'OK', (string) json_encode([
                     'status' => 'ready',
                     'finalize' => "{$base}/fin/1"
                  ]), ['Content-Type' => 'application/json']);
               }
               if ($path === '/fin/1') {
                  return $HTTP(307, 'Temporary Redirect', '', ['Location' => "{$base}/maint"]);
               }

               return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
            },
            static function (string $base) use ($root, $leafKeyPEM): array {
               $Auto = new AutoTLS(
                  domains: ['localhost'],
                  email: 'l103b@bootgly.test',
                  directory: "{$base}/directory",
                  path: "{$root}/tls-l103b/",
                  port: 18255,
                  verify: false,
                  allowPrivate: true
               );
               $Auto->forge();
               $Hold = new ReflectionMethod(AutoTLS::class, 'hold');
               $Hold->invoke($Auto, "{$base}/ord/1", $leafKeyPEM, "{$base}/fin/1");
               $threwProto = false;
               try {
                  $Auto->renew();
               }
               catch (ProtocolException) {
                  $threwProto = true;
               }
               $kept = is_file("{$Auto->Certificates->path}pending.json");
               $Auto->retire();

               return ['threwProto' => $threwProto, 'kept' => $kept];
            }
         );

         $roTmp = "{$root}/ro-tmp";
         mkdir($roTmp, 0500);
         try {
            [$resL103c, $errL103c, $reqL103c] = $Run(
               4,
               static function (string $base, string $method, string $path) use ($HTTP): string {
                  if ($path === '/directory') {
                     return $HTTP(200, 'OK', (string) json_encode([
                        'newNonce' => "{$base}/nonce",
                        'newAccount' => "{$base}/account",
                        'newOrder' => "{$base}/order"
                     ]), ['Content-Type' => 'application/json']);
                  }
                  if ($path === '/nonce') {
                     return $HTTP(200, 'OK', '');
                  }
                  if ($path === '/account') {
                     return $HTTP(201, 'Created', '{"status":"valid"}', [
                        'Content-Type' => 'application/json',
                        'Location' => "{$base}/acct/1"
                     ]);
                  }
                  if ($path === '/ord/1') {
                     return $HTTP(200, 'OK', (string) json_encode([
                        'status' => 'ready',
                        'finalize' => "{$base}/fin/1"
                     ]), ['Content-Type' => 'application/json']);
                  }

                  return $HTTP(404, 'Not Found', '{}', ['Content-Type' => 'application/json']);
               },
               static function (string $base) use ($root, $leafKeyPEM, $roTmp): array {
                  $Auto = new AutoTLS(
                     domains: ['localhost'],
                     email: 'l103c@bootgly.test',
                     directory: "{$base}/directory",
                     path: "{$root}/tls-l103c/",
                     port: 18256,
                     verify: false,
                     allowPrivate: true
                  );
                  $Auto->forge();
                  $Hold = new ReflectionMethod(AutoTLS::class, 'hold');
                  $Hold->invoke($Auto, "{$base}/ord/1", $leafKeyPEM, "{$base}/fin/1");
                  $storePath = $Auto->Certificates->path;
                  $Auto->retire();

                  // ! PHP caches `sys_get_temp_dir()` per process on first call,
                  //   so run `AutoTLS::renew()` in a fresh PHP child with
                  //   `TMPDIR` pointing at the unwritable directory from birth.
                  $runner = "{$root}/l103c-child.php";
                  file_put_contents($runner, <<<'PHP'
                  <?php
                  [, $autoboot, $base, $tlsPath] = $argv;
                  $_SERVER['SCRIPT_FILENAME'] = '';
                  require $autoboot;
                  $Auto = new Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS(
                     domains: ['localhost'],
                     email: 'l103c@bootgly.test',
                     directory: "{$base}/directory",
                     path: $tlsPath,
                     port: 18256,
                     verify: false,
                     allowPrivate: true
                  );
                  $threwLocal = false;
                  try {
                     $Auto->renew();
                  }
                  catch (Throwable) {
                     $threwLocal = true;
                  }
                  $Auto->retire();
                  echo $threwLocal ? 'THREW' : 'NO_THROW';
                  PHP);

                  $Pipes = [];
                  $Process = proc_open(
                     [PHP_BINARY, $runner, BOOTGLY_ROOT_DIR . 'autoboot.php', $base, "{$root}/tls-l103c/"],
                     [
                        0 => ['file', '/dev/null', 'r'],
                        1 => ['pipe', 'w'],
                        2 => ['file', '/dev/null', 'w']
                     ],
                     $Pipes,
                     BOOTGLY_ROOT_DIR,
                     [
                        'TMPDIR' => $roTmp,
                        'PATH' => (string) getenv('PATH')
                     ]
                  );
                  $output = '';
                  if (is_resource($Process)) {
                     $output = (string) stream_get_contents($Pipes[1]);
                     fclose($Pipes[1]);
                     proc_close($Process);
                  }
                  $kept = is_file("{$storePath}pending.json");

                  return ['threwLocal' => $output === 'THREW', 'kept' => $kept];
               }
            );
         }
         finally {
            @chmod($roTmp, 0700);
         }

         $burnedL103b = false;
         foreach ($reqL103b as $r) {
            if ($r['path'] === '/order') {
               $burnedL103b = true;
            }
         }
         $burnedL103c = false;
         foreach ($reqL103c as $r) {
            if ($r['path'] === '/order') {
               $burnedL103c = true;
            }
         }

         yield assert(
            assertion: $errL103a === null
               && is_array($resL103a) && $resL103a['threwProto'] === true && $resL103a['kept'] === true
               && $errL103b === null
               && is_array($resL103b) && $resL103b['threwProto'] === true && $resL103b['kept'] === true && $burnedL103b === false
               && $errL103c === null
               && is_array($resL103c) && $resL103c['threwLocal'] === true && $resL103c['kept'] === true && $burnedL103c === false,
            description: 'L1-03: newNonce 503 HTML, finalize 307 redirect, and unwritable TMPDIR during CSR DER build propagate without discarding pending.json or burning a new order'
         );
      }
      finally {
         $Clean($root);
      }
   }
);
