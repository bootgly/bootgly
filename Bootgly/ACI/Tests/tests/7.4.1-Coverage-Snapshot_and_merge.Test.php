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


use const DIRECTORY_SEPARATOR;
use function basename;
use function clearstatcache;
use function file_put_contents;
use function fileperms;
use function is_file;
use function mkdir;
use function rmdir;
use function str_contains;
use function symlink;
use function unlink;
use Generator;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use Bootgly\ACI\Tests\Coverage\Driver;
use Bootgly\ACI\Tests\Coverage\Drivers\Nothing;
use Bootgly\ACI\Tests\Coverage\Gate;
use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Coverage Snapshot: capture, atomic write/read, union merge, rebasing, security guards, and Coverage::load() parity',

   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('coverage-snapshot');
      $outside = Temporaries::reserve('coverage-outside');
      $fileA = "{$directory}/Alpha.php";
      $fileB = "{$directory}/Beta.php";
      $outsideFile = "{$outside}/Secret.php";
      $symlinkEscape = "{$directory}/Escape.php";
      $dirOnlySub = "{$directory}/dir_only_match";
      file_put_contents($fileA, "<?php\n\$a = 1;\n\$b = 2;\n\$c = 3;\n");
      file_put_contents($fileB, "<?php\n\$x = 10;\n\$y = 20;\n");
      file_put_contents($outsideFile, "<?php\n\$secret = 42;\n");
      @mkdir($dirOnlySub, 0o700);
      @symlink($outsideFile, $symlinkEscape);

      $realA = Snapshot::normalize($fileA);
      $realB = Snapshot::normalize($fileB);
      $realOutside = Snapshot::normalize($outsideFile);
      $snap1Path = "{$directory}/shard-1.cov.json";
      $snap2Path = "{$directory}/shard-2.cov.json";
      $remotePath = "{$directory}/remote.cov.json";
      $nulJsonPath = "{$directory}/nul.cov.json";

      try {
         // @ 1) Snapshot write/read roundtrip (including base & 0600 perms) and union merge semantics
         $First = new Snapshot(
            driver: 'pcov',
            hits: [
               $fileA => [2 => 1, 3 => 0, 4 => 0],
               "{$directory}/./Alpha.php" => [3 => 1],
            ],
            included: [$fileA],
            base: $directory
         );
         $Second = new Snapshot(
            driver: 'pcov',
            hits: [
               $fileA => [2 => 0, 4 => 1],
               $fileB => [2 => 1, 3 => 0],
            ],
            included: [$fileB],
            base: $directory
         );

         $First->write($snap1Path);
         $Second->write($snap2Path);

         clearstatcache(true, $snap1Path);
         $modeOk = DIRECTORY_SEPARATOR === '\\' || ((fileperms($snap1Path) & 0o777) === 0o600);

         $Loaded1 = Snapshot::read($snap1Path);
         $Loaded2 = Snapshot::read($snap2Path);

         yield (new Assertion(description: 'write/read roundtrip preserves driver, base, hits, included files, and 0600 mode'))
            ->expect(
               $Loaded1->driver === 'pcov'
               && $Loaded1->base === Snapshot::normalize($directory)
               && $Loaded1->hits === [$realA => [2 => 1, 3 => 1, 4 => 0]]
               && $Loaded1->included === [$realA]
               && $modeOk
            )
            ->to->be(true)
            ->assert();

         // @ Resolve glob and CSV specifications
         $resolvedGlob = Snapshot::resolve("{$directory}/shard-*.cov.json");
         $resolvedCsv = Snapshot::resolve("{$snap2Path}, {$snap1Path}");
         yield (new Assertion(description: 'Snapshot::resolve() expands glob and comma-separated specs deterministically'))
            ->expect(
               $resolvedGlob === [Snapshot::normalize($snap1Path), Snapshot::normalize($snap2Path)]
               && $resolvedCsv === [Snapshot::normalize($snap1Path), Snapshot::normalize($snap2Path)]
            )
            ->to->be(true)
            ->assert();

         // @ Union merge keeps max hit state per line across shards (and handles non-zero-indexed arrays with both explicit & default $base)
         $Merged = Snapshot::merge([1 => $Loaded1, 4 => $Loaded2], $directory);
         $MergedDefaultBase = Snapshot::merge([1 => $Loaded1, 4 => $Loaded2]);
         yield (new Assertion(description: 'Snapshot::merge() unions hit maps with max hit state per line and preserves default base on non-zero-indexed arrays'))
            ->expect(
               $Merged->hits === [
                  $realA => [2 => 1, 3 => 1, 4 => 1],
                  $realB => [2 => 1, 3 => 0],
               ]
               && $MergedDefaultBase->base === $Loaded1->base
               && $MergedDefaultBase->hits === $Merged->hits
            )
            ->to->be(true)
            ->assert();

         yield (new Assertion(description: 'Snapshot::merge() preserves matching driver and unions included list'))
            ->expect($Merged->driver === 'pcov' && $Merged->included === [$realA, $realB])
            ->to->be(true)
            ->assert();

         // @ 2) Cross-runner path rebasing roundtrip (hits AND included) + traversal/symlink refusal
         $Remote = new Snapshot(
            driver: 'pcov',
            hits: ['/remote/runner/Alpha.php' => [2 => 1, 3 => 0]],
            included: ['/remote/runner/Alpha.php'],
            base: '/remote/runner'
         );
         $Remote->write($remotePath);
         $RemoteLoaded = Snapshot::read($remotePath);
         $Rebased = Snapshot::merge([$RemoteLoaded], $directory);

         yield (new Assertion(description: 'Snapshot::merge() rebases both hits and included paths from disk-roundtripped remote snapshots'))
            ->expect(
               $RemoteLoaded->base === '/remote/runner'
               && isset($Rebased->hits[$realA])
               && $Rebased->hits[$realA] === [2 => 1, 3 => 0]
               && $Rebased->included === [$realA]
            )
            ->to->be(true)
            ->assert();

         $outsideBase = basename($outside);
         $traversalPath = "/remote/runner/../{$outsideBase}/Secret.php";
         $Traversal = new Snapshot(
            driver: 'pcov',
            hits: [
               $traversalPath => [2 => 1],
               '/remote/runner/Escape.php' => [2 => 1],
            ],
            included: [$traversalPath, '/remote/runner/Escape.php'],
            base: '/remote/runner'
         );
         $SafeMerged = Snapshot::merge([$Traversal], $directory);

         yield (new Assertion(description: 'Snapshot::rebase() refuses .. traversal and symlink escapes outside target base'))
            ->expect(
               isset($SafeMerged->hits[$realOutside]) === false
               && isset($SafeMerged->hits[Snapshot::normalize($symlinkEscape)]) === false
               && isset($SafeMerged->hits[$traversalPath])
               && isset($SafeMerged->hits['/remote/runner/Escape.php'])
            )
            ->to->be(true)
            ->assert();

         // @ 3) Driver compatibility matrix & argument validation
         $MixedExt = Snapshot::merge([
            new Snapshot(driver: 'pcov', hits: [$realA => [2 => 1]]),
            new Snapshot(driver: 'xdebug', hits: [$realA => [3 => 1]]),
         ]);
         yield (new Assertion(description: 'merging pcov and xdebug produces mixed driver'))
            ->expect($MixedExt->driver)
            ->to->be('mixed')
            ->assert();

         $WithNothing = Snapshot::merge([
            new Snapshot(driver: 'nothing', hits: []),
            new Snapshot(driver: 'pcov', hits: [$realA => [2 => 1]]),
         ]);
         yield (new Assertion(description: 'merging nothing with pcov keeps pcov driver'))
            ->expect($WithNothing->driver)
            ->to->be('pcov')
            ->assert();

         $incompatibleRejected = false;
         try {
            Snapshot::merge([
               new Snapshot(driver: 'native', hits: [$realA => [2 => 1]]),
               new Snapshot(driver: 'pcov', hits: [$realA => [3 => 1]]),
            ]);
         }
         catch (InvalidArgumentException) {
            $incompatibleRejected = true;
         }
         $emptyMergeRejected = false;
         try {
            Snapshot::merge([]);
         }
         catch (InvalidArgumentException) {
            $emptyMergeRejected = true;
         }
         $unknownDriverRejected = false;
         try {
            new Snapshot(driver: 'bogus', hits: []);
         }
         catch (InvalidArgumentException) {
            $unknownDriverRejected = true;
         }
         $nulConstructRejected = false;
         try {
            new Snapshot(driver: 'pcov', hits: ["{$directory}/bad\0.php" => [2 => 1]]);
         }
         catch (InvalidArgumentException) {
            $nulConstructRejected = true;
         }
         yield (new Assertion(description: 'Snapshot refuses incompatible drivers, empty merge, unknown driver, and NUL-byte paths'))
            ->expect(
               $incompatibleRejected
               && $emptyMergeRejected
               && $unknownDriverRejected
               && $nulConstructRejected
            )
            ->to->be(true)
            ->assert();

         // @ 4) Coverage::load() parity with single-process Coverage::stop() + Gate + Native unmeasured detection
         $CombinedDriver = new class ($realA, $realB) extends Driver {
            // * Data
            private string $a;
            private string $b;


            public function __construct (string $a, string $b)
            {
               $this->a = $a;
               $this->b = $b;
            }

            public function collect (): array
            {
               return [
                  $this->a => [2 => 1, 3 => 1, 4 => 1],
                  $this->b => [2 => 1, 3 => 0],
               ];
            }
         };

         $Serial = new Coverage($CombinedDriver);
         $Serial->includes = [$directory];
         $Serial->start();
         $Serial->stop();

         $FromSnapshot = new Coverage(new Nothing());
         $FromSnapshot->includes = [$directory];
         $FromSnapshot->load($Merged);

         $GateSerial = new Gate(floor: 80.0);
         $GateMerged = new Gate(floor: 80.0);
         $serialPassed = $GateSerial->check($Serial->data);
         $mergedPassed = $GateMerged->check($FromSnapshot->data);

         yield (new Assertion(description: 'Coverage::load() produces identical data, text report, and gate metrics to serial stop()'))
            ->expect(
               $FromSnapshot->data === $Serial->data
               && $FromSnapshot->report('text') === $Serial->report('text')
               && $serialPassed === true
               && $mergedPassed === true
               && $GateMerged->covered === $GateSerial->covered
               && $GateMerged->statements === $GateSerial->statements
            )
            ->to->be(true)
            ->assert();

         // @ Native snapshot loaded onto Coverage(new Nothing()) still populates $unmeasured
         $NativeSnap = new Snapshot(
            driver: 'native',
            hits: [],
            included: [$realA],
            base: $directory
         );
         $FromNative = new Coverage(new Nothing());
         $FromNative->includes = [$directory];
         $FromNative->load($NativeSnap);

         yield (new Assertion(description: 'Coverage::load() marks unmeasured Native files even when Coverage wraps Nothing driver'))
            ->expect($FromNative->unmeasured)
            ->to->be([$realA])
            ->assert();

         // @ 5) Export helper and strict corruption/symlink/directory/glob/NUL refusals
         $preStopRejected = false;
         try {
            (new Coverage(new Nothing()))->export("{$directory}/prestop.cov.json");
         }
         catch (LogicException) {
            $preStopRejected = true;
         }

         $exportedPath = "{$directory}/exported.cov.json";
         $Serial->export($exportedPath);
         yield (new Assertion(description: 'Coverage::export() refuses calls before stop()/load() and writes a readable snapshot afterwards'))
            ->expect($preStopRejected && is_file($exportedPath) && Snapshot::read($exportedPath)->hits === $Serial->data)
            ->to->be(true)
            ->assert();

         $corruptPath = "{$directory}/corrupt.cov.json";
         file_put_contents($corruptPath, '{"version":999,"driver":"pcov"}');
         $corruptRejected = false;
         try {
            Snapshot::read($corruptPath);
         }
         catch (RuntimeException) {
            $corruptRejected = true;
         }

         file_put_contents($nulJsonPath, '{"version":1,"driver":"pcov","base":"/tmp","hits":{"/tmp/a\u0000b.php":{"2":1}},"included":[]}');
         $nulReadRejected = false;
         try {
            Snapshot::read($nulJsonPath);
         }
         catch (RuntimeException) {
            $nulReadRejected = true;
         }

         $ansiLinePath = "{$directory}/ansi-line.cov.json";
         file_put_contents(
            $ansiLinePath,
            '{"version":1,"driver":"pcov","base":"/tmp","hits":{"/tmp/\u001b[31mEvil\u009b31m.php":{"0":1}},"included":[]}'
         );
         $ansiSanitized = false;
         try {
            Snapshot::read($ansiLinePath);
         }
         catch (RuntimeException $Exception) {
            $msg = $Exception->getMessage();
            $ansiSanitized = str_contains($msg, "\x1B") === false
               && str_contains($msg, "\xC2\x9B") === false;
         }

         yield (new Assertion(description: 'Snapshot::read() refuses unsupported schema versions, NUL bytes, and scrubs 7-bit/C1 controls from errors'))
            ->expect($corruptRejected && $nulReadRejected && $ansiSanitized)
            ->to->be(true)
            ->assert();

         $symlinkPath = "{$directory}/link.cov.json";
         @symlink($exportedPath, $symlinkPath);
         $symlinkRejected = false;
         try {
            $Merged->write($symlinkPath);
         }
         catch (RuntimeException) {
            $symlinkRejected = true;
         }
         $dirWriteRejected = false;
         try {
            $Merged->write($dirOnlySub);
         }
         catch (RuntimeException) {
            $dirWriteRejected = true;
         }
         yield (new Assertion(description: 'Snapshot::write() refuses symlink and directory targets'))
            ->expect($symlinkRejected && $dirWriteRejected)
            ->to->be(true)
            ->assert();

         $emptyGlobRejected = false;
         try {
            Snapshot::resolve("{$directory}/does-not-exist-*.cov.json");
         }
         catch (RuntimeException) {
            $emptyGlobRejected = true;
         }
         $dirOnlyGlobRejected = false;
         try {
            Snapshot::resolve("{$snap1Path},{$directory}/dir_only_*");
         }
         catch (RuntimeException) {
            $dirOnlyGlobRejected = true;
         }
         yield (new Assertion(description: 'Snapshot::resolve() refuses empty globs and directory-only glob tokens'))
            ->expect($emptyGlobRejected && $dirOnlyGlobRejected)
            ->to->be(true)
            ->assert();
      }
      finally {
         foreach ([
            $fileA,
            $fileB,
            $outsideFile,
            $symlinkEscape,
            $snap1Path,
            $snap2Path,
            $remotePath,
            $nulJsonPath,
            "{$directory}/ansi-line.cov.json",
            "{$directory}/exported.cov.json",
            "{$directory}/corrupt.cov.json",
            "{$directory}/link.cov.json",
         ] as $path) {
            @unlink($path);
         }
         @rmdir($dirOnlySub);
         @rmdir($directory);
         @rmdir($outside);
      }
   })
);
