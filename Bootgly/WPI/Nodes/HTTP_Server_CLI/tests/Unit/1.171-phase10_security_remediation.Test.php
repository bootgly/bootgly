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
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function bin2hex;
use function count;
use function explode;
use function fclose;
use function feof;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function getmypid;
use function hrtime;
use function is_dir;
use function is_file;
use function is_resource;
use function json_encode;
use function mkdir;
use function ord;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function unpack;
use function usleep;
use Closure;
use FilesystemIterator;
use Generator;
use InvalidArgumentException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as H2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RequestId;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test as HTTPTest;


return new Test(
   description: 'Phase 10 security remediation: H1 encode-exception containment (live HTTP/1.0/1.1/2 worker survival) and L2 trailer-aware 404/capture/replay',
   test: function () {
      $root = sys_get_temp_dir() . '/bootgly-phase10-sec-' . getmypid() . '-' . bin2hex(random_bytes(4));
      mkdir("{$root}/storage", 0700, true);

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

      $ReadOneH1 = static function (mixed $Socket): string {
         $raw = '';
         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            $chunk = @fread($Socket, 8192);
            if ($chunk === '' || $chunk === false) {
               if (feof($Socket)) {
                  break;
               }
               usleep(5_000);
               continue;
            }
            $raw .= $chunk;
            $sep = strpos($raw, "\r\n\r\n");
            if ($sep === false) {
               continue;
            }
            $head = substr($raw, 0, $sep);
            $body = substr($raw, $sep + 4);
            if (str_contains($head, 'Transfer-Encoding: chunked')) {
               if (str_contains($body, "\r\n0\r\n") && str_contains($body, "\r\n\r\n")) {
                  break;
               }
               continue;
            }
            if (preg_match('/Content-Length:\s*([0-9]+)/i', $head, $m) === 1) {
               if (strlen($body) >= (int) $m[1]) {
                  break;
               }
               continue;
            }
         }

         return $raw;
      };

      $autoboot = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $notifyLog = "{$root}/notify.log";
      $script = "{$root}/server_h1.php";

      file_put_contents($script, <<<PHP
<?php
\$port = (int) \$argv[1];
\$storage = \$argv[2];
\$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', \$storage);
require '{$autoboot}';

use Bootgly\\ABI\\Debugging\\Data\\Throwables;
use Bootgly\\API\\Endpoints\\Server\\Modes;
use Bootgly\\API\\Projects\\Project;
use Bootgly\\WPI\\Modules\\HTTP\\Protocols;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Configs;
use Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Events;

define('BOOTGLY_PROJECT', new Project(
   name: 'Phase10H1',
   boot: static function (): void {},
   exportable: false
));

Throwables::\$reporters = [
   static function (Throwable \$Throwable, array \$context): void {
      file_put_contents(
         '{$notifyLog}',
         (\$context['phase'] ?? '') . '|' . (\$context['URI'] ?? '') . '|' . \$Throwable::class . "\\n",
         FILE_APPEND
      );
   },
];

\$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
\$Server->configure(new Configs(host: '127.0.0.1', port: \$port, workers: 1, protocols: Protocols::Auto));
\$Server->on(Events::RequestReceived, static function (\$Request, \$Response, \$Router): Generator {
   yield \$Router->route('/pid', static fn (\$Req, \$Res) => \$Res(code: 200, body: (string) getmypid()), GET);
   yield \$Router->route('/timing', static function (\$Req, \$Res) {
      \$Res(code: 200, body: 'timed');
      \$Res->trailers = ['server-timing' => 'db;dur=4.2'];
      return \$Res;
   }, GET);
   yield \$Router->route('/defer-timing', static function (\$Req, \$Res) {
      \$Res->defer(static function (\$Deferred): void {
         \$Deferred(code: 200, body: 'deferred-timed');
         \$Deferred->trailers = ['server-timing' => 'defer;dur=1.2'];
      });
      return \$Res;
   }, GET);
   yield \$Router->route('/defer-user-logic', static function (\$Req, \$Res) {
      \$Res->defer(static function (\$Deferred): void {
         \$Deferred(code: 200, body: 'about-to-throw');
         \$Deferred->trailers = ['server-timing' => 'user;dur=0.5'];
         throw new LogicException('user-defer-logic');
      });
      return \$Res;
   }, GET);
   yield \$Router->route('/defer-204-trailer', static function (\$Req, \$Res) {
      \$Res->defer(static function (\$Deferred): void {
         \$Deferred(code: 204, body: '');
         \$Deferred->trailers = ['server-timing' => 'no-204;dur=0.5'];
      });
      return \$Res;
   }, GET);
   yield \$Router->route('/bad-trailer', static function (\$Req, \$Res) {
      \$Res(code: 200, body: 'bad');
      \$Res->trailers = ['Bad-Upper' => '1'];
      return \$Res;
   }, GET);
});
\$Server->start();
PHP);

      $port = $PickPort();
      $Process = null;
      $Pipes = [];
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', $script, (string) $port, "{$root}/storage/s1"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            null
         );
         if (is_resource($Process)) {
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
               usleep(40_000);
            }
         }

         // # 1. H1 live 1-worker server survival under HTTP/1.0 trailer probe + invalid trailer + HTTP/2 sibling isolation
         $Innocent = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         $pidBefore = 0;
         $pidAfter = 0;
         $h10Wire = '';
         $deferH10Wire = '';
         $deferUserLogicH10Wire = '';
         $defer204H11Wire = '';
         $deferH11Wire = '';
         $badH11Wire = '';
         $badH11EofPrompt = false;
         $h10EofPrompt = false;
         $badH10Wire = '';
         $badH10EofPrompt = false;
         $controlH11Wire = '';
         $h2Streams = [];

         if (is_resource($Innocent)) {
            stream_set_timeout($Innocent, 3);
            fwrite($Innocent, "GET /pid HTTP/1.1\r\nHost: localhost\r\nConnection: keep-alive\r\n\r\n");
            $pidResp1 = $ReadOneH1($Innocent);
            $parts1 = explode("\r\n\r\n", $pidResp1, 2);
            $pidBefore = (int) trim($parts1[1] ?? '0');

            // Attacker #1: unauthenticated HTTP/1.0 request hitting a legitimate trailer route (/timing)
            // T7: verify server closes socket promptly (not via client read timeout)
            $Attacker1 = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Attacker1)) {
               stream_set_timeout($Attacker1, 2);
               $tStart = hrtime(true);
               fwrite($Attacker1, "GET /timing HTTP/1.0\r\nHost: localhost\r\nConnection: keep-alive\r\n\r\n");
               $h10Wire = (string) stream_get_contents($Attacker1);
               $h10EofPrompt = feof($Attacker1) && (hrtime(true) - $tStart) < 1_000_000_000;
               fclose($Attacker1);
            }

            // Attacker #1b (LOW-4): unauthenticated HTTP/1.0 request hitting a deferred trailer route (/defer-timing)
            $Attacker1b = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Attacker1b)) {
               stream_set_timeout($Attacker1b, 3);
               fwrite($Attacker1b, "GET /defer-timing HTTP/1.0\r\nHost: localhost\r\n\r\n");
               $deferH10Wire = (string) stream_get_contents($Attacker1b);
               fclose($Attacker1b);
            }

            // Attacker #1e (T7): HTTP/1.0 request hitting an invalid-trailer route (/bad-trailer) returns HTTP/1.0 500 + close + notify
            $Attacker1e = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Attacker1e)) {
               stream_set_timeout($Attacker1e, 2);
               $tStart = hrtime(true);
               fwrite($Attacker1e, "GET /bad-trailer HTTP/1.0\r\nHost: localhost\r\nConnection: keep-alive\r\n\r\n");
               $badH10Wire = (string) stream_get_contents($Attacker1e);
               $badH10EofPrompt = feof($Attacker1e) && (hrtime(true) - $tStart) < 1_000_000_000;
               fclose($Attacker1e);
            }

            // Negative #1c: deferred HTTP/1.0 user-thrown LogicException with trailers set must return 500 + notify (never 505)
            $NegUserLogic = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($NegUserLogic)) {
               stream_set_timeout($NegUserLogic, 3);
               fwrite($NegUserLogic, "GET /defer-user-logic HTTP/1.0\r\nHost: localhost\r\n\r\n");
               $deferUserLogicH10Wire = (string) stream_get_contents($NegUserLogic);
               fclose($NegUserLogic);
            }

            // Negative #1d: deferred HTTP/1.1 204+trailers must return 500 + notify (never 505)
            $Neg204 = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Neg204)) {
               stream_set_timeout($Neg204, 3);
               fwrite($Neg204, "GET /defer-204-trailer HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
               $defer204H11Wire = (string) stream_get_contents($Neg204);
               fclose($Neg204);
            }

            // Attacker #2: HTTP/1.1 keep-alive request hitting an invalid-trailer route (/bad-trailer)
            // T7: server MUST close the keep-alive connection promptly after 500 (`closeAfterWrite = true`)
            $Attacker2 = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
            if (is_resource($Attacker2)) {
               stream_set_timeout($Attacker2, 2);
               $tStart = hrtime(true);
               fwrite($Attacker2, "GET /bad-trailer HTTP/1.1\r\nHost: localhost\r\nConnection: keep-alive\r\n\r\n");
               $badH11Wire = (string) stream_get_contents($Attacker2);
               $badH11EofPrompt = feof($Attacker2) && (hrtime(true) - $tStart) < 1_000_000_000;
               fclose($Attacker2);
            }

            // Innocent keep-alive client sends a 2nd request on the SAME open TCP socket
            fwrite($Innocent, "GET /pid HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $pidResp2 = $ReadOneH1($Innocent);
            $parts2 = explode("\r\n\r\n", $pidResp2, 2);
            $pidAfter = (int) trim($parts2[1] ?? '0');
            fclose($Innocent);
         }

         // Control HTTP/1.1 request to /timing must return 200 OK with server-timing trailer
         $ControlH1 = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         if (is_resource($ControlH1)) {
            stream_set_timeout($ControlH1, 3);
            fwrite($ControlH1, "GET /timing HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $controlH11Wire = (string) stream_get_contents($ControlH1);
            fclose($ControlH1);
         }

         // Control HTTP/1.1 request to /defer-timing must return 200 OK with deferred server-timing trailer
         $ControlDeferH1 = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         if (is_resource($ControlDeferH1)) {
            stream_set_timeout($ControlDeferH1, 3);
            fwrite($ControlDeferH1, "GET /defer-timing HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $deferH11Wire = (string) stream_get_contents($ControlDeferH1);
            fclose($ControlDeferH1);
         }

         // Control HTTP/2 multiplexed connection: stream 1 (/bad-trailer -> 500) + stream 3 (/timing -> 200 + trailer)
         $H2Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
         if (is_resource($H2Client)) {
            stream_set_timeout($H2Client, 3);
            $HPACK = new HPACK;
            $bBad = $HPACK->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':authority', 'localhost'],
               [':path', '/bad-trailer'],
            ]);
            $bOk = $HPACK->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':authority', 'localhost'],
               [':path', '/timing'],
            ]);
            $wire = HTTP2::PREFACE
               . H2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . H2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $bBad)
               . H2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $bOk);
            fwrite($H2Client, $wire);

            $buf = '';
            $closed = [];
            $h2Deadline = hrtime(true) + 3_000_000_000;
            while (hrtime(true) < $h2Deadline && count($closed) < 2) {
               $chunk = @fread($H2Client, 8192);
               if ($chunk === '' || $chunk === false) {
                  if (feof($H2Client)) {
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
                  $sid = $unpacked[1] & 0x7FFFFFFF;
                  $payload = substr($buf, 9, $len);
                  $buf = substr($buf, 9 + $len);

                  if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                     @fwrite($H2Client, H2Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                  }
                  else if ($sid > 0 && $type === HTTP2::FRAME_HEADERS) {
                     $pairs = $HPACK->decode($payload, 65536) ?? [];
                     $h2Streams[$sid] ??= ['headers' => [], 'trailers' => [], 'body' => ''];
                     $target = $h2Streams[$sid]['headers'] === [] ? 'headers' : 'trailers';
                     foreach ($pairs as [$k, $v]) {
                        $h2Streams[$sid][$target][$k] = $v;
                     }
                     if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                        $closed[$sid] = true;
                     }
                  }
                  else if ($sid > 0 && $type === HTTP2::FRAME_DATA) {
                     $h2Streams[$sid] ??= ['headers' => [], 'trailers' => [], 'body' => ''];
                     $h2Streams[$sid]['body'] .= $payload;
                     if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                        $closed[$sid] = true;
                     }
                  }
               }
            }
            fclose($H2Client);
         }

         $notified = is_file($notifyLog) ? trim((string) file_get_contents($notifyLog)) : '';
         $notifyLines = $notified === '' ? [] : explode("\n", $notified);

         yield assert(
            assertion: $pidBefore > 0
               && $pidAfter === $pidBefore
               && str_starts_with($h10Wire, "HTTP/1.0 505 HTTP Version Not Supported\r\n")
               && str_contains($h10Wire, "Connection: close\r\n")
               && $h10EofPrompt === true
               && str_starts_with($badH10Wire, "HTTP/1.0 500 Internal Server Error\r\n")
               && str_contains($badH10Wire, "Connection: close\r\n")
               && $badH10EofPrompt === true
               && str_starts_with($deferH10Wire, "HTTP/1.0 505 HTTP Version Not Supported\r\n")
               && str_contains($deferH10Wire, "Connection: close\r\n")
               && str_starts_with($deferUserLogicH10Wire, "HTTP/1.0 500 Internal Server Error\r\n")
               && str_starts_with($defer204H11Wire, "HTTP/1.1 500 Internal Server Error\r\n")
               && str_starts_with($badH11Wire, "HTTP/1.1 500 Internal Server Error\r\n")
               && str_contains($badH11Wire, "Connection: close\r\n")
               && $badH11EofPrompt === true
               && str_starts_with($controlH11Wire, "HTTP/1.1 200 OK\r\n")
               && str_contains($controlH11Wire, "Transfer-Encoding: chunked\r\n")
               && str_contains($controlH11Wire, "server-timing: db;dur=4.2\r\n")
               && str_starts_with($deferH11Wire, "HTTP/1.1 200 OK\r\n")
               && str_contains($deferH11Wire, "Transfer-Encoding: chunked\r\n")
               && str_contains($deferH11Wire, "server-timing: defer;dur=1.2\r\n")
               && ($h2Streams[1]['headers'][':status'] ?? '') === '500'
               && ($h2Streams[3]['headers'][':status'] ?? '') === '200'
               && ($h2Streams[3]['body'] ?? '') === 'timed'
               && ($h2Streams[3]['trailers']['server-timing'] ?? '') === 'db;dur=4.2'
               && count($notifyLines) === 5
               && str_contains($notified, '/timing') === false
               && str_contains($notified, '/defer-timing') === false
               && str_contains($notified, '|/defer-user-logic|' . LogicException::class)
               && str_contains($notified, '|/defer-204-trailer|' . LogicException::class)
               && str_contains($notified, 'Encode|/bad-trailer|' . InvalidArgumentException::class),
            description: 'H1 + LOW-4 + T7: HTTP/1.0 trailer probes return 505 + prompt EOF, HTTP/1.0 & HTTP/1.1 invalid trailers return 500 + prompt EOF + notify, deferred user LogicException & 204+trailers return 500 + notify, worker PID never changes, keep-alive and HTTP/2 sibling streams survive cleanly'
         );
      }
      finally {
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
         $Clean($root);
      }

      // # 2. Direct Response::encode() contract + L2 trailer-aware unmatched-404, capture(), and replay check
      $WPI = WPI;
      $OldWPIServer = isSet($WPI->Server) ? $WPI->Server : null;
      $OldWPIRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWPIResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWPIRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $savedDisplay = Display::$segments;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $savedDecoders = TCP_Server_CLI::$Decoders;
      $savedListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldMetrics = HTTP_Server_CLI::$metrics;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $oldTests = isSet(SAPI::$Tests) ? SAPI::$Tests : null;
      $oldTestIndexHeader = SAPI::$testIndexHeader;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldEmitter = Emitter::$Instance;
      $oldAllowedHosts = Request::$allowedHosts;
      $OldStreamed = Decoder_HTTP2::$Streamed;
      $OldReporters = Throwables::$reporters;

      $Sockets = [];
      $Live = [];

      try {
         Display::show(Display::NONE);
         Timer::del();
         Cache::flush();

         TCP_Server_CLI::$context = [];
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(host: '127.0.0.1', port: 18271, workers: 1));
         $Collection = new Connections($Server);
         $TestEvent = new Select($Collection);
         TCP_Server_CLI::$Event = $TestEvent;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = new Encoder_;
         $WPI->Server = $Server;
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$health = null;
         HTTP_Server_CLI::$healths = [];
         HTTP_Server_CLI::$metrics = null;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         Request::$allowedHosts = [];
         Emitter::$Instance = new Emitter;
         Decoder_HTTP2::$Streamed = null;
         Throwables::$reporters = [];

         $MakeConn = static function () use (&$Sockets, &$Live): Connection {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new LogicException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Sockets[] = $Pair[0];
            $Sockets[] = $Pair[1];
            $Conn = new Connection($Pair[0], '127.0.0.1', 57000 + count($Live));
            $Live[] = $Conn;

            return $Conn;
         };

         // Direct Response::encode() MUST still throw LogicException on HTTP/1.0 trailers
         $DirectConn = $MakeConn();
         $DirectReq = new Request;
         $DirectReq->method = 'GET';
         $DirectReq->protocol = 'HTTP/1.0';
         $DirectReq->stream = 0;
         $DirectRes = new Response;
         $DirectRes->reset($DirectConn, $DirectReq);
         $DirectRes(code: 200, body: 'direct');
         $DirectRes->trailers = ['server-timing' => 'db;dur=1'];
         $directLen = null;
         $directThrewLogic = false;
         try {
            $DirectRes->encode($DirectConn, $directLen);
         }
         catch (LogicException) {
            $directThrewLogic = true;
         }

         // Direct Encoder_::capture() reflects $Response->trailers
         $CapRes = new Response(code: 200, body: '');
         $capEmpty = Encoder_::capture($CapRes);
         $CapRes->trailers = ['grpc-status' => '0'];
         $capWithTrailers = Encoder_::capture($CapRes);
         $captureDiffers = $capEmpty !== $capWithTrailers;

         // L2: Unmatched fallback setting $Response->trailers preserves 200 OK + trailers (unmediated & mediated, Encoder_ & Encoder_Testing)
         $FallbackHandler = static function (Request $Req, Response $Res, Router $Router): Generator {
            yield $Router->route('/only-matched', static fn (Request $R, Response $S): Response => $S(code: 200, body: 'matched'), methods: ['GET']);
            $Res->trailers = ['grpc-status' => '0'];
         };
         $NoopReq = static fn (): string => "GET /unmatched-trailer HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $NoopTest = static fn (string $r): bool => true;
         SAPI::$Tests = [
            HTTP_Server_CLI::class => [
               0 => new HTTPTest(response: $FallbackHandler, test: $NoopTest, request: $NoopReq),
               1 => new HTTPTest(response: $FallbackHandler, test: $NoopTest, request: $NoopReq, middlewares: [new RequestId]),
            ],
         ];

         $RunFallback = static function (string $encoderClass, bool $mediated) use ($MakeConn, $FallbackHandler): string {
            Cache::flush();
            HTTP_Server_CLI::$Router = new Router;
            HTTP_Server_CLI::$Response = new Response;
            SAPI::$Middlewares = new Middlewares;
            if ($mediated) {
               SAPI::$Middlewares->prepend(new RequestId);
            }
            SAPI::$Handler = $FallbackHandler;
            $Conn = $MakeConn();
            $idx = $mediated ? 1 : 0;
            $raw = $encoderClass === Encoder_Testing::class
               ? "GET /unmatched-trailer HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$idx}\r\n\r\n"
               : "GET /unmatched-trailer HTTP/1.1\r\nHost: localhost\r\n\r\n";
            HTTP_Server_CLI::$Request = new Request;
            $State = HTTP_Server_CLI::$Request->decode($Conn, $raw, strlen($raw));
            if ($State !== States::Complete) {
               return '';
            }
            $len = null;

            return $encoderClass === Encoder_Testing::class
               ? Encoder_Testing::encode($Conn, $len)
               : Encoder_::encode($Conn, $len);
         };

         $encUnmed = $RunFallback(Encoder_::class, false);
         $encMed = $RunFallback(Encoder_::class, true);
         $testUnmed = $RunFallback(Encoder_Testing::class, false);
         $testMed = $RunFallback(Encoder_Testing::class, true);

         // Control: truly untouched unmatched fallback STILL returns 404 Not Found
         Cache::flush();
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Router): Generator {
            yield $Router->route('/only-matched', static fn (Request $R, Response $S): Response => $S(code: 200, body: 'matched'), methods: ['GET']);
         };
         $MissConn = $MakeConn();
         $missRaw = "GET /truly-unmatched HTTP/1.1\r\nHost: localhost\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($MissConn, $missRaw, strlen($missRaw));
         $missLen = null;
         $missWire = Encoder_::encode($MissConn, $missLen);

         // L2: Replay check detects $Response->trailers mutated after $Next
         Cache::flush();
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         $cacheHits = 0;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Router) use (&$cacheHits): Generator {
            yield $Router->route('/cached-page', static function (Request $R, Response $S) use (&$cacheHits): Response {
               $cacheHits++;

               return $S(code: 200, body: 'cached-body');
            }, methods: ['GET'], cache: ['TTL' => 60]);
         };
         // Prime cache entry
         $PrimeConn = $MakeConn();
         $primeRaw = "GET /cached-page HTTP/1.1\r\nHost: localhost\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($PrimeConn, $primeRaw, strlen($primeRaw));
         $primeLen = null;
         $primeWire = Encoder_::encode($PrimeConn, $primeLen);

         // Warm replay control (handler does NOT run again)
         $ReplayConn = $MakeConn();
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ReplayConn, $primeRaw, strlen($primeRaw));
         $replayLen = null;
         $replayWire = Encoder_::encode($ReplayConn, $replayLen);
         $hitsAfterReplay = $cacheHits;

         // T6: Reach Encoder_.php:2181 (`$Response->trailers === self::$admittedTrailers`) directly with
         // non-null `self::$wire`, NO middleware, and NO Handled listener: Session::save() mutates ONLY
         // `$Response->trailers` on the replayed response so ONLY line 2181 can trigger adopt()+re-encode!
         $SessionConn = $MakeConn();
         $SessionReq = new Request;
         $SessionReq->decode($SessionConn, $primeRaw, strlen($primeRaw));
         $SessionStub = new class extends Request\Session {
            public function __construct () {}

            public function save (): void
            {
               HTTP_Server_CLI::$Response->trailers = ['server-timing' => 'session-replay'];
            }
         };
         (new ReflectionProperty(Request::class, 'sessioned'))->setValue($SessionReq, true);
         (new ReflectionProperty(Request::class, 'Session'))->setValue($SessionReq, $SessionStub);
         HTTP_Server_CLI::$Request = $SessionReq;
         $sessionLen = null;
         $sessionReplayWire = Encoder_::encode($SessionConn, $sessionLen);
         $hitsAfterSessionReplay = $cacheHits;

         // Now attach a Handled listener that appends trailers onto the admitted response
         $HandledEmitter = new Emitter;
         $HandledEmitter->listen(
            Request\Events::Handled,
            static function (object $Emission): void {
               $Res = $Emission->payload[1] ?? null;
               if ($Res instanceof Response) {
                  $Res->trailers = ['server-timing' => 'post-handled'];
               }
            }
         );
         Emitter::$Instance = $HandledEmitter;
         $HitConn = $MakeConn();
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($HitConn, $primeRaw, strlen($primeRaw));
         $hitLen = null;
         $hitWire = Encoder_::encode($HitConn, $hitLen);

         // Also test a pure post-$Next middleware adding trailers after a cache-eligible response
         $TrailerMiddleware = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               $Result = $Next($Request, $Response);
               if ($Result instanceof Response) {
                  $Result->trailers = ['server-timing' => 'mw-trailer'];
               }

               return $Result;
            }
         };
         Emitter::$Instance = new Emitter;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->prepend($TrailerMiddleware);
         $MwConn = $MakeConn();
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($MwConn, $primeRaw, strlen($primeRaw));
         $mwLen = null;
         $mwWire = Encoder_::encode($MwConn, $mwLen);

         $fallbackOk = static fn (string $wire): bool => str_starts_with($wire, "HTTP/1.1 200 OK\r\n")
            && str_contains($wire, "Transfer-Encoding: chunked\r\n")
            && str_contains($wire, "grpc-status: 0\r\n");

         yield assert(
            assertion: $directThrewLogic
               && $captureDiffers
               && $fallbackOk($encUnmed)
               && $fallbackOk($encMed)
               && $fallbackOk($testUnmed)
               && $fallbackOk($testMed)
               && str_starts_with($missWire, "HTTP/1.1 404 Not Found\r\n")
               && str_contains($primeWire, 'cached-body')
               && str_contains($replayWire, 'cached-body')
               && $hitsAfterReplay === 1
               && $hitsAfterSessionReplay === 1
               && str_starts_with($sessionReplayWire, "HTTP/1.1 200 OK\r\n")
               && str_contains($sessionReplayWire, 'cached-body')
               && str_contains($sessionReplayWire, "Transfer-Encoding: chunked\r\n")
               && str_contains($sessionReplayWire, "server-timing: session-replay\r\n")
               && str_starts_with($hitWire, "HTTP/1.1 200 OK\r\n")
               && str_contains($hitWire, 'cached-body')
               && str_contains($hitWire, "server-timing: post-handled\r\n")
               && str_starts_with($mwWire, "HTTP/1.1 200 OK\r\n")
               && str_contains($mwWire, 'cached-body')
               && str_contains($mwWire, "server-timing: mw-trailer\r\n"),
            description: 'L2: Direct Response::encode() keeps LogicException contract; unmatched fallback setting trailers preserves 200 OK with trailers in Encoder_ & Encoder_Testing; capture() and replay honor trailers (' . json_encode([
               'direct' => $directThrewLogic,
               'cap' => $captureDiffers,
               'encUnmedOk' => $fallbackOk($encUnmed),
               'encMedOk' => $fallbackOk($encMed),
               'testUnmedOk' => $fallbackOk($testUnmed),
               'testMedOk' => $fallbackOk($testMed),
               'missOk' => str_starts_with($missWire, "HTTP/1.1 404 Not Found\r\n"),
               'primeOk' => str_contains($primeWire, 'cached-body'),
               'replayOk' => str_contains($replayWire, 'cached-body'),
               'hitsAfterReplay' => $hitsAfterReplay,
               'hitOk' => str_contains($hitWire, "server-timing: post-handled\r\n"),
               'mwOk' => str_contains($mwWire, "server-timing: mw-trailer\r\n"),
            ]) . ')'
         );
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
            }
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }

         Cache::flush();
         Display::$segments = $savedDisplay;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $savedDecoders;
         TCP_Server_CLI::$ListenerProtocols = $savedListenerProtocols;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$metrics = $oldMetrics;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         if ($oldTests !== null) {
            SAPI::$Tests = $oldTests;
         }
         SAPI::$testIndexHeader = $oldTestIndexHeader;
         SAPI::$Environment = $OldEnvironment;
         Catcher::$Environment = $OldCatcher;
         Emitter::$Instance = $OldEmitter;
         Request::$allowedHosts = $oldAllowedHosts;
         Decoder_HTTP2::$Streamed = $OldStreamed;
         Throwables::$reporters = $OldReporters;
         if ($OldWPIServer !== null) {
            $WPI->Server = $OldWPIServer;
         }
         if ($OldWPIRequest !== null) {
            $WPI->Request = $OldWPIRequest;
         }
         if ($OldWPIResponse !== null) {
            $WPI->Response = $OldWPIResponse;
         }
         if ($OldWPIRouter !== null) {
            $WPI->Router = $OldWPIRouter;
         }
      }
   }
);
