<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Client_CLI\Tests\DialLiteralsAndPort;


use const OPENSSL_KEYTYPE_RSA;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function array_filter;
use function array_values;
use function assert;
use function explode;
use function fclose;
use function file_put_contents;
use function is_resource;
use function is_string;
use function json_encode;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function pcntl_fork;
use function pcntl_waitpid;
use function stream_context_create;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use Closure;
use Generator;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI;


return new Test(
   description: 'It should pass the target port to $Resolution and vet IP literals only when $resolveLiterals is true',
   test: new Assertions(Case: function (): Generator {
      // @ 1. Default $resolveLiterals is false across TCP, HTTP and WS clients
      $Raw = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      $HTTP = new HTTP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      $WS = new WS_Client_CLI(TCP_Client_CLI::MODE_TEST);
      yield new Assertion(
         description: 'resolveLiterals defaults to false on TCP, HTTP and WS clients',
         fallback: 'resolveLiterals default changed!'
      )
         ->expect([$Raw->resolveLiterals, $HTTP->resolveLiterals, $WS->resolveLiterals])
         ->to->be([false, false, false])
         ->assert();

      // ! Live IPv4 loopback listener
      $Server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      assert($Server !== false);
      $port = (int) explode(':', (string) stream_socket_get_name($Server, false))[1];

      // @ 2. Hostname resolution receives the target port as its 5th argument
      $seen = [];
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      $Client->connectTimeout = 0.5;
      $Client->configure(new TCP_Client_CLI\Configs(host: 'service.example.test', port: $port));
      $Client->Resolution = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ) use (&$seen): array {
         $seen[] = [$host, $targetPort];

         return ['127.0.0.1'];
      };
      $Socket = $Client->connect();
      $connectedName = is_resource($Socket);
      if (is_resource($Socket)) {
         fclose($Socket);
      }
      while (($Accepted = @stream_socket_accept($Server, 0)) !== false) {
         fclose($Accepted);
      }
      $seenEncoded = (string) json_encode($seen);
      yield new Assertion(
         description: 'hostname resolution receives the configured port as its 5th argument',
         fallback: "The seam did not receive the port: {$seenEncoded}"
      )
         ->expect([$connectedName, $seen])
         ->to->be([true, [['service.example.test', $port]]])
         ->assert();

      // @ 3. With $resolveLiterals = true, every IP literal form reaches $Resolution with $port and [] refuses the dial
      $seen = [];
      $Client->resolveLiterals = true;
      $Client->Resolution = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ) use (&$seen): array {
         $seen[] = [$host, $targetPort];

         return [];
      };
      $literals = ['127.0.0.1', '[::1]', '[::ffff:127.0.0.1]', '::1', 'fe80::1%lo', '[fe80::1%25lo]'];
      $allRefused = true;
      foreach ($literals as $literal) {
         $Client->configure(new TCP_Client_CLI\Configs(host: $literal, port: $port));
         if (@$Client->connect() !== false) {
            $allRefused = false;
         }
      }
      $accepted = 0;
      while (($Accepted = @stream_socket_accept($Server, 0.02)) !== false) {
         $accepted++;
         fclose($Accepted);
      }
      $expectedSeen = [];
      foreach ($literals as $literal) {
         $expectedSeen[] = [$literal, $port];
      }
      $literalReport = (string) json_encode([$allRefused, $accepted, $seen]);
      yield new Assertion(
         description: 'opt-in resolveLiterals passes every IP literal form and port to $Resolution and blocks when [] is returned',
         fallback: "Literals were not vetted or leaked a socket: {$literalReport}"
      )
         ->expect([$allRefused, $accepted, $seen])
         ->to->be([true, 0, $expectedSeen])
         ->assert();

      // @ 4. Opt-in resolveLiterals with DNS_Client_CLI + Resolver::classify() blocks all non-public literals and allows an explicitly vetted IP
      $DNS = new DNS_Client_CLI();
      $Client->Resolution = static fn (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ): array => array_values(array_filter(
         $DNS->resolve($host, $Wait, $deadline, $Reactor, $targetPort),
         static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
      ));
      $ssrfBlocked = true;
      foreach (['127.0.0.1', '[::1]', '[::ffff:127.0.0.1]', 'fe80::1%lo', '[fe80::1%25lo]'] as $literal) {
         $Client->configure(new TCP_Client_CLI\Configs(host: $literal, port: $port));
         if (@$Client->connect() !== false) {
            $ssrfBlocked = false;
         }
      }
      $Client->Resolution = static function (
         string $host,
         null|Closure $Wait,
         null|int $deadline,
         object $Reactor,
         int $targetPort
      ) use ($DNS, $port): array {
         if ($targetPort !== $port) {
            return [];
         }

         return $DNS->resolve($host, $Wait, $deadline, $Reactor, $targetPort);
      };
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port));
      $Allowed = $Client->connect();
      $allowedOk = is_resource($Allowed);
      if (is_resource($Allowed)) {
         fclose($Allowed);
      }
      while (($Accepted = @stream_socket_accept($Server, 0)) !== false) {
         fclose($Accepted);
      }
      $ssrfReport = (string) json_encode([$ssrfBlocked, $allowedOk]);
      yield new Assertion(
         description: 'DNS_Client_CLI + Resolver::classify() blocks non-public literals under resolveLiterals and allows vetted dials',
         fallback: "SSRF literal policy or vetted dial failed: {$ssrfReport}"
      )
         ->expect([$ssrfBlocked, $allowedOk])
         ->to->be([true, true])
         ->assert();

      fclose($Server);

      // @ 5. Non-IPv6 bracketed hosts keep their brackets in default TLS peer_name (never stripped to match bare CN/SAN)
      $cfgHost = tempnam(sys_get_temp_dir(), 'bg_11b_hcfg_');
      $PEMHost = tempnam(sys_get_temp_dir(), 'bg_11b_hpem_');
      assert(is_string($cfgHost) && is_string($PEMHost));
      $pidHost = -1;
      try {
         file_put_contents($cfgHost, "[req]\ndistinguished_name=dn\nx509_extensions=v3\n[dn]\nCN=example.test\n[v3]\nsubjectAltName=DNS:example.test\n");
         $KeyHost = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         assert($KeyHost !== false);
         $CSRHost = openssl_csr_new(['commonName' => 'example.test'], $KeyHost, ['digest_alg' => 'sha256', 'config' => $cfgHost]);
         assert($CSRHost !== false);
         $CertHost = openssl_csr_sign($CSRHost, null, $KeyHost, 1, ['digest_alg' => 'sha256', 'config' => $cfgHost, 'x509_extensions' => 'v3']);
         assert($CertHost !== false);
         $certHostPem = '';
         $keyHostPem = '';
         openssl_x509_export($CertHost, $certHostPem);
         openssl_pkey_export($KeyHost, $keyHostPem);
         file_put_contents($PEMHost, "{$certHostPem}{$keyHostPem}");

         $HostTLSServer = stream_socket_server(
            'tcp://127.0.0.1:0',
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $PEMHost]])
         );
         assert($HostTLSServer !== false);
         $hostTLSPort = (int) explode(':', (string) stream_socket_get_name($HostTLSServer, false))[1];

         $pidHost = pcntl_fork();
         assert($pidHost >= 0);
         if ($pidHost === 0) {
            for ($i = 0; $i < 2; $i++) {
               $Peer = @stream_socket_accept($HostTLSServer, 3);
               if (is_resource($Peer) === false) {
                  break;
               }
               @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
               fclose($Peer);
            }
            fclose($HostTLSServer);
            exit(0);
         }
         fclose($HostTLSServer);

         $HostClient = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $HostClient->connectTimeout = 2;
         $HostClient->resolveLiterals = true;
         $HostClient->Resolution = static fn (): array => ['127.0.0.1'];
         $HostClient->configure(new TCP_Client_CLI\Configs(
            host: '[example.test]',
            port: $hostTLSPort,
            secure: ['cafile' => $PEMHost, 'verify_peer' => true, 'verify_peer_name' => true]
         ));
         $BracketedSocket = @$HostClient->connect();
         $bracketedRejected = $BracketedSocket === false;
         if (is_resource($BracketedSocket)) {
            fclose($BracketedSocket);
         }

         $HostClient->configure(new TCP_Client_CLI\Configs(
            host: 'example.test',
            port: $hostTLSPort,
            secure: ['cafile' => $PEMHost, 'verify_peer' => true, 'verify_peer_name' => true]
         ));
         $BareSocket = $HostClient->connect();
         $bareAccepted = is_resource($BareSocket);
         if (is_resource($BareSocket)) {
            fclose($BareSocket);
         }

         yield new Assertion(
            description: 'non-IPv6 bracketed hosts keep their brackets in default TLS peer_name instead of stripping to bare DNS name',
            fallback: 'Bracketed non-IPv6 host was stripped for TLS peer_name!'
         )
            ->expect([$bracketedRejected, $bareAccepted])
            ->to->be([true, true])
            ->assert();
      }
      finally {
         if ($pidHost > 0) {
            pcntl_waitpid($pidHost, $status);
         }
         @unlink($cfgHost);
         @unlink($PEMHost);
      }

      // @ 6. Bracketed IPv6 literal over TLS with resolveLiterals = true strips brackets for peer_name verification
      $V6 = @stream_socket_server('tcp://[::1]:0', $code, $message);
      if ($V6 === false) {
         yield new Assertion(description: 'IPv6 loopback unavailable: bracketed IPv6 TLS peer_name check skipped')->skip();

         return;
      }
      fclose($V6);

      $cfg = tempnam(sys_get_temp_dir(), 'bg_11b_cfg_');
      $PEM = tempnam(sys_get_temp_dir(), 'bg_11b_pem_');
      assert(is_string($cfg) && is_string($PEM));
      $pid = -1;
      try {
         file_put_contents($cfg, "[req]\ndistinguished_name=dn\nx509_extensions=v3\n[dn]\nCN=::1\n[v3]\nsubjectAltName=IP:::1\n");
         $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         assert($Key !== false);
         $CSR = openssl_csr_new(['commonName' => '::1'], $Key, ['digest_alg' => 'sha256', 'config' => $cfg]);
         assert($CSR !== false);
         $Cert = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256', 'config' => $cfg, 'x509_extensions' => 'v3']);
         assert($Cert !== false);
         $certPem = '';
         $keyPem = '';
         openssl_x509_export($Cert, $certPem);
         openssl_pkey_export($Key, $keyPem);
         file_put_contents($PEM, "{$certPem}{$keyPem}");

         $TLSServer = stream_socket_server(
            'tcp://[::1]:0',
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $PEM]])
         );
         assert($TLSServer !== false);
         $name = (string) stream_socket_get_name($TLSServer, false);
         $port6 = (int) substr($name, (int) strrpos($name, ':') + 1);

         $pid = pcntl_fork();
         assert($pid >= 0);
         if ($pid === 0) {
            $Peer = @stream_socket_accept($TLSServer, 3);
            if (is_resource($Peer)) {
               @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
               fclose($Peer);
            }
            fclose($TLSServer);
            exit(0);
         }
         fclose($TLSServer);

         $TLSClient = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $TLSClient->connectTimeout = 2;
         $TLSClient->resolveLiterals = true;
         $TLSClient->Resolution = $DNS->resolve(...);
         $TLSClient->configure(new TCP_Client_CLI\Configs(
            host: '[::1]',
            port: $port6,
            secure: ['cafile' => $PEM, 'verify_peer' => true, 'verify_peer_name' => true]
         ));
         $TLSSocket = $TLSClient->connect();
         $tlsOk = is_resource($TLSSocket);
         if (is_resource($TLSSocket)) {
            fclose($TLSSocket);
         }

         yield new Assertion(
            description: 'bracketed IPv6 literal over TLS verifies peer_name without brackets under resolveLiterals',
            fallback: 'Bracketed IPv6 TLS handshake failed under resolveLiterals'
         )
            ->expect($tlsOk)
            ->to->be(true)
            ->assert();
      }
      finally {
         if ($pid > 0) {
            pcntl_waitpid($pid, $status);
         }
         @unlink($cfg);
         @unlink($PEM);
      }
   })
);
