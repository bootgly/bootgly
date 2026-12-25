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


use function assert;
use function base64_encode;
use function count;
use function enum_exists;
use function file_put_contents;
use function in_array;
use function is_file;
use function microtime;
use function mkdir;
use function preg_replace;
use function serialize;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function str_repeat;
use function strlen;
use function unserialize;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Drivers\Database;
use Bootgly\ACI\Queues\Drivers\Redis;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/Recorder.php';


return new Test(
   description: 'H-QUEUE-1: job decode blocks enum E:, foreign O:/C: and S: payloads before autoloading across File, Redis and Database drivers, while keeping mimicking string payloads intact',
   test: function () {
      $dir = Temporaries::reserve('queue-h-queue-1');
      $autoloaded = [];
      $Loader = static function (string $class) use (&$autoloaded): void {
         $autoloaded[] = $class;
      };
      spl_autoload_register($Loader, true, true);

      try {
         // # 1. Job::__construct() enforces scalar/null/array-only payloads
         $rejectedObj = false;
         try {
            new Job(Recorder::class, ['bad' => new stdClass()]);
         }
         catch (InvalidArgumentException) {
            $rejectedObj = true;
         }

         $rejectedEnum = false;
         try {
            new Job(Recorder::class, ['bad' => Events::Failed]);
         }
         catch (InvalidArgumentException) {
            $rejectedEnum = true;
         }

         $rejectedNested = false;
         try {
            new Job(Recorder::class, ['deep' => ['list' => [new stdClass()]]]);
         }
         catch (InvalidArgumentException) {
            $rejectedNested = true;
         }

         yield assert(
            assertion: $rejectedObj === true && $rejectedEnum === true && $rejectedNested === true,
            description: 'Job::__construct() refuses objects and enums anywhere in the payload'
         );

         // # 2. Build hostile blobs: top-level unloaded E:, nested unloaded E: in Job::$payload, nested loaded E: in Job::$payload, nested O:, S: escaped string
         $synthEnum = 'Bootgly\\Tests\\Synth\\NeverLoadedQueueEnum';
         $loadedEnum = Events::class;

         $topEnumBytes = 'E:' . (strlen($synthEnum) + 5) . ':"' . $synthEnum . ':Case";';
         $nestedUnloadedEnumBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":5:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:1:{s:1:"k";' . $topEnumBytes . '}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000001";}';
         $nestedLoadedEnumBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":5:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:1:{s:1:"k";E:' . (strlen($loadedEnum) + 7) . ':"' . $loadedEnum . ':Failed";}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000002";}';
         $nestedObjectBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":5:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:1:{s:1:"k";O:8:"stdClass":0:{}}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000003";}';
         $escapedStringBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":5:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:1:{S:1:"k";s:2:"ok";}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000004";}';
         // Hostile C: Serializable body embedding an unloaded E: token (kills C: detection mutants)
         $cInnerBody = 'x:i:0;a:1:{s:1:"e";' . $topEnumBytes . '};m:a:0:{}';
         $hostileCBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":5:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:1:{s:1:"c";C:11:"ArrayObject":' . strlen($cInnerBody) . ':{' . $cInnerBody . '}}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000005";}';
         // Extra-property C: where E: is NOT preceded by `;` (only $hasBody=true catches it!)
         $cExtraBody = 'x:i:0;a:1:{' . $topEnumBytes . 'i:1;};m:a:0:{}';
         $extraPropertyCBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":6:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:0:{}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000008";'
            . 's:5:"extra";C:11:"ArrayObject":' . strlen($cExtraBody) . ':{' . $cExtraBody . '}}';
         // Extra-property lowercase r:1; reference (only lowercase r: check catches it!)
         $extraPropertyLowerRefBytes = 'O:22:"Bootgly\\ACI\\Queues\\Job":6:{'
            . 's:7:"Handler";s:' . strlen(Recorder::class) . ':"' . Recorder::class . '";'
            . 's:7:"payload";a:0:{}'
            . 's:8:"attempts";i:0;s:9:"available";i:0;s:2:"id";s:16:"deadbeef00000009";'
            . 's:5:"extra";r:1;}';
         // Hostile depth-35 PHP R: reference DAG (~835 bytes, would take 2^35 steps if unguarded!)
         $dagNode = [1, 1];
         for ($d = 0; $d < 35; $d++) {
            $dagNext = [&$dagNode, &$dagNode];
            unset($dagNode);
            $dagNode = $dagNext;
            unset($dagNext);
         }
         $dagHolder = (object) [
            'Handler' => Recorder::class,
            'payload' => $dagNode,
            'attempts' => 0,
            'available' => 1,
            'id' => 'deadbeef00000006',
         ];
         $dagBytes = (string) preg_replace(
            '/^O:8:"stdClass":/',
            'O:' . strlen(Job::class) . ':"' . Job::class . '":',
            serialize($dagHolder),
            1
         );

         // # 3. File driver — planted records are quarantined and NEVER hit the autoloader
         $fileStore = "{$dir}/file";
         $readyDir = "{$fileStore}/default/ready";
         mkdir($readyDir, 0775, true);
         $FileQueue = (new Queues(['driver' => 'file', 'path' => $fileStore]))->fetch('default');

         $fileCases = [
            '00000000001-top-enum.job' => $topEnumBytes,
            '00000000002-nested-unloaded.job' => $nestedUnloadedEnumBytes,
            '00000000003-nested-loaded.job' => $nestedLoadedEnumBytes,
            '00000000004-nested-obj.job' => $nestedObjectBytes,
            '00000000005-escaped.job' => $escapedStringBytes,
            '00000000006-serializable-c.job' => $hostileCBytes,
            '00000000007-dag-ref.job' => $dagBytes,
            '00000000008-extra-c.job' => $extraPropertyCBytes,
            '00000000009-extra-lower-r.job' => $extraPropertyLowerRefBytes,
         ];
         $fileAllRejected = true;
         $autoloaded = [];
         $dagElapsed = 0.0;

         foreach ($fileCases as $fileName => $blob) {
            file_put_contents("{$readyDir}/{$fileName}", $blob);
            $t0 = microtime(true);
            $threw = false;
            try {
               $FileQueue->reserve();
            }
            catch (RuntimeException) {
               $threw = true;
            }
            if ($fileName === '00000000007-dag-ref.job') {
               $dagElapsed = microtime(true) - $t0;
            }

            if ($threw === false || is_file("{$fileStore}/default/failed/corrupt-{$fileName}") === false) {
               $fileAllRejected = false;
            }
         }

         yield assert(
            assertion: $fileAllRejected === true
               && $dagElapsed < 0.05
               && in_array($synthEnum, $autoloaded, true) === false
               && enum_exists($synthEnum, false) === false,
            description: 'File driver quarantines top-level E:, nested unloaded/loaded E:, nested O:, S:, hostile/extra-property C:, extra-property r:1; and depth-35 R: DAG (<50ms) without invoking the autoloader'
         );

         // # 4. Redis driver — load() delegates to shared Driver::decode() and refuses every hostile blob without autoloading
         $RedisDriver = new Redis(new Config(['driver' => 'redis']));
         $RedisLoad = new ReflectionMethod($RedisDriver, 'load');
         $autoloaded = [];
         $redisResults = [];
         $redisDagElapsed = 0.0;
         foreach ($fileCases as $label => $blob) {
            $t0 = microtime(true);
            $redisResults[$label] = $RedisLoad->invoke($RedisDriver, $blob);
            if ($label === '00000000007-dag-ref.job') {
               $redisDagElapsed = microtime(true) - $t0;
            }
         }

         yield assert(
            assertion: $redisResults === [
               '00000000001-top-enum.job' => null,
               '00000000002-nested-unloaded.job' => null,
               '00000000003-nested-loaded.job' => null,
               '00000000004-nested-obj.job' => null,
               '00000000005-escaped.job' => null,
               '00000000006-serializable-c.job' => null,
               '00000000007-dag-ref.job' => null,
               '00000000008-extra-c.job' => null,
               '00000000009-extra-lower-r.job' => null,
            ]
               && $redisDagElapsed < 0.05
               && in_array($synthEnum, $autoloaded, true) === false,
            description: 'Redis driver load() blocks E:, O:, S:, C:, r:1; and depth-35 R: DAG (<50ms) without invoking the autoloader'
         );

         // # 5. Database driver — planted hostile base64 payload is quarantined and NEVER hits the autoloader
         $quarantined = 0;
         $index = 0;
         $dbBlobs = [$topEnumBytes, $nestedUnloadedEnumBytes, $nestedLoadedEnumBytes, $nestedObjectBytes, $escapedStringBytes, $hostileCBytes, $dagBytes, $extraPropertyCBytes, $extraPropertyLowerRefBytes];
         $DbRunner = static function (string $SQL, array $params = []) use (&$index, &$quarantined, $dbBlobs): array {
            if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
               $blob = $dbBlobs[$index] ?? null;
               $index++;
               if ($blob === null) {
                  return ['rows' => [], 'affected' => 0];
               }

               return [
                  'rows' => [[
                     'id' => $index,
                     'payload' => base64_encode($blob),
                     'claim_token' => $params[2],
                  ]],
                  'affected' => 1,
               ];
            }
            if (str_contains($SQL, "SET \"status\" = 'failed'")) {
               $quarantined++;

               return ['rows' => [], 'affected' => 1];
            }

            return ['rows' => [], 'affected' => 0];
         };

         $DbDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'pgsql',
            'runner' => $DbRunner,
         ]));
         $autoloaded = [];
         $dbRejected = 0;
         for ($i = 0; $i < count($dbBlobs); $i++) {
            try {
               $DbDriver->reserve('default');
            }
            catch (RuntimeException) {
               $dbRejected++;
            }
         }

         yield assert(
            assertion: $dbRejected === count($dbBlobs)
               && $quarantined === count($dbBlobs)
               && in_array($synthEnum, $autoloaded, true) === false,
            description: 'Database driver quarantines every hostile E:/O:/S: payload without invoking the autoloader'
         );

         // # 6. Benign payload string mimicking ;E:, ;O:, C:, R: and r: tokens alongside bool/float/null decodes cleanly (zero false positives)
         $mimic = [
            'note' => ';E:29:"Bootgly\\API\\Environments:Prod"; and ;O:8:"stdClass":0:{} and C:5:"Fake":0:{} and R:2; r:3;',
            'binary' => "a\0b\xFF\xFE\x80",
            'flag' => true,
            'off' => false,
            'ratio' => 3.14,
            'empty' => null,
         ];
         $MimicJob = new Job(Recorder::class, $mimic);
         $FileQueue->enqueue($MimicJob);
         $Reserved = $FileQueue->reserve();
         $RedisDecoded = $RedisLoad->invoke($RedisDriver, serialize($MimicJob));

         yield assert(
            assertion: $Reserved instanceof Job
               && $Reserved->payload === $mimic
               && $RedisDecoded instanceof Job
               && $RedisDecoded->payload === $mimic,
            description: 'Benign payloads containing literal ;E:/;O:/C:/R:/r: strings and binary bytes decode cleanly with zero false positives'
         );

         // # 7. Payload depth boundary aligns with Driver::decode() max_depth (Job::DEPTH = 255 accepted & decodes; 256 refused),
         //      and Job::verify() handles in-memory PHP reference DAGs in O(N) while rejecting cycles and over-depth DAGs
         $maxPayload = 'leaf';
         for ($d = 0; $d < Job::DEPTH; $d++) {
            $maxPayload = [$maxPayload];
         }
         $overPayload = [$maxPayload];

         $maxEmpty = [];
         for ($d = 1; $d < Job::DEPTH; $d++) {
            $maxEmpty = [$maxEmpty];
         }
         $overEmpty = [$maxEmpty];

         $MaxJob = new Job(Recorder::class, $maxPayload);
         $FileQueue->enqueue($MaxJob);
         $MaxDecoded = $FileQueue->reserve();
         $MaxEmptyJob = new Job(Recorder::class, $maxEmpty);
         $FileQueue->enqueue($MaxEmptyJob);
         $MaxEmptyDecoded = $FileQueue->reserve();

         $overThrew = false;
         try {
            new Job(Recorder::class, $overPayload);
         }
         catch (InvalidArgumentException) {
            $overThrew = true;
         }

         $overEmptyThrew = false;
         try {
            new Job(Recorder::class, $overEmpty);
         }
         catch (InvalidArgumentException) {
            $overEmptyThrew = true;
         }

         $t0 = microtime(true);
         $DagJob = new Job(Recorder::class, $dagNode);
         $ctorDagElapsed = microtime(true) - $t0;

         $cycle = [];
         $cycle['self'] = &$cycle;
         $cycleRejected = Job::verify($cycle) === false;

         // 2-branch self-cycle would take 2^255 steps without $active tracking
         $cycle2 = [];
         $cycle2[] = &$cycle2;
         $cycle2[] = &$cycle2;
         $tCycle2 = microtime(true);
         $cycle2Rejected = Job::verify($cycle2) === false;
         $cycle2Elapsed = microtime(true) - $tCycle2;

         // Asymmetric shared-reference DAG: height-10 subtree visited shallow (depth 1) first,
         // then reused at depth 244 (total 255 -> true) vs depth 245 (total 256 -> false)
         $asymSub = 'leaf';
         for ($d = 0; $d < 10; $d++) {
            $asymSub = [$asymSub];
         }
         $asymDeep = [&$asymSub];
         for ($d = 1; $d < 244; $d++) {
            $asymDeep = [$asymDeep];
         }
         $asymOk = ['shallow' => &$asymSub, 'deep' => $asymDeep];
         $asymExactOver = ['shallow' => &$asymSub, 'deep' => [$asymDeep]];

         $overDagLeaf = [1];
         for ($d = 0; $d < Job::DEPTH; $d++) {
            $overDagNext = [&$overDagLeaf, &$overDagLeaf];
            unset($overDagLeaf);
            $overDagLeaf = $overDagNext;
            unset($overDagNext);
         }
         $overDagRejected = Job::verify($overDagLeaf) === false;

         yield assert(
            assertion: Job::verify($maxPayload) === true
               && Job::verify($maxEmpty) === true
               && Job::verify($overPayload) === false
               && Job::verify($overEmpty) === false
               && $MaxDecoded instanceof Job
               && $MaxDecoded->payload === $maxPayload
               && $MaxEmptyDecoded instanceof Job
               && $MaxEmptyDecoded->payload === $maxEmpty
               && $overThrew === true
               && $overEmptyThrew === true
               && $DagJob->Handler === Recorder::class
               && $ctorDagElapsed < 0.05
               && $cycleRejected === true
               && $cycle2Rejected === true
               && $cycle2Elapsed < 0.05
               && Job::verify($asymOk) === true
               && Job::verify($asymExactOver) === false
               && $overDagRejected === true,
            description: 'Payloads at Job::DEPTH (255) round-trip cleanly, depth 256 is refused, and Job::verify() enforces exact memoized DAG depths (asymmetric 255 vs 256) and 2-branch cycles in O(N)'
         );

         // # 8. Job::__unserialize() rejects tampered field types/ranges/ids while preserving legacy mangled keys & case-insensitive class names
         $makeRawJob = static function (array $props, string $class = Job::class): string {
            $ser = serialize((object) $props);

            return (string) preg_replace(
               '/^O:8:"stdClass":/',
               'O:' . strlen($class) . ':"' . $class . '":',
               $ser,
               1
            );
         };
         $tamperedPayloads = [
            $makeRawJob(['Handler' => 123, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => 'abc123']),
            $makeRawJob(['Handler' => '', 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => 'str', 'attempts' => 0, 'available' => 0, 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => '2', 'available' => 0, 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => -5, 'available' => 0, 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => '0', 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => -1, 'id' => 'abc123']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0]),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => '']),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => str_repeat('a', 129)]),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => "abc\n"]),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => "foo\0bar"]),
            $makeRawJob(['Handler' => Recorder::class, 'payload' => [], 'attempts' => 0, 'available' => 0, 'id' => '../../evil']),
         ];
         $allTamperedRefused = true;
         foreach ($tamperedPayloads as $tampered) {
            $directThrew = false;
            try {
               unserialize($tampered, ['allowed_classes' => [Job::class]]);
            }
            catch (UnexpectedValueException) {
               $directThrew = true;
            }
            if ($directThrew === false || $RedisLoad->invoke($RedisDriver, $tampered) !== null) {
               $allTamperedRefused = false;
            }
         }

         $mangledBytes = $makeRawJob([
            "\0" . Job::class . "\0Handler" => Recorder::class,
            "\0" . Job::class . "\0payload" => ['legacy' => true],
            "\0*\0attempts" => 2,
            "\0*\0available" => 1_700_000_000,
            "\0" . Job::class . "\0id" => 'legacy_job-01.ok',
         ]);
         $MangledJob = $RedisLoad->invoke($RedisDriver, $mangledBytes);

         // Include a benign mimic string so lowercase Job class exercises the Serialized::enumerate() fallback
         $lowerCaseClassBytes = $makeRawJob([
            'Handler' => Recorder::class,
            'payload' => ['lc' => 1, 'note' => ';O:8:"stdClass":0:{}'],
            'attempts' => 0,
            'available' => 1,
            'id' => 'lc123',
         ], 'bootgly\\aci\\queues\\job');
         $LowerCaseJob = $RedisLoad->invoke($RedisDriver, $lowerCaseClassBytes);

         yield assert(
            assertion: $allTamperedRefused === true
               && $MangledJob instanceof Job
               && $MangledJob->Handler === Recorder::class
               && $MangledJob->payload === ['legacy' => true]
               && $MangledJob->attempts === 2
               && $MangledJob->id === 'legacy_job-01.ok'
               && $LowerCaseJob instanceof Job
               && $LowerCaseJob->payload === ['lc' => 1, 'note' => ';O:8:"stdClass":0:{}'],
            description: 'Job::__unserialize() rejects tampered types, negative attempts/available and invalid ids while accepting legacy mangled keys and case-insensitive Job class names'
         );
      }
      finally {
         spl_autoload_unregister($Loader);
         remove_recursively($dir);
      }
   }
);
