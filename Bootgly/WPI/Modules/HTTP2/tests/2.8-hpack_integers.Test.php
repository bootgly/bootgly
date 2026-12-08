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
   description: 'It should decode multi-octet HPACK integers in indices, name indices, string lengths and size updates, up to 5 continuation octets (RFC 7541 §5.1)',
   test: new Assertions(Case: function (): Generator {
      // ! Reference integer encoder (RFC 7541 §5.1 pseudocode)
      $integer = static function (int $value, int $prefix, int $first): string {
         $mask = (1 << $prefix) - 1;

         // ?:
         if ($value < $mask) {
            return chr($first | $value);
         }

         $output = chr($first | $mask);
         $value -= $mask;
         // @@
         while ($value >= 128) {
            $output .= chr(($value % 128) + 128);
            $value = intdiv($value, 128);
         }
         $output .= chr($value);

         // :
         return $output;
      };

      // @ The reference encoder reproduces RFC 7541 C.1 and the octets used below
      yield new Assertion(
         description: 'C.1.1 10 (5-bit) → 0a · C.1.2 1337 (5-bit) → 1f9a0a · C.1.3 42 (8-bit) → 2a',
      )
         ->expect([
            bin2hex($integer(10, 5, 0)),
            bin2hex($integer(1337, 5, 0)),
            bin2hex($integer(42, 8, 0))
         ])
         ->to->be(['0a', '1f9a0a', '2a'])
         ->assert();
      yield new Assertion(
         description: 'Index 127 (7-bit) → ff00 · 255 → ff8001 · 20 000 (7-bit length) → 7fa19b01',
      )
         ->expect([
            bin2hex($integer(127, 7, 0x80)),
            bin2hex($integer(255, 7, 0x80)),
            bin2hex($integer(20000, 7, 0))
         ])
         ->to->be(['ff00', 'ff8001', '7fa19b01'])
         ->assert();

      // ! A dynamic table of 194 entries (h0:v0 oldest … h193:v193 newest):
      //   HPACK indices 62..255, index 62 + k is entry 193 - k
      $fill = '';
      for ($entry = 0; $entry < 194; $entry++) {
         $name = "h{$entry}";
         $value = "v{$entry}";
         $nameLength = chr(strlen($name));
         $valueLength = chr(strlen($value));
         $fill .= "\x40{$nameLength}{$name}{$valueLength}{$value}";
      }
      $HPACK = new HPACK(8192);
      $fields = $HPACK->decode($fill, PHP_INT_MAX);
      yield new Assertion(
         description: '194 literals with incremental indexing fill indices 62..255',
      )
         ->expect([count($fields ?? []), $fields[193] ?? null])
         ->to->be([194, ['h193', 'v193']])
         ->assert();

      // @ Indexed fields (7-bit prefix) across the single/multi-octet boundary
      $indexed = [
         // # Single octet: 61 (the last static entry, beside a full dynamic
         //   table), 62 (newest) and 126 (largest below the 127 mask)
         ["\xbd", 61, ['www-authenticate', '']],
         ["\xbe", 62, ['h193', 'v193']],
         ["\xfe", 126, ['h129', 'v129']],
         // # Two octets: 127 = mask + 0, 128, 254
         ["\xff\x00", 127, ['h128', 'v128']],
         ["\xff\x01", 128, ['h127', 'v127']],
         ["\xff\x7f", 254, ['h1', 'v1']],
         // # Three octets: 255 (oldest)
         ["\xff\x80\x01", 255, ['h0', 'v0']]
      ];
      foreach ($indexed as [$octets, $index, $field]) {
         $hex = bin2hex($octets);
         yield new Assertion(
            description: "Indexed {$hex} (index {$index}) → {$field[0]}: {$field[1]}",
         )
            ->expect($HPACK->decode($octets, PHP_INT_MAX))
            ->to->be([$field])
            ->assert();
      }

      yield new Assertion(
         description: 'Indexed ff8101 (index 256, one past the oldest) → null',
      )
         ->expect($HPACK->decode("\xff\x81\x01", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      yield new Assertion(
         description: 'Mixed widths in one block (fe · ff00 · ff8001 · 82) keep order and offsets',
      )
         ->expect($HPACK->decode("\xfe\xff\x00\xff\x80\x01\x82", PHP_INT_MAX))
         ->to->be([['h129', 'v129'], ['h128', 'v128'], ['h0', 'v0'], [':method', 'GET']])
         ->assert();

      // @ Name indices of literal representations needing 2+ octets
      yield new Assertion(
         description: 'Without indexing, 4-bit name index 15 (0f00) → accept-charset',
      )
         ->expect($HPACK->decode("\x0f\x00\x01a", PHP_INT_MAX))
         ->to->be([['accept-charset', 'a']])
         ->assert();
      yield new Assertion(
         description: 'Without indexing, 4-bit name index 61 (0f2e) → www-authenticate',
      )
         ->expect($HPACK->decode("\x0f\x2e\x01b", PHP_INT_MAX))
         ->to->be([['www-authenticate', 'b']])
         ->assert();

      $octets = $integer(200, 4, 0x00);
      yield new Assertion(
         description: 'Without indexing, 4-bit name index 200 (0fb901, 3 octets) → name h55',
      )
         ->expect([bin2hex($octets), $HPACK->decode("{$octets}\x01c", PHP_INT_MAX)])
         ->to->be(['0fb901', [['h55', 'c']]])
         ->assert();

      $octets = $integer(255, 4, 0x10);
      yield new Assertion(
         description: 'Never indexed, 4-bit name index 255 (1ff001) → name h0',
      )
         ->expect([bin2hex($octets), $HPACK->decode("{$octets}\x01d", PHP_INT_MAX)])
         ->to->be(['1ff001', [['h0', 'd']]])
         ->assert();

      // # Literal with incremental indexing last: it inserts and shifts every index
      yield new Assertion(
         description: 'With indexing, 6-bit name index 63 (7f00) → name h192, inserted',
      )
         ->expect($HPACK->decode("\x7f\x00\x03new", PHP_INT_MAX))
         ->to->be([['h192', 'new']])
         ->assert();
      yield new Assertion(
         description: '...the new entry is index 62 and h0 moved to index 256 (ff8101)',
      )
         ->expect($HPACK->decode("\xbe\xff\x81\x01", PHP_INT_MAX))
         ->to->be([['h192', 'new'], ['h0', 'v0']])
         ->assert();

      // @ String lengths of 127 and more (7-bit prefix with continuation)
      $lengths = [127, 128, 200, 20000];
      foreach ($lengths as $size) {
         $value = str_repeat('a', $size);
         $octets = $integer($size, 7, 0x00);
         $hex = bin2hex($octets);
         $HPACK = new HPACK;
         yield new Assertion(
            description: "Raw value of {$size} octets (length prefix {$hex})",
         )
            ->expect($HPACK->decode("\x00\x01y{$octets}{$value}", PHP_INT_MAX))
            ->to->be([['y', $value]])
            ->assert();
      }

      $name = str_repeat('n', 137);
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Raw name of 137 octets (length prefix 7f0a)',
      )
         ->expect($HPACK->decode("\x00\x7f\x0a{$name}\x01v", PHP_INT_MAX))
         ->to->be([[$name, 'v']])
         ->assert();

      // # Huffman flag + multi-octet length: 135 zero octets = 216 × '0' (00000)
      $coded = str_repeat("\x00", 135);
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'Huffman value of 135 octets (length prefix ff08) → 216 × "0"',
      )
         ->expect($HPACK->decode("\x00\x01y\xff\x08{$coded}", PHP_INT_MAX))
         ->to->be([['y', str_repeat('0', 216)]])
         ->assert();

      // @ Dynamic table size update (5-bit prefix) around the 4096 limit
      $HPACK = new HPACK(4096);
      yield new Assertion(
         description: 'Size update 1337 (3f9a0a: the C.1.2 octets under the 001 pattern) → accepted, no fields',
      )
         ->expect($HPACK->decode("\x3f\x9a\x0a", PHP_INT_MAX))
         ->to->be([])
         ->assert();
      yield new Assertion(
         description: 'Size update 4096 (3fe11f) → accepted, no fields',
      )
         ->expect($HPACK->decode("\x3f\xe1\x1f", PHP_INT_MAX))
         ->to->be([])
         ->assert();
      yield new Assertion(
         description: 'Size update 4097 (3fe21f) → null',
      )
         ->expect($HPACK->decode("\x3f\xe2\x1f", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ Truncated continuations and integers too large for their use are decoding errors
      $errors = [
         ["\x0f", '4-bit name index cut after its prefix'],
         ["\x7f", '6-bit name index cut after its prefix'],
         ["\x7f\x80", '6-bit name index cut mid-continuation'],
         ["\x3f", 'size update cut after its prefix'],
         ["\x00\x7f", 'name length cut after its prefix'],
         ["\x00\x01y\x7f", 'value length cut after its prefix'],
         ["\x00\x01y\xff\x80", 'Huffman value length cut mid-continuation'],
         // # 4 continuation octets: the value outgrows the block / the table limit
         ["\x00\x01y\x7f\xff\xff\xff\xff\x0f", 'value length of 2^32 + 126 (past the block)'],
         ["\x3f\xff\xff\xff\xff\x0f", 'size update of 2^32 + 30 (over the 4096 limit)']
      ];
      foreach ($errors as [$octets, $label]) {
         $hex = bin2hex($octets);
         $HPACK = new HPACK;
         yield new Assertion(
            description: "{$label} ({$hex}) → null",
         )
            ->expect($HPACK->decode($octets, PHP_INT_MAX))
            ->to->be(Type::Null)
            ->assert();
      }

      // @ Octet-length limit: RFC 7541 §5.1 makes an integer over an
      //   implementation limit, in value or in octet length, a decoding
      //   error. The limit is 5 continuation octets. Each row spells one
      //   valid integer with redundant zero continuation octets (80 … 00):
      //   with 5 it decodes; with 6 only the limit rejects it — the index,
      //   the size and the payload all fit
      $overlong = static function (string $first, int $count): string {
         $redundant = str_repeat("\x80", $count - 1);

         // :
         return "{$first}{$redundant}\x00";
      };
      $names = str_repeat('n', 127);
      $values = str_repeat('a', 127);
      // # 127 Huffman octets: 1 015 zero bits (203 × '0') + 1 padding bit
      $coded = str_repeat("\x00", 126);
      $coded = "{$coded}\x01";
      $limits = [
         // # [label, octets before the integer, its first octet, octets after it, fields]
         ['indexed 127 (7-bit prefix)', '', "\xff", '', [['h128', 'v128']]],
         ['with indexing, name index 63 (6-bit prefix)', '', "\x7f", "\x01b", [['h192', 'b']]],
         ['size update 31 (5-bit prefix), then :method GET', '', "\x3f", "\x82", [[':method', 'GET']]],
         ['without indexing, name index 15 (4-bit prefix)', '', "\x0f", "\x01a", [['accept-charset', 'a']]],
         ['never indexed, name index 15 (4-bit prefix)', '', "\x1f", "\x01a", [['accept-charset', 'a']]],
         ['raw name length 127', "\x00", "\x7f", "{$names}\x01v", [[$names, 'v']]],
         ['raw value length 127', "\x00\x01y", "\x7f", $values, [['y', $values]]],
         ['Huffman value length 127', "\x00\x01y", "\xff", $coded, [['y', str_repeat('0', 203)]]]
      ];
      foreach ($limits as [$label, $before, $first, $after, $fields]) {
         foreach ([5, 6] as $count) {
            $octets = $overlong($first, $count);
            $hex = bin2hex($octets);
            // ! A fresh copy of the 194-entry table: indices 62..255 resolve
            $HPACK = new HPACK(8192);
            $HPACK->decode($fill, PHP_INT_MAX);

            $expected = $count === 5 ? $fields : Type::Null;
            $outcome = $count === 5 ? 'decoded' : 'null (RFC 7541 §5.1 octet-length limit)';
            yield new Assertion(
               description: "{$count} continuation octets ({$hex}): {$label} → {$outcome}",
            )
               ->expect($HPACK->decode("{$before}{$octets}{$after}", PHP_INT_MAX))
               ->to->be($expected)
               ->assert();
         }
      }
   })
);
