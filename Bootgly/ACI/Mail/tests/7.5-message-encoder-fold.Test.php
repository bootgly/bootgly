<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Mail;


use function array_map;
use function assert;
use function count;
use function explode;
use function implode;
use function ltrim;
use function max;
use function mt_rand;
use function mt_srand;
use function preg_replace;
use function range;
use function str_pad;
use function str_repeat;
use function strlen;
use function strpos;
use function trim;

use Bootgly\ACI\Mail\Message\Encoder;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Mail Message\Encoder::fold(): folds past long first tokens under 998 bytes with zero blank continuation lines',
   test: function () {
      $Encoder = new Encoder;
      $unfold = static fn (string $folded): string => (string) preg_replace("/\r\n([ \t])/", '$1', $folded);

      // # 1. References header with 12 89-byte Message-IDs (> 1000 bytes, first token > 78 bytes)
      $ids = array_map(
         static fn (int $i): string => '<' . str_pad("id{$i}", 71, 'x') . '@mail.example.com>',
         range(1, 12)
      );
      $references = 'References: ' . implode(' ', $ids);
      $folded = $Encoder->fold($references);
      $lines = explode("\r\n", $folded);
      $maxLength = max(array_map(strlen(...), $lines));

      yield assert(
         assertion: count($lines) === 13
            && $maxLength <= 91
            && $maxLength <= 998
            && $unfold($folded) === $references,
         description: "References folds to 13 lines <= 91 bytes losslessly (got " . count($lines) . " lines, max {$maxLength} bytes)"
      );

      // # 2. C-MAIL-6: long whitespace run between tokens never produces a whitespace-only continuation line
      $wideGap = 'Subject: ' . str_repeat('a', 40) . str_repeat(' ', 120) . 'end';
      $foldedGap = $Encoder->fold($wideGap);
      $gapLines = explode("\r\n", $foldedGap);
      $wsOnlyGap = 0;
      foreach ($gapLines as $line) {
         if (trim($line, " \t") === '') {
            $wsOnlyGap++;
         }
      }

      yield assert(
         assertion: $wsOnlyGap === 0 && $unfold($foldedGap) === $wideGap,
         description: "Long whitespace run emits zero blank continuation lines and unfolds losslessly (wsOnly={$wsOnlyGap})"
      );

      // # 3. Trailing spaces past LINE_LIMIT never emit a trailing whitespace-only continuation line
      $trailing = 'Subject: ' . str_repeat('b', 85) . str_repeat(' ', 30);
      $foldedTrailing = $Encoder->fold($trailing);
      $trailingLines = explode("\r\n", $foldedTrailing);
      $wsOnlyTrailing = 0;
      foreach ($trailingLines as $line) {
         if (trim($line, " \t") === '') {
            $wsOnlyTrailing++;
         }
      }

      yield assert(
         assertion: $wsOnlyTrailing === 0 && $unfold($foldedTrailing) === $trailing,
         description: "Trailing whitespace emits zero blank continuation lines (wsOnly={$wsOnlyTrailing})"
      );

      // # 4. Single indivisible 1200-byte token followed by another token folds at the space
      $indivisible = 'X-Long: ' . str_repeat('z', 1200) . ' tail';
      $foldedIndivisible = $Encoder->fold($indivisible);
      $indivisibleLines = explode("\r\n", $foldedIndivisible);

      yield assert(
         assertion: count($indivisibleLines) === 3
            && $indivisibleLines[0] === 'X-Long:'
            && $indivisibleLines[1] === ' ' . str_repeat('z', 1200)
            && $indivisibleLines[2] === ' tail'
            && $unfold($foldedIndivisible) === $indivisible,
         description: 'Long indivisible token followed by another token folds cleanly at the space boundary'
      );

      // # 4b. Already-folded continuation starting with tab indentation + long token continues folding cleanly
      $tabCont = "X-Tab:\r\n\t" . str_repeat('q', 85) . ' next';
      $foldedTab = $Encoder->fold($tabCont);
      $tabLines = explode("\r\n", $foldedTab);
      yield assert(
         assertion: count($tabLines) === 3
            && $tabLines[0] === 'X-Tab:'
            && $tabLines[1] === "\t" . str_repeat('q', 85)
            && $tabLines[2] === ' next'
            && $unfold($foldedTab) === $unfold($tabCont),
         description: 'Tab-indented continuation with long token folds cleanly past the token'
      );

      // # 5. Deterministic 500-case fuzz verifying zero loss, zero ws-only lines, zero foldable >998 lines
      mt_srand(20261227);
      $loss = 0;
      $wsOnly = 0;
      $badContinuation = 0;
      $overFoldable = 0;
      for ($case = 0; $case < 500; $case++) {
         $parts = ['X-Fuzz:'];
         $tokens = mt_rand(2, 20);
         for ($t = 0; $t < $tokens; $t++) {
            $spaces = mt_rand(1, 5) === 1 ? mt_rand(5, 100) : mt_rand(1, 3);
            $wordLength = mt_rand(1, 4) === 1 ? mt_rand(75, 140) : mt_rand(1, 20);
            $parts[] = str_repeat(' ', $spaces) . str_repeat('w', $wordLength);
         }
         if (mt_rand(0, 3) === 0) {
            $parts[] = str_repeat(' ', mt_rand(1, 40));
         }
         $header = implode('', $parts);
         $out = $Encoder->fold($header);
         if ($unfold($out) !== $header) {
            $loss++;
         }
         $outLines = explode("\r\n", $out);
         foreach ($outLines as $idx => $line) {
            if ($idx > 0 && ($line === '' || ($line[0] !== ' ' && $line[0] !== "\t"))) {
               $badContinuation++;
            }
            if ($idx > 0 && trim($line, " \t") === '') {
               $wsOnly++;
            }
            if (strlen($line) > 998 && strpos(ltrim($line, " \t"), ' ') !== false) {
               $overFoldable++;
            }
         }
      }

      yield assert(
         assertion: $loss === 0 && $wsOnly === 0 && $badContinuation === 0 && $overFoldable === 0,
         description: "500-case fold fuzz clean (loss={$loss}, wsOnly={$wsOnly}, badCont={$badContinuation}, overFoldable={$overFoldable})"
      );
   }
);
