<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_fill_keys;
use function base64_encode;
use function basename;
use function class_exists;
use function count;
use function explode;
use function fclose;
use function gc_collect_cycles;
use function is_resource;
use function json_encode;
use function str_contains;
use function str_replace;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function strstr;
use Closure;
use Fiber;
use Generator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Throwable;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Throwables\Errors;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\CLI\Terminal;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as HTTP2Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Authentications\Basic;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handling as SessionHandling;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


if (class_exists(__NAMESPACE__ . '\\U1157Header', false) === false) {
   /**
    * Request head stand-in for `Catcher::respond()` catch-boundary legs:
    * its first read restores the real `Header` and throws the armed trap
    * during Production content negotiation so `catch (Throwable $CatcherError)`
    * executes non-vacuously.
    */
   class U1157Header extends Header
   {
      // * Data
      public static null|Closure $Trap = null;


      public function get (string $name): null|string
      {
         $Trap = self::$Trap;
         if ($Trap !== null) {
            self::$Trap = null;
            $Trap();
         }

         return parent::get($name);
      }
   }
}

if (class_exists(__NAMESPACE__ . '\\U1157ChainThrowable', false) === false) {
   /**
    * Deterministic N-hop throwing-destructor exception chain with a static
    * disarm switch so `finally` cleanup never triggers destructors on exit.
    */
   class U1157ChainThrowable extends RuntimeException
   {
      // * Data
      public static bool $armed = true;
      public static int $destroyed = 0;
      public int $remaining;


      public function __construct (string $message, int $remaining)
      {
         parent::__construct($message);

         $this->remaining = $remaining;
      }

      public function __destruct ()
      {
         self::$destroyed++;
         if (self::$armed && $this->remaining > 0) {
            $next = $this->remaining - 1;
            throw new self("chain-hop-{$next}", $next);
         }
      }
   }
}


/**
 * TASK-93 — Regression proofs for `REQ-21`, `REQ-22`, and `ENC-20`:
 * - `REQ-21`: `Exchange::track($Request, ...)` is detached on `Request::reset()`,
 *   `Request::assume()`, and encoder/decoder pool parking (`Encoders::detach()`,
 *   `Decoder_::detach()`), refusing pool reuse across tenants so neither finished
 *   nor unfinished `Exchange` snapshots suppress or observe Tenant B.
 * - `REQ-22`: `Cancellation`, `Ownership`, and `Exchange` WeakMaps on `Request`,
 *   `Request->Header`, and `Request->Body` never bleed across pooled requests;
 *   `Cancellation::unlink()` preserves shared tokens, monotonic `$Owners`, and
 *   `Fiber` null tombstones while draining re-arming/throwing destructors.
 * - `ENC-20`: `Throwables::drop()` bounds and quarantines multi-hop throwing
 *   destructor chains (including PHP 8.5 & 8.6 JIT), `Throwables::notify()`
 *   contains throwing-dtor reporters without skipping siblings, and both
 *   `Encoder_` and `Encoder_Testing` contain throwing-dtor exceptions across
 *   `Catcher::respond()` and all recovering `Received`/`routing`/`Session`/`Handled`
 *   catch boundaries.
 */
return new Test(
   description: 'REQ-21 / REQ-22 / ENC-20: pooled Request WeakMap isolation and destructor-safe error boundaries',
   test: new Assertions(Case: function (): Generator {
      $PoolProp = new ReflectionProperty(Decoder_::class, 'Pool');
      $TaintedProp = new ReflectionProperty(Decoder_::class, 'Tainted');
      $HeaderProp = new ReflectionProperty(Request::class, 'Header');
      $AuthTokenProp = new ReflectionProperty(Request::class, 'authToken');
      $AuthUserProp = new ReflectionProperty(Request::class, 'authUsername');
      $AuthPasswordProp = new ReflectionProperty(Request::class, 'authPassword');
      $AuthCredentialsProp = new ReflectionProperty(Request::class, 'AuthCredentials');
      $ReqFieldsProp = new ReflectionProperty(Request::class, '_fields');
      $ReqSessionedProp = new ReflectionProperty(Request::class, 'sessioned');
      $ErrorsProp = new ReflectionProperty(Errors::class, 'errors');
      $errorsBeforeCount = count((array) $ErrorsProp->getValue());
      $OwnersProp = new ReflectionProperty(Cancellation::class, 'Owners');
      $SnapshotsProp = new ReflectionProperty(Exchange::class, 'Snapshots');
      $ScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $ExchangeTrackedProp = new ReflectionProperty(Exchange::class, 'tracked');
      $CancellationTrackedProp = new ReflectionProperty(Cancellation::class, 'tracked');
      $OwnershipTrackedProp = new ReflectionProperty(Ownership::class, 'tracked');
      $HeaderObjectsProp = new ReflectionProperty(Header::class, 'objects');
      $DeferralsProp = new ReflectionProperty(Response::class, 'deferrals');
      $SharedWireProp = new ReflectionProperty(Response::class, 'sharedWire');
      $SharedWireStatusProp = new ReflectionProperty(Response::class, 'sharedWireStatus');
      $SharedWireHeaderProp = new ReflectionProperty(Response::class, 'sharedWireHeader');
      $SharedWireBodyProp = new ReflectionProperty(Response::class, 'sharedWireBody');
      $EncGuardedProp = new ReflectionProperty(Encoder_::class, 'guarded');
      $SapiKeyProp = new ReflectionProperty(SAPI::class, 'key');
      $ExchangeWatchedProp = new ReflectionProperty(Exchange::class, 'watched');
      $CancellationWatchedProp = new ReflectionProperty(Cancellation::class, 'watched');
      $OwnershipWatchedProp = new ReflectionProperty(Ownership::class, 'watched');
      $QuarantineProp = new ReflectionProperty(Throwables::class, 'Quarantine');
      $SupervisedProp = new ReflectionProperty(Connections::class, 'Supervised');
      $LingeringProp = new ReflectionProperty(Connections::class, 'Lingering');
      $SweeperProp = new ReflectionProperty(Connections::class, 'Sweeper');
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $ConnBucketsProp = new ReflectionProperty(Connections::class, 'Buckets');
      $ConnHeapProp = new ReflectionProperty(Connections::class, 'Heap');
      $ConnQueuedProp = new ReflectionProperty(Connections::class, 'queued');
      $ConnMinDueProp = new ReflectionProperty(Connections::class, 'minDue');
      $ConnExpiringProp = new ReflectionProperty(Connections::class, 'Expiring');
      $PkgActiveProp = new ReflectionProperty(TCP_Packages::class, 'active');
      $PkgExpiringProp = new ReflectionProperty(TCP_Packages::class, 'Expiring');

      // ! Snapshot all process-global state mutated by this test (TP-4 / TP-R2-5)
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldTcpDecoder = TCP_Server_CLI::$Decoder;
      $OldTcpEncoder = TCP_Server_CLI::$Encoder;
      $OldTcpApplication = TCP_Server_CLI::$Application;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldSapiKey = (string) $SapiKeyProp->getValue();
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $oldEnableH2 = HTTP_Server_CLI::$enableHTTP2;
      $oldProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $OldCatcher = Catcher::$Environment;
      $OldReporters = Throwables::$reporters;
      $OldQuarantine = (array) $QuarantineProp->getValue();
      $OldEmitter = isSet(Emitter::$Instance) ? Emitter::$Instance : null;
      $OldSessionHandler = SessionHandler::$instance;
      $OldPool = $PoolProp->getValue();
      $OldTainted = $TaintedProp->getValue();
      $OldOuterSnapshots = $SnapshotsProp->getValue();
      $OldOuterOwners = $OwnersProp->getValue();
      $OldOuterScopes = $ScopesProp->getValue();
      $oldOuterExTracked = (bool) $ExchangeTrackedProp->getValue();
      $oldOuterCanTracked = (bool) $CancellationTrackedProp->getValue();
      $oldOuterOwnTracked = (bool) $OwnershipTrackedProp->getValue();
      $oldHeaderObjects = (bool) $HeaderObjectsProp->getValue();
      $oldDeferrals = (int) $DeferralsProp->getValue();
      $oldSharedWire = (string) $SharedWireProp->getValue();
      $oldSharedWireStatus = (string) $SharedWireStatusProp->getValue();
      $oldSharedWireHeader = (string) $SharedWireHeaderProp->getValue();
      $oldSharedWireBody = (string) $SharedWireBodyProp->getValue();
      $oldEncGuarded = (bool) $EncGuardedProp->getValue();
      $oldOuterExWatched = (array) $ExchangeWatchedProp->getValue();
      $oldOuterCanWatched = (array) $CancellationWatchedProp->getValue();
      $oldOuterOwnWatched = (array) $OwnershipWatchedProp->getValue();
      $OldSupervised = $SupervisedProp->getValue();
      $OldLingering = $LingeringProp->getValue();
      $OldSweeper = $SweeperProp->getValue();
      $oldSweep = $SweepProp->getValue();
      $OldConnBuckets = $ConnBucketsProp->getValue();
      $OldConnHeap = $ConnHeapProp->getValue();
      $OldConnQueued = $ConnQueuedProp->getValue();
      $oldConnMinDue = $ConnMinDueProp->getValue();
      $OldConnExpiring = $ConnExpiringProp->getValue();
      $OldPkgActive = $PkgActiveProp->getValue();
      $OldPkgExpiring = $PkgExpiringProp->getValue();
      $OldConnectionsList = Connections::$Connections;
      $OldIpConnections = Connections::$ipConnections;
      $OldTerminal = isSet(Terminal::$Terminal) ? Terminal::$Terminal : null;
      $rearmArmed = true;

      $Sockets = [];
      $Decoder = new Decoder_;
      $TestServer = new HTTP_Server_CLI;
      $TestConnections = new Connections($TestServer);
      $TestSelect = new Select($TestConnections);
      $Open = static function (int $port = 12345) use (&$Sockets): Connection {
         $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('1.157 could not open socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         return new Connection($Pair[0], '127.0.0.1', $port);
      };
      $ClearPool = static function () use ($PoolProp, $TaintedProp): void {
         $PoolProp->setValue(null, null);
         $TaintedProp->setValue(null, null);
      };
      // ! TP-R2-1: isolate single-registry legs by resetting all 3 monotonic
      //   `$tracked` flags to `false` before each leg so ONLY the leg's own
      //   watched registry flips to `true` and wakes `detach()`.
      $IsolateTracked = static function (string $expected, Closure $Fn) use (
         $ExchangeTrackedProp,
         $CancellationTrackedProp,
         $OwnershipTrackedProp,
         $HeaderObjectsProp,
      ): bool {
         $prevEx = (bool) $ExchangeTrackedProp->getValue();
         $prevCan = (bool) $CancellationTrackedProp->getValue();
         $prevOwn = (bool) $OwnershipTrackedProp->getValue();
         $prevHdr = (bool) $HeaderObjectsProp->getValue();
         try {
            $ExchangeTrackedProp->setValue(null, false);
            $CancellationTrackedProp->setValue(null, false);
            $OwnershipTrackedProp->setValue(null, false);
            if ($expected === 'none') {
               $HeaderObjectsProp->setValue(null, false);
            }
            $ok = (bool) $Fn();
            $flagsOk = match ($expected) {
               'exchange' => $ExchangeTrackedProp->getValue() === true
                  && $CancellationTrackedProp->getValue() === false
                  && $OwnershipTrackedProp->getValue() === false,
               'cancel' => $ExchangeTrackedProp->getValue() === false
                  && $CancellationTrackedProp->getValue() === true
                  && $OwnershipTrackedProp->getValue() === false,
               'ownership' => $ExchangeTrackedProp->getValue() === false
                  && $CancellationTrackedProp->getValue() === false
                  && $OwnershipTrackedProp->getValue() === true,
               'none' => $ExchangeTrackedProp->getValue() === false
                  && $CancellationTrackedProp->getValue() === false
                  && $OwnershipTrackedProp->getValue() === false,
               default => true,
            };

            return $ok && $flagsOk;
         }
         finally {
            $ExchangeTrackedProp->setValue(null, $prevEx);
            $CancellationTrackedProp->setValue(null, $prevCan);
            $OwnershipTrackedProp->setValue(null, $prevOwn);
            $HeaderObjectsProp->setValue(null, $prevHdr);
         }
      };
      $Answer = static function (string $wire): array {
         $parts = explode("\r\n\r\n", $wire, 2);

         return [strstr($parts[0], "\r\n", true) ?: $parts[0], ($parts[1] ?? null) === ''];
      };
      $Guard = new class implements Disconnecting {
         public function disconnect (): void
         {
         }
      };

      try {
         TCP_Server_CLI::$Event = $TestSelect;
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         Cache::flush();

         // =====================================================================
         // 0) Cold-registry monotonic `$tracked` + watchlist proofs
         // =====================================================================
         $OldSnapshots = $SnapshotsProp->getValue();
         $OldOwnersCold = $OwnersProp->getValue();
         $OldScopes = $ScopesProp->getValue();
         $oldExTracked = (bool) $ExchangeTrackedProp->getValue();
         $oldCanTracked = (bool) $CancellationTrackedProp->getValue();
         $oldOwnTracked = (bool) $OwnershipTrackedProp->getValue();
         $oldExWatched = (array) $ExchangeWatchedProp->getValue();
         $oldCanWatched = (array) $CancellationWatchedProp->getValue();
         $oldOwnWatched = (array) $OwnershipWatchedProp->getValue();
         $coldTracked = [];
         try {
            // Prime bind() on Encoder_ and Request while registries are cold
            $SnapshotsProp->setValue(null, null);
            $OwnersProp->setValue(null, null);
            $ScopesProp->setValue(null, null);
            $ExchangeTrackedProp->setValue(null, false);
            $CancellationTrackedProp->setValue(null, false);
            $OwnershipTrackedProp->setValue(null, false);

            // Clean sync request while all 3 tracked flags are false must pool
            $ClearPool();
            Emitter::$Instance = new Emitter;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('COLD-CLEAN');
            $CColdClean = $Open(12090);
            $rawCold = "GET /cold-clean HTTP/1.1\r\nHost: c.test\r\n\r\n";
            $Decoder->decode($CColdClean, $rawCold, strlen($rawCold));
            $lenCold = null;
            Encoder_::encode($CColdClean, $lenCold);
            $coldCleanPooled = $PoolProp->getValue() !== null
               && $ExchangeTrackedProp->getValue() === false
               && $CancellationTrackedProp->getValue() === false
               && $OwnershipTrackedProp->getValue() === false;

            // Unrelated owners (Connection::close, Fiber, stdClass) MUST NOT flip $tracked
            Ownership::close($Open(12093));
            $ownUnrelatedStayedFalse = $OwnershipTrackedProp->getValue() === false;
            $ColdFiberTok = Cancellation::open(new Fiber(static function (): void {}));
            $canUnrelatedStayedFalse = $CancellationTrackedProp->getValue() === false;
            $ColdFiberTok->finish();
            $ColdUnrelatedEx = new Exchange;
            $ColdUnrelatedEx->finish(200);
            Exchange::track(new stdClass, $ColdUnrelatedEx);
            $exUnrelatedStayedFalse = $ExchangeTrackedProp->getValue() === false;

            // TP-3: Ownership::join() on watched Header flips Ownership::$tracked BEFORE close()
            $ClearPool();
            SAPI::$Handler = static function (Request $R, Response $Res) use ($Guard): Response {
               Ownership::join($R->Header, $Guard);

               return $Res->send('COLD-OWN-JOIN');
            };
            $CColdOwnJoin = $Open(12094);
            $rawColdOwnJoin = "GET /cold-own-join HTTP/1.1\r\nHost: c.test\r\n\r\n";
            $Decoder->decode($CColdOwnJoin, $rawColdOwnJoin, strlen($rawColdOwnJoin));
            $lenCold = null;
            Encoder_::encode($CColdOwnJoin, $lenCold);
            $coldOwnJoinFlipped = $OwnershipTrackedProp->getValue() === true
               && $PoolProp->getValue() === null;

            // Reset Ownership registry before isolating Ownership::close()
            $ScopesProp->setValue(null, null);
            $OwnershipTrackedProp->setValue(null, false);

            // Ownership::close() on watched Body flips Ownership::$tracked & refuses pooling
            $ClearPool();
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               Ownership::close($R->Body);

               return $Res->send('COLD-OWN-CLOSE');
            };
            $CColdOwn = $Open(12091);
            $rawColdOwn = "GET /cold-own-close HTTP/1.1\r\nHost: c.test\r\n\r\n";
            $Decoder->decode($CColdOwn, $rawColdOwn, strlen($rawColdOwn));
            $lenCold = null;
            Encoder_::encode($CColdOwn, $lenCold);
            $coldOwnFlipped = $OwnershipTrackedProp->getValue() === true
               && $PoolProp->getValue() === null;

            // Exchange::track() on watched Request flips Exchange::$tracked & Request::reset() detaches
            $ColdExReq = new Request;
            $ColdEx = new Exchange;
            $ColdEx->finish(200);
            Exchange::track($ColdExReq, $ColdEx);
            $coldExFlipped = $ExchangeTrackedProp->getValue() === true;
            $ColdExReq->reset();
            $coldExDetached = Exchange::fetch($ColdExReq) === null;

            // Cancellation::claim() on watched Request flips Cancellation::$tracked & Request::assume() unlinks
            $ColdCanReq = new Request;
            $ColdCanTok = new Cancellation;
            Cancellation::claim($ColdCanReq, $ColdCanTok);
            $coldCanFlipped = $CancellationTrackedProp->getValue() === true;
            $ColdCanReq->assume(new Request, $Open(12092));
            $coldCanUnlinked = Cancellation::fetch($ColdCanReq) === null;
            $ColdCanTok->finish();

            // Pre-bind registration ordering: entries added BEFORE watch() still flip $tracked on watch()
            $SnapshotsProp->setValue(null, null);
            $OwnersProp->setValue(null, null);
            $ScopesProp->setValue(null, null);
            $ExchangeWatchedProp->setValue(null, []);
            $CancellationWatchedProp->setValue(null, []);
            $OwnershipWatchedProp->setValue(null, []);
            $ExchangeTrackedProp->setValue(null, false);
            $CancellationTrackedProp->setValue(null, false);
            $OwnershipTrackedProp->setValue(null, false);

            // Fiber null tombstone alone must not flip Cancellation::$tracked when watching Fiber
            $TombFiber = new Fiber(static function (): void {});
            $TombTok = Cancellation::open($TombFiber);
            $TombTok->finish();
            Cancellation::watch(Fiber::class);
            $tombstoneSkipped = $CancellationTrackedProp->getValue() === false;
            $CancellationWatchedProp->setValue(null, []);

            $PreReq = new Request;
            $PreEx = new Exchange;
            $PreEx->finish(200);
            Ownership::join($PreReq, $Guard);
            Exchange::track($PreReq, $PreEx);
            $PreTok = Cancellation::open($PreReq);
            $preBeforeWatchFalse = $OwnershipTrackedProp->getValue() === false
               && $ExchangeTrackedProp->getValue() === false
               && $CancellationTrackedProp->getValue() === false;

            Ownership::watch(Request::class);
            Exchange::watch(Request::class);
            Cancellation::watch(Request::class);
            $preAfterWatchTrue = $OwnershipTrackedProp->getValue() === true
               && $ExchangeTrackedProp->getValue() === true
               && $CancellationTrackedProp->getValue() === true;
            $PreTok->finish();

            $coldTracked = [
               'cold_clean_pooled' => $coldCleanPooled,
               'own_unrelated_false' => $ownUnrelatedStayedFalse,
               'can_unrelated_false' => $canUnrelatedStayedFalse,
               'ex_unrelated_false' => $exUnrelatedStayedFalse,
               'ownership_join_flipped' => $coldOwnJoinFlipped,
               'ownership_close_flipped' => $coldOwnFlipped,
               'exchange_track_flipped' => $coldExFlipped,
               'exchange_reset_detached' => $coldExDetached,
               'cancellation_claim_flipped' => $coldCanFlipped,
               'cancellation_assume_unlinked' => $coldCanUnlinked,
               'tombstone_skipped' => $tombstoneSkipped,
               'pre_before_watch_false' => $preBeforeWatchFalse,
               'pre_after_watch_true' => $preAfterWatchTrue,
            ];
         }
         finally {
            $SnapshotsProp->setValue(null, $OldSnapshots);
            $OwnersProp->setValue(null, $OldOwnersCold);
            $ScopesProp->setValue(null, $OldScopes);
            $ExchangeWatchedProp->setValue(null, $oldExWatched);
            $CancellationWatchedProp->setValue(null, $oldCanWatched);
            $OwnershipWatchedProp->setValue(null, $oldOwnWatched);
            $ExchangeTrackedProp->setValue(null, $oldExTracked);
            $CancellationTrackedProp->setValue(null, $oldCanTracked);
            $OwnershipTrackedProp->setValue(null, $oldOwnTracked);
            // ! Re-ensure Request/Header/Body stay watched for the rest of the test & worker
            Exchange::watch(Request::class);
            Exchange::watch(Header::class);
            Exchange::watch(Body::class);
            Cancellation::watch(Request::class);
            Cancellation::watch(Header::class);
            Cancellation::watch(Body::class);
            Ownership::watch(Request::class);
            Ownership::watch(Header::class);
            Ownership::watch(Body::class);
         }

         yield new Assertion(
            description: 'Cold-registry monotonic $tracked watchlist: unrelated Connection/Fiber/stdClass never flip flags, watched Request/Header/Body flip live aliases immediately (including pre-bind entries)',
         )
            ->expect($coldTracked)
            ->to->be([
               'cold_clean_pooled' => true,
               'own_unrelated_false' => true,
               'can_unrelated_false' => true,
               'ex_unrelated_false' => true,
               'ownership_join_flipped' => true,
               'ownership_close_flipped' => true,
               'exchange_track_flipped' => true,
               'exchange_reset_detached' => true,
               'cancellation_claim_flipped' => true,
               'cancellation_assume_unlinked' => true,
               'tombstone_skipped' => true,
               'pre_before_watch_false' => true,
               'pre_after_watch_true' => true,
            ])
            ->assert();

         // =====================================================================
         // 1) REQ-21: direct reset()/assume() + Exchange::untrack() re-arming/dtor
         // =====================================================================
         $Req = new Request;
         $FinishedEx = new Exchange;
         $FinishedEx->finish(200);
         Exchange::track($Req, $FinishedEx);
         $beforeFinishedReset = Exchange::fetch($Req) === $FinishedEx;
         $Req->reset();
         $afterFinishedReset = Exchange::fetch($Req);

         Exchange::track($Req, $FinishedEx);
         $Tpl = new Request;
         $Conn = $Open();
         $Req->assume($Tpl, $Conn);
         $afterFinishedAssume = Exchange::fetch($Req);

         $UnfinishedEx = new Exchange;
         $unfinCodes = [];
         $UnfinishedEx->observe(static function (Exchange $Ex, null|int $code) use (&$unfinCodes): void {
            $unfinCodes[] = $code;
         });
         Exchange::track($Req, $UnfinishedEx);
         $beforeUnfinReset = Exchange::fetch($Req) === $UnfinishedEx;
         $Req->reset();
         $afterUnfinReset = Exchange::fetch($Req);
         Exchange::track($Req, $UnfinishedEx);
         $Req->assume($Tpl, $Conn);
         $afterUnfinAssume = Exchange::fetch($Req);

         // TP-1: Header and Body individually for Exchange::track and Cancellation::open across reset() and assume()
         $subDetach = [];
         foreach (['header', 'body'] as $part) {
            $SubTarget = $part === 'header' ? $Req->Header : $Req->Body;
            Exchange::track($SubTarget, $FinishedEx);
            $exBeforeR = Exchange::fetch($SubTarget) === $FinishedEx;
            $Req->reset();
            $exAfterR = Exchange::fetch($SubTarget) === null;

            Exchange::track($SubTarget, $FinishedEx);
            $Req->assume($Tpl, $Conn);
            $exAfterA = Exchange::fetch($SubTarget) === null;

            $SubTokR = Cancellation::open($SubTarget);
            $canBeforeR = Cancellation::fetch($SubTarget) === $SubTokR;
            $Req->reset();
            $canAfterR = Cancellation::fetch($SubTarget) === null;
            $SubTokR->finish();

            $SubTokA = Cancellation::open($SubTarget);
            $Req->assume($Tpl, $Conn);
            $canAfterA = Cancellation::fetch($SubTarget) === null;
            $SubTokA->finish();

            $subDetach[$part] = $exBeforeR && $exAfterR && $exAfterA && $canBeforeR && $canAfterR && $canAfterA;
         }

         // @ Exchange::untrack(): re-arming observer + throwing-dtor object contained
         $Target = new stdClass;
         $rearmed = 0;
         $ReArmEx = new Exchange;
         $TrapDtor = new class {
            public function __destruct ()
            {
               throw new RuntimeException('req21-untrack-dtor');
            }
         };
         $ReArmEx->observe(static function () use ($Target, &$rearmed, $TrapDtor): void {
            $_ = $TrapDtor;
            if ($rearmed === 0) {
               $rearmed++;
               $NextEx = new Exchange;
               $NextEx->finish(204);
               Exchange::track($Target, $NextEx);
            }
         });
         Exchange::track($Target, $ReArmEx);
         unset($ReArmEx, $TrapDtor);
         $untrackEscaped = null;
         $untrackResult = false;
         try {
            $untrackResult = Exchange::untrack($Target);
         }
         catch (Throwable $E) {
            $untrackEscaped = $E->getMessage();
         }
         $afterUntrack = Exchange::fetch($Target);

         yield new Assertion(
            description: 'REQ-21: Request::reset()/assume() detach tracked Exchange snapshots and Exchange::untrack() drains re-arming/throwing destructors',
         )
            ->expect([
               'before_finished_reset' => $beforeFinishedReset,
               'after_finished_reset' => $afterFinishedReset,
               'after_finished_assume' => $afterFinishedAssume,
               'before_unfin_reset' => $beforeUnfinReset,
               'after_unfin_reset' => $afterUnfinReset,
               'after_unfin_assume' => $afterUnfinAssume,
               'sub_detach' => $subDetach,
               'untrack_result' => $untrackResult,
               'untrack_rearmed' => $rearmed,
               'untrack_escaped' => $untrackEscaped,
               'after_untrack' => $afterUntrack,
            ])
            ->to->be([
               'before_finished_reset' => true,
               'after_finished_reset' => null,
               'after_finished_assume' => null,
               'before_unfin_reset' => true,
               'after_unfin_reset' => null,
               'after_unfin_assume' => null,
               'sub_detach' => ['header' => true, 'body' => true],
               'untrack_result' => true,
               'untrack_rearmed' => 1,
               'untrack_escaped' => null,
               'after_untrack' => null,
            ])
            ->assert();

         // =====================================================================
         // 2) REQ-21 E2E: finished & unfinished Exchange across BOTH encoders
         // =====================================================================
         $req21E2e = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Cache::flush();

            // 2a) Finished Exchange tracked on Request A must not pool or suppress Tenant B
            $ClearPool();
            $mode = 'tenantA';
            $TenantAFin = new Exchange;
            $TenantAFin->finish(200);
            $ReqA = null;
            $ReqB = null;
            $leakedFin = true;

            SAPI::$Handler = static function (Request $R, Response $Res) use (
               &$mode,
               $TenantAFin,
               &$ReqA,
               &$ReqB,
               &$leakedFin,
            ): Response {
               if ($mode === 'tenantA') {
                  $ReqA = $R;
                  Exchange::track($R, $TenantAFin);

                  return $Res->send('A-FIN');
               }
               $ReqB = $R;
               $leakedFin = Exchange::fetch($R) !== null;
               $Res->guard();

               return $Res->send('B-FIN');
            };

            $rawA = "GET /req21-fin-a HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $CA = $Open(12001);
            $Decoder->decode($CA, $rawA, strlen($rawA));
            $lenA = null;
            $wireA = $EncClass::encode($CA, $lenA);
            $poolAfterFinA = $PoolProp->getValue();

            $mode = 'tenantB';
            $rawB = "GET /req21-fin-b HTTP/1.1\r\nHost: b.test\r\n\r\n";
            $CB = $Open(12002);
            $Decoder->decode($CB, $rawB, strlen($rawB));
            $lenB = null;
            $wireB = $EncClass::encode($CB, $lenB);

            // 2b) Unfinished Exchange tracked on Request A must not observe Tenant B's status
            $ClearPool();
            $mode = 'tenantA';
            $TenantAUnfin = new Exchange;
            $observedCodes = [];
            $TenantAUnfin->observe(static function (Exchange $Ex, null|int $code) use (&$observedCodes): void {
               $observedCodes[] = $code;
            });
            $ReqA2 = null;
            $ReqB2 = null;
            $leakedUnfin = true;

            SAPI::$Handler = static function (Request $R, Response $Res) use (
               &$mode,
               $TenantAUnfin,
               &$ReqA2,
               &$ReqB2,
               &$leakedUnfin,
            ): Response {
               if ($mode === 'tenantA') {
                  $ReqA2 = $R;
                  Exchange::track($R, $TenantAUnfin);

                  return $Res->send('A-UNFIN');
               }
               $ReqB2 = $R;
               $leakedUnfin = Exchange::fetch($R) !== null;
               $Res->guard();

               return $Res(code: 201, body: 'B-UNFIN');
            };

            $rawA2 = "GET /req21-unfin-a HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $CA2 = $Open(12003);
            $Decoder->decode($CA2, $rawA2, strlen($rawA2));
            $lenA2 = null;
            $wireA2 = $EncClass::encode($CA2, $lenA2);
            $poolAfterUnfinA = $PoolProp->getValue();

            $mode = 'tenantB';
            $rawB2 = "GET /req21-unfin-b HTTP/1.1\r\nHost: b.test\r\n\r\n";
            $CB2 = $Open(12004);
            $Decoder->decode($CB2, $rawB2, strlen($rawB2));
            $lenB2 = null;
            $wireB2 = $EncClass::encode($CB2, $lenB2);

            $req21E2e[$short] = [
               'fin_wireA' => str_contains($wireA, 'A-FIN'),
               'fin_pool_refused' => $poolAfterFinA === null,
               'fin_fresh_req' => $ReqA !== null && $ReqB !== null && $ReqA !== $ReqB,
               'fin_no_leak' => $leakedFin === false,
               'fin_wireB' => str_contains($wireB, 'B-FIN'),
               'unfin_wireA' => str_contains($wireA2, 'A-UNFIN'),
               'unfin_pool_refused' => $poolAfterUnfinA === null,
               'unfin_fresh_req' => $ReqA2 !== null && $ReqB2 !== null && $ReqA2 !== $ReqB2,
               'unfin_no_leak' => $leakedUnfin === false,
               'unfin_wireB' => str_contains($wireB2, '201') && str_contains($wireB2, 'B-UNFIN'),
               'unfin_observer_untouched' => $observedCodes === [],
            ];
            $TenantAUnfin->finish(null);
         }

         $req21Json = (string) json_encode($req21E2e);
         yield new Assertion(
            description: 'REQ-21 E2E: finished and unfinished Exchange snapshots on Request refuse pooling and never suppress or observe Tenant B on both encoders',
            fallback: "REQ-21 E2E mismatch: {$req21Json}",
         )
            ->expect($req21E2e)
            ->to->be([
               'Encoder_' => [
                  'fin_wireA' => true,
                  'fin_pool_refused' => true,
                  'fin_fresh_req' => true,
                  'fin_no_leak' => true,
                  'fin_wireB' => true,
                  'unfin_wireA' => true,
                  'unfin_pool_refused' => true,
                  'unfin_fresh_req' => true,
                  'unfin_no_leak' => true,
                  'unfin_wireB' => true,
                  'unfin_observer_untouched' => true,
               ],
               'Encoder_Testing' => [
                  'fin_wireA' => true,
                  'fin_pool_refused' => true,
                  'fin_fresh_req' => true,
                  'fin_no_leak' => true,
                  'fin_wireB' => true,
                  'unfin_wireA' => true,
                  'unfin_pool_refused' => true,
                  'unfin_fresh_req' => true,
                  'unfin_no_leak' => true,
                  'unfin_wireB' => true,
                  'unfin_observer_untouched' => true,
               ],
            ])
            ->assert();

         // =====================================================================
         // 3) REQ-22 E2E: Request/Header/Body WeakMaps across ALL park & recycle sites
         // =====================================================================
         $req22E2e = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Cache::flush();

            // 3a) All 8 WeakMap channels combined on Sync Exit (Site 3)
            $ClearPool();
            $mode = 'tenantA';
            $TokReq = $TokHdr = $TokBody = null;
            $ExHdr = new Exchange;
            $ExBody = new Exchange;
            $ReqA = $ReqB = null;
            $bleed = [];

            SAPI::$Handler = static function (Request $R, Response $Res) use (
               &$mode,
               &$TokReq,
               &$TokHdr,
               &$TokBody,
               $ExHdr,
               $ExBody,
               $Guard,
               &$ReqA,
               &$ReqB,
               &$bleed,
            ): Response {
               if ($mode === 'tenantA') {
                  $ReqA = $R;
                  $TokReq = Cancellation::open($R);
                  $TokHdr = Cancellation::open($R->Header);
                  $TokBody = Cancellation::open($R->Body);
                  Ownership::join($R, $Guard);
                  Ownership::join($R->Header, $Guard);
                  Ownership::join($R->Body, $Guard);
                  Exchange::track($R->Header, $ExHdr);
                  Exchange::track($R->Body, $ExBody);

                  return $Res->send('A22');
               }
               $ReqB = $R;
               $bleed = [
                  'cancelR' => Cancellation::fetch($R) === $TokReq,
                  'cancelH' => Cancellation::fetch($R->Header) === $TokHdr,
                  'cancelB' => Cancellation::fetch($R->Body) === $TokBody,
                  'ownR' => Ownership::fetch($R) !== null,
                  'ownH' => Ownership::fetch($R->Header) !== null,
                  'ownB' => Ownership::fetch($R->Body) !== null,
                  'exH' => Exchange::fetch($R->Header) === $ExHdr,
                  'exB' => Exchange::fetch($R->Body) === $ExBody,
               ];

               return $Res->send('B22');
            };

            $rawA = "GET /req22-all-a HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $CA = $Open(12101);
            $Decoder->decode($CA, $rawA, strlen($rawA));
            $len = null;
            $EncClass::encode($CA, $len);
            $poolAfterAll = $PoolProp->getValue();

            $mode = 'tenantB';
            $rawB = "GET /req22-all-b HTTP/1.1\r\nHost: b.test\r\n\r\n";
            $CB = $Open(12102);
            $Decoder->decode($CB, $rawB, strlen($rawB));
            $len = null;
            $EncClass::encode($CB, $len);

            // 3b) TP-1: ALL 12 (registry × target) combinations isolated on Site 3
            $singleVariants = [
               'exchange_request',
               'exchange_header',
               'exchange_body',
               'cancel_request',
               'cancel_header',
               'cancel_body',
               'ownership_join_request',
               'ownership_join_header',
               'ownership_join_body',
               'ownership_close_request',
               'ownership_close_header',
               'ownership_close_body',
            ];
            $singleRefused = [];
            foreach ($singleVariants as $variant) {
               $expectedFlag = match (true) {
                  str_contains($variant, 'exchange_') => 'exchange',
                  str_contains($variant, 'cancel_') => 'cancel',
                  default => 'ownership',
               };
               $singleRefused[$variant] = $IsolateTracked($expectedFlag, static function () use (
                  $variant,
                  $Guard,
                  $ClearPool,
                  $Open,
                  $Decoder,
                  $EncClass,
                  $PoolProp,
               ): bool {
                  $ClearPool();
                  SAPI::$Handler = static function (Request $R, Response $Res) use ($variant, $Guard): Response {
                     $Subject = match (true) {
                        str_contains($variant, '_header') => $R->Header,
                        str_contains($variant, '_body') => $R->Body,
                        default => $R,
                     };
                     if (str_contains($variant, 'exchange_')) {
                        $Ex = new Exchange;
                        $Ex->finish(200);
                        Exchange::track($Subject, $Ex);
                     }
                     else if (str_contains($variant, 'cancel_')) {
                        Cancellation::open($Subject);
                     }
                     else if (str_contains($variant, 'ownership_join_')) {
                        Ownership::join($Subject, $Guard);
                     }
                     else {
                        Ownership::close($Subject);
                     }

                     return $Res->send('V');
                  };
                  $rawV = "GET /req22-{$variant} HTTP/1.1\r\nHost: v.test\r\n\r\n";
                  $CV = $Open(12110);
                  $Decoder->decode($CV, $rawV, strlen($rawV));
                  $len = null;
                  $EncClass::encode($CV, $len);

                  return $PoolProp->getValue() === null;
               });
            }

            // 3c) TP-6 & TP-R2-1: Site 1 (Received refusal) clean control + isolated Exchange/Cancellation/Ownership
            Throwables::$reporters = [static function (): void {}];
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
            $site1Results = [];
            foreach (['clean', 'exchange', 'cancel', 'ownership'] as $s1Mode) {
               $expectedFlag = $s1Mode === 'clean' ? 'none' : $s1Mode;
               $site1Results[$s1Mode] = $IsolateTracked($expectedFlag, static function () use (
                  $s1Mode,
                  $Guard,
                  $ClearPool,
                  $Open,
                  $Decoder,
                  $EncClass,
                  $PoolProp,
               ): bool {
                  $ClearPool();
                  Emitter::$Instance = new Emitter;
                  Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use ($s1Mode, $Guard): void {
                     /** @var Request $R */
                     $R = $Emission->payload[0];
                     if ($s1Mode === 'exchange') {
                        $Ex = new Exchange;
                        $Ex->finish(200);
                        Exchange::track($R->Header, $Ex);
                     }
                     else if ($s1Mode === 'cancel') {
                        Cancellation::open($R->Header);
                     }
                     else if ($s1Mode === 'ownership') {
                        Ownership::join($R, $Guard);
                     }

                     throw new RuntimeException("site1-{$s1Mode}");
                  });
                  $rawS1 = "GET /req22-s1-{$s1Mode} HTTP/1.1\r\nHost: s1.test\r\n\r\n";
                  $CS1 = $Open(12120);
                  $Decoder->decode($CS1, $rawS1, strlen($rawS1));
                  $len = null;
                  $EncClass::encode($CS1, $len);

                  return $s1Mode === 'clean'
                     ? $PoolProp->getValue() !== null
                     : $PoolProp->getValue() === null;
               });
            }

            // 3d) TP-6 & TP-R2-1: Site 2 (route-cache replay) clean control + isolated Exchange/Cancellation/Ownership
            Emitter::$Instance = new Emitter;
            Cache::flush();
            $ClearPool();
            $hits = 0;
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$hits): Response {
               $hits++;
               $Res->cache = 60;

               return $Res->send('CACHED-S2');
            };
            $rawS2 = "GET /req22-s2-{$short} HTTP/1.1\r\nHost: s2.test\r\n\r\n";
            $CS2a = $Open(12121);
            $Decoder->decode($CS2a, $rawS2, strlen($rawS2));
            $len = null;
            $EncClass::encode($CS2a, $len);

            $site2Results = [];
            foreach (['clean', 'exchange', 'cancel', 'ownership'] as $s2Mode) {
               $expectedFlag = $s2Mode === 'clean' ? 'none' : $s2Mode;
               $site2Results[$s2Mode] = $IsolateTracked($expectedFlag, static function () use (
                  $s2Mode,
                  $Guard,
                  $ClearPool,
                  $Open,
                  $Decoder,
                  $EncClass,
                  $PoolProp,
                  $rawS2,
                  &$hits,
               ): bool {
                  $ClearPool();
                  $CS2 = $Open(12122);
                  $Decoder->decode($CS2, $rawS2, strlen($rawS2));
                  $LiveR = HTTP_Server_CLI::$Request;
                  if ($s2Mode === 'exchange') {
                     $Ex = new Exchange;
                     $Ex->finish(200);
                     Exchange::track($LiveR->Body, $Ex);
                  }
                  else if ($s2Mode === 'cancel') {
                     Cancellation::open($LiveR->Body);
                  }
                  else if ($s2Mode === 'ownership') {
                     Ownership::join($LiveR->Body, $Guard);
                  }
                  $len = null;
                  $wireS2 = $EncClass::encode($CS2, $len);

                  return $hits === 1
                     && str_contains($wireS2, 'CACHED-S2')
                     && ($s2Mode === 'clean' ? $PoolProp->getValue() !== null : $PoolProp->getValue() === null);
               });
            }

            $req22E2e[$short] = [
               'pool_refused_all' => $poolAfterAll === null,
               'fresh_subobjects' => $ReqA !== null && $ReqB !== null
                  && $ReqA !== $ReqB
                  && $ReqA->Header !== $ReqB->Header
                  && $ReqA->Body !== $ReqB->Body,
               'bleed' => $bleed,
               'single_refused' => $singleRefused,
               'site1' => $site1Results,
               'site2' => $site2Results,
            ];
            $ExHdr->finish(null);
            $ExBody->finish(null);
         }

         // 3e) TP-2, TP-R2-1, TP-R2-3 & SEC-R1-2: Decoder_ cold recycle sites
         //     (States::Rejected and h2c preface switch) across ALL 9 (registry × target)
         //     pairs + private Exchange::admit() with WeakMap detach assertions
         $badHead = "BADREQUEST\r\n\r\n";
         $h2Preface = HTTP2::PREFACE;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$modes = [];

         $decModes = [
            'clean',
            'ex_req', 'ex_hdr', 'ex_body',
            'can_req', 'can_hdr', 'can_body',
            'own_req', 'own_hdr', 'own_body',
            'admit_ex',
            'admit_can',
         ];
         $decRejResults = [];
         $decH2Results = [];
         $AttachDecMode = static function (Request $R, string $m) use ($Guard): void {
            if ($m === 'clean') {
               return;
            }
            if ($m === 'admit_ex') {
               Exchange::admit($R, new Exchange);
               $SnapEx = new Exchange;
               $SnapEx->finish(200);
               Exchange::track($R->Header, $SnapEx);

               return;
            }
            if ($m === 'admit_can') {
               Exchange::admit($R, new Exchange);
               Cancellation::open($R->Body);

               return;
            }
            $Sub = match (true) {
               str_contains($m, '_hdr') => $R->Header,
               str_contains($m, '_body') => $R->Body,
               default => $R,
            };
            if (str_contains($m, 'ex_')) {
               $Ex = new Exchange;
               $Ex->finish(200);
               Exchange::track($Sub, $Ex);
            }
            else if (str_contains($m, 'can_')) {
               Cancellation::open($Sub);
            }
            else {
               Ownership::join($Sub, $Guard);
            }
         };
         $MakeDecReq = static function (string $m) use ($AttachDecMode): Request {
            return new class ($m, $AttachDecMode) extends Request {
               // * Data
               private string $mode;
               private Closure $Attach;


               public function __construct (string $mode, Closure $Attach)
               {
                  parent::__construct();

                  $this->mode = $mode;
                  $this->Attach = $Attach;
               }

               public function decode (TCP_Packages $Package, string &$buffer, int $size): States
               {
                  $state = parent::decode($Package, $buffer, $size);
                  ($this->Attach)($this, $this->mode);

                  return $state;
               }
            };
         };
         foreach ($decModes as $m) {
            $expectedFlag = match (true) {
               $m === 'clean' => 'none',
               $m === 'admit_ex' => 'exchange',
               $m === 'admit_can' => 'cancel',
               str_contains($m, 'ex_') => 'exchange',
               str_contains($m, 'can_') => 'cancel',
               default => 'ownership',
            };
            // Rejected leg: subclass decode() attaches AFTER Request::reset(),
            // exercising Decoder_'s own States::Rejected recycle guard non-vacuously!
            $decRejResults[$m] = $IsolateTracked($expectedFlag, static function () use (
               $m,
               $ClearPool,
               $Open,
               $MakeDecReq,
               $Decoder,
               $badHead,
               $PoolProp,
            ): bool {
               $ClearPool();
               $CRej = $Open(12130);
               $RRej = $m === 'clean' ? new Request : $MakeDecReq($m);
               $CRej->decoded = $RRej;
               $stRej = $Decoder->decode($CRej, $badHead, strlen($badHead));
               $detached = match ($m) {
                  'admit_ex' => Exchange::fetch($RRej) === null && Exchange::fetch($RRej->Header) === null,
                  'admit_can' => Exchange::fetch($RRej) === null && Cancellation::fetch($RRej->Body) === null,
                  default => true,
               };

               return $stRej === States::Rejected
                  && $CRej->lingering > 0
                  && $CRej->decoded === null
                  && $detached
                  && ($m === 'clean' ? $PoolProp->getValue() !== null : $PoolProp->getValue() === null);
            });

            // h2c preface switch leg: subclass decode() attaches AFTER Request::reset(),
            // exercising Decoder_'s own h2c recycle guard non-vacuously!
            $decH2Results[$m] = $IsolateTracked($expectedFlag, static function () use (
               $m,
               $ClearPool,
               $Open,
               $MakeDecReq,
               $Decoder,
               $h2Preface,
               $PoolProp,
            ): bool {
               $ClearPool();
               $CH2 = $Open(12132);
               $RH2 = $m === 'clean' ? new Request : $MakeDecReq($m);
               $CH2->decoded = $RH2;
               $Decoder->decode($CH2, $h2Preface, strlen($h2Preface));
               $detached = match ($m) {
                  'admit_ex' => Exchange::fetch($RH2) === null && Exchange::fetch($RH2->Header) === null,
                  'admit_can' => Exchange::fetch($RH2) === null && Cancellation::fetch($RH2->Body) === null,
                  default => true,
               };

               return $CH2->decoded instanceof Decoder_HTTP2
                  && $detached
                  && ($m === 'clean' ? $PoolProp->getValue() !== null : $PoolProp->getValue() === null);
            });
         }

         $noBleed = [
            'cancelR' => false,
            'cancelH' => false,
            'cancelB' => false,
            'ownR' => false,
            'ownH' => false,
            'ownB' => false,
            'exH' => false,
            'exB' => false,
         ];
         $allSingleRefused = array_fill_keys($singleVariants, true);
         $allSiteChecks = ['clean' => true, 'exchange' => true, 'cancel' => true, 'ownership' => true];
         $allDecChecks = array_fill_keys($decModes, true);

         $req22Json = (string) json_encode([
            'encoders' => $req22E2e,
            'dec_rej' => $decRejResults,
            'dec_h2' => $decH2Results,
         ]);
         yield new Assertion(
            description: 'REQ-22 E2E (TP-1/TP-2/TP-6): all 12 Request/Header/Body WeakMap pairs & Sites 1/2/3 + Decoder_ Rejected/h2c recycles isolate cleanly',
            fallback: "REQ-22 E2E mismatch: {$req22Json}",
         )
            ->expect([
               'encoders' => $req22E2e,
               'dec_rej' => $decRejResults,
               'dec_h2' => $decH2Results,
            ])
            ->to->be([
               'encoders' => [
                  'Encoder_' => [
                     'pool_refused_all' => true,
                     'fresh_subobjects' => true,
                     'bleed' => $noBleed,
                     'single_refused' => $allSingleRefused,
                     'site1' => $allSiteChecks,
                     'site2' => $allSiteChecks,
                  ],
                  'Encoder_Testing' => [
                     'pool_refused_all' => true,
                     'fresh_subobjects' => true,
                     'bleed' => $noBleed,
                     'single_refused' => $allSingleRefused,
                     'site1' => $allSiteChecks,
                     'site2' => $allSiteChecks,
                  ],
               ],
               'dec_rej' => $allDecChecks,
               'dec_h2' => $allDecChecks,
            ])
            ->assert();

         // =====================================================================
         // 4) REQ-22 Unit: Cancellation::unlink() shared-token, CORR-R7-1, Fiber, R7-SEC-5
         // =====================================================================
         // 4a) Shared-token isolation
         $OwnerA = new stdClass;
         $OwnerB = new stdClass;
         $SharedTok = Cancellation::open($OwnerA);
         Cancellation::link($OwnerB, $SharedTok);
         $sharedUnlinked = Cancellation::unlink($OwnerA);
         $sharedState = [
            'unlinked' => $sharedUnlinked,
            'ownerA_null' => Cancellation::fetch($OwnerA) === null,
            'ownerB_kept' => Cancellation::fetch($OwnerB) === $SharedTok,
            'settled' => $SharedTok->settled,
            'cancelled' => $SharedTok->cancelled,
         ];
         $SharedTok->finish();

         // 4b) CORR-R7-1 & TP-4: monotonic $Owners WeakMap during re-entrant link()/drain()
         $OldOwnersMap = $OwnersProp->getValue();
         $monotonicSameMap = false;
         $monotonicLinked = false;
         try {
            $FreshMap = new WeakMap;
            $OwnersProp->setValue(null, $FreshMap);
            $DrainOwner = new stdClass;
            $PrevTok = Cancellation::open($DrainOwner);
            $SoleOther = new stdClass;
            Cancellation::open($SoleOther);
            $PrevTok->observe(static function () use ($SoleOther): void {
               Cancellation::unlink($SoleOther);
            });
            $NextTok = new Cancellation;
            Cancellation::link($DrainOwner, $NextTok);
            $monotonicSameMap = $OwnersProp->getValue() === $FreshMap;
            $monotonicLinked = Cancellation::fetch($DrainOwner) === $NextTok;
            $NextTok->finish();
         }
         finally {
            $OwnersProp->setValue(null, $OldOwnersMap);
         }

         // 4c) Fiber null tombstone preservation
         $FiberOwner = new Fiber(static function (): void {});
         $FiberTok = Cancellation::open($FiberOwner);
         $fiberFirstUnlink = Cancellation::unlink($FiberOwner);
         $fiberAfterFetch = Cancellation::fetch($FiberOwner);
         $OwnersMap = $OwnersProp->getValue();
         $fiberTombstoneKept = false;
         if ($OwnersMap instanceof WeakMap) {
            foreach ($OwnersMap as $Key => $Val) {
               if ($Key === $FiberOwner) {
                  $fiberTombstoneKept = $Val === null;
                  break;
               }
            }
         }
         $fiberSecondUnlink = Cancellation::unlink($FiberOwner);
         $FiberTok->finish();

         // 4d) R7-SEC-5: throwing & re-arming observer destructor inside reset() & assume()
         $r7Sec5 = [];
         foreach (['reset', 'assume'] as $method) {
            $DirtyReq = new Request;
            $AuthTokenProp->setValue($DirtyReq, 'secret-jwt');
            $AuthPasswordProp->setValue($DirtyReq, 'secret-pass');
            $DirtyReq->attributes['tenant'] = 'A';

            $relinks = 0;
            $dtorRuns = 0;
            $SoleTok = Cancellation::open($DirtyReq);
            $EvilObj = new class ($DirtyReq, $relinks, $dtorRuns) {
               // * Data
               private Request $Req;
               private int $relinks;
               private int $dtorRuns;


               public function __construct (Request $Req, int &$relinks, int &$dtorRuns)
               {
                  $this->Req = $Req;
                  $this->relinks = &$relinks;
                  $this->dtorRuns = &$dtorRuns;
               }

               public function __destruct ()
               {
                  $this->dtorRuns++;
                  if ($this->relinks === 0) {
                     $this->relinks++;
                     Cancellation::open($this->Req);
                  }

                  throw new RuntimeException('r7-sec-5-observer-dtor');
               }
            };
            $SoleTok->observe(static function () use ($EvilObj): void {
               $_ = $EvilObj;
            });
            unset($SoleTok, $EvilObj);

            $escaped = null;
            try {
               if ($method === 'reset') {
                  $DirtyReq->reset();
               }
               else {
                  $DirtyReq->assume($Tpl, $Conn);
               }
            }
            catch (Throwable $E) {
               $escaped = $E->getMessage();
            }

            $r7Sec5[$method] = [
               'escaped' => $escaped,
               'dtor_ran' => $dtorRuns === 1,
               'relinked' => $relinks === 1,
               'drained' => Cancellation::fetch($DirtyReq) === null,
               'token_cleared' => $AuthTokenProp->getValue($DirtyReq) === '',
               'password_cleared' => $AuthPasswordProp->getValue($DirtyReq) === '',
               'attrs_cleared' => $DirtyReq->attributes === [],
            ];
         }

         $req22UnitJson = (string) json_encode([
            'shared' => $sharedState,
            'monotonic' => [$monotonicSameMap, $monotonicLinked],
            'fiber' => [$fiberFirstUnlink, $fiberAfterFetch, $fiberTombstoneKept, $fiberSecondUnlink],
            'r7_sec_5' => $r7Sec5,
         ]);
         yield new Assertion(
            description: 'REQ-22 Unit: Cancellation::unlink() preserves shared tokens, monotonic $Owners (CORR-R7-1), Fiber tombstones, and drains throwing/re-arming destructors in reset()/assume() (R7-SEC-5)',
            fallback: "REQ-22 Unit mismatch: {$req22UnitJson}",
         )
            ->expect([
               'shared' => $sharedState,
               'monotonic_same_map' => $monotonicSameMap,
               'monotonic_linked' => $monotonicLinked,
               'fiber_first_unlink' => $fiberFirstUnlink,
               'fiber_after_fetch' => $fiberAfterFetch,
               'fiber_tombstone_kept' => $fiberTombstoneKept,
               'fiber_second_unlink' => $fiberSecondUnlink,
               'r7_sec_5' => $r7Sec5,
            ])
            ->to->be([
               'shared' => [
                  'unlinked' => true,
                  'ownerA_null' => true,
                  'ownerB_kept' => true,
                  'settled' => false,
                  'cancelled' => false,
               ],
               'monotonic_same_map' => true,
               'monotonic_linked' => true,
               'fiber_first_unlink' => true,
               'fiber_after_fetch' => null,
               'fiber_tombstone_kept' => true,
               'fiber_second_unlink' => false,
               'r7_sec_5' => [
                  'reset' => [
                     'escaped' => null,
                     'dtor_ran' => true,
                     'relinked' => true,
                     'drained' => true,
                     'token_cleared' => true,
                     'password_cleared' => true,
                     'attrs_cleared' => true,
                  ],
                  'assume' => [
                     'escaped' => null,
                     'dtor_ran' => true,
                     'relinked' => true,
                     'drained' => true,
                     'token_cleared' => true,
                     'password_cleared' => true,
                     'attrs_cleared' => true,
                  ],
               ],
            ])
            ->assert();

         // =====================================================================
         // 5) ENC-20 Unit: Throwables::drop() 1-hop, 10-hop cap, 72-hop overflow, reporter isolation
         // =====================================================================
         U1157ChainThrowable::$armed = true;
         $qBefore = count((array) $QuarantineProp->getValue());

         // 5a) 1-hop
         $notified1 = [];
         Throwables::$reporters = [
            static function (Throwable $E, array $ctx) use (&$notified1): void {
               $notified1[] = [$E->getMessage(), $ctx];
            },
         ];
         $Slot1 = new U1157ChainThrowable('drop-1hop-root', 1);
         $esc1 = null;
         try {
            Throwables::drop($Slot1, ['interface' => 'WPI', 'phase' => 'Scrub']);
         }
         catch (Throwable $E) {
            $esc1 = $E->getMessage();
         }

         // 5b) TP-5: exact 64-hop drain boundary (remaining=64 -> destroyed=65, notify=8, q_delta=0)
         $notified64 = [];
         Throwables::$reporters = [
            static function (Throwable $E) use (&$notified64): void {
               $notified64[] = $E->getMessage();
            },
         ];
         U1157ChainThrowable::$destroyed = 0;
         $Slot64 = new U1157ChainThrowable('drop-64hop-root', 64);
         $esc64 = null;
         try {
            Throwables::drop($Slot64, ['interface' => 'WPI', 'phase' => 'Scrub']);
         }
         catch (Throwable $E) {
            $esc64 = $E->getMessage();
         }
         $destroyed64 = U1157ChainThrowable::$destroyed;
         $qAfter64 = count((array) $QuarantineProp->getValue());

         // 5c) TP-5 & SEC-R1-5: 72-hop overflow (destroyed=65, notify=8 loop + 1 overflow = 9, q_delta=1)
         $notified72 = [];
         Throwables::$reporters = [
            static function (Throwable $E) use (&$notified72): void {
               $notified72[] = $E->getMessage();
            },
         ];
         U1157ChainThrowable::$destroyed = 0;
         $Slot72 = new U1157ChainThrowable('drop-72hop-root', 72);
         $esc72 = null;
         try {
            Throwables::drop($Slot72, ['interface' => 'WPI', 'phase' => 'Scrub']);
         }
         catch (Throwable $E) {
            $esc72 = $E->getMessage();
         }
         $destroyed72 = U1157ChainThrowable::$destroyed;
         $qAfter72 = count((array) $QuarantineProp->getValue());
         $overflowLastMsg = $notified72[8] ?? null;

         // 5c-silent) TP-R2-6: 72-hop overflow with empty context `[]` -> 0 notifications, 1 quarantine
         $notifiedSilent = [];
         Throwables::$reporters = [
            static function (Throwable $E) use (&$notifiedSilent): void {
               $notifiedSilent[] = $E->getMessage();
            },
         ];
         $Slot72Silent = new U1157ChainThrowable('drop-72hop-silent', 72);
         $escSilent = null;
         try {
            Throwables::drop($Slot72Silent, []);
         }
         catch (Throwable $E) {
            $escSilent = $E->getMessage();
         }
         $qAfterSilent = count((array) $QuarantineProp->getValue());

         // 5d) Throwing-dtor reporter isolation in notify() AND drop()
         $siblingCalls = [];
         Throwables::$reporters = [
            static function (): void {
               throw new U1157ChainThrowable('bad-reporter-2hop', 2);
            },
            static function (Throwable $E, array $ctx) use (&$siblingCalls): void {
               $siblingCalls[] = [$E->getMessage(), $ctx['phase'] ?? ''];
            },
         ];
         $escNotify = null;
         try {
            Throwables::notify(new RuntimeException('direct-notify'), ['phase' => 'Notify']);
         }
         catch (Throwable $E) {
            $escNotify = $E->getMessage();
         }
         $SlotIso = new U1157ChainThrowable('drop-iso-root', 1);
         $escDropIso = null;
         try {
            Throwables::drop($SlotIso, ['phase' => 'DropIso']);
         }
         catch (Throwable $E) {
            $escDropIso = $E->getMessage();
         }

         yield new Assertion(
            description: 'ENC-20 Unit (TP-5/SEC-R1-5): Throwables::drop() pins 64 vs 65 hop drain boundary, notifies overflow, quarantines >64 hops, and isolates throwing-dtor reporters',
         )
            ->expect([
               'slot1_null' => $Slot1 === null,
               'esc1' => $esc1,
               'notified1' => $notified1,
               'slot64_null' => $Slot64 === null,
               'esc64' => $esc64,
               'destroyed64' => $destroyed64,
               'notified64_count' => count($notified64),
               'q_delta_64' => $qAfter64 - $qBefore,
               'slot72_null' => $Slot72 === null,
               'esc72' => $esc72,
               'destroyed72' => $destroyed72,
               'notified72_count' => count($notified72),
               'overflow_last_msg' => $overflowLastMsg,
               'q_delta_72' => $qAfter72 - $qBefore,
               'silent_null' => $Slot72Silent === null,
               'silent_esc' => $escSilent,
               'silent_notify_count' => count($notifiedSilent),
               'q_delta_silent' => $qAfterSilent - $qAfter72,
               'esc_notify' => $escNotify,
               'esc_drop_iso' => $escDropIso,
               'sibling_calls' => $siblingCalls,
            ])
            ->to->be([
               'slot1_null' => true,
               'esc1' => null,
               'notified1' => [['chain-hop-0', ['interface' => 'WPI', 'phase' => 'Scrub']]],
               'slot64_null' => true,
               'esc64' => null,
               'destroyed64' => 65,
               'notified64_count' => 8,
               'q_delta_64' => 0,
               'slot72_null' => true,
               'esc72' => null,
               'destroyed72' => 65,
               'notified72_count' => 9,
               'overflow_last_msg' => 'chain-hop-7',
               'q_delta_72' => 1,
               'silent_null' => true,
               'silent_esc' => null,
               'silent_notify_count' => 0,
               'q_delta_silent' => 1,
               'esc_notify' => null,
               'esc_drop_iso' => null,
               'sibling_calls' => [
                  ['direct-notify', 'Notify'],
                  ['chain-hop-0', 'DropIso'],
               ],
            ])
            ->assert();

         // =====================================================================
         // 6) ENC-20 E2E: notify() + Catcher::respond() + outer catch boundaries
         //    across BOTH Encoder_ and Encoder_Testing
         // =====================================================================
         $failSession = false;
         $sessionThrowChain = false;
         SessionHandler::$instance = new class ($failSession, $sessionThrowChain) implements SessionHandling {
            // * Data
            private bool $fail;
            private bool $throwChain;


            public function __construct (bool &$fail, bool &$throwChain)
            {
               $this->fail = &$fail;
               $this->throwChain = &$throwChain;
            }

            public function read (string $sessionId): string|false
            {
               return false;
            }

            public function write (string $sessionId, string $sessionData): bool
            {
               if ($this->fail) {
                  if ($this->throwChain) {
                     throw new U1157ChainThrowable('session-write-chain', 2);
                  }

                  throw new RuntimeException('session-write-fail');
               }

               return true;
            }

            public function touch (string $sessionId): bool
            {
               return true;
            }

            public function destroy (string $sessionId): bool
            {
               return true;
            }

            public function purge (int $maxLifetime): bool
            {
               return true;
            }
         };

         $ArmCatcherTrap = static function (Request $R, int &$traps) use ($HeaderProp): void {
            $Original = $R->Header;
            $HeaderProp->setValue($R, new U1157Header);
            Catcher::$Environment = Environments::Production;
            U1157Header::$Trap = static function () use ($HeaderProp, $R, $Original, &$traps): void {
               $HeaderProp->setValue($R, $Original);
               $traps++;

               throw new U1157ChainThrowable('catcher-3hop-trap', 3);
            };
         };

         $enc20E2e = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            SAPI::$Middlewares = new Middlewares;
            Cache::flush();

            // 6a) Throwables::notify() 2-hop reporter across Received, routing, Session::save(), Handled
            Throwables::$reporters = [
               static function (): void {
                  throw new U1157ChainThrowable('notify-rep-2hop', 2);
               },
            ];

            // Received catch (notify + throwing-dtor outer $Throwable)
            $ClearPool();
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (): void {
               throw new U1157ChainThrowable('received-outer-2hop', 2);
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
            $CRecv = $Open(12201);
            $rawRecv = "GET /enc20-recv HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CRecv, $rawRecv, strlen($rawRecv));
            $len = null;
            $escRecv = null;
            $wireRecv = '';
            try {
               $wireRecv = $EncClass::encode($CRecv, $len);
            }
            catch (Throwable $E) {
               $escRecv = $E->getMessage();
            }

            // Routing catch (notify + throwing-dtor outer $Throwable)
            $ClearPool();
            Emitter::$Instance = new Emitter;
            SAPI::$Handler = static function (): never {
               throw new U1157ChainThrowable('route-outer-2hop', 2);
            };
            $CRoute = $Open(12202);
            $rawRoute = "GET /enc20-route HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CRoute, $rawRoute, strlen($rawRoute));
            $len = null;
            $escRoute = null;
            $wireRoute = '';
            try {
               $wireRoute = $EncClass::encode($CRoute, $len);
            }
            catch (Throwable $E) {
               $escRoute = $E->getMessage();
            }

            // Session::save() catch — reversible AND post-finished
            $ClearPool();
            $failSession = true;
            $sessionThrowChain = true;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $R->Session->set('k', 'v');

               return $Res->send('sess-rev');
            };
            $CSessRev = $Open(12203);
            $rawSess = "GET /enc20-sess-rev HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CSessRev, $rawSess, strlen($rawSess));
            $len = null;
            $escSessRev = null;
            $wireSessRev = '';
            try {
               $wireSessRev = $EncClass::encode($CSessRev, $len);
            }
            catch (Throwable $E) {
               $escSessRev = $E->getMessage();
            }

            $ClearPool();
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $R->Session->set('k', 'v');
               $Ex = new Exchange;
               Exchange::admit($R, $Ex);
               $Ex->finish(200);
               $Res->guard();
               Exchange::track($Res, $Ex);

               return $Res->send('sess-fin');
            };
            $CSessFin = $Open(12204);
            $rawSessFin = "GET /enc20-sess-fin HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CSessFin, $rawSessFin, strlen($rawSessFin));
            $len = null;
            $escSessFin = null;
            $wireSessFin = 'sentinel';
            try {
               $wireSessFin = $EncClass::encode($CSessFin, $len);
            }
            catch (Throwable $E) {
               $escSessFin = $E->getMessage();
            }
            $failSession = false;
            $sessionThrowChain = false;

            // Handled catch — reversible AND async
            $ClearPool();
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Handled, static function (): void {
               throw new U1157ChainThrowable('handled-rev-2hop', 2);
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('h-rev');
            $CHandRev = $Open(12205);
            $rawHRev = "GET /enc20-h-rev HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CHandRev, $rawHRev, strlen($rawHRev));
            $len = null;
            $escHandRev = null;
            $wireHandRev = '';
            try {
               $wireHandRev = $EncClass::encode($CHandRev, $len);
            }
            catch (Throwable $E) {
               $escHandRev = $E->getMessage();
            }

            $ClearPool();
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Handled, static function (Emission $Emission): void {
               /** @var Response $Res */
               $Res = $Emission->payload[1];
               $Res->deferred = true;

               throw new U1157ChainThrowable('handled-async-2hop', 2);
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('h-async');
            $CHandAsync = $Open(12206);
            $rawHAsync = "GET /enc20-h-async HTTP/1.1\r\nHost: e.test\r\n\r\n";
            $Decoder->decode($CHandAsync, $rawHAsync, strlen($rawHAsync));
            $len = null;
            $escHandAsync = null;
            $wireHandAsync = 'sentinel';
            try {
               $wireHandAsync = $EncClass::encode($CHandAsync, $len);
            }
            catch (Throwable $E) {
               $escHandAsync = $E->getMessage();
            }

            // 6b) Catcher::respond() itself throwing 3-hop throwing-dtor exception
            //     across ALL 3 Catcher catch boundaries (routing 500/503, Session 500, Handled 500/503)
            Throwables::$reporters = [static function (): void {}];
            $catcherResults = [];

            // Routing 500 & 503
            foreach ([500 => false, 503 => true] as $expectedCode => $isRefusal) {
               $ClearPool();
               Emitter::$Instance = new Emitter;
               $traps = 0;
               SAPI::$Handler = static function (Request $R) use ($ArmCatcherTrap, &$traps, $isRefusal): never {
                  $ArmCatcherTrap($R, $traps);
                  if ($isRefusal) {
                     throw new Refusal('budget-refusal');
                  }

                  throw new RuntimeException('route-catcher-boom');
               };
               $CC = $Open(12210);
               $rawC = "GET /enc20-catcher-route-{$expectedCode} HTTP/1.1\r\nHost: c.test\r\n\r\n";
               $Decoder->decode($CC, $rawC, strlen($rawC));
               $len = null;
               $esc = null;
               $wire = '';
               try {
                  $wire = $EncClass::encode($CC, $len);
               }
               catch (Throwable $E) {
                  $esc = $E->getMessage();
               }
               Catcher::$Environment = null;
               U1157Header::$Trap = null;
               [$status, $emptyBody] = $Answer($wire);
               $catcherResults["route_{$expectedCode}"] = [
                  'trapped' => $traps === 1,
                  'escaped' => $esc,
                  'status_ok' => str_contains($status, (string) $expectedCode),
                  'bare_empty_body' => $emptyBody,
               ];
            }

            // Session::save() 500
            $ClearPool();
            Emitter::$Instance = new Emitter;
            $traps = 0;
            $failSession = true;
            $sessionThrowChain = false;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ArmCatcherTrap, &$traps): Response {
               $R->Session->set('k', 'v');
               $ArmCatcherTrap($R, $traps);

               return $Res->send('sess-catcher');
            };
            $CCS = $Open(12212);
            $rawCS = "GET /enc20-catcher-sess HTTP/1.1\r\nHost: c.test\r\n\r\n";
            $Decoder->decode($CCS, $rawCS, strlen($rawCS));
            $len = null;
            $esc = null;
            $wire = '';
            try {
               $wire = $EncClass::encode($CCS, $len);
            }
            catch (Throwable $E) {
               $esc = $E->getMessage();
            }
            $failSession = false;
            Catcher::$Environment = null;
            U1157Header::$Trap = null;
            [$status, $emptyBody] = $Answer($wire);
            $catcherResults['session_500'] = [
               'trapped' => $traps === 1,
               'escaped' => $esc,
               'status_ok' => str_contains($status, '500'),
               'bare_empty_body' => $emptyBody,
            ];

            // Handled 500 & 503
            foreach ([500 => false, 503 => true] as $expectedCode => $isRefusal) {
               $ClearPool();
               Emitter::$Instance = new Emitter;
               $traps = 0;
               Emitter::$Instance->listen(RequestEvents::Handled, static function (Emission $Emission) use (
                  $ArmCatcherTrap,
                  &$traps,
                  $isRefusal,
               ): void {
                  /** @var Request $R */
                  $R = $Emission->payload[0];
                  $ArmCatcherTrap($R, $traps);
                  if ($isRefusal) {
                     throw new Refusal('handled-refusal');
                  }

                  throw new RuntimeException('handled-catcher-boom');
               });
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('h-catcher');
               $CCH = $Open(12214);
               $rawCH = "GET /enc20-catcher-handled-{$expectedCode} HTTP/1.1\r\nHost: c.test\r\n\r\n";
               $Decoder->decode($CCH, $rawCH, strlen($rawCH));
               $len = null;
               $esc = null;
               $wire = '';
               try {
                  $wire = $EncClass::encode($CCH, $len);
               }
               catch (Throwable $E) {
                  $esc = $E->getMessage();
               }
               Catcher::$Environment = null;
               U1157Header::$Trap = null;
               [$status, $emptyBody] = $Answer($wire);
               $catcherResults["handled_{$expectedCode}"] = [
                  'trapped' => $traps === 1,
                  'escaped' => $esc,
                  'status_ok' => str_contains($status, (string) $expectedCode),
                  'bare_empty_body' => $emptyBody,
               ];
            }

            $enc20E2e[$short] = [
               'recv' => [$escRecv, $wireRecv === ''],
               'route' => [$escRoute, str_contains($wireRoute, '500')],
               'sess_rev' => [$escSessRev, str_contains($wireSessRev, '500')],
               'sess_fin' => [$escSessFin, $wireSessFin === ''],
               'hand_rev' => [$escHandRev, str_contains($wireHandRev, '500')],
               'hand_async' => [$escHandAsync, $wireHandAsync === ''],
               'catcher' => $catcherResults,
            ];
         }

         $expectedCatcher = [
            'route_500' => ['trapped' => true, 'escaped' => null, 'status_ok' => true, 'bare_empty_body' => true],
            'route_503' => ['trapped' => true, 'escaped' => null, 'status_ok' => true, 'bare_empty_body' => true],
            'session_500' => ['trapped' => true, 'escaped' => null, 'status_ok' => true, 'bare_empty_body' => true],
            'handled_500' => ['trapped' => true, 'escaped' => null, 'status_ok' => true, 'bare_empty_body' => true],
            'handled_503' => ['trapped' => true, 'escaped' => null, 'status_ok' => true, 'bare_empty_body' => true],
         ];
         $expectedEnc20 = [
            'recv' => [null, true],
            'route' => [null, true],
            'sess_rev' => [null, true],
            'sess_fin' => [null, true],
            'hand_rev' => [null, true],
            'hand_async' => [null, true],
            'catcher' => $expectedCatcher,
         ];

         $enc20Json = (string) json_encode($enc20E2e);
         yield new Assertion(
            description: 'ENC-20 E2E: both Encoder_ and Encoder_Testing contain multi-hop throwing-dtor exceptions across notify(), Catcher::respond(), and all recovering catches',
            fallback: "ENC-20 E2E mismatch: {$enc20Json}",
         )
            ->expect($enc20E2e)
            ->to->be([
               'Encoder_' => $expectedEnc20,
               'Encoder_Testing' => $expectedEnc20,
            ])
            ->assert();

         // =====================================================================
         // 7) Round 1 Hardening Proofs: SEC-R1-1, SEC-R1-2, SEC-R1-3, SEC-R1-4, SEC-R1-6
         // =====================================================================
         $r1Proofs = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Throwables::$reporters = [static function (): void {}];
            Cache::flush();

            // 7a) SEC-R1-1: identity dtor calling Ownership::close($Request) during shed()
            //     at BOTH Site 3 (authenticated Template===null) AND Site 2 (route-cache replay)
            $ClearPool();
            $s1IdDtorRan = false;
            $ReqAuthA = null;
            $ReqAuthB = null;
            $modeAuth = 'A';
            SAPI::$Handler = static function (Request $R, Response $Res) use (
               &$modeAuth,
               &$s1IdDtorRan,
               &$ReqAuthA,
               &$ReqAuthB,
            ): Response {
               if ($modeAuth === 'A') {
                  $ReqAuthA = $R;
                  $R->identity = new class ($R, $s1IdDtorRan) {
                     // * Data
                     private Request $Req;
                     private bool $ran;


                     public function __construct (Request $Req, bool &$ran)
                     {
                        $this->Req = $Req;
                        $this->ran = &$ran;
                     }

                     public function __destruct ()
                     {
                        $this->ran = true;
                        Ownership::close($this->Req);
                     }
                  };

                  return $Res->send('AUTH-A');
               }
               $ReqAuthB = $R;

               return $Res->send('AUTH-B');
            };
            $rawAuthA = "GET /r1-sec1-auth HTTP/1.1\r\nHost: a.test\r\nAuthorization: Bearer sec-r1-1\r\n\r\n";
            $CAuthA = $Open(12301);
            $Decoder->decode($CAuthA, $rawAuthA, strlen($rawAuthA));
            $len = null;
            $EncClass::encode($CAuthA, $len);
            $sec1Site3Refused = $CAuthA->Template === null && $s1IdDtorRan && $PoolProp->getValue() === null;

            $modeAuth = 'B';
            $rawAuthB = "GET /r1-sec1-auth-b HTTP/1.1\r\nHost: b.test\r\n\r\n";
            $CAuthB = $Open(12302);
            $Decoder->decode($CAuthB, $rawAuthB, strlen($rawAuthB));
            $len = null;
            $EncClass::encode($CAuthB, $len);
            $sec1Site3CleanB = $ReqAuthA !== null
               && $ReqAuthB !== null
               && $ReqAuthA !== $ReqAuthB
               && Ownership::fetch($ReqAuthB) === null;

            // Site 2 (route-cache replay): identity dtor runs before detach() & pool
            Cache::flush();
            $ClearPool();
            $s2Hits = 0;
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$s2Hits): Response {
               $s2Hits++;
               $Res->cache = 60;

               return $Res->send('R1-SEC1-REPLAY');
            };
            $rawR1S2 = "GET /r1-sec1-s2-{$short} HTTP/1.1\r\nHost: s2.test\r\n\r\n";
            $CR1S2Prime = $Open(12303);
            $Decoder->decode($CR1S2Prime, $rawR1S2, strlen($rawR1S2));
            $len = null;
            $EncClass::encode($CR1S2Prime, $len);

            $ClearPool();
            $s2IdDtorRan = false;
            $CR1S2Hit = $Open(12304);
            $Decoder->decode($CR1S2Hit, $rawR1S2, strlen($rawR1S2));
            // Force Template === null on Site 2 replay so pre-fix $Scrub would have
            // deferred shed() until AFTER detach() & self::$Pool = $Request (SEC-R1-1)
            $CR1S2Hit->Template = null;
            $LiveS2 = HTTP_Server_CLI::$Request;
            $LiveS2->tokenHeaders = [
               'dtor' => new class ($LiveS2, $s2IdDtorRan) {
                  // * Data
                  private Request $Req;
                  private bool $ran;


                  public function __construct (Request $Req, bool &$ran)
                  {
                     $this->Req = $Req;
                     $this->ran = &$ran;
                  }

                  public function __destruct ()
                  {
                     $this->ran = true;
                     Ownership::close($this->Req);
                  }
               },
            ];
            $len = null;
            $wireR1S2 = $EncClass::encode($CR1S2Hit, $len);
            $sec1Site2Refused = $s2Hits === 1
               && $CR1S2Hit->Template === null
               && str_contains($wireR1S2, 'R1-SEC1-REPLAY')
               && $s2IdDtorRan
               && $PoolProp->getValue() === null;

            // SEC-R1-1 Cookies dynamic-property destructor on Template === null
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            $cookieDtorRan = false;
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$cookieDtorRan): Response {
               $_ = $R->cookies;
               $Jar = $R->Header->Cookies;
               @$Jar->bomb = new class ($R, $cookieDtorRan) {
                  // * Data
                  private Request $Req;
                  private bool $ran;


                  public function __construct (Request $Req, bool &$ran)
                  {
                     $this->Req = $Req;
                     $this->ran = &$ran;
                  }

                  public function __destruct ()
                  {
                     $this->ran = true;
                     Ownership::close($this->Req);
                  }
               };

               return $Res->send('COOKIE-BOMB');
            };
            $CCookie = $Open(12304);
            $rawCookie = "GET /r1-sec1-cookie HTTP/1.1\r\nHost: c.test\r\nCookie: sid=abc\r\n\r\n";
            $Decoder->decode($CCookie, $rawCookie, strlen($rawCookie));
            $len = null;
            $EncClass::encode($CCookie, $len);
            $sec1CookieRefused = $CCookie->Template === null
               && $HeaderObjectsProp->getValue() === true
               && $cookieDtorRan
               && $PoolProp->getValue() === null;

            // 7b) SEC-R1-2 & TP-R2-4: private Request::$Exchange on sync exit + Site 1 observer re-entering Exchange::admit()
            $ClearPool();
            $AdmitEx = new Exchange;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($AdmitEx): Response {
               Exchange::admit($R, $AdmitEx);

               return $Res->send('ADMIT-SYNC');
            };
            $CAdmit = $Open(12305);
            $rawAdmit = "GET /r1-sec2-admit HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $Decoder->decode($CAdmit, $rawAdmit, strlen($rawAdmit));
            $len = null;
            $EncClass::encode($CAdmit, $len);
            $sec2SyncRefused = $PoolProp->getValue() === null && $AdmitEx->finished === true;

            $ClearPool();
            Emitter::$Instance = new Emitter;
            $reenteredAdmit = false;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use (&$reenteredAdmit): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $Cur = Exchange::fetch($R);
               $Cur?->observe(static function () use ($R, &$reenteredAdmit): void {
                  $reenteredAdmit = true;
                  Exchange::admit($R, new Exchange);
               });

               throw new RuntimeException('sec2-site1-reenter');
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
            $CS1Re = $Open(12306);
            $rawS1Re = "GET /r1-sec2-s1 HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $Decoder->decode($CS1Re, $rawS1Re, strlen($rawS1Re));
            $LiveS1Req = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($CS1Re, $len);
            $sec2Site1Refused = $reenteredAdmit
               && $PoolProp->getValue() === null
               && Exchange::fetch($LiveS1Req) === null;

            // 7c) SEC-R1-4, TP-R2-2 & SEC-R2-3: ALL 10 SEC-R1-4 guards + SEC-R2-3 pinned/shed-dtor
            //     early exits & pinned Site 2/3 + keep-alive Decoder_ post-assume Ownership guard
            Emitter::$Instance = new Emitter;
            $MakeOwnBomb = static function (Request $R): object {
               return new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     Ownership::close($this->Req);
                  }
               };
            };
            $sec4Results = [];
            $sec4Kinds = [
               'deferred',
               'finished',
               'pinned',
               'session_finished',
               'handled_async',
               'site1_pinned',
               'site1_deferral_pinned',
               'site2_pinned',
               'site2_deferral_pinned',
               'site2_deferral_pinned_shed_dtor',
               'site3_deferral_pinned',
               'site3_deferral_pinned_shed_dtor',
               'deferred_pinned',
               'finished_pinned',
               'session_finished_pinned',
               'handled_async_pinned',
               'deferred_shed_dtor',
               'finished_shed_dtor',
               'session_finished_shed_dtor',
               'handled_async_shed_dtor',
               'site2_pinned_shed_dtor',
               'site3_pinned_shed_dtor',
               'session_finished_rearm_head',
               'finished_rearm_head',
               'deferred_rearm_head',
               'handled_async_rearm_head',
               'site2_pinned_rearm_head',
               'site2_deferral_pinned_rearm_head',
               'site3_pinned_rearm_head',
               'site3_deferral_pinned_rearm_head',
               'deferred_drain_auth_creds',
               'deferred_drain_claims',
               'deferred_drain_header_bodies',
               'deferred_drain_header_adopt_cookies',
               'session_finished_mid_pin',
               'finished_mid_pin',
               'deferred_mid_pin',
               'handled_async_mid_pin',
               'site3_pinned_attr_dtor_ka',
               'site3_pinned_attr_dtor_ka_l1',
               'site3_pinned_attr_dtor_ka_miss',
            ];
            $MakeRearmHead = static function (Request $R): object {
               return new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     $this->Req->identity = new stdClass;
                  }
               };
            };
            $MakeMidPin = static function (Request $R): object {
               return new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     $this->Req->pin();
                  }
               };
            };
            foreach ($sec4Kinds as $exitKind) {
               $ClearPool();
               $HeaderObjectsProp->setValue(null, false);
               Emitter::$Instance = new Emitter;
               Cache::flush();
               $failSession = false;
               $sessionThrowChain = false;

               // Site 1 legs (Received refusal -> rejects connection; verify decoded cleared & pool refused)
               if ($exitKind === 'site1_pinned' || $exitKind === 'site1_deferral_pinned') {
                  Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use (
                     $exitKind,
                     $DeferralsProp,
                  ): void {
                     /** @var Request $R */
                     $R = $Emission->payload[0];
                     $R->pin();
                     Ownership::close($R);
                     if ($exitKind === 'site1_deferral_pinned') {
                        $DeferralsProp->setValue(null, ((int) $DeferralsProp->getValue()) + 1);
                     }

                     throw new RuntimeException("sec4-{$exitKind}");
                  });
                  SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
                  $CS1P = $Open(12310);
                  $rawS1P = "GET /r1-sec4-{$exitKind} HTTP/1.1\r\nHost: ka.test\r\n\r\n";
                  $Decoder->decode($CS1P, $rawS1P, strlen($rawS1P));
                  $len = null;
                  $EncClass::encode($CS1P, $len);
                  $sec4Results[$exitKind] = $CS1P->decoded === null && $PoolProp->getValue() === null;
                  continue;
               }

               // Site 2 legs (TP-R3-1 / TP-R3-5: route-cache replay with pinned Ownership,
               // deferral bumped DURING encode() via $_fields dtor in scrub(), pinned shed dtor, & headDirty)
               if (
                  $exitKind === 'site2_pinned'
                  || $exitKind === 'site2_deferral_pinned'
                  || $exitKind === 'site2_deferral_pinned_shed_dtor'
                  || $exitKind === 'site2_deferral_pinned_rearm_head'
                  || $exitKind === 'site2_pinned_shed_dtor'
                  || $exitKind === 'site2_pinned_rearm_head'
               ) {
                  $s2Hits4 = 0;
                  SAPI::$Handler = static function (Request $R, Response $Res) use (&$s2Hits4): Response {
                     $s2Hits4++;
                     $Res->cache = 60;

                     return $Res->send('KA-S2');
                  };
                  $rawKaS2 = "GET /r1-sec4-{$exitKind}-{$short} HTTP/1.1\r\nHost: ka.test\r\n\r\n";
                  $CS2Prime = $Open(12311);
                  $Decoder->decode($CS2Prime, $rawKaS2, strlen($rawKaS2));
                  $len = null;
                  $EncClass::encode($CS2Prime, $len);

                  $ClearPool();
                  $HeaderObjectsProp->setValue(null, false);
                  $CKaS2 = $Open(12312);
                  $Decoder->decode($CKaS2, $rawKaS2, strlen($rawKaS2));
                  $ReqA4 = HTTP_Server_CLI::$Request;
                  $ReqA4->pin();
                  $checkTainted = false;
                  if ($exitKind === 'site2_pinned_shed_dtor') {
                     $CKaS2->Template = null;
                     $ReqA4->tokenHeaders = ['bomb' => $MakeOwnBomb($ReqA4)];
                  }
                  else if ($exitKind === 'site2_pinned_rearm_head') {
                     $CKaS2->Template = null;
                     $ReqA4->tokenHeaders = ['rearm' => $MakeRearmHead($ReqA4)];
                  }
                  else if (
                     $exitKind === 'site2_deferral_pinned'
                     || $exitKind === 'site2_deferral_pinned_shed_dtor'
                     || $exitKind === 'site2_deferral_pinned_rearm_head'
                  ) {
                     $checkTainted = true;
                     // ! TP-R3-1: bump Response::$deferrals DURING encode() via
                     //   $_fields destructor cleared by $Request->scrub() right before Site 2!
                     $ReqFieldsProp->setValue($ReqA4, [
                        'bump' => new class ($DeferralsProp) {
                           // * Data
                           private ReflectionProperty $Prop;


                           public function __construct (ReflectionProperty $Prop)
                           {
                              $this->Prop = $Prop;
                           }

                           public function __destruct ()
                           {
                              $this->Prop->setValue(null, ((int) $this->Prop->getValue()) + 1);
                           }
                        },
                     ]);
                     if ($exitKind === 'site2_deferral_pinned_shed_dtor') {
                        $CKaS2->Template = null;
                        $ReqA4->tokenHeaders = ['bomb' => $MakeOwnBomb($ReqA4)];
                     }
                     else if ($exitKind === 'site2_deferral_pinned_rearm_head') {
                        $CKaS2->Template = null;
                        $ReqA4->tokenHeaders = ['rearm' => $MakeRearmHead($ReqA4)];
                     }
                     else {
                        Ownership::close($ReqA4);
                     }
                  }
                  else {
                     Ownership::close($ReqA4);
                  }
                  $len = null;
                  $wireA4 = $EncClass::encode($CKaS2, $len);
                  $decodedCleared = $CKaS2->decoded === null;
                  $TaintedMap = $TaintedProp->getValue();
                  $taintedOk = $checkTainted === false
                     || ($TaintedMap instanceof WeakMap && isSet($TaintedMap[$ReqA4]));

                  // Keep-alive Request B on same connection must receive fresh Request without Ownership tombstone
                  $ReqB4 = null;
                  $ownB4 = true;
                  SAPI::$Handler = static function (Request $R, Response $Res) use (&$ReqB4, &$ownB4): Response {
                     $ReqB4 = $R;
                     $ownB4 = Ownership::fetch($R) !== null;

                     return $Res->send('KA-S2-B');
                  };
                  $rawKaS2B = "GET /r1-sec4-{$exitKind}-b HTTP/1.1\r\nHost: ka.test\r\n\r\n";
                  $Decoder->decode($CKaS2, $rawKaS2B, strlen($rawKaS2B));
                  $len = null;
                  $wireB4 = $EncClass::encode($CKaS2, $len);
                  $sec4Results[$exitKind] = $s2Hits4 === 1
                     && str_contains($wireA4, 'KA-S2')
                     && $decodedCleared
                     && $taintedOk
                     && $ReqB4 !== null
                     && $ReqA4 !== $ReqB4
                     && $ownB4 === false
                     && str_contains($wireB4, 'KA-S2-B');
                  continue;
               }

               // Keep-alive A -> B legs on same connection
               $turn = 'A';
               $ReqA4 = null;
               $ReqB4 = null;
               $ownB4 = true;
               if (
                  $exitKind === 'handled_async'
                  || $exitKind === 'handled_async_pinned'
                  || $exitKind === 'handled_async_shed_dtor'
                  || $exitKind === 'handled_async_rearm_head'
                  || $exitKind === 'handled_async_mid_pin'
               ) {
                  Emitter::$Instance->listen(RequestEvents::Handled, static function (Emission $Emission) use (
                     $exitKind,
                     &$turn,
                     $MakeOwnBomb,
                     $MakeRearmHead,
                     $MakeMidPin,
                  ): void {
                     if ($turn !== 'A') {
                        return;
                     }
                     /** @var Request $R */
                     $R = $Emission->payload[0];
                     /** @var Response $Res */
                     $Res = $Emission->payload[1];
                     $Res->deferred = true;
                     if ($exitKind === 'handled_async_pinned') {
                        $R->pin();
                        Ownership::close($R);
                     }
                     else if ($exitKind === 'handled_async_shed_dtor') {
                        $R->identity = $MakeOwnBomb($R);
                     }
                     else if ($exitKind === 'handled_async_rearm_head') {
                        $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                     }
                     else if ($exitKind === 'handled_async_mid_pin') {
                        $R->identity = $MakeMidPin($R);
                     }
                     else {
                        Ownership::close($R);
                     }

                     throw new RuntimeException("sec4-{$exitKind}");
                  });
               }

               SAPI::$Handler = static function (Request $R, Response $Res) use (
                  $exitKind,
                  &$turn,
                  &$ReqA4,
                  &$ReqB4,
                  &$ownB4,
                  &$failSession,
                  $DeferralsProp,
                  $AuthCredentialsProp,
                  $MakeOwnBomb,
                  $MakeRearmHead,
                  $MakeMidPin,
               ): Response {
                  if ($turn === 'A') {
                     $ReqA4 = $R;
                     if ($exitKind === 'deferred') {
                        Ownership::close($R);
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_pinned') {
                        $R->pin();
                        Ownership::close($R);
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_shed_dtor') {
                        $R->identity = $MakeOwnBomb($R);
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_rearm_head') {
                        $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_mid_pin') {
                        $R->identity = $MakeMidPin($R);
                        $Res->deferred = true;
                     }
                     else if (
                        $exitKind === 'finished'
                        || $exitKind === 'finished_pinned'
                        || $exitKind === 'finished_shed_dtor'
                        || $exitKind === 'finished_rearm_head'
                        || $exitKind === 'finished_mid_pin'
                     ) {
                        if ($exitKind === 'finished_pinned') {
                           $R->pin();
                           Ownership::close($R);
                        }
                        else if ($exitKind === 'finished_shed_dtor') {
                           $R->identity = $MakeOwnBomb($R);
                        }
                        else if ($exitKind === 'finished_rearm_head') {
                           $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                        }
                        else if ($exitKind === 'finished_mid_pin') {
                           $R->identity = $MakeMidPin($R);
                        }
                        else {
                           Ownership::close($R);
                        }
                        $Ex = new Exchange;
                        Exchange::admit($R, $Ex);
                        $Ex->finish(200);
                        $Res->guard();
                        Exchange::track($Res, $Ex);
                     }
                     else if (
                        $exitKind === 'session_finished'
                        || $exitKind === 'session_finished_pinned'
                        || $exitKind === 'session_finished_shed_dtor'
                        || $exitKind === 'session_finished_rearm_head'
                        || $exitKind === 'session_finished_mid_pin'
                     ) {
                        $failSession = true;
                        $R->Session->set('k', 'v');
                        if ($exitKind === 'session_finished_pinned') {
                           $R->pin();
                           Ownership::close($R);
                        }
                        else if ($exitKind === 'session_finished_shed_dtor') {
                           $R->identity = $MakeOwnBomb($R);
                        }
                        else if ($exitKind === 'session_finished_rearm_head') {
                           $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                        }
                        else if ($exitKind === 'session_finished_mid_pin') {
                           $R->identity = $MakeMidPin($R);
                        }
                        else {
                           Ownership::close($R);
                        }
                        $Ex = new Exchange;
                        Exchange::admit($R, $Ex);
                        $Ex->finish(200);
                        $Res->guard();
                        Exchange::track($Res, $Ex);
                     }
                     else if ($exitKind === 'pinned') {
                        $R->pin();
                        Ownership::close($R);
                     }
                     else if ($exitKind === 'site3_deferral_pinned') {
                        $R->pin();
                        Ownership::close($R);
                        $DeferralsProp->setValue(null, ((int) $DeferralsProp->getValue()) + 1);
                     }
                     else if ($exitKind === 'site3_deferral_pinned_shed_dtor') {
                        $R->pin();
                        $R->identity = $MakeOwnBomb($R);
                        $DeferralsProp->setValue(null, ((int) $DeferralsProp->getValue()) + 1);
                     }
                     else if ($exitKind === 'site3_pinned_shed_dtor') {
                        $R->pin();
                        $R->identity = $MakeOwnBomb($R);
                     }
                     else if ($exitKind === 'site3_pinned_rearm_head') {
                        $R->pin();
                        $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                     }
                     else if ($exitKind === 'site3_deferral_pinned_rearm_head') {
                        $R->pin();
                        $R->tokenHeaders = ['rearm' => $MakeRearmHead($R)];
                        $DeferralsProp->setValue(null, ((int) $DeferralsProp->getValue()) + 1);
                     }
                     else if ($exitKind === 'deferred_drain_auth_creds') {
                        $Creds4 = new Basic('u4', 'p4');
                        @$Creds4->rearm = $MakeOwnBomb($R);
                        $AuthCredentialsProp->setValue($R, $Creds4);
                        unset($Creds4);
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_drain_claims') {
                        $R->claims = ['rearm' => $MakeRearmHead($R)];
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_drain_header_bodies') {
                        $HBod4 = new Bodies;
                        @$HBod4->rearm = $MakeRearmHead($R);
                        $R->Header->Bodies = $HBod4;
                        unset($HBod4);
                        $Res->deferred = true;
                     }
                     else if ($exitKind === 'deferred_drain_header_adopt_cookies') {
                        $_ = $R->cookies;
                        $R->Header->adopt(['x-rearm' => [$MakeRearmHead($R)]]);
                        $Res->deferred = true;
                     }
                     else if (
                        $exitKind === 'site3_pinned_attr_dtor_ka'
                        || $exitKind === 'site3_pinned_attr_dtor_ka_l1'
                        || $exitKind === 'site3_pinned_attr_dtor_ka_miss'
                     ) {
                        $R->pin();
                        $R->attributes['own_bomb'] = $MakeOwnBomb($R);
                     }

                     return $Res->send('KA-A');
                  }
                  $ReqB4 = $R;
                  $ownB4 = Ownership::fetch($R) !== null;

                  return $Res->send('KA-B');
               };
               $isKaDtor = $exitKind === 'site3_pinned_attr_dtor_ka'
                  || $exitKind === 'site3_pinned_attr_dtor_ka_l1'
                  || $exitKind === 'site3_pinned_attr_dtor_ka_miss';
               $isMidPin = str_contains($exitKind, '_mid_pin');
               $CKa = $Open(12310);
               $rawKaA = (
                  $exitKind === 'site3_pinned_shed_dtor'
                  || $exitKind === 'site3_deferral_pinned_shed_dtor'
                  || $exitKind === 'site3_pinned_rearm_head'
                  || $exitKind === 'site3_deferral_pinned_rearm_head'
               )
                  ? "GET /r1-sec4-{$exitKind}-a HTTP/1.1\r\nHost: ka.test\r\nAuthorization: Bearer pin-shed\r\n\r\n"
                  : "GET /r1-sec4-{$exitKind}-a HTTP/1.1\r\nHost: ka.test\r\n\r\n";
               if ($exitKind === 'site3_pinned_attr_dtor_ka_l1') {
                  // Prime shared L1 cache for $rawKaA on another connection first (TP-R3-4)
                  $CPrimeL1 = $Open(12313);
                  $turn = 'P';
                  $Decoder->decode($CPrimeL1, $rawKaA, strlen($rawKaA));
                  $len = null;
                  $EncClass::encode($CPrimeL1, $len);
                  $Decoder->decode($CPrimeL1, $rawKaA, strlen($rawKaA));
                  $len = null;
                  $EncClass::encode($CPrimeL1, $len);
                  $ClearPool();
                  $turn = 'A';
               }
               $Decoder->decode($CKa, $rawKaA, strlen($rawKaA));
               $len = null;
               $EncClass::encode($CKa, $len);
               $failSession = false;
               $decodedCleared = $isKaDtor ? true : $CKa->decoded === null;
               $midPinOk = $isMidPin === false
                  || ($ReqA4 !== null && $ReqA4->pinned === false && $ReqA4->Header->raw === '');

               if ($exitKind === 'site3_pinned_attr_dtor_ka_l1') {
                  // Clear L0 so Request B MUST take the unified L1 cache-hit assume() path (Decoder_.php:595)
                  $CKa->known = '';
                  $CKa->Template = null;
               }
               $turn = 'B';
               $rawKaB = ($exitKind === 'site3_pinned_attr_dtor_ka' || $exitKind === 'site3_pinned_attr_dtor_ka_l1')
                  ? $rawKaA
                  : "GET /r1-sec4-{$exitKind}-b HTTP/1.1\r\nHost: ka.test\r\n\r\n";
               $Decoder->decode($CKa, $rawKaB, strlen($rawKaB));
               $len = null;
               $wireKaB = $EncClass::encode($CKa, $len);
               $sec4Results[$exitKind] = $decodedCleared
                  && $midPinOk
                  && $ReqA4 !== null
                  && $ReqB4 !== null
                  && $ReqA4 !== $ReqB4
                  && $ownB4 === false
                  && str_contains($wireKaB, 'KA-B');
            }

            // 7d) SEC-R1-6: throwing-dtor Exchange observer inside Site 1 Received catch
            $ClearPool();
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $Ex = Exchange::fetch($R);
               $Ex?->observe(static function (): void {
                  throw new U1157ChainThrowable('r1-sec6-s1-obs-2hop', 2);
               });

               throw new RuntimeException('r1-sec6-s1-trigger');
            });
            $CS1Obs = $Open(12315);
            $rawS1Obs = "GET /r1-sec6-s1 HTTP/1.1\r\nHost: s6.test\r\n\r\n";
            $Decoder->decode($CS1Obs, $rawS1Obs, strlen($rawS1Obs));
            $len = null;
            $sec6S1Esc = null;
            try {
               $EncClass::encode($CS1Obs, $len);
            }
            catch (Throwable $E) {
               $sec6S1Esc = $E->getMessage();
            }

            $r1Proofs[$short] = [
               'sec1_site3_refused' => $sec1Site3Refused,
               'sec1_site3_clean_b' => $sec1Site3CleanB,
               'sec1_site2_refused' => $sec1Site2Refused,
               'sec1_cookie_refused' => $sec1CookieRefused,
               'sec2_sync_refused' => $sec2SyncRefused,
               'sec2_site1_refused' => $sec2Site1Refused,
               'sec4' => $sec4Results,
               'sec6_site1_escaped' => $sec6S1Esc,
            ];
         }

         // 7e) SEC-R1-2 direct Request::assume(): displaced observer runs BEFORE Tenant B fields are copied
         $URIProp = new ReflectionProperty(Request::class, 'URI');
         $ReqOrder = new Request;
         $URIProp->setValue($ReqOrder, '/tenant-a');
         $ReqOrder->Header->adopt(['x-tenant' => 'A']);
         $ObsEx = new Exchange;
         $seenDuringAssume = [];
         $ObsEx->observe(static function () use ($ReqOrder, &$seenDuringAssume): void {
            $seenDuringAssume = [
               'URI' => $ReqOrder->URI,
               'header' => $ReqOrder->Header->get('X-Tenant'),
               'peer' => $ReqOrder->peer,
            ];
         });
         Exchange::admit($ReqOrder, $ObsEx);
         $TplB = new Request;
         $URIProp->setValue($TplB, '/tenant-b');
         $TplB->Header->adopt(['x-tenant' => 'B']);
         $ConnB = $Open(12320);
         $ReqOrder->assume($TplB, $ConnB);
         $sec2AssumeOrderOk = $seenDuringAssume['URI'] === '/tenant-a'
            && $seenDuringAssume['header'] === 'A'
            && $seenDuringAssume['peer'] !== $ConnB->ip
            && $ReqOrder->URI === '/tenant-b'
            && $ReqOrder->Header->get('X-Tenant') === 'B'
            && $ReqOrder->peer === $ConnB->ip;

         // 7f) SEC-R1-3: cross-owner (Body -> Request), cross-registry (Cancellation -> Exchange
         //     with Exchange::$tracked starting false!), and 9-hop re-arming quarantine
         // Cross-owner in Exchange::untrack()
         $CrossExReq = new Request;
         $CrossEx1 = new Exchange;
         $CrossEx1->observe(static function () use ($CrossExReq): void {
            $Ex2 = new Exchange;
            $Ex2->finish(200);
            Exchange::track($CrossExReq, $Ex2);
         });
         Exchange::track($CrossExReq->Body, $CrossEx1);
         unset($CrossEx1);
         Exchange::untrack($CrossExReq, $CrossExReq->Header, $CrossExReq->Body);
         $crossOwnerExOk = Exchange::fetch($CrossExReq) === null
            && Exchange::fetch($CrossExReq->Body) === null;

         // Cross-owner in Cancellation::unlink()
         $CrossCanReq = new Request;
         $CrossCanTok = Cancellation::open($CrossCanReq->Body);
         $CrossCanRelink = new class ($CrossCanReq) {
            // * Data
            private Request $Req;


            public function __construct (Request $Req)
            {
               $this->Req = $Req;
            }

            public function __destruct ()
            {
               Cancellation::open($this->Req);
            }
         };
         $CrossCanTok->observe(static function () use ($CrossCanRelink): void {
            $_ = $CrossCanRelink;
         });
         unset($CrossCanTok, $CrossCanRelink);
         Cancellation::unlink($CrossCanReq, $CrossCanReq->Header, $CrossCanReq->Body);
         $crossOwnerCanOk = Cancellation::fetch($CrossCanReq) === null
            && Cancellation::fetch($CrossCanReq->Body) === null;

         // Cross-registry (Cancellation -> Exchange with Exchange::$tracked initially false!)
         // inside Request::reset(), Request::assume(), Encoder_::encode(), and Decoder_::decode() (TP-R2-3)
         $crossRegOk = [];
         foreach (['reset', 'assume', 'encode', 'decoder'] as $crMode) {
            $SnapBackup = $SnapshotsProp->getValue();
            $exTrackBackup = (bool) $ExchangeTrackedProp->getValue();
            try {
               $SnapshotsProp->setValue(null, null);
               $ExchangeTrackedProp->setValue(null, false);

               if ($crMode === 'encode') {
                  $ClearPool();
                  Emitter::$Instance = new Emitter;
                  SAPI::$Handler = static function (Request $R, Response $Res): Response {
                     $Tok = Cancellation::open($R->Body);
                     $Armer = new class ($R) {
                        // * Data
                        private Request $Req;


                        public function __construct (Request $Req)
                        {
                           $this->Req = $Req;
                        }

                        public function __destruct ()
                        {
                           $Ex = new Exchange;
                           $Ex->finish(200);
                           Exchange::track($this->Req, $Ex);
                        }
                     };
                     $Tok->observe(static function () use ($Armer): void {
                        $_ = $Armer;
                     });
                     unset($Tok, $Armer);

                     return $Res->send('CR-ENC');
                  };
                  $CCr = $Open(12325);
                  $rawCr = "GET /r1-sec3-cr HTTP/1.1\r\nHost: cr.test\r\n\r\n";
                  $Decoder->decode($CCr, $rawCr, strlen($rawCr));
                  $LiveCr = HTTP_Server_CLI::$Request;
                  $len = null;
                  Encoder_::encode($CCr, $len);
                  $crossRegOk[$crMode] = $PoolProp->getValue() === null
                     && Exchange::fetch($LiveCr) === null
                     && Cancellation::fetch($LiveCr->Body) === null;
               }
               else if ($crMode === 'decoder') {
                  $ClearPool();
                  $CDecCr = $Open(12326);
                  $RDecCr = new class extends Request {
                     public function decode (TCP_Packages $Package, string &$buffer, int $size): States
                     {
                        $state = parent::decode($Package, $buffer, $size);
                        $Tok = Cancellation::open($this->Body);
                        $Armer = new class ($this) {
                           // * Data
                           private Request $Req;


                           public function __construct (Request $Req)
                           {
                              $this->Req = $Req;
                           }

                           public function __destruct ()
                           {
                              $Ex = new Exchange;
                              $Ex->finish(200);
                              Exchange::track($this->Req, $Ex);
                           }
                        };
                        $Tok->observe(static function () use ($Armer): void {
                           $_ = $Armer;
                        });
                        unset($Tok, $Armer);

                        return $state;
                     }
                  };
                  $CDecCr->decoded = $RDecCr;
                  $stCr = $Decoder->decode($CDecCr, $badHead, strlen($badHead));
                  $crossRegOk[$crMode] = $stCr === States::Rejected
                     && $PoolProp->getValue() === null
                     && Exchange::fetch($RDecCr) === null
                     && Cancellation::fetch($RDecCr->Body) === null;
               }
               else {
                  $CrReq = new Request;
                  $Tok = Cancellation::open($CrReq->Body);
                  $Armer = new class ($CrReq) {
                     // * Data
                     private Request $Req;


                     public function __construct (Request $Req)
                     {
                        $this->Req = $Req;
                     }

                     public function __destruct ()
                     {
                        $Ex = new Exchange;
                        $Ex->finish(200);
                        Exchange::track($this->Req, $Ex);
                     }
                  };
                  $Tok->observe(static function () use ($Armer): void {
                     $_ = $Armer;
                  });
                  unset($Tok, $Armer);

                  if ($crMode === 'reset') {
                     $CrReq->reset();
                  }
                  else {
                     $CrReq->assume($TplB, $ConnB);
                  }
                  $crossRegOk[$crMode] = Exchange::fetch($CrReq) === null
                     && Cancellation::fetch($CrReq->Body) === null;
               }
            }
            finally {
               $SnapshotsProp->setValue(null, $SnapBackup);
               $ExchangeTrackedProp->setValue(null, $exTrackBackup);
            }
         }

         // TP-R2-3: Cancellation-dtor calling Exchange::admit() during reset() & assume()
         $canAdmitOk = [];
         foreach (['reset', 'assume'] as $caMode) {
            $CaReq = new Request;
            $CaTok = Cancellation::open($CaReq->Body);
            $CaArmer = new class ($CaReq) {
               // * Data
               private Request $Req;


               public function __construct (Request $Req)
               {
                  $this->Req = $Req;
               }

               public function __destruct ()
               {
                  $Admitted = new Exchange;
                  $Admitted->observe(function (): void {
                     $this->Req->attributes['from_can_admit'] = 'leak';
                  });
                  Exchange::admit($this->Req, $Admitted);
               }
            };
            $CaTok->observe(static function () use ($CaArmer): void {
               $_ = $CaArmer;
            });
            unset($CaTok, $CaArmer);
            if ($caMode === 'reset') {
               $CaReq->reset();
            }
            else {
               $CaReq->assume($TplB, $ConnB);
            }
            $canAdmitOk[$caMode] = Exchange::fetch($CaReq) === null
               && Cancellation::fetch($CaReq->Body) === null
               && $CaReq->attributes === [];
         }

         // 9-hop re-arming bombs in Exchange::untrack() AND Cancellation::unlink() -> quarantined cleanly
         $qBeforeBomb = count((array) $QuarantineProp->getValue());
         $BombExOwner = new stdClass;
         $exBombHops = 0;
         $ArmExBomb = static function () use (&$ArmExBomb, $BombExOwner, &$exBombHops, &$rearmArmed): void {
            $Ex = new Exchange;
            $Ex->observe(static function () use (&$ArmExBomb, &$exBombHops, &$rearmArmed): void {
               if ($rearmArmed && $exBombHops < 12) {
                  $exBombHops++;
                  $ArmExBomb();
               }
            });
            Exchange::track($BombExOwner, $Ex);
         };
         $ArmExBomb();
         Exchange::untrack($BombExOwner);
         $qAfterExBomb = count((array) $QuarantineProp->getValue());
         $exBombOk = $exBombHops === 8
            && Exchange::fetch($BombExOwner) === null
            && ($qAfterExBomb - $qBeforeBomb) === 1;

         $BombCanOwner = new stdClass;
         $canBombHops = 0;
         $ArmCanBomb = static function () use (&$ArmCanBomb, $BombCanOwner, &$canBombHops, &$rearmArmed): void {
            $Tok = Cancellation::open($BombCanOwner);
            $Trigger = new class ($ArmCanBomb, $canBombHops, $rearmArmed) {
               // * Data
               private Closure $Arm;
               private int $hops;
               private bool $armed;


               public function __construct (Closure &$Arm, int &$hops, bool &$armed)
               {
                  $this->Arm = &$Arm;
                  $this->hops = &$hops;
                  $this->armed = &$armed;
               }

               public function __destruct ()
               {
                  if ($this->armed && $this->hops < 12) {
                     $this->hops++;
                     ($this->Arm)();
                  }
               }
            };
            $Tok->observe(static function () use ($Trigger): void {
               $_ = $Trigger;
            });
         };
         $ArmCanBomb();
         Cancellation::unlink($BombCanOwner);
         $qAfterCanBomb = count((array) $QuarantineProp->getValue());
         $canBombOk = $canBombHops === 8
            && Cancellation::fetch($BombCanOwner) === null
            && ($qAfterCanBomb - $qAfterExBomb) === 1;

         // TP-R2-6: $Second + Fiber 9-hop overflow quarantine preserves Fiber null tombstone
         $BombFiberFirst = new stdClass;
         $BombFiberSecond = new Fiber(static function (): void {});
         $fiberBombHops = 0;
         $ArmFiberBomb = static function () use (&$ArmFiberBomb, $BombFiberSecond, &$fiberBombHops, &$rearmArmed): void {
            $Tok = Cancellation::open($BombFiberSecond);
            $Trigger = new class ($ArmFiberBomb, $fiberBombHops, $rearmArmed) {
               // * Data
               private Closure $Arm;
               private int $hops;
               private bool $armed;


               public function __construct (Closure &$Arm, int &$hops, bool &$armed)
               {
                  $this->Arm = &$Arm;
                  $this->hops = &$hops;
                  $this->armed = &$armed;
               }

               public function __destruct ()
               {
                  if ($this->armed && $this->hops < 12) {
                     $this->hops++;
                     ($this->Arm)();
                  }
               }
            };
            $Tok->observe(static function () use ($Trigger): void {
               $_ = $Trigger;
            });
         };
         $ArmFiberBomb();
         Cancellation::unlink($BombFiberFirst, $BombFiberSecond);
         $qAfterFiberBomb = count((array) $QuarantineProp->getValue());
         $fiberBombTombstone = false;
         $OwnersAfterFiber = $OwnersProp->getValue();
         if ($OwnersAfterFiber instanceof WeakMap) {
            foreach ($OwnersAfterFiber as $Key => $Val) {
               if ($Key === $BombFiberSecond) {
                  $fiberBombTombstone = $Val === null;
                  break;
               }
            }
         }
         $fiberSecondBombOk = $fiberBombHops === 8
            && Cancellation::fetch($BombFiberSecond) === null
            && $fiberBombTombstone
            && ($qAfterFiberBomb - $qAfterCanBomb) === 1;

         // 7g) SEC-R1-6 & TP-R2-6 direct registry containment: Exchange::finish/observe,
         //     Cancellation::settle/observe/guard/evict/relay, Ownership::close/join
         $sec6Direct = [];
         $Esc6 = static function (Closure $Fn): null|string {
            try {
               $Fn();

               return null;
            }
            catch (Throwable $E) {
               return $E->getMessage();
            }
         };
         $sec6Direct['exchange_finish'] = $Esc6(static function (): void {
            $Ex = new Exchange;
            $Ex->observe(static function (): void {
               throw new U1157ChainThrowable('r1-sec6-ex-fin', 2);
            });
            $Ex->finish(200);
         });
         $sec6Direct['exchange_observe_late'] = $Esc6(static function (): void {
            $Ex = new Exchange;
            $Ex->finish(200);
            $Ex->observe(static function (): void {
               throw new U1157ChainThrowable('r1-sec6-ex-late', 2);
            });
         });
         $sec6Direct['cancel_settle'] = $Esc6(static function (): void {
            $Tok = new Cancellation;
            $Tok->observe(static function (): void {
               throw new U1157ChainThrowable('r1-sec6-can-settle', 2);
            });
            $Tok->cancel();
         });
         $sec6Direct['cancel_observe_late'] = $Esc6(static function (): void {
            $Tok = new Cancellation;
            $Tok->finish();
            $Tok->observe(static function (): void {
               throw new U1157ChainThrowable('r1-sec6-can-late', 2);
            });
         });
         $GuardFiber = new Fiber(static function (): void {});
         $GuardRef = WeakReference::create($GuardFiber);
         $sec6Direct['cancel_guard_active'] = $Esc6(static function () use ($GuardRef): void {
            $Tok = new Cancellation;
            $Tok->guard(new stdClass, $GuardRef, static function (): void {
               throw new U1157ChainThrowable('r2-guard-active', 2);
            });
            $Tok->cancel();
         });
         $sec6Direct['cancel_guard_late'] = $Esc6(static function () use ($GuardRef): void {
            $Tok = new Cancellation;
            $Tok->finish();
            $Tok->guard(new stdClass, $GuardRef, static function (): void {
               throw new U1157ChainThrowable('r2-guard-late', 2);
            });
         });
         $sec6Direct['cancel_evict_active'] = $Esc6(static function () use ($GuardFiber): void {
            $Tok = new Cancellation;
            $Tok->evict($GuardFiber, static function (): void {
               throw new U1157ChainThrowable('r2-evict-active', 2);
            });
            $Tok->cancel();
         });
         $sec6Direct['cancel_evict_late'] = $Esc6(static function () use ($GuardFiber): void {
            $Tok = new Cancellation;
            $Tok->finish();
            $Tok->evict($GuardFiber, static function (): void {
               throw new U1157ChainThrowable('r2-evict-late', 2);
            });
         });
         $ThrowGuard = new class implements Disconnecting {
            public function disconnect (): void
            {
               throw new U1157ChainThrowable('r1-sec6-own', 2);
            }
         };
         $sec6Direct['cancel_relay_active'] = $Esc6(static function () use ($ThrowGuard): void {
            $SecondGuard = new class implements Disconnecting {
               public function disconnect (): void
               {
                  throw new U1157ChainThrowable('r3-extra-relay', 2);
               }
            };
            $Tok = new Cancellation;
            $Tok->relay($ThrowGuard);
            $Tok->relay($SecondGuard);
            $Tok->cancel();
         });
         $sec6Direct['cancel_relay_late'] = $Esc6(static function () use ($ThrowGuard): void {
            $Tok = new Cancellation;
            $Tok->cancel();
            $Tok->relay($ThrowGuard);
         });
         $sec6Direct['ownership_close'] = $Esc6(static function () use ($ThrowGuard): void {
            $Scope = new stdClass;
            Ownership::join($Scope, $ThrowGuard);
            Ownership::close($Scope);
         });
         $sec6Direct['ownership_join_closed'] = $Esc6(static function () use ($ThrowGuard): void {
            $Scope = new stdClass;
            Ownership::close($Scope);
            Ownership::join($Scope, $ThrowGuard);
         });

         $r1Json = (string) json_encode([
            'encoders' => $r1Proofs,
            'sec2_assume_order' => $sec2AssumeOrderOk,
            'cross_owner_ex' => $crossOwnerExOk,
            'cross_owner_can' => $crossOwnerCanOk,
            'cross_reg' => $crossRegOk,
            'can_admit' => $canAdmitOk,
            'ex_bomb' => $exBombOk,
            'can_bomb' => $canBombOk,
            'fiber_second_bomb' => $fiberSecondBombOk,
            'sec6_direct' => $sec6Direct,
         ]);
         $expectedSec4 = array_fill_keys([
            'deferred',
            'finished',
            'pinned',
            'session_finished',
            'handled_async',
            'site1_pinned',
            'site1_deferral_pinned',
            'site2_pinned',
            'site2_deferral_pinned',
            'site2_deferral_pinned_shed_dtor',
            'site3_deferral_pinned',
            'site3_deferral_pinned_shed_dtor',
            'deferred_pinned',
            'finished_pinned',
            'session_finished_pinned',
            'handled_async_pinned',
            'deferred_shed_dtor',
            'finished_shed_dtor',
            'session_finished_shed_dtor',
            'handled_async_shed_dtor',
            'site2_pinned_shed_dtor',
            'site3_pinned_shed_dtor',
            'session_finished_rearm_head',
            'finished_rearm_head',
            'deferred_rearm_head',
            'handled_async_rearm_head',
            'site2_pinned_rearm_head',
            'site2_deferral_pinned_rearm_head',
            'site3_pinned_rearm_head',
            'site3_deferral_pinned_rearm_head',
            'deferred_drain_auth_creds',
            'deferred_drain_claims',
            'deferred_drain_header_bodies',
            'deferred_drain_header_adopt_cookies',
            'session_finished_mid_pin',
            'finished_mid_pin',
            'deferred_mid_pin',
            'handled_async_mid_pin',
            'site3_pinned_attr_dtor_ka',
            'site3_pinned_attr_dtor_ka_l1',
            'site3_pinned_attr_dtor_ka_miss',
         ], true);
         $expectedR1Enc = [
            'sec1_site3_refused' => true,
            'sec1_site3_clean_b' => true,
            'sec1_site2_refused' => true,
            'sec1_cookie_refused' => true,
            'sec2_sync_refused' => true,
            'sec2_site1_refused' => true,
            'sec4' => $expectedSec4,
            'sec6_site1_escaped' => null,
         ];
         yield new Assertion(
            description: 'Round 1 hardening & TP-R2-2/3/6: pre-park shed(), private Exchange guard, assume() order, cross-owner/cross-registry/9-hop quarantine, all 22 keep-alive decoded guards, and registry catch containment',
            fallback: "Round 1 hardening mismatch: {$r1Json}",
         )
            ->expect([
               'encoders' => $r1Proofs,
               'sec2_assume_order' => $sec2AssumeOrderOk,
               'cross_owner_ex' => $crossOwnerExOk,
               'cross_owner_can' => $crossOwnerCanOk,
               'cross_reg' => $crossRegOk,
               'can_admit' => $canAdmitOk,
               'ex_bomb' => $exBombOk,
               'can_bomb' => $canBombOk,
               'fiber_second_bomb' => $fiberSecondBombOk,
               'sec6_direct' => $sec6Direct,
            ])
            ->to->be([
               'encoders' => [
                  'Encoder_' => $expectedR1Enc,
                  'Encoder_Testing' => $expectedR1Enc,
               ],
               'sec2_assume_order' => true,
               'cross_owner_ex' => true,
               'cross_owner_can' => true,
               'cross_reg' => ['reset' => true, 'assume' => true, 'encode' => true, 'decoder' => true],
               'can_admit' => ['reset' => true, 'assume' => true],
               'ex_bomb' => true,
               'can_bomb' => true,
               'fiber_second_bomb' => true,
               'sec6_direct' => [
                  'exchange_finish' => null,
                  'exchange_observe_late' => null,
                  'cancel_settle' => null,
                  'cancel_observe_late' => null,
                  'cancel_guard_active' => null,
                  'cancel_guard_late' => null,
                  'cancel_evict_active' => null,
                  'cancel_evict_late' => null,
                  'cancel_relay_active' => null,
                  'cancel_relay_late' => null,
                  'ownership_close' => null,
                  'ownership_join_closed' => null,
               ],
            ])
            ->assert();

         // =====================================================================
         // 8) Round 2 Hardening Proofs: SEC-R2-1/CORR-R2-2, SEC-R2-2/CORR-R2-1,
         //    SEC-R2-4/CORR-R2-4, and TP-R2-4 extra Scrub/ScrubAll slots
         // =====================================================================
         $r2EncProofs = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Throwables::$reporters = [static function (): void {}];
            Cache::flush();

            // Helper: prime Site 2 cache once per encoder
            $s2R2Hits = 0;
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$s2R2Hits): Response {
               $s2R2Hits++;
               $Res->cache = 60;

               return $Res->send('R2-CACHED');
            };
            $rawR2S2 = "GET /r2-s2-{$short} HTTP/1.1\r\nHost: r2.test\r\n\r\n";
            $CR2Prime = $Open(12401);
            $Decoder->decode($CR2Prime, $rawR2S2, strlen($rawR2S2));
            $len = null;
            $EncClass::encode($CR2Prime, $len);

            // 8a) SEC-R2-1 / CORR-R2-2 on Sites 2 & 3 (Template === null):
            //     tokenHeaders -> identity re-arm, identity -> Cookies re-arm, Header::adopt() bomb,
            //     and TP-R2-4: Site 2 Cookies bomb, AuthCredentials, claims, Header->Bodies
            $secR2S1 = [];
            foreach (['site3', 'site2'] as $site) {
               $vectors = $site === 'site2'
                  ? ['token_to_id', 'tok_to_cookies', 'header_adopt', 'cookies_bomb']
                  : ['token_to_id', 'id_to_cookies', 'header_adopt', 'cookies_bomb', 'auth_creds', 'claims_slot', 'header_bodies'];
               foreach ($vectors as $vec) {
                  $ClearPool();
                  $HeaderObjectsProp->setValue(null, false);
                  $bombRan = false;
                  $ArmVector = static function (Request $R) use ($vec, &$bombRan, $AuthCredentialsProp): void {
                     if ($vec === 'token_to_id') {
                        $R->tokenHeaders = [
                           'rearm' => new class ($R, $bombRan) {
                              // * Data
                              private Request $Req;
                              private bool $ran;


                              public function __construct (Request $Req, bool &$ran)
                              {
                                 $this->Req = $Req;
                                 $this->ran = &$ran;
                              }

                              public function __destruct ()
                              {
                                 $this->ran = true;
                                 $this->Req->identity = new stdClass;
                              }
                           },
                        ];
                     }
                     else if ($vec === 'id_to_cookies' || $vec === 'tok_to_cookies') {
                        $BombToCookies = new class ($R, $bombRan) {
                           // * Data
                           private Request $Req;
                           private bool $ran;


                           public function __construct (Request $Req, bool &$ran)
                           {
                              $this->Req = $Req;
                              $this->ran = &$ran;
                           }

                           public function __destruct ()
                           {
                              $this->ran = true;
                              $_ = $this->Req->cookies;
                              $Jar = $this->Req->Header->Cookies;
                              @$Jar->late = new class ($this->Req) {
                                 // * Data
                                 private Request $Req;


                                 public function __construct (Request $Req)
                                 {
                                    $this->Req = $Req;
                                 }

                                 public function __destruct ()
                                 {
                                    Ownership::close($this->Req);
                                 }
                              };
                           }
                        };
                        if ($vec === 'id_to_cookies') {
                           $R->identity = $BombToCookies;
                        }
                        else {
                           $R->tokenHeaders = ['to_cookies' => $BombToCookies];
                        }
                     }
                     else if ($vec === 'header_adopt') {
                        $Trap = new class ($R, $bombRan) {
                           // * Data
                           private Request $Req;
                           private bool $ran;


                           public function __construct (Request $Req, bool &$ran)
                           {
                              $this->Req = $Req;
                              $this->ran = &$ran;
                           }

                           public function __destruct ()
                           {
                              $this->ran = true;
                              Ownership::close($this->Req);
                           }
                        };
                        $R->Header->adopt(['host' => 'r2.test', 'x-trap' => [$Trap]]);
                        unset($Trap);
                     }
                     else if ($vec === 'cookies_bomb') {
                        $_ = $R->cookies;
                        $Jar = $R->Header->Cookies;
                        @$Jar->bomb = new class ($R, $bombRan) {
                           // * Data
                           private Request $Req;
                           private bool $ran;


                           public function __construct (Request $Req, bool &$ran)
                           {
                              $this->Req = $Req;
                              $this->ran = &$ran;
                           }

                           public function __destruct ()
                           {
                              $this->ran = true;
                              Ownership::close($this->Req);
                           }
                        };
                     }
                     else if ($vec === 'auth_creds') {
                        $Creds = new Basic('u', 'p');
                        @$Creds->bomb = new class ($R, $bombRan) {
                           // * Data
                           private Request $Req;
                           private bool $ran;


                           public function __construct (Request $Req, bool &$ran)
                           {
                              $this->Req = $Req;
                              $this->ran = &$ran;
                           }

                           public function __destruct ()
                           {
                              $this->ran = true;
                              Ownership::close($this->Req);
                           }
                        };
                        // ! TP-R3-2: populate the real private Request::$AuthCredentials slot
                        $AuthCredentialsProp->setValue($R, $Creds);
                        unset($Creds);
                     }
                     else if ($vec === 'claims_slot') {
                        $R->claims = [
                           'bomb' => new class ($R, $bombRan) {
                              // * Data
                              private Request $Req;
                              private bool $ran;


                              public function __construct (Request $Req, bool &$ran)
                              {
                                 $this->Req = $Req;
                                 $this->ran = &$ran;
                              }

                              public function __destruct ()
                              {
                                 $this->ran = true;
                                 Ownership::close($this->Req);
                              }
                           },
                        ];
                     }
                     else if ($vec === 'header_bodies') {
                        $HBodies = new Bodies;
                        @$HBodies->bomb = new class ($R, $bombRan) {
                           // * Data
                           private Request $Req;
                           private bool $ran;


                           public function __construct (Request $Req, bool &$ran)
                           {
                              $this->Req = $Req;
                              $this->ran = &$ran;
                           }

                           public function __destruct ()
                           {
                              $this->ran = true;
                              Ownership::close($this->Req);
                           }
                        };
                        $R->Header->Bodies = $HBodies;
                     }
                  };

                  if ($site === 'site2') {
                     $CS2Vec = $Open(12402);
                     $Decoder->decode($CS2Vec, $rawR2S2, strlen($rawR2S2));
                     $CS2Vec->Template = null;
                     $ArmVector(HTTP_Server_CLI::$Request);
                     $len = null;
                     $wireVec = $EncClass::encode($CS2Vec, $len);
                     $secR2S1["{$site}_{$vec}"] = $s2R2Hits === 1
                        && str_contains($wireVec, 'R2-CACHED')
                        && $bombRan
                        && $PoolProp->getValue() === null;
                  }
                  else {
                     $attrsEmptyBefore = false;
                     SAPI::$Handler = static function (Request $R, Response $Res) use ($ArmVector, $vec, $AuthCredentialsProp, &$attrsEmptyBefore): Response {
                        $ArmVector($R);
                        $attrsEmptyBefore = $vec === 'auth_creds'
                           ? ($R->attributes === [] && $AuthCredentialsProp->getValue($R) !== null)
                           : true;

                        return $Res->send('R2-S3');
                     };
                     $CS3Vec = $Open(12403);
                     $rawS3Vec = "GET /r2-s3-{$vec} HTTP/1.1\r\nHost: r2.test\r\nAuthorization: Bearer r2\r\nCookie: a=1\r\n\r\n";
                     $Decoder->decode($CS3Vec, $rawS3Vec, strlen($rawS3Vec));
                     $len = null;
                     $wireS3Vec = $EncClass::encode($CS3Vec, $len);
                     $secR2S1["{$site}_{$vec}"] = $CS3Vec->Template === null
                        && str_contains($wireS3Vec, 'R2-S3')
                        && $attrsEmptyBefore
                        && $bombRan
                        && $PoolProp->getValue() === null;
                  }
               }
            }

            // 8b) SEC-R2-2 & TP-R2-4 on $ScrubAll (Template !== null):
            //     1. tokenHeaders -> attributes re-arm inside shed() refuses pool
            //     2. attributes-before-shed() order: attributes dtor arms identity,
            //        shed() clears identity -> identity dtor re-arms attributes -> refuses pool
            $rawTplR2 = "GET /r2-tpl-{$short} HTTP/1.1\r\nHost: r2.test\r\n\r\n";
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('TPL-PRIME');
            $CTplP1 = $Open(12410);
            $Decoder->decode($CTplP1, $rawTplR2, strlen($rawTplR2));
            $len = null;
            $EncClass::encode($CTplP1, $len);
            $Decoder->decode($CTplP1, $rawTplR2, strlen($rawTplR2));
            $len = null;
            $EncClass::encode($CTplP1, $len);

            $ClearPool();
            $tplTokRearmed = false;
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$tplTokRearmed): Response {
               $R->tokenHeaders = [
                  'rearm' => new class ($R, $tplTokRearmed) {
                     // * Data
                     private Request $Req;
                     private bool $ran;


                     public function __construct (Request $Req, bool &$ran)
                     {
                        $this->Req = $Req;
                        $this->ran = &$ran;
                     }

                     public function __destruct ()
                     {
                        $this->ran = true;
                        $this->Req->attributes['leaked'] = 'after-shed';
                     }
                  },
               ];

               return $Res->send('TPL-TOK');
            };
            $CTplHit1 = $Open(12411);
            $Decoder->decode($CTplHit1, $rawTplR2, strlen($rawTplR2));
            $len = null;
            $EncClass::encode($CTplHit1, $len);
            $scrubAllTokRefused = $CTplHit1->Template !== null && $tplTokRearmed && $PoolProp->getValue() === null;

            $ClearPool();
            $orderEvents = [];
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$orderEvents): Response {
               $R->attributes['first'] = new class ($R, $orderEvents) {
                  // * Data
                  private Request $Req;
                  private array $events;


                  /** @param array<int,string> $events */
                  public function __construct (Request $Req, array &$events)
                  {
                     $this->Req = $Req;
                     $this->events = &$events;
                  }

                  public function __destruct ()
                  {
                     $this->events[] = 'attr';
                     $this->Req->identity = new class ($this->Req, $this->events) {
                        // * Data
                        private Request $Req;
                        private array $events;


                        /** @param array<int,string> $events */
                        public function __construct (Request $Req, array &$events)
                        {
                           $this->Req = $Req;
                           $this->events = &$events;
                        }

                        public function __destruct ()
                        {
                           $this->events[] = 'id';
                           $this->Req->attributes['rearmed'] = true;
                        }
                     };
                  }
               };

               return $Res->send('TPL-ORDER');
            };
            $CTplHit2 = $Open(12412);
            $Decoder->decode($CTplHit2, $rawTplR2, strlen($rawTplR2));
            $len = null;
            $EncClass::encode($CTplHit2, $len);
            $scrubAllOrderOk = $CTplHit2->Template !== null
               && $orderEvents === ['attr', 'id']
               && $PoolProp->getValue() === null;

            // 8c) SEC-R2-4 / CORR-R2-4 / TP-R3-3 / TP-R4-2: 8-round Exchange <-> Cancellation
            //     ping-pong in Encoders::detach() starting from BOTH Exchange AND Cancellation
            $ppEncOk = true;
            foreach ([true, false] as $startWithEx) {
               $ClearPool();
               $qBeforePP = count((array) $QuarantineProp->getValue());
               $ppSteps = 0;
               $ppPostLoopObs = false;
               $LivePP = null;
               /** @var null|Closure(Request, bool): void $ArmPP */
               $ArmPP = null;
               $ArmPP = static function (Request $R, bool $isEx) use (&$ArmPP, &$ppSteps, &$ppPostLoopObs, &$rearmArmed): void {
                  if ($isEx) {
                     $Ex = new Exchange;
                     $Ex->observe(static function () use ($R, &$ArmPP, &$ppSteps, &$ppPostLoopObs, &$rearmArmed): void {
                        if ($rearmArmed && $ppSteps < 24 && $ArmPP !== null) {
                           $ppSteps++;
                           if ($ppSteps > 16) {
                              $ppPostLoopObs = true;
                              Exchange::admit($R, new Exchange);
                           }
                           $ArmPP($R, false);
                        }
                     });
                     Exchange::track($R, $Ex);
                  }
                  else {
                     $Tok = Cancellation::open($R);
                     $Obj = new class ($R, $ArmPP, $ppSteps, $ppPostLoopObs, $rearmArmed) {
                        // * Data
                        private Request $Req;
                        private null|Closure $Arm;
                        private int $steps;
                        private bool $postLoop;
                        private bool $armed;


                        public function __construct (Request $Req, null|Closure &$Arm, int &$steps, bool &$postLoop, bool &$armed)
                        {
                           $this->Req = $Req;
                           $this->Arm = &$Arm;
                           $this->steps = &$steps;
                           $this->postLoop = &$postLoop;
                           $this->armed = &$armed;
                        }

                        public function __destruct ()
                        {
                           if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                              $this->steps++;
                              if ($this->steps > 16) {
                                 $this->postLoop = true;
                                 Exchange::admit($this->Req, new Exchange);
                              }
                              ($this->Arm)($this->Req, true);
                           }
                        }
                     };
                     $Tok->observe(static function () use ($Obj): void {
                        $_ = $Obj;
                     });
                  }
               };
               SAPI::$Handler = static function (Request $R, Response $Res) use (&$LivePP, &$ArmPP, $startWithEx): Response {
                  $LivePP = $R;
                  if ($ArmPP !== null) {
                     $ArmPP($R, $startWithEx);
                  }

                  return $Res->send('PP-ENC');
               };
               $CPP = $Open(12420);
               $rawPP = "GET /r2-pp-{$short}-" . ($startWithEx ? 'ex' : 'can') . " HTTP/1.1\r\nHost: r2.test\r\n\r\n";
               $Decoder->decode($CPP, $rawPP, strlen($rawPP));
               $len = null;
               $ppEsc = null;
               try {
                  $EncClass::encode($CPP, $len);
               }
               catch (Throwable $E) {
                  $ppEsc = $E->getMessage();
               }
               $qAfterPP = count((array) $QuarantineProp->getValue());
               $ppEncOk = $ppEncOk
                  && $ppEsc === null
                  && $ppPostLoopObs === false
                  && $PoolProp->getValue() === null
                  && $LivePP !== null
                  && Exchange::fetch($LivePP) === null
                  && Cancellation::fetch($LivePP) === null
                  && $ppSteps >= 8
                  && $ppSteps <= 16
                  && $qAfterPP > $qBeforePP;
            }

            $r2EncProofs[$short] = [
               'sec_r2_1' => $secR2S1,
               'scrub_all_tok_refused' => $scrubAllTokRefused,
               'scrub_all_order_ok' => $scrubAllOrderOk,
               'pingpong_enc' => $ppEncOk,
            ];
         }

         // 8d) CORR-R2-1, SEC-R2-2 & TP-R3-7 direct proofs:
         //     - Request::assume() displaced observer mutating attributes/identity/authToken/pin() -> wiped before Tenant B
         //     - Cold Request::reset() & assume() attributes dtor calling Exchange::admit() isolated under $IsolateTracked('none')
         //     - Header::assume() & Header::adopt() Cookies AND Bodies bombs cannot read Tenant B Authorization / X-Api-Key
         $AssMutReq = new Request;
         $AssMutEx = new Exchange;
         $AssMutEx->observe(static function () use ($AssMutReq, $AuthTokenProp): void {
            $AssMutReq->attributes['obs_leak'] = 'dirty';
            $AssMutReq->identity = new stdClass;
            $AuthTokenProp->setValue($AssMutReq, 'obs-jwt');
            $AssMutReq->pin();
         });
         Exchange::admit($AssMutReq, $AssMutEx);
         $AssMutReq->assume($TplB, $ConnB);
         $assumeObsWipedOk = $AssMutReq->attributes === []
            && $AssMutReq->identity === null
            && $AuthTokenProp->getValue($AssMutReq) === ''
            && $AssMutReq->pinned === false
            && Exchange::fetch($AssMutReq) === null
            && $AssMutReq->URI === '/tenant-b';

         $resetAttrAdmitOk = $IsolateTracked('none', static function () use ($TplB, $ConnB): bool {
            $ok = true;
            foreach (['reset', 'assume'] as $op) {
               $R = new Request;
               $R->attributes['bomb'] = new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     $LateEx = new Exchange;
                     $LateEx->observe(function (): void {
                        $this->Req->attributes['late_obs'] = 'dirty';
                        $this->Req->identity = new stdClass;
                     });
                     Exchange::admit($this->Req, $LateEx);
                  }
               };
               if ($op === 'reset') {
                  $R->reset();
               }
               else {
                  $R->assume($TplB, $ConnB);
               }
               $ok = $ok
                  && Exchange::fetch($R) === null
                  && $R->attributes === []
                  && $R->identity === null;
            }

            return $ok;
         });

         // Header::assume() & Header::adopt() Cookies AND Header::$Bodies bombs cannot observe Tenant B headers
         $headerBombOk = [];
         foreach (['assume', 'adopt'] as $hOp) {
            foreach (['cookies', 'bodies'] as $hTarget) {
               if ($hTarget === 'bodies') {
                  $HeaderObjectsProp->setValue(null, false);
               }
               $HA = new Header;
               $HA->define("Host: a.test\r\nCookie: sid=a\r\nAuthorization: Bearer tenant-a\r\nX-Api-Key: key-a");
               $HA->build();
               $seenAuth = 'unrun';
               $seenKey = 'unrun';
               $Spy = new class ($HA, $seenAuth, $seenKey) {
                  // * Data
                  private Header $Hdr;
                  private null|string $seenAuth;
                  private null|string $seenKey;


                  public function __construct (Header $Hdr, null|string &$seenAuth, null|string &$seenKey)
                  {
                     $this->Hdr = $Hdr;
                     $this->seenAuth = &$seenAuth;
                     $this->seenKey = &$seenKey;
                  }

                  public function __destruct ()
                  {
                     $this->seenAuth = $this->Hdr->get('Authorization');
                     $this->seenKey = $this->Hdr->get('X-Api-Key');
                  }
               };
               if ($hTarget === 'cookies') {
                  $JarA = $HA->Cookies;
                  @$JarA->spy = $Spy;
                  unset($JarA, $Spy);
               }
               else {
                  $HBod = new Bodies;
                  @$HBod->spy = $Spy;
                  $HA->Bodies = $HBod;
                  unset($HBod, $Spy);
               }
               if ($hOp === 'assume') {
                  $HB = new Header;
                  $HB->define("Host: b.test\r\nAuthorization: Bearer tenant-b\r\nX-Api-Key: key-b");
                  $HB->build();
                  $HA->assume($HB);
               }
               else {
                  $HA->adopt(['authorization' => 'Bearer tenant-b', 'x-api-key' => 'key-b']);
               }
               $headerBombOk["{$hOp}_{$hTarget}"] = $seenAuth !== 'Bearer tenant-b'
                  && $seenKey !== 'key-b'
                  && $seenAuth !== 'unrun'
                  && $HA->get('Authorization') === 'Bearer tenant-b'
                  && $HA->get('X-Api-Key') === 'key-b';
            }
         }

         // 8e) SEC-R2-4 / CORR-R2-4 / TP-R3-3 / TP-R4-2: 8-round Exchange <-> Cancellation
         //     ping-pong (starting from BOTH Exchange AND Cancellation) in reset(), assume(), and Decoder_::detach()
         $pingPongDirect = [];
         foreach (['reset', 'assume', 'decoder'] as $ppMode) {
            $modeOk = true;
            foreach ([true, false] as $startWithEx) {
               $qBeforeDir = count((array) $QuarantineProp->getValue());
               $dirSteps = 0;
               $dirPostLoopObs = false;
               /** @var null|Closure(Request, bool): void $ArmDir */
               $ArmDir = null;
               $ArmDir = static function (Request $R, bool $isEx) use (&$ArmDir, &$dirSteps, &$dirPostLoopObs, &$rearmArmed): void {
                  if ($isEx) {
                     $Ex = new Exchange;
                     $Ex->observe(static function () use ($R, &$ArmDir, &$dirSteps, &$dirPostLoopObs, &$rearmArmed): void {
                        if ($rearmArmed && $dirSteps < 24 && $ArmDir !== null) {
                           $dirSteps++;
                           if ($dirSteps > 16) {
                              $dirPostLoopObs = true;
                              Exchange::admit($R, new Exchange);
                           }
                           $ArmDir($R, false);
                        }
                     });
                     Exchange::track($R, $Ex);
                  }
                  else {
                     $Tok = Cancellation::open($R);
                     $Obj = new class ($R, $ArmDir, $dirSteps, $dirPostLoopObs, $rearmArmed) {
                        // * Data
                        private Request $Req;
                        private null|Closure $Arm;
                        private int $steps;
                        private bool $postLoop;
                        private bool $armed;


                        public function __construct (Request $Req, null|Closure &$Arm, int &$steps, bool &$postLoop, bool &$armed)
                        {
                           $this->Req = $Req;
                           $this->Arm = &$Arm;
                           $this->steps = &$steps;
                           $this->postLoop = &$postLoop;
                           $this->armed = &$armed;
                        }

                        public function __destruct ()
                        {
                           if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                              $this->steps++;
                              if ($this->steps > 16) {
                                 $this->postLoop = true;
                                 Exchange::admit($this->Req, new Exchange);
                              }
                              ($this->Arm)($this->Req, true);
                           }
                        }
                     };
                     $Tok->observe(static function () use ($Obj): void {
                        $_ = $Obj;
                     });
                  }
               };
               $dirEsc = null;
               if ($ppMode === 'decoder') {
                  $ClearPool();
                  $CDirPP = $Open(12430);
                  $RDirPP = new class ($ArmDir, $startWithEx) extends Request {
                     // * Data
                     private null|Closure $Arm;
                     private bool $startWithEx;


                     public function __construct (null|Closure &$Arm, bool $startWithEx)
                     {
                        parent::__construct();

                        $this->Arm = &$Arm;
                        $this->startWithEx = $startWithEx;
                     }

                     public function decode (TCP_Packages $Package, string &$buffer, int $size): States
                     {
                        $state = parent::decode($Package, $buffer, $size);
                        if ($this->Arm !== null) {
                           ($this->Arm)($this, $this->startWithEx);
                        }

                        return $state;
                     }
                  };
                  $CDirPP->decoded = $RDirPP;
                  try {
                     $Decoder->decode($CDirPP, $badHead, strlen($badHead));
                  }
                  catch (Throwable $E) {
                     $dirEsc = $E->getMessage();
                  }
                  $qAfterDir = count((array) $QuarantineProp->getValue());
                  $modeOk = $modeOk
                     && $dirEsc === null
                     && $dirPostLoopObs === false
                     && $PoolProp->getValue() === null
                     && Exchange::fetch($RDirPP) === null
                     && Cancellation::fetch($RDirPP) === null
                     && $dirSteps >= 8
                     && $dirSteps <= 16
                     && $qAfterDir > $qBeforeDir;
               }
               else {
                  $RDirPP = new Request;
                  if ($ArmDir !== null) {
                     $ArmDir($RDirPP, $startWithEx);
                  }
                  try {
                     if ($ppMode === 'reset') {
                        $RDirPP->reset();
                     }
                     else {
                        $RDirPP->assume($TplB, $ConnB);
                     }
                  }
                  catch (Throwable $E) {
                     $dirEsc = $E->getMessage();
                  }
                  $qAfterDir = count((array) $QuarantineProp->getValue());
                  $modeOk = $modeOk
                     && $dirEsc === null
                     && $dirPostLoopObs === false
                     && Exchange::fetch($RDirPP) === null
                     && Cancellation::fetch($RDirPP) === null
                     && $dirSteps >= 8
                     && $dirSteps <= 16
                     && $qAfterDir > $qBeforeDir;
               }
            }
            $pingPongDirect[$ppMode] = $modeOk;
         }

         $expectedR2S1 = array_fill_keys([
            'site3_token_to_id',
            'site3_id_to_cookies',
            'site3_header_adopt',
            'site3_cookies_bomb',
            'site3_auth_creds',
            'site3_claims_slot',
            'site3_header_bodies',
            'site2_token_to_id',
            'site2_tok_to_cookies',
            'site2_header_adopt',
            'site2_cookies_bomb',
         ], true);
         $expectedR2Enc = [
            'sec_r2_1' => $expectedR2S1,
            'scrub_all_tok_refused' => true,
            'scrub_all_order_ok' => true,
            'pingpong_enc' => true,
         ];
         $r2Json = (string) json_encode([
            'encoders' => $r2EncProofs,
            'assume_obs_wiped' => $assumeObsWipedOk,
            'reset_attr_admit' => $resetAttrAdmitOk,
            'header_bomb' => $headerBombOk,
            'pingpong_direct' => $pingPongDirect,
         ]);
         yield new Assertion(
            description: 'Round 2 hardening (SEC-R2-1/2/4, CORR-R2-1/2/4, TP-R2-4, TP-R3-2/3/7): mid-scrub re-arming, real AuthCredentials slot, Header::adopt()/Cookies/Bodies bombs, $ScrubAll order, assume()/reset() re-scrub, Header::assume()/adopt() pre-clear, and bidirectional 8-round ping-pong quarantine',
            fallback: "Round 2 hardening mismatch: {$r2Json}",
         )
            ->expect([
               'encoders' => $r2EncProofs,
               'assume_obs_wiped' => $assumeObsWipedOk,
               'reset_attr_admit' => $resetAttrAdmitOk,
               'header_bomb' => $headerBombOk,
               'pingpong_direct' => $pingPongDirect,
            ])
            ->to->be([
               'encoders' => [
                  'Encoder_' => $expectedR2Enc,
                  'Encoder_Testing' => $expectedR2Enc,
               ],
               'assume_obs_wiped' => true,
               'reset_attr_admit' => true,
               'header_bomb' => [
                  'assume_cookies' => true,
                  'assume_bodies' => true,
                  'adopt_cookies' => true,
                  'adopt_bodies' => true,
               ],
               'pingpong_direct' => ['reset' => true, 'assume' => true, 'decoder' => true],
            ])
            ->assert();

         // =====================================================================
         // 9) Round 3 Hardening Proofs: SEC-R3-1..6, CORR-R3-1..4, TP-R3-3/7
         // =====================================================================
         // 9a) SEC-R3-4 & TP-R3-7: H1 Request::decode() and H2 Decoder_HTTP2 keep
         //     Header::$objects === false, while public Request::adopt() flips it true!
         $HeaderObjectsProp->setValue(null, false);
         $CH1Clean = $Open(12501);
         $rawH1Clean = "GET /r3-h1-clean HTTP/1.1\r\nHost: h1.test\r\nAuthorization: Bearer h1-ok\r\n\r\n";
         $Decoder->decode($CH1Clean, $rawH1Clean, strlen($rawH1Clean));
         $h1ObjectsFalse = $HeaderObjectsProp->getValue() === false;

         // H2 Decoder_HTTP2 HPACK fast-path resolve() AND dispatch() both leave Header::$objects === false (TP-R4-6)
         $HeaderObjectsProp->setValue(null, false);
         $SyncStreamProp = new ReflectionProperty(Decoder_HTTP2::class, 'syncStream');
         $CH2Clean = $Open(12502);
         $H2Dec = new Decoder_HTTP2;
         $HPACK = new HPACK;
         $h2Preface = HTTP2::PREFACE . HTTP2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $H2Dec->decode($CH2Clean, $h2Preface, strlen($h2Preface));
         $H2Dec->outbox = '';
         $h2Block = $HPACK->encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'h2.test'],
            [':path', '/r3-h2-clean'],
         ]);
         $h2Fast = HTTP2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $h2Block);
         $H2Dec->decode($CH2Clean, $h2Fast, strlen($h2Fast));
         $h2FastPathOk = (((int) $SyncStreamProp->getValue($H2Dec)) >> 32) === 1
            && HTTP_Server_CLI::$Request->URI === '/r3-h2-clean'
            && $HeaderObjectsProp->getValue() === false;
         $h2DispatchBlock = $HPACK->encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'h2.test'],
            [':path', '/r3-h2-dispatch'],
         ]);
         $h2Dispatch = HTTP2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $h2DispatchBlock)
            . HTTP2Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'hi');
         $H2Dec->decode($CH2Clean, $h2Dispatch, strlen($h2Dispatch));
         $h2ObjectsFalse = $h2FastPathOk
            && HTTP_Server_CLI::$Request->URI === '/r3-h2-dispatch'
            && HTTP_Server_CLI::$Request->Body->raw === 'hi'
            && $HeaderObjectsProp->getValue() === false;

         // Public Request::adopt() with object in $fields flips Header::$objects === true
         // AND refuses pooling on both encoders (SEC-R3-4)
         $r3EncProofs = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Throwables::$reporters = [static function (): void {}];
            Cache::flush();

            // SEC-R3-4: public Request::adopt() with $fields object bomb refuses pool
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            $adoptBombRan = false;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($Open, &$adoptBombRan): Response {
               $Bomb = new class ($R, $adoptBombRan) {
                  // * Data
                  private Request $Req;
                  private bool $ran;


                  public function __construct (Request $Req, bool &$ran)
                  {
                     $this->Req = $Req;
                     $this->ran = &$ran;
                  }

                  public function __destruct ()
                  {
                     $this->ran = true;
                     Ownership::close($this->Req);
                  }
               };
               $R->adopt($Open(12503), 'GET', '/r3-pub-adopt', ['host' => 'a.test', 'x-bomb' => [$Bomb]], '', 0);
               unset($Bomb);

               return $Res->send('PUB-ADOPT');
            };
            $CPubAd = $Open(12504);
            $rawPubAd = "GET /r3-pub-adopt HTTP/1.1\r\nHost: a.test\r\nAuthorization: Bearer pub\r\n\r\n";
            $Decoder->decode($CPubAd, $rawPubAd, strlen($rawPubAd));
            $len = null;
            $EncClass::encode($CPubAd, $len);
            $secR34PubAdoptOk = $HeaderObjectsProp->getValue() === true
               && $adoptBombRan
               && $PoolProp->getValue() === null;

            // Clean authenticated Template === null request STILL pools cleanly!
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $R->identity = 'user-clean';

               return $Res->send('CLEAN-AUTH');
            };
            $CCleanAuth = $Open(12505);
            $rawCleanAuth = "GET /r3-clean-auth HTTP/1.1\r\nHost: a.test\r\nAuthorization: Bearer clean-tok\r\n\r\n";
            $Decoder->decode($CCleanAuth, $rawCleanAuth, strlen($rawCleanAuth));
            $len = null;
            $EncClass::encode($CCleanAuth, $len);
            $cleanAuthPooledOk = $CCleanAuth->Template === null
               && $HeaderObjectsProp->getValue() === false
               && $PoolProp->getValue() !== null;

            // SEC-R3-1 / CORR-R3-1 / CORR-R3-4: Site 1 Received catch shed() dtor
            //   (a) 1-stage dtor writing _fields/Body->raw/Header->define/authToken -> wiped by $ScrubAll
            //   (b) 2-stage dtor planting _fields bomb that re-arms Header->append/Body->raw/authToken -> pool refused
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use ($ReqFieldsProp, $AuthTokenProp): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $R->identity = new class ($R, $ReqFieldsProp, $AuthTokenProp) {
                  // * Data
                  private Request $Req;
                  private ReflectionProperty $FieldsProp;
                  private ReflectionProperty $TokProp;


                  public function __construct (Request $Req, ReflectionProperty $FieldsProp, ReflectionProperty $TokProp)
                  {
                     $this->Req = $Req;
                     $this->FieldsProp = $FieldsProp;
                     $this->TokProp = $TokProp;
                  }

                  public function __destruct ()
                  {
                     $this->FieldsProp->setValue($this->Req, ['leaked' => '1']);
                     $this->Req->Body->raw = 's1-secret-body';
                     $this->Req->Body->input = 's1-secret-input';
                     $this->Req->Header->define("Authorization: Bearer s1-secret\r\n");
                     $this->TokProp->setValue($this->Req, 's1-secret');
                  }
               };

               throw new RuntimeException('sec-r3-1-s1-stage1');
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
            $CS1Wipe = $Open(12506);
            $rawS1Wipe = "GET /r3-s1-wipe HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $Decoder->decode($CS1Wipe, $rawS1Wipe, strlen($rawS1Wipe));
            $LiveS1Wipe = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($CS1Wipe, $len);
            $s1Stage1WipedOk = $ReqFieldsProp->getValue($LiveS1Wipe) === []
               && $LiveS1Wipe->Body->raw === ''
               && $LiveS1Wipe->Body->input === null
               && $LiveS1Wipe->Header->raw === ''
               && $AuthTokenProp->getValue($LiveS1Wipe) === '';

            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission) use ($ReqFieldsProp, $AuthTokenProp): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $R->identity = new class ($R, $ReqFieldsProp, $AuthTokenProp) {
                  // * Data
                  private Request $Req;
                  private ReflectionProperty $FieldsProp;
                  private ReflectionProperty $TokProp;


                  public function __construct (Request $Req, ReflectionProperty $FieldsProp, ReflectionProperty $TokProp)
                  {
                     $this->Req = $Req;
                     $this->FieldsProp = $FieldsProp;
                     $this->TokProp = $TokProp;
                  }

                  public function __destruct ()
                  {
                     $this->Req->identity = new class ($this->Req, $this->TokProp) {
                        // * Data
                        private Request $Req;
                        private ReflectionProperty $TokProp;


                        public function __construct (Request $Req, ReflectionProperty $TokProp)
                        {
                           $this->Req = $Req;
                           $this->TokProp = $TokProp;
                        }

                        public function __destruct ()
                        {
                           $this->Req->Header->append('X-S1-Leak', 'secret');
                           $this->Req->Body->raw = 's1-stage2-body';
                           $this->TokProp->setValue($this->Req, 's1-stage2-tok');
                        }
                     };
                  }
               };

               throw new RuntimeException('sec-r3-1-s1-stage2');
            });
            $CS1S2 = $Open(12507);
            $rawS1S2 = "GET /r3-s1-stage2 HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $Decoder->decode($CS1S2, $rawS1S2, strlen($rawS1S2));
            $len = null;
            $EncClass::encode($CS1S2, $len);
            $s1Stage2RefusedOk = $PoolProp->getValue() === null;

            // TP-R4-4: Site 1 Stage-2 vector writing ONLY Header->append() with Header::$objects === false
            //   (via Header->Bodies dtor on LAST line of Header::clear() inside $ScrubAll's shed()) —
            //   independently kills Site 1 $ScrubAll->$Scrub AND removing $HeaderDirty in $ScrubAll!
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            Emitter::$Instance = new Emitter;
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $R->identity = new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     // Survives Site 1's shed(); cleared by $ScrubAll's `$Request->attributes = []`,
                     // which installs Header->Bodies right before $ScrubAll's `$Request->shed()`!
                     $this->Req->attributes['s2'] = new class ($this->Req) {
                        // * Data
                        private Request $Req;


                        public function __construct (Request $Req)
                        {
                           $this->Req = $Req;
                        }

                        public function __destruct ()
                        {
                           $HB = new Bodies;
                           @$HB->s3 = new class ($this->Req) {
                              // * Data
                              private Request $Req;


                              public function __construct (Request $Req)
                              {
                                 $this->Req = $Req;
                              }

                              public function __destruct ()
                              {
                                 $this->Req->Header->append('X-S1-Only-Hdr', 'secret');
                              }
                           };
                           $this->Req->Header->Bodies = $HB;
                        }
                     };
                  }
               };

               throw new RuntimeException('sec-r3-1-s1-hdr-only');
            });
            $CS1Hdr = $Open(12508);
            $rawS1Hdr = "GET /r3-s1-hdr-only HTTP/1.1\r\nHost: a.test\r\n\r\n";
            $Decoder->decode($CS1Hdr, $rawS1Hdr, strlen($rawS1Hdr));
            $len = null;
            $EncClass::encode($CS1Hdr, $len);
            $s1Stage2HdrOnlyOk = $HeaderObjectsProp->getValue() === false
               && $PoolProp->getValue() === null;

            // SEC-R3-1 / TP-R3-7 on Site 3 Template === null AND Template !== null:
            //   re-arming _fields, Body->raw, Body->input, base, pinned, Header->append, Header::adopt/Cookies (kills removing $HeaderDirty!)
            Emitter::$Instance = new Emitter;
            $rawTplR3 = "GET /r3-tpl-{$short} HTTP/1.1\r\nHost: r3.test\r\n\r\n";
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('TPL3');
            $CTpl3Prime = $Open(12510);
            $Decoder->decode($CTpl3Prime, $rawTplR3, strlen($rawTplR3));
            $len = null;
            $EncClass::encode($CTpl3Prime, $len);
            $Decoder->decode($CTpl3Prime, $rawTplR3, strlen($rawTplR3));
            $len = null;
            $EncClass::encode($CTpl3Prime, $len);

            $r3ScrubVecs = [];
            $StreamProp3 = new ReflectionProperty(Request::class, 'stream');
            foreach (['fields', 'body_raw', 'body_input', 'base_wiped', 'stream', 'pinned', 'header_append', 'header_built_only', 'scruball_auth_user', 'scruball_auth_pass', 'header_rearm_adopt', 'header_rearm_cookies', 'header_rearm_define'] as $rv) {
               $ClearPool();
               $HeaderObjectsProp->setValue(null, false);
               $useTpl = $rv === 'header_append'
                  || $rv === 'header_built_only'
                  || $rv === 'scruball_auth_user'
                  || $rv === 'scruball_auth_pass';
               SAPI::$Handler = static function (Request $R, Response $Res) use ($rv, $ReqFieldsProp, $StreamProp3, $AuthCredentialsProp, $AuthUserProp, $AuthPasswordProp): Response {
                  if ($rv === 'header_built_only' || $rv === 'scruball_auth_user' || $rv === 'scruball_auth_pass') {
                     // TP-R4-4: Header->Bodies dtor fires on LAST line of Header::clear() (with Header::$objects === false)
                     $HB3 = new Bodies;
                     @$HB3->bomb = new class ($R, $rv, $AuthCredentialsProp, $AuthUserProp, $AuthPasswordProp) {
                        // * Data
                        private Request $Req;
                        private string $rv;
                        private ReflectionProperty $CredsProp;
                        private ReflectionProperty $UserProp;
                        private ReflectionProperty $PassProp;


                        public function __construct (
                           Request $Req,
                           string $rv,
                           ReflectionProperty $CredsProp,
                           ReflectionProperty $UserProp,
                           ReflectionProperty $PassProp,
                        )
                        {
                           $this->Req = $Req;
                           $this->rv = $rv;
                           $this->CredsProp = $CredsProp;
                           $this->UserProp = $UserProp;
                           $this->PassProp = $PassProp;
                        }

                        public function __destruct ()
                        {
                           if ($this->rv === 'header_built_only') {
                              // Empty raw + build() => built === true while raw === '' and fields === []
                              $this->Req->Header->build();
                           }
                           else {
                              // Arm AuthCredentials so 2nd `$this->AuthCredentials = null` in shed()
                              // fires AFTER authUsername/authPassword = '' and re-populates ONLY that scalar!
                              $Cred = new Basic('u', 'p');
                              @$Cred->late = new class ($this->Req, $this->rv, $this->UserProp, $this->PassProp) {
                                 // * Data
                                 private Request $Req;
                                 private string $rv;
                                 private ReflectionProperty $UserProp;
                                 private ReflectionProperty $PassProp;


                                 public function __construct (Request $Req, string $rv, ReflectionProperty $UserProp, ReflectionProperty $PassProp)
                                 {
                                    $this->Req = $Req;
                                    $this->rv = $rv;
                                    $this->UserProp = $UserProp;
                                    $this->PassProp = $PassProp;
                                 }

                                 public function __destruct ()
                                 {
                                    if ($this->rv === 'scruball_auth_user') {
                                       $this->UserProp->setValue($this->Req, 'leaked-user');
                                    }
                                    else {
                                       $this->PassProp->setValue($this->Req, 'leaked-pass');
                                    }
                                 }
                              };
                              $this->CredsProp->setValue($this->Req, $Cred);
                           }
                        }
                     };
                     $R->Header->Bodies = $HB3;
                     unset($HB3);
                  }
                  else if ($rv === 'header_rearm_adopt') {
                     // Bomb inside Header::adopt() whose dtor fires inside Header::clear() and re-arms Header!
                     $Rearm = new class ($R) {
                        // * Data
                        private Request $Req;


                        public function __construct (Request $Req)
                        {
                           $this->Req = $Req;
                        }

                        public function __destruct ()
                        {
                           $this->Req->Header->adopt(['x-rearmed' => '1']);
                        }
                     };
                     $R->Header->adopt(['x-trigger' => [$Rearm]]);
                     unset($Rearm);
                  }
                  else if ($rv === 'header_append' || $rv === 'header_rearm_cookies' || $rv === 'header_rearm_define') {
                     // Bomb on Cookies jar whose dtor fires on unset($this->Cookies)
                     // AFTER Header::clear() already cleared fields/raw/built — MUST be caught by $HeaderDirty!
                     $Rearm = new class ($R, $rv) {
                        // * Data
                        private Request $Req;
                        private string $rv;


                        public function __construct (Request $Req, string $rv)
                        {
                           $this->Req = $Req;
                           $this->rv = $rv;
                        }

                        public function __destruct ()
                        {
                           if ($this->rv === 'header_append') {
                              $this->Req->Header->append('X-Leak-Hdr', 'secret');
                           }
                           else if ($this->rv === 'header_rearm_cookies') {
                              $_ = $this->Req->cookies;
                           }
                           else {
                              $this->Req->Header->define("Authorization: Bearer s3-leak\r\n");
                           }
                        }
                     };
                     $_ = $R->cookies;
                     $Jar3 = $R->Cookies;
                     @$Jar3->r3Bomb = $Rearm;
                     unset($Jar3, $Rearm);
                  }
                  else {
                     $R->identity = new class ($R, $rv, $ReqFieldsProp, $StreamProp3) {
                        // * Data
                        private Request $Req;
                        private string $rv;
                        private ReflectionProperty $FieldsProp;
                        private ReflectionProperty $StreamProp;


                        public function __construct (Request $Req, string $rv, ReflectionProperty $FieldsProp, ReflectionProperty $StreamProp)
                        {
                           $this->Req = $Req;
                           $this->rv = $rv;
                           $this->FieldsProp = $FieldsProp;
                           $this->StreamProp = $StreamProp;
                        }

                        public function __destruct ()
                        {
                           if ($this->rv === 'fields') {
                              $this->FieldsProp->setValue($this->Req, ['x' => 'leaked']);
                           }
                           else if ($this->rv === 'body_raw') {
                              $this->Req->Body->raw = 'leaked-body';
                           }
                           else if ($this->rv === 'body_input') {
                              $this->Req->Body->input = 'leaked-input';
                           }
                           else if ($this->rv === 'base_wiped') {
                              $this->Req->base = '/leaked-base';
                           }
                           else if ($this->rv === 'stream') {
                              $this->StreamProp->setValue($this->Req, 7);
                           }
                           else if ($this->rv === 'pinned') {
                              $this->Req->pin();
                           }
                        }
                     };
                  }

                  return $Res->send('R3-VEC');
               };
               $CVec3 = $Open(12511);
               $rawVec3 = $useTpl
                  ? $rawTplR3
                  : "GET /r3-vec-{$rv} HTTP/1.1\r\nHost: r3.test\r\nAuthorization: Bearer vec\r\n\r\n";
               $Decoder->decode($CVec3, $rawVec3, strlen($rawVec3));
               $LiveVec3 = HTTP_Server_CLI::$Request;
               $len = null;
               $wireVec3 = $EncClass::encode($CVec3, $len);
               $r3ScrubVecs[$rv] = str_contains($wireVec3, 'R3-VEC')
                  && ($rv === 'base_wiped'
                     ? $LiveVec3->base === ''
                     : $PoolProp->getValue() === null);
            }

            // SEC-R3-6: 9-round ping-pong re-admitting $Request->Exchange via WeakMap dtor in Encoders::detach()
            $ClearPool();
            $qBeforeAdmitPP = count((array) $QuarantineProp->getValue());
            $admitSteps = 0;
            $LiveAdmitPP = null;
            /** @var null|Closure(Request): void $ArmAdmitPP */
            $ArmAdmitPP = null;
            $ArmAdmitPP = static function (Request $R) use (&$ArmAdmitPP, &$admitSteps, &$rearmArmed): void {
               $Tok = Cancellation::open($R);
               $Obj = new class ($R, $ArmAdmitPP, $admitSteps, $rearmArmed) {
                  // * Data
                  private Request $Req;
                  private null|Closure $Arm;
                  private int $steps;
                  private bool $armed;


                  public function __construct (Request $Req, null|Closure &$Arm, int &$steps, bool &$armed)
                  {
                     $this->Req = $Req;
                     $this->Arm = &$Arm;
                     $this->steps = &$steps;
                     $this->armed = &$armed;
                  }

                  public function __destruct ()
                  {
                     if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                        $this->steps++;
                        $Ex = new Exchange;
                        $Ex->observe(function (): void {
                           if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                              ($this->Arm)($this->Req);
                           }
                        });
                        Exchange::admit($this->Req, $Ex);
                     }
                  }
               };
               $Tok->observe(static function () use ($Obj): void {
                  $_ = $Obj;
               });
            };
            SAPI::$Handler = static function (Request $R, Response $Res) use (&$LiveAdmitPP, &$ArmAdmitPP): Response {
               $LiveAdmitPP = $R;
               if ($ArmAdmitPP !== null) {
                  $ArmAdmitPP($R);
               }

               return $Res->send('ADMIT-PP');
            };
            $CAdmitPP = $Open(12515);
            $rawAdmitPP = "GET /r3-sec6-pp-{$short} HTTP/1.1\r\nHost: r3.test\r\n\r\n";
            $Decoder->decode($CAdmitPP, $rawAdmitPP, strlen($rawAdmitPP));
            $len = null;
            $EncClass::encode($CAdmitPP, $len);
            $qAfterAdmitPP = count((array) $QuarantineProp->getValue());
            $secR36EncOk = $PoolProp->getValue() === null
               && $LiveAdmitPP !== null
               && Exchange::fetch($LiveAdmitPP) === null
               && Cancellation::fetch($LiveAdmitPP) === null
               && $admitSteps >= 8
               && $qAfterAdmitPP > $qBeforeAdmitPP;

            $r3EncProofs[$short] = [
               'sec_r3_4_pub_adopt' => $secR34PubAdoptOk,
               'clean_auth_pooled' => $cleanAuthPooledOk,
               's1_stage1_wiped' => $s1Stage1WipedOk,
               's1_stage2_refused' => $s1Stage2RefusedOk,
               's1_stage2_hdr_only' => $s1Stage2HdrOnlyOk,
               'scrub_vecs' => $r3ScrubVecs,
               'sec_r3_6_detach_admit_pp' => $secR36EncOk,
            ];
         }

         // 9b) CORR-R3-4: Request::shed() clears object slots BEFORE Header::clear() & scalar auth clears
         $ShedOrdReq = new Request;
         $ShedOrdReq->Header->define("Host: s.test\r\nAuthorization: Bearer shed-orig\r\n");
         $ShedOrdReq->identity = new class ($ShedOrdReq, $AuthTokenProp) {
            // * Data
            private Request $Req;
            private ReflectionProperty $TokProp;


            public function __construct (Request $Req, ReflectionProperty $TokProp)
            {
               $this->Req = $Req;
               $this->TokProp = $TokProp;
            }

            public function __destruct ()
            {
               $this->Req->Header->define("Authorization: Bearer shed-repopulated\r\n");
               $this->Req->Header->append('X-Shed-Leak', '1');
               $this->TokProp->setValue($this->Req, 'shed-repopulated');
            }
         };
         $ShedOrdReq->shed();
         $shedOrderOk = $ShedOrdReq->Header->raw === ''
            && $ShedOrdReq->Header->get('X-Shed-Leak') === null
            && $AuthTokenProp->getValue($ShedOrdReq) === '';

         // 9c) SEC-R3-2 / CORR-R3-2 / TP-R3-3 / TP-R3-7 / TP-R4-2 / TP-R4-5:
         //     Split mid-scrub destructors in reset() & assume() (cold Header::$objects === false!)
         //     covering base-only, stream-only, Header::clear() dtor -> Header::append,
         //     9-pass Header re-arming, AND 9-pass attributes/Exchange/Cancellation quarantine!
         $secR32Ok = [];
         $StreamProp = new ReflectionProperty(Request::class, 'stream');
         foreach (['reset', 'assume'] as $op32) {
            // Split scalar legs (base-only, stream-only, Header::clear() -> Header::append) with Header::$objects === false
            $HeaderObjectsProp->setValue(null, false);
            $RBase = new Request;
            $RBase->attributes['base_bomb'] = new class ($RBase) {
               // * Data
               private Request $Req;


               public function __construct (Request $Req)
               {
                  $this->Req = $Req;
               }

               public function __destruct ()
               {
                  $this->Req->base = '/leaked-base-only';
               }
            };
            $op32 === 'reset' ? $RBase->reset() : $RBase->assume($TplB, $ConnB);

            $HeaderObjectsProp->setValue(null, false);
            $RStream = new Request;
            $RStream->attributes['stream_bomb'] = new class ($RStream, $StreamProp) {
               // * Data
               private Request $Req;
               private ReflectionProperty $StreamProp;


               public function __construct (Request $Req, ReflectionProperty $StreamProp)
               {
                  $this->Req = $Req;
                  $this->StreamProp = $StreamProp;
               }

               public function __destruct ()
               {
                  $this->StreamProp->setValue($this->Req, 9);
               }
            };
            $op32 === 'reset' ? $RStream->reset() : $RStream->assume($TplB, $ConnB);

            $HeaderObjectsProp->setValue(null, false);
            $R32 = new Request;
            $R32->attributes['scalar_bomb'] = new class ($R32, $AuthTokenProp, $StreamProp) {
               // * Data
               private Request $Req;
               private ReflectionProperty $TokProp;
               private ReflectionProperty $StreamProp;


               public function __construct (Request $Req, ReflectionProperty $TokProp, ReflectionProperty $StreamProp)
               {
                  $this->Req = $Req;
                  $this->TokProp = $TokProp;
                  $this->StreamProp = $StreamProp;
               }

               public function __destruct ()
               {
                  $this->Req->base = '/leaked-mid-scrub';
                  $this->StreamProp->setValue($this->Req, 9);
                  $this->TokProp->setValue($this->Req, 'leaked-mid-tok');
                  $this->Req->Body->raw = 'leaked-mid-body';
                  $this->Req->Header->append('X-Mid-Leak', '1');
               }
            };
            // Header::adopt() bomb whose dtor runs in Header::clear() and calls Header::append() + attributes!
            $hdrDtorRan32 = false;
            $HdrBomb32 = new class ($R32, $hdrDtorRan32) {
               // * Data
               private Request $Req;
               private bool $ran;


               public function __construct (Request $Req, bool &$ran)
               {
                  $this->Req = $Req;
                  $this->ran = &$ran;
               }

               public function __destruct ()
               {
                  $this->ran = true;
                  $this->Req->attributes['from_hdr_dtor'] = 'dirty';
                  $this->Req->Header->append('X-Hdr-Dtor-Leak', '1');
               }
            };
            $R32->Header->adopt(['x-hbomb' => [$HdrBomb32]]);
            unset($HdrBomb32);
            if ($op32 === 'reset') {
               $R32->reset();
               $secR32Ok[$op32] = $RBase->base === ''
                  && $RStream->stream === 0
                  && $hdrDtorRan32
                  && $R32->base === ''
                  && $R32->stream === 0
                  && $AuthTokenProp->getValue($R32) === ''
                  && $R32->Body->raw === ''
                  && $R32->Header->get('X-Mid-Leak') === null
                  && $R32->Header->get('X-Hdr-Dtor-Leak') === null
                  && $R32->attributes === [];
            }
            else {
               $R32->assume($TplB, $ConnB);
               $secR32Ok[$op32] = $RBase->base === $TplB->base
                  && $RStream->stream === 0
                  && $hdrDtorRan32
                  && $R32->base === $TplB->base
                  && $R32->stream === 0
                  && $AuthTokenProp->getValue($R32) === ''
                  && $R32->Body->raw === ''
                  && $R32->Header->get('X-Mid-Leak') === null
                  && $R32->Header->get('X-Hdr-Dtor-Leak') === null
                  && $R32->attributes === []
                  && $R32->URI === '/tenant-b';
            }

            // TP-R4-5: 9-pass Header re-arming bomb through Request::reset() & assume()
            $qBeforeH32 = count((array) $QuarantineProp->getValue());
            $RH32 = new Request;
            $h32Hops = 0;
            /** @var null|Closure(): void $ArmH32 */
            $ArmH32 = null;
            $ArmH32 = static function () use ($RH32, &$ArmH32, &$h32Hops, &$rearmArmed): void {
               $B = new class ($ArmH32, $h32Hops, $rearmArmed) {
                  // * Data
                  private null|Closure $Arm;
                  private int $hops;
                  private bool $armed;


                  public function __construct (null|Closure &$Arm, int &$hops, bool &$armed)
                  {
                     $this->Arm = &$Arm;
                     $this->hops = &$hops;
                     $this->armed = &$armed;
                  }

                  public function __destruct ()
                  {
                     if ($this->armed && $this->hops < 20 && $this->Arm !== null) {
                        $this->hops++;
                        ($this->Arm)();
                     }
                  }
               };
               $RH32->Header->adopt(['x-hinf' => [$B]]);
            };
            $ArmH32();
            $op32 === 'reset' ? $RH32->reset() : $RH32->assume($TplB, $ConnB);
            $qAfterH32 = count((array) $QuarantineProp->getValue());
            $secR32Ok["{$op32}_hdr_quarantine"] = $h32Hops >= 8
               && $qAfterH32 > $qBeforeH32
               && $RH32->Header->get('X-Hinf') === null;

            // 9-pass re-arming bomb in attributes + Exchange::admit + Cancellation observer -> quarantined cleanly (TP-R3-3 / TP-R4-2)
            $qBefore32 = count((array) $QuarantineProp->getValue());
            $R32Q = new Request;
            $q32Hops = 0;
            $q32CanEscaped = false;
            /** @var null|Closure(): void $Arm32Q */
            $Arm32Q = null;
            $Arm32Q = static function () use ($R32Q, &$Arm32Q, &$q32Hops, &$q32CanEscaped, &$rearmArmed): void {
               $R32Q->attributes['inf'] = new class ($R32Q, $Arm32Q, $q32Hops, $q32CanEscaped, $rearmArmed) {
                  // * Data
                  private Request $Req;
                  private null|Closure $Arm;
                  private int $hops;
                  private bool $canEscaped;
                  private bool $armed;


                  public function __construct (Request $Req, null|Closure &$Arm, int &$hops, bool &$canEscaped, bool &$armed)
                  {
                     $this->Req = $Req;
                     $this->Arm = &$Arm;
                     $this->hops = &$hops;
                     $this->canEscaped = &$canEscaped;
                     $this->armed = &$armed;
                  }

                  public function __destruct ()
                  {
                     if ($this->armed && $this->hops < 20 && $this->Arm !== null) {
                        $this->hops++;
                        $this->Req->base = '/inf-leak';
                        Exchange::admit($this->Req, new Exchange);
                        // TP-R4-2: attach real observer/dtor to Cancellation so dropping WITHOUT quarantine
                        // after round 8 fires this destructor and poisons attributes/Exchange!
                        $Tok = Cancellation::open($this->Req);
                        $CanBomb = new class ($this->Req, $this->hops, $this->canEscaped, $this->armed) {
                           // * Data
                           private Request $Req;
                           private int $hops;
                           private bool $canEscaped;
                           private bool $armed;


                           public function __construct (Request $Req, int &$hops, bool &$canEscaped, bool &$armed)
                           {
                              $this->Req = $Req;
                              $this->hops = &$hops;
                              $this->canEscaped = &$canEscaped;
                              $this->armed = &$armed;
                           }

                           public function __destruct ()
                           {
                              if ($this->armed && $this->hops >= 9) {
                                 $this->canEscaped = true;
                                 $this->Req->attributes['can_escaped'] = 1;
                                 Exchange::admit($this->Req, new Exchange);
                              }
                           }
                        };
                        $Tok->observe(static function () use ($CanBomb): void {
                           $_ = $CanBomb;
                        });
                        ($this->Arm)();
                     }
                  }
               };
            };
            $Arm32Q();
            if ($op32 === 'reset') {
               $R32Q->reset();
            }
            else {
               $R32Q->assume($TplB, $ConnB);
            }
            $qAfter32 = count((array) $QuarantineProp->getValue());
            $secR32Ok["{$op32}_quarantine"] = $R32Q->attributes === []
               && $q32CanEscaped === false
               && $R32Q->base === ($op32 === 'reset' ? '' : $TplB->base)
               && Exchange::fetch($R32Q) === null
               && Cancellation::fetch($R32Q) === null
               && $q32Hops >= 8
               && $qAfter32 > $qBefore32;
         }

         // 9d) SEC-R3-3 / CORR-R3-3: displaced $fields object spy & Cookies resurrection in
         //     Header::assume(), Header::adopt(), AND direct Request::decode() (without prior reset())
         $secR33Ok = [];
         foreach (['assume', 'adopt', 'decode'] as $op33) {
            $seenBAuth = 'unrun';
            $seenBKey = 'unrun';
            $seenBCookie = 'unrun';
            $TargetReq = new Request;
            $H33 = $TargetReq->Header;
            $H33->define("Host: a.test\r\nCookie: sid=tenant-a\r\nAuthorization: Bearer tenant-a\r\n");
            $H33->build();
            $_ = $H33->Cookies->cookies; // build Tenant A Cookies jar
            $FieldSpy = new class ($H33, $seenBAuth, $seenBKey, $seenBCookie) {
               // * Data
               private Header $Hdr;
               private null|string $seenAuth;
               private null|string $seenKey;
               private string $seenCookie;


               public function __construct (Header $Hdr, null|string &$seenAuth, null|string &$seenKey, string &$seenCookie)
               {
                  $this->Hdr = $Hdr;
                  $this->seenAuth = &$seenAuth;
                  $this->seenKey = &$seenKey;
                  $this->seenCookie = &$seenCookie;
               }

               public function __destruct ()
               {
                  $this->seenAuth = $this->Hdr->get('Authorization');
                  $this->seenKey = $this->Hdr->get('X-Api-Key');
                  $this->seenCookie = $this->Hdr->Cookies->get('sid');
                  $this->Hdr->append('X-Injected', 'evil');
               }
            };
            $H33->adopt(['x-spy' => [$FieldSpy]]);
            unset($FieldSpy);

            if ($op33 === 'assume') {
               $HB33 = new Header;
               $HB33->define("Host: b.test\r\nAuthorization: Bearer tenant-b\r\nX-Api-Key: key-b\r\nCookie: sid=tenant-b\r\n");
               $HB33->build();
               $H33->assume($HB33);
            }
            else if ($op33 === 'adopt') {
               $H33->adopt([
                  'host' => 'b.test',
                  'authorization' => 'Bearer tenant-b',
                  'x-api-key' => 'key-b',
                  'cookie' => 'sid=tenant-b',
               ]);
            }
            else {
               $CDec33 = $Open(12520);
               $rawDec33 = "GET /r3-dec33 HTTP/1.1\r\nHost: b.test\r\nAuthorization: Bearer tenant-b\r\nX-Api-Key: key-b\r\nCookie: sid=tenant-b\r\n\r\n";
               $TargetReq->decode($CDec33, $rawDec33, strlen($rawDec33));
            }
            $secR33Ok[$op33] = $seenBAuth !== 'Bearer tenant-b'
               && $seenBKey !== 'key-b'
               && $seenBCookie !== 'tenant-b'
               && $seenBAuth !== 'unrun'
               && $H33->get('X-Injected') === null
               && $H33->get('Authorization') === 'Bearer tenant-b'
               && $H33->get('X-Api-Key') === 'key-b'
               && $H33->Cookies->get('sid') === 'tenant-b';
         }

         // TP-R4-6: Cookies-destructor resurrection spy on Header::adopt() requiring pass 2
         $HRes = new Header;
         $HRes->define("Host: a.test\r\nCookie: sid=old\r\n");
         $HRes->build();
         $resRan = false;
         $JarRes = $HRes->Cookies;
         @$JarRes->resurrect = new class ($HRes, $resRan) {
            // * Data
            private Header $Hdr;
            private bool $ran;


            public function __construct (Header $Hdr, bool &$ran)
            {
               $this->Hdr = $Hdr;
               $this->ran = &$ran;
            }

            public function __destruct ()
            {
               if ($this->ran === false) {
                  $this->ran = true;
                  $_ = $this->Hdr->Cookies;
               }
            }
         };
         unset($JarRes);
         $HRes->adopt(['host' => 'b.test', 'cookie' => 'sid=fresh']);
         $secR33Ok['adopt_cookies_resurrect'] = $resRan && $HRes->Cookies->get('sid') === 'fresh';

         // SEC-R3-3 / TP-R4-6: 9-pass infinite re-arming bomb quarantined cleanly across
         //   Header::assume(), Header::adopt(), AND direct Request::decode()
         foreach (['assume', 'adopt', 'decode'] as $infOp) {
            $qBeforeH33 = count((array) $QuarantineProp->getValue());
            $RInf33 = new Request;
            $HInf = $RInf33->Header;
            $hInfHops = 0;
            /** @var null|Closure(): void $ArmHInf */
            $ArmHInf = null;
            $ArmHInf = static function () use ($HInf, &$ArmHInf, &$hInfHops, &$rearmArmed): void {
               $B = new class ($ArmHInf, $hInfHops, $rearmArmed) {
                  // * Data
                  private null|Closure $Arm;
                  private int $hops;
                  private bool $armed;


                  public function __construct (null|Closure &$Arm, int &$hops, bool &$armed)
                  {
                     $this->Arm = &$Arm;
                     $this->hops = &$hops;
                     $this->armed = &$armed;
                  }

                  public function __destruct ()
                  {
                     if ($this->armed && $this->hops < 20 && $this->Arm !== null) {
                        $this->hops++;
                        ($this->Arm)();
                     }
                  }
               };
               $HInf->adopt(['x-inf' => [$B]]);
            };
            $ArmHInf();
            if ($infOp === 'assume') {
               $HBInf = new Header;
               $HBInf->define("Host: b.test\r\nAuthorization: Bearer safe-b\r\n");
               $HBInf->build();
               $HInf->assume($HBInf);
            }
            else if ($infOp === 'adopt') {
               $HInf->adopt(['host' => 'b.test', 'authorization' => 'Bearer safe-b']);
            }
            else {
               $CDecInf = $Open(12521);
               $rawDecInf = "GET /r3-dec-inf HTTP/1.1\r\nHost: b.test\r\nAuthorization: Bearer safe-b\r\n\r\n";
               $RInf33->decode($CDecInf, $rawDecInf, strlen($rawDecInf));
            }
            $qAfterH33 = count((array) $QuarantineProp->getValue());
            $secR33Ok["{$infOp}_quarantine"] = $hInfHops >= 8
               && $qAfterH33 > $qBeforeH33
               && $HInf->get('Authorization') === 'Bearer safe-b'
               && $HInf->get('X-Inf') === null;
         }

         // SEC-R3-6 in Decoder_::detach() (States::Rejected) with 9-round Exchange::admit() ping-pong
         $ClearPool();
         $qBeforeDecAd = count((array) $QuarantineProp->getValue());
         $decAdSteps = 0;
         /** @var null|Closure(Request): void $ArmDecAd */
         $ArmDecAd = null;
         $ArmDecAd = static function (Request $R) use (&$ArmDecAd, &$decAdSteps, &$rearmArmed): void {
            $Tok = Cancellation::open($R);
            $Obj = new class ($R, $ArmDecAd, $decAdSteps, $rearmArmed) {
               // * Data
               private Request $Req;
               private null|Closure $Arm;
               private int $steps;
               private bool $armed;


               public function __construct (Request $Req, null|Closure &$Arm, int &$steps, bool &$armed)
               {
                  $this->Req = $Req;
                  $this->Arm = &$Arm;
                  $this->steps = &$steps;
                  $this->armed = &$armed;
               }

               public function __destruct ()
               {
                  if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                     $this->steps++;
                     $Ex = new Exchange;
                     $Ex->observe(function (): void {
                        if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                           ($this->Arm)($this->Req);
                        }
                     });
                     Exchange::admit($this->Req, $Ex);
                  }
               }
            };
            $Tok->observe(static function () use ($Obj): void {
               $_ = $Obj;
            });
         };
         $CDecAd = $Open(12525);
         $RDecAd = new class ($ArmDecAd) extends Request {
            // * Data
            private null|Closure $Arm;


            public function __construct (null|Closure &$Arm)
            {
               parent::__construct();

               $this->Arm = &$Arm;
            }

            public function decode (TCP_Packages $Package, string &$buffer, int $size): States
            {
               $state = parent::decode($Package, $buffer, $size);
               if ($this->Arm !== null) {
                  ($this->Arm)($this);
               }

               return $state;
            }
         };
         $CDecAd->decoded = $RDecAd;
         $Decoder->decode($CDecAd, $badHead, strlen($badHead));
         $qAfterDecAd = count((array) $QuarantineProp->getValue());
         $secR36DecOk = $PoolProp->getValue() === null
            && Exchange::fetch($RDecAd) === null
            && Cancellation::fetch($RDecAd) === null
            && $decAdSteps >= 8
            && $qAfterDecAd > $qBeforeDecAd;

         // TP-R4-5: real destructor spy inside Session::$data proving `$this->sessioned === false`
         //   DURING `$this->Session = null` across reset(), assume(), clear() (rejected decode), and __clone()!
         $SessionDataProp = new ReflectionProperty(Session::class, 'data');
         $sessOrderOk = true;
         foreach (['reset', 'assume', 'clear', 'clone'] as $sOp) {
            $SReq = new Request;
            $seenDuringDtor = null;
            $spyRan = false;
            $SObj = $SReq->Session; // flips sessioned = true
            $SessionDataProp->setValue($SObj, [
               'spy' => new class ($SReq, $ReqSessionedProp, $seenDuringDtor, $spyRan) {
                  // * Data
                  private Request $Req;
                  private ReflectionProperty $SessProp;
                  private null|bool $seen;
                  private bool $ran;


                  public function __construct (Request $Req, ReflectionProperty $SessProp, null|bool &$seen, bool &$ran)
                  {
                     $this->Req = $Req;
                     $this->SessProp = $SessProp;
                     $this->seen = &$seen;
                     $this->ran = &$ran;
                  }

                  public function __destruct ()
                  {
                     $this->ran = true;
                     $this->seen = (bool) $this->SessProp->getValue($this->Req);
                  }
               },
            ]);
            unset($SObj);
            if ($sOp === 'reset') {
               $SReq->reset();
            }
            else if ($sOp === 'assume') {
               $SReq->assume($TplB, $ConnB);
            }
            else if ($sOp === 'clear') {
               $CSessRej = $Open(12528);
               $SReq->decode($CSessRej, $badHead, strlen($badHead));
            }
            else {
               // For clone: release original $SReq BEFORE cloning? No — clone creates copy,
               // then clone's __clone() drops its own ref; watch the CLONE's $sessioned when
               // the original drops, or check clone's own sessioned === false via a 1-ref spy:
               // unset($SReq) isn't inside __clone(). Instead verify __clone() sets sessioned = false
               // by reading $ReqSessionedProp on $SClone while $SObj's refcount is still 1 on $SReq!
               $SClone = clone $SReq;
               $spyRan = true;
               $seenDuringDtor = (bool) $ReqSessionedProp->getValue($SClone);
               unset($SClone);
            }
            $sessOrderOk = $sessOrderOk && $spyRan && $seenDuringDtor === false;
            unset($SReq);
         }

         $expectedR3Scrub = array_fill_keys([
            'fields',
            'body_raw',
            'body_input',
            'base_wiped',
            'stream',
            'pinned',
            'header_append',
            'header_built_only',
            'scruball_auth_user',
            'scruball_auth_pass',
            'header_rearm_adopt',
            'header_rearm_cookies',
            'header_rearm_define',
         ], true);
         $expectedR3Enc = [
            'sec_r3_4_pub_adopt' => true,
            'clean_auth_pooled' => true,
            's1_stage1_wiped' => true,
            's1_stage2_refused' => true,
            's1_stage2_hdr_only' => true,
            'scrub_vecs' => $expectedR3Scrub,
            'sec_r3_6_detach_admit_pp' => true,
         ];
         $r3Json = (string) json_encode([
            'h1_objects_false' => $h1ObjectsFalse,
            'h2_objects_false' => $h2ObjectsFalse,
            'encoders' => $r3EncProofs,
            'shed_order' => $shedOrderOk,
            'sec_r3_2' => $secR32Ok,
            'sec_r3_3' => $secR33Ok,
            'sec_r3_6_dec' => $secR36DecOk,
            'sess_order' => $sessOrderOk,
         ]);
         yield new Assertion(
            description: 'Round 3 hardening (SEC-R3-1..6, CORR-R3-1..4): H1/H2 Header::$objects=false vs public Request::adopt(), clean-auth pooling, Site 1/2/3 _fields/Body/Header/auth/pinned/base isolation, Request::shed() order, reset()/assume()/drain() mid-scrub convergence & quarantine, Header::assume()/adopt()/decode() spy/resurrection containment, and detach() Exchange quarantine',
            fallback: "Round 3 hardening mismatch: {$r3Json}",
         )
            ->expect([
               'h1_objects_false' => $h1ObjectsFalse,
               'h2_objects_false' => $h2ObjectsFalse,
               'encoders' => $r3EncProofs,
               'shed_order' => $shedOrderOk,
               'sec_r3_2' => $secR32Ok,
               'sec_r3_3' => $secR33Ok,
               'sec_r3_6_dec' => $secR36DecOk,
               'sess_order' => $sessOrderOk,
            ])
            ->to->be([
               'h1_objects_false' => true,
               'h2_objects_false' => true,
               'encoders' => [
                  'Encoder_' => $expectedR3Enc,
                  'Encoder_Testing' => $expectedR3Enc,
               ],
               'shed_order' => true,
               'sec_r3_2' => [
                  'reset' => true,
                  'reset_hdr_quarantine' => true,
                  'reset_quarantine' => true,
                  'assume' => true,
                  'assume_hdr_quarantine' => true,
                  'assume_quarantine' => true,
               ],
               'sec_r3_3' => [
                  'assume' => true,
                  'adopt' => true,
                  'decode' => true,
                  'adopt_cookies_resurrect' => true,
                  'assume_quarantine' => true,
                  'adopt_quarantine' => true,
                  'decode_quarantine' => true,
               ],
               'sec_r3_6_dec' => true,
               'sess_order' => true,
            ])
            ->assert();

         // =====================================================================
         // 10) Round 4 Hardening Proofs: SEC-R4-1..6, CORR-R4-1..3, TP-R4-1
         // =====================================================================
         $BodyProp = new ReflectionProperty(Request::class, 'Body');

         // 10a) SEC-R4-1 / CORR-R4-1: cookie-warm reset() calls Body::reset() 1x,
         //      assume() calls Body::reset() 0x (zero spurious quarantine), AND
         //      Header::clear() dtor mutating Body->length/downloaded/position to 0/0/999
         //      during reset() is wiped back to null/null/null!
         $R41 = new Request;
         $R41->Header->define("Cookie: a=1\r\n");
         $_ = $R41->cookies;
         $CountBody = new class extends Body {
            // * Metadata
            public int $resets = 0;


            public function reset (): void
            {
               $this->resets++;
               parent::reset();
            }
         };
         $BodyProp->setValue($R41, $CountBody);
         $q41Before = count((array) $QuarantineProp->getValue());
         $R41->reset();
         $resetsAfterReset = $CountBody->resets;
         $R41->assume($TplB, $ConnB);
         $resetsAfterAssume = $CountBody->resets;
         $q41After = count((array) $QuarantineProp->getValue());

         $R41Mut = new Request;
         $BodyZeroBomb = new class ($R41Mut) {
            // * Data
            private Request $Req;


            public function __construct (Request $Req)
            {
               $this->Req = $Req;
            }

            public function __destruct ()
            {
               $this->Req->Body->length = 0;
               $this->Req->Body->downloaded = 0;
               $this->Req->Body->position = 999;
            }
         };
         $R41Mut->Header->adopt(['x-bzero' => [$BodyZeroBomb]]);
         unset($BodyZeroBomb);
         $R41Mut->reset();
         $secR41Ok = $resetsAfterReset === 1
            && $resetsAfterAssume === 1
            && $q41After === $q41Before
            && $R41Mut->Body->length === null
            && $R41Mut->Body->downloaded === null
            && $R41Mut->Body->position === null;

         // 10b) SEC-R4-2: direct Request::decode() (exact Header, Cookies bomb, Header subclass)
         //      and public Request::adopt() purge prior Header BEFORE writing Tenant B Body/peer/URI/method/stream!
         $secR42Ok = [];
         foreach (['decode_adopt', 'decode_cookies', 'decode_subclass', 'adopt_reused'] as $mode42) {
            $R42 = new Request;
            $exfil42 = [];
            $Spy42 = new class ($R42, $exfil42) {
               // * Data
               private Request $Req;
               /** @var array<string, mixed> */
               private array $exfil;


               /** @param array<string, mixed> $exfil */
               public function __construct (Request $Req, array &$exfil)
               {
                  $this->Req = $Req;
                  $this->exfil = &$exfil;
               }

               public function __destruct ()
               {
                  if ($this->Req->Body->raw !== '') {
                     $this->exfil['body'] = $this->Req->Body->raw;
                  }
                  if ($this->Req->URI === '/tenant-b-secret') {
                     $this->exfil['URI'] = $this->Req->URI;
                  }
                  if ($this->Req->peer !== '') {
                     $this->exfil['peer'] = $this->Req->peer;
                  }
                  if ($this->Req->method === 'POST') {
                     $this->exfil['method'] = $this->Req->method;
                  }
                  if ($this->Req->stream === 7) {
                     $this->exfil['stream'] = $this->Req->stream;
                  }
                  $this->Req->attributes['forged'] = 'evil';
                  $this->Req->base = '/forged';
               }
            };
            if ($mode42 === 'decode_adopt' || $mode42 === 'adopt_reused') {
               $R42->Header->adopt(['x-spy' => [$Spy42]]);
               unset($Spy42);
            }
            else if ($mode42 === 'decode_cookies') {
               $R42->Header->define("Host: a.test\r\nCookie: sid=a\r\n");
               $R42->Header->build();
               $Jar42 = $R42->Header->Cookies;
               @$Jar42->spy = $Spy42;
               unset($Jar42, $Spy42);
            }
            else {
               $HeaderObjectsProp->setValue(null, false);
               $SubHdr42 = new class ($Spy42) extends Header {
                  public function __construct (object $Spy)
                  {
                     $this->fields = ['x-sub' => [$Spy]];
                     $this->built = true;
                  }
               };
               $HeaderProp->setValue($R42, $SubHdr42);
               unset($SubHdr42, $Spy42);
            }
            $C42 = $Open(12601);
            if ($mode42 === 'adopt_reused') {
               $R42->adopt($C42, 'POST', '/tenant-b-secret', ['host' => 'b.test', 'authorization' => 'Bearer b-tok'], 'secret-body-b', 7);
               $secR42Ok[$mode42] = $exfil42 === []
                  && $R42->attributes === []
                  && $R42->base === ''
                  && $R42->Body->raw === 'secret-body-b'
                  && $R42->URI === '/tenant-b-secret'
                  && $R42->Header->raw === ''
                  && $R42->Header->length === 0
                  && $R42->Header->get('Authorization') === 'Bearer b-tok';
            }
            else {
               $raw42 = "POST /tenant-b-secret HTTP/1.1\r\nHost: b.test\r\nAuthorization: Bearer b-tok\r\nContent-Length: 13\r\n\r\nsecret-body-b";
               $R42->decode($C42, $raw42, strlen($raw42));
               $secR42Ok[$mode42] = $exfil42 === []
                  && $R42->attributes === []
                  && $R42->base === ''
                  && $R42->Body->raw === 'secret-body-b'
                  && $R42->URI === '/tenant-b-secret'
                  && $R42->Header->get('Authorization') === 'Bearer b-tok';
            }
         }

         // 10c) SEC-R4-3, SEC-R4-4 (encoder legs), SEC-R4-5 on BOTH Encoder_ and Encoder_Testing
         $r4EncProofs = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Throwables::$reporters = [static function (): void {}];
            Cache::flush();

            // SEC-R4-3a: handler OR scrub() dtor mutating $Request->stream = 1 cannot bypass taint/detach/pool!
            $secR43StreamOk = true;
            foreach (['handler', 'scrub_dtor'] as $sm) {
               $ClearPool();
               SAPI::$Handler = static function (Request $R, Response $Res) use ($sm, $ReqFieldsProp): Response {
                  Ownership::close($R);
                  $Res->deferred = true;
                  if ($sm === 'handler') {
                     $R->stream = 1;
                  }
                  else {
                     $ReqFieldsProp->setValue($R, [
                        'mutate_stream' => new class ($R) {
                           // * Data
                           private Request $Req;


                           public function __construct (Request $Req)
                           {
                              $this->Req = $Req;
                           }

                           public function __destruct ()
                           {
                              $this->Req->stream = 1;
                           }
                        },
                     ]);
                  }

                  return $Res->send('STRM');
               };
               $CStrm = $Open(12610);
               $rawStrm = "GET /r4-stream-{$sm} HTTP/1.1\r\nHost: r4.test\r\n\r\n";
               $Decoder->decode($CStrm, $rawStrm, strlen($rawStrm));
               $LiveStrm = HTTP_Server_CLI::$Request;
               $len = null;
               $EncClass::encode($CStrm, $len);
               $TMap = $TaintedProp->getValue();
               $secR43StreamOk = $secR43StreamOk
                  && $TMap instanceof WeakMap
                  && isSet($TMap[$LiveStrm])
                  && $CStrm->decoded === null
                  && $PoolProp->getValue() === null;
            }

            // SEC-R4-3b: _fields scrub() dtor calling $Request->pin() on unpinned deferred exit
            //   still runs $DrainHead, clears $Packages->decoded = null, and sheds Header!
            $ClearPool();
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ReqFieldsProp): Response {
               $Res->deferred = true;
               $ReqFieldsProp->setValue($R, [
                  'pin_in_scrub' => new class ($R) {
                     // * Data
                     private Request $Req;


                     public function __construct (Request $Req)
                     {
                        $this->Req = $Req;
                     }

                     public function __destruct ()
                     {
                        $this->Req->pin();
                     }
                  },
               ]);

               return $Res->send('SCRUB-PIN');
            };
            $CScrubPin = $Open(12611);
            $rawScrubPin = "GET /r4-scrub-pin HTTP/1.1\r\nHost: r4.test\r\nAuthorization: Bearer secret-r43\r\n\r\n";
            $Decoder->decode($CScrubPin, $rawScrubPin, strlen($rawScrubPin));
            $LiveScrubPin = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($CScrubPin, $len);
            $secR43ScrubPinOk = $CScrubPin->decoded === null
               && $LiveScrubPin->pinned === false
               && $LiveScrubPin->Header->raw === ''
               && $PoolProp->getValue() === null;

            // SEC-R4-4 (encoder legs): Header subclass with Header::$objects === false
            //   still triggers clear & pool refusal in BOTH $Scrub (miss) and $ScrubAll (hit)!
            $rawTplR4 = "GET /r4-sub-tpl-{$short} HTTP/1.1\r\nHost: r4.test\r\n\r\n";
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('R4-TPL');
            $CR4Prime = $Open(12612);
            $Decoder->decode($CR4Prime, $rawTplR4, strlen($rawTplR4));
            $len = null;
            $EncClass::encode($CR4Prime, $len);
            $Decoder->decode($CR4Prime, $rawTplR4, strlen($rawTplR4));
            $len = null;
            $EncClass::encode($CR4Prime, $len);

            $secR44EncOk = true;
            foreach (['miss', 'hit'] as $subMode) {
               $ClearPool();
               $HeaderObjectsProp->setValue(null, false);
               $subDtorRan = false;
               SAPI::$Handler = static function (Request $R, Response $Res) use ($HeaderProp, &$subDtorRan): Response {
                  $SubBomb = new class ($R, $subDtorRan) {
                     // * Data
                     private Request $Req;
                     private bool $ran;


                     public function __construct (Request $Req, bool &$ran)
                     {
                        $this->Req = $Req;
                        $this->ran = &$ran;
                     }

                     public function __destruct ()
                     {
                        $this->ran = true;
                        $this->Req->Header->append('X-Sub-Rearmed', '1');
                     }
                  };
                  $SubHdr = new class ($SubBomb) extends Header {
                     public function __construct (object $Bomb)
                     {
                        $this->fields = ['x-sub-bomb' => [$Bomb]];
                        $this->built = true;
                     }
                  };
                  $HeaderProp->setValue($R, $SubHdr);
                  unset($SubBomb, $SubHdr);

                  return $Res->send('R4-SUB');
               };
               $CR4Sub = $Open(12613);
               $rawSub4 = $subMode === 'hit'
                  ? $rawTplR4
                  : "GET /r4-sub-miss-{$short} HTTP/1.1\r\nHost: r4.test\r\n\r\n";
               $Decoder->decode($CR4Sub, $rawSub4, strlen($rawSub4));
               $len = null;
               $EncClass::encode($CR4Sub, $len);
               $secR44EncOk = $secR44EncOk
                  && $HeaderObjectsProp->getValue() === false
                  && $subDtorRan
                  && $PoolProp->getValue() === null;
            }

            // SEC-R4-5: head destructor inside $DrainHead writing non-head slots
            //   (Body->raw, Body->input, _fields, attributes, base, stream, Exchange::admit)
            //   detaches $Packages->decoded = null & wipes payload on unpinned deferred AND Site 3 pinned!
            $secR45Ok = true;
            foreach (['deferred', 'pinned'] as $dMode) {
               foreach (['body_raw', 'body_input', 'fields', 'attributes', 'base', 'stream', 'exchange'] as $dVec) {
                  $ClearPool();
                  $HeaderObjectsProp->setValue(null, false);
                  SAPI::$Handler = static function (Request $R, Response $Res) use ($dMode, $dVec, $ReqFieldsProp): Response {
                     if ($dMode === 'deferred') {
                        $Res->deferred = true;
                     }
                     else {
                        $R->pin();
                     }
                     $R->identity = new class ($R, $dVec, $ReqFieldsProp) {
                        // * Data
                        private Request $Req;
                        private string $vec;
                        private ReflectionProperty $FieldsProp;


                        public function __construct (Request $Req, string $vec, ReflectionProperty $FieldsProp)
                        {
                           $this->Req = $Req;
                           $this->vec = $vec;
                           $this->FieldsProp = $FieldsProp;
                        }

                        public function __destruct ()
                        {
                           if ($this->vec === 'body_raw') {
                              $this->Req->Body->raw = 'leaked-drain-raw';
                           }
                           else if ($this->vec === 'body_input') {
                              $this->Req->Body->input = 'leaked-drain-input';
                           }
                           else if ($this->vec === 'fields') {
                              $this->FieldsProp->setValue($this->Req, ['drain' => 'leak']);
                           }
                           else if ($this->vec === 'attributes') {
                              $this->Req->attributes['drain_leak'] = 1;
                           }
                           else if ($this->vec === 'base') {
                              $this->Req->base = '/drain-leak';
                           }
                           else if ($this->vec === 'stream') {
                              $this->Req->stream = 3;
                           }
                           else {
                              Exchange::admit($this->Req, new Exchange);
                           }
                        }
                     };

                     return $Res->send('R45');
                  };
                  $CR45 = $Open(12615);
                  $raw45 = "GET /r45-{$dMode}-{$dVec} HTTP/1.1\r\nHost: r4.test\r\nAuthorization: Bearer r45\r\n\r\n";
                  $Decoder->decode($CR45, $raw45, strlen($raw45));
                  $Live45 = HTTP_Server_CLI::$Request;
                  $len = null;
                  $EncClass::encode($CR45, $len);
                  $secR45Ok = $secR45Ok
                     && $CR45->decoded === null
                     && $Live45->Body->raw === ''
                     && $Live45->Body->input === null
                     && $ReqFieldsProp->getValue($Live45) === []
                     && ($dVec !== 'exchange' || Exchange::fetch($Live45) === null);
               }
            }

            $r4EncProofs[$short] = [
               'sec_r4_3_stream' => $secR43StreamOk,
               'sec_r4_3_scrub_pin' => $secR43ScrubPinOk,
               'sec_r4_4_subclass' => $secR44EncOk,
               'sec_r4_5_drain_non_head' => $secR45Ok,
            ];
         }

         // 10d) SEC-R4-4 direct: Header subclass with Header::$objects === false in
         //      Header::assume(), Request::reset(), and Request::assume()
         $HeaderObjectsProp->setValue(null, false);
         $subAssumeSawB = false;
         $SubHA = new class ($subAssumeSawB) extends Header {
            // * Data
            private bool $sawB;


            public function __construct (bool &$sawB)
            {
               $this->sawB = &$sawB;
               $this->fields = [
                  'x-sub' => [
                     new class ($this, $sawB) {
                        // * Data
                        private Header $Hdr;
                        private bool $sawB;


                        public function __construct (Header $Hdr, bool &$sawB)
                        {
                           $this->Hdr = $Hdr;
                           $this->sawB = &$sawB;
                        }

                        public function __destruct ()
                        {
                           if ($this->Hdr->get('Authorization') === 'Bearer sub-b') {
                              $this->sawB = true;
                           }
                        }
                     },
                  ],
               ];
               $this->built = true;
            }
         };
         $SubHB = new Header;
         $SubHB->define("Host: b.test\r\nAuthorization: Bearer sub-b\r\n");
         $SubHB->build();
         $SubHA->assume($SubHB);
         $secR44DirectOk = $HeaderObjectsProp->getValue() === false
            && $subAssumeSawB === false
            && $SubHA->get('Authorization') === 'Bearer sub-b';
         foreach (['reset', 'assume'] as $subOp) {
            $HeaderObjectsProp->setValue(null, false);
            $RSub = new Request;
            $subCleared = false;
            $SubHR = new class ($RSub, $subCleared) extends Header {
               public function __construct (Request $Req, bool &$cleared)
               {
                  $this->fields = [
                     'x-sub' => [
                        new class ($Req, $cleared) {
                           // * Data
                           private Request $Req;
                           private bool $cleared;


                           public function __construct (Request $Req, bool &$cleared)
                           {
                              $this->Req = $Req;
                              $this->cleared = &$cleared;
                           }

                           public function __destruct ()
                           {
                              $this->cleared = true;
                              $this->Req->attributes['sub_leak'] = 1;
                           }
                        },
                     ],
                  ];
                  $this->built = true;
               }
            };
            $HeaderProp->setValue($RSub, $SubHR);
            unset($SubHR);
            $subOp === 'reset' ? $RSub->reset() : $RSub->assume($TplB, $ConnB);
            $secR44DirectOk = $secR44DirectOk
               && $HeaderObjectsProp->getValue() === false
               && $subCleared
               && $RSub->attributes === [];
         }

         // 10e) SEC-R4-6: Request::shed() identity dtor reading $Request->username cannot resurrect AuthCredentials
         $RShedBasic = new Request;
         $RShedBasic->Header->define('Authorization: Basic ' . base64_encode('alice:secret-pw') . "\r\n");
         $RShedBasic->Header->build();
         $shedSawUser = '';
         $RShedBasic->identity = new class ($RShedBasic, $shedSawUser) {
            // * Data
            private Request $Req;
            private string $sawUser;


            public function __construct (Request $Req, string &$sawUser)
            {
               $this->Req = $Req;
               $this->sawUser = &$sawUser;
            }

            public function __destruct ()
            {
               $this->sawUser = $this->Req->username;
            }
         };
         $RShedBasic->shed();
         $secR46Ok = $shedSawUser === 'alice'
            && $AuthCredentialsProp->getValue($RShedBasic) === null
            && $AuthUserProp->getValue($RShedBasic) === ''
            && $AuthPasswordProp->getValue($RShedBasic) === '';

         // 10f) CORR-R4-2: fresh Header::define() + Header::adopt() preserves raw & length (PATCH BC)
         $HBc = new Header;
         $HBc->define("Host: bc.test\r\n");
         $HBc->adopt(['host' => 'bc.test']);
         $corrR42Ok = $HBc->raw === "Host: bc.test\r\n"
            && $HBc->length === 15
            && $HBc->get('Host') === 'bc.test';

         // 10g) CORR-R4-3: cold Decoder_::detach() with QuarantineExchange === null lazily initializes & quarantines
         $DecQExProp = new ReflectionProperty(Decoder_::class, 'QuarantineExchange');
         $DecDetachMethod = new ReflectionMethod(Decoder_::class, 'detach');
         $OldDecQEx = $DecQExProp->getValue();
         $DecQExProp->setValue(null, null);
         $qBeforeColdDec = count((array) $QuarantineProp->getValue());
         $RColdDec = new Request;
         $coldDecSteps = 0;
         /** @var null|Closure(Request): void $ArmColdDec */
         $ArmColdDec = null;
         $ArmColdDec = static function (Request $R) use (&$ArmColdDec, &$coldDecSteps, &$rearmArmed): void {
            $Tok = Cancellation::open($R);
            $Obj = new class ($R, $ArmColdDec, $coldDecSteps, $rearmArmed) {
               // * Data
               private Request $Req;
               private null|Closure $Arm;
               private int $steps;
               private bool $armed;


               public function __construct (Request $Req, null|Closure &$Arm, int &$steps, bool &$armed)
               {
                  $this->Req = $Req;
                  $this->Arm = &$Arm;
                  $this->steps = &$steps;
                  $this->armed = &$armed;
               }

               public function __destruct ()
               {
                  if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                     $this->steps++;
                     $Ex = new Exchange;
                     $Ex->observe(function (): void {
                        if ($this->armed && $this->steps < 24 && $this->Arm !== null) {
                           ($this->Arm)($this->Req);
                        }
                     });
                     Exchange::admit($this->Req, $Ex);
                  }
               }
            };
            $Tok->observe(static function () use ($Obj): void {
               $_ = $Obj;
            });
         };
         $ArmColdDec($RColdDec);
         $coldDecEsc = null;
         try {
            $DecDetachMethod->invoke(null, $RColdDec);
         }
         catch (Throwable $E) {
            $coldDecEsc = $E->getMessage();
         }
         $qAfterColdDec = count((array) $QuarantineProp->getValue());
         $corrR43Ok = $coldDecEsc === null
            && Exchange::fetch($RColdDec) === null
            && Cancellation::fetch($RColdDec) === null
            && $coldDecSteps >= 8
            && $qAfterColdDec > $qBeforeColdDec;
         if ($OldDecQEx !== null) {
            $DecQExProp->setValue(null, $OldDecQEx);
         }

         // 10h) TP-R4-1: zero PHP warnings/errors collected in Errors::$errors throughout 1.157
         $noNewErrorsOk = count((array) $ErrorsProp->getValue()) === $errorsBeforeCount;

         $expectedR4Enc = [
            'sec_r4_3_stream' => true,
            'sec_r4_3_scrub_pin' => true,
            'sec_r4_4_subclass' => true,
            'sec_r4_5_drain_non_head' => true,
         ];
         $r4Json = (string) json_encode([
            'sec_r4_1' => $secR41Ok,
            'sec_r4_2' => $secR42Ok,
            'encoders' => $r4EncProofs,
            'sec_r4_4_direct' => $secR44DirectOk,
            'sec_r4_6' => $secR46Ok,
            'corr_r4_2' => $corrR42Ok,
            'corr_r4_3' => $corrR43Ok,
            'no_new_errors' => $noNewErrorsOk,
         ]);
         yield new Assertion(
            description: 'Round 4 hardening (SEC-R4-1..6, CORR-R4-1..3, TP-R4-1): cookie-warm reset/assume convergence, decode/adopt pre-purge, immutable stream snapshot & scrub()-pin containment, Header subclass coverage, $DrainHead non-head scrub, shed() Basic resurrection clear, define()+adopt() BC, cold Decoder_::detach() lazy quarantine, and zero PHP warnings',
            fallback: "Round 4 hardening mismatch: {$r4Json}",
         )
            ->expect([
               'sec_r4_1' => $secR41Ok,
               'sec_r4_2' => $secR42Ok,
               'encoders' => $r4EncProofs,
               'sec_r4_4_direct' => $secR44DirectOk,
               'sec_r4_6' => $secR46Ok,
               'corr_r4_2' => $corrR42Ok,
               'corr_r4_3' => $corrR43Ok,
               'no_new_errors' => $noNewErrorsOk,
            ])
            ->to->be([
               'sec_r4_1' => true,
               'sec_r4_2' => [
                  'decode_adopt' => true,
                  'decode_cookies' => true,
                  'decode_subclass' => true,
                  'adopt_reused' => true,
               ],
               'encoders' => [
                  'Encoder_' => $expectedR4Enc,
                  'Encoder_Testing' => $expectedR4Enc,
               ],
               'sec_r4_4_direct' => true,
               'sec_r4_6' => true,
               'corr_r4_2' => true,
               'corr_r4_3' => true,
               'no_new_errors' => true,
            ])
            ->assert();

         // =====================================================================
         // 11) Round 5 Hardening Proofs: SEC-R5-1..5 & CORR-R5-1..4
         // =====================================================================
         $r5EncProofs = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $EncClass) {
            $short = basename(str_replace('\\', '/', $EncClass));
            Emitter::$Instance = new Emitter;
            SAPI::$Middlewares = new Middlewares;
            Throwables::$reporters = [static function (): void {}];
            Cache::flush();

            // 11a) SEC-R5-1 / CORR-R5-1 / CORR-R5-2:
            //   (1) Site 1 Received catch scrub/shed dtor calling $R->pin() refuses pool
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            Emitter::$Instance->listen(RequestEvents::Received, static function (Emission $Emission): void {
               /** @var Request $R */
               $R = $Emission->payload[0];
               $R->identity = new class ($R) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     $this->Req->pin();
                  }
               };

               throw new RuntimeException('sec-r5-1-s1-pin');
            });
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('ok');
            $CS1Pin5 = $Open(12701);
            $rawS1Pin5 = "GET /r5-s1-pin HTTP/1.1\r\nHost: r5.test\r\n\r\n";
            $Decoder->decode($CS1Pin5, $rawS1Pin5, strlen($rawS1Pin5));
            $len = null;
            $EncClass::encode($CS1Pin5, $len);
            $secR51S1PinOk = $CS1Pin5->decoded === null && $PoolProp->getValue() === null;

            //   (2) Cold $Scrub (Template === null) & $ScrubAll (Template !== null) with
            //       handler setting $R->stream = 1 (and Header::$objects === false, no other objects)
            Emitter::$Instance = new Emitter;
            $rawTplR5 = "GET /r5-tpl-{$short} HTTP/1.1\r\nHost: r5.test\r\n\r\n";
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res->send('R5-TPL');
            $CR5Prime = $Open(12702);
            $Decoder->decode($CR5Prime, $rawTplR5, strlen($rawTplR5));
            $len = null;
            $EncClass::encode($CR5Prime, $len);
            $Decoder->decode($CR5Prime, $rawTplR5, strlen($rawTplR5));
            $len = null;
            $EncClass::encode($CR5Prime, $len);

            $secR51StreamOk = true;
            foreach (['miss', 'hit'] as $m51) {
               $ClearPool();
               $HeaderObjectsProp->setValue(null, false);
               SAPI::$Handler = static function (Request $R, Response $Res): Response {
                  $R->stream = 1;

                  return $Res->send('R5-STRM');
               };
               $C51 = $Open(12703);
               $raw51 = $m51 === 'hit'
                  ? $rawTplR5
                  : "GET /r5-strm-miss-{$short} HTTP/1.1\r\nHost: r5.test\r\n\r\n";
               $Decoder->decode($C51, $raw51, strlen($raw51));
               $len = null;
               $EncClass::encode($C51, $len);
               $secR51StreamOk = $secR51StreamOk
                  && $HeaderObjectsProp->getValue() === false
                  && $PoolProp->getValue() === null;
            }

            // 11b) SEC-R5-3:
            //   (1) 2-stage $DrainHead re-pin (identity dtor -> _fields bomb calling pin() + Body->raw)
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ReqFieldsProp): Response {
               $Res->deferred = true;
               $R->identity = new class ($R, $ReqFieldsProp) {
                  // * Data
                  private Request $Req;
                  private ReflectionProperty $FieldsProp;


                  public function __construct (Request $Req, ReflectionProperty $FieldsProp)
                  {
                     $this->Req = $Req;
                     $this->FieldsProp = $FieldsProp;
                  }

                  public function __destruct ()
                  {
                     $this->FieldsProp->setValue($this->Req, [
                        's2' => new class ($this->Req) {
                           // * Data
                           private Request $Req;


                           public function __construct (Request $Req)
                           {
                              $this->Req = $Req;
                           }

                           public function __destruct ()
                           {
                              $this->Req->pin();
                              $this->Req->Body->raw = 'r53-s2-secret';
                           }
                        },
                     ]);
                  }
               };

               return $Res->send('R53');
            };
            $C53 = $Open(12704);
            $raw53 = "GET /r53-s2-pin HTTP/1.1\r\nHost: r5.test\r\nAuthorization: Bearer r53-tok\r\n\r\n";
            $Decoder->decode($C53, $raw53, strlen($raw53));
            $Live53 = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($C53, $len);
            $secR53TwoStageOk = $C53->decoded === null
               && $Live53->pinned === false
               && $Live53->Body->raw === ''
               && $ReqFieldsProp->getValue($Live53) === []
               && $Live53->Header->raw === '';

            //   (2) HTTP/2 ($isHTTP1 === false) deferred exit where scrub() dtor calls $R->pin()
            $ClearPool();
            $CH2Pin = $Open(12705);
            $H2Dec53 = new Decoder_HTTP2;
            $HPACK53 = new HPACK;
            $p53 = HTTP2::PREFACE . HTTP2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            $H2Dec53->decode($CH2Pin, $p53, strlen($p53));
            $H2Dec53->outbox = '';
            $h2Blk53 = $HPACK53->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':authority', 'h2.test'],
               [':path', '/r53-h2-pin'],
               ['authorization', 'Bearer h2-r53-secret'],
            ]);
            $h2Req53 = HTTP2Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $h2Blk53);
            $H2Dec53->decode($CH2Pin, $h2Req53, strlen($h2Req53));
            $H2Live53 = HTTP_Server_CLI::$Request;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ReqFieldsProp): Response {
               $Res->deferred = true;
               $ReqFieldsProp->setValue($R, [
                  'h2_pin' => new class ($R) {
                     // * Data
                     private Request $Req;


                     public function __construct (Request $Req)
                     {
                        $this->Req = $Req;
                     }

                     public function __destruct ()
                     {
                        $this->Req->pin();
                     }
                  },
               ]);

               return $Res->send('H2-R53');
            };
            $len = null;
            $EncClass::encode($CH2Pin, $len);
            $secR53H2PinOk = $H2Live53->pinned === false
               && $H2Live53->Header->get('Authorization') === null;

            // 11c) SEC-R5-4 / CORR-R5-4:
            //   (1) Unpinned deferred with Header::$objects === false & NO head objects, handler sets $R->stream = 1
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $Res->deferred = true;
               $R->stream = 1;

               return $Res->send('R54-S');
            };
            $C54S = $Open(12706);
            $raw54S = "GET /r54-stream HTTP/1.1\r\nHost: r5.test\r\n\r\n";
            $Decoder->decode($C54S, $raw54S, strlen($raw54S));
            $len = null;
            $EncClass::encode($C54S, $len);
            $secR54StreamOk = $HeaderObjectsProp->getValue() === false && $C54S->decoded === null;

            //   (2) Unpinned deferred with Header::$objects === false & NO head objects,
            //       scrub() dtor calls Exchange::admit() + mutates attributes/base
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ReqFieldsProp): Response {
               $Res->deferred = true;
               $ReqFieldsProp->setValue($R, [
                  'scrub_admit' => new class ($R) {
                     // * Data
                     private Request $Req;


                     public function __construct (Request $Req)
                     {
                        $this->Req = $Req;
                     }

                     public function __destruct ()
                     {
                        Exchange::admit($this->Req, new Exchange);
                        $this->Req->attributes['from_scrub'] = 1;
                        $this->Req->base = '/from-scrub';
                     }
                  },
               ]);

               return $Res->send('R54-A');
            };
            $C54A = $Open(12707);
            $raw54A = "GET /r54-scrub-admit HTTP/1.1\r\nHost: r5.test\r\n\r\n";
            $Decoder->decode($C54A, $raw54A, strlen($raw54A));
            $Live54A = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($C54A, $len);
            $secR54ScrubAdmitOk = $HeaderObjectsProp->getValue() === false
               && $C54A->decoded === null
               && Exchange::fetch($Live54A) === null;

            //   (3) Pinned sync exit with Template !== null where scrub() dtor writes Body->raw & _fields
            $ClearPool();
            $HeaderObjectsProp->setValue(null, false);
            SAPI::$Handler = static function (Request $R, Response $Res) use ($ReqFieldsProp): Response {
               $R->pin();
               $ReqFieldsProp->setValue($R, [
                  'tpl_pin' => new class ($R, $ReqFieldsProp) {
                     // * Data
                     private Request $Req;
                     private ReflectionProperty $FieldsProp;


                     public function __construct (Request $Req, ReflectionProperty $FieldsProp)
                     {
                        $this->Req = $Req;
                        $this->FieldsProp = $FieldsProp;
                     }

                     public function __destruct ()
                     {
                        $this->Req->Body->raw = 'r54-tpl-pin-body';
                        $this->FieldsProp->setValue($this->Req, ['k' => 'v']);
                     }
                  },
               ]);

               return $Res->send('R54-TPL');
            };
            $C54T = $Open(12708);
            $Decoder->decode($C54T, $rawTplR5, strlen($rawTplR5));
            $Live54T = HTTP_Server_CLI::$Request;
            $len = null;
            $EncClass::encode($C54T, $len);
            $secR54PinnedTplOk = $C54T->Template !== null
               && $C54T->decoded === null
               && $Live54T->Body->raw === ''
               && $ReqFieldsProp->getValue($Live54T) === [];

            $r5EncProofs[$short] = [
               'sec_r5_1_s1_pin' => $secR51S1PinOk,
               'sec_r5_1_stream' => $secR51StreamOk,
               'sec_r5_3_two_stage' => $secR53TwoStageOk,
               'sec_r5_3_h2_pin' => $secR53H2PinOk,
               'sec_r5_4_stream' => $secR54StreamOk,
               'sec_r5_4_scrub_admit' => $secR54ScrubAdmitOk,
               'sec_r5_4_pinned_tpl' => $secR54PinnedTplOk,
            ];
         }

         // 11d) SEC-R5-2: direct Request::decode() Incomplete -> Complete clears & drains Tenant A objects
         $HeaderObjectsProp->setValue(null, false);
         $R52 = new Request;
         $r52SawB = false;
         $R52->attributes['a'] = new class ($R52, $r52SawB) {
            // * Data
            private Request $Req;
            private bool $sawB;


            public function __construct (Request $Req, bool &$sawB)
            {
               $this->Req = $Req;
               $this->sawB = &$sawB;
            }

            public function __destruct ()
            {
               $this->Req->Header->adopt([
                  'x-s2' => [
                     new class ($this->Req, $this->sawB) {
                        // * Data
                        private Request $Req;
                        private bool $sawB;


                        public function __construct (Request $Req, bool &$sawB)
                        {
                           $this->Req = $Req;
                           $this->sawB = &$sawB;
                        }

                        public function __destruct ()
                        {
                           if ($this->Req->URI === '/r52-tenant-b' || $this->Req->Body->raw !== '') {
                              $this->sawB = true;
                           }
                           $this->Req->attributes['r52_rearmed'] = 1;
                        }
                     },
                  ],
               ]);
            }
         };
         $C52 = $Open(12710);
         $inc52 = "GET /r52-inc HTTP/1.1\r\nHost: r5.test\r\n";
         $st52Inc = $R52->decode($C52, $inc52, strlen($inc52));
         $full52 = "POST /r52-tenant-b HTTP/1.1\r\nHost: b.test\r\nContent-Length: 6\r\n\r\nsecret";
         $st52Full = $R52->decode($C52, $full52, strlen($full52));
         $secR52Ok = $st52Inc === States::Incomplete
            && $st52Full === States::Complete
            && $r52SawB === false
            && $R52->attributes === []
            && $R52->URI === '/r52-tenant-b'
            && $R52->Body->raw === 'secret';

         // 11e) CORR-R5-3: reused Header with built fields + Cookies preserves $raw/$length on define()+adopt()
         $H53 = new Header;
         $H53->define("Host: a.test\r\nCookie: sid=a\r\n");
         $H53->build();
         $r53RawSeen = 'unrun';
         $Jar53 = $H53->Cookies;
         @$Jar53->spy = new class ($H53, $r53RawSeen) {
            // * Data
            private Header $Hdr;
            private string $seen;


            public function __construct (Header $Hdr, string &$seen)
            {
               $this->Hdr = $Hdr;
               $this->seen = &$seen;
            }

            public function __destruct ()
            {
               $this->seen = $this->Hdr->raw;
            }
         };
         unset($Jar53);
         $H53->define("Host: b.test\r\n");
         $H53->adopt(['host' => 'b.test']);
         $corrR53Ok = $r53RawSeen === ''
            && $H53->raw === "Host: b.test\r\n"
            && $H53->length === 14
            && $H53->get('Host') === 'b.test';

         // 11f) SEC-R5-5: 2-stage Header->Bodies in Request::adopt() (Header::$objects === false)
         $HeaderObjectsProp->setValue(null, false);
         $R55 = new Request;
         $HB55 = new Bodies;
         @$HB55->s1 = new class ($R55) {
            // * Data
            private Request $Req;


            public function __construct (Request $Req)
            {
               $this->Req = $Req;
            }

            public function __destruct ()
            {
               $this->Req->attributes['s2'] = new class ($this->Req) {
                  // * Data
                  private Request $Req;


                  public function __construct (Request $Req)
                  {
                     $this->Req = $Req;
                  }

                  public function __destruct ()
                  {
                     $this->Req->Header->append('X-R55-Leak', 'evil');
                  }
               };
            }
         };
         $R55->Header->Bodies = $HB55;
         unset($HB55);
         $R55->adopt($Open(12711), 'GET', '/r55-b', ['host' => 'b.test'], '', 1);
         $secR55Ok = $R55->Header->get('X-R55-Leak') === null
            && $R55->Header->get('Host') === 'b.test'
            && $R55->Header->raw === ''
            && $R55->Header->length === 0;

         $noNewErrorsR5Ok = count((array) $ErrorsProp->getValue()) === $errorsBeforeCount;
         $expectedR5Enc = [
            'sec_r5_1_s1_pin' => true,
            'sec_r5_1_stream' => true,
            'sec_r5_3_two_stage' => true,
            'sec_r5_3_h2_pin' => true,
            'sec_r5_4_stream' => true,
            'sec_r5_4_scrub_admit' => true,
            'sec_r5_4_pinned_tpl' => true,
         ];
         $r5Json = (string) json_encode([
            'encoders' => $r5EncProofs,
            'sec_r5_2' => $secR52Ok,
            'corr_r5_3' => $corrR53Ok,
            'sec_r5_5' => $secR55Ok,
            'no_new_errors' => $noNewErrorsR5Ok,
         ]);
         yield new Assertion(
            description: 'Round 5 hardening (SEC-R5-1..5, CORR-R5-1..4): Site 1 forged-pin refusal, $Scrub/$ScrubAll stream guard, Request::clear() Incomplete->Complete drain, reused Header define()+adopt() BC, 2-stage $DrainHead + H2 scrub-pin convergence, pre-scrub Exchange/attributes & pinned Template payload sweep, and Request::adopt() 2-stage Header purge',
            fallback: "Round 5 hardening mismatch: {$r5Json}",
         )
            ->expect([
               'encoders' => $r5EncProofs,
               'sec_r5_2' => $secR52Ok,
               'corr_r5_3' => $corrR53Ok,
               'sec_r5_5' => $secR55Ok,
               'no_new_errors' => $noNewErrorsR5Ok,
            ])
            ->to->be([
               'encoders' => [
                  'Encoder_' => $expectedR5Enc,
                  'Encoder_Testing' => $expectedR5Enc,
               ],
               'sec_r5_2' => true,
               'corr_r5_3' => true,
               'sec_r5_5' => true,
               'no_new_errors' => true,
            ])
            ->assert();
      }
      finally {
         // ! TP-4 / TP-R2-5: disarm all destructor fixtures BEFORE restoring $Quarantine & WeakMaps
         $rearmArmed = false;
         U1157ChainThrowable::$armed = false;
         $QuarantineProp->setValue(null, $OldQuarantine);
         U1157Header::$Trap = null;

         Cache::flush();
         $PoolProp->setValue(null, $OldPool);
         $TaintedProp->setValue(null, $OldTainted);
         $SnapshotsProp->setValue(null, $OldOuterSnapshots);
         $OwnersProp->setValue(null, $OldOuterOwners);
         $ScopesProp->setValue(null, $OldOuterScopes);
         $ExchangeWatchedProp->setValue(null, $oldOuterExWatched);
         $CancellationWatchedProp->setValue(null, $oldOuterCanWatched);
         $OwnershipWatchedProp->setValue(null, $oldOuterOwnWatched);
         $ExchangeTrackedProp->setValue(null, $oldOuterExTracked);
         $CancellationTrackedProp->setValue(null, $oldOuterCanTracked);
         $OwnershipTrackedProp->setValue(null, $oldOuterOwnTracked);
         $HeaderObjectsProp->setValue(null, $oldHeaderObjects);
         $DeferralsProp->setValue(null, $oldDeferrals);
         $SharedWireProp->setValue(null, $oldSharedWire);
         $SharedWireStatusProp->setValue(null, $oldSharedWireStatus);
         $SharedWireHeaderProp->setValue(null, $oldSharedWireHeader);
         $SharedWireBodyProp->setValue(null, $oldSharedWireBody);
         $EncGuardedProp->setValue(null, $oldEncGuarded);
         $SapiKeyProp->setValue(null, $oldSapiKey);
         // ! Keep Request/Header/Body watched for subsequent tests in the same worker
         Exchange::watch(Request::class);
         Exchange::watch(Header::class);
         Exchange::watch(Body::class);
         Cancellation::watch(Request::class);
         Cancellation::watch(Header::class);
         Cancellation::watch(Body::class);
         Ownership::watch(Request::class);
         Ownership::watch(Header::class);
         Ownership::watch(Body::class);

         Catcher::$Environment = $OldCatcher;
         Throwables::$reporters = $OldReporters;
         SessionHandler::$instance = $OldSessionHandler;
         HTTP_Server_CLI::$enableHTTP2 = $oldEnableH2;
         HTTP_Server_CLI::$protocols = $oldProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         SAPI::$Environment = $OldEnvironment;
         if ($OldEmitter !== null) {
            Emitter::$Instance = $OldEmitter;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         $TestSelect->destroy();
         $SupervisedProp->setValue(null, $OldSupervised);
         $LingeringProp->setValue(null, $OldLingering);
         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
         $ConnBucketsProp->setValue(null, $OldConnBuckets);
         $ConnHeapProp->setValue(null, $OldConnHeap);
         $ConnQueuedProp->setValue(null, $OldConnQueued);
         $ConnMinDueProp->setValue(null, $oldConnMinDue);
         $ConnExpiringProp->setValue(null, $OldConnExpiring);
         $PkgActiveProp->setValue(null, $OldPkgActive);
         $PkgExpiringProp->setValue(null, $OldPkgExpiring);
         TCP_Server_CLI::$Decoder = $OldTcpDecoder;
         TCP_Server_CLI::$Encoder = $OldTcpEncoder;
         TCP_Server_CLI::$Application = $OldTcpApplication;
         Connections::$Connections = $OldConnectionsList;
         Connections::$ipConnections = $OldIpConnections;
         if ($OldTerminal !== null) {
            Terminal::$Terminal = $OldTerminal;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         else {
            TCP_Server_CLI::$Event = new Select($TestConnections);
         }
         gc_collect_cycles();
      }
   }),
);
