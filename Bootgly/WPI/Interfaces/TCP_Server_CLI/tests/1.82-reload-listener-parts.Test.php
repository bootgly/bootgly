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
use const PHP_BINARY;
use const POSIX_RLIMIT_NOFILE;
use const SCM_RIGHTS;
use const SIGKILL;
use const SOL_SOCKET;
use const WNOHANG;
use function array_column;
use function array_diff_key;
use function array_keys;
use function array_map;
use function array_reverse;
use function bin2hex;
use function count;
use function fclose;
use function file_get_contents;
use function fread;
use function function_exists;
use function getenv;
use function glob;
use function hash;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function posix_getpid;
use function posix_getrlimit;
use function posix_kill;
use function posix_setrlimit;
use function preg_match;
use function preg_split;
use function proc_close;
use function proc_open;
use function putenv;
use function random_bytes;
use function realpath;
use function rtrim;
use function socket_import_stream;
use function socket_sendmsg;
use function str_contains;
use function stream_get_meta_data;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function trim;
use function usleep;
use Generator;
use ReflectionMethod;
use ReflectionProperty;

use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


// ! Embedded fixture: servers that never start, in a process of their own
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--reload-parts-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   if (realpath("{$root}/autoboot.php") === false) {
      exit(2);
   }
   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";

   $Call = static fn (object $Server, string $class, string $method, array $arguments = []): mixed
      => new ReflectionMethod($class, $method)->invokeArgs($Server, $arguments);
   $Get = static fn (object $Server, string $class, string $name): mixed
      => new ReflectionProperty($class, $name)->getValue($Server);
   $storage = rtrim((string) getenv('BOOTGLY_STORAGE_DIR'), '/');
   /** @param array<int,string> $domains */
   $Automate = static fn (array $options = [], array $domains = ['reload.example.com'], int $port = 80): HTTP_Server_CLI\AutoTLS
      => new HTTP_Server_CLI\AutoTLS(
         domains: $domains,
         email: 'admin@example.com',
         path: "{$storage}/tls/",
         port: $port,
         options: $options
      );
   $Bind = static function (): array {
      $Socket = stream_socket_server('tcp://127.0.0.1:0');
      $name = (string) stream_socket_get_name($Socket, false);

      return [$Socket, (int) substr($name, (int) strrpos($name, ':') + 1)];
   };
   $Seen = [];

   // # The HTTP-01 gate of the previous image
   [$Gate] = $Bind();
   $Server = new HTTP_Server_CLI(Modes::Test);
   $Seen['gate: Auto-TLS left'] = [
      $Call($Server, HTTP_Server_CLI::class, 'import', [['http01.gate' => $Gate]]),
      is_resource($Gate)
   ];

   // ! A live helper of that gate: a direct child, named with its start time
   [$Gate, $port] = $Bind();
   $helper = pcntl_fork();
   if ($helper === 0) {
      while (true) {
         usleep(100_000);
      }
   }
   $stat = (string) file_get_contents("/proc/{$helper}/stat");
   $started = preg_split('/\s+/', trim(substr($stat, (int) strrpos($stat, ') ') + 2)))[19];
   $Server = new HTTP_Server_CLI(Modes::Test);
   $AutoTLS = $Automate();
   $Server->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 8443, workers: 1, AutoTLS: $AutoTLS));
   $spool = substr(hash('sha256', $AutoTLS->challenges), 0, 20);
   $Seen['gate: another validation port'] = [
      $Call($Server, HTTP_Server_CLI::class, 'import', [["http01.gate.{$helper}.{$started}.{$spool}" => $Gate]]),
      is_resource($Gate),
      pcntl_waitpid($helper, $status, WNOHANG) === -1
   ];
   posix_kill($helper, SIGKILL);

   // # A listener that Auto-TLS secures, given up
   $AutoTLS = $Automate();
   $Server = new HTTP_Server_CLI(Modes::Test);
   $Server->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 8080, workers: 1, Listeners: [
      new HTTP_Server_CLI\Configs\Listener(port: 8443, AutoTLS: $AutoTLS),
      new HTTP_Server_CLI\Configs\Listener(port: 9443, AutoTLS: $AutoTLS)
   ]));
   foreach ([1 => 'one of two', 2 => 'the last one'] as $index => $which) {
      $Call($Server, HTTP_Server_CLI::class, 'forfeit', [$index]);
      $Seen["forfeit: {$which}"] = [
         array_keys($Get($Server, TCP_Server_CLI::class, 'listeners')),
         $Get($Server, HTTP_Server_CLI::class, 'autoTLSListeners'),
         $Server->AutoTLS !== null
      ];
   }

   // # The former primary listener, as it was, in the place of the configured one
   $secure = ['local_cert' => '/former.pem', 'verify_peer' => true, 'cafile' => '/authority.pem', 'alpn_protocols' => 'http/1.1'];
   $Server = new HTTP_Server_CLI(Modes::Test);
   $Server->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 8080, workers: 1, protocols: Protocols::HTTP2));
   $index = $Call($Server, TCP_Server_CLI::class, 'retain', [
      ['host' => '127.0.0.1', 'port' => 8443], null,
      ['secure' => $secure, 'scheme' => 'https', 'protocols' => 'HTTP1', 'domains' => null],
      'it could not be bound', true
   ]);
   $endpoints = $Call($Server, TCP_Server_CLI::class, 'resolve');
   $Seen['former: its own options'] = [
      $index,
      $endpoints[0] === ['host' => '127.0.0.1', 'port' => 8443, 'secure' => $secure, 'scheme' => 'https'],
      $endpoints[1] === ['host' => '127.0.0.1', 'port' => 8080, 'secure' => null, 'scheme' => 'http']
   ];
   $Seen['former: its own protocol'] = [
      [HTTP_Server_CLI::$modes[0]->name, HTTP_Server_CLI::$modes[1]->name],
      array_map(array_keys(...), HTTP_Server_CLI::$ListenerProtocols),
      array_keys(HTTP_Server_CLI::$Decoders)
   ];
   $Seen['former: the instance'] = [
      Record::$qualifier,
      str_contains($Get($Server, TCP_Server_CLI::class, 'Process')->State->pidFile, '.8443.json')
   ];

   // # The former address, on the port of one that is configured in another way
   $Mutual = ['verify_peer' => true, 'cafile' => '/authority.pem'];
   foreach ([
      'client certificates' => ['127.0.0.1', $Mutual, '0.0.0.0', []],
      'by its name' => ['localhost', $Mutual, '127.0.0.1', []],
      'cleartext, by its name' => ['localhost', $Mutual, '127.0.0.1', null],
      'by the former name' => ['127.0.0.1', $Mutual, 'localhost', []],
      'cleartext, by the former name' => ['127.0.0.1', $Mutual, 'localhost', null],
      'another authority' => ['127.0.0.1', $Mutual, '0.0.0.0', ['cafile' => '/former.pem'] + $Mutual],
      'the same demands' => ['127.0.0.1', $Mutual, '0.0.0.0', $Mutual],
      'other certificates' => ['127.0.0.1', $Mutual, '0.0.0.0', array_reverse($Mutual) + [
         'local_pk' => '/former.key',
         'passphrase' => 'former',
         'SNI_server_certs' => ['example.com' => '/former.pem'],
         'alpn_protocols' => 'former'
      ]],
      'another address' => ['127.0.0.2', $Mutual, '127.0.0.1', []]
   ] as $which => [$host, $configured, $former, $served]) {
      $Server = new TCP_Server_CLI(Modes::Test);
      $Server->configure(new Configs(host: '127.0.0.1', port: 9443, workers: 1, Listeners: [
         new Configs\Listener(host: $host, port: 8443, secure: ['local_cert' => '/new.pem', ...$configured])
      ]));
      $secure = $Call($Server, TCP_Server_CLI::class, 'resolve')[1]['secure'];
      $primary = $served === null
         ? null
         : ['local_cert' => '/former.pem', ...array_diff_key($secure, $Mutual + ['local_cert' => true]), ...$served];
      if ($served === [] && isset($secure['verify_peer'])) {
         $primary['verify_peer'] = false;
      }
      $Seen["former: {$which}"] = [$Call($Server, TCP_Server_CLI::class, 'retain', [
         ['host' => $former, 'port' => 8443], null,
         ['secure' => $primary, 'scheme' => 'tcp'], 'it could not be bound', false
      ])];
   }

   // # Auto-TLS on the former listener: renewed only if it is the same one
   foreach ([
      'the same' => [[], ['reload.example.com']],
      'other options' => [['verify_peer' => true], ['reload.example.com']],
      'other domains' => [[], ['other.example.com']]
   ] as $which => [$options, $domains]) {
      $Old = new HTTP_Server_CLI(Modes::Test);
      $Old->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 8443, workers: 1, AutoTLS: $Automate($options, $domains)));
      $primary = $Call($Old, HTTP_Server_CLI::class, 'recall');

      $Server = new HTTP_Server_CLI(Modes::Test);
      $Server->configure(new HTTP_Server_CLI\Configs(host: '127.0.0.1', port: 9443, workers: 1, AutoTLS: $Automate()));
      $Call($Server, TCP_Server_CLI::class, 'retain', [
         ['host' => '127.0.0.1', 'port' => 8443], null, $primary, 'it could not be bound', true
      ]);
      $served = $Call($Server, TCP_Server_CLI::class, 'resolve')[0]['secure'];
      $Seen["former: Auto-TLS, {$which}"] = [
         $Get($Server, HTTP_Server_CLI::class, 'autoTLSListeners'),
         $served === $primary['secure']
      ];
   }

   // # Out of descriptors
   $Server = new TCP_Server_CLI(Modes::Test);
   $Server->configure(new Configs(host: '127.0.0.1', port: 0, workers: 40));
   $limits = posix_getrlimit(POSIX_RLIMIT_NOFILE);
   posix_setrlimit(POSIX_RLIMIT_NOFILE, count(glob('/proc/self/fd/*') ?: []) + 12, $limits[1] === 'unlimited' ? -1 : (int) $limits[1]);
   $listening = $Call($Server, TCP_Server_CLI::class, 'listen', [true]);
   $Listeners = $Get($Server, TCP_Server_CLI::class, 'Listeners');
   $Seen['listen: out of descriptors'] = [$listening, $Get($Server, TCP_Server_CLI::class, 'pool'), count($Listeners)];
   $Seen['listen: blocking'] = array_column(array_map(stream_get_meta_data(...), $Listeners), 'blocked');
   posix_setrlimit(POSIX_RLIMIT_NOFILE, (int) $limits[0], $limits[1] === 'unlimited' ? -1 : (int) $limits[1]);

   // # The socket that `claim()` bound is served, not bound again
   $Server = new TCP_Server_CLI(Modes::Test);
   $Server->configure(new Configs(host: '127.0.0.1', port: 0, workers: 1));
   [$Claimed] = $Bind();
   new ReflectionProperty(TCP_Server_CLI::class, 'Claimed')->setValue($Server, [0 => $Claimed]);
   $Seen['listen: the claimed socket'] = [
      $Call($Server, TCP_Server_CLI::class, 'listen', [true]),
      $Get($Server, TCP_Server_CLI::class, 'Listeners') === [$Claimed],
      $Get($Server, TCP_Server_CLI::class, 'Claimed')
   ];

   // # A handoff made by hand, in a process of its own
   $Receive = static function (array $listeners, array $extra, int $port) use ($Bind, $Call, $Get, $storage): array {
      [$Listener, $former] = $Bind();
      $path = "{$storage}/" . bin2hex(random_bytes(4)) . '.sock';
      $token = bin2hex(random_bytes(32));
      $Channel = stream_socket_server("unix://{$path}");
      $Server = new TCP_Server_CLI(Modes::Test);
      $Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: 1));
      $State = $Get($Server, TCP_Server_CLI::class, 'Process')->State;
      $State->qualify((string) $former);
      $State->lock();
      $State->save(['master' => posix_getpid()]);
      $Lock = $State->export();

      $sender = pcntl_fork();
      if ($sender === 0) {
         $Client = stream_socket_accept($Channel, 3.0);
         fread($Client, 65);
         $payload = (string) json_encode([
            'batch' => 0,
            'batches' => 1,
            'resources' => ['state.lock', 'listener.0.0'],
            'contract' => [
               'host' => '127.0.0.1', 'port' => $former, 'user' => null, 'group' => null, 'mode' => 'Test',
               'listeners' => [['host' => '127.0.0.1', 'port' => $former], ...$listeners]
            ],
            ...$extra
         ]);
         socket_sendmsg(socket_import_stream($Client), [
            'iov' => [pack('N', strlen($payload)) . $payload],
            'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$Lock, $Listener]]]
         ], 0);
         fread($Client, 2);
         posix_kill(posix_getpid(), SIGKILL);
      }
      $receiver = pcntl_fork();
      if ($receiver === 0) {
         $State->detach();
         fclose($Listener);
         fclose($Channel);
         $State->qualify((string) $port);
         putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$path}");
         putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$token}");
         putenv("BOOTGLY_RELOAD_HANDOFF_PID={$sender}");
         $received = $Call($Server, TCP_Server_CLI::class, 'receive');
         exit($received === true ? 10 : 20);
      }
      $State->detach();
      fclose($Listener);
      pcntl_waitpid($receiver, $status);
      pcntl_waitpid($sender, $ended);

      return [pcntl_wexitstatus($status), file_get_contents($State->pidFile)];
   };
   [$Busy, $busy] = $Bind();
   $Seen['handoff: what was served is known'] = $Receive([], ['primary' => ['secure' => null, 'scheme' => 'tcp']], $busy)[0];
   $Seen['handoff: it is not, from an older version'] = $Receive([], [], $busy);
   $Seen['handoff: nor with no word on TLS'] = $Receive([], ['primary' => ['scheme' => 'tcp']], $busy);
   $Seen['handoff: an address without its listener'] = $Receive([['host' => '127.0.0.1', 'port' => 1]], ['primary' => ['secure' => null]], $busy)[0];

   echo "\nSEEN ", json_encode($Seen), "\n";
   // ! Nothing of these servers to stop
   posix_kill(posix_getpid(), SIGKILL);
}


/**
 * What a reload decides about the listeners, piece by piece, where a real server shows only the sum of it:
 * the HTTP-01 gate and its helper, Auto-TLS when a listener is given up, the former primary listener with its
 * own TLS options and protocol, one socket for every worker when there are descriptors for no more, and a
 * handoff that does not say what its primary address served.
 */
return new Test(
   description: 'It should keep each listener with its own TLS options, protocol and certificate when a reload arranges them again',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_setrlimit') === false
      || function_exists('proc_open') === false
      || function_exists('socket_sendmsg') === false
      || is_dir('/proc/self/fd') === false,
   test: new Assertions(Case: function (): Generator {
      $Storage = Temporaries::reserve('reload-parts');
      $log = "{$Storage}/probe.log";
      $Environment = (array) getenv();
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";
      is_dir("{$Storage}/pids") || mkdir("{$Storage}/pids", 0700);
      $Process = proc_open(
         [PHP_BINARY, '-d', 'opcache.jit=0', __FILE__, '--reload-parts-probe', BOOTGLY_ROOT_BASE],
         [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment
      );
      if (is_resource($Process)) {
         proc_close($Process);
      }
      $said = is_file($log) ? (string) file_get_contents($log) : '';
      $seen = preg_match('/^SEEN (.+)$/m', $said, $matches) === 1 ? json_decode($matches[1], true) : null;
      $seen = is_array($seen) ? $seen : [];

      $expected = [
         // Taken; and the gate is closed, its helper retired
         'gate: Auto-TLS left' => [true, false],
         'gate: another validation port' => [true, false, true],
         // The listeners left, those of Auto-TLS, and whether it goes on
         'forfeit: one of two' => [[0, 2], [2], true],
         'forfeit: the last one' => [[0], [], false],
         // Where the refused address is now; the former and the refused one, each with its own options
         'former: its own options' => [1, true, true],
         'former: its own protocol' => [['HTTP1', 'HTTP2'], [[], []], [1]],
         'former: the instance' => ['8443', true],
         // Null: the server ends, instead of asking the clients of that address for less
         'former: client certificates' => [null],
         'former: by its name' => [null],
         'former: cleartext, by its name' => [null],
         'former: by the former name' => [null],
         'former: cleartext, by the former name' => [null],
         'former: another authority' => [null],
         'former: the same demands' => [2],
         'former: other certificates' => [2],
         'former: another address' => [2],
         // The listeners Auto-TLS renews, and whether the former one keeps the options it had
         'former: Auto-TLS, the same' => [[0, 1], true],
         'former: Auto-TLS, other options' => [[1], true],
         'former: Auto-TLS, other domains' => [[1], true],
         // Bound; one socket, which every worker takes
         'listen: out of descriptors' => [true, [[0]], 1],
         'listen: blocking' => [false],
         'listen: the claimed socket' => [true, true, []],
         // 10: received; 20: refused; 1: the server ended — and then its state is empty
         'handoff: what was served is known' => 10,
         'handoff: it is not, from an older version' => [1, ''],
         'handoff: nor with no word on TLS' => [1, ''],
         'handoff: an address without its listener' => 20
      ];
      foreach ($expected as $part => $value) {
         $found = json_encode($seen[$part] ?? null);
         yield new Assertion(description: $part, fallback: "It gave {$found}. The probe said: {$said}")
            ->expect($seen[$part] ?? null)
            ->to->be($value)
            ->assert();
      }

      yield new Assertion(
         description: 'The log says why a server ended, and what its workers share',
         fallback: "It does not: {$said}"
      )
         ->expect([
            str_contains($said, 'was serving is not known. Start the server again.'),
            str_contains($said, '0.0.0.0:8443 would answer for 127.0.0.1:8443, which is configured with other TLS options.'),
            str_contains($said, '127.0.0.1:8443 would answer in cleartext for localhost:8443, which is configured with TLS.'),
            str_contains($said, 'The 40 workers share one socket on 127.0.0.1:')
         ])
         ->to->be([true, true, true, true])
         ->assert();
   })
);
