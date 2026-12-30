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
   description: 'It should answer a repeated Huffman `:path` literal without indexing from a one-slot memo, and no other field',
   test: new Assertions(Case: function (): Generator {
      // ! A Huffman encoder over the RFC codes (the codec encodes no Huffman),
      //   padded with the EOS prefix
      $Encode = static function (string $plain): string {
         $coded = '';
         $buffer = 0;
         $bits = 0;
         for ($index = 0, $size = strlen($plain); $index < $size; $index++) {
            $symbol = ord($plain[$index]);
            $buffer = ($buffer << Huffman::LENGTHS[$symbol]) | Huffman::CODES[$symbol];
            $bits += Huffman::LENGTHS[$symbol];
            while ($bits >= 8) {
               $bits -= 8;
               $coded .= chr(($buffer >> $bits) & 0xff);
            }
            $buffer &= (1 << $bits) - 1;
         }
         if ($bits > 0) {
            $coded .= chr((($buffer << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xff);
         }

         return $coded;
      };
      // ! A Huffman literal value under one representation octet (static name
      //   index 4 = `:path`, 1 = `:authority`), as nghttp2 sends `:path`
      $Literal = static fn (int $representation, string $coded): string
         => chr($representation) . chr(0x80 | strlen($coded)) . $coded;
      // ! The memo as the codec holds it, and a poisoned value: a block the memo
      //   answers returns the poison, one it does not returns the decoded value
      $Memo = Closure::bind(
         static fn (HPACK $HPACK): array => [$HPACK->coded, $HPACK->plain],
         null,
         HPACK::class
      );
      $Poison = Closure::bind(
         static function (HPACK $HPACK): void {
            $HPACK->plain = 'POISON';
         },
         null,
         HPACK::class
      );
      $path = '/baseline2?a=1&b=1';
      $coded = $Encode($path);
      $block = $Literal(0x04, $coded);

      // @ The encoder reproduces the octets h2load sends for this path
      yield new Assertion(
         description: 'The Huffman octets of /baseline2?a=1&b=1 are the 14 h2load sends',
      )
         ->expect(bin2hex($coded))
         ->to->be('6231a0b41aa28bfc1c01f88e00ff')
         ->assert();

      // @ First sight: decoded and memoized
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'A fresh codec holds an empty memo',
      )
         ->expect($Memo($HPACK))
         ->to->be(['', ''])
         ->assert();
      yield new Assertion(
         description: 'The first `:path` without indexing decodes, and the memo keeps its octets and value',
      )
         ->expect([$HPACK->decode($block, PHP_INT_MAX), $Memo($HPACK)])
         ->to->be([[[':path', $path]], [$coded, $path]])
         ->assert();

      // @ The same octets again: answered from the memo, the offset past them
      $Poison($HPACK);
      yield new Assertion(
         description: 'The same octets again are answered from the memo (the poisoned value), and the field after them still decodes',
      )
         ->expect($HPACK->decode("{$block}\x82", PHP_INT_MAX))
         ->to->be([[':path', 'POISON'], [':method', 'GET']])
         ->assert();

      // @ Other octets: decoded, and they replace the memo
      $other = $Encode('/baseline2?a=2&b=1');
      yield new Assertion(
         description: 'Other `:path` octets decode and replace the memo',
      )
         ->expect([$HPACK->decode($Literal(0x04, $other), PHP_INT_MAX), $Memo($HPACK)])
         ->to->be([[[':path', '/baseline2?a=2&b=1']], [$other, '/baseline2?a=2&b=1']])
         ->assert();

      // @ Octets that begin the memoized ones: decoded, never matched over the
      //   shorter length (8 × `a` fill 5 octets exactly; a `b` only extends them)
      $long = $Encode('aaaaaaaab');
      $short = $Encode('aaaaaaaa');
      $HPACK = new HPACK;
      $HPACK->decode($Literal(0x04, $long), PHP_INT_MAX);
      $Poison($HPACK);
      yield new Assertion(
         description: 'A `:path` whose 5 octets begin the memoized 6 decodes itself and replaces the memo',
      )
         ->expect([
            str_starts_with($long, $short) && strlen($short) === 5,
            $HPACK->decode($Literal(0x04, $short), PHP_INT_MAX),
            $Memo($HPACK)
         ])
         ->to->be([true, [[':path', 'aaaaaaaa']], [$short, 'aaaaaaaa']])
         ->assert();

      // @ Every source of the `:path` name reaches the memo: static index 5, a
      //   raw or Huffman literal name, a dynamic entry (index 62 = 0x0f 0x2f)
      $Value = chr(0x80 | strlen($coded)) . $coded;
      $named = $Encode(':path');
      $Sources = [
         'static index 5 (`:path /index.html`)' => ["\x05{$Value}", [[':path', 'POISON']]],
         'a raw literal name' => ["\x00\x05:path{$Value}", [[':path', 'POISON']]],
         'a Huffman literal name' => [
            "\x00" . chr(0x80 | strlen($named)) . "{$named}{$Value}",
            [[':path', 'POISON']]
         ],
         'a dynamic entry (index 62)' => [
            "\x44\x01/\x0f\x2f{$Value}",
            [[':path', '/'], [':path', 'POISON']]
         ],
      ];
      foreach ($Sources as $label => [$input, $fields]) {
         $HPACK = new HPACK;
         $HPACK->decode($block, PHP_INT_MAX);
         $Poison($HPACK);
         yield new Assertion(
            description: "A `:path` named by {$label} is answered from the memo",
         )
            ->expect([$HPACK->decode($input, PHP_INT_MAX), $Memo($HPACK)])
            ->to->be([$fields, [$coded, 'POISON']])
            ->assert();
      }

      // @ 126 Huffman octets (0xfe, the longest 7-bit length) are memoized
      $widest = $Encode(str_repeat('0', 201));
      $HPACK = new HPACK;
      $first = $HPACK->decode($Literal(0x04, $widest), PHP_INT_MAX);
      $Poison($HPACK);
      yield new Assertion(
         description: 'A `:path` of 126 Huffman octets decodes, is memoized, and its repeat is answered from the memo',
      )
         ->expect([strlen($widest), $first, $HPACK->decode($Literal(0x04, $widest), PHP_INT_MAX)])
         ->to->be([126, [[':path', str_repeat('0', 201)]], [[':path', 'POISON']]])
         ->assert();

      // @ Fields the memo never answers nor keeps: each decoded with the memo
      //   holding the same octets under a poisoned value
      $Fields = [
         'never indexed `:path` (0x14)' => [$Literal(0x14, $coded), [[':path', $path]]],
         'never indexed `:path` with a literal name (0x10)' => [
            "\x10\x05:path" . chr(0x80 | strlen($coded)) . $coded,
            [[':path', $path]]
         ],
         '`:path` with incremental indexing (0x44)' => [$Literal(0x44, $coded), [[':path', $path]]],
         '`:authority` without indexing (0x01)' => [$Literal(0x01, $coded), [[':authority', $path]]],
         'raw `:path` without indexing' => ["\x04\x05/raw1", [[':path', '/raw1']]],
         'raw `:path` with the memoized octets' => ["\x04" . chr(strlen($coded)) . $coded, [[':path', $coded]]],
         'a `:path` of 127 Huffman octets (0x7f, then a zero continuation)' => [
            "\x04\xff\x00" . $Encode(str_repeat('0', 203)),
            [[':path', str_repeat('0', 203)]]
         ],
         'a `:path` of 132 Huffman octets (length past the 7-bit prefix)' => [
            "\x04\xff\x05" . $Encode(str_repeat('a', 210)),
            [[':path', str_repeat('a', 210)]]
         ],
      ];
      foreach ($Fields as $label => [$input, $fields]) {
         $HPACK = new HPACK;
         $HPACK->decode($block, PHP_INT_MAX);
         $Poison($HPACK);
         yield new Assertion(
            description: "{$label} decodes, leaving the memo as it was",
         )
            ->expect([$HPACK->decode($input, PHP_INT_MAX), $Memo($HPACK)])
            ->to->be([$fields, [$coded, 'POISON']])
            ->assert();
      }

      // @ Malformed `:path` literals fail the block and leave the memo as it was
      $Malformed = [
         'a truncated length octet' => "\x04",
         'a truncated payload' => "\x04" . chr(0x80 | 14) . substr($coded, 0, 10),
         'EOS inside the data' => "\x04\x84\xff\xff\xff\xff",
      ];
      foreach ($Malformed as $label => $input) {
         $HPACK = new HPACK;
         $HPACK->decode($block, PHP_INT_MAX);
         yield new Assertion(
            description: "A `:path` with {$label} fails the block, the memo unchanged",
         )
            ->expect([$HPACK->decode($input, PHP_INT_MAX), $Memo($HPACK)])
            ->to->be([null, [$coded, $path]])
            ->assert();
      }

      // @ An empty Huffman `:path` decodes to ''
      $HPACK = new HPACK;
      yield new Assertion(
         description: 'An empty Huffman `:path` (0x80) decodes to an empty value',
      )
         ->expect($HPACK->decode("\x04\x80", PHP_INT_MAX))
         ->to->be([[':path', '']])
         ->assert();

      // @ One memo per codec: a connection never answers from another's
      $First = new HPACK;
      $First->decode($block, PHP_INT_MAX);
      $Poison($First);
      $Second = new HPACK;
      yield new Assertion(
         description: 'Another codec decodes the same octets itself',
      )
         ->expect($Second->decode($block, PHP_INT_MAX))
         ->to->be([[':path', $path]])
         ->assert();
      yield new Assertion(
         description: 'A memo answer never bypasses the header-list cap (5 + 6 + 32 = 43 octets over a 42-octet cap)',
      )
         ->expect([$First->decode($block, 42), $First->overflow])
         ->to->be([[], true])
         ->assert();
      yield new Assertion(
         description: 'The same memo answer fits a 43-octet cap',
      )
         ->expect([$First->decode($block, 43), $First->overflow])
         ->to->be([[[':path', 'POISON']], false])
         ->assert();

      // # PERF-1 (v1.7.0 D33): grpc-timeout is allowlisted in HPACK::MEMOIZABLE
      //   so timed unary gRPC calls stay on Decoder_HTTP2::$memo & $syncHeads,
      //   while never-indexed literals (0x10) still stay uncacheable ($generation === -1).
      $Expand = Closure::bind(
         static function (HPACK $Codec, string $raw, int $max, int &$gen): null|array {
            return HPACK::expand($Codec, $raw, $max, $gen);
         },
         null,
         HPACK::class
      );
      $MemoCodec = new HPACK;
      $name = 'grpc-timeout';
      $val = '30S';
      // 0x00 = literal without indexing (cacheable), 0x10 = never indexed (uncacheable)
      $cacheableBlock = "\x00" . chr(strlen($name)) . $name . chr(strlen($val)) . $val;
      $neverIndexedBlock = "\x10" . chr(strlen($name)) . $name . chr(strlen($val)) . $val;

      $genCacheable = -1;
      $decodedCacheable = $Expand($MemoCodec, $cacheableBlock, 8192, $genCacheable);
      $genNeverIndexed = -1;
      $decodedNeverIndexed = $Expand($MemoCodec, $neverIndexedBlock, 8192, $genNeverIndexed);

      yield new Assertion(
         description: 'PERF-1: grpc-timeout literal-without-indexing is memoizable ($generation >= 0) while never-indexed stays uncacheable ($generation === -1)',
      )
         ->expect([
            $decodedCacheable !== null && ($decodedCacheable[0][0] ?? '') === 'grpc-timeout' && ($decodedCacheable[0][1] ?? '') === '30S',
            $genCacheable >= 0,
            $decodedNeverIndexed !== null && ($decodedNeverIndexed[0][0] ?? '') === 'grpc-timeout' && ($decodedNeverIndexed[0][1] ?? '') === '30S',
            $genNeverIndexed === -1,
         ])
         ->to->be([true, true, true, true])
         ->assert();
   })
);
