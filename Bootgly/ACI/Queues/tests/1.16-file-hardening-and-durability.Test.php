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


use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const SORT_STRING;
use function array_diff;
use function array_reverse;
use function array_sum;
use function array_values;
use function base64_encode;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function filesize;
use function floor;
use function function_exists;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function json_decode;
use function link;
use function lstat;
use function microtime;
use function mkdir;
use function posix_geteuid;
use function posix_mkfifo;
use function proc_close;
use function proc_open;
use function scandir;
use function serialize;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function symlink;
use function time;
use function touch;
use function trim;
use function umask;
use function unlink;
use function usleep;
use Generator;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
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
   description: 'Queues(File): durable option, private 0700/0600 permissions, corrupt quarantine, atomic recover/release, claim-theft prevention, and error paths',
   test: new Assertions(Case: function (): Generator {
      $directory = Temporaries::reserve('queue-file-hardening');
      $nonRoot = function_exists('posix_geteuid') === false || posix_geteuid() !== 0;
      $previousUmask = umask(0002);

      $listJobs = static function (string $dir): array {
         if (is_dir($dir) === false) {
            return [];
         }
         $jobs = [];
         foreach (scandir($dir) ?: [] as $entry) {
            if (str_ends_with($entry, '.job') === true) {
               $jobs[] = $entry;
            }
         }
         sort($jobs, SORT_STRING);

         return $jobs;
      };
      $listAll = static function (string $dir): array {
         if (is_dir($dir) === false) {
            return [];
         }
         $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
         sort($entries, SORT_STRING);

         return $entries;
      };

      try {
         // # 1. Config::$durable option + round-trip + private 0700 dirs and 0600 job files under umask 0002
         $DefaultConfig = new Config(['path' => "{$directory}/default"]);
         $DurableConfig = new Config(['path' => "{$directory}/durable", 'durable' => true, 'clock' => new Clock(1_700_000_000)]);
         $InvalidDurableConfig = new Config(['path' => "{$directory}/invalid", 'durable' => 'yes']);

         $DurableQueue = (new Queues($DurableConfig))->fetch('default');
         $Job = new Job(Recorder::class, ['durable' => true]);
         $enqueued = $DurableQueue->enqueue($Job);
         $enqueuedFiles = $listJobs("{$directory}/durable/default/ready");
         clearstatcache(true);
         $enqueuedFileMode = $enqueuedFiles !== []
            ? ((int) fileperms("{$directory}/durable/default/ready/{$enqueuedFiles[0]}") & 0777)
            : -1;

         $Reserved = $DurableQueue->reserve();
         $released = $Reserved instanceof Job && $DurableQueue->release($Reserved, 0);
         $releasedFiles = $listJobs("{$directory}/durable/default/ready");
         clearstatcache(true);
         $releasedFileMode = $releasedFiles !== []
            ? ((int) fileperms("{$directory}/durable/default/ready/{$releasedFiles[0]}") & 0777)
            : -1;

         $Again = $DurableQueue->reserve();
         $completed = $Again instanceof Job && $DurableQueue->complete($Again);

         // ! Also exercise failed/ creation via bury() so all three queue subdirs are checked
         $BuryJob = new Job(Recorder::class, ['bury' => true]);
         $DurableQueue->enqueue($BuryJob);
         $BuryClaimed = $DurableQueue->reserve();
         $buried = $BuryClaimed instanceof Job && $DurableQueue->bury($BuryClaimed);

         clearstatcache(true);
         $readyMode = (int) fileperms("{$directory}/durable/default/ready") & 0777;
         $reservedMode = (int) fileperms("{$directory}/durable/default/reserved") & 0777;
         $failedMode = (int) fileperms("{$directory}/durable/default/failed") & 0777;

         yield new Assertion(description: 'Config::$durable defaults false, accepts true, round-trips cleanly, and creates 0700 dirs with 0600 job files under umask 0002')
            ->expect([
               'defaultDurable' => $DefaultConfig->durable,
               'durableEnabled' => $DurableConfig->durable,
               'nonBoolFallback' => $InvalidDurableConfig->durable,
               'enqueued' => $enqueued,
               'enqueuedFileMode' => $enqueuedFileMode,
               'released' => $released,
               'releasedFileMode' => $releasedFileMode,
               'completed' => $completed,
               'buried' => $buried,
               'readyMode' => $readyMode,
               'reservedMode' => $reservedMode,
               'failedMode' => $failedMode,
            ], Op::Identical, [
               'defaultDurable' => false,
               'durableEnabled' => true,
               'nonBoolFallback' => false,
               'enqueued' => true,
               'enqueuedFileMode' => 0600,
               'released' => true,
               'releasedFileMode' => 0600,
               'completed' => true,
               'buried' => true,
               'readyMode' => 0700,
               'reservedMode' => 0700,
               'failedMode' => 0700,
            ])
            ->assert();

         // # 2. Corrupt .job in ready/ is quarantined to failed/corrupt-<file> and throws; valid job behind it still runs
         $corruptDir = "{$directory}/corrupt-ready";
         $Clock = new Clock(1_700_000_000);
         $CorruptQueue = (new Queues(['path' => $corruptDir, 'clock' => $Clock]))->fetch('default');
         $ValidJob = new Job(Recorder::class, ['ok' => 1]);
         $CorruptQueue->enqueue($ValidJob);
         file_put_contents("{$corruptDir}/default/ready/00000000001-truncated.job", 'O:22:"Bootgly\\ACI\\Queues\\Job":broken');

         $reserveThrew = '';
         try {
            $CorruptQueue->reserve();
         }
         catch (RuntimeException $Exception) {
            $reserveThrew = $Exception->getMessage();
         }
         $NextValid = $CorruptQueue->reserve();

         yield new Assertion(description: 'reserve() quarantines corrupt .job into failed/corrupt-* and throws without blocking subsequent valid jobs')
            ->expect([
               'threw' => str_contains($reserveThrew, 'Corrupt job file'),
               'quarantined' => is_file("{$corruptDir}/default/failed/corrupt-00000000001-truncated.job"),
               'removedFromReady' => is_file("{$corruptDir}/default/ready/00000000001-truncated.job") === false,
               'removedFromReserved' => is_file("{$corruptDir}/default/reserved/00000000001-truncated.job") === false,
               'nextValid' => $NextValid instanceof Job && $NextValid->id === $ValidJob->id,
            ], Op::Identical, [
               'threw' => true,
               'quarantined' => true,
               'removedFromReady' => true,
               'removedFromReserved' => true,
               'nextValid' => true,
            ])
            ->assert();

         // # 3. Corrupt stale .job in reserved/ is quarantined by recover() while valid stale jobs still recover
         $recoverDir = "{$directory}/corrupt-recover";
         $RecoverQueue = (new Queues(['path' => $recoverDir, 'clock' => $Clock, 'visibility' => 60]))->fetch('default');
         mkdir("{$recoverDir}/default/reserved", 0700, true);

         $badReserved = "{$recoverDir}/default/reserved/00000000001-bad.job";
         file_put_contents($badReserved, 'not-a-serialized-job');
         touch($badReserved, time() - 300);

         $GoodStale = new Job(Recorder::class, ['recovered' => true]);
         $GoodStale->postpone(1_700_000_000);
         $goodReserved = "{$recoverDir}/default/reserved/01700000000-{$GoodStale->id}.job";
         file_put_contents($goodReserved, serialize($GoodStale));
         touch($goodReserved, time() - 300);

         $recoverThrew = '';
         try {
            $RecoverQueue->recover();
         }
         catch (RuntimeException $Exception) {
            $recoverThrew = $Exception->getMessage();
         }
         $RecoveredJob = $RecoverQueue->reserve();

         yield new Assertion(description: 'recover() quarantines corrupt reserved files into failed/, recovers valid stale jobs, and throws')
            ->expect([
               'threw' => str_contains($recoverThrew, 'Quarantined corrupt reserved job file'),
               'quarantined' => is_file("{$recoverDir}/default/failed/corrupt-00000000001-bad.job"),
               'removedFromReserved' => is_file($badReserved) === false,
               'validRecovered' => $RecoveredJob instanceof Job && $RecoveredJob->id === $GoodStale->id,
            ], Op::Identical, [
               'threw' => true,
               'quarantined' => true,
               'removedFromReserved' => true,
               'validRecovered' => true,
            ])
            ->assert();

         // # 4. Lost reservation returns false on complete(), release() (no mutation), and bury() (no duplicate in failed/)
         $lostDir = "{$directory}/lost-claim";
         $LostQueue = (new Queues(['path' => $lostDir, 'clock' => $Clock]))->fetch('default');
         $LostJob = new Job(Recorder::class, ['x' => 1]);
         $LostQueue->enqueue($LostJob);
         $Claimed = $LostQueue->reserve();
         // ! Simulate external deletion / reap of the reserved file
         $LostQueue->clear();

         $completeMissing = $Claimed instanceof Job ? $LostQueue->complete($Claimed) : true;
         $releaseMissing = $Claimed instanceof Job ? $LostQueue->release($Claimed, 30) : true;
         $buryMissing = $Claimed instanceof Job ? $LostQueue->bury($Claimed) : true;
         $failedAfterLostBury = $listJobs("{$lostDir}/default/failed");

         yield new Assertion(description: 'complete(), release(), and bury() return false when reservation is gone, without mutating $Job or writing failed/ duplicates')
            ->expect([
               'completeMissing' => $completeMissing,
               'releaseMissing' => $releaseMissing,
               'buryMissing' => $buryMissing,
               'failedEmpty' => $failedAfterLostBury === [],
               'attemptsUnchanged' => $Claimed instanceof Job ? $Claimed->attempts : -1,
            ], Op::Identical, [
               'completeMissing' => false,
               'releaseMissing' => false,
               'buryMissing' => false,
               'failedEmpty' => true,
               'attemptsUnchanged' => 0,
            ])
            ->assert();

         // # 5. Stale-worker File::find() claim theft prevention (tracked non-fallthrough & untracked timestamp match)
         $theftDir = "{$directory}/claim-theft";
         $TheftClock = new Clock(1_700_000_000);
         $WorkerA = (new Queues(['path' => $theftDir, 'clock' => $TheftClock, 'visibility' => 60]))->fetch('default');
         $WorkerB = (new Queues(['path' => $theftDir, 'clock' => $TheftClock, 'visibility' => 60]))->fetch('default');

         // @ 5a. Frozen clock: Worker A loses claim, Worker B recovers + claims with identical available timestamp
         $TheftJob1 = new Job(Recorder::class, ['case' => 'same-ts']);
         $WorkerA->enqueue($TheftJob1);
         $JobA1 = $WorkerA->reserve();
         foreach ($listJobs("{$theftDir}/default/reserved") as $file) {
            touch("{$theftDir}/default/reserved/{$file}", time() - 300);
         }
         $recovered1 = $WorkerB->recover();
         $JobB1 = $WorkerB->reserve();

         $staleCompleteA1 = $JobA1 instanceof Job ? $WorkerA->complete($JobA1) : true;
         $staleReleaseA1 = $JobA1 instanceof Job ? $WorkerA->release($JobA1, 30) : true;
         $staleBuryA1 = $JobA1 instanceof Job ? $WorkerA->bury($JobA1) : true;
         $failedEmptyAfterTheft1 = $listJobs("{$theftDir}/default/failed") === [];
         $liveCompleteB1 = $JobB1 instanceof Job && $WorkerB->complete($JobB1);

         // @ 5b. Advanced clock: untracked cross-instance Worker C with stale JobA2 cannot steal Worker B's newer claim
         $TheftJob2 = new Job(Recorder::class, ['case' => 'cross-instance']);
         $WorkerA->enqueue($TheftJob2);
         $JobA2 = $WorkerA->reserve();
         foreach ($listJobs("{$theftDir}/default/reserved") as $file) {
            touch("{$theftDir}/default/reserved/{$file}", time() - 300);
         }
         $TheftClock->advance(61);
         $recovered2 = $WorkerB->recover();
         $JobB2 = $WorkerB->reserve();
         $WorkerC = (new Queues(['path' => $theftDir, 'clock' => $TheftClock, 'visibility' => 60]))->fetch('default');

         $staleCompleteC2 = $JobA2 instanceof Job ? $WorkerC->complete($JobA2) : true;
         $staleReleaseC2 = $JobA2 instanceof Job ? $WorkerC->release($JobA2, 30) : true;
         $staleBuryC2 = $JobA2 instanceof Job ? $WorkerC->bury($JobA2) : true;
         $liveCompleteB2 = $JobB2 instanceof Job && $WorkerB->complete($JobB2);

         yield new Assertion(description: 'Stale workers (tracked or cross-instance) cannot steal a live reservation via complete(), release(), or bury()')
            ->expect([
               'recovered1' => $recovered1,
               'staleCompleteA1' => $staleCompleteA1,
               'staleReleaseA1' => $staleReleaseA1,
               'staleBuryA1' => $staleBuryA1,
               'attemptsUnchangedA1' => $JobA1 instanceof Job ? $JobA1->attempts : -1,
               'failedEmptyAfterTheft1' => $failedEmptyAfterTheft1,
               'liveCompleteB1' => $liveCompleteB1,
               'recovered2' => $recovered2,
               'staleCompleteC2' => $staleCompleteC2,
               'staleReleaseC2' => $staleReleaseC2,
               'staleBuryC2' => $staleBuryC2,
               'liveCompleteB2' => $liveCompleteB2,
            ], Op::Identical, [
               'recovered1' => 1,
               'staleCompleteA1' => false,
               'staleReleaseA1' => false,
               'staleBuryA1' => false,
               'attemptsUnchangedA1' => 0,
               'failedEmptyAfterTheft1' => true,
               'liveCompleteB1' => true,
               'recovered2' => 1,
               'staleCompleteC2' => false,
               'staleReleaseC2' => false,
               'staleBuryC2' => false,
               'liveCompleteB2' => true,
            ])
            ->assert();

         // @ 5c. Frozen clock same-second release(delay: 0): duplicate complete()/bury()/release() on Worker A never steal Worker B's claim
         $sameSecDir = "{$directory}/same-second-release";
         $SameSecClock = new Clock(1_700_000_000);
         $SameSecA = (new Queues(['path' => $sameSecDir, 'clock' => $SameSecClock, 'visibility' => 60]))->fetch('default');
         $SameSecB = (new Queues(['path' => $sameSecDir, 'clock' => $SameSecClock, 'visibility' => 60]))->fetch('default');
         $SameSecJob = new Job(Recorder::class, ['case' => 'same-second-release']);
         $SameSecA->enqueue($SameSecJob);
         $ClaimA = $SameSecA->reserve();
         $releasedA = $ClaimA instanceof Job && $SameSecA->release($ClaimA, 0);
         $ClaimB = $SameSecB->reserve();

         $dupCompleteA = $ClaimA instanceof Job ? $SameSecA->complete($ClaimA) : true;
         $dupBuryA = $ClaimA instanceof Job ? $SameSecA->bury($ClaimA) : true;
         $dupReleaseA = $ClaimA instanceof Job ? $SameSecA->release($ClaimA, 0) : true;
         $failedEmptyAfterDup = $listJobs("{$sameSecDir}/default/failed") === [];
         $liveCompleteB = $ClaimB instanceof Job && $SameSecB->complete($ClaimB);

         yield new Assertion(description: 'Same-second release(delay: 0) tombstones Worker A so duplicate complete/bury/release never steal Worker B\'s live reservation')
            ->expect([
               'releasedA' => $releasedA,
               'claimedByB' => $ClaimB instanceof Job && $ClaimB->id === $SameSecJob->id && $ClaimB->attempts === 1,
               'dupCompleteA' => $dupCompleteA,
               'dupBuryA' => $dupBuryA,
               'dupReleaseA' => $dupReleaseA,
               'attemptsUnchangedA' => $ClaimA instanceof Job ? $ClaimA->attempts : -1,
               'failedEmpty' => $failedEmptyAfterDup,
               'liveCompleteB' => $liveCompleteB,
            ], Op::Identical, [
               'releasedA' => true,
               'claimedByB' => true,
               'dupCompleteA' => false,
               'dupBuryA' => false,
               'dupReleaseA' => false,
               'attemptsUnchangedA' => 1,
               'failedEmpty' => true,
               'liveCompleteB' => true,
            ])
            ->assert();

         // # 6. Multi-process concurrent File::recover(): 2 OS processes recovering 20 stale jobs simultaneously -> exactly 20 in ready/, 0 duplicates
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $concDir = "{$directory}/concurrent-recover";
            $ConcQueue = (new Queues(['path' => $concDir, 'clock' => $Clock, 'visibility' => 60]))->fetch('default');
            $expectedIds = [];
            for ($i = 0; $i < 20; $i++) {
               $Item = new Job(Recorder::class, ['i' => $i]);
               $expectedIds[] = $Item->id;
               $ConcQueue->enqueue($Item);
               $ConcQueue->reserve();
            }
            sort($expectedIds, SORT_STRING);

            // ! Backdate all 20 reserved files past the visibility window
            foreach ($listJobs("{$concDir}/default/reserved") as $file) {
               touch("{$concDir}/default/reserved/{$file}", time() - 300);
            }

            $root = dirname(__DIR__, 4);
            $goFile = "{$concDir}/go.flag";
            $readyFlags = ["{$concDir}/r1.flag", "{$concDir}/r2.flag"];
            $childCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues(['path' => $argv[2], 'visibility' => 60]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 5.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
echo $Queue->recover();
PHP;
            $procs = [];
            $pipesList = [];
            foreach ($readyFlags as $idx => $flag) {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $Proc = proc_open([PHP_BINARY, '-r', $childCode, $root, $concDir, $flag, $goFile], $descriptors, $pipes);
               if ($Proc !== false) {
                  fclose($pipes[0]);
                  $procs[$idx] = $Proc;
                  $pipesList[$idx] = $pipes;
               }
            }

            // ! Wait for both workers to be armed before releasing the barrier simultaneously
            $armDeadline = microtime(true) + 5.0;
            while (
               (is_file($readyFlags[0]) === false || is_file($readyFlags[1]) === false)
               && microtime(true) < $armDeadline
            ) {
               usleep(2000);
            }
            touch($goFile);

            $counts = [];
            $exits = [];
            $stderrs = [];
            foreach ($procs as $idx => $Proc) {
               $counts[] = (int) trim((string) stream_get_contents($pipesList[$idx][1]));
               $stderrs[] = trim((string) stream_get_contents($pipesList[$idx][2]));
               fclose($pipesList[$idx][1]);
               fclose($pipesList[$idx][2]);
               $exits[] = proc_close($Proc);
            }

            $readyFilesAfter = $listJobs("{$concDir}/default/ready");
            $reservedAllAfter = $listAll("{$concDir}/default/reserved");
            $reclaimedIds = [];
            $DrainQueue = (new Queues(['path' => $concDir, 'visibility' => 60]))->fetch('default');
            while (($Reclaimed = $DrainQueue->reserve()) !== null) {
               $reclaimedIds[] = $Reclaimed->id;
               $DrainQueue->complete($Reclaimed);
            }
            sort($reclaimedIds, SORT_STRING);

            yield new Assertion(description: 'Concurrent OS-process File::recover() on 20 stale jobs yields exactly 20 ready files with zero duplicates and zero leftovers')
               ->expect([
                  'exits' => $exits,
                  'stderrs' => $stderrs,
                  'recoveredSum' => ($counts[0] ?? 0) + ($counts[1] ?? 0),
                  'readyCount' => count($readyFilesAfter),
                  'reservedLeftovers' => count($reservedAllAfter),
                  'uniqueIdsMatch' => $reclaimedIds === $expectedIds,
               ], Op::Identical, [
                  'exits' => [0, 0],
                  'stderrs' => ['', ''],
                  'recoveredSum' => 20,
                  'readyCount' => 20,
                  'reservedLeftovers' => 0,
                  'uniqueIdsMatch' => true,
               ])
               ->assert();
         }

         // # 6b. Crash-orphaned .release-* and .recover-* staging files (both timestamped 3-part and legacy 2-part):
         //   expired ones recover, fresh ones stay untouched, clear() removes staging files
         $orphanDir = "{$directory}/staging-orphans";
         $OrphanClock = new Clock(1_700_000_000);
         $OrphanQueue = (new Queues(['path' => $orphanDir, 'clock' => $OrphanClock, 'visibility' => 60]))->fetch('default');
         $orphanReserved = "{$orphanDir}/default/reserved";
         mkdir($orphanReserved, 0700, true);

         $expiredTs = time() - 300;
         $freshTs = time();

         // ! Legacy 2-part staging files (expiry falls back to filemtime)
         $ExpiredRel = new Job(Recorder::class, ['orphan' => 'expired-release-legacy']);
         $ExpiredRel->postpone(1_700_000_000);
         $expiredRelPath = "{$orphanReserved}/.release-0123456789abcdef-01700000000-0000000000000001-{$ExpiredRel->id}.job";
         file_put_contents($expiredRelPath, serialize($ExpiredRel));
         touch($expiredRelPath, $expiredTs);

         $ExpiredRec = new Job(Recorder::class, ['orphan' => 'expired-recover-legacy']);
         $ExpiredRec->postpone(1_700_000_000);
         $expiredRecPath = "{$orphanReserved}/.recover-fedcba9876543210-01700000000-0000000000000002-{$ExpiredRec->id}.job";
         file_put_contents($expiredRecPath, serialize($ExpiredRec));
         touch($expiredRecPath, $expiredTs);

         $FreshRel = new Job(Recorder::class, ['orphan' => 'fresh-release-legacy']);
         $FreshRel->postpone(1_700_000_000);
         $freshRelPath = "{$orphanReserved}/.release-aaaaaaaaaaaaaaaa-01700000000-0000000000000003-{$FreshRel->id}.job";
         file_put_contents($freshRelPath, serialize($FreshRel));
         touch($freshRelPath, $freshTs);

         $FreshRec = new Job(Recorder::class, ['orphan' => 'fresh-recover-legacy']);
         $FreshRec->postpone(1_700_000_000);
         $freshRecPath = "{$orphanReserved}/.recover-bbbbbbbbbbbbbbbb-01700000000-0000000000000004-{$FreshRec->id}.job";
         file_put_contents($freshRecPath, serialize($FreshRec));
         touch($freshRecPath, $freshTs);

         // ! Timestamped 3-part staging files: expiry uses the embedded timestamp, NOT filemtime
         //   (opposite mtimes prove fresh timestamped files survive an old mtime and expired ones recover despite fresh mtime)
         $ExpiredTsRel = new Job(Recorder::class, ['orphan' => 'expired-release-ts']);
         $ExpiredTsRel->postpone(1_700_000_000);
         $expiredTsRelPath = "{$orphanReserved}/.release-{$expiredTs}-1111222233334444-01700000000-0000000000000005-{$ExpiredTsRel->id}.job";
         file_put_contents($expiredTsRelPath, serialize($ExpiredTsRel));
         touch($expiredTsRelPath, $freshTs);

         $ExpiredTsRec = new Job(Recorder::class, ['orphan' => 'expired-recover-ts']);
         $ExpiredTsRec->postpone(1_700_000_000);
         $expiredTsRecPath = "{$orphanReserved}/.recover-{$expiredTs}-5555666677778888-01700000000-0000000000000006-{$ExpiredTsRec->id}.job";
         file_put_contents($expiredTsRecPath, serialize($ExpiredTsRec));
         touch($expiredTsRecPath, $freshTs);

         $FreshTsRel = new Job(Recorder::class, ['orphan' => 'fresh-release-ts']);
         $FreshTsRel->postpone(1_700_000_000);
         $freshTsRelPath = "{$orphanReserved}/.release-{$freshTs}-cccccccccccccccc-01700000000-0000000000000007-{$FreshTsRel->id}.job";
         file_put_contents($freshTsRelPath, serialize($FreshTsRel));
         touch($freshTsRelPath, $expiredTs);

         $FreshTsRec = new Job(Recorder::class, ['orphan' => 'fresh-recover-ts']);
         $FreshTsRec->postpone(1_700_000_000);
         $freshTsRecPath = "{$orphanReserved}/.recover-{$freshTs}-dddddddddddddddd-01700000000-0000000000000008-{$FreshTsRec->id}.job";
         file_put_contents($freshTsRecPath, serialize($FreshTsRec));
         touch($freshTsRecPath, $expiredTs);

         $tempKeepPath = "{$orphanReserved}/.in-flight.tmp";
         file_put_contents($tempKeepPath, 'tmp');
         touch($tempKeepPath, $expiredTs);

         $recoveredOrphans = $OrphanQueue->recover();
         $freshRelPreserved = is_file($freshRelPath);
         $freshRecPreserved = is_file($freshRecPath);
         $freshTsRelPreserved = is_file($freshTsRelPath);
         $freshTsRecPreserved = is_file($freshTsRecPath);
         $expiredRelRemoved = is_file($expiredRelPath) === false;
         $expiredRecRemoved = is_file($expiredRecPath) === false;
         $expiredTsRelRemoved = is_file($expiredTsRelPath) === false;
         $expiredTsRecRemoved = is_file($expiredTsRecPath) === false;

         $recoveredIds = [];
         while (($Item = $OrphanQueue->reserve()) !== null) {
            $recoveredIds[] = $Item->id;
            $OrphanQueue->complete($Item);
         }
         sort($recoveredIds, SORT_STRING);
         $expectedOrphanIds = [$ExpiredRel->id, $ExpiredRec->id, $ExpiredTsRel->id, $ExpiredTsRec->id];
         sort($expectedOrphanIds, SORT_STRING);

         $clearedOrphans = $OrphanQueue->clear();
         $reservedAfterClear = $listAll($orphanReserved);

         yield new Assertion(description: 'recover() recovers expired timestamped and legacy .release-*/.recover-* staging orphans without touching fresh ones, and clear() removes staging files while skipping .tmp')
            ->expect([
               'recoveredCount' => $recoveredOrphans,
               'expiredRelRemoved' => $expiredRelRemoved,
               'expiredRecRemoved' => $expiredRecRemoved,
               'expiredTsRelRemoved' => $expiredTsRelRemoved,
               'expiredTsRecRemoved' => $expiredTsRecRemoved,
               'freshRelPreserved' => $freshRelPreserved,
               'freshRecPreserved' => $freshRecPreserved,
               'freshTsRelPreserved' => $freshTsRelPreserved,
               'freshTsRecPreserved' => $freshTsRecPreserved,
               'recoveredIdsMatch' => $recoveredIds === $expectedOrphanIds,
               'clearedOrphans' => $clearedOrphans,
               'reservedAfterClear' => $reservedAfterClear,
            ], Op::Identical, [
               'recoveredCount' => 4,
               'expiredRelRemoved' => true,
               'expiredRecRemoved' => true,
               'expiredTsRelRemoved' => true,
               'expiredTsRecRemoved' => true,
               'freshRelPreserved' => true,
               'freshRecPreserved' => true,
               'freshTsRelPreserved' => true,
               'freshTsRecPreserved' => true,
               'recoveredIdsMatch' => true,
               'clearedOrphans' => true,
               'reservedAfterClear' => ['.in-flight.tmp'],
            ])
            ->assert();

         // # 6c. Multi-process concurrency: 4 concurrent recover() workers + 1 release() worker across 200 expired reserved jobs
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $stressDir = "{$directory}/concurrent-recover-release";
            $StressClock = new Clock(1_700_000_000);
            $StressQueue = (new Queues(['path' => $stressDir, 'clock' => $StressClock, 'visibility' => 60]))->fetch('default');
            $expectedStressIds = [];
            $ReleaseJobs = [];
            for ($i = 0; $i < 200; $i++) {
               $Item = new Job(Recorder::class, ['stress' => $i]);
               $expectedStressIds[] = $Item->id;
               $StressQueue->enqueue($Item);
               $ClaimedItem = $StressQueue->reserve();
               if ($ClaimedItem instanceof Job && $i >= 140) {
                  $ReleaseJobs[] = $ClaimedItem;
               }
            }
            sort($expectedStressIds, SORT_STRING);

            $releasePayloadPath = "{$stressDir}/release-jobs.ser";
            file_put_contents($releasePayloadPath, serialize(array_reverse($ReleaseJobs)));

            // ! Backdate all 200 reserved files past the visibility window
            foreach ($listJobs("{$stressDir}/default/reserved") as $file) {
               touch("{$stressDir}/default/reserved/{$file}", time() - 300);
            }

            $root = dirname(__DIR__, 4);
            $stressGo = "{$stressDir}/go.flag";
            $stressFlags = [
               "{$stressDir}/rec-0.flag",
               "{$stressDir}/rec-1.flag",
               "{$stressDir}/rec-2.flag",
               "{$stressDir}/rec-3.flag",
               "{$stressDir}/rel-0.flag",
            ];
            $recoverChildCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 5.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
echo $Queue->recover();
PHP;
            $releaseChildCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
$Jobs = unserialize((string) file_get_contents($argv[5]), ['allowed_classes' => [Bootgly\ACI\Queues\Job::class]]);
touch($argv[3]);
$deadline = microtime(true) + 5.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$released = 0;
if (is_array($Jobs) === true) {
   foreach ($Jobs as $Job) {
      if ($Job instanceof Bootgly\ACI\Queues\Job && $Queue->release($Job, 0) === true) {
         $released++;
      }
   }
}
echo $released;
PHP;
            $stressProcs = [];
            $stressPipes = [];
            foreach ($stressFlags as $idx => $flag) {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $cmd = $idx < 4
                  ? [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $recoverChildCode, $root, $stressDir, $flag, $stressGo]
                  : [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $releaseChildCode, $root, $stressDir, $flag, $stressGo, $releasePayloadPath];
               $Proc = proc_open($cmd, $descriptors, $pipes);
               if ($Proc !== false) {
                  fclose($pipes[0]);
                  $stressProcs[$idx] = $Proc;
                  $stressPipes[$idx] = $pipes;
               }
            }

            $armDeadline = microtime(true) + 5.0;
            while (microtime(true) < $armDeadline) {
               $allArmed = true;
               foreach ($stressFlags as $flag) {
                  if (is_file($flag) === false) {
                     $allArmed = false;
                     break;
                  }
               }
               if ($allArmed === true) {
                  break;
               }
               usleep(2000);
            }
            touch($stressGo);

            $stressCounts = [];
            $stressExits = [];
            $stressStderrs = [];
            foreach ($stressProcs as $idx => $Proc) {
               $stressCounts[] = (int) trim((string) stream_get_contents($stressPipes[$idx][1]));
               $stressStderrs[] = trim((string) stream_get_contents($stressPipes[$idx][2]));
               fclose($stressPipes[$idx][1]);
               fclose($stressPipes[$idx][2]);
               $stressExits[] = proc_close($Proc);
            }

            $stressReadyAfter = $listJobs("{$stressDir}/default/ready");
            $stressFailedAfter = $listAll("{$stressDir}/default/failed");
            $stressReservedAfter = $listAll("{$stressDir}/default/reserved");

            $reclaimedStressIds = [];
            $StressDrainQueue = (new Queues(['path' => $stressDir, 'clock' => new Clock(1_700_000_000), 'visibility' => 60]))->fetch('default');
            while (($Reclaimed = $StressDrainQueue->reserve()) !== null) {
               $reclaimedStressIds[] = $Reclaimed->id;
               $StressDrainQueue->complete($Reclaimed);
            }
            $reclaimedStressCount = count($reclaimedStressIds);
            sort($reclaimedStressIds, SORT_STRING);

            yield new Assertion(description: '4 concurrent recover() workers + release() across 200 expired jobs yield exactly 200 ready jobs, 0 failed quarantines, 0 duplicates, and 0 leftovers')
               ->expect([
                  'exits' => $stressExits,
                  'stderrs' => $stressStderrs,
                  'deliveredSum' => array_sum($stressCounts),
                  'readyCount' => count($stressReadyAfter),
                  'failedCount' => count($stressFailedAfter),
                  'reservedLeftovers' => count($stressReservedAfter),
                  'reclaimedCount' => $reclaimedStressCount,
                  'uniqueIdsMatch' => $reclaimedStressIds === $expectedStressIds,
               ], Op::Identical, [
                  'exits' => [0, 0, 0, 0, 0],
                  'stderrs' => ['', '', '', '', ''],
                  'deliveredSum' => 200,
                  'readyCount' => 200,
                  'failedCount' => 0,
                  'reservedLeftovers' => 0,
                  'reclaimedCount' => 200,
                  'uniqueIdsMatch' => true,
               ])
               ->assert();
         }

         // # 6d. Millisecond staging orphans (.claim-*, .release-*, .recover-*) and visibility: 1 second-boundary stability
         $msDir = "{$directory}/ms-staging";
         $MsClock = new Clock(1_700_000_000);
         $MsQueue = (new Queues(['path' => $msDir, 'clock' => $MsClock, 'visibility' => 60]))->fetch('default');
         $msReserved = "{$msDir}/default/reserved";
         mkdir($msReserved, 0700, true);

         $nowMs = (int) floor(microtime(true) * 1000);
         $expiredMs = $nowMs - 300_000;
         $freshMs = $nowMs;
         $oldMtime = time() - 300;
         $freshMtime = time();

         $ExpMsClaim = new Job(Recorder::class, ['ms' => 'expired-claim']);
         $ExpMsClaim->postpone(1_700_000_000);
         $expMsClaimPath = "{$msReserved}/.claim-{$expiredMs}-0123456789abcdef-01700000000-0000000000000011-{$ExpMsClaim->id}.job";
         file_put_contents($expMsClaimPath, serialize($ExpMsClaim));
         touch($expMsClaimPath, $freshMtime);

         $ExpMsRel = new Job(Recorder::class, ['ms' => 'expired-release']);
         $ExpMsRel->postpone(1_700_000_000);
         $expMsRelPath = "{$msReserved}/.release-{$expiredMs}-1234567890abcdef-01700000000-0000000000000012-{$ExpMsRel->id}.job";
         file_put_contents($expMsRelPath, serialize($ExpMsRel));
         touch($expMsRelPath, $freshMtime);

         $ExpMsRec = new Job(Recorder::class, ['ms' => 'expired-recover']);
         $ExpMsRec->postpone(1_700_000_000);
         $expMsRecPath = "{$msReserved}/.recover-{$expiredMs}-2345678901abcdef-01700000000-0000000000000013-{$ExpMsRec->id}.job";
         file_put_contents($expMsRecPath, serialize($ExpMsRec));
         touch($expMsRecPath, $freshMtime);

         $FreshMsClaim = new Job(Recorder::class, ['ms' => 'fresh-claim']);
         $FreshMsClaim->postpone(1_700_000_000);
         $freshMsClaimPath = "{$msReserved}/.claim-{$freshMs}-aaaaaaaaaaaaaaaa-01700000000-0000000000000014-{$FreshMsClaim->id}.job";
         file_put_contents($freshMsClaimPath, serialize($FreshMsClaim));
         touch($freshMsClaimPath, $oldMtime);

         $FreshMsRel = new Job(Recorder::class, ['ms' => 'fresh-release']);
         $FreshMsRel->postpone(1_700_000_000);
         $freshMsRelPath = "{$msReserved}/.release-{$freshMs}-bbbbbbbbbbbbbbbb-01700000000-0000000000000015-{$FreshMsRel->id}.job";
         file_put_contents($freshMsRelPath, serialize($FreshMsRel));
         touch($freshMsRelPath, $oldMtime);

         $FreshMsRec = new Job(Recorder::class, ['ms' => 'fresh-recover']);
         $FreshMsRec->postpone(1_700_000_000);
         $freshMsRecPath = "{$msReserved}/.recover-{$freshMs}-cccccccccccccccc-01700000000-0000000000000016-{$FreshMsRec->id}.job";
         file_put_contents($freshMsRecPath, serialize($FreshMsRec));
         touch($freshMsRecPath, $oldMtime);

         $msTempKeep = "{$msReserved}/.in-flight.tmp";
         file_put_contents($msTempKeep, 'tmp');
         touch($msTempKeep, $oldMtime);

         $recoveredMsCount = $MsQueue->recover();
         $freshMsPreserved = is_file($freshMsClaimPath)
            && is_file($freshMsRelPath)
            && is_file($freshMsRecPath);
         $expiredMsRemoved = is_file($expMsClaimPath) === false
            && is_file($expMsRelPath) === false
            && is_file($expMsRecPath) === false;

         $recoveredMsIds = [];
         while (($Item = $MsQueue->reserve()) !== null) {
            $recoveredMsIds[] = $Item->id;
            $MsQueue->complete($Item);
         }
         sort($recoveredMsIds, SORT_STRING);
         $expectedMsIds = [$ExpMsClaim->id, $ExpMsRel->id, $ExpMsRec->id];
         sort($expectedMsIds, SORT_STRING);

         $clearedMs = $MsQueue->clear();
         $msReservedAfterClear = $listAll($msReserved);

         // ! visibility: 1 second-boundary stability — ensure >=300ms margin in the current Unix second
         $nowFloat = microtime(true);
         $frac = $nowFloat - floor($nowFloat);
         if ($frac >= 0.7) {
            usleep((int) ((1.05 - $frac) * 1_000_000));
            $nowFloat = microtime(true);
         }
         $secStart = (int) floor($nowFloat);
         // ! 1ms before the current Unix second rollover (previous Unix second, <700ms elapsed)
         $prevSecMs = ($secStart * 1000) - 1;
         // ! Legacy 10-digit stamp from the immediately preceding second ($wall - 1 === $stageDeadline)
         $prevSecLegacy = $secStart - 1;
         // ! Truly expired stamps (past visibility: 1)
         $expiredVis1Ms = ((int) floor($nowFloat * 1000)) - 1500;
         $expiredVis1Legacy = $secStart - 2;

         $vis1Dir = "{$directory}/vis1-boundary";
         $Vis1Queue = (new Queues(['path' => $vis1Dir, 'clock' => $MsClock, 'visibility' => 1]))->fetch('default');
         $vis1Reserved = "{$vis1Dir}/default/reserved";
         mkdir($vis1Reserved, 0700, true);

         $KeepMsBoundary = new Job(Recorder::class, ['vis1' => 'keep-ms']);
         $KeepMsBoundary->postpone(1_700_000_000);
         $keepMsBoundaryPath = "{$vis1Reserved}/.claim-{$prevSecMs}-1111111111111111-01700000000-0000000000000021-{$KeepMsBoundary->id}.job";
         file_put_contents($keepMsBoundaryPath, serialize($KeepMsBoundary));
         touch($keepMsBoundaryPath, $oldMtime);

         $KeepMsRelBoundary = new Job(Recorder::class, ['vis1' => 'keep-ms-release']);
         $KeepMsRelBoundary->postpone(1_700_000_000);
         $keepMsRelBoundaryPath = "{$vis1Reserved}/.release-{$prevSecMs}-1212121212121212-01700000000-0000000000000025-{$KeepMsRelBoundary->id}.job";
         file_put_contents($keepMsRelBoundaryPath, serialize($KeepMsRelBoundary));
         touch($keepMsRelBoundaryPath, $oldMtime);

         $KeepLegacyBoundary = new Job(Recorder::class, ['vis1' => 'keep-legacy']);
         $KeepLegacyBoundary->postpone(1_700_000_000);
         $keepLegacyBoundaryPath = "{$vis1Reserved}/.release-{$prevSecLegacy}-2222222222222222-01700000000-0000000000000022-{$KeepLegacyBoundary->id}.job";
         file_put_contents($keepLegacyBoundaryPath, serialize($KeepLegacyBoundary));
         touch($keepLegacyBoundaryPath, $oldMtime);

         $ExpVis1MsJob = new Job(Recorder::class, ['vis1' => 'expired-ms']);
         $ExpVis1MsJob->postpone(1_700_000_000);
         $expVis1MsPath = "{$vis1Reserved}/.claim-{$expiredVis1Ms}-3333333333333333-01700000000-0000000000000023-{$ExpVis1MsJob->id}.job";
         file_put_contents($expVis1MsPath, serialize($ExpVis1MsJob));
         touch($expVis1MsPath, $freshMtime);

         $ExpVis1LegacyJob = new Job(Recorder::class, ['vis1' => 'expired-legacy']);
         $ExpVis1LegacyJob->postpone(1_700_000_000);
         $expVis1LegacyPath = "{$vis1Reserved}/.release-{$expiredVis1Legacy}-4444444444444444-01700000000-0000000000000024-{$ExpVis1LegacyJob->id}.job";
         file_put_contents($expVis1LegacyPath, serialize($ExpVis1LegacyJob));
         touch($expVis1LegacyPath, $freshMtime);

         $vis1Recovered = $Vis1Queue->recover();
         $vis1Ids = [];
         while (($Item = $Vis1Queue->reserve()) !== null) {
            $vis1Ids[] = $Item->id;
            $Vis1Queue->complete($Item);
         }
         sort($vis1Ids, SORT_STRING);
         $expectedVis1Ids = [$ExpVis1MsJob->id, $ExpVis1LegacyJob->id];
         sort($expectedVis1Ids, SORT_STRING);

         yield new Assertion(description: 'Millisecond .claim-*/.release-*/.recover-* orphans recover after expiry, clear() cleans them, and visibility: 1 honors full >=1000ms grace across Unix second boundaries')
            ->expect([
               'recoveredMsCount' => $recoveredMsCount,
               'expiredMsRemoved' => $expiredMsRemoved,
               'freshMsPreserved' => $freshMsPreserved,
               'recoveredMsIdsMatch' => $recoveredMsIds === $expectedMsIds,
               'clearedMs' => $clearedMs,
               'msReservedAfterClear' => $msReservedAfterClear,
               'vis1Recovered' => $vis1Recovered,
               'keepMsBoundarySurvived' => is_file($keepMsBoundaryPath),
               'keepMsRelBoundarySurvived' => is_file($keepMsRelBoundaryPath),
               'keepLegacyBoundarySurvived' => is_file($keepLegacyBoundaryPath),
               'expVis1Removed' => is_file($expVis1MsPath) === false && is_file($expVis1LegacyPath) === false,
               'vis1IdsMatch' => $vis1Ids === $expectedVis1Ids,
            ], Op::Identical, [
               'recoveredMsCount' => 3,
               'expiredMsRemoved' => true,
               'freshMsPreserved' => true,
               'recoveredMsIdsMatch' => true,
               'clearedMs' => true,
               'msReservedAfterClear' => ['.in-flight.tmp'],
               'vis1Recovered' => 2,
               'keepMsBoundarySurvived' => true,
               'keepMsRelBoundarySurvived' => true,
               'keepLegacyBoundarySurvived' => true,
               'expVis1Removed' => true,
               'vis1IdsMatch' => true,
            ])
            ->assert();

         // @ 6d-2. Read-only 0400 backlogged ready job refreshes mtime on reserve() so recover() does not immediately redeliver
         if ($nonRoot === true) {
            $roJobDir = "{$directory}/readonly-job-mtime";
            $RoJobQueue = (new Queues(['path' => $roJobDir, 'clock' => $MsClock, 'visibility' => 60]))->fetch('default');
            $RoJob = new Job(Recorder::class, ['readonly' => true]);
            $RoJobQueue->enqueue($RoJob);
            $roReadyFiles = $listJobs("{$roJobDir}/default/ready");
            $roReadyPath = $roReadyFiles !== [] ? "{$roJobDir}/default/ready/{$roReadyFiles[0]}" : '';
            if ($roReadyPath !== '') {
               touch($roReadyPath, time() - 300);
               chmod($roReadyPath, 0400);
            }

            $RoClaimed = $RoJobQueue->reserve();
            $roReservedFiles = $listJobs("{$roJobDir}/default/reserved");
            $roReservedPath = $roReservedFiles !== [] ? "{$roJobDir}/default/reserved/{$roReservedFiles[0]}" : '';
            clearstatcache(true);
            $roReservedMtime = $roReservedPath !== '' ? (int) @filemtime($roReservedPath) : 0;
            $roReservedMode = $roReservedPath !== '' ? ((int) @fileperms($roReservedPath) & 0777) : -1;
            $roRecovered = $RoJobQueue->recover();

            yield new Assertion(description: 'reserve() on a backlogged 0400 ready job restores 0600, refreshes reserved/ mtime, and prevents immediate recover() redelivery')
               ->expect([
                  'claimedMatch' => $RoClaimed instanceof Job && $RoClaimed->id === $RoJob->id,
                  'mtimeFresh' => $roReservedMtime > time() - 10,
                  'reservedMode' => $roReservedMode,
                  'recovered' => $roRecovered,
               ], Op::Identical, [
                  'claimedMatch' => true,
                  'mtimeFresh' => true,
                  'reservedMode' => 0600,
                  'recovered' => 0,
               ])
               ->assert();
         }

         // @ 6d-2b. Symlink in ready/ pointing to an owner-owned 0400 victim file is quarantined without chmodding or touching target
         if (DIRECTORY_SEPARATOR !== '\\') {
            $symJobDir = "{$directory}/symlink-ready-victim";
            $SymJobQueue = (new Queues(['path' => $symJobDir, 'clock' => $MsClock, 'visibility' => 60]))->fetch('default');
            mkdir("{$symJobDir}/default/ready", 0700, true);

            $VictimJob = new Job(Recorder::class, ['victim' => true]);
            $victimBytes = serialize($VictimJob);
            $victimPath = "{$symJobDir}/victim-0400.txt";
            $victimMtime = time() - 600;
            file_put_contents($victimPath, $victimBytes);
            touch($victimPath, $victimMtime);
            chmod($victimPath, 0400);

            $symReadyName = '00000000001-0000000000000001-symvictim.job';
            symlink($victimPath, "{$symJobDir}/default/ready/{$symReadyName}");

            $symReserveThrew = '';
            try {
               $SymJobQueue->reserve();
            }
            catch (RuntimeException $Exception) {
               $symReserveThrew = $Exception->getMessage();
            }
            finally {
               clearstatcache(true);
               $victimStat = @lstat($victimPath);
               $victimModeAfter = is_array($victimStat) === true ? ((int) $victimStat['mode'] & 0777) : -1;
               $victimMtimeAfter = is_array($victimStat) === true ? (int) $victimStat['mtime'] : -1;
               $victimBytesAfter = (string) @file_get_contents($victimPath);
               $quarantinedIsLink = is_link("{$symJobDir}/default/failed/corrupt-{$symReadyName}");
               $readyEmptyAfterSym = $listAll("{$symJobDir}/default/ready") === [];
               $reservedEmptyAfterSym = $listAll("{$symJobDir}/default/reserved") === [];
               @chmod($victimPath, 0600);
            }

            yield new Assertion(description: 'reserve() quarantines a symlink in ready/ without following, chmodding, or altering the 0400 victim target')
               ->expect([
                  'threw' => str_contains($symReserveThrew, 'quarantined'),
                  'quarantinedIsLink' => $quarantinedIsLink,
                  'readyEmpty' => $readyEmptyAfterSym,
                  'reservedEmpty' => $reservedEmptyAfterSym,
                  'victimMode' => $victimModeAfter,
                  'victimMtimeIntact' => $victimMtimeAfter === $victimMtime,
                  'victimBytesIntact' => $victimBytesAfter === $victimBytes,
               ], Op::Identical, [
                  'threw' => true,
                  'quarantinedIsLink' => true,
                  'readyEmpty' => true,
                  'reservedEmpty' => true,
                  'victimMode' => 0400,
                  'victimMtimeIntact' => true,
                  'victimBytesIntact' => true,
               ])
               ->assert();

            // @ 6d-2b2. Hardlinked 0400 victim file in ready/ is quarantined before fopen/chmod/fwrite without mutating victim mode or mtime
            $hardJobDir = "{$directory}/hardlink-ready-victim";
            $HardJobQueue = (new Queues(['path' => $hardJobDir, 'clock' => $MsClock, 'visibility' => 60]))->fetch('default');
            mkdir("{$hardJobDir}/default/ready", 0700, true);

            $HardVictimJob = new Job(Recorder::class, ['hardVictim' => true]);
            $hardVictimBytes = serialize($HardVictimJob);
            $hardVictimPath = "{$hardJobDir}/victim-hard-0400.txt";
            $hardVictimMtime = time() - 600;
            file_put_contents($hardVictimPath, $hardVictimBytes);
            touch($hardVictimPath, $hardVictimMtime);
            chmod($hardVictimPath, 0400);

            $hardReadyName = '00000000001-0000000000000001-hardvictim.job';
            $linkedHard = @link($hardVictimPath, "{$hardJobDir}/default/ready/{$hardReadyName}");

            $hardReserveThrew = '';
            try {
               $HardJobQueue->reserve();
            }
            catch (RuntimeException $Exception) {
               $hardReserveThrew = $Exception->getMessage();
            }
            finally {
               clearstatcache(true);
               $hardVictimStat = @lstat($hardVictimPath);
               $hardVictimModeAfter = is_array($hardVictimStat) === true ? ((int) $hardVictimStat['mode'] & 0777) : -1;
               $hardVictimMtimeAfter = is_array($hardVictimStat) === true ? (int) $hardVictimStat['mtime'] : -1;
               $hardVictimBytesAfter = (string) @file_get_contents($hardVictimPath);
               $hardQuarantined = is_file("{$hardJobDir}/default/failed/corrupt-{$hardReadyName}");
               $hardReadyEmpty = $listAll("{$hardJobDir}/default/ready") === [];
               $hardReservedEmpty = $listAll("{$hardJobDir}/default/reserved") === [];
               @chmod($hardVictimPath, 0600);
            }

            yield new Assertion(description: 'reserve() quarantines a hardlinked 0400 file in ready/ without chmodding or altering the victim mode, mtime, or contents')
               ->expect([
                  'linked' => $linkedHard,
                  'threw' => str_contains($hardReserveThrew, 'quarantined'),
                  'quarantined' => $hardQuarantined,
                  'readyEmpty' => $hardReadyEmpty,
                  'reservedEmpty' => $hardReservedEmpty,
                  'victimMode' => $hardVictimModeAfter,
                  'victimMtimeIntact' => $hardVictimMtimeAfter === $hardVictimMtime,
                  'victimBytesIntact' => $hardVictimBytesAfter === $hardVictimBytes,
               ], Op::Identical, [
                  'linked' => true,
                  'threw' => true,
                  'quarantined' => true,
                  'readyEmpty' => true,
                  'reservedEmpty' => true,
                  'victimMode' => 0400,
                  'victimMtimeIntact' => true,
                  'victimBytesIntact' => true,
               ])
               ->assert();

            // @ 6d-2b3. recover() quarantines non-regular entries in reserved/ (external symlink, dangling .claim-* symlink, .claim-* FIFO) without following, hanging, or leaving .recover-* files
            $nonRegDir = "{$directory}/recover-non-regular";
            $NonRegQueue = (new Queues(['path' => $nonRegDir, 'clock' => $MsClock, 'visibility' => 60]))->fetch('default');
            $nonRegReserved = "{$nonRegDir}/default/reserved";
            mkdir($nonRegReserved, 0700, true);

            $ExternalJob = new Job(Recorder::class, ['external' => 'symlink-inject']);
            $ExternalJob->postpone(1_700_000_000);
            $externalTarget = "{$nonRegDir}/external-job.ser";
            file_put_contents($externalTarget, serialize($ExternalJob));
            touch($externalTarget, time());

            $symReservedName = '01700000000-0000000000000001-symext.job';
            symlink($externalTarget, "{$nonRegReserved}/{$symReservedName}");

            $danglingOrig = '01700000000-0000000000000002-dangling.job';
            $danglingClaim = ".claim-1000000000000-0123456789abcdef-{$danglingOrig}";
            symlink("{$nonRegDir}/missing-target.job", "{$nonRegReserved}/{$danglingClaim}");

            $fifoOrig = '01700000000-0000000000000003-fifo.job';
            $fifoClaim = ".claim-1000000000000-fedcba9876543210-{$fifoOrig}";
            $fifoCreated = function_exists('posix_mkfifo') === true
               && @posix_mkfifo("{$nonRegReserved}/{$fifoClaim}", 0600);

            $nonRegRecoverThrew = '';
            try {
               $NonRegQueue->recover();
            }
            catch (RuntimeException $Exception) {
               $nonRegRecoverThrew = $Exception->getMessage();
            }

            clearstatcache(true);
            $nonRegReadyAfter = $listAll("{$nonRegDir}/default/ready");
            $nonRegReservedAfter = $listAll($nonRegReserved);
            $nonRegFailedAfter = $listAll("{$nonRegDir}/default/failed");
            $symFailedIsLink = is_link("{$nonRegDir}/default/failed/corrupt-{$symReservedName}");
            $danglingFailedIsLink = is_link("{$nonRegDir}/default/failed/corrupt-{$danglingOrig}");
            $fifoFailedStat = @lstat("{$nonRegDir}/default/failed/corrupt-{$fifoOrig}");
            $fifoFailedIsFifo = $fifoCreated === false
               || (is_array($fifoFailedStat) === true && (((int) $fifoFailedStat['mode'] & 0170000) === 0010000));
            $expectedNonRegFailed = [
               "corrupt-{$symReservedName}",
               "corrupt-{$danglingOrig}",
            ];
            if ($fifoCreated === true) {
               $expectedNonRegFailed[] = "corrupt-{$fifoOrig}";
            }
            sort($expectedNonRegFailed, SORT_STRING);

            yield new Assertion(description: 'recover() quarantines symlinks (external or dangling) and FIFOs in reserved/ into failed/ without hanging, injecting into ready/, or leaving .recover-* files')
               ->expect([
                  'fifoReady' => function_exists('posix_mkfifo') === false || $fifoCreated === true,
                  'threw' => str_contains($nonRegRecoverThrew, 'Quarantined corrupt reserved job file'),
                  'readyEmpty' => $nonRegReadyAfter === [],
                  'reservedEmpty' => $nonRegReservedAfter === [],
                  'failedEntriesMatch' => $nonRegFailedAfter === $expectedNonRegFailed,
                  'symFailedIsLink' => $symFailedIsLink,
                  'danglingFailedIsLink' => $danglingFailedIsLink,
                  'fifoFailedIsFifo' => $fifoFailedIsFifo,
                  'externalTargetIntact' => is_file($externalTarget),
               ], Op::Identical, [
                  'fifoReady' => true,
                  'threw' => true,
                  'readyEmpty' => true,
                  'reservedEmpty' => true,
                  'failedEntriesMatch' => true,
                  'symFailedIsLink' => true,
                  'danglingFailedIsLink' => true,
                  'fifoFailedIsFifo' => true,
                  'externalTargetIntact' => true,
               ])
               ->assert();
         }

         // @ 6d-2c. Published reserved/ file under visibility: 1 is not prematurely reclaimed right after a Unix second rollover
         $Vis1PubQueue = null;
         $Vis1PubJob = null;
         $Vis1PubClaimed = null;
         $vis1PubReservedPath = '';
         $reserveStart = 0.0;
         $claimMtime = 0;

         for ($pubAttempt = 0; $pubAttempt < 2; $pubAttempt++) {
            $vis1PubDir = "{$directory}/vis1-published-boundary-{$pubAttempt}";
            $Vis1PubQueue = (new Queues(['path' => $vis1PubDir, 'clock' => $MsClock, 'visibility' => 1]))->fetch('default');
            $Vis1PubJob = new Job(Recorder::class, ['vis1Published' => true]);
            $Vis1PubQueue->enqueue($Vis1PubJob);

            // ! Align reserve() before a Unix second rollover (0.80 <= frac < 0.90, sleeping to 0.85)
            $nowFloat = microtime(true);
            $frac = $nowFloat - floor($nowFloat);
            if ($frac < 0.80) {
               usleep((int) ((0.85 - $frac) * 1_000_000));
            }
            elseif ($frac >= 0.90) {
               usleep((int) ((1.85 - $frac) * 1_000_000));
            }
            $reserveStart = microtime(true);
            $Vis1PubClaimed = $Vis1PubQueue->reserve();
            $vis1PubReservedFiles = $listJobs("{$vis1PubDir}/default/reserved");
            $vis1PubReservedPath = $vis1PubReservedFiles !== [] ? "{$vis1PubDir}/default/reserved/{$vis1PubReservedFiles[0]}" : '';
            clearstatcache(true);
            $claimMtime = $vis1PubReservedPath !== '' ? (int) @filemtime($vis1PubReservedPath) : 0;

            if ((int) floor($reserveStart) === $claimMtime && ($reserveStart - floor($reserveStart)) >= 0.70) {
               break;
            }
         }

         // ! Wait until just past the next integer Unix second ($wall === $claimMtime + 1) while elapsed < 1000ms
         $waitDeadline = microtime(true) + 1.5;
         while (time() <= $claimMtime && microtime(true) < $waitDeadline) {
            usleep(2000);
         }
         $wallAtRecover = time();
         $elapsedMs = (int) floor((microtime(true) - $reserveStart) * 1000);
         $vis1PubRecoveredEarly = $Vis1PubQueue->recover();
         $vis1PubStillReserved = $vis1PubReservedPath !== '' && is_file($vis1PubReservedPath);

         // ! Once older than 1 full second (mtime < wall - 1), recover() does reclaim it
         if ($vis1PubReservedPath !== '') {
            touch($vis1PubReservedPath, time() - 2);
         }
         $vis1PubRecoveredExpired = $Vis1PubQueue->recover();

         yield new Assertion(description: 'Published reserved/ file under visibility: 1 is not prematurely reclaimed immediately after a Unix second rollover (<1000ms elapsed)')
            ->expect([
               'claimedMatch' => $Vis1PubClaimed instanceof Job && $Vis1PubClaimed->id === $Vis1PubJob->id,
               'crossedIntoNextSec' => $wallAtRecover === $claimMtime + 1,
               'elapsedUnder1s' => $elapsedMs < 1000,
               'recoveredEarly' => $vis1PubRecoveredEarly,
               'stillReserved' => $vis1PubStillReserved,
               'recoveredExpired' => $vis1PubRecoveredExpired,
            ], Op::Identical, [
               'claimedMatch' => true,
               'crossedIntoNextSec' => true,
               'elapsedUnder1s' => true,
               'recoveredEarly' => 0,
               'stillReserved' => true,
               'recoveredExpired' => 1,
            ])
            ->assert();

         // @ 6d-3. Live File::release() emits real 13-digit ms `.release-*` files protected across a Unix second tick under visibility: 1
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $root = dirname(__DIR__, 4);
            $tickDir = "{$directory}/vis1-live-tick";
            $TickSetupQueue = (new Queues(['path' => $tickDir, 'clock' => $MsClock, 'visibility' => 1]))->fetch('default');
            $expectedTickIds = [];
            $TickReleaseJobs = [];
            for ($i = 0; $i < 200; $i++) {
               $Item = new Job(Recorder::class, ['tick' => $i]);
               $expectedTickIds[] = $Item->id;
               $TickSetupQueue->enqueue($Item);
               $ClaimedTick = $TickSetupQueue->reserve();
               if ($ClaimedTick instanceof Job) {
                  $TickReleaseJobs[] = $ClaimedTick;
               }
            }
            sort($expectedTickIds, SORT_STRING);
            // ! Keep reserved/ files unexpired so only in-flight `.release-*` staging files are judged by recover()
            $futureMtime = time() + 60;
            foreach ($listJobs("{$tickDir}/default/reserved") as $file) {
               touch("{$tickDir}/default/reserved/{$file}", $futureMtime);
            }

            $tickPayloadPath = "{$tickDir}/release-jobs.ser";
            file_put_contents($tickPayloadPath, serialize($TickReleaseJobs));

            $tickGo = "{$tickDir}/go.flag";
            $tickDone = "{$tickDir}/done.flag";
            $tickFlags = ["{$tickDir}/rel.flag", "{$tickDir}/rec.flag"];
            $tickReleaseCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 1,
   'durable' => true,
]))->fetch('default');
$Jobs = unserialize((string) file_get_contents($argv[5]), ['allowed_classes' => [Bootgly\ACI\Queues\Job::class]]);
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$alignDeadline = microtime(true) + 5.0;
while (microtime(true) < $alignDeadline) {
   $nowFloat = microtime(true);
   $frac = $nowFloat - floor($nowFloat);
   if ($frac >= 0.92 && $frac < 0.985) {
      break;
   }
   if ($frac < 0.92) {
      usleep((int) ((0.94 - $frac) * 1_000_000));
   }
   else {
      usleep((int) ((1.94 - $frac) * 1_000_000));
   }
}
$startSec = null;
$crossedAt = null;
$startedBeforeTick = 0;
$released = 0;
if (is_array($Jobs) === true) {
   foreach ($Jobs as $index => $Job) {
      $nowSec = (int) floor(microtime(true));
      if ($index === 0) {
         $startSec = $nowSec;
      }
      if ($startSec !== null && $nowSec === $startSec) {
         $startedBeforeTick++;
      }
      if ($Job instanceof Bootgly\ACI\Queues\Job && $Queue->release($Job, 0) === true) {
         $released++;
      }
      if ($crossedAt === null && $startSec !== null) {
         if ((int) floor(microtime(true)) > $startSec) {
            $crossedAt = $index;
         }
         elseif ($index === 100) {
            $rolloverDeadline = microtime(true) + 1.5;
            while ((int) floor(microtime(true)) <= $startSec && microtime(true) < $rolloverDeadline) {
               usleep(2000);
            }
            if ((int) floor(microtime(true)) > $startSec) {
               $crossedAt = $index;
            }
         }
         usleep(1500);
      }
      elseif ($crossedAt !== null && $index < $crossedAt + 10) {
         usleep(1500);
      }
   }
}
$endSec = (int) floor(microtime(true));
touch($argv[6]);
echo json_encode([
   'released' => $released,
   'startedBeforeTick' => $startedBeforeTick,
   'crossedTick' => $startSec !== null && $endSec > $startSec,
]);
PHP;
            $tickRecoverCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 1,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$reservedDir = $argv[2] . '/default/reserved';
$recovered = 0;
$iterations = 0;
$sawMsRelease = false;
$stopDeadline = microtime(true) + 30.0;
while (microtime(true) < $stopDeadline) {
   if ($sawMsRelease === false) {
      $entries = @scandir($reservedDir);
      if (is_array($entries) === true) {
         foreach ($entries as $entry) {
            if (preg_match('/^\.release-\d{13,}-[0-9a-f]{16}-.+\.job$/D', $entry) === 1) {
               $sawMsRelease = true;
               break;
            }
         }
      }
   }
   $recovered += $Queue->recover();
   $iterations++;
   if (is_file($argv[5]) === true) {
      $recovered += $Queue->recover();
      break;
   }
}
echo json_encode([
   'recovered' => $recovered,
   'iterations' => $iterations,
   'sawMsRelease' => $sawMsRelease,
]);
PHP;
            $tickProcs = [];
            $tickPipes = [];
            foreach ($tickFlags as $idx => $flag) {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $cmd = $idx === 0
                  ? [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $tickReleaseCode, $root, $tickDir, $flag, $tickGo, $tickPayloadPath, $tickDone]
                  : [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $tickRecoverCode, $root, $tickDir, $flag, $tickGo, $tickDone];
               $Proc = proc_open($cmd, $descriptors, $pipes);
               if ($Proc !== false) {
                  fclose($pipes[0]);
                  $tickProcs[$idx] = $Proc;
                  $tickPipes[$idx] = $pipes;
               }
            }

            $armDeadline = microtime(true) + 5.0;
            while (
               (is_file($tickFlags[0]) === false || is_file($tickFlags[1]) === false)
               && microtime(true) < $armDeadline
            ) {
               usleep(2000);
            }
            // ! Align launch before a Unix second rollover (0.92 <= frac < 0.96) so active `.release-<ms>-*` files straddle the tick
            $nowFloat = microtime(true);
            $frac = $nowFloat - floor($nowFloat);
            if ($frac < 0.92) {
               usleep((int) ((0.935 - $frac) * 1_000_000));
            }
            elseif ($frac >= 0.96) {
               usleep((int) ((1.935 - $frac) * 1_000_000));
            }
            touch($tickGo);

            $tickExits = [];
            $tickStderrs = [];
            $tickReleaseData = [];
            $tickRecoverData = [];
            foreach ($tickProcs as $idx => $Proc) {
               $stdout = trim((string) stream_get_contents($tickPipes[$idx][1]));
               $tickStderrs[] = trim((string) stream_get_contents($tickPipes[$idx][2]));
               fclose($tickPipes[$idx][1]);
               fclose($tickPipes[$idx][2]);
               $tickExits[] = proc_close($Proc);
               $decoded = json_decode($stdout, true);
               if ($idx === 0 && is_array($decoded) === true) {
                  $tickReleaseData = $decoded;
               }
               elseif ($idx === 1 && is_array($decoded) === true) {
                  $tickRecoverData = $decoded;
               }
            }

            $tickReadyAfter = $listJobs("{$tickDir}/default/ready");
            $tickReservedAfter = $listAll("{$tickDir}/default/reserved");
            $tickFailedAfter = $listAll("{$tickDir}/default/failed");
            $tickDrainQueue = (new Queues(['path' => $tickDir, 'clock' => new Clock(1_700_000_000), 'visibility' => 1]))->fetch('default');
            $tickReclaimedIds = [];
            while (($Reclaimed = $tickDrainQueue->reserve()) !== null) {
               $tickReclaimedIds[] = $Reclaimed->id;
               $tickDrainQueue->complete($Reclaimed);
            }
            $tickReclaimedCount = count($tickReclaimedIds);
            sort($tickReclaimedIds, SORT_STRING);

            yield new Assertion(description: 'Live durable File::release() under visibility: 1 emits real 13-digit ms staging files across a Unix second tick with 0 premature recoveries and 0 duplicates')
               ->expect([
                  'exits' => $tickExits,
                  'stderrs' => $tickStderrs,
                  'released' => $tickReleaseData['released'] ?? -1,
                  'startedBeforeTick' => ($tickReleaseData['startedBeforeTick'] ?? 0) > 0,
                  'crossedTick' => $tickReleaseData['crossedTick'] ?? false,
                  'recovered' => $tickRecoverData['recovered'] ?? -1,
                  'recoverRan' => ($tickRecoverData['iterations'] ?? 0) > 0,
                  'sawMsRelease' => $tickRecoverData['sawMsRelease'] ?? false,
                  'readyCount' => count($tickReadyAfter),
                  'reservedLeftovers' => count($tickReservedAfter),
                  'failedEmpty' => $tickFailedAfter === [],
                  'reclaimedCount' => $tickReclaimedCount,
                  'uniqueIdsMatch' => $tickReclaimedIds === $expectedTickIds,
               ], Op::Identical, [
                  'exits' => [0, 0],
                  'stderrs' => ['', ''],
                  'released' => 200,
                  'startedBeforeTick' => true,
                  'crossedTick' => true,
                  'recovered' => 0,
                  'recoverRan' => true,
                  'sawMsRelease' => true,
                  'readyCount' => 200,
                  'reservedLeftovers' => 0,
                  'failedEmpty' => true,
                  'reclaimedCount' => 200,
                  'uniqueIdsMatch' => true,
               ])
               ->assert();
         }

         // # 6e. Multi-process concurrency: reserve() vs recover() on backlogged ready/ mtimes, AND reserve() vs clear()
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $root = dirname(__DIR__, 4);

            // @ 6e-1. reserve() vs tight-spin recover() on 250 backlogged jobs (ready/ mtime = time() - 300): 0 reaped, 0 ghosts, 0 exceptions
            $backlogDir = "{$directory}/concurrent-reserve-recover";
            $BacklogClock = new Clock(1_700_000_000);
            $BacklogQueue = (new Queues(['path' => $backlogDir, 'clock' => $BacklogClock, 'visibility' => 60]))->fetch('default');
            $expectedBacklogIds = [];
            for ($i = 0; $i < 250; $i++) {
               $Item = new Job(Recorder::class, ['backlog' => $i]);
               $expectedBacklogIds[] = $Item->id;
               $BacklogQueue->enqueue($Item);
            }
            sort($expectedBacklogIds, SORT_STRING);
            foreach ($listJobs("{$backlogDir}/default/ready") as $file) {
               touch("{$backlogDir}/default/ready/{$file}", time() - 300);
            }

            $backlogGo = "{$backlogDir}/go.flag";
            $backlogDone0 = "{$backlogDir}/done-0.flag";
            $backlogDone1 = "{$backlogDir}/done-1.flag";
            $backlogFlags = [
               "{$backlogDir}/res-0.flag",
               "{$backlogDir}/res-1.flag",
               "{$backlogDir}/rec-0.flag",
               "{$backlogDir}/rec-1.flag",
               "{$backlogDir}/rec-2.flag",
            ];
            $backlogReserveCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$ids = [];
while (($Job = $Queue->reserve()) !== null) {
   $ids[] = $Job->id;
}
touch($argv[5]);
echo json_encode($ids);
PHP;
            $backlogRecoverCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$recovered = 0;
$iterations = 0;
$stopDeadline = microtime(true) + 10.0;
while (microtime(true) < $stopDeadline) {
   $recovered += $Queue->recover();
   $iterations++;
   if (is_file($argv[5]) === true && is_file($argv[6]) === true) {
      $recovered += $Queue->recover();
      $iterations++;
      break;
   }
}
echo json_encode(['recovered' => $recovered, 'iterations' => $iterations]);
PHP;
            $backlogProcs = [];
            $backlogPipes = [];
            foreach ($backlogFlags as $idx => $flag) {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $cmd = $idx < 2
                  ? [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $backlogReserveCode, $root, $backlogDir, $flag, $backlogGo, $idx === 0 ? $backlogDone0 : $backlogDone1]
                  : [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $backlogRecoverCode, $root, $backlogDir, $flag, $backlogGo, $backlogDone0, $backlogDone1];
               $Proc = proc_open($cmd, $descriptors, $pipes);
               if ($Proc !== false) {
                  fclose($pipes[0]);
                  $backlogProcs[$idx] = $Proc;
                  $backlogPipes[$idx] = $pipes;
               }
            }

            $armDeadline = microtime(true) + 5.0;
            while (microtime(true) < $armDeadline) {
               $allArmed = true;
               foreach ($backlogFlags as $flag) {
                  if (is_file($flag) === false) {
                     $allArmed = false;
                     break;
                  }
               }
               if ($allArmed === true) {
                  break;
               }
               usleep(2000);
            }
            touch($backlogGo);

            $backlogExits = [];
            $backlogStderrs = [];
            $backlogClaimedIds = [];
            $backlogRecoveredSum = 0;
            $backlogRecoverIters = [];
            foreach ($backlogProcs as $idx => $Proc) {
               $stdout = trim((string) stream_get_contents($backlogPipes[$idx][1]));
               $backlogStderrs[] = trim((string) stream_get_contents($backlogPipes[$idx][2]));
               fclose($backlogPipes[$idx][1]);
               fclose($backlogPipes[$idx][2]);
               $backlogExits[] = proc_close($Proc);
               $decoded = json_decode($stdout, true);
               if ($idx < 2) {
                  if (is_array($decoded) === true) {
                     foreach ($decoded as $id) {
                        $backlogClaimedIds[] = $id;
                     }
                  }
               }
               elseif (is_array($decoded) === true) {
                  $backlogRecoveredSum += (int) ($decoded['recovered'] ?? 0);
                  $backlogRecoverIters[] = (int) ($decoded['iterations'] ?? 0);
               }
            }
            sort($backlogClaimedIds, SORT_STRING);
            $backlogRecoverAllRan = count($backlogRecoverIters) === 3;
            foreach ($backlogRecoverIters as $iterCount) {
               if ($iterCount <= 0) {
                  $backlogRecoverAllRan = false;
                  break;
               }
            }

            $backlogReadyAfter = $listAll("{$backlogDir}/default/ready");
            $backlogFailedAfter = $listAll("{$backlogDir}/default/failed");
            $backlogReservedAll = $listAll("{$backlogDir}/default/reserved");
            $backlogZeroBytes = 0;
            $backlogStagedLeftovers = 0;
            foreach ($backlogReservedAll as $entry) {
               if (str_starts_with($entry, '.') === true) {
                  $backlogStagedLeftovers++;
               }
               if (filesize("{$backlogDir}/default/reserved/{$entry}") === 0) {
                  $backlogZeroBytes++;
               }
            }

            // @ 6e-2. Continuous waves: 1 producer (120 jobs in batches) + 2 reserve workers + 1 clearer:
            //   totalClaimed > 0, clearCount > 0, 0 zero-byte ghosts, 0 quarantines, 0 errors
            $clearRaceDir = "{$directory}/concurrent-reserve-clear";
            $ClearRaceQueue = (new Queues(['path' => $clearRaceDir, 'clock' => $BacklogClock, 'visibility' => 60]))->fetch('default');
            for ($i = 0; $i < 20; $i++) {
               $ClearRaceQueue->enqueue(new Job(Recorder::class, ['clearSeed' => $i]));
            }
            foreach ($listJobs("{$clearRaceDir}/default/ready") as $file) {
               touch("{$clearRaceDir}/default/ready/{$file}", time() - 300);
            }

            $clearRaceGo = "{$clearRaceDir}/go.flag";
            $clearRaceProdDone = "{$clearRaceDir}/prod-done.flag";
            $clearRaceClearDone = "{$clearRaceDir}/clear-done.flag";
            $clearRaceFlags = [
               "{$clearRaceDir}/res-0.flag",
               "{$clearRaceDir}/res-1.flag",
               "{$clearRaceDir}/prod-0.flag",
               "{$clearRaceDir}/clr-0.flag",
            ];
            $clearReserveCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$claimed = 0;
$stopDeadline = microtime(true) + 10.0;
while (microtime(true) < $stopDeadline) {
   $Job = $Queue->reserve();
   if ($Job !== null) {
      $claimed++;
      continue;
   }
   if (is_file($argv[5]) === true && is_file($argv[6]) === true) {
      break;
   }
   usleep(250);
}
echo $claimed;
PHP;
            $clearProducerCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
$produced = 0;
for ($batch = 0; $batch < 12; $batch++) {
   for ($j = 0; $j < 10; $j++) {
      if ($Queue->enqueue(new Bootgly\ACI\Queues\Job(Bootgly\ACI\Queues\tests\Recorder::class, ['wave' => $batch, 'j' => $j])) === true) {
         $produced++;
      }
   }
   usleep(1500);
}
touch($argv[5]);
echo $produced;
PHP;
            $clearHammerCode = <<<'PHP'
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
$Queue = (new Bootgly\ACI\Queues([
   'path' => $argv[2],
   'clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000),
   'visibility' => 60,
]))->fetch('default');
touch($argv[3]);
$deadline = microtime(true) + 10.0;
while (is_file($argv[4]) === false && microtime(true) < $deadline) {
   usleep(1000);
}
usleep(2500);
$ok = 0;
$failed = 0;
$stopDeadline = microtime(true) + 10.0;
while (microtime(true) < $stopDeadline) {
   if ($Queue->clear() === true) {
      $ok++;
   }
   else {
      $failed++;
   }
   if ($ok >= 5 && is_file($argv[5]) === true) {
      break;
   }
   if ($ok >= 50) {
      break;
   }
   usleep(2000);
}
touch($argv[6]);
echo json_encode(['ok' => $ok, 'failed' => $failed]);
PHP;
            $clearRaceProcs = [];
            $clearRacePipes = [];
            foreach ($clearRaceFlags as $idx => $flag) {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $cmd = match ($idx) {
                  0, 1 => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $clearReserveCode, $root, $clearRaceDir, $flag, $clearRaceGo, $clearRaceProdDone, $clearRaceClearDone],
                  2 => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $clearProducerCode, $root, $clearRaceDir, $flag, $clearRaceGo, $clearRaceProdDone],
                  default => [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $clearHammerCode, $root, $clearRaceDir, $flag, $clearRaceGo, $clearRaceProdDone, $clearRaceClearDone],
               };
               $Proc = proc_open($cmd, $descriptors, $pipes);
               if ($Proc !== false) {
                  fclose($pipes[0]);
                  $clearRaceProcs[$idx] = $Proc;
                  $clearRacePipes[$idx] = $pipes;
               }
            }

            $armDeadline = microtime(true) + 5.0;
            while (microtime(true) < $armDeadline) {
               $allArmed = true;
               foreach ($clearRaceFlags as $flag) {
                  if (is_file($flag) === false) {
                     $allArmed = false;
                     break;
                  }
               }
               if ($allArmed === true) {
                  break;
               }
               usleep(2000);
            }
            touch($clearRaceGo);

            $clearRaceExits = [];
            $clearRaceStderrs = [];
            $clearRaceTotalClaimed = 0;
            $clearRaceProduced = 0;
            $clearRaceClearOk = 0;
            $clearRaceClearFailed = 0;
            foreach ($clearRaceProcs as $idx => $Proc) {
               $stdout = trim((string) stream_get_contents($clearRacePipes[$idx][1]));
               $clearRaceStderrs[] = trim((string) stream_get_contents($clearRacePipes[$idx][2]));
               fclose($clearRacePipes[$idx][1]);
               fclose($clearRacePipes[$idx][2]);
               $clearRaceExits[] = proc_close($Proc);
               if ($idx < 2) {
                  $clearRaceTotalClaimed += (int) $stdout;
               }
               elseif ($idx === 2) {
                  $clearRaceProduced = (int) $stdout;
               }
               else {
                  $decoded = json_decode($stdout, true);
                  if (is_array($decoded) === true) {
                     $clearRaceClearOk = (int) ($decoded['ok'] ?? 0);
                     $clearRaceClearFailed = (int) ($decoded['failed'] ?? 0);
                  }
               }
            }

            $clearRaceFailedAfter = $listAll("{$clearRaceDir}/default/failed");
            $clearRaceZeroBytes = 0;
            foreach (['ready', 'reserved', 'failed'] as $sub) {
               foreach ($listAll("{$clearRaceDir}/default/{$sub}") as $entry) {
                  if (filesize("{$clearRaceDir}/default/{$sub}/{$entry}") === 0) {
                     $clearRaceZeroBytes++;
                  }
               }
            }

            yield new Assertion(description: 'Concurrent reserve() vs tight-spin recover() on 250 backlogged jobs and continuous-wave producer/reserve/clear produce 0 zero-byte ghosts, 0 quarantines, and 0 uncaught exceptions')
               ->expect([
                  'backlogExits' => $backlogExits,
                  'backlogStderrs' => $backlogStderrs,
                  'backlogRecovered' => $backlogRecoveredSum,
                  'backlogRecoverAllRan' => $backlogRecoverAllRan,
                  'backlogClaimedCount' => count($backlogClaimedIds),
                  'backlogIdsMatch' => $backlogClaimedIds === $expectedBacklogIds,
                  'backlogReadyEmpty' => $backlogReadyAfter === [],
                  'backlogFailedEmpty' => $backlogFailedAfter === [],
                  'backlogReservedCount' => count($backlogReservedAll),
                  'backlogZeroBytes' => $backlogZeroBytes,
                  'backlogStagedLeftovers' => $backlogStagedLeftovers,
                  'clearRaceExits' => $clearRaceExits,
                  'clearRaceStderrs' => $clearRaceStderrs,
                  'clearRaceProduced' => $clearRaceProduced,
                  'clearRaceClaimedAny' => $clearRaceTotalClaimed > 0,
                  'clearRaceClearedAny' => $clearRaceClearOk > 0,
                  'clearRaceClearFailed' => $clearRaceClearFailed,
                  'clearRaceFailedEmpty' => $clearRaceFailedAfter === [],
                  'clearRaceZeroBytes' => $clearRaceZeroBytes,
               ], Op::Identical, [
                  'backlogExits' => [0, 0, 0, 0, 0],
                  'backlogStderrs' => ['', '', '', '', ''],
                  'backlogRecovered' => 0,
                  'backlogRecoverAllRan' => true,
                  'backlogClaimedCount' => 250,
                  'backlogIdsMatch' => true,
                  'backlogReadyEmpty' => true,
                  'backlogFailedEmpty' => true,
                  'backlogReservedCount' => 250,
                  'backlogZeroBytes' => 0,
                  'backlogStagedLeftovers' => 0,
                  'clearRaceExits' => [0, 0, 0, 0],
                  'clearRaceStderrs' => ['', '', '', ''],
                  'clearRaceProduced' => 120,
                  'clearRaceClaimedAny' => true,
                  'clearRaceClearedAny' => true,
                  'clearRaceClearFailed' => 0,
                  'clearRaceFailedEmpty' => true,
                  'clearRaceZeroBytes' => 0,
               ])
               ->assert();
         }

         // # 7. Permission-denied paths: reserve() rename, bury() failed/, recover() read-only reserved/, clear() read-only reserved/, release() read-only reserved/ & ready/
         if ($nonRoot === true) {
            $permDir = "{$directory}/perm-denied";
            $PermQueue = (new Queues(['path' => $permDir, 'clock' => $Clock, 'visibility' => 60]))->fetch('default');
            $PermJob = new Job(Recorder::class, ['perm' => true]);
            $PermQueue->enqueue($PermJob);
            mkdir("{$permDir}/default/reserved", 0700, true);
            chmod("{$permDir}/default/reserved", 0500);

            $renameThrew = '';
            try {
               $PermQueue->reserve();
            }
            catch (RuntimeException $Exception) {
               $renameThrew = $Exception->getMessage();
            }
            finally {
               chmod("{$permDir}/default/reserved", 0700);
            }

            // ! Now reserve succeeds, then make failed/ read-only so bury() returns false
            $PermReserved = $PermQueue->reserve();
            mkdir("{$permDir}/default/failed", 0700, true);
            chmod("{$permDir}/default/failed", 0500);
            try {
               $buryFailed = $PermReserved instanceof Job ? $PermQueue->bury($PermReserved) : true;
            }
            finally {
               chmod("{$permDir}/default/failed", 0700);
            }

            // ! Backdate the reserved file, make reserved/ read-only: recover() must throw (no ready/ duplication) and clear() must return false
            foreach ($listJobs("{$permDir}/default/reserved") as $file) {
               touch("{$permDir}/default/reserved/{$file}", time() - 300);
            }
            chmod("{$permDir}/default/reserved", 0500);
            $recoverPermThrew = '';
            $readyCountDuringRo = -1;
            $clearReadOnly = true;
            try {
               try {
                  $PermQueue->recover();
               }
               catch (RuntimeException $Exception) {
                  $recoverPermThrew = $Exception->getMessage();
               }
               $readyCountDuringRo = count($listJobs("{$permDir}/default/ready"));
               $clearReadOnly = $PermQueue->clear();
            }
            finally {
               chmod("{$permDir}/default/reserved", 0700);
            }
            $clearWritable = $PermQueue->clear();

            yield new Assertion(description: 'Permission-denied reserve()/recover() throw without duplicating, read-only failed/ fails bury(), and read-only reserved/ returns false from clear()')
               ->expect([
                  'renameThrew' => str_contains($renameThrew, 'Failed to reserve job file'),
                  'jobPreservedInReady' => $PermReserved instanceof Job && $PermReserved->id === $PermJob->id,
                  'buryFailed' => $buryFailed,
                  'recoverPermThrew' => str_contains($recoverPermThrew, 'Failed to claim expired reserved job file'),
                  'noReadyDuplication' => $readyCountDuringRo,
                  'clearReadOnly' => $clearReadOnly,
                  'clearWritable' => $clearWritable,
               ], Op::Identical, [
                  'renameThrew' => true,
                  'jobPreservedInReady' => true,
                  'buryFailed' => false,
                  'recoverPermThrew' => true,
                  'noReadyDuplication' => 0,
                  'clearReadOnly' => false,
                  'clearWritable' => true,
               ])
               ->assert();

            // ! File::release() under read-only reserved/ (0500) and read-only ready/ (0500):
            //   returns false, keeps attempts === 0, leaves zero .release-* orphans, and rolled-back .job stays completable
            $relPermDir = "{$directory}/release-perm";
            $RelPermQueue = (new Queues(['path' => $relPermDir, 'clock' => $Clock, 'visibility' => 60]))->fetch('default');
            $RelPermJob = new Job(Recorder::class, ['releasePerm' => true]);
            $RelPermQueue->enqueue($RelPermJob);
            $RelPermReserved = $RelPermQueue->reserve();

            chmod("{$relPermDir}/default/reserved", 0500);
            try {
               $releaseRoReserved = $RelPermReserved instanceof Job ? $RelPermQueue->release($RelPermReserved, 10) : true;
               $attemptsRoReserved = $RelPermReserved instanceof Job ? $RelPermReserved->attempts : -1;
               $roReservedEntries = $listAll("{$relPermDir}/default/reserved");
            }
            finally {
               chmod("{$relPermDir}/default/reserved", 0700);
            }
            $roReservedOrphans = 0;
            foreach ($roReservedEntries as $entry) {
               if (str_starts_with($entry, '.release-') === true) {
                  $roReservedOrphans++;
               }
            }

            chmod("{$relPermDir}/default/ready", 0500);
            try {
               $releaseRoReady = $RelPermReserved instanceof Job ? $RelPermQueue->release($RelPermReserved, 10) : true;
               $attemptsRoReady = $RelPermReserved instanceof Job ? $RelPermReserved->attempts : -1;
               $roReadyReservedEntries = $listAll("{$relPermDir}/default/reserved");
               $roReadyReadyEntries = $listAll("{$relPermDir}/default/ready");
            }
            finally {
               chmod("{$relPermDir}/default/ready", 0700);
            }
            $roReadyOrphans = 0;
            foreach ($roReadyReservedEntries as $entry) {
               if (str_starts_with($entry, '.release-') === true) {
                  $roReadyOrphans++;
               }
            }
            $completableAfterRoReady = $RelPermReserved instanceof Job && $RelPermQueue->complete($RelPermReserved);
            $reservedLeftAfterComplete = $listAll("{$relPermDir}/default/reserved");

            yield new Assertion(description: 'File::release() on read-only reserved/ or ready/ returns false with zero attempts mutation, zero .release-* orphans, and rolled-back job still completable')
               ->expect([
                  'releaseRoReserved' => $releaseRoReserved,
                  'attemptsRoReserved' => $attemptsRoReserved,
                  'roReservedOrphans' => $roReservedOrphans,
                  'releaseRoReady' => $releaseRoReady,
                  'attemptsRoReady' => $attemptsRoReady,
                  'roReadyOrphans' => $roReadyOrphans,
                  'roReadyReadyEmpty' => $roReadyReadyEntries === [],
                  'completableAfterRoReady' => $completableAfterRoReady,
                  'reservedLeftAfterComplete' => $reservedLeftAfterComplete,
               ], Op::Identical, [
                  'releaseRoReserved' => false,
                  'attemptsRoReserved' => 0,
                  'roReservedOrphans' => 0,
                  'releaseRoReady' => false,
                  'attemptsRoReady' => 0,
                  'roReadyOrphans' => 0,
                  'roReadyReadyEmpty' => true,
                  'completableAfterRoReady' => true,
                  'reservedLeftAfterComplete' => [],
               ])
               ->assert();
         }

         // # 8. Project storage context safety: fresh-kit missing storage/ creates 0755 storage+projects, symlinked storage/projects refuses fail-closed
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $root = dirname(__DIR__, 4);
            $freshKit = "{$directory}/fresh-kit";
            $freshStorage = "{$freshKit}/storage";
            mkdir($freshKit, 0755, true);
            chmod($freshKit, 0755);

            $symKit = "{$directory}/sym-kit";
            $symStorage = "{$symKit}/storage";
            $outsideDir = "{$directory}/outside-target";
            mkdir($symStorage, 0755, true);
            chmod($symStorage, 0755);
            mkdir($outsideDir, 0755, true);
            chmod($outsideDir, 0755);
            symlink($outsideDir, "{$symStorage}/projects");

            $runStorageProbe = static function (string $storagePath, string $project) use ($root): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
Bootgly\ABI\Context::bind($argv[3]);
$Queue = (new Bootgly\ACI\Queues(['clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000)]))->fetch('default');
$result = ['enqueued' => false, 'threw' => false];
try {
   $result['enqueued'] = $Queue->enqueue(new Bootgly\ACI\Queues\Job(Bootgly\ACI\Queues\tests\Recorder::class, ['p' => $argv[3]]));
}
catch (RuntimeException) {
   $result['threw'] = true;
}
echo json_encode($result);
PHP;
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $Proc = proc_open([PHP_BINARY, '-r', $probeCode, $root, $storagePath, $project], $descriptors, $pipes);
               if ($Proc === false) {
                  return ['exit' => -1, 'data' => null];
               }
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               $exit = proc_close($Proc);

               return [
                  'exit' => $exit,
                  'data' => json_decode($stdout, true),
               ];
            };

            $preSymKit = "{$directory}/pre-sym-kit";
            $preSymStorage = "{$preSymKit}/storage";
            $preOutsideDir = "{$directory}/pre-outside-target";
            mkdir($preSymStorage, 0755, true);
            chmod($preSymStorage, 0755);
            mkdir("{$preOutsideDir}/EvilApp/queues/default/ready", 0700, true);
            mkdir("{$preOutsideDir}/EvilApp/queues/default/reserved", 0700, true);
            chmod($preOutsideDir, 0755);
            symlink($preOutsideDir, "{$preSymStorage}/projects");

            $wideKit = "{$directory}/wide-kit";
            $wideStorage = "{$wideKit}/storage";
            mkdir("{$wideStorage}/projects/EvilApp/queues/default/ready", 0700, true);
            mkdir("{$wideStorage}/projects/EvilApp/queues/default/reserved", 0700, true);
            chmod($wideStorage, 0755);
            chmod("{$wideStorage}/projects", 0755);
            chmod("{$wideStorage}/projects/EvilApp", 0777);

            $SeedReadyJob = new Job(Recorder::class, ['seeded' => 'ready']);
            $SeedReadyJob->postpone(1_700_000_000);
            $seedReadyName = "01700000000-0000000000000001-{$SeedReadyJob->id}.job";
            file_put_contents("{$preOutsideDir}/EvilApp/queues/default/ready/{$seedReadyName}", serialize($SeedReadyJob));
            file_put_contents("{$wideStorage}/projects/EvilApp/queues/default/ready/{$seedReadyName}", serialize($SeedReadyJob));

            $SeedReservedJob = new Job(Recorder::class, ['seeded' => 'reserved']);
            $SeedReservedJob->postpone(1_700_000_000);
            $seedReservedName = "01700000000-0000000000000002-{$SeedReservedJob->id}.job";
            file_put_contents("{$preOutsideDir}/EvilApp/queues/default/reserved/{$seedReservedName}", serialize($SeedReservedJob));
            touch("{$preOutsideDir}/EvilApp/queues/default/reserved/{$seedReservedName}", time() - 300);
            file_put_contents("{$wideStorage}/projects/EvilApp/queues/default/reserved/{$seedReservedName}", serialize($SeedReservedJob));
            touch("{$wideStorage}/projects/EvilApp/queues/default/reserved/{$seedReservedName}", time() - 300);
            $seedReservedB64 = base64_encode(serialize($SeedReservedJob));

            $roKit = "{$directory}/ro-kit";
            $roStorage = "{$roKit}/storage";
            mkdir("{$roStorage}/projects", 0755, true);
            chmod($roStorage, 0755);
            chmod("{$roStorage}/projects", 0555);

            $runUnsafeQueueProbe = static function (string $storagePath, string $project, string $jobB64) use ($root): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
Bootgly\ABI\Context::bind($argv[3]);
$Queue = (new Bootgly\ACI\Queues(['clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000)]))->fetch('default');
$Seeded = unserialize((string) base64_decode($argv[4], true), ['allowed_classes' => [Bootgly\ACI\Queues\Job::class]]);
$result = [
   'enqueued' => false,
   'enqueueThrew' => false,
   'reserved' => false,
   'reserveThrew' => false,
   'countThrew' => false,
   'recoverThrew' => false,
   'clearThrew' => false,
   'completeThrew' => false,
   'releaseThrew' => false,
   'buryThrew' => false,
];
try {
   $result['enqueued'] = $Queue->enqueue(new Bootgly\ACI\Queues\Job(Bootgly\ACI\Queues\tests\Recorder::class, ['p' => $argv[3]]));
}
catch (RuntimeException) {
   $result['enqueueThrew'] = true;
}
try {
   $result['reserved'] = $Queue->reserve() !== null;
}
catch (RuntimeException) {
   $result['reserveThrew'] = true;
}
try {
   $Queue->count();
}
catch (RuntimeException) {
   $result['countThrew'] = true;
}
try {
   $Queue->recover();
}
catch (RuntimeException) {
   $result['recoverThrew'] = true;
}
try {
   $Queue->clear();
}
catch (RuntimeException) {
   $result['clearThrew'] = true;
}
try {
   if ($Seeded instanceof Bootgly\ACI\Queues\Job) {
      $Queue->complete($Seeded);
   }
}
catch (RuntimeException) {
   $result['completeThrew'] = true;
}
try {
   if ($Seeded instanceof Bootgly\ACI\Queues\Job) {
      $Queue->release($Seeded, 10);
   }
}
catch (RuntimeException) {
   $result['releaseThrew'] = true;
}
try {
   if ($Seeded instanceof Bootgly\ACI\Queues\Job) {
      $Queue->bury($Seeded);
   }
}
catch (RuntimeException) {
   $result['buryThrew'] = true;
}
echo json_encode($result);
PHP;
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $Proc = proc_open([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $probeCode, $root, $storagePath, $project, $jobB64], $descriptors, $pipes);
               if ($Proc === false) {
                  return ['exit' => -1, 'data' => null];
               }
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               $exit = proc_close($Proc);

               return [
                  'exit' => $exit,
                  'data' => json_decode($stdout, true),
               ];
            };

            $runReadOnlyQueueProbe = static function (string $storagePath, string $project) use ($root): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
Bootgly\ABI\Context::bind($argv[3]);
$Queue = (new Bootgly\ACI\Queues(['clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000)]))->fetch('default');
$Dummy = new Bootgly\ACI\Queues\Job(Bootgly\ACI\Queues\tests\Recorder::class, ['ro' => true]);
$Dummy->postpone(1_700_000_000);
$threw = '';
$result = [
   'count' => -1,
   'reserveNull' => false,
   'recover' => -1,
   'clear' => false,
   'complete' => true,
   'release' => true,
   'bury' => true,
   'threw' => '',
];
try {
   $result['count'] = $Queue->count();
   $result['reserveNull'] = $Queue->reserve() === null;
   $result['recover'] = $Queue->recover();
   $result['clear'] = $Queue->clear();
   $result['complete'] = $Queue->complete($Dummy);
   $result['release'] = $Queue->release($Dummy, 10);
   $result['bury'] = $Queue->bury($Dummy);
}
catch (Throwable $Exception) {
   $threw = $Exception->getMessage();
}
$result['threw'] = $threw;
echo json_encode($result);
PHP;
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $Proc = proc_open([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $probeCode, $root, $storagePath, $project], $descriptors, $pipes);
               if ($Proc === false) {
                  return ['exit' => -1, 'data' => null];
               }
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               $exit = proc_close($Proc);

               return [
                  'exit' => $exit,
                  'data' => json_decode($stdout, true),
               ];
            };

            try {
               $freshProbe = $runStorageProbe($freshStorage, 'FreshApp');
               $symProbe = $runStorageProbe($symStorage, 'EvilApp');
               $preSymProbe = $runUnsafeQueueProbe($preSymStorage, 'EvilApp', $seedReservedB64);
               $wideProbe = $runUnsafeQueueProbe($wideStorage, 'EvilApp', $seedReservedB64);
               $roProbe = $runReadOnlyQueueProbe($roStorage, 'ReadOnlyApp');

               clearstatcache(true);
               $freshStorageMode = is_dir($freshStorage) === true ? ((int) fileperms($freshStorage) & 0777) : -1;
               $freshProjectsMode = is_dir("{$freshStorage}/projects") === true ? ((int) fileperms("{$freshStorage}/projects") & 0777) : -1;
               $freshReadyMode = is_dir("{$freshStorage}/projects/FreshApp/queues/default/ready") === true
                  ? ((int) fileperms("{$freshStorage}/projects/FreshApp/queues/default/ready") & 0777)
                  : -1;
               $outsideEntries = $listAll($outsideDir);
               $preOutsideReady = $listAll("{$preOutsideDir}/EvilApp/queues/default/ready");
               $preOutsideReserved = $listAll("{$preOutsideDir}/EvilApp/queues/default/reserved");
               $preOutsideFailed = $listAll("{$preOutsideDir}/EvilApp/queues/default/failed");
               $wideReady = $listAll("{$wideStorage}/projects/EvilApp/queues/default/ready");
               $wideReserved = $listAll("{$wideStorage}/projects/EvilApp/queues/default/reserved");
               $wideFailed = $listAll("{$wideStorage}/projects/EvilApp/queues/default/failed");
               $roProjectsEntries = $listAll("{$roStorage}/projects");

               yield new Assertion(description: 'Fresh-kit missing storage/ creates 0755 storage/ and storage/projects/, while symlinked storage/projects throws without creating anything outside')
                  ->expect([
                     'freshExit' => $freshProbe['exit'],
                     'freshEnqueued' => is_array($freshProbe['data']) ? ($freshProbe['data']['enqueued'] ?? false) : false,
                     'freshThrew' => is_array($freshProbe['data']) ? ($freshProbe['data']['threw'] ?? true) : true,
                     'freshStorageMode' => $freshStorageMode,
                     'freshProjectsMode' => $freshProjectsMode,
                     'freshReadyMode' => $freshReadyMode,
                     'symExit' => $symProbe['exit'],
                     'symEnqueued' => is_array($symProbe['data']) ? ($symProbe['data']['enqueued'] ?? true) : true,
                     'symThrew' => is_array($symProbe['data']) ? ($symProbe['data']['threw'] ?? false) : false,
                     'outsideUntouched' => $outsideEntries,
                  ], Op::Identical, [
                     'freshExit' => 0,
                     'freshEnqueued' => true,
                     'freshThrew' => false,
                     'freshStorageMode' => 0755,
                     'freshProjectsMode' => 0755,
                     'freshReadyMode' => 0700,
                     'symExit' => 0,
                     'symEnqueued' => false,
                     'symThrew' => true,
                     'outsideUntouched' => [],
                  ])
                  ->assert();

               yield new Assertion(description: 'Pre-existing queue dirs behind symlinked storage/projects or 0777 storage/projects/<scope> throw on all queue operations and leave seeded files intact')
                  ->expect([
                     'preSymExit' => $preSymProbe['exit'],
                     'preSymData' => $preSymProbe['data'],
                     'preOutsideReady' => $preOutsideReady,
                     'preOutsideReserved' => $preOutsideReserved,
                     'preOutsideFailed' => $preOutsideFailed,
                     'wideExit' => $wideProbe['exit'],
                     'wideData' => $wideProbe['data'],
                     'wideReady' => $wideReady,
                     'wideReserved' => $wideReserved,
                     'wideFailed' => $wideFailed,
                  ], Op::Identical, [
                     'preSymExit' => 0,
                     'preSymData' => [
                        'enqueued' => false,
                        'enqueueThrew' => true,
                        'reserved' => false,
                        'reserveThrew' => true,
                        'countThrew' => true,
                        'recoverThrew' => true,
                        'clearThrew' => true,
                        'completeThrew' => true,
                        'releaseThrew' => true,
                        'buryThrew' => true,
                     ],
                     'preOutsideReady' => [$seedReadyName],
                     'preOutsideReserved' => [$seedReservedName],
                     'preOutsideFailed' => [],
                     'wideExit' => 0,
                     'wideData' => [
                        'enqueued' => false,
                        'enqueueThrew' => true,
                        'reserved' => false,
                        'reserveThrew' => true,
                        'countThrew' => true,
                        'recoverThrew' => true,
                        'clearThrew' => true,
                        'completeThrew' => true,
                        'releaseThrew' => true,
                        'buryThrew' => true,
                     ],
                     'wideReady' => [$seedReadyName],
                     'wideReserved' => [$seedReservedName],
                     'wideFailed' => [],
                  ])
                  ->assert();

               yield new Assertion(description: 'Non-writable 0555 storage/projects allows read-only/empty queue queries (count, reserve, recover, clear, complete, release, bury) without throwing or mutating disk')
                  ->expect([
                     'roExit' => $roProbe['exit'],
                     'roData' => $roProbe['data'],
                     'roProjectsEntries' => $roProjectsEntries,
                  ], Op::Identical, [
                     'roExit' => 0,
                     'roData' => [
                        'count' => 0,
                        'reserveNull' => true,
                        'recover' => 0,
                        'clear' => true,
                        'complete' => false,
                        'release' => false,
                        'bury' => false,
                        'threw' => '',
                     ],
                     'roProjectsEntries' => [],
                  ])
                  ->assert();
            }
            finally {
               @unlink("{$symStorage}/projects");
               @unlink("{$preSymStorage}/projects");
               @chmod("{$wideStorage}/projects/EvilApp", 0700);
               @chmod("{$roStorage}/projects", 0755);
            }
         }

         // # 9. Hardlinked files in reserved/ (unexpired or expired) are quarantined immediately by recover() without requeuing into ready/
         if (DIRECTORY_SEPARATOR !== '\\') {
            $hardResDir = "{$directory}/recover-hardlink-reserved";
            $HardResQueue = (new Queues(['path' => $hardResDir, 'clock' => $Clock, 'visibility' => 60]))->fetch('default');
            $hardResReserved = "{$hardResDir}/default/reserved";
            mkdir($hardResReserved, 0700, true);

            // @ 9a. Unexpired (fresh mtime) hardlinked file in reserved/ is quarantined immediately rather than skipped
            $FreshHardJob = new Job(Recorder::class, ['hardlink' => 'fresh-reserved']);
            $FreshHardJob->postpone(1_700_000_000);
            $freshHardBytes = serialize($FreshHardJob);
            $freshExternal = "{$hardResDir}/external-reserved-fresh.job";
            file_put_contents($freshExternal, $freshHardBytes);
            touch($freshExternal, time());

            $freshHardName = "01700000000-0000000000000001-{$FreshHardJob->id}.job";
            $freshLinked = @link($freshExternal, "{$hardResReserved}/{$freshHardName}");

            $freshHardThrew = '';
            try {
               $HardResQueue->recover();
            }
            catch (RuntimeException $Exception) {
               $freshHardThrew = $Exception->getMessage();
            }

            clearstatcache(true);
            $freshReservedAfter = $listAll($hardResReserved);
            $freshReadyAfter = $listAll("{$hardResDir}/default/ready");
            $freshQuarantined = is_file("{$hardResDir}/default/failed/corrupt-{$freshHardName}");
            $freshReserveNull = $HardResQueue->reserve() === null;
            $freshExternalExists = is_file($freshExternal);
            $freshExternalIntact = (string) @file_get_contents($freshExternal) === $freshHardBytes;

            // @ 9b. Expired (backdated past TTL) hardlinked file in reserved/ is quarantined rather than requeued into ready/
            $ExpHardJob = new Job(Recorder::class, ['hardlink' => 'expired-reserved']);
            $ExpHardJob->postpone(1_700_000_000);
            $expHardBytes = serialize($ExpHardJob);
            $expExternal = "{$hardResDir}/external-reserved-expired.job";
            file_put_contents($expExternal, $expHardBytes);

            $expHardName = "01700000000-0000000000000002-{$ExpHardJob->id}.job";
            $expLinked = @link($expExternal, "{$hardResReserved}/{$expHardName}");
            touch("{$hardResReserved}/{$expHardName}", time() - 300);

            $expHardThrew = '';
            try {
               $HardResQueue->recover();
            }
            catch (RuntimeException $Exception) {
               $expHardThrew = $Exception->getMessage();
            }

            clearstatcache(true);
            $expReservedAfter = $listAll($hardResReserved);
            $expReadyAfter = $listAll("{$hardResDir}/default/ready");
            $expQuarantined = is_file("{$hardResDir}/default/failed/corrupt-{$expHardName}");
            $expReserveNull = $HardResQueue->reserve() === null;
            $expExternalExists = is_file($expExternal);
            $expExternalIntact = (string) @file_get_contents($expExternal) === $expHardBytes;

            yield new Assertion(description: 'recover() quarantines both fresh (unexpired) and expired hardlinked files in reserved/ into failed/ without requeuing into ready/ or altering external targets')
               ->expect([
                  'freshLinked' => $freshLinked,
                  'freshThrew' => str_contains($freshHardThrew, 'Quarantined corrupt reserved job file'),
                  'freshReservedEmpty' => $freshReservedAfter === [],
                  'freshReadyEmpty' => $freshReadyAfter === [],
                  'freshQuarantined' => $freshQuarantined,
                  'freshReserveNull' => $freshReserveNull,
                  'freshExternalExists' => $freshExternalExists,
                  'freshExternalIntact' => $freshExternalIntact,
                  'expLinked' => $expLinked,
                  'expThrew' => str_contains($expHardThrew, 'Quarantined corrupt reserved job file'),
                  'expReservedEmpty' => $expReservedAfter === [],
                  'expReadyEmpty' => $expReadyAfter === [],
                  'expQuarantined' => $expQuarantined,
                  'expReserveNull' => $expReserveNull,
                  'expExternalExists' => $expExternalExists,
                  'expExternalIntact' => $expExternalIntact,
               ], Op::Identical, [
                  'freshLinked' => true,
                  'freshThrew' => true,
                  'freshReservedEmpty' => true,
                  'freshReadyEmpty' => true,
                  'freshQuarantined' => true,
                  'freshReserveNull' => true,
                  'freshExternalExists' => true,
                  'freshExternalIntact' => true,
                  'expLinked' => true,
                  'expThrew' => true,
                  'expReservedEmpty' => true,
                  'expReadyEmpty' => true,
                  'expQuarantined' => true,
                  'expReserveNull' => true,
                  'expExternalExists' => true,
                  'expExternalIntact' => true,
               ])
               ->assert();
         }

         // # 10. File::prepare() throws RuntimeException when directory creation fails (file obstacle or unwritable parent) and verify() appends Context::$reason
         $blockerPath = "{$directory}/prepare-file-obstacle";
         file_put_contents($blockerPath, 'not-a-dir');
         $BlockerQueue = (new Queues(['path' => $blockerPath, 'clock' => $Clock]))->fetch('default');
         $blockerMessage = '';
         try {
            $BlockerQueue->enqueue(new Job(Recorder::class, ['obstacle' => true]));
         }
         catch (RuntimeException $Exception) {
            $blockerMessage = $Exception->getMessage();
         }

         $parentThrewExpected = true;
         $parentMessage = '';
         if (DIRECTORY_SEPARATOR !== '\\' && $nonRoot === true) {
            $unwritableParent = "{$directory}/unwritable-parent";
            mkdir($unwritableParent, 0700, true);
            chmod($unwritableParent, 0500);
            try {
               $UnwritableQueue = (new Queues(['path' => $unwritableParent, 'clock' => $Clock]))->fetch('default');
               $UnwritableQueue->enqueue(new Job(Recorder::class, ['unwritable' => true]));
            }
            catch (RuntimeException $Exception) {
               $parentMessage = $Exception->getMessage();
            }
            finally {
               chmod($unwritableParent, 0700);
            }
            $parentThrewExpected = $parentMessage === "Failed to create queue directory: {$unwritableParent}/default/ready";
         }

         $reasonIncluded = true;
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $root = dirname(__DIR__, 4);
            $reasonKit = "{$directory}/reason-kit";
            $reasonStorage = "{$reasonKit}/storage";
            $reasonTarget = "{$directory}/reason-target";
            mkdir($reasonStorage, 0755, true);
            chmod($reasonStorage, 0755);
            mkdir($reasonTarget, 0755, true);
            chmod($reasonTarget, 0755);
            symlink($reasonTarget, "{$reasonStorage}/projects");

            try {
               $reasonCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
require $argv[1] . '/Bootgly/ACI/Queues/tests/Recorder.php';
Bootgly\ABI\Context::bind('ReasonApp');
$Queue = (new Bootgly\ACI\Queues(['clock' => new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_700_000_000)]))->fetch('default');
try {
   $Queue->enqueue(new Bootgly\ACI\Queues\Job(Bootgly\ACI\Queues\tests\Recorder::class));
   echo '';
}
catch (RuntimeException $Exception) {
   echo $Exception->getMessage();
}
PHP;
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $ReasonProc = proc_open([PHP_BINARY, '-r', $reasonCode, $root, $reasonStorage], $descriptors, $reasonPipes);
               $reasonMessage = '';
               if ($ReasonProc !== false) {
                  fclose($reasonPipes[0]);
                  $reasonMessage = trim((string) stream_get_contents($reasonPipes[1]));
                  fclose($reasonPipes[1]);
                  fclose($reasonPipes[2]);
                  proc_close($ReasonProc);
               }
               $reasonIncluded = str_contains($reasonMessage, 'Queue directory could not be prepared safely:')
                  && str_contains($reasonMessage, 'is a symbolic link');
            }
            finally {
               @unlink("{$reasonStorage}/projects");
            }
         }

         yield new Assertion(description: 'File::prepare() throws RuntimeException on file obstacle or unwritable parent, and verify() appends Context::$reason')
            ->expect([
               'blockerMessage' => $blockerMessage,
               'parentThrewExpected' => $parentThrewExpected,
               'reasonIncluded' => $reasonIncluded,
            ], Op::Identical, [
               'blockerMessage' => "Failed to create queue directory: {$blockerPath}/default/ready",
               'parentThrewExpected' => true,
               'reasonIncluded' => true,
            ])
            ->assert();
      }
      finally {
         umask($previousUmask);
         remove_recursively($directory);
      }
   }),
);
