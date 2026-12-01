<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Observability\Metrics\Gauge;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Census;


/**
 * The per-worker snapshots behind the metrics endpoint: a worker writes its
 * own file (owner-only, never creating the directory); a scrape merges its
 * live registry with the other workers' files and the retired totals; the
 * master folds the workers that are gone so counters never go back nor count
 * twice (also when a PID is reused); a stale file of a dead worker keeps only
 * what a fold keeps; planted or malformed entries are dropped; clear/remove
 * empty the directory. The warnings of the writes that fail on purpose land
 * in a log tap, never on the console of the run.
 */
return new Test(
   description: 'Metrics census: write, merge, fold, PID reuse, validation, clear',
   test: function () {
      $directory = sys_get_temp_dir() . '/bootgly-census-' . getmypid() . '-' . bin2hex(random_bytes(4));
      // ! A PID that runs (the parent) and one that does not
      $live = posix_getppid();
      $dead = 4_194_000;
      while ($dead > 1000 && @posix_kill($dead, 0)) {
         $dead--;
      }
      $self = getmypid();
      $File = static fn (int $PID): string => "{$directory}/worker-{$PID}.json";
      $Plant = static function (string $file, array $metrics, int $mtime = 0) {
         file_put_contents($file, json_encode(['timestamp' => 1.0, 'metrics' => $metrics]));
         if ($mtime !== 0) {
            touch($file, $mtime);
         }
      };
      $Series = static fn (float $value, array $labels = []): array => ['labels' => (object) $labels, 'value' => $value];
      $Sum = static function (Snapshot $Snapshot, string $name): float {
         $sum = 0.0;
         foreach ($Snapshot->metrics[$name]['series'] ?? [] as $Series) {
            $sum += (float) ($Series['value'] ?? 0);
         }
         return $sum;
      };
      $Registry = static function (int $requests): Observability {
         $Observability = new Observability(collectors: false);
         $Observability->Metrics
            ->push(new Counter(name: 'requests_total', observe: static fn (): int => $requests))
            ->push(new Gauge(name: 'in_flight', observe: static fn (): int => 1));
         return $Observability;
      };
      $mode = static function (string $path): int {
         clearstatcache();
         return (int) @fileperms($path) & 0777;
      };

      // ! The log statics this case swaps, restored at its end: the warnings
      //   of the writes that fail on purpose go to a tap of its own
      $Tap = Logger::$Tap;
      $segments = Display::$segments;
      $Memory = new Memory;

      $Census = new Census($directory);
      try {
         Display::show(Display::NONE);
         Logger::$Tap = $Memory;

         // @ write(): never creates the directory
         yield assert(
            assertion: $Census->write($Registry(3)->gather()) === false && is_dir($directory) === false
               && $Census->Published === null,
            description: 'write() into a missing directory fails, creates nothing and publishes nothing'
         );
         mkdir($directory, 0700);
         $Written = $Registry(3)->gather();
         yield assert(
            assertion: $Census->write($Written) && $mode($File($self)) === 0600
               && glob("{$directory}/.*.tmp") === [] && $Census->Published === $Written,
            description: 'write() leaves worker-<pid>.json, 0600, no temporary file, and publishes that snapshot'
         );

         // @ A snapshot no reader could take whole is refused; the published
         //   one and its file stay
         $Large = new Observability(collectors: false);
         $Large->Metrics->push(new Counter(name: 'large_total', labels: ['blob' => str_repeat('a', Census::BYTES)]));
         $before = (string) file_get_contents($File($self));
         yield assert(
            assertion: $Census->write($Large->gather()) === false && $Census->Published === $Written
               && (string) file_get_contents($File($self)) === $before,
            description: 'write() refuses a snapshot larger than BYTES; Published and the file keep the last written one'
         );

         // @ A failed write (a read-only directory) keeps the last published
         //   snapshot — what a scrape then exposes
         if (posix_geteuid() !== 0) {
            chmod($directory, 0500);
            $failed = $Census->write($Registry(9)->gather()) === false;
            chmod($directory, 0700);
            yield assert(
               assertion: $failed && $Census->Published === $Written,
               description: 'a write into a read-only directory fails and keeps the last published snapshot'
            );
         }
         // @ Each failed write logged its warning — into the tap
         $reasons = [];
         foreach ($Memory->Records as $Record) {
            if ($Record->channel === Census::class) {
               $reasons[] = $Record->message;
            }
         }
         yield assert(
            assertion: count($reasons) === (posix_geteuid() !== 0 ? 2 : 1)
               && str_contains($reasons[0] ?? '', "in {$directory}: no such directory."),
            description: 'the failed writes log their warnings (into a tap here, off the console of the run) — got ' . json_encode($reasons)
         );

         // @ merge(): own registry live (own file left out), other workers' files
         $Plant($File($live), [
            'requests_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(5)]],
            'in_flight' => ['type' => 'gauge', 'help' => '', 'series' => [$Series(2)]],
         ]);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 9.0 && $Sum($Merged, 'in_flight') === 3.0,
            description: 'merge(): this worker live (4, not its file 3) + a live worker file (5); gauges of live workers add up'
         );

         // @ A dead worker's fresh file still counts whole; a stale one keeps what a fold keeps
         $dying = [
            'requests_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(7)]],
            'in_flight' => ['type' => 'gauge', 'help' => '', 'series' => [$Series(9)]],
            'process_seconds_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(11, ['pid' => (string) $dead])]],
         ];
         $Plant($File($dead), $dying);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 16.0 && $Sum($Merged, 'in_flight') === 12.0
               && $Sum($Merged, 'process_seconds_total') === 11.0,
            description: 'a dead worker file younger than AGE counts whole'
         );
         $Plant($File($dead), $dying, time() - Census::AGE - 5);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 16.0 && $Sum($Merged, 'in_flight') === 3.0
               && isset($Merged->metrics['process_seconds_total']) === false,
            description: 'a dead worker file older than AGE keeps its counters, drops gauges and pid series'
         );
         $Plant($File($live), [
            'requests_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(5)]],
            'in_flight' => ['type' => 'gauge', 'help' => '', 'series' => [$Series(2)]],
         ], time() - Census::AGE - 5);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'in_flight') === 3.0 && $Sum($Merged, 'requests_total') === 16.0,
            description: 'a live worker file older than AGE is kept whole (its worker runs: its gauge stays)'
         );

         // @ fold(): the dead worker's counters move into retired.json, its file goes
         $Plant($File($dead), $dying, time() - 10);
         $folded = $Census->fold([$live, $self]);
         $Retired = json_decode((string) @file_get_contents("{$directory}/" . Census::RETIRED), true);
         yield assert(
            assertion: $folded === 1 && is_file($File($dead)) === false && is_file($File($live))
               && $mode("{$directory}/" . Census::RETIRED) === 0600
               && isset($Retired['folded'][(string) $dead]) && isset($Retired['metrics']['in_flight']) === false
               && isset($Retired['metrics']['process_seconds_total']) === false,
            description: 'fold(): one worker folded, its file removed, live files kept; retired.json 0600 holds counters only'
         );
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 16.0,
            description: 'after the fold the dead worker counts once, from retired.json'
         );
         yield assert(
            assertion: $Census->fold([$live, $self]) === 0,
            description: 'fold() with nothing gone folds nothing'
         );

         // @ A scrape that read the file before the fold removed it: not twice
         $Plant($File($dead), $dying, time() - 10);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 16.0,
            description: 'a folded worker file still on disk (written before the fold) is not counted twice'
         );
         // @ The PID reused by a new worker: a file written after the fold counts live
         $Plant($File($dead), [
            'requests_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(2)]],
         ], time() + 2);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 18.0,
            description: 'a reused PID (file newer than its fold) is a new worker, counted'
         );
         // @ That new worker folds too: retired accumulates
         $Census->fold([$live, $self]);
         $Merged = $Census->merge($Registry(4)->gather());
         yield assert(
            assertion: $Sum($Merged, 'requests_total') === 18.0,
            description: 'folding the reused PID adds to the retired totals'
         );

         // @ Folds older than KEEP are forgotten
         $Retired = json_decode((string) file_get_contents("{$directory}/" . Census::RETIRED), true);
         $Retired['folded'] = (object) [12345 => time() - Census::KEEP - 10];
         file_put_contents("{$directory}/" . Census::RETIRED, json_encode($Retired));
         $Plant($File($dead), ['requests_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(1)]]]);
         $Census->fold([$live, $self]);
         $Retired = json_decode((string) file_get_contents("{$directory}/" . Census::RETIRED), true);
         yield assert(
            assertion: isset($Retired['folded']['12345']) === false && isset($Retired['folded'][(string) $dead]),
            description: 'a fold older than KEEP seconds is forgotten at the next fold'
         );
         @unlink("{$directory}/" . Census::RETIRED);

         // @ Validation: planted entries never reach the merge
         $Plant($File($live), [
            'good_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(1)]],
            "bad name\n# EOF" => ['type' => 'counter', 'help' => '', 'series' => [$Series(1)]],
            'summary_metric' => ['type' => 'summary', 'help' => '', 'series' => [$Series(1)]],
            'labelled_total' => ['type' => 'counter', 'help' => '', 'series' => [
               $Series(1, ['ok' => 'v']),
               $Series(100, ['bad-key' => 'v']),
               ['labels' => ['k' => ['nested']], 'value' => 100],
            ]],
         ]);
         $Merged = $Census->merge(new Snapshot);
         yield assert(
            assertion: array_keys($Merged->metrics) === ['good_total', 'labelled_total']
               && $Sum($Merged, 'labelled_total') === 1.0,
            description: 'planted names, unknown types and malformed labels are dropped'
         );
         unlink($File($live));
         $Plant("{$directory}/elsewhere.json", ['good_total' => ['type' => 'counter', 'help' => '', 'series' => [$Series(1)]]]);
         symlink("{$directory}/elsewhere.json", $File($live));
         file_put_contents($File($dead), '{"metrics":{"good_total":{"type":"counter","help":"","series":[{"labels":[],"value":1}]}},"pad":"' . str_repeat('x', Census::BYTES) . '"}');
         $Merged = $Census->merge(new Snapshot);
         yield assert(
            assertion: $Merged->metrics === [],
            description: 'a worker file that is a link, or larger than BYTES, is never read'
         );

         // @ clear(): worker files, temporaries and retired.json — nothing else
         touch("{$directory}/.worker-1.json.tmp");
         file_put_contents("{$directory}/" . Census::RETIRED, '{}');
         mkdir("{$directory}/worker-77.json");
         touch("{$directory}/notes.txt");
         $Census->clear();
         $left = array_values(array_diff((array) scandir($directory), ['.', '..']));
         sort($left);
         yield assert(
            assertion: $left === ['elsewhere.json', 'notes.txt', 'worker-77.json'] && is_file("{$directory}/elsewhere.json"),
            description: 'clear() removes worker files (links themselves, not their targets), temporaries and retired.json only — got ' . json_encode($left)
         );
         rmdir("{$directory}/worker-77.json");
         unlink("{$directory}/notes.txt");
         unlink("{$directory}/elsewhere.json");
         yield assert(
            assertion: $Census->remove() && is_dir($directory) === false,
            description: 'remove() empties and removes the directory'
         );

         // @ merge() reads the worker files before the retired totals
         $Tokens = token_get_all((string) file_get_contents((new ReflectionClass(Census::class))->getFileName()));
         $in = false;
         $Calls = [];
         foreach ($Tokens as $index => $Token) {
            if (is_array($Token) && $Token[0] === T_STRING && $Token[1] === 'merge' && ($Tokens[$index - 2][1] ?? '') === 'function') {
               $in = true;
            }
            else if ($in && is_array($Token) && $Token[0] === T_STRING && ($Token[1] === 'list' || $Token[1] === 'recall')) {
               $Calls[] = $Token[1];
            }
            else if ($in && is_array($Token) && $Token[0] === T_FUNCTION) {
               break;
            }
         }
         // @ Every file the census writes goes through File->replace() (a
         //   temporary file renamed over it): never a direct write
         $Writes = [];
         foreach ($Tokens as $Token) {
            if (is_array($Token) && $Token[0] === T_STRING && in_array($Token[1], ['replace', 'file_put_contents', 'fopen', 'fwrite', 'rename', 'copy'], true)) {
               $Writes[] = $Token[1];
            }
         }
         yield assert(
            assertion: $Writes !== [] && array_unique($Writes) === ['replace'],
            description: 'the census writes only through File->replace() — got ' . json_encode(array_values(array_unique($Writes)))
         );
         yield assert(
            assertion: $Calls === ['list', 'recall'],
            description: 'merge() lists the worker files before it recalls the fold — got ' . json_encode($Calls)
         );
      }
      finally {
         Logger::$Tap = $Tap;
         Display::$segments = $segments;
         foreach ((array) glob("{$directory}/{,.}*", GLOB_BRACE) as $file) {
            if (is_link((string) $file) || is_file((string) $file)) {
               @unlink((string) $file);
            }
            else if (is_dir((string) $file) && basename((string) $file) !== '.' && basename((string) $file) !== '..') {
               @rmdir((string) $file);
            }
         }
         @rmdir($directory);
      }
   }
);
