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
use const SIGKILL;
use const SO_REUSEADDR;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function fclose;
use function fread;
use function fwrite;
use function microtime;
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
use function stream_socket_pair;
use function strlen;
use function substr;
use function unpack;
use function usleep;
use Fiber;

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
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;


return new Test(
   description: 'HTTP_Client_CLI::cancel() cancels one call across HTTP/1.1, HTTP/2, non-batch $Sink, sibling Fiber, queue and retry backoff',
   test: function () {
      // # Part 1: HTTP/1.1 per-call cancel (batch, non-batch inside $Sink, queue purge, retry backoff, sibling Fiber)
      $L1 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L1, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L1, '127.0.0.1', 0);
      socket_listen($L1, 16);
      socket_getsockname($L1, $addr1, $port1);

      $pid1 = pcntl_fork();
      if ($pid1 === 0) {
         socket_set_nonblock($L1);
         $peers = [];
         $deadline = microtime(true) + 8.0;
         while (microtime(true) < $deadline) {
            $p = @socket_accept($L1);
            if ($p !== false) {
               socket_set_nonblock($p);
               $peers[] = ['sock' => $p, 'buf' => '', 'done' => false];
            }
            foreach ($peers as &$peer) {
               if ($peer['done']) {
                  continue;
               }
               $chunk = @socket_read($peer['sock'], 4096);
               if ($chunk !== false && $chunk !== '') {
                  $peer['buf'] .= $chunk;
                  if (str_contains($peer['buf'], "\r\n\r\n")) {
                     if (str_contains($peer['buf'], 'GET /fast ')) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\nfast");
                        @socket_close($peer['sock']);
                        $peer['done'] = true;
                     }
                     else if (str_contains($peer['buf'], 'GET /stream ')) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nfirst\r\n");
                        $peer['done'] = true; // Leave open until client cancels
                     }
                     else if (str_contains($peer['buf'], 'GET /retry503 ')) {
                        @socket_write($peer['sock'], "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                        @socket_close($peer['sock']);
                        $peer['done'] = true;
                     }
                     // /slow intentionally holds open until client closes
                  }
               }
            }
            unset($peer);
            usleep(5000);
         }
         foreach ($peers as $peer) {
            @socket_close($peer['sock']);
         }
         @socket_close($L1);
         exit(0);
      }
      socket_close($L1);

      try {
         // 1a. Batch cancel: aborts only cancelled call while sibling completes
         $H1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H1->configure(new Configs(host: '127.0.0.1', port: $port1, pool: ['max' => 4]));
         $H1->timeout = 5;

         $H1->batch();
         $RSlow1 = $H1->request('GET', '/slow');
         $RFast1 = $H1->request('GET', '/fast');

         $cancelFirst = null;
         $cancelSecond = null;
         $cancelUnknown = null;
         $waitFast = null;
         $waitFast = static function () use (
            $H1, $RSlow1, $RFast1, &$cancelFirst, &$cancelSecond, &$cancelUnknown, &$waitFast
         ): void {
            if ($RFast1->code === 0) {
               $H1->Event->defer(microtime(true) + 0.01, $waitFast);
               return;
            }
            $cancelFirst = $H1->cancel($RSlow1);
            $cancelSecond = $H1->cancel($RSlow1);
            $cancelUnknown = $H1->cancel(new Response);
         };
         $H1->Event->defer(microtime(true) + 0.01, $waitFast);

         $t0 = microtime(true);
         $H1->drain();
         $wall1 = microtime(true) - $t0;

         // 1b. Non-batch cancel($Response) directly inside Receive (verifies Requests registration outside batch)
         $sinkCancelRet = null;
         $RNonBatch = $H1->on(RequestEvents::Receive, static function (string $c, Response $R) use ($H1, &$sinkCancelRet): void {
            $sinkCancelRet = $H1->cancel($R);
         })->request('GET', '/stream');

         // 1c. Cancel a queued request (pool max = 1, 2nd request sits in Queue)
         $H1Q = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H1Q->configure(new Configs(host: '127.0.0.1', port: $port1, pool: ['max' => 1]));
         $H1Q->timeout = 5;
         $H1Q->batch();
         $RHead = $H1Q->request('GET', '/slow');
         $RQueued = $H1Q->request('GET', '/fast');
         $queuedCancelled = $H1Q->cancel($RQueued);
         $headCancelled = $H1Q->cancel($RHead);
         $H1Q->drain();
         $H1Q->abort();

         // 1d. Cancel a request awaiting retry backoff ($this->Retries) — closed port triggers retry() immediately on dial failure
         $Closed = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         socket_bind($Closed, '127.0.0.1', 0);
         socket_getsockname($Closed, $closedAddr, $closedPort);
         socket_close($Closed);

         $H1R = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H1R->configure(new Configs(host: '127.0.0.1', port: $closedPort, pool: ['max' => 1]));
         $H1R->timeout = 5;
         $H1R->maxRetries = 2;
         $H1R->retryDelay = 2.0;
         $H1R->retryJitter = 0;
         $H1R->batch();
         $RRetryB = $H1R->request('GET', '/closed');
         $tR0 = microtime(true);
         $retryCancelRet = $H1R->cancel($RRetryB);
         $H1R->drain();
         $retryWall = microtime(true) - $tR0;
         $H1R->abort();

         // 1e. Sibling-Fiber cancel on an adopted reactor (MODE_EMBEDDED)
         $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $Event = $Host->Event;
         $Emb = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Emb->react($Event);
         $Emb->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $Emb->configure(new Configs(host: '127.0.0.1', port: $port1, pool: ['max' => 2]));
         $Emb->timeout = 5;

         $RSibSlow = null;
         $sibCancelRet = null;
         $F1 = new Fiber(static function () use ($Emb, &$RSibSlow): void {
            Fiber::suspend();
            $Emb->batch();
            $RSibSlow = $Emb->request('GET', '/slow');
            $Emb->drain();
         });
         $F2 = new Fiber(static function () use ($Emb, $Event, &$RSibSlow, &$sibCancelRet): void {
            Fiber::suspend();
            $limit = microtime(true) + 1.0;
            while ($RSibSlow === null && microtime(true) < $limit) {
               Fiber::suspend(new Delay(0.01));
            }
            if ($RSibSlow !== null) {
               $sibCancelRet = $Emb->cancel($RSibSlow);
            }
            $Event->defer(microtime(true) + 0.02, static function () use ($Event): void {
               $Event->destroy();
            });
         });
         $F1->start();
         $F2->start();
         $Event->schedule($F1);
         $Event->schedule($F2);
         $Event->loop();
         $Emb->abort();
         $H1->abort();

         yield assert(
            assertion: $cancelFirst === true
               && $cancelSecond === false
               && $cancelUnknown === false
               && $RSlow1->code === 0
               && $RSlow1->status === 'Cancelled'
               && $RFast1->code === 200
               && $RFast1->Body->raw === 'fast'
               && $wall1 < 1.5
               && $sinkCancelRet === true
               && $RNonBatch->code === 0
               && $RNonBatch->status === 'Cancelled'
               && $queuedCancelled === true
               && $headCancelled === true
               && $RQueued->status === 'Cancelled'
               && $retryCancelRet === true
               && $RRetryB->status === 'Cancelled'
               && $retryWall < 1.0
               && $sibCancelRet === true
               && $RSibSlow?->status === 'Cancelled',
            description: 'HTTP/1.1 cancel() works in batch, non-batch $Sink, queue, retry backoff and sibling Fiber'
         );
      }
      finally {
         posix_kill($pid1, SIGKILL);
         pcntl_waitpid($pid1, $st1);
      }

      // # Part 2: HTTP/2 per-call cancel (batch deterministic trigger + non-batch inside $Sink)
      $L2 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L2, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L2, '127.0.0.1', 0);
      socket_listen($L2, 4);
      socket_getsockname($L2, $addr2, $port2);

      $Pipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $pid2 = pcntl_fork();
      if ($pid2 === 0) {
         fclose($Pipe[0]);
         $Peer = @socket_accept($L2);
         $rstCount = 0;
         $afterStream = 0;
         if ($Peer !== false) {
            socket_set_nonblock($Peer);
            $ServerSettings = new Settings;
            @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $ServerSettings->pack()));
            $buf = '';
            $prefaceDone = false;
            $HPACK = new HPACK;
            $deadline = microtime(true) + 6.0;
            while (microtime(true) < $deadline) {
               $r = [$Peer];
               $w = null;
               $e = null;
               if (@socket_select($r, $w, $e, 0, 20000) > 0) {
                  $chunk = @socket_read($Peer, 65536);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $buf .= $chunk;
               }
               if ($prefaceDone === false) {
                  if (strlen($buf) < 24) {
                     continue;
                  }
                  $buf = substr($buf, 24);
                  $prefaceDone = true;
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
                     if ($path === '/fast') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'h2fast')
                        );
                     }
                     else if ($path === '/stream-cancel') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'first')
                        );
                     }
                     else if ($path === '/after') {
                        $afterStream = $sid;
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, "sid={$sid}")
                        );
                     }
                     // /slow holds open waiting for RST_STREAM(CANCEL)
                  }
                  else if ($type === HTTP2::FRAME_RST_STREAM && strlen($payload) === 4) {
                     $err = unpack('N', $payload)[1];
                     if ($err === Errors::Cancel->value) {
                        $rstCount++;
                     }
                  }
               }
            }
            @socket_close($Peer);
         }
         @fwrite($Pipe[1], "{$rstCount}:{$afterStream}");
         @fclose($Pipe[1]);
         @socket_close($L2);
         exit(0);
      }
      fclose($Pipe[1]);
      socket_close($L2);

      try {
         $H2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $H2->configure(new Configs(host: '127.0.0.1', port: $port2, pool: ['max' => 1], enableHTTP2: true));
         $H2->timeout = 5;

         $H2->batch();
         $RSlow2 = $H2->request('GET', '/slow');
         $RFast2 = $H2->request('GET', '/fast');

         // Deterministic trigger: wait until sibling `/fast` settled (stream 1 & 3 are both open)
         $h2Cancelled = null;
         $triggerH2 = null;
         $triggerH2 = static function () use ($H2, $RSlow2, $RFast2, &$h2Cancelled, &$triggerH2): void {
            if ($RFast2->code === 0) {
               $H2->Event->defer(microtime(true) + 0.01, $triggerH2);
               return;
            }
            $h2Cancelled = $H2->cancel($RSlow2);
         };
         $H2->Event->defer(microtime(true) + 0.01, $triggerH2);

         $t0 = microtime(true);
         $H2->drain();
         $wall2 = microtime(true) - $t0;

         // Non-batch HTTP/2 cancel($Response) directly inside Receive (stream 5)
         $h2SinkCancel = null;
         $RH2Sink = $H2->on(RequestEvents::Receive, static function (string $c, Response $R) use ($H2, &$h2SinkCancel): void {
            $h2SinkCancel = $H2->cancel($R);
         })->request('GET', '/stream-cancel');

         // Follow-up call reuses the SAME h2 connection (stream 7, pool created stays 1)
         $RAfter = $H2->request('GET', '/after');
         $created = $H2->Pool->created;
         $H2->abort();

         $peerReport = (string) @fread($Pipe[0], 64);
         fclose($Pipe[0]);

         yield assert(
            assertion: $h2Cancelled === true
               && $RSlow2->code === 0
               && $RSlow2->status === 'Cancelled'
               && $RFast2->code === 200
               && $RFast2->Body->raw === 'h2fast'
               && $h2SinkCancel === true
               && $RH2Sink->code === 0
               && $RH2Sink->status === 'Cancelled'
               && $RAfter->code === 200
               && $RAfter->Body->raw === 'sid=7'
               && $created === 1
               && $peerReport === '2:7'
               && $wall2 < 1.5,
            description: "HTTP/2 cancel() sends RST_STREAM(CANCEL) in batch & non-batch \$Sink, keeping sibling and connection alive (peer={$peerReport}, after={$RAfter->Body->raw})"
         );
      }
      finally {
         posix_kill($pid2, SIGKILL);
         pcntl_waitpid($pid2, $st2);
      }
   }
);
