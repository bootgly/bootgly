<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Atomic\GuardLive;


use const AF_INET;
use const SIG_DFL;
use const SIGALRM;
use const SIGTERM;
use const SO_REUSEADDR;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;
use function assert;
use function count;
use function explode;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function in_array;
use function is_array;
use function is_resource;
use function json_decode;
use function json_encode;
use function microtime;
use function pack;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function posix_kill;
use function preg_match;
use function realpath;
use function socket_accept;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_listen;
use function socket_read;
use function socket_set_nonblock;
use function socket_set_option;
use function socket_write;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_context_create;
use function stream_get_contents;
use function stream_select;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function strrpos;
use function substr;
use function trim;
use function unpack;
use function usleep;
use Closure;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Hop;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;


return new Test(
   description: 'Guard live: all 10 Reasons, single-DNS pinning with Host/SNI, Hop snapshots, peer address (H1/H2/pooled), taint isolation, mixed RRset, retries, batch & streaming cleanup',
   test: function () {
      // ! Helper: fork a multiplexed HTTP/1.1 origin bound to `$bind` (returns port, stop handle, hit counter via pipe)
      $SpawnH1 = static function (string $bind, Closure $Handler, null|array $SSL = null): array {
         $Context = $SSL !== null ? stream_context_create(['ssl' => $SSL]) : stream_context_create();
         $Server = stream_socket_server("tcp://{$bind}:0", $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $Context);
         $Stop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Server !== false && $Stop !== false);
         $name = (string) stream_socket_get_name($Server, false);
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);

         $pid = pcntl_fork();
         assert($pid >= 0);
         if ($pid === 0) {
            fclose($Stop[0]);
            $hits = 0;
            $Peers = [];
            $Buffers = [];
            $deadline = hrtime(true) + 25_000_000_000;
            while (hrtime(true) < $deadline) {
               $Read = [$Server, $Stop[1], ...$Peers];
               $Write = $Except = null;
               if (@stream_select($Read, $Write, $Except, 1, 0) < 1) {
                  continue;
               }
               if (in_array($Stop[1], $Read, true)) {
                  break;
               }
               if (in_array($Server, $Read, true)) {
                  $Peer = @stream_socket_accept($Server, 0);
                  if (is_resource($Peer)) {
                     if ($SSL !== null) {
                        $ok = @stream_socket_enable_crypto(
                           $Peer,
                           true,
                           STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
                        );
                        if ($ok !== true) {
                           @fclose($Peer);
                           $Peer = false;
                        }
                     }
                     if (is_resource($Peer)) {
                        $id = (int) $Peer;
                        $Peers[$id] = $Peer;
                        $Buffers[$id] = '';
                     }
                  }
               }

               foreach ($Read as $Ready) {
                  if ($Ready === $Server || $Ready === $Stop[1]) {
                     continue;
                  }
                  $id = (int) $Ready;
                  if (isSet($Peers[$id]) === false) {
                     continue;
                  }
                  $chunk = @fread($Ready, 8192);
                  if ($chunk === false || $chunk === '') {
                     @fclose($Ready);
                     unset($Peers[$id], $Buffers[$id]);
                     continue;
                  }
                  $Buffers[$id] .= $chunk;
                  if (str_contains($Buffers[$id], "\r\n\r\n") === false) {
                     continue;
                  }
                  $raw = $Buffers[$id];
                  $Buffers[$id] = '';
                  $hits++;
                  [$line] = explode("\r\n", $raw, 2);
                  $parts = explode(' ', $line);
                  $method = $parts[0] ?? 'GET';
                  $target = $parts[1] ?? '/';
                  $hostHeader = preg_match('/^Host:\s*([^\r\n]+)/mi', $raw, $m) === 1 ? $m[1] : '';
                  [$reply, $keepAlive] = $Handler($method, $target, $hostHeader, $raw);
                  @fwrite($Ready, $reply);
                  if ($keepAlive === false) {
                     @fclose($Ready);
                     unset($Peers[$id], $Buffers[$id]);
                  }
               }
            }
            foreach ($Peers as $Peer) {
               @fclose($Peer);
            }
            @fwrite($Stop[1], (string) $hits);
            @fclose($Stop[1]);
            @fclose($Server);
            exit(0);
         }

         fclose($Server);
         fclose($Stop[1]);

         return ['port' => $port, 'pid' => $pid, 'stop' => $Stop[0]];
      };

      $Reap = static function (array &$Server): int {
         $hits = 0;
         if (is_resource($Server['stop'] ?? null)) {
            @fwrite($Server['stop'], '1');
            @stream_socket_shutdown($Server['stop'], STREAM_SHUT_WR);
            $hits = (int) trim((string) @stream_get_contents($Server['stop']));
            @fclose($Server['stop']);
            $Server['stop'] = null;
         }
         if (($Server['pid'] ?? 0) > 0) {
            pcntl_waitpid($Server['pid'], $status);
            $Server['pid'] = 0;
         }

         return $hits;
      };

      // ! Primary origin (127.0.0.1) + secondary internal victim (127.0.0.2) + TLS origin (127.0.0.1)
      $Victim = $SpawnH1('127.0.0.2', static function (string $method, string $target, string $host): array {
         $body = "VICTIM:{$method}:{$target}:{$host}";
         $len = strlen($body);

         return ["HTTP/1.1 200 OK\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}", false];
      });
      $victimPort = $Victim['port'];

      $Origin = $SpawnH1('127.0.0.1', static function (string $method, string $target, string $host) use ($victimPort): array {
         if ($target === '/keep') {
            return ["HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nKEEP", true];
         }
         if ($target === '/same-ka') {
            return ["HTTP/1.1 302 Found\r\nLocation: /landed\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n", true];
         }
         if ($target === '/landed') {
            return ["HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: keep-alive\r\n\r\nLANDED", true];
         }
         if ($target === '/to-victim') {
            return ["HTTP/1.1 307 Temporary Redirect\r\nLocation: http://127.0.0.2:{$victimPort}/secret\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         if ($target === '/to-victim-body') {
            return ["HTTP/1.1 302 Found\r\nLocation: http://127.0.0.2:{$victimPort}/secret\r\nContent-Length: 9\r\nConnection: close\r\n\r\nLEAK-BODY", false];
         }
         if ($target === '/to-userinfo') {
            return ["HTTP/1.1 302 Found\r\nLocation: http://u:p@127.0.0.2:{$victimPort}/x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         if ($target === '/to-ftp') {
            return ["HTTP/1.1 302 Found\r\nLocation: ftp://127.0.0.2:{$victimPort}/x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         if ($target === '/to-long') {
            $long = '/' . str_repeat('a', HTTP_Client_CLI::TARGET_LIMIT);

            return ["HTTP/1.1 302 Found\r\nLocation: {$long}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         if ($target === '/to-obscure') {
            return ["HTTP/1.1 302 Found\r\nLocation: http://2130706433:{$victimPort}/x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         if (str_starts_with($target, '/loop')) {
            $next = (int) substr($target, 5) + 1;

            return ["HTTP/1.1 302 Found\r\nLocation: /loop{$next}\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n", true];
         }
         $body = "OK:{$method}:{$target}:{$host}";
         $len = strlen($body);

         return ["HTTP/1.1 200 OK\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}", false];
      });
      $originPort = $Origin['port'];

      $certFile = (string) realpath(__DIR__ . '/../E2E_SSL/localhost.cert.pem');
      $keyFile = (string) realpath(__DIR__ . '/../E2E_SSL/localhost.key.pem');
      $TLS = $SpawnH1('127.0.0.1', static function (string $method, string $target, string $host) use ($originPort): array {
         if ($target === '/downgrade') {
            return ["HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$originPort}/ok\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", false];
         }
         $body = "TLS:{$host}:{$target}";
         $len = strlen($body);

         return ["HTTP/1.1 200 OK\r\nContent-Length: {$len}\r\nConnection: close\r\n\r\n{$body}", false];
      }, SSL: [
         'local_cert' => $certFile,
         'local_pk' => $keyFile,
         'verify_peer' => false,
      ]);
      $tlsPort = $TLS['port'];

      // ! Helper for Reflection inspection of Streams / idleTracked
      $StreamsProp = new ReflectionProperty(HTTP_Client_CLI::class, 'Streams');
      $IdleProp = new ReflectionProperty(HTTP_Client_CLI::class, 'idleTracked');

      try {
         // @ 1. Reasons::Address — default Guard blocks 127.0.0.1 literal & hostname resolving to 127.0.0.2 with 0 hits and 0 retries
         $dnsCalls = 0;
         $C1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C1->timeout = 2;
         $C1->connectTimeout = 1;
         $C1->maxRetries = 3;
         $C1->retryDelay = 0.01;
         $C1->Guard = new Guard(ports: []);
         $C1->Resolution = static function (string $host) use (&$dnsCalls): array {
            $dnsCalls++;

            return ['127.0.0.2'];
         };
         $C1->configure(new Configs(host: '127.0.0.2', port: $victimPort));
         $R1 = $C1->request('GET', '/blocked');

         // @ Also verify nulling $Resolution cannot bypass Guard
         $C1Null = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C1Null->timeout = 2;
         $C1Null->connectTimeout = 1;
         $C1Null->Resolution = null;
         $C1Null->Guard = new Guard(ports: []);
         $C1Null->configure(new Configs(host: '127.0.0.2', port: $victimPort));
         $R1Null = $C1Null->request('GET', '/blocked-null-res');

         yield assert(
            assertion: $R1->code === 0
               && $R1->refusal === Reasons::Address
               && $R1->address === ''
               && $dnsCalls === 1
               && $C1->resolveLiterals === false
               && $R1Null->code === 0
               && $R1Null->refusal === Reasons::Address
               && $C1Null->Resolution === null,
            description: 'Reasons::Address blocks disallowed IP before TCP SYN, runs strictly 1 DNS lookup without mutating resolveLiterals, never retries, and resists Resolution=null'
         );

         // @ 2. Reasons::Credentials, Host, Port, Scheme, Downgrade, Hops, Redirect (with & without Guard) + maxRedirects=0 invariant
         $preDnsCalls = 0;
         $NoDns = static function () use (&$preDnsCalls): array {
            $preDnsCalls++;

            return ['127.0.0.1'];
         };

         // Credentials on initial host
         $CCred = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CCred->Guard = new Guard(ports: []);
         $CCred->Resolution = $NoDns;
         $CCred->configure(new Configs(host: 'u:p@example.com', port: 80));
         $RCredInit = $CCred->request('GET', '/');

         // Obscure IPv4 & internal names blocked pre-DNS (0 DNS calls)
         $CHost = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CHost->Guard = new Guard(ports: []);
         $CHost->Resolution = $NoDns;
         $hostRefusals = [];
         foreach (['2130706433', '0177.0.0.1', '0x7f.1', '127.1', 'localhost', 'foo.localhost', 'svc.local', 'db.internal', 'postgres'] as $h) {
            $CHost->configure(new Configs(host: $h, port: $originPort));
            $hostRefusals[$h] = $CHost->request('GET', '/')->refusal;
         }

         // localhost allowed when Scopes::Loopback is in scopes
         $CLocalhost = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CLocalhost->timeout = 2;
         $CLocalhost->connectTimeout = 1;
         $CLocalhost->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
         $CLocalhost->Resolution = static fn (): array => ['127.0.0.1'];
         $CLocalhost->configure(new Configs(host: 'localhost', port: $originPort));
         $RLocalhost = $CLocalhost->request('GET', '/hello');

         // Port refusal (default ports [80, 443] vs ephemeral port)
         $CPort = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CPort->Guard = new Guard(scopes: [Scopes::Loopback]);
         $CPort->Resolution = $NoDns;
         $CPort->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RPort = $CPort->request('GET', '/');

         // Scheme refusal (secureOnly: true on cleartext initial & on redirect with allowInsecureRedirect: true)
         $CScheme = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CScheme->Guard = new Guard(ports: [], scopes: [Scopes::Loopback], secureOnly: true);
         $CScheme->Resolution = $NoDns;
         $CScheme->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RSchemeInit = $CScheme->request('GET', '/');

         $CSchemeRedir = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CSchemeRedir->timeout = 2;
         $CSchemeRedir->connectTimeout = 1;
         $CSchemeRedir->allowInsecureRedirect = true;
         $CSchemeRedir->Guard = new Guard(ports: [], scopes: [Scopes::Loopback], secureOnly: true);
         $CSchemeRedir->configure(new Configs(host: '127.0.0.1', port: $tlsPort, secure: [
            'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true,
         ]));
         $RSchemeRedir = $CSchemeRedir->request('GET', '/downgrade');

         // Downgrade refusal (without Guard too!)
         $CDowngrade = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CDowngrade->timeout = 2;
         $CDowngrade->connectTimeout = 1;
         $CDowngrade->configure(new Configs(host: '127.0.0.1', port: $tlsPort, secure: [
            'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true,
         ]));
         $RDowngrade = $CDowngrade->request('GET', '/downgrade');

         // Standard redirect refusals WITHOUT Guard (Credentials, Hops, Redirect) + maxRedirects=0
         $CStd = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CStd->timeout = 2;
         $CStd->connectTimeout = 1;
         $CStd->maxRedirects = 2;
         $CStd->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RCredRedir = $CStd->request('GET', '/to-userinfo');
         $RFtpRedir = $CStd->request('GET', '/to-ftp');
         $RLongRedir = $CStd->request('GET', '/to-long');
         $RHops = $CStd->request('GET', '/loop0');
         $CStd->maxRedirects = 0;
         $RZeroRedir = $CStd->request('GET', '/to-victim');

         // Redirect to obscure IPv4 caught by Guard pre-DNS
         $CObscureRedir = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CObscureRedir->timeout = 2;
         $CObscureRedir->connectTimeout = 1;
         $CObscureRedir->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
         $CObscureRedir->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RObscureRedir = $CObscureRedir->request('GET', '/to-obscure');

         $allHostRefused = true;
         foreach ($hostRefusals as $refusal) {
            if ($refusal !== Reasons::Host) {
               $allHostRefused = false;
               break;
            }
         }

         yield assert(
            assertion: $preDnsCalls === 0
               && $RCredInit->code === 0 && $RCredInit->refusal === Reasons::Credentials
               && $allHostRefused
               && $RLocalhost->code === 200 && $RLocalhost->address === '127.0.0.1' && $RLocalhost->refusal === null
               && $RPort->code === 0 && $RPort->refusal === Reasons::Port
               && $RSchemeInit->code === 0 && $RSchemeInit->refusal === Reasons::Scheme
               && $RSchemeRedir->code === 0 && $RSchemeRedir->refusal === Reasons::Scheme
               && $RDowngrade->code === 0 && $RDowngrade->status === 'Insecure Redirect' && $RDowngrade->refusal === Reasons::Downgrade
               && $RCredRedir->code === 0 && $RCredRedir->status === 'Redirect Refused' && $RCredRedir->refusal === Reasons::Credentials
               && $RFtpRedir->code === 0 && $RFtpRedir->status === 'Redirect Refused' && $RFtpRedir->refusal === Reasons::Redirect
               && $RLongRedir->code === 0 && $RLongRedir->status === 'Redirect Refused' && $RLongRedir->refusal === Reasons::Redirect
               && $RHops->code === 0 && $RHops->status === 'Too Many Redirects' && $RHops->refusal === Reasons::Hops
               && $RZeroRedir->code === 307 && $RZeroRedir->refusal === null && $RZeroRedir->address === '127.0.0.1'
               && $RObscureRedir->code === 0 && $RObscureRedir->refusal === Reasons::Host,
            description: 'Pre-DNS refusals make 0 DNS calls, standard redirect refusals populate typed Reasons preserving statuses, and maxRedirects=0 returns raw 3xx with refusal=null'
         );

         // @ 3. Single-DNS-lookup pinning + Host header + TLS peer_name (SNI) preserved while dialing pinned IP
         $pinCalls = 0;
         $pinHops = [];
         $CPin = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CPin->timeout = 2;
         $CPin->connectTimeout = 1;
         $CPin->Guard = new Guard(
            ports: [$tlsPort],
            scopes: [Scopes::Loopback],
            secureOnly: true,
            Veto: static function (Hop $Hop) use (&$pinHops): bool {
               $pinHops[] = $Hop;

               return true;
            }
         );
         $CPin->Resolution = static function (string $host) use (&$pinCalls): array {
            $pinCalls++;

            return ['127.0.0.1'];
         };
         $CPin->configure(new Configs(host: 'localhost', port: $tlsPort, secure: [
            'cafile' => $certFile,
            'verify_peer' => true,
            'verify_peer_name' => true,
         ]));
         $RPin = $CPin->request('GET', '/tls-pin');

         yield assert(
            assertion: $RPin->code === 200
               && $RPin->Body->raw === "TLS:localhost:{$tlsPort}:/tls-pin"
               && $RPin->address === '127.0.0.1'
               && $RPin->refusal === null
               && $pinCalls === 1
               && count($pinHops) === 1
               && $pinHops[0]->host === 'localhost'
               && $pinHops[0]->port === $tlsPort
               && $pinHops[0]->secure === true
               && $pinHops[0]->URI === '/tls-pin'
               && $pinHops[0]->method === 'GET'
               && $pinHops[0]->code === 0
               && $pinHops[0]->hop === 0
               && $pinHops[0]->same === true
               && $pinHops[0]->addresses === ['127.0.0.1']
               && $pinHops[0]->public === false
               && ($CPin->secure['peer_name'] ?? null) === 'localhost',
            description: 'TLS pinning executes strictly 1 DNS lookup, verifies peer_name against hostname, preserves Host header, dials pinned IP, and populates Response::$address'
         );

         // @ 4. Mixed RRset (mixed: false → Reasons::Mixed; mixed: true → filters to allowed IP & succeeds)
         $CMixedDeny = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CMixedDeny->timeout = 2;
         $CMixedDeny->connectTimeout = 1;
         $CMixedDeny->Guard = new Guard(ports: [$originPort], scopes: [Scopes::Public, Scopes::Loopback], mixed: false);
         $CMixedDeny->Resolution = static fn (): array => ['93.184.216.34', '127.0.0.1'];
         $CMixedDeny->configure(new Configs(host: 'dual.example.test', port: $originPort));
         $RMixedDeny = $CMixedDeny->request('GET', '/mixed');

         $CMixedAllow = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CMixedAllow->timeout = 2;
         $CMixedAllow->connectTimeout = 1;
         $CMixedAllow->Guard = new Guard(ports: [$originPort], scopes: [Scopes::Loopback], mixed: true);
         $CMixedAllow->Resolution = static fn (): array => ['93.184.216.34', '127.0.0.1'];
         $CMixedAllow->configure(new Configs(host: 'dual.example.test', port: $originPort));
         $RMixedAllow = $CMixedAllow->request('GET', '/mixed');

         yield assert(
            assertion: $RMixedDeny->code === 0 && $RMixedDeny->refusal === Reasons::Mixed
               && $RMixedAllow->code === 200 && $RMixedAllow->address === '127.0.0.1',
            description: 'mixed: false refuses [public, loopback] with Reasons::Mixed; mixed: true filters to allowed IP and connects'
         );

         // @ 5. Live two-listener public → private redirect taint (127.0.0.1 modeled Public vs 127.0.0.2 Loopback)
         //      + no taint leakage across independent requests on the same client + taint: false control
         $PublicModelGuard = static fn (bool $taint): Guard => new class (
            ports: [],
            scopes: [Scopes::Public, Scopes::Loopback],
            taint: $taint
         ) extends Guard {
            protected function classify (string $IP): null|Scopes
            {
               if ($IP === '127.0.0.1') {
                  return Scopes::Public;
               }

               return parent::classify($IP);
            }
         };

         $CTaint = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTaint->timeout = 2;
         $CTaint->connectTimeout = 1;
         $CTaint->Guard = $PublicModelGuard(true);
         $CTaint->configure(new Configs(host: '127.0.0.1', port: $originPort));
         // Public (127.0.0.1) → private/loopback (127.0.0.2) MUST be refused with Reasons::Taint
         $RTainted = $CTaint->request('GET', '/to-victim');
         // Subsequent independent request on same client to 127.0.0.2 MUST NOT inherit taint!
         $CTaint->configure(new Configs(host: '127.0.0.2', port: $victimPort));
         $RAfterTaint = $CTaint->request('GET', '/direct-ok');

         // Control with taint: false allows 127.0.0.1 → 127.0.0.2
         $CNoTaint = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CNoTaint->timeout = 2;
         $CNoTaint->connectTimeout = 1;
         $CNoTaint->Guard = $PublicModelGuard(false);
         $CNoTaint->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RUntainted = $CNoTaint->request('POST', '/to-victim', body: 'hi');

         yield assert(
            assertion: $RTainted->code === 0 && $RTainted->refusal === Reasons::Taint
               && $RAfterTaint->code === 200 && $RAfterTaint->address === '127.0.0.2'
               && $RUntainted->code === 200 && $RUntainted->address === '127.0.0.2',
            description: 'taint: true blocks public -> non-public redirect with Reasons::Taint, does not leak taint across requests, and taint: false allows it'
         );

         // @ 6. Guard::$Veto exact Hop inspection across initial hop, same-origin pooled keep-alive redirect, pooled reuse, cross-origin redirect, and composition with $Redirection
         $hopTrace = [];
         $traceDns = 0;
         $CTrace = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTrace->timeout = 2;
         $CTrace->connectTimeout = 1;
         $CTrace->Resolution = static function (string $host) use (&$traceDns): array {
            $traceDns++;

            return $host === 'origin.example.test' ? ['127.0.0.1'] : [$host];
         };
         $CTrace->Guard = new Guard(
            ports: [],
            scopes: [Scopes::Loopback],
            Veto: static function (Hop $Hop) use (&$hopTrace): bool {
               $hopTrace[] = [
                  'host' => $Hop->host,
                  'port' => $Hop->port,
                  'secure' => $Hop->secure,
                  'URI' => $Hop->URI,
                  'method' => $Hop->method,
                  'code' => $Hop->code,
                  'hop' => $Hop->hop,
                  'same' => $Hop->same,
                  'originHost' => $Hop->originHost,
                  'originPort' => $Hop->originPort,
                  'originSecure' => $Hop->originSecure,
                  'addresses' => $Hop->addresses,
                  'public' => $Hop->public,
               ];

               return $Hop->URI !== '/veto-me';
            }
         );
         $CTrace->configure(new Configs(host: 'origin.example.test', port: $originPort));
         // (a) Same-origin keep-alive redirect: hop 0 (/same-ka) + hop 1 (/landed) with ONLY 1 DNS call!
         $RSameKa = $CTrace->request('GET', '/same-ka');
         $dnsAfterSameKa = $traceDns;
         // (b) Pooled reuse on next request (/keep) — still 1 DNS call, $Veto sees hop 0 with ['127.0.0.1']!
         $RPooled = $CTrace->request('GET', '/keep');
         $dnsAfterPooled = $traceDns;
         // (c) Pooled reuse vetoed by $Veto (/veto-me) — 0 extra DNS calls, pool stays healthy!
         $RVetoed = $CTrace->request('GET', '/veto-me');
         $dnsAfterVeto = $traceDns;
         // (d) Cross-origin redirect (/to-victim -> 127.0.0.2): hop 0 (pooled!) + hop 1 (cross-origin dial!)
         $RCross = $CTrace->request('POST', '/to-victim', body: 'payload');
         // (e) Composition with $Redirection (pin()): Guard allows, pin() refuses cross-origin
         $CTrace->pin();
         $RPinComposed = $CTrace->request('GET', '/to-victim');
         // (f) Live throwing $Veto and truthy non-bool $Veto fail closed with Reasons::Redirect
         $CThrowVeto = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CThrowVeto->timeout = 2;
         $CThrowVeto->connectTimeout = 1;
         $CThrowVeto->Guard = new Guard(
            ports: [],
            scopes: [Scopes::Loopback],
            Veto: static function (Hop $Hop): bool {
               throw new RuntimeException('veto fail');
            }
         );
         $CThrowVeto->configure(new Configs(host: '127.0.0.2', port: $victimPort));
         $RThrowVeto = $CThrowVeto->request('GET', '/blocked-throw');
         $CTruthyVeto = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTruthyVeto->timeout = 2;
         $CTruthyVeto->connectTimeout = 1;
         $CTruthyVeto->Guard = new Guard(
            ports: [],
            scopes: [Scopes::Loopback],
            Veto: static fn (Hop $Hop) => 1
         );
         $CTruthyVeto->configure(new Configs(host: '127.0.0.2', port: $victimPort));
         $RTruthyVeto = $CTruthyVeto->request('GET', '/blocked-truthy');

         yield assert(
            assertion: $RSameKa->code === 200 && $RSameKa->Body->raw === 'LANDED' && $RSameKa->address === '127.0.0.1'
               && $dnsAfterSameKa === 1
               && $RPooled->code === 200 && $RPooled->address === '127.0.0.1'
               && $dnsAfterPooled === 1
               && $RVetoed->code === 0 && $RVetoed->refusal === Reasons::Redirect
               && $dnsAfterVeto === 1
               && $RCross->code === 200 && $RCross->address === '127.0.0.2'
               && $RPinComposed->code === 0 && $RPinComposed->refusal === Reasons::Redirect
               && $RThrowVeto->code === 0 && $RThrowVeto->refusal === Reasons::Redirect
               && $RTruthyVeto->code === 0 && $RTruthyVeto->refusal === Reasons::Redirect
               && $hopTrace[0]['hop'] === 0 && $hopTrace[0]['code'] === 0 && $hopTrace[0]['same'] === true && $hopTrace[0]['URI'] === '/same-ka' && $hopTrace[0]['addresses'] === ['127.0.0.1']
               && $hopTrace[1]['hop'] === 1 && $hopTrace[1]['code'] === 302 && $hopTrace[1]['same'] === true && $hopTrace[1]['URI'] === '/landed' && $hopTrace[1]['addresses'] === ['127.0.0.1']
               && $hopTrace[2]['hop'] === 0 && $hopTrace[2]['URI'] === '/keep' && $hopTrace[2]['addresses'] === ['127.0.0.1']
               && $hopTrace[3]['hop'] === 0 && $hopTrace[3]['URI'] === '/veto-me'
               && $hopTrace[5]['hop'] === 1 && $hopTrace[5]['code'] === 307 && $hopTrace[5]['same'] === false && $hopTrace[5]['method'] === 'POST' && $hopTrace[5]['host'] === '127.0.0.2' && $hopTrace[5]['originHost'] === 'origin.example.test' && $hopTrace[5]['originPort'] === $originPort && $hopTrace[5]['addresses'] === ['127.0.0.2'],
            description: 'Guard::$Veto inspects exact Hop fields on initial, same-origin pooled redirect, pooled reuse, cross-origin redirect, composes with pin(), and fails closed on throw/truthy'
         );

         // @ 7. Transient DNS failure & TCP refusal keep refusal === null and ARE retried by maxRetries
         $transientCalls = 0;
         $CTrans = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTrans->timeout = 2;
         $CTrans->connectTimeout = 1;
         $CTrans->maxRetries = 2;
         $CTrans->retryDelay = 0.01;
         $CTrans->retryJitter = 0.0;
         $CTrans->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
         $CTrans->Resolution = static function () use (&$transientCalls): array {
            $transientCalls++;

            return $transientCalls < 3 ? [] : ['127.0.0.1'];
         };
         $CTrans->configure(new Configs(host: 'flaky.example.test', port: $originPort));
         $RRecovered = $CTrans->request('GET', '/recovered');

         $permDnsCalls = 0;
         $CPermDns = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CPermDns->timeout = 2;
         $CPermDns->connectTimeout = 1;
         $CPermDns->maxRetries = 1;
         $CPermDns->retryDelay = 0.01;
         $CPermDns->retryJitter = 0.0;
         $CPermDns->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
         $CPermDns->Resolution = static function () use (&$permDnsCalls): array {
            $permDnsCalls++;

            return [];
         };
         $CPermDns->configure(new Configs(host: 'nxdomain.example.test', port: $originPort));
         $RNx = $CPermDns->request('GET', '/nx');

         // Closed TCP port refusal keeps refusal === null
         $DeadSock = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
         assert($DeadSock !== false);
         $deadName = (string) stream_socket_get_name($DeadSock, false);
         $deadPort = (int) substr($deadName, (int) strrpos($deadName, ':') + 1);
         fclose($DeadSock);
         $CTcpFail = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTcpFail->timeout = 2;
         $CTcpFail->connectTimeout = 1;
         $CTcpFail->maxRetries = 1;
         $CTcpFail->retryDelay = 0.01;
         $CTcpFail->retryJitter = 0.0;
         $CTcpFail->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
         $CTcpFail->configure(new Configs(host: '127.0.0.1', port: $deadPort));
         $RTcpFail = $CTcpFail->request('GET', '/closed');

         yield assert(
            assertion: $RRecovered->code === 200 && $transientCalls === 3 && $RRecovered->refusal === null
               && $RNx->code === 0 && $RNx->refusal === null && $permDnsCalls === 2
               && $RTcpFail->code === 0 && $RTcpFail->refusal === null,
            description: 'Transient DNS and TCP failures keep Response::$refusal === null and remain retryable by maxRetries'
         );

         // @ 8. Batch mode & streaming on(Events::Receive) + idleTimeout hygiene on Guard refusal
         $CBatch = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CBatch->timeout = 2;
         $CBatch->connectTimeout = 1;
         $CBatch->Guard = new Guard(
            ports: [],
            scopes: [Scopes::Loopback],
            Veto: static fn (Hop $Hop): bool => $Hop->URI !== '/deny'
         );
         $CBatch->configure(new Configs(host: '127.0.0.1', port: $originPort, pool: ['min' => 0, 'max' => 1]));
         $CBatch->batch();
         $B1 = $CBatch->request('GET', '/keep');
         $B2 = $CBatch->request('GET', '/deny');
         $B3 = $CBatch->request('GET', '/keep');
         $CBatch->drain();

         // Streaming Receive + idleTimeout: pre-DNS, post-DNS, and cross-origin redirect refusals deliver 0 bytes & leak 0 Streams/idleTracked
         $sinkBytes = '';
         $Sink = static function (string $chunk) use (&$sinkBytes): void {
            $sinkBytes .= $chunk;
         };
         $CStr = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CStr->timeout = 2;
         $CStr->connectTimeout = 1;
         $CStr->idleTimeout = 2;
         // Pre-DNS refusal
         $CStr->Guard = new Guard(ports: [443], scopes: [Scopes::Loopback]);
         $CStr->configure(new Configs(host: '127.0.0.1', port: $originPort));
         $RSPre = $CStr->on(RequestEvents::Receive, $Sink)->request('GET', '/ok');
         $strAfterPre = [count($StreamsProp->getValue($CStr)), $IdleProp->getValue($CStr)];
         // Post-DNS refusal
         $CStr->Guard = new Guard(ports: [], scopes: [Scopes::Public]);
         $RSPost = $CStr->on(RequestEvents::Receive, $Sink)->request('GET', '/ok');
         $strAfterPost = [count($StreamsProp->getValue($CStr)), $IdleProp->getValue($CStr)];
         // Redirect refusal on cross-origin hop (302 body must NOT leak to $Sink!)
         $CStr->Guard = new Guard(
            ports: [],
            scopes: [Scopes::Loopback],
            Veto: static fn (Hop $Hop): bool => $Hop->host === '127.0.0.1'
         );
         $RSRedir = $CStr->on(RequestEvents::Receive, $Sink)->request('GET', '/to-victim-body');
         $strAfterRedir = [count($StreamsProp->getValue($CStr)), $IdleProp->getValue($CStr)];

         yield assert(
            assertion: $B1->code === 200 && $B1->address === '127.0.0.1'
               && $B2->code === 0 && $B2->refusal === Reasons::Redirect
               && $B3->code === 200 && $B3->address === '127.0.0.1'
               && $RSPre->code === 0 && $RSPre->refusal === Reasons::Port && $strAfterPre === [0, 0]
               && $RSPost->code === 0 && $RSPost->refusal === Reasons::Address && $strAfterPost === [0, 0]
               && $RSRedir->code === 0 && $RSRedir->refusal === Reasons::Redirect && $strAfterRedir === [0, 0]
               && $sinkBytes === '',
            description: 'Batch siblings succeed alongside Guard refusals, and streaming refusals deliver 0 bytes with clean Streams/idleTracked'
         );

         // @ 9. HTTP/2 (h2c): Response::$address (fresh & multiplexed reuse), same-origin H2 redirect, H2 $Veto refusal, streaming refusal, REFUSED_STREAM status preservation & GOAWAY single-Veto
         $L2 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         assert($L2 !== false);
         socket_set_option($L2, SOL_SOCKET, SO_REUSEADDR, 1);
         socket_bind($L2, '127.0.0.1', 0);
         socket_listen($L2, 8);
         socket_getsockname($L2, $h2Addr, $h2Port);
         $StopH2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($StopH2 !== false);

         $pidH2 = pcntl_fork();
         assert($pidH2 >= 0);
         if ($pidH2 === 0) {
            fclose($StopH2[0]);
            socket_set_nonblock($L2);
            $H2Peers = [];
            $H2Bufs = [];
            $H2Pref = [];
            $H2Packs = [];
            $deadline = hrtime(true) + 15_000_000_000;
            while (hrtime(true) < $deadline) {
               $sr = [$StopH2[1]];
               $sw = $se = null;
               if (@stream_select($sr, $sw, $se, 0, 5000) > 0) {
                  break;
               }
               $Peer = @socket_accept($L2);
               if ($Peer !== false) {
                  socket_set_nonblock($Peer);
                  $pidKey = spl_object_id($Peer);
                  $H2Peers[$pidKey] = $Peer;
                  $H2Bufs[$pidKey] = '';
                  $H2Pref[$pidKey] = false;
                  $H2Packs[$pidKey] = new HPACK;
                  @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
               }
               foreach ($H2Peers as $pidKey => $Peer) {
                  $c = @socket_read($Peer, 65536);
                  if ($c === '') {
                     @socket_close($Peer);
                     unset($H2Peers[$pidKey], $H2Bufs[$pidKey], $H2Pref[$pidKey], $H2Packs[$pidKey]);
                     continue;
                  }
                  if ($c === false) {
                     continue;
                  }
                  $H2Bufs[$pidKey] .= $c;
                  if ($H2Pref[$pidKey] === false) {
                     if (strlen($H2Bufs[$pidKey]) < 24) {
                        continue;
                     }
                     $H2Bufs[$pidKey] = substr($H2Bufs[$pidKey], 24);
                     $H2Pref[$pidKey] = true;
                  }
                  while (strlen($H2Bufs[$pidKey]) >= 9) {
                     $hdr = unpack('Nlen/Ctype/Cflags/Nsid', "\0" . substr($H2Bufs[$pidKey], 0, 9));
                     $len = $hdr['len'] & 0xFFFFFF;
                     if (strlen($H2Bufs[$pidKey]) < 9 + $len) {
                        break;
                     }
                     $type = $hdr['type'];
                     $flags = $hdr['flags'];
                     $sid = $hdr['sid'] & 0x7FFFFFFF;
                     $payload = substr($H2Bufs[$pidKey], 9, $len);
                     $H2Bufs[$pidKey] = substr($H2Bufs[$pidKey], 9 + $len);

                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_HEADERS) {
                        $HPACK = $H2Packs[$pidKey];
                        $decoded = $HPACK->decode($payload, 65536) ?? [];
                        $path = '/';
                        foreach ($decoded as [$k, $v]) {
                           if ($k === ':path') {
                              $path = $v;
                           }
                        }
                        if ($path === '/h2-redir') {
                           $h = $HPACK->encode([[':status', '302'], ['location', '/h2-target']]);
                           @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $h));
                        }
                        else if ($path === '/h2-redir-veto') {
                           $h = $HPACK->encode([[':status', '302'], ['location', '/h2-forbidden'], ['content-length', '12']]);
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h)
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'LEAK-H2-BODY')
                           );
                        }
                        else if ($path === '/h2-refused-stream') {
                           $rst = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $sid, pack('N', 7));
                           $goaway = Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, 0));
                           @socket_write($Peer, $rst . $goaway);
                        }
                        else if ($path === '/h2-redir-goaway') {
                           $h = $HPACK->encode([[':status', '302'], ['location', '/h2-landed']]);
                           $hdrFrame = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $h);
                           $goaway = Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', $sid, 0));
                           @socket_write($Peer, $hdrFrame . $goaway);
                        }
                        else {
                           $body = "H2:{$path}";
                           $h = $HPACK->encode([[':status', '200'], ['content-length', (string) strlen($body)]]);
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h)
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $body)
                           );
                        }
                     }
                  }
               }
            }
            foreach ($H2Peers as $Peer) {
               @socket_close($Peer);
            }
            @fclose($StopH2[1]);
            @socket_close($L2);
            exit(0);
         }
         socket_close($L2);
         fclose($StopH2[1]);

         try {
            $h2Hops = [];
            $CH2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2->timeout = 2;
            $CH2->connectTimeout = 1;
            $CH2->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use (&$h2Hops): bool {
                  $h2Hops[] = [$Hop->hop, $Hop->code, $Hop->same, $Hop->URI, $Hop->addresses];

                  return $Hop->URI !== '/h2-forbidden';
               }
            );
            $CH2->configure(new Configs(host: '127.0.0.1', port: $h2Port, enableHTTP2: true));

            // Fresh dial + same-origin H2 redirect
            $RH2Redir = $CH2->request('GET', '/h2-redir');
            // Multiplexed pooled reuse in batch (one allowed, one vetoed)
            $CH2->batch();
            $RH2BatchOk = $CH2->request('GET', '/h2-ok');
            $RH2BatchVeto = $CH2->request('GET', '/h2-forbidden');
            $CH2->drain();
            // Streamed H2 same-origin redirect vetoed at HEADERS frame
            $h2Sink = '';
            $RH2StrVeto = $CH2
               ->on(RequestEvents::Receive, static function (string $c) use (&$h2Sink): void {
                  $h2Sink .= $c;
               })
               ->request('GET', '/h2-redir-veto');
            $CH2->abort();

            // H2 REFUSED_STREAM + GOAWAY replay with DNS rebind to 10.0.0.1 preserves Guard status ('Address Refused')
            $CH2Rebind = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2Rebind->timeout = 2;
            $CH2Rebind->connectTimeout = 1;
            $h2RebindDns = 0;
            $CH2Rebind->Resolution = static function () use (&$h2RebindDns): array {
               $h2RebindDns++;

               return $h2RebindDns === 1 ? ['127.0.0.1'] : ['10.0.0.1'];
            };
            $CH2Rebind->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
            $CH2Rebind->configure(new Configs(host: 'rebind-h2.example.test', port: $h2Port, enableHTTP2: true));
            $RH2Rebind = $CH2Rebind->request('GET', '/h2-refused-stream');
            $CH2Rebind->abort();

            // H2 same-origin 302 + GOAWAY invokes Guard::$Veto strictly once for hop 0 and once for hop 1
            $h2GoawayHops = [];
            $CH2Goaway = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2Goaway->timeout = 2;
            $CH2Goaway->connectTimeout = 1;
            $CH2Goaway->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use (&$h2GoawayHops): bool {
                  $h2GoawayHops[] = [$Hop->hop, $Hop->code, $Hop->same, $Hop->URI];

                  return true;
               }
            );
            $CH2Goaway->configure(new Configs(host: '127.0.0.1', port: $h2Port, enableHTTP2: true));
            $RH2Goaway = $CH2Goaway->request('GET', '/h2-redir-goaway');
            $CH2Goaway->abort();
         }
         finally {
            @fwrite($StopH2[0], '1');
            @fclose($StopH2[0]);
            @posix_kill($pidH2, SIGTERM);
            pcntl_waitpid($pidH2, $sH2);
         }

         yield assert(
            assertion: $RH2Redir->protocol === 'HTTP/2' && $RH2Redir->code === 200 && $RH2Redir->Body->raw === 'H2:/h2-target' && $RH2Redir->address === '127.0.0.1'
               && $RH2BatchOk->protocol === 'HTTP/2' && $RH2BatchOk->code === 200 && $RH2BatchOk->address === '127.0.0.1'
               && $RH2BatchVeto->code === 0 && $RH2BatchVeto->refusal === Reasons::Redirect
               && $RH2StrVeto->code === 0 && $RH2StrVeto->refusal === Reasons::Redirect && $h2Sink === ''
               && $h2Hops[0] === [0, 0, true, '/h2-redir', ['127.0.0.1']]
               && $h2Hops[1] === [1, 302, true, '/h2-target', ['127.0.0.1']]
               && $h2RebindDns === 2 && $RH2Rebind->code === 0 && $RH2Rebind->refusal === Reasons::Address && $RH2Rebind->status === 'Address Refused'
               && $RH2Goaway->code === 200 && $RH2Goaway->Body->raw === 'H2:/h2-landed'
               && count($h2GoawayHops) === 2
               && $h2GoawayHops[0] === [0, 0, true, '/h2-redir-goaway']
               && $h2GoawayHops[1] === [1, 302, true, '/h2-landed'],
            description: 'HTTP/2 populates Response::$address, enforces Guard::$Veto, preserves Guard status on REFUSED_STREAM replay, and invokes Veto once per hop on 302+GOAWAY'
         );

         // @ 10. Dedicated path-recording spy server for event-driven, pooled screen/vet, cancel-in-Veto, and warm() single-DNS regressions
         $SpyServer = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
         $SpyStop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($SpyServer !== false && $SpyStop !== false);
         $spyName = (string) stream_socket_get_name($SpyServer, false);
         $spyPort = (int) substr($spyName, (int) strrpos($spyName, ':') + 1);
         $spyPid = pcntl_fork();
         assert($spyPid >= 0);
         if ($spyPid === 0) {
            fclose($SpyStop[0]);
            $spyAccepted = 0;
            $spyPaths = [];
            $SpyPeers = [];
            $SpyBufs = [];
            $deadline = hrtime(true) + 20_000_000_000;
            while (hrtime(true) < $deadline) {
               $Read = [$SpyServer, $SpyStop[1], ...$SpyPeers];
               $Write = $Except = null;
               if (@stream_select($Read, $Write, $Except, 0, 50000) < 1) {
                  continue;
               }
               if (in_array($SpyStop[1], $Read, true)) {
                  break;
               }
               if (in_array($SpyServer, $Read, true)) {
                  $Peer = @stream_socket_accept($SpyServer, 0);
                  if (is_resource($Peer)) {
                     $spyAccepted++;
                     $id = (int) $Peer;
                     $SpyPeers[$id] = $Peer;
                     $SpyBufs[$id] = '';
                  }
               }
               foreach ($Read as $Ready) {
                  if ($Ready === $SpyServer || $Ready === $SpyStop[1]) {
                     continue;
                  }
                  $id = (int) $Ready;
                  if (isSet($SpyPeers[$id]) === false) {
                     continue;
                  }
                  $chunk = @fread($Ready, 8192);
                  if ($chunk === false || $chunk === '') {
                     @fclose($Ready);
                     unset($SpyPeers[$id], $SpyBufs[$id]);
                     continue;
                  }
                  $SpyBufs[$id] .= $chunk;
                  if (str_contains($SpyBufs[$id], "\r\n\r\n") === false) {
                     continue;
                  }
                  $raw = $SpyBufs[$id];
                  $SpyBufs[$id] = '';
                  [$line] = explode("\r\n", $raw, 2);
                  $target = explode(' ', $line)[1] ?? '/';
                  $spyPaths[] = $target;
                  if ($target === '/same-ka-vet') {
                     @fwrite($Ready, "HTTP/1.1 302 Found\r\nLocation: /landed-vet\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n");
                  }
                  else if ($target === '/ed-first-close') {
                     @fwrite($Ready, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nFIRST");
                     @fclose($Ready);
                     unset($SpyPeers[$id], $SpyBufs[$id]);
                  }
                  else {
                     $body = "SPY:{$target}";
                     $len = strlen($body);
                     @fwrite($Ready, "HTTP/1.1 200 OK\r\nContent-Length: {$len}\r\nConnection: keep-alive\r\n\r\n{$body}");
                  }
               }
            }
            foreach ($SpyPeers as $Peer) {
               @fclose($Peer);
            }
            @fwrite($SpyStop[1], (string) json_encode(['accepted' => $spyAccepted, 'paths' => $spyPaths]));
            @fclose($SpyStop[1]);
            @fclose($SpyServer);
            exit(0);
         }
         fclose($SpyServer);
         fclose($SpyStop[1]);

         try {
            // (a) Event-driven connect() enforces Guard::$Veto before TCP SYN
            $ed1Veto = 0;
            $ed1Replies = [];
            $CED1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CED1->connectTimeout = 1;
            $CED1->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use (&$ed1Veto): bool {
                  $ed1Veto++;

                  return false;
               }
            );
            $CED1->configure(new Configs(host: '127.0.0.1', port: $spyPort));
            $CED1->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use (&$ed1Replies, $CED1): void {
               $ed1Replies[] = [$Res->code, $Res->Body->raw, $Res->refusal];
               $CED1->Event->destroy();
            });
            $CED1->request('GET', '/ed-admin');
            $ed1Connected = $CED1->connect() !== false;
            if ($ed1Connected) {
               $CED1->Event->loop();
            }
            $CED1->abort();

            // (a2) Event-driven move() reconnect + httpOnConnect installing/tightening Guard (screen & Veto)
            $RunEventDrivenMoveHook = static function (Guard $HookGuard, string $secretPath) use ($spyPort): array {
               $replies = [];
               $connects = 0;
               $CED = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $CED->connectTimeout = 1;
               $CED->configure(new Configs(host: '127.0.0.1', port: $spyPort));
               $CED->on(Events::ClientConnect, static function () use ($CED, &$connects, $HookGuard): void {
                  $connects++;
                  if ($connects === 2) {
                     $CED->Guard = $HookGuard;
                  }
               });
               $CED->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CED, &$replies, $secretPath): void {
                  $replies[] = [$Res->code, $Res->Body->raw, $Res->refusal, $Res->status];
                  if (count($replies) === 1) {
                     $CED->request('GET', $secretPath);
                  }
                  else {
                     $CED->Event->destroy();
                  }
               });
               $CED->request('GET', '/ed-first-close');
               if ($CED->connect() !== false) {
                  $CED->Event->loop();
               }
               $CED->abort();

               return [$connects, $replies];
            };
            [$edMoveSchemeConns, $edMoveSchemeReplies] = $RunEventDrivenMoveHook(
               new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true),
               '/ed-secret-move-scheme'
            );
            $edMoveVetoCalls = 0;
            [$edMoveVetoConns, $edMoveVetoReplies] = $RunEventDrivenMoveHook(
               new Guard(
                  ports: [],
                  scopes: [Scopes::Loopback],
                  Veto: static function (Hop $Hop) use (&$edMoveVetoCalls): bool {
                     $edMoveVetoCalls++;

                     return false;
                  }
               ),
               '/ed-secret-move-veto'
            );

            // (a3) Event-driven admit() aborts before TCP SYN if $Veto swaps nextRequest or replaces $Client->Guard
            $CEDSwapReq = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CEDSwapReq->connectTimeout = 1;
            $CEDSwapReq->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CEDSwapReq): bool {
                  $CEDSwapReq->request('GET', '/ed-swapped-req');

                  return true;
               }
            );
            $CEDSwapReq->configure(new Configs(host: '127.0.0.1', port: $spyPort));
            $CEDSwapReq->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CEDSwapReq): void {
               $CEDSwapReq->Event->destroy();
            });
            $CEDSwapReq->request('GET', '/ed-initial-req');
            $edSwapReqConnected = $CEDSwapReq->connect() !== false;
            $CEDSwapReq->abort();

            $CEDSwapGuard = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CEDSwapGuard->connectTimeout = 1;
            $CEDSwapGuard->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CEDSwapGuard): bool {
                  $CEDSwapGuard->Guard = new Guard(ports: [443], scopes: [Scopes::Public]);

                  return true;
               }
            );
            $CEDSwapGuard->configure(new Configs(host: '127.0.0.1', port: $spyPort));
            $CEDSwapGuard->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CEDSwapGuard): void {
               $CEDSwapGuard->Event->destroy();
            });
            $CEDSwapGuard->request('GET', '/ed-swapped-guard');
            $edSwapGuardConnected = $CEDSwapGuard->connect() !== false;
            $CEDSwapGuard->abort();

            // (b) Event-driven keep-alive auto-send enforces Guard::screen(), Guard::vet(), and Guard::$Veto
            $RunEventDrivenKA = static function (Guard $NextGuard, string $secretPath) use ($spyPort): array {
               $replies = [];
               $CED = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $CED->connectTimeout = 1;
               $CED->configure(new Configs(host: '127.0.0.1', port: $spyPort));
               $step = 0;
               $CED->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use (&$step, &$replies, $CED, $NextGuard, $secretPath): void {
                  $step++;
                  $replies[] = [$Res->code, $Res->Body->raw, $Res->refusal, $Res->status];
                  if ($step === 1) {
                     $CED->Guard = $NextGuard;
                     $CED->request('GET', $secretPath);
                  }
                  else {
                     $CED->Event->destroy();
                  }
               });
               $CED->request('GET', '/ed-keep');
               if ($CED->connect() !== false) {
                  $CED->Event->loop();
               }
               $CED->abort();

               return $replies;
            };
            $ed2Scheme = $RunEventDrivenKA(new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true), '/ed-secret-scheme');
            $ed2Addr = $RunEventDrivenKA(new Guard(ports: [], scopes: [Scopes::Public]), '/ed-secret-addr');
            $ed2VetoCalls = 0;
            $ed2Veto = $RunEventDrivenKA(new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use (&$ed2VetoCalls): bool {
                  $ed2VetoCalls++;

                  return false;
               }
            ), '/ed-secret-veto');

            // (c) dispatch() enforces Guard::screen() on queued pooled reuse (tightened before drain() & inside Receive Sink)
            $CQueue1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CQueue1->timeout = 2;
            $CQueue1->connectTimeout = 1;
            $CQueue1->configure(new Configs(host: '127.0.0.1', port: $spyPort, pool: ['min' => 0, 'max' => 1]));
            $CQueue1->batch();
            $RQ1_1 = $CQueue1->request('GET', '/q1-ok');
            $RQ1_2 = $CQueue1->request('GET', '/q1-secret');
            $CQueue1->Guard = new Guard(ports: [443], scopes: [Scopes::Loopback], secureOnly: true);
            $CQueue1->drain();
            $CQueue1->abort();

            $CQueue2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CQueue2->timeout = 2;
            $CQueue2->connectTimeout = 1;
            $CQueue2->Resolution = static fn (): array => ['127.0.0.1'];
            $CQueue2->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
            $CQueue2->configure(new Configs(host: 'localhost', port: $spyPort, pool: ['min' => 0, 'max' => 1]));
            $CQueue2->batch();
            $RQ2_1 = $CQueue2->on(RequestEvents::Receive, static function () use ($CQueue2): void {
               $CQueue2->Guard = new Guard(ports: [443], scopes: [Scopes::Loopback], secureOnly: true);
            })->request('GET', '/q2-ok');
            $RQ2_2 = $CQueue2->request('GET', '/q2-secret');
            $CQueue2->drain();
            $CQueue2->abort();

            // (d) Kill M12a & M14: Guard::vet() refusal on pooled reuse (no $Veto) and same-origin keep-alive redirect
            $CM12a = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CM12a->timeout = 2;
            $CM12a->connectTimeout = 1;
            $m12Dns = 0;
            $CM12a->Resolution = static function () use (&$m12Dns): array {
               $m12Dns++;

               return ['127.0.0.1'];
            };
            $CM12a->Guard = new Guard(ports: [$spyPort], scopes: [Scopes::Loopback]);
            $CM12a->configure(new Configs(host: 'pooled.example.test', port: $spyPort));
            $RM12_1 = $CM12a->request('GET', '/m12-warm');
            $CM12a->Guard = new Guard(ports: [$spyPort], scopes: [Scopes::Public]);
            $RM12_2 = $CM12a->request('GET', '/m12-blocked');
            $CM12a->abort();

            $CM14 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CM14->timeout = 2;
            $CM14->connectTimeout = 1;
            $CM14->Guard = new Guard(ports: [$spyPort], scopes: [Scopes::Loopback]);
            $CM14->Redirection = static function () use ($CM14, $spyPort): bool {
               $CM14->Guard = new Guard(ports: [$spyPort], scopes: [Scopes::Public]);

               return true;
            };
            $CM14->configure(new Configs(host: '127.0.0.1', port: $spyPort));
            $RM14 = $CM14->request('GET', '/same-ka-vet');
            $CM14->abort();

            // (e) Cancel inside Guard::$Veto on pooled keep-alive (dispatch) and fresh dial (admit) sends 0 wire hits & never deadlocks drain()
            $CCancelKA = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CCancelKA->timeout = 0.3;
            $CCancelKA->connectTimeout = 1;
            $CCancelKA->configure(new Configs(host: '127.0.0.1', port: $spyPort, pool: ['min' => 0, 'max' => 1]));
            $CCancelKA->request('GET', '/cancel-warm');
            $CancelKARef = null;
            $cancelKARet = null;
            $CCancelKA->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CCancelKA, &$CancelKARef, &$cancelKARet): bool {
                  if ($CancelKARef !== null && $Hop->URI === '/cancel-ka') {
                     $cancelKARet = $CCancelKA->cancel($CancelKARef);
                  }

                  return true;
               }
            );
            $CCancelKA->batch();
            $RCKA1 = $CCancelKA->request('GET', '/cancel-keep');
            $RCKA2 = $CCancelKA->request('GET', '/cancel-ka');
            $CancelKARef = $RCKA2;
            $deadlocked = false;
            $t0 = microtime(true);
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function () use ($CCancelKA, &$deadlocked): void {
               $deadlocked = true;
               $CCancelKA->abort();
            });
            pcntl_alarm(2);
            $CCancelKA->drain();
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            $cancelKAElapsed = microtime(true) - $t0;
            $CCancelKA->abort();

            // Fresh-dial cancel via admit(): prove 0 TCP accepts on listener when $Veto cancels $Request
            $FreshSock = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
            assert($FreshSock !== false);
            $freshSockName = (string) stream_socket_get_name($FreshSock, false);
            $freshSockPort = (int) substr($freshSockName, (int) strrpos($freshSockName, ':') + 1);
            $freshDns = 0;
            $CCancelFresh = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CCancelFresh->timeout = 1;
            $CCancelFresh->connectTimeout = 1;
            $CCancelFresh->maxRetries = 1;
            $CCancelFresh->retryDelay = 0.01;
            $CCancelFresh->retryJitter = 0.0;
            $CCancelFresh->Resolution = static function () use (&$freshDns): array {
               $freshDns++;

               return $freshDns === 1 ? [] : ['127.0.0.1'];
            };
            $CancelFreshRef = null;
            $cancelFreshRet = null;
            $CCancelFresh->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CCancelFresh, &$CancelFreshRef, &$cancelFreshRet): bool {
                  if ($CancelFreshRef !== null && $Hop->URI === '/cancel-fresh') {
                     $cancelFreshRet = $CCancelFresh->cancel($CancelFreshRef);
                  }

                  return true;
               }
            );
            $CCancelFresh->configure(new Configs(host: 'cancel-fresh.example.test', port: $freshSockPort));
            $CCancelFresh->batch();
            $RCF2 = $CCancelFresh->request('GET', '/cancel-fresh');
            $CancelFreshRef = $RCF2;
            $CCancelFresh->drain();
            $CCancelFresh->abort();
            $freshAccepted = @stream_socket_accept($FreshSock, 0);
            $freshGotAccept = is_resource($freshAccepted);
            if ($freshGotAccept) {
               @fclose($freshAccepted);
            }
            @fclose($FreshSock);

            // (f) warm() with pool['min'] >= 1 skips pre-dial when Guard is set (BOTH Veto: null AND Veto: fn () => false)
            $warmDns1 = 0;
            $CWarm1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CWarm1->timeout = 2;
            $CWarm1->connectTimeout = 1;
            $CWarm1->Guard = new Guard(ports: []);
            $CWarm1->Resolution = static function () use (&$warmDns1): array {
               $warmDns1++;

               return ['127.0.0.2'];
            };
            $CWarm1->configure(new Configs(host: 'warm-null-veto.example.test', port: $victimPort, pool: ['min' => 1, 'max' => 2]));
            $RWarm1 = $CWarm1->request('GET', '/warm-blocked-1');
            $warmFailures1 = $CWarm1->Pool->failures;
            $CWarm1->abort();

            // Also measure TCP accepts directly on a dedicated listener for warm() + Veto: fn () => false
            $WarmSock = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
            assert($WarmSock !== false);
            $warmSockName = (string) stream_socket_get_name($WarmSock, false);
            $warmSockPort = (int) substr($warmSockName, (int) strrpos($warmSockName, ':') + 1);
            $warmDns2 = 0;
            $CWarm2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CWarm2->timeout = 2;
            $CWarm2->connectTimeout = 1;
            $CWarm2->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static fn (Hop $Hop): bool => false
            );
            $CWarm2->Resolution = static function () use (&$warmDns2): array {
               $warmDns2++;

               return ['127.0.0.1'];
            };
            $CWarm2->configure(new Configs(host: 'warm-veto.example.test', port: $warmSockPort, pool: ['min' => 1, 'max' => 2]));
            $RWarm2 = $CWarm2->request('GET', '/warm-blocked-2');
            $warmFailures2 = $CWarm2->Pool->failures;
            $CWarm2->abort();
            $warmAccepted = @stream_socket_accept($WarmSock, 0);
            $warmGotAccept = is_resource($warmAccepted);
            if ($warmGotAccept) {
               @fclose($warmAccepted);
            }
            @fclose($WarmSock);
         }
         finally {
            @fwrite($SpyStop[0], '1');
            @stream_socket_shutdown($SpyStop[0], STREAM_SHUT_WR);
            $spyDecoded = json_decode(trim((string) @stream_get_contents($SpyStop[0])), true);
            @fclose($SpyStop[0]);
            pcntl_waitpid($spyPid, $spySt);
         }

         $spyPaths = is_array($spyDecoded['paths'] ?? null) ? $spyDecoded['paths'] : [];
         $blockedPathsLeaked = in_array('/ed-admin', $spyPaths, true)
            || in_array('/ed-secret-move-scheme', $spyPaths, true)
            || in_array('/ed-secret-move-veto', $spyPaths, true)
            || in_array('/ed-swapped-req', $spyPaths, true)
            || in_array('/ed-swapped-guard', $spyPaths, true)
            || in_array('/ed-secret-scheme', $spyPaths, true)
            || in_array('/ed-secret-addr', $spyPaths, true)
            || in_array('/ed-secret-veto', $spyPaths, true)
            || in_array('/q1-secret', $spyPaths, true)
            || in_array('/q2-secret', $spyPaths, true)
            || in_array('/m12-blocked', $spyPaths, true)
            || in_array('/landed-vet', $spyPaths, true)
            || in_array('/cancel-ka', $spyPaths, true);

         yield assert(
            assertion: $ed1Connected === false && $ed1Veto === 1 && $ed1Replies === []
               && $edMoveSchemeConns === 2 && count($edMoveSchemeReplies) === 2
               && ($edMoveSchemeReplies[0] ?? null) === [200, 'FIRST', null, 'OK']
               && ($edMoveSchemeReplies[1] ?? null) === [0, '', Reasons::Scheme, 'Scheme Refused']
               && $edMoveVetoConns === 2 && $edMoveVetoCalls === 1 && count($edMoveVetoReplies) === 2
               && ($edMoveVetoReplies[1] ?? null) === [0, '', Reasons::Redirect, 'Redirect Refused']
               && $edSwapReqConnected === false && $edSwapGuardConnected === false
               && ($ed2Scheme[0] ?? null) === [200, 'SPY:/ed-keep', null, 'OK']
               && ($ed2Scheme[1] ?? null) === [0, '', Reasons::Scheme, 'Scheme Refused']
               && ($ed2Addr[1] ?? null) === [0, '', Reasons::Address, 'Address Refused']
               && ($ed2Veto[1] ?? null) === [0, '', Reasons::Redirect, 'Redirect Refused']
               && $ed2VetoCalls === 1
               && $RQ1_1->code === 200 && $RQ1_2->code === 0 && $RQ1_2->refusal === Reasons::Scheme && $RQ1_2->status === 'Scheme Refused'
               && $RQ2_1->code === 200 && $RQ2_2->code === 0 && $RQ2_2->refusal === Reasons::Scheme && $RQ2_2->status === 'Scheme Refused'
               && $RM12_1->code === 200 && $RM12_2->code === 0 && $RM12_2->refusal === Reasons::Address && $RM12_2->status === 'Address Refused' && $m12Dns === 1
               && $RM14->code === 0 && $RM14->refusal === Reasons::Address && $RM14->status === 'Address Refused'
               && $cancelKARet === true && $deadlocked === false && $cancelKAElapsed < 1.0 && $RCKA1->code === 200 && $RCKA2->code === 0 && $RCKA2->status === 'Cancelled' && $RCKA2->refusal === null
               && $cancelFreshRet === true && $freshGotAccept === false && $RCF2->code === 0 && $RCF2->status === 'Cancelled' && $RCF2->refusal === null
               && $warmDns1 === 1 && $RWarm1->code === 0 && $RWarm1->refusal === Reasons::Address && $RWarm1->status === 'Address Refused' && $warmFailures1 === 0
               && $warmDns2 === 1 && $RWarm2->code === 0 && $RWarm2->refusal === Reasons::Redirect && $RWarm2->status === 'Redirect Refused' && $warmFailures2 === 0 && $warmGotAccept === false
               && $blockedPathsLeaked === false,
            description: 'Event-driven connect/move/keep-alive, admit() swap guard, pooled dispatch screen/vet, same-origin redirect vet, cancel-in-Veto (pooled & fresh dial), and pool warm() single-DNS all fail closed with 0 leaked requests'
         );

         // @ 11. HTTP/2 pool-release on conclude() cancel-in-Veto (buffered & streamed single-read) and owned-reactor drain() queue progress with active $Source
         $SpawnH2Cap = static function (int $maxStreams, Closure $OnReq): array {
            $Sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            assert($Sock !== false);
            socket_set_option($Sock, SOL_SOCKET, SO_REUSEADDR, 1);
            socket_bind($Sock, '127.0.0.1', 0);
            socket_listen($Sock, 16);
            socket_getsockname($Sock, $a, $p);
            $Stop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            assert($Stop !== false);
            $child = pcntl_fork();
            assert($child >= 0);
            if ($child === 0) {
               fclose($Stop[0]);
               socket_set_nonblock($Sock);
               $Peers = $Bufs = $Pref = $Packs = [];
               $state = ['duplexSid' => 0, 'paths' => []];
               $deadline = hrtime(true) + 15_000_000_000;
               while (hrtime(true) < $deadline) {
                  $sr = [$Stop[1]];
                  $sw = $se = null;
                  if (@stream_select($sr, $sw, $se, 0, 5000) > 0) {
                     break;
                  }
                  $Peer = @socket_accept($Sock);
                  if ($Peer !== false) {
                     socket_set_nonblock($Peer);
                     $k = spl_object_id($Peer);
                     $Peers[$k] = $Peer;
                     $Bufs[$k] = '';
                     $Pref[$k] = false;
                     $Packs[$k] = new HPACK;
                     $Settings = new Settings;
                     $Settings->streams = $maxStreams;
                     @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Settings->pack()));
                  }
                  foreach ($Peers as $k => $Peer) {
                     $c = @socket_read($Peer, 65536);
                     if ($c === '') {
                        @socket_close($Peer);
                        unset($Peers[$k], $Bufs[$k], $Pref[$k], $Packs[$k]);
                        continue;
                     }
                     if ($c === false) {
                        continue;
                     }
                     $Bufs[$k] .= $c;
                     if ($Pref[$k] === false) {
                        if (strlen($Bufs[$k]) < 24) {
                           continue;
                        }
                        $Bufs[$k] = substr($Bufs[$k], 24);
                        $Pref[$k] = true;
                     }
                     while (strlen($Bufs[$k]) >= 9) {
                        $hdr = unpack('Nlen/Ctype/Cflags/Nsid', "\0" . substr($Bufs[$k], 0, 9));
                        $len = $hdr['len'] & 0xFFFFFF;
                        if (strlen($Bufs[$k]) < 9 + $len) {
                           break;
                        }
                        $type = $hdr['type'];
                        $flags = $hdr['flags'];
                        $sid = $hdr['sid'] & 0x7FFFFFFF;
                        $payload = substr($Bufs[$k], 9, $len);
                        $Bufs[$k] = substr($Bufs[$k], 9 + $len);
                        if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                           @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                        }
                        else if ($type === HTTP2::FRAME_HEADERS) {
                           $HPACK = $Packs[$k];
                           $decoded = $HPACK->decode($payload, 65536) ?? [];
                           $path = '/';
                           foreach ($decoded as [$hn, $hv]) {
                              if ($hn === ':path') {
                                 $path = $hv;
                              }
                           }
                           $state['paths'][] = $path;
                           $OnReq($Peer, $HPACK, $sid, $path, $state);
                        }
                     }
                  }
               }
               foreach ($Peers as $Peer) {
                  @socket_close($Peer);
               }
               @fwrite($Stop[1], (string) json_encode($state['paths']));
               @fclose($Stop[1]);
               @socket_close($Sock);
               exit(0);
            }
            socket_close($Sock);
            fclose($Stop[1]);

            return ['port' => $p, 'pid' => $child, 'stop' => $Stop[0]];
         };

         // (a) MAX_CONCURRENT_STREAMS = 1: cancel-in-Veto inside H2 conclude() releases pool slot cleanly
         $H2Cap1 = $SpawnH2Cap(1, static function (mixed $Peer, HPACK $HPACK, int $sid, string $path, array &$state): void {
            if ($path === '/c-redir') {
               $h = $HPACK->encode([[':status', '302'], ['location', '/c-target']]);
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $h));
            }
            else if ($path === '/c-redir-body') {
               $h = $HPACK->encode([[':status', '302'], ['location', '/c-target'], ['content-length', '4']]);
               @socket_write(
                  $Peer,
                  Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'LEAK')
               );
            }
            else if (str_starts_with($path, '/split-')) {
               $loc = match ($path) {
                  '/split-port' => 'http://127.0.0.1:9999/port',
                  '/split-host' => 'http://2130706433/obscure',
                  '/split-hop1' => '/split-hop2',
                  '/split-hop2' => '/split-hop3',
                  '/split-creds' => 'http://user:pass@127.0.0.1/secret',
                  default => '/c-target',
               };
               $h = $HPACK->encode([[':status', '302'], ['location', $loc], ['content-length', '11']]);
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h));
               usleep(20_000);
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'Redirecting'));
            }
            else {
               $body = "H2:{$path}";
               $h = $HPACK->encode([[':status', '200'], ['content-length', (string) strlen($body)]]);
               @socket_write(
                  $Peer,
                  Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $body)
               );
            }
         });

         // (b) MAX_CONCURRENT_STREAMS = 2: owned-reactor drain() advances queued H2 request while $R1 has active $Source returning ''
         $H2Cap2 = $SpawnH2Cap(2, static function (mixed $Peer, HPACK $HPACK, int $sid, string $path, array &$state): void {
            if ($path === '/warm') {
               $h = $HPACK->encode([[':status', '200'], ['content-length', '4']]);
               @socket_write(
                  $Peer,
                  Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'WARM')
               );
            }
            else if ($path === '/duplex') {
               $state['duplexSid'] = $sid;
            }
            else if ($path === '/fast') {
               $wire = '';
               if ($state['duplexSid'] > 0) {
                  $h1 = $HPACK->encode([[':status', '200']]);
                  $wire .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $state['duplexSid'], $h1);
               }
               $h2 = $HPACK->encode([[':status', '200'], ['content-length', '4']]);
               $wire .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h2)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'FAST');
               @socket_write($Peer, $wire);
            }
            else if ($path === '/queued') {
               $h3 = $HPACK->encode([[':status', '200'], ['content-length', '6']]);
               $wire = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $h3)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'QUEUED');
               if ($state['duplexSid'] > 0) {
                  $wire .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $state['duplexSid'], 'DUPLEX');
                  $state['duplexSid'] = 0;
               }
               @socket_write($Peer, $wire);
            }
         });

         try {
            $CH2CanBuf = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2CanBuf->timeout = 0.8;
            $CH2CanBuf->connectTimeout = 1;
            $CH2CanBuf->configure(new Configs(host: '127.0.0.1', port: $H2Cap1['port'], enableHTTP2: true, pool: ['min' => 0, 'max' => 1]));
            $CH2CanBuf->request('GET', '/warm');
            $H2BufRef = null;
            $CH2CanBuf->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CH2CanBuf, &$H2BufRef): bool {
                  if ($Hop->hop === 1 && $H2BufRef !== null) {
                     $CH2CanBuf->cancel($H2BufRef);
                  }

                  return true;
               }
            );
            $CH2CanBuf->batch();
            $RH2CB1 = $CH2CanBuf->request('GET', '/c-redir');
            $H2BufRef = $RH2CB1;
            $RH2CB2 = $CH2CanBuf->request('GET', '/c-after-buf');
            $tH2B = microtime(true);
            $CH2CanBuf->drain();
            $elH2B = microtime(true) - $tH2B;
            $busyH2B = count($CH2CanBuf->Pool->busy);
            $CH2CanBuf->abort();

            $CH2CanStr = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2CanStr->timeout = 0.8;
            $CH2CanStr->connectTimeout = 1;
            $CH2CanStr->configure(new Configs(host: '127.0.0.1', port: $H2Cap1['port'], enableHTTP2: true, pool: ['min' => 0, 'max' => 1]));
            $CH2CanStr->request('GET', '/warm');
            $H2StrRef = null;
            $h2CanSink = '';
            $CH2CanStr->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CH2CanStr, &$H2StrRef): bool {
                  if ($Hop->hop === 1 && $H2StrRef !== null) {
                     $CH2CanStr->cancel($H2StrRef);
                  }

                  return true;
               }
            );
            $CH2CanStr->batch();
            $RH2CS1 = $CH2CanStr
               ->on(RequestEvents::Receive, static function (string $c) use (&$h2CanSink): void {
                  $h2CanSink .= $c;
               })
               ->request('GET', '/c-redir-body');
            $H2StrRef = $RH2CS1;
            $RH2CS2 = $CH2CanStr->request('GET', '/c-after-str');
            $tH2S = microtime(true);
            $CH2CanStr->drain();
            $elH2S = microtime(true) - $tH2S;
            $busyH2S = count($CH2CanStr->Pool->busy);
            $CH2CanStr->abort();

            $CH2Duplex = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2Duplex->timeout = 1.5;
            $CH2Duplex->connectTimeout = 1;
            $CH2Duplex->configure(new Configs(host: '127.0.0.1', port: $H2Cap2['port'], enableHTTP2: true, pool: ['min' => 0, 'max' => 1]));
            $CH2Duplex->request('GET', '/warm');
            $tH2D = microtime(true);
            $CH2Duplex->batch();
            $RD1 = $CH2Duplex->on(RequestEvents::Send, static fn (int $b): null|string => '')->request('POST', '/duplex');
            $RD2 = $CH2Duplex->request('GET', '/fast');
            $RD3 = $CH2Duplex->request('GET', '/queued');
            $CH2Duplex->drain();
            $elH2D = microtime(true) - $tH2D;
            $CH2Duplex->abort();

            // (c) Same-origin HTTP/2 302 redirect where $Veto tightens $Client->Guard and returns true
            $CH2Swap = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH2Swap->timeout = 1.0;
            $CH2Swap->connectTimeout = 1;
            $CH2Swap->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CH2Swap): bool {
                  if ($Hop->hop === 1) {
                     $CH2Swap->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
                  }

                  return true;
               }
            );
            $CH2Swap->configure(new Configs(host: '127.0.0.1', port: $H2Cap1['port'], enableHTTP2: true));
            $RH2Swap = $CH2Swap->request('GET', '/c-redir');
            $CH2Swap->abort();

            // (d) Split-frame HTTP/2 streamed $Sink 302 redirect refusals (Guard & non-Guard) preserve exact non-empty status
            $RunH2SplitSink = static function (string $path, Closure $Configure) use ($H2Cap1): array {
               $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $Client->timeout = 1.0;
               $Client->connectTimeout = 1;
               $Client->configure(new Configs(host: '127.0.0.1', port: $H2Cap1['port'], enableHTTP2: true));
               $Client->request('GET', '/warm');
               $Configure($Client);
               $sink = '';
               $Res = $Client
                  ->on(RequestEvents::Receive, static function (string $c) use (&$sink): void {
                     $sink .= $c;
                  })
                  ->request('GET', $path);
               $busy = count($Client->Pool->busy);
               $Client->abort();

               return [$Res->code, $Res->refusal, $Res->status, $sink, $busy];
            };
            $h2SplitPort = $RunH2SplitSink('/split-port', static function (HTTP_Client_CLI $Client) use ($H2Cap1): void {
               $Client->Guard = new Guard(ports: [$H2Cap1['port']], scopes: [Scopes::Loopback]);
            });
            $h2SplitHost = $RunH2SplitSink('/split-host', static function (HTTP_Client_CLI $Client): void {
               $Client->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);
            });
            $h2SplitVetoSwap = $RunH2SplitSink('/split-policy', static function (HTTP_Client_CLI $Client): void {
               $Client->Guard = new Guard(
                  ports: [],
                  scopes: [Scopes::Loopback],
                  Veto: static function (Hop $Hop) use ($Client): bool {
                     if ($Hop->hop === 1) {
                        $Client->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
                     }

                     return true;
                  }
               );
            });
            $h2SplitRedirFalse = $RunH2SplitSink('/split-policy', static function (HTTP_Client_CLI $Client): void {
               $Client->Redirection = static fn (): bool => false;
            });
            $h2SplitMaxHops = $RunH2SplitSink('/split-hop1', static function (HTTP_Client_CLI $Client): void {
               $Client->maxRedirects = 1;
            });
            $h2SplitCreds = $RunH2SplitSink('/split-creds', static function (HTTP_Client_CLI $Client): void {});
         }
         finally {
            @fwrite($H2Cap1['stop'], '1');
            @stream_socket_shutdown($H2Cap1['stop'], STREAM_SHUT_WR);
            $h2Cap1Paths = json_decode(trim((string) @stream_get_contents($H2Cap1['stop'])), true);
            @fclose($H2Cap1['stop']);
            pcntl_waitpid($H2Cap1['pid'], $st1);
            @fwrite($H2Cap2['stop'], '1');
            @fclose($H2Cap2['stop']);
            pcntl_waitpid($H2Cap2['pid'], $st2);
         }

         $h2Cap1Paths = is_array($h2Cap1Paths) ? $h2Cap1Paths : [];

         yield assert(
            assertion: $RH2CB1->code === 0 && $RH2CB1->status === 'Cancelled' && $RH2CB1->refusal === null
               && $RH2CB2->code === 200 && $RH2CB2->Body->raw === 'H2:/c-after-buf' && $busyH2B === 0 && $elH2B < 0.5
               && $RH2CS1->code === 0 && $RH2CS1->status === 'Cancelled' && $RH2CS1->refusal === null && $h2CanSink === ''
               && $RH2CS2->code === 200 && $RH2CS2->Body->raw === 'H2:/c-after-str' && $busyH2S === 0 && $elH2S < 0.5
               && $RD1->code === 200 && $RD1->Body->raw === 'DUPLEX'
               && $RD2->code === 200 && $RD2->Body->raw === 'FAST'
               && $RD3->code === 200 && $RD3->Body->raw === 'QUEUED'
               && $elH2D < 0.8
               && $RH2Swap->code === 0 && $RH2Swap->refusal === Reasons::Redirect && $RH2Swap->status === 'Redirect Refused'
               && $h2SplitPort === [0, Reasons::Port, 'Port Refused', '', 0]
               && $h2SplitHost === [0, Reasons::Host, 'Host Refused', '', 0]
               && $h2SplitVetoSwap === [0, Reasons::Redirect, 'Redirect Refused', '', 0]
               && $h2SplitRedirFalse === [0, Reasons::Redirect, 'Redirect Refused', '', 0]
               && $h2SplitMaxHops === [0, Reasons::Hops, 'Too Many Redirects', '', 0]
               && $h2SplitCreds === [0, Reasons::Credentials, 'Redirect Refused', '', 0]
               && in_array('/c-target', $h2Cap1Paths, true) === false,
            description: 'HTTP/2 conclude() cancel-in-Veto releases pool slot (buffered & streamed), owned-reactor drain() promotes queued H2 requests while $Source waits, same-origin H2 judge() fails closed on Guard swap, and split-frame H2 $Sink redirect refusals preserve exact status'
         );

         // @ 12. Guard swap inside $Veto preserves typed Reasons::Redirect without retries or dropped callbacks across admit(), follow(), finalize(), onClientConnect, and H1 judge(); bare connect()/start() refusal opens no extra socket
         $SpawnH1Spy = static function (Closure $Handle): array {
            $Srv = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
            assert($Srv !== false);
            $srvName = (string) stream_socket_get_name($Srv, false);
            $srvPort = (int) substr($srvName, (int) strrpos($srvName, ':') + 1);
            $Stop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            assert($Stop !== false);
            $child = pcntl_fork();
            assert($child >= 0);
            if ($child === 0) {
               fclose($Stop[0]);
               $accepted = 0;
               $paths = [];
               $Peers = [];
               $Bufs = [];
               $deadline = hrtime(true) + 15_000_000_000;
               while (hrtime(true) < $deadline) {
                  $r = [$Srv, $Stop[1], ...$Peers];
                  $w = $e = null;
                  if (@stream_select($r, $w, $e, 0, 20000) < 1) {
                     continue;
                  }
                  if (in_array($Stop[1], $r, true)) {
                     break;
                  }
                  if (in_array($Srv, $r, true)) {
                     $Peer = @stream_socket_accept($Srv, 0);
                     if (is_resource($Peer)) {
                        $accepted++;
                        $pidKey = (int) $Peer;
                        $Peers[$pidKey] = $Peer;
                        $Bufs[$pidKey] = '';
                     }
                  }
                  foreach ($r as $Ready) {
                     if ($Ready === $Srv || $Ready === $Stop[1]) {
                        continue;
                     }
                     $pidKey = (int) $Ready;
                     if (isSet($Peers[$pidKey]) === false) {
                        continue;
                     }
                     $chunk = @fread($Ready, 16384);
                     if ($chunk === false || $chunk === '') {
                        @fclose($Ready);
                        unset($Peers[$pidKey], $Bufs[$pidKey]);
                        continue;
                     }
                     $Bufs[$pidKey] .= $chunk;
                     if (str_contains($Bufs[$pidKey], "\r\n\r\n") === false) {
                        continue;
                     }
                     $raw = $Bufs[$pidKey];
                     $Bufs[$pidKey] = '';
                     [$line] = explode("\r\n", $raw, 2);
                     $reqPath = explode(' ', $line)[1] ?? '/';
                     $paths[] = $reqPath;
                     [$resp, $close] = $Handle($reqPath);
                     if ($resp !== '') {
                        @fwrite($Ready, $resp);
                     }
                     if ($close) {
                        @fclose($Ready);
                        unset($Peers[$pidKey], $Bufs[$pidKey]);
                     }
                  }
               }
               foreach ($Peers as $Peer) {
                  @fclose($Peer);
               }
               @fwrite($Stop[1], (string) json_encode(['accepted' => $accepted, 'paths' => $paths]));
               @fclose($Stop[1]);
               @fclose($Srv);
               exit(0);
            }
            fclose($Srv);
            fclose($Stop[1]);

            return ['port' => $srvPort, 'pid' => $child, 'stop' => $Stop[0]];
         };

         $StopH1Spy = static function (array $Spy): array {
            @fwrite($Spy['stop'], '1');
            @stream_socket_shutdown($Spy['stop'], STREAM_SHUT_WR);
            $raw = trim((string) @stream_get_contents($Spy['stop']));
            @fclose($Spy['stop']);
            pcntl_waitpid($Spy['pid'], $st);
            $dec = json_decode($raw, true);

            return is_array($dec) ? $dec : ['accepted' => -1, 'paths' => []];
         };

         $SwapDest = $SpawnH1Spy(static function (string $p): array {
            $b = "DEST:{$p}";
            $l = strlen($b);

            return ["HTTP/1.1 200 OK\r\nContent-Length: {$l}\r\nConnection: close\r\n\r\n{$b}", true];
         });
         $swapDestPort = $SwapDest['port'];

         $SwapMain = $SpawnH1Spy(static function (string $p) use ($swapDestPort): array {
            if ($p === '/cross-start') {
               return ["HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$swapDestPort}/dest-blocked\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", true];
            }
            if ($p === '/same-swap-start') {
               return ["HTTP/1.1 302 Found\r\nLocation: /same-swap-secret\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n", false];
            }
            if (str_starts_with($p, '/close-first')) {
               return ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nFIRST", true];
            }
            $b = "OK:{$p}";
            $l = strlen($b);

            return ["HTTP/1.1 200 OK\r\nContent-Length: {$l}\r\nConnection: keep-alive\r\n\r\n{$b}", false];
         });

         $BareSpy = $SpawnH1Spy(static fn (string $p): array => [
            "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK",
            true
         ]);

         try {
            // (a) admit() + maxRetries=1: $Veto swaps Guard (null / new Guard) + returns false, or tightens + returns true
            $CSwapNull = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CSwapNull->timeout = 1.0;
            $CSwapNull->connectTimeout = 1;
            $CSwapNull->maxRetries = 1;
            $CSwapNull->retryDelay = 0.01;
            $CSwapNull->retryJitter = 0.0;
            $CSwapNull->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CSwapNull): bool {
                  $CSwapNull->Guard = null;

                  return false;
               }
            );
            $CSwapNull->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $RSwapNull = $CSwapNull->request('GET', '/admit-swap-null');
            $CSwapNull->abort();

            $CSwapNew = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CSwapNew->timeout = 1.0;
            $CSwapNew->connectTimeout = 1;
            $CSwapNew->maxRetries = 1;
            $CSwapNew->retryDelay = 0.01;
            $CSwapNew->retryJitter = 0.0;
            $CSwapNew->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CSwapNew): bool {
                  $CSwapNew->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);

                  return false;
               }
            );
            $CSwapNew->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $RSwapNew = $CSwapNew->request('GET', '/admit-swap-new');
            $CSwapNew->abort();

            $CSwapTight = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CSwapTight->timeout = 1.0;
            $CSwapTight->connectTimeout = 1;
            $CSwapTight->maxRetries = 1;
            $CSwapTight->retryDelay = 0.01;
            $CSwapTight->retryJitter = 0.0;
            $CSwapTight->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CSwapTight): bool {
                  $CSwapTight->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);

                  return true;
               }
            );
            $CSwapTight->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $RSwapTight = $CSwapTight->request('GET', '/admit-swap-tight');
            $CSwapTight->abort();

            // (b) Cross-origin follow() -> admit(): $Veto swaps Guard + returns false
            $CSwapFollow = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CSwapFollow->timeout = 1.0;
            $CSwapFollow->connectTimeout = 1;
            $CSwapFollow->maxRetries = 1;
            $CSwapFollow->retryDelay = 0.01;
            $CSwapFollow->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CSwapFollow): bool {
                  if ($Hop->hop === 1) {
                     $CSwapFollow->Guard = new Guard(ports: [], scopes: [Scopes::Loopback]);

                     return false;
                  }

                  return true;
               }
            );
            $CSwapFollow->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $RSwapFollow = $CSwapFollow->request('GET', '/cross-start');
            $CSwapFollow->abort();

            // (c) Same-origin H1 keep-alive judge(): $Veto tightens Guard on hop 1 and returns true
            $CH1SwapJudge = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CH1SwapJudge->timeout = 1.0;
            $CH1SwapJudge->connectTimeout = 1;
            $CH1SwapJudge->Guard = new Guard(
               ports: [],
               scopes: [Scopes::Loopback],
               Veto: static function (Hop $Hop) use ($CH1SwapJudge): bool {
                  if ($Hop->hop === 1) {
                     $CH1SwapJudge->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
                  }

                  return true;
               }
            );
            $CH1SwapJudge->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $RH1SwapJudge = $CH1SwapJudge->request('GET', '/same-swap-start');
            $CH1SwapJudge->abort();

            // (d) Event-driven keep-alive finalize(): $Veto swaps Guard + returns false / true
            $kaSwapReplies = [];
            foreach ([false, true] as $vetoRet) {
               $lbl = $vetoRet ? 'true' : 'false';
               $rep = [];
               $CKA = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $CKA->connectTimeout = 1;
               $CKA->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
               $CKA->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CKA, &$rep, $vetoRet, $lbl): void {
                  $rep[] = [$Req->URI, $Res->code, $Res->refusal, $Res->status];
                  if (count($rep) === 1) {
                     $CKA->Guard = new Guard(
                        ports: [],
                        scopes: [Scopes::Loopback],
                        Veto: static function (Hop $Hop) use ($CKA, $vetoRet): bool {
                           $CKA->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);

                           return $vetoRet;
                        }
                     );
                     $CKA->request('GET', "/ka-swap-{$lbl}");
                  }
                  else {
                     $CKA->Event->destroy();
                  }
               });
               $CKA->request('GET', "/ka-init-{$lbl}");
               if ($CKA->connect() !== false) {
                  $CKA->Event->loop();
               }
               $CKA->abort();
               $kaSwapReplies[$lbl] = $rep;
            }

            // (e) Event-driven move() onClientConnect: $Veto swaps Guard + returns false / true
            $moveSwapReplies = [];
            foreach ([false, true] as $vetoRet) {
               $lbl = $vetoRet ? 'true' : 'false';
               $rep = [];
               $conns = 0;
               $CM = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $CM->connectTimeout = 1;
               $CM->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
               $CM->on(Events::ClientConnect, static function () use ($CM, &$conns, $vetoRet): void {
                  $conns++;
                  if ($conns === 2) {
                     $CM->Guard = new Guard(
                        ports: [],
                        scopes: [Scopes::Loopback],
                        Veto: static function (Hop $Hop) use ($CM, $vetoRet): bool {
                           $CM->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);

                           return $vetoRet;
                        }
                     );
                  }
               });
               $CM->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CM, &$rep, $lbl): void {
                  $rep[] = [$Req->URI, $Res->code, $Res->refusal, $Res->status];
                  if (count($rep) === 1) {
                     $CM->request('GET', "/move-swap-{$lbl}");
                  }
                  else {
                     $CM->Event->destroy();
                  }
               });
               $CM->request('GET', "/close-first-{$lbl}");
               if ($CM->connect() !== false) {
                  $CM->Event->loop();
               }
               $CM->abort();
               $moveSwapReplies[$lbl] = $rep;
            }

            // (f) Event-driven move() refusal still chains follow-up request prepared in onResponse
            $moveChainReplies = [];
            $moveChainConns = 0;
            $CMChain = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CMChain->connectTimeout = 1;
            $CMChain->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $CMChain->on(Events::ClientConnect, static function () use ($CMChain, &$moveChainConns): void {
               $moveChainConns++;
               if ($moveChainConns === 2) {
                  $CMChain->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
               }
            });
            $CMChain->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CMChain, &$moveChainReplies): void {
               $moveChainReplies[] = [$Req->URI, $Res->code, $Res->Body->raw, $Res->refusal, $Res->status];
               if (count($moveChainReplies) === 1) {
                  $CMChain->request('GET', '/move-chain-blocked');
               }
               else if (count($moveChainReplies) === 2) {
                  $CMChain->Guard = null;
                  $CMChain->request('GET', '/move-chain-ok');
               }
               else {
                  $CMChain->Event->destroy();
               }
            });
            $CMChain->request('GET', '/close-first-chain');
            if ($CMChain->connect() !== false) {
               $CMChain->Event->loop();
            }
            $CMChain->abort();

            // (g) Bare connect() and start() ($Carried === null): onClientConnect refusal + onResponse queuing /bare-next opens NO 2nd socket
            $bareConnReplies = [];
            $bareConnCount = 0;
            $CBare1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CBare1->connectTimeout = 1;
            $CBare1->configure(new Configs(host: '127.0.0.1', port: $BareSpy['port']));
            $CBare1->on(Events::ClientConnect, static function () use ($CBare1, &$bareConnCount): void {
               $bareConnCount++;
               if ($bareConnCount === 1) {
                  $CBare1->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
               }
            });
            $CBare1->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CBare1, &$bareConnReplies): void {
               $bareConnReplies[] = [$Req->URI, $Res->code, $Res->refusal, $Res->status];
               if (count($bareConnReplies) === 1) {
                  $CBare1->Guard = null;
                  $CBare1->request('GET', '/bare-next-connect');
               }
               else {
                  $CBare1->Event->destroy();
               }
            });
            $CBare1->request('GET', '/bare-blocked-connect');
            $bareConnRet = $CBare1->connect();
            $bareLiveAfterConn = count($CBare1->Connections->Connections);
            $CBare1->abort();

            $bareStartReplies = [];
            $bareStartCount = 0;
            $CBare2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CBare2->connectTimeout = 1;
            $CBare2->configure(new Configs(host: '127.0.0.1', port: $BareSpy['port']));
            $CBare2->on(Events::ClientConnect, static function () use ($CBare2, &$bareStartCount): void {
               $bareStartCount++;
               if ($bareStartCount === 1) {
                  $CBare2->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
               }
            });
            $CBare2->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CBare2, &$bareStartReplies): void {
               $bareStartReplies[] = [$Req->URI, $Res->code, $Res->refusal, $Res->status];
               if (count($bareStartReplies) === 1) {
                  $CBare2->Guard = null;
                  $CBare2->request('GET', '/bare-next-start');
               }
               else {
                  $CBare2->Event->destroy();
               }
            });
            $CBare2->request('GET', '/bare-blocked-start');
            $CBare2->start();
            $bareLiveAfterStart = count($CBare2->Connections->Connections);
            $CBare2->abort();

            // (h) Throwing onResponse during finalize() keep-alive refusal closes the live socket cleanly
            $CFinThrow = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CFinThrow->connectTimeout = 1;
            $CFinThrow->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $finThrowCount = 0;
            $CFinThrow->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CFinThrow, &$finThrowCount): void {
               $finThrowCount++;
               if ($finThrowCount === 1) {
                  $CFinThrow->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
                  $CFinThrow->request('GET', '/fin-throw-refused');
               }
               else {
                  throw new RuntimeException('fin-refusal-boom');
               }
            });
            $CFinThrow->request('GET', '/fin-throw-init');
            $finThrowMsg = '';
            try {
               if ($CFinThrow->connect() !== false) {
                  $CFinThrow->Event->loop();
               }
            }
            catch (Throwable $Throwable) {
               $finThrowMsg = $Throwable->getMessage();
            }
            $finThrowLive = count($CFinThrow->Connections->Connections);
            $CFinThrow->abort();

            // (i) Bare connect() refusal: throwing onResponse closes socket; inner connect() in onResponse keeps Event->loop armed and delivers /inner-ok
            $COccThrow = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $COccThrow->connectTimeout = 1;
            $COccThrow->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $COccThrow->on(Events::ClientConnect, static function () use ($COccThrow): void {
               $COccThrow->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
            });
            $COccThrow->on(Events::ResponseReceive, static function (Request $Req, Response $Res): void {
               throw new RuntimeException('occ-refusal-boom');
            });
            $COccThrow->request('GET', '/occ-throw-refused');
            $occThrowMsg = '';
            try {
               $COccThrow->connect();
            }
            catch (Throwable $Throwable) {
               $occThrowMsg = $Throwable->getMessage();
            }
            $occThrowLive = count($COccThrow->Connections->Connections);
            $COccThrow->abort();

            $innerReplies = [];
            $innerConns = 0;
            $CInner = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CInner->connectTimeout = 1;
            $CInner->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $CInner->on(Events::ClientConnect, static function () use ($CInner, &$innerConns): void {
               $innerConns++;
               if ($innerConns === 1) {
                  $CInner->Guard = new Guard(ports: [443], scopes: [Scopes::Public], secureOnly: true);
               }
            });
            $CInner->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CInner, &$innerReplies): void {
               $innerReplies[] = [$Req->URI, $Res->code, $Res->Body->raw, $Res->refusal, $Res->status];
               if (count($innerReplies) === 1) {
                  $CInner->Guard = null;
                  $CInner->request('GET', '/close-first-inner');
                  $CInner->connect();
               }
               else {
                  $CInner->Event->destroy();
               }
            });
            $CInner->request('GET', '/bare-inner-blocked');
            $innerOuterConn = $CInner->connect();
            $innerLoopAfterOuter = $CInner->Event->loop; // @phpstan-ignore-line (property on Select/Poll impl)
            if ($innerLoopAfterOuter) {
               $CInner->Event->loop();
            }
            $innerLiveFinal = count($CInner->Connections->Connections);
            $CInner->abort();

            // (j) move() ($Carried !== null): $Veto calling $Client->request() + clearing Guard + returning false must NOT dial a 3rd socket
            $moveMutReplies = [];
            $moveMutConns = 0;
            $CMMut = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $CMMut->connectTimeout = 1;
            $CMMut->configure(new Configs(host: '127.0.0.1', port: $SwapMain['port']));
            $CMMut->on(Events::ClientConnect, static function () use ($CMMut, &$moveMutConns): void {
               $moveMutConns++;
               if ($moveMutConns === 2) {
                  $CMMut->Guard = new Guard(
                     ports: [],
                     scopes: [Scopes::Loopback],
                     Veto: static function (Hop $Hop) use ($CMMut): bool {
                        $CMMut->Guard = null;
                        $CMMut->request('GET', '/move-veto-sneaky');

                        return false;
                     }
                  );
               }
            });
            $CMMut->on(Events::ResponseReceive, static function (Request $Req, Response $Res) use ($CMMut, &$moveMutReplies): void {
               $moveMutReplies[] = [$Req->URI, $Res->code, $Res->refusal, $Res->status];
               if (count($moveMutReplies) === 1) {
                  $CMMut->request('GET', '/move-veto-blocked');
               }
               else {
                  $CMMut->Event->destroy();
               }
            });
            $CMMut->request('GET', '/close-first-mut');
            if ($CMMut->connect() !== false) {
               $CMMut->Event->loop();
            }
            $moveMutLive = count($CMMut->Connections->Connections);
            $CMMut->abort();
         }
         finally {
            $swapMainStats = $StopH1Spy($SwapMain);
            $swapDestStats = $StopH1Spy($SwapDest);
            $bareStats = $StopH1Spy($BareSpy);
         }

         $swapMainPaths = is_array($swapMainStats['paths'] ?? null) ? $swapMainStats['paths'] : [];
         $swapDestPaths = is_array($swapDestStats['paths'] ?? null) ? $swapDestStats['paths'] : [];
         $barePaths = is_array($bareStats['paths'] ?? null) ? $bareStats['paths'] : [];
         $swapLeaked = in_array('/admit-swap-null', $swapMainPaths, true)
            || in_array('/admit-swap-new', $swapMainPaths, true)
            || in_array('/admit-swap-tight', $swapMainPaths, true)
            || in_array('/same-swap-secret', $swapMainPaths, true)
            || in_array('/ka-swap-false', $swapMainPaths, true)
            || in_array('/ka-swap-true', $swapMainPaths, true)
            || in_array('/move-swap-false', $swapMainPaths, true)
            || in_array('/move-swap-true', $swapMainPaths, true)
            || in_array('/move-chain-blocked', $swapMainPaths, true)
            || in_array('/fin-throw-refused', $swapMainPaths, true)
            || in_array('/occ-throw-refused', $swapMainPaths, true)
            || in_array('/bare-inner-blocked', $swapMainPaths, true)
            || in_array('/move-veto-blocked', $swapMainPaths, true)
            || in_array('/move-veto-sneaky', $swapMainPaths, true);

         yield assert(
            assertion: $RSwapNull->code === 0 && $RSwapNull->refusal === Reasons::Redirect && $RSwapNull->status === 'Redirect Refused'
               && $RSwapNew->code === 0 && $RSwapNew->refusal === Reasons::Redirect && $RSwapNew->status === 'Redirect Refused'
               && $RSwapTight->code === 0 && $RSwapTight->refusal === Reasons::Redirect && $RSwapTight->status === 'Redirect Refused'
               && $RSwapFollow->code === 0 && $RSwapFollow->refusal === Reasons::Redirect && $RSwapFollow->status === 'Redirect Refused'
               && $swapDestPaths === []
               && $RH1SwapJudge->code === 0 && $RH1SwapJudge->refusal === Reasons::Redirect && $RH1SwapJudge->status === 'Redirect Refused'
               && count($kaSwapReplies['false']) === 2 && ($kaSwapReplies['false'][1] ?? null) === ['/ka-swap-false', 0, Reasons::Redirect, 'Redirect Refused']
               && count($kaSwapReplies['true']) === 2 && ($kaSwapReplies['true'][1] ?? null) === ['/ka-swap-true', 0, Reasons::Redirect, 'Redirect Refused']
               && count($moveSwapReplies['false']) === 2 && ($moveSwapReplies['false'][1] ?? null) === ['/move-swap-false', 0, Reasons::Redirect, 'Redirect Refused']
               && count($moveSwapReplies['true']) === 2 && ($moveSwapReplies['true'][1] ?? null) === ['/move-swap-true', 0, Reasons::Redirect, 'Redirect Refused']
               && $moveChainConns === 3 && count($moveChainReplies) === 3
               && ($moveChainReplies[0] ?? null) === ['/close-first-chain', 200, 'FIRST', null, 'OK']
               && ($moveChainReplies[1] ?? null) === ['/move-chain-blocked', 0, '', Reasons::Scheme, 'Scheme Refused']
               && ($moveChainReplies[2] ?? null) === ['/move-chain-ok', 200, 'OK:/move-chain-ok', null, 'OK']
               && $bareConnRet === false && $bareConnCount === 1 && $bareLiveAfterConn === 0
               && $bareConnReplies === [['/bare-blocked-connect', 0, Reasons::Scheme, 'Scheme Refused']]
               && $bareStartCount === 1 && $bareLiveAfterStart === 0
               && $bareStartReplies === [['/bare-blocked-start', 0, Reasons::Scheme, 'Scheme Refused']]
               && ($bareStats['accepted'] ?? -1) === 2 && $barePaths === []
               && $finThrowMsg === 'fin-refusal-boom' && $finThrowLive === 0
               && $occThrowMsg === 'occ-refusal-boom' && $occThrowLive === 0
               && $innerOuterConn === false && $innerLoopAfterOuter === true && $innerConns === 2 && $innerLiveFinal === 0
               && $innerReplies === [
                  ['/bare-inner-blocked', 0, '', Reasons::Scheme, 'Scheme Refused'],
                  ['/close-first-inner', 200, 'FIRST', null, 'OK'],
               ]
               && $moveMutConns === 2 && $moveMutLive === 0
               && $moveMutReplies === [
                  ['/close-first-mut', 200, null, 'OK'],
                  ['/move-veto-blocked', 0, Reasons::Redirect, 'Redirect Refused'],
               ]
               && $swapLeaked === false,
            description: 'Guard swap inside $Veto preserves typed Reasons::Redirect without retries or dropped callbacks across admit(), follow(), finalize(), onClientConnect, and H1 judge(); bare connect()/start() refusal opens no extra socket, supports inner connect() and exception-safe close, and move() clears stale fresh requests'
         );
      }
      finally {
         $Reap($Origin);
         $Reap($TLS);
         $victimHits = $Reap($Victim);
      }

      // @ 13. Victim hit count proves ONLY the explicitly allowed calls reached 127.0.0.2 (3 hits: direct after taint, taint:false control, cross-origin trace)
      yield assert(
         assertion: $victimHits === 3,
         description: "Victim 127.0.0.2 received strictly the 3 allowed calls and 0 blocked calls (actual={$victimHits})"
      );
   }
);
