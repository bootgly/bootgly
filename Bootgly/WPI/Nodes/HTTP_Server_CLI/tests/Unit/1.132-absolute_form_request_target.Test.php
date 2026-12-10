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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;


/**
 * C-REQ-3 — RFC 9112 §3.2.2 & RFC 9110 §7.4: accept `absolute-form`
 * request-targets (`http://` over cleartext, `https://` over TLS), normalize
 * the URI to origin-form path+query, replace the received `Host` with the
 * target's authority without polluting `Frame::$scans`, and enforce
 * `Request::$allowedHosts` against the target authority.
 */
return new Test(
   description: 'C-REQ-3: absolute-form normalizes URI and uses target authority over Host without memo pollution or allowlist bypass',
   test: new Assertions(Case: function (): Generator {
      $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($pair === false) {
         throw new RuntimeException('stream_socket_pair failed');
      }

      $Connection = new Connection($pair[0], '127.0.0.1', 51004);
      $Connection->encrypted = false;

      $Package = new class($Connection) extends TCPPackages {
         public string $rejection = '';

         public function reject (string $raw): void
         {
            $this->rejected = true;
            $this->rejection = $raw;
         }
      };

      $Reflection = new ReflectionClass(Frame::class);
      $scansProp = $Reflection->getProperty('scans');
      $savedScans = $scansProp->getValue();
      $scansProp->setValue(null, []);
      $savedEnv = SAPI::$Environment;
      $savedHosts = Request::$allowedHosts;

      $Decode = static function (string $wire, bool $tls = false) use ($Package, $Connection): array {
         $Connection->encrypted = $tls;
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->Decoder = null;
         $Request = new Request;
         $buf = $wire;
         $state = $Request->decode($Package, $buf, strlen($wire));

         return [
            'state' => $state,
            'rejection' => $Package->rejection,
            'uri' => $Request->URI,
            'url' => $state === States::Complete ? $Request->URL : '',
            'host' => $state === States::Complete ? $Request->host : '',
         ];
      };

      $r400 = "HTTP/1.1 400 Bad Request\r\n\r\n";

      try {
         SAPI::$Environment = Environments::Production;
         Request::$allowedHosts = [];

         // @ Valid absolute-form shapes over cleartext and TLS
         $basic = $Decode("GET http://127.0.0.1:8080/spec?a=1 HTTP/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n");
         $upperScheme = $Decode("GET HTTP://example.test/spec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\n\r\n");
         $noPath = $Decode("GET http://example.test HTTP/1.1\r\nHost: example.test\r\n\r\n");
         $queryNoSlash = $Decode("GET http://example.test?x=1 HTTP/1.1\r\nHost: example.test\r\n\r\n");
         $ipv6 = $Decode("GET http://[::1]:8080/spec HTTP/1.1\r\nHost: [::1]:8080\r\n\r\n");
         $tlsOk = $Decode("GET https://secure.test/spec HTTP/1.1\r\nHost: other.test\r\n\r\n", tls: true);

         yield new Assertion(
            description: 'Valid absolute-form targets normalize to origin-form and adopt target authority as host',
         )
            ->expect([
               'basic' => [$basic['state'], $basic['uri'], $basic['url'], $basic['host']],
               'upper' => [$upperScheme['state'], $upperScheme['uri'], $upperScheme['host']],
               'no_path' => [$noPath['state'], $noPath['uri'], $noPath['host']],
               'query_no_slash' => [$queryNoSlash['state'], $queryNoSlash['uri'], $queryNoSlash['host']],
               'ipv6' => [$ipv6['state'], $ipv6['uri'], $ipv6['host']],
               'tls' => [$tlsOk['state'], $tlsOk['uri'], $tlsOk['host']],
            ])
            ->to->be([
               'basic' => [States::Complete, '/spec?a=1', '/spec', '127.0.0.1:8080'],
               'upper' => [States::Complete, '/spec', 'example.test'],
               'no_path' => [States::Complete, '/', 'example.test'],
               'query_no_slash' => [States::Complete, '/?x=1', 'example.test'],
               'ipv6' => [States::Complete, '/spec', '[::1]:8080'],
               'tls' => [States::Complete, '/spec', 'secure.test'],
            ])
            ->assert();

         // @ Rejected absolute-form shapes (scheme mismatch, userinfo, empty authority, missing Host on 1.1)
         yield new Assertion(
            description: 'Wrong transport scheme, unsupported scheme, userinfo, empty authority, and Host-less HTTP/1.1 reject with 400',
         )
            ->expect([
               'https_on_plain' => $Decode("GET https://example.test/spec HTTP/1.1\r\nHost: example.test\r\n\r\n", tls: false)['rejection'],
               'http_on_tls' => $Decode("GET http://example.test/spec HTTP/1.1\r\nHost: example.test\r\n\r\n", tls: true)['rejection'],
               'ftp_scheme' => $Decode("GET ftp://example.test/spec HTTP/1.1\r\nHost: example.test\r\n\r\n")['rejection'],
               'userinfo' => $Decode("GET http://user@example.test/spec HTTP/1.1\r\nHost: example.test\r\n\r\n")['rejection'],
               'empty_authority' => $Decode("GET http:///spec HTTP/1.1\r\nHost: example.test\r\n\r\n")['rejection'],
               'missing_host_11' => $Decode("GET http://example.test/spec HTTP/1.1\r\n\r\n")['rejection'],
            ])
            ->to->be([
               'https_on_plain' => $r400,
               'http_on_tls' => $r400,
               'ftp_scheme' => $r400,
               'userinfo' => $r400,
               'empty_authority' => $r400,
               'missing_host_11' => $r400,
            ])
            ->assert();

         // @ Header-block memo isolation: origin-form → absolute-form → origin-form with identical Host block
         $block = "Host: origin.test\r\n\r\n";
         $m1 = $Decode("GET /one HTTP/1.1\r\n{$block}");
         $m2 = $Decode("GET http://override.test/two HTTP/1.1\r\n{$block}");
         $m3 = $Decode("GET /three HTTP/1.1\r\n{$block}");
         yield new Assertion(
            description: 'Absolute-form authority override does not pollute Frame::$scans for subsequent origin-form requests',
         )
            ->expect([$m1['host'], $m2['host'], $m3['host']])
            ->to->be(['origin.test', 'override.test', 'origin.test'])
            ->assert();

         // @ Allowlist enforcement runs on the target authority, never bypassed by an allowed Host header
         Request::$allowedHosts = ['allowed.test'];
         $allowed = $Decode("GET http://allowed.test/spec HTTP/1.1\r\nHost: ignored.test\r\n\r\n");
         $bypass = $Decode("GET http://evil.test/spec HTTP/1.1\r\nHost: allowed.test\r\n\r\n");
         yield new Assertion(
            description: 'Request::$allowedHosts enforces the absolute-form target authority, blocking Host-header bypasses',
         )
            ->expect([
               'allowed_target' => [$allowed['state'], $allowed['host']],
               'hostile_target' => [$bypass['state'], $bypass['rejection']],
            ])
            ->to->be([
               'allowed_target' => [States::Complete, 'allowed.test'],
               'hostile_target' => [States::Rejected, $r400],
            ])
            ->assert();
      }
      finally {
         Request::$allowedHosts = $savedHosts;
         $scansProp->setValue(null, $savedScans);
         SAPI::$Environment = $savedEnv;
         fclose($pair[0]);
         fclose($pair[1]);
      }
   })
);
