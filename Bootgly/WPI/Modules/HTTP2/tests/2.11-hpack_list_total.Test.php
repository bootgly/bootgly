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
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Type;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2\HPACK;


return new Test(
   description: 'It should report the header-list octets of the last decoded block, Σ(name + value + 32) over its fields of every representation, at their decoded lengths',
   test: new Assertions(Case: function (): Generator {
      // ! The reference sum of a decoded list
      $sum = static function (array $fields): int {
         $total = 0;
         foreach ($fields as [$name, $value]) {
            $total += strlen($name) + strlen($value) + 32;
         }

         // :
         return $total;
      };

      // @ A fresh codec has decoded nothing
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'A fresh HPACK reports 0',
      )
         ->expect($HPACK->total)
         ->to->be(0)
         ->assert();

      // @ C.4.1: static-indexed fields and a Huffman literal with incremental
      //   indexing (indexed name): 42 + 43 + 38 + 57 = 180
      $fields = $HPACK->decode(hex2bin('828684418cf1e3c2e5f23a6ba0ab90f4ff'), PHP_INT_MAX);
      yield new Assertion(
         description: 'C.4.1 (:method GET, :scheme http, :path /, :authority www.example.com) → 180 octets',
      )
         ->expect([$HPACK->total, $sum($fields ?? [])])
         ->to->be([180, 180])
         ->assert();

      // @ C.4.2 on the same codec: a dynamic-indexed field (62) joins them,
      //   plus cache-control: no-cache (13 + 8 + 32 = 53) → 233
      $fields = $HPACK->decode(hex2bin('828684be5886a8eb10649cbf'), PHP_INT_MAX);
      yield new Assertion(
         description: 'C.4.2 (dynamic :authority + cache-control: no-cache) → 233 octets',
      )
         ->expect([$HPACK->total, $sum($fields ?? []), count($fields ?? [])])
         ->to->be([233, 233, 5])
         ->assert();

      // @ Literals without indexing and never indexed, with new names:
      //   y: 2 (1 + 1 + 32 = 34) + password: secret (8 + 6 + 32 = 46) = 80
      $fields = $HPACK->decode("\x00\x01y\x012" . hex2bin('100870617373776f726406736563726574'), PHP_INT_MAX);
      yield new Assertion(
         description: 'y: 2 (without indexing) + password: secret (never indexed) → 80 octets',
      )
         ->expect([$fields, $HPACK->total])
         ->to->be([[['y', '2'], ['password', 'secret']], 80])
         ->assert();

      // @ A table size update is not a field; an empty block has no field
      yield new Assertion(
         description: 'A block of one size update (to 0) → [] and 0 octets',
      )
         ->expect([$HPACK->decode("\x20", PHP_INT_MAX), $HPACK->total])
         ->to->be([[], 0])
         ->assert();
      $HPACK->decode("\x82", PHP_INT_MAX);
      yield new Assertion(
         description: 'An empty block → [] and 0 octets (after a 42-octet one)',
      )
         ->expect([$HPACK->decode('', PHP_INT_MAX), $HPACK->total])
         ->to->be([[], 0])
         ->assert();

      // @ A block decoded after a refused one reports its own total, not the
      //   partial sum the refused one reached
      $HPACK = new HPACK;
      yield new Assertion(
         description: ':method GET then index 0 → null',
      )
         ->expect($HPACK->decode("\x82\x80", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();
      yield new Assertion(
         description: '...then :path / (5 + 1 + 32) → 38 octets',
      )
         ->expect([$HPACK->decode("\x84", PHP_INT_MAX), $HPACK->total])
         ->to->be([[[':path', '/']], 38])
         ->assert();

      // @ The total is the one the cap measures: a cap equal to it decodes,
      //   one octet less refuses
      $block = hex2bin('828684418cf1e3c2e5f23a6ba0ab90f4ff');
      yield new Assertion(
         description: 'C.4.1 at a 180-octet cap → decoded; at 179 → null',
      )
         ->expect([new HPACK()->decode($block, 180) !== null, new HPACK()->decode($block, 179)])
         ->to->be([true, null])
         ->assert();
   })
);
