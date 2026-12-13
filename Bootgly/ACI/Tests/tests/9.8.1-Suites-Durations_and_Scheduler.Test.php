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


use function array_keys;
use function count;
use function file_put_contents;
use function max;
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
   description: 'Suites Durations & Scheduler: profiling ledger, LPT ordering, median fallback, and disjoint CI sharding',

   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('suites-scheduler');
      $file = "{$directory}/durations.json";

      try {
         // @ 1) Durations record, normalize, rank, format, merge, and atomic write/read
         $Durations = new Durations();
         $Durations->record('Bootgly/A', 1200.456);
         $Durations->record('Bootgly/B/', 5000.0);
         $Durations->record('Bootgly/C/', 5000.0);
         $Durations->record('Bootgly/D/', 250.5);

         $ranked = $Durations->rank(3);
         yield (new Assertion(description: 'Durations::rank() sorts descending by ms and tie-breaks alphabetically'))
            ->expect(array_keys($ranked))
            ->to->be(['Bootgly/B/', 'Bootgly/C/', 'Bootgly/A/'])
            ->assert();

         $formatted = $Durations->format(2);
         yield (new Assertion(description: 'Durations::format() renders top N slowest suites and cumulative time'))
            ->expect(
               str_contains($formatted, 'Slowest 2 of 4 test suites')
               && str_contains($formatted, 'Bootgly/B/')
               && str_contains($formatted, 'Bootgly/C/')
               && str_contains($formatted, 'Bootgly/D/') === false
            )
            ->to->be(true)
            ->assert();

         $Durations->write($file);
         $Reloaded = Durations::read($file);
         yield (new Assertion(description: 'Durations write/read roundtrip preserves all entries'))
            ->expect($Reloaded->entries)
            ->to->be($Durations->entries)
            ->assert();

         // @ Merge replaces matching keys and keeps untouched ones
         $Extra = new Durations(['Bootgly/A/' => 999.0, 'Bootgly/E/' => 300.0]);
         $Reloaded->merge($Extra);
         yield (new Assertion(description: 'Durations::merge() updates matching suites and preserves existing ones'))
            ->expect($Reloaded->find('Bootgly/A/') === 999.0 && $Reloaded->find('Bootgly/E/') === 300.0 && $Reloaded->find('Bootgly/B/') === 5000.0)
            ->to->be(true)
            ->assert();

         // @ Symlink & corrupt refusals
         $link = "{$directory}/link.json";
         @symlink($file, $link);
         $symlinkRefused = false;
         try {
            $Durations->write($link);
         }
         catch (RuntimeException) {
            $symlinkRefused = true;
         }
         yield (new Assertion(description: 'Durations::write() refuses symlink targets'))
            ->expect($symlinkRefused)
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

         // @ 3) LPT planning, median fallback for unknown suites, and disjoint shard completeness
         $suites = [
            'Bootgly/S1/',  // 1: 100ms
            'Bootgly/S2/',  // 2: 12000ms
            'Bootgly/S3/',  // 3: 4000ms
            'Bootgly/S4/',  // 4: unknown -> median of [100, 1000, 2000, 4000, 8000, 10000, 12000] = 4000ms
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
         yield (new Assertion(description: 'LPT full plan schedules heaviest suites first and gives unknown suites median weight'))
            ->expect($fullOrder)
            ->to->be([2, 5, 6, 3, 4, 7, 8, 1])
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
      }
      finally {
         foreach ([$file, "{$directory}/link.json", "{$directory}/bad.json"] as $path) {
            @unlink($path);
         }
         @rmdir($directory);
      }
   })
);
