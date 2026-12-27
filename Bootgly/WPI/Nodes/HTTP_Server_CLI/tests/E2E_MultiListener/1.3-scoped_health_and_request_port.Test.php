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


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGKILL;
use const SIGTERM;
use const STREAM_CLIENT_CONNECT;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function is_dir;
use function is_resource;
use function microtime;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function rmdir;
use function stream_context_create;
use function stream_set_timeout;
use function stream_socket_client;
use function strpos;
use function substr;
use function unlink;
use function usleep;
use function var_export;
use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


return new Test(
   description: 'Scoped listener health responds only on chosen listeners and Request exposes listener + serverPort over HTTP/1.1 and HTTP/2',
   skip: function_exists('posix_kill') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $portPublic = Ports::reserve();
      $portInternal = Ports::reserve();
      $tempRoot = Temporaries::reserve('ml-health-port');
      $script = "{$tempRoot}/server.php";
      $storage = "{$tempRoot}/storage/";

      $cert = BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem';
      $key = BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem';
      $root = BOOTGLY_ROOT_DIR;

      $scriptBody = "<?php\n"
         . "\$_SERVER['SCRIPT_FILENAME'] = '';\n"
         . "@mkdir(" . var_export($storage, true) . ", 0700, true);\n"
         . "putenv('BOOTGLY_STORAGE_DIR=' . " . var_export($storage, true) . ");\n"
         . "require " . var_export($root . 'autoboot.php', true) . ";\n"
         . "use Bootgly\\ACI\\Logs\\Data\\Display;\n"
         . "use Bootgly\\API\\Endpoints\\Server\\Modes;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Configs;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Configs\\Listener;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Events;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Request;\n"
         . "use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response;\n"
         . "Display::show(Display::NONE);\n"
         . "\$tls = ['local_cert' => " . var_export($cert, true) . ", 'local_pk' => " . var_export($key, true) . ", 'verify_peer' => false];\n"
         . "\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);\n"
         . "\$Server->configure(new Configs(host: '127.0.0.1', port: {$portPublic}, workers: 2, secure: \$tls, Listeners: [\n"
         . "   new Listener(host: '127.0.0.1', port: {$portInternal}, secure: \$tls, health: '/saude'),\n"
         . "   new Listener(host: '127.0.0.1', port: 0, health: false)\n"
         . "]));\n"
         . "\$Server->on(Events::RequestReceived, static function (Request \$Request, Response \$Response): Response {\n"
         . "   if (\$Request->URI === '/ephemeral') {\n"
         . "      return \$Response->send((string) (HTTP_Server_CLI::\$ports[2] ?? 0));\n"
         . "   }\n"
         . "   return \$Response->send(\"app:L{\$Request->listener}:P{\$Request->serverPort}:{\$Request->protocol}:{\$Request->URI}\");\n"
         . "});\n"
         . "\$Server->start();\n";
      file_put_contents($script, $scriptBody);

      $Proc = proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', $script],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes
      );
      if (is_resource($Proc) === false) {
         @unlink($script);
         @rmdir($tempRoot);
         yield new Assertion(description: 'Spawned multi-listener child')->expect(false)->to->be(true)->assert();

         return;
      }

      try {
         // @ Wait until both TLS ports accept connections
         $ready = false;
         $deadline = microtime(true) + 6.0;
         while (microtime(true) < $deadline) {
            $ok = true;
            foreach ([$portPublic, $portInternal] as $p) {
               $Probe = @stream_socket_client("tcp://127.0.0.1:{$p}", $e, $es, 0.2, STREAM_CLIENT_CONNECT);
               if (is_resource($Probe)) {
                  fclose($Probe);
               }
               else {
                  $ok = false;
                  break;
               }
            }
            if ($ok) {
               $ready = true;
               break;
            }
            usleep(50_000);
         }

         $FetchH1 = static function (int $port, string $path): string {
            $Ctx = stream_context_create([
               'ssl' => [
                  'verify_peer' => false,
                  'verify_peer_name' => false,
                  'alpn_protocols' => 'http/1.1',
               ],
            ]);
            $Sock = @stream_socket_client("ssl://127.0.0.1:{$port}", $e, $es, 3.0, STREAM_CLIENT_CONNECT, $Ctx);
            if (is_resource($Sock) === false) {
               return '';
            }
            stream_set_timeout($Sock, 3);
            fwrite($Sock, "GET {$path} HTTP/1.1\r\nHost: spoofed:9999\r\nConnection: close\r\n\r\n");
            $raw = '';
            while (($chunk = @fread($Sock, 8192)) !== false && $chunk !== '') {
               $raw .= $chunk;
            }
            fclose($Sock);
            $sep = strpos($raw, "\r\n\r\n");

            return $sep === false ? '' : substr($raw, $sep + 4);
         };

         $FetchPlain = static function (int $port, string $path): string {
            $Sock = @stream_socket_client("tcp://127.0.0.1:{$port}", $e, $es, 3.0, STREAM_CLIENT_CONNECT);
            if (is_resource($Sock) === false) {
               return '';
            }
            stream_set_timeout($Sock, 3);
            fwrite($Sock, "GET {$path} HTTP/1.1\r\nHost: spoofed:9999\r\nConnection: close\r\n\r\n");
            $raw = '';
            while (($chunk = @fread($Sock, 8192)) !== false && $chunk !== '') {
               $raw .= $chunk;
            }
            fclose($Sock);
            $sep = strpos($raw, "\r\n\r\n");

            return $sep === false ? '' : substr($raw, $sep + 4);
         };

         $FetchH2 = static function (int $port, string $path): string {
            $Client = new Client(
               "ssl://127.0.0.1:{$port}",
               [
                  'ssl' => [
                     'verify_peer' => false,
                     'verify_peer_name' => false,
                     'alpn_protocols' => 'h2',
                  ],
               ]
            );
            try {
               $Client->preface();
               $Client->send(Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                  1,
                  HPACK::encode([
                     [':method', 'GET'],
                     [':scheme', 'https'],
                     [':path', $path],
                     [':authority', 'spoofed:9999'],
                  ])
               ));
               $body = '';
               $end = microtime(true) + 3.0;
               while (microtime(true) < $end) {
                  $F = $Client->frame(2.0);
                  if ($F === null) {
                     break;
                  }
                  if ($F['stream'] === 1) {
                     if ($F['type'] === HTTP2::FRAME_DATA) {
                        $body .= $F['payload'];
                     }
                     if (($F['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                        break;
                     }
                  }
               }

               return $body;
            }
            finally {
               $Client->close();
            }
         };

         yield new Assertion(description: 'Both listeners became reachable')
            ->expect($ready)
            ->to->be(true)
            ->assert();

         // @ HTTP/1.1: /saude answers built-in health ONLY on internal listener, app on public listener
         $h1PubHealth = $FetchH1($portPublic, '/saude');
         $h1IntHealth = $FetchH1($portInternal, '/saude');
         $h1PubInfo = $FetchH1($portPublic, '/info');
         $h1IntInfo = $FetchH1($portInternal, '/info');

         yield new Assertion(
            description: 'HTTP/1.1: scoped health responds only on internal listener and Request reports exact serverPort/listener despite spoofed Host',
         )
            ->expect([
               $h1PubHealth,
               $h1IntHealth,
               $h1PubInfo,
               $h1IntInfo,
            ])
            ->to->be([
               "app:L0:P{$portPublic}:HTTP/1.1:/saude",
               '{"status":"ok"}',
               "app:L0:P{$portPublic}:HTTP/1.1:/info",
               "app:L1:P{$portInternal}:HTTP/1.1:/info",
            ])
            ->assert();

         // @ HTTP/2: same guarantees over TLS ALPN h2
         $h2PubHealth = $FetchH2($portPublic, '/saude');
         $h2IntHealth = $FetchH2($portInternal, '/saude');
         $h2PubInfo = $FetchH2($portPublic, '/info');
         $h2IntInfo = $FetchH2($portInternal, '/info');

         yield new Assertion(
            description: 'HTTP/2: scoped health responds only on internal listener and Request reports exact serverPort/listener despite spoofed :authority',
         )
            ->expect([
               $h2PubHealth,
               $h2IntHealth,
               $h2PubInfo,
               $h2IntInfo,
            ])
            ->to->be([
               "app:L0:P{$portPublic}:HTTP/2:/saude",
               '{"status":"ok"}',
               "app:L0:P{$portPublic}:HTTP/2:/info",
               "app:L1:P{$portInternal}:HTTP/2:/info",
            ])
            ->assert();

         // @ Ephemeral listener (port: 0): wire() resolves the kernel-assigned port into serverPort
         $portEphemeral = (int) $FetchH1($portPublic, '/ephemeral');
         $ephInfo = $portEphemeral > 0 ? $FetchPlain($portEphemeral, '/info') : '';
         $ephHealth = $portEphemeral > 0 ? $FetchPlain($portEphemeral, '/saude') : '';

         yield new Assertion(
            description: 'Ephemeral port: 0 listener resolves its kernel-assigned bound port into Request::$serverPort and honors health: false',
         )
            ->expect([
               'resolved' => $portEphemeral > 0,
               'info' => $ephInfo,
               'health_off' => $ephHealth,
            ])
            ->to->be([
               'resolved' => true,
               'info' => "app:L2:P{$portEphemeral}:HTTP/1.1:/info",
               'health_off' => "app:L2:P{$portEphemeral}:HTTP/1.1:/saude",
            ])
            ->assert();
      }
      finally {
         $status = proc_get_status($Proc);
         $pid = $status['pid'];
         if ($status['running']) {
            @posix_kill($pid, SIGTERM);
            $waitUntil = microtime(true) + 2.0;
            while (microtime(true) < $waitUntil) {
               if (proc_get_status($Proc)['running'] === false) {
                  break;
               }
               usleep(25_000);
            }
            if (proc_get_status($Proc)['running']) {
               @posix_kill($pid, SIGKILL);
            }
         }
         foreach ($Pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         @proc_close($Proc);
         if (is_dir($tempRoot)) {
            $Items = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Items as $Item) {
               if ($Item->isDir()) {
                  @rmdir($Item->getPathname());
               }
               else {
                  @unlink($Item->getPathname());
               }
            }
            @rmdir($tempRoot);
         }
      }
   })
);
