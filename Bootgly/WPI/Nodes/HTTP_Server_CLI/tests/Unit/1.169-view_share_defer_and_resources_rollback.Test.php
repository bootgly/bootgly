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
use function json_encode;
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
   description: 'HTTP server: live Foreground warm-up preserves View::share() across sync & HTTP/1.1+HTTP/2 defer() while aborted warm-up rolls back Resources in-place, cleans added resources, and restores View::$layout/$shared (RSRC-27, APP-2, RSRC-28)',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-v170-p1-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir("{$root}/views/layouts", 0700, true);
      mkdir("{$root}/storage", 0700, true);

      file_put_contents("{$root}/views/layouts/main.template.php", '<main>@>>$brand;|@yield content;</main>');
      file_put_contents("{$root}/views/layouts/alt.template.php", '<alt>@>>$brand;|@yield content;</alt>');
      file_put_contents("{$root}/views/layouts/pre.template.php", '<pre-layout>@>>$brand;|@yield content;</pre-layout>');
      file_put_contents("{$root}/views/layouts/bad.template.php", '<bad-layout>@yield content;</bad-layout>');
      file_put_contents(
         "{$root}/views/page.template.php",
         'title=@>>($title ?? "none");|brand=@>>($brand ?? "none");|env=@>>($env ?? "none");|only=@>>($only ?? "none");|keep=@>>($keep ?? "none");|leak=@>>($leak ?? "none");'
      );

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
         stream_set_timeout($Client, 4);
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
         stream_set_timeout($Client, 4);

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
         $deadline = hrtime(true) + 4_000_000_000;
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

      $BodyOf = static function (string $raw): string {
         $parts = explode("\r\n\r\n", $raw, 2);

         return trim($parts[1] ?? '');
      };

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';

      try {
         // # 1. Live Foreground warm-up: View::share() + layout survive warm-up and carry across
         //   sync requests AND deferred HTTP/1.1 + HTTP/2 routes (RSRC-27 + APP-2), while per-request
         //   export() overrides without leaking and non-View deferred routes never eagerly mount View.
         $script1 = "{$root}/server_live.php";
         file_put_contents($script1, <<<PHP
<?php
\$port = (int) \$argv[1];
\$storage = \$argv[2];
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', \$storage);
require '{$autoboot}';

use Bootgly\\API\\Endpoints\\Server\\Modes;
use Bootgly\\API\\Projects\\Project;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\{Configs, Events, Response};

define('BOOTGLY_PROJECT', new Project(
   name: 'LivePhase1',
   boot: static function (): void {},
   exportable: false
));

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));
\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router): Generator {
   \$Response->View->layout = 'layouts/main';
   \$Response->View->share(['brand' => 'Bootgly', 'env' => 'prod']);
   // Request-scoped export during warm-up must be scrubbed before Request #1
   \$Response->View->export(['leak' => 'warmup-export']);

   yield \$Router->route('/sync', static fn (\$Req, \$Res) => \$Res->View->render('page', ['title' => 'Sync']), GET);
   yield \$Router->route('/export-override', static function (\$Req, \$Res): Response {
      \$Res->View->export(['env' => 'req-export', 'only' => 'req-only']);

      return \$Res->View->render('page', ['title' => 'Export']);
   }, GET);
   yield \$Router->route('/data-override', static function (\$Req, \$Res): Response {
      \$Res->View->export(['env' => 'from-export']);

      return \$Res->View->render('page', ['title' => 'Data', 'env' => 'from-data']);
   }, GET);
   yield \$Router->route('/defer', static function (\$Req, \$Res): Response {
      return \$Res->defer(static function (Response \$Deferred): void {
         \$Deferred->wait();
         \$Deferred->View->send('page', ['title' => 'Deferred']);
      });
   }, GET);
   yield \$Router->route('/defer-bare', static function (\$Req, \$Res): Response {
      return \$Res->defer(static function (Response \$Deferred): void {
         \$Deferred->wait();
         \$Deferred->View->send('page', ['title' => 'Bare'], layout: false);
      });
   }, GET);
   yield \$Router->route('/defer-alt', static function (\$Req, \$Res): Response {
      return \$Res->defer(static function (Response \$Deferred): void {
         \$Deferred->wait();
         \$Deferred->View->send('page', ['title' => 'Alt'], layout: 'layouts/alt');
      });
   }, GET);
   yield \$Router->route('/defer-json', static function (\$Req, \$Res): Response {
      return \$Res->defer(static function (Response \$Deferred): void {
         \$Deferred->wait();
         \$Deferred->JSON->send([
            'viewMounted' => isSet(\$Deferred->Resources->resources['View']),
            'resettable' => \$Deferred->Resources->resettable,
         ]);
      });
   }, GET);
});
\$Server->start();
PHP);

         $port1 = $PickPort();
         [$Process1, $Pipes1] = $StartServer($script1, $port1, "{$root}/storage/s1");
         try {
            $sync1 = $FetchHTTP1($port1, '/sync');
            $exp1 = $FetchHTTP1($port1, '/export-override');
            $sync2 = $FetchHTTP1($port1, '/sync');
            $data1 = $FetchHTTP1($port1, '/data-override');
            $defH1 = $FetchHTTP1($port1, '/defer');
            $bareH1 = $FetchHTTP1($port1, '/defer-bare');
            $altH1 = $FetchHTTP1($port1, '/defer-alt');
            $jsonH1 = $FetchHTTP1($port1, '/defer-json');

            $defH2 = $FetchH2C($port1, '/defer');
            $bareH2 = $FetchH2C($port1, '/defer-bare');
            $altH2 = $FetchH2C($port1, '/defer-alt');
            $jsonH2 = $FetchH2C($port1, '/defer-json');
         }
         finally {
            $StopServer($Process1, $Pipes1);
         }

         $expectedSync = '<main>Bootgly|title=Sync|brand=Bootgly|env=prod|only=none|keep=none|leak=none</main>';
         $expectedExport = '<main>Bootgly|title=Export|brand=Bootgly|env=req-export|only=req-only|keep=none|leak=none</main>';
         $expectedData = '<main>Bootgly|title=Data|brand=Bootgly|env=from-data|only=none|keep=none|leak=none</main>';
         $expectedDefer = '<main>Bootgly|title=Deferred|brand=Bootgly|env=prod|only=none|keep=none|leak=none</main>';
         $expectedBare = 'title=Bare|brand=Bootgly|env=prod|only=none|keep=none|leak=none';
         $expectedAlt = '<alt>Bootgly|title=Alt|brand=Bootgly|env=prod|only=none|keep=none|leak=none</alt>';

         $jsonH1Data = json_decode($BodyOf($jsonH1), true);
         $jsonH2Data = json_decode(trim($jsonH2['body']), true);

         yield assert(
            assertion: str_contains($sync1, '200 OK')
               && $BodyOf($sync1) === $expectedSync
               && $BodyOf($exp1) === $expectedExport
               && $BodyOf($sync2) === $expectedSync
               && $BodyOf($data1) === $expectedData,
            description: 'Live Foreground warm-up preserves View::share() + layout, scrubs warm-up export(), enforces $data > export() > share(), and isolates per-request export() across sync requests: '
               . json_encode([$BodyOf($sync1), $BodyOf($exp1), $BodyOf($sync2), $BodyOf($data1)])
         );

         yield assert(
            assertion: str_contains($defH1, '200 OK')
               && $BodyOf($defH1) === $expectedDefer
               && $BodyOf($bareH1) === $expectedBare
               && $BodyOf($altH1) === $expectedAlt
               && $jsonH1Data === ['viewMounted' => false, 'resettable' => false]
               && ($defH2['headers'][':status'] ?? '') === '200'
               && trim($defH2['body']) === $expectedDefer
               && ($bareH2['headers'][':status'] ?? '') === '200'
               && trim($bareH2['body']) === $expectedBare
               && ($altH2['headers'][':status'] ?? '') === '200'
               && trim($altH2['body']) === $expectedAlt
               && $jsonH2Data === ['viewMounted' => false, 'resettable' => false],
            description: 'Live HTTP/1.1 & HTTP/2 deferred routes inherit View layout + shared, support send(layout: false | alt), and avoid eager View allocation on non-View routes: '
               . json_encode([
                  'h1' => [$BodyOf($defH1), $BodyOf($bareH1), $BodyOf($altH1), $jsonH1Data],
                  'h2' => [trim($defH2['body']), trim($bareH2['body']), trim($altH2['body']), $jsonH2Data],
               ])
         );

         // # 2. Aborted warm-up (redirect yield, throw, AND property-swap+throw) with pre-mounted View:
         //   preserves $Response->Resources object identity (===), restores all 8 internal fields in-place,
         //   cleans newly mounted resources (without double-cleaning baseline resources), and restores
         //   both $MountedView->layout and $MountedView->shared (RSRC-28).
         $abortPreOk = true;
         $abortPreDiag = [];
         foreach (['redirect', 'throw', 'swap'] as $mode) {
            $probe = "{$root}/abort_pre_{$mode}.json";
            $script = "{$root}/server_abort_pre_{$mode}.php";
            $modeBody = match ($mode) {
               'redirect' => 'yield $Response->redirect(\'/login\'); return;',
               'throw' => '$Response->redirect(\'/login\'); $Response->Resources->release(); throw new RuntimeException(\'abort\');',
               'swap' => <<<'SWAP'
$Swapped = new Resources;
$Swapped->set('SwappedAdded', $SwappedAdded);
$Response->Resources = $Swapped;
throw new RuntimeException('abort after swap');
SWAP
            };

            file_put_contents($script, <<<PHP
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
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resources;

define('BOOTGLY_PROJECT', new Project(
   name: 'WarmupRollbackPre',
   boot: static function (): void {},
   exportable: false
));

final class TrackResource extends Resource
{
   public int \$cleans = 0;
   public bool \$throws = false;

   public function clean (): void
   {
      \$this->cleans++;
      if (\$this->throws) {
         throw new RuntimeException('clean failure');
      }
   }
}

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));

\$CapturedResources = HTTP_Server_CLI::\$Response->Resources;
\$BaseCustom = HTTP_Server_CLI::\$Response->mount(new TrackResource(persistent: true, scoped: false), 'BaseCustom');
\$PreView = HTTP_Server_CLI::\$Response->View;
\$PreView->layout = 'layouts/pre';
\$PreView->share(['brand' => 'Baseline', 'keep' => 'yes']);

\$AddedScoped = new TrackResource(persistent: true, scoped: true);
\$AddedEphemeral = new TrackResource(persistent: false, scoped: false);
\$AddedThrowing = new TrackResource(persistent: true, scoped: false);
\$AddedThrowing->throws = true;
\$SwappedAdded = new TrackResource(persistent: true, scoped: false);

\$captured = false;
Emitter::\$Instance->listen(RequestEvents::Received, static function () use (
   &\$captured,
   \$CapturedResources,
   \$BaseCustom,
   \$PreView,
   \$AddedScoped,
   \$AddedEphemeral,
   \$AddedThrowing,
   \$SwappedAdded
): void {
   if (\$captured) {
      return;
   }
   \$captured = true;
   \$Res = HTTP_Server_CLI::\$Response;
   \$EphemeralProp = new ReflectionProperty(Resources::class, 'ephemeral');
   \$ScopedProp = new ReflectionProperty(Resources::class, 'Scoped');
   \$ContextProp = new ReflectionProperty(Resources::class, 'Context');
   \$ReferenceProp = new ReflectionProperty(Resources::class, 'Reference');
   \$ScopedMap = \$ScopedProp->getValue(\$CapturedResources);
   file_put_contents('{$probe}', json_encode([
      'sameResources' => \$Res->Resources === \$CapturedResources,
      'sameContext' => \$ContextProp->getValue(\$CapturedResources) === \$Res,
      'referenceNull' => \$ReferenceProp->getValue(\$CapturedResources) === null,
      'sameView' => (\$CapturedResources->resources['View'] ?? null) === \$PreView,
      'viewLayout' => \$PreView->layout,
      'viewShared' => \$PreView->shared,
      'hasBadDef' => isSet(\$CapturedResources->definitions['BadDef']),
      'hasAddedScoped' => isSet(\$CapturedResources->resources['BadScoped']),
      'hasAddedEphemeral' => isSet(\$CapturedResources->resources['BadEphemeral']),
      'hasBaseCustom' => (\$CapturedResources->resources['BaseCustom'] ?? null) === \$BaseCustom,
      'baseCleans' => \$BaseCustom->cleans,
      'addedScopedCleans' => \$AddedScoped->cleans,
      'addedEphemeralCleans' => \$AddedEphemeral->cleans,
      'addedThrowingCleans' => \$AddedThrowing->cleans,
      'swappedAddedCleans' => \$SwappedAdded->cleans,
      'ephemeral' => \$EphemeralProp->getValue(\$CapturedResources),
      'scopedCount' => count(\$ScopedMap),
      'scopedHasPreView' => isSet(\$ScopedMap[spl_object_id(\$PreView)]),
      'resettable' => \$CapturedResources->resettable,
   ]));
});

\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router) use (
   \$AddedScoped,
   \$AddedEphemeral,
   \$AddedThrowing,
   \$SwappedAdded
): Generator {
   if (\$Request->URI === '') {
      \$Response->View->layout = 'layouts/bad';
      \$Response->View->share(['brand' => 'Poisoned', 'leak' => 'bad']);
      \$Response->Resources->define('BadDef', static fn (): Resource => new TrackResource(persistent: true));
      \$Response->mount(\$AddedThrowing, 'BadThrowing');
      \$Response->mount(\$AddedScoped, 'BadScoped');
      \$Response->mount(\$AddedEphemeral, 'BadEphemeral');
      {$modeBody}
   }

   yield \$Router->route('/', static fn (\$Req, \$Res) => \$Res->View->render('page', ['title' => 'AfterAbort']), GET);
});
\$Server->start();
PHP);

            $port = $PickPort();
            [$Process, $Pipes] = $StartServer($script, $port, "{$root}/storage/abort_pre_{$mode}");
            $raw = '';
            try {
               $raw = $FetchHTTP1($port, '/');
            }
            finally {
               $StopServer($Process, $Pipes);
            }

            $data = json_decode((string) @file_get_contents($probe), true);
            $expectedBody = '<pre-layout>Baseline|title=AfterAbort|brand=Baseline|env=none|only=none|keep=yes|leak=none</pre-layout>';
            $ok = is_array($data)
               && ($data['sameResources'] ?? null) === true
               && ($data['sameContext'] ?? null) === true
               && ($data['referenceNull'] ?? null) === true
               && ($data['sameView'] ?? null) === true
               && ($data['viewLayout'] ?? null) === 'layouts/pre'
               && ($data['viewShared'] ?? null) === ['brand' => 'Baseline', 'keep' => 'yes']
               && ($data['hasBadDef'] ?? null) === false
               && ($data['hasAddedScoped'] ?? null) === false
               && ($data['hasAddedEphemeral'] ?? null) === false
               && ($data['hasBaseCustom'] ?? null) === true
               && ($data['baseCleans'] ?? null) === 0
               && ($data['addedScopedCleans'] ?? null) === 1
               && ($data['addedEphemeralCleans'] ?? null) === 1
               && ($data['addedThrowingCleans'] ?? null) === 1
               && ($data['swappedAddedCleans'] ?? null) === ($mode === 'swap' ? 1 : 0)
               && ($data['ephemeral'] ?? null) === false
               && ($data['scopedCount'] ?? null) === 1
               && ($data['scopedHasPreView'] ?? null) === true
               && ($data['resettable'] ?? null) === true
               && str_contains($raw, '200 OK')
               && $BodyOf($raw) === $expectedBody;

            if ($ok === false) {
               $abortPreOk = false;
               $abortPreDiag[$mode] = ['probe' => $data, 'body' => $BodyOf($raw)];
            }
         }

         yield assert(
            assertion: $abortPreOk,
            description: 'Aborted warm-up (redirect / throw / Resources swap) preserves Resources identity, restores all internal fields and View layout+shared in-place, and cleans only newly mounted resources: '
               . json_encode($abortPreDiag)
         );

         // # 3. Aborted warm-up when View was NOT mounted pre-start (idle baseline registry):
         //   newly materialized View is cleaned (Releasable weak edge), removed from resources,
         //   and $CapturedResources returns to idle (resettable === false).
         $probeIdle = "{$root}/abort_idle.json";
         $scriptIdle = "{$root}/server_abort_idle.php";
         file_put_contents($scriptIdle, <<<PHP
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
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resources;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Resources\\View;

define('BOOTGLY_PROJECT', new Project(
   name: 'WarmupRollbackIdle',
   boot: static function (): void {},
   exportable: false
));

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1));
\$CapturedResources = HTTP_Server_CLI::\$Response->Resources;
\$WarmupView = null;

\$captured = false;
Emitter::\$Instance->listen(RequestEvents::Received, static function () use (&\$captured, \$CapturedResources, &\$WarmupView): void {
   if (\$captured) {
      return;
   }
   \$captured = true;
   \$Res = HTTP_Server_CLI::\$Response;
   \$ResponseProp = new ReflectionProperty(View::class, 'Response');
   \$ScopedProp = new ReflectionProperty(Resources::class, 'Scoped');
   file_put_contents('{$probeIdle}', json_encode([
      'sameResources' => \$Res->Resources === \$CapturedResources,
      'hasView' => isSet(\$CapturedResources->resources['View']),
      'resettable' => \$CapturedResources->resettable,
      'scopedCount' => count(\$ScopedProp->getValue(\$CapturedResources)),
      'warmupViewReleased' => \$WarmupView instanceof View && \$ResponseProp->isInitialized(\$WarmupView) === false,
   ]));
});

\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router) use (&\$WarmupView): Generator {
   if (\$Request->URI === '') {
      \$WarmupView = \$Response->View;
      \$WarmupView->layout = 'layouts/bad';
      \$WarmupView->share(['leak' => 'from-aborted-warmup']);
      yield \$Response->redirect('/login');
      return;
   }

   yield \$Router->route('/', static fn (\$Req, \$Res) => \$Res->View->render('page', ['title' => 'Clean']), GET);
});
\$Server->start();
PHP);

         $portIdle = $PickPort();
         [$ProcessIdle, $PipesIdle] = $StartServer($scriptIdle, $portIdle, "{$root}/storage/abort_idle");
         $rawIdle = '';
         try {
            $rawIdle = $FetchHTTP1($portIdle, '/');
         }
         finally {
            $StopServer($ProcessIdle, $PipesIdle);
         }

         $idleData = json_decode((string) @file_get_contents($probeIdle), true);
         $expectedIdleBody = 'title=Clean|brand=none|env=none|only=none|keep=none|leak=none';

         yield assert(
            assertion: is_array($idleData)
               && ($idleData['sameResources'] ?? null) === true
               && ($idleData['hasView'] ?? null) === false
               && ($idleData['resettable'] ?? null) === false
               && ($idleData['scopedCount'] ?? null) === 0
               && ($idleData['warmupViewReleased'] ?? null) === true
               && str_contains($rawIdle, '200 OK')
               && $BodyOf($rawIdle) === $expectedIdleBody,
            description: 'Aborted warm-up on an idle baseline cleans the newly materialized View, drops it from resources, and restores resettable === false: '
               . json_encode(['probe' => $idleData, 'body' => $BodyOf($rawIdle)])
         );
      }
      finally {
         $Clean($root);
      }
   }
);
