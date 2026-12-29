<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit\EvictionGuards;


use const BOOTGLY_ROOT_BASE;
use const INF;
use const NAN;
use const PHP_BINARY;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_map;
use function assert;
use function count;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function file_put_contents;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function is_array;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function proc_close;
use function proc_open;
use function rmdir;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function trim;
use function unlink;
use Closure;
use Error;
use Fiber;
use Generator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Resources\Storage\Drivers\S3\Writer as S3Writer;
use Bootgly\ABI\Templates\Template;
use Bootgly\ACI\Events\Abandonment;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Database\Announcements;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\KV as KVDatabase;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events as SQLEvents;
use Bootgly\ADI\Databases\SQL\Operation as SQLOperation;
use Bootgly\ADI\Databases\SQL\Transaction;
use Bootgly\ADI\Databases\SQL\Transaction\Events as TxEvents;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP\Skills;
use Bootgly\API\Security\JWT\Cache as JWTCache;
use Bootgly\API\Security\JWT\Remote as JWTRemote;
use Bootgly\API\Security\JWT\Remote\Response as JWTResponse;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Grant;
use Bootgly\API\Security\OAuth\Remote as OAuthRemote;
use Bootgly\API\Security\OAuth\Remote\Request as OAuthRequest;
use Bootgly\API\Security\OAuth\Remote\Response as OAuthResponse;
use Bootgly\API\Security\OAuth\Store as OAuthStore;
use Bootgly\WPI as WPIContainer;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream as HTTP2Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\KV;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\S3;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


/**
 * Deterministic unit & real-wiring pins for Pre-Phase 3 (`Eviction`) lifecycle & contract guards:
 * - TD-09 (M16): Evictions WeakMap `$Context` identity guard against pooled-Fiber reuse;
 * - L2 (F-CS-9): `Evictions::$grace` validation (`NAN`, `INF`, `<= 0`, huge finite clamp);
 * - F2 (F-CS-1) & F2b: `Evictions::evict()` accounting inside `Buffers(Shares::Inbound)` and
 *   real `Request::clean(release: false)` preserving body reservation while unlinking temp files;
 * - F4, F5, F12 & R2-SDB-3: real `Response::defer(..., evict: true)` + `Response::wait($Readiness)`
 *   honoring deadlines across running/suspended cancel inside and outside `Announcements::interject()`;
 * - F1 (DB-1) & R2-TD-02: `Eviction` trace trimming AND `Select` refcount destruction with user
 *   `RuntimeException` pinned in `finally` under `gc_disable()`;
 * - F3: real `Response::loop()` errored HTTP/2 path preserving `$H2->outbox` when cancelled during `seal()`;
 * - F4 & R2-SDB-4: real `HTTP` listener-batch abort on postponed `Eviction` and real `S3` refusal before wire;
 * - F9, F10 & R2-TD-04: `MCP::report()`, `JWT`/`OAuth`, real `View::render()` `Abandonment` unwrap,
 *   real `Response::hint()` socketpair guard, and real `FiberError` refusal-cap termination;
 * - R2-SDB-1, R2-SDB-2 & R2-SDB-5: `Database::finish()` skipping unsent `Queued` ops, shared `Database`
 *   cross-generation isolation + `relay()` deduplication, and `Evictions::$pending` RAII GC self-heal.
 */
return new Test(
   description: 'Eviction: WeakMap context identity, grace bounds, Buffers/clean, real Readiness/HTTP2/HTTP/S3/View/hint/FiberError wiring, and Database/pending guards',
   test: new Assertions(Case: function (): Generator {
      $EventProp = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
      $hadEvent = $EventProp->isInitialized();
      $OldEvent = $hadEvent ? TCP_Server_CLI::$Event : null;
      $oldBudget = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldGrace = Evictions::$grace;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldTemplatePath = Template::$path;
      $oldTemplateLayout = Template::$layout;
      $WPI = WPI;
      $WPIBackup = [];
      foreach (['Router' => Router::class, 'Request' => Request::class, 'Response' => Response::class] as $prop => $class) {
         $Prop = new ReflectionProperty(WPIContainer::class, $prop);
         if ($Prop->isInitialized($WPI)) {
            $WPIBackup[$prop] = $Prop->getValue($WPI);
         }
         else {
            $Prop->setValue($WPI, new $class);
         }
      }
      $Sockets = [];

      $Peers = new class implements Connections {
         public function connect (): bool
         {
            return false;
         }
      };

      // ! Build a real Response + Connection + decoded Request on a non-blocking Unix socket pair
      $Bind = static function (string $head = "GET /guard HTTP/1.1\r\nHost: localhost\r\n\r\n") use (&$Sockets): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Pair !== false);
         [$ServerSocket, $ClientSocket] = $Pair;
         stream_set_blocking($ServerSocket, false);
         stream_set_blocking($ClientSocket, false);
         $Sockets[] = $ServerSocket;
         $Sockets[] = $ClientSocket;

         $DecodeConnection = (new ReflectionClass(Connection::class))->newInstanceWithoutConstructor();
         $DecodeConnection->ip = '127.0.0.1';
         $DecodeConnection->port = 41162;
         $DecodeConnection->encrypted = false;
         $DecodeConnection->writes = 1;
         $DecodePackage = new class extends TCPPackages {
            public function __construct () {}

            public function reject (string $raw): void
            {
               throw new RuntimeException("Unexpected 1.162 head rejection: {$raw}");
            }
         };
         $DecodePackage->Connection = $DecodeConnection;

         $Request = new Request;
         $Request->reset();
         $Request->decode($DecodePackage, $head, strlen($head));

         $Connection = new Connection($ServerSocket, '127.0.0.1', 41200 + count($Sockets));
         $Response = new Response;
         $Response->reset($Connection, $Request);

         return [$Response, $Connection, $Request, $ClientSocket];
      };

      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];

         // # 1) TD-09 (M16): WeakMap `$Context` identity guard on pooled-Fiber reuse
         $Select = new Select($Peers);
         $Select->loop = true;
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$maxWorkerPendingBytes = 8 * 1024 * 1024;
         Evictions::$grace = 5;

         $Fiber = new Fiber(static function (): void {
            Fiber::suspend();
            Fiber::suspend();
         });
         $Fiber->start();

         $ContextA = new stdClass;
         $ContextB = new stdClass;
         $Parked = new stdClass;
         $Enter = static function (object $Context): void {};
         $Leave = static function (object $Context, Fiber $F, null|Cancellation $C): void {};
         $Clear = static function (object $Context): void {};
         $AdmitA = static fn (object $Context, null|Fiber $F): false|array => false;
         $AdmitB = static fn (object $Context, null|Fiber $F): false|array => $F === null ? false : [true, null];

         $admittedA = Evictions::evict($Fiber, $ContextA, $Enter, $Leave, $Parked, $AdmitA, $Clear, 0, 65_536);
         Evictions::finish($Fiber, $ContextA);
         $admittedB = Evictions::evict($Fiber, $ContextB, $Enter, $Leave, $Parked, $AdmitB, $Clear, 0, 65_536);

         // @ Tick once: ContextA's stale deferred callback returns false from AdmitA,
         //   must NOT erase ContextB's live entry in Evictions::$Fibers!
         $Select->defer(microtime(true) + 0.01, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop();

         $countAfterReuse = Evictions::count();
         Evictions::finish($Fiber, $ContextB);
         $countAfterFinish = Evictions::count();

         yield assert(
            assertion: $admittedA === true
               && $admittedB === true
               && $countAfterReuse === 1
               && $countAfterFinish === 0,
            description: 'TD-09 (M16): stale deferred callback from reused Fiber never erases newer Context entry: '
               . json_encode([$admittedA, $admittedB, $countAfterReuse, $countAfterFinish])
         );

         // # 2) L2 (F-CS-9): NAN, INF, 0, negative rejected cleanly; huge finite clamped
         $Select2 = new Select($Peers);
         $Select2->loop = true;
         TCP_Server_CLI::$Event = $Select2;
         $Fiber2 = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $Fiber2->start();
         $Context2 = new stdClass;

         $graceResults = [];
         foreach (['nan' => NAN, 'inf' => INF, 'zero' => 0, 'neg' => -5] as $label => $value) {
            Evictions::$grace = $value;
            $graceResults[$label] = Evictions::evict($Fiber2, $Context2, $Enter, $Leave, $Parked, $AdmitB, $Clear, 0, 65_536);
         }
         Evictions::$grace = 1e20;
         $graceResults['huge'] = Evictions::evict($Fiber2, $Context2, $Enter, $Leave, $Parked, $AdmitB, $Clear, 0, 65_536);
         Evictions::finish($Fiber2, $Context2);
         Evictions::$grace = 5;

         yield assert(
            assertion: $graceResults === ['nan' => false, 'inf' => false, 'zero' => false, 'neg' => false, 'huge' => true]
               && Evictions::count() === 0
               && TCP_Server_CLI::$pendingBytes === 0,
            description: 'L2 (F-CS-9): non-finite or non-positive grace rejected cleanly and huge finite grace clamped: '
               . json_encode([$graceResults, Evictions::count(), TCP_Server_CLI::$pendingBytes])
         );

         // # 3) F2 (F-CS-1): Evictions charges inside Buffers(Shares::Inbound) and respects 50% Inbound cap
         TCP_Server_CLI::$maxWorkerPendingBytes = 262_144; // 256 KiB total -> 128 KiB Inbound share
         $Select3 = new Select($Peers);
         $Select3->loop = true;
         TCP_Server_CLI::$Event = $Select3;
         $Fibers3 = [];
         $Contexts3 = [];
         $admits3 = [];
         for ($i = 0; $i < 3; $i++) {
            $F = new Fiber(static function (): void {
               Fiber::suspend();
            });
            $F->start();
            $C = new stdClass;
            $Fibers3[] = $F;
            $Contexts3[] = $C;
            $admits3[] = Evictions::evict($F, $C, $Enter, $Leave, $Parked, $AdmitB, $Clear, 0, 65_536);
         }
         $inboundAtCap = Buffers::measure(Shares::Inbound);
         $pendingAtCap = TCP_Server_CLI::$pendingBytes;
         for ($i = 0; $i < 3; $i++) {
            Evictions::finish($Fibers3[$i], $Contexts3[$i]);
         }
         $pendingAfterRelease = TCP_Server_CLI::$pendingBytes;
         TCP_Server_CLI::$maxWorkerPendingBytes = 8 * 1024 * 1024;

         yield assert(
            assertion: $admits3 === [true, true, false]
               && $inboundAtCap === 131_072
               && $pendingAtCap === 131_072
               && $pendingAfterRelease === 0,
            description: 'F2 (F-CS-1): Evictions accounts inside Buffers(Shares::Inbound), caps at 50% Inbound share, and releases to 0: '
               . json_encode([$admits3, $inboundAtCap, $pendingAtCap, $pendingAfterRelease])
         );

         // # 4) F4/F5/F12 & R2-SDB-3: REAL Response::defer(..., evict: true) + Response::wait($Readiness)
         //   honoring deadlines across suspended cancel in listener, running cancel in listener,
         //   and running cancel outside listener (zero stdClass stubs!)
         $Select4 = new Select($Peers);
         $Select4->loop = true;
         TCP_Server_CLI::$Event = $Select4;
         $Never = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Never !== false);
         $Sockets[] = $Never[0];
         $Sockets[] = $Never[1];

         $realWaitLog = [];
         $done4 = 0;
         $finishOne4 = static function () use (&$done4, $Select4): void {
            if (++$done4 >= 3) {
               $Select4->loop = false;
            }
         };

         // 4a) Suspended cancel inside Announcements::interject() while parked in wait($Readiness)
         [$Resp4a] = $Bind();
         $Resp4a->defer(static function (Response $Deferred) use ($Never, &$realWaitLog, $finishOne4): void {
            $Listener = static function () use ($Deferred, $Never, &$realWaitLog): void {
               $t0 = hrtime(true);
               $Deferred->wait(Readiness::read($Never[0], microtime(true) + 0.16));
               $realWaitLog['susp_ms'] = (hrtime(true) - $t0) / 1e6;
               $realWaitLog['susp_parked'] = $Deferred->parked;
            };
            Emitter::$Instance->listen(SQLEvents::Connected, $Listener);
            try {
               Announcements::interject(SQLEvents::Connected);
            }
            finally {
               Emitter::$Instance->forget(SQLEvents::Connected, $Listener);
            }

            try {
               $Deferred->wait();
               $realWaitLog['susp_outer'] = 'none';
            }
            catch (Eviction) {
               $realWaitLog['susp_outer'] = Eviction::class;
            }
            $finishOne4();
         }, evict: true);
         $Cancel4a = (new ReflectionProperty(Response::class, 'Cancellation'))->getValue($Resp4a);
         assert($Cancel4a instanceof Cancellation);
         $Select4->defer(microtime(true) + 0.02, static function () use ($Cancel4a): void {
            $Cancel4a->cancel();
         });

         // 4b) Running cancel inside Announcements::interject() followed by wait($Readiness)
         [$Resp4b] = $Bind();
         $Resp4b->defer(static function (Response $Deferred) use ($Never, &$realWaitLog, $finishOne4): void {
            $Deferred->wait();
            $Listener = static function () use ($Deferred, $Never, &$realWaitLog): void {
               /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
               $Self = Fiber::getCurrent();
               Cancellation::fetch($Self)?->cancel();
               $realWaitLog['run_listener_postponed'] = Evictions::check($Self);
               $t0 = hrtime(true);
               $Deferred->wait(Readiness::read($Never[0], microtime(true) + 0.16));
               $realWaitLog['run_listener_ms'] = (hrtime(true) - $t0) / 1e6;
               $realWaitLog['run_listener_parked'] = $Deferred->parked;
            };
            Emitter::$Instance->listen(SQLEvents::Connected, $Listener);
            try {
               Announcements::interject(SQLEvents::Connected);
            }
            finally {
               Emitter::$Instance->forget(SQLEvents::Connected, $Listener);
            }

            try {
               $Deferred->wait();
               $realWaitLog['run_listener_outer'] = 'none';
            }
            catch (Eviction) {
               $realWaitLog['run_listener_outer'] = Eviction::class;
            }
            $finishOne4();
         }, evict: true);

         // 4c) Running cancel outside interject() -> Eviction delivered -> finally wait($Readiness) honors full deadline
         [$Resp4c] = $Bind();
         $Resp4c->defer(static function (Response $Deferred) use ($Never, &$realWaitLog, $finishOne4): void {
            $Deferred->wait();
            /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
            $Self = Fiber::getCurrent();
            Cancellation::fetch($Self)?->cancel();
            $realWaitLog['run_fetch_immediate'] = Cancellation::fetch($Self) !== null;
            try {
               $Deferred->wait();
            }
            catch (Eviction) {
               $realWaitLog['run_caught'] = Eviction::class;
               $t0 = hrtime(true);
               $Deferred->wait(Readiness::read($Never[0], microtime(true) + 0.16));
               $realWaitLog['run_finally_ms'] = (hrtime(true) - $t0) / 1e6;
               $realWaitLog['run_finally_parked'] = $Deferred->parked;
            }
            $finishOne4();
         }, evict: true);

         $Select4->defer(microtime(true) + 1.5, static function () use ($Select4): void {
            $Select4->loop = false;
         });
         $Select4->loop();

         yield assert(
            assertion: ($realWaitLog['susp_ms'] ?? 0) >= 130.0
               && ($realWaitLog['susp_parked'] ?? false) === true
               && ($realWaitLog['susp_outer'] ?? '') === Eviction::class
               && ($realWaitLog['run_listener_postponed'] ?? false) === true
               && ($realWaitLog['run_listener_ms'] ?? 0) >= 130.0
               && ($realWaitLog['run_listener_parked'] ?? false) === true
               && ($realWaitLog['run_listener_outer'] ?? '') === Eviction::class
               && ($realWaitLog['run_fetch_immediate'] ?? false) === true
               && ($realWaitLog['run_caught'] ?? '') === Eviction::class
               && ($realWaitLog['run_finally_ms'] ?? 0) >= 130.0
               && ($realWaitLog['run_finally_parked'] ?? false) === true
               && Evictions::count() === 0
               && Evictions::$pending === 0,
            description: 'F4/F5/F12 & R2-SDB-3: real Response::defer/wait($Readiness) honors full deadline across suspended/running cancel inside & outside interject: '
               . json_encode([$realWaitLog, Evictions::count(), Evictions::$pending])
         );

         // # 5) F1 (DB-1): Eviction trims Fiber::class frames from Error::getTrace()
         $TraceFiber = new Fiber(static function (): Eviction {
            return new Eviction;
         });
         $TraceFiber->start();
         $Ev = $TraceFiber->getReturn();
         assert($Ev instanceof Eviction);
         $hasFiberFrame = false;
         foreach ($Ev->getTrace() as $frame) {
            if (($frame['class'] ?? null) === Fiber::class) {
               $hasFiberFrame = true;
            }
            foreach ($frame['args'] ?? [] as $arg) {
               if ($arg instanceof Fiber) {
                  $hasFiberFrame = true;
               }
            }
         }
         yield assert(
            assertion: $hasFiberFrame === false,
            description: 'F1 (DB-1): Eviction strips Fiber frames and Fiber references from Error::$trace'
         );

         // # 6) F9 (F-CS-4): MCP::report() and MCP\Skills::report() propagate Abandonment
         $Abandonment = new class ('caller left') extends Error implements Abandonment {};
         $MCP = new MCP(
            name: 'Guard',
            version: '1.0.0',
            Lister: static fn (mixed $context): array => [[
               'name' => 'boom',
               'inputSchema' => ['type' => 'object'],
            ]],
            Caller: static fn (string $name, array $args, mixed $context): array => throw new RuntimeException('boom'),
            Reporter: static function (Throwable $T) use ($Abandonment): never {
               throw $Abandonment;
            }
         );
         $ReportMCP = new ReflectionMethod(MCP::class, 'report');
         $mcpCaught = null;
         try {
            $ReportMCP->invoke($MCP, new RuntimeException('boom'), [], null);
         }
         catch (Throwable $Throwable) {
            $mcpCaught = $Throwable;
         }

         $Skills = new Skills(
            root: '/tmp',
            Reporter: static function (Throwable $T) use ($Abandonment): never {
               throw $Abandonment;
            }
         );
         $ReportSkills = new ReflectionMethod(Skills::class, 'report');
         $skillsCaught = null;
         try {
            $ReportSkills->invoke($Skills, 'bad', '/tmp/x', 1, [], null);
         }
         catch (Throwable $Throwable) {
            $skillsCaught = $Throwable;
         }

         yield assert(
            assertion: $mcpCaught === $Abandonment && $skillsCaught === $Abandonment,
            description: 'F9 (F-CS-4): MCP::report() and MCP\\Skills::report() propagate Abandonment instead of swallowing it'
         );

         // # 7) F10 (F-CS-5): JWT\Remote (consult + request), OAuth\Remote (send), OAuth Store (fetch/persist/evict)
         $fetcherCalls = 0;
         $JWT = (new JWTRemote(
            URI: 'https://idp.example.test/.well-known/jwks.json',
            Fetcher: static function (string $URI) use (&$fetcherCalls): JWTResponse {
               $fetcherCalls++;

               return new JWTResponse(200, '{"keys":[]}');
            },
            cooldown: 30
         ))->cache(new class ($Abandonment) implements JWTCache {
            private Throwable $Thrown;

            public function __construct (Throwable $Thrown)
            {
               $this->Thrown = $Thrown;
            }

            public function lock (Closure $Closure): mixed
            {
               return $Closure();
            }

            public function read (string $key): null|string
            {
               throw $this->Thrown;
            }

            public function write (string $key, string $value, int $TTL): bool
            {
               return true;
            }

            public function claim (string $key, string $value, int $TTL): bool
            {
               return true;
            }

            public function take (string $key): null|string
            {
               return null;
            }

            public function delete (string $key): bool
            {
               return true;
            }

            public function purge (): bool
            {
               return true;
            }
         });
         $jwtCacheCaught = null;
         try {
            $JWT->fetch();
         }
         catch (Throwable $Throwable) {
            $jwtCacheCaught = $Throwable;
         }
         $BypassRef = new ReflectionProperty(JWTRemote::class, 'bypass');
         $jwtBypass = $BypassRef->getValue($JWT);

         $JWTReq = new JWTRemote(
            URI: 'https://idp.example.test/.well-known/jwks.json',
            Fetcher: static function (string $URI) use ($Abandonment): never {
               throw $Abandonment;
            }
         );
         $jwtReqCaught = null;
         try {
            $JWTReq->fetch();
         }
         catch (Throwable $Throwable) {
            $jwtReqCaught = $Throwable;
         }

         $OAuthRemote = new OAuthRemote(
            Fetcher: static function (OAuthRequest $Request) use ($Abandonment): OAuthResponse {
               throw $Abandonment;
            }
         );
         $oauthRemoteCaught = null;
         try {
            $OAuthRemote->send(new OAuthRequest('GET', 'https://auth.example.test/meta'));
         }
         catch (Throwable $Throwable) {
            $oauthRemoteCaught = $Throwable;
         }

         $ThrowingStore = new class ($Abandonment) implements OAuthStore {
            private Throwable $Thrown;

            public function __construct (Throwable $Thrown)
            {
               $this->Thrown = $Thrown;
            }

            public function load (string $resource): null|Grant
            {
               throw $this->Thrown;
            }

            public function save (Grant $Grant): void
            {
               throw $this->Thrown;
            }

            public function forget (string $resource): void
            {
               throw $this->Thrown;
            }
         };
         $OAuth = new OAuth(Store: $ThrowingStore);
         $Grant = new Grant(
            access: 'tok',
            refresh: null,
            resource: 'https://api.example.test',
            issuer: 'https://auth.example.test',
            scopes: []
         );
         $storeCaught = [];
         foreach (['fetch' => ['https://api.example.test'], 'persist' => [$Grant], 'evict' => ['https://api.example.test']] as $method => $args) {
            $M = new ReflectionMethod(OAuth::class, $method);
            try {
               $M->invokeArgs($OAuth, $args);
               $storeCaught[$method] = false;
            }
            catch (Throwable $Throwable) {
               $storeCaught[$method] = $Throwable === $Abandonment;
            }
         }

         yield assert(
            assertion: $jwtCacheCaught === $Abandonment
               && $JWT->outage === ''
               && $jwtBypass === 0
               && $fetcherCalls === 0
               && $jwtReqCaught === $Abandonment
               && $oauthRemoteCaught === $Abandonment
               && $storeCaught === ['fetch' => true, 'persist' => true, 'evict' => true],
            description: 'F10 (F-CS-5): JWT\\Remote, OAuth\\Remote, and OAuth Store propagate Abandonment without poisoning outage/bypass: '
               . json_encode([
                  $jwtCacheCaught === $Abandonment,
                  $JWT->outage,
                  $jwtBypass,
                  $fetcherCalls,
                  $jwtReqCaught === $Abandonment,
                  $oauthRemoteCaught === $Abandonment,
                  $storeCaught,
               ])
         );

         // # 8) F11 (F-CS-6) & L3 (F-CS-10) + R2-TD-04: rescue()/seal() stop walking once settled,
         //   and Response::hint() on a REAL socket-backed Package writes 103 when live and 0 bytes once settled
         $walkLog = [];
         $Cancel = Cancellation::open(new Fiber(static function (): void {}));
         $Inner = new class ($Cancel, $walkLog) implements Middleware, Recovering, Sealing {
            private Cancellation $Cancel;
            /** @var array<int,string> */
            private array $log;

            /** @param array<int,string> $log */
            public function __construct (Cancellation $Cancel, array &$log)
            {
               $this->Cancel = $Cancel;
               $this->log = &$log;
            }

            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }

            public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
            {
               $this->log[] = 'recover-inner';
               $this->Cancel->cancel();

               return null;
            }

            public function seal (Request $Request, Response $Response): void
            {
               $this->log[] = 'seal-inner';
               $this->Cancel->cancel();
            }
         };
         $Outer = new class ($walkLog) implements Middleware, Recovering, Sealing {
            /** @var array<int,string> */
            private array $log;

            /** @param array<int,string> $log */
            public function __construct (array &$log)
            {
               $this->log = &$log;
            }

            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }

            public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
            {
               $this->log[] = 'recover-outer';

               return $Response;
            }

            public function seal (Request $Request, Response $Response): void
            {
               $this->log[] = 'seal-outer';
            }
         };

         // Control: uncanceled live socketpair Response DOES emit 103 Early Hints
         [$LiveResp, , , $LivePeer] = $Bind();
         $LiveResp->hint('</live.css>; rel=preload; as=style');
         $liveHintWire = (string) fread($LivePeer, 4096);

         // Settled real socketpair Response must write ZERO bytes on hint()
         [$Resp, , , $SettledPeer] = $Bind();
         $Router = new Router;
         $Router->Route->Middlewares = [$Outer, $Inner];
         (new ReflectionProperty(Response::class, 'Router'))->setValue($Resp, $Router);
         (new ReflectionProperty(Response::class, 'Cancellation'))->setValue($Resp, $Cancel);
         $Rescue = new ReflectionMethod(Response::class, 'rescue');
         $Seal = new ReflectionMethod(Response::class, 'seal');

         $Boom = new RuntimeException('boom');
         $rescued = $Rescue->invokeArgs(null, [$Resp, &$Boom]);
         $Cancel2 = Cancellation::open(new Fiber(static function (): void {}));
         $Inner2 = new class ($Cancel2, $walkLog) implements Middleware, Sealing {
            private Cancellation $Cancel;
            /** @var array<int,string> */
            private array $log;

            /** @param array<int,string> $log */
            public function __construct (Cancellation $Cancel, array &$log)
            {
               $this->Cancel = $Cancel;
               $this->log = &$log;
            }

            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }

            public function seal (Request $Request, Response $Response): void
            {
               $this->log[] = 'seal-inner';
               $this->Cancel->cancel();
            }
         };
         (new ReflectionProperty(Response::class, 'Cancellation'))->setValue($Resp, $Cancel2);
         $Router->Route->Middlewares = [$Outer, $Inner2];
         $Seal->invoke(null, $Resp, $Resp);

         $hinted = $Resp->hint('</settled.css>; rel=preload; as=style');
         $settledHintWire = (string) fread($SettledPeer, 4096);

         yield assert(
            assertion: $rescued === null
               && $walkLog === ['recover-inner', 'seal-inner']
               && str_contains($liveHintWire, 'HTTP/1.1 103 Early Hints')
               && $hinted === $Resp
               && $settledHintWire === '',
            description: 'F11 & L3: rescue()/seal() stop once settled and socket-backed hint() emits 103 when live but 0 bytes once settled: '
               . json_encode([$rescued === null, $walkLog, $liveHintWire, $settledHintWire])
         );

         // # 9) R2-TD-02 (kills R2-F1b even under -d zend.exception_ignore_args=0):
         //   Suspend BEFORE attach/loop so RuntimeException throws INSIDE Select::advance(),
         //   putting Select::advance() on the trace while finally suspends with gc_disable()
         $gcWasEnabled = gc_enabled();
         $aliveBeforeGc = true;
         $finallyRan9 = false;
         try {
            gc_disable();
            $Select9 = new Select($Peers);
            $Select9->loop = true;
            $Fiber9 = new Fiber(static function () use ($Never, &$finallyRan9): void {
               Fiber::suspend();
               try {
                  throw new RuntimeException('user-ex-in-finally');
               }
               finally {
                  $finallyRan9 = true;
                  Fiber::suspend(Readiness::read($Never[0], microtime(true) + 2.0));
               }
            });
            $Ref9 = WeakReference::create($Fiber9);
            $Gen9 = Cancellation::open($Fiber9);
            $Fiber9->start();
            $Select9->attach($Fiber9, new stdClass, $Enter, $Leave, $Gen9);
            $Select9->schedule($Fiber9, null);
            $Select9->defer(microtime(true) + 0.015, static function () use ($Gen9): void {
               $Gen9->cancel();
            });
            $Select9->defer(microtime(true) + 0.05, static function () use ($Select9): void {
               $Select9->loop = false;
            });
            unset($Fiber9, $Gen9);
            $Select9->loop();
            $Select9->destroy();
            unset($Select9);
            $aliveBeforeGc = $Ref9->get() !== null;
            gc_collect_cycles();
         }
         finally {
            if ($gcWasEnabled && gc_enabled() === false) {
               gc_enable();
            }
         }

         yield assert(
            assertion: $finallyRan9 === true && $aliveBeforeGc === false,
            description: 'R2-TD-02 (F1b): Select destroys Fiber with user RuntimeException thrown inside Select::advance() by refcount before GC: '
               . json_encode([$finallyRan9, $aliveBeforeGc])
         );

         // # 10) R2-TD-03 (F2b) & R2-F2b-response: Request::clean(release: false) AND real
         //   Response::$Settler/$Leave/defer() body retention across running-segment eviction
         $tmpDir10 = Temporaries::reserve('wpi-evict-f2b');
         $uploadFile = "{$tmpDir10}/upload.bin";
         $uploadFile2 = "{$tmpDir10}/upload2.bin";
         file_put_contents($uploadFile, 'payload');
         file_put_contents($uploadFile2, 'payload2');
         $respF2b = [];
         try {
            $Req10 = new Request;
            $Req10->reset();
            $Captured10 = $Req10->capture();
            $inboundBeforeKeep = Buffers::measure(Shares::Inbound);
            $Captured10->files = ['file' => ['tmp_name' => $uploadFile]];

            $Captured10->clean(release: false);
            $fileGoneAfterKeep = file_exists($uploadFile) === false;
            $inboundAfterKeep = Buffers::measure(Shares::Inbound);

            $Captured10->clean();
            $inboundAfterFull = Buffers::measure(Shares::Inbound);

            // Real Response::defer(..., evict: true) running-segment cancel ($Settler + $Leave):
            // temp upload unlinks immediately while 64 KiB body stays reserved until loop exits
            $Select10 = new Select($Peers);
            $Select10->loop = true;
            TCP_Server_CLI::$Event = $Select10;
            [$Resp10, , $Req10b] = $Bind();
            $Req10b->Body->raw = str_repeat('x', 65_536);
            $Req10b->Body->length = 65_536;
            $Req10b->files = ['file' => ['tmp_name' => $uploadFile2]];
            $Resp10->defer(static function (Response $Deferred) use ($Select10, $uploadFile2, &$respF2b): void {
               $Deferred->wait();
               /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
               $Self = Fiber::getCurrent();
               Cancellation::fetch($Self)?->cancel();
               $respF2b['fileGone'] = file_exists($uploadFile2) === false;
               $respF2b['inboundDuring'] = Buffers::measure(Shares::Inbound);
               try {
                  $Deferred->wait();
               }
               catch (Eviction) {
                  $respF2b['caught'] = Eviction::class;
                  $respF2b['inboundInFinally'] = Buffers::measure(Shares::Inbound);
               }
               $Select10->defer(microtime(true) + 0.01, static function () use ($Select10): void {
                  $Select10->loop = false;
               });
            }, evict: true);
            $Select10->defer(microtime(true) + 1.0, static function () use ($Select10): void {
               $Select10->loop = false;
            });
            $Select10->loop();
            $respF2b['inboundAfter'] = Buffers::measure(Shares::Inbound);
         }
         finally {
            file_exists($uploadFile) && @unlink($uploadFile);
            file_exists($uploadFile2) && @unlink($uploadFile2);
            @rmdir($tmpDir10);
         }

         yield assert(
            assertion: $inboundBeforeKeep > 0
               && $fileGoneAfterKeep === true
               && $inboundAfterKeep === $inboundBeforeKeep
               && $inboundAfterFull === 0
               && ($respF2b['fileGone'] ?? false) === true
               && ($respF2b['inboundDuring'] ?? 0) >= 65_536
               && ($respF2b['caught'] ?? '') === Eviction::class
               && ($respF2b['inboundInFinally'] ?? 0) >= 65_536
               && ($respF2b['inboundAfter'] ?? -1) === 0,
            description: 'R2-TD-03 (F2b) & R2-F2b-response: clean(release: false) and real Response::$Settler/$Leave keep 64 KiB body reserved while unlinking upload, then release to 0: '
               . json_encode([$inboundBeforeKeep, $fileGoneAfterKeep, $inboundAfterKeep, $inboundAfterFull, $respF2b])
         );

         // # 11) R2-TD-03 (F3): real Response::loop() errored path on HTTP/2 preserves $H2->outbox
         //   when Cancellation settles during Sealing of the errored response
         $Select11 = new Select($Peers);
         $Select11->loop = true;
         TCP_Server_CLI::$Event = $Select11;
         [$Resp11, $Conn11, $Req11] = $Bind();
         $H2 = new Decoder_HTTP2;
         $H2->outbox = 'H2-CTRL-FRAME';
         $H2->Streams[1] = new HTTP2Stream(1, 65535, 65535, $H2->Bodies);
         $Conn11->decoded = $H2;
         $Req11->stream = 1;
         $sealed11 = false;
         $CancellingSealer = new class ($sealed11) implements Middleware, Sealing {
            private bool $sealed;

            public function __construct (bool &$sealed)
            {
               $this->sealed = &$sealed;
            }

            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }

            public function seal (Request $Request, Response $Response): void
            {
               $this->sealed = true;
               $Current = Fiber::getCurrent();
               if ($Current !== null) {
                  Cancellation::fetch($Current)?->cancel();
               }
            }
         };
         $oldRouteMW = $WPI->Router->Route->Middlewares;
         $WPI->Router->Route->Middlewares = [$CancellingSealer];
         try {
            $Resp11->defer(static function (Response $Deferred) use ($Select11): void {
               $Deferred->wait();
               $Select11->defer(microtime(true) + 0.02, static function () use ($Select11): void {
                  $Select11->loop = false;
               });
               throw new RuntimeException('h2-errored-boom');
            }, evict: true);
         }
         finally {
            $WPI->Router->Route->Middlewares = $oldRouteMW;
         }
         $Select11->loop();
         $outboxPreserved = $H2->outbox;

         yield assert(
            assertion: $sealed11 === true && $outboxPreserved === 'H2-CTRL-FRAME',
            description: 'R2-TD-03 (F3): Response::loop() errored HTTP/2 path skips encode() and preserves $H2->outbox once cancelled during seal(): '
               . json_encode([$sealed11, $outboxPreserved])
         );

         // # 12) R2-TD-03 (F4), R2-SDB-4, R3-SDB4-s3-abort & R3-1 (KV::command before wire):
         //   real HTTP, real S3 (including Client->batch() abort in S3::own()), and real KV
         //   (refusing postponed & running-cancel SET/INCR before flushing RESP bytes onto wire)
         $Select12 = new Select($Peers);
         $Select12->loop = true;
         TCP_Server_CLI::$Event = $Select12;

         $UpServer = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
         assert(is_resource($UpServer));
         stream_set_blocking($UpServer, false);
         $upName = (string) stream_socket_get_name($UpServer, false);
         $upPort = (int) substr($upName, (int) strrpos($upName, ':') + 1);
         $upReqs = [];
         $UpClients = [];
         $UpReader = new class ($Select12, $upReqs, $UpClients) {
            // * Data
            private Select $Select;
            /** @var array<int,string> */
            private array $reqs;
            /** @var array<int,array{Socket:mixed,buf:string}> */
            private array $Clients;


            /**
             * @param array<int,string> $reqs
             * @param array<int,array{Socket:mixed,buf:string}> $Clients
             */
            public function __construct (Select $Select, array &$reqs, array &$Clients)
            {
               $this->Select = $Select;
               $this->reqs = &$reqs;
               $this->Clients = &$Clients;
            }

            public function reading (mixed $Socket): void
            {
               assert(is_resource($Socket));
               $id = (int) $Socket;
               if (isset($this->Clients[$id]) === false) {
                  $Client = @stream_socket_accept($Socket, 0);
                  if (is_resource($Client) === false) {
                     return;
                  }
                  stream_set_blocking($Client, false);
                  $cid = (int) $Client;
                  $this->Clients[$cid] = ['Socket' => $Client, 'buf' => ''];
                  $this->Select->add($Client, Select::EVENT_READ, $this);

                  return;
               }

               $chunk = @fread($Socket, 8192);
               if ($chunk === false || $chunk === '') {
                  if (@feof($Socket)) {
                     $this->Select->del($Socket, Select::EVENT_READ);
                     @fclose($Socket);
                     unset($this->Clients[$id]);
                  }

                  return;
               }
               $this->Clients[$id]['buf'] .= $chunk;
               if (str_contains($this->Clients[$id]['buf'], "\r\n\r\n")) {
                  $head = explode("\r\n\r\n", $this->Clients[$id]['buf'], 2)[0];
                  $line = explode("\r\n", $head, 2)[0];
                  $parts = explode(' ', $line);
                  $method = $parts[0] ?? 'GET';
                  $URI = $parts[1] ?? '/';
                  $this->reqs[] = "{$method} {$URI}";
                  $body = "ok:{$URI}";
                  $wire = "HTTP/1.1 200 OK\r\nContent-Length: " . ($method === 'HEAD' ? 0 : strlen($body)) . "\r\nConnection: close\r\n\r\n"
                     . ($method === 'HEAD' ? '' : $body);
                  @fwrite($Socket, $wire);
                  $this->Select->del($Socket, Select::EVENT_READ);
                  @fclose($Socket);
                  unset($this->Clients[$id]);
               }
            }
         };
         $Select12->add($UpServer, Select::EVENT_READ, $UpReader);

         // In-process RESP server for R3-1 KV::command() wire check
         $KVServer = stream_socket_server('tcp://127.0.0.1:0', $kErrno, $kErrstr);
         assert(is_resource($KVServer));
         stream_set_blocking($KVServer, false);
         $kvName = (string) stream_socket_get_name($KVServer, false);
         $kvPort = (int) substr($kvName, (int) strrpos($kvName, ':') + 1);
         $kvWire = [];
         $KVClients = [];
         $KVReader = new class ($Select12, $kvWire, $KVClients) {
            // * Data
            private Select $Select;
            /** @var array<int,string> */
            private array $wire;
            /** @var array<int,mixed> */
            private array $Clients;


            /**
             * @param array<int,string> $wire
             * @param array<int,mixed> $Clients
             */
            public function __construct (Select $Select, array &$wire, array &$Clients)
            {
               $this->Select = $Select;
               $this->wire = &$wire;
               $this->Clients = &$Clients;
            }

            public function reading (mixed $Socket): void
            {
               assert(is_resource($Socket));
               $id = (int) $Socket;
               if (isset($this->Clients[$id]) === false) {
                  $Client = @stream_socket_accept($Socket, 0);
                  if (is_resource($Client) === false) {
                     return;
                  }
                  stream_set_blocking($Client, false);
                  $this->Clients[(int) $Client] = $Client;
                  $this->Select->add($Client, Select::EVENT_READ, $this);

                  return;
               }
               $chunk = @fread($Socket, 8192);
               if ($chunk === false || $chunk === '') {
                  if (@feof($Socket)) {
                     $this->Select->del($Socket, Select::EVENT_READ);
                     @fclose($Socket);
                     unset($this->Clients[$id]);
                  }

                  return;
               }
               $this->wire[] = $chunk;
               @fwrite($Socket, "+PONG\r\n");
            }
         };
         $Select12->add($KVServer, Select::EVENT_READ, $KVReader);

         $httpRes = [];
         $s3Res = [];
         $kvRes = [];
         $done12 = 0;
         $finishOne12 = static function () use (&$done12, $Select12): void {
            if (++$done12 >= 5) {
               $Select12->loop = false;
            }
         };

         try {
            // 12a) HTTP listener opens batch during postponed Eviction; outer check() delivers Eviction before drain();
            //   finally calls request('/clean-a') -> must abort unfinished listener batch and return 200 ok:/clean-a!
            [$Resp12a] = $Bind();
            $Resp12a->defer(static function (Response $Deferred) use ($upPort, &$httpRes, $finishOne12): void {
               $Deferred->wait();
               $HTTP = $Deferred->mount(new HTTP(host: '127.0.0.1', port: $upPort, timeout: 2, connectTimeout: 2), 'Up');
               $Current = Fiber::getCurrent();
               assert($Current !== null);
               $ownerId = spl_object_id($Current);
               unset($Current);
               $Listener = static function () use ($HTTP, $ownerId): void {
                  $Self = Fiber::getCurrent();
                  if ($Self === null || spl_object_id($Self) !== $ownerId) {
                     return;
                  }
                  Cancellation::fetch($Self)?->cancel();
                  $HTTP->batch();
                  $HTTP->request('GET', '/queued-a');
               };
               Emitter::$Instance->listen(SQLEvents::Executed, $Listener);
               try {
                  try {
                     Announcements::interject(SQLEvents::Executed);
                  }
                  finally {
                     Emitter::$Instance->forget(SQLEvents::Executed, $Listener);
                  }
                  Evictions::check();
               }
               catch (Eviction) {
                  $httpRes['a_caught'] = Eviction::class;
               }
               finally {
                  $Ans = $HTTP->request('GET', '/clean-a');
                  $httpRes['a_code'] = $Ans->code;
                  $httpRes['a_body'] = $Ans->body;
                  $finishOne12();
               }
            }, evict: true);

            // 12b) HTTP listener opens batch during postponed Eviction; outer code calls drain() ->
            //   HTTP::own() delivers Eviction directly and aborts batch; finally request('/clean-b') returns 200!
            [$Resp12b] = $Bind();
            $Resp12b->defer(static function (Response $Deferred) use ($upPort, &$httpRes, $finishOne12): void {
               $Deferred->wait();
               $HTTP = $Deferred->mount(new HTTP(host: '127.0.0.1', port: $upPort, timeout: 2, connectTimeout: 2), 'Up');
               $Current = Fiber::getCurrent();
               assert($Current !== null);
               $ownerId = spl_object_id($Current);
               unset($Current);
               $Listener = static function () use ($HTTP, $ownerId): void {
                  $Self = Fiber::getCurrent();
                  if ($Self === null || spl_object_id($Self) !== $ownerId) {
                     return;
                  }
                  Cancellation::fetch($Self)?->cancel();
                  $HTTP->batch();
                  $HTTP->request('GET', '/queued-b');
               };
               Emitter::$Instance->listen(SQLEvents::Executed, $Listener);
               try {
                  try {
                     Announcements::interject(SQLEvents::Executed);
                  }
                  finally {
                     Emitter::$Instance->forget(SQLEvents::Executed, $Listener);
                  }
                  $HTTP->drain();
               }
               catch (Eviction) {
                  $httpRes['b_caught'] = Eviction::class;
               }
               finally {
                  $Ans = $HTTP->request('GET', '/clean-b');
                  $httpRes['b_code'] = $Ans->code;
                  $httpRes['b_body'] = $Ans->body;
                  $finishOne12();
               }
            }, evict: true);

            // 12c) S3 postponed Eviction refuses inspect() BEFORE sending HEAD /bkt/skip.txt AND
            //   S3::own() aborts a listener-opened Client->batch() (kills R3-SDB4-s3-abort)
            [$Resp12c] = $Bind();
            $Resp12c->defer(static function (Response $Deferred) use ($upPort, &$s3Res, $finishOne12): void {
               $Deferred->wait();
               $Writer = new S3Writer('', [
                  'bucket' => 'bkt',
                  'region' => 'us-east-1',
                  'endpoint' => "http://127.0.0.1:{$upPort}",
                  'key' => 'AKIA',
                  'secret' => 'SECRET',
                  'pathStyle' => true,
                  'insecure' => true,
               ]);
               $S3 = $Deferred->mount(new S3($Writer, timeout: 2, connectTimeout: 2), 'S3');
               $S3Client = (new ReflectionProperty(S3::class, 'Client'))->getValue($S3);
               assert($S3Client instanceof HTTP_Client_CLI);
               $BatchingProp = new ReflectionProperty(HTTP_Client_CLI::class, 'batching');
               $Current = Fiber::getCurrent();
               assert($Current !== null);
               $ownerId = spl_object_id($Current);
               unset($Current);
               $Listener = static function () use ($S3, $S3Client, $ownerId): void {
                  $Self = Fiber::getCurrent();
                  if ($Self === null || spl_object_id($Self) !== $ownerId) {
                     return;
                  }
                  Cancellation::fetch($Self)?->cancel();
                  // Claim $S3 on $GraceGen inside the listener (postponed Eviction) and open batch
                  $S3->check('warm.txt');
                  $S3Client->batch();
               };
               Emitter::$Instance->listen(SQLEvents::Executed, $Listener);
               try {
                  try {
                     Announcements::interject(SQLEvents::Executed);
                  }
                  finally {
                     Emitter::$Instance->forget(SQLEvents::Executed, $Listener);
                  }
                  $s3Res['batchBefore'] = (bool) $BatchingProp->getValue($S3Client);
                  $S3->inspect('skip.txt');
               }
               catch (Eviction) {
                  $s3Res['caught'] = Eviction::class;
                  $s3Res['batchAfter'] = (bool) $BatchingProp->getValue($S3Client);
               }
               finally {
                  $s3Res['check'] = $S3->check('after.txt');
                  $finishOne12();
               }
            }, evict: true);

            // 12d) R3-1: KV::fetch() / KV::command() after postponed Eviction refuses BEFORE writing RESP bytes
            [$Resp12d] = $Bind();
            $Resp12d->defer(static function (Response $Deferred) use ($kvPort, &$kvRes, $finishOne12): void {
               $Deferred->wait();
               $KVDb = new KVDatabase([
                  'driver' => 'redis',
                  'host' => '127.0.0.1',
                  'port' => $kvPort,
                  'timeout' => 2.0,
                  'secure' => ['mode' => 'disable'],
                  'pool' => ['min' => 0, 'max' => 1],
               ]);
               $KV = $Deferred->mount(new KV($KVDb), 'KV');
               $KV->fetch('PING');
               $Current = Fiber::getCurrent();
               assert($Current !== null);
               $ownerId = spl_object_id($Current);
               unset($Current);
               $Listener = static function () use ($ownerId): void {
                  $Self = Fiber::getCurrent();
                  if ($Self === null || spl_object_id($Self) !== $ownerId) {
                     return;
                  }
                  Cancellation::fetch($Self)?->cancel();
               };
               Emitter::$Instance->listen(SQLEvents::Executed, $Listener);
               try {
                  try {
                     Announcements::interject(SQLEvents::Executed);
                  }
                  finally {
                     Emitter::$Instance->forget(SQLEvents::Executed, $Listener);
                  }
                  $KV->fetch('SET', ['r3_postponed_key', 'BAD']);
               }
               catch (Eviction) {
                  $kvRes['postponed_caught'] = Eviction::class;
               }
               finally {
                  $finishOne12();
               }
            }, evict: true);

            // 12e) R3-1: KV::command() after running-segment cancel refuses BEFORE writing RESP bytes
            [$Resp12e] = $Bind();
            $Resp12e->defer(static function (Response $Deferred) use ($kvPort, &$kvRes, $finishOne12): void {
               $Deferred->wait();
               $KVDb = new KVDatabase([
                  'driver' => 'redis',
                  'host' => '127.0.0.1',
                  'port' => $kvPort,
                  'timeout' => 2.0,
                  'secure' => ['mode' => 'disable'],
                  'pool' => ['min' => 0, 'max' => 1],
               ]);
               $KV = $Deferred->mount(new KV($KVDb), 'KV');
               $KV->fetch('PING');
               try {
                  /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
                  $Self = Fiber::getCurrent();
                  Cancellation::fetch($Self)?->cancel();
                  $KV->command('INCR', ['r3_running_key']);
               }
               catch (Eviction) {
                  $kvRes['running_caught'] = Eviction::class;
               }
               finally {
                  $finishOne12();
               }
            }, evict: true);

            $Select12->defer(microtime(true) + 3.0, static function () use ($Select12): void {
               $Select12->loop = false;
            });
            $Select12->loop();
         }
         finally {
            $Select12->del($UpServer, Select::EVENT_READ);
            @fclose($UpServer);
            foreach ($UpClients as $ClientInfo) {
               if (is_resource($ClientInfo['Socket'])) {
                  $Select12->del($ClientInfo['Socket'], Select::EVENT_READ);
                  @fclose($ClientInfo['Socket']);
               }
            }
            $Select12->del($KVServer, Select::EVENT_READ);
            @fclose($KVServer);
            foreach ($KVClients as $KVSock) {
               if (is_resource($KVSock)) {
                  $Select12->del($KVSock, Select::EVENT_READ);
                  @fclose($KVSock);
               }
            }
         }

         $sawSkipped = false;
         foreach ($upReqs as $line) {
            if (str_contains($line, 'skip.txt')) {
               $sawSkipped = true;
            }
         }
         $sawKVWrite = false;
         foreach ($kvWire as $chunk) {
            if (str_contains($chunk, 'r3_postponed_key') || str_contains($chunk, 'r3_running_key')) {
               $sawKVWrite = true;
            }
         }

         yield assert(
            assertion: ($httpRes['a_caught'] ?? '') === Eviction::class
               && ($httpRes['a_code'] ?? 0) === 200
               && ($httpRes['a_body'] ?? '') === 'ok:/clean-a'
               && ($httpRes['b_caught'] ?? '') === Eviction::class
               && ($httpRes['b_code'] ?? 0) === 200
               && ($httpRes['b_body'] ?? '') === 'ok:/clean-b'
               && ($s3Res['batchBefore'] ?? false) === true
               && ($s3Res['caught'] ?? '') === Eviction::class
               && ($s3Res['batchAfter'] ?? true) === false
               && ($s3Res['check'] ?? false) === true
               && $sawSkipped === false
               && ($kvRes['postponed_caught'] ?? '') === Eviction::class
               && ($kvRes['running_caught'] ?? '') === Eviction::class
               && $sawKVWrite === false,
            description: 'R2-TD-03 (F4), R2-SDB-4, R3-SDB4-s3-abort & R3-1: HTTP/S3 abort listener batches and KV refuses SET/INCR before wire: '
               . json_encode([$httpRes, $s3Res, $kvRes, $upReqs, $kvWire])
         );

         // # 13) R2-TD-04: real View::render() Abandonment unwrap (kills R2-F10c-view) AND
         //   real FiberError guard in Response::suspend() (kills R2-L1-fibererror)
         $viewScript = <<<'PHP'
            $root = $argv[1];
            require "{$root}/autoboot.php";
            $dir = Bootgly\ACI\Tests\Temporaries::reserve('wpi-evict-view');
            @mkdir("{$dir}/views", 0755, true);
            define('BOOTGLY_PROJECT', new class ("{$dir}/") {
               public string $path;
               public function __construct (string $path) { $this->path = $path; }
            });
            $WPI = Bootgly\WPI;
            $WPI->Router = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
            file_put_contents(
               "{$dir}/views/deep_evict.template.php",
               "<?php throw new \\RuntimeException('mid', 0, new \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response\\Eviction); ?>\n"
            );
            $oldPath = Bootgly\ABI\Templates\Template::$path;
            $oldLayout = Bootgly\ABI\Templates\Template::$layout;
            Bootgly\ABI\Templates\Template::$path = '/keep-path/';
            Bootgly\ABI\Templates\Template::$layout = 'keep-layout';
            $cb = false;
            $caught = '';
            try {
               (new Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\View(new Bootgly\WPI\Nodes\HTTP_Server_CLI\Response))
                  ->render('deep_evict', [], static function () use (&$cb): void { $cb = true; });
            }
            catch (Throwable $T) {
               $caught = $T::class;
            }
            $restored = Bootgly\ABI\Templates\Template::$path === '/keep-path/'
               && Bootgly\ABI\Templates\Template::$layout === 'keep-layout';
            Bootgly\ABI\Templates\Template::$path = $oldPath;
            Bootgly\ABI\Templates\Template::$layout = $oldLayout;
            @unlink("{$dir}/views/deep_evict.template.php");
            @rmdir("{$dir}/views");
            @rmdir($dir);
            echo json_encode(['caught' => $caught, 'cb' => $cb, 'restored' => $restored]);
         PHP;
         $ViewProc = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $viewScript, '--', BOOTGLY_ROOT_BASE],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $viewPipes
         );
         assert(is_resource($ViewProc));
         $viewRaw = trim((string) stream_get_contents($viewPipes[1]));
         fclose($viewPipes[1]);
         proc_close($ViewProc);
         $viewOut = is_string($viewRaw) ? json_decode($viewRaw, true) : null;

         // Real FiberError trigger: force-closing a suspended Fiber via unset() runs its finally
         // block where Fiber::suspend() raises PHP FiberError ("Cannot suspend in a force-closed
         // fiber"); Response::suspend() catches it, clears $Response->Fiber to null, and ends the
         // retry loop at Response::REFUSALS + 1 (257) iterations with Eviction.
         $fiberErrOut = ['turns' => 0, 'caught' => '', 'fiberCleared' => false];
         $Fiber13 = new Fiber(static function () use (&$fiberErrOut): void {
            /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
            $Self = Fiber::getCurrent();
            $Resp13 = new Response;
            $Cancel13 = Cancellation::open($Self);
            $Cancel13->cancel();
            (new ReflectionProperty(Response::class, 'Fiber'))->setValue($Resp13, $Self);
            (new ReflectionProperty(Response::class, 'Cancellation'))->setValue($Resp13, $Cancel13);
            (new ReflectionProperty(Response::class, 'evict'))->setValue($Resp13, true);
            unset($Self);

            try {
               Fiber::suspend();
            }
            finally {
               $FiberProp = new ReflectionProperty(Response::class, 'Fiber');
               try {
                  for ($i = 0; $i < 400; $i++) {
                     $fiberErrOut['turns']++;
                     $Resp13->wait();
                     if ($i === 0) {
                        $fiberErrOut['fiberCleared'] = $FiberProp->getValue($Resp13) === null;
                     }
                  }
               }
               catch (Throwable $Throwable) {
                  $fiberErrOut['caught'] = $Throwable::class;
               }
            }
         });
         $Fiber13->start();
         unset($Fiber13);
         gc_collect_cycles();

         yield assert(
            assertion: is_array($viewOut)
               && ($viewOut['caught'] ?? '') === Eviction::class
               && ($viewOut['cb'] ?? true) === false
               && ($viewOut['restored'] ?? false) === true
               && $fiberErrOut['fiberCleared'] === true
               && $fiberErrOut['caught'] === Eviction::class
               && $fiberErrOut['turns'] === 257,
            description: 'R2-TD-04: real View::render() unwraps Eviction from TemplateException and real FiberError clears $Fiber & caps loop at 257: '
               . json_encode([$viewOut, $fiberErrOut])
         );

         // # 14) R2-SDB-1, R2-SDB-2, R2-SDB-5 deterministic unit pins:
         //   - Database::finish() skips unsent OperationStates::Queued operations
         //   - Shared Database disconnect() isolates concurrent generations & deduplicates Cancellation::relay()
         //   - Evictions::$pending RAII guard decrements to 0 on destroy before deferred callback fires
         $SQL14 = new SQL([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'timeout' => 5.0,
            'pool' => ['min' => 0, 'max' => 2],
         ]);
         $SharedDB14 = new Database($SQL14);
         $SharedDB14->fetch('CREATE TABLE r2_guard (v TEXT)');

         // 14a) R2-SDB-1: Database::finish() skips unsent Queued operation without advancing it
         $QueuedOp = new SQLOperation(null, 'COMMIT', [], 5.0);
         $QueuedOp->unlock = true;
         $QueuedOp->state = OperationStates::Queued;
         $FinishMethod = new ReflectionMethod(Database::class, 'finish');
         $FinishMethod->invoke($SharedDB14, [$QueuedOp]);
         $queuedUntouched = $QueuedOp->state === OperationStates::Queued;

         // 14b) R2-SDB-2: Alternating transact() across two Fibers deduplicates relay(),
         //   and GenA cancelling NEVER abandons GenB's active Transaction
         $FiberA = new Fiber(static function () use ($SharedDB14): void {
            for ($i = 0; $i < 4; $i++) {
               $SharedDB14->transact(static function (Transaction $Tx, Database $DB): void {
                  $DB->fetch('SELECT 1');
               });
               Fiber::suspend();
            }
         });
         $GenA = Cancellation::open($FiberA);
         $FiberB = new Fiber(static function () use ($SharedDB14, $GenA): array {
            $abandonedMid = true;
            for ($i = 0; $i < 3; $i++) {
               $SharedDB14->transact(static function (Transaction $Tx, Database $DB): void {
                  $DB->fetch('SELECT 1');
               });
               Fiber::suspend();
            }
            $SharedDB14->transact(static function (Transaction $Tx, Database $DB) use ($GenA, &$abandonedMid): void {
               $DB->fetch("INSERT INTO r2_guard VALUES ('b-survived')");
               // Cancel GenA while GenB holds an active transaction on the SAME SharedDB14!
               $GenA->cancel();
               $abandonedMid = (bool) (new ReflectionProperty(Transaction::class, 'abandoned'))->getValue($Tx);
            });

            return ['abandonedMid' => $abandonedMid];
         });
         $GenB = Cancellation::open($FiberB);

         $FiberA->start();
         $FiberB->start();
         for ($step = 0; $step < 3; $step++) {
            if ($FiberA->isSuspended()) {
               $FiberA->resume();
            }
            if ($FiberB->isSuspended()) {
               $FiberB->resume();
            }
         }
         $ExtraTargetsProp = new ReflectionProperty(Cancellation::class, 'ExtraCancelTargets');
         $extraCountA = count((array) $ExtraTargetsProp->getValue($GenA));
         $extraCountB = count((array) $ExtraTargetsProp->getValue($GenB));
         $bResult = $FiberB->getReturn();
         $GenB->finish();
         $rows14 = $SharedDB14->fetch('SELECT v FROM r2_guard')->rows;

         // 14c) R2-SDB-5: Evictions::$pending RAII guard drops to 0 on destroy before deferred callback fires
         $Select14 = new Select($Peers);
         $Select14->loop = true;
         TCP_Server_CLI::$Event = $Select14;
         $Fiber14 = new Fiber(static function (): void {
            Fiber::suspend();
         });
         $Fiber14->start();
         $Ctx14 = new stdClass;
         $admitted14 = Evictions::evict($Fiber14, $Ctx14, $Enter, $Leave, $Parked, $AdmitB, $Clear, 0, 65_536);
         $pendingMid14 = Evictions::$pending;
         unset($Fiber14, $Ctx14);
         $Select14->destroy();
         $pendingAfterDestroy14 = Evictions::$pending;

         // 14d) R3-SDB1-query & R3-SDB1-tx-finally:
         //   - Direct SQLite Database::fetch() OUTSIDE transact() refuses postponed Eviction before SQLite prepare()
         //   - Unawaited Queued op inside transact() is locally cancelled in outermost finally before adopt()
         $Select14d = new Select($Peers);
         $Select14d->loop = true;
         TCP_Server_CLI::$Event = $Select14d;
         $r3Sdb1 = [];
         $done14d = 0;
         $finish14d = static function () use (&$done14d, $Select14d): void {
            if (++$done14d >= 2) {
               $Select14d->defer(microtime(true) + 0.02, static function () use ($Select14d): void {
                  $Select14d->loop = false;
               });
            }
         };

         [$Resp14q] = $Bind();
         $Resp14q->defer(static function (Response $Deferred) use ($SQL14, &$r3Sdb1, $finish14d): void {
            $Deferred->wait();
            $DB = $Deferred->mount(new Database($SQL14), 'DB');
            $Listener = static function (): void {
               /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
               $Self = Fiber::getCurrent();
               Cancellation::fetch($Self)?->cancel();
            };
            Emitter::$Instance->listen(SQLEvents::Executed, $Listener);
            try {
               try {
                  Announcements::interject(SQLEvents::Executed);
               }
               finally {
                  Emitter::$Instance->forget(SQLEvents::Executed, $Listener);
               }
               $DB->fetch("INSERT INTO r2_guard VALUES ('unsent-direct')");
            }
            catch (Eviction) {
               $r3Sdb1['direct_caught'] = Eviction::class;
            }
            finally {
               $finish14d();
            }
         }, evict: true);

         [$Resp14f] = $Bind();
         $Resp14f->defer(static function (Response $Deferred) use ($SQL14, &$r3Sdb1, $finish14d): void {
            $Deferred->wait();
            $DB = $Deferred->mount(new Database($SQL14), 'DB');
            $TxOpProp = new ReflectionProperty(Transaction::class, 'Operation');
            $QueuedTxOp = null;
            try {
               $DB->transact(static function (Transaction $Tx) use ($SQL14, $TxOpProp, &$QueuedTxOp): void {
                  $QueuedTxOp = new SQLOperation($Tx->Operation->Connection, "INSERT INTO r2_guard VALUES ('unsent-tx-finally')", [], 5.0);
                  $QueuedTxOp->Pool = $SQL14->Pool;
                  $QueuedTxOp->state = OperationStates::Queued;
                  $TxOpProp->setValue($Tx, $QueuedTxOp);
                  /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
                  $Self = Fiber::getCurrent();
                  Cancellation::fetch($Self)?->cancel();
                  throw new Eviction;
               });
            }
            catch (Eviction) {
               $r3Sdb1['tx_finally_caught'] = Eviction::class;
            }
            finally {
               $r3Sdb1['tx_queued_state'] = $QueuedTxOp !== null ? $QueuedTxOp->state->name : 'null';
               $finish14d();
            }
         }, evict: true);

         $Select14d->defer(microtime(true) + 1.5, static function () use ($Select14d): void {
            $Select14d->loop = false;
         });
         $Select14d->loop();
         $rowsAfterSdb1 = $SharedDB14->fetch('SELECT v FROM r2_guard')->rows;

         // 14e) R3-2 (nested savepoint + concurrent peer shared Database & rollback overflow cleanup + disconnect settled prune)
         //   and R3-3 (Database::clean() preserves concurrent peer relay dedup)
         $r3Dir = Temporaries::reserve('wpi-evict-r3');
         $r3File = "{$r3Dir}/r3.sqlite";
         $r3Res = [];
         try {
            $SQLR3 = new SQL([
               'driver' => 'sqlite',
               'database' => $r3File,
               'timeout' => 5.0,
               'pool' => ['min' => 0, 'max' => 4],
            ]);
            $SQLR3->await($SQLR3->query('CREATE TABLE r3_t (tag TEXT)'));

            // R3-2a: Nested savepoint exit ($entry > 0) must NOT remove outer $TxA from $SharedR3->Transactions
            $SelectR3 = new Select($Peers);
            $SelectR3->loop = true;
            TCP_Server_CLI::$Event = $SelectR3;
            $SharedR3 = new Database($SQLR3);
            [$RespR3A] = $Bind();
            [$RespR3B] = $Bind();
            $RespR3A->mount($SharedR3, 'DB');
            $RespR3B->mount($SharedR3, 'DB');
            $doneR3 = 0;

            $RespR3A->defer(static function (Response $Deferred) use (&$r3Res, &$doneR3, $SelectR3): void {
               try {
                  $Deferred->DB->transact(static function (Transaction $TxA) use ($Deferred, &$r3Res): void {
                     $Deferred->DB->await($TxA->query('SELECT 1'));
                     $Deferred->DB->transact(static function (Transaction $TxInner) use ($Deferred): void {
                        $Deferred->DB->await($TxInner->query('SELECT 2'));
                        $Deferred->sleep(0.08);
                     });
                     try {
                        try {
                           $Deferred->sleep(5.0);
                        }
                        finally {
                           throw new RuntimeException('cleanup-throw');
                        }
                     }
                     catch (RuntimeException) {
                        $Commit = $Deferred->DB->await($TxA->commit());
                        $r3Res['nested_commit_err'] = $Commit->error;
                     }
                  });
               }
               catch (Throwable) {
                  // Outer transact() aborts and rolls back
               }
               if (++$doneR3 >= 2) {
                  $SelectR3->loop = false;
               }
            }, evict: false);

            $RespR3B->defer(static function (Response $Deferred) use (&$r3Res, &$doneR3, $SelectR3): void {
               $Deferred->sleep(0.02);
               $Deferred->DB->transact(static function (Transaction $TxB) use ($Deferred): void {
                  $Deferred->DB->await($TxB->query("INSERT INTO r3_t VALUES ('r3_2_b_legit')"));
                  $Deferred->sleep(0.25);
               });
               $r3Res['b_committed'] = true;
               if (++$doneR3 >= 2) {
                  $SelectR3->loop = false;
               }
            }, evict: false);

            $CancelR3A = (new ReflectionProperty(Response::class, 'Cancellation'))->getValue($RespR3A);
            assert($CancelR3A instanceof Cancellation);
            $SelectR3->defer(microtime(true) + 0.14, static function () use ($CancelR3A): void {
               $CancelR3A->cancel();
            });
            $SelectR3->defer(microtime(true) + 1.5, static function () use ($SelectR3): void {
               $SelectR3->loop = false;
            });
            $SelectR3->loop();
            $SelectR3->destroy();
            $r3Rows = $SQLR3->await($SQLR3->query('SELECT tag FROM r3_t'))->Result?->rows ?? [];
            $r3Res['tags'] = array_map(static fn (array $r): string => (string) $r['tag'], $r3Rows);

            // R3-2b: Rollback path overflow map cleanup + disconnect() pruning settled entries
            $SelectR3b = new Select($Peers);
            $SelectR3b->loop = true;
            TCP_Server_CLI::$Event = $SelectR3b;
            $SharedR3b = new Database($SQLR3);
            [$RespRbA] = $Bind();
            [$RespRbB] = $Bind();
            $RespRbA->mount($SharedR3b, 'DB');
            $RespRbB->mount($SharedR3b, 'DB');
            $doneRb = 0;
            $rbSlept = false;

            $RespRbA->defer(static function (Response $Deferred) use (&$doneRb, &$rbSlept, $SelectR3b): void {
               $RbWait = static function () use ($Deferred, &$rbSlept): void {
                  if ($rbSlept) {
                     return;
                  }
                  $rbSlept = true;
                  $Deferred->sleep(0.08);
               };
               Emitter::$Instance->listen(TxEvents::Rollback, $RbWait);
               try {
                  $Deferred->DB->transact(static function (Transaction $TxA) use ($Deferred): void {
                     $Deferred->DB->await($TxA->query('SELECT 1'));
                     throw new RuntimeException('force-rb');
                  });
               }
               catch (RuntimeException) {
                  // Expected rollback failure
               }
               finally {
                  Emitter::$Instance->forget(TxEvents::Rollback, $RbWait);
               }
               if (++$doneRb >= 2) {
                  $SelectR3b->loop = false;
               }
            }, evict: true);

            $RespRbB->defer(static function (Response $Deferred) use (&$doneRb, $SelectR3b): void {
               $Deferred->sleep(0.03);
               $Deferred->DB->transact(static function (Transaction $TxB) use ($Deferred): void {
                  $Deferred->DB->await($TxB->query('SELECT 2'));
               });
               if (++$doneRb >= 2) {
                  $SelectR3b->loop = false;
               }
            }, evict: true);

            $SelectR3b->defer(microtime(true) + 1.5, static function () use ($SelectR3b): void {
               $SelectR3b->loop = false;
            });
            $SelectR3b->loop();
            $SelectR3b->destroy();
            $TxsProp = new ReflectionProperty(Database::class, 'Transactions');
            $r3Res['rb_slept'] = $rbSlept;
            $r3Res['rb_overflow'] = count((array) $TxsProp->getValue($SharedR3b));

            // disconnect() prunes already-settled entries from $Transactions
            $SettledGen = Cancellation::open(new Fiber(static function (): void {}));
            $SettledGen->finish();
            $DummyTx = $SQLR3->begin();
            $SQLR3->await($DummyTx->Operation);
            $TxsProp->setValue($SharedR3b, [999 => [$DummyTx, $SettledGen]]);
            $SharedR3b->disconnect();
            $r3Res['pruned_settled'] = count((array) $TxsProp->getValue($SharedR3b));
            $SQLR3->await($DummyTx->rollback());

            // R3-3: Database::clean() preserves relay dedup for concurrent live peer
            $SharedR3c = new Database($SQLR3);
            $LongFiber = new Fiber(static function () use ($SharedR3c): void {
               for ($i = 0; $i < 5; $i++) {
                  $SharedR3c->transact(static function (Transaction $Tx, Database $DB): void {
                     $DB->fetch('SELECT 1');
                  });
                  Fiber::suspend();
               }
            });
            $LongGen = Cancellation::open($LongFiber);
            $LongFiber->start();
            for ($i = 0; $i < 4; $i++) {
               $ShortFiber = new Fiber(static function () use ($SharedR3c): void {
                  $SharedR3c->transact(static function (Transaction $Tx, Database $DB): void {
                     $DB->fetch('SELECT 1');
                  });
                  $SharedR3c->clean();
               });
               $ShortGen = Cancellation::open($ShortFiber);
               $ShortFiber->start();
               $ShortGen->finish();
               $SharedR3c->clean();
               if ($LongFiber->isSuspended()) {
                  $LongFiber->resume();
               }
            }
            $r3Res['clean_extra_targets'] = count((array) $ExtraTargetsProp->getValue($LongGen));
            $LongGen->finish();
         }
         finally {
            file_exists($r3File) && @unlink($r3File);
            @rmdir($r3Dir);
         }

         yield assert(
            assertion: $queuedUntouched === true
               && $extraCountA === 0
               && $extraCountB === 0
               && is_array($bResult)
               && ($bResult['abandonedMid'] ?? true) === false
               && count($rows14) === 1
               && ($rows14[0]['v'] ?? '') === 'b-survived'
               && $admitted14 === true
               && $pendingMid14 === 1
               && $pendingAfterDestroy14 === 0
               && Evictions::count() === 0
               && ($r3Sdb1['direct_caught'] ?? '') === Eviction::class
               && ($r3Sdb1['tx_finally_caught'] ?? '') === Eviction::class
               && ($r3Sdb1['tx_queued_state'] ?? '') === 'Failed'
               && count($rowsAfterSdb1) === 1
               && ($r3Res['nested_commit_err'] ?? '') === 'SQL transaction was abandoned: it can only be rolled back.'
               && ($r3Res['b_committed'] ?? false) === true
               && ($r3Res['tags'] ?? []) === ['r3_2_b_legit']
               && ($r3Res['rb_slept'] ?? false) === true
               && ($r3Res['rb_overflow'] ?? -1) === 0
               && ($r3Res['pruned_settled'] ?? -1) === 0
               && ($r3Res['clean_extra_targets'] ?? -1) === 0,
            description: 'R2-SDB-1/2/5 & R3-1/2/3/SDB1: finish/query/tx-finally skip unsent ops, shared Database nested savepoint/rollback/clean dedup & Evictions::$pending RAII: '
               . json_encode([
                  $queuedUntouched,
                  $extraCountA,
                  $extraCountB,
                  $bResult,
                  $rows14,
                  $admitted14,
                  $pendingMid14,
                  $pendingAfterDestroy14,
                  Evictions::count(),
                  $r3Sdb1,
                  $rowsAfterSdb1,
                  $r3Res,
               ])
         );
      }
      finally {
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         if ($hadEvent && $OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldBudget;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         Evictions::$grace = $oldGrace;
         Template::$path = $oldTemplatePath;
         Template::$layout = $oldTemplateLayout;
         foreach ($WPIBackup as $prop => $val) {
            (new ReflectionProperty(WPIContainer::class, $prop))->setValue($WPI, $val);
         }
      }
   })
);
