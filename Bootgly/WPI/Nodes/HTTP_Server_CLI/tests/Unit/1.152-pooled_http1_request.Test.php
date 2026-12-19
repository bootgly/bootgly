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
use function class_exists;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function is_resource;
use function json_encode;
use function microtime;
use function restore_error_handler;
use function set_error_handler;
use function spl_object_id;
use function str_contains;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use Closure;
use Generator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use WeakMap;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame as HTTP2Frame;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream as H2Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handling as SessionHandling;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Io\Poll\Context as PollContext;


/**
 * Phase 2A Lever 4 — 1-slot worker-pooled HTTP/1.1 `Request` & Round 1 hardening:
 * - Sync normal, L1 shared-cache borrow (`TP-2`), and L0 route-cache replay
 *   recycle the exact `Request` into `Decoder_::$Pool` and clear `$Package->decoded`.
 * - `SEC-2` + `CC-6`: parking into `$Pool` scrubs EVERY per-request, session,
 *   credential, header, and peer/head property IMMEDIATELY (even when
 *   `$Packages->Template !== null` skips `shed()`).
 * - `SEC-1`: deferred exits NEVER pool `$Request` — a suspended 1-arg deferral
 *   capturing `use ($Request)` stays isolated from concurrent Tenant B even
 *   when `RequestEvents::Received` is observed.
 * - `PERF-2` + `TP-2`: `States::Rejected` (malformed head, `$allowedHosts`
 *   400) and `Received` HTTP/1 listener refusal (`500`/`503`) clear and recycle
 *   `$Request` back into `$Pool`; `Header::clear()` resets `$built = false`.
 * - `TP-4`: `Body->waiting` (Content-Length + `Transfer-Encoding: chunked`)
 *   survives an intervening request, completes on read #2, and pools afterward;
 *   `Encoder_Testing` mirrors sync/replay/deferred/`Received`-refusal parity.
 * - `CC-5`: `h2c` preface switch with a dirty/populated `$Pool` scrubs and
 *   recycles that exact `Request` with zero residual fields.
 * - `CC-3`: rebinding `$ConnA->Connection = $ConnB` flips `TCPPackages::$rebound`
 *   and is honored across `Decoder_`, `Frame::resolve()`, `Request::decode()`,
 *   and `Request::adopt()`.
 * - Strict SemVer PATCH BC: every new symbol across all touched HTTP classes is
 *   strictly `private`.
 */
return new Test(
   description: 'Phase 2A Lever 4: pooled HTTP/1.1 Request isolation (SEC-1/SEC-2), L1/chunked/waiting/reject/h2c/Testing parity, peer rebinding (CC-3), and PATCH BC',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldProduction = SAPI::$production;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldWpiRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldWpiRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWpiResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWpiServer = isSet($WPI->Server) ? $WPI->Server : null;
      $oldEnableH2 = HTTP_Server_CLI::$enableHTTP2;
      $oldProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $OldSessionHandler = SessionHandler::$instance;
      $OldReporters = Throwables::$reporters;
      $gcWasEnabled = gc_enabled();

      $SweeperProp = new ReflectionProperty(Connections::class, 'Sweeper');
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $ReboundProp = new ReflectionProperty(TCPPackages::class, 'rebound');
      $PoolProp = new ReflectionProperty(Decoder_::class, 'Pool');
      $TaintedProp = new ReflectionProperty(Decoder_::class, 'Tainted');
      $OwnershipScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $SessionProp = new ReflectionProperty(Request::class, 'Session');
      $FilesProp = new ReflectionProperty(Request::class, '_files');
      $BodiesProp = new ReflectionProperty(Request::class, 'Bodies');
      $CancelProp = new ReflectionProperty(Request::class, 'Cancellation');
      $PeerProp = new ReflectionProperty(Request::class, 'peer');
      $URIProp = new ReflectionProperty(Request::class, 'URI');
      $HeaderBuiltProp = new ReflectionProperty(Header::class, 'built');
      $ResponsePkgProp = new ReflectionProperty(Response::class, 'Package');
      $ResponsePoolProp = new ReflectionProperty(Response::class, 'Pool');
      $ResponseDeferralsProp = new ReflectionProperty(Response::class, 'deferrals');
      $EncoderGuardedProp = new ReflectionProperty(Encoder_::class, 'guarded');
      $EncoderDeferralsProp = new ReflectionProperty(Encoder_::class, 'deferrals');
      $EncoderTestingDeferralsProp = new ReflectionProperty(Encoder_Testing::class, 'deferrals');
      $SapiKeyProp = new ReflectionProperty(SAPI::class, 'key');
      $SharedWireProp = new ReflectionProperty(Response::class, 'sharedWire');
      $SharedWireStatusProp = new ReflectionProperty(Response::class, 'sharedWireStatus');
      $SharedWireHeaderProp = new ReflectionProperty(Response::class, 'sharedWireHeader');
      $SharedWireBodyProp = new ReflectionProperty(Response::class, 'sharedWireBody');
      $H2BoundProp = new ReflectionProperty(Decoder_HTTP2::class, 'bound');
      $LangContextsProp = new ReflectionProperty(Language::class, 'Contexts');
      $SelectReapMethod = new ReflectionMethod(Select::class, 'reap');

      $OldSweeper = $SweeperProp->getValue(null);
      $oldSweep = $SweepProp->getValue(null);
      $oldRebound = $ReboundProp->getValue(null);
      $savedPool = $PoolProp->getValue(null);
      $savedTainted = $TaintedProp->getValue(null);
      $OldOwnershipScopes = $OwnershipScopesProp->getValue(null);
      $OldResponsePool = $ResponsePoolProp->getValue(null);
      $oldResponseDeferrals = $ResponseDeferralsProp->getValue(null);
      $oldEncoderGuarded = $EncoderGuardedProp->getValue(null);
      $oldEncoderDeferrals = $EncoderDeferralsProp->getValue(null);
      $oldEncoderTestingDeferrals = $EncoderTestingDeferralsProp->getValue(null);
      $oldSapiKey = $SapiKeyProp->getValue(null);
      $oldSharedWire = $SharedWireProp->getValue(null);
      $oldSharedWireStatus = $SharedWireStatusProp->getValue(null);
      $oldSharedWireHeader = $SharedWireHeaderProp->getValue(null);
      $oldSharedWireBody = $SharedWireBodyProp->getValue(null);
      $oldH2Bound = $H2BoundProp->getValue(null);
      $OldLangContexts = $LangContextsProp->getValue(null);

      $Sockets = [];
      $Live = [];
      $Peers = [];
      $Select = null;
      $ExtraLoops = [];
      $Listeners = [];
      $LateFilesListener = null;
      $UpgradedPeer = null;
      $failSessionSave = false;
      $unbindH2 = Closure::bind(static function (): void {
         $false = false;
         Decoder_HTTP2::$rebound = &$false;
         Decoder_HTTP2::$bound = false;
      }, null, Decoder_HTTP2::class);
      $bindH2 = Closure::bind(static function (): void {
         Decoder_HTTP2::bind();
      }, null, Decoder_HTTP2::class);

      $open = static function (string $IP, int $port, bool $encrypted = false) use (&$Sockets, &$Live, &$Peers): Connection {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open UNIX socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         $Conn = new Connection($Pair[0], $IP, $port, 0, false);
         $Conn->encrypted = $encrypted;
         $Live[] = $Conn;
         $Peers[spl_object_id($Conn)] = $Pair[1];

         return $Conn;
      };

      $assertPoolClean = static function (mixed $Pooled) use ($SessionProp, $FilesProp, $BodiesProp, $CancelProp): bool {
         return $Pooled instanceof Request
            && $Pooled->Header->fields === []
            && $Pooled->Header->raw === ''
            && $Pooled->Header->get('Host') === null
            && $Pooled->Header->get('X-Poison') === null
            && $Pooled->URI === ''
            && $Pooled->Body->raw === ''
            && $Pooled->attributes === []
            && isSet($Pooled->leakedTag) === false
            && $SessionProp->getRawValue($Pooled) === null
            && $Pooled->sessioned === false
            && $FilesProp->getValue($Pooled) === []
            && $Pooled->hasFiles === false
            && $BodiesProp->getValue($Pooled) === null
            && $CancelProp->getValue($Pooled) === null
            && $Pooled->username === ''
            && $Pooled->password === ''
            && $Pooled->token === ''
            && $Pooled->identity === null
            && $Pooled->claims === []
            && $Pooled->tokenHeaders === []
            && $Pooled->base === ''
            && $Pooled->address === ''
            && $Pooled->peer === ''
            && $Pooled->port === 0
            && $Pooled->scheme === ''
            && $Pooled->method === ''
            && $Pooled->protocol === ''
            && $Pooled->closeConnection === false
            && Exchange::fetch($Pooled) === null;
      };

      try {
         Cache::flush();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Decoders = [];
         $Server = new HTTP_Server_CLI;
         $Collection = new Connections($Server);
         $Select = new Select($Collection);
         TCP_Server_CLI::$Event = $Select;
         $Decoder = new Decoder_;
         TCP_Server_CLI::$Decoder = $Decoder;
         TCP_Server_CLI::$Encoder = new Encoder_;

         $Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         HTTP_Server_CLI::$Router = $Router;
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Router = $Router;
         $WPI->Response = HTTP_Server_CLI::$Response;

         $PoolProp->setValue(null, null);
         $TaintedProp->setValue(null, null);
         $ResponsePoolProp->setValue(null, []);

         $UpgradeSentinel = new stdClass;
         $UpgradedPeer = null;
         $UpgradeProtocol = new class ($UpgradeSentinel, $UpgradedPeer) implements Protocol {
            private object $Session;
            private null|Connection $Peer;

            public function __construct (object $Session, null|Connection &$Peer)
            {
               $this->Session = $Session;
               $this->Peer = &$Peer;
            }
            /** @param array<string, mixed> $fields */
            public function negotiate (Request $Request, array &$fields): int
            {
               $fields = ['accept' => 'ok'];

               return 101;
            }
            /** @param array<string, mixed> $fields */
            public function upgrade (
               Connection $Connection,
               Request $Request,
               #[SensitiveParameter] array $fields,
               #[SensitiveParameter] string $extra
            ): void
            {
               $this->Peer = $Connection;
               $Connection->decoded = $this->Session;
            }
         };

         $GatePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($GatePair === false) {
            throw new RuntimeException('Could not open deferral gate socket pair.');
         }
         stream_set_blocking($GatePair[0], false);
         stream_set_blocking($GatePair[1], false);
         $Sockets[] = $GatePair[0];
         $Sockets[] = $GatePair[1];
         [$GateRead, $GateWrite] = $GatePair;

         $fiberObserved = null;
         $lastBodyInfo = null;
         $r2Sec1Finally = null;
         $cachedHandlerHits = 0;
         $rebindWorkTargetA = null;
         $rebindWorkTargetB = null;
         $r3Leaked = [];
         $r3Trace = [];
         $r3PoisonedBy = null;
         $r3VictimBody = '';
         $r3VictimAuth = null;
         $r3VictimPeer = null;
         $r3AttackerPeer = null;
         $r3AttackerPayload = '';
         $r3ActiveLoop = null;
         $r3V1GateRead = null;
         $r3V1GateWrite = null;
         $r3V2DeferReq = null;
         $r3V2PingReq = null;
         $failSessionSave = false;
         Throwables::$reporters = [static function (): void {}];
         SessionHandler::$instance = new class ($failSessionSave) implements SessionHandling {
            private bool $fail;

            public function __construct (bool &$fail)
            {
               $this->fail = &$fail;
            }
            public function read (string $sessionId): string|false
            {
               return false;
            }
            public function write (string $sessionId, string $sessionData): bool
            {
               if ($this->fail) {
                  throw new RuntimeException('r2-sec-1-session-save-failed');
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

         SAPI::$Handler = static function (Request $Req, Response $Res, Router $R) use (
            $UpgradeProtocol,
            $GateRead,
            $GateWrite,
            $Select,
            &$fiberObserved,
            &$lastBodyInfo,
            &$r2Sec1Finally,
            &$cachedHandlerHits,
            &$rebindWorkTargetA,
            &$rebindWorkTargetB,
            &$r3Leaked,
            &$r3Trace,
            &$r3PoisonedBy,
            &$r3VictimBody,
            &$r3VictimAuth,
            &$r3VictimPeer,
            &$r3AttackerPeer,
            &$r3AttackerPayload,
            &$r3ActiveLoop,
            &$r3V1GateRead,
            &$r3V1GateWrite,
            &$r3V2DeferReq,
            &$r3V2PingReq,
         ): Generator {
            yield $R->route('/p2a-sync', static function (Request $Req, Response $Res): Response {
               return $Res(body: "sync:{$Req->address}");
            }, 'GET');
            yield $R->route('/p2a-cached', static function (Request $Req, Response $Res) use (&$cachedHandlerHits): Response {
               $cachedHandlerHits++;
               $Res->cache = 60;

               return $Res(body: 'cached-2a');
            }, 'GET');
            yield $R->route('/p2a-poison', static function (Request $Req, Response $Res): Response {
               $Req->leakedTag = 'tenant-a-secret';
               $Req->Header->append('X-Poison', 'secret-header');
               $Req->Body->raw = 'secret-body';
               $Req->files = ['upload' => ['tmp_name' => '']];
               $Req->username = 'alice';
               $Req->password = 'pw';
               $Req->token = 'tok-a';
               $Req->identity = 'id-a';
               $Req->claims = ['role' => 'admin'];
               $Req->tokenHeaders = ['alg' => 'HS256'];
               $Req->base = '/leaked';
               $_ = $Req->Session;

               return $Res(body: 'poisoned');
            }, 'GET');
            yield $R->route('/p2a-body', static function (Request $Req, Response $Res) use (&$lastBodyInfo): Response {
               $Req->leakedTag = 'tenant-b-body-attr';
               $lastBodyInfo = ['body' => $Req->Body->raw, 'address' => $Req->address];

               return $Res(body: "body:{$Req->Body->raw}");
            }, 'POST');
            yield $R->route('/p2a-defer-suspend', static function (Request $Req, Response $Res) use ($GateRead, $Select, &$fiberObserved): Response {
               return $Res->defer(static function (Response $D) use ($Req, $GateRead, $Select, &$fiberObserved): void {
                  $D->wait(Readiness::read($GateRead, microtime(true) + 5.0));
                  $fiberObserved = [
                     'host' => $Req->Header->get('Host'),
                     'tenantB' => $Req->Header->get('X-Tenant-B'),
                     'address' => $Req->address,
                     'uri' => $Req->URI,
                     'body' => $Req->Body->raw,
                  ];
                  $Req->leakedTag = 'mutated-by-tenant-a';
                  $D(code: 200, body: 'deferred-suspended-ok');
                  $Select->loop = false;
               });
            }, 'GET');
            yield $R->route('/p2a-defer-session-fail', static function (Request $Req, Response $Res) use ($GateRead, &$r2Sec1Finally): Response {
               $Req->Session?->set('tenant', 'a');

               return $Res->defer(static function (Response $D) use ($Req, $GateRead, &$r2Sec1Finally): void {
                  try {
                     $D->wait(Readiness::read($GateRead, microtime(true) + 5.0));
                  }
                  finally {
                     $r2Sec1Finally = [
                        'host' => $Req->Header->get('Host'),
                        'tenantB' => $Req->Header->get('X-Tenant-B'),
                        'body' => $Req->Body->raw,
                        'tag' => $Req->leakedTag ?? null,
                        'uri' => $Req->URI,
                        'address' => $Req->address,
                     ];
                  }
               });
            }, 'GET');
            yield $R->route('/p2a-defer-inline', static function (Request $Req, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  $D(code: 200, body: 'deferred-inline-ok');
               });
            }, 'GET');
            yield $R->route('/p2a-defer-inline-session-fail', static function (Request $Req, Response $Res): Response {
               $Deferred = $Res->defer(static function (Response $D): void {
                  $D(code: 200, body: 'deferred-inline-session-ok');
               });
               $Req->Session?->set('tenant', 'after-inline-defer');

               return $Deferred;
            }, 'GET');
            yield $R->route('/p2a-defer-rebind', static function (Request $Req, Response $Res) use (&$rebindWorkTargetA, &$rebindWorkTargetB): Response {
               return $Res->defer(static function (Response $D) use (&$rebindWorkTargetA, &$rebindWorkTargetB): void {
                  if ($rebindWorkTargetA instanceof Connection && $rebindWorkTargetB instanceof Connection) {
                     $rebindWorkTargetA->Connection = $rebindWorkTargetB;
                  }
                  $D(code: 200, body: 'rebound-deferred-ok');
               });
            }, 'GET');
            yield $R->route('/p2a-defer-rebind-throw', static function (Request $Req, Response $Res) use (&$rebindWorkTargetA, &$rebindWorkTargetB): Response {
               return $Res->defer(static function (Response $D) use (&$rebindWorkTargetA, &$rebindWorkTargetB): void {
                  if ($rebindWorkTargetA instanceof Connection && $rebindWorkTargetB instanceof Connection) {
                     $rebindWorkTargetA->Connection = $rebindWorkTargetB;
                  }
                  throw new RuntimeException('rebound-deferred-err');
               });
            }, 'GET');
            yield $R->route('/p2a-pin', static function (Request $Req, Response $Res): Response {
               $Req->pin();

               return $Res(body: 'pinned-2a');
            }, 'GET');
            yield $R->route('/p2a-upgrade', static function (Request $Req, Response $Res) use ($UpgradeProtocol): Response {
               return $Res->upgrade($UpgradeProtocol);
            }, 'GET');
            yield $R->route('/p2a-r3-attacker-defer', static function (Request $Req, Response $Res) use (
               $GateRead,
               &$r3V1GateRead,
               &$r3Leaked,
               &$r3Trace,
               &$r3VictimPeer,
            ): Response {
               $r3Trace[] = 'attacker-defer';
               $Req->Session?->set('tenant', 'attacker');
               $V1Read = is_resource($r3V1GateRead) ? $r3V1GateRead : $GateRead;

               return $Res->defer(static function (Response $D) use (
                  $Req,
                  $V1Read,
                  &$r3Leaked,
                  &$r3Trace,
                  &$r3VictimPeer,
               ): void {
                  try {
                     $D->wait(Readiness::read($V1Read, microtime(true) + 5.0));
                  }
                  finally {
                     $r3Trace[] = 'attacker-finally';
                     $auth = $Req->Header->get('Authorization');
                     $body = $Req->Body->raw;
                     $peer = $Req->peer;
                     if ($auth !== null || $body !== '' || ($peer !== '' && $peer !== '10.11.0.1')) {
                        $r3Leaked[] = ['auth' => $auth, 'body' => $body, 'peer' => $peer];
                     }
                     $Req->leakedTag = 'attacker-poison';
                     if (is_resource($r3VictimPeer)) {
                        @fwrite($r3VictimPeer, '-12345');
                     }
                  }
               });
            }, 'GET');
            yield $R->route('/p2a-r3-ping', static function (Request $Req, Response $Res) use (&$r3Trace): Response {
               $who = $Req->queries['who'] ?? 'ping';
               $r3Trace[] = "{$who}-ping";

               return $Res(body: "pong:{$who}");
            }, 'GET');
            yield $R->route('/p2a-r3-victim-slow', static function (Request $Req, Response $Res) use (
               $GateRead,
               $GateWrite,
               &$r3V1GateRead,
               &$r3V1GateWrite,
               &$r3Trace,
               &$r3AttackerPeer,
               &$r3AttackerPayload,
            ): Response {
               $r3Trace[] = 'victim-slow';
               $V1Read = is_resource($r3V1GateRead) ? $r3V1GateRead : $GateRead;
               $V1Write = is_resource($r3V1GateWrite) ? $r3V1GateWrite : $GateWrite;

               $Deferred = $Res->defer(static function (Response $D) use ($V1Read, &$r3Trace): void {
                  $D->wait(Readiness::read($V1Read, microtime(true) + 5.0));
                  @fread($V1Read, 64);
                  $r3Trace[] = 'victim-slow-done';
                  $D(code: 200, body: 'victim-slow');
               });
               if (is_resource($r3AttackerPeer) && $r3AttackerPayload !== '') {
                  @fwrite($r3AttackerPeer, $r3AttackerPayload);
                  $r3AttackerPayload = '';
                  @fwrite($V1Write, 'w');
               }

               return $Deferred;
            }, 'GET');
            yield $R->route('/p2a-r3-victim-secret', static function (Request $Req, Response $Res) use (
               &$r3Trace,
               &$r3PoisonedBy,
               &$r3VictimBody,
               &$r3VictimAuth,
               &$r3ActiveLoop,
            ): Response {
               $r3Trace[] = 'victim-secret';
               $r3PoisonedBy = $Req->leakedTag ?? null;
               $r3VictimBody = $Req->Body->raw;
               $r3VictimAuth = $Req->Header->get('Authorization');
               if ($r3ActiveLoop !== null) {
                  $r3ActiveLoop->loop = false;
               }

               return $Res(body: 'victim-secret-ok');
            }, 'POST');
            yield $R->route('/p2a-r3-v2-defer', static function (Request $Req, Response $Res) use (
               $GateRead,
               &$r3V2DeferReq,
            ): Response {
               $r3V2DeferReq = $Req;

               return $Res->defer(static function (Response $D) use ($Req, $GateRead): void {
                  $D->wait(Readiness::read($GateRead, microtime(true) + 5.0));
                  $D(code: 200, body: "v2-deferred:{$Req->URI}");
               });
            }, 'GET');
            yield $R->route('/p2a-r3-v2-ping', static function (Request $Req, Response $Res) use (
               &$r3V2PingReq,
               &$r3ActiveLoop,
            ): Response {
               $r3V2PingReq = $Req;
               if ($r3ActiveLoop !== null) {
                  $r3ActiveLoop->loop = false;
               }

               return $Res(body: 'v2-ping-ok');
            }, 'GET');
            yield $R->route('/p2a-pin-defer-session-fail', static function (Request $Req, Response $Res) use ($GateRead): Response {
               $Req->pin();
               $Req->Session?->set('tenant', 'pinned');

               return $Res->defer(static function (Response $D) use ($Req, $GateRead): void {
                  $D->wait(Readiness::read($GateRead, microtime(true) + 5.0));
                  $D(code: 200, body: "pinned-deferred:{$Req->URI}");
               });
            }, 'GET');
         };

         // # 1) Sync normal + L1 shared-cache pool borrow (TP-2) + L0 route-cache replay
         $ConnA = $open('10.1.0.1', 40001, false);
         $syncReq = "GET /p2a-sync?q=1 HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnA, $syncReq, strlen($syncReq));
         $ReqA = $ConnA->decoded;
         $idA = $ReqA instanceof Request ? spl_object_id($ReqA) : 0;
         $len = null;
         $wireSync = Encoder_::encode($ConnA, $len);

         $syncPooled = $ReqA instanceof Request
            && $ConnA->decoded === null
            && $PoolProp->getValue(null) === $ReqA
            && str_contains($wireSync, 'sync:10.1.0.1');

         // Populate L1 + route cache on $ConnB
         $ConnB = $open('10.2.0.2', 40002, false);
         $cacheReq = "GET /p2a-cached HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnB, $cacheReq, strlen($cacheReq));
         $reusedOnB = $ConnB->decoded instanceof Request && spl_object_id($ConnB->decoded) === $idA;
         $len = null;
         Encoder_::encode($ConnB, $len);

         // TP-2: distinct fresh connection ($ConnB2, Template === null) hits L1 shared cache & borrows $idA
         $ConnB2 = $open('10.2.0.3', 40003, false);
         $b2FreshBefore = $ConnB2->Template === null;
         $Decoder->decode($ConnB2, $cacheReq, strlen($cacheReq));
         $l1Borrowed = $b2FreshBefore
            && $ConnB2->Template !== null
            && $ConnB2->decoded instanceof Request
            && spl_object_id($ConnB2->decoded) === $idA;
         $len = null;
         $wireL1Replay = Encoder_::encode($ConnB2, $len);
         $l1ReplayPooled = $l1Borrowed
            && $ConnB2->decoded === null
            && $PoolProp->getValue(null) instanceof Request
            && spl_object_id($PoolProp->getValue(null)) === $idA
            && $cachedHandlerHits === 1
            && $assertPoolClean($PoolProp->getValue(null))
            && str_contains($wireL1Replay, 'cached-2a');

         // L0 hit on $ConnB (Template !== null) also borrows $idA & replays without invoking handler
         $Decoder->decode($ConnB, $cacheReq, strlen($cacheReq));
         $l0Borrowed = $ConnB->decoded instanceof Request && spl_object_id($ConnB->decoded) === $idA;
         $len = null;
         $wireL0Replay = Encoder_::encode($ConnB, $len);
         $l0ReplayPooled = $l0Borrowed
            && $ConnB->decoded === null
            && $PoolProp->getValue(null) instanceof Request
            && spl_object_id($PoolProp->getValue(null)) === $idA
            && $cachedHandlerHits === 1
            && $assertPoolClean($PoolProp->getValue(null))
            && str_contains($wireL0Replay, 'cached-2a');

         yield new Assertion(
            description: 'Sync normal, L1 shared-cache borrow on a fresh connection, and L0 route-cache replay recycle the exact clean Request into Decoder_::$Pool'
         )
            ->expect([$syncPooled, $reusedOnB, $l1ReplayPooled, $l0ReplayPooled])
            ->to->be([true, true, true, true])
            ->assert();

         // # 2) SEC-2 + CC-6 + TP-R2-3 + R2-SEC-5 #1 + TP-R3-2 immediate scrub at pool park (both Template === null -> $Scrub and Template !== null -> $ScrubAll) + Incomplete + Rejected (PERF-2) + malformed inline chunked + allowedHosts + Header::clear()
         $LateFilesListener = static function (Emission $Emission) use ($BodiesProp, $CancelProp): void {
            /** @var Request $Req */
            $Req = $Emission->payload[0];
            $Req->files = ['handled_late' => ['tmp_name' => '']];
            $BodiesProp->setValue($Req, new Bodies);
            $CancelProp->setValue($Req, new Cancellation);
            $Req->closeConnection = true;
         };
         Emitter::$Instance->listen(RequestEvents::Handled, $LateFilesListener);
         $ConnPoisonNoTpl = $open('10.9.0.10', 49010, true);
         $poisonNoTplReq = "GET /p2a-poison?nocache=1 HTTP/1.1\r\nHost: tenant-a.test\r\n\r\n";
         $Decoder->decode($ConnPoisonNoTpl, $poisonNoTplReq, strlen($poisonNoTplReq));
         $len = null;
         Encoder_::encode($ConnPoisonNoTpl, $len);
         $parkedCleanNoTpl = $ConnPoisonNoTpl->Template === null
            && $ConnPoisonNoTpl->decoded === null
            && $assertPoolClean($PoolProp->getValue(null));

         $ConnPoison = $open('10.9.0.1', 49001, true);
         $poisonReq = "GET /p2a-poison HTTP/1.1\r\nHost: tenant-a.test\r\n\r\n";
         // Two decodes install L0 Template on $ConnPoison so Encoder_ takes the Template !== null ($ScrubAll) branch!
         $Decoder->decode($ConnPoison, $poisonReq, strlen($poisonReq));
         $len = null;
         Encoder_::encode($ConnPoison, $len);
         $Decoder->decode($ConnPoison, $poisonReq, strlen($poisonReq));
         $len = null;
         Encoder_::encode($ConnPoison, $len);
         Emitter::$Instance->forget(RequestEvents::Handled, $LateFilesListener);

         $Pooled = $PoolProp->getValue(null);
         $pooledId = $Pooled instanceof Request ? spl_object_id($Pooled) : -1;
         // SEC-2 + CC-6 + R2-SEC-5 #1: ZERO Tenant A state may rest in $Pool immediately after encode()!
         $parkedClean = $parkedCleanNoTpl
            && $ConnPoison->Template !== null
            && $ConnPoison->decoded === null
            && $assertPoolClean($Pooled);

         // Incomplete head on Connection C borrows exact pooled Request and stays exclusively owned
         $ConnInc = $open('10.9.0.2', 49002, false);
         $partial = "GET /incomplete-2a HTTP/1.1\r\nHost: tenant-b";
         $stateInc = $Decoder->decode($ConnInc, $partial, strlen($partial));
         $IncReq = $ConnInc->decoded;
         $incClean = $stateInc === States::Incomplete
            && $IncReq instanceof Request
            && spl_object_id($IncReq) === $pooledId
            && $PoolProp->getValue(null) === null
            && $IncReq->Header->fields === []
            && $IncReq->address === ''
            && $IncReq->URI === '';

         // Concurrent Connection D while $Pool is checked out allocates distinct Request without aliasing
         $ConnConcurrent = $open('10.9.0.3', 49003, false);
         $concReq = "GET /p2a-sync?q=concurrent HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnConcurrent, $concReq, strlen($concReq));
         $ConcReq = $ConnConcurrent->decoded;
         $concId = $ConcReq instanceof Request ? spl_object_id($ConcReq) : -2;
         $noAliasing = $ConcReq instanceof Request
            && $concId !== $pooledId
            && $ConnInc->decoded === $IncReq;
         $len = null;
         Encoder_::encode($ConnConcurrent, $len);

         // PERF-2: Rejected malformed head clears & recycles Request back into $Pool
         $ConnRej = $open('10.9.0.4', 49004, false);
         $bad = "BADREQUEST\r\n\r\n";
         $stateRej = $Decoder->decode($ConnRej, $bad, strlen($bad));
         $RejPooled = $PoolProp->getValue(null);
         $rejRecycled = $stateRej === States::Rejected
            && $ConnRej->decoded === null
            && $RejPooled instanceof Request
            && spl_object_id($RejPooled) === $concId
            && $RejPooled->Header->fields === []
            && $RejPooled->address === ''
            && $RejPooled->URI === '';

         // TP-2: $allowedHosts 400 rejection runs Request::clear() and recycles cleanly to $Pool
         Request::$allowedHosts = ['allowed.test'];
         $ConnHost = $open('10.9.0.5', 49005, false);
         $badHost = "GET /p2a-sync?q=host HTTP/1.1\r\nHost: evil.test\r\n\r\n";
         $stateHost = $Decoder->decode($ConnHost, $badHost, strlen($badHost));
         Request::$allowedHosts = $oldAllowedHosts;
         $HostPooled = $PoolProp->getValue(null);
         $hostRecycled = $stateHost === States::Rejected
            && $ConnHost->decoded === null
            && $HostPooled instanceof Request
            && spl_object_id($HostPooled) === $concId
            && $assertPoolClean($HostPooled);

         // TP-R2-3(e): malformed inline chunked request clears & recycles Request cleanly (Request.php:2127)
         $ConnBadChunk = $open('10.9.0.6', 49006, false);
         $badChunk = "POST /p2a-body?q=badchunk HTTP/1.1\r\nHost: badchunk.test\r\nTransfer-Encoding: chunked\r\n\r\nZZZ\r\n";
         $stateBadChunk = $Decoder->decode($ConnBadChunk, $badChunk, strlen($badChunk));
         $BadChunkPooled = $PoolProp->getValue(null);
         $badChunkRecycled = $stateBadChunk === States::Rejected
            && $ConnBadChunk->decoded === null
            && $BadChunkPooled instanceof Request
            && spl_object_id($BadChunkPooled) === $concId
            && $assertPoolClean($BadChunkPooled);

         // TP-2: Header::clear() resets $built = false so subsequent define()+build() parses fresh headers
         $Hdr = new Header;
         $Hdr->define("Host: a.test\r\nX-A: 1\r\n");
         $Hdr->build();
         $Hdr->clear();
         $builtReset = $HeaderBuiltProp->getValue($Hdr) === false;
         $Hdr->define("Host: b.test\r\nX-B: 2\r\n");
         $Hdr->build();
         $rebuiltOk = $builtReset && $Hdr->get('X-B') === '2' && $Hdr->get('X-A') === null;

         yield new Assertion(
            description: 'SEC-2/CC-6/PERF-2/TP-R2-3: parked Request is clean after both Template===null and Template!==null sync exits, Incomplete stays owned, Rejected/allowedHosts/bad-chunked recycle clean Requests, and Header::clear() resets $built'
         )
            ->expect([$parkedClean, $incClean, $noAliasing, $rejRecycled, $hostRecycled, $badChunkRecycled, $rebuiltOk])
            ->to->be([true, true, true, true, true, true, true])
            ->assert();

         // # 3) SEC-1: truly suspended 1-arg deferral + Received listener NEVER pools $Request or leaks Tenant B
         $ReceivedObserver = static function (): void {
            // Observe Received so Exchange is admitted on $Req
         };
         Emitter::$Instance->listen(RequestEvents::Received, $ReceivedObserver);
         $Listeners[] = $ReceivedObserver;

         $PoolProp->setValue(null, null);
         $ConnDef = $open('10.3.0.1', 40013, false);
         $defReq = "GET /p2a-defer-suspend?q=a HTTP/1.1\r\nHost: tenant-a.test\r\n\r\n";
         $Decoder->decode($ConnDef, $defReq, strlen($defReq));
         $DefReq = $ConnDef->decoded;
         $defId = $DefReq instanceof Request ? spl_object_id($DefReq) : -1;
         $len = null;
         $wireDef = Encoder_::encode($ConnDef, $len);

         $defNotPooled = $wireDef === ''
            && $DefReq instanceof Request
            && $ConnDef->decoded === $DefReq
            && $PoolProp->getValue(null) === null;

         // Concurrent Tenant B while Tenant A's Fiber is suspended
         $ConnTenantB = $open('10.3.0.2', 40014, false);
         $tenantBReq = "GET /p2a-sync?q=tenant-b HTTP/1.1\r\nHost: tenant-b.test\r\nX-Tenant-B: secret-b\r\n\r\n";
         $Decoder->decode($ConnTenantB, $tenantBReq, strlen($tenantBReq));
         $TenantBReqObj = $ConnTenantB->decoded;
         $tenantBDistinct = $TenantBReqObj instanceof Request
            && spl_object_id($TenantBReqObj) !== $defId;
         $len = null;
         $wireTenantB = Encoder_::encode($ConnTenantB, $len);

         // Wake Tenant A's suspended Fiber and pump Select until the Fiber itself exits the loop (2.0 s fallback)
         fwrite($GateWrite, 'w');
         $fallbackTimer = $Select->defer(microtime(true) + 2.0, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->cancel($fallbackTimer);
         @fread($GateRead, 64);

         $PooledAfterWake = $PoolProp->getValue(null);
         $fiberIsolated = $fiberObserved !== null
            && $fiberObserved['host'] !== 'tenant-b.test'
            && $fiberObserved['tenantB'] === null
            && $fiberObserved['address'] === '10.3.0.1'
            && $fiberObserved['uri'] !== '/p2a-sync?q=tenant-b'
            && str_contains($wireTenantB, 'sync:10.3.0.2')
            && $TenantBReqObj instanceof Request
            && isSet($TenantBReqObj->leakedTag) === false
            && ($PooledAfterWake instanceof Request === false || isSet($PooledAfterWake->leakedTag) === false);

         Emitter::$Instance->forget(RequestEvents::Received, $ReceivedObserver);
         $Listeners = [];

         yield new Assertion(
            description: 'SEC-1: suspended 1-arg deferral under Received listener keeps $Package->decoded unpooled and fully isolated from concurrent Tenant B'
         )
            ->expect([$defNotPooled, $tenantBDistinct, $fiberIsolated])
            ->to->be([true, true, true])
            ->assert();

         // # 3b) R2-SEC-1: suspended 1-arg deferral + throwing Session::save() NEVER pools $Request on Encoder_ OR Encoder_Testing
         $r2Sec1Results = [];
         $r2Sec1Debug = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $r2Sec1Finally = null;
            $failSessionSave = true;

            $ConnSec1A = $open("10.8.1.{$idx}", 48100 + $idx, false);
            $sec1ReqA = "GET /p2a-defer-session-fail?q={$idx} HTTP/1.1\r\nHost: tenant-a-sec1.test\r\n\r\n";
            $Decoder->decode($ConnSec1A, $sec1ReqA, strlen($sec1ReqA));
            $ReqSec1A = $ConnSec1A->decoded;
            $len = null;
            $wireSec1A = $EncoderClass::encode($ConnSec1A, $len);
            $failSessionSave = false;

            $TaintedSec1 = $TaintedProp->getValue(null);
            $unpooled = str_contains($wireSec1A, '500')
               && $ReqSec1A instanceof Request
               && $ConnSec1A->decoded === null
               && $PoolProp->getValue(null) === null
               && $TaintedSec1 instanceof WeakMap
               && isSet($TaintedSec1[$ReqSec1A]);

            // Concurrent Tenant B in the same read wave (before Select::reap() unwinds Tenant A's buried Fiber)
            $ConnSec1B = $open("10.8.2.{$idx}", 48200 + $idx, false);
            $sec1ReqB = "POST /p2a-body?q=sec1-b-{$idx} HTTP/1.1\r\nHost: tenant-b-sec1.test\r\nX-Tenant-B: secret-sec1-b\r\nContent-Length: 13\r\n\r\ntenant-b-body";
            $Decoder->decode($ConnSec1B, $sec1ReqB, strlen($sec1ReqB));
            $ReqSec1B = $ConnSec1B->decoded;
            $distinctB = $ReqSec1B instanceof Request && $ReqSec1B !== $ReqSec1A;
            $len = null;
            $EncoderClass::encode($ConnSec1B, $len);

            // Unwind Tenant A's buried Fiber at Select's safe point (deterministic reap(), no timer race)
            $SelectReapMethod->invoke($Select);

            $unwindClean = $r2Sec1Finally !== null
               && $r2Sec1Finally['host'] !== 'tenant-b-sec1.test'
               && $r2Sec1Finally['tenantB'] === null
               && $r2Sec1Finally['body'] === ''
               && $r2Sec1Finally['tag'] === null
               && $r2Sec1Finally['uri'] !== "/p2a-body?q=sec1-b-{$idx}"
               && $r2Sec1Finally['address'] !== "10.8.2.{$idx}";

            $r2Sec1Debug[] = [
               'enc' => $EncoderClass,
               'status' => str_contains($wireSec1A, '500'),
               'unpooled' => $unpooled,
               'distinctB' => $distinctB,
               'unwindClean' => $unwindClean,
               'finally' => $r2Sec1Finally,
               'respDef' => $ResponseDeferralsProp->getValue(null),
               'encDef' => $EncoderDeferralsProp->getValue(null),
               'poolNull' => $PoolProp->getValue(null) === null,
               'decodedNull' => $ConnSec1A->decoded === null,
               'tainted' => $TaintedSec1 instanceof WeakMap && $ReqSec1A instanceof Request && isSet($TaintedSec1[$ReqSec1A]),
            ];
            $r2Sec1Results[] = $unpooled && $distinctB && $unwindClean;
         }

         $r2Sec1Evidence = (string) json_encode($r2Sec1Debug);
         yield new Assertion(
            description: 'R2-SEC-1: suspended 1-arg deferral whose Session::save() throws never pools $Request on Encoder_ or Encoder_Testing and keeps Tenant A finally isolated from concurrent Tenant B',
            fallback: "R2-SEC-1 debug: {$r2Sec1Evidence}"
         )
            ->expect($r2Sec1Results)
            ->to->be([true, true])
            ->assert();

         // # 3c) R2-SEC-2: RequestEvents::Received listener calling Server::$Response->defer() then throwing NEVER pools $Request on Encoder_ OR Encoder_Testing
         $r2Sec2Results = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $r2Sec2Finally = null;

            $ReceivedDeferThrow = static function (Emission $Emission) use ($GateRead, &$r2Sec2Finally): void {
               /** @var Request $Req */
               $Req = $Emission->payload[0];
               HTTP_Server_CLI::$Response->defer(static function (Response $D) use ($Req, $GateRead, &$r2Sec2Finally): void {
                  try {
                     $D->wait(Readiness::read($GateRead, microtime(true) + 5.0));
                  }
                  finally {
                     $r2Sec2Finally = [
                        'host' => $Req->Header->get('Host'),
                        'tenantB' => $Req->Header->get('X-Tenant-B'),
                        'body' => $Req->Body->raw,
                        'tag' => $Req->leakedTag ?? null,
                     ];
                  }
               });
               throw new RuntimeException('r2-sec-2-received-throw');
            };
            Emitter::$Instance->listen(RequestEvents::Received, $ReceivedDeferThrow);
            $Listeners[] = $ReceivedDeferThrow;

            $ConnSec2A = $open("10.8.3.{$idx}", 48300 + $idx, false);
            $sec2ReqA = "GET /p2a-sync?q=sec2-a-{$idx} HTTP/1.1\r\nHost: tenant-a-sec2.test\r\n\r\n";
            $Decoder->decode($ConnSec2A, $sec2ReqA, strlen($sec2ReqA));
            $ReqSec2A = $ConnSec2A->decoded;
            $len = null;
            $EncoderClass::encode($ConnSec2A, $len);

            Emitter::$Instance->forget(RequestEvents::Received, $ReceivedDeferThrow);
            $Listeners = [];

            $TaintedSec2 = $TaintedProp->getValue(null);
            $unpooled2 = $ReqSec2A instanceof Request
               && $ConnSec2A->decoded === null
               && $PoolProp->getValue(null) === null
               && $TaintedSec2 instanceof WeakMap
               && isSet($TaintedSec2[$ReqSec2A]);

            $ConnSec2B = $open("10.8.4.{$idx}", 48400 + $idx, false);
            $sec2ReqB = "POST /p2a-body?q=sec2-b-{$idx} HTTP/1.1\r\nHost: tenant-b-sec2.test\r\nX-Tenant-B: secret-sec2-b\r\nContent-Length: 13\r\n\r\ntenant-b-body";
            $Decoder->decode($ConnSec2B, $sec2ReqB, strlen($sec2ReqB));
            $ReqSec2B = $ConnSec2B->decoded;
            $distinct2B = $ReqSec2B instanceof Request && $ReqSec2B !== $ReqSec2A;
            $len = null;
            $EncoderClass::encode($ConnSec2B, $len);

            $SelectReapMethod->invoke($Select);

            $unwind2Clean = $r2Sec2Finally !== null
               && $r2Sec2Finally['host'] !== 'tenant-b-sec2.test'
               && $r2Sec2Finally['tenantB'] === null
               && $r2Sec2Finally['body'] === ''
               && $r2Sec2Finally['tag'] === null;

            $r2Sec2Results[] = $unpooled2 && $distinct2B && $unwind2Clean;
         }

         yield new Assertion(
            description: 'R2-SEC-2: RequestEvents::Received listener calling Server::$Response->defer() then throwing never pools $Request on Encoder_ or Encoder_Testing and keeps Tenant A finally isolated from Tenant B'
         )
            ->expect($r2Sec2Results)
            ->to->be([true, true])
            ->assert();

         // # 3c2) R3-SEC-1: real-loop (Select + Poll when available) pipelined laundering regression tests
         //        (Variant 1: Session::save() throw + pipelined /ping concurrent with Victim D's /victim-slow + /ping + partial POST /victim-secret;
         //         Variant 2: normal deferred exit + pipelined /ping detaches $Request1 without ever entering Decoder_::$Pool;
         //         + pinned defer + Session::save() throw still taints $Request1) across Encoder_ and Encoder_Testing
         $r3Loops = ['select'];
         if (class_exists(PollContext::class)) {
            $r3Loops[] = 'poll';
         }
         $r3Sec1AllOk = true;
         $r3Sec1Debug = [];
         foreach ($r3Loops as $loopIdx => $loopKind) {
            foreach ([Encoder_::class, Encoder_Testing::class] as $encIdx => $EncoderClass) {
               $Loop = $loopKind === 'poll' ? new Poll($Collection) : new Select($Collection);
               $ExtraLoops[] = $Loop;
               TCP_Server_CLI::$Event = $Loop;
               TCP_Server_CLI::$Encoder = new $EncoderClass;
               if ($EncoderClass === Encoder_Testing::class) {
                  SAPI::$Environment = Environments::Development;
                  SAPI::$production = '';
               }
               $PoolProp->setValue(null, null);
               HTTP_Server_CLI::$Response = new Response;
               $WPI->Response = HTTP_Server_CLI::$Response;

               // Variant 1: Attacker C pipelines Session-fail defer + GET /ping; Victim D runs /victim-slow + /ping + partial POST /victim-secret
               $r3Leaked = [];
               $r3Trace = [];
               $r3PoisonedBy = null;
               $r3VictimBody = '';
               $r3VictimAuth = null;
               $r3ActiveLoop = $Loop;
               $failSessionSave = true;

               $ConnAttackerC = $open('10.11.0.1', 49100 + $loopIdx * 20 + $encIdx * 4, false);
               $ConnVictimD = $open('10.11.0.2', 49101 + $loopIdx * 20 + $encIdx * 4, false);
               // TP-R4-3: open Variant 1 gate AFTER attacker/victim sockets so fd(ConnAttackerC) < fd(V1GateRead)
               $V1GatePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($V1GatePair === false) {
                  throw new RuntimeException('Could not open V1 deferral gate socket pair.');
               }
               stream_set_blocking($V1GatePair[0], false);
               stream_set_blocking($V1GatePair[1], false);
               [$V1GateRead, $V1GateWrite] = $V1GatePair;
               $r3V1GateRead = $V1GateRead;
               $r3V1GateWrite = $V1GateWrite;
               try {
                  $r3VictimPeer = $Peers[spl_object_id($ConnVictimD)];
                  $r3AttackerPeer = $Peers[spl_object_id($ConnAttackerC)];
                  $Loop->add($ConnAttackerC->Socket, $Loop::EVENT_READ, $ConnAttackerC);
                  $Loop->add($ConnVictimD->Socket, $Loop::EVENT_READ, $ConnVictimD);

                  $r3AttackerPayload = "GET /p2a-r3-attacker-defer?i={$loopIdx}{$encIdx} HTTP/1.1\r\nHost: attacker.test\r\n\r\n"
                     . "GET /p2a-r3-ping?who=attacker HTTP/1.1\r\nHost: attacker.test\r\n\r\n";
                  $victimPipe = "GET /p2a-r3-victim-slow HTTP/1.1\r\nHost: victim.test\r\n\r\n"
                     . "GET /p2a-r3-ping?who=victim HTTP/1.1\r\nHost: victim.test\r\n\r\n"
                     . "POST /p2a-r3-victim-secret HTTP/1.1\r\nHost: victim.test\r\nAuthorization: Bearer victim-top-secret\r\nContent-Length: 20\r\n\r\npartial-secret";

                  fwrite($Peers[spl_object_id($ConnVictimD)], $victimPipe);

                  $v1Safety = $Loop->defer((int) hrtime(true) + 2_000_000_000, static function () use ($Loop): void {
                     $Loop->loop = false;
                  });
                  $Loop->loop = true;
                  $Loop->loop();
                  $Loop->cancel($v1Safety);
               }
               finally {
                  $failSessionSave = false;
                  $r3VictimPeer = null;
                  $r3AttackerPeer = null;
                  $r3AttackerPayload = '';
                  $r3ActiveLoop = null;
                  $r3V1GateRead = null;
                  $r3V1GateWrite = null;
                  @fread($V1GateRead, 64);
                  $Loop->del($V1GateRead, $Loop::EVENT_READ);
                  $ConnAttackerC->close();
                  $ConnVictimD->close();
                  if (is_resource($V1GateRead)) {
                     @fclose($V1GateRead);
                  }
                  if (is_resource($V1GateWrite)) {
                     @fclose($V1GateWrite);
                  }
               }

               $v1Trace = $r3Trace;
               $v1Ok = $r3Leaked === []
                  && $r3PoisonedBy === null
                  && $r3VictimBody === 'partial-secret-12345'
                  && $r3VictimAuth === 'Bearer victim-top-secret'
                  && $v1Trace === ['victim-slow', 'attacker-defer', 'victim-slow-done', 'attacker-ping', 'victim-ping', 'attacker-finally', 'victim-secret'];

               // Variant 2: normal deferred exit + pipelined GET /ping reuses $Request1 (E2E_Deferred/1.7) then detaches WITHOUT pooling
               $PoolProp->setValue(null, null);
               HTTP_Server_CLI::$Response = new Response;
               $WPI->Response = HTTP_Server_CLI::$Response;
               $r3V2DeferReq = null;
               $r3V2PingReq = null;
               $r3ActiveLoop = $Loop;

               $ConnV2 = $open('10.11.1.1', 49102 + $loopIdx * 20 + $encIdx * 4, false);
               $Loop->add($ConnV2->Socket, $Loop::EVENT_READ, $ConnV2);
               $v2Pipe = "GET /p2a-r3-v2-defer HTTP/1.1\r\nHost: v2.test\r\n\r\n"
                  . "GET /p2a-r3-v2-ping HTTP/1.1\r\nHost: v2.test\r\n\r\n";
               fwrite($Peers[spl_object_id($ConnV2)], $v2Pipe);

               $v2Wake = $Loop->defer((int) hrtime(true) + 1_000_000, static function () use ($GateWrite): void {
                  @fwrite($GateWrite, 'w');
               });
               $v2Safety = $Loop->defer((int) hrtime(true) + 2_000_000_000, static function () use ($Loop): void {
                  $Loop->loop = false;
               });
               $Loop->loop = true;
               $Loop->loop();
               $Loop->cancel($v2Wake);
               $Loop->cancel($v2Safety);
               @fread($GateRead, 64);
               $r3ActiveLoop = null;

               $TaintedV2 = $TaintedProp->getValue(null);
               $v2Ok = $r3V2DeferReq instanceof Request
                  && $r3V2PingReq === $r3V2DeferReq
                  && $ConnV2->decoded === null
                  && $PoolProp->getValue(null) === null
                  && $TaintedV2 instanceof WeakMap
                  && isSet($TaintedV2[$r3V2DeferReq]);
               $ConnV2->close();

               // Bonus: pinned + deferred + Session::save() throw STILL taints $Request so a later pipelined sync never pools it
               $PoolProp->setValue(null, null);
               HTTP_Server_CLI::$Response = new Response;
               $WPI->Response = HTTP_Server_CLI::$Response;
               $failSessionSave = true;
               $ConnPinDef = $open('10.11.2.1', 49103 + $loopIdx * 20 + $encIdx * 4, false);
               $pinDefReq = "GET /p2a-pin-defer-session-fail HTTP/1.1\r\nHost: pindef.test\r\n\r\n";
               $Decoder->decode($ConnPinDef, $pinDefReq, strlen($pinDefReq));
               $PinDefReqObj = $ConnPinDef->decoded;
               $len = null;
               $EncoderClass::encode($ConnPinDef, $len);
               $failSessionSave = false;
               // Decode a follow-up sync request (resets $pinned = false) and confirm it STILL detaches without pooling
               $pingFollow = "GET /p2a-r3-ping?who=afterpin HTTP/1.1\r\nHost: pindef.test\r\n\r\n";
               $Decoder->decode($ConnPinDef, $pingFollow, strlen($pingFollow));
               $len = null;
               $EncoderClass::encode($ConnPinDef, $len);
               $TaintedPinDef = $TaintedProp->getValue(null);
               $pinDefOk = $PinDefReqObj instanceof Request
                  && $ConnPinDef->decoded === null
                  && $PoolProp->getValue(null) === null
                  && $TaintedPinDef instanceof WeakMap
                  && isSet($TaintedPinDef[$PinDefReqObj]);
               $ConnPinDef->close();
               $Loop->destroy();

               if ($v1Ok === false || $v2Ok === false || $pinDefOk === false) {
                  $r3Sec1AllOk = false;
               }
               $r3Sec1Debug[] = [
                  'loop' => $loopKind,
                  'enc' => $EncoderClass,
                  'v1Ok' => $v1Ok,
                  'v2Ok' => $v2Ok,
                  'pinDefOk' => $pinDefOk,
                  'leaked' => $r3Leaked,
                  'poisoned_by' => $r3PoisonedBy,
                  'trace' => $v1Trace,
               ];
            }
         }
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$Encoder = new Encoder_;
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Response = HTTP_Server_CLI::$Response;

         $r3Evidence = (string) json_encode($r3Sec1Debug);
         yield new Assertion(
            description: 'R3-SEC-1: real-loop (Select + Poll) pipelined laundering Variant 1 (Session throw + /ping + Victim D secret POST), Variant 2 (deferred exit + /ping), and pinned+deferred never launder Request into Decoder_::$Pool on Encoder_ or Encoder_Testing',
            fallback: "R3-SEC-1 debug: {$r3Evidence}"
         )
            ->expect($r3Sec1AllOk)
            ->to->be(true)
            ->assert();

         // # 3c3) TP-R4-1: taint-laundering guard matrix — cover all 6 remaining
         //        Decoder_::$Tainted pool-parking guards (D1 Rejected, D2 h2c preface
         //        switch, E7b/T8b unmediated route-cache replay, E1c/T1c Received refusal)
         $makeTainted = static function (string $IP, int $port, string $EncoderClass = Encoder_::class) use (
            $open,
            $Decoder,
            $PoolProp,
            $WPI,
         ): array {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $Conn = $open($IP, $port, false);
            $req = "GET /p2a-defer-inline?taint={$port} HTTP/1.1\r\nHost: taint.test\r\n\r\n";
            $Decoder->decode($Conn, $req, strlen($req));
            $Req = $Conn->decoded;
            $len = null;
            $EncoderClass::encode($Conn, $len);

            return [$Conn, $Req];
         };

         // (a) Decoder_.php:633 (D1 — States::Rejected): malformed request on a tainted Request never pools it
         [$ConnTaintRej, $TaintedRejReq] = $makeTainted('10.11.3.1', 49201);
         $PoolProp->setValue(null, null);
         $badTaintReq = "BADREQUEST\r\n\r\n";
         $stateTaintRej = $Decoder->decode($ConnTaintRej, $badTaintReq, strlen($badTaintReq));
         $taintGuardD1 = $TaintedRejReq instanceof Request
            && $stateTaintRej === States::Rejected
            && $ConnTaintRej->decoded === null
            && $PoolProp->getValue(null) === null;
         $ConnTaintRej->close();

         // (b) Decoder_.php:641 (D2 — $Package->decoded !== $Request, h2c preface switch): tainted Request never pools
         [$ConnTaintH2cSrc, $TaintedH2cReq] = $makeTainted('10.11.3.2', 49202);
         $ConnTaintH2cSrc->close();
         $ConnTaintH2c = $open('10.11.3.3', 49203, false);
         $ConnTaintH2c->decoded = $TaintedH2cReq;
         $PoolProp->setValue(null, null);
         $prevH2Enable = HTTP_Server_CLI::$enableHTTP2;
         $prevH2Protocols = HTTP_Server_CLI::$protocols;
         $prevH2Modes = HTTP_Server_CLI::$modes;
         try {
            HTTP_Server_CLI::$enableHTTP2 = true;
            HTTP_Server_CLI::$protocols = Protocols::Auto;
            HTTP_Server_CLI::$modes = [];
            $prefaceOnly = HTTP2::PREFACE;
            $Decoder->decode($ConnTaintH2c, $prefaceOnly, strlen($prefaceOnly));
            $taintGuardD2 = $TaintedH2cReq instanceof Request
               && $ConnTaintH2c->decoded instanceof Decoder_HTTP2
               && $ConnTaintH2c->decoded !== $TaintedH2cReq
               && $PoolProp->getValue(null) === null;
         }
         finally {
            if ($ConnTaintH2c->decoded instanceof Decoder_HTTP2) {
               $ConnTaintH2c->decoded->disconnect();
            }
            $ConnTaintH2c->close();
            HTTP_Server_CLI::$enableHTTP2 = $prevH2Enable;
            HTTP_Server_CLI::$protocols = $prevH2Protocols;
            HTTP_Server_CLI::$modes = $prevH2Modes;
         }

         // (c) Encoder_.php:1409 (E7b) & Encoder_Testing.php:858 (T8b): unmediated route-cache replay fast path
         $taintGuardReplay = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            $replayOctet = 20 + $idx;
            [$ConnTaintReplay, $TaintedReplayReq] = $makeTainted("10.11.3.{$replayOctet}", 49220 + $idx, $EncoderClass);
            Cache::flush();
            $hitsBeforeTaintReplay = $cachedHandlerHits;
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $primeOctet = 10 + $idx;
            $ConnPrimeTaint = $open("10.11.3.{$primeOctet}", 49210 + $idx, false);
            $Decoder->decode($ConnPrimeTaint, $cacheReq, strlen($cacheReq));
            $len = null;
            $EncoderClass::encode($ConnPrimeTaint, $len);
            $ConnPrimeTaint->close();

            // Keep the warmed worker Response so Encoder_Testing matches its cleared Date preset and takes the replay fast path
            $PoolProp->setValue(null, null);
            $Decoder->decode($ConnTaintReplay, $cacheReq, strlen($cacheReq));
            $len = null;
            $wireTaintReplay = $EncoderClass::encode($ConnTaintReplay, $len);
            $taintGuardReplay[] = $TaintedReplayReq instanceof Request
               && $cachedHandlerHits === ($hitsBeforeTaintReplay + 1)
               && str_contains($wireTaintReplay, 'cached-2a')
               && $ConnTaintReplay->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnTaintReplay->close();
         }

         // (d) Encoder_.php:648 (E1c) & Encoder_Testing.php:330 (T1c): RequestEvents::Received refusal catch
         $taintGuardRefusal = [];
         $TaintRefuseListener = static function (): never {
            throw new Refusal('tp-r4-1-taint-refusal');
         };
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            $refOctet = 30 + $idx;
            [$ConnTaintRef, $TaintedRefReq] = $makeTainted("10.11.3.{$refOctet}", 49230 + $idx, $EncoderClass);
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            Emitter::$Instance->listen(RequestEvents::Received, $TaintRefuseListener);
            $Listeners[] = $TaintRefuseListener;
            try {
               $taintRefReq = "GET /p2a-sync?q=taint-ref-{$idx} HTTP/1.1\r\nHost: taint-ref.test\r\n\r\n";
               $Decoder->decode($ConnTaintRef, $taintRefReq, strlen($taintRefReq));
               $len = null;
               $EncoderClass::encode($ConnTaintRef, $len);
            }
            finally {
               Emitter::$Instance->forget(RequestEvents::Received, $TaintRefuseListener);
               $Listeners = [];
            }
            $taintGuardRefusal[] = $TaintedRefReq instanceof Request
               && $ConnTaintRef->rejected === true
               && $ConnTaintRef->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnTaintRef->close();
         }

         yield new Assertion(
            description: 'TP-R4-1: tainted Request is never laundered into Decoder_::$Pool across Rejected (D1), h2c preface switch (D2), unmediated replay (E7b/T8b), or Received refusal (E1c/T1c)'
         )
            ->expect([
               $taintGuardD1,
               $taintGuardD2,
               $taintGuardReplay[0],
               $taintGuardReplay[1],
               $taintGuardRefusal[0],
               $taintGuardRefusal[1],
            ])
            ->to->be([true, true, true, true, true, true])
            ->assert();

         // # 3c4) TP-R4-2: secondary Round 4 taint-marking paths across Encoder_ and Encoder_Testing
         //        (E4/T5 inline defer, E3/T4 inline defer + Session::save throw, E6/T7 Handled defer,
         //         E2/T3 Received defer + Response::reset throw, E9/T10 side defer + Response::encode throw,
         //         T2 Received defer + SAPI::boot throw)
         $r4SecondaryInline = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $octet = 40 + $idx;
            $ConnInline = $open("10.11.4.{$octet}", 49300 + $idx, false);
            $inlineReq = "GET /p2a-defer-inline?e4={$idx} HTTP/1.1\r\nHost: inline.test\r\n\r\n";
            $Decoder->decode($ConnInline, $inlineReq, strlen($inlineReq));
            $InlineReqObj = $ConnInline->decoded;
            $len = null;
            $wireInline = $EncoderClass::encode($ConnInline, $len);
            $TaintedMap = $TaintedProp->getValue(null);
            $inlineTainted = $wireInline === ''
               && $InlineReqObj instanceof Request
               && $ConnInline->decoded === $InlineReqObj
               && $PoolProp->getValue(null) === null
               && $TaintedMap instanceof WeakMap
               && isSet($TaintedMap[$InlineReqObj]);

            $PoolProp->setValue(null, null);
            $followReq = "GET /p2a-sync?q=after-inline-{$idx} HTTP/1.1\r\nHost: inline.test\r\n\r\n";
            $Decoder->decode($ConnInline, $followReq, strlen($followReq));
            $len = null;
            $wireFollow = $EncoderClass::encode($ConnInline, $len);
            $r4SecondaryInline[] = $inlineTainted
               && str_contains($wireFollow, "sync:10.11.4.{$octet}")
               && $ConnInline->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnInline->close();
         }

         $r4SecondaryInlineSession = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $octet = 50 + $idx;
            $ConnInlineSess = $open("10.11.4.{$octet}", 49310 + $idx, false);
            $failSessionSave = true;
            try {
               $inlineSessReq = "GET /p2a-defer-inline-session-fail?e3={$idx} HTTP/1.1\r\nHost: inlinesess.test\r\n\r\n";
               $Decoder->decode($ConnInlineSess, $inlineSessReq, strlen($inlineSessReq));
               $InlineSessObj = $ConnInlineSess->decoded;
               $len = null;
               $wireInlineSess = $EncoderClass::encode($ConnInlineSess, $len);
            }
            finally {
               $failSessionSave = false;
            }
            $TaintedMap = $TaintedProp->getValue(null);
            $inlineSessTainted = $wireInlineSess === ''
               && $InlineSessObj instanceof Request
               && $ConnInlineSess->decoded === $InlineSessObj
               && $PoolProp->getValue(null) === null
               && $TaintedMap instanceof WeakMap
               && isSet($TaintedMap[$InlineSessObj]);

            $PoolProp->setValue(null, null);
            $followReq = "GET /p2a-sync?q=after-e3-{$idx} HTTP/1.1\r\nHost: inlinesess.test\r\n\r\n";
            $Decoder->decode($ConnInlineSess, $followReq, strlen($followReq));
            $len = null;
            $wireFollow = $EncoderClass::encode($ConnInlineSess, $len);
            $r4SecondaryInlineSession[] = $inlineSessTainted
               && str_contains($wireFollow, "sync:10.11.4.{$octet}")
               && $ConnInlineSess->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnInlineSess->close();
         }

         $r4SecondaryHandledDefer = [];
         $HandledDeferListener = static function (Emission $Emission): void {
            /** @var Response $Res */
            $Res = $Emission->payload[1];
            $Res->defer(static function (Response $D): void {
               $D(code: 200, body: 'handled-deferred-ok');
            });
         };
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
            $octet = 60 + $idx;
            $ConnHandledDef = $open("10.11.4.{$octet}", 49320 + $idx, false);
            Emitter::$Instance->listen(RequestEvents::Handled, $HandledDeferListener);
            try {
               $handledDefReq = "GET /p2a-sync?q=handled-defer-{$idx} HTTP/1.1\r\nHost: handleddef.test\r\n\r\n";
               $Decoder->decode($ConnHandledDef, $handledDefReq, strlen($handledDefReq));
               $HandledDefObj = $ConnHandledDef->decoded;
               $len = null;
               $wireHandledDef = $EncoderClass::encode($ConnHandledDef, $len);
            }
            finally {
               Emitter::$Instance->forget(RequestEvents::Handled, $HandledDeferListener);
            }
            $TaintedMap = $TaintedProp->getValue(null);
            $handledDefTainted = $wireHandledDef === ''
               && $HandledDefObj instanceof Request
               && $ConnHandledDef->decoded === $HandledDefObj
               && $PoolProp->getValue(null) === null
               && $TaintedMap instanceof WeakMap
               && isSet($TaintedMap[$HandledDefObj]);

            $PoolProp->setValue(null, null);
            $followReq = "GET /p2a-sync?q=after-e6-{$idx} HTTP/1.1\r\nHost: handleddef.test\r\n\r\n";
            $Decoder->decode($ConnHandledDef, $followReq, strlen($followReq));
            $len = null;
            $wireFollow = $EncoderClass::encode($ConnHandledDef, $len);
            $r4SecondaryHandledDefer[] = $handledDefTainted
               && str_contains($wireFollow, "sync:10.11.4.{$octet}")
               && $ConnHandledDef->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnHandledDef->close();
         }

         $MakeThrowingResponse = static function (bool $throwReset, bool $throwEncode): Response {
            $Res = new class extends Response {
               // * Data
               public bool $throwReset = false;
               public bool $throwEncode = false;

               public function reset (TCPPackages $Package, Request $Request): void
               {
                  if ($this->throwReset) {
                     throw new RuntimeException('tp-r4-2-reset-throw');
                  }
                  parent::reset($Package, $Request);
               }
               /**
                * @param int<0, max>|null $length
                * @param-out int<0, max>|null $length
                */
               public function encode (TCPPackages $Package, null|int &$length): string
               {
                  if ($this->throwEncode) {
                     throw new RuntimeException('tp-r4-2-encode-throw');
                  }

                  return parent::encode($Package, $length);
               }
            };
            $Res->throwReset = $throwReset;
            $Res->throwEncode = $throwEncode;

            return $Res;
         };

         $r4SecondaryResetThrow = [];
         $ReceivedDeferInline = static function (): void {
            HTTP_Server_CLI::$Response->defer(static function (Response $D): void {
               $D(code: 200, body: 'received-defer-reset-ok');
            });
         };
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            $octet = 70 + $idx;
            $ConnResetThrow = $open("10.11.4.{$octet}", 49330 + $idx, false);
            $resetThrew = false;
            $ResetThrowObj = null;
            Emitter::$Instance->listen(RequestEvents::Received, $ReceivedDeferInline);
            $Listeners[] = $ReceivedDeferInline;
            try {
               HTTP_Server_CLI::$Response = $MakeThrowingResponse(true, false);
               $WPI->Response = HTTP_Server_CLI::$Response;
               $resetReq = "GET /p2a-sync?q=reset-throw-{$idx} HTTP/1.1\r\nHost: resetthrow.test\r\n\r\n";
               $Decoder->decode($ConnResetThrow, $resetReq, strlen($resetReq));
               $ResetThrowObj = $ConnResetThrow->decoded;
               $len = null;
               try {
                  $EncoderClass::encode($ConnResetThrow, $len);
               }
               catch (RuntimeException $Error) {
                  $resetThrew = $Error->getMessage() === 'tp-r4-2-reset-throw';
               }
            }
            finally {
               Emitter::$Instance->forget(RequestEvents::Received, $ReceivedDeferInline);
               $Listeners = [];
               HTTP_Server_CLI::$Response = new Response;
               $WPI->Response = HTTP_Server_CLI::$Response;
            }
            $TaintedMap = $TaintedProp->getValue(null);
            $resetTainted = $resetThrew
               && $ResetThrowObj instanceof Request
               && $ConnResetThrow->decoded === $ResetThrowObj
               && $PoolProp->getValue(null) === null
               && $TaintedMap instanceof WeakMap
               && isSet($TaintedMap[$ResetThrowObj]);

            $PoolProp->setValue(null, null);
            $followReq = "GET /p2a-sync?q=after-reset-{$idx} HTTP/1.1\r\nHost: resetthrow.test\r\n\r\n";
            $Decoder->decode($ConnResetThrow, $followReq, strlen($followReq));
            $len = null;
            $wireFollow = $EncoderClass::encode($ConnResetThrow, $len);
            $r4SecondaryResetThrow[] = $resetTainted
               && str_contains($wireFollow, "sync:10.11.4.{$octet}")
               && $ConnResetThrow->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnResetThrow->close();
         }

         $r4SecondaryEncodeThrow = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $idx => $EncoderClass) {
            if ($EncoderClass === Encoder_Testing::class) {
               SAPI::$Environment = Environments::Development;
               SAPI::$production = '';
            }
            $PoolProp->setValue(null, null);
            $octet = 80 + $idx;
            $sideOctet = 90 + $idx;
            $ConnEncodeThrow = $open("10.11.4.{$octet}", 49340 + $idx, false);
            $ConnSideDefer = $open("10.11.4.{$sideOctet}", 49350 + $idx, false);
            $SideResponse = new Response;
            $SideResponse->reset($ConnSideDefer, new Request);
            $ReceivedSideDefer = static function () use ($SideResponse): void {
               $SideResponse->defer(static function (Response $D): void {
                  $D(code: 200, body: 'side-defer-ok');
               });
            };
            $encodeThrew = false;
            $EncodeThrowObj = null;
            Emitter::$Instance->listen(RequestEvents::Received, $ReceivedSideDefer);
            $Listeners[] = $ReceivedSideDefer;
            try {
               HTTP_Server_CLI::$Response = $MakeThrowingResponse(false, true);
               $WPI->Response = HTTP_Server_CLI::$Response;
               $encodeReq = "GET /p2a-sync?q=encode-throw-{$idx} HTTP/1.1\r\nHost: encodethrow.test\r\n\r\n";
               $Decoder->decode($ConnEncodeThrow, $encodeReq, strlen($encodeReq));
               $EncodeThrowObj = $ConnEncodeThrow->decoded;
               $len = null;
               try {
                  $EncoderClass::encode($ConnEncodeThrow, $len);
               }
               catch (RuntimeException $Error) {
                  $encodeThrew = $Error->getMessage() === 'tp-r4-2-encode-throw';
               }
            }
            finally {
               Emitter::$Instance->forget(RequestEvents::Received, $ReceivedSideDefer);
               $Listeners = [];
               HTTP_Server_CLI::$Response = new Response;
               $WPI->Response = HTTP_Server_CLI::$Response;
               $ConnSideDefer->close();
            }
            $TaintedMap = $TaintedProp->getValue(null);
            $encodeTainted = $encodeThrew
               && $EncodeThrowObj instanceof Request
               && $ConnEncodeThrow->decoded === $EncodeThrowObj
               && $PoolProp->getValue(null) === null
               && $TaintedMap instanceof WeakMap
               && isSet($TaintedMap[$EncodeThrowObj]);

            $PoolProp->setValue(null, null);
            $followReq = "GET /p2a-sync?q=after-encode-{$idx} HTTP/1.1\r\nHost: encodethrow.test\r\n\r\n";
            $Decoder->decode($ConnEncodeThrow, $followReq, strlen($followReq));
            $len = null;
            $wireFollow = $EncoderClass::encode($ConnEncodeThrow, $len);
            $r4SecondaryEncodeThrow[] = $encodeTainted
               && str_contains($wireFollow, "sync:10.11.4.{$octet}")
               && $ConnEncodeThrow->decoded === null
               && $PoolProp->getValue(null) === null;
            $ConnEncodeThrow->close();
         }

         SAPI::$Environment = Environments::Development;
         $PoolProp->setValue(null, null);
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Response = HTTP_Server_CLI::$Response;
         $ConnSapiThrow = $open('10.11.4.99', 49399, false);
         $sapiThrew = false;
         $SapiThrowObj = null;
         Emitter::$Instance->listen(RequestEvents::Received, $ReceivedDeferInline);
         $Listeners[] = $ReceivedDeferInline;
         set_error_handler(static function (): never {
            throw new RuntimeException('tp-r4-2-sapi-boot-throw');
         });
         try {
            SAPI::$production = '/nonexistent-bootgly-p2a-t2-sapi-boot.php';
            $sapiReq = "GET /p2a-sync?q=sapi-boot-throw HTTP/1.1\r\nHost: sapithrow.test\r\n\r\n";
            $Decoder->decode($ConnSapiThrow, $sapiReq, strlen($sapiReq));
            $SapiThrowObj = $ConnSapiThrow->decoded;
            $len = null;
            try {
               Encoder_Testing::encode($ConnSapiThrow, $len);
            }
            catch (RuntimeException $Error) {
               $sapiThrew = $Error->getMessage() === 'tp-r4-2-sapi-boot-throw';
            }
         }
         finally {
            restore_error_handler();
            SAPI::$production = '';
            Emitter::$Instance->forget(RequestEvents::Received, $ReceivedDeferInline);
            $Listeners = [];
            HTTP_Server_CLI::$Response = new Response;
            $WPI->Response = HTTP_Server_CLI::$Response;
         }
         $TaintedMap = $TaintedProp->getValue(null);
         $sapiTainted = $sapiThrew
            && $SapiThrowObj instanceof Request
            && $ConnSapiThrow->decoded === $SapiThrowObj
            && $PoolProp->getValue(null) === null
            && $TaintedMap instanceof WeakMap
            && isSet($TaintedMap[$SapiThrowObj]);

         $PoolProp->setValue(null, null);
         $followSapiReq = "GET /p2a-sync?q=after-sapi-boot HTTP/1.1\r\nHost: sapithrow.test\r\n\r\n";
         $Decoder->decode($ConnSapiThrow, $followSapiReq, strlen($followSapiReq));
         $len = null;
         $wireSapiFollow = Encoder_Testing::encode($ConnSapiThrow, $len);
         $r4SecondarySapiThrow = $sapiTainted
            && str_contains($wireSapiFollow, 'sync:10.11.4.99')
            && $ConnSapiThrow->decoded === null
            && $PoolProp->getValue(null) === null;
         $ConnSapiThrow->close();

         yield new Assertion(
            description: 'TP-R4-2: secondary taint-marking paths (E4/T5 inline defer, E3/T4 inline defer + Session::save throw, E6/T7 Handled defer, E2/T3 Received defer + Response::reset throw, E9/T10 side defer + Response::encode throw, T2 SAPI::boot throw) taint Request and block follow-up sync pooling'
         )
            ->expect([
               $r4SecondaryInline[0],
               $r4SecondaryInline[1],
               $r4SecondaryInlineSession[0],
               $r4SecondaryInlineSession[1],
               $r4SecondaryHandledDefer[0],
               $r4SecondaryHandledDefer[1],
               $r4SecondaryResetThrow[0],
               $r4SecondaryResetThrow[1],
               $r4SecondaryEncodeThrow[0],
               $r4SecondaryEncodeThrow[1],
               $r4SecondarySapiThrow,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true, true])
            ->assert();

         // # 3d) CC-R2-1: parked Response::$Pool Fiber drops $Connection immediately by refcount (0 GC cycles),
         //        and rebinding $Package->Connection inside deferred $work writes response/error to the new peer
         $ResponsePoolProp->setValue(null, []);
         gc_disable();
         $PairPark = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($PairPark === false) {
            throw new RuntimeException('Could not open parked-Fiber socket pair.');
         }
         stream_set_blocking($PairPark[0], false);
         stream_set_blocking($PairPark[1], false);
         $Sockets[] = $PairPark[0];
         $Sockets[] = $PairPark[1];
         $ConnPark = new Connection($PairPark[0], '10.8.5.1', 48501, 0, false);
         $WeakPark = WeakReference::create($ConnPark);
         $parkReq = "GET /p2a-defer-inline?q=park-refcount HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnPark, $parkReq, strlen($parkReq));
         $len = null;
         Encoder_::encode($ConnPark, $len);
         // Advance the worker Response singleton onto another connection so only the parked Fiber could retain $ConnPark
         $ConnParkNext = $open('10.8.5.2', 48502, false);
         $parkNextReq = "GET /p2a-sync?q=advance-singleton HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnParkNext, $parkNextReq, strlen($parkNextReq));
         $len = null;
         Encoder_::encode($ConnParkNext, $len);
         $ConnPark->close();
         unset($ConnPark);
         $parkedFreedNoGc = count($ResponsePoolProp->getValue(null)) >= 1 && $WeakPark->get() === null;
         unset($WeakPark);
         if ($gcWasEnabled) {
            gc_enable();
         }

         // Rebinding $Package->Connection inside deferred $work writes to $ConnB (success + catch paths)
         $ConnDefRebA = $open('10.8.6.1', 48601, false);
         $ConnDefRebB = $open('10.8.6.2', 48602, false);
         $rebindWorkTargetA = $ConnDefRebA;
         $rebindWorkTargetB = $ConnDefRebB;
         $defRebReq = "GET /p2a-defer-rebind?q=1 HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnDefRebA, $defRebReq, strlen($defRebReq));
         $len = null;
         Encoder_::encode($ConnDefRebA, $len);
         $wireRebA = (string) @fread($Peers[spl_object_id($ConnDefRebA)], 4096);
         $wireRebB = (string) @fread($Peers[spl_object_id($ConnDefRebB)], 4096);
         $deferRebindSuccessOk = $wireRebA === '' && str_contains($wireRebB, 'rebound-deferred-ok');

         $ConnDefErrA = $open('10.8.6.3', 48603, false);
         $ConnDefErrB = $open('10.8.6.4', 48604, false);
         $rebindWorkTargetA = $ConnDefErrA;
         $rebindWorkTargetB = $ConnDefErrB;
         $defErrReq = "GET /p2a-defer-rebind-throw?q=1 HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnDefErrA, $defErrReq, strlen($defErrReq));
         $len = null;
         Encoder_::encode($ConnDefErrA, $len);
         $wireErrA = (string) @fread($Peers[spl_object_id($ConnDefErrA)], 4096);
         $wireErrB = (string) @fread($Peers[spl_object_id($ConnDefErrB)], 4096);
         $deferRebindCatchOk = $wireErrA === '' && str_contains($wireErrB, '500');
         $rebindWorkTargetA = null;
         $rebindWorkTargetB = null;

         yield new Assertion(
            description: 'CC-R2-1: parked Response::$Pool Fiber drops closed Connection immediately by refcount without GC, and rebinding $Package->Connection inside deferred $work writes success and error responses to the new peer'
         )
            ->expect([$parkedFreedNoGc, $deferRebindSuccessOk, $deferRebindCatchOk])
            ->to->be([true, true, true])
            ->assert();
         // TP-R3-4: restore TCPPackages::$rebound to false after # 3d so # 5c proves the false -> true transition
         $ReboundProp->setValue(null, false);

         // # 4) Exclusions + TP-4 full 2-read Body->waiting (Content-Length + chunked) + HTTP/2 + 101 upgrade
         // 4a. Pinned SSE
         $PoolProp->setValue(null, null);
         $ConnPin = $open('10.4.0.1', 40004, false);
         $pinReq = "GET /p2a-pin?q=1 HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnPin, $pinReq, strlen($pinReq));
         $PinReq = $ConnPin->decoded;
         $len = null;
         Encoder_::encode($ConnPin, $len);
         $pinKept = $PinReq instanceof Request
            && $PinReq->pinned === true
            && $ConnPin->decoded === $PinReq
            && $PoolProp->getValue(null) === null;

         // 4b. TP-4: Content-Length Body->waiting paused, intervening sync request, then read #2 completes & pools
         $PoolProp->setValue(null, null);
         $ConnWait = $open('10.4.0.2', 40005, false);
         $waitReq = "POST /p2a-body?q=wait HTTP/1.1\r\nHost: localhost\r\nContent-Length: 20\r\n\r\npart";
         $Decoder->decode($ConnWait, $waitReq, strlen($waitReq));
         $WaitReq = $ConnWait->decoded;
         $len = null;
         $wireWait1 = Encoder_::encode($ConnWait, $len);
         $waitPaused = $wireWait1 === ''
            && $WaitReq instanceof Request
            && $WaitReq->Body->waiting === true
            && $ConnWait->decoded === $WaitReq
            && $ConnWait->Decoder !== null
            && $PoolProp->getValue(null) === null;

         // Intervening sync request on another connection while $ConnWait is paused
         $ConnIntervene = $open('10.4.0.99', 40099, false);
         $interReq = "GET /p2a-sync?q=intervene HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnIntervene, $interReq, strlen($interReq));
         $InterReqObj = $ConnIntervene->decoded;
         $interDistinct = $InterReqObj instanceof Request && $InterReqObj !== $WaitReq;
         $len = null;
         Encoder_::encode($ConnIntervene, $len);
         // Clear pool so read #2 of $ConnWait proves its own Request pools cleanly
         $PoolProp->setValue(null, null);

         $rest = '0123456789abcdef';
         $waitState2 = $ConnWait->Decoder->decode($ConnWait, $rest, strlen($rest));
         $len = null;
         $wireWait2 = Encoder_::encode($ConnWait, $len);
         $waitCompletedAndPooled = $waitPaused
            && $interDistinct
            && $waitState2 === States::Complete
            && $lastBodyInfo === ['body' => 'part0123456789abcdef', 'address' => '10.4.0.2']
            && str_contains($wireWait2, 'body:part0123456789abcdef')
            && $ConnWait->decoded === null
            && $PoolProp->getValue(null) === $WaitReq;

         // 4b2. TP-4: 2-read Transfer-Encoding: chunked completion + pool return
         $PoolProp->setValue(null, null);
         $ConnChunk = $open('10.4.0.12', 40015, false);
         $chunk1 = "POST /p2a-body?q=chunk HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n";
         $Decoder->decode($ConnChunk, $chunk1, strlen($chunk1));
         $ChunkReq = $ConnChunk->decoded;
         $len = null;
         $wireChunk1 = Encoder_::encode($ConnChunk, $len);
         $chunkPaused = $wireChunk1 === ''
            && $ChunkReq instanceof Request
            && $ChunkReq->Body->waiting === true
            && $ConnChunk->decoded === $ChunkReq
            && $ConnChunk->Decoder !== null
            && $PoolProp->getValue(null) === null;

         $chunk2 = "6\r\n world\r\n0\r\n\r\n";
         $chunkState2 = $ConnChunk->Decoder->decode($ConnChunk, $chunk2, strlen($chunk2));
         $len = null;
         $wireChunk2 = Encoder_::encode($ConnChunk, $len);
         $chunkCompletedAndPooled = $chunkPaused
            && $chunkState2 === States::Complete
            && $lastBodyInfo === ['body' => 'hello world', 'address' => '10.4.0.12']
            && str_contains($wireChunk2, 'body:hello world')
            && $ConnChunk->decoded === null
            && $PoolProp->getValue(null) === $ChunkReq;

         // 4c. HTTP/2 stream !== 0
         $PoolProp->setValue(null, null);
         $ConnH2 = $open('10.4.0.3', 40006, false);
         $H2Decoder = new Decoder_HTTP2;
         $ConnH2->Decoder = $H2Decoder;
         $ConnH2->decoded = $H2Decoder;
         $H2Req = new Request;
         $H2Req->adopt($ConnH2, 'GET', '/p2a-sync', ['host' => 'localhost'], '', 1);
         HTTP_Server_CLI::$Request = $H2Req;
         $len = null;
         Encoder_::encode($ConnH2, $len);
         $h2Untouched = $ConnH2->decoded === $H2Decoder && $PoolProp->getValue(null) === null;

         // 4d. 101 upgrade switch
         $PoolProp->setValue(null, null);
         $ConnUp = $open('10.4.0.4', 40007, false);
         $upReq = "GET /p2a-upgrade?q=1 HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n";
         $Decoder->decode($ConnUp, $upReq, strlen($upReq));
         $UpReq = $ConnUp->decoded;
         $len = null;
         $wireUp = Encoder_::encode($ConnUp, $len);
         $upgradeUntouched = $wireUp === ''
            && $UpReq instanceof Request
            && $ConnUp->decoded === $UpgradeSentinel
            && $PoolProp->getValue(null) === null;

         yield new Assertion(
            description: 'Pinned SSE, HTTP/2, and 101 upgrades never pool; 2-read Content-Length and chunked bodies stay unpooled across intervening requests, complete intact, and pool afterward'
         )
            ->expect([$pinKept, $waitCompletedAndPooled, $chunkCompletedAndPooled, $h2Untouched, $upgradeUntouched])
            ->to->be([true, true, true, true, true])
            ->assert();

         // # 5) CC-5 + TP-2 + TP-R2-6: h2c preface switch with DIRTY/populated $Pool scrubs and recycles that exact Request
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$modes = [];
         $Dirty = new Request;
         $URIProp->setValue($Dirty, '/dirty-uri');
         $Dirty->address = '192.0.2.9';
         $PeerProp->setValue($Dirty, '192.0.2.8');
         $Dirty->port = 9999;
         $Dirty->scheme = 'https';
         $Dirty->method = 'POST';
         $Dirty->protocol = 'HTTP/1.1';
         $Dirty->closeConnection = true;
         $Dirty->Header->define("Host: dirty.test\r\nX-Dirty: yes\r\n");
         $Dirty->Header->build();
         $dirtyId = spl_object_id($Dirty);
         $PoolProp->setValue(null, $Dirty);

         $ConnH2c = $open('10.5.0.1', 40008, false);
         $prefix = HTTP2::PREFACE;
         $settings = HTTP2Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $preface = "{$prefix}{$settings}";
         $Decoder->decode($ConnH2c, $preface, strlen($preface));
         $H2cPooled = $PoolProp->getValue(null);
         $h2cRecycled = $ConnH2c->decoded instanceof Decoder_HTTP2
            && $H2cPooled instanceof Request
            && spl_object_id($H2cPooled) === $dirtyId
            && $assertPoolClean($H2cPooled);

         yield new Assertion(
            description: 'CC-5/TP-2: h2c preface switch borrowing a dirty Request from $Pool clears all fields and recycles that exact instance'
         )
            ->expect($h2cRecycled)
            ->to->be(true)
            ->assert();

         // # 5b) TP-4 + PERF-2: Encoder_Testing parity (sync, replay, non-pooled deferred, Received refusal) + Encoder_ Received refusal
         SAPI::$Environment = Environments::Development;
         SAPI::$production = '';
         $PoolProp->setValue(null, null);

         $ConnTestSync = $open('10.6.0.1', 40009, false);
         $testSyncReq = "GET /p2a-sync?q=testing-enc HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnTestSync, $testSyncReq, strlen($testSyncReq));
         $TestSyncObj = $ConnTestSync->decoded;
         $len = null;
         $wireTestSync = Encoder_Testing::encode($ConnTestSync, $len);
         $testSyncOk = $TestSyncObj instanceof Request
            && $ConnTestSync->decoded === null
            && $PoolProp->getValue(null) === $TestSyncObj
            && str_contains($wireTestSync, 'sync:10.6.0.1');

         // Encoder_Testing replay hit + TP-R2-3(c): prime route cache cleanly, then prove true replay hit (0 handler calls) and clean pool
         Cache::flush();
         $hitsBeforeTestPrime = $cachedHandlerHits;
         $ConnTestPrime = $open('10.6.0.19', 40019, false);
         $Decoder->decode($ConnTestPrime, $cacheReq, strlen($cacheReq));
         $len = null;
         Encoder_Testing::encode($ConnTestPrime, $len);

         $ConnTestReplay = $open('10.6.0.2', 40010, false);
         $Decoder->decode($ConnTestReplay, $cacheReq, strlen($cacheReq));
         $len = null;
         $wireTestReplay = Encoder_Testing::encode($ConnTestReplay, $len);
         // TP-R3-5: L0 replay repeat on $ConnTestPrime (Template !== null) exercises Encoder_Testing::$ScrubAll replay path
         $Decoder->decode($ConnTestPrime, $cacheReq, strlen($cacheReq));
         $len = null;
         $wireTestL0Replay = Encoder_Testing::encode($ConnTestPrime, $len);
         $testReplayOk = $cachedHandlerHits === ($hitsBeforeTestPrime + 1)
            && $ConnTestReplay->decoded === null
            && $ConnTestPrime->Template !== null
            && $ConnTestPrime->decoded === null
            && $PoolProp->getValue(null) === $TestSyncObj
            && $assertPoolClean($PoolProp->getValue(null))
            && str_contains($wireTestReplay, 'cached-2a')
            && str_contains($wireTestL0Replay, 'cached-2a');

         // TP-R2-3(d) + TP-R3-2: Encoder_Testing sync /p2a-poison with Template === null AND Template !== null both park clean Requests (incl. late Handled _files/Bodies/Cancellation)
         Emitter::$Instance->listen(RequestEvents::Handled, $LateFilesListener);
         $ConnTestPoisonNoTpl = $open('10.6.0.20', 40020, true);
         $Decoder->decode($ConnTestPoisonNoTpl, $poisonNoTplReq, strlen($poisonNoTplReq));
         $len = null;
         Encoder_Testing::encode($ConnTestPoisonNoTpl, $len);
         $testPoisonNoTplOk = $ConnTestPoisonNoTpl->Template === null
            && $ConnTestPoisonNoTpl->decoded === null
            && $assertPoolClean($PoolProp->getValue(null));

         $ConnTestPoisonTpl = $open('10.6.0.21', 40021, true);
         $Decoder->decode($ConnTestPoisonTpl, $poisonReq, strlen($poisonReq));
         $len = null;
         Encoder_Testing::encode($ConnTestPoisonTpl, $len);
         $Decoder->decode($ConnTestPoisonTpl, $poisonReq, strlen($poisonReq));
         $len = null;
         Encoder_Testing::encode($ConnTestPoisonTpl, $len);
         Emitter::$Instance->forget(RequestEvents::Handled, $LateFilesListener);
         $testPoisonTplOk = $ConnTestPoisonTpl->Template !== null
            && $ConnTestPoisonTpl->decoded === null
            && $assertPoolClean($PoolProp->getValue(null));

         // Encoder_Testing deferred exit MUST NOT pool (SEC-1 parity)
         $PoolProp->setValue(null, null);
         $ConnTestDef = $open('10.6.0.3', 40011, false);
         $testDefReq = "GET /p2a-defer-inline?q=1 HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $Decoder->decode($ConnTestDef, $testDefReq, strlen($testDefReq));
         $TestDefObj = $ConnTestDef->decoded;
         $len = null;
         $wireTestDef = Encoder_Testing::encode($ConnTestDef, $len);
         $testDefNotPooled = $wireTestDef === ''
            && $TestDefObj instanceof Request
            && $ConnTestDef->decoded === $TestDefObj
            && $PoolProp->getValue(null) === null;

         // PERF-2: Received HTTP/1 listener refusal recycles cleanly on both Encoder_ and Encoder_Testing
         $RefuseListener = static function (): void {
            throw new Refusal('budget-test');
         };
         Emitter::$Instance->listen(RequestEvents::Received, $RefuseListener);
         $Listeners[] = $RefuseListener;

         $PoolProp->setValue(null, null);
         $ConnRefProd = $open('10.6.0.4', 40012, false);
         $refReq = "GET /p2a-sync?q=refuse HTTP/1.1\r\nHost: refuse.test\r\n\r\n";
         $Decoder->decode($ConnRefProd, $refReq, strlen($refReq));
         $RefProdObj = $ConnRefProd->decoded;
         $len = null;
         Encoder_::encode($ConnRefProd, $len);
         $refProdOk = $RefProdObj instanceof Request
            && $ConnRefProd->decoded === null
            && $PoolProp->getValue(null) === $RefProdObj
            && $RefProdObj->Header->fields === []
            && $RefProdObj->address === '';

         $PoolProp->setValue(null, null);
         $ConnRefTest = $open('10.6.0.5', 40016, false);
         $Decoder->decode($ConnRefTest, $refReq, strlen($refReq));
         $RefTestObj = $ConnRefTest->decoded;
         $len = null;
         Encoder_Testing::encode($ConnRefTest, $len);
         $refTestOk = $RefTestObj instanceof Request
            && $ConnRefTest->decoded === null
            && $PoolProp->getValue(null) === $RefTestObj
            && $RefTestObj->Header->fields === []
            && $RefTestObj->address === '';

         Emitter::$Instance->forget(RequestEvents::Received, $RefuseListener);
         $Listeners = [];

         yield new Assertion(
            description: 'TP-4/PERF-2/TP-R2-3: Encoder_Testing mirrors sync/poison/replay/non-pooled-deferred parity, and Received HTTP/1 refusals recycle clean Requests on both encoders'
         )
            ->expect([$testSyncOk, $testReplayOk, $testPoisonNoTplOk, $testPoisonTplOk, $testDefNotPooled, $refProdOk, $refTestOk])
            ->to->be([true, true, true, true, true, true, true])
            ->assert();

         // # 5c) CC-3 + TP-R2-2 + CC-R2-2 + CC-R2-4 + TP-R3-1 + TP-R3-3 + TP-R3-4 + TP-R3-5:
         //       peer rebinding across Decoder_ (incl. L1/L0 cacheable repeat), Frame::resolve(),
         //       Request::decode()/adopt(), Decoder_HTTP2 (pre-decode bind), Encoder_HTTP2, Response, and Exchange
         $reboundBefore = $ReboundProp->getValue(null);
         $ConnRebindA = $open('10.7.0.1', 47001, false);
         $ConnRebindB = $open('10.7.0.2', 47002, true);
         $ConnRebindA->Connection = $ConnRebindB;
         $reboundFlagFlipped = $reboundBefore === false && $ReboundProp->getValue(null) === true;

         $absHttps = "GET https://rebound.test/p2a-sync?q=rebind HTTP/1.1\r\nHost: rebound.test\r\n\r\n";
         $stateRebind = $Decoder->decode($ConnRebindA, $absHttps, strlen($absHttps));
         $RebindReq = $ConnRebindA->decoded;
         $rebindDecodeOk = $stateRebind === States::Complete
            && $RebindReq instanceof Request
            && $RebindReq->address === '10.7.0.2'
            && $RebindReq->peer === '10.7.0.2'
            && $RebindReq->port === 47002
            && $RebindReq->scheme === 'https';

         // TP-R2-2: query-free cacheable repeat hits L0 & L1 under rebound TLS peer (kills reverting Decoder_.php:166)
         $absCacheable = "GET https://rebound.test/p2a-rebind HTTP/1.1\r\nHost: rebound.test\r\n\r\n";
         $Decoder->decode($ConnRebindA, $absCacheable, strlen($absCacheable));
         $ConnRebindA->decoded = null;
         $Decoder->decode($ConnRebindA, $absCacheable, strlen($absCacheable));
         $RebindL0Req = $ConnRebindA->decoded;
         $rebindL0Ok = $ConnRebindA->Template !== null
            && $RebindL0Req instanceof Request
            && $RebindL0Req->address === '10.7.0.2'
            && $RebindL0Req->port === 47002
            && $RebindL0Req->scheme === 'https';

         $ConnRebindC = $open('10.7.0.3', 47003, false);
         $ConnRebindC->Connection = $ConnRebindB;
         $Decoder->decode($ConnRebindC, $absCacheable, strlen($absCacheable));
         $RebindL1Req = $ConnRebindC->decoded;
         $rebindL1Ok = $ConnRebindC->Template !== null
            && $RebindL1Req instanceof Request
            && $RebindL1Req->address === '10.7.0.2'
            && $RebindL1Req->port === 47002
            && $RebindL1Req->scheme === 'https';

         $AdoptReq = new Request;
         $AdoptReq->adopt($ConnRebindA, 'GET', '/h2-rebind', ['host' => 'rebound.test'], '', 3);
         $rebindAdoptOk = $AdoptReq->address === '10.7.0.2'
            && $AdoptReq->peer === '10.7.0.2'
            && $AdoptReq->port === 47002
            && $AdoptReq->scheme === 'https';

         // CC-R2-2 + TP-R3-1: Decoder_HTTP2 attach()/watch()/watch-cb/deny()/expire()/guard()/schedule()/schedule-cb bind() BEFORE Decoder_HTTP2::decode()
         $ConnH2RebA = $open('10.7.1.1', 47101, false);
         $ConnH2RebB = $open('10.7.1.2', 47102, false);
         $ConnH2RebB->status = Connections::STATUS_CLOSING;
         $ConnH2RebA->Connection = $ConnH2RebB;

         $H2TimerProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
         $H2ScheduledProp = new ReflectionProperty(Decoder_HTTP2::class, 'scheduled');
         $H2PackageProp = new ReflectionProperty(Decoder_HTTP2::class, 'Package');
         $H2HandshakeProp = new ReflectionProperty(Decoder_HTTP2::class, 'handshakeDeadline');
         $H2IdleProp = new ReflectionProperty(Decoder_HTTP2::class, 'idleDeadline');
         $H2ClosingProp = new ReflectionProperty(Decoder_HTTP2::class, 'closing');
         $H2Attach = new ReflectionMethod(Decoder_HTTP2::class, 'attach');
         $H2Watch = new ReflectionMethod(Decoder_HTTP2::class, 'watch');
         $H2Expire = new ReflectionMethod(Decoder_HTTP2::class, 'expire');
         $H2Guard = new ReflectionMethod(Decoder_HTTP2::class, 'guard');
         $H2Schedule = new ReflectionMethod(Decoder_HTTP2::class, 'schedule');
         $H2Check = new ReflectionMethod(Decoder_HTTP2::class, 'check');

         // attach() with $settled = true (never enters watch()) MUST call bind() directly
         $H2AttachSettled = new Decoder_HTTP2;
         $H2AttachSettled->settled = true;
         $unbindH2();
         $H2Attach->invoke($H2AttachSettled, $ConnH2RebA);
         $h2AttachBound = $H2BoundProp->getValue(null) === true && $H2TimerProp->getValue($H2AttachSettled) === 0;

         // watch() entry + watch() timer callback on rebound STATUS_CLOSING peer
         $H2Reb = new Decoder_HTTP2;
         $H2PackageProp->setValue($H2Reb, $ConnH2RebA);
         $unbindH2();
         $H2Watch->invoke($H2Reb);
         $h2WatchEntryBound = $H2BoundProp->getValue(null) === true && $H2TimerProp->getValue($H2Reb) === 0;

         $ConnH2WatchA = $open('10.7.1.3', 47103, false);
         $ConnH2WatchB = $open('10.7.1.4', 47104, false);
         $ConnH2WatchB->status = Connections::STATUS_CLOSING;
         $H2WatchCb = new Decoder_HTTP2;
         $H2PackageProp->setValue($H2WatchCb, $ConnH2WatchA);
         $H2WatchCb->settled = false;
         $H2HandshakeProp->setValue($H2WatchCb, (int) hrtime(true));
         $H2Watch->invoke($H2WatchCb);
         $watchArmed = $H2TimerProp->getValue($H2WatchCb) > 0;
         $ConnH2WatchA->Connection = $ConnH2WatchB;
         $unbindH2();
         $watchStopTimer = $Select->defer((int) hrtime(true), static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->cancel($watchStopTimer);
         $h2WatchBound = $h2WatchEntryBound
            && $watchArmed
            && $H2TimerProp->getValue($H2WatchCb) === 0
            && $H2BoundProp->getValue(null) === true
            && $ConnH2WatchA->rejected === false
            && $H2HandshakeProp->getValue($H2WatchCb) > 0
            && $H2ClosingProp->getValue($H2WatchCb) === false;

         // deny(1, 500): rebound peer is STATUS_CLOSING so deny() emits exact 10-byte HEADERS only (no 13-byte RST_STREAM),
         // plus standalone deny() (Package === null) and check() directly prove their own pre-decode bind() guards
         $unbindH2();
         $H2Reb->Streams[1] = new H2Stream(1, 65535, 65535, $H2Reb->Bodies);
         $H2Reb->opened = 1;
         $H2Reb->outbox = '';
         $H2Reb->deny(1, 500);
         $h2DenyRebBound = $H2BoundProp->getValue(null) === true
            && strlen($H2Reb->outbox) === 10;
         $H2NoPkg = new Decoder_HTTP2;
         $unbindH2();
         $H2NoPkg->deny(1, 500);
         $h2DenyNoPkgBound = $H2BoundProp->getValue(null) === true && strlen($H2NoPkg->outbox) === 10;
         $unbindH2();
         $h2CheckBound = $H2Check->invoke(null, $ConnH2RebA) === false && $H2BoundProp->getValue(null) === true;
         $h2DenyBound = $h2DenyRebBound && $h2DenyNoPkgBound && $h2CheckBound;

         // expire() & guard(): active Ownership owner on rebound $ConnH2OwnB ONLY (none on $ConnH2OwnA) suppresses idle fail()
         $ConnH2OwnA = $open('10.7.1.5', 47105, false);
         $ConnH2OwnB = $open('10.7.1.6', 47106, false);
         $ConnH2OwnA->Connection = $ConnH2OwnB;
         $H2ScopeOwner = new class implements Disconnecting {
            public function disconnect (): void {}
         };
         Ownership::attach($ConnH2OwnB, $H2ScopeOwner);

         $H2Own = new Decoder_HTTP2;
         $H2PackageProp->setValue($H2Own, $ConnH2OwnA);
         $H2Own->settled = true;
         $H2IdleProp->setValue($H2Own, 1);
         $unbindH2();
         $H2Expire->invoke($H2Own);
         $h2ExpireBound = $H2BoundProp->getValue(null) === true
            && $ConnH2OwnA->rejected === false
            && $H2IdleProp->getValue($H2Own) === 0;

         $H2IdleProp->setValue($H2Own, 1);
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         $unbindH2();
         $H2Guard->invoke($H2Own, $ConnH2OwnA);
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $h2GuardBound = $H2BoundProp->getValue(null) === true
            && $ConnH2OwnA->rejected === false
            && $H2IdleProp->getValue($H2Own) === 0;

         Ownership::detach($ConnH2OwnB, $H2ScopeOwner);

         // schedule() & schedule() callback: seeded parked stream + outbox must NOT drain or flush to $ConnH2SchedA when rebound to STATUS_CLOSING peer
         $ConnH2SchedA = $open('10.7.1.7', 47107, false);
         $ConnH2SchedB = $open('10.7.1.8', 47108, false);
         $ConnH2SchedB->status = Connections::STATUS_CLOSING;
         $ConnH2SchedA->Connection = $ConnH2SchedB;
         $H2Sched = new Decoder_HTTP2;
         $H2PackageProp->setValue($H2Sched, $ConnH2SchedA);
         $ParkedH2Stream = new H2Stream(1, 65535, 65535, $H2Sched->Bodies);
         $ParkedH2Stream->ended = true;
         $ParkedH2Stream->backlog = 'parked-h2-payload';
         $H2Sched->Streams[1] = $ParkedH2Stream;
         $H2Sched->opened = 1;
         $H2Sched->outbox = 'ctrl';
         $unbindH2();
         $H2Schedule->invoke($H2Sched);
         $h2ScheduleBound = $H2BoundProp->getValue(null) === true;
         $unbindH2();
         $schedTimer = $Select->defer((int) hrtime(true), static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->cancel($schedTimer);
         $schedBytesA = (string) @fread($Peers[spl_object_id($ConnH2SchedA)], 4096);
         $h2ScheduleCbBound = $H2BoundProp->getValue(null) === true
            && $H2ScheduledProp->getValue($H2Sched) === false
            && $ParkedH2Stream->backlog === 'parked-h2-payload'
            && $schedBytesA === ''
            && $H2Sched->outbox === 'ctrl';

         // TP-R4-4: disconnect() pre-decode bind() writes GOAWAY to the rebound peer socket (kills Decoder_HTTP2.php:1514)
         $ConnH2DiscA = $open('10.7.1.9', 47109, false);
         $ConnH2DiscB = $open('10.7.1.10', 47110, false);
         $ConnH2DiscA->Connection = $ConnH2DiscB;
         $H2Disc = new Decoder_HTTP2;
         $H2PackageProp->setValue($H2Disc, $ConnH2DiscA);
         $unbindH2();
         $H2Disc->disconnect();
         $discBytesA = (string) @fread($Peers[spl_object_id($ConnH2DiscA)], 4096);
         $discBytesB = (string) @fread($Peers[spl_object_id($ConnH2DiscB)], 4096);
         $expectedGoaway = HTTP2Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, "\x00\x00\x00\x00\x00\x00\x00\x00");
         $h2DisconnectBound = $H2BoundProp->getValue(null) === true
            && $discBytesA === ''
            && $discBytesB === $expectedGoaway;

         $h2DecoderRebindOk = $h2AttachBound
            && $h2WatchBound
            && $h2DenyBound
            && $h2ExpireBound
            && $h2GuardBound
            && $h2ScheduleBound
            && $h2ScheduleCbBound
            && $h2DisconnectBound;

         // CC-R2-4 + TP-R2-2: Encoder_HTTP2::frame() skips $Package->Connection on $Stream === null (uninitialized standalone TCPPackages)
         //                    AND honors rebound closed peer on an open stream
         $UninitH2Pkg = new class extends TCPPackages {
            public function __construct () {}
         };
         $H2Reset = new Decoder_HTTP2;
         $H2Reset->outbox = 'ctrl';
         $UninitH2Pkg->decoded = $H2Reset;
         $H2NullStreamReq = new Request;
         $H2NullStreamReq->stream = 99;
         $h2NullLen = null;
         $h2NullWire = Encoder_HTTP2::frame(new Response(body: 'ignored'), 200, $H2NullStreamReq, [], $UninitH2Pkg, $h2NullLen);
         $h2UninitNullStreamOk = $h2NullWire === 'ctrl' && $h2NullLen === 4;

         $H2Open = new Decoder_HTTP2;
         $H2Open->Streams[1] = new H2Stream(1, 65535, 65535, $H2Open->Bodies);
         $H2Open->opened = 1;
         $ConnH2RebA->decoded = $H2Open;
         $H2OpenReq = new Request;
         $H2OpenReq->stream = 1;
         $h2OpenLen = null;
         $h2OpenWire = Encoder_HTTP2::frame(new Response(body: 'ok'), 200, $H2OpenReq, [], $ConnH2RebA, $h2OpenLen);
         $h2EncoderRebindOk = $h2UninitNullStreamOk && $h2OpenWire === '' && $h2OpenLen === 0;

         // TP-R2-2: Response::hint() and Response::transfer() honor peer rebinding
         $ConnResA = $open('10.7.2.1', 47201, false);
         $ConnResB = $open('10.7.2.2', 47202, false);
         $ConnResA->Connection = $ConnResB;
         $HintReq = new Request;
         $HintReq->protocol = 'HTTP/1.1';
         $HintRes = new Response;
         $HintRes->reset($ConnResA, $HintReq);
         $HintRes->hint('</app.css>; rel=preload; as=style');
         $hintA = (string) @fread($Peers[spl_object_id($ConnResA)], 4096);
         $hintB = (string) @fread($Peers[spl_object_id($ConnResB)], 4096);
         $responseHintRebindOk = $hintA === '' && str_contains($hintB, '103 Early Hints');

         $UpgradedPeer = null;
         $TransferRes = new Response;
         $TransferRes->reset($ConnResA, $HintReq);
         $TransferRes->upgrade($UpgradeProtocol);
         $switched = $TransferRes->transfer($ConnResA, null);
         $responseTransferRebindOk = $switched && $UpgradedPeer === $ConnResB;
         $UpgradedPeer = null;

         // TP-R2-2 + TP-R3-5: Exchange::finish() honors rebound peer status (STATUS_CLOSING skips immediate Hold release)
         $ConnExA = $open('10.7.3.1', 47301, false);
         $ConnExB = $open('10.7.3.2', 47302, false);
         $ConnExB->status = Connections::STATUS_CLOSING;
         $ConnExA->Connection = $ConnExB;
         $HoldDec = new Decoder_Holding;
         $ConnExA->Decoder = $HoldDec;
         $ExReb = new Exchange;
         $ExReb->hold($Select, $ConnExA, $HoldDec, false, new Cancellation);
         $ExReb->finish(200);
         $exTimer = $Select->defer((int) hrtime(true), static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->cancel($exTimer);
         $exchangeRebindOk = $ConnExA->Decoder === $HoldDec;

         yield new Assertion(
            description: 'CC-3/TP-R2-2/CC-R2-2/CC-R2-4: peer rebinding is honored across Decoder_ (incl. L0/L1), Frame, Request, Decoder_HTTP2 pre-decode bind, Encoder_HTTP2 (incl. uninit null-stream), Response, and Exchange'
         )
            ->expect([
               $reboundFlagFlipped,
               $rebindDecodeOk,
               $rebindL0Ok,
               $rebindL1Ok,
               $rebindAdoptOk,
               $h2DecoderRebindOk,
               $h2EncoderRebindOk,
               $responseHintRebindOk,
               $responseTransferRebindOk,
               $exchangeRebindOk,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true])
            ->assert();

         // # 6) Strict SemVer PATCH BC: all new Phase 2A symbols across touched HTTP classes are private
         $patchBcOk = $PoolProp->isPrivate()
            && $TaintedProp->isPrivate()
            && new ReflectionProperty(Decoder_::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Encoder_::class, 'Pool')->isPrivate()
            && new ReflectionProperty(Encoder_::class, 'Tainted')->isPrivate()
            && new ReflectionProperty(Encoder_::class, 'Scrub')->isPrivate()
            && new ReflectionProperty(Encoder_::class, 'ScrubAll')->isPrivate()
            && new ReflectionProperty(Encoder_::class, 'deferrals')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'Pool')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'Tainted')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'Scrub')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'ScrubAll')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'deferrals')->isPrivate()
            && new ReflectionProperty(Encoder_Testing::class, 'bound')->isPrivate()
            && new ReflectionMethod(Encoder_Testing::class, 'bind')->isPrivate()
            && new ReflectionMethod(Request::class, 'clear')->isPrivate()
            && new ReflectionMethod(Request::class, 'bind')->isPrivate()
            && new ReflectionProperty(Request::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Request::class, 'reboundBound')->isPrivate()
            && new ReflectionProperty(Frame::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Frame::class, 'reboundBound')->isPrivate()
            && new ReflectionProperty(Decoder_HTTP2::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Encoder_HTTP2::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Encoder_HTTP2::class, 'reboundBound')->isPrivate()
            && new ReflectionMethod(Encoder_HTTP2::class, 'bind')->isPrivate()
            && new ReflectionProperty(Response::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Response::class, 'reboundBound')->isPrivate()
            && new ReflectionProperty(Response::class, 'deferrals')->isPrivate()
            && new ReflectionMethod(Response::class, 'alias')->isPrivate()
            && new ReflectionProperty(Exchange::class, 'rebound')->isPrivate()
            && new ReflectionProperty(Exchange::class, 'reboundBound')->isPrivate();

         yield new Assertion(
            description: 'Strict SemVer PATCH BC: every new symbol across all touched HTTP classes is strictly private'
         )
            ->expect($patchBcOk)
            ->to->be(true)
            ->assert();
      }
      finally {
         $UpgradedPeer = null;
         $failSessionSave = false;
         if ($gcWasEnabled) {
            gc_enable();
         }
         else {
            gc_disable();
         }
         foreach ($Listeners as $Listener) {
            Emitter::$Instance->forget(RequestEvents::Received, $Listener);
         }
         if ($LateFilesListener !== null) {
            Emitter::$Instance->forget(RequestEvents::Handled, $LateFilesListener);
         }
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {}
         }
         foreach ($ExtraLoops as $ExtraLoop) {
            try {
               $ExtraLoop->destroy();
            }
            catch (Throwable) {}
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {}
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         Cache::flush();
         SessionHandler::$instance = $OldSessionHandler;
         Throwables::$reporters = $OldReporters;
         $PoolProp->setValue(null, $savedPool);
         $TaintedProp->setValue(null, $savedTainted);
         $ReboundProp->setValue(null, $oldRebound);
         if ($oldH2Bound) {
            $bindH2();
         }
         else {
            $unbindH2();
         }
         $EncoderGuardedProp->setValue(null, $oldEncoderGuarded);
         $EncoderDeferralsProp->setValue(null, $oldEncoderDeferrals);
         $EncoderTestingDeferralsProp->setValue(null, $oldEncoderTestingDeferrals);
         $ResponseDeferralsProp->setValue(null, $oldResponseDeferrals);
         $SapiKeyProp->setValue(null, $oldSapiKey);
         $SharedWireProp->setValue(null, $oldSharedWire);
         $SharedWireStatusProp->setValue(null, $oldSharedWireStatus);
         $SharedWireHeaderProp->setValue(null, $oldSharedWireHeader);
         $SharedWireBodyProp->setValue(null, $oldSharedWireBody);
         Request::$allowedHosts = $oldAllowedHosts;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$production = $oldProduction;
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         else if (isSet(HTTP_Server_CLI::$Response)) {
            $ResponsePkgProp->setValue(HTTP_Server_CLI::$Response, null);
         }
         if ($OldWpiRouter !== null) {
            $WPI->Router = $OldWpiRouter;
         }
         else {
            unset($WPI->Router);
         }
         if ($OldWpiRequest !== null) {
            $WPI->Request = $OldWpiRequest;
         }
         else {
            unset($WPI->Request);
         }
         if ($OldWpiResponse !== null) {
            $WPI->Response = $OldWpiResponse;
         }
         else {
            unset($WPI->Response);
         }
         if ($OldWpiServer !== null) {
            $WPI->Server = $OldWpiServer;
         }
         else {
            unset($WPI->Server);
         }
         $ResponsePoolProp->setValue(null, $OldResponsePool);
         $LangContextsProp->setValue(null, $OldLangContexts);
         HTTP_Server_CLI::$enableHTTP2 = $oldEnableH2;
         HTTP_Server_CLI::$protocols = $oldProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
         $Live = [];
         $ExtraLoops = [];
         $Select = null;
         gc_collect_cycles();
         if ($OldOwnershipScopes === null) {
            $OwnershipScopesProp->setValue(null, null);
         }
      }
   })
);
