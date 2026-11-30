<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI;


use const GLOB_BRACE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use function array_flip;
use function basename;
use function clearstatcache;
use function count;
use function file_get_contents;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function posix_kill;
use function preg_match;
use function rmdir;
use function strlen;
use function time;
use function unlink;
use JsonException;
use Throwable;

use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\ACI\Observability\Exporters\JSON;


/**
 * The per-worker metric snapshots of one HTTP server instance, merged into one
 * view for the built-in metrics endpoint (`Configs(metrics:)`).
 *
 * Every worker writes its registry to `worker-<pid>.json` (owner-only, atomic
 * replace) in the instance directory — `<storage>/observability/<id>.<port>/`,
 * created by the master — on a recurring timer and when it stops. A scrape
 * merges the answering worker's live registry with every other worker's file
 * and with `retired.json`, where
 * the master folds the counters and histograms of the workers that are gone
 * (recycled, crashed, killed): the totals never go backwards when a worker
 * leaves. Gauges and series labelled by `pid` describe a live process and are
 * dropped with it.
 */
class Census
{
   // * Config
   /** The instance directory (no trailing separator). */
   public private(set) string $directory;

   // * Metadata
   /** Seconds between the snapshots a worker writes on its own. */
   public const int INTERVAL = 5;
   /** Seconds after which the file of a worker that no longer runs is left out of a scrape. */
   public const int AGE = 30;
   /** Seconds a folded worker is remembered, so a scrape never counts it twice. */
   public const int KEEP = 300;
   /** Largest snapshot file read, in bytes. */
   public const int BYTES = 4_194_304;
   /** The master's fold of the workers that are gone. */
   public const string RETIRED = 'retired.json';
   /** The last snapshot this worker wrote — what a scrape may expose of it when a later write fails. */
   public private(set) null|Snapshot $Published = null;


   /**
    * @param string $directory The instance directory (created and emptied by the master).
    */
   public function __construct (string $directory)
   {
      // * Config
      $this->directory = $directory;
   }

   /**
    * Write this worker's snapshot (`worker-<pid>.json`, `0600`, atomic
    * replace, not synced: it is rewritten every few seconds) and keep it as
    * `Published`. Never creates the instance directory: a directory removed
    * while the server runs is not recreated with other permissions. A
    * snapshot larger than `BYTES` is refused: no worker could read it.
    *
    * @param Snapshot $Snapshot This worker's registry, gathered.
    *
    * @return bool Whether the file was written.
    */
   public function write (Snapshot $Snapshot): bool
   {
      $PID = getmypid();

      // : A failed write keeps the previous snapshot; a scrape still answers
      try {
         $JSON = new JSON()->export($Snapshot);
         // ? The encoder failed (a non-finite value), or no reader could
         //   take it whole
         if ($JSON === '' || strlen($JSON) > self::BYTES) {
            return false;
         }

         $File = new File("{$this->directory}/worker-{$PID}.json");
         $written = $File->replace($JSON, 0600, false);
         if ($written) {
            $this->Published = $Snapshot;
         }

         return $written;
      }
      catch (Throwable) {
         return false;
      }
   }

   /**
    * Fold the snapshot of every worker that is gone into `retired.json`, then
    * remove its file (master only).
    *
    * Only counters and histograms without a `pid` label are folded: they keep
    * the merged totals monotonic. `retired.json` is written first and names the
    * folded PIDs (for `KEEP` seconds), so a scrape that read the worker file
    * before it was removed never counts it twice.
    *
    * @param array<int,int> $PIDs The workers still running (serving or draining).
    *
    * @return int How many workers were folded.
    */
   public function fold (array $PIDs): int
   {
      // !
      $live = array_flip($PIDs);
      $Gone = [];
      foreach ($this->list() as $PID => $file) {
         if (isSet($live[$PID]) === false) {
            $Gone[$PID] = $file;
         }
      }
      // ?:
      if ($Gone === []) {
         return 0;
      }

      // ! What was folded before
      [$Retired, $folded] = $this->recall();
      $now = time();

      // @@ Fold each worker that is gone
      foreach ($Gone as $PID => $file) {
         $data = $this->read($file);
         if ($data !== null) {
            try {
               $Retired->merge($this->build($this->strip($data['metrics'])));
            }
            catch (Throwable) {
               // ? A malformed snapshot folds nothing
            }
         }
         $folded[$PID] = $now;
      }

      // @ Forget the folds no scrape can still be reading
      foreach ($folded as $PID => $time) {
         if ($now - $time > self::KEEP) {
            unset($folded[$PID]);
         }
      }

      // @ The fold first — a worker file goes only once its counts are safe
      try {
         $JSON = json_encode([
            'timestamp' => $Retired->timestamp,
            'metrics' => (object) $Retired->metrics,
            'folded' => (object) $folded,
         ], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      }
      catch (JsonException) {
         return 0;
      }
      try {
         $written = new File("{$this->directory}/" . self::RETIRED)->replace($JSON . PHP_EOL, 0600, true);
      }
      catch (Throwable) {
         $written = false;
      }
      // ? Not written: the worker files stay, folded at the next turn
      if ($written === false) {
         return 0;
      }

      // @@
      foreach ($Gone as $file) {
         @unlink($file);
      }

      // :
      return count($Gone);
   }

   /**
    * Merge one worker's live snapshot with every other worker's snapshot and
    * with the retired totals into one view.
    *
    * A worker that answers a scrape writes the same live snapshot first
    * (`write()`) and merges it only when written — else its last `Published`
    * one: a later scrape answered by another worker then reads at least
    * what this one exposed, so a merged counter never goes back from one
    * scrape to the next.
    *
    * The file of a worker that no longer runs and was not rewritten for `AGE`
    * seconds keeps only what the master would fold from it — its counters
    * and histograms without a `pid` label — so the totals never go backwards,
    * whether the master folded it yet or not. A worker the master already
    * folded is counted once, from `retired.json`; a later worker that reuses
    * its PID (a file written after the fold) is counted live.
    *
    * @param Snapshot $Live The live snapshot of the worker that merges (its own file is left out); an empty one outside a worker.
    *
    * @return Snapshot The merged view.
    */
   public function merge (Snapshot $Live): Snapshot
   {
      $Cluster = new Snapshot;
      $now = time();
      $self = getmypid();

      // ! The worker files first: a file removed after this read is in the
      //   fold read below, a fold written before it names the PID
      $Workers = [];
      $written = [];
      clearstatcache();
      foreach ($this->list() as $PID => $file) {
         // ? This worker: counted live, below
         if ($PID === $self) {
            continue;
         }
         $entry = @lstat($file);
         $data = $this->read($file);
         if (is_array($entry) === false || $data === null) {
            continue;
         }
         $written[$PID] = (int) $entry['mtime'];
         // ? Stale and its worker gone: only what a fold would keep
         if ($now - $written[$PID] > self::AGE && @posix_kill($PID, 0) === false) {
            $data['metrics'] = $this->strip($data['metrics']);
         }
         $Workers[$PID] = $data;
      }

      // @ The retired totals, and the PIDs they hold
      [$Retired, $folded] = $this->recall();

      // @ This worker, live — every request it admitted so far
      $Cluster->merge($Live);

      // @@
      foreach ($Workers as $PID => $data) {
         // ? Already in the fold (a file written after it is a new worker
         //   that reuses the PID)
         if (isSet($folded[$PID]) && $written[$PID] <= $folded[$PID]) {
            continue;
         }
         try {
            $Cluster->merge($this->build($data['metrics']));
         }
         catch (Throwable) {
            // ? A malformed snapshot adds nothing
         }
      }
      try {
         $Cluster->merge($Retired);
      }
      catch (Throwable) {
         // ...
      }

      // :
      return $Cluster;
   }

   /**
    * Empty the instance directory: every worker file, the retired totals and
    * any temporary file a write left behind (master only, before the workers
    * are forked).
    *
    * @return void
    */
   public function clear (): void
   {
      // @@
      $files = glob("{$this->directory}/{worker-*.json,.*.tmp," . self::RETIRED . '}', GLOB_BRACE) ?: [];
      foreach ($files as $file) {
         $entry = @lstat($file);
         // ? Only plain files and links are removed — never what a link leads to
         if (is_array($entry) && ((int) $entry['mode'] & 0170000) !== 0040000) {
            @unlink($file);
         }
      }
   }

   /**
    * Remove the instance directory, emptied first (master only, at an
    * orderly stop): nothing of a stopped server is left behind.
    *
    * @return bool Whether the directory is gone.
    */
   public function remove (): bool
   {
      $this->clear();

      // :
      return @rmdir($this->directory);
   }

   /**
    * Keep, of a snapshot's metrics, what outlives its worker: the counters
    * and histograms without a `pid` label. A gauge, or a series labelled by
    * its process, describes a process that is gone.
    *
    * @param array<string,array{type:string,help:string,series:list<array<string,mixed>>}> $metrics A snapshot's metrics, as `read()` returns them.
    *
    * @return array<string,array{type:string,help:string,series:list<array<string,mixed>>}>
    */
   private function strip (array $metrics): array
   {
      $kept = [];
      foreach ($metrics as $name => $metric) {
         // ? A gauge
         if ($metric['type'] === 'gauge') {
            continue;
         }
         $series = [];
         foreach ($metric['series'] as $Series) {
            // ? Labelled by its process: gone with it
            $labels = $Series['labels'] ?? [];
            if (is_array($labels) && isSet($labels['pid'])) {
               continue;
            }
            $series[] = $Series;
         }
         if ($series !== []) {
            $metric['series'] = $series;
            $kept[$name] = $metric;
         }
      }

      // :
      return $kept;
   }

   /**
    * List the worker files of the instance directory by PID.
    *
    * @return array<int,string> PID => path.
    */
   private function list (): array
   {
      $files = glob("{$this->directory}/worker-*.json") ?: [];

      $list = [];
      foreach ($files as $file) {
         if (preg_match('/\Aworker-([1-9][0-9]{0,9})\.json\z/', basename($file), $matches) === 1) {
            $list[(int) $matches[1]] = $file;
         }
      }

      // :
      return $list;
   }

   /**
    * Read one snapshot file: a plain file (never through a link), at most
    * `BYTES` long, holding a JSON object with a `metrics` object. Only
    * well-formed metrics are kept — a valid name, a known type, series whose
    * label keys are valid names and whose label values are scalars — so a
    * malformed or planted entry never reaches the exposition text.
    *
    * @return null|array{metrics:array<string,array{type:string,help:string,series:list<array<string,mixed>>}>,timestamp:null|float,folded:array<int,int>}
    */
   private function read (string $file): null|array
   {
      $entry = @lstat($file);
      // ? Missing, a link or not a plain file
      if (is_array($entry) === false || ((int) $entry['mode'] & 0170000) !== 0100000) {
         return null;
      }

      $raw = @file_get_contents($file, false, null, 0, self::BYTES);
      if (is_string($raw) === false || $raw === '') {
         return null;
      }
      $data = json_decode($raw, true, 64);
      if (is_array($data) === false || is_array($data['metrics'] ?? null) === false) {
         return null;
      }

      // @@ The well-formed metrics
      $metrics = [];
      foreach ($data['metrics'] as $name => $metric) {
         if (
            is_string($name) === false
            || preg_match('/\A[a-zA-Z_:][a-zA-Z0-9_:]*\z/', $name) !== 1
            || is_array($metric) === false
            || in_array($metric['type'] ?? null, ['counter', 'gauge', 'histogram'], true) === false
            || is_array($metric['series'] ?? null) === false
         ) {
            continue;
         }
         $series = [];
         foreach ($metric['series'] as $Series) {
            if (is_array($Series) === false || is_array($Series['labels'] ?? []) === false) {
               continue;
            }
            foreach ($Series['labels'] ?? [] as $key => $value) {
               // ? A label a planted file wrote to break the exposition
               if (
                  is_string($key) === false
                  || preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $key) !== 1
                  || is_scalar($value) === false
               ) {
                  continue 2;
               }
            }
            $fields = [];
            foreach ($Series as $field => $value) {
               if (is_string($field)) {
                  $fields[$field] = $value;
               }
            }
            $series[] = $fields;
         }
         $metrics[$name] = [
            'type' => (string) $metric['type'],
            'help' => is_string($metric['help'] ?? null) ? $metric['help'] : '',
            'series' => $series,
         ];
      }

      // @ The folded PIDs (retired.json only)
      $folded = [];
      foreach (is_array($data['folded'] ?? null) ? $data['folded'] : [] as $PID => $time) {
         if (is_int($PID) && $PID > 0 && is_int($time)) {
            $folded[$PID] = $time;
         }
      }
      $timestamp = $data['timestamp'] ?? null;

      // :
      return [
         'metrics' => $metrics,
         'timestamp' => is_int($timestamp) || is_float($timestamp) ? (float) $timestamp : null,
         'folded' => $folded,
      ];
   }

   /**
    * Read the retired totals and the PIDs they hold.
    *
    * @return array{Snapshot,array<int,int>}
    */
   private function recall (): array
   {
      $data = $this->read("{$this->directory}/" . self::RETIRED);
      // ?: Nothing folded yet
      if ($data === null) {
         return [new Snapshot, []];
      }

      // :
      return [$this->build($data['metrics'], $data['timestamp']), $data['folded']];
   }

   /**
    * Build a snapshot from metrics `read()` validated.
    *
    * @param array<string,array{type:string,help:string,series:list<array<string,mixed>>}> $metrics
    */
   private function build (array $metrics, null|float $timestamp = null): Snapshot
   {
      $Snapshot = new Snapshot($metrics);
      if ($timestamp !== null) {
         $Snapshot->timestamp = $timestamp;
      }

      // :
      return $Snapshot;
   }
}
