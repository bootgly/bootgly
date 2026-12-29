<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Atomic\RedirectResolutionLiteralsAndPort;


use const NAN;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;
use function array_filter;
use function array_values;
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
use function json_encode;
use function ord;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function str_contains;
use function str_replace;
use function stream_select;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function substr;
use function unpack;
use function usleep;
use Closure;
use Generator;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;


return new Test(
   description: 'It should apply $Resolution, $port and $resolveLiterals on every HTTP redirect hop and clean up cleanly when $Resolution throws',
   test: new Assertions(Case: function (): Generator {
      // ! Helper: fork origin + victim servers with a stop-pair (no fixed-sleep race, clean FD hygiene + reaping)
      $RunRedirect = static function (string $location, Closure $Policy, bool $resolveLiterals = true): array {
         $Origin = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
         $Victim = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
         $StopPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Origin !== false && $Victim !== false && $StopPair !== false);
         $originPort = (int) explode(':', (string) stream_socket_get_name($Origin, false))[1];
         $victimPort = (int) explode(':', (string) stream_socket_get_name($Victim, false))[1];

         $target = str_replace('{victimPort}', (string) $victimPort, $location);
         $pidOrigin = -1;
         $pidVictim = -1;
         $s2 = 0;

         try {
            $pidOrigin = pcntl_fork();
            assert($pidOrigin >= 0);
            if ($pidOrigin === 0) {
               fclose($Victim);
               fclose($StopPair[0]);
               fclose($StopPair[1]);
               for ($i = 0; $i < 2; $i++) {
                  $Peer = @stream_socket_accept($Origin, 5);
                  if (is_resource($Peer) === false) {
                     break;
                  }
                  $req = (string) @fread($Peer, 4096);
                  if (str_contains($req, 'GET /ok')) {
                     fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
                  }
                  else {
                     fwrite($Peer, "HTTP/1.1 302 Found\r\nLocation: {$target}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                  }
                  fclose($Peer);
               }
               fclose($Origin);
               exit(0);
            }

            $pidVictim = pcntl_fork();
            assert($pidVictim >= 0);
            if ($pidVictim === 0) {
               fclose($Origin);
               fclose($StopPair[0]);
               $hits = 0;
               $deadline = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $deadline) {
                  $Read = [$Victim, $StopPair[1]];
                  $Write = $Except = null;
                  if (@stream_select($Read, $Write, $Except, 1, 0) < 1) {
                     continue;
                  }
                  if (in_array($Victim, $Read, true)) {
                     $Peer = @stream_socket_accept($Victim, 0);
                     if (is_resource($Peer)) {
                        $hits++;
                        @fread($Peer, 4096);
                        fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\nSECRET");
                        fclose($Peer);
                     }
                  }
                  if (in_array($StopPair[1], $Read, true)) {
                     break;
                  }
               }
               fclose($StopPair[1]);
               fclose($Victim);
               exit($hits);
            }
            fclose($Origin);
            fclose($Victim);
            fclose($StopPair[1]);

            $seen = [];
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Client->timeout = 2;
            $Client->connectTimeout = 1;
            $Client->maxRedirects = 3;
            $Client->resolveLiterals = $resolveLiterals;
            $Client->Resolution = static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use ($Policy, $originPort, $victimPort, &$seen): array {
               $seen[] = [$host, $port];

               return $Policy($host, $Wait, $deadline, $Reactor, $port, $originPort, $victimPort);
            };
            $Client->configure(new Configs(host: 'origin.example.test', port: $originPort));

            $threw = null;
            $Response = null;
            try {
               $Response = $Client->request('GET', '/start');
            }
            catch (RuntimeException $Exception) {
               $threw = $Exception->getMessage();
            }

            // @ Client must restore $Home and remain usable for the next request
            $After = $Client->request('GET', '/ok');

            @fwrite($StopPair[0], '1');
            fclose($StopPair[0]);
            $StopPair[0] = null;

            pcntl_waitpid($pidOrigin, $s1);
            $pidOrigin = -1;
            pcntl_waitpid($pidVictim, $s2);
            $pidVictim = -1;

            return [
               'originPort' => $originPort,
               'victimPort' => $victimPort,
               'code' => $Response?->code,
               'status' => $Response?->status,
               'body' => $Response?->Body->raw,
               'threw' => $threw,
               'after' => [$After->code, $After->Body->raw],
               'victimHits' => pcntl_wexitstatus($s2),
               'seen' => $seen,
            ];
         }
         finally {
            if (is_resource($StopPair[0] ?? null)) {
               @fwrite($StopPair[0], '1');
               fclose($StopPair[0]);
            }
            if ($pidOrigin > 0) {
               pcntl_waitpid($pidOrigin, $s1);
            }
            if ($pidVictim > 0) {
               pcntl_waitpid($pidVictim, $s2);
            }
         }
      };

      $DNS = new DNS_Client_CLI();
      // ! Pure address-scope SSRF policy (NO port shortcut) so literal hops genuinely run DNS_Client_CLI + Resolver::classify()
      $SSRFPolicy = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $port,
         int $originPort,
         int $victimPort
      ) use ($DNS): array {
         if ($host === 'origin.example.test' && $port === $originPort) {
            return ['127.0.0.1'];
         }

         return array_values(array_filter(
            $DNS->resolve($host, $Wait, $deadline, $Reactor, $port),
            static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
         ));
      };
      // ! Port policy for same-hostname port-pivot tests
      $PortPolicy = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $port,
         int $originPort,
         int $victimPort
      ): array {
         if ($host === 'origin.example.test' && $port === $originPort) {
            return ['127.0.0.1'];
         }

         return [];
      };

      // @ 1. Redirect to IPv4 literal is vetted by DNS_Client_CLI + Resolver::classify() and refused with 0 hits
      $R1 = $RunRedirect('http://127.0.0.1:{victimPort}/secret', $SSRFPolicy);
      $r1Report = (string) json_encode($R1);
      yield new Assertion(
         description: 'redirect to IPv4 literal is vetted by $Resolution + $resolveLiterals and blocked with 0 victim hits',
         fallback: "IPv4 literal redirect escaped: {$r1Report}"
      )
         ->expect([
            $R1['code'],
            $R1['status'],
            $R1['victimHits'],
            $R1['seen'][1] ?? null,
            $R1['after'],
         ])
         ->to->be([0, 'Redirect Failed', 0, ['127.0.0.1', $R1['victimPort']], [200, 'OK']])
         ->assert();

      // @ 2. Redirect to bracketed IPv4-mapped IPv6 literal is vetted by DNS_Client_CLI + Resolver::classify() and refused with 0 hits
      $R2 = $RunRedirect('http://[::ffff:127.0.0.1]:{victimPort}/secret', $SSRFPolicy);
      $r2Report = (string) json_encode($R2);
      yield new Assertion(
         description: 'redirect to bracketed IPv4-mapped IPv6 literal is vetted by DNS_Client_CLI + Resolver::classify() and blocked with 0 victim hits',
         fallback: "Mapped IPv6 literal redirect escaped: {$r2Report}"
      )
         ->expect([
            $R2['code'],
            $R2['status'],
            $R2['victimHits'],
            $R2['seen'][1] ?? null,
            $R2['after'],
         ])
         ->to->be([0, 'Redirect Failed', 0, ['[::ffff:127.0.0.1]', $R2['victimPort']], [200, 'OK']])
         ->assert();

      // @ 2b. Cross-origin redirects to IPv4 and mapped IPv6 literals are ALWAYS vetted by $Resolution even when $resolveLiterals === false (D33 NET-H1)
      $R1Default = $RunRedirect('http://127.0.0.1:{victimPort}/secret', $SSRFPolicy, resolveLiterals: false);
      $R2Default = $RunRedirect('http://[::ffff:127.0.0.1]:{victimPort}/secret', $SSRFPolicy, resolveLiterals: false);
      yield new Assertion(
         description: 'cross-origin redirect to IPv4 and mapped IPv6 literals is vetted by $Resolution even with default $resolveLiterals = false',
         fallback: 'IP literal redirect bypassed $Resolution when $resolveLiterals = false: ' . json_encode([$R1Default, $R2Default])
      )
         ->expect([
            $R1Default['code'],
            $R1Default['status'],
            $R1Default['victimHits'],
            $R1Default['seen'][1] ?? null,
            $R1Default['after'],
            $R2Default['code'],
            $R2Default['status'],
            $R2Default['victimHits'],
            $R2Default['seen'][1] ?? null,
            $R2Default['after'],
         ])
         ->to->be([
            0, 'Redirect Failed', 0, ['127.0.0.1', $R1Default['victimPort']], [200, 'OK'],
            0, 'Redirect Failed', 0, ['[::ffff:127.0.0.1]', $R2Default['victimPort']], [200, 'OK'],
         ])
         ->assert();

      // @ 2c. Caller-configured IP literal home resets $redirected across restore() and configure()/adopt() when $resolveLiterals = false (M2c/M2d)
      $IpHome = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      assert($IpHome !== false);
      $ipHomePort = (int) explode(':', (string) stream_socket_get_name($IpHome, false))[1];
      $pidIpHome = pcntl_fork();
      assert($pidIpHome >= 0);
      if ($pidIpHome === 0) {
         for ($i = 0; $i < 4; $i++) {
            $Peer = @stream_socket_accept($IpHome, 5);
            if (is_resource($Peer) === false) {
               break;
            }
            $req = (string) @fread($Peer, 4096);
            if (str_contains($req, 'GET /redir')) {
               fwrite($Peer, "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.2:1/blocked\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else {
               fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
            }
            fclose($Peer);
         }
         fclose($IpHome);
         exit(0);
      }
      fclose($IpHome);
      try {
         $ipSeen = [];
         $reconfigureOnHop = false;
         $IpClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $IpClient->timeout = 2;
         $IpClient->connectTimeout = 1;
         $IpClient->maxRedirects = 2;
         $IpClient->resolveLiterals = false;
         $IpClient->Resolution = static function (string $host) use (&$ipSeen, &$reconfigureOnHop, $IpClient, $ipHomePort): array {
            $ipSeen[] = $host;
            if ($reconfigureOnHop) {
               // Mid-hop configure() exercises adopt() while $this->Home !== null (kills M2d)
               $reconfigureOnHop = false;
               $IpClient->configure(new Configs(host: '127.0.0.1', port: $ipHomePort));
            }

            return [];
         };
         $IpClient->configure(new Configs(host: '127.0.0.1', port: $ipHomePort));
         $IpBlocked = $IpClient->request('GET', '/redir');
         // After blocked cross-origin redirect, restore() clears $redirected so direct IP home works again
         $IpAfterRestore = $IpClient->request('GET', '/ok');
         // Mid-hop configure() inside $Resolution calls adopt() while $Home is active -> clears $redirected (M2d)
         $reconfigureOnHop = true;
         $IpMidHop = $IpClient->request('GET', '/redir');
         $IpAfterAdopt = $IpClient->request('GET', '/ok');

         yield new Assertion(
            description: 'caller-configured IP literal home resets $redirected after restore() and mid-hop configure()/adopt() when $resolveLiterals = false',
            fallback: 'stale $redirected broke subsequent caller-configured IP literal request!'
         )
            ->expect([
               $IpBlocked->code,
               $IpBlocked->status,
               $ipSeen,
               $IpAfterRestore->code,
               $IpAfterRestore->Body->raw,
               $IpMidHop->code,
               $IpAfterAdopt->code,
               $IpAfterAdopt->Body->raw,
            ])
            ->to->be([0, 'Redirect Failed', ['127.0.0.2', '127.0.0.2'], 200, 'OK', 0, 200, 'OK'])
            ->assert();
      }
      finally {
         pcntl_waitpid($pidIpHome, $sIpHome);
      }

      // @ 3. Redirect to same hostname on a disallowed port is vetted with the target port and blocked
      $R3 = $RunRedirect('http://origin.example.test:{victimPort}/secret', $PortPolicy);
      $r3Report = (string) json_encode($R3);
      yield new Assertion(
         description: 'redirect to a disallowed port on the same hostname is blocked via the 5th $port argument',
         fallback: "Disallowed-port redirect escaped: {$r3Report}"
      )
         ->expect([
            $R3['code'],
            $R3['status'],
            $R3['victimHits'],
            $R3['seen'][1] ?? null,
            $R3['after'],
         ])
         ->to->be([0, 'Redirect Failed', 0, ['origin.example.test', $R3['victimPort']], [200, 'OK']])
         ->assert();

      // @ 4. Allowed cross-origin redirect to a vetted IP literal succeeds
      $AllowPolicy = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $port,
         int $originPort,
         int $victimPort
      ) use ($DNS): array {
         if ($host === 'origin.example.test' && $port === $originPort) {
            return ['127.0.0.1'];
         }
         if ($host === '127.0.0.1' && $port === $victimPort) {
            return $DNS->resolve($host, $Wait, $deadline, $Reactor, $port);
         }

         return [];
      };
      $R4 = $RunRedirect('http://127.0.0.1:{victimPort}/secret', $AllowPolicy);
      $r4Report = (string) json_encode($R4);
      yield new Assertion(
         description: 'redirect to an explicitly allowed IP literal and port succeeds',
         fallback: "Allowed literal redirect failed: {$r4Report}"
      )
         ->expect([$R4['code'], $R4['body'], $R4['victimHits'], $R4['after']])
         ->to->be([200, 'SECRET', 1, [200, 'OK']])
         ->assert();

      // @ 5. Throwing $Resolution on a cross-origin redirect hop unwinds cleanly, restores $Home, and leaves the client reusable
      $ThrowPolicy = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $port,
         int $originPort,
         int $victimPort
      ): array {
         if ($host === 'origin.example.test' && $port === $originPort) {
            return ['127.0.0.1'];
         }

         throw new RuntimeException("policy refused {$host}:{$port}");
      };
      $R5 = $RunRedirect('http://127.0.0.1:{victimPort}/secret', $ThrowPolicy);
      $r5Report = (string) json_encode($R5);
      yield new Assertion(
         description: 'throwing $Resolution on a cross-origin redirect hop propagates cleanly, restores Home, and keeps the client reusable',
         fallback: "Throwing redirect policy left dirty state: {$r5Report}"
      )
         ->expect([
            $R5['threw'],
            $R5['victimHits'],
            $R5['after'],
         ])
         ->to->be(["policy refused 127.0.0.1:{$R5['victimPort']}", 0, [200, 'OK']])
         ->assert();

      // @ 6. aim() strips brackets ONLY for valid bracketed IPv6 literals in default TLS peer_name
      $PeerClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
      $PeerClient->configure(new Configs(host: '[::1]', port: 443, secure: []));
      $peerV6 = $PeerClient->secure['peer_name'] ?? null;
      $PeerClient->configure(new Configs(host: '[example.com]', port: 443, secure: []));
      $peerHost = $PeerClient->secure['peer_name'] ?? null;
      $PeerClient->configure(new Configs(host: '[127.0.0.1]', port: 443, secure: []));
      $peerV4 = $PeerClient->secure['peer_name'] ?? null;
      yield new Assertion(
         description: 'aim() strips brackets only for valid IPv6 literals when defaulting TLS peer_name',
         fallback: 'HTTP_Client_CLI::aim() defaulted peer_name unexpectedly!'
      )
         ->expect([$peerV6, $peerHost, $peerV4])
         ->to->be(['::1', '[example.com]', '[127.0.0.1]'])
         ->assert();

      // ! Local HTTP server for throwing-$Resolution lifecycle tests (initial, warm, same-origin redirect, promote, retry, stale replay)
      $Server = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $Stop = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($Server !== false && $Stop !== false);
      $srvPort = (int) explode(':', (string) stream_socket_get_name($Server, false))[1];

      $pidSrv = -1;
      try {
         $pidSrv = pcntl_fork();
         assert($pidSrv >= 0);
         if ($pidSrv === 0) {
            fclose($Stop[0]);
            $deadline = hrtime(true) + 15_000_000_000;
            while (hrtime(true) < $deadline) {
               $Read = [$Server, $Stop[1]];
               $Write = $Except = null;
               if (@stream_select($Read, $Write, $Except, 1, 0) < 1) {
                  continue;
               }
               if (in_array($Stop[1], $Read, true)) {
                  break;
               }
               if (in_array($Server, $Read, true) === false) {
                  continue;
               }
               $Peer = @stream_socket_accept($Server, 0);
               if (is_resource($Peer) === false) {
                  continue;
               }
               $req = (string) @fread($Peer, 4096);
               if (str_contains($req, 'GET /same-redirect')) {
                  fwrite($Peer, "HTTP/1.1 302 Found\r\nLocation: /ok\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
               }
               else if (str_contains($req, 'GET /retry-503')) {
                  fwrite($Peer, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 4\r\nConnection: close\r\n\r\nbusy");
               }
               else if (str_contains($req, 'GET /keep-then-drop')) {
                  fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nKEEP");
                  // @ Wait for the reused request's bytes, then hang up before answering so onClientDisconnect triggers replay()
                  $R2 = [$Peer];
                  $W2 = $E2 = null;
                  if (@stream_select($R2, $W2, $E2, 2, 0) > 0) {
                     @fread($Peer, 4096);
                  }
               }
               else {
                  fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
               }
               fclose($Peer);
            }
            fclose($Stop[1]);
            fclose($Server);
            exit(0);
         }
         fclose($Server);
         fclose($Stop[1]);

         $DiscardSink = static function (): void {};

         // @ 7. Throwing $Resolution on initial request(), warm(), and same-origin closing redirect (with Sink + idleTimeout)
         $throwInitial = true;
         $C7a = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C7a->timeout = 2;
         $C7a->connectTimeout = 1;
         $C7a->resolveLiterals = true;
         $C7a->Resolution = static function () use (&$throwInitial): array {
            if ($throwInitial) {
               throw new RuntimeException('initial refused');
            }

            return ['127.0.0.1'];
         };
         $C7a->configure(new Configs(host: '127.0.0.1', port: $srvPort));
         $C7a->idleTimeout = 2;
         $err7a = null;
         try {
            $C7a->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/ok');
         }
         catch (RuntimeException $Exception) {
            $err7a = $Exception->getMessage();
         }
         $C7a->idleTimeout = 0;
         $throwInitial = false;
         $ok7a = $C7a->request('GET', '/ok');

         $throwWarm = true;
         $C7b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C7b->timeout = 2;
         $C7b->connectTimeout = 1;
         $C7b->resolveLiterals = true;
         $C7b->Resolution = static function () use (&$throwWarm): array {
            if ($throwWarm) {
               throw new RuntimeException('warm refused');
            }

            return ['127.0.0.1'];
         };
         $C7b->configure(new Configs(host: '127.0.0.1', port: $srvPort, pool: ['min' => 1, 'max' => 2]));
         $C7b->idleTimeout = 2;
         $err7b = null;
         try {
            $C7b->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/ok');
         }
         catch (RuntimeException $Exception) {
            $err7b = $Exception->getMessage();
         }
         $C7b->idleTimeout = 0;
         $throwWarm = false;
         $ok7b = $C7b->request('GET', '/ok');

         $sameCalls = 0;
         $C7c = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C7c->timeout = 2;
         $C7c->connectTimeout = 1;
         $C7c->maxRedirects = 3;
         $C7c->resolveLiterals = true;
         $C7c->Resolution = static function () use (&$sameCalls): array {
            $sameCalls++;
            if ($sameCalls === 2) {
               throw new RuntimeException('same-origin redirect refused');
            }

            return ['127.0.0.1'];
         };
         $C7c->configure(new Configs(host: '127.0.0.1', port: $srvPort));
         $C7c->idleTimeout = 2;
         $err7c = null;
         try {
            $C7c->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/same-redirect');
         }
         catch (RuntimeException $Exception) {
            $err7c = $Exception->getMessage();
         }
         $C7c->idleTimeout = 0;
         $ok7c = $C7c->request('GET', '/ok');

         yield new Assertion(
            description: 'throwing $Resolution cleans up initial request(), warm(), and same-origin closing redirect with Sink + idleTimeout',
            fallback: 'Initial/warm/same-origin throwing $Resolution failed cleanup!'
         )
            ->expect([
               $err7a, [$ok7a->code, $ok7a->Body->raw],
               $err7b, [$ok7b->code, $ok7b->Body->raw],
               $err7c, [$ok7c->code, $ok7c->Body->raw],
            ])
            ->to->be([
               'initial refused', [200, 'OK'],
               'warm refused', [200, 'OK'],
               'same-origin redirect refused', [200, 'OK'],
            ])
            ->assert();

         // @ 8. Throwing $Resolution in promote() inside drain() exits cleanly on BOTH buffered fast-lane & streaming-lane and follow-up drain() finishes stranded queued items
         $promoteBufCalls = 0;
         $C8a = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C8a->timeout = 2;
         $C8a->connectTimeout = 1;
         $C8a->resolveLiterals = true;
         $C8a->Resolution = static function () use (&$promoteBufCalls): array {
            $promoteBufCalls++;
            if ($promoteBufCalls === 2) {
               throw new RuntimeException('promote buffered refused');
            }

            return ['127.0.0.1'];
         };
         $C8a->configure(new Configs(host: '127.0.0.1', port: $srvPort, pool: ['min' => 0, 'max' => 1]));
         $C8a->batch();
         $B1a = $C8a->request('GET', '/ok');
         $B2a = $C8a->request('GET', '/ok');
         $B3a = $C8a->request('GET', '/ok');
         $err8a = null;
         try {
            $C8a->drain();
         }
         catch (RuntimeException $Exception) {
            $err8a = $Exception->getMessage();
         }
         $C8a->drain();
         $ok8a = $C8a->request('GET', '/ok');

         $promoteStrCalls = 0;
         $C8b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C8b->timeout = 0;
         $C8b->connectTimeout = 1;
         $C8b->resolveLiterals = true;
         $C8b->Resolution = static function () use (&$promoteStrCalls): array {
            $promoteStrCalls++;
            if ($promoteStrCalls === 2) {
               throw new RuntimeException('promote streamed refused');
            }

            return ['127.0.0.1'];
         };
         $C8b->configure(new Configs(host: '127.0.0.1', port: $srvPort, pool: ['min' => 0, 'max' => 1]));
         $C8b->batch();
         $B1b = $C8b->request('GET', '/ok');
         $C8b->idleTimeout = 2;
         $B2b = $C8b->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/ok');
         $b3Body = '';
         $B3b = $C8b->on(RequestEvents::Receive, static function (string $chunk) use (&$b3Body): void {
            $b3Body .= $chunk;
         })->request('GET', '/ok');
         $C8b->idleTimeout = 0;
         $err8b = null;
         try {
            $C8b->drain();
         }
         catch (RuntimeException $Exception) {
            $err8b = $Exception->getMessage();
         }
         $C8b->drain();
         $ok8b = $C8b->request('GET', '/ok');

         yield new Assertion(
            description: 'throwing $Resolution in promote() works on both buffered & streaming lanes and follow-up drain() promotes remaining queued requests without hanging',
            fallback: 'promote() throw inside drain() bricked the client or stranded queued requests!'
         )
            ->expect([
               $err8a, $B1a->code, $B2a->status, [$B3a->code, $B3a->Body->raw], [$ok8a->code, $ok8a->Body->raw],
               $err8b, $B1b->code, $B2b->status, [$B3b->code, $b3Body], [$ok8b->code, $ok8b->Body->raw],
            ])
            ->to->be([
               'promote buffered refused', 200, 'Connection Failed', [200, 'OK'], [200, 'OK'],
               'promote streamed refused', 200, 'Connection Failed', [200, 'OK'], [200, 'OK'],
            ])
            ->assert();

         // @ 9. Throwing $Resolution in retry() -> replay() inside drain() propagates (never swallowed by Timers::step()) for BOTH buffered & streamed
         $retryBufCalls = 0;
         $C9a = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C9a->timeout = 2;
         $C9a->connectTimeout = 1;
         $C9a->maxRetries = 1;
         $C9a->retryDelay = 0.01;
         $C9a->retryMaxDelay = 0.02;
         $C9a->retryJitter = 0.0;
         $C9a->retryOn = [503];
         $C9a->resolveLiterals = true;
         $C9a->Resolution = static function () use (&$retryBufCalls): array {
            $retryBufCalls++;
            if ($retryBufCalls === 2) {
               throw new RuntimeException('retry buffered refused');
            }

            return ['127.0.0.1'];
         };
         $C9a->configure(new Configs(host: '127.0.0.1', port: $srvPort));
         $err9a = null;
         try {
            $C9a->request('GET', '/retry-503');
         }
         catch (RuntimeException $Exception) {
            $err9a = $Exception->getMessage();
         }
         $ok9a = $C9a->request('GET', '/ok');

         $retryStrCalls = 0;
         $C9b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C9b->timeout = 2;
         $C9b->connectTimeout = 1;
         $C9b->maxRetries = 1;
         $C9b->retryDelay = 0.01;
         $C9b->retryMaxDelay = 0.02;
         $C9b->retryJitter = 0.0;
         $C9b->retryOn = [503];
         $C9b->resolveLiterals = true;
         $C9b->Resolution = static function () use (&$retryStrCalls): array {
            $retryStrCalls++;
            if ($retryStrCalls === 2) {
               throw new RuntimeException('retry streamed refused');
            }

            return ['127.0.0.1'];
         };
         $C9b->configure(new Configs(host: '127.0.0.1', port: $srvPort));
         $C9b->idleTimeout = 2;
         $err9b = null;
         try {
            $C9b->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/retry-503');
         }
         catch (RuntimeException $Exception) {
            $err9b = $Exception->getMessage();
         }
         $C9b->idleTimeout = 0;
         $ok9b = $C9b->request('GET', '/ok');

         yield new Assertion(
            description: 'throwing $Resolution in retry() -> replay() propagates for both buffered and streamed requests and leaves client reusable',
            fallback: 'retry() -> replay() throwing $Resolution was swallowed or hung!'
         )
            ->expect([
               $err9a, [$ok9a->code, $ok9a->Body->raw],
               $err9b, [$ok9b->code, $ok9b->Body->raw],
            ])
            ->to->be([
               'retry buffered refused', [200, 'OK'],
               'retry streamed refused', [200, 'OK'],
            ])
            ->assert();

         // @ 10. Throwing $Resolution in stale keep-alive onClientDisconnect -> replay() inside drain() propagates and leaves client reusable
         $replayCalls = 0;
         $C10 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C10->timeout = 2;
         $C10->connectTimeout = 1;
         $C10->resolveLiterals = true;
         $C10->Resolution = static function () use (&$replayCalls): array {
            $replayCalls++;
            if ($replayCalls === 2) {
               throw new RuntimeException('stale replay refused');
            }

            return ['127.0.0.1'];
         };
         $C10->configure(new Configs(host: '127.0.0.1', port: $srvPort));
         $First = $C10->request('GET', '/keep-then-drop');
         $C10->idleTimeout = 2;
         $err10 = null;
         try {
            $C10->on(RequestEvents::Receive, $DiscardSink)->request('GET', '/ok');
         }
         catch (RuntimeException $Exception) {
            $err10 = $Exception->getMessage();
         }
         $C10->idleTimeout = 0;
         $ok10 = $C10->request('GET', '/ok');

         yield new Assertion(
            description: 'throwing $Resolution in stale keep-alive replay() inside drain() propagates cleanly and leaves client reusable',
            fallback: 'stale keep-alive replay() throwing $Resolution failed or bricked the client!'
         )
            ->expect([$First->code, $First->Body->raw, $err10, [$ok10->code, $ok10->Body->raw]])
            ->to->be([200, 'KEEP', 'stale replay refused', [200, 'OK']])
            ->assert();

         // @ 11. request() catch removes thrown request from a sparse $Queue by key (never stranding or deleting a sibling)
         $sparseCalls = 0;
         $C11 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C11->timeout = 2;
         $C11->connectTimeout = 1;
         $C11->resolveLiterals = true;
         $C11->Resolution = static function () use (&$sparseCalls): array {
            $sparseCalls++;

            return ['127.0.0.1'];
         };
         $C11->configure(new Configs(host: '127.0.0.1', port: $srvPort, pool: ['min' => 0, 'max' => 1]));
         $C11->batch();
         $S1 = $C11->request('GET', '/ok');
         $S2 = $C11->request('GET', '/ok');
         $S3 = $C11->request('GET', '/ok');
         $cancelled = $C11->cancel($S2);
         $C11->deadline = NAN;
         $err11 = false;
         try {
            $C11->request('GET', '/b4-failed');
         }
         catch (InvalidArgumentException) {
            $err11 = true;
         }
         $C11->deadline = null;
         $C11->drain();

         // # 11b (HTTP-18): stranded $H3 in $Queue survives a subsequent batch request() throwing in dial() (unset by key, never array_pop)
         $h18Calls = 0;
         $C11b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C11b->timeout = 2;
         $C11b->connectTimeout = 1;
         $C11b->resolveLiterals = true;
         $C11b->Resolution = static function () use (&$h18Calls): array {
            $h18Calls++;
            if ($h18Calls === 2) {
               throw new RuntimeException('r1l1 #2');
            }
            if ($h18Calls === 3) {
               throw new RuntimeException('r1l1 #3');
            }

            return ['127.0.0.1'];
         };
         $C11b->configure(new Configs(host: '127.0.0.1', port: $srvPort, pool: ['min' => 0, 'max' => 1]));
         $C11b->batch();
         $H1 = $C11b->request('GET', '/ok');
         $H2 = $C11b->request('GET', '/ok');
         $H3 = $C11b->request('GET', '/ok');
         $err11b1 = null;
         try {
            $C11b->drain();
         }
         catch (RuntimeException $Exception) {
            $err11b1 = $Exception->getMessage();
         }
         $C11b->batch();
         $err11b2 = null;
         try {
            $C11b->request('GET', '/throw-dial');
         }
         catch (RuntimeException $Exception) {
            $err11b2 = $Exception->getMessage();
         }
         $C11b->drain();

         // # 11c (HTTP-21): scrap() via abort() clears any recorded $DialException
         $DialProp = new ReflectionProperty(HTTP_Client_CLI::class, 'DialException');
         $DialProp->setValue($C11b, new RuntimeException('stale dial'));
         $C11b->abort();
         $dialCleared = $DialProp->getValue($C11b) === null;

         yield new Assertion(
            description: 'request() catch evicts thrown request from a sparse Queue by key without dropping stranded siblings, and scrap() clears $DialException',
            fallback: 'Sparse Queue eviction on request() throw or scrap() $DialException reset failed!'
         )
            ->expect([
               $cancelled, $err11, $S1->code, $S2->status, [$S3->code, $S3->Body->raw], $sparseCalls,
               $H1->code, $H2->status, $err11b1, $err11b2, [$H3->code, $H3->Body->raw], $dialCleared,
            ])
            ->to->be([
               true, true, 200, 'Cancelled', [200, 'OK'], 2,
               200, 'Connection Failed', 'r1l1 #2', 'r1l1 #3', [200, 'OK'], true,
            ])
            ->assert();
      }
      finally {
         if (is_resource($Stop[0] ?? null)) {
            @fwrite($Stop[0], '1');
            fclose($Stop[0]);
         }
         if ($pidSrv > 0) {
            pcntl_waitpid($pidSrv, $sSrv);
         }
      }

      // ! Minimal HTTP/2 (h2c) frame helpers shared by Assertions 12, 13a, and 14
      $ReadExact = static function ($Peer, int $bytes): string {
         $buf = '';
         while (strlen($buf) < $bytes) {
            $chunk = @fread($Peer, $bytes - strlen($buf));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $buf .= $chunk;
         }

         return $buf;
      };
      $ReadFrame = static function ($Peer) use ($ReadExact): null|array {
         $hdr = $ReadExact($Peer, 9);
         if (strlen($hdr) < 9) {
            return null;
         }
         $len = (ord($hdr[0]) << 16) | (ord($hdr[1]) << 8) | ord($hdr[2]);
         $type = ord($hdr[3]);
         $flags = ord($hdr[4]);
         $sidArr = unpack('N', substr($hdr, 5, 4));
         $stream = is_array($sidArr) ? ((int) $sidArr[1]) & 0x7FFFFFFF : 0;
         $payload = $len > 0 ? $ReadExact($Peer, $len) : '';

         return ['type' => $type, 'flags' => $flags, 'stream' => $stream, 'payload' => $payload];
      };
      $Settings = static function (int $maxStreams): string {
         $body = pack('nN', 3, $maxStreams);

         return "\x00\x00\x06\x04\x00\x00\x00\x00\x00{$body}";
      };
      $SettingsAck = "\x00\x00\x00\x04\x01\x00\x00\x00\x00";
      $Headers200 = static function (int $stream, bool $endStream = true): string {
         $sid = pack('N', $stream);
         $flags = $endStream ? "\x05" : "\x04";

         return "\x00\x00\x01\x01{$flags}{$sid}\x88";
      };
      $DataFrame = static function (int $stream, string $body, bool $endStream = true): string {
         $len = strlen($body);
         $lenBytes = pack('Cn', ($len >> 16) & 0xFF, $len & 0xFFFF);
         $flags = $endStream ? "\x01" : "\x00";
         $sid = pack('N', $stream);

         return "{$lenBytes}\x00{$flags}{$sid}{$body}";
      };
      $Goaway = static function (int $lastStream): string {
         $body = pack('NN', $lastStream, 0);

         return "\x00\x00\x08\x07\x00\x00\x00\x00\x00{$body}";
      };
      $ServeH2 = static function ($Peer, callable $OnStream) use ($ReadExact, $ReadFrame, $Settings, $SettingsAck): void {
         stream_set_timeout($Peer, 3);
         if ($ReadExact($Peer, 24) !== "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n") {
            return;
         }
         fwrite($Peer, $Settings(1));
         while (true) {
            $Frame = $ReadFrame($Peer);
            if ($Frame === null) {
               break;
            }
            if ($Frame['type'] === 4 && ($Frame['flags'] & 1) === 0) {
               fwrite($Peer, $SettingsAck);
               continue;
            }
            if ($Frame['type'] === 1 && ($Frame['flags'] & 1) !== 0) {
               if ($OnStream($Peer, $Frame['stream']) === false) {
                  break;
               }
            }
         }
      };

      // @ 12. Synchronous promote() throw resets $starved via finally so subsequent HTTP/2 SETTINGS(0 -> 1) wakes up (isolated listener + StopPair preventing TCP RST)
      $H2Server12 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $Stop12 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($H2Server12 !== false && $Stop12 !== false);
      $h2Port12 = (int) explode(':', (string) stream_socket_get_name($H2Server12, false))[1];
      $pidH2_12 = -1;
      try {
         $pidH2_12 = pcntl_fork();
         assert($pidH2_12 >= 0);
         if ($pidH2_12 === 0) {
            fclose($Stop12[0]);
            // # Conn 1: answer stream 1, then drop on stream 3
            $P1 = @stream_socket_accept($H2Server12, 5);
            if (is_resource($P1)) {
               $ServeH2($P1, static function ($Peer, int $sid) use ($Headers200): bool {
                  if ($sid === 1) {
                     fwrite($Peer, $Headers200(1));

                     return true;
                  }

                  return false;
               });
               fclose($P1);
            }
            // # Conn 2: answer stream 1 + SETTINGS(0), pause 150ms, send SETTINGS(1), answer stream 3, hold open until Stop12 (no TCP RST)
            $P2 = @stream_socket_accept($H2Server12, 5);
            if (is_resource($P2)) {
               $ServeH2($P2, static function ($Peer, int $sid) use ($Headers200, $Settings): bool {
                  if ($sid === 1) {
                     fwrite($Peer, "{$Headers200(1)}{$Settings(0)}");
                     usleep(150_000);
                     fwrite($Peer, $Settings(1));

                     return true;
                  }
                  fwrite($Peer, $Headers200($sid));

                  return false;
               });
               stream_set_timeout($Stop12[1], 3);
               @fread($Stop12[1], 1);
               fclose($P2);
            }
            fclose($Stop12[1]);
            fclose($H2Server12);
            exit(0);
         }
         fclose($H2Server12);
         fclose($Stop12[1]);

         $h2Calls12 = 0;
         $C12 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C12->timeout = 1.5;
         $C12->connectTimeout = 1;
         $C12->resolveLiterals = true;
         $C12->Resolution = static function () use (&$h2Calls12): array {
            $h2Calls12++;
            if ($h2Calls12 === 2) {
               throw new RuntimeException('h2 refused #2');
            }
            if ($h2Calls12 === 3) {
               throw new RuntimeException('h2 refused #3');
            }

            return ['127.0.0.1'];
         };
         $C12->configure(new Configs(host: '127.0.0.1', port: $h2Port12, pool: ['min' => 0, 'max' => 1], enableHTTP2: true));
         $Warm0 = $C12->request('GET', '/warm0');
         $C12->batch();
         $C12->request('POST', '/drop');
         $C12->request('GET', '/b2');
         $C12->request('GET', '/b3');
         $err12a = null;
         try {
            $C12->drain();
         }
         catch (RuntimeException $Exception) {
            $err12a = $Exception->getMessage();
         }
         $err12b = null;
         try {
            $C12->drain();
         }
         catch (RuntimeException $Exception) {
            $err12b = $Exception->getMessage();
         }
         $Warm12 = $C12->request('GET', '/h2-1');
         $Next12 = $C12->request('GET', '/h2-2');
         @fwrite($Stop12[0], '1');
         fclose($Stop12[0]);
         $Stop12[0] = null;

         yield new Assertion(
            description: 'synchronous promote() throw syncs limit() in finally so subsequent HTTP/2 SETTINGS(0 -> 1) wakes up on the same connection',
            fallback: 'promote() throw left $starved stuck true or failed to reuse the SETTINGS(0 -> 1) connection!'
         )
            ->expect([$Warm0->code, $err12a, $err12b, $Warm12->code, $Next12->code, $h2Calls12])
            ->to->be([200, 'h2 refused #2', 'h2 refused #3', 200, 200, 4])
            ->assert();
      }
      finally {
         if (is_resource($Stop12[0] ?? null)) {
            @fwrite($Stop12[0], '1');
            fclose($Stop12[0]);
         }
         if ($pidH2_12 > 0) {
            pcntl_waitpid($pidH2_12, $sH2_12);
         }
      }

      // @ 13a. Re-entrant promote() via BOTH Pool->acquire() (graceful shutdown after GOAWAY) AND dispatch() (open GOAWAY socket) honor $DialException
      $H2Server13a = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $Stop13a = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($H2Server13a !== false && $Stop13a !== false);
      $h2Port13a = (int) explode(':', (string) stream_socket_get_name($H2Server13a, false))[1];
      $pidH2_13a = -1;
      try {
         $pidH2_13a = pcntl_fork();
         assert($pidH2_13a >= 0);
         if ($pidH2_13a === 0) {
            fclose($Stop13a[0]);
            // # Sub-case A (acquire path): Conn 1 sends HEADERS(200) + GOAWAY + graceful FIN (drain buffered SETTINGS ACK so kernel never sends TCP RST)
            $P1 = @stream_socket_accept($H2Server13a, 5);
            if (is_resource($P1)) {
               $ServeH2($P1, static function ($Peer, int $sid) use ($Headers200, $Goaway): bool {
                  if ($sid === 1) {
                     fwrite($Peer, $Headers200(1));

                     return true;
                  }
                  fwrite($Peer, "{$Headers200($sid)}{$Goaway($sid)}");

                  return false;
               });
               @stream_socket_shutdown($P1, STREAM_SHUT_WR);
               stream_set_timeout($P1, 0, 50_000);
               while (($chunk = @fread($P1, 256)) !== false && $chunk !== '') {
               }
               fclose($P1);
            }
            $P2 = @stream_socket_accept($H2Server13a, 5);
            if (is_resource($P2)) {
               $ServeH2($P2, static function ($Peer, int $sid) use ($Headers200): bool {
                  fwrite($Peer, $Headers200($sid));

                  return false;
               });
               stream_set_timeout($Stop13a[1], 3);
               @fread($Stop13a[1], 1);
               fclose($P2);
            }

            // # Sub-case B (dispatch path): Conn 3 sends HEADERS(200) + GOAWAY and KEEPS SOCKET OPEN until client EOF; Conn 4 serves follow-up drain() and holds until Stop13a
            $P3 = @stream_socket_accept($H2Server13a, 5);
            if (is_resource($P3)) {
               $ServeH2($P3, static function ($Peer, int $sid) use ($Headers200, $Goaway, $ReadFrame): bool {
                  if ($sid === 1) {
                     fwrite($Peer, $Headers200(1));

                     return true;
                  }
                  fwrite($Peer, "{$Headers200($sid)}{$Goaway($sid)}");
                  // @ Keep socket open until client closes it inside dispatch()
                  while ($ReadFrame($Peer) !== null) {
                  }

                  return false;
               });
               fclose($P3);
            }
            $P4 = @stream_socket_accept($H2Server13a, 5);
            if (is_resource($P4)) {
               $ServeH2($P4, static function ($Peer, int $sid) use ($Headers200): bool {
                  fwrite($Peer, $Headers200($sid));

                  return false;
               });
               stream_set_timeout($Stop13a[1], 3);
               @fread($Stop13a[1], 1);
               fclose($P4);
            }
            fclose($Stop13a[1]);
            fclose($H2Server13a);
            exit(0);
         }
         fclose($H2Server13a);
         fclose($Stop13a[1]);

         // # 13a-i: Pool->acquire() close path
         $calls13a1 = 0;
         $C13a1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C13a1->timeout = 2;
         $C13a1->connectTimeout = 1;
         $C13a1->resolveLiterals = true;
         $C13a1->Resolution = static function () use (&$calls13a1): array {
            $calls13a1++;
            if ($calls13a1 === 2) {
               throw new RuntimeException('policy abort acquire');
            }

            return ['127.0.0.1'];
         };
         $C13a1->configure(new Configs(host: '127.0.0.1', port: $h2Port13a, pool: ['min' => 0, 'max' => 1], enableHTTP2: true));
         $W13a1 = $C13a1->request('GET', '/warm');
         $C13a1->batch();
         $GA1 = $C13a1->request('POST', '/goaway-close');
         $GA2 = $C13a1->request('GET', '/g2');
         $GA3 = $C13a1->request('GET', '/g3');
         $err13a1 = null;
         try {
            $C13a1->drain();
         }
         catch (RuntimeException $Exception) {
            $err13a1 = $Exception->getMessage();
         }
         $calls13a1AfterDrain1 = $calls13a1;
         $C13a1->drain();
         @fwrite($Stop13a[0], '1');
         $oneFailedOne200 = ($GA2->status === 'Connection Failed' && $GA3->code === 200)
            || ($GA3->status === 'Connection Failed' && $GA2->code === 200);

         // # 13a-ii: dispatch() retired-GOAWAY close path (socket kept open by server so acquire() returns it live)
         $calls13a2 = 0;
         $C13a2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C13a2->timeout = 2;
         $C13a2->connectTimeout = 1;
         $C13a2->resolveLiterals = true;
         $C13a2->Resolution = static function () use (&$calls13a2): array {
            $calls13a2++;
            if ($calls13a2 === 2) {
               throw new RuntimeException('policy abort dispatch');
            }

            return ['127.0.0.1'];
         };
         $C13a2->configure(new Configs(host: '127.0.0.1', port: $h2Port13a, pool: ['min' => 0, 'max' => 1], enableHTTP2: true));
         $W13a2 = $C13a2->request('GET', '/warm');
         $C13a2->batch();
         $GD1 = $C13a2->request('POST', '/goaway-open');
         $GD2 = $C13a2->request('GET', '/gd2');
         $GD3 = $C13a2->request('GET', '/gd3');
         $err13a2 = null;
         try {
            $C13a2->drain();
         }
         catch (RuntimeException $Exception) {
            $err13a2 = $Exception->getMessage();
         }
         $calls13a2AfterDrain1 = $calls13a2;
         $C13a2->drain();
         @fwrite($Stop13a[0], '2');
         fclose($Stop13a[0]);
         $Stop13a[0] = null;

         yield new Assertion(
            description: 're-entrant promote() via both Pool->acquire() and dispatch() stops immediately on $DialException with 0 extra dials and preserves queued work',
            fallback: 're-entrant promote() via acquire() or dispatch() ignored $DialException!'
         )
            ->expect([
               $W13a1->code, $GA1->code, $err13a1, $calls13a1AfterDrain1, $oneFailedOne200, $calls13a1,
               $W13a2->code, $GD1->code, $err13a2, $calls13a2AfterDrain1, $GD2->code, $GD3->status, $calls13a2,
            ])
            ->to->be([
               200, 200, 'policy abort acquire', 2, true, 3,
               200, 200, 'policy abort dispatch', 2, 200, 'Connection Failed', 3,
            ])
            ->assert();
      }
      finally {
         if (is_resource($Stop13a[0] ?? null)) {
            @fwrite($Stop13a[0], '12');
            fclose($Stop13a[0]);
         }
         if ($pidH2_13a > 0) {
            pcntl_waitpid($pidH2_13a, $sH2_13a);
         }
      }

      // @ 13b. Deterministic same-tick replay() on two disconnecting keep-alive sockets (gated via Sink so both FINs are buffered before Event->loop())
      $PairServer = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $GatePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($PairServer !== false && $GatePair !== false);
      $pairPort = (int) explode(':', (string) stream_socket_get_name($PairServer, false))[1];
      $pidPair = -1;
      try {
         $pidPair = pcntl_fork();
         assert($pidPair >= 0);
         if ($pidPair === 0) {
            fclose($GatePair[0]);
            $Peers = [];
            for ($i = 0; $i < 3; $i++) {
               $P = @stream_socket_accept($PairServer, 3);
               if (is_resource($P) === false) {
                  break;
               }
               stream_set_timeout($P, 2);
               @fread($P, 4096);
               fwrite($P, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nKEEP");
               $Peers[] = $P;
            }
            // @ Read the 2nd request on all 3 sockets, identify the gate socket (/gate) vs the 2 drop sockets
            $got = [];
            $gateIdx = null;
            $deadline = hrtime(true) + 3_000_000_000;
            while (count($got) < count($Peers) && hrtime(true) < $deadline) {
               $Read = [];
               foreach ($Peers as $idx => $P) {
                  if (isset($got[$idx]) === false) {
                     $Read[$idx] = $P;
                  }
               }
               $W = $E = null;
               if (@stream_select($Read, $W, $E, 1, 0) > 0) {
                  foreach ($Read as $idx => $P) {
                     $req = (string) @fread($P, 4096);
                     $got[$idx] = true;
                     if (str_contains($req, 'GET /gate')) {
                        $gateIdx = $idx;
                     }
                  }
               }
            }
            // @ Send Connection: close on /gate (pauses parent inside $Sink), wait for parent's '1' ack from $Sink, close BOTH other sockets, THEN release $GatePair
            if ($gateIdx !== null && isset($Peers[$gateIdx])) {
               fwrite($Peers[$gateIdx], "HTTP/1.1 200 OK\r\nContent-Length: 1\r\nConnection: close\r\n\r\nG");
               fclose($Peers[$gateIdx]);
               unset($Peers[$gateIdx]);
            }
            stream_set_timeout($GatePair[1], 3);
            @fread($GatePair[1], 1);
            foreach ($Peers as $P) {
               fclose($P);
            }
            usleep(5_000);
            @fwrite($GatePair[1], '2');
            fclose($GatePair[1]);
            // @ Serve the follow-up drain() replay of the preserved sibling
            $P4 = @stream_socket_accept($PairServer, 3);
            if (is_resource($P4)) {
               @fread($P4, 4096);
               fwrite($P4, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
               fclose($P4);
            }
            fclose($PairServer);
            exit(0);
         }
         fclose($PairServer);
         fclose($GatePair[1]);

         $pairCalls = 0;
         $C13b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C13b->timeout = 2;
         $C13b->connectTimeout = 1;
         $C13b->resolveLiterals = true;
         $C13b->Resolution = static function () use (&$pairCalls): array {
            $pairCalls++;
            if ($pairCalls === 4) {
               throw new RuntimeException('replay #4 refused');
            }

            return ['127.0.0.1'];
         };
         $C13b->configure(new Configs(host: '127.0.0.1', port: $pairPort, pool: ['min' => 0, 'max' => 3]));
         $C13b->batch();
         $PW0 = $C13b->request('GET', '/warm0');
         $PW1 = $C13b->request('GET', '/warm1');
         $PW2 = $C13b->request('GET', '/warm2');
         $C13b->drain();

         $gated = false;
         $C13b->batch();
         $PR0 = $C13b->on(RequestEvents::Receive, static function () use ($GatePair, &$gated): void {
            if ($gated === false) {
               $gated = true;
               @fwrite($GatePair[0], '1');
               stream_set_timeout($GatePair[0], 3);
               @fread($GatePair[0], 1);
            }
         })->request('GET', '/gate');
         $PR1 = $C13b->request('GET', '/r1');
         $PR2 = $C13b->request('GET', '/r2');
         $err13b = null;
         try {
            $C13b->drain();
         }
         catch (RuntimeException $Exception) {
            $err13b = $Exception->getMessage();
         }
         $pairCallsAfterDrain1 = $pairCalls;
         $C13b->drain();

         $codes = [$PR1->code, $PR2->code];
         $oneSucceeded = ($codes === [0, 200] && $PR2->Body->raw === 'OK')
            || ($codes === [200, 0] && $PR1->Body->raw === 'OK');

         yield new Assertion(
            description: 'deterministic same-tick replay() on two disconnecting sockets honors $DialException with 0 extra dials and completes on follow-up drain()',
            fallback: 'same-tick replay() ignored $DialException and performed an extra dial!'
         )
            ->expect([$PW0->code, $PW1->code, $PW2->code, $PR0->code, $err13b, $pairCallsAfterDrain1, $oneSucceeded, $pairCalls])
            ->to->be([200, 200, 200, 200, 'replay #4 refused', 4, true, 5])
            ->assert();
      }
      finally {
         if (is_resource($GatePair[0] ?? null)) {
            fclose($GatePair[0]);
         }
         if ($pidPair > 0) {
            pcntl_waitpid($pidPair, $sPair);
         }
      }

      // @ 14. Synchronous nested promote() throw inside promote() -> dispatch() restores $Request to $Queue (never orphans or hangs streamed drain())
      $H2Server14 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $Gate14 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $Stop14 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($H2Server14 !== false && $Gate14 !== false && $Stop14 !== false);
      $h2Port14 = (int) explode(':', (string) stream_socket_get_name($H2Server14, false))[1];
      $pidH2_14 = -1;
      try {
         $pidH2_14 = pcntl_fork();
         assert($pidH2_14 >= 0);
         if ($pidH2_14 === 0) {
            fclose($Gate14[0]);
            fclose($Stop14[0]);
            // @ Warm 3 h2c connections (P0 = gate, P1 = drop, P2 = GOAWAY-open), each with SETTINGS(1)
            $AcceptH2 = static function () use ($H2Server14, $ReadExact, $Settings) {
               $P = @stream_socket_accept($H2Server14, 5);
               if (is_resource($P) === false) {
                  return null;
               }
               stream_set_timeout($P, 3);
               if ($ReadExact($P, 24) !== "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n") {
                  fclose($P);

                  return null;
               }
               fwrite($P, $Settings(1));

               return $P;
            };
            $AnswerOne = static function ($P) use ($ReadFrame, $SettingsAck, $Headers200): void {
               while (true) {
                  $F = $ReadFrame($P);
                  if ($F === null) {
                     return;
                  }
                  if ($F['type'] === 4 && ($F['flags'] & 1) === 0) {
                     fwrite($P, $SettingsAck);
                     continue;
                  }
                  if ($F['type'] === 1 && ($F['flags'] & 1) !== 0) {
                     fwrite($P, $Headers200($F['stream']));

                     return;
                  }
               }
            };
            $P0 = $AcceptH2();
            assert(is_resource($P0));
            $AnswerOne($P0);

            $P1 = null;
            $P2 = null;
            $Conns = [$P0];
            // @ Batch warm #1 (2 requests: P0 + P1) then batch warm #2 (3 requests: P0 + P1 + P2)
            for ($round = 2; $round <= 3; $round++) {
               $done = [];
               $deadline = hrtime(true) + 3_000_000_000;
               while (count($done) < $round && hrtime(true) < $deadline) {
                  $Read = [];
                  if (count($Conns) < $round) {
                     $Read['srv'] = $H2Server14;
                  }
                  foreach ($Conns as $idx => $P) {
                     if (isset($done[$idx]) === false) {
                        $Read[$idx] = $P;
                     }
                  }
                  $W = $E = null;
                  if (@stream_select($Read, $W, $E, 1, 0) < 1) {
                     continue;
                  }
                  if (isset($Read['srv'])) {
                     $NewP = $AcceptH2();
                     if (is_resource($NewP)) {
                        $Conns[] = $NewP;
                     }
                  }
                  foreach ($Read as $idx => $P) {
                     if ($idx === 'srv') {
                        continue;
                     }
                     $F = $ReadFrame($P);
                     if ($F !== null && $F['type'] === 4 && ($F['flags'] & 1) === 0) {
                        fwrite($P, $SettingsAck);
                     }
                     else if ($F !== null && $F['type'] === 1 && ($F['flags'] & 1) !== 0) {
                        fwrite($P, $Headers200($F['stream']));
                        $done[$idx] = true;
                     }
                  }
               }
            }
            // @ Wait for batch #2 END_STREAM on all 3 connections; identify DROP (1st registered), GOAW (2nd), GATE (3rd) by raw DATA payload
            $got = [];
            $dropIdx = null;
            $goawayIdx = null;
            $gateIdx = null;
            $deadline = hrtime(true) + 3_000_000_000;
            while (count($got) < count($Conns) && hrtime(true) < $deadline) {
               $Read = [];
               foreach ($Conns as $idx => $P) {
                  if (isset($got[$idx]) === false) {
                     $Read[$idx] = $P;
                  }
               }
               $W = $E = null;
               if (@stream_select($Read, $W, $E, 1, 0) > 0) {
                  foreach ($Read as $idx => $P) {
                     $F = $ReadFrame($P);
                     if ($F === null) {
                        $got[$idx] = 0;
                        continue;
                     }
                     if ($F['type'] === 4 && ($F['flags'] & 1) === 0) {
                        fwrite($P, $SettingsAck);
                        continue;
                     }
                     if ($F['type'] === 0) {
                        if ($F['payload'] === 'DROP') {
                           $dropIdx = $idx;
                        }
                        else if ($F['payload'] === 'GOAW') {
                           $goawayIdx = $idx;
                        }
                        else if ($F['payload'] === 'GATE') {
                           $gateIdx = $idx;
                        }
                     }
                     if (($F['type'] === 1 || $F['type'] === 0) && ($F['flags'] & 1) !== 0) {
                        $got[$idx] = $F['stream'];
                     }
                  }
               }
            }
            // @ Send non-final DATA('G') on gate, wait for parent's '1' ack from $Sink, drop lower-FD conn AND send H200+GOAWAY (open!) on higher-FD conn, THEN release $Gate14!
            if ($gateIdx !== null && isset($Conns[$gateIdx]) && ($got[$gateIdx] ?? 0) > 0) {
               fwrite($Conns[$gateIdx], "{$Headers200($got[$gateIdx], endStream: false)}{$DataFrame($got[$gateIdx], 'G', endStream: false)}");
            }
            stream_set_timeout($Gate14[1], 3);
            @fread($Gate14[1], 1);
            if ($dropIdx !== null && isset($Conns[$dropIdx])) {
               fclose($Conns[$dropIdx]);
            }
            if ($goawayIdx !== null && isset($Conns[$goawayIdx]) && ($got[$goawayIdx] ?? 0) > 0) {
               fwrite($Conns[$goawayIdx], "{$Headers200($got[$goawayIdx])}{$Goaway($got[$goawayIdx])}");
            }
            usleep(5_000);
            @fwrite($Gate14[1], '2');
            fclose($Gate14[1]);
            // @ Accept Conn 4 for drain() #3 serving the preserved streamed $Q14_1 with body 'DONE' (and finish gate conn; hold open until Stop14 to prevent TCP RST)
            $P4 = @stream_socket_accept($H2Server14, 5);
            if (is_resource($P4)) {
               if ($gateIdx !== null && isset($Conns[$gateIdx]) && ($got[$gateIdx] ?? 0) > 0) {
                  fwrite($Conns[$gateIdx], $DataFrame($got[$gateIdx], '', endStream: true));
               }
               $ServeH2($P4, static function ($Peer, int $sid) use ($Headers200, $DataFrame): bool {
                  fwrite($Peer, "{$Headers200($sid, endStream: false)}{$DataFrame($sid, 'DONE', endStream: true)}");

                  return false;
               });
               stream_set_timeout($Stop14[1], 3);
               @fread($Stop14[1], 1);
               fclose($P4);
            }
            if ($gateIdx !== null && isset($Conns[$gateIdx])) {
               fclose($Conns[$gateIdx]);
            }
            if ($goawayIdx !== null && isset($Conns[$goawayIdx])) {
               fclose($Conns[$goawayIdx]);
            }
            fclose($Stop14[1]);
            fclose($H2Server14);
            exit(0);
         }
         fclose($H2Server14);
         fclose($Gate14[1]);
         fclose($Stop14[1]);

         $calls14 = 0;
         $C14 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C14->timeout = 1.0;
         $C14->connectTimeout = 1;
         $C14->resolveLiterals = true;
         $C14->Resolution = static function () use (&$calls14): array {
            $calls14++;
            if ($calls14 === 4) {
               throw new RuntimeException('r4b1 #4');
            }
            if ($calls14 === 5) {
               throw new RuntimeException('r4b1 #5');
            }

            return ['127.0.0.1'];
         };
         $C14->configure(new Configs(host: '127.0.0.1', port: $h2Port14, pool: ['min' => 0, 'max' => 3], enableHTTP2: true));
         $C14->request('GET', '/w0');
         $C14->batch();
         $C14->request('GET', '/w1a');
         $C14->request('GET', '/w1b');
         $C14->drain();
         $C14->batch();
         $C14->request('GET', '/w2a');
         $C14->request('GET', '/w2b');
         $C14->request('GET', '/w2c');
         $C14->drain();

         $gated14 = false;
         $q1Body = '';
         $C14->batch();
         $C14->request('POST', '/r1', body: 'DROP');
         $C14->request('POST', '/r2', body: 'GOAW');
         $C14->on(RequestEvents::Receive, static function () use ($Gate14, &$gated14): void {
            if ($gated14 === false) {
               $gated14 = true;
               @fwrite($Gate14[0], '1');
               stream_set_timeout($Gate14[0], 3);
               @fread($Gate14[0], 1);
            }
         })->request('POST', '/gate', body: 'GATE');
         $Q14_0 = $C14->request('GET', '/q0');
         $Q14_1 = $C14->on(RequestEvents::Receive, static function (string $chunk) use (&$q1Body): void {
            $q1Body .= $chunk;
         })->request('GET', '/q1');
         $Q14_2 = $C14->request('GET', '/q2');
         $err14a = null;
         try {
            $C14->drain();
         }
         catch (RuntimeException $Exception) {
            $err14a = $Exception->getMessage();
         }
         $err14b = null;
         try {
            $C14->drain();
         }
         catch (RuntimeException $Exception) {
            $err14b = $Exception->getMessage();
         }
         $C14->drain();
         @fwrite($Stop14[0], '1');
         fclose($Stop14[0]);
         $Stop14[0] = null;

         yield new Assertion(
            description: 'synchronous nested promote() throw inside promote() -> dispatch() restores $Request to $Queue instead of orphaning or hanging drain()',
            fallback: 'promote() -> dispatch() synchronous throw orphaned $Q1 or hung drain()!'
         )
            ->expect([$err14a, $err14b, $Q14_0->status, $Q14_1->code, $q1Body, $Q14_2->status, $calls14])
            ->to->be(['r4b1 #4', 'r4b1 #5', 'Connection Failed', 200, 'DONE', 'Connection Failed', 6])
            ->assert();
      }
      finally {
         if (is_resource($Stop14[0] ?? null)) {
            @fwrite($Stop14[0], '1');
            fclose($Stop14[0]);
         }
         if (is_resource($Gate14[0] ?? null)) {
            fclose($Gate14[0]);
         }
         if ($pidH2_14 > 0) {
            pcntl_waitpid($pidH2_14, $sH2_14);
         }
      }

      // @ 15. Synchronous nested promote() throw inside replay() -> Pool->acquire() queues $Request instead of orphaning or hanging streamed drain()
      $R15Server = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
      $R15Ctl = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      assert($R15Server !== false && $R15Ctl !== false);
      $r15Port = (int) explode(':', (string) stream_socket_get_name($R15Server, false))[1];
      $pidR15 = -1;
      try {
         $pidR15 = pcntl_fork();
         assert($pidR15 >= 0);
         if ($pidR15 === 0) {
            fclose($R15Ctl[0]);
            $Peers = [];
            for ($i = 0; $i < 4; $i++) {
               $P = @stream_socket_accept($R15Server, 3);
               if (is_resource($P) === false) {
                  break;
               }
               stream_set_timeout($P, 3);
               @fread($P, 4096);
               fwrite($P, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nKEEP");
               $Peers[] = $P;
            }
            // @ Read batch #1 requests on all 4 sockets; identify /drop (1st registered) and /gate
            $got = [];
            $dropIdx = null;
            $gateIdx = null;
            $deadline = hrtime(true) + 3_000_000_000;
            while (count($got) < count($Peers) && hrtime(true) < $deadline) {
               $Read = [];
               foreach ($Peers as $idx => $P) {
                  if (isset($got[$idx]) === false) {
                     $Read[$idx] = $P;
                  }
               }
               $W = $E = null;
               if (@stream_select($Read, $W, $E, 1, 0) > 0) {
                  foreach ($Read as $idx => $P) {
                     $req = (string) @fread($P, 4096);
                     $got[$idx] = true;
                     if (str_contains($req, 'POST /drop')) {
                        $dropIdx = $idx;
                     }
                     else if (str_contains($req, 'GET /gate')) {
                        $gateIdx = $idx;
                     }
                  }
               }
            }
            // @ Send non-final chunk 'G' on /gate (pauses parent in $Sink without completing /gate), wait for '1', drop /drop AND answer 200 keep-alive on p2/p3, send '2'!
            $GatePeer = null;
            if ($gateIdx !== null && isset($Peers[$gateIdx])) {
               $GatePeer = $Peers[$gateIdx];
               unset($Peers[$gateIdx]);
               fwrite($GatePeer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n1\r\nG\r\n");
            }
            stream_set_timeout($R15Ctl[1], 3);
            @fread($R15Ctl[1], 1);
            if ($dropIdx !== null && isset($Peers[$dropIdx])) {
               fclose($Peers[$dropIdx]);
               unset($Peers[$dropIdx]);
            }
            foreach ($Peers as $P) {
               fwrite($P, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nOK");
            }
            usleep(5_000);
            @fwrite($R15Ctl[1], '2');
            // @ Wait for parent signal after batching $Rnew onto P1, then close BOTH P1 and P2 and ack
            @fread($R15Ctl[1], 1);
            foreach ($Peers as $P) {
               fclose($P);
            }
            usleep(5_000);
            @fwrite($R15Ctl[1], '4');
            fclose($R15Ctl[1]);
            // @ Serve drain() #3 for the preserved streamed $Rnew with body 'FIXED' (and finish /gate)
            $P5 = @stream_socket_accept($R15Server, 3);
            if (is_resource($P5)) {
               if (is_resource($GatePeer)) {
                  fwrite($GatePeer, "0\r\n\r\n");
                  fclose($GatePeer);
               }
               @fread($P5, 4096);
               fwrite($P5, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nFIXED");
               fclose($P5);
            }
            else if (is_resource($GatePeer)) {
               fclose($GatePeer);
            }
            fclose($R15Server);
            exit(0);
         }
         fclose($R15Server);
         fclose($R15Ctl[1]);

         $calls15 = 0;
         $C15 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C15->timeout = 1.0;
         $C15->connectTimeout = 1;
         $C15->resolveLiterals = true;
         $C15->Resolution = static function () use (&$calls15): array {
            $calls15++;
            if ($calls15 === 5) {
               throw new RuntimeException('r4b2 #5');
            }
            if ($calls15 === 6) {
               throw new RuntimeException('r4b2 #6');
            }

            return ['127.0.0.1'];
         };
         $C15->configure(new Configs(host: '127.0.0.1', port: $r15Port, pool: ['min' => 0, 'max' => 4]));
         $C15->batch();
         $C15->request('GET', '/w0');
         $C15->request('GET', '/w1');
         $C15->request('GET', '/w2');
         $C15->request('GET', '/w3');
         $C15->drain();

         $gated15 = false;
         $C15->batch();
         $C15->request('POST', '/drop');
         $C15->request('POST', '/p2');
         $C15->request('POST', '/p3');
         $C15->on(RequestEvents::Receive, static function () use ($R15Ctl, &$gated15): void {
            if ($gated15 === false) {
               $gated15 = true;
               @fwrite($R15Ctl[0], '1');
               stream_set_timeout($R15Ctl[0], 3);
               @fread($R15Ctl[0], 1);
            }
         })->request('GET', '/gate');
         $Q15_0 = $C15->request('GET', '/q0');
         $Q15_1 = $C15->request('GET', '/q1');
         $err15a = null;
         try {
            $C15->drain();
         }
         catch (RuntimeException $Exception) {
            $err15a = $Exception->getMessage();
         }

         $rnewBody = '';
         $C15->batch();
         $Rnew = $C15->on(RequestEvents::Receive, static function (string $chunk) use (&$rnewBody): void {
            $rnewBody .= $chunk;
         })->request('GET', '/rnew');
         // @ Signal server to close BOTH remaining pooled sockets before drain() #2 -> probe() -> replay() -> acquire()
         @fwrite($R15Ctl[0], '3');
         stream_set_timeout($R15Ctl[0], 3);
         @fread($R15Ctl[0], 1);
         fclose($R15Ctl[0]);
         $R15Ctl[0] = null;

         $err15b = null;
         try {
            $C15->drain();
         }
         catch (RuntimeException $Exception) {
            $err15b = $Exception->getMessage();
         }
         $C15->drain();

         yield new Assertion(
            description: 'synchronous nested promote() throw inside replay() -> Pool->acquire() queues $Request instead of orphaning or hanging drain()',
            fallback: 'replay() -> acquire() synchronous throw orphaned $Rnew or hung drain()!'
         )
            ->expect([$err15a, $err15b, $Q15_0->status, $Q15_1->status, $Rnew->code, $rnewBody, $calls15])
            ->to->be(['r4b2 #5', 'r4b2 #6', 'Connection Failed', 'Connection Failed', 200, 'FIXED', 7])
            ->assert();
      }
      finally {
         if (is_resource($R15Ctl[0] ?? null)) {
            @fwrite($R15Ctl[0], '1');
            fclose($R15Ctl[0]);
         }
         if ($pidR15 > 0) {
            pcntl_waitpid($pidR15, $sR15);
         }
      }
   })
);
