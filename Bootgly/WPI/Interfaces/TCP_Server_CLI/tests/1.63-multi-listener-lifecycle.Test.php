<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use const STREAM_CLIENT_CONNECT;
use function array_diff;
use function array_values;
use function assert;
use function base64_encode;
use function bin2hex;
use function chr;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function in_array;
use function is_array;
use function is_dir;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function ord;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function random_bytes;
use function rmdir;
use function str_contains;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function usleep;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * Live multi-listener lifecycle across TCP and WebSocket servers (using an
 * isolated temp `BOOTGLY_STORAGE_BASE` so `bootgly/storage/pids/` stays clean):
 * 1. One TCP server (plain + TLS listeners) serves both ports simultaneously
 *    and preserves BOTH listeners across live worker recycle (`maxRequests: 4`).
 * 2. Live `SIGUSR2` graceful reload (`workers: 2`) observes BOTH exact pre-reload
 *    worker PIDs from the persisted state JSON, replaces the entire worker pool,
 *    and answers on both plain and TLS ports from new workers.
 * 3. Live `SIGKILL` worker crash recovery revives the worker and preserves BOTH
 *    plain and TLS listeners.
 * 4. Live `WS_Server_CLI` multi-listener (`ws://` + `wss://`) completes real
 *    RFC 6455 upgrades and text frame echo on both ports under one worker pool.
 */
return new Test(
   description: 'TCP_Server_CLI & WS_Server_CLI: live multi-listener recycle, SIGUSR2 reload, SIGKILL recovery and live ws/wss',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || function_exists('pcntl_exec') === false
      || function_exists('socket_sendmsg') === false,
   test: function () {

      $Probe = static function (int $port, bool $TLS, float $timeout = 1.5): null|string {
         $scheme = $TLS ? 'tls' : 'tcp';
         $Context = stream_context_create([
            'ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false
            ]
         ]);
         $Client = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $c,
            $m,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $Context
         );
         if ($Client === false) {
            return null;
         }
         stream_set_timeout($Client, 2);
         @fwrite($Client, "ping\n");
         $reply = @fread($Client, 128);
         fclose($Client);

         return is_string($reply) && trim($reply) !== '' ? trim($reply) : null;
      };

      $WaitBoth = static function (int $plainPort, int $tlsPort, float $budget = 10.0) use ($Probe): null|array {
         $deadline = microtime(true) + $budget;
         while (microtime(true) < $deadline) {
            $a = $Probe($plainPort, false, 0.5);
            $b = $Probe($tlsPort, true, 0.5);
            if ($a !== null && $b !== null) {
               return [$a, $b];
            }
            usleep(50_000);
         }

         return null;
      };

      $ReadWorkers = static function (string $stateFile): array {
         $raw = @file_get_contents($stateFile);
         if (is_string($raw) === false || $raw === '') {
            return [];
         }
         $decoded = json_decode($raw, true);
         if (is_array($decoded) === false || is_array($decoded['workers'] ?? null) === false) {
            return [];
         }
         $pids = [];
         foreach ($decoded['workers'] as $pid) {
            if (is_int($pid) && $pid > 1) {
               $pids[] = (string) $pid;
            }
         }

         return array_values($pids);
      };

      $WSRoundTrip = static function (int $port, bool $TLS, string $payload, float $timeout = 1.5): null|string {
         $scheme = $TLS ? 'tls' : 'tcp';
         $Context = stream_context_create([
            'ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false
            ]
         ]);
         $Client = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $c,
            $m,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $Context
         );
         if ($Client === false) {
            return null;
         }
         stream_set_timeout($Client, 2);
         $key = base64_encode(random_bytes(16));
         $handshake = "GET / HTTP/1.1\r\n"
            . "Host: 127.0.0.1:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
         if (@fwrite($Client, $handshake) === false) {
            fclose($Client);
            return null;
         }
         $headers = '';
         while (str_contains($headers, "\r\n\r\n") === false) {
            $chunk = @fread($Client, 1024);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $headers .= $chunk;
         }
         if (str_contains($headers, '101 Switching Protocols') === false) {
            fclose($Client);
            return null;
         }

         // @ Send masked RFC 6455 text frame (FIN=1, opcode=0x1, MASK=1, len < 126)
         $mask = random_bytes(4);
         $len = strlen($payload);
         $masked = '';
         for ($i = 0; $i < $len; $i++) {
            $masked .= chr(ord($payload[$i]) ^ ord($mask[$i % 4]));
         }
         $frame = chr(0x81) . chr(0x80 | $len) . $mask . $masked;
         @fwrite($Client, $frame);

         $reply = @fread($Client, 256);
         fclose($Client);
         if (is_string($reply) === false || strlen($reply) < 2) {
            return null;
         }
         $replyLen = ord($reply[1]) & 0x7F;
         if (strlen($reply) < 2 + $replyLen) {
            return null;
         }

         return substr($reply, 2, $replyLen);
      };

      $storage = sys_get_temp_dir() . '/bootgly-tcp-ml-storage-' . getmypid() . '-' . bin2hex(random_bytes(4));
      $scriptPath = "{$storage}/tcp_server.php";
      $wsScriptPath = "{$storage}/ws_server.php";

      $Script = <<<'PHP'
<?php
if (getenv('TCP_ML_SETSID') === '1') {
   $sid = posix_setsid();
   if ($sid === false || $sid === -1) {
      exit(125);
   }
   putenv('TCP_ML_SETSID=0');
}

define('BOOTGLY_STORAGE_BASE', getenv('TCP_ML_STORAGE'));
require getenv('TCP_ML_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Events;

final class MultiListenerProbe extends TCP_Server_CLI
{
   public static function boot (mixed $Environment): void
   {
   }
}

$cert = getenv('TCP_ML_CERT');
$key = getenv('TCP_ML_KEY');
$Server = new MultiListenerProbe(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('TCP_ML_PLAIN'),
   workers: (int) getenv('TCP_ML_WORKERS'),
   maxRequests: (int) getenv('TCP_ML_MAX'),
   jitter: 0.0,
   Listeners: [
      new Listener(
         port: (int) getenv('TCP_ML_TLS'),
         secure: [
            'local_cert' => $cert,
            'local_pk' => $key,
            'verify_peer' => false,
            'verify_peer_name' => false
         ]
      )
   ]
));
$Server->on(Events::DataReceive, static function ($input): string {
   return (string) getmypid();
});
$Server->start();
PHP;

      $WSScript = <<<'PHP'
<?php
$sid = posix_setsid();
if ($sid === false || $sid === -1) {
   exit(125);
}

define('BOOTGLY_STORAGE_BASE', getenv('WS_ML_STORAGE'));
require getenv('WS_ML_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;

$Server = new WS_Server_CLI(Mode: Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('WS_ML_PLAIN'),
   workers: 1,
   heartbeatInterval: 0,
   Listeners: [
      new Listener(
         port: (int) getenv('WS_ML_TLS'),
         secure: [
            'local_cert' => getenv('WS_ML_CERT'),
            'local_pk' => getenv('WS_ML_KEY'),
            'verify_peer' => false,
            'verify_peer_name' => false
         ]
      )
   ]
));
$Server->on(Events::MessageReceived, static function ($Session, $Message): string {
   return "echo:{$Message->payload}";
});
$Server->start();
PHP;

      $Launch = static function (int $plainPort, int $tlsPort, int $workers, int $maxRequests) use ($scriptPath, $storage): array {
         $env = (array) getenv();
         $env['TCP_ML_SETSID'] = '1';
         $env['TCP_ML_STORAGE'] = $storage;
         $env['TCP_ML_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $env['TCP_ML_CERT'] = BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem';
         $env['TCP_ML_KEY'] = BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem';
         $env['TCP_ML_PLAIN'] = (string) $plainPort;
         $env['TCP_ML_TLS'] = (string) $tlsPort;
         $env['TCP_ML_WORKERS'] = (string) $workers;
         $env['TCP_ML_MAX'] = (string) $maxRequests;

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

         return [$Process, $Pipes, $pid];
      };

      /** End a server and answer what it printed: a failed case names its cause. */
      $Stop = static function (mixed $Process, array $Pipes, int $pid): string {
         if ($pid > 1) {
            @posix_kill(-$pid, SIGTERM);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline && @posix_kill(-$pid, 0)) {
               usleep(50_000);
            }
            @posix_kill(-$pid, SIGKILL);
         }
         $output = '';
         foreach ($Pipes as $Pipe) {
            if (is_resource($Pipe)) {
               $output .= (string) stream_get_contents($Pipe);
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            @proc_close($Process);
         }

         // :
         return 'the server printed: ' . trim(substr($output, -1_200));
      };

      $active = [];
      try {
         mkdir($storage, 0700, true);
         file_put_contents($scriptPath, $Script);
         file_put_contents($wsScriptPath, $WSScript);

         // # 1) Worker recycle (1 worker, maxRequests=4) preserves BOTH plain and TLS listeners
         //      Wait for state JSON to confirm worker #1 is up before probing (no startup-vs-recycle race).
         $plain1 = Ports::reserve();
         $tls1 = Ports::reserve();
         [$Proc1, $Pipes1, $pid1] = $Launch($plain1, $tls1, 1, 4);
         $active[] = [$Proc1, $Pipes1, $pid1];

         $stateFile1 = "{$storage}/pids/MultiListenerProbe.{$plain1}.json";
         $bootedWorkers1 = [];
         $deadline = microtime(true) + 10.0;
         while (microtime(true) < $deadline) {
            $bootedWorkers1 = $ReadWorkers($stateFile1);
            if (count($bootedWorkers1) === 1) {
               break;
            }
            usleep(50_000);
         }

         $first = count($bootedWorkers1) === 1 ? $WaitBoth($plain1, $tls1, 10.0) : null;
         $beforePid = $bootedWorkers1[0] ?? '';
         $bothSameWorker = $first !== null && $first[0] === $beforePid && $first[1] === $beforePid && $beforePid !== '';

         // ! WaitBoth spent 2 of 4 requests; send 2 more to trigger maxRequests=4 recycle cleanly
         $Probe($plain1, false, 0.5);
         $Probe($tls1, true, 0.5);
         $afterPlain = null;
         $afterTls = null;
         $deadline = microtime(true) + 8.0;
         while (microtime(true) < $deadline) {
            $a = $Probe($plain1, false, 0.5);
            if ($a !== null && $a !== $beforePid) {
               $afterPlain = $a;
               $afterTls = $Probe($tls1, true, 0.5);
               if ($afterTls !== null && $afterTls !== $beforePid) {
                  break;
               }
            }
            usleep(60_000);
         }

         $printed = $Stop($Proc1, $Pipes1, $pid1);
         $active = [];

         yield assert(
            assertion: $bothSameWorker
               && $afterPlain !== null && $afterPlain !== $beforePid
               && $afterTls !== null && $afterTls !== $beforePid,
            description: "Worker recycle preserves both plain and TLS listeners (before={$beforePid}, afterPlain=" . ($afterPlain ?? 'null') . ', afterTls=' . ($afterTls ?? 'null') . ") — {$printed}"
         );

         // # 2) SIGUSR2 graceful reload (2 workers) + exact 2-PID pre/post verification via state JSON
         $plain2 = Ports::reserve();
         $tls2 = Ports::reserve();
         [$Proc2, $Pipes2, $pid2] = $Launch($plain2, $tls2, 2, 0);
         $active[] = [$Proc2, $Pipes2, $pid2];

         $stateFile2 = "{$storage}/pids/MultiListenerProbe.{$plain2}.json";
         $initial = $WaitBoth($plain2, $tls2, 10.0);
         $beforeWorkers = [];
         $deadline = microtime(true) + 5.0;
         while (microtime(true) < $deadline) {
            $beforeWorkers = $ReadWorkers($stateFile2);
            if (count($beforeWorkers) === 2) {
               break;
            }
            usleep(50_000);
         }

         $reloaded = $initial !== null && count($beforeWorkers) === 2 && @posix_kill($pid2, SIGUSR2);
         $postWorkers = [];
         $postPlain = null;
         $postTls = null;
         $deadline = microtime(true) + 12.0;
         while ($reloaded && microtime(true) < $deadline) {
            $currentWorkers = $ReadWorkers($stateFile2);
            $allReplaced = count($currentWorkers) === 2
               && in_array($currentWorkers[0], $beforeWorkers, true) === false
               && in_array($currentWorkers[1], $beforeWorkers, true) === false;
            if ($allReplaced) {
               $a = $Probe($plain2, false, 0.5);
               $b = $Probe($tls2, true, 0.5);
               if (
                  $a !== null && in_array($a, $currentWorkers, true)
                  && $b !== null && in_array($b, $currentWorkers, true)
               ) {
                  $postWorkers = $currentWorkers;
                  $postPlain = $a;
                  $postTls = $b;
                  break;
               }
            }
            usleep(100_000);
         }

         // # 3) SIGKILL crash recovery on one live worker revives BOTH plain and TLS listeners on the NEW worker PID
         $victimPid = $postWorkers[0] ?? '';
         $killed = $victimPid !== '' && @posix_kill((int) $victimPid, SIGKILL);
         $recoveredWorkers = [];
         $revivedPid = '';
         $recPlain = null;
         $recTls = null;
         $deadline = microtime(true) + 10.0;
         while ($killed && microtime(true) < $deadline) {
            $currentWorkers = $ReadWorkers($stateFile2);
            if (
               count($currentWorkers) === 2
               && in_array($victimPid, $currentWorkers, true) === false
            ) {
               $newPids = array_values(array_diff($currentWorkers, $postWorkers));
               if (count($newPids) === 1) {
                  $revivedPid = $newPids[0];
                  $recoveredWorkers = $currentWorkers;
                  // Probe until BOTH plain and TLS are explicitly answered by $revivedPid (not the surviving sibling)
                  for ($attempt = 0; $attempt < 24 && ($recPlain !== $revivedPid || $recTls !== $revivedPid); $attempt++) {
                     if ($recPlain !== $revivedPid) {
                        $a = $Probe($plain2, false, 0.5);
                        if ($a === $revivedPid) {
                           $recPlain = $a;
                        }
                     }
                     if ($recTls !== $revivedPid) {
                        $b = $Probe($tls2, true, 0.5);
                        if ($b === $revivedPid) {
                           $recTls = $b;
                        }
                     }
                  }
                  if ($recPlain === $revivedPid && $recTls === $revivedPid) {
                     break;
                  }
               }
            }
            usleep(80_000);
         }

         $printed = $Stop($Proc2, $Pipes2, $pid2);
         $active = [];

         yield assert(
            assertion: count($beforeWorkers) === 2
               && count($postWorkers) === 2
               && $postPlain !== null && in_array($postPlain, $beforeWorkers, true) === false
               && $postTls !== null && in_array($postTls, $beforeWorkers, true) === false,
            description: "SIGUSR2 graceful reload replaces BOTH workers (verified via state JSON) and preserves plain and TLS listeners — {$printed}"
         );

         yield assert(
            assertion: $killed
               && count($recoveredWorkers) === 2
               && $revivedPid !== ''
               && in_array($victimPid, $recoveredWorkers, true) === false
               && $recPlain === $revivedPid
               && $recTls === $revivedPid,
            description: "SIGKILL worker crash recovery revives the worker and proves the revived worker itself serves both plain and TLS listeners — {$printed}"
         );

         // # 4) Live WS_Server_CLI multi-listener: plain ws:// + TLS wss:// under one worker pool
         $wsPlain = Ports::reserve();
         $wsTls = Ports::reserve();
         $wsEnv = (array) getenv();
         $wsEnv['WS_ML_STORAGE'] = $storage;
         $wsEnv['WS_ML_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $wsEnv['WS_ML_CERT'] = BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem';
         $wsEnv['WS_ML_KEY'] = BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem';
         $wsEnv['WS_ML_PLAIN'] = (string) $wsPlain;
         $wsEnv['WS_ML_TLS'] = (string) $wsTls;

         $WSProc = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $wsScriptPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $WSPipes,
            BOOTGLY_ROOT_BASE,
            $wsEnv
         );
         $wsPid = is_resource($WSProc) ? (int) proc_get_status($WSProc)['pid'] : 0;
         if (isSet($WSPipes[1]) && is_resource($WSPipes[1])) {
            stream_set_blocking($WSPipes[1], false);
         }
         if (isSet($WSPipes[2]) && is_resource($WSPipes[2])) {
            stream_set_blocking($WSPipes[2], false);
         }
         $active[] = [$WSProc, $WSPipes, $wsPid];

         $wsReply = null;
         $wssReply = null;
         $deadline = microtime(true) + 10.0;
         while (microtime(true) < $deadline) {
            $wsReply ??= $WSRoundTrip($wsPlain, false, 'hello-ws', 0.5);
            $wssReply ??= $WSRoundTrip($wsTls, true, 'hello-wss', 0.5);
            if ($wsReply !== null && $wssReply !== null) {
               break;
            }
            usleep(60_000);
         }

         $printed = $Stop($WSProc, $WSPipes, $wsPid);
         $active = [];

         yield assert(
            assertion: $wsReply === 'echo:hello-ws' && $wssReply === 'echo:hello-wss',
            description: 'Live WS_Server_CLI serves ws:// and wss:// simultaneously under one worker pool — '
               . json_encode(['ws' => $wsReply, 'wss' => $wssReply]) . "; {$printed}"
         );
      }
      finally {
         foreach ($active as [$P, $Pipes, $pid]) {
            $Stop($P, $Pipes, $pid);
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
   }
);
