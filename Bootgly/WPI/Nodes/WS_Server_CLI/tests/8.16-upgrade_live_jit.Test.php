<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


// ! Whether a child PHP can run with OPcache's tracing JIT on (the suites run with it off)
$jit = false;
if (function_exists('proc_open')) {
   $Probe = proc_open(
      [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-r',
         'echo json_encode(function_exists("opcache_get_status") && ((opcache_get_status(false)["jit"]["on"] ?? false) === true));'],
      [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
      $Pipes
   );
   if (is_resource($Probe)) {
      $jit = trim((string) stream_get_contents($Pipes[1])) === 'true';
      fclose($Pipes[1]);
      proc_close($Probe);
   }
}

/**
 * Both WebSocket nodes under PHP's tracing JIT: a Foreground server of one
 * worker — the HTTP node upgrading `/ws` through an anonymous echo endpoint,
 * then the dedicated `WS_Server_CLI` echo — started with OPcache's tracing JIT
 * on echoes 2,000 frames over 100 sequential connections (20 frames each)
 * without a worker crash.
 *
 * - The framer reads the session's frame limit (a property hook) into a local
 *   before the frame decode: passed straight as that call's argument, the
 *   hook's read crashed the worker under PHP 8.5's tracing JIT after about
 *   twenty frames, on both nodes. Whether it fires depends on the code's
 *   layout, so the shape is also pinned by tokens: no policy hook of the
 *   Session is read inside a call's argument list anywhere in the node.
 * - The child reports whether its JIT is on, so the live rows cannot pass
 *   without it; the case is skipped where OPcache cannot turn the JIT on.
 */
return new Test(
   description: 'Both WebSocket nodes echo 2,000 frames under the tracing JIT without a worker crash',
   skip: $jit === false
      || function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('WSU_JIT_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs as WSConfigs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as WSEvents;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! Report the JIT before serving
file_put_contents((string) getenv('WSU_JIT_FLAG'), json_encode((opcache_get_status(false)['jit']['on'] ?? false) === true));
$port = (int) getenv('WSU_JIT_PORT');

if (getenv('WSU_JIT_NODE') === 'http') {
   $Echo = new Upgrade(anonymous: true);
   $Echo->on(WSEvents::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload);

   $Server = new HTTP_Server_CLI(Modes::Foreground);
   $Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: 1))
      ->on(Events::RequestReceived, function (Request $Request, Response $Response, Router $Router) use ($Echo) {
         yield $Router->route('/ws', static fn (Request $Request, Response $Response) => $Response->upgrade($Echo));
      })
      ->start();
}
else {
   $Server = new WS_Server_CLI(Modes::Foreground);
   $Server->configure(new WSConfigs(host: '127.0.0.1', port: $port, workers: 1))
      ->on(WSEvents::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload)
      ->start();
}
PHP;

      /** A masked client text frame. */
      $Frame = static function (string $payload): string {
         $length = strlen($payload);
         $mask = "\x37\xfa\x21\x3d";
         $masked = $payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);

         return chr(0x81) . chr(0x80 | $length) . "{$mask}{$masked}";
      };
      /**
       * Upgrade a fresh connection and echo `$frames` frames, one at a time.
       *
       * @return int The frames echoed back intact (`-1`: no 101).
       */
      $Session = static function (int $port, int $frames) use ($Frame): int {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return -1;
         }
         stream_set_timeout($Client, 2);
         fwrite($Client, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               break;
            }
            $head .= $byte;
         }
         if (str_starts_with($head, 'HTTP/1.1 101') === false) {
            fclose($Client);

            return -1;
         }
         $echoed = 0;
         // @@ One frame out, its echo back
         for ($index = 0; $index < $frames; $index++) {
            $payload = "frame {$index}";
            fwrite($Client, $Frame($payload));
            $reply = '';
            $want = 2 + strlen($payload);
            while (strlen($reply) < $want) {
               $chunk = @fread($Client, $want - strlen($reply));
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $reply .= $chunk;
            }
            if ($reply !== chr(0x81) . chr(strlen($payload)) . $payload) {
               break;
            }
            $echoed++;
         }
         fclose($Client);

         return $echoed;
      };

      $Results = [];
      foreach (['http', 'ws'] as $node) {
         $Observed = ['jit on' => null, 'frames echoed' => 0, 'no crash logged' => false, 'group clean' => false];

         // @@ Retry up to 3 ephemeral ports on TOCTOU port-bind races under parallel CI suites
         for ($attempt = 0; $attempt < 3; $attempt++) {
            // @ Reserve a free loopback port.
            $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            if (is_resource($Reservation)) {
               fclose($Reservation);
            }
            $Storage = Temporaries::reserve("upgrade-live-jit-{$node}-{$attempt}");
            $log = "{$Storage}/server.log";
            $flag = "{$Storage}/jit.json";

            $Environment = (array) getenv();
            $Environment['WSU_JIT_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
            $Environment['WSU_JIT_PORT'] = (string) $port;
            $Environment['WSU_JIT_NODE'] = $node;
            $Environment['WSU_JIT_FLAG'] = $flag;
            $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

            $Observed = ['jit on' => null, 'frames echoed' => 0, 'no crash logged' => false, 'group clean' => false];
            $master = 0;
            $Process = null;
            $Pipes = [];
            $portRace = false;
            try {
               // ! Production assertions: the suites' `zend.assertions=1` with the JIT is a separate PHP crash
               $Process = proc_open(
                  [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=tracing', '-d', 'zend.assertions=-1', '-r', $Script],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
                  $Pipes,
                  BOOTGLY_ROOT_BASE,
                  $Environment,
               );
               $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

               // @ Wait until our child wrote its JIT flag and responds to a real upgrade handshake
               $deadline = hrtime(true) + 10_000_000_000;
               $firstEchoed = -1;
               while ($master > 0 && hrtime(true) < $deadline) {
                  if (is_resource($Process) && proc_get_status($Process)['running'] === false) {
                     $portRace = true;
                     break;
                  }
                  if (is_file($flag) === false) {
                     usleep(50_000);
                     continue;
                  }
                  $firstEchoed = $Session($port, 20);
                  if ($firstEchoed === 20) {
                     break;
                  }
                  if ($firstEchoed >= 0) {
                     // ! Upgraded (HTTP 101) and broke before 20 frames: real server fault, do not retry
                     break;
                  }
                  usleep(50_000);
               }

               if ($firstEchoed === 20) {
                  $Observed['frames echoed'] += 20;
                  // @@ Remaining 99 sessions, one after the other, 20 frames each
                  for ($round = 1; $round < 100; $round++) {
                     $echoed = $Session($port, 20);
                     if ($echoed !== 20) {
                        break;
                     }
                     $Observed['frames echoed'] += $echoed;
                  }
               }
               else if ($firstEchoed > 0) {
                  $Observed['frames echoed'] += $firstEchoed;
               }
               else if ($portRace === false && is_resource($Process) && proc_get_status($Process)['running'] === false) {
                  $portRace = true;
               }
               $Observed['jit on'] = json_decode((string) @file_get_contents($flag));
            }
            finally {
               // ! The whole session group; never PID 0/-1 (this runner's group)
               if ($master > 0) {
                  posix_kill(-$master, SIGKILL);
               }
               if (is_resource($Process)) {
                  proc_close($Process);
               }
               $cleanup = hrtime(true) + 2_000_000_000;
               while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
                  usleep(10_000);
               }
               $Observed['group clean'] = $master > 0 && posix_kill(-$master, 0) === false;
               $output = (string) @file_get_contents($log);
               $Observed['no crash logged'] = $output !== '' && str_contains($output, 'crashed') === false;

               // ! Remove only inside the reserved storage, which sits under its root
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

            if (
               $portRace === false
               || $Observed['no crash logged'] === false
               || $Observed['frames echoed'] > 0
            ) {
               break;
            }
         }
         $Results[$node] = $Observed;
      }

      // @ The shape, pinned by tokens: no policy hook of the Session is read
      //   inside a call's argument list anywhere in the WebSocket node (the
      //   live rows above depend on the code layout to crash; this does not)
      $Hooks = ['heartbeat', 'timeout', 'frameLimit', 'messageLimit', 'wallTime', 'Connected', 'Disconnected'];
      $Sites = [];
      $Files = glob(BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/WS_Server_CLI{.php,/*.php,/*/*.php}', GLOB_BRACE);
      foreach ($Files === false ? [] : $Files as $file) {
         $Stack = [];
         $previous = null;
         foreach (token_get_all((string) file_get_contents($file)) as $Token) {
            if (is_array($Token) && in_array($Token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
               continue;
            }
            if ($Token === '(') {
               // ! A call's parenthesis follows a name, a variable or a closing parenthesis
               $Stack[] = (is_array($previous) && in_array($previous[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_VARIABLE, T_STATIC], true))
                  || $previous === ')' ? 'call' : 'group';
            }
            else if ($Token === '{' || (is_array($Token) && in_array($Token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
               $Stack[] = 'brace';
            }
            else if ($Token === ')' || $Token === '}') {
               array_pop($Stack);
            }
            else if (
               is_array($Token) && $Token[0] === T_STRING && in_array($Token[1], $Hooks, true)
               && is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            ) {
               // @@ The innermost enclosing call, up to the nearest block
               for ($at = count($Stack) - 1; $at >= 0 && $Stack[$at] !== 'brace'; $at--) {
                  if ($Stack[$at] === 'call') {
                     $Sites[] = basename($file) . ":{$Token[2]}";
                     break;
                  }
               }
            }
            $previous = $Token;
         }
      }
      yield new Assertion(description: 'no Session policy hook is read inside a call\'s argument list in the WebSocket node (the shape that crashed the tracing JIT)')
         ->expect([count($Files === false ? [] : $Files) > 10, $Sites], Op::Identical, [true, []])
         ->assert();

      $Expected = ['jit on' => true, 'frames echoed' => 2000, 'no crash logged' => true, 'group clean' => true];
      yield new Assertion(description: 'the HTTP node upgrading /ws echoes 2,000 frames under the tracing JIT, no worker crash')
         ->expect($Results['http'], Op::Identical, $Expected)
         ->assert();
      yield new Assertion(description: 'the dedicated WS_Server_CLI echoes 2,000 frames under the tracing JIT, no worker crash')
         ->expect($Results['ws'], Op::Identical, $Expected)
         ->assert();
   })
);
