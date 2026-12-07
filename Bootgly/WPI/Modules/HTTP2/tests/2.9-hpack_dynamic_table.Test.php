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
   description: 'It should size dynamic entries as name + value + 32, evict oldest-first, index newest-first and bound inserts by the last size update (RFC 7541 §2.3.3, §4)',
   test: new Assertions(Case: function (): Generator {
      // ! Literal with incremental indexing, new name (one-octet lengths)
      $literal = static function (string $name, string $value): string {
         $nameLength = chr(strlen($name));
         $valueLength = chr(strlen($value));

         // :
         return "\x40{$nameLength}{$name}{$valueLength}{$value}";
      };
      // ! Entries and their RFC sizes (name + value + 32)
      $entryA = ['a', str_repeat('1', 15)]; // 48
      $entryB = ['b', str_repeat('2', 19)]; // 52
      $entryC = ['c', str_repeat('3', 15)]; // 48
      $entryD = ['d', str_repeat('4', 67)]; // 100
      $entryE = ['e', ''];                  // 33
      $entryF = ['f', str_repeat('6', 68)]; // 101
      $entryG = ['g', str_repeat('7', 15)]; // 48
      $entryH = ['h', str_repeat('8', 19)]; // 52
      $entryI = ['h', str_repeat('9', 15)]; // 48
      // ! Their literal octets
      $a = $literal(...$entryA);
      $b = $literal(...$entryB);
      $c = $literal(...$entryC);
      $d = $literal(...$entryD);
      $e = $literal(...$entryE);
      $f = $literal(...$entryF);
      $g = $literal(...$entryG);
      $h = $literal(...$entryH);

      // @ Two entries that sum exactly to the 100-octet maximum both stay
      $HPACK = new HPACK(100);
      yield new Assertion(
         description: 'Insert a (48) + b (52) into a 100-octet table → decoded in order',
      )
         ->expect($HPACK->decode("{$a}{$b}", PHP_INT_MAX))
         ->to->be([$entryA, $entryB])
         ->assert();
      yield new Assertion(
         description: '...100 = 100 fits: 62 is b (newest), 63 is a, 64 is unknown',
      )
         ->expect([
            $HPACK->decode("\xbe\xbf", PHP_INT_MAX),
            $HPACK->decode("\xc0", PHP_INT_MAX)
         ])
         ->to->be([[$entryB, $entryA], null])
         ->assert();

      // @ A third entry evicts the oldest only, just enough to fit
      yield new Assertion(
         description: 'Insert c (48) → decoded',
      )
         ->expect($HPACK->decode($c, PHP_INT_MAX))
         ->to->be([$entryC])
         ->assert();
      yield new Assertion(
         description: '...a (oldest) evicted, b kept (52 + 48 = 100): 62 c, 63 b, 64 unknown',
      )
         ->expect([
            $HPACK->decode("\xbe\xbf", PHP_INT_MAX),
            $HPACK->decode("\xc0", PHP_INT_MAX)
         ])
         ->to->be([[$entryC, $entryB], null])
         ->assert();

      // @ Size updates: to the exact live size evicts nothing, one octet less evicts the oldest
      yield new Assertion(
         description: 'Size update to 100 (3f45) then 62, 63 → c, b (nothing evicted)',
      )
         ->expect($HPACK->decode("\x3f\x45\xbe\xbf", PHP_INT_MAX))
         ->to->be([$entryC, $entryB])
         ->assert();
      yield new Assertion(
         description: 'Size update to 99 (3f44) then 62 → c (b, the oldest, evicted)',
      )
         ->expect($HPACK->decode("\x3f\x44\xbe", PHP_INT_MAX))
         ->to->be([$entryC])
         ->assert();
      yield new Assertion(
         description: '...63 is unknown after the eviction',
      )
         ->expect($HPACK->decode("\xbf", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ Size update to 0 empties the table; back to 100 in the same block
      yield new Assertion(
         description: 'Size updates 0 then 100 (20 3f45) → accepted, no fields',
      )
         ->expect($HPACK->decode("\x20\x3f\x45", PHP_INT_MAX))
         ->to->be([])
         ->assert();
      yield new Assertion(
         description: '...the table is empty: 62 is unknown',
      )
         ->expect($HPACK->decode("\xbe", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ An entry exactly the maximum fits alone; the next insert evicts it
      yield new Assertion(
         description: 'Insert d (100 = maximum) then 62 → d',
      )
         ->expect($HPACK->decode("{$d}\xbe", PHP_INT_MAX))
         ->to->be([$entryD, $entryD])
         ->assert();
      yield new Assertion(
         description: 'Insert e (33) then 62, 63 → e, then unknown (d evicted)',
      )
         ->expect([
            $HPACK->decode("{$e}\xbe", PHP_INT_MAX),
            $HPACK->decode("\xbf", PHP_INT_MAX)
         ])
         ->to->be([[$entryE, $entryE], null])
         ->assert();

      // @ An entry over the maximum empties the table and resets its size
      yield new Assertion(
         description: 'Insert f (101 > 100) → decoded, table emptied (62 unknown)',
      )
         ->expect([
            $HPACK->decode($f, PHP_INT_MAX),
            $HPACK->decode("\xbe", PHP_INT_MAX)
         ])
         ->to->be([[$entryF], null])
         ->assert();
      yield new Assertion(
         description: 'Insert g (48) + h (52) after the reset → both live (size restarted at 0)',
      )
         ->expect($HPACK->decode("{$g}{$h}\xbe\xbf", PHP_INT_MAX))
         ->to->be([$entryG, $entryH, $entryH, $entryG])
         ->assert();

      // @ Indexed name from the dynamic table (6-bit name index 62)
      yield new Assertion(
         description: 'Literal with indexing, name index 62 (h) → inserted, g (oldest) evicted',
      )
         ->expect($HPACK->decode("\x7e\x0f{$entryI[1]}\xbe\xbf", PHP_INT_MAX))
         ->to->be([$entryI, $entryI, $entryH])
         ->assert();
      yield new Assertion(
         description: '...64 is unknown',
      )
         ->expect($HPACK->decode("\xc0", PHP_INT_MAX))
         ->to->be(Type::Null)
         ->assert();

      // @ After the whole sequence the size is still the sum of live entries (48 + 52)
      yield new Assertion(
         description: 'Size update to 100 keeps both live entries',
      )
         ->expect($HPACK->decode("\x3f\x45\xbe\xbf", PHP_INT_MAX))
         ->to->be([$entryI, $entryH])
         ->assert();
      yield new Assertion(
         description: 'Size update to 99 evicts h:8… (the oldest) and keeps h:9…',
      )
         ->expect([
            $HPACK->decode("\x3f\x44\xbe", PHP_INT_MAX),
            $HPACK->decode("\xbf", PHP_INT_MAX)
         ])
         ->to->be([[$entryI], null])
         ->assert();

      // @ A size update that lowers the maximum bounds the inserts after it
      //   (RFC 7541 §4.3, §4.4): 60, not the original 100
      $HPACK = new HPACK(100);
      yield new Assertion(
         description: 'Size update to 60 (3f1d) then insert a (48) → decoded',
      )
         ->expect($HPACK->decode("\x3f\x1d{$a}", PHP_INT_MAX))
         ->to->be([$entryA])
         ->assert();
      yield new Assertion(
         description: 'Insert c (48): 48 + 48 = 96 > 60 evicts a → 62 is c, 63 unknown',
      )
         ->expect([
            $HPACK->decode("{$c}\xbe", PHP_INT_MAX),
            $HPACK->decode("\xbf", PHP_INT_MAX)
         ])
         ->to->be([[$entryC, $entryC], null])
         ->assert();
      yield new Assertion(
         description: 'Insert d (100 > 60) → decoded, table emptied (62 unknown)',
      )
         ->expect([
            $HPACK->decode($d, PHP_INT_MAX),
            $HPACK->decode("\xbe", PHP_INT_MAX)
         ])
         ->to->be([[$entryD], null])
         ->assert();
   })
);
