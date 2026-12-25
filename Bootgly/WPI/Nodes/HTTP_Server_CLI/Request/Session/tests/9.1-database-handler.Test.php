<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Tests;


use const INF;
use const NAN;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function base64_encode;
use function bin2hex;
use function chmod;
use function count;
use function debug_zval_dump;
use function end;
use function escapeshellarg;
use function exec;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function getmypid;
use function hash;
use function implode;
use function ini_get;
use function ini_set;
use function is_array;
use function is_object;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function link;
use function lstat;
use function microtime;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_mkfifo;
use function print_r;
use function random_bytes;
use function serialize;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function symlink;
use function usleep;
use function var_dump;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SQLite3;
use Throwable;
use TypeError;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Resources\Cache as CacheResource;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Config as SQLConfig;
use Bootgly\ADI\Databases\SQL\Events as SQLEvents;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\API\Security\Encrypter;
use Bootgly\API\Security\Encrypter\Key;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Envelope;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Database;


return new Test(
   description: 'Session Database handler: config validation, Committing atomicity, throttling, sealing, pool isolation, timeout, fork safety and secret redaction',
   test: function () {
      $dir = Temporaries::reserve('session-db-handler');
      $sqlitePath = "{$dir}/sessions.sqlite";
      $migDir = "{$dir}/migrations";
      $lockFile = "{$dir}/migrations.lock";

      $previousLifetime = Session::$lifetime;
      $previousHandler = [Handler::$class, Handler::$config, Handler::$instance];
      $previousProject = Context::$project;
      $previousRoot = Context::$root;

      try {
         // # 1. Enum registration & Handler::init() wiring
         yield assert(
            assertion: Handlers::Database->value === Database::class,
            description: 'Handlers::Database enum case resolves to Session\\Handlers\\Database'
         );

         // # 2. Config validation: unknown keys, bad driver/table/timeout/touchInterval/clock/secret/SQL facade
         $refuse = static function (callable $Call): string {
            try {
               $Call();
            }
            catch (Throwable $Throwable) {
               return $Throwable::class . ': ' . $Throwable->getMessage();
            }

            return '';
         };

         $badUnknown = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'tabl' => 'x']));
         $badDriver = $refuse(static fn () => new Database(['driver' => 'oracle']));
         $badAlias = $refuse(static fn () => new Database(['driver' => 'postgres']));
         $badTableSpace = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'table' => 'bad table']));
         $badTableSql = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'table' => 'a; DROP TABLE x']));
         $badTableNewline = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'table' => "bootgly_sessions\n"]));
         $badTableDeep = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'table' => 'a.b.c']));
         $badTimeoutZero = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'timeout' => 0]));
         $badTimeoutInf = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'timeout' => INF]));
         $badTimeoutNan = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'timeout' => NAN]));
         $badTouchNeg = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'touchInterval' => -1]));
         $badTouchFloat = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'touchInterval' => 1.5]));
         $badClock = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'clock' => 'now']));
         $badConfig = $refuse(static fn () => new Database(['config' => 'not-a-config']));
         $badFacade = $refuse(static function () use ($sqlitePath): void {
            $AppDB = new SQL(['driver' => 'sqlite', 'database' => $sqlitePath]);
            // @phpstan-ignore argument.type (deliberately asserting SQL facade is rejected)
            new Database($AppDB);
         });
         $badShortSecret = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'secret' => 'too-short']));
         $badBothSecrets = $refuse(static fn () => new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'secret' => str_repeat('k', 32),
            'secret_path' => "{$dir}/k.key",
         ]));
         $badEmptyPath = $refuse(static fn () => new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'secret_path' => '']));

         yield assert(
            assertion: str_contains($badUnknown, "Unknown session database option 'tabl'")
               && str_contains($badDriver, 'Unsupported session database driver')
               && str_contains($badAlias, 'Unsupported session database driver')
               && str_contains($badTableSpace, 'Invalid session database table identifier')
               && str_contains($badTableSql, 'Invalid session database table identifier')
               && str_contains($badTableNewline, 'Invalid session database table identifier')
               && str_contains($badTableDeep, 'Invalid session database table identifier')
               && str_contains($badTimeoutZero, 'positive finite number')
               && str_contains($badTimeoutInf, 'positive finite number')
               && str_contains($badTimeoutNan, 'positive finite number')
               && str_contains($badTouchNeg, 'non-negative integer')
               && str_contains($badTouchFloat, 'non-negative integer')
               && str_contains($badClock, 'Clock')
               && str_contains($badConfig, 'SQL\\Config')
               && str_contains($badFacade, TypeError::class)
               && str_contains($badShortSecret, 'at least 32 bytes')
               && str_contains($badBothSecrets, 'not both')
               && str_contains($badEmptyPath, 'must be non-empty'),
            description: 'Config validation rejects unknown keys, unsupported drivers, invalid tables/timeouts/intervals/clocks, SQL facades, and malformed secret options'
         );

         // # 3. Isolated SQLConfig (replicas stripped, pool 0..1, short timeout) & lazy handle (no connection in __construct)
         $AppConfig = new SQLConfig([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'username' => 'postgres',
            'password' => 'SYNTH-APP-DB-PASS-9.1',
            'timeout' => 30.0,
            'pool' => ['min' => 2, 'max' => 16],
            'replicas' => [['host' => '127.0.0.2', 'port' => 5432]],
         ]);
         $Isolated = new Database($AppConfig);
         $ReflectIso = new ReflectionObject($Isolated);
         /** @var SQLConfig $OwnedConfig */
         $OwnedConfig = $ReflectIso->getProperty('SQLConfig')->getValue($Isolated);
         $LazySQL = $ReflectIso->getProperty('SQL')->getValue($Isolated);

         // L1 & T-09: MySQL port: null defaults to 3306; Closure clock adapts cleanly
         $MysqlNullPort = new Database([
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => null,
            'database' => 'app',
            'username' => 'root',
            'clock' => static fn (): int => 1_700_000_777,
         ]);
         /** @var SQLConfig $MysqlNullPortConfig */
         $MysqlNullPortConfig = (new ReflectionObject($MysqlNullPort))->getProperty('SQLConfig')->getValue($MysqlNullPort);

         yield assert(
            assertion: $OwnedConfig->replicas === []
               && $OwnedConfig->pool === ['min' => 0, 'max' => 1]
               && $OwnedConfig->timeout === Database::DEFAULT_TIMEOUT
               && $Isolated->timeout === Database::DEFAULT_TIMEOUT
               && $Isolated->table === Database::DEFAULT_TABLE
               && $Isolated->touchInterval === Database::DEFAULT_TOUCH_INTERVAL
               && $LazySQL === null
               && $MysqlNullPortConfig->port === 3306
               && $MysqlNullPortConfig->replicas === []
               && $MysqlNullPort->Clock->time === 1_700_000_777,
            description: 'Database handler builds an isolated primary-only SQLConfig (replicas=[], pool=0..1, short timeout, MySQL port:null->3306, Closure clock) and delays opening its SQL handle until first use'
         );

         // # 4. Prepare schema using the exact generated `sessions` migration on SQLite
         $AppDB = new SQL([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'pool' => ['min' => 0, 'max' => 1],
            'timeout' => 2.0,
         ]);
         $AppDB->await($AppDB->query('PRAGMA journal_mode = WAL'));
         $Runner = new MigrationRunner($AppDB, $migDir, $lockFile);
         $Runner->create('create_sessions_table', 'sessions');
         $applied = $Runner->up();

         yield assert(
            assertion: count($applied) === 1,
            description: 'Generated sessions migration applies cleanly via MigrationRunner::up()'
         );

         // # 5. Full Committing lifecycle, SHA-256 key privacy, expiry replacement, revocation, and binary round-trip
         $Clock = new Clock(1_700_000_000);
         Session::$lifetime = 100;
         $Handler = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'touchInterval' => 60,
            'clock' => $Clock,
         ]);

         $sid = bin2hex(random_bytes(16));
         $expectedHash = hash('sha256', $sid);
         $binaryPayload = serialize([
            'nul' => "left\0right",
            'invalid_utf8' => "\xFF\xFE\x80\x81",
            'utf8' => 'ação 🚀',
         ]);

         // Create (revision = null)
         $rev = null;
         $created = $Handler->commit($sid, $binaryPayload, $rev);
         $rev1 = $rev;

         // Raw DB row check: SHA-256 hashed key only, never raw session ID
         $RowOp = $AppDB->await($AppDB->query('SELECT "id", "revision", "payload", "expires_at", "updated_at" FROM "bootgly_sessions"'));
         $rows = $RowOp->Result?->rows ?? [];

         // Fetch returns exact binary payload and matching revision
         $fetchedRev = null;
         $fetched = $Handler->fetch($sid, $fetchedRev);

         // Create over live row MUST return false and leave row untouched
         $createOverLiveRev = null;
         $createOverLive = $Handler->commit($sid, serialize(['overwritten' => true]), $createOverLiveRev);

         // Update with matching revision advances revision
         $updatedPayload = serialize(['step' => 2]);
         $updated = $Handler->commit($sid, $updatedPayload, $rev);
         $rev2 = $rev;

         // Stale revision commit & revoke MUST return false without touching live row
         $staleCommitRev = $rev1;
         $staleCommit = $Handler->commit($sid, serialize(['stale' => true]), $staleCommitRev);
         $staleRevoke = $Handler->revoke($sid, (string) $rev1);

         yield assert(
            assertion: $created === true
               && is_string($rev1) && strlen($rev1) === 64
               && count($rows) === 1
               && ($rows[0]['id'] ?? '') === $expectedHash
               && str_contains((string) ($rows[0]['id'] ?? ''), $sid) === false
               && ($rows[0]['revision'] ?? '') === $rev1
               && (int) ($rows[0]['expires_at'] ?? 0) === 1_700_000_100
               && (int) ($rows[0]['updated_at'] ?? 0) === 1_700_000_000
               && $fetched === $binaryPayload
               && $fetchedRev === $rev1
               && $createOverLive === false
               && $createOverLiveRev === null
               && $updated === true
               && is_string($rev2) && $rev2 !== $rev1
               && $staleCommit === false
               && $staleCommitRev === $rev1
               && $staleRevoke === false
               && $Handler->read($sid) === $updatedPayload,
            description: 'Committing create/fetch/CAS-update/stale-refusal, SHA-256 hashed id and binary/NUL/invalid-UTF-8 round-trip hold'
         );

         // # 6. Throttled touch(), unthrottled touch(), expiry replacement, revoked non-revival, purge()
         // At t=1_700_000_030 (< touchInterval=60): touch is throttled (returns false, expires_at unchanged)
         $Clock->advance(30);
         $touchThrottled = $Handler->touch($sid);
         $expAfterThrottled = (int) ($AppDB->await($AppDB->query(
            'SELECT "expires_at" FROM "bootgly_sessions" WHERE "id" = ?',
            [$expectedHash]
         ))->Result?->rows[0]['expires_at'] ?? 0);

         // At t=1_700_000_060 (== touchInterval=60): touch moves expires_at to t+100 without changing revision
         $Clock->advance(30);
         $touchMoved = $Handler->touch($sid);
         $rowAfterTouch = $AppDB->await($AppDB->query(
            'SELECT "revision", "expires_at", "updated_at" FROM "bootgly_sessions" WHERE "id" = ?',
            [$expectedHash]
         ))->Result?->rows[0] ?? [];

         // Survives past original expiry (t=110), then expires at t=160
         $Clock->advance(50); // t=110
         $aliveAfterOriginal = $Handler->read($sid) === $updatedPayload;
         $Clock->advance(50); // t=160 == expires_at (expired!)
         $expiredRead = $Handler->read($sid);
         $expiredTouch = $Handler->touch($sid);
         $expiredCommitRev = $rev2;
         $expiredCommit = $Handler->commit($sid, serialize(['revive' => true]), $expiredCommitRev);
         $expiredRevoke = $Handler->revoke($sid, (string) $rev2);

         // Create over expired row succeeds and replaces it!
         $replacedRev = null;
         $createdOverExpired = $Handler->commit($sid, serialize(['reborn' => true]), $replacedRev);
         $rebornRead = $Handler->read($sid);

         // Revoke removes live row; late touch() and stale commit() NEVER revive it
         $revoked = $Handler->revoke($sid, (string) $replacedRev);
         $lateTouch = $Handler->touch($sid);
         $lateCommitRev = $replacedRev;
         $lateCommit = $Handler->commit($sid, serialize(['zombie' => true]), $lateCommitRev);

         // purge() removes expired rows and preserves live rows
         $liveSid = bin2hex(random_bytes(16));
         $expSid = bin2hex(random_bytes(16));
         $Handler->write($expSid, serialize(['kind' => 'old']));
         $Clock->advance(100);
         $Handler->write($liveSid, serialize(['kind' => 'fresh']));
         $purged = $Handler->purge(Session::$lifetime);
         $remainingCount = (int) ($AppDB->await($AppDB->query(
            'SELECT COUNT(*) AS n FROM "bootgly_sessions"'
         ))->Result?->rows[0]['n'] ?? -1);

         // Unthrottled touch (touchInterval = 0)
         $Unthrottled = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'touchInterval' => 0,
            'clock' => $Clock,
         ]);
         $Clock->advance(1);
         $unthrottledTouched = $Unthrottled->touch($liveSid);

         // Session ID hygiene (L2: trailing newline rejected), revision shape guards (T-09),
         // write() overwrite & destroy() SQL delete (T-04), and lifetime floor
         $nlSid = "{$liveSid}\n";
         $CacheValidate = new ReflectionMethod(Cache::class, 'validate');
         $nlEnvelope = Envelope::validate($nlSid);
         $nlCache = $CacheValidate->invoke(null, $nlSid);
         $nlWrite = $Handler->write($nlSid, 'x');
         $badIdWrite = $Handler->write('../../etc/passwd', 'x');
         $badIdRead = $Handler->read('UPPERCASE');
         $badIdTouch = $Handler->touch('bad');
         $badIdRevoke = $Handler->revoke('bad', str_repeat('a', 64));
         $badIdDestroy = $Handler->destroy('bad');
         $absentDestroy = $Handler->destroy(bin2hex(random_bytes(16)));

         $badRevNotHex = 'not-64-hex';
         $badRevUpper = str_repeat('A', 64);
         $badRevNewline = str_repeat('a', 64) . "\n";
         $badRevCommit1 = $Handler->commit($liveSid, serialize(['x' => 1]), $badRevNotHex);
         $badRevCommit2 = $Handler->commit($liveSid, serialize(['x' => 1]), $badRevUpper);
         $badRevCommit3 = $Handler->commit($liveSid, serialize(['x' => 1]), $badRevNewline);
         $badRevRevoke = $Handler->revoke($liveSid, $badRevNewline);

         // R2-T-03: malformed revision fails BEFORE connecting to DB (lazy unreachable handler returns false, never throws),
         // and a row storing a non-hex revision is rejected on fetch()
         $LazyUnreachable = new Database([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'bootgly',
            'username' => 'postgres',
            'timeout' => 0.2,
         ]);
         $badRevNoConnectCommit = $LazyUnreachable->commit($liveSid, serialize(['x' => 1]), $badRevNotHex);
         $badRevNoConnectRevoke = $LazyUnreachable->revoke($liveSid, $badRevUpper);
         $badRevNoConnectLazy = (new ReflectionObject($LazyUnreachable))->getProperty('SQL')->getValue($LazyUnreachable) === null;

         $corruptRevSid = bin2hex(random_bytes(16));
         $AppDB->await($AppDB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $corruptRevSid), 'BAD-REV', base64_encode(serialize(['bad' => 1])), $Clock->time + 100, $Clock->time]
         ));
         $corruptRevOut = null;
         $corruptRevFetch = $Handler->fetch($corruptRevSid, $corruptRevOut);
         $Handler->destroy($corruptRevSid);

         // T-04: write() overwrites an existing live row, and destroy() deletes it in SQL
         $owSid = bin2hex(random_bytes(16));
         $owFirst = $Handler->write($owSid, serialize(['v' => 1]));
         $owSecond = $Handler->write($owSid, serialize(['v' => 2]));
         $owRead = $Handler->read($owSid);
         $owCountBefore = (int) ($AppDB->await($AppDB->query(
            'SELECT COUNT(*) AS n FROM "bootgly_sessions" WHERE "id" = ?',
            [hash('sha256', $owSid)]
         ))->Result?->rows[0]['n'] ?? -1);
         $owDestroyed = $Handler->destroy($owSid);
         $owCountAfter = (int) ($AppDB->await($AppDB->query(
            'SELECT COUNT(*) AS n FROM "bootgly_sessions" WHERE "id" = ?',
            [hash('sha256', $owSid)]
         ))->Result?->rows[0]['n'] ?? -1);
         $owReadAfter = $Handler->read($owSid);

         Session::$lifetime = 0;
         $floorWriteErr = $refuse(static fn () => $Handler->write($liveSid, 'x'));
         $floorCommitErr = $refuse(static function () use ($Handler, $liveSid): void {
            $r = null;
            $Handler->commit($liveSid, 'x', $r);
         });
         $floorTouch = $Handler->touch($liveSid);
         Session::$lifetime = 100;

         yield assert(
            assertion: $touchThrottled === false
               && $expAfterThrottled === 1_700_000_100
               && $touchMoved === true
               && ($rowAfterTouch['revision'] ?? '') === $rev2
               && (int) ($rowAfterTouch['expires_at'] ?? 0) === 1_700_000_160
               && (int) ($rowAfterTouch['updated_at'] ?? 0) === 1_700_000_060
               && $aliveAfterOriginal === true
               && $expiredRead === false
               && $expiredTouch === false
               && $expiredCommit === false
               && $expiredRevoke === false
               && $createdOverExpired === true
               && is_string($replacedRev)
               && $rebornRead === serialize(['reborn' => true])
               && $revoked === true
               && $lateTouch === false
               && $lateCommit === false
               && $Handler->read($sid) === false
               && $purged === true
               && $remainingCount === 1
               && $Handler->read($liveSid) === serialize(['kind' => 'fresh'])
               && $unthrottledTouched === true
               && $nlEnvelope === false
               && $nlCache === false
               && $nlWrite === false
               && $badIdWrite === false
               && $badIdRead === false
               && $badIdTouch === false
               && $badIdRevoke === false
               && $badIdDestroy === true
               && $absentDestroy === true
               && $badRevCommit1 === false
               && $badRevCommit2 === false
               && $badRevCommit3 === false
               && $badRevRevoke === false
               && $badRevNoConnectCommit === false
               && $badRevNoConnectRevoke === false
               && $badRevNoConnectLazy === true
               && $corruptRevFetch === false
               && $corruptRevOut === null
               && $owFirst === true
               && $owSecond === true
               && $owRead === serialize(['v' => 2])
               && $owCountBefore === 1
               && $owDestroyed === true
               && $owCountAfter === 0
               && $owReadAfter === false
               && str_contains($floorWriteErr, 'Session::$lifetime')
               && str_contains($floorCommitErr, 'Session::$lifetime')
               && $floorTouch === false,
            description: 'Throttled/unthrottled touch(), expiry replacement, revoked non-revival, purge(), write overwrite, destroy SQL delete, ID/revision hygiene and lifetime floor all hold'
         );

         // # 7. Optional AEAD sealing (secret + secret_path), tamper/replay/context/mode-mismatch rejection
         $secret = bin2hex(random_bytes(32));
         $keyDir = "{$dir}/keys";
         mkdir($keyDir, 0700, true);
         $keyPath = "{$keyDir}/db.key";
         $symlinkPath = "{$keyDir}/db.link";

         $Sealed = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'secret' => $secret,
            'clock' => $Clock,
         ]);
         $SealedFromFile = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'secret_path' => $keyPath,
            'clock' => $Clock,
         ]);
         symlink($keyPath, $symlinkPath);
         $symlinkRefused = $refuse(static fn () => new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'secret_path' => $symlinkPath,
         ]));
         $keyState = @lstat($keyPath);

         $sealedSid = bin2hex(random_bytes(16));
         $sealedPlain = serialize(['secret_token' => 'TOP-SECRET-VALUE-9.1']);
         $sealedWritten = $Sealed->write($sealedSid, $sealedPlain);
         $sealedRoundtrip = $Sealed->read($sealedSid) === $sealedPlain;
         $rawSealed = (string) ($AppDB->await($AppDB->query(
            'SELECT "payload" FROM "bootgly_sessions" WHERE "id" = ?',
            [hash('sha256', $sealedSid)]
         ))->Result?->rows[0]['payload'] ?? '');

         // File-backed key roundtrip
         $fileKeySid = bin2hex(random_bytes(16));
         $fileKeyOk = $SealedFromFile->write($fileKeySid, $sealedPlain)
            && $SealedFromFile->read($fileKeySid) === $sealedPlain;

         // Unsealed handler refuses sealed row; sealed handler refuses unsealed row
         $unsealedReadOfSealed = $Handler->read($sealedSid);
         $sealedReadOfUnsealed = $Sealed->read($liveSid);

         // Cross-session-ID replay (same ciphertext copied to another ID) fails AAD authentication
         $replaySid = bin2hex(random_bytes(16));
         $AppDB->await($AppDB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $replaySid), bin2hex(random_bytes(32)), $rawSealed, $Clock->time + 100, $Clock->time]
         ));
         $replayRead = $Sealed->read($replaySid);

         // Tampered ciphertext fails authentication
         $tamperedSid = bin2hex(random_bytes(16));
         $tampered = $rawSealed;
         $pos = (int) (strlen($tampered) / 2);
         $tampered[$pos] = $tampered[$pos] === 'A' ? 'B' : 'A';
         $AppDB->await($AppDB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $tamperedSid), bin2hex(random_bytes(32)), $tampered, $Clock->time + 100, $Clock->time]
         ));
         $tamperedRead = $Sealed->read($tamperedSid);

         // Cross-project replay (same secret + same table, different Context::bind()) fails AAD
         Context::bind('ProjectA_9_1');
         $SealedProjA = new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'secret' => $secret, 'clock' => $Clock]);
         $projSid = bin2hex(random_bytes(16));
         $SealedProjA->write($projSid, $sealedPlain);
         Context::bind('ProjectB_9_1');
         $SealedProjB = new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'secret' => $secret, 'clock' => $Clock]);
         $crossProjectRead = $SealedProjB->read($projSid);
         Context::bind($previousProject, $previousRoot);

         // L3 & T-08: Envelope::import() rejects 0644 mode (even with stale stat cache!) and hardlinked key files (nlink === 2)
         $badModeKey = "{$keyDir}/world-read.key";
         file_put_contents($badModeKey, base64_encode(random_bytes(32)));
         chmod($badModeKey, 0644);
         $mode0644Refused = $refuse(static fn () => Envelope::load($badModeKey, 'Session Database'));

         $staleKey = "{$keyDir}/stale-mode.key";
         Envelope::load($staleKey, 'Session Database'); // warms PHP stat cache
         exec('chmod 0644 ' . escapeshellarg($staleKey));
         $stale0644Refused = $refuse(static fn () => new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'secret_path' => $staleKey,
         ]));

         $hardlinkKey = "{$keyDir}/hardlink.key";
         $hardlinkCopy = "{$keyDir}/hardlink-copy.key";
         Envelope::load($hardlinkKey, 'Session Database');
         link($hardlinkKey, $hardlinkCopy);
         $hardlinkRefused = $refuse(static fn () => Envelope::load($hardlinkKey, 'Session Database'));

         // R2-SC-2: direct Envelope::import() on a 0600 FIFO fails immediately without blocking,
         // and oversized (>=128 B) 0600 files are rejected by the bounded read cap
         $fifoRefused = 'unsafe metadata';
         $fifoElapsed = 0.0;
         if (function_exists('posix_mkfifo')) {
            $fifoKey = "{$keyDir}/pipe.key";
            if (@posix_mkfifo($fifoKey, 0600)) {
               $tFifo = microtime(true);
               $fifoRefused = $refuse(static fn () => Envelope::import($fifoKey, 'Session Database'));
               $fifoElapsed = microtime(true) - $tFifo;
            }
         }
         $oversizedKey = "{$keyDir}/oversized.key";
         file_put_contents($oversizedKey, base64_encode(random_bytes(32)) . str_repeat(' ', 100));
         chmod($oversizedKey, 0600);
         $oversizedRefused = $refuse(static fn () => Envelope::import($oversizedKey, 'Session Database'));

         // R2-T-02: Cache and Database sharing the SAME secret_path still reject cross-handler ciphertext transplants!
         $cacheSamePathDir = "{$dir}/cache-same-path";
         mkdir($cacheSamePathDir, 0700, true);
         $CacheSamePath = new Cache([
            'driver' => 'file',
            'path' => $cacheSamePathDir,
            'secret_path' => $keyPath,
         ]);
         $xPathSid = bin2hex(random_bytes(16));
         $CacheSamePath->write($xPathSid, $sealedPlain);
         /** @var CacheResource $CacheSamePathRes */
         $CacheSamePathRes = (new ReflectionObject($CacheSamePath))->getProperty('Cache')->getValue($CacheSamePath);
         $rawSamePathRec = $CacheSamePathRes->fetch($xPathSid);
         $samePathCipher = is_array($rawSamePathRec) ? (string) ($rawSamePathRec['sealed'] ?? '') : '';
         $AppDB->await($AppDB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $xPathSid), bin2hex(random_bytes(32)), $samePathCipher, $Clock->time + 100, $Clock->time]
         ));
         $crossPathHandlerRead = $SealedFromFile->read($xPathSid);

         // SEC-2: Cross-handler (Cache -> Database) and cross-table (bootgly_sessions -> admin_sessions)
         // ciphertext transplants with the same secret and session ID are rejected by Envelope scope AAD!
         $cacheStoreDir = "{$dir}/cache-domain";
         mkdir($cacheStoreDir, 0700, true);
         $CacheSameSecret = new Cache([
            'driver' => 'file',
            'path' => $cacheStoreDir,
            'secret' => $secret,
         ]);
         $xHandlerSid = bin2hex(random_bytes(16));
         $CacheSameSecret->write($xHandlerSid, $sealedPlain);
         /** @var CacheResource $CacheRes */
         $CacheRes = (new ReflectionObject($CacheSameSecret))->getProperty('Cache')->getValue($CacheSameSecret);
         $rawCacheRec = $CacheRes->fetch($xHandlerSid);
         $cacheCipher = is_array($rawCacheRec) ? (string) ($rawCacheRec['sealed'] ?? '') : '';
         $AppDB->await($AppDB->query(
            'INSERT INTO "bootgly_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $xHandlerSid), bin2hex(random_bytes(32)), $cacheCipher, $Clock->time + 100, $Clock->time]
         ));
         $crossHandlerRead = $Sealed->read($xHandlerSid);

         $AppDB->await($AppDB->query(
            'CREATE TABLE "admin_sessions" ("id" CHAR(64) PRIMARY KEY, "revision" VARCHAR(64) NOT NULL, "payload" TEXT NOT NULL, "expires_at" BIGINT NOT NULL, "updated_at" BIGINT NOT NULL)'
         ));
         $AdminSealed = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'table' => 'admin_sessions',
            'secret' => $secret,
            'clock' => $Clock,
         ]);
         $xTableSid = bin2hex(random_bytes(16));
         $Sealed->write($xTableSid, $sealedPlain);
         $userTableCipher = (string) ($AppDB->await($AppDB->query(
            'SELECT "payload" FROM "bootgly_sessions" WHERE "id" = ?',
            [hash('sha256', $xTableSid)]
         ))->Result?->rows[0]['payload'] ?? '');
         $AppDB->await($AppDB->query(
            'INSERT INTO "admin_sessions" ("id", "revision", "payload", "expires_at", "updated_at") VALUES (?, ?, ?, ?, ?)',
            [hash('sha256', $xTableSid), bin2hex(random_bytes(32)), $userTableCipher, $Clock->time + 100, $Clock->time]
         ));
         $crossTableRead = $AdminSealed->read($xTableSid);

         // T-10 (M-ENV-03): Envelope::unpack() rejects wrong version, extra keys, bad revision shape
         $Env = new Envelope(Envelope::derive($secret));
         $packed = $Env->pack($sealedPlain, $sealedSid, str_repeat('a', 64));
         $badVersionRec = $packed;
         $badVersionRec['version'] = 2;
         $badExtraRec = $packed;
         $badExtraRec['extra'] = 1;
         $badRevRec = $packed;
         $badRevRec['revision'] = 'short';
         $unpackVersionRefused = $Env->unpack($badVersionRec, $sealedSid) === false;
         $unpackExtraRefused = $Env->unpack($badExtraRec, $sealedSid) === false;
         $unpackRevRefused = $Env->unpack($badRevRec, $sealedSid) === false;

         // Schema-qualified table (`main.bootgly_sessions`) works cleanly
         $Qualified = new Database([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'table' => 'main.bootgly_sessions',
            'clock' => $Clock,
         ]);
         $qualSid = bin2hex(random_bytes(16));
         $qualRev = null;
         $qualOk = $Qualified->commit($qualSid, serialize(['q' => 1]), $qualRev)
            && $Qualified->read($qualSid) === serialize(['q' => 1]);

         yield assert(
            assertion: $sealedWritten === true
               && $sealedRoundtrip === true
               && str_contains($rawSealed, 'TOP-SECRET-VALUE-9.1') === false
               && str_contains($rawSealed, 'v1..') === true
               && $fileKeyOk === true
               && is_array($keyState) && ((int) $keyState['mode'] & 0777) === 0600
               && str_contains($symlinkRefused, 'symbolic link')
               && str_contains($mode0644Refused, 'unsafe metadata')
               && str_contains($stale0644Refused, 'unsafe metadata')
               && str_contains($hardlinkRefused, 'unsafe metadata')
               && str_contains($fifoRefused, 'unsafe metadata')
               && $fifoElapsed < 0.5
               && str_contains($oversizedRefused, 'invalid')
               && $unsealedReadOfSealed === false
               && $sealedReadOfUnsealed === false
               && $replayRead === false
               && $tamperedRead === false
               && $crossProjectRead === false
               && $crossHandlerRead === false
               && $crossPathHandlerRead === false
               && $crossTableRead === false
               && $unpackVersionRefused === true
               && $unpackExtraRefused === true
               && $unpackRevRefused === true
               && $qualOk === true,
            description: 'Optional AEAD sealing (secret & secret_path) encrypts at rest, rejects 0644/stale-cache/hardlinks/tamper/replay/cross-project/cross-handler/cross-table/bad-version, and supports schema-qualified tables'
         );

         // # 8. Pool isolation: app SQL pool (max=1) parked inside open transaction while Session\Handlers\Database still loads and commits
         $AppDB->await($AppDB->query('CREATE TABLE "app_items" ("id" INTEGER PRIMARY KEY, "name" TEXT)'));
         $Tx = $AppDB->begin();
         $AppDB->await($Tx->Operation);
         try {
            // Under SQLite WAL, an open read transaction holds the sole pool slot without taking the database-wide write lock
            $Tx->await($Tx->query('SELECT COUNT(*) AS n FROM "app_items"'));

            // Prove app pool itself is saturated (no capacity!)
            $appSaturated = $refuse(static fn () => $AppDB->await($AppDB->query('SELECT COUNT(*) FROM "app_items"')));

            // Session handler uses its own isolated SQL handle cleanly!
            $isoSid = bin2hex(random_bytes(16));
            $isoRev = null;
            $isoCommit = $Handler->commit($isoSid, serialize(['isolated' => true]), $isoRev);
            $isoRead = $Handler->read($isoSid);
         }
         finally {
            $AppDB->await($Tx->rollback());
         }

         yield assert(
            assertion: str_contains($appSaturated, 'no capacity')
               && $isoCommit === true
               && $isoRead === serialize(['isolated' => true]),
            description: 'Session Database handler loads and commits cleanly even when the application SQL pool (max=1) is completely occupied by an open transaction'
         );

         // # 9. Slow/stalled DB timeout + non-throwing touch()/purge() when DB is stalled or down
         $Server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
         $slowBounded = false;
         $touchNoThrow = false;
         $purgeNoThrow = false;
         if (is_resource($Server)) {
            $addr = (string) stream_socket_get_name($Server, false);
            $colon = strrpos($addr, ':');
            $slowPort = $colon !== false ? (int) substr($addr, $colon + 1) : 0;

            try {
               $Slow = new Database([
                  'driver' => 'pgsql',
                  'host' => '127.0.0.1',
                  'port' => $slowPort,
                  'database' => 'bootgly',
                  'username' => 'postgres',
                  'password' => '',
                  'secure' => ['mode' => 'disable'],
                  'timeout' => 0.3,
               ]);
               $t0 = microtime(true);
               $slowErr = $refuse(static fn () => $Slow->read($liveSid));
               $elapsed = microtime(true) - $t0;
               $slowBounded = str_contains($slowErr, RuntimeException::class)
                  && $elapsed >= 0.2
                  && $elapsed < 2.0;

               $t1 = microtime(true);
               $touchResult = $Slow->touch($liveSid);
               $purgeResult = $Slow->purge(100);
               $elapsedTp = microtime(true) - $t1;
               $touchNoThrow = $touchResult === false;
               $purgeNoThrow = $purgeResult === false && $elapsedTp < 2.5;
            }
            finally {
               @fclose($Server);
            }
         }

         yield assert(
            assertion: $slowBounded && $touchNoThrow && $purgeNoThrow,
            description: 'Stalled database fails read() within the short handler timeout, and touch()/purge() never throw when DB stalls or is down'
         );

         // # 10. Fork safety & two-process concurrent commit race on SQLite
         if (function_exists('pcntl_fork') && function_exists('stream_socket_pair')) {
            // 10a. Handler instantiated BEFORE fork opens independent handles in children
            $PreFork = new Database([
               'driver' => 'sqlite',
               'database' => $sqlitePath,
               'clock' => $Clock,
            ]);
            $preForkNull = (new ReflectionObject($PreFork))->getProperty('SQL')->getValue($PreFork) === null;

            // Seed one session for two-process same-revision CAS race + one absent ID for create race
            $raceSid = bin2hex(random_bytes(16));
            $raceRev = null;
            $PreFork->commit($raceSid, serialize(['v' => 0]), $raceRev);
            // Note: PreFork now HAS an open handle in parent; children MUST detect PID change and reopen!
            $PreForkRef = new ReflectionObject($PreFork);
            $parentSqlObj = $PreForkRef->getProperty('SQL')->getValue($PreFork);
            $parentSqlId = is_object($parentSqlObj) ? spl_object_id($parentSqlObj) : 0;
            $parentOwnerPid = $PreForkRef->getProperty('ownerPID')->getValue($PreFork);
            $createRaceSid = bin2hex(random_bytes(16));

            $channels = [];
            $pids = [];
            for ($w = 0; $w < 2; $w++) {
               $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($pair === false) {
                  throw new RuntimeException('Could not open fork barrier.');
               }
               $pid = pcntl_fork();
               if ($pid === -1) {
                  throw new RuntimeException('Could not fork worker.');
               }
               if ($pid === 0) {
                  @fclose($pair[0]);
                  @stream_set_timeout($pair[1], 10);
                  $out = ['error' => ''];
                  try {
                     if (@fread($pair[1], 1) !== 'G') {
                        throw new RuntimeException('Barrier failed.');
                     }
                     $ownRev = $raceRev;
                     $out['cas'] = $PreFork->commit($raceSid, serialize(['winner' => $w]), $ownRev);
                     $out['cas_rev'] = $ownRev;
                     // T-03 (M-DB-04): prove PID-change rebuilt a brand-new SQL instance in the child
                     $childSqlObj = $PreForkRef->getProperty('SQL')->getValue($PreFork);
                     $out['rebuilt_sql'] = is_object($childSqlObj) && spl_object_id($childSqlObj) !== $parentSqlId;
                     $out['child_pid_match'] = $PreForkRef->getProperty('ownerPID')->getValue($PreFork) === getmypid();
                     $cRev = null;
                     $out['create'] = $PreFork->commit($createRaceSid, serialize(['creator' => $w]), $cRev);
                     $ownSid = bin2hex(random_bytes(16));
                     $out['own'] = $PreFork->write($ownSid, serialize(['w' => $w]))
                        && $PreFork->read($ownSid) === serialize(['w' => $w]);
                  }
                  catch (Throwable $Throwable) {
                     $out['error'] = $Throwable->getMessage();
                  }
                  @fwrite($pair[1], (string) json_encode($out));
                  @fclose($pair[1]);
                  exit(0);
               }
               @fclose($pair[1]);
               $channels[$w] = $pair[0];
               $pids[$w] = $pid;
            }

            foreach ($channels as $Ch) {
               @fwrite($Ch, 'G');
            }
            $results = [];
            foreach ($channels as $w => $Ch) {
               @stream_set_timeout($Ch, 10);
               $raw = (string) stream_get_contents($Ch);
               @fclose($Ch);
               pcntl_waitpid($pids[$w], $status);
               $results[$w] = is_array($dec = json_decode($raw, true)) ? $dec : ['error' => $raw];
            }

            $casWins = (int) (($results[0]['cas'] ?? false) === true) + (int) (($results[1]['cas'] ?? false) === true);
            $createWins = (int) (($results[0]['create'] ?? false) === true) + (int) (($results[1]['create'] ?? false) === true);
            $winnerIdx = ($results[0]['cas'] ?? false) === true ? 0 : 1;
            $creatorIdx = ($results[0]['create'] ?? false) === true ? 0 : 1;

            // T-07 + R2-SC-3 + R2-T-01: prove SQLite busyTimeout honors per-Operation timeout on real exclusive locks,
            // AND prove Database::execute() retries transient lock errors with monotonically shrinking $Op->timeout
            $RetryHandler = new Database([
               'driver' => 'sqlite',
               'database' => $sqlitePath,
               'timeout' => 1.5,
               'clock' => $Clock,
            ]);

            $lockPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $retrySucceeded = false;
            if ($lockPair !== false) {
               $lockPid = pcntl_fork();
               if ($lockPid === 0) {
                  @fclose($lockPair[0]);
                  $Locker = new SQLite3($sqlitePath);
                  $Locker->busyTimeout(2000);
                  $Locker->exec('BEGIN EXCLUSIVE');
                  $Locker->exec('INSERT INTO "app_items" ("name") VALUES (\'retry-lock\')');
                  @fwrite($lockPair[1], 'L');
                  usleep(120_000);
                  $Locker->exec('ROLLBACK');
                  $Locker->close();
                  @fclose($lockPair[1]);
                  exit(0);
               }
               @fclose($lockPair[1]);
               @stream_set_timeout($lockPair[0], 5);
               @fread($lockPair[0], 1);
               $retrySid = bin2hex(random_bytes(16));
               $retrySucceeded = $RetryHandler->write($retrySid, serialize(['retried' => true]))
                  && $RetryHandler->read($retrySid) === serialize(['retried' => true]);
               @fclose($lockPair[0]);
               pcntl_waitpid($lockPid, $st);
            }

            $ClampedHandler = new Database([
               'driver' => 'sqlite',
               'database' => $sqlitePath,
               'timeout' => 0.25,
               'clock' => $Clock,
            ]);

            $clampPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $clampBounded = false;
            if ($clampPair !== false) {
               $clampPid = pcntl_fork();
               if ($clampPid === 0) {
                  @fclose($clampPair[0]);
                  $Locker = new SQLite3($sqlitePath);
                  $Locker->busyTimeout(2000);
                  $Locker->exec('BEGIN EXCLUSIVE');
                  $Locker->exec('INSERT INTO "app_items" ("name") VALUES (\'clamp-lock\')');
                  @fwrite($clampPair[1], 'L');
                  usleep(600_000);
                  $Locker->exec('ROLLBACK');
                  $Locker->close();
                  @fclose($clampPair[1]);
                  exit(0);
               }
               @fclose($clampPair[1]);
               @stream_set_timeout($clampPair[0], 5);
               @fread($clampPair[0], 1);
               $tClamp = microtime(true);
               $clampErr = $refuse(static fn () => $ClampedHandler->write(bin2hex(random_bytes(16)), serialize(['x' => 1])));
               $clampElapsed = microtime(true) - $tClamp;
               $clampBounded = str_contains($clampErr, RuntimeException::class)
                  && $clampElapsed >= 0.20
                  && $clampElapsed < 0.55;
               @fclose($clampPair[0]);
               pcntl_waitpid($clampPid, $st);
            }

            // R2-T-01: deterministic multi-attempt retry loop with strictly shrinking $Op->timeout
            $retryTimeouts = [];
            $RecordTimeout = static function (Emission $E) use (&$retryTimeouts): void {
               $Op = $E->payload[0] ?? null;
               if ($Op instanceof Operation) {
                  $retryTimeouts[] = $Op->timeout;
               }
            };
            $AppDB->await($AppDB->query(
               'CREATE TRIGGER "trg_r2t01_busy" BEFORE INSERT ON "bootgly_sessions" BEGIN SELECT RAISE(ABORT, \'database is locked\'); END'
            ));
            Emitter::$Instance->listen(SQLEvents::Failed, $RecordTimeout);
            try {
               $refuse(static fn () => $RetryHandler->write(bin2hex(random_bytes(16)), serialize(['retry' => 1])));
            }
            finally {
               Emitter::$Instance->forget(SQLEvents::Failed, $RecordTimeout);
               $AppDB->await($AppDB->query('DROP TRIGGER IF EXISTS "trg_r2t01_busy"'));
            }
            $monotonicShrink = count($retryTimeouts) === 6
               && $retryTimeouts[1] < $retryTimeouts[0]
               && end($retryTimeouts) < $RetryHandler->timeout;

            // R3-1 / R3-3: SQLite per-operation busyTimeout updates for positive per-op timeouts
            // and restores the pool default when a subsequent operation passes timeout <= 0.0
            $BusyDB = new SQL(new SQLConfig(['driver' => 'sqlite', 'database' => ':memory:', 'timeout' => 1.5, 'pool' => ['min' => 0, 'max' => 1]]));
            $busy1 = (int) ($BusyDB->await($BusyDB->query('PRAGMA busy_timeout'))->Result?->rows[0]['timeout'] ?? -1);
            $OpShort = new Operation(null, 'PRAGMA busy_timeout', [], 0.15);
            $BusyDB->Pool->assign($OpShort);
            $busy2 = (int) ($BusyDB->await($OpShort)->Result?->rows[0]['timeout'] ?? -1);
            $OpDefault = new Operation(null, 'PRAGMA busy_timeout', [], 0.0);
            $BusyDB->Pool->assign($OpDefault);
            $busy3 = (int) ($BusyDB->await($OpDefault)->Result?->rows[0]['timeout'] ?? -1);

            $ZeroDB = new SQL(new SQLConfig(['driver' => 'sqlite', 'database' => ':memory:', 'timeout' => 0.0, 'pool' => ['min' => 0, 'max' => 1]]));
            $zero1 = (int) ($ZeroDB->await($ZeroDB->query('PRAGMA busy_timeout'))->Result?->rows[0]['timeout'] ?? -1);
            $OpZeroShort = new Operation(null, 'PRAGMA busy_timeout', [], 0.25);
            $ZeroDB->Pool->assign($OpZeroShort);
            $zero2 = (int) ($ZeroDB->await($OpZeroShort)->Result?->rows[0]['timeout'] ?? -1);
            $OpZeroReset = new Operation(null, 'PRAGMA busy_timeout', [], 0.0);
            $ZeroDB->Pool->assign($OpZeroReset);
            $zero3 = (int) ($ZeroDB->await($OpZeroReset)->Result?->rows[0]['timeout'] ?? -1);
            $sqliteBusyOk = $busy1 === 1500 && $busy2 === 150 && $busy3 === 1500
               && $zero1 === 0 && $zero2 === 250 && $zero3 === 0;

            yield assert(
               assertion: $preForkNull === true
                  && $parentOwnerPid === getmypid()
                  && ($results[0]['error'] ?? 'x') === ''
                  && ($results[1]['error'] ?? 'x') === ''
                  && ($results[0]['rebuilt_sql'] ?? false) === true
                  && ($results[1]['rebuilt_sql'] ?? false) === true
                  && ($results[0]['child_pid_match'] ?? false) === true
                  && ($results[1]['child_pid_match'] ?? false) === true
                  && ($results[0]['own'] ?? false) === true
                  && ($results[1]['own'] ?? false) === true
                  && $casWins === 1
                  && $PreFork->read($raceSid) === serialize(['winner' => $winnerIdx])
                  && $createWins === 1
                  && $PreFork->read($createRaceSid) === serialize(['creator' => $creatorIdx])
                  && $retrySucceeded === true
                  && $clampBounded === true
                  && $monotonicShrink === true
                  && $sqliteBusyOk === true,
               description: 'Fork safety (distinct PID-rebuilt SQL instance), two-process concurrent CAS & create races, and transient-lock retry + monotonic deadline clamping + SQLite busy_timeout all hold on SQLite'
            );
         }

         // # 11. Secrets redaction in dumps, exception traces (sealed & unsealed), and SQL\Events (F1, L4, T-01)
         $synthPass = 'SYNTH-DB-SESS-PASS-9.1';
         $synthSecret = 'SYNTH-DB-SESS-SECRET-9.1-0123456789ABCDEF';
         $synthSid = bin2hex(random_bytes(20));
         $synthData = serialize(['csrf' => 'SYNTH-DB-SESS-PAYLOAD-9.1', 'jwt' => 'SYNTH-DB-SESS-JWT-9.1']);
         $b64SynthData = base64_encode($synthData);
         $hashedSynthSid = hash('sha256', $synthSid);

         $Redacted = new Database([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'bootgly',
            'username' => 'postgres',
            'password' => $synthPass,
            'secret' => $synthSecret,
            'timeout' => 0.2,
         ]);
         $UnsealedDown = new Database([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'bootgly',
            'username' => 'postgres',
            'password' => $synthPass,
            'timeout' => 0.2,
         ]);
         $Dumper = new Dumper('plain');
         $Dumper->depth = 32;
         $Dumper->strings = 1_000_000;
         $Dumper->items = 10_000;
         $dumpChannels = [
            'var_dump' => static function (object $Obj): string {
               ob_start();
               var_dump($Obj);
               return (string) ob_get_clean();
            },
            'print_r' => static fn (object $Obj): string => print_r($Obj, true),
            'debug_zval_dump' => static function (object $Obj): string {
               ob_start();
               debug_zval_dump($Obj);
               return (string) ob_get_clean();
            },
            'Dumper' => static fn (object $Obj): string => $Dumper->dump($Obj),
         ];
         $dumpLeaks = [];
         foreach ($dumpChannels as $ch => $Fn) {
            $out = $Fn($Redacted);
            if (str_contains($out, $synthPass) || str_contains($out, $synthSecret)) {
               $dumpLeaks[] = $ch;
            }
            if (str_contains($out, Secret::MASK) === false) {
               $dumpLeaks[] = "{$ch}:no-mask";
            }
         }

         // Reflection pin for #[SensitiveParameter] on Database, Envelope, Encrypter & Key (L4)
         $markedParams = [
            [Database::class, '__construct', 'config'],
            [Database::class, 'read', 'sessionId'],
            [Database::class, 'fetch', 'sessionId'],
            [Database::class, 'write', 'sessionId'],
            [Database::class, 'write', 'sessionData'],
            [Database::class, 'commit', 'sessionId'],
            [Database::class, 'commit', 'sessionData'],
            [Database::class, 'revoke', 'sessionId'],
            [Database::class, 'touch', 'sessionId'],
            [Database::class, 'destroy', 'sessionId'],
            [Database::class, 'execute', 'parameters'],
            [Database::class, 'encode', 'sessionData'],
            [Database::class, 'encode', 'sessionId'],
            [Database::class, 'decode', 'stored'],
            [Database::class, 'decode', 'sessionId'],
            [Envelope::class, '__construct', 'material'],
            [Envelope::class, 'seal', 'sessionData'],
            [Envelope::class, 'seal', 'sessionId'],
            [Envelope::class, 'open', 'sealed'],
            [Envelope::class, 'open', 'sessionId'],
            [Envelope::class, 'pack', 'sessionData'],
            [Envelope::class, 'pack', 'sessionId'],
            [Envelope::class, 'unpack', 'record'],
            [Envelope::class, 'unpack', 'sessionId'],
            [Envelope::class, 'validate', 'sessionId'],
            [Envelope::class, 'derive', 'secret'],
            [Encrypter::class, 'encrypt', 'AAD'],
            [Encrypter::class, 'decrypt', 'AAD'],
            [Key::class, 'seal', 'AAD'],
            [Key::class, 'open', 'AAD'],
         ];
         $unmarked = [];
         foreach ($markedParams as [$cls, $method, $param]) {
            $P = new ReflectionParameter([$cls, $method], $param);
            if ($P->getAttributes(SensitiveParameter::class) === []) {
               $unmarked[] = "{$cls}::{$method}(\${$param})";
            }
         }

         // F1, T-01, R2-SC-1 & R2-T-05: SQL\Events (Executed, Slow, Failed) must detach live Connection/Pool/Protocol/Result
         // references, scrub parameters/rows, and emit exactly 1 Failed event for non-transient missing-table errors!
         $eventLeaks = [];
         $capturedEvents = 0;
         $missingTableFailed = 0;
         $prevSlow = Operation::$slow;
         Operation::$slow = 0.0000001;
         $InspectEvent = static function (Emission $E) use (&$eventLeaks, &$capturedEvents, &$missingTableFailed, $b64SynthData, $hashedSynthSid): void {
            $Op = $E->payload[0] ?? null;
            if ($Op instanceof Operation) {
               $capturedEvents++;
               if ($E->Event === SQLEvents::Failed && str_contains($Op->SQL, 'nonexistent_sessions_table_9_1')) {
                  $missingTableFailed++;
               }
               if (
                  $Op->parameters !== []
                  || $Op->rows !== []
                  || ($Op->Result !== null && $Op->Result->rows !== [])
                  || $Op->Connection !== null
                  || $Op->Pool !== null
                  || $Op->FallbackPool !== null
                  || $Op->Protocol !== null
               ) {
                  $eventLeaks[] = 'non-empty-or-attached-fields';
               }
               $blob = print_r($Op, true);
               if (str_contains($blob, $b64SynthData) || str_contains($blob, $hashedSynthSid)) {
                  $eventLeaks[] = 'leaked-payload';
               }
            }
         };
         Emitter::$Instance->listen(SQLEvents::Executed, $InspectEvent);
         Emitter::$Instance->listen(SQLEvents::Slow, $InspectEvent);
         Emitter::$Instance->listen(SQLEvents::Failed, $InspectEvent);
         try {
            $Handler->write($synthSid, $synthData);
            $evRev = null;
            $Handler->fetch($synthSid, $evRev);
            $Handler->commit($synthSid, $synthData, $evRev);
            $MissingTable = new Database([
               'driver' => 'sqlite',
               'database' => $sqlitePath,
               'table' => 'nonexistent_sessions_table_9_1',
               'clock' => $Clock,
            ]);
            try {
               $MissingTable->write($synthSid, $synthData);
            }
            catch (Throwable) {
            }
         }
         finally {
            Emitter::$Instance->forget(SQLEvents::Executed, $InspectEvent);
            Emitter::$Instance->forget(SQLEvents::Slow, $InspectEvent);
            Emitter::$Instance->forget(SQLEvents::Failed, $InspectEvent);
            Operation::$slow = $prevSlow;
         }

         // Real throwing stack trace check (sealed + unsealed + missing table) with zend.exception_ignore_args=0
         $prevIgnore = ini_get('zend.exception_ignore_args');
         $prevLen = ini_get('zend.exception_string_param_max_len');
         ini_set('zend.exception_ignore_args', '0');
         ini_set('zend.exception_string_param_max_len', '1000000');
         $traceLeaks = [];
         try {
            $triggers = [
               'short-secret' => static fn () => new Database(['driver' => 'pgsql', 'password' => $synthPass, 'secret' => 'SYNTH-SHORT-9.1']),
               'write-down' => static fn () => $Redacted->write($synthSid, $synthData),
               'unsealed-write-down' => static fn () => $UnsealedDown->write($synthSid, $synthData),
               'unsealed-commit-down' => static function () use ($UnsealedDown, $synthSid, $synthData): void {
                  $r = null;
                  $UnsealedDown->commit($synthSid, $synthData, $r);
               },
               'unsealed-missing-table' => static function () use ($sqlitePath, $Clock, $synthSid, $synthData): void {
                  $Bad = new Database(['driver' => 'sqlite', 'database' => $sqlitePath, 'table' => 'missing_tbl_9_1', 'clock' => $Clock]);
                  $Bad->write($synthSid, $synthData);
               },
               'commit-down' => static function () use ($Redacted, $synthSid, $synthData): void {
                  $r = null;
                  $Redacted->commit($synthSid, $synthData, $r);
               },
               'fetch-down' => static fn () => $Redacted->read($synthSid),
               'revoke-down' => static fn () => $Redacted->revoke($synthSid, str_repeat('a', 64)),
               'destroy-down' => static fn () => $Redacted->destroy($synthSid),
            ];
            foreach ($triggers as $label => $Fn) {
               try {
                  $Fn();
                  $traceLeaks[] = "{$label}:no-throw";
               }
               catch (Throwable $T) {
                  $traceText = $T->getTraceAsString()
                     . "\n" . print_r($T->getTrace(), true)
                     . "\n" . $Dumper->dump($T->getTrace());
                  foreach ([$synthPass, $synthSecret, 'SYNTH-SHORT-9.1', $synthSid, $synthData, $b64SynthData, $hashedSynthSid] as $needle) {
                     if (str_contains($traceText, $needle)) {
                        $traceLeaks[] = "{$label}:leaked";
                     }
                  }
               }
            }
         }
         finally {
            ini_set('zend.exception_ignore_args', (string) $prevIgnore);
            ini_set('zend.exception_string_param_max_len', (string) $prevLen);
         }

         yield assert(
            assertion: $dumpLeaks === []
               && $unmarked === []
               && $capturedEvents >= 4
               && $missingTableFailed === 1
               && $eventLeaks === []
               && $traceLeaks === [],
            description: 'Database handler, Envelope, Encrypter and SQL\\Events redact credentials/secrets/payloads and detach live refs in all dumps, events and traces ('
               . implode(', ', [...$dumpLeaks, ...$unmarked, ...$eventLeaks, ...$traceLeaks]) . ')'
         );

         // # 12. Generated migration reverts cleanly
         $reverted = $Runner->down(1);
         yield assert(
            assertion: count($reverted) === 1,
            description: 'Generated sessions migration reverts cleanly via MigrationRunner::down(1)'
         );
      }
      finally {
         Session::$lifetime = $previousLifetime;
         [Handler::$class, Handler::$config, Handler::$instance] = $previousHandler;
         Context::bind($previousProject, $previousRoot);
         remove_recursively($dir);
      }
   }
);
