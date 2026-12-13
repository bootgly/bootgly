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


use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_EOL;
use function array_slice;
use function array_sum;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function fclose;
use function file_get_contents;
use function fopen;
use function fwrite;
use function getmypid;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_finite;
use function is_float;
use function is_int;
use function is_link;
use function is_readable;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function ksort;
use function lstat;
use function max;
use function mb_scrub;
use function preg_replace;
use function random_bytes;
use function rename;
use function round;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_pad;
use function str_replace;
use function strlen;
use function substr;
use function uksort;
use function umask;
use function unlink;
use JsonException;
use RuntimeException;

use Bootgly\ABI\Code\__String\Controls;


/**
 * Per-suite wall-time duration ledger and profiler.
 *
 * Records elapsed milliseconds per normalized suite directory, renders the
 * slowest suites (`--durations`), and persists/reloads JSON timing profiles
 * (`--durations-out` / `--durations-in`) for LPT scheduling and CI sharding.
 */
final class Durations
{
   /**
    * Ledger JSON schema version.
    */
   public const int VERSION = 1;

   // * Data
   /**
    * Recorded suite wall times in milliseconds, keyed by normalized suite directory.
    *
    * @var array<string, float>
    */
   public private(set) array $entries = [];


   /**
    * Construct a duration ledger with optional initial entries.
    *
    * @param array<string, int|float> $entries
    */
   public function __construct (array $entries = [])
   {
      foreach ($entries as $directory => $milliseconds) {
         $this->record($directory, (float) $milliseconds);
      }
   }

   /**
    * Record one suite's elapsed wall time in milliseconds.
    */
   public function record (string $directory, float $milliseconds): void
   {
      $key = self::normalize($directory);
      if ($key === '' || is_finite($milliseconds) === false || $milliseconds < 0.0) {
         return;
      }

      $this->entries[$key] = round($milliseconds, 2);
   }

   /**
    * Look up a suite's recorded duration in milliseconds, or `null` when unknown.
    */
   public function find (string $directory): null|float
   {
      $key = self::normalize($directory);

      return $this->entries[$key] ?? null;
   }

   /**
    * Merge another ledger into this one (incoming timings replace matching keys).
    */
   public function merge (self $Other): void
   {
      foreach ($Other->entries as $directory => $milliseconds) {
         $this->entries[$directory] = $milliseconds;
      }
   }

   /**
    * Return the slowest recorded suites in descending duration order
    * (tie-broken alphabetically by suite directory).
    *
    * @param int $limit Maximum number of entries (`<= 0` returns all).
    *
    * @return array<string, float>
    */
   public function rank (int $limit = 10): array
   {
      $sorted = $this->entries;
      uksort($sorted, static function (string $left, string $right) use ($sorted): int {
         $delta = $sorted[$right] <=> $sorted[$left];
         if ($delta !== 0) {
            return $delta;
         }

         return $left <=> $right;
      });

      if ($limit > 0) {
         return array_slice($sorted, 0, $limit, true);
      }

      return $sorted;
   }

   /**
    * Format the slowest suites as a human-readable summary block.
    */
   public function format (int $limit = 10): string
   {
      $ranked = $this->rank($limit);
      if ($ranked === []) {
         return '';
      }

      $total = array_sum($this->entries);
      $labels = [];
      $width = 0;
      foreach ($ranked as $directory => $_) {
         $label = self::sanitize($directory);
         $labels[$directory] = $label;
         $width = max($width, strlen($label));
      }

      $shown = count($ranked);
      $all = count($this->entries);
      $lines = [
         sprintf('Slowest %d of %d test suites (cumulative %.2fs):', $shown, $all, $total / 1000.0),
      ];

      foreach ($ranked as $directory => $milliseconds) {
         $seconds = $milliseconds / 1000.0;
         $share = $total > 0.0 ? ($milliseconds / $total) * 100.0 : 0.0;
         $padded = str_pad($labels[$directory], $width);
         $lines[] = sprintf('  %7.2fs (%5.1f%%)  %s', $seconds, $share, $padded);
      }

      return implode(PHP_EOL, $lines) . PHP_EOL;
   }

   /**
    * Read and validate a persisted durations JSON file.
    */
   public static function read (string $path): self
   {
      if ($path === '' || str_contains($path, "\0")) {
         throw new RuntimeException('Durations file path is invalid.');
      }
      if (is_file($path) === false || is_readable($path) === false) {
         throw new RuntimeException("Durations file is not readable: {$path}");
      }

      $contents = @file_get_contents($path);
      if ($contents === false) {
         throw new RuntimeException("Durations file could not be read: {$path}");
      }

      try {
         $decoded = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
      }
      catch (JsonException $Exception) {
         throw new RuntimeException("Durations file is not valid JSON ({$path}): {$Exception->getMessage()}", previous: $Exception);
      }

      if (
         is_array($decoded) === false
         || ($decoded['version'] ?? null) !== self::VERSION
         || is_array($decoded['durations'] ?? null) === false
      ) {
         throw new RuntimeException("Durations file has an invalid schema: {$path}");
      }

      $Durations = new self();
      foreach ($decoded['durations'] as $directory => $milliseconds) {
         if (
            is_string($directory) === false
            || (is_int($milliseconds) === false && is_float($milliseconds) === false)
            || is_finite((float) $milliseconds) === false
            || $milliseconds < 0
         ) {
            throw new RuntimeException("Durations file contains an invalid entry: {$path}");
         }
         $Durations->record($directory, (float) $milliseconds);
      }

      return $Durations;
   }

   /**
    * Persist the recorded durations atomically as sorted JSON.
    */
   public function write (string $path): void
   {
      if ($path === '' || str_contains($path, "\0")) {
         throw new RuntimeException('Durations output path cannot be empty or contain NUL bytes.');
      }
      if (is_link($path)) {
         throw new RuntimeException("Durations output refuses to overwrite a symlink: {$path}");
      }
      if (is_dir($path)) {
         throw new RuntimeException("Durations output refuses to overwrite a directory: {$path}");
      }
      $directory = dirname($path);
      if (is_dir($directory) === false || is_writable($directory) === false) {
         throw new RuntimeException("Durations output directory is not writable: {$directory}");
      }

      $sorted = $this->entries;
      ksort($sorted);

      try {
         $payload = json_encode(
            [
               'version' => self::VERSION,
               'durations' => $sorted,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
         ) . PHP_EOL;
      }
      catch (JsonException $Exception) {
         throw new RuntimeException("Durations payload could not be encoded: {$Exception->getMessage()}", previous: $Exception);
      }

      $pid = (int) getmypid();
      $suffix = bin2hex(random_bytes(8));
      $temporary = "{$directory}/.bootgly-durations-{$pid}-{$suffix}.tmp";

      // ! Create temp file exclusively with 0600 before writing payload bytes
      $previousMask = umask(0o077);
      try {
         $Handle = @fopen($temporary, 'xb');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         throw new RuntimeException("Durations file could not be created at: {$path}");
      }

      $written = false;
      try {
         $length = strlen($payload);
         $offset = 0;
         while ($offset < $length) {
            $bytes = @fwrite($Handle, substr($payload, $offset));
            if ($bytes === false || $bytes === 0) {
               break;
            }
            $offset += $bytes;
         }
         $written = $offset === $length;
      }
      finally {
         fclose($Handle);
         if ($written === false) {
            @unlink($temporary);
         }
      }

      if ($written === false) {
         throw new RuntimeException("Durations file could not be written to: {$path}");
      }

      @chmod($temporary, 0o600);
      clearstatcache(true, $path);
      $existing = @lstat($path);
      if (is_array($existing)) {
         $type = ((int) $existing['mode']) & 0o170000;
         if ($type === 0o120000 || $type === 0o040000) {
            @unlink($temporary);
            throw new RuntimeException("Durations output refuses to overwrite symlink or directory: {$path}");
         }
      }
      if (@rename($temporary, $path) === false) {
         @unlink($temporary);
         throw new RuntimeException("Durations file could not be moved into place: {$path}");
      }
   }

   /**
    * Strip 7-bit/8-bit ANSI CSI/OSC escape sequences and visibly escape any
    * remaining C0/DEL/C1 control characters from display strings.
    */
   private static function sanitize (string $value): string
   {
      $stripped = (string) preg_replace(
         '/\x1B\[[0-?]*[ -\/]*[@-~]|\x1B\][^\x07\x1B]*(?:\x07|\x1B[\\\\\/])|\xC2\x9B[0-?]*[ -\/]*[@-~]|\xC2\x9D[^\x07\x1B\xC2]*(?:\x07|\x1B[\\\\\/]|\xC2\x9C)/',
         '?',
         mb_scrub($value, 'UTF-8')
      );

      return Controls::escape($stripped);
   }

   /**
    * Normalize a suite directory key (`/` separators, single trailing `/`).
    */
   private static function normalize (string $directory): string
   {
      $trimmed = rtrim(str_replace('\\', '/', $directory), '/');

      return $trimmed === '' ? '' : "{$trimmed}/";
   }
}
