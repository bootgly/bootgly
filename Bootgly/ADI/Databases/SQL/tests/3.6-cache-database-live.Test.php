<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\CacheLive;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function array_unique;
use function assert;
use function bin2hex;
use function count;
use function fclose;
use function function_exists;
use function getenv;
use function is_array;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function random_bytes;
use function range;
use function sort;
use function str_contains;
use function stream_get_contents;
use function trim;
use function var_export;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Atomic;
use Bootgly\ABI\Resources\Cache\Drivers\Database;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;


return new Test(
   description: 'Database: generated cache migration up/down, full Cache+Atomic contract, MySQL binary prefix/tag/payload isolation, concurrent multi-process races and SQL::pin() fork-safety live on SQLite, PostgreSQL and MySQL',
   test: function () {
      $dir = Temporaries::reserve('cache-db-live');

      try {
         // ! Always run live SQLite; add PostgreSQL and MySQL when their E2E env flags are enabled
         $targets = [
            [
               'driver' => 'sqlite',
               'database' => "{$dir}/cache.sqlite",
               'timeout' => 5.0,
            ],
         ];

         if (getenv('BOOTGLY_PGSQL_E2E') === '1') {
            $host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
            $port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 5432;
            $targets[] = [
               'driver' => 'pgsql',
               'host' => $host,
               'port' => $port,
               'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'bootgly',
               'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'postgres',
               'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
               'timeout' => 5.0,
               'pool' => ['min' => 0, 'max' => 2],
            ];
         }

         if (getenv('BOOTGLY_MYSQL_E2E') === '1') {
            $host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
            $port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 3306;
            $targets[] = [
               'driver' => 'mysql',
               'host' => $host,
               'port' => $port,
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
               'pool' => ['min' => 0, 'max' => 2],
            ];
         }

         foreach ($targets as $config) {
            $dialect = (string) $config['driver'];
            $tag = bin2hex(random_bytes(4));
            $migDir = "{$dir}/mig-{$dialect}-{$tag}";
            $lockFile = "{$dir}/mig-{$dialect}-{$tag}.lock";
            $historyTable = "_bootgly_migrations_{$tag}";

            $DB = new SQL($config);
            $Runner = new MigrationRunner($DB, $migDir, $lockFile, $historyTable);
            $Runner->create("create_bootgly_cache_{$tag}", 'cache');

            // ! Clean slate if leftover table exists in a shared DB
            $Drop = $DB->query(
               $dialect === 'mysql'
                  ? 'DROP TABLE IF EXISTS `bootgly_cache`'
                  : 'DROP TABLE IF EXISTS "bootgly_cache"'
            );
            $DB->Pool->wait($Drop);

            $applied = [];
            $reverted = [];

            try {
               $applied = $Runner->up();

               // # 1. Generated cache migration applies cleanly
               yield assert(
                  assertion: count($applied) === 1,
                  description: "{$dialect}: generated cache migration applied cleanly via Runner::up()"
               );

               // ! Enable WAL on file SQLite so parallel worker processes contend cleanly
               if ($dialect === 'sqlite') {
                  $Wal = $DB->query('PRAGMA journal_mode = WAL');
                  $DB->Pool->wait($Wal);
               }

               $Clock = new Clock(1_700_000_000);
               $prefix = "v170_{$tag}:";
               $Cache = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => $prefix,
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);

               // # 2. Full Cache + Atomic contract (including same-second renew(), identical swap(), binary/NUL/invalid-UTF-8, false/null, CACHE-21)
               $binary = [
                  'nul' => "a\0b",
                  'invalid_utf8' => "\xFF\xFE\x80\x81",
                  'nested' => ['ok' => true, 'zero' => 0, 'empty' => '', 'false' => false, 'null' => null],
               ];
               $Cache->store('bin', $binary, 60);
               $Cache->store('f', false);
               $Cache->store('n', null);

               $create1 = $Cache->create('lock', 'owner-1', 30, ['locks']);
               $create2 = $Cache->create('lock', 'owner-2', 30, ['bad-tag']);
               $Cache->invalidate('bad-tag');
               $afterDupCreate = $Cache->fetch('lock');

               // Same-second identical swap & double renew (exercises MySQL 0-affected confirmation!)
               $renewAbsent = $Cache->renew('absent', 30);
               $swapAbsentSame = $Cache->swap('absent', 'x', 'x', 30);
               $swapWrongSame = $Cache->swap('lock', 'wrong', 'wrong', 30);
               $swapSame = $Cache->swap('lock', 'owner-1', 'owner-1', 30, ['locks']);
               $renew1 = $Cache->renew('lock', 30);
               $renew2 = $Cache->renew('lock', 30);
               $Clock->advance(10);
               $renewSlide = $Cache->renew('lock', 45);
               $remainAfterSlide = $Cache->remain('lock');

               $swapMiss = $Cache->swap('lock', 'wrong', 'owner-2', 30);
               $swapHit = $Cache->swap('lock', 'owner-1', 'owner-2', 30);
               $lockAfterSwap = $Cache->fetch('lock');
               $evictMiss = $Cache->evict('lock', 'owner-1');
               $evictHit = $Cache->evict('lock', 'owner-2');
               $swapAfterEvict = $Cache->swap('lock', 'owner-2', 'resurrect', 30);

               // R1-04: -0.0 === 0.0 strict PHP CAS parity on all 3 live engines
               $Cache->store('neg-zero', -0.0, 60);
               $swapNegZero = $Cache->swap('neg-zero', 0.0, 'zero-ok', 60);

               // Fixed-window increment/decrement + CACHE-21 refusal
               $inc1 = $Cache->increment('hits', 1, 20);
               $Clock->advance(5);
               $inc2 = $Cache->increment('hits', 4, 999);
               $dec1 = $Cache->decrement('hits', 2, 999);
               $incZero = $Cache->increment('hits', 0, 999);
               $hitsRemain = $Cache->remain('hits');

               $Cache->store('text-val', 'not-int');
               $nonIntRefused = false;
               try {
                  $Cache->increment('text-val');
               }
               catch (RuntimeException $Exception) {
                  $nonIntRefused = str_contains($Exception->getMessage(), 'not an integer counter');
               }

               // Expiry + expired renew/identical-swap refusal + expired create overwrite + purge (R1-T1)
               $Cache->store('short', 'soon-gone', 5);
               $Cache->store('short2', 'soon-gone-2', 5);
               $Clock->advance(6);
               $shortGone = $Cache->fetch('short') === null && $Cache->remain('short') === -2;
               $renewExpired = $Cache->renew('short', 30);
               $swapExpiredSame = $Cache->swap('short', 'soon-gone', 'soon-gone', 30);
               $createOverExpired = $Cache->create('short', 'reborn', 30);
               $shortReborn = $Cache->fetch('short');
               $purged = $Cache->purge();

               // Resolve + delete
               $resolved = $Cache->resolve('memo', 60, static fn (): string => 'computed');
               $deleted = $Cache->delete('memo');

               yield assert(
                  assertion: $Cache->Driver instanceof Database
                     && $Cache->Driver instanceof Atomic
                     && $Cache->fetch('bin') === $binary
                     && $Cache->fetch('f') === false && $Cache->check('f') === true && $Cache->remain('f') === -1
                     && $Cache->fetch('n') === null && $Cache->check('n') === true
                     && $create1 === true && $create2 === false && $afterDupCreate === 'owner-1'
                     && $renewAbsent === false && $swapAbsentSame === false && $swapWrongSame === false
                     && $swapSame === true && $renew1 === true && $renew2 === true
                     && $renewSlide === true && $remainAfterSlide === 45
                     && $swapMiss === false && $swapHit === true && $lockAfterSwap === 'owner-2'
                     && $evictMiss === false && $evictHit === true && $swapAfterEvict === false
                     && $swapNegZero === true && $Cache->fetch('neg-zero') === 'zero-ok'
                     && $inc1 === 1 && $inc2 === 5 && $dec1 === 3 && $incZero === 3 && $hitsRemain === 15
                     && $nonIntRefused === true
                     && $shortGone === true
                     && $renewExpired === false && $swapExpiredSame === false
                     && $createOverExpired === true && $shortReborn === 'reborn'
                     && $purged >= 1
                     && $resolved === 'computed' && $deleted === true && $Cache->check('memo') === false,
                  description: "{$dialect}: full Cache + Atomic contract (same-second renew, identical swap, absent/expired refusal, -0.0 === 0.0, binary/NUL/UTF-8, counters, CACHE-21, purge) passes"
               );

               // # 3. Binary exactness on prefix, tags, AND base64 payload (critical on MySQL _ci / PAD SPACE collations!)
               $Upper = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "App_{$tag}:",
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $Lower = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "app_{$tag}:",
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $Spaced = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "app_{$tag}: ",
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $Accented = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "notificações_{$tag}:",
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $Plain = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "notificacoes_{$tag}:",
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $Bare = new Cache([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => '',
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);

               // R1-01: cross-prefix poisoning resistance on all 3 live engines
               $Bare->store("App_{$tag}:k", 'poison-from-empty', 60);
               $upperIgnoredPoison = $Upper->fetch('k') === null;
               $Bare->clear();

               // Case-only base64 tag collision pair: base64('xxA')='eHhB' vs base64('xx[')='eHhb'
               $Upper->store('k', 'upper', 60, ['TagA', 'xxA']);
               $Lower->store('k', 'lower', 60, ['taga', 'xx[']);
               $Spaced->store('k', 'spaced', 60, ['taga']);
               $Accented->store('k', 'accented', 60, ['g']);
               $Plain->store('k', 'plain', 60, ['g']);

               // Case-only base64 payload collision pair:
               // base64(serialize(['v' => "\x00\x00!"])) = 'YToxOntzOjE6InYiO3M6MzoiAAAhIjt9'
               // base64(serialize(['v' => "\x01\xa0!"])) = 'YToxOntzOjE6InYiO3M6MzoiAaAhIjt9'
               $payloadA = "\x00\x00!";
               $payloadB = "\x01\xa0!";
               $Upper->store('b64case', $payloadA, 60);
               $falseSwapCaseB64 = $Upper->swap('b64case', $payloadB, 'hijacked', 60);
               $falseEvictCaseB64 = $Upper->evict('b64case', $payloadB);
               $exactSwapCaseB64 = $Upper->swap('b64case', $payloadA, 'legit', 60);

               // Tag base64 case-only pair inside the SAME prefix
               $Upper->store('t-upper-b64', 'keep', 60, ['xxA']);
               $Upper->store('t-lower-b64', 'drop', 60, ['xx[']);
               $Upper->invalidate('xx[');
               $b64TagUpperKept = $Upper->fetch('t-upper-b64') === 'keep';
               $b64TagLowerDropped = $Upper->fetch('t-lower-b64') === null;

               // Prefix isolation on invalidate/purge/clear
               $Lower->invalidate('taga');
               $upperSurvivedLowerInv = $Upper->fetch('k') === 'upper';
               $spacedSurvivedLowerInv = $Spaced->fetch('k') === 'spaced';
               $lowerDropped = $Lower->fetch('k') === null;

               $Upper->store('exp-u', 1, 5);
               $Lower->store('exp-l', 1, 5);
               $Clock->advance(6);
               $lowerPurged = $Lower->purge();
               $upperPurged = $Upper->purge();

               $Lower->store('stay', 'l');
               $Spaced->clear();
               $lowerSurvivedSpacedClear = $Lower->fetch('stay') === 'l';
               $Accented->clear();
               $plainSurvivedAccentedClear = $Plain->fetch('k') === 'plain';

               $Upper->clear();
               $Lower->clear();
               $Plain->clear();

               yield assert(
                  assertion: $upperIgnoredPoison === true
                     && $falseSwapCaseB64 === false
                     && $falseEvictCaseB64 === false
                     && $exactSwapCaseB64 === true
                     && $Upper->fetch('b64case') === null // cleared at end
                     && $b64TagUpperKept === true
                     && $b64TagLowerDropped === true
                     && $upperSurvivedLowerInv === true
                     && $spacedSurvivedLowerInv === true
                     && $lowerDropped === true
                     && $lowerPurged === 1
                     && $upperPurged === 1
                     && $lowerSurvivedSpacedClear === true
                     && $plainSurvivedAccentedClear === true,
                  description: "{$dialect}: case-distinct/trailing-space/non-ASCII prefixes, case-only base64 tags ('xxA' vs 'xx['), and case-only base64 payloads stay strictly isolated"
               );

               // # 4. Concurrent multi-process (proc_open) contention races: create(), increment(), swap(), evict()
               if (function_exists('proc_open')) {
                  $RaceCache = new Cache([
                     'driver' => 'database',
                     'dialect' => $dialect,
                     'prefix' => "race_{$tag}:",
                     'clock' => $Clock,
                     'runner' => $DB->pin(),
                  ]);
                  $RaceCache->store('cas-key', 'v0', 120);
                  $RaceCache->store('evict-key', 'doom', 120);

                  $workers = 6;
                  $stepsPerWorker = 5;
                  $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
                  $exportedConfig = var_export($config, true);
                  $exportedPrefix = var_export("race_{$tag}:", true);
                  $fixedTime = $Clock->time;

                  $procs = [];
                  $pipesMap = [];
                  for ($worker = 1; $worker <= $workers; $worker++) {
                     $childCode = <<<PHP
require {$exportedBoot};
\$DB = new Bootgly\\ADI\\Databases\\SQL({$exportedConfig});
\$Clock = new Bootgly\\ACI\\Tests\\Doubles\\Fake\\Clock({$fixedTime});
\$Cache = new Bootgly\\ABI\\Resources\\Cache([
   'driver' => 'database',
   'dialect' => \$DB->SQLConfig->driver,
   'prefix' => {$exportedPrefix},
   'clock' => \$Clock,
   'runner' => \$DB->pin(),
]);
\$created = \$Cache->create('exclusive', 'w{$worker}', 120);
\$swapped = \$Cache->swap('cas-key', 'v0', 'w{$worker}', 120);
\$evicted = \$Cache->evict('evict-key', 'doom');
\$counts = [];
for (\$i = 0; \$i < {$stepsPerWorker}; \$i++) {
   \$counts[] = \$Cache->increment('counter', 1, 120);
}
echo json_encode([
   'worker' => {$worker},
   'created' => \$created,
   'swapped' => \$swapped,
   'evicted' => \$evicted,
   'counts' => \$counts,
]);
PHP;
                     $proc = proc_open(
                        [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $childCode],
                        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes
                     );
                     if (is_resource($proc)) {
                        $procs[$worker] = $proc;
                        $pipesMap[$worker] = $pipes;
                     }
                  }

                  $createWinners = [];
                  $swapWinners = [];
                  $evictWinners = [];
                  $allCounts = [];
                  $workerErrors = [];

                  foreach ($procs as $worker => $proc) {
                     $stdout = trim((string) stream_get_contents($pipesMap[$worker][1]));
                     $stderr = trim((string) stream_get_contents($pipesMap[$worker][2]));
                     fclose($pipesMap[$worker][1]);
                     fclose($pipesMap[$worker][2]);
                     $exitCode = proc_close($proc);

                     $decoded = json_decode($stdout, true);
                     if ($exitCode !== 0 || is_array($decoded) === false) {
                        $workerErrors[] = "w{$worker}(exit={$exitCode}): {$stderr} {$stdout}";
                        continue;
                     }

                     if (($decoded['created'] ?? false) === true) {
                        $createWinners[] = "w{$worker}";
                     }
                     if (($decoded['swapped'] ?? false) === true) {
                        $swapWinners[] = "w{$worker}";
                     }
                     if (($decoded['evicted'] ?? false) === true) {
                        $evictWinners[] = "w{$worker}";
                     }
                     foreach ((array) ($decoded['counts'] ?? []) as $n) {
                        $allCounts[] = (int) $n;
                     }
                  }

                  sort($allCounts);
                  $expectedCounts = range(1, $workers * $stepsPerWorker);
                  $storedWinner = $RaceCache->fetch('exclusive');
                  $storedSwap = $RaceCache->fetch('cas-key');
                  $evictGone = $RaceCache->check('evict-key') === false;
                  $finalCounter = $RaceCache->fetch('counter');
                  $RaceCache->clear();

                  yield assert(
                     assertion: $workerErrors === []
                        && count($createWinners) === 1
                        && $storedWinner === $createWinners[0]
                        && count($swapWinners) === 1
                        && $storedSwap === $swapWinners[0]
                        && count($evictWinners) === 1
                        && $evictGone === true
                        && $allCounts === $expectedCounts
                        && count(array_unique($allCounts)) === $workers * $stepsPerWorker
                        && $finalCounter === $workers * $stepsPerWorker,
                     description: "{$dialect}: {$workers} concurrent processes linearize create/swap/evict (1 winner each) and {$workers}x{$stepsPerWorker} increments (exact sum, zero lost updates)"
                  );
               }

               // # 5. Live pcntl_fork() isolation over SQL::pin() on real SQLite / PostgreSQL / MySQL sockets (run in isolated PHP subprocess so parallel test-worker shutdown hooks never interfere with child exit())
               if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('proc_open')) {
                  $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
                  $exportedConfig = var_export($config, true);
                  $exportedForkPrefix = var_export("fork_{$tag}:", true);
                  $forkTs = $Clock->time;

                  $forkCode = <<<PHP
require {$exportedBoot};
\$DB = new Bootgly\\ADI\\Databases\\SQL({$exportedConfig});
\$Clock = new Bootgly\\ACI\\Tests\\Doubles\\Fake\\Clock({$forkTs});
\$ForkCache = new Bootgly\\ABI\\Resources\\Cache([
   'driver' => 'database',
   'dialect' => \$DB->SQLConfig->driver,
   'prefix' => {$exportedForkPrefix},
   'clock' => \$Clock,
   'runner' => \$DB->pin(),
]);
\$ForkCache->store('parent-before', 'p1', 120);

\$pid = pcntl_fork();
if (\$pid === 0) {
   \$saw = \$ForkCache->fetch('parent-before');
   \$wrote = \$ForkCache->store('child-wrote', 'c1', 120);
   \$inc = \$ForkCache->increment('fork-hits', 1, 120);
   exit((\$saw === 'p1' && \$wrote === true && \$inc === 1) ? 0 : 1);
}

\$forkOk = false;
if (\$pid > 0) {
   \$status = 0;
   pcntl_waitpid(\$pid, \$status);
   \$childOk = pcntl_wifexited(\$status) && pcntl_wexitstatus(\$status) === 0;
   \$parentSawChild = \$ForkCache->fetch('child-wrote') === 'c1';
   \$parentInc = \$ForkCache->increment('fork-hits', 1, 120);
   \$parentStillWrites = \$ForkCache->store('parent-after', 'p2', 120)
      && \$ForkCache->fetch('parent-after') === 'p2';
   \$forkOk = \$childOk && \$parentSawChild && \$parentInc === 2 && \$parentStillWrites;
}
\$ForkCache->clear();
exit(\$forkOk ? 0 : 1);
PHP;
                  $forkProc = proc_open(
                     [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $forkCode],
                     [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $forkPipes
                  );
                  $forkOk = false;
                  if (is_resource($forkProc)) {
                     fclose($forkPipes[0]);
                     stream_get_contents($forkPipes[1]);
                     stream_get_contents($forkPipes[2]);
                     fclose($forkPipes[1]);
                     fclose($forkPipes[2]);
                     $forkOk = proc_close($forkProc) === 0;
                  }

                  yield assert(
                     assertion: $forkOk === true,
                     description: "{$dialect}: SQL::pin() stays fork-safe across pcntl_fork() with live parent and child cache operations"
                  );
               }
            }
            finally {
               // # 6. Revert generated migration via Runner::down(1)
               if ($applied !== []) {
                  $reverted = $Runner->down(count($applied));
               }
               $DropHistory = $DB->query(
                  $dialect === 'mysql'
                     ? "DROP TABLE IF EXISTS `{$historyTable}`"
                     : "DROP TABLE IF EXISTS \"{$historyTable}\""
               );
               $DB->Pool->wait($DropHistory);
            }

            yield assert(
               assertion: count($reverted) === 1,
               description: "{$dialect}: generated cache migration reverts cleanly via Runner::down(1)"
            );
         }
      }
      finally {
         remove_recursively($dir);
      }
   }
);
