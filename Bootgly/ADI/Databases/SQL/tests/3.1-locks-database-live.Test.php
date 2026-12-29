<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\LocksLive;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const SIGKILL;
use function assert;
use function bin2hex;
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
use function usleep;
use function var_export;

use Bootgly\ACI\Locks;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Classifier;


return new Test(
   description: 'Database: SQL::pin() and ACI\\Locks Database driver live on PostgreSQL and MySQL (primary routing with replica, two sessions, same-process contention, crash release)',
   test: function () {
      // # 1. Classifier pins pg_backend_pid() to the primary even on raw queries
      yield assert(
         assertion: Classifier::check('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE pid = pg_backend_pid())') === false
            && Classifier::check('SELECT pg_try_advisory_lock($1) AS locked') === false
            && Classifier::check('SELECT GET_LOCK(?, 0) AS locked') === false
            && Classifier::check('SELECT COALESCE(IS_USED_LOCK(?) = CONNECTION_ID(), 0) AS held') === false,
         description: 'Classifier routes pg_backend_pid(), pg_try_advisory_lock(), GET_LOCK() and IS_USED_LOCK() to the primary'
      );

      // # 2. Live PostgreSQL & MySQL scenarios (opt-in via BOOTGLY_PGSQL_E2E=1 / BOOTGLY_MYSQL_E2E=1)
      $targets = [];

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
            // ! Deliberately configure an unreachable replica so any replica routing would fail or split locks
            'replicas' => [
               [
                  'host' => '127.0.0.1',
                  'port' => 1,
                  'timeout' => 0.2,
               ],
            ],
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
            'replicas' => [
               [
                  'host' => '127.0.0.1',
                  'port' => 1,
                  'timeout' => 0.2,
               ],
            ],
         ];
      }

      foreach ($targets as $config) {
         $dialect = $config['driver'];
         $name = 'v160_9_lock_' . bin2hex(random_bytes(6));

         // @ Two independent primary-pinned sessions built from replica-configured facades
         $Primary1 = new SQL($config);
         $Primary2 = new SQL($config);

         $Runner1 = $Primary1->pin();
         // ! Plain SELECT 1 must also route to primary (never the unreachable replica) independent of Classifier
         $ping = $Runner1('SELECT 1 AS ping');

         $Locks1 = new Locks([
            'driver' => 'database',
            'dialect' => $dialect,
            'runner' => $Runner1,
         ]);
         $Locks2 = new Locks([
            'driver' => 'database',
            'dialect' => $dialect,
            'runner' => $Primary2->pin(),
         ]);

         // # A. Two Lock objects in the SAME process/session: one acquires, loser release frees nothing
         $A = $Locks1->fetch($name);
         $B = $Locks1->fetch($name);
         // # B. Separate session cannot acquire while held by session 1 (even with replica configured)
         $Remote = $Locks2->fetch($name);

         $aAcq = $A->acquire();
         $bAcq = $B->acquire();
         $remoteAcq = $Remote->acquire();
         $bRel = $B->release();
         $aStillHeld = $A->check();
         $bHeld = $B->check();
         $remoteStillBlocked = $Remote->acquire();

         yield assert(
            assertion: (int) ($ping['rows'][0]['ping'] ?? 0) === 1
               && $aAcq === true
               && $bAcq === false
               && $remoteAcq === false
               && $bRel === false
               && $aStillHeld === true
               && $bHeld === false
               && $remoteStillBlocked === false,
            description: "{$dialect}: primary-pinned advisory lock excludes same-process and cross-session contenders (with replica configured), and loser release() frees nothing"
         );

         $aRel = $A->release();
         $aAfterRel = $A->check();
         $remoteTake = $Remote->acquire();
         $remoteHeld = $Remote->check();
         $remoteRel = $Remote->release();

         yield assert(
            assertion: $aRel === true
               && $aAfterRel === false
               && $remoteTake === true
               && $remoteHeld === true
               && $remoteRel === true,
            description: "{$dialect}: release() frees the advisory lock for another session and check() reflects true/false live"
         );

         // # C. Crash release: SIGKILL holder subprocess and confirm lock is immediately freed on the server
         if (function_exists('proc_open') && function_exists('posix_kill')) {
            $crashName = 'v160_9_crash_' . bin2hex(random_bytes(6));
            $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
            $exportedConfig = var_export($config, true);
            $exportedName = var_export($crashName, true);
            $childCode = <<<PHP
require {$exportedBoot};
\$DB = new Bootgly\\ADI\\Databases\\SQL({$exportedConfig});
\$Locks = new Bootgly\\ACI\\Locks([
   'driver' => 'database',
   'dialect' => \$DB->SQLConfig->driver,
   'runner' => \$DB->pin(),
]);
\$Lock = \$Locks->fetch({$exportedName});
if (\$Lock->acquire() === false) {
   fwrite(STDOUT, "FAIL\\n");
   exit(1);
}
fwrite(STDOUT, "HELD\\n");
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

            $childHeld = false;
            $blockedDuringChild = false;
            $reacquiredAfterKill = false;
            if (is_resource($proc)) {
               $line = trim((string) fgets($pipes[1]));
               $childHeld = $line === 'HELD';
               $ProbeLock = $Locks1->fetch($crashName);
               $blockedDuringChild = $ProbeLock->acquire() === false;

               $status = proc_get_status($proc);
               if ($status['running'] && $status['pid'] > 0) {
                  posix_kill($status['pid'], SIGKILL);
               }
               fclose($pipes[0]);
               fclose($pipes[1]);
               fclose($pipes[2]);
               proc_close($proc);

               // @ Poll briefly for the DB server to notice TCP FIN from the killed process
               for ($i = 0; $i < 40; $i++) {
                  if ($ProbeLock->acquire()) {
                     $reacquiredAfterKill = true;
                     $ProbeLock->release();
                     break;
                  }
                  usleep(50_000);
               }
            }

            yield assert(
               assertion: $childHeld && $blockedDuringChild && $reacquiredAfterKill,
               description: "{$dialect}: SIGKILL of a lock-holding process frees the database advisory lock automatically"
            );
         }
      }
   }
);
