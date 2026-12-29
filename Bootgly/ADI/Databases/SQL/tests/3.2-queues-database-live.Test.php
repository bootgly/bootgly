<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\QueuesLive;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const SIGKILL;
use function assert;
use function bin2hex;
use function count;
use function fclose;
use function fgets;
use function function_exists;
use function getenv;
use function is_resource;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function random_bytes;
use function trim;
use function var_export;
use RuntimeException;
use Throwable;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Queue;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner as MigrationRunner;


final class LiveDbRecordHandler implements Handler
{
   /** @var list<array<string,mixed>> */
   public static array $handled = [];
   public static null|Queue $ChainQueue = null;
   public static int $chainBase = 1_700_000_000;
   /** @var null|callable(Job):void */
   public static $OnHandle = null;


   public function handle (Job $Job): void
   {
      self::$handled[] = $Job->payload;

      if (self::$OnHandle !== null) {
         (self::$OnHandle)($Job);
      }

      if (($Job->payload['fail'] ?? false) === true) {
         throw new RuntimeException('live-db-handler-fail');
      }

      if (isset($Job->payload['next']) && self::$ChainQueue !== null) {
         $Child = new Job(self::class, ['step' => (string) $Job->payload['next']]);
         $Child->postpone(self::$chainBase + 120);
         self::$ChainQueue->enqueue($Child);
      }
   }
}


return new Test(
   description: 'Database: generated queues & sessions migrations up/down, DB queue lifecycle, renew + release/bury, binary payloads, killed-holder recovery, lost-lease worker continuity and Worker::drain() live on SQLite, PostgreSQL and MySQL',
   test: function () {
      $dir = Temporaries::reserve('queues-db-live');
      $Emitter = Emitter::$Instance;
      $failedEvents = [];
      $onFailed = static function (Emission $Emission) use (&$failedEvents): void {
         $failedEvents[] = $Emission->payload;
      };
      $Emitter->listen(Events::Failed, $onFailed);

      try {
         // ! Always run live SQLite; add PostgreSQL and MySQL when their E2E env flags are enabled
         $targets = [
            [
               'driver' => 'sqlite',
               'database' => "{$dir}/queues.sqlite",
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
            $Runner->create("create_bootgly_jobs_{$tag}", 'queues');
            $Runner->create("create_bootgly_sessions_{$tag}", 'sessions');

            // ! Ensure clean slate on shared PG/MySQL containers if leftover tables exist
            $dropJobs = $DB->query($dialect === 'mysql' ? 'DROP TABLE IF EXISTS `bootgly_jobs`' : 'DROP TABLE IF EXISTS "bootgly_jobs"');
            $DB->Pool->wait($dropJobs);
            $dropSessions = $DB->query($dialect === 'mysql' ? 'DROP TABLE IF EXISTS `bootgly_sessions`' : 'DROP TABLE IF EXISTS "bootgly_sessions"');
            $DB->Pool->wait($dropSessions);

            $applied = [];
            $reverted = [];

            try {
               $applied = $Runner->up();

               // # 1. Generated migrations applied cleanly
               yield assert(
                  assertion: count($applied) === 2,
                  description: "{$dialect}: both generated queues and sessions migrations applied cleanly via Runner::up()"
               );

               $Clock = new Clock(1_700_000_000);
               $prefix = "v160_{$tag}:";
               $QueuesA = new Queues([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => $prefix,
                  'visibility' => 30,
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $QueuesOther = new Queues([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "other_{$tag}:",
                  'visibility' => 30,
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);

               // # 2. Prefix isolation + list() + binary/NUL/invalid-UTF-8 payload round-trip
               $binaryPayload = [
                  'nul' => "left\0right",
                  'invalid_utf8' => "\xFF\xFE\x80\x81",
                  'nested' => ['ok' => true, 'n' => 42, 'nil' => null],
               ];
               $BinJob = new Job(LiveDbRecordHandler::class, $binaryPayload);
               $QueueEmails = $QueuesA->fetch('emails');
               $QueueBilling = $QueuesA->fetch('billing');
               $QueueOther = $QueuesOther->fetch('hidden');

               $QueueEmails->enqueue($BinJob);
               $QueueBilling->enqueue(new Job(LiveDbRecordHandler::class, ['b' => 1]));
               $QueueOther->enqueue(new Job(LiveDbRecordHandler::class, ['o' => 1]));

               $listedA = $QueuesA->list();
               $listedOther = $QueuesOther->list();

               $ClaimedBin = $QueueEmails->reserve();
               // Same-second double renew (exercises MySQL 0-affected confirmation read!)
               $renew1 = $ClaimedBin instanceof Job && $QueueEmails->renew($ClaimedBin);
               $renew2 = $ClaimedBin instanceof Job && $QueueEmails->renew($ClaimedBin);
               // Release works AFTER renew!
               $releasedAfterRenew = $ClaimedBin instanceof Job && $QueueEmails->release($ClaimedBin, 0);
               $ReclaimedAfterRelease = $QueueEmails->reserve();
               // Renew + bury works AFTER renew!
               $renew3 = $ReclaimedAfterRelease instanceof Job && $QueueEmails->renew($ReclaimedAfterRelease);
               $buriedAfterRenew = $ReclaimedAfterRelease instanceof Job && $QueueEmails->bury($ReclaimedAfterRelease);

               yield assert(
                  assertion: $listedA === ['billing', 'emails']
                     && $listedOther === ['hidden']
                     && $ClaimedBin instanceof Job
                     && $ClaimedBin->payload === $binaryPayload
                     && $renew1 === true
                     && $renew2 === true
                     && $releasedAfterRenew === true
                     && $ReclaimedAfterRelease instanceof Job
                     && $ReclaimedAfterRelease->attempts === 1
                     && $renew3 === true
                     && $buriedAfterRenew === true
                     && $QueueEmails->count() === 0,
                  description: "{$dialect}: prefix-scoped list(), binary/NUL/invalid-UTF-8 round-trip, same-second renew(), release() after renew() and bury() after renew() all hold"
               );

               $QueueBilling->clear();
               $QueueOther->clear();

               // # 2b. Case-sensitive, trailing-space, recover() and non-ASCII Latin-1 queue isolation (critical on MySQL 5.7/8.4 collations & charsets)
               $QueuesUpper = new Queues([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "App_{$tag}:",
                  'visibility' => 30,
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $QueuesLower = new Queues([
                  'driver' => 'database',
                  'dialect' => $dialect,
                  'prefix' => "app_{$tag}:",
                  'visibility' => 30,
                  'clock' => $Clock,
                  'runner' => $DB->pin(),
               ]);
               $UpperDefault = $QueuesUpper->fetch('default');
               $LowerDefault = $QueuesLower->fetch('default');
               $UpperDefault->enqueue(new Job(LiveDbRecordHandler::class, ['tenant' => 'App']));
               $LowerDefault->enqueue(new Job(LiveDbRecordHandler::class, ['tenant' => 'app']));

               $upperListed = $QueuesUpper->list();
               $lowerListed = $QueuesLower->list();
               $upperCount = $UpperDefault->count();
               $lowerCount = $LowerDefault->count();
               $LowerClaimed = $LowerDefault->reserve();
               $lowerClearOk = $LowerDefault->clear();
               $upperStillThere = $UpperDefault->count();
               $UpperClaimed = $UpperDefault->reserve();
               // Advance past visibility: app:'s recover() MUST NOT recover App:'s expired reserved job
               $Clock->advance(35);
               $lowerRecoveredUpper = $LowerDefault->recover();
               $upperCountAfterLowerRecover = $UpperDefault->count();
               $upperRecoveredOwn = $UpperDefault->recover();
               $upperCountAfterOwnRecover = $UpperDefault->count();
               $UpperDefault->clear();

               $TrimQueue = $QueuesUpper->fetch('billing');
               $SpacedQueue = $QueuesUpper->fetch('billing ');
               $TrimQueue->enqueue(new Job(LiveDbRecordHandler::class, ['q' => 'billing']));
               $spacedCount = $SpacedQueue->count();
               $SpacedClaim = $SpacedQueue->reserve();
               $SpacedQueue->clear();
               $trimRemaining = $TrimQueue->count();
               $TrimQueue->clear();

               // Non-ASCII Latin-1 queue name ('notificações' vs 'notificacoes' — critical on MySQL 5.7 default latin1 table)
               $AccentedQueue = $QueuesUpper->fetch('notificações');
               $PlainQueue = $QueuesUpper->fetch('notificacoes');
               $AccentedQueue->enqueue(new Job(LiveDbRecordHandler::class, ['q' => 'notificações']));
               $PlainQueue->enqueue(new Job(LiveDbRecordHandler::class, ['q' => 'notificacoes']));
               $accentedCount = $AccentedQueue->count();
               $plainCount = $PlainQueue->count();
               $accentedList = $QueuesUpper->list();
               $AccentedClaimed = $AccentedQueue->reserve();
               $AccentedQueue->clear();
               $plainAfterAccentedClear = $PlainQueue->count();
               $PlainQueue->clear();

               yield assert(
                  assertion: $upperListed === ['default']
                     && $lowerListed === ['default']
                     && $upperCount === 1
                     && $lowerCount === 1
                     && $LowerClaimed instanceof Job
                     && ($LowerClaimed->payload['tenant'] ?? null) === 'app'
                     && $lowerClearOk === true
                     && $upperStillThere === 1
                     && $UpperClaimed instanceof Job
                     && ($UpperClaimed->payload['tenant'] ?? null) === 'App'
                     && $lowerRecoveredUpper === 0
                     && $upperCountAfterLowerRecover === 0
                     && $upperRecoveredOwn === 1
                     && $upperCountAfterOwnRecover === 1
                     && $spacedCount === 0
                     && $SpacedClaim === null
                     && $trimRemaining === 1
                     && $accentedCount === 1
                     && $plainCount === 1
                     && $accentedList === ['notificacoes', 'notificações']
                     && $AccentedClaimed instanceof Job
                     && ($AccentedClaimed->payload['q'] ?? null) === 'notificações'
                     && $plainAfterAccentedClear === 1,
                  description: "{$dialect}: case-distinct prefixes (App: vs app: including recover()), trailing-space queues, and non-ASCII queues (notificações vs notificacoes) remain strictly isolated and functional"
               );

               // # 3. Renewed job outlives lease; reclaimed job's old holder gets false, emits Failed, and worker keeps running
               $QueueWork = $QueuesA->fetch('work');
               $QueueWork->clear();
               $QueueWork->enqueue(new Job(LiveDbRecordHandler::class, ['item' => 'lease-test']));

               $Claim1 = $QueueWork->reserve();
               // Advance clock by 20s (< 30s visibility) and renew -> deadline moves to t+50
               $Clock->advance(20);
               $outliveRenew = $Claim1 instanceof Job && $QueueWork->renew($Claim1);
               // Advance another 15s (now t+35 > original t+30, < renewed t+50) -> recover() must NOT reclaim it
               $Clock->advance(15);
               $recoveredEarly = $QueueWork->recover();
               // Advance another 20s (now t+55 >= renewed t+50) -> recover() reclaims it
               $Clock->advance(20);
               $recoveredLate = $QueueWork->recover();

               // New holder claims it; old holder gets false on renew/complete/release/bury
               $Claim2 = $QueueWork->reserve();
               $oldRenew = $Claim1 instanceof Job ? $QueueWork->renew($Claim1) : true;
               $oldRelease = $Claim1 instanceof Job ? $QueueWork->release($Claim1) : true;
               $oldBury = $Claim1 instanceof Job ? $QueueWork->bury($Claim1) : true;
               $oldComplete = $Claim1 instanceof Job ? $QueueWork->complete($Claim1) : true;
               $newComplete = $Claim2 instanceof Job && $QueueWork->complete($Claim2);

               // Now verify through Worker: while handler runs, another worker steals the expired lease;
               // old worker gets false from complete(), emits Events::Failed, and keeps running for the next job
               LiveDbRecordHandler::$handled = [];
               $failedEvents = [];
               $QueueWork->enqueue(new Job(LiveDbRecordHandler::class, ['item' => 'slow-job']));
               $QueueWork->enqueue(new Job(LiveDbRecordHandler::class, ['item' => 'next-job']));

               $stolen = false;
               $reclaimFailedRenew = true;
               LiveDbRecordHandler::$OnHandle = static function (Job $Running) use ($Clock, $QueueWork, &$stolen, &$reclaimFailedRenew): void {
                  if (($Running->payload['item'] ?? '') === 'slow-job') {
                     // Simulate lease expiring and another worker recovering + reclaiming while handler runs
                     $Clock->advance(60);
                     $QueueWork->recover();
                     $Thief = $QueueWork->reserve();
                     if ($Thief instanceof Job) {
                        $stolen = true;
                        $QueueWork->complete($Thief);
                     }
                     $reclaimFailedRenew = $Running->renew();
                  }
               };

               $Worker = new Worker($QueueWork, $QueuesA->Config);
               $tick1 = $Worker->tick();
               LiveDbRecordHandler::$OnHandle = null;
               $tick2 = $Worker->tick();

               yield assert(
                  assertion: $outliveRenew === true
                     && $recoveredEarly === 0
                     && $recoveredLate === 1
                     && $Claim2 instanceof Job
                     && $oldRenew === false
                     && $oldRelease === false
                     && $oldBury === false
                     && $oldComplete === false
                     && $newComplete === true
                     && $stolen === true
                     && $reclaimFailedRenew === false
                     && $tick1 === true
                     && $tick2 === true
                     && count($failedEvents) === 1
                     && ($failedEvents[0][2] ?? null) === false
                     && LiveDbRecordHandler::$handled === [['item' => 'slow-job'], ['item' => 'next-job']],
                  description: "{$dialect}: renewed job outlives lease, reclaimed old holder gets false on all ops, emits Failed and worker keeps running"
               );

               // # 4. Killed holder subprocess: job returns to ready after lease expiry via recover()
               if (function_exists('proc_open') && function_exists('posix_kill')) {
                  $QueueKill = $QueuesA->fetch('kill');
                  $QueueKill->clear();
                  $QueueKill->enqueue(new Job(LiveDbRecordHandler::class, ['item' => 'survives-sigkill']));

                  $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
                  $exportedConfig = var_export($config, true);
                  $exportedPrefix = var_export($prefix, true);
                  $startTs = $Clock->time;

                  $childCode = <<<PHP
require {$exportedBoot};
\$DB = new Bootgly\\ADI\\Databases\\SQL({$exportedConfig});
\$Clock = new Bootgly\\ACI\\Tests\\Doubles\\Fake\\Clock({$startTs});
\$Queues = new Bootgly\\ACI\\Queues([
   'driver' => 'database',
   'dialect' => \$DB->SQLConfig->driver,
   'prefix' => {$exportedPrefix},
   'visibility' => 30,
   'clock' => \$Clock,
   'runner' => \$DB->pin(),
]);
\$Job = \$Queues->fetch('kill')->reserve();
if (\$Job === null) {
   fwrite(STDOUT, "NONE\\n");
   exit(1);
}
fwrite(STDOUT, "CLAIMED\\n");
fflush(STDOUT);
while (true) {
   usleep(100000);
}
PHP;
                  $proc = proc_open(
                     [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $childCode],
                     [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );

                  $childClaimed = false;
                  $emptyWhileHeld = false;
                  $recoveredAfterKill = 0;
                  $reclaimedItem = null;
                  if (is_resource($proc)) {
                     $childClaimed = trim((string) fgets($pipes[1])) === 'CLAIMED';
                     $emptyWhileHeld = $QueueKill->reserve() === null;

                     $status = proc_get_status($proc);
                     if ($status['running'] && $status['pid'] > 0) {
                        posix_kill($status['pid'], SIGKILL);
                     }
                     fclose($pipes[0]);
                     fclose($pipes[1]);
                     fclose($pipes[2]);
                     proc_close($proc);

                     $Clock->advance(31);
                     $recoveredAfterKill = $QueueKill->recover();
                     $Recovered = $QueueKill->reserve();
                     $reclaimedItem = $Recovered instanceof Job ? ($Recovered->payload['item'] ?? null) : null;
                     if ($Recovered instanceof Job) {
                        $QueueKill->complete($Recovered);
                     }
                  }

                  yield assert(
                     assertion: $childClaimed && $emptyWhileHeld && $recoveredAfterKill === 1 && $reclaimedItem === 'survives-sigkill',
                     description: "{$dialect}: SIGKILLed holder's job returns to ready after visibility expiry via recover()"
                  );
               }

               // # 5. Worker::drain() drains delayed chain with OnFailure directly on the Database driver
               $QueueDrain = $QueuesA->fetch('drain');
               $QueueDrain->clear();
               LiveDbRecordHandler::$handled = [];
               LiveDbRecordHandler::$ChainQueue = $QueueDrain;
               LiveDbRecordHandler::$chainBase = $Clock->time;

               $Root = new Job(LiveDbRecordHandler::class, ['step' => 'root', 'next' => 'child']);
               $Root->postpone($Clock->time + 60);
               $Failing = new Job(LiveDbRecordHandler::class, ['step' => 'fail-step', 'fail' => true]);
               $Failing->postpone($Clock->time + 90);
               $QueueDrain->enqueue($Failing);
               $QueueDrain->enqueue($Root);

               $drainFailures = [];
               $DrainWorker = new Worker($QueueDrain, $QueuesA->Config);
               $drainedCount = $DrainWorker->drain(
                  ignoreDelay: true,
                  OnFailure: static function (Job $Job, Throwable $Throwable) use (&$drainFailures): void {
                     $drainFailures[] = [$Job->payload['step'] ?? '', $Throwable->getMessage()];
                  }
               );
               LiveDbRecordHandler::$ChainQueue = null;

               yield assert(
                  assertion: $drainedCount === 3
                     && LiveDbRecordHandler::$handled === [
                        ['step' => 'root', 'next' => 'child'],
                        ['step' => 'fail-step', 'fail' => true],
                        ['step' => 'child'],
                     ]
                     && $drainFailures === [['fail-step', 'live-db-handler-fail']]
                     && $QueueDrain->count() === 0,
                  description: "{$dialect}: Worker::drain(ignoreDelay: true, OnFailure: ...) drains delayed chains on Database driver"
               );
            }
            finally {
               LiveDbRecordHandler::$OnHandle = null;
               LiveDbRecordHandler::$ChainQueue = null;
               // # 6. Revert both generated migrations via Runner::down()
               if ($applied !== []) {
                  $reverted = $Runner->down(count($applied));
               }
               $dropHistory = $DB->query(
                  $dialect === 'mysql' ? "DROP TABLE IF EXISTS `{$historyTable}`" : "DROP TABLE IF EXISTS \"{$historyTable}\""
               );
               $DB->Pool->wait($dropHistory);
            }

            yield assert(
               assertion: count($reverted) === 2,
               description: "{$dialect}: both generated queues and sessions migrations revert cleanly via Runner::down(2)"
            );
         }
      }
      finally {
         $Emitter->forget(Events::Failed, $onFailed);
         remove_recursively($dir);
      }
   }
);
