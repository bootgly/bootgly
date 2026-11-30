<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI;


use function dirname;
use function file_get_contents;
use function filemtime;
use function glob;
use function is_array;
use function is_dir;
use function json_decode;
use function mkdir;
use function time;

use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Observability\Collectors;
use Bootgly\ACI\Observability\Collectors\Process;
use Bootgly\ACI\Observability\Collectors\Runtime;
use Bootgly\ACI\Observability\Data\Snapshot;
use Bootgly\ACI\Observability\Exporter;
use Bootgly\ACI\Observability\Metrics;


class Observability
{
   // * Data
   public Metrics $Metrics;
   public Collectors $Collectors;
   // @ Optional global instance (set by the app/WPI), so routes and the metric bridge share one registry.
   public static null|self $Instance = null;


   /**
    * Build an observability registry: user metric instruments plus the default health collectors.
    *
    * @param bool $collectors When true (default), auto-register the Process + Runtime health collectors.
    */
   public function __construct (bool $collectors = true)
   {
      // * Data
      $this->Metrics = new Metrics;
      $this->Collectors = new Collectors;

      // @ Default self-health collectors
      if ($collectors === true) {
         $this->Collectors
            ->push(new Process)
            ->push(new Runtime);
      }
   }

   /**
    * Gather a point-in-time snapshot from every instrument and collector.
    *
    * Instruments first, then the collectors' metrics folded in by name
    * (`Collectors::fold()`): an instrument and a collector that report the
    * same metric name with the same type form one metric holding the series
    * of both, an instrument's series winning over a collector's of the same
    * labels; a collector's same-named metric of another type is dropped.
    *
    * @return Snapshot
    */
   public function gather (): Snapshot
   {
      // ! Instruments first, then fold in collector sources by name
      $metrics = Collectors::fold($this->Metrics->read(), $this->Collectors->collect());

      // :
      return new Snapshot($metrics);
   }

   /**
    * Encode the current snapshot through an exporter.
    *
    * @param Exporter $Exporter The exporter to encode with.
    * @return string The encoded snapshot.
    */
   public function export (Exporter $Exporter): string
   {
      // :
      return $Exporter->export($this->gather());
   }

   /**
    * Gather + encode the current snapshot and atomically write it to a file.
    *
    * Each worker calls this on a timer with its own per-PID path (e.g. `…/worker-123.json`); the
    * write goes through `File->replace()` (temporary + rename) so readers never observe a partial
    * document. The file is owner-only (`0600`) unless `$permissions` says otherwise.
    *
    * @param Exporter $Exporter The exporter to encode with.
    * @param string $path Destination file path (its directory is created if missing).
    * @param int $permissions The file's mode, `0` to `0777` (default `0600`: owner-only).
    * @param bool $durable Whether the content and the rename are synced to disk before returning
    *        (`false` for a snapshot rewritten every few seconds, where a crash only loses the last one).
    * @return bool True on success.
    */
   public function dump (Exporter $Exporter, string $path, int $permissions = 0600, bool $durable = true): bool
   {
      // ? Ensure the destination directory exists
      $dir = dirname($path);
      if ( is_dir($dir) === false ) {
         @mkdir($dir, 0775, true);
      }

      // @ Encode + atomic write (synced temporary + rename)
      $bytes = $this->export($Exporter);
      // ? Encoder failed (e.g. non-finite values) — keep the previous good snapshot
      if ( $bytes === '' ) {
         return false;
      }
      // :
      return new File($path)->replace($bytes, $permissions, $durable);
   }

   /**
    * Read and merge every JSON snapshot matching a glob pattern into one cluster snapshot.
    *
    * Files older than `$maxAge` seconds (e.g. from dead workers) are skipped.
    *
    * @deprecated since 1.4.0 — the HTTP server's built-in metrics endpoint
    *    (`HTTP_Server_CLI\Configs(metrics:)`) merges its workers itself, keeping the totals
    *    monotonic when a worker leaves; this file-glob merge stays until 2.0.
    *
    * @param string $pattern Glob pattern (e.g. `…/metrics/worker-*.json`).
    * @param float $maxAge When > 0, skip files whose mtime is older than this many seconds.
    * @return Snapshot The merged cluster snapshot (empty when nothing matches).
    */
   public static function aggregate (string $pattern, float $maxAge = 0.0): Snapshot
   {
      $Cluster = new Snapshot;

      $files = glob($pattern);
      if ( $files === false ) {
         return $Cluster;
      }

      $now = time();
      foreach ($files as $file) {
         // ? Skip stale files (dead workers)
         if ( $maxAge > 0.0 ) {
            $mtime = filemtime($file);
            if ( $mtime !== false && ($now - $mtime) > $maxAge ) {
               continue;
            }
         }

         // ? Unreadable / invalid — skip
         $raw = file_get_contents($file);
         if ( $raw === false ) {
            continue;
         }
         $data = json_decode($raw, true);
         if ( is_array($data) === false ) {
            continue;
         }

         // @ Merge this worker's snapshot into the cluster
         $Cluster->merge(Snapshot::import($data));
      }

      // :
      return $Cluster;
   }
}
