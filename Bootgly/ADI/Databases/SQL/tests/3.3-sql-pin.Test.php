<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\Pin;


use function assert;
use function count;
use function function_exists;
use function pcntl_fork;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function spl_object_id;
use function str_contains;
use Closure;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Operation;


final class RecordingSQL extends SQL
{
   /** @var list<Query> */
   public array $Queries = [];
   public null|string $failCode = null;
   public null|string $failMessage = null;


   public function query (string|Builder|Query $query, array $parameters = [], null|object $Scope = null): Operation
   {
      if ($query instanceof Query) {
         $this->Queries[] = $query;
      }

      if ($this->failCode !== null) {
         $Op = new Operation(null, $query instanceof Query ? $query->SQL : '', $parameters);
         $Op->fail($this->failMessage ?? 'simulated error', $this->failCode);

         return $Op;
      }

      // :
      return parent::query($query, $parameters, $Scope);
   }
}


return new Test(
   description: 'Database: SQL::pin() offline contract (dedicated primary pool=0..1/replicas=[], reading: false, :memory:/empty reuse, dedicated: false reuse, numeric Operation::$code preservation)',
   test: function () {
      $dir = Temporaries::reserve('sql-pin-offline');

      $extractTarget = static function (Closure $Runner): mixed {
         $Reflect = new ReflectionFunction($Runner);
         $vars = $Reflect->getStaticVariables();

         return $vars['Target'] ?? null;
      };

      try {
         // # 1. Dedicated pin() builds a distinct SQL instance with replicas=[] and pool=0..1
         //      (use a non-empty replica host so SQLConfig::replicas really starts with 1 replica!)
         $PgDB = new SQL([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'bootgly',
            'pool' => ['min' => 2, 'max' => 8],
            'replicas' => [
               ['host' => '127.0.0.2', 'port' => 5432],
            ],
         ]);
         $PgDedicatedRunner = $PgDB->pin(dedicated: true);
         $PgDedicatedTarget = $extractTarget($PgDedicatedRunner);

         $FileDB = new SQL([
            'driver' => 'sqlite',
            'database' => "{$dir}/pin.sqlite",
            'pool' => ['min' => 2, 'max' => 8],
         ]);
         $DedicatedRunner = $FileDB->pin(dedicated: true);
         $DedicatedTarget = $extractTarget($DedicatedRunner);

         // # 2. pin(dedicated: false) reuses the original SQL instance directly
         $SharedRunner = $FileDB->pin(dedicated: false);
         $SharedTarget = $extractTarget($SharedRunner);

         // # 3. :memory: and empty-string SQLite always reuse the original facade even when dedicated: true
         $MemDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);
         $MemRunner = $MemDB->pin(dedicated: true);
         $MemTarget = $extractTarget($MemRunner);

         $EmptyDB = new SQL(['driver' => 'sqlite', 'database' => '']);
         $EmptyRunner = $EmptyDB->pin(dedicated: true);
         $EmptyTarget = $extractTarget($EmptyRunner);

         yield assert(
            assertion: count($PgDB->SQLConfig->replicas) === 1
               && $PgDedicatedTarget instanceof SQL
               && $PgDedicatedTarget !== $PgDB
               && $PgDedicatedTarget->SQLConfig->replicas === []
               && $PgDedicatedTarget->SQLConfig->pool === ['min' => 0, 'max' => 1]
               && $DedicatedTarget instanceof SQL
               && $DedicatedTarget !== $FileDB
               && $DedicatedTarget->SQLConfig->pool === ['min' => 0, 'max' => 1]
               && $SharedTarget === $FileDB
               && $MemTarget === $MemDB
               && $EmptyTarget === $EmptyDB,
            description: 'SQL::pin() builds a dedicated single-connection primary facade (stripping real replicas=[], pool=0..1) and reuses $this for dedicated: false and :memory:/empty SQLite'
         );

         // # 4. Recording subclass confirms reading: false on plain SELECT 1 and real rows/affected values
         $Recorder = new RecordingSQL(['driver' => 'sqlite', 'database' => ':memory:']);
         $Runner = $Recorder->pin();
         $Runner('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
         $inserted = $Runner('INSERT INTO items (id, label) VALUES (?, ?)', [1, 'alpha']);
         $selected = $Runner('SELECT id, label FROM items WHERE id = ?', [1]);
         $ping = $Runner('SELECT 1 AS ok');

         $allWriteRouted = count($Recorder->Queries) === 4;
         foreach ($Recorder->Queries as $Query) {
            if ($Query->reading !== false) {
               $allWriteRouted = false;
            }
         }

         yield assert(
            assertion: $allWriteRouted === true
               && $inserted['affected'] === 1
               && count($selected['rows']) === 1
               && ($selected['rows'][0]['label'] ?? null) === 'alpha'
               && (int) ($ping['rows'][0]['ok'] ?? 0) === 1,
            description: 'SQL::pin() forces reading: false on every Query (including plain SELECT 1) and returns rows/affected'
         );

         // # 5. Numeric Operation::$code is preserved on thrown RuntimeException; non-numeric code rethrows cleanly
         $Recorder->failCode = '1213';
         $Recorder->failMessage = 'Deadlock found';
         $numericCode = -1;
         $numericMsg = '';
         try {
            $Runner('SELECT 1');
         }
         catch (RuntimeException $Exception) {
            $numericCode = $Exception->getCode();
            $numericMsg = $Exception->getMessage();
         }

         $Recorder->failCode = '40P01';
         $Recorder->failMessage = 'impasse detectada';
         $nonNumericThrew = false;
         $nonNumericCode = -1;
         $nonNumericMsg = '';
         try {
            $Runner('SELECT 1');
         }
         catch (RuntimeException $Exception) {
            $nonNumericThrew = true;
            $nonNumericCode = $Exception->getCode();
            $nonNumericMsg = $Exception->getMessage();
         }

         yield assert(
            assertion: $numericCode === 1213
               && $numericMsg === 'Deadlock found'
               && $nonNumericThrew === true
               && $nonNumericCode === 0
               && str_contains($nonNumericMsg, 'SQLSTATE[40P01]: impasse detectada'),
            description: 'SQL::pin() preserves numeric Operation::$code on RuntimeException and prefixes non-numeric SQLSTATE codes into the message for locale-independent detection'
         );

         // # 6. Fork-safety: pinned runners (created before OR inside the forked child, dedicated or shared) reopen safely and preserve pool config; :memory: stays reusable
         if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
            $InheritedProp = new ReflectionProperty(SQL::class, 'Inherited');
            $forkResults = [];

            foreach ([true, false] as $dedicated) {
               $label = $dedicated ? 'dedicated' : 'shared';
               $ForkDB = new SQL([
                  'driver' => 'sqlite',
                  'database' => "{$dir}/fork-{$label}.sqlite",
                  'timeout' => 5.0,
                  'pool' => ['min' => 2, 'max' => 6],
               ]);
               $ForkRunner = $ForkDB->pin(dedicated: $dedicated);
               $ForkRunner('CREATE TABLE fork_items (id INTEGER PRIMARY KEY AUTOINCREMENT, origin TEXT NOT NULL)');
               $ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['parent-before']);

               $ParentTarget = $extractTarget($ForkRunner);
               $parentTargetId = $ParentTarget instanceof SQL ? spl_object_id($ParentTarget) : 0;
               $beforeInherited = count((array) $InheritedProp->getValue());
               $expectedPool = $dedicated ? ['min' => 0, 'max' => 1] : ['min' => 2, 'max' => 6];

               $pid = pcntl_fork();
               if ($pid === 0) {
                  $before = $ForkRunner('SELECT origin FROM fork_items ORDER BY id ASC');
                  $ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['child-row']);
                  $ChildTarget = $extractTarget($ForkRunner);
                  $afterInherited = count((array) $InheritedProp->getValue());

                  $ok = $ChildTarget instanceof SQL
                     && spl_object_id($ChildTarget) !== $parentTargetId
                     && $ChildTarget->SQLConfig->replicas === []
                     && $ChildTarget->SQLConfig->pool === $expectedPool
                     && $afterInherited === $beforeInherited + 1
                     && count($before['rows']) === 1
                     && ($before['rows'][0]['origin'] ?? null) === 'parent-before';
                  exit($ok ? 0 : 1);
               }

               if ($pid > 0) {
                  $status = 0;
                  pcntl_waitpid($pid, $status);
                  $childOk = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
                  $ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['parent-after']);
                  $all = $ForkRunner('SELECT origin FROM fork_items ORDER BY id ASC');
                  $origins = [];
                  foreach ($all['rows'] as $row) {
                     $origins[] = $row['origin'] ?? '';
                  }
                  $StillParentTarget = $extractTarget($ForkRunner);
                  $forkResults[$label] = $childOk
                     && $StillParentTarget instanceof SQL
                     && spl_object_id($StillParentTarget) === $parentTargetId
                     && $origins === ['parent-before', 'child-row', 'parent-after'];
               }
               else {
                  $forkResults[$label] = false;
               }
            }

            // # 6b. R1-02: calling $DB->pin(dedicated: false) AFTER pcntl_fork() on a parent-warmed SQL facade
            $LazyDB = new SQL([
               'driver' => 'sqlite',
               'database' => "{$dir}/fork-lazy.sqlite",
               'timeout' => 5.0,
               'pool' => ['min' => 2, 'max' => 6],
            ]);
            $ParentWarm = $LazyDB->pin(dedicated: false);
            $ParentWarm('CREATE TABLE lazy_items (id INTEGER PRIMARY KEY AUTOINCREMENT, origin TEXT NOT NULL)');
            $ParentWarm('INSERT INTO lazy_items (origin) VALUES (?)', ['parent-warm']);
            $lazyParentId = spl_object_id($LazyDB);
            $beforeLazyInherited = count((array) $InheritedProp->getValue());

            $pid = pcntl_fork();
            if ($pid === 0) {
               // Pin lazily INSIDE the child on the parent-constructed $LazyDB
               $ChildLazyRunner = $LazyDB->pin(dedicated: false);
               $ChildLazyTarget = $extractTarget($ChildLazyRunner);
               $ChildLazyRunner('INSERT INTO lazy_items (origin) VALUES (?)', ['child-lazy']);
               $afterLazyInherited = count((array) $InheritedProp->getValue());
               // Calling pin() a second time in the child must not duplicate $LazyDB in $Inherited
               $LazyDB->pin(dedicated: false);
               $afterSecondPinInherited = count((array) $InheritedProp->getValue());

               $ok = $ChildLazyTarget instanceof SQL
                  && spl_object_id($ChildLazyTarget) !== $lazyParentId
                  && $ChildLazyTarget->SQLConfig->replicas === []
                  && $ChildLazyTarget->SQLConfig->pool === ['min' => 2, 'max' => 6]
                  && $afterLazyInherited === $beforeLazyInherited + 1
                  && $afterSecondPinInherited === $afterLazyInherited;
               exit($ok ? 0 : 1);
            }
            if ($pid > 0) {
               $status = 0;
               pcntl_waitpid($pid, $status);
               $childLazyOk = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
               $ParentWarm('INSERT INTO lazy_items (origin) VALUES (?)', ['parent-after-lazy']);
               $rows = $ParentWarm('SELECT origin FROM lazy_items ORDER BY id ASC')['rows'];
               $origins = [];
               foreach ($rows as $row) {
                  $origins[] = $row['origin'] ?? '';
               }
               $forkResults['post_fork_pin'] = $childLazyOk
                  && $origins === ['parent-warm', 'child-lazy', 'parent-after-lazy'];
            }
            else {
               $forkResults['post_fork_pin'] = false;
            }

            // # 6c. :memory: SQLite reuses the original facade across pcntl_fork() without reopening an empty DB
            $MemForkDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);
            $MemForkRunner = $MemForkDB->pin(dedicated: true);
            $MemForkRunner('CREATE TABLE mem_items (v TEXT NOT NULL)');
            $MemForkRunner('INSERT INTO mem_items (v) VALUES (?)', ['in-mem']);
            $memId = spl_object_id($MemForkDB);

            $pid = pcntl_fork();
            if ($pid === 0) {
               $seen = $MemForkRunner('SELECT v FROM mem_items')['rows'];
               $MemChildTarget = $extractTarget($MemForkRunner);
               $ok = $MemChildTarget === $MemForkDB
                  && spl_object_id($MemChildTarget) === $memId
                  && ($seen[0]['v'] ?? null) === 'in-mem';
               exit($ok ? 0 : 1);
            }
            if ($pid > 0) {
               $status = 0;
               pcntl_waitpid($pid, $status);
               $forkResults['memory_reuse'] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
            }
            else {
               $forkResults['memory_reuse'] = false;
            }

            yield assert(
               assertion: $forkResults === [
                  'dedicated' => true,
                  'shared' => true,
                  'post_fork_pin' => true,
                  'memory_reuse' => true,
               ],
               description: 'SQL::pin() is fork-safe before and after pcntl_fork() (dedicated, shared with pool preservation, post-fork lazy pin without duplicate parking, and :memory: reuse)'
            );
         }
      }
      finally {
         remove_recursively($dir);
      }
   }
);
