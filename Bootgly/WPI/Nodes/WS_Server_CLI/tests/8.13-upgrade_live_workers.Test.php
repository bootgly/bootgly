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


/**
 * A route's WebSocket endpoint on a live two-worker HTTP node: the
 * cross-worker bus the node builds before the fork carries a room's
 * broadcasts between the sessions of different workers.
 *
 * - **Pre-fork endpoint** (built at the top level, captured by the route):
 *   sessions are opened until two of them answer `pid` with different
 *   worker PIDs (neither the master's); both join one room, and a broadcast
 *   from each one reaches the other — each one's first broadcast heard is
 *   the other's, never its own. No late-endpoint warning is logged.
 * - **A worker killed** (SIGKILL on the PID one session reported): the
 *   master logs the crash and reforks the slot; new sessions are opened
 *   until both the surviving worker and the replacement (a new PID) are
 *   covered, and the broadcast crosses both ways again — the replacement
 *   joined the slot's bus.
 * - **Late endpoint** (built inside the route closure, after the fork, on a
 *   server with no pre-fork endpoint): no bus exists, so a broadcast stays
 *   on its worker, and the `relay` warning is logged once per worker that
 *   upgraded — not once per upgrade — however many sessions each worker
 *   opened.
 *
 * Each server runs `php -r` in its own session (posix_setsid), Foreground,
 * on a reserved loopback port and a reserved storage directory, with its
 * output in a log file there; its whole group is killed at the end.
 */
return new Test(
   description: 'WS upgrade on a 2-worker HTTP node: broadcasts cross workers (also after a respawn); a late endpoint warns once per worker',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('UPGRADE_WORKERS_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as WSEvents;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session as WSSession;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! The room protocol: `pid`, `join`, `say:<text>` (broadcast `heard:<text>`)
$Handler = static function (WSSession $Session, Message $Message): null|string {
   $pid = getmypid();
   $payload = $Message->payload;
   if ($payload === 'pid') {
      return "pid:{$pid}";
   }
   if ($payload === 'join') {
      $Session->join('workers');

      return "joined:{$pid}";
   }
   if (str_starts_with($payload, 'say:')) {
      $text = substr($payload, 4);
      $count = $Session->broadcast('workers', "heard:{$text}");

      return "said:{$count}";
   }

   return null;
};

$late = getenv('UPGRADE_WORKERS_MODE') === 'late';
// ! Pre-fork: built once at the top level and captured by the route
$Early = null;
if ($late === false) {
   $Early = new Upgrade(anonymous: true);
   $Early->on(WSEvents::MessageReceived, $Handler);
}

$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('UPGRADE_WORKERS_PORT'),
   workers: 2,
));
$Server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Early, $Handler) {
   yield $Router->route('/ws', static function (Request $Request, Response $Response) use ($Early, $Handler) {
      // ? Late: built inside the route, after the fork
      $Endpoint = $Early;
      if ($Endpoint === null) {
         $Endpoint = new Upgrade(anonymous: true);
         $Endpoint->on(WSEvents::MessageReceived, $Handler);
      }

      return $Response->upgrade($Endpoint);
   });
   yield $Router->route('/*', static fn (Request $Request, Response $Response) => $Response->code(404)->send('not found'));
});
$Server->start();
PHP;

      // ! Storage of this case only
      $Storage = Temporaries::reserve('upgrade-live-workers');

      /** A masked client text frame (zero mask key: the payload as it is). */
      $Frame = static function (string $payload): string {
         $length = strlen($payload);
         $head = chr(0x81);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else {
            $head .= chr(0x80 | 126) . pack('n', $length);
         }

         return "{$head}\x00\x00\x00\x00{$payload}";
      };
      /**
       * The next text frame whose payload starts with `$prefix`, or null on a
       * Close, EOF or the deadline.
       *
       * @param resource $Client
       */
      $Await = static function ($Client, string &$buffer, string $prefix, float $seconds): null|string {
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (true) {
            // @@ Every whole frame buffered
            while (strlen($buffer) >= 2) {
               $opcode = ord($buffer[0]) & 0x0f;
               $length = ord($buffer[1]) & 0x7f;
               $at = 2;
               if ($length === 126) {
                  if (strlen($buffer) < 4) {
                     break;
                  }
                  $length = (int) unpack('n', substr($buffer, 2, 2))[1];
                  $at = 4;
               }
               else if ($length === 127) {
                  if (strlen($buffer) < 10) {
                     break;
                  }
                  $length = (int) unpack('J', substr($buffer, 2, 8))[1];
                  $at = 10;
               }
               if (strlen($buffer) < $at + $length) {
                  break;
               }
               $payload = substr($buffer, $at, $length);
               $buffer = (string) substr($buffer, $at + $length);
               if ($opcode === 0x8) {
                  return null;
               }
               if ($opcode === 0x1 && str_starts_with($payload, $prefix)) {
                  return $payload;
               }
            }
            if (hrtime(true) >= $deadline) {
               return null;
            }

            $Read = [$Client];
            $Write = null;
            $Except = null;
            if (@stream_select($Read, $Write, $Except, 0, 50_000) > 0) {
               $chunk = @fread($Client, 65_536);
               if ($chunk === false || ($chunk === '' && feof($Client))) {
                  return null;
               }
               $buffer .= $chunk;
            }
         }
      };
      /**
       * A handshaken session on `/ws` and the worker PID it reports, or null.
       *
       * @return null|array{Socket: resource, buffer: string, pid: int}
       */
      $Open = static function (int $port) use ($Frame, $Await): null|array {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1.0);
         if ($Client === false) {
            return null;
         }
         stream_set_timeout($Client, 2);
         fwrite($Client, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n");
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

            return null;
         }
         stream_set_blocking($Client, false);

         $buffer = '';
         fwrite($Client, $Frame('pid'));
         $answer = $Await($Client, $buffer, 'pid:', 2.0);
         if ($answer === null) {
            fclose($Client);

            return null;
         }

         return ['Socket' => $Client, 'buffer' => $buffer, 'pid' => (int) substr($answer, 4)];
      };
      /**
       * Open sessions until each wanted condition holds, keeping one per
       * worker PID (the rest are closed). `$Wanted` decides on the PIDs seen.
       *
       * @param Closure(array<int,int>): bool $Wanted Seen PID => sessions opened there.
       *
       * @return array{0: array<int,array{Socket: resource, buffer: string, pid: int}>, 1: array<int,int>}
       */
      $Cover = static function (int $port, Closure $Wanted, int $cap, int $excluded = 0) use ($Open): array {
         $Sessions = [];
         $Seen = [];
         $deadline = hrtime(true) + 10_000_000_000;
         for ($attempt = 0; $attempt < $cap && hrtime(true) < $deadline; $attempt++) {
            if ($Wanted($Seen)) {
               break;
            }
            $Opened = $Open($port);
            if ($Opened === null) {
               usleep(50_000);
               continue;
            }
            $pid = $Opened['pid'];
            $Seen[$pid] = ($Seen[$pid] ?? 0) + 1;
            if ($pid === $excluded || isSet($Sessions[$pid])) {
               fclose($Opened['Socket']);
               continue;
            }
            $Sessions[$pid] = $Opened;
         }

         return [$Sessions, $Seen];
      };
      /**
       * Both sessions join the room; then each one broadcasts in turn.
       *
       * @param array{Socket: resource, buffer: string, pid: int} $One
       * @param array{Socket: resource, buffer: string, pid: int} $Other
       *
       * @return array{0: bool, 1: null|string, 2: null|string}
       *         [both joined, what Other first heard, what One first heard]
       */
      $Cross = static function (array &$One, array &$Other, string $tag) use ($Frame, $Await): array {
         fwrite($One['Socket'], $Frame('join'));
         fwrite($Other['Socket'], $Frame('join'));
         $joined = $Await($One['Socket'], $One['buffer'], 'joined:', 2.0) === "joined:{$One['pid']}"
            && $Await($Other['Socket'], $Other['buffer'], 'joined:', 2.0) === "joined:{$Other['pid']}";

         // @ One → Other
         fwrite($One['Socket'], $Frame("say:{$tag}-one"));
         $Await($One['Socket'], $One['buffer'], 'said:', 2.0);
         $toOther = $Await($Other['Socket'], $Other['buffer'], 'heard:', 2.0);

         // @ Other → One (One's first heard: never its own broadcast)
         fwrite($Other['Socket'], $Frame("say:{$tag}-other"));
         $Await($Other['Socket'], $Other['buffer'], 'said:', 2.0);
         $toOne = $Await($One['Socket'], $One['buffer'], 'heard:', 2.0);

         return [$joined, $toOther, $toOne];
      };
      /**
       * Boot one server, run `$Drive` against it, kill its group.
       *
       * @return array{0: array<string,mixed>, 1: string, 2: bool}
       *         [observed, server log, group clean]
       */
      $Run = static function (string $mode, Closure $Drive) use ($Script, $Storage): array {
         // @ Reserve a free loopback port
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }

         $log = "{$Storage}/{$mode}.log";
         $Environment = (array) getenv();
         $Environment['UPGRADE_WORKERS_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $Environment['UPGRADE_WORKERS_PORT'] = (string) $port;
         $Environment['UPGRADE_WORKERS_MODE'] = $mode;
         $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

         $master = 0;
         $Pipes = [];
         $Process = null;
         $Observed = [];
         $clean = false;
         try {
            $Process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
               $Pipes,
               BOOTGLY_ROOT_BASE,
               $Environment,
            );
            $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

            // @ Wait until it accepts
            $up = false;
            $deadline = hrtime(true) + 8_000_000_000;
            while ($master > 0 && $up === false && hrtime(true) < $deadline) {
               usleep(50_000);
               $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
               if ($Probe !== false) {
                  fclose($Probe);
                  $up = true;
               }
            }
            $Observed = $Drive($port, $master, $up, $log);
            $Observed['master alive'] = is_resource($Process) && proc_get_status($Process)['running'];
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
            $clean = $master > 0 && posix_kill(-$master, 0) === false;
         }

         return [$Observed, (string) @file_get_contents($log), $clean];
      };
      $Close = static function (array $Sessions): void {
         foreach ($Sessions as $Opened) {
            @fclose($Opened['Socket']);
         }
      };

      try {
         // @ Pre-fork endpoint: cross-worker broadcast, then a respawn
         [$Observed, $output, $clean] = $Run('early', static function (int $port, int $master, bool $up, string $log) use ($Cover, $Cross, $Close): array {
            $Observed = ['server up' => $up];

            // # Two sessions on different workers
            $Two = static fn (array $Seen): bool => count($Seen) >= 2;
            [$Sessions, $Seen] = $Cover($port, $Two, 40);
            $PIDs = array_keys($Sessions);
            $Observed['two sessions on different workers'] = count($PIDs) === 2
               && in_array($master, $PIDs, true) === false
               && in_array(0, $PIDs, true) === false;
            $toOther = null;
            $toOne = null;
            $joined = false;
            if (count($PIDs) === 2) {
               [$joined, $toOther, $toOne] = $Cross($Sessions[$PIDs[0]], $Sessions[$PIDs[1]], 'first');
            }
            $Observed['both joined the room'] = $joined;
            $Observed['a broadcast crosses to the other worker'] = $toOther === 'heard:first-one';
            $Observed['and back, never heard by its sender'] = $toOne === 'heard:first-other';

            // # SIGKILL the first session's worker; the master reforks the slot
            $killed = $PIDs[0] ?? 0;
            $survivor = $PIDs[1] ?? 0;
            $Close($Sessions);
            $gone = false;
            if ($killed > 0 && $killed !== $master) {
               posix_kill($killed, SIGKILL);
               $deadline = hrtime(true) + 3_000_000_000;
               while ($gone === false && hrtime(true) < $deadline) {
                  usleep(20_000);
                  $gone = str_contains((string) @file_get_contents($log), "(PID: {$killed}) crashed, reforking");
               }
            }
            $Observed['the master logged the crash and reforked'] = $gone;

            // # New sessions on the survivor and on the replacement
            $Both = static fn (array $Seen): bool => isSet($Seen[$survivor])
               && count(array_diff(array_keys($Seen), [$survivor, $killed])) >= 1;
            [$Sessions, $Seen] = $Cover($port, $Both, 40, $killed);
            $Replacements = array_values(array_diff(array_keys($Sessions), [$survivor, $killed]));
            $replacement = $Replacements[0] ?? 0;
            $Observed['no session reached the killed worker'] = isSet($Seen[$killed]) === false;
            $Observed['sessions on the survivor and the replacement'] = $replacement > 0
               && $replacement !== $master
               && isSet($Sessions[$survivor]);
            $toOther = null;
            $toOne = null;
            $joined = false;
            if ($replacement > 0 && isSet($Sessions[$survivor])) {
               [$joined, $toOther, $toOne] = $Cross($Sessions[$replacement], $Sessions[$survivor], 'again');
            }
            $Close($Sessions);
            $Observed['after the respawn: both joined the room'] = $joined;
            $Observed['after the respawn: replacement to survivor'] = $toOther === 'heard:again-one';
            $Observed['after the respawn: survivor to replacement'] = $toOne === 'heard:again-other';

            return $Observed;
         });
         $Observed['no late-endpoint warning'] = str_contains($output, 'joined no cross-worker bus') === false;
         $Observed['group clean'] = $clean;

         yield new Assertion(description: 'a pre-fork endpoint: a room broadcast crosses workers both ways, and again after a worker is killed and reforked')
            ->expect($Observed, Op::Identical, [
               'server up' => true,
               'two sessions on different workers' => true,
               'both joined the room' => true,
               'a broadcast crosses to the other worker' => true,
               'and back, never heard by its sender' => true,
               'the master logged the crash and reforked' => true,
               'no session reached the killed worker' => true,
               'sessions on the survivor and the replacement' => true,
               'after the respawn: both joined the room' => true,
               'after the respawn: replacement to survivor' => true,
               'after the respawn: survivor to replacement' => true,
               'master alive' => true,
               'no late-endpoint warning' => true,
               'group clean' => true,
            ])
            ->assert();

         // @ Late endpoint: built in the route closure, after the fork
         $Upgrades = 0;
         $Workers = 0;
         [$Observed, $output, $clean] = $Run('late', static function (int $port, int $master, bool $up, string $log) use ($Cover, $Cross, $Close, $Frame, $Await, &$Upgrades, &$Workers): array {
            $Observed = ['server up' => $up];

            // # Both workers, one of them upgrading more than once
            $Enough = static fn (array $Seen): bool => count($Seen) >= 2 && array_sum($Seen) >= 4;
            [$Sessions, $Seen] = $Cover($port, $Enough, 40);
            $Upgrades = array_sum($Seen);
            $Workers = count($Seen);
            $PIDs = array_keys($Sessions);
            $Observed['both workers upgraded, one more than once'] = $Workers === 2 && $Upgrades >= 4
               && in_array($master, $PIDs, true) === false;
            $toOther = 'unset';
            $joined = false;
            $alive = false;
            if (count($PIDs) === 2) {
               [$joined, $toOther] = $Cross($Sessions[$PIDs[0]], $Sessions[$PIDs[1]], 'late');

               // ! Nothing heard is no closed session: both still answer
               $alive = true;
               foreach ($PIDs as $pid) {
                  fwrite($Sessions[$pid]['Socket'], $Frame('pid'));
                  $alive = $alive
                     && $Await($Sessions[$pid]['Socket'], $Sessions[$pid]['buffer'], 'pid:', 2.0) === "pid:{$pid}";
               }
            }
            $Close($Sessions);
            $Observed['both joined the room'] = $joined;
            $Observed['a broadcast stays on its worker'] = $toOther === null;
            $Observed['both sessions still answer'] = $alive;

            return $Observed;
         });
         $warnings = substr_count($output, 'joined no cross-worker bus');
         $Observed['the relay warning is logged'] = $warnings > 0;
         $Observed['once per worker, not once per upgrade'] = $warnings === $Workers;
         $Observed['group clean'] = $clean;

         yield new Assertion(description: "a late endpoint: no bus, and the relay warning once per worker ({$Workers} workers, {$Upgrades} upgrades, {$warnings} warnings)")
            ->expect($Observed, Op::Identical, [
               'server up' => true,
               'both workers upgraded, one more than once' => true,
               'both joined the room' => true,
               'a broadcast stays on its worker' => true,
               'both sessions still answer' => true,
               'master alive' => true,
               'the relay warning is logged' => true,
               'once per worker, not once per upgrade' => true,
               'group clean' => true,
            ])
            ->assert();
      }
      finally {
         // ? Remove only inside this case's own reservation
         $real = realpath($Storage);
         $parent = realpath(dirname($Storage));
         if ($real !== false && $parent !== false && str_starts_with($real, "{$parent}/") && $real !== $parent) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST,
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
   }),
);
