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


use function assert;
use function count;
use function json_encode;
use function str_repeat;
use RuntimeException;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Failure;
use Bootgly\API\Security\OAuth\Failure\Kinds;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Remote\Response;


return new Test(
   description: 'OAuth injected Fetcher refusal aborts discovery immediately, keeps non-refusal fallthrough intact, and matches Resolver::classify()',
   test: function () {
      // @ 1. Failure::$refusal defaults to false and preserves refusal: true
      $Default = new Failure(Kinds::Network, 'transient');
      $Refusal = new Failure(Kinds::Network, 'SSRF blocked', refusal: true);
      yield assert(
         assertion: $Default->refusal === false && $Refusal->refusal === true,
         description: 'Failure exposes public private(set) bool $refusal defaulting to false'
      );

      // @ 2. Injected fetcher throwing Failure(..., refusal: true) aborts probe() on candidate 1 (0 fallback URLs tried)
      $probeURLs = [];
      $ProbeRemote = new Remote(Fetcher: static function (Request $Request) use (&$probeURLs): Response {
         $probeURLs[] = $Request->URI;

         throw new Failure(Kinds::Network, 'Destination refused by SSRF policy.', refusal: true);
      });
      $probeCaught = null;
      try {
         (new OAuth(Remote: $ProbeRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $probeCaught = $Failure;
      }
      yield assert(
         assertion: $probeCaught !== null
            && $probeCaught->refusal === true
            && $ProbeRemote->refused === true
            && $probeURLs === ['https://rs.example.com/custom-meta'],
         description: 'probe() halts at candidate 1 when an injected fetcher throws a refusal Failure'
      );

      // @ 3. Injected fetcher throwing Failure(..., refusal: true) aborts describe() on candidate 1 (0 fallback URLs tried)
      $describeURLs = [];
      $DescribeRemote = new Remote(Fetcher: static function (Request $Request) use (&$describeURLs): Response {
         $describeURLs[] = $Request->URI;

         throw new Failure(Kinds::Network, 'Destination refused by SSRF policy.', refusal: true);
      });
      $describeCaught = null;
      try {
         (new OAuth(Remote: $DescribeRemote))->describe('https://as.example.com/tenant');
      }
      catch (Failure $Failure) {
         $describeCaught = $Failure;
      }
      yield assert(
         assertion: $describeCaught !== null
            && $describeCaught->refusal === true
            && $DescribeRemote->refused === true
            && $describeURLs === ['https://as.example.com/.well-known/oauth-authorization-server/tenant'],
         description: 'describe() halts at candidate 1 when an injected fetcher throws a refusal Failure'
      );

      // @ 4. Refusal on candidate 2 (after candidate 1 returned 404) halts immediately without trying candidate 3
      $midURLs = [];
      $MidRemote = new Remote(Fetcher: static function (Request $Request) use (&$midURLs): Response {
         $midURLs[] = $Request->URI;
         if (count($midURLs) === 1) {
            return new Response(404, '');
         }

         throw new Failure(Kinds::Network, 'Blocked on hop 2.', refusal: true);
      });
      $midCaught = null;
      try {
         (new OAuth(Remote: $MidRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $midCaught = $Failure;
      }
      yield assert(
         assertion: $midCaught !== null
            && $midCaught->refusal === true
            && $MidRemote->refused === true
            && count($midURLs) === 2,
         description: 'probe() halts immediately when candidate 2 throws a refusal Failure without trying candidate 3'
      );

      // @ 5. discover() aborts AS discovery immediately on injected fetcher refusal after probe() succeeds
      $discoverURLs = [];
      $DiscoverRemote = new Remote(Fetcher: static function (Request $Request) use (&$discoverURLs): Response {
         $discoverURLs[] = $Request->URI;
         if (count($discoverURLs) === 1) {
            return new Response(200, (string) json_encode([
               'resource' => 'https://rs.example.com/api/mcp',
               'authorization_servers' => ['https://as.example.com/tenant'],
            ]));
         }

         throw new Failure(Kinds::Network, 'AS blocked by policy.', refusal: true);
      });
      $discoverCaught = null;
      try {
         (new OAuth(Remote: $DiscoverRemote))->discover('https://rs.example.com/api/mcp');
      }
      catch (Failure $Failure) {
         $discoverCaught = $Failure;
      }
      yield assert(
         assertion: $discoverCaught !== null
            && $discoverCaught->refusal === true
            && $DiscoverRemote->refused === true
            && count($discoverURLs) === 2,
         description: 'discover() halts AS lookup at candidate 1 on injected fetcher refusal'
      );

      // @ 6. Non-refusal Failure (refusal: false) and plain RuntimeException STILL fall through every candidate
      $transientCalls = 0;
      $TransientRemote = new Remote(Fetcher: static function () use (&$transientCalls): Response {
         $transientCalls++;

         throw new Failure(Kinds::Network, 'temporary connection reset');
      });
      $transientCaught = null;
      try {
         (new OAuth(Remote: $TransientRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $transientCaught = $Failure;
      }

      $runtimeCalls = 0;
      $RuntimeRemote = new Remote(Fetcher: static function () use (&$runtimeCalls): Response {
         $runtimeCalls++;

         throw new RuntimeException('socket read error');
      });
      $runtimeCaught = null;
      try {
         (new OAuth(Remote: $RuntimeRemote))->describe('https://as.example.com/tenant');
      }
      catch (Failure $Failure) {
         $runtimeCaught = $Failure;
      }
      yield assert(
         assertion: $transientCaught !== null
            && $transientCaught->refusal === false
            && $TransientRemote->refused === false
            && $transientCalls === 3
            && $runtimeCaught !== null
            && $runtimeCaught->refusal === false
            && $RuntimeRemote->refused === false
            && $runtimeCalls === 3,
         description: 'Non-refusal Failure and plain RuntimeException preserve candidate fallthrough'
      );

      // @ 7. Stale $Remote->refused resets on subsequent send(), and preflight refusals set $Failure->refusal === true
      $mode = 'refuse';
      $ReuseRemote = new Remote(Fetcher: static function () use (&$mode): Response {
         if ($mode === 'refuse') {
            throw new Failure(Kinds::Network, 'blocked', refusal: true);
         }
         if ($mode === 'transient') {
            throw new Failure(Kinds::Network, 'transient', refusal: false);
         }

         return new Response(200, '{}');
      });
      $preflightRefusal = false;
      try {
         $ReuseRemote->send(new Request('GET', 'http://as.example.com/meta'));
      }
      catch (Failure $Failure) {
         $preflightRefusal = $Failure->refusal === true && $ReuseRemote->refused === true;
      }
      try {
         $ReuseRemote->send(new Request('GET', 'https://as.example.com/meta'));
      }
      catch (Failure) {
      }
      $afterRefuse = $ReuseRemote->refused;
      $mode = 'transient';
      try {
         $ReuseRemote->send(new Request('GET', 'https://as.example.com/meta'));
      }
      catch (Failure) {
      }
      $afterTransient = $ReuseRemote->refused;
      $mode = 'ok';
      $ReuseRemote->send(new Request('GET', 'https://as.example.com/meta'));
      $afterOk = $ReuseRemote->refused;
      yield assert(
         assertion: $preflightRefusal && $afterRefuse === true && $afterTransient === false && $afterOk === false,
         description: 'Preflight refusals carry refusal: true and $Remote->refused resets cleanly across calls'
      );

      // @ 8. OAuth\Remote::permit() and Resolver::classify() match explicit ground-truth verdicts
      $Probe = new class extends Remote {
         public function evaluate (string $IP): bool
         {
            return $this->permit($IP);
         }
      };
      $expected = [
         '8.8.8.8' => true,
         '1.1.1.1' => true,
         '93.184.216.34' => true,
         '2606:2800:220:1:248:1893:25c8:1946' => true,
         '::ffff:8.8.8.8' => true,
         '64:ff9b::93.184.216.34' => true,
         '127.0.0.1' => false,
         '::1' => false,
         '10.0.0.1' => false,
         '172.16.0.1' => false,
         '192.168.1.1' => false,
         '169.254.169.254' => false,
         'fe80::1' => false,
         '100.64.0.1' => false,
         '0.0.0.0' => false,
         '224.0.0.1' => false,
         '240.0.0.1' => false,
         '192.88.99.1' => false,
         '::ffff:127.0.0.1' => false,
         '::ffff:169.254.169.254' => false,
         '64:ff9b::10.0.0.1' => false,
         '64:ff9b::169.254.169.254' => false,
         '64:ff9b:1::1' => false,
         'fec0::1' => false,
         '3fff::1' => false,
         '5f00::1' => false,
         'ff02::1' => false,
         '::' => false,
         '::7f00:1' => false,
         '::ffff:0:7f00:1' => false,
         'fc00::1' => false,
         '2001:db8::1' => false,
         '2002:7f00:1::1' => false,
         '[::1]' => false,
         'fe80::1%lo' => false,
         '' => false,
      ];
      $drifts = [];
      foreach ($expected as $IP => $verdict) {
         if (
            $Probe->evaluate($IP) !== $verdict
            || (Resolver::classify($IP) === Scopes::Public) !== $verdict
         ) {
            $drifts[] = $IP;
         }
      }
      yield assert(
         assertion: $drifts === [],
         description: 'OAuth\\Remote::permit() and Resolver::classify() === Scopes::Public match every ground-truth verdict'
      );

      // @ 9. Subclass overriding Remote::send() throwing Failure(..., refusal: true) aborts probe()/describe() at candidate 1 even when $Remote->refused is false
      $DirectOverride = new class extends Remote {
         public int $calls = 0;


         public function send (Request $Request, bool $publicOnly = false): Response
         {
            $this->calls++;

            throw new Failure(Kinds::Network, 'custom remote refusal', refusal: true);
         }
      };
      $directProbeRefusal = false;
      try {
         (new OAuth(Remote: $DirectOverride))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $directProbeRefusal = $Failure->refusal === true && $DirectOverride->refused === false;
      }
      $probeCalls = $DirectOverride->calls;

      $DirectOverride->calls = 0;
      $directDescribeRefusal = false;
      try {
         (new OAuth(Remote: $DirectOverride))->describe('https://as.example.com/tenant');
      }
      catch (Failure $Failure) {
         $directDescribeRefusal = $Failure->refusal === true && $DirectOverride->refused === false;
      }
      $describeCalls = $DirectOverride->calls;
      yield assert(
         assertion: $directProbeRefusal && $probeCalls === 1 && $directDescribeRefusal && $describeCalls === 1,
         description: 'probe() and describe() honor $Failure->refusal even from a Remote::send() subclass override'
      );

      // @ 10. Subclass overriding permit() for an IPv4 address applies equally to its NAT64 64:ff9b::/96 translation
      $DenyExtra = new class extends Remote {
         protected function permit (string $IP): bool
         {
            if ($IP === '198.51.101.5') {
               return false;
            }
            if ($IP === '127.0.0.9') {
               return true;
            }

            return parent::permit($IP);
         }

         public function evaluate (string $IP): bool
         {
            return $this->permit($IP);
         }
      };
      yield assert(
         assertion: $DenyExtra->evaluate('198.51.101.5') === false
            && $DenyExtra->evaluate('64:ff9b::c633:6505') === false
            && $DenyExtra->evaluate('64:ff9b::808:808') === true
            && $DenyExtra->evaluate('64:ff9b::7f00:1') === false
            && $DenyExtra->evaluate('64:ff9b::7f00:9') === true,
         description: 'OAuth\\Remote::permit() preserves subclass IPv4 allow/deny overrides over NAT64 64:ff9b::/96'
      );

      // @ 11. Injected fetcher response-size overflow sets $Failure->refusal = true and aborts probe() on candidate 1
      $sizeCalls = 0;
      $OversizedRemote = new Remote(
         Fetcher: static function () use (&$sizeCalls): Response {
            $sizeCalls++;

            return new Response(200, str_repeat('a', 32));
         },
         size: 16
      );
      $sizeRefusal = false;
      try {
         (new OAuth(Remote: $OversizedRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $sizeRefusal = $Failure->refusal === true && $OversizedRemote->refused === true;
      }
      yield assert(
         assertion: $sizeRefusal && $sizeCalls === 1,
         description: 'Oversized custom-fetcher response carries refusal: true and aborts discovery at candidate 1'
      );

      // @ 12. Wrapped Failure(refusal: true) inside Throwable::$previous preserves refusal and halts probe() on candidate 1 (D33 NET-L1)
      $wrappedCalls = 0;
      $WrappedRemote = new Remote(Fetcher: static function () use (&$wrappedCalls): Response {
         $wrappedCalls++;
         $Inner = new Failure(Kinds::Network, 'SSRF policy blocked.', refusal: true);

         throw new RuntimeException('transport adapter error', 0, new RuntimeException('layer 1', 0, $Inner));
      });
      $wrappedRefusal = false;
      try {
         (new OAuth(Remote: $WrappedRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $wrappedRefusal = $Failure->refusal === true && $WrappedRemote->refused === true;
      }
      yield assert(
         assertion: $wrappedRefusal && $wrappedCalls === 1,
         description: 'Wrapped Failure(refusal: true) in getPrevious() chain preserves refusal: true and aborts probe() at candidate 1'
      );

      // @ 13. Outer Failure(refusal: false) wrapping an inner Failure(refusal: true) also preserves refusal: true (SC-9)
      $outerFailureCalls = 0;
      $OuterFailureRemote = new Remote(Fetcher: static function () use (&$outerFailureCalls): Response {
         $outerFailureCalls++;
         $Inner = new Failure(Kinds::Network, 'SSRF policy blocked.', refusal: true);

         throw new Failure(Kinds::Network, 'outer transport wrapper', refusal: false, Previous: $Inner);
      });
      $outerFailureRefusal = false;
      try {
         (new OAuth(Remote: $OuterFailureRemote))->probe(
            'https://rs.example.com/api/mcp',
            'Bearer resource_metadata="https://rs.example.com/custom-meta"'
         );
      }
      catch (Failure $Failure) {
         $outerFailureRefusal = $Failure->refusal === true && $OuterFailureRemote->refused === true;
      }
      yield assert(
         assertion: $outerFailureRefusal && $outerFailureCalls === 1,
         description: 'Outer Failure(refusal: false) wrapping inner Failure(refusal: true) preserves refusal: true and halts probe() at candidate 1'
      );
   }
);
