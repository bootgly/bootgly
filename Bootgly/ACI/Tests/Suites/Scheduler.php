<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\Suites;


use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const PHP_OS_FAMILY;
use function array_fill;
use function count;
use function file;
use function function_exists;
use function intdiv;
use function is_array;
use function is_readable;
use function max;
use function preg_match;
use function shell_exec;
use function sort;
use function str_starts_with;
use function trim;
use function usort;
use InvalidArgumentException;


/**
 * Deterministic LPT (Longest Processing Time first) test-suite scheduler and
 * CI shard partitioner.
 *
 * Every planned entry preserves its original 1-based suite index from the
 * registry so targeted output, failure attribution, and cross-shard reporting
 * remain stable regardless of execution order.
 */
final class Scheduler
{
   // * Config
   /**
    * Registered suite directories in registry order (0-based; 1-based index is `$offset + 1`).
    *
    * @var array<int, string>
    */
   public private(set) array $directories;
   /**
    * Optional historical timing profile used to weight suites for LPT ordering.
    */
   public private(set) null|Durations $Durations;


   /**
    * Construct a suite scheduler over registered directories and optional timings.
    *
    * @param array<int, string> $directories
    */
   public function __construct (array $directories, null|Durations $Durations = null)
   {
      // * Config
      $this->directories = $directories;
      $this->Durations = $Durations;
   }

   /**
    * Parse and validate a `--shard=K/N` specification (`1 <= K <= N`).
    *
    * @return array{0: int, 1: int} `[part, total]`
    */
   public static function parse (string $specification): array
   {
      if (preg_match('/\A([1-9][0-9]*)\/([1-9][0-9]*)\z/', trim($specification), $matches) !== 1) {
         throw new InvalidArgumentException(
            "Invalid --shard value '{$specification}': expected K/N with 1 <= K <= N (e.g. --shard=1/4)."
         );
      }

      $part = (int) $matches[1];
      $total = (int) $matches[2];
      if ($part < 1 || $total < 1 || $part > $total) {
         throw new InvalidArgumentException(
            "Invalid --shard value '{$specification}': shard index {$part} must be between 1 and {$total}."
         );
      }

      return [$part, $total];
   }

   /**
    * Detect logical CPU cores available to this host for `--parallel=auto`.
    */
   public static function detect (): int
   {
      // @ Linux: count `processor` lines in /proc/cpuinfo without spawning a shell
      if (is_readable('/proc/cpuinfo')) {
         $lines = @file('/proc/cpuinfo', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
         if (is_array($lines)) {
            $cores = 0;
            foreach ($lines as $line) {
               if (str_starts_with($line, 'processor')) {
                  $cores++;
               }
            }
            if ($cores > 0) {
               return $cores;
            }
         }
      }

      // @ Fallback via portable OS utility when shell_exec is enabled
      if (function_exists('shell_exec')) {
         $command = PHP_OS_FAMILY === 'Darwin'
            ? 'sysctl -n hw.ncpu 2>/dev/null'
            : 'nproc 2>/dev/null';
         $raw = trim((string) @shell_exec($command));
         if (preg_match('/\A[1-9][0-9]*\z/', $raw) === 1) {
            return (int) $raw;
         }
      }

      return 2;
   }

   /**
    * Build the ordered execution plan (all suites or one deterministic shard).
    *
    * When timing data is present, suites are ordered heaviest-first (LPT) and
    * partitioned across shards by greedy minimum-load assignment so each shard
    * balances total runtime and launches its slowest suites first. Every
    * registered suite belongs to exactly one shard across `1..$total`.
    *
    * @return array<int, array{index: int, directory: string, weight: float}>
    */
   public function plan (null|int $part = null, null|int $total = null): array
   {
      if (($part === null) !== ($total === null)) {
         throw new InvalidArgumentException('Shard part and total must both be set or both be null.');
      }

      $weighted = $this->weigh();

      // ?: Full run (no sharding)
      if ($part === null || $total === null) {
         return $weighted;
      }

      if ($total < 1 || $part < 1 || $part > $total) {
         throw new InvalidArgumentException("Invalid shard {$part}/{$total}: expected 1 <= K <= N.");
      }

      // @ Deterministic LPT greedy bin-packing across shards 1..$total
      /** @var array<int, float> $loads */
      $loads = array_fill(1, $total, 0.0);
      /** @var array<int, array<int, array{index: int, directory: string, weight: float}>> $buckets */
      $buckets = array_fill(1, $total, []);

      foreach ($weighted as $item) {
         $best = 1;
         $lowest = $loads[1];
         for ($shard = 2; $shard <= $total; $shard++) {
            if ($loads[$shard] < $lowest) {
               $lowest = $loads[$shard];
               $best = $shard;
            }
         }

         $buckets[$best][] = $item;
         $loads[$best] += $item['weight'];
      }

      return $buckets[$part];
   }

   /**
    * Assign LPT scheduling weights and sort deterministically.
    *
    * @return array<int, array{index: int, directory: string, weight: float}>
    */
   private function weigh (): array
   {
      $known = [];
      $resolved = [];

      foreach ($this->directories as $offset => $directory) {
         $recorded = $this->Durations?->find($directory);
         if ($recorded !== null) {
            $weight = max(1.0, $recorded);
            $known[] = $weight;
            $resolved[$offset] = $weight;
         }
      }

      // ? No timing data available — keep uniform weight and registry order
      if ($known === []) {
         $items = [];
         foreach ($this->directories as $offset => $directory) {
            $items[] = [
               'index' => $offset + 1,
               'directory' => $directory,
               'weight' => 1.0,
            ];
         }

         return $items;
      }

      // ! Unknown suites inherit the median known duration so new suites do not
      //   cluster into one shard as zero-weight entries
      sort($known);
      $middle = intdiv(count($known), 2);
      $fallback = count($known) % 2 === 1
         ? $known[$middle]
         : ($known[$middle - 1] + $known[$middle]) / 2.0;

      $items = [];
      foreach ($this->directories as $offset => $directory) {
         $items[] = [
            'index' => $offset + 1,
            'directory' => $directory,
            'weight' => $resolved[$offset] ?? $fallback,
         ];
      }

      // @ Longest Processing Time first; tie-break by ascending 1-based index
      usort($items, static function (array $left, array $right): int {
         $delta = $right['weight'] <=> $left['weight'];
         if ($delta !== 0) {
            return $delta;
         }

         return $left['index'] <=> $right['index'];
      });

      return $items;
   }
}
