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


use function file_put_contents;
use function is_file;
use function rmdir;
use function symlink;
use function unlink;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Tests\Coverage\Driver;
use Bootgly\ACI\Tests\Coverage\Drivers\Nothing;
use Bootgly\ACI\Tests\Coverage\Gate;
use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Coverage Snapshot: capture, atomic write/read, union merge, rebasing, and Coverage::load() parity',

   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('coverage-snapshot');
      $fileA = "{$directory}/Alpha.php";
      $fileB = "{$directory}/Beta.php";
      file_put_contents($fileA, "<?php\n\$a = 1;\n\$b = 2;\n\$c = 3;\n");
      file_put_contents($fileB, "<?php\n\$x = 10;\n\$y = 20;\n");

      $realA = Snapshot::normalize($fileA);
      $realB = Snapshot::normalize($fileB);
      $snap1Path = "{$directory}/shard-1.cov.json";
      $snap2Path = "{$directory}/shard-2.cov.json";

      try {
         // @ 1) Snapshot write/read roundtrip and union merge semantics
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

         $Loaded1 = Snapshot::read($snap1Path);
         $Loaded2 = Snapshot::read($snap2Path);

         yield (new Assertion(description: 'write/read roundtrip preserves driver, base, hits, and included files'))
            ->expect(
               $Loaded1->driver === 'pcov'
               && $Loaded1->hits === [$realA => [2 => 1, 3 => 1, 4 => 0]]
               && $Loaded1->included === [$realA]
            )
            ->to->be(true)
            ->assert();

         // @ Resolve glob specification
         $resolved = Snapshot::resolve("{$directory}/shard-*.cov.json");
         yield (new Assertion(description: 'Snapshot::resolve() expands glob patterns deterministically'))
            ->expect($resolved)
            ->to->be([Snapshot::normalize($snap1Path), Snapshot::normalize($snap2Path)])
            ->assert();

         // @ Union merge keeps max hit state per line across shards
         $Merged = Snapshot::merge([$Loaded1, $Loaded2], $directory);
         yield (new Assertion(description: 'Snapshot::merge() unions hit maps with max hit state per line'))
            ->expect($Merged->hits)
            ->to->be([
               $realA => [2 => 1, 3 => 1, 4 => 1],
               $realB => [2 => 1, 3 => 0],
            ])
            ->assert();

         yield (new Assertion(description: 'Snapshot::merge() preserves matching driver and unions included list'))
            ->expect($Merged->driver === 'pcov' && $Merged->included === [$realA, $realB])
            ->to->be(true)
            ->assert();

         // @ 2) Cross-runner path rebasing when source base differs from local base
         $Remote = new Snapshot(
            driver: 'pcov',
            hits: ['/remote/runner/Alpha.php' => [2 => 1, 3 => 0]],
            included: ['/remote/runner/Alpha.php'],
            base: '/remote/runner'
         );
         $Rebased = Snapshot::merge([$Remote], $directory);
         yield (new Assertion(description: 'Snapshot::merge() rebases paths from another runner checkout when local source exists'))
            ->expect(isset($Rebased->hits[$realA]) && $Rebased->hits[$realA] === [2 => 1, 3 => 0])
            ->to->be(true)
            ->assert();

         // @ 3) Driver compatibility matrix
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
         yield (new Assertion(description: 'merging Native snapshots with PCOV snapshots is refused'))
            ->expect($incompatibleRejected)
            ->to->be(true)
            ->assert();

         // @ 4) Coverage::load() parity with single-process Coverage::stop() + Gate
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

         // @ 5) Export helper and strict corruption/symlink refusals
         $exportedPath = "{$directory}/exported.cov.json";
         $Serial->export($exportedPath);
         yield (new Assertion(description: 'Coverage::export() writes a readable snapshot'))
            ->expect(is_file($exportedPath) && Snapshot::read($exportedPath)->hits === $Serial->data)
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
         yield (new Assertion(description: 'Snapshot::read() refuses unsupported schema versions'))
            ->expect($corruptRejected)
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
         yield (new Assertion(description: 'Snapshot::write() refuses to overwrite a symlink target'))
            ->expect($symlinkRejected)
            ->to->be(true)
            ->assert();

         $emptyGlobRejected = false;
         try {
            Snapshot::resolve("{$directory}/does-not-exist-*.cov.json");
         }
         catch (RuntimeException) {
            $emptyGlobRejected = true;
         }
         yield (new Assertion(description: 'Snapshot::resolve() refuses patterns matching zero files'))
            ->expect($emptyGlobRejected)
            ->to->be(true)
            ->assert();
      }
      finally {
         foreach ([
            $fileA,
            $fileB,
            $snap1Path,
            $snap2Path,
            "{$directory}/exported.cov.json",
            "{$directory}/corrupt.cov.json",
            "{$directory}/link.cov.json",
         ] as $path) {
            @unlink($path);
         }
         @rmdir($directory);
      }
   })
);
