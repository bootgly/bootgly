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
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;


return new Test(
   description: 'It should accept only Huffman padding of 0..7 EOS-prefix bits and reject EOS in the data (RFC 7541 §5.2)',
   test: new Assertions(Case: function (): Generator {
      // @ Valid padding: every length 0..7, each an all-ones EOS prefix
      $valid = [
         // # 0 bits: '&' is 11111000 (8 bits)
         ["\xf8", '&', 0],
         // # 1 bit: ':' is 1011100 (7 bits)
         ["\xb9", ':', 1],
         // # 2 bits: 'A' is 100001 (6 bits)
         ["\x87", 'A', 2],
         // # 3 bits: '0' is 00000 (5 bits)
         ["\x07", '0', 3],
         // # 4 bits: 'AA' is 12 bits
         ["\x86\x1f", 'AA', 4],
         // # 5 bits: '0A' is 11 bits
         ["\x04\x3f", '0A', 5],
         // # 6 bits: '00' is 10 bits
         ["\x00\x3f", '00', 6],
         // # 7 bits: '00000' is 25 bits
         ["\x00\x00\x00\x7f", '00000', 7]
      ];
      foreach ($valid as [$input, $decoded, $bits]) {
         $hex = bin2hex($input);
         yield new Assertion(
            description: "Huffman {$hex} ({$bits}-bit all-ones padding) → '{$decoded}'",
         )
            ->expect(Huffman::decode($input))
            ->to->be($decoded)
            ->assert();
      }

      // @ Padding strictly longer than 7 bits is a decoding error
      $long = [
         // # 8 ones and no symbol
         ["\xff", 8],
         // # 16 ones and no symbol
         ["\xff\xff", 16],
         // # '&' (8 bits) + 8 ones
         ["\xf8\xff", 8],
         // # 'a' (5 bits) + 11 ones
         ["\x1f\xff", 11],
         // # '00000' (25 bits) + 15 ones
         ["\x00\x00\x00\x7f\xff", 15]
      ];
      foreach ($long as [$input, $bits]) {
         $hex = bin2hex($input);
         yield new Assertion(
            description: "Huffman {$hex} ({$bits}-bit padding) → null",
         )
            ->expect(Huffman::decode($input))
            ->to->be(Type::Null)
            ->assert();
      }

      // @ Padding that is not a prefix of EOS (a zero bit inside it) is a decoding error
      $zeroed = [
         // # '0' + 110
         ["\x06", '110'],
         // # '0' + 011
         ["\x03", '011'],
         // # 'A' + 01
         ["\x85", '01'],
         // # ':' + 0
         ["\xb8", '0'],
         // # '00000' + 1111110
         ["\x00\x00\x00\x7e", '1111110'],
         // # '0A' + 11110
         ["\x04\x3e", '11110']
      ];
      foreach ($zeroed as [$input, $padding]) {
         $hex = bin2hex($input);
         yield new Assertion(
            description: "Huffman {$hex} (padding {$padding}) → null",
         )
            ->expect(Huffman::decode($input))
            ->to->be(Type::Null)
            ->assert();
      }

      // @ EOS (30 ones) inside the data is a decoding error — even when the
      //   bits around it would otherwise be valid symbols and valid padding
      $eos = [
         // # EOS + 2 all-ones padding bits
         ["\xff\xff\xff\xff", 'EOS + 11'],
         // # EOS + '0' + 5 all-ones padding bits
         ["\xff\xff\xff\xfc\x1f", "EOS + '0' + 11111"],
         // # 'a' + EOS + 5 all-ones padding bits
         ["\x1f\xff\xff\xff\xff", "'a' + EOS + 11111"],
         // # '&' + EOS + 2 all-ones padding bits
         ["\xf8\xff\xff\xff\xff", "'&' + EOS + 11"]
      ];
      foreach ($eos as [$input, $layout]) {
         $hex = bin2hex($input);
         yield new Assertion(
            description: "Huffman {$hex} ({$layout}) → null",
         )
            ->expect(Huffman::decode($input))
            ->to->be(Type::Null)
            ->assert();
      }

      // @ The same errors reach HPACK::decode() through a Huffman string literal
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Literal value with 8-bit Huffman padding (H, length 1, 0xff) → decode null',
      )
         ->expect($HPACK->decode("\x00\x01x\x81\xff", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Literal name with EOS inside (H, length 4, ff ff ff ff) → decode null',
      )
         ->expect($HPACK->decode("\x00\x84\xff\xff\xff\xff\x01v", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Literal value with valid 7-bit padding (H, length 4, 00 00 00 7f) → decoded',
      )
         ->expect($HPACK->decode("\x00\x01x\x84\x00\x00\x00\x7f", PHP_INT_MAX))
         ->to->be([['x', '00000']])
         ->assert();
   })
);
