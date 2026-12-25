<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\ADI\Databases\KV as KVDatabase;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events;
use Bootgly\ADI\Databases\SQL\Model\Key;
use Bootgly\ADI\Databases\SQL\Model\Table;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\ADI\Databases\SQL\Transaction;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\KV;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Backend;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Boundary;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Deferred work whose client leaves while it waits (opt-in `Eviction` via
 * `defer(..., evict: true)` or `Response::$deferredEviction = true`, plus
 * default opt-in OFF safeguards):
 *
 * - with eviction enabled, the wait throws one `Eviction`, and what `finally`
 *   blocks, loops and listeners await runs asynchronously without holding the
 *   worker;
 * - inside `transact()` nothing half done is committed — whether eviction is
 *   on or off (RSRC-25) — and postponed evictions on `BEGIN` or evictions
 *   during `ROLLBACK` leave the pool idle and stop retry loops;
 * - a short `defer(timeout:)` budget never shortens `Evictions::$grace`;
 * - with eviction off (1.x default), `catch (Throwable)` does not run on
 *   client disconnect, while retry loops whose `finally` throws (RSRC-24) are
 *   bounded on direct `sleep()` / `wait()`;
 * - work that outlives `Evictions::$grace` (including parked in `wait()` with
 *   GC disabled) is destroyed by refcount, and its Fiber is never lent again;
 * - an error boundary whose `recover()` waits when the client leaves stops
 *   the walk without consulting outer boundaries;
 * - `handoff`, `raw` and `crowd` are regression guards (pass on parent too).
 *
 * What the work awaits once the client left names `HOLD`: the database answers
 * it only when told to, after the worker was seen to answer others meanwhile.
 */
$Probe = new class {
   /** @var array<string,array<string,mixed>> */
   public array $during = [];
   /** @var array<string,array<string,mixed>> */
   public array $after = [];
   /** @var array<string,mixed> */
   public array $next = [];
   /** @var array<string,mixed> */
   public array $boundary = [];
   public string $error = '';
};
$cases = [
   'finally', 'statement', 'KV', 'kv_pipeline', 'listener', 'told', 'told_tx', 'connected', 'sqlite_postponed',
   'postponed_manual_commit', 'postponed_tx_pending', 'shared_db_peer',
   'surface', 'begin', 'rollback',
   'nested', 'half', 'throw', 'stubborn', 'busy', 'manual', 'manual_inflight', 'running', 'swallowed',
   'tx_abandoned_commit', 'grace_tx_release',
   'short_budget', 'default_off', 'config_on', 'config_override',
   'off_db_cleanup', 'off_compat_loops',
   'rsrc24_off_pause', 'rsrc24_off_wait', 'rsrc25_off_tx',
   'handoff', 'endless', 'endless_wait', 'raw', 'crowd',
];

return new Test(
   Separator: new Separator(line: ''),
   skip: function_exists('pcntl_fork') === false,

   request: static function (string $hostPort, int $testIndex) use ($Probe, $cases): string {
      $Backend = null;
      $Cache = null;
      $Slow = null;
      $Monitor = null;

      try {
         $Backend = new Backend('pgsql', 0.0);
         $Cache = new Backend('redis', 0.0);
         $Slow = new Backend('pgsql', 0.5);
         $Monitor = Client::open($hostPort);
         // ! The first state that shows the mark
         $until = static function (string $mark, bool $release = false) use ($Monitor, $testIndex, $Backend, $Cache): array {
            $deadline = hrtime(true) + 8_000_000_000;

            do {
               usleep(5_000);

               if ($release) {
                  $Backend->release();
                  $Cache->release();
               }

               $answer = Client::send($Monitor, Client::request('/left/state', $testIndex), 8.0);
               $state = (array) json_decode($answer['body'], true);
            }
            while (($state[$mark] ?? false) !== true && hrtime(true) < $deadline);

            // :
            return ($state[$mark] ?? false) === true
               ? $state
               : throw new RuntimeException("`{$mark}` never came: {$answer['body']}");
         };

         foreach ($cases as $case) {
            $Socket = Client::open($hostPort);
            $port = ($case === 'begin' || $case === 'rollback') ? $Slow->port : $Backend->port;
            fwrite($Socket, Client::request("/left/{$case}/{$port}/{$Cache->port}", $testIndex));
            $until('ready');
            $Other = null;

            if ($case === 'busy' || $case === 'shared_db_peer') {
               $Other = Client::open($hostPort);
               fwrite($Other, Client::request($case === 'busy' ? '/left/other' : '/left/shared_other', $testIndex));
               $until('other');
            }
            if ($case === 'rollback') {
               // ! ready fires inside transact() right before throw; 100 ms lands deterministically inside 500 ms ROLLBACK
               usleep(100_000);
            }

            // @ Leave (`running` cancels itself, `handoff` is answered)
            Client::close($Socket);
            // ! In `surface` and `manual_inflight` the transaction waits for the statement in flight
            $Probe->during[$case] = $until('unwinding', release: $case === 'surface' || $case === 'manual_inflight');
            $Probe->after[$case] = $until('ended', release: true);

            if ($Other !== null) {
               $Probe->after[$case]['answered'] = Client::send($Other, '', 6.0)['body'];
               Client::close($Other);
            }

            if ($case === 'endless') {
               $Probe->next = Client::send($Monitor, Client::request('/deferred/ping', $testIndex), 6.0);
            }
         }

         // @ Error boundary whose recover() waits when the client leaves: outer boundary must not run
         $Socket = Client::open($hostPort);
         fwrite($Socket, Client::request('/left/boundary', $testIndex));
         $deadline = hrtime(true) + 4_000_000_000;
         do {
            usleep(10_000);
            $state = (array) json_decode(Client::send($Monitor, Client::request('/left/boundary-state', $testIndex), 4.0)['body'], true);
         }
         while (($state['inner'] ?? 0) < 1 && hrtime(true) < $deadline);
         Client::close($Socket);
         usleep(150_000);
         $Probe->boundary = (array) json_decode(Client::send($Monitor, Client::request('/left/boundary-state', $testIndex), 4.0)['body'], true);
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         if ($Monitor !== null) {
            Client::send($Monitor, Client::request('/left/end', $testIndex), 6.0);
            Client::close($Monitor);
         }

         $Backend?->stop();
         $Cache?->stop();
         $Slow?->stop();
      }

      return "GET /deferred/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      /** @var stdClass $Log */
      $Log = $GLOBALS['BOOTGLY_E2E_LEFT'] ??= new stdClass;

      $configure = static fn (string $driver, int $port): array => [
         'driver' => $driver,
         'host' => '127.0.0.1',
         'port' => $port,
         'timeout' => 6.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 1],
      ];
      $reset = static function () use ($Log): void {
         foreach ([Events::Connected, Events::Executed, Events::Failed] as $Event) {
            isset($Log->Listener) && Emitter::$Instance->forget($Event, $Log->Listener);
            isset($Log->Told) && Emitter::$Instance->forget($Event, $Log->Told);
         }

         unset($Log->Listener, $Log->Told);
      };
      // ! What a wait answers once the client left, or what it threw
      $try = static function (Closure $Wait) use ($Log): void {
         $Log->unwinding = true;

         try {
            $answer = $Wait();
            $Log->outcomes[] = $answer instanceof Operation ? $answer->error : 'answered';
         }
         catch (Throwable $Throwable) {
            $Log->outcomes[] = $Throwable::class;

            throw $Throwable;
         }
      };

      $defer = static function (Response $Response, Closure $Work, int|float $timeout = 0, null|bool $evict = null): Response {
         return class_exists(Evictions::class)
            ? $Response->defer($Work, $timeout, $evict)
            : $Response->defer($Work, $timeout);
      };

      // @ Boundary route: outer boundary must never be consulted when client leaves during inner recover()
      $Outer = $Log->Outer ??= new Boundary('outer', mode: 'answer');
      $Inner = $Log->Inner ??= new Boundary('inner', mode: 'park');
      yield $Router->route('/left/boundary', static function (Request $Request, Response $Response) use ($defer) {
         return $defer($Response, static function (Response $Response): void {
            $Response->wait();
            throw new RuntimeException('work-boom');
         }, evict: true);
      }, GET, [$Outer, $Inner]);
      yield $Router->route('/left/boundary-state', static function (Request $Request, Response $Response) use ($Log) {
         return $Response->JSON->send([
            'inner' => $Log->Inner->recoveries,
            'outer' => $Log->Outer->recoveries,
            'counted' => class_exists(Evictions::class) ? Evictions::count() : 0,
         ]);
      }, GET);

      yield $Router->route('/left/:case/:port/:cache', function (Request $Request, Response $Response) use ($Log, $configure, $reset, $try, $defer) {
         $case = $this->Params->case;

         // ! As its client would ask: the encoder of the specs drops that header
         if ($case === 'handoff') {
            $Request->closeConnection = true;
         }

         $cache = (int) $this->Params->cache;
         $reset();
         $Log->ready = $Log->other = $Log->unwinding = $Log->over = false;
         $Log->outcomes = $Log->statements = [];
         $Log->tries = $Log->told = 0;
         $Log->thrown = null;
         $Log->previous = null;
         $Log->Never = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Log->Database = new SQL($configure('pgsql', (int) $this->Params->port));
         $Log->Listener = static function (Emission $Emission) use ($Log): void {
            $SQL = $Emission->payload[0]->SQL;
            preg_match('/^(BEGIN|COMMIT|ROLLBACK|INSERT|SAVEPOINT)/', $SQL, $matches) === 1 && $Log->statements[] = $matches[1];
         };
         Emitter::$Instance->listen(Events::Executed, $Log->Listener);

         $Work = static function (Response $Response) use ($Log, $configure, $try, $case, $cache, $defer): void {
            $Database = $Response->mount(new Database($Log->Database), 'Database');
            $KV = $Response->mount(new KV(new KVDatabase($configure('redis', $cache))), 'KV');
            // ! Until the client leaves
            $park = static function () use ($Log, $Response): void {
               $Log->ready = true;
               $Response->sleep(30);
            };
            $hold = static fn (): mixed => $try(static fn (): mixed => $Database->fetch('SELECT 1 HOLD'));
            $cached = static fn (): mixed => $try(static fn (): mixed => $KV->fetch('GET', ['HOLD']));

            // ? Opt-in OFF default / config override: catch (Throwable) must NOT run
            if ($case === 'default_off' || $case === 'config_override') {
               try {
                  $park();
               }
               catch (Throwable) {
                  $Log->outcomes[] = 'caught';
               }
               finally {
                  $Log->unwinding = true;
                  $Log->outcomes[] = 'finally';
               }

               return;
            }

            // ? TD-06 (M06): Scheduling bridge uses bounded: false, so > REFUSALS synchronous DB fetches in evict: false finally succeed
            if ($case === 'off_db_cleanup') {
               try {
                  $park();
               }
               finally {
                  $Log->unwinding = true;
                  $done = 0;
                  for ($i = 0; $i < 270; $i++) {
                     $Database->fetch('SELECT 1');
                     $done++;
                  }
                  $Log->outcomes[] = "done-{$done}";
               }

               return;
            }

            // ? F-CS-3: 1.x BC under default evict: false — sleep(0) and 20-iter wait/sleep finally cleanups complete
            if ($case === 'off_compat_loops') {
               try {
                  $park();
               }
               finally {
                  $Log->unwinding = true;
                  $w = $s0 = $s1 = 0;
                  for ($i = 0; $i < 20; $i++) {
                     $Response->wait();
                     $w++;
                  }
                  for ($i = 0; $i < 270; $i++) {
                     $Response->sleep(0);
                     $s0++;
                  }
                  for ($i = 0; $i < 20; $i++) {
                     $Response->sleep(0.01);
                     $s1++;
                  }
                  $Log->outcomes[] = "wait:{$w}";
                  $Log->outcomes[] = "sleep0:{$s0}";
                  $Log->outcomes[] = "sleep:{$s1}";
               }

               return;
            }

            // ? Server-wide Response::$deferredEviction = true opts in without per-call evict:
            if ($case === 'config_on') {
               try {
                  $park();
               }
               finally {
                  $hold();
               }

               return;
            }

            // ? Short defer(timeout:) must NOT shorten the 10 s eviction grace
            if ($case === 'short_budget') {
               try {
                  $park();
               }
               finally {
                  $Log->unwinding = true;
                  $started = hrtime(true);
                  $Response->sleep(0.45);
                  $Log->outcomes[] = hrtime(true) - $started >= 400_000_000 ? 'slept' : 'cut';
                  $hold();
               }

               return;
            }

            // ? RSRC-24 opt-in OFF: retry loop whose finally throws breaks on direct sleep()/wait()
            if ($case === 'rsrc24_off_pause' || $case === 'rsrc24_off_wait') {
               while ($Log->tries < 5_000) {
                  try {
                     try {
                        $park();
                     }
                     finally {
                        $Log->unwinding = true;
                        throw new RuntimeException('cleanup');
                     }

                     break;
                  }
                  catch (Throwable) {
                     $Log->tries++;
                     if ($case === 'rsrc24_off_pause') {
                        $Response->sleep(0.2);
                     }
                     else {
                        $Response->wait();
                     }
                  }
               }

               return;
            }

            // ? RSRC-25 opt-in OFF: transact() must never COMMIT after cleanup throw is caught
            if ($case === 'rsrc25_off_tx') {
               $Database->transact(static function () use ($Database, $Log, $park): void {
                  $Database->fetch('INSERT 1');

                  try {
                     try {
                        $park();
                        $Database->fetch('INSERT 2');
                     }
                     finally {
                        $Log->unwinding = true;
                        throw new RuntimeException('cleanup');
                     }
                  }
                  catch (RuntimeException) {
                     $Log->outcomes[] = 'caught-cleanup';
                  }
               });

               return;
            }

            // ? The statement in flight is withdrawn, and one more asked for
            if ($case === 'statement') {
               try {
                  $Log->ready = true;
                  $Database->fetch('SELECT 0 HOLD');
               }
               finally {
                  $try(static fn (): mixed => $Database->drain([$Log->Database->query('SELECT 1 HOLD')])[0]);
               }

               return;
            }

            // ? The end of a statement is told to a listener that awaits: the
            //   withdrawn one, one whose listener was waiting already, or one
            //   whose work next calls transact() (postponed Eviction on BEGIN)
            if ($case === 'listener' || $case === 'told' || $case === 'told_tx') {
               $Log->Told = static function (Emission $Emission) use ($Log, $Response, $case, $hold): void {
                  // ? The statement it asks for itself
                  if ($Log->told++ > 0) {
                     return;
                  }

                  if ($case === 'told' || $case === 'told_tx') {
                     $Log->ready = true;
                     $started = hrtime(true);
                     $Response->sleep(0.3);
                     $Log->outcomes[] = hrtime(true) - $started >= 300_000_000 ? 'slept' : 'woken';
                  }

                  if ($case !== 'told_tx') {
                     $hold();
                  }
               };
               Emitter::$Instance->listen($case === 'listener' ? Events::Failed : Events::Executed, $Log->Told);
               $Log->ready = $case === 'listener';
               $Database->fetch($case === 'listener' ? 'SELECT 0 HOLD' : 'SELECT 0');
               $Log->outcomes[] = 'went on';

               if ($case === 'told_tx') {
                  $Log->unwinding = true;
                  $Database->transact(static function () use ($Database): void {
                     $Database->fetch('INSERT 1');
                  });

                  return;
               }

               $Response->sleep(30);

               return;
            }

            // ? TD-08 (M10b): Connected listener uses interject() — must finish sleeping before Eviction reaches work
            if ($case === 'connected') {
               $Log->Told = static function (Emission $Emission) use ($Log, $Response): void {
                  if ($Log->told++ > 0) {
                     return;
                  }
                  $Log->ready = true;
                  try {
                     $Response->sleep(0.2);
                     $Log->outcomes[] = 'conn-ok';
                  }
                  catch (Throwable $Throwable) {
                     $Log->outcomes[] = $Throwable::class;
                  }
               };
               Emitter::$Instance->listen(Events::Connected, $Log->Told);
               $Database->fetch('SELECT 0');
               $Log->unwinding = true;
               $Response->sleep(30);

               return;
            }

            // ? DB-6: SQLite transact() after a postponed Eviction throws before BEGIN and commits 0 rows
            if ($case === 'sqlite_postponed') {
               $SQLite = new SQL([
                  'driver' => 'sqlite',
                  'database' => ':memory:',
                  'timeout' => 5.0,
                  'pool' => ['min' => 0, 'max' => 1],
               ]);
               $LocalDB = $Response->mount(new Database($SQLite), 'SQLite');
               $LocalDB->fetch('CREATE TABLE t (v TEXT)');
               $Log->Told = static function (Emission $Emission) use ($Log, $Response): void {
                  if ($Log->told++ > 0) {
                     return;
                  }
                  $Log->ready = true;
                  $Response->sleep(0.25);
                  $Log->outcomes[] = 'slept';
               };
               Emitter::$Instance->listen(Events::Executed, $Log->Told);
               $SQLite->await($SQLite->query('SELECT 0'));
               $Log->unwinding = true;
               try {
                  $LocalDB->transact(static function () use ($LocalDB): void {
                     $LocalDB->fetch("INSERT INTO t VALUES ('bad')");
                  });
               }
               catch (Eviction $Eviction) {
                  $Log->outcomes[] = $Eviction::class;
               }
               $rows = $LocalDB->fetch('SELECT COUNT(*) AS c FROM t')->rows;
               $Log->outcomes[] = 'rows:' . (string) ($rows[0]['c'] ?? '?');

               return;
            }

            // ? R2-SDB-1: postponed Eviction before manual $Tx->commit() must unwind without sending COMMIT
            if ($case === 'postponed_manual_commit') {
               $Tx = $Log->Database->begin();
               $Database->await($Tx->Operation);
               $Log->Told = static function (Emission $Emission) use ($Log, $Response): void {
                  if ($Log->told++ > 0) {
                     return;
                  }
                  $Log->ready = true;
                  $Response->sleep(0.25);
                  $Log->outcomes[] = 'slept';
               };
               Emitter::$Instance->listen(Events::Executed, $Log->Told);
               $Database->await($Tx->query('INSERT 1'));
               $Log->unwinding = true;
               $Commit = $Tx->commit();
               $Database->await($Commit);
               $Log->outcomes[] = 'committed';

               return;
            }

            // ? R2-SDB-1: postponed Eviction inside transact() before a second query must not send it
            if ($case === 'postponed_tx_pending') {
               $Database->transact(static function () use ($Database, $Log, $Response): void {
                  $Database->fetch('INSERT 1');
                  $Log->Told = static function (Emission $Emission) use ($Log, $Response): void {
                     if ($Log->told++ > 0) {
                        return;
                     }
                     $Log->ready = true;
                     $Response->sleep(0.25);
                     $Log->outcomes[] = 'slept';
                  };
                  Emitter::$Instance->listen(Events::Executed, $Log->Told);
                  $Database->fetch('SELECT 0');
                  $Log->unwinding = true;
                  $Database->fetch('INSERT 2');
                  $Log->outcomes[] = 'sent-second';
               });

               return;
            }

            // ? R2-SDB-2: shared Database resource across concurrent requests — Request A disconnect must NOT abandon Request B's tx
            if ($case === 'shared_db_peer') {
               $Log->SharedDB = new Database($Log->Database);
               $Shared = $Response->mount($Log->SharedDB, 'SharedDB');
               $Shared->transact(static function () use ($Shared): void {
                  $Shared->fetch('SELECT 0');
               });
               $park();

               return;
            }

            // ? Client leaves during ROLLBACK of failed transact() inside RuntimeException retry loop
            if ($case === 'rollback') {
               while ($Log->tries < 5) {
                  try {
                     $Database->transact(static function () use ($Log): void {
                        $Log->ready = true;

                        throw new RuntimeException('conflict');
                     });

                     break;
                  }
                  catch (RuntimeException) {
                     $Log->tries++;
                  }
               }

               return;
            }

            // ? Retried on RuntimeException: everything through what the work was
            //   handed, or made before the loop
            if ($case === 'surface') {
               $Entity = new #[Table('left')] class {
                  #[Key]
                  public null|int $id = null;
               };
               $Database->transact(static function (Transaction $Transaction, Database $Database) use ($Log, $Entity, $try): void {
                  $Repository = $Database->map($Entity::class);
                  $ask = static function (Operation $Operation) use ($Database): Operation {
                     $Database->await($Operation);

                     return $Operation->error === null ? $Operation : throw new RuntimeException($Operation->error);
                  };

                  // ? Bounded: without end is what this case is about
                  while ($Log->tries < 5_000) {
                     try {
                        try {
                           $Log->ready = true;
                           $ask($Transaction->query('SELECT 0 HOLD'));
                        }
                        finally {
                           $try(static fn (): Operation => $ask($Transaction->query('SELECT 1')));
                           $try(static fn (): Operation => $ask($Repository->fetch()));
                           $try(static fn (): Operation => $ask($Transaction->query('SELECT 2 HOLD')));
                        }

                        break;
                     }
                     catch (RuntimeException) {
                        $Log->tries++;
                     }
                  }
               });

               return;
            }

            // ? The transaction begins as its client leaves
            if ($case === 'begin') {
               $Log->ready = true;
               $Database->transact($park);

               return;
            }

            // ? The inner level caught what its client left behind
            if ($case === 'nested') {
               $Database->transact(static function (Transaction $Transaction, Database $Database) use ($park, $hold): void {
                  try {
                     $Database->transact(static function () use ($Database, $park, $hold): void {
                        $Database->fetch('INSERT 1');

                        try {
                           $park();
                        }
                        finally {
                           $hold();
                        }
                     });
                  }
                  catch (Throwable) {
                     // The outer level goes on.
                  }
               });

               return;
            }

            // ? Half of the work is written: what is between the halves is only
            //   logged when it fails, or fails by itself
            if ($case === 'half' || $case === 'throw') {
               $Database->transact(static function () use ($Database, $case, $park, $cached): void {
                  $Database->fetch('INSERT 1');

                  try {
                     try {
                        $park();
                     }
                     finally {
                        $cached();
                     }
                  }
                  catch (Throwable) {
                     $case === 'throw' && throw new LogicException('The cleanup failed.');
                  }
               });

               return;
            }

            // ? Retried whatever fails; or no transaction, and the only
            //   connection busy with the statement of another request
            if ($case === 'stubborn' || $case === 'busy') {
               $once = static function () use ($Log, $Response, $park, $hold): void {
                  try {
                     $Log->tries === 0 ? $park() : $Response->sleep(0.01);
                  }
                  finally {
                     $hold();
                  }
               };

               // ? Bounded: without end is what this case is about
               while ($Log->tries < 5_000) {
                  try {
                     $case === 'busy' ? $once() : $Database->transact($once);

                     break;
                  }
                  catch (Throwable) {
                     $Log->tries++;
                  }
               }

               return;
            }

            // ? A transaction that is not the work of transact()
            if ($case === 'manual') {
               $Transaction = $Log->Database->begin();
               $Database->await($Transaction->Operation);

               try {
                  $park();
               }
               finally {
                  $try(static fn (): Operation => $Database->await($Transaction->query('SELECT 1 HOLD')));
                  $try(static fn (): Operation => $Database->await($Transaction->commit()));
               }

               return;
            }

            // ? DB-8: manual Transaction with an in-flight statement under Eviction finishes it before finally runs
            if ($case === 'manual_inflight') {
               $Transaction = $Log->Database->begin();
               $Database->await($Transaction->Operation);

               try {
                  $Log->ready = true;
                  $Database->await($Transaction->query('SELECT 1 HOLD'));
               }
               finally {
                  $try(static fn (): Operation => $Database->await($Transaction->query('SELECT 2')));
                  $try(static fn (): Operation => $Database->await($Transaction->rollback()));
               }

               return;
            }

            // ? DB-5: inside transact(), manual $Transaction->commit() in finally is refused when client left during sleep()
            if ($case === 'tx_abandoned_commit') {
               $Database->transact(static function (Transaction $Transaction) use ($Database, $Log, $park): void {
                  $Database->fetch('INSERT 1');

                  try {
                     $park();
                  }
                  finally {
                     $Log->unwinding = true;
                     $Commit = $Database->await($Transaction->commit());
                     $Log->outcomes[] = $Commit->error;
                  }
               });

               return;
            }

            // ? DB-1: grace expiry with Eviction in flight and gc_disable() destroys Fiber by refcount and releases tx/pool
            if ($case === 'grace_tx_release') {
               $hasEvictions = class_exists(Evictions::class);
               $grace = $hasEvictions ? Evictions::$grace : 10;
               $gc = gc_enabled();

               try {
                  if ($hasEvictions) {
                     Evictions::$grace = 0.25;
                  }
                  gc_disable();
                  $Database->transact(static function () use ($Log, $Response, $park): void {
                     try {
                        $park();
                     }
                     finally {
                        $Log->outcomes[] = 'grace-finally';
                        $Log->unwinding = true;
                        $Response->sleep(30);
                     }
                  });
               }
               finally {
                  if ($hasEvictions) {
                     Evictions::$grace = $grace;
                  }
                  if ($gc && gc_enabled() === false) {
                     gc_enable();
                  }
               }

               return;
            }

            // ? DB-4: KV pipelined operations owned by evicted Fiber are all withdrawn so finally can run cleanly
            if ($case === 'kv_pipeline') {
               $KVDb = new KVDatabase($configure('redis', $cache));
               $KVLocal = $Response->mount(new KV($KVDb), 'KVLocal');
               $KVLocal->fetch('PING');
               $Op1 = $KVLocal->command('GET', ['HOLD']);
               $Op2 = $KVLocal->command('GET', ['HOLD2']);

               try {
                  $Log->ready = true;
                  $KVLocal->await($Op1);
               }
               finally {
                  $Log->outcomes[] = $Op2->state->name;
                  $try(static fn (): mixed => $KVLocal->fetch('SET', ['k', 'v']));
               }

               return;
            }

            // ? The request ends under work that is running, inside a transaction
            //   or not: its next wait tells
            if ($case === 'running' || $case === 'swallowed') {
               $cancel = static function () use ($Log, $Response, $hold, $cached, $case): void {
                  $Response->wait();
                  $Log->ready = true;
                  Cancellation::fetch(Fiber::getCurrent())?->cancel();

                  try {
                     $case === 'swallowed' ? $cached() : $hold();
                  }
                  catch (Throwable) {
                     $hold();
                  }
               };
               $case === 'swallowed' ? $Database->transact($cancel) : $cancel();

               return;
            }

            // ? The child answers, and its answer closes the connection
            if ($case === 'handoff') {
               $defer($Response, static function (Response $Response): void {
                  $Response(body: 'child');
               }, evict: true);
               $Log->ready = true;
               $try(static function () use ($Response, $Database): mixed {
                  $Response->wait();

                  return $Database->fetch('SELECT 1');
               });

               return;
            }

            // ? A wait of its own, and one of a finally
            if ($case === 'finally' || $case === 'KV') {
               try {
                  if ($case === 'KV') {
                     $park();
                  }
                  // ? A socket that is never ready: the wait does not return
                  else {
                     $Log->ready = true;
                     $Response->wait(Readiness::read($Log->Never[0], microtime(true) + 30));
                     $Log->outcomes[] = 'returned';
                  }
               }
               finally {
                  $case === 'KV' ? $cached() : $hold();
               }

               return;
            }

            // ? Destroyed: at once, or once its grace window is over (including
            //   `endless_wait` parked in `wait(Readiness)` with GC disabled)
            $budget = TCP_Server_CLI::$maxWorkerPendingBytes;
            $hasEvictions = class_exists(Evictions::class);
            $grace = $hasEvictions ? Evictions::$grace : 10;
            $gc = gc_enabled();

            try {
               if ($case === 'crowd') {
                  TCP_Server_CLI::$maxWorkerPendingBytes = 65_536;
               }
               if ($hasEvictions && ($case === 'endless' || $case === 'endless_wait')) {
                  Evictions::$grace = 0.3;
               }
               if ($case === 'endless_wait') {
                  gc_disable();
               }

               while (true) {
                  try {
                     $Log->ready = true;
                     if ($case === 'raw') {
                        Fiber::suspend();
                     }
                     else if ($case === 'endless_wait') {
                        $Response->wait(Readiness::read($Log->Never[0], microtime(true) + 30));
                     }
                     else {
                        $Response->sleep(0.02);
                     }
                  }
                  catch (Eviction) {
                     $Log->outcomes[] = Eviction::class;
                  }
               }
            }
            finally {
               TCP_Server_CLI::$maxWorkerPendingBytes = $budget;
               if ($hasEvictions) {
                  Evictions::$grace = $grace;
               }
               if ($gc && gc_enabled() === false) {
                  gc_enable();
               }
               $Log->unwinding = true;
               $case === 'endless' && $Database->fetch('SELECT 1');
               $Log->outcomes[] = 'destroyed';
               // ! Thrown in a Fiber that is destroyed
               throw new LogicException('The cleanup failed.');
            }
         };

         $Runner = static function (Response $Response) use ($Log, $Work): void {
            try {
               $Work($Response);
            }
            catch (Throwable $Throwable) {
               $Log->thrown = $Throwable::class;
               $Log->previous = $Throwable->getPrevious() !== null ? $Throwable->getPrevious()::class : null;

               throw $Throwable;
            }
            finally {
               $Log->unwinding = true;
               $Log->over = true;
            }
         };

         // @ Test default opt-in OFF, server-wide opt-in ON, and per-call override
         if ($case === 'default_off') {
            return $Response->defer($Runner);
         }
         if ($case === 'config_on' || $case === 'config_override') {
            if (property_exists(Response::class, 'deferredEviction')) {
               $saved = Response::$deferredEviction;
               Response::$deferredEviction = true;
               try {
                  return $case === 'config_override'
                     ? $defer($Response, $Runner, evict: false)
                     : $Response->defer($Runner);
               }
               finally {
                  Response::$deferredEviction = $saved;
               }
            }

            return $Response->defer($Runner);
         }
         if (
            $case === 'rsrc24_off_pause'
            || $case === 'rsrc24_off_wait'
            || $case === 'rsrc25_off_tx'
            || $case === 'off_db_cleanup'
            || $case === 'off_compat_loops'
         ) {
            return $defer($Response, $Runner, evict: false);
         }

         return $defer(
            $Response,
            $Runner,
            timeout: $case === 'short_budget' ? 0.25 : 0,
            evict: true
         );
      }, GET);
      yield $Router->route('/left/other', static function (Request $Request, Response $Response) use ($Log, $defer) {
         return $defer($Response, static function (Response $Response) use ($Log): void {
            $Database = $Response->mount(new Database($Log->Database), 'Database');
            $Operation = $Log->Database->advance($Log->Database->query('SELECT 0 HOLD'));
            $Log->other = true;
            $Response(body: $Database->await($Operation)->error ?? 'other');
         }, evict: true);
      }, GET);
      yield $Router->route('/left/shared_other', static function (Request $Request, Response $Response) use ($Log, $defer) {
         return $defer($Response, static function (Response $Response) use ($Log): void {
            $Shared = $Response->mount($Log->SharedDB, 'SharedDB');
            $Shared->transact(static function () use ($Shared, $Log, $Response): void {
               $Shared->fetch('INSERT 1');
               $Log->other = true;
               $Response->sleep(0.25);
            });
            $Response(body: 'shared-ok');
         }, evict: true);
      }, GET);
      yield $Router->route('/left/state', static function (Request $Request, Response $Response) use ($Log) {
         $Pool = $Log->Database->Pool;

         return $Response->JSON->send([
            'ready' => $Log->ready,
            'other' => $Log->other,
            'unwinding' => $Log->unwinding,
            'ended' => $Log->over && count($Pool->busy) === 0,
            'outcomes' => $Log->outcomes,
            'thrown' => $Log->thrown,
            'previous' => $Log->previous,
            'tries' => $Log->tries,
            'told' => $Log->told,
            'statements' => $Log->statements,
            'connections' => [count($Pool->idle), count($Pool->busy), $Pool->created],
            'pending' => count($Pool->pending),
            // ! Parent-control tolerant: returns 0 when Evictions does not exist
            'counted' => class_exists(Evictions::class) ? Evictions::count() : 0,
         ]);
      }, GET);
      yield $Router->route('/left/end', static function (Request $Request, Response $Response) use ($reset) {
         $reset();

         return $Response(body: 'end');
      }, GET);
      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe, $cases): Generator {
      $evidence = json_encode([$Probe->error, $Probe->during, $Probe->after, $Probe->next, $Probe->boundary]);

      yield new Assertion(
         description: 'Every case ran',
         fallback: "A case failed to run: {$evidence}"
      )
         ->expect([$Probe->error, array_keys($Probe->after)])
         ->to->be(['', $cases])
         ->assert();

      // ! What each case had got when the worker first answered another request,
      //   its work waiting for a statement that is held
      $waiting = [
         'finally' => [], 'statement' => [], 'KV' => [], 'listener' => [], 'told' => ['slept'], 'nested' => [], 'half' => [],
         'throw' => [], 'stubborn' => [], 'busy' => [], 'manual' => [], 'config_on' => [],
         'running' => [Eviction::class], 'swallowed' => [Eviction::class],
      ];

      foreach ($waiting as $case => $outcomes) {
         yield new Assertion(
            description: "{$case}: the worker answers others while the work of a client that left still waits",
            fallback: "The wait held the worker: {$evidence}"
         )
            ->expect([$Probe->during[$case]['unwinding'] ?? null, $Probe->during[$case]['outcomes'] ?? null])
            ->to->be([true, $outcomes])
            ->assert();
      }

      $ended = [
         'outcomes' => ['answered'],
         'thrown' => Eviction::class,
         'previous' => null,
         'tries' => 0,
         'told' => 0,
         'statements' => [],
         'connections' => [1, 0, 1],
         'pending' => 0,
         'counted' => 0,
      ];
      $expected = [
         'finally' => ['What a finally awaits is answered, then the Eviction goes on', []],
         'statement' => ['So is a group, behind the statement that was withdrawn', ['outcomes' => [null]]],
         'KV' => ['So is a command', ['connections' => [0, 0, 0]]],
         'kv_pipeline' => [
            'DB-4: pipelined KV commands owned by an evicted Fiber are withdrawn so finally can issue new commands',
            ['outcomes' => ['Failed', 'answered'], 'connections' => [0, 0, 0]],
         ],
         'listener' => ['A listener told of the withdrawn statement gets its answer', ['told' => 1]],
         'told' => [
            'A listener that was waiting is not cut, nor its pause: the work is told at its own next wait',
            ['told' => 2, 'outcomes' => ['slept', 'answered', 'went on']],
         ],
         'told_tx' => [
            'A postponed Eviction checked at transact() entry throws before BEGIN without leaking its connection',
            ['told' => 1, 'outcomes' => ['slept', 'went on'], 'statements' => []],
         ],
         'connected' => [
            'TD-08: an awaiting Connected listener (interject) finishes before Eviction reaches the work',
            ['told' => 1, 'outcomes' => ['conn-ok']],
         ],
         'sqlite_postponed' => [
            'DB-6: SQLite transact() after a postponed Eviction throws before BEGIN and commits zero rows',
            ['told' => 2, 'thrown' => null, 'outcomes' => ['slept', Eviction::class, 'rows:0'], 'connections' => [0, 0, 0]],
         ],
         'postponed_manual_commit' => [
            'R2-SDB-1: postponed Eviction before manual $Tx->commit() throws without sending COMMIT to the wire',
            ['told' => 1, 'outcomes' => ['slept'], 'statements' => ['BEGIN', 'INSERT'], 'connections' => [0, 0, 0]],
         ],
         'postponed_tx_pending' => [
            'R2-SDB-1: postponed Eviction inside transact() throws before sending the next Pending query',
            ['told' => 2, 'outcomes' => ['slept'], 'statements' => ['BEGIN', 'INSERT', 'ROLLBACK']],
         ],
         'shared_db_peer' => [
            'R2-SDB-2: Request A disconnecting on a shared Database resource does not abandon Request B\'s live transaction',
            ['outcomes' => [], 'statements' => ['BEGIN', 'COMMIT', 'BEGIN', 'INSERT', 'COMMIT'], 'answered' => 'shared-ok'],
         ],
         'surface' => [
            'A Transaction handed to the work, and a Repository made before, still serve its finally: a loop that retries on RuntimeException ends',
            ['outcomes' => [null, null, null], 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'begin' => [
            'A transaction still beginning is ended on its own session, which stays',
            ['outcomes' => [], 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'rollback' => [
            'A client leaving during ROLLBACK propagates Eviction with the original failure as previous and stops the retry loop',
            ['outcomes' => [], 'previous' => RuntimeException::class, 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'nested' => [
            'What an inner level left half done is not committed by the outer one that caught it',
            ['statements' => ['BEGIN', 'SAVEPOINT', 'INSERT', 'ROLLBACK']],
         ],
         'half' => [
            'Nor is the work that caught the Eviction and went on',
            ['connections' => [1, 0, 1], 'statements' => ['BEGIN', 'INSERT', 'ROLLBACK']],
         ],
         'throw' => [
            'Work that fails by itself then gives its session back too',
            ['thrown' => LogicException::class, 'statements' => ['BEGIN', 'INSERT', 'ROLLBACK']],
         ],
         'stubborn' => [
            'A loop that retries whatever fails takes the work up once more, whole, and ends',
            ['thrown' => null, 'tries' => 1, 'outcomes' => ['answered', 'answered'], 'statements' => ['BEGIN', 'ROLLBACK', 'BEGIN', 'COMMIT']],
         ],
         'busy' => [
            'So does one whose only connection serves another request, which gets its answer',
            ['thrown' => null, 'tries' => 1, 'outcomes' => ['answered', 'answered'], 'answered' => 'other'],
         ],
         'manual' => [
            'A transaction opened by hand is ended by the finally of the work, on its own session',
            ['outcomes' => [null, null], 'statements' => ['BEGIN', 'COMMIT']],
         ],
         'manual_inflight' => [
            'DB-8: a manual Transaction in-flight statement finishes before finally runs and rolls back cleanly',
            ['outcomes' => [null, null], 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'tx_abandoned_commit' => [
            'DB-5: manual $Transaction->commit() inside transact() finally is refused once the client left',
            ['outcomes' => ['SQL transaction was abandoned: it can only be rolled back.'], 'statements' => ['BEGIN', 'INSERT', 'ROLLBACK']],
         ],
         'grace_tx_release' => [
            'DB-1: grace expiry with Eviction pinned in finally FAST_CALL slot and gc_disable() destroys Fiber by refcount and frees the transaction',
            ['thrown' => null, 'outcomes' => ['grace-finally'], 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'running' => [
            'Work that was running when its request ended is told at its next wait, and may still wait',
            ['thrown' => null, 'outcomes' => [Eviction::class, 'answered']],
         ],
         'swallowed' => [
            'Inside transact() too, which commits none of it',
            ['outcomes' => [Eviction::class, 'answered'], 'statements' => ['BEGIN', 'ROLLBACK']],
         ],
         'short_budget' => [
            'A short defer(timeout:) budget does not cut the 10 s eviction grace for finally awaits',
            ['outcomes' => ['slept', 'answered']],
         ],
         'default_off' => [
            'With eviction off by default (D30), catch (Throwable) never runs when the client leaves',
            ['thrown' => null, 'outcomes' => ['finally'], 'connections' => [0, 0, 0]],
         ],
         'config_on' => [
            'Server-wide Response::$deferredEviction enables Eviction without per-call evict:',
            [],
         ],
         'config_override' => [
            'Per-call defer(..., evict: false) overrides server-wide Response::$deferredEviction',
            ['thrown' => null, 'outcomes' => ['finally'], 'connections' => [0, 0, 0]],
         ],
         'off_db_cleanup' => [
            'TD-06: Scheduling resource bridge bypasses REFUSALS cap so >256 synchronous DB fetches in evict: false finally succeed',
            ['thrown' => null, 'outcomes' => ['done-270']],
         ],
         'off_compat_loops' => [
            'F-CS-3: >REFUSALS sleep(0) and 20-iteration wait/sleep loops in evict: false finally complete without throwing',
            ['thrown' => null, 'outcomes' => ['wait:20', 'sleep0:270', 'sleep:20'], 'connections' => [0, 0, 0]],
         ],
         'rsrc25_off_tx' => [
            'RSRC-25: with eviction off, transact() rolls back instead of committing when cleanup throws and is caught',
            ['thrown' => RuntimeException::class, 'outcomes' => ['caught-cleanup'], 'statements' => ['BEGIN', 'INSERT', 'ROLLBACK']],
         ],
         'handoff' => ['Work that handed off is not told: its child answered', ['thrown' => null]],
         'endless' => [
            'Work that never ends is destroyed when Evictions::$grace is over: its finally runs and waits',
            ['thrown' => LogicException::class, 'outcomes' => [Eviction::class, 'destroyed']],
         ],
         'endless_wait' => [
            'Work parked in wait(Readiness) with GC disabled is destroyed by refcount when grace ends',
            ['thrown' => LogicException::class, 'outcomes' => [Eviction::class, 'destroyed'], 'connections' => [0, 0, 0]],
         ],
         'raw' => [
            'Work parked by itself is destroyed at once',
            ['thrown' => LogicException::class, 'outcomes' => ['destroyed'], 'connections' => [0, 0, 0]],
         ],
         'crowd' => [
            'So is work the worker memory budget cannot take',
            ['thrown' => LogicException::class, 'outcomes' => ['destroyed'], 'connections' => [0, 0, 0]],
         ],
      ];

      foreach ($expected as $case => [$description, $more]) {
         $after = $Probe->after[$case] ?? [];
         unset($after['ready'], $after['other'], $after['unwinding'], $after['ended']);

         yield new Assertion(
            description: "{$case}: {$description}",
            fallback: "Unexpected end of {$case}: {$evidence}"
         )
            ->expect($after)
            ->to->be([...$ended, ...$more])
            ->assert();
      }

      // @ RSRC-24 (opt-in OFF): bounded retry loops end cleanly instead of spinning
      foreach (['rsrc24_off_pause', 'rsrc24_off_wait'] as $case) {
         $after = $Probe->after[$case] ?? [];

         yield new Assertion(
            description: "{$case}: RSRC-24 retry loop with eviction off ends via direct wait/sleep refusal cap",
            fallback: "Retry loop did not end cleanly: {$evidence}"
         )
            ->expect([
               $after['thrown'] ?? null,
               ($after['tries'] ?? 9999) > 0 && ($after['tries'] ?? 9999) <= 260,
               $after['counted'] ?? -1,
            ])
            ->to->be([Eviction::class, true, 0])
            ->assert();
      }

      yield new Assertion(
         description: 'The next deferral does not get the Fiber of a destroyed one',
         fallback: "The next deferral failed: {$evidence}"
      )
         ->expect([$Probe->next['code'] ?? null, $Probe->next['body'] ?? null])
         ->to->be([200, 'pong'])
         ->assert();

      yield new Assertion(
         description: 'A boundary whose recover() waits when the client leaves never consults outer boundaries',
         fallback: "Outer boundary ran after client left: {$evidence}"
      )
         ->expect($Probe->boundary)
         ->to->be(['inner' => 1, 'outer' => 0, 'counted' => 0])
         ->assert();
   })
);
