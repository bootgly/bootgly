<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/*
 * Support harness for `4.6-redis-lua-and-ext-errors.Test.php`:
 * - `--server`: runs a stateful RESP Redis stub executing every `EVAL` Lua script
 *   in a persistent `/usr/bin/lua` coprocess (real Lua execution, per-connection DB
 *   selection, and deterministic fault injection). Exits cleanly on `QUIT` or stdin EOF.
 * - `--client <port> <lane>`: drives the full Redis driver contract suite against
 *   the running stub and prints a JSON report (used to exercise both `ext-redis` and
 *   native RESP via `PHP_INI_SCAN_DIR=` on the same host).
 */

if (defined('BOOTGLY_ROOT_BASE') === false) {
   require_once __DIR__ . '/../../../../autoboot.php';
}
require_once __DIR__ . '/Recorder.php';

use Bootgly\ABI\Context;
use Bootgly\ABI\Data\RESP\Decoder;
use Bootgly\ABI\Data\RESP\Encoder;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;


/**
 * Send one raw RESP command to the stub server (optionally selecting a DB first).
 *
 * @param array<int,int|string> $command
 */
function redis_lua_raw (int $port, array $command, int $database = 0): mixed
{
   $Socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 2.0);
   if ($Socket === false) {
      return null;
   }

   stream_set_timeout($Socket, 5);
   $Encoder = new Encoder();
   $Decoder = new Decoder();

   $send = static function (array $args) use ($Socket, $Encoder, $Decoder): mixed {
      fwrite($Socket, $Encoder->encode($args));
      $replies = [];
      while ($replies === []) {
         $chunk = fread($Socket, 65536);
         if ($chunk === false || $chunk === '') {
            break;
         }
         $replies = $Decoder->decode($chunk);
      }

      return $replies[0] ?? null;
   };

   try {
      if ($database !== 0) {
         $send(['SELECT', $database]);
      }

      return $send($command);
   }
   finally {
      fclose($Socket);
   }
}

/**
 * Run the complete Redis queue test scenarios against `127.0.0.1:$port` and return structured observations.
 *
 * @return array<string,mixed>
 */
function redis_lua_run_suite (int $port, string $lane): array
{
   $previousProject = Context::$project;
   $raw = static fn (array $cmd, int $db = 0): mixed => redis_lua_raw($port, $cmd, $db);

   try {
      $Clock = new Clock(1_700_000_000);
      $baseConfig = static fn (array $extra = []): array => $extra + [
         'driver' => 'redis',
         'host' => '127.0.0.1',
         'port' => $port,
         'timeout' => 2.0,
         'visibility' => 60,
         'clock' => $Clock,
      ];

      // # 1. Project namespace isolation & claim-token keying in reserved ZSET
      $projA = "RedisIsoA_{$lane}";
      $projB = "RedisIsoB_{$lane}";

      Context::bind($projA);
      $QueueA = (new Queues($baseConfig()))->fetch('default');
      $JobA = new Job(Recorder::class, ['p' => 'A']);
      $QueueA->enqueue($JobA);

      Context::bind($projB);
      $QueueB = (new Queues($baseConfig()))->fetch('default');
      $bCountBefore = $QueueB->count();
      $bReserveBefore = $QueueB->reserve();
      $JobB = new Job(Recorder::class, ['p' => 'B']);
      $QueueB->enqueue($JobB);

      $ClaimedA = $QueueA->reserve();
      $ClaimedB = $QueueB->reserve();
      $reservedMembersA = $raw(['ZRANGE', "{$projA}:queue:default:reserved", 0, -1]);
      $payloadKeysA = $raw(['HKEYS', "{$projA}:queue:default:payloads"]);

      $tokenPatternA = '/^\d{20}:' . preg_quote($JobA->id, '/') . '$/';
      $isolation = [
         'bCountBefore' => $bCountBefore,
         'bReserveBefore' => $bReserveBefore,
         'claimedA' => $ClaimedA instanceof Job && $ClaimedA->id === $JobA->id,
         'claimedB' => $ClaimedB instanceof Job && $ClaimedB->id === $JobB->id,
         'reservedKeyedByToken' => is_array($reservedMembersA)
            && count($reservedMembersA) === 1
            && preg_match($tokenPatternA, (string) $reservedMembersA[0]) === 1,
         'payloadKeyedBySameToken' => is_array($payloadKeysA) && $payloadKeysA === $reservedMembersA,
      ];

      // # 2. Atomic complete/release/bury/recover contract
      $completeOnce = $ClaimedA instanceof Job && $QueueA->complete($ClaimedA);
      $completeTwice = $ClaimedA instanceof Job ? $QueueA->complete($ClaimedA) : true;
      $releaseUnclaimed = $ClaimedA instanceof Job ? $QueueA->release($ClaimedA, 30) : true;
      $buryUnclaimed = $ClaimedA instanceof Job ? $QueueA->bury($ClaimedA) : true;
      $failedLenA = $raw(['LLEN', "{$projA}:queue:default:failed"]);

      $releaseOnce = $ClaimedB instanceof Job && $QueueB->release($ClaimedB, 30);
      $attemptsAfterRelease = $ClaimedB instanceof Job ? $ClaimedB->attempts : -1;
      $releaseTwice = $ClaimedB instanceof Job ? $QueueB->release($ClaimedB, 30) : true;
      $attemptsAfterMissed = $ClaimedB instanceof Job ? $ClaimedB->attempts : -1;
      $earlyReserve = $QueueB->reserve();

      $Clock->advance(30);
      $ReclaimedB = $QueueB->reserve();
      $Clock->advance(61);
      $recoveredCount = $QueueB->recover();
      $AfterRecover = $QueueB->reserve();
      $buriedOnce = $AfterRecover instanceof Job && $QueueB->bury($AfterRecover);
      $buriedTwice = $AfterRecover instanceof Job ? $QueueB->bury($AfterRecover) : true;
      $failedLenB = $raw(['LLEN', "{$projB}:queue:default:failed"]);
      $payloadLenAfterBury = $raw(['HLEN', "{$projB}:queue:default:payloads"]);

      $lifecycle = [
         'completeOnce' => $completeOnce,
         'completeTwice' => $completeTwice,
         'releaseUnclaimed' => $releaseUnclaimed,
         'buryUnclaimed' => $buryUnclaimed,
         'failedLenA' => $failedLenA,
         'releaseOnce' => $releaseOnce,
         'attemptsAfterRelease' => $attemptsAfterRelease,
         'releaseTwice' => $releaseTwice,
         'attemptsAfterMissed' => $attemptsAfterMissed,
         'earlyReserve' => $earlyReserve,
         'reclaimedB' => $ReclaimedB instanceof Job && $ReclaimedB->id === $JobB->id && $ReclaimedB->attempts === 1,
         'recoveredCount' => $recoveredCount,
         'afterRecover' => $AfterRecover instanceof Job && $AfterRecover->id === $JobB->id,
         'buriedOnce' => $buriedOnce,
         'buriedTwice' => $buriedTwice,
         'failedLenB' => $failedLenB,
         'payloadLenAfterBury' => $payloadLenAfterBury,
      ];

      // # 3. Stale-worker claim theft prevention (3 separate jobs so LUA_COMPLETE, LUA_RELEASE, LUA_BURY all execute on wire with stale tokens)
      Context::reset();
      $theftPrefix = "theft_{$lane}:";
      $WorkerA = (new Queues($baseConfig(['prefix' => $theftPrefix])))->fetch('jobs');
      $WorkerB = (new Queues($baseConfig(['prefix' => $theftPrefix])))->fetch('jobs');

      $JobS1 = new Job(Recorder::class, ['s' => 1]);
      $JobS2 = new Job(Recorder::class, ['s' => 2]);
      $JobS3 = new Job(Recorder::class, ['s' => 3]);
      $WorkerA->enqueue($JobS1);
      $WorkerA->enqueue($JobS2);
      $WorkerA->enqueue($JobS3);

      $ClaimA1 = $WorkerA->reserve();
      $ClaimA2 = $WorkerA->reserve();
      $ClaimA3 = $WorkerA->reserve();

      // ! Visibility expires -> Worker B recovers and claims all 3 under fresh tokens
      $Clock->advance(61);
      $theftRecovered = $WorkerB->recover();
      $ClaimB1 = $WorkerB->reserve();
      $ClaimB2 = $WorkerB->reserve();
      $ClaimB3 = $WorkerB->reserve();

      // ! Stale Worker A calls complete/release/bury with its old tokens — each hits Redis Lua and must fail
      $staleComplete = $ClaimA1 instanceof Job ? $WorkerA->complete($ClaimA1) : true;
      $staleRelease = $ClaimA2 instanceof Job ? $WorkerA->release($ClaimA2, 10) : true;
      $staleBury = $ClaimA3 instanceof Job ? $WorkerA->bury($ClaimA3) : true;
      // ! Also verify calling complete+release+bury sequentially on the same stale job all return false
      $staleReleaseAfterComplete = $ClaimA1 instanceof Job ? $WorkerA->release($ClaimA1, 10) : true;
      $staleBuryAfterComplete = $ClaimA1 instanceof Job ? $WorkerA->bury($ClaimA1) : true;

      $theftFailedLen = $raw(['LLEN', "{$theftPrefix}queue:jobs:failed"]);
      $theftReservedWhileLive = $raw(['ZRANGE', "{$theftPrefix}queue:jobs:reserved", 0, -1]);

      // ! Worker B's live claims remain intact and complete cleanly
      $liveB1 = $ClaimB1 instanceof Job && $WorkerB->complete($ClaimB1);
      $liveB2 = $ClaimB2 instanceof Job && $WorkerB->complete($ClaimB2);
      $liveB3 = $ClaimB3 instanceof Job && $WorkerB->complete($ClaimB3);
      $theftPayloadsAfter = $raw(['HLEN', "{$theftPrefix}queue:jobs:payloads"]);

      $staleTheft = [
         'recovered' => $theftRecovered,
         'staleComplete' => $staleComplete,
         'staleRelease' => $staleRelease,
         'staleBury' => $staleBury,
         'staleReleaseAfterComplete' => $staleReleaseAfterComplete,
         'staleBuryAfterComplete' => $staleBuryAfterComplete,
         'staleAttemptsUnchanged' => $ClaimA2 instanceof Job ? $ClaimA2->attempts : -1,
         'failedEmpty' => $theftFailedLen,
         'allThreeStillReserved' => is_array($theftReservedWhileLive) ? count($theftReservedWhileLive) : -1,
         'liveAllCompleted' => $liveB1 && $liveB2 && $liveB3,
         'payloadsCleaned' => $theftPayloadsAfter,
      ];

      // # 4. 1,000 same-second FIFO jobs through real Lua scripts
      $fifoPrefix = "fifo_{$lane}:";
      $FifoQueue = (new Queues($baseConfig(['prefix' => $fifoPrefix])))->fetch('burst');
      $expected = range(0, 999);
      foreach ($expected as $index) {
         $FifoQueue->enqueue(new Job(Recorder::class, ['seq' => $index]));
      }

      $observed = [];
      while (($Item = $FifoQueue->reserve()) !== null) {
         $observed[] = $Item->payload['seq'];
         $FifoQueue->complete($Item);
      }

      $fifo = [
         'count' => count($observed),
         'order' => $observed === $expected,
         'remaining' => $FifoQueue->count(),
         'payloadsLeft' => $raw(['HLEN', "{$fifoPrefix}queue:burst:payloads"]),
      ];

      // # 5. Legacy pre-v1.5.0 serialized jobs in ready AND in reserved upgrade cleanly without quarantine
      $legacyPrefix = "legacy_{$lane}:";
      $LegacyQueue = (new Queues($baseConfig(['prefix' => $legacyPrefix])))->fetch('jobs');

      $LegacyReadyJob = new Job(Recorder::class, ['legacy' => 'ready']);
      $LegacyReadyJob->postpone($Clock->time);
      $raw(['ZADD', "{$legacyPrefix}queue:jobs", $Clock->time, serialize($LegacyReadyJob)]);

      $ClaimedLegacyReady = $LegacyQueue->reserve();
      $reservedAfterMigrate = $raw(['ZRANGE', "{$legacyPrefix}queue:jobs:reserved", 0, -1]);
      $migratedPattern = '/^\d{20}:' . preg_quote($LegacyReadyJob->id, '/') . '$/';
      $legacyReadyCompleted = $ClaimedLegacyReady instanceof Job && $LegacyQueue->complete($ClaimedLegacyReady);

      $LegacyReservedJob = new Job(Recorder::class, ['legacy' => 'reserved']);
      $LegacyReservedJob->postpone($Clock->time - 100);
      $raw(['ZADD', "{$legacyPrefix}queue:jobs:reserved", $Clock->time - 10, serialize($LegacyReservedJob)]);

      $legacyRecovered = $LegacyQueue->recover();
      $ClaimedLegacyReserved = $LegacyQueue->reserve();
      $legacyReservedCompleted = $ClaimedLegacyReserved instanceof Job && $LegacyQueue->complete($ClaimedLegacyReserved);
      $legacyFailedLen = $raw(['LLEN', "{$legacyPrefix}queue:jobs:failed"]);

      $legacy = [
         'readyClaimed' => $ClaimedLegacyReady instanceof Job
            && $ClaimedLegacyReady->id === $LegacyReadyJob->id
            && $ClaimedLegacyReady->payload === ['legacy' => 'ready'],
         'readyMigratedToToken' => is_array($reservedAfterMigrate)
            && count($reservedAfterMigrate) === 1
            && preg_match($migratedPattern, (string) $reservedAfterMigrate[0]) === 1,
         'readyCompleted' => $legacyReadyCompleted,
         'reservedRecovered' => $legacyRecovered,
         'reservedClaimed' => $ClaimedLegacyReserved instanceof Job
            && $ClaimedLegacyReserved->id === $LegacyReservedJob->id
            && $ClaimedLegacyReserved->payload === ['legacy' => 'reserved'],
         'reservedCompleted' => $legacyReservedCompleted,
         'failedEmpty' => $legacyFailedLen,
      ];

      // # 6. Corrupt payload quarantine & bounded log-safe exception labels (zero raw secret leakage)
      $corruptPrefix = "corrupt_{$lane}:";
      $CorruptQueue = (new Queues($baseConfig(['prefix' => $corruptPrefix])))->fetch('jobs');
      $GoodAfterCorrupt = new Job(Recorder::class, ['ok' => true]);

      // ! 6a. Prefixed token with corrupt payload -> safe token shown in exception
      $badToken = '00000000000000000001:bad-id';
      $raw(['HSET', "{$corruptPrefix}queue:jobs:payloads", $badToken, 'corrupt-bytes']);
      $raw(['ZADD', "{$corruptPrefix}queue:jobs", 1_000_000_000, $badToken]);

      // ! 6b. Unprefixed raw corrupt payload containing sensitive data -> sha256 hash only, NO secret leaked
      $secret = 'TOP-SECRET-API-TOKEN-987654321';
      $rawHostile = serialize(new ArrayObject(['token' => $secret]));
      $raw(['ZADD', "{$corruptPrefix}queue:jobs", 1_000_000_001, $rawHostile]);

      // ! 6c. Valid job behind both corrupt records
      $CorruptQueue->enqueue($GoodAfterCorrupt);

      $corruptErr1 = '';
      try {
         $CorruptQueue->reserve();
      }
      catch (RuntimeException $Exception) {
         $corruptErr1 = $Exception->getMessage();
      }

      $corruptErr2 = '';
      try {
         $CorruptQueue->reserve();
      }
      catch (RuntimeException $Exception) {
         $corruptErr2 = $Exception->getMessage();
      }

      // ! 6d. Orphaned expired v1.5.0 token (missing payload) in reserved -> recover() quarantines to failed
      $raw(['ZADD', "{$corruptPrefix}queue:jobs:reserved", 1_000_000_000, '00000000000000000099:orphan-id']);

      $Clock->advance(120);
      $cycled = $CorruptQueue->recover();
      $failedLenCorrupt = $raw(['LLEN', "{$corruptPrefix}queue:jobs:failed"]);
      $ClaimedGood = $CorruptQueue->reserve();

      $quarantine = [
         'prefixedErrShown' => str_contains($corruptErr1, "Corrupt job record {$badToken} quarantined"),
         'unprefixedUsesSha256' => str_contains($corruptErr2, 'Corrupt job record sha256:'),
         'unprefixedNoSecretLeak' => str_contains($corruptErr2, $secret) === false && str_contains($corruptErr2, 'ArrayObject') === false,
         'cycled' => $cycled,
         'failedLen' => $failedLenCorrupt,
         'claimedGood' => $ClaimedGood instanceof Job && $ClaimedGood->id === $GoodAfterCorrupt->id,
      ];

      // # 7. Server error parity (-ERR, -OOM, -READONLY, -NOPERM), connect/auth/select errors, transport drop, nil reply
      $dispatched = 0;
      $onDispatch = static function () use (&$dispatched): void {
         $dispatched++;
      };
      Emitter::$Instance->listen(Events::Dispatch, $onDispatch);

      $errPrefix = "errtest_{$lane}:";
      $serverErrors = [];
      $ErrQueues = new Queues($baseConfig(['prefix' => $errPrefix]));
      try {
         foreach (['err-generic', 'err-oom', 'err-readonly', 'err-noperm'] as $badQueue) {
            $caught = '';
            try {
               $ErrQueues->fetch($badQueue)->enqueue(new Job(Recorder::class));
            }
            catch (RuntimeException $Exception) {
               $caught = $Exception->getMessage();
            }
            $serverErrors[$badQueue] = $caught !== '';
         }

         // ! Aligned server error frames keep the connection usable
         $HealthyQueue = $ErrQueues->fetch('healthy');
         $healthyAfterErrors = $HealthyQueue->enqueue(new Job(Recorder::class, ['ok' => 1]));

         // ! Transport drop mid-command throws RuntimeException and drops/reconnects cleanly
         $dropThrew = false;
         try {
            $ErrQueues->fetch('err-drop')->enqueue(new Job(Recorder::class));
         }
         catch (RuntimeException) {
            $dropThrew = true;
         }
         $healthyAfterDrop = $HealthyQueue->enqueue(new Job(Recorder::class, ['ok' => 2]));

         // ! ext-redis only: rawCommand() returning false with empty getLastError() (nil bulk reply) drops & throws
         $nilThrew = true;
         $healthyAfterNil = true;
         if (extension_loaded('redis') === true) {
            $nilMsg = '';
            try {
               $ErrQueues->fetch('err-nil')->enqueue(new Job(Recorder::class));
            }
            catch (RuntimeException $Exception) {
               $nilMsg = $Exception->getMessage();
            }
            $nilThrew = str_contains($nilMsg, 'Redis command EVAL failed');
            $healthyAfterNil = $HealthyQueue->enqueue(new Job(Recorder::class, ['ok' => 3]));
         }
      }
      finally {
         Emitter::$Instance->forget(Events::Dispatch, $onDispatch);
      }

      // ! connect() refused port, AUTH refused, SELECT invalid DB all throw RuntimeException
      $ClosedListener = @stream_socket_server('tcp://127.0.0.1:0', $ce, $cm);
      $closedAddr = is_resource($ClosedListener) ? (string) stream_socket_get_name($ClosedListener, false) : '';
      $closedPort = (int) substr($closedAddr, (int) strrpos($closedAddr, ':') + 1);
      if (is_resource($ClosedListener)) {
         fclose($ClosedListener);
      }

      $connectThrew = false;
      try {
         (new Queues($baseConfig(['port' => $closedPort, 'timeout' => 0.3])))->fetch('x')->count();
      }
      catch (RuntimeException) {
         $connectThrew = true;
      }

      $authThrew = false;
      try {
         (new Queues($baseConfig(['password' => 'wrong-pass'])))->fetch('x')->count();
      }
      catch (RuntimeException) {
         $authThrew = true;
      }

      $selectThrew = false;
      try {
         (new Queues($baseConfig(['database' => 99])))->fetch('x')->count();
      }
      catch (RuntimeException) {
         $selectThrew = true;
      }

      $errors = [
         'serverErrors' => $serverErrors,
         'healthyAfterErrors' => $healthyAfterErrors,
         'dropThrew' => $dropThrew,
         'healthyAfterDrop' => $healthyAfterDrop,
         'nilThrew' => $nilThrew,
         'healthyAfterNil' => $healthyAfterNil,
         'dispatchedCount' => $dispatched,
         'expectedDispatched' => extension_loaded('redis') === true ? 3 : 2,
         'connectThrew' => $connectThrew,
         'authThrew' => $authThrew,
         'selectThrew' => $selectThrew,
      ];

      // # 8. Persistent connection DB isolation (DB 1 followed by DB 0 never bleeds DB 0 jobs into DB 1)
      $pisoPrefix = "piso_{$lane}:";
      $QueueDb1 = (new Queues($baseConfig(['persistent' => true, 'database' => 1, 'prefix' => $pisoPrefix])))->fetch('shared');
      $QueueDb0 = (new Queues($baseConfig(['persistent' => true, 'database' => 0, 'prefix' => $pisoPrefix])))->fetch('shared');

      $JobDb1 = new Job(Recorder::class, ['db' => 1]);
      $JobDb0 = new Job(Recorder::class, ['db' => 0]);
      $QueueDb1->enqueue($JobDb1);
      $QueueDb0->enqueue($JobDb0);

      $db0Count = $QueueDb0->count();
      $db1Count = $QueueDb1->count();
      $ResDb0 = $QueueDb0->reserve();
      $ResDb1 = $QueueDb1->reserve();

      $persistentDb = [
         'db0Count' => $db0Count,
         'db1Count' => $db1Count,
         'resDb0Matches' => $ResDb0 instanceof Job && $ResDb0->id === $JobDb0->id && $ResDb0->payload === ['db' => 0],
         'resDb1Matches' => $ResDb1 instanceof Job && $ResDb1->id === $JobDb1->id && $ResDb1->payload === ['db' => 1],
         'db0Drained' => $QueueDb0->reserve() === null,
         'db1Drained' => $QueueDb1->reserve() === null,
      ];

      return [
         'lane' => $lane,
         'extRedis' => extension_loaded('redis'),
         'isolation' => $isolation,
         'lifecycle' => $lifecycle,
         'staleTheft' => $staleTheft,
         'fifo' => $fifo,
         'legacy' => $legacy,
         'quarantine' => $quarantine,
         'errors' => $errors,
         'persistentDb' => $persistentDb,
      ];
   }
   finally {
      Context::bind($previousProject);
   }
}

if (realpath((string) ($_SERVER['argv'][1] ?? '')) !== __FILE__) {
   return;
}

$mode = (string) ($_SERVER['argv'][2] ?? '');

if ($mode === '--client') {
   $port = (int) ($_SERVER['argv'][3] ?? 0);
   $lane = (string) ($_SERVER['argv'][4] ?? 'native');

   echo json_encode(redis_lua_run_suite($port, $lane)), "\n";
   exit(0);
}

if ($mode === '--server') {
   // ! Embedded Lua Redis engine executed by real `/usr/bin/lua`
   $luaEngine = <<<'LUA'
local unpack_fn = table.unpack or unpack
local WRONGTYPE_ERR = 'WRONGTYPE Operation against a key holding the wrong kind of value'

local dbs = {}
local function getdb(idx)
   local d = dbs[idx]
   if not d then
      d = { types = {}, zsets = {}, hashes = {}, lists = {}, counters = {} }
      dbs[idx] = d
   end
   return d
end

local current = getdb(0)

local function check_type(key, expected)
   local actual = current.types[key]
   if actual ~= nil and actual ~= expected then
      error(WRONGTYPE_ERR, 0)
   end
end

local function zrangebyscore(key, minStr, maxStr, limitKw, offsetStr, countStr)
   check_type(key, 'zset')
   local minV = (minStr == '-inf') and -math.huge or tonumber(minStr)
   local maxV = (maxStr == '+inf') and math.huge or tonumber(maxStr)
   if minV == nil or maxV == nil or minV ~= minV or maxV ~= maxV then
      error('ERR min or max is not a float', 0)
   end
   local z = current.zsets[key]
   if not z then
      return {}
   end
   local rows = {}
   for member, score in pairs(z) do
      if score >= minV and score <= maxV then
         rows[#rows + 1] = { m = member, s = score }
      end
   end
   table.sort(rows, function(a, b)
      if a.s ~= b.s then
         return a.s < b.s
      end
      return a.m < b.m
   end)
   local startIdx = 1
   local endIdx = #rows
   if limitKw and string.upper(tostring(limitKw)) == 'LIMIT' then
      local off = tonumber(offsetStr) or 0
      local cnt = tonumber(countStr) or 0
      startIdx = off + 1
      if cnt >= 0 then
         endIdx = math.min(#rows, off + cnt)
      end
   end
   local out = {}
   for i = startIdx, endIdx do
      if rows[i] then
         out[#out + 1] = rows[i].m
      end
   end
   return out
end

local redis = {}
function redis.call(cmd, ...)
   local verb = string.upper(tostring(cmd))
   local args = { ... }
   if verb == 'INCR' then
      local k = tostring(args[1])
      check_type(k, 'string')
      local v = (current.counters[k] or 0) + 1
      current.counters[k] = v
      current.types[k] = 'string'
      return v
   elseif verb == 'HSET' then
      local k, f, v = tostring(args[1]), tostring(args[2]), tostring(args[3])
      check_type(k, 'hash')
      local h = current.hashes[k]
      if not h then
         h = {}
         current.hashes[k] = h
         current.types[k] = 'hash'
      end
      local isNew = (h[f] == nil) and 1 or 0
      h[f] = v
      return isNew
   elseif verb == 'HGET' then
      local k = tostring(args[1])
      check_type(k, 'hash')
      local h = current.hashes[k]
      if h and h[tostring(args[2])] ~= nil then
         return h[tostring(args[2])]
      end
      return false
   elseif verb == 'HDEL' then
      local k = tostring(args[1])
      check_type(k, 'hash')
      local h = current.hashes[k]
      local removed = 0
      if h then
         for i = 2, #args do
            local f = tostring(args[i])
            if h[f] ~= nil then
               h[f] = nil
               removed = removed + 1
            end
         end
         if next(h) == nil then
            current.hashes[k] = nil
            current.types[k] = nil
         end
      end
      return removed
   elseif verb == 'ZADD' then
      local k = tostring(args[1])
      check_type(k, 'zset')
      local s = tonumber(args[2])
      if s == nil or s ~= s then
         error('ERR value is not a valid float', 0)
      end
      local m = tostring(args[3])
      local z = current.zsets[k]
      if not z then
         z = {}
         current.zsets[k] = z
         current.types[k] = 'zset'
      end
      local isNew = (z[m] == nil) and 1 or 0
      z[m] = s
      return isNew
   elseif verb == 'ZREM' then
      local k = tostring(args[1])
      check_type(k, 'zset')
      local z = current.zsets[k]
      local removed = 0
      if z then
         for i = 2, #args do
            local m = tostring(args[i])
            if z[m] ~= nil then
               z[m] = nil
               removed = removed + 1
            end
         end
         if next(z) == nil then
            current.zsets[k] = nil
            current.types[k] = nil
         end
      end
      return removed
   elseif verb == 'ZRANGEBYSCORE' then
      return zrangebyscore(tostring(args[1]), tostring(args[2]), tostring(args[3]), args[4], args[5], args[6])
   elseif verb == 'RPUSH' then
      local k = tostring(args[1])
      check_type(k, 'list')
      if #args < 2 then
         local l = current.lists[k]
         return l and #l or 0
      end
      local l = current.lists[k]
      if not l then
         l = {}
         current.lists[k] = l
         current.types[k] = 'list'
      end
      for i = 2, #args do
         l[#l + 1] = tostring(args[i])
      end
      return #l
   elseif verb == 'ZCARD' then
      local k = tostring(args[1])
      check_type(k, 'zset')
      local z = current.zsets[k]
      local c = 0
      if z then
         for _ in pairs(z) do c = c + 1 end
      end
      return c
   elseif verb == 'ZRANGE' then
      return zrangebyscore(tostring(args[1]), '-inf', '+inf')
   elseif verb == 'LLEN' then
      local k = tostring(args[1])
      check_type(k, 'list')
      local l = current.lists[k]
      return l and #l or 0
   elseif verb == 'LRANGE' then
      local k = tostring(args[1])
      check_type(k, 'list')
      local l = current.lists[k]
      if not l then return {} end
      local out = {}
      for i = 1, #l do out[i] = l[i] end
      return out
   elseif verb == 'HLEN' then
      local k = tostring(args[1])
      check_type(k, 'hash')
      local h = current.hashes[k]
      local c = 0
      if h then
         for _ in pairs(h) do c = c + 1 end
      end
      return c
   elseif verb == 'HKEYS' then
      local k = tostring(args[1])
      check_type(k, 'hash')
      local h = current.hashes[k]
      local out = {}
      if h then
         for field in pairs(h) do out[#out + 1] = field end
         table.sort(out)
      end
      return out
   elseif verb == 'DEL' then
      local deleted = 0
      for i = 1, #args do
         local k = tostring(args[i])
         if current.types[k] ~= nil then
            deleted = deleted + 1
         end
         current.types[k] = nil
         current.zsets[k] = nil
         current.hashes[k] = nil
         current.lists[k] = nil
         current.counters[k] = nil
      end
      return deleted
   else
      error('ERR unsupported redis.call command: ' .. verb, 0)
   end
end

function redis.pcall(cmd, ...)
   local ok, res = pcall(redis.call, cmd, ...)
   if ok then
      return res
   end
   return { err = tostring(res) }
end

local function make_sandbox(keys, argv)
   local allowed = {
      redis = {
         call = redis.call,
         pcall = redis.pcall,
      },
      KEYS = keys,
      ARGV = argv,
      string = string,
      table = table,
      math = math,
      tonumber = tonumber,
      tostring = tostring,
      ipairs = ipairs,
      pairs = pairs,
      type = type,
      next = next,
      pcall = pcall,
      xpcall = xpcall,
      error = error,
      assert = assert,
      select = select,
      unpack = unpack_fn,
   }
   return setmetatable({}, {
      __index = allowed,
      __newindex = function(_, name, _)
         error('ERR Script attempted to create global variable ' .. tostring(name), 2)
      end,
   })
end

local function compile_eval(script, env)
   if setfenv then
      local chunk, err = (loadstring or load)(script, 'eval')
      if not chunk then
         return nil, err
      end
      setfenv(chunk, env)
      return chunk, nil
   end
   return load(script, 'eval', 't', env)
end

local function to_resp(v)
   local t = type(v)
   if v == nil or v == false then
      return '$-1\r\n'
   elseif v == true then
      return ':1\r\n'
   elseif t == 'number' then
      return ':' .. string.format('%.0f', math.floor(v)) .. '\r\n'
   elseif t == 'string' then
      return '$' .. tostring(#v) .. '\r\n' .. v .. '\r\n'
   elseif t == 'table' then
      if v.err ~= nil then
         return '-' .. tostring(v.err) .. '\r\n'
      end
      if v.ok ~= nil then
         return '+' .. tostring(v.ok) .. '\r\n'
      end
      local n = #v
      local parts = { '*' .. tostring(n) .. '\r\n' }
      for i = 1, n do
         parts[#parts + 1] = to_resp(v[i])
      end
      return table.concat(parts)
   end
   return '-ERR unsupported lua return type\r\n'
end

while true do
   local dbLine = io.stdin:read('*l')
   if not dbLine then
      break
   end
   local dbIdx = tonumber(dbLine) or 0
   local argcLine = io.stdin:read('*l')
   if not argcLine then
      break
   end
   local argc = tonumber(argcLine) or 0
   local req = {}
   for i = 1, argc do
      local lenLine = io.stdin:read('*l')
      if not lenLine then
         os.exit(0)
      end
      local len = tonumber(lenLine) or 0
      local data = (len > 0) and io.stdin:read(len) or ''
      io.stdin:read(1)
      req[i] = data
   end

   current = getdb(dbIdx)
   local verb = string.upper(req[1] or '')
   local resp
   if verb == 'EVAL' then
      local script = req[2] or ''
      local numkeys = tonumber(req[3] or '0') or 0
      local keys = {}
      for i = 1, numkeys do
         keys[i] = req[3 + i] or ''
      end
      local argv = {}
      for i = 4 + numkeys, argc do
         argv[#argv + 1] = req[i] or ''
      end
      local env = make_sandbox(keys, argv)
      local chunk, compileErr = compile_eval(script, env)
      if not chunk then
         resp = '-ERR Error compiling script: ' .. tostring(compileErr):gsub('[\r\n]+', ' ') .. '\r\n'
      else
         local ok, result = pcall(chunk)
         if not ok then
            resp = '-ERR Error running script: ' .. tostring(result):gsub('[\r\n]+', ' ') .. '\r\n'
         else
            resp = to_resp(result)
         end
      end
   else
      local cmdArgs = {}
      for i = 2, argc do
         cmdArgs[#cmdArgs + 1] = req[i]
      end
      local ok, result = pcall(redis.call, verb, unpack_fn(cmdArgs))
      if not ok then
         local msg = tostring(result):gsub('[\r\n]+', ' ')
         if msg:match('^WRONGTYPE ') or msg:match('^ERR ') then
            resp = '-' .. msg .. '\r\n'
         else
            resp = '-ERR ' .. msg .. '\r\n'
         end
      else
         resp = to_resp(result)
      end
   end

   io.stdout:write(tostring(#resp) .. '\n' .. resp)
   io.stdout:flush()
end
LUA;

   $luaDescriptors = [
      0 => ['pipe', 'r'],
      1 => ['pipe', 'w'],
      2 => ['pipe', 'w'],
   ];
   $LuaProc = proc_open(['/usr/bin/lua', '-e', $luaEngine], $luaDescriptors, $luaPipes);
   if ($LuaProc === false) {
      fwrite(STDERR, "Failed to launch /usr/bin/lua\n");
      exit(1);
   }

   $luaExec = static function (int $db, array $args) use ($luaPipes): string {
      $buf = "{$db}\n" . count($args) . "\n";
      foreach ($args as $arg) {
         $s = (string) $arg;
         $buf .= strlen($s) . "\n{$s}\n";
      }
      $written = 0;
      $total = strlen($buf);
      while ($written < $total) {
         $n = @fwrite($luaPipes[0], $written === 0 ? $buf : substr($buf, $written));
         if ($n === false || $n === 0) {
            return "-ERR lua coprocess pipe broken\r\n";
         }
         $written += $n;
      }
      fflush($luaPipes[0]);

      $lenLine = fgets($luaPipes[1]);
      if ($lenLine === false) {
         return "-ERR lua coprocess exited unexpectedly\r\n";
      }
      $len = (int) trim($lenLine);
      $reply = '';
      while (strlen($reply) < $len) {
         $chunk = fread($luaPipes[1], $len - strlen($reply));
         if ($chunk === false || $chunk === '') {
            break;
         }
         $reply .= $chunk;
      }

      return $reply;
   };

   $Listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
   if ($Listener === false) {
      fwrite(STDERR, "Bind failed: {$error}\n");
      fclose($luaPipes[0]);
      fclose($luaPipes[1]);
      fclose($luaPipes[2]);
      proc_close($LuaProc);
      exit(1);
   }

   $address = (string) stream_socket_get_name($Listener, false);
   $port = (int) substr($address, (int) strrpos($address, ':') + 1);
   echo "PORT={$port}\n";
   fflush(STDOUT);

   stream_set_blocking($Listener, false);
   stream_set_blocking(STDIN, false);

   /** @var array<int,resource> $peers */
   $peers = [];
   /** @var array<int,Decoder> $decoders */
   $decoders = [];
   /** @var array<int,int> $peerDb */
   $peerDb = [];
   $running = true;

   while ($running === true) {
      $read = $peers;
      $read[] = $Listener;
      $read[] = STDIN;
      $write = null;
      $except = null;
      $ready = @stream_select($read, $write, $except, 15, 0);
      if ($ready === false || $ready === 0) {
         break;
      }

      foreach ($read as $Socket) {
         if ($Socket === STDIN) {
            $ctrl = @fread(STDIN, 1024);
            if ($ctrl === false || $ctrl === '' || feof(STDIN) === true) {
               $running = false;
               break 2;
            }
            continue;
         }

         if ($Socket === $Listener) {
            $Accepted = @stream_socket_accept($Listener, 0.0);
            if ($Accepted !== false) {
               stream_set_blocking($Accepted, false);
               $id = (int) $Accepted;
               $peers[$id] = $Accepted;
               $decoders[$id] = new Decoder();
               $peerDb[$id] = 0;
            }
            continue;
         }

         $peerId = (int) $Socket;
         $chunk = @fread($Socket, 65536);
         if ($chunk === false || $chunk === '') {
            @fclose($Socket);
            unset($peers[$peerId], $decoders[$peerId], $peerDb[$peerId]);
            continue;
         }

         $Peer = $Socket;
         foreach ($decoders[$peerId]->decode($chunk) as $cmd) {
            if (is_array($cmd) === false) {
               continue;
            }

            $verb = strtoupper((string) ($cmd[0] ?? ''));

            if ($verb === 'QUIT') {
               @fwrite($Peer, "+OK\r\n");
               $running = false;
               break 2;
            }
            if ($verb === 'PING') {
               @fwrite($Peer, "+PONG\r\n");
               continue;
            }
            if ($verb === 'ECHO') {
               $msg = (string) ($cmd[1] ?? '');
               @fwrite($Peer, '$' . strlen($msg) . "\r\n{$msg}\r\n");
               continue;
            }
            if ($verb === 'AUTH') {
               $pw = (string) ($cmd[1] ?? '');
               if ($pw === 'wrong-pass') {
                  @fwrite($Peer, "-WRONGPASS invalid username-password pair\r\n");
               }
               else {
                  @fwrite($Peer, "+OK\r\n");
               }
               continue;
            }
            if ($verb === 'SELECT') {
               $rawDb = (string) ($cmd[1] ?? '');
               if (preg_match('/^\d+$/', $rawDb) !== 1 || (int) $rawDb > 15) {
                  @fwrite($Peer, "-ERR DB index is out of range\r\n");
               }
               else {
                  $peerDb[$peerId] = (int) $rawDb;
                  @fwrite($Peer, "+OK\r\n");
               }
               continue;
            }
            if ($verb === 'EVAL') {
               $numkeys = (int) ($cmd[2] ?? 0);
               $firstKey = $numkeys > 0 ? (string) ($cmd[3] ?? '') : '';

               if (str_contains($firstKey, ':err-generic')) {
                  @fwrite($Peer, "-ERR simulated script error\r\n");
                  continue;
               }
               if (str_contains($firstKey, ':err-oom')) {
                  @fwrite($Peer, "-OOM command not allowed when used memory > 'maxmemory'.\r\n");
                  continue;
               }
               if (str_contains($firstKey, ':err-readonly')) {
                  @fwrite($Peer, "-READONLY You can't write against a read only replica.\r\n");
                  continue;
               }
               if (str_contains($firstKey, ':err-noperm')) {
                  @fwrite($Peer, "-NOPERM this user has no permissions to run the 'eval' command\r\n");
                  continue;
               }
               if (str_contains($firstKey, ':err-nil')) {
                  @fwrite($Peer, "$-1\r\n");
                  continue;
               }
               if (str_contains($firstKey, ':err-drop')) {
                  @fclose($Peer);
                  unset($peers[$peerId], $decoders[$peerId], $peerDb[$peerId]);
                  break;
               }
            }

            $reply = $luaExec($peerDb[$peerId], $cmd);
            @fwrite($Peer, $reply);
         }
      }
   }

   foreach ($peers as $Peer) {
      @fclose($Peer);
   }
   @fclose($Listener);
   @fclose($luaPipes[0]);
   @fclose($luaPipes[1]);
   @fclose($luaPipes[2]);
   proc_close($LuaProc);
   exit(0);
}
