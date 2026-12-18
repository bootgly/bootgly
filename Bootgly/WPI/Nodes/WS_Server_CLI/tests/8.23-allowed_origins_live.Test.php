<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * Live E2E proof for H-WS-6 over real `WS_Server_CLI` TCP sockets:
 *
 * 1. A Foreground `WS_Server_CLI` with a cookie guard (counting every guard
 *    invocation on disk) and `origins: ['https://App.Example.com', 'http://127.0.0.1:8080']`:
 *    - Unlisted `Origin: https://evil.example` WITH valid cookie → `403 Forbidden`,
 *      `Connection: close`, no `Sec-WebSocket-Accept`, socket closes, guard NEVER ran (`0`).
 *    - `Origin: null`, empty `Origin:`, and repeated `Origin` headers WITH valid
 *      cookie → `403 Forbidden`, guard NEVER ran (`0`).
 *    - Listed `Origin: https://app.example.com:443` WITH valid cookie → `101`,
 *      guard ran (`1`), bidirectional text echo works (`echo(user-42): hello`).
 *    - Listed `Origin: https://APP.EXAMPLE.COM` WITHOUT cookie → `401 Unauthorized`
 *      (guard ran after origin check, `2`).
 *    - Absent `Origin` (non-browser client) WITH valid cookie → `101`, guard ran (`3`),
 *      bidirectional echo works (`echo(user-42): cli-ok`).
 * 2. A second Foreground `WS_Server_CLI` with the same guard and empty `origins: []`:
 *    - Logs the startup warning once on master start (captured via Logger tap file).
 *    - Admits a browser upgrade from `Origin: https://any.example` with valid cookie.
 */
return new Test(
   description: 'H-WS-6 live E2E: dedicated WS_Server_CLI refuses unlisted Origins with 403 before guards, admits listed/absent Origins, and warns on Guards with empty origins',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: function () {
      $ServerScript = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('WSO_LIVE_AUTOBOOT');

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating\Guard;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;

Display::show(Display::NONE);
$warnFile = (string) getenv('WSO_LIVE_WARN_FILE');
Logger::$Tap = new class ($warnFile) extends Handler {
   public string $file;

   public function __construct (string $file)
   {
      parent::__construct();
      $this->file = $file;
   }

   protected function write (string $formatted, Record $Record): bool
   {
      if ($Record->Level->name === 'Warning') {
         file_put_contents($this->file, $Record->message . "\n", FILE_APPEND);
      }

      return true;
   }
};

$guardLog = (string) getenv('WSO_LIVE_GUARD_FILE');
$CookieGuard = new class ($guardLog) extends Guard {
   public string $file;

   public function __construct (string $file)
   {
      $this->file = $file;
   }

   public function authenticate (object $Request): bool
   {
      file_put_contents($this->file, "hit\n", FILE_APPEND);
      $cookie = $Request->Header->get('Cookie') ?? '';
      if (str_contains($cookie, 'sid=s3cret') === false) {
         return false;
      }
      $this->expose($Request, 'identity', 'user-42');

      return true;
   }

   public function challenge (object $Response): object
   {
      return $Response;
   }
};

$origins = getenv('WSO_LIVE_ORIGINS') === 'listed'
   ? ['https://App.Example.com', 'http://127.0.0.1:8080']
   : [];

$Server = new WS_Server_CLI(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('WSO_LIVE_PORT'),
   workers: 1,
   heartbeatInterval: 0,
   Guards: [$CookieGuard],
   origins: $origins,
))
   ->on(Events::MessageReceived, static fn (Session $Session, Message $Message): string => "echo({$Session->identity}): {$Message->payload}")
   ->start();
PHP;

      $ReservePort = static function (): int {
         $Socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Socket) ? (string) stream_socket_get_name($Socket, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Socket)) {
            fclose($Socket);
         }

         return $port;
      };

      $key = 'dGhlIHNhbXBsZSBub25jZQ==';
      $expectedAccept = base64_encode(sha1("{$key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));

      $Mask = static function (int $opcode, string $payload): string {
         $length = strlen($payload);
         $head = chr(0x80 | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else {
            $head .= chr(0x80 | 126) . pack('n', $length);
         }
         $mask = "\x37\xfa\x21\x3d";
         $masked = $payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);

         return "{$head}{$mask}{$masked}";
      };

      $ReadHead = static function ($Socket): array {
         $head = '';
         $eof = false;
         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            $chunk = fread($Socket, 4096);
            if ($chunk === false || $chunk === '') {
               if (feof($Socket)) {
                  $eof = true;
                  break;
               }
               usleep(10_000);
               continue;
            }
            $head .= $chunk;
            if (str_contains($head, "\r\n\r\n")) {
               break;
            }
         }
         // ? On a 4xx refusal, confirm the peer closes cleanly with zero trailing bytes
         if ($eof === false && str_starts_with($head, 'HTTP/1.1 101') === false) {
            $closeDeadline = hrtime(true) + 1_500_000_000;
            while (feof($Socket) === false && hrtime(true) < $closeDeadline) {
               $extra = fread($Socket, 1024);
               if ($extra === '' || $extra === false) {
                  if (feof($Socket)) {
                     break;
                  }
                  usleep(10_000);
                  continue;
               }
               $head .= $extra;
            }
            $eof = feof($Socket);
         }

         return [$head, $eof];
      };

      $ReadFrame = static function ($Socket): null|string {
         $buf = '';
         $deadline = hrtime(true) + 3_000_000_000;
         while (strlen($buf) < 2 && hrtime(true) < $deadline) {
            $chunk = fread($Socket, 2 - strlen($buf));
            if ($chunk === false || $chunk === '') {
               if (feof($Socket)) {
                  return null;
               }
               usleep(10_000);
               continue;
            }
            $buf .= $chunk;
         }
         if (strlen($buf) < 2) {
            return null;
         }
         $len = ord($buf[1]) & 0x7F;
         if ($len === 126) {
            $ext = fread($Socket, 2);
            if ($ext === false || strlen($ext) < 2) {
               return null;
            }
            $unpacked = unpack('n', $ext);
            $len = $unpacked === false ? 0 : (int) $unpacked[1];
         }
         $payload = '';
         while (strlen($payload) < $len && hrtime(true) < $deadline) {
            $chunk = fread($Socket, $len - strlen($payload));
            if ($chunk === false || $chunk === '') {
               if (feof($Socket)) {
                  break;
               }
               usleep(10_000);
               continue;
            }
            $payload .= $chunk;
         }

         return $payload;
      };

      $Dial = static function (int $port) {
         $deadline = hrtime(true) + 5_000_000_000;
         while (hrtime(true) < $deadline) {
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.5);
            if ($Client !== false) {
               stream_set_timeout($Client, 2);

               return $Client;
            }
            usleep(25_000);
         }

         return false;
      };

      $Upgrade = static function (int $port, string $extraHeaders) use ($Dial, $ReadHead, $key): array {
         $Client = $Dial($port);
         if ($Client === false) {
            return [false, '', false];
         }
         $req = "GET /ws HTTP/1.1\r\n"
            . "Host: 127.0.0.1:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . $extraHeaders
            . "\r\n";
         fwrite($Client, $req);
         [$head, $eof] = $ReadHead($Client);

         return [$Client, $head, $eof];
      };

      $GuardHits = static function (string $file): int {
         if (is_file($file) === false) {
            return 0;
         }

         return substr_count((string) file_get_contents($file), "hit\n");
      };

      $Storage = Temporaries::reserve('ws-origins-live');
      $Processes = [];
      $Evidence = ['error' => ''];

      $StartServer = static function (string $name, int $port, string $mode) use ($ServerScript, $Storage, &$Processes): array {
         $dir = "{$Storage}/{$name}";
         @mkdir($dir, 0777, true);
         $guardFile = "{$Storage}/{$name}-guard.log";
         $warnFile = "{$Storage}/{$name}-warn.log";
         $Environment = (array) getenv();
         $Environment['WSO_LIVE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $Environment['WSO_LIVE_PORT'] = (string) $port;
         $Environment['WSO_LIVE_ORIGINS'] = $mode;
         $Environment['WSO_LIVE_GUARD_FILE'] = $guardFile;
         $Environment['WSO_LIVE_WARN_FILE'] = $warnFile;
         $Environment['BOOTGLY_STORAGE_DIR'] = "{$dir}/";

         $Process = proc_open(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-r', $ServerScript],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$Storage}/{$name}-out.log", 'a'], 2 => ['file', "{$Storage}/{$name}-err.log", 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         if (is_resource($Process)) {
            $Processes[] = $Process;
         }

         return [$guardFile, $warnFile];
      };

      try {
         // @ Server 1: Guards + origins allowlist
         $portA = $ReservePort();
         [$guardFileA, $warnFileA] = $StartServer('listed', $portA, 'listed');

         // # 1. Unlisted Origin WITH valid cookie -> 403, closed, no accept, guard hits = 0
         [$Socket, $head, $eof] = $Upgrade($portA, "Origin: https://evil.example\r\nCookie: sid=s3cret\r\n");
         if (is_resource($Socket)) {
            fclose($Socket);
         }
         $Evidence['unlisted'] = [
            str_starts_with($head, "HTTP/1.1 403 Forbidden\r\n"),
            str_contains($head, "Connection: close\r\n"),
            str_contains($head, 'Sec-WebSocket-Accept'),
            $eof,
            $GuardHits($guardFileA),
         ];

         // # 2. Origin: null, empty Origin:, repeated Origin WITH valid cookie -> all 403, guard hits still 0
         $Hostile = [];
         foreach ([
            'null' => "Origin: null\r\nCookie: sid=s3cret\r\n",
            'empty' => "Origin:\r\nCookie: sid=s3cret\r\n",
            'duplicate' => "Origin: https://app.example.com\r\nOrigin: https://evil.example\r\nCookie: sid=s3cret\r\n",
         ] as $label => $headers) {
            [$Socket, $head, $eof] = $Upgrade($portA, $headers);
            if (is_resource($Socket)) {
               fclose($Socket);
            }
            $Hostile[$label] = [
               str_starts_with($head, "HTTP/1.1 403 Forbidden\r\n"),
               $eof,
               $GuardHits($guardFileA),
            ];
         }
         $Evidence['hostile'] = $Hostile;

         // # 3. Listed Origin (explicit default port :443) WITH valid cookie -> 101 + echo + guard hits = 1
         [$Socket, $head] = $Upgrade($portA, "Origin: https://app.example.com:443\r\nCookie: sid=s3cret\r\n");
         $echo = null;
         if (is_resource($Socket)) {
            if (str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n")) {
               fwrite($Socket, $Mask(0x1, 'hello'));
               $echo = $ReadFrame($Socket);
            }
            fclose($Socket);
         }
         $Evidence['listed'] = [
            str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n"),
            str_contains($head, "Sec-WebSocket-Accept: {$expectedAccept}\r\n"),
            $echo,
            $GuardHits($guardFileA),
         ];

         // # 4. Listed Origin (mixed case) WITHOUT cookie -> 401 (guard ran after origin check)
         [$Socket, $head] = $Upgrade($portA, "Origin: https://APP.EXAMPLE.COM\r\n");
         if (is_resource($Socket)) {
            fclose($Socket);
         }
         $Evidence['listed_unauth'] = [
            str_starts_with($head, "HTTP/1.1 401 Unauthorized\r\n"),
            $GuardHits($guardFileA),
         ];

         // # 5. Absent Origin (non-browser client) WITH valid cookie -> 101 + echo
         [$Socket, $head] = $Upgrade($portA, "Cookie: sid=s3cret\r\n");
         $cliEcho = null;
         if (is_resource($Socket)) {
            if (str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n")) {
               fwrite($Socket, $Mask(0x1, 'cli-ok'));
               $cliEcho = $ReadFrame($Socket);
            }
            fclose($Socket);
         }
         $Evidence['absent'] = [
            str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n"),
            $cliEcho,
            $GuardHits($guardFileA),
         ];

         // # Server 1 had origins configured -> zero startup warnings
         $Evidence['warn_listed'] = is_file($warnFileA) ? trim((string) file_get_contents($warnFileA)) : '';

         // @ Server 2: Guards + empty origins: [] -> logs startup warning once AND admits cross-origin browser
         $portB = $ReservePort();
         [$guardFileB, $warnFileB] = $StartServer('open', $portB, 'empty');

         [$Socket, $head] = $Upgrade($portB, "Origin: https://any-page.example\r\nCookie: sid=s3cret\r\n");
         $openEcho = null;
         if (is_resource($Socket)) {
            if (str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n")) {
               fwrite($Socket, $Mask(0x1, 'open-ok'));
               $openEcho = $ReadFrame($Socket);
            }
            fclose($Socket);
         }
         $warnText = is_file($warnFileB) ? trim((string) file_get_contents($warnFileB)) : '';
         $Evidence['open_server'] = [
            str_starts_with($head, "HTTP/1.1 101 Switching Protocols\r\n"),
            $openEcho,
            $GuardHits($guardFileB),
            $warnText !== '' && str_contains($warnText, 'origins'),
            substr_count($warnText === '' ? '' : "{$warnText}\n", "\n"),
         ];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         $pids = [];
         foreach ($Processes as $Process) {
            if (is_resource($Process)) {
               $Status = proc_get_status($Process);
               $pid = (int) ($Status['pid'] ?? 0);
               if ($pid > 0) {
                  $pids[] = $pid;
                  @posix_kill(-$pid, SIGTERM);
                  usleep(50_000);
                  @posix_kill(-$pid, SIGKILL);
               }
               proc_terminate($Process, SIGKILL);
               proc_close($Process);
            }
         }
         foreach ($pids as $pid) {
            $reapDeadline = hrtime(true) + 2_000_000_000;
            while (@posix_kill(-$pid, 0) && hrtime(true) < $reapDeadline) {
               usleep(10_000);
            }
         }

         $real = realpath($Storage);
         $root = realpath(dirname($Storage));
         if ($real !== false && $root !== false && str_starts_with($real, "{$root}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Entries as $Entry) {
               $path = $Entry->getPathname();
               if (str_starts_with($path, "{$real}/") === false) {
                  continue;
               }
               if ($Entry->isDir() && $Entry->isLink() === false) {
                  @rmdir($path);
               }
               else {
                  @unlink($path);
               }
            }
            @rmdir($real);
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the live E2E fixture runs cleanly: {$Evidence['error']}"
      );
      yield assert(
         assertion: ($Evidence['unlisted'] ?? null) === [true, true, false, true, 0],
         description: 'unlisted Origin with valid cookie gets 403 Forbidden + Connection: close, no Accept, socket EOF, and guard never runs: ' . json_encode($Evidence['unlisted'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['hostile'] ?? null) === [
            'null' => [true, true, 0],
            'empty' => [true, true, 0],
            'duplicate' => [true, true, 0],
         ],
         description: 'Origin: null, empty Origin:, and duplicate Origin headers get 403 without running guards: ' . json_encode($Evidence['hostile'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['listed'] ?? null) === [true, true, 'echo(user-42): hello', 1],
         description: 'listed Origin with valid cookie upgrades (101) and echoes over the authenticated session: ' . json_encode($Evidence['listed'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['listed_unauth'] ?? null) === [true, 2],
         description: 'listed Origin without cookie reaches guard and receives 401 Unauthorized: ' . json_encode($Evidence['listed_unauth'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['absent'] ?? null) === [true, 'echo(user-42): cli-ok', 3],
         description: 'absent Origin (non-browser client) with valid cookie upgrades (101) and echoes: ' . json_encode($Evidence['absent'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['warn_listed'] ?? null) === '',
         description: 'server with Guards and non-empty origins logs no startup warning: ' . json_encode($Evidence['warn_listed'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['open_server'] ?? null) === [true, 'echo(user-42): open-ok', 1, true, 1],
         description: 'server with Guards and empty origins logs one startup warning and preserves cross-origin upgrades: ' . json_encode($Evidence['open_server'] ?? null)
      );
   }
);
