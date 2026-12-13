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
use function array_key_first;
use function array_key_last;
use function class_exists;
use function count;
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
use function stream_context_create;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function usleep;
use Closure;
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
         'lastDrainProbeNS', 'overflowTimer', 'overflowToken', 'OverflowLoop',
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
               if (++$this->hits >= 520) {
                  $this->Poll->loop = false;
               }

               return true;
            }
         };

         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'x');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $Poll1->add($pair[0], Poll::EVENT_READ, $ReadPkg1);
         }

         $Poll1->defer(microtime(true) + 5.0, static function () use ($Poll1): void {
            $Poll1->loop = false;
         });
         $Poll1->loop();
         $overloadFastBeforeDestroy = $Poll1->overloadNS;
         $Poll1->destroy();
         $flush();

         // Boundary check: exact SLICE_BATCH (512) slow wave MUST stay on unsliced fast path ($overloadNS === 0)!
         $Conns512 = new class extends Connections {
            public function __construct () {}
         };
         $Poll512 = new Poll($Conns512);
         $Polls[] = $Poll512;
         $hits512 = 0;
         $Pkg512 = new class ($hits512, $Poll512) extends Packages {
            // * Data
            private int $hits;
            private Poll $Poll;
            public function __construct (int &$hits, Poll $Poll)
            {
               $this->hits = &$hits;
               $this->Poll = $Poll;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               if ($this->hits < 20) {
                  usleep(1_000); // > SLICE_NS (15 ms) total wave time, but count($read) === 512 <= SLICE_BATCH!
               }
               if (++$this->hits >= 512) {
                  $this->Poll->loop = false;
               }

               return true;
            }
         };
         for ($i = 0; $i < 512; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'u');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $Poll512->add($pair[0], Poll::EVENT_READ, $Pkg512);
         }
         $Poll512->defer(microtime(true) + 5.0, static function () use ($Poll512): void {
            $Poll512->loop = false;
         });
         $Poll512->loop();
         $exact512Unsliced = $hits512 === 512 && $Poll512->overloadNS === 0;
         $Poll512->destroy();
         $flush();

         yield new Assertion(
            description: 'Fast >512 multi-listener wave dispatches ready listeners before client reads with $overloadNS === 0, and exact 512-socket slow wave stays on unsliced fast path',
            fallback: 'first=' . ($Conns1->log[0] ?? 'none') . " hits={$ReadPkg1->hits} overloadNS={$overloadFastBeforeDestroy} exact512=" . json_encode([$hits512, $exact512Unsliced])
         )
            ->expect([
               ($Conns1->log[0] ?? '') === 'accept',
               $ReadPkg1->hits === 520,
               $overloadFastBeforeDestroy === 0,
               $exact512Unsliced,
            ])
            ->to->be([true, true, true, true])
            ->assert();

         // @@ 2) Slow >256 wave: mid-wave timer, unread probe survives 2x64 sibling bursts (129 > old FRESH_CAP=128) BEFORE flight 1 + 2 more bursts across flights 1-2 (256+ total, kills missing tail rotation!) & completes 3 flights (FRESH_BUDGET=3, 4th exhausted) (Test Proof #1/#2, Security #1)
         $l3Ctx = stream_context_create(['socket' => ['backlog' => 256]]);
         $L3 = stream_socket_server('tcp://127.0.0.1:0', $e4, $s4, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $l3Ctx);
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
            'probeFd' => 0,
            'probeRotatedOffHead' => false,
            'probeReads' => 0,
            'probeRead3At' => -1,
            'probeEvictedAfter3' => false,
            'probeCli' => null,
            'burstClis' => [],
            'l3Accepted' => 0,
            'victimHits' => 0,
            'victimPair' => null,
            'existingPair' => null,
            'delRemovedFresh' => false,
            'readdNotInFresh' => false,
            'Poll' => null,
         ];

         $ProbePkg = new class ($state, $FreshProp) extends Packages {
            // * Data
            private object $State;
            private ReflectionProperty $FreshProp;

            public function __construct (object $State, ReflectionProperty $FreshProp)
            {
               $this->State = $State;
               $this->FreshProp = $FreshProp;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               $data = (string) @fread($Socket, 16);
               if ($data !== '') {
                  $this->State->probeReads++;
                  if ($this->State->probeReads === 1 && is_resource($this->State->probeCli)) {
                     $freshNow = $this->FreshProp->getValue($this->State->Poll);
                     $this->State->probeRotatedOffHead = array_key_first($freshNow) !== $this->State->probeFd
                        && array_key_last($freshNow) === $this->State->probeFd;
                     // Send 2nd flight (e.g. TLS Finished) -> must dispatch mid-wave via FRESH_BUDGET = 3!
                     @fwrite($this->State->probeCli, 'flight2');
                  }
                  else if ($this->State->probeReads === 2 && is_resource($this->State->probeCli)) {
                     // Send 3rd flight (e.g. HTTPS GET /health) -> must STILL survive 2nd 64-connect burst!
                     @fwrite($this->State->probeCli, 'flight3');
                  }
                  else if ($this->State->probeReads === 3) {
                     $this->State->probeRead3At = $this->State->floodCount;
                     $this->State->probeEvictedAfter3 = isSet($this->FreshProp->getValue($this->State->Poll)[(int) $Socket]) === false;
                     if (is_resource($this->State->probeCli)) {
                        // 4th flight MUST NOT be dispatched mid-wave (budget exhausted at 3)
                        @fwrite($this->State->probeCli, 'flight4');
                     }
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
                     $this->State->probeFd = (int) $c;
                     $this->State->Poll->add($c, Poll::EVENT_READ, $this->ProbePkg);
                  }
                  else {
                     $this->State->l3Accepted++;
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
                  // Connect probe on L4 WITHOUT writing yet -> accepted at hit 16, stays UNREAD in $fresh across 64-connect L3 burst #1!
                  $Client = @stream_socket_client("tcp://{$this->addr4}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($Client)) {
                     stream_set_blocking($Client, false);
                     $this->State->probeCli = $Client;
                     $this->cleanup[] = $Client;
                  }
               }
               if ($this->State->floodCount === 20) {
                  // Burst #1: 44 silent TCP connects on L3 + 88 silent 1-FD UDP sockets (132 > old FRESH_CAP=128) while L4 probe is STILL unread!
                  for ($k = 0; $k < 44; $k++) {
                     $Burst = @stream_socket_client(
                        "tcp://{$this->addr3}",
                        $e,
                        $s,
                        1.0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                     );
                     if (is_resource($Burst)) {
                        stream_set_blocking($Burst, false);
                        $this->State->burstClis[] = $Burst;
                        $this->cleanup[] = $Burst;
                     }
                  }
                  for ($k = 0; $k < 88; $k++) {
                     $UDP = @stream_socket_server('udp://127.0.0.1:0', $eu, $su, STREAM_SERVER_BIND);
                     if (is_resource($UDP)) {
                        stream_set_blocking($UDP, false);
                        $this->cleanup[] = $UDP;
                        $this->Poll->add($UDP, Poll::EVENT_READ, $this->DummyPkg);
                     }
                  }
                  // Delete queued wave victim at index 40 (< 112!) -> skipped cleanly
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
               if ($this->State->floodCount === 36) {
                  // Burst #2: 44 more connects BEFORE flight1 -> hit 48 puts 177 entries in $fresh while probe is STILL unread at index 0 (kills FRESH_CAP=128!)
                  for ($k = 0; $k < 44; $k++) {
                     $Burst2 = @stream_socket_client(
                        "tcp://{$this->addr3}",
                        $e,
                        $s,
                        1.0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                     );
                     if (is_resource($Burst2)) {
                        stream_set_blocking($Burst2, false);
                        $this->State->burstClis[] = $Burst2;
                        $this->cleanup[] = $Burst2;
                     }
                  }
               }
               if ($this->State->floodCount === 52) {
                  // Keep Burst #1/#2 client FDs open & SILENT (no TCP FINs -> burst sockets stay unprogressed in $fresh!)
                  // NOW write flight 1 (dispatched at hit 64 -> rotates probe to tail!) + Burst #3 (44 connects)
                  if (is_resource($this->State->probeCli)) {
                     @fwrite($this->State->probeCli, 'flight1');
                  }
                  for ($k = 0; $k < 44; $k++) {
                     $Burst3 = @stream_socket_client(
                        "tcp://{$this->addr3}",
                        $e,
                        $s,
                        1.0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                     );
                     if (is_resource($Burst3)) {
                        stream_set_blocking($Burst3, false);
                        $this->State->burstClis[] = $Burst3;
                        $this->cleanup[] = $Burst3;
                     }
                  }
               }
               if ($this->State->floodCount === 68) {
                  // Keep Burst #3 client FDs open & SILENT while adding Burst #4 (44 connects -> 264 total silent entries > 256 -> proves Step 3 tail rotation!)
                  for ($k = 0; $k < 44; $k++) {
                     $Burst4 = @stream_socket_client(
                        "tcp://{$this->addr3}",
                        $e,
                        $s,
                        1.0,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                     );
                     if (is_resource($Burst4)) {
                        stream_set_blocking($Burst4, false);
                        $this->cleanup[] = $Burst4;
                     }
                  }
               }
               if ($this->State->floodCount >= 144) {
                  $this->Poll->loop = false;
               }

               return true;
            }
         };

         for ($i = 0; $i < 516; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            fwrite($pair[1], 'f');
            $cleanup[] = $pair[0];
            if ($i === 40) {
               $cleanup[] = $pair[1];
               $state->victimPair = $pair;
               $Poll2->add($pair[0], Poll::EVENT_READ, $VictimPkg);
            }
            else {
               // Close write end immediately to reclaim 264 FDs so all 256 TCP burst client FDs stay open & silent under ulimit -n=1024!
               @fclose($pair[1]);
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
            description: 'Slow >256 wave fires due timers, accepts 2x64 sibling bursts (backlog=128) while preserving probe across 3 flights (FRESH_CAP=256, FRESH_BUDGET=3, 4th exhausted), cleans $fresh on del()/re-add, and accrues $overloadNS',
            fallback: json_encode([
               'timerAt' => $state->timerFiredAt,
               'accAt' => $state->probeAcceptedAt,
               'l3Acc' => $state->l3Accepted,
               'rotated' => $state->probeRotatedOffHead,
               'reads' => $state->probeReads,
               'read3At' => $state->probeRead3At,
               'evictedAfter3' => $state->probeEvictedAfter3,
               'victimHits' => $state->victimHits,
               'delFresh' => $state->delRemovedFresh,
               'readdOut' => $state->readdNotInFresh,
               'overload' => [$overloadAfterOverrun, $overloadAfterDestroy],
            ])
         )
            ->expect([
               $state->timerFiredAt > 0 && $state->timerFiredAt < 64,
               $state->probeAcceptedAt > 0 && $state->probeAcceptedAt < 32,
               $state->l3Accepted >= 165,
               $state->probeRotatedOffHead,
               $state->probeReads === 3 && $state->probeRead3At > 52 && $state->probeRead3At < 144 && $state->probeEvictedAfter3,
               $state->victimHits === 0,
               $state->delRemovedFresh,
               $state->readdNotInFresh,
               $overloadAfterOverrun > 0,
               $overloadAfterDestroy === 0,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true])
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
               $this->State->Poll->del($Socket, Poll::EVENT_READ);
               if ($this->State->hits === 0) {
                  $this->State->acceptedBeforeHit1 = Connections::$accepted === 1;
               }
               $this->State->hits++;
               // Trigger one interleave() around hit 16, then finish ALL 520 reads + index 520
               if ($this->State->hits <= 20) {
                  usleep(1_200);
               }
               if ($this->State->hits >= 520) {
                  $this->State->Poll->defer(microtime(true) + 0.001, function (): void {
                     $this->State->Poll->loop = false;
                  });
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'x');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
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
            && $s3a->hits === 520
            && $ms3a < 1_500.0
            && Connections::$accepted === 1
            && Connections::$refused['accept'] === 0
            && Connections::$errors['connection'] === 0;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }
         $Poll3a->destroy();
         $flush();

         // @@ 3a-2) Multi-listener Fiber-unscheduled listener queued in $ReadyListeners at hit 0 is drained in interleave() at hit 16 and NOT double-accepted at end-of-wave (Concurrency #2, Test Proof #1)
         $LM1 = stream_socket_server('tcp://127.0.0.1:0', $em1, $sm1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $LM2 = stream_socket_server('tcp://127.0.0.1:0', $em2, $sm2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LM1, false);
         stream_set_blocking($LM2, false);
         $cleanup[] = $LM1;
         $cleanup[] = $LM2;
         $addrM1 = stream_socket_get_name($LM1, false);
         $mState = (object) ['hits' => 0, 'acceptCount' => 0, 'receiveAtHit' => -1, 'Poll' => null];
         $ConnsM = new class ($mState, $cleanup) extends Connections implements Acceptor {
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
               $this->State->acceptCount++;
               if ($this->State->receiveAtHit < 0) {
                  $this->State->receiveAtHit = $this->State->hits;
               }
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  $this->cleanup[] = $c;
               }

               return true;
            }
         };
         $PollM = new Poll($ConnsM);
         $Polls[] = $PollM;
         $mState->Poll = $PollM;
         $PollM->add($LM1, Poll::EVENT_CONNECT, $ConnsM);
         $PollM->add($LM2, Poll::EVENT_CONNECT, $ConnsM);
         // Schedule Fiber on LM1 and connect cliM1 BEFORE writing the 260 unix pairs so LM1 sits FIRST in epoll $read!
         $FiberM = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $FiberM->start();
         $PollM->schedule($FiberM, $LM1, Poll::SCHEDULE_READ);
         $cliM1 = stream_socket_client("tcp://{$addrM1}", $em3, $sm3, 2.0, STREAM_CLIENT_CONNECT);
         $cleanup[] = $cliM1;
         usleep(1_000);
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
               $this->State->Poll->del($Socket, Poll::EVENT_READ);
               if (++$this->State->hits <= 20) {
                  usleep(1_200);
               }
               if ($this->State->hits >= 520) {
                  $this->State->Poll->defer(microtime(true) + 0.001, function (): void {
                     $this->State->Poll->loop = false;
                  });
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'm');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $PollM->add($pair[0], Poll::EVENT_READ, $PkgM);
         }
         $PollM->defer(microtime(true) + 5.0, static function () use ($PollM): void {
            $PollM->loop = false;
         });
         $PollM->loop();
         $PollM->destroy();
         $flush();
         $acceptCountM1 = $mState->acceptCount;
         $noDoubleAcceptMulti = $acceptCountM1 === 1 && $mState->receiveAtHit > 0 && $mState->receiveAtHit < 520;

         // @@ 3a-2b) Step 4 listener re-validation: Step 3 fresh callback closes/dels $LSib1 AND Fiber-schedules $LSib2 in the same interleave() (Test Proof #8)
         $LSib1 = stream_socket_server('tcp://127.0.0.1:0', $es1, $ss1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $LSib2 = stream_socket_server('tcp://127.0.0.1:0', $es2, $ss2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LSib1, false);
         stream_set_blocking($LSib2, false);
         $cleanup[] = $LSib1;
         $cleanup[] = $LSib2;
         $addrS1 = stream_socket_get_name($LSib1, false);
         $addrS2 = stream_socket_get_name($LSib2, false);
         $sibAccepted = 0;
         $ConnsSib = new class ($sibAccepted, $cleanup) extends Connections implements Acceptor {
            // * Data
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
         $PollSib = new Poll($ConnsSib);
         $Polls[] = $PollSib;
         $PollSib->add($LSib1, Poll::EVENT_CONNECT, $ConnsSib);
         $PollSib->add($LSib2, Poll::EVENT_CONNECT, $ConnsSib);
         $sibFiberRan = false;
         $SibFiber = new Fiber(static function () use (&$sibFiberRan): void {
            Fiber::suspend();
            $sibFiberRan = true;
         });
         $SibFiber->start();
         $sibStep3Ran = false;
         $SibFreshPkg = new class ($PollSib, $LSib1, $LSib2, $SibFiber, $sibStep3Ran) extends Packages {
            // * Data
            private Poll $Poll;
            private mixed $LSib1;
            private mixed $LSib2;
            private Fiber $Fiber;
            private bool $ran;
            public function __construct (Poll $Poll, mixed $LSib1, mixed $LSib2, Fiber $Fiber, bool &$ran)
            {
               $this->Poll = $Poll;
               $this->LSib1 = $LSib1;
               $this->LSib2 = $LSib2;
               $this->Fiber = $Fiber;
               $this->ran = &$ran;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               if ($this->ran === false) {
                  $this->ran = true;
                  // Mutate BOTH ready sibling listeners during Step 3 BEFORE Step 4 runs!
                  @fclose($this->LSib1);
                  $this->Poll->schedule($this->Fiber, $this->LSib2, Poll::SCHEDULE_READ);
               }

               return true;
            }
         };
         $sibState = (object) ['hits' => 0, 'Poll' => $PollSib, 'addr1' => $addrS1, 'addr2' => $addrS2, 'FreshPkg' => $SibFreshPkg];
         $SibFloodPkg = new class ($sibState, $cleanup) extends Packages {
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
               $h = ++$this->State->hits;
               usleep(1_200);
               if ($h === 2) {
                  // Add ready fresh socket AND connect to BOTH sibling listeners BEFORE interleave() at hit 16
                  $fp = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($fp[0], false);
                  stream_set_blocking($fp[1], false);
                  fwrite($fp[1], 'x');
                  $this->cleanup[] = $fp[0];
                  $this->cleanup[] = $fp[1];
                  $this->State->Poll->add($fp[0], Poll::EVENT_READ, $this->State->FreshPkg);
                  $c1 = @stream_socket_client("tcp://{$this->State->addr1}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  $c2 = @stream_socket_client("tcp://{$this->State->addr2}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($c1)) {
                     $this->cleanup[] = $c1;
                  }
                  if (is_resource($c2)) {
                     $this->cleanup[] = $c2;
                  }
               }
               if ($h >= 32) {
                  $this->State->Poll->loop = false;
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 's');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $PollSib->add($pair[0], Poll::EVENT_READ, $SibFloodPkg);
         }
         $PollSib->defer(microtime(true) + 5.0, static function () use ($PollSib): void {
            $PollSib->loop = false;
         });
         $PollSib->loop();
         $PollSib->destroy();
         $flush();
         $step4Revalidated = $sibStep3Ran && $sibAccepted === 0;

         // @@ 3a-2c) Step 3 SLICE_NS cap (every-dispatch check) + closed sibling fresh socket guard (Correctness #2, Security #2, Test Proof #1)
         $LSlice = stream_socket_server('tcp://127.0.0.1:0', $esl, $ssl, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LSlice, false);
         $cleanup[] = $LSlice;
         $addrSl = stream_socket_get_name($LSlice, false);
         $slState = (object) ['hits' => 0, 'slowDispatches' => 0, 'closedTargetHits' => 0, 'acceptedInSameSlice' => false, 'closedTarget' => null, 'Poll' => null];
         $ConnsSl = new class ($slState, $cleanup) extends Connections implements Acceptor {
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
                  $this->cleanup[] = $c;
                  // Step 4 ran right after Step 3 visited & skipped closedTarget (#1) and broke early (< 5 slow sockets dispatched)
                  if ($this->State->slowDispatches >= 2 && $this->State->slowDispatches < 5) {
                     $this->State->acceptedInSameSlice = true;
                  }
               }

               return true;
            }
         };
         $PollSl = new Poll($ConnsSl);
         $Polls[] = $PollSl;
         $slState->Poll = $PollSl;
         $PollSl->add($LSlice, Poll::EVENT_CONNECT, $ConnsSl);
         $SlClosedPkg = new class ($slState) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               $this->State->closedTargetHits++;

               return true;
            }
         };
         $SlSlowPkg = new class ($slState) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->State->slowDispatches++;
               if ($this->State->slowDispatches === 1 && is_resource($this->State->closedTarget)) {
                  // Close sibling fresh socket #2 directly without del() -> Step 3 MUST skip it!
                  @fclose($this->State->closedTarget);
               }
               // 6 ms each -> 1 dispatch (6 ms) < SLICE_NS (15 ms), so closedTarget (#1) is visited & skipped;
               // 3 dispatches (18 ms) >= SLICE_NS -> Step 3 breaks before remaining slow sockets (#4/#5)!
               usleep(6_000);

               return true;
            }
         };
         $SlFloodPkg = new class ($slState, $addrSl, $SlSlowPkg, $SlClosedPkg, $cleanup) extends Packages {
            // * Data
            private object $State;
            private string $addrSl;
            private Packages $SlowPkg;
            private Packages $ClosedPkg;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, string $addrSl, Packages $SlowPkg, Packages $ClosedPkg, array &$cleanup)
            {
               $this->State = $State;
               $this->addrSl = $addrSl;
               $this->SlowPkg = $SlowPkg;
               $this->ClosedPkg = $ClosedPkg;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $h = ++$this->State->hits;
               usleep(1_200);
               if ($h === 2) {
                  // Add 6 fresh sockets: #0 slow (closes #1), #1 closed target, #2..#5 slow
                  for ($j = 0; $j < 6; $j++) {
                     $fp = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                     stream_set_blocking($fp[0], false);
                     stream_set_blocking($fp[1], false);
                     fwrite($fp[1], 'q');
                     $this->cleanup[] = $fp[0];
                     $this->cleanup[] = $fp[1];
                     if ($j === 1) {
                        $this->State->closedTarget = $fp[0];
                        $this->State->Poll->add($fp[0], Poll::EVENT_READ, $this->ClosedPkg);
                     }
                     else {
                        $this->State->Poll->add($fp[0], Poll::EVENT_READ, $this->SlowPkg);
                     }
                  }
                  $c = @stream_socket_client("tcp://{$this->addrSl}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($c)) {
                     $this->cleanup[] = $c;
                  }
               }
               if ($h >= 24) {
                  $this->State->Poll->loop = false;
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'z');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $PollSl->add($pair[0], Poll::EVENT_READ, $SlFloodPkg);
         }
         $PollSl->defer(microtime(true) + 5.0, static function () use ($PollSl): void {
            $PollSl->loop = false;
         });
         $PollSl->loop();
         $PollSl->destroy();
         $flush();
         $step3BoundedAndSafe = $slState->closedTargetHits === 0 && $slState->acceptedInSameSlice;

         // @@ 3a-2d) Poll::track() oldest-half bound + fallback survival + live $freshPending protection & non-blocking admission (R5 Security #1/#2, Correctness #1, TP #4/#5)
         $FreshPendingProp = new ReflectionProperty(Poll::class, 'freshPending');
         $TrackFresh = Closure::bind(
            static function (Poll $Target, int $id): void {
               $Target->track($id);
            },
            null,
            Poll::class
         );
         $ConnsTrk = new class extends Connections {
            public function __construct () {}
         };
         $PollTrk = new Poll($ConnsTrk);
         $Polls[] = $PollTrk;

         // (i) 255 progressed (budget=2) entries + 1 brand-new probe (budget=3) at index 255:
         //     new accepts MUST evict oldest entry (1000..1010) via oldest-half fallback, NEVER index 255!
         $seedOldHalf = [];
         for ($k = 0; $k < 255; $k++) {
            $seedOldHalf[1000 + $k] = 2;
         }
         $seedOldHalf[2000] = 3;
         $FreshProp->setValue($PollTrk, $seedOldHalf);
         $FreshPendingProp->setValue($PollTrk, []);
         $TrackFresh($PollTrk, 3000);
         $after1 = $FreshProp->getValue($PollTrk);
         $oldHalfFirstOk = count($after1) === 256
            && isSet($after1[2000]) === true
            && isSet($after1[1000]) === false
            && isSet($after1[3000]) === true;
         for ($k = 1; $k <= 10; $k++) {
            $TrackFresh($PollTrk, 3000 + $k);
         }
         $after11 = $FreshProp->getValue($PollTrk);
         $oldHalfBurstOk = count($after11) === 256
            && isSet($after11[2000]) === true
            && isSet($after11[1010]) === false;

         // (ii) All 256 entries have budget < 3 with rotated probe (5000) at index 255: fallback evicts oldest (4000) and spares 5000!
         $seedAllProg = [];
         for ($k = 0; $k < 255; $k++) {
            $seedAllProg[4000 + $k] = 2;
         }
         $seedAllProg[5000] = 2;
         $FreshProp->setValue($PollTrk, $seedAllProg);
         $FreshPendingProp->setValue($PollTrk, []);
         $TrackFresh($PollTrk, 6000);
         $afterProg = $FreshProp->getValue($PollTrk);
         $allProgFallbackOk = count($afterProg) === 256
            && isSet($afterProg[5000]) === true
            && isSet($afterProg[4000]) === false
            && isSet($afterProg[6000]) === true;

         // (iii) Oldest 128 entries are ALL in $freshPending, 128..254 have budget=2, index 255 has budget=3 (8000):
         //       MUST skip 7000..7127, evict oldest non-pending (7128), and NEVER evict brand-new tail probe 8000!
         $seedPendHalf = [];
         $pendHalfMap = [];
         for ($k = 0; $k < 128; $k++) {
            $seedPendHalf[7000 + $k] = 3;
            $pendHalfMap[7000 + $k] = true;
         }
         for ($k = 128; $k < 255; $k++) {
            $seedPendHalf[7000 + $k] = 2;
         }
         $seedPendHalf[8000] = 3;
         $FreshProp->setValue($PollTrk, $seedPendHalf);
         $FreshPendingProp->setValue($PollTrk, $pendHalfMap);
         $TrackFresh($PollTrk, 9000);
         $afterPendHalf = $FreshProp->getValue($PollTrk);
         $pendHalfSafeOk = count($afterPendHalf) === 256
            && isSet($afterPendHalf[7000]) === true
            && isSet($afterPendHalf[7127]) === true
            && isSet($afterPendHalf[7128]) === false
            && isSet($afterPendHalf[8000]) === true
            && isSet($afterPendHalf[9000]) === true;
         $PollTrk->destroy();
         $freshTrackBoundedOk = $oldHalfFirstOk && $oldHalfBurstOk && $allProgFallbackOk && $pendHalfSafeOk;

         // (iv-a) Live Step 3 SLICE_NS overrun protects unserviced ready probe at index 0 across Step 4 burst and runs it next slice!
         $LP1 = stream_socket_server('tcp://127.0.0.1:0', $ep1, $sp1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LP1, false);
         $cleanup[] = $LP1;
         $addrP1 = stream_socket_get_name($LP1, false);
         $p1State = (object) [
            'hits' => 0,
            'pendingFd' => 0,
            'burstAccepted' => 0,
            'pendingSurvivedStep4' => false,
            'pendingProbeRan' => 0,
            'Poll' => null,
         ];
         $P1DummyPkg = new class extends Packages {
            public function __construct () {}
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);

               return true;
            }
         };
         $ConnsP1 = new class ($p1State, $P1DummyPkg, $FreshProp, $cleanup) extends Connections implements Acceptor {
            // * Data
            private object $State;
            private Packages $DummyPkg;
            private ReflectionProperty $FreshProp;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, Packages $DummyPkg, ReflectionProperty $FreshProp, array &$cleanup)
            {
               $this->State = $State;
               $this->DummyPkg = $DummyPkg;
               $this->FreshProp = $FreshProp;
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               for ($k = 0; $k < 16; $k++) {
                  $c = @stream_socket_accept($Socket, 0);
                  if (is_resource($c) === false) {
                     break;
                  }
                  stream_set_blocking($c, false);
                  $this->cleanup[] = $c;
                  $this->State->burstAccepted++;
                  $this->State->Poll->add($c, Poll::EVENT_READ, $this->DummyPkg);
               }
               if ($this->State->pendingFd > 0) {
                  $this->State->pendingSurvivedStep4 = isSet($this->FreshProp->getValue($this->State->Poll)[$this->State->pendingFd]);
               }

               return true;
            }
         };
         $PollP1 = new Poll($ConnsP1);
         $Polls[] = $PollP1;
         $p1State->Poll = $PollP1;
         $PollP1->add($LP1, Poll::EVENT_CONNECT, $ConnsP1);
         $P1SlowPkg = new class extends Packages {
            public function __construct () {}
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               usleep(16_000); // > SLICE_NS (15 ms) -> Step 3 breaks leaving slot 1 in $freshPending!

               return true;
            }
         };
         $P1PendingPkg = new class ($p1State) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->State->pendingProbeRan++;

               return true;
            }
         };
         $P1FloodPkg = new class ($p1State, $addrP1, $P1SlowPkg, $P1PendingPkg, $P1DummyPkg, $cleanup) extends Packages {
            // * Data
            private object $State;
            private string $addr;
            private Packages $SlowPkg;
            private Packages $PendingPkg;
            private Packages $DummyPkg;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (
               object $State,
               string $addr,
               Packages $SlowPkg,
               Packages $PendingPkg,
               Packages $DummyPkg,
               array &$cleanup
            )
            {
               $this->State = $State;
               $this->addr = $addr;
               $this->SlowPkg = $SlowPkg;
               $this->PendingPkg = $PendingPkg;
               $this->DummyPkg = $DummyPkg;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $h = ++$this->State->hits;
               usleep(1_200);
               if ($h === 2) {
                  // Slot 0: slow ready socket; Slot 1: ready probe (moves to index 0 when slot 0 rotates!); Slots 2..255: 254 silent sockets
                  $spSlow = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($spSlow[0], false);
                  stream_set_blocking($spSlow[1], false);
                  fwrite($spSlow[1], 's');
                  $this->cleanup[] = $spSlow[0];
                  $this->cleanup[] = $spSlow[1];
                  $this->State->Poll->add($spSlow[0], Poll::EVENT_READ, $this->SlowPkg);

                  $spPend = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($spPend[0], false);
                  stream_set_blocking($spPend[1], false);
                  fwrite($spPend[1], 'p');
                  $this->cleanup[] = $spPend[0];
                  $this->cleanup[] = $spPend[1];
                  $this->State->pendingFd = (int) $spPend[0];
                  $this->State->Poll->add($spPend[0], Poll::EVENT_READ, $this->PendingPkg);

                  for ($j = 0; $j < 254; $j++) {
                     $spSil = stream_socket_server('udp://127.0.0.1:0', $eu, $su, STREAM_SERVER_BIND);
                     stream_set_blocking($spSil, false);
                     $this->cleanup[] = $spSil;
                     $this->State->Poll->add($spSil, Poll::EVENT_READ, $this->DummyPkg);
                  }
                  for ($j = 0; $j < 8; $j++) {
                     $c = @stream_socket_client("tcp://{$this->addr}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                     if (is_resource($c)) {
                        stream_set_blocking($c, false);
                        $this->cleanup[] = $c;
                     }
                  }
               }
               if ($h >= 40) {
                  $this->State->Poll->loop = false;
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'a');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $PollP1->add($pair[0], Poll::EVENT_READ, $P1FloodPkg);
         }
         $PollP1->defer(microtime(true) + 5.0, static function () use ($PollP1): void {
            $PollP1->loop = false;
         });
         $PollP1->loop();
         $PollP1->destroy();
         $flush();

         // (iv-b) Live Step 3 SLICE_NS overrun with 0 unserviced ready probes left (255 silent + 1 slow):
         //        $freshPending MUST be [] so Step 4 STILL admits a newly accepted liveness probe!
         $LP2 = stream_socket_server('tcp://127.0.0.1:0', $ep2, $sp2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         stream_set_blocking($LP2, false);
         $cleanup[] = $LP2;
         $addrP2 = stream_socket_get_name($LP2, false);
         $p2State = (object) [
            'hits' => 0,
            'newProbeAdmitted' => false,
            'newProbeRan' => 0,
            'Poll' => null,
         ];
         $P2ProbePkg = new class ($p2State) extends Packages {
            // * Data
            private object $State;
            public function __construct (object $State)
            {
               $this->State = $State;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->State->newProbeRan++;

               return true;
            }
         };
         $ConnsP2 = new class ($p2State, $P2ProbePkg, $FreshProp, $cleanup) extends Connections implements Acceptor {
            // * Data
            private object $State;
            private Packages $ProbePkg;
            private ReflectionProperty $FreshProp;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, Packages $ProbePkg, ReflectionProperty $FreshProp, array &$cleanup)
            {
               $this->State = $State;
               $this->ProbePkg = $ProbePkg;
               $this->FreshProp = $FreshProp;
               $this->cleanup = &$cleanup;
            }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $c = @stream_socket_accept($Socket, 0);
               if (is_resource($c)) {
                  stream_set_blocking($c, false);
                  $this->cleanup[] = $c;
                  $this->State->Poll->add($c, Poll::EVENT_READ, $this->ProbePkg);
                  $this->State->newProbeAdmitted = isSet($this->FreshProp->getValue($this->State->Poll)[(int) $c]);
               }

               return true;
            }
         };
         $PollP2 = new Poll($ConnsP2);
         $Polls[] = $PollP2;
         $p2State->Poll = $PollP2;
         $PollP2->add($LP2, Poll::EVENT_CONNECT, $ConnsP2);
         $P2FloodPkg = new class ($p2State, $addrP2, $P1SlowPkg, $P1DummyPkg, $cleanup) extends Packages {
            // * Data
            private object $State;
            private string $addr;
            private Packages $SlowPkg;
            private Packages $DummyPkg;
            /** @var array<int,resource> */
            private array $cleanup;
            /** @param array<int,resource> $cleanup */
            public function __construct (object $State, string $addr, Packages $SlowPkg, Packages $DummyPkg, array &$cleanup)
            {
               $this->State = $State;
               $this->addr = $addr;
               $this->SlowPkg = $SlowPkg;
               $this->DummyPkg = $DummyPkg;
               $this->cleanup = &$cleanup;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $h = ++$this->State->hits;
               usleep(1_200);
               if ($h === 2) {
                  // 255 silent 1-FD UDP sockets + 1 slow ready (ONLY ready entry in $probe -> 0 unserviced entries left!)
                  for ($j = 0; $j < 255; $j++) {
                     $spSil = stream_socket_server('udp://127.0.0.1:0', $eu, $su, STREAM_SERVER_BIND);
                     stream_set_blocking($spSil, false);
                     $this->cleanup[] = $spSil;
                     $this->State->Poll->add($spSil, Poll::EVENT_READ, $this->DummyPkg);
                  }
                  $spSlow = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($spSlow[0], false);
                  stream_set_blocking($spSlow[1], false);
                  fwrite($spSlow[1], 's');
                  $this->cleanup[] = $spSlow[0];
                  $this->cleanup[] = $spSlow[1];
                  $this->State->Poll->add($spSlow[0], Poll::EVENT_READ, $this->SlowPkg);

                  $c = @stream_socket_client("tcp://{$this->addr}", $e, $s, 1.0, STREAM_CLIENT_CONNECT);
                  if (is_resource($c)) {
                     stream_set_blocking($c, false);
                     @fwrite($c, 'live');
                     $this->cleanup[] = $c;
                  }
               }
               if ($h >= 40) {
                  $this->State->Poll->loop = false;
               }

               return true;
            }
         };
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'b');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
            $PollP2->add($pair[0], Poll::EVENT_READ, $P2FloodPkg);
         }
         $PollP2->defer(microtime(true) + 5.0, static function () use ($PollP2): void {
            $PollP2->loop = false;
         });
         $PollP2->loop();
         $PollP2->destroy();
         $flush();
         $freshPendingExactOk = $p1State->burstAccepted === 8
            && $p1State->pendingSurvivedStep4
            && $p1State->pendingProbeRan === 1
            && $p2State->newProbeAdmitted
            && $p2State->newProbeRan === 1;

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
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'd');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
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
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'z');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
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
         for ($i = 0; $i < 520; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            fwrite($pair[1], 'g');
            @fclose($pair[1]);
            $cleanup[] = $pair[0];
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
            description: 'Single blocking listener completes full 261-entry wave without freeze, multi-listener $ReadyListeners skips interleaved listener, Step 4 re-validates mutated listeners, Step 3 honors SLICE_NS & skips closed fresh sockets, Poll::track() oldest-half bound & exact $freshPending work, mid-wave destroy() zeroes $overloadNS, Fiber listener is spared, and Guard preserves primary exception',
            fallback: "ms3a={$ms3a} accM1={$acceptCountM1}@{$mState->receiveAtHit} step4=" . json_encode([$sibStep3Ran, $sibAccepted]) . " step3=" . json_encode([$slState->slowDispatches, $slState->closedTargetHits, $slState->acceptedInSameSlice]) . " trk=" . json_encode([$oldHalfFirstOk, $oldHalfBurstOk, $allProgFallbackOk, $pendHalfSafeOk]) . " pend=" . json_encode([$p1State->burstAccepted, $p1State->pendingSurvivedStep4, $p1State->pendingProbeRan, $p2State->newProbeAdmitted, $p2State->newProbeRan]) . " dBefore={$dState->beforeDestroy} fib=" . implode(',', $fibLog) . " caught={$caughtGuard}"
         )
            ->expect([
               $blockingFullWaveOk,
               $noDoubleAcceptMulti,
               $step4Revalidated,
               $step3BoundedAndSafe,
               $freshTrackBoundedOk,
               $freshPendingExactOk,
               $destroyMidWaveZero,
               $fibLog === ['fiber_got_client'],
               $caughtGuard === 'PRIMARY_INTERLEAVE_ERROR',
            ])
            ->to->be([true, true, true, true, true, true, true, true, true])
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
