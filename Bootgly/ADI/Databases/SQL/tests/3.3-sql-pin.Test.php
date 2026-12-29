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
use Closure;
use ReflectionFunction;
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
         $Recorder->failMessage = 'deadlock detected';
         $nonNumericThrew = false;
         $nonNumericCode = -1;
         try {
            $Runner('SELECT 1');
         }
         catch (RuntimeException $Exception) {
            $nonNumericThrew = true;
            $nonNumericCode = $Exception->getCode();
         }

         yield assert(
            assertion: $numericCode === 1213
               && $numericMsg === 'Deadlock found'
               && $nonNumericThrew === true
               && $nonNumericCode === 0,
            description: 'SQL::pin() preserves numeric Operation::$code on RuntimeException and keeps non-numeric error codes safe'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
