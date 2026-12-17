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


use function assert;
use function count;
use function str_contains;
use function var_export;
use ArgumentCountError;
use InvalidArgumentException;
use ReflectionProperty;
use Throwable;
use TypeError;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener as TCPListener;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\AutoTLS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener as HTTPListener;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders as WSDecoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


/**
 * Multi-listener configuration contract across TCP, HTTP and WebSocket servers:
 * `Configs\Listener` named-argument guards, host/port bounds, exact-class
 * validation, concrete/wildcard `(host, port)` collision detection, single
 * `AutoTLS` instance enforcement (reusable across listeners), `Protocols::HTTP2`
 * ALPN validation, and per-listener `ws`/`wss` scheme resolution.
 */
return new Test(
   description: 'TCP/HTTP/WS Configs: multi-listener validation, collision detection, AutoTLS sharing and schemes',
   test: function () {
      // ! Only return a message when the EXACT expected Throwable class is thrown;
      //   unexpected Error/TypeError crashes return null so assertions can never go vacuous.
      $Reject = static function (callable $Factory, string $class = InvalidArgumentException::class): null|string {
         try {
            $Factory();
         }
         catch (Throwable $Throwable) {
            if ($Throwable instanceof $class) {
               return $Throwable->getMessage();
            }

            return null;
         }

         return null;
      };

      // # 1) Named-argument guard and required `port:` on TCP & HTTP Configs\Listener
      $posTCP = $Reject(
         // @phpstan-ignore-next-line — positional call rejected by $Named
         static fn () => new TCPListener(8081),
         TypeError::class
      );
      $posHTTP = $Reject(
         // @phpstan-ignore-next-line — positional call rejected by $Named
         static fn () => new HTTPListener(8081),
         TypeError::class
      );
      $missingPortTCP = $Reject(static fn () => new TCPListener(host: '127.0.0.1'), ArgumentCountError::class);
      $missingPortHTTP = $Reject(static fn () => new HTTPListener(host: '127.0.0.1'), ArgumentCountError::class);
      yield assert(
         assertion: $posTCP !== null && str_contains($posTCP, '$Named')
            && $posHTTP !== null && str_contains($posHTTP, '$Named')
            && $missingPortTCP !== null && str_contains($missingPortTCP, 'port')
            && $missingPortHTTP !== null && str_contains($missingPortHTTP, 'port'),
         description: 'TCP and HTTP Configs\\Listener reject positional calls on $Named and missing required port'
      );

      // # 2) Bounds on primary Configs and Listener host/port + trimming
      $badPortLow = $Reject(static fn () => new TCPListener(port: -1));
      $badPortHigh = $Reject(static fn () => new TCPListener(port: 65_536));
      $blankHost = $Reject(static fn () => new TCPListener(port: 8081, host: '   '));
      $primaryBlankHost = $Reject(static fn () => new Configs(host: '   ', port: 8080, workers: 1));
      $primaryBadPortLow = $Reject(static fn () => new Configs(host: '127.0.0.1', port: -1, workers: 1));
      $primaryBadPortHigh = $Reject(static fn () => new Configs(host: '127.0.0.1', port: 65_536, workers: 1));
      $ZeroPort = new TCPListener(port: 0);
      $TrimmedConfig = new Configs(
         host: ' 127.0.0.1 ',
         port: 8080,
         workers: 1,
         Listeners: [new TCPListener(host: ' 127.0.0.2 ', port: 8081)]
      );
      yield assert(
         assertion: $badPortLow !== null && str_contains($badPortLow, 'port')
            && $badPortHigh !== null && str_contains($badPortHigh, 'port')
            && $blankHost !== null && str_contains($blankHost, 'host')
            && $primaryBlankHost !== null && str_contains($primaryBlankHost, 'host')
            && $primaryBadPortLow !== null && str_contains($primaryBadPortLow, 'port')
            && $primaryBadPortHigh !== null && str_contains($primaryBadPortHigh, 'port')
            && $ZeroPort->port === 0 && $ZeroPort->host === null
            && $TrimmedConfig->host === '127.0.0.1'
            && $TrimmedConfig->Listeners[0]->host === '127.0.0.2',
         description: 'Configs and Listener reject out-of-range port and blank host, trim stored hosts, and accept ephemeral port 0'
      );

      // # 3) HTTP Listener: secure + AutoTLS mutual exclusion and Protocols::HTTP2 ALPN guard
      $AutoA = new AutoTLS(domains: ['a.test'], email: 'a@a.test');
      $AutoB = new AutoTLS(domains: ['b.test'], email: 'b@b.test');
      $AutoBadALPN = new AutoTLS(domains: ['c.test'], email: 'c@c.test', options: ['alpn_protocols' => 'http/1.1']);
      $bothTLS = $Reject(static fn () => new HTTPListener(
         port: 8443,
         secure: ['local_cert' => '/dev/null'],
         AutoTLS: $AutoA
      ));
      $badALPN = $Reject(static fn () => new HTTPListener(
         port: 8443,
         secure: ['alpn_protocols' => 'http/1.1'],
         protocols: Protocols::HTTP2
      ));
      $badAutoALPN = $Reject(static fn () => new HTTPListener(
         port: 8443,
         AutoTLS: $AutoBadALPN,
         protocols: Protocols::HTTP2
      ));
      $GoodALPN = new HTTPListener(
         port: 8443,
         secure: ['alpn_protocols' => 'h2'],
         protocols: Protocols::HTTP2
      );
      yield assert(
         assertion: $bothTLS !== null && str_contains($bothTLS, 'never both')
            && $badALPN !== null && str_contains($badALPN, 'alpn_protocols')
            && $badAutoALPN !== null && str_contains($badAutoALPN, 'alpn_protocols')
            && $GoodALPN->protocols === Protocols::HTTP2,
         description: 'HTTP Listener enforces secure/AutoTLS mutual exclusion and Protocols::HTTP2 h2-only ALPN (manual and AutoTLS)'
      );

      // # 4) Exact-class validation of Configs::$Listeners
      $nonObject = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: ['not-a-listener']
      ));
      $httpInTCP = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [new HTTPListener(port: 8081)]
      ));
      $tcpInHTTP = $Reject(static fn () => new HTTP_Server_CLI\Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8081)]
      ));
      $SubTCP = new class (port: 8081) extends TCPListener {};
      $subInTCP = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [$SubTCP]
      ));
      yield assert(
         assertion: $nonObject !== null && str_contains($nonObject, 'must be an instance of')
            && $httpInTCP !== null && str_contains($httpInTCP, 'must be an instance of')
            && $tcpInHTTP !== null && str_contains($tcpInHTTP, 'must be an instance of')
            && $subInTCP !== null && str_contains($subInTCP, 'must be an instance of'),
         description: 'Configs rejects non-Listener entries, cross-node Listeners and subclasses by exact class'
      );

      // # 5) Duplicate, IPv6-canonical, IPv4-mapped IPv6, trailing-dot and wildcard (host, port) collision matrix
      $sameInherited = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080)]
      ));
      $dupExtras = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1,
         Listeners: [new TCPListener(port: 8081), new TCPListener(port: 8081)]
      ));
      $ipv6Bracket = $Reject(static fn () => new Configs(
         host: '::1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '[::1]')]
      ));
      $ipv6Expanded = $Reject(static fn () => new Configs(
         host: '::1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '0:0:0:0:0:0:0:1')]
      ));
      $v4MappedExact = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '::ffff:127.0.0.1')]
      ));
      $v4MappedWildcard = $Reject(static fn () => new Configs(
         host: '::ffff:0.0.0.0', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '127.0.0.1')]
      ));
      $trailingDot = $Reject(static fn () => new Configs(
         host: 'localhost', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: 'localhost.')]
      ));
      $v4Wildcard = $Reject(static fn () => new Configs(
         host: '0.0.0.0', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '127.0.0.1')]
      ));
      $v4WildcardRev = $Reject(static fn () => new Configs(
         host: '127.0.0.1', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '0.0.0.0')]
      ));
      $v6WildcardV4 = $Reject(static fn () => new Configs(
         host: '::', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '127.0.0.1')]
      ));
      $v6WildcardV6 = $Reject(static fn () => new Configs(
         host: '[::]', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '::1')]
      ));
      $bothWildcards = $Reject(static fn () => new Configs(
         host: '0.0.0.0', port: 8080, workers: 1, Listeners: [new TCPListener(port: 8080, host: '::')]
      ));
      $collisions = [
         $sameInherited, $dupExtras, $ipv6Bracket, $ipv6Expanded,
         $v4MappedExact, $v4MappedWildcard, $trailingDot,
         $v4Wildcard, $v4WildcardRev, $v6WildcardV4, $v6WildcardV6, $bothWildcards
      ];
      $allRejected = true;
      foreach ($collisions as $message) {
         $allRejected = $allRejected && $message !== null && str_contains($message, 'conflicting listeners');
      }
      yield assert(
         assertion: $allRejected,
         description: 'Configs rejects duplicate, IPv6-canonical, IPv4-mapped IPv6, trailing-dot and bidirectional wildcard (host, port) collisions'
      );

      // # 6) Allowed non-colliding combinations: distinct concrete IPs, disjoint 0.0.0.0 + ::1, and multiple ephemeral port: 0
      $DistinctIPs = new Configs(
         host: '127.0.0.1', port: 8080, workers: 1,
         Listeners: [
            new TCPListener(port: 8080, host: '127.0.0.2'),
            new TCPListener(port: 8080, host: '::1')
         ]
      );
      $DisjointWildcardV6 = new Configs(
         host: '0.0.0.0', port: 8080, workers: 1,
         Listeners: [new TCPListener(port: 8080, host: '::1')]
      );
      $Ephemerals = new Configs(
         host: '127.0.0.1', port: 0, workers: 1,
         Listeners: [new TCPListener(port: 0), new TCPListener(port: 0)]
      );
      yield assert(
         assertion: count($DistinctIPs->Listeners) === 2
            && count($DisjointWildcardV6->Listeners) === 1
            && count($Ephemerals->Listeners) === 2,
         description: 'Configs allows distinct concrete IPs, disjoint 0.0.0.0 + ::1 and multiple ephemeral port 0 listeners'
      );

      // # 7) HTTP_Server_CLI\Configs: at most one distinct AutoTLS instance (sharing same object allowed)
      $twoAutoPrimary = $Reject(static fn () => new HTTP_Server_CLI\Configs(
         host: '127.0.0.1', port: 8443, workers: 1,
         AutoTLS: $AutoA,
         Listeners: [new HTTPListener(port: 8444, AutoTLS: $AutoB)]
      ));
      $twoAutoExtras = $Reject(static fn () => new HTTP_Server_CLI\Configs(
         host: '127.0.0.1', port: 8080, workers: 1,
         Listeners: [
            new HTTPListener(port: 8443, AutoTLS: $AutoA),
            new HTTPListener(port: 8444, AutoTLS: $AutoB)
         ]
      ));
      $SharedAuto = new HTTP_Server_CLI\Configs(
         host: '127.0.0.1', port: 8080, workers: 1,
         Listeners: [
            new HTTPListener(port: 8443, AutoTLS: $AutoA),
            new HTTPListener(port: 8444, AutoTLS: $AutoA, protocols: Protocols::HTTP1)
         ]
      );
      yield assert(
         assertion: $twoAutoPrimary !== null && str_contains($twoAutoPrimary, 'AutoTLS')
            && $twoAutoExtras !== null && str_contains($twoAutoExtras, 'AutoTLS')
            && count($SharedAuto->Listeners) === 2,
         description: 'HTTP Configs rejects two distinct AutoTLS instances and allows sharing one AutoTLS across listeners'
      );

      // # 8) WS_Server_CLI\Configs + adopt(): per-listener ws / wss schemes (restoring all statics in finally)
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $oldMaxRequests = TCP_Server_CLI::$maxRequests;
      $oldJitter = TCP_Server_CLI::$jitter;
      $oldMaxMemory = TCP_Server_CLI::$maxMemory;
      $oldCollectors = TCP_Server_CLI::$collectors;
      $oldMaxConnections = TCP_Server_CLI::$maxConnections;
      $oldMaxPerIP = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldPending = TCP_Server_CLI::$maxWorkerPendingBytes;
      $OldPredicate = Handshake::$predicate;
      $oldSubprotocols = Handshake::$subprotocols;
      $oldCompression = Handshake::$compression;
      $OldGuards = Handshake::$Guards;
      $oldOrigins = Handshake::$origins;
      $OldFallback = Handshake::$fallback;
      $OldFraming = WSDecoders::$Framing;
      $oldHeartbeatInterval = Session::$heartbeatInterval;
      $oldIdleTimeout = Session::$idleTimeout;
      $oldMaxFrameSize = Session::$maxFrameSize;
      $oldMaxMessageSize = Session::$maxMessageSize;
      $oldMaxMessageWallTime = Session::$maxMessageWallTime;
      try {
         $WS = new WS_Server_CLI(Mode: Modes::Test);
         $WS->configure(new WS_Server_CLI\Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            Listeners: [
               new TCPListener(port: 0, secure: ['verify_peer' => false])
            ]
         ));
         /** @var list<array{host:string,port:int,secure:null|array<string,mixed>,scheme:string}> $wsListeners */
         $wsListeners = new ReflectionProperty(TCP_Server_CLI::class, 'listeners')->getValue($WS);
         yield assert(
            assertion: count($wsListeners) === 2
               && $wsListeners[0]['scheme'] === 'ws'
               && $wsListeners[1]['scheme'] === 'wss',
            description: 'WS_Server_CLI resolves ws and wss schemes per listener — ' . var_export($wsListeners, true)
         );
      }
      finally {
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         TCP_Server_CLI::$maxRequests = $oldMaxRequests;
         TCP_Server_CLI::$jitter = $oldJitter;
         TCP_Server_CLI::$maxMemory = $oldMaxMemory;
         TCP_Server_CLI::$collectors = $oldCollectors;
         TCP_Server_CLI::$maxConnections = $oldMaxConnections;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldMaxPerIP;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldPending;
         Handshake::$predicate = $OldPredicate;
         Handshake::$subprotocols = $oldSubprotocols;
         Handshake::$compression = $oldCompression;
         Handshake::$Guards = $OldGuards;
         Handshake::$origins = $oldOrigins;
         Handshake::$fallback = $OldFallback;
         WSDecoders::$Framing = $OldFraming;
         Session::$heartbeatInterval = $oldHeartbeatInterval;
         Session::$idleTimeout = $oldIdleTimeout;
         Session::$maxFrameSize = $oldMaxFrameSize;
         Session::$maxMessageSize = $oldMaxMessageSize;
         Session::$maxMessageWallTime = $oldMaxMessageWallTime;
      }
   }
);
