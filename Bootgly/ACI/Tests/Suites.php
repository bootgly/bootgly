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


use function count;
use function microtime;
use Throwable;

use Bootgly\ABI\Debugging\Data\Throwables\Exceptions;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suites\Durations;
use Bootgly\ACI\Tests\Suites\Retries;


class Suites
{
   // * Config
   /**
    * The Test Suite directories.
    *
    * @var array<string>
    */
   public array $directories;
   /**
    * Iterate every directory (default) or stop at the end of the first suite
    * that failed — the runner's `--fail-fast` contract. The case-level stop
    * (`Tester::fail()`) never fires in a suite that manages its own cases, so
    * the iteration is where such a failure ends a fail-fast run.
    */
   public bool $sweeping = true;

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class);
         }

         return $this->Logger;
      }
   }
   /**
    * What this run runs again — the failed suites (`--retry`) and the failed
    * cases that ask for it (`Test->retry`) — `null` when it runs nothing twice.
    */
   public null|Retries $Retries = null;

   // * Metadata
   // # Status
   public int $failed;
   public int $passed;
   public int $skipped;
   /** Suites that failed and then passed when what had failed ran again, alone — in none of the other counters. */
   public int $flaky {
      get => $this->Retries->recovered ?? 0;
   }
   // # Stats
   public static int $count = 0;
   public int $total;
   // # Time
   public float $started;
   public float $finished;


   /**
    * Suites constructor.
    *
    * @param array<string> $directories The Test Suite directories.
    */
   public function __construct (array $directories)
   {
      // ! The suites refuse file sinks on purpose: keep that out of the host's journal
      File::mute();

      // * Config
      $this->directories = $directories;

      // * Metadata
      // # Status
      $this->failed = 0;
      $this->passed = 0;
      $this->skipped = 0;
      // # Stats
      // self::$count
      $this->total = count($this->directories);
      // # Time
      $this->started = microtime(true);
      // $finished
   }

   /**
    * Iterate registered suites (or a planned subset/order) sequentially.
    *
    * @param int $suite 1-based suite index (`0` = all planned suites).
    * @param int $case 1-based case index (`0` = all cases).
    * @param callable $iterator Invoked per suite as `$iterator(string $dir, int $case, int $suiteIndex)`.
    * @param null|array<int, array{index: int, directory: string, weight: float}> $plan Optional planned order/subset (e.g. from `Scheduler::plan()`).
    * @param null|Durations $Durations Optional duration ledger to record each suite's wall time.
    */
   public function iterate (
      int $suite,
      int $case,
      callable $iterator,
      null|array $plan = null,
      null|Durations $Durations = null
   ): void
   {
      if ($plan === null) {
         $items = [];
         foreach ($this->directories as $offset => $dir) {
            $items[] = [
               'index' => $offset + 1,
               'directory' => $dir,
               'weight' => 1.0,
            ];
         }
      }
      else {
         $items = $plan;
         $outside = count($this->directories) - count($items);
         if ($outside > 0) {
            $this->skipped += $outside;
         }
      }

      $planned = count($items);
      $visited = 0;
      foreach ($items as $item) {
         $visited++;
         $index = $item['index'];
         $dir = $item['directory'];
         self::$count = $index;

         if ($suite > 0 && $suite !== $index) {
            $this->skipped++;
            continue;
         }

         $failed = false;
         $started = microtime(true);
         try {
            /** @var null|true|Suite $Suite */
            $Suite = $iterator($dir, $case, $index);

            // ? A suite whose cases failed returns normally — count the
            //   failure here or the run summary (and the exit code, when no
            //   exit-on-failure fired) would report it as passed
            if ($Suite instanceof Suite && $Suite->failed > 0) {
               $this->failed++;
               $failed = true;
            }
            else {
               $this->passed++;
            }
         }
         catch (Throwable $T) {
            Exceptions::collect($T);
            $this->failed++;
            $failed = true;
         }
         finally {
            if ($Durations !== null) {
               $Durations->record($dir, (microtime(true) - $started) * 1000.0);
            }
         }

         // ? A fail-fast run stops at the end of the first failed suite; the
         //   suites it never reached count as skipped, so the summary and the
         //   results document keep adding up to the registered total
         if ($failed && $this->sweeping === false) {
            $this->skipped += $planned - $visited;

            break;
         }
      }
   }

   /**
    * Summarize Test Suites.
    *
    * @return void
    */
   public function summarize (): void
   {
      // # Result
      $failed = '@:error:' . $this->failed . ' failed @;';
      $skipped = '@:notice:' . $this->skipped . ' skipped @;';
      $passed = '@:success:' . $this->passed . ' passed @;';
      // ? Named only when there is one
      $flaky = $this->flaky > 0 ? ', @:notice:' . $this->flaky . ' flaky @;' : '';
      // # Stats
      $cases = '@:info:' . Assertions::$count . ' @;';
      $total = '@:info:' . $this->total . ' @;';
      // # Time
      $started = $this->started;
      $finished = $this->finished = microtime(true);

      // @ Feed stats for AI agent output
      Results::$suitesTotal = $this->total;
      Results::$suitesFailed = $this->failed;
      Results::$suitesSkipped = $this->skipped;
      Results::$suitesPassed = $this->passed;
      Results::$assertions = Assertions::$count;
      Results::$durationMs = ($finished - $started) * 1000;

      if (Results::$enabled) {
         return;
      }

      // duration
      $duration = Benchmark::format($started, $finished);
      $duration = "@#Magenta:" . $duration . "s @;";

      $ran = '@#Black:' . 'Ran all test suites. @;';

      // TODO temp
      $this->Logger->log(debug: <<<TESTS

      @#white:============================================================ @;
      @#white:Test Suites: @; {$failed}, {$skipped}, {$passed}{$flaky}
      @#white:# of Test Suites: @; {$total}
      @#white:# of Test Cases: @; {$cases}
      @#white:Total Duration: @; {$duration}
      {$ran}
      @#white:============================================================ @;
      \n
      TESTS);
   }
}
