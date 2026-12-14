<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI;


use const SIG_BLOCK;
use const SIG_SETMASK;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use const STREAM_CLIENT_CONNECT;
use const STREAM_CRYPTO_METHOD_TLS_CLIENT;
use const STREAM_CRYPTO_METHOD_TLS_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use const WNOHANG;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function assert;
use function bin2hex;
use function chmod;
use function constant;
use function count;
use function defined;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getmypid;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function is_string;
use function microtime;
use function mkdir;
use function pcntl_sigprocmask;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function random_bytes;
use function rmdir;
use function scandir;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_context_create;
use function stream_context_get_options;
use function stream_context_set_options;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use function usleep;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use Throwable;

use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client\Challenges;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2_Only;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;


/**
 * Multi-listener `HTTP_Server_CLI` unit and cross-listener security invariants:
 * - `adopt()` mixed 4-listener topology (plain Auto, TLS HTTP1, TLS Auto, plain HTTP2)
 *   and all-HTTP2 multi-listener topology;
 * - `AutoTLS` HTTP-01 port collision on an extra listener, secondary-listener
 *   `exchange()` (preserving per-listener ALPN and leaving plain/manual listeners
 *   untouched) and `answer()` redirecting to the AutoTLS listener's port;
 * - `booting()` `maxConnectionBodySize` warning when any extra listener uses HTTP/2;
 * - `Decoder_` L1 cache partitioning between cleartext (`$inputs`) and TLS
 *   (`$encrypted`) enforcing RFC 9110 §7.4 absolute-form scheme parity;
 * - per-listener h2c prior-knowledge isolation (`HTTP1` listener rejects preface
 *   while `Auto` listener upgrades in the same worker);
 * - `Cache::compose()` partitioning route cache keys by `$Request->scheme`.
 */
return new Test(
   description: 'HTTP_Server_CLI: multi-listener adopt(), AutoTLS, booting(), L1 plain/TLS isolation, h2c isolation and Cache scheme key',
   test: function () {
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldTap = Logger::$Tap;
      $oldMaxBody = Request::$maxBodySize;

      $Sockets = [];
      $Connections = [];
      $tempDirs = [];
      $tempFiles = [];

      $StopHelper = static function (int $helperPid): void {
         if ($helperPid <= 1) {
            return;
         }
         @posix_kill($helperPid, SIGTERM);
         $deadline = microtime(true) + 2.0;
         $reaped = 0;
         while (microtime(true) < $deadline) {
            $reaped = @pcntl_waitpid($helperPid, $st, WNOHANG);
            if ($reaped === $helperPid || $reaped === -1) {
               return;
            }
            usleep(20_000);
         }
         @posix_kill($helperPid, SIGKILL);
         @pcntl_waitpid($helperPid, $st);
      };

      try {
         // # 1) adopt() mixed 4-listener HttpArena topology + Stringable alpn_protocols HTTP1 stripping
         $StringableAlpn = new class implements Stringable {
            public function __toString (): string
            {
               return 'h2,http/1.1';
            }
         };
         $Server = new HTTP_Server_CLI(Mode: Modes::Test);
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 8080,
            workers: 2,
            protocols: Protocols::Auto,
            Listeners: [
               new Listener(port: 8081, secure: ['local_cert' => '/dev/null', 'alpn_protocols' => $StringableAlpn], protocols: Protocols::HTTP1),
               new Listener(port: 8443, secure: ['local_cert' => '/dev/null'], protocols: Protocols::Auto),
               new Listener(port: 8082, protocols: Protocols::HTTP2),
            ]
         ));

         /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $listeners */
         $listeners = new ReflectionProperty(TCP_Server_CLI::class, 'listeners')->getValue($Server);
         $Annotate = new ReflectionMethod(HTTP_Server_CLI::class, 'annotate');

         yield assert(
            assertion: count($listeners) === 4
               && $listeners[0]['scheme'] === 'http' && $listeners[0]['secure'] === null
               && $listeners[1]['scheme'] === 'https'
               && ($listeners[1]['secure']['verify_peer'] ?? null) === false
               && ($listeners[1]['secure']['alpn_protocols'] ?? null) === 'http/1.1'
               && $listeners[2]['scheme'] === 'https'
               && ($listeners[2]['secure']['verify_peer'] ?? null) === false
               && ($listeners[2]['secure']['alpn_protocols'] ?? null) === 'h2,http/1.1'
               && $listeners[3]['scheme'] === 'http' && $listeners[3]['secure'] === null
               && TCP_Server_CLI::$Decoder instanceof Decoder_
               && isSet(TCP_Server_CLI::$Decoders[0]) === false
               && isSet(TCP_Server_CLI::$Decoders[1]) === false
               && isSet(TCP_Server_CLI::$Decoders[2]) === false
               && (TCP_Server_CLI::$Decoders[3] ?? null) instanceof Decoder_HTTP2_Only
               && (TCP_Server_CLI::$ListenerProtocols[0] ?? null) === []
               && (TCP_Server_CLI::$ListenerProtocols[1] ?? null) === []
               && isSet(TCP_Server_CLI::$ListenerProtocols[2]['h2'])
               && (TCP_Server_CLI::$ListenerProtocols[3] ?? null) === []
               && HTTP_Server_CLI::$modes === [
                  0 => Protocols::Auto,
                  1 => Protocols::HTTP1,
                  2 => Protocols::Auto,
                  3 => Protocols::HTTP2,
               ]
               && $Annotate->invoke($Server, 0) === ''
               && $Annotate->invoke($Server, 1) === ' [HTTP/1.1]'
               && $Annotate->invoke($Server, 2) === ''
               && $Annotate->invoke($Server, 3) === ' [HTTP/2]',
            description: 'adopt() wires per-listener schemes, safe TLS defaults, Stringable HTTP1 ALPN stripping, entry decoders, protocol modes and annotations across 4 mixed listeners'
         );

         // # 2) All-HTTP2 multi-listener uses Decoder_HTTP2_Only directly
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 8082,
            workers: 1,
            protocols: Protocols::HTTP2,
            Listeners: [
               new Listener(port: 8443, secure: ['local_cert' => '/dev/null'], protocols: Protocols::HTTP2),
            ]
         ));
         yield assert(
            assertion: TCP_Server_CLI::$Decoder instanceof Decoder_HTTP2_Only
               && TCP_Server_CLI::$Decoders === []
               && isSet(TCP_Server_CLI::$ListenerProtocols[1]['h2']),
            description: 'all-HTTP2 multi-listener installs Decoder_HTTP2_Only on Server::$Decoder and h2 ALPN on TLS listener'
         );

         // # 3) AutoTLS HTTP-01 port collision on an EXTRA listener throws RuntimeException
         $tempDir = sys_get_temp_dir() . '/bootgly-http-ml-autotls-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
         mkdir($tempDir, 0700, true);
         $tempDirs[] = $tempDir;
         $AutoTLS = new AutoTLS(domains: ['ml.test'], email: 'ml@ml.test', path: $tempDir, port: 8080);
         $AutoTLS->forge();

         $collisionError = null;
         try {
            $Server->configure(new Configs(
               host: '127.0.0.1',
               port: 8080,
               workers: 1,
               Listeners: [new Listener(port: 8443, AutoTLS: $AutoTLS)]
            ));
         }
         catch (RuntimeException $Exception) {
            $collisionError = $Exception->getMessage();
         }
         yield assert(
            assertion: $collisionError !== null && str_contains($collisionError, 'HTTP-01'),
            description: 'AutoTLS on secondary listener rejects HTTP-01 validation port colliding with primary listener'
         );

         // # 4) Secondary AutoTLS shared across 2 listeners + manual TLS listener + plain primary:
         //      non-vacuous exchange() (master & worker), atomic rollback, L8 ALPN strip, and answer()
         $AutoTLS2 = new AutoTLS(
            domains: ['ml.test'],
            email: 'ml@ml.test',
            path: $tempDir,
            port: 8079,
            options: ['alpn_protocols' => 'h2,http/1.1', 'verify_peer' => false]
         );
         $AutoTLS2->forge();
         $AutoServer = new HTTP_Server_CLI(Mode: Modes::Test);
         $AutoServer->configure(new Configs(
            host: '127.0.0.1',
            port: 8080,
            workers: 1,
            Listeners: [
               new Listener(port: 8443, AutoTLS: $AutoTLS2, protocols: Protocols::Auto),
               new Listener(port: 8444, AutoTLS: $AutoTLS2, protocols: Protocols::HTTP1),
               new Listener(port: 8445, secure: ['local_cert' => '/manual/untouched.pem', 'verify_peer' => false]),
            ]
         ));

         $ListenersProp = new ReflectionProperty(TCP_Server_CLI::class, 'listeners');
         $CredsProp = new ReflectionProperty(TCP_Server_CLI::class, 'credentials');
         $CredProp = new ReflectionProperty(TCP_Server_CLI::class, 'credential');
         $SecureProp = new ReflectionProperty(TCP_Server_CLI::class, 'secure');
         $ExchangeMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'exchange');
         $ReplaceMethod = new ReflectionMethod(TCP_Server_CLI::class, 'replace');
         $RotateMethod = new ReflectionMethod(TCP_Server_CLI::class, 'rotate');
         $ComposeMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'compose');

         /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $beforeListeners */
         $beforeListeners = $ListenersProp->getValue($AutoServer);
         $beforeCert1 = $beforeListeners[1]['secure']['local_cert'] ?? null;
         $beforeCert2 = $beforeListeners[2]['secure']['local_cert'] ?? null;
         $beforeCreds = $CredsProp->getValue($AutoServer);

         // @ Verify exchange() preserves a pre-blocked SIGUSR2 mask via SIG_SETMASK (never SIG_UNBLOCK)
         $maskPreserved = true;
         if (function_exists('pcntl_sigprocmask')) {
            $savedSigMask = [];
            pcntl_sigprocmask(SIG_BLOCK, [SIGUSR2], $savedSigMask);
            try {
               $exchanged = $ExchangeMethod->invoke($AutoServer);
               $afterMask = [];
               pcntl_sigprocmask(SIG_BLOCK, [SIGUSR2], $afterMask);
               $maskPreserved = in_array(SIGUSR2, $afterMask, true);
            }
            finally {
               pcntl_sigprocmask(SIG_SETMASK, $savedSigMask);
            }
         }
         else {
            $exchanged = $ExchangeMethod->invoke($AutoServer);
         }

         /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $autoListeners */
         $autoListeners = $ListenersProp->getValue($AutoServer);
         /** @var array<int,array{directory:string,files:array<int,string>,handles:array<int,resource>,owner:int}> $afterCreds */
         $afterCreds = $CredsProp->getValue($AutoServer);
         $sealedCert1 = $autoListeners[1]['secure']['local_cert'] ?? null;
         $sealedCert2 = $autoListeners[2]['secure']['local_cert'] ?? null;
         $sealedDir = $afterCreds[1]['directory'] ?? '';
         $sealedOwnerOk = ($afterCreds[1]['owner'] ?? null) === posix_getpid();
         $sealedCert1Existed = $sealedCert1 !== null && file_exists($sealedCert1);

         // @ Verify compose() also strips `h2` from Stringable `alpn_protocols` under Protocols::HTTP1
         $AutoStringable = new AutoTLS(
            domains: ['ml.test'],
            email: 'ml@ml.test',
            path: $tempDir,
            port: 8097,
            options: ['alpn_protocols' => $StringableAlpn]
         );
         $ComposeSnap = $AutoTLS2->snapshot();
         $composedStringable = $ComposeSnap !== null
            ? $ComposeMethod->invoke($AutoServer, $AutoStringable, $ComposeSnap, 2)
            : [];
         $composeStringableOk = ($composedStringable['alpn_protocols'] ?? null) === 'http/1.1';

         // @ Atomic rollback & security guards on replace() and install():
         //   (a) mismatched second listener fails closed without mutating listener 1 or deleting $sealedDir;
         //   (b) separate non-short-circuiting checks for null-cert mismatch ($hashes=null), passphrase mismatch,
         //       non-string local_cert, local_pk-without-local_cert (both multi-listener and 1-listener/install),
         //       Stringable local_cert on 1-listener replace(), and install() $hashes!==null guard;
         //   (c) sibling with invalid SSL ciphers option fails probe before mutating live bound sockets;
         //   (d) bound worker with missing target socket fails closed for BOTH 2-listener and 1-listener replace();
         //   (e) combined-PEM seal() overwrites stale split local_pk, options-only swap() refuses without mutating
         //       live TLS context, and revert() restores real OpenSSL defaults + combined-PEM/Stringable local_pk.
         $StringableCertPath = new class ((string) $sealedCert1) implements Stringable {
            private string $path;
            public function __construct (string $path) { $this->path = $path; }
            public function __toString (): string { return $this->path; }
         };
         $badAtomic = $ReplaceMethod->invoke($AutoServer, [
            1 => $autoListeners[1]['secure'],
            2 => ['local_cert' => '/nonexistent/mismatch.pem', 'local_pk' => '/nonexistent/mismatch.key']
         ]);
         $badMissingFirstCertNullHash = $ReplaceMethod->invoke($AutoServer, [
            1 => ['verify_peer' => false],
            2 => $autoListeners[1]['secure']
         ], null);
         $badPassphraseMismatch = $ReplaceMethod->invoke($AutoServer, [
            1 => $autoListeners[1]['secure'],
            2 => $autoListeners[2]['secure'] + ['passphrase' => 'mismatch']
         ], null);
         $badNonStringMulti = $ReplaceMethod->invoke($AutoServer, [
            1 => ['local_cert' => 123, 'verify_peer' => false],
            2 => ['local_cert' => 123, 'verify_peer' => false]
         ], null);
         $badKeyOnlyMulti = $ReplaceMethod->invoke($AutoServer, [
            1 => ['local_pk' => '/nonexistent/key.pem'],
            2 => ['local_pk' => '/nonexistent/key.pem']
         ], null);
         $badStringableSingle = $ReplaceMethod->invoke($AutoServer, [
            1 => ['local_cert' => $StringableCertPath, 'verify_peer' => false]
         ], null);
         $badKeyOnlySingle = $ReplaceMethod->invoke($AutoServer, [
            1 => ['local_pk' => '/nonexistent/key.pem']
         ], null);
         $badInstallHashesNoCert = $RotateMethod->invoke(
            $AutoServer,
            1,
            ['verify_peer' => false],
            ['certificate' => str_repeat('0', 64), 'key' => str_repeat('0', 64)]
         );
         $badReplaceHashesNoCert = $ReplaceMethod->invoke(
            $AutoServer,
            [1 => ['verify_peer' => false], 2 => ['verify_peer' => false]],
            ['certificate' => str_repeat('0', 64), 'key' => str_repeat('0', 64)]
         );
         // Unbound TLS master rejects cert-less options-only swap() & multi-listener replace() without wiping local_cert or $sealedDir
         $badUnboundOptionsSingle = $AutoServer->swap(['ciphers' => 'HIGH']);
         $badUnboundOptionsMulti = $ReplaceMethod->invoke($AutoServer, [
            1 => ['ciphers' => 'HIGH'],
            2 => ['ciphers' => 'HIGH']
         ]);
         $afterFailedListeners = $ListenersProp->getValue($AutoServer);
         $atomicPreserved = $badAtomic === false
            && $badMissingFirstCertNullHash === false
            && $badPassphraseMismatch === false
            && $badNonStringMulti === false
            && $badKeyOnlyMulti === false
            && $badStringableSingle === false
            && $badKeyOnlySingle === false
            && $badInstallHashesNoCert === false
            && $badReplaceHashesNoCert === false
            && $badUnboundOptionsSingle === false
            && $badUnboundOptionsMulti === false
            && ($afterFailedListeners[1]['secure']['local_cert'] ?? null) === $sealedCert1
            && ($afterFailedListeners[2]['secure']['local_cert'] ?? null) === $sealedCert2
            && $sealedDir !== '' && is_dir($sealedDir);

         // @ Worker-side (`level = child`) live socket rotation on BOTH shared AutoTLS listeners
         $Sock1 = stream_socket_server('tcp://127.0.0.1:0', $c1, $m1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([]));
         $Sock2 = stream_socket_server('tcp://127.0.0.1:0', $c2, $m2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([]));
         if ($Sock1 === false || $Sock2 === false) {
            throw new RuntimeException('Could not bind worker AutoTLS test sockets.');
         }
         $Sockets[] = $Sock1;
         $Sockets[] = $Sock2;

         // (d) Missing socket 2 in bound worker fails closed for BOTH 2-listener and 1-listener replace() without mutating Sock1
         $SocketsProp = new ReflectionProperty(TCP_Server_CLI::class, 'Sockets');
         $SocketsProp->setValue($AutoServer, [1 => $Sock1]);
         $missingBoundRejected = $ReplaceMethod->invoke($AutoServer, [
            1 => $autoListeners[1]['secure'],
            2 => $autoListeners[2]['secure']
         ]) === false
            && $ReplaceMethod->invoke($AutoServer, [
               2 => $autoListeners[2]['secure']
            ]) === false
            && (stream_context_get_options($Sock1)['ssl'] ?? []) === [];

         // (c) Sibling invalid SSL ciphers fails probe on bound worker before mutating Sock1 or Sock2,
         //     and options-only replace() on bound plain sockets fails closed without flipping listening[*]['secure'] to true
         $SocketsProp->setValue($AutoServer, [1 => $Sock1, 2 => $Sock2]);
         $ListeningProp = new ReflectionProperty(TCP_Server_CLI::class, 'listening');
         $ListeningProp->setValue($AutoServer, [
            (int) $Sock1 => ['index' => 1, 'secure' => false],
            (int) $Sock2 => ['index' => 2, 'secure' => false],
         ]);
         $badSiblingCipherBound = $ReplaceMethod->invoke($AutoServer, [
            1 => $autoListeners[1]['secure'],
            2 => $autoListeners[2]['secure'] + ['ciphers' => 'INVALID_NONEXISTENT_CIPHER_R2M1']
         ]) === false
            && $ReplaceMethod->invoke($AutoServer, [
               1 => ['verify_peer' => false],
               2 => ['verify_peer' => false]
            ]) === false
            && ($ListeningProp->getValue($AutoServer)[(int) $Sock1]['secure'] ?? true) === false
            && ($ListeningProp->getValue($AutoServer)[(int) $Sock2]['secure'] ?? true) === false
            && (stream_context_get_options($Sock1)['ssl'] ?? []) === []
            && (stream_context_get_options($Sock2)['ssl'] ?? []) === [];

         // (e) Combined-PEM seal() overwrites stale split local_pk, options-only swap() fails without mutating TLS socket,
         //     and revert() restores real OpenSSL defaults (never writing null for ciphers/verify_peer/security_level/dh_param)
         $combinedPemPath = "{$tempDir}combined.pem";
         $certPemBytes = (string) file_get_contents((string) $sealedCert1);
         $keyPemBytes = (string) file_get_contents((string) ($autoListeners[1]['secure']['local_pk'] ?? $sealedCert1));
         file_put_contents($combinedPemPath, "{$certPemBytes}\n{$keyPemBytes}");
         $tempFiles[] = $combinedPemPath;

         $CombinedSock = stream_socket_server('tcp://127.0.0.1:0', $cc, $cm, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([
            'ssl' => [
               'local_cert' => (string) $sealedCert1,
               'local_pk' => (string) ($autoListeners[1]['secure']['local_pk'] ?? $sealedCert1),
               'verify_peer' => false
            ]
         ]));
         if ($CombinedSock === false) {
            throw new RuntimeException('Could not bind combined-PEM test socket.');
         }
         $Sockets[] = $CombinedSock;
         $CombinedServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($CombinedServer, $CombinedSock);
         $SocketsProp->setValue($CombinedServer, [0 => $CombinedSock]);
         $combinedSwapped = $CombinedServer->swap(['local_cert' => $combinedPemPath, 'verify_peer' => false]);
         $combinedSSL = stream_context_get_options($CombinedSock)['ssl'] ?? [];
         $combinedPinnedPk = $combinedSwapped
            && is_string($combinedSSL['local_cert'] ?? null)
            && ($combinedSSL['local_pk'] ?? null) === $combinedSSL['local_cert'];
         // Options-only swap() on already-TLS socket refuses BEFORE mutating live context
         $optionsOnlyRejected = $CombinedServer->swap(['ciphers' => 'HIGH', 'verify_peer' => true, 'security_level' => 2]) === false
            && (stream_context_get_options($CombinedSock)['ssl'] ?? []) === $combinedSSL;

         // Direct revert() checks: combined-PEM + Stringable local_cert pinning + OpenSSL safe defaults + live handshake
         $RevertMethod = new ReflectionMethod(TCP_Server_CLI::class, 'revert');
         $StringableOldCombined = new class ($combinedPemPath) implements Stringable {
            private string $path;
            public function __construct (string $path) { $this->path = $path; }
            public function __toString (): string { return $this->path; }
         };
         $RevertSock = stream_socket_server('tcp://127.0.0.1:0', $rc, $rm, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([]));
         if ($RevertSock === false) {
            throw new RuntimeException('Could not bind revert test socket.');
         }
         $Sockets[] = $RevertSock;
         $appliedEvil = [
            'local_cert' => '/tmp/deleted-cert.pem',
            'local_pk' => '/tmp/deleted-key.pem',
            'alpn_protocols' => 'h2',
            'passphrase' => 'leaked-secret',
            'ciphers' => 'HIGH',
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => true,
            'capath' => '/tmp/deleted-capath',
            'cafile' => '/tmp/deleted-ca.pem',
            'crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER,
            'security_level' => 2,
            'dh_param' => '/tmp/deleted-dh.pem',
            'SNI_server_certs' => ['a.test' => '/tmp/deleted.pem'],
            'peer_fingerprint' => '00'
         ];
         stream_context_set_options($RevertSock, ['ssl' => $appliedEvil]);
         $RevertMethod->invoke(null, $RevertSock, [], $appliedEvil);
         $revertedEmpty = stream_context_get_options($RevertSock)['ssl'] ?? [];
         $expectedDefaultCiphers = defined('OPENSSL_DEFAULT_STREAM_CIPHERS')
            ? (string) constant('OPENSSL_DEFAULT_STREAM_CIPHERS')
            : 'DEFAULT';
         $revertDefaultsOk = ($revertedEmpty['local_cert'] ?? null) === ''
            && ($revertedEmpty['local_pk'] ?? null) === ''
            && ($revertedEmpty['alpn_protocols'] ?? null) === ''
            && ($revertedEmpty['passphrase'] ?? null) === ''
            && ($revertedEmpty['ciphers'] ?? null) === $expectedDefaultCiphers
            && ($revertedEmpty['verify_peer'] ?? null) === false
            && ($revertedEmpty['verify_peer_name'] ?? null) === false
            && ($revertedEmpty['allow_self_signed'] ?? null) === false
            && array_key_exists('capath', $revertedEmpty) && $revertedEmpty['capath'] === null
            && ($revertedEmpty['cafile'] ?? null) === '/tmp/deleted-ca.pem'
            && ($revertedEmpty['crypto_method'] ?? null) === STREAM_CRYPTO_METHOD_TLS_SERVER
            && ($revertedEmpty['security_level'] ?? null) === 2
            && ($revertedEmpty['dh_param'] ?? null) === '/tmp/deleted-dh.pem'
            && ($revertedEmpty['SNI_server_certs'] ?? null) === ['a.test' => '/tmp/deleted.pem']
            && ($revertedEmpty['peer_fingerprint'] ?? null) === '00';

         $RunTlsHandshake = static function ($ServerSock, array $clientSsl, bool $twoArg = false): bool {
            $addr = (string) stream_socket_get_name($ServerSock, false);
            $Client = @stream_socket_client(
               "tcp://{$addr}",
               $ec,
               $em,
               1.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => $clientSsl])
            );
            $Srv = @stream_socket_accept($ServerSock, 1.0);
            if (is_resource($Client) === false || is_resource($Srv) === false) {
               is_resource($Client) && fclose($Client);
               is_resource($Srv) && fclose($Srv);

               return false;
            }
            stream_set_blocking($Client, false);
            stream_set_blocking($Srv, false);
            $hsS = 0;
            $hsC = 0;
            $dl = microtime(true) + 1.5;
            while (microtime(true) < $dl && ($hsS !== true || $hsC !== true)) {
               if ($hsS !== true) {
                  $hsS = $twoArg
                     ? @stream_socket_enable_crypto($Srv, true)
                     : @stream_socket_enable_crypto($Srv, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
                  if ($hsS === false) {
                     break;
                  }
               }
               if ($hsC !== true) {
                  $hsC = @stream_socket_enable_crypto($Client, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                  if ($hsC === false) {
                     break;
                  }
               }
               usleep(1_000);
            }
            fclose($Client);
            fclose($Srv);

            return $hsS === true && $hsC === true;
         };

         // Combined-PEM Stringable server omitting verify_peer/verify_peer_name/cafile/crypto_method:
         // rolling back applied verify_peer/verify_peer_name/ciphers/cafile/crypto_method keeps 2-arg & 3-arg TLS working
         $LiveRevertSock = stream_socket_server('tcp://127.0.0.1:0', $lc, $lm, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([
            'ssl' => ['local_cert' => $StringableOldCombined]
         ]));
         if ($LiveRevertSock === false) {
            throw new RuntimeException('Could not bind live revert handshake socket.');
         }
         $Sockets[] = $LiveRevertSock;
         $livePrev = stream_context_get_options($LiveRevertSock)['ssl'] ?? [];
         $liveApplied = [
            'local_cert' => '/tmp/deleted.pem',
            'local_pk' => '/tmp/deleted.key',
            'ciphers' => 'HIGH',
            'verify_peer' => false,
            'verify_peer_name' => false,
            'cafile' => $combinedPemPath,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER
         ];
         stream_context_set_options($LiveRevertSock, ['ssl' => $liveApplied]);
         $RevertMethod->invoke(null, $LiveRevertSock, $livePrev, $liveApplied);
         $liveAfterSSL = stream_context_get_options($LiveRevertSock)['ssl'] ?? [];
         $liveHandshakeOk = $RunTlsHandshake($LiveRevertSock, ['verify_peer' => false, 'verify_peer_name' => false], false)
            && $RunTlsHandshake($LiveRevertSock, ['verify_peer' => false, 'verify_peer_name' => false], true);

         // mTLS server (verify_peer => true, allow_self_signed => true; omitting verify_peer_name & cafile):
         // rolling back applied verify_peer => false, verify_peer_name => false & cafile preserves verify_peer => true
         // (accepting cert-bearing client while rejecting cert-less client)
         $MtlsRevertSock = stream_socket_server('tcp://127.0.0.1:0', $mc, $mm, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([
            'ssl' => ['local_cert' => $combinedPemPath, 'verify_peer' => true, 'allow_self_signed' => true]
         ]));
         if ($MtlsRevertSock === false) {
            throw new RuntimeException('Could not bind mTLS revert handshake socket.');
         }
         $Sockets[] = $MtlsRevertSock;
         $mtlsPrev = stream_context_get_options($MtlsRevertSock)['ssl'] ?? [];
         $mtlsApplied = [
            'local_cert' => '/tmp/deleted.pem',
            'local_pk' => '/tmp/deleted.key',
            'verify_peer' => false,
            'verify_peer_name' => false,
            'cafile' => $combinedPemPath
         ];
         stream_context_set_options($MtlsRevertSock, ['ssl' => $mtlsApplied]);
         $RevertMethod->invoke(null, $MtlsRevertSock, $mtlsPrev, $mtlsApplied);
         $mtlsAfterSSL = stream_context_get_options($MtlsRevertSock)['ssl'] ?? [];
         $mtlsHandshakeOk = ($mtlsAfterSSL['verify_peer'] ?? null) === true
            && $RunTlsHandshake($MtlsRevertSock, [
               'verify_peer' => false,
               'verify_peer_name' => false,
               'local_cert' => $combinedPemPath,
               'local_pk' => $combinedPemPath
            ]) === true
            && $RunTlsHandshake($MtlsRevertSock, [
               'verify_peer' => false,
               'verify_peer_name' => false
            ]) === false;

         $revertWiped = $revertDefaultsOk
            && ($liveAfterSSL['local_pk'] ?? null) === $combinedPemPath
            && ($liveAfterSSL['ciphers'] ?? null) === $expectedDefaultCiphers
            && ($liveAfterSSL['verify_peer'] ?? null) === false
            && ($liveAfterSSL['verify_peer_name'] ?? null) === false
            && $liveHandshakeOk
            && $mtlsHandshakeOk;
         $combinedCredDir = $CredProp->getValue($CombinedServer)['directory'] ?? '';
         if ($combinedCredDir !== '') {
            $tempDirs[] = $combinedCredDir;
         }
         unset($CombinedServer);

         $SocketsProp->setValue($AutoServer, [1 => $Sock1, 2 => $Sock2]);
         $WorkerSnap = $AutoTLS2->snapshot();
         if ($WorkerSnap !== null) {
            $AutoTLS2->Swaps->request($WorkerSnap);
         }
         $MasterProp = new ReflectionProperty(Process::class, 'master');
         $savedMaster = $MasterProp->getValue($AutoServer->Process);
         $MasterProp->setValue($AutoServer->Process, posix_getppid());
         $workerExchanged = $ExchangeMethod->invoke($AutoServer);
         $sock1SSL = stream_context_get_options($Sock1)['ssl'] ?? [];
         $sock2SSL = stream_context_get_options($Sock2)['ssl'] ?? [];
         $workerListeners = $ListenersProp->getValue($AutoServer);
         // Superseding worker exchange() in the same PID must have deleted the previous $sealedDir (R2-L10)
         $supersededDeleted = $sealedDir !== '' && is_dir($sealedDir) === false;
         $workerOk = $workerExchanged === true
            && $supersededDeleted
            && ($sock1SSL['local_cert'] ?? null) === ($workerListeners[1]['secure']['local_cert'] ?? null)
            && ($sock2SSL['local_cert'] ?? null) === ($workerListeners[2]['secure']['local_cert'] ?? null)
            && ($sock1SSL['local_cert'] ?? null) === ($sock2SSL['local_cert'] ?? null)
            && ($sock1SSL['alpn_protocols'] ?? null) === 'h2,http/1.1'
            && ($sock2SSL['alpn_protocols'] ?? null) === 'http/1.1';
         // Multi-listener options-only replace() on live bound TLS sockets refuses without mutating Sock1 or Sock2
         $optionsOnlyMultiRejected = $ReplaceMethod->invoke($AutoServer, [
            1 => ['ciphers' => 'HIGH', 'verify_peer' => true, 'security_level' => 2],
            2 => ['ciphers' => 'HIGH', 'verify_peer' => true, 'security_level' => 2]
         ]) === false
            && (stream_context_get_options($Sock1)['ssl'] ?? []) === $sock1SSL
            && (stream_context_get_options($Sock2)['ssl'] ?? []) === $sock2SSL;
         $MasterProp->setValue($AutoServer->Process, $savedMaster);

         // Also verify forget() clears $credentials without deleting the live directory
         $liveCreds = $CredsProp->getValue($AutoServer);
         $liveDir = $liveCreds[1]['directory'] ?? '';
         new ReflectionMethod(TCP_Server_CLI::class, 'forget')->invoke($AutoServer);
         $forgetOk = $CredsProp->getValue($AutoServer) === []
            && $CredProp->getValue($AutoServer) === null
            && $liveDir !== '' && is_dir($liveDir);
         if ($liveDir !== '') {
            $tempDirs[] = $liveDir;
         }

         /** @var string $redirect */
         $redirect = new ReflectionMethod(HTTP_Server_CLI::class, 'answer')->invoke(
            $AutoServer,
            "GET /hello HTTP/1.1\r\nHost: ml.test\r\n\r\n"
         );
         $AutoTLS2->retire();
         $AutoTLS->retire();

         yield assert(
            assertion: $exchanged === true
               && $maskPreserved
               && $beforeCreds === []
               && $sealedOwnerOk
               && $sealedCert1 !== null && $sealedCert1 !== $beforeCert1 && $sealedCert1Existed
               && $sealedCert2 !== null && $sealedCert2 !== $beforeCert2
               && $sealedCert1 === $sealedCert2
               && array_keys($afterCreds) === [1, 2]
               && ($afterCreds[1]['directory'] ?? null) === ($afterCreds[2]['directory'] ?? null)
               && $autoListeners[0]['secure'] === null
               && $SecureProp->getValue($AutoServer) === null
               && $CredProp->getValue($AutoServer) === null
               && ($autoListeners[1]['secure']['alpn_protocols'] ?? null) === 'h2,http/1.1'
               && ($autoListeners[2]['secure']['alpn_protocols'] ?? null) === 'http/1.1'
               && ($autoListeners[3]['secure']['local_cert'] ?? null) === '/manual/untouched.pem'
               && $composeStringableOk
               && $atomicPreserved
               && $missingBoundRejected
               && $badSiblingCipherBound
               && $combinedPinnedPk
               && $optionsOnlyRejected
               && $optionsOnlyMultiRejected
               && $revertWiped
               && $workerOk
               && $forgetOk
               && str_contains($redirect, "Location: https://ml.test:8443/hello\r\n"),
            description: 'Secondary shared AutoTLS exchange() preserves signal masks, seals/probes once with owner PID, rolls back/reverts cleanly, strips h2 on HTTP1, deletes superseded dirs, and redirects to AutoTLS port'
         );

         // # 4b) HTTP_Server_CLI::bind() binds HTTP-01 gate to the AutoTLS listener's host, formats bracketed IPv6, and promotes mixed IPv6 + 0.0.0.0 to ::
         $tempDirBind = sys_get_temp_dir() . '/bootgly-http-ml-bind-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
         mkdir($tempDirBind, 0700, true);
         $tempDirs[] = $tempDirBind;
         $BindMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'bind');
         $GateProp = new ReflectionProperty(HTTP_Server_CLI::class, 'Gate');
         $HelperProp = new ReflectionProperty(HTTP_Server_CLI::class, 'helper');

         $secondaryHostOk = true;
         $boundGateName = 'skipped-no-127.0.0.2';
         $ProbeLoopback2 = @stream_socket_server('tcp://127.0.0.2:0');
         if (is_resource($ProbeLoopback2)) {
            fclose($ProbeLoopback2);
            $BlockGate = stream_socket_server(
               'tcp://127.0.0.1:0',
               $ec,
               $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(['socket' => ['so_reuseport' => false]])
            );
            if ($BlockGate === false) {
               throw new RuntimeException('Could not bind 127.0.0.1 gate blocker.');
            }
            $Sockets[] = $BlockGate;
            $blockName = (string) stream_socket_get_name($BlockGate, false);
            $gatePort = (int) substr($blockName, (int) strrpos($blockName, ':') + 1);

            $AutoBind = new AutoTLS(domains: ['ml-bind.test'], email: 'bind@ml.test', path: $tempDirBind, port: $gatePort);
            $AutoBind->forge();
            $BindServer = new HTTP_Server_CLI(Mode: Modes::Test);
            $BindServer->configure(new Configs(
               host: '127.0.0.1',
               port: 8080,
               workers: 1,
               Listeners: [new Listener(host: '127.0.0.2', port: 8443, AutoTLS: $AutoBind)]
            ));
            try {
               $boundSecondaryHost = $BindMethod->invoke($BindServer) === true;
               $GateSock = $GateProp->getValue($BindServer);
               $boundGateName = '';
               if (is_resource($GateSock)) {
                  $boundGateName = (string) stream_socket_get_name($GateSock, false);
                  fclose($GateSock);
                  $GateProp->setValue($BindServer, null);
               }
               $secondaryHostOk = $boundSecondaryHost && $boundGateName === "127.0.0.2:{$gatePort}";
            }
            finally {
               $StopHelper((int) $HelperProp->getValue($BindServer));
               $AutoBind->retire();
            }
         }

         // Also verify bracketed IPv6 literal `[::1]` and mixed IPv6 + 0.0.0.0 promotion to `::` when IPv6 loopback is available
         $v6Ok = true;
         $mixedV6Ok = true;
         $ProbeV6 = @stream_socket_server('tcp://[::1]:0');
         if (is_resource($ProbeV6)) {
            $v6Name = (string) stream_socket_get_name($ProbeV6, false);
            $v6GatePort = (int) substr($v6Name, (int) strrpos($v6Name, ':') + 1);
            fclose($ProbeV6);

            $AutoV6 = new AutoTLS(domains: ['ml-v6.test'], email: 'v6@ml.test', path: $tempDirBind, port: $v6GatePort);
            $AutoV6->forge();
            $BindV6 = new HTTP_Server_CLI(Mode: Modes::Test);
            $BindV6->configure(new Configs(
               host: '[::1]',
               port: 8443,
               workers: 1,
               AutoTLS: $AutoV6
            ));
            try {
               $v6Bound = $BindMethod->invoke($BindV6) === true;
               $GateV6 = $GateProp->getValue($BindV6);
               $v6Ok = $v6Bound && is_resource($GateV6);
               if (is_resource($GateV6)) {
                  fclose($GateV6);
                  $GateProp->setValue($BindV6, null);
               }
            }
            finally {
               $StopHelper((int) $HelperProp->getValue($BindV6));
               $AutoV6->retire();
            }

            // Mixed IPv6 + 0.0.0.0 shared AutoTLS promotes gate host to dual-stack `::`
            $ProbeAny6 = @stream_socket_server('tcp://[::]:0');
            if (is_resource($ProbeAny6)) {
               $any6Name = (string) stream_socket_get_name($ProbeAny6, false);
               $any6Port = (int) substr($any6Name, (int) strrpos($any6Name, ':') + 1);
               fclose($ProbeAny6);

               $AutoMixed = new AutoTLS(domains: ['ml-mix.test'], email: 'mix@ml.test', path: $tempDirBind, port: $any6Port);
               $AutoMixed->forge();
               $BindMixed = new HTTP_Server_CLI(Mode: Modes::Test);
               $BindMixed->configure(new Configs(
                  host: '::1',
                  port: 8443,
                  workers: 1,
                  AutoTLS: $AutoMixed,
                  Listeners: [new Listener(host: '0.0.0.0', port: 8444, AutoTLS: $AutoMixed)]
               ));
               try {
                  $mixedBound = $BindMethod->invoke($BindMixed) === true;
                  $GateMixed = $GateProp->getValue($BindMixed);
                  $mixedName = is_resource($GateMixed) ? (string) stream_socket_get_name($GateMixed, false) : '';
                  $mixedCtx = is_resource($GateMixed) ? (stream_context_get_options($GateMixed)['socket'] ?? []) : [];
                  $mixedV6Ok = $mixedBound
                     && str_starts_with($mixedName, '[::]:')
                     && ($mixedCtx['ipv6_v6only'] ?? null) === false;
                  if (is_resource($GateMixed)) {
                     fclose($GateMixed);
                     $GateProp->setValue($BindMixed, null);
                  }
               }
               finally {
                  $StopHelper((int) $HelperProp->getValue($BindMixed));
                  $AutoMixed->retire();
               }
            }
         }

         yield assert(
            assertion: $secondaryHostOk && $v6Ok && $mixedV6Ok,
            description: "HTTP_Server_CLI::bind() binds HTTP-01 gate to AutoTLS listener host ({$boundGateName}), formats bracketed IPv6, and promotes mixed IPv6+0.0.0.0 to ::"
         );

         // # 5) booting() emits maxConnectionBodySize warning when ANY extra listener enables HTTP/2
         $messages = [];
         Logger::$Tap = new class ($messages) extends Handler {
            /** @var array<int,string> */
            private array $captured;
            /** @param array<int,string> $messages */
            public function __construct (array &$messages)
            {
               parent::__construct();
               $this->captured = &$messages;
            }
            protected function write (string $formatted, Record $Record): bool
            {
               $this->captured[] = $Record->message;

               return true;
            }
         };
         $BootServer = new HTTP_Server_CLI(Mode: Modes::Test);
         $tempFiles[] = $BootServer->Process->State->pidLockFile . '.downloads';
         $BootServer->on(Events::RequestReceived, static fn (Request $R, Response $Res): Response => $Res(body: 'ok'));
         $BootMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'booting');
         Request::$maxBodySize = Decoder_HTTP2::$maxConnectionBodySize + 1024;

         $BootServer->configure(new Configs(
            host: '127.0.0.1', port: 8080, workers: 1, protocols: Protocols::HTTP1,
            Listeners: [new Listener(port: 8081, protocols: Protocols::HTTP1)]
         ));
         $messages = [];
         $BootMethod->invoke($BootServer);
         $warnAllH1 = false;
         foreach ($messages as $m) {
            if (str_contains($m, 'maxConnectionBodySize')) {
               $warnAllH1 = true;
            }
         }

         $BootServer->configure(new Configs(
            host: '127.0.0.1', port: 8080, workers: 1, protocols: Protocols::HTTP1,
            Listeners: [new Listener(port: 8082, protocols: Protocols::HTTP2)]
         ));
         $messages = [];
         $BootMethod->invoke($BootServer);
         $warnMixedH2 = false;
         foreach ($messages as $m) {
            if (str_contains($m, 'maxConnectionBodySize')) {
               $warnMixedH2 = true;
            }
         }
         yield assert(
            assertion: $warnAllH1 === false && $warnMixedH2 === true,
            description: 'booting() suppresses maxConnectionBodySize warning when all listeners are HTTP1 and emits it when any extra listener uses HTTP/2'
         );

         // # 6) Cross-listener security: Decoder_ L1 plain/TLS isolation (RFC 9110 §7.4)
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         $ConnectionsStore = new Connections($BootServer);
         TCP_Server_CLI::$Event = new Select($ConnectionsStore);
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         SAPI::$Handler = static fn (Request $Request, Response $Response): Response =>
            $Response(body: "scheme={$Request->scheme}");

         $MakeConn = static function (int $listener, bool $encrypted) use (&$Sockets, &$Connections): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open socket pair.');
            }
            [$ServerSocket, $ClientSocket] = $Pair;
            stream_set_blocking($ServerSocket, false);
            stream_set_blocking($ClientSocket, false);
            $Conn = new Connection($ServerSocket, '127.0.0.1', 41141, listener: $listener, secure: false);
            $Conn->encrypted = $encrypted;
            $Sockets[] = $ServerSocket;
            $Sockets[] = $ClientSocket;
            $Connections[] = $Conn;

            return [$ServerSocket, $ClientSocket, $Conn];
         };

         $Decoder = new Decoder_;
         $absHTTP = "GET http://iso.example.test/scheme-parity HTTP/1.1\r\nHost: iso.example.test\r\n\r\n";
         [, , $PlainConn] = $MakeConn(0, false);
         $PkgPlain = new class ($PlainConn) extends TCPPackages {};
         $plainState = $Decoder->decode($PkgPlain, $absHTTP, strlen($absHTTP));
         $PkgPlain->Buffers->release();

         [, , $TLSConn] = $MakeConn(1, true);
         $PkgTLS = new class ($TLSConn) extends TCPPackages {};
         $tlsOnHttpAbs = $Decoder->decode($PkgTLS, $absHTTP, strlen($absHTTP));
         $PkgTLS->Buffers->release();

         $absHTTPS = "GET https://iso.example.test/scheme-parity HTTP/1.1\r\nHost: iso.example.test\r\n\r\n";
         [, , $TLSConn2] = $MakeConn(1, true);
         $PkgTLS2 = new class ($TLSConn2) extends TCPPackages {};
         $tlsState = $Decoder->decode($PkgTLS2, $absHTTPS, strlen($absHTTPS));
         $PkgTLS2->Buffers->release();

         [, , $PlainConn2] = $MakeConn(0, false);
         $PkgPlain2 = new class ($PlainConn2) extends TCPPackages {};
         $plainOnHttpsAbs = $Decoder->decode($PkgPlain2, $absHTTPS, strlen($absHTTPS));
         $PkgPlain2->Buffers->release();

         yield assert(
            assertion: $plainState === States::Complete
               && $tlsOnHttpAbs === States::Rejected
               && $tlsState === States::Complete
               && $plainOnHttpsAbs === States::Rejected,
            description: 'Decoder_ L1 isolates plain and TLS caches so absolute-form scheme parity (RFC 9110 §7.4) is never bypassed across listeners'
         );

         // # 7) Cross-listener security: per-listener h2c isolation (listener 0 = HTTP1, listener 1 = Auto)
         HTTP_Server_CLI::$protocols = Protocols::HTTP1;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$modes = [0 => Protocols::HTTP1, 1 => Protocols::Auto];
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];

         [$S0, $C0, $ConnH1] = $MakeConn(0, false);
         fwrite($C0, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnH1->reading($S0);
         $wire0 = (string) @fread($C0, 4096);

         [$S1, $C1, $ConnAuto] = $MakeConn(1, false);
         fwrite($C1, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnAuto->reading($S1);
         $wire1 = (string) @fread($C1, 4096);

         // Also verify short 'PRI' sniff carry is skipped on HTTP1 listener (0) and taken on Auto listener (1)
         [, , $ConnH1Short] = $MakeConn(0, false);
         $PkgH1Short = new class ($ConnH1Short) extends TCPPackages {};
         $Decoder->decode($PkgH1Short, 'PRI', 3);
         $decodedH1Short = $PkgH1Short->decoded;
         $PkgH1Short->Buffers->release();

         [, , $ConnAutoShort] = $MakeConn(1, false);
         $PkgAutoShort = new class ($ConnAutoShort) extends TCPPackages {};
         $Decoder->decode($PkgAutoShort, 'PRI', 3);
         $decodedAutoShort = $PkgAutoShort->decoded;
         $PkgAutoShort->Buffers->release();

         yield assert(
            assertion: ($ConnH1->Decoder instanceof Decoder_HTTP2) === false
               && str_starts_with($wire0, 'HTTP/1.1 505')
               && $ConnAuto->Decoder instanceof Decoder_HTTP2
               && $ConnAuto->rejected === false
               && $wire1 !== ''
               && $decodedH1Short instanceof Request
               && $decodedAutoShort === null,
            description: 'Per-listener modes block cleartext h2c on HTTP1 listener while allowing it on Auto listener in the same worker'
         );

         // # 8) Cross-listener security: Cache::compose() partitions keys by $Request->scheme
         $URIProp = new ReflectionProperty(Request::class, 'URI');
         $ReqHTTP = new Request;
         $ReqHTTP->method = 'GET';
         $ReqHTTP->scheme = 'http';
         $URIProp->setValue($ReqHTTP, '/cached-page');
         $ReqHTTP->Header->adopt(['host' => 'same.example.test']);

         $ReqHTTPS = new Request;
         $ReqHTTPS->method = 'GET';
         $ReqHTTPS->scheme = 'https';
         $URIProp->setValue($ReqHTTPS, '/cached-page');
         $ReqHTTPS->Header->adopt(['host' => 'same.example.test']);

         $ReqHTTPS2 = clone $ReqHTTPS;

         yield assert(
            assertion: Cache::compose($ReqHTTP) !== Cache::compose($ReqHTTPS)
               && Cache::compose($ReqHTTPS) === Cache::compose($ReqHTTPS2),
            description: 'Cache::compose() isolates http and https route-cache entries for identical host and URI'
         );
      }
      finally {
         $Erase = static function (string $target) use (&$Erase): void {
            if (is_link($target) || is_file($target)) {
               @unlink($target);

               return;
            }
            if (is_dir($target) === false) {
               return;
            }
            @chmod($target, 0700);
            foreach (array_diff((array) scandir($target), ['.', '..']) as $entry) {
               $Erase("{$target}/{$entry}");
            }
            @rmdir($target);
         };
         foreach ($tempDirs as $dir) {
            $Erase($dir);
         }
         Downloads::destroy();
         foreach ($tempFiles as $file) {
            if ($file !== '' && file_exists($file)) {
               @unlink($file);
            }
         }
         foreach ($Connections as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
               // teardown
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }

         Catcher::$Environment = $OldCatcher;
         SAPI::$Environment = $OldEnvironment;
         Logger::$Tap = $OldTap;
         Request::$maxBodySize = $oldMaxBody;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$context = $oldContext ?? [];
         TCP_Server_CLI::$Protocols = $OldProtocols;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         Challenges::configure(null);
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
      }
   }
);
