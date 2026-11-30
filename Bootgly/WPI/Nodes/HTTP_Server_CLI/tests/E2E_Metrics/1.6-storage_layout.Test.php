<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * The workers' snapshots live under the storage directory, owner-only: the
 * instance directory `0700` under `observability/` (`0700`), one
 * `worker-<pid>.json` per live worker (`0600`), no temporary file left.
 */
return new Test(
   description: 'Metrics: per-worker snapshots are owner-only files under storage',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      $Census = HTTP_Server_CLI::$Census;
      $directory = $Census?->directory ?? '';
      $root = BOOTGLY_STORAGE_DIR . 'observability';

      yield assert(
         assertion: $directory !== '' && dirname($directory) === $root,
         description: "the snapshot directory sits under {$root} — got {$directory}"
      );
      clearstatcache();
      $mode = static fn (string $path): int => (int) @fileperms($path) & 0777;
      yield assert(
         assertion: is_dir($root) && $mode($root) === 0700 && is_dir($directory) && $mode($directory) === 0700,
         description: sprintf('both directories are 0700 — got %o / %o', $mode($root), $mode($directory))
      );

      $Files = [];
      foreach ((array) @scandir($directory) as $file) {
         if ($file !== '.' && $file !== '..') {
            $Files[] = (string) $file;
         }
      }
      $expected = [];
      foreach ($E2E['Server']->Process->Children->PIDs as $PID) {
         $expected[] = "worker-{$PID}.json";
      }
      sort($expected);
      $workers = array_values(array_filter($Files, static fn (string $file): bool => str_starts_with($file, 'worker-')));
      sort($workers);
      yield assert(
         assertion: $workers === $expected && count($expected) === 2,
         description: 'one snapshot per live worker — got ' . json_encode($Files)
      );
      $private = true;
      foreach ($workers as $file) {
         $private = $private && $mode("{$directory}/{$file}") === 0600;
      }
      yield assert(
         assertion: $private,
         description: 'every snapshot is 0600'
      );
      $temporary = array_filter($Files, static fn (string $file): bool => str_ends_with($file, '.tmp'));
      yield assert(
         assertion: $temporary === [],
         description: 'no temporary file is left behind — got ' . json_encode(array_values($temporary))
      );
   }
);
