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
use const LOCK_EX;
use const LOCK_NB;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_BINARY;
use const SIGKILL;
use const SIGUSR2;
use const STR_PAD_LEFT;
use const STREAM_CLIENT_CONNECT;
use function array_column;
use function array_is_list;
use function array_map;
use function basename;
use function chmod;
use function count;
use function dechex;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function glob;
use function hrtime;
use function is_array;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function posix_getuid;
use function posix_kill;
use function posix_setsid;
use function preg_split;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function rename;
use function rtrim;
use function sort;
use function str_ends_with;
use function str_pad;
use function str_starts_with;
use function stream_context_create;
use function stream_get_contents;
use function stream_select;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function strpos;
use function strrpos;
use function strtoupper;
use function substr;
use function substr_count;
use function touch;
use function trim;
use function usleep;
use Generator;
use RuntimeException;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


// ! Embedded fixture: a real server, run as this file, so a reload re-executes
//   it — and reads again the configuration the spec wrote meanwhile
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--reload-listeners-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $path = (string) ($_SERVER['argv'][3] ?? '');
   // ?
   if (realpath("{$root}/autoboot.php") === false || is_file($path) === false) {
      exit(2);
   }
   // ! A reload re-executes this file in the same session: setsid() then fails, harmlessly
   @posix_setsid();

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";

   /** @var array{generation:string,mode:string,workers:int,user:null|string,gate:null|int,certificate:string,listeners:array<int,array{0:string,1:int,2:string}>} $configuration */
   $configuration = json_decode((string) file_get_contents($path), true);
   $certificate = $configuration['certificate'];
   // ! No certificate authority answers there: the server keeps its own certificate
   $AutoTLS = $configuration['gate'] === null ? null : new HTTP_Server_CLI\AutoTLS(
      domains: ['reload.example.com'],
      email: 'admin@example.com',
      directory: 'https://127.0.0.1:1/directory',
      path: (string) getenv('BOOTGLY_STORAGE_DIR') . 'tls/',
      port: $configuration['gate'],
      verify: false,
      allowPrivate: true
   );
   $listeners = array_map(
      static fn (array $listener): array => [
         'host' => $listener[0],
         'port' => $listener[1],
         'secure' => $listener[2] === 'https' ? ['local_cert' => $certificate, 'local_pk' => $certificate] : null,
         'AutoTLS' => $listener[2] === 'auto' ? $AutoTLS : null
      ],
      $configuration['listeners']
   );
   $primary = $listeners[0];
   unset($listeners[0]);

   $Server = new HTTP_Server_CLI($configuration['mode'] === 'Daemon' ? Modes::Daemon : Modes::Foreground);
   $Server->configure(new HTTP_Server_CLI\Configs(...$primary, ...[
      'workers' => $configuration['workers'],
      'user' => $configuration['user'],
      'metrics' => '/metrics',
      'Listeners' => array_map(
         static fn (array $listener): HTTP_Server_CLI\Configs\Listener => new HTTP_Server_CLI\Configs\Listener(...$listener),
         [...$listeners]
      )
   ]));
   $Server->on(
      HTTP_Server_CLI\Events::RequestReceived,
      static fn (Request $Request, Response $Response): Response => $Response(body: $configuration['generation'])
   );
   $Server->start();
   exit(0);
}


/**
 * A reload reads the configuration again, and its listeners may have changed. The fresh image
 * used to refuse the handoff on any difference: the old workers were gone by then, so the
 * refusal ended the server.
 *
 * One real server is reloaded with one configuration after another. After each reload the master is
 * the same process, and every address answers as it is configured, in cleartext or over TLS, with the
 * new generation. One that another process holds is left out. A primary one that cannot be claimed
 * leaves the server on its former address: with the options of the listener that names it now, or, if
 * none does, with those it had. Only when that would answer in cleartext for an address configured
 * with TLS does the server end.
 */
return new Test(
   description: 'It should take the listeners a reload adds, removes, moves or cannot bind, without ending the server or exposing an address',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || function_exists('pcntl_exec') === false
      || function_exists('socket_sendmsg') === false
      || is_file('/proc/net/tcp') === false,
   test: new Assertions(Case: function (): Generator {
      $Storage = Temporaries::reserve('reload-listeners');
      $path = "{$Storage}/configuration.json";
      $log = "{$Storage}/server.log";
      $certificate = "{$Storage}/server.pem";

      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      $X509 = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($X509, $public);
      openssl_pkey_export($Key, $private);
      file_put_contents($certificate, "{$public}{$private}");

      // ! Four free ports, reserved together so they differ
      $Reserved = [];
      $ports = [];
      for ($index = 0; $index < 4; $index++) {
         $Socket = stream_socket_server('tcp://127.0.0.1:0');
         if ($Socket === false) {
            throw new RuntimeException('Could not reserve a loopback port.');
         }
         $name = (string) stream_socket_get_name($Socket, false);
         $ports[] = (int) substr($name, (int) strrpos($name, ':') + 1);
         $Reserved[] = $Socket;
      }
      [$A, $B, $C, $Taken] = $ports;
      // ! The last one stays taken: it is bound with no SO_REUSEPORT
      foreach ([0, 1, 2] as $index) {
         fclose($Reserved[$index]);
      }

      /** @param array<string,mixed> $step */
      $Write = static function (string $generation, array $step) use ($path, $certificate): void {
         file_put_contents("{$path}.new", (string) json_encode([
            'generation' => $generation,
            'mode' => $step['mode'] ?? 'Foreground',
            'workers' => $step['workers'] ?? 2,
            'user' => $step['user'] ?? null,
            'gate' => $step['gate'] ?? null,
            'certificate' => $certificate,
            'listeners' => array_map(
               static fn (int|array $listener): array => (array) $listener + ['127.0.0.1', 0, 'http'],
               array_map(static fn (int|array $listener): array => is_array($listener) ? $listener : ['127.0.0.1', $listener], $step['listeners'])
            )
         ]));
         rename("{$path}.new", $path);
      };
      /** What answers on an address: `http` (asked first) or `https` and a generation, `refused` or `silent`. */
      $Ask = static function (string $address): string {
         $Context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
         foreach (['http' => 'tcp', 'https' => 'ssl'] as $scheme => $transport) {
            $Client = @stream_socket_client("{$transport}://{$address}", $code, $message, 1.0, STREAM_CLIENT_CONNECT, $Context);
            if ($Client === false) {
               // ? Nothing listens: the other scheme would find the same
               if ($transport === 'tcp') {
                  return 'refused';
               }
               continue;
            }
            stream_set_timeout($Client, 0, 300_000);
            @fwrite($Client, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $wire = (string) @stream_get_contents($Client);
            fclose($Client);
            if (str_starts_with($wire, 'HTTP/1.1 200')) {
               return $scheme . ' ' . substr($wire, (int) strpos($wire, "\r\n\r\n") + 4);
            }
         }

         return 'silent';
      };
      /** The listening sockets of a port, as the kernel numbers them. */
      $Inodes = static function (int $port): array {
         $suffix = ':' . str_pad(strtoupper(dechex($port)), 4, '0', STR_PAD_LEFT);
         $inodes = [];
         foreach (file('/proc/net/tcp') ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (str_ends_with($fields[1] ?? '', $suffix) && ($fields[3] ?? '') === '0A') {
               $inodes[] = $fields[9] ?? '';
            }
         }
         sort($inodes);

         return $inodes;
      };
      /** How many of 120 requests, 8 at a time, are answered within 2 s. */
      $Load = static function (int $port): int {
         $Clients = [];
         $sent = $answered = 0;
         $deadline = hrtime(true) + 10_000_000_000;
         $opened = [];
         while (($sent < 120 || $Clients !== []) && hrtime(true) < $deadline) {
            while (count($Clients) < 8 && $sent < 120) {
               $sent++;
               $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1.0);
               if ($Client === false) {
                  continue;
               }
               fwrite($Client, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
               $Clients[(int) $Client] = $Client;
               $opened[(int) $Client] = hrtime(true);
            }
            if ($Clients === []) {
               continue;
            }
            $Read = $Clients;
            $Write = $Except = null;
            stream_select($Read, $Write, $Except, 0, 50_000);
            foreach ($Read as $Client) {
               $answered += str_starts_with((string) fread($Client, 4096), 'HTTP/1.1 200') ? 1 : 0;
               unset($Clients[(int) $Client]);
               fclose($Client);
            }
            foreach ($Clients as $ID => $Client) {
               if (hrtime(true) - $opened[$ID] > 2_000_000_000) {
                  unset($Clients[$ID]);
                  fclose($Client);
               }
            }
         }

         // :
         return $answered;
      };

      $Environment = (array) getenv();
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";
      $Launch = static fn () => proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', __FILE__, '--reload-listeners-probe', BOOTGLY_ROOT_BASE, $path],
         [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment,
      );

      // ! What each address answers after each reload: A, B, C, and A on another
      //   loopback address, which only a wildcard serves. `instance`: the port
      //   whose state names the master. `ports`: what that state lists
      $any = '0.0.0.0';
      $local = '127.0.0.1';
      $steps = [
         'added' => [
            'workers' => 4, 'listeners' => [$A, $C, $B],
            'answers' => ['http', 'http', 'http', ''], 'instance' => $A, 'ports' => [$A, $C, $B]
         ],
         'removed' => ['listeners' => [$A, $C], 'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]],
         'taken' => ['listeners' => [$A, $Taken, $C], 'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]],
         'twice' => [
            'listeners' => [$A, $C, ['127.1', $C]],
            'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]
         ],
         'kept' => ['stale' => $Taken, 'listeners' => [$Taken, $C], 'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]],
         'locked' => ['lock' => $B, 'listeners' => [$B, $C], 'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]],
         'alias' => ['listeners' => [['127.1', $C], $C], 'answers' => ['http', '', 'http', ''], 'instance' => $A, 'ports' => [$A, $C]],
         'occupied' => ['occupy' => true, 'listeners' => [[$any, $A]], 'answers' => ['http', '', '', null], 'instance' => $A, 'ports' => [$A]],
         'widened' => ['listeners' => [[$any, $A]], 'answers' => ['http', '', '', 'http'], 'instance' => $A, 'ports' => [$A]],
         'narrowed' => ['listeners' => [$A], 'answers' => ['http', '', '', ''], 'instance' => $A, 'ports' => [$A]],
         'moved' => ['listeners' => [$B, $A], 'answers' => ['http', 'http', '', ''], 'instance' => $B, 'ports' => [$B, $A]],
         'mode' => ['mode' => 'Daemon', 'listeners' => [$B, $A], 'answers' => ['http', 'http', '', ''], 'instance' => $B, 'ports' => [$B, $A]],
         // # TLS: B secured, and A that is not
         'secured' => ['listeners' => [[$local, $B, 'https'], $A], 'answers' => ['http', 'https', '', ''], 'instance' => $B, 'ports' => [$B, $A]],
         'swapped' => [
            'lock' => $A, 'listeners' => [$A, [$local, $B, 'https']],
            'answers' => ['http', 'https', '', ''], 'instance' => $B, 'ports' => [$B, $A]
         ],
         'named' => ['listeners' => [$Taken, [$local, $B, 'https']], 'answers' => ['', 'https', '', ''], 'instance' => $B, 'ports' => [$B]],
         'unnamed' => ['listeners' => [$Taken, $C], 'answers' => ['', 'https', 'http', ''], 'instance' => $B, 'ports' => [$B, $C]],
         'again' => ['listeners' => [$Taken, $C], 'answers' => ['', 'https', 'http', ''], 'instance' => $B, 'ports' => [$B, $C]],
         'changed' => ['listeners' => [$Taken, $B], 'answers' => ['', 'http', '', ''], 'instance' => $B, 'ports' => [$B]],
         // # Auto-TLS on A, its validation port on C, and then C the primary one
         'automatic' => ['gate' => $C, 'listeners' => [[$local, $A, 'auto']], 'answers' => ['https', '', 'gate', ''], 'instance' => $A, 'ports' => [$A]],
         'wider' => ['gate' => $C, 'listeners' => [[$any, $A, 'auto']], 'answers' => ['https', '', 'gate', 'https'], 'instance' => $A, 'ports' => [$A]],
         'left' => ['listeners' => [$C], 'answers' => ['', '', 'http', ''], 'instance' => $C, 'ports' => [$C]],
      ];
      // ? Root takes the identity configured, and says nothing
      if (posix_getuid() !== 0) {
         $steps['user'] = ['user' => 'nobody', 'listeners' => [$C], 'answers' => ['', '', 'http', ''], 'instance' => $C, 'ports' => [$C]];
         $steps['user again'] = $steps['user'];
      }

      $Write('first', ['workers' => 1, 'listeners' => [$A, $B]]);
      $Process = $Launch();
      $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
      $addresses = ["127.0.0.1:{$A}", "127.0.0.1:{$B}", "127.0.0.1:{$C}", "127.0.0.2:{$A}"];
      /** Wait, 15 s at most, for a generation on one of the addresses, or for the end of the server. */
      $Await = static function (string $generation) use ($Ask, $Process, $addresses): bool {
         $until = hrtime(true) + 15_000_000_000;
         do {
            foreach ($addresses as $address) {
               if (str_ends_with($Ask($address), " {$generation}")) {
                  return true;
               }
            }
            usleep(10_000);
         } while (hrtime(true) < $until && proc_get_status($Process)['running']);

         // :
         return false;
      };
      $Read = static fn (int $port): mixed
         => json_decode((string) @file_get_contents("{$Storage}/pids/HTTP_Server_CLI.{$port}.json"), true);

      $Observed = [];
      $Expected = [];
      $kept = $untouched = $loaded = $census = $unlocked = $ended = $status = $gate = null;
      try {
         $up = $master > 0 && $Await('first');
         $before = [$Inodes($A), $Inodes($B)];
         foreach ($up ? $steps : [] as $generation => $step) {
            // ! Another instance on that port
            $Lock = isset($step['lock']) ? fopen("{$Storage}/pids/HTTP_Server_CLI.{$step['lock']}.lock", 'c+b') : false;
            if ($Lock !== false) {
               chmod("{$Storage}/pids/HTTP_Server_CLI.{$step['lock']}.lock", 0600);
               flock($Lock, LOCK_EX | LOCK_NB);
            }
            // ! What a stopped instance leaves: the lock is taken before the bind, and has to be given back
            if (isset($step['stale'])) {
               touch("{$Storage}/pids/HTTP_Server_CLI.{$step['stale']}.lock");
               chmod("{$Storage}/pids/HTTP_Server_CLI.{$step['stale']}.lock", 0600);
            }
            // ! Another process on that port, on an address the server has none on
            $Other = isset($step['occupy']) ? stream_socket_server("tcp://127.0.0.2:{$A}") : false;

            $served = $Inodes($A);
            $Write($generation, $step);
            posix_kill($master, SIGUSR2);
            $Await($generation);
            // ! A worker may answer before the master has written the state
            $until = hrtime(true) + 15_000_000_000;
            do {
               $state = $Read($step['instance']);
               $listed = is_array($state) ? ($state['listeners'] ?? [['port' => $state['port'] ?? 0]]) : [];
               $written = array_is_list($listed) && array_column($listed, 'port') === $step['ports'];
               $written || usleep(10_000);
            } while ($written === false && hrtime(true) < $until && proc_get_status($Process)['running']);
            $answers = array_map(
               static fn (string $address, null|string $answer): null|string
                  => $answer === null || $answer === 'gate' ? $answer : $Ask($address),
               $addresses,
               $step['answers']
            );
            // ? The validation gate: any answer of its own
            if ($step['answers'][2] === 'gate') {
               $Gate = @stream_socket_client(
                  ($generation === 'wider' ? '127.0.0.2' : '127.0.0.1') . ":{$C}", $code, $message, 1.0
               );
               $answers[2] = 'closed';
               if ($Gate !== false) {
                  stream_set_timeout($Gate, 1);
                  fwrite($Gate, "GET /.well-known/acme-challenge/none HTTP/1.1\r\nHost: reload.example.com\r\n\r\n");
                  $answers[2] = str_starts_with((string) fread($Gate, 4096), 'HTTP/1.') ? 'gate' : 'silent';
                  fclose($Gate);
               }
            }
            $Observed[$generation] = [
               'alive' => (bool) proc_get_status($Process)['running'],
               'answers' => $answers,
               'master' => $state['master'] ?? null,
               'ports' => array_is_list($listed) ? array_column($listed, 'port') : 'not a list'
            ];
            $Expected[$generation] = [
               'alive' => true,
               'answers' => array_map(static fn (null|string $answer): null|string => match ($answer) {
                  '' => 'refused',
                  'http', 'https' => "{$answer} {$generation}",
                  default => $answer
               }, $step['answers']),
               'master' => $master,
               'ports' => $step['ports']
            ];

            if ($generation === 'added') {
               $kept = [$Inodes($A), $Inodes($B)] === $before && count($before[0]) === 1;
               $loaded = [$Load($A), $Load($C), $Load($A), $Load($C)];
            }
            if ($generation === 'occupied') {
               $untouched = $Inodes($A) === $served;
            }
            if ($generation === 'moved') {
               $census = array_map(basename(...), glob("{$Storage}/observability/*") ?: []);
               $former = fopen("{$Storage}/pids/HTTP_Server_CLI.{$A}.lock", 'c+b');
               $unlocked = [
                  $former !== false && flock($former, LOCK_EX | LOCK_NB),
                  file_get_contents("{$Storage}/pids/HTTP_Server_CLI.{$A}.json")
               ];
               $former === false || fclose($former);
            }
            foreach ([$Lock, $Other] as $Held) {
               $Held === false || fclose($Held);
            }
            // ? Gone: the next reloads have nothing to ask
            if ($Observed[$generation]['alive'] === false) {
               break;
            }
         }

         // # The former address would answer in cleartext for one that is configured with TLS
         if ($up && proc_get_status($Process)['running']) {
            $Other = stream_socket_server("tcp://127.0.0.2:{$C}");
            $Write('exposed', ['listeners' => [[$any, $C, 'https']]]);
            posix_kill($master, SIGUSR2);
            $until = hrtime(true) + 15_000_000_000;
            do {
               usleep(20_000);
               $status = proc_get_status($Process);
            } while ($status['running'] && hrtime(true) < $until);
            $ended = [
               $status['running'], $status['exitcode'],
               $Ask("127.0.0.1:{$C}"),
               file_get_contents("{$Storage}/pids/HTTP_Server_CLI.{$C}.json")
            ];
            $Other === false || fclose($Other);
         }
      }
      finally {
         // ! The whole session group; never PID 0/-1 (this runner's group).
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         fclose($Reserved[3]);
      }
      $said = is_file($log) ? (string) file_get_contents($log) : '';

      yield new Assertion(description: 'The server starts on its first two listeners', fallback: "It did not: {$said}")
         ->expect($up)
         ->to->be(true)
         ->assert();

      foreach ($steps as $generation => $step) {
         $seen = json_encode($Observed[$generation] ?? null);
         yield new Assertion(
            description: "Reload `{$generation}`: the same master serves each address as it is configured now",
            fallback: "Reload `{$generation}` left {$seen}. The server said: {$said}"
         )
            ->expect($Observed[$generation] ?? null)
            ->to->be($Expected[$generation] ?? [])
            ->assert();
      }

      yield new Assertion(
         description: 'A listener whose address did not change keeps its socket, whatever its position',
         fallback: 'It was bound again.'
      )
         ->expect($kept)
         ->to->be(true)
         ->assert();

      yield new Assertion(
         description: 'A wider address that another process blocks costs the former one none of its waiting clients',
         fallback: 'Its socket was closed and bound again.'
      )
         ->expect($untouched)
         ->to->be(true)
         ->assert();

      $answered = json_encode($loaded);
      yield new Assertion(
         description: 'Workers that share one listener leave no connection to another one waiting',
         fallback: "Of 120 requests each, these were answered: {$answered}"
      )
         ->expect($loaded)
         ->to->be([120, 120, 120, 120])
         ->assert();

      $left = json_encode([$census, $unlocked]);
      yield new Assertion(
         description: 'A primary port that moved takes the instance with it: no lock, state nor metrics of the former one',
         fallback: "It left {$left}"
      )
         ->expect([$census, $unlocked])
         ->to->be([["HTTP_Server_CLI.{$B}"], [true, '']])
         ->assert();

      // # What the log says
      $records = [
         "Reloaded without the listener 127.0.0.1:{$Taken}: it could not be bound." => 1,
         "Reloaded without the listener 127.1:{$C}: another listener is bound to the same endpoint." => 1,
         "Reloaded on the former address 127.0.0.1:{$A}, not on 127.0.0.1:{$Taken}: it could not be bound."
            . " 127.0.0.1:{$A} answers in cleartext, as before the reload; 127.0.0.1:{$Taken} has no listener." => 1,
         "Reloaded on the former address 127.0.0.1:{$A}, not on 127.0.0.1:{$B}: the instance lock of its port could not be taken." => 1,
         "Reloaded on the former address 127.0.0.1:{$A}, not on 127.1:{$C}: another listener is bound to the same endpoint." => 1,
         "Reloaded with 127.0.0.1:{$B} still the primary listener, not 127.0.0.1:{$A}: the instance lock of its port could not be taken."
            . " Both answer as configured, 127.0.0.1:{$B} over TLS and 127.0.0.1:{$A} in cleartext" => 1,
         "127.0.0.1:{$B} answers over TLS, as configured; 127.0.0.1:{$Taken} has no listener." => 1,
         "127.0.0.1:{$B} answers over TLS, as before the reload; 127.0.0.1:{$Taken} has no listener." => 2,
         "127.0.0.1:{$B} answers in cleartext, as configured; 127.0.0.1:{$Taken} has no listener." => 1,
         'Reloaded with the user and group of the running server' => posix_getuid() === 0 ? 0 : 2,
         "Server ended by the reload: 0.0.0.0:{$C} cannot be the primary address, it could not be bound, and"
            . " 127.0.0.1:{$C} would answer in cleartext for 0.0.0.0:{$C}, which is configured with TLS." => 1
      ];
      foreach ($records as $record => $times) {
         yield new Assertion(
            description: "The log says: {$record}",
            fallback: "Not {$times} time(s): {$said}"
         )
            ->expect(substr_count($said, $record))
            ->to->be($times)
            ->assert();
      }

      $end = json_encode($ended);
      yield new Assertion(
         description: 'A server that could only answer in cleartext for an address configured with TLS ends, and leaves no state',
         fallback: "It left {$end}"
      )
         ->expect($ended)
         ->to->be([false, 1, 'refused', ''])
         ->assert();
   })
);
