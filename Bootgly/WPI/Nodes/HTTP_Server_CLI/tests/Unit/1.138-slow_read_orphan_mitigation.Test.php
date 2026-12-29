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
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session as WSSession;


/**
 * H-HSC-32 / H-HSC-33 — Slow-read `FIN_WAIT_1`/`LAST_ACK`/`TCP_CLOSING` kernel
 * socket-buffer orphan mitigation + pressured buffered adaptive close:
 * (A) Positive orphan control + adaptive `Connection: close` on buffered HTTP/1.x
 *     responses & `HEAD` on streamed routes when `SO_MEMINFO` is available
 *     (falling back to `< 3 KiB` when unavailable), live `/proc/net/tcp` 0-orphan
 *     end-to-end check, and chunked/streamed `GET` suppression;
 * (B) Cumulative `4 KiB` `$largeWrite` latch blocking sequential stuffing,
 *     `15 KiB` & partial-drain-to-`< 16 KiB` bypasses, `$writtenTotal + $gathered`
 *     cumulative bypass, `Packages::upload()`, and fast-lane `defer() === false`;
 * (C) Completed peer `close()` closes immediately in 0 ms; unread `SHUT_WR`
 *     (`LAST_ACK`), post-linger `SHUT_WR` (`TCP_CLOSING`), `discard()` drain/budget
 *     (zero `$SlowLingering` leak), progress-based `retire()` (`>= 16 KiB` drained
 *     spares slow-WAN; stalled capped at 4/60s), and ceiling `linger()`;
 * (D) Separate O(1) `$Lingering`/`$SlowLingering` (250 ms grace, 50 ms WAN-RTT
 *     overflow floor at 50–85%, immediate > 85%), centralized `Connection::close()`
 *     across `inspect()`/`expire()`/`reclaim()`/`retain()`, `SSE::close()` and
 *     `HTTP_Server_CLI::shed()` preserving in-flight 32 KiB writes;
 * (E) Active TLSv1.2/1.3 small-`SO_RCVBUF` `linger()->retire()` RST (0 orphans),
 *     drained TLS immediate close, HTTP/2 TLS zero plaintext `$outbox`/`GOAWAY` leak,
 *     and `Connection::wipe()` reset;
 * (F) Strict SemVer PATCH BC: every new symbol across all touched classes is `private`.
 */
return new Test(
   description: 'H-HSC-32: kernel-exact SO_MEMINFO orphan guard, split O(1) slow-linger reclamation, progress-aware retire, SSE/shed/H2-TLS safety, and zero FIN_WAIT_1/LAST_ACK/CLOSING orphans',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMax = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldPerIP = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldPendingHS = TCP_Server_CLI::$maxPendingHandshakes;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldWriteWall = TCP_Server_CLI::$maxWriteWallTime;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $Scopes = new ReflectionProperty(Ownership::class, 'Scopes');
      $savedScopes = $Scopes->getValue();
      $oldConnections = Connections::$Connections;
      $oldIpConns = Connections::$ipConnections;
      $oldBlacklist = Connections::$blacklist;
      $oldPendingCount = Connections::$pendingHandshakes;
      $oldRefused = Connections::$refused;
      $oldErrors = Connections::$errors;
      $oldStats = Connections::$stats;
      $oldAccepted = Connections::$accepted;
      $oldClosed = Connections::$closed;

      $getStatic = static function (string $class, string $prop): mixed {
         $Ref = new ReflectionProperty($class, $prop);
         return $Ref->getValue(null);
      };
      $setStatic = static function (string $class, string $prop, mixed $value): void {
         $Ref = new ReflectionProperty($class, $prop);
         $Ref->setValue(null, $value);
      };
      $getProp = static function (object $Target, string $class, string $prop): mixed {
         $Ref = new ReflectionProperty($class, $prop);
         return $Ref->getValue($Target);
      };
      $setProp = static function (object $Target, string $class, string $prop, mixed $value): void {
         $Ref = new ReflectionProperty($class, $prop);
         $Ref->setValue($Target, $value);
      };

      $savedLingering = $getStatic(Connections::class, 'Lingering');
      $savedSlowLingering = $getStatic(Connections::class, 'SlowLingering');
      $savedCarrying = $getStatic(Connections::class, 'Carrying');
      $savedSupervised = $getStatic(Connections::class, 'Supervised');
      $savedSweeper = $getStatic(Connections::class, 'Sweeper');
      $savedSweep = $getStatic(Connections::class, 'sweep');
      $savedStalledExhausted = $getStatic(Connections::class, 'stalledExhaustedAt');
      $savedSaturated = $getStatic(Connections::class, 'saturated');
      $savedSaturatedRecently = $getStatic(Connections::class, 'saturatedRecently');
      $savedConnPressured = $getStatic(Connections::class, 'pressured');
      $savedEncPressured = $getStatic(Encoder_::class, 'pressured');
      $savedEncMeminfo = $getStatic(Encoder_::class, 'meminfo');
      $savedEncBound = $getStatic(Encoder_::class, 'bound');
      $savedResMeminfo = $getStatic(Response::class, 'meminfo');
      $savedResBound = $getStatic(Response::class, 'pressureBound');

      $Listener = null;
      $Sockets = [];
      $Live = [];
      $TempFiles = [];

      $hasProcTcp = @is_readable('/proc/net/tcp');
      // @ Count server-side FIN_WAIT_1 (04), LAST_ACK (09), and TCP_CLOSING (0B)
      //   orphans on a loopback listener port via Linux /proc/net/tcp.
      $countOrphans = static function (int $port) use ($hasProcTcp): int {
         if ($hasProcTcp === false) {
            return 0;
         }
         $lines = @file('/proc/net/tcp');
         if ($lines === false) {
            return 0;
         }
         $hexPort = sprintf('%04X', $port);
         $orphans = 0;
         foreach ($lines as $idx => $line) {
            if ($idx === 0) {
               continue;
            }
            $cols = preg_split('/\s+/', trim($line));
            if (
               is_array($cols)
               && isSet($cols[1], $cols[3], $cols[9])
               && str_ends_with($cols[1], ":{$hexPort}")
               && $cols[9] === '0'
            ) {
               if ($cols[3] === '04' || $cols[3] === '09' || $cols[3] === '0B') {
                  $orphans++;
               }
            }
         }
         return $orphans;
      };

      try {
         Timer::del();
         Cache::flush();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 32;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$maxPendingHandshakes = 256;

         $Server = new HTTP_Server_CLI;
         $Collection = new Connections($Server);
         $Select = new Select($Collection);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;
         $WPI->Server = $Server;

         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('Could not bind loopback listener');
         }
         $address = stream_socket_get_name($Listener, false);
         if ($address === false) {
            throw new RuntimeException('Could not resolve listener address');
         }
         $port = (int) parse_url("tcp://{$address}", PHP_URL_PORT);

         // @ Connect a client with small pre-connect SO_RCVBUF (4 KiB) so
         //   >= 4 KiB writes stay queued in server kernel SO_SNDBUF independent
         //   of host tcp_rmem tuning (makes orphan checks non-vacuous).
         $connectSmall = static function (int $targetPort, string $targetAddr) {
            if (function_exists('socket_create') && function_exists('socket_export_stream')) {
               $Sock = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
               if ($Sock !== false) {
                  @socket_set_option($Sock, SOL_SOCKET, SO_RCVBUF, 4_096);
                  if (@socket_connect($Sock, '127.0.0.1', $targetPort)) {
                     $Stream = @socket_export_stream($Sock);
                     if ($Stream !== false) {
                        return $Stream;
                     }
                  }
                  @socket_close($Sock);
               }
            }
            $Client = stream_socket_client("tcp://{$targetAddr}", $errno, $errstr, 2);
            if ($Client === false) {
               throw new RuntimeException("Client connect failed: {$errstr}");
            }
            return $Client;
         };

         $pair = static function (bool $smallRcvBuf = false) use ($Listener, $address, $port, $connectSmall, &$Sockets, &$Live): array {
            $Client = $smallRcvBuf
               ? $connectSmall($port, $address)
               : stream_socket_client("tcp://{$address}", $errno, $errstr, 2);
            if ($Client === false) {
               throw new RuntimeException('Client connect failed');
            }
            $Accepted = stream_socket_accept($Listener, 2);
            if ($Accepted === false) {
               fclose($Client);
               throw new RuntimeException('Server accept failed');
            }
            stream_set_blocking($Client, false);
            stream_set_blocking($Accepted, false);
            $Connection = new Connection($Accepted, '127.0.0.1', 50000 + count($Live));
            $Connection->status = Connections::STATUS_ESTABLISHED;
            Connections::$Connections[$Connection->id] = $Connection;
            $Sockets[] = $Client;
            $Sockets[] = $Accepted;
            $Live[] = $Connection;

            return [$Client, $Accepted, $Connection];
         };

         $waitReadable = static function ($Sock, float $sec = 1.0): void {
            $r = [$Sock];
            $w = null;
            $e = null;
            @stream_select($r, $w, $e, (int) $sec, (int) (($sec - (int) $sec) * 1_000_000));
         };

         // # (A0) Positive orphan control (non-vacuous: false unless Linux confirms >= 1 orphan)
         $controlPassed = ! ($hasProcTcp && defined('SO_MEMINFO'));
         if ($hasProcTcp && defined('SO_MEMINFO')) {
            $cCtrl = $connectSmall($port, $address);
            $Sockets[] = $cCtrl;
            $aCtrl = stream_socket_accept($Listener, 2);
            if ($aCtrl !== false) {
               stream_set_blocking($aCtrl, false);
               fwrite($aCtrl, str_repeat('K', 307_200));
               $RawCtrl = @socket_import_stream($aCtrl);
               $miCtrl = $RawCtrl !== false ? @socket_get_option($RawCtrl, SOL_SOCKET, SO_MEMINFO) : null;
               unset($RawCtrl);
               fclose($aCtrl);
               usleep(30_000);
               $orphansCtrl = $countOrphans($port);
               $controlPassed = is_array($miCtrl)
                  && ($miCtrl['wmem_queued'] ?? 0) >= 4_096
                  && $orphansCtrl >= 1;
            }
            fclose($cCtrl);
            usleep(30_000);
         }
         yield new Assertion(description: 'A0: positive control confirms bare fclose() with unread 300 KiB queues >= 4 KiB in SO_MEMINFO and creates >= 1 FIN_WAIT_1 orphan')
            ->expect($controlPassed)
            ->to->be(true)->assert();

         // # (A1–A6) Adaptive Connection: close on buffered & HEAD routes (H-HSC-33)
         //   with SO_MEMINFO fallback (< 3 KiB) and live 0-orphan slow-read verification
         $Router = new Router;
         $smallBoundary = str_repeat('a', 3_071);
         $largeBoundary = str_repeat('b', 4_000);
         $rangePayload = str_repeat('R', 8_192);
         $bigPayload = str_repeat('A', 20_000);
         $slowReadPayload = str_repeat('M', 307_200);
         $bigErrorPayload = str_repeat('E', 5_000);
         $cacheRuns = 0;
         SAPI::$Handler = static function (Request $Request, Response $Response) use ($Router, $smallBoundary, $largeBoundary, $rangePayload, $bigPayload, $slowReadPayload, $bigErrorPayload, &$cacheRuns) {
            yield $Router->route('/small', static function (Request $Req, Response $Res) use ($smallBoundary) {
               return $Res->Plaintext->send($smallBoundary);
            }, 'GET');
            yield $Router->route('/boundary-4k', static function (Request $Req, Response $Res) use ($largeBoundary) {
               return $Res->Plaintext->send($largeBoundary);
            }, 'GET');
            yield $Router->route('/range-8k', static function (Request $Req, Response $Res) use ($rangePayload) {
               return $Res->Plaintext->send($rangePayload);
            }, 'GET');
            yield $Router->route('/large', static function (Request $Req, Response $Res) use ($bigPayload) {
               return $Res->Plaintext->send($bigPayload);
            }, 'GET');
            yield $Router->route('/slow-300k', static function (Request $Req, Response $Res) use ($slowReadPayload) {
               return $Res->Plaintext->send($slowReadPayload);
            }, 'GET');
            yield $Router->route('/cached-large', static function (Request $Req, Response $Res) use ($bigPayload, &$cacheRuns) {
               $cacheRuns++;
               $Res->cache = 60;
               return $Res->Plaintext->send($bigPayload);
            }, 'GET');
            yield $Router->route('/chunked', static function (Request $Req, Response $Res) {
               $Res->Header->set('Transfer-Encoding', 'chunked');
               $Res->chunked = true;
               return $Res->send('small-chunk');
            }, 'GET');
            yield $Router->route('/streamed', static function (Request $Req, Response $Res) {
               $Res->stream = true;
               return $Res->send('stream-head');
            }, ['GET', 'HEAD']);
            yield $Router->route('/deferred-small', static function (Request $Req, Response $Res) {
               return $Res->defer(static function (Response $D): void {
                  $D(code: 200, body: 'deferred-ok');
               });
            }, 'GET');
            yield $Router->route('/deferred-large', static function (Request $Req, Response $Res) use ($bigPayload) {
               return $Res->defer(static function (Response $D) use ($bigPayload): void {
                  $D(code: 200, body: $bigPayload);
               });
            }, 'GET');
            yield $Router->route('/deferred-error-small', static function (Request $Req, Response $Res) {
               return $Res->defer(static function (): void {
                  throw new RuntimeException('boom-small');
               });
            }, 'GET');
            yield $Router->route('/deferred-error-large', static function (Request $Req, Response $Res) use ($bigErrorPayload) {
               return $Res->defer(static function () use ($bigErrorPayload): void {
                  throw new RuntimeException($bigErrorPayload);
               });
            }, 'GET');
         };
         SAPI::$Middlewares = new Middlewares;
         HTTP_Server_CLI::$Router = $Router;
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;

         // (A1) 3,071 B response (< 3 KiB boundary) under pressure -> adaptive Connection: close fires
         [$cA1, , $ConnA1] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqSmall = "GET /small HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Decoder->decode($ConnA1, $reqSmall, strlen($reqSmall));
         $len = null;
         $wireSmall = Encoder_::encode($ConnA1, $len);
         yield new Assertion(description: 'A1: adaptive Connection: close fires on 3,071 B (< 3 KiB) response under pressure')
            ->expect(str_contains($wireSmall, "Connection: close\r\n") && $ConnA1->closeAfterWrite === true)
            ->to->be(true)->assert();
         $ConnA1->close();
         fclose($cA1);

         // (A2) 4,000 B & cached 20 KiB buffered routes under pressure -> adaptive Connection: close fires (H-HSC-33)
         //      while chunked/streamed remain suppressed (A3) and H-HSC-32 $SlowLingering+SO_MEMINFO prevents orphans
         [$cA2, , $ConnA2] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqBound = "GET /boundary-4k HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Decoder->decode($ConnA2, $reqBound, strlen($reqBound));
         $len = null;
         $wireBound = Encoder_::encode($ConnA2, $len);
         $boundCloses = $getStatic(Encoder_::class, 'pressured') === true
            && str_contains($wireBound, "Connection: close\r\n") === true
            && $ConnA2->closeAfterWrite === true
            && strlen($wireBound) > 4_000;
         $ConnA2->close();
         fclose($cA2);

         // Warm /cached-large unpressured, then request under pressure:
         // replay() bypasses cache under pressure, handler serves 20 KiB with Connection: close
         Cache::flush();
         $cacheRuns = 0;
         [$cA2c1, , $ConnA2c1] = $pair();
         SAPI::$Middlewares = new Middlewares;
         $setStatic(Encoder_::class, 'pressured', false);
         $setStatic(Connections::class, 'pressured', false);
         $reqCache = "GET /cached-large HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA2c1, $reqCache, strlen($reqCache));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         $wireCacheWarm = Encoder_::encode($ConnA2c1, $len);
         $ConnA2c1->close();
         fclose($cA2c1);

         [$cA2c2, , $ConnA2c2] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA2c2, $reqCache, strlen($reqCache));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         $wireCachePressured = Encoder_::encode($ConnA2c2, $len);
         $ConnA2c2->close();
         fclose($cA2c2);

         // Non-SO_MEMINFO fallback (R1-H1): when $meminfo === false, >= 3 KiB buffered suppresses adaptive close
         [$cA2nf, , $ConnA2nf] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $prevEncMem = $getStatic(Encoder_::class, 'meminfo');
         $setStatic(Encoder_::class, 'meminfo', false);
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA2nf, $reqBound, strlen($reqBound));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         $wireNoMem = Encoder_::encode($ConnA2nf, $len);
         $noMemSuppressed = $getStatic(Encoder_::class, 'pressured') === true
            && strlen($wireNoMem) > 4_000
            && str_contains($wireNoMem, "Connection: close\r\n") === false
            && $ConnA2nf->closeAfterWrite === false;
         $setStatic(Encoder_::class, 'meminfo', $prevEncMem);
         $ConnA2nf->close();
         fclose($cA2nf);

         // HEAD on streamed route under pressure (R1-M4): sends headers only -> adaptive close fires
         [$cA2hd, , $ConnA2hd] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqHeadStream = "HEAD /streamed HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA2hd, $reqHeadStream, strlen($reqHeadStream));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         $wireHeadStream = Encoder_::encode($ConnA2hd, $len);
         $headStreamCloses = $getStatic(Encoder_::class, 'pressured') === true
            && str_starts_with($wireHeadStream, 'HTTP/1.1 200')
            && HTTP_Server_CLI::$Response->cacheable === false
            && str_contains($wireHeadStream, 'stream-head') === false
            && str_contains($wireHeadStream, "Connection: close\r\n") === true
            && $ConnA2hd->closeAfterWrite === true;
         $ConnA2hd->close();
         fclose($cA2hd);

         // End-to-end pressured slow-read on 8 KiB & 300 KiB buffered routes via reading() -> linger()/retire() -> 0 orphans (R1-H4, R2-M2)
         $RetireMethod = new ReflectionMethod(TCPPackages::class, 'retire');
         $prevEncoder = TCP_Server_CLI::$Encoder;
         TCP_Server_CLI::$Encoder = new Encoder_;
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);

         [$cA2r8, $sA2r8, $ConnA2r8] = $pair(smallRcvBuf: true);
         fwrite($cA2r8, "GET /range-8k HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
         $waitReadable($sA2r8);
         $ConnA2r8->reading($sA2r8);
         $e2e8kArmed = $getProp($ConnA2r8, TCPPackages::class, 'largeWrite') === true
            && (
               (
                  $ConnA2r8->lingering > 0
                  && (
                     defined('SO_MEMINFO') === false
                     || isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnA2r8)])
                  )
               )
               || $ConnA2r8->closeAfterDrain === true
            );
         if ($ConnA2r8->lingering > 0) {
            $RetireMethod->invoke(null, $ConnA2r8);
         }
         else if ($ConnA2r8->status <= Connections::STATUS_ESTABLISHED) {
            $ConnA2r8->close();
         }
         usleep(30_000);
         $e2e8kZeroOrphans = $e2e8kArmed
            && $ConnA2r8->status === Connections::STATUS_CLOSED
            && $getStatic(Connections::class, 'SlowLingering') === []
            && $countOrphans($port) === 0;
         fclose($cA2r8);

         [$cA2r300, $sA2r300, $ConnA2r300] = $pair(smallRcvBuf: true);
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         fwrite($cA2r300, "GET /slow-300k HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
         $waitReadable($sA2r300);
         $ConnA2r300->reading($sA2r300);
         $e2e300kArmed = $getProp($ConnA2r300, TCPPackages::class, 'largeWrite') === true
            && (
               (
                  $ConnA2r300->lingering > 0
                  && (
                     defined('SO_MEMINFO') === false
                     || isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnA2r300)])
                  )
               )
               || $ConnA2r300->closeAfterDrain === true
            );
         if ($ConnA2r300->lingering > 0) {
            $RetireMethod->invoke(null, $ConnA2r300);
         }
         else if ($ConnA2r300->status <= Connections::STATUS_ESTABLISHED) {
            $ConnA2r300->close();
         }
         usleep(30_000);
         $e2e300kZeroOrphans = $e2e300kArmed
            && $ConnA2r300->status === Connections::STATUS_CLOSED
            && $getStatic(Connections::class, 'SlowLingering') === []
            && $countOrphans($port) === 0;
         fclose($cA2r300);
         TCP_Server_CLI::$Encoder = $prevEncoder;

         yield new Assertion(description: 'A2: adaptive close fires on buffered/cached/HEAD routes (H-HSC-33), suppresses on non-SO_MEMINFO fallback, and leaves 0 Linux orphans on pressured 8 KiB / 300 KiB slow-reads')
            ->expect([
               'boundary_4k_closes' => $boundCloses,
               'cache_populated' => Cache::$entries !== [],
               'cache_bypassed_under_pressure' => $cacheRuns === 2,
               'cache_wire_large' => strlen($wireCacheWarm) > 20_000 && strlen($wireCachePressured) > 20_000,
               'cache_close_header' => str_contains($wireCachePressured, "Connection: close\r\n") === true,
               'cache_close_flag' => $ConnA2c2->closeAfterWrite === true,
               'non_meminfo_suppressed' => $noMemSuppressed,
               'head_stream_closes' => $headStreamCloses,
               'e2e_8k_zero_orphans' => $e2e8kZeroOrphans,
               'e2e_300k_zero_orphans' => $e2e300kZeroOrphans,
            ])
            ->to->be([
               'boundary_4k_closes' => true,
               'cache_populated' => true,
               'cache_bypassed_under_pressure' => true,
               'cache_wire_large' => true,
               'cache_close_header' => true,
               'cache_close_flag' => true,
               'non_meminfo_suppressed' => true,
               'head_stream_closes' => true,
               'e2e_8k_zero_orphans' => true,
               'e2e_300k_zero_orphans' => true,
            ])->assert();

         // (A3) Chunked (H-HSC-34: closes under SO_MEMINFO pressure, suppressed on non-SO_MEMINFO) and streamed (suppressed)
         [$cA3, , $ConnA3] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqChunked = "GET /chunked HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Decoder->decode($ConnA3, $reqChunked, strlen($reqChunked));
         $len = null;
         $wireChunked = Encoder_::encode($ConnA3, $len);
         $chunkedCloses = $getStatic(Encoder_::class, 'pressured') === true
            && str_contains($wireChunked, "Connection: close\r\n") === $getStatic(Encoder_::class, 'meminfo')
            && $ConnA3->closeAfterWrite === $getStatic(Encoder_::class, 'meminfo');
         $ConnA3->close();
         fclose($cA3);

         [$cA3nf, , $ConnA3nf] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $prevEncMemA3 = $getStatic(Encoder_::class, 'meminfo');
         $setStatic(Encoder_::class, 'meminfo', false);
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA3nf, $reqChunked, strlen($reqChunked));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         $wireChunkedNoMem = Encoder_::encode($ConnA3nf, $len);
         $chunkedNoMemSuppressed = $getStatic(Encoder_::class, 'pressured') === true
            && str_contains($wireChunkedNoMem, "Connection: close\r\n") === false
            && $ConnA3nf->closeAfterWrite === false;
         $setStatic(Encoder_::class, 'meminfo', $prevEncMemA3);
         $ConnA3nf->close();
         fclose($cA3nf);

         [$cA3b, , $ConnA3b] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqStreamed = "GET /streamed HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Decoder->decode($ConnA3b, $reqStreamed, strlen($reqStreamed));
         $len = null;
         $wireStreamed = Encoder_::encode($ConnA3b, $len);
         $streamedSuppressed = $getStatic(Encoder_::class, 'pressured') === true
            && str_contains($wireStreamed, "Connection: close\r\n") === false
            && $ConnA3b->closeAfterWrite === false;
         $ConnA3b->close();
         fclose($cA3b);

         yield new Assertion(description: 'A3: adaptive Connection: close fires on chunked responses under SO_MEMINFO pressure (H-HSC-34), suppresses on non-SO_MEMINFO fallback, and stays suppressed on streamed file responses')
            ->expect($chunkedCloses && $chunkedNoMemSuppressed && $streamedSuppressed)
            ->to->be(true)->assert();

         // (A4) Explicit client Connection: close on >= 3 KiB still honors client intent
         [$cA4, , $ConnA4] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqLargeClose = "GET /large HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n";
         HTTP_Server_CLI::$Decoder->decode($ConnA4, $reqLargeClose, strlen($reqLargeClose));
         $len = null;
         $wireLargeClose = Encoder_::encode($ConnA4, $len);
         $explicitCloseHonored = $ConnA4->closeAfterWrite === true
            && str_contains($wireLargeClose, "Connection: close\r\n");
         $ConnA4->close();
         fclose($cA4);

         yield new Assertion(description: 'A4: explicit client Connection: close on >= 3 KiB still sets closeAfterWrite')
            ->expect($explicitCloseHonored)
            ->to->be(true)->assert();

         // (A5–A6) Deferred Response::loop(): buffered success & error replies close under pressure (with non-SO_MEMINFO fallback)
         $DefMiddlewares = new Middlewares;
         $DefMiddlewares->prepend(new class implements Recovering {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }
            public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
            {
               if (strlen($Throwable->getMessage()) >= 4_000) {
                  return $Response(code: 500, body: $Throwable->getMessage());
               }
               return null;
            }
         });
         SAPI::$Middlewares = $DefMiddlewares;
         [$cA5s, , $ConnA5s] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqDefSmall = "GET /deferred-small HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA5s, $reqDefSmall, strlen($reqDefSmall));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA5s, $len);
         $waitReadable($cA5s);
         $outDefSmall = (string) fread($cA5s, 4096);
         $ConnA5s->close();
         fclose($cA5s);

         [$cA5l, , $ConnA5l] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqDefLarge = "GET /deferred-large HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA5l, $reqDefLarge, strlen($reqDefLarge));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA5l, $len);
         $waitReadable($cA5l);
         $outDefLarge = (string) fread($cA5l, 4096);
         $largeDefClosing = $ConnA5l->closeAfterDrain === true || $ConnA5l->lingering > 0 || $ConnA5l->status > Connections::STATUS_ESTABLISHED;
         $ConnA5l->close();
         fclose($cA5l);

         [$cA6s, , $ConnA6s] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqDefErrS = "GET /deferred-error-small HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA6s, $reqDefErrS, strlen($reqDefErrS));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA6s, $len);
         $waitReadable($cA6s);
         $outDefErrS = (string) fread($cA6s, 4096);
         $ConnA6s->close();
         fclose($cA6s);

         [$cA6l, , $ConnA6l] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         $reqDefErrL = "GET /deferred-error-large HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA6l, $reqDefErrL, strlen($reqDefErrL));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA6l, $len);
         $waitReadable($cA6l);
         $outDefErrL = (string) fread($cA6l, 4096);
         $largeDefErrClosing = $ConnA6l->closeAfterDrain === true || $ConnA6l->lingering > 0 || $ConnA6l->status > Connections::STATUS_ESTABLISHED;
         $ConnA6l->close();
         fclose($cA6l);

         // Non-SO_MEMINFO fallback on deferred large success & error replies (R1-H1)
         $prevResMem = $getStatic(Response::class, 'meminfo');
         $setStatic(Response::class, 'meminfo', false);
         [$cA5nf, , $ConnA5nf] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA5nf, $reqDefLarge, strlen($reqDefLarge));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA5nf, $len);
         $waitReadable($cA5nf);
         $outDefLargeNoMem = (string) fread($cA5nf, 4096);
         $defLargeNoMemKept = $getStatic(Connections::class, 'pressured') === true
            && str_contains($outDefLargeNoMem, 'AAAA')
            && stripos($outDefLargeNoMem, "Connection: close\r\n") === false
            && $ConnA5nf->closeAfterDrain === false;
         $ConnA5nf->close();
         fclose($cA5nf);

         [$cA6nf, , $ConnA6nf] = $pair();
         $setStatic(Encoder_::class, 'pressured', true);
         $setStatic(Connections::class, 'pressured', true);
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Request->decode($ConnA6nf, $reqDefErrL, strlen($reqDefErrL));
         HTTP_Server_CLI::$Response = new Response;
         $len = null;
         Encoder_::encode($ConnA6nf, $len);
         $waitReadable($cA6nf);
         $outDefErrNoMem = (string) fread($cA6nf, 4096);
         $defErrNoMemKept = $getStatic(Connections::class, 'pressured') === true
            && str_contains($outDefErrNoMem, 'EEEE')
            && stripos($outDefErrNoMem, "Connection: close\r\n") === false
            && $ConnA6nf->closeAfterDrain === false;
         $ConnA6nf->close();
         fclose($cA6nf);
         $setStatic(Response::class, 'meminfo', $prevResMem);

         yield new Assertion(description: 'A5-A6: deferred Response::loop() closes small and large buffered success & error replies under pressure (H-HSC-33) and suppresses large when SO_MEMINFO is absent')
            ->expect([
               'small_closes' => str_contains($outDefSmall, 'deferred-ok') && stripos($outDefSmall, "Connection: close\r\n") !== false,
               'large_closes' => str_contains($outDefLarge, 'AAAA') && stripos($outDefLarge, "Connection: close\r\n") !== false && $largeDefClosing,
               'error_small_closes' => str_contains($outDefErrS, '500') && stripos($outDefErrS, "Connection: close\r\n") !== false,
               'error_large_closes' => str_contains($outDefErrL, '500') && str_contains($outDefErrL, 'EEEE') && stripos($outDefErrL, "Connection: close\r\n") !== false && $largeDefErrClosing,
               'non_meminfo_large_kept' => $defLargeNoMemKept,
               'non_meminfo_error_kept' => $defErrNoMemKept,
            ])
            ->to->be([
               'small_closes' => true,
               'large_closes' => true,
               'error_small_closes' => true,
               'error_large_closes' => true,
               'non_meminfo_large_kept' => true,
               'non_meminfo_error_kept' => true,
            ])->assert();

         SAPI::$Middlewares = new Middlewares;
         $setStatic(Encoder_::class, 'pressured', false);
         $setStatic(Connections::class, 'pressured', false);

         // # (B) Cumulative 4 KiB $largeWrite latch: sequential stuffing, 15 KiB & partial-drain, $writtenTotal+$gathered, upload(), fast-lane defer()
         // (B1) Sequential < 4 KiB writes latch >= 4 KiB; 15 KiB unread & 32 KiB partial-drain-to-15 KiB leave 0 orphans (R1-C3, R2-H5)
         [$cB1, $sB1, $ConnB1] = $pair(smallRcvBuf: true);
         $ConnB1->writing($sB1, buffer: str_repeat('s', 3_000));
         $under4k = $getProp($ConnB1, TCPPackages::class, 'largeWrite') === false;
         for ($i = 0; $i < 16; $i++) {
            fwrite($cB1, "GET /small HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
            $waitReadable($sB1);
            $ConnB1->reading($sB1);
            $ConnB1->writing($sB1, buffer: str_repeat('s', 15_000));
         }
         $latchedSeq = $getProp($ConnB1, TCPPackages::class, 'largeWrite') === true;
         $ConnB1->close();
         usleep(40_000);
         $seqZeroOrphans = $countOrphans($port) === 0;
         fclose($cB1);

         // 15 KiB single write + SHUT_WR (R2-H5) -> 0 orphans
         [$cB1b, $sB1b, $ConnB1b] = $pair(smallRcvBuf: true);
         $ConnB1b->writing($sB1b, buffer: str_repeat('k', 15_000));
         stream_socket_shutdown($cB1b, STREAM_SHUT_WR);
         $waitReadable($sB1b);
         $ConnB1b->reading($sB1b); // enters $SlowLingering because >= 4 KiB queued
         $b15kHeld = $ConnB1b->status === Connections::STATUS_ESTABLISHED && $ConnB1b->lingering > 0;
         $ConnB1b->close();
         usleep(40_000);
         $b15kZeroOrphans = $countOrphans($port) === 0;
         fclose($cB1b);

         // 32 KiB write partially drained into [4 KiB, 16 KiB) window + close() (R2-H5, R3-M3) -> 0 orphans
         $Gauge = new ReflectionMethod(Connection::class, 'gauge');
         $Assess = (new ReflectionMethod(Connection::class, 'assess'))->invoke(null);
         $Abort = new ReflectionMethod(TCPPackages::class, 'abort');

         [$cB1c, $sB1c, $ConnB1c] = $pair(smallRcvBuf: true);
         $ConnB1c->writing($sB1c, buffer: str_repeat('p', 32_768));
         stream_set_blocking($cB1c, true);
         stream_set_timeout($cB1c, 1);
         $qB1c = $Gauge->invoke(null, $ConnB1c, false);
         for ($step = 0; $step < 64 && $qB1c >= 16_384; $step++) {
            $chunk = fread($cB1c, 2_048);
            if ($chunk === '' || $chunk === false) {
               break;
            }
            usleep(2_000);
            $qB1c = $Gauge->invoke(null, $ConnB1c, false);
         }
         $bPartialInWindow = ! defined('SO_MEMINFO') || ($qB1c >= 4_096 && $qB1c < 16_384);
         $ConnB1c->close();
         usleep(40_000);
         $bPartialZeroOrphans = $bPartialInWindow && $countOrphans($port) === 0;
         fclose($cB1c);

         // (B2) Cumulative $writtenTotal + strlen($gathered) >= 4 KiB where EACH term < 4 KiB (R2-M1, R3-M3)
         [$cB2, $sB2, $ConnB2] = $pair(smallRcvBuf: true);
         $ConnB2->writing($sB2, buffer: str_repeat('w', 3_000));
         $b2UnderBefore = $getProp($ConnB2, TCPPackages::class, 'largeWrite') === false;
         $setProp($ConnB2, TCPPackages::class, 'gathered', str_repeat('g', 3_000));
         $b2AssessedTrue = $Assess($ConnB2) === true;
         $Abort->invokeArgs($ConnB2, [&$sB2]);
         usleep(40_000);
         stream_set_blocking($cB2, false);
         $b2Received = (string) @fread($cB2, 16_384);
         $gatheredZeroOrphans = $b2UnderBefore
            && $b2AssessedTrue
            && $ConnB2->status === Connections::STATUS_CLOSED
            && str_contains($b2Received, 'g') === false
            && $countOrphans($port) === 0;
         fclose($cB2);

         // (B3) Direct Packages::upload() pushing >= 4 KiB latches largeWrite via transmit() -> 0 orphans
         [$cB3, $sB3, $ConnB3] = $pair(smallRcvBuf: true);
         $tmpFile = tempnam(sys_get_temp_dir(), 'bg_hhsc32_');
         if ($tmpFile === false) {
            throw new RuntimeException('Could not create temp file');
         }
         $TempFiles[] = $tmpFile;
         file_put_contents($tmpFile, str_repeat('U', 24_576));
         $Handler = fopen($tmpFile, 'rb');
         if ($Handler === false) {
            throw new RuntimeException('Could not open temp file');
         }
         $ConnB3->upload($sB3, $Handler, 32_768, 24_576);
         fclose($Handler);
         $uploadLatched = $getProp($ConnB3, TCPPackages::class, 'largeWrite') === true;
         $ConnB3->close();
         usleep(30_000);
         $uploadZeroOrphans = $countOrphans($port) === 0;
         fclose($cB3);

         // (B4) Fast-lane short write hitting defer() === false latches $largeWrite BEFORE abort() -> 0 orphans (R1-H2)
         [$cB4, $sB4, $ConnB4] = $pair(smallRcvBuf: true);
         TCP_Server_CLI::$maxPendingBytes = 64;
         $fastAborted = $ConnB4->writing($sB4, buffer: str_repeat('F', 4 * 1024 * 1024)) === false;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         usleep(40_000);
         $fastClosed = $ConnB4->status === Connections::STATUS_CLOSED;
         $fastZeroOrphans = $countOrphans($port) === 0;
         fclose($cB4);

         yield new Assertion(description: 'B: cumulative 4 KiB latch blocks sequential/15 KiB/partial-drain/gathered/upload/fast-lane bypasses with 0 orphans')
            ->expect([
               'under_4k' => $under4k,
               'latched_seq' => $latchedSeq,
               'seq_zero_orphans' => $seqZeroOrphans,
               'b15k_held' => $b15kHeld,
               'b15k_zero_orphans' => $b15kZeroOrphans,
               'partial_zero_orphans' => $bPartialZeroOrphans,
               'gathered_zero_orphans' => $gatheredZeroOrphans,
               'upload_latched' => $uploadLatched,
               'upload_zero_orphans' => $uploadZeroOrphans,
               'fast_aborted' => $fastAborted,
               'fast_closed' => $fastClosed,
               'fast_zero_orphans' => $fastZeroOrphans,
            ])
            ->to->be([
               'under_4k' => true,
               'latched_seq' => true,
               'seq_zero_orphans' => true,
               'b15k_held' => true,
               'b15k_zero_orphans' => true,
               'partial_zero_orphans' => true,
               'gathered_zero_orphans' => true,
               'upload_latched' => true,
               'upload_zero_orphans' => true,
               'fast_aborted' => true,
               'fast_closed' => true,
               'fast_zero_orphans' => true,
            ])->assert();

         // # (C) Completed close vs SHUT_WR LAST_ACK vs post-linger TCP_CLOSING vs progress-based retire()
         $Linger = new ReflectionMethod(TCPPackages::class, 'linger');
         $Retire = new ReflectionMethod(TCPPackages::class, 'retire');
         $Discard = new ReflectionMethod(TCPPackages::class, 'discard');
         $Sever = new ReflectionMethod(Connection::class, 'sever');

         // (C1) Completed keep-alive disconnect after 300 KiB closes IMMEDIATELY (0 ms, no 2s linger; R1-C1)
         [$cC1, $sC1, $ConnC1] = $pair();
         $ConnC1->writing($sC1, buffer: str_repeat('Z', 307_200));
         stream_set_blocking($cC1, true);
         $gotC1 = 0;
         while ($gotC1 < 307_200) {
            $d = fread($cC1, 65_536);
            if ($d === '' || $d === false) {
               break;
            }
            $gotC1 += strlen($d);
         }
         fclose($cC1);
         $waitReadable($sC1);
         usleep(10_000);
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $ConnC1->reading($sC1);
         $c1ImmediateClose = $gotC1 === 307_200
            && $ConnC1->status === Connections::STATUS_CLOSED
            && $ConnC1->lingering === 0
            && $getStatic(Connections::class, 'SlowLingering') === []
            && $getStatic(TCPPackages::class, 'lingerTimeouts') === 0;

         yield new Assertion(description: 'C1: normal peer close after draining 300 KiB closes immediately in 0 ms without 2s linger or $lingerTimeouts increment')
            ->expect($c1ImmediateClose)
            ->to->be(true)->assert();

         // (C2) Unread peer SHUT_WR enters $SlowLingering, preserves $carry (1.104), drops $Carrying, unwatches EVENT_READ, and retires via RST (0 LAST_ACK)
         [$cC2, $sC2, $ConnC2] = $pair(smallRcvBuf: true);
         $Select->add($sC2, Select::EVENT_READ, $ConnC2);
         fwrite($cC2, "GET /large HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
         stream_socket_shutdown($cC2, STREAM_SHUT_WR);
         $waitReadable($sC2);
         $ConnC2->reading($sC2);
         $ConnC2->writing($sC2, buffer: str_repeat('H', 128_000));
         // Enroll in real Connections::$Carrying to verify linger() drops $Carrying while keeping $carry (1.104)
         $setProp($ConnC2, TCPPackages::class, 'carry', 'PARTIAL');
         $setProp($ConnC2, TCPPackages::class, 'carryStarted', time());
         $setProp($ConnC2, TCPPackages::class, 'carryDeadline', time() + 5);
         $carryingMap = $getStatic(Connections::class, 'Carrying');
         $carryingMap[spl_object_id($ConnC2)] = $ConnC2;
         $setStatic(Connections::class, 'Carrying', $carryingMap);
         $waitReadable($sC2);
         $ConnC2->reading($sC2);
         $c2PeerClosed = $getProp($ConnC2, TCPPackages::class, 'peerClosed') === true;
         $c2InSlow = isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnC2)]);
         $c2CarryKept = $getProp($ConnC2, TCPPackages::class, 'carry') === 'PARTIAL';
         $c2CarryingDropped = ! isSet($getStatic(Connections::class, 'Carrying')[spl_object_id($ConnC2)]);
         $c2Unwatched = ! isSet($getProp($Select, Select::class, 'reads')[(int) $sC2]);
         $setStatic(Connections::class, 'pressured', true);
         $Retire->invoke(null, $ConnC2);
         $setStatic(Connections::class, 'pressured', false);
         usleep(40_000);
         $c2ZeroOrphans = $ConnC2->status === Connections::STATUS_CLOSED
            && $countOrphans($port) === 0
            && $getStatic(Connections::class, 'SlowLingering') === [];
         fclose($cC2);

         yield new Assertion(description: 'C2: unread peer SHUT_WR enters $SlowLingering, preserves $carry while dropping $Carrying, unwatches EVENT_READ, and retires via RST (0 LAST_ACK, 0 leak)')
            ->expect([
               'peer_closed' => $c2PeerClosed,
               'in_slow_lingering' => $c2InSlow,
               'carry_kept' => $c2CarryKept,
               'carrying_dropped' => $c2CarryingDropped,
               'unwatched' => $c2Unwatched,
               'zero_orphans_and_leak' => $c2ZeroOrphans,
            ])
            ->to->be([
               'peer_closed' => true,
               'in_slow_lingering' => true,
               'carry_kept' => true,
               'carrying_dropped' => true,
               'unwatched' => true,
               'zero_orphans_and_leak' => true,
            ])->assert();

         // (C2b) Non-Disconnecting Decoder_Streaming (real SSE), Decoder_Framing (real WS Session),
         //       and Decoder_Holding on peer SHUT_WR linger without RST-truncating 32 KiB AND disconnect
         //       independent Disconnecting $decoded units synchronously on linger entry (R3-M1, R4-H1)
         // ! The loop keeps its timers in one `Timers` engine
         $Store = new ReflectionProperty(Select::class, 'Timers');
         $MonotonicTimers = new ReflectionProperty(Timers::class, 'MonotonicTimers');
         $decPayload = str_repeat('M', 32_768);

         // Real HTTP/1.1 SSE ($Decoder = Decoder_Streaming, $decoded = SSE)
         [$cDecSse, $sDecSse, $ConnDecSse] = $pair(smallRcvBuf: true);
         $ReqDecSse = new Request;
         $ReqDecSse->method = 'GET';
         $ReqDecSse->protocol = 'HTTP/1.1';
         $SseDec = (new SSE(new Response))->bind($ConnDecSse, $ReqDecSse);
         $sseHookFired = 0;
         $SseDec->open(Close: static function () use (&$sseHookFired): void {
            $sseHookFired++;
         });
         $SseDec->send($decPayload);
         stream_socket_shutdown($cDecSse, STREAM_SHUT_WR);
         $waitReadable($sDecSse);
         $ConnDecSse->reading($sDecSse);
         $sseDisconnectedAndLingered = $ConnDecSse->status === Connections::STATUS_ESTABLISHED
            && $ConnDecSse->lingering > 0
            && $SseDec->closed === true
            && $sseHookFired === 1
            && $ConnDecSse->decoded === null
            && isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnDecSse)]);
         stream_set_blocking($cDecSse, true);
         stream_set_timeout($cDecSse, 2);
         $sseDecWire = (string) stream_get_contents($cDecSse);
         fclose($cDecSse);
         $ConnDecSse->close();

         // Real WS Session ($Decoder = Decoder_Framing, $decoded = WSSession): disconnects immediately so
         // subsequent send() / supervise() never EPIPE/RST-truncate the lingering 32 KiB payload (R4-H1)
         [$cDecWs, $sDecWs, $ConnDecWs] = $pair(smallRcvBuf: true);
         $WsSession = new WSSession($ConnDecWs);
         $ConnDecWs->Decoder = new Decoder_Framing;
         $ConnDecWs->decoded = $WsSession;
         $WsSession->establish();
         $ConnDecWs->writing($sDecWs, buffer: $decPayload);
         stream_socket_shutdown($cDecWs, STREAM_SHUT_WR);
         $waitReadable($sDecWs);
         $ConnDecWs->reading($sDecWs);
         $wsSendIgnored = $WsSession->send('post-linger-broadcast') === false;
         $wsDisconnectedAndLingered = $ConnDecWs->status === Connections::STATUS_ESTABLISHED
            && $ConnDecWs->lingering > 0
            && $WsSession->disconnected === true
            && $ConnDecWs->decoded === null
            && $ConnDecWs->due === 0
            && $wsSendIgnored
            && isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnDecWs)]);
         // Also verify Connection::expire(1) skips lingering connections (R4-L1, R5-L1)
         $setProp($ConnDecWs, Connection::class, 'expiredWrites', $ConnDecWs->writes);
         $ConnDecWs->used = time() - 10;
         $expireSkippedLingering = $ConnDecWs->expire(1) === false
            && $ConnDecWs->status === Connections::STATUS_ESTABLISHED;
         stream_set_blocking($cDecWs, true);
         stream_set_timeout($cDecWs, 2);
         $wsDecWire = (string) stream_get_contents($cDecWs);
         fclose($cDecWs);
         $ConnDecWs->close();

         // Decoder_Holding (deferred HTTP/1.1)
         [$cDecHold, $sDecHold, $ConnDecHold] = $pair(smallRcvBuf: true);
         $ConnDecHold->Decoder = new Decoder_Holding;
         $ConnDecHold->writing($sDecHold, buffer: $decPayload);
         stream_socket_shutdown($cDecHold, STREAM_SHUT_WR);
         $waitReadable($sDecHold);
         $ConnDecHold->reading($sDecHold);
         $holdLingered = $ConnDecHold->status === Connections::STATUS_ESTABLISHED
            && $ConnDecHold->lingering > 0
            && isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnDecHold)]);
         stream_set_blocking($cDecHold, true);
         stream_set_timeout($cDecHold, 2);
         $holdWire = (string) stream_get_contents($cDecHold);
         fclose($cDecHold);
         $ConnDecHold->close();

         yield new Assertion(description: 'C2b: real SSE, real WS Session, and Decoder_Holding linger on peer SHUT_WR with synchronous $decoded teardown, expire() immunity, and intact 32 KiB delivery')
            ->expect([
               'sse_teardown_and_intact' => $sseDisconnectedAndLingered && str_contains($sseDecWire, $decPayload),
               'ws_teardown_and_intact' => $wsDisconnectedAndLingered && strlen($wsDecWire) === strlen($decPayload),
               'expire_skipped_lingering' => $expireSkippedLingering,
               'holding_intact' => $holdLingered && strlen($holdWire) === strlen($decPayload),
            ])
            ->to->be([
               'sse_teardown_and_intact' => true,
               'ws_teardown_and_intact' => true,
               'expire_skipped_lingering' => true,
               'holding_intact' => true,
            ])->assert();

         // (C3) Post-linger SHUT_WR in discard() blocks TCP_CLOSING (0B); drained peer closes at once with ZERO $SlowLingering leak (R1-C2, R2-H1)
         [$cC3u, $sC3u, $ConnC3u] = $pair(smallRcvBuf: true);
         $ConnC3u->writing($sC3u, buffer: str_repeat('C', 307_200));
         $Linger->invoke($ConnC3u);
         stream_socket_shutdown($cC3u, STREAM_SHUT_WR);
         $waitReadable($sC3u);
         $Discard->invoke($ConnC3u, $sC3u);
         $c3UnreadHeld = $ConnC3u->status === Connections::STATUS_ESTABLISHED
            && $getProp($ConnC3u, TCPPackages::class, 'peerClosed') === true
            && ! isSet($getProp($Select, Select::class, 'reads')[(int) $sC3u]);
         $setStatic(Connections::class, 'pressured', true);
         $Retire->invoke(null, $ConnC3u);
         $setStatic(Connections::class, 'pressured', false);
         usleep(40_000);
         $c3ZeroClosing = $ConnC3u->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cC3u);

         // Drained peer closing during linger() closes IMMEDIATELY in discard() AND empties $SlowLingering (R2-H1)
         [$cC3d, $sC3d, $ConnC3d] = $pair(smallRcvBuf: true);
         $ConnC3d->writing($sC3d, buffer: str_repeat('D', 307_200));
         $Linger->invoke($ConnC3d);
         $c3dEnrolled = isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnC3d)]);
         stream_set_blocking($cC3d, true);
         $gotC3d = strlen((string) stream_get_contents($cC3d));
         fclose($cC3d);
         $waitReadable($sC3d);
         usleep(10_000);
         $Discard->invoke($ConnC3d, $sC3d);
         $c3DrainedNoLeak = $c3dEnrolled
            && $gotC3d === 307_200
            && $ConnC3d->status === Connections::STATUS_CLOSED
            && $getStatic(Connections::class, 'SlowLingering') === [];

         yield new Assertion(description: 'C3: discard() holds unread SHUT_WR (0 TCP_CLOSING) and closes drained peers at once with 0 $SlowLingering leak')
            ->expect([
               'unread_held' => $c3UnreadHeld,
               'zero_closing_orphans' => $c3ZeroClosing,
               'drained_closed_no_leak' => $c3DrainedNoLeak,
            ])
            ->to->be([
               'unread_held' => true,
               'zero_closing_orphans' => true,
               'drained_closed_no_leak' => true,
            ])->assert();

         // (C4) discard() LINGER_BUDGET exhaustion on unread largeWrite -> RST (0 orphans, 0 $SlowLingering leak)
         [$cC4, $sC4, $ConnC4] = $pair(smallRcvBuf: true);
         $ConnC4->writing($sC4, buffer: str_repeat('B', 307_200));
         $Linger->invoke($ConnC4);
         $setProp($ConnC4, TCPPackages::class, 'lingering', 4);
         fwrite($cC4, '12345678');
         $waitReadable($sC4);
         $Discard->invoke($ConnC4, $sC4);
         usleep(40_000);
         $c4Ok = $ConnC4->status === Connections::STATUS_CLOSED
            && $countOrphans($port) === 0
            && $getStatic(Connections::class, 'SlowLingering') === [];
         fclose($cC4);

         yield new Assertion(description: 'C4: discard() LINGER_BUDGET exhaustion aborts via RST with 0 orphans and 0 $SlowLingering leak')
            ->expect($c4Ok)
            ->to->be(true)->assert();

         // (C5) Progress-aware retire() with bounded userspace renewal (R3-C1):
         //      - drained (< 4 KiB) closes gracefully without charging cap;
         //      - progressing slow-WAN (>= 16 KiB drained, unpressured, < maxWriteWallTime)
         //        renews lingerTimer in userspace (0 orphans!), delivers in full once drained,
         //        and severs on 2nd tick if a single-sip attacker stops reading;
         //      - < 16 KiB trickle, pressured worker, or >= maxWriteWallTime severs via RST (0 orphans);
         //      - isolated unpressured stalled timeout <= 4/60s stays graceful (4.21 compat).
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         $setStatic(Connections::class, 'pressured', false);

         // Drained peer hitting retire() does not increment $lingerTimeouts
         [$cC5d, $sC5d, $ConnC5d] = $pair();
         $ConnC5d->writing($sC5d, buffer: str_repeat('M', 64_000));
         $Linger->invoke($ConnC5d);
         stream_set_blocking($cC5d, true);
         $gotC5d = strlen((string) stream_get_contents($cC5d));
         usleep(10_000);
         $Retire->invoke(null, $ConnC5d);
         fclose($cC5d);
         $c5DrainedNoCharge = $gotC5d === 64_000 && $getStatic(TCPPackages::class, 'lingerTimeouts') === 0;

         // Single-sip attacker: reads 64 KiB once, then stops -> tick #1 renews in userspace (0 orphans!),
         // tick #2 sees 0 progress and severs via RST (0 orphans, 0 $SlowLingering leak; R3-C1)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 4);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5sip, $sC5sip, $ConnC5sip] = $pair(smallRcvBuf: true);
         $sipPayload = str_repeat('W', 307_200);
         $ConnC5sip->writing($sC5sip, buffer: $sipPayload);
         $Linger->invoke($ConnC5sip);
         $origTimer = $getProp($ConnC5sip, TCPPackages::class, 'lingerTimer');
         $origQueued = $getProp($ConnC5sip, TCPPackages::class, 'lingerQueued');
         stream_set_blocking($cC5sip, true);
         $sipPart = '';
         while (strlen($sipPart) < 65_536) {
            $chunk = fread($cC5sip, 65_536 - strlen($sipPart));
            if ($chunk === '' || $chunk === false) {
               break;
            }
            $sipPart .= $chunk;
         }
         usleep(20_000);
         $Retire->invoke(null, $ConnC5sip); // tick #1: renews timer in userspace, NO spare() orphan!
         usleep(20_000);
         $c5RenewedUserspace = $ConnC5sip->status === Connections::STATUS_ESTABLISHED
            && isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($ConnC5sip)])
            && $getProp($ConnC5sip, TCPPackages::class, 'lingerTimer') !== 0
            && $getProp($ConnC5sip, TCPPackages::class, 'lingerTimer') !== $origTimer
            && ! isSet($MonotonicTimers->getValue($Store->getValue($Select))[$origTimer])
            && $getProp($ConnC5sip, TCPPackages::class, 'lingerQueued') < $origQueued
            && $getStatic(TCPPackages::class, 'lingerTimeouts') === 4
            && $countOrphans($port) === 0;
         // Tick #2: attacker stopped reading -> 0 progress -> sever() (RST, 0 orphans)
         $Retire->invoke(null, $ConnC5sip);
         usleep(40_000);
         $c5SingleSipBlocked = $ConnC5sip->status === Connections::STATUS_CLOSED
            && $getStatic(Connections::class, 'SlowLingering') === []
            && $countOrphans($port) === 0;
         fclose($cC5sip);

         // Legitimate slow-WAN completes full delivery across renewal -> closes cleanly with 0 cap charge
         $setStatic(TCPPackages::class, 'lingerTimeouts', 4);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5wan, $sC5wan, $ConnC5wan] = $pair(smallRcvBuf: true);
         $wanPayload = str_repeat('N', 307_200);
         $ConnC5wan->writing($sC5wan, buffer: $wanPayload);
         $Linger->invoke($ConnC5wan);
         stream_set_blocking($cC5wan, true);
         $wanFirst = '';
         while (strlen($wanFirst) < 65_536) {
            $chunk = fread($cC5wan, 65_536 - strlen($wanFirst));
            if ($chunk === '' || $chunk === false) {
               break;
            }
            $wanFirst .= $chunk;
         }
         usleep(20_000);
         $Retire->invoke(null, $ConnC5wan); // renews in userspace
         stream_set_timeout($cC5wan, 2);
         $wanRest = (string) stream_get_contents($cC5wan); // drains rest to EOF
         usleep(20_000);
         $Retire->invoke(null, $ConnC5wan); // < 4 KiB queued -> spare() with 0 cap charge
         fclose($cC5wan);
         $c5SlowWanIntact = (strlen($wanFirst) + strlen($wanRest)) === strlen($wanPayload)
            && $ConnC5wan->status === Connections::STATUS_CLOSED
            && $getStatic(TCPPackages::class, 'lingerTimeouts') === 4
            && $countOrphans($port) === 0;

         // Sub-quantum (< 16 KiB) trickle rejected at cap -> RST (0 orphans)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 4);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5tr, $sC5tr, $ConnC5tr] = $pair(smallRcvBuf: true);
         $ConnC5tr->writing($sC5tr, buffer: str_repeat('t', 307_200));
         $Linger->invoke($ConnC5tr);
         stream_set_blocking($cC5tr, true);
         fread($cC5tr, 4_096); // < 16 KiB quantum
         usleep(20_000);
         $Retire->invoke(null, $ConnC5tr);
         usleep(40_000);
         $c5SubQuantumSevered = $ConnC5tr->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cC5tr);

         // Pressured worker + >= 16 KiB progress still severs via RST (0 orphans)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $setStatic(Connections::class, 'pressured', true);
         [$cC5pp, $sC5pp, $ConnC5pp] = $pair(smallRcvBuf: true);
         $ConnC5pp->writing($sC5pp, buffer: str_repeat('q', 307_200));
         $Linger->invoke($ConnC5pp);
         stream_set_blocking($cC5pp, true);
         $ppGot = 0;
         while ($ppGot < 65_536) {
            $chunk = fread($cC5pp, 65_536 - $ppGot);
            if ($chunk === '' || $chunk === false) {
               break;
            }
            $ppGot += strlen($chunk);
         }
         usleep(20_000);
         $Retire->invoke(null, $ConnC5pp);
         $setStatic(Connections::class, 'pressured', false);
         usleep(40_000);
         $c5PressuredProgSevered = $ConnC5pp->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cC5pp);

         // Hard maxWriteWallTime cap severs continuously trickling linger directly (0 orphans, 0 cap charge)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5wall, $sC5wall, $ConnC5wall] = $pair(smallRcvBuf: true);
         $ConnC5wall->writing($sC5wall, buffer: str_repeat('L', 307_200));
         $Linger->invoke($ConnC5wall);
         stream_set_blocking($cC5wall, true);
         $wallGot = 0;
         while ($wallGot < 65_536) {
            $chunk = fread($cC5wall, 65_536 - $wallGot);
            if ($chunk === '' || $chunk === false) {
               break;
            }
            $wallGot += strlen($chunk);
         }
         $setProp(
            $ConnC5wall,
            TCPPackages::class,
            'lingeringSinceNS',
            (int) hrtime(true) - (TCP_Server_CLI::$maxWriteWallTime + 2) * 1_000_000_000
         );
         usleep(20_000);
         $Retire->invoke(null, $ConnC5wall);
         usleep(40_000);
         $c5WallCapSevered = $ConnC5wall->status === Connections::STATUS_CLOSED
            && $getStatic(TCPPackages::class, 'lingerTimeouts') === 0
            && $countOrphans($port) === 0;
         fclose($cC5wall);

         // Isolated unpressured stalled timeout (#1 of 4) stays graceful (4.21 compatibility)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5g, $sC5g, $ConnC5g] = $pair(smallRcvBuf: true);
         $gracefulPayload = str_repeat('G', 307_200);
         $ConnC5g->writing($sC5g, buffer: $gracefulPayload);
         $Linger->invoke($ConnC5g);
         $Retire->invoke(null, $ConnC5g);
         stream_set_blocking($cC5g, true);
         stream_set_timeout($cC5g, 2);
         $c5GracefulIntact = strlen((string) stream_get_contents($cC5g)) === strlen($gracefulPayload);
         fclose($cC5g);

         // Exceeding 4 stalled timeouts/60s switches unpressured stalled peer to RST (0 orphans)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 4);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', time());
         [$cC5cap, $sC5cap, $ConnC5cap] = $pair(smallRcvBuf: true);
         $ConnC5cap->writing($sC5cap, buffer: str_repeat('R', 307_200));
         $Linger->invoke($ConnC5cap);
         $Retire->invoke(null, $ConnC5cap);
         usleep(40_000);
         $c5CapZeroOrphans = $ConnC5cap->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cC5cap);

         yield new Assertion(description: 'C5: retire() renews progressing slow-WAN in userspace (0 orphans), blocks single-sip/sub-quantum/pressured/wall-cap bypasses via RST, and keeps <= 4/60s stalled graceful')
            ->expect([
               'drained_no_charge' => $c5DrainedNoCharge,
               'renewed_userspace' => $c5RenewedUserspace,
               'single_sip_blocked' => $c5SingleSipBlocked,
               'slow_wan_intact' => $c5SlowWanIntact,
               'sub_quantum_severed' => $c5SubQuantumSevered,
               'pressured_prog_severed' => $c5PressuredProgSevered,
               'wall_cap_severed' => $c5WallCapSevered,
               'graceful_intact' => $c5GracefulIntact,
               'cap_zero_orphans' => $c5CapZeroOrphans,
            ])
            ->to->be([
               'drained_no_charge' => true,
               'renewed_userspace' => true,
               'single_sip_blocked' => true,
               'slow_wan_intact' => true,
               'sub_quantum_severed' => true,
               'pressured_prog_severed' => true,
               'wall_cap_severed' => true,
               'graceful_intact' => true,
               'cap_zero_orphans' => true,
            ])->assert();

         // (C6) At 100% ceiling: small-write linger closes immediately; unread large-write linger stays in $SlowLingering (exact count=1)
         TCP_Server_CLI::$maxConnections = 2;
         [$cC6s, $sC6s, $ConnC6s] = $pair();
         [$cC6l, $sC6l, $ConnC6l] = $pair(smallRcvBuf: true);
         $ConnC6s->writing($sC6s, buffer: "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
         $ConnC6l->writing($sC6l, buffer: str_repeat('X', 307_200));
         $Linger->invoke($ConnC6s);
         $smallClosedAtCeiling = $ConnC6s->status === Connections::STATUS_CLOSED;
         [$cC6pad, , $ConnC6pad] = $pair();
         $Linger->invoke($ConnC6l);
         $slowMap = $getStatic(Connections::class, 'SlowLingering');
         $largeKeptAtCeiling = $ConnC6l->status === Connections::STATUS_ESTABLISHED
            && $ConnC6l->lingering > 0
            && count($slowMap) === 1
            && isSet($slowMap[spl_object_id($ConnC6l)]);
         $Sever->invoke($ConnC6l);
         $ConnC6pad->close();
         fclose($cC6s);
         fclose($cC6l);
         fclose($cC6pad);
         TCP_Server_CLI::$maxConnections = 0;

         yield new Assertion(description: 'C6: linger() fast-closes small writes at ceiling while retaining unread large writes in $SlowLingering')
            ->expect($smallClosedAtCeiling && $largeKeptAtCeiling && $getStatic(Connections::class, 'SlowLingering') === [])
            ->to->be(true)->assert();

         // # (D) Split $Lingering/$SlowLingering (<= 50% 250ms, 50-85% 50ms WAN-RTT floor, > 85% / $saturated immediate), centralized close(), SSE::close(), HTTP_Server_CLI::shed()
         $SelectVictim = new ReflectionMethod(Connections::class, 'select');
         $Reclaim = new ReflectionMethod(Connections::class, 'reclaim');
         $Retain = new ReflectionMethod(TCPPackages::class, 'retain');

         // (D1) Small linger beats 130 (> RECLAIM_SCAN=128) fresh slow lingers + $reclaimExhaustedAt;
         //      stale head entries do not trip occupancy thresholds; 3-tier grace curve (250ms / 50ms / 0ms)
         $Enroll = new ReflectionMethod(Connections::class, 'enroll');
         [$cD1l1, $sD1l1, $ConnD1l1] = $pair(smallRcvBuf: true);
         [$cD1l2, $sD1l2, $ConnD1l2] = $pair(smallRcvBuf: true);
         $ConnD1l1->writing($sD1l1, buffer: str_repeat('L', 307_200));
         $Linger->invoke($ConnD1l1);

         // Create 130 fresh slow lingers + 150 pad connections (280+ total -> 131 <= 50% of live conns)
         $d1Unix = [];
         $d1StubConns = [];
         $nowNS = (int) hrtime(true);
         for ($i = 0; $i < 280; $i++) {
            $up = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($up === false) {
               throw new RuntimeException('Could not open unix socket pair');
            }
            $d1Unix[] = $up;
            $Stub = new Connection($up[0], '127.0.0.1', 55000 + $i);
            $Stub->status = Connections::STATUS_ESTABLISHED;
            Connections::$Connections[$Stub->id] = $Stub;
            $d1StubConns[] = $Stub;
            if ($i < 130) {
               $setProp($Stub, TCPPackages::class, 'largeWrite', true);
               $setProp($Stub, TCPPackages::class, 'lingering', 65_536);
               $setProp($Stub, TCPPackages::class, 'lingeringSinceNS', $nowNS);
               $Enroll->invoke(null, $Stub, true, true);
            }
         }
         $setStatic(Connections::class, 'reclaimExhaustedAt', time());

         // Small linger in $Lingering beats 131 (> RECLAIM_SCAN=128) fresh slow lingers AND bypasses $reclaimExhaustedAt
         [$cD1s, $sD1s, $ConnD1s] = $pair();
         $smallPayload = str_repeat('S', 2_048);
         $ConnD1s->writing($sD1s, buffer: $smallPayload);
         $Linger->invoke($ConnD1s);
         $pickedSmallOverSlow = $SelectVictim->invoke(null) === $ConnD1s;
         $Reclaim->invoke(null);
         stream_set_blocking($cD1s, true);
         stream_set_timeout($cD1s, 2);
         $smallGraceful = strlen((string) stream_get_contents($cD1s)) === strlen($smallPayload);
         fclose($cD1s);

         // Fresh slow lingers (< 250 ms, <= 50% of live slots) are spared (refresh timestamp against CI load; R4-L2)
         $setProp($ConnD1l1, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true));
         $setStatic(Connections::class, 'reclaimExhaustedAt', time());
         $sparedFreshSlow = $SelectVictim->invoke(null) === null;

         // Clean up the 130 extra slow stubs & leave 3 live pads (130..132) so 1 real slow linger <= 50% of 5 live conns;
         // prepend 4 stale (CLOSED) entries to $SlowLingering so raw count > 50% BEFORE pruning, <= 50% AFTER (R3-L2)
         foreach ($d1StubConns as $idx => $Stub) {
            if ($idx < 130 || $idx >= 133) {
               $Stub->close();
            }
         }
         $staleHead = [];
         for ($j = 0; $j < 4; $j++) {
            $ClosedStub = $d1StubConns[$j];
            $staleHead[spl_object_id($ClosedStub)] = $ClosedStub;
         }
         $setStatic(
            Connections::class,
            'SlowLingering',
            $staleHead + $getStatic(Connections::class, 'SlowLingering')
         );
         $setProp($ConnD1l1, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true));
         $setStatic(Connections::class, 'reclaimExhaustedAt', time());
         $staleOverflowSpared = $SelectVictim->invoke(null) === null;

         // Aging past 250 ms wakes Tier 1b inside the same wall second
         $setProp($ConnD1l1, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true) - 300_000_000);
         $pickedAged250 = $SelectVictim->invoke(null) === $ConnD1l1;
         $Reclaim->invoke(null);
         usleep(40_000);
         $aged250ZeroOrphans = $ConnD1l1->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD1l1);

         // 50–85% $SlowLingering WAN-RTT grace floor (50 ms) vs > 85% immediate 0 ms eviction (R1-M3):
         // Keep 1 live pad (130) + $ConnD1l2 + 1 extra slow linger = 2 slow / 3 live (66.7%):
         // spared at < 50 ms, reclaimed at >= 50 ms; then drop pad -> 1 / 1 (100% > 85%) -> immediate at 0 ms.
         for ($idx = 131; $idx < 133; $idx++) {
            $d1StubConns[$idx]->close();
         }
         [$cD1l3, $sD1l3, $ConnD1l3] = $pair(smallRcvBuf: true);
         $ConnD1l2->writing($sD1l2, buffer: str_repeat('O', 307_200));
         $Linger->invoke($ConnD1l2);
         $ConnD1l3->writing($sD1l3, buffer: str_repeat('P', 307_200));
         $Linger->invoke($ConnD1l3); // 2 slow / 3 live = 66.7% (in 50–85% band)
         $setProp($ConnD1l2, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true));
         $setStatic(Connections::class, 'reclaimExhaustedAt', time());
         $wanBandSparedFresh = $SelectVictim->invoke(null) === null;
         $setProp($ConnD1l2, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true) - 60_000_000);
         $wanBandPicked60ms = $SelectVictim->invoke(null) === $ConnD1l2;
         $Reclaim->invoke(null);
         usleep(30_000);
         $wanBandZeroOrphans = $ConnD1l2->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD1l2);

         // Drop final pad (130) -> $ConnD1l3 is 1 of 1 live conns (100% > 85%) -> reclaimed immediately at age 0 ms
         $d1StubConns[130]->close();
         foreach ($d1Unix as $up) {
            if (is_resource($up[0])) {
               @fclose($up[0]);
            }
            if (is_resource($up[1])) {
               @fclose($up[1]);
            }
         }
         $setProp($ConnD1l3, TCPPackages::class, 'lingeringSinceNS', (int) hrtime(true));
         $setStatic(Connections::class, 'reclaimExhaustedAt', time());
         $pickedOverflow = $SelectVictim->invoke(null) === $ConnD1l3;
         $Reclaim->invoke(null);
         usleep(40_000);
         $overflowZeroOrphans = $ConnD1l3->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD1l3);

         yield new Assertion(description: 'D1: split $Lingering/$SlowLingering picks small over 131 slow lingers, prunes stale before occupancy check, spares < 250ms (<=50%), enforces 50ms WAN-RTT floor (50–85%), and reclaims > 85% immediately (0 orphans)')
            ->expect([
               'picked_small_over_slow' => $pickedSmallOverSlow,
               'small_graceful' => $smallGraceful,
               'spared_fresh_slow' => $sparedFreshSlow,
               'stale_overflow_spared' => $staleOverflowSpared,
               'picked_aged_250ms' => $pickedAged250,
               'aged_zero_orphans' => $aged250ZeroOrphans,
               'wan_band_spared_fresh' => $wanBandSparedFresh,
               'wan_band_picked_60ms' => $wanBandPicked60ms,
               'wan_band_zero_orphans' => $wanBandZeroOrphans,
               'picked_overflow' => $pickedOverflow,
               'overflow_zero_orphans' => $overflowZeroOrphans,
            ])
            ->to->be([
               'picked_small_over_slow' => true,
               'small_graceful' => true,
               'spared_fresh_slow' => true,
               'stale_overflow_spared' => true,
               'picked_aged_250ms' => true,
               'aged_zero_orphans' => true,
               'wan_band_spared_fresh' => true,
               'wan_band_picked_60ms' => true,
               'wan_band_zero_orphans' => true,
               'picked_overflow' => true,
               'overflow_zero_orphans' => true,
            ])->assert();

         // (D2) Centralized Connection::close(): drained keep-alive graceful; unread reclaim/inspect/direct/retain RST (0 orphans)
         [$cD2d, $sD2d, $ConnD2d] = $pair();
         $ConnD2d->writing($sD2d, buffer: str_repeat('V', 307_200));
         stream_set_blocking($cD2d, true);
         $gotD2d = 0;
         while ($gotD2d < 307_200) {
            $d = fread($cD2d, 65_536);
            if ($d === '' || $d === false) {
               break;
            }
            $gotD2d += strlen($d);
         }
         usleep(10_000);
         $setProp($ConnD2d, Connection::class, 'expiredWrites', $ConnD2d->writes);
         $ConnD2d->used = time() - 20;
         $ConnD2d->expire(10);
         $eofAfterDrain = fread($cD2d, 16) === '' && feof($cD2d);
         fclose($cD2d);

         [$cD2r, $sD2r, $ConnD2r] = $pair(smallRcvBuf: true);
         $ConnD2r->writing($sD2r, buffer: str_repeat('W', 307_200));
         $setProp($ConnD2r, Connection::class, 'expiredWrites', $ConnD2r->writes);
         $ConnD2r->started = time() - 10;
         $setProp($ConnD2r, TCPPackages::class, 'startedNS', (int) hrtime(true) - 10_000_000_000);
         $ConnD2r->used = time() - 10;
         $setStatic(Connections::class, 'reclaimExhaustedAt', 0);
         $reclaimedUnread = $Reclaim->invoke(null) === true && $ConnD2r->status === Connections::STATUS_CLOSED;
         usleep(40_000);
         $reclaimZeroOrphans = $countOrphans($port) === 0;
         fclose($cD2r);

         [$cD2i, $sD2i, $ConnD2i] = $pair(smallRcvBuf: true);
         $ConnD2i->writing($sD2i, buffer: str_repeat('I', 307_200));
         $setProp($ConnD2i, TCPPackages::class, 'carry', 'G');
         $setProp($ConnD2i, TCPPackages::class, 'carryStarted', time() - 10);
         $setProp($ConnD2i, TCPPackages::class, 'carryDeadline', time() - 1);
         $ConnD2i->inspect(time());
         usleep(40_000);
         $inspectZeroOrphans = $ConnD2i->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD2i);

         [$cD2c, $sD2c, $ConnD2c] = $pair(smallRcvBuf: true);
         $ConnD2c->writing($sD2c, buffer: str_repeat('X', 307_200));
         $ConnD2c->close();
         usleep(40_000);
         $directCloseZeroOrphans = $ConnD2c->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD2c);

         [$cD2p, $sD2p, $ConnD2p] = $pair(smallRcvBuf: true);
         $ConnD2p->writing($sD2p, buffer: str_repeat('P', 307_200));
         TCP_Server_CLI::$maxPendingBytes = 64;
         $bigCarry = str_repeat('X', 256);
         $Retain->invoke($ConnD2p, $bigCarry, 0, strlen($bigCarry));
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         usleep(40_000);
         $retainZeroOrphans = $ConnD2p->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD2p);

         yield new Assertion(description: 'D2: centralized close() keeps drained keep-alives graceful and RSTs unread reclaim/inspect/direct/retain sockets (0 orphans)')
            ->expect([
               'drained_graceful_eof' => $gotD2d === 307_200 && $eofAfterDrain,
               'reclaim_zero_orphans' => $reclaimedUnread && $reclaimZeroOrphans,
               'inspect_zero_orphans' => $inspectZeroOrphans,
               'direct_close_zero_orphans' => $directCloseZeroOrphans,
               'retain_zero_orphans' => $retainZeroOrphans,
            ])
            ->to->be([
               'drained_graceful_eof' => true,
               'reclaim_zero_orphans' => true,
               'inspect_zero_orphans' => true,
               'direct_close_zero_orphans' => true,
               'retain_zero_orphans' => true,
            ])->assert();

         // (D3) Connection::settle() via SSE::close(), SSE::watch(), and HTTP_Server_CLI::shed() (R2-H4, R3-H1, R3-M1)
         // Small (< 4 KiB) SSE::close() closes SYNCHRONOUSLY with 0 timers on $Select (1.19/1.83/1.103 BC)
         [$cD3sseS, , $ConnD3sseS] = $pair();
         $ReqSSES = new Request;
         $ReqSSES->method = 'GET';
         $ReqSSES->protocol = 'HTTP/1.1';
         $SSES = (new SSE(new Response))->bind($ConnD3sseS, $ReqSSES);
         $SSES->open();
         $SSES->send('tiny');
         $timersBeforeS = count($MonotonicTimers->getValue($Store->getValue($Select)));
         $SSES->close();
         $sseSmallSync = $ConnD3sseS->status === Connections::STATUS_CLOSED
            && $ConnD3sseS->lingering === 0
            && count($MonotonicTimers->getValue($Store->getValue($Select))) === $timersBeforeS;
         fclose($cD3sseS);

         // In-flight 32 KiB SSE::close() lingers -> delivers intact for fast client, and leaves 0 orphans on pressured slow-read
         [$cD3sse, , $ConnD3sse] = $pair(smallRcvBuf: true);
         $ReqSSE = new Request;
         $ReqSSE->method = 'GET';
         $ReqSSE->protocol = 'HTTP/1.1';
         $SSE = (new SSE(new Response))->bind($ConnD3sse, $ReqSSE);
         $SSE->open();
         $sseData = str_repeat('S', 32_768);
         $SSE->send($sseData);
         $SSE->close(); // settle() sees >= 4 KiB unacked -> finish() -> STREAM_SHUT_WR without RST
         stream_set_blocking($cD3sse, true);
         stream_set_timeout($cD3sse, 2);
         $sseWire = (string) stream_get_contents($cD3sse);
         fclose($cD3sse);
         $ConnD3sse->close();
         $sseIntact = str_contains($sseWire, $sseData) && str_ends_with($sseWire, "0\r\n\r\n");

         [$cD3sseSlow, , $ConnD3sseSlow] = $pair(smallRcvBuf: true);
         $SSESlow = (new SSE(new Response))->bind($ConnD3sseSlow, $ReqSSE);
         $SSESlow->open();
         $SSESlow->send(str_repeat('Z', 307_200));
         $SSESlow->close();
         $setStatic(Connections::class, 'pressured', true);
         $Retire->invoke(null, $ConnD3sseSlow);
         $setStatic(Connections::class, 'pressured', false);
         usleep(40_000);
         $sseSlowZeroOrphans = $ConnD3sseSlow->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD3sseSlow);

         // In-flight 32 KiB SSE::watch() on peer SHUT_WR settles cleanly without RST truncation (R3-M1)
         $WatchSSE = new ReflectionMethod(SSE::class, 'watch');
         [$cD3watch, , $ConnD3watch] = $pair(smallRcvBuf: true);
         $SSEWatch = (new SSE(new Response))->bind($ConnD3watch, $ReqSSE);
         $SSEWatch->open();
         $SSEWatch->send($sseData);
         stream_socket_shutdown($cD3watch, STREAM_SHUT_WR);
         $waitReadable($ConnD3watch->Socket);
         @fread($ConnD3watch->Socket, 1); // prime EOF flag so @feof($Socket) is true
         $WatchSSE->invoke($SSEWatch, false);
         $watchLingered = $ConnD3watch->status === Connections::STATUS_ESTABLISHED && $ConnD3watch->lingering > 0;
         stream_set_blocking($cD3watch, true);
         stream_set_timeout($cD3watch, 2);
         $watchWire = (string) stream_get_contents($cD3watch);
         fclose($cD3watch);
         $ConnD3watch->close();
         $sseWatchIntact = $watchLingered && str_contains($watchWire, $sseData);

         // HTTP_Server_CLI::shed(): drained >= 4 KiB keep-alive closes in 0 ms; in-flight 32 KiB lingers intact & slow-read leaves 0 orphans
         $ShedMethod = new ReflectionMethod(HTTP_Server_CLI::class, 'shed');
         [$cD3shedD, $sD3shedD, $ConnD3shedD] = $pair();
         $ConnD3shedD->writing($sD3shedD, buffer: str_repeat('D', 32_768));
         stream_set_blocking($cD3shedD, true);
         $gotD3D = 0;
         while ($gotD3D < 32_768) {
            $d = fread($cD3shedD, 16_384);
            if ($d === '' || $d === false) {
               break;
            }
            $gotD3D += strlen($d);
         }
         usleep(10_000);
         $ShedMethod->invoke($Server);
         $shedDrainedSync = $gotD3D === 32_768
            && $ConnD3shedD->status === Connections::STATUS_CLOSED
            && $ConnD3shedD->lingering === 0;
         fclose($cD3shedD);

         [$cD3shed, $sD3shed, $ConnD3shed] = $pair(smallRcvBuf: true);
         $shedPayload = str_repeat('Y', 32_768);
         $ConnD3shed->writing($sD3shed, buffer: $shedPayload);
         $ShedMethod->invoke($Server); // in-flight 32 KiB -> finish() -> STREAM_SHUT_WR, no RST truncation
         stream_set_blocking($cD3shed, true);
         stream_set_timeout($cD3shed, 2);
         $shedWire = (string) stream_get_contents($cD3shed);
         fclose($cD3shed);
         $ConnD3shed->close();
         $shedIntact = strlen($shedWire) === strlen($shedPayload);

         [$cD3shedSlow, $sD3shedSlow, $ConnD3shedSlow] = $pair(smallRcvBuf: true);
         $ConnD3shedSlow->writing($sD3shedSlow, buffer: str_repeat('U', 307_200));
         $ShedMethod->invoke($Server);
         $setStatic(Connections::class, 'pressured', true);
         $Retire->invoke(null, $ConnD3shedSlow);
         $setStatic(Connections::class, 'pressured', false);
         usleep(40_000);
         $shedSlowZeroOrphans = $ConnD3shedSlow->status === Connections::STATUS_CLOSED && $countOrphans($port) === 0;
         fclose($cD3shedSlow);

         yield new Assertion(description: 'D3: SSE::close()/watch() and HTTP_Server_CLI::shed() close drained/small synchronously, preserve in-flight 32 KiB, and leave 0 slow-read orphans')
            ->expect([
               'sse_small_sync' => $sseSmallSync,
               'sse_intact' => $sseIntact,
               'sse_slow_zero_orphans' => $sseSlowZeroOrphans,
               'sse_watch_intact' => $sseWatchIntact,
               'shed_drained_sync' => $shedDrainedSync,
               'shed_intact' => $shedIntact,
               'shed_slow_zero_orphans' => $shedSlowZeroOrphans,
            ])
            ->to->be([
               'sse_small_sync' => true,
               'sse_intact' => true,
               'sse_slow_zero_orphans' => true,
               'sse_watch_intact' => true,
               'shed_drained_sync' => true,
               'shed_intact' => true,
               'shed_slow_zero_orphans' => true,
            ])->assert();

         // # (E) Active TLSv1.2/1.3: small-SO_RCVBUF unread linger()->retire(), drained immediate close, and H2 TLS zero plaintext leak (R2-H2)
         $certPath = BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem';
         $keyPath = BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem';
         $tlsUnreadOk = false;
         $tlsDrainedOk = false;
         $tlsH2NoCleartext = false;
         $tlsDetachedTruncated = false;
         $tlsShedDrainedSync = false;
         $tlsShedInFlightOk = false;
         $SrvCtx = stream_context_create([
            'ssl' => [
               'local_cert' => $certPath,
               'local_pk' => $keyPath,
               'allow_self_signed' => true,
               'verify_peer' => false,
            ]
         ]);
         $TlsSrv = stream_socket_server(
            'tcp://127.0.0.1:0',
            $e1,
            $e2,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $SrvCtx
         );
         if ($TlsSrv !== false) {
            $Sockets[] = $TlsSrv;
            $tlsAddr = stream_socket_get_name($TlsSrv, false);
            $tlsPort = (int) parse_url("tcp://{$tlsAddr}", PHP_URL_PORT);
            $CliCtx = stream_context_create([
               'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]
            ]);

            $tlsHandshake = static function (bool $smallRcv = false) use ($TlsSrv, $tlsAddr, $tlsPort, $CliCtx, $connectSmall, &$Sockets, &$Live): array {
               if ($smallRcv) {
                  $Client = $connectSmall($tlsPort, $tlsAddr);
                  stream_context_set_options($Client, ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
               }
               else {
                  $Client = stream_socket_client("tcp://{$tlsAddr}", $e3, $e4, 2, STREAM_CLIENT_CONNECT, $CliCtx);
               }
               $Acc = stream_socket_accept($TlsSrv, 2);
               if ($Client === false || $Acc === false) {
                  throw new RuntimeException('TLS pair connect failed');
               }
               $Sockets[] = $Client;
               $Sockets[] = $Acc;
               stream_set_blocking($Client, false);
               stream_set_blocking($Acc, false);
               $r1 = 0;
               $r2 = 0;
               for ($i = 0; $i < 200; $i++) {
                  if ($r1 !== true) {
                     $r1 = @stream_socket_enable_crypto(
                        $Acc,
                        true,
                        STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
                     );
                  }
                  if ($r2 !== true) {
                     $r2 = @stream_socket_enable_crypto(
                        $Client,
                        true,
                        STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                     );
                  }
                  if ($r1 === true && $r2 === true) {
                     break;
                  }
                  usleep(5_000);
               }
               $Conn = new Connection($Acc, '127.0.0.1', 59000 + count($Live));
               $Conn->status = Connections::STATUS_ESTABLISHED;
               $Conn->encrypted = true;
               Connections::$Connections[$Conn->id] = $Conn;
               $Live[] = $Conn;

               return [$Client, $Acc, $Conn, $r1 === true && $r2 === true];
            };

            // E1: Unread TLS 300 KiB on small SO_RCVBUF -> enrolled in $SlowLingering -> retire() under pressure -> 0 orphans
            [$TlsCli1, $TlsAcc1, $TlsConn1, $hs1] = $tlsHandshake(smallRcv: true);
            $TlsConn1->writing($TlsAcc1, buffer: str_repeat('T', 307_200));
            $Linger->invoke($TlsConn1);
            $e1InSlow = isSet($getStatic(Connections::class, 'SlowLingering')[spl_object_id($TlsConn1)]);
            $setStatic(Connections::class, 'pressured', true);
            $Retire->invoke(null, $TlsConn1);
            $setStatic(Connections::class, 'pressured', false);
            usleep(40_000);
            $tlsUnreadOk = $hs1
               && $e1InSlow
               && $TlsConn1->status === Connections::STATUS_CLOSED
               && $countOrphans($tlsPort) === 0
               && $getStatic(Connections::class, 'SlowLingering') === [];
            fclose($TlsCli1);

            // E2: Drained TLS 300 KiB -> peer closes -> reading() closes IMMEDIATELY (not lingering)
            [$TlsCli2, $TlsAcc2, $TlsConn2, $hs2] = $tlsHandshake();
            $TlsConn2->writing($TlsAcc2, buffer: str_repeat('T', 307_200));
            stream_set_blocking($TlsCli2, true);
            $gotTls = 0;
            while ($gotTls < 307_200) {
               $d = fread($TlsCli2, 65_536);
               if ($d === '' || $d === false) {
                  break;
               }
               $gotTls += strlen($d);
            }
            fclose($TlsCli2);
            $waitReadable($TlsAcc2);
            usleep(10_000);
            $TlsConn2->reading($TlsAcc2);
            $tlsDrainedOk = $hs2
               && $gotTls === 307_200
               && $TlsConn2->status === Connections::STATUS_CLOSED
               && $TlsConn2->lingering === 0;

            // E3: HTTP/2 over TLS disconnect after >= 4 KiB never leaks cleartext $outbox / GOAWAY (R2-H2)
            [$TlsCli3, $TlsAcc3, $TlsConn3, $hs3] = $tlsHandshake();
            $H2 = new Decoder_HTTP2;
            $setProp($H2, Decoder_HTTP2::class, 'Package', $TlsConn3);
            $setProp($H2, Decoder_HTTP2::class, 'last', 1337);
            $setProp($H2, Decoder_HTTP2::class, 'outbox', 'SECRET-H2-OUTBOX');
            $TlsConn3->Decoder = $H2;
            $TlsConn3->writing($TlsAcc3, buffer: str_repeat('H', 20_000));
            stream_set_blocking($TlsCli3, true);
            $gotH2 = 0;
            while ($gotH2 < 20_000) {
               $d = fread($TlsCli3, 16_384);
               if ($d === '' || $d === false) {
                  break;
               }
               $gotH2 += strlen($d);
            }
            // Peer detaches TLS (close_notify) and reads raw TCP bytes to verify no plaintext leaked
            @stream_socket_enable_crypto($TlsCli3, false);
            stream_socket_shutdown($TlsCli3, STREAM_SHUT_WR);
            $waitReadable($TlsAcc3);
            usleep(10_000);
            $TlsConn3->reading($TlsAcc3); // must keep TLS encrypted while Decoder_HTTP2::disconnect() runs
            stream_set_blocking($TlsCli3, false);
            usleep(20_000);
            $rawAfterClose = (string) fread($TlsCli3, 4096);
            fclose($TlsCli3);
            $tlsH2NoCleartext = $hs3
               && $gotH2 === 20_000
               && $TlsConn3->status === Connections::STATUS_CLOSED
               && $rawAfterClose !== ''
               && str_contains($rawAfterClose, 'SECRET-H2-OUTBOX') === false;

            // E3b: Direct coverage of Connection.php:693-702 ($this->detached -> $Package->truncated = true blocks plaintext H2 disconnect; R3-M3)
            [$TlsCli3b, $TlsAcc3b, $TlsConn3b, $hs3b] = $tlsHandshake();
            $H2b = new Decoder_HTTP2;
            $setProp($H2b, Decoder_HTTP2::class, 'Package', $TlsConn3b);
            $setProp($H2b, Decoder_HTTP2::class, 'last', 42);
            $setProp($H2b, Decoder_HTTP2::class, 'outbox', 'DETACHED-SECRET');
            $TlsConn3b->Decoder = $H2b;
            $TlsConn3b->writing($TlsAcc3b, buffer: str_repeat('J', 8_192));
            stream_set_blocking($TlsCli3b, true);
            $gotH2b = 0;
            while ($gotH2b < 8_192) {
               $d = fread($TlsCli3b, 8_192);
               if ($d === '' || $d === false) {
                  break;
               }
               $gotH2b += strlen($d);
            }
            @stream_socket_enable_crypto($TlsCli3b, false);
            $Linger->invoke($TlsConn3b); // detaches TLS ($this->detached = true)
            // Drain TLS close_notify record sent by detach() before close()
            stream_set_blocking($TlsCli3b, false);
            usleep(20_000);
            fread($TlsCli3b, 4096);
            $TlsConn3b->close(); // must latch $truncated = true so Decoder_HTTP2::disconnect() writes 0 plaintext bytes
            usleep(20_000);
            $rawAfterDetached = (string) fread($TlsCli3b, 4096);
            fclose($TlsCli3b);
            $tlsDetachedTruncated = $hs3b
               && $gotH2b === 8_192
               && $TlsConn3b->truncated === true
               && $rawAfterDetached === ''
               && str_contains($rawAfterDetached, 'DETACHED-SECRET') === false;

            // E3c: HTTP_Server_CLI::shed() on TLS: drained >= 4 KiB closes in 0 ms (R3-L1); in-flight 32 KiB lingers & delivers intact
            [$TlsCli4, $TlsAcc4, $TlsConn4, $hs4] = $tlsHandshake();
            $TlsConn4->writing($TlsAcc4, buffer: str_repeat('K', 32_768));
            stream_set_blocking($TlsCli4, true);
            $gotT4 = 0;
            while ($gotT4 < 32_768) {
               $d = fread($TlsCli4, 16_384);
               if ($d === '' || $d === false) {
                  break;
               }
               $gotT4 += strlen($d);
            }
            usleep(10_000);
            $ShedMethod->invoke($Server);
            $tlsShedDrainedSync = $hs4
               && $gotT4 === 32_768
               && $TlsConn4->status === Connections::STATUS_CLOSED
               && $TlsConn4->lingering === 0;
            fclose($TlsCli4);

            [$TlsCli5, $TlsAcc5, $TlsConn5, $hs5] = $tlsHandshake(smallRcv: true);
            $tlsShedPayload = str_repeat('Q', 32_768);
            $TlsConn5->writing($TlsAcc5, buffer: $tlsShedPayload);
            $ShedMethod->invoke($Server);
            $t5Lingered = $TlsConn5->status === Connections::STATUS_ESTABLISHED && $TlsConn5->lingering > 0;
            stream_set_blocking($TlsCli5, true);
            stream_set_timeout($TlsCli5, 2);
            $t5Got = (string) stream_get_contents($TlsCli5);
            fclose($TlsCli5);
            $TlsConn5->close();
            $tlsShedInFlightOk = $hs5 && $t5Lingered && strlen($t5Got) === strlen($tlsShedPayload);
         }

         // (E4) Connection::wipe() via new Connections($Server) clears worker linger timeout counters (run after E)
         $setStatic(TCPPackages::class, 'lingerTimeouts', 9);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', 123456);
         new Connections($Server);
         $wipeOk = $getStatic(TCPPackages::class, 'lingerTimeouts') === 0
            && $getStatic(TCPPackages::class, 'lingerTimeoutsWindow') === 0;

         yield new Assertion(description: 'E: TLS unread 0 orphans, drained immediate close, H2 TLS & detached-truncate safety, TLS shed 0 ms/in-flight, and Connection::wipe()')
            ->expect([
               'tls_unread_zero_orphans' => $tlsUnreadOk,
               'tls_drained_immediate' => $tlsDrainedOk,
               'tls_h2_no_cleartext' => $tlsH2NoCleartext,
               'tls_detached_truncated' => $tlsDetachedTruncated,
               'tls_shed_drained_sync' => $tlsShedDrainedSync,
               'tls_shed_in_flight_ok' => $tlsShedInFlightOk,
               'wipe_ok' => $wipeOk,
            ])
            ->to->be([
               'tls_unread_zero_orphans' => true,
               'tls_drained_immediate' => true,
               'tls_h2_no_cleartext' => true,
               'tls_detached_truncated' => true,
               'tls_shed_drained_sync' => true,
               'tls_shed_in_flight_ok' => true,
               'wipe_ok' => true,
            ])->assert();

         // # (F) Strict SemVer PATCH BC: every new symbol across all 10 touched classes is private
         $checks = [
            [Connection::class, 'constant', 'ORPHAN_THRESHOLD'],
            [Connection::class, 'method', 'sever'],
            [Connection::class, 'method', 'spare'],
            [Connection::class, 'method', 'detach'],
            [Connection::class, 'method', 'gauge'],
            [Connection::class, 'method', 'settle'],
            [Connection::class, 'method', 'classify'],
            [Connection::class, 'method', 'assess'],
            [Connection::class, 'method', 'wipe'],
            [Connection::class, 'property', 'resetOnClose'],
            [Connection::class, 'property', 'gracefulOnClose'],
            [Connection::class, 'property', 'detached'],
            [Connection::class, 'property', 'LingerProbe'],
            [Connection::class, 'property', 'Abortable'],
            [Connection::class, 'property', 'Wipe'],
            [Connection::class, 'property', 'Truncate'],
            [Connections::class, 'property', 'SlowLingering'],
            [Connections::class, 'property', 'LingerProbe'],
            [Connections::class, 'property', 'Wipe'],
            [Connections::class, 'constant', 'SLOW_LINGER_GRACE_NS'],
            [Connections::class, 'constant', 'SLOW_LINGER_OVERFLOW_GRACE_NS'],
            [TCPPackages::class, 'method', 'retire'],
            [TCPPackages::class, 'method', 'sever'],
            [TCPPackages::class, 'method', 'spare'],
            [TCPPackages::class, 'method', 'detach'],
            [TCPPackages::class, 'method', 'gauge'],
            [TCPPackages::class, 'method', 'throttle'],
            [TCPPackages::class, 'property', 'largeWrite'],
            [TCPPackages::class, 'property', 'writtenTotal'],
            [TCPPackages::class, 'property', 'lingeringSinceNS'],
            [TCPPackages::class, 'property', 'lingerQueued'],
            [TCPPackages::class, 'property', 'lingerTimeouts'],
            [TCPPackages::class, 'property', 'lingerTimeoutsWindow'],
            [TCPPackages::class, 'property', 'Sever'],
            [TCPPackages::class, 'property', 'Spare'],
            [TCPPackages::class, 'property', 'Detach'],
            [TCPPackages::class, 'property', 'Gauge'],
            [TCPPackages::class, 'property', 'Throttle'],
            [TCPPackages::class, 'constant', 'LARGE_WRITE_THRESHOLD'],
            [TCPPackages::class, 'constant', 'LINGER_TIMEOUT_WINDOW'],
            [TCPPackages::class, 'constant', 'MAX_GRACEFUL_LINGER_TIMEOUTS'],
            [TCPPackages::class, 'property', 'pipelining'],
            [TCPPackages::class, 'method', 'ingest'],
            [TCPPackages::class, 'method', 'settle'],
            [TCPPackages::class, 'method', 'relay'],
            [Encoder_::class, 'property', 'meminfo'],
            [Encoder_::class, 'constant', 'ADAPTIVE_CLOSE_MAX_BYTES'],
            [Response::class, 'property', 'meminfo'],
            [Response::class, 'constant', 'ADAPTIVE_CLOSE_MAX_BYTES'],
            [Decoder_HTTP2::class, 'property', 'incompleteCount'],
            [Decoder_HTTP2::class, 'property', 'pipelining'],
            [Decoder_HTTP2::class, 'property', 'checkedAuthority'],
            [Decoder_HTTP2::class, 'method', 'stage'],
            [Decoder_HTTP2::class, 'method', 'unwind'],
            [Encoder_HTTP2::class, 'property', 'Finish'],
            [Decoder_Framing::class, 'property', 'readNow'],
            [TCP_Server_CLI::class, 'property', 'Settle'],
            [SSE::class, 'property', 'Settle'],
            [SSE::class, 'method', 'settle'],
         ];
         $allPrivate = true;
         foreach ($checks as [$cls, $kind, $name]) {
            $Ref = match ($kind) {
               'method' => new ReflectionMethod($cls, $name),
               'property' => new ReflectionProperty($cls, $name),
               'constant' => new ReflectionClassConstant($cls, $name),
            };
            if ($Ref->isPrivate() === false) {
               $allPrivate = false;
               break;
            }
         }

         yield new Assertion(description: 'F: strict SemVer PATCH BC — every new H-HSC-32/33 and v1.4.18 symbol is private across all 10 touched classes')
            ->expect($allPrivate)
            ->to->be(true)->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {}
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         if (is_resource($Listener)) {
            @fclose($Listener);
         }
         foreach ($TempFiles as $file) {
            @unlink($file);
         }
         Timer::del();
         Cache::flush();
         $setStatic(Encoder_::class, 'pressured', $savedEncPressured);
         $setStatic(Encoder_::class, 'meminfo', $savedEncMeminfo);
         $setStatic(Encoder_::class, 'bound', $savedEncBound);
         $setStatic(Response::class, 'meminfo', $savedResMeminfo);
         $setStatic(Response::class, 'pressureBound', $savedResBound);
         $setStatic(Connections::class, 'pressured', $savedConnPressured);
         $setStatic(Connections::class, 'reclaimExhaustedAt', 0);
         $setStatic(Connections::class, 'stalledExhaustedAt', $savedStalledExhausted);
         $setStatic(Connections::class, 'saturated', $savedSaturated);
         $setStatic(Connections::class, 'saturatedRecently', $savedSaturatedRecently);
         $setStatic(Connections::class, 'Lingering', $savedLingering);
         $setStatic(Connections::class, 'SlowLingering', $savedSlowLingering);
         $setStatic(Connections::class, 'Carrying', $savedCarrying);
         $setStatic(Connections::class, 'Supervised', $savedSupervised);
         $setStatic(Connections::class, 'Sweeper', $savedSweeper);
         $setStatic(Connections::class, 'sweep', $savedSweep);
         $setStatic(TCPPackages::class, 'lingerTimeouts', 0);
         $setStatic(TCPPackages::class, 'lingerTimeoutsWindow', 0);
         TCP_Server_CLI::$context = $oldContext ?? [];
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxConnections = $oldMax;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldPerIP;
         TCP_Server_CLI::$maxPendingHandshakes = $oldPendingHS;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxWriteWallTime = $oldWriteWall;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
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
         $Scopes->setValue(null, $savedScopes);
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConns;
         Connections::$blacklist = $oldBlacklist;
         Connections::$pendingHandshakes = $oldPendingCount;
         Connections::$refused = $oldRefused;
         Connections::$errors = $oldErrors;
         Connections::$stats = $oldStats;
         Connections::$accepted = $oldAccepted;
         Connections::$closed = $oldClosed;
      }
   })
);
