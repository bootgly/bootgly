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
use function file_put_contents;
use function serialize;
use function str_contains;
use function str_repeat;
use function unserialize;
use InvalidArgumentException;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Drivers\Database;
use Bootgly\ACI\Queues\Drivers\Sync;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;


require_once __DIR__ . '/Recorder.php';


return new Test(
   description: 'ACI\\Queues\\Drivers\\Database: dialect SQL shapes, WeakMap token fencing, MySQL renew confirmation, contention retries, prefix scoping, binary payloads and Driver::list()/renew() contracts',
   test: function () {
      // # 1. Constructor guards: unsupported dialect, missing runner, bad table name, overlong scoped queue
      $badDialect = false;
      try {
         new Database(new Config(['driver' => 'database', 'dialect' => 'oracle', 'runner' => static fn (): array => ['rows' => [], 'affected' => 0]]));
      }
      catch (InvalidArgumentException) {
         $badDialect = true;
      }

      $missingRunner = false;
      try {
         new Database(new Config(['driver' => 'database', 'dialect' => 'pgsql']));
      }
      catch (InvalidArgumentException) {
         $missingRunner = true;
      }

      $badTable = false;
      try {
         new Database(new Config(['driver' => 'database', 'dialect' => 'pgsql', 'table' => 'jobs; DROP TABLE x', 'runner' => static fn (): array => ['rows' => [], 'affected' => 0]]));
      }
      catch (InvalidArgumentException) {
         $badTable = true;
      }

      $longQueue = false;
      try {
         $D = new Database(new Config(['driver' => 'database', 'dialect' => 'pgsql', 'prefix' => 'app:', 'runner' => static fn (): array => ['rows' => [], 'affected' => 0]]));
         $D->count(str_repeat('a', 125));
      }
      catch (InvalidArgumentException) {
         $longQueue = true;
      }

      yield assert(
         assertion: $badDialect && $missingRunner && $badTable && $longQueue,
         description: 'Database queue driver refuses unsupported dialect, missing runner, invalid table name and overlong scoped queue'
      );

      // # 2. Dialect SQL shapes (PostgreSQL SKIP LOCKED RETURNING, MySQL UPDATE LIMIT 1 + SELECT, SQLite subquery UPDATE + SELECT with NO RETURNING)
      $captured = ['pgsql' => [], 'mysql' => [], 'sqlite' => []];
      foreach (['pgsql', 'mysql', 'sqlite'] as $dialect) {
         $Runner = static function (string $SQL, array $params = []) use (&$captured, $dialect): array {
            $captured[$dialect][] = [$SQL, $params];
            if (str_contains($SQL, 'UPDATE')) {
               if ($dialect === 'pgsql') {
                  return ['rows' => [], 'affected' => 0];
               }

               return ['rows' => [], 'affected' => 1];
            }

            return ['rows' => [], 'affected' => 0];
         };
         $Driver = new Database(new Config([
            'driver' => 'database',
            'dialect' => $dialect,
            'prefix' => 'p1:',
            'clock' => new Clock(1_700_000_000),
            'visibility' => 45,
            'runner' => $Runner,
         ]));
         $Driver->reserve('emails');
      }

      $pgSQL = $captured['pgsql'][0][0] ?? '';
      $myUpdateSQL = $captured['mysql'][0][0] ?? '';
      $mySelectSQL = $captured['mysql'][1][0] ?? '';
      $sqUpdateSQL = $captured['sqlite'][0][0] ?? '';
      $sqSelectSQL = $captured['sqlite'][1][0] ?? '';

      yield assert(
         assertion: count($captured['pgsql']) === 1
            && str_contains($pgSQL, 'FOR UPDATE SKIP LOCKED')
            && str_contains($pgSQL, 'RETURNING')
            && ($captured['pgsql'][0][1][3] ?? '') === 'p1:emails'
            && count($captured['mysql']) === 2
            && str_contains($myUpdateSQL, 'ORDER BY `available_at` ASC, `id` ASC LIMIT 1')
            && str_contains($myUpdateSQL, 'CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)')
            && str_contains($myUpdateSQL, 'SKIP LOCKED') === false
            && str_contains($mySelectSQL, 'WHERE `claim_token` = ?')
            && str_contains($mySelectSQL, 'CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)')
            && count($captured['sqlite']) === 2
            && str_contains($sqUpdateSQL, 'WHERE "id" = (SELECT "id" FROM')
            && str_contains($sqUpdateSQL, 'RETURNING') === false
            && str_contains($sqSelectSQL, 'WHERE "claim_token" = ?'),
         description: 'Each dialect emits its exact atomic claim SQL (PG SKIP LOCKED RETURNING, MySQL UPDATE LIMIT 1 + binary queue filter + SELECT without SKIP LOCKED, SQLite subquery UPDATE + SELECT without RETURNING)'
      );

      // # 3. WeakMap fencing by Job object identity (same Job::$id after reclaim never inherits new holder's token)
      $token1 = 'tok_holder_1';
      $token2 = 'tok_holder_2';
      $JobSeed = new Job(Recorder::class, ['bin' => "nul\0byte\xFF\xFE\x80"]);
      $JobSeed->postpone(1_700_000_000);
      $encodedSeed = base64_encode(serialize($JobSeed));
      $reserves = 0;
      $activeToken = '';
      $fenceCalls = [];

      $FenceRunner = static function (string $SQL, array $params = []) use (&$reserves, &$activeToken, &$fenceCalls, $encodedSeed, $token1, $token2): array {
         if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
            $reserves++;
            $activeToken = $reserves === 1 ? $token1 : $token2;

            return [
               'rows' => [[
                  'id' => 42,
                  'payload' => $encodedSeed,
                  'claim_token' => $activeToken,
               ]],
               'affected' => 1,
            ];
         }
         if (str_contains($SQL, 'SELECT 1 AS alive')) {
            $match = ($params[2] ?? '') === $activeToken;

            return ['rows' => $match ? [['alive' => 1]] : [], 'affected' => $match ? 1 : 0];
         }
         if (str_contains($SQL, 'DELETE FROM')) {
            $match = ($params[2] ?? '') === $activeToken;
            $fenceCalls[] = ['complete', $params[2], $match];

            return ['rows' => [], 'affected' => $match ? 1 : 0];
         }
         if (str_contains($SQL, 'SET "reserved_until"')) {
            $match = ($params[3] ?? '') === $activeToken;
            $fenceCalls[] = ['renew', $params[3], $match];

            return ['rows' => [], 'affected' => $match ? 1 : 0];
         }

         return ['rows' => [], 'affected' => 0];
      };

      $FenceDriver = new Database(new Config([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'clock' => new Clock(1_700_000_000),
         'runner' => $FenceRunner,
      ]));

      $OldHolder = $FenceDriver->reserve('default');
      // Simulate reclaim: same Job::$id reserved again under token2
      $NewHolder = $FenceDriver->reserve('default');

      yield assert(
         assertion: $OldHolder instanceof Job
            && $NewHolder instanceof Job
            && $OldHolder->id === $NewHolder->id
            && $OldHolder->payload === ['bin' => "nul\0byte\xFF\xFE\x80"]
            && $FenceDriver->renew('default', $OldHolder) === false
            && $FenceDriver->complete('default', $OldHolder) === false
            && $FenceDriver->renew('default', $NewHolder) === true
            && $FenceDriver->complete('default', $NewHolder) === true,
         description: 'WeakMap claim fencing isolates holders by Job object identity even when reclaimed with the same Job::$id, and preserves binary/NUL/invalid-UTF-8 payloads'
      );

      // # 4. MySQL renew() 0-affected confirmation read (same-second renew stays true and preserves claim for release()/bury())
      $myQueries = [];
      $alive = true;
      $MyRenewRunner = static function (string $SQL, array $params = []) use (&$myQueries, &$alive, $encodedSeed): array {
         $myQueries[] = $SQL;
         if (str_contains($SQL, "SET `status` = 'reserved'")) {
            return ['rows' => [], 'affected' => 1];
         }
         if (str_contains($SQL, 'SELECT `id`, `payload`')) {
            return ['rows' => [['id' => 7, 'payload' => $encodedSeed, 'claim_token' => $params[0]]], 'affected' => 1];
         }
         if (str_contains($SQL, 'SET `reserved_until`')) {
            // Simulate MySQL returning 0 affected rows when reserved_until value did not change
            return ['rows' => [], 'affected' => 0];
         }
         if (str_contains($SQL, 'SELECT 1 AS alive')) {
            return ['rows' => $alive ? [['alive' => 1]] : [], 'affected' => $alive ? 1 : 0];
         }
         if (str_contains($SQL, "SET `status` = 'failed'")) {
            return ['rows' => [], 'affected' => $alive ? 1 : 0];
         }

         return ['rows' => [], 'affected' => 0];
      };

      $MyDriver = new Database(new Config([
         'driver' => 'database',
         'dialect' => 'mysql',
         'clock' => new Clock(1_700_000_000),
         'runner' => $MyRenewRunner,
      ]));

      $MyJob = $MyDriver->reserve('default');
      $renewAlive = $MyJob instanceof Job && $MyDriver->renew('default', $MyJob);
      $buryAfterRenew = $MyJob instanceof Job && $MyDriver->bury('default', $MyJob);

      // Now simulate truly lost lease (0 affected AND confirmation SELECT returns empty)
      $MyJob2 = $MyDriver->reserve('default');
      $alive = false;
      $renewLost = $MyJob2 instanceof Job ? $MyDriver->renew('default', $MyJob2) : true;

      yield assert(
         assertion: $renewAlive === true
            && $buryAfterRenew === true
            && $renewLost === false,
         description: 'MySQL renew() confirms 0-affected UPDATE via SELECT before returning false, preserving claim for bury()/release() when still alive'
      );

      // # 5. Bounded contention retries on reserve(): retries deadlock/lock-wait/busy, returns null when exhausted, throws immediately on non-contention error
      $attempts = 0;
      $RetryRunner = static function (string $SQL) use (&$attempts, $encodedSeed): array {
         $attempts++;
         if ($attempts <= 2) {
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction', 1213);
         }
         if (str_contains($SQL, 'UPDATE')) {
            return ['rows' => [['id' => 9, 'payload' => $encodedSeed, 'claim_token' => 'ok']], 'affected' => 1];
         }

         return ['rows' => [], 'affected' => 0];
      };
      $RetryDriver = new Database(new Config(['driver' => 'database', 'dialect' => 'pgsql', 'runner' => $RetryRunner]));
      $RecoveredJob = $RetryDriver->reserve('default');

      $exhaustAttempts = 0;
      $ExhaustDriver = new Database(new Config([
         'driver' => 'database',
         'dialect' => 'sqlite',
         'runner' => static function () use (&$exhaustAttempts): array {
            $exhaustAttempts++;

            throw new RuntimeException('database is locked', 5);
         },
      ]));
      $ExhaustedJob = $ExhaustDriver->reserve('default');

      $nonContentionThrew = false;
      $HardFailDriver = new Database(new Config([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'runner' => static function (): array {
            throw new RuntimeException('relation "bootgly_jobs" does not exist', 0);
         },
      ]));
      try {
         $HardFailDriver->reserve('default');
      }
      catch (RuntimeException) {
         $nonContentionThrew = true;
      }

      yield assert(
         assertion: $RecoveredJob instanceof Job
            && $attempts === 3
            && $ExhaustedJob === null
            && $exhaustAttempts === 6
            && $nonContentionThrew === true,
         description: 'Database reserve() retries transient deadlocks/busy errors up to a bound, returns null (idle) when exhausted, and rethrows non-contention errors immediately'
      );

      // # 6. Driver::list() & Driver::renew() contracts across Sync, File, Redis, Database, and Job::__serialize() with bound renewer
      $listSQL = '';
      $listParams = [];
      $ListDriver = new Database(new Config([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'prefix' => 'app_1:',
         'runner' => static function (string $SQL, array $params = []) use (&$listSQL, &$listParams): array {
            $listSQL = $SQL;
            $listParams = $params;

            return [
               'rows' => [
                  ['queue' => 'app_1:billing'],
                  ['queue' => 'app_1:emails'],
                  ['queue' => 'other:ignored'],
               ],
               'affected' => 3,
            ];
         },
      ]));
      $dbListed = $ListDriver->list();

      $SyncQueues = new Queues(['driver' => 'sync']);
      $SyncQueue = $SyncQueues->fetch('beta');
      $SyncJob = new Job(Recorder::class, ['s' => 1]);
      $SyncQueue->enqueue($SyncJob);
      $syncRenew = $SyncQueue->renew($SyncJob);
      $syncListed = $SyncQueues->list();

      $tmpDir = Temporaries::reserve('queue-list-file');
      try {
         $fileStoreDir = "{$tmpDir}/queues";
         $FileQueues = new Queues(['driver' => 'file', 'path' => $fileStoreDir]);
         $FileQueues->fetch('z-last')->enqueue(new Job(Recorder::class));
         $FileQueues->fetch('a-first')->enqueue(new Job(Recorder::class));
         $fileListed = $FileQueues->list();

         $fileRenewThrew = false;
         try {
            $FileQueues->fetch('a-first')->renew(new Job(Recorder::class));
         }
         catch (RuntimeException) {
            $fileRenewThrew = true;
         }

         $RedisQueues = new Queues(['driver' => 'redis']);
         $redisListed = $RedisQueues->list();
         $redisRenewThrew = false;
         try {
            $RedisQueues->fetch('default')->renew(new Job(Recorder::class));
         }
         catch (RuntimeException) {
            $redisRenewThrew = true;
         }

         // Job with bound Closure serializes cleanly (__serialize excludes $Renewer), and unbound renew() throws
         $BoundJob = new Job(Recorder::class, ['x' => 1]);
         $unboundThrew = false;
         try {
            $BoundJob->renew();
         }
         catch (RuntimeException) {
            $unboundThrew = true;
         }
         $BoundJob->bind(static fn (): bool => true);
         $boundRenewed = $BoundJob->renew();
         $roundTripped = unserialize(serialize($BoundJob), ['allowed_classes' => [Job::class]]);
         $cloned = clone $BoundJob;
         $clonedThrew = false;
         try {
            $cloned->renew();
         }
         catch (RuntimeException) {
            $clonedThrew = true;
         }

         yield assert(
            assertion: str_contains($listSQL, "ESCAPE '!'")
               && ($listParams[0] ?? '') === 'app!_1:%'
               && $dbListed === ['billing', 'emails']
               && $syncRenew === true
               && $syncListed === ['beta']
               && $fileListed === ['a-first', 'z-last']
               && $fileRenewThrew === true
               && $redisListed === null
               && $redisRenewThrew === true
               && $unboundThrew === true
               && $boundRenewed === true
               && $roundTripped instanceof Job
               && $roundTripped->id === $BoundJob->id
               && $clonedThrew === true,
            description: 'Driver::list()/renew() contracts hold across Database, Sync, File and Redis, and Job::__serialize()/__clone() keep Closure renewers out of serialized payloads'
         );

         // # 7. Edge branches: cross-queue fencing, lost-lease release immutability, clear() WeakMap eviction,
         //      empty & !/% prefix list(), dotted schema.table quoting, execute() retry on enqueue/complete,
         //      F5 post-UPDATE SELECT retry on same token + abandon on exhaustion, 'deadlock' queue corrupt throw,
         //      recover() future available_at clamping, File::list() stray file/missing dir, Sync earliest-due & failed-only list()
         $opCalls = [];
         $loseRelease = true;
         $EdgeRunner = static function (string $SQL, array $params = []) use (&$opCalls, &$loseRelease, $encodedSeed): array {
            $opCalls[] = [$SQL, $params];
            if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
               return ['rows' => [['id' => 11, 'payload' => $encodedSeed, 'claim_token' => 'tok_edge']], 'affected' => 1];
            }
            if (str_contains($SQL, "SET \"status\" = 'ready'")) {
               return ['rows' => [], 'affected' => $loseRelease ? 0 : 1];
            }

            return ['rows' => [], 'affected' => 1];
         };
         $EdgeDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'pgsql',
            'table' => 'app_ns.bootgly_jobs',
            'clock' => new Clock(1_700_000_000),
            'runner' => $EdgeRunner,
         ]));
         $EdgeJob = $EdgeDriver->reserve('default');
         $callsBeforeWrongQueue = count($opCalls);
         $wrongComplete = $EdgeJob instanceof Job && $EdgeDriver->complete('other', $EdgeJob);
         $wrongRelease = $EdgeJob instanceof Job && $EdgeDriver->release('other', $EdgeJob);
         $wrongBury = $EdgeJob instanceof Job && $EdgeDriver->bury('other', $EdgeJob);
         $wrongRenew = $EdgeJob instanceof Job && $EdgeDriver->renew('other', $EdgeJob);
         $callsAfterWrongQueue = count($opCalls);

         // Lost-lease release() must NOT mutate $EdgeJob->attempts or $EdgeJob->available
         $attemptsBefore = $EdgeJob instanceof Job ? $EdgeJob->attempts : -1;
         $availBefore = $EdgeJob instanceof Job ? $EdgeJob->available : -1;
         $lostRelease = $EdgeJob instanceof Job && $EdgeDriver->release('default', $EdgeJob, 99);
         $attemptsAfter = $EdgeJob instanceof Job ? $EdgeJob->attempts : -1;
         $availAfter = $EdgeJob instanceof Job ? $EdgeJob->available : -1;

         // clear() evicts local WeakMap claim so subsequent complete() issues ZERO DB calls
         $ClearedJob = $EdgeDriver->reserve('default');
         $EdgeDriver->clear('default');
         $callsBeforeClearedComplete = count($opCalls);
         $clearedComplete = $ClearedJob instanceof Job && $EdgeDriver->complete('default', $ClearedJob);
         $callsAfterClearedComplete = count($opCalls);

         // Empty prefix & !/% prefix list() + MySQL binary list() SQL
         $emptyListSQL = '';
         $EmptyPrefixDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'mysql',
            'prefix' => '',
            'runner' => static function (string $SQL) use (&$emptyListSQL): array {
               $emptyListSQL = $SQL;

               return ['rows' => [['queue' => 'z'], ['queue' => 'a']], 'affected' => 2];
            },
         ]));
         $emptyPrefixListed = $EmptyPrefixDriver->list();

         $bangParam = '';
         $myListSQL = '';
         $BangPrefixDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'mysql',
            'prefix' => 'a!b%c:',
            'runner' => static function (string $SQL, array $params = []) use (&$bangParam, &$myListSQL): array {
               $myListSQL = $SQL;
               $bangParam = (string) ($params[0] ?? '');

               return ['rows' => [['queue' => 'a!b%c:jobs']], 'affected' => 1];
            },
         ]));
         $bangListed = $BangPrefixDriver->list();

         // execute() deadlock retry on enqueue() and complete()
         $enqTries = 0;
         $ExecRetryDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'pgsql',
            'runner' => static function (string $SQL) use (&$enqTries, $encodedSeed): array {
               if (str_contains($SQL, 'INSERT INTO') || str_contains($SQL, 'DELETE FROM')) {
                  $enqTries++;
                  if ($enqTries % 2 === 1) {
                     throw new RuntimeException('deadlock detected', 0);
                  }

                  return ['rows' => [], 'affected' => 1];
               }
               if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
                  return ['rows' => [['id' => 1, 'payload' => $encodedSeed, 'claim_token' => 't1']], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 1];
            },
         ]));
         $retryEnqOk = $ExecRetryDriver->enqueue('default', new Job(Recorder::class));
         $RetryJob = $ExecRetryDriver->reserve('default');
         $retryCompleteOk = $RetryJob instanceof Job && $ExecRetryDriver->complete('default', $RetryJob);

         // F5: SQLite post-UPDATE SELECT busy retries with SAME token (never issues a 2nd UPDATE),
         //     and exhausted SELECT best-effort resets row to ready and returns null
         $f5UpdateTokens = [];
         $f5SelectTokens = [];
         $f5SelectCalls = 0;
         $F5Driver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => static function (string $SQL, array $params = []) use (&$f5UpdateTokens, &$f5SelectTokens, &$f5SelectCalls, $encodedSeed): array {
               if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
                  $f5UpdateTokens[] = (string) ($params[2] ?? '');

                  return ['rows' => [], 'affected' => 1];
               }
               if (str_contains($SQL, 'SELECT "id", "payload"')) {
                  $f5SelectCalls++;
                  $f5SelectTokens[] = (string) ($params[0] ?? '');
                  if ($f5SelectCalls === 1) {
                     throw new RuntimeException('database is locked', 5);
                  }

                  return ['rows' => [['id' => 5, 'payload' => $encodedSeed, 'claim_token' => $params[0]]], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]));
         $F5Job = $F5Driver->reserve('default');

         $f5ExhaustUpdates = 0;
         $f5Abandoned = 0;
         $F5ExhaustDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'mysql',
            'runner' => static function (string $SQL) use (&$f5ExhaustUpdates, &$f5Abandoned): array {
               if (str_contains($SQL, "SET `status` = 'reserved'")) {
                  $f5ExhaustUpdates++;

                  return ['rows' => [], 'affected' => 1];
               }
               if (str_contains($SQL, 'SELECT `id`, `payload`')) {
                  throw new RuntimeException('Lock wait timeout exceeded', 1205);
               }
               if (str_contains($SQL, "SET `status` = 'ready'")) {
                  $f5Abandoned++;

                  return ['rows' => [], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]));
         $F5Exhausted = $F5ExhaustDriver->reserve('default');

         // Non-transient post-UPDATE SELECT error must call abandon() AND rethrow (never swallow as idle)
         $f5FatalAbandoned = 0;
         $f5FatalThrew = false;
         $F5FatalDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'mysql',
            'runner' => static function (string $SQL) use (&$f5FatalAbandoned): array {
               if (str_contains($SQL, "SET `status` = 'reserved'")) {
                  return ['rows' => [], 'affected' => 1];
               }
               if (str_contains($SQL, 'SELECT `id`, `payload`')) {
                  throw new RuntimeException('Unknown column payload');
               }
               if (str_contains($SQL, "SET `status` = 'ready'")) {
                  $f5FatalAbandoned++;

                  return ['rows' => [], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]));
         try {
            $F5FatalDriver->reserve('default');
         }
         catch (RuntimeException $Exception) {
            $f5FatalThrew = str_contains($Exception->getMessage(), 'Unknown column payload');
         }

         // MySQL recover() SQL must also include CONVERT(... USING utf8mb4) binary queue filter
         $myRecoverSQL = '';
         $MyRecoverDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'mysql',
            'runner' => static function (string $SQL) use (&$myRecoverSQL): array {
               $myRecoverSQL = $SQL;

               return ['rows' => [], 'affected' => 0];
            },
         ]));
         $MyRecoverDriver->recover('default');

         // Queue named 'deadlock' with corrupt payload throws after 1 quarantine (never swallowed by detect())
         $deadlockQuarantines = 0;
         $deadlockThrew = false;
         $DeadlockNameDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'pgsql',
            'runner' => static function (string $SQL) use (&$deadlockQuarantines): array {
               if (str_contains($SQL, "SET \"status\" = 'reserved'")) {
                  return ['rows' => [['id' => 77, 'payload' => '!!!not-base64!!!', 'claim_token' => 'dtok']], 'affected' => 1];
               }
               if (str_contains($SQL, "SET \"status\" = 'failed'")) {
                  $deadlockQuarantines++;

                  return ['rows' => [], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]));
         try {
            $DeadlockNameDriver->reserve('deadlock');
         }
         catch (RuntimeException $Exception) {
            $deadlockThrew = str_contains($Exception->getMessage(), 'quarantined on queue deadlock');
         }

         // recover() future available_at clamping on real SQLite
         $ClampDB = new SQL(['driver' => 'sqlite', 'database' => "{$tmpDir}/clamp.sqlite"]);
         $ClampMig = new MigrationRunner($ClampDB, "{$tmpDir}/clamp-migs", "{$tmpDir}/clamp.lock");
         $ClampMig->create('create_bootgly_jobs_clamp', 'queues');
         $ClampMig->up();
         $ClampClock = new Clock(1_700_000_000);
         $ClampRunner = $ClampDB->pin();
         $ClampDriver = new Database(new Config([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'clock' => $ClampClock,
            'visibility' => 30,
            'runner' => $ClampRunner,
         ]));
         $ClampRunner(
            'INSERT INTO "bootgly_jobs" ("queue", "status", "payload", "attempts", "available_at", "reserved_at", "reserved_until", "claim_token", "created_at") VALUES (?, \'reserved\', ?, 0, ?, ?, ?, \'old\', ?)',
            ['default', $encodedSeed, 1_700_000_500, 1_699_999_900, 1_699_999_950, 1_699_999_900]
         );
         $clampedRecovered = $ClampDriver->recover('default');
         $ClampedClaimed = $ClampDriver->reserve('default');

         // File::list() ignores stray regular files and returns [] on missing dir
         file_put_contents("{$fileStoreDir}/stray-file.txt", 'ignore');
         $fileListIgnoresStray = $FileQueues->list();
         $missingDirList = (new Queues(['driver' => 'file', 'path' => "{$tmpDir}/does-not-exist"]))->list();

         // Sync::reserve() picks earliest-due out-of-order job & Sync::list() includes failed-only queues
         $SyncEdgeClock = new Clock(1_700_000_000);
         $SyncEdgeQueues = new Queues(['driver' => 'sync', 'clock' => $SyncEdgeClock]);
         /** @var Sync $SyncEdgeDriver */
         $SyncEdgeDriver = $SyncEdgeQueues->Drivers->fetch('sync');
         $LaterJob = new Job(Recorder::class, ['order' => 'later']);
         $EarlierJob = new Job(Recorder::class, ['order' => 'earlier']);
         $SyncEdgeDriver->release('q1', $LaterJob, 0);
         $SyncEdgeDriver->release('q1', $EarlierJob, -10);
         $FirstSync = $SyncEdgeDriver->reserve('q1');
         $FailedOnlyJob = new Job(Recorder::class, ['order' => 'dead']);
         $SyncEdgeDriver->bury('dead-only', $FailedOnlyJob);
         $syncEdgeList = $SyncEdgeDriver->list();

         yield assert(
            assertion: str_contains($opCalls[0][0] ?? '', '"app_ns"."bootgly_jobs"')
               && $wrongComplete === false
               && $wrongRelease === false
               && $wrongBury === false
               && $wrongRenew === false
               && $callsAfterWrongQueue === $callsBeforeWrongQueue
               && $lostRelease === false
               && $attemptsAfter === $attemptsBefore
               && $availAfter === $availBefore
               && $clearedComplete === false
               && $callsAfterClearedComplete === $callsBeforeClearedComplete
               && str_contains($emptyListSQL, 'DISTINCT CAST(CONVERT(`queue` USING utf8mb4) AS BINARY)')
               && $emptyPrefixListed === ['a', 'z']
               && str_contains($myListSQL, "CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) LIKE CAST(CONVERT(? USING utf8mb4) AS BINARY) ESCAPE '!'")
               && str_contains($myRecoverSQL, 'CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)')
               && $bangParam === 'a!!b!%c:%'
               && $bangListed === ['jobs']
               && $retryEnqOk === true
               && $retryCompleteOk === true
               && $enqTries === 4
               && $F5Job instanceof Job
               && count($f5UpdateTokens) === 1
               && count($f5SelectTokens) === 2
               && $f5SelectTokens[0] === $f5UpdateTokens[0]
               && $f5SelectTokens[1] === $f5UpdateTokens[0]
               && $F5Exhausted === null
               && $f5ExhaustUpdates === 1
               && $f5Abandoned === 1
               && $f5FatalAbandoned === 1
               && $f5FatalThrew === true
               && $deadlockThrew === true
               && $deadlockQuarantines === 1
               && $clampedRecovered === 1
               && $ClampedClaimed instanceof Job
               && $fileListIgnoresStray === ['a-first', 'z-last']
               && $missingDirList === []
               && $FirstSync instanceof Job
               && ($FirstSync->payload['order'] ?? null) === 'earlier'
               && $syncEdgeList === ['dead-only', 'q1'],
            description: 'Database, File and Sync edge contracts hold (cross-queue fencing, lost-lease immutability, clear eviction, binary/empty/!% list, dotted table, execute retries, F5 same-token SELECT retry & abandon, deadlock queue name, recover clamping, File stray/missing, Sync earliest-due & failed-only)'
         );
      }
      finally {
         remove_recursively($tmpDir);
      }
   }
);
