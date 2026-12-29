<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks\Tests\DatabaseDriver;


use function assert;
use function count;
use function is_int;
use function is_string;
use function str_contains;
use function str_starts_with;
use function strlen;
use Closure;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Locks;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'ACI\\Locks (Database driver): PostgreSQL and MySQL SQL, SQLite refusal, re-entrancy guard, check() session verification, and prefix scoping',
   test: function () {
      $refuse = static function (Closure $Call): null|string {
         try {
            $Call();

            return null;
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }
      };

      // # 1. SQLite, unknown dialect and missing runner are refused by name
      $noop = static fn (string $SQL, array $parameters = []): array => ['rows' => [], 'affected' => 0];

      $sqliteMsg = (string) $refuse(static fn () => (new Locks(['driver' => 'database', 'dialect' => 'sqlite', 'runner' => $noop]))->fetch('x'));

      yield assert(
         assertion: str_contains($sqliteMsg, 'sqlite')
            && str_contains($sqliteMsg, 'use the file driver')
            && str_contains((string) $refuse(static fn () => (new Locks(['driver' => 'database', 'dialect' => 'oracle', 'runner' => $noop]))->fetch('x')), 'oracle')
            && str_contains((string) $refuse(static fn () => (new Locks(['driver' => 'database', 'dialect' => 'pgsql']))->fetch('x')), 'runner'),
         description: 'Database lock driver refuses sqlite (directing to file driver), unknown dialects and missing runner Closure by name'
      );

      // # 2. PostgreSQL fake session: SQL shapes, 60-bit positive int key, re-entrancy guard, loser release, check() drop recovery
      $pgLog = [];
      $pgHeld = [];
      $pgRunner = static function (string $SQL, array $parameters = []) use (&$pgLog, &$pgHeld): array {
         $pgLog[] = [$SQL, $parameters];
         $key = (string) ($parameters[0] ?? '');

         if (str_contains($SQL, 'pg_try_advisory_lock')) {
            // ! Real PG is re-entrant in one session — always returns true if same session calls twice!
            $pgHeld[$key] = true;

            return ['rows' => [['locked' => true]], 'affected' => 0];
         }

         if (str_contains($SQL, 'pg_advisory_unlock')) {
            $existed = isset($pgHeld[$key]);
            unset($pgHeld[$key]);

            return ['rows' => [['unlocked' => $existed]], 'affected' => 0];
         }

         if (str_contains($SQL, 'pg_locks')) {
            return ['rows' => [['held' => isset($pgHeld[$key])]], 'affected' => 0];
         }

         return ['rows' => [], 'affected' => 0];
      };

      $PgLocks = new Locks([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'prefix' => 'app_a:',
         'runner' => $pgRunner,
      ]);
      $A = $PgLocks->fetch('billing');
      $B = $PgLocks->fetch('billing');

      // ! Also a second Locks manager sharing the exact same runner/session must still honor the re-entrancy table
      $PgLocks2 = new Locks([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'prefix' => 'app_a:',
         'runner' => $pgRunner,
      ]);
      $C = $PgLocks2->fetch('billing');

      $aAcq = $A->acquire();
      $callsAfterA = count($pgLog);
      $bAcq = $B->acquire();
      $cAcq = $C->acquire();
      $callsBeforeLoserRelease = count($pgLog);
      $bRel = $B->release();
      $cRel = $C->release();
      $callsAfterLoserRelease = count($pgLog);
      $aChk = $A->check();
      $bChk = $B->check();

      // @ Simulate server session disconnect dropping the lock out from under $A:
      //   acquire() recovers automatically WITHOUT requiring a prior check() call
      $pgHeld = [];
      $bAcqAfterDropDirect = $B->acquire();
      $bRelAfterDrop = $B->release();

      // @ Also check() still clears stale local ownership when called directly (subsequent check/release issue ZERO extra DB queries)
      $A->acquire();
      $pgHeld = [];
      $aChkAfterDrop = $A->check();
      $callsAfterDropCheck = count($pgLog);
      $aChkSecondAfterDrop = $A->check();
      $aRelAfterDropCheck = $A->release();
      $callsAfterSecondCheckAndRel = count($pgLog);
      $aAcqAfterCheck = $A->acquire();
      $A->release();

      // @ Distinct PostgreSQL prefixes derive distinct 60-bit keys; string booleans ('t'/'1'/'true'/'f'/'0') parse accurately
      $pgPrefixKeys = [];
      $pgStrRunner = static function (string $SQL, array $parameters = []) use (&$pgPrefixKeys): array {
         $pgPrefixKeys[] = $parameters[0] ?? null;
         if (str_contains($SQL, 'pg_try_advisory_lock')) {
            return ['rows' => [['locked' => 't']], 'affected' => 0];
         }
         if (str_contains($SQL, 'pg_locks')) {
            return ['rows' => [['held' => 'true']], 'affected' => 0];
         }
         if (str_contains($SQL, 'pg_advisory_unlock')) {
            return ['rows' => [['unlocked' => '1']], 'affected' => 0];
         }

         return ['rows' => [], 'affected' => 0];
      };
      $PgPA = (new Locks(['driver' => 'database', 'dialect' => 'pgsql', 'prefix' => 'proj_a:', 'runner' => $pgStrRunner]))->fetch('shared');
      $PgPB = (new Locks(['driver' => 'database', 'dialect' => 'pgsql', 'prefix' => 'proj_b:', 'runner' => $pgStrRunner]))->fetch('shared');
      $pgStrAcqA = $PgPA->acquire();
      $pgStrChkA = $PgPA->check();
      $pgStrAcqB = $PgPB->acquire();
      $pgStrRelA = $PgPA->release();
      $pgStrRelB = $PgPB->release();

      $PgFalse = (new Locks([
         'driver' => 'database',
         'dialect' => 'pgsql',
         'runner' => static fn (): array => ['rows' => [['locked' => 'f']], 'affected' => 0],
      ]))->fetch('denied');
      $pgFalseAcq = $PgFalse->acquire();

      // @ Throwing release() on a still-live session must NOT clear local ownership (blocks sibling re-entry)
      $failUnlock = true;
      $pgErrHeld = [];
      $pgErrRunner = static function (string $SQL, array $parameters = []) use (&$pgErrHeld, &$failUnlock): array {
         $key = (string) ($parameters[0] ?? '');
         if (str_contains($SQL, 'pg_try_advisory_lock')) {
            $pgErrHeld[$key] = true;

            return ['rows' => [['locked' => true]], 'affected' => 0];
         }
         if (str_contains($SQL, 'pg_advisory_unlock')) {
            if ($failUnlock === true) {
               throw new RuntimeException('transient statement timeout');
            }
            unset($pgErrHeld[$key]);

            return ['rows' => [['unlocked' => true]], 'affected' => 0];
         }
         if (str_contains($SQL, 'pg_locks')) {
            return ['rows' => [['held' => isset($pgErrHeld[$key])]], 'affected' => 0];
         }

         return ['rows' => [], 'affected' => 0];
      };
      $ErrLocks = new Locks(['driver' => 'database', 'dialect' => 'pgsql', 'runner' => $pgErrRunner]);
      $E1 = $ErrLocks->fetch('sticky');
      $E2 = $ErrLocks->fetch('sticky');
      $e1Acq = $E1->acquire();
      $e1RelThrew = false;
      try {
         $E1->release();
      }
      catch (RuntimeException) {
         $e1RelThrew = true;
      }
      $e2BlockedWhileHeld = $E2->acquire() === false;
      $failUnlock = false;
      $e1RelRetry = $E1->release();
      $e2AcqAfterRealUnlock = $E2->acquire();
      $E2->release();

      yield assert(
         assertion: $aAcq === true
            && $callsAfterA === 1
            && str_contains($pgLog[0][0], 'pg_try_advisory_lock($1)')
            && is_int($pgLog[0][1][0] ?? null)
            && $pgLog[0][1][0] >= 0
            && $bAcq === false
            && $cAcq === false
            && $bRel === false
            && $cRel === false
            && $callsAfterLoserRelease === $callsBeforeLoserRelease
            && $aChk === true
            && $bChk === false
            && $bAcqAfterDropDirect === true
            && $bRelAfterDrop === true
            && $aChkAfterDrop === false
            && $aChkSecondAfterDrop === false
            && $aRelAfterDropCheck === false
            && $callsAfterSecondCheckAndRel === $callsAfterDropCheck
            && $aAcqAfterCheck === true
            && $pgStrAcqA === true
            && $pgStrChkA === true
            && $pgStrAcqB === true
            && $pgStrRelA === true
            && $pgStrRelB === true
            && $pgFalseAcq === false
            && is_int($pgPrefixKeys[0] ?? null)
            && is_int($pgPrefixKeys[2] ?? null)
            && $pgPrefixKeys[0] !== $pgPrefixKeys[2]
            && $e1Acq === true
            && $e1RelThrew === true
            && $e2BlockedWhileHeld === true
            && $e1RelRetry === true
            && $e2AcqAfterRealUnlock === true,
         description: 'PostgreSQL lock driver blocks in-process re-entrancy (including after a throwing release()), ignores loser release, probes pg_locks on contended acquire()/check() and recovers automatically after reconnect'
      );

      // # 3. MySQL fake session: GET_LOCK(?, 0), RELEASE_LOCK(?), IS_USED_LOCK(?) = CONNECTION_ID(), <=64-char hashed project-scoped key
      $myLog = [];
      $myHeld = [];
      $myRunner = static function (string $SQL, array $parameters = []) use (&$myLog, &$myHeld): array {
         $myLog[] = [$SQL, $parameters];
         $key = (string) ($parameters[0] ?? '');

         if (str_contains($SQL, 'GET_LOCK')) {
            $myHeld[$key] = 1;

            return ['rows' => [['locked' => 1]], 'affected' => 0];
         }

         if (str_contains($SQL, 'RELEASE_LOCK')) {
            $existed = isset($myHeld[$key]) ? 1 : 0;
            unset($myHeld[$key]);

            return ['rows' => [['unlocked' => $existed]], 'affected' => 0];
         }

         if (str_contains($SQL, 'IS_USED_LOCK')) {
            return ['rows' => [['held' => isset($myHeld[$key]) ? 1 : 0]], 'affected' => 0];
         }

         return ['rows' => [], 'affected' => 0];
      };

      $MyA = (new Locks(['driver' => 'database', 'dialect' => 'mysql', 'prefix' => 'proj_a:', 'runner' => $myRunner]))->fetch('cron:daily');
      $MyB = (new Locks(['driver' => 'database', 'dialect' => 'mysql', 'prefix' => 'proj_b:', 'runner' => $myRunner]))->fetch('cron:daily');

      $myAAcq = $MyA->acquire();
      $myBAcq = $MyB->acquire();
      $keyA = $myLog[0][1][0] ?? null;
      $keyB = $myLog[1][1][0] ?? null;
      $myAChk = $MyA->check();
      $myBRel = $MyB->release();
      // @ Simulate MySQL session drop -> direct acquire() recovers without calling check()
      $myHeld = [];
      $myAAcqAfterDrop = $MyA->acquire();
      $myARel = $MyA->release();

      yield assert(
         assertion: $myAAcq === true
            && $myBAcq === true
            && is_string($keyA)
            && is_string($keyB)
            && str_starts_with($keyA, 'bootgly:lock:')
            && strlen($keyA) <= 64
            && strlen($keyB) <= 64
            && $keyA !== $keyB
            && str_contains($myLog[0][0], 'GET_LOCK(?, 0)')
            && str_contains($myLog[2][0], 'IS_USED_LOCK(?) = CONNECTION_ID()')
            && str_contains($myLog[3][0], 'RELEASE_LOCK(?)')
            && $myAChk === true
            && $myBRel === true
            && $myAAcqAfterDrop === true
            && $myARel === true,
         description: 'MySQL lock driver hashes project-scoped keys <=64 chars, uses GET_LOCK/IS_USED_LOCK/RELEASE_LOCK, recovers on reconnect and isolates distinct prefixes'
      );

      // # 4. Length-framed key derivation prevents (prefix, name) boundary collisions (D33 STOR-L2)
      $pgCollisionKeys = [];
      $pgCollisionRunner = static function (string $SQL, array $parameters = []) use (&$pgCollisionKeys): array {
         if (str_contains($SQL, 'pg_try_advisory_lock')) {
            $pgCollisionKeys[] = $parameters[0];

            return ['rows' => [['locked' => true]], 'affected' => 0];
         }

         return ['rows' => [['unlocked' => true]], 'affected' => 0];
      };
      $PgCol1 = (new Locks(['driver' => 'database', 'dialect' => 'pgsql', 'prefix' => 'app:', 'runner' => $pgCollisionRunner]))->fetch('billing:run');
      $PgCol2 = (new Locks(['driver' => 'database', 'dialect' => 'pgsql', 'prefix' => 'app:billing:', 'runner' => $pgCollisionRunner]))->fetch('run');
      $PgCol1->acquire();
      $PgCol2->acquire();
      $PgCol1->release();
      $PgCol2->release();

      $myCollisionKeys = [];
      $myCollisionRunner = static function (string $SQL, array $parameters = []) use (&$myCollisionKeys): array {
         if (str_contains($SQL, 'GET_LOCK')) {
            $myCollisionKeys[] = $parameters[0];

            return ['rows' => [['locked' => 1]], 'affected' => 0];
         }

         return ['rows' => [['unlocked' => 1]], 'affected' => 0];
      };
      $MyCol1 = (new Locks(['driver' => 'database', 'dialect' => 'mysql', 'prefix' => 'app:', 'runner' => $myCollisionRunner]))->fetch('billing:run');
      $MyCol2 = (new Locks(['driver' => 'database', 'dialect' => 'mysql', 'prefix' => 'app:billing:', 'runner' => $myCollisionRunner]))->fetch('run');
      $MyCol1->acquire();
      $MyCol2->acquire();
      $MyCol1->release();
      $MyCol2->release();

      yield assert(
         assertion: count($pgCollisionKeys) === 2
            && $pgCollisionKeys[0] !== $pgCollisionKeys[1]
            && count($myCollisionKeys) === 2
            && $myCollisionKeys[0] !== $myCollisionKeys[1],
         description: 'Database lock key derivation length-frames prefix and name so ("app:", "billing:run") and ("app:billing:", "run") never collide'
      );
   }
);
