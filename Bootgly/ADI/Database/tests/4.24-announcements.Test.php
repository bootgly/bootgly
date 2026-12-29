<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function escapeshellarg;
use function extension_loaded;
use function fclose;
use function json_encode;
use function shell_exec;
use function str_contains;
use function stream_socket_pair;
use Fiber;
use RuntimeException;
use WeakReference;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Events;


/**
 * The end of an operation is told to its awaiter and to the listeners at once, or — while a pool
 * call runs — when the outermost one ends: awaiters first, then events, in the order they came.
 */
return new Test(
   description: 'Announcements: what a pool call finishes is announced when the outermost call ends',
   test: function () {
      $told = [];
      $Do = null;
      $Handler = static function ($Emission) use (&$told, &$Do): void {
         $told[] = $Emission->payload[0];
         $Do !== null && $Do($Emission->payload[0]);
      };
      Emitter::$Instance->listen(Events::Executed, $Handler);
      $Waker = static function (object $Operation) use (&$told): void {
         $told[] = $Operation->name;
      };
      $wake = static fn (string $name) => Announcements::wake($Waker, (object) ['name' => $name]);
      $emit = static fn (string $name) => Announcements::emit(Events::Executed, $name);

      try {
         // # No pool call runs
         $wake('awaiter');
         $emit('event');
         yield assert(
            assertion: $told === ['awaiter', 'event'] && Announcements::$waiting === false,
            description: 'Outside a pool call both are told at once: ' . json_encode($told)
         );

         // # One runs
         $told = [];
         Announcements::$held++;
         $emit('event 1');
         $wake('awaiter 1');
         $emit('event 2');
         $wake('awaiter 2');
         $silent = $told === [] && Announcements::$waiting;
         Announcements::$held--;
         Announcements::deliver();
         yield assert(
            assertion: $silent
               && $told === ['awaiter 1', 'awaiter 2', 'event 1', 'event 2']
               && Announcements::$waiting === false,
            description: 'Inside one they wait, then awaiters are told first, each in order: ' . json_encode($told)
         );

         // # Delivered once
         $told = [];
         Announcements::deliver();
         yield assert(
            assertion: $told === [],
            description: 'Nothing is told twice: ' . json_encode($told)
         );

         // # A listener whose own call delivers: only what that call finished
         $told = [];
         $Do = static function (string $name) use ($emit, &$told): void {
            if ($name !== 'outer 1') {
               return;
            }
            Announcements::$held++;
            $emit('inner');
            Announcements::$held--;
            Announcements::deliver();
            $told[] = 'outer 1 ends';
         };
         Announcements::$held++;
         $emit('outer 1');
         $emit('outer 2');
         Announcements::$held--;
         Announcements::deliver();
         $Do = null;
         yield assert(
            assertion: $told === ['outer 1', 'inner', 'outer 1 ends', 'outer 2'] && Announcements::$waiting === false,
            description: 'A listener that delivers leaves the rest to the delivery it runs in: ' . json_encode($told)
         );

         // # An awaiter that throws
         $told = [];
         Announcements::$held++;
         Announcements::wake(static fn () => throw new RuntimeException('The awaiter failed.'), (object) []);
         $wake('awaiter');
         $emit('event');
         Announcements::$held--;
         $thrown = null;
         try {
            Announcements::deliver();
         }
         catch (RuntimeException $Exception) {
            $thrown = $Exception->getMessage();
         }
         $kept = $told === [] && Announcements::$waiting;
         Announcements::deliver();
         yield assert(
            assertion: $thrown === 'The awaiter failed.'
               && $kept
               && $told === ['awaiter', 'event']
               && Announcements::$waiting === false,
            description: 'What an awaiter that throws held back is told by the next delivery: ' . json_encode([$thrown, $kept, $told])
         );

         // # A listener whose Fiber is destroyed while suspended; more came meanwhile. Here and below the
         //   Fiber is gone once nobody holds it, with no garbage collection
         $told = [];
         $Do = static fn (string $name) => $name === 'event 1' ? Fiber::suspend() : null;
         Announcements::$held++;
         $emit('event 1');
         $emit('event 2');
         Announcements::$held--;
         $Fiber = new Fiber(Announcements::deliver(...));
         $Fiber->start();
         Announcements::$held++;
         $emit('event 3');
         Announcements::$held--;
         unset($Fiber);
         $kept = $told === ['event 1'] && Announcements::$waiting;
         Announcements::deliver();
         $Do = null;
         yield assert(
            assertion: $kept && $told === ['event 1', 'event 2', 'event 3'] && Announcements::$waiting === false,
            description: 'What a destroyed Fiber held back is told by the next delivery, in order: ' . json_encode([$kept, $told])
         );

         // # The destroyed Fiber runs a pool call as it unwinds: who waits for what that call ended
         //   wakes there — nothing else would wake it — but no event is told in it, where no listener
         //   could suspend: the next delivery made elsewhere tells them
         $told = [];
         $Do = static fn (string $name) => $name === 'event 1' ? Fiber::suspend() : null;
         Announcements::$held++;
         $emit('event 1');
         $emit('event 2');
         Announcements::$held--;
         $Fiber = new Fiber(static function () use ($emit, $wake): void {
            try {
               Announcements::deliver();
            }
            finally {
               Announcements::$held++;
               $emit('event 3');
               $wake('awaiter');
               Announcements::$held--;
               Announcements::deliver();
            }
         });
         $Fiber->start();
         unset($Fiber);
         $kept = $told === ['event 1', 'awaiter'] && Announcements::$waiting;
         Announcements::deliver();
         $Do = null;
         yield assert(
            assertion: $kept
               && $told === ['event 1', 'awaiter', 'event 2', 'event 3']
               && Announcements::$waiting === false,
            description: 'Only awaiters are told in a Fiber being destroyed: ' . json_encode([$kept, $told])
         );

         // # A listener told at once, in the middle of a pool call, counts apart: it prepares a session
         $checks = [];
         $Do = static function (string $name) use (&$checks): void {
            $checks[] = [Announcements::check(), Announcements::check(true)];

            if ($name === 'event') {
               new Fiber(static fn () => Announcements::interject(Events::Executed, 'in another Fiber'))->start();
            }
         };
         Announcements::interject(Events::Executed, 'at once');
         Announcements::$held++;
         $emit('event');
         Announcements::$held--;
         Announcements::deliver();
         $Do = null;
         $checks[] = [Announcements::check(), Announcements::check(true)];
         yield assert(
            assertion: $checks === [[false, true], [true, true], [false, true], [false, false]],
            description: 'Whether a listener runs, and which: ' . json_encode($checks)
         );

         // # A query that ends where it is placed (SQLite), told inside it: the Fiber its listener
         //   suspends is gone once nobody holds it, with no garbage collection
         if (extension_loaded('sqlite3')) {
            $Lite = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
            $Do = static fn () => Fiber::suspend();
            $Fiber = new Fiber(static function () use ($Lite): void {
               $Lite->query(new Query('SELECT 1', []));
            });
            $Fiber->start();
            $parked = $Fiber->isSuspended();
            $Reference = WeakReference::create($Fiber);
            unset($Fiber);
            $Do = null;
            yield assert(
               assertion: $parked && $Reference->get() === null,
               description: 'A query keeps no Fiber its listener suspends: ' . json_encode([$parked, $Reference->get() === null])
            );
            Announcements::deliver();
         }

         // # One where an awaiter threw goes on, and is told
         $told = [];
         $Fiber = new Fiber(static function () use ($emit): void {
            Announcements::$held++;
            Announcements::wake(static fn () => throw new RuntimeException('The awaiter failed.'), (object) []);
            Announcements::$held--;
            try {
               Announcements::deliver();
            }
            catch (RuntimeException) {
               Announcements::$held++;
               $emit('event');
               Announcements::$held--;
               Announcements::deliver();
            }
         });
         $Fiber->start();
         yield assert(
            assertion: $told === ['event'] && Announcements::$waiting === false,
            description: 'A Fiber whose awaiter threw is still told: ' . json_encode($told)
         );

         // # Whether the running code is being told: in that context only
         $inside = [];
         $Do = static function () use (&$inside): void {
            $inside[] = Announcements::check();
            $Other = new Fiber(static function () use (&$inside): void {
               $inside[] = Announcements::check();
            });
            $Other->start();
         };
         Announcements::$held++;
         Announcements::wake(static function () use (&$inside): void {
            $inside[] = Announcements::check();
         }, (object) []);
         $emit('event');
         $inside[] = Announcements::check();
         Announcements::$held--;
         Announcements::deliver();
         $inside[] = Announcements::check();
         // ! A listener suspended in a Fiber leaves the others, and the main code, out of it
         $Do = static function () use (&$inside): void {
            Fiber::suspend();
            $inside[] = Announcements::check();
         };
         Announcements::$held++;
         $emit('event');
         Announcements::$held--;
         $Fiber = new Fiber(Announcements::deliver(...));
         $Fiber->start();
         $inside[] = Announcements::check();
         $Fiber->resume();
         $Do = null;
         yield assert(
            assertion: $inside === [false, true, true, false, false, false, true],
            description: 'Only an awaiter or a listener being told is inside a delivery: ' . json_encode($inside)
         );

         // ! One whose own pool call delivered is still a listener
         $inside = [];
         $Do = static function (string $name) use ($emit, &$inside): void {
            if ($name === 'own') {
               return;
            }
            Announcements::$held++;
            $emit('own');
            Announcements::$held--;
            Announcements::deliver();
            $inside[] = Announcements::check();
         };
         Announcements::$held++;
         $emit('event');
         Announcements::$held--;
         Announcements::deliver();
         $Do = null;
         $inside[] = Announcements::check();
         yield assert(
            assertion: $inside === [true, false],
            description: 'A listener whose own call delivered is still inside its delivery: ' . json_encode($inside)
         );

         // # An event told at once although a pool call runs: no call runs for its listener, and what
         //   waited goes on waiting, whether the listener returns, throws or never comes back
         foreach (['returns', 'throws', 'suspends', 'is destroyed'] as $how) {
            $told = [];
            $during = null;
            $Do = static function (string $name) use ($how, $emit, $wake, &$during): void {
               if ($name !== 'connected') {
                  return;
               }
               $during = [Announcements::$held, Announcements::$waiting];
               // @ What a call of the listener's own finishes is told to it, alone
               Announcements::$held++;
               $emit('own');
               Announcements::$held--;
               Announcements::deliver();
               // @ What it leaves behind goes after what waited
               if ($how === 'returns') {
                  Announcements::$held++;
                  $emit('left');
                  $wake('left awaiter');
                  Announcements::$held--;
               }
               match ($how) {
                  'returns' => null,
                  'throws' => throw new RuntimeException('The listener failed.'),
                  default => Fiber::suspend()
               };
            };
            Announcements::$held = 2;
            $wake('awaiter');
            $emit('event 1');
            $Fiber = new Fiber(static function () use ($how): void {
               try {
                  Announcements::interject(Events::Connected, 'connected');
               }
               finally {
                  // @ The Fiber being destroyed ends its pool call too: only awaiters are told in it
                  if ($how === 'is destroyed') {
                     Announcements::deliver();
                  }
               }
            });
            Emitter::$Instance->listen(Events::Connected, $Handler);
            $thrown = null;
            $meanwhile = null;
            try {
               $Fiber->start();
               if ($Fiber->isSuspended()) {
                  $meanwhile = Announcements::$held;
                  $how === 'suspends' && $Fiber->resume();
               }
            }
            catch (RuntimeException $Exception) {
               $thrown = $Exception->getMessage();
            }
            finally {
               unset($Fiber);
               Emitter::$Instance->forget(Events::Connected, $Handler);
            }
            $after = [Announcements::$held, Announcements::$waiting];
            $emit('event 2');
            $silent = $told === ($how === 'is destroyed' ? ['connected', 'own', 'awaiter'] : ['connected', 'own']);
            Announcements::$held = 0;
            Announcements::deliver();
            $Do = null;
            $state = json_encode([$during, $meanwhile, $thrown, $silent, $after, $told]);
            yield assert(
               assertion: $during === [0, false]
                  && $meanwhile === ($how === 'suspends' || $how === 'is destroyed' ? 0 : null)
                  && $thrown === null
                  && $silent
                  && $after === [2, true]
                  && $told === ($how === 'returns'
                     ? ['connected', 'own', 'awaiter', 'left awaiter', 'event 1', 'left', 'event 2']
                     : ['connected', 'own', 'awaiter', 'event 1', 'event 2']),
               description: "An event told at once leaves the pool call as it was, when its listener {$how}: {$state}"
            );
         }

         // # The same while awaiters are being told, or after one threw: those not told yet still are,
         //   each once — an awaiter may ask a pool on the spot, and that call open a session. What a
         //   call of the listener's own leaves goes after them
         Emitter::$Instance->listen(Events::Connected, $Handler);
         $Fail = static fn () => throw new RuntimeException('The awaiter failed.');
         $Do = static function (string $name) use ($wake, $Fail): void {
            Announcements::$held++;
            Announcements::wake($Fail, (object) []);
            $wake('own');
            Announcements::$held--;
            try {
               Announcements::deliver();
            }
            catch (RuntimeException) {
               return;
            }
         };
         try {
            foreach (['asks', 'throws'] as $how) {
               $told = [];
               $Connect = static function (): void {
                  Announcements::$held++;
                  Announcements::interject(Events::Connected, 'connected');
                  Announcements::$held--;
               };
               Announcements::$held++;
               $wake('awaiter 1');
               Announcements::wake($how === 'asks' ? $Connect : $Fail, (object) []);
               $wake('awaiter 2');
               $wake('awaiter 3');
               Announcements::$held--;
               try {
                  Announcements::deliver();
               }
               catch (RuntimeException) {
                  $Connect();
                  Announcements::deliver();
               }
               yield assert(
                  assertion: $told === ['awaiter 1', 'connected', 'awaiter 2', 'awaiter 3', 'own'] && Announcements::$waiting === false,
                  description: "An event told at once among awaiters loses none of them, when one {$how}: " . json_encode($told)
               );
            }

            // # One of a kind that waited alone is still known to wait
            $Do = null;
            foreach (['awaiter' => $wake, 'event' => $emit] as $kind => $Tell) {
               $told = [];
               Announcements::$held++;
               $Tell($kind);
               Announcements::interject(Events::Connected, 'connected');
               Announcements::$held--;
               $waiting = Announcements::$waiting;
               Announcements::deliver();
               yield assert(
                  assertion: $waiting && $told === ['connected', $kind],
                  description: "One {$kind} alone waits on after an event told at once: " . json_encode([$waiting, $told])
               );
            }

            // # Its Fiber is destroyed inside another pool call, which still runs after that
            $Do = static fn () => Fiber::suspend();
            $Fiber = new Fiber(static function (): void {
               Announcements::$held++;
               try {
                  Announcements::interject(Events::Connected, 'connected');
               }
               finally {
                  Announcements::$held--;
               }
            });
            $Fiber->start();
            Announcements::$held++;
            unset($Fiber);
            $inside = Announcements::$held;
            Announcements::$held--;
            $Do = null;
            yield assert(
               assertion: $inside === 1 && Announcements::$held === 0,
               description: 'A Fiber destroyed inside another pool call leaves its count alone: ' . json_encode([$inside, Announcements::$held])
            );
         }
         finally {
            Announcements::$held = 0;
            Emitter::$Instance->forget(Events::Connected, $Handler);
         }

         // # A driver that throws out of a pool call. The count is of the whole process: left above
         //   zero, nobody would be told of anything any more
         foreach (['prepare', 'prepare, detach', 'advance', 'cancel', 'detach', 'detach, serving'] as $method) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            [$client, $server] = $pair !== false ? $pair : throw new RuntimeException('No socket pair.');
            $Database = new SQL(['timeout' => 30.0, 'pool' => ['min' => 0, 'max' => 1]]);
            $Database->Connection->attach($client);
            $Driver = new class ($Database->Config, $Database->Connection) extends Driver {
               public string $broken = '';

               private function fail (string $method): void
               {
                  str_contains($this->broken, $method) && throw new RuntimeException("The driver failed: {$method}.");
               }
               public function prepare (Operation $Operation): Operation
               {
                  $this->fail('prepare');
                  $Operation->state = OperationStates::Reading;

                  return $Operation;
               }
               public function advance (Operation $Operation): Operation
               {
                  $this->fail('advance');

                  return $Operation;
               }
               public function cancel (Operation $Operation): Operation
               {
                  $this->fail('cancel');

                  return $Operation;
               }
               public function detach (Operation $Operation): void
               {
                  $this->fail('detach');
               }
            };
            $Database->Connection->bind($Driver);
            $Pool = $Database->Pool;
            $Operation = new SQL\Operation(null, 'SELECT 1', timeout: 30.0);
            $serving = $method === 'detach, serving';
            $Driver->broken = $serving ? 'detach' : $method;
            $thrown = null;
            try {
               if ($serving) {
                  // ! Left by another call: its awaiter interrupts this one, which gives back what it served
                  Announcements::$held++;
                  Announcements::wake(static fn () => throw new RuntimeException('The awaiter failed.'), (object) []);
                  Announcements::$held--;
               }
               $Pool->assign($Operation);
               match ($method) {
                  'advance' => $Pool->advance($Operation),
                  'cancel' => $Pool->cancel($Operation),
                  default => $Pool->withdraw($Operation)
               };
            }
            catch (RuntimeException $Exception) {
               $thrown = $Exception->getMessage();
            }
            $held = Announcements::$held;
            $told = [];
            $emit('next');
            // ! The operation is taken back once it could not be placed, and that may throw too
            $last = $method === 'prepare, detach' ? 'detach' : $Driver->broken;
            yield assert(
               assertion: $thrown === "The driver failed: {$last}." && $held === 0 && $told === ['next'],
               description: "The next event is told after a driver throws, {$method}: " . json_encode([$thrown, $held, $told])
            );
            Announcements::$held = 0;
            Announcements::deliver();
            $Database->Connection->disconnect();
            fclose($server);
         }

         // # exit() inside a pool call, in a signal handler for one, runs no `finally`: what waited is
         //   told at shutdown, and the shutdown functions of the application are heard
         foreach (['before' => 'waited first shutdown ', 'only an awaiter' => 'awaiter ', 'during' => 'first shutdown '] as $when => $expected) {
            $script = <<<'PHP'
               spl_autoload_register(static function (string $class): void {
                  require $GLOBALS['argv'][1] . '/' . strtr($class, '\\', '/') . '.php';
               });
               use Bootgly\ABI\Events\Emitter;
               use Bootgly\ADI\Database\Announcements;
               use Bootgly\ADI\Databases\SQL\Events;
               Emitter::$Instance->listen(Events::Failed, static function ($Emission): void {
                  echo $Emission->payload[0], ' ';
               });
               $Emit = static function (string $name): void {
                  Announcements::$held++;
                  Announcements::emit(Events::Failed, $name);
                  if (--Announcements::$held === 0) {
                     Announcements::deliver();
                  }
               };
               $argv[2] === 'only an awaiter' || register_shutdown_function(static function () use ($Emit): void {
                  register_shutdown_function(static fn () => $Emit('shutdown'));
                  $Emit('first');
               });
               Announcements::$held++;
               match ($argv[2]) {
                  'before' => Announcements::emit(Events::Failed, 'waited'),
                  'only an awaiter' => Announcements::wake(static function (): void { echo 'awaiter '; }, new stdClass),
                  default => null
               };
               exit(0);
               PHP;
            $command = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file= -d display_errors=1 -r ' . escapeshellarg($script)
               . ' -- ' . escapeshellarg(BOOTGLY_ROOT_BASE) . ' ' . escapeshellarg($when) . ' 2>&1';
            $output = (string) shell_exec($command);
            yield assert(
               assertion: $output === $expected,
               description: "A pool call ended by exit() silences nobody, first held {$when}: " . json_encode($output)
            );
         }
      }
      finally {
         Emitter::$Instance->forget(Events::Executed, $Handler);
      }
   }
);
