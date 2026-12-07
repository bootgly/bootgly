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
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;


return new Test(
   description: 'It should decode Huffman exactly like a bit-by-bit RFC 7541 Appendix B reference over every 1- and 2-octet input and every (trie node, octet) transition',
   test: new Assertions(Case: function (): Generator {
      // ! Reference code (RFC 7541 Appendix B), transcribed here on its own —
      //   never read from Huffman::CODES/LENGTHS: [bit length, code] per
      //   symbol 0..255, EOS last (256)
      $table = [
         [13, 0x1ff8], [23, 0x7fffd8], [28, 0xfffffe2], [28, 0xfffffe3], [28, 0xfffffe4], [28, 0xfffffe5], [28, 0xfffffe6], [28, 0xfffffe7],
         [28, 0xfffffe8], [24, 0xffffea], [30, 0x3ffffffc], [28, 0xfffffe9], [28, 0xfffffea], [30, 0x3ffffffd], [28, 0xfffffeb], [28, 0xfffffec],
         [28, 0xfffffed], [28, 0xfffffee], [28, 0xfffffef], [28, 0xffffff0], [28, 0xffffff1], [28, 0xffffff2], [30, 0x3ffffffe], [28, 0xffffff3],
         [28, 0xffffff4], [28, 0xffffff5], [28, 0xffffff6], [28, 0xffffff7], [28, 0xffffff8], [28, 0xffffff9], [28, 0xffffffa], [28, 0xffffffb],
         [6, 0x14], [10, 0x3f8], [10, 0x3f9], [12, 0xffa], [13, 0x1ff9], [6, 0x15], [8, 0xf8], [11, 0x7fa],
         [10, 0x3fa], [10, 0x3fb], [8, 0xf9], [11, 0x7fb], [8, 0xfa], [6, 0x16], [6, 0x17], [6, 0x18],
         [5, 0x0], [5, 0x1], [5, 0x2], [6, 0x19], [6, 0x1a], [6, 0x1b], [6, 0x1c], [6, 0x1d],
         [6, 0x1e], [6, 0x1f], [7, 0x5c], [8, 0xfb], [15, 0x7ffc], [6, 0x20], [12, 0xffb], [10, 0x3fc],
         [13, 0x1ffa], [6, 0x21], [7, 0x5d], [7, 0x5e], [7, 0x5f], [7, 0x60], [7, 0x61], [7, 0x62],
         [7, 0x63], [7, 0x64], [7, 0x65], [7, 0x66], [7, 0x67], [7, 0x68], [7, 0x69], [7, 0x6a],
         [7, 0x6b], [7, 0x6c], [7, 0x6d], [7, 0x6e], [7, 0x6f], [7, 0x70], [7, 0x71], [7, 0x72],
         [8, 0xfc], [7, 0x73], [8, 0xfd], [13, 0x1ffb], [19, 0x7fff0], [13, 0x1ffc], [14, 0x3ffc], [6, 0x22],
         [15, 0x7ffd], [5, 0x3], [6, 0x23], [5, 0x4], [6, 0x24], [5, 0x5], [6, 0x25], [6, 0x26],
         [6, 0x27], [5, 0x6], [7, 0x74], [7, 0x75], [6, 0x28], [6, 0x29], [6, 0x2a], [5, 0x7],
         [6, 0x2b], [7, 0x76], [6, 0x2c], [5, 0x8], [5, 0x9], [6, 0x2d], [7, 0x77], [7, 0x78],
         [7, 0x79], [7, 0x7a], [7, 0x7b], [15, 0x7ffe], [11, 0x7fc], [14, 0x3ffd], [13, 0x1ffd], [28, 0xffffffc],
         [20, 0xfffe6], [22, 0x3fffd2], [20, 0xfffe7], [20, 0xfffe8], [22, 0x3fffd3], [22, 0x3fffd4], [22, 0x3fffd5], [23, 0x7fffd9],
         [22, 0x3fffd6], [23, 0x7fffda], [23, 0x7fffdb], [23, 0x7fffdc], [23, 0x7fffdd], [23, 0x7fffde], [24, 0xffffeb], [23, 0x7fffdf],
         [24, 0xffffec], [24, 0xffffed], [22, 0x3fffd7], [23, 0x7fffe0], [24, 0xffffee], [23, 0x7fffe1], [23, 0x7fffe2], [23, 0x7fffe3],
         [23, 0x7fffe4], [21, 0x1fffdc], [22, 0x3fffd8], [23, 0x7fffe5], [22, 0x3fffd9], [23, 0x7fffe6], [23, 0x7fffe7], [24, 0xffffef],
         [22, 0x3fffda], [21, 0x1fffdd], [20, 0xfffe9], [22, 0x3fffdb], [22, 0x3fffdc], [23, 0x7fffe8], [23, 0x7fffe9], [21, 0x1fffde],
         [23, 0x7fffea], [22, 0x3fffdd], [22, 0x3fffde], [24, 0xfffff0], [21, 0x1fffdf], [22, 0x3fffdf], [23, 0x7fffeb], [23, 0x7fffec],
         [21, 0x1fffe0], [21, 0x1fffe1], [22, 0x3fffe0], [21, 0x1fffe2], [23, 0x7fffed], [22, 0x3fffe1], [23, 0x7fffee], [23, 0x7fffef],
         [20, 0xfffea], [22, 0x3fffe2], [22, 0x3fffe3], [22, 0x3fffe4], [23, 0x7ffff0], [22, 0x3fffe5], [22, 0x3fffe6], [23, 0x7ffff1],
         [26, 0x3ffffe0], [26, 0x3ffffe1], [20, 0xfffeb], [19, 0x7fff1], [22, 0x3fffe7], [23, 0x7ffff2], [22, 0x3fffe8], [25, 0x1ffffec],
         [26, 0x3ffffe2], [26, 0x3ffffe3], [26, 0x3ffffe4], [27, 0x7ffffde], [27, 0x7ffffdf], [26, 0x3ffffe5], [24, 0xfffff1], [25, 0x1ffffed],
         [19, 0x7fff2], [21, 0x1fffe3], [26, 0x3ffffe6], [27, 0x7ffffe0], [27, 0x7ffffe1], [26, 0x3ffffe7], [27, 0x7ffffe2], [24, 0xfffff2],
         [21, 0x1fffe4], [21, 0x1fffe5], [26, 0x3ffffe8], [26, 0x3ffffe9], [28, 0xffffffd], [27, 0x7ffffe3], [27, 0x7ffffe4], [27, 0x7ffffe5],
         [20, 0xfffec], [24, 0xfffff3], [20, 0xfffed], [21, 0x1fffe6], [22, 0x3fffe9], [21, 0x1fffe7], [21, 0x1fffe8], [23, 0x7ffff3],
         [22, 0x3fffea], [22, 0x3fffeb], [25, 0x1ffffee], [25, 0x1ffffef], [24, 0xfffff4], [24, 0xfffff5], [26, 0x3ffffea], [23, 0x7ffff4],
         [26, 0x3ffffeb], [27, 0x7ffffe6], [26, 0x3ffffec], [26, 0x3ffffed], [27, 0x7ffffe7], [27, 0x7ffffe8], [27, 0x7ffffe9], [27, 0x7ffffea],
         [27, 0x7ffffeb], [28, 0xffffffe], [27, 0x7ffffec], [27, 0x7ffffed], [27, 0x7ffffee], [27, 0x7ffffef], [27, 0x7fffff0], [26, 0x3ffffee],
         [30, 0x3fffffff]

      ];
      // ! Code map: a leading 1 bit above the code keeps lengths apart
      $codes = [];
      $kraft = 0;
      foreach ($table as $symbol => [$bits, $code]) {
         $codes[(1 << $bits) | $code] = $symbol;
         $kraft += 1 << (30 - $bits);
      }
      // ! Trie nodes: every proper prefix of a code, keyed the same way
      //   (1 is the root) → its depth in bits
      $nodes = [];
      foreach ($table as [$bits, $code]) {
         for ($depth = 0; $depth < $bits; $depth++) {
            $nodes[(1 << $depth) | ($code >> ($bits - $depth))] = $depth;
         }
      }

      // ! Reference decoder: one bit at a time, a symbol on each exact code
      //   match; EOS in the data, padding over 7 bits or a zero padding bit
      //   reject the input (RFC 7541 §5.2). `$fed` collects, per octet, the
      //   trie node it is fed from: the bits pending since the last symbol,
      //   keyed like `$nodes`
      $decode = static function (string $input, array &$fed = []) use ($codes): null|string {
         $output = '';
         $code = 0;
         $bits = 0;

         // @@
         $size = strlen($input);
         for ($offset = 0; $offset < $size; $offset++) {
            $fed[] = (1 << $bits) | $code;
            $byte = ord($input[$offset]);

            for ($bit = 7; $bit >= 0; $bit--) {
               $code = ($code << 1) | (($byte >> $bit) & 1);
               $bits++;

               $symbol = $codes[(1 << $bits) | $code] ?? null;
               if ($symbol === null) {
                  continue;
               }
               // ? EOS inside the data
               if ($symbol === 256) {
                  return null;
               }
               $output .= chr($symbol);
               $code = 0;
               $bits = 0;
            }
         }

         // ? Padding: at most 7 bits, all ones (an EOS prefix)
         if ($bits > 7 || $code !== (1 << $bits) - 1) {
            return null;
         }

         // :
         return $output;
      };

      // ! Reference encoder: codes MSB first, the last octet padded with ones
      $encode = static function (string $input) use ($table): string {
         $output = '';
         $buffer = 0;
         $bits = 0;

         // @@
         $size = strlen($input);
         for ($offset = 0; $offset < $size; $offset++) {
            [$length, $code] = $table[ord($input[$offset])];
            $buffer = ($buffer << $length) | $code;
            $bits += $length;

            while ($bits >= 8) {
               $bits -= 8;
               $output .= chr(($buffer >> $bits) & 0xff);
            }
            $buffer &= (1 << $bits) - 1;
         }
         if ($bits > 0) {
            $output .= chr((($buffer << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xff);
         }

         // :
         return $output;
      };

      // @ The transcribed table is a complete prefix code of 257 distinct codes
      yield new Assertion(
         description: 'Reference table: 257 distinct codes, Kraft sum exactly 1, 256 trie nodes',
      )
         ->expect([count($table), count($codes), $kraft, count($nodes)])
         ->to->be([257, 257, 1 << 30, 256])
         ->assert();

      // @ The reference itself decodes the RFC 7541 C.4.1 vector
      yield new Assertion(
         description: 'Reference decoder: f1e3c2e5f23a6ba0ab90f4ff → www.example.com',
      )
         ->expect($decode(hex2bin('f1e3c2e5f23a6ba0ab90f4ff')))
         ->to->be('www.example.com')
         ->assert();

      // @@ Every 1-octet and 2-octet input: same string or same rejection
      $accepted = [0, 0];
      $rejected = [0, 0];
      $mismatches = [];
      for ($value = 0; $value < 65792; $value++) {
         // ! 0..255 → one octet; 256.. → two octets
         $width = $value < 256 ? 0 : 1;
         $input = $width === 0
            ? chr($value)
            : pack('n', $value - 256);

         $expected = $decode($input);
         if ($expected === null) {
            $rejected[$width]++;
         }
         else {
            $accepted[$width]++;
         }

         $decoded = Huffman::decode($input);
         if ($decoded !== $expected && count($mismatches) < 8) {
            $hex = bin2hex($input);
            $got = json_encode($decoded);
            $want = json_encode($expected);
            $mismatches[] = "{$hex}: {$got} ≠ {$want}";
         }
      }

      yield new Assertion(
         description: 'Huffman::decode() equals the reference on all 256 + 65 536 inputs',
      )
         ->expect($mismatches)
         ->to->be([])
         ->assert();

      // @ Non-vacuous: both outcomes are exercised, in the reference's exact counts
      yield new Assertion(
         description: '1-octet inputs: 74 accepted, 182 rejected',
      )
         ->expect([$accepted[0], $rejected[0]])
         ->to->be([74, 182])
         ->assert();
      yield new Assertion(
         description: '2-octet inputs: 14 717 accepted, 50 819 rejected',
      )
         ->expect([$accepted[1], $rejected[1]])
         ->to->be([14717, 50819])
         ->assert();

      // @@ Every transition (trie node, octet): 256 nodes × 256 octets. A
      //   head reaches each node at an octet boundary — k '0' symbols
      //   (00000) then the node's own bits, 5k + depth a multiple of 8 — and
      //   each octet is fed from there in three inputs. Alone: the input
      //   ends on that transition, its outcome the EOS rejection or the
      //   acceptance of the node left pending. Then 0xff (8 more one bits).
      //   Then a completion of the code left pending: zero bits up to the
      //   next code (never EOS), then one bits to the octet boundary — so
      //   every transition that does not cross EOS is crossed by an accepted
      //   input. An octet that crosses EOS (255 transitions) is walked on as
      //   if EOS were a symbol, and the bits it leaves are completed the same
      //   way: EOS is that input's only fault
      $reached = [];
      $ended = [];
      $left = [];
      // ! [accepted, rejected] per input: 0 the octet alone, 1 + 0xff,
      //   2 + completion, 3 the octet crossing EOS + completion
      $accepted = [0, 0, 0, 0];
      $rejected = [0, 0, 0, 0];
      $mismatches = [];
      foreach ($nodes as $node => $depth) {
         // ! Head: the node's bits under 5k zero bits, MSB first
         $width = $depth;
         while ($width % 8 !== 0) {
            $width += 5;
         }
         $prefix = $node ^ (1 << $depth);
         $head = '';
         for ($shift = $width - 8; $shift >= 0; $shift -= 8) {
            $head .= chr(($prefix >> $shift) & 0xff);
         }
         $at = strlen($head);

         for ($octet = 0; $octet < 256; $octet++) {
            $char = chr($octet);

            // # The octet alone: the input ends on this transition
            $input = "{$head}{$char}";
            $fed = [];
            $expected = $decode($input, $fed);
            $ended[($fed[$at] << 8) | $octet] = true;
            if ($expected === null) {
               $rejected[0]++;
            }
            else {
               $accepted[0]++;
            }
            $decoded = Huffman::decode($input);
            if ($decoded !== $expected && count($mismatches) < 8) {
               $hex = bin2hex($input);
               $got = json_encode($decoded);
               $want = json_encode($expected);
               $mismatches[] = "{$hex}: {$got} ≠ {$want}";
            }

            // # The octet, then 0xff
            $input = "{$head}{$char}\xff";
            $fed = [];
            $expected = $decode($input, $fed);
            foreach ($fed as $position => $from) {
               $reached[($from << 8) | ord($input[$position])] = true;
            }
            if ($expected === null) {
               $rejected[1]++;
            }
            else {
               $accepted[1]++;
            }
            $decoded = Huffman::decode($input);
            if ($decoded !== $expected && count($mismatches) < 8) {
               $hex = bin2hex($input);
               $got = json_encode($decoded);
               $want = json_encode($expected);
               $mismatches[] = "{$hex}: {$got} ≠ {$want}";
            }

            // # The octet, then a completion of the code it left pending: the
            //   node 0xff was fed from — none when the octet crossed EOS, so
            //   its bits are walked again from the node, EOS taken as a symbol
            $from = $fed[$at + 1] ?? null;
            $crossed = $from === null;
            if ($crossed) {
               $from = $node;
               for ($bit = 7; $bit >= 0; $bit--) {
                  $from = ($from << 1) | (($octet >> $bit) & 1);
                  if (isset($codes[$from])) {
                     $from = 1;
                  }
               }
            }
            else {
               $left[$from] = true;
            }
            $zeros = 0;
            while (isset($codes[$from]) === false) {
               $from <<= 1;
               $zeros++;
            }
            $ones = (8 - $zeros % 8) % 8;
            $padding = (1 << $ones) - 1;
            $completion = '';
            for ($shift = $zeros + $ones - 8; $shift >= 0; $shift -= 8) {
               $completion .= chr(($padding >> $shift) & 0xff);
            }

            $input = "{$head}{$char}{$completion}";
            $expected = $decode($input);
            $kind = $crossed ? 3 : 2;
            if ($expected === null) {
               $rejected[$kind]++;
            }
            else {
               $accepted[$kind]++;
            }
            $decoded = Huffman::decode($input);
            if ($decoded !== $expected && count($mismatches) < 8) {
               $hex = bin2hex($input);
               $got = json_encode($decoded);
               $want = json_encode($expected);
               $mismatches[] = "{$hex}: {$got} ≠ {$want}";
            }
         }
      }

      yield new Assertion(
         description: 'The reference walk feeds every (node, octet) pair: 256 × 256 = 65 536 transitions',
      )
         ->expect(count($reached))
         ->to->be(65536)
         ->assert();
      yield new Assertion(
         description: 'The octet alone ends an input on all 65 536 transitions, with each of the 256 trie nodes left pending at the end of some input',
      )
         ->expect([count($ended), count($left)])
         ->to->be([65536, 256])
         ->assert();
      yield new Assertion(
         description: 'Huffman::decode() equals the reference on the 3 inputs of every transition (3 × 65 536)',
      )
         ->expect($mismatches)
         ->to->be([])
         ->assert();

      // @ Non-vacuous: the reference's exact counts
      yield new Assertion(
         description: 'Octet alone: 31 118 accepted, 34 418 rejected',
      )
         ->expect([$accepted[0], $rejected[0]])
         ->to->be([31118, 34418])
         ->assert();
      yield new Assertion(
         description: 'Octet + ff: 34 141 accepted, 31 395 rejected',
      )
         ->expect([$accepted[1], $rejected[1]])
         ->to->be([34141, 31395])
         ->assert();
      yield new Assertion(
         description: 'Octet + completion: all 65 281 accepted',
      )
         ->expect([$accepted[2], $rejected[2]])
         ->to->be([65281, 0])
         ->assert();
      yield new Assertion(
         description: 'Octet crossing EOS + completion of the bits left after it: all 255 rejected',
      )
         ->expect([$accepted[3], $rejected[3]])
         ->to->be([0, 255])
         ->assert();

      // @@ Round-trip: every octet 0..255 alone, through the reference encoder
      $failures = [];
      for ($octet = 0; $octet < 256; $octet++) {
         $symbol = chr($octet);
         $decoded = Huffman::decode($encode($symbol));
         if ($decoded !== $symbol) {
            $failures[] = $octet;
         }
      }
      yield new Assertion(
         description: 'Every octet 0..255 round-trips alone (codes of 5..30 bits)',
      )
         ->expect($failures)
         ->to->be([])
         ->assert();

      // @ Round-trip: long strings (every code length, every bit alignment)
      $all = '';
      for ($octet = 0; $octet < 256; $octet++) {
         $all .= chr($octet);
      }
      $mixed = '';
      for ($round = 0; $round < 128; $round++) {
         $mixed .= md5("hpack-{$round}", true);
      }
      $strings = [
         'all 256 octets in order' => $all,
         'all 256 octets reversed, 4 times' => str_repeat(strrev($all), 4),
         '2 048 hashed octets' => $mixed,
         'a header value' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
         'a cookie' => 'session=Zm9vYmFy; theme=dark; _ga=GA1.2.1234567890.1700000000; path=/; HttpOnly',
         'control and high octets' => "\x00\x01\x0a\x0d\x16\x7f\x80\xfe\xff\xc3\xa9"
      ];
      foreach ($strings as $label => $string) {
         $encoded = $encode($string);
         $length = strlen($string);
         yield new Assertion(
            description: "Round-trip of {$label} ({$length} octets)",
         )
            ->expect([Huffman::decode($encoded), $decode($encoded)])
            ->to->be([$string, $string])
            ->assert();
      }
   })
);
