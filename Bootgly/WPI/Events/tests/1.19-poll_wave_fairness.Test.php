<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events\Tests;


use const STREAM_CLIENT_ASYNC_CONNECT;
use const STREAM_CLIENT_CONNECT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function class_exists;
use function fclose;
use function fread;
use function fwrite;
use function getenv;
use function hrtime;
use function implode;
use function ini_get;
use function ini_set;
use function is_resource;
use function json_encode;
use function microtime;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function usleep;
use Fiber;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Io\Poll\Context;


/**
 * H-HSC-38 — `Poll::loop()` wave fairness & contracts:
 * (1) Fast (> 256) multi-listener wave dispatches listeners before client reads
 *     and accrues `$overloadNS === 0` (verified BEFORE `destroy()`);
 * (2) Slow (> 256) wave interleaves mid-wave timers, unread probe survival
 *     across a 64-connect sibling burst (`FRESH_CAP = 128 > 64`), multi-flight
 *     `FRESH_BUDGET = 3` dispatch, `del()` removal & `$wasRead === false` guard
 *     in `$fresh`, mid-wave deleted-socket skipping (index `< 96`), and
 *     `$overloadNS > 0` (zeroed by `destroy()`);
 * (3) Single blocking listener hoisted across the FULL 261-entry wave (no
 *     `default_socket_timeout` freeze, accepted BEFORE hit #1), `$interleavedListeners`
 *     double-accept skip on Fiber-unscheduled multi-listener `$ReadyListeners`,
 *     mid-wave `destroy()` zeroing `$overloadNS` (proven `> 0` before `destroy()`),
 *     Fiber-awaited listener protection, and Guard destructor isolation.
 */
return new Test(
   description: 'H-HSC-38: Poll wave fairness, single/multi-listener hoisting, interleave(), $overloadNS, Fiber & Guard contracts',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $cleanup = [];
      $Polls = [];
      $flush = static function () use (&$cleanup): void {
         foreach ($cleanup as $s) {
            if (is_resource($s)) {
               @fclose($s);
            }
         }
         $cleanup = [];
      };
      $oldSocketTimeout = ini_get('default_socket_timeout');
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;

      // Save all Connections static state (Test Proof #10)
      $connProps = [
         'Connections', 'Supervised', 'Sweeper', 'sweep', 'Lingering',
         'SlowLingering', 'Carrying', 'Writing', 'Draining', 'drainingMeta',
         'pressured', 'memoryPressured', 'drainingPressured', 'drainingEvictions',
         'lastDrainProbeNS', 'overflowTimer', 'OverflowLoop',
         'overloaded', 'overloadSeconds', 'lastOverloadNS',
         'accepted', 'closed', 'refused', 'errors',
      ];
      $savedConnStatics = [];
      foreach ($connProps as $prop) {
         $savedConnStatics[$prop] = (new ReflectionProperty(Connections::class, $prop))->getValue(null);
      }
      $RawSocketsProp = new ReflectionProperty(Connection::class, 'RawSockets');
      $savedRawSockets = $RawSocketsProp->getValue(null);
      $FreshProp = new ReflectionProperty(Poll::class, 'fresh');

      try {
         // @@ 1) Fast >256 multi-listener wave: listeners run first, $overloadNS === 0 BEFORE destroy()
         $L1 = stream_socket_server('tcp://127.0.0.1:0', $e1, $s1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $L2 = stream_socket_server('tcp://127.0.0.1:0', $e2, $s2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($L1, false);
         stream_set_blocking($L2, false);
         $cleanup[] = $L1;
         $cleanup[] = $L2;

         $addr2 = stream_socket_get_name($L2, false);
         $ProbeCli = stream_socket_client("tcp://{$addr2}", $e3, $s3, 2.0, STREAM_CLIENT_CONNECT);
         stream_set_blocking($ProbeCli, false);
         $cleanup[] = $ProbeCli;

         $Conns1 = new class ($cleanup) extends Connections implements Acceptor {
            /** @var array<int,string> */
            public array $log = [];
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (array &$cleanup)
            {
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $this->log[] = 'accept';
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  $this->cleanup[] = $c;
               }

               return true;
            }
         };

         $Poll1 = new Poll($Conns1);
         $Polls[] = $Poll1;
         $Poll1->add($L1, Poll::EVENT_CONNECT, $Conns1);
         $Poll1->add($L2, Poll::EVENT_CONNECT, $Conns1);

         $ReadPkg1 = new class ($Conns1, $Poll1) extends Packages {
            // * Data
            private object $Conns;
            private Poll $Poll;
            // * Metadata
            public int $hits = 0;

            public function __construct (object $Conns, Poll $Poll)
            {
               $this->Conns = $Conns;
               $this->Poll = $Poll;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->Conns->log[] = 'read';
               if (++$this->hits >= 260) {
                  $this->Poll->loop = false;
               }

               return true;
            }
         };

         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'x');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $Poll1->add($pair[0], Poll::EVENT_READ, $ReadPkg1);
         }

         $Poll1->defer(microtime(true) + 5.0, static function () use ($Poll1): void {
            $Poll1->loop = false;
         });
         $Poll1->loop();
         $overloadFastBeforeDestroy = $Poll1->overloadNS;
         $Poll1->destroy();
         $flush();

         yield new Assertion(
            description: 'Fast >256 multi-listener wave dispatches ready listeners before client reads and accrues $overloadNS === 0 before destroy()',
            fallback: 'first=' . ($Conns1->log[0] ?? 'none') . " hits={$ReadPkg1->hits} overloadNS={$overloadFastBeforeDestroy}"
         )
            ->expect([
               ($Conns1->log[0] ?? '') === 'accept',
               $ReadPkg1->hits === 260,
               $overloadFastBeforeDestroy === 0,
            ])
            ->to->be([true, true, true])
            ->assert();

         // @@ 2) Slow >256 wave: mid-wave timer, unread probe survives 64-connect sibling burst (FRESH_CAP=128) + multi-flight read (FRESH_BUDGET=3),
         //       deleted mid-wave socket skipped (index 40 < 96), del() removes from $fresh, $wasRead===false keeps re-added socket out of $fresh, $overloadNS > 0
         $L3 = stream_socket_server('tcp://127.0.0.1:0', $e4, $s4, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $L4 = stream_socket_server('tcp://127.0.0.1:0', $e5, $s5, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($L3, false);
         stream_set_blocking($L4, false);
         $cleanup[] = $L3;
         $cleanup[] = $L4;
         $addr3 = stream_socket_get_name($L3, false);
         $addr4 = stream_socket_get_name($L4, false);

         $state = (object) [
            'floodCount' => 0,
            'timerFiredAt' => -1,
            'probeAcceptedAt' => -1,
            'probeReads' => 0,
            'probeRead2At' => -1,
            'probeCli' => null,
            'victimHits' => 0,
            'victimPair' => null,
            'existingPair' => null,
            'delRemovedFresh' => false,
            'readdNotInFresh' => false,
            'Poll' => null,
         ];

         $ProbePkg = new class ($state) extends Packages {
            // * Data
            private object $State;

            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               $data = (string) @fread($Socket, 16);
               if ($data !== '') {
                  $this->State->probeReads++;
                  if ($this->State->probeReads === 1 && is_resource($this->State->probeCli)) {
                     // Send 2nd flight (e.g. TLS Finished) -> must ALSO dispatch mid-wave via FRESH_BUDGET = 3!
                     @fwrite($this->State->probeCli, 'flight2');
                  }
                  else if ($this->State->probeReads >= 2 && $this->State->probeRead2At < 0) {
                     $this->State->probeRead2At = $this->State->floodCount;
                  }
               }

               return true;
            }
         };

         $DummyPkg = new class extends Packages {
            public function __construct () {}
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);

               return true;
            }
         };

         $VictimPkg = new class ($state) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->State->victimHits++;

               return true;
            }
         };

         $Conns2 = new class ($state, $ProbePkg, $DummyPkg, $L4, $cleanup) extends Connections implements Acceptor {
            // * Data
            private object $State;
            private Packages $ProbePkg;
            private Packages $DummyPkg;
            private mixed $L4;
            /** @var array<int,resource> */
            private array $cleanup;

            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, Packages $ProbePkg, Packages $DummyPkg, mixed $L4, array &$cleanup)
            {
               $this->State = $State;
               $this->ProbePkg = $ProbePkg;
               $this->DummyPkg = $DummyPkg;
               $this->L4 = $L4;
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               for ($k = 0; $k < 64; $k++) {
                  $c = @stream_socket_accept($Socket, 0);
                  if (is_resource($c) === false) {
                     break;
                  }
                  stream_set_blocking($c, false);
                  $this->cleanup[] = $c;
                  if ($Socket === $this->L4) {
                     $this->State->probeAcceptedAt = $this->State->floodCount;
                     $this->State->Poll->add($c, Poll::EVENT_READ, $this->ProbePkg);
                  }
                  else {
                     $this->State->Poll->add($c, Poll::EVENT_READ, $this->DummyPkg);
                  }
               }

               return true;
            }
         };

         $Poll2 = new Poll($Conns2);
         $Polls[] = $Poll2;
         $state->Poll = $Poll2;
         $Poll2->add($L3, Poll::EVENT_CONNECT, $Conns2);
         $Poll2->add($L4, Poll::EVENT_CONNECT, $Conns2);

         $FloodPkg = new class ($state, $addr3, $addr4, $Poll2, $DummyPkg, $FreshProp, $cleanup) extends Packages {
            // * Data
            private object $State;
            private string $addr3;
            private string $addr4;
            private Poll $Poll;
            private Packages $DummyPkg;
            private ReflectionProperty $FreshProp;
            /** @var array<int,resource> */
            private array $cleanup;

            /** @param array<int,resource> $cleanup */
            public function __construct (
               object $State,
               string $addr3,
               string $addr4,
               Poll $Poll,
               Packages $DummyPkg,
               ReflectionProperty $FreshProp,
               array &$cleanup
            )
            {
               $this->State = $State;
               $this->addr3 = $addr3;
               $this->addr4 = $addr4;
               $this->Poll = $Poll;
               $this->DummyPkg = $DummyPkg;
               $this->FreshProp = $FreshProp;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->State->floodCount++;
               usleep(1_500);
               if ($this->State->floodCount === 3) {
                  // Connect probe on L4 WITHOUT writing yet -> accepted at hit 16, stays UNREAD in $fresh across 64-connect L3 burst!
                  $Client = @stream_socket_client("tcp://{$this->addr4}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($Client)) {
                     stream_set_blocking($Client, false);
                     $this->State->probeCli = $Client;
                     $this->cleanup[] = $Client;
                  }
               }
               if ($this->State->floodCount === 20) {
                  // 64 async connects on flooded L3 -> accepted at hit 32 while L4 probe is STILL unread in $fresh (kills FRESH_CAP=64!)
                  for ($k = 0; $k < 64; $k++) {
                     $Burst = @stream_socket_client(
                        "tcp://{$this->addr3}",
                        $e,
                        $s,
                        1.0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                     );
                     if (is_resource($Burst)) {
                        stream_set_blocking($Burst, false);
                        $this->cleanup[] = $Burst;
                     }
                  }
                  // Delete queued wave victim at index 40 (< 96!) -> Poll.php:1875 MUST skip it
                  if ($this->State->victimPair !== null) {
                     [$v0, $v1] = $this->State->victimPair;
                     $this->State->victimPair = null;
                     $this->Poll->del($v0, Poll::EVENT_READ);
                     @fclose($v0);
                     @fclose($v1);
                  }
                  // Verify del() removes a fresh socket from Poll::$fresh
                  $delPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($delPair[0], false);
                  stream_set_blocking($delPair[1], false);
                  $this->cleanup[] = $delPair[0];
                  $this->cleanup[] = $delPair[1];
                  $this->Poll->add($delPair[0], Poll::EVENT_READ, $this->DummyPkg);
                  $inBefore = isSet($this->FreshProp->getValue($this->Poll)[(int) $delPair[0]]);
                  $this->Poll->del($delPair[0], Poll::EVENT_READ);
                  $inAfter = isSet($this->FreshProp->getValue($this->Poll)[(int) $delPair[0]]);
                  $this->State->delRemovedFresh = $inBefore && $inAfter === false;

                  // Verify re-adding an existing EVENT_READ socket during $slicing keeps it OUT of $fresh ($wasRead === false)
                  if ($this->State->existingPair !== null) {
                     $e0 = $this->State->existingPair[0];
                     $this->Poll->add($e0, Poll::EVENT_READ, $this->DummyPkg);
                     $this->State->readdNotInFresh = isSet($this->FreshProp->getValue($this->Poll)[(int) $e0]) === false;
                  }
               }
               if ($this->State->floodCount === 36 && is_resource($this->State->probeCli)) {
                  // NOW write flight 1 after the 64-connect L3 burst ran at hit 32 -> probe MUST still be in $fresh (FRESH_CAP=128)!
                  @fwrite($this->State->probeCli, 'flight1');
               }
               if ($this->State->floodCount >= 96) {
                  $this->Poll->loop = false;
               }

               return true;
            }
         };

         for ($i = 0; $i < 265; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'f');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            if ($i === 40) {
               $state->victimPair = $pair;
               $Poll2->add($pair[0], Poll::EVENT_READ, $VictimPkg);
            }
            else {
               if ($i === 200) {
                  $state->existingPair = $pair;
               }
               $Poll2->add($pair[0], Poll::EVENT_READ, $FloodPkg);
            }
         }

         $Poll2->defer(microtime(true) + 0.005, static function () use ($state): void {
            if ($state->timerFiredAt < 0) {
               $state->timerFiredAt = $state->floodCount;
            }
         });
         $Poll2->defer(microtime(true) + 5.0, static function () use ($Poll2): void {
            $Poll2->loop = false;
         });
         $Poll2->loop();
         $overloadAfterOverrun = $Poll2->overloadNS;
         $Poll2->destroy();
         $overloadAfterDestroy = $Poll2->overloadNS;
         $flush();

         yield new Assertion(
            description: 'Slow >256 wave fires due timers, preserves unread probe across 64 sibling connects (FRESH_CAP=128) & 2 flights (FRESH_BUDGET=3), skips deleted wave socket, cleans $fresh on del()/re-add, and accrues $overloadNS',
            fallback: json_encode([
               'timerAt' => $state->timerFiredAt,
               'accAt' => $state->probeAcceptedAt,
               'reads' => $state->probeReads,
               'read2At' => $state->probeRead2At,
               'victimHits' => $state->victimHits,
               'delFresh' => $state->delRemovedFresh,
               'readdOut' => $state->readdNotInFresh,
               'overload' => [$overloadAfterOverrun, $overloadAfterDestroy],
            ])
         )
            ->expect([
               $state->timerFiredAt > 0 && $state->timerFiredAt < 64,
               $state->probeAcceptedAt > 0 && $state->probeAcceptedAt < 32,
               $state->probeReads >= 2 && $state->probeRead2At > 36 && $state->probeRead2At < 96,
               $state->victimHits === 0,
               $state->delRemovedFresh,
               $state->readdNotInFresh,
               $overloadAfterOverrun > 0,
               $overloadAfterDestroy === 0,
            ])
            ->to->be([true, true, true, true, true, true, true, true])
            ->assert();

         // @@ 3a-1) Single BLOCKING listener hoisted & FULL 261-entry wave completes with NO freeze (Test Proof #1)
         ini_set('default_socket_timeout', '2');
         $Server3a = new HTTP_Server_CLI;
         $BlockingL = stream_socket_server('tcp://127.0.0.1:0', $e6, $s6, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $cleanup[] = $BlockingL;
         (new ReflectionProperty(TCP_Server_CLI::class, 'Socket'))->setValue($Server3a, $BlockingL);
         (new ReflectionProperty(TCP_Server_CLI::class, 'listening'))->setValue($Server3a, [$BlockingL]);
         $Conns3a = new Connections($Server3a);
         $Poll3a = new Poll($Conns3a);
         $Polls[] = $Poll3a;
         TCP_Server_CLI::$Event = $Poll3a;

         $s3a = (object) ['hits' => 0, 'acceptedBeforeHit1' => false, 'Poll' => $Poll3a];
         $Pkg3a = new class ($s3a) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               if ($this->State->hits === 0) {
                  $this->State->acceptedBeforeHit1 = Connections::$accepted === 1;
               }
               $this->State->hits++;
               // Trigger one interleave() around hit 16, then finish ALL 260 reads + index 260
               if ($this->State->hits <= 20) {
                  usleep(1_200);
               }
               if ($this->State->hits >= 260) {
                  $this->State->Poll->defer(microtime(true) + 0.001, function (): void {
                     $this->State->Poll->loop = false;
                  });
               }

               return true;
            }
         };
         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'x');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $Poll3a->add($pair[0], Poll::EVENT_READ, $Pkg3a);
         }
         $Poll3a->add($BlockingL, Poll::EVENT_CONNECT, $Conns3a);
         $bAddr = stream_socket_get_name($BlockingL, false);
         $bCli = stream_socket_client("tcp://{$bAddr}", $e7, $s7, 2.0, STREAM_CLIENT_CONNECT);
         $cleanup[] = $bCli;
         $Poll3a->defer(microtime(true) + 5.0, static function () use ($Poll3a): void {
            $Poll3a->loop = false;
         });
         $t3a = hrtime(true);
         $Poll3a->loop();
         $ms3a = (hrtime(true) - $t3a) / 1e6;
         $blockingFullWaveOk = $s3a->acceptedBeforeHit1
            && $s3a->hits === 260
            && $ms3a < 1_500.0
            && Connections::$accepted === 1
            && Connections::$refused['accept'] === 0
            && Connections::$errors['connection'] === 0;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }
         $Poll3a->destroy();
         $flush();

         // @@ 3a-2) Multi-listener Fiber-unscheduled listener queued in $ReadyListeners is NOT double-accepted after interleave() (Concurrency #2)
         $LM1 = stream_socket_server('tcp://127.0.0.1:0', $em1, $sm1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $LM2 = stream_socket_server('tcp://127.0.0.1:0', $em2, $sm2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LM1, false);
         stream_set_blocking($LM2, false);
         $cleanup[] = $LM1;
         $cleanup[] = $LM2;
         $addrM1 = stream_socket_get_name($LM1, false);
         $acceptCountM1 = 0;
         $ConnsM = new class ($acceptCountM1, $cleanup) extends Connections implements Acceptor {
            private int $count;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (int &$count, array &$cleanup)
            {
               $this->count = &$count;
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $this->count++;
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  $this->cleanup[] = $c;
               }

               return true;
            }
         };
         $PollM = new Poll($ConnsM);
         $Polls[] = $PollM;
         $PollM->add($LM1, Poll::EVENT_CONNECT, $ConnsM);
         $PollM->add($LM2, Poll::EVENT_CONNECT, $ConnsM);
         // Schedule Fiber on LM1 so LM1 is NOT hoisted at wave start; Fiber completes leaving LM1 in connecting -> enters $ReadyListeners, then interleave() drains LM1
         $FiberM = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $FiberM->start();
         $PollM->schedule($FiberM, $LM1, Poll::SCHEDULE_READ);
         $mState = (object) ['hits' => 0, 'Poll' => $PollM];
         $PkgM = new class ($mState) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               if (++$this->State->hits <= 20) {
                  usleep(1_200);
               }
               if ($this->State->hits >= 260) {
                  $this->State->Poll->defer(microtime(true) + 0.001, function (): void {
                     $this->State->Poll->loop = false;
                  });
               }

               return true;
            }
         };
         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'm');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $PollM->add($pair[0], Poll::EVENT_READ, $PkgM);
         }
         $cliM1 = stream_socket_client("tcp://{$addrM1}", $em3, $sm3, 2.0, STREAM_CLIENT_CONNECT);
         $cleanup[] = $cliM1;
         $PollM->defer(microtime(true) + 5.0, static function () use ($PollM): void {
            $PollM->loop = false;
         });
         $PollM->loop();
         $PollM->destroy();
         $flush();
         $noDoubleAcceptMulti = $acceptCountM1 === 1;

         // @@ 3a-3) Separate mid-wave destroy(): overloadNS > 0 right before destroy(), === 0 after loop() returns
         $ConnsD = new class extends Connections {
            public function __construct () {}
         };
         $PollD = new Poll($ConnsD);
         $Polls[] = $PollD;
         $dState = (object) ['hits' => 0, 'beforeDestroy' => 0, 'Poll' => $PollD];
         $PkgD = new class ($dState) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               usleep(1_200);
               if (++$this->State->hits >= 32) {
                  $this->State->beforeDestroy = $this->State->Poll->overloadNS;
                  $this->State->Poll->destroy();
               }

               return true;
            }
         };
         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'd');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $PollD->add($pair[0], Poll::EVENT_READ, $PkgD);
         }
         $PollD->defer(microtime(true) + 5.0, static function () use ($PollD): void {
            $PollD->loop = false;
         });
         $PollD->loop();
         $destroyMidWaveZero = $dState->beforeDestroy > 0 && $PollD->overloadNS === 0;
         $flush();

         // @@ 3b) Fiber-awaited listener must NOT be stolen by interleave()
         $LFib = stream_socket_server('tcp://127.0.0.1:0', $e8, $s8, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LFib, false);
         $cleanup[] = $LFib;
         $fibAddr = stream_socket_get_name($LFib, false);
         $fibLog = [];
         $ConnsFib = new class ($fibLog) extends Connections implements Acceptor {
            /** @var array<int,string> */
            private array $log;
            /** @param array<int,string> $log */
            public function __construct (array &$log)
            {
               $this->log = &$log;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $this->log[] = 'accept_stole';
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  @fclose($c);
               }

               return true;
            }
         };
         $PollFib = new Poll($ConnsFib);
         $Polls[] = $PollFib;
         $PollFib->add($LFib, Poll::EVENT_CONNECT, $ConnsFib);
         $Fiber = new Fiber(static function () use ($PollFib, $LFib, &$fibLog, &$cleanup): void {
            Fiber::suspend();
            $c = @stream_socket_accept($LFib, 0);
            if (is_resource($c)) {
               $cleanup[] = $c;
               $fibLog[] = 'fiber_got_client';
            }
            else {
               $fibLog[] = 'fiber_empty';
            }
            $PollFib->loop = false;
         });
         $Fiber->start();
         $PollFib->schedule($Fiber, $LFib, Poll::SCHEDULE_READ);
         $fibState = (object) ['hits' => 0, 'addr' => $fibAddr, 'Poll' => $PollFib];
         $FibFlood = new class ($fibState, $cleanup) extends Packages {
            // * Data
            private object $State;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, array &$cleanup)
            {
               $this->State = $State;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               usleep(1_200);
               if (++$this->State->hits === 3) {
                  $c = @stream_socket_client("tcp://{$this->State->addr}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($c)) {
                     stream_set_blocking($c, false);
                     $this->cleanup[] = $c;
                  }
               }

               return true;
            }
         };
         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'z');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $PollFib->add($pair[0], Poll::EVENT_READ, $FibFlood);
         }
         $PollFib->defer(microtime(true) + 5.0, static function () use ($PollFib): void {
            $PollFib->loop = false;
         });
         $PollFib->loop();
         $PollFib->destroy();
         $flush();

         // @@ 3c) Throwing destructor in interleave() must NOT clobber primary exception
         $LGuard = stream_socket_server('tcp://127.0.0.1:0', $e9, $s9, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LGuard, false);
         $cleanup[] = $LGuard;
         $guardAddr = stream_socket_get_name($LGuard, false);
         $gState = (object) ['hits' => 0, 'addr' => $guardAddr, 'Poll' => null];
         $ConnsGuard = new class ($gState, $cleanup) extends Connections implements Acceptor {
            // * Data
            private object $State;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, array &$cleanup)
            {
               $this->State = $State;
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  stream_set_blocking($c, false);
                  $this->cleanup[] = $c;
                  $Poll = $this->State->Poll;
                  $Poll->add($c, Poll::EVENT_READ, new class ($Poll) extends Packages {
                     // * Data
                     private Poll $Poll;
                     private bool $armed = false;
                     public function __construct (Poll $Poll)
                     {
                        $this->Poll = $Poll;
                     }
                     public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
                     {
                        @fread($Socket, 16);
                        $this->armed = true;
                        $this->Poll->del($Socket, Poll::EVENT_READ);
                        throw new RuntimeException('PRIMARY_INTERLEAVE_ERROR');
                     }
                     public function __destruct ()
                     {
                        if ($this->armed) {
                           throw new RuntimeException('SECONDARY_DTOR_ERROR');
                        }
                     }
                  });
               }

               return true;
            }
         };
         $PollGuard = new Poll($ConnsGuard);
         $Polls[] = $PollGuard;
         $gState->Poll = $PollGuard;
         $PollGuard->add($LGuard, Poll::EVENT_CONNECT, $ConnsGuard);
         $GuardFlood = new class ($gState, $cleanup) extends Packages {
            // * Data
            private object $State;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, array &$cleanup)
            {
               $this->State = $State;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               usleep(1_200);
               if (++$this->State->hits === 3) {
                  $c = @stream_socket_client("tcp://{$this->State->addr}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($c)) {
                     stream_set_blocking($c, false);
                     @fwrite($c, 'boom');
                     $this->cleanup[] = $c;
                  }
               }

               return true;
            }
         };
         for ($i = 0; $i < 260; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'g');
            $cleanup[] = $pair[0];
            $cleanup[] = $pair[1];
            $PollGuard->add($pair[0], Poll::EVENT_READ, $GuardFlood);
         }
         $PollGuard->defer(microtime(true) + 5.0, static function () use ($PollGuard): void {
            $PollGuard->loop = false;
         });
         $caughtGuard = '';
         try {
            $PollGuard->loop();
         }
         catch (Throwable $T) {
            $caughtGuard = $T->getMessage();
         }
         $PollGuard->destroy();
         $flush();

         yield new Assertion(
            description: 'Single blocking listener completes full 261-entry wave without freeze, multi-listener $ReadyListeners skips interleaved listener, mid-wave destroy() zeroes $overloadNS, Fiber listener is spared, and Guard preserves primary exception',
            fallback: "ms3a={$ms3a} accM1={$acceptCountM1} dBefore={$dState->beforeDestroy} fib=" . implode(',', $fibLog) . " caught={$caughtGuard}"
         )
            ->expect([
               $blockingFullWaveOk,
               $noDoubleAcceptMulti,
               $destroyMidWaveZero,
               $fibLog === ['fiber_got_client'],
               $caughtGuard === 'PRIMARY_INTERLEAVE_ERROR',
            ])
            ->to->be([true, true, true, true, true])
            ->assert();
      }
      finally {
         foreach (Connections::$Connections as $C) {
            try {
               $C->close();
            }
            catch (Throwable) {}
         }
         foreach ($Polls as $P) {
            try {
               $P->destroy();
            }
            catch (Throwable) {}
         }
         $flush();
         if ($oldSocketTimeout !== false) {
            ini_set('default_socket_timeout', $oldSocketTimeout);
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         foreach ($savedConnStatics as $prop => $val) {
            (new ReflectionProperty(Connections::class, $prop))->setValue(null, $val);
         }
         $RawSocketsProp->setValue(null, $savedRawSockets);
      }
   }
);
