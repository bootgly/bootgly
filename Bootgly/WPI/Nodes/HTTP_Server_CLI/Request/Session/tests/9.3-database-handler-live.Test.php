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


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function assert;
use function base64_encode;
use function bin2hex;
use function count;
use function end;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function hash;
use function is_array;
use function is_resource;
use function json_decode;
use function json_encode;
use function microtime;
use function proc_close;
use function proc_open;
use function random_bytes;
use function round;
use function serialize;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function stream_get_contents;
use function stream_set_timeout;
use ReflectionProperty;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events as SQLEvents;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;
use Bootgly\ADI\Databases\SQL\Transaction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database as DatabaseResource;


return new Test(
   description: 'Database Sessions live (SQLite, PostgreSQL, MySQL): generated migration, 2-process CAS/create races, expiry/revocation, write overwrite, destroy/purge SQL deletion, throttled touch, pool isolation, slow timeout, sealing, binary round-trip, H-SESS-4 and SESS-2',
   test: function () {
      $dir = Temporaries::reserve('sessions-db-live');
      $previousHandler = Handler::$instance;
      $previousLifetime = Session::$lifetime;
      $ResponseProp = new ReflectionProperty(HTTP_Server_CLI::class, 'Response');
      $previousResponse = $ResponseProp->isInitialized() ? $ResponseProp->getValue() : null;

      try {
         Session::$lifetime = 100;
         $ResponseProp->setValue(null, new Response());

         $targets = [
            [
               'driver' => 'sqlite',
               'database' => "{$dir}/sessions.sqlite",
               'timeout' => 5.0,
               'pool' => ['min' => 0, 'max' => 1],
            ],
         ];

         if (getenv('BOOTGLY_PGSQL_E2E') === '1') {
            $targets[] = [
               'driver' => 'pgsql',
               'host' => getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1',
               'port' => getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 5432,
               'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'bootgly',
               'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'postgres',
               'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
               'timeout' => 5.0,
               'pool' => ['min' => 0, 'max' => 1],
            ];
         }

         if (getenv('BOOTGLY_MYSQL_E2E') === '1') {
            $targets[] = [
               'driver' => 'mysql',
               'host' => getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1',
               'port' => getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 3306,
               'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'bootgly',
               'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'root',
               'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
               'timeout' => 5.0,
               'secure' => [
                  'mode' => getenv('DB_SSLMODE') !== false ? (string) getenv('DB_SSLMODE') : 'disable',
                  'key' => getenv('DB_SERVER_PUBLIC_KEY') !== false ? (string) getenv('DB_SERVER_PUBLIC_KEY') : '',
                  'verify' => false,
                  'peer' => false,
               ],
               'pool' => ['min' => 0, 'max' => 1],
            ];
         }

         foreach ($targets as $config) {
            $dialect = (string) $config['driver'];
            $tag = bin2hex(random_bytes(4));
            $migDir = "{$dir}/mig-{$dialect}-{$tag}";
            $lockFile = "{$dir}/mig-{$dialect}-{$tag}.lock";
            $historyTable = "_bootgly_migrations_sess_{$tag}";
            $appTable = "bootgly_sess_app_{$tag}";
            $q = $dialect === 'mysql' ? '`' : '"';
            $p1 = $dialect === 'pgsql' ? '$1' : '?';

            $AppDB = new SQL($config);
            if ($dialect === 'sqlite') {
               $AppDB->await($AppDB->query('PRAGMA journal_mode = WAL'));
            }
            $Runner = new MigrationRunner($AppDB, $migDir, $lockFile, $historyTable);
            $Runner->create("create_bootgly_sessions_{$tag}", 'sessions');

            $AppDB->await($AppDB->query("DROP TABLE IF EXISTS {$q}bootgly_sessions{$q}"));
            $AppDB->await($AppDB->query("DROP TABLE IF EXISTS {$q}{$appTable}{$q}"));

            $applied = [];
            $reverted = [];

            $countRow = static function (string $sessionId) use ($AppDB, $q, $p1): int {
               $row = $AppDB->await($AppDB->query(
                  "SELECT COUNT(*) AS n FROM {$q}bootgly_sessions{$q} WHERE {$q}id{$q} = {$p1}",
                  [hash('sha256', $sessionId)]
               ))->Result?->rows[0] ?? [];

               return (int) ($row['n'] ?? -1);
            };

            try {
               // # 1. Generated sessions migration applies cleanly
               $applied = $Runner->up();
               yield assert(
                  assertion: count($applied) === 1,
                  description: "{$dialect}: generated sessions migration applied via Runner::up()"
               );

               $Clock = new Clock(1_700_000_000);
               $handlerConfig = [
                  ...$config,
                  'timeout' => 3.0,
                  'touchInterval' => 60,
                  'clock' => $Clock,
               ];
               $Handler = new Database($handlerConfig);

               // # 2. Create over live vs expired, expired-row update refusal, wrong-rev revoke safety,
               //      write() overwrite, destroy() SQL delete, binary round-trip, and schema-qualified table
               $sid = bin2hex(random_bytes(16));
               $binaryPayload = serialize([
                  'nul' => "left\0right",
                  'invalid_utf8' => "\xFF\xFE\x80\x81",
                  'accent' => 'notificações',
               ]);

               $rev = null;
               $created = $Handler->commit($sid, $binaryPayload, $rev);
               $rev1 = (string) $rev;

               $dupRev = null;
               $createOverLive = $Handler->commit($sid, serialize(['hijack' => true]), $dupRev);

               $fetchedRev = null;
               $fetched = $Handler->fetch($sid, $fetchedRev);

               // T-06: wrong-revision revoke returns false and leaves row intact in SQL
               $wrongRevoke = $Handler->revoke($sid, bin2hex(random_bytes(32)));
               $intactAfterWrongRevoke = $countRow($sid) === 1 && $Handler->read($sid) === $binaryPayload;

               // Expire row, confirm expired update commit(), read(), touch(), revoke() all refuse
               $Clock->advance(100);
               $expiredRead = $Handler->read($sid);
               $expiredTouch = $Handler->touch($sid);
               $expiredRevoke = $Handler->revoke($sid, $rev1);
               $expiredUpdateRev = $rev1;
               $expiredUpdateCommit = $Handler->commit($sid, serialize(['expired-update' => true]), $expiredUpdateRev);

               // Expired row is replaced cleanly by create ($revision = null)
               $rebornRev = null;
               $createOverExpired = $Handler->commit($sid, serialize(['reborn' => 1]), $rebornRev);
               $rev2 = (string) $rebornRev;

               // Revoke row, confirm late touch() and commit() never revive it
               $revoked = $Handler->revoke($sid, $rev2);
               $touchAfterRevoke = $Handler->touch($sid);
               $lateRev = $rev2;
               $commitAfterRevoke = $Handler->commit($sid, serialize(['zombie' => 1]), $lateRev);

               // T-04: write() overwrites an existing live row AND destroy() actually deletes it from SQL
               $owSid = bin2hex(random_bytes(16));
               $owWrite1 = $Handler->write($owSid, serialize(['step' => 1]));
               $owWrite2 = $Handler->write($owSid, serialize(['step' => 2]));
               $owRead = $Handler->read($owSid);
               $owCountBeforeDestroy = $countRow($owSid);
               $owDestroyed = $Handler->destroy($owSid);
               $owCountAfterDestroy = $countRow($owSid);
               $owReadAfterDestroy = $Handler->read($owSid);

               // Schema-qualified table test
               $schema = match ($dialect) {
                  'pgsql' => 'public',
                  'mysql' => (string) $config['database'],
                  default => 'main',
               };
               $QualHandler = new Database([
                  ...$handlerConfig,
                  'table' => "{$schema}.bootgly_sessions",
               ]);
               $qualSid = bin2hex(random_bytes(16));
               $qualRev = null;
               $qualOk = $QualHandler->commit($qualSid, serialize(['q' => $dialect]), $qualRev)
                  && $QualHandler->read($qualSid) === serialize(['q' => $dialect])
                  && $QualHandler->destroy($qualSid) === true
                  && $countRow($qualSid) === 0;

               yield assert(
                  assertion: $created === true
                     && $createOverLive === false
                     && $fetched === $binaryPayload
                     && $fetchedRev === $rev1
                     && $wrongRevoke === false
                     && $intactAfterWrongRevoke === true
                     && $expiredRead === false
                     && $expiredTouch === false
                     && $expiredRevoke === false
                     && $expiredUpdateCommit === false
                     && $createOverExpired === true
                     && $revoked === true
                     && $touchAfterRevoke === false
                     && $commitAfterRevoke === false
                     && $Handler->read($sid) === false
                     && $owWrite1 === true
                     && $owWrite2 === true
                     && $owRead === serialize(['step' => 2])
                     && $owCountBeforeDestroy === 1
                     && $owDestroyed === true
                     && $owCountAfterDestroy === 0
                     && $owReadAfterDestroy === false
                     && $qualOk === true,
                  description: "{$dialect}: create over live/expired, expired-update refusal, wrong-rev revoke safety, write overwrite, destroy SQL delete, binary round-trip and schema-qualified table hold"
               );

               // # 3. Throttled touch() + unthrottled same-second MySQL touch() + purge() SQL deletion + non-throwing on failure
               $touchSid = bin2hex(random_bytes(16));
               $touchRev = null;
               $Handler->commit($touchSid, serialize(['t' => 1]), $touchRev);
               $tStart = $Clock->time;

               $Clock->advance(30);
               $throttled = $Handler->touch($touchSid);
               $Clock->advance(30);
               $moved = $Handler->touch($touchSid);
               $rowTouched = $AppDB->await($AppDB->query(
                  "SELECT {$q}revision{$q}, {$q}expires_at{$q}, {$q}updated_at{$q} FROM {$q}bootgly_sessions{$q} WHERE {$q}id{$q} = {$p1}",
                  [hash('sha256', $touchSid)]
               ))->Result?->rows[0] ?? [];

               // Unthrottled same-second touch (exercises MySQL 0-affected live confirmation!)
               $Unthrottled = new Database([
                  ...$handlerConfig,
                  'touchInterval' => 0,
               ]);
               $sameSecondTouch = $Unthrottled->touch($touchSid);

               // T-06: purge() deletes expired rows in SQL and keeps live rows
               $oldSid = bin2hex(random_bytes(16));
               $Handler->write($oldSid, serialize(['old' => true]));
               $Clock->advance(101);
               $keepSid = bin2hex(random_bytes(16));
               $Handler->write($keepSid, serialize(['keep' => true]));
               $oldBeforePurge = $countRow($oldSid);
               $purged = $Handler->purge(Session::$lifetime);
               $oldAfterPurge = $countRow($oldSid);
               $keepAfterPurge = $countRow($keepSid);

               // Unreachable DB: touch() and purge() never throw
               $Down = new Database([
                  'driver' => $dialect === 'sqlite' ? 'pgsql' : $dialect,
                  'host' => '127.0.0.1',
                  'port' => 1,
                  'database' => 'bootgly',
                  'username' => 'nobody',
                  'password' => '',
                  'timeout' => 0.3,
                  'secure' => ['mode' => 'disable'],
               ]);
               $downTouch = $Down->touch($keepSid);
               $downPurge = $Down->purge(100);

               yield assert(
                  assertion: $throttled === false
                     && $moved === true
                     && ($rowTouched['revision'] ?? '') === $touchRev
                     && (int) ($rowTouched['expires_at'] ?? 0) === $tStart + 60 + 100
                     && (int) ($rowTouched['updated_at'] ?? 0) === $tStart + 60
                     && $sameSecondTouch === true
                     && $oldBeforePurge === 1
                     && $purged === true
                     && $oldAfterPurge === 0
                     && $keepAfterPurge === 1
                     && $Handler->read($oldSid) === false
                     && $Handler->read($keepSid) === serialize(['keep' => true])
                     && $downTouch === false
                     && $downPurge === false,
                  description: "{$dialect}: throttled touch(), same-second unthrottled touch(), purge() SQL deletion and non-throwing outage handling hold"
               );

               // # 4. Sealing round-trip, tamper/replay rejection, H-SESS-4 and SESS-2 live
               $secret = bin2hex(random_bytes(32));
               $Sealed = new Database([
                  ...$handlerConfig,
                  'secret' => $secret,
               ]);
               $sealedSid = bin2hex(random_bytes(16));
               $sealedPayload = serialize(['secret' => 'LIVE-SECRET']);
               $Sealed->write($sealedSid, $sealedPayload);
               $sealedOk = $Sealed->read($sealedSid) === $sealedPayload
                  && $Handler->read($sealedSid) === false;

               $rawSealed = (string) ($AppDB->await($AppDB->query(
                  "SELECT {$q}payload{$q} FROM {$q}bootgly_sessions{$q} WHERE {$q}id{$q} = {$p1}",
                  [hash('sha256', $sealedSid)]
               ))->Result?->rows[0]['payload'] ?? '');

               $replaySid = bin2hex(random_bytes(16));
               $p = $dialect === 'pgsql' ? '($1, $2, $3, $4, $5)' : '(?, ?, ?, ?, ?)';
               $AppDB->await($AppDB->query(
                  "INSERT INTO {$q}bootgly_sessions{$q} ({$q}id{$q}, {$q}revision{$q}, {$q}payload{$q}, {$q}expires_at{$q}, {$q}updated_at{$q}) VALUES {$p}",
                  [hash('sha256', $replaySid), bin2hex(random_bytes(32)), $rawSealed, $Clock->time + 300, $Clock->time]
               ));
               $replayBlocked = $Sealed->read($replaySid) === false;

               // H-SESS-4 live: crafted E: enum token in unsealed DB row never invokes autoloader
               $enumSid = bin2hex(random_bytes(16));
               $unloadedEnum = 'a:2:{s:2:"ok";i:1;s:1:"e";E:28:"SynthLiveHSess4\\Planted:Case";}';
               $AppDB->await($AppDB->query(
                  "INSERT INTO {$q}bootgly_sessions{$q} ({$q}id{$q}, {$q}revision{$q}, {$q}payload{$q}, {$q}expires_at{$q}, {$q}updated_at{$q}) VALUES {$p}",
                  [hash('sha256', $enumSid), bin2hex(random_bytes(32)), base64_encode($unloadedEnum), $Clock->time + 300, $Clock->time]
               ));
               $autoloaded = [];
               $Spy = static function (string $class) use (&$autoloaded): void {
                  if (str_contains($class, 'SynthLiveHSess4')) {
                     $autoloaded[] = $class;
                  }
               };
               spl_autoload_register($Spy, true, true);
               try {
                  Handler::$instance = $Handler;
                  $EnumSession = new Session($enumSid);
                  $enumBlocked = $EnumSession->loaded === false;
               }
               finally {
                  spl_autoload_unregister($Spy);
               }

               // SESS-2 live: numeric-string root keys round-trip without rotating ID
               $numSid = bin2hex(random_bytes(16));
               Handler::$instance = $Handler;
               $Num1 = new Session($numSid);
               $Num1->set('123', 2);
               $Num1->set('user_id', 42);
               $Num1->set('literal_enum', 'E:18:"Foo:Bar";');
               $Num1->save();

               $Req = new Request();
               $Req->Header->append('Cookie', Session::resolve() . "={$numSid}");
               $Num2 = $Req->Session;
               $sess2Ok = $Num2 instanceof Session
                  && $Num2->loaded === true
                  && $Num2->id === $numSid
                  && $Num2->get('123') === 2
                  && $Num2->get('user_id') === 42
                  && $Num2->get('literal_enum') === 'E:18:"Foo:Bar";';

               yield assert(
                  assertion: $sealedOk
                     && str_contains($rawSealed, 'LIVE-SECRET') === false
                     && $replayBlocked
                     && $enumBlocked
                     && $autoloaded === []
                     && $sess2Ok,
                  description: "{$dialect}: sealing, cross-ID replay block, H-SESS-4 (0 autoloads) and SESS-2 numeric root keys hold live"
               );

               // # 5. Pool isolation: Response\Resources\Database transact() holds pool.max=1 while Session loads & commits
               $createAppTable = match ($dialect) {
                  'pgsql' => "CREATE TABLE {$q}{$appTable}{$q} (id SERIAL PRIMARY KEY, tag TEXT)",
                  'mysql' => "CREATE TABLE {$q}{$appTable}{$q} (id INT AUTO_INCREMENT PRIMARY KEY, tag VARCHAR(64)) ENGINE=InnoDB",
                  default => "CREATE TABLE {$q}{$appTable}{$q} (id INTEGER PRIMARY KEY, tag TEXT)",
               };
               $AppDB->await($AppDB->query($createAppTable));

               $isoSid = bin2hex(random_bytes(16));
               $appBlocked = false;
               $RouteResponse = new Response();
               $Resource = new DatabaseResource($AppDB);
               $Resource->bind($RouteResponse)->schedule($RouteResponse->wait(...));
               $Resource->transact(static function (Transaction $Tx, DatabaseResource $DB) use (
                  $dialect,
                  $q,
                  $appTable,
                  $AppDB,
                  $Handler,
                  $isoSid,
                  &$appBlocked
               ): void {
                  if ($dialect === 'sqlite') {
                     // Under SQLite WAL, an open read transaction saturates pool.max=1 without taking the database-wide write lock
                     $DB->query("SELECT COUNT(*) AS n FROM {$q}{$appTable}{$q}");
                  }
                  else {
                     $DB->query(
                        "INSERT INTO {$q}{$appTable}{$q} ({$q}tag{$q}) VALUES (" . ($dialect === 'pgsql' ? '$1' : '?') . ')',
                        ['in-tx']
                     );
                  }

                  try {
                     $AppDB->await($AppDB->query("SELECT COUNT(*) AS n FROM {$q}{$appTable}{$q}"));
                  }
                  catch (RuntimeException $Exception) {
                     $appBlocked = str_contains($Exception->getMessage(), 'no capacity');
                  }

                  Handler::$instance = $Handler;
                  $Iso1 = new Session($isoSid);
                  $Iso1->set('during_tx', 'saved');
                  $Iso1->save();
               });

               $Iso2 = new Session($isoSid);

               yield assert(
                  assertion: $appBlocked === true
                     && $Iso2->loaded === true
                     && $Iso2->get('during_tx') === 'saved',
                  description: "{$dialect}: Session loads and commits cleanly inside Response\\Resources\\Database::transact() while the app SQL pool (max=1) is completely occupied"
               );

               // # 6. Fork safety + 2-process concurrent races in a clean master->worker pcntl_fork() process
               //      (isolated via proc_open so parent TLS sockets on $AppDB/$Handler are never inherited across fork)
               if (function_exists('pcntl_fork') && function_exists('stream_socket_pair')) {
                  $casSid = bin2hex(random_bytes(16));
                  $createSid = bin2hex(random_bytes(16));
                  $expRaceSid = bin2hex(random_bytes(16));
                  $expRaceRev = null;
                  $Handler->commit($expRaceSid, serialize(['v' => 'old']), $expRaceRev);
                  $Clock->advance(101);
                  $casRev = null;
                  $Handler->commit($casSid, serialize(['v' => 0]), $casRev);
                  $raceTs = $Clock->time;

                  $helperScript = "{$dir}/fork-race-{$dialect}-{$tag}.php";
                  $payloadJson = (string) json_encode([
                     'root' => BOOTGLY_ROOT_BASE,
                     'config' => $config,
                     'ts' => $raceTs,
                     'lifetime' => Session::$lifetime,
                     'casSid' => $casSid,
                     'casRev' => (string) $casRev,
                     'createSid' => $createSid,
                     'expRaceSid' => $expRaceSid,
                  ]);
                  $code = <<<'PHP'
<?php
$in = json_decode((string) file_get_contents($argv[1]), true);
require $in['root'] . '/autoboot.php';

use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Database;

Session::$lifetime = (int) $in['lifetime'];
$Clock = new Clock((int) $in['ts']);
$PreFork = new Database([
   ...$in['config'],
   'timeout' => 3.0,
   'touchInterval' => 60,
   'clock' => $Clock,
]);

// Assert lazy: zero connections opened in master before pcntl_fork()
$preForkLazy = (new ReflectionObject($PreFork))->getProperty('SQL')->getValue($PreFork) === null;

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
      @stream_set_timeout($pair[1], 15);
      $out = ['error' => ''];
      try {
         if (@fread($pair[1], 1) !== 'G') {
            throw new RuntimeException('Barrier failed.');
         }
         $rCas = (string) $in['casRev'];
         $out['cas'] = $PreFork->commit((string) $in['casSid'], serialize(['winner' => $w]), $rCas);
         $rCreate = null;
         $out['create'] = $PreFork->commit((string) $in['createSid'], serialize(['creator' => $w]), $rCreate);
         $rExp = null;
         $out['expired'] = $PreFork->commit((string) $in['expRaceSid'], serialize(['reclaimer' => $w]), $rExp);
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
   @stream_set_timeout($Ch, 15);
   $raw = (string) stream_get_contents($Ch);
   @fclose($Ch);
   pcntl_waitpid($pids[$w], $status);
   $results[$w] = is_array($dec = json_decode($raw, true)) ? $dec : ['error' => $raw];
}

// Master opens its own lazy connection after children exit and verifies winning rows
echo json_encode([
   'lazy' => $preForkLazy,
   'results' => $results,
   'casRead' => $PreFork->read((string) $in['casSid']),
   'createRead' => $PreFork->read((string) $in['createSid']),
   'expRead' => $PreFork->read((string) $in['expRaceSid']),
]);
PHP;
                  file_put_contents($helperScript, $code);
                  $payloadFile = "{$dir}/fork-race-{$dialect}-{$tag}.json";
                  file_put_contents($payloadFile, $payloadJson);

                  $Proc = proc_open(
                     [PHP_BINARY, $helperScript, $payloadFile],
                     [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  $rawOut = '';
                  $rawErr = '';
                  $exitCode = -1;
                  if (is_resource($Proc)) {
                     @fclose($pipes[0]);
                     @stream_set_timeout($pipes[1], 20);
                     @stream_set_timeout($pipes[2], 20);
                     $rawOut = (string) stream_get_contents($pipes[1]);
                     $rawErr = (string) stream_get_contents($pipes[2]);
                     @fclose($pipes[1]);
                     @fclose($pipes[2]);
                     $exitCode = proc_close($Proc);
                  }

                  $decoded = is_array($tmp = json_decode($rawOut, true)) ? $tmp : [];
                  $results = is_array($decoded['results'] ?? null) ? $decoded['results'] : [];
                  $casWins = (int) (($results[0]['cas'] ?? false) === true) + (int) (($results[1]['cas'] ?? false) === true);
                  $createWins = (int) (($results[0]['create'] ?? false) === true) + (int) (($results[1]['create'] ?? false) === true);
                  $expWins = (int) (($results[0]['expired'] ?? false) === true) + (int) (($results[1]['expired'] ?? false) === true);
                  $casWinner = ($results[0]['cas'] ?? false) === true ? 0 : 1;
                  $createWinner = ($results[0]['create'] ?? false) === true ? 0 : 1;
                  $expWinner = ($results[0]['expired'] ?? false) === true ? 0 : 1;

                  yield assert(
                     assertion: $exitCode === 0
                        && $rawErr === ''
                        && ($decoded['lazy'] ?? false) === true
                        && ($results[0]['error'] ?? 'x') === ''
                        && ($results[1]['error'] ?? 'x') === ''
                        && $casWins === 1
                        && ($decoded['casRead'] ?? false) === serialize(['winner' => $casWinner])
                        && $createWins === 1
                        && ($decoded['createRead'] ?? false) === serialize(['creator' => $createWinner])
                        && $expWins === 1
                        && ($decoded['expRead'] ?? false) === serialize(['reclaimer' => $expWinner]),
                     description: "{$dialect}: lazy pre-fork handler + two forked workers racing same-revision commit, absent create, and expired-row create each yield exact 1 winner (exit={$exitCode}, err={$rawErr}, out={$rawOut})"
                  );
               }

               // # 7. Slow DB timeout live (row-lock stall on PG/MySQL, write-lock stall on SQLite)
               $stallSid = bin2hex(random_bytes(16));
               $Handler->write($stallSid, serialize(['v' => 1]));
               $StallTx = $AppDB->begin();
               $AppDB->await($StallTx->Operation);
               try {
                  if ($dialect === 'sqlite') {
                     $StallTx->await($StallTx->query(
                        "INSERT INTO {$q}{$appTable}{$q} ({$q}tag{$q}) VALUES (?)",
                        ['write-lock']
                     ));
                  }
                  else {
                     // Hold an exclusive row lock on this session row inside AppDB's transaction
                     $StallTx->await($StallTx->query(
                        "SELECT {$q}id{$q} FROM {$q}bootgly_sessions{$q} WHERE {$q}id{$q} = {$p1} FOR UPDATE",
                        [hash('sha256', $stallSid)]
                     ));
                  }

                  $ShortTimeout = new Database([
                     ...$config,
                     'timeout' => 0.4,
                     'clock' => $Clock,
                  ]);
                  $t0 = microtime(true);
                  $timedOut = false;
                  try {
                     $ShortTimeout->write($stallSid, serialize(['v' => 2]));
                  }
                  catch (RuntimeException) {
                     $timedOut = true;
                  }
                  $elapsed = microtime(true) - $t0;
               }
               finally {
                  $AppDB->await($StallTx->rollback());
               }

               yield assert(
                  assertion: $timedOut === true && $elapsed >= 0.3 && $elapsed < 2.5,
                  description: "{$dialect}: lock-stalled write fails within the handler's short 0.4s timeout (elapsed=" . round($elapsed, 3) . 's)'
               );

               // # 7b. R2-T-01: Live F3 retry-clamp & shared-deadline proof on PostgreSQL and MySQL
               if ($dialect === 'pgsql' || $dialect === 'mysql') {
                  $clampSid = bin2hex(random_bytes(16));
                  $Handler->write($clampSid, serialize(['v' => 1]));

                  $ClampH = $dialect === 'pgsql'
                     ? new Database([...$config, 'timeout' => 0.7, 'parameters' => ['lock_timeout' => '500ms'], 'clock' => $Clock])
                     : new Database([...$config, 'timeout' => 2.3, 'clock' => $Clock]);

                  if ($dialect === 'mysql') {
                     // Warm the handler's single isolated pooled connection and lower its session lock wait
                     // timeout (avoids SET GLOBAL / SUPER privilege and keeps server-wide state untouched).
                     $ClampH->read($clampSid);
                     $ClampSQL = (new ReflectionProperty(Database::class, 'SQL'))->getValue($ClampH);
                     if ($ClampSQL instanceof SQL) {
                        $ClampSQL->await($ClampSQL->query('SET SESSION innodb_lock_wait_timeout = 1'));
                     }
                  }

                  $clampTimeouts = [];
                  $OnClampFail = static function (Emission $E) use (&$clampTimeouts): void {
                     $Op = $E->payload[0] ?? null;
                     if ($Op instanceof Operation) {
                        $clampTimeouts[] = $Op->timeout;
                     }
                  };
                  Emitter::$Instance->listen(SQLEvents::Failed, $OnClampFail);

                  $ClampTx = $AppDB->begin();
                  $AppDB->await($ClampTx->Operation);
                  $clampElapsed = 0.0;
                  $clampThrew = false;
                  $createSharedOk = true;
                  try {
                     $ClampTx->await($ClampTx->query(
                        "SELECT {$q}id{$q} FROM {$q}bootgly_sessions{$q} WHERE {$q}id{$q} = {$p1} FOR UPDATE",
                        [hash('sha256', $clampSid)]
                     ));

                     $t0 = microtime(true);
                     try {
                        $ClampH->write($clampSid, serialize(['v' => 2]));
                     }
                     catch (RuntimeException) {
                        $clampThrew = true;
                     }
                     $clampElapsed = microtime(true) - $t0;
                  }
                  finally {
                     Emitter::$Instance->forget(SQLEvents::Failed, $OnClampFail);
                     $AppDB->await($ClampTx->rollback());
                  }

                  // On MySQL, also verify DELETE + INSERT inside commit() create share one deadline
                  if ($dialect === 'mysql') {
                     $createTimeouts = [];
                     $OnCreateExec = static function (Emission $E) use (&$createTimeouts): void {
                        $Op = $E->payload[0] ?? null;
                        if ($Op instanceof Operation) {
                           $createTimeouts[] = $Op->timeout;
                        }
                     };
                     Emitter::$Instance->listen(SQLEvents::Executed, $OnCreateExec);
                     try {
                        $cRev = null;
                        $Handler->commit(bin2hex(random_bytes(16)), serialize(['c' => 1]), $cRev);
                     }
                     finally {
                        Emitter::$Instance->forget(SQLEvents::Executed, $OnCreateExec);
                     }
                     $createSharedOk = count($createTimeouts) === 2
                        && $createTimeouts[1] <= $createTimeouts[0]
                        && $createTimeouts[1] < $Handler->timeout;
                  }

                  $maxExpected = $dialect === 'pgsql' ? 0.85 : 2.65;
                  $targetTimeout = $dialect === 'pgsql' ? 0.7 : 2.3;
                  yield assert(
                     assertion: $clampThrew === true
                        && $clampElapsed < $maxExpected
                        && count($clampTimeouts) >= 2
                        && $clampTimeouts[1] < $clampTimeouts[0]
                        && end($clampTimeouts) < $targetTimeout
                        && $createSharedOk === true,
                     description: "{$dialect}: F3 retry clamp stays under {$maxExpected}s (elapsed=" . round($clampElapsed, 3) . 's, timeouts=' . json_encode($clampTimeouts) . ')'
                  );
               }
            }
            finally {
               $AppDB->await($AppDB->query("DROP TABLE IF EXISTS {$q}{$appTable}{$q}"));
               if ($applied !== []) {
                  $reverted = $Runner->down(count($applied));
               }
               $AppDB->await($AppDB->query("DROP TABLE IF EXISTS {$q}{$historyTable}{$q}"));
            }

            yield assert(
               assertion: count($reverted) === 1,
               description: "{$dialect}: generated sessions migration reverted cleanly via Runner::down(1)"
            );
         }
      }
      finally {
         Session::$lifetime = $previousLifetime;
         Handler::$instance = $previousHandler;
         if ($previousResponse instanceof Response) {
            $ResponseProp->setValue(null, $previousResponse);
         }
         remove_recursively($dir);
      }
   }
);
