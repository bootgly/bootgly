<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const PHP_OS_FAMILY;
use function basename;
use function bin2hex;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function fopen;
use function fread;
use function fwrite;
use function getcwd;
use function getmypid;
use function in_array;
use function is_array;
use function is_dir;
use function is_link;
use function is_resource;
use function is_string;
use function lstat;
use function mkdir;
use function random_bytes;
use function realpath;
use function rename;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function unlink;
use Closure;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Data\Protobuf\Proto;
use Bootgly\ABI\Data\Protobuf\Proto\AST\Document;
use Bootgly\ABI\Data\Protobuf\Proto\Fault;
use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;
use Bootgly\CLI\Command;
use Bootgly\CLI\UI\Components\Alert;


/**
 * CLI frontend (`bootgly proto`) for Bootgly's pure-PHP proto3 schema parser,
 * resolver, and PHP code generator.
 *
 * Supplies strict canonicalized `--include` path-jails, full-component
 * symlink-safe `--out` path-jails, regular-file (`S_IFREG`) bounded reads,
 * atomic `O_EXCL` sibling-temp-file renames, `--dry-run` previews, and
 * byte-for-byte `--check` drift verification.
 */
class ProtoCommand extends Command
{
   /** POSIX `st_mode` file-type mask. */
   private const int S_IFMT = 0o170000;
   /** POSIX `st_mode` regular-file bit pattern. */
   private const int S_IFREG = 0o100000;

   // * Config
   public int $group = 1;

   // * Data
   public string $name = 'proto';
   public string $description = 'Parse proto3 schemas and generate PHP messages & gRPC stubs';

   /** @var array<string,array<string>> */
   public array $options = [
      // Global options
      'Increase the verbosity of the command' => ['-v', '-vv', '-vvv'],
      'Show help information' => ['--help', '-h'],
      // Local options
      'Output directory for generated PHP files (`generate`)' => ['--out=<dir>'],
      'Include search root for `.proto` imports; repeatable (`generate`, `check`)' => ['--include=<dir>'],
      'Override target PHP namespace (`generate`)' => ['--namespace=<Ns>'],
      'Preview planned file writes without touching disk (`generate`)' => ['--dry-run'],
      'Verify existing files match generated output byte-for-byte (`generate`)' => ['--check'],
   ];


   /**
    * Execute `bootgly proto generate|check <entry.proto> [...options]`.
    *
    * @param array<string> $arguments Positional arguments (`[subcommand, entry.proto]`).
    * @param array<string,bool|int|string> $options Parsed CLI options.
    *
    * @return bool `true` on exit 0, `false` on refusal or drift (exit 1).
    */
   public function run (array $arguments = [], array $options = []): bool
   {
      $subcommand = $arguments[0] ?? '';

      // :
      return match ($subcommand) {
         'generate' => $this->generate($arguments, $options),
         'check' => $this->check($arguments, $options),
         '' => $this->fail('Missing subcommand. Expected `generate` or `check` (see `bootgly proto --help`).'),
         default => $this->fail("Unknown subcommand `{$subcommand}`. Expected `generate` or `check`."),
      };
   }

   /**
    * Parse, resolve, and generate PHP files from a `.proto` entry file.
    *
    * @param array<string> $arguments
    * @param array<string,bool|int|string> $options
    */
   private function generate (array $arguments, array $options): bool
   {
      if ($this->admit(['out', 'include', 'namespace', 'dry-run', 'check'], $options) === false) {
         return false;
      }

      if (count($arguments) < 2) {
         return $this->fail('Missing `<entry.proto>` argument for `bootgly proto generate`.');
      }
      if (count($arguments) > 2) {
         return $this->fail("Unexpected extra argument `{$arguments[2]}` for `bootgly proto generate`.");
      }

      // ? Validate `--out=<dir>`
      if (isSet($options['out']) === false || is_string($options['out']) === false || $options['out'] === '') {
         return $this->fail('Missing required `--out=<dir>` option for `bootgly proto generate`.');
      }
      $outRaw = $options['out'];
      if (str_contains($outRaw, "\0")) {
         return $this->fail('Invalid `--out` path: contains NUL byte.');
      }

      // ? Validate optional `--namespace=<Ns>`
      $namespace = null;
      if (isSet($options['namespace'])) {
         if (is_string($options['namespace']) === false || $options['namespace'] === '') {
            return $this->fail('Option `--namespace=<Ns>` requires a non-empty PHP namespace.');
         }
         $namespace = $options['namespace'];
      }

      // ? Validate `--dry-run` / `--check` flags (mutually exclusive)
      if (isSet($options['dry-run']) && $options['dry-run'] !== true) {
         return $this->fail('Option `--dry-run` does not accept a value.');
      }
      if (isSet($options['check']) && $options['check'] !== true) {
         return $this->fail('Option `--check` does not accept a value.');
      }
      $dryRun = isSet($options['dry-run']);
      $checkOnly = isSet($options['check']);
      if ($dryRun && $checkOnly) {
         return $this->fail('Options `--dry-run` and `--check` cannot be combined.');
      }

      // @ Load, parse, resolve, and generate in memory
      $Documents = $this->resolve($arguments[1], $options);
      if ($Documents === null) {
         return false;
      }

      try {
         $files = Proto::generate($Documents, $namespace);
      }
      catch (Fault $Fault) {
         return $this->fail($Fault->getMessage());
      }

      if ($checkOnly) {
         return $this->compare($outRaw, $files);
      }
      if ($dryRun) {
         return $this->preview($outRaw, $files);
      }

      // :
      return $this->commit($outRaw, $files);
   }

   /**
    * Parse and resolve a `.proto` entry file without writing any output.
    *
    * @param array<string> $arguments
    * @param array<string,bool|int|string> $options
    */
   private function check (array $arguments, array $options): bool
   {
      if ($this->admit(['include'], $options) === false) {
         return false;
      }

      if (count($arguments) < 2) {
         return $this->fail('Missing `<entry.proto>` argument for `bootgly proto check`.');
      }
      if (count($arguments) > 2) {
         return $this->fail("Unexpected extra argument `{$arguments[2]}` for `bootgly proto check`.");
      }

      $Documents = $this->resolve($arguments[1], $options);
      if ($Documents === null) {
         return false;
      }

      $count = count($Documents);
      $Output = CLI->Terminal->Output;
      $Output->render("@#green:OK@; — validated {$count} proto3 schema file(s).@.;");

      // :
      return true;
   }

   /**
    * Resolve entry file and canonical `--include` roots, then run `Proto::resolve()`.
    *
    * @param string $entryRaw User-supplied entry `.proto` path.
    * @param array<string,bool|int|string> $options Parsed CLI options.
    *
    * @return null|array<string,Document>
    */
   private function resolve (string $entryRaw, array $options): null|array
   {
      if ($entryRaw === '' || str_contains($entryRaw, "\0")) {
         $this->fail('Invalid entry `.proto` path.');

         return null;
      }

      $entryReal = $this->walk($entryRaw, $entryRaw);
      if ($entryReal === null) {
         return null;
      }

      // @ Collect and canonicalize `--include` roots
      $includeRaws = $this->collect($options);
      if ($includeRaws === null) {
         return null;
      }

      /** @var list<string> $roots */
      $roots = [];
      if ($includeRaws === []) {
         $roots[] = dirname($entryReal);
      }
      else {
         foreach ($includeRaws as $incRaw) {
            if ($incRaw === '' || str_contains($incRaw, "\0")) {
               $this->fail('Option `--include=<dir>` requires a non-empty directory path.');

               return null;
            }
            $incPath = $this->locate($incRaw);
            $incReal = realpath($incPath);
            if ($incReal === false || is_dir($incReal) === false) {
               $this->fail("Include directory not found: `{$incRaw}`.");

               return null;
            }
            $roots[] = $incReal;
         }
      }

      // @ Compute canonical relative entry key without off-by-one on `--include=/` or out-of-root basename collision
      $entryKey = null;
      foreach ($roots as $root) {
         $prefix = rtrim($root, '/') . '/';
         if (str_starts_with($entryReal, $prefix)) {
            $entryKey = substr($entryReal, strlen($prefix));
            break;
         }
      }

      if ($entryKey === null) {
         $entryKey = $this->dedupe($entryReal, $roots);
      }

      $Loader = $this->jail($entryKey, $entryReal, $roots);

      try {
         return Proto::resolve($entryKey, $Loader);
      }
      catch (Fault $Fault) {
         $this->fail($Fault->getMessage());

         return null;
      }
   }

   /**
    * Walk EVERY component of an entry `.proto` path (handling `.`, `//`, and
    * `..` over existing non-symlink directories) and refuse any symlinked
    * ancestor directory or symlinked/non-regular leaf file.
    */
   private function walk (string $rawPath, string $label): null|string
   {
      if ($rawPath === '' || str_contains($rawPath, "\0") || $rawPath[strlen($rawPath) - 1] === '/') {
         $this->fail("Invalid entry `.proto` path: `{$label}`.");

         return null;
      }

      if (str_starts_with($rawPath, '/')) {
         $cursor = '/';
         $segments = explode('/', substr($rawPath, 1));
      }
      else {
         $cwd = getcwd();
         $cwdReal = $cwd !== false ? (realpath($cwd) ?: $cwd) : '/';
         $cursor = rtrim($cwdReal, '/') ?: '/';
         $segments = explode('/', $rawPath);
      }

      $total = count($segments);
      foreach ($segments as $idx => $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if (is_dir($cursor) === false || is_link($cursor)) {
               $this->fail("Cannot traverse `..` from invalid directory `{$cursor}` in entry path `{$label}`.");

               return null;
            }
            $cursor = dirname($cursor);
            continue;
         }

         $cursor = ($cursor === '/' ? '' : $cursor) . "/{$segment}";
         $hasMore = $idx < $total - 1;
         $isDarwinRoot = $hasMore
            && PHP_OS_FAMILY === 'Darwin'
            && ($cursor === '/var' || $cursor === '/tmp')
            && realpath($cursor) === "/private{$cursor}";
         if ($isDarwinRoot) {
            $cursor = "/private{$cursor}";
            continue;
         }

         if (is_link($cursor)) {
            $this->fail("Refused symlink in entry `.proto` path: `{$label}`.");

            return null;
         }
      }

      if ($cursor === '/' || file_exists($cursor) === false) {
         $this->fail("Proto entry file not found: `{$label}`.");

         return null;
      }

      $stat = $this->inspect($cursor);
      if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
         $this->fail("Proto entry path is not a regular file: `{$label}`.");

         return null;
      }

      $real = realpath($cursor);
      if ($real === false) {
         $this->fail("Proto entry file not found: `{$label}`.");

         return null;
      }

      // :
      return $real;
   }

   /**
    * Pick a collision-free synthetic relative entry key for an out-of-root
    * entry file without ever exposing host parent directories in `// source:`.
    *
    * @param list<string> $roots
    */
   private function dedupe (string $entryReal, array $roots): string
   {
      $base = basename($entryReal);
      $candidate = $base;
      $counter = 1;

      while (true) {
         $collides = false;
         foreach ($roots as $root) {
            $probe = rtrim($root, '/') . "/{$candidate}";
            if (file_exists($probe) || is_link($probe)) {
               $collides = true;
               break;
            }
         }
         if ($collides === false) {
            return $candidate;
         }

         $candidate = $counter === 1
            ? "__entry__/{$base}"
            : "__entry_{$counter}__/{$base}";
         $counter++;
      }
   }

   /**
    * Extract all `--include=<dir>` values, preserving repeatable `--include`
    * flags placed either before or after `proto` in CLI `$_SERVER['argv']`.
    *
    * @param array<string,bool|int|string> $options
    *
    * @return null|list<string> `null` on invalid option syntax.
    */
   private function collect (array $options): null|array
   {
      if (isSet($options['include']) === false) {
         return [];
      }

      if (is_string($options['include']) === false || $options['include'] === '') {
         $this->fail('Option `--include=<dir>` requires a non-empty directory path.');

         return null;
      }

      /** @var array<int,mixed> $argv */
      $argv = (array) ($_SERVER['argv'] ?? []);
      $hasProto = in_array('proto', $argv, true);
      /** @var list<string> $fromArgv */
      $fromArgv = [];

      if ($hasProto) {
         foreach ($argv as $idx => $arg) {
            if ($idx === 0 || is_string($arg) === false) {
               continue;
            }
            if ($arg === '--include') {
               $this->fail('Option `--include=<dir>` requires a non-empty directory path.');

               return null;
            }
            if (str_starts_with($arg, '--include=')) {
               $val = substr($arg, 10);
               if ($val === '') {
                  $this->fail('Option `--include=<dir>` requires a non-empty directory path.');

                  return null;
               }
               $fromArgv[] = $val;
            }
         }
      }

      if (
         $fromArgv !== []
         && $fromArgv[count($fromArgv) - 1] === $options['include']
      ) {
         return $fromArgv;
      }

      // :
      return [$options['include']];
   }

   /**
    * Build a strict path-jailed reader closure enforcing canonical `--include`
    * containment, symlink rejection, and regular-file bounded reads.
    *
    * @param list<string> $roots Canonicalized include directories.
    *
    * @return Closure(string):string
    */
   private function jail (string $entryKey, string $entryReal, array $roots): Closure
   {
      // :
      return function (string $importPath) use ($entryKey, $entryReal, $roots): string {
         if ($importPath === $entryKey) {
            return $this->read($entryReal, $importPath);
         }

         foreach ($roots as $root) {
            $candidate = rtrim($root, '/') . "/{$importPath}";
            if (file_exists($candidate) === false && is_link($candidate) === false) {
               continue;
            }

            if ($this->traverse($root, $importPath) === false) {
               throw new Fault(
                  Kinds::PathEscape,
                  "Import '{$importPath}' traverses a symlink inside include root.",
                  $importPath,
               );
            }

            $resolved = realpath($candidate);
            if ($resolved === false || $this->contain($root, $resolved) === false) {
               throw new Fault(
                  Kinds::PathEscape,
                  "Import '{$importPath}' escapes declared include root.",
                  $importPath,
               );
            }

            $stat = $this->inspect($resolved);
            if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
               throw new Fault(
                  Kinds::ImportNotFound,
                  "Import '{$importPath}' is not a regular file.",
                  $importPath,
               );
            }

            return $this->read($resolved, $importPath);
         }

         throw new Fault(
            Kinds::ImportNotFound,
            "Import '{$importPath}' not found in include paths.",
            $importPath,
         );
      };
   }

   /**
    * Verify that no path segment of `$relativePath` under `$root` is a symlink.
    */
   private function traverse (string $root, string $relativePath): bool
   {
      $cursor = rtrim($root, '/');
      foreach (explode('/', $relativePath) as $segment) {
         if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
         }
         $cursor .= "/{$segment}";
         if (is_link($cursor)) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Read a validated regular `.proto` file with strict `S_IFREG` and
    * `Proto::MAX_BYTES` bounded streaming (never hangs on FIFOs/devices).
    */
   private function read (string $realPath, string $label): string
   {
      $stat = $this->inspect($realPath);
      if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
         throw new Fault(
            Kinds::ImportNotFound,
            "Proto file '{$label}' is not a regular file.",
            $label,
         );
      }

      $size = $stat['size'];
      if ($size > Proto::MAX_BYTES) {
         throw new Fault(
            Kinds::SizeExceeded,
            "Proto file '{$label}' ({$size} bytes) exceeds limit of " . Proto::MAX_BYTES . ' bytes.',
            $label,
         );
      }

      $data = $this->load($realPath, Proto::MAX_BYTES);
      if ($data === null) {
         throw new Fault(
            Kinds::ImportNotFound,
            "Unable to read proto file '{$label}'.",
            $label,
         );
      }
      if (strlen($data) > Proto::MAX_BYTES) {
         throw new Fault(
            Kinds::SizeExceeded,
            "Proto file '{$label}' exceeds limit of " . Proto::MAX_BYTES . ' bytes.',
            $label,
         );
      }

      // :
      return $data;
   }

   /**
    * Preview planned file operations (`--dry-run`) without touching disk.
    *
    * @param array<string,string> $files
    */
   private function preview (string $outRaw, array $files): bool
   {
      $cleanOut = $this->screen($outRaw, $files, createRoot: false);
      if ($cleanOut === null) {
         return false;
      }

      $Output = CLI->Terminal->Output;
      $created = 0;
      $updated = 0;
      $unchanged = 0;

      foreach ($files as $relPath => $content) {
         $full = "{$cleanOut}/{$relPath}";
         if (file_exists($full) === false) {
            $Output->render('  @#green:create@;    ' . $this->clean($relPath) . '@.;');
            $created++;
         }
         else if ($this->match($full, $content)) {
            $Output->render('  @#black:unchanged@; ' . $this->clean($relPath) . '@.;');
            $unchanged++;
         }
         else {
            $Output->render('  @#yellow:update@;    ' . $this->clean($relPath) . '@.;');
            $updated++;
         }
      }

      $Output->render("Dry run: {$created} create, {$updated} update, {$unchanged} unchanged.@.;");

      // :
      return true;
   }

   /**
    * Compare generated PHP files byte-for-byte against existing files in
    * `--out` (`--check`) without modifying disk.
    *
    * @param array<string,string> $files
    */
   private function compare (string $outRaw, array $files): bool
   {
      $cleanOut = $this->screen($outRaw, $files, createRoot: false);
      if ($cleanOut === null) {
         return false;
      }

      $Output = CLI->Terminal->Output;
      $missing = 0;
      $drifted = 0;

      foreach ($files as $relPath => $content) {
         $full = "{$cleanOut}/{$relPath}";
         if (file_exists($full) === false) {
            $Output->render('  @#red:missing@; ' . $this->clean($relPath) . '@.;');
            $missing++;
            continue;
         }
         if ($this->match($full, $content) === false) {
            $Output->render('  @#red:drift@;   ' . $this->clean($relPath) . '@.;');
            $drifted++;
         }
      }

      if ($missing > 0 || $drifted > 0) {
         $Output->render("@#red:Check failed:@; {$missing} missing, {$drifted} drifted.@.;");

         return false;
      }

      $total = count($files);
      $Output->render("@#green:OK@; — {$total} generated file(s) up to date.@.;");

      // :
      return true;
   }

   /**
    * Atomically write all generated files into `$outRaw` after full
    * two-phase symlink, regular-file, and containment preflight verification.
    *
    * @param array<string,string> $files
    */
   private function commit (string $outRaw, array $files): bool
   {
      // @ Phase 1: verify `--out` path and EVERY planned file/directory BEFORE touching disk
      $cleanOut = $this->screen($outRaw, $files, createRoot: true);
      if ($cleanOut === null) {
         return false;
      }

      $outReal = realpath($cleanOut);
      if ($outReal === false || is_dir($outReal) === false) {
         return $this->fail("Unable to resolve output directory `{$outRaw}`.");
      }

      $Output = CLI->Terminal->Output;
      $created = 0;
      $updated = 0;
      $unchanged = 0;

      // @ Phase 2: TOCTOU-hardened atomic `O_EXCL` sibling-temp-file writes
      foreach ($files as $relPath => $content) {
         $parentRel = dirname($relPath);
         $parent = $parentRel === '.' ? $outReal : "{$outReal}/{$parentRel}";

         if ($this->ensure($outReal, $parentRel) === false) {
            return $this->fail("Failed to prepare output directory for `{$relPath}`.");
         }

         $parentReal = realpath($parent);
         if ($parentReal === false || ($parentReal !== $outReal && $this->contain($outReal, $parentReal) === false)) {
            return $this->fail("Refused write outside `--out` directory for `{$relPath}`.");
         }

         $target = "{$parentReal}/" . basename($relPath);
         clearstatcache(true, $target);
         if (is_link($target)) {
            return $this->fail("Refused to overwrite symlink inside `--out`: `{$relPath}`.");
         }

         $existed = file_exists($target);
         if ($existed) {
            $stat = $this->inspect($target);
            if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
               return $this->fail("Refused to overwrite non-regular file inside `--out`: `{$relPath}`.");
            }
            if ($this->match($target, $content)) {
               $unchanged++;
               continue;
            }
         }

         $tmp = "{$parentReal}/.bootgly-proto-" . ((int) getmypid()) . '-' . bin2hex(random_bytes(6)) . '.tmp';
         $handle = null;
         try {
            $handle = @fopen($tmp, 'xb');
            if (is_resource($handle) === false) {
               return $this->fail("Failed to create temporary file for `{$relPath}`.");
            }

            $totalBytes = strlen($content);
            $offset = 0;
            while ($offset < $totalBytes) {
               $chunk = fwrite($handle, substr($content, $offset));
               if ($chunk === false || $chunk === 0) {
                  fclose($handle);
                  $handle = null;
                  @unlink($tmp);

                  return $this->fail("Incomplete write for `{$relPath}`.");
               }
               $offset += $chunk;
            }

            fclose($handle);
            $handle = null;

            clearstatcache(true, $target);
            if (is_link($target)) {
               @unlink($tmp);

               return $this->fail("Refused to overwrite symlink inside `--out`: `{$relPath}`.");
            }

            if (@rename($tmp, $target) === false) {
               @unlink($tmp);

               return $this->fail("Atomic rename failed for `{$relPath}`.");
            }
         }
         catch (Throwable $Error) {
            if (is_resource($handle)) {
               @fclose($handle);
            }
            @unlink($tmp);

            return $this->fail("Failed to write `{$relPath}`: {$Error->getMessage()}");
         }

         if ($existed) {
            $updated++;
         }
         else {
            $created++;
         }
      }

      $total = count($files);
      $Output->render("@#green:Generated {$total} file(s)@; ({$created} created, {$updated} updated, {$unchanged} unchanged).@.;");

      // :
      return true;
   }

   /**
    * Create intermediate subdirectories under `$outReal` one segment at a time,
    * refusing symlinks and catching filesystem errors cleanly.
    */
   private function ensure (string $outReal, string $parentRel): bool
   {
      if ($parentRel === '' || $parentRel === '.') {
         return true;
      }

      $cursor = $outReal;
      foreach (explode('/', $parentRel) as $segment) {
         if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
         }
         $cursor .= "/{$segment}";
         clearstatcache(true, $cursor);
         if (is_link($cursor)) {
            return false;
         }
         if (is_dir($cursor)) {
            continue;
         }
         if (file_exists($cursor)) {
            return false;
         }
         try {
            if (@mkdir($cursor, 0o775) === false && is_dir($cursor) === false) {
               return false;
            }
         }
         catch (Throwable) {
            return false;
         }
         clearstatcache(true, $cursor);
         if (is_link($cursor) || is_dir($cursor) === false) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Preflight-validate EVERY path component of `--out` (including `.`, `..`,
    * existing symlinks, non-directory ancestors, and regular-file targets)
    * before `--dry-run`, `--check`, or `commit()`.
    *
    * @param array<string,string> $files
    *
    * @return null|string Canonical/normalized `--out` path on success, or `null` on refusal.
    */
   private function screen (string $outRaw, array $files, bool $createRoot): null|string
   {
      $trimmedRaw = rtrim($outRaw, '/');
      if ($trimmedRaw === '') {
         $this->fail('Refused to use filesystem root as `--out`.');

         return null;
      }

      $cwd = getcwd();
      $cwdReal = $cwd !== false ? (realpath($cwd) ?: $cwd) : '/';

      // @ Walk EVERY component of `--out` rejecting symlinks, non-directory intermediates, and `..` over missing dirs
      if (str_starts_with($outRaw, '/')) {
         $cursor = '/';
         $segments = explode('/', substr($outRaw, 1));
      }
      else {
         $cursor = rtrim($cwdReal, '/') ?: '/';
         $segments = explode('/', $outRaw);
      }

      $totalSegments = count($segments);
      foreach ($segments as $segIdx => $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if (is_dir($cursor) === false || is_link($cursor)) {
               $this->fail("Cannot traverse `..` from non-existent or non-directory path `{$cursor}` in `--out`.");

               return null;
            }
            $cursor = dirname($cursor);
            continue;
         }

         $cursor = ($cursor === '/' ? '' : $cursor) . "/{$segment}";

         // ? Only exempt macOS canonical `/var` and `/tmp` intermediate ancestors, never `TMPDIR`/`$cwd`/user symlinks
         $hasMore = $segIdx < $totalSegments - 1;
         $isDarwinRoot = $hasMore
            && PHP_OS_FAMILY === 'Darwin'
            && ($cursor === '/var' || $cursor === '/tmp')
            && realpath($cursor) === "/private{$cursor}";
         if ($isDarwinRoot) {
            $cursor = "/private{$cursor}";
            continue;
         }

         if (is_link($cursor)) {
            $this->fail("Refused symlink in `--out` path: `{$outRaw}`.");

            return null;
         }
         if (file_exists($cursor) && is_dir($cursor) === false) {
            $this->fail("Output path component exists and is not a directory: `{$cursor}`.");

            return null;
         }
      }

      if ($cursor === '/') {
         $this->fail('Refused to use filesystem root as `--out`.');

         return null;
      }

      // ? Verify nearest existing ancestor is a real directory (not a symlink or file) BEFORE `--dry-run`/`--check`
      $probe = $cursor;
      while ($probe !== '/' && file_exists($probe) === false) {
         if (is_link($probe)) {
            $this->fail("Refused broken symlink in `--out` path: `{$probe}`.");

            return null;
         }
         $next = dirname($probe);
         if ($next === $probe) {
            break;
         }
         $probe = $next;
      }
      if (is_link($probe) || is_dir($probe) === false) {
         $this->fail("Output ancestor is not a valid directory: `{$probe}`.");

         return null;
      }

      if (file_exists($cursor) === false) {
         if ($createRoot) {
            $probeReal = realpath($probe);
            $probePrefix = rtrim($probe, '/') . '/';
            $tailRel = substr($cursor, strlen($probePrefix));
            if ($probeReal === false || $this->ensure($probeReal, $tailRel) === false) {
               $this->fail("Failed to create `--out` directory: `{$outRaw}`.");

               return null;
            }
            clearstatcache(true, $cursor);
            if (is_link($cursor) || is_dir($cursor) === false) {
               $this->fail("Refused symlinked `--out` directory: `{$outRaw}`.");

               return null;
            }
         }
         else {
            // @ Directory does not exist yet (`--dry-run` / `--check`): validate relative paths only
            foreach ($files as $relPath => $_) {
               if ($relPath === '' || $relPath[0] === '/' || str_contains($relPath, '..') || str_contains($relPath, '\\')) {
                  $this->fail("Refused unsafe generated relative path `{$relPath}`.");

                  return null;
               }
            }

            return $cursor;
         }
      }

      $outReal = realpath($cursor);
      if ($outReal === false || is_dir($outReal) === false) {
         $this->fail("Unable to resolve `--out` directory: `{$outRaw}`.");

         return null;
      }

      // @@ Validate every generated relative path and every existing segment beneath `$outReal`
      foreach ($files as $relPath => $_) {
         if ($relPath === '' || $relPath[0] === '/' || str_contains($relPath, '..') || str_contains($relPath, '\\')) {
            $this->fail("Refused unsafe generated relative path `{$relPath}`.");

            return null;
         }

         $parts = explode('/', $relPath);
         $lastIdx = count($parts) - 1;
         $walk = $outReal;

         foreach ($parts as $idx => $part) {
            if ($part === '' || $part === '.' || $part === '..') {
               $this->fail("Refused unsafe generated relative path `{$relPath}`.");

               return null;
            }

            $walk .= "/{$part}";

            if (is_link($walk)) {
               $this->fail("Refused symlink inside `--out`: `{$relPath}`.");

               return null;
            }

            if ($idx < $lastIdx) {
               if (file_exists($walk) && is_dir($walk) === false) {
                  $this->fail("Non-directory blocks generated path `{$relPath}`.");

                  return null;
               }
               if (is_dir($walk)) {
                  $realDir = realpath($walk);
                  if ($realDir === false || $this->contain($outReal, $realDir) === false) {
                     $this->fail("Directory escapes `--out` root for `{$relPath}`.");

                     return null;
                  }
               }
            }
            else if (file_exists($walk)) {
               if (is_dir($walk)) {
                  $this->fail("Directory exists at target file path `{$relPath}`.");

                  return null;
               }
               $stat = $this->inspect($walk);
               if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
                  $this->fail("Non-regular file exists at target path `{$relPath}`.");

                  return null;
               }
               $realFile = realpath($walk);
               if ($realFile === false || $this->contain($outReal, $realFile) === false) {
                  $this->fail("Target file escapes `--out` root for `{$relPath}`.");

                  return null;
               }
            }
         }
      }

      // :
      return $outReal;
   }

   /**
    * Compare an existing regular file byte-for-byte against `$expected` using
    * bounded reads (size-prefiltered so huge files or FIFOs never hang/OOM).
    */
   private function match (string $path, string $expected): bool
   {
      $stat = $this->inspect($path);
      if ($stat === null || ($stat['mode'] & self::S_IFMT) !== self::S_IFREG) {
         return false;
      }

      $expectedLen = strlen($expected);
      if ($stat['size'] !== $expectedLen) {
         return false;
      }

      $actual = $this->load($path, $expectedLen);

      // :
      return $actual === $expected;
   }

   /**
    * Bounded streaming read up to `$limit + 1` bytes from a verified regular file.
    */
   private function load (string $path, int $limit): null|string
   {
      $handle = null;
      try {
         $handle = @fopen($path, 'rb');
         if (is_resource($handle) === false) {
            return null;
         }

         $buf = '';
         $remaining = $limit + 1;
         while ($remaining > 0 && feof($handle) === false) {
            $chunk = fread($handle, $remaining);
            if ($chunk === false) {
               return null;
            }
            if ($chunk === '') {
               break;
            }
            $buf .= $chunk;
            $remaining -= strlen($chunk);
         }

         return $buf;
      }
      catch (Throwable) {
         return null;
      }
      finally {
         if (is_resource($handle)) {
            @fclose($handle);
         }
      }
   }

   /**
    * Safely stat a path with `lstat()`, returning `[mode, size]` or `null`.
    *
    * @return null|array{mode:int,size:int}
    */
   private function inspect (string $path): null|array
   {
      try {
         $stat = @lstat($path);
         if (is_array($stat) === false) {
            return null;
         }

         return [
            'mode' => (int) $stat['mode'],
            'size' => (int) $stat['size'],
         ];
      }
      catch (Throwable) {
         return null;
      }
   }

   /**
    * Resolve a user-supplied filesystem path against the current working directory.
    */
   private function locate (string $path): string
   {
      if (str_starts_with($path, '/')) {
         return $path;
      }

      $cwd = getcwd();

      // :
      return $cwd !== false ? "{$cwd}/{$path}" : $path;
   }

   /**
    * Report whether canonical path `$target` lies strictly inside canonical `$root`.
    */
   private function contain (string $root, string $target): bool
   {
      $prefix = rtrim($root, '/') . '/';

      // :
      return str_starts_with($target, $prefix);
   }

   /**
    * Render a failure alert and return `false`.
    */
   private function fail (string $message): false
   {
      $Output = CLI->Terminal->Output;

      $Alert = new Alert($Output);
      $Alert->Type::Failure->set();
      $Alert->message = $this->clean($message);
      $Alert->render();

      // :
      return false;
   }
}
