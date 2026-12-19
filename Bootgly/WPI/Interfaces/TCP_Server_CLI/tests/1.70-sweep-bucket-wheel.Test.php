<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Io\Poll\Context;


/**
 * OL-POLL-7: `Connections::sweep()` O(due + active + expiring + carrying)
 * supervision invariants across both `Select` and `Poll`.
 *
 * Verifies:
 * - Untouched idle connections (supervised or `idleTimeout === 0`) incur zero
 *   initial or steady-state `inspect()` calls per sweep;
 * - Real `reading()` / `writing()` / `account()` enroll only active connections
 *   via monotonic `Packages::$epoch` / `$activeEpoch`, syncing watermarks once
 *   on the next tick and pruning immediately on `close()` / `release()`;
 * - Lazy-forward `SplMinHeap` bucket wheel keeps forward `$due` slides in place,
 *   updates `$minDue` and `$Heap->top()` accurately (including sole-bucket pop,
 *   multi-bucket ascending order, stale-top advancement, and self-stopping
 *   `watch(0)`), and expires silent peers at exact 1×;
 * - Only stateful decoders exposing a public `expire()` enter `$Expiring`,
 *   arming the sweep on unarmed loops (`idleTimeout === 0`), isolating throws,
 *   and honoring re-entrant sibling decoder swaps and cross-connection writes;
 * - Unsupervised fallback refuses `$due > 0` after `Connections::release()`,
 *   rejects stale FD reuse, deduplicates cross-phase peers, and self-heals
 *   bucket state in `supervise()` after direct `$Supervised = []` clears;
 * - Every new internal symbol added across `Connections`, `Connection`, and
 *   `Packages` is strictly `private` (SemVer PATCH BC).
 */
return new Test(
   description: 'TCP_Server_CLI Connections::sweep(): O(due + active + expiring) SplMinHeap wheel, monotonic epoch tracking, re-entrancy, and PATCH BC',
   test: function () {
      $OldEventProp = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
      $hadEvent = $OldEventProp->isInitialized();
      $OldEvent = $hadEvent ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldHandlerProp = new ReflectionProperty(SAPI::class, 'Handler');
      $hadHandler = $OldHandlerProp->isInitialized();
      $OldHandler = $hadHandler ? SAPI::$Handler : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMax = TCP_Server_CLI::$maxConnections;
      $oldDisplay = Display::$segments;
      $OldReporters = Throwables::$reporters;

      $connProps = [
         'Connections', 'ipConnections', 'pendingHandshakes', 'stats', 'errors',
         'reads', 'writes', 'read', 'written', 'accepted', 'closed', 'refused',
         'received', 'sent', 'Supervised', 'Buckets', 'Heap', 'queued',
         'minDue', 'Expiring', 'Sweeper', 'sweep', 'pressured', 'saturated',
         'saturatedRecently', 'memoryPressured', 'overloaded', 'overloadSeconds',
         'lastOverloadNS', 'drainingPressured', 'drainingEvictions',
         'lastDrainProbeNS', 'overflowTimer', 'overflowToken', 'OverflowLoop',
         'saturatedListeners', 'saturatedListenersRecently', 'listeners',
         'Lingering', 'SlowLingering', 'Carrying', 'Writing', 'Draining',
         'drainingMeta', 'reclaimExhaustedAt', 'stalledExhaustedAt', 'Selected',
      ];
      $savedStatics = [];
      foreach ($connProps as $prop) {
         $savedStatics[$prop] = new ReflectionProperty(Connections::class, $prop)->getValue(null);
      }
      $PkgActiveProp = new ReflectionProperty(Packages::class, 'active');
      $savedPkgActive = $PkgActiveProp->getValue(null);

      $DueProp = new ReflectionProperty(Connection::class, 'due');
      $BucketProp = new ReflectionProperty(Connection::class, 'bucket');
      $ExpiredWritesProp = new ReflectionProperty(Connection::class, 'expiredWrites');
      $PkgDecoderProp = new ReflectionProperty(Packages::class, 'Decoder');
      $GatheredProp = new ReflectionProperty(Packages::class, 'gathered');
      $GatheringProp = new ReflectionProperty(Packages::class, 'gathering');
      $PkgResetMethod = new ReflectionMethod(Packages::class, 'reset');
      $getStatic = static fn (string $prop): mixed => new ReflectionProperty(Connections::class, $prop)->getValue(null);

      $Loops = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
         ? [Select::class, Poll::class]
         : [Select::class];

      $Sockets = [];
      $Live = [];
      $AuxLoops = [];
      $Loop = null;
      Display::show(Display::NONE);

      $makeSpy = static function () use (&$Sockets, &$Live): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         $Conn = new class ($Pair[0], '127.0.0.1', 55000 + count($Live)) extends Connection {
            // * Metadata
            public int $inspects = 0;

            public function inspect (int $now): void
            {
               $this->inspects++;
               parent::inspect($now);
            }
         };
         Connections::$Connections[$Conn->id] = $Conn;
         $Live[] = $Conn;

         return [$Conn, $Pair[0], $Pair[1]];
      };

      $drainLive = static function () use (&$Live, &$Sockets): void {
         foreach ($Live as $C) {
            try {
               $C->close();
            }
            catch (Throwable) {}
         }
         $Live = [];
         foreach ($Sockets as $S) {
            if (is_resource($S)) {
               @fclose($S);
            }
         }
         $Sockets = [];
      };

      try {
         foreach ($Loops as $LoopClass) {
            $loopName = $LoopClass === Poll::class ? 'Poll' : 'Select';

            Timer::del();
            TCP_Server_CLI::$context = [];
            TCP_Server_CLI::$Decoder = null;
            TCP_Server_CLI::$Encoder = null;
            TCP_Server_CLI::$maxConnections = 0;
            Connections::$stats = false;
            SAPI::$Handler = static fn (): string => 'pong';

            $Server = new TCP_Server_CLI(Mode: Modes::Test);
            $Collection = new Connections($Server);
            $Loop = new $LoopClass($Collection);
            TCP_Server_CLI::$Event = $Loop;

            // @@ A) O(due + active): 128 idle supervised connections -> 0 initial
            //       and steady-state inspect() calls; 3 active connections (including
            //       cross-connection fanout during reading()) -> 1 inspect() each, then 0.
            TCP_Server_CLI::$connectionIdleTimeout = 60;
            $beforeCreate = time();
            $Pool = [];
            for ($i = 0; $i < 128; $i++) {
               $Pool[] = $makeSpy();
            }
            $afterCreate = time();

            /** @var array<int,array<int,Connection>> $Buckets */
            $Buckets = $getStatic('Buckets');
            /** @var null|SplMinHeap<int> $Heap */
            $Heap = $getStatic('Heap');
            $minDue = $getStatic('minDue');
            $preBucketedOk = count($getStatic('Supervised')) === 128
               && count($Buckets) >= 1
               && count($Buckets) <= ($afterCreate - $beforeCreate + 1)
               && $minDue >= $beforeCreate + 60
               && $minDue <= $afterCreate + 60
               && $Heap instanceof SplMinHeap
               && $Heap->top() === $minDue
               && $PkgActiveProp->getValue(null) === []
               && $getStatic('Expiring') === [];
            foreach ($Pool as [$C]) {
               $bucket = $BucketProp->getValue($C);
               if (
                  $bucket < $beforeCreate + 60
                  || $bucket > $afterCreate + 60
                  || $bucket !== $C->due
                  || isSet($Buckets[$bucket][spl_object_id($C)]) === false
               ) {
                  $preBucketedOk = false;
                  break;
               }
            }

            // Immediate sweep (NO warmup): 0 inspections on untouched idle peers
            Connections::sweep();
            $idleInspects = 0;
            foreach ($Pool as [$C]) {
               $idleInspects += $C->inspects;
            }
            $zeroInitialInspects = $idleInspects === 0
               && $PkgActiveProp->getValue(null) === [];

            // Real reading() + writing() + cross-connection fanout writing() inside handler
            [$Active0, $Sock0, $Peer0] = $Pool[7];
            [$Active1, $Sock1] = $Pool[91];
            [$Active2, $Sock2] = $Pool[103];
            SAPI::$Handler = static function () use ($Active2, &$Sock2): string {
               $Active2->writing($Sock2, null, 'fanout');

               return 'pong';
            };
            fwrite($Peer0, 'ping');
            $Active0->reading($Sock0);
            $Active1->writing($Sock1, null, 'push');
            SAPI::$Handler = static fn (): string => 'pong';
            $pkgActive = $PkgActiveProp->getValue(null);
            $activeEnrolled = count($pkgActive) === 3
               && isSet($pkgActive[spl_object_id($Active0)])
               && isSet($pkgActive[spl_object_id($Active1)])
               && isSet($pkgActive[spl_object_id($Active2)]);

            Connections::sweep();
            $activeOtherInspects = 0;
            foreach ($Pool as $idx => [$C]) {
               if ($idx !== 7 && $idx !== 91 && $idx !== 103) {
                  $activeOtherInspects += $C->inspects;
               }
            }
            $activeOnlyThree = $Active0->inspects === 1
               && $Active1->inspects === 1
               && $Active2->inspects === 1
               && $activeOtherInspects === 0
               && $PkgActiveProp->getValue(null) === [];

            $Active0->inspects = 0;
            $Active1->inspects = 0;
            $Active2->inspects = 0;
            Connections::sweep();
            $quietAfterActive = $Active0->inspects === 0
               && $Active1->inspects === 0
               && $Active2->inspects === 0;

            yield assert(
               assertion: $preBucketedOk && $zeroInitialInspects && $activeEnrolled && $activeOnlyThree && $quietAfterActive,
               description: "[{$loopName}] sweep() buckets 128 idle peers with tight \$minDue/\$Heap, runs 0 initial/idle inspect() calls, and inspects ONLY active peers (including fanout) once"
            );

            // @@ B) Reflection $due backdating, lazy-forward wheel, $minDue/$Heap
            //       pinning, sole-bucket lazy-slide, multi-bucket ordering, stale-top
            //       advancement, self-stopping watch(0), and Phase 4 re-entrancy.
            [$Victim] = $Pool[42];
            [$Slider, $SockSlide] = $Pool[55];
            [$LazyPop] = $Pool[66];
            $now = time();
            $Victim->used = $now - 60;
            $DueProp->setValue($Victim, $now);

            $origBucket = $now + 20;
            $Slider->used = $now - 30;
            $DueProp->setValue($Slider, $origBucket);
            $Slider->writing($SockSlide, null, 'slide');

            $DueProp->setValue($LazyPop, $now);
            $LazyPop->used = $now;
            $LazyPop->writes++;
            $LazyPop->inspect($now); // slides $due forward to $now + 60, stays lazily in bucket $now
            $lazyId = spl_object_id($LazyPop);
            $Buckets = $getStatic('Buckets');
            $lazyStayedBeforePop = $LazyPop->due >= $now + 60
               && $BucketProp->getValue($LazyPop) === $now
               && isSet($Buckets[$now][$lazyId])
               && $getStatic('minDue') === $now
               && $getStatic('Heap')?->top() === $now;

            foreach ($Pool as [$C]) {
               $C->inspects = 0;
            }
            $beforeSweep = time();
            Connections::sweep();
            $afterSweep = time();

            $otherBInspects = 0;
            foreach ($Pool as $idx => [$C]) {
               if ($idx !== 42 && $idx !== 55) {
                  $otherBInspects += $C->inspects;
               }
            }
            $victimId = spl_object_id($Victim);
            $sliderId = spl_object_id($Slider);
            $Buckets = $getStatic('Buckets');
            $Heap = $getStatic('Heap');
            $victimReaped = $Victim->inspects === 1
               && $Victim->status === Connections::STATUS_CLOSED
               && isSet($getStatic('Supervised')[$victimId]) === false
               && $BucketProp->getValue($Victim) === 0;
            $sliderLazyStayed = $Slider->inspects === 1
               && $Slider->status === Connections::STATUS_ESTABLISHED
               && $ExpiredWritesProp->getValue($Slider) === $Slider->writes
               && $Slider->due >= $beforeSweep + 60
               && $Slider->due <= $afterSweep + 60
               && $BucketProp->getValue($Slider) === $origBucket
               && isSet($Buckets[$origBucket][$sliderId]);
            $lazyRebucketedCleanly = $lazyStayedBeforePop
               && $LazyPop->inspects === 0
               && $LazyPop->status === Connections::STATUS_ESTABLISHED
               && $BucketProp->getValue($LazyPop) === $LazyPop->due
               && isSet($Buckets[$LazyPop->due][$lazyId]);
            $minDuePinned = $getStatic('minDue') === $origBucket
               && $Heap instanceof SplMinHeap
               && $Heap->top() === $origBucket;

            // Re-bucketed connection still expires at exact 1x once silent & due
            $LazyPop->used = time() - 60;
            $DueProp->setValue($LazyPop, time());
            Connections::sweep();
            $lazyExpiredAt1x = $LazyPop->inspects === 1
               && $LazyPop->status === Connections::STATUS_CLOSED
               && isSet($getStatic('Supervised')[$lazyId]) === false
               && $BucketProp->getValue($LazyPop) === 0;

            $drainLive();
            $Pool = [];

            // B2: Isolated sole-bucket lazy-slide ($Heap empties before re-bucket)
            [$Sole] = $makeSpy();
            $soleNow = time();
            $DueProp->setValue($Sole, $soleNow);
            $Sole->used = $soleNow;
            $Sole->writes++;
            $Sole->inspect($soleNow);
            $Sole->inspects = 0;
            Connections::sweep();
            $Heap = $getStatic('Heap');
            $Buckets = $getStatic('Buckets');
            $soleId = spl_object_id($Sole);
            $soleRebucketOk = $Sole->inspects === 0
               && $Sole->status === Connections::STATUS_ESTABLISHED
               && $BucketProp->getValue($Sole) === $Sole->due
               && isSet($Buckets[$Sole->due][$soleId])
               && $getStatic('minDue') === $Sole->due
               && $Heap instanceof SplMinHeap
               && $Heap->top() === $Sole->due;
            $drainLive();

            yield assert(
               assertion: $victimReaped && $sliderLazyStayed && $lazyRebucketedCleanly && $minDuePinned && $lazyExpiredAt1x && $otherBInspects === 0 && $soleRebucketOk,
               description: "[{$loopName}] Reflection \$due backdating, lazy-forward wheel, \$minDue/\$Heap recalculation, sole-bucket lazy-slide, and exact 1x expiry all hold"
            );

            // B3: Multi-bucket ascending order, self-stopping watch(0), re-entrant
            //     close/reschedule/throw, genuine Phase 4 early-return lingering, and
            //     stale-top heap advancement when an earlier bucket closes a sole later peer.
            [$PeerM2] = $makeSpy();
            [$PeerM1] = $makeSpy();
            [$PeerM0] = $makeSpy();
            [$PeerStop] = $makeSpy();
            [$PeerVictim] = $makeSpy();
            [$PeerResched] = $makeSpy();
            [$PeerSurvivor] = $makeSpy();
            [$PeerPhase4] = $makeSpy();

            $order = [];
            $reported = [];
            $victimRan = 0;
            $reschedRan = 0;
            $survivorRan = 0;
            Throwables::$reporters = [static function (Throwable $T) use (&$reported): void {
               $reported[] = $T->getMessage();
            }];

            $PeerM2->watch(10, static function () use (&$order, $PeerVictim, $PeerResched): void {
               $order[] = 't-2';
               $PeerVictim->close();
               $PeerResched->watch(30, static function (): void {});
               throw new RuntimeException('reentrant-watcher');
            });
            $PeerM1->watch(10, static function () use (&$order): void {
               $order[] = 't-1';
            });
            $PeerM0->watch(10, static function () use (&$order): void {
               $order[] = 't0';
            });
            $PeerStop->watch(10, static function () use ($PeerStop): void {
               $PeerStop->watch(0);
            });
            $PeerVictim->watch(10, static function () use (&$victimRan): void {
               $victimRan++;
            });
            $PeerResched->watch(10, static function () use (&$reschedRan): void {
               $reschedRan++;
            });
            $PeerSurvivor->watch(10, static function () use (&$survivorRan): void {
               $survivorRan++;
            });

            // Assign an early-return expiring decoder directly on ServerPackages::$Decoder
            // (bypassing Packages::$Decoder set hook -> NOT in $Expiring) so Phase 4 runs it!
            $EarlyDecoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (ServerPackages $Package): bool
               {
                  $Package->rejected = true;

                  return true;
               }
            };
            $PkgDecoderProp->setRawValue($PeerPhase4, $EarlyDecoder);
            $phase4NotInExpiring = isSet($getStatic('Expiring')[spl_object_id($PeerPhase4)]) === false;

            $dueNow = time();
            $DueProp->setValue($PeerM2, $dueNow - 2);
            $DueProp->setValue($PeerM1, $dueNow - 1);
            foreach ([$PeerM0, $PeerStop, $PeerVictim, $PeerResched, $PeerSurvivor, $PeerPhase4] as $C) {
               $DueProp->setValue($C, $dueNow);
               $C->inspects = 0;
            }
            $PeerM2->inspects = 0;
            $PeerM1->inspects = 0;

            Connections::sweep();
            Throwables::$reporters = $OldReporters;

            $Buckets = $getStatic('Buckets');
            $phase4OrderAndSafety = $phase4NotInExpiring
               && $order === ['t-2', 't-1', 't0']
               && $reported === ['reentrant-watcher']
               && $victimRan === 0
               && $PeerVictim->inspects === 0
               && $PeerVictim->status === Connections::STATUS_CLOSED
               && $BucketProp->getValue($PeerVictim) === 0
               && $PeerStop->inspects === 1
               && $PeerStop->status === Connections::STATUS_ESTABLISHED
               && $PeerStop->due === 0
               && $BucketProp->getValue($PeerStop) === 0
               && isSet($getStatic('Supervised')[spl_object_id($PeerStop)]) === false
               && isSet($Buckets[0]) === false
               && $reschedRan === 0
               && $PeerResched->inspects === 0
               && $PeerResched->status === Connections::STATUS_ESTABLISHED
               && $BucketProp->getValue($PeerResched) === $PeerResched->due
               && isSet($Buckets[$PeerResched->due][spl_object_id($PeerResched)])
               && $survivorRan === 1
               && $PeerSurvivor->inspects === 1
               && $BucketProp->getValue($PeerSurvivor) === $PeerSurvivor->due
               && $BucketProp->getValue($PeerM2) === $PeerM2->due
               && $PeerPhase4->inspects === 1
               && $PeerPhase4->status === Connections::STATUS_ESTABLISHED
               && $PeerPhase4->due === $dueNow
               && $BucketProp->getValue($PeerPhase4) === $dueNow
               && isSet($Buckets[$dueNow][spl_object_id($PeerPhase4)]);

            $drainLive();

            // Stale-top heap advancement: due bucket closes sole occupant of an
            // intermediate future bucket ($dueNow + 5) and itself, leaving only $dueNow + 40
            [$Closer] = $makeSpy();
            [$MidPeer] = $makeSpy();
            [$FarPeer] = $makeSpy();
            $staleNow = time();
            $Closer->watch(10, static function () use ($Closer, $MidPeer): void {
               $MidPeer->close();
               $Closer->close();
            });
            $DueProp->setValue($Closer, $staleNow);
            $DueProp->setValue($MidPeer, $staleNow + 5);
            $DueProp->setValue($FarPeer, $staleNow + 40);
            Connections::sweep();
            $Heap = $getStatic('Heap');
            $staleTopAdvanced = $Closer->status === Connections::STATUS_CLOSED
               && $MidPeer->status === Connections::STATUS_CLOSED
               && $FarPeer->status === Connections::STATUS_ESTABLISHED
               && isSet($getStatic('Buckets')[$staleNow + 5]) === false
               && isSet($getStatic('queued')[$staleNow + 5]) === false
               && $getStatic('minDue') === $staleNow + 40
               && $Heap instanceof SplMinHeap
               && $Heap->top() === $staleNow + 40;

            $drainLive();

            yield assert(
               assertion: $phase4OrderAndSafety && $staleTopAdvanced,
               description: "[{$loopName}] Multi-bucket ascending order, self-stopping watch(0), re-entrant close/reschedule/throw, genuine Phase 4 lingering, and stale-top heap advancement hold"
            );

            // @@ C) connectionIdleTimeout === 0: $Expiring admission/removal,
            //       Phase 2 throw isolation, Phase 2 re-entrant sibling swap (CORR-L1),
            //       unarmed-loop enlist(), loop-switch and __construct() resets.
            TCP_Server_CLI::$connectionIdleTimeout = 0;
            $ZeroIdle = [];
            for ($i = 0; $i < 16; $i++) {
               $ZeroIdle[] = $makeSpy();
            }
            [$ConnPub] = $makeSpy();
            [$ConnProt] = $makeSpy();
            [$ConnNone] = $makeSpy();
            [$ConnDetach] = $makeSpy();
            [$ConnReplace] = $makeSpy();
            [$ConnClosedDec] = $makeSpy();
            [$ConnClosingSwap] = $makeSpy();

            $armed = false;
            $PubDecoder = new class ($armed) implements Decoder {
               private bool $armed;

               public function __construct (bool &$armed)
               {
                  $this->armed = &$armed;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  return $this->armed;
               }
            };
            $PubDecoder2 = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  return false;
               }
            };
            $ProtDecoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               protected function expire (): bool
               {
                  return true;
               }
            };
            $NoExpireDecoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
            };

            $ConnPub->Decoder = $PubDecoder;
            $ConnProt->Decoder = $ProtDecoder;
            $ConnNone->Decoder = $NoExpireDecoder;
            $ConnDetach->Decoder = $PubDecoder;
            $detachEnrolled = isSet($getStatic('Expiring')[spl_object_id($ConnDetach)]);
            $ConnDetach->Decoder = null;
            $detachCleared = isSet($getStatic('Expiring')[spl_object_id($ConnDetach)]) === false;

            $ConnReplace->Decoder = $PubDecoder;
            $replaceEnrolled = isSet($getStatic('Expiring')[spl_object_id($ConnReplace)]);
            $ConnReplace->Decoder = $NoExpireDecoder;
            $replaceCleared = isSet($getStatic('Expiring')[spl_object_id($ConnReplace)]) === false;

            $ConnClosedDec->close();
            $ConnClosedDec->Decoder = $PubDecoder;
            $closedIgnored = isSet($getStatic('Expiring')[spl_object_id($ConnClosedDec)]) === false;

            // CORR-I1: non-established connection assigned another expiring decoder leaves $Expiring
            $ConnClosingSwap->Decoder = $PubDecoder;
            $closingEnrolled = isSet($getStatic('Expiring')[spl_object_id($ConnClosingSwap)]);
            $ConnClosingSwap->status = Connections::STATUS_CLOSING;
            $ConnClosingSwap->Decoder = $PubDecoder2;
            $closingRemoved = isSet($getStatic('Expiring')[spl_object_id($ConnClosingSwap)]) === false;

            $onlyPubExpiring = array_keys($getStatic('Expiring')) === [spl_object_id($ConnPub)]
               && $ConnPub->due === 0;

            $armed = true;
            Connections::sweep();
            $zeroIdleInspects = 0;
            foreach ($ZeroIdle as [$C]) {
               $zeroIdleInspects += $C->inspects;
            }
            $pubReaped = $ConnPub->inspects === 1
               && $ConnPub->status === Connections::STATUS_CLOSED
               && $getStatic('Expiring') === []
               && $ConnProt->inspects === 0
               && $ConnNone->inspects === 0
               && $ConnDetach->inspects === 0
               && $ConnReplace->inspects === 0
               && $zeroIdleInspects === 0;

            $drainLive();

            // Phase 2 throwing decoder isolation + Phase 2 re-entrant sibling swap (CORR-L1)
            [$ConnThrow] = $makeSpy();
            [$ConnAfterThrow] = $makeSpy();
            [$ConnSwapA] = $makeSpy();
            [$ConnSwapB] = $makeSpy();

            $phase2Reported = [];
            Throwables::$reporters = [static function (Throwable $T) use (&$phase2Reported): void {
               $phase2Reported[] = $T->getMessage();
            }];
            $ConnThrow->Decoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  throw new RuntimeException('phase2-throw');
               }
            };
            $ConnAfterThrow->Decoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  return true;
               }
            };
            $ConnSwapA->Decoder = new class ($ConnSwapB, $NoExpireDecoder) implements Decoder {
               private Connection $Sibling;
               private Decoder $Replacement;

               public function __construct (Connection $Sibling, Decoder $Replacement)
               {
                  $this->Sibling = $Sibling;
                  $this->Replacement = $Replacement;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  $this->Sibling->Decoder = $this->Replacement;

                  return false;
               }
            };
            $ConnSwapB->Decoder = $PubDecoder2;

            Connections::sweep();
            Throwables::$reporters = $OldReporters;
            $phase2IsolationOk = $phase2Reported === ['phase2-throw']
               && $ConnThrow->inspects === 1
               && $ConnAfterThrow->inspects === 1
               && $ConnAfterThrow->status === Connections::STATUS_CLOSED
               && $ConnSwapA->inspects === 1
               && $ConnSwapB->inspects === 0
               && isSet($getStatic('Expiring')[spl_object_id($ConnSwapB)]) === false;

            $drainLive();

            // enlist() on fresh unarmed loop (Sweeper = null) arms timer & preserves $Expiring;
            // loop switch & new Connections() reset all supervision statics cleanly
            $FreshLoop = new $LoopClass($Collection);
            $AuxLoops[] = $FreshLoop;
            new ReflectionProperty(Connections::class, 'Sweeper')->setValue(null, null);
            new ReflectionProperty(Connections::class, 'sweep')->setValue(null, 0);
            TCP_Server_CLI::$Event = $FreshLoop;
            [$ConnFresh] = $makeSpy();
            $ConnFresh->Decoder = $PubDecoder2;
            $enlistArmedFresh = $getStatic('Sweeper') === $FreshLoop
               && $getStatic('sweep') > 0
               && isSet($getStatic('Expiring')[spl_object_id($ConnFresh)]);

            // Loop switch resets all supervision & active state
            $OtherLoop = new $LoopClass($Collection);
            $AuxLoops[] = $OtherLoop;
            TCP_Server_CLI::$Event = $OtherLoop;
            TCP_Server_CLI::$connectionIdleTimeout = 60;
            [$ConnSwitch, $SockSwitch] = $makeSpy();
            $ConnSwitch->writing($SockSwitch, null, 'pre-switch');
            // Force a fresh loop switch on sweep()
            $ThirdLoop = new $LoopClass($Collection);
            $AuxLoops[] = $ThirdLoop;
            TCP_Server_CLI::$Event = $ThirdLoop;
            Connections::sweep();
            $loopSwitchReset = $getStatic('Sweeper') === $ThirdLoop
               && $getStatic('Supervised') === []
               && $getStatic('Buckets') === []
               && $getStatic('Heap') === null
               && $getStatic('queued') === []
               && $getStatic('minDue') === PHP_INT_MAX
               && $getStatic('Expiring') === []
               && $PkgActiveProp->getValue(null) === [];

            // new Connections() resets all supervision statics
            [$ConnBoot, $SockBoot] = $makeSpy();
            $ConnBoot->Decoder = $PubDecoder2;
            $ConnBoot->writing($SockBoot, null, 'pre-boot');
            $Collection = new Connections($Server);
            $ctorReset = $getStatic('Sweeper') === null
               && $getStatic('sweep') === 0
               && $getStatic('Supervised') === []
               && $getStatic('Buckets') === []
               && $getStatic('Heap') === null
               && $getStatic('queued') === []
               && $getStatic('minDue') === PHP_INT_MAX
               && $getStatic('Expiring') === []
               && $PkgActiveProp->getValue(null) === [];

            $drainLive();
            foreach ($AuxLoops as $Aux) {
               $Aux->destroy();
            }
            $AuxLoops = [];
            $Loop->destroy();
            $Loop = new $LoopClass($Collection);
            TCP_Server_CLI::$Event = $Loop;

            yield assert(
               assertion: $detachEnrolled && $detachCleared && $replaceEnrolled && $replaceCleared
                  && $closedIgnored && $closingEnrolled && $closingRemoved && $onlyPubExpiring
                  && $pubReaped && $phase2IsolationOk && $enlistArmedFresh && $loopSwitchReset && $ctorReset,
               description: "[{$loopName}] idleTimeout=0 \$Expiring admission/removal, Phase 2 throw & sibling-swap safety, unarmed-loop enlist(), and loop-switch/ctor resets all hold"
            );

            // @@ D) Active tracking edge cases: slow-lane account(), release() gathered
            //       stats, SEC-M1, SEC-M2, CORR-M1, CORR-M2, TEST-M1, TEST-H3, CORR-L2.
            TCP_Server_CLI::$connectionIdleTimeout = 60;

            // D1: Slow-lane account() via prefix writing() (exercises live drain()->reset()->account())
            [$ConnSlow, $SockSlow] = $makeSpy();
            $ConnSlow->writing($SockSlow, 2, 'abcdef');
            $slowEnrolled = isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnSlow)]);
            Connections::sweep();
            $slowSynced = $slowEnrolled
               && $ConnSlow->inspects === 1
               && $ExpiredWritesProp->getValue($ConnSlow) === $ConnSlow->writes
               && $PkgActiveProp->getValue(null) === [];

            // D1b: release() with non-empty $gathered under stats=true updates counters without re-enrolling $active
            [$ConnGather] = $makeSpy();
            $oldStats = Connections::$stats;
            Connections::$stats = true;
            $wBefore = $ConnGather->writes;
            $gwBefore = Connections::$writes;
            $gwnBefore = Connections::$written;
            $gsBefore = Connections::$sent;
            $GatheringProp->setValue($ConnGather, true);
            $GatheredProp->setValue($ConnGather, 'hello');
            $ConnGather->close();
            Connections::$stats = $oldStats;
            $gatherReleaseOk = $ConnGather->writes === $wBefore + 1
               && Connections::$writes === $gwBefore + 1
               && Connections::$written === $gwnBefore + 5
               && Connections::$sent === $gsBefore + 5
               && $PkgActiveProp->getValue(null) === [];

            // D2 (SEC-M1): close() prunes Packages::$active immediately; live reset() keeps it, closing reset() prunes it
            [$ConnPrune, $SockPrune] = $makeSpy();
            $ConnPrune->writing($SockPrune, null, 'prune');
            $pruneBefore = isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnPrune)]);
            $ConnPrune->close();
            $pruneAfter = isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnPrune)]) === false;

            [$ConnReset, $SockReset] = $makeSpy();
            $ConnReset->writing($SockReset, null, 'reset-test');
            $resetId = spl_object_id($ConnReset);
            $PkgResetMethod->invokeArgs($ConnReset, [&$SockReset]);
            $resetLiveKept = isSet($PkgActiveProp->getValue(null)[$resetId]);
            $ConnReset->status = Connections::STATUS_CLOSING;
            $PkgResetMethod->invokeArgs($ConnReset, [&$SockReset]);
            $resetClosingPruned = isSet($PkgActiveProp->getValue(null)[$resetId]) === false;
            $ConnReset->status = Connections::STATUS_ESTABLISHED;
            $ConnReset->close();

            // D3 (SEC-M2): Phase 2 cross-connection write to an already-inspected Phase 2 peer lands in next epoch
            [$ConnP2A, $SockP2A] = $makeSpy();
            [$ConnP2B] = $makeSpy();
            $ConnP2A->Decoder = $PubDecoder2;
            $ConnP2B->Decoder = new class ($ConnP2A, $SockP2A) implements Decoder {
               private Connection $Target;
               /** @var resource */
               private $Socket;

               /** @param resource $Socket */
               public function __construct (Connection $Target, $Socket)
               {
                  $this->Target = $Target;
                  $this->Socket = $Socket;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               public function expire (): bool
               {
                  $Socket = $this->Socket;
                  $this->Target->writing($Socket, null, 'cross-write');

                  return false;
               }
            };
            Connections::sweep();
            $secM2EnrolledNext = $ExpiredWritesProp->getValue($ConnP2A) < $ConnP2A->writes
               && isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnP2A)]);
            $ConnP2A->Decoder = null;
            $ConnP2B->Decoder = null;
            $ConnP2A->inspects = 0;
            Connections::sweep();
            $secM2SyncedNext = $secM2EnrolledNext
               && $ConnP2A->inspects === 1
               && $ExpiredWritesProp->getValue($ConnP2A) === $ConnP2A->writes;

            // D4 (CORR-M1): throwing single-request reading() AND nested reading()+sweep() preserve subsequent writing() enrollment
            [$ConnThrowR, $SockThrowR, $PeerThrowR] = $makeSpy();
            SAPI::$Handler = static function (): string {
               throw new RuntimeException('handler-boom');
            };
            fwrite($PeerThrowR, 'req1');
            $threw = false;
            try {
               $ConnThrowR->reading($SockThrowR);
            }
            catch (RuntimeException) {
               $threw = true;
            }
            SAPI::$Handler = static fn (): string => 'pong';
            Connections::sweep();
            $ConnThrowR->inspects = 0;
            $ConnThrowR->writing($SockThrowR, null, 'after-throw');
            $throwEnrolled = $threw && isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnThrowR)]);
            Connections::sweep();
            $throwSynced = $throwEnrolled
               && $ConnThrowR->inspects === 1
               && $ExpiredWritesProp->getValue($ConnThrowR) === $ConnThrowR->writes;

            [$ConnNest, $SockNest, $PeerNest] = $makeSpy();
            SAPI::$Handler = static function () use ($ConnNest, &$SockNest): string {
               Connections::sweep();
               $ConnNest->writing($SockNest, null, 'post-sweep');

               return '';
            };
            fwrite($PeerNest, 'req2');
            $ConnNest->reading($SockNest);
            SAPI::$Handler = static fn (): string => 'pong';
            $nestEnrolled = isSet($PkgActiveProp->getValue(null)[spl_object_id($ConnNest)]);
            $ConnNest->inspects = 0;
            Connections::sweep();
            $nestSynced = $nestEnrolled
               && $ConnNest->inspects === 1
               && $ExpiredWritesProp->getValue($ConnNest) === $ConnNest->writes;

            $drainLive();

            // D5 (CORR-M2 + TEST-M1): direct Connections::release() on established $due > 0 and on STATUS_CLOSING
            [$ConnRel, $SockRel] = $makeSpy();
            $relWatcherRan = 0;
            $ConnRel->watch(10, static function () use (&$relWatcherRan): void {
               $relWatcherRan++;
            });
            $relId = spl_object_id($ConnRel);
            $relBefore = isSet($getStatic('Supervised')[$relId])
               && $BucketProp->getValue($ConnRel) === $ConnRel->due
               && $getStatic('Heap') !== null;
            Connections::release($ConnRel);
            $relCleared = $relBefore
               && isSet($getStatic('Supervised')[$relId]) === false
               && $getStatic('Buckets') === []
               && $BucketProp->getValue($ConnRel) === 0
               && $getStatic('Heap') === null
               && $getStatic('queued') === []
               && $getStatic('minDue') === PHP_INT_MAX;
            $ConnRel->writing($SockRel, null, 'after-release');
            $ConnRel->inspects = 0;
            Connections::sweep();
            $relNotInspected = $relCleared
               && $ConnRel->inspects === 0
               && $relWatcherRan === 0;

            [$ConnRelClose] = $makeSpy();
            $ConnRelClose->Decoder = $PubDecoder2;
            $relCloseBefore = isSet($getStatic('Expiring')[spl_object_id($ConnRelClose)]);
            $ConnRelClose->status = Connections::STATUS_CLOSING;
            Connections::release($ConnRelClose);
            $relCloseCleared = $relCloseBefore
               && isSet($getStatic('Expiring')[spl_object_id($ConnRelClose)]) === false;
            $ConnRelClose->status = Connections::STATUS_ESTABLISHED;

            $drainLive();

            // D6 (TEST-H3): idleTimeout=0 active sync via $Connections[$fd], FD reuse safety, cross-phase dedup
            TCP_Server_CLI::$connectionIdleTimeout = 0;
            [$ConnZeroAct, $SockZeroAct] = $makeSpy();
            $ConnZeroAct->writing($SockZeroAct, null, 'zero-active');
            Connections::sweep();
            $zeroActiveSynced = $ConnZeroAct->due === 0
               && $ConnZeroAct->inspects === 1
               && $ExpiredWritesProp->getValue($ConnZeroAct) === $ConnZeroAct->writes;
            $staleOid = spl_object_id($ConnZeroAct);
            $ConnZeroAct->close();

            [$ConnReuse] = $makeSpy();
            $PkgActiveProp->setValue(null, [$staleOid => $ConnReuse->id]);
            Connections::sweep();
            $fdReuseSafe = $ConnReuse->inspects === 0
               && $PkgActiveProp->getValue(null) === [];
            $drainLive();

            // Cross-phase dedup: Phase 2 ($Expiring) + Phase 3 ($active) -> 1 inspect;
            //                    Phase 3 ($active) + Phase 4 (due bucket) -> 1 inspect + re-bucketed
            TCP_Server_CLI::$connectionIdleTimeout = 60;
            [$ConnDup23, $SockDup23] = $makeSpy();
            $ConnDup23->Decoder = $PubDecoder2;
            $ConnDup23->writing($SockDup23, null, 'dup23');
            Connections::sweep();
            $dedup23Ok = $ConnDup23->inspects === 1
               && $ExpiredWritesProp->getValue($ConnDup23) === $ConnDup23->writes;

            [$ConnDup34, $SockDup34] = $makeSpy();
            $DueProp->setValue($ConnDup34, time());
            $ConnDup34->writing($SockDup34, null, 'dup34');
            Connections::sweep();
            $dedup34Ok = $ConnDup34->inspects === 1
               && $ConnDup34->status === Connections::STATUS_ESTABLISHED
               && $BucketProp->getValue($ConnDup34) === $ConnDup34->due
               && isSet($getStatic('Buckets')[$ConnDup34->due][spl_object_id($ConnDup34)]);
            $drainLive();

            // D7 (CORR-L2): supervise() self-heals stale wheel after direct $Supervised = []
            [$ConnStale] = $makeSpy();
            $staleHadWheel = $getStatic('Buckets') !== [] && $getStatic('Heap') !== null;
            new ReflectionProperty(Connections::class, 'Supervised')->setValue(null, []);
            [$ConnFreshSup] = $makeSpy();
            $freshSupId = spl_object_id($ConnFreshSup);
            $Buckets = $getStatic('Buckets');
            $totalBucketEntries = 0;
            foreach ($Buckets as $B) {
               $totalBucketEntries += count($B);
            }
            $Heap = $getStatic('Heap');
            $superviseSelfHealed = $staleHadWheel
               && count($getStatic('Supervised')) === 1
               && $totalBucketEntries === 1
               && isSet($Buckets[$ConnFreshSup->due][$freshSupId])
               && $getStatic('minDue') === $ConnFreshSup->due
               && $Heap instanceof SplMinHeap
               && $Heap->top() === $ConnFreshSup->due;
            $drainLive();

            yield assert(
               assertion: $slowSynced && $gatherReleaseOk && $pruneBefore && $pruneAfter
                  && $resetLiveKept && $resetClosingPruned && $secM2SyncedNext && $throwSynced
                  && $nestSynced && $relNotInspected && $relCloseCleared && $zeroActiveSynced
                  && $fdReuseSafe && $dedup23Ok && $dedup34Ok && $superviseSelfHealed,
               description: "[{$loopName}] slow-lane account(), gathered release() stats, SEC-M1/M2, CORR-M1/M2/L2, FD reuse, and cross-phase dedup all hold"
            );

            // @@ E) Pre-close membership & post-close full emptiness + WeakReference GC
            TCP_Server_CLI::$connectionIdleTimeout = 60;
            [$ConnGC, $SockGC, $PeerGC] = $makeSpy();
            $ConnGC->Decoder = $PubDecoder2;
            fwrite($PeerGC, 'hi');
            $ConnGC->reading($SockGC);
            $gcId = spl_object_id($ConnGC);
            $preCloseMember = isSet($getStatic('Supervised')[$gcId])
               && $BucketProp->getValue($ConnGC) === $ConnGC->due
               && isSet($getStatic('Buckets')[$ConnGC->due][$gcId])
               && isSet($PkgActiveProp->getValue(null)[$gcId])
               && isSet($getStatic('Expiring')[$gcId]);
            $WeakGC = WeakReference::create($ConnGC);
            $ConnGC->close();
            array_pop($Live);
            unset($ConnGC);
            gc_collect_cycles();

            $postCloseEmpty = $WeakGC->get() === null
               && $getStatic('Supervised') === []
               && $getStatic('Buckets') === []
               && $getStatic('Heap') === null
               && $getStatic('queued') === []
               && $getStatic('minDue') === PHP_INT_MAX
               && $PkgActiveProp->getValue(null) === []
               && $getStatic('Expiring') === [];

            $drainLive();
            $Loop->destroy();
            $Loop = null;

            yield assert(
               assertion: $preCloseMember && $postCloseEmpty,
               description: "[{$loopName}] close() clears supervised, bucket wheel, heap, active, and expiring tables so GC collects immediately"
            );
         }

         // @@ F) Strict SemVer PATCH BC: every new symbol across Connections,
         //       Connection, and Packages is strictly private
         $privateProps = [
            Connections::class => ['Buckets', 'Heap', 'queued', 'minDue', 'Expiring', 'TakeActive', 'Bucket'],
            Connection::class => ['bucket', 'closeFlags', 'resetOnClose', 'gracefulOnClose', 'detached', 'Place', 'Harvest'],
            Packages::class => ['flags', 'reclaimIdle', 'peerClosed', 'activeEpoch', 'active', 'epoch', 'expiringClasses', 'bound', 'Expiring', 'Enlist'],
         ];
         $privateMethods = [
            Connections::class => ['locate', 'enqueue', 'place', 'enlist'],
            Connection::class => ['place', 'harvest'],
            Packages::class => ['bind', 'enlist'],
         ];
         $bcOk = $DueProp->isPublic()
            && $DueProp->isPrivateSet()
            && new ReflectionProperty(Packages::class, 'Decoder')->isPublic();
         foreach ($privateProps as $class => $names) {
            foreach ($names as $name) {
               if (new ReflectionProperty($class, $name)->isPrivate() === false) {
                  $bcOk = false;
               }
            }
         }
         foreach ($privateMethods as $class => $names) {
            foreach ($names as $name) {
               if (new ReflectionMethod($class, $name)->isPrivate() === false) {
                  $bcOk = false;
               }
            }
         }

         yield assert(
            assertion: $bcOk,
            description: 'Strict SemVer PATCH BC: every new property and method across Connections, Connection, and Packages is private'
         );
      }
      finally {
         $drainLive();
         foreach ($AuxLoops as $Aux) {
            try {
               $Aux->destroy();
            }
            catch (Throwable) {}
         }
         if ($Loop !== null) {
            try {
               $Loop->destroy();
            }
            catch (Throwable) {}
         }
         if ($hadEvent && $OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         else {
            // ! Typed static `$Event` cannot be unset once initialized: leave a
            //   clean, non-destroyed, zero-timer `Select` loop before restoring
            //   `Connections` statics so subsequent specs never see a destroyed loop.
            $IdleServer = new TCP_Server_CLI(Mode: Modes::Test);
            $IdleConnections = new Connections($IdleServer);
            TCP_Server_CLI::$Event = new Select($IdleConnections);
         }
         foreach ($savedStatics as $prop => $val) {
            new ReflectionProperty(Connections::class, $prop)->setValue(null, $val);
         }
         $PkgActiveProp->setValue(null, $savedPkgActive);
         Throwables::$reporters = $OldReporters;
         Display::show($oldDisplay);
         Timer::del();
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxConnections = $oldMax;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($hadHandler && $OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
      }
   }
);
