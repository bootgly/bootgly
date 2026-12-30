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


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function assert;
use function count;
use function fclose;
use function function_exists;
use function ini_get;
use function ini_set;
use function is_resource;
use function json_decode;
use function print_r;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use function trim;
use function var_export;
use Closure;
use InvalidArgumentException;
use ReflectionFunction;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Events;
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
         $params = $query instanceof Query ? $query->parameters : $parameters;
         $Op = new Operation(null, $query instanceof Query ? $query->SQL : '', $params);
         $Op->rows = [['v' => $params[0] ?? '']];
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

         // # 6. Fork-safety: run pcntl_fork() checks inside an isolated PHP subprocess so parallel test-worker shutdown hooks never interfere with child exit()
         if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('proc_open')) {
            $exportedBoot = var_export(BOOTGLY_ROOT_BASE . '/autoboot.php', true);
            $exportedDir = var_export($dir, true);

            $forkScript = <<<PHP
require {$exportedBoot};
\$dir = {$exportedDir};
\$extractTarget = static function (Closure \$Runner): mixed {
   \$Reflect = new ReflectionFunction(\$Runner);
   \$vars = \$Reflect->getStaticVariables();
   return \$vars['Target'] ?? null;
};
\$InheritedProp = new ReflectionProperty(Bootgly\\ADI\\Databases\\SQL::class, 'Inherited');
\$forkResults = [];

foreach ([true, false] as \$dedicated) {
   \$label = \$dedicated ? 'dedicated' : 'shared';
   \$ForkDB = new Bootgly\\ADI\\Databases\\SQL([
      'driver' => 'sqlite',
      'database' => "{\$dir}/fork-{\$label}.sqlite",
      'timeout' => 5.0,
      'pool' => ['min' => 2, 'max' => 6],
   ]);
   \$ForkRunner = \$ForkDB->pin(dedicated: \$dedicated);
   \$ForkRunner('CREATE TABLE fork_items (id INTEGER PRIMARY KEY AUTOINCREMENT, origin TEXT NOT NULL)');
   \$ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['parent-before']);

   \$ParentTarget = \$extractTarget(\$ForkRunner);
   \$parentTargetId = \$ParentTarget instanceof Bootgly\\ADI\\Databases\\SQL ? spl_object_id(\$ParentTarget) : 0;
   \$beforeInherited = count((array) \$InheritedProp->getValue());
   \$expectedPool = \$dedicated ? ['min' => 0, 'max' => 1] : ['min' => 2, 'max' => 6];

   \$pid = pcntl_fork();
   if (\$pid === 0) {
      \$before = \$ForkRunner('SELECT origin FROM fork_items ORDER BY id ASC');
      \$ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['child-row']);
      \$ChildTarget = \$extractTarget(\$ForkRunner);
      \$afterInherited = count((array) \$InheritedProp->getValue());

      \$ok = \$ChildTarget instanceof Bootgly\\ADI\\Databases\\SQL
         && spl_object_id(\$ChildTarget) !== \$parentTargetId
         && \$ChildTarget->SQLConfig->replicas === []
         && \$ChildTarget->SQLConfig->pool === \$expectedPool
         && \$afterInherited === \$beforeInherited + 1
         && count(\$before['rows']) === 1
         && (\$before['rows'][0]['origin'] ?? null) === 'parent-before';
      exit(\$ok ? 0 : 1);
   }

   if (\$pid > 0) {
      \$status = 0;
      pcntl_waitpid(\$pid, \$status);
      \$childOk = pcntl_wifexited(\$status) && pcntl_wexitstatus(\$status) === 0;
      \$ForkRunner('INSERT INTO fork_items (origin) VALUES (?)', ['parent-after']);
      \$all = \$ForkRunner('SELECT origin FROM fork_items ORDER BY id ASC');
      \$origins = [];
      foreach (\$all['rows'] as \$row) {
         \$origins[] = \$row['origin'] ?? '';
      }
      \$StillParentTarget = \$extractTarget(\$ForkRunner);
      \$forkResults[\$label] = \$childOk
         && \$StillParentTarget instanceof Bootgly\\ADI\\Databases\\SQL
         && spl_object_id(\$StillParentTarget) === \$parentTargetId
         && \$origins === ['parent-before', 'child-row', 'parent-after'];
   }
   else {
      \$forkResults[\$label] = false;
   }
}

\$LazyDB = new Bootgly\\ADI\\Databases\\SQL([
   'driver' => 'sqlite',
   'database' => "{\$dir}/fork-lazy.sqlite",
   'timeout' => 5.0,
   'pool' => ['min' => 2, 'max' => 6],
]);
\$ParentWarm = \$LazyDB->pin(dedicated: false);
\$ParentWarm('CREATE TABLE lazy_items (id INTEGER PRIMARY KEY AUTOINCREMENT, origin TEXT NOT NULL)');
\$ParentWarm('INSERT INTO lazy_items (origin) VALUES (?)', ['parent-warm']);
\$lazyParentId = spl_object_id(\$LazyDB);
\$beforeLazyInherited = count((array) \$InheritedProp->getValue());

\$pid = pcntl_fork();
if (\$pid === 0) {
   \$ChildLazyRunner = \$LazyDB->pin(dedicated: false);
   \$ChildLazyTarget = \$extractTarget(\$ChildLazyRunner);
   \$ChildLazyRunner('INSERT INTO lazy_items (origin) VALUES (?)', ['child-lazy']);
   \$afterLazyInherited = count((array) \$InheritedProp->getValue());
   \$LazyDB->pin(dedicated: false);
   \$afterSecondPinInherited = count((array) \$InheritedProp->getValue());

   \$ok = \$ChildLazyTarget instanceof Bootgly\\ADI\\Databases\\SQL
      && spl_object_id(\$ChildLazyTarget) !== \$lazyParentId
      && \$ChildLazyTarget->SQLConfig->replicas === []
      && \$ChildLazyTarget->SQLConfig->pool === ['min' => 2, 'max' => 6]
      && \$afterLazyInherited === \$beforeLazyInherited + 1
      && \$afterSecondPinInherited === \$afterLazyInherited;
   exit(\$ok ? 0 : 1);
}
if (\$pid > 0) {
   \$status = 0;
   pcntl_waitpid(\$pid, \$status);
   \$childLazyOk = pcntl_wifexited(\$status) && pcntl_wexitstatus(\$status) === 0;
   \$ParentWarm('INSERT INTO lazy_items (origin) VALUES (?)', ['parent-after-lazy']);
   \$rows = \$ParentWarm('SELECT origin FROM lazy_items ORDER BY id ASC')['rows'];
   \$origins = [];
   foreach (\$rows as \$row) {
      \$origins[] = \$row['origin'] ?? '';
   }
   \$forkResults['post_fork_pin'] = \$childLazyOk
      && \$origins === ['parent-warm', 'child-lazy', 'parent-after-lazy'];
}
else {
   \$forkResults['post_fork_pin'] = false;
}

\$MemForkDB = new Bootgly\\ADI\\Databases\\SQL(['driver' => 'sqlite', 'database' => ':memory:']);
\$MemForkRunner = \$MemForkDB->pin(dedicated: true);
\$MemForkRunner('CREATE TABLE mem_items (v TEXT NOT NULL)');
\$MemForkRunner('INSERT INTO mem_items (v) VALUES (?)', ['in-mem']);
\$memId = spl_object_id(\$MemForkDB);

\$pid = pcntl_fork();
if (\$pid === 0) {
   \$seen = \$MemForkRunner('SELECT v FROM mem_items')['rows'];
   \$MemChildTarget = \$extractTarget(\$MemForkRunner);
   \$ok = \$MemChildTarget === \$MemForkDB
      && spl_object_id(\$MemChildTarget) === \$memId
      && (\$seen[0]['v'] ?? null) === 'in-mem';
   exit(\$ok ? 0 : 1);
}
if (\$pid > 0) {
   \$status = 0;
   pcntl_waitpid(\$pid, \$status);
   \$forkResults['memory_reuse'] = pcntl_wifexited(\$status) && pcntl_wexitstatus(\$status) === 0;
}
else {
   \$forkResults['memory_reuse'] = false;
}

echo json_encode(\$forkResults);
PHP;
            $proc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $forkScript],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes
            );
            $forkResults = null;
            if (is_resource($proc)) {
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               $code = proc_close($proc);
               if ($code === 0) {
                  $forkResults = json_decode($stdout, true);
               }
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

         // # 7. M1 (D33): SQL::pin() closure marks $parameters with #[SensitiveParameter] and redacts bind parameters from failing stack traces
         $PinReflect = new ReflectionFunction($Runner);
         $pinParam = $PinReflect->getParameters()[1] ?? null;
         $pinAttrOk = $pinParam !== null
            && $pinParam->getName() === 'parameters'
            && $pinParam->getAttributes(SensitiveParameter::class) !== [];

         $oldIgnore = ini_get('zend.exception_ignore_args');
         $oldMaxLen = ini_get('zend.exception_string_param_max_len');
         ini_set('zend.exception_ignore_args', '0');
         ini_set('zend.exception_string_param_max_len', '1000000');
         $pinTraceRedacted = false;
         $prevChainRedacted = false;
         $emptySqlRedacted = false;
         $eventsRedacted = false;
         $selectReturnedRealRow = false;
         $afterNonSensitive = false;
         try {
            $pinSecret = 'SYNTH-SQL-PIN-BIND-SECRET-424242';
            $FailDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);
            $FailRunner = $FailDB->pin();
            $CaughtPin = null;
            try {
               $FailRunner('INSERT INTO missing_secret_table (v) VALUES (?)', [$pinSecret]);
            }
            catch (Throwable $E) {
               $CaughtPin = $E;
            }
            if ($CaughtPin !== null) {
               $hasSensitiveWrap = false;
               $leakedInChain = false;
               for ($Cur = $CaughtPin; $Cur !== null; $Cur = $Cur->getPrevious()) {
                  foreach ($Cur->getTrace() as $frame) {
                     foreach ($frame['args'] ?? [] as $arg) {
                        if ($arg instanceof SensitiveParameterValue) {
                           $hasSensitiveWrap = true;
                        }
                     }
                  }
                  if (
                     str_contains($Cur->getTraceAsString(), $pinSecret)
                     || str_contains(print_r($Cur->getTrace(), true), $pinSecret)
                  ) {
                     $leakedInChain = true;
                  }
               }
               $pinTraceRedacted = $hasSensitiveWrap && $leakedInChain === false;
            }

            // Empty/whitespace SQL must fail before constructing Query so $parameters never leaks in InvalidArgumentException traces
            $CaughtEmpty = null;
            try {
               $FailRunner('   ', [$pinSecret]);
            }
            catch (InvalidArgumentException $E) {
               $CaughtEmpty = $E;
            }
            if ($CaughtEmpty !== null) {
               $emptyHasWrap = false;
               foreach ($CaughtEmpty->getTrace() as $frame) {
                  foreach ($frame['args'] ?? [] as $arg) {
                     if ($arg instanceof SensitiveParameterValue) {
                        $emptyHasWrap = true;
                     }
                  }
               }
               $emptySqlRedacted = $emptyHasWrap
                  && str_contains($CaughtEmpty->getTraceAsString(), $pinSecret) === false
                  && str_contains(print_r($CaughtEmpty->getTrace(), true), $pinSecret) === false;
            }

            // Live SQLite Events::Executed, Events::Slow & Events::Failed listeners see sensitive=true with scrubbed parameters/rows
            // while SELECT still returns the real row, and re-entrant / subsequent non-pin queries stay non-sensitive
            $EventDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);
            $EventRunner = $EventDB->pin();
            $EventRunner('CREATE TABLE pin_secrets (k TEXT PRIMARY KEY, v TEXT NOT NULL)');

            /** @var list<Operation> $ExecutedOps */
            $ExecutedOps = [];
            /** @var list<Operation> $SlowOps */
            $SlowOps = [];
            /** @var list<Operation> $FailedOps */
            $FailedOps = [];
            $reentrantFired = false;
            $ReentrantOp = null;
            $OnExecuted = static function (Emission $Emission) use (&$ExecutedOps, &$reentrantFired, &$ReentrantOp, $EventDB): void {
               $Op = $Emission->payload[0] ?? null;
               if ($Op instanceof Operation) {
                  $ExecutedOps[] = $Op;
                  if ($reentrantFired === false) {
                     $reentrantFired = true;
                     $ReentrantOp = $EventDB->query('SELECT ? AS v', ['plain-reentrant']);
                  }
               }
            };
            $OnSlow = static function (Emission $Emission) use (&$SlowOps): void {
               $Op = $Emission->payload[0] ?? null;
               if ($Op instanceof Operation) {
                  $SlowOps[] = $Op;
               }
            };
            $OnFailed = static function (Emission $Emission) use (&$FailedOps): void {
               $Op = $Emission->payload[0] ?? null;
               if ($Op instanceof Operation) {
                  $FailedOps[] = $Op;
               }
            };
            $Emitter = Emitter::$Instance;
            $oldSlow = Operation::$slow;
            Operation::$slow = 1e-9;
            $Emitter->listen(Events::Executed, $OnExecuted);
            $Emitter->listen(Events::Slow, $OnSlow);
            $Emitter->listen(Events::Failed, $OnFailed);
            try {
               $EventRunner('INSERT INTO pin_secrets (k, v) VALUES (?, ?)', ['k1', $pinSecret]);
               $selectedSecret = $EventRunner('SELECT v FROM pin_secrets WHERE k = ?', ['k1']);
               $selectReturnedRealRow = count($selectedSecret['rows']) === 1
                  && ($selectedSecret['rows'][0]['v'] ?? null) === $pinSecret;

               try {
                  $EventRunner('INSERT INTO pin_secrets (k, v) VALUES (?, ?)', ['k1', $pinSecret]);
               }
               catch (RuntimeException) {
               }
            }
            finally {
               Operation::$slow = $oldSlow;
               $Emitter->forget(Events::Executed, $OnExecuted);
               $Emitter->forget(Events::Slow, $OnSlow);
               $Emitter->forget(Events::Failed, $OnFailed);
            }

            $pinExecutedCount = 0;
            $reentrantNonSensitive = false;
            $allExecutedClean = true;
            foreach ($ExecutedOps as $Op) {
               if ($Op->SQL === 'SELECT ? AS v') {
                  $reentrantNonSensitive = $Op->sensitive === false
                     && $Op->parameters === ['plain-reentrant']
                     && ($Op->rows[0]['v'] ?? null) === 'plain-reentrant';
                  continue;
               }
               $pinExecutedCount++;
               if (
                  $Op->sensitive !== true
                  || $Op->parameters !== []
                  || $Op->rows !== []
                  || ($Op->Result?->rows ?? []) !== []
               ) {
                  $allExecutedClean = false;
               }
            }
            $allExecutedClean = $allExecutedClean && $pinExecutedCount === 2 && $reentrantNonSensitive && $ReentrantOp instanceof Operation && $ReentrantOp->sensitive === false;

            $pinSlowCount = 0;
            $allSlowClean = true;
            foreach ($SlowOps as $Op) {
               if ($Op->SQL === 'SELECT ? AS v') {
                  continue;
               }
               $pinSlowCount++;
               if (
                  $Op->sensitive !== true
                  || $Op->parameters !== []
                  || $Op->rows !== []
                  || ($Op->Result?->rows ?? []) !== []
               ) {
                  $allSlowClean = false;
               }
            }
            $allSlowClean = $allSlowClean && $pinSlowCount === 2;

            $allFailedClean = count($FailedOps) === 1;
            foreach ($FailedOps as $Op) {
               if (
                  $Op->sensitive !== true
                  || $Op->parameters !== []
                  || $Op->rows !== []
                  || ($Op->Result?->rows ?? []) !== []
               ) {
                  $allFailedClean = false;
               }
            }
            $eventsRedacted = $allExecutedClean && $allSlowClean && $allFailedClean;

            // Also verify re-wrapped SQLSTATE exception chain ($CaughtWrapped->getPrevious()) scrubs Operation::$parameters/$rows
            // AND a subsequent non-pin query after a subclass override stays non-sensitive (finally reset)
            $WrapRecorder = new RecordingSQL(['driver' => 'sqlite', 'database' => ':memory:']);
            $WrapRecorder->failCode = '40P01';
            $WrapRecorder->failMessage = 'deadlock';
            $WrapRunner = $WrapRecorder->pin();
            $CaughtWrapped = null;
            try {
               $WrapRunner('INSERT INTO cache (payload) VALUES (?)', [$pinSecret]);
            }
            catch (Throwable $E) {
               $CaughtWrapped = $E;
            }
            if ($CaughtWrapped !== null && $CaughtWrapped->getPrevious() !== null) {
               $wrapLeaked = false;
               for ($Cur = $CaughtWrapped; $Cur !== null; $Cur = $Cur->getPrevious()) {
                  if (
                     str_contains($Cur->getTraceAsString(), $pinSecret)
                     || str_contains(print_r($Cur->getTrace(), true), $pinSecret)
                  ) {
                     $wrapLeaked = true;
                  }
               }
               $prevChainRedacted = $wrapLeaked === false;
            }
            $WrapRecorder->failCode = null;
            $AfterOp = $WrapRecorder->query('SELECT ? AS v', ['plain-after']);
            $afterNonSensitive = $AfterOp->sensitive === false
               && $AfterOp->parameters === ['plain-after']
               && ($AfterOp->rows[0]['v'] ?? null) === 'plain-after';
         }
         finally {
            ini_set('zend.exception_ignore_args', (string) $oldIgnore);
            ini_set('zend.exception_string_param_max_len', (string) $oldMaxLen);
         }

         yield assert(
            assertion: $pinAttrOk === true
               && $pinTraceRedacted === true
               && $emptySqlRedacted === true
               && $eventsRedacted === true
               && $selectReturnedRealRow === true
               && $prevChainRedacted === true
               && $afterNonSensitive === true,
            description: 'M1: SQL::pin() marks Operation::$sensitive before Pool::assign(), redacts Events::Executed/Slow/Failed payloads while preserving returned SELECT rows and non-pin sensitivity, rejects empty SQL before Query construction without trace leaks, and keeps bound secrets out of the full exception + getPrevious() chain'
         );
      }
      finally {
         remove_recursively($dir);
      }
   }
);
