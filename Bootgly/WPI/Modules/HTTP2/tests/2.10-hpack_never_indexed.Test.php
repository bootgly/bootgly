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
   description: 'It should decode never-indexed literals without touching the dynamic table (RFC 7541 §6.2.3), counting them, like every other field representation, against the header-list cap',
   test: new Assertions(Case: function (): Generator {
      // @ C.2.3 — never-indexed literal, new name
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'C.2.3 never-indexed literal → [password, secret]',
      )
         ->expect($HPACK->decode(hex2bin('100870617373776f726406736563726574'), PHP_INT_MAX))
         ->to->be([['password', 'secret']])
         ->assert();
      yield new Assertion(
         description: '...and nothing entered the dynamic table (62 is unknown)',
      )
         ->expect($HPACK->decode("\xbe", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ Never indexed with a static name index needing 2 octets (23 = 1f08)
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Never indexed, name index 23 (1f08) → [authorization, Bearer t0k]',
      )
         ->expect($HPACK->decode("\x1f\x08\x0aBearer t0k", PHP_INT_MAX))
         ->to->be([['authorization', 'Bearer t0k']])
         ->assert();
      yield new Assertion(
         description: '...and nothing entered the dynamic table',
      )
         ->expect($HPACK->decode("\xbe", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ Never indexed with a single-octet name index and a Huffman value (C.4.1 octets)
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Never indexed, name index 1 (11), Huffman value → [:authority, www.example.com]',
      )
         ->expect($HPACK->decode(hex2bin('118cf1e3c2e5f23a6ba0ab90f4ff'), PHP_INT_MAX))
         ->to->be([[':authority', 'www.example.com']])
         ->assert();
      yield new Assertion(
         description: '...and nothing entered the dynamic table',
      )
         ->expect($HPACK->decode("\xbe", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ Between two indexed literals a never-indexed one shifts no index
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'x: 1 (with indexing) · y: 2 (never indexed) · z: 3 (with indexing) → decoded in order',
      )
         ->expect($HPACK->decode("\x40\x01x\x011\x10\x01y\x012\x40\x01z\x013", PHP_INT_MAX))
         ->to->be([['x', '1'], ['y', '2'], ['z', '3']])
         ->assert();
      yield new Assertion(
         description: '...62 is z, 63 is x, 64 is unknown',
      )
         ->expect([
            $HPACK->decode("\xbe\xbf", PHP_INT_MAX),
            $HPACK->decode("\xc0", PHP_INT_MAX)
         ])
         ->to->be([[['z', '3'], ['x', '1']], null])
         ->assert();

      // @ Never indexed with a dynamic name index (62 = 1f2f) reuses the name only
      yield new Assertion(
         description: 'Never indexed, name index 62 (1f2f) → [z, hidden]',
      )
         ->expect($HPACK->decode("\x1f\x2f\x06hidden", PHP_INT_MAX))
         ->to->be([['z', 'hidden']])
         ->assert();
      yield new Assertion(
         description: '...the table is unchanged: 62 z, 63 x, 64 unknown',
      )
         ->expect([
            $HPACK->decode("\xbe\xbf", PHP_INT_MAX),
            $HPACK->decode("\xc0", PHP_INT_MAX)
         ])
         ->to->be([[['z', '3'], ['x', '1']], null])
         ->assert();

      // @ Never indexed still counts against the decoded header-list cap:
      //   name + value + 32 per field, summed over the block, the cap inclusive
      $block = hex2bin('100870617373776f726406736563726574');
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'password: secret (8 + 6 + 32 = 46 octets) over a 45-octet cap → [] + overflow=true',
      )
         ->expect([$HPACK->decode($block, 45), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();
      yield new Assertion(
         description: '...at a 46-octet cap (the cap itself is allowed) → decoded + overflow=false',
      )
         ->expect([$HPACK->decode($block, 46), $HPACK->overflow])
         ->to->be([[['password', 'secret']], false])
         ->assert();

      // # :method GET (indexed, 7 + 3 + 32 = 42) then password: secret (46) = 88
      yield new Assertion(
         description: ':method GET + password: secret (42 + 46 = 88 octets) at an 88-octet cap → decoded',
      )
         ->expect($HPACK->decode("\x82{$block}", 88))
         ->to->be([[':method', 'GET'], ['password', 'secret']])
         ->assert();
      yield new Assertion(
         description: '...at an 87-octet cap → [] + overflow=true (each field fits alone; their sum does not)',
      )
         ->expect([$HPACK->decode("\x82{$block}", 87), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();

      // @ The other literal kinds count too: x: 1 with incremental indexing
      //   (1 + 1 + 32 = 34) then y: 2 without indexing (34) = 68 — each on a
      //   fresh HPACK (x enters the dynamic table)
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'x: 1 with indexing (34) + y: 2 without indexing (34) = 68 octets at a 68-octet cap → decoded',
      )
         ->expect($HPACK->decode("\x40\x01x\x011\x00\x01y\x012", 68))
         ->to->be([['x', '1'], ['y', '2']])
         ->assert();
      $HPACK = new HPACK;
      yield new Assertion(
         description: '...at a 67-octet cap → [] + overflow=true (both literals count)',
      )
         ->expect([$HPACK->decode("\x40\x01x\x011\x00\x01y\x012", 67), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();

      // @ A name fetched from a table and a Huffman-coded value count at their
      //   decoded lengths, not at their wire octets: C.4.1's :authority with
      //   incremental indexing (name index 1) and www.example.com Huffman-coded
      //   in 12 octets (15 decoded) = 10 + 15 + 32 = 57 — each on a fresh HPACK
      //   (the field enters the dynamic table)
      $block = hex2bin('418cf1e3c2e5f23a6ba0ab90f4ff');
      $HPACK = new HPACK;
      yield new Assertion(
         description: ':authority (indexed name) www.example.com (Huffman, 12 wire octets → 15) = 10 + 15 + 32 = 57 octets at a 57-octet cap → decoded',
      )
         ->expect($HPACK->decode($block, 57))
         ->to->be([[':authority', 'www.example.com']])
         ->assert();
      $HPACK = new HPACK;
      yield new Assertion(
         description: '...at a 56-octet cap → [] + overflow=true (the decoded lengths count)',
      )
         ->expect([$HPACK->decode($block, 56), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();

      // # The same field never indexed (118c…): its table name and Huffman
      //   value count the same 57 octets
      $block = hex2bin('118cf1e3c2e5f23a6ba0ab90f4ff');
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Never indexed :authority (indexed name) www.example.com (Huffman, 12 wire octets → 15) = 10 + 15 + 32 = 57 octets at a 57-octet cap → decoded',
      )
         ->expect($HPACK->decode($block, 57))
         ->to->be([[':authority', 'www.example.com']])
         ->assert();
      yield new Assertion(
         description: '...at a 56-octet cap → [] + overflow=true (the decoded lengths count)',
      )
         ->expect([$HPACK->decode($block, 56), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();

      // # A Huffman-coded name counts decoded too: C.4.3's custom-key (8 wire
      //   octets → 10): custom-value (9 → 12), here never indexed (1088…)
      //   = 10 + 12 + 32 = 54
      $block = hex2bin('108825a849e95ba97d7f8925a849e95bb8e8b4bf');
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Never indexed custom-key (Huffman, 8 wire octets → 10): custom-value (Huffman, 9 → 12) = 10 + 12 + 32 = 54 octets at a 54-octet cap → decoded',
      )
         ->expect($HPACK->decode($block, 54))
         ->to->be([['custom-key', 'custom-value']])
         ->assert();
      yield new Assertion(
         description: '...at a 53-octet cap → [] + overflow=true (the decoded lengths count)',
      )
         ->expect([$HPACK->decode($block, 53), $HPACK->overflow])
         ->to->be([[], true])
         ->assert();
   })
);
