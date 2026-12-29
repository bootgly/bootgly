<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Atomic\GuardUnit;


use function array_map;
use function assert;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function str_contains;
use function var_dump;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use stdClass;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Hop;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard\Reasons;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;


return new Test(
   description: 'Guard: constructor validation, redaction, pre-DNS host/port/scheme/credentials screening, post-DNS scopes/mixed/taint vetting, Hop/Reasons contracts, Response reset, and hot-path slot budget',
   test: function () {
      // @ 1. Guard defaults & constructor validation
      $Default = new Guard;
      $SecureDefault = new Guard(secureOnly: true);
      $AnyPort = new Guard(ports: []);
      $Deduped = new Guard(
         ports: [443, 80, 443, 8443],
         scopes: [Scopes::Public, Scopes::Loopback, Scopes::Public]
      );

      $badInputs = [
         static fn () => new Guard(ports: [0]),
         static fn () => new Guard(ports: [65536]),
         static fn () => new Guard(ports: [-1]),
         static fn () => new Guard(ports: ['80']),
         static fn () => new Guard(scopes: []),
         static fn () => new Guard(scopes: ['public']),
         static fn () => new Guard(scopes: [new stdClass]),
      ];
      $rejectedAll = true;
      foreach ($badInputs as $Case) {
         $threw = false;
         try {
            $Case();
         }
         catch (InvalidArgumentException) {
            $threw = true;
         }
         if ($threw === false) {
            $rejectedAll = false;
            break;
         }
      }

      yield assert(
         assertion: $Default->ports === [80, 443]
            && $Default->scopes === [Scopes::Public]
            && $Default->secureOnly === false
            && $Default->taint === true
            && $Default->mixed === false
            && $Default->Veto === null
            && $SecureDefault->ports === [443]
            && $AnyPort->ports === []
            && $Deduped->ports === [443, 80, 8443]
            && $Deduped->scopes === [Scopes::Public, Scopes::Loopback]
            && $rejectedAll,
         description: 'Guard enforces fail-closed constructor defaults, deduplication and InvalidArgumentException validation'
      );

      // @ 2. Callable normalization + Redactable #[Secret] on Guard::$Veto
      $secret = 'SYNTH-GUARD-VETO-SECRET-16.1';
      $VetoHolder = new Guard(Veto: static function (Hop $Hop) use ($secret): bool {
         return $Hop->host !== $secret;
      });
      $Dumper = new Dumper('plain');
      $Dumper->depth = 16;
      ob_start();
      var_dump($VetoHolder);
      $varDump = (string) ob_get_clean();
      $printR = print_r($VetoHolder, true);
      $dumped = $Dumper->dump($VetoHolder);

      $Invokable = new class {
         public function __invoke (Hop $Hop): bool
         {
            return $Hop->port === 443;
         }
      };
      $FromCallable = new Guard(Veto: $Invokable);

      yield assert(
         assertion: $FromCallable->Veto !== null
            && str_contains($varDump, $secret) === false
            && str_contains($printR, $secret) === false
            && str_contains($dumped, $secret) === false
            && str_contains($dumped, Secret::MASK),
         description: 'Guard normalizes callable $Veto to Closure and masks $Veto secrets in debug dumps'
      );

      // @ 3. All 10 Guard\Reasons backing values & describe() mapping (redirect: false & true)
      $values = array_map(static fn (Reasons $Reason): string => $Reason->value, Reasons::cases());
      $expectedDescriptions = [
         [Reasons::Address, 'Address Refused', 'Address Refused'],
         [Reasons::Credentials, 'Credentials Refused', 'Redirect Refused'],
         [Reasons::Downgrade, 'Insecure Redirect', 'Insecure Redirect'],
         [Reasons::Hops, 'Too Many Redirects', 'Too Many Redirects'],
         [Reasons::Host, 'Host Refused', 'Host Refused'],
         [Reasons::Mixed, 'Mixed Address Refused', 'Mixed Address Refused'],
         [Reasons::Port, 'Port Refused', 'Port Refused'],
         [Reasons::Redirect, 'Redirect Refused', 'Redirect Refused'],
         [Reasons::Scheme, 'Scheme Refused', 'Scheme Refused'],
         [Reasons::Taint, 'Taint Refused', 'Taint Refused'],
      ];
      $describeOk = true;
      foreach ($expectedDescriptions as [$Reason, $initialDesc, $redirectDesc]) {
         if ($Reason->describe(false) !== $initialDesc || $Reason->describe(true) !== $redirectDesc) {
            $describeOk = false;
            break;
         }
      }
      yield assert(
         assertion: $values === [
            'address', 'credentials', 'downgrade', 'hops', 'host',
            'mixed', 'port', 'redirect', 'scheme', 'taint',
         ] && $describeOk,
         description: 'Guard\\Reasons exposes all 10 deterministic string-backed refusal cases and exact describe() mappings'
      );

      // @ 4. Pre-DNS screening: credentials, scheme, port, obscure IPv4, internal hostnames, canonical literals
      $AllScopes = new Guard(
         ports: [],
         scopes: [Scopes::Public, Scopes::Loopback, Scopes::Private]
      );
      $LoopbackOnly = new Guard(ports: [], scopes: [Scopes::Loopback]);
      $PrivateOnly = new Guard(ports: [], scopes: [Scopes::Private]);

      $obscureHosts = [
         '2130706433',
         '0177.0.0.1',
         '0x7f.1',
         '127.1',
         '127.0.1',
         '0x7f000001',
         '127.00.0.1',
         '127.0.0.1.',
         '127.0.0.256',
         '0',
         '0177.0x1',
         '[127.0.0.1]',
         '[::1%eth0]',
         'fe80::1%eth0',
         '',
         'a..b.com',
         '-bad.com',
         'bad host.example',
      ];
      $obscureFailed = [];
      foreach ($obscureHosts as $badHost) {
         if ($AllScopes->screen($badHost, 80, false) !== Reasons::Host) {
            $obscureFailed[] = $badHost;
         }
      }

      yield assert(
         assertion: $obscureFailed === []
            && $Default->screen('user:pass@example.com', 80, false) === Reasons::Credentials
            && $Default->screen('example.com', 80, false, credentials: true) === Reasons::Credentials
            && $SecureDefault->screen('example.com', 443, false) === Reasons::Scheme
            && $SecureDefault->screen('example.com', 443, true) === null
            && $Default->screen('example.com', 8080, false) === Reasons::Port
            && $AnyPort->screen('example.com', 8080, false) === null
            && $AnyPort->screen('example.com', 0, false) === Reasons::Port
            && $AnyPort->screen('example.com', 65536, false) === Reasons::Port
            && $Default->screen('localhost', 80, false) === Reasons::Host
            && $Default->screen('foo.localhost', 80, false) === Reasons::Host
            && $Default->screen('LOCALHOST.', 80, false) === Reasons::Host
            && $LoopbackOnly->screen('localhost', 8080, false) === null
            && $LoopbackOnly->screen('foo.localhost', 8080, false) === null
            && $Default->screen('svc.local', 80, false) === Reasons::Host
            && $Default->screen('db.internal', 80, false) === Reasons::Host
            && $Default->screen('postgres', 80, false) === Reasons::Host
            && $LoopbackOnly->screen('postgres', 8080, false) === Reasons::Host
            && $PrivateOnly->screen('svc.local', 8080, false) === null
            && $PrivateOnly->screen('db.internal', 8080, false) === null
            && $PrivateOnly->screen('postgres', 8080, false) === null
            && $Default->screen('127.0.0.1', 80, false) === null
            && $Default->screen('::1', 80, false) === null
            && $Default->screen('[::1]', 80, false) === null
            && $Default->screen('[::ffff:127.0.0.1]', 80, false) === null
            && $Default->screen('example.com.', 443, true) === null,
         description: 'Guard::screen() enforces credentials, scheme, port, obscure IPv4, internal hostnames, and canonical IP literal bypass'
      );

      // @ 5. Post-DNS IP vetting: scopes, mixed (false vs true), taint (true vs false), NAT64 & IPv4-mapped IPv6
      $MixedAllow = new Guard(ports: [], scopes: [Scopes::Public], mixed: true);
      $PubLoopStrict = new Guard(ports: [], scopes: [Scopes::Public, Scopes::Loopback], taint: true, mixed: false);
      $PubLoopUntainted = new Guard(ports: [], scopes: [Scopes::Public, Scopes::Loopback], taint: false, mixed: false);
      $PubLoopMixed = new Guard(ports: [], scopes: [Scopes::Public, Scopes::Loopback], taint: true, mixed: true);

      $nonPublic = [
         '127.0.0.1', '::1', '10.0.0.1', '172.16.0.1', '192.168.1.1',
         '169.254.169.254', 'fe80::1', '100.64.0.1', '0.0.0.0',
         '224.0.0.1', '240.0.0.1', '::ffff:127.0.0.1',
         '64:ff9b::127.0.0.1', '64:ff9b::169.254.169.254',
      ];
      $blockedAllNonPublic = true;
      foreach ($nonPublic as $IP) {
         if ($Default->vet([$IP])[0] !== Reasons::Address) {
            $blockedAllNonPublic = false;
            break;
         }
      }

      yield assert(
         assertion: $blockedAllNonPublic
            && $Default->vet(['93.184.216.34']) === [null, ['93.184.216.34'], true]
            && $Default->vet(['64:ff9b::93.184.216.34']) === [null, ['64:ff9b::93.184.216.34'], true]
            && $Default->vet(['93.184.216.34', '127.0.0.1']) === [Reasons::Mixed, [], false]
            && $PubLoopStrict->vet(['93.184.216.34', '127.0.0.1']) === [Reasons::Mixed, [], false]
            && $PrivateOnly->vet(['10.0.0.1', '127.0.0.1']) === [Reasons::Mixed, [], false]
            && $MixedAllow->vet(['93.184.216.34', '127.0.0.1']) === [null, ['93.184.216.34'], true]
            && $MixedAllow->vet(['127.0.0.1', '10.0.0.1']) === [Reasons::Address, [], false]
            && $PubLoopStrict->vet(['127.0.0.1'], tainted: false) === [null, ['127.0.0.1'], false]
            && $PubLoopStrict->vet(['127.0.0.1'], tainted: true) === [Reasons::Taint, [], false]
            && $PubLoopUntainted->vet(['127.0.0.1'], tainted: true) === [null, ['127.0.0.1'], false]
            && $PubLoopMixed->vet(['93.184.216.34', '127.0.0.1'], tainted: false) === [null, ['93.184.216.34', '127.0.0.1'], false]
            && $PubLoopMixed->vet(['93.184.216.34', '127.0.0.1'], tainted: true) === [null, ['93.184.216.34'], true]
            && $PubLoopMixed->vet(['127.0.0.1'], tainted: true) === [Reasons::Taint, [], false],
         description: 'Guard::vet() enforces scopes, fail-closed mixed policy, mixed filtering, NAT64/mapped IPv6, and taint'
      );

      // @ 6. Guard::approve() fail-closed semantics & Hop immutability
      $Hop = new Hop(
         host: 'api.example.com',
         port: 443,
         secure: true,
         URI: '/v1/data?x=1',
         method: 'GET',
         code: 0,
         hop: 0,
         same: true,
         originHost: 'api.example.com',
         originPort: 443,
         originSecure: true,
         addresses: ['93.184.216.34'],
         public: true
      );
      $AllowVeto = new Guard(Veto: static fn (Hop $H): bool => $H->public && $H->hop === 0);
      $TruthyVeto = new Guard(Veto: static fn (Hop $H) => 1);
      $ThrowVeto = new Guard(Veto: static function (Hop $H): bool {
         throw new RuntimeException('veto exploded');
      });

      yield assert(
         assertion: $Default->approve($Hop) === true
            && $AllowVeto->approve($Hop) === true
            && $TruthyVeto->approve($Hop) === false
            && $ThrowVeto->approve($Hop) === false
            && Guard::normalize('[0:0::1]') === '::1'
            && Guard::normalize('Example.COM.') === 'example.com',
         description: 'Guard::approve() requires strict true and fails closed on truthy returns or throws'
      );

      // @ 7. Response::$refusal / $address & Request guard/redirect metadata defaults and reset()
      $Response = new Response;
      $defaultOk = $Response->refusal === null && $Response->address === '';
      $Response->refusal = Reasons::Taint;
      $Response->address = '127.0.0.1';
      $Response->reset();

      $Request = new Request;
      $reqDefaultOk = $Request->tainted === false
         && $Request->redirectCode === 0
         && $Request->redirectSame === true
         && $Request->originHost === ''
         && $Request->originPort === 0
         && $Request->originSecure === false;
      $Request->tainted = true;
      $Request->redirectCode = 302;
      $Request->redirectSame = false;
      $Request->originHost = 'origin.example.test';
      $Request->originPort = 8443;
      $Request->originSecure = true;
      $Request->reset();

      yield assert(
         assertion: $defaultOk && $Response->refusal === null && $Response->address === ''
            && $reqDefaultOk
            && $Request->tainted === false
            && $Request->redirectCode === 0
            && $Request->redirectSame === true
            && $Request->originHost === ''
            && $Request->originPort === 0
            && $Request->originSecure === false,
         description: 'Response and Request initialize and reset Guard refusal, peer address, taint and origin metadata'
      );

      // @ 8. Hot-path backed property slot invariant on HTTP_Client_CLI (<= 85 backed, <= 86 total; +1 vs f0667998)
      $Reflection = new ReflectionClass(HTTP_Client_CLI::class);
      $seen = [];
      $backed = 0;
      $virtual = 0;
      for ($Class = $Reflection; $Class !== false; $Class = $Class->getParentClass()) {
         foreach ($Class->getProperties() as $Property) {
            if ($Property->isStatic()) {
               continue;
            }
            $key = ($Property->isPrivate() ? $Property->getDeclaringClass()->getName() . '::' : '') . $Property->getName();
            if (isSet($seen[$key])) {
               continue;
            }
            $seen[$key] = true;
            if ($Property->isVirtual()) {
               $virtual++;
            }
            else {
               $backed++;
            }
         }
      }

      yield assert(
         assertion: $backed <= 85 && ($backed + $virtual) <= 86,
         description: "HTTP_Client_CLI property slots stay within +1 budget (backed={$backed}, virtual={$virtual})"
      );
   }
);
