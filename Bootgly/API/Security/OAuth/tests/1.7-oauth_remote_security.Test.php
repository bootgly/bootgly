<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\OAuth\Tests;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const PHP_INT_MAX;
use function assert;
use function explode;
use function fclose;
use function feof;
use function fread;
use function hrtime;
use function intdiv;
use function is_resource;
use function is_string;
use function json_decode;
use function print_r;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function str_contains;
use function str_repeat;
use function stream_select;
use function stream_set_blocking;
use function trim;
use function usleep;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Client;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Metadata\Server;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;


return new Test(
   description: 'OAuth Remote SSRF policy, HTTPS enforcement, live TLS->HTTP downgrade refusal, two-listener public->private taint, describe() abort, custom fetcher guards, and status/size bounds',
   test: function () {
      $ReadPipe = static function ($Pipe, bool $untilNewline, float $timeout = 5.0): string {
         stream_set_blocking($Pipe, false);
         $buffer = '';
         $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            if ($untilNewline && str_contains($buffer, "\n")) {
               break;
            }
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
               break;
            }
            $sec = intdiv($remaining, 1_000_000_000);
            $usec = intdiv($remaining % 1_000_000_000, 1_000);
            $Read = [$Pipe];
            $Write = null;
            $Except = null;
            $ready = @stream_select($Read, $Write, $Except, $sec, $usec);
            if ($ready === false || $ready === 0) {
               break;
            }
            $chunk = @fread($Pipe, 8192);
            if (is_string($chunk) && $chunk !== '') {
               $buffer .= $chunk;
               if ($untilNewline && str_contains($buffer, "\n")) {
                  break;
               }
            }
            else if (feof($Pipe)) {
               break;
            }
         }

         return $buffer;
      };

      $Stop = static function (&$Process, array &$pipes): void {
         foreach ($pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         $pipes = [];
         if (is_resource($Process)) {
            $deadline = hrtime(true) + 1_000_000_000;
            while (hrtime(true) < $deadline) {
               $status = proc_get_status($Process);
               if ($status['running'] === false) {
                  break;
               }
               usleep(10_000);
            }
            if (proc_get_status($Process)['running']) {
               @proc_terminate($Process, 9);
            }
            @proc_close($Process);
            $Process = false;
         }
      };

      // @ 1. Public IP classifier (permit) refuses every non-public range & accepts public unicast
      $Probe = new class extends Remote {
         public function evaluate (string $IP): bool
         {
            return $this->permit($IP);
         }
      };
      $nonPublic = [
         '127.0.0.1',
         '::1',
         '10.0.0.1',
         '172.16.0.1',
         '192.168.1.1',
         '169.254.169.254',
         'fe80::1',
         '100.64.0.1',
         '0.0.0.0',
         '224.0.0.1',
         '240.0.0.1',
         '192.88.99.1',
         '::ffff:127.0.0.1',
         '::ffff:169.254.169.254',
         '64:ff9b::10.0.0.1',
         '64:ff9b::169.254.169.254',
         '64:ff9b:1::1',
         'fec0::1',
         '3fff::1',
         '5f00::1',
         'ff02::1',
      ];
      $public = [
         '93.184.216.34',
         '1.1.1.1',
         '2606:2800:220:1:248:1893:25c8:1946',
         '64:ff9b::93.184.216.34',
      ];
      $badAllowed = [];
      foreach ($nonPublic as $IP) {
         if ($Probe->evaluate($IP) === true) {
            $badAllowed[] = $IP;
         }
      }
      $goodBlocked = [];
      foreach ($public as $IP) {
         if ($Probe->evaluate($IP) === false) {
            $goodBlocked[] = $IP;
         }
      }
      yield assert(
         assertion: $badAllowed === [] && $goodBlocked === [],
         description: 'Refuses all non-public/SSRF IPv4/IPv6/NAT64 ranges and permits globally routable unicast IPs'
      );

      // @ 2. Default Remote refuses non-public first hops AND both probe() and describe() abort immediately on SSRF refusal without fallback
      $DefaultRemote = new Remote(insecure: true, private: false);
      $ssrfRefused = false;
      try {
         $DefaultRemote->send(new Request('GET', 'http://127.0.0.1:1/meta', follow: true));
      }
      catch (Failure $Failure) {
         $ssrfRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $DefaultRemote->refused === true;
      }

      $CustomProbeSSRF = new class extends Remote {
         public int $lookups = 0;


         public function __construct ()
         {
            parent::__construct(insecure: true, private: false);
         }

         protected function discover (string $host): array
         {
            $this->lookups++;

            return match ($host) {
               'imds.attacker.test' => ['169.254.169.254'],
               default => ['127.0.0.1'],
            };
         }
      };
      $probeSSRFRefused = false;
      try {
         (new OAuth(Remote: $CustomProbeSSRF))->probe(
            'http://rs.example.test/mcp',
            'Bearer resource_metadata="http://imds.attacker.test/latest/meta-data/"'
         );
      }
      catch (Failure $Failure) {
         $probeSSRFRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $CustomProbeSSRF->refused === true;
      }

      $CustomDescribeSSRF = new class extends Remote {
         public int $lookups = 0;


         public function __construct ()
         {
            parent::__construct(insecure: true, private: false);
         }

         protected function discover (string $host): array
         {
            $this->lookups++;

            return ['169.254.169.254'];
         }
      };
      $describeSSRFRefused = false;
      try {
         (new OAuth(Remote: $CustomDescribeSSRF))->describe('http://imds.attacker.test');
      }
      catch (Failure $Failure) {
         $describeSSRFRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $CustomDescribeSSRF->refused === true;
      }
      yield assert(
         assertion: $ssrfRefused
            && $probeSSRFRefused && $CustomProbeSSRF->lookups === 1
            && $describeSSRFRefused && $CustomDescribeSSRF->lookups === 1,
         description: 'Refuses non-public first hops by default and aborts both probe() and describe() immediately on SSRF refusal'
      );

      // @ 3. HTTPS-by-default enforcement on BOTH native Remote and custom Fetcher (SEC-4 / TP-3), plus custom Fetcher error/type wrapping & setter bounds
      $fetcherCalls = 0;
      $CustomStrict = new Remote(
         Fetcher: static function () use (&$fetcherCalls): Response {
            $fetcherCalls++;

            return new Response(200, '{}');
         },
         insecure: false
      );
      $customHttpRefused = false;
      try {
         $CustomStrict->send(new Request('GET', 'http://as.example.com/meta'));
      }
      catch (Failure $Failure) {
         $customHttpRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $CustomStrict->refused === true;
      }

      $NativeStrict = new Remote(insecure: false, private: true);
      $nativeHttpRefused = false;
      try {
         $NativeStrict->send(new Request('GET', 'http://127.0.0.1:1/meta'));
      }
      catch (Failure $Failure) {
         $nativeHttpRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $NativeStrict->refused === true;
      }

      $ThrowingFetcher = new Remote(Fetcher: static function (): never {
         throw new RuntimeException('boom https://u:pw@as.example.com/tok');
      });
      $throwWrapped = false;
      try {
         $ThrowingFetcher->send(new Request('GET', 'https://as.example.com/meta'));
      }
      catch (Failure $Failure) {
         $throwWrapped = $Failure->kind === Kinds::Network
            && str_contains($Failure->getMessage(), 'pw') === false
            && str_contains($Failure->getMessage(), 'https://as.example.com/tok');
      }

      $WrongReturn = new Remote(Fetcher: static fn (): string => 'not-a-response');
      $wrongTypeRefused = false;
      try {
         $WrongReturn->send(new Request('GET', 'https://as.example.com/meta'));
      }
      catch (Failure $Failure) {
         $wrongTypeRefused = $Failure->kind === Kinds::Network;
      }

      $setterViolations = [];
      foreach ([
         'size=0' => static fn () => new Remote(size: 0),
         'timeout=0' => static fn () => new Remote(timeout: 0),
         'redirects=-1' => static fn () => new Remote(redirects: -1),
         'Request userinfo' => static fn () => new Request('GET', 'https://u:p@as.example.com/meta'),
         'Request fragment' => static fn () => new Request('GET', 'https://as.example.com/meta#x'),
         'Request ftp' => static fn () => new Request('GET', 'ftp://as.example.com/meta'),
         'Request Transfer-Encoding' => static fn () => new Request('POST', 'https://as.example.com/token', ['Transfer-Encoding' => 'chunked'], 'a=1'),
         'Request Content-Length' => static fn () => new Request('POST', 'https://as.example.com/token', ['Content-Length' => '3'], 'a=1'),
         'Request pct host' => static fn () => new Request('GET', 'https://127%2e0%2e0%2e1/meta'),
         'Request sub-delim host' => static fn () => new Request('GET', 'https://example.com;evil/meta'),
         'Request CRLF' => static fn () => new Request('GET', 'https://as.example.com/meta', ['Accept' => "application/json\r\nX-Evil: 1"]),
      ] as $label => $Case) {
         try {
            $Case();
            $setterViolations[] = $label;
         }
         catch (InvalidArgumentException) {
            // expected
         }
      }
      $GetWithBody = new Request('GET', 'https://as.example.com/meta', body: 'payload', follow: true);
      yield assert(
         assertion: $customHttpRefused
            && $fetcherCalls === 0
            && $nativeHttpRefused
            && $throwWrapped
            && $wrongTypeRefused
            && $GetWithBody->follow === false
            && $setterViolations === [],
         description: 'Enforces HTTPS before both native and custom Fetcher, wraps Fetcher faults, disables follow on body-carrying GET, and enforces Request & Remote bounds'
      );

      // @ 4. Live loopback HTTP server harness: DNS-resolve-once, public->private redirect & cross-hop taint, no redirect on POST/Auth/Proxy-Auth/Cookie, HTTP 999, live Response redaction, size PHP_INT_MAX
      $Process = false;
      $pipes = [];
      try {
         $Process = proc_open([PHP_BINARY, __DIR__ . '/server.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
         ], $pipes);
         $port = 0;
         if (is_resource($Process)) {
            $port = (int) trim($ReadPipe($pipes[1], untilNewline: true));
         }

         yield assert(
            assertion: is_resource($Process) && $port > 0,
            description: 'Starts independent local HTTP test server on an ephemeral loopback port'
         );
         if ($port < 1) {
            return;
         }

         // # 4a. DNS-resolve-once + public-origin -> non-public redirect refusal AND cross-hop discover() taint (SEC-9)
         $PublicOriginRemote = new class extends Remote {
            public int $lookups = 0;


            public function __construct ()
            {
               parent::__construct(insecure: true, private: true);
            }

            protected function discover (string $host): array
            {
               $this->lookups++;

               return match ($host) {
                  'public.example.test' => ['127.0.0.1'],
                  'internal.example.test' => ['10.0.0.5'],
                  default => ['127.0.0.1'],
               };
            }

            protected function permit (string $IP): bool
            {
               if ($IP === '127.0.0.1') {
                  return true;
               }

               return parent::permit($IP);
            }
         };
         $publicToPrivateRefused = false;
         try {
            $PublicOriginRemote->send(new Request(
               'GET',
               "http://public.example.test:{$port}/redirect-to-internal",
               follow: true
            ));
         }
         catch (Failure $Failure) {
            $publicToPrivateRefused = $Failure->kind === Kinds::Network
               && $Failure->refusal === true
               && $PublicOriginRemote->refused === true
               && $PublicOriginRemote->lookups === 2
               && str_contains($Failure->getMessage(), 'non-public');
         }

         // # Cross-hop discover() taint: public probe() -> private AS in authorization_servers refused even under private: true!
         $PublicOriginRemote->lookups = 0;
         $crossHopTaintRefused = false;
         try {
            (new OAuth(Remote: $PublicOriginRemote))->discover("http://public.example.test:{$port}/public-taint");
         }
         catch (Failure $Failure) {
            $crossHopTaintRefused = $Failure->kind === Kinds::Network
               && $Failure->refusal === true
               && $PublicOriginRemote->refused === true
               && $PublicOriginRemote->lookups === 2;
         }
         yield assert(
            assertion: $publicToPrivateRefused && $crossHopTaintRefused,
            description: 'Resolves each hop once and refuses public -> non-public hops across both redirects and chained discover() calls'
         );

         // # 4b. POST, Authorization, Proxy-Authorization and Cookie requests NEVER follow redirects; safe GET follows
         $LocalRemote = new Remote(insecure: true, private: true);
         $PostResponse = $LocalRemote->send(new Request(
            method: 'POST',
            URI: "http://127.0.0.1:{$port}/redirect-post",
            headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
            body: 'grant_type=authorization_code',
            follow: true
         ));
         $AuthGetResponse = $LocalRemote->send(new Request(
            method: 'GET',
            URI: "http://127.0.0.1:{$port}/redirect-auth",
            headers: ['Authorization' => 'Bearer secret-token'],
            follow: true
         ));
         $ProxyAuthGetResponse = $LocalRemote->send(new Request(
            method: 'GET',
            URI: "http://127.0.0.1:{$port}/redirect-auth",
            headers: ['Proxy-Authorization' => 'Basic abc'],
            follow: true
         ));
         $CookieGetResponse = $LocalRemote->send(new Request(
            method: 'GET',
            URI: "http://127.0.0.1:{$port}/redirect-auth",
            headers: ['Cookie' => 'sid=abc'],
            follow: true
         ));
         $BodyGetResponse = $LocalRemote->send(new Request(
            method: 'GET',
            URI: "http://127.0.0.1:{$port}/redirect-safe",
            body: 'sensitive-body',
            follow: true
         ));
         $SafeGetResponse = $LocalRemote->send(new Request(
            method: 'GET',
            URI: "http://127.0.0.1:{$port}/redirect-safe",
            follow: true
         ));
         yield assert(
            assertion: $PostResponse->status === 302
               && $AuthGetResponse->status === 302
               && $ProxyAuthGetResponse->status === 302
               && $CookieGetResponse->status === 302
               && $BodyGetResponse->status === 302
               && $SafeGetResponse->status === 200
               && str_contains($SafeGetResponse->body, 'redirect-ok'),
            description: 'Never follows redirects on POST, body-carrying GET, Authorization, Proxy-Authorization or Cookie requests, while following safe discovery GET redirects'
         );

         // # 4c. Live Response from Remote::pull() keeps Set-Cookie/Location/body out of dumps, HTTP 999 & 2000 refused, size PHP_INT_MAX works
         $SensitiveLive = $LocalRemote->send(new Request('GET', "http://127.0.0.1:{$port}/sensitive-headers"));
         $liveDump = print_r($SensitiveLive, true);
         $status999Refused = false;
         try {
            $LocalRemote->send(new Request('GET', "http://127.0.0.1:{$port}/invalid-status-999"));
         }
         catch (Failure $Failure) {
            $status999Refused = $Failure->kind === Kinds::Network;
         }
         $status2000Refused = false;
         try {
            $LocalRemote->send(new Request('GET', "http://127.0.0.1:{$port}/invalid-status-2000"));
         }
         catch (Failure $Failure) {
            $status2000Refused = $Failure->kind === Kinds::Network;
         }
         $MaxSizeRemote = new Remote(size: PHP_INT_MAX, insecure: true, private: true);
         $MaxSizeResp = $MaxSizeRemote->send(new Request('GET', "http://127.0.0.1:{$port}/redirect-target"));

         // # 4d. Userinfo redirect, opaque scheme redirect, redirect limit, and native/custom size bounds
         $userinfoRedirectRefused = false;
         try {
            $LocalRemote->send(new Request('GET', "http://127.0.0.1:{$port}/redirect-userinfo", follow: true));
         }
         catch (Failure $Failure) {
            $userinfoRedirectRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $LocalRemote->refused === true;
         }
         $opaqueRedirectRefused = false;
         try {
            $LocalRemote->send(new Request('GET', "http://127.0.0.1:{$port}/redirect-opaque", follow: true));
         }
         catch (Failure $Failure) {
            $opaqueRedirectRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $LocalRemote->refused === true;
         }
         $ZeroRedirectRemote = new Remote(redirects: 0, insecure: true, private: true);
         $limitRefused = false;
         try {
            $ZeroRedirectRemote->send(new Request('GET', "http://127.0.0.1:{$port}/redirect-safe", follow: true));
         }
         catch (Failure $Failure) {
            $limitRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $ZeroRedirectRemote->refused === true;
         }
         $SmallNative = new Remote(size: 64, insecure: true, private: true);
         $nativeSizeRefused = false;
         try {
            $SmallNative->send(new Request('GET', "http://127.0.0.1:{$port}/oversized"));
         }
         catch (Failure $Failure) {
            $nativeSizeRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $SmallNative->refused === true;
         }
         $SmallCustom = new Remote(
            Fetcher: static fn (): Response => new Response(200, str_repeat('x', 65)),
            size: 64
         );
         $customSizeRefused = false;
         try {
            $SmallCustom->send(new Request('GET', 'https://as.example.com/meta'));
         }
         catch (Failure $Failure) {
            $customSizeRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $SmallCustom->refused === true;
         }

         yield assert(
            assertion: str_contains($liveDump, 'SYNTH') === false
               && $SensitiveLive->read('set-cookie') === 'sid=SYNTH-LIVE-COOKIE; HttpOnly'
               && $status999Refused
               && $status2000Refused
               && $MaxSizeResp->status === 200
               && $userinfoRedirectRefused
               && $opaqueRedirectRefused
               && $limitRefused
               && $nativeSizeRefused
               && $customSizeRefused,
            description: 'Redacts live Remote::pull() headers/body, refuses HTTP 999 & 2000, handles size=PHP_INT_MAX, and enforces redirect & size limits'
         );
      }
      finally {
         $Stop($Process, $pipes);
      }

      // @ 5. Real loopback TLS -> HTTP redirect downgrade refusal (TP-3) using bundled loopback TLS fixture
      $certificate = (string) realpath(__DIR__ . '/../../tests/fixtures/jwt_loopback_tls.pem');
      $TLSProcess = false;
      $TLSPipes = [];
      $ClientProcess = false;
      $ClientPipes = [];
      try {
         $TLSProcess = proc_open([PHP_BINARY, __DIR__ . '/server.php', '--tls-downgrade', $certificate], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
         ], $TLSPipes);
         $tlsPort = 0;
         $httpPort = 0;
         if (is_resource($TLSProcess)) {
            $parts = explode(' ', trim($ReadPipe($TLSPipes[1], untilNewline: true)));
            $tlsPort = (int) ($parts[0] ?? 0);
            $httpPort = (int) ($parts[1] ?? 0);
         }

         yield assert(
            assertion: is_resource($TLSProcess) && $tlsPort > 0 && $httpPort > 0,
            description: 'Starts live loopback TLS + HTTP downgrade fixture server'
         );
         if ($tlsPort < 1 || $httpPort < 1) {
            return;
         }

         $rootDir = BOOTGLY_ROOT_DIR;
         $probeCode = <<<PHP
require '{$rootDir}autoboot.php';
\$Remote = new \\Bootgly\\API\\Security\\OAuth\\Remote(insecure: true, private: true);
\$Ok = \$Remote->send(new \\Bootgly\\API\\Security\\OAuth\\Remote\\Request('GET', 'https://127.0.0.1:{$tlsPort}/ok', follow: true));
\$downgradeRefused = false;
\$failureRefusal = false;
\$refusedFlag = false;
try {
   \$Remote->send(new \\Bootgly\\API\\Security\\OAuth\\Remote\\Request('GET', 'https://127.0.0.1:{$tlsPort}/downgrade', follow: true));
}
catch (\\Bootgly\\API\\Security\\OAuth\\Failure \$Failure) {
   \$downgradeRefused = \$Failure->kind === \\Bootgly\\API\\Security\\OAuth\\Failure\\Kinds::Network
      && str_contains(\$Failure->getMessage(), 'downgrade');
   \$failureRefusal = \$Failure->refusal;
   \$refusedFlag = \$Remote->refused;
}
echo json_encode(['ok' => \$Ok->status, 'downgrade_refused' => \$downgradeRefused, 'failure_refusal' => \$failureRefusal, 'refused_flag' => \$refusedFlag]);
PHP;
         $ClientProcess = proc_open(
            [PHP_BINARY, '-d', "openssl.cafile={$certificate}", '-r', $probeCode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $ClientPipes
         );
         $clientOut = '';
         if (is_resource($ClientProcess)) {
            fclose($ClientPipes[0]);
            unset($ClientPipes[0]);
            $clientOut = $ReadPipe($ClientPipes[1], untilNewline: false);
         }
         $Stop($ClientProcess, $ClientPipes);

         $clientResult = json_decode($clientOut, true);
         $HitsResp = (new Remote(insecure: true, private: true))->send(new Request('GET', "http://127.0.0.1:{$httpPort}/hits"));
         $hitsData = json_decode($HitsResp->body, true);

         yield assert(
            assertion: ($clientResult['ok'] ?? 0) === 200
               && ($clientResult['downgrade_refused'] ?? false) === true
               && ($clientResult['failure_refusal'] ?? false) === true
               && ($clientResult['refused_flag'] ?? false) === true
               && ($hitsData['hits'] ?? -1) === 0,
            description: 'Refuses real loopback HTTPS -> HTTP redirect downgrade even with insecure: true and sends zero requests to the HTTP listener'
         );
      }
      finally {
         $Stop($ClientProcess, $ClientPipes);
         $Stop($TLSProcess, $TLSPipes);
      }

      // @ 6. Live two-listener SSRF boundary under private: true (127.0.0.1 modeled public vs 127.0.0.2 private):
      //      blocks BOTH Attack A (401 resource_metadata pivot) AND Attack B (public AS pivoting register/exchange/refresh POST to private IP) with 0 hits on 127.0.0.2
      $TwoProcess = false;
      $TwoPipes = [];
      try {
         $TwoProcess = proc_open([PHP_BINARY, __DIR__ . '/server.php', '--two-listener'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
         ], $TwoPipes);
         $pubPort = 0;
         $privPort = 0;
         if (is_resource($TwoProcess)) {
            $parts = explode(' ', trim($ReadPipe($TwoPipes[1], untilNewline: true)));
            $pubPort = (int) ($parts[0] ?? 0);
            $privPort = (int) ($parts[1] ?? 0);
         }

         yield assert(
            assertion: is_resource($TwoProcess) && $pubPort > 0 && $privPort > 0,
            description: 'Starts live two-listener (127.0.0.1 public + 127.0.0.2 private) SSRF harness'
         );
         if ($pubPort < 1 || $privPort < 1) {
            return;
         }

         $TwoRemote = new class extends Remote {
            private int $rebindCalls = 0;

            public function __construct ()
            {
               parent::__construct(insecure: true, private: true);
            }

            protected function discover (string $host): array
            {
               if ($host === 'unresolvable.invalid') {
                  return [];
               }
               if ($host === 'dual.attacker.test') {
                  return ['127.0.0.1', '127.0.0.2'];
               }
               if ($host === 'rebind.attacker.test') {
                  $this->rebindCalls++;

                  return $this->rebindCalls === 1 ? ['127.0.0.1'] : ['127.0.0.2'];
               }
               if ($host === 'example.com;evil') {
                  return ['127.0.0.2'];
               }

               return parent::discover($host);
            }

            protected function permit (string $IP): bool
            {
               if ($IP === '127.0.0.1') {
                  return true;
               }

               return parent::permit($IP);
            }
         };
         $TwoOAuth = new OAuth(Remote: $TwoRemote);
         $pubResource = "http://127.0.0.1:{$pubPort}/mcp";
         $privMeta = "http://127.0.0.2:{$privPort}/meta";

         // # Attack A1: public resource 401 resource_metadata pointing to private 127.0.0.2 MUST be refused
         $attackA1Refused = false;
         try {
            $TwoOAuth->probe($pubResource, "Bearer resource_metadata=\"{$privMeta}\"");
         }
         catch (Failure $Failure) {
            $attackA1Refused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack A2: unresolvable resource 401 resource_metadata pointing to private 127.0.0.2 MUST fail closed
         $attackA2Refused = false;
         try {
            $TwoOAuth->probe('http://unresolvable.invalid/mcp', "Bearer resource_metadata=\"{$privMeta}\"");
         }
         catch (Failure $Failure) {
            $attackA2Refused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack A3 (R3-1): same-host dual-stack port pivot (`dual.attacker.test` -> [127.0.0.1, 127.0.0.2]) MUST be refused
         $attackA3Refused = false;
         try {
            $TwoOAuth->probe(
               "http://dual.attacker.test:{$pubPort}/mcp",
               "Bearer resource_metadata=\"http://dual.attacker.test:{$privPort}/meta\""
            );
         }
         catch (Failure $Failure) {
            $attackA3Refused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack A4 (R3-1 defense-in-depth): direct Remote::send() on mixed [public, non-public] DNS MUST be refused under private: true
         $attackA4Refused = false;
         try {
            $TwoRemote->send(new Request('GET', "http://dual.attacker.test:{$privPort}/meta"));
         }
         catch (Failure $Failure) {
            $attackA4Refused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack A5 (R4-2): same-host DNS rebinding (127.0.0.1 on check() -> 127.0.0.2 on send()) MUST be refused by OAuth::probe() taint
         $attackA5Refused = false;
         try {
            $TwoOAuth->probe(
               "http://rebind.attacker.test:{$pubPort}/mcp",
               "Bearer resource_metadata=\"http://rebind.attacker.test:{$privPort}/meta\""
            );
         }
         catch (Failure $Failure) {
            $attackA5Refused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack B: discovered public AS advertising private 127.0.0.2 registration_endpoint & token_endpoint
         $DiscoveredMeta = $TwoOAuth->discover($pubResource);
         $TwoClient = new Client('pub-client', redirects: ['http://127.0.0.1:9999/cb']);
         $TwoAuth = $TwoOAuth->authorize($DiscoveredMeta, $TwoClient, 'http://127.0.0.1:9999/cb', $pubResource);
         $TwoGrant = new Grant('at-old', 'rt-old', $pubResource, $DiscoveredMeta->Server->issuer);

         $attackBRegisterRefused = false;
         try {
            $TwoOAuth->register($DiscoveredMeta, ['http://127.0.0.1:9999/cb']);
         }
         catch (Failure $Failure) {
            $attackBRegisterRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         $attackBExchangeRefused = false;
         try {
            $TwoOAuth->exchange($DiscoveredMeta, $TwoClient, $TwoAuth, ['code' => 'c1', 'state' => $TwoAuth->state]);
         }
         catch (Failure $Failure) {
            $attackBExchangeRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         $attackBRefreshRefused = false;
         try {
            $TwoOAuth->refresh($DiscoveredMeta, $TwoClient, $TwoGrant);
         }
         catch (Failure $Failure) {
            $attackBRefreshRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Attack C: manually constructed Server (public: false default) with public issuer & private endpoints
         $ManualPublicServer = new Server(
            issuer: "http://127.0.0.1:{$pubPort}/as",
            authorization: "http://127.0.0.1:{$pubPort}/as/authorize",
            token: "http://127.0.0.2:{$privPort}/private/token",
            registration: "http://127.0.0.2:{$privPort}/private/register"
         );
         $ManualAuth = $TwoOAuth->authorize($ManualPublicServer, $TwoClient, 'http://127.0.0.1:9999/cb', $pubResource);
         $attackCRegisterRefused = false;
         try {
            $TwoOAuth->register($ManualPublicServer, ['http://127.0.0.1:9999/cb']);
         }
         catch (Failure $Failure) {
            $attackCRegisterRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }
         $attackCExchangeRefused = false;
         try {
            $TwoOAuth->exchange($ManualPublicServer, $TwoClient, $ManualAuth, ['code' => 'c2', 'state' => $ManualAuth->state]);
         }
         catch (Failure $Failure) {
            $attackCExchangeRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }
         $attackCRefreshRefused = false;
         try {
            $TwoOAuth->refresh($ManualPublicServer, $TwoClient, $TwoGrant);
         }
         catch (Failure $Failure) {
            $attackCRefreshRefused = $Failure->kind === Kinds::Network && $Failure->refusal === true && $TwoRemote->refused === true;
         }

         // # Verify Remote::check() classification directly and confirm ZERO hits ever reached 127.0.0.2!
         $TwoHitsResp = $TwoRemote->send(new Request('GET', "http://127.0.0.1:{$pubPort}/hits"));
         $twoHitsData = json_decode($TwoHitsResp->body, true);
         yield assert(
            assertion: $DiscoveredMeta->Server->public === true
               && $ManualPublicServer->public === false
               && $TwoRemote->check($pubResource) === true
               && $TwoRemote->check($privMeta) === false
               && $TwoRemote->check('http://unresolvable.invalid/mcp') === true
               && $TwoRemote->check('https://u:p@127.0.0.2/mcp') === true
               && $TwoRemote->check('ftp://127.0.0.2/mcp') === true
               && $TwoRemote->check('https://example.com;evil/mcp') === true
               && $attackA1Refused
               && $attackA2Refused
               && $attackA3Refused
               && $attackA4Refused
               && $attackA5Refused
               && $attackBRegisterRefused
               && $attackBExchangeRefused
               && $attackBRefreshRefused
               && $attackCRegisterRefused
               && $attackCExchangeRefused
               && $attackCRefreshRefused
               && ($twoHitsData['hits'] ?? -1) === 0,
            description: 'Under private: true, blocks public->private and dual-stack same-host SSRF across 401 resource_metadata, mixed DNS, and discovered/manual register/exchange/refresh with zero hits to 127.0.0.2'
         );
      }
      finally {
         $Stop($TwoProcess, $TwoPipes);
      }
   }
);
