<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\HTTP2;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function array_shift;
use function assert;
use function count;
use function escapeshellarg;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function proc_close;
use function proc_open;
use function str_repeat;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function unpack;
use function usleep;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;
use SensitiveParameter;
use WeakMap;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header as RequestHeader;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;


return new Test(
   description: 'HTTP_Client_CLI RPC prerequisites: multi-value headers, abortEarly, requireHTTP2, step(), push(), credit() and guards',
   test: function () {
      $parse = static function (string $raw): array {
         $frames = [];
         $length = strlen($raw);
         $offset = 0;
         while ($length - $offset >= 9) {
            /** @var array{word:int,flags:int,stream:int} $head */
            $head = unpack('Nword/Cflags/Nstream', $raw, $offset);
            $size = $head['word'] >> 8;
            $frames[] = [
               'type' => $head['word'] & 0xff,
               'flags' => $head['flags'],
               'stream' => $head['stream'] & 0x7fffffff,
               'payload' => substr($raw, $offset + 9, $size)
            ];
            $offset += 9 + $size;
         }
         return $frames;
      };
      $settle = static function (Session $Session): void {
         $Session->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
         $Session->outbox = '';
      };
      $readPreface = static function ($conn): bool {
         $preface = '';
         while (strlen($preface) < 24) {
            $chunk = @fread($conn, 24 - strlen($preface));
            if ($chunk === '' || $chunk === false) {
               return false;
            }
            $preface .= $chunk;
         }

         return true;
      };

      // # 1. Multi-value request headers in Request::__invoke() + atomic rejection + distinct HPACK emission
      $Req = new Request;
      $Req->Header->set('X-Multi', 'stale');
      $Req('POST', '/svc/Call', [
         'x-multi' => ['one', 'two', 'three'],
         'x-single' => 'solo',
      ]);
      $multiStored = $Req->headers['x-multi'] ?? null;

      // Atomic rejection: empty array, non-string element, or CRLF in 2nd element leaves $Req unchanged
      $rejectedEmpty = false;
      try {
         $Req('POST', '/mutated', ['x-multi' => []]);
      }
      catch (InvalidArgumentException) {
         $rejectedEmpty = true;
      }

      $rejectedNonString = false;
      try {
         /** @phpstan-ignore argument.type (intentional invalid runtime input) */
         $Req('POST', '/mutated', ['x-multi' => ['ok', 42]]);
      }
      catch (InvalidArgumentException) {
         $rejectedNonString = true;
      }

      $rejectedCrlf = false;
      try {
         $Req('POST', '/mutated', ['x-multi' => ['ok', "bad\r\ninject"]]);
      }
      catch (InvalidArgumentException) {
         $rejectedCrlf = true;
      }

      $atomicUnchanged = $Req->URI === '/svc/Call' && ($Req->headers['x-multi'] ?? null) === ['one', 'two', 'three'];

      // Session::open() emits each element as its own distinct HPACK header field (no comma flattening)
      $S1 = new Session;
      $settle($S1);
      $S1->open('POST', 'http', 'localhost', '/svc/Call', $Req->headers, '');
      $frames = $parse($S1->outbox);
      $decodedPairs = (new HPACK)->decode($frames[0]['payload'] ?? '', 16384) ?? [];
      $emittedMulti = [];
      foreach ($decodedPairs as [$k, $v]) {
         if ($k === 'x-multi') {
            $emittedMulti[] = $v;
         }
      }

      // COR-L1 + RFC 9113 §8.2.1: Session::open() trims outer SP/HTAB cleanly (HTTP/1.x parity)
      // while rejecting C0/DEL control bytes without spending a stream id
      $S1->outbox = '';
      $owsTrimId = $S1->open('GET', 'http', 'localhost', '/ows', [
         'x-lead-sp' => ' leading',
         'x-trail-sp' => 'trailing ',
         'x-lead-tab' => "\tleading",
         'x-trail-tab' => "trailing\t",
         'x-multi-ows' => ['ok', ' bad'],
      ], '');
      $owsFrames = $parse($S1->outbox);
      $owsDecoded = (new HPACK)->decode($owsFrames[0]['payload'] ?? '', 16384) ?? [];
      $owsTrimmed = [];
      foreach ($owsDecoded as [$k, $v]) {
         if ($k[0] !== ':') {
            $owsTrimmed[] = "{$k}={$v}";
         }
      }
      $ctlRejected = true;
      foreach ([
         ['x-ctl-cr' => "bad\rvalue"],
         ['x-ctl-lf' => "bad\nvalue"],
         ['x-ctl-nul' => "bad\x00value"],
         ['x-multi-ctl' => ['ok', "bad\x7fvalue"]],
      ] as $badFields) {
         $caught = false;
         try {
            $S1->open('GET', 'http', 'localhost', '/ctl', $badFields, '');
         }
         catch (InvalidArgumentException) {
            $caught = true;
         }
         if ($caught === false) {
            $ctlRejected = false;
            break;
         }
      }
      // Next valid open() must still receive stream id 5 (none spent by rejected CTL opens)
      $nextIdAfterOws = $S1->open('GET', 'http', 'localhost', '/ok', [], '');

      yield assert(
         assertion: $multiStored === ['one', 'two', 'three']
            && $rejectedEmpty
            && $rejectedNonString
            && $rejectedCrlf
            && $atomicUnchanged
            && $emittedMulti === ['one', 'two', 'three']
            && $owsTrimId === 3
            && $owsTrimmed === ['x-lead-sp=leading', 'x-trail-sp=trailing', 'x-lead-tab=leading', 'x-trail-tab=trailing', 'x-multi-ows=ok', 'x-multi-ows=bad']
            && $ctlRejected
            && $nextIdAfterOws === 5,
         description: 'Request::__invoke() supports multi-value headers atomically and Session::open() trims outer SP/HTAB while rejecting CTL bytes without spending stream ids (COR-L1)'
      );

      // # 2. Opt-in abortEarly=true aborts active 2xx upload immediately with RST_STREAM(NO_ERROR)
      //      while default abortEarly=false preserves waiting for upload completion
      $S2 = new Session;
      $S2->confirmWrite = true;
      $settle($S2);
      $earlyId = $S2->open('POST', 'http', 'localhost', '/early', [], source: true, abortEarly: true);
      $defaultId = $S2->open('POST', 'http', 'localhost', '/default', [], source: true, abortEarly: false);
      $S2->outbox = '';

      // Server sends :status 200 Trailers-Only (END_STREAM) on both while client sources are still open
      $trailersOnlyBlock = HPACK::encode([
         [':status', '200'],
         ['content-type', 'application/grpc'],
         ['grpc-status', '7'],
         ['grpc-message', 'denied'],
      ]);
      $S2->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $earlyId, $trailersOnlyBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $defaultId, $trailersOnlyBlock)
      );

      $rstStreams = [];
      foreach ($parse($S2->outbox) as $frame) {
         if ($frame['type'] === HTTP2::FRAME_RST_STREAM && strlen($frame['payload']) === 4) {
            $rstStreams[$frame['stream']] = unpack('Ncode', $frame['payload'])['code'];
         }
      }

      $earlyDone = $S2->done[$earlyId] ?? null;
      $defaultStillHeld = isSet($S2->Streams[$defaultId])
         && $S2->Streams[$defaultId]->ended === true
         && isSet($S2->done[$defaultId]) === false;

      yield assert(
         assertion: $earlyDone !== null
            && $earlyDone['code'] === 200
            && $earlyDone['error'] === null
            && ($rstStreams[$earlyId] ?? -1) === Errors::None->value
            && isSet($S2->Streams[$earlyId]) === false
            && $defaultStillHeld
            && isSet($rstStreams[$defaultId]) === false,
         description: 'abortEarly=true aborts active 2xx upload with RST_STREAM(NO_ERROR) while default abortEarly=false holds'
      );

      // # 3. requireHTTP2: cleartext without h2c fails with 'HTTP/2 Required',
      //      TLS server without ALPN fails strictly with 'HTTP/2 Required' and ZERO retries even when maxRetries=3,
      //      and pooled HTTP/1.1 connections are closed & never reused once requireHTTP2 is enabled
      $ClearClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
      $ClearClient->requireHTTP2 = true;
      $ClearClient->configure(new Configs(host: '127.0.0.1', port: 9, enableHTTP2: false));
      $ClearRes = $ClearClient->request('POST', '/svc/Call');
      $clearRefused = $ClearRes instanceof Response
         && $ClearRes->code === 0
         && $ClearRes->status === 'HTTP/2 Required';

      // TLS server with NO alpn_protocols -> TLS handshake completes with empty ALPN -> hits strict 'HTTP/2 Required' + 0 retries
      $noAlpnCtx = stream_context_create([
         'ssl' => [
            'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
            'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
            'verify_peer' => false,
         ],
      ]);
      $noAlpnSrv = @stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $noAlpnCtx);
      $strictAlpnStatus = '';
      $noAlpnAccepts = 0;
      if ($noAlpnSrv !== false) {
         $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $name = (string) stream_socket_get_name($noAlpnSrv, false);
         $noAlpnPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            if ($pair !== false) {
               fclose($pair[0]);
            }
            $accepts = 0;
            for ($k = 0; $k < 3; $k++) {
               $conn = @stream_socket_accept($noAlpnSrv, 0.4);
               if ($conn === false) {
                  break;
               }
               $accepts++;
               @fclose($conn);
            }
            if ($pair !== false) {
               @fwrite($pair[1], (string) $accepts);
               @fclose($pair[1]);
            }
            @fclose($noAlpnSrv);
            exit(0);
         }
         fclose($noAlpnSrv);
         if ($pair !== false) {
            fclose($pair[1]);
         }

         if ($pid > 0) {
            try {
               $TlsClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $TlsClient->requireHTTP2 = true;
               $TlsClient->timeout = 3;
               $TlsClient->connectTimeout = 3;
               $TlsClient->maxRetries = 3;
               $TlsClient->configure(new Configs(
                  host: '127.0.0.1',
                  port: $noAlpnPort,
                  secure: ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
                  enableHTTP2: true,
               ));
               $TlsRes = $TlsClient->request('GET', '/');
               $strictAlpnStatus = $TlsRes instanceof Response && $TlsRes->code === 0 ? $TlsRes->status : '';
               $TlsClient->abort();
            }
            finally {
               pcntl_waitpid($pid, $status);
               if ($pair !== false) {
                  $noAlpnAccepts = (int) fread($pair[0], 32);
                  fclose($pair[0]);
               }
            }
         }
      }

      // Pooled HTTP/1.1 connection reuse refused when requireHTTP2 is toggled true (R1-07)
      $poolSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $poolReusedH1 = true;
      $poolGotH2 = false;
      if ($poolSrv !== false) {
         $name = (string) stream_socket_get_name($poolSrv, false);
         $poolPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            // Connection #1: serves HTTP/1.1 keep-alive
            $c1 = @stream_socket_accept($poolSrv, 3.0);
            if ($c1 !== false) {
               stream_set_blocking($c1, true);
               stream_set_timeout($c1, 2);
               @fread($c1, 4096);
               @fwrite($c1, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\nConnection: keep-alive\r\n\r\nfrom-h1");
            }
            // Connection #2: serves h2c
            $c2 = @stream_socket_accept($poolSrv, 3.0);
            if ($c2 !== false) {
               stream_set_blocking($c2, true);
               stream_set_timeout($c2, 2);
               if ($readPreface($c2) === false) {
                  @fclose($c2);
                  @fclose($poolSrv);
                  exit(0);
               }
               @fwrite($c2, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $buf = '';
               while (true) {
                  $chunk = @fread($c2, 4096);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $buf .= $chunk;
                  while (strlen($buf) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf);
                     $len = $h['word'] >> 8;
                     $type = $h['word'] & 0xff;
                     $flags = $h['flags'];
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf) < 9 + $len) {
                        break;
                     }
                     $buf = substr($buf, 9 + $len);
                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @fwrite($c2, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_HEADERS && $sid > 0) {
                        @fwrite(
                           $c2,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'from-h2c')
                        );
                     }
                  }
               }
               @fclose($c2);
            }
            if ($c1 !== false) {
               @fclose($c1);
            }
            @fclose($poolSrv);
            exit(0);
         }
         fclose($poolSrv);

         if ($pid > 0) {
            try {
               $PoolClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $PoolClient->timeout = 3;
               $PoolClient->configure(new Configs(host: '127.0.0.1', port: $poolPort, enableHTTP2: false));
               $R1 = $PoolClient->request('GET', '/h1');
               $hadIdleH1 = $R1 instanceof Response && $R1->code === 200 && $R1->Body->raw === 'from-h1' && count($PoolClient->Pool->idle) === 1;

               // Enable requireHTTP2 + enableHTTP2 without flushing pool manually:
               // dispatch() must close the idle HTTP/1.1 connection and dial h2c instead
               $PoolClient->requireHTTP2 = true;
               $PoolClient->enableHTTP2 = true;
               $R2 = $PoolClient->request('GET', '/h2');
               $poolReusedH1 = $hadIdleH1 === false;
               $poolGotH2 = $R2 instanceof Response && $R2->code === 200 && $R2->Body->raw === 'from-h2c';
               $PoolClient->abort();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      yield assert(
         assertion: $clearRefused
            && $strictAlpnStatus === 'HTTP/2 Required'
            && $noAlpnAccepts === 1
            && $poolReusedH1 === false
            && $poolGotH2,
         description: 'requireHTTP2 strictly emits HTTP/2 Required without retrying and never reuses pooled HTTP/1.1 connections'
      );

      // # 4. Imperative step() + push() streaming over live h2c loopback responder (preserves batching & wakes on $Until / $deadlineNs)
      $h2Srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $stepOk = false;
      if ($h2Srv !== false) {
         $name = (string) stream_socket_get_name($h2Srv, false);
         $h2Port = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($h2Srv, 3.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 3);
               if ($readPreface($conn) === false) {
                  @fclose($conn);
                  @fclose($h2Srv);
                  exit(0);
               }
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $buf = '';
               $headed = false;
               while (true) {
                  $chunk = @fread($conn, 4096);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $buf .= $chunk;
                  while (strlen($buf) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf);
                     $len = $h['word'] >> 8;
                     $type = $h['word'] & 0xff;
                     $flags = $h['flags'];
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf) < 9 + $len) {
                        break;
                     }
                     $payload = substr($buf, 9, $len);
                     $buf = substr($buf, 9 + $len);
                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_DATA && $sid === 1) {
                        if ($headed === false) {
                           $headed = true;
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              1,
                              HPACK::encode([[':status', '200'], ['x-head', 'yes']])
                           ));
                        }
                        if ($payload !== '') {
                           @fwrite($conn, Frame::pack(HTTP2::FRAME_DATA, 0, 1, "echo:{$payload}"));
                        }
                        if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                              1,
                              HPACK::encode([['grpc-status', '0']])
                           ));
                        }
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($h2Srv);
            exit(0);
         }
         fclose($h2Srv);

         if ($pid > 0) {
            try {
               $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $Client->requireHTTP2 = true;
               $Client->abortEarly = true;
               $Client->timeout = 5;
               $Client->configure(new Configs(host: '127.0.0.1', port: $h2Port, enableHTTP2: true));

               $outQueue = [];
               $outEnded = false;
               $received = [];
               $Client->batch();
               $Client->on(RequestEvents::Receive, static function (string $chunk) use (&$received): bool {
                  $received[] = $chunk;
                  return true;
               });
               $Client->on(RequestEvents::Send, static function (int $budget) use (&$outQueue, &$outEnded): null|string {
                  if ($outQueue !== []) {
                     return array_shift($outQueue);
                  }
                  return $outEnded ? null : '';
               });

               $Res = $Client->request('POST', '/bidi');
               if ($Res instanceof Response) {
                  $outQueue[] = 'ping1';
                  $p1 = $Client->push($Res);
                  $got1 = $Client->step(
                     Until: static function () use (&$received): bool {
                        return count($received) >= 1;
                     },
                     deadlineNs: (int) hrtime(true) + 3_000_000_000
                  );
                  $headSeenBeforeEof = $Res->code === 200 && $Res->Header->get('x-head') === 'yes' && $Res->Body->waiting === true;

                  // Short deadline when server stays silent returns false cleanly
                  $timedOutFalse = $Client->step(
                     Until: static function () use (&$received): bool {
                        return count($received) >= 2;
                     },
                     deadlineNs: (int) hrtime(true) + 30_000_000
                  );

                  // Push second ping + finish
                  $outQueue[] = 'ping2';
                  $outEnded = true;
                  $p2 = $Client->push($Res);
                  $gotDone = $Client->step(
                     Until: static function () use (&$received, $Res): bool {
                        return $Res->Body->waiting === false && count($received) >= 2;
                     },
                     deadlineNs: (int) hrtime(true) + 3_000_000_000
                  );

                  $stepOk = $p1 === true
                     && $got1 === true
                     && $headSeenBeforeEof
                     && $timedOutFalse === false
                     && $p2 === true
                     && $gotDone === true
                     && $received === ['echo:ping1', 'echo:ping2']
                     && ($Res->trailers['grpc-status'] ?? null) === '0';
               }

               $Client->abort();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      yield assert(
         assertion: $stepOk,
         description: 'step() and push() drive full-duplex imperative streaming with live headers, deadline bounds, and trailers'
      );

      // # 5. Per-stream HTTP/2 inbound backpressure ($Sink returning 0 + credit() window replenishment, R1-01)
      $bpSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $bpOk = false;
      if ($bpSrv !== false) {
         $name = (string) stream_socket_get_name($bpSrv, false);
         $bpPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($bpSrv, 3.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 3);
               if ($readPreface($conn) === false) {
                  @fclose($conn);
                  @fclose($bpSrv);
                  exit(0);
               }
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $Hpack = new HPACK;
               $buf = '';
               $s1Id = 0;
               $s1Sent2 = false;
               $s1WindowUpdated = false;
               while (true) {
                  $chunk = @fread($conn, 4096);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $buf .= $chunk;
                  while (strlen($buf) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf);
                     $len = $h['word'] >> 8;
                     $type = $h['word'] & 0xff;
                     $flags = $h['flags'];
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf) < 9 + $len) {
                        break;
                     }
                     $payload = substr($buf, 9, $len);
                     $buf = substr($buf, 9 + $len);
                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_HEADERS && $sid > 0) {
                        $pairs = $Hpack->decode($payload, 16384) ?? [];
                        $path = '';
                        foreach ($pairs as [$k, $v]) {
                           if ($k === ':path') {
                              $path = $v;
                           }
                        }
                        if ($path === '/paused') {
                           $s1Id = $sid;
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('A', 16_384))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('B', 16_384))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('C', 8_192))
                           );
                        }
                        else if ($path === '/sibling') {
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'sibling-done')
                           );
                        }
                     }
                     else if ($type === HTTP2::FRAME_WINDOW_UPDATE && $sid === $s1Id && $s1Sent2 === false) {
                        $s1WindowUpdated = true;
                        $s1Sent2 = true;
                        @fwrite(
                           $conn,
                           Frame::pack(HTTP2::FRAME_DATA, 0, $s1Id, 'chunk-2')
                           . Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                              $s1Id,
                              HPACK::encode([['x-wu', '1']])
                           )
                        );
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($bpSrv);
            exit(0);
         }
         fclose($bpSrv);

         if ($pid > 0) {
            try {
               $BpClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $BpClient->requireHTTP2 = true;
               $BpClient->timeout = 5;
               $BpClient->configure(new Configs(host: '127.0.0.1', port: $bpPort, enableHTTP2: true));

               $BpClient->batch();
               $s1Chunks = [];
               $s2Chunks = [];

               $s1Bytes = 0;
               $BpClient->on(RequestEvents::Receive, static function (string $chunk) use (&$s1Chunks, &$s1Bytes): int|bool {
                  $s1Chunks[] = $chunk;
                  $s1Bytes += strlen($chunk);
                  // Return strict 0 on chunk #2 (total 32 KiB) -> pause stream, hold chunk #3 and hold WINDOW_UPDATE until credit()
                  return $s1Bytes === 32_768 ? 0 : true;
               });
               $Res1 = $BpClient->request('GET', '/paused');

               $BpClient->on(RequestEvents::Receive, static function (string $chunk) use (&$s2Chunks): bool {
                  $s2Chunks[] = $chunk;
                  return true;
               });
               $Res2 = $BpClient->request('GET', '/sibling');

               if ($Res1 instanceof Response && $Res2 instanceof Response) {
                  // Drive until sibling completes AND stream 1 hit pause at 32 KiB
                  $sibFinished = $BpClient->step(
                     Until: static function () use (&$s1Bytes, $Res2): bool {
                        return $Res2->Body->waiting === false && $s1Bytes === 32_768;
                     },
                     deadlineNs: (int) hrtime(true) + 3_000_000_000
                  );
                  // Stream 1 must still be open, holding chunk #3 (8 KiB) & NO WINDOW_UPDATE sent yet
                  $heldBeforeCredit = $Res1->Body->waiting === true && $s1Bytes === 32_768;

                  // Replenish deferred 16 KiB via credit() -> unpauses stream, emits WINDOW_UPDATE, drains held chunk #3 & receives chunk-2 + trailers
                  $credited = $BpClient->credit($Res1, 16_384);
                  $s1Finished = $BpClient->step(
                     Until: static function () use ($Res1): bool {
                        return $Res1->Body->waiting === false;
                     },
                     deadlineNs: (int) hrtime(true) + 3_000_000_000
                  );

                  $bpOk = $sibFinished
                     && $s2Chunks === ['sibling-done']
                     && $heldBeforeCredit
                     && $credited === true
                     && $s1Finished
                     && $s1Bytes === (40_960 + strlen('chunk-2'))
                     && $s1Chunks[count($s1Chunks) - 1] === 'chunk-2'
                     && ($Res1->trailers['x-wu'] ?? null) === '1';
               }

               $BpClient->abort();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      yield assert(
         assertion: $bpOk,
         description: 'Per-stream HTTP/2 backpressure ($Sink returning 0 + credit()) holds stream WINDOW_UPDATE without stalling siblings'
      );

      // # 6. Session::feed() empty/padded DATA flood guard (R1-15), FLAG_STEPPING dispose/re-entrancy (R1-11),
      //      and step()/push()/credit() edge cases
      $SFlood = new Session;
      $settle($SFlood);
      $floodId = $SFlood->open('GET', 'https', 'example.com', '/flood', []);
      $interleavedId = $SFlood->open('GET', 'https', 'example.com', '/interleaved', []);
      $SFlood->outbox = '';
      $okHead = HPACK::encode([[':status', '200']]);
      $SFlood->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $floodId, $okHead)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $interleavedId, $okHead)
      );

      // 65 consecutive empty DATA frames (no END_STREAM) must trigger RST_STREAM(ENHANCE_YOUR_CALM) / 'Control Flood'
      $emptyBurst = '';
      for ($i = 0; $i < 65; $i++) {
         $emptyBurst .= Frame::pack(HTTP2::FRAME_DATA, 0, $floodId, '');
      }
      $SFlood->feed($emptyBurst);
      $floodDone = $SFlood->done[$floodId] ?? null;
      $floodRstCode = -1;
      foreach ($parse($SFlood->outbox) as $f) {
         if ($f['type'] === HTTP2::FRAME_RST_STREAM && $f['stream'] === $floodId && strlen($f['payload']) === 4) {
            $floodRstCode = unpack('Ncode', $f['payload'])['code'];
         }
      }

      // 40 empty + 1 real byte + 40 empty + END_STREAM must SUCCEED (counter resets on non-empty DATA)
      $okInterleaved = str_repeat(Frame::pack(HTTP2::FRAME_DATA, 0, $interleavedId, ''), 40)
         . Frame::pack(HTTP2::FRAME_DATA, 0, $interleavedId, 'X')
         . str_repeat(Frame::pack(HTTP2::FRAME_DATA, 0, $interleavedId, ''), 40)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $interleavedId, '');
      $SFlood->feed($okInterleaved);
      $interleavedDone = $SFlood->done[$interleavedId] ?? null;

      // Edge cases on idle client + re-entrant step() + dispose() inside step() clearing FLAG_STEPPING
      $EdgeClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
      $idleStepFalse = $EdgeClient->step() === false;
      $alreadyTrueStep = $EdgeClient->step(Until: static fn (): bool => true) === true;
      $UnknownRes = new Response;
      $unknownPushFalse = $EdgeClient->push($UnknownRes) === false;
      $unknownCreditFalse = $EdgeClient->credit($UnknownRes, 10) === false;

      // Re-entrant step() throws LogicException; dispose() inside $Sink clears FLAG_STEPPING cleanly
      $reenterSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $reenterThrew = false;
      $afterDisposeClean = false;
      if ($reenterSrv !== false) {
         $name = (string) stream_socket_get_name($reenterSrv, false);
         $rPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($reenterSrv, 3.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 2);
               if ($readPreface($conn) === false) {
                  @fclose($conn);
                  @fclose($reenterSrv);
                  exit(0);
               }
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $buf = '';
               while (true) {
                  $c = @fread($conn, 4096);
                  if ($c === '' || $c === false) {
                     break;
                  }
                  $buf .= $c;
                  while (strlen($buf) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf);
                     $len = $h['word'] >> 8;
                     $type = $h['word'] & 0xff;
                     $flags = $h['flags'];
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf) < 9 + $len) {
                        break;
                     }
                     $buf = substr($buf, 9 + $len);
                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_HEADERS && $sid > 0) {
                        @fwrite(
                           $conn,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'trigger')
                        );
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($reenterSrv);
            exit(0);
         }
         fclose($reenterSrv);

         if ($pid > 0) {
            try {
               $ReClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $ReClient->requireHTTP2 = true;
               $ReClient->timeout = 3;
               $ReClient->configure(new Configs(host: '127.0.0.1', port: $rPort, enableHTTP2: true));
               $ReClient->batch();
               $ReClient->on(RequestEvents::Receive, static function (string $chunk) use ($ReClient, &$reenterThrew): bool {
                  try {
                     $ReClient->step();
                  }
                  catch (LogicException) {
                     $reenterThrew = true;
                  }
                  $ReClient->dispose();
                  return true;
               });
               $ReClient->request('GET', '/trigger');
               $ReClient->step(deadlineNs: (int) hrtime(true) + 2_000_000_000);
               // After dispose() inside step(), FLAG_STEPPING must be clear (next step() returns false, NOT LogicException)
               $afterDisposeClean = $ReClient->step() === false;
               $ReClient->abort();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      yield assert(
         assertion: $floodDone !== null
            && $floodDone['status'] === 'Control Flood'
            && $floodRstCode === Errors::EnhanceYourCalm->value
            && $interleavedDone !== null
            && $interleavedDone['code'] === 200
            && $interleavedDone['body'] === 'X'
            && $idleStepFalse
            && $alreadyTrueStep
            && $unknownPushFalse
            && $unknownCreditFalse
            && $reenterThrew
            && $afterDisposeClean,
         description: 'Empty DATA flood guard (R1-15), FLAG_STEPPING dispose/re-entrancy (R1-11), and step()/push()/credit() edges work'
      );

      // # 7. R2-01..R2-06, R3-01..R3-02 & R3-T1:
      //      OWS pool-slot preservation (dispatch, fresh dial, queued drain() & queued step()),
      //      Session::open() $body redaction, single-burst/raced/empty-END_STREAM $Sink===0 pause + credit(),
      //      credit() default 0 across >64KiB & negative reject & Control Flood, HTTP/1.1 $Sink===0, and Header subclass validate()
      $r2Srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $r201Ok = false;
      $r301DrainOk = false;
      $r301StepOk = false;
      $r203BurstOk = false;
      $r203RaceOk = false;
      $r203EmptyEndOk = false;
      $r204Ok = false;
      if ($r2Srv !== false) {
         $name = (string) stream_socket_get_name($r2Srv, false);
         $r2Port = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            // Accept sequential h2c connections across all R2/R3 sub-checks
            for ($c = 0; $c < 10; $c++) {
               $conn = @stream_socket_accept($r2Srv, 4.0);
               if ($conn === false) {
                  break;
               }
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 3);
               if ($readPreface($conn) === false) {
                  @fclose($conn);
                  continue;
               }
               // Advertise MAX_CONCURRENT_STREAMS = 2 (tests R2-01 slot leak on 2 OWS throws!)
               $Settings = new Settings;
               $Settings->streams = 2;
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Settings->pack()));
               $Hpack = new HPACK;
               $buf = '';
               $raceSid = 0;
               $emptyEndSid = 0;
               $creditSid = 0;
               $creditDone = false;
               while (true) {
                  $chunk = @fread($conn, 8192);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $buf .= $chunk;
                  while (strlen($buf) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf);
                     $len = $h['word'] >> 8;
                     $type = $h['word'] & 0xff;
                     $flags = $h['flags'];
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf) < 9 + $len) {
                        break;
                     }
                     $payload = substr($buf, 9, $len);
                     $buf = substr($buf, 9 + $len);
                     if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                        @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                     }
                     else if ($type === HTTP2::FRAME_HEADERS && $sid > 0) {
                        $pairs = $Hpack->decode($payload, 16384) ?? [];
                        $path = '';
                        foreach ($pairs as [$k, $v]) {
                           if ($k === ':path') {
                              $path = $v;
                           }
                        }
                        if ($path === '/ok') {
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'ok')
                           );
                        }
                        else if ($path === '/cap1') {
                           // Tighten MAX_CONCURRENT_STREAMS = 1 so queued promote() runs inside Event->loop()
                           $Cap1 = new Settings;
                           $Cap1->streams = 1;
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Cap1->pack())
                              . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'cap1')
                           );
                        }
                        else if ($path === '/slow-ok') {
                           usleep(25_000);
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'slow-ok')
                           );
                        }
                        else if ($path === '/burst') {
                           // Single-burst HEADERS + 3 DATA + trailing HEADERS(END_STREAM) in ONE write!
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'p1')
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'p2')
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'p3')
                              . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([['x-burst', 'done']]))
                           );
                        }
                        else if ($path === '/race-first') {
                           $raceSid = $sid;
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'a1')
                           );
                        }
                        else if ($path === '/race-sibling') {
                           // Close paused stream 1 with chunk a2 + END_STREAM right alongside sibling completion
                           $out = '';
                           if ($raceSid > 0) {
                              $out .= Frame::pack(HTTP2::FRAME_DATA, 0, $raceSid, 'a2')
                                 . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $raceSid, HPACK::encode([['x-race', 'tr']]));
                           }
                           $out .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'sib');
                           @fwrite($conn, $out);
                        }
                        else if ($path === '/race-empty-first') {
                           $emptyEndSid = $sid;
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'e1')
                           );
                        }
                        else if ($path === '/race-empty-sib') {
                           // Send ONLY trailing HEADERS(END_STREAM) with ZERO extra DATA chunks to the already-drained paused stream!
                           $out = '';
                           if ($emptyEndSid > 0) {
                              $out .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $emptyEndSid, HPACK::encode([['x-empty-end', 'yes']]));
                           }
                           $out .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'esib');
                           @fwrite($conn, $out);
                        }
                        else if ($path === '/credit-big') {
                           $creditSid = $sid;
                           // Send 48,000 B (3 x 16,000), wait for WINDOW_UPDATE before sending remaining 40,000 B (> 65,535 B total!)
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_000))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_000))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_000))
                           );
                        }
                     }
                     else if ($type === HTTP2::FRAME_WINDOW_UPDATE && $sid === $creditSid && $creditDone === false) {
                        $creditDone = true;
                        @fwrite(
                           $conn,
                           Frame::pack(HTTP2::FRAME_DATA, 0, $creditSid, str_repeat('Y', 16_000))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $creditSid, str_repeat('Y', 16_000))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $creditSid, str_repeat('Y', 8_000))
                        );
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($r2Srv);
            exit(0);
         }
         fclose($r2Srv);

         if ($pid > 0) {
            try {
               $OriginProp = new ReflectionProperty(HTTP_Client_CLI::class, 'origin');
               $RequestsProp = new ReflectionProperty(HTTP_Client_CLI::class, 'Requests');
               $WireMethod = new ReflectionMethod(HTTP_Client_CLI::class, 'wire');
               $DispatchMethod = new ReflectionMethod(HTTP_Client_CLI::class, 'dispatch');
               $DialMethod = new ReflectionMethod(HTTP_Client_CLI::class, 'dial');

               // (a) COR-L1 live h2 parity + R2-01 dispatch(): warm h2 conn (MAX_CONCURRENT_STREAMS=2),
               //     outer-SP header succeeds 200 over h2, 2 CTL Session::open() throws release slots cleanly, then valid 200 & busy===0
               $PoolC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $PoolC->requireHTTP2 = true;
               $PoolC->timeout = 3;
               $PoolC->configure(new Configs(host: '127.0.0.1', port: $r2Port, enableHTTP2: true));
               $Warm = $PoolC->request('GET', '/ok', ['x-ows' => ' trimmed ']);
               $owsThrows = 0;
               for ($k = 0; $k < 2; $k++) {
                  $Conn = $PoolC->Pool->acquire();
                  $BadReq = new Request;
                  $BadReq('GET', '/ok');
                  $BadReq->Header->fields['x-ctl'] = "a\r\nb";
                  $BadReq->origin = $OriginProp->getValue($PoolC);
                  try {
                     if ($Conn !== null) {
                        $DispatchMethod->invoke($PoolC, $BadReq, $Conn);
                     }
                  }
                  catch (InvalidArgumentException) {
                     $owsThrows++;
                  }
               }
               $AfterWarm = $PoolC->request('GET', '/ok');
               $warmOk = $Warm instanceof Response && $Warm->code === 200
                  && $owsThrows === 2
                  && $AfterWarm instanceof Response && $AfterWarm->code === 200 && $AfterWarm->Body->raw === 'ok'
                  && count($PoolC->Pool->busy) === 0;
               $PoolC->abort();

               // (b) R3-02: fresh-dial Session::open() throw in onClientConnect triggers Connection::__construct() close() cleanly (created=0, busy=0),
               //     so a follow-up request dials fresh and succeeds 200
               $FreshC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $FreshC->requireHTTP2 = true;
               $FreshC->timeout = 3;
               $FreshC->configure(new Configs(host: '127.0.0.1', port: $r2Port, enableHTTP2: true));
               $WireMethod->invoke($FreshC);
               $BadFresh = new Request;
               $BadFresh('GET', '/ok');
               $BadFresh->Header->fields['x-ctl'] = "a\r\nb";
               $BadFresh->origin = $OriginProp->getValue($FreshC);
               $freshThrew = false;
               try {
                  $DialMethod->invoke($FreshC, $BadFresh);
                  $FreshC->drain();
               }
               catch (InvalidArgumentException) {
                  $freshThrew = true;
               }
               $AfterFresh = $FreshC->request('GET', '/ok');
               $r201Ok = $warmOk
                  && $freshThrew
                  && $AfterFresh instanceof Response && $AfterFresh->code === 200 && $AfterFresh->Body->raw === 'ok'
                  && count($FreshC->Pool->busy) === 0;
               $FreshC->abort();

               // (b2) R3-01 queued drain(): MAX_CONCURRENT_STREAMS=1, pool.max=1; R1 fills slot, R2 (CTL) & R3 queued;
               //      R2 throws inside promote() during Event->loop(), exits cleanly via $DialException without wedging
               //      Select::$entered, never re-queues R2, so next drain() delivers R3=200 and follow-up R4=200 succeeds!
               $QDrainC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $QDrainC->requireHTTP2 = true;
               $QDrainC->timeout = 3;
               $QDrainC->configure(new Configs(host: '127.0.0.1', port: $r2Port, pool: ['min' => 0, 'max' => 1], enableHTTP2: true));
               $CapRes = $QDrainC->request('GET', '/cap1');
               $QDrainC->batch();
               $R1 = $QDrainC->request('GET', '/slow-ok');
               $R2 = $QDrainC->request('GET', '/ok');
               $R3 = $QDrainC->request('GET', '/ok');
               $QDrainMap = $RequestsProp->getValue($QDrainC);
               if ($R2 instanceof Response && $QDrainMap instanceof WeakMap && isSet($QDrainMap[$R2])) {
                  $QDrainMap[$R2]->Header->fields['x-ctl'] = "a\r\nb";
               }
               $qDrainThrew = false;
               try {
                  $QDrainC->drain();
               }
               catch (InvalidArgumentException) {
                  $qDrainThrew = true;
               }
               // Next drain() must NOT throw "event loop is not reentrant" or re-throw on R2, and must settle R3=200!
               $QDrainC->drain();
               $R4 = $QDrainC->request('GET', '/ok');
               $r301DrainOk = $CapRes instanceof Response && $CapRes->code === 200
                  && $qDrainThrew
                  && $R1 instanceof Response && $R1->code === 200 && $R1->Body->raw === 'slow-ok'
                  && $R2 instanceof Response && $R2->code === 0
                  && $R3 instanceof Response && $R3->code === 200 && $R3->Body->raw === 'ok'
                  && $R4 instanceof Response && $R4->code === 200 && $R4->Body->raw === 'ok'
                  && count($QDrainC->Pool->busy) === 0;
               $QDrainC->abort();

               // (b3) R3-01 queued step(): R2 throws once without re-queueing, next step() cleanly settles R3=200!
               $QStepC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $QStepC->requireHTTP2 = true;
               $QStepC->timeout = 3;
               $QStepC->configure(new Configs(host: '127.0.0.1', port: $r2Port, pool: ['min' => 0, 'max' => 1], enableHTTP2: true));
               $QStepC->request('GET', '/cap1');
               $QStepC->batch();
               $S1 = $QStepC->request('GET', '/slow-ok');
               $S2 = $QStepC->request('GET', '/ok');
               $S3 = $QStepC->request('GET', '/ok');
               $QStepMap = $RequestsProp->getValue($QStepC);
               if ($S2 instanceof Response && $QStepMap instanceof WeakMap && isSet($QStepMap[$S2])) {
                  $QStepMap[$S2]->Header->fields['x-ctl'] = "a\r\nb";
               }
               $qStepThrew = false;
               try {
                  $QStepC->step(
                     Until: static function () use ($S3): bool {
                        return $S3 instanceof Response && $S3->code === 200;
                     },
                     deadlineNs: (int) hrtime(true) + 3_000_000_000
                  );
               }
               catch (InvalidArgumentException) {
                  $qStepThrew = true;
               }
               // Second step() must NOT re-throw on S2 and must settle S3=200 cleanly
               $s3Settled = $QStepC->step(
                  Until: static function () use ($S3): bool {
                     return $S3 instanceof Response && $S3->code === 200;
                  },
                  deadlineNs: (int) hrtime(true) + 3_000_000_000
               );
               $r301StepOk = $qStepThrew
                  && $s3Settled === true
                  && $S1 instanceof Response && $S1->code === 200
                  && $S2 instanceof Response && $S2->code === 0
                  && $S3 instanceof Response && $S3->code === 200 && $S3->Body->raw === 'ok'
                  && count($QStepC->Pool->busy) === 0;
               $QStepC->abort();

               // (c) R2-03 single-burst, raced eofPending, and empty-END_STREAM paused stream with $Sink===0 + credit()
               $BurstC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $BurstC->requireHTTP2 = true;
               $BurstC->timeout = 3;
               $BurstC->configure(new Configs(host: '127.0.0.1', port: $r2Port, enableHTTP2: true));
               $BurstC->batch();
               $burstChunks = [];
               $BurstC->on(RequestEvents::Receive, static function (string $c) use (&$burstChunks): int|bool {
                  $burstChunks[] = $c;
                  return count($burstChunks) === 1 ? 0 : true;
               });
               $BurstRes = $BurstC->request('GET', '/burst');
               if ($BurstRes instanceof Response) {
                  $BurstC->step(
                     Until: static function () use (&$burstChunks): bool {
                        return count($burstChunks) >= 1;
                     },
                     deadlineNs: (int) hrtime(true) + 2_000_000_000
                  );
                  $pausedMidBurst = $burstChunks === ['p1'] && $BurstRes->Body->waiting === true && $BurstRes->trailers === [];
                  $BurstC->credit($BurstRes);
                  $BurstC->step(
                     Until: static function () use ($BurstRes): bool {
                        return $BurstRes->Body->waiting === false;
                     },
                     deadlineNs: (int) hrtime(true) + 2_000_000_000
                  );
                  $r203BurstOk = $pausedMidBurst
                     && $burstChunks === ['p1', 'p2', 'p3']
                     && ($BurstRes->trailers['x-burst'] ?? null) === 'done';
               }

               // Raced eofPending while stepping sibling on the same h2 connection
               $raceChunks = [];
               $sibChunks = [];
               $BurstC->on(RequestEvents::Receive, static function (string $c) use (&$raceChunks): int|bool {
                  $raceChunks[] = $c;
                  return count($raceChunks) === 1 ? 0 : true;
               });
               $RaceRes = $BurstC->request('GET', '/race-first');
               if ($RaceRes instanceof Response) {
                  $BurstC->step(
                     Until: static function () use (&$raceChunks): bool {
                        return count($raceChunks) >= 1;
                     },
                     deadlineNs: (int) hrtime(true) + 2_000_000_000
                  );
                  $BurstC->on(RequestEvents::Receive, static function (string $c) use (&$sibChunks): bool {
                     $sibChunks[] = $c;
                     return true;
                  });
                  $SibRes = $BurstC->request('GET', '/race-sibling');
                  if ($SibRes instanceof Response) {
                     $BurstC->step(
                        Until: static function () use ($SibRes): bool {
                           return $SibRes->code === 200 && $SibRes->Body->waiting === false;
                        },
                        deadlineNs: (int) hrtime(true) + 2_000_000_000
                     );
                     $stayedPaused = $sibChunks === ['sib']
                        && $raceChunks === ['a1']
                        && $RaceRes->Body->waiting === true
                        && $RaceRes->trailers === [];
                     $BurstC->credit($RaceRes);
                     $BurstC->step(
                        Until: static function () use ($RaceRes): bool {
                           return $RaceRes->Body->waiting === false;
                        },
                        deadlineNs: (int) hrtime(true) + 2_000_000_000
                     );
                     $r203RaceOk = $stayedPaused
                        && $raceChunks === ['a1', 'a2']
                        && ($RaceRes->trailers['x-race'] ?? null) === 'tr';
                  }
               }

               // R2-03 (R3-T1): paused stream with drained $Stream->chunks === [] receiving empty trailers-only END_STREAM
               $emptyChunks = [];
               $emptySibChunks = [];
               $BurstC->on(RequestEvents::Receive, static function (string $c) use (&$emptyChunks): int {
                  $emptyChunks[] = $c;
                  return 0;
               });
               $EmptyRes = $BurstC->request('GET', '/race-empty-first');
               if ($EmptyRes instanceof Response) {
                  $BurstC->step(
                     Until: static function () use (&$emptyChunks): bool {
                        return count($emptyChunks) >= 1;
                     },
                     deadlineNs: (int) hrtime(true) + 2_000_000_000
                  );
                  $BurstC->on(RequestEvents::Receive, static function (string $c) use (&$emptySibChunks): bool {
                     $emptySibChunks[] = $c;
                     return true;
                  });
                  $EmptySib = $BurstC->request('GET', '/race-empty-sib');
                  if ($EmptySib instanceof Response) {
                     $BurstC->step(
                        Until: static function () use ($EmptySib): bool {
                           return $EmptySib->code === 200 && $EmptySib->Body->waiting === false;
                        },
                        deadlineNs: (int) hrtime(true) + 2_000_000_000
                     );
                     $emptyHeld = $emptySibChunks === ['esib']
                        && $emptyChunks === ['e1']
                        && $EmptyRes->Body->waiting === true
                        && $EmptyRes->trailers === [];
                     $BurstC->credit($EmptyRes);
                     $BurstC->step(
                        Until: static function () use ($EmptyRes): bool {
                           return $EmptyRes->Body->waiting === false;
                        },
                        deadlineNs: (int) hrtime(true) + 2_000_000_000
                     );
                     $r203EmptyEndOk = $emptyHeld
                        && $EmptyRes->Body->waiting === false
                        && ($EmptyRes->trailers['x-empty-end'] ?? null) === 'yes';
                  }
               }
               $BurstC->abort();

               // (d) R2-04: credit($Res) default 0 credits ALL deferredAck across >65,535 B + negative $bytes throws InvalidArgumentException
               $CredC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $CredC->requireHTTP2 = true;
               $CredC->timeout = 3;
               $CredC->configure(new Configs(host: '127.0.0.1', port: $r2Port, enableHTTP2: true));
               $CredC->batch();
               $gotBytes = 0;
               $CredC->on(RequestEvents::Receive, static function (string $c) use (&$gotBytes): int {
                  $gotBytes += strlen($c);
                  return 0;
               });
               $CredRes = $CredC->request('GET', '/credit-big');
               $negRejected = false;
               if ($CredRes instanceof Response) {
                  try {
                     $CredC->credit($CredRes, -1);
                  }
                  catch (InvalidArgumentException) {
                     $negRejected = true;
                  }
                  // Step + default credit($CredRes) (0 = all) until full 88,000 B (> 65,535 B) finishes without deadlock
                  $deadline = (int) hrtime(true) + 3_000_000_000;
                  while (($CredRes->code === 0 || $CredRes->Body->waiting) && (int) hrtime(true) < $deadline) {
                     $before = $gotBytes;
                     $CredC->step(
                        Until: static function () use (&$gotBytes, $before, $CredRes): bool {
                           return $gotBytes > $before || ($CredRes->code === 200 && $CredRes->Body->waiting === false);
                        },
                        deadlineNs: $deadline
                     );
                     if ($CredRes->Body->waiting) {
                        $CredC->credit($CredRes);
                     }
                  }
                  $r204Ok = $negRejected && $CredRes->code === 200 && $CredRes->Body->waiting === false && $gotBytes === 88_000;
               }
               $CredC->abort();

               // (d2) R2-04: credit() triggering Session::acknowledge() Control Flood returns false & terminalizes with 'Control Flood'
               //      maxControlBytes = 10 allows the 9-byte SETTINGS ACK during handshake, then trips on the 13-byte WINDOW_UPDATE!
               $QuotaC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $QuotaC->requireHTTP2 = true;
               $QuotaC->maxControlBytes = 10;
               $QuotaC->timeout = 3;
               $QuotaC->configure(new Configs(host: '127.0.0.1', port: $r2Port, enableHTTP2: true));
               $QuotaC->batch();
               $qBytes = 0;
               $QuotaC->on(RequestEvents::Receive, static function (string $c) use (&$qBytes): int|bool {
                  $qBytes += strlen($c);
                  return $qBytes === 48_000 ? 0 : true;
               });
               $QuotaRes = $QuotaC->request('GET', '/credit-big');
               $quotaFloodOk = false;
               if ($QuotaRes instanceof Response) {
                  $QuotaC->step(
                     Until: static function () use (&$qBytes): bool {
                        return $qBytes >= 48_000;
                     },
                     deadlineNs: (int) hrtime(true) + 2_000_000_000
                  );
                  // First 32,000 B was auto-acked (< 32,768); crediting the deferred 16,000 B crosses 32,768 and trips Control Flood directly inside credit()
                  $quotaRet = $QuotaC->credit($QuotaRes);
                  $quotaFloodOk = $quotaRet === false && $QuotaRes->code === 0 && $QuotaRes->status === 'Control Flood';
               }
               $QuotaC->abort();
               $r204Ok = $r204Ok && $quotaFloodOk;
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      // (e) R2-02: Session::open() $body redacted in real zend.exception_ignore_args=0 trace
      $r202Script = <<<'PHP'
require 'autoboot.php';
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;
$secret = 'SECRET_SESSION_OPEN_BODY_R202';
try {
   (new Session)->open('POST', 'https', 'example.invalid', '/ok', ['x-ctl' => "a\r\nb"], $secret);
   echo 'NO_THROW';
} catch (Throwable $E) {
   $dump = $E->getTraceAsString() . "\n" . print_r($E->getTrace(), true);
   echo str_contains($dump, $secret) ? 'LEAK' : 'CLEAN';
}
PHP;
      $proc = proc_open(
         escapeshellarg(PHP_BINARY) . ' -d zend.exception_ignore_args=0 -r ' . escapeshellarg($r202Script),
         [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $pipes,
         BOOTGLY_ROOT_DIR
      );
      $r202Out = '';
      if ($proc !== false) {
         $r202Out = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         proc_close($proc);
      }

      // (f) HTTP/1.1 $Sink returning 0 never pauses delivery
      $h1ZeroSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $h1ZeroOk = false;
      if ($h1ZeroSrv !== false) {
         $name = (string) stream_socket_get_name($h1ZeroSrv, false);
         $h1ZeroPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($h1ZeroSrv, 3.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               @fread($conn, 4096);
               @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nh1-ok");
               @fclose($conn);
            }
            @fclose($h1ZeroSrv);
            exit(0);
         }
         fclose($h1ZeroSrv);
         if ($pid > 0) {
            try {
               $H1ZeroC = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
               $H1ZeroC->timeout = 3;
               $H1ZeroC->configure(new Configs(host: '127.0.0.1', port: $h1ZeroPort, enableHTTP2: false));
               $h1Got = '';
               $H1ZeroC->on(RequestEvents::Receive, static function (string $c) use (&$h1Got): int {
                  $h1Got .= $c;
                  return 0;
               });
               $H1ZeroRes = $H1ZeroC->request('GET', '/h1zero');
               $h1ZeroOk = $H1ZeroRes instanceof Response && $H1ZeroRes->code === 200 && $h1Got === 'h1-ok';
               $H1ZeroC->abort();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
         }
      }

      // (g) R2-06 (R3-T1): anonymous Header subclass overriding protected validate() across set(), append(), and apply()
      $SubHeader = new class extends RequestHeader {
         /** @var array<int,string> */
         public array $seen = [];

         protected function validate (string $name, #[SensitiveParameter] string $value): void
         {
            $this->seen[] = "{$name}={$value}";
            parent::validate($name, $value);
         }
      };
      $SubHeader->set('X-One', 'a');
      $SubHeader->append('X-One', 'b');
      $SubHeader->apply([
         'X-Two' => 'c',
         'X-Three' => ['d', 'e'],
      ]);
      $subclassOk = $SubHeader->seen === ['X-One=a', 'X-One=b', 'X-Two=c', 'X-Three=d', 'X-Three=e']
         && ($SubHeader->fields['X-Three'] ?? null) === ['d', 'e'];

      yield assert(
         assertion: $r201Ok
            && $r301DrainOk
            && $r301StepOk
            && $r202Out === 'CLEAN'
            && $r203BurstOk
            && $r203RaceOk
            && $r203EmptyEndOk
            && $r204Ok
            && $h1ZeroOk
            && $subclassOk,
         description: 'R2-01..R2-06, R3-01..R3-02 (queued OWS drain/step recovery, $body redaction, burst/race/empty-END_STREAM pause, credit default 0 & Control Flood, HTTP/1.1 $Sink===0 & Header subclass validate) work'
      );
   }
);
