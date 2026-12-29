<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO\Resolver\Tests\Classify;


use function assert;
use function json_encode;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Resolver: classify() maps every IPv4/IPv6/mapped/NAT64 literal to its routing scope and unwrap() extracts NAT64 embedded IPv4 addresses',
   test: function () {
      $cases = [
         // # Public unicast (IPv4, IPv6, IPv4-mapped, NAT64 well-known, CIDR edges)
         '1.1.1.1' => Scopes::Public,
         '8.8.8.8' => Scopes::Public,
         '93.184.216.34' => Scopes::Public,
         '100.63.255.255' => Scopes::Public,
         '100.128.0.0' => Scopes::Public,
         '169.253.255.255' => Scopes::Public,
         '169.255.0.0' => Scopes::Public,
         '172.15.255.255' => Scopes::Public,
         '172.32.0.0' => Scopes::Public,
         '192.88.98.255' => Scopes::Public,
         '192.88.100.0' => Scopes::Public,
         '192.169.0.1' => Scopes::Public,
         '2606:2800:220:1:248:1893:25c8:1946' => Scopes::Public,
         '2606:4700::1111' => Scopes::Public,
         '3fff:1000::1' => Scopes::Public,
         '5f01::1' => Scopes::Public,
         '64:ff9b:2::1' => Scopes::Public,
         'fe7f::1' => Scopes::Public,
         '::ffff:8.8.8.8' => Scopes::Public,
         '::ffff:93.184.216.34' => Scopes::Public,
         '64:ff9b::808:808' => Scopes::Public,
         '64:ff9b::93.184.216.34' => Scopes::Public,

         // # Loopback
         '127.0.0.1' => Scopes::Loopback,
         '127.255.255.254' => Scopes::Loopback,
         '::1' => Scopes::Loopback,
         '::ffff:127.0.0.1' => Scopes::Loopback,
         '64:ff9b::7f00:1' => Scopes::Loopback,

         // # Private (RFC 1918, CGNAT, ULA, deprecated site-local, NAT64 local-use)
         '10.0.0.1' => Scopes::Private,
         '172.16.0.1' => Scopes::Private,
         '172.31.255.254' => Scopes::Private,
         '192.168.0.1' => Scopes::Private,
         '192.168.1.1' => Scopes::Private,
         '100.64.0.1' => Scopes::Private,
         '100.127.255.254' => Scopes::Private,
         '::ffff:10.0.0.1' => Scopes::Private,
         'fc00::1' => Scopes::Private,
         'fd12::1' => Scopes::Private,
         'fec0::1' => Scopes::Private,
         'feff::1' => Scopes::Private,
         '64:ff9b:1::1' => Scopes::Private,
         '64:ff9b:1::a00:1' => Scopes::Private,
         '64:ff9b::10.0.0.1' => Scopes::Private,

         // # Link-Local
         '169.254.169.254' => Scopes::LinkLocal,
         '::ffff:169.254.169.254' => Scopes::LinkLocal,
         'fe80::1' => Scopes::LinkLocal,
         'febf::1' => Scopes::LinkLocal,
         '64:ff9b::169.254.169.254' => Scopes::LinkLocal,

         // # Multicast
         '224.0.0.1' => Scopes::Multicast,
         '239.255.255.250' => Scopes::Multicast,
         'ff02::1' => Scopes::Multicast,
         'ff0e::1' => Scopes::Multicast,
         '64:ff9b::e000:1' => Scopes::Multicast,

         // # Unspecified
         '0.0.0.0' => Scopes::Unspecified,
         '0.1.2.3' => Scopes::Unspecified,
         '::' => Scopes::Unspecified,
         '64:ff9b::' => Scopes::Unspecified,

         // # Reserved / special-purpose / documentation / benchmarking / SIIT / 6to4 / SRv6
         '192.0.0.1' => Scopes::Reserved,
         '192.0.2.1' => Scopes::Reserved,
         '192.88.99.1' => Scopes::Reserved,
         '198.18.0.1' => Scopes::Reserved,
         '198.51.100.1' => Scopes::Reserved,
         '203.0.113.1' => Scopes::Reserved,
         '240.0.0.1' => Scopes::Reserved,
         '255.255.255.255' => Scopes::Reserved,
         '::7f00:1' => Scopes::Reserved,
         '::ffff:0:7f00:1' => Scopes::Reserved,
         '100::1' => Scopes::Reserved,
         '2001:db8::1' => Scopes::Reserved,
         '2002:7f00:1::1' => Scopes::Reserved,
         '3fff::1' => Scopes::Reserved,
         '3fff:0fff::1' => Scopes::Reserved,
         '5f00::1' => Scopes::Reserved,
         '64:ff9b::c058:6301' => Scopes::Reserved,

         // # Invalid / non-bare literals
         '' => null,
         'localhost' => null,
         '[::1]' => null,
         '[2606:4700::1111]' => null,
         'fe80::1%lo' => null,
         '[fe80::1%25lo]' => null,
         '0177.0.0.1' => null,
         '2130706433' => null,
         "127.0.0.1\0" => null,
         'not-an-ip' => null,
      ];

      $mismatches = [];
      foreach ($cases as $IP => $expected) {
         $actual = Resolver::classify($IP);
         if ($actual !== $expected) {
            $mismatches[$IP] = [
               'expected' => $expected?->name,
               'actual' => $actual?->name,
            ];
         }
      }

      $encoded = (string) json_encode($mismatches);
      yield assert(
         assertion: $mismatches === [],
         description: "classify() assigns the exact routing scope for every address class: {$encoded}"
      );

      // @ unwrap() extracts the embedded IPv4 from NAT64 well-known prefix `64:ff9b::/96` only
      $unwrapCases = [
         '64:ff9b::808:808' => '8.8.8.8',
         '64:ff9b::7f00:1' => '127.0.0.1',
         '64:ff9b::93.184.216.34' => '93.184.216.34',
         '64:ff9b::' => '0.0.0.0',
         '64:ff9b:1::1' => null,
         '64:ff9b:2::1' => null,
         '::ffff:127.0.0.1' => null,
         '8.8.8.8' => null,
         '::1' => null,
         '[64:ff9b::808:808]' => null,
         '64:ff9b::808:808%eth0' => null,
         '' => null,
      ];
      $unwrapMismatches = [];
      foreach ($unwrapCases as $IP => $expected) {
         $actual = Resolver::unwrap($IP);
         if ($actual !== $expected) {
            $unwrapMismatches[$IP] = ['expected' => $expected, 'actual' => $actual];
         }
      }
      $unwrapEncoded = (string) json_encode($unwrapMismatches);
      yield assert(
         assertion: $unwrapMismatches === [],
         description: "unwrap() extracts the canonical IPv4 only from NAT64 64:ff9b::/96: {$unwrapEncoded}"
      );
   }
);
