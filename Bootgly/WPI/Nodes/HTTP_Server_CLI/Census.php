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
use const INF;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const NAN;
use const PHP_EOL;
use function array_flip;
use function basename;
use function clearstatcache;
use function count;
use function error_clear_last;
use function error_get_last;
use function file_get_contents;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_dir;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function posix_kill;
use function preg_match;
use function rmdir;
use function strlen;
use function strrpos;
use function substr;
use function time;
use function unlink;
use Throwable;

use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\WPI\Endpoints\Servers\Reporter;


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
 * dropped with it. A non-finite sample (`NAN`, `INF`) — which JSON cannot hold
 * — is written as the token the text exposition prints and read back as the
 * number (`encode()`).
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
   /** How a census document is encoded — as the JSON exporter encodes a snapshot. */
   private const int FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
   /** The token a non-finite sample is written as — the one the text exposition prints. */
   private const array TOKENS = ['NaN' => NAN, '+Inf' => INF, '-Inf' => -INF];
   /** The fields of a series that hold a float sample — a histogram's count and buckets are integers. */
   private const array SAMPLES = ['value', 'sum'];
   /** The last snapshot this worker wrote — what a scrape exposes of it while a later one is refused for its size (`BYTES`). */
   public private(set) null|Snapshot $Published = null;
   /**
    * Why this worker's last write failed — the cause PHP gave (`No space
    * left on device`, never the byte count of the write it refused), or
    * what is missing — or `null` when it was written, or refused for its
    * size (`BYTES`). A scrape whose own write failed is answered `503`.
    */
   public private(set) null|string $failure = null;
   /**
    * The cause the current failure streak logged last — `null` while no
    * streak runs: one warning a streak, and one more whenever its cause
    * changes.
    */
   private null|string $logged = null;
   /** The logger of the failed writes, built on the first one. */
   private static null|Logger $Logger = null;


   /**
    * @param string $directory The instance directory (created and emptied by the master).
    */
   public function __construct (string $directory)
   {
      // * Config
      $this->directory = $directory;
   }

   /**
    * Encode a snapshot as one JSON line: the JSON exporter's document
    * (`timestamp`, `metrics`), as a worker file holds it and the endpoint
    * answers an `Accept: application/json` scrape. JSON holds no non-finite
    * number, so only when the snapshot holds one is each non-finite sample —
    * a counter's or a gauge's value, a histogram's sum — written as the token
    * the text exposition prints (`"NaN"`, `"+Inf"`, `"-Inf"`), in a document
    * marked `"finite": false`; a scrape reads it back as the number. A finite
    * snapshot is encoded once, as the exporter encodes it.
    *
    * @param Snapshot $Snapshot The snapshot to encode.
    *
    * @return string The JSON line, or `''` when it cannot be JSON even so:
    *    invalid UTF-8, or a non-finite number outside a sample.
    */
   public static function encode (Snapshot $Snapshot): string
   {
      // :
      return self::compose($Snapshot->timestamp, $Snapshot->metrics);
   }

   /**
    * Write this worker's snapshot (`worker-<pid>.json`, `0600`, atomic
    * replace, not synced: it is rewritten every few seconds) and keep it as
    * `Published`. Never creates the instance directory: a directory removed
    * while the server runs is not recreated with other permissions. A
    * snapshot larger than `BYTES` is refused: no worker could read it, and
    * the last written one stays exposed. A non-finite sample is written as
    * its token (`encode()`): it is no failure.
    *
    * A write that fails — the directory removed or read-only, a full disk, a
    * snapshot JSON cannot hold even so (invalid UTF-8) — sets `failure`; the
    * first failure of a streak logs one warning naming the directory and the
    * cause, and so does a failure whose cause is not the one logged last — a
    * full disk stays one cause, however many bytes each refused write held.
    * The next write that lands, or that is refused for its size, ends the
    * streak.
    *
    * @param Snapshot $Snapshot This worker's registry, gathered.
    *
    * @return bool Whether the file was written.
    */
   public function write (Snapshot $Snapshot): bool
   {
      $PID = getmypid();
      $this->failure = null;

      // : A failed write keeps the previous snapshot
      try {
         $JSON = self::encode($Snapshot);
         // ? No reader could take it whole: the last written one stays
         //   exposed — no failure, so no streak goes on
         if (strlen($JSON) > self::BYTES) {
            $this->logged = null;

            return false;
         }
         // ? JSON cannot hold it, not even with tokens
         if ($JSON === '') {
            return $this->fail('the snapshot cannot be encoded as JSON (invalid UTF-8, or a value JSON cannot hold)');
         }

         error_clear_last();
         $File = new File("{$this->directory}/worker-{$PID}.json");
         if ($File->replace($JSON, 0600, false) === false) {
            return $this->fail(error_get_last()['message'] ?? null);
         }
      }
      catch (Throwable $Throwable) {
         return $this->fail($Throwable->getMessage());
      }

      $this->Published = $Snapshot;
      $this->logged = null;

      // :
      return true;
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

      // @ The fold first — a worker file goes only once its counts are safe;
      //   a non-finite sample is folded as its token, as a worker writes it
      $JSON = self::compose($Retired->timestamp, $Retired->metrics, $folded);
      // ? Not even as tokens: nothing folded
      if ($JSON === '') {
         return 0;
      }
      try {
         $written = new File("{$this->directory}/" . self::RETIRED)->replace($JSON, 0600, true);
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
    * (`write()`) and merges it when written — or its last `Published` one
    * when the write was refused for its size (`BYTES`); a scrape whose own
    * write failed is answered `503` and merges nothing. A later scrape
    * answered by another worker then reads at least what this one exposed,
    * so a merged counter never goes back from one scrape to the next.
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
    * Record why a write failed, and log it once per failure streak — and
    * once more whenever its cause changes, so the log never names a cause
    * that no longer applies: the directory and the cause — PHP's reason,
    * after its last `: ` (the function and the paths it quotes are left
    * out) and after the `errno=<n>` it names (a refused write counts the
    * bytes it held, which change from one write to the next: a full disk is
    * one cause however long each snapshot is), or what is missing. A cause
    * that still names a path is replaced: no path outside the directory
    * reaches the log.
    *
    * @param null|string $message PHP's message, when it gave one.
    */
   private function fail (null|string $message): false
   {
      // ! The cause alone — never the byte count a refused write names
      $at = $message === null ? false : strrpos($message, ': ');
      $reason = $at === false ? $message : substr($message, $at + 2);
      if ($reason !== null && preg_match('/\berrno=[0-9]+ (.+)\z/', $reason, $matches) === 1) {
         $reason = $matches[1];
      }
      $reason = match (true) {
         $reason === null || $reason === '' => @is_dir($this->directory)
            ? 'the file cannot be replaced'
            : 'no such directory',
         preg_match('#(?:\A|[^A-Za-z0-9])/#', $reason) === 1 => 'the file cannot be replaced',
         default => $reason
      };
      $this->failure = $reason;

      // ? Logged once per streak — again only when the cause changes
      if ($reason === $this->logged) {
         return false;
      }
      $this->logged = $reason;

      // @ The directory and the cause, inert
      $PID = getmypid();
      $directory = Reporter::defuse($this->directory);
      $reason = Reporter::defuse($reason);
      self::$Logger ??= new Logger(channel: self::class, global: true);
      self::$Logger->log(
         warning: "Worker {$PID} cannot write its metrics snapshot in {$directory}: {$reason}. Until one is written, the scrapes it answers get 503.@.;"
      );

      // :
      return false;
   }

   /**
    * Encode a census document as one JSON line: a snapshot's `timestamp`
    * and `metrics`, as the JSON exporter writes them, and the PIDs folded
    * into the retired totals. JSON holds no non-finite number: only when
    * that encoding fails is each non-finite sample written as its token
    * (`tokenize()`), in a document marked `"finite": false` — what `read()`
    * reads back.
    *
    * @param float $timestamp The snapshot's timestamp.
    * @param array<string,array{type:string,help:string,series:list<array<string,mixed>>}> $metrics The snapshot's metrics.
    * @param null|array<int,int> $folded The folded PIDs (`retired.json` only).
    *
    * @return string The JSON line, or `''` when it cannot be JSON even so.
    */
   private static function compose (float $timestamp, array $metrics, null|array $folded = null): string
   {
      // ! The document, as the JSON exporter writes a snapshot
      $document = ['timestamp' => $timestamp, 'metrics' => (object) $metrics];
      if ($folded !== null) {
         $document['folded'] = (object) $folded;
      }

      // @ As it is: every finite document
      $JSON = json_encode($document, self::FLAGS);
      // ? A non-finite sample, which JSON cannot hold: its token, in a
      //   document that says so
      if ($JSON === false) {
         $tokenized = [];
         foreach ($metrics as $name => $metric) {
            $series = [];
            foreach ($metric['series'] as $Series) {
               $series[] = self::tokenize($Series);
            }
            $metric['series'] = $series;
            $tokenized[$name] = $metric;
         }
         $document['metrics'] = (object) $tokenized;
         $document['finite'] = false;
         $JSON = json_encode($document, self::FLAGS);
      }

      // :
      return $JSON === false ? '' : $JSON . PHP_EOL;
   }

   /**
    * Write each non-finite float sample of one series (`SAMPLES`) as its
    * token (`TOKENS`): `NAN` as `"NaN"`, `INF` as `"+Inf"`, `-INF` as
    * `"-Inf"`, as the text exposition prints them. Labels, counts and
    * buckets are left as they are.
    *
    * @param array<string,mixed> $Series
    *
    * @return array<string,mixed>
    */
   private static function tokenize (array $Series): array
   {
      // @@ A non-finite sample: its token
      foreach (self::SAMPLES as $field) {
         $sample = $Series[$field] ?? null;
         if (is_float($sample) && is_finite($sample) === false) {
            $Series[$field] = is_nan($sample) ? 'NaN' : ($sample > 0 ? '+Inf' : '-Inf');
         }
      }

      // :
      return $Series;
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
    * malformed or planted entry never reaches the exposition text. In a
    * document marked `"finite": false` the samples written as tokens are
    * read back as the non-finite numbers (`restore()`).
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
      // ! Whether every sample is a number, or the non-finite ones are tokens
      $finite = ($data['finite'] ?? true) !== false;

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
            $series[] = $finite ? $fields : self::restore($fields);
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
    * Read back the float samples of one series a document wrote as tokens
    * (`tokenize()`): a value or a sum holding `"NaN"`, `"+Inf"` or `"-Inf"`
    * is that number again. Labels are text, and stay as written; so do
    * counts and buckets, which are integers.
    *
    * @param array<string,mixed> $Series One series of a document marked `"finite": false`.
    *
    * @return array<string,mixed>
    */
   private static function restore (array $Series): array
   {
      // @@ A token: its number
      foreach (self::SAMPLES as $field) {
         $sample = $Series[$field] ?? null;
         if (is_string($sample) && isSet(self::TOKENS[$sample])) {
            $Series[$field] = self::TOKENS[$sample];
         }
      }

      // :
      return $Series;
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
