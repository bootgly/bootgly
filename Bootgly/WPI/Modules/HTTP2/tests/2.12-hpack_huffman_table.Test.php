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
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman\Table;


return new Test(
   description: 'It should decode Huffman over the byte-wide table, copying its emit column once per process and keeping no decoded input',
   test: new Assertions(Case: function (): Generator {
      // ! The h2load `:path` (/baseline2?a=1&b=1, 14 Huffman octets)
      $path = hex2bin('6231a0b41aa28bfc1c01f88e00ff');

      // @ The table's shape: 256 states × 256 octets, one transition each
      $states = [];
      $bounded = true;
      foreach (Table::NEXT as $key => $next) {
         $states[$next] = true;
         $emit = Table::EMIT[$key];
         if ($next < -1 || $next > 255 || strlen($emit) > 2 || ($next === -1 && $emit !== '')) {
            $bounded = false;
         }
      }
      $accepting = array_keys(array_filter(Table::ACCEPT));
      yield new Assertion(
         description: 'NEXT and EMIT hold 65 536 transitions into -1..255 (EOS emits nothing), ACCEPT 256 states, 8 of them accepting',
      )
         ->expect([count(Table::NEXT), count(Table::EMIT), count(Table::ACCEPT), $bounded, count($states), count($accepting)])
         ->to->be([65536, 65536, 256, true, 257, 8])
         ->assert();

      // @ After a decode, the process copy of the emit column is the table's
      //   own: complete, and holding no decoded input
      yield new Assertion(
         description: 'The h2load :path decodes',
      )
         ->expect(Huffman::decode($path))
         ->to->be('/baseline2?a=1&b=1')
         ->assert();
      $copy = new ReflectionProperty(Huffman::class, 'emit')->getValue();
      yield new Assertion(
         description: 'The process copy equals Table::EMIT (65 536 entries)',
      )
         ->expect([count($copy), $copy === Table::EMIT])
         ->to->be([65536, true])
         ->assert();

      // @ The copy is made once: 100 more decodes never allocate the 1 MiB
      //   column again
      memory_reset_peak_usage();
      $base = memory_get_usage();
      $decoded = '';
      for ($round = 0; $round < 100; $round++) {
         $decoded = Huffman::decode($path);
      }
      $peak = memory_get_peak_usage() - $base;
      yield new Assertion(
         description: '100 decodes after the first peak under 256 KiB',
      )
         ->expect([$decoded, $peak < 262144])
         ->to->be(['/baseline2?a=1&b=1', true])
         ->assert();
   })
);
