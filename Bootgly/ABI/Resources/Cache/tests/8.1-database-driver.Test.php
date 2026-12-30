<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache;


use const BOOTGLY_ROOT_BASE;
use const NAN;
use const PHP_BINARY;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const SQLITE3_ASSOC;
use const SQLITE3_INTEGER;
use const SQLITE3_TEXT;
use function array_filter;
use function assert;
use function base64_encode;
use function count;
use function extension_loaded;
use function fclose;
use function function_exists;
use function hash;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function is_int;
use function is_resource;
use function print_r;
use function proc_close;
use function proc_open;
use function serialize;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function strtoupper;
use function var_export;
use Closure;
use Exception;
use InvalidArgumentException;
use PDOException;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SQLite3;
use Throwable;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers\Database;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


enum CacheDbSuit_8_1
{
   case Spades;
}

final class CacheDbValue_8_1
{
   public static int $woken = 0;
   public string $label;


   public function __construct (string $label = 'ok')
   {
      $this->label = $label;
   }

   public function __wakeup (): void
   {
      self::$woken++;
   }
}


return new Test(
   description: 'Cache(Database): guards, per-method 3-dialect SQL shape, cross-prefix isolation, full Atomic/Cache contract on SQLite, H-CACHE-3/PHP === CAS parity, sweep throttling, retry/error classification, and fork-safe factory',
   skip: extension_loaded('sqlite3') === false,
   test: function () {
      $dir = Temporaries::reserve('cache-database-driver');

      $hashKey = static fn (string $prefix, string $key): string => hash(
         'sha256',
         strlen($prefix) . ':' . $prefix . "\0" . $key
      );

      $makeSQLite = static function (string $path): array {
         $Handle = new SQLite3($path);
         $Handle->enableExceptions(true);
         $Handle->busyTimeout(5_000);
         $Handle->exec(
            'CREATE TABLE IF NOT EXISTS "bootgly_cache" ('
            . '"key_hash" TEXT NOT NULL PRIMARY KEY,'
            . '"prefix" TEXT NOT NULL,'
            . '"payload" TEXT NOT NULL,'
            . '"tags" TEXT NOT NULL,'
            . '"expires_at" INTEGER NOT NULL,'
            . '"updated_at" INTEGER NOT NULL'
            . ')'
         );
         $Handle->exec('CREATE INDEX IF NOT EXISTS "bootgly_cache_prefix_expires_idx" ON "bootgly_cache" ("prefix", "expires_at")');
         $Handle->exec('CREATE INDEX IF NOT EXISTS "bootgly_cache_expires_idx" ON "bootgly_cache" ("expires_at")');

         $Runner = static function (string $SQL, array $parameters = []) use ($Handle): array {
            $Statement = $Handle->prepare($SQL);
            foreach ($parameters as $index => $parameter) {
               $Statement->bindValue($index + 1, $parameter, is_int($parameter) ? SQLITE3_INTEGER : SQLITE3_TEXT);
            }
            $Result = $Statement->execute();
            $rows = [];
            if ($Result->numColumns() > 0) {
               while (($row = $Result->fetchArray(SQLITE3_ASSOC)) !== false) {
                  $rows[] = $row;
               }
            }
            $Result->finalize();
            $Statement->close();

            return [
               'rows' => $rows,
               'affected' => $Handle->changes(),
            ];
         };

         return [$Handle, $Runner];
      };

      $Handle = null;

      try {
         // # 1. Constructor & configuration guards (including R1-06 NUL/invalid UTF-8 prefix and trailing-newline table)
         $NoopRunner = static fn (string $SQL, array $parameters = []): array => ['rows' => [], 'affected' => 0];
         $guardChecks = [];

         $cases = [
            'missing runner' => ['driver' => 'database', 'dialect' => 'sqlite'],
            'unsupported dialect' => ['driver' => 'database', 'dialect' => 'oracle', 'runner' => $NoopRunner],
            'empty dialect' => ['driver' => 'database', 'dialect' => '', 'runner' => $NoopRunner],
            'bad table injection' => ['driver' => 'database', 'dialect' => 'sqlite', 'table' => 'bootgly_cache;DROP TABLE x', 'runner' => $NoopRunner],
            'bad table newline' => ['driver' => 'database', 'dialect' => 'sqlite', 'table' => "bootgly_cache\n", 'runner' => $NoopRunner],
            'bad table digit' => ['driver' => 'database', 'dialect' => 'sqlite', 'table' => '1cache', 'runner' => $NoopRunner],
            'bad table three segments' => ['driver' => 'database', 'dialect' => 'sqlite', 'table' => 'a.b.c', 'runner' => $NoopRunner],
            'bad table 64 chars' => ['driver' => 'database', 'dialect' => 'sqlite', 'table' => str_repeat('a', 64), 'runner' => $NoopRunner],
            'oversized prefix' => ['driver' => 'database', 'dialect' => 'sqlite', 'prefix' => str_repeat('p', 129), 'runner' => $NoopRunner],
            'nul prefix' => ['driver' => 'database', 'dialect' => 'sqlite', 'prefix' => "app\0:", 'runner' => $NoopRunner],
            'invalid utf8 prefix' => ['driver' => 'database', 'dialect' => 'sqlite', 'prefix' => "app\xFF:", 'runner' => $NoopRunner],
         ];
         foreach ($cases as $label => $cfg) {
            $threw = false;
            try {
               new Cache($cfg);
            }
            catch (InvalidArgumentException) {
               $threw = true;
            }
            $guardChecks[$label] = $threw;
         }

         $BoundaryPrefix = new Cache([
            'driver' => 'database',
            'dialect' => 'SQLITE',
            'table' => 'main.bootgly_cache',
            'prefix' => str_repeat('p', 128),
            'runner' => $NoopRunner,
         ]);

         yield assert(
            assertion: array_filter($guardChecks) === $guardChecks
               && $BoundaryPrefix->Driver instanceof Database
               && $BoundaryPrefix->Driver instanceof Atomic,
            description: 'Database driver enforces dialect, table (incl. trailing newline), prefix (length, NUL, UTF-8) and runner guards and implements Atomic'
         );

         // # 2a. Per-method PostgreSQL SQL shape & return-value verification across ALL 13 public methods (R1-T2)
         $Clock = new Clock(1_700_000_000);
         $pgEncodedVal = base64_encode(serialize(['v' => 'ok']));
         $pgEncodedInt = base64_encode(serialize(['v' => 10]));
         $pgLog = [];
         $pgMode = 'hit';
         $PgRunner = static function (string $SQL, array $parameters = []) use (&$pgLog, &$pgMode, $pgEncodedVal, $pgEncodedInt): array {
            $pgLog[] = [$SQL, $parameters];

            if (str_contains($SQL, 'SELECT "payload", "expires_at"')) {
               return ['rows' => [['payload' => $pgEncodedVal, 'expires_at' => 1_700_000_050]], 'affected' => 1];
            }
            if (str_contains($SQL, 'SELECT "payload"')) {
               if ($pgMode === 'miss') {
                  return ['rows' => [], 'affected' => 0];
               }
               if ($pgMode === 'int') {
                  return ['rows' => [['payload' => $pgEncodedInt]], 'affected' => 1];
               }

               return ['rows' => [['payload' => $pgEncodedVal]], 'affected' => 1];
            }
            if (str_contains($SQL, 'RETURNING')) {
               return $pgMode === 'empty-returning'
                  ? ['rows' => [], 'affected' => 0]
                  : ['rows' => [['key_hash' => 'ok']], 'affected' => 1];
            }

            return ['rows' => [], 'affected' => 2];
         };
         $PgCache = new Cache([
            'driver' => 'database',
            'dialect' => 'PGSQL',
            'table' => 'public.bootgly_cache',
            'prefix' => 'pg:',
            'clock' => $Clock,
            'runner' => $PgRunner,
         ]);
         $capturePg = static function (Closure $Op) use (&$pgLog): array {
            $pgLog = [];
            $ret = $Op();

            return [$ret, $pgLog];
         };

         [$pgFetch, $qFetch] = $capturePg(static fn (): mixed => $PgCache->fetch('k'));
         [$pgStore, $qStore] = $capturePg(static fn (): bool => $PgCache->store('k', 'v', 30, ['t1']));
         [$pgCreateTrue, $qCreateTrue] = $capturePg(static fn (): bool => $PgCache->create('k2', 'v2', 30));
         $pgMode = 'empty-returning';
         [$pgCreateFalse, $qCreateFalse] = $capturePg(static fn (): bool => $PgCache->create('k2', 'v2', 30));
         $pgMode = 'hit';
         [$pgSwapTrue, $qSwapTrue] = $capturePg(static fn (): bool => $PgCache->swap('k', 'v', 'v3', 30));
         $pgMode = 'empty-returning';
         [$pgSwapFalse, $qSwapFalse] = $capturePg(static fn (): bool => $PgCache->swap('k', 'v', 'v3', 30));
         $pgMode = 'hit';
         [$pgEvictTrue, $qEvictTrue] = $capturePg(static fn (): bool => $PgCache->evict('k', 'v3'));
         $pgMode = 'empty-returning';
         [$pgEvictFalse, $qEvictFalse] = $capturePg(static fn (): bool => $PgCache->evict('k', 'v3'));
         $pgMode = 'hit';
         [$pgRenewTrue, $qRenewTrue] = $capturePg(static fn (): bool => $PgCache->renew('k', 60));
         $pgMode = 'miss';
         [$pgRenewFalse, $qRenewFalse] = $capturePg(static fn (): bool => $PgCache->renew('k', 60));
         $pgMode = 'hit';
         [$pgDelete, $qDelete] = $capturePg(static fn (): bool => $PgCache->delete('k'));
         [$pgClear, $qClear] = $capturePg(static fn (): bool => $PgCache->clear());
         [$pgCheck, $qCheck] = $capturePg(static fn (): bool => $PgCache->check('k'));
         $pgMode = 'int';
         [$pgInc1, $qInc1] = $capturePg(static fn (): int => $PgCache->increment('cnt', 1, 30));
         [$pgInc0, $qInc0] = $capturePg(static fn (): int => $PgCache->increment('cnt', 0, 30));
         $pgMode = 'hit';
         [$pgRemain, $qRemain] = $capturePg(static fn (): int => $PgCache->remain('k'));
         [$pgInvalidate, $qInvalidate] = $capturePg(static fn (): bool => $PgCache->invalidate('t1'));
         [$pgPurge, $qPurge] = $capturePg(static fn (): int => $PgCache->purge());

         $pgNoNow = true;
         foreach ([$qFetch, $qStore, $qCreateTrue, $qSwapTrue, $qEvictTrue, $qRenewTrue, $qDelete, $qClear, $qCheck, $qInc1, $qInc0, $qRemain, $qInvalidate, $qPurge] as $batch) {
            foreach ($batch as [$sql]) {
               if (str_contains($sql, 'now()')) {
                  $pgNoNow = false;
               }
            }
         }

         yield assert(
            assertion: $pgNoNow === true
               && $pgFetch === 'ok' && count($qFetch) === 1 && str_contains($qFetch[0][0], 'SELECT "payload" FROM "public"."bootgly_cache" WHERE "key_hash" = $1')
               && $pgStore === true && count($qStore) === 1 && str_contains($qStore[0][0], 'INSERT INTO "public"."bootgly_cache"') && str_contains($qStore[0][0], 'ON CONFLICT ("key_hash") DO UPDATE')
               && $pgCreateTrue === true && $pgCreateFalse === false && count($qCreateTrue) === 1
               && str_contains($qCreateTrue[0][0], 'AS "bootgly_target"') && str_contains($qCreateTrue[0][0], 'WHERE "bootgly_target"."expires_at" > 0 AND "bootgly_target"."expires_at" <= $7 RETURNING "key_hash"')
               && $pgSwapTrue === true && $pgSwapFalse === false && count($qSwapTrue) === 1 && str_contains($qSwapTrue[0][0], 'UPDATE "public"."bootgly_cache"') && str_contains($qSwapTrue[0][0], 'AND "payload" = $2') && str_contains($qSwapTrue[0][0], 'RETURNING "key_hash"')
               && $pgEvictTrue === true && $pgEvictFalse === false && count($qEvictTrue) === 1 && str_contains($qEvictTrue[0][0], 'DELETE FROM "public"."bootgly_cache"') && str_contains($qEvictTrue[0][0], 'AND "payload" = $2') && str_contains($qEvictTrue[0][0], 'RETURNING "key_hash"')
               && $pgRenewTrue === true && $pgRenewFalse === false && count($qRenewTrue) === 2
               && str_contains($qRenewTrue[0][0], 'SELECT "payload"') && str_contains($qRenewTrue[1][0], 'UPDATE "public"."bootgly_cache"') && str_contains($qRenewTrue[1][0], 'AND "payload" = $2') && str_contains($qRenewTrue[1][0], 'RETURNING "key_hash"')
               && $pgDelete === true && count($qDelete) === 1 && str_contains($qDelete[0][0], 'DELETE FROM "public"."bootgly_cache" WHERE "key_hash" = $1')
               && $pgClear === true && count($qClear) === 1 && str_contains($qClear[0][0], 'DELETE FROM "public"."bootgly_cache" WHERE "prefix" = $1')
               && $pgCheck === true && count($qCheck) === 1 && str_contains($qCheck[0][0], 'SELECT "payload" FROM "public"."bootgly_cache"')
               && $pgInc1 === 11 && count($qInc1) === 2 && str_contains($qInc1[1][0], 'UPDATE "public"."bootgly_cache"') && str_contains($qInc1[1][0], 'AND "payload" = $2') && str_contains($qInc1[1][0], 'RETURNING "key_hash"')
               && $pgInc0 === 10 && count($qInc0) === 1 && str_contains($qInc0[0][0], 'SELECT "payload"')
               && $pgRemain === 50 && count($qRemain) === 1 && str_contains($qRemain[0][0], 'SELECT "payload", "expires_at"')
               && $pgInvalidate === true && count($qInvalidate) === 1 && str_contains($qInvalidate[0][0], 'position($2 in "tags") > 0')
               && $pgPurge === 2 && count($qPurge) === 1 && str_contains($qPurge[0][0], 'DELETE FROM "public"."bootgly_cache" WHERE "prefix" = $1 AND "expires_at" > 0 AND "expires_at" <= $2'),
            description: 'PostgreSQL dialect emits exact per-method SQL, RETURNING checks, $N placeholders, 0-UPDATE $by=0 increment and Clock timestamps across all 13 methods'
         );

         // # 2b. Per-method MySQL SQL shape, 2-step create/1062, and 0-affected renew/swap confirmation probes (R1-T1 + R1-T2)
         $mysqlLog = [];
         $mysqlMode = 'normal';
         $MysqlRunner = static function (string $SQL, array $parameters = []) use (&$mysqlLog, &$mysqlMode, $pgEncodedVal, $pgEncodedInt): array {
            $mysqlLog[] = [$SQL, $parameters];

            if ($mysqlMode === 'dup' && str_starts_with($SQL, 'INSERT INTO')) {
               throw new RuntimeException("Duplicate entry 'abc' for key 'PRIMARY'", 1062);
            }
            if ($mysqlMode === 'pdo-dup' && str_starts_with($SQL, 'INSERT INTO')) {
               $Pdo = new PDOException('opaque collision', 23000);
               $Pdo->errorInfo = ['23000', 1062, 'opaque'];
               throw $Pdo;
            }
            if ($mysqlMode === 'msg-dup' && str_starts_with($SQL, 'INSERT INTO')) {
               throw new RuntimeException('Duplicate entry for primary key', 0);
            }
            if ($mysqlMode === 'syntax' && str_starts_with($SQL, 'INSERT INTO')) {
               throw new RuntimeException('You have an error in your SQL syntax', 1064);
            }
            if (str_contains($SQL, 'SELECT `payload`, `expires_at`')) {
               return ['rows' => [['payload' => $pgEncodedVal, 'expires_at' => 1_700_000_050]], 'affected' => 1];
            }
            if (str_contains($SQL, 'SELECT `payload`')) {
               if ($mysqlMode === 'int') {
                  return ['rows' => [['payload' => $pgEncodedInt]], 'affected' => 1];
               }

               return ['rows' => [['payload' => $pgEncodedVal]], 'affected' => 1];
            }
            if ($mysqlMode === 'unchanged') {
               if (str_starts_with($SQL, 'UPDATE ')) {
                  return ['rows' => [], 'affected' => 0];
               }
               if (str_starts_with($SQL, 'SELECT 1 AS `alive`')) {
                  return ['rows' => [['alive' => 1]], 'affected' => 1];
               }
            }
            if ($mysqlMode === 'missing') {
               if (str_starts_with($SQL, 'UPDATE ')) {
                  return ['rows' => [], 'affected' => 0];
               }
               if (str_starts_with($SQL, 'SELECT 1 AS `alive`')) {
                  return ['rows' => [], 'affected' => 0];
               }
            }

            return ['rows' => [], 'affected' => 1];
         };
         $MysqlCache = new Cache([
            'driver' => 'database',
            'dialect' => 'MySQL',
            'table' => 'app.bootgly_cache',
            'prefix' => 'my:',
            'clock' => $Clock,
            'runner' => $MysqlRunner,
         ]);
         $captureMy = static function (Closure $Op) use (&$mysqlLog): array {
            $mysqlLog = [];
            $ret = $Op();

            return [$ret, $mysqlLog];
         };

         [$myFetch, $mqFetch] = $captureMy(static fn (): mixed => $MysqlCache->fetch('k'));
         [$myStore, $mqStore] = $captureMy(static fn (): bool => $MysqlCache->store('k', 'v', 30, ['t1']));
         [$myCreateOk, $mqCreate] = $captureMy(static fn (): bool => $MysqlCache->create('k2', 'v2', 30));
         $mysqlMode = 'dup';
         $myCreateDup = $MysqlCache->create('k2', 'v2', 30);
         $mysqlMode = 'pdo-dup';
         $myCreatePdoDup = $MysqlCache->create('k2', 'v2', 30);
         $mysqlMode = 'msg-dup';
         $myCreateMsgDup = $MysqlCache->create('k2', 'v2', 30);
         $mysqlMode = 'syntax';
         $mySyntaxRethrown = false;
         try {
            $MysqlCache->create('k3', 'v3', 30);
         }
         catch (RuntimeException $Exception) {
            $mySyntaxRethrown = $Exception->getCode() === 1064;
         }

         $mysqlMode = 'unchanged';
         [$myRenewSame, $mqRenewSame] = $captureMy(static fn (): bool => $MysqlCache->renew('k', 30));
         [$mySwapSame, $mqSwapSame] = $captureMy(static fn (): bool => $MysqlCache->swap('k', 'same', 'same', 30));
         [$mySwapDiff, $mqSwapDiff] = $captureMy(static fn (): bool => $MysqlCache->swap('k', 'old', 'new', 30));

         $mysqlMode = 'missing';
         [$mySwapMissing, $mqSwapMissing] = $captureMy(static fn (): bool => $MysqlCache->swap('k', 'same', 'same', 30));
         // For renew() missing probe: first SELECT returns row, UPDATE returns 0, probe returns [], then next SELECT returns []
         $renewProbeCalls = 0;
         $MysqlRenewMissing = new Cache([
            'driver' => 'database',
            'dialect' => 'mysql',
            'table' => 'app.bootgly_cache',
            'prefix' => 'my:',
            'clock' => $Clock,
            'runner' => static function (string $SQL, array $parameters = []) use (&$renewProbeCalls, $pgEncodedVal): array {
               if (str_contains($SQL, 'SELECT `payload`')) {
                  $renewProbeCalls++;

                  return $renewProbeCalls === 1
                     ? ['rows' => [['payload' => $pgEncodedVal]], 'affected' => 1]
                     : ['rows' => [], 'affected' => 0];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]);
         $myRenewMissing = $MysqlRenewMissing->renew('k', 30);

         $mysqlMode = 'normal';
         [$myEvict, $mqEvict] = $captureMy(static fn (): bool => $MysqlCache->evict('k', 'v'));
         [$myDelete, $mqDelete] = $captureMy(static fn (): bool => $MysqlCache->delete('k'));
         [$myClear, $mqClear] = $captureMy(static fn (): bool => $MysqlCache->clear());
         [$myCheck, $mqCheck] = $captureMy(static fn (): bool => $MysqlCache->check('k'));
         $mysqlMode = 'int';
         [$myInc1, $mqInc1] = $captureMy(static fn (): int => $MysqlCache->increment('cnt', 1, 30));
         [$myInc0, $mqInc0] = $captureMy(static fn (): int => $MysqlCache->increment('cnt', 0, 30));
         $mysqlMode = 'normal';
         [$myRemain, $mqRemain] = $captureMy(static fn (): int => $MysqlCache->remain('k'));
         [$myInvalidate, $mqInvalidate] = $captureMy(static fn (): bool => $MysqlCache->invalidate('t1'));
         [$myPurge, $mqPurge] = $captureMy(static fn (): int => $MysqlCache->purge());

         $binPrefix = 'CAST(CONVERT(`prefix` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)';
         $binPayload = 'CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)';
         $binTags = 'LOCATE(CAST(CONVERT(? USING utf8mb4) AS BINARY), CAST(CONVERT(`tags` USING utf8mb4) AS BINARY)) > 0';

         yield assert(
            assertion: $myFetch === 'ok' && count($mqFetch) === 1 && str_contains($mqFetch[0][0], 'SELECT `payload` FROM `app`.`bootgly_cache`')
               && $myStore === true && count($mqStore) === 1 && str_contains($mqStore[0][0], 'ON DUPLICATE KEY UPDATE')
               && $myCreateOk === true && count($mqCreate) === 2
               && str_contains($mqCreate[0][0], 'DELETE FROM `app`.`bootgly_cache` WHERE `key_hash` = ? AND `expires_at` > 0 AND `expires_at` <= ?')
               && str_contains($mqCreate[1][0], 'INSERT INTO `app`.`bootgly_cache`')
               && $myCreateDup === false && $myCreatePdoDup === false && $myCreateMsgDup === false && $mySyntaxRethrown === true
               && $myRenewSame === true && count($mqRenewSame) === 3
               && str_contains($mqRenewSame[1][0], $binPayload)
               && str_contains($mqRenewSame[2][0], 'SELECT 1 AS `alive`') && str_contains($mqRenewSame[2][0], $binPayload) && str_contains($mqRenewSame[2][0], '`expires_at` = ?')
               && $myRenewMissing === false
               && $mySwapSame === true && count($mqSwapSame) === 2
               && str_contains($mqSwapSame[0][0], $binPayload)
               && str_contains($mqSwapSame[1][0], 'SELECT 1 AS `alive`') && str_contains($mqSwapSame[1][0], $binPrefix) && str_contains($mqSwapSame[1][0], $binPayload)
               && str_contains($mqSwapSame[1][0], 'CAST(CONVERT(`tags` USING utf8mb4) AS BINARY)') && str_contains($mqSwapSame[1][0], '`expires_at` = ?')
               && $mySwapMissing === false && count($mqSwapMissing) === 2
               && $mySwapDiff === false && count($mqSwapDiff) === 1
               && $myEvict === true && count($mqEvict) === 1 && str_contains($mqEvict[0][0], $binPayload)
               && $myDelete === true && count($mqDelete) === 1 && str_contains($mqDelete[0][0], 'DELETE FROM `app`.`bootgly_cache` WHERE `key_hash` = ?')
               && $myClear === true && count($mqClear) === 1 && str_contains($mqClear[0][0], $binPrefix)
               && $myCheck === true && count($mqCheck) === 1
               && $myInc1 === 11 && count($mqInc1) === 2 && str_contains($mqInc1[1][0], $binPayload)
               && $myInc0 === 10 && count($mqInc0) === 1
               && $myRemain === 50 && count($mqRemain) === 1
               && $myInvalidate === true && count($mqInvalidate) === 1 && str_contains($mqInvalidate[0][0], $binPrefix) && str_contains($mqInvalidate[0][0], $binTags)
               && $myPurge === 1 && count($mqPurge) === 1 && str_contains($mqPurge[0][0], $binPrefix),
            description: 'MySQL dialect emits exact per-method SQL, 2-step create/1062 (incl. PDO errorInfo/message), binary UTF-8 casts, and 0-affected renew/swap probes across all 13 methods'
         );

         // # 3. Full Cache + Atomic contract on live SQLite (zero RETURNING anywhere!)
         $sqlitePath = "{$dir}/cache.sqlite";
         [$Handle, $RawSQLiteRunner] = $makeSQLite($sqlitePath);
         $sqliteQueries = [];
         $SQLiteRunner = static function (string $SQL, array $parameters = []) use ($RawSQLiteRunner, &$sqliteQueries): array {
            $sqliteQueries[] = $SQL;

            return $RawSQLiteRunner($SQL, $parameters);
         };

         $Cache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'app:',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);
         $OtherPrefix = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'other:',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);
         $BarePrefix = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => '',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);

         // # 3a. Scalar, binary, NUL, invalid UTF-8, false, 0, '', null round-trip + domain-separated SHA-256 primary key
         $secretKey = 'mcp-session-secret-token-987654';
         $binary = [
            'nul' => "left\0right",
            'invalid_utf8' => "\xFF\xFE\x80\x81",
            'nested' => ['ok' => true, 'zero' => 0, 'empty' => '', 'false' => false, 'null' => null],
         ];
         $Cache->store($secretKey, $binary, 60);
         $Cache->store('bool-false', false);
         $Cache->store('int-zero', 0);
         $Cache->store('str-empty', '');
         $Cache->store('val-null', null);

         $rawHashes = [];
         $res = $Handle->query('SELECT key_hash FROM bootgly_cache');
         while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rawHashes[] = (string) $row['key_hash'];
         }
         $res->finalize();

         $expectedSecretHash = $hashKey('app:', "app:{$secretKey}");
         $noRawKeyStored = in_array($expectedSecretHash, $rawHashes, true)
            && str_contains(implode(',', $rawHashes), $secretKey) === false;

         yield assert(
            assertion: $Cache->fetch($secretKey) === $binary
               && $Cache->fetch('bool-false') === false && $Cache->check('bool-false') === true && $Cache->remain('bool-false') === -1
               && $Cache->fetch('int-zero') === 0 && $Cache->check('int-zero') === true
               && $Cache->fetch('str-empty') === '' && $Cache->check('str-empty') === true
               && $Cache->fetch('val-null') === null && $Cache->check('val-null') === true && $Cache->remain('val-null') === -1
               && $Cache->remain($secretKey) === 60
               && $Cache->remain('absent') === -2
               && $noRawKeyStored === true,
            description: 'SQLite Database cache round-trips binary/NUL/invalid-UTF-8/false/0/empty/null cleanly and hashes keys with prefix-domain-separated SHA-256'
         );

         // # 3a-2. R1-01: cross-prefix poisoning resistance (prefix '' vs 'admin:' and 'tenant' vs 'tenant1:')
         $Admin = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'admin:',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);
         $TenantA = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'tenant',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);
         $TenantB = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'tenant1:',
            'clock' => $Clock,
            'runner' => $SQLiteRunner,
         ]);

         $BarePrefix->store('admin:role', 'poisoned', 60);
         $adminMissPoison = $Admin->fetch('role') === null && $Admin->check('role') === false && $Admin->remain('role') === -2;
         $Admin->store('role', 'real-admin', 60);
         $bothDistinct = $BarePrefix->fetch('admin:role') === 'poisoned' && $Admin->fetch('role') === 'real-admin';
         $Admin->clear();
         $clearIsolated = $Admin->fetch('role') === null && $BarePrefix->fetch('admin:role') === 'poisoned';

         $TenantA->store('1:secret', 'from-tenant', 60);
         $tenantSplitIsolated = $TenantB->fetch('secret') === null && $TenantA->fetch('1:secret') === 'from-tenant';
         $TenantA->clear();
         $BarePrefix->clear();

         yield assert(
            assertion: $adminMissPoison && $bothDistinct && $clearIsolated && $tenantSplitIsolated,
            description: 'R1-01: length-delimited prefix domain separation prevents cross-prefix poisoning between empty/adjacent prefixes'
         );

         // # 3b. Atomic create / swap / evict / renew / NAN / nested NAN / -0.0 === 0.0 / null / false / expiry lifecycle
         $createNew = $Cache->create('slot', 'v1', 10, ['t-live']);
         $createDup = $Cache->create('slot', 'v2', 10, ['t-dup']);
         $Cache->invalidate('t-dup');
         $afterFailedCreate = $Cache->fetch('slot');

         $swapWrong = $Cache->swap('slot', 'wrong', 'v2');
         $swapNan = $Cache->swap('slot', NAN, 'v2');
         $swapSame = $Cache->swap('slot', 'v1', 'v1', 10);
         $swapOk = $Cache->swap('slot', 'v1', 'v2', 10);
         $swapNull = $Cache->swap('val-null', null, 'was-null');
         $swapFalse = $Cache->swap('bool-false', false, true);

         // R1-04: PHP strict `===` parity for -0.0 vs 0.0 and nested NAN
         $Cache->store('neg-zero', -0.0, 60);
         $swapNegZero = $Cache->swap('neg-zero', 0.0, 'matched-zero', 60);
         $Cache->store('neg-zero-evict', -0.0, 60);
         $evictNegZero = $Cache->evict('neg-zero-evict', 0.0);
         $Cache->store('nested-nan', ['a' => NAN], 60);
         $swapNestedNan = $Cache->swap('nested-nan', ['a' => NAN], 'hijack', 60);
         $evictNestedNan = $Cache->evict('nested-nan', ['a' => NAN]);

         $Clock->advance(4);
         $remainBeforeRenew = $Cache->remain('slot');
         $renewOk = $Cache->renew('slot', 20);
         $remainAfterRenew = $Cache->remain('slot');

         $evictWrong = $Cache->evict('slot', 'v1');
         $evictNan = $Cache->evict('slot', NAN);
         $evictOk = $Cache->evict('slot', 'v2');
         $swapAfterEvict = $Cache->swap('slot', 'v2', 'resurrect');
         $evictMissing = $Cache->evict('slot', 'v2');
         $renewMissing = $Cache->renew('slot', 10);

         // Expiry boundary: expires at exactly now + TTL
         $Cache->create('exp', 'old', 5);
         $Clock->advance(5);
         $expiredCheck = $Cache->check('exp');
         $expiredFetch = $Cache->fetch('exp');
         $expiredRemain = $Cache->remain('exp');
         $expiredSwap = $Cache->swap('exp', 'old', 'new');
         $expiredEvict = $Cache->evict('exp', 'old');
         $expiredRenew = $Cache->renew('exp', 30);
         $recreateAfterExpiry = $Cache->create('exp', 'reborn', 30);
         $rebornValue = $Cache->fetch('exp');

         // Permanent entry cannot be overwritten by create()
         $Cache->store('perm', 'forever', 0);
         $createOverPerm = $Cache->create('perm', 'override', 10);

         yield assert(
            assertion: $createNew === true
               && $createDup === false
               && $afterFailedCreate === 'v1'
               && $swapWrong === false
               && $swapNan === false
               && $swapSame === true
               && $swapOk === true
               && $swapNull === true && $Cache->fetch('val-null') === 'was-null'
               && $swapFalse === true && $Cache->fetch('bool-false') === true
               && $swapNegZero === true && $Cache->fetch('neg-zero') === 'matched-zero'
               && $evictNegZero === true && $Cache->check('neg-zero-evict') === false
               && $swapNestedNan === false && $evictNestedNan === false
               && $remainBeforeRenew === 6
               && $renewOk === true
               && $remainAfterRenew === 20
               && $evictWrong === false
               && $evictNan === false
               && $evictOk === true
               && $swapAfterEvict === false
               && $evictMissing === false
               && $renewMissing === false
               && $expiredCheck === false
               && $expiredFetch === null
               && $expiredRemain === -2
               && $expiredSwap === false
               && $expiredEvict === false
               && $expiredRenew === false
               && $recreateAfterExpiry === true
               && $rebornValue === 'reborn'
               && $createOverPerm === false,
            description: 'Atomic create/swap/evict/renew enforce exact values, -0.0 === 0.0, nested NAN refusal, expiry boundaries and permanent-key protection'
         );

         // # 3c. increment / decrement, CACHE-21 non-int types, CAS retry/exhaustion, overflow, direct-driver TTL checks (R1-T5)
         $c1 = $Cache->increment('rate', 1, 30);
         $Clock->advance(10);
         $c2 = $Cache->increment('rate', 4, 999);
         $c3 = $Cache->decrement('rate', 2, 999);
         $cZero = $Cache->increment('rate', 0, 999);
         $rateRemain = $Cache->remain('rate');

         // Counter preserves existing tags when incremented
         $Cache->store('tagged-counter', 5, 0, ['metrics']);
         $tcInc = $Cache->increment('tagged-counter', 3);
         $Cache->invalidate('metrics');
         $tcAfterInvalidate = $Cache->check('tagged-counter');

         // Absent counter with by = 0 creates at 0
         $zeroCreated = $Cache->increment('zero-counter', 0, 20);
         $zeroRemain = $Cache->remain('zero-counter');

         // Non-int entries refused (CACHE-21): text, numeric string '42', float 1.5, bool true
         $nonIntRefused = [];
         foreach (['text' => 'hello', 'numeric-str' => '42', 'float' => 1.5, 'bool' => true] as $label => $nonInt) {
            $Cache->store("non-int-{$label}", $nonInt);
            $threw = false;
            try {
               $Cache->increment("non-int-{$label}");
            }
            catch (RuntimeException $Exception) {
               $threw = str_contains($Exception->getMessage(), 'not an integer counter');
            }
            $nonIntRefused[$label] = $threw;
         }

         // Integer overflow refused cleanly (never promoted to float)
         $Cache->store('max-int', PHP_INT_MAX);
         $Cache->store('min-int', PHP_INT_MIN);
         $maxOverflowRefused = false;
         $minOverflowRefused = false;
         try {
            $Cache->increment('max-int', 1);
         }
         catch (RuntimeException $Exception) {
            $maxOverflowRefused = str_contains($Exception->getMessage(), 'overflows');
         }
         try {
            $Cache->decrement('min-int', 1);
         }
         catch (RuntimeException $Exception) {
            $minOverflowRefused = str_contains($Exception->getMessage(), 'overflows');
         }

         // Direct driver call: negative TTL refused across store/create/swap/renew/live-increment, huge TTL saturates at HORIZON
         $directNeg = [];
         $Cache->Driver->store('app:live-inc', 5, 60);
         $directNegOps = [
            'store' => static fn () => $Cache->Driver->store('app:neg', 1, -1),
            'create' => static fn () => $Cache->Driver->create('app:neg', 1, -1),
            'swap' => static fn () => $Cache->Driver->swap('app:live-inc', 5, 6, -1),
            'renew' => static fn () => $Cache->Driver->renew('app:live-inc', -1),
            'live-increment' => static fn () => $Cache->Driver->increment('app:live-inc', 1, -1),
         ];
         foreach ($directNegOps as $label => $Op) {
            $threw = false;
            try {
               $Op();
            }
            catch (InvalidArgumentException) {
               $threw = true;
            }
            $directNeg[$label] = $threw;
         }
         $Cache->Driver->store('app:huge-store', 1, PHP_INT_MAX);
         $Cache->Driver->create('app:huge-create', 1, PHP_INT_MAX);
         $Cache->Driver->swap('app:huge-create', 1, 2, PHP_INT_MAX);
         $Cache->Driver->renew('app:huge-store', PHP_INT_MAX);
         $Cache->Driver->increment('app:huge-inc', 1, PHP_INT_MAX);
         $directHuge = [
            $Cache->Driver->remain('app:huge-store'),
            $Cache->Driver->remain('app:huge-create'),
            $Cache->Driver->remain('app:huge-inc'),
         ];

         // Deterministic CAS retry (2 misses then win) and CAS exhaustion ('counter increment contended.')
         $casUpdates = 0;
         $CasRetryCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'clock' => $Clock,
            'runner' => static function (string $SQL, array $parameters = []) use (&$casUpdates, $pgEncodedInt): array {
               if (str_starts_with($SQL, 'SELECT ')) {
                  return ['rows' => [['payload' => $pgEncodedInt]], 'affected' => 1];
               }
               $casUpdates++;

               return ['rows' => [], 'affected' => $casUpdates >= 3 ? 1 : 0];
            },
         ]);
         $casRetriedVal = $CasRetryCache->increment('c', 5);

         $casExhausted = false;
         $casFailSelects = 0;
         $casStartNS = hrtime(true);
         $CasFailCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'clock' => $Clock,
            'runner' => static function (string $SQL, array $parameters = []) use ($pgEncodedInt, &$casFailSelects): array {
               if (str_starts_with($SQL, 'SELECT ')) {
                  $casFailSelects++;

                  return ['rows' => [['payload' => $pgEncodedInt]], 'affected' => 1];
               }

               return ['rows' => [], 'affected' => 0];
            },
         ]);
         try {
            $CasFailCache->increment('c', 1);
         }
         catch (RuntimeException $Exception) {
            $casExhausted = str_contains($Exception->getMessage(), 'counter increment contended.');
         }
         $casElapsedMs = (hrtime(true) - $casStartNS) / 1_000_000.0;

         // L3-T2 + L4-LOW2: Periodic sweep shares the caller's 50 ms backoff budget
         // (after 5 locked write attempts, a locked sweep cannot take all 6 fresh attempts)
         $sweepWriteAttempts = 0;
         $sweepPurgeAttempts = 0;
         $sweepNow = 1_700_000_000;
         $SweepBudgetCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'clock' => static function () use (&$sweepNow): int {
               return $sweepNow;
            },
            'runner' => static function (string $SQL, array $parameters = []) use (&$sweepWriteAttempts, &$sweepPurgeAttempts): array {
               if (str_starts_with($SQL, 'DELETE ')) {
                  $sweepPurgeAttempts++;
                  throw new RuntimeException('database is locked', 5);
               }
               if ($sweepWriteAttempts > 0 && $sweepWriteAttempts < 6) {
                  $sweepWriteAttempts++;
                  throw new RuntimeException('database is locked', 5);
               }
               $sweepWriteAttempts++;

               return ['rows' => [], 'affected' => 1];
            },
         ]);
         // First store initializes `$swept = $sweepNow`; second store +400s later hits 5 locked attempts then succeeds & triggers sweep
         $SweepBudgetCache->store('seed', 'ok');
         $sweepNow += 400;
         $sweepWriteAttempts = 1;
         $SweepBudgetCache->store('contended', 'ok');

         yield assert(
            assertion: $c1 === 1 && $c2 === 5 && $c3 === 3 && $cZero === 3
               && $rateRemain === 20
               && $tcInc === 8 && $tcAfterInvalidate === false
               && $zeroCreated === 0 && $zeroRemain === 20
               && array_filter($nonIntRefused) === $nonIntRefused
               && $maxOverflowRefused === true
               && $minOverflowRefused === true
               && array_filter($directNeg) === $directNeg
               && $directHuge === [Cache::HORIZON, Cache::HORIZON, Cache::HORIZON]
               && $casRetriedVal === 15 && $casUpdates === 3
               && $casExhausted === true
               && $casFailSelects < 32
               && $casElapsedMs < 250.0
               && $sweepPurgeAttempts >= 1 && $sweepPurgeAttempts < 6,
            description: 'increment/decrement keep fixed-window expiry and tags, refuse non-int types/overflow, handle CAS retry & shared 50 ms backoff cap across sweep (<32 CAS & <6 purge attempts, PERF-L5/L3-L2/L3-T2), and enforce direct-driver TTL bounds'
         );

         // # 3d. Tags (incl. empty tag '', pipes, NUL, wildcards, case-sensitivity, substrings), prefix isolation, resolve(), delete(), purge(), zero SQLite RETURNING
         $Cache->clear();
         $OtherPrefix->clear();
         $BarePrefix->clear();

         $Cache->store('t1', 'a', 0, ['TagA', 'pipe|tag', "nul\0tag", '%_!wild', 'group']);
         $Cache->store('t2', 'b', 0, ['taga', 'group-long']);
         $OtherPrefix->store('t1', 'other', 0, ['TagA', 'group']);
         $BarePrefix->store('t1', 'bare', 0, ['TagA', 'group']);

         $Cache->invalidate('group');
         $afterGroup = [
            $Cache->check('t1'),
            $Cache->check('t2'),
            $OtherPrefix->fetch('t1'),
            $BarePrefix->fetch('t1'),
         ];

         $Cache->store('t1', 'a', 0, ['TagA', 'pipe|tag', "nul\0tag", '%_!wild']);
         $Cache->invalidate('taga');
         $afterLowerTag = [$Cache->check('t1'), $Cache->check('t2')];

         $Cache->invalidate("nul\0tag");
         $afterNulTag = $Cache->check('t1');

         $Cache->store('t3', 'c', 0, ['pipe|tag']);
         $Cache->invalidate('pipe');
         $pipePartialSurvived = $Cache->check('t3');
         $Cache->invalidate('pipe|tag');
         $pipeExactDropped = $Cache->check('t3') === false;

         // Empty tag '' matches only entries explicitly tagged with '' (never untagged or non-empty multi-tag entries)
         $Cache->store('empty-tag-only', '1', 0, ['']);
         $Cache->store('empty-tag-mixed', '2', 0, ['a', '']);
         $Cache->store('non-empty-multi', '3', 0, ['a', 'b']);
         $Cache->store('untagged', '4', 0, []);
         $Cache->invalidate('');
         $emptyTagResults = [
            $Cache->check('empty-tag-only'),
            $Cache->check('empty-tag-mixed'),
            $Cache->check('non-empty-multi'),
            $Cache->check('untagged'),
         ];

         // resolve() computes once on miss
         $calls = 0;
         $r1 = $Cache->resolve('computed', 30, static function () use (&$calls): string {
            $calls++;

            return 'calc';
         });
         $r2 = $Cache->resolve('computed', 30, static function () use (&$calls): string {
            $calls++;

            return 'calc2';
         });

         // delete() is idempotent
         $delPresent = $Cache->delete('computed');
         $delAbsent = $Cache->delete('never-existed');

         // purge() is prefix-scoped
         $Cache->store('exp-a1', 1, 5);
         $Cache->store('exp-a2', 2, 5);
         $Cache->store('keep-a', 3, 100);
         $OtherPrefix->store('exp-other', 1, 5);
         $Clock->advance(6);
         $purgedA = $Cache->purge();
         $purgedOther = $OtherPrefix->purge();
         $keepASurvivedPurge = $Cache->fetch('keep-a') === 3;

         // clear() is prefix-scoped (even empty prefix only clears empty prefix)
         $Cache->clear();
         $otherSurvivedClear = $OtherPrefix->fetch('t1') === 'other';
         $bareSurvivedClear = $BarePrefix->fetch('t1') === 'bare';
         $BarePrefix->clear();
         $otherSurvivedBareClear = $OtherPrefix->fetch('t1') === 'other';
         $bareCleared = $BarePrefix->fetch('t1') === null;

         // Zero RETURNING in every SQLite query executed above
         $sqliteHadReturning = false;
         foreach ($sqliteQueries as $SQL) {
            if (str_contains(strtoupper($SQL), 'RETURNING')) {
               $sqliteHadReturning = true;
               break;
            }
         }

         yield assert(
            assertion: $afterGroup === [false, true, 'other', 'bare']
               && $afterLowerTag === [true, false]
               && $afterNulTag === false
               && $pipePartialSurvived === true
               && $pipeExactDropped === true
               && $emptyTagResults === [false, false, true, true]
               && $r1 === 'calc' && $r2 === 'calc' && $calls === 1
               && $delPresent === true && $delAbsent === true
               && $purgedA === 2 && $purgedOther === 1
               && $keepASurvivedPurge === true
               && $otherSurvivedClear === true
               && $bareSurvivedClear === true
               && $otherSurvivedBareClear === true
               && $bareCleared === true
               && $sqliteHadReturning === false,
            description: 'Tags (including empty tag), prefix-scoped clear/invalidate/purge, resolve(), idempotent delete(), and zero SQLite RETURNING all hold'
         );

         // # 3e. R1-T3: Dedicated sweep() throttling (0 on first write, 0 at SWEEP-1, 1 at exact SWEEP, best-effort exception swallow)
         $SweepClock = new Clock(0); // Also verifies epoch 0 works with null|int $swept!
         $purgeCount = 0;
         $failPurge = false;
         $SweepCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'sw:',
            'clock' => $SweepClock,
            'runner' => static function (string $SQL, array $parameters = []) use (&$purgeCount, &$failPurge): array {
               if (str_starts_with($SQL, 'DELETE ') && str_contains($SQL, '"expires_at" <=')) {
                  $purgeCount++;
                  if ($failPurge) {
                     throw new RuntimeException('simulated purge failure');
                  }
               }

               return ['rows' => [], 'affected' => 1];
            },
         ]);
         $SweepCache->store('w1', 1, 60);
         $pAfterFirst = $purgeCount;
         $SweepClock->advance(Database::SWEEP - 1);
         $SweepCache->store('w2', 2, 60);
         $pBeforeThreshold = $purgeCount;
         $SweepClock->advance(1);
         $SweepCache->store('w3', 3, 60);
         $pAtThreshold = $purgeCount;
         $SweepClock->advance(1);
         $SweepCache->store('w4', 4, 60);
         $pRightAfter = $purgeCount;
         $SweepClock->advance(Database::SWEEP);
         $failPurge = true;
         $writeSurvivedPurgeError = $SweepCache->store('w5', 5, 60);
         $pAfterFailedPurge = $purgeCount;

         yield assert(
            assertion: $pAfterFirst === 0
               && $pBeforeThreshold === 0
               && $pAtThreshold === 1
               && $pRightAfter === 1
               && $writeSurvivedPurgeError === true
               && $pAfterFailedPurge === 2,
            description: 'Opportunistic sweep() runs 0 times on initial write and at SWEEP-1, triggers at exact SWEEP (even from epoch 0), and swallows purge errors'
         );

         // # 4. Security (H-CACHE-3 + R1-04): fail-closed allow-list across fetch/check/remain/renew/swap/evict/increment
         $autoloadSeen = [];
         $autoloader = static function (string $class) use (&$autoloadSeen): void {
            if (str_starts_with($class, 'App\\Planted_8_1')) {
               $autoloadSeen[] = $class;
            }
         };
         spl_autoload_register($autoloader, prepend: true);

         try {
            $Strict = new Cache([
               'driver' => 'database',
               'dialect' => 'sqlite',
               'prefix' => 'sec:',
               'clock' => $Clock,
               'runner' => $SQLiteRunner,
            ]);
            $Allowed = new Cache([
               'driver' => 'database',
               'dialect' => 'sqlite',
               'prefix' => 'sec:',
               'classes' => [CacheDbValue_8_1::class, CacheDbSuit_8_1::class],
               'clock' => $Clock,
               'runner' => $SQLiteRunner,
            ]);

            $SecretObj = new CacheDbValue_8_1('secret');
            $Allowed->store('obj', $SecretObj, 60);
            $Allowed->store('enum-loaded', CacheDbSuit_8_1::Spades, 60);

            // Plant an unloaded enum & corrupt rows straight into SQLite (using domain-separated hash!)
            $plantedUnloadedEnum = base64_encode('a:1:{s:1:"v";E:24:"App\Planted_8_1_Enum:One";}');
            $plantedNotEnvelope = base64_encode(serialize('bare-string'));
            $plantedBadBase64 = '!!!not-base64!!!';
            $insertRaw = static function (string $key, string $payload) use ($Handle, $Clock, $hashKey): void {
               $st = $Handle->prepare(
                  'INSERT OR REPLACE INTO bootgly_cache (key_hash, prefix, payload, tags, expires_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
               );
               $st->bindValue(1, $hashKey('sec:', "sec:{$key}"), SQLITE3_TEXT);
               $st->bindValue(2, 'sec:', SQLITE3_TEXT);
               $st->bindValue(3, $payload, SQLITE3_TEXT);
               $st->bindValue(4, '', SQLITE3_TEXT);
               $st->bindValue(5, $Clock->time + 60, SQLITE3_INTEGER);
               $st->bindValue(6, $Clock->time, SQLITE3_INTEGER);
               $st->execute()->finalize();
               $st->close();
            };
            $insertRaw('enum-unloaded', $plantedUnloadedEnum);
            $insertRaw('not-envelope', $plantedNotEnvelope);
            $insertRaw('bad-b64', $plantedBadBase64);

            CacheDbValue_8_1::$woken = 0;
            $strictObjOps = [
               $Strict->fetch('obj'),
               $Strict->check('obj'),
               $Strict->remain('obj'),
               $Strict->renew('obj', 120),
               $Strict->swap('obj', $SecretObj, 'hijack', 60),
               $Strict->evict('obj', $SecretObj),
            ];
            $wokenAfterStrict = CacheDbValue_8_1::$woken;

            $strictEnumLoaded = [
               $Strict->fetch('enum-loaded'),
               $Strict->check('enum-loaded'),
               $Strict->remain('enum-loaded'),
               $Strict->renew('enum-loaded', 120),
               $Strict->swap('enum-loaded', CacheDbSuit_8_1::Spades, 'hijack', 60),
               $Strict->evict('enum-loaded', CacheDbSuit_8_1::Spades),
            ];
            $strictEnumUnloaded = [
               $Strict->fetch('enum-unloaded'),
               $Strict->check('enum-unloaded'),
               $Strict->remain('enum-unloaded'),
               $Strict->renew('enum-unloaded', 120),
            ];
            $corruptReads = [
               $Strict->fetch('not-envelope'),
               $Strict->check('not-envelope'),
               $Strict->remain('not-envelope'),
               $Strict->renew('not-envelope', 120),
               $Strict->fetch('bad-b64'),
               $Strict->check('bad-b64'),
               $Strict->remain('bad-b64'),
               $Strict->renew('bad-b64', 120),
            ];

            $tamperedIncRefused = false;
            try {
               $Strict->increment('obj');
            }
            catch (RuntimeException) {
               $tamperedIncRefused = true;
            }

            // Declared classes and enums succeed across fetch/renew/swap/evict
            $allowedObj = $Allowed->fetch('obj');
            $allowedObjRenew = $Allowed->renew('obj', 120);
            $allowedEnum = $Allowed->fetch('enum-loaded');
            $allowedEnumRenew = $Allowed->renew('enum-loaded', 120);
            $allowedEnumSwap = $Allowed->swap('enum-loaded', CacheDbSuit_8_1::Spades, CacheDbSuit_8_1::Spades, 120);
            $allowedEnumEvict = $Allowed->evict('enum-loaded', CacheDbSuit_8_1::Spades);

            yield assert(
               assertion: $strictObjOps === [null, false, -2, false, false, false]
                  && $wokenAfterStrict === 0
                  && $strictEnumLoaded === [null, false, -2, false, false, false]
                  && $strictEnumUnloaded === [null, false, -2, false]
                  && $autoloadSeen === []
                  && $corruptReads === [null, false, -2, false, null, false, -2, false]
                  && $tamperedIncRefused === true
                  && $allowedObj instanceof CacheDbValue_8_1 && $allowedObj->label === 'secret'
                  && $allowedObjRenew === true
                  && $allowedEnum === CacheDbSuit_8_1::Spades
                  && $allowedEnumRenew === true
                  && $allowedEnumSwap === true
                  && $allowedEnumEvict === true,
               description: 'H-CACHE-3 & R1-04: undeclared classes/enums and corrupt rows fail closed across fetch/check/remain/renew/swap/evict without __wakeup() or autoloading; declared ones succeed'
            );
         }
         finally {
            spl_autoload_unregister($autoloader);
         }

         // # 5. R1-07 + R1-T4: Transient retry classification (code-only, PDO errorInfo, SQLite 773/262, message-only, non-English SQLSTATE, exhaustion=6, fatal=1, non-array return)
         $transientCases = [
            'mysql-1213-code-only' => static fn (): Throwable => new Exception('opaque', 1213),
            'sqlite-773-code-only' => static fn (): Throwable => new Exception('opaque', 773),
            'sqlite-262-code-only' => static fn (): Throwable => new Exception('opaque', 262),
            'pdo-1213-errorInfo' => static function (): Throwable {
               $E = new PDOException('opaque', 40001);
               $E->errorInfo = ['40001', 1213, 'opaque'];

               return $E;
            },
            'pdo-1205-errorInfo' => static function (): Throwable {
               $E = new PDOException('opaque', 0);
               $E->errorInfo = ['HY000', 1205, 'opaque'];

               return $E;
            },
            'msg-deadlock' => static fn (): Throwable => new Exception('deadlock detected', 0),
            'msg-non-english-sqlstate' => static fn (): Throwable => new RuntimeException('SQLSTATE[40P01]: impasse detectada', 0),
         ];
         $transientOk = [];
         foreach ($transientCases as $label => $BuildError) {
            $calls = 0;
            $C = new Cache([
               'driver' => 'database',
               'dialect' => 'sqlite',
               'runner' => static function (string $SQL, array $parameters = []) use (&$calls, $BuildError): array {
                  $calls++;
                  if ($calls < 2) {
                     throw $BuildError();
                  }

                  return ['rows' => [], 'affected' => 1];
               },
            ]);
            $transientOk[$label] = $C->delete('k') === true && $calls === 2;
         }

         // Persistent transient error exhausts RETRIES = 6 attempts exactly
         $exhaustCalls = 0;
         $ExhaustCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => static function (string $SQL, array $parameters = []) use (&$exhaustCalls): array {
               $exhaustCalls++;
               throw new Exception('SQLite3: database is locked', 5);
            },
         ]);
         $exhaustThrew = false;
         try {
            $ExhaustCache->delete('k');
         }
         catch (RuntimeException) {
            $exhaustThrew = true;
         }

         // Non-transient error fails immediately on attempt 1 (zero retries)
         $fatalCalls = 0;
         $FatalCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => static function (string $SQL, array $parameters = []) use (&$fatalCalls): array {
               $fatalCalls++;
               throw new Exception('no such table: bootgly_cache', 1);
            },
         ]);
         $wrappedRuntime = false;
         try {
            $FatalCache->fetch('k');
         }
         catch (RuntimeException $Exception) {
            $wrappedRuntime = str_contains($Exception->getMessage(), 'no such table')
               && $Exception->getPrevious() instanceof Exception;
         }

         // Non-array return from runner is refused cleanly
         $BadReturnCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => static fn (string $SQL, array $parameters = []): string => 'not-an-array',
         ]);
         $badReturnRefused = false;
         try {
            $BadReturnCache->fetch('k');
         }
         catch (RuntimeException $Exception) {
            $badReturnRefused = str_contains($Exception->getMessage(), 'must return an array');
         }

         yield assert(
            assertion: array_filter($transientOk) === $transientOk
               && $exhaustThrew === true && $exhaustCalls === 6
               && $wrappedRuntime === true && $fatalCalls === 1
               && $badReturnRefused === true,
            description: 'Transient lock/deadlock/busy classification (codes, PDO errorInfo, SQLite 773/262, messages, non-English SQLSTATE), retry exhaustion (6), fatal fast-fail (1), and non-array return refusal all hold'
         );

         // # 6. Zero-arg per-process runner factory (lazy init, invalid return refusal, pcntl_fork isolation, R1-05 repeated failure dedup)
         $factoryCalls = 0;
         $failFactoryUntil = 0;
         $FactoryCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'prefix' => 'fork:',
            'clock' => $Clock,
            'runner' => static function () use ($sqlitePath, &$factoryCalls, &$failFactoryUntil): Closure {
               $factoryCalls++;
               if ($factoryCalls <= $failFactoryUntil) {
                  throw new RuntimeException("transient factory failure #{$factoryCalls}");
               }
               $ChildHandle = new SQLite3($sqlitePath);
               $ChildHandle->enableExceptions(true);
               $ChildHandle->busyTimeout(5_000);

               return static function (string $SQL, array $parameters = []) use ($ChildHandle): array {
                  $Statement = $ChildHandle->prepare($SQL);
                  foreach ($parameters as $index => $parameter) {
                     $Statement->bindValue($index + 1, $parameter, is_int($parameter) ? SQLITE3_INTEGER : SQLITE3_TEXT);
                  }
                  $Result = $Statement->execute();
                  $rows = [];
                  if ($Result->numColumns() > 0) {
                     while (($row = $Result->fetchArray(SQLITE3_ASSOC)) !== false) {
                        $rows[] = $row;
                     }
                  }
                  $Result->finalize();
                  $Statement->close();

                  return ['rows' => $rows, 'affected' => $ChildHandle->changes()];
               };
            },
         ]);
         $lazyBeforeUse = $factoryCalls === 0;
         $FactoryCache->store('parent-before', 'p1');
         $afterFirstUse = $factoryCalls === 1;
         $FactoryCache->fetch('parent-before');
         $reusedInSamePid = $factoryCalls === 1;

         $BadFactoryCache = new Cache([
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => static fn (): string => 'not-a-closure',
         ]);
         $badFactoryRefused = false;
         try {
            $BadFactoryCache->fetch('x');
         }
         catch (RuntimeException $Exception) {
            $badFactoryRefused = str_contains($Exception->getMessage(), 'must return a Closure');
         }

         $forkVerified = true;
         if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('proc_open')) {
            $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
            $exportedSqlite = var_export($sqlitePath, true);
            $forkClockTs = $Clock->time;

            $forkCode = <<<PHP
require {$exportedBoot};
\$Clock = new Bootgly\\ACI\\Tests\\Doubles\\Fake\\Clock({$forkClockTs});
\$factoryCalls = 0;
\$failFactoryUntil = 0;
\$FactoryCache = new Bootgly\\ABI\\Resources\\Cache([
   'driver' => 'database',
   'dialect' => 'sqlite',
   'prefix' => 'fork-sub:',
   'clock' => \$Clock,
   'runner' => static function () use (&\$factoryCalls, &\$failFactoryUntil): Closure {
      \$factoryCalls++;
      if (\$factoryCalls <= \$failFactoryUntil) {
         throw new RuntimeException("transient factory failure #{\$factoryCalls}");
      }
      \$ChildHandle = new SQLite3({$exportedSqlite});
      \$ChildHandle->enableExceptions(true);
      \$ChildHandle->busyTimeout(5_000);

      return static function (string \$SQL, array \$parameters = []) use (\$ChildHandle): array {
         \$Statement = \$ChildHandle->prepare(\$SQL);
         foreach (\$parameters as \$index => \$parameter) {
            \$Statement->bindValue(\$index + 1, \$parameter, is_int(\$parameter) ? SQLITE3_INTEGER : SQLITE3_TEXT);
         }
         \$Result = \$Statement->execute();
         \$rows = [];
         if (\$Result->numColumns() > 0) {
            while ((\$row = \$Result->fetchArray(SQLITE3_ASSOC)) !== false) {
               \$rows[] = \$row;
            }
         }
         \$Result->finalize();
         \$Statement->close();

         return ['rows' => \$rows, 'affected' => \$ChildHandle->changes()];
      };
   },
]);
\$FactoryCache->store('parent-before', 'p1');
\$InheritedProp = new ReflectionProperty(Bootgly\\ABI\\Resources\\Cache\\Drivers\\Database::class, 'Inherited');
\$beforeInherited = count((array) \$InheritedProp->getValue());

\$pid = pcntl_fork();
if (\$pid === 0) {
   \$failFactoryUntil = 6;
   \$failures = 0;
   for (\$i = 0; \$i < 5; \$i++) {
      try {
         \$FactoryCache->fetch('parent-before');
      }
      catch (RuntimeException) {
         \$failures++;
      }
   }
   \$afterFailuresInherited = count((array) \$InheritedProp->getValue());
   \$seen = \$FactoryCache->fetch('parent-before');
   \$wrote = \$FactoryCache->store('child-wrote', 'c1');
   \$afterRecoveryInherited = count((array) \$InheritedProp->getValue());
   \$ok = \$failures === 5
      && \$afterFailuresInherited === \$beforeInherited + 1
      && \$afterRecoveryInherited === \$beforeInherited + 1
      && \$seen === 'p1'
      && \$wrote === true
      && \$factoryCalls === 7;
   exit(\$ok ? 0 : 1);
}

if (\$pid > 0) {
   \$status = 0;
   pcntl_waitpid(\$pid, \$status);
   \$childExitedOk = pcntl_wifexited(\$status) && pcntl_wexitstatus(\$status) === 0;
   \$parentReadsChild = \$FactoryCache->fetch('child-wrote') === 'c1';
   \$parentWritesAfter = \$FactoryCache->store('parent-after', 'p2') && \$FactoryCache->fetch('parent-after') === 'p2';
   exit((\$childExitedOk && \$parentReadsChild && \$parentWritesAfter && \$factoryCalls === 1) ? 0 : 1);
}
exit(1);
PHP;
            $forkProc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $forkCode],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $forkPipes
            );
            $forkVerified = false;
            if (is_resource($forkProc)) {
               fclose($forkPipes[0]);
               stream_get_contents($forkPipes[1]);
               stream_get_contents($forkPipes[2]);
               fclose($forkPipes[1]);
               fclose($forkPipes[2]);
               $forkVerified = proc_close($forkProc) === 0;
            }
         }

         yield assert(
            assertion: $lazyBeforeUse === true
               && $afterFirstUse === true
               && $reusedInSamePid === true
               && $badFactoryRefused === true
               && $forkVerified === true,
            description: 'Zero-arg per-process runner factory initializes lazily per PID, refuses non-Closure returns, deduplicates inherited runners across repeated fork failures, and keeps parent intact'
         );

         // # M1 (D33): SensitiveParameter annotations & live failing SQLite stack-trace redaction
         $sensitiveMatrix = [
            [Database::class, 'store', 'value'],
            [Database::class, 'create', 'value'],
            [Database::class, 'swap', 'expected'],
            [Database::class, 'swap', 'value'],
            [Database::class, 'evict', 'expected'],
            [Database::class, 'replace', 'expectedPayload'],
            [Database::class, 'replace', 'newPayload'],
            [Database::class, 'remove', 'expectedPayload'],
            [Database::class, 'execute', 'parameters'],
            [Database::class, 'unpack', 'payload'],
            [Database::class, 'weigh', 'value'],
            [Database::class, 'encode', 'value'],
            [Cache::class, 'store', 'value'],
            [Cache::class, 'create', 'value'],
            [Cache::class, 'swap', 'expected'],
            [Cache::class, 'swap', 'value'],
            [Cache::class, 'evict', 'expected'],
            [Driver::class, 'decode', 'bytes'],
         ];
         $attrsOk = true;
         foreach ($sensitiveMatrix as [$cls, $method, $param]) {
            if ((new ReflectionParameter([$cls, $method], $param))->getAttributes(SensitiveParameter::class) === []) {
               $attrsOk = false;
               break;
            }
         }

         $oldIgnore = ini_get('zend.exception_ignore_args');
         $oldMaxLen = ini_get('zend.exception_string_param_max_len');
         ini_set('zend.exception_ignore_args', '0');
         ini_set('zend.exception_string_param_max_len', '1000000');
         $traceRedactedOk = false;
         $controlLeaked = false;
         $TraceHandle = null;
         try {
            $secret = 'SYNTH-CACHE-DB-SECRET-VALUE-987654321';
            $secretB64 = base64_encode(serialize(['v' => $secret]));
            $Dumper = new Dumper('plain');

            // Positive control: unmarked frame shows secret
            try {
               (static function (string $s): never {
                  throw new RuntimeException('unmarked-control');
               })($secret);
            }
            catch (RuntimeException $Control) {
               $controlLeaked = str_contains($Control->getTraceAsString(), $secret);
            }

            // Failing SQLite handle (table dropped -> prepare() fails on every write)
            [$TraceHandle, $TraceRunner] = $makeSQLite("{$dir}/trace.sqlite");
            $TraceHandle->exec('DROP TABLE "bootgly_cache"');
            $RedactedRunner = static function (string $SQL, #[SensitiveParameter] array $parameters = []) use ($TraceRunner): array {
               return $TraceRunner($SQL, $parameters);
            };
            $TraceCache = new Cache([
               'driver' => 'database',
               'dialect' => 'sqlite',
               'runner' => $RedactedRunner,
            ]);

            $traceRedactedOk = true;
            foreach ([
               static fn () => $TraceCache->store('k1', $secret),
               static fn () => $TraceCache->create('k2', $secret),
               static fn () => $TraceCache->swap('k3', $secret, $secret),
               static fn () => $TraceCache->evict('k4', $secret),
            ] as $op) {
               $Caught = null;
               try {
                  $op();
               }
               catch (Throwable $E) {
                  $Caught = $E;
               }
               if ($Caught === null) {
                  $traceRedactedOk = false;
                  break;
               }
               $asString = $Caught->getTraceAsString();
               $asPrint = print_r($Caught->getTrace(), true);
               $asDump = $Dumper->dump($Caught->getTrace());
               if (
                  str_contains($asString, $secret) || str_contains($asString, $secretB64)
                  || str_contains($asPrint, $secret) || str_contains($asPrint, $secretB64)
                  || str_contains($asDump, $secret) || str_contains($asDump, $secretB64)
               ) {
                  $traceRedactedOk = false;
                  break;
               }
            }
         }
         finally {
            $TraceHandle?->close();
            ini_set('zend.exception_ignore_args', (string) $oldIgnore);
            ini_set('zend.exception_string_param_max_len', (string) $oldMaxLen);
         }

         yield assert(
            assertion: $attrsOk === true
               && $controlLeaked === true
               && $traceRedactedOk === true,
            description: 'M1: Cache and Database cache driver annotate all secret-carrying parameters with #[SensitiveParameter] and keep raw values & base64 payloads out of failing SQLite stack traces'
         );
      }
      finally {
         $Handle?->close();
         remove_recursively($dir);
      }
   }
);
