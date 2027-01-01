<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Fibers\State;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections as TCPConnections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Authentications\Basic;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header as RequestHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\JSON;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Plaintext;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Route\Params;


/**
 * Pins every optimization invariant introduced in the deferred HTTP floor
 * series (`C1`–`C7`) and its Round 1 adversarial fixes:
 * - `C1`: `Response::loop()` outer `try/finally` mid-job `FiberExit` unwind,
 *   single-unwind guarantee when teardown throws, and contained Resource error.
 * - `C2`: `Resources::$portable` O(1) `fork()` fast path vs mounted instances,
 *   `View` propagation, factory-returned `View`, and `remove()`/`reset()`.
 * - `C3`: `Cancellation::open()` `Fiber` fast path (matching/mismatched ref,
 *   case-insensitive `watch()`/`register()`), `Ownership`/`Cancellation`
 *   `$unwatched` invalidation, `Exchange::$AliasRefs` reuse + GC eviction, and
 *   combined 1-call `$Unbind`.
 * - `C4`: `Request::capture()` streamed `Raw\Stream` body guard, `Request::clean()`
 *   with custom non-`Stream` `Body` subclass, `Encoder_::$FastDeferred` fallback
 *   matrix & hook-assigned credential scrub.
 * - `C5`: scalar-to-array `$Ticks` spill (`int|array`), `Fibers::step()`
 *   parallel wave arrays + `State::$running` scalar check + frame-local `$gcMasked`,
 *   `Fibers::clean()` snapshotted `$bindingId` & `$LocalTokens` drain &
 *   `&$GenBindings` by-ref & async GC-throw drain, `Fibers::delay(..., true)`
 *   masked path, and re-entrant `Fibers::advance()`/`execute()` stack-local parity.
 * - `C6`: `Response::bind()`/`unbind()` restoration when Route state mutates,
 *   and `Response::$PoolWeakRefs` lockstep + identity recovery.
 * - `C7`: `Router::PARAM_CHARSETS` (`<int>`, `<alpha>`, `<alphanum>`, `<slug>`,
 *   `<uuid>` fallback, 2-segment fast path, HEAD fallback, `$Result === $Response`
 *   vs new Response adoption), `Params::__get()` null preservation, and
 *   `Response\Raw\Header::build()` split MRU + rollover + secret/`BINARY_FIELD`.
 */
return new Test(
   description: 'Deferred HTTP floor optimization invariants (C1-C7) and security/lifecycle guards',
   test: function () {
      // ======================================================================
      // C1 — Response::loop() single unwind, FiberExit unwind & contained release
      // ======================================================================
      $LoopFn = Closure::bind(static fn (array $job) => Response::loop($job), null, Response::class);
      $PkgStub = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();

      $singleUnwindOk = true;
      foreach ([false, true] as $useUnwindPath) {
         $cleanCalls = 0;
         $ReqThrow = new class($cleanCalls) extends Request {
            // * Data
            private int $calls;
            public function __construct (int &$calls)
            {
               $this->calls = &$calls;
               parent::__construct();
            }
            public function clean (bool $release = true): void
            {
               $this->calls++;
               throw new RuntimeException("clean-boom-{$this->calls}");
            }
         };
         $Res = new Response;
         (new ReflectionProperty(Response::class, 'Request'))->setValue($Res, $ReqThrow);
         if ($useUnwindPath) {
            (new ReflectionProperty(Response::class, 'budget'))->setValue($Res, 1);
         }
         $Can = Cancellation::open(new stdClass);
         $Can->finish();
         $F = new Fiber($LoopFn);
         $Ref = WeakReference::create($F);
         $caughtMsg = '';
         try {
            $F->start([static fn ($R) => null, $Res, $PkgStub, 'en_US', $Can, null, false, $useUnwindPath ? 1 : 0, null, 'DETACH', $Ref]);
         }
         catch (RuntimeException $Exception) {
            $caughtMsg = $Exception->getMessage();
         }
         if ($cleanCalls !== 1 || $caughtMsg !== 'clean-boom-1') {
            $singleUnwindOk = false;
         }
      }

      // Mid-job FiberExit unwinds via outer finally once
      $exitCleanCalls = 0;
      $ReqExit = new class($exitCleanCalls) extends Request {
         // * Data
         private int $calls;
         public function __construct (int &$calls)
         {
            $this->calls = &$calls;
            parent::__construct();
         }
         public function clean (bool $release = true): void
         {
            $this->calls++;
            parent::clean($release);
         }
      };
      $ResExit = new Response;
      (new ReflectionProperty(Response::class, 'Request'))->setValue($ResExit, $ReqExit);
      $CanExit = Cancellation::open(new stdClass);
      $FExit = new Fiber($LoopFn);
      $RefExit = WeakReference::create($FExit);
      $FExit->start([static function ($R): void {
         Fiber::suspend('mid-job');
      }, $ResExit, $PkgStub, 'pt_BR', $CanExit, null, false, 0, null, 'DETACH', $RefExit]);
      $FExit = null;
      $fiberExitOk = $exitCleanCalls === 1 && $CanExit->cancelled === true;

      // Throwing Resource::release() on straight-line path is contained & unbinds locale,
      // and parking onto an empty Pool self-heals stale PoolWeakRefs left by external resets.
      $PoolProp = new ReflectionProperty(Response::class, 'Pool');
      $PoolWeakProp = new ReflectionProperty(Response::class, 'PoolWeakRefs');
      $savedReporters = Throwables::$reporters;
      $savedC1Pool = $PoolProp->getValue();
      $savedC1Weak = $PoolWeakProp->getValue();
      $reported = [];
      $relLocale = null;
      $poppedMatches = false;
      try {
         $PoolProp->setValue(null, []);
         $PoolWeakProp->setValue(null, [WeakReference::create(new stdClass)]);
         Throwables::$reporters = [
            static function (Throwable $Throwable, array $context) use (&$reported): void {
               $reported[] = [$context['phase'] ?? '', $Throwable->getMessage()];
            },
         ];
         $ResRel = new Response;
         $ResRel->Resources->define('boom', static fn (): Resource => new class extends Resource {
            public function clean (): void
            {
               throw new RuntimeException('res-release-boom');
            }
         });
         $ResRel->Resources->fetch('boom');
         $ResRel->send('ok');
         $CanRel = Cancellation::open(new stdClass);
         $PkgRel = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
         $PkgRel->Socket = null;
         $FRel = new Fiber($LoopFn);
         $RefRel = WeakReference::create($FRel);
         $FRel->start([static function ($R) use (&$relLocale): void {
            $relLocale = Language::resolve();
         }, $ResRel, $PkgRel, 'fr_FR', $CanRel, null, false, 0, null, 'DETACH', $RefRel]);
         $poolAfter = $PoolProp->getValue();
         $weakAfter = $PoolWeakProp->getValue();
         $poppedMatches = count($poolAfter) === 1
            && count($weakAfter) === 1
            && $poolAfter[0] === $FRel
            && $weakAfter[0]->get() === $FRel;
      }
      finally {
         $PoolProp->setValue(null, $savedC1Pool);
         $PoolWeakProp->setValue(null, $savedC1Weak);
         Throwables::$reporters = $savedReporters;
      }
      $releaseContainedOk = $relLocale === 'fr_FR'
         && $reported === [['Resources', 'res-release-boom']]
         && $poppedMatches;

      yield assert(
         assertion: $singleUnwindOk && $fiberExitOk && $releaseContainedOk,
         description: 'C1: Response::loop() single-unwind on teardown throws, mid-job FiberExit unwind, and contained Resource::release() with Pool/PoolWeakRefs lockstep'
      );

      // ======================================================================
      // C2 — Resources::$portable O(1) fork() vs mounted instances & Views
      // ======================================================================
      $PortableProp = new ReflectionProperty(Resources::class, 'portable');
      $AttachNoop = static fn (Resource $Res): Resource => $Res;
      $R0 = (new Response)->Resources;
      $initNotPortable = $PortableProp->getValue($R0) === false;
      $Fork0 = $R0->fork($AttachNoop, new Response);
      $fork0Ok = $PortableProp->getValue($Fork0) === false && $Fork0->fetch('Plaintext') instanceof Resource;

      // View fetched with layout/shared flips portable=true and propagates on fork()
      $R1 = (new Response)->Resources;
      /** @var View $V1 */
      $V1 = $R1->fetch('View');
      $V1->share(['k' => 'v']);
      $viewPortable = $PortableProp->getValue($R1) === true;
      $Fork1 = $R1->fork($AttachNoop, new Response);
      /** @var View $Fork1View */
      $Fork1View = $Fork1->fetch('View');
      $viewPropagated = $Fork1View !== $V1 && $Fork1View->shared === ['k' => 'v'];

      // Factory returning a View under a custom key also marks portable=true
      $R2 = (new Response)->Resources;
      $R2->define('CustomView', static fn (): Resource => new View(new Response));
      $factoryBefore = $PortableProp->getValue($R2) === false;
      $CustomV = $R2->fetch('CustomView');
      $factoryAfter = $CustomV instanceof View && $PortableProp->getValue($R2) === true;

      // User-mounted instance marks portable=true; reset() restores false
      $R3 = (new Response)->Resources;
      $Mounted = new class extends Resource {
         public int $tag = 7;
      };
      $R3->set('custom', $Mounted);
      $mountedPortable = $PortableProp->getValue($R3) === true;
      $Fork3 = $R3->fork($AttachNoop, new Response);
      $fork3Carried = $Fork3->fetch('custom') === $Mounted && $Fork3->fetch('custom')->tag === 7;
      $R3->reset();
      $resetClean = $PortableProp->getValue($R3) === false;

      yield assert(
         assertion: $initNotPortable && $fork0Ok && $viewPortable && $viewPropagated
            && $factoryBefore && $factoryAfter && $mountedPortable && $fork3Carried && $resetClean,
         description: 'C2: Resources::$portable tracks View, factory-returned View, mounted instances, and refreshes on reset()'
      );

      // ======================================================================
      // C3 — Cancellation Fiber fast path, unwatched reset, Exchange::$AliasRefs
      // ======================================================================
      $FCan = new Fiber(static function (): void { Fiber::suspend(); });
      $FCan->start();
      $MatchingRef = WeakReference::create($FCan);
      $TokMatch = Cancellation::open($FCan, $MatchingRef);
      $FirstAliasProp = new ReflectionProperty(Cancellation::class, 'FirstAlias');
      $matchReused = $FirstAliasProp->getValue($TokMatch) === $MatchingRef;
      $TokMatch->finish();

      $WrongRef = WeakReference::create(new stdClass);
      $TokMismatch = Cancellation::open($FCan, $WrongRef);
      $mismatchReplaced = $FirstAliasProp->getValue($TokMismatch) !== $WrongRef
         && $FirstAliasProp->getValue($TokMismatch)->get() === $FCan;
      $TokMismatch->finish();

      // Case-insensitive Fiber watch + register + unwatched cache invalidation
      $CanWatchedProp = new ReflectionProperty(Cancellation::class, 'watched');
      $CanUnwatchedProp = new ReflectionProperty(Cancellation::class, 'unwatched');
      $CanTrackedProp = new ReflectionProperty(Cancellation::class, 'tracked');
      $CanFiberWatchedProp = new ReflectionProperty(Cancellation::class, 'fiberWatched');
      $CanFiberReaderProp = new ReflectionProperty(Cancellation::class, 'fiberReader');
      $CanReadersProp = new ReflectionProperty(Cancellation::class, 'Readers');
      $CanClearersProp = new ReflectionProperty(Cancellation::class, 'Clearers');
      $savedCanWatched = $CanWatchedProp->getValue();
      $savedCanUnwatched = $CanUnwatchedProp->getValue();
      $savedCanTracked = $CanTrackedProp->getValue();
      $savedCanFiberWatched = $CanFiberWatchedProp->getValue();
      $savedCanFiberReader = $CanFiberReaderProp->getValue();
      $savedCanReaders = $CanReadersProp->getValue();
      $savedCanClearers = $CanClearersProp->getValue();
      $fiberReaderCaseOk = false;
      try {
         $CanWatchedProp->setValue(null, []);
         $CanUnwatchedProp->setValue(null, []);
         $CanTrackedProp->setValue(null, false);
         $CanFiberWatchedProp->setValue(null, false);
         $CanFiberReaderProp->setValue(null, false);

         $LateTarget = new class {};
         Cancellation::watch(stdClass::class);
         $TokUnw = Cancellation::open($LateTarget);
         $cachedUnwatched = isSet($CanUnwatchedProp->getValue()[$LateTarget::class]) && $CanTrackedProp->getValue() === false;
         $TokUnw->finish();

         Cancellation::watch($LateTarget::class);
         $unwatchedCleared = $CanUnwatchedProp->getValue() === [];
         $TokNow = Cancellation::open($LateTarget);
         $nowTracked = $CanTrackedProp->getValue() === true;
         $TokNow->finish();

         $CanTrackedProp->setValue(null, false);
         Cancellation::watch('fiber');
         $fiberCaseInsensitive = $CanFiberWatchedProp->getValue() === true;
         $TokFib = Cancellation::open($FCan);
         $fiberTracked = $CanTrackedProp->getValue() === true;
         $TokFib->finish();

         $readerCalls = 0;
         Cancellation::register('fiber', static function (object $Owner) use (&$readerCalls): null|Cancellation {
            $readerCalls++;
            return null;
         });
         $FProbeReader = new Fiber(static function (): void { Fiber::suspend(); });
         $FProbeReader->start();
         Cancellation::fetch($FProbeReader);
         $fiberReaderCaseOk = $CanFiberReaderProp->getValue() === true && $readerCalls === 1;
      }
      finally {
         $CanWatchedProp->setValue(null, $savedCanWatched);
         $CanUnwatchedProp->setValue(null, $savedCanUnwatched);
         $CanTrackedProp->setValue(null, $savedCanTracked);
         $CanFiberWatchedProp->setValue(null, $savedCanFiberWatched);
         $CanFiberReaderProp->setValue(null, $savedCanFiberReader);
         $CanReadersProp->setValue(null, $savedCanReaders);
         $CanClearersProp->setValue(null, $savedCanClearers);
      }

      // Ownership::$unwatched reset on late watch()
      $OwnWatchedProp = new ReflectionProperty(Ownership::class, 'watched');
      $OwnUnwatchedProp = new ReflectionProperty(Ownership::class, 'unwatched');
      $OwnTrackedProp = new ReflectionProperty(Ownership::class, 'tracked');
      $savedOwnWatched = $OwnWatchedProp->getValue();
      $savedOwnUnwatched = $OwnUnwatchedProp->getValue();
      $savedOwnTracked = $OwnTrackedProp->getValue();
      try {
         $OwnWatchedProp->setValue(null, []);
         $OwnUnwatchedProp->setValue(null, []);
         $OwnTrackedProp->setValue(null, false);
         $OwnScope = new class {};
         $OwnDisc = new class implements Disconnecting {
            public function disconnect (): void {}
         };
         Ownership::watch(stdClass::class);
         Ownership::join($OwnScope, $OwnDisc);
         $ownCached = isSet($OwnUnwatchedProp->getValue()[$OwnScope::class]) && $OwnTrackedProp->getValue() === false;
         Ownership::watch($OwnScope::class);
         $ownResetAndTracked = $OwnUnwatchedProp->getValue() === [] && $OwnTrackedProp->getValue() === true;
         Ownership::close($OwnScope);
      }
      finally {
         $OwnWatchedProp->setValue(null, $savedOwnWatched);
         $OwnUnwatchedProp->setValue(null, $savedOwnUnwatched);
         $OwnTrackedProp->setValue(null, $savedOwnTracked);
      }

      // Exchange::$AliasRefs reuse across live connections + GC eviction + combined $Unbind
      $AliasRefsProp = new ReflectionProperty(Exchange::class, 'AliasRefs');
      $ExFirstProp = new ReflectionProperty(Exchange::class, 'FirstAlias');
      $ReqA = new Request;
      $ReqB = new Request;
      $ExA1 = Exchange::open($ReqA);
      $ExB1 = Exchange::open($ReqB);
      $RefA1 = $ExFirstProp->getValue($ExA1);
      (new ReflectionMethod(Exchange::class, 'record'))->invoke($ExA1, $ReqB);
      $ExA1->finish(200);
      // Re-opening on ReqA reuses the exact same WeakReference
      $ExA2 = Exchange::open($ReqA);
      $refReused = $ExFirstProp->getValue($ExA2) === $RefA1;
      // ReqB's active Exchange ($ExB1) was NOT unbound by $ExA1->finish()
      $siblingIntact = Exchange::fetch($ReqB) === $ExB1;
      $ExA2->finish(200);
      $ExB1->finish(200);
      $WeakReqA = WeakReference::create($ReqA);
      $ReqA = $ReqB = $ExA1 = $ExA2 = $ExB1 = $RefA1 = null;
      gc_collect_cycles();
      $aliasEvicted = $WeakReqA->get() === null;

      yield assert(
         assertion: $matchReused && $mismatchReplaced && $cachedUnwatched && $unwatchedCleared
            && $nowTracked && $fiberCaseInsensitive && $fiberTracked && $fiberReaderCaseOk
            && $ownCached && $ownResetAndTracked && $refReused && $siblingIntact && $aliasEvicted,
         description: 'C3: Cancellation Fiber fast path, case-insensitive watch/register, Ownership/Cancellation unwatched reset, and Exchange AliasRefs + combined Unbind'
      );

      // ======================================================================
      // C4 — Request::capture() streamed Stream, CustomBody clean(), FastDeferred matrix
      // ======================================================================
      // Streamed HTTP/2 Raw\Stream body never invokes Stream::__get('raw') in capture()
      $ReqStream = new Request;
      $StreamBody = new Stream;
      $StreamBody->attach((new ReflectionClass(Reader::class))->newInstanceWithoutConstructor());
      (new ReflectionProperty(Request::class, 'Body'))->setValue($ReqStream, $StreamBody);
      (new ReflectionProperty(Request::class, 'stream'))->setValue($ReqStream, 1);
      $CapturedStream = $ReqStream->capture();
      $captureStreamOk = $CapturedStream instanceof Request && $CapturedStream->Body instanceof Stream;
      $CapturedStream->clean();
      $StreamBody->detach();
      // Drop all Stream instances so Body::$specialized returns to 0 before CustomBody probes
      $ReqStream = $StreamBody = $CapturedStream = null;
      $specializedZeroOk = (new ReflectionProperty(Body::class, 'specialized'))->getValue() === 0;

      // Custom non-Stream Body subclass detaches and is replaced by clean(true) even at specialized === 0
      $CustomBodyClass = new class extends Body {
         public bool $detached = false;
         public function detach (): void
         {
            $this->detached = true;
            parent::detach();
         }
      };
      $ReqClean = new Request;
      $CustomB = clone $CustomBodyClass;
      (new ReflectionProperty(Request::class, 'Body'))->setValue($ReqClean, $CustomB);
      $ReqClean->clean(true);
      $customCleanOk = $specializedZeroOk && $CustomB->detached === true && $ReqClean->Body::class === Body::class;

      // Encoder_::$FastDeferred fast path (1 -> 0) + hook-assigned credentials + fallback matrix (2)
      (new ReflectionMethod(Encoder_::class, 'bind'))->invoke(null);
      /** @var Closure(Request):int $FastDeferred */
      $FastDeferred = (new ReflectionProperty(Encoder_::class, 'FastDeferred'))->getValue();
      $TaintedProp = new ReflectionProperty(Request::class, 'tainted');
      $AuthUserProp = new ReflectionProperty(Request::class, 'authUsername');
      $AuthPassProp = new ReflectionProperty(Request::class, 'authPassword');
      $AuthTokProp = new ReflectionProperty(Request::class, 'authToken');
      $HeaderObjProp = new ReflectionProperty(Request::class, 'headerObjects');
      $savedHeaderObj = $HeaderObjProp->getValue();
      $fastPathOk = false;
      $fallbacksOk = true;
      try {
         // Reset one-way headerObjects flag BEFORE running $FastDeferred fast path
         $HeaderObjProp->setValue(null, false);
         $ReqFast = new Request;
         $ReqFast->Header->define("Host: localhost\r\n");
         $ReqFast->Body->raw = 'payload';
         $ReqFast->username = 'alice';
         $ReqFast->password = 's3cr3t-basic';
         $AuthTokProp->setValue($ReqFast, 's3cr3t-bearer');
         $rFirst = $FastDeferred($ReqFast);
         $rSecond = $FastDeferred($ReqFast);
         $fastPathOk = $rFirst === 1
            && $rSecond === 0
            && $TaintedProp->getValue($ReqFast) === true
            && $ReqFast->Body->raw === ''
            && $ReqFast->Header->raw === ''
            && $AuthUserProp->getValue($ReqFast) === ''
            && $AuthPassProp->getValue($ReqFast) === ''
            && $AuthTokProp->getValue($ReqFast) === '';

         // Every disqualifying condition must return 2 (fallback to $DrainHead), including customBody at specialized === 0
         $cases = [
            'fields' => static function (Request $R): void { (new ReflectionProperty(Request::class, '_fields'))->setValue($R, ['k' => 'v']); },
            'authCreds' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'AuthCredentials'))->setValue($R, new Basic('u', 'p')); },
            'identity' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'identity'))->setValue($R, 'id'); },
            'claims' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'claims'))->setValue($R, ['sub' => '1']); },
            'tokenHeaders' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'tokenHeaders'))->setValue($R, ['alg' => 'HS256']); },
            'headerBodies' => static function (Request $R): void { $R->Header->Bodies = new Bodies; },
            'customHeader' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'Header'))->setValue($R, new class extends RequestHeader {}); },
            'streamingBody' => static function (Request $R): void { $R->Body->streaming = true; },
            'customBody' => static function (Request $R) use ($CustomBodyClass): void { (new ReflectionProperty(Request::class, 'Body'))->setValue($R, clone $CustomBodyClass); },
            'h2Stream' => static function (Request $R): void { (new ReflectionProperty(Request::class, 'stream'))->setValue($R, 3); },
            'pinned' => static function (Request $R): void { $R->pin(); },
         ];
         foreach ($cases as $setup) {
            $Probe = new Request;
            $setup($Probe);
            if ($FastDeferred($Probe) !== 2) {
               $fallbacksOk = false;
            }
            $Probe->Header->Bodies?->release();
            $Probe->Header->Bodies = null;
         }
         $HeaderObjProp->setValue(null, true);
         if ($FastDeferred(new Request) !== 2) {
            $fallbacksOk = false;
         }
      }
      finally {
         $HeaderObjProp->setValue(null, $savedHeaderObj);
      }

      // End-to-end Encoder_::encode() deferred exit exercises $FastDeferred + Decoder_::$Tainted
      $SavedEncReq = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $SavedEncRes = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $SavedEncRtr = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $SavedEncHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $SavedEncObj = $HeaderObjProp->getValue();
      $e2eEncodeOk = false;
      try {
         $HeaderObjProp->setValue(null, false);
         $ReqEnc = new Request;
         $ReqEnc->Header->define("Host: localhost\r\n");
         $ReqEnc->Body->raw = 'live-body';
         $ReqEnc->username = 'bob';
         $ReqEnc->password = 'live-secret';
         $ResEnc = new Response;
         $DeferredProp = new ReflectionProperty(Response::class, 'deferred');
         $ConnEnc = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
         $ConnEnc->decoded = $ReqEnc;
         HTTP_Server_CLI::$Request = $ReqEnc;
         HTTP_Server_CLI::$Response = $ResEnc;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Handler = static function (Request $Q, Response $S) use ($DeferredProp): Response {
            $DeferredProp->setValue($S, true);

            return $S;
         };
         $encLen = null;
         $out1 = Encoder_::encode($ConnEnc, $encLen);
         $TaintedMap = (new ReflectionProperty(Decoder_::class, 'Tainted'))->getValue();
         $firstTainted = $TaintedMap !== null && isSet($TaintedMap[$ReqEnc]) && $TaintedProp->getValue($ReqEnc) === true;
         $ReqEnc->Body->raw = 'second-body';
         $out2 = Encoder_::encode($ConnEnc, $encLen);
         $e2eEncodeOk = $out1 === '' && $out2 === ''
            && $firstTainted
            && $ReqEnc->Body->raw === ''
            && $ReqEnc->Header->raw === ''
            && $AuthUserProp->getValue($ReqEnc) === ''
            && $AuthPassProp->getValue($ReqEnc) === '';
      }
      finally {
         $HeaderObjProp->setValue(null, $SavedEncObj);
         HTTP_Server_CLI::$Request = $SavedEncReq ?? new Request;
         HTTP_Server_CLI::$Response = $SavedEncRes ?? new Response;
         HTTP_Server_CLI::$Router = $SavedEncRtr ?? new Router;
         SAPI::$Handler = $SavedEncHandler ?? static fn (Request $Q, Response $S): Response => $S;
      }

      yield assert(
         assertion: $captureStreamOk && $customCleanOk && $fastPathOk && $fallbacksOk && $e2eEncodeOk,
         description: 'C4: Request::capture() streamed Stream safety, CustomBody clean(), and Encoder_::$FastDeferred fast path, E2E encode & fallback matrix'
      );

      // ======================================================================
      // C5 — Fibers scalar-to-array $Ticks spill, step() parallel wave + clean(), re-entrant execute(), Running() GC
      // ======================================================================
      $noop = static function (): void {};
      $makeFibers = static fn (State $S, Closure $Run): Fibers => new Fibers($S, static fn (): bool => true, $noop, $noop, $noop, $Run, $noop);

      // Scalar-to-array $Ticks spill via park() + withdraw()/evict() cleanup (1 seat = int, 2+ = array)
      $State5 = new State;
      $Fib5 = $makeFibers($State5, static fn (): bool => true);
      $r5 = $w5 = [];
      $F5 = new Fiber(static function (): void {
         Fiber::suspend();
         Fiber::suspend();
      });
      $F5->start();
      $Tok5a = Cancellation::open($F5);
      $Fib5->bind($F5, $noop, $noop);
      $BindingsProp5 = new ReflectionProperty(Fibers::class, 'Bindings');
      $TicksProp5 = new ReflectionProperty(Fibers::class, 'Ticks');
      $ParkMethod5 = new ReflectionMethod(Fibers::class, 'park');
      $id5a = (int) ($BindingsProp5->getValue($Fib5)[$F5]['id'] ?? 0);
      // Park once -> scalar int (0 array alloc, 100% PHP-20 immune); park twice -> spills to 2-seat array
      $ParkMethod5->invoke($Fib5, $F5);
      $tSingle = $TicksProp5->getValue($Fib5)[$F5] ?? null;
      $ParkMethod5->invoke($Fib5, $F5);
      $tSpill = $TicksProp5->getValue($Fib5)[$F5] ?? null;
      // Evict withdraws both seats and unlinks $Bindings[$F5] and $Ticks[$F5]
      $Fib5->evict($F5, $Tok5a, $id5a, $r5, $w5, [], [], []);
      $evictedUnlinked = isset($BindingsProp5->getValue($Fib5)[$F5]) === false
         && isset($TicksProp5->getValue($Fib5)[$F5]) === false;
      $Tok5b = Cancellation::open($F5);
      $Fib5->bind($F5, $noop, $noop);
      $id5b = (int) ($BindingsProp5->getValue($Fib5)[$F5]['id'] ?? 0);
      $bindingReusedOk = $evictedUnlinked && $id5b > $id5a
         && is_int($tSingle) && is_array($tSpill) && count($tSpill) === 2;
      $Fib5->clear();

      // Fibers::step() never calls Running() under gc_disable() across multi-item pinned waves,
      // unmasks GC BEFORE foreach exits (FE_FREE) so earlier Fibers' return values/WeakMap dtors
      // run with GC enabled, and unmasks on entry before invoking custom Running() closures
      $gcObs = [];
      $feLog = [];
      $StateGc = new State;
      $FibGc = $makeFibers($StateGc, static function () use (&$gcObs): bool {
         $gcObs[] = gc_enabled();
         return true;
      });
      $rGc = $wGc = [];
      $ProbeDtor = new class($feLog) {
         // * Data
         /** @var array<int,string> */
         private array $log;
         /** @param array<int,string> $log */
         public function __construct (array &$log)
         {
            $this->log = &$log;
         }
         public function __destruct ()
         {
            $this->log[] = 'dtor:gc=' . (gc_enabled() ? '1' : '0');
         }
      };
      // Two pinned re-parking Fibers first so iteration 1 carries $gcMasked=true into iteration 2 (pins Running() skip)
      $FPin1 = new Fiber(static function (): void { Fiber::suspend(); Fiber::suspend(); });
      $FPin1->start();
      $FPin2 = new Fiber(static function (): void { Fiber::suspend(); Fiber::suspend(); });
      $FPin2->start();
      $FibGc->schedule($FPin1, null, 0, $rGc, $wGc, [], [], []);
      $FibGc->schedule($FPin2, null, 0, $rGc, $wGc, [], [], []);
      // Fiber 3 terminates and RETURNS $ProbeDtor (and attaches via WeakMap) so the Fiber object
      // retains $ProbeDtor in foreach's internal snapshot until FE_FREE after Fiber 4 completes
      $WMFe = new WeakMap;
      $FTerm = new Fiber(static function () use ($ProbeDtor, &$feLog): object {
         Fiber::suspend();
         $feLog[] = 'FTerm';

         return $ProbeDtor;
      });
      $FTerm->start();
      $WMFe[$FTerm] = $ProbeDtor;
      $FibGc->schedule($FTerm, null, 0, $rGc, $wGc, [], [], []);
      $FTerm = null;
      $ProbeDtor = null;
      // Fiber 4 is the last iteration and requeues ($genPinned = true, $GenFibers === [])
      $FPinLast = new Fiber(static function () use (&$feLog): void {
         Fiber::suspend();
         $feLog[] = 'FPinLast';
         Fiber::suspend();
      });
      $FPinLast->start();
      $FibGc->schedule($FPinLast, null, 0, $rGc, $wGc, [], [], []);
      $FibGc->step($rGc, $wGc, [], [], []);
      $runningGcOk = $gcObs !== []
         && in_array(false, $gcObs, true) === false
         && $feLog === ['FTerm', 'FPinLast', 'dtor:gc=1']
         && gc_enabled() === true;
      $FibGc->clear();

      // Frame-local $gcMasked: Fibers has no shared gcMasked property
      // (cannot go stale across entries), and step() with Running()===false runs 0 Fibers with GC enabled
      $entryGcObs = [];
      $entryRan = 0;
      $StateEntry = new State;
      $FibEntry = $makeFibers($StateEntry, static function () use (&$entryGcObs): bool {
         $entryGcObs[] = gc_enabled();
         return false;
      });
      $rEn = $wEn = [];
      $noSharedGcMask = (new ReflectionClass(Fibers::class))->hasProperty('gcMasked') === false;
      $FibEntry->step($rEn, $wEn, [], [], []);

      $FEntry = new Fiber(static function () use (&$entryRan): void { Fiber::suspend(); $entryRan++; });
      $FEntry->start();
      $FibEntry->schedule($FEntry, null, 0, $rEn, $wEn, [], [], []);
      $FibEntry->step($rEn, $wEn, [], [], []);
      $entryUnmaskOk = $noSharedGcMask
         && $entryRan === 0
         && $entryGcObs === [true]
         && gc_enabled() === true;
      $FibEntry->clear();

      // Mid-wave pcntl_async_signals(true) prevents line-963 gc_disable() on iteration 2
      $asyncGcInIter2 = null;
      $savedAsync5 = pcntl_async_signals();
      $StateAs = new State;
      $FibAs = $makeFibers($StateAs, static fn (): bool => true);
      $rAs = $wAs = [];
      try {
         pcntl_async_signals(false);
         $FAs1 = new Fiber(static function (): void {
            Fiber::suspend();
            pcntl_async_signals(true);
            Fiber::suspend();
         });
         $FAs1->start();
         $FAs2 = new Fiber(static function () use (&$asyncGcInIter2): void {
            Fiber::suspend();
            $asyncGcInIter2 = gc_enabled();
            Fiber::suspend();
         });
         $FAs2->start();
         $FibAs->schedule($FAs1, null, 0, $rAs, $wAs, [], [], []);
         $FibAs->schedule($FAs2, null, 0, $rAs, $wAs, [], [], []);
         $FibAs->step($rAs, $wAs, [], [], []);
      }
      finally {
         pcntl_async_signals($savedAsync5);
         $FibAs->clear();
      }
      $asyncNoMaskOk = $asyncGcInIter2 === true && gc_enabled() === true;

      // Custom Running() check at top of every foreach iteration: pinned P1, pinned P2, non-pinned T3,
      // then Running() flips false before P4 -> P4 must NOT execute
      $resetRan = [];
      $resetStop = false;
      $resetRunningCalls = 0;
      $StateReset = new State;
      $FibReset = $makeFibers($StateReset, static function () use (&$resetStop, &$resetRunningCalls, &$resetRan): bool {
         $resetRunningCalls++;
         // After T3 finishes and $genPinned is false, stop at the top-of-loop check before P4 starts
         if (count($resetRan) === 3 && $resetRunningCalls >= 7) {
            $resetStop = true;
         }

         return $resetStop === false;
      });
      $rRs = $wRs = [];
      foreach ([1, 2, 3, 4] as $idx) {
         $FReset = new Fiber(static function () use ($idx, &$resetRan): void {
            Fiber::suspend();
            $resetRan[] = $idx;
            if ($idx !== 3) {
               Fiber::suspend();
            }
         });
         $FReset->start();
         $FibReset->schedule($FReset, null, 0, $rRs, $wRs, [], [], []);
      }
      $FibReset->step($rRs, $wRs, [], [], []);
      $checkedResetOk = $resetRan === [1, 2, 3] && gc_enabled() === true;
      $FibReset->clear();

      // R3-SEC-1: settled pooled $Token stays pinned in $GenTokens until wave end (FE_FREE parity),
      // so WeakMap[$Token] dtor never runs under gc_disable(), never skips F2 or fork guards
      $tokLog = [];
      $tokRunningGc = [];
      $tokGuardFired = false;
      $StateTok = new State;
      $StateTok->open = true;
      $StateTok->pid = (int) getmypid();
      $FibTok = null;
      $rTk = $wTk = [];
      $FibTok = new Fibers(
         $StateTok,
         static fn (): bool => true,
         $noop,
         $noop,
         static function () use ($StateTok, &$tokGuardFired): void {
            if ($StateTok->pid !== getmypid()) {
               $StateTok->pid = (int) getmypid();
               $tokGuardFired = true;
            }
         },
         static function () use (&$tokRunningGc): bool {
            $tokRunningGc[] = gc_enabled();

            return true;
         },
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibTok, &$rTk, &$wTk): void {
            $FibTok->evict($F, $T, $bid, $rTk, $wTk, [], [], []);
         },
      );
      $ParkedTok = new stdClass;
      $ParkedTok->popped = 0;
      $Tok1Ref = null;
      $FTok1 = new Fiber(static function () use (&$Tok1Ref, $ParkedTok, &$tokLog): void {
         Fiber::suspend();
         $tokLog[] = 'F1';
         $Tok = $Tok1Ref;
         $Tok1Ref = null;
         $Tok->finish();
         $Tok = null;
         Fiber::suspend($ParkedTok);
      });
      $FTok1->start();
      $Tok1 = Cancellation::open($FTok1);
      $Tok1Ref = $Tok1;
      $WMTok = new WeakMap;
      $FDummyTok = new Fiber(static function (): void {
         try {
            Fiber::suspend();
         }
         catch (Throwable) {
         }
         Fiber::suspend();
      });
      $FDummyTok->start();
      $WMTok[$Tok1] = new class($tokLog, $StateTok, $FibTok, $FDummyTok, $rTk, $wTk) {
         // * Data
         /** @var array<int,string> */
         private array $log;
         private State $State;
         private Fibers $Fib;
         private Fiber $Dummy;
         private array $r;
         private array $w;
         /** @param array<int,string> $log */
         public function __construct (array &$log, State $State, Fibers $Fib, Fiber $Dummy, array &$r, array &$w)
         {
            $this->log = &$log;
            $this->State = $State;
            $this->Fib = $Fib;
            $this->Dummy = $Dummy;
            $this->r = &$r;
            $this->w = &$w;
         }
         public function __destruct ()
         {
            $this->log[] = 'tok:gc=' . (gc_enabled() ? '1' : '0');
            $this->Fib->schedule($this->Dummy, null, 0, $this->r, $this->w, [], [], []);
            $this->Fib->interrupt($this->Dummy, new RuntimeException('dtor-reent'), $this->r, $this->w, [], [], []);
            $this->State->pid = (int) getmypid() + 999999;
         }
      };
      $FibTok->attach($FTok1, new stdClass, $noop, $noop, $Tok1, $ParkedTok);
      $Tok1 = null;
      $FTok2 = new Fiber(static function () use (&$tokLog): void {
         Fiber::suspend();
         $tokLog[] = 'F2';
         Fiber::suspend();
      });
      $FTok2->start();
      $FibTok->schedule($FTok1, null, 0, $rTk, $wTk, [], [], []);
      $FibTok->schedule($FTok2, null, 0, $rTk, $wTk, [], [], []);
      $FibTok->step($rTk, $wTk, [], [], []);
      $tokPinWaveOk = $tokLog === ['F1', 'F2', 'tok:gc=1']
         && $tokGuardFired === true
         && in_array(false, $tokRunningGc, true) === false
         && gc_enabled() === true;
      $FibTok->clear();

      // R5-SEC-1: post-FE_FREE fork guard MUST run BEFORE $GenTokens = [] so a later Fiber's
      // FE_FREE destructor fork cannot expose earlier settled tokens' WeakMap dtors to open parent state
      $r5SecLog = [];
      $StateR5 = new State;
      $StateR5->open = true;
      $StateR5->pid = (int) getmypid();
      $FibR5 = null;
      $rR5 = $wR5 = [];
      $FibR5 = new Fibers(
         $StateR5,
         static fn (): bool => true,
         $noop,
         $noop,
         static function () use ($StateR5, &$r5SecLog): void {
            if ($StateR5->pid !== getmypid()) {
               $StateR5->open = false;
               $StateR5->pid = (int) getmypid();
               $r5SecLog[] = 'guard';
            }
         },
         static fn (): bool => true,
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibR5, &$rR5, &$wR5): void {
            $FibR5->evict($F, $T, $bid, $rR5, $wR5, [], [], []);
         },
      );
      $ParkedR5 = new stdClass;
      $ParkedR5->popped = 0;
      $TokR5Ref = null;
      $FR5Tok = new Fiber(static function () use (&$TokR5Ref, $ParkedR5): void {
         Fiber::suspend();
         $T = $TokR5Ref;
         $TokR5Ref = null;
         $T->finish();
         $T = null;
         Fiber::suspend($ParkedR5);
      });
      $FR5Tok->start();
      $TokR5 = Cancellation::open($FR5Tok);
      $TokR5Ref = $TokR5;
      $WMR5 = new WeakMap;
      $WMR5[$TokR5] = new class($StateR5, $r5SecLog) {
         // * Data
         private State $State;
         /** @var array<int,string> */
         private array $log;
         /** @param array<int,string> $log */
         public function __construct (State $State, array &$log)
         {
            $this->State = $State;
            $this->log = &$log;
         }
         public function __destruct ()
         {
            $this->log[] = 'tok_dtor:open=' . ($this->State->open ? '1' : '0');
         }
      };
      $FibR5->attach($FR5Tok, new stdClass, $noop, $noop, $TokR5, $ParkedR5);
      $TokR5 = null;
      $ForkProbeR5 = new class($StateR5, $r5SecLog) {
         // * Data
         private State $State;
         /** @var array<int,string> */
         private array $log;
         /** @param array<int,string> $log */
         public function __construct (State $State, array &$log)
         {
            $this->State = $State;
            $this->log = &$log;
         }
         public function __destruct ()
         {
            $this->log[] = 'fe_free_fork';
            $this->State->pid = (int) getmypid() + 999999;
         }
      };
      $FR5Fork = new Fiber(static function () use ($ForkProbeR5): object {
         Fiber::suspend();

         return $ForkProbeR5;
      });
      $FR5Fork->start();
      $FibR5->schedule($FR5Tok, null, 0, $rR5, $wR5, [], [], []);
      $FibR5->schedule($FR5Fork, null, 0, $rR5, $wR5, [], [], []);
      $FR5Fork = null;
      $ForkProbeR5 = null;
      $FibR5->step($rR5, $wR5, [], [], []);
      $r5FeFreeGuardOk = $r5SecLog === ['fe_free_fork', 'guard', 'tok_dtor:open=0'];
      $FibR5->clear();

      // clean() $LocalTokens drain: when Fiber 2 throws mid-wave after Fiber 1 settled a token
      // whose WeakMap dtor throws, clean() discards the token dtor error and surfaces Fiber 2's error
      $StateLt = new State;
      $FibLt = null;
      $rLt = $wLt = [];
      $FibLt = new Fibers(
         $StateLt,
         static fn (): bool => true,
         $noop,
         $noop,
         $noop,
         static fn (): bool => true,
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibLt, &$rLt, &$wLt): void {
            $FibLt->evict($F, $T, $bid, $rLt, $wLt, [], [], []);
         },
      );
      $ParkedLt = new stdClass;
      $ParkedLt->popped = 0;
      $TokLtRef = null;
      $FLt1 = new Fiber(static function () use (&$TokLtRef, $ParkedLt): void {
         Fiber::suspend();
         $T = $TokLtRef;
         $TokLtRef = null;
         $T->finish();
         $T = null;
         Fiber::suspend($ParkedLt);
      });
      $FLt1->start();
      $TokLt = Cancellation::open($FLt1);
      $TokLtRef = $TokLt;
      $WMLt = new WeakMap;
      $WMLt[$TokLt] = new class {
         public function __destruct ()
         {
            throw new RuntimeException('tok-dtor-secondary');
         }
      };
      $FibLt->attach($FLt1, new stdClass, $noop, $noop, $TokLt, $ParkedLt);
      $TokLt = null;
      $FLt2 = new Fiber(static function (): void {
         Fiber::suspend();

         throw new RuntimeException('f2-primary');
      });
      $FLt2->start();
      $FibLt->schedule($FLt1, null, 0, $rLt, $wLt, [], [], []);
      $FibLt->schedule($FLt2, null, 0, $rLt, $wLt, [], [], []);
      $ltCaught = '';
      try {
         $FibLt->step($rLt, $wLt, [], [], []);
      }
      catch (RuntimeException $E) {
         $ltCaught = $E->getMessage();
      }
      $localTokensDrainOk = $ltCaught === 'f2-primary';
      $FibLt->clear();

      // Fibers::clean() uses snapshotted bindingId -> rebound live Fiber not buried
      $StateCl = new State;
      $FibCl = $makeFibers($StateCl, static fn (): bool => true);
      $rCl = $wCl = [];
      $FRebind = new Fiber(static function (): void { Fiber::suspend(); Fiber::suspend(); });
      $FRebind->start();
      Cancellation::open($FRebind);
      $FibCl->bind($FRebind, $noop, static function () use ($StateCl, $FibCl, $FRebind, $noop): void {
         $StateCl->generation++;
         Cancellation::open($FRebind);
         $FibCl->bind($FRebind, $noop, $noop);
         throw new RuntimeException('leave-boom');
      });
      $FibCl->schedule($FRebind, null, 0, $rCl, $wCl, [], [], []);
      try {
         $FibCl->step($rCl, $wCl, [], [], []);
      }
      catch (RuntimeException) {
      }
      $graveCl = (new ReflectionProperty(Fibers::class, 'Graveyard'))->getValue($FibCl);
      $cleanBindingIdOk = isSet($graveCl[spl_object_id($FRebind)]) === false;
      $FibCl->clear();

      // Re-entrant advance()/execute() across all 40 cases (main+nested, bind+attach, leave+job+ctxdtor,
      // caught+uncaught, step+interrupt) fires re-entry DURING interrupt() and preserves outer state
      $reentrantBad = 0;
      $rRe = $wRe = [];
      foreach (['main', 'nested'] as $where) {
         foreach (['bind', 'attach'] as $kind) {
            foreach (['leave', 'job', 'ctxdtor'] as $at) {
               if ($at === 'ctxdtor' && $kind === 'bind') {
                  continue;
               }
               foreach ([true, false] as $caught) {
                  foreach (['step', 'interrupt'] as $reMode) {
                     $FibRe = null;
                     $FibRe = new Fibers(
                        new State,
                        static fn (): bool => true,
                        $noop,
                        $noop,
                        $noop,
                        static fn (): bool => true,
                        static function (Fiber $F, Cancellation $T, int $bid) use (&$FibRe, &$rRe, &$wRe): void {
                           $FibRe->evict($F, $T, $bid, $rRe, $wRe, [], [], []);
                        },
                     );
                     $out = null;
                     $fired = false;
                     $runCase = static function () use ($FibRe, &$rRe, &$wRe, &$out, &$fired, $noop, $kind, $at, $caught, $reMode): void {
                        $FDummy = new Fiber(static function (): void {
                           try {
                              Fiber::suspend();
                           }
                           catch (Throwable) {
                           }
                           Fiber::suspend();
                        });
                        $FDummy->start();
                        $reenter = static function () use ($FibRe, $FDummy, &$rRe, &$wRe, &$fired, $reMode): void {
                           if ($fired) {
                              return;
                           }
                           $fired = true;
                           if ($reMode === 'step') {
                              $FibRe->step($rRe, $wRe, [], [], []);
                           }
                           else {
                              $FibRe->interrupt($FDummy, new RuntimeException('inner-err'), $rRe, $wRe, [], [], []);
                              $FibRe->schedule($FDummy, null, 0, $rRe, $wRe, [], [], []);
                              $FibRe->step($rRe, $wRe, [], [], []);
                           }
                        };
                        $TokRef = null;
                        $FTarget = new Fiber(static function () use ($at, $reenter, $caught, &$TokRef): void {
                           try {
                              Fiber::suspend();
                           }
                           catch (Throwable $E) {
                              if ($at === 'job') {
                                 $reenter();
                              }
                              if ($at === 'ctxdtor' && $TokRef instanceof Cancellation) {
                                 $TokRef->cancel();
                              }
                              if ($caught === false) {
                                 throw $E;
                              }
                           }
                           if ($caught) {
                              Fiber::suspend();
                           }
                        });
                        $FTarget->start();
                        $Tok = Cancellation::open($FTarget);
                        $TokRef = $Tok;
                        $leave = static function () use ($at, $reenter): void {
                           if ($at === 'leave') {
                              $reenter();
                           }
                        };
                        if ($kind === 'bind') {
                           $FibRe->bind($FTarget, $noop, $leave);
                        }
                        else {
                           $Ctx = new class($at === 'ctxdtor' ? $reenter : null) {
                              // * Data
                              private null|Closure $Fn;
                              public function __construct (null|Closure $Fn)
                              {
                                 $this->Fn = $Fn;
                              }
                              public function __destruct ()
                              {
                                 $Fn = $this->Fn;
                                 $this->Fn = null;
                                 if ($Fn !== null) {
                                    $Fn();
                                 }
                              }
                           };
                           $FibRe->attach($FTarget, $Ctx, $noop, $leave, $Tok);
                           $Ctx = null;
                        }
                        $FibRe->schedule($FDummy, null, 0, $rRe, $wRe, [], [], []);
                        $FibRe->schedule($FTarget, null, 0, $rRe, $wRe, [], [], []);
                        try {
                           $out = $FibRe->interrupt($FTarget, new RuntimeException('outer-err'), $rRe, $wRe, [], [], []);
                        }
                        catch (Throwable) {
                           $out = false;
                        }
                     };
                     if ($where === 'main') {
                        $runCase();
                     }
                     else {
                        (new Fiber($runCase))->start();
                     }
                     if ($out !== true || $fired !== true) {
                        $reentrantBad++;
                     }
                     $FibRe->clear();
                  }
               }
            }
         }
      }

      // Re-entrant pooled completion inside $Context dtor must NOT clobber outer non-pooled $lastPooled
      $StatePool = new State;
      $FibPool = null;
      $rPl = $wPl = [];
      $FibPool = new Fibers(
         $StatePool,
         static fn (): bool => true,
         $noop,
         $noop,
         $noop,
         static fn (): bool => true,
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibPool, &$rPl, &$wPl): void {
            $FibPool->evict($F, $T, $bid, $rPl, $wPl, [], [], []);
         },
      );
      $ParkedObj = new stdClass;
      $ParkedObj->popped = 0;
      $FPooled = new Fiber(static function () use (&$TokPooled, $ParkedObj): void {
         Fiber::suspend();
         $TokPooled->finish();
         Fiber::suspend($ParkedObj);
      });
      $FPooled->start();
      $TokPooled = Cancellation::open($FPooled);
      $FibPool->attach($FPooled, new stdClass, $noop, $noop, $TokPooled, $ParkedObj);

      $CtxClobber = new class($FibPool, $FPooled, $rPl, $wPl) {
         // * Data
         private Fibers $Fib;
         private Fiber $Pooled;
         private array $r;
         private array $w;
         public function __construct (Fibers $Fib, Fiber $Pooled, array &$r, array &$w)
         {
            $this->Fib = $Fib;
            $this->Pooled = $Pooled;
            $this->r = &$r;
            $this->w = &$w;
         }
         public function __destruct ()
         {
            $this->Fib->schedule($this->Pooled, null, 0, $this->r, $this->w, [], [], []);
            $this->Fib->step($this->r, $this->w, [], [], []);
         }
      };
      $FNonPooled = new Fiber(static function () use (&$TokNonPooled): void {
         Fiber::suspend();
         $TokNonPooled->cancel();
         Fiber::suspend('not-parked');
      });
      $FNonPooled->start();
      $TokNonPooled = Cancellation::open($FNonPooled);
      $FibPool->attach($FNonPooled, $CtxClobber, $noop, $noop, $TokNonPooled);
      $CtxClobber = null;
      $FibPool->schedule($FNonPooled, null, 0, $rPl, $wPl, [], [], []);
      $FibPool->step($rPl, $wPl, [], [], []);
      $gravePl = (new ReflectionProperty(Fibers::class, 'Graveyard'))->getValue($FibPool);
      $lastPooledSafeOk = isSet($gravePl[spl_object_id($FNonPooled)]);
      $FibPool->clear();

      // Main-stack advance() throwing $this->guard() after re-entrant clobber preserves
      // stack-local $delivered/$entered on BOTH bind() and attach() paths
      $protectGuardOk = true;
      foreach (['bind', 'attach'] as $guardMode) {
         $StateGuard = new State;
         $StateGuard->open = true;
         $StateGuard->pid = (int) getmypid();
         $guardThrew = false;
         $FibGuard = new Fibers(
            $StateGuard,
            static fn (): bool => true,
            $noop,
            $noop,
            static function () use ($StateGuard, &$guardThrew): void {
               if ($StateGuard->pid !== getmypid()) {
                  $StateGuard->pid = (int) getmypid();
                  $guardThrew = true;
                  throw new RuntimeException('guard-fork-boom');
               }
            },
            static fn (): bool => true,
            $noop,
         );
         $rGd = $wGd = [];
         $FGuardDummy = new Fiber(static function (): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable) {
            }
            Fiber::suspend();
         });
         $FGuardDummy->start();
         $FGuardTarget = new Fiber(static function (): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable) {
            }
            Fiber::suspend();
         });
         $FGuardTarget->start();
         $leaveGuard = static function () use ($FibGuard, $FGuardDummy, $StateGuard, &$rGd, &$wGd): void {
            $FibGuard->interrupt($FGuardDummy, new RuntimeException('clobber'), $rGd, $wGd, [], [], []);
            $StateGuard->pid = (int) getmypid() + 999999;
         };
         if ($guardMode === 'bind') {
            $FibGuard->bind($FGuardTarget, $noop, $leaveGuard);
         }
         else {
            $FibGuard->attach($FGuardTarget, new stdClass, $noop, $leaveGuard, Cancellation::open($FGuardTarget));
         }
         $FibGuard->schedule($FGuardDummy, null, 0, $rGd, $wGd, [], [], []);
         $FibGuard->schedule($FGuardTarget, null, 0, $rGd, $wGd, [], [], []);
         $protectRes = null;
         try {
            $protectRes = $FibGuard->interrupt($FGuardTarget, new RuntimeException('delivered'), $rGd, $wGd, [], [], []);
         }
         catch (Throwable) {
            $protectRes = 'escaped';
         }
         if ($guardThrew !== true || $protectRes !== true) {
            $protectGuardOk = false;
         }
         $FibGuard->clear();
      }

      // Guard::discard() inside main-stack advance() preserves stack-local $delivered/$entered
      // when $this->Guard throws after re-entrant clobber
      $StateSup = new State;
      $StateSup->open = true;
      $StateSup->pid = (int) getmypid();
      $supGuardThrew = false;
      $armSupGuard = false;
      $FibSup = null;
      $rSp = $wSp = [];
      $FibSup = new Fibers(
         $StateSup,
         static fn (): bool => true,
         $noop,
         $noop,
         static function () use (&$armSupGuard, &$supGuardThrew): void {
            if ($armSupGuard) {
               $armSupGuard = false;
               $supGuardThrew = true;
               throw new RuntimeException('guard-in-discard-boom');
            }
         },
         static fn (): bool => true,
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibSup, &$rSp, &$wSp): void {
            $FibSup->evict($F, $T, $bid, $rSp, $wSp, [], [], []);
         },
      );
      $FSupDummy = new Fiber(static function (): void {
         try {
            Fiber::suspend();
         }
         catch (Throwable) {
         }
         Fiber::suspend();
      });
      $FSupDummy->start();
      $FibSup->schedule($FSupDummy, null, 0, $rSp, $wSp, [], [], []);
      $TokSupRef = null;
      $FSupTarget = new Fiber(static function () use (&$TokSupRef): void {
         try {
            Fiber::suspend();
         }
         catch (Throwable $E) {
            $TokSupRef->cancel();

            throw $E;
         }
      });
      $FSupTarget->start();
      $TokSup = Cancellation::open($FSupTarget);
      $TokSupRef = $TokSup;
      $CtxSup = new class($FibSup, $FSupDummy, $armSupGuard, $rSp, $wSp) {
         // * Data
         private Fibers $Fib;
         private Fiber $Dummy;
         private bool $arm;
         private array $r;
         private array $w;
         public function __construct (Fibers $Fib, Fiber $Dummy, bool &$arm, array &$r, array &$w)
         {
            $this->Fib = $Fib;
            $this->Dummy = $Dummy;
            $this->arm = &$arm;
            $this->r = &$r;
            $this->w = &$w;
         }
         public function __destruct ()
         {
            $this->Fib->interrupt($this->Dummy, new RuntimeException('clobber'), $this->r, $this->w, [], [], []);
            $this->arm = true;

            throw new RuntimeException('ctx-dtor-secondary');
         }
      };
      $FibSup->attach($FSupTarget, $CtxSup, $noop, $noop, $TokSup);
      $CtxSup = null;
      $FibSup->schedule($FSupTarget, null, 0, $rSp, $wSp, [], [], []);
      $supRes = null;
      try {
         $supRes = $FibSup->interrupt($FSupTarget, new RuntimeException('delivered-main'), $rSp, $wSp, [], [], []);
      }
      catch (Throwable) {
         $supRes = 'escaped';
      }
      $suppressGuardOk = $supGuardThrew === true && $supRes === true;
      $FibSup->clear();

      // R3-COR-2: pre-resume Running() clobber + throw in advance() must NOT be swallowed as interrupt()===true
      $preTargetEntered = false;
      $preRunningCount = 0;
      $FibPre = null;
      $rPr = $wPr = [];
      $FPreDummy = new Fiber(static function (): void {
         try {
            Fiber::suspend();
         }
         catch (Throwable) {
         }
         Fiber::suspend();
      });
      $FPreDummy->start();
      $FibPre = $makeFibers(new State, static function () use (&$preRunningCount, &$FibPre, $FPreDummy, &$rPr, &$wPr): bool {
         $preRunningCount++;
         if ($preRunningCount === 3) {
            $FibPre->interrupt($FPreDummy, new RuntimeException('inner-deliver'), $rPr, $wPr, [], [], []);

            throw new RuntimeException('advance-running-boom');
         }

         return true;
      });
      $FPreTarget = new Fiber(static function () use (&$preTargetEntered): void {
         try {
            Fiber::suspend();
         }
         catch (Throwable) {
            $preTargetEntered = true;
         }
      });
      $FPreTarget->start();
      $FibPre->schedule($FPreDummy, null, 0, $rPr, $wPr, [], [], []);
      $FibPre->schedule($FPreTarget, null, 0, $rPr, $wPr, [], [], []);
      $preCaughtMsg = '';
      $preRet = null;
      try {
         $preRet = $FibPre->interrupt($FPreTarget, new RuntimeException('never-delivered'), $rPr, $wPr, [], [], []);
      }
      catch (RuntimeException $E) {
         $preCaughtMsg = $E->getMessage();
      }
      $preResumeThrowOk = $preTargetEntered === false && $preRet === null && $preCaughtMsg === 'advance-running-boom';
      $FibPre->clear();

      // Frame-exit destructor re-entry (thrown exception destructors running as advance() unwinds)
      // must never clobber drive()'s stack-local $delivered/$entered
      $frameExitOk = true;
      foreach (['bind', 'attach'] as $feKind) {
         foreach (['signal', 'abort-main', 'abort-leave'] as $feCase) {
            $rFe = $wFe = [];
            $SFe = new State;
            $SFe->open = true;
            $SFe->pid = (int) getmypid();
            $FibFe = null;
            $FibFe = new Fibers(
               $SFe,
               static fn (): bool => true,
               $noop,
               $noop,
               static function () use ($SFe): void {
                  if ($SFe->pid !== getmypid()) {
                     $SFe->pid = (int) getmypid();

                     throw new RuntimeException('guard-boom');
                  }
               },
               static fn (): bool => true,
               static function (Fiber $F, Cancellation $T, int $bid) use (&$FibFe, &$rFe, &$wFe): void {
                  $FibFe->evict($F, $T, $bid, $rFe, $wFe, [], [], []);
               },
            );
            $KeepFe = [];
            $inFeInt = false;
            $clobberInInt = 0;
            $clobberFn = static function () use (&$FibFe, &$rFe, &$wFe, &$KeepFe, &$inFeInt, &$clobberInInt): void {
               if ($inFeInt === false) {
                  return;
               }
               $clobberInInt++;
               $FA = new Fiber(static function (): void {
                  try {
                     Fiber::suspend();
                  }
                  catch (Throwable) {
                  }
                  Fiber::suspend();
               });
               $FA->start();
               $FibFe->schedule($FA, null, 0, $rFe, $wFe, [], [], []);
               $FibFe->interrupt($FA, new RuntimeException('c'), $rFe, $wFe, [], [], []);
               $FibFe->step($rFe, $wFe, [], [], []);
               $KeepFe[] = $FA;
            };
            $makeDtor = static fn (Closure $Fn): object => new class($Fn) {
               // * Data
               private null|Closure $Fn;
               public function __construct (Closure $Fn)
               {
                  $this->Fn = $Fn;
               }
               public function __destruct ()
               {
                  $Fn = $this->Fn;
                  $this->Fn = null;
                  if ($Fn !== null) {
                     $Fn();
                  }
               }
            };
            $makeEx = static fn (string $m): Throwable => new class($m, $makeDtor($clobberFn)) extends RuntimeException {
               // * Data
               public null|object $Holder;
               public function __construct (string $m, object $Holder)
               {
                  parent::__construct($m);
                  $this->Holder = $Holder;
               }
            };
            $FTFe = new Fiber(static function () use ($feCase, $makeEx, $SFe): void {
               try {
                  Fiber::suspend();
               }
               catch (Throwable) {
                  if ($feCase === 'signal') {
                     $SFe->pid = (int) getmypid() + 9999;
                  }
                  if ($feCase === 'abort-leave') {
                     Fiber::suspend();
                  }

                  throw $makeEx('job');
               }
            });
            $FTFe->start();
            $TokFe = ($feKind === 'attach' && $feCase === 'signal') ? Cancellation::open($FTFe) : null;
            $BoomFe = $feCase !== 'signal' ? $makeDtor(static function (): void {
               throw new RuntimeException('abort-boom');
            }) : null;
            $leaveFe = static function () use ($feCase, $makeEx, $BoomFe): void {
               if ($feCase === 'abort-leave') {
                  throw $makeEx('leave');
               }
            };
            $BoomFe = null;
            if ($feKind === 'bind') {
               $FibFe->bind($FTFe, $noop, $leaveFe);
            }
            else {
               $FibFe->attach($FTFe, $makeDtor($clobberFn), $noop, $leaveFe, $TokFe);
            }
            $leaveFe = null;
            $FibFe->schedule($FTFe, null, 0, $rFe, $wFe, [], [], []);
            $feRes = null;
            $inFeInt = true;
            try {
               $feRes = $FibFe->interrupt($FTFe, new RuntimeException('x'), $rFe, $wFe, [], [], []);
            }
            catch (Throwable) {
               $feRes = 'escaped';
            }
            finally {
               $inFeInt = false;
            }
            if ($feRes !== true || $clobberInInt < 1) {
               $frameExitOk = false;
            }
            $FTFe = null;
            $FibFe->clear();
         }
      }

      // Nested execute(): throwing $Enter marks $entered = true so interrupt() contains it (returns false)
      $nestedEnterRes = null;
      $FibNe = $makeFibers(new State, static fn (): bool => true);
      $rNe = $wNe = [];
      (new Fiber(static function () use ($FibNe, &$rNe, &$wNe, $noop, &$nestedEnterRes): void {
         $FNe = new Fiber(static function (): void { Fiber::suspend(); });
         $FNe->start();
         $FibNe->bind($FNe, static function (): void {
            throw new RuntimeException('nested-enter-boom');
         }, $noop);
         $FibNe->schedule($FNe, null, 0, $rNe, $wNe, [], [], []);
         try {
            $nestedEnterRes = $FibNe->interrupt($FNe, new RuntimeException('x'), $rNe, $wNe, [], [], []);
         }
         catch (Throwable) {
            $nestedEnterRes = 'escaped';
         }
      }))->start();
      $nestedEnterOk = $nestedEnterRes === false;
      $FibNe->clear();

      yield assert(
         assertion: $bindingReusedOk && $runningGcOk && $entryUnmaskOk && $asyncNoMaskOk
            && $checkedResetOk && $tokPinWaveOk && $r5FeFreeGuardOk && $localTokensDrainOk
            && $cleanBindingIdOk && $reentrantBad === 0 && $lastPooledSafeOk
            && $protectGuardOk && $suppressGuardOk && $preResumeThrowOk
            && $frameExitOk && $nestedEnterOk,
         description: 'C5: Fibers scalar $Ticks spill, step() parallel wave/Running()/FE_FREE/async/reset/token-pin/post-FE_FREE guard, clean() bindingId/$LocalTokens, 40-case re-entry, pooled isolation, guard/discard, pre-resume throw, frame-exit dtor clobber, and nested execute() Enter throw'
      );

      // ======================================================================
      // C6 — Response::bind()/unbind() restoration on mid-Fiber Route mutation
      // ======================================================================
      $WPI = WPI;
      $SavedRouter = $WPI->Router ?? null;
      $SavedRes = $WPI->Response ?? null;
      $SavedReq = $WPI->Request ?? null;
      try {
         $RouterA = new Router;
         $RouterA->Route->path = '/outer';
         $RouterA->Route->Params->set(['k' => 'outer']);
         $RouterB = new Router;
         $RouterB->Route->path = '/inner';
         $RouterB->Route->Params->set(['k' => 'inner']);
         $WPI->Router = $RouterA;
         $WPI->Request = new Request;
         $WPI->Response = new Response;

         $BindMethod = new ReflectionMethod(Response::class, 'bind');
         $UnbindMethod = new ReflectionMethod(Response::class, 'unbind');
         $BoundRes = new Response;
         (new ReflectionProperty(Response::class, 'Request'))->setValue($BoundRes, new Request);
         (new ReflectionProperty(Response::class, 'Router'))->setValue($BoundRes, $RouterB);
         (new ReflectionProperty(Response::class, 'RouteParams'))->setValue($BoundRes, clone $RouterB->Route->Params);
         (new ReflectionProperty(Response::class, 'routePath'))->setValue($BoundRes, '/inner');

         $BindMethod->invoke($BoundRes);
         $duringBind = $WPI->Router === $RouterB && $RouterB->Route->path === '/inner' && $RouterB->Route->Params->k === 'inner';
         $RouterB->Route->path = '/mutated-mid-fiber';
         $UnbindMethod->invoke($BoundRes);
         $afterUnbind = $WPI->Router === $RouterA
            && $RouterB->Route->path === '/inner'
            && $RouterA->Route->path === '/outer'
            && $RouterA->Route->Params->k === 'outer';
      }
      finally {
         if ($SavedRouter !== null) {
            $WPI->Router = $SavedRouter;
         }
         if ($SavedRes !== null) {
            $WPI->Response = $SavedRes;
         }
         if ($SavedReq !== null) {
            $WPI->Request = $SavedReq;
         }
      }

      // Response::$Pool / $PoolWeakRefs lockstep across shrink() trim
      $ShrinkMethod = new ReflectionMethod(Response::class, 'shrink');
      $LowProp = new ReflectionProperty(Response::class, 'low');
      $SavedPool = $PoolProp->getValue();
      $SavedWeak = $PoolWeakProp->getValue();
      $SavedLow = $LowProp->getValue();
      try {
         $synthPool = [];
         $synthWeak = [];
         for ($i = 0; $i < 260; $i++) {
            $SF = new Fiber(static function (): void {});
            $synthPool[] = $SF;
            $synthWeak[] = WeakReference::create($SF);
         }
         $PoolProp->setValue(null, $synthPool);
         $PoolWeakProp->setValue(null, $synthWeak);
         $LowProp->setValue(null, 260);
         $ShrinkMethod->invoke(null);
         $trimmedPool = $PoolProp->getValue();
         $trimmedWeak = $PoolWeakProp->getValue();
         $shrinkLockstepOk = count($trimmedPool) === 258
            && count($trimmedWeak) === 258
            && $trimmedWeak[0]->get() === $trimmedPool[0]
            && $trimmedWeak[257]->get() === $trimmedPool[257];
      }
      finally {
         $PoolProp->setValue(null, $SavedPool);
         $PoolWeakProp->setValue(null, $SavedWeak);
         $LowProp->setValue(null, $SavedLow);
      }

      // Response::defer() recovers cleanly when PoolWeakRefs is empty or holds a mismatched WeakReference
      $SavedEvent = TCP_Server_CLI::$Event ?? null;
      $SavedMaxPending = TCP_Server_CLI::$maxWorkerPendingBytes;
      $SavedPool6 = $PoolProp->getValue();
      $SavedWeak6 = $PoolWeakProp->getValue();
      $SavedLow6 = $LowProp->getValue();
      $SavedWpiRtr6 = $WPI->Router ?? null;
      $SavedWpiReq6 = $WPI->Request ?? null;
      $SavedWpiRes6 = $WPI->Response ?? null;
      $Sockets6 = [];
      $deferMismatchOk = true;
      try {
         $Peers6 = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select6 = new Select($Peers6);
         $Select6->loop = true;
         TCP_Server_CLI::$Event = $Select6;
         TCP_Server_CLI::$maxWorkerPendingBytes = 8 * 1024 * 1024;
         $WPI->Router = new Router;
         $GuardRefProp = new ReflectionProperty(Cancellation::class, 'GuardReference');
         $CanProp6 = new ReflectionProperty(Response::class, 'Cancellation');
         foreach (['empty', 'wrong'] as $corruptMode) {
            $Pair6 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $Sockets6[] = $Pair6[0];
            $Sockets6[] = $Pair6[1];
            stream_set_blocking($Pair6[0], false);
            stream_set_blocking($Pair6[1], false);
            $Conn6 = new Connection($Pair6[0], '127.0.0.1', 41173);
            $Req6 = new Request;
            $Res6 = new Response;
            $Res6->reset($Conn6, $Req6);
            $WPI->Request = $Req6;
            $WPI->Response = $Res6;

            // Create a real parked loop Fiber by running one completed job onto an empty pool
            $PoolProp->setValue(null, []);
            $PoolWeakProp->setValue(null, []);
            $SeedRes = new Response;
            $SeedRes->send('seed');
            $SeedPkg = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
            $SeedPkg->Socket = null;
            $ParkedF = new Fiber($LoopFn);
            $ParkedF->start([static fn ($R) => null, $SeedRes, $SeedPkg, 'en_US', Cancellation::open(new stdClass), null, false, 0, null, 'DETACH', WeakReference::create($ParkedF)]);
            // Corrupt PoolWeakRefs while leaving $ParkedF in Pool
            if ($corruptMode === 'empty') {
               $PoolWeakProp->setValue(null, []);
            }
            else {
               $PoolWeakProp->setValue(null, [WeakReference::create(new stdClass)]);
            }

            $DeferredClone = null;
            $Res6->defer(static function (Response $S) use (&$DeferredClone): void {
               $DeferredClone = $S;
               Fiber::suspend();
               $S->send('recovered');
            });
            $Can6 = $DeferredClone !== null ? $CanProp6->getValue($DeferredClone) : null;
            $GRef6 = $Can6 instanceof Cancellation ? $GuardRefProp->getValue($Can6) : null;
            if ($GRef6 instanceof WeakReference === false || $GRef6->get() !== $ParkedF) {
               $deferMismatchOk = false;
            }
            $Can6?->cancel();
         }
         $Select6->destroy();
      }
      finally {
         foreach ($Sockets6 as $Sock) {
            if (is_resource($Sock)) {
               fclose($Sock);
            }
         }
         if ($SavedEvent !== null) {
            TCP_Server_CLI::$Event = $SavedEvent;
         }
         else {
            TCP_Server_CLI::$Event = new Select($Peers6);
         }
         TCP_Server_CLI::$maxWorkerPendingBytes = $SavedMaxPending;
         $PoolProp->setValue(null, $SavedPool6);
         $PoolWeakProp->setValue(null, $SavedWeak6);
         $LowProp->setValue(null, $SavedLow6);
         if ($SavedWpiRtr6 !== null) {
            $WPI->Router = $SavedWpiRtr6;
         }
         if ($SavedWpiReq6 !== null) {
            $WPI->Request = $SavedWpiReq6;
         }
         if ($SavedWpiRes6 !== null) {
            $WPI->Response = $SavedWpiRes6;
         }
      }

      yield assert(
         assertion: $duringBind && $afterUnbind && $shrinkLockstepOk && $deferMismatchOk,
         description: 'C6: Response::bind()/unbind() restores Route state, shrink() trims Pool/PoolWeakRefs in lockstep, and defer() recovers mismatched PoolWeakRefs'
      );

      // ======================================================================
      // C7 — Router PARAM_CHARSETS, 2-seg fast path, HEAD fallback, Params null, Header MRU + BINARY_FIELD
      // ======================================================================
      $Rtr = new Router;
      $Rtr->route('/delay/:ms<int>', static fn (Request $Q, Response $S): Response => $S, 'GET');
      $Rtr->route('/alpha/:a<alpha>', static fn (Request $Q, Response $S): Response => $S, 'GET');
      $Rtr->route('/alnum/:a<alphanum>', static fn (Request $Q, Response $S): Response => $S, 'GET');
      $Rtr->route('/slug/:s<slug>', static fn (Request $Q, Response $S): Response => $S, 'GET');
      $Rtr->route('/swap/:id<int>', static fn (Request $Q, Response $S): Response => new Response(code: 201, body: 'swapped'), 'GET');
      (new ReflectionMethod(Router::class, 'flatten'))->invoke($Rtr);
      (new ReflectionProperty(Router::class, 'cached'))->setValue($Rtr, true);

      $SavedRtrReq = $WPI->Request ?? null;
      $SavedRtrRes = $WPI->Response ?? null;
      try {
         $Q7 = new Request;
         $Q7->protocol = 'HTTP/1.1';
         $S7 = new Response;
         $WPI->Request = $Q7;
         $WPI->Response = $S7;
         $URIProp = new ReflectionProperty(Request::class, 'URI');
         $URLProp = new ReflectionProperty(Request::class, '_URL');
         $tryRoute = static function (string $method, string $URI) use ($Rtr, $Q7, $S7, $WPI, $URIProp, $URLProp): null|Response {
            $Q7->method = $method;
            $WPI->Response = $S7;
            $URIProp->setValue($Q7, $URI);
            $URLProp->setValue($Q7, null);
            $Res = $Rtr->resolve();

            return $Res instanceof Response ? $Res : null;
         };

         $routerOk = $tryRoute('GET', '/delay/10') === $S7 && $Rtr->Route->Params->ms === '10'
            && $tryRoute('HEAD', '/delay/25') === $S7 && $Rtr->Route->Params->ms === '25'
            && $tryRoute('POST', '/delay/10') === null
            && $tryRoute('GET', '/delay/') === null
            && $tryRoute('GET', '/delay/10ms') === null
            && $tryRoute('GET', "/delay/10\n") === null
            && $tryRoute('GET', '/delay/10é') === null
            && $tryRoute('GET', '/alpha/AbC') === $S7
            && $tryRoute('GET', '/alpha/Ab1') === null
            && $tryRoute('GET', '/alnum/Ab19') === $S7
            && $tryRoute('GET', '/alnum/Ab-1') === null
            && $tryRoute('GET', '/slug/Hello_world-2') === $S7
            && $tryRoute('GET', '/slug/hello.world') === null;

         // Returning a NEW Response replaces WPI->Response (complete() path)
         $Swapped = $tryRoute('GET', '/swap/42');
         $swapOk = $Swapped !== null && $Swapped !== $S7 && $Swapped->code === 201 && $WPI->Response === $Swapped;
      }
      finally {
         if ($SavedRtrReq !== null) {
            $WPI->Request = $SavedRtrReq;
         }
         if ($SavedRtrRes !== null) {
            $WPI->Response = $SavedRtrRes;
         }
      }

      // Params::__get() preserves explicit null entries and missing keys
      $P = new Params;
      $P->set(['present' => 'val', 'explicitNull' => null]);
      $paramsOk = $P->present === 'val'
         && $P->explicitNull === null
         && $P->missing === null
         && array_key_exists('explicitNull', (new ReflectionProperty(Params::class, 'params'))->getValue($P));

      // Response\Raw\Header::build() preset-only MRU priming, custom MRU, rollover, secret & BINARY_FIELD
      $CachedSecProp = new ReflectionProperty(ResponseHeader::class, 'cachedSecond');
      $LastDefProp = new ReflectionProperty(ResponseHeader::class, 'lastDefaultRaw');
      $LastRawProp = new ReflectionProperty(ResponseHeader::class, 'lastRaw');
      $mruPlainOk = false;
      $mruCustomOk = false;
      for ($trySec = 0; $trySec < 2; $trySec++) {
         $CachedSecProp->setValue(null, 1);
         $LastDefProp->setValue(null, '');
         $LastRawProp->setValue(null, '');

         $HPlain1 = new ResponseHeader;
         $HPlain1->build();
         $secStart = $CachedSecProp->getValue();
         $primedOnFirstOk = $LastDefProp->getValue() === $HPlain1->raw && $HPlain1->raw !== '';
         $HPlain2 = new ResponseHeader;
         $HPlain2->build();

         $HCustom1 = new ResponseHeader;
         $HCustom1->set('X-Custom', 'v1');
         $HCustom1->build();
         $HCustom2 = new ResponseHeader;
         $HCustom2->set('X-Custom', 'v1');
         $HCustom2->build();

         if ($CachedSecProp->getValue() !== $secStart) {
            continue;
         }
         $mruPlainOk = $primedOnFirstOk && $HPlain2->raw === $HPlain1->raw && $HPlain2->sensitive === false;
         $mruCustomOk = $HCustom2->raw === $HCustom1->raw
            && $LastRawProp->getValue() === $HCustom1->raw
            && $HCustom2->sensitive === false;
         break;
      }

      // BINARY_FIELD (-bin) stays sensitive even after remove() or own(null) with matching MRU fields
      $HBin1 = new ResponseHeader;
      $HBin1->set('X-Custom', 'v1');
      $HBin1->set('X-Secret-bin', 'abc');
      $HBin1->remove('X-Secret-bin');
      $HBin1->build();
      $HBin2 = new ResponseHeader;
      $HBin2->set('X-Custom', 'v1');
      $HBin2->set('X-Secret-bin', 'abc');
      $HBin2->own('X-Secret-bin', null);
      $HBin2->build();
      $HBinPlain = new ResponseHeader;
      $HBinPlain->set('X-Token-bin', 'xyz');
      $HBinPlain->remove('X-Token-bin');
      $HBinPlain->build();
      $binSensitiveOk = $HBin1->sensitive === true && $HBin2->sensitive === true && $HBinPlain->sensitive === true;

      // Secret headers never hit or poison MRU ($lastRaw and $lastDefaultRaw unchanged)
      $beforeSecDef = $LastDefProp->getValue();
      $beforeSecRaw = $LastRawProp->getValue();
      $HSec = new ResponseHeader;
      $HSec->set('Set-Cookie', 'sid=secret');
      $HSec->build();
      $secretOk = $HSec->sensitive === true
         && $LastDefProp->getValue() === $beforeSecDef
         && $LastRawProp->getValue() === $beforeSecRaw;

      // Second rollover invalidates MRU caches cleanly
      $CachedSecProp->setValue(null, 1);
      $HRoll = new ResponseHeader;
      $HRoll->set('X-Custom', 'v1');
      $HRoll->build();
      $rolloverOk = $HRoll->raw !== '' && $CachedSecProp->getValue() > 1;

      yield assert(
         assertion: $routerOk && $swapOk && $paramsOk && $mruPlainOk && $mruCustomOk
            && $binSensitiveOk && $secretOk && $rolloverOk,
         description: 'C7: Router PARAM_CHARSETS/2-seg/HEAD/swap, Params null preservation, and Response Header MRU/rollover/secret/BINARY_FIELD'
      );

      // ======================================================================
      // B2 — Timers packed 8-slot sleep entries & Fibers scalar $Ticks / $GenDetaches / clean() / PHP-20 parity
      // ======================================================================
      $Timers = new Timers;
      $woken = [];
      $WakeFn = static function (object $Owner, Fiber $F, int $gen, int $bid, int $det, int $tid) use (&$woken): bool {
         $woken[] = [$Owner, $F, $gen, $bid, $det, $tid];

         return true;
      };
      $OwnerObj = new stdClass;
      $FTim1 = new Fiber(static function (): void { Fiber::suspend(); });
      $FTim2 = new Fiber(static function (): void { Fiber::suspend(); });
      $FTim3 = new Fiber(static function (): void { Fiber::suspend(); });
      $FTimHeap = new Fiber(static function (): void { Fiber::suspend(); });
      $FTim1->start();
      $FTim2->start();
      $FTim3->start();
      $FTimHeap->start();
      // Armed out-of-order (non-monotonic deadline) so $idHeap/$id1/$id2 go through SplMinHeap path,
      // while $id3 goes through FIFO queue path — pins both packed 8-slot sleep lanes.
      $id3 = $Timers->sleep(PHP_INT_MAX - 10, $WakeFn, $OwnerObj, $FTim3, 7, 13, 3);
      $idHeap = $Timers->sleep(1, $WakeFn, $OwnerObj, $FTimHeap, 7, 14, 4);
      $id1 = $Timers->sleep(2, $WakeFn, $OwnerObj, $FTim1, 7, 11, 1);
      $id2 = $Timers->sleep(2, $WakeFn, $OwnerObj, $FTim2, 7, 12, 2);
      $MonoProp = new ReflectionProperty(Timers::class, 'MonotonicTimers');
      $StaleSleepProp = new ReflectionProperty(Timers::class, 'staleSleep');
      $monoMap = $MonoProp->getValue($Timers);
      $entry3 = $monoMap[$id3] ?? null;
      $entryHeap = $monoMap[$idHeap] ?? null;
      $packed8Ok = is_array($entry3) && count($entry3) === 8 && ($entry3[7] ?? null) === true
         && is_array($entryHeap) && count($entryHeap) === 8 && ($entryHeap[7] ?? null) === false;
      $cancelOk = $Timers->cancel($id2) === true && $Timers->cancel($id2) === false;
      $Timers->tick();
      $packedWakeOk = count($woken) === 2
         && $woken[0][0] === $OwnerObj && $woken[0][1] === $FTimHeap && $woken[0][2] === 7
         && $woken[0][3] === 14 && $woken[0][4] === 4 && $woken[0][5] === $idHeap
         && $woken[1][0] === $OwnerObj && $woken[1][1] === $FTim1 && $woken[1][2] === 7
         && $woken[1][3] === 11 && $woken[1][4] === 1 && $woken[1][5] === $id1;
      // Remaining packed sleep entry ($id3) shows in bound() and drops cleanly in clear()
      $boundBeforeClear = $Timers->bound();
      $ClearErr = null;
      $Timers->clear($ClearErr);
      $drainOk = $boundBeforeClear !== null && $boundBeforeClear > 0.0 && $Timers->bound() === null && $ClearErr === null;

      // True FIFO-lane 8-slot wake (2 monotonic in-order sleeps with distinct gen/bid/det -> all 6 args)
      $TimersFifo = new Timers;
      $fifoWoken = [];
      $WakeFifo = static function (object $O, Fiber $F, int $g, int $b, int $d, int $t) use (&$fifoWoken): bool {
         $fifoWoken[] = [$O, $F, $g, $b, $d, $t];

         return true;
      };
      $OwnerFifo = new stdClass;
      $FFifo1 = new Fiber(static function (): void { Fiber::suspend(); });
      $FFifo2 = new Fiber(static function (): void { Fiber::suspend(); });
      $FFifo1->start();
      $FFifo2->start();
      $fId1 = $TimersFifo->sleep(1, $WakeFifo, $OwnerFifo, $FFifo1, 7, 11, 1);
      $fId2 = $TimersFifo->sleep(2, $WakeFifo, $OwnerFifo, $FFifo2, 8, 22, 2);
      $fifoEntries = $MonoProp->getValue($TimersFifo);
      $fifoQueuedOk = ($fifoEntries[$fId1][7] ?? null) === true && ($fifoEntries[$fId2][7] ?? null) === true;
      $TimersFifo->tick();
      $fifoWakeOk = $fifoQueuedOk && count($fifoWoken) === 2
         && $fifoWoken[0] === [$OwnerFifo, $FFifo1, 7, 11, 1, $fId1]
         && $fifoWoken[1] === [$OwnerFifo, $FFifo2, 8, 22, 2, $fId2];

      // Earliest out-of-order heap sleep cancel (sync + async mask()) updates $Timers->monotonic
      $TimersHeap = new Timers;
      $hHigh = $TimersHeap->sleep(PHP_INT_MAX - 10, $WakeFn, $OwnerObj, $FTim3, 1, 1, 1);
      $hEarly = $TimersHeap->sleep(PHP_INT_MAX - 100, $WakeFn, $OwnerObj, $FTim1, 1, 2, 2);
      $heapMonBefore = $TimersHeap->monotonic === PHP_INT_MAX - 100;
      $TimersHeap->cancel($hEarly);
      $heapSyncCancelOk = $heapMonBefore && $TimersHeap->monotonic === PHP_INT_MAX - 10;
      $savedAsyncTimers = pcntl_async_signals();
      $heapAsyncCancelOk = false;
      try {
         pcntl_async_signals(true);
         $hAsync = $TimersHeap->sleep(PHP_INT_MAX - 200, $WakeFn, $OwnerObj, $FTim2, 1, 3, 3);
         $asyncMonBefore = $TimersHeap->monotonic === PHP_INT_MAX - 200;
         $TimersHeap->cancel($hAsync);
         $heapAsyncCancelOk = $asyncMonBefore && $TimersHeap->monotonic === PHP_INT_MAX - 10;
      }
      finally {
         pcntl_async_signals($savedAsyncTimers);
      }
      $TimersHeap->cancel($hHigh);

      // Watermark-held FIFO sleep (armed during tick() with ID > watermark -> [7] flipped true->false
      // inside fire() and moved to MonotonicHeld): cancelling it MUST keep $staleSleep === 0.
      $TimersWm = new Timers;
      $idHeld = 0;
      $heldQueuedBeforeTick = false;
      $FWm1 = new Fiber(static function (): void { Fiber::suspend(); });
      $FWm2 = new Fiber(static function (): void { Fiber::suspend(); });
      $FWm1->start();
      $FWm2->start();
      $WakeArmHeld = static function (object $O, Fiber $F, int $g, int $b, int $d, int $t) use ($TimersWm, &$idHeld, &$heldQueuedBeforeTick, $MonoProp, $WakeFn, $FWm2): bool {
         $idHeld = $TimersWm->sleep(2, $WakeFn, $O, $FWm2, 9, 9, 9);
         $heldQueuedBeforeTick = ($MonoProp->getValue($TimersWm)[$idHeld][7] ?? null) === true;

         return true;
      };
      $TimersWm->sleep(1, $WakeArmHeld, $OwnerObj, $FWm1, 1, 1, 1);
      // Monotonic defer (int) keeps sleepQueueLast === 1 so $idHeld (deadline=2) enters FIFO lane with [7]=true,
      // while the due monotonic defer (3) forces fire() to loop back into $hasSleep and hit $idHeld > $watermark!
      $TimersWm->defer(3, static function (): void {});
      $idKeep = $TimersWm->defer(PHP_INT_MAX - 5, static function (): void {});
      $TimersWm->tick();
      $heldEntry = $MonoProp->getValue($TimersWm)[$idHeld] ?? null;
      $heldFlagFlipped = $idHeld > 0 && $heldQueuedBeforeTick
         && is_array($heldEntry) && ($heldEntry[7] ?? null) === false;
      $TimersWm->cancel($idHeld);
      $watermarkCancelOk = $heldFlagFlipped && $StaleSleepProp->getValue($TimersWm) === 0;
      $TimersWm->cancel($idKeep);
      $packedWakeOk = $packedWakeOk && $fifoWakeOk && $heapSyncCancelOk && $heapAsyncCancelOk && $watermarkCancelOk;

      // Masked Fibers::delay(..., true) + scalar-or-array $Ticks across step(), walk(), park(), stage(), withdraw(), locate()
      $StateB2 = new State;
      $TimersB2 = new Timers;
      $FibB2 = null;
      $FibB2 = new Fibers(
         $StateB2,
         static fn (): bool => true,
         $noop,
         $noop,
         $noop,
         static fn (): bool => true,
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibB2): void {
            $r = $w = [];
            $FibB2->evict($F, $T, $bid, $r, $w, [], [], []);
         },
         null,
         $TimersB2,
      );
      $TicksPropB2 = new ReflectionProperty(Fibers::class, 'Ticks');
      $SleepsPropB2 = new ReflectionProperty(Fibers::class, 'Sleeps');
      $LocateMethodB2 = new ReflectionMethod(Fibers::class, 'locate');
      $ParkMethodB2 = new ReflectionMethod(Fibers::class, 'park');
      $rB2 = $wB2 = [];

      // 1) Masked delay() -> tick() wakes into scalar int $Ticks -> locate() true -> step() prunes scalar $Ticks BEFORE resume
      $delayPrunedInside = false;
      $FDelay = null;
      $FDelay = new Fiber(static function () use (&$delayPrunedInside, $TicksPropB2, $FibB2, &$FDelay): void {
         Fiber::suspend();
         $delayPrunedInside = isset($TicksPropB2->getValue($FibB2)[$FDelay]) === false;
         Fiber::suspend();
      });
      $FDelay->start();
      $delayAdmitted = $FibB2->delay($FDelay, new Delay(0.001), true);
      $sleepScalar = is_int($SleepsPropB2->getValue($FibB2)[$FDelay] ?? null);
      usleep(3000);
      $TimersB2->tick();
      $tickScalarAfterWake = is_int($TicksPropB2->getValue($FibB2)[$FDelay] ?? null);
      $locateScalarOk = $LocateMethodB2->invoke($FibB2, $FDelay) === true;
      $FibB2->step($rB2, $wB2, [], [], []);
      // Non-terminating Fiber re-parks into scalar int; detach clears it cleanly
      $reParkedScalar = is_int($TicksPropB2->getValue($FibB2)[$FDelay] ?? null);
      $FibB2->schedule($FDelay, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);
      $tickPrunedAfterStep = $delayPrunedInside && $reParkedScalar && isset($TicksPropB2->getValue($FibB2)[$FDelay]) === false;
      $delayScalarOk = $delayAdmitted && $sleepScalar && $tickScalarAfterWake && $locateScalarOk && $tickPrunedAfterStep;

      // 2a) Multi-seat array $Ticks spill across step() (non-terminating: kills deleting step() array prune)
      $multiStepResumes = 0;
      $multiStepPrunedInside = false;
      $FMultiStep = null;
      $FMultiStep = new Fiber(static function () use (&$multiStepResumes, &$multiStepPrunedInside, $TicksPropB2, $FibB2, &$FMultiStep): void {
         Fiber::suspend();
         $multiStepResumes++;
         $multiStepPrunedInside = isset($TicksPropB2->getValue($FibB2)[$FMultiStep]) === false;
         Fiber::suspend();
      });
      $FMultiStep->start();
      $ParkMethodB2->invoke($FibB2, $FMultiStep);
      $ParkMethodB2->invoke($FibB2, $FMultiStep);
      $FibB2->step($rB2, $wB2, [], [], []);
      $stepMultiPrunedOk = $multiStepResumes === 1
         && $multiStepPrunedInside
         && is_int($TicksPropB2->getValue($FibB2)[$FMultiStep] ?? null);
      $FibB2->schedule($FMultiStep, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);

      // 2b) Scalar 1-seat & multi-seat array $Ticks spill across locate() & walk() (nested Fiber, non-terminating)
      $singleWalkResumes = 0;
      $singleWalkPrunedInside = false;
      $FSingleW = null;
      $FSingleW = new Fiber(static function () use (&$singleWalkResumes, &$singleWalkPrunedInside, $TicksPropB2, $FibB2, &$FSingleW): void {
         Fiber::suspend();
         $singleWalkResumes++;
         $singleWalkPrunedInside = isset($TicksPropB2->getValue($FibB2)[$FSingleW]) === false;
         Fiber::suspend();
      });
      $FSingleW->start();
      $ParkMethodB2->invoke($FibB2, $FSingleW);
      $multiWalkResumes = 0;
      $multiWalkPrunedInside = false;
      $FMultiW = null;
      $FMultiW = new Fiber(static function () use (&$multiWalkResumes, &$multiWalkPrunedInside, $TicksPropB2, $FibB2, &$FMultiW): void {
         Fiber::suspend();
         $multiWalkResumes++;
         $multiWalkPrunedInside = isset($TicksPropB2->getValue($FibB2)[$FMultiW]) === false;
         Fiber::suspend();
      });
      $FMultiW->start();
      $ParkMethodB2->invoke($FibB2, $FMultiW);
      $ParkMethodB2->invoke($FibB2, $FMultiW);
      $spillArrayOk = $stepMultiPrunedOk
         && is_int($TicksPropB2->getValue($FibB2)[$FSingleW] ?? null)
         && is_array($TicksPropB2->getValue($FibB2)[$FMultiW] ?? null)
         && count($TicksPropB2->getValue($FibB2)[$FMultiW]) === 2
         && $LocateMethodB2->invoke($FibB2, $FMultiW) === true;
      $NestedWalk = new Fiber(static function () use ($FibB2, &$rB2, &$wB2): void {
         $FibB2->step($rB2, $wB2, [], [], []);
      });
      $NestedWalk->start();
      $walkPrunedOk = $singleWalkResumes === 1
         && $singleWalkPrunedInside
         && $multiWalkResumes === 1
         && $multiWalkPrunedInside
         && is_int($TicksPropB2->getValue($FibB2)[$FSingleW] ?? null)
         && is_int($TicksPropB2->getValue($FibB2)[$FMultiW] ?? null);
      $FibB2->schedule($FSingleW, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);
      $FibB2->schedule($FMultiW, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);

      // 2c) 3-seat park() (sync) + 3-seat stage() (async) + array withdraw() ($queued === false + non-resume)
      $f3SyncResumed = false;
      $F3Sync = new Fiber(static function () use (&$f3SyncResumed): void {
         Fiber::suspend();
         $f3SyncResumed = true;
      });
      $F3Sync->start();
      $ParkMethodB2->invoke($FibB2, $F3Sync);
      $ParkMethodB2->invoke($FibB2, $F3Sync);
      $ParkMethodB2->invoke($FibB2, $F3Sync);
      $threeSyncOk = is_array($TicksPropB2->getValue($FibB2)[$F3Sync] ?? null)
         && count($TicksPropB2->getValue($FibB2)[$F3Sync]) === 3;
      $FibB2->schedule($F3Sync, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);
      $threeSyncWithdrawOk = $threeSyncOk
         && isset($TicksPropB2->getValue($FibB2)[$F3Sync]) === false
         && $FibB2->queued === false;
      $FibB2->step($rB2, $wB2, [], [], []);
      $threeSyncWithdrawOk = $threeSyncWithdrawOk && $f3SyncResumed === false;

      $f3AsyncResumed = false;
      $F3Async = new Fiber(static function () use (&$f3AsyncResumed): void {
         Fiber::suspend();
         $f3AsyncResumed = true;
      });
      $F3Async->start();
      $savedAsyncB2 = pcntl_async_signals();
      $threeAsyncWithdrawOk = false;
      try {
         pcntl_async_signals(true);
         $ParkMethodB2->invoke($FibB2, $F3Async); // delegates to stage()
         $a1 = is_int($TicksPropB2->getValue($FibB2)[$F3Async] ?? null);
         $ParkMethodB2->invoke($FibB2, $F3Async);
         $a2 = is_array($TicksPropB2->getValue($FibB2)[$F3Async] ?? null)
            && count($TicksPropB2->getValue($FibB2)[$F3Async]) === 2;
         $ParkMethodB2->invoke($FibB2, $F3Async);
         $a3 = is_array($TicksPropB2->getValue($FibB2)[$F3Async] ?? null)
            && count($TicksPropB2->getValue($FibB2)[$F3Async]) === 3;
         $FibB2->schedule($F3Async, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);
         $aCleared = isset($TicksPropB2->getValue($FibB2)[$F3Async]) === false && $FibB2->queued === false;
         $FibB2->step($rB2, $wB2, [], [], []);
         $threeAsyncWithdrawOk = $a1 && $a2 && $a3 && $aCleared && $f3AsyncResumed === false;
      }
      finally {
         pcntl_async_signals($savedAsyncB2);
      }

      // Single-seat scalar withdraw via DETACH
      $FSingleDet = new Fiber(static function (): void { Fiber::suspend(); });
      $FSingleDet->start();
      $FibB2->schedule($FSingleDet, null, 0, $rB2, $wB2, [], [], []);
      $singleBeforeDet = is_int($TicksPropB2->getValue($FibB2)[$FSingleDet] ?? null);
      $FibB2->schedule($FSingleDet, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rB2, $wB2, [], [], []);
      $singleWithdrawOk = $singleBeforeDet && isset($TicksPropB2->getValue($FibB2)[$FSingleDet]) === false
         && $FibB2->queued === false && $threeSyncWithdrawOk && $threeAsyncWithdrawOk;
      $FibB2->clear();

      // 3) $GenDetaches snapshot pin (Neon R12-TST-1): an unbound Fiber detached BEFORE step(),
      //    reaped, and re-parked via schedule() MUST resume in step() (kills deleting $GenDetaches).
      $FibDet = new Fibers(new State, static fn (): bool => true, $noop, $noop, $noop, static fn (): bool => true, $noop);
      $rDet = $wDet = [];
      $fDetResumed = false;
      $FDet = new Fiber(static function () use (&$fDetResumed): void {
         Fiber::suspend();
         $fDetResumed = true;
      });
      $FDet->start();
      $FibDet->schedule($FDet, Bootgly\ACI\Events\Scheduler::DETACH, 0, $rDet, $wDet, [], [], []);
      $FibDet->reap();
      $FibDet->schedule($FDet, null, 0, $rDet, $wDet, [], [], []);
      $FibDet->step($rDet, $wDet, [], [], []);
      $genDetachesOk = $fDetResumed === true;
      $FibDet->clear();

      // 4) step() catch & normal-exit clean() non-vacuous pins (kills M4_step_catch_clean_no_try)
      $AttachEnterB2 = static function (object $Ctx): void {};
      $AttachLeaveB2 = static function (object $Ctx, Fiber $F, null|Cancellation $T): void {};
      $r8CleanPinOk = true;
      foreach ([false, true] as $throwGuardInClean) {
         $StateF5b = new State;
         $StateF5b->open = true;
         $StateF5b->pid = (int) getmypid();
         $f5bDtorRan = false;
         $f5bGuardThrew = false;
         $rF5b = $wF5b = [];
         $FibF5b = null;
         $FibF5b = new Fibers(
            $StateF5b,
            static fn (): bool => true,
            $noop,
            $noop,
            static function () use ($StateF5b, $throwGuardInClean, &$f5bGuardThrew): void {
               $StateF5b->pid = (int) getmypid();
               if ($throwGuardInClean && $f5bGuardThrew === false) {
                  $f5bGuardThrew = true;
                  throw new RuntimeException('guard-in-clean-boom');
               }
            },
            static fn (): bool => true,
            static function (Fiber $F, Cancellation $T, int $bid) use (&$FibF5b, &$rF5b, &$wF5b): void {
               $FibF5b->evict($F, $T, $bid, $rF5b, $wF5b, [], [], []);
            },
         );
         $TokRefF5b = null;
         $FF5b1 = new Fiber(static function () use (&$TokRefF5b): void {
            Fiber::suspend();
            $T = $TokRefF5b;
            $TokRefF5b = null;
            $T->finish();
            $T = null;
            Fiber::suspend();
         });
         $FF5b1->start();
         $FF5b2 = new Fiber(static function (): void {
            Fiber::suspend();
            throw new RuntimeException('primary-step-boom');
         });
         $FF5b2->start();
         $TokF5b = Cancellation::open($FF5b1);
         $TokRefF5b = $TokF5b;
         $WMF5b = new WeakMap;
         $WMF5b[$TokF5b] = new class($StateF5b, $f5bDtorRan) {
            // * Data
            private State $State;
            private bool $ran;
            public function __construct (State $State, bool &$ran)
            {
               $this->State = $State;
               $this->ran = &$ran;
            }
            public function __destruct () {
               $this->ran = true;
               $this->State->pid = 1;
               throw new RuntimeException('secondary-clean-tok-boom');
            }
         };
         $FibF5b->attach($FF5b1, new stdClass, $AttachEnterB2, $AttachLeaveB2, $TokF5b);
         $TokF5b = null;
         $FibF5b->schedule($FF5b1, null, 0, $rF5b, $wF5b, [], [], []);
         $FibF5b->schedule($FF5b2, null, 0, $rF5b, $wF5b, [], [], []);
         $caughtF5b = '';
         try {
            $FibF5b->step($rF5b, $wF5b, [], [], []);
         }
         catch (RuntimeException $ErrF5b) {
            $caughtF5b = $ErrF5b->getMessage();
         }
         if (
            $f5bDtorRan === false
            || $caughtF5b !== 'primary-step-boom'
            || $StateF5b->pid !== (int) getmypid()
            || ($throwGuardInClean && $f5bGuardThrew === false)
         ) {
            $r8CleanPinOk = false;
         }
         $FibF5b->clear();
      }
      foreach ([false, true] as $throwOnExit) {
         $StateEx = new State;
         $StateEx->open = true;
         $StateEx->pid = (int) getmypid();
         $exDtorRan = false;
         $armExitRun = false;
         $rEx = $wEx = [];
         $FibEx = null;
         $FibEx = new Fibers(
            $StateEx,
            static fn (): bool => true,
            $noop,
            $noop,
            static function () use ($StateEx): void {
               $StateEx->pid = (int) getmypid();
            },
            static function () use (&$armExitRun): bool {
               if ($armExitRun) {
                  $armExitRun = false;

                  return false;
               }

               return true;
            },
            static function (Fiber $F, Cancellation $T, int $bid) use (&$FibEx, &$rEx, &$wEx): void {
               $FibEx->evict($F, $T, $bid, $rEx, $wEx, [], [], []);
            },
         );
         $TokRefEx = null;
         $FEx = new Fiber(static function () use (&$armExitRun, &$TokRefEx): void {
            Fiber::suspend();
            $T = $TokRefEx;
            $TokRefEx = null;
            $T->finish();
            $T = null;
            $armExitRun = true;
            Fiber::suspend();
         });
         $FEx->start();
         $TokEx = Cancellation::open($FEx);
         $TokRefEx = $TokEx;
         $WMEx = new WeakMap;
         $WMEx[$TokEx] = new class($StateEx, $exDtorRan, $throwOnExit) {
            // * Data
            private State $State;
            private bool $ran;
            private bool $throw;
            public function __construct (State $State, bool &$ran, bool $throw)
            {
               $this->State = $State;
               $this->ran = &$ran;
               $this->throw = $throw;
            }
            public function __destruct () {
               $this->ran = true;
               $this->State->pid = 1;
               if ($this->throw) {
                  throw new RuntimeException('exit-clean-tok-boom');
               }
            }
         };
         $FibEx->attach($FEx, new stdClass, $AttachEnterB2, $AttachLeaveB2, $TokEx);
         $TokEx = null;
         $FibEx->schedule($FEx, null, 0, $rEx, $wEx, [], [], []);
         $caughtEx = '';
         try {
            $FibEx->step($rEx, $wEx, [], [], []);
         }
         catch (RuntimeException $ErrEx) {
            $caughtEx = $ErrEx->getMessage();
         }
         if (
            $exDtorRan === false
            || $StateEx->pid !== (int) getmypid()
            || ($throwOnExit ? $caughtEx !== 'exit-clean-tok-boom' : $caughtEx !== '')
         ) {
            $r8CleanPinOk = false;
         }
         $FibEx->clear();
      }

      // 4b) M22 pin: throwing $Guard inside clean(..., true) still re-guards pid before rethrowing
      $StateM22 = new State;
      $StateM22->open = true;
      $StateM22->pid = (int) getmypid();
      $m22GuardCalls = 0;
      $rM22 = $wM22 = [];
      $armM22Stop = false;
      $FibM22 = null;
      $FibM22 = new Fibers(
         $StateM22,
         static fn (): bool => true,
         $noop,
         $noop,
         static function () use ($StateM22, &$m22GuardCalls): void {
            $m22GuardCalls++;
            if ($m22GuardCalls === 1) {
               throw new RuntimeException('m22-guard-boom');
            }
            $StateM22->pid = (int) getmypid();
         },
         static function () use (&$armM22Stop): bool {
            if ($armM22Stop) {
               $armM22Stop = false;

               return false;
            }

            return true;
         },
         static function (Fiber $F, Cancellation $T, int $bid) use (&$FibM22, &$rM22, &$wM22): void {
            $FibM22->evict($F, $T, $bid, $rM22, $wM22, [], [], []);
         },
      );
      $TokM22Ref = null;
      $FM22 = new Fiber(static function () use (&$armM22Stop, &$TokM22Ref): void {
         Fiber::suspend();
         $T = $TokM22Ref;
         $TokM22Ref = null;
         $T->finish();
         $T = null;
         $armM22Stop = true;
         Fiber::suspend();
      });
      $FM22->start();
      $TokM22 = Cancellation::open($FM22);
      $TokM22Ref = $TokM22;
      $WMM22 = new WeakMap;
      $WMM22[$TokM22] = new class($StateM22) {
         // * Data
         private State $State;
         public function __construct (State $State) { $this->State = $State; }
         public function __destruct () { $this->State->pid = 1; }
      };
      $FibM22->attach($FM22, new stdClass, $AttachEnterB2, $AttachLeaveB2, $TokM22);
      $TokM22 = null;
      $FibM22->schedule($FM22, null, 0, $rM22, $wM22, [], [], []);
      $m22Caught = '';
      try {
         $FibM22->step($rM22, $wM22, [], [], []);
      }
      catch (RuntimeException $ErrM22) {
         $m22Caught = $ErrM22->getMessage();
      }
      if ($m22Caught !== 'm22-guard-boom' || $m22GuardCalls < 2 || $StateM22->pid !== (int) getmypid()) {
         $r8CleanPinOk = false;
      }
      $FibM22->clear();

      // 4c) R13-SEC-2 pin: clean() under mid-wave pcntl_async_signals(true) clears all by-ref
      //     wave locals even when $GenFibers=[] fires a throwing cyclic GC destructor
      $r13Sec2Ok = true;
      $r13HitClean = false;
      foreach (['clobber', 'fork_escape'] as $r13Sub) {
         foreach ([4, 5] as $r13Slack) {
            $savedAsyncR13 = pcntl_async_signals();
            $StateR13 = new State;
            $StateR13->open = true;
            $StateR13->pid = (int) getmypid();
            $rR13 = $wR13 = [];
            $FibR13 = null;
            $FibR13 = new Fibers(
               $StateR13,
               static fn (): bool => true,
               $noop,
               $noop,
               static function () use ($StateR13): void {
                  $StateR13->pid = (int) getmypid();
               },
               static fn (): bool => true,
               static function (Fiber $F, Cancellation $T, int $bid) use (&$FibR13, &$rR13, &$wR13): void {
                  $FibR13->evict($F, $T, $bid, $rR13, $wR13, [], [], []);
               },
            );
            $Tok3R13Ref = null;
            $F3R13 = new Fiber(static function (): void { Fiber::suspend(); });
            $F3R13->start();
            $Tok3R13 = Cancellation::open($F3R13);
            $Tok3R13Ref = $Tok3R13;
            $WMR13 = new WeakMap;
            $WMR13[$Tok3R13] = new class($StateR13, $r13Sub) {
               // * Data
               private State $State;
               private string $sub;
               public function __construct (State $State, string $sub)
               {
                  $this->State = $State;
                  $this->sub = $sub;
               }
               public function __destruct ()
               {
                  if ($this->sub === 'clobber') {
                     throw new RuntimeException('SECONDARY_TOK3_CLOBBER');
                  }
                  $this->State->pid = 1;
               }
            };
            $FibR13->bind($F3R13, $noop, $noop);
            $Tok3R13 = null;
            $F1R13 = new Fiber(static function () use (&$Tok3R13Ref): void {
               Fiber::suspend();
               pcntl_async_signals(true);
               $T = $Tok3R13Ref;
               $Tok3R13Ref = null;
               $T->cancel();
               $T = null;
               Fiber::suspend();
            });
            $F1R13->start();
            $F2R13 = new Fiber(static function () use ($r13Slack, &$r13HitClean): void {
               Fiber::suspend();
               gc_collect_cycles();
               $A = new stdClass;
               $B = new class($r13HitClean) {
                  // * Data
                  public mixed $peer = null;
                  private bool $hitClean;
                  public function __construct (bool &$hitClean)
                  {
                     $this->hitClean = &$hitClean;
                  }
                  public function __destruct ()
                  {
                     foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5) as $fr) {
                        if (($fr['function'] ?? '') === 'clean') {
                           $this->hitClean = true;
                        }
                     }
                     throw new RuntimeException('clean-gc-boom');
                  }
               };
               $A->peer = $B;
               $B->peer = $A;
               unset($A, $B);
               $st = gc_status();
               for ($i = 0; $i < ($st['threshold'] - $r13Slack - $st['roots']); $i++) {
                  $X = new stdClass;
                  $X->self = $X;
                  unset($X);
               }
               throw new RuntimeException('PRIMARY_F2_BOOM');
            });
            $F2R13->start();
            $FibR13->schedule($F1R13, null, 0, $rR13, $wR13, [], [], []);
            $FibR13->schedule($F2R13, null, 0, $rR13, $wR13, [], [], []);
            $FibR13->schedule($F3R13, null, 0, $rR13, $wR13, [], [], []);
            $F3R13 = null;
            $caughtR13 = '';
            try {
               $FibR13->step($rR13, $wR13, [], [], []);
            }
            catch (Throwable $ErrR13) {
               $caughtR13 = $ErrR13->getMessage();
            }
            finally {
               pcntl_async_signals($savedAsyncR13);
            }
            if ($caughtR13 !== 'PRIMARY_F2_BOOM' || $StateR13->pid !== (int) getmypid()) {
               $r13Sec2Ok = false;
            }
            $FibR13->clear();
         }
      }
      $r13Sec2Ok = $r13Sec2Ok && $r13HitClean;

      // 4d) R13-SEC-1 pin: State::$direct/$running skips Running() closure, mirrors Poll::$loop,
      //     and custom Running closure (State::$direct === false) is never called under GC mask
      $StateRun = new State;
      $StateRun->direct = true;
      $StateRun->running = true;
      $runClosureCalls = 0;
      $rRun = $wRun = [];
      $FibRun = new Fibers(
         $StateRun,
         static fn (): bool => true,
         $noop,
         $noop,
         $noop,
         static function () use (&$runClosureCalls): bool {
            $runClosureCalls++;

            return true;
         },
         $noop,
      );
      $fRun2Ran = false;
      $FRun1 = new Fiber(static function () use ($StateRun): void {
         Fiber::suspend();
         $StateRun->running = false;
         Fiber::suspend();
      });
      $FRun2 = new Fiber(static function () use (&$fRun2Ran): void {
         Fiber::suspend();
         $fRun2Ran = true;
      });
      $FRun1->start();
      $FRun2->start();
      $FibRun->schedule($FRun1, null, 0, $rRun, $wRun, [], [], []);
      $FibRun->schedule($FRun2, null, 0, $rRun, $wRun, [], [], []);
      $FibRun->step($rRun, $wRun, [], [], []);
      $stateRunningOk = $runClosureCalls === 0 && $fRun2Ran === false;
      $FibRun->clear();

      // Custom Running closure (State::$direct === false) must never observe gc_enabled() === false
      $StateRunNull = new State;
      $runningSawMasked = false;
      $rNull = $wNull = [];
      $FibRunNull = new Fibers(
         $StateRunNull,
         static fn (): bool => true,
         $noop,
         $noop,
         $noop,
         static function () use (&$runningSawMasked): bool {
            if (gc_enabled() === false) {
               $runningSawMasked = true;
            }

            return true;
         },
         $noop,
      );
      for ($rn = 0; $rn < 3; $rn++) {
         $FRn = new Fiber(static function (): void {
            Fiber::suspend();
            Fiber::suspend();
         });
         $FRn->start();
         $FibRunNull->schedule($FRn, null, 0, $rNull, $wNull, [], [], []);
      }
      $FibRunNull->step($rNull, $wNull, [], [], []);
      $stateRunningOk = $stateRunningOk && $runningSawMasked === false;
      $FibRunNull->clear();

      // Poll::$loop reference-aliases into State::$running on PHP 8.6+
      if (class_exists('Io\\Poll\\Context')) {
         $ConnsMir = new class implements Connections {
            public function connect (): bool { return true; }
         };
         $PollMir = new Poll($ConnsMir);
         $StateMir = (new ReflectionProperty(Poll::class, 'State'))->getValue($PollMir);
         $mir1 = $StateMir->direct === true && $StateMir->running === true;
         $PollMir->loop = false;
         $mir2 = $StateMir->running === false;
         $PollMir->loop = true;
         $mir3 = $StateMir->running === true;
         $PollMir->destroy();
         $mir4 = $StateMir->running === false;
         $stateRunningOk = $stateRunningOk && $mir1 && $mir2 && $mir3 && $mir4;
      }

      // 4e) M24 pin: advance() drops $Preloaded inside gc_disable() so cyclic GC does not
      //     fire from $Preloaded = null before $Enter() runs (entered via interrupt() so
      //     $Binding is black entering advance(), killing moving $Preloaded = null outside mask)
      $m24DtorInAdvance = false;
      foreach ([1, 2, 3, 4, 5, 6] as $m24Slack) {
         $StateM24 = new State;
         $StateM24->open = true;
         $StateM24->pid = (int) getmypid();
         $StateM24->direct = true;
         $StateM24->running = true;
         $m24Entered = false;
         $rM24 = $wM24 = [];
         $FibM24 = new Fibers(
            $StateM24,
            static fn (): bool => true,
            $noop,
            $noop,
            $noop,
            static fn (): bool => true,
            $noop,
         );
         $FM24 = new Fiber(static function (): void {
            try {
               Fiber::suspend();
            }
            catch (RuntimeException) {
            }
         });
         $FM24->start();
         $FibM24->bind(
            $FM24,
            static function () use (&$m24Entered): void { $m24Entered = true; },
            $noop,
         );
         $FibM24->schedule($FM24, null, 0, $rM24, $wM24, [], [], []);
         gc_collect_cycles();
         $M24A = new stdClass;
         $M24B = new class($m24Entered, $m24DtorInAdvance) {
            // * Data
            public mixed $peer = null;
            private bool $entered;
            private bool $inAdvance;
            public function __construct (bool &$entered, bool &$inAdvance)
            {
               $this->entered = &$entered;
               $this->inAdvance = &$inAdvance;
            }
            public function __destruct ()
            {
               if ($this->entered === false) {
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $fr) {
                     if (($fr['function'] ?? '') === 'advance') {
                        $this->inAdvance = true;
                     }
                  }
               }
            }
         };
         $M24A->peer = $M24B;
         $M24B->peer = $M24A;
         unset($M24A, $M24B);
         $stM24 = gc_status();
         for ($i = 0; $i < ($stM24['threshold'] - $m24Slack - $stM24['roots']); $i++) {
            $X = new stdClass;
            $X->self = $X;
            unset($X);
         }
         $FibM24->interrupt($FM24, new RuntimeException('m24-probe'), $rM24, $wM24, [], [], []);
         $FibM24->clear();
         gc_collect_cycles();
      }
      $r8CleanPinOk = $r8CleanPinOk && $r13Sec2Ok && $stateRunningOk && $m24DtorInAdvance === false;

      // 5) PHP-20 zero-regression parity across terminated & trimmed Fibers (literal array $Bindings + scalar $Ticks/$Sleeps/$Detaches)
      $php20ParityOk = true;
      foreach (['unbound', 'bind', 'attach', 'finish_return', 'pooled_trim_wm', 'self_bind_suspend'] as $p20Mode) {
         $FibP20 = null;
         gc_collect_cycles();
         $rP = $wP = [];
         $FibP20 = new Fibers(
            new State,
            static fn (): bool => true,
            $noop,
            $noop,
            $noop,
            static fn (): bool => true,
            static function (Fiber $F, Cancellation $T, int $bid) use (&$FibP20, &$rP, &$wP): void {
               $FibP20->evict($F, $T, $bid, $rP, $wP, [], [], []);
            },
         );
         $RecP = new stdClass;
         $RecP->dtorRan = false;
         $RecP->collected = -1;
         $MakePayP = static fn (): object => new class($RecP) {
            // * Data
            private object $Rec;
            public function __construct (object $Rec) { $this->Rec = $Rec; }
            public function __destruct () {
               $this->Rec->dtorRan = true;
               $this->Rec->collected = gc_collect_cycles();
            }
         };
         if ($p20Mode === 'pooled_trim_wm') {
            $ParkedP = new stdClass;
            $TokRefP = null;
            $FP = new Fiber(static function () use ($ParkedP, &$TokRefP): void {
               Fiber::suspend();
               while (true) {
                  $T = $TokRefP;
                  $TokRefP = null;
                  $T->finish();
                  $T = null;
                  Fiber::suspend($ParkedP);
               }
            });
            $FP->start();
            $UserWMP = new WeakMap;
            $UserWMP[$FP] = $MakePayP();
            $TokP = Cancellation::open($FP);
            $TokRefP = $TokP;
            $FibP20->attach($FP, new stdClass, $AttachEnterB2, $AttachLeaveB2, $TokP, $ParkedP);
            $TokP = null;
            $FibP20->schedule($FP, null, 0, $rP, $wP, [], [], []);
            $FibP20->step($rP, $wP, [], [], []);
            $FP = null;
         }
         else if ($p20Mode === 'self_bind_suspend') {
            $FP = new Fiber(static function () use (&$FibP20, $noop, $MakePayP): object {
               Fiber::suspend();
               $FibP20->bind(Fiber::getCurrent(), $noop, $noop);
               Fiber::suspend('mine');

               return $MakePayP();
            });
            $FP->start();
            $FibP20->schedule($FP, null, 0, $rP, $wP, [], [], []);
            $FibP20->step($rP, $wP, [], [], []);
            $FP->resume();
            $FP = null;
         }
         else {
            $TokRefP = null;
            $FP = new Fiber(static function () use ($p20Mode, &$TokRefP, $MakePayP): object {
               Fiber::suspend();
               if ($p20Mode === 'finish_return' && $TokRefP instanceof Cancellation) {
                  $T = $TokRefP;
                  $TokRefP = null;
                  $T->finish();
                  $T = null;
               }

               return $MakePayP();
            });
            $FP->start();
            if ($p20Mode === 'bind') {
               $FibP20->bind($FP, $noop, $noop);
            }
            else if ($p20Mode === 'attach') {
               $FibP20->attach($FP, new stdClass, $AttachEnterB2, $AttachLeaveB2, null);
            }
            else if ($p20Mode === 'finish_return') {
               $TokP = Cancellation::open($FP);
               $TokRefP = $TokP;
               $FibP20->attach($FP, new stdClass, $AttachEnterB2, $AttachLeaveB2, $TokP);
               $TokP = null;
            }
            $FibP20->schedule($FP, null, 0, $rP, $wP, [], [], []);
            $FP = null;
            $FibP20->step($rP, $wP, [], [], []);
         }
         if ($RecP->dtorRan === false || $RecP->collected !== 0) {
            $php20ParityOk = false;
         }
         $FibP20->clear();
         $FibP20 = null;
      }

      $b2Diag = json_encode([
         'packed8' => $packed8Ok,
         'cancel' => $cancelOk,
         'packedWake' => $packedWakeOk,
         'drain' => $drainOk,
         'delayScalar' => $delayScalarOk,
         'spillArray' => $spillArrayOk,
         'walkPruned' => $walkPrunedOk,
         'singleWithdraw' => $singleWithdrawOk,
         'genDetaches' => $genDetachesOk,
         'r8CleanPin' => $r8CleanPinOk,
         'php20Parity' => $php20ParityOk,
      ]);

      yield assert(
         assertion: $packed8Ok && $cancelOk && $packedWakeOk && $drainOk
            && $delayScalarOk && $spillArrayOk && $walkPrunedOk && $singleWithdrawOk
            && $genDetachesOk && $r8CleanPinOk && $php20ParityOk,
         description: "B2: Timers packed 8-slot sleep entries (FIFO+heap) and Fibers scalar Ticks/GenDetaches/clean()/PHP-20 parity: {$b2Diag}"
      );

      // ======================================================================
      // B1 — Header preset interning, Packages Decoder hook, Bodies::$BuffersPool
      //      H-HSC-5 escape & clone isolation, Exchange::$HoldPool/alias(),
      //      Delay MRU+pack('d')+cap64, Response::$Loop/$cleaned, Resources single WeakRef
      // ======================================================================

      // 1) Response\Raw\Header set-only $preset hook + DEFAULT_PRESET interning + framing reset + clean()
      $PresetProp = new ReflectionProperty(ResponseHeader::class, 'preset');
      $PresetFramingProp = new ReflectionProperty(ResponseHeader::class, 'presetFraming');
      $FramingProp = new ReflectionProperty(ResponseHeader::class, 'framing');
      $HDef1 = new ResponseHeader;
      $HDef2 = new ResponseHeader;
      $PresetProp->setValue($HDef2, ['Transfer-Encoding' => 'chunked']);
      $framingSetOnPreset = $PresetFramingProp->getValue($HDef2) !== 0;
      $PresetProp->setValue($HDef2, ['Server' => 'Bootgly', 'Date' => true]);
      $framingResetOnDefault = $PresetFramingProp->getValue($HDef2) === 0;
      $HDef3 = new ResponseHeader;
      $PresetProp->setValue($HDef3, ['Server' => 'Custom', 'Date' => true]);
      $HDef1->type = 'text/plain';
      $HDef1->set('Transfer-Encoding', 'chunked');
      $HDef1->clean();
      $HDef3->build();
      $headerPresetOk = $PresetProp->getValue($HDef1) === $PresetProp->getValue($HDef2)
         && $framingSetOnPreset
         && $framingResetOnDefault
         && $FramingProp->getValue($HDef1) === 0
         && $HDef1->type === 'text/html; charset=UTF-8'
         && str_contains($HDef3->raw, 'Server: Custom');

      // 2) Packages::$Decoder::set: expiring -> non-expiring & STATUS_CLOSING remove from $Expiring (R6-CORR-1)
      $ExpiringProp = new ReflectionProperty(TCPConnections::class, 'Expiring');
      $savedExpiring = $ExpiringProp->getValue();
      $ExpiringDecoder = new class extends Decoders {
         public function decode (Bootgly\WPI\Endpoints\Servers\Packages $Package, string $buffer, int $size): Bootgly\WPI\Endpoints\Servers\Decoder\States
         {
            return Bootgly\WPI\Endpoints\Servers\Decoder\States::Complete;
         }
         public function expire (int $now): bool
         {
            return false;
         }
      };
      $sockDec = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $decSetOk = false;
      $decClearOk = false;
      if ($sockDec !== false) {
         try {
            $PkgDec = new Connection($sockDec[0], '127.0.0.1', 41175);
            $PkgDec->status = TCPConnections::STATUS_ESTABLISHED;
            $pkgId = spl_object_id($PkgDec);
            $HoldDec = new Decoder_Holding;
            // Enlist expiring decoder -> swap to non-expiring Decoder_Holding must remove from $Expiring!
            $PkgDec->Decoder = $ExpiringDecoder;
            $enlisted1 = isset($ExpiringProp->getValue()[$pkgId]);
            $PkgDec->Decoder = $HoldDec;
            $removedOnSwap = isset($ExpiringProp->getValue()[$pkgId]) === false && $PkgDec->Decoder === $HoldDec;
            // Re-enlist -> mark STATUS_CLOSING -> swap to another expiring decoder must remove from $Expiring!
            $PkgDec->Decoder = $ExpiringDecoder;
            $enlisted2 = isset($ExpiringProp->getValue()[$pkgId]);
            $PkgDec->status = TCPConnections::STATUS_CLOSING;
            $PkgDec->Decoder = new class extends Decoders {
               public function decode (Bootgly\WPI\Endpoints\Servers\Packages $Package, string $buffer, int $size): Bootgly\WPI\Endpoints\Servers\Decoder\States
               {
                  return Bootgly\WPI\Endpoints\Servers\Decoder\States::Complete;
               }
               public function expire (int $now): bool
               {
                  return false;
               }
            };
            $removedOnClosing = isset($ExpiringProp->getValue()[$pkgId]) === false;
            // Restored $Decoder === null guard on $Torn/$expired cleanup (Opus R7-TST-5)
            $TornProp = new ReflectionProperty(TCPPackages::class, 'Torn');
            $ExpiredProp = new ReflectionProperty(TCPPackages::class, 'expired');
            $SavedTorn = $TornProp->getValue();
            try {
               $TornMap = $SavedTorn ?? new WeakMap;
               $TornMap[$PkgDec] = time();
               $TornProp->setValue(null, $TornMap);
               $ExpiredProp->setValue($PkgDec, true);
               $PkgDec->Decoder = $HoldDec;
               $tornKeptOnNonNull = $ExpiredProp->getValue($PkgDec) === true
                  && ($TornProp->getValue() !== null && isset($TornProp->getValue()[$PkgDec]));
               $PkgDec->Decoder = null;
               $tornClearedOnNull = $ExpiredProp->getValue($PkgDec) === false
                  && ($TornProp->getValue() === null || isset($TornProp->getValue()[$PkgDec]) === false);
            }
            finally {
               $TornProp->setValue(null, $SavedTorn);
            }
            $decSetOk = $enlisted1 && $removedOnSwap && $enlisted2 && $removedOnClosing && $tornKeptOnNonNull;
            $decClearOk = $PkgDec->Decoder === null && $tornClearedOnNull;
         }
         finally {
            $ExpiringProp->setValue(null, $savedExpiring);
            fclose($sockDec[0]);
            fclose($sockDec[1]);
         }
      }

      // 3) Bodies::$BuffersPool H-HSC-5 escape + clone isolation + refusal recycle + Buffers::reset() epoch
      $BodiesPoolProp = new ReflectionProperty(Bodies::class, 'BuffersPool');
      $savedBodiesPool = $BodiesPoolProp->getValue();
      $savedMaxPendingB1 = TCP_Server_CLI::$maxWorkerPendingBytes;
      try {
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         $BodiesPoolProp->setValue(null, []);
         // Pin ALL Bodies::__clone() reset fields BEFORE release() (Opus R8-TST-4 / Neon R8-TEST-1)
         $OrigClone = new Bodies;
         $OrigClone->hold(128);
         $OrigClone->reserve(64, 64);
         $OrigClone->relax(32);
         $totalBeforeCloneRel = (new ReflectionProperty(Bodies::class, 'total'))->getValue();
         $CloneLive = clone $OrigClone;
         $cloneLivePreRelOk = (new ReflectionProperty(Bodies::class, 'Buffers'))->getValue($CloneLive) === null
            && (new ReflectionProperty(Bodies::class, 'retained'))->getValue($CloneLive) === 0
            && (new ReflectionProperty(Bodies::class, 'head'))->getValue($CloneLive) === 0
            && (new ReflectionProperty(Bodies::class, 'footprint'))->getValue($CloneLive) === 0
            && (new ReflectionProperty(Bodies::class, 'relaxed'))->getValue($CloneLive) === false
            && (new ReflectionProperty(Bodies::class, 'released'))->getValue($CloneLive) === false;
         $CloneLive->release();
         $totalAfterCloneRel = (new ReflectionProperty(Bodies::class, 'total'))->getValue();
         $OrigClone->release();
         $CloneAfterRel = clone $OrigClone;
         $BodiesPoolProp->setValue(null, []);

         $ReqCap1 = new Request;
         $ReqCap1->Header->define("Host: example.com\r\n");
         $Cap1 = $ReqCap1->capture();
         $StolenBodies = $Cap1->Header->Bodies; // public property escape!
         $ClonedBodies = $StolenBodies !== null ? clone $StolenBodies : null; // R6-SEC-1 clone escape!
         $cloneResetOk = $ClonedBodies instanceof Bodies
            && (new ReflectionProperty(Bodies::class, 'Buffers'))->getValue($ClonedBodies) === null
            && $cloneLivePreRelOk
            && (new ReflectionProperty(Bodies::class, 'released'))->getValue($CloneAfterRel) === false
            && $totalBeforeCloneRel === 64
            && $totalAfterCloneRel === 64;
         $inbound1 = Buffers::measure(Shares::Inbound);
         $Cap1->clean();
         $pooledAfterClean = count($BodiesPoolProp->getValue()) === 1;
         $inboundAfterClean1 = Buffers::measure(Shares::Inbound);

         // Second capture reuses the pooled private Buffers inside a fresh Bodies instance
         $Cap2 = $ReqCap1->capture();
         $Bodies2 = $Cap2->Header->Bodies;
         $inbound2 = Buffers::measure(Shares::Inbound);
         // Real H-HSC-5 attack: hold(0), reserve(0, 0), release(), grow(), AND cloned Bodies release/hold(0)!
         $StolenBodies?->hold(0);
         $StolenBodies?->reserve(0, 0);
         $StolenBodies?->release();
         $StolenBodies?->grow(65536);
         $ClonedBodies?->release();
         $ClonedBodies?->hold(0);
         $inboundAfterAttack = Buffers::measure(Shares::Inbound);
         $Cap2->clean();
         $inboundAfterClean2 = Buffers::measure(Shares::Inbound);

         // Refusal path: capture() exceeding worker Inbound budget returns popped Buffers to $BuffersPool
         $poolCountBeforeRefusal = count($BodiesPoolProp->getValue());
         TCP_Server_CLI::$maxWorkerPendingBytes = 1024;
         $refusalThrown = false;
         try {
            $ReqCap1->capture();
         }
         catch (Refusal) {
            $refusalThrown = true;
         }
         $poolAfterRefusalOk = $refusalThrown
            && count($BodiesPoolProp->getValue()) === $poolCountBeforeRefusal
            && Buffers::measure(Shares::Inbound) === 0;

         // Crossing Buffers::reset() with a pooled Buffers still accounts cleanly
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         Buffers::reset();
         $Cap3 = $ReqCap1->capture();
         $inboundAfterReset = Buffers::measure(Shares::Inbound);
         $Cap3->clean();
         $inboundFinal = Buffers::measure(Shares::Inbound);
         $bodiesPoolOk = $StolenBodies instanceof Bodies
            && $Bodies2 instanceof Bodies
            && $StolenBodies !== $Bodies2
            && $cloneResetOk
            && $inbound1 > 0
            && $pooledAfterClean
            && $inboundAfterClean1 === 0
            && $inbound2 > 0
            && $inboundAfterAttack === $inbound2
            && $inboundAfterClean2 === 0
            && $poolAfterRefusalOk
            && $inboundAfterReset > 0
            && $inboundFinal === 0;
      }
      finally {
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedMaxPendingB1;
         $BodiesPoolProp->setValue(null, $savedBodiesPool);
         Buffers::reset();
      }

      // 4) Exchange::$HoldPool (sync recycle vs slow defer no-recycle) & Exchange::alias()
      $HoldPoolProp = new ReflectionProperty(Exchange::class, 'HoldPool');
      $savedHoldPool = $HoldPoolProp->getValue();
      $HoldPoolProp->setValue(null, []);
      $Hold1 = Exchange::acquire();
      $sockPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $holdPoolOk = false;
      if ($sockPair !== false) {
         try {
            stream_set_blocking($sockPair[0], false);
            stream_set_blocking($sockPair[1], false);
            $PkgHold = new Connection($sockPair[0], '127.0.0.1', 41174);
            $PkgHold->status = TCPConnections::STATUS_ESTABLISHED;
            $PkgHold->Decoder = $Hold1;
            $SelHold = new Select($Peers6);
            $ExSync = new Exchange;
            $CanSync = Cancellation::open(new stdClass);
            $ExSync->hold($SelHold, $PkgHold, $Hold1, false, $CanSync);
            $ExSync->finish(200);
            $HoldReused = Exchange::acquire();
            $syncRecycledOk = $PkgHold->Decoder === null && $HoldReused === $Hold1;

            // Slow path (cancelled -> finish(null) -> self::defer()) must NOT recycle $HoldReused
            $PkgHold->Decoder = $HoldReused;
            $ExCancel = new Exchange;
            $CanCancel = Cancellation::open(new stdClass);
            $ExCancel->hold($SelHold, $PkgHold, $HoldReused, false, $CanCancel);
            $ExCancel->finish(null);
            $HoldDistinct = Exchange::acquire();
            $slowNotRecycledOk = $HoldDistinct !== $HoldReused;
            $SelHold->destroy();

            // Exchange::alias() on live vs finished Exchange
            $ReqAliasLive = new Request;
            $ExLive = new Exchange;
            $ExLive->alias($ReqAliasLive);
            $SecProp = new ReflectionProperty(Exchange::class, 'SecondAlias');
            $FirstProp = new ReflectionProperty(Exchange::class, 'FirstAlias');
            $aliasRecordedOk = $FirstProp->getValue($ExLive)?->get() === $ReqAliasLive;
            $ExLive->finish(200);
            $ReqAliasLate = new Request;
            $ExLive->alias($ReqAliasLate);
            $aliasFinishedNoopOk = $FirstProp->getValue($ExLive) === null && $SecProp->getValue($ExLive) === null;

            $holdPoolOk = $syncRecycledOk && $slowNotRecycledOk && $aliasRecordedOk && $aliasFinishedNoopOk;
         }
         finally {
            $HoldPoolProp->setValue(null, $savedHoldPool);
            fclose($sockPair[0]);
            fclose($sockPair[1]);
         }
      }

      // 5) Response::sleep() MRU ($LastDelay) + lossless pack('d') + cap-64 ($Delays) + validation
      $DelaysProp = new ReflectionProperty(Response::class, 'Delays');
      $LastDelayProp = new ReflectionProperty(Response::class, 'LastDelay');
      $LastSecProp = new ReflectionProperty(Response::class, 'lastDelaySeconds');
      $savedDelays = $DelaysProp->getValue();
      $savedLastDelay = $LastDelayProp->getValue();
      $savedLastSec = $LastSecProp->getValue();
      $savedPrecision = ini_get('precision');
      try {
         $DelaysProp->setValue(null, []);
         $LastDelayProp->setValue(null, null);
         $LastSecProp->setValue(null, -1);

         $ResSlp = new Response;
         // 0, 0.0, -0.0, sub-ns positive float return immediately without populating cache/MRU
         $ResSlp->sleep(0);
         $ResSlp->sleep(0.0);
         $ResSlp->sleep(-0.0);
         $ResSlp->sleep(1e-12);
         $ResSlp->sleep(9.99999999999999e-10);
         $zeroSkipOk = $DelaysProp->getValue() === [] && $LastDelayProp->getValue() === null;

         // Negative, NAN, INF, -INF throw InvalidArgumentException
         $badThrown = 0;
         foreach ([-0.01, -1, NAN, INF, -INF] as $bad) {
            try {
               $ResSlp->sleep($bad);
            }
            catch (InvalidArgumentException) {
               $badThrown++;
            }
         }
         $badOk = $badThrown === 5;

         // Inside a Fiber: 9.99999999999999e-10 must NOT drop 1e-9; precision=4 must NOT collide 1.0 vs 1.0004 (R6-CORR-3)
         $ResSlpFiber = new Response;
         $FiberProp = new ReflectionProperty(Response::class, 'Fiber');
         $FSlp = new Fiber(static function () use ($ResSlpFiber): void {
            $ResSlpFiber->sleep(9.99999999999999e-10); // 0ns: no suspend
            $ResSlpFiber->sleep(1e-9);                 // 1ns: MUST suspend!
            $ResSlpFiber->sleep(0.01);
            $ResSlpFiber->sleep(0.01);
            $ResSlpFiber->sleep(1);
            $ResSlpFiber->sleep(1.0);
            ini_set('precision', '4');
            $ResSlpFiber->sleep(1.0004);
         });
         $FiberProp->setValue($ResSlpFiber, $FSlp);
         $d0 = $FSlp->start();
         $d1 = $FSlp->resume();
         $d2 = $FSlp->resume();
         $d3 = $FSlp->resume();
         $d4 = $FSlp->resume();
         $dPrec = $FSlp->resume();
         $FSlp->resume();
         $mruDelayOk = $d0 instanceof Delay && $d0->nanoseconds === 1
            && $d1 instanceof Delay
            && $d2 === $d1
            && $d3 instanceof Delay && $d3->seconds === 1
            && $d4 instanceof Delay && $d4->seconds === 1.0
            && $d3 !== $d4
            && $dPrec instanceof Delay && $dPrec->nanoseconds === 1_000_400_000;

         // Cap 64 enforced cleanly even past 70 distinct durations
         for ($k = 1; $k <= 70; $k++) {
            $ResSlp->sleep($k * 0.001);
         }
         $capOk = count($DelaysProp->getValue()) === 64;
         $sleepCacheOk = $zeroSkipOk && $badOk && $mruDelayOk && $capOk;
      }
      finally {
         if ($savedPrecision !== false) {
            ini_set('precision', $savedPrecision);
         }
         $DelaysProp->setValue(null, $savedDelays);
         $LastDelayProp->setValue(null, $savedLastDelay);
         $LastSecProp->setValue(null, $savedLastSec);
      }

      // 6) Response::$cleaned skips 2nd clean() in $Leave on settled fast path,
      //    but stays false on Resources::release() throw, custom Body, or hasFiles=true
      $CleanedProp = new ReflectionProperty(Response::class, 'cleaned');
      $LeaveProp = new ReflectionProperty(Response::class, 'Leave');
      $LoopProp = new ReflectionProperty(Response::class, 'Loop');
      $cleanCountOk = true;
      foreach (['clean', 'throw', 'customBody', 'hasFiles'] as $cleanMode) {
         $cleanCounter = 0;
         $ReqCnt = new class($cleanCounter) extends Request {
            // * Data
            private int $cnt;
            public function __construct (int &$cnt)
            {
               $this->cnt = &$cnt;
               parent::__construct();
            }
            public function clean (bool $release = true): void
            {
               $this->cnt++;
               parent::clean($release);
            }
         };
         $ResCnt = new Response;
         (new ReflectionProperty(Response::class, 'Request'))->setValue($ResCnt, $ReqCnt);
         if ($cleanMode === 'throw') {
            $ResCnt->Resources->define('BoomClean', static fn (): Resource => new class extends Resource {
               public function clean (): void
               {
                  throw new RuntimeException('boom-res-clean');
               }
            });
            $_ = $ResCnt->Resources->fetch('BoomClean');
         }
         else if ($cleanMode === 'customBody') {
            $ResCnt->Resources->define('SwapBody', static fn (): Resource => new class($ReqCnt) extends Resource {
               // * Data
               private Request $Req;
               public function __construct (Request $Req)
               {
                  $this->Req = $Req;
                  parent::__construct();
               }
               public function clean (): void
               {
                  (new ReflectionProperty(Request::class, 'Body'))->setValue($this->Req, new class extends Body {});
               }
            });
            $_ = $ResCnt->Resources->fetch('SwapBody');
         }
         else if ($cleanMode === 'hasFiles') {
            $ResCnt->Resources->define('SetFiles', static fn (): Resource => new class($ReqCnt) extends Resource {
               // * Data
               private Request $Req;
               public function __construct (Request $Req)
               {
                  $this->Req = $Req;
                  parent::__construct();
               }
               public function clean (): void
               {
                  (new ReflectionProperty(Request::class, 'hasFiles'))->setValue($this->Req, true);
               }
            });
            $_ = $ResCnt->Resources->fetch('SetFiles');
         }
         $CanCnt = Cancellation::open(new stdClass);
         $PkgCnt = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
         $PkgCnt->Socket = null;
         $FCnt = new Fiber($LoopFn);
         $RefCnt = WeakReference::create($FCnt);
         $FCnt->start([
            static function (Response $R): void {
               $R->send('ok');
            },
            $ResCnt,
            $PkgCnt,
            'en-US',
            $CanCnt,
            null,
            false,
            0,
            null,
            'DETACH',
            $RefCnt,
         ]);
         $cleanedAfterLoop = $CleanedProp->getValue($ResCnt);
         $LeaveClosure = $LeaveProp->getValue();
         if ($LeaveClosure instanceof Closure) {
            $LeaveClosure($ResCnt, $FCnt, $CanCnt);
         }
         if ($cleanMode === 'clean') {
            if ($cleanedAfterLoop !== true || $cleanCounter !== 1) {
               $cleanCountOk = false;
            }
            $ClonedCnt = clone $ResCnt;
            if ($CleanedProp->getValue($ClonedCnt) !== false) {
               $cleanCountOk = false;
            }
            $ResCnt->reset($PkgStub, new Request);
            if ($CleanedProp->getValue($ResCnt) !== false) {
               $cleanCountOk = false;
            }
         }
         else {
            if ($cleanedAfterLoop !== false || $cleanCounter !== 2) {
               $cleanCountOk = false;
            }
         }
      }
      $loopCachedOk = $LoopProp->getValue() instanceof Closure;

      // 7) Resources::release() & Releasable mixed $Reference: single WeakReference + stand-in + subclass intact
      $ResRel = new Response;
      $PlainRel = $ResRel->Plaintext;
      $JsonRel = $ResRel->JSON;
      $ResRel->Resources->release();

      $ResSub = new Response;
      $SubPlain = new class($ResSub) extends Plaintext {};
      $ResSub->Resources->define('SubPlain', static fn () => $SubPlain);
      $_ = $ResSub->Resources->fetch('SubPlain');
      $ResSub->Resources->release();

      $ResRefProp = new ReflectionProperty(Resources::class, 'Reference');
      $PlainRefProp = new ReflectionProperty(Plaintext::class, 'Reference');
      $JsonRefProp = new ReflectionProperty(JSON::class, 'Reference');
      $SubRespProp = new ReflectionProperty(Plaintext::class, 'Response');

      $SharedRef = $ResRefProp->getValue($ResRel->Resources);
      $sharedRefOk = $SharedRef instanceof WeakReference
         && $PlainRefProp->getValue($PlainRel) === $SharedRef
         && $JsonRefProp->getValue($JsonRel) === $SharedRef
         && $SubRespProp->isInitialized($PlainRel) === false
         && $SubRespProp->isInitialized($SubPlain) === true
         && $SubRespProp->getValue($SubPlain) === $ResSub;
      // Still answers for live $ResRel while alive
      $PlainRel->send('alive');
      $liveResolveOk = $ResRel->Body->raw === 'alive';
      // Drop $ResRel (clearing $Owner as Response::loop() does) -> freed by refcount, detached stand-in answers cleanly
      (new ReflectionProperty(Response::class, 'Owner'))->setValue($ResRel, null);
      $ResRel = null;
      $StandIn1 = $PlainRel->send('gone1');
      $StandIn2 = $PlainRel->send('gone2');
      $standInOk = $StandIn1 !== $StandIn2
         && $StandIn1->deferred === true && $StandIn1->Request === null
         && $StandIn1->Body->raw === 'gone1' && $StandIn2->Body->raw === 'gone2';

      $b1Diag = json_encode([
         'headerPreset' => $headerPresetOk,
         'decSet' => $decSetOk,
         'decClear' => $decClearOk,
         'bodiesPool' => $bodiesPoolOk,
         'holdPool' => $holdPoolOk,
         'sleepCache' => $sleepCacheOk,
         'cleanCount' => $cleanCountOk,
         'loopCached' => $loopCachedOk,
         'sharedRef' => $sharedRefOk,
         'liveResolve' => $liveResolveOk,
         'standIn' => $standInOk,
      ]);

      yield assert(
         assertion: $headerPresetOk && $decSetOk && $decClearOk && $bodiesPoolOk
            && $holdPoolOk && $sleepCacheOk && $cleanCountOk && $loopCachedOk
            && $sharedRefOk && $liveResolveOk && $standInOk,
         description: "B1: Header preset interning, Packages Decoder hook, Bodies::\$BuffersPool H-HSC-5/clone isolation, Exchange::\$HoldPool/alias(), Delay MRU+pack('d')+cap64, Response::\$Loop/\$cleaned, and Resources single WeakReference: {$b1Diag}"
      );
   }
);
