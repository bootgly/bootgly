<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use function count;
use function file_put_contents;
use function is_file;
use function mkdir;
use function range;
use function serialize;
use function sprintf;
use function touch;
use Generator;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/Recorder.php';


return new Test(
   description: 'Queues(File): 1,000 same-second jobs dequeue strictly in FIFO order and legacy <ts>-<id>.job files remain compatible',
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('queue-fifo-1000');

      try {
         // # 1. 1,000 jobs enqueued within the exact same frozen second
         $Clock = new Clock(1_700_000_000);
         $Queue = (new Queues(['path' => "{$directory}/fifo", 'clock' => $Clock]))->fetch('default');

         $expected = range(0, 999);
         foreach ($expected as $index) {
            $Queue->enqueue(new Job(Recorder::class, ['seq' => $index]));
         }

         $observed = [];
         while (($Reserved = $Queue->reserve()) !== null) {
            $observed[] = $Reserved->payload['seq'];
            $Queue->complete($Reserved);
         }

         yield new Assertion(description: '1,000 same-second File jobs dequeue in strict FIFO order')
            ->expect([
               'count' => count($observed),
               'order' => $observed === $expected,
               'remaining' => $Queue->count(),
            ], Op::Identical, [
               'count' => 1000,
               'order' => true,
               'remaining' => 0,
            ])
            ->assert();

         // # 2. Cross-instance complete/release/bury/recover & legacy <ts>-<id>.job filenames
         $legacyPath = "{$directory}/legacy";
         $readyDir = "{$legacyPath}/default/ready";
         mkdir($readyDir, 0755, true);

         $LegacyComplete = new Job(Recorder::class, ['kind' => 'complete']);
         $LegacyComplete->postpone(1_700_000_000);
         file_put_contents(
            "{$readyDir}/" . sprintf('%011d-%s.job', 1_700_000_000, $LegacyComplete->id),
            serialize($LegacyComplete)
         );

         $LegacyRelease = new Job(Recorder::class, ['kind' => 'release']);
         $LegacyRelease->postpone(1_700_000_001);
         file_put_contents(
            "{$readyDir}/" . sprintf('%011d-%s.job', 1_700_000_001, $LegacyRelease->id),
            serialize($LegacyRelease)
         );

         $LegacyBury = new Job(Recorder::class, ['kind' => 'bury']);
         $LegacyBury->postpone(1_700_000_002);
         file_put_contents(
            "{$readyDir}/" . sprintf('%011d-%s.job', 1_700_000_002, $LegacyBury->id),
            serialize($LegacyBury)
         );

         $Clock2 = new Clock(1_700_000_010);
         $Worker1 = (new Queues(['path' => $legacyPath, 'clock' => $Clock2, 'visibility' => 60]))->fetch('default');
         // ! Separate driver instance (empty $claimed map) completes/releases/buries jobs claimed by Worker1
         $Worker2 = (new Queues(['path' => $legacyPath, 'clock' => $Clock2, 'visibility' => 60]))->fetch('default');

         $Claimed1 = $Worker1->reserve();
         $completed = $Claimed1 instanceof Job && $Worker2->complete($Claimed1);

         $Claimed2 = $Worker1->reserve();
         $released = $Claimed2 instanceof Job && $Worker2->release($Claimed2, 0);

         $Claimed3 = $Worker1->reserve();
         $buried = $Claimed3 instanceof Job && $Worker2->bury($Claimed3);

         // ! Recover a legacy-named stale file sitting directly in reserved/
         $LegacyStale = new Job(Recorder::class, ['kind' => 'stale']);
         $LegacyStale->postpone(1_700_000_000);
         $staleFile = "{$legacyPath}/default/reserved/" . sprintf('%011d-%s.job', 1_700_000_000, $LegacyStale->id);
         file_put_contents($staleFile, serialize($LegacyStale));
         touch($staleFile, 1_000_000_000);

         $recovered = $Worker2->recover();
         $Reclaimed = $Worker2->reserve();
         $ReclaimedNext = $Worker2->reserve();
         $reclaimedIds = [
            $Reclaimed instanceof Job ? $Reclaimed->id : '',
            $ReclaimedNext instanceof Job ? $ReclaimedNext->id : '',
         ];

         yield new Assertion(description: 'Legacy <ts>-<id>.job files work across reserve, cross-instance complete/release/bury, and recover')
            ->expect([
               'claimed1' => $Claimed1 instanceof Job && $Claimed1->id === $LegacyComplete->id,
               'completed' => $completed,
               'claimed2' => $Claimed2 instanceof Job && $Claimed2->id === $LegacyRelease->id,
               'released' => $released,
               'claimed3' => $Claimed3 instanceof Job && $Claimed3->id === $LegacyBury->id,
               'buried' => $buried,
               'buriedOnDisk' => is_file("{$legacyPath}/default/failed/" . sprintf('%011d-%s.job', 1_700_000_002, $LegacyBury->id)),
               'recovered' => $recovered,
               'bothReclaimed' => $reclaimedIds === [$LegacyRelease->id, $LegacyStale->id],
            ], Op::Identical, [
               'claimed1' => true,
               'completed' => true,
               'claimed2' => true,
               'released' => true,
               'claimed3' => true,
               'buried' => true,
               'buriedOnDisk' => true,
               'recovered' => 1,
               'bothReclaimed' => true,
            ])
            ->assert();
      }
      finally {
         remove_recursively($directory);
      }
   }),
);
