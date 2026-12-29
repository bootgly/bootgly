<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\JSON\Tests;


use function assert;
use stdClass;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'JSON\Canonical::encode() sorts object keys by RFC 8785 §3.2.3 UTF-16 code unit order',
   test: function () {
      // # RFC 8785 §3.2.3 canonical sorting vector:
      //   U+1F600 (UTF-16 0xD83D 0xDE00) MUST sort BEFORE U+FB33 (UTF-16 0xFB33)
      $vector = [
         "\u{20ac}" => 'Euro Sign',
         "\r" => 'Carriage Return',
         '1' => 'One',
         "\u{0080}" => 'Control',
         "\u{00f6}" => 'Latin Small Letter O With Diaeresis',
         "\u{1f600}" => 'Emoji: Grinning Face',
         "\u{fb33}" => 'Hebrew Letter Dalet With Dagesh',
      ];
      $expected = '{"\r":"Carriage Return","1":"One",'
         . "\"\u{0080}\":\"Control\","
         . "\"\u{00f6}\":\"Latin Small Letter O With Diaeresis\","
         . "\"\u{20ac}\":\"Euro Sign\","
         . "\"\u{1f600}\":\"Emoji: Grinning Face\","
         . "\"\u{fb33}\":\"Hebrew Letter Dalet With Dagesh\"}";

      yield assert(
         assertion: Canonical::encode($vector) === $expected,
         description: 'RFC 8785 §3.2.3 key sorting places U+1F600 surrogate pair before U+FB33'
      );

      // # All three UTF-16 lead-unit region boundaries:
      //   Region 0 (U+0000..U+D7FF) < Region 1 (U+10000..U+10FFFF) < Region 2 (U+E000..U+FFFF)
      $boundaries = [
         "\u{ffff}" => 5,
         "\u{e000}" => 4,
         "\u{10ffff}" => 3,
         "\u{10000}" => 2,
         "\u{d7ff}" => 1,
      ];
      $expectedBoundaries = "{\"\u{d7ff}\":1,\"\u{10000}\":2,\"\u{10ffff}\":3,\"\u{e000}\":4,\"\u{ffff}\":5}";

      yield assert(
         assertion: Canonical::encode($boundaries) === $expectedBoundaries,
         description: 'Boundary code points order as U+D7FF < U+10000 < U+10FFFF < U+E000 < U+FFFF'
      );

      // # Shared prefix and continuation-byte differences within each region
      $prefixes = [
         "p\u{fb33}" => 6,
         "p\u{1f601}" => 5,
         "p\u{1f600}" => 4,
         "p\u{10400}" => 3,
         "p\u{103ff}" => 2,
         'p' => 1,
         '' => 0,
      ];
      $expectedPrefixes = '{"":0,"p":1,'
         . "\"p\u{103ff}\":2,\"p\u{10400}\":3,\"p\u{1f600}\":4,\"p\u{1f601}\":5,\"p\u{fb33}\":6}";

      yield assert(
         assertion: Canonical::encode($prefixes) === $expectedPrefixes,
         description: 'Shared prefixes, shorter keys and surrogate-pair continuation bytes sort accurately'
      );

      // # Numeric keys and PHP int keys cast to string, sorted lexicographically
      $Numeric = new stdClass;
      $Numeric->{'2'} = 'two';
      $Numeric->{'10'} = 'ten';
      $Numeric->{'0'} = 'zero';
      $Numeric->{'-1'} = 'neg';
      $Numeric->{''} = 'empty';
      $Numeric->{'a'} = 'alpha';

      yield assert(
         assertion: Canonical::encode($Numeric) === '{"":"empty","-1":"neg","0":"zero","10":"ten","2":"two","a":"alpha"}'
            && Canonical::encode([2 => 'two', 10 => 'ten', 1 => 'one']) === '{"1":"one","10":"ten","2":"two"}',
         description: 'Numeric and empty keys on stdClass and associative arrays sort lexicographically as strings'
      );

      // # Recursive sorting inside nested objects and lists
      $nested = [
         'z' => [
            ['b' => 1, 'a' => 2],
            (object) ["\u{fb33}" => 'hi', "\u{1f600}" => 'lo'],
         ],
         'a' => ['y' => true, 'x' => false],
      ];
      yield assert(
         assertion: Canonical::encode($nested)
            === "{\"a\":{\"x\":false,\"y\":true},\"z\":[{\"a\":2,\"b\":1},{\"\u{1f600}\":\"lo\",\"\u{fb33}\":\"hi\"}]}",
         description: 'Keys sort recursively inside nested objects and objects inside lists'
      );
   }
);
