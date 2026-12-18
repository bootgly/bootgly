<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\E2E_MultiListener;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_BINARY;
use const SIGKILL;
use const SIGTERM;
use const STREAM_CLIENT_CONNECT;
use function bin2hex;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function is_dir;
use function is_resource;
use function is_string;
use function microtime;
use function mkdir;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function openssl_x509_fingerprint;
use function posix_kill;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_starts_with;
use function stream_context_create;
use function stream_context_get_params;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use function usleep;
use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;


return new Test(
   description: 'Shared AutoTLS across 2 secondary listeners alongside a plain primary serves all 3 ports, redirects HTTP-01 and hot-rotates both TLS listeners via SIGURG',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Reserve = static function (): int {
         $Sock = stream_socket_server('tcp://127.0.0.1:0');
         if ($Sock === false) {
            throw new RuntimeException('Could not reserve loopback port.');
         }
         $name = (string) stream_socket_get_name($Sock, false);
         fclose($Sock);

         return (int) substr($name, (int) strrpos($name, ':') + 1);
      };

      $Fetch = static function (int $port, string $path, bool $TLS = false): array {
         $scheme = $TLS ? 'ssl' : 'tcp';
         $Socket = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $c,
            $m,
            1.0,
            STREAM_CLIENT_CONNECT,
            stream_context_create([
               'ssl' => [
                  'verify_peer' => false,
                  'verify_peer_name' => false,
                  'allow_self_signed' => true,
                  'capture_peer_cert' => $TLS,
               ],
            ])
         );
         if ($Socket === false) {
            return ['', ''];
         }
         $fingerprint = '';
         if ($TLS) {
            $params = stream_context_get_params($Socket);
            $PeerCert = $params['options']['ssl']['peer_certificate'] ?? null;
            if ($PeerCert !== null) {
               $fp = @openssl_x509_fingerprint($PeerCert, 'sha256');
               if (is_string($fp)) {
                  $fingerprint = $fp;
               }
            }
         }
         stream_set_timeout($Socket, 2);
         fwrite($Socket, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         $response = '';
         $expected = null;
         while (($chunk = @fread($Socket, 8192)) !== false && $chunk !== '') {
            $response .= $chunk;
            if ($expected === null && ($sep = strpos($response, "\r\n\r\n")) !== false) {
               if (preg_match('/^content-length:\s*(\d+)/mi', $response, $m) === 1) {
                  $expected = $sep + 4 + (int) $m[1];
               }
            }
            if ($expected !== null && strlen($response) >= $expected) {
               break;
            }
         }
         fclose($Socket);

         return [$response, $fingerprint];
      };

      $storage = sys_get_temp_dir() . '/bootgly-http-ml-autotls-e2e-' . getmypid() . '-' . bin2hex(random_bytes(4));
      $Process = null;
      $Pipes = [];
      $pid = 0;

      try {
         mkdir($storage, 0700, true);

         $plainPort = $Reserve();
         $tlsPort1 = $Reserve();
         $tlsPort2 = $Reserve();
         $gatePort = $Reserve();

         $Script = <<<'PHP'
<?php
$sid = posix_setsid();
if ($sid === false || $sid === -1) {
   exit(125);
}

define('BOOTGLY_STORAGE_BASE', getenv('ML_AT_STORAGE'));
$_SERVER['SCRIPT_FILENAME'] = '';
require getenv('ML_AT_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;

$AutoTLS = new AutoTLS(
   domains: ['localhost'],
   email: 'ml-autotls@bootgly.test',
   directory: 'https://127.0.0.1:1/directory',
   allowPrivate: true,
   path: getenv('ML_AT_STORAGE') . '/autotls/',
   port: (int) getenv('ML_AT_GATE'),
   options: ['verify_peer' => false]
);

class AutoTLSSwapServer extends HTTP_Server_CLI
{
   protected function tick (): void
   {
      $trigger = getenv('ML_AT_STORAGE') . '/swap.trigger';
      if (is_file($trigger)) {
         @unlink($trigger);
         $this->{'@swap'};
      }
      parent::tick();
   }
}

$Server = new AutoTLSSwapServer(Mode: Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('ML_AT_PLAIN'),
   workers: 1,
   Listeners: [
      new Listener(
         port: (int) getenv('ML_AT_TLS1'),
         AutoTLS: $AutoTLS,
         protocols: Protocols::Auto
      ),
      new Listener(
         port: (int) getenv('ML_AT_TLS2'),
         AutoTLS: $AutoTLS,
         protocols: Protocols::HTTP1
      ),
   ]
));
$Server->on(
   Events::RequestReceived,
   static fn ($Request, Response $Response): Response =>
      $Response->send("scheme={$Request->scheme};uri={$Request->URI}")
);
$Server->start();
PHP;

         $scriptPath = "{$storage}/server.php";
         file_put_contents($scriptPath, $Script);

         $env = (array) getenv();
         $env['ML_AT_STORAGE'] = $storage;
         $env['ML_AT_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $env['ML_AT_PLAIN'] = (string) $plainPort;
         $env['ML_AT_TLS1'] = (string) $tlsPort1;
         $env['ML_AT_TLS2'] = (string) $tlsPort2;
         $env['ML_AT_GATE'] = (string) $gatePort;

         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $scriptPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $env
         );
         $pid = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         if (isSet($Pipes[1]) && is_resource($Pipes[1])) {
            stream_set_blocking($Pipes[1], false);
         }
         if (isSet($Pipes[2]) && is_resource($Pipes[2])) {
            stream_set_blocking($Pipes[2], false);
         }

         $plainResp = '';
         $tlsResp1 = '';
         $tlsResp2 = '';
         $gateResp = '';
         $fpBefore1 = '';
         $fpBefore2 = '';
         $deadline = microtime(true) + 12.0;
         while (microtime(true) < $deadline) {
            [$plainResp] = $Fetch($plainPort, '/plain', false);
            [$tlsResp1, $fpBefore1] = $Fetch($tlsPort1, '/secure-auto', true);
            [$tlsResp2, $fpBefore2] = $Fetch($tlsPort2, '/secure-h1', true);
            [$gateResp] = $Fetch($gatePort, '/redirect-me', false);
            if ($plainResp !== '' && $tlsResp1 !== '' && $tlsResp2 !== '' && $gateResp !== '') {
               break;
            }
            usleep(80_000);
         }

         yield new Assertion(
            description: 'Plain primary, two shared AutoTLS secondary listeners (Auto + HTTP1) and HTTP-01 redirect helper all answer cleanly with matching initial cert'
         )
            ->expect([
               str_starts_with($plainResp, 'HTTP/1.1 200 OK') && str_contains($plainResp, 'scheme=http;uri=/plain'),
               str_starts_with($tlsResp1, 'HTTP/1.1 200 OK') && str_contains($tlsResp1, 'scheme=https;uri=/secure-auto'),
               str_starts_with($tlsResp2, 'HTTP/1.1 200 OK') && str_contains($tlsResp2, 'scheme=https;uri=/secure-h1'),
               $fpBefore1 !== '' && $fpBefore1 === $fpBefore2,
               str_starts_with($gateResp, 'HTTP/1.1 308') && str_contains($gateResp, "Location: https://localhost:{$tlsPort1}/redirect-me\r\n"),
            ])
            ->to->be([true, true, true, true, true])
            ->assert();

         // @ Wait until master finishes its initial Auto-TLS startup barrier and
         //   enters `serve()` (`Running in Foreground mode`) so SIGURG targets a
         //   fully converged master rather than racing the bootstrap handshake.
         $stdoutBuf = '';
         $readyDeadline = microtime(true) + 8.0;
         while (microtime(true) < $readyDeadline && str_contains($stdoutBuf, 'Running in Foreground mode') === false) {
            if (isSet($Pipes[1]) && is_resource($Pipes[1])) {
               $chunk = @fread($Pipes[1], 8192);
               if (is_string($chunk) && $chunk !== '') {
                  $stdoutBuf .= $chunk;
               }
            }
            if (str_contains($stdoutBuf, 'Running in Foreground mode')) {
               break;
            }
            usleep(40_000);
         }

         // @ Live hot certificate rotation across BOTH shared AutoTLS listeners via new forged cert + SIGURG
         $RotatedStore = new AutoTLS(
            domains: ['localhost'],
            email: 'ml-autotls@bootgly.test',
            directory: 'https://127.0.0.1:1/directory',
            allowPrivate: true,
            path: "{$storage}/autotls/",
            port: $gatePort,
            options: ['verify_peer' => false]
         );
         // Generate a fresh non-bootstrap SAN certificate generation and publish it into the store
         $sanConfig = "{$storage}/san.cnf";
         file_put_contents($sanConfig, <<<INI
         [req]
         distinguished_name = dn
         req_extensions = extensions
         [dn]
         [extensions]
         subjectAltName = DNS:localhost
         INI);
         $NewKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         $NewCSR = $NewKey !== false
            ? openssl_csr_new(['commonName' => 'localhost'], $NewKey, ['digest_alg' => 'sha256', 'config' => $sanConfig, 'req_extensions' => 'extensions'])
            : false;
         $NewCert = ($NewCSR !== false && $NewKey !== false)
            ? openssl_csr_sign($NewCSR, null, $NewKey, 90, ['digest_alg' => 'sha256', 'config' => $sanConfig, 'x509_extensions' => 'extensions'])
            : false;
         $rotatedOk = false;
         if ($NewCert !== false && $NewKey !== false) {
            $certPem = '';
            $keyPem = '';
            openssl_x509_export($NewCert, $certPem);
            openssl_pkey_export($NewKey, $keyPem);
            $RotatedStore->Certificates->install($certPem, $keyPem);
            file_put_contents("{$storage}/swap.trigger", '1');
            $expectedFp = (string) openssl_x509_fingerprint($certPem, 'sha256');
            $fpAfter1 = '';
            $fpAfter2 = '';
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline) {
               [, $fpAfter1] = $Fetch($tlsPort1, '/rotated-1', true);
               [, $fpAfter2] = $Fetch($tlsPort2, '/rotated-2', true);
               if ($fpAfter1 === $expectedFp && $fpAfter2 === $expectedFp && $fpAfter1 !== $fpBefore1) {
                  $rotatedOk = true;
                  break;
               }
               usleep(80_000);
            }
         }
         $RotatedStore->retire();

         yield new Assertion(
            description: 'Live SIGURG rotation updates BOTH shared AutoTLS listeners atomically to the new certificate generation'
         )
            ->expect($rotatedOk)
            ->to->be(true)
            ->assert();
      }
      finally {
         if ($pid > 1) {
            @posix_kill(-$pid, SIGTERM);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline && @posix_kill(-$pid, 0)) {
               usleep(50_000);
            }
            @posix_kill(-$pid, SIGKILL);
         }
         foreach ($Pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            @proc_close($Process);
         }
         if (is_dir($storage)) {
            $Iterator = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Iterator as $Entry) {
               $Entry->isDir()
                  ? @rmdir($Entry->getPathname())
                  : @unlink($Entry->getPathname());
            }
            @rmdir($storage);
         }
      }
   })
);
