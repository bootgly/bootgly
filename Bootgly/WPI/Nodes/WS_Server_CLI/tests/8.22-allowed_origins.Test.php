<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Origin;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating\Guard;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;


/**
 * Allowed origins on the dedicated WebSocket server (`H-WS-6`):
 *
 * - Canonical `Bootgly\WPI\Modules\HTTP\Origin` parsing, normalization and
 *   matching shared by `WS_Server_CLI\Configs`, `Handshake` and `Upgrade`.
 * - `WS_Server_CLI\Configs::$origins`: defaults to `[]`, read-only
 *   `private(set)`, eagerly validated & normalized (rejects wildcards `*`,
 *   opaque `null`, paths, queries, fragments, userinfo, trailing slashes,
 *   invalid schemes/hosts/IPv6/ports, non-strings, whitespace/CTL, non-ASCII),
 *   and cleanly reset across `configure()` calls and fresh server instances.
 * - Handshake enforcement order: `Handshake::admit()` runs BEFORE guards and
 *   `Events::HandshakeRequested`, refusing unlisted/empty/opaque/malformed/
 *   repeated `Origin` headers with `403` without invoking any guard, while
 *   admitting listed origins and absent-`Origin` (non-browser) clients.
 * - Startup warning in `WS_Server_CLI::booting()`: fires once on master start
 *   when `Guards` is non-empty and `origins` is empty (for 1 worker and many),
 *   and stays silent when `origins` is populated or `Guards` is empty.
 */
return new Test(
   description: 'H-WS-6: canonical Origin validation, Configs::$origins, handshake ordering before guards, and startup warning',
   test: function () {
      $Evidence = [
         'error' => '',
         'origin_valid' => null,
         'origin_invalid' => null,
         'origin_parse' => null,
         'configs' => null,
         'order' => null,
         'warnings' => null,
         'reconfigure' => null,
      ];

      $OldGuards = Handshake::$Guards;
      $oldOrigins = Handshake::$origins;
      $OldPredicate = Handshake::$predicate;
      $OldFallback = Handshake::$fallback;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $previousSegments = Display::$segments;
      $PreviousTap = Logger::$Tap;
      $Pairs = [];
      $BusEnds = [];

      try {
         // @ 1. Canonical Origin::normalize(), Origin::parse(), Origin::serialize(), Origin::admit() & Handshake::admit()
         $Evidence['origin_valid'] = [
            Origin::normalize(['https://App.Example.com', 'https://app.example.com:443']),
            Origin::normalize(['http://127.0.0.1:8080', 'http://127.0.0.1', 'http://[0:0:0:0:0:0:0:1]', 'http://[::1]', 'https://[2001:0DB8::1]:8443']),
            Origin::normalize(['chrome-extension://abcdefghijklmnop']),
            Origin::normalize([1 => '*'], wildcard: true, label: 'Upgrade origin'),
            Origin::normalize([]),
         ];

         $Invalid = [];
         $InvalidMessages = [];
         foreach ([
            'wildcard_bare' => ['*'],
            'wildcard_sub' => ['https://*.example.com'],
            'null_lower' => ['null'],
            'null_upper' => ['NULL'],
            'trailing_slash' => ['https://a.test/'],
            'path' => ['https://a.test/app'],
            'query' => ['https://a.test?foo=1'],
            'fragment' => ['https://a.test#top'],
            'userinfo' => ['https://user:SYNTH-SECRET-99@a.test'],
            'no_scheme' => ['a.test'],
            'empty_scheme' => ['://a.test'],
            'digit_scheme' => ['1http://a.test'],
            'javascript_scheme' => ['javascript:alert(1)'],
            'file_scheme' => ['file:///etc/passwd'],
            'data_scheme' => ['data:text/html,hi'],
            'leading_hyphen' => ['https://-a.test'],
            'trailing_hyphen' => ['https://a-.test'],
            'port_zero' => ['https://a.test:0'],
            'port_leading_zero' => ['https://a.test:0443'],
            'port_overflow' => ['https://a.test:65536'],
            'port_empty' => ['https://a.test:'],
            'port_alpha' => ['https://a.test:abc'],
            'bad_ipv6' => ['http://[:::]'],
            'bracketed_ipv4' => ['http://[127.0.0.1]'],
            'non_string_int' => [123],
            'non_string_null' => [null],
            'leading_space' => [' https://a.test'],
            'trailing_space' => ['https://a.test '],
            'crlf_inject' => ["https://a.test\r\nFAKE-LOG: 1"],
            'ansi_escape' => ["https://a.test\x1b]52;c;Zm9v\x07"],
            'nul_byte' => ["https://a.test\x00"],
            'non_ascii' => ['https://bücher.example'],
            'empty_string' => [''],
         ] as $case => $input) {
            try {
               new Configs(host: '127.0.0.1', port: 8083, workers: 1, origins: $input); // @phpstan-ignore-line
               $Invalid[$case] = 'accepted';
            }
            catch (InvalidArgumentException $Exception) {
               $Invalid[$case] = 'refused';
               $InvalidMessages[$case] = $Exception->getMessage();
            }
         }
         $Evidence['origin_invalid'] = $Invalid;
         $Evidence['origin_messages'] = [
            'label' => str_contains($InvalidMessages['path'] ?? '', 'WS_Server_CLI origin'),
            'wildcard_bare' => str_contains($InvalidMessages['wildcard_bare'] ?? '', 'leave origins empty'),
            'wildcard_sub' => str_contains($InvalidMessages['wildcard_sub'] ?? '', 'explicitly'),
            'null_lower' => str_contains($InvalidMessages['null_lower'] ?? '', "opaque origin 'null'"),
            'userinfo_redacted' => str_contains($InvalidMessages['userinfo'] ?? '', 'SYNTH-SECRET-99') === false,
            'crlf_escaped' => str_contains($InvalidMessages['crlf_inject'] ?? '', "\r") === false
               && str_contains($InvalidMessages['crlf_inject'] ?? '', "\n") === false,
            'ansi_escaped' => str_contains($InvalidMessages['ansi_escape'] ?? '', "\x1b") === false,
         ];

         // @ Origin::parse(), locate(), serialize(), and admit() direct unit coverage
         $Evidence['origin_parse'] = [
            Origin::parse("https://a.test\n"),
            Origin::parse("https://a.test\n", strict: true),
            Origin::parse('https://a.test:0'),
            Origin::parse('https://a.test:00000'),
            Origin::parse('https://a.test:0443'),
            Origin::parse('https://a.test:65536'),
            Origin::parse("https://a.test\x00"),
            Origin::parse("https://evil\xff.test"),
            Origin::parse('https://evil.test\\app.test'),
            Origin::parse('https://app.test,evil.test'),
            Origin::parse('http://[:::]'),
            Origin::parse('http://[127.0.0.1]'),
            Origin::parse('https://App.Example:443'),
            Origin::parse('http://[0:0:0:0:0:0:0:1]'),
            Origin::locate('http'),
            Origin::locate('https'),
            Origin::locate('chrome-extension'),
         ];
         $Evidence['origin_serialize'] = [
            Origin::serialize('https', 'app.example', 443),
            Origin::serialize('http', '[::1]', 80),
            Origin::serialize('chrome-extension', 'abc', 0),
         ];
         $ListedAllowed = Origin::normalize(['https://app.example', 'http://[0:0:0:0:0:0:0:1]', 'chrome-extension://abcdefghijklmnop']);
         $Evidence['origin_admit'] = [
            'absent' => Origin::admit(null, $ListedAllowed),
            'repeated' => Origin::admit(['https://app.example'], $ListedAllowed),
            'opaque_null_listed' => Origin::admit('null', $ListedAllowed),
            'opaque_null_star' => Origin::admit('NULL', ['*']),
            'malformed_star' => Origin::admit('https://a.test/path', ['*']),
            'port_zero_star' => Origin::admit('https://a.test:0', ['*']),
            'port_zero_custom' => Origin::admit('chrome-extension://abcdefghijklmnop:0', $ListedAllowed),
            'leading_zero_port' => Origin::admit('https://app.example:0443', $ListedAllowed),
            'nul_star' => Origin::admit("https://a.test\x00", ['*']),
            'non_ascii_star' => Origin::admit("https://evil\xff.test", ['*']),
            'backslash_star' => Origin::admit('https://evil.test\\a.test', ['*']),
            'comma_star' => Origin::admit('https://a.test,b.test', ['*']),
            'star_valid' => Origin::admit('https://anything.example', ['*']),
            'empty_refuses_browser' => Origin::admit('https://evil.example', []),
            'empty_admits_absent' => Origin::admit(null, []),
            'listed_default_port' => Origin::admit('https://APP.example', $ListedAllowed),
            'listed_ipv6_rfc5952' => Origin::admit('http://[::1]', $ListedAllowed),
            'listed_scheme_mismatch' => Origin::admit('http://app.example:443', $ListedAllowed),
         ];

         Handshake::$origins = [];
         $DirectEmpty = Handshake::admit(['origin' => 'https://anything.example']);
         Handshake::$origins = $ListedAllowed;
         $Evidence['handshake_admit'] = [
            $DirectEmpty,
            Handshake::admit([]),
            Handshake::admit(['origin' => 'https://app.example']),
            Handshake::admit(['origin' => 'https://evil.example']),
            Handshake::admit(['origin' => ['https://app.example', 'https://app.example']]),
         ];

         // @ 2. Configs::$origins default & private(set) read-only
         $DefaultConfig = new Configs(host: '127.0.0.1', port: 8083, workers: 1);
         $ListedConfig = new Configs(host: '127.0.0.1', port: 8083, workers: 1, origins: ['https://App.Example', 'http://localhost:3000']);
         $readOnly = false;
         try {
            $ListedConfig->origins = []; // @phpstan-ignore-line
         }
         catch (Error) {
            $readOnly = true;
         }
         $Evidence['configs'] = [
            $DefaultConfig->origins,
            $ListedConfig->origins,
            $readOnly,
         ];

         // @ 3. Handshake enforcement order: Origin BEFORE Guards BEFORE HandshakeRequested
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         Handshake::$fallback = null;

         $guardCalls = 0;
         $predicateCalls = 0;
         $guardAllows = true;
         $predicateAllows = true;

         $SpyGuard = new class ($guardCalls, $guardAllows) extends Guard {
            public int $calls;
            public bool $allows;

            public function __construct (int &$calls, bool &$allows)
            {
               $this->calls = &$calls;
               $this->allows = &$allows;
            }

            public function authenticate (object $Request): bool
            {
               $this->calls++;
               if ($this->allows) {
                  $this->expose($Request, 'identity', 'user-1');

                  return true;
               }

               return false;
            }

            public function challenge (object $Response): object
            {
               return $this->announce($Response, $this->format('Bearer', ['realm' => 'WS']));
            }
         };

         $SpyPredicate = static function () use (&$predicateCalls, &$predicateAllows): bool {
            $predicateCalls++;

            return $predicateAllows;
         };

         $Decode = static function (string $extraHeaders) use (&$Pairs, &$guardCalls, &$predicateCalls): array {
            $guardBefore = $guardCalls;
            $predicateBefore = $predicateCalls;

            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new InvalidArgumentException('Could not open socket pair.');
            }
            $Pairs[] = $Pair;
            $Connection = new Connection($Pair[0], '127.0.0.1', 48200 + count($Pairs));
            $head = "GET /ws HTTP/1.1\r\n"
               . "Host: ws.example:8083\r\n"
               . "Upgrade: websocket\r\n"
               . "Connection: Upgrade\r\n"
               . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
               . "Sec-WebSocket-Version: 13\r\n"
               . $extraHeaders
               . "\r\n";

            $State = new Decoder_()->decode($Connection, $head, strlen($head));
            stream_set_blocking($Pair[1], false);
            $wire = (string) fread($Pair[1], 4096);

            return [
               'state' => $State->name,
               'line' => (string) strtok($wire, "\r\n"),
               'close' => str_contains($wire, "Connection: close\r\n"),
               'accept' => str_contains($wire, 'Sec-WebSocket-Accept'),
               'guard' => $guardCalls - $guardBefore,
               'predicate' => $predicateCalls - $predicateBefore,
            ];
         };

         Handshake::$Guards = [$SpyGuard];
         Handshake::$predicate = $SpyPredicate;
         Handshake::$origins = new Configs(
            host: '127.0.0.1',
            port: 8083,
            workers: 1,
            origins: [
               'https://app.example',
               'http://127.0.0.1:3000',
               'http://[::1]',
               'chrome-extension://abcdefghijklmnop',
            ]
         )->origins;

         $Order = [];
         // # Unlisted Origin -> 403, guard NOT called, predicate NOT called
         $Order['unlisted'] = $Decode("Origin: https://evil.example\r\n");
         // # Wrong scheme for listed host -> 403, guard NOT called
         $Order['wrong_scheme'] = $Decode("Origin: http://app.example\r\n");
         // # Wrong port for listed host -> 403, guard NOT called
         $Order['wrong_port'] = $Decode("Origin: https://app.example:8443\r\n");
         // # Opaque null Origin -> 403, guard NOT called
         $Order['null'] = $Decode("Origin: null\r\n");
         $Order['null_upper'] = $Decode("Origin: NULL\r\n");
         // # Empty Origin header -> 403, guard NOT called
         $Order['empty'] = $Decode("Origin:\r\n");
         $Order['spaces'] = $Decode("Origin:    \r\n");
         // # Malformed Origin (path / userinfo) -> 403, guard NOT called
         $Order['with_path'] = $Decode("Origin: https://app.example/chat\r\n");
         $Order['with_userinfo'] = $Decode("Origin: https://u@app.example\r\n");
         // # Repeated Origin headers -> 403, guard NOT called
         $Order['dup_mixed'] = $Decode("Origin: https://app.example\r\nOrigin: https://evil.example\r\n");
         $Order['dup_same'] = $Decode("Origin: https://app.example\r\nOrigin: https://app.example\r\n");
         // # Comma-separated Origins in one header -> 403, guard NOT called
         $Order['comma_list'] = $Decode("Origin: https://app.example, https://evil.example\r\n");
         // # Listed Origin (implicit default port, mixed case) -> guard + predicate + Complete
         $Order['listed_case'] = $Decode("Origin: HTTPS://APP.EXAMPLE\r\n");
         // # Listed Origin (explicit default port :443) -> guard + predicate + Complete
         $Order['listed_port'] = $Decode("Origin: https://app.example:443\r\n");
         // # Listed IPv6 (explicit default port :80) -> guard + predicate + Complete
         $Order['listed_ipv6'] = $Decode("Origin: http://[::1]:80\r\n");
         // # Listed custom scheme -> guard + predicate + Complete
         $Order['listed_ext'] = $Decode("Origin: chrome-extension://abcdefghijklmnop\r\n");
         // # Absent Origin (non-browser client) -> admitted, guard + predicate + Complete
         $Order['absent'] = $Decode('');
         // # Listed Origin + guard denies -> 401, guard ran, predicate NOT called
         $guardAllows = false;
         $Order['listed_guard_deny'] = $Decode("Origin: https://app.example\r\n");
         // # Listed Origin + guard passes + predicate denies -> 403, both ran
         $guardAllows = true;
         $predicateAllows = false;
         $Order['listed_predicate_deny'] = $Decode("Origin: https://app.example\r\n");
         // # Empty origins: [] -> browser Origin reaches guard and predicate
         $predicateAllows = true;
         Handshake::$origins = [];
         $Order['empty_allowlist'] = $Decode("Origin: https://any-site.example\r\n");

         // # Decoder_ ordering: fallback (200) and RFC 6455 validate (426 / 400) run BEFORE Origin check (403)
         Handshake::$origins = ['https://app.example:443'];
         $DecodeRaw = static function (string $head) use (&$Pairs, &$guardCalls, &$predicateCalls): array {
            $guardBefore = $guardCalls;
            $predicateBefore = $predicateCalls;

            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new InvalidArgumentException('Could not open socket pair.');
            }
            $Pairs[] = $Pair;
            $Connection = new Connection($Pair[0], '127.0.0.1', 48200 + count($Pairs));

            $State = new Decoder_()->decode($Connection, $head, strlen($head));
            stream_set_blocking($Pair[1], false);
            $wire = (string) fread($Pair[1], 4096);

            return [
               'state' => $State->name,
               'line' => (string) strtok($wire, "\r\n"),
               'guard' => $guardCalls - $guardBefore,
               'predicate' => $predicateCalls - $predicateBefore,
            ];
         };

         Handshake::$fallback = static fn (): string => "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
         $Order['pre_fallback'] = $DecodeRaw(
            "GET / HTTP/1.1\r\nHost: ws.example:8083\r\nOrigin: https://evil.example\r\n\r\n"
         );
         Handshake::$fallback = null;
         $Order['pre_version_426'] = $DecodeRaw(
            "GET /ws HTTP/1.1\r\nHost: ws.example:8083\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 8\r\nOrigin: https://evil.example\r\n\r\n"
         );
         $Order['pre_post_400'] = $DecodeRaw(
            "POST /ws HTTP/1.1\r\nHost: ws.example:8083\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nOrigin: https://evil.example\r\n\r\n"
         );

         $Evidence['order'] = $Order;

         // @ 4. Startup warning in WS_Server_CLI::booting()
         Display::$segments = Display::NONE;

         $Boot = static function (int $workers, array $Guards, array $origins) use (&$BusEnds): array {
            $Tap = new Memory;
            Logger::$Tap = $Tap;
            Handshake::$Guards = $Guards;
            Handshake::$origins = $origins;

            $Node = new ReflectionClass(WS_Server_CLI::class)->newInstanceWithoutConstructor();
            new ReflectionProperty(TCP_Server_CLI::class, 'workers')->setValue($Node, $workers);

            $Invoke = Closure::bind(function (): array {
               $this->booting();
               $Built = $this->buses;
               $this->buses = [];

               return $Built;
            }, $Node, WS_Server_CLI::class);

            foreach ($Invoke() as $Pair) {
               foreach ($Pair as $End) {
                  $BusEnds[] = $End;
               }
            }

            return [
               count($Tap->Records),
               $Tap->Records[0]->Level->name ?? null,
               str_contains($Tap->Records[0]->message ?? '', 'origins'),
            ];
         };

         $Evidence['warnings'] = [
            'guards_no_origins_w1' => $Boot(1, [$SpyGuard], []),
            'guards_no_origins_w2' => $Boot(2, [$SpyGuard], []),
            'guards_with_origins' => $Boot(1, [$SpyGuard], ['https://app.example:443']),
            'no_guards_no_origins' => $Boot(1, [], []),
            'no_guards_with_origins' => $Boot(1, [], ['https://app.example:443']),
         ];

         // @ 5. Reset semantics across configure() and new WS_Server_CLI() in isolated child
         if (function_exists('proc_open')) {
            $Script = <<<'PHP'
require getenv('WSO_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating\Guard;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;

$DummyGuard = new class extends Guard {
   public function authenticate (object $Request): bool
   {
      return false;
   }
   public function challenge (object $Response): object
   {
      return $Response;
   }
};

$WS = new WS_Server_CLI(Modes::Foreground);
$WS->configure(new Configs(
   host: '127.0.0.1',
   port: 1,
   workers: 1,
   Guards: [$DummyGuard],
   origins: ['https://First.Example']
));
$first = Handshake::$origins;
$firstGuards = count(Handshake::$Guards);

// Reconfigure with empty origins and Guards -> must reset both, never leak previous values
$WS->configure(new Configs(
   host: '127.0.0.1',
   port: 2,
   workers: 1
));
$reset = Handshake::$origins;
$resetGuards = count(Handshake::$Guards);

// Configure again, then construct a fresh WS_Server_CLI -> fresh instance clears static slots
$WS->configure(new Configs(
   host: '127.0.0.1',
   port: 3,
   workers: 1,
   Guards: [$DummyGuard],
   origins: ['https://Second.Example:8443']
));
$second = Handshake::$origins;
$secondGuards = count(Handshake::$Guards);
new WS_Server_CLI(Modes::Foreground);
$fresh = Handshake::$origins;
$freshGuards = count(Handshake::$Guards);

echo json_encode([
   'first' => $first,
   'firstGuards' => $firstGuards,
   'reset' => $reset,
   'resetGuards' => $resetGuards,
   'second' => $second,
   'secondGuards' => $secondGuards,
   'fresh' => $fresh,
   'freshGuards' => $freshGuards,
]);
PHP;
            $Storage = Temporaries::reserve('ws-origins-reset');
            $Environment = (array) getenv();
            $Environment['WSO_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
            $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

            $output = '';
            $Process = null;
            try {
               $Process = proc_open(
                  [PHP_BINARY, '-d', 'zend.assertions=1', '-r', $Script],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "{$Storage}/stderr.log", 'a']],
                  $Pipes,
                  BOOTGLY_ROOT_BASE,
                  $Environment,
               );
               if (is_resource($Process)) {
                  stream_set_blocking($Pipes[1], false);
                  $deadline = hrtime(true) + 20_000_000_000;
                  while (feof($Pipes[1]) === false && hrtime(true) < $deadline) {
                     $chunk = fread($Pipes[1], 8192);
                     if ($chunk === false || $chunk === '') {
                        usleep(10_000);
                        continue;
                     }
                     $output .= $chunk;
                  }
                  fclose($Pipes[1]);
               }
            }
            finally {
               if (is_resource($Process)) {
                  proc_terminate($Process, SIGKILL);
                  proc_close($Process);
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

            $Evidence['reconfigure'] = json_decode($output, true);
         }
         else {
            $Evidence['reconfigure'] = 'skipped';
         }
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         Handshake::$Guards = $OldGuards;
         Handshake::$origins = $oldOrigins;
         Handshake::$predicate = $OldPredicate;
         Handshake::$fallback = $OldFallback;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         Display::$segments = $previousSegments;
         Logger::$Tap = $PreviousTap;
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  fclose($Stream);
               }
            }
         }
         foreach ($BusEnds as $End) {
            if (is_resource($End)) {
               fclose($End);
            }
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs cleanly: {$Evidence['error']}"
      );
      yield assert(
         assertion: $Evidence['origin_valid'] === [
            ['https://app.example.com:443'],
            ['http://127.0.0.1:8080', 'http://127.0.0.1:80', 'http://[::1]:80', 'https://[2001:db8::1]:8443'],
            ['chrome-extension://abcdefghijklmnop'],
            ['*'],
            [],
         ],
         description: 'Origin::normalize() lowercases, deduplicates, makes http/https default ports explicit, and preserves custom schemes: ' . json_encode($Evidence['origin_valid'])
      );
      yield assert(
         assertion: $Evidence['origin_invalid'] === array_fill_keys(
            [
               'wildcard_bare', 'wildcard_sub', 'null_lower', 'null_upper',
               'trailing_slash', 'path', 'query', 'fragment', 'userinfo',
               'no_scheme', 'empty_scheme', 'digit_scheme', 'javascript_scheme',
               'file_scheme', 'data_scheme', 'leading_hyphen', 'trailing_hyphen',
               'port_zero', 'port_leading_zero', 'port_overflow', 'port_empty',
               'port_alpha', 'bad_ipv6', 'bracketed_ipv4', 'non_string_int',
               'non_string_null', 'leading_space', 'trailing_space', 'crlf_inject',
               'ansi_escape', 'nul_byte', 'non_ascii', 'empty_string',
            ],
            'refused'
         ),
         description: 'WS_Server_CLI\Configs eagerly refuses wildcards, null, paths, queries, fragments, userinfo, invalid schemes/hosts/IPv6/ports, non-strings, whitespace/CTL and non-ASCII: ' . json_encode($Evidence['origin_invalid'])
      );
      yield assert(
         assertion: $Evidence['origin_messages'] === [
            'label' => true,
            'wildcard_bare' => true,
            'wildcard_sub' => true,
            'null_lower' => true,
            'userinfo_redacted' => true,
            'crlf_escaped' => true,
            'ansi_escaped' => true,
         ],
         description: 'Origin::normalize() produces distinct contextual messages and redacts userinfo + escapes control bytes: ' . json_encode($Evidence['origin_messages'])
      );
      yield assert(
         assertion: $Evidence['origin_parse'] === [
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            ['https', 'app.example', 443],
            ['http', '[::1]', 80],
            80,
            443,
            0,
         ],
         description: 'Origin::parse() rejects trailing newlines, zero/leading-zero/overflow ports, controls/non-ASCII/backslash/comma and invalid IPv6, and canonicalizes IPv6 per RFC 5952: ' . json_encode($Evidence['origin_parse'])
      );
      yield assert(
         assertion: $Evidence['origin_serialize'] === [
            'https://app.example:443',
            'http://[::1]:80',
            'chrome-extension://abc',
         ],
         description: 'Origin::serialize() renders explicit ports and omits port 0 for portless schemes: ' . json_encode($Evidence['origin_serialize'])
      );
      yield assert(
         assertion: $Evidence['origin_admit'] === [
            'absent' => true,
            'repeated' => false,
            'opaque_null_listed' => false,
            'opaque_null_star' => false,
            'malformed_star' => false,
            'port_zero_star' => false,
            'port_zero_custom' => false,
            'leading_zero_port' => false,
            'nul_star' => false,
            'non_ascii_star' => false,
            'backslash_star' => false,
            'comma_star' => false,
            'star_valid' => true,
            'empty_refuses_browser' => false,
            'empty_admits_absent' => true,
            'listed_default_port' => true,
            'listed_ipv6_rfc5952' => true,
            'listed_scheme_mismatch' => false,
         ],
         description: 'Origin::admit() covers absent, repeated, opaque null, malformed/port-zero/control/non-ASCII, wildcard [*], empty [], and RFC 5952 IPv6 matching: ' . json_encode($Evidence['origin_admit'])
      );
      yield assert(
         assertion: $Evidence['handshake_admit'] === [true, true, true, false, false],
         description: 'Handshake::admit() short-circuits on empty origins and enforces listed/absent/unlisted/repeated otherwise: ' . json_encode($Evidence['handshake_admit'])
      );
      yield assert(
         assertion: $Evidence['configs'] === [
            [],
            ['https://app.example:443', 'http://localhost:3000'],
            true,
         ],
         description: 'Configs::$origins defaults to [], stores normalized entries, and is read-only private(set): ' . json_encode($Evidence['configs'])
      );

      $Refused403 = [
         'state' => 'Rejected',
         'line' => 'HTTP/1.1 403 Forbidden',
         'close' => true,
         'accept' => false,
         'guard' => 0,
         'predicate' => 0,
      ];
      $Accepted = [
         'state' => 'Complete',
         'line' => '',
         'close' => false,
         'accept' => false,
         'guard' => 1,
         'predicate' => 1,
      ];
      yield assert(
         assertion: $Evidence['order'] === [
            'unlisted' => $Refused403,
            'wrong_scheme' => $Refused403,
            'wrong_port' => $Refused403,
            'null' => $Refused403,
            'null_upper' => $Refused403,
            'empty' => $Refused403,
            'spaces' => $Refused403,
            'with_path' => $Refused403,
            'with_userinfo' => $Refused403,
            'dup_mixed' => $Refused403,
            'dup_same' => $Refused403,
            'comma_list' => $Refused403,
            'listed_case' => $Accepted,
            'listed_port' => $Accepted,
            'listed_ipv6' => $Accepted,
            'listed_ext' => $Accepted,
            'absent' => $Accepted,
            'listed_guard_deny' => [
               'state' => 'Rejected',
               'line' => 'HTTP/1.1 401 Unauthorized',
               'close' => true,
               'accept' => false,
               'guard' => 1,
               'predicate' => 0,
            ],
            'listed_predicate_deny' => [
               'state' => 'Rejected',
               'line' => 'HTTP/1.1 403 Forbidden',
               'close' => true,
               'accept' => false,
               'guard' => 1,
               'predicate' => 1,
            ],
            'empty_allowlist' => $Accepted,
            'pre_fallback' => [
               'state' => 'Rejected',
               'line' => 'HTTP/1.1 200 OK',
               'guard' => 0,
               'predicate' => 0,
            ],
            'pre_version_426' => [
               'state' => 'Rejected',
               'line' => 'HTTP/1.1 426 Upgrade Required',
               'guard' => 0,
               'predicate' => 0,
            ],
            'pre_post_400' => [
               'state' => 'Rejected',
               'line' => 'HTTP/1.1 400 Bad Request',
               'guard' => 0,
               'predicate' => 0,
            ],
         ],
         description: 'Handshake enforces origins BEFORE guards and HandshakeRequested, refusing unlisted/empty/opaque/malformed/repeated Origins with 403 and admitting listed or absent Origins: ' . json_encode($Evidence['order'])
      );
      yield assert(
         assertion: $Evidence['warnings'] === [
            'guards_no_origins_w1' => [1, 'Warning', true],
            'guards_no_origins_w2' => [1, 'Warning', true],
            'guards_with_origins' => [0, null, false],
            'no_guards_no_origins' => [0, null, false],
            'no_guards_with_origins' => [0, null, false],
         ],
         description: 'WS_Server_CLI::booting() logs one startup warning when Guards is set with empty origins (for 1 worker and many) and stays silent otherwise: ' . json_encode($Evidence['warnings'])
      );
      yield assert(
         assertion: $Evidence['reconfigure'] === 'skipped'
            || $Evidence['reconfigure'] === [
               'first' => ['https://first.example:443'],
               'firstGuards' => 1,
               'reset' => [],
               'resetGuards' => 0,
               'second' => ['https://second.example:8443'],
               'secondGuards' => 1,
               'fresh' => [],
               'freshGuards' => 0,
            ],
         description: 'WS_Server_CLI::configure() and fresh WS_Server_CLI instances cleanly reset Handshake::$origins and Handshake::$Guards without leaking across reconfigurations: ' . json_encode($Evidence['reconfigure'])
      );
   }
);
