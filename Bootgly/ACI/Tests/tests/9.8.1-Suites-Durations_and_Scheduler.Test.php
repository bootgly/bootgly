<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use const DIRECTORY_SEPARATOR;
use const INF;
use const NAN;
use function array_keys;
use function clearstatcache;
use function count;
use function file_put_contents;
use function fileperms;
use function max;
use function mkdir;
use function rmdir;
use function sort;
use function str_contains;
use function symlink;
use function unlink;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites\Durations;
use Bootgly\ACI\Tests\Suites\Scheduler;


return new Test(
   description: 'Suites Durations, Scheduler & Suites::iterate(): profiling ledger, LPT ordering, median fallback, sharding, and iteration accounting',

   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('suites-scheduler');
      $file = "{$directory}/durations.json";
      $subDir = "{$directory}/existing-dir";
      @mkdir($subDir, 0o700);

      try {
         // @ 1) Durations record, normalize, rank, format, merge, sanitization, and atomic write/read
         $Durations = new Durations();
         $Durations->record('Bootgly/A', 1200.456);
         $Durations->record('Bootgly/B/', 5000.0);
         $Durations->record('Bootgly/C/', 5000.0);
         $Durations->record('Bootgly/D/', 250.5);
         // ! Non-finite, negative, and empty keys are ignored
         $Durations->record('Bootgly/Neg/', -10.0);
         $Durations->record('Bootgly/NaN/', NAN);
         $Durations->record('Bootgly/Inf/', INF);
         $Durations->record('', 100.0);

         $ranked = $Durations->rank(3);
         $rankedAll = $Durations->rank(0);
         yield (new Assertion(description: 'Durations::rank() sorts descending by ms, tie-breaks alphabetically, supports limit 0, and ignores invalid timings'))
            ->expect(
               array_keys($ranked) === ['Bootgly/B/', 'Bootgly/C/', 'Bootgly/A/']
               && array_keys($rankedAll) === ['Bootgly/B/', 'Bootgly/C/', 'Bootgly/A/', 'Bootgly/D/']
               && count($Durations->entries) === 4
            )
            ->to->be(true)
            ->assert();

         $formatted = $Durations->format(2);
         $emptyFormatted = (new Durations())->format(5);
         $zeroFormatted = (new Durations(['Bootgly/Zero/' => 0.0]))->format(5);
         $dirtyFormatted = (new Durations([
            "Bootgly/\x1B[31mRed\x1B[0m/\x1B]52;c;abc\x07/\x1B]0;st-payload\x1B\\/\xC2\x9B31mC1RED\xC2\x9D52;c;c1osc\xC2\x9C/" => 10.0,
         ]))->format(5);

         yield (new Assertion(description: 'Durations::format() renders top N, handles empty/zero durations, and strips 7-bit/C1 ANSI CSI/OSC payloads'))
            ->expect(
               str_contains($formatted, 'Slowest 2 of 4 test suites')
               && str_contains($formatted, 'Bootgly/B/')
               && str_contains($formatted, 'Bootgly/C/')
               && str_contains($formatted, 'Bootgly/D/') === false
               && $emptyFormatted === ''
               && str_contains($zeroFormatted, '0.0%')
               && str_contains($dirtyFormatted, "\x1B") === false
               && str_contains($dirtyFormatted, "\x07") === false
               && str_contains($dirtyFormatted, '[31m') === false
               && str_contains($dirtyFormatted, '[0m') === false
               && str_contains($dirtyFormatted, '52;c;abc') === false
               && str_contains($dirtyFormatted, 'st-payload') === false
               && str_contains($dirtyFormatted, "\xC2\x9B") === false
               && str_contains($dirtyFormatted, "\xC2\x9D") === false
               && str_contains($dirtyFormatted, 'c1osc') === false
            )
            ->to->be(true)
            ->assert();

         $Durations->write($file);
         clearstatcache(true, $file);
         $modeOk = DIRECTORY_SEPARATOR === '\\' || ((fileperms($file) & 0o777) === 0o600);
         $Reloaded = Durations::read($file);
         yield (new Assertion(description: 'Durations write/read roundtrip preserves all entries with 0600 permissions'))
            ->expect($Reloaded->entries === $Durations->entries && $modeOk)
            ->to->be(true)
            ->assert();

         // @ Merge replaces matching keys and keeps untouched ones
         $Extra = new Durations(['Bootgly/A/' => 999.0, 'Bootgly/E/' => 300.0]);
         $Reloaded->merge($Extra);
         yield (new Assertion(description: 'Durations::merge() updates matching suites and preserves existing ones'))
            ->expect($Reloaded->find('Bootgly/A/') === 999.0 && $Reloaded->find('Bootgly/E/') === 300.0 && $Reloaded->find('Bootgly/B/') === 5000.0)
            ->to->be(true)
            ->assert();

         // @ Symlink, directory, & corrupt refusals
         $link = "{$directory}/link.json";
         @symlink($file, $link);
         $symlinkRefused = false;
         try {
            $Durations->write($link);
         }
         catch (RuntimeException) {
            $symlinkRefused = true;
         }
         $dirRefused = false;
         try {
            $Durations->write($subDir);
         }
         catch (RuntimeException) {
            $dirRefused = true;
         }
         yield (new Assertion(description: 'Durations::write() refuses symlink and directory targets'))
            ->expect($symlinkRefused && $dirRefused)
            ->to->be(true)
            ->assert();

         $badFile = "{$directory}/bad.json";
         file_put_contents($badFile, '{"version":1,"durations":{"Bootgly/X/":-5}}');
         $badRefused = false;
         try {
            Durations::read($badFile);
         }
         catch (RuntimeException) {
            $badRefused = true;
         }
         yield (new Assertion(description: 'Durations::read() refuses negative duration entries'))
            ->expect($badRefused)
            ->to->be(true)
            ->assert();

         // @ 2) Scheduler::parse() valid and invalid shard specs
         yield (new Assertion(description: 'Scheduler::parse() parses valid K/N shard specifications'))
            ->expect(Scheduler::parse('2/5'))
            ->to->be([2, 5])
            ->assert();

         $invalidSpecs = ['0/4', '5/4', '1/0', '-1/2', 'abc', '1/', '/2', '1/2/3'];
         $allRejected = true;
         foreach ($invalidSpecs as $spec) {
            try {
               Scheduler::parse($spec);
               $allRejected = false;
            }
            catch (InvalidArgumentException) {
               // expected
            }
         }
         yield (new Assertion(description: 'Scheduler::parse() rejects malformed or out-of-range shard specs'))
            ->expect($allRejected)
            ->to->be(true)
            ->assert();

         yield (new Assertion(description: 'Scheduler::detect() returns a positive CPU core count'))
            ->expect(Scheduler::detect() >= 1)
            ->to->be(true)
            ->assert();

         // @ 3) LPT planning, odd & even median fallback, invalid plan() args, and disjoint sharding
         $suites = [
            'Bootgly/S1/',  // 1: 100ms
            'Bootgly/S2/',  // 2: 12000ms
            'Bootgly/S3/',  // 3: 4000ms
            'Bootgly/S4/',  // 4: unknown -> odd median = 4000ms
            'Bootgly/S5/',  // 5: 10000ms
            'Bootgly/S6/',  // 6: 8000ms
            'Bootgly/S7/',  // 7: 2000ms
            'Bootgly/S8/',  // 8: 1000ms
         ];
         $Timings = new Durations([
            'Bootgly/S1/' => 100.0,
            'Bootgly/S2/' => 12000.0,
            'Bootgly/S3/' => 4000.0,
            'Bootgly/S5/' => 10000.0,
            'Bootgly/S6/' => 8000.0,
            'Bootgly/S7/' => 2000.0,
            'Bootgly/S8/' => 1000.0,
         ]);
         $Scheduler = new Scheduler($suites, $Timings);
         $fullPlan = $Scheduler->plan();

         $fullOrder = [];
         foreach ($fullPlan as $item) {
            $fullOrder[] = $item['index'];
         }
         yield (new Assertion(description: 'LPT full plan schedules heaviest suites first and gives unknown suites odd median weight'))
            ->expect($fullOrder)
            ->to->be([2, 5, 6, 3, 4, 7, 8, 1])
            ->assert();

         // @ Even-count median fallback: known [100, 300, 700, 900] -> median 500
         $EvenScheduler = new Scheduler(
            ['E1/', 'E2/', 'E3/', 'E4/', 'E5/'],
            new Durations(['E1/' => 100.0, 'E2/' => 300.0, 'E3/' => 700.0, 'E4/' => 900.0])
         );
         $evenPlan = $EvenScheduler->plan();
         $evenOrder = [];
         $unknownWeight = null;
         foreach ($evenPlan as $item) {
            $evenOrder[] = $item['index'];
            if ($item['index'] === 5) {
               $unknownWeight = $item['weight'];
            }
         }
         yield (new Assertion(description: 'LPT computes even-count median weight for unknown suites'))
            ->expect($evenOrder === [4, 3, 5, 2, 1] && $unknownWeight === 500.0)
            ->to->be(true)
            ->assert();

         // @ Scheduler::plan() rejects half-null and out-of-range shard arguments
         $planGuardsOk = true;
         foreach ([[1, null], [null, 2], [0, 2], [3, 2], [1, 0]] as [$p, $t]) {
            try {
               $Scheduler->plan($p, $t);
               $planGuardsOk = false;
            }
            catch (InvalidArgumentException) {
               // expected
            }
         }
         yield (new Assertion(description: 'Scheduler::plan() rejects half-null and out-of-range shard parameters'))
            ->expect($planGuardsOk)
            ->to->be(true)
            ->assert();

         // @ Partition into 3 shards: verify disjoint complete union & balanced loads
         $seen = [];
         $shardLoads = [];
         for ($part = 1; $part <= 3; $part++) {
            $shardPlan = $Scheduler->plan($part, 3);
            $load = 0.0;
            foreach ($shardPlan as $item) {
               $seen[] = $item['index'];
               $load += $item['weight'];
            }
            $shardLoads[$part] = $load;
         }
         sort($seen);

         yield (new Assertion(description: 'LPT sharding forms a disjoint complete union of all registered suite indices'))
            ->expect($seen)
            ->to->be([1, 2, 3, 4, 5, 6, 7, 8])
            ->assert();

         // Total weight = 41100 across 3 shards -> optimal makespan ~13700-14100 (vs naive 26000+)
         yield (new Assertion(description: 'LPT greedy bin-packing balances makespan across shards'))
            ->expect(max($shardLoads) <= 15000.0 && count($shardLoads) === 3)
            ->to->be(true)
            ->assert();

         // @ Without durations, sharding still partitions cleanly and preserves registry indices
         $Blind = new Scheduler($suites);
         $blindSeen = [];
         for ($part = 1; $part <= 3; $part++) {
            foreach ($Blind->plan($part, 3) as $item) {
               $blindSeen[] = $item['index'];
            }
         }
         sort($blindSeen);
         yield (new Assertion(description: 'sharding without timing hints distributes all suites cleanly'))
            ->expect($blindSeen)
            ->to->be([1, 2, 3, 4, 5, 6, 7, 8])
            ->assert();

         // @ 4) Suites::iterate() with $plan, $Durations, non-zero-indexed keys, 1-based Suites::$count, and --fail-fast
         $savedCount = Suites::$count;
         try {
            $IterSuites = new Suites(['Bootgly/S1/', 'Bootgly/S2/', 'Bootgly/S3/', 'Bootgly/S4/']);
            $IterDurations = new Durations();
            $observedCounts = [];
            $plannedSubset = [
               2 => ['index' => 4, 'directory' => 'Bootgly/S4/', 'weight' => 20.0],
               5 => ['index' => 2, 'directory' => 'Bootgly/S2/', 'weight' => 10.0],
            ];
            $IterSuites->iterate(
               suite: 0,
               case: 0,
               iterator: static function (string $dir, int $case, int $index) use (&$observedCounts): true {
                  $observedCounts[] = [Suites::$count, $index, $dir];

                  return true;
               },
               plan: $plannedSubset,
               Durations: $IterDurations
            );

            yield (new Assertion(description: 'Suites::iterate() preserves 1-based Suites::$count, accounts out-of-shard skips, and records durations'))
               ->expect(
                  $observedCounts === [[4, 4, 'Bootgly/S4/'], [2, 2, 'Bootgly/S2/']]
                  && $IterSuites->passed === 2
                  && $IterSuites->failed === 0
                  && $IterSuites->skipped === 2
                  && $IterDurations->find('Bootgly/S4/') !== null
                  && $IterDurations->find('Bootgly/S2/') !== null
               )
               ->to->be(true)
               ->assert();

            $FailFastSuites = new Suites(['Bootgly/S1/', 'Bootgly/S2/', 'Bootgly/S3/', 'Bootgly/S4/']);
            $FailFastSuites->sweeping = false;
            $FailFastDurations = new Durations();
            $visited = 0;
            $FailFastSuites->iterate(
               suite: 0,
               case: 0,
               iterator: static function (string $dir, int $case, int $index) use (&$visited): Suite {
                  $visited++;
                  $Failed = new Suite(suiteName: $dir, exitOnFailure: false);
                  $Failed->failed = 1;

                  return $Failed;
               },
               plan: $plannedSubset,
               Durations: $FailFastDurations
            );

            yield (new Assertion(description: 'Suites::iterate() fail-fast counts both out-of-shard and unreached suites even with non-zero-indexed plan keys'))
               ->expect(
                  $visited === 1
                  && $FailFastSuites->failed === 1
                  && $FailFastSuites->passed === 0
                  && $FailFastSuites->skipped === 3
                  && $FailFastDurations->find('Bootgly/S4/') !== null
                  && $FailFastDurations->find('Bootgly/S2/') === null
               )
               ->to->be(true)
               ->assert();
         }
         finally {
            Suites::$count = $savedCount;
         }
      }
      finally {
         foreach ([$file, "{$directory}/link.json", "{$directory}/bad.json"] as $path) {
            @unlink($path);
         }
         @rmdir($subDir);
         @rmdir($directory);
      }
   })
);
