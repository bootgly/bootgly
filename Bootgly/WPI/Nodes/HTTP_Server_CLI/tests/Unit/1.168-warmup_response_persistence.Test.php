<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\Unit;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGINT;
use const SIGKILL;
use function assert;
use function bin2hex;
use function explode;
use function fclose;
use function feof;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function getmypid;
use function hrtime;
use function is_array;
use function is_dir;
use function is_resource;
use function json_decode;
use function mkdir;
use function ord;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function str_contains;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function unpack;
use function usleep;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as H2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;


return new Test(
   description: 'HTTP server: speculative Router warm-up preserves pre-yield View layout & Header presets, scrubs all per-request state, and rolls back Header/Resources/View on abort (Item 84)',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-warmup-persist-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir("{$root}/views/layouts", 0700, true);
      mkdir("{$root}/storage", 0700, true);

      file_put_contents("{$root}/views/layouts/main.template.php", '<html><body>@yield content;</body></html>');
      file_put_contents("{$root}/views/layouts/factory.template.php", '<factory>@yield content;</factory>');
      file_put_contents("{$root}/views/layouts/bad.template.php", '<bad-layout>@yield content;</bad-layout>');
      file_put_contents("{$root}/views/page.template.php", '<p>oi</p>');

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

      $PickPort = static function (): int {
         $Socket = @stream_socket_server('tcp://127.0.0.1:0');
         if (is_resource($Socket) === false) {
            return 0;
         }
         $name = (string) stream_socket_get_name($Socket, false);
         fclose($Socket);
         $colon = strrpos($name, ':');

         return $colon === false ? 0 : (int) substr($name, $colon + 1);
      };

      $FetchHTTP1 = static function (int $port, string $path = '/'): string {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         if (is_resource($Client) === false) {
            return '';
         }
         stream_set_timeout($Client, 3);
         fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
         $raw = (string) stream_get_contents($Client);
         fclose($Client);

         return $raw;
      };

      /**
       * @return array{headers:array<string,string>,body:string}
       */
      $FetchH2C = static function (int $port, string $path = '/'): array {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         if (is_resource($Client) === false) {
            return ['headers' => [], 'body' => ''];
         }
         stream_set_timeout($Client, 3);

         $HPACK = new HPACK;
         $block = $HPACK->encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', "127.0.0.1:{$port}"],
            [':path', $path],
         ]);
         $preface = HTTP2::PREFACE
            . H2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . H2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $block);
         fwrite($Client, $preface);

         $headers = [];
         $body = '';
         $buf = '';
         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            $chunk = @fread($Client, 8192);
            if ($chunk === '' || $chunk === false) {
               if (feof($Client)) {
                  break;
               }
               usleep(10_000);
               continue;
            }
            $buf .= $chunk;
            while (strlen($buf) >= 9) {
               $len = (ord($buf[0]) << 16) | (ord($buf[1]) << 8) | ord($buf[2]);
               if (strlen($buf) < 9 + $len) {
                  break;
               }
               $type = ord($buf[3]);
               $flags = ord($buf[4]);
               /** @var array{1:int} $unpacked */
               $unpacked = unpack('N', substr($buf, 5, 4));
               $stream = $unpacked[1] & 0x7FFFFFFF;
               $payload = substr($buf, 9, $len);
               $buf = substr($buf, 9 + $len);

               if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                  @fwrite($Client, H2Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
               }
               else if ($stream === 1 && $type === HTTP2::FRAME_HEADERS) {
                  foreach ($HPACK->decode($payload, 65536) as [$name, $value]) {
                     $headers[$name] = $value;
                  }
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     fclose($Client);

                     return ['headers' => $headers, 'body' => $body];
                  }
               }
               else if ($stream === 1 && $type === HTTP2::FRAME_DATA) {
                  $body .= $payload;
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     fclose($Client);

                     return ['headers' => $headers, 'body' => $body];
                  }
               }
            }
         }
         fclose($Client);

         return ['headers' => $headers, 'body' => $body];
      };

      $StartServer = static function (string $scriptFile, int $port, string $storageDir): array {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $scriptFile, (string) $port, $storageDir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            null
         );
         if (is_resource($Process) === false) {
            return [null, []];
         }
         $deadline = hrtime(true) + 8_000_000_000;
         while (hrtime(true) < $deadline) {
            $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
            if (is_resource($Probe)) {
               fclose($Probe);
               break;
            }
            $status = proc_get_status($Process);
            if ($status['running'] === false) {
               break;
            }
            usleep(50_000);
         }

         return [$Process, $Pipes];
      };

      $StopServer = static function (mixed $Process, array $Pipes): void {
         if (is_resource($Process)) {
            @proc_terminate($Process, SIGINT);
            $deadline = hrtime(true) + 3_000_000_000;
            while (hrtime(true) < $deadline) {
               $status = proc_get_status($Process);
               if ($status['running'] === false) {
                  break;
               }
               usleep(30_000);
            }
            $status = proc_get_status($Process);
            if ($status['running']) {
               @proc_terminate($Process, SIGKILL);
            }
         }
         foreach ($Pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            @proc_close($Process);
         }
      };

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';

      try {
         // # 1. Warm-up success: pre-yield View->layout and Header->preset survive onto live
         //   HTTP/1.1 & HTTP/2 requests while ALL per-request fields are scrubbed BEFORE
         //   Request #1's pre-reset `RequestEvents::Received` listener runs (L1-03 / L2-2).
         $probe1 = "{$root}/received_probe1.json";
         $script1 = "{$root}/server_warm.php";
         file_put_contents($script1, <<<PHP
<?php
\$port = (int) \$argv[1];
\$storage = \$argv[2];
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', \$storage);
require '{$autoboot}';

use Bootgly\\ABI\\Events\\Emitter;
use Bootgly\\API\\Endpoints\\Server\\Modes;
use Bootgly\\API\\Projects\\Project;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\{Configs, Events};
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Request\\Events as RequestEvents;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resources\\View;

define('BOOTGLY_PROJECT', new Project(
   name: 'WarmupTest',
   boot: static function (): void {},
   exportable: false
));

\$captured = false;
Emitter::\$Instance->listen(RequestEvents::Received, static function () use (&\$captured): void {
   if (\$captured) {
      return;
   }
   \$captured = true;
   \$Res = HTTP_Server_CLI::\$Response;
   \$UsesProp = new ReflectionProperty(View::class, 'uses');
   \$ContentProp = new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'content');
   \$FilesProp = new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'files');
   \$RelaxedProp = new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'relaxed');
   file_put_contents('{$probe1}', json_encode([
      'code' => \$Res->code,
      'sent' => \$Res->sent,
      'touches' => \$Res->touches,
      'stream' => \$Res->stream,
      'cache' => \$Res->cache,
      'cacheable' => \$Res->cacheable,
      'deferred' => \$Res->deferred,
      'trailers' => \$Res->trailers,
      'relaxed' => \$RelaxedProp->getValue(\$Res),
      'content' => \$ContentProp->getValue(\$Res),
      'files' => \$FilesProp->getValue(\$Res),
      'bodyRaw' => \$Res->Body->raw,
      'xTmp' => \$Res->Header->get('X-Tmp'),
      'setCookie' => \$Res->Header->get('Set-Cookie'),
      'viewUses' => \$UsesProp->getValue(\$Res->View),
   ]));
});

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));
\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router): Generator {
   \$Response->View->layout = 'layouts/main';
   \$Response->Header->preset('X-Warmup-App', 'bootgly');
   // Per-request state written before first yield must be scrubbed before Request #1 Received
   \$Response->code(418);
   \$Response->Header->set('X-Tmp', 'leak');
   \$Response->Header->queue('Set-Cookie', 'tmp=leak; Path=/');
   \$Response->Body->raw = 'leak';
   \$Response->View->export(['secret' => 'warmup-secret']);
   \$Response->stream = true;
   \$Response->cache = 60;
   \$Response->trailers = ['x-warmup' => 'leak'];
   (new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'relaxed'))->setValue(\$Response, true);
   \$Response->guard();
   \$Response->append('pre-yield-secret');

   yield \$Router->route('/', static fn (\$Request, \$Response) => \$Response->View->render('page'), GET);
});
\$Server->start();
PHP);

         $port1 = $PickPort();
         [$Process1, $Pipes1] = $StartServer($script1, $port1, "{$root}/storage/s1");
         $h1Responses = [];
         $h2Responses = [];
         try {
            for ($i = 0; $i < 3; $i++) {
               $h1Responses[] = $FetchHTTP1($port1, '/');
            }
            for ($i = 0; $i < 2; $i++) {
               $h2Responses[] = $FetchH2C($port1, '/');
            }
         }
         finally {
            $StopServer($Process1, $Pipes1);
         }

         $h1Ok = true;
         foreach ($h1Responses as $raw) {
            $parts = explode("\r\n\r\n", $raw, 2);
            $head = $parts[0];
            $body = trim($parts[1] ?? '');
            if (
               str_contains($head, '200 OK') === false
               || str_contains($head, 'X-Warmup-App: bootgly') === false
               || str_contains($head, 'X-Tmp:')
               || str_contains($head, 'tmp=leak')
               || str_contains($raw, 'x-warmup')
               || $body !== '<html><body><p>oi</p></body></html>'
            ) {
               $h1Ok = false;
            }
         }

         $h2Ok = true;
         foreach ($h2Responses as $h2) {
            if (
               ($h2['headers'][':status'] ?? '') !== '200'
               || ($h2['headers']['x-warmup-app'] ?? '') !== 'bootgly'
               || isSet($h2['headers']['x-tmp'])
               || isSet($h2['headers']['set-cookie'])
               || trim($h2['body']) !== '<html><body><p>oi</p></body></html>'
            ) {
               $h2Ok = false;
            }
         }

         $received1 = json_decode((string) @file_get_contents($probe1), true);
         $received1Ok = is_array($received1)
            && ($received1['code'] ?? null) === 200
            && ($received1['sent'] ?? null) === false
            && ($received1['touches'] ?? null) === 0
            && ($received1['stream'] ?? null) === false
            && ($received1['cache'] ?? null) === 0
            && ($received1['deferred'] ?? null) === false
            && ($received1['trailers'] ?? null) === []
            && ($received1['relaxed'] ?? null) === false
            && ($received1['content'] ?? null) === ''
            && ($received1['files'] ?? null) === []
            && ($received1['bodyRaw'] ?? null) === ''
            && ($received1['xTmp'] ?? null) === ''
            && ($received1['setCookie'] ?? null) === ''
            && ($received1['viewUses'] ?? null) === [];

         yield assert(
            assertion: $h1Ok && $h2Ok && $received1Ok,
            description: 'Warm-up success preserves pre-yield View->layout & Header->preset across HTTP/1.1 & HTTP/2 while scrubbing all per-request state before Request #1 Received'
         );

         // # 2. Aborted warm-up (yielding $Response->redirect() AND throwing) rolls back
         //   Header->preset in-place (preserving Header identity), Resources (define/mount/lazy View
         //   factory default layout), and per-request sent/touches state (L1-02, L1-03, L1-06).
         $abortOk = true;
         foreach (['redirect', 'throw'] as $mode) {
            $probeAbort = "{$root}/received_abort_{$mode}.json";
            $scriptAbort = "{$root}/server_abort_{$mode}.php";
            $abortAction = $mode === 'redirect'
               ? "yield \$Response->redirect('/login'); return;"
               : "\$Response->redirect('/login'); throw new RuntimeException('warmup abort');";

            file_put_contents($scriptAbort, <<<PHP
<?php
\$port = (int) \$argv[1];
\$storage = \$argv[2];
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', \$storage);
require '{$autoboot}';

use Bootgly\\ABI\\Events\\Emitter;
use Bootgly\\API\\Endpoints\\Server\\Modes;
use Bootgly\\API\\Projects\\Project;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\{Configs, Events};
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Request\\Events as RequestEvents;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resource;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resources\\View;

define('BOOTGLY_PROJECT', new Project(
   name: 'WarmupAbort',
   boot: static function (): void {},
   exportable: false
));

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));
\$CapturedHeader = HTTP_Server_CLI::\$Response->Header;
HTTP_Server_CLI::\$Response->Header->preset('X-Pre', 'keep');
HTTP_Server_CLI::\$Response->Resources->define('View', static function (object \$Context): View {
   \$View = new View(\$Context);
   \$View->layout = 'layouts/factory';

   return \$View;
});

\$captured = false;
Emitter::\$Instance->listen(RequestEvents::Received, static function () use (&\$captured, \$CapturedHeader): void {
   if (\$captured) {
      return;
   }
   \$captured = true;
   \$Res = HTTP_Server_CLI::\$Response;
   \$RelaxedProp = new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'relaxed');
   file_put_contents('{$probeAbort}', json_encode([
      'sent' => \$Res->sent,
      'touches' => \$Res->touches,
      'trailers' => \$Res->trailers,
      'relaxed' => \$RelaxedProp->getValue(\$Res),
      'sameHeader' => \$Res->Header === \$CapturedHeader,
      'hasBadDef' => isSet(\$Res->Resources->definitions['BadDef']),
      'hasBadMount' => isSet(\$Res->Resources->resources['BadMount']),
   ]));
});

\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router): Generator {
   if (\$Request->URI === '') {
      \$Response->Header->preset('X-Bad', 'leaked');
      \$Response->Header->preset('X-Pre', null);
      \$Response->View->layout = 'layouts/bad';
      \$Response->Resources->define('BadDef', static fn (): Resource => new class extends Resource {
         public function __construct () { parent::__construct(persistent: true); }
      });
      \$Response->mount(new class extends Resource {
         public function __construct () { parent::__construct(persistent: true); }
      }, 'BadMount');
      \$Response->trailers = ['x-warmup-abort' => 'leak'];
      (new ReflectionProperty(HTTP_Server_CLI\\Response::class, 'relaxed'))->setValue(\$Response, true);
      {$abortAction}
   }

   yield \$Router->route('/', static fn (\$Request, \$Response) => \$Response->View->render('page'), GET);
});
\$Server->start();
PHP);

            $portAbort = $PickPort();
            [$ProcessAbort, $PipesAbort] = $StartServer($scriptAbort, $portAbort, "{$root}/storage/abort_{$mode}");
            try {
               for ($i = 0; $i < 2; $i++) {
                  $raw = $FetchHTTP1($portAbort, '/');
                  $parts = explode("\r\n\r\n", $raw, 2);
                  $head = $parts[0];
                  $body = trim($parts[1] ?? '');
                  if (
                     str_contains($head, '200 OK') === false
                     || str_contains($head, 'X-Pre: keep') === false
                     || str_contains($head, 'X-Bad:')
                     || str_contains($raw, 'x-warmup-abort')
                     || $body !== '<factory><p>oi</p></factory>'
                  ) {
                     $abortOk = false;
                  }
               }
            }
            finally {
               $StopServer($ProcessAbort, $PipesAbort);
            }

            $receivedAbort = json_decode((string) @file_get_contents($probeAbort), true);
            if (
               is_array($receivedAbort) === false
               || ($receivedAbort['sent'] ?? null) !== false
               || ($receivedAbort['touches'] ?? null) !== 0
               || ($receivedAbort['trailers'] ?? null) !== []
               || ($receivedAbort['relaxed'] ?? null) !== false
               || ($receivedAbort['sameHeader'] ?? null) !== true
               || ($receivedAbort['hasBadDef'] ?? null) !== false
               || ($receivedAbort['hasBadMount'] ?? null) !== false
            ) {
               $abortOk = false;
            }
         }

         yield assert(
            assertion: $abortOk,
            description: 'Aborted speculative warm-up (redirect yield or throw) rolls back Header in-place, Resources definitions/mounts, lazy View factory defaults, and per-request sent/touches state'
         );
      }
      finally {
         $Clean($root);
      }
   }
);
