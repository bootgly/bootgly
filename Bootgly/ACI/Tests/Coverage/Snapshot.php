<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests\Coverage;


use const GLOB_NOSORT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use function array_keys;
use function array_unique;
use function array_values;
use function bin2hex;
use function chmod;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_readable;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_replace;
use function random_bytes;
use function realpath;
use function rename;
use function rtrim;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function unlink;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

use Bootgly\ACI\Tests\Coverage\Drivers\Native;
use Bootgly\ACI\Tests\Coverage\Drivers\Nothing;
use Bootgly\ACI\Tests\Coverage\Drivers\PCOV;
use Bootgly\ACI\Tests\Coverage\Drivers\XDebug;


/**
 * Raw coverage snapshot — portable, mergeable driver capture before report
 * filtering, path expansion, diff slicing or gate evaluation.
 *
 * Parallel workers and sharded CI runs each export one `Snapshot` JSON file;
 * the aggregator merges them with union semantics (`max` hit state per file
 * and line) and feeds the result back into `Coverage::load()`.
 */
final class Snapshot
{
   /**
    * Snapshot schema version.
    */
   public const int VERSION = 1;
   /**
    * Recognized driver tags stored in snapshots.
    *
    * @var array<int,string>
    */
   public const array DRIVERS = [
      'custom',
      'mixed',
      'native',
      'nothing',
      'pcov',
      'xdebug',
   ];

   // * Config
   /**
    * Driver tag that produced this snapshot (`pcov`, `xdebug`, `native`,
    * `nothing`, `mixed`, or `custom`).
    */
   public private(set) string $driver;
   /**
    * Normalized working directory root where the snapshot was recorded (no
    * trailing slash), used to rebase paths across CI runners when merging.
    */
   public private(set) string $base;

   // * Data
   /**
    * Canonical raw hit map: `[canonical_file => [line => hits]]`.
    *
    * @var array<string, array<int, int>>
    */
   public private(set) array $hits;
   /**
    * Canonical included PHP files recorded during the run (used by the Native
    * driver to identify in-scope unmeasured files identically across workers).
    *
    * @var array<int, string>
    */
   public private(set) array $included;


   /**
    * Construct a normalized raw coverage snapshot.
    *
    * @param string $driver Recognized driver tag (`DRIVERS`).
    * @param array<string, array<int, int>> $hits Raw hit map `[file => [line => hits]]`.
    * @param array<int, string> $included Included files list (populated for Native).
    * @param string $base Working directory root where the capture took place.
    */
   public function __construct (
      string $driver,
      array $hits = [],
      array $included = [],
      string $base = ''
   )
   {
      // ? Validate driver tag
      if (in_array($driver, self::DRIVERS, true) === false) {
         throw new InvalidArgumentException("Unknown coverage snapshot driver: {$driver}");
      }

      // * Config
      $this->driver = $driver;
      $this->base = $base !== '' ? rtrim(self::normalize($base), '/') : '';

      // * Data
      $normalized = [];
      foreach ($hits as $file => $lines) {
         $canonical = self::normalize((string) $file);
         if (isset($normalized[$canonical]) === false) {
            $normalized[$canonical] = [];
         }

         foreach ($lines as $line => $count) {
            $line = (int) $line;
            $count = (int) $count;
            if ($line < 1) {
               continue;
            }
            $value = $count > 0 ? $count : 0;
            $current = $normalized[$canonical][$line] ?? 0;
            $normalized[$canonical][$line] = $value > $current ? $value : $current;
         }
      }
      ksort($normalized);
      foreach ($normalized as &$lines) {
         ksort($lines);
      }
      unset($lines);
      $this->hits = $normalized;

      $files = [];
      foreach ($included as $file) {
         if ($file !== '') {
            $files[] = self::normalize($file);
         }
      }
      $files = array_values(array_unique($files));
      sort($files);
      $this->included = $files;
   }

   /**
    * Identify a Driver instance as its canonical snapshot tag.
    */
   public static function identify (Driver $Driver): string
   {
      return match (true) {
         $Driver instanceof PCOV => 'pcov',
         $Driver instanceof XDebug => 'xdebug',
         $Driver instanceof Native => 'native',
         $Driver instanceof Nothing => 'nothing',
         default => 'custom',
      };
   }

   /**
    * Capture a raw coverage snapshot from a Driver's collected hit map.
    *
    * @param array<string, array<int, int>> $hits
    * @param array<int, string> $included
    */
   public static function capture (
      Driver $Driver,
      array $hits,
      array $included = [],
      string $base = ''
   ): self
   {
      return new self(
         driver: self::identify($Driver),
         hits: $hits,
         included: $included,
         base: $base
      );
   }

   /**
    * Persist this snapshot atomically as JSON.
    */
   public function write (string $path): void
   {
      // ? Refuse empty paths, symlink targets, or missing/unwritable directories
      if ($path === '') {
         throw new RuntimeException('Coverage snapshot path cannot be empty.');
      }
      if (is_link($path)) {
         throw new RuntimeException("Coverage snapshot refuses to overwrite a symlink: {$path}");
      }
      $directory = dirname($path);
      if (is_dir($directory) === false || is_writable($directory) === false) {
         throw new RuntimeException("Coverage snapshot directory is not writable: {$directory}");
      }

      // ! Encode JSON payload
      try {
         $payload = json_encode(
            [
               'version' => self::VERSION,
               'driver' => $this->driver,
               'base' => $this->base,
               'hits' => $this->hits,
               'included' => $this->included,
            ],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
         );
      }
      catch (JsonException $Exception) {
         throw new RuntimeException("Coverage snapshot could not be encoded: {$Exception->getMessage()}", previous: $Exception);
      }

      // @ Atomic write via sibling temporary file + rename
      $temporary = "{$directory}/.bootgly-coverage-" . getmypid() . '-' . bin2hex(random_bytes(4)) . '.tmp';
      if (@file_put_contents($temporary, $payload) === false) {
         @unlink($temporary);
         throw new RuntimeException("Coverage snapshot could not be written to: {$path}");
      }
      @chmod($temporary, 0o600);
      if (@rename($temporary, $path) === false) {
         @unlink($temporary);
         throw new RuntimeException("Coverage snapshot could not be moved into place: {$path}");
      }
   }

   /**
    * Read and validate a persisted JSON coverage snapshot.
    */
   public static function read (string $path): self
   {
      // ?
      if (is_file($path) === false || is_readable($path) === false) {
         throw new RuntimeException("Coverage snapshot is not a readable file: {$path}");
      }

      $contents = @file_get_contents($path);
      if ($contents === false) {
         throw new RuntimeException("Coverage snapshot could not be read: {$path}");
      }

      try {
         $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
      }
      catch (JsonException $Exception) {
         throw new RuntimeException("Coverage snapshot is not valid JSON ({$path}): {$Exception->getMessage()}", previous: $Exception);
      }

      if (
         is_array($decoded) === false
         || ($decoded['version'] ?? null) !== self::VERSION
         || is_string($decoded['driver'] ?? null) === false
         || in_array($decoded['driver'], self::DRIVERS, true) === false
         || is_string($decoded['base'] ?? null) === false
         || is_array($decoded['hits'] ?? null) === false
         || is_array($decoded['included'] ?? null) === false
      ) {
         throw new RuntimeException("Coverage snapshot has an invalid schema: {$path}");
      }

      // @ Validate hit map and included files strictly
      /** @var array<string, array<int, int>> $hits */
      $hits = [];
      foreach ($decoded['hits'] as $file => $lines) {
         if (is_string($file) === false || is_array($lines) === false) {
            throw new RuntimeException("Coverage snapshot contains an invalid file entry: {$path}");
         }

         $bucket = [];
         foreach ($lines as $line => $count) {
            if (is_int($line) === false || $line < 1 || is_int($count) === false || $count < 0) {
               throw new RuntimeException("Coverage snapshot contains an invalid line entry in {$file}: {$path}");
            }
            $bucket[$line] = $count;
         }
         $hits[$file] = $bucket;
      }

      /** @var array<int, string> $included */
      $included = [];
      foreach ($decoded['included'] as $file) {
         if (is_string($file) === false) {
            throw new RuntimeException("Coverage snapshot contains an invalid included entry: {$path}");
         }
         $included[] = $file;
      }

      // :
      return new self(
         driver: $decoded['driver'],
         hits: $hits,
         included: $included,
         base: $decoded['base']
      );
   }

   /**
    * Merge multiple raw coverage snapshots using union semantics.
    *
    * Any line executed (`> 0`) in at least one snapshot stays executed in the
    * merged snapshot; lines observed at `0` in one snapshot and absent in
    * another stay at `0`. Native snapshots cannot be merged with extension
    * drivers (PCOV/Xdebug) because their line denominators differ.
    *
    * @param array<int, self> $Snapshots
    * @param string $base Optional target working directory for rebasing cross-runner paths.
    */
   public static function merge (array $Snapshots, string $base = ''): self
   {
      // ?
      if ($Snapshots === []) {
         throw new InvalidArgumentException('At least one coverage snapshot is required to merge.');
      }

      $targetBase = $base !== '' ? rtrim(self::normalize($base), '/') : '';
      $drivers = [];
      $hits = [];
      $included = [];

      // @@
      foreach ($Snapshots as $Snapshot) {
         if ($Snapshot->driver !== 'nothing') {
            $drivers[$Snapshot->driver] = true;
         }

         foreach ($Snapshot->hits as $file => $lines) {
            $resolved = self::rebase($file, $Snapshot->base, $targetBase);
            if (isset($hits[$resolved]) === false) {
               $hits[$resolved] = [];
            }

            foreach ($lines as $line => $count) {
               $current = $hits[$resolved][$line] ?? 0;
               $hits[$resolved][$line] = $count > $current ? $count : $current;
            }
         }

         foreach ($Snapshot->included as $file) {
            $included[] = self::rebase($file, $Snapshot->base, $targetBase);
         }
      }

      // ? Refuse incompatible driver combinations (Native vs extension drivers)
      $names = array_keys($drivers);
      if (isset($drivers['native']) && count($names) > 1) {
         throw new InvalidArgumentException(
            'Cannot merge Native coverage snapshots with extension-driver snapshots.'
         );
      }

      $driver = match (count($names)) {
         0 => 'nothing',
         1 => $names[0],
         default => 'mixed',
      };

      // :
      return new self(
         driver: $driver,
         hits: $hits,
         included: $included,
         base: $targetBase !== '' ? $targetBase : $Snapshots[0]->base
      );
   }

   /**
    * Resolve a comma-separated list of file paths or glob patterns into a
    * deterministic sorted list of readable snapshot files.
    *
    * @return array<int, string>
    */
   public static function resolve (string $specification): array
   {
      // !
      $tokens = [];
      foreach (explode(',', $specification) as $part) {
         $part = trim($part);
         if ($part !== '') {
            $tokens[] = $part;
         }
      }

      // ?
      if ($tokens === []) {
         throw new RuntimeException('Coverage merge specification cannot be empty.');
      }

      // @@
      $files = [];
      foreach ($tokens as $token) {
         $wildcard = str_contains($token, '*') || str_contains($token, '?') || str_contains($token, '[');
         if ($wildcard) {
            $matched = glob($token, GLOB_NOSORT);
            if ($matched === false || $matched === []) {
               throw new RuntimeException("Coverage merge pattern matched no files: {$token}");
            }
            foreach ($matched as $entry) {
               if (is_file($entry)) {
                  $files[] = self::normalize($entry);
               }
            }
            continue;
         }

         if (is_file($token) === false) {
            throw new RuntimeException("Coverage merge file does not exist: {$token}");
         }
         $files[] = self::normalize($token);
      }

      $files = array_values(array_unique($files));
      sort($files);

      // ? A glob that matched only directories still leaves zero snapshot files
      if ($files === []) {
         throw new RuntimeException("Coverage merge specification matched no files: {$specification}");
      }

      // :
      return $files;
   }

   /**
    * Normalize a file path used as a snapshot key.
    */
   public static function normalize (string $file): string
   {
      $resolved = realpath($file);
      $path = $resolved !== false ? $resolved : $file;
      $path = str_replace('\\', '/', $path);

      return preg_replace('#(?<!:)/{2,}#', '/', $path) ?? $path;
   }

   /**
    * Rebase a file path recorded under another checkout root when the rebased
    * source exists under the local working directory.
    */
   private static function rebase (string $file, string $sourceBase, string $targetBase): string
   {
      if (
         $sourceBase === ''
         || $targetBase === ''
         || $sourceBase === $targetBase
         || str_starts_with($file, "{$sourceBase}/") === false
      ) {
         return $file;
      }

      $candidate = "{$targetBase}/" . substr($file, strlen($sourceBase) + 1);

      return is_file($candidate) ? self::normalize($candidate) : $file;
   }
}
