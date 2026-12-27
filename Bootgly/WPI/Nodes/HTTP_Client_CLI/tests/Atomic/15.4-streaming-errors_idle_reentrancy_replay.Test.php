<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\Atomic;


use const AF_INET;
use const INF;
use const NAN;
use const SIGKILL;
use const SO_REUSEADDR;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function array_shift;
use function assert;
use function dechex;
use function explode;
use function fclose;
use function fread;
use function fwrite;
use function microtime;
use function ob_get_clean;
use function ob_start;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function socket_accept;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_listen;
use function socket_read;
use function socket_select;
use function socket_set_nonblock;
use function socket_set_option;
use function socket_write;
use function str_contains;
use function str_repeat;
use function stream_context_create;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function unlink;
use function unpack;
use function usleep;
use function var_dump;
use Fiber;
use Generator;
use InvalidArgumentException;
use LogicException;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;


return new Test(
   description: 'Streaming pauses $idleTimeout on Fiber suspension, recovers from throwing $Sink/$Source, blocks re-entrancy, and protects redirects, pooling, close-delimited 3xx, retryOn and replay on H1 & H2',
   test: function () {
      // # Secondary origin (Origin B) for cross-origin streaming redirect & cancel tests
      $LB = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($LB, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($LB, '127.0.0.1', 0);
      socket_listen($LB, 8);
      socket_getsockname($LB, $addrB, $portB);

      $pidB = pcntl_fork();
      if ($pidB === 0) {
         $deadline = microtime(true) + 12.0;
         while (microtime(true) < $deadline) {
            $r = [$LB];
            $w = null;
            $e = null;
            if (@socket_select($r, $w, $e, 0, 50000) <= 0) {
               continue;
            }
            $Peer = @socket_accept($LB);
            if ($Peer === false) {
               continue;
            }
            $req = '';
            while (str_contains($req, "\r\n\r\n") === false) {
               $c = @socket_read($Peer, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $req .= $c;
            }
            if (str_contains($req, 'GET /xtarget ')) {
               $hasAuth = str_contains(strtolower($req), 'authorization:');
               $body = $hasAuth ? 'LEAKED' : 'xorigin-ok';
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n" . dechex(strlen($body)) . "\r\n{$body}\r\n0\r\n\r\n");
            }
            else if (str_contains($req, 'GET /xcancel ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n5\r\nfirst\r\n");
               // Wait until client closes (or 1s)
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               @socket_select($rp, $wp, $ep, 1, 0);
            }
            @socket_close($Peer);
         }
         @socket_close($LB);
         exit(0);
      }
      socket_close($LB);

      // # Primary origin (Origin A)
      $L = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L, '127.0.0.1', 0);
      socket_listen($L, 16);
      socket_getsockname($L, $addr, $port);

      $pid = pcntl_fork();
      if ($pid === 0) {
         $hits = [
            'reentrant' => 0,
            'retry503' => 0,
            'retryUnreadSrc' => 0,
            'retryReadSrc' => 0,
            'drop' => 0,
            'foreignOnA' => 0,
            'smuggled303' => 0,
         ];
         $deadline = microtime(true) + 12.0;
         while (microtime(true) < $deadline) {
            $r = [$L];
            $w = null;
            $e = null;
            if (@socket_select($r, $w, $e, 0, 50000) <= 0) {
               continue;
            }
            $Peer = @socket_accept($L);
            if ($Peer === false) {
               continue;
            }
            $req = '';
            while (str_contains($req, "\r\n\r\n") === false) {
               $c = @socket_read($Peer, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $req .= $c;
            }

            if (str_contains($req, 'GET /idle-ok ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3\r\none\r\n");
               // Longer than idleTimeout (0.18s) AND $Sink suspension (0.32s) so deleting pause() before $Sink fails!
               usleep(350_000);
               @socket_write($Peer, "3\r\ntwo\r\n0\r\n\r\n");
            }
            else if (str_contains($req, 'GET /bp-idle-a ')) {
               $body200k = str_repeat('P', 204_800);
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 204800\r\nConnection: close\r\n\r\n{$body200k}");
            }
            else if (str_contains($req, 'GET /bp-idle-b ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nhello");
            }
            else if (str_contains($req, 'GET /eof-race ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nhello\r\n");
               usleep(40_000);
               @socket_write($Peer, "0\r\nX-End: late\r\n\r\n");
            }
            else if (str_contains($req, 'POST /idle-src-ok ')) {
               while (str_contains($req, "0\r\n\r\n") === false) {
                  $c = @socket_read($Peer, 4096);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $req .= $c;
               }
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nsrcok");
            }
            else if (str_contains($req, 'GET /idle-stall ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3\r\none\r\n");
               // Wait for client close instead of blocking accept loop with a 2s sleep
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               @socket_select($rp, $wp, $ep, 2, 0);
            }
            else if (str_contains($req, 'GET /throw-sink ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n4\r\nboom\r\n4\r\nmore\r\n0\r\n\r\n");
            }
            else if (str_contains($req, 'POST /throw-source ')) {
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               @socket_select($rp, $wp, $ep, 0, 200_000);
            }
            else if (str_contains($req, 'GET /reentrant-probe ')) {
               $hits['reentrant']++;
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\nhit");
            }
            else if (str_contains($req, 'GET /reentrant-hits ')) {
               $b = (string) $hits['reentrant'];
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($b) . "\r\nConnection: close\r\n\r\n{$b}");
            }
            else if (str_contains($req, 'GET /redir ')) {
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 13\r\nConnection: close\r\n\r\nredirect-body");
            }
            else if (str_contains($req, 'GET /redir-close-delim ')) {
               // Close-delimited 302 (no Content-Length, no chunked)
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /final\r\n\r\nMoved body");
            }
            else if (str_contains($req, 'GET /xredir ')) {
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$portB}/xtarget\r\nContent-Length: 4\r\nConnection: close\r\n\r\nskip");
            }
            else if (str_contains($req, 'GET /xredir-cancel ')) {
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$portB}/xcancel\r\nContent-Length: 4\r\nConnection: close\r\n\r\nskip");
            }
            else if (str_contains($req, 'POST /trunc-303 ')) {
               // Send truncated 303 pointing to foreign path: client MUST NOT mutate POST -> GET /foreign-on-a!
               @socket_write($Peer, "HTTP/1.1 303 See Other\r\nLocation: http://127.0.0.1:{$portB}/foreign-on-a\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n0123456789");
            }
            else if (str_contains($req, 'GET /foreign-on-a ')) {
               $hits['foreignOnA']++;
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\nbad");
            }
            else if (str_contains($req, 'POST /mid-src-303 ')) {
               // Reply immediately with keep-alive 303 while client's $Source is unfinished; check if client smuggles GET /after-303 on same socket!
               @socket_write($Peer, "HTTP/1.1 303 See Other\r\nLocation: /after-303\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n");
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               if (@socket_select($rp, $wp, $ep, 0, 80_000) > 0) {
                  $extra = (string) @socket_read($Peer, 4096);
                  if (str_contains($extra, 'GET /after-303 ')) {
                     $hits['smuggled303']++;
                  }
               }
            }
            else if (str_contains($req, 'GET /after-303 ')) {
               $hasTe = str_contains(strtolower($req), 'transfer-encoding:') ? 'TE' : 'CLEAN';
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($hasTe) . "\r\nConnection: close\r\n\r\n{$hasTe}");
            }
            else if (str_contains($req, 'POST /early-401 ')) {
               // Immediate keep-alive 401 while keeping socket open silently — only answer GHOST if client reuses this socket for GET /victim!
               @socket_write($Peer, "HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\nConnection: keep-alive\r\n\r\n");
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               if (@socket_select($rp, $wp, $ep, 0, 150_000) > 0) {
                  $extra = (string) @socket_read($Peer, 65536);
                  if (str_contains($extra, 'GET /victim ')) {
                     @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nGHOST");
                  }
               }
            }
            else if (str_contains($req, 'GET /slow-batch ')) {
               usleep(60_000);
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\nSLOW");
            }
            else if (str_contains($req, 'GET /victim ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\nVICTIM");
            }
            else if (str_contains($req, 'POST /post-302 ')) {
               while (str_contains($req, "0\r\n\r\n") === false) {
                  $c = @socket_read($Peer, 4096);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $req .= $c;
               }
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /after-303\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else if (str_contains($req, 'GET /final ')) {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 9\r\nConnection: close\r\n\r\nreal-body");
            }
            else if (str_contains($req, 'GET /big-302-cl ')) {
               $b = str_repeat('X', 1_000);
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n{$b}");
            }
            else if (str_contains($req, 'GET /big-302-cl-head ')) {
               // Send ONLY headers with declared Content-Length > maxResponseBytes and wait for client close (pins line 1109 fast-fail!)
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n");
               $rp = [$Peer];
               $wp = null;
               $ep = null;
               @socket_select($rp, $wp, $ep, 0, 400_000);
            }
            else if (str_contains($req, 'GET /big-503-cl ')) {
               $b = str_repeat('X', 1_000);
               @socket_write($Peer, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n{$b}");
            }
            else if (str_contains($req, 'GET /big-302-ext ')) {
               $ext = ';pad=' . str_repeat('a', 400);
               $b = str_repeat('Y', 300);
               $hex = dechex(strlen($b));
               @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: /final\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n{$hex}{$ext}\r\n{$b}\r\n0\r\n\r\n");
            }
            else if (str_contains($req, 'POST /h1-src-301-refused ')) {
               @socket_write($Peer, "HTTP/1.1 301 Moved Permanently\r\nLocation: http://127.0.0.1:{$portB}/xorigin\r\nContent-Length: 4\r\nConnection: close\r\n\r\n");
               $dl = microtime(true) + 0.15;
               while (microtime(true) < $dl) {
                  $rp = [$Peer];
                  $wp = null;
                  $ep = null;
                  if (@socket_select($rp, $wp, $ep, 0, 20_000) > 0) {
                     $d = @socket_read($Peer, 65536);
                     if ($d === '' || $d === false) {
                        break;
                     }
                  }
               }
               @socket_write($Peer, 'skip');
            }
            else if (str_contains($req, 'POST /h1-src-301-redir ')) {
               @socket_write($Peer, "HTTP/1.1 301 Moved Permanently\r\nLocation: /final\r\nContent-Length: 4\r\nConnection: close\r\n\r\n");
               $dl = microtime(true) + 0.12;
               while (microtime(true) < $dl) {
                  $rp = [$Peer];
                  $wp = null;
                  $ep = null;
                  if (@socket_select($rp, $wp, $ep, 0, 20_000) > 0) {
                     $d = @socket_read($Peer, 65536);
                     if ($d === '' || $d === false) {
                        break;
                     }
                  }
               }
               @socket_write($Peer, 'skip');
            }
            else if (str_contains($req, 'POST /early-413-cl ')) {
               @socket_write($Peer, "HTTP/1.1 413 Payload Too Large\r\nContent-Length: 7\r\nConnection: close\r\n\r\ntoo-big");
            }
            else if (str_contains($req, 'GET /retry503 ')) {
               $hits['retry503']++;
               if ($hits['retry503'] === 1) {
                  @socket_write($Peer, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 10\r\nConnection: close\r\n\r\nretry-body");
               }
               else {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\nConnection: close\r\n\r\nok-body");
               }
            }
            else if (str_contains($req, 'POST /retry-read-src ')) {
               $hits['retryReadSrc']++;
               while (str_contains($req, "0\r\n\r\n") === false) {
                  $c = @socket_read($Peer, 4096);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $req .= $c;
               }
               @socket_write($Peer, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else if (str_contains($req, 'GET /drop ')) {
               $hits['drop']++;
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nfirst\r\n");
            }
            else if (str_contains($req, 'GET /stats ')) {
               $b = "{$hits['drop']}:{$hits['foreignOnA']}:{$hits['smuggled303']}:{$hits['retryReadSrc']}";
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($b) . "\r\nConnection: close\r\n\r\n{$b}");
            }
            else if (str_contains($req, 'POST /redir307 ')) {
               while (str_contains($req, "0\r\n\r\n") === false) {
                  $c = @socket_read($Peer, 4096);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $req .= $c;
               }
               @socket_write($Peer, "HTTP/1.1 307 Temporary Redirect\r\nLocation: /final\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else {
               @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
            }
            @socket_close($Peer);
         }
         @socket_close($L);
         exit(0);
      }
      socket_close($L);

      try {
         // @ 1a. Embedded Fiber: $Sink and $Source suspending via Fiber::suspend(new Delay(0.32)) > 0.18s idleTimeout
         //       while host reactor actively ticks MUST NOT timeout (catches any pause() deletion!)
         $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $Event = $Host->Event;
         $Emb = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Emb->react($Event);
         $Emb->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $Emb->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $Emb->timeout = 5;

         $idleGot = '';
         $RIdleOk = null;
         $RIdleSrcOk = null;
         $RIdleFail = null;
         $stallGot = '';
         $stallWall = 0.0;
         $bpGotA = 0;
         $RBpA = null;
         $RBpB = null;
         $eofRaceCaught = false;
         $eofRaceTrailersInSink = ['not-checked' => '1'];
         $REofRace = null;

         $Fiber = new Fiber(static function () use (
            $Emb, $Event, &$idleGot, &$RIdleOk, &$RIdleSrcOk, &$RIdleFail, &$stallGot, &$stallWall,
            &$bpGotA, &$RBpA, &$RBpB, &$eofRaceCaught, &$eofRaceTrailersInSink, &$REofRace
         ): void {
            Fiber::suspend();
            try {
               $Emb->idleTimeout = 0.18;
               $RIdleOk = $Emb->on(RequestEvents::Receive, static function (string $c) use (&$idleGot): void {
                  if ($idleGot === '') {
                     Fiber::suspend(new Delay(0.32)); // > 0.18s idleTimeout while reactor ticks!
                  }
                  $idleGot .= $c;
               })->request('GET', '/idle-ok');

               $srcStep = 0;
               $RIdleSrcOk = $Emb->on(RequestEvents::Send, static function () use (&$srcStep): null|string {
                  if ($srcStep === 0) {
                     $srcStep = 1;
                     Fiber::suspend(new Delay(0.32)); // > 0.18s idleTimeout while reactor ticks!
                     return 'abc';
                  }
                  return null;
               })->request('POST', '/idle-src-ok');

               // Backpressure on HTTP/1.1 pauses $idleTimeout: sibling B suspends 250 ms while A (idleTimeout 0.10s) hits 64 KiB pause
               $Emb->configure(new Configs(host: '127.0.0.1', port: $Emb->port ?? 80, pool: ['max' => 4], enableHTTP2: false));
               $Emb->batch();
               $Emb->idleTimeout = 1.0;
               $RBpB = $Emb->on(RequestEvents::Receive, static function (): void {
                  Fiber::suspend(new Delay(0.25));
               })->request('GET', '/bp-idle-b');
               $Emb->idleTimeout = 0.10;
               $RBpA = $Emb->on(RequestEvents::Receive, static function (string $c) use (&$bpGotA): void {
                  $bpGotA += strlen($c);
               })->request('GET', '/bp-idle-a');
               $Emb->idleTimeout = 0;
               $Emb->drain();

               // Wire EOF arriving while Receive is suspended on last chunk must NOT prematurely complete or mutate trailers mid-Receive
               try {
                  $Emb->on(RequestEvents::Receive, static function (string $c, Response $R) use (
                     &$eofRaceTrailersInSink, &$REofRace
                  ): never {
                     $REofRace = $R;
                     Fiber::suspend(new Delay(0.12));
                     $eofRaceTrailersInSink = $R->trailers;
                     throw new RuntimeException('eof-race-boom');
                  })->request('GET', '/eof-race');
               }
               catch (RuntimeException $E) {
                  $eofRaceCaught = $E->getMessage() === 'eof-race-boom';
               }

               $t0 = microtime(true);
               $Emb->idleTimeout = 0.18;
               $RIdleFail = $Emb->on(RequestEvents::Receive, static function (string $c) use (&$stallGot): void {
                  $stallGot .= $c;
               })->request('GET', '/idle-stall');
               $Emb->idleTimeout = 0;
               $stallWall = microtime(true) - $t0;
            }
            finally {
               $Emb->abort();
               $Event->destroy();
            }
         });
         $Fiber->start();
         $Event->schedule($Fiber);
         $Event->loop();

         yield assert(
            assertion: $RIdleOk?->code === 200
               && $idleGot === 'onetwo'
               && $RIdleSrcOk?->code === 200
               && $RIdleSrcOk->Body->raw === 'srcok'
               && $RBpA?->code === 200
               && $bpGotA === 204_800
               && $RBpB?->code === 200
               && $eofRaceCaught
               && $eofRaceTrailersInSink === []
               && $REofRace?->code === 0
               && $REofRace->status === 'Cancelled'
               && $RIdleFail?->code === 0
               && $RIdleFail->status === 'Timeout'
               && $stallGot === 'one'
               && $stallWall < 1.2,
            description: "idleTimeout pauses in suspended \$Sink/\$Source and H1 backpressure, EOF-during-suspended-\$Sink stays cancellable, and truly idle peer fails (wall={$stallWall}s)"
         );

         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Client->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $Client->timeout = 5;

         // @ 1c. Throwing Receive and throwing Send cancel cleanly and next call works
         $sinkThrew = false;
         try {
            $Client->on(RequestEvents::Receive, static function (): never {
               throw new RuntimeException('sink-boom');
            })->request('GET', '/throw-sink');
         }
         catch (RuntimeException $E) {
            $sinkThrew = $E->getMessage() === 'sink-boom';
         }
         $RAfterSinkThrow = $Client->request('GET', '/ok');

         $sourceThrew = false;
         try {
            $Client->on(RequestEvents::Send, static function (): never {
               throw new RuntimeException('source-boom');
            })->request('POST', '/throw-source');
         }
         catch (RuntimeException $E) {
            $sourceThrew = $E->getMessage() === 'source-boom';
         }
         $RAfterSourceThrow = $Client->request('GET', '/ok');

         yield assert(
            assertion: $sinkThrew
               && $RAfterSinkThrow->code === 200
               && $RAfterSinkThrow->Body->raw === 'ok'
               && $sourceThrew
               && $RAfterSourceThrow->code === 200
               && $RAfterSourceThrow->Body->raw === 'ok',
            description: 'HTTP/1.1 throwing Receive and throwing Send cancel cleanly and keep the client usable'
         );

         // @ 1d. Re-entrancy guard blocks request(), on(), forget(), batch(), drain(), abort() BEFORE mutating/dispatching (SEC-2 / C2-2)
         $blocked = ['req' => false, 'on' => false, 'forget' => false, 'batch' => false, 'drain' => false, 'abort' => false, 'src' => false];
         $hijacked = false;
         $Client->on(RequestEvents::Receive, static function () use ($Client, &$blocked, &$hijacked): void {
            try {
               $Client->request('GET', '/reentrant-probe');
            }
            catch (LogicException) {
               $blocked['req'] = true;
            }
            try {
               $Client->on(RequestEvents::Receive, static function () use (&$hijacked): void {
                  $hijacked = true;
               })->request('GET', '/reentrant-probe');
            }
            catch (LogicException) {
               $blocked['on'] = true;
            }
            try {
               $Client->forget();
            }
            catch (LogicException) {
               $blocked['forget'] = true;
            }
            try {
               $Client->batch();
            }
            catch (LogicException) {
               $blocked['batch'] = true;
            }
            try {
               $Client->drain();
            }
            catch (LogicException) {
               $blocked['drain'] = true;
            }
            try {
               $Client->abort();
            }
            catch (LogicException) {
               $blocked['abort'] = true;
            }
         })->request('GET', '/ok');
         $RAfterReentOn = $Client->request('GET', '/ok');
         $doneSrc = false;
         $Client->on(RequestEvents::Send, static function () use ($Client, &$blocked, &$doneSrc): null|string {
            if ($doneSrc) {
               return null;
            }
            $doneSrc = true;
            try {
               $Client->request('GET', '/reentrant-probe');
            }
            catch (LogicException) {
               $blocked['src'] = true;
            }
            return 'x';
         })->request('POST', '/ok');
         $RHits = $Client->request('GET', '/reentrant-hits');

         yield assert(
            assertion: $blocked['req']
               && $blocked['on']
               && $blocked['forget']
               && $blocked['batch']
               && $blocked['drain']
               && $blocked['abort']
               && $blocked['src']
               && $hijacked === false
               && $RAfterReentOn->code === 200
               && $RAfterReentOn->Body->raw === 'ok'
               && $RHits->Body->raw === '0',
            description: 'Re-entrant calls (request/on/forget/batch/drain/abort) inside Receive or Send throw LogicException without leaking handlers or dispatching'
         );

         // @ 1e. Same-origin, close-delimited, cross-origin (+ cancel on target hop) redirects,
         //       early-401 pool isolation, mid-Send 303 non-smuggling, truncated cross-origin 303 no-retry,
         //       POST+Send 302->GET, retryOn, replay rules and argument validations
         $redirBody = '';
         $RRedir = $Client->on(RequestEvents::Receive, static function (string $c) use (&$redirBody): void {
            $redirBody .= $c;
         })->request('GET', '/redir');

         // Close-delimited 302 with Receive follows cleanly and keeps Body->raw === ''
         $closeDelimBody = '';
         $RCloseDelim = $Client->on(RequestEvents::Receive, static function (string $c) use (&$closeDelimBody): void {
            $closeDelimBody .= $c;
         })->request('GET', '/redir-close-delim');

         // Cross-origin 302 with Receive follows cleanly & strips Authorization
         $xBody = '';
         $RXOrigin = $Client->on(RequestEvents::Receive, static function (string $c) use (&$xBody): void {
            $xBody .= $c;
         })->request('GET', '/xredir', ['Authorization' => 'Bearer SECRET']);

         // Cross-origin 302 with cancel($R) inside Receive on the target hop
         $xCancelRet = null;
         $RXCancel = $Client->on(RequestEvents::Receive, static function (string $c, Response $R) use ($Client, &$xCancelRet): void {
            $xCancelRet = $Client->cancel($R);
         })->request('GET', '/xredir-cancel');

         // Early keep-alive 401 to unfinished Send with pool max=1: socket MUST close (never reused for queued /victim!)
         $ClientPool = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $ClientPool->configure(new Configs(host: '127.0.0.1', port: $port, pool: ['max' => 1], enableHTTP2: false));
         $ClientPool->timeout = 3;
         $earlyStep = 0;
         $ClientPool->batch();
         $R401 = $ClientPool->on(RequestEvents::Send, static function () use (&$earlyStep): null|string {
            if ($earlyStep === 0) {
               $earlyStep = 1;
               return 'SENSITIVE_PAYLOAD';
            }
            return ''; // Keep body unfinished when 401 keep-alive arrives!
         })->request('POST', '/early-401');
         $RVictim = $ClientPool->request('GET', '/victim');
         $ClientPool->drain();
         $RSlowB = $ClientPool->request('GET', '/slow-batch');
         $ClientPool->abort();

         // Same-origin keep-alive 303 mid-Send dials a fresh socket (no request smuggling onto POST socket)
         $midStep = 0;
         $RMid303 = $Client->on(RequestEvents::Send, static function () use (&$midStep): null|string {
            if ($midStep === 0) {
               $midStep = 1;
               return 'PART1';
            }
            return ''; // Keep body unfinished until 303 arrives!
         })->request('POST', '/mid-src-303');

         // POST + Send 302 -> GET drops Send and Transfer-Encoding
         $p302 = ['body'];
         $RPost302 = $Client->on(RequestEvents::Send, static function () use (&$p302): null|string {
            return array_shift($p302);
         })->request('POST', '/post-302');

         $Client->maxRetries = 2;
         $Client->retryDelay = 0.02;
         $Client->retryJitter = 0;
         $Client->retryOn = [503];

         // Truncated cross-origin 303 on POST + Receive MUST NOT retry as GET /foreign-on-a against Origin A
         $RTrunc303 = $Client->on(RequestEvents::Receive, static function (): void {})->request('POST', '/trunc-303', [], 'important');

         $retryBody = '';
         $RRetry = $Client->on(RequestEvents::Receive, static function (string $c) use (&$retryBody): void {
            $retryBody .= $c;
         })->request('GET', '/retry503');

         // retryOn 503 with already-read Send MUST NOT replay
         $rSrc = ['data'];
         $RRetryReadSrc = $Client->on(RequestEvents::Send, static function () use (&$rSrc): null|string {
            return array_shift($rSrc);
         })->request('POST', '/retry-read-src');

         // Truncated after first chunk delivered → MUST NOT retry
         $dropBody = '';
         $RDrop = $Client->on(RequestEvents::Receive, static function (string $c) use (&$dropBody): void {
            $dropBody .= $c;
         })->request('GET', '/drop');

         // 307 on POST after Send was already read → stays 307, never replayed
         $srcParts = ['abc'];
         $R307 = $Client->on(RequestEvents::Send, static function () use (&$srcParts): null|string {
            return array_shift($srcParts);
         })->request('POST', '/redir307');

         $Client->maxRetries = 0;
         $RStats = $Client->request('GET', '/stats');

         // R4-B2 + T5-3: H1 discarding 302 / retryOn 503 with Receive MUST enforce maxResponseBytes on single-read CL, head-only CL fast-fail & chunked-extension bodies
         $Client->maxResponseBytes = 500;
         $RBig302Cl = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-302-cl');
         $RBig302ClHead = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-302-cl-head');
         $RBig302Ext = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-302-ext');
         $Client->maxRetries = 1;
         $RBig503Cl = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-503-cl');
         $Client->maxRetries = 0;
         $Client->maxResponseBytes = 10_485_760;

         // R5-B3: H1 Send-only (no Receive) screens early 301 head immediately (stops upload on refused & followed redirects!)
         $ClientPin = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $ClientPin->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $ClientPin->timeout = 3;
         $ClientPin->pin();
         $h1RefusedCalls = 0;
         $RH1Src301Refused = $ClientPin->on(RequestEvents::Send, static function () use (&$h1RefusedCalls): null|string {
            if ($h1RefusedCalls >= 10) {
               return null;
            }
            $h1RefusedCalls++;
            return str_repeat('S', 65_536);
         })->request('POST', '/h1-src-301-refused');
         $ClientPin->abort();
         $h1RedirCalls = 0;
         $RH1Src301Redir = $Client->on(RequestEvents::Send, static function () use (&$h1RedirCalls): null|string {
            if ($h1RedirCalls >= 10) {
               return null;
            }
            $h1RedirCalls++;
            return str_repeat('S', 65_536);
         })->request('POST', '/h1-src-301-redir');

         // R6-B1: batch-mode cross-origin/closing 302 MUST invoke $Client->Redirection strictly once per hop (Receive AND Send-only)
         $ClientRedir = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $ClientRedir->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $ClientRedir->timeout = 3;
         $h1BatchSinkCalls = 0;
         $ClientRedir->Redirection = static function () use (&$h1BatchSinkCalls): bool {
            return (++$h1BatchSinkCalls) === 1;
         };
         $ClientRedir->batch();
         $RH1BatchSink302 = $ClientRedir->on(RequestEvents::Receive, static function (): void {})->request('GET', '/xredir');
         $ClientRedir->drain();
         $h1BatchSrcCalls = 0;
         $ClientRedir->Redirection = static function () use (&$h1BatchSrcCalls): bool {
            return (++$h1BatchSrcCalls) === 1;
         };
         $ClientRedir->batch();
         $RH1BatchSrc302 = $ClientRedir->on(RequestEvents::Send, static fn (): string => '')->request('POST', '/h1-src-301-refused');
         $ClientRedir->drain();
         $ClientRedir->abort();

         // R5-B2 (C5-1 on H1): suspended Send returning null after early 413 response with declared Content-Length MUST NOT throw!
         $Host413 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $Event413 = $Host413->Event;
         $Emb413 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Emb413->react($Event413);
         $Emb413->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $Emb413->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $Emb413->timeout = 3;
         $REarly413H1 = null;
         $early413H1Body = '';
         $Fiber413 = new Fiber(static function () use ($Emb413, $Event413, &$REarly413H1, &$early413H1Body): void {
            Fiber::suspend();
            try {
               $REarly413H1 = $Emb413
                  ->on(RequestEvents::Receive, static function (string $c) use (&$early413H1Body): void {
                     $early413H1Body .= $c;
                  })
                  ->on(RequestEvents::Send, static function (): null {
                     Fiber::suspend(new Delay(0.08));
                     return null;
                  })
                  ->request('POST', '/early-413-cl', ['Content-Length' => '100']);
            }
            finally {
               $Emb413->abort();
               $Event413->destroy();
            }
         });
         $Fiber413->start();
         $Event413->schedule($Fiber413);
         $Event413->loop();

         // Argument & API contract validations (body+Send, Generator+Send, idleTimeout hook, key guards, event-driven exclusions)
         $badBoth = false;
         try {
            $Client->on(RequestEvents::Send, static fn (): null => null)->request('POST', '/ok', [], 'body');
         }
         catch (InvalidArgumentException) {
            $badBoth = true;
         }
         $badGenBoth = false;
         try {
            $Client->on(RequestEvents::Send, static fn (): null => null)->request('POST', '/ok', [], (static function (): Generator {
               yield 'x';
            })());
         }
         catch (InvalidArgumentException) {
            $badGenBoth = true;
         }
         $badEmptyKey = false;
         try {
            $Client->on(RequestEvents::Receive, static function (): void {}, key: '');
         }
         catch (InvalidArgumentException) {
            $badEmptyKey = true;
         }
         $badUnknownKey = false;
         try {
            $Client->request('GET', '/ok', key: 'missing');
         }
         catch (InvalidArgumentException) {
            $badUnknownKey = true;
         }
         $badClientKey = false;
         try {
            $Client->on(Events::ResponseReceive, static function (): void {}, key: 'bad');
         }
         catch (InvalidArgumentException) {
            $badClientKey = true;
         }
         $badMixOrder = false;
         $Mix = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $secretToken = 'BEARER_SECRET_D34_TOKEN';
         $Mix->on(RequestEvents::Receive, static function () use ($secretToken): void {
            $_ = $secretToken;
         }, key: 'k');
         $Mix->on(RequestEvents::Receive, static function () use ($secretToken): void {
            $_ = $secretToken;
         });
         // SEC-6: #[Secret] masks $nextStream and $streamHandlers in Redactable debug dumps
         ob_start();
         var_dump($Mix);
         $dumpStr = (string) ob_get_clean();
         $secretRedactedOk = str_contains($dumpStr, $secretToken) === false;
         try {
            $Mix->on(Events::ResponseReceive, static function (): void {});
         }
         catch (LogicException) {
            $badMixOrder = true;
         }
         // M2 / M6 / M7: no-arg forget() clears only one-shot; selective forget() prunes empty bucket; invalid forget() args throw
         $Mix->forget();
         $forgetInvalidEventThrew = false;
         try {
            $Mix->forget(Events::ResponseReceive);
         }
         catch (InvalidArgumentException) {
            $forgetInvalidEventThrew = true;
         }
         $forgetEmptyKeyThrew = false;
         try {
            $Mix->forget(key: '');
         }
         catch (InvalidArgumentException) {
            $forgetEmptyKeyThrew = true;
         }
         $Mix->forget(RequestEvents::Receive, key: 'k');
         // Empty bucket pruned -> switching to event-driven now succeeds (M6)
         $Mix->on(Events::ResponseReceive, static function (): void {});
         $pruneThenEventOk = true;

         // M14 / M15b: standalone abort()/dispose() clears pending one-shot $nextStream while keeping named $streamHandlers
         $DispStandalone = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $DispStandalone->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $oneShotCalledAfterAbort = false;
         $keyedCalledAfterAbort = false;
         $DispStandalone->on(RequestEvents::Receive, static function () use (&$oneShotCalledAfterAbort): void {
            $oneShotCalledAfterAbort = true;
         });
         $DispStandalone->on(RequestEvents::Receive, static function () use (&$keyedCalledAfterAbort): void {
            $keyedCalledAfterAbort = true;
         }, key: 'stay');
         $DispStandalone->abort();
         $RAfterStandaloneAbort1 = $DispStandalone->request('GET', '/ok');
         $RAfterStandaloneAbort2 = $DispStandalone->request('GET', '/ok', key: 'stay');
         $DispStandalone->abort();
         $standaloneDisposeOk = $oneShotCalledAfterAbort === false
            && $RAfterStandaloneAbort1->Body->raw === 'ok'
            && $keyedCalledAfterAbort === true
            && $RAfterStandaloneAbort2->code === 200;

         // M15a & C2-8: embedded dispose() clears BOTH $nextStream and $streamHandlers; adopted-reactor on(Events::*) throws LogicException consistently twice
         $HostDisp = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $EmbDisp = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $EmbDisp->react($HostDisp->Event);
         $EmbDisp->on(RequestEvents::Receive, static function (): void {}, key: 'ephemeral');
         $EmbDisp->dispose();
         $embClearedKey = false;
         try {
            $EmbDisp->request('GET', '/ok', key: 'ephemeral');
         }
         catch (InvalidArgumentException) {
            $embClearedKey = true;
         }
         $adoptedEv1 = false;
         $adoptedEv2 = false;
         try {
            $EmbDisp->on(Events::ResponseReceive, static function (): void {});
         }
         catch (LogicException) {
            $adoptedEv1 = true;
         }
         try {
            $EmbDisp->on(Events::ResponseReceive, static function (): void {});
         }
         catch (LogicException) {
            $adoptedEv2 = true;
         }
         $HostDisp->Event->destroy();

         // SEC-7 / C2-2(2): on(Events::*) blocked while batching or $idleTimeout > 0
         $BatchMix = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $BatchMix->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $BatchMix->batch();
         $badMixBatch = false;
         try {
            $BatchMix->on(Events::ResponseReceive, static function (): void {});
         }
         catch (LogicException) {
            $badMixBatch = true;
         }
         $BatchMix->abort();
         $IdleMix = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $IdleMix->idleTimeout = 0.5;
         $badMixIdle = false;
         try {
            $IdleMix->on(Events::ResponseReceive, static function (): void {});
         }
         catch (LogicException) {
            $badMixIdle = true;
         }

         // C2-4: Buffered batch() where one leg hits $idleTimeout MUST NOT prematurely exit drain() leaving sibling incomplete
         $c24Srv = @stream_socket_server('tcp://127.0.0.1:0', $ec24, $es24);
         $c24Port = $c24Srv !== false ? (int) explode(':', (string) stream_socket_get_name($c24Srv, false))[1] : 0;
         $c24Pid = $c24Srv !== false ? pcntl_fork() : -1;
         if ($c24Pid === 0 && $c24Srv !== false) {
            stream_set_blocking($c24Srv, false);
            $peers = [];
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
               $c = @stream_socket_accept($c24Srv, 0);
               if ($c !== false) {
                  stream_set_blocking($c, false);
                  $peers[] = ['s' => $c, 'buf' => '', 'stage' => 0, 'at' => 0.0];
               }
               foreach ($peers as $idx => &$p) {
                  if ($p['stage'] === 0) {
                     $d = @fread($p['s'], 4096);
                     if ($d !== false && $d !== '') {
                        $p['buf'] .= $d;
                     }
                     if (str_contains($p['buf'], "\r\n\r\n")) {
                        if (str_contains($p['buf'], 'GET /stall ')) {
                           @fwrite($p['s'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3\r\none\r\n");
                           $p['stage'] = 9;
                        }
                        else {
                           @fwrite($p['s'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nhello\r\n");
                           $p['stage'] = 1;
                           $p['at'] = microtime(true) + 0.22;
                        }
                     }
                  }
                  else if ($p['stage'] === 1 && microtime(true) >= $p['at']) {
                     @fwrite($p['s'], "6\r\n world\r\n0\r\n\r\n");
                     @fclose($p['s']);
                     $p['stage'] = 2;
                  }
               }
               unset($p);
               usleep(5_000);
            }
            @fclose($c24Srv);
            exit(0);
         }
         if ($c24Srv !== false) {
            @fclose($c24Srv);
         }
         $c24Ok = false;
         if ($c24Pid > 0) {
            try {
               $C24 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               $C24->configure(new Configs(host: '127.0.0.1', port: $c24Port, pool: ['max' => 4], enableHTTP2: false));
               $C24->timeout = 3;
               $C24->batch();
               $C24->idleTimeout = 0.08;
               $RC24Stall = $C24->request('GET', '/stall');
               $C24->idleTimeout = 0;
               $RC24Slow = $C24->request('GET', '/slow');
               $C24->drain();
               $C24->abort();
               $c24Ok = $RC24Stall->code === 0
                  && $RC24Stall->status === 'Timeout'
                  && $RC24Slow->code === 200
                  && $RC24Slow->Body->raw === 'hello world';
            }
            finally {
               posix_kill($c24Pid, SIGKILL);
               pcntl_waitpid($c24Pid, $c24St);
            }
         }
         $badIdle = false;
         try {
            $Client->idleTimeout = -1.0;
         }
         catch (InvalidArgumentException) {
            $badIdle = true;
         }
         $badIdleNan = false;
         try {
            $Client->idleTimeout = NAN;
         }
         catch (InvalidArgumentException) {
            $badIdleNan = true;
         }
         $badIdleInf = false;
         try {
            $Client->idleTimeout = INF;
         }
         catch (InvalidArgumentException) {
            $badIdleInf = true;
         }
         // idleTimeout: 0 means disabled (must succeed normally without timing out!)
         $Client->idleTimeout = 0;
         $RIdleZero = $Client->request('GET', '/ok');
         $Ev = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Ev->on(Events::ResponseReceive, static function (): void {});
         $badEvSink = false;
         try {
            $Ev->on(RequestEvents::Receive, static function (): void {});
         }
         catch (LogicException) {
            $badEvSink = true;
         }
         $badEvSrc = false;
         try {
            $Ev->on(RequestEvents::Send, static fn (): null => null);
         }
         catch (LogicException) {
            $badEvSrc = true;
         }
         $badEvGen = false;
         try {
            $Ev->request('POST', '/ok', [], (static function (): Generator {
               yield 'x';
            })());
         }
         catch (LogicException) {
            $badEvGen = true;
         }
         $badEvIdle = false;
         $Ev->idleTimeout = 0.5;
         try {
            $Ev->request('GET', '/ok');
         }
         catch (LogicException) {
            $badEvIdle = true;
         }
         $Client->abort();

         yield assert(
            assertion: $RRedir->code === 200
               && $redirBody === 'real-body'
               && $RCloseDelim->code === 200
               && $closeDelimBody === 'real-body'
               && $RCloseDelim->Body->raw === ''
               && $RXOrigin->code === 200
               && $xBody === 'xorigin-ok'
               && $xCancelRet === true
               && $RXCancel->code === 0
               && $RXCancel->status === 'Cancelled'
               && $R401->code === 401
               && $RSlowB->code === 200
               && $RVictim->code === 200
               && $RVictim->Body->raw === 'VICTIM'
               && $RMid303->code === 200
               && $RMid303->Body->raw === 'CLEAN'
               && $RPost302->code === 200
               && $RPost302->Body->raw === 'CLEAN'
               && $RTrunc303->code === 0
               && $RRetry->code === 200
               && $retryBody === 'ok-body'
               && $RRetryReadSrc->code === 503
               && $RDrop->code === 0
               && $dropBody === 'first'
               && $R307->code === 307
               && $RStats->Body->raw === '1:0:0:1'
               && $RBig302Cl->code === 0
               && $RBig302Cl->status === 'Response Too Large'
               && $RBig302ClHead->code === 0
               && $RBig302ClHead->status === 'Response Too Large'
               && $RBig302Ext->code === 0
               && $RBig302Ext->status === 'Response Too Large'
               && $RBig503Cl->code === 0
               && $RBig503Cl->status === 'Response Too Large'
               && $RH1Src301Refused->code === 0
               && $RH1Src301Refused->status === 'Redirect Refused'
               && $h1RefusedCalls <= 4
               && $RH1Src301Redir->code === 200
               && $RH1Src301Redir->Body->raw === 'real-body'
               && $h1RedirCalls <= 4
               && $RH1BatchSink302->code === 302
               && $h1BatchSinkCalls === 1
               && $RH1BatchSrc302->code === 301
               && $h1BatchSrcCalls === 1
               && $REarly413H1?->code === 413
               && $early413H1Body === 'too-big'
               && $badBoth
               && $badGenBoth
               && $badEmptyKey
               && $badUnknownKey
               && $badClientKey
               && $badMixOrder
               && $secretRedactedOk
               && $forgetInvalidEventThrew
               && $forgetEmptyKeyThrew
               && $pruneThenEventOk
               && $standaloneDisposeOk
               && $embClearedKey
               && $adoptedEv1
               && $adoptedEv2
               && $badMixBatch
               && $badMixIdle
               && $c24Ok
               && $badIdle
               && $badIdleNan
               && $badIdleInf
               && $RIdleZero->code === 200
               && $badEvSink
               && $badEvSrc
               && $badEvGen
               && $badEvIdle,
            description: "Redirects (same/close-delim/cross-origin/cancel), pool isolation, mid-Source 303, truncated 303, retryOn, replay and validations pass (stats={$RStats->Body->raw})"
         );
      }
      finally {
         posix_kill($pid, SIGKILL);
         pcntl_waitpid($pid, $st);
         posix_kill($pidB, SIGKILL);
         pcntl_waitpid($pidB, $stB);
      }

      // # 2. HTTP/2 throwing $Sink/$Source, H2 302 / retryOn (503) $Sink discarding,
      //      AND $Source never polled while $Stream->discarding === true (307 & 503 with initial window 0)
      $L2 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L2, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L2, '127.0.0.1', 0);
      socket_listen($L2, 8);
      socket_getsockname($L2, $addr2, $port2);
      $pid2 = pcntl_fork();
      if ($pid2 === 0) {
         $srvDeadline = microtime(true) + 15.0;
         $conns = 0;
         while (microtime(true) < $srvDeadline && $conns < 5) {
            $rL = [$L2];
            $wL = null;
            $eL = null;
            if (@socket_select($rL, $wL, $eL, 0, 50000) <= 0) {
               continue;
            }
            $Peer = @socket_accept($L2);
            if ($Peer === false) {
               continue;
            }
            $conns++;
            socket_set_nonblock($Peer);
            @socket_set_option($Peer, SOL_TCP, 1, 1); // TCP_NODELAY so /h2-eof-race trailers never coalesce with DATA!
            $SrvSet = new Settings;
            // Conn #5 advertises initial window 0 so $Source stays unread at HEADERS!
            if ($conns === 5) {
               $SrvSet->window = 0;
            }
            @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $SrvSet->pack()));
            $buf = '';
            $preface = false;
            $HPACK = new HPACK;
            $h2RetryHits = 0;
            $h2503SrcHits = 0;
            $src307Body = '';
            $leaked302 = '';
            $dstBodies = [];
            $delayedEnds = [];
            $delayedTrailers = [];
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline) {
               foreach ($delayedEnds as $k => $ev) {
                  if (microtime(true) >= $ev['at']) {
                     @socket_write($Peer, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $ev['sid'], $ev['body']));
                     unset($delayedEnds[$k]);
                  }
               }
               foreach ($delayedTrailers as $k => $ev) {
                  if (microtime(true) >= $ev['at']) {
                     @socket_write($Peer, Frame::pack(
                        HTTP2::FRAME_HEADERS,
                        HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                        $ev['sid'],
                        HPACK::encode($ev['fields'])
                     ));
                     unset($delayedTrailers[$k]);
                  }
               }
               $r = [$Peer];
               $w = null;
               $e = null;
               if (@socket_select($r, $w, $e, 0, 10000) > 0) {
                  $c = @socket_read($Peer, 65536);
                  if ($c === '' || $c === false) {
                     break;
                  }
                  $buf .= $c;
               }
               if ($preface === false) {
                  if (strlen($buf) < 24) {
                     continue;
                  }
                  $buf = substr($buf, 24);
                  $preface = true;
               }
               while (strlen($buf) >= 9) {
                  $h = unpack('Nword/Cflags/Nstream', $buf);
                  $size = $h['word'] >> 8;
                  $type = $h['word'] & 0xff;
                  $flags = $h['flags'];
                  $sid = $h['stream'] & 0x7fffffff;
                  if (strlen($buf) < 9 + $size) {
                     break;
                  }
                  $payload = substr($buf, 9, $size);
                  $buf = substr($buf, 9 + $size);

                  if ($type === HTTP2::FRAME_SETTINGS && ($flags & HTTP2::FLAG_ACK) === 0) {
                     @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
                  }
                  else if ($type === HTTP2::FRAME_HEADERS) {
                     $fields = $HPACK->decode($payload, 65536) ?? [];
                     $path = '';
                     foreach ($fields as [$k, $v]) {
                        if ($k === ':path') {
                           $path = $v;
                        }
                     }
                     if ($path === '/throw') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'chunk1')
                        );
                     }
                     else if ($path === '/throw-src') {
                        // Hold open until client cancels via RST_STREAM(CANCEL)
                     }
                     else if ($path === '/h2-eof-race') {
                        // Send HEADERS + DATA, then trailing HEADERS(END_STREAM) 50 ms later while embedded $Sink is suspended
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'hello')
                        );
                        $delayedTrailers[] = ['sid' => $sid, 'at' => microtime(true) + 0.05, 'fields' => [['x-end', 'late']]];
                     }
                     else if ($path === '/h2-early-413') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '413']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'too-big')
                        );
                     }
                     else if ($path === '/h2-early-302') {
                        // Send 302 HEADERS (no END_STREAM) immediately while client $Source is suspended; capture any leaked DATA!
                        $leaked302 = '';
                        $dstBodies[$sid] = ['kind' => 'leak302', 'buf' => ''];
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-leak-check']]))
                        );
                        $delayedEnds[] = ['sid' => $sid, 'at' => microtime(true) + 0.12, 'body' => 'skip'];
                     }
                     else if ($path === '/h2-leak-check') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, "leaked={$leaked302}")
                        );
                     }
                     else if ($path === '/h2-instant-302') {
                        // Complete 302 -> /h2-final immediately while client $Source is suspended
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-final']]))
                        );
                     }
                     else if ($path === '/h2-instant-302-stall') {
                        // Complete 302 -> /h2-stall-forever immediately while client $Source is suspended (pins verify() $idleTimer === 0 guard!)
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-stall-forever']]))
                        );
                     }
                     else if ($path === '/h2-stall-forever') {
                        // Stay silent so Hop 2's idle timer expires without being extended by Hop 1's late $Source resume
                     }
                     else if ($path === '/h2-early-302-stall') {
                        // Send 302 HEADERS (no END_STREAM) while client $Source is suspended, then stay silent (pins verify() idle re-arm!)
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-final']]))
                        );
                     }
                     else if ($path === '/h2-xredir') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', "http://127.0.0.1:{$portB}/xorigin"]]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'xskip')
                        );
                     }
                     else if ($path === '/h2-big-302') {
                        // Discarding 302 whose 1,600B body crosses maxResponseBytes=1000 on final DATA(END_STREAM) (pins R3-B5!)
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-final']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('R', 800))
                        );
                        $delayedEnds[] = ['sid' => $sid, 'at' => microtime(true) + 0.02, 'body' => str_repeat('R', 800)];
                     }
                     else if ($path === '/h2-redir') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', '/h2-final']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'h2-redir-skip')
                        );
                     }
                     else if ($path === '/h2-final') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'h2-final-body')
                        );
                     }
                     else if ($path === '/h2-retry') {
                        $h2RetryHits++;
                        if ($h2RetryHits === 1) {
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '503']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'h2-503-skip')
                           );
                        }
                        else {
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'h2-200-ok')
                           );
                        }
                     }
                     else if ($path === '/h2-307-src' || $path === '/h2-307-src-only') {
                        // Send 307 HEADERS (no END_STREAM) + WINDOW_UPDATE(65535); client MUST NOT poll $Source while discarding!
                        $src307Body = '';
                        $dstBodies[$sid] = ['kind' => 'src307', 'buf' => ''];
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '307'], ['location', '/h2-307-dst']]))
                           . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', 65_535))
                        );
                        $delayedEnds[] = ['sid' => $sid, 'at' => microtime(true) + 0.04, 'body' => 'skip307'];
                     }
                     else if ($path === '/h2-307-dst') {
                        $dstBodies[$sid] = ['kind' => 'dst307', 'buf' => ''];
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', 65_535)));
                     }
                     else if ($path === '/h2-503-src' || $path === '/h2-503-src-only') {
                        $h2503SrcHits++;
                        if (($h2503SrcHits % 2) === 1) {
                           $dstBodies[$sid] = ['kind' => 'src503', 'buf' => ''];
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '503']]))
                              . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', 65_535))
                           );
                           $delayedEnds[] = ['sid' => $sid, 'at' => microtime(true) + 0.04, 'body' => 'busy503'];
                        }
                        else {
                           $dstBodies[$sid] = ['kind' => 'ok503', 'buf' => ''];
                           @socket_write($Peer, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', 65_535)));
                        }
                     }
                     else {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, "ok:{$sid}")
                        );
                     }
                  }
                  else if ($type === HTTP2::FRAME_DATA && isSet($dstBodies[$sid])) {
                     $dstBodies[$sid]['buf'] .= $payload;
                     if ($dstBodies[$sid]['kind'] === 'src307') {
                        $src307Body .= $payload;
                     }
                     else if ($dstBodies[$sid]['kind'] === 'leak302') {
                        $leaked302 .= $payload;
                     }
                     if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                        if ($dstBodies[$sid]['kind'] === 'dst307') {
                           $resp = "s1={$src307Body}|s2={$dstBodies[$sid]['buf']}";
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $resp)
                           );
                        }
                        else if ($dstBodies[$sid]['kind'] === 'ok503') {
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $dstBodies[$sid]['buf'])
                           );
                        }
                        unset($dstBodies[$sid]);
                     }
                  }
               }
            }
            @socket_close($Peer);
         }
         @socket_close($L2);
         exit(0);
      }
      socket_close($L2);

      try {
         $H2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H2->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $H2->timeout = 5;
         $h2Threw = false;
         try {
            $H2->on(RequestEvents::Receive, static function (): never {
               throw new RuntimeException('h2-sink-boom');
            })->request('GET', '/throw');
         }
         catch (RuntimeException $E) {
            $h2Threw = $E->getMessage() === 'h2-sink-boom';
         }

         $h2SrcThrew = false;
         try {
            $H2->on(RequestEvents::Send, static function (): never {
               throw new RuntimeException('h2-src-boom');
            })->request('POST', '/throw-src');
         }
         catch (RuntimeException $E) {
            $h2SrcThrew = $E->getMessage() === 'h2-src-boom';
         }

         $h2RedirGot = '';
         $RH2Redir = $H2->on(RequestEvents::Receive, static function (string $c) use (&$h2RedirGot): void {
            $h2RedirGot .= $c;
         })->request('GET', '/h2-redir');

         $H2->maxRetries = 2;
         $H2->retryDelay = 0.02;
         $H2->retryJitter = 0;
         $H2->retryOn = [503];
         $h2RetryGot = '';
         $RH2Retry = $H2->on(RequestEvents::Receive, static function (string $c) use (&$h2RetryGot): void {
            $h2RetryGot .= $c;
         })->request('GET', '/h2-retry');

         $RH2After = $H2->request('GET', '/ok');
         $h2PoolCount = $H2->Pool->created;

         // R3-B5: discarding 302 body exceeding maxResponseBytes on final DATA(END_STREAM) MUST fail with 'Response Too Large'
         $H2->maxRetries = 0;
         $H2->maxResponseBytes = 1_000;
         $h2Big302Got = '';
         $RH2Big302 = $H2->on(RequestEvents::Receive, static function (string $c) use (&$h2Big302Got): void {
            $h2Big302Got .= $c;
         })->request('GET', '/h2-big-302');
         $H2->maxResponseBytes = 10_485_760;
         $H2->abort();

         // T3-5 (R2-B7 on H2): trailing HEADERS(END_STREAM) arriving while embedded Receive is suspended on final chunk
         $HostH2 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $EventH2 = $HostH2->Event;
         $EmbH2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $EmbH2->react($EventH2);
         $EmbH2->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $EmbH2->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $EmbH2->timeout = 5;
         $h2EofRaceCaught = false;
         $h2EofRaceTrailers = null;
         $RH2EofRace = null;
         $FiberH2 = new Fiber(static function () use (
            $EmbH2, $EventH2, &$h2EofRaceCaught, &$h2EofRaceTrailers, &$RH2EofRace
         ): void {
            Fiber::suspend();
            try {
               try {
                  $EmbH2->on(RequestEvents::Receive, static function (string $c, Response $R) use (
                     &$h2EofRaceTrailers, &$RH2EofRace
                  ): never {
                     $RH2EofRace = $R;
                     Fiber::suspend(new Delay(0.12));
                     $h2EofRaceTrailers = $R->trailers;
                     throw new RuntimeException('h2-eof-boom');
                  })->request('GET', '/h2-eof-race');
               }
               catch (RuntimeException $E) {
                  $h2EofRaceCaught = $E->getMessage() === 'h2-eof-boom';
               }
            }
            finally {
               $EmbH2->abort();
               $EventH2->destroy();
            }
         });
         $FiberH2->start();
         $EventH2->schedule($FiberH2);
         $EventH2->loop();

         // Conn #3 (R5-B2 / C5-1 on H2): suspended Send handles early 413, discarding 302 (zero leak!), and instant in-place 302!
         $HostC5 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $EventC5 = $HostC5->Event;
         $EmbC5 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $EmbC5->react($EventC5);
         $EmbC5->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $EmbC5->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $EmbC5->timeout = 5;
         $RH2Early413 = null;
         $h2Early413Body = '';
         $RH2Early302 = null;
         $RH2Early302Stall = null;
         $h2Early302StallWall = 99.0;
         $RH2Instant302 = null;
         $RH2Instant302Stall = null;
         $h2Instant302StallWall = 99.0;
         $FiberC5 = new Fiber(static function () use (
            $EmbC5, $EventC5, &$RH2Early413, &$h2Early413Body, &$RH2Early302, &$RH2Early302Stall, &$h2Early302StallWall, &$RH2Instant302, &$RH2Instant302Stall, &$h2Instant302StallWall
         ): void {
            Fiber::suspend();
            try {
               $RH2Early413 = $EmbC5
                  ->on(RequestEvents::Receive, static function (string $c) use (&$h2Early413Body): void {
                     $h2Early413Body .= $c;
                  })
                  ->on(RequestEvents::Send, static function (): null {
                     Fiber::suspend(new Delay(0.06));
                     return null;
                  })
                  ->request('POST', '/h2-early-413', ['Content-Length' => '100']);
               $early302Step = 0;
               $EmbC5->idleTimeout = 1.0;
               $RH2Early302 = $EmbC5
                  ->on(RequestEvents::Send, static function () use (&$early302Step): null|string {
                     if ($early302Step === 0) {
                        $early302Step = 1;
                        Fiber::suspend(new Delay(0.06));
                        return 'SECRET_POST_BODY';
                     }
                     return null;
                  })
                  ->request('POST', '/h2-early-302');
               $tStall0 = microtime(true);
               $EmbC5->idleTimeout = 0.15;
               $RH2Early302Stall = $EmbC5
                  ->on(RequestEvents::Send, static function (): null {
                     Fiber::suspend(new Delay(0.06));
                     return null;
                  })
                  ->request('POST', '/h2-early-302-stall');
               $h2Early302StallWall = microtime(true) - $tStall0;
               $EmbC5->idleTimeout = 1.0;
               $RH2Instant302 = $EmbC5
                  ->on(RequestEvents::Send, static function (): null {
                     Fiber::suspend(new Delay(0.06));
                     return null;
                  })
                  ->request('POST', '/h2-instant-302', ['Content-Length' => '100']);
               $tM23 = microtime(true);
               $EmbC5->idleTimeout = 0.25;
               $RH2Instant302Stall = $EmbC5
                  ->on(RequestEvents::Send, static function (): null {
                     Fiber::suspend(new Delay(0.18));
                     return null;
                  })
                  ->request('POST', '/h2-instant-302-stall');
               $EmbC5->idleTimeout = 0;
               $h2Instant302StallWall = microtime(true) - $tM23;
            }
            finally {
               $EmbC5->abort();
               $EventC5->destroy();
            }
         });
         $FiberC5->start();
         $EventC5->schedule($FiberC5);
         $EventC5->loop();

         // R6-B1 on HTTP/2: batch cross-origin 302 MUST invoke $Redirection strictly once per hop
         $H2->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $h2BatchSinkCalls = 0;
         $H2->Redirection = static function () use (&$h2BatchSinkCalls): bool {
            return (++$h2BatchSinkCalls) === 1;
         };
         $H2->batch();
         $RH2BatchSink302 = $H2->on(RequestEvents::Receive, static function (): void {})->request('GET', '/h2-xredir');
         $H2->drain();
         $H2->abort();

         // Conn #5 (initial window 0): Send MUST NOT be polled while discarding a 307 or retryOn 503!
         $H2W = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H2W->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $H2W->timeout = 5;
         $H2W->request('GET', '/ok'); // Settle SETTINGS(window=0)

         $src307Parts = ['PART1', 'PART2'];
         $h2307Got = '';
         $RH2307Src = $H2W
            ->on(RequestEvents::Receive, static function (string $c) use (&$h2307Got): void {
               $h2307Got .= $c;
            })
            ->on(RequestEvents::Send, static function () use (&$src307Parts): null|string {
               return array_shift($src307Parts);
            })
            ->request('POST', '/h2-307-src');

         $H2W->maxRetries = 1;
         $H2W->retryDelay = 0.02;
         $H2W->retryJitter = 0;
         $H2W->retryOn = [503];
         $src503Parts = ['RETRY-BODY'];
         $h2503Got = '';
         $RH2503Src = $H2W
            ->on(RequestEvents::Receive, static function (string $c) use (&$h2503Got): void {
               $h2503Got .= $c;
            })
            ->on(RequestEvents::Send, static function () use (&$src503Parts): null|string {
               return array_shift($src503Parts);
            })
            ->request('POST', '/h2-503-src');

         // R4-B3: HTTP/2 Send-only (no Receive) MUST ALSO screen 307 / retryOn 503 at head without polling Send!
         $src307Only = ['ONLY1', 'ONLY2'];
         $RH2307Only = $H2W
            ->on(RequestEvents::Send, static function () use (&$src307Only): null|string {
               return array_shift($src307Only);
            })
            ->request('POST', '/h2-307-src-only');
         $src503Only = ['ONLY-503'];
         $RH2503Only = $H2W
            ->on(RequestEvents::Send, static function () use (&$src503Only): null|string {
               return array_shift($src503Only);
            })
            ->request('POST', '/h2-503-src-only');
         $H2W->abort();

         yield assert(
            assertion: $h2Threw
               && $h2SrcThrew
               && $RH2Redir->code === 200
               && $h2RedirGot === 'h2-final-body'
               && $RH2Retry->code === 200
               && $h2RetryGot === 'h2-200-ok'
               && $RH2After->code === 200
               && $h2PoolCount === 1
               && $RH2Big302->code === 0
               && $RH2Big302->status === 'Response Too Large'
               && $h2Big302Got === ''
               && $h2EofRaceCaught
               && $h2EofRaceTrailers === []
               && $RH2EofRace?->code === 0
               && $RH2EofRace->status === 'Cancelled'
               && $RH2307Src->code === 200
               && $h2307Got === 's1=|s2=PART1PART2'
               && $RH2503Src->code === 200
               && $h2503Got === 'RETRY-BODY'
               && $RH2307Only->code === 200
               && $RH2307Only->Body->raw === 's1=|s2=ONLY1ONLY2'
               && $RH2503Only->code === 200
               && $RH2503Only->Body->raw === 'ONLY-503'
               && $RH2Early413?->code === 413
               && $h2Early413Body === 'too-big'
               && $RH2Early302?->code === 200
               && $RH2Early302->Body->raw === 'leaked='
               && $RH2Early302Stall?->code === 0
               && $RH2Early302Stall->status === 'Timeout'
               && $h2Early302StallWall < 0.8
               && $RH2Instant302?->code === 200
               && $RH2Instant302->Body->raw === 'h2-final-body'
               && $RH2Instant302Stall?->code === 0
               && $RH2Instant302Stall->status === 'Timeout'
               && $h2Instant302StallWall < 0.36
               && $RH2BatchSink302->code === 302
               && $h2BatchSinkCalls === 1,
            description: "HTTP/2 throwing \$Sink/\$Source, 302/503 discarding + maxResponseBytes ({$RH2Big302->status}), H2 EOF-during-suspended-\$Sink, suspended-\$Source early-413/302 transitions, and non-polling of \$Source (with & without \$Sink) all pass"
         );
      }
      finally {
         posix_kill($pid2, SIGKILL);
         pcntl_waitpid($pid2, $st2);
      }

      // # 3. Regression pins: R1-SC-1 (replay timer/completed across slow TLS dial on H1 & H2),
      //      R1-SC-2 (POST+$Source -> 303 -> GET -> 503 retryOn + network drop on H1 & H2),
      //      R1-SC-3 (HTTP/1.1 503 Invalid Response with retryOn + $Sink)
      // 3a. HTTP/1.1: R1-SC-2 & R1-SC-3
      $L3 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L3, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L3, '127.0.0.1', 0);
      socket_listen($L3, 16);
      socket_getsockname($L3, $addr3, $port3);
      $pid3 = pcntl_fork();
      if ($pid3 === 0) {
         $hits = ['r303' => 0, 'rdrop' => 0, 'r503ok' => 0];
         $dl = microtime(true) + 10.0;
         while (microtime(true) < $dl) {
            $r = [$L3];
            $w = null;
            $e = null;
            if (@socket_select($r, $w, $e, 0, 50000) <= 0) {
               continue;
            }
            $C = @socket_accept($L3);
            if ($C === false) {
               continue;
            }
            $req = '';
            while (strpos($req, "\r\n\r\n") === false) {
               $d = @socket_read($C, 4096);
               if ($d === false || $d === '') {
                  break;
               }
               $req .= $d;
            }
            if (str_contains($req, 'POST /r303-503 ')) {
               while (strpos($req, "0\r\n\r\n") === false) {
                  $d = @socket_read($C, 4096);
                  if ($d === false || $d === '') {
                     break;
                  }
                  $req .= $d;
               }
               @socket_write($C, "HTTP/1.1 303 See Other\r\nLocation: /r303-target\r\nContent-Length: 4\r\nConnection: close\r\n\r\nmove");
            }
            else if (str_contains($req, 'GET /r303-target ')) {
               $hits['r303']++;
               if ($hits['r303'] === 1) {
                  @socket_write($C, "HTTP/1.1 503 Service Unavailable\r\nRetry-After: 0\r\nContent-Length: 4\r\nConnection: close\r\n\r\nbusy");
               }
               else {
                  @socket_write($C, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\nConnection: close\r\n\r\nSUCCESS");
               }
            }
            else if (str_contains($req, 'POST /r303-drop ')) {
               while (strpos($req, "0\r\n\r\n") === false) {
                  $d = @socket_read($C, 4096);
                  if ($d === false || $d === '') {
                     break;
                  }
                  $req .= $d;
               }
               @socket_write($C, "HTTP/1.1 303 See Other\r\nLocation: /r303-drop-target\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else if (str_contains($req, 'GET /r303-drop-target ')) {
               $hits['rdrop']++;
               if ($hits['rdrop'] === 1) {
                  @socket_close($C);
                  continue;
               }
               @socket_write($C, "HTTP/1.1 200 OK\r\nContent-Length: 10\r\nConnection: close\r\n\r\nRETRIED_OK");
            }
            else if (str_contains($req, 'GET /r503-invalid-ok ')) {
               $hits['r503ok']++;
               if ($hits['r503ok'] === 1) {
                  @socket_write($C, "HTTP/1.1 503 Invalid Response\r\nRetry-After: 0\r\nContent-Length: 4\r\nConnection: close\r\n\r\nbusy");
               }
               else {
                  @socket_write($C, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
               }
            }
            else if (str_contains($req, 'GET /r503-invalid-exhaust ')) {
               @socket_write($C, "HTTP/1.1 503 Invalid Response\r\nRetry-After: 0\r\nContent-Length: 8\r\nConnection: close\r\n\r\nerr-body");
            }
            @socket_close($C);
         }
         @socket_close($L3);
         exit(0);
      }
      socket_close($L3);

      // 3b. HTTP/2: R1-SC-2 (POST+$Source -> 303 -> GET -> 503 retryOn + $Sink)
      $L4 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L4, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L4, '127.0.0.1', 0);
      socket_listen($L4, 8);
      socket_getsockname($L4, $addr4, $port4);
      $pid4 = pcntl_fork();
      if ($pid4 === 0) {
         $P = @socket_accept($L4);
         if ($P !== false) {
            @socket_write($P, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
            $buf = '';
            $preface = false;
            $HPACK4 = new HPACK;
            $tHits = 0;
            $dl = microtime(true) + 8.0;
            socket_set_nonblock($P);
            while (microtime(true) < $dl) {
               $r = [$P];
               $w = null;
               $e = null;
               if (@socket_select($r, $w, $e, 0, 20000) > 0) {
                  $c = @socket_read($P, 65536);
                  if ($c === '' || $c === false) {
                     break;
                  }
                  $buf .= $c;
               }
               if ($preface === false) {
                  if (strlen($buf) < 24) {
                     continue;
                  }
                  $buf = substr($buf, 24);
                  $preface = true;
               }
               while (strlen($buf) >= 9) {
                  $h = unpack('Nword/Cflags/Nstream', $buf);
                  $sz = $h['word'] >> 8;
                  $tp = $h['word'] & 0xff;
                  $fl = $h['flags'];
                  $sid = $h['stream'] & 0x7fffffff;
                  if (strlen($buf) < 9 + $sz) {
                     break;
                  }
                  $pl = substr($buf, 9, $sz);
                  $buf = substr($buf, 9 + $sz);
                  if ($tp === HTTP2::FRAME_SETTINGS && ($fl & HTTP2::FLAG_ACK) === 0) {
                     @socket_write($P, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
                  }
                  else if ($tp === HTTP2::FRAME_HEADERS) {
                     $fs = $HPACK4->decode($pl, 65536) ?? [];
                     $path = '';
                     foreach ($fs as [$k, $v]) {
                        if ($k === ':path') {
                           $path = $v;
                        }
                     }
                     if ($path === '/h2-r303-503') {
                        @socket_write(
                           $P,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '303'], ['location', '/h2-r303-target']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'move')
                        );
                     }
                     else if ($path === '/h2-r303-target') {
                        $tHits++;
                        if ($tHits === 1) {
                           @socket_write(
                              $P,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '503'], ['retry-after', '0']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'busy')
                           );
                        }
                        else {
                           @socket_write(
                              $P,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'SUCCESS')
                           );
                        }
                     }
                  }
               }
            }
            @socket_close($P);
         }
         @socket_close($L4);
         exit(0);
      }
      socket_close($L4);

      // 3c. TLS slow-replay dial (R1-SC-1) on BOTH HTTP/1.1 & HTTP/2
      /** @var callable():string $makeCert */
      $makeCert = require __DIR__ . '/fixtures/certificate.php';
      $certFile = $makeCert();

      $ctxH1 = stream_context_create(['ssl' => ['local_cert' => $certFile, 'verify_peer' => false]]);
      $SrvH1 = stream_socket_server('tcp://127.0.0.1:0', $e1, $m1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctxH1);
      [, $portH1Tls] = explode(':', (string) stream_socket_get_name($SrvH1, false));
      $pidH1Tls = pcntl_fork();
      if ($pidH1Tls === 0) {
         $c1 = @stream_socket_accept($SrvH1, 5);
         if ($c1 !== false) {
            @stream_socket_enable_crypto($c1, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            @fread($c1, 4096);
            @fwrite($c1, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nr1");
            @fread($c1, 4096);
            @fclose($c1);
         }
         $c2 = @stream_socket_accept($SrvH1, 5);
         if ($c2 !== false) {
            usleep(200_000);
            @stream_socket_enable_crypto($c2, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            @fread($c2, 4096);
            @fwrite($c2, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nr2");
            @fclose($c2);
         }
         @fclose($SrvH1);
         exit(0);
      }
      fclose($SrvH1);

      $ctxH2 = stream_context_create(['ssl' => ['local_cert' => $certFile, 'verify_peer' => false, 'alpn_protocols' => 'h2']]);
      $SrvH2 = stream_socket_server('tcp://127.0.0.1:0', $e2, $m2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctxH2);
      [, $portH2Tls] = explode(':', (string) stream_socket_get_name($SrvH2, false));
      $pidH2Tls = pcntl_fork();
      if ($pidH2Tls === 0) {
         $c1 = @stream_socket_accept($SrvH2, 5);
         if ($c1 !== false) {
            @stream_socket_enable_crypto($c1, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            $buf = '';
            while (strlen($buf) < 24) {
               $d = @fread($c1, 4096);
               if ($d === false || $d === '') {
                  break;
               }
               $buf .= $d;
            }
            @fwrite($c1, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
            $buf = substr($buf, 24);
            stream_set_blocking($c1, false);
            $dl = microtime(true) + 3.0;
            $done = false;
            while (microtime(true) < $dl && $done === false) {
               $d = @fread($c1, 65535);
               if ($d !== false && $d !== '') {
                  $buf .= $d;
               }
               while (strlen($buf) >= 9) {
                  $h = unpack('Nword/Cflags/Nstream', $buf);
                  $tp = $h['word'] & 0xff;
                  $pl = $h['word'] >> 8;
                  $fl = $h['flags'];
                  $sid = $h['stream'] & 0x7fffffff;
                  if (strlen($buf) < 9 + $pl) {
                     break;
                  }
                  $buf = substr($buf, 9 + $pl);
                  if ($tp === HTTP2::FRAME_SETTINGS && ($fl & HTTP2::FLAG_ACK) === 0) {
                     @fwrite($c1, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
                  }
                  else if ($tp === HTTP2::FRAME_HEADERS && $sid === 1) {
                     @fwrite(
                        $c1,
                        Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([[':status', '200']]))
                        . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'r1')
                     );
                  }
                  else if ($tp === HTTP2::FRAME_HEADERS && $sid === 3) {
                     @fwrite(
                        $c1,
                        Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 1, Errors::None->value))
                        . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::RefusedStream->value))
                     );
                     $done = true;
                  }
               }
               usleep(2000);
            }
            $c2 = @stream_socket_accept($SrvH2, 5);
            if ($c2 !== false) {
               usleep(200_000);
               @stream_socket_enable_crypto($c2, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
               $buf2 = '';
               while (strlen($buf2) < 24) {
                  $d = @fread($c2, 4096);
                  if ($d === false || $d === '') {
                     break;
                  }
                  $buf2 .= $d;
               }
               @fwrite($c2, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $buf2 = substr($buf2, 24);
               stream_set_blocking($c2, false);
               $dl2 = microtime(true) + 3.0;
               while (microtime(true) < $dl2) {
                  $d = @fread($c2, 65535);
                  if ($d !== false && $d !== '') {
                     $buf2 .= $d;
                  }
                  while (strlen($buf2) >= 9) {
                     $h = unpack('Nword/Cflags/Nstream', $buf2);
                     $tp = $h['word'] & 0xff;
                     $pl = $h['word'] >> 8;
                     $sid = $h['stream'] & 0x7fffffff;
                     if (strlen($buf2) < 9 + $pl) {
                        break;
                     }
                     $buf2 = substr($buf2, 9 + $pl);
                     if ($tp === HTTP2::FRAME_HEADERS) {
                        @fwrite(
                           $c2,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'H2_REPLAY_OK')
                        );
                        usleep(40_000);
                        break 2;
                     }
                  }
                  usleep(2000);
               }
               @fclose($c2);
            }
            @fclose($c1);
         }
         @fclose($SrvH2);
         exit(0);
      }
      fclose($SrvH2);

      try {
         // Verify R1-SC-2 & R1-SC-3 on H1
         $C3 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C3->configure(new Configs(host: '127.0.0.1', port: $port3, enableHTTP2: false));
         $C3->maxRetries = 1;
         $C3->retryDelay = 0.01;
         $C3->retryJitter = 0;
         $C3->retryOn = [503];
         $C3->timeout = 3.0;

         $s3a = ['body'];
         $h1R303Sink = '';
         $h1R303Calls = 0;
         $RH1R303 = $C3
            ->on(RequestEvents::Receive, static function (string $c) use (&$h1R303Sink, &$h1R303Calls): void {
               $h1R303Calls++;
               $h1R303Sink .= $c;
            })
            ->on(RequestEvents::Send, static function () use (&$s3a): null|string {
               return array_shift($s3a);
            })
            ->request('POST', '/r303-503');

         $s3b = ['body'];
         $RH1R303Drop = $C3
            ->on(RequestEvents::Send, static function () use (&$s3b): null|string {
               return array_shift($s3b);
            })
            ->request('POST', '/r303-drop');

         $h1503InvOkSink = '';
         $RH1503InvOk = $C3->on(RequestEvents::Receive, static function (string $c) use (&$h1503InvOkSink): void {
            $h1503InvOkSink .= $c;
         })->request('GET', '/r503-invalid-ok');
         $h1503InvExhSink = '';
         $RH1503InvExh = $C3->on(RequestEvents::Receive, static function (string $c) use (&$h1503InvExhSink): void {
            $h1503InvExhSink .= $c;
         })->request('GET', '/r503-invalid-exhaust');
         $C3->abort();

         // Verify R1-SC-2 on H2
         $C4 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4->configure(new Configs(host: '127.0.0.1', port: $port4, enableHTTP2: true));
         $C4->maxRetries = 1;
         $C4->retryDelay = 0.01;
         $C4->retryJitter = 0;
         $C4->retryOn = [503];
         $C4->timeout = 3.0;
         $s4 = ['body'];
         $h2R303Sink = '';
         $h2R303Calls = 0;
         $RH2R303 = $C4
            ->on(RequestEvents::Receive, static function (string $c) use (&$h2R303Sink, &$h2R303Calls): void {
               $h2R303Calls++;
               $h2R303Sink .= $c;
            })
            ->on(RequestEvents::Send, static function () use (&$s4): null|string {
               return array_shift($s4);
            })
            ->request('POST', '/h2-r303-503');
         $C4->abort();

         // Verify R1-SC-1 on H1 & H2 over slow TLS replay dials
         $CTls1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTls1->configure(new Configs(
            host: '127.0.0.1',
            port: (int) $portH1Tls,
            secure: ['verify_peer' => false, 'verify_peer_name' => false],
            pool: ['max' => 2],
            enableHTTP2: false
         ));
         $CTls1->connectTimeout = 3.0;
         $CTls1->timeout = 3.0;
         $RTls1A = $CTls1->request('GET', '/one');
         $CTls1->idleTimeout = 0.08;
         $RTls1B = $CTls1->request('GET', '/two');
         $CTls1->abort();

         $CTls2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $CTls2->configure(new Configs(
            host: '127.0.0.1',
            port: (int) $portH2Tls,
            secure: ['verify_peer' => false, 'verify_peer_name' => false],
            pool: ['max' => 2],
            enableHTTP2: true
         ));
         $CTls2->connectTimeout = 3.0;
         $CTls2->timeout = 3.0;
         $RTls2A = $CTls2->request('GET', '/one');
         $h2ReplaySink = '';
         $h2ReplayCalls = 0;
         $CTls2->idleTimeout = 0.08;
         $RTls2B = $CTls2->on(RequestEvents::Receive, static function (string $c) use (&$h2ReplaySink, &$h2ReplayCalls): void {
            $h2ReplayCalls++;
            $h2ReplaySink .= $c;
         })->request('GET', '/two');
         $CTls2->abort();

         yield assert(
            assertion: $RH1R303->code === 200
               && $h1R303Calls === 1
               && $h1R303Sink === 'SUCCESS'
               && $RH1R303Drop->code === 200
               && $RH1R303Drop->Body->raw === 'RETRIED_OK'
               && $RH1503InvOk->code === 200
               && $h1503InvOkSink === 'ok'
               && $RH1503InvExh->code === 503
               && $h1503InvExhSink === 'err-body'
               && $RH2R303->code === 200
               && $h2R303Calls === 1
               && $h2R303Sink === 'SUCCESS'
               && $RTls1A->code === 200
               && $RTls1B->code === 200
               && $RTls1B->Body->raw === 'r2'
               && $RTls2A->code === 200
               && $RTls2B->code === 200
               && $h2ReplayCalls === 1
               && $h2ReplaySink === 'H2_REPLAY_OK',
            description: 'R1-SC-1 (H1 & H2 slow-dial replay cancels old idle timer), R1-SC-2 (POST+$Source -> 303 -> GET retries cleanly on H1 & H2) and R1-SC-3 (503 Invalid Response + retryOn) all pass'
         );
      }
      finally {
         posix_kill($pid3, SIGKILL);
         pcntl_waitpid($pid3, $st3);
         posix_kill($pid4, SIGKILL);
         pcntl_waitpid($pid4, $st4);
         posix_kill($pidH1Tls, SIGKILL);
         pcntl_waitpid($pidH1Tls, $stH1Tls);
         posix_kill($pidH2Tls, SIGKILL);
         pcntl_waitpid($pidH2Tls, $stH2Tls);
         @unlink($certFile);
      }

      // # 4. Regression pins: R2-F1 (retry() restores $idleTracked for retried buffered H2 uploads)
      //      & R2-F3 (follow() balances $idleTracked across same-origin Connection: close redirects)
      $L5 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L5, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L5, '127.0.0.1', 0);
      socket_listen($L5, 8);
      socket_getsockname($L5, $addr5, $port5);
      $pid5 = pcntl_fork();
      if ($pid5 === 0) {
         // Conn 1: drop immediately so PUT retries; Conn 2: pace 384 KiB upload via H2 WINDOW_UPDATE
         // across ~450 ms (> 2x idleTimeout=0.22s) so upload progress stays strictly application-paced
         // (immune to Linux loopback TCP buffer autotuning) while still killing R2-F1 if retry() drops $idleTracked.
         for ($connNum = 1; $connNum <= 2; $connNum++) {
            $P = @socket_accept($L5);
            if ($P === false) {
               break;
            }
            if ($connNum === 1) {
               @socket_close($P);
               continue;
            }
            $Srv5 = new Settings;
            $Srv5->window = 65_535;
            @socket_write($P, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Srv5->pack()));
            $buf = '';
            $off = 0;
            $preface = false;
            $received = [];
            $granted = [];
            $dl = microtime(true) + 10.0;
            while (microtime(true) < $dl) {
               $r = [$P];
               $w = null;
               $e = null;
               if (@socket_select($r, $w, $e, 0, 50000) <= 0) {
                  continue;
               }
               $c = @socket_read($P, 131_072);
               if ($c === '' || $c === false) {
                  break;
               }
               if ($off > 0 && $off === strlen($buf)) {
                  $buf = $c;
                  $off = 0;
               }
               else {
                  $buf .= $c;
               }
               if ($preface === false) {
                  if (strlen($buf) - $off < 24) {
                     continue;
                  }
                  $off += 24;
                  $preface = true;
               }
               $bufLen = strlen($buf);
               while ($bufLen - $off >= 9) {
                  $h = unpack('Nword/Cflags/Nstream', $buf, $off);
                  $sz = $h['word'] >> 8;
                  $tp = $h['word'] & 0xff;
                  $fl = $h['flags'];
                  $sid = $h['stream'] & 0x7fffffff;
                  if ($bufLen - $off < 9 + $sz) {
                     break;
                  }
                  $off += 9 + $sz;
                  if ($tp === HTTP2::FRAME_SETTINGS && ($fl & HTTP2::FLAG_ACK) === 0) {
                     @socket_write($P, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
                  }
                  else if ($tp === HTTP2::FRAME_HEADERS) {
                     $received[$sid] = 0;
                     $granted[$sid] = 65_535;
                  }
                  else if ($tp === HTTP2::FRAME_DATA) {
                     $received[$sid] = ($received[$sid] ?? 0) + $sz;
                     if (($fl & HTTP2::FLAG_END_STREAM) !== 0) {
                        $body = "UPLOADED={$received[$sid]}";
                        @socket_write(
                           $P,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $body)
                        );
                     }
                     else if ($received[$sid] >= ($granted[$sid] ?? 65_535)) {
                        usleep(75_000);
                        $granted[$sid] = ($granted[$sid] ?? 65_535) + 65_536;
                        @socket_write(
                           $P,
                           Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_536))
                           . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', 65_536))
                        );
                     }
                  }
               }
               if ($off >= 262_144) {
                  $buf = substr($buf, $off);
                  $off = 0;
               }
            }
            @socket_close($P);
         }
         @socket_close($L5);
         exit(0);
      }
      socket_close($L5);

      $L6 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L6, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L6, '127.0.0.1', 0);
      socket_listen($L6, 8);
      socket_getsockname($L6, $addr6, $port6);
      $pid6 = pcntl_fork();
      if ($pid6 === 0) {
         for ($i = 0; $i < 4; $i++) {
            $C = @socket_accept($L6);
            if ($C === false) {
               break;
            }
            $req = (string) @socket_read($C, 4096);
            if (str_contains($req, 'GET /r2-hop1 ')) {
               @socket_write($C, "HTTP/1.1 302 Found\r\nLocation: /r2-hop2\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else if (str_contains($req, 'GET /r2-hop2 ')) {
               @socket_write($C, "HTTP/1.1 302 Found\r\nLocation: /r2-final\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            else {
               @socket_write($C, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
            }
            @socket_close($C);
         }
         @socket_close($L6);
         exit(0);
      }
      socket_close($L6);

      try {
         $IdleProp = new ReflectionProperty(HTTP_Client_CLI::class, 'idleTracked');

         $C5 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C5->configure(new Configs(host: '127.0.0.1', port: $port5, pool: ['max' => 1], enableHTTP2: true));
         $C5->timeout = 8.0;
         $C5->maxRetries = 1;
         $C5->retryDelay = 0.01;
         $C5->retryJitter = 0;
         $C5->idleTimeout = 0.22;
         $RR2RetryUp = $C5->request('PUT', '/upload-retry', body: str_repeat('U', 393_216));
         $idleAfterRetry = $IdleProp->getValue($C5);
         $C5->abort();

         $C6 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C6->configure(new Configs(host: '127.0.0.1', port: $port6, enableHTTP2: false));
         $C6->maxRedirects = 5;
         $C6->timeout = 3.0;
         $C6->idleTimeout = 1.0;
         $RR2CloseRedir = $C6->request('GET', '/r2-hop1');
         $idleAfterCloseRedir = $IdleProp->getValue($C6);
         $C6->abort();

         yield assert(
            assertion: $RR2RetryUp->code === 200
               && $RR2RetryUp->Body->raw === 'UPLOADED=393216'
               && $idleAfterRetry === 0
               && $RR2CloseRedir->code === 200
               && $RR2CloseRedir->Body->raw === 'ok'
               && $idleAfterCloseRedir === 0,
            description: "R2-F1 (retry() restores \$idleTracked on buffered H2 upload) and R2-F3 (follow() keeps \$idleTracked balanced across same-origin Connection: close redirects) pass (up={$RR2RetryUp->code}:{$RR2RetryUp->status} idle={$idleAfterRetry} redir={$RR2CloseRedir->code} idleR={$idleAfterCloseRedir})"
         );
      }
      finally {
         posix_kill($pid5, SIGKILL);
         pcntl_waitpid($pid5, $st5);
         posix_kill($pid6, SIGKILL);
         pcntl_waitpid($pid6, $st6);
      }
   }
);
